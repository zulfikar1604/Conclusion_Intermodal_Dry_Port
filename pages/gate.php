<?php
// =============================================================================
// MODUL: MANAJEMEN GATE & INFRASTRUKTUR HARDWARE DRY PORT
// File: pages/gate.php
// Proyek: Conclusion Intermodal Dry Port (CIDP) 35 Ha — Yard Management System
// PIC: Armansyah Muchtarrom (Hardware & Infrastructure Specialist)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
require_once __DIR__ . '/../api/odoo_sync_helper.php';
if (isset($pdo) && $pdo instanceof PDO) {
    ensure_integration_schema($pdo);
    cidp_ensure_gate_schema($pdo);
    cidp_odoo_auto_sync_if_stale($pdo, 15);
}
$gate_lanes_catalog = cidp_gate_lane_catalog();
$inbound_lanes_list  = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'IN'));
$outbound_lanes_list = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'OUT'));
$vgm_lanes_list      = array_values(array_filter($inbound_lanes_list, fn($l) => !empty($l['has_weighbridge'])));

// Handle Form Aksi POST (Dual-Clearance Gate Out Release)
$gate_alert = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['gate_action'])) {
    if ($_POST['gate_action'] === 'release_gate_out') {
        $truck_id = intval($_POST['truck_id'] ?? 0);
        $plate = trim($_POST['license_plate'] ?? '');
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? ''));
        $req_out_lane = trim($_POST['lane_id'] ?? $_POST['gate_out_lane'] ?? '');

        if (isset($pdo)) {
            try {
                // 0. Cek apakah ini Truk Pengantar selesai bongkar yang keluar sebagai Chassis Kosong (Rp 0)
                $chkTrkOut = null;
                if ($truck_id > 0 || $plate !== '') {
                    $stTO = $pdo->prepare("SELECT * FROM trucks WHERE (id = ? AND ? > 0) OR (license_plate = ? AND ? <> '') ORDER BY id DESC LIMIT 1");
                    $stTO->execute([$truck_id, $truck_id, $plate, $plate]);
                    $chkTrkOut = $stTO->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if ($chkTrkOut && (($chkTrkOut['job_type'] ?? 'drop_off') === 'drop_off' || empty($ctr_num))) {
                    $out_lane = cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $req_out_lane ?: 'OUT-03', 'cargo_type' => 'empty', 'block' => 'EMPTY', 'job_type' => 'drop_off']);
                    $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), container_number = NULL, destination = ? WHERE id = ?")
                        ->execute([$out_lane, "Selesai Gate-Out ({$out_lane}) • Chassis Kosong", $chkTrkOut['id']]);
                    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, billable_amount, notes, created_at) VALUES ('GATE_OUT', '-', ?, 'Petugas Gate Outbound', 0, ?, NOW())")
                        ->execute([$out_lane, "[{$out_lane}] Trigger Gate-Out armada {$chkTrkOut['license_plate']} keluar chassis kosong (Gate-Out bebas biaya / Rp 0)."]);
                    get_live_twin_state($pdo, true);
                    $gate_alert = [
                        'type' => 'success',
                        'title' => "Trigger Gate-Out Sukses — Palang {$out_lane} Terbuka (Rp 0)",
                        'msg' => "Armada truk <strong>{$chkTrkOut['license_plate']}</strong> berhasil keluar sebagai <strong>Chassis Kosong</strong> melalui <strong>{$out_lane}</strong> (Gate-Out bebas biaya)."
                    ];
                } else {
                // 1. Validasi Pabean (SPPB_CLEARED) & Delivery Order (D/O RELEASED)
                $customsCleared = true;
                $doReleased     = true;
                $customsStatus  = 'SPPB_CLEARED';
                $doStatus       = 'RELEASED';
                $ctrCargo       = 'dry';
                $ctrBlock       = '';
                $ctrLoad        = 'FULL';
                if (!empty($ctr_num)) {
                    $stmtCheckC = $pdo->prepare("SELECT customs_status, cargo_type, block, load_status, flow_direction, do_status, do_valid_until FROM containers WHERE container_number = ? LIMIT 1");
                    $stmtCheckC->execute([$ctr_num]);
                    $cData = $stmtCheckC->fetch(PDO::FETCH_ASSOC);
                    $customsStatus = $cData['customs_status'] ?? 'PENDING';
                    $ctrCargo      = $cData['cargo_type'] ?? 'dry';
                    $ctrBlock      = $cData['block'] ?? '';
                    $ctrLoad       = $cData['load_status'] ?? 'FULL';
                    $doStatus      = $cData['do_status'] ?? 'RELEASED';
                    $customsCleared = ($ctrLoad === 'EMPTY') || ($cData && $customsStatus === 'SPPB_CLEARED');
                    if ($ctrLoad === 'FULL' && ($cData['flow_direction'] ?? 'IMPORT_FULL') === 'IMPORT_FULL') {
                        $doExpired = !empty($cData['do_valid_until']) && strtotime($cData['do_valid_until'] . ' 23:59:59') < time();
                        $doReleased = ($doStatus === 'RELEASED' && !$doExpired);
                        if ($doExpired) $doStatus = 'EXPIRED';
                    }
                }

                // 2. Validasi Billing (Tidak boleh ada satupun faktur PENDING / UNPAID untuk kontainer ini)
                $billingPaid = true;
                $billingStatus = 'NO_INVOICE';
                if (!empty($ctr_num)) {
                    $stmtCheckB = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND payment_status <> 'PAID'");
                    $stmtCheckB->execute([$ctr_num]);
                    $unpaidCnt = (int)$stmtCheckB->fetchColumn();
                    if ($unpaidCnt > 0) {
                        $billingPaid = false;
                        $billingStatus = "PENDING ({$unpaidCnt} faktur belum lunas)";
                    } else {
                        $billingPaid = true;
                        $billingStatus = 'PAID';
                    }
                }

                // 3. Validasi Lift-On Alat Berat & Pencocokan ANPR Truk Penjemput
                $liftOnDone = true;
                $puExpectedPlate = null;
                if (!empty($ctr_num)) {
                    $stmtCheckL = $pdo->prepare("SELECT COUNT(*) FROM yard_events WHERE container_number = ? AND event_type = 'LIFT_ON_OUTBOUND'");
                    $stmtCheckL->execute([$ctr_num]);
                    $woDone = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE container_number = " . $pdo->quote($ctr_num) . " AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status = 'COMPLETED'")->fetchColumn();
                    $liftOnDone = (((int)$stmtCheckL->fetchColumn() + $woDone) > 0);
                    $stPu = $pdo->prepare("SELECT license_plate FROM trucks WHERE container_number = ? AND job_type = 'pick_up' AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
                    $stPu->execute([$ctr_num]);
                    $puExpectedPlate = $stPu->fetchColumn() ?: null;
                }
                $plateMismatch = ($puExpectedPlate && !empty($plate) && strtoupper(trim((string)$puExpectedPlate)) !== strtoupper($plate));

                if (!empty($ctr_num) && (!$customsCleared || !$doReleased || !$billingPaid || !$liftOnDone || $plateMismatch)) {
                    $reasons = [];
                    if ($plateMismatch) $reasons[] = "ANPR Gate-Out tidak cocok: terbaca $plate vs truk penjemput resmi $puExpectedPlate";
                    if (!$customsCleared) $reasons[] = "SPPB Bea Cukai belum terbit (Status: $customsStatus)";
                    if (!$doReleased) $reasons[] = "Delivery Order (D/O) Shipping Line belum aktif ($doStatus)";
                    if (!$billingPaid) $reasons[] = "Tagihan Invoice belum lunas ($billingStatus)";
                    if (!$liftOnDone) $reasons[] = "Work Order pemuatan ke truk belum selesai di Alat Berat";
                    $gate_alert = [
                        'type' => 'error',
                        'title' => 'Gate-Out Ditolak Otomatis (Pencocokan ANPR + SPPB + D/O + Billing)',
                        'msg' => "Armada <strong>$plate</strong> ($ctr_num) ditolak di gerbang keluar: " . implode(' &bull; ', $reasons) . "."
                    ];
                } else {
                    $out_lane = cidp_pick_gate_lane($pdo, 'OUT', [
                        'lane'       => $req_out_lane,
                        'cargo_type' => $ctrCargo,
                        'block'      => $ctrBlock,
                        'job_type'   => !empty($ctr_num) ? 'pick_up' : 'drop_off',
                    ]);

                    // Update trucks status to gate_out
                    $stmtUpT = $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW() WHERE id = ? OR license_plate = ?");
                    $stmtUpT->execute([$out_lane, $truck_id, $plate]);
                    $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE (container_number = ? OR truck_plate = ?) AND status IN ('BOOKED','CHECKED_IN')")
                        ->execute([$ctr_num, $plate]);

                    // Update container status if present
                    if (!empty($ctr_num)) {
                        $stmtUpC = $pdo->prepare("UPDATE containers SET status = 'gate_out', gate_out_time = NOW() WHERE container_number = ?");
                        $stmtUpC->execute([$ctr_num]);
                        $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED' WHERE container_number = ? OR truck_plate = ?")->execute([$ctr_num, $plate]);
                    }

                    // Log audit event dengan kode lajur spesifik (OUT-01..OUT-04)
                    $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, notes, created_at) VALUES ('GATE_OUT', ?, ?, 'Petugas Gate Outbound', ?, NOW())");
                    $stmtLog->execute([$ctr_num ?: '-', $out_lane, "[{$out_lane}] Pencocokan & Rilis Gate Out armada $plate membawa kontainer $ctr_num. Validasi ANPR: Cocok, SPPB: Lolos, Billing: Lunas."]);

                    get_live_twin_state($pdo, true);

                    $gate_alert = [
                        'type' => 'success',
                        'title' => "Rilis Gate Out Sukses — Palang {$out_lane} Terbuka (Rp 0)",
                        'msg' => "Armada truk <strong>$plate</strong> dengan kontainer <strong>$ctr_num</strong> cocok &amp; berhasil keluar melalui <strong>{$out_lane}</strong> (Gate-Out bebas biaya)."
                    ];
                }
                }
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Rilis Gate Out', 'msg' => $e->getMessage()];
            }
        }
    } elseif ($_POST['gate_action'] === 'trigger_anpr_gate_in') {
        $plate = strtoupper(trim($_POST['license_plate'] ?? 'B 9812 UIK'));
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? 'MSKU9821450'));
        $lane_raw = trim($_POST['lane_id'] ?? 'IN-01');
        $driver = trim($_POST['driver_name'] ?? 'Bambang Supriyadi');
        $company = trim($_POST['company'] ?? 'PT Samudera Logistik');

        if (isset($pdo)) {
            try {
                $lane = cidp_pick_gate_lane($pdo, 'IN', ['lane' => $lane_raw]);

                // 1. Cek atau tambahkan truk
                $stmtCheck = $pdo->prepare("SELECT id FROM trucks WHERE license_plate = ? LIMIT 1");
                $stmtCheck->execute([$plate]);
                $exTruck = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                if ($exTruck) {
                    $stmtUp = $pdo->prepare("UPDATE trucks SET status = 'in_yard', gate_lane = ?, gate_in_time = NOW(), destination = 'Yard Blok A' WHERE id = ?");
                    $stmtUp->execute([$lane, $exTruck['id']]);
                } else {
                    $stmtIns = $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, container_number, target_block, status, gate_lane, job_type, destination, gate_in_time) VALUES (?, ?, ?, ?, 'A', 'in_yard', ?, 'drop_off', 'Yard Blok A', NOW())");
                    $stmtIns->execute([$plate, $driver, $company, $ctr_num ?: null, $lane]);
                }

                // 2. Update atau masukkan status kontainer ke ANTREAN LIFT-OFF & STACKING (in_transit)
                $gateOfficer = function_exists('getCurrentUser') ? (getCurrentUser()['name'] ?? 'Petugas Gate Inbound') : 'Petugas Gate Inbound';
                if (!empty($ctr_num)) {
                    $stmtExC = $pdo->prepare("SELECT id FROM containers WHERE container_number = ? LIMIT 1");
                    $stmtExC->execute([$ctr_num]);
                    if ($stmtExC->fetchColumn()) {
                        $stmtUpC = $pdo->prepare("UPDATE containers SET status = 'in_transit', block = 'GATE', bay = NULL, `row` = NULL, tier = NULL, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?");
                        $stmtUpC->execute([$ctr_num]);
                    } else {
                        $stmtInC = $pdo->prepare("INSERT INTO containers (container_number, iso_code, size_type, cargo_type, owner_company, status, block, bay, `row`, tier, customs_status, gate_in_time) VALUES (?, '45G1', '40HC', 'dry', ?, 'in_transit', 'GATE', NULL, NULL, NULL, 'PENDING', NOW())");
                        $stmtInC->execute([$ctr_num, $company]);
                    }
                    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW() WHERE container_number = ? OR truck_plate = ?")->execute([$ctr_num, $plate]);
                }
                $ginBill = cidp_charge_gate_in_auto_paid($pdo, $ctr_num, [
                    'truck_plate'    => $plate,
                    'gate_lane'      => $lane,
                    'billable_party' => $company,
                ]);

                // 3. Catat ke yard_events dengan kode lajur spesifik (IN-01..IN-06) & nama petugas
                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, billable_amount, notes, created_at) VALUES ('GATE_IN_ANPR', ?, ?, 'GATE', ?, ?, ?, NOW())");
                $stmtLog->execute([$ctr_num ?: '-', $lane, $gateOfficer, $ginBill['total_amount'], "[{$lane}] Gate-In diterima oleh {$gateOfficer}. Plat: $plate, Box: $ctr_num. Produk Odoo Gate-In Auto-Paid: {$ginBill['invoice_number']}."]);

                get_live_twin_state($pdo, true);

                $gate_alert = [
                    'type' => 'success',
                    'title' => "Tahap 2 Selesai: Gate-In {$lane} Sukses & Produk Odoo Gate-In Auto-Paid ({$ginBill['invoice_number']})",
                    'msg' => "Armada <strong>$plate</strong> &amp; kontainer <strong>$ctr_num</strong> diterima masuk melalui <strong>{$lane}</strong>. Tagihan <strong>[SRV-GATE-IN] Jasa Gate-In Terminal</strong> otomatis terbayar lunas!<br><a href='dashboard.php?page=yard' class='inline-flex items-center gap-1.5 mt-2 px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-xs shadow-2xs'>Lanjut Tahap 3: Tetapkan Slot Blok–Bay–Row–Tier di Lapangan Yard &rarr;</a>"
                ];
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Proses ANPR', 'msg' => $e->getMessage()];
            }
        }
    } elseif ($_POST['gate_action'] === 'trigger_weighbridge') {
        $plate = strtoupper(trim($_POST['license_plate'] ?? 'B 9812 UIK'));
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? 'MSKU9821450'));
        $wb_lane = cidp_pick_gate_lane($pdo, 'IN', ['lane' => trim($_POST['lane_id'] ?? 'IN-01')]);
        if (!in_array($wb_lane, ['IN-01', 'IN-02', 'IN-03', 'IN-06'], true)) {
            $wb_lane = 'IN-01';
        }
        $gross = floatval($_POST['gross_weight_kg'] ?? 32450.0);
        $tare = floatval($_POST['tare_weight_kg'] ?? 4200.0);
        $net = max(0, $gross - $tare);

        if (isset($pdo)) {
            try {
                if (!empty($ctr_num)) {
                    $pdo->prepare("UPDATE containers SET gross_weight_kg = ? WHERE container_number = ?")->execute([$net > 0 ? $net : $gross, $ctr_num]);
                }
                if (!empty($plate)) {
                    $pdo->prepare("UPDATE trucks SET weight_gross = ?, weight_tare = ?, gate_lane = COALESCE(gate_lane, ?) WHERE license_plate = ?")->execute([$gross, $tare, $wb_lane, $plate]);
                }

                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, billable_amount, notes, created_at) VALUES ('VGM_WEIGHED', ?, ?, 'HW-04 Weighbridge 80T', 0, ?, NOW())");
                $stmtLog->execute([$ctr_num ?: '-', $wb_lane, "[{$wb_lane}] Verifikasi beban fisik untuk $plate: Bruto {$gross} kg, Netto {$net} kg (Non-Billable / Tanpa Biaya Timbangan)."]);

                get_live_twin_state($pdo, true);

                $gate_alert = [
                    'type' => 'success',
                    'title' => "⚡ Verifikasi Beban Fisik {$wb_lane} Tercatat (Rp 0 — Non-Billable)",
                    'msg' => "Bobot bruto terbaca: <strong>" . number_format($gross, 0) . " kg</strong> (Netto: <strong>" . number_format($net, 0) . " kg</strong>). Produk timbangan tidak dikenakan biaya karena telah diganti produk <strong>Gate-In</strong> di Odoo."
                ];
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Penimbangan', 'msg' => $e->getMessage()];
            }
        }
    } elseif ($_POST['gate_action'] === 'quick_gate_in') {
        $truck_id = intval($_POST['truck_id'] ?? 0);
        $plate = strtoupper(trim($_POST['license_plate'] ?? ''));
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? ''));
        $mission = trim($_POST['mission_type'] ?? 'drop_export');
        $target_block = strtoupper(trim($_POST['target_block'] ?? 'B'));
        $lane = cidp_pick_gate_lane($pdo, 'IN', [
            'lane'     => trim($_POST['lane_id'] ?? ''),
            'block'    => $target_block,
            'job_type' => (strpos($mission, 'pick') !== false || strpos($mission, 'release') !== false) ? 'pick_up' : 'drop_off',
        ]);
        $gross = floatval($_POST['weight_gross'] ?? 32000.0);
        $tare = floatval($_POST['weight_tare'] ?? 14000.0);
        $net = max(0, $gross - $tare);

        if (isset($pdo)) {
            try {
                $gateOfficer = function_exists('getCurrentUser') ? (getCurrentUser()['name'] ?? 'Petugas Gate Inbound') : 'Petugas Gate Inbound';
                // 1. Update atau sisipkan truk menjadi in_yard & simpan gate_lane
                $dest = !empty($ctr_num) ? ("Menuju Lift-Off Blok " . $target_block) : ("Lift-On Ambil Kontainer Blok " . $target_block);
                if ($truck_id > 0) {
                    $stmtUpT = $pdo->prepare("UPDATE trucks SET status = 'in_yard', gate_lane = ?, gate_in_time = NOW(), destination = ?, weight_gross = ?, weight_tare = ? WHERE id = ?");
                    $stmtUpT->execute([$lane, $dest, $gross, $tare, $truck_id]);
                } else {
                    $chkT = $pdo->prepare("SELECT id FROM trucks WHERE license_plate = ? LIMIT 1");
                    $chkT->execute([$plate]);
                    $tidEx = (int)$chkT->fetchColumn();
                    if ($tidEx > 0) {
                        $pdo->prepare("UPDATE trucks SET status = 'in_yard', gate_lane = ?, gate_in_time = NOW(), destination = ?, container_number = COALESCE(NULLIF(?,''), container_number), weight_gross = ?, weight_tare = ? WHERE id = ?")
                            ->execute([$lane, $dest, $ctr_num, $gross, $tare, $tidEx]);
                    } else {
                        $drvIn = trim($_POST['driver_name'] ?? 'Pengemudi Terdaftar');
                        $cmpIn = trim($_POST['company'] ?? 'Ekspedisi Mitra CIDP');
                        $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status, gate_in_time, created_at) VALUES (?, ?, ?, ?, 'drop_off', ?, ?, ?, ?, ?, ?, 'in_yard', NOW(), NOW())")
                            ->execute([$plate, $drvIn, $cmpIn, $mission, $ctr_num ?: null, $target_block, $dest, $gross, $tare, $lane]);
                    }
                }

                // 2. Jika membawa kontainer, masukkan ke status 'in_transit'
                if (!empty($ctr_num)) {
                    $stmtCheckC = $pdo->prepare("SELECT id FROM containers WHERE container_number = ? LIMIT 1");
                    $stmtCheckC->execute([$ctr_num]);
                    $exC = $stmtCheckC->fetch(PDO::FETCH_ASSOC);

                    if ($exC) {
                        $stmtUpC = $pdo->prepare("UPDATE containers SET status = 'in_transit', block = 'GATE', bay = NULL, `row` = NULL, tier = NULL, gross_weight_kg = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?");
                        $stmtUpC->execute([$net > 0 ? $net : $gross, $ctr_num]);
                    } else {
                        $type = ($gross > 20000) ? '40HC' : '20GP';
                        $customs = ($mission === 'empty_return') ? 'SPPB_CLEARED' : 'PENDING';
                        $cargoT  = ($mission === 'empty_return') ? 'empty' : trim($_POST['cargo_type'] ?? 'dry');
                        $stmtInsC = $pdo->prepare("INSERT INTO containers (container_number, size_type, cargo_type, status, block, bay, `row`, tier, iso_code, gross_weight_kg, customs_status, gate_in_time) VALUES (?, ?, ?, 'in_transit', 'GATE', NULL, NULL, NULL, '45G1', ?, ?, NOW())");
                        $stmtInsC->execute([$ctr_num, $type, $cargoT, $net > 0 ? $net : $gross, $customs]);
                    }
                    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW() WHERE container_number = ? OR truck_plate = ?")->execute([$ctr_num, $plate]);
                }
                $ginQuick = cidp_charge_gate_in_auto_paid($pdo, $ctr_num, [
                    'truck_plate'    => $plate,
                    'gate_lane'      => $lane,
                    'billable_party' => trim($_POST['company'] ?? 'Ekspedisi Mitra CIDP'),
                ]);

                // 3. Catat audit event ke yard_events
                $stmtLog1 = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, billable_amount, notes, created_at) VALUES ('GATE_IN_ANPR', ?, ?, 'GATE', ?, ?, ?, NOW())");
                $stmtLog1->execute([$ctr_num ?: '-', $lane, $gateOfficer, $ginQuick['total_amount'], "[{$lane}] Diterima masuk oleh {$gateOfficer} untuk armada $plate (Rekomendasi Blok $target_block) • Gate-In Auto-Paid: {$ginQuick['invoice_number']}."]);

                get_live_twin_state($pdo, true);

                $nextBtnHtml = !empty($ctr_num)
                    ? "<a href='dashboard.php?page=yard' class='inline-flex items-center gap-1.5 mt-2 px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-xs shadow-2xs'>Lanjut Tahap 3: Alokasi Slot Kosong Kontainer {$ctr_num} di Lapangan Yard &rarr;</a>"
                    : "<a href='dashboard.php?page=gate&focus=out#gateTriggerSection' class='inline-flex items-center gap-1.5 mt-2 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs shadow-2xs'>Lanjut ke Trigger Gate-Out &darr;</a>";

                $gate_alert = [
                    'type' => 'success',
                    'title' => "Tahap 2 Selesai: Gate-In Berhasil & Produk Odoo Gate-In Auto-Paid ({$ginQuick['invoice_number']})",
                    'msg' => "Armada <strong>$plate</strong>" . ($ctr_num ? " membawa <strong>$ctr_num</strong>" : " (Chassis Pengambil)") . " diterima melalui <strong>$lane</strong>. Produk Odoo <strong>Jasa Gate-In Terminal</strong> otomatis LUNAS!"
                        . (!empty($ctr_num) ? " Silakan tetapkan koordinat slot kosong di <strong>Lapangan Yard (Blok $target_block)</strong> sebelum dieksekusi alat berat." : "")
                        . "<br>{$nextBtnHtml}"
                ];
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Gate-In', 'msg' => $e->getMessage()];
            }
        }
    } elseif ($_POST['gate_action'] === 'batch_gate_in') {
        if (isset($pdo)) {
            try {
                $stmtGetQ = $pdo->query("SELECT * FROM trucks WHERE status IN ('scheduled', 'queuing')");
                $batch_list = $stmtGetQ->fetchAll(PDO::FETCH_ASSOC);
                $inPool = ['IN-01', 'IN-02', 'IN-03', 'IN-04', 'IN-05', 'IN-06'];
                $count = 0;
                foreach ($batch_list as $bIdx => $bt) {
                    $b_dest = "Yard Blok " . ($bt['target_block'] ?: 'B');
                    $bLane = !empty($bt['gate_lane'])
                        ? cidp_normalize_gate_lane($bt['gate_lane'], 'IN')
                        : $inPool[$bIdx % count($inPool)];
                    $pdo->prepare("UPDATE trucks SET status = 'in_yard', gate_lane = ?, gate_in_time = NOW(), destination = ? WHERE id = ?")->execute([$bLane, $b_dest, $bt['id']]);
                    if (!empty($bt['container_number'])) {
                        $stmtExC = $pdo->prepare("SELECT id FROM containers WHERE container_number = ? LIMIT 1");
                        $stmtExC->execute([$bt['container_number']]);
                        if ($stmtExC->fetchColumn()) {
                            $pdo->prepare("UPDATE containers SET status = 'in_transit', block = 'GATE', bay = NULL, `row` = NULL, tier = NULL, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")->execute([$bt['container_number']]);
                        } else {
                            $pdo->prepare("INSERT INTO containers (container_number, size_type, status, block, bay, `row`, tier, iso_code, gross_weight_kg, customs_status, gate_in_time) VALUES (?, '40HC', 'in_transit', 'GATE', NULL, NULL, NULL, '45G1', 26000, 'PENDING', NOW())")->execute([$bt['container_number']]);
                        }
                        $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW() WHERE container_number = ? OR truck_plate = ?")->execute([$bt['container_number'], $bt['license_plate']]);
                    }
                    cidp_charge_gate_in_auto_paid($pdo, (string)($bt['container_number'] ?? ''), [
                        'truck_plate'    => (string)$bt['license_plate'],
                        'gate_lane'      => $bLane,
                        'billable_party' => (string)($bt['company'] ?? 'Ekspedisi Batch Gate-In'),
                    ]);
                    $count++;
                }
                get_live_twin_state($pdo, true);
                $gate_alert = [
                    'type' => 'success',
                    'title' => "Batch Gate-In Selesai ($count Armada Menunggu Alokasi Slot Yard)",
                    'msg' => "Seluruh $count armada terjadwal telah melewati 6 lajur Gate-In (`IN-01..IN-06`) dan siap ditetapkan koordinat slotnya oleh Yard Planner!<br><a href='dashboard.php?page=yard' class='inline-flex items-center gap-1.5 mt-2 px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-xs'>Lanjut Tahap 3: Alokasi Slot Kosong di Lapangan Yard &rarr;</a>"
                ];
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Batch Gate-In', 'msg' => $e->getMessage()];
            }
        }
    } elseif ($_POST['gate_action'] === 'reset_demo_queue') {
        if (isset($pdo)) {
            try {
                $resRst = cidp_reset_all_to_pregate($pdo);
                $gate_alert = [
                    'type' => 'success',
                    'title' => 'Terminal Dikosongkan & Dimulai dari Awal (Pre-Gate)',
                    'msg' => htmlspecialchars($resRst['message'])
                ];
            } catch (Exception $e) {
                $gate_alert = ['type' => 'error', 'title' => 'Gagal Reset Antrean', 'msg' => $e->getMessage()];
            }
        }
    }
}

// Ambil antrian truk terjadwal (Pre-Advised / Queuing) untuk Gate In + sinkron booking dari Integrasi API (Zero Re-Entry)
$queuing_trucks = [];
$outbound_ready_containers = [];
try {
    $stmtQ = $pdo->query("SELECT * FROM trucks WHERE status IN ('scheduled', 'queuing') ORDER BY id ASC");
    $queuing_trucks = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

    $seenPlates = [];
    foreach ($queuing_trucks as $qtRow) {
        $seenPlates[strtoupper(trim((string)($qtRow['license_plate'] ?? '')))] = true;
    }

    // Gabungkan otomatis booking SCHEDULED/HOLD_ANOMALY dari tabel preadvice (Tahap 1 Integrasi API) yang belum masuk
    $stmtPaQ = $pdo->query("SELECT * FROM preadvice WHERE status IN ('SCHEDULED','HOLD_ANOMALY') ORDER BY id DESC LIMIT 12");
    foreach ($stmtPaQ->fetchAll(PDO::FETCH_ASSOC) as $paItem) {
        $plKey = strtoupper(trim((string)($paItem['truck_plate'] ?? '')));
        if ($plKey === '' || isset($seenPlates[$plKey])) continue;
        $seenPlates[$plKey] = true;
        $queuing_trucks[] = [
            'id'               => 0,
            'license_plate'    => $paItem['truck_plate'],
            'driver_name'      => $paItem['driver_name'] ?: 'Sopir Pre-Advice EDI',
            'company'          => $paItem['company'] ?: ($paItem['owner_company'] ?: 'Mitra Pelayaran EDI'),
            'mission_type'     => ($paItem['job_type'] ?? 'drop_off') === 'pick_up' ? 'pick_import' : (($paItem['cargo_type'] ?? '') === 'empty' ? 'empty_return' : 'drop_export'),
            'job_type'         => $paItem['job_type'] ?? 'drop_off',
            'container_number' => $paItem['container_number'],
            'cargo_type'       => $paItem['cargo_type'] ?? 'dry',
            'target_block'     => $paItem['target_block'] ?: 'B',
            'weight_gross'     => (float)($paItem['actual_weight_kg'] ?: ($paItem['declared_weight_kg'] ?: 28500)),
            'weight_tare'      => 14000,
            'gate_lane'        => ($paItem['cargo_type'] === 'reefer' || $paItem['cargo_type'] === 'dg') ? 'IN-06' : 'IN-01',
            'pre_gate_code'    => $paItem['pre_gate_code'],
            'anomaly_code'     => $paItem['anomaly_code'] ?? null,
            'anomaly_title'    => $paItem['anomaly_title'] ?? null,
            'resolution_status'=> $paItem['resolution_status'] ?? 'NONE',
        ];
    }

    // Ambil daftar kontainer Impor Isi & Empty Release di Yard untuk Stasiun Gate-Out (Ekspor Isi keluar via Siding Kereta/Manifest, BUKAN dijemput truk consignee!)
    $stmtOutC = $pdo->query("
        SELECT c.*,
               (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1) AS out_plate,
               COALESCE((SELECT t.id FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1), 0) AS out_truck_id,
               (SELECT COUNT(*) FROM billing_invoices b WHERE b.container_number = c.container_number AND b.payment_status <> 'PAID') AS unpaid_cnt,
               ((SELECT COUNT(*) FROM work_orders w WHERE w.container_number = c.container_number AND w.wo_type = 'LOAD_YARD_TO_TRUCK' AND w.status = 'COMPLETED') +
                (SELECT COUNT(*) FROM yard_events ye WHERE ye.container_number = c.container_number AND ye.event_type IN ('LIFT_ON_OUTBOUND','PICKING_OUTBOUND'))) AS lifton_done
        FROM containers c
        WHERE c.status = 'in_yard'
          AND ((c.load_status = 'FULL' AND COALESCE(c.flow_direction, 'IMPORT_FULL') = 'IMPORT_FULL') OR c.load_status = 'EMPTY')
        ORDER BY (c.lifecycle_state IN ('RELEASED','RESERVED')) DESC, c.id DESC
        LIMIT 15
    ");
    $outbound_ready_containers = $stmtOutC->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $queuing_trucks = [];
    $outbound_ready_containers = [];
}

// Ambil data truk dari database untuk telemetri gerbang
$gate_trucks = [];
$total_inbound_today = 0;
$total_outbound_today = 0;
$total_at_gate = 0;
$latest_truck = null;

// Map status kepabeanan & billing per kontainer
$ctr_customs_map = [];
$ctr_billing_map = [];

try {
    $stmt = $pdo->query("SELECT * FROM trucks WHERE status != 'scheduled' ORDER BY COALESCE(gate_out_time, gate_in_time, created_at) DESC LIMIT 20");
    $gate_trucks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($gate_trucks as $gt) {
        if ($gt['status'] === 'at_gate' || $gt['status'] === 'queuing') $total_at_gate++;
        if (!empty($gt['gate_in_time'])) $total_inbound_today++;
        if (!empty($gt['gate_out_time'])) $total_outbound_today++;
    }
    if (!empty($gate_trucks)) {
        $latest_truck = $gate_trucks[0];
    }

    // Ambil data status pabean
    $stmtC = $pdo->query("SELECT container_number, customs_status FROM containers");
    while ($rc = $stmtC->fetch(PDO::FETCH_ASSOC)) {
        $ctr_customs_map[$rc['container_number']] = $rc['customs_status'];
    }

    // Ambil data status billing (PENDING jika ada minimal 1 faktur belum PAID)
    $stmtB = $pdo->query("SELECT container_number, CASE WHEN SUM(CASE WHEN payment_status <> 'PAID' THEN 1 ELSE 0 END) > 0 THEN 'PENDING' ELSE 'PAID' END AS payment_status FROM billing_invoices GROUP BY container_number");
    while ($rb = $stmtB->fetch(PDO::FETCH_ASSOC)) {
        $ctr_billing_map[$rb['container_number']] = $rb['payment_status'];
    }
} catch (Exception $e) {
    $gate_trucks = [];
}

$gate_info = [
    'pic'    => 'Armansyah Muchtarrom',
    'role'   => 'Hardware & Infrastructure Specialist',
    'desc'   => 'Otomasi gerbang masuk/keluar, verifikasi kamera OCR ISO 6346 & ANPR, jembatan timbang 80T SOLAS VGM, dan kontrol palang otomatis terintegrasi.',
    'icon'   => 'fa-door-open',
    'status' => 'Modul Aktif & Terintegrasi Sensor'
];

// Tarik katalog Kontainer, Armada Truk, & Antrean/Anomali Pre-Advice dari MySQL untuk Portal Interactive OCR Dinamis
$ocr_db_containers = [];
$ocr_db_trucks = [];
$ocr_db_preadvice = [];
$ocr_anomaly_count = 0;

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $stmtOcrC = $pdo->query("SELECT id, container_number, iso_code, size_type, cargo_type, seal_number, owner_company, block, bay, `row`, tier, customs_status, gross_weight_kg, status FROM containers ORDER BY id DESC");
        $ocr_db_containers = $stmtOcrC->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $ocr_db_containers = [];
    }
    try {
        $stmtOcrT = $pdo->query("SELECT id, license_plate, driver_name, company, job_type, mission_type, container_number, target_block, do_number, weight_gross, weight_tare, status, gate_lane FROM trucks ORDER BY id DESC");
        $ocr_db_trucks = $stmtOcrT->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $ocr_db_trucks = [];
    }
    try {
        $stmtOcrP = $pdo->query("SELECT * FROM preadvice ORDER BY id ASC");
        $ocr_db_preadvice = $stmtOcrP->fetchAll(PDO::FETCH_ASSOC);
        foreach ($ocr_db_preadvice as $paRow) {
            if (!empty($paRow['anomaly_code'])) {
                $ocr_anomaly_count++;
            }
        }
    } catch (Exception $e) {
        $ocr_db_preadvice = [];
    }
}
$total_ocr_identities = count($ocr_db_containers) + count($queuing_trucks) + $ocr_anomaly_count;
?>

<!-- Alert Feedback Pasca Aksi Gate Outbound Interlock -->
<?php if ($gate_alert): ?>
<div class="mb-4 p-4 rounded-xl border flex items-start space-x-3 animate-fadeIn <?= $gate_alert['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-900' ?>">
    <div class="w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 <?= $gate_alert['type'] === 'success' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700' ?>">
        <i class="fa-solid <?= $gate_alert['type'] === 'success' ? 'fa-check' : 'fa-triangle-exclamation' ?>"></i>
    </div>
    <div class="flex-1 min-w-0">
        <h4 class="text-sm font-bold"><?= $gate_alert['title'] ?></h4>
        <p class="text-xs mt-0.5"><?= $gate_alert['msg'] ?></p>
    </div>
    <button onclick="this.parentElement.remove()" class="text-gray-400 hover:text-gray-600">
        <i class="fa-solid fa-xmark"></i>
    </button>
</div>
<?php endif; ?>

<div class="space-y-2.5 animate-fadeIn pb-12">
    <!-- Header Modul: Compact Executive Style (Aligned with Sidebar) -->
    <div class="bg-white rounded-xl px-3 py-2 shadow-2xs border border-slate-200/80 mb-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-orange-50 border border-orange-200/70 text-orange-600 flex items-center justify-center text-xs shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-door-open"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13px] font-extrabold tracking-tight text-slate-900">Manajemen Gate &amp; Otomasi Infrastruktur</h1>
                    <span class="px-1.5 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded text-[9px] font-bold flex items-center">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1 animate-pulse"></span>Sensor Live
                    </span>
                    <span class="px-1.5 py-0.5 bg-orange-50 text-orange-700 border border-orange-200 rounded text-[9px] font-bold">
                        OCR ISO 6346 &amp; ANPR
                    </span>
                    <span class="px-1.5 py-0.5 bg-blue-50 text-blue-700 border border-blue-200 rounded text-[9px] font-bold">
                        80T SOLAS VGM
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- KPI Micro-Cards (High-Density Executive Grid) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2 mb-2.5">
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between transition-all hover:border-orange-200">
            <div class="min-w-0 pr-2">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Plaza Gate Otomasi</p>
                <div class="flex items-baseline space-x-1.5">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight">6 IN / 4 OUT</h3>
                    <span class="text-[9px] text-emerald-600 font-bold">10 Lajur</span>
                </div>
                <p class="text-[9px] text-slate-500 font-semibold mt-0.5 truncate">4 Timbang VGM 80T • 6 OCR In</p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-[11px] flex-shrink-0 shadow-2xs">
                <i class="fa-solid fa-arrow-right-to-bracket"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between transition-all hover:border-orange-200">
            <div class="min-w-0 pr-2">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Avg Transaction Time</p>
                <div class="flex items-baseline space-x-1.5">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight">28 Detik</h3>
                    <span class="text-[9px] text-emerald-600 font-bold">-37%</span>
                </div>
                <p class="text-[9px] text-slate-500 font-semibold mt-0.5 truncate">Target SOLAS: &lt; 45s / Truk</p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-[11px] flex-shrink-0 shadow-2xs">
                <i class="fa-solid fa-stopwatch"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between transition-all hover:border-orange-200">
            <div class="min-w-0 pr-2">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Arus Armada Gate Live</p>
                <div class="flex items-baseline space-x-1.5">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight"><?= count($queuing_trucks) ?> Antrean</h3>
                    <span class="text-[9px] text-indigo-600 font-bold"><?= $total_inbound_today ?> Masuk</span>
                </div>
                <p class="text-[9px] text-slate-500 font-semibold mt-0.5 truncate"><?= $total_outbound_today ?> Armada Selesai Gate-Out</p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-[11px] flex-shrink-0 shadow-2xs">
                <i class="fa-solid fa-truck-front"></i>
            </div>
        </div>

        <div onclick="switchGateTab('tab-ocr-iso')" class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between transition-all hover:border-orange-300 cursor-pointer" title="Buka Interactive OCR &amp; ISO 6346 Dinamis">
            <div class="min-w-0 pr-2">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Basis Data OCR &amp; VGM</p>
                <div class="flex items-baseline space-x-1.5">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight" id="kpiOcrDbCount"><?= count($ocr_db_containers) ?> Kontainer</h3>
                    <span class="text-[9px] text-rose-600 font-bold">+<?= max(4, $ocr_anomaly_count) ?> Uji Anomali</span>
                </div>
                <p class="text-[9px] text-slate-500 font-semibold mt-0.5 truncate">Sinkron MySQL Real-Time</p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-[11px] flex-shrink-0 shadow-2xs">
                <i class="fa-solid fa-camera-retro"></i>
            </div>
        </div>
    </div>

    <!-- Toolbar Navigasi Tahap & Utilitas Gerbang (Khusus Tahap 3 Gate-In & Tahap 8 Gate-Out) -->
    <div class="bg-white rounded-xl px-3 py-2 border border-slate-200/80 shadow-2xs flex flex-wrap items-center justify-between gap-2 mb-2.5">
        <div class="flex items-center space-x-2">
            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
            <span class="text-[11px] font-bold text-slate-700">Fokus Halaman Ini: <span class="text-[#004b87]">Khusus Eksekusi Trigger Gate-In (Tahap 3) &amp; Pencocokan Gate-Out (Tahap 8)</span></span>
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
            <a href="dashboard.php?page=trucking" class="px-2.5 py-1 bg-[#0170b9] hover:bg-[#004b87] text-white rounded-lg text-[11px] font-bold transition flex items-center space-x-1.5 shadow-2xs" title="Pilih atau jadwalkan armada truk di Tahap 2 Appointment Truk">
                <i class="fa-solid fa-calendar-check text-[10px]"></i>
                <span>&larr; Pilih Armada di Appointment Truk</span>
            </a>
            <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 rounded-lg text-[11px] font-bold transition flex items-center space-x-1.5 shadow-2xs" title="Lanjut ke Tahap 5 Eksekusi Lift-Off / Lift-On Alat Berat">
                <i class="fa-solid fa-gears text-[10px]"></i>
                <span>Tahap 5: Alat Berat &rarr;</span>
            </a>
            <a href="dashboard.php?page=twin&view=gate" class="px-2.5 py-1 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white rounded-lg text-[11px] font-bold transition flex items-center space-x-1.5 shadow-2xs" title="Pantau Gate Automasi di Digital Twin 3D">
                <i class="fa-solid fa-cube text-[10px]"></i>
                <span>Digital Twin 3D</span>
            </a>
            <button onclick="printGateRekap()" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-[11px] font-semibold rounded-lg shadow-2xs transition flex items-center cursor-pointer" title="Cetak Rekapitulasi Arus Gerbang Format Resmi A4">
                <i class="fa-solid fa-print mr-1 text-[#0170b9] text-[10px]"></i> Cetak Rekap Resmi
            </button>
        </div>
    </div>

    <!-- Tab Navigation (3 Sub-Halaman Operasional Fokus: Monitoring Arus, Interactive OCR Dinamis, & DCSA Event Log) -->
    <div class="bg-white rounded-xl p-1 border border-slate-200/80 shadow-2xs flex flex-wrap gap-1 mb-2.5">
        <button onclick="switchGateTab('tab-simulasi')" id="btn-tab-simulasi" class="tab-btn flex-1 min-w-[140px] py-2 px-3 rounded-lg text-xs font-bold transition-all text-white bg-gradient-to-r from-orange-500 to-orange-600 shadow-xs shadow-orange-500/20 flex items-center justify-center space-x-1.5 cursor-pointer">
            <i class="fa-solid fa-tower-broadcast text-[11px]"></i>
            <span>Monitoring Arus Gerbang</span>
        </button>
        <button onclick="switchGateTab('tab-ocr-iso')" id="btn-tab-ocr-iso" class="tab-btn flex-1 min-w-[140px] py-2 px-3 rounded-lg text-xs font-medium transition-all text-slate-600 hover:text-orange-600 hover:bg-orange-50/70 flex items-center justify-center space-x-1.5 cursor-pointer">
            <i class="fa-solid fa-camera-retro text-[11px]"></i>
            <span>Interactive OCR &amp; ISO 6346</span>
        </button>
        <button onclick="switchGateTab('tab-dcsa')" id="btn-tab-dcsa" class="tab-btn flex-1 min-w-[140px] py-2 px-3 rounded-lg text-xs font-medium transition-all text-slate-600 hover:text-orange-600 hover:bg-orange-50/70 flex items-center justify-center space-x-1.5 cursor-pointer">
            <i class="fa-solid fa-satellite-dish text-[11px]"></i>
            <span>DCSA Event Log</span>
        </button>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 1: SIMULASI ALUR GATE & SENSOR INTERAKTIF -->
    <!-- ======================================================================= -->
    <div id="tab-simulasi" class="tab-content space-y-6">
        <!-- ================================================================= -->
        <!-- MEJA VALIDASI GATE & EIR DIGITAL (KHUSUS TAHAP 3 GATE-IN & TAHAP 8 GATE-OUT) -->
        <!-- ================================================================= -->
        <?php
        $gate_in_candidates = [];
        $pickup_chassis_candidates = [];
        $waiting_gate_out_trucks = [];
        $recent_eirs = [];
        $total_pregate_pool = 0;
        $busy_inside_trucks_cnt = 0;
        try {
            $total_pregate_pool = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'expected'")->fetchColumn();
            $gate_in_candidates = $pdo->query("SELECT c.container_number, c.flow_direction, c.load_status, c.cargo_type, c.size_type, c.customs_lane, c.customs_status, c.shipping_line, c.booking_bl_number, c.seal_number, c.gross_weight_kg,
                COALESCE(
                    (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.status IN ('scheduled','queuing') ORDER BY t.id DESC LIMIT 1),
                    (SELECT p.truck_plate FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                    ''
                ) AS expected_plate
                FROM containers c
                WHERE c.status = 'expected'
                ORDER BY (c.flow_direction = 'IMPORT_FULL' AND c.cargo_type = 'dry' AND c.container_number <> 'HLCU7045678') DESC,
                         (c.container_number <> 'HLCU7045678') DESC,
                         c.id ASC
                LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
            if (function_exists('cidp_recommend_smart_slot')) {
                foreach ($gate_in_candidates as &$gcItem) {
                    $recG = cidp_recommend_smart_slot($pdo, $gcItem);
                    $gcItem['rec_block']  = $recG['block'] ?? 'A';
                    $gcItem['rec_code']   = $recG['code'] ?? '';
                    $gcItem['rec_reason'] = $recG['reason'] ?? '';
                }
                unset($gcItem);
            }

            // Kandidat Kontainer di Yard yang SUDAH SIAP dijemput oleh Chassis Kosong saat Gate-In (SPPB+DO+Bayar OK atau Empty AVAILABLE/RESERVED)
            $raw_pickup_pool = $pdo->query("SELECT c.container_number, c.flow_direction, c.load_status, c.cargo_type, c.size_type, c.shipping_line, c.block, c.bay, c.row, c.tier, c.customs_status, c.do_status, c.lifecycle_state, c.hold_flags,
                (SELECT COUNT(*) FROM billing_invoices b WHERE b.container_number = c.container_number AND b.payment_status <> 'PAID') AS unpaid_cnt,
                (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1) AS pickup_plate
                FROM containers c
                WHERE c.status = 'in_yard' AND ((c.load_status = 'FULL' AND c.flow_direction = 'IMPORT_FULL') OR c.load_status = 'EMPTY')
                ORDER BY (c.lifecycle_state IN ('RELEASED','RESERVED')) DESC, c.id ASC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($raw_pickup_pool as $rpp) {
                if (!empty($rpp['pickup_plate'])) continue;
                $isFullP = (($rpp['load_status'] ?? 'FULL') === 'FULL');
                $readyP  = $isFullP
                    ? (($rpp['customs_status'] ?? '') === 'SPPB_CLEARED' && ($rpp['do_status'] ?? '') === 'RELEASED' && (int)($rpp['unpaid_cnt'] ?? 0) === 0)
                    : (in_array($rpp['lifecycle_state'] ?? '', ['RESERVED', 'AVAILABLE'], true) && empty($rpp['hold_flags']));
                if ($readyP) {
                    $rpp['slot_code'] = sprintf('%s-B%02d-R%02d-T%02d', $rpp['block'] ?: 'A', (int)($rpp['bay'] ?: 1), (int)($rpp['row'] ?: 1), (int)($rpp['tier'] ?: 1));
                    $pickup_chassis_candidates[] = $rpp;
                }
            }

            // HANYA truk yang SUDAH 100% SELESAI BONGKAR (Lift-Off / CFS Stripping) atau SUDAH SELESAI MUAT (Lift-On) yang muncul di Gate-Out!
            $waiting_gate_out_trucks = $pdo->query("SELECT t.id, t.license_plate, t.driver_name, t.company, t.job_type, t.mission_type, t.container_number, t.target_block, t.destination, t.status
                FROM trucks t
                WHERE t.status = 'at_gate'
                  AND (
                    (COALESCE(t.job_type, 'drop_off') = 'drop_off'
                     AND (t.container_number IS NULL OR t.container_number = '')
                     AND NOT EXISTS (
                         SELECT 1 FROM work_orders w
                         WHERE w.wo_type = 'UNLOAD_TRUCK_TO_YARD'
                           AND w.status IN ('QUEUED', 'IN_PROGRESS')
                           AND w.notes LIKE CONCAT('%', t.license_plate, '%')
                     ))
                    OR
                    (t.mission_type = 'lcl_pickup'
                     AND t.target_block = 'CFS'
                     AND NOT EXISTS (
                         SELECT 1 FROM cfs_jobs cj
                         WHERE cj.status IN ('IN_PROGRESS', 'PENDING')
                           AND cj.tally_notes LIKE CONCAT('%', t.license_plate, '%')
                     ))
                    OR
                    (t.job_type = 'pick_up'
                     AND COALESCE(t.mission_type, '') <> 'lcl_pickup'
                     AND t.container_number IS NOT NULL AND t.container_number <> ''
                     AND (
                         EXISTS (SELECT 1 FROM work_orders w WHERE w.container_number = t.container_number AND w.wo_type = 'LOAD_YARD_TO_TRUCK' AND w.status = 'COMPLETED')
                         OR EXISTS (SELECT 1 FROM yard_events y WHERE y.container_number = t.container_number AND y.event_type IN ('LIFT_ON_OUTBOUND', 'PICKING_OUTBOUND'))
                     ))
                  )
                ORDER BY t.id DESC
                LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);

            $busy_inside_trucks_cnt = (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE status IN ('in_yard','loading')")->fetchColumn();
            $recent_eirs = $pdo->query("SELECT * FROM gate_eir ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $waiting_gate_out_trucks = [];
        }
        $isTriggerOutUrl = (($_GET['mode'] ?? '') === 'trigger_out');
        $defaultOutPlate = $isTriggerOutUrl ? strtoupper(trim((string)($_GET['plate'] ?? ''))) : '';
        $defaultOutCtr   = $isTriggerOutUrl ? strtoupper(trim((string)($_GET['ctr'] ?? ''))) : '';
        $defaultOutLane  = $isTriggerOutUrl ? trim((string)($_GET['lane'] ?? 'OUT-01')) : 'OUT-01';
        $defaultOutMode  = ($isTriggerOutUrl && $defaultOutCtr === '') ? 'EMPTY_CHASSIS' : 'AUTO';
        if ($defaultOutPlate === '' && !empty($waiting_gate_out_trucks)) {
            $w0 = $waiting_gate_out_trucks[0];
            $isLclPu0 = (($w0['mission_type'] ?? '') === 'lcl_pickup');
            $isDrop0  = (($w0['job_type'] ?? 'drop_off') === 'drop_off');
            $defaultOutPlate = (string)($w0['license_plate'] ?? '');
            $defaultOutCtr   = (!$isDrop0 && !$isLclPu0) ? (string)($w0['container_number'] ?? '') : '';
            $defaultOutMode  = ($isDrop0 || $isLclPu0) ? 'EMPTY_CHASSIS' : 'PICKUP_CONTAINER';
            $defaultOutLane  = $isLclPu0 ? 'OUT-02' : ($isDrop0 ? 'OUT-03' : 'OUT-01');
        }
        ?>
        <div id="gateTriggerSection" class="bg-white rounded-2xl p-5 border border-slate-200 shadow-2xs space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 pb-3 border-b border-slate-100">
                <div>
                    <h3 class="text-base font-extrabold text-slate-900 flex items-center gap-2">
                        <i class="fa-solid fa-bolt text-amber-500"></i>
                        <span>Meja Tunggal Eksekusi Gate (Jalur 1: Gate-In Masuk &bull; Jalur 2: Gate-Out Keluar)</span>
                    </h3>
                    <p class="text-xs text-slate-500">
                        <strong>1 Halaman = 1 Tugas Khusus:</strong> Pilih armada di <a href="dashboard.php?page=trucking" class="font-bold text-[#0170b9] underline">Tahap 2: Appointment Truk</a> &rarr; konfirmasi masuk di <strong>Gate-In</strong> &rarr; bongkar/muat di <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="font-bold text-[#0170b9] underline">Tahap 5: Alat Berat</a> &rarr; setelah selesai otomatis siap <strong>Gate-Out</strong> di sini.
                    </p>
                </div>
                <div class="flex items-center gap-2 shrink-0 flex-wrap">
                    <span class="px-3 py-1.5 rounded-xl bg-blue-50 text-[#004b87] border border-blue-200 text-xs font-extrabold">
                        Siap Gate-In: <?= $total_pregate_pool ?> Box (+<?= count($pickup_chassis_candidates) ?> Siap Jemput)
                    </span>
                    <span class="px-3 py-1.5 rounded-xl bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs font-extrabold">
                        Siap Gate-Out: <?= count($waiting_gate_out_trucks) ?> Truk
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-1 xl:grid-cols-2 gap-4 text-xs">
                <!-- JALUR 1: TRIGGER KONFIRMASI GATE-IN (PENGANTAR MUATAN ATAU CHASSIS PENJEMPUT) -->
                <form onsubmit="submitSmartGateIn(event)" id="sgiTriggerForm" class="p-4 rounded-xl bg-slate-50 border-2 border-slate-200 space-y-3 transition-all">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-extrabold text-[#004b87] uppercase tracking-wide"><i class="fa-solid fa-truck-ramp-box mr-1"></i>Tahap 3 &bull; Trigger Gate-In (ANPR + OCR + EIR)</span>
                        <span class="px-2 py-0.5 rounded bg-blue-100 text-[#004b87] text-[10px] font-bold">IN-01 .. IN-06</span>
                    </div>
                    <?php
                    $firstRec   = $gate_in_candidates[0] ?? [];
                    $defFlowIn  = strtoupper(trim((string)($_GET['flow'] ?? ($firstRec['flow_direction'] ?? 'IMPORT_FULL'))));
                    $defCargoIn = strtolower(trim((string)($_GET['cargo'] ?? ($firstRec['cargo_type'] ?? 'dry'))));
                    $defPlateIn = strtoupper(trim((string)($_GET['plate'] ?? (!empty($firstRec['expected_plate']) ? $firstRec['expected_plate'] : 'B 8001 UIX'))));
                    ?>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Jenis Misi Gate-In *</label>
                            <select id="sgiFlow" onchange="syncSmartGateInPreset()" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-bold">
                                <option value="IMPORT_FULL" <?= $defFlowIn === 'IMPORT_FULL' ? 'selected' : '' ?>>3.1 Pengantar Impor Isi (Yard / CFS)</option>
                                <option value="EXPORT_FULL" <?= $defFlowIn === 'EXPORT_FULL' ? 'selected' : '' ?>>3.2 Pengantar Ekspor Isi (Blok C / CFS)</option>
                                <option value="EMPTY_RETURN" <?= $defFlowIn === 'EMPTY_RETURN' ? 'selected' : '' ?>>3.3 Return Kontainer Kosong (Blok EMPTY)</option>
                                <option value="PICKUP_CHASSIS" <?= $defFlowIn === 'PICKUP_CHASSIS' ? 'selected' : '' ?>>3.4 Masuk Chassis Kosong (Jemput Box)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Tipe Kargo &amp; Lajur Masuk *</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <select id="sgiCargo" onchange="syncSmartGateRulePreview()" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-bold">
                                    <option value="dry" <?= $defCargoIn === 'dry' ? 'selected' : '' ?>>Dry (Umum)</option>
                                    <option value="lcl" <?= $defCargoIn === 'lcl' ? 'selected' : '' ?>>LCL — Bongkar di Gudang</option>
                                    <option value="lcl_pickup" <?= $defCargoIn === 'lcl_pickup' ? 'selected' : '' ?>>LCL — Ambil Barang di Gudang</option>
                                    <option value="reefer" <?= $defCargoIn === 'reefer' ? 'selected' : '' ?>>Reefer (380V)</option>
                                    <option value="dg" <?= $defCargoIn === 'dg' ? 'selected' : '' ?>>DG (Hazard)</option>
                                    <option value="empty" <?= $defCargoIn === 'empty' ? 'selected' : '' ?>>Empty (Kosong)</option>
                                </select>
                                <select id="sgiLane" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold text-[#004b87]">
                                    <?php foreach ($inbound_lanes_list as $il): ?>
                                        <option value="<?= htmlspecialchars($il['code']) ?>"><?= htmlspecialchars($il['code']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label id="sgiCtrLabel" class="block text-[10px] font-bold text-slate-600 mb-1">Pilih / Ketik No. Kontainer (OCR) *</label>
                            <input type="text" id="sgiCtr" list="sgiCtrList" onchange="fillFromExpected(this.value)" required value="<?= htmlspecialchars($_GET['ctr'] ?? ($firstRec['container_number'] ?? '')) ?>" placeholder="ONEU8011223" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase">
                            <datalist id="sgiCtrList">
                                <?php foreach ($gate_in_candidates as $gc): ?>
                                    <option value="<?= htmlspecialchars($gc['container_number']) ?>">
                                        <?= htmlspecialchars($gc['flow_direction'] . ' • ' . strtoupper($gc['cargo_type'] ?? 'dry') . ' • ' . $gc['shipping_line']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Plat Truk Masuk (ANPR) *</label>
                            <input type="text" id="sgiPlate" required value="<?= htmlspecialchars($defPlateIn) ?>" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase font-bold">
                        </div>
                        <div class="sgi-dropoff-only">
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">No. Booking / B/L</label>
                            <input type="text" id="sgiDoc" value="<?= htmlspecialchars($_GET['doc'] ?? ($gate_in_candidates[0]['booking_bl_number'] ?? 'BL-ONEU-880104')) ?>" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase">
                        </div>
                        <div class="sgi-dropoff-only">
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Berat Bruto (kg) &amp; Seal</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <input type="number" id="sgiVgm" value="<?= (int)($_GET['wt'] ?? ($gate_in_candidates[0]['gross_weight_kg'] ?? 21400)) ?>" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono">
                                <input type="text" id="sgiSeal" value="<?= htmlspecialchars($_GET['seal'] ?? ($gate_in_candidates[0]['seal_number'] ?? 'SL-ONEU-1101')) ?>" placeholder="No. Seal" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase">
                            </div>
                        </div>
                        <div class="sgi-dropoff-only">
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Kondisi Fisik EIR &amp; Kebersihan</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <select id="sgiStruct" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                                    <option value="GOOD">Fisik Baik</option>
                                    <option value="DAMAGED">Rusak / Penyok</option>
                                </select>
                                <select id="sgiClean" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                                    <option value="CLEAN">Bersih</option>
                                    <option value="DIRTY_STAINED">Kotor / Bau</option>
                                </select>
                            </div>
                        </div>
                        <div class="sgi-dropoff-only">
                            <label class="block text-[10px] font-bold text-slate-600 mb-1">Penanggung Biaya / Catatan EIR</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <select id="sgiLiable" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                                    <option value="NONE">Aman (Nihil)</option>
                                    <option value="CONSIGNEE">Consignee</option>
                                    <option value="TRUCKING">Trucking</option>
                                    <option value="SHIPPING_LINE">Shipping Line</option>
                                </select>
                                <input type="text" id="sgiNotes" placeholder="Catatan EIR" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
                            </div>
                        </div>
                    </div>
                    <?php $firstRec = $gate_in_candidates[0] ?? []; ?>
                    <div id="sgiRuleDetectBox" class="p-2.5 rounded-xl bg-blue-50/90 border border-blue-200 text-[11px] text-[#004b87] space-y-0.5">
                        <div class="font-extrabold flex items-center justify-between gap-2">
                            <span><i class="fa-solid fa-route mr-1 text-[#0170b9]"></i>Tujuan Setelah Gate-In: <span id="sgiRuleZone"><?= htmlspecialchars(($firstRec['rec_block'] ?? 'A') === 'CFS' ? 'Gudang CFS (Stripping LCL)' : ('Yard Blok ' . ($firstRec['rec_block'] ?? 'A'))) ?></span></span>
                            <span id="sgiRuleSlot" class="px-2 py-0.5 rounded bg-white border border-blue-200 font-mono text-[10px] text-emerald-700"><?= htmlspecialchars($firstRec['rec_code'] ?? '-') ?></span>
                        </div>
                        <div id="sgiRuleReason" class="text-[10.5px] text-slate-600"><?= htmlspecialchars($firstRec['rec_reason'] ?? 'Sistem menerbitkan Work Order Lift-Off / Lift-On ke Alat Berat setelah Gate-In.') ?></div>
                    </div>
                    <div class="px-3 py-2 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-between gap-2 text-[10.5px] text-emerald-900">
                        <span><i class="fa-solid fa-circle-check text-emerald-600 mr-1"></i><strong>Odoo Billing Gate-In:</strong> Otomatis Charge &amp; <strong>LUNAS</strong> Produk <code>[SRV-GATE-IN] Jasa Gate-In Terminal</code></span>
                        <span class="font-mono font-extrabold text-emerald-700 shrink-0">Rp 50.000 (+PPN)</span>
                    </div>
                    <button type="submit" id="btnTriggerGateInConfirm" class="w-full py-2.5 rounded-xl bg-gradient-to-r from-[#004b87] to-[#0170b9] hover:from-[#01589c] hover:to-[#0284c7] text-white font-extrabold transition cursor-pointer flex items-center justify-center gap-1.5 shadow-sm">
                        <i class="fa-solid fa-bolt text-amber-300"></i>
                        <span>Trigger Konfirmasi Gate-In (Auto-Paid Odoo) &rarr;</span>
                    </button>
                </form>

                <!-- JALUR 2: TRIGGER KONFIRMASI & PENCOCOKAN GATE-OUT (HANYA TRUK YANG SUDAH SELESAI BONGKAR / MUAT) -->
                <div id="stasiunGateOut" class="p-4 rounded-xl bg-emerald-50/40 border-2 border-emerald-200 space-y-3 flex flex-col justify-between">
                    <div class="space-y-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <span class="font-extrabold text-emerald-900 uppercase tracking-wide"><i class="fa-solid fa-door-open mr-1 text-emerald-600"></i>Tahap 8 &bull; Trigger Pencocokan Gate-Out</span>
                            <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 border border-emerald-300 text-[10px] font-extrabold">Gate-Out Rp 0 (Bebas Biaya)</span>
                        </div>

                        <!-- FORM UTAMA TRIGGER GATE-OUT -->
                        <form onsubmit="submitTopGateOutForm(event)" id="sgoTriggerForm" class="p-3 rounded-xl bg-white border border-emerald-200 shadow-2xs space-y-2.5 transition-all">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                <div class="sm:col-span-2">
                                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Pilih Armada yang Sudah Selesai Bongkar / Muat (Siap Gate-Out)</label>
                                    <select id="sgoQuickSelect" onchange="applySgoQuickSelect(this.value)" class="w-full px-2.5 py-1.5 rounded-lg bg-slate-50 border border-slate-200 font-semibold text-slate-800">
                                        <option value="">-- <?= count($waiting_gate_out_trucks) > 0 ? ('Pilih dari ' . count($waiting_gate_out_trucks) . ' Truk Siap Gate-Out') : 'Belum ada truk selesai bongkar/muat di Gate-Out' ?> --</option>
                                        <?php foreach ($waiting_gate_out_trucks as $wt):
                                            $isLclPu = (($wt['mission_type'] ?? '') === 'lcl_pickup');
                                            $isPu    = (($wt['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclPu;
                                            $wMode   = $isPu ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
                                            $wCtr    = $isPu ? (string)($wt['container_number'] ?? '') : '';
                                            $wLane   = $isLclPu ? 'OUT-02' : ($isPu ? 'OUT-01' : 'OUT-03');
                                            $wVal    = $wt['license_plate'] . '|' . $wCtr . '|' . $wMode . '|' . $wLane;
                                        ?>
                                            <option value="<?= htmlspecialchars($wVal) ?>">
                                                <?= htmlspecialchars($wt['license_plate']) ?> &bull; <?= $isLclPu ? 'Selesai Ambil Kargo LCL (Siap Keluar)' : ($isPu ? ('Selesai Lift-On Box ' . $wCtr) : 'Selesai Bongkar (Keluar Chassis Kosong)') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Plat Truk Keluar (Sensor ANPR) *</label>
                                    <input type="text" id="sgoPlate" required value="<?= htmlspecialchars($defaultOutPlate) ?>" placeholder="Muncul setelah Lift-Off / Lift-On selesai" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-emerald-300 font-mono font-extrabold uppercase text-slate-900">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Mode Keluar &amp; Lajur OUT *</label>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        <select id="sgoMode" onchange="syncSgoModeHint()" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-bold text-slate-800">
                                            <option value="AUTO" <?= $defaultOutMode === 'AUTO' ? 'selected' : '' ?>>Deteksi Auto</option>
                                            <option value="PICKUP_CONTAINER" <?= $defaultOutMode === 'PICKUP_CONTAINER' ? 'selected' : '' ?>>Bawa Kontainer</option>
                                            <option value="EMPTY_CHASSIS" <?= $defaultOutMode === 'EMPTY_CHASSIS' ? 'selected' : '' ?>>Kosong / Bawa LCL</option>
                                        </select>
                                        <select id="sgoLane" class="w-full px-2 py-1.5 rounded-lg bg-white border border-emerald-300 font-mono font-bold text-emerald-900">
                                            <?php foreach ($outbound_lanes_list as $ol): ?>
                                                <option value="<?= htmlspecialchars($ol['code']) ?>" <?= $defaultOutLane === $ol['code'] ? 'selected' : '' ?>><?= htmlspecialchars($ol['code']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="block text-[10px] font-bold text-slate-600 mb-1">No. Kontainer Dibawa Keluar (OCR Gate-Out — kosongkan bila keluar chassis kosong / kargo LCL)</label>
                                    <input type="text" id="sgoCtr" value="<?= htmlspecialchars($defaultOutCtr) ?>" placeholder="Kosong bila selesai bongkar atau keluar bawa kargo LCL" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase text-indigo-800">
                                </div>
                            </div>
                            <button type="submit" id="btnTriggerGateOutConfirm" class="w-full py-2.5 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white font-extrabold transition cursor-pointer flex items-center justify-center gap-1.5 shadow-sm">
                                <i class="fa-solid fa-door-open text-amber-200"></i>
                                <span>Trigger Pencocokan &amp; Buka Palang Gate-Out (Rp 0) &rarr;</span>
                            </button>
                        </form>

                        <!-- DAFTAR MURNI TRUK YANG SUDAH SELESAI BONGKAR/MUAT & SIAP KELUAR -->
                        <div class="overflow-x-auto max-h-44 bg-white rounded-lg border border-slate-200">
                            <table class="w-full text-left border-collapse text-[11px]">
                                <thead class="bg-slate-100 text-slate-600 text-[9.5px] uppercase">
                                    <tr>
                                        <th class="py-1.5 px-2.5">Truk Siap Keluar</th>
                                        <th class="py-1.5 px-2.5">Status Muatan &amp; Lajur</th>
                                        <th class="py-1.5 px-2.5 text-right">Konfirmasi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php if (empty($waiting_gate_out_trucks)): ?>
                                        <tr>
                                            <td colspan="3" class="py-4 px-3 text-center text-slate-500 leading-relaxed">
                                                <div class="font-bold text-slate-700">Belum ada armada menunggu di Gate-Out.</div>
                                                <div class="text-[10.5px] text-slate-500 mt-0.5">Truk hanya muncul di sini <strong>setelah selesai bongkar/ambil (Lift-Off / Rampa LCL)</strong> atau <strong>selesai Lift-On</strong>.</div>
                                            </td>
                                        </tr>
                                    <?php else: foreach ($waiting_gate_out_trucks as $wTrk):
                                        $isLclPuRow = (($wTrk['mission_type'] ?? '') === 'lcl_pickup');
                                        $isPuOut    = (($wTrk['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclPuRow;
                                        $outCtr     = $isPuOut ? (string)($wTrk['container_number'] ?? '') : '';
                                        $outLane    = $isLclPuRow ? 'OUT-02' : ($isPuOut ? 'OUT-01' : 'OUT-03');
                                        $outMode    = $isPuOut ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
                                    ?>
                                    <tr class="bg-emerald-50/30 hover:bg-emerald-50/70">
                                        <td class="py-1.5 px-2.5 font-mono">
                                            <div class="font-extrabold text-slate-900"><?= htmlspecialchars($wTrk['license_plate']) ?></div>
                                            <span class="text-[9.5px] font-sans font-semibold text-slate-500"><?= htmlspecialchars($wTrk['company'] ?: 'Armada Terdaftar') ?></span>
                                        </td>
                                        <td class="py-1.5 px-2.5 text-[10px]">
                                            <?php if ($isLclPuRow): ?>
                                                <span class="font-bold text-cyan-800"><i class="fa-solid fa-boxes-packing mr-1"></i>Selesai Ambil Kargo LCL (<?= $outLane ?>)</span>
                                            <?php elseif ($isPuOut): ?>
                                                <span class="font-bold text-indigo-700"><i class="fa-solid fa-box mr-1"></i>Selesai Lift-On: <?= htmlspecialchars($outCtr) ?> (<?= $outLane ?>)</span>
                                            <?php else: ?>
                                                <span class="font-bold text-emerald-700"><i class="fa-solid fa-check-circle mr-1"></i>Selesai Bongkar &bull; Chassis Kosong (<?= $outLane ?>)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-1.5 px-2.5 text-right whitespace-nowrap">
                                            <button type="button" onclick="submitSmartGateOut('<?= htmlspecialchars($outCtr, ENT_QUOTES) ?>', '<?= htmlspecialchars($wTrk['license_plate'], ENT_QUOTES) ?>', this, '<?= $outLane ?>', '<?= $outMode ?>')" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10px] cursor-pointer">
                                                Trigger Gate-Out
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($busy_inside_trucks_cnt > 0): ?>
                        <div class="px-3 py-2 rounded-xl bg-amber-50/90 border border-amber-200 flex flex-wrap items-center justify-between gap-2 text-[10.5px] text-amber-900">
                            <span><i class="fa-solid fa-gears text-amber-600 mr-1"></i><strong><?= $busy_inside_trucks_cnt ?> truk</strong> sedang proses bongkar/muat di dalam terminal (belum tampil di Gate-Out sampai selesai).</span>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2 py-0.5 rounded bg-amber-600 hover:bg-amber-700 text-white font-extrabold">Ke Alat Berat &rarr;</a>
                                <a href="dashboard.php?page=cfs" class="px-2 py-0.5 rounded bg-white hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold">Gudang CFS &rarr;</a>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="pt-2 border-t border-emerald-200/70 text-[10.5px] text-slate-600 flex items-center justify-between">
                        <span><strong>EIR Digital Terkini:</strong> <?= !empty($recent_eirs) ? htmlspecialchars($recent_eirs[0]['eir_number'] . ' (' . $recent_eirs[0]['container_number'] . ' • ' . $recent_eirs[0]['direction'] . ')') : 'Belum ada EIR' ?></span>
                        <span class="font-mono font-bold text-[#004b87]"><?= count($recent_eirs) ?> EIR</span>
                    </div>
                </div>
            </div>
        </div>
        <script>
        window.EXPECTED_GATE_MAP = <?= json_encode($gate_in_candidates, JSON_UNESCAPED_UNICODE) ?>;
        window.PICKUP_READY_GATE_MAP = <?= json_encode($pickup_chassis_candidates, JSON_UNESCAPED_UNICODE) ?>;
        window.rebuildSgiDatalist = function(flowMode) {
            const dl = document.getElementById('sgiCtrList');
            const lbl = document.getElementById('sgiCtrLabel');
            if (!dl) return;
            const isPickup = (String(flowMode || '').toUpperCase() === 'PICKUP_CHASSIS');
            document.querySelectorAll('.sgi-dropoff-only').forEach(el => el.classList.toggle('opacity-50', isPickup));
            if (lbl) lbl.textContent = isPickup ? 'Pilih Kontainer di Yard yang Akan Dijemput *' : 'Pilih / Ketik No. Kontainer Masuk (OCR) *';
            const src = isPickup ? (window.PICKUP_READY_GATE_MAP || []) : (window.EXPECTED_GATE_MAP || []);
            dl.innerHTML = src.map(item => {
                const sub = isPickup
                    ? ('SIAP JEMPUT • Slot ' + (item.slot_code || item.block || 'A') + ' • ' + (item.load_status || 'FULL'))
                    : ((item.flow_direction || '') + ' • ' + String(item.cargo_type || 'dry').toUpperCase() + ' • ' + (item.shipping_line || ''));
                return '<option value="' + String(item.container_number || '').replace(/"/g, '&quot;') + '">' + sub + '</option>';
            }).join('');
        };
        window.syncSmartGateRulePreview = function() {
            const cargo = (document.getElementById('sgiCargo')?.value || 'dry').toLowerCase();
            const flow  = (document.getElementById('sgiFlow')?.value || 'IMPORT_FULL').toUpperCase();
            const laneEl = document.getElementById('sgiLane');
            const zEl = document.getElementById('sgiRuleZone');
            const sEl = document.getElementById('sgiRuleSlot');
            const rEl = document.getElementById('sgiRuleReason');
            if (flow === 'PICKUP_CHASSIS') {
                const ctrNow = (document.getElementById('sgiCtr')?.value || '').trim().toUpperCase();
                const foundPu = (window.PICKUP_READY_GATE_MAP || []).find(x => x.container_number === ctrNow);
                if (zEl) zEl.textContent = 'Jemput Kontainer di Yard (' + (foundPu ? ('Slot ' + foundPu.slot_code) : 'Tahap 5 Lift-On') + ')';
                if (sEl) sEl.textContent = foundPu ? foundPu.slot_code : 'WO Lift-On';
                if (rEl) rEl.textContent = 'Chassis kosong masuk Gate-In -> lanjut Tahap 5 Alat Berat untuk Lift-On -> setelah terangkat otomatis siap Gate-Out.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-04';
            } else if (flow === 'EMPTY_RETURN' || cargo === 'empty') {
                if (zEl) zEl.textContent = 'Yard Blok EMPTY (Depo Kosong)';
                if (rEl) rEl.textContent = 'Kontainer kosong dipartisi ke Blok EMPTY -> lanjut Lift-Off oleh Operator RS-04.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-05';
            } else if (cargo === 'lcl_pickup') {
                if (zEl) zEl.textContent = 'Gudang LCL (Ambil Barang Rampa D1–D5)';
                if (rEl) rEl.textContent = 'Truk langsung masuk ke Rampa Gudang LCL (HW-06) untuk memuat barang -> setelah selesai siap Gate-Out.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-02';
            } else if (cargo === 'lcl') {
                if (zEl) zEl.textContent = 'Gudang LCL (Bongkar Barang Rampa D1–D5)';
                if (rEl) rEl.textContent = 'Kargo LCL diarahkan ke Rampa Gudang LCL -> setelah bongkar selesai truk siap Gate-Out & muatan siap diambil.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-02';
            } else if (cargo === 'reefer') {
                if (zEl) zEl.textContent = 'Yard Blok REEFER (380V Cold-Chain)';
                if (rEl) rEl.textContent = 'Reefer diarahkan ke Blok REEFER -> lanjut Lift-Off oleh Operator RS-03.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-06';
            } else if (cargo === 'dg') {
                if (zEl) zEl.textContent = 'Yard Blok DG (Hazard IMDG)';
                if (rEl) rEl.textContent = 'Kargo berbahaya IMDG ke Blok DG -> lanjut Lift-Off oleh Operator RS-02.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-06';
            } else if (flow === 'EXPORT_FULL') {
                if (zEl) zEl.textContent = 'Yard Blok C (Ekspor / Siding KA)';
                if (rEl) rEl.textContent = 'Kontainer Ekspor ke Blok C -> lanjut Lift-Off di Tahap 5 Alat Berat.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-01';
            } else {
                if (zEl) zEl.textContent = 'Yard Blok A (Laden Impor)';
                if (rEl) rEl.textContent = 'Penumpukan yard standar -> lanjut Lift-Off di Tahap 5 Alat Berat.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-01';
            }
        };
        window.fillFromExpected = function(val) {
            const cleanVal = String(val || '').toUpperCase().trim();
            const curFlow = (document.getElementById('sgiFlow')?.value || 'IMPORT_FULL').toUpperCase();
            if (curFlow === 'PICKUP_CHASSIS') {
                window.syncSmartGateRulePreview();
                return;
            }
            const list = window.EXPECTED_GATE_MAP || [];
            const found = list.find(x => x.container_number === cleanVal);
            if (!found) return;
            document.getElementById('sgiFlow').value = found.flow_direction || 'IMPORT_FULL';
            const isPuDoc = String(found.booking_bl_number || '').toUpperCase().startsWith('LCL-AMB');
            if (document.getElementById('sgiCargo')) document.getElementById('sgiCargo').value = isPuDoc ? 'lcl_pickup' : (found.cargo_type || 'dry').toLowerCase();
            if (found.expected_plate && document.getElementById('sgiPlate')) {
                document.getElementById('sgiPlate').value = found.expected_plate;
            }
            document.getElementById('sgiDoc').value = found.booking_bl_number || '';
            document.getElementById('sgiSeal').value = found.seal_number || '';
            document.getElementById('sgiVgm').value = Math.round(parseFloat(found.gross_weight_kg || 20000));
            const zEl = document.getElementById('sgiRuleZone');
            const sEl = document.getElementById('sgiRuleSlot');
            const rEl = document.getElementById('sgiRuleReason');
            if (zEl) zEl.textContent = isPuDoc ? 'Gudang LCL (Ambil Barang Rampa D1–D5)' : ((found.rec_block === 'CFS') ? 'Gudang LCL (Bongkar Rampa D1–D5)' : ('Yard Blok ' + (found.rec_block || 'A')));
            if (sEl) sEl.textContent = found.rec_code || 'Rampa D1–D5';
            if (rEl) rEl.textContent = isPuDoc ? 'Truk pengambil barang LCL otomatis menuju Rampa D1–D5.' : (found.rec_reason || 'Aturan sistem mendeteksi tujuan penempatan otomatis saat Gate-In.');
            window.syncSmartGateRulePreview();
        };
        window.syncSmartGateInPreset = function() {
            const fl = (document.getElementById('sgiFlow')?.value || 'IMPORT_FULL').toUpperCase();
            window.rebuildSgiDatalist(fl);
            if (fl === 'PICKUP_CHASSIS') {
                const puList = window.PICKUP_READY_GATE_MAP || [];
                if (puList.length > 0 && document.getElementById('sgiCtr')) {
                    document.getElementById('sgiCtr').value = puList[0].container_number;
                }
                window.syncSmartGateRulePreview();
                return;
            }
            const list = window.EXPECTED_GATE_MAP || [];
            const match = list.find(x => x.flow_direction === fl);
            if (match) {
                document.getElementById('sgiCtr').value = match.container_number;
                window.fillFromExpected(match.container_number);
            } else {
                window.syncSmartGateRulePreview();
            }
        };
        window.submitSmartGateIn = function(ev) {
            ev.preventDefault();
            const ctr = document.getElementById('sgiCtr').value.trim().toUpperCase();
            const fl  = document.getElementById('sgiFlow').value;
            const crg = document.getElementById('sgiCargo')?.value || 'dry';
            const ln  = document.getElementById('sgiLane')?.value || 'IN-01';
            const pl  = document.getElementById('sgiPlate').value.trim().toUpperCase();
            if (fl === 'PICKUP_CHASSIS') {
                return window.cidpTriggerAction({
                    title: 'Konfirmasi Gate-In Chassis Penjemput (' + ln + ')',
                    target: pl + ' • Jemput ' + ctr,
                    message: 'Masukkan Truk Chassis Kosong ' + pl + ' lewat ' + ln + ' untuk mengambil kontainer ' + ctr + ' di Yard (Auto-Paid Jasa Gate-In Odoo & terbitkan WO Lift-On ke Alat Berat)?',
                    confirmText: 'Ya, Trigger Masuk Chassis',
                    cancelText: 'Batal',
                    btn: ev.submitter,
                    payload: {
                        action: 'gate_in_pickup_chassis',
                        container_number: ctr,
                        truck_plate: pl
                    }
                });
            }
            return window.cidpTriggerAction({
                title: 'Konfirmasi Trigger Gate-In (' + ln + ')',
                target: pl + ' • ' + ctr + ' (' + fl + '/' + crg.toUpperCase() + ')',
                message: 'Cocokkan ANPR & OCR lalu buka palang masuk ' + ln + ' untuk ' + pl + ' membawa ' + ctr + ' (Auto-Paid Jasa Gate-In Odoo)?',
                confirmText: 'Ya, Trigger Masuk',
                cancelText: 'Batal',
                btn: ev.submitter,
                payload: {
                    action: 'gate_in_smart',
                    flow_direction: fl,
                    cargo_type: crg,
                    gate_lane: ln,
                    container_number: ctr,
                    ocr_container_number: ctr,
                    truck_plate: pl,
                    booking_bl_number: document.getElementById('sgiDoc').value,
                    vgm_weight_kg: document.getElementById('sgiVgm').value,
                    seal_number: document.getElementById('sgiSeal').value,
                    structural_condition: document.getElementById('sgiStruct').value,
                    cleanliness_condition: document.getElementById('sgiClean').value,
                    liable_party: document.getElementById('sgiLiable').value,
                    damage_notes: document.getElementById('sgiNotes').value
                }
            });
        };
        window.loadGateOutTriggerMatch = function(ctrNo, puPlate, outLane) {
            const box = document.getElementById('sgoTriggerForm');
            const cIn = document.getElementById('sgoCtr');
            const pIn = document.getElementById('sgoPlate');
            const lIn = document.getElementById('sgoLane');
            const mIn = document.getElementById('sgoMode');
            if (cIn) cIn.value = String(ctrNo || '').toUpperCase();
            if (pIn) pIn.value = String(puPlate || '').toUpperCase();
            if (lIn && outLane) lIn.value = outLane;
            if (mIn) mIn.value = ctrNo ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
            if (box) {
                box.classList.add('ring-2', 'ring-emerald-500');
                box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                setTimeout(() => box.classList.remove('ring-2', 'ring-emerald-500'), 4500);
            }
        };
        window.applySgoQuickSelect = function(rawVal) {
            if (!rawVal) return;
            const parts = String(rawVal).split('|');
            const plate = (parts[0] || '').trim().toUpperCase();
            const ctr   = (parts[1] || '').trim().toUpperCase();
            const mode  = (parts[2] || 'AUTO').trim().toUpperCase();
            const lane  = (parts[3] || 'OUT-01').trim().toUpperCase();
            if (document.getElementById('sgoPlate')) document.getElementById('sgoPlate').value = plate;
            if (document.getElementById('sgoCtr'))   document.getElementById('sgoCtr').value = ctr;
            if (document.getElementById('sgoMode'))  document.getElementById('sgoMode').value = mode;
            if (document.getElementById('sgoLane'))  document.getElementById('sgoLane').value = lane;
        };
        window.syncSgoModeHint = function() {
            const m = document.getElementById('sgoMode')?.value || 'AUTO';
            const cEl = document.getElementById('sgoCtr');
            const lEl = document.getElementById('sgoLane');
            if (m === 'EMPTY_CHASSIS') {
                if (cEl) cEl.value = '';
                if (lEl) lEl.value = 'OUT-03';
            }
        };
        window.submitTopGateOutForm = function(ev) {
            ev.preventDefault();
            const pl   = (document.getElementById('sgoPlate')?.value || '').trim().toUpperCase();
            const ctr  = (document.getElementById('sgoCtr')?.value || '').trim().toUpperCase();
            const mode = (document.getElementById('sgoMode')?.value || 'AUTO').trim().toUpperCase();
            const ln   = (document.getElementById('sgoLane')?.value || 'OUT-01').trim().toUpperCase();
            return window.submitSmartGateOut(ctr, pl, ev.submitter, ln, mode);
        };
        window.submitSmartGateOut = function(ctrNo, puPlate, btn, outLane, exitMode) {
            const laneUse = outLane || (ctrNo ? 'OUT-01' : 'OUT-03');
            const modeUse = exitMode || (ctrNo ? 'AUTO' : 'EMPTY_CHASSIS');
            const isEmptyExit = (modeUse === 'EMPTY_CHASSIS' || !ctrNo);
            return window.cidpTriggerAction({
                title: 'Trigger Pencocokan & Buka Palang Gate-Out (' + laneUse + ')',
                target: (puPlate || 'Truk') + (ctrNo ? (' • ' + ctrNo) : ' • Chassis Kosong'),
                message: isEmptyExit
                    ? ('Cocokkan sensor ANPR Plat (' + (puPlate || 'Auto') + ') yang sudah selesai bongkar untuk keluar sebagai Chassis Kosong lewat ' + laneUse + ' (Gate-Out Rp 0 / Bebas Biaya)?')
                    : ('Cocokkan ANPR Plat (' + (puPlate || 'Auto') + '), OCR Kontainer (' + ctrNo + '), SPPB + D/O + Billing, lalu buka palang keluar ' + laneUse + ' (Gate-Out Rp 0)?'),
                tone: 'primary',
                confirmText: 'Ya, Cocokkan & Buka Palang OUT',
                cancelText: 'Batal',
                btn: btn,
                payload: {
                    action: 'gate_out_smart',
                    container_number: ctrNo || '',
                    ocr_container_number: ctrNo || '',
                    truck_plate: puPlate || '',
                    gate_out_lane: laneUse,
                    exit_mode: modeUse
                }
            });
        };
        </script>

        <?php
        $gate_snapshot = get_live_twin_state($pdo, false);
        $gate_live_lanes = $gate_snapshot['physical']['gate']['lanes'] ?? [];
        ?>
        <!-- Live Gate Plaza 10-Lane Telemetry Console (6 Gate-In + 4 Gate-Out) -->
        <div class="bg-white rounded-2xl p-5 border border-slate-200/90 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div class="flex items-center gap-2.5">
                    <span class="w-9 h-9 rounded-xl bg-blue-50 text-[#0170b9] border border-blue-200 flex items-center justify-center text-sm">
                        <i class="fa-solid fa-road"></i>
                    </span>
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900">Monitor Telemetri Plaza Gate 10 Lajur (6 Gate-In &amp; 4 Gate-Out)</h3>
                        <p class="text-[11px] text-slate-500">Status palang barrier, kamera ANPR/OCR ISO 6346, serta beban VGM SOLAS 80T secara real-time per lajur.</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                    <button type="button" onclick="filterGateLaneCards('all')" data-lane-filter="all" class="gate-lane-filter-btn px-2.5 py-1 rounded-lg bg-[#0170b9] text-white font-bold cursor-pointer">Semua (10)</button>
                    <button type="button" onclick="filterGateLaneCards('IN')" data-lane-filter="IN" class="gate-lane-filter-btn px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 hover:bg-sky-50 hover:text-sky-700 font-bold cursor-pointer">6 Gate-In (IN-01..06)</button>
                    <button type="button" onclick="filterGateLaneCards('OUT')" data-lane-filter="OUT" class="gate-lane-filter-btn px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 hover:bg-orange-50 hover:text-orange-700 font-bold cursor-pointer">4 Gate-Out (OUT-01..04)</button>
                    <button type="button" onclick="refreshGateLanesLive()" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold cursor-pointer" title="Segarkan State Live 10 Lajur">
                        <i class="fa-solid fa-rotate mr-1"></i>Sync
                    </button>
                </div>
            </div>

            <div id="gateTenLaneGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <?php foreach ($gate_lanes_catalog as $code => $meta):
                    $lst = $gate_live_lanes[$code] ?? [];
                    $isIn = ($meta['direction'] === 'IN');
                    $isOpen = (($lst['barrier'] ?? 'CLOSED') === 'OPEN');
                    $plateTxt = !empty($lst['truck_plate']) ? $lst['truck_plate'] : ($isIn ? ($code === 'IN-01' && !empty($latest_truck['license_plate']) ? $latest_truck['license_plate'] : 'Siaga ANPR') : 'Siaga SPPB');
                    $ctrTxt = !empty($lst['container_number']) ? $lst['container_number'] : 'Menunggu Truk';
                    $wtKg = (float)($lst['weight_kg'] ?? 0);
                    $wtTxt = !empty($meta['has_weighbridge']) ? ($wtKg > 0 ? number_format($wtKg, 0, ',', '.') . ' kg' : '0 kg (Zeroed)') : 'Auto Bypass';
                    $borderCls = $isOpen
                        ? 'border-emerald-400 bg-gradient-to-b from-emerald-50/70 to-white ring-1 ring-emerald-200'
                        : ($isIn ? 'border-sky-200/90 bg-gradient-to-b from-sky-50/40 to-white hover:border-sky-400' : 'border-orange-200/90 bg-gradient-to-b from-orange-50/40 to-white hover:border-orange-400');
                    $badgeCls = $isOpen ? 'bg-emerald-100 text-emerald-800 border-emerald-300' : ($isIn ? 'bg-sky-100 text-sky-800 border-sky-200' : 'bg-orange-100 text-orange-800 border-orange-200');
                    $dotCls = $isOpen ? 'bg-emerald-500 animate-ping' : ($isIn ? 'bg-sky-500' : 'bg-orange-500');
                ?>
                <div data-gate-lane-card="<?= htmlspecialchars($code) ?>" data-lane-dir="<?= htmlspecialchars($meta['direction']) ?>" class="rounded-xl p-3.5 border-2 <?= $borderCls ?> shadow-2xs transition-all flex flex-col justify-between space-y-2.5">
                    <div>
                        <div class="flex items-center justify-between gap-1 pb-2 border-b border-slate-100">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span data-lane-dot class="w-2 h-2 rounded-full <?= $dotCls ?> shrink-0"></span>
                                <span class="font-mono font-black text-xs text-slate-900"><?= htmlspecialchars($code) ?></span>
                            </div>
                            <span data-lane-status class="px-2 py-0.5 rounded-full text-[9.5px] font-mono font-extrabold border <?= $badgeCls ?>">
                                <?= htmlspecialchars($lst['barrier'] ?? 'CLOSED') === 'OPEN' ? 'OPEN' : 'STANDBY' ?>
                            </span>
                        </div>
                        <div class="text-[10.5px] font-bold text-slate-700 mt-1.5 truncate" title="<?= htmlspecialchars($meta['name']) ?>"><?= htmlspecialchars($meta['short_name']) ?></div>
                        <div class="mt-2 space-y-1 text-[10.5px] font-mono bg-white rounded-lg p-2 border border-slate-100">
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-slate-400">Plat:</span>
                                <span data-lane-plate class="font-bold text-slate-900 truncate"><?= htmlspecialchars($plateTxt) ?></span>
                            </div>
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-slate-400">Box:</span>
                                <span data-lane-ctr class="font-bold text-blue-700 truncate"><?= htmlspecialchars($ctrTxt) ?></span>
                            </div>
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-slate-400"><?= !empty($meta['has_weighbridge']) ? 'VGM 80T:' : 'Mode:' ?></span>
                                <span data-lane-weight class="font-bold text-emerald-700 truncate"><?= htmlspecialchars($wtTxt) ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-center justify-between pt-1.5 border-t border-slate-100 text-[10px]">
                        <div class="flex flex-wrap gap-1">
                            <?php if (!empty($meta['has_weighbridge'])): ?>
                                <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-bold">80T VGM</span>
                            <?php else: ?>
                                <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 font-semibold"><?= $isIn ? 'Express' : 'Interlock' ?></span>
                            <?php endif; ?>
                        </div>
                        <a href="dashboard.php?page=twin&view=gate" class="text-[#0170b9] hover:underline font-bold flex items-center gap-1" title="Lihat Lajur di Digital Twin 3D">
                            <i class="fa-solid fa-cube text-[9px]"></i> Twin 3D
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Log Aktivitas Transaksi Gerbang Real-Time (Live dari MySQL) -->
        <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-gray-100 pb-4">
                <div>
                    <h3 class="text-sm font-bold text-gray-900 flex items-center">
                        <i class="fa-solid fa-clock-rotate-left text-[#0170b9] mr-2"></i>
                        Log Transaksi Gerbang Real-Time
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">Riwayat masuk, antre, dan keluar armada.</p>
                </div>
                <div class="flex items-center space-x-2">
                    <span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 rounded-lg text-xs font-bold border border-emerald-200" id="gateLogCountBadge">
                        <i class="fa-solid fa-database mr-1"></i> <?= count($gate_trucks) ?> Riwayat Terdata
                    </span>
                    <select id="gateLogLimitSelect" data-limit-target="#gateLogTable" data-count-target="#gateLogCountBadge" data-count-unit="Riwayat" class="px-2.5 py-1 bg-slate-50 border border-gray-200 rounded-lg text-xs font-bold text-gray-700 focus:outline-none focus:ring-1 focus:ring-blue-500">
                        <option value="10" selected>Tampil: 10</option>
                        <option value="25">Tampil: 25</option>
                        <option value="50">Tampil: 50</option>
                        <option value="all">Semua</option>
                    </select>
                    <button type="button" onclick="if(window.cidpSoftRefreshContent) { cidpSoftRefreshContent({ title: 'Data Disegarkan', message: 'Riwayat & antrean gerbang diperbarui tanpa reload halaman.', type: 'info' }); }" class="p-1.5 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg transition cursor-pointer" title="Segarkan Data Tanpa Refresh">
                        <i class="fa-solid fa-rotate-right text-xs"></i>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs" id="gateLogTable" data-cidp-grid="1" data-grid-limit="10">
                    <thead>
                        <tr class="bg-slate-50 text-gray-500 uppercase tracking-wider font-semibold border-b border-gray-200">
                            <th class="py-3 px-3 text-center w-10">No</th>
                            <th class="py-3 px-3.5">Waktu</th>
                            <th class="py-3 px-3.5">Lane</th>
                            <th class="py-3 px-3.5">Plat Nomor (ANPR)</th>
                            <th class="py-3 px-3.5">Pengemudi / Transporter</th>
                            <th class="py-3 px-3.5">Misi Operasional</th>
                            <th class="py-3 px-3.5">Kontainer / DO</th>
                            <th class="py-3 px-3.5">Status Gerbang</th>
                            <th class="py-3 px-3.5 text-center">Dokumen</th>
                        </tr>
                    </thead>
                    <tbody id="gate-log-tbody" class="divide-y divide-gray-100 text-gray-700">
                        <?php if (empty($gate_trucks)): ?>
                        <tr data-empty-row>
                            <td colspan="9" class="text-center py-8 text-gray-400">
                                <i class="fa-solid fa-door-open text-3xl mb-2 text-gray-300 block"></i>
                                Belum ada data gerbang. Silakan registrasi pra-gate atau jalankan simulasi di Panel Simulasi 3D.
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($gate_trucks as $idx => $t): 
                            $time = !empty($t['gate_out_time']) ? $t['gate_out_time'] : (!empty($t['gate_in_time']) ? $t['gate_in_time'] : $t['created_at']);
                            $isOut = !empty($t['gate_out_time']) || $t['status'] === 'gate_out';
                            $isIn = $t['status'] === 'in_yard' || $t['status'] === 'loading';
                            $isQueue = $t['status'] === 'queuing';
                            $fallbackIn  = 'IN-0' . (($idx % 6) + 1);
                            $fallbackOut = 'OUT-0' . (($idx % 4) + 1);
                            $lane = $isOut
                                ? (!empty($t['gate_out_lane']) ? cidp_normalize_gate_lane($t['gate_out_lane'], 'OUT') : $fallbackOut)
                                : (!empty($t['gate_lane']) ? cidp_normalize_gate_lane($t['gate_lane'], 'IN') : $fallbackIn);
                            $laneClass = $isOut ? 'bg-orange-50 text-orange-700 border border-orange-200' : 'bg-blue-50 text-blue-700 border border-blue-200';
                            $mType = $t['mission_type'] ?? '';
                            if ($mType === 'drop_export') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200 flex items-center w-fit"><i class="fa-solid fa-arrow-down-to-bracket mr-1 text-blue-600"></i>Drop Ekspor</span>';
                            } elseif ($mType === 'pick_import') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-200 flex items-center w-fit"><i class="fa-solid fa-arrow-up-from-bracket mr-1 text-amber-600"></i>Pick-Up Impor</span>';
                            } elseif ($mType === 'empty_return') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-100 text-slate-800 border border-slate-300 flex items-center w-fit"><i class="fa-solid fa-rotate-left mr-1 text-slate-600"></i>Empty Return</span>';
                            } elseif ($mType === 'empty_release') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-cyan-100 text-cyan-900 border border-cyan-200 flex items-center w-fit"><i class="fa-solid fa-box-open mr-1 text-cyan-600"></i>Empty Release</span>';
                            } elseif ($mType === 'dual_cycle') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-purple-100 text-purple-900 border border-purple-200 flex items-center w-fit"><i class="fa-solid fa-arrows-rotate mr-1 text-purple-600"></i>Dual Cycle</span>';
                            } else {
                                $jobBadge = ($t['job_type'] === 'pick_up') 
                                    ? '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200"><i class="fa-solid fa-arrow-up-from-bracket mr-1"></i>Pick-Up</span>' 
                                    : '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200"><i class="fa-solid fa-arrow-down-to-bracket mr-1"></i>Drop-Off</span>';
                            }
                        ?>
                        <tr class="hover:bg-slate-50/80 transition-colors">
                            <td class="py-3 px-3 text-center font-mono text-gray-400" data-row-num><?= $idx + 1 ?></td>
                            <td class="py-3 px-3.5 font-mono text-gray-500 whitespace-nowrap"><?= date('H:i:s d/m', strtotime($time)) ?></td>
                            <td class="py-3 px-3.5"><span class="px-2 py-0.5 rounded text-[11px] font-bold <?= $laneClass ?>"><?= $lane ?></span></td>
                            <td class="py-3 px-3.5 font-mono font-bold text-gray-900"><?= htmlspecialchars($t['license_plate']) ?></td>
                            <td class="py-3 px-3.5">
                                <div class="font-bold text-gray-800"><?= htmlspecialchars($t['driver_name'] ?? 'Pengemudi CIDP') ?></div>
                                <div class="text-[11px] text-gray-400"><?= htmlspecialchars($t['company'] ?? 'PT Logistik Nasional') ?></div>
                            </td>
                            <td class="py-3 px-3.5"><?= $jobBadge ?></td>
                            <td class="py-3 px-3.5 font-mono">
                                <?php if (!empty($t['container_number'])): ?>
                                    <span class="font-bold text-indigo-700 block"><?= htmlspecialchars($t['container_number']) ?></span>
                                <?php elseif (!empty($t['do_number'])): ?>
                                    <span class="text-amber-700 font-semibold block"><?= htmlspecialchars($t['do_number']) ?></span>
                                <?php else: ?>
                                    <span class="text-gray-400 italic block font-sans">Chassis Kosong</span>
                                <?php endif; ?>
                                <?php if (!empty($t['destination']) || !empty($t['target_block'])): ?>
                                    <span class="text-[10px] font-sans text-gray-500 flex items-center mt-0.5">
                                        <i class="fa-solid fa-location-dot mr-1 text-rose-500"></i><?= htmlspecialchars($t['destination'] ?: ('Blok ' . $t['target_block'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 px-3.5">
                                <?php if ($isOut): ?>
                                    <span class="px-2 py-0.5 bg-slate-100 text-slate-700 rounded-full text-[10px] font-bold flex items-center w-fit"><i class="fa-solid fa-check mr-1 text-slate-500"></i>SELESAI GATE-OUT</span>
                                <?php elseif ($isIn): ?>
                                    <span class="px-2 py-0.5 bg-emerald-100 text-emerald-800 rounded-full text-[10px] font-bold flex items-center w-fit"><i class="fa-solid fa-circle-dot mr-1 text-emerald-500"></i>DI TERMINAL YARD</span>
                                <?php elseif ($isQueue): ?>
                                    <span class="px-2 py-0.5 bg-amber-100 text-amber-800 rounded-full text-[10px] font-bold flex items-center w-fit"><i class="fa-solid fa-hourglass-half mr-1 text-amber-500"></i>ANTRIAN PRA-GATE</span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 bg-blue-100 text-blue-800 rounded-full text-[10px] font-bold flex items-center w-fit"><?= strtoupper(htmlspecialchars($t['status'])) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 px-3.5 text-center">
                                <div class="flex items-center justify-center space-x-1">
                                    <button onclick="viewGatePassDetail('<?= htmlspecialchars($t['license_plate']) ?>', '<?= htmlspecialchars($t['container_number'] ?? $t['do_number'] ?? '-') ?>', '<?= htmlspecialchars($t['driver_name'] ?? '') ?>')" class="px-2 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold rounded text-[11px] transition" title="Lihat E-Gate Pass">
                                        <i class="fa-solid fa-qrcode mr-1"></i> Pass
                                    </button>
                                    
                                    <?php if ($isIn && !empty($t['container_number'])): 
                                        $cRef = $t['container_number'];
                                        $cStat = $ctr_customs_map[$cRef] ?? 'PENDING';
                                        $bStat = $ctr_billing_map[$cRef] ?? 'PAID';
                                        $isCleared = ($cStat === 'SPPB_CLEARED' && $bStat === 'PAID');
                                    ?>
                                        <?php if ($isCleared): ?>
                                        <form method="POST" data-confirm="Pabean SPPB: Lolos. Billing ERP: Lunas. Buka palang rilis Gate-Out untuk armada <?= htmlspecialchars($t['license_plate']) ?>?" data-confirm-title="Konfirmasi Rilis Gate-Out" data-confirm-target="<?= htmlspecialchars($t['license_plate']) ?>" data-confirm-tone="warning" class="inline">
                                            <input type="hidden" name="gate_action" value="release_gate_out">
                                            <input type="hidden" name="truck_id" value="<?= $t['id'] ?? 0 ?>">
                                            <input type="hidden" name="license_plate" value="<?= htmlspecialchars($t['license_plate']) ?>">
                                            <input type="hidden" name="container_number" value="<?= htmlspecialchars($cRef) ?>">
                                            <button type="submit" class="px-2 py-1 bg-purple-600 hover:bg-purple-700 text-white font-bold rounded text-[11px] transition shadow-2xs flex items-center" title="Dual-Clearance Approved (SPPB + Lunas) - Rilis Gate Out">
                                                <i class="fa-solid fa-door-open mr-1"></i> Rilis Out
                                            </button>
                                        </form>
                                        <?php else: ?>
                                        <button onclick="checkDualClearanceLock('<?= htmlspecialchars($cRef) ?>', '<?= htmlspecialchars($t['license_plate']) ?>', '<?= $cStat ?>', '<?= $bStat ?>')" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-700 font-bold rounded text-[11px] transition border border-amber-200 cursor-pointer" title="Cek Dual Clearance">
                                            <i class="fa-solid fa-lock mr-0.5"></i> Lock
                                        </button>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <button onclick="openEdifactModal()" class="px-2 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 font-bold rounded text-[11px] transition" title="Lihat EDI CODECO">
                                        <i class="fa-solid fa-file-code"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 2: INTERACTIVE OCR & ISO 6346 CHECK DIGIT ENGINE (100% LIVE DB)     -->
    <!-- ======================================================================= -->
    <div id="tab-ocr-iso" class="tab-content hidden space-y-5">
        <!-- Banner Intro & Live Sync -->
        <div class="bg-white rounded-2xl p-5 text-slate-800 shadow-2xs border border-slate-200 border-l-4 border-l-orange-500 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center space-x-1.5 px-2.5 py-0.5 rounded-full bg-orange-50 border border-orange-200 text-[11px] font-mono font-bold text-orange-700">
                        <i class="fa-solid fa-microchip"></i>
                        <span>ISO 6346:2022 / BIC Modulo-11 + ANPR</span>
                    </span>
                    <span id="ocrDbTotalBadge" class="inline-flex items-center px-2.5 py-0.5 rounded-full bg-emerald-50 border border-emerald-200 text-[11px] font-mono font-bold text-emerald-700">
                        Sinkron Database MySQL Aktif
                    </span>
                </div>
                <h2 class="text-lg sm:text-xl font-extrabold tracking-tight text-slate-900">Portal Kamera OCR Kontainer, ANPR Plat Truk &amp; Kalkulator ISO 6346</h2>
                <p class="text-xs text-slate-600">Pilih kontainer/truk aktif langsung dari database lapangan, uji deteksi stiker rusak/anomali Pre-Advice, atau ketik nomor kontainer bebas.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 flex-shrink-0">
                <button type="button" onclick="refreshOcrCatalogFromLiveDb()" id="btnSyncOcrDb" class="px-3.5 py-2 bg-blue-50 hover:bg-blue-100 text-[#0170b9] border border-blue-200 font-bold rounded-xl text-xs transition flex items-center gap-1.5 cursor-pointer" title="Tarik data kontainer &amp; antrean truk terbaru dari database">
                    <i class="fa-solid fa-rotate text-[11px]"></i>
                    <span>Sync DB Terbaru</span>
                </button>
                <button type="button" onclick="triggerOcrDoorScan()" class="px-4 py-2 bg-orange-600 hover:bg-orange-500 text-white font-bold rounded-xl text-xs transition-all shadow-2xs flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-camera"></i>
                    <span>Scan Kamera OCR</span>
                </button>
            </div>
        </div>

        <!-- KATALOG SAMPEL KONTAINER & TRUK DINAMIS DARI DATABASE MYSQL -->
        <div class="bg-white rounded-2xl p-4 sm:p-5 border border-gray-100 shadow-sm space-y-3.5">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div>
                    <span class="text-xs font-extrabold text-slate-800 uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-database text-[#0170b9]"></i>
                        <span>Katalog Sampel OCR &amp; ANPR Dinamis (Live Database CIDP)</span>
                    </span>
                    <span class="text-[11px] text-slate-500 block mt-0.5">Klik salah satu kontainer/armada di bawah untuk memindai pintu kontainer, plat nomor, segel, &amp; rumus Modulo-11 secara otomatis.</span>
                </div>

                <!-- Kotak Pencarian Cepat -->
                <div class="flex items-center gap-2 flex-wrap">
                    <div class="relative">
                        <i class="fa-solid fa-magnifying-glass text-slate-400 text-[11px] absolute left-2.5 top-1/2 -translate-y-1/2"></i>
                        <input type="text" id="ocrCatalogSearch" oninput="filterDynamicOcrCatalog(true)" placeholder="Cari No. Kontainer, Plat, Pelayaran, Blok..." class="pl-7 pr-3 py-1.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white text-xs text-slate-800 focus:outline-none focus:border-[#0170b9] w-60 sm:w-68">
                    </div>
                </div>
            </div>

            <!-- Filter Tab Kategori + Paginasi -->
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <div class="flex items-center gap-1.5 flex-wrap text-xs" id="ocrCategoryTabs">
                    <button type="button" onclick="setOcrCatalogCategory('ALL')" id="ocrTab-ALL" class="px-3 py-1.5 rounded-lg font-bold bg-[#0170b9] text-white shadow-2xs cursor-pointer transition">Semua DB (<span id="cntOcr-ALL">0</span>)</button>
                    <button type="button" onclick="setOcrCatalogCategory('YARD')" id="ocrTab-YARD" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-boxes-stacked mr-1 text-indigo-600"></i>Kontainer Yard &amp; Rel (<span id="cntOcr-YARD">0</span>)</button>
                    <button type="button" onclick="setOcrCatalogCategory('PREGATE')" id="ocrTab-PREGATE" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-truck-front mr-1 text-amber-600"></i>Antrean Truk Pra-Gate (<span id="cntOcr-PREGATE">0</span>)</button>
                    <button type="button" onclick="setOcrCatalogCategory('SPECIAL')" id="ocrTab-SPECIAL" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-snowflake mr-1 text-cyan-600"></i>Reefer &amp; Khusus (<span id="cntOcr-SPECIAL">0</span>)</button>
                    <button type="button" onclick="setOcrCatalogCategory('ANOMALY')" id="ocrTab-ANOMALY" class="px-3 py-1.5 rounded-lg font-semibold bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100 cursor-pointer transition"><i class="fa-solid fa-triangle-exclamation mr-1"></i>Uji Stiker Rusak / Anomali (<span id="cntOcr-ANOMALY">0</span>)</button>
                </div>

                <div class="flex items-center gap-1.5 text-xs font-mono">
                    <button type="button" onclick="changeOcrCatalogPage(-1)" id="btnOcrPrev" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold cursor-pointer disabled:opacity-40">&larr; Prev</button>
                    <span id="ocrPageIndicator" class="text-[11px] text-slate-600 font-bold px-1">Hal 1/1</span>
                    <button type="button" onclick="changeOcrCatalogPage(1)" id="btnOcrNext" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold cursor-pointer disabled:opacity-40">Next &rarr;</button>
                </div>
            </div>

            <!-- Grid Kartu Sampel Dinamis (8 Kartu per Halaman) -->
            <div id="ocrDynamicCatalogGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            </div>
        </div>

        <!-- Main OCR Visualizer & Calculation Engine Grid -->
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-6">
            <!-- Left: Simulated Container Door, ANPR Plate & Live DB Cross-Check (5 cols) -->
            <div class="xl:col-span-5 space-y-4">
                <div class="bg-white rounded-2xl p-5 border border-slate-200/80 text-slate-800 shadow-xs relative overflow-hidden">
                    <div class="flex items-center justify-between mb-3 border-b border-slate-200 pb-3">
                        <div class="flex items-center space-x-2">
                            <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse" id="ocr-cam-dot"></span>
                            <span class="text-xs font-mono font-bold text-slate-700" id="ocr-cam-title">PORTAL OCR + ANPR GANTRY</span>
                        </div>
                        <span id="ocr-fps-tag" class="text-[10px] font-mono font-bold px-2 py-0.5 rounded bg-slate-100 text-slate-600">LAJUR IN-01 • 1080P HDR</span>
                    </div>

                    <!-- Visual Container Door Box Graphic -->
                    <div class="relative w-full aspect-[4/3] bg-gradient-to-b from-slate-800 to-slate-900 rounded-xl border-2 border-slate-700 p-4 flex flex-col justify-between overflow-hidden shadow-inner">
                        <!-- Scanning Line Animation -->
                        <div id="ocr-scanline" class="absolute left-0 right-0 h-1 bg-gradient-to-r from-transparent via-cyan-400 to-transparent shadow-[0_0_12px_#38bdf8] opacity-0 transition-opacity duration-300 pointer-events-none z-20 top-0"></div>

                        <!-- Top Door Hinges, ANPR Truck Plate & Seal Tag -->
                        <div class="flex flex-wrap justify-between items-center gap-1 text-slate-400 text-[10.5px] px-1.5 border-b border-slate-700/70 pb-1.5">
                            <span class="px-1.5 py-0.5 rounded bg-amber-500/20 border border-amber-400/50 text-amber-300 font-mono font-bold" id="door-anpr-plate">
                                <i class="fa-solid fa-truck-front mr-1"></i>ANPR: B 9812 UIK
                            </span>
                            <span class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-800 border border-slate-600 text-slate-300" id="door-seal-tag">SEAL: ML-ID992810</span>
                        </div>

                        <!-- Container Identification Decal Graphic -->
                        <div class="my-auto text-right space-y-1 pr-2">
                            <!-- Bounding Box Container Number -->
                            <div id="bbox-container" class="inline-block p-1.5 border-2 border-dashed border-emerald-400 bg-emerald-950/40 rounded transition-all">
                                <div id="bbox-conf-label" class="text-[9px] font-mono text-emerald-300 text-left">OCR CONF: 99.6% [ISO-6346]</div>
                                <div id="door-container-no" class="font-mono text-2xl sm:text-3xl font-black tracking-widest text-white drop-shadow">
                                    TGHU 919110<span class="ml-1 px-1 border border-white/40 bg-white/10 rounded">0</span>
                                </div>
                            </div>

                            <!-- Bounding Box Size Type -->
                            <div class="block">
                                <div id="bbox-sizetype" class="inline-block p-1 border border-dashed border-cyan-400 bg-cyan-950/40 rounded mt-1">
                                    <span class="text-[9px] font-mono text-cyan-300 mr-2">ISO SIZE/TYPE:</span>
                                    <span id="door-sizetype" class="font-mono text-sm font-bold text-cyan-200">45G1</span>
                                </div>
                            </div>

                            <!-- Weight Specifications Stencil -->
                            <div class="pt-1.5 text-[10px] sm:text-[11px] font-mono text-slate-300 space-y-0.5">
                                <div>ACTUAL / GROSS: <span id="door-max-gross" class="font-bold text-white">28.400 KG</span></div>
                                <div>TARE WT: <span id="door-tare" class="font-bold text-white">3.900 KG</span></div>
                                <div>NET PAYLOAD: <span id="door-payload" class="font-bold text-white">24.500 KG</span></div>
                                <div>CAPACITY: <span id="door-cube" class="font-bold text-white">76.4 CBM (40HC)</span></div>
                            </div>
                        </div>

                        <!-- CSC Safety Approval Plate & Barcode at bottom -->
                        <div class="flex items-center justify-between border-t border-slate-700/60 pt-2 text-slate-400 text-[10px]">
                            <div class="flex items-center space-x-2">
                                <span class="px-1.5 py-0.5 bg-slate-800 border border-slate-600 rounded font-mono text-slate-300">CSC SOLAS VGM</span>
                                <span class="font-mono text-slate-300 truncate max-w-[130px]" id="door-yard-loc">Blok A-01-01-T1</span>
                            </div>
                            <div class="font-mono text-slate-300 flex items-center space-x-1">
                                <i class="fa-solid fa-barcode text-sm"></i>
                                <span id="door-bottom-code">TGHU9191100</span>
                            </div>
                        </div>
                    </div>

                    <!-- OCR Engine Status Footer -->
                    <div class="mt-3.5 grid grid-cols-2 gap-3 text-xs font-mono">
                        <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                            <span class="text-slate-500 block text-[10px] font-bold">LATENSI PENGENALAN</span>
                            <span id="ocr-latency-val" class="font-bold text-emerald-700 text-sm">172 ms</span>
                            <span class="text-[10px] text-slate-500 block">Edge AI TensorRT</span>
                        </div>
                        <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                            <span class="text-slate-500 block text-[10px] font-bold">TINGKAT AKURASI OCR</span>
                            <span id="ocr-overall-conf" class="font-bold text-emerald-700 text-sm">99.5%</span>
                            <span class="text-[10px] text-slate-500 block" id="ocr-camera-vote">4/4 Kamera Sinkron</span>
                        </div>
                    </div>

                    <!-- Kartu Pencocokan Live Database CIDP & Resolusi Anomali -->
                    <div id="ocrDbStatusCard" class="mt-3.5 p-3.5 rounded-xl border border-blue-200 bg-blue-50/50 space-y-2 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-extrabold uppercase tracking-wider text-[#0170b9] flex items-center gap-1.5">
                                <i class="fa-solid fa-server"></i>
                                <span>Verifikasi Database SSoT CIDP</span>
                            </span>
                            <span id="ocrDbMatchBadge" class="px-2 py-0.5 rounded text-[10px] font-extrabold bg-emerald-100 text-emerald-800">TERDATA DI YARD</span>
                        </div>
                        <div id="ocrDbMatchBody" class="text-[11px] text-slate-700 space-y-1">
                        </div>
                    </div>
                </div>

                <!-- Fast Actions Connected to Live Gate Operations -->
                <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-sm space-y-2">
                    <button type="button" onclick="sendOcrToLiveGateTrigger()" class="w-full py-2.5 px-4 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-extrabold rounded-xl text-xs transition-all flex items-center justify-center space-x-2 shadow-xs cursor-pointer">
                        <i class="fa-solid fa-bolt"></i>
                        <span>Kirim Hasil OCR ke Sensor ANPR &amp; Timbangan 80T</span>
                    </button>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <button type="button" onclick="transferOcrToGateLane()" class="w-full py-2 px-3 bg-[#0170b9] hover:bg-[#004b87] text-white font-bold rounded-xl text-xs transition-colors flex items-center justify-center space-x-1.5 shadow-2xs cursor-pointer">
                            <i class="fa-solid fa-id-card"></i>
                            <span>Registrasi Pra-Gate</span>
                        </button>
                        <button type="button" onclick="openEdifactModalCurrent()" class="w-full py-2 px-3 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold rounded-xl text-xs transition-colors flex items-center justify-center space-x-1.5 cursor-pointer">
                            <i class="fa-solid fa-file-invoice"></i>
                            <span>UN/EDIFACT CODECO</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Right: ISO 6346 Mathematical Check Digit Engine (7 cols) -->
            <div class="xl:col-span-7 space-y-4">
                <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-gray-100 pb-4 mb-4">
                        <div>
                            <h3 class="text-base font-bold text-gray-900 flex items-center">
                                <i class="fa-solid fa-calculator text-[#0170b9] mr-2"></i>
                                Kalkulator Standar ISO 6346 &amp; Simulator Salah Baca OCR
                            </h3>
                            <p class="text-xs text-gray-500 mt-0.5">Validasi matematis algoritma Modulo-11 dengan pembobotan eksponensial 2<sup>i</sup> secara real-time</p>
                        </div>
                        <span id="iso-badge-status" class="px-3 py-1 bg-emerald-100 text-emerald-800 rounded-full font-bold text-xs self-start sm:self-auto flex items-center space-x-1">
                            <i class="fa-solid fa-circle-check"></i>
                            <span id="iso-badge-text">VALID ISO 6346</span>
                        </span>
                    </div>

                    <!-- Interactive Input Field + Dynamic Test Buttons -->
                    <div class="space-y-2.5 mb-5">
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                            Ketik / Ubah Nomor Kontainer Bebas (10 atau 11 Karakter):
                        </label>
                        <div class="flex flex-wrap sm:flex-nowrap gap-2">
                            <div class="relative flex-1 min-w-[200px]">
                                <input type="text" id="iso-input-container" value="<?= htmlspecialchars($ocr_db_containers[0]['container_number'] ?? 'TGHU9191100') ?>" maxlength="11" oninput="handleContainerInput(this.value)" class="w-full px-4 py-2.5 rounded-xl border border-gray-300 font-mono text-base font-bold uppercase tracking-wider text-gray-900 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none" placeholder="Contoh: TGHU9191100">
                                <span class="absolute right-3 top-2.5 text-xs font-mono text-gray-400" id="iso-char-count">11/11</span>
                            </div>
                            <button type="button" onclick="pickRandomDbOcrSample()" class="px-3 py-2.5 bg-blue-50 hover:bg-blue-100 text-[#0170b9] border border-blue-200 font-bold text-xs rounded-xl transition cursor-pointer flex items-center gap-1.5" title="Ambil kontainer acak dari database">
                                <i class="fa-solid fa-shuffle"></i>
                                <span>Acak DB</span>
                            </button>
                        </div>

                        <!-- Quick Check-Digit Action Strip -->
                        <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-[11px]">
                            <button type="button" onclick="autoCompleteValidIsoDigit()" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold cursor-pointer">
                                <i class="fa-solid fa-wand-magic-sparkles mr-1"></i>Hitung &amp; Koreksi Digit ke-11 Valid
                            </button>
                            <button type="button" onclick="corruptOcrCheckDigit()" class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold cursor-pointer">
                                <i class="fa-solid fa-bug mr-1"></i>Simulasikan Stiker Kotor / Salah Digit OCR
                            </button>
                        </div>
                    </div>

                    <!-- Breakdown Badges -->
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 mb-5 text-center">
                        <div class="bg-blue-50/70 border border-blue-100 rounded-xl p-2.5">
                            <span class="text-[10px] font-bold text-blue-600 uppercase block">Owner Prefix</span>
                            <span id="iso-owner-code" class="font-mono font-bold text-sm text-gray-900">TGH</span>
                            <span id="iso-owner-name" class="text-[10px] text-gray-500 block truncate">Textainer / Shipping</span>
                        </div>
                        <div class="bg-indigo-50/70 border border-indigo-100 rounded-xl p-2.5">
                            <span class="text-[10px] font-bold text-indigo-600 uppercase block">Category Identifier</span>
                            <span id="iso-cat-code" class="font-mono font-bold text-sm text-gray-900">U</span>
                            <span class="text-[10px] text-gray-500 block" id="iso-cat-desc">Freight Container</span>
                        </div>
                        <div class="bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                            <span class="text-[10px] font-bold text-slate-600 uppercase block">Serial Number</span>
                            <span id="iso-serial-code" class="font-mono font-bold text-sm text-gray-900">919110</span>
                            <span class="text-[10px] text-gray-500 block">6 Digit Unik</span>
                        </div>
                        <div id="iso-check-box" class="bg-emerald-50 border border-emerald-200 rounded-xl p-2.5">
                            <span class="text-[10px] font-bold text-emerald-700 uppercase block">Check Digit</span>
                            <span id="iso-check-digit" class="font-mono font-extrabold text-sm text-emerald-700">0</span>
                            <span id="iso-check-sub" class="text-[10px] text-emerald-600 font-semibold block">Cocok (Rem 0)</span>
                        </div>
                    </div>

                    <!-- Mathematical Step-by-Step Table -->
                    <div class="border border-gray-100 rounded-xl overflow-hidden mb-4">
                        <div class="bg-slate-50 px-3.5 py-2 border-b border-gray-200 flex items-center justify-between">
                            <span class="text-xs font-bold text-gray-700">Tabel Kalkulasi Modulo 11 Langkah Demi Langkah</span>
                            <span class="text-[11px] text-gray-500 font-mono">Rumus: &sum; (Nilai &times; 2<sup>i</sup>) mod 11</span>
                        </div>
                        <div class="overflow-x-auto max-h-64 overflow-y-auto">
                            <table class="w-full text-xs text-left">
                                <thead class="bg-slate-100 text-gray-600 font-semibold uppercase tracking-wider text-[10px] sticky top-0">
                                    <tr>
                                        <th class="py-2 px-3 text-center">Pos (i)</th>
                                        <th class="py-2 px-3 text-center">Karakter</th>
                                        <th class="py-2 px-3 text-center">Nilai Karakter</th>
                                        <th class="py-2 px-3 text-center">Bobot (2<sup>i</sup>)</th>
                                        <th class="py-2 px-3 text-right">Hasil Kali</th>
                                    </tr>
                                </thead>
                                <tbody id="iso-calc-tbody" class="divide-y divide-gray-100 font-mono">
                                    <!-- Populated via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Modulo 11 Summary Result Panel -->
                    <div id="iso-calc-summary" class="bg-slate-50 border border-slate-200 rounded-xl p-4 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="space-y-1 text-center sm:text-left">
                            <div class="text-xs text-gray-600">
                                Total Penjumlahan Bobot (&sum; Produk): <span id="iso-sum-total" class="font-mono font-bold text-gray-900 text-sm">0</span>
                            </div>
                            <div class="text-xs text-gray-600">
                                Sisa Bagi Modulo 11: <span id="iso-mod-formula" class="font-mono font-semibold text-blue-700">-</span>
                            </div>
                            <div class="text-[11px] text-gray-500 italic">
                                *Catatan ISO 6346: Jika sisa bagi adalah 10, digit pemeriksa ditetapkan menjadi 0.
                            </div>
                        </div>
                        <div id="iso-verdict-card" class="bg-emerald-500 text-white px-4 py-2.5 rounded-xl text-center shadow-xs flex-shrink-0 min-w-[140px]">
                            <span class="text-[10px] uppercase font-bold block opacity-90">Hasil Verifikasi</span>
                            <span id="iso-verdict-text" class="text-base font-black tracking-wide">VALID PASS</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 3: DCSA EVENT LOG                                                   -->
    <!-- ======================================================================= -->
    <div id="tab-dcsa" class="tab-content hidden space-y-6">
        <!-- Header Info DCSA -->
        <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm">
            <h2 class="text-sm font-bold text-gray-800 uppercase tracking-wider mb-1 flex items-center">
                <i class="fa-solid fa-satellite-dish text-[#0170b9] mr-2"></i>
                DCSA Track &amp; Trace API v2.2
            </h2>
            <p class="text-xs text-gray-500">Pelaporan standar <span class="font-mono font-semibold text-gray-700">EQUIPMENT</span> &bull; <span class="font-mono font-semibold text-gray-700">TRANSPORT</span> &bull; <span class="font-mono font-semibold text-gray-700">SHIPMENT</span>.</p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <!-- Event Log Table -->
            <div class="lg:col-span-2 bg-white rounded-2xl border border-gray-100 shadow-sm flex flex-col h-[600px] overflow-hidden">
                <div class="p-4 border-b border-gray-100 flex items-center justify-between bg-gray-50/50">
                    <h3 class="text-sm font-bold text-gray-800">Event Log Stream</h3>
                    <div class="flex space-x-2">
                        <button onclick="exportGateExcel()" class="px-2 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded text-xs font-bold transition flex items-center shadow-xs">
                            <i class="fa-solid fa-file-excel mr-1"></i> Excel
                        </button>
                        <button onclick="exportGatePDF()" class="px-2 py-1 bg-rose-600 hover:bg-rose-700 text-white rounded text-xs font-bold transition flex items-center shadow-xs">
                            <i class="fa-solid fa-file-pdf mr-1"></i> PDF
                        </button>
                        <select class="text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white focus:outline-none focus:border-blue-400">
                            <option value="">Semua Event</option>
                            <option value="EQUIPMENT">EQUIPMENT</option>
                            <option value="TRANSPORT">TRANSPORT</option>
                            <option value="SHIPMENT">SHIPMENT</option>
                        </select>
                        <select class="text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white focus:outline-none focus:border-blue-400">
                            <option value="">Semua Status</option>
                            <option value="ACT">ACT (Actual)</option>
                            <option value="PLN">PLN (Planned)</option>
                            <option value="EST">EST (Estimated)</option>
                        </select>
                        <select id="dcsaLimitSelect" data-limit-target="#dcsaEventTable" class="text-xs font-bold border border-gray-200 rounded-lg px-2 py-1 bg-white focus:outline-none focus:border-blue-400 text-gray-700">
                            <option value="10" selected>Tampil: 10</option>
                            <option value="25">Tampil: 25</option>
                            <option value="all">Semua</option>
                        </select>
                    </div>
                </div>
                <div class="flex-1 overflow-auto p-4">
                    <table class="w-full text-left border-collapse" id="dcsaEventTable">
                        <thead>
                            <tr class="text-[10px] text-gray-400 uppercase tracking-wider border-b border-gray-100">
                                <th class="pb-2 pr-2 font-semibold text-center w-8">No</th>
                                <th class="pb-2 font-semibold">Timestamp</th>
                                <th class="pb-2 font-semibold">Event Type / ID</th>
                                <th class="pb-2 font-semibold">Classifier</th>
                                <th class="pb-2 font-semibold">Equipment / Call</th>
                                <th class="pb-2 font-semibold">Location</th>
                            </tr>
                        </thead>
                        <tbody class="text-xs divide-y divide-gray-50">
                            <!-- Sample Data 1: GATE_IN -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>1</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-29T08:15:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: GATE_IN</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-001</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">MSKU7829104</td>
                                <td class="py-2.5 text-gray-600">IDCKG (CIDP)</td>
                            </tr>
                            <!-- Sample Data 2: DROP_OFF -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>2</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-29T08:25:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: DROP_OFF</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-002</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">MSKU7829104</td>
                                <td class="py-2.5 text-gray-600">IDCKG (Yard A-01)</td>
                            </tr>
                            <!-- Sample Data 3: LOAD -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>3</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-29T11:30:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: LOAD</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-003</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">TGHU9021845</td>
                                <td class="py-2.5 text-gray-600">IDCKG (Rail Siding)</td>
                            </tr>
                            <!-- Sample Data 4: DEPA -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>4</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-29T12:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-indigo-50 text-indigo-700 rounded text-[10px] font-bold">TRANSPORT: DEPA</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-004</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">KA2518 (Train)</td>
                                <td class="py-2.5 text-gray-600">IDCKG (CIDP)</td>
                            </tr>
                            <!-- Sample Data 5: ARRI Planned -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>5</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-29T18:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-indigo-50 text-indigo-700 rounded text-[10px] font-bold">TRANSPORT: ARRI</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-005</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-amber-50 text-amber-700 border border-amber-100 rounded text-[10px] font-bold">PLN</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">KA2518 (Train)</td>
                                <td class="py-2.5 text-gray-600">IDTPP (Priok)</td>
                            </tr>
                            <!-- Sample Data 6: RECE -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>6</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-28T09:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 rounded text-[10px] font-bold">SHIPMENT: RECE</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-006</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">BK-20260901</td>
                                <td class="py-2.5 text-gray-600">IDCKG</td>
                            </tr>
                            <!-- Sample Data 7: CONF -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>7</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-28T10:15:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 rounded text-[10px] font-bold">SHIPMENT: CONF</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-007</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">BK-20260901</td>
                                <td class="py-2.5 text-gray-600">IDCKG</td>
                            </tr>
                            <!-- Sample Data 8: STUFF -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>8</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-28T14:30:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: STUFF</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-008</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">EITU9823102</td>
                                <td class="py-2.5 text-gray-600">IDCKG (CFS)</td>
                            </tr>
                            <!-- Sample Data 9: GATE_OUT -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>9</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-30T09:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: GATE_OUT</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-009</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-amber-50 text-amber-700 border border-amber-100 rounded text-[10px] font-bold">PLN</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">EITU9823102</td>
                                <td class="py-2.5 text-gray-600">IDCKG (Gate Out)</td>
                            </tr>
                            <!-- Sample Data 10: DISCHARGE Estimated -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>10</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-10-01T15:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: DISCHARGE</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-010</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-rose-50 text-rose-700 border border-rose-100 rounded text-[10px] font-bold">EST</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">EITU9823102</td>
                                <td class="py-2.5 text-gray-600">IDTPP (Priok)</td>
                            </tr>
                            <!-- Sample Data 11: ISSU -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>11</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-30T10:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 rounded text-[10px] font-bold">SHIPMENT: ISSU</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-011</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-amber-50 text-amber-700 border border-amber-100 rounded text-[10px] font-bold">PLN</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">BL-9912034</td>
                                <td class="py-2.5 text-gray-600">IDCKG</td>
                            </tr>
                            <!-- Sample Data 12: STRIP -->
                            <tr class="hover:bg-slate-50 transition-colors group">
                                <td class="py-2.5 pr-2 text-center font-mono text-gray-400" data-row-num>12</td>
                                <td class="py-2.5 font-mono text-gray-500">2026-09-27T11:00:00+07:00</td>
                                <td class="py-2.5">
                                    <span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-bold">EQUIPMENT: STRIP</span>
                                    <div class="text-[10px] text-gray-400 font-mono mt-1">EVT-CIDP-012</div>
                                </td>
                                <td class="py-2.5"><span class="px-2 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-100 rounded text-[10px] font-bold">ACT</span></td>
                                <td class="py-2.5 font-mono font-bold text-gray-800">MSKU7829104</td>
                                <td class="py-2.5 text-gray-600">IDCKG (CFS)</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- API Payload Preview & Controls -->
            <div class="space-y-6">
                <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm">
                    <div class="flex items-center justify-between mb-3 border-b border-slate-100 pb-2">
                        <h3 class="text-xs font-bold text-slate-900 flex items-center">
                            <i class="fa-solid fa-code text-[#0170b9] mr-2"></i>
                            DCSA API Payload Preview
                        </h3>
                        <span class="text-[9px] bg-blue-50 text-blue-700 font-bold border border-blue-200 px-2 py-0.5 rounded font-mono">JSON</span>
                    </div>
                    <pre id="dcsaJsonPayloadBox" class="text-[10.5px] font-mono text-emerald-700 bg-slate-50 p-3.5 rounded-xl overflow-x-auto border border-slate-200 shadow-inner">{
  "eventID": "EVT-CIDP-001",
  "eventType": "EQUIPMENT",
  "eventDateTime": "2026-09-29T08:15:00+07:00",
  "eventClassifierCode": "ACT",
  "equipmentEventTypeCode": "GATE_IN",
  "equipmentReference": "MSKU7829104",
  "transportCallID": "TC-CIDP-KA2518",
  "facilityCode": "IDCKG",
  "facilityCodeListProvider": "SMDG"
}</pre>
                    <button id="btnCopyDcsaJson" onclick="copyDcsaJsonPayload()" class="w-full mt-4 py-2 bg-[#0170b9] hover:bg-[#004b87] text-white font-bold text-xs rounded-lg transition shadow-xs flex items-center justify-center cursor-pointer">
                        <i class="fa-regular fa-copy mr-1.5" id="btnCopyDcsaIcon"></i> <span id="btnCopyDcsaText">Salin JSON Payload</span>
                    </button>
                </div>

                <div class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm">
                    <h3 class="text-xs font-bold text-gray-800 mb-3 border-b border-gray-100 pb-2">Simulator DCSA Event</h3>
                    <div class="space-y-3">
                        <div>
                            <label class="block text-[10px] text-gray-500 font-semibold mb-1">Event Type</label>
                            <select id="dcsaSimEventType" class="w-full text-xs border border-gray-200 rounded-lg px-2.5 py-1.5 bg-gray-50 focus:outline-none focus:border-blue-400">
                                <option value="EQUIPMENT">EQUIPMENT_EVENT</option>
                                <option value="TRANSPORT">TRANSPORT_EVENT</option>
                                <option value="SHIPMENT">SHIPMENT_EVENT</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[10px] text-gray-500 font-semibold mb-1">Equipment Reference</label>
                            <input id="dcsaSimEquipRef" type="text" value="MSKU7829104" class="w-full text-xs font-mono border border-gray-200 rounded-lg px-2.5 py-1.5 bg-gray-50 focus:outline-none focus:border-blue-400">
                        </div>
                        <button onclick="generateDcsaEventSim()" class="w-full py-2 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-bold text-xs rounded-xl transition-all shadow-sm flex items-center justify-center space-x-1.5 mt-2 cursor-pointer">
                            <i class="fa-solid fa-paper-plane"></i>
                            <span>Generate DCSA Event</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL: UN/EDIFACT CODECO (Container Gate-In/Out Report) -->
<!-- ======================================================================= -->
<div id="edifactModal" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4 animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-4xl w-full border border-gray-200 shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <!-- Header -->
        <div class="bg-[#0170b9] text-white px-6 py-4 flex items-center justify-between flex-shrink-0">
            <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-blue-500/20 border border-blue-400/30 flex items-center justify-center text-blue-300 text-lg">
                    <i class="fa-solid fa-file-code"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold tracking-tight">UN/EDIFACT CODECO (D.95B Standard SMDG)</h3>
                    <p class="text-xs text-blue-200">Container Gate-In / Gate-Out Electronic Data Interchange Transmission</p>
                </div>
            </div>
            <button type="button" onclick="closeEdifactModal()" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition-colors">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Body -->
        <div class="p-6 overflow-y-auto space-y-4">
            <!-- Metadata Strip -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                    <span class="text-[10px] text-gray-500 uppercase font-bold block">Interchange Sender</span>
                    <span class="text-xs font-mono font-bold text-gray-900">CIDP_YMS</span>
                </div>
                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                    <span class="text-[10px] text-gray-500 uppercase font-bold block">Interchange Receiver</span>
                    <span id="edi-receiver-tag" class="text-xs font-mono font-bold text-gray-900">MAERSK_LINE</span>
                </div>
                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                    <span class="text-[10px] text-gray-500 uppercase font-bold block">Document Type</span>
                    <span class="text-xs font-mono font-bold text-blue-700">CODECO (Gate-In: BGM+34)</span>
                </div>
                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                    <span class="text-[10px] text-gray-500 uppercase font-bold block">Format Standard</span>
                    <span class="text-xs font-mono font-bold text-emerald-700">UN/EDIFACT D.95B</span>
                </div>
            </div>

            <!-- Monospace EDIFACT Message Preview -->
            <div class="relative bg-slate-50 rounded-xl p-4 border border-slate-200 shadow-inner text-slate-800">
                <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-800 text-[11px] font-mono text-slate-400">
                    <span>TRANSMISSION BUFFER: CODECO_PAYLOAD.EDI</span>
                    <span class="text-emerald-400">SYNTAX 2 • SEGMENT TERM (')</span>
                </div>
                <pre id="edifact-raw-text" class="font-mono text-xs text-emerald-300 leading-relaxed overflow-x-auto whitespace-pre selection:bg-blue-600 selection:text-white max-h-64"></pre>
            </div>

            <!-- Segment Legend & Technical Explanation -->
            <div class="bg-blue-50/60 border border-blue-100 rounded-xl p-4 text-xs space-y-2">
                <h4 class="font-bold text-gray-900 flex items-center">
                    <i class="fa-solid fa-circle-info text-blue-600 mr-1.5"></i>
                    Struktur Segmen Standar SMDG CODECO D.95B:
                </h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-2 text-[11px] text-gray-600 font-mono">
                    <div><b class="text-blue-800 font-bold">UNA:+.? '</b> — Service String Advice (delimiter format)</div>
                    <div><b class="text-blue-800 font-bold">UNB+UNOA:2</b> — Interchange Header (Sender, Receiver, Jam)</div>
                    <div><b class="text-blue-800 font-bold">BGM+34</b> — 34 = Gate In Confirmation Report</div>
                    <div><b class="text-blue-800 font-bold">TDT+20</b> — Inland Truck Details & Nomor Polisi</div>
                    <div><b class="text-blue-800 font-bold">EQD+CN</b> — Equipment Details (No Kontainer & Tipe ISO)</div>
                    <div><b class="text-blue-800 font-bold">MEA+WT</b> — Measurement (Verified Gross Mass / VGM SOLAS)</div>
                </div>
            </div>
        </div>

        <!-- Footer Actions -->
        <div class="bg-gray-50 px-6 py-4 border-t border-gray-200 flex flex-col sm:flex-row items-center justify-between gap-3 flex-shrink-0">
            <span class="text-xs text-gray-500">Kompatibel dengan Navis N4, Pelindo TOS, dan Ocean Carrier Shipping EDI Gateway.</span>
            <div class="flex items-center space-x-2">
                <button type="button" onclick="copyEdifactText()" class="px-4 py-2 bg-slate-200 hover:bg-slate-300 text-slate-800 font-bold rounded-xl text-xs transition-colors flex items-center space-x-1.5">
                    <i class="fa-regular fa-copy"></i>
                    <span id="copy-edi-btn-text">Salin Pesan EDI</span>
                </button>
                <button type="button" onclick="downloadEdifactFile()" class="px-4 py-2 bg-[#0170b9] hover:bg-[#0170b9] text-white font-bold rounded-xl text-xs transition-colors flex items-center space-x-1.5 shadow-sm">
                    <i class="fa-solid fa-download"></i>
                    <span>Unduh File (.edi)</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL: REGISTRASI PRA-GATE (GATE PASS BOOKING) -->
<!-- ======================================================================= -->
<div id="gatePassModal" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4 animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-xl w-full border border-gray-200 shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <!-- Header -->
        <div class="bg-[#0170b9] text-white px-6 py-4 flex items-center justify-between flex-shrink-0">
            <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-blue-500/20 border border-blue-400/30 flex items-center justify-center text-blue-300 text-lg">
                    <i class="fa-solid fa-id-card"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold tracking-tight">Registrasi Pra-Gate (Gate Pass Booking)</h3>
                    <p class="text-xs text-blue-200">Pendaftaran armada truk &amp; dokumen sebelum melewati gerbang</p>
                </div>
            </div>
            <button type="button" onclick="closeGatePassModal()" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition-colors">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Form Body -->
        <form id="formGatePass" onsubmit="submitGatePass(event)" class="p-6 overflow-y-auto space-y-4">
            <div>
                <label class="block text-xs font-bold text-gray-700 mb-1.5">Tugas / Misi Truk di Dry Port</label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="flex items-center p-3 border border-blue-200 bg-blue-50/50 rounded-xl cursor-pointer hover:bg-blue-50 transition">
                        <input type="radio" name="gp_job_type" value="drop_off" checked onchange="toggleGatePassFields()" class="text-[#0170b9] focus:ring-blue-500 mr-2.5">
                        <div>
                            <span class="block text-xs font-bold text-gray-900">Drop-Off (Antar Barang)</span>
                            <span class="block text-[11px] text-gray-500">Bawa kontainer masuk terminal</span>
                        </div>
                    </label>
                    <label class="flex items-center p-3 border border-amber-200 bg-amber-50/50 rounded-xl cursor-pointer hover:bg-amber-50 transition">
                        <input type="radio" name="gp_job_type" value="pick_up" onchange="toggleGatePassFields()" class="text-amber-600 focus:ring-amber-500 mr-2.5">
                        <div>
                            <span class="block text-xs font-bold text-gray-900">Pick-Up (Ambil Barang)</span>
                            <span class="block text-[11px] text-gray-500">Truk kosong ambil kontainer</span>
                        </div>
                    </label>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Nomor Polisi (Plat Truk) *</label>
                    <input type="text" id="gp_license_plate" required placeholder="misal: B 9481 UIX" class="w-full text-xs font-mono font-bold uppercase border border-gray-200 rounded-xl p-2.5 focus:outline-none focus:ring-2 focus:ring-[#0170b9]">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Nama Pengemudi *</label>
                    <input type="text" id="gp_driver_name" required placeholder="misal: Budi Santoso" class="w-full text-xs border border-gray-200 rounded-xl p-2.5 focus:outline-none focus:ring-2 focus:ring-[#0170b9]">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Perusahaan Ekspedisi / Transporter *</label>
                    <input type="text" id="gp_company" required placeholder="misal: PT Samudera Raya Logistik" class="w-full text-xs border border-gray-200 rounded-xl p-2.5 focus:outline-none focus:ring-2 focus:ring-[#0170b9]">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Alokasi Lajur Gate-In (6 Lajur)</label>
                    <select id="gp_gate_lane" class="w-full text-xs font-mono font-bold border border-gray-200 rounded-xl p-2.5 bg-white focus:outline-none focus:ring-2 focus:ring-[#0170b9]">
                        <option value="">Otomatis (Load-Balanced 6-In)</option>
                        <?php foreach ($inbound_lanes_list as $il): ?>
                            <option value="<?= htmlspecialchars($il['code']) ?>"><?= htmlspecialchars($il['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 mb-1">RFID / e-Tag Truk (Opsional)</label>
                <input type="text" id="gp_rfid_tag" placeholder="misal: RFID-99214" class="w-full text-xs font-mono border border-gray-200 rounded-xl p-2.5 focus:outline-none focus:ring-2 focus:ring-[#0170b9]">
            </div>

            <div id="gp_dropoff_section" class="bg-slate-50 p-3.5 rounded-xl border border-slate-200 space-y-3">
                <span class="text-[11px] font-bold text-blue-700 uppercase tracking-wider block"><i class="fa-solid fa-box mr-1"></i> Data Muatan Bawaan (Drop-Off)</span>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1">Nomor Kontainer ISO 6346</label>
                        <input type="text" id="gp_container_number" placeholder="misal: MSKU9182374" class="w-full text-xs font-mono uppercase border border-gray-200 rounded-lg p-2 focus:outline-none focus:border-blue-500 bg-white">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1">Estimasi Gross SOLAS VGM (kg)</label>
                        <input type="number" id="gp_weight" placeholder="misal: 28450" class="w-full text-xs font-mono border border-gray-200 rounded-lg p-2 focus:outline-none focus:border-blue-500 bg-white">
                    </div>
                </div>
            </div>

            <div id="gp_pickup_section" class="hidden bg-amber-50/60 p-3.5 rounded-xl border border-amber-200 space-y-3">
                <span class="text-[11px] font-bold text-amber-800 uppercase tracking-wider block"><i class="fa-solid fa-file-invoice mr-1"></i> Dokumen Pengambilan (Pick-Up)</span>
                <div>
                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">Nomor DO (Delivery Order) / SPPB Bea Cukai</label>
                    <input type="text" id="gp_do_number" placeholder="misal: DO-2026/CIDP/0889" class="w-full text-xs font-mono uppercase border border-amber-200 rounded-lg p-2 focus:outline-none focus:border-amber-500 bg-white">
                </div>
            </div>


            <div class="pt-2 flex items-center justify-end space-x-2 border-t border-gray-100">
                <button type="button" onclick="closeGatePassModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs transition">Batal</button>
                <button type="submit" id="btnSubmitGP" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-bold rounded-xl text-xs shadow-xs transition flex items-center space-x-1.5">
                    <i class="fa-solid fa-check"></i>
                    <span>Simpan &amp; Terbitkan Gate Pass</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- JavaScript Interaktif Modul Gate -->
<script>
// Cetak Rekapitulasi Arus Gerbang Format Resmi A4 Berstempel Digital
function printGateRekap() {
    if (typeof CIDPPrint === 'undefined') {
        window.print();
        return;
    }
    const headers = ['No. Polisi', 'Pengemudi', 'Peti Kemas', 'Tipe Gerakan', 'Timbangan VGM', 'Status'];
    const rows = [
        ['B 9201 UEK', 'Agus Suprianto (SIM B2)', 'TCLU8192031 (40HC)', 'GATE IN', '38.450 kg (VGM OK)', 'IN YARD'],
        ['B 9481 FTR', 'Bambang Irawan (SIM B2)', 'MSKU7829104 (40HC)', 'GATE OUT', '32.100 kg (VGM OK)', 'RELEASED'],
        ['B 9012 KHA', 'Dedi Kurniawan (SIM B2)', 'SEGU4421908 (20GP)', 'GATE IN', '21.500 kg (VGM OK)', 'WEIGHING'],
        ['B 9554 WRT', 'Hendra Wijaya (SIM B2)', 'CMAU9021844 (40HC)', 'GATE IN', '34.800 kg (VGM OK)', 'IN YARD'],
        ['B 9112 PZX', 'Surya Saputra (SIM B2)', 'TEMU2910482 (20GP)', 'GATE OUT', '23.400 kg (VGM OK)', 'RELEASED']
    ];
    CIDPPrint.printTableReport(
        'LAPORAN REKAPITULASI ARUS GERBANG & TIMBANGAN SOLAS VGM',
        headers,
        rows,
        {
            category: 'GATE-TMS',
            stats: [
                { label: 'Total Inbound', value: '14 Unit' },
                { label: 'Total Outbound', value: '9 Unit' },
                { label: 'Rerata Waktu Timbang', value: '42 Detik' },
                { label: 'Status Kalibrasi', value: '100% METROLOGI' }
            ]
        }
    );
}

// Tab Switching Logic (Executive Pill Buttons Aligned with Sidebar)
function switchGateTab(tabId) {
    const activeClasses = ['text-white', 'bg-gradient-to-r', 'from-orange-500', 'to-orange-600', 'shadow-xs', 'shadow-orange-500/20', 'font-bold'];
    const inactiveClasses = ['text-slate-600', 'font-medium', 'hover:text-orange-600', 'hover:bg-orange-50/70'];

    document.querySelectorAll('.tab-content').forEach(el => el.classList.add('hidden'));
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.classList.remove(...activeClasses);
        btn.classList.add(...inactiveClasses);
    });

    const activeTab = document.getElementById(tabId);
    if (activeTab) activeTab.classList.remove('hidden');

    const activeBtn = document.getElementById('btn-' + tabId);
    if (activeBtn) {
        activeBtn.classList.add(...activeClasses);
        activeBtn.classList.remove(...inactiveClasses);
    }
}

// Modal Registrasi Pra-Gate
function showGatePassModal() {
    const modal = document.getElementById('gatePassModal');
    if (modal) modal.classList.remove('hidden');
}

function closeGatePassModal() {
    const modal = document.getElementById('gatePassModal');
    if (modal) modal.classList.add('hidden');
}

function toggleGatePassFields() {
    const isPickup = document.querySelector('input[name="gp_job_type"]:checked')?.value === 'pick_up';
    const dropoffSec = document.getElementById('gp_dropoff_section');
    const pickupSec = document.getElementById('gp_pickup_section');
    if (dropoffSec && pickupSec) {
        if (isPickup) {
            dropoffSec.classList.add('hidden');
            pickupSec.classList.remove('hidden');
        } else {
            dropoffSec.classList.remove('hidden');
            pickupSec.classList.add('hidden');
        }
    }
}

async function submitGatePass(e) {
    e.preventDefault();
    const form = e.target;
    const jobType = document.querySelector('input[name="gp_job_type"]:checked')?.value || 'drop_off';
    const plate = document.getElementById('gp_license_plate').value.trim();
    const driver = document.getElementById('gp_driver_name').value.trim();
    const company = document.getElementById('gp_company').value.trim();
    const rfid = document.getElementById('gp_rfid_tag').value.trim();
    const container = document.getElementById('gp_container_number').value.trim();
    const doNumber = document.getElementById('gp_do_number').value.trim();

    if (window.cidpConfirm) {
        const ok = await window.cidpConfirm({
            title: 'Konfirmasi Terbitkan Gate Pass',
            target: plate,
            message: `Terbitkan Gate Pass untuk armada ${plate} (${company}) dan masukkan ke antrean Pra-Gate?`,
            confirmText: 'Ya, Terbitkan',
            cancelText: 'Tidak, Batal',
            tone: 'primary'
        });
        if (!ok) return;
    }

    const btn = document.getElementById('btnSubmitGP');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Menyimpan...';
    }

    const payload = {
        license_plate: plate,
        driver_name: driver,
        company: company,
        job_type: jobType,
        gate_lane: document.getElementById('gp_gate_lane')?.value || '',
        rfid_tag: rfid,
        container_number: (jobType === 'drop_off') ? container : '',
        do_number: (jobType === 'pick_up') ? doNumber : ''
    };

    try {
        const r = await fetch('api/crud.php?action=add_truck', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await r.json();
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Simpan & Terbitkan Gate Pass';
        }
        if (data.success || data.status) {
            closeGatePassModal();
            if (form) form.reset();
            if (window.cidpSoftRefreshContent) {
                await window.cidpSoftRefreshContent({
                    title: 'Gate Pass Terbit',
                    message: `Armada ${plate} terdaftar di antrean Pra-Gate (${data.data?.gate_lane || 'Gate-In'}).`,
                    type: 'success'
                });
            }
        } else {
            if (window.cidpToast) cidpToast('Gagal Mendaftarkan Armada', data.message || 'Terjadi kesalahan sistem', 'error');
        }
    } catch (err) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Simpan & Terbitkan Gate Pass';
        }
        if (window.cidpToast) cidpToast('Gagal Menghubungi Server', err.message, 'error');
    }
}

function viewGatePassDetail(plate, contOrDo, driver) {
    const p = encodeURIComponent(plate || '');
    const c = encodeURIComponent(contOrDo || '');
    window.open(`document.php?type=gate_pass&plate=${p}&container=${c}&autoprint=1`, '_blank');
}

function copyDcsaJsonPayload() {
    const pre = document.getElementById('dcsaJsonPayloadBox');
    const btnText = document.getElementById('btnCopyDcsaText');
    const btnIcon = document.getElementById('btnCopyDcsaIcon');
    if (!pre) return;

    navigator.clipboard.writeText(pre.innerText).then(() => {
        if (btnText) btnText.textContent = 'Berhasil Disalin!';
        if (btnIcon) btnIcon.className = 'fa-solid fa-check mr-1.5 text-emerald-300';
        setTimeout(() => {
            if (btnText) btnText.textContent = 'Salin JSON Payload';
            if (btnIcon) btnIcon.className = 'fa-regular fa-copy mr-1.5';
        }, 2000);
    }).catch(() => {
        alert('Gagal menyalin. Silakan seleksi teks secara manual.');
    });
}

function generateDcsaEventSim() {
    const eventType = document.getElementById('dcsaSimEventType')?.value || 'EQUIPMENT';
    const equipRef = (document.getElementById('dcsaSimEquipRef')?.value || 'MSKU7829104').trim().toUpperCase();
    const pre = document.getElementById('dcsaJsonPayloadBox');
    if (!pre) return;

    const nowIso = new Date().toISOString();
    const randomEventId = 'EVT-CIDP-' + Math.floor(100 + Math.random() * 900);

    let eventTypeCode = 'GATE_IN';
    if (eventType === 'TRANSPORT') eventTypeCode = 'DEPARTURE';
    if (eventType === 'SHIPMENT') eventTypeCode = 'LOADED';

    const payload = {
        eventID: randomEventId,
        eventType: eventType + "_EVENT",
        eventDateTime: nowIso,
        eventClassifierCode: "ACT",
        equipmentEventTypeCode: eventTypeCode,
        equipmentReference: equipRef,
        transportCallID: "TC-CIDP-KA" + Math.floor(2000 + Math.random() * 900),
        facilityCode: "IDCKG",
        facilityCodeListProvider: "SMDG",
        terminalOperator: "Conclusion Intermodal Dry Port",
        vgmStatus: "VERIFIED_WEIGHED"
    };

    pre.textContent = JSON.stringify(payload, null, 2);
    
    // Feedback visual kilas
    pre.classList.add('ring-2', 'ring-orange-500');
    setTimeout(() => pre.classList.remove('ring-2', 'ring-orange-500'), 1000);
}

function checkDualClearanceLock(cRef, plate, cStat, bStat) {
    const isCustomsCleared = (cStat === 'SPPB_CLEARED');
    const isBillingPaid = (bStat === 'PAID');
    let detail = `Peti Kemas ${cRef} (${plate}): Bea Cukai=${cStat} • Billing=${bStat}. `;
    if (!isCustomsCleared && !isBillingPaid) {
        detail += 'Palang keluar terkunci karena SPPB & pelunasan faktur belum selesai.';
    } else if (!isCustomsCleared) {
        detail += 'Palang keluar terkunci: selesaikan SPPB di menu Bea Cukai.';
    } else if (!isBillingPaid) {
        detail += 'Palang keluar terkunci: selesaikan pembayaran di menu Tagihan & Bayar.';
    }
    if (window.cidpToast) {
        cidpToast('Dual-Clearance Interlock Gate-Out', detail, 'warning');
    }
}

// ===========================================================================
// DYNAMIC OCR ENGINE & ISO 6346 CHECK DIGIT (100% TERHUBUNG DATABASE MYSQL)
// ===========================================================================
const ISO_LETTER_VALUES = {
    'A': 10, 'B': 12, 'C': 13, 'D': 14, 'E': 15, 'F': 16, 'G': 17, 'H': 18, 'I': 19, 'J': 20,
    'K': 21, 'L': 23, 'M': 24, 'N': 25, 'O': 26, 'P': 27, 'Q': 28, 'R': 29, 'S': 30, 'T': 31,
    'U': 32, 'V': 34, 'W': 35, 'X': 36, 'Y': 37, 'Z': 38
};

const ISO_OWNER_DIRECTORY = {
    'MSK': 'Maersk Line A/S',
    'MAE': 'Maersk Line A/S',
    'ONE': 'Ocean Network Express',
    'EMC': 'Evergreen Marine Corp',
    'EGH': 'Evergreen Marine Corp',
    'TCL': 'Triton International',
    'TGH': 'Textainer Group Holdings',
    'CMA': 'CMA CGM Group',
    'HLC': 'Hapag-Lloyd AG',
    'HLX': 'Hapag-Lloyd AG',
    'COS': 'COSCO Shipping Lines',
    'MSC': 'Mediterranean Shipping Co',
    'MED': 'Mediterranean Shipping Co',
    'SUD': 'Hamburg Süd / Maersk',
    'TEM': 'Textainer / Seaco',
    'OOL': 'OOCL (Orient Overseas)',
    'YML': 'Yang Ming Marine',
    'SIT': 'SITC Container Lines',
    'WAN': 'Wan Hai Lines',
    'SAM': 'PT Samudera Indonesia'
};

let ocrDbContainers = <?= json_encode($ocr_db_containers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let ocrDbTrucks     = <?= json_encode($ocr_db_trucks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let ocrDbPreadvice  = <?= json_encode($ocr_db_preadvice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let dynamicOcrCatalog = [];
let filteredOcrItems = [];
let activeOcrCategory = 'ALL';
let activeOcrPage = 1;
let activeOcrSample = null;
const OCR_PAGE_SIZE = 8;

function escapeGateHtml(s) {
    return String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function getIsoCharValue(ch) {
    ch = String(ch || '').toUpperCase();
    if (ch >= '0' && ch <= '9') return parseInt(ch, 10);
    return ISO_LETTER_VALUES[ch] !== undefined ? ISO_LETTER_VALUES[ch] : 0;
}

function calcIsoMod11Expected(first10) {
    const clean10 = String(first10 || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    if (!/^[A-Z]{4}[0-9]{6}$/.test(clean10)) return null;
    let sum = 0;
    for (let i = 0; i < 10; i++) {
        sum += getIsoCharValue(clean10[i]) * Math.pow(2, i);
    }
    const rem = sum % 11;
    return { sum, rem, digit: (rem === 10 ? 0 : rem) };
}

function isStrictValidIso11(cntr) {
    const c = String(cntr || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    if (c.length !== 11) return false;
    const calc = calcIsoMod11Expected(c.slice(0, 10));
    return calc !== null && calc.digit === parseInt(c[10], 10);
}

function inferIsoSpecs(sizeTypeRaw, isoCodeRaw, cargoRaw, grossKgRaw) {
    const st = String(sizeTypeRaw || '40HC').toUpperCase();
    const cargo = String(cargoRaw || 'dry').toLowerCase();
    const is20 = st.includes('20');
    const isReefer = cargo === 'reefer' || st.includes('RF') || st.includes('RH') || String(isoCodeRaw || '').includes('R');
    const isoCode = isoCodeRaw || (isReefer ? (is20 ? '22R1' : '45R1') : (is20 ? '22G1' : (st.includes('HC') ? '45G1' : '42G1')));
    const tareKg = isReefer ? (is20 ? 3080 : 4800) : (is20 ? 2280 : 3900);
    const grossKg = Math.max(tareKg + 1500, Math.round(parseFloat(grossKgRaw) || (is20 ? 21800 : 28400)));
    const netKg = Math.max(0, grossKg - tareKg);
    const cubeStr = isReefer ? (is20 ? '28.4 CBM (Reefer 20)' : '67.6 CBM (Reefer 40HC)') : (is20 ? '33.2 CBM (20GP)' : '76.4 CBM (40HC)');
    return { sizeLabel: st, isoCode, tareKg, grossKg, netKg, cubeStr, isReefer };
}

function buildDynamicOcrCatalog() {
    const truckByBox = {};
    (ocrDbTrucks || []).forEach(t => {
        if (t.container_number) truckByBox[String(t.container_number).toUpperCase()] = t;
    });

    const sortedDbContainers = [...(ocrDbContainers || [])].sort((a, b) => {
        const va = isStrictValidIso11(a.container_number) ? 0 : 1;
        const vb = isStrictValidIso11(b.container_number) ? 0 : 1;
        return va - vb;
    });

    const yardItems = [];
    const specialItems = [];

    sortedDbContainers.forEach((c, idx) => {
        const code = String(c.container_number || '').toUpperCase();
        if (!code) return;
        const trk = truckByBox[code] || (ocrDbTrucks[idx % Math.max(1, ocrDbTrucks.length)] || {});
        const sp = inferIsoSpecs(c.size_type, c.iso_code, c.cargo_type, c.gross_weight_kg);
        const loc = c.status === 'on_rail'
            ? 'Siding Rel KA'
            : `Blok ${c.block || 'A'}-${String(c.bay || 1).padStart(2, '0')}-${String(c.row || 1).padStart(2, '0')}-T${c.tier || 1}`;
        const ownerName = c.owner_company || ISO_OWNER_DIRECTORY[code.slice(0, 3)] || 'Shipping Line';
        const sealStr = (c.seal_number && c.seal_number !== '-') ? c.seal_number : `SL-${code.slice(0, 4)}-${8100 + idx}`;
        const item = {
            id: `YARD_${code}`,
            category: 'YARD',
            code,
            manifestCode: code,
            owner: code.slice(0, 3),
            ownerName,
            sizeLabel: sp.sizeLabel,
            sizeType: sp.isoCode,
            cargoType: String(c.cargo_type || 'dry').toUpperCase(),
            grossKg: sp.grossKg,
            tareKg: sp.tareKg,
            netKg: sp.netKg,
            cubeStr: sp.cubeStr,
            seal: sealStr,
            plate: trk.license_plate || 'B 9481 UIX',
            driver: trk.driver_name || 'Sopir Ekspedisi',
            lane: trk.gate_lane || 'IN-01',
            yardLoc: loc,
            customsStatus: c.customs_status || 'PENDING',
            dbStatusLabel: c.status === 'on_rail' ? 'TERMUAT DI REL KA' : 'TERDATA DI YARD',
            isAnomaly: false,
            anomalyNote: '',
            receiver: ownerName.toUpperCase().replace(/[^A-Z0-9]+/g, '_').slice(0, 22) || 'SHIPPING_LINE'
        };
        yardItems.push(item);

        const cTypeLower = String(c.cargo_type || '').toLowerCase();
        if (sp.isReefer || cTypeLower === 'dg' || cTypeLower === 'empty' || c.block === 'REEFER' || c.block === 'DG') {
            specialItems.push({ ...item, id: `SPEC_${code}`, category: 'SPECIAL' });
        }
    });

    // Antrean Truk Pra-Gate (dari tabel trucks queuing/scheduled + preadvice normal)
    const pregateItems = [];
    const seenPregate = new Set();
    (ocrDbTrucks || []).filter(t => ['queuing', 'scheduled', 'at_gate'].includes(String(t.status || '').toLowerCase()) && t.container_number).forEach((t, i) => {
        const code = String(t.container_number).toUpperCase();
        if (seenPregate.has(code)) return;
        seenPregate.add(code);
        const sp = inferIsoSpecs('40HC', '45G1', 'dry', t.weight_gross || 31200);
        pregateItems.push({
            id: `PRE_TRK_${code}`,
            category: 'PREGATE',
            code,
            manifestCode: code,
            owner: code.slice(0, 3),
            ownerName: t.company || ISO_OWNER_DIRECTORY[code.slice(0, 3)] || 'Armada Terjadwal',
            sizeLabel: sp.sizeLabel,
            sizeType: sp.isoCode,
            cargoType: String(t.mission_type || 'INBOUND').toUpperCase(),
            grossKg: sp.grossKg,
            tareKg: sp.tareKg,
            netKg: sp.netKg,
            cubeStr: sp.cubeStr,
            seal: `SL-${code.slice(0, 4)}-${9200 + i}`,
            plate: t.license_plate,
            driver: t.driver_name || 'Pengemudi Terjadwal',
            lane: t.gate_lane || 'IN-01',
            yardLoc: `Tujuan Blok ${t.target_block || 'B'}`,
            customsStatus: 'PRE_ADVICE_OK',
            dbStatusLabel: 'ANTREAN PRA-GATE',
            isAnomaly: false,
            anomalyNote: '',
            receiver: 'CIDP_PREGATE_EDI'
        });
    });

    (ocrDbPreadvice || []).filter(pa => !pa.anomaly_code && pa.container_number).forEach((pa) => {
        const code = String(pa.container_number).toUpperCase();
        if (seenPregate.has(code)) return;
        seenPregate.add(code);
        const sp = inferIsoSpecs(pa.size_type || '40HC', null, pa.cargo_type || 'dry', pa.declared_weight_kg || pa.declared_vgm_kg || 29500);
        pregateItems.push({
            id: `PRE_PA_${pa.pre_gate_code}`,
            category: 'PREGATE',
            code,
            manifestCode: code,
            owner: code.slice(0, 3),
            ownerName: pa.owner_company || ISO_OWNER_DIRECTORY[code.slice(0, 3)] || 'Booking Pre-Advice',
            sizeLabel: sp.sizeLabel,
            sizeType: sp.isoCode,
            cargoType: String(pa.cargo_type || 'DRY').toUpperCase(),
            grossKg: sp.grossKg,
            tareKg: sp.tareKg,
            netKg: sp.netKg,
            cubeStr: sp.cubeStr,
            seal: pa.seal_number || `SL-${code.slice(0, 4)}-701`,
            plate: pa.truck_plate || 'B 9102 KLP',
            driver: pa.driver_name || 'Sopir Pre-Advice',
            lane: 'IN-01',
            yardLoc: `${pa.pre_gate_code} → Blok ${pa.target_block || 'B'}`,
            customsStatus: pa.status || 'BOOKED',
            dbStatusLabel: `BOOKING ${pa.pre_gate_code}`,
            isAnomaly: false,
            anomalyNote: '',
            receiver: 'CIDP_PREGATE_EDI'
        });
    });

    // Katalog Uji Stiker Rusak / Salah Check-Digit / Anomali Nyata Pre-Advice DB
    const anomalyItems = [];
    (ocrDbPreadvice || []).filter(pa => !!pa.anomaly_code).forEach((pa) => {
        const manifestCode = String(pa.container_number || '').toUpperCase();
        const ocrReadCode = String(pa.actual_container_ocr || pa.container_number || '').toUpperCase();
        const sp = inferIsoSpecs(pa.size_type || '40HC', null, pa.cargo_type || 'dry', pa.actual_weight_kg || pa.declared_weight_kg || 32000);
        anomalyItems.push({
            id: `ANOM_DB_${pa.pre_gate_code}`,
            category: 'ANOMALY',
            code: ocrReadCode,
            manifestCode: manifestCode,
            owner: ocrReadCode.slice(0, 3),
            ownerName: `${pa.owner_company || 'Importir'} (${pa.pre_gate_code})`,
            sizeLabel: sp.sizeLabel,
            sizeType: sp.isoCode,
            cargoType: pa.anomaly_code,
            grossKg: sp.grossKg,
            tareKg: sp.tareKg,
            netKg: sp.netKg,
            cubeStr: sp.cubeStr,
            seal: pa.actual_seal_ocr || pa.seal_number || 'TAMPERED',
            plate: pa.truck_plate || 'B 3466 DPL',
            driver: pa.driver_name || 'Sopir Pemeriksaan',
            lane: 'IN-02',
            yardLoc: 'TERTAHAN DI GATE / BEHANDLE',
            customsStatus: 'HOLD_ANOMALY',
            dbStatusLabel: `DB ANOMALI: ${pa.anomaly_code}`,
            isAnomaly: true,
            anomalyCode: pa.anomaly_code,
            anomalyNote: pa.anomaly_title || 'Anomali Pre-Gate Terdeteksi',
            receiver: 'GATE_EXCEPTION_DESK'
        });
    });

    // Tambahkan 3 skenario salah baca optik kamera OCR (Stiker terkelupas / lumpur: 8 terbaca 3, 0 terbaca 6, kurang 1 digit)
    const baseValid = yardItems[0] || { code: 'TGHU9191100', ownerName: 'Textainer Group', plate: 'B 9481 UIX', seal: 'SL-TGHU-8100', grossKg: 28400, tareKg: 3900, netKg: 24500, sizeLabel: '40HC', sizeType: '45G1', cubeStr: '76.4 CBM (40HC)' };
    const calcBase = calcIsoMod11Expected(baseValid.code.slice(0, 10)) || { digit: 0 };
    const wrongD1 = (calcBase.digit + 5) % 10;
    const baseValid2 = yardItems[1] || { code: 'MSKU9821450', ownerName: 'Maersk Line', plate: 'B 9812 UIK', seal: 'SL-MSKU-8101', grossKg: 30200, tareKg: 3900, netKg: 26300, sizeLabel: '40HC', sizeType: '45G1', cubeStr: '76.4 CBM (40HC)' };
    const calcBase2 = calcIsoMod11Expected(baseValid2.code.slice(0, 10)) || { digit: 0 };
    const wrongD2 = (calcBase2.digit + 3) % 10;

    anomalyItems.unshift(
        {
            id: 'ANOM_OCR_DIRTY_1',
            category: 'ANOMALY',
            code: baseValid.code.slice(0, 10) + String(wrongD1),
            manifestCode: baseValid.code.slice(0, 10) + String(calcBase.digit),
            owner: baseValid.code.slice(0, 3),
            ownerName: `${baseValid.ownerName} (Cat Pintu Terkelupas)`,
            sizeLabel: baseValid.sizeLabel,
            sizeType: baseValid.sizeType,
            cargoType: 'OCR_CHECKSUM_FAIL',
            grossKg: baseValid.grossKg,
            tareKg: baseValid.tareKg,
            netKg: baseValid.netKg,
            cubeStr: baseValid.cubeStr,
            seal: baseValid.seal,
            plate: baseValid.plate,
            driver: 'Uji Kamera OCR',
            lane: 'IN-01',
            yardLoc: 'DITAHAN INTERLOCK OCR',
            customsStatus: 'OCR_MISMATCH',
            dbStatusLabel: 'CHECKSUM MOD-11 GAGAL',
            isAnomaly: true,
            anomalyCode: 'OCR_CHECKDIGIT_ERROR',
            anomalyNote: `Kamera membaca digit ke-11 '${wrongD1}' akibat stiker kotor, padahal rumus ISO Modulo-11 mewajibkan angka '${calcBase.digit}'.`,
            receiver: 'GATE_EXCEPTION_DESK'
        },
        {
            id: 'ANOM_OCR_DIRTY_2',
            category: 'ANOMALY',
            code: baseValid2.code.slice(0, 10) + String(wrongD2),
            manifestCode: baseValid2.code.slice(0, 10) + String(calcBase2.digit),
            owner: baseValid2.code.slice(0, 3),
            ownerName: `${baseValid2.ownerName} (Salah Ketik Sopir)`,
            sizeLabel: baseValid2.sizeLabel,
            sizeType: baseValid2.sizeType,
            cargoType: 'OCR_CHECKSUM_FAIL',
            grossKg: baseValid2.grossKg,
            tareKg: baseValid2.tareKg,
            netKg: baseValid2.netKg,
            cubeStr: baseValid2.cubeStr,
            seal: baseValid2.seal,
            plate: baseValid2.plate,
            driver: 'Uji Validasi Gate',
            lane: 'IN-03',
            yardLoc: 'DITAHAN INTERLOCK OCR',
            customsStatus: 'OCR_MISMATCH',
            dbStatusLabel: 'CHECKSUM MOD-11 GAGAL',
            isAnomaly: true,
            anomalyCode: 'OCR_CHECKDIGIT_ERROR',
            anomalyNote: `Angka terakhir '${wrongD2}' ditolak otomatis oleh sistem Gate karena seharusnya '${calcBase2.digit}'.`,
            receiver: 'GATE_EXCEPTION_DESK'
        }
    );

    // Interleave untuk tab 'ALL' agar Halaman 1 langsung menampilkan variasi Kontainer Yard, Truk Pra-Gate, Reefer, & Anomali OCR
    const interleaved = [];
    const seenIds = new Set();
    const pushUnique = (it) => {
        if (it && !seenIds.has(it.id)) {
            seenIds.add(it.id);
            interleaved.push(it);
        }
    };
    const maxLen = Math.max(yardItems.length, pregateItems.length, specialItems.length, anomalyItems.length);
    for (let i = 0; i < maxLen; i++) {
        if (yardItems[i]) pushUnique(yardItems[i]);
        if (pregateItems[i]) pushUnique(pregateItems[i]);
        if (specialItems[i]) pushUnique(specialItems[i]);
        if (anomalyItems[i]) pushUnique(anomalyItems[i]);
    }

    dynamicOcrCatalog = interleaved;

    const setCnt = (id, n) => { const el = document.getElementById(id); if (el) el.textContent = n; };
    setCnt('cntOcr-ALL', dynamicOcrCatalog.length);
    setCnt('cntOcr-YARD', yardItems.length);
    setCnt('cntOcr-PREGATE', pregateItems.length);
    setCnt('cntOcr-SPECIAL', specialItems.length);
    setCnt('cntOcr-ANOMALY', anomalyItems.length);

    const badge = document.getElementById('ocrDbTotalBadge');
    if (badge) badge.textContent = `${dynamicOcrCatalog.length} Sampel DB Siap Uji OCR`;
    const kpiEl = document.getElementById('kpiOcrDbCount');
    if (kpiEl) kpiEl.textContent = `${ocrDbContainers.length} Kontainer`;
}

function setOcrCatalogCategory(cat) {
    activeOcrCategory = cat || 'ALL';
    ['ALL', 'YARD', 'PREGATE', 'SPECIAL', 'ANOMALY'].forEach(k => {
        const btn = document.getElementById(`ocrTab-${k}`);
        if (!btn) return;
        if (k === activeOcrCategory) {
            btn.className = (k === 'ANOMALY')
                ? 'px-3 py-1.5 rounded-lg font-bold bg-rose-600 text-white shadow-2xs cursor-pointer transition'
                : 'px-3 py-1.5 rounded-lg font-bold bg-[#0170b9] text-white shadow-2xs cursor-pointer transition';
        } else {
            btn.className = (k === 'ANOMALY')
                ? 'px-3 py-1.5 rounded-lg font-semibold bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100 cursor-pointer transition'
                : 'px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition';
        }
    });
    filterDynamicOcrCatalog(true);
}

function filterDynamicOcrCatalog(resetPage = false) {
    if (resetPage) activeOcrPage = 1;
    const q = (document.getElementById('ocrCatalogSearch')?.value || '').trim().toLowerCase();
    filteredOcrItems = dynamicOcrCatalog.filter(it => {
        if (activeOcrCategory !== 'ALL' && it.category !== activeOcrCategory) return false;
        if (q !== '') {
            const hay = `${it.code} ${it.manifestCode} ${it.ownerName} ${it.plate} ${it.yardLoc} ${it.dbStatusLabel} ${it.anomalyNote}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
    renderDynamicOcrCatalogPage();
}

function changeOcrCatalogPage(delta) {
    const totalPages = Math.max(1, Math.ceil(filteredOcrItems.length / OCR_PAGE_SIZE));
    activeOcrPage = Math.max(1, Math.min(totalPages, activeOcrPage + delta));
    renderDynamicOcrCatalogPage();
}

function renderDynamicOcrCatalogPage() {
    const grid = document.getElementById('ocrDynamicCatalogGrid');
    if (!grid) return;

    const totalPages = Math.max(1, Math.ceil(filteredOcrItems.length / OCR_PAGE_SIZE));
    if (activeOcrPage > totalPages) activeOcrPage = totalPages;

    const pageInd = document.getElementById('ocrPageIndicator');
    const prevBtn = document.getElementById('btnOcrPrev');
    const nextBtn = document.getElementById('btnOcrNext');
    if (pageInd) pageInd.textContent = `Hal ${activeOcrPage}/${totalPages}`;
    if (prevBtn) prevBtn.disabled = (activeOcrPage <= 1);
    if (nextBtn) nextBtn.disabled = (activeOcrPage >= totalPages);

    if (filteredOcrItems.length === 0) {
        grid.innerHTML = `<div class="col-span-full py-8 text-center text-slate-400 text-xs">Tidak ada kontainer atau armada yang cocok dengan pencarian Anda.</div>`;
        return;
    }

    const startIdx = (activeOcrPage - 1) * OCR_PAGE_SIZE;
    const slice = filteredOcrItems.slice(startIdx, startIdx + OCR_PAGE_SIZE);

    grid.innerHTML = slice.map((it, localIdx) => {
        const gIdx = startIdx + localIdx;
        const isSelected = activeOcrSample && activeOcrSample.id === it.id;
        const fmtCode = it.code.length === 11 ? `${it.code.slice(0, 4)} ${it.code.slice(4, 10)}-${it.code[10]}` : it.code;
        const borderCls = isSelected
            ? (it.isAnomaly ? 'border-2 border-rose-600 bg-rose-50/70 shadow-xs' : 'border-2 border-[#0170b9] bg-blue-50/50 shadow-xs')
            : (it.isAnomaly ? 'border border-rose-200 bg-rose-50/30 hover:border-rose-400' : 'border border-slate-200 bg-white hover:border-blue-300');
        const statusPill = it.isAnomaly
            ? `<span class="px-1.5 py-0.5 bg-rose-100 text-rose-700 text-[9.5px] font-extrabold rounded shrink-0">Anomali</span>`
            : `<span class="px-1.5 py-0.5 bg-emerald-100 text-emerald-700 text-[9.5px] font-extrabold rounded shrink-0">${escapeGateHtml(it.sizeLabel)}</span>`;

        return `
            <button type="button" onclick="selectDynamicOcrIdx(${gIdx})" class="p-3 rounded-xl ${borderCls} text-left transition-all flex flex-col justify-between gap-1.5 cursor-pointer">
                <div class="flex items-start justify-between gap-1.5 w-full">
                    <span class="text-[9.5px] font-bold ${it.isAnomaly ? 'text-rose-600' : 'text-[#0170b9]'} uppercase truncate">${escapeGateHtml(it.ownerName)}</span>
                    ${statusPill}
                </div>
                <div class="font-mono font-black text-sm ${it.isAnomaly ? 'text-rose-800' : 'text-slate-900'} tracking-tight">${escapeGateHtml(fmtCode)}</div>
                <div class="flex items-center justify-between text-[10px] text-slate-500 font-mono w-full pt-1 border-t border-slate-100">
                    <span class="truncate"><i class="fa-solid fa-truck-front mr-1 text-slate-400"></i>${escapeGateHtml(it.plate)}</span>
                    <span class="truncate font-sans font-semibold ${it.isAnomaly ? 'text-rose-600' : 'text-slate-600'}">${escapeGateHtml(it.yardLoc)}</span>
                </div>
            </button>
        `;
    }).join('');
}

function selectDynamicOcrIdx(globalFilteredIdx) {
    const sample = filteredOcrItems[globalFilteredIdx];
    if (!sample) return;
    applyOcrSampleToPortal(sample, true);
    renderDynamicOcrCatalogPage();
}

function pickRandomDbOcrSample() {
    if (!dynamicOcrCatalog.length) return;
    const rnd = dynamicOcrCatalog[Math.floor(Math.random() * dynamicOcrCatalog.length)];
    applyOcrSampleToPortal(rnd, true);
    renderDynamicOcrCatalogPage();
}

function applyOcrSampleToPortal(sample, runScanAnim = true) {
    activeOcrSample = sample;
    const code = String(sample.code || '').toUpperCase();
    const main10 = code.length >= 10 ? `${code.slice(0, 4)} ${code.slice(4, 10)}` : code;
    const chk = code.length >= 11 ? code[10] : '?';

    // Update Rear Door & Front ANPR Graphics
    const doorNo = document.getElementById('door-container-no');
    if (doorNo) doorNo.innerHTML = `${escapeGateHtml(main10)}<span class="ml-1 px-1 border ${sample.isAnomaly ? 'border-rose-400 bg-rose-600/40 text-rose-200' : 'border-white/40 bg-white/10 text-white'} rounded">${escapeGateHtml(chk)}</span>`;
    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    setTxt('door-sizetype', sample.sizeType || '45G1');
    setTxt('door-max-gross', `${Number(sample.grossKg || 28400).toLocaleString('id-ID')} KG`);
    setTxt('door-tare', `${Number(sample.tareKg || 3900).toLocaleString('id-ID')} KG`);
    setTxt('door-payload', `${Number(sample.netKg || 24500).toLocaleString('id-ID')} KG`);
    setTxt('door-cube', sample.cubeStr || '76.4 CBM');
    setTxt('door-bottom-code', code);
    setTxt('door-yard-loc', sample.yardLoc || 'Gate Inbound');
    setTxt('ocr-fps-tag', `LAJUR ${sample.lane || 'IN-01'} • 1080P HDR`);

    const plateTag = document.getElementById('door-anpr-plate');
    if (plateTag) plateTag.innerHTML = `<i class="fa-solid fa-truck-front mr-1"></i>ANPR: ${escapeGateHtml(sample.plate || 'B 9481 UIX')}`;

    const sealTag = document.getElementById('door-seal-tag');
    const isSealBroken = /TAMPER|BROKEN|PUTUS/i.test(sample.seal || '');
    if (sealTag) {
        sealTag.textContent = `SEAL: ${sample.seal || '-'}`;
        sealTag.className = isSealBroken
            ? 'text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-rose-600 text-white animate-pulse'
            : 'text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-800 border border-slate-600 text-slate-300';
    }

    const inp = document.getElementById('iso-input-container');
    if (inp) inp.value = code;
    setTxt('iso-char-count', `${code.length}/11`);

    recalculateISO(code, sample);
    if (runScanAnim) triggerOcrDoorScan(sample.isAnomaly);
}

function handleContainerInput(val) {
    const clean = String(val || '').replace(/[^a-zA-Z0-9]/g, '').toUpperCase().slice(0, 11);
    const inp = document.getElementById('iso-input-container');
    if (inp) inp.value = clean;
    const cnt = document.getElementById('iso-char-count');
    if (cnt) cnt.textContent = clean.length + '/11';

    // Cari apakah kode yang diketik ada di katalog DB
    const matchedSample = dynamicOcrCatalog.find(it => it.code === clean);
    if (matchedSample) {
        applyOcrSampleToPortal(matchedSample, false);
    } else {
        activeOcrSample = {
            id: 'CUSTOM',
            code: clean,
            manifestCode: clean,
            owner: clean.slice(0, 3),
            ownerName: ISO_OWNER_DIRECTORY[clean.slice(0, 3)] || 'Input Manual Operator',
            sizeLabel: '40HC',
            sizeType: '45G1',
            grossKg: 28500,
            tareKg: 3900,
            netKg: 24600,
            cubeStr: '76.4 CBM',
            seal: 'SL-MANUAL-01',
            plate: 'B 9812 UIK',
            lane: 'IN-01',
            yardLoc: 'Verifikasi Kalkulator OCR',
            isAnomaly: false,
            receiver: 'MANUAL_EDI_CHECK'
        };
        const doorNo = document.getElementById('door-container-no');
        const main10 = clean.length >= 10 ? `${clean.slice(0, 4)} ${clean.slice(4, 10)}` : clean;
        const chk = clean.length >= 11 ? clean[10] : '?';
        if (doorNo) doorNo.innerHTML = `${escapeGateHtml(main10)}<span class="ml-1 px-1 border border-white/40 bg-white/10 rounded">${escapeGateHtml(chk)}</span>`;
        const btm = document.getElementById('door-bottom-code');
        if (btm) btm.textContent = clean || '-';
        recalculateISO(clean, null);
    }
}

function autoCompleteValidIsoDigit() {
    const inp = document.getElementById('iso-input-container');
    if (!inp) return;
    let raw = inp.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    if (raw.length < 10) {
        raw = (ocrDbContainers[0]?.container_number || 'TGHU9191100').slice(0, 10);
    }
    const first10 = raw.slice(0, 10);
    const calc = calcIsoMod11Expected(first10);
    if (!calc) {
        if (window.cidpToast) window.cidpToast('Format Belum Sesuai', 'Masukkan 4 huruf kode pemilik + 6 angka seri (contoh: MSKU982145).', 'warning');
        return;
    }
    const validFull = `${first10}${calc.digit}`;
    handleContainerInput(validFull);
    triggerOcrDoorScan(false);
    if (window.cidpToast) window.cidpToast('Check Digit ISO 6346 Dihitung', `Kode valid lengkap: ${validFull} (Modulo-11 = ${calc.digit}).`, 'success');
}

function corruptOcrCheckDigit() {
    const inp = document.getElementById('iso-input-container');
    if (!inp) return;
    let raw = inp.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    if (!/^[A-Z]{4}[0-9]{6,7}$/.test(raw)) {
        raw = ocrDbContainers[0]?.container_number || 'TGHU9191100';
    }
    const first10 = raw.slice(0, 10);
    const calc = calcIsoMod11Expected(first10) || { digit: 0 };
    let wrongDigit = (calc.digit + 5) % 10;
    if ((ocrDbContainers || []).some(c => String(c.container_number || '').toUpperCase() === `${first10}${wrongDigit}`)) {
        wrongDigit = (calc.digit + 7) % 10;
    }
    const corrupted = `${first10}${wrongDigit}`;
    inp.value = corrupted;
    document.getElementById('iso-char-count').textContent = '11/11';

    const doorNo = document.getElementById('door-container-no');
    if (doorNo) doorNo.innerHTML = `${escapeGateHtml(first10.slice(0, 4))} ${escapeGateHtml(first10.slice(4, 10))}<span class="ml-1 px-1 border border-rose-400 bg-rose-600/50 text-rose-100 rounded">${wrongDigit}</span>`;
    document.getElementById('door-bottom-code').textContent = corrupted;

    recalculateISO(corrupted, {
        isAnomaly: true,
        anomalyCode: 'OCR_CHECKDIGIT_ERROR',
        manifestCode: `${first10}${calc.digit}`,
        anomalyNote: `Simulasi stiker kontainer rusak/lumpur: kamera membaca angka ke-11 '${wrongDigit}', padahal rumus Modulo-11 mewajibkan '${calc.digit}'.`
    });
    triggerOcrDoorScan(true);
}

function recalculateISO(code, sampleCtx = null) {
    const tbody = document.getElementById('iso-calc-tbody');
    if (!tbody) return;
    tbody.innerHTML = '';

    const ownerCodeEl = document.getElementById('iso-owner-code');
    const ownerNameEl = document.getElementById('iso-owner-name');
    const catCodeEl = document.getElementById('iso-cat-code');
    const serialCodeEl = document.getElementById('iso-serial-code');
    const checkDigitEl = document.getElementById('iso-check-digit');
    const checkSubEl = document.getElementById('iso-check-sub');
    const checkBoxEl = document.getElementById('iso-check-box');
    const badgeStatus = document.getElementById('iso-badge-status');
    const sumTotalEl = document.getElementById('iso-sum-total');
    const modFormulaEl = document.getElementById('iso-mod-formula');
    const verdictCard = document.getElementById('iso-verdict-card');
    const verdictText = document.getElementById('iso-verdict-text');
    const bbox = document.getElementById('bbox-container');
    const bboxConf = document.getElementById('bbox-conf-label');

    const matchedDbCntr = (ocrDbContainers || []).find(c => String(c.container_number || '').toUpperCase() === code);
    const matchedDbTrk  = (ocrDbTrucks || []).find(t => String(t.container_number || '').toUpperCase() === code);
    const matchedDbPreadviceAnom = (ocrDbPreadvice || []).find(pa =>
        pa.anomaly_code && (String(pa.actual_container_ocr || '').toUpperCase() === code || (sampleCtx && sampleCtx.anomalyCode && String(pa.container_number || '').toUpperCase() === code))
    );

    if (!code || code.length < 4) {
        ownerCodeEl.textContent = '---';
        ownerNameEl.textContent = 'Menunggu Input';
        catCodeEl.textContent = '-';
        serialCodeEl.textContent = '------';
        checkDigitEl.textContent = '-';
        checkSubEl.textContent = 'Belum Lengkap';
        sumTotalEl.textContent = '0';
        modFormulaEl.textContent = '-';
        updateOcrDbCrossCheckCard(code, matchedDbCntr, sampleCtx, true, null);
        return;
    }

    const owner = code.substring(0, 3);
    ownerCodeEl.textContent = owner;
    ownerNameEl.textContent = matchedDbCntr?.owner_company || sampleCtx?.ownerName || ISO_OWNER_DIRECTORY[owner] || 'International BIC Owner';

    const cat = code.length >= 4 ? code[3] : '-';
    catCodeEl.textContent = cat;

    const serial = code.length >= 10 ? code.substring(4, 10) : (code.length > 4 ? code.substring(4) : '------');
    serialCodeEl.textContent = serial;

    let totalSum = 0;
    const calcLen = Math.min(code.length, 10);

    for (let i = 0; i < calcLen; i++) {
        const char = code[i];
        const val = getIsoCharValue(char);
        const weight = Math.pow(2, i);
        const product = val * weight;
        totalSum += product;

        const tr = document.createElement('tr');
        tr.className = "hover:bg-slate-50 transition-colors";
        tr.innerHTML = `
            <td class="py-1.5 px-3 text-center text-gray-400 font-bold">${i}</td>
            <td class="py-1.5 px-3 text-center font-bold text-gray-900 bg-slate-50/50">${escapeGateHtml(char)}</td>
            <td class="py-1.5 px-3 text-center text-blue-600">${val}</td>
            <td class="py-1.5 px-3 text-center text-gray-500">2<sup>${i}</sup> = ${weight}</td>
            <td class="py-1.5 px-3 text-right font-bold text-gray-800">${product.toLocaleString('id-ID')}</td>
        `;
        tbody.appendChild(tr);
    }

    sumTotalEl.textContent = totalSum.toLocaleString('id-ID');

    if (code.length >= 10) {
        const rem = totalSum % 11;
        const expectedCheck = (rem === 10) ? 0 : rem;
        const suggestedValid = `${code.slice(0, 10)}${expectedCheck}`;
        modFormulaEl.textContent = `${totalSum.toLocaleString('id-ID')} mod 11 = ${rem} → Check Digit Standar = ${expectedCheck}`;

        if (code.length >= 11) {
            const actualCheck = parseInt(code[10], 10);
            checkDigitEl.textContent = isNaN(actualCheck) ? code[10] : actualCheck;
            const strictMatch = (actualCheck === expectedCheck);
            const isExplicitAnomaly = Boolean((sampleCtx && sampleCtx.isAnomaly) || matchedDbPreadviceAnom);

            if (strictMatch && !isExplicitAnomaly) {
                badgeStatus.className = "px-3 py-1 bg-emerald-100 text-emerald-800 rounded-full font-bold text-xs self-start sm:self-auto flex items-center space-x-1";
                badgeStatus.innerHTML = '<i class="fa-solid fa-circle-check"></i><span id="iso-badge-text">VALID ISO 6346</span>';
                checkBoxEl.className = "bg-emerald-50 border border-emerald-200 rounded-xl p-2.5";
                checkDigitEl.className = "font-mono font-extrabold text-sm text-emerald-700";
                checkSubEl.className = "text-[10px] text-emerald-600 font-semibold block";
                checkSubEl.textContent = `Cocok (Modulo-11 = ${expectedCheck})`;
                verdictCard.className = "bg-emerald-500 text-white px-4 py-2.5 rounded-xl text-center shadow-xs flex-shrink-0 min-w-[140px]";
                verdictText.textContent = "VALID PASS";
                if (bbox) bbox.className = "inline-block p-1.5 border-2 border-dashed border-emerald-400 bg-emerald-950/40 rounded transition-all";
                if (bboxConf) { bboxConf.className = "text-[9px] font-mono text-emerald-300 text-left"; bboxConf.textContent = "OCR CONF: 99.6% [VALID]"; }
                updateOcrDbCrossCheckCard(code, matchedDbCntr, sampleCtx, true, null);
            } else if (!strictMatch && (matchedDbCntr || matchedDbTrk) && !isExplicitAnomaly) {
                // Kontainer aktif terdaftar di tabel containers SSoT (Whitelisted Legacy Seed)
                badgeStatus.className = "px-3 py-1 bg-emerald-100 text-emerald-800 rounded-full font-bold text-xs self-start sm:self-auto flex items-center space-x-1";
                badgeStatus.innerHTML = '<i class="fa-solid fa-database"></i><span id="iso-badge-text">TERDAFTAR MANIFEST DB</span>';
                checkBoxEl.className = "bg-blue-50 border border-blue-200 rounded-xl p-2.5";
                checkDigitEl.className = "font-mono font-extrabold text-sm text-[#0170b9]";
                checkSubEl.className = "text-[10px] text-[#0170b9] font-semibold block";
                checkSubEl.textContent = `Manifest SSoT (ISO=${expectedCheck})`;
                verdictCard.className = "bg-[#0170b9] text-white px-4 py-2.5 rounded-xl text-center shadow-xs flex-shrink-0 min-w-[140px]";
                verdictText.textContent = "SSoT VERIFIED";
                if (bbox) bbox.className = "inline-block p-1.5 border-2 border-dashed border-emerald-400 bg-emerald-950/40 rounded transition-all";
                if (bboxConf) { bboxConf.className = "text-[9px] font-mono text-emerald-300 text-left"; bboxConf.textContent = "OCR CONF: 99.4% [SSoT-DB]"; }
                updateOcrDbCrossCheckCard(code, matchedDbCntr, sampleCtx, true, null);
            } else {
                // Gagal Checksum atau Kasus Anomali Pre-Gate!
                badgeStatus.className = "px-3 py-1 bg-rose-100 text-rose-800 rounded-full font-bold text-xs self-start sm:self-auto flex items-center space-x-1";
                badgeStatus.innerHTML = `<i class="fa-solid fa-triangle-exclamation"></i><span id="iso-badge-text">${strictMatch ? 'INTERLOCK ANOMALI GATE' : 'CHECKSUM GAGAL'}</span>`;
                checkBoxEl.className = "bg-rose-50 border border-rose-200 rounded-xl p-2.5";
                checkDigitEl.className = "font-mono font-extrabold text-sm text-rose-700";
                checkSubEl.className = "text-[10px] text-rose-600 font-semibold block";
                checkSubEl.textContent = strictMatch ? (sampleCtx?.anomalyCode || 'Tertahan SOP') : `Salah! Seharusnya ${expectedCheck}`;
                verdictCard.className = "bg-rose-600 text-white px-4 py-2.5 rounded-xl text-center shadow-xs flex-shrink-0 min-w-[140px]";
                verdictText.textContent = strictMatch ? "HOLD INTERLOCK" : "MISMATCH (GAGAL)";
                if (bbox) bbox.className = "inline-block p-1.5 border-2 border-dashed border-rose-400 bg-rose-950/60 rounded transition-all";
                if (bboxConf) { bboxConf.className = "text-[9px] font-mono text-rose-300 text-left"; bboxConf.textContent = "ALERT: INTERLOCK / OCR ERROR!"; }
                updateOcrDbCrossCheckCard(code, matchedDbCntr, sampleCtx || matchedDbPreadviceAnom, false, strictMatch ? null : suggestedValid);
            }
        } else {
            checkDigitEl.textContent = expectedCheck;
            checkSubEl.textContent = `Klik Hitung untuk lengkapi '${expectedCheck}'`;
            verdictCard.className = "bg-amber-500 text-white px-4 py-2.5 rounded-xl text-center shadow-xs flex-shrink-0 min-w-[140px]";
            verdictText.textContent = "KURANG 1 DIGIT";
            updateOcrDbCrossCheckCard(code, null, sampleCtx, false, suggestedValid);
        }
    } else {
        modFormulaEl.textContent = 'Ketik minimal 10 karakter (4 huruf + 6 angka) untuk menghitung Modulo-11';
        updateOcrDbCrossCheckCard(code, matchedDbCntr, sampleCtx, true, null);
    }
}

function updateOcrDbCrossCheckCard(code, dbCntr, sampleCtx, isPass, suggestedFix) {
    const card = document.getElementById('ocrDbStatusCard');
    const badge = document.getElementById('ocrDbMatchBadge');
    const body = document.getElementById('ocrDbMatchBody');
    if (!card || !badge || !body) return;

    if (!isPass) {
        card.className = "mt-3.5 p-3.5 rounded-xl border-2 border-rose-300 bg-rose-50 space-y-2 text-xs";
        badge.className = "px-2 py-0.5 rounded text-[10px] font-extrabold bg-rose-600 text-white";
        badge.textContent = "DITAHAN INTERLOCK GATE";
        const note = sampleCtx?.anomalyNote || sampleCtx?.anomaly_title || `Kode '${code}' gagal uji matematis Check Digit ISO 6346 sehingga palang Gate otomatis mengunci.`;
        body.innerHTML = `
            <div class="text-rose-900 font-semibold leading-snug">${escapeGateHtml(note)}</div>
            <div class="flex flex-wrap items-center gap-2 pt-1">
                ${suggestedFix ? `<button type="button" onclick="handleContainerInput('${escapeGateHtml(suggestedFix)}'); triggerOcrDoorScan(false);" class="px-2.5 py-1 rounded-lg bg-[#0170b9] hover:bg-blue-800 text-white text-[11px] font-bold cursor-pointer"><i class="fa-solid fa-wand-magic-sparkles mr-1"></i>Koreksi Otomatis ke ${escapeGateHtml(suggestedFix)} &rarr;</button>` : ''}
                <a href="dashboard.php?page=integration" class="px-2.5 py-1 rounded-lg bg-white hover:bg-rose-100 text-rose-700 border border-rose-300 text-[11px] font-bold">Buka Resolusi SOP &amp; BA</a>
            </div>
        `;
    } else if (dbCntr) {
        card.className = "mt-3.5 p-3.5 rounded-xl border border-emerald-200 bg-emerald-50/60 space-y-1.5 text-xs";
        badge.className = "px-2 py-0.5 rounded text-[10px] font-extrabold bg-emerald-100 text-emerald-800";
        badge.textContent = dbCntr.status === 'on_rail' ? 'TERMUAT DI KERETA KA' : 'AKTIF DI DATABASE YARD';
        const loc = dbCntr.status === 'on_rail' ? 'Siding Rel Pasoso' : `Blok ${dbCntr.block || 'A'}-${String(dbCntr.bay || 1).padStart(2, '0')}-${String(dbCntr.row || 1).padStart(2, '0')}-T${dbCntr.tier || 1}`;
        body.innerHTML = `
            <div class="grid grid-cols-2 gap-1.5 text-[11px]">
                <div><span class="text-slate-500">Pemilik:</span> <strong class="text-slate-900">${escapeGateHtml(dbCntr.owner_company || '-')}</strong></div>
                <div><span class="text-slate-500">Lokasi DB:</span> <strong class="font-mono text-[#0170b9]">${escapeGateHtml(loc)}</strong></div>
                <div><span class="text-slate-500">Bea Cukai:</span> <strong class="text-emerald-700">${escapeGateHtml(dbCntr.customs_status || 'PENDING')}</strong></div>
                <div><span class="text-slate-500">Berat DB:</span> <strong class="font-mono">${Number(dbCntr.gross_weight_kg || 28400).toLocaleString('id-ID')} kg</strong></div>
            </div>
        `;
    } else if (sampleCtx && sampleCtx.category === 'PREGATE') {
        card.className = "mt-3.5 p-3.5 rounded-xl border border-amber-200 bg-amber-50/60 space-y-1 text-xs";
        badge.className = "px-2 py-0.5 rounded text-[10px] font-extrabold bg-amber-100 text-amber-800";
        badge.textContent = "TERJADWAL PRA-GATE";
        body.innerHTML = `<div class="text-slate-700">Armada <strong class="font-mono">${escapeGateHtml(sampleCtx.plate)}</strong> (${escapeGateHtml(sampleCtx.ownerName)}) siap diproses masuk menuju <strong>${escapeGateHtml(sampleCtx.yardLoc)}</strong>. Klik tombol oranye di bawah untuk eksekusi Gate-In!</div>`;
    } else {
        card.className = "mt-3.5 p-3.5 rounded-xl border border-blue-200 bg-blue-50/50 space-y-1 text-xs";
        badge.className = "px-2 py-0.5 rounded text-[10px] font-extrabold bg-blue-100 text-[#0170b9]";
        badge.textContent = "VALID ISO • SIap REGISTRASI";
        body.innerHTML = `<div class="text-slate-700">Nomor kontainer sah secara standar internasional ISO 6346 dan belum tercatat di lapangan. Siap didaftarkan masuk melalui Gate-In.</div>`;
    }
}

function triggerOcrDoorScan(isError = false) {
    const scanline = document.getElementById('ocr-scanline');
    const confTag = document.getElementById('ocr-overall-conf');
    const latencyTag = document.getElementById('ocr-latency-val');
    const voteTag = document.getElementById('ocr-camera-vote');
    const bbox = document.getElementById('bbox-container');

    if (scanline) {
        scanline.style.opacity = '1';
        scanline.style.top = '0%';
        scanline.style.transition = 'top 0.55s ease-in-out, opacity 0.25s ease';
        setTimeout(() => { scanline.style.top = '100%'; }, 40);
        setTimeout(() => { scanline.style.opacity = '0'; scanline.style.top = '0%'; }, 650);
    }

    const latency = Math.floor(Math.random() * 35) + 155;
    const conf = isError ? (74.2 + Math.random() * 8.5).toFixed(1) : (99.1 + Math.random() * 0.7).toFixed(1);
    if (latencyTag) latencyTag.textContent = latency + ' ms';
    if (confTag) {
        confTag.textContent = conf + '%';
        confTag.className = isError ? 'font-bold text-rose-600 text-sm' : 'font-bold text-emerald-700 text-sm';
    }
    if (voteTag) voteTag.textContent = isError ? 'Check-Digit Ditolak!' : '4/4 Kamera Sinkron';

    if (bbox) {
        const ringCls = isError ? 'ring-rose-400' : 'ring-emerald-400';
        bbox.classList.add('ring-4', ringCls);
        setTimeout(() => bbox.classList.remove('ring-4', ringCls), 500);
    }
}

async function refreshOcrCatalogFromLiveDb() {
    const btn = document.getElementById('btnSyncOcrDb');
    if (btn) btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-[11px]"></i><span>Sync...</span>';
    try {
        const res = await fetch('api/stream_twin.php?poll=1&force=1');
        const st = await res.json();
        if (st && st.physical) {
            const liveBoxes = [].concat(st.physical.active_slots || [], st.physical.in_transit_containers || [], st.physical.on_rail_containers || []);
            if (liveBoxes.length > 0) {
                ocrDbContainers = liveBoxes.map(s => ({
                    container_number: s.container_number,
                    size_type: s.size_type,
                    cargo_type: s.type,
                    seal_number: s.seal_number,
                    owner_company: s.owner,
                    block: s.block,
                    bay: s.bay,
                    row: s.row,
                    tier: s.tier,
                    customs_status: s.customs,
                    gross_weight_kg: s.weight,
                    status: s.status
                }));
            }
            if (Array.isArray(st.physical.trucks)) {
                ocrDbTrucks = st.physical.trucks;
            }
            buildDynamicOcrCatalog();
            filterDynamicOcrCatalog(false);
            if (window.cidpToast) cidpToast('Katalog OCR Tersinkronisasi', `${ocrDbContainers.length} kontainer & armada terbaru berhasil ditarik dari MySQL.`, 'success');
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Gagal Sync DB OCR', e.message, 'warning');
    } finally {
        if (btn) btn.innerHTML = '<i class="fa-solid fa-rotate text-[11px]"></i><span>Sync DB Terbaru</span>';
    }
}

function sendOcrToLiveGateTrigger() {
    const currentCode = (document.getElementById('iso-input-container')?.value || '').trim().toUpperCase();
    const s = activeOcrSample || dynamicOcrCatalog[0] || {};
    const plate = s.plate || 'B 9812 UIK';
    const gross = Math.round(s.grossKg || 32450);
    const lane = (s.lane && s.lane.startsWith('IN-')) ? s.lane : 'IN-01';

    switchGateTab('tab-simulasi');
    if (document.getElementById('sgiFlow')) document.getElementById('sgiFlow').value = 'IMPORT_FULL';
    if (typeof window.rebuildSgiDatalist === 'function') window.rebuildSgiDatalist('IMPORT_FULL');
    if (document.getElementById('sgiCtr')) document.getElementById('sgiCtr').value = currentCode;
    if (document.getElementById('sgiPlate')) document.getElementById('sgiPlate').value = plate;
    if (document.getElementById('sgiVgm')) document.getElementById('sgiVgm').value = gross;
    if (document.getElementById('sgiLane')) document.getElementById('sgiLane').value = lane;
    if (typeof window.fillFromExpected === 'function') window.fillFromExpected(currentCode);

    const formCard = document.getElementById('sgiTriggerForm');
    if (formCard) {
        formCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        formCard.classList.add('ring-4', 'ring-orange-400');
        setTimeout(() => formCard.classList.remove('ring-4', 'ring-orange-400'), 2200);
    }
    if (window.cidpToast) {
        cidpToast('Data OCR Dikirim ke Trigger Gate-In', `Kontainer ${currentCode} & Truk ${plate} siap dikonfirmasi pada panel Trigger Gate-In.`, 'success');
    }
}

function transferOcrToGateLane() {
    return sendOcrToLiveGateTrigger();
}

// ===========================================================================
// UN/EDIFACT CODECO ENGINE JAVASCRIPT
// ===========================================================================
let currentEdifactPayload = "";

function generateEdifactCodecoString(preset) {
    const s = preset || activeOcrSample || dynamicOcrCatalog[0] || { code: 'TGHU9191100', plate: 'B9481UIX', grossKg: 28400, owner: 'TGH', sizeType: '45G1', seal: 'SL-TGHU-01', receiver: 'SHIPPING_LINE' };
    const now = new Date();
    const ymd = now.getFullYear().toString() +
                String(now.getMonth() + 1).padStart(2, '0') +
                String(now.getDate()).padStart(2, '0');
    const hm = String(now.getHours()).padStart(2, '0') + String(now.getMinutes()).padStart(2, '0');
    const refNum = 'CIDP' + ymd + hm;
    const cleanPlate = String(s.plate || 'B9812UIK').replace(/\s+/g, '');
    const cleanWeight = String(Math.round(s.grossKg || 28400));
    const cleanSeal = String(s.seal || 'SL001').replace(/^SEAL:\s*/i, '');

    return `UNA:+.? '
UNB+UNOA:2+CIDP_DRY_PORT+${s.receiver || 'SHIPPING_LINE'}+${ymd}:${hm}+${refNum}'
BGM+34+GP-${ymd}-0042+9'
TDT+20++1++TRUCK:CIDP_GATE+${cleanPlate}'
RFF+SI:CIDP-SI-${ymd}'
NAD+CF+${s.owner || (s.code || 'MSK').slice(0, 3)}:172:20'
EQD+CN+${s.code}+${s.sizeType || '45G1'}:102:5++2+5'
MEA+WT++KGM:${cleanWeight}'
SEL+${cleanSeal}+CA'
UNT+9+${refNum}'
UNZ+1+${refNum}'`;
}

function openEdifactModal(customPreset) {
    const preset = customPreset || activeOcrSample || dynamicOcrCatalog[0];
    currentEdifactPayload = generateEdifactCodecoString(preset);

    const rawPre = document.getElementById('edifact-raw-text');
    const recvTag = document.getElementById('edi-receiver-tag');
    if (rawPre) rawPre.textContent = currentEdifactPayload;
    if (recvTag) recvTag.textContent = preset?.receiver || 'SHIPPING_LINE';

    const modal = document.getElementById('edifactModal');
    if (modal) modal.classList.remove('hidden');
}

function openEdifactModalCurrent() {
    openEdifactModal(activeOcrSample);
}

function closeEdifactModal() {
    const modal = document.getElementById('edifactModal');
    if (modal) modal.classList.add('hidden');
}

function copyEdifactText() {
    if (!currentEdifactPayload) return;
    navigator.clipboard.writeText(currentEdifactPayload).then(() => {
        const btnText = document.getElementById('copy-edi-btn-text');
        if (btnText) {
            btnText.textContent = "Tersalin ke Clipboard!";
            setTimeout(() => {
                btnText.textContent = "Salin Pesan EDI";
            }, 2000);
        }
    }).catch(() => {
        if (window.cidpToast) cidpToast('Info Salin EDI', 'Silakan blok dan salin teks EDI secara manual.', 'info');
    });
}

function downloadEdifactFile() {
    if (!currentEdifactPayload) return;
    const code = activeOcrSample?.code || document.getElementById('iso-input-container')?.value || 'CIDP';
    const filename = `CODECO_${code}.edi`;
    const blob = new Blob([currentEdifactPayload], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
}

// Universal Inter-Module Deep-Linking & Live DB OCR Initializer (Gate Modul)
document.addEventListener('DOMContentLoaded', () => {
    buildDynamicOcrCatalog();
    filterDynamicOcrCatalog(true);

    const urlParams = new URLSearchParams(window.location.search);
    const tabParam = urlParams.get('tab');
    const modeParam = urlParams.get('mode');
    const actionParam = urlParams.get('action');
    const searchParam = urlParams.get('search') || urlParams.get('ctr');

    if (tabParam) {
        let targetTab = tabParam.startsWith('tab-') ? tabParam : ('tab-' + tabParam);
        if (['tab-simulasi', 'tab-ocr-iso', 'tab-dcsa'].includes(targetTab)) {
            switchGateTab(targetTab);
        }
    }

    if (modeParam === 'pickup_in' || (modeParam === 'trigger_in' && (urlParams.get('flow') || '').toUpperCase() === 'PICKUP_CHASSIS')) {
        switchGateTab('tab-simulasi');
        const ctr   = (urlParams.get('ctr') || '').toUpperCase().trim();
        const plate = (urlParams.get('plate') || 'B 9721 BKS').toUpperCase().trim();
        if (document.getElementById('sgiFlow')) document.getElementById('sgiFlow').value = 'PICKUP_CHASSIS';
        if (typeof window.rebuildSgiDatalist === 'function') window.rebuildSgiDatalist('PICKUP_CHASSIS');
        if (ctr && document.getElementById('sgiCtr')) document.getElementById('sgiCtr').value = ctr;
        if (plate && document.getElementById('sgiPlate')) document.getElementById('sgiPlate').value = plate;
        if (document.getElementById('sgiLane')) document.getElementById('sgiLane').value = 'IN-04';
        if (typeof window.syncSmartGateRulePreview === 'function') window.syncSmartGateRulePreview();
        const formCard = document.getElementById('sgiTriggerForm');
        if (formCard) {
            formCard.classList.add('ring-2', 'ring-[#0170b9]', 'bg-blue-50/40');
            formCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (window.cidpToast) {
            cidpToast('Siap Gate-In Chassis Penjemput', `Chassis ${plate} siap dikonfirmasi masuk untuk mengambil ${ctr}.`, 'info');
        }
    } else if (modeParam === 'trigger_in') {
        switchGateTab('tab-simulasi');
        const ctr   = (urlParams.get('ctr') || '').toUpperCase().trim();
        const plate = (urlParams.get('plate') || '').toUpperCase().trim();
        const flow  = (urlParams.get('flow') || '').toUpperCase().trim();
        const cargo = (urlParams.get('cargo') || '').toLowerCase().trim();
        const lane  = (urlParams.get('lane') || '').toUpperCase().trim();
        const doc   = urlParams.get('doc') || '';
        const seal  = urlParams.get('seal') || '';
        const wt    = urlParams.get('wt') || '';

        if (flow && document.getElementById('sgiFlow')) document.getElementById('sgiFlow').value = flow;
        if (typeof window.rebuildSgiDatalist === 'function') window.rebuildSgiDatalist(flow || 'IMPORT_FULL');
        if (ctr && document.getElementById('sgiCtr')) document.getElementById('sgiCtr').value = ctr;
        if (plate && document.getElementById('sgiPlate')) document.getElementById('sgiPlate').value = plate;
        if (cargo && document.getElementById('sgiCargo')) document.getElementById('sgiCargo').value = cargo;
        if (lane && document.getElementById('sgiLane')) document.getElementById('sgiLane').value = lane;
        if (doc && document.getElementById('sgiDoc')) document.getElementById('sgiDoc').value = doc;
        if (seal && document.getElementById('sgiSeal')) document.getElementById('sgiSeal').value = seal;
        if (wt && document.getElementById('sgiVgm')) document.getElementById('sgiVgm').value = wt;

        if (ctr && typeof window.fillFromExpected === 'function') window.fillFromExpected(ctr);
        if (cargo && document.getElementById('sgiCargo')) document.getElementById('sgiCargo').value = cargo;
        if (lane && document.getElementById('sgiLane')) document.getElementById('sgiLane').value = lane;
        if (typeof window.syncSmartGateRulePreview === 'function') window.syncSmartGateRulePreview();

        const formCard = document.getElementById('sgiTriggerForm');
        if (formCard) {
            formCard.classList.add('ring-2', 'ring-[#0170b9]', 'bg-blue-50/40');
            formCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (window.cidpToast) {
            cidpToast('Siap Trigger Gate-In', `Truk ${plate} (${ctr}) siap. Silakan konfirmasi lewat tombol Trigger Gate-In.`, 'info');
        }
    } else if (modeParam === 'trigger_out') {
        switchGateTab('tab-simulasi');
        const ctr   = (urlParams.get('ctr') || '').toUpperCase().trim();
        const plate = (urlParams.get('plate') || '').toUpperCase().trim();
        const lane  = (urlParams.get('lane') || (ctr ? 'OUT-01' : 'OUT-03')).toUpperCase().trim();
        if (typeof window.loadGateOutTriggerMatch === 'function') {
            window.loadGateOutTriggerMatch(ctr, plate, lane);
        }
        if (window.cidpToast) {
            cidpToast('Siap Pencocokan Gate-Out', `Armada ${plate || ctr} siap dicocokkan & dikeluarkan lewat ${lane}.`, 'info');
        }
    } else if (searchParam) {
        switchGateTab('tab-ocr-iso');
        handleContainerInput(searchParam);
    } else if (dynamicOcrCatalog.length > 0) {
        applyOcrSampleToPortal(dynamicOcrCatalog[0], false);
        renderDynamicOcrCatalogPage();
    }
});

function getGateExportData() {
    const headers = ['Timestamp', 'Event Type / ID', 'Classifier', 'Equipment / Call', 'Location'];
    const rows = [];
    const tableRows = document.querySelectorAll('#tab-dcsa table tbody tr');
    
    tableRows.forEach(row => {
        const cols = row.querySelectorAll('td');
        if (cols.length === 6 && row.style.display !== 'none') {
            rows.push([
                cols[1].innerText.trim(),
                cols[2].innerText.replace(/\n/g, ' - ').trim(),
                cols[3].innerText.trim(),
                cols[4].innerText.trim(),
                cols[5].innerText.trim()
            ]);
        }
    });
    return { headers, rows };
}

function exportGateExcel() {
    const { headers, rows } = getGateExportData();
    CIDPExport.toExcel(headers, rows, 'DCSA Event Log', 'Laporan_Gate_DCSA');
}

function filterGateLaneCards(dir) {
    document.querySelectorAll('.gate-lane-filter-btn').forEach(btn => {
        const active = btn.dataset.laneFilter === dir;
        btn.className = active
            ? 'gate-lane-filter-btn px-2.5 py-1 rounded-lg bg-[#0170b9] text-white font-bold cursor-pointer'
            : 'gate-lane-filter-btn px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 hover:bg-sky-50 hover:text-sky-700 font-bold cursor-pointer';
    });
    document.querySelectorAll('[data-gate-lane-card]').forEach(card => {
        const match = (dir === 'all' || card.dataset.laneDir === dir);
        card.classList.toggle('hidden', !match);
    });
}

async function refreshGateLanesLive() {
    try {
        const res = await fetch('api/stream_twin.php?poll=1&force=1');
        if (!res.ok) return;
        const data = await res.json();
        const lanes = data?.physical?.gate?.lanes || {};
        Object.entries(lanes).forEach(([code, st]) => {
            const card = document.querySelector(`[data-gate-lane-card="${code}"]`);
            if (!card) return;
            const isOpen = (st.barrier === 'OPEN');
            const isIn = (st.direction === 'IN');
            const statusEl = card.querySelector('[data-lane-status]');
            const plateEl = card.querySelector('[data-lane-plate]');
            const ctrEl = card.querySelector('[data-lane-ctr]');
            const wtEl = card.querySelector('[data-lane-weight]');
            const dotEl = card.querySelector('[data-lane-dot]');
            if (statusEl) {
                statusEl.textContent = isOpen ? 'OPEN' : 'STANDBY';
                statusEl.className = `px-2 py-0.5 rounded-full text-[9.5px] font-mono font-extrabold border ${isOpen ? 'bg-emerald-100 text-emerald-800 border-emerald-300' : (isIn ? 'bg-sky-100 text-sky-800 border-sky-200' : 'bg-orange-100 text-orange-800 border-orange-200')}`;
            }
            if (dotEl) dotEl.className = `w-2 h-2 rounded-full shrink-0 ${isOpen ? 'bg-emerald-500 animate-ping' : (isIn ? 'bg-sky-500' : 'bg-orange-500')}`;
            if (plateEl && st.truck_plate) plateEl.textContent = st.truck_plate;
            if (ctrEl && st.container_number) ctrEl.textContent = st.container_number;
            if (wtEl && st.has_weighbridge) {
                const kg = parseFloat(st.weight_kg || 0);
                wtEl.textContent = kg > 0 ? `${Math.round(kg).toLocaleString('id-ID')} kg` : '0 kg (Zeroed)';
            }
        });
    } catch (e) {}
}

function exportGatePDF() {
    const { headers, rows } = getGateExportData();
    CIDPExport.toPDF('Laporan DCSA Event Log', headers, rows, 'Laporan_Gate_DCSA');
}
</script>
