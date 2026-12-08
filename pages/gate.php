<?php
// =============================================================================
// MODUL: MANAJEMEN GATE & INFRASTRUKTUR HARDWARE DRY PORT
// File: pages/gate.php
// Proyek: Conclusion Intermodal Dry Port (CIDP) 35 Ha — Yard Management System
// PIC: Armansyah Muchtarrom (Hardware & Infrastructure Specialist)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
require_once __DIR__ . '/../api/odoo_sync_helper.php';
if (isset($pdo) && $pdo instanceof PDO) {
    ensure_integration_schema($pdo);
    cidp_ensure_gate_schema($pdo);
    if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
        cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
    }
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
                // 0. Cari armada truk aktif dan wajib lolos Evaluasi Tagihan Lunas + Persetujuan Gate-Out!
                $chkTrkOut = null;
                if ($truck_id > 0 || $plate !== '') {
                    $stTO = $pdo->prepare("SELECT * FROM trucks WHERE (id = ? AND ? > 0) OR (UPPER(license_plate) = ? AND ? <> '') ORDER BY (status <> 'gate_out') DESC, id DESC LIMIT 1");
                    $stTO->execute([$truck_id, $truck_id, $plate, $plate]);
                    $chkTrkOut = $stTO->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if ($chkTrkOut && $plate === '') {
                    $plate = strtoupper(trim((string)($chkTrkOut['license_plate'] ?? '')));
                }
                if ($ctr_num === '' && $chkTrkOut && ($chkTrkOut['job_type'] ?? '') === 'pick_up') {
                    $ctr_num = strtoupper(trim((string)($chkTrkOut['container_number'] ?? '')));
                }
                $isLclPuRel = ($chkTrkOut && ($chkTrkOut['mission_type'] ?? '') === 'lcl_pickup');
                $isDropOff  = ($chkTrkOut && ((($chkTrkOut['job_type'] ?? 'drop_off') === 'drop_off') || $isLclPuRel || empty($ctr_num)));

                $evalPostOut = cidp_evaluate_gate_out_clearance($pdo, [
                    'truck_id'         => (int)($chkTrkOut['id'] ?? $truck_id),
                    'truck_plate'      => $plate,
                    'container_number' => $ctr_num,
                    'exit_mode'        => $isDropOff ? 'EMPTY_CHASSIS' : 'PICKUP_CONTAINER',
                    'check_approval'   => true,
                ]);

                if (!$evalPostOut['allowed']) {
                    $gate_alert = [
                        'type'  => 'error',
                        'title' => 'Gate-Out Ditolak (Wajib Bayar Lunas & Setujui Keluar)',
                        'msg'   => 'Armada <strong>' . htmlspecialchars($plate ?: '-') . '</strong>' . ($ctr_num !== '' ? (' (' . htmlspecialchars($ctr_num) . ')') : '') . ' ditolak keluar: ' . htmlspecialchars(implode(' • ', $evalPostOut['reasons'])) . '.',
                    ];
                } elseif ($isDropOff && $chkTrkOut) {
                    $remBox = strtoupper(trim((string)($chkTrkOut['container_number'] ?? '')));
                    $stCfsAct = $pdo->prepare("SELECT job_number FROM cfs_jobs WHERE status IN ('IN_PROGRESS','PENDING') AND (container_number = ? OR tally_notes LIKE CONCAT('%', ?, '%')) LIMIT 1");
                    $stCfsAct->execute([$remBox ?: '__NONE__', $plate]);
                    if ($stCfsAct->fetchColumn()) {
                        throw new Exception("BELUM SELESAI DI RAMPA GUDANG LCL: Armada {$plate} masih aktif di Gudang LCL.");
                    }
                    if ($remBox !== '' && !$isLclPuRel) {
                        $stPendWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'UNLOAD_TRUCK_TO_YARD' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
                        $stPendWo->execute([$remBox]);
                        if ($stPendWo->fetchColumn()) {
                            throw new Exception("BELUM SELESAI BONGKAR: Kontainer {$remBox} masih berada di atas sasis {$plate}.");
                        }
                    }
                    $savedRelLane = strtoupper(trim((string)($chkTrkOut['gate_out_lane'] ?? '')));
                    $out_lane = cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $req_out_lane ?: $savedRelLane, 'cargo_type' => $isLclPuRel ? 'lcl' : 'empty', 'block' => $isLclPuRel ? 'CFS' : 'EMPTY', 'job_type' => $isLclPuRel ? 'pick_up' : 'drop_off', 'empty_chassis_out' => !$isLclPuRel]);
                    $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), container_number = NULL, destination = ? WHERE id = ?")
                        ->execute([$out_lane, $isLclPuRel ? "Selesai Gate-Out ({$out_lane}) • Bawa Kargo LCL" : "Selesai Gate-Out ({$out_lane}) • Chassis Kosong", $chkTrkOut['id']]);
                    try {
                        $pdo->prepare("UPDATE preadvice SET gate_out_completed_at = COALESCE(gate_out_completed_at, NOW()), action_recorded_at = NOW(), gate_scan_locked = 1 WHERE (truck_plate = ? OR (? <> '' AND container_number = ?)) AND status = 'ARRIVED'")
                            ->execute([$plate, $remBox ?: $ctr_num, $remBox ?: $ctr_num]);
                    } catch (Throwable $e) {}
                    $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE truck_plate = ? AND status IN ('BOOKED','CHECKED_IN')")
                        ->execute([$plate]);
                    $refEvt = $remBox ?: ($evalPostOut['primary_container'] ?: '-');
                    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, billable_amount, notes, created_at) VALUES ('GATE_OUT', ?, ?, 'Petugas Gate Outbound', 0, ?, NOW())")
                        ->execute([$refEvt, $out_lane, "[{$out_lane}] Trigger Gate-Out armada {$plate} keluar setelah Lunas & Disetujui (Gate-Out Rp 0)."]);
                    cidp_invalidate_live_twin_cache();
                    $gate_alert = [
                        'type' => 'success',
                        'title' => "Trigger Gate-Out Sukses — Palang {$out_lane} Terbuka (Rp 0)",
                        'msg' => "Armada truk <strong>{$chkTrkOut['license_plate']}</strong> (Tagihan Lunas &amp; Disetujui) berhasil keluar melalui <strong>{$out_lane}</strong>."
                    ];
                } else {
                    $ctrCargo = 'dry';
                    $ctrBlock = '';
                    $liftOnDone = true;
                    $puExpectedPlate = null;
                    if (!empty($ctr_num)) {
                        $stmtCheckC = $pdo->prepare("SELECT cargo_type, block, flow_direction FROM containers WHERE container_number = ? LIMIT 1");
                        $stmtCheckC->execute([$ctr_num]);
                        $cData = $stmtCheckC->fetch(PDO::FETCH_ASSOC);
                        $ctrCargo = $cData['cargo_type'] ?? 'dry';
                        $ctrBlock = $cData['block'] ?? '';
                        $stmtCheckL = $pdo->prepare("SELECT COUNT(*) FROM yard_events WHERE container_number = ? AND event_type = 'LIFT_ON_OUTBOUND'");
                        $stmtCheckL->execute([$ctr_num]);
                        $woDone = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE container_number = " . $pdo->quote($ctr_num) . " AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status = 'COMPLETED'")->fetchColumn();
                        $liftOnDone = (((int)$stmtCheckL->fetchColumn() + $woDone) > 0);
                        $stPu = $pdo->prepare("SELECT license_plate FROM trucks WHERE UPPER(container_number) = ? AND job_type = 'pick_up' AND status NOT IN ('scheduled','gate_out') ORDER BY (status = 'at_gate') DESC, id DESC LIMIT 1");
                        $stPu->execute([$ctr_num]);
                        $puExpectedPlate = $stPu->fetchColumn() ?: null;
                    }
                    $plateMismatch = ($puExpectedPlate && !empty($plate) && strtoupper(trim((string)$puExpectedPlate)) !== strtoupper($plate));

                    if (!empty($ctr_num) && (!$liftOnDone || $plateMismatch)) {
                        $reasons = [];
                        if ($plateMismatch) $reasons[] = "ANPR Gate-Out tidak cocok: terbaca $plate vs truk penjemput resmi $puExpectedPlate";
                        if (!$liftOnDone) $reasons[] = "Work Order pemuatan ke truk belum selesai di Alat Berat";
                        $gate_alert = [
                            'type' => 'error',
                            'title' => 'Gate-Out Ditolak Otomatis (Lift-On & Pencocokan ANPR)',
                            'msg' => "Armada <strong>$plate</strong> ($ctr_num) ditolak di gerbang keluar: " . implode(' &bull; ', $reasons) . "."
                        ];
                    } else {
                        $savedPuRelLane = strtoupper(trim((string)($chkTrkOut['gate_out_lane'] ?? '')));
                        $out_lane = cidp_pick_gate_lane($pdo, 'OUT', [
                            'lane'       => $req_out_lane ?: $savedPuRelLane,
                            'cargo_type' => $ctrCargo,
                            'block'      => $ctrBlock,
                            'job_type'   => !empty($ctr_num) ? 'pick_up' : 'drop_off',
                        ]);

                        $stmtUpT = $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW() WHERE id = ? OR (UPPER(license_plate) = ? AND status NOT IN ('scheduled','gate_out'))");
                        $stmtUpT->execute([$out_lane, $truck_id, strtoupper($plate)]);
                        $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE (container_number = ? OR truck_plate = ?) AND status IN ('BOOKED','CHECKED_IN')")
                            ->execute([$ctr_num, $plate]);

                        if (!empty($ctr_num)) {
                            $stmtUpC = $pdo->prepare("UPDATE containers SET status = 'gate_out', gate_out_time = NOW() WHERE container_number = ?");
                            $stmtUpC->execute([$ctr_num]);
                            $pdo->prepare("UPDATE preadvice SET gate_out_completed_at = COALESCE(gate_out_completed_at, NOW()), action_recorded_at = NOW(), gate_scan_locked = 1 WHERE (container_number = ? OR truck_plate = ?) AND status = 'ARRIVED'")
                                ->execute([$ctr_num, $plate]);
                        }

                        $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, notes, created_at) VALUES ('GATE_OUT', ?, ?, 'Petugas Gate Outbound', ?, NOW())");
                        $stmtLog->execute([$ctr_num ?: '-', $out_lane, "[{$out_lane}] Pencocokan & Rilis Gate Out armada $plate membawa kontainer $ctr_num (Tagihan Lunas & Disetujui Keluar)."]);

                        cidp_invalidate_live_twin_cache();

                        $gate_alert = [
                            'type' => 'success',
                            'title' => "Rilis Gate Out Sukses — Palang {$out_lane} Terbuka (Rp 0)",
                            'msg' => "Armada truk <strong>$plate</strong> dengan kontainer <strong>$ctr_num</strong> (Lunas &amp; Disetujui) berhasil keluar melalui <strong>{$out_lane}</strong>."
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

                // 1. Klaim atau sisipkan truk secara aman tanpa meninggalkan ghost row 'scheduled'
                cidp_claim_or_upsert_gate_in_truck($pdo, [
                    'license_plate'    => $plate,
                    'driver_name'      => $driver,
                    'company'          => $company,
                    'job_type'         => 'drop_off',
                    'mission_type'     => 'drop_import',
                    'container_number' => $ctr_num,
                    'target_block'     => 'A',
                    'destination'      => 'Yard Blok A',
                    'gate_lane'        => $lane,
                    'status'           => 'in_yard',
                    'overwrite_meta'   => false,
                ]);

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

                cidp_invalidate_live_twin_cache();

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

                cidp_invalidate_live_twin_cache();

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
                    cidp_claim_or_upsert_gate_in_truck($pdo, [
                        'license_plate'    => $plate,
                        'driver_name'      => trim($_POST['driver_name'] ?? 'Pengemudi Terdaftar'),
                        'company'          => trim($_POST['company'] ?? 'Ekspedisi Mitra CIDP'),
                        'job_type'         => 'drop_off',
                        'mission_type'     => $mission,
                        'container_number' => $ctr_num,
                        'target_block'     => $target_block,
                        'destination'      => $dest,
                        'weight_gross'     => $gross,
                        'weight_tare'      => $tare,
                        'gate_lane'        => $lane,
                        'status'           => 'in_yard',
                        'overwrite_meta'   => false,
                    ]);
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
                    'skip_odoo_sync' => true,
                ]);

                // 3. Catat audit event ke yard_events
                $stmtLog1 = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, billable_amount, notes, created_at) VALUES ('GATE_IN_ANPR', ?, ?, 'GATE', ?, ?, ?, NOW())");
                $stmtLog1->execute([$ctr_num ?: '-', $lane, $gateOfficer, $ginQuick['total_amount'], "[{$lane}] Diterima masuk oleh {$gateOfficer} untuk armada $plate (Rekomendasi Blok $target_block) • Gate-In Auto-Paid: {$ginQuick['invoice_number']}."]);

                cidp_invalidate_live_twin_cache();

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
                cidp_invalidate_live_twin_cache();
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
               (SELECT t.license_plate FROM trucks t WHERE UPPER(t.container_number) = UPPER(c.container_number) AND t.job_type = 'pick_up' AND t.status NOT IN ('scheduled','gate_out') ORDER BY (t.status = 'at_gate') DESC, t.id DESC LIMIT 1) AS out_plate,
               COALESCE((SELECT t.id FROM trucks t WHERE UPPER(t.container_number) = UPPER(c.container_number) AND t.job_type = 'pick_up' AND t.status NOT IN ('scheduled','gate_out') ORDER BY (t.status = 'at_gate') DESC, t.id DESC LIMIT 1), 0) AS out_truck_id,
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
    $stmt = $pdo->query("SELECT * FROM trucks WHERE status != 'scheduled' ORDER BY FIELD(status, 'at_gate', 'in_yard', 'loading', 'queuing', 'gate_out'), GREATEST(COALESCE(UNIX_TIMESTAMP(gate_out_time), 0), COALESCE(UNIX_TIMESTAMP(gate_in_time), 0), COALESCE(UNIX_TIMESTAMP(created_at), 0)) DESC, id DESC LIMIT 120");
    $gate_trucks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $gate_pg_by_ctr_active = [];
    $gate_pg_by_plate_active = [];
    $gate_pg_by_plate_hist = [];
    try {
        $pgMapStmt = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, flow_direction, job_type, status, arrived_at, gate_out_completed_at FROM preadvice WHERE status = 'ARRIVED' ORDER BY (gate_out_completed_at IS NULL) DESC, cycle_no DESC, id DESC LIMIT 500");
        foreach ($pgMapStmt->fetchAll(PDO::FETCH_ASSOC) as $pgRow) {
            $pgCode = trim((string)($pgRow['pre_gate_code'] ?? ''));
            if ($pgCode === '') continue;
            $cKey = strtoupper(trim((string)($pgRow['container_number'] ?? '')));
            $pKey = strtoupper(trim((string)($pgRow['truck_plate'] ?? '')));
            if (empty($pgRow['gate_out_completed_at'])) {
                if ($pKey !== '' && !isset($gate_pg_by_plate_active[$pKey])) $gate_pg_by_plate_active[$pKey] = $pgCode;
                if ($cKey !== '' && !isset($gate_pg_by_ctr_active[$cKey])) $gate_pg_by_ctr_active[$cKey] = $pgCode;
            }
            if ($pKey !== '' && !isset($gate_pg_by_plate_hist[$pKey])) {
                $gate_pg_by_plate_hist[$pKey] = $pgCode;
            }
        }
    } catch (Exception $e) {}

    foreach ($gate_trucks as &$gt) {
        $cK = strtoupper(trim((string)($gt['container_number'] ?? '')));
        $pK = strtoupper(trim((string)($gt['license_plate'] ?? '')));
        if (($gt['status'] ?? '') === 'gate_out') {
            $gt['pre_gate_code'] = $gate_pg_by_plate_hist[$pK] ?? '';
        } else {
            $gt['pre_gate_code'] = $gate_pg_by_plate_active[$pK] ?? (($cK !== '' && isset($gate_pg_by_ctr_active[$cK])) ? $gate_pg_by_ctr_active[$cK] : '');
        }
        if ($gt['status'] === 'at_gate' || $gt['status'] === 'queuing') $total_at_gate++;
        if (!empty($gt['gate_in_time'])) $total_inbound_today++;
        if (!empty($gt['gate_out_time'])) $total_outbound_today++;
    }
    unset($gt);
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
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 mb-2.5">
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

    </div>

    <!-- Toolbar Navigasi Tahap & Utilitas Gerbang -->
    <div class="bg-white rounded-xl px-3 py-2 border border-slate-200/80 shadow-2xs flex flex-wrap items-center justify-between gap-2 mb-2.5">
        <div class="flex items-center space-x-2">
            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
            <span class="text-xs font-extrabold text-slate-900">Gate-In &amp; Gate-Out</span>
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
            <a href="dashboard.php?page=trucking" class="px-2.5 py-1 bg-[#0170b9] hover:bg-[#004b87] text-white rounded-lg text-[11px] font-bold transition flex items-center space-x-1.5 shadow-2xs" title="Pantau 5 Tahap Milestone Truk Eksternal & Armada Langsir">
                <i class="fa-solid fa-route text-[10px]"></i>
                <span>&larr; Milestone Truk</span>
            </a>
            <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 rounded-lg text-[11px] font-bold transition flex items-center space-x-1.5 shadow-2xs" title="Lanjut ke Tahap 4 Eksekusi Lift-Off / Lift-On Alat Berat">
                <i class="fa-solid fa-gears text-[10px]"></i>
                <span>Tahap 4: Alat Berat &rarr;</span>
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

    <!-- ======================================================================= -->
    <!-- TAB 1: SIMULASI ALUR GATE & SENSOR INTERAKTIF -->
    <!-- ======================================================================= -->
    <div id="tab-simulasi" class="tab-content space-y-6">
        <!-- ================================================================= -->
        <!-- MEJA VALIDASI GATE & EIR DIGITAL (TAHAP 2 GATE-IN & GATE-OUT) -->
        <!-- ================================================================= -->
        <?php
        $gate_in_candidates = [];
        $pickup_chassis_candidates = [];
        $waiting_gate_out_trucks = [];
        $recent_eirs = [];
        $preadvice_ready_scan = [];
        $auto_pickup_ready_scan = [];
        $preadvice_ready_cnt = 0;
        $preadvice_locked_cnt = 0;
        $total_pregate_pool = 0;
        $busy_inside_trucks_cnt = 0;
        try {
            $preadvice_ready_scan = $pdo->query("SELECT pre_gate_code, container_number, truck_plate, job_type, load_status, flow_direction, cargo_type, cycle_no, anomaly_code, resolution_status FROM preadvice WHERE status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0 AND COALESCE(arrival_mode, 'TRUCK') = 'TRUCK' ORDER BY (job_type = 'pick_up' AND COALESCE(cargo_type, '') <> 'lcl') DESC, (anomaly_code IS NOT NULL AND anomaly_code <> '' AND resolution_status <> 'OVERRIDDEN_APPROVED') ASC, id ASC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
            $auto_pickup_ready_scan = $pdo->query("SELECT p.pre_gate_code, p.truck_plate, p.driver_name, p.company, p.container_number, p.load_status, p.cargo_type, p.flow_direction, p.size_type, p.target_block, p.cycle_no,
                    c.block, c.bay, c.`row`, c.tier, c.gate_in_time,
                    TIMESTAMPDIFF(MINUTE, COALESCE(c.gate_in_time, p.created_at), NOW()) AS dwell_mins
                FROM preadvice p
                INNER JOIN containers c ON UPPER(c.container_number) = UPPER(p.container_number)
                WHERE p.job_type = 'pick_up'
                  AND COALESCE(p.cargo_type, '') <> 'lcl'
                  AND p.status = 'SCHEDULED'
                  AND COALESCE(p.gate_scan_locked, 0) = 0
                  AND c.status = 'in_yard'
                ORDER BY COALESCE(c.gate_in_time, c.created_at, '2020-01-01 00:00:00') ASC, p.id ASC
                LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($auto_pickup_ready_scan as &$apItem) {
                $apItem['slot_code'] = sprintf('%s-B%02d-R%02d-T%02d', $apItem['block'] ?: ($apItem['target_block'] ?: 'A'), (int)($apItem['bay'] ?: 1), (int)($apItem['row'] ?: 1), (int)($apItem['tier'] ?: 1));
                $dm = max(0, (int)($apItem['dwell_mins'] ?? 0));
                $apItem['dwell_label'] = $dm >= 1440 ? (floor($dm / 1440) . 'h ' . floor(($dm % 1440) / 60) . 'j') : ($dm >= 60 ? (floor($dm / 60) . 'j ' . ($dm % 60) . 'm') : ($dm . ' mnt'));
            }
            unset($apItem);
            $preadvice_ready_cnt  = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0 AND COALESCE(arrival_mode, 'TRUCK') = 'TRUCK'")->fetchColumn();
            $preadvice_locked_cnt = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'ARRIVED' OR COALESCE(gate_scan_locked, 0) = 1")->fetchColumn();
            $total_pregate_pool = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'expected' AND COALESCE(arrival_mode, 'TRUCK') = 'TRUCK'")->fetchColumn();
            $gate_in_candidates = $pdo->query("SELECT c.container_number, c.flow_direction, c.load_status, c.cargo_type, c.size_type, c.customs_lane, c.customs_status, c.shipping_line, c.booking_bl_number, c.seal_number, c.gross_weight_kg,
                COALESCE(
                    (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.status IN ('scheduled','queuing') ORDER BY t.id DESC LIMIT 1),
                    (SELECT p.truck_plate FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                    ''
                ) AS expected_plate,
                COALESCE(
                    (SELECT p.target_block FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                    (SELECT t.target_block FROM trucks t WHERE t.container_number = c.container_number ORDER BY t.id DESC LIMIT 1),
                    ''
                ) AS preferred_block
                FROM containers c
                WHERE c.status = 'expected' AND COALESCE(c.arrival_mode, 'TRUCK') = 'TRUCK'
                ORDER BY (c.flow_direction = 'IMPORT_FULL' AND c.cargo_type = 'dry' AND c.container_number <> 'HLCU7045678') DESC,
                         (c.container_number <> 'HLCU7045678') DESC,
                         c.id ASC
                LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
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
            $waiting_gate_out_trucks = cidp_fetch_ready_gate_out_trucks($pdo, 50);

            $busy_inside_trucks_cnt = (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE status IN ('in_yard','loading')")->fetchColumn();
            $recent_eirs = $pdo->query("SELECT * FROM gate_eir ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

            $gateout_ready_scan = [];
            foreach ($waiting_gate_out_trucks as &$wtOut) {
                $wtPlate = strtoupper(trim((string)($wtOut['license_plate'] ?? '')));
                $wtCtr   = strtoupper(trim((string)($wtOut['container_number'] ?? '')));
                $isLclP  = (($wtOut['mission_type'] ?? '') === 'lcl_pickup');
                $isPick  = (($wtOut['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclP;
                $defLn   = !empty($wtOut['gate_out_lane']) ? strtoupper(trim((string)$wtOut['gate_out_lane'])) : ($isLclP ? 'OUT-02' : ($isPick ? 'OUT-01' : 'OUT-03'));
                $pgMatch = '';
                $wantJobType = $isPick ? 'pick_up' : 'drop_off';
                $stPgO = $pdo->prepare("SELECT pre_gate_code, container_number, truck_plate FROM preadvice WHERE status = 'ARRIVED' AND gate_out_completed_at IS NULL AND (UPPER(truck_plate) = ? OR (? <> '' AND UPPER(container_number) = ? AND COALESCE(job_type, 'drop_off') = ?)) ORDER BY (UPPER(truck_plate) = ?) DESC, id DESC LIMIT 1");
                $stPgO->execute([$wtPlate, $wtCtr, $wtCtr, $wantJobType, $wtPlate]);
                $pgORow = $stPgO->fetch(PDO::FETCH_ASSOC);
                if ($pgORow) {
                    $pgMatch = (string)$pgORow['pre_gate_code'];
                    if ($wtCtr === '') $wtCtr = (string)($pgORow['container_number'] ?? '');
                }
                $wtOut['clearance'] = cidp_evaluate_gate_out_clearance($pdo, [
                    'truck_id'         => (int)$wtOut['id'],
                    'truck_plate'      => $wtPlate,
                    'container_number' => $wtCtr ?: (string)($wtOut['container_number'] ?? ''),
                    'exit_mode'        => $isPick ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS',
                    'check_approval'   => true,
                ]);
                $scanVal = $pgMatch !== '' ? $pgMatch : ($wtCtr !== '' ? $wtCtr : $wtPlate);
                $clrTag  = !empty($wtOut['clearance']['allowed'])
                    ? 'SIAP OUT ✓'
                    : (empty($wtOut['clearance']['billing_paid'])
                        ? 'BELUM BAYAR Rp ' . number_format((float)$wtOut['clearance']['unpaid_amount'], 0, ',', '.')
                        : 'BELUM SETUJU OUT');
                $gateout_ready_scan[] = [
                    'code'      => $scanVal,
                    'plate'     => $wtPlate,
                    'container' => $wtCtr,
                    'lane'      => $defLn,
                    'ready'     => !empty($wtOut['clearance']['allowed']),
                    'label'     => $scanVal . ' • ' . $wtPlate . ($wtCtr !== '' ? (' (' . $wtCtr . ')') : ' (Chassis Kosong)') . ' → ' . $defLn . ' [' . $clrTag . ']',
                ];
            }
            unset($wtOut);
        } catch (Throwable $e) {
            $waiting_gate_out_trucks = [];
            $gateout_ready_scan = [];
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
        <!-- ================================================================= -->
        <!-- KAMERA SCAN BARCODE / QR GATE-IN & GATE-OUT (SIKLUS 2-TAHAP)      -->
        <!-- ================================================================= -->
        <script src="assets/vendor/html5-qrcode.min.js"></script>
        <script src="assets/vendor/JsBarcode.all.min.js"></script>
        <script src="assets/vendor/qrcode.min.js"></script>
        <div id="gateBarcodeScannerPanel" class="bg-white rounded-2xl p-5 border border-slate-200 shadow-2xs space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                <div class="flex items-center gap-2.5">
                    <span class="w-9 h-9 rounded-xl bg-[#002f5e] text-white flex items-center justify-center text-sm shrink-0">
                        <i class="fa-solid fa-camera"></i>
                    </span>
                    <div>
                        <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Pemindai Kamera Barcode / QR Gate-In &amp; Gate-Out</h3>
                        <p class="text-[11px] text-slate-500">Gunakan <strong>Mode Gate-In</strong> saat masuk dan <strong>Mode Gate-Out</strong> dengan tiket yang sama hanya setelah seluruh proses (Alat Berat / CFS / Bea Cukai &amp; Billing) selesai.</p>
                    </div>
                </div>
                <div id="gateScanStatsBar" class="flex items-center gap-1.5 flex-wrap shrink-0">
                    <span class="px-2.5 py-1 rounded-xl bg-blue-50 text-[#004b87] border border-blue-200 text-[11px] font-extrabold">
                        Siap IN: <strong id="gateScanReadyCnt"><?= $preadvice_ready_cnt ?></strong>
                    </span>
                    <span class="px-2.5 py-1 rounded-xl <?= count($gateout_ready_scan) > 0 ? 'bg-emerald-600 text-white border-emerald-700' : 'bg-emerald-50 text-emerald-800 border-emerald-200' ?> border text-[11px] font-extrabold">
                        Siap OUT: <strong id="gateScanReadyOutCnt"><?= count($gateout_ready_scan) ?></strong>
                    </span>
                    <span class="px-2.5 py-1 rounded-xl bg-slate-100 text-slate-700 border border-slate-200 text-[11px] font-extrabold">
                        <i class="fa-solid fa-lock mr-1 text-slate-500"></i>Terkunci: <strong id="gateScanLockedCnt"><?= $preadvice_locked_cnt ?></strong>
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
                <!-- KOLOM KIRI: MODE IN/OUT + KAMERA SCANNER + FILE UPLOAD + INPUT CEPAT -->
                <?php
                $isInitScanOutMode = (($_GET['mode'] ?? '') === 'scan_out') || (strpos(strtoupper(trim((string)($_GET['lane'] ?? ''))), 'OUT-') === 0);
                $initScanLaneList = $isInitScanOutMode ? $outbound_lanes_list : $inbound_lanes_list;
                ?>
                <div class="lg:col-span-5 space-y-2.5">
                    <input type="hidden" id="gateScanModeInput" value="<?= $isInitScanOutMode ? 'OUT' : 'IN' ?>">
                    <div class="grid grid-cols-2 gap-1.5 bg-slate-100 p-1 rounded-xl border border-slate-200 text-xs">
                        <button type="button" id="btnScanModeIn" onclick="setGateScanMode('IN')" class="py-1.5 px-2.5 rounded-lg <?= $isInitScanOutMode ? 'bg-transparent text-slate-600 hover:text-slate-900 font-bold' : 'bg-[#0170b9] text-white font-extrabold shadow-2xs' ?> cursor-pointer flex items-center justify-center gap-1.5 transition">
                            <i class="fa-solid fa-right-to-bracket text-[11px]"></i>
                            <span>Gate-In (Masuk)</span>
                        </button>
                        <button type="button" id="btnScanModeOut" onclick="setGateScanMode('OUT')" class="py-1.5 px-2.5 rounded-lg <?= $isInitScanOutMode ? 'bg-emerald-600 text-white font-extrabold shadow-2xs' : 'bg-transparent text-slate-600 hover:text-slate-900 font-bold' ?> cursor-pointer flex items-center justify-center gap-1.5 transition">
                            <i class="fa-solid fa-right-from-bracket text-[11px]"></i>
                            <span>Gate-Out (Keluar)</span>
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 bg-slate-50 p-2 rounded-xl border border-slate-200 text-xs">
                        <select id="gateCamFacing" class="flex-1 min-w-[140px] bg-white border border-slate-200 text-slate-700 text-xs font-semibold rounded-lg px-2 py-1.5">
                            <option value="environment">Kamera Belakang (Auto)</option>
                            <option value="user">Kamera Depan / Webcam</option>
                        </select>
                        <select id="gateScanLane" class="w-28 bg-white border border-slate-200 <?= $isInitScanOutMode ? 'text-emerald-800' : 'text-[#004b87]' ?> text-xs font-mono font-bold rounded-lg px-2 py-1.5" title="Lajur Gerbang (AUTO = sebar merata ke semua lajur)">
                            <option value="AUTO" selected><?= $isInitScanOutMode ? 'AUTO (OUT 1-4)' : 'AUTO (IN 1-6)' ?></option>
                            <?php foreach ($initScanLaneList as $il): ?>
                                <option value="<?= htmlspecialchars($il['code']) ?>"><?= htmlspecialchars($il['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" id="btnGateCamStart" onclick="startGateBarcodeCamera()" class="px-3 py-1.5 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white font-bold cursor-pointer flex items-center gap-1">
                            <i class="fa-solid fa-video text-[11px]"></i><span>Nyalakan</span>
                        </button>
                        <button type="button" id="btnGateCamStop" onclick="stopGateBarcodeCamera()" class="hidden px-3 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-bold cursor-pointer flex items-center gap-1">
                            <i class="fa-solid fa-stop text-[11px]"></i><span>Matikan</span>
                        </button>
                        <label class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-bold cursor-pointer flex items-center gap-1" title="Pindai QR/Barcode dari file gambar PNG/JPG">
                            <i class="fa-solid fa-image text-[11px] text-indigo-600"></i><span>Foto</span>
                            <input type="file" id="gateScanFileInput" accept="image/*" class="hidden" onchange="handleGateBarcodeFile(this)">
                        </label>
                    </div>

                    <div class="relative w-full max-w-[360px] mx-auto aspect-[4/3] bg-slate-900 rounded-xl overflow-hidden border-2 border-slate-200 flex items-center justify-center">
                        <div id="gateQrReader" class="w-full h-full"></div>
                        <div id="gateCamStandby" class="absolute inset-0 bg-slate-50/95 flex flex-col items-center justify-center p-4 text-center z-10 space-y-2.5">
                            <div class="w-11 h-11 rounded-xl bg-white border border-slate-200 text-[#0170b9] flex items-center justify-center text-lg shadow-2xs">
                                <i class="fa-solid fa-qrcode"></i>
                            </div>
                            <div>
                                <div class="text-xs font-extrabold text-slate-800">Kamera Gate Siap</div>
                                <p id="gateCamDiagTxt" class="text-[10.5px] text-slate-500 mt-0.5">Klik "Nyalakan" untuk scan kamera atau pilih "Foto" untuk uji gambar tiket.</p>
                            </div>
                            <button type="button" onclick="startGateBarcodeCamera()" class="px-3.5 py-1.5 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold cursor-pointer">
                                <i class="fa-solid fa-camera mr-1"></i>Nyalakan Kamera Gate
                            </button>
                        </div>
                    </div>

                    <!-- Fallback Scanner Laser USB / Input Kode Tiket Pre-Gate / Kontainer -->
                    <form onsubmit="submitManualGateBarcode(event)" data-cidp-bypass="1" data-no-intercept="1" class="flex items-center gap-1.5">
                        <input type="text" id="gateBarcodeManualInput" list="gateBarcodeDatalist" placeholder="Scan USB / ketik kode PG-..." class="flex-1 px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-mono font-bold uppercase focus:bg-white focus:border-[#0170b9] focus:outline-none">
                        <datalist id="gateBarcodeDatalist">
                            <?php foreach ($preadvice_ready_scan as $pr):
                                $prIsPu = (($pr['job_type'] ?? '') === 'pick_up' && ($pr['cargo_type'] ?? '') !== 'lcl');
                            ?>
                                <option value="<?= htmlspecialchars($pr['pre_gate_code']) ?>">
                                    <?= htmlspecialchars(($prIsPu ? '[JEMPUT FIFO • ' . (($pr['load_status'] ?? 'FULL') === 'EMPTY' ? 'EMPTY' : 'ISI') . '] ' : '') . $pr['container_number'] . ' • ' . $pr['truck_plate'] . ' • Siklus #' . (int)($pr['cycle_no'] ?? 1)) ?>
                                </option>
                            <?php endforeach; ?>
                        </datalist>
                        <datalist id="gateBarcodeOutDatalist">
                            <?php foreach ($gateout_ready_scan as $go): ?>
                                <option value="<?= htmlspecialchars($go['code']) ?>"><?= htmlspecialchars($go['label']) ?></option>
                            <?php endforeach; ?>
                        </datalist>
                        <button type="submit" id="btnGateBarcodeSubmit" class="px-3.5 py-2 rounded-xl <?= $isInitScanOutMode ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-slate-900 hover:bg-[#004b87]' ?> text-white text-xs font-extrabold cursor-pointer shrink-0">
                            <?= $isInitScanOutMode ? 'Scan Keluar' : 'Scan Masuk' ?>
                        </button>
                    </form>

                    <!-- Daftar Otomatis Truk Penjemput Kontainer Lapangan (FIFO Waktu Timbun Terlama • Kuota Maks 50) -->
                    <div id="gateAutoPickupQuickPanel" class="<?= count($auto_pickup_ready_scan) > 0 ? '' : 'hidden ' ?>p-2.5 rounded-xl bg-indigo-50/75 border border-indigo-200 space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-extrabold uppercase tracking-wider text-indigo-950">
                                <i class="fa-solid fa-truck-ramp-box mr-1 text-indigo-700"></i>Auto-Jemput Kontainer Lapangan &bull; FIFO Terlama (<span id="gateAutoPickupCnt"><?= count($auto_pickup_ready_scan) ?></span>/50)
                            </span>
                            <span class="text-[9.5px] font-bold text-indigo-700">Reefer / Dry / DG / Empty</span>
                        </div>
                        <div id="gateAutoPickupList" class="space-y-1 max-h-48 overflow-y-auto">
                            <?php foreach ($auto_pickup_ready_scan as $apu):
                                $isEmpApu = (strtoupper((string)($apu['load_status'] ?? 'FULL')) === 'EMPTY');
                                $apuCargo = strtoupper(trim((string)($apu['cargo_type'] ?? ($isEmpApu ? 'EMPTY' : 'DRY'))));
                                $apuCargoCls = $isEmpApu
                                    ? 'bg-slate-100 text-slate-800 border border-slate-200'
                                    : ($apuCargo === 'REEFER'
                                        ? 'bg-cyan-100 text-cyan-900 border border-cyan-300'
                                        : ($apuCargo === 'DG' ? 'bg-rose-100 text-rose-800 border border-rose-200' : 'bg-amber-100 text-amber-900 border border-amber-200'));
                                $apuCargoLbl = $isEmpApu ? 'EMPTY' : ($apuCargo === 'REEFER' ? 'FULL REEFER' : ($apuCargo === 'DG' ? 'FULL DG' : 'FULL DRY'));
                                $apuQrJson = htmlspecialchars(json_encode([
                                    'pre_gate_code' => $apu['pre_gate_code'],
                                    'license_plate' => $apu['truck_plate'],
                                    'container_number' => $apu['container_number'],
                                    'driver_name' => $apu['driver_name'] ?? 'Sopir Penjemput',
                                    'company' => $apu['company'] ?? 'PT Armada Penjemput',
                                    'gate_lane' => 'AUTO (IN 1-6)',
                                    'stage' => 'in',
                                    'destination' => 'Jemput FIFO ' . $apu['slot_code'] . ' (' . $apuCargoLbl . ')'
                                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
                            <div class="flex items-center justify-between gap-1.5 bg-white px-2 py-1 rounded-lg border border-indigo-200/80 text-[10.5px]" data-apu-code="<?= htmlspecialchars($apu['pre_gate_code']) ?>">
                                <div class="min-w-0 truncate">
                                    <span class="font-mono font-extrabold text-slate-900"><?= htmlspecialchars($apu['pre_gate_code']) ?></span>
                                    <span class="font-mono font-bold text-indigo-700"> &bull; <?= htmlspecialchars($apu['container_number']) ?></span>
                                    <span class="ml-1 px-1 py-0.2 rounded text-[9px] font-extrabold <?= $apuCargoCls ?>"><?= $apuCargoLbl ?></span>
                                    <span class="text-[9.5px] text-slate-500"> &bull; <?= htmlspecialchars($apu['slot_code']) ?> (<?= htmlspecialchars($apu['dwell_label']) ?>)</span>
                                </div>
                                <div class="flex items-center gap-1 shrink-0">
                                    <button type="button" onclick='printGateQrLabelData(<?= $apuQrJson ?>)' class="px-1.5 py-0.5 rounded bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[9.5px] cursor-pointer" title="Label QR Tiket Jemput">
                                        <i class="fa-solid fa-qrcode"></i>
                                    </button>
                                    <button type="button" onclick="quickScanGateInCode('<?= htmlspecialchars($apu['pre_gate_code'], ENT_QUOTES) ?>')" class="px-2 py-0.5 rounded-md bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold text-[10px] cursor-pointer">
                                        <i class="fa-solid fa-barcode mr-0.5"></i>Scan Jemput
                                    </button>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Daftar Cepat Antrean Siap Scan Gate-Out (tampil langsung di bawah Scanner saat ada truk siap keluar) -->
                    <div id="gateScanOutQuickPanel" class="<?= count($gateout_ready_scan) > 0 ? '' : 'hidden ' ?>p-2.5 rounded-xl bg-emerald-50/70 border border-emerald-200 space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-extrabold uppercase tracking-wider text-emerald-900"><i class="fa-solid fa-qrcode mr-1"></i>Antrean Siap Scan Gate-Out (<span id="gateScanOutQuickCnt"><?= count($gateout_ready_scan) ?></span>)</span>
                            <button type="button" onclick="setGateScanMode('OUT', 'AUTO')" class="text-[10px] font-bold text-emerald-700 hover:underline cursor-pointer">Aktifkan Mode OUT</button>
                        </div>
                        <div id="gateScanOutQuickList" class="space-y-1 max-h-36 overflow-y-auto">
                            <?php foreach (array_slice($gateout_ready_scan, 0, 10) as $gos): ?>
                            <div class="flex items-center justify-between gap-1.5 bg-white px-2 py-1 rounded-lg border border-emerald-200/80 text-[10.5px]" data-qout-plate="<?= htmlspecialchars($gos['plate']) ?>" data-qout-code="<?= htmlspecialchars($gos['code']) ?>">
                                <div class="min-w-0 truncate">
                                    <span class="font-mono font-extrabold text-slate-900"><?= htmlspecialchars($gos['code']) ?></span>
                                    <span class="text-slate-500"> &bull; <?= htmlspecialchars($gos['plate']) ?></span>
                                    <span data-qout-badge class="ml-1 px-1 py-0.2 rounded text-[9px] font-bold <?= !empty($gos['ready']) ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>"><?= !empty($gos['ready']) ? 'SIAP OUT' : 'CEK SYARAT' ?></span>
                                </div>
                                <button type="button" onclick="quickScanGateOutCode('<?= htmlspecialchars($gos['code'], ENT_QUOTES) ?>')" class="px-2 py-0.5 rounded-md bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10px] cursor-pointer shrink-0">
                                    <i class="fa-solid fa-barcode mr-0.5"></i>Scan Out
                                </button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- KOLOM KANAN: STATUS HASIL SCAN & ANTI-DOUBLE-SCAN LOCK -->
                <div class="lg:col-span-7 space-y-3">
                    <div id="gateBarcodeResultCard" class="p-4 rounded-xl border-2 border-slate-200 bg-slate-50/70 space-y-2.5 min-h-[210px] flex flex-col justify-between">
                        <div class="flex items-start gap-3">
                            <span class="w-9 h-9 rounded-xl bg-slate-200 text-slate-600 flex items-center justify-center shrink-0 text-sm">
                                <i class="fa-solid fa-barcode"></i>
                            </span>
                            <div>
                                <div class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">Status Pemindai Gerbang IN &amp; OUT</div>
                                <h4 class="text-sm font-extrabold text-slate-900 mt-0.5">Menunggu Pemindaian Barcode / QR Gate Pass</h4>
                                <p class="text-xs text-slate-600 mt-1 leading-relaxed">
                                    <strong>Mode Gate-In:</strong> Pindai tiket <code>PG-...</code> untuk masuk terminal, menerbitkan EIR + WO, dan langsung mencatat tagihan Billing (tiket terkunci dari scan masuk ulang). <strong>Mode Gate-Out:</strong> Pindai tiket yang sama setelah Alat Berat / CFS / Bea Cukai &amp; Billing selesai 100% untuk buka palang keluar (<code>Rp 0</code>).
                                </p>
                            </div>
                        </div>
                        <div class="grid grid-cols-3 gap-2 pt-2 border-t border-slate-200 text-[11px]">
                            <div class="bg-white p-2 rounded-lg border border-slate-200">
                                <span class="text-slate-400 block text-[9.5px] uppercase font-bold">Scan Masuk (IN)</span>
                                <strong class="text-[#0170b9]">Billing &amp; Kunci IN 🔒</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-slate-200">
                                <span class="text-slate-400 block text-[9.5px] uppercase font-bold">Scan Keluar (OUT)</span>
                                <strong class="text-emerald-700">Wajib Semua Selesai</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-slate-200">
                                <span class="text-slate-400 block text-[9.5px] uppercase font-bold">Buka Kunci</span>
                                <strong class="text-slate-800">Siklus Baru (Ulang)</strong>
                            </div>
                        </div>
                    </div>

                    <div id="gateScanRecentWrap" class="hidden bg-slate-50 rounded-xl border border-slate-200 p-2.5 space-y-1.5">
                        <div class="text-[10px] font-extrabold uppercase text-slate-500">Log Pemindaian Sesi Ini</div>
                        <div id="gateScanRecentList" class="space-y-1 text-[11px] max-h-28 overflow-y-auto"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Bar Kontrol Ringkas Mode Darurat Manual & Antrean Gate-Out (Panel Trigger Tersembunyi Secara Default) -->
        <div id="gateFallbackToggleBar" class="bg-white rounded-2xl px-4 py-3 border border-slate-200 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="w-8 h-8 rounded-xl bg-slate-100 border border-slate-200 text-slate-700 flex items-center justify-center text-xs shrink-0">
                    <i class="fa-solid fa-sliders"></i>
                </span>
                <div class="min-w-0">
                    <div class="text-xs font-extrabold text-slate-900">Cadangan Input Manual Gate &amp; Antrean Gate-Out</div>
                    <p class="text-[11px] text-slate-500">Disembunyikan agar operator fokus ke pemindai kamera; buka hanya jika kamera scanner gangguan atau untuk proses truk Gate-Out.</p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0 flex-wrap">
                <span class="px-2.5 py-1 rounded-xl bg-blue-50 text-[#004b87] border border-blue-200 text-[11px] font-bold">
                    Siap Masuk: <?= $total_pregate_pool ?>
                </span>
                <button type="button" onclick="setGateScanMode('OUT', 'AUTO'); document.getElementById('gateBarcodeScannerPanel')?.scrollIntoView({behavior:'smooth', block:'center'});" class="px-2.5 py-1 rounded-xl <?= count($waiting_gate_out_trucks) > 0 ? 'bg-emerald-600 hover:bg-emerald-700 text-white border-emerald-700 animate-pulse' : 'bg-emerald-50 text-emerald-800 border-emerald-200' ?> border text-[11px] font-extrabold cursor-pointer">
                    <i class="fa-solid fa-qrcode mr-1"></i>Scan Gate-Out: <?= count($waiting_gate_out_trucks) ?> Truk
                </button>
                <button type="button" id="btnToggleGateFallback" onclick="toggleGateFallbackPanel()" class="px-3 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer inline-flex items-center gap-1.5 transition">
                    <i class="fa-solid fa-chevron-down text-[10px]" id="iconToggleGateFallback"></i>
                    <span id="txtToggleGateFallback"><?= count($waiting_gate_out_trucks) > 0 ? 'Buka Gate-Out / Mode Manual' : 'Tampilkan Mode Manual' ?></span>
                </button>
            </div>
        </div>

        <div id="gateTriggerSection" class="<?= ($isTriggerOutUrl || (($_GET['focus'] ?? '') === 'out')) ? '' : 'hidden ' ?>bg-white rounded-2xl p-5 border border-slate-200 shadow-2xs space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                <div>
                    <h3 class="text-base font-extrabold text-slate-900 flex items-center gap-2">
                        <i class="fa-solid fa-screwdriver-wrench text-amber-500"></i>
                        <span>Mode Darurat Manual Gate-In &amp; Pencocokan Gate-Out</span>
                    </h3>
                </div>
                <div class="flex items-center gap-2 shrink-0 flex-wrap">
                    <span class="px-3 py-1.5 rounded-xl bg-blue-50 text-[#004b87] border border-blue-200 text-xs font-extrabold">
                        Siap Gate-In: <?= $total_pregate_pool ?> Box (+<?= count($pickup_chassis_candidates) ?> Siap Jemput)
                    </span>
                    <span class="px-3 py-1.5 rounded-xl bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs font-extrabold">
                        Siap Gate-Out: <?= count($waiting_gate_out_trucks) ?> Truk
                    </span>
                    <button type="button" onclick="toggleGateFallbackPanel(false)" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold cursor-pointer">
                        Sembunyikan &times;
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 xl:grid-cols-2 gap-4 text-xs">
                <!-- JALUR 1: CADANGAN INPUT MANUAL GATE-IN JIKA KAMERA SCANNER GANGGUAN -->
                <form onsubmit="submitSmartGateIn(event)" id="sgiTriggerForm" class="p-4 rounded-xl bg-slate-50 border-2 border-slate-200 space-y-3 transition-all">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-extrabold text-[#004b87] uppercase tracking-wide"><i class="fa-solid fa-triangle-exclamation text-amber-500 mr-1"></i>Cadangan Manual Gate-In (Kamera Gangguan)</span>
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
                        <span><i class="fa-solid fa-circle-check text-emerald-600 mr-1"></i><strong>Tagihan Instan Gate-In:</strong> Otomatis Masuk Billing &amp; <strong>LUNAS</strong> (Odoo Sync Non-Blocking)</span>
                        <span class="font-mono font-extrabold text-emerald-700 shrink-0">Rp 55.500 (Inc. PPN)</span>
                    </div>
                    <button type="submit" id="btnTriggerGateInConfirm" class="w-full py-2.5 rounded-xl bg-gradient-to-r from-[#004b87] to-[#0170b9] hover:from-[#01589c] hover:to-[#0284c7] text-white font-extrabold transition cursor-pointer flex items-center justify-center gap-1.5 shadow-sm">
                        <i class="fa-solid fa-door-open text-amber-300"></i>
                        <span>Simpan Manual Gate-In &amp; Buka Palang &rarr;</span>
                    </button>
                </form>

                <!-- JALUR 2: TRIGGER KONFIRMASI & PENCOCOKAN GATE-OUT (HANYA TRUK YANG SUDAH SELESAI BONGKAR / MUAT) -->
                <div id="stasiunGateOut" class="p-4 rounded-xl bg-emerald-50/40 border-2 border-emerald-200 space-y-3 flex flex-col justify-between">
                    <div class="space-y-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <span class="font-extrabold text-emerald-900 uppercase tracking-wide"><i class="fa-solid fa-door-open mr-1 text-emerald-600"></i>Tahap 2B &bull; Trigger Pencocokan Gate-Out</span>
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
                                            $wLane   = !empty($wt['gate_out_lane']) ? strtoupper(trim((string)$wt['gate_out_lane'])) : ($isLclPu ? 'OUT-02' : ($isPu ? 'OUT-01' : 'OUT-03'));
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

                        <!-- DAFTAR TRUK DI PLAZA OUTBOUND & SYARAT LUNAS + SETUJU KELUAR -->
                        <div class="overflow-x-auto max-h-56 bg-white rounded-lg border border-slate-200">
                            <table class="w-full text-left border-collapse text-[11px]">
                                <thead class="bg-slate-100 text-slate-600 text-[9.5px] uppercase">
                                    <tr>
                                        <th class="py-1.5 px-2.5">Truk Siap Keluar</th>
                                        <th class="py-1.5 px-2.5">Status Muatan, Tagihan &amp; Persetujuan</th>
                                        <th class="py-1.5 px-2.5 text-right">Aksi Keluar</th>
                                    </tr>
                                </thead>
                                <tbody id="waitingGateOutTbody" class="divide-y divide-slate-100">
                                    <?php if (empty($waiting_gate_out_trucks)): ?>
                                        <tr data-wout-empty="1">
                                            <td colspan="3" class="py-4 px-3 text-center text-slate-500">
                                                <div class="font-bold text-slate-700">Belum ada armada siap Gate-Out.</div>
                                            </td>
                                        </tr>
                                    <?php else: foreach ($waiting_gate_out_trucks as $wTrk):
                                        $isLclPuRow = (($wTrk['mission_type'] ?? '') === 'lcl_pickup');
                                        $isPuOut    = (($wTrk['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclPuRow;
                                        $outCtr     = $isPuOut ? (string)($wTrk['container_number'] ?? '') : '';
                                        $outLane    = !empty($wTrk['gate_out_lane']) ? strtoupper(trim((string)$wTrk['gate_out_lane'])) : ($isLclPuRow ? 'OUT-02' : ($isPuOut ? 'OUT-01' : 'OUT-03'));
                                        $outMode    = $isPuOut ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
                                        $clr        = $wTrk['clearance'] ?? ['allowed' => false, 'can_approve' => false, 'billing_paid' => false, 'unpaid_amount' => 0, 'gate_out_approved' => false, 'primary_container' => ''];
                                        $billRef    = (string)($clr['primary_container'] ?: ($outCtr ?: $wTrk['license_plate']));
                                        $rowBgCls   = !empty($clr['allowed'])
                                            ? 'bg-emerald-50/40 hover:bg-emerald-50/80'
                                            : (!empty($clr['billing_paid'])
                                                ? 'bg-amber-50/40 hover:bg-amber-50/75'
                                                : 'bg-rose-50/35 hover:bg-rose-50/70');
                                    ?>
                                    <tr class="<?= $rowBgCls ?>" data-wout-plate="<?= htmlspecialchars(strtoupper(trim((string)$wTrk['license_plate']))) ?>" data-wout-lane="<?= htmlspecialchars($outLane) ?>" data-wout-ctr="<?= htmlspecialchars($outCtr) ?>" data-wout-mode="<?= htmlspecialchars($outMode) ?>">
                                        <td class="py-1.5 px-2.5 font-mono">
                                            <div class="font-extrabold text-slate-900"><?= htmlspecialchars($wTrk['license_plate']) ?></div>
                                            <span class="text-[9.5px] font-sans font-semibold text-slate-500"><?= htmlspecialchars($wTrk['company'] ?: 'Armada Terdaftar') ?></span>
                                        </td>
                                        <td class="py-1.5 px-2.5 text-[10px] space-y-1">
                                            <div>
                                                <?php if ($isLclPuRow): ?>
                                                    <span class="font-bold text-cyan-800"><i class="fa-solid fa-boxes-packing mr-1"></i>Selesai Ambil Kargo LCL (<?= $outLane ?>)</span>
                                                <?php elseif ($isPuOut): ?>
                                                    <span class="font-bold text-indigo-700"><i class="fa-solid fa-box mr-1"></i>Selesai Lift-On: <?= htmlspecialchars($outCtr) ?> (<?= $outLane ?>)</span>
                                                <?php else: ?>
                                                    <span class="font-bold text-slate-700"><i class="fa-solid fa-trailer mr-1"></i>Selesai Bongkar &bull; Chassis Kosong (<?= $outLane ?>)</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-1">
                                                <?php if (empty($clr['billing_paid'])): ?>
                                                    <span class="px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 border border-rose-300 font-extrabold text-[9.5px]">
                                                        <i class="fa-solid fa-receipt mr-0.5"></i>ADA TAGIHAN Rp <?= number_format((float)$clr['unpaid_amount'], 0, ',', '.') ?>
                                                    </span>
                                                    <a href="dashboard.php?page=billing&amp;search=<?= urlencode($billRef) ?>" class="px-1.5 py-0.5 rounded bg-rose-600 hover:bg-rose-700 text-white font-bold text-[9.5px]" title="Lunasi tagihan sebelum keluar">Bayar &rarr;</a>
                                                <?php else: ?>
                                                    <span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 border border-emerald-300 font-bold text-[9.5px]">
                                                        <i class="fa-solid fa-check-circle mr-0.5"></i>Tagihan Lunas
                                                    </span>
                                                <?php endif; ?>

                                                <span data-wout-appr-badge>
                                                <?php if (!empty($clr['gate_out_approved'])): ?>
                                                    <span class="px-1.5 py-0.5 rounded bg-emerald-600 text-white font-extrabold text-[9.5px]" title="<?= htmlspecialchars((string)($clr['approved_by'] ?? 'Petugas')) ?>">
                                                        <i class="fa-solid fa-stamp mr-0.5"></i>Disetujui Keluar &check;
                                                    </span>
                                                <?php elseif (!empty($clr['can_approve'])): ?>
                                                    <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-300 font-extrabold text-[9.5px]">
                                                        <i class="fa-solid fa-clock mr-0.5"></i>Belum Disetujui Keluar
                                                    </span>
                                                <?php else: ?>
                                                    <span class="px-1.5 py-0.5 rounded bg-slate-200 text-slate-700 font-bold text-[9.5px]">
                                                        <i class="fa-solid fa-lock mr-0.5"></i>Belum Setuju
                                                    </span>
                                                <?php endif; ?>
                                                </span>
                                            </div>
                                        </td>
                                        <?php
                                        $wPltKey = strtoupper(trim((string)($wTrk['license_plate'] ?? '')));
                                        $wCtrKey = strtoupper(trim((string)($outCtr ?: ($wTrk['container_number'] ?? ''))));
                                        $wPgOut  = $gate_pg_by_plate_active[$wPltKey] ?? (($wCtrKey !== '' && isset($gate_pg_by_ctr_active[$wCtrKey])) ? $gate_pg_by_ctr_active[$wCtrKey] : '');
                                        $wQrPayload = htmlspecialchars(json_encode([
                                            'pre_gate_code' => $wPgOut,
                                            'license_plate' => $wTrk['license_plate'],
                                            'container_number' => $outCtr ?: ($isLclPuRow ? 'KARGO LCL CFS' : 'CHASSIS KOSONG'),
                                            'driver_name' => $wTrk['driver_name'] ?? 'Pengemudi Terdaftar',
                                            'company' => $wTrk['company'] ?? 'Armada Terdaftar',
                                            'gate_lane' => $outLane,
                                            'gate_out_lane' => $outLane,
                                            'stage' => 'waiting_out',
                                            'destination' => $wTrk['destination'] ?? 'Siap Scan Gate-Out'
                                        ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                        ?>
                                        <td class="py-1.5 px-2.5 text-right whitespace-nowrap">
                                            <div class="inline-flex items-center justify-end gap-1 flex-wrap" data-wout-actions>
                                                <button type="button" onclick='printGateQrLabelData(<?= $wQrPayload ?>)' class="px-2 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-bold text-[10px] cursor-pointer" title="Cetak Label QR & Barcode Gate-Out">
                                                    <i class="fa-solid fa-qrcode mr-1"></i>Label QR
                                                </button>
                                                <?php if (empty($clr['gate_out_approved'])): ?>
                                                <button type="button" data-btn-approve onclick="approveGateOutTruck('<?= htmlspecialchars($wTrk['license_plate'], ENT_QUOTES) ?>', '<?= htmlspecialchars($billRef, ENT_QUOTES) ?>', this, <?= (int)$wTrk['id'] ?>)"
                                                    class="px-2 py-1 rounded-lg font-extrabold text-[10px] cursor-pointer <?= !empty($clr['can_approve']) ? 'bg-indigo-600 hover:bg-indigo-700 text-white shadow-2xs' : 'bg-slate-200 hover:bg-slate-300 text-slate-700 border border-slate-300' ?>"
                                                    title="<?= !empty($clr['can_approve']) ? 'Klik 1x untuk menyetujui Gate-Out armada ini (tanpa refresh)' : 'Tagihan/dokumen harus lunas dulu sebelum bisa disetujui' ?>">
                                                    <i class="fa-solid fa-stamp mr-1"></i>Setujui Keluar
                                                </button>
                                                <?php endif; ?>
                                                <button type="button" data-btn-release onclick="submitSmartGateOut('<?= htmlspecialchars($outCtr, ENT_QUOTES) ?>', '<?= htmlspecialchars($wTrk['license_plate'], ENT_QUOTES) ?>', this, '<?= $outLane ?>', '<?= $outMode ?>')"
                                                    class="px-2.5 py-1 rounded-lg font-extrabold text-[10px] cursor-pointer <?= !empty($clr['allowed']) ? 'bg-emerald-600 hover:bg-emerald-700 text-white shadow-2xs' : 'bg-rose-100 hover:bg-rose-200 text-rose-800 border border-rose-300' ?>"
                                                    title="<?= !empty($clr['allowed']) ? 'Tagihan lunas & sudah disetujui — klik 1x untuk langsung rilis keluar (tanpa refresh)' : 'Gate-Out masih terkunci: wajib tagihan lunas & disetujui keluar' ?>">
                                                    <i class="fa-solid <?= !empty($clr['allowed']) ? 'fa-door-open' : 'fa-lock' ?> mr-1"></i>Rilis Keluar
                                                </button>
                                            </div>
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
                if (zEl) zEl.textContent = 'Jemput Kontainer di Yard (' + (foundPu ? ('Slot ' + foundPu.slot_code) : 'Tahap 4 Lift-On') + ')';
                if (sEl) sEl.textContent = foundPu ? foundPu.slot_code : 'WO Lift-On';
                if (rEl) rEl.textContent = 'Chassis kosong masuk Gate-In -> lanjut Tahap 4 Alat Berat untuk Lift-On -> setelah terangkat otomatis siap Gate-Out.';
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
                if (rEl) rEl.textContent = 'Kontainer Ekspor ke Blok C -> lanjut Lift-Off di Tahap 4 Alat Berat.';
                if (laneEl && !laneEl.dataset.userLocked) laneEl.value = 'IN-01';
            } else {
                if (zEl) zEl.textContent = 'Yard Blok A (Laden Impor)';
                if (rEl) rEl.textContent = 'Penumpukan yard standar -> lanjut Lift-Off di Tahap 4 Alat Berat.';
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
        window.submitSmartGateOut = async function(ctrNo, puPlate, btn, outLane, exitMode) {
            const plateClean = String(puPlate || '').trim().toUpperCase();
            const ctrClean   = String(ctrNo || '').trim().toUpperCase();
            const laneUse    = outLane || (ctrClean ? 'OUT-01' : 'OUT-03');
            const modeUse    = exitMode || (ctrClean ? 'AUTO' : 'EMPTY_CHASSIS');
            if (btn && btn.dataset.gateBusy === '1') return;
            let origHtml = '';
            if (btn) {
                btn.dataset.gateBusy = '1';
                origHtml = btn.innerHTML;
                btn.disabled = true;
                btn.classList.add('opacity-75');
                btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i>Merilis...';
            }
            try {
                const res = await fetch('api/dryport_action.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'gate_out_smart',
                        container_number: ctrClean,
                        ocr_container_number: ctrClean,
                        truck_plate: plateClean,
                        gate_out_lane: laneUse,
                        exit_mode: modeUse
                    })
                });
                const data = await res.json();
                if (!res.ok || !data || !data.success) {
                    if (window.cidpToast) window.cidpToast('Gate-Out Ditahan', data?.message || 'Syarat rilis keluar belum terpenuhi.', 'error');
                    return { success: false, data };
                }
                if (typeof window.applyGateTruckReleasedInPlace === 'function') {
                    window.applyGateTruckReleasedInPlace(data, plateClean, ctrClean, data.gate_lane || laneUse);
                }
                if (window.cidpNotifyTwinSync) window.cidpNotifyTwinSync('gate_out_smart');
                if (window.cidpToast) window.cidpToast('Palang ' + (data.gate_lane || laneUse) + ' Terbuka ✓', data.message || ('Truk ' + plateClean + ' berhasil keluar.'), 'success');
                if (typeof window.syncGateSnapshotQuietly === 'function') window.syncGateSnapshotQuietly();
                return { success: true, data };
            } catch (err) {
                if (window.cidpToast) window.cidpToast('Gangguan Koneksi', err.message || 'Gagal menghubungi server.', 'error');
                return { success: false, error: err };
            } finally {
                if (btn && btn.isConnected) {
                    delete btn.dataset.gateBusy;
                    btn.disabled = false;
                    btn.classList.remove('opacity-75');
                    btn.innerHTML = origHtml;
                }
            }
        };
        window.approveGateOutTruck = async function(plate, ctrNo, btn, truckId) {
            const plateClean = String(plate || '').trim().toUpperCase();
            const ctrClean   = (ctrNo && String(ctrNo).toUpperCase() !== plateClean) ? String(ctrNo).trim().toUpperCase() : '';
            if (btn && btn.dataset.gateBusy === '1') return;
            let origHtml = '';
            if (btn) {
                btn.dataset.gateBusy = '1';
                origHtml = btn.innerHTML;
                btn.disabled = true;
                btn.classList.add('opacity-75');
                btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i>Setuju...';
            }
            try {
                const res = await fetch('api/dryport_action.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'approve_gate_out',
                        truck_id: truckId || 0,
                        truck_plate: plateClean,
                        container_number: ctrClean
                    })
                });
                const data = await res.json();
                if (!res.ok || !data || !data.success) {
                    if (window.cidpToast) window.cidpToast('Belum Bisa Disetujui', data?.message || 'Selesaikan tagihan/syarat terlebih dahulu.', 'error');
                    return { success: false, data };
                }
                if (typeof window.applyGateTruckApprovedInPlace === 'function') {
                    window.applyGateTruckApprovedInPlace(data, plateClean, ctrClean);
                }
                if (window.cidpNotifyTwinSync) window.cidpNotifyTwinSync('approve_gate_out');
                if (window.cidpToast) window.cidpToast('Disetujui Keluar ✓', data.message || ('Armada ' + plateClean + ' siap dirilis/scan keluar.'), 'success');
                return { success: true, data };
            } catch (err) {
                if (window.cidpToast) window.cidpToast('Gangguan Koneksi', err.message || 'Gagal menghubungi server.', 'error');
                return { success: false, error: err };
            } finally {
                if (btn && btn.isConnected) {
                    delete btn.dataset.gateBusy;
                    btn.disabled = false;
                    btn.classList.remove('opacity-75');
                    btn.innerHTML = origHtml;
                }
            }
        };

        window.toggleGateFallbackPanel = function(forceOpen) {
            const sec = document.getElementById('gateTriggerSection');
            const txt = document.getElementById('txtToggleGateFallback');
            const ico = document.getElementById('iconToggleGateFallback');
            if (!sec) return;
            const shouldOpen = (typeof forceOpen === 'boolean') ? forceOpen : sec.classList.contains('hidden');
            sec.classList.toggle('hidden', !shouldOpen);
            if (txt) txt.textContent = shouldOpen ? 'Sembunyikan Mode Manual' : 'Tampilkan Mode Manual / Gate-Out';
            if (ico) ico.className = shouldOpen ? 'fa-solid fa-chevron-up text-[10px]' : 'fa-solid fa-chevron-down text-[10px]';
            if (shouldOpen) {
                sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        };

        // =====================================================================
        // MESIN PEMINDAI KAMERA BARCODE/QR GATE (ANTI-DOUBLE-SCAN & SIKLUS)
        // =====================================================================
        let gateQrScannerInstance = null;
        let gateCamRunning = false;
        let gateScanInFlight = false;
        let gateLastScanText = '';
        let gateLastScanTs = 0;

        function playGateScanTone(ok) {
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return;
                const ctx = new Ctx();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.type = ok ? 'sine' : 'sawtooth';
                osc.frequency.value = ok ? 920 : 220;
                gain.gain.value = 0.08;
                osc.start();
                osc.stop(ctx.currentTime + (ok ? 0.14 : 0.28));
            } catch (e) {}
        }

        function setGateCamDiag(msg, isWarn) {
            const el = document.getElementById('gateCamDiagTxt');
            if (!el) return;
            el.textContent = msg;
            el.className = 'text-[10.5px] mt-0.5 ' + (isWarn ? 'text-rose-600 font-bold' : 'text-slate-500');
        }

        function escGateScan(s) {
            return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        const GATE_SCAN_IN_LANES  = <?= json_encode(array_map(fn($l) => $l['code'], $inbound_lanes_list)) ?>;
        const GATE_SCAN_OUT_LANES = <?= json_encode(array_map(fn($l) => $l['code'], $outbound_lanes_list)) ?>;

        window.setGateScanMode = function(mode, preferredLane) {
            const m = String(mode || 'IN').toUpperCase() === 'OUT' ? 'OUT' : 'IN';
            const modeInp = document.getElementById('gateScanModeInput');
            const btnIn   = document.getElementById('btnScanModeIn');
            const btnOut  = document.getElementById('btnScanModeOut');
            const laneSel = document.getElementById('gateScanLane');
            const manInp  = document.getElementById('gateBarcodeManualInput');
            const subBtn  = document.getElementById('btnGateBarcodeSubmit');

            if (modeInp) modeInp.value = m;
            if (btnIn && btnOut) {
                if (m === 'OUT') {
                    btnIn.className  = 'py-1.5 px-2.5 rounded-lg bg-transparent text-slate-600 hover:text-slate-900 font-bold cursor-pointer flex items-center justify-center gap-1.5 transition';
                    btnOut.className = 'py-1.5 px-2.5 rounded-lg bg-emerald-600 text-white font-extrabold cursor-pointer flex items-center justify-center gap-1.5 transition shadow-2xs';
                } else {
                    btnIn.className  = 'py-1.5 px-2.5 rounded-lg bg-[#0170b9] text-white font-extrabold cursor-pointer flex items-center justify-center gap-1.5 transition shadow-2xs';
                    btnOut.className = 'py-1.5 px-2.5 rounded-lg bg-transparent text-slate-600 hover:text-slate-900 font-bold cursor-pointer flex items-center justify-center gap-1.5 transition';
                }
            }
            if (laneSel) {
                const lanes = (m === 'OUT') ? GATE_SCAN_OUT_LANES : GATE_SCAN_IN_LANES;
                const autoLbl = (m === 'OUT') ? 'AUTO (OUT 1-4)' : 'AUTO (IN 1-6)';
                laneSel.innerHTML = `<option value="AUTO">${autoLbl}</option>` + lanes.map(c => `<option value="${escGateScan(c)}">${escGateScan(c)}</option>`).join('');
                if (preferredLane && lanes.includes(preferredLane)) {
                    laneSel.value = preferredLane;
                } else {
                    laneSel.value = 'AUTO';
                }
                laneSel.className = 'w-28 bg-white border border-slate-200 text-xs font-mono font-bold rounded-lg px-2 py-1.5 ' + (m === 'OUT' ? 'text-emerald-800' : 'text-[#004b87]');
            }
            if (manInp) {
                manInp.setAttribute('list', m === 'OUT' ? 'gateBarcodeOutDatalist' : 'gateBarcodeDatalist');
                manInp.placeholder = m === 'OUT'
                    ? 'Scan PG-... / APT-... / Box siap keluar'
                    : 'Scan USB / ketik kode PG-...';
            }
            if (subBtn && !gateScanInFlight) {
                subBtn.textContent = m === 'OUT' ? 'Scan Keluar' : 'Scan Masuk';
                subBtn.className = 'px-3.5 py-2 rounded-xl text-white text-xs font-extrabold cursor-pointer shrink-0 ' + (m === 'OUT' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-slate-900 hover:bg-[#004b87]');
            }
        };

        window.renderGateBarcodeResult = function(d, scannedCode) {
            window.__cidpLastGateScanResult = { data: d, code: scannedCode };
            const card = document.getElementById('gateBarcodeResultCard');
            if (!card) return;

            const recentWrap = document.getElementById('gateScanRecentWrap');
            const recentList = document.getElementById('gateScanRecentList');
            const timeNow = new Date().toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour12: false }) + ' WIB';
            const isOutDir = Boolean((d && d.direction === 'OUT') || (document.getElementById('gateScanModeInput')?.value === 'OUT'));
            if (d && d.direction === 'OUT' && document.getElementById('gateScanModeInput')?.value !== 'OUT' && typeof window.setGateScanMode === 'function') {
                window.setGateScanMode('OUT', d.gate_lane || 'AUTO');
            }

            if (d && d.success) {
                window.__lastGateScanQrPayload = {
                    pre_gate_code: d.pre_gate_code || scannedCode || '',
                    license_plate: d.truck_plate || '',
                    container_number: d.container_number || '',
                    gate_lane: d.gate_lane || '',
                    gate_out_lane: isOutDir ? (d.gate_lane || '') : '',
                    eir_number: d.eir_number || '',
                    driver_name: d.driver_name || 'Pengemudi CIDP',
                    company: d.company || '',
                    stage: isOutDir ? 'gate_out' : 'in',
                    destination: d.message || (isOutDir ? 'Selesai Gate-Out Terminal CIDP' : ('Gate-In Menuju ' + (d.target_slot || 'Yard')))
                };
                card.className = 'p-4 rounded-xl border-2 border-emerald-400 bg-emerald-50/70 space-y-2.5 min-h-[210px] flex flex-col justify-between shadow-xs';
                if (isOutDir) {
                    card.innerHTML = `
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-start gap-2.5">
                                <span class="w-9 h-9 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0 text-sm shadow-2xs">
                                    <i class="fa-solid fa-door-open"></i>
                                </span>
                                <div>
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="px-2 py-0.5 rounded-full bg-emerald-600 text-white text-[9.5px] font-black uppercase"><i class="fa-solid fa-lock-open mr-1"></i>PALANG KELUAR ${escGateScan(d.gate_lane)} TERBUKA</span>
                                        <span class="px-2 py-0.5 rounded-full bg-slate-900 text-white text-[9.5px] font-bold"><i class="fa-solid fa-lock mr-1"></i>SELESAI &amp; TERKUNCI (SIKLUS #${escGateScan(d.cycle_no || 1)})</span>
                                    </div>
                                    <h4 class="text-sm font-black text-emerald-950 mt-1 font-mono">${escGateScan(d.pre_gate_code || scannedCode)} &bull; ${escGateScan(d.truck_plate)} ${d.container_number && d.container_number !== '-' ? ('(' + escGateScan(d.container_number) + ')') : ''}</h4>
                                    <p class="text-[11.5px] text-emerald-900 mt-0.5 leading-snug">${escGateScan(d.message)}</p>
                                </div>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-emerald-200 text-[11px]">
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">Lajur Keluar</span>
                                <strong class="font-mono text-emerald-800">${escGateScan(d.gate_lane)} (OUT)</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">EIR Gate-Out</span>
                                <strong class="font-mono text-[#0170b9]">${escGateScan(d.eir_number)}</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">Status Siklus</span>
                                <strong class="font-mono text-slate-900">SELESAI 🔒</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200 flex items-center justify-between gap-1">
                                <div>
                                    <span class="text-slate-400 block text-[9px] uppercase font-bold">Biaya Gate-Out</span>
                                    <strong class="font-mono text-emerald-700">Rp 0 (Gratis)</strong>
                                </div>
                                <div class="flex items-center gap-1 shrink-0">
                                    <button type="button" onclick="printLastGateScanQrLabel()" class="px-2 py-1 rounded bg-[#004b87] hover:bg-[#0170b9] text-white text-[10px] font-extrabold inline-flex items-center gap-1 cursor-pointer" title="Cetak Label QR & Barcode Gate-Out">
                                        <i class="fa-solid fa-qrcode"></i><span>Label QR</span>
                                    </button>
                                    <a href="document.php?type=gate_pass&plate=${encodeURIComponent(d.truck_plate || '')}&container=${encodeURIComponent(d.container_number || '')}" target="_blank" class="px-1.5 py-1 rounded bg-slate-200 hover:bg-slate-300 text-slate-800 text-[10px] font-bold" title="Buka Cetak Surat Jalan Resmi (A4)">SJ A4</a>
                                </div>
                            </div>
                        </div>`;
                } else {
                    card.innerHTML = `
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-start gap-2.5">
                                <span class="w-9 h-9 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0 text-sm shadow-2xs">
                                    <i class="fa-solid fa-check-double"></i>
                                </span>
                                <div>
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="px-2 py-0.5 rounded-full bg-emerald-600 text-white text-[9.5px] font-black uppercase"><i class="fa-solid fa-lock-open mr-1"></i>PALANG ${escGateScan(d.gate_lane)} TERBUKA</span>
                                        <span class="px-2 py-0.5 rounded-full bg-slate-900 text-white text-[9.5px] font-bold"><i class="fa-solid fa-lock mr-1"></i>TIKET TERKUNCI (SIKLUS #${escGateScan(d.cycle_no || 1)})</span>
                                    </div>
                                    <h4 class="text-sm font-black text-emerald-950 mt-1 font-mono">${escGateScan(d.pre_gate_code || scannedCode)} &bull; ${escGateScan(d.container_number)} (${escGateScan(d.truck_plate)})</h4>
                                    <p class="text-[11.5px] text-emerald-900 mt-0.5 leading-snug">${escGateScan(d.message)}</p>
                                </div>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-emerald-200 text-[11px]">
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">Lajur &amp; Slot</span>
                                <strong class="font-mono text-slate-900">${escGateScan(d.gate_lane)} &rarr; ${escGateScan(d.target_slot)}</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">EIR Gate-In</span>
                                <strong class="font-mono text-[#0170b9]">${escGateScan(d.eir_number)}</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200">
                                <span class="text-slate-400 block text-[9px] uppercase font-bold">Work Order</span>
                                <strong class="font-mono text-indigo-700">${escGateScan(d.wo_number)}</strong>
                            </div>
                            <div class="bg-white p-2 rounded-lg border border-emerald-200 flex items-center justify-between gap-1">
                                <div class="min-w-0">
                                    <span class="text-slate-400 block text-[9px] uppercase font-bold">Tagihan Billing</span>
                                    <a href="dashboard.php?page=billing&ctr=${encodeURIComponent(d.container_number || '')}" class="font-mono font-extrabold text-emerald-700 hover:underline block truncate" title="${escGateScan(d.gate_in_invoice || 'LUNAS')}">LUNAS &bull; ${escGateScan((d.gate_in_invoice || '').slice(-8) || 'PAID')}</a>
                                </div>
                                <div class="flex items-center gap-1 shrink-0">
                                    <button type="button" onclick="printLastGateScanQrLabel()" class="px-2 py-1 rounded bg-[#004b87] hover:bg-[#0170b9] text-white text-[10px] font-extrabold inline-flex items-center gap-1 cursor-pointer" title="Cetak Label QR & Barcode Gate-In">
                                        <i class="fa-solid fa-qrcode"></i><span>Label QR</span>
                                    </button>
                                    <a href="document.php?type=gate_pass&plate=${encodeURIComponent(d.truck_plate || '')}&container=${encodeURIComponent(d.container_number || '')}" target="_blank" class="px-1.5 py-1 rounded bg-slate-200 hover:bg-slate-300 text-slate-800 text-[10px] font-bold" title="Buka Cetak Surat Jalan Resmi (A4)">SJ A4</a>
                                </div>
                            </div>
                        </div>`;
                }
            } else {
                const isLock = Boolean(d && d.locked);
                const brCode = String(d?.blocked_reason || '');
                const isBillBlock = (brCode === 'BILLING_UNPAID' || brCode === 'BILLING_AND_APPROVAL_REQUIRED');
                const isApprBlock = (brCode === 'APPROVAL_REQUIRED');
                const isProcWait = Boolean(d && (brCode === 'PROCESS_NOT_COMPLETED' || brCode === 'NOT_GATED_IN_YET' || isApprBlock));
                const cardCls = (isProcWait && !isBillBlock)
                    ? 'p-4 rounded-xl border-2 border-amber-400 bg-amber-50/80 space-y-2.5 min-h-[210px] flex flex-col justify-between shadow-xs'
                    : 'p-4 rounded-xl border-2 border-rose-400 bg-rose-50/80 space-y-2.5 min-h-[210px] flex flex-col justify-between shadow-xs';
                const badgeCls = (isProcWait && !isBillBlock) ? 'bg-amber-600 text-white' : 'bg-rose-600 text-white';
                const badgeTxt = isBillBlock
                    ? 'GATE-OUT DITAHAN — ADA TAGIHAN BELUM LUNAS'
                    : (isApprBlock
                        ? 'GATE-OUT DITAHAN — BELUM DISETUJUI KELUAR'
                        : (isProcWait ? 'BELUM SELESAI SEMUA — GATE-OUT DITAHAN' : (isLock ? 'BARCODE TERKUNCI — DITOLAK' : 'SCAN DITOLAK')));
                const titleCls = (isProcWait && !isBillBlock) ? 'text-amber-950' : 'text-rose-950';
                const msgCls   = (isProcWait && !isBillBlock) ? 'text-amber-900' : 'text-rose-900';
                const boxBdr   = (isProcWait && !isBillBlock) ? 'border-amber-200' : 'border-rose-200';
                const billRef  = (d?.container_number && d.container_number !== '-') ? d.container_number : (d?.truck_plate || scannedCode);
                const billTxt  = (d && d.billing_paid === false)
                    ? (`BELUM LUNAS (Rp ${Number(d.unpaid_amount || 0).toLocaleString('id-ID')})`)
                    : 'LUNAS ✓';
                const apprTxt  = d?.gate_out_approved ? 'DISETUJUI ✓' : 'BELUM SETUJU';
                card.className = cardCls;
                card.innerHTML = `
                    <div class="flex items-start gap-2.5">
                        <span class="w-9 h-9 rounded-xl ${badgeCls} flex items-center justify-center shrink-0 text-sm shadow-2xs">
                            <i class="fa-solid ${isBillBlock ? 'fa-file-invoice-dollar' : (isApprBlock ? 'fa-stamp' : (isProcWait ? 'fa-hourglass-half' : (isLock ? 'fa-lock' : 'fa-ban')))}"></i>
                        </span>
                        <div>
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="px-2 py-0.5 rounded-full ${badgeCls} text-[9.5px] font-black uppercase">${escGateScan(badgeTxt)}</span>
                                ${d?.cycle_no ? `<span class="px-2 py-0.5 rounded-full bg-white border ${boxBdr} text-slate-800 text-[9.5px] font-mono font-bold">SIKLUS #${escGateScan(d.cycle_no)}</span>` : ''}
                            </div>
                            <h4 class="text-sm font-black ${titleCls} mt-1 font-mono">${escGateScan(d?.pre_gate_code || scannedCode)} ${d?.container_number ? ('• ' + escGateScan(d.container_number)) : ''}</h4>
                            <p class="text-[11.5px] ${msgCls} mt-1 leading-snug font-semibold">${escGateScan(d?.message || 'Barcode tidak dapat diproses.')}</p>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 pt-2 border-t ${boxBdr} text-[11px]">
                        <div class="bg-white p-2 rounded-lg border ${boxBdr}">
                            <span class="text-slate-400 block text-[9px] uppercase font-bold">Status Billing</span>
                            <strong class="font-mono ${d?.billing_paid === false ? 'text-rose-700' : 'text-emerald-700'} block">${escGateScan(billTxt)}</strong>
                            ${d?.billing_paid === false ? `<a href="dashboard.php?page=billing&amp;search=${encodeURIComponent(billRef)}" class="text-[10px] font-bold text-[#0170b9] hover:underline">Bayar Tagihan &rarr;</a>` : ''}
                        </div>
                        <div class="bg-white p-2 rounded-lg border ${boxBdr}">
                            <span class="text-slate-400 block text-[9px] uppercase font-bold">Persetujuan Keluar</span>
                            <strong class="font-mono ${d?.gate_out_approved ? 'text-emerald-700' : 'text-amber-800'} block">${escGateScan(apprTxt)}</strong>
                            ${d?.can_approve && !d?.gate_out_approved ? `<button type="button" onclick="approveGateOutTruck('${escGateScan(d.truck_plate || '')}', '${escGateScan(billRef)}', this, 0)" class="mt-0.5 px-2 py-0.5 rounded bg-indigo-600 hover:bg-indigo-700 text-white text-[9.5px] font-extrabold cursor-pointer">Setujui Keluar</button>` : ''}
                        </div>
                        <div class="bg-white p-2 rounded-lg border ${boxBdr} col-span-2 sm:col-span-1">
                            <span class="text-slate-400 block text-[9px] uppercase font-bold">Status / Terakhir Scan</span>
                            <strong class="font-mono text-rose-700 block truncate">${escGateScan(d?.status || brCode || 'REJECTED')}</strong>
                            <span class="text-[9.5px] font-mono text-slate-500">${escGateScan(d?.scanned_at || '-')}</span>
                        </div>
                    </div>`;
            }

            if (recentWrap && recentList) {
                recentWrap.classList.remove('hidden');
                const rowEl = document.createElement('div');
                rowEl.className = 'flex items-center justify-between gap-2 px-2 py-1 rounded-lg bg-white border ' + (d?.success ? 'border-emerald-200 text-emerald-900' : 'border-rose-200 text-rose-900');
                const okBadge = isOutDir ? 'KELUAR (SELESAI)' : 'MASUK (TERKUNCI)';
                rowEl.innerHTML = `<span class="font-mono font-bold truncate">${escGateScan(timeNow)} &bull; ${escGateScan(d?.pre_gate_code || scannedCode)} (${escGateScan(d?.container_number || '-')})</span><span class="font-extrabold shrink-0">${d?.success ? okBadge : escGateScan(d?.blocked_reason || 'DITOLAK')}</span>`;
                recentList.prepend(rowEl);
                while (recentList.children.length > 8) recentList.removeChild(recentList.lastChild);
            }
        };

        async function syncGateCountsAndListsWithoutKillingCam() {
            if (typeof refreshGateLanesLive === 'function') refreshGateLanesLive();
            try {
                const res = await fetch(window.location.href, { credentials: 'same-origin' });
                if (!res.ok) return;
                const html = await res.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                ['gateScanReadyCnt', 'gateScanReadyOutCnt', 'gateScanLockedCnt'].forEach(id => {
                    const nEl = doc.getElementById(id);
                    const cEl = document.getElementById(id);
                    if (nEl && cEl) cEl.textContent = nEl.textContent;
                });
                ['gateBarcodeDatalist', 'gateBarcodeOutDatalist', 'sgiCtrList'].forEach(id => {
                    const newDl = doc.getElementById(id);
                    const curDl = document.getElementById(id);
                    if (newDl && curDl) curDl.innerHTML = newDl.innerHTML;
                });
            } catch (e) {}
        }

        window.processGateBarcodeScan = async function(rawCode, sourceKind = 'CAMERA') {
            const code = String(rawCode || '').trim().toUpperCase();
            if (!code || gateScanInFlight) return;
            const scanMode = document.getElementById('gateScanModeInput')?.value || 'IN';
            const now = Date.now();
            if (sourceKind === 'CAMERA' && code === gateLastScanText && (now - gateLastScanTs) < 3500) {
                return;
            }
            gateLastScanText = code;
            gateLastScanTs = now;
            gateScanInFlight = true;

            const laneVal = document.getElementById('gateScanLane')?.value || 'AUTO';
            const lane = (laneVal === 'AUTO') ? '' : laneVal;
            const btn = document.getElementById('btnGateBarcodeSubmit');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Memindai...';
            }

            try {
                const res = await fetch('api/dryport_action.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'gate_barcode_scan',
                        barcode: code,
                        gate_lane: lane,
                        scan_mode: scanMode,
                        scan_source: sourceKind
                    })
                });
                const data = await res.json();
                playGateScanTone(Boolean(data && data.success));
                window.renderGateBarcodeResult(data, code);
                if (data && data.success) {
                    const inp = document.getElementById('gateBarcodeManualInput');
                    if (inp) inp.value = '';
                    if (window.cidpNotifyTwinSync) {
                        window.cidpNotifyTwinSync(data.direction === 'OUT' ? 'gate_out_scan' : 'gate_in_scan');
                    }
                    // Sinkronisasi Odoo dijalankan asinkron non-blocking setelah palang terbuka & tagihan lokal tercatat
                    if (data.odoo_sync_queued) {
                        fetch('api/odoo_client.php?action=sync_invoices', { credentials: 'same-origin' }).catch(() => {});
                    }
                    const toastTitle = data.direction === 'OUT' ? 'Palang Gate-Out Terbuka (Rp 0)' : 'Palang Terbuka & Billing Tercatat';
                    if (data.direction === 'OUT') {
                        if (typeof window.applyGateTruckReleasedInPlace === 'function') {
                            window.applyGateTruckReleasedInPlace(data, data.truck_plate || '', data.container_number || '', data.gate_lane || '');
                        }
                    } else if (typeof window.prependGateLogInboundRow === 'function') {
                        window.prependGateLogInboundRow(data);
                    }
                    if (window.cidpToast) window.cidpToast(toastTitle, data.message, 'success');
                    if (typeof window.syncGateSnapshotQuietly === 'function') {
                        window.syncGateSnapshotQuietly();
                    } else {
                        await syncGateCountsAndListsWithoutKillingCam();
                    }
                } else {
                    const errTitle = (data?.blocked_reason === 'PROCESS_NOT_COMPLETED' || data?.blocked_reason === 'NOT_GATED_IN_YET')
                        ? 'Proses Belum Selesai'
                        : ((data?.blocked_reason === 'BILLING_AND_APPROVAL_REQUIRED' || data?.blocked_reason === 'BILLING_UNPAID')
                            ? 'Tagihan Belum Lunas / Ditahan'
                            : (data?.blocked_reason === 'APPROVAL_REQUIRED'
                                ? 'Belum Disetujui Keluar'
                                : 'Barcode Terkunci / Ditolak'));
                    if (window.cidpToast) window.cidpToast(errTitle, data?.message || 'Gagal memproses barcode.', 'error');
                }
            } catch (err) {
                playGateScanTone(false);
                window.renderGateBarcodeResult({ success: false, direction: scanMode, message: err.message || 'Gagal menghubungi server Gate.' }, code);
            } finally {
                gateScanInFlight = false;
                if (btn) {
                    btn.disabled = false;
                    const curM = document.getElementById('gateScanModeInput')?.value || 'IN';
                    btn.textContent = curM === 'OUT' ? 'Scan Keluar' : 'Scan Masuk';
                }
            }
        };

        window.quickScanGateInCode = function(code) {
            if (!code) return;
            window.setGateScanMode('IN', 'AUTO');
            const inp = document.getElementById('gateBarcodeManualInput');
            if (inp) inp.value = code;
            window.processGateBarcodeScan(code, 'AUTO_PICKUP_FIFO');
        };

        window.quickScanGateOutCode = function(code) {
            if (!code) return;
            window.setGateScanMode('OUT', 'AUTO');
            const inp = document.getElementById('gateBarcodeManualInput');
            if (inp) inp.value = code;
            window.processGateBarcodeScan(code, 'BARCODE_OUT');
        };

        window.submitManualGateBarcode = function(ev) {
            ev.preventDefault();
            ev.stopPropagation();
            if (gateScanInFlight) return;
            const inp = document.getElementById('gateBarcodeManualInput');
            const val = (inp?.value || '').trim();
            if (!val) {
                if (window.cidpToast) window.cidpToast('Kode Kosong', 'Masukkan atau scan kode tiket Pre-Gate (PG-...).', 'warning');
                return;
            }
            window.processGateBarcodeScan(val, 'MANUAL');
        };

        window.startGateBarcodeCamera = function() {
            if (typeof Html5Qrcode === 'undefined') {
                setGateCamDiag('Library kamera html5-qrcode gagal dimuat.', true);
                return;
            }
            if (!window.isSecureContext && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
                setGateCamDiag('Browser mewajibkan HTTPS untuk kamera. Gunakan tombol "Foto" atau input kode.', true);
                if (window.cidpToast) cidpToast('Kamera Membutuhkan HTTPS', 'Gunakan koneksi HTTPS atau uji lewat tombol Foto / Scan Masuk.', 'warning');
                return;
            }
            if (!gateQrScannerInstance) {
                const fmts = (typeof Html5QrcodeSupportedFormats !== 'undefined') ? [
                    Html5QrcodeSupportedFormats.QR_CODE,
                    Html5QrcodeSupportedFormats.CODE_128,
                    Html5QrcodeSupportedFormats.CODE_39,
                    Html5QrcodeSupportedFormats.EAN_13
                ] : undefined;
                gateQrScannerInstance = new Html5Qrcode('gateQrReader', fmts ? { formatsToSupport: fmts, verbose: false } : undefined);
            }
            const facing = document.getElementById('gateCamFacing')?.value === 'user' ? 'user' : 'environment';
            setGateCamDiag('Mengaktifkan kamera Gate...', false);
            gateQrScannerInstance.start(
                { facingMode: facing },
                { fps: 12, qrbox: { width: 220, height: 150 } },
                (decodedText) => { window.processGateBarcodeScan(decodedText, 'CAMERA'); },
                () => {}
            ).then(() => {
                gateCamRunning = true;
                document.getElementById('gateCamStandby')?.classList.add('hidden');
                document.getElementById('btnGateCamStart')?.classList.add('hidden');
                document.getElementById('btnGateCamStop')?.classList.remove('hidden');
            }).catch((err) => {
                setGateCamDiag('Kamera tidak tersedia: ' + (err?.message || err), true);
            });
        };

        window.stopGateBarcodeCamera = function() {
            if (gateQrScannerInstance && gateCamRunning) {
                gateQrScannerInstance.stop().then(() => {
                    gateCamRunning = false;
                    document.getElementById('gateCamStandby')?.classList.remove('hidden');
                    document.getElementById('btnGateCamStart')?.classList.remove('hidden');
                    document.getElementById('btnGateCamStop')?.classList.add('hidden');
                }).catch(() => {});
            }
        };

        window.handleGateBarcodeFile = async function(inputEl) {
            const file = inputEl?.files?.[0];
            if (!file) return;
            if (typeof Html5Qrcode === 'undefined') return;
            if (!gateQrScannerInstance) {
                gateQrScannerInstance = new Html5Qrcode('gateQrReader');
            }
            try {
                if (gateCamRunning) await gateQrScannerInstance.stop();
                gateCamRunning = false;
                document.getElementById('gateCamStandby')?.classList.remove('hidden');
                document.getElementById('btnGateCamStart')?.classList.remove('hidden');
                document.getElementById('btnGateCamStop')?.classList.add('hidden');
                const decoded = await gateQrScannerInstance.scanFile(file, false);
                await window.processGateBarcodeScan(decoded, 'UPLOAD');
            } catch (err) {
                window.renderGateBarcodeResult({ success: false, message: 'Barcode/QR pada foto tidak terbaca. Pastikan gambar tiket cukup jelas.' }, file.name);
            } finally {
                inputEl.value = '';
            }
        };

        window.cidpOnSoftRefresh = function() {
            if (window.__cidpLastGateScanResult && typeof window.renderGateBarcodeResult === 'function') {
                window.renderGateBarcodeResult(window.__cidpLastGateScanResult.data, window.__cidpLastGateScanResult.code);
            }
            if (typeof window.applyGateUrlDeepLinks === 'function') {
                window.applyGateUrlDeepLinks(true);
            }
            gateQrScannerInstance = null;
            gateCamRunning = false;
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
                        <h3 class="text-sm font-extrabold text-slate-900">Plaza Gate 10 Lajur</h3>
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
                    $isWaitOut = (!$isOpen && strtoupper((string)($lst['status'] ?? '')) === 'WAITING');
                    $plateTxt = !empty($lst['truck_plate']) ? $lst['truck_plate'] : ($isIn ? 'Siaga ANPR' : 'Siaga SPPB');
                    $ctrTxt = !empty($lst['container_number']) ? $lst['container_number'] : ($isWaitOut ? 'CHASSIS KOSONG' : 'Menunggu Truk');
                    $wtKg = (float)($lst['weight_kg'] ?? 0);
                    $wtTxt = !empty($meta['has_weighbridge']) ? ($wtKg > 0 ? number_format($wtKg, 0, ',', '.') . ' kg' : '0 kg (Zeroed)') : 'Auto Bypass';
                    $borderCls = $isOpen
                        ? 'border-emerald-400 bg-gradient-to-b from-emerald-50/70 to-white ring-1 ring-emerald-200'
                        : ($isWaitOut
                            ? 'border-amber-400 bg-gradient-to-b from-amber-50/70 to-white ring-1 ring-amber-200'
                            : ($isIn ? 'border-sky-200/90 bg-gradient-to-b from-sky-50/40 to-white hover:border-sky-400' : 'border-orange-200/90 bg-gradient-to-b from-orange-50/40 to-white hover:border-orange-400'));
                    $badgeCls = $isOpen
                        ? 'bg-emerald-100 text-emerald-800 border-emerald-300'
                        : ($isWaitOut
                            ? 'bg-amber-100 text-amber-800 border-amber-300'
                            : ($isIn ? 'bg-sky-100 text-sky-800 border-sky-200' : 'bg-orange-100 text-orange-800 border-orange-200'));
                    $dotCls = $isOpen ? 'bg-emerald-500 animate-ping' : ($isWaitOut ? 'bg-amber-500 animate-pulse' : ($isIn ? 'bg-sky-500' : 'bg-orange-500'));
                    $statusTxt = $isOpen ? 'OPEN' : ($isWaitOut ? 'TUNGGU OUT' : 'STANDBY');
                ?>
                <div data-gate-lane-card="<?= htmlspecialchars($code) ?>" data-lane-dir="<?= htmlspecialchars($meta['direction']) ?>" class="rounded-xl p-3.5 border-2 <?= $borderCls ?> shadow-2xs transition-all flex flex-col justify-between space-y-2.5">
                    <div>
                        <div class="flex items-center justify-between gap-1 pb-2 border-b border-slate-100">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span data-lane-dot class="w-2 h-2 rounded-full <?= $dotCls ?> shrink-0"></span>
                                <span class="font-mono font-black text-xs text-slate-900"><?= htmlspecialchars($code) ?></span>
                            </div>
                            <span data-lane-status class="px-2 py-0.5 rounded-full text-[9.5px] font-mono font-extrabold border <?= $badgeCls ?>">
                                <?= $statusTxt ?>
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

        <!-- Log Aktivitas Transaksi Gerbang Real-Time (Live dari MySQL • Filter Proses IN/OUT & Zero-Refresh) -->
        <?php
        $glog_counts = [
            'ALL'          => 0,
            'need_approve' => 0,
            'ready_out'    => 0,
            'in_process'   => 0,
            'hold_lock'    => 0,
            'done_out'     => 0,
        ];
        $prepared_gate_rows = [];
        foreach ($gate_trucks as $idx => $t) {
            $isOut = !empty($t['gate_out_time']) || ($t['status'] ?? '') === 'gate_out';
            $destTxtRow = (string)($t['destination'] ?? '');
            $isWaitOutRow = !$isOut && (($t['status'] ?? '') === 'at_gate') && (
                stripos($destTxtRow, 'Gate-Out') !== false
                || stripos($destTxtRow, 'Siap Out') !== false
                || stripos($destTxtRow, 'Selesai') !== false
                || !empty($t['gate_out_lane'])
            );
            $cRef = strtoupper(trim((string)($t['container_number'] ?? '')));
            $isLclPuRowLog = (($t['mission_type'] ?? '') === 'lcl_pickup');
            $isPuRowLog    = (($t['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclPuRowLog;
            $outModeRow    = $isPuRowLog ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
            $outCtrRow     = $isPuRowLog ? $cRef : '';

            $evRow = [
                'allowed'           => false,
                'can_approve'       => false,
                'billing_paid'      => true,
                'unpaid_amount'     => 0,
                'gate_out_approved' => ((int)($t['gate_out_approved'] ?? 0) === 1),
                'customs_ok'        => true,
                'ops_ready'         => false,
                'primary_container' => $cRef,
                'reasons'           => [],
            ];
            if (!$isOut && in_array($t['status'] ?? '', ['in_yard', 'loading', 'at_gate'], true)) {
                $evRow = cidp_evaluate_gate_out_clearance($pdo, [
                    'truck_id'         => (int)($t['id'] ?? 0),
                    'truck_plate'      => (string)($t['license_plate'] ?? ''),
                    'container_number' => $cRef,
                    'exit_mode'        => $outModeRow,
                    'check_approval'   => true,
                ]);
            }

            if ($isOut) {
                $rowStage = 'done_out';
            } elseif (!empty($evRow['allowed'])) {
                $rowStage = 'ready_out';
            } elseif (!empty($evRow['can_approve']) && empty($evRow['gate_out_approved'])) {
                $rowStage = 'need_approve';
            } elseif ($isWaitOutRow || (($t['status'] ?? '') === 'at_gate' && empty($evRow['ops_ready']) === false)) {
                $rowStage = 'hold_lock';
            } elseif (!$isOut && ($t['status'] ?? '') === 'at_gate' && empty($evRow['billing_paid'])) {
                $rowStage = 'hold_lock';
            } else {
                $rowStage = 'in_process';
            }

            $rowDir = ($isOut || $isWaitOutRow || in_array($rowStage, ['need_approve', 'ready_out', 'hold_lock'], true)) ? 'OUT' : 'IN';
            $rowJob = (($t['job_type'] ?? 'drop_off') === 'pick_up') ? 'pick_up' : 'drop_off';
            $timeRaw = !empty($t['gate_out_time']) ? $t['gate_out_time'] : (!empty($t['gate_in_time']) ? $t['gate_in_time'] : ($t['created_at'] ?? ''));
            $timeTs  = !empty($timeRaw) ? (int)strtotime((string)$timeRaw) : 0;
            $inTs    = !empty($t['gate_in_time']) ? (int)strtotime((string)$t['gate_in_time']) : $timeTs;

            $fallbackIn  = 'IN-0' . (($idx % 6) + 1);
            $fallbackOut = $isLclPuRowLog ? 'OUT-02' : ($isPuRowLog ? 'OUT-01' : 'OUT-03');
            $lane = ($rowDir === 'OUT')
                ? (!empty($t['gate_out_lane']) ? cidp_normalize_gate_lane($t['gate_out_lane'], 'OUT') : $fallbackOut)
                : (!empty($t['gate_lane']) ? cidp_normalize_gate_lane($t['gate_lane'], 'IN') : $fallbackIn);

            $glog_counts['ALL']++;
            $glog_counts[$rowStage] = ($glog_counts[$rowStage] ?? 0) + 1;

            $prepared_gate_rows[] = [
                'raw'        => $t,
                'ev'         => $evRow,
                'is_out'     => $isOut,
                'is_wait_out'=> $isWaitOutRow,
                'is_pu_box'  => $isPuRowLog,
                'out_ctr'    => $outCtrRow,
                'out_mode'   => $outModeRow,
                'stage'      => $rowStage,
                'dir'        => $rowDir,
                'job'        => $rowJob,
                'lane'       => $lane,
                'time_raw'   => $timeRaw,
                'time_ts'    => $timeTs,
                'in_ts'      => $inTs,
            ];
        }
        ?>
        <div id="gateLogRealtimeCard" class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm space-y-3.5">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 border-b border-gray-100 pb-3">
                <div>
                    <h3 class="text-sm font-extrabold text-gray-900 flex items-center">
                        <i class="fa-solid fa-clock-rotate-left text-[#0170b9] mr-2"></i>
                        Log Aktivitas &amp; Kontrol Cepat Gerbang (Zero-Refresh)
                    </h3>
                    <p class="text-[11px] text-gray-500 mt-0.5">Filter berdasarkan proses IN/OUT atau urutan terbaru — klik <strong>Setujui Keluar</strong>, <strong>Rilis Out</strong>, atau <strong>Scan Out</strong> langsung tanpa reload halaman.</p>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 rounded-lg text-xs font-bold border border-emerald-200" id="gateLogCountBadge">
                        <i class="fa-solid fa-filter mr-1"></i> <span id="gateLogVisibleNum"><?= count($prepared_gate_rows) ?></span> / <span id="gateLogTotalNum"><?= count($prepared_gate_rows) ?></span> Data
                    </span>
                    <button type="button" onclick="syncGateSnapshotQuietly(true)" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-xs font-bold transition cursor-pointer inline-flex items-center gap-1" title="Sinkronkan counter & antrean tanpa refresh layar">
                        <i class="fa-solid fa-rotate-right text-[11px]"></i><span>Sync Cepat</span>
                    </button>
                </div>
            </div>

            <!-- BARIS 1: FILTER PILLS PROSES (1-KLIK INSTAN) -->
            <div class="flex flex-wrap items-center gap-1.5 bg-slate-50 p-2 rounded-xl border border-slate-200/80 text-[11px]">
                <button type="button" onclick="setGateLogStageFilter('ALL')" data-glog-pill="ALL" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-[#004b87] text-white border-[#004b87]">
                    <span>Semua</span>
                    <span data-glog-cnt="ALL" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-white/20 text-white"><?= (int)$glog_counts['ALL'] ?></span>
                </button>
                <button type="button" onclick="setGateLogStageFilter('need_approve')" data-glog-pill="need_approve" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-white text-indigo-800 border-indigo-200 hover:bg-indigo-50">
                    <i class="fa-solid fa-stamp text-[10px]"></i><span>Perlu Setujui</span>
                    <span data-glog-cnt="need_approve" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-indigo-100 text-indigo-900"><?= (int)$glog_counts['need_approve'] ?></span>
                </button>
                <button type="button" onclick="setGateLogStageFilter('ready_out')" data-glog-pill="ready_out" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-white text-emerald-800 border-emerald-200 hover:bg-emerald-50">
                    <i class="fa-solid fa-door-open text-[10px]"></i><span>Siap Rilis / Scan Out</span>
                    <span data-glog-cnt="ready_out" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-emerald-100 text-emerald-900"><?= (int)$glog_counts['ready_out'] ?></span>
                </button>
                <button type="button" onclick="setGateLogStageFilter('in_process')" data-glog-pill="in_process" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-white text-sky-800 border-sky-200 hover:bg-sky-50">
                    <i class="fa-solid fa-gears text-[10px]"></i><span>Proses Yard (IN)</span>
                    <span data-glog-cnt="in_process" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-sky-100 text-sky-900"><?= (int)$glog_counts['in_process'] ?></span>
                </button>
                <button type="button" onclick="setGateLogStageFilter('hold_lock')" data-glog-pill="hold_lock" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-white text-rose-800 border-rose-200 hover:bg-rose-50">
                    <i class="fa-solid fa-lock text-[10px]"></i><span>Tertahan Billing / Lock</span>
                    <span data-glog-cnt="hold_lock" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-rose-100 text-rose-900"><?= (int)$glog_counts['hold_lock'] ?></span>
                </button>
                <button type="button" onclick="setGateLogStageFilter('done_out')" data-glog-pill="done_out" class="glog-stage-pill px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer inline-flex items-center gap-1.5 bg-white text-slate-700 border-slate-200 hover:bg-slate-100">
                    <i class="fa-solid fa-check text-[10px]"></i><span>Selesai Out</span>
                    <span data-glog-cnt="done_out" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono bg-slate-100 text-slate-700"><?= (int)$glog_counts['done_out'] ?></span>
                </button>
            </div>

            <!-- BARIS 2: PENCARIAN CEPAT + FILTER IN/OUT/MISI + URUTAN TERBARU/FIFO + LIMIT -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-2 text-xs">
                <div class="lg:col-span-4 relative">
                    <i class="fa-solid fa-magnifying-glass text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 text-[11px]"></i>
                    <input type="text" id="gateLogSearchInput" oninput="applyGateLogFilters()" placeholder="Cari plat truk, kontainer, PG-..., lajur..." class="w-full pl-8 pr-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 font-semibold text-slate-800 focus:bg-white focus:border-[#0170b9] focus:outline-none">
                </div>
                <div class="lg:col-span-3">
                    <select id="gateLogDirSelect" onchange="applyGateLogFilters()" class="w-full px-2.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 font-bold text-slate-700 focus:bg-white focus:border-[#0170b9] focus:outline-none">
                        <option value="ALL">Arah &amp; Misi: Semua (IN &amp; OUT)</option>
                        <option value="IN">Hanya Gate-In (Masuk / Di Yard)</option>
                        <option value="OUT">Hanya Gate-Out (Antre &amp; Keluar)</option>
                        <option value="JOB_PICKUP">Misi Pick-Up (Jemput Kontainer)</option>
                        <option value="JOB_DROPOFF">Misi Drop-Off (Antar Kontainer)</option>
                    </select>
                </div>
                <div class="lg:col-span-3">
                    <select id="gateLogSortSelect" onchange="applyGateLogFilters()" class="w-full px-2.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 font-bold text-slate-700 focus:bg-white focus:border-[#0170b9] focus:outline-none">
                        <option value="newest" selected>Urutan: Terbaru (Waktu Terkini)</option>
                        <option value="action_first">Urutan: Perlu Setujui &amp; Rilis di Atas</option>
                        <option value="oldest">Urutan: Terlama Masuk (FIFO)</option>
                    </select>
                </div>
                <div class="lg:col-span-2">
                    <select id="gateLogLimitSelect" onchange="applyGateLogFilters()" class="w-full px-2.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 font-bold text-slate-700 focus:bg-white focus:border-[#0170b9] focus:outline-none">
                        <option value="15" selected>Tampil: 15</option>
                        <option value="30">Tampil: 30</option>
                        <option value="50">Tampil: 50</option>
                        <option value="all">Tampil: Semua</option>
                    </select>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border border-slate-200/80">
                <table class="w-full text-left text-xs" id="gateLogTable">
                    <thead>
                        <tr class="bg-slate-50 text-gray-500 uppercase tracking-wider font-semibold border-b border-gray-200">
                            <th class="py-2.5 px-2.5 text-center w-9">No</th>
                            <th class="py-2.5 px-3">Waktu</th>
                            <th class="py-2.5 px-3">Lane</th>
                            <th class="py-2.5 px-3">Plat Nomor</th>
                            <th class="py-2.5 px-3">Misi</th>
                            <th class="py-2.5 px-3">Kontainer / Tiket</th>
                            <th class="py-2.5 px-3">Status Proses</th>
                            <th class="py-2.5 px-3 text-right">Aksi Cepat &amp; Dokumen</th>
                        </tr>
                    </thead>
                    <tbody id="gate-log-tbody" class="divide-y divide-gray-100 text-gray-700">
                        <tr id="gateLogEmptyFilterRow" class="<?= empty($prepared_gate_rows) ? '' : 'hidden ' ?>bg-slate-50/50">
                            <td colspan="8" class="text-center py-7 text-slate-500 font-semibold">
                                <i class="fa-solid fa-filter-circle-xmark text-xl mb-1.5 text-slate-300 block"></i>
                                Tidak ada data aktivitas gerbang pada filter ini.
                            </td>
                        </tr>
                        <?php foreach ($prepared_gate_rows as $idx => $item):
                            $t          = $item['raw'];
                            $evRow      = $item['ev'];
                            $isOut      = $item['is_out'];
                            $rowStage   = $item['stage'];
                            $rowDir     = $item['dir'];
                            $rowJob     = $item['job'];
                            $lane       = $item['lane'];
                            $time       = $item['time_raw'];
                            $outCtrRow  = $item['out_ctr'];
                            $outModeRow = $item['out_mode'];
                            $plateUpper = strtoupper(trim((string)($t['license_plate'] ?? '')));
                            $cRef       = strtoupper(trim((string)($t['container_number'] ?? '')));
                            $pgCodeRow  = strtoupper(trim((string)($t['pre_gate_code'] ?? '')));
                            $scanToken  = $pgCodeRow !== '' ? $pgCodeRow : ($outCtrRow !== '' ? $outCtrRow : $plateUpper);
                            $laneClass  = ($rowDir === 'OUT') ? 'bg-orange-50 text-orange-700 border border-orange-200' : 'bg-blue-50 text-blue-700 border border-blue-200';
                            $mType      = $t['mission_type'] ?? '';
                            if ($mType === 'drop_export') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200 inline-flex items-center"><i class="fa-solid fa-arrow-down-to-bracket mr-1 text-blue-600"></i>Drop Ekspor</span>';
                            } elseif ($mType === 'pick_import') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-200 inline-flex items-center"><i class="fa-solid fa-arrow-up-from-bracket mr-1 text-amber-600"></i>Jemput Impor</span>';
                            } elseif ($mType === 'pick_export') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-indigo-100 text-indigo-900 border border-indigo-200 inline-flex items-center"><i class="fa-solid fa-truck-ramp-box mr-1 text-indigo-600"></i>Jemput Ekspor</span>';
                            } elseif ($mType === 'empty_return') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-100 text-slate-800 border border-slate-300 inline-flex items-center"><i class="fa-solid fa-rotate-left mr-1 text-slate-600"></i>Empty Return</span>';
                            } elseif ($mType === 'empty_release') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-cyan-100 text-cyan-900 border border-cyan-200 inline-flex items-center"><i class="fa-solid fa-box-open mr-1 text-cyan-600"></i>Jemput Empty</span>';
                            } elseif ($mType === 'lcl_pickup') {
                                $jobBadge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-teal-100 text-teal-900 border border-teal-200 inline-flex items-center"><i class="fa-solid fa-boxes-packing mr-1 text-teal-600"></i>Jemput LCL</span>';
                            } else {
                                $jobBadge = ($rowJob === 'pick_up')
                                    ? '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200"><i class="fa-solid fa-arrow-up-from-bracket mr-1"></i>Pick-Up</span>'
                                    : '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200"><i class="fa-solid fa-arrow-down-to-bracket mr-1"></i>Drop-Off</span>';
                            }

                            $billRefRow = (string)($evRow['primary_container'] ?: ($cRef ?: $plateUpper));
                            $cStatRow   = $cRef !== '' ? ($ctr_customs_map[$cRef] ?? (!empty($evRow['customs_ok']) ? 'SPPB_CLEARED' : 'PENDING')) : 'EMPTY';
                            $bStatRow   = !empty($evRow['billing_paid']) ? 'PAID' : 'PENDING';
                            $rowQrJson  = htmlspecialchars(json_encode([
                                'pre_gate_code'    => $pgCodeRow,
                                'license_plate'    => $t['license_plate'] ?? '',
                                'container_number' => $t['container_number'] ?? $t['do_number'] ?? 'CHASSIS KOSONG',
                                'driver_name'      => $t['driver_name'] ?? '',
                                'company'          => $t['company'] ?? '',
                                'gate_lane'        => $lane,
                                'gate_out_lane'    => $t['gate_out_lane'] ?? ($rowDir === 'OUT' ? $lane : ''),
                                'status'           => $t['status'] ?? '',
                                'gate_out_time'    => $t['gate_out_time'] ?? '',
                                'destination'      => $t['destination'] ?? ($isOut ? 'Selesai Gate-Out Terminal CIDP' : ''),
                                'stage'            => $isOut ? 'gate_out' : ($rowDir === 'OUT' ? 'waiting_out' : 'in'),
                            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                        ?>
                        <tr class="glog-item-row hover:bg-slate-50/80 transition-colors"
                            data-truck-id="<?= (int)($t['id'] ?? 0) ?>"
                            data-plate="<?= htmlspecialchars($plateUpper) ?>"
                            data-ctr="<?= htmlspecialchars($cRef) ?>"
                            data-out-ctr="<?= htmlspecialchars($outCtrRow) ?>"
                            data-out-mode="<?= htmlspecialchars($outModeRow) ?>"
                            data-out-lane="<?= htmlspecialchars($rowDir === 'OUT' ? $lane : (!empty($t['gate_out_lane']) ? $t['gate_out_lane'] : 'OUT-03')) ?>"
                            data-scan-code="<?= htmlspecialchars($scanToken) ?>"
                            data-gate-stage="<?= htmlspecialchars($rowStage) ?>"
                            data-gate-dir="<?= htmlspecialchars($rowDir) ?>"
                            data-gate-job="<?= htmlspecialchars($rowJob) ?>"
                            data-gate-ts="<?= (int)$item['time_ts'] ?>"
                            data-gate-in-ts="<?= (int)$item['in_ts'] ?>">
                            <td class="py-2.5 px-2.5 text-center font-mono text-gray-400" data-row-num><?= $idx + 1 ?></td>
                            <td class="py-2.5 px-3 font-mono text-gray-500 whitespace-nowrap" data-glog-time><?= !empty($time) ? date('d/m H:i:s', strtotime((string)$time)) . ' WIB' : '-' ?></td>
                            <td class="py-2.5 px-3"><span data-glog-lane class="px-2 py-0.5 rounded text-[11px] font-bold <?= $laneClass ?>"><?= htmlspecialchars($lane) ?></span></td>
                            <td class="py-2.5 px-3">
                                <div class="font-mono font-extrabold text-gray-900"><?= htmlspecialchars($t['license_plate']) ?></div>
                                <div class="text-[10.5px] text-gray-400 truncate max-w-[150px]"><?= htmlspecialchars($t['driver_name'] ?? 'Pengemudi CIDP') ?></div>
                            </td>
                            <td class="py-2.5 px-3 whitespace-nowrap"><?= $jobBadge ?></td>
                            <td class="py-2.5 px-3 font-mono">
                                <div class="flex items-center gap-1 flex-wrap">
                                    <?php if ($cRef !== ''): ?>
                                        <span class="font-bold text-indigo-700"><?= htmlspecialchars($cRef) ?></span>
                                    <?php else: ?>
                                        <span class="text-slate-500 italic font-sans text-[11px]">Chassis Kosong</span>
                                    <?php endif; ?>
                                    <?php if ($pgCodeRow !== ''): ?>
                                        <span class="px-1.5 py-0.2 rounded bg-slate-100 text-slate-700 border border-slate-200 text-[9.5px] font-bold"><?= htmlspecialchars($pgCodeRow) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($t['destination']) || !empty($t['target_block'])): ?>
                                    <span data-glog-dest class="text-[10px] font-sans text-gray-500 flex items-center mt-0.5 truncate max-w-[230px]">
                                        <i class="fa-solid fa-location-dot mr-1 text-rose-500"></i><?= htmlspecialchars($t['destination'] ?: ('Blok ' . $t['target_block'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="py-2.5 px-3 whitespace-nowrap" data-glog-status>
                                <?php if ($rowStage === 'done_out'): ?>
                                    <span class="px-2 py-0.5 bg-slate-100 text-slate-700 rounded-full text-[10px] font-bold inline-flex items-center"><i class="fa-solid fa-check mr-1 text-slate-500"></i>SELESAI GATE-OUT</span>
                                <?php elseif ($rowStage === 'ready_out'): ?>
                                    <span class="px-2 py-0.5 bg-emerald-600 text-white rounded-full text-[10px] font-extrabold inline-flex items-center shadow-2xs"><i class="fa-solid fa-door-open mr-1"></i>SIAP RILIS / SCAN OUT</span>
                                <?php elseif ($rowStage === 'need_approve'): ?>
                                    <span class="px-2 py-0.5 bg-indigo-100 text-indigo-900 border border-indigo-300 rounded-full text-[10px] font-extrabold inline-flex items-center"><i class="fa-solid fa-stamp mr-1 text-indigo-600"></i>PERLU SETUJUI OUT</span>
                                <?php elseif ($rowStage === 'hold_lock'): ?>
                                    <span class="px-2 py-0.5 bg-rose-100 text-rose-800 border border-rose-300 rounded-full text-[10px] font-extrabold inline-flex items-center"><i class="fa-solid fa-lock mr-1"></i><?= empty($evRow['billing_paid']) ? ('TAGIHAN Rp ' . number_format((float)$evRow['unpaid_amount'], 0, ',', '.')) : 'TERTAHAN SYARAT' ?></span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 bg-sky-100 text-sky-900 border border-sky-200 rounded-full text-[10px] font-bold inline-flex items-center"><i class="fa-solid fa-gears mr-1 text-sky-600"></i>PROSES YARD (IN)</span>
                                <?php endif; ?>
                            </td>
                            <td class="py-2.5 px-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center justify-end gap-1 flex-wrap">
                                    <span data-glog-dyn-actions class="inline-flex items-center gap-1">
                                        <?php if ($rowStage === 'need_approve'): ?>
                                            <button type="button" onclick="approveGateOutTruck('<?= htmlspecialchars($plateUpper, ENT_QUOTES) ?>', '<?= htmlspecialchars($billRefRow, ENT_QUOTES) ?>', this, <?= (int)($t['id'] ?? 0) ?>)" class="px-2.5 py-1 bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold rounded-lg text-[10.5px] transition cursor-pointer shadow-2xs" title="Klik 1x untuk langsung Setujui Keluar (tanpa refresh)">
                                                <i class="fa-solid fa-stamp mr-1"></i>Setujui Keluar
                                            </button>
                                        <?php elseif ($rowStage === 'ready_out'): ?>
                                            <button type="button" onclick="submitSmartGateOut('<?= htmlspecialchars($outCtrRow, ENT_QUOTES) ?>', '<?= htmlspecialchars($plateUpper, ENT_QUOTES) ?>', this, '<?= htmlspecialchars($lane, ENT_QUOTES) ?>', '<?= htmlspecialchars($outModeRow, ENT_QUOTES) ?>')" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold rounded-lg text-[10.5px] transition cursor-pointer shadow-2xs" title="Klik 1x untuk langsung Rilis Keluar (tanpa refresh)">
                                                <i class="fa-solid fa-door-open mr-1"></i>Rilis Out
                                            </button>
                                            <button type="button" onclick="quickScanGateOutCode('<?= htmlspecialchars($scanToken, ENT_QUOTES) ?>')" class="px-2 py-1 bg-teal-50 hover:bg-teal-100 text-teal-800 border border-teal-300 font-extrabold rounded-lg text-[10.5px] transition cursor-pointer" title="Scan Barcode Gate-Out langsung">
                                                <i class="fa-solid fa-barcode mr-0.5"></i>Scan Out
                                            </button>
                                        <?php elseif ($rowStage === 'hold_lock'): ?>
                                            <?php if (empty($evRow['billing_paid'])): ?>
                                                <a href="dashboard.php?page=billing&amp;search=<?= urlencode($billRefRow) ?>" class="px-2 py-1 bg-rose-600 hover:bg-rose-700 text-white font-extrabold rounded-lg text-[10.5px] transition">
                                                    <i class="fa-solid fa-receipt mr-0.5"></i>Bayar &rarr;
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" onclick="checkDualClearanceLock('<?= htmlspecialchars($billRefRow ?: 'CHASSIS', ENT_QUOTES) ?>', '<?= htmlspecialchars($plateUpper, ENT_QUOTES) ?>', '<?= htmlspecialchars($cStatRow, ENT_QUOTES) ?>', '<?= htmlspecialchars($bStatRow, ENT_QUOTES) ?>', '<?= htmlspecialchars(implode(' • ', $evRow['reasons'] ?? []), ENT_QUOTES) ?>')" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-800 font-bold rounded-lg text-[10.5px] transition border border-amber-300 cursor-pointer" title="<?= htmlspecialchars(implode(' | ', $evRow['reasons'] ?? ['Terkunci']), ENT_QUOTES) ?>">
                                                <i class="fa-solid fa-lock mr-0.5"></i>Detail
                                            </button>
                                        <?php elseif ($rowStage === 'in_process'): ?>
                                            <?php if (strtoupper((string)($t['target_block'] ?? '')) === 'CFS'): ?>
                                                <a href="dashboard.php?page=cfs" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 font-bold rounded-lg text-[10.5px]">CFS &rarr;</a>
                                            <?php else: ?>
                                                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2 py-1 bg-sky-50 hover:bg-sky-100 text-sky-900 border border-sky-200 font-bold rounded-lg text-[10.5px]"><?= $rowJob === 'pick_up' ? 'Lift-On' : 'Lift-Off' ?> &rarr;</a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </span>

                                    <button type="button" onclick='viewGatePassDetail(<?= $rowQrJson ?>)' class="px-2 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold rounded-lg text-[10.5px] transition cursor-pointer" title="Label QR & Barcode Gate Pass">
                                        <i class="fa-solid fa-qrcode"></i>
                                    </button>
                                    <a href="document.php?type=gate_pass&plate=<?= urlencode((string)($t['license_plate'] ?? '')) ?>&container=<?= urlencode((string)($t['container_number'] ?? $t['do_number'] ?? '')) ?>" target="_blank" class="px-1.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-lg text-[10px] transition" title="Cetak Surat Jalan Resmi (A4)">
                                        SJ
                                    </a>
                                    <button type="button" onclick="openEdifactModal({ code: '<?= htmlspecialchars($t['container_number'] ?? $t['do_number'] ?? 'CIDP-GATE', ENT_QUOTES) ?>', plate: '<?= htmlspecialchars($t['license_plate'] ?? '-', ENT_QUOTES) ?>', seal: '<?= htmlspecialchars($t['rfid_tag'] ?? 'SL-CIDP', ENT_QUOTES) ?>', grossKg: <?= (int)($t['weight_gross'] ?? 28400) ?> })" class="px-1.5 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 font-bold rounded-lg text-[10.5px] transition cursor-pointer" title="Lihat EDI CODECO">
                                        <i class="fa-solid fa-file-code"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <script>
        (function() {
            let activeGateLogStage = 'ALL';
            const stagePriorityMap = { need_approve: 1, ready_out: 2, hold_lock: 3, in_process: 4, done_out: 5 };

            function escJsAttr(s) {
                return String(s ?? '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            }

            window.setGateLogStageFilter = function(stage) {
                activeGateLogStage = stage || 'ALL';
                document.querySelectorAll('.glog-stage-pill').forEach(btn => {
                    const isAct = (btn.dataset.glogPill === activeGateLogStage);
                    btn.classList.toggle('bg-[#004b87]', isAct);
                    btn.classList.toggle('text-white', isAct);
                    btn.classList.toggle('border-[#004b87]', isAct);
                    btn.classList.toggle('shadow-2xs', isAct);
                    btn.classList.toggle('bg-white', !isAct);
                    if (!isAct) {
                        btn.classList.remove('text-white');
                    }
                });
                window.applyGateLogFilters();
            };

            window.applyGateLogFilters = function() {
                const tbody = document.getElementById('gate-log-tbody');
                if (!tbody) return;
                const q      = String(document.getElementById('gateLogSearchInput')?.value || '').trim().toLowerCase();
                const dirVal = String(document.getElementById('gateLogDirSelect')?.value || 'ALL');
                const sortBy = String(document.getElementById('gateLogSortSelect')?.value || 'newest');
                const limRaw = String(document.getElementById('gateLogLimitSelect')?.value || '15');
                const limit  = (limRaw === 'all') ? 99999 : (parseInt(limRaw, 10) || 15);

                const rows = Array.from(tbody.querySelectorAll('tr.glog-item-row'));
                const stageCounts = { ALL: 0, need_approve: 0, ready_out: 0, in_process: 0, hold_lock: 0, done_out: 0 };

                // Hitung badge per kategori (mengikuti filter arah/pencarian agar akurat)
                rows.forEach(tr => {
                    const st = tr.dataset.gateStage || 'in_process';
                    const dr = tr.dataset.gateDir || 'IN';
                    const jb = tr.dataset.gateJob || 'drop_off';
                    const dirOk = (dirVal === 'ALL')
                        || (dirVal === 'IN' && dr === 'IN')
                        || (dirVal === 'OUT' && dr === 'OUT')
                        || (dirVal === 'JOB_PICKUP' && jb === 'pick_up')
                        || (dirVal === 'JOB_DROPOFF' && jb === 'drop_off');
                    const txtOk = !q || (tr.textContent || '').toLowerCase().includes(q) || String(tr.dataset.scanCode || '').toLowerCase().includes(q);
                    tr._baseMatch = (dirOk && txtOk);
                    if (tr._baseMatch) {
                        stageCounts.ALL++;
                        if (stageCounts[st] !== undefined) stageCounts[st]++;
                    }
                });

                Object.keys(stageCounts).forEach(k => {
                    const el = document.querySelector(`[data-glog-cnt="${k}"]`);
                    if (el) el.textContent = String(stageCounts[k]);
                });

                rows.sort((a, b) => {
                    const tsA = parseInt(a.dataset.gateTs || '0', 10);
                    const tsB = parseInt(b.dataset.gateTs || '0', 10);
                    const inA = parseInt(a.dataset.gateInTs || '0', 10);
                    const inB = parseInt(b.dataset.gateInTs || '0', 10);
                    if (sortBy === 'action_first') {
                        const pA = stagePriorityMap[a.dataset.gateStage] || 9;
                        const pB = stagePriorityMap[b.dataset.gateStage] || 9;
                        if (pA !== pB) return pA - pB;
                        return tsB - tsA;
                    }
                    if (sortBy === 'oldest') {
                        return (inA || tsA) - (inB || tsB);
                    }
                    return tsB - tsA;
                });

                let visibleIdx = 0;
                let matchedTotal = 0;
                rows.forEach(tr => {
                    tbody.appendChild(tr);
                    const st = tr.dataset.gateStage || 'in_process';
                    const stageOk = (activeGateLogStage === 'ALL' || st === activeGateLogStage);
                    if (tr._baseMatch && stageOk) {
                        matchedTotal++;
                        if (visibleIdx < limit) {
                            visibleIdx++;
                            tr.classList.remove('hidden');
                            const numCell = tr.querySelector('[data-row-num]');
                            if (numCell) numCell.textContent = String(visibleIdx);
                        } else {
                            tr.classList.add('hidden');
                        }
                    } else {
                        tr.classList.add('hidden');
                    }
                });

                const emptyRow = document.getElementById('gateLogEmptyFilterRow');
                if (emptyRow) emptyRow.classList.toggle('hidden', visibleIdx > 0);
                const visEl = document.getElementById('gateLogVisibleNum');
                const totEl = document.getElementById('gateLogTotalNum');
                if (visEl) visEl.textContent = String(visibleIdx);
                if (totEl) totEl.textContent = String(matchedTotal);
            };

            // Update DOM di tempat saat truk DISETUJUI KELUAR (tanpa refresh halaman!)
            window.applyGateTruckApprovedInPlace = function(data, fallbackPlate, fallbackCtr) {
                const plate = String(data?.license_plate || fallbackPlate || '').trim().toUpperCase();
                if (!plate) return;
                const outLane = String(data?.gate_out_lane || '').trim().toUpperCase();

                // 1. Update baris di Log Transaksi Gerbang Real-Time
                document.querySelectorAll(`#gate-log-tbody tr.glog-item-row`).forEach(tr => {
                    if ((tr.dataset.plate || '').toUpperCase() !== plate || tr.dataset.gateStage === 'done_out') return;
                    const useLane = outLane || tr.dataset.outLane || 'OUT-03';
                    const outCtr  = tr.dataset.outCtr || '';
                    const outMode = tr.dataset.outMode || (outCtr ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS');
                    const scanTok = tr.dataset.scanCode || outCtr || plate;
                    tr.dataset.gateStage = 'ready_out';
                    tr.dataset.gateDir   = 'OUT';
                    tr.dataset.outLane   = useLane;
                    tr.dataset.gateTs    = String(Math.floor(Date.now() / 1000));

                    const laneEl = tr.querySelector('[data-glog-lane]');
                    if (laneEl) {
                        laneEl.textContent = useLane;
                        laneEl.className = 'px-2 py-0.5 rounded text-[11px] font-bold bg-orange-50 text-orange-700 border border-orange-200';
                    }
                    const stEl = tr.querySelector('[data-glog-status]');
                    if (stEl) {
                        stEl.innerHTML = '<span class="px-2 py-0.5 bg-emerald-600 text-white rounded-full text-[10px] font-extrabold inline-flex items-center shadow-2xs"><i class="fa-solid fa-door-open mr-1"></i>SIAP RILIS / SCAN OUT</span>';
                    }
                    const actEl = tr.querySelector('[data-glog-dyn-actions]');
                    if (actEl) {
                        actEl.innerHTML =
                            `<button type="button" onclick="submitSmartGateOut('${escJsAttr(outCtr)}', '${escJsAttr(plate)}', this, '${escJsAttr(useLane)}', '${escJsAttr(outMode)}')" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold rounded-lg text-[10.5px] transition cursor-pointer shadow-2xs" title="Klik 1x untuk langsung Rilis Keluar (tanpa refresh)"><i class="fa-solid fa-door-open mr-1"></i>Rilis Out</button>` +
                            `<button type="button" onclick="quickScanGateOutCode('${escJsAttr(scanTok)}')" class="px-2 py-1 bg-teal-50 hover:bg-teal-100 text-teal-800 border border-teal-300 font-extrabold rounded-lg text-[10.5px] transition cursor-pointer" title="Scan Barcode Gate-Out langsung"><i class="fa-solid fa-barcode mr-0.5"></i>Scan Out</button>`;
                    }
                });

                // 2. Update baris di tabel Plaza Outbound (Mode Manual) jika ada
                document.querySelectorAll(`#waitingGateOutTbody tr[data-wout-plate]`).forEach(tr => {
                    if ((tr.dataset.woutPlate || '').toUpperCase() !== plate) return;
                    tr.className = 'bg-emerald-50/40 hover:bg-emerald-50/80';
                    const apprSpan = tr.querySelector('[data-wout-appr-badge]');
                    if (apprSpan) {
                        apprSpan.innerHTML = '<span class="px-1.5 py-0.5 rounded bg-emerald-600 text-white font-extrabold text-[9.5px]"><i class="fa-solid fa-stamp mr-0.5"></i>Disetujui Keluar &check;</span>';
                    }
                    const btnAppr = tr.querySelector('[data-btn-approve]');
                    if (btnAppr) btnAppr.remove();
                    const btnRel = tr.querySelector('[data-btn-release]');
                    if (btnRel) {
                        btnRel.className = 'px-2.5 py-1 rounded-lg font-extrabold text-[10px] cursor-pointer bg-emerald-600 hover:bg-emerald-700 text-white shadow-2xs';
                        btnRel.innerHTML = '<i class="fa-solid fa-door-open mr-1"></i>Rilis Keluar';
                    }
                });

                // 3. Update badge pada Antrean Siap Scan Gate-Out di bawah kamera
                document.querySelectorAll(`#gateScanOutQuickList [data-qout-plate]`).forEach(row => {
                    if ((row.dataset.qoutPlate || '').toUpperCase() !== plate) return;
                    const b = row.querySelector('[data-qout-badge]');
                    if (b) {
                        b.className = 'ml-1 px-1 py-0.2 rounded text-[9px] font-bold bg-emerald-100 text-emerald-800';
                        b.textContent = 'SIAP OUT';
                    }
                });

                window.applyGateLogFilters();
            };

            // Update DOM di tempat saat truk RILIS / SCAN KELUAR (tanpa refresh halaman!)
            window.applyGateTruckReleasedInPlace = function(data, fallbackPlate, fallbackCtr, fallbackLane) {
                const plate = String(data?.truck_plate || fallbackPlate || '').trim().toUpperCase();
                const lane  = String(data?.gate_lane || fallbackLane || 'OUT-03').trim().toUpperCase();
                const nowD  = new Date();
                const pad2  = n => String(n).padStart(2, '0');
                const timeFmt = `${pad2(nowD.getDate())}/${pad2(nowD.getMonth() + 1)} ${pad2(nowD.getHours())}:${pad2(nowD.getMinutes())}:${pad2(nowD.getSeconds())} WIB`;

                document.querySelectorAll(`#gate-log-tbody tr.glog-item-row`).forEach(tr => {
                    if (!plate || (tr.dataset.plate || '').toUpperCase() !== plate || tr.dataset.gateStage === 'done_out') return;
                    tr.dataset.gateStage = 'done_out';
                    tr.dataset.gateDir   = 'OUT';
                    tr.dataset.gateTs    = String(Math.floor(Date.now() / 1000));
                    const tmEl = tr.querySelector('[data-glog-time]');
                    if (tmEl) tmEl.textContent = timeFmt;
                    const lnEl = tr.querySelector('[data-glog-lane]');
                    if (lnEl) {
                        lnEl.textContent = lane;
                        lnEl.className = 'px-2 py-0.5 rounded text-[11px] font-bold bg-orange-50 text-orange-700 border border-orange-200';
                    }
                    const dstEl = tr.querySelector('[data-glog-dest]');
                    if (dstEl) dstEl.innerHTML = `<i class="fa-solid fa-location-dot mr-1 text-emerald-600"></i>Keluar ${escJsAttr(lane)} (Selesai Gate-Out)`;
                    const stEl = tr.querySelector('[data-glog-status]');
                    if (stEl) stEl.innerHTML = '<span class="px-2 py-0.5 bg-slate-100 text-slate-700 rounded-full text-[10px] font-bold inline-flex items-center"><i class="fa-solid fa-check mr-1 text-slate-500"></i>SELESAI GATE-OUT</span>';
                    const actEl = tr.querySelector('[data-glog-dyn-actions]');
                    if (actEl) actEl.innerHTML = '';
                });

                // Hapus dari antrean tunggu Plaza Outbound & Quick Scan Gate-Out
                document.querySelectorAll(`#waitingGateOutTbody tr[data-wout-plate]`).forEach(tr => {
                    if (plate && (tr.dataset.woutPlate || '').toUpperCase() === plate) tr.remove();
                });
                const wTbody = document.getElementById('waitingGateOutTbody');
                if (wTbody && wTbody.querySelectorAll('tr[data-wout-plate]').length === 0 && !wTbody.querySelector('[data-wout-empty]')) {
                    wTbody.innerHTML = '<tr data-wout-empty="1"><td colspan="3" class="py-4 px-3 text-center text-slate-500"><div class="font-bold text-slate-700">Belum ada armada siap Gate-Out.</div></td></tr>';
                }

                document.querySelectorAll(`#gateScanOutQuickList [data-qout-plate]`).forEach(el => {
                    if (plate && (el.dataset.qoutPlate || '').toUpperCase() === plate) el.remove();
                });
                const qList = document.getElementById('gateScanOutQuickList');
                const qRem  = qList ? qList.querySelectorAll('[data-qout-plate]').length : 0;
                const qCnt1 = document.getElementById('gateScanOutQuickCnt');
                const qCnt2 = document.getElementById('gateScanReadyOutCnt');
                const qWrap = document.getElementById('gateScanOutQuickPanel');
                if (qCnt1) qCnt1.textContent = String(qRem);
                if (qCnt2) qCnt2.textContent = String(qRem);
                if (qWrap && qRem === 0) qWrap.classList.add('hidden');

                window.applyGateLogFilters();
            };

            // Tambahkan baris baru ke Log Transaksi saat Scan Gate-In sukses (tanpa refresh halaman!)
            window.prependGateLogInboundRow = function(data) {
                const tbody = document.getElementById('gate-log-tbody');
                if (!tbody || !data) return;
                const plate = String(data.truck_plate || '').trim().toUpperCase();
                const ctr   = String(data.container_number || '').trim().toUpperCase();
                const lane  = String(data.gate_lane || 'IN-01').trim().toUpperCase();
                const pg    = String(data.pre_gate_code || '').trim().toUpperCase();
                const isPu  = (String(data.job_type || '').toLowerCase() === 'pick_up');
                const slot  = String(data.target_slot || 'Lapangan Yard');
                const nowTs = Math.floor(Date.now() / 1000);
                const nowD  = new Date();
                const pad2  = n => String(n).padStart(2, '0');
                const timeFmt = `${pad2(nowD.getDate())}/${pad2(nowD.getMonth() + 1)} ${pad2(nowD.getHours())}:${pad2(nowD.getMinutes())}:${pad2(nowD.getSeconds())} WIB`;

                // Hapus duplikat lama bila plat sama
                tbody.querySelectorAll('tr.glog-item-row').forEach(old => {
                    if ((old.dataset.plate || '').toUpperCase() === plate && old.dataset.gateStage !== 'done_out') old.remove();
                });

                const tr = document.createElement('tr');
                tr.className = 'glog-item-row hover:bg-slate-50/80 transition-colors bg-sky-50/30';
                tr.dataset.truckId   = '0';
                tr.dataset.plate     = plate;
                tr.dataset.ctr       = ctr;
                tr.dataset.outCtr    = isPu ? ctr : '';
                tr.dataset.outMode   = isPu ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS';
                tr.dataset.outLane   = isPu ? 'OUT-01' : 'OUT-03';
                tr.dataset.scanCode  = pg || ctr || plate;
                tr.dataset.gateStage = 'in_process';
                tr.dataset.gateDir   = 'IN';
                tr.dataset.gateJob   = isPu ? 'pick_up' : 'drop_off';
                tr.dataset.gateTs    = String(nowTs);
                tr.dataset.gateInTs  = String(nowTs);

                const isCfsSlot = /rampa|cfs/i.test(slot);
                const badgeHtml = isPu
                    ? '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-200 inline-flex items-center"><i class="fa-solid fa-truck-ramp-box mr-1 text-amber-600"></i>Pick-Up Jemput</span>'
                    : '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200 inline-flex items-center"><i class="fa-solid fa-arrow-down-to-bracket mr-1 text-blue-600"></i>Drop-Off Masuk</span>';

                tr.innerHTML = `
                    <td class="py-2.5 px-2.5 text-center font-mono text-gray-400" data-row-num>1</td>
                    <td class="py-2.5 px-3 font-mono text-gray-500 whitespace-nowrap" data-glog-time>${escJsAttr(timeFmt)}</td>
                    <td class="py-2.5 px-3"><span data-glog-lane class="px-2 py-0.5 rounded text-[11px] font-bold bg-blue-50 text-blue-700 border border-blue-200">${escJsAttr(lane)}</span></td>
                    <td class="py-2.5 px-3"><div class="font-mono font-extrabold text-gray-900">${escJsAttr(plate)}</div><div class="text-[10.5px] text-gray-400">Armada Aktif</div></td>
                    <td class="py-2.5 px-3 whitespace-nowrap">${badgeHtml}</td>
                    <td class="py-2.5 px-3 font-mono">
                        <div class="flex items-center gap-1 flex-wrap">
                            <span class="font-bold text-indigo-700">${escJsAttr(ctr || 'CHASSIS')}</span>
                            ${pg ? `<span class="px-1.5 py-0.2 rounded bg-slate-100 text-slate-700 border border-slate-200 text-[9.5px] font-bold">${escJsAttr(pg)}</span>` : ''}
                        </div>
                        <span data-glog-dest class="text-[10px] font-sans text-gray-500 flex items-center mt-0.5"><i class="fa-solid fa-location-dot mr-1 text-rose-500"></i>${escJsAttr((isPu ? 'Jemput ' : 'Menuju ') + slot)}</span>
                    </td>
                    <td class="py-2.5 px-3 whitespace-nowrap" data-glog-status>
                        <span class="px-2 py-0.5 bg-sky-100 text-sky-900 border border-sky-200 rounded-full text-[10px] font-bold inline-flex items-center"><i class="fa-solid fa-gears mr-1 text-sky-600"></i>PROSES YARD (IN)</span>
                    </td>
                    <td class="py-2.5 px-3 text-right whitespace-nowrap">
                        <div class="inline-flex items-center justify-end gap-1 flex-wrap">
                            <span data-glog-dyn-actions class="inline-flex items-center gap-1">
                                ${isCfsSlot
                                    ? '<a href="dashboard.php?page=cfs" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 font-bold rounded-lg text-[10.5px]">CFS &rarr;</a>'
                                    : `<a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2 py-1 bg-sky-50 hover:bg-sky-100 text-sky-900 border border-sky-200 font-bold rounded-lg text-[10.5px]">${isPu ? 'Lift-On' : 'Lift-Off'} &rarr;</a>`}
                            </span>
                            <a href="document.php?type=gate_pass&plate=${encodeURIComponent(plate)}&container=${encodeURIComponent(ctr)}" target="_blank" class="px-1.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-lg text-[10px] transition">SJ</a>
                        </div>
                    </td>`;
                tbody.prepend(tr);
                if (pg) {
                    document.querySelectorAll(`#gateAutoPickupList [data-apu-code="${pg}"]`).forEach(el => el.remove());
                }
                window.applyGateLogFilters();
            };

            // Sinkronkan counter & panel Auto-Jemput FIFO via JSON ringan (< 25ms, tanpa reload DOM utama)
            window.syncGateSnapshotQuietly = async function(showToast) {
                try {
                    const res = await fetch('api/dryport_action.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'gate_live_snapshot' })
                    });
                    const d = await res.json();
                    if (!d || !d.success) return;
                    const inEl = document.getElementById('gateScanReadyCnt');
                    const lkEl = document.getElementById('gateScanLockedCnt');
                    if (inEl && d.ready_in_count !== undefined) inEl.textContent = String(d.ready_in_count);
                    if (lkEl && d.locked_count !== undefined) lkEl.textContent = String(d.locked_count);

                    const apPanel = document.getElementById('gateAutoPickupQuickPanel');
                    const apList  = document.getElementById('gateAutoPickupList');
                    const apCnt   = document.getElementById('gateAutoPickupCnt');
                    const items   = Array.isArray(d.auto_pickup_tickets) ? d.auto_pickup_tickets : [];
                    if (apCnt) apCnt.textContent = String(items.length);
                    if (apPanel) apPanel.classList.toggle('hidden', items.length === 0);
                    if (apList) {
                        apList.innerHTML = items.map(apu => {
                            const isEmp = String(apu.load_status || 'FULL').toUpperCase() === 'EMPTY';
                            const cType = String(apu.cargo_type || (isEmp ? 'EMPTY' : 'DRY')).toUpperCase();
                            const cCls  = isEmp
                                ? 'bg-slate-100 text-slate-800 border border-slate-200'
                                : (cType === 'REEFER'
                                    ? 'bg-cyan-100 text-cyan-900 border border-cyan-300'
                                    : (cType === 'DG' ? 'bg-rose-100 text-rose-800 border border-rose-200' : 'bg-amber-100 text-amber-900 border border-amber-200'));
                            const cLbl  = isEmp ? 'EMPTY' : (cType === 'REEFER' ? 'FULL REEFER' : (cType === 'DG' ? 'FULL DG' : 'FULL DRY'));
                            return `<div class="flex items-center justify-between gap-1.5 bg-white px-2 py-1 rounded-lg border border-indigo-200/80 text-[10.5px]" data-apu-code="${escJsAttr(apu.pre_gate_code)}">
                                <div class="min-w-0 truncate">
                                    <span class="font-mono font-extrabold text-slate-900">${escJsAttr(apu.pre_gate_code)}</span>
                                    <span class="font-mono font-bold text-indigo-700"> &bull; ${escJsAttr(apu.container_number)}</span>
                                    <span class="ml-1 px-1 py-0.2 rounded text-[9px] font-extrabold ${cCls}">${cLbl}</span>
                                    <span class="text-[9.5px] text-slate-500"> &bull; ${escJsAttr(apu.slot_code)} (${escJsAttr(apu.dwell_label)})</span>
                                </div>
                                <button type="button" onclick="quickScanGateInCode('${escJsAttr(apu.pre_gate_code)}')" class="px-2 py-0.5 rounded-md bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold text-[10px] cursor-pointer shrink-0">
                                    <i class="fa-solid fa-barcode mr-0.5"></i>Scan Jemput
                                </button>
                            </div>`;
                        }).join('');
                    }
                    if (typeof refreshGateLanesLive === 'function') refreshGateLanesLive();
                    if (showToast && window.cidpToast) {
                        window.cidpToast('Data Gate Tersinkron', 'Counter & antrean diperbarui di tempat tanpa reload halaman.', 'info');
                    }
                } catch (e) {}
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', window.applyGateLogFilters);
            } else {
                setTimeout(window.applyGateLogFilters, 0);
            }
        })();
        </script>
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

<!-- JavaScript Interaktif Modul Gate -->
<script>
// Cetak Rekapitulasi Arus Gerbang Format Resmi A4 Berstempel Digital
function printGateRekap() {
    if (typeof CIDPPrint === 'undefined' || typeof CIDPPrint.printTableReport !== 'function') {
        window.open('document.php?type=gate_pass&autoprint=1', '_blank');
        return;
    }
    const headers = ['Waktu', 'Lajur', 'No. Polisi & Pengemudi', 'Misi Gerakan', 'Peti Kemas / Tujuan', 'Status Proses'];
    const rows = [];
    document.querySelectorAll('#gateLogTable tbody tr.glog-item-row').forEach(tr => {
        if (tr.classList.contains('hidden') || tr.style.display === 'none') return;
        const tds = tr.querySelectorAll('td');
        if (tds.length >= 7) {
            rows.push([
                tds[1].innerText.replace(/\s+/g, ' ').trim(),
                tds[2].innerText.replace(/\s+/g, ' ').trim(),
                tds[3].innerText.replace(/\s+/g, ' ').trim(),
                tds[4].innerText.replace(/\s+/g, ' ').trim(),
                tds[5].innerText.replace(/\s+/g, ' ').trim(),
                tds[6].innerText.replace(/\s+/g, ' ').trim()
            ]);
        }
    });
    if (rows.length === 0) {
        if (window.cidpToast) window.cidpToast('Data Kosong', 'Belum ada log transaksi gerbang untuk dicetak.', 'warning');
        return;
    }
    CIDPPrint.printTableReport(
        'LAPORAN REKAPITULASI ARUS GERBANG & TIMBANGAN SOLAS VGM',
        headers,
        rows.slice(0, 40),
        {
            category: 'GATE-TMS',
            stats: [
                { label: 'Transaksi Dicetak', value: rows.length + ' Unit' },
                { label: 'Lajur Aktif', value: '6 IN / 4 OUT' },
                { label: 'Status Kalibrasi VGM', value: '100% METROLOGI' }
            ]
        }
    );
}

function switchGateTab() {}

function printGateQrLabelData(payload) {
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printGateQrLabel === 'function') {
        CIDPPrint.printGateQrLabel(payload || {});
        return;
    }
    const p = encodeURIComponent(payload?.license_plate || '');
    const c = encodeURIComponent(payload?.container_number || '');
    window.open(`document.php?type=gate_pass&format=label&plate=${p}&container=${c}&autoprint=1`, '_blank');
}

function printLastGateScanQrLabel() {
    printGateQrLabelData(window.__lastGateScanQrPayload || {});
}

function viewGatePassDetail(plateOrPayload, contOrDo, driver) {
    if (plateOrPayload && typeof plateOrPayload === 'object') {
        printGateQrLabelData(plateOrPayload);
        return;
    }
    printGateQrLabelData({
        license_plate: plateOrPayload || '',
        container_number: contOrDo || '',
        driver_name: driver || ''
    });
}

function checkDualClearanceLock(cRef, plate, cStat, bStat, customReason) {
    if (customReason) {
        if (window.cidpToast) {
            cidpToast('Interlock Gate-Out Aktif (' + plate + ')', customReason, 'warning');
        }
        return;
    }
    const isCustomsCleared = (cStat === 'SPPB_CLEARED' || cStat === 'EMPTY');
    const isBillingPaid = (bStat === 'PAID');
    let detail = `Armada ${plate} (${cRef}): Bea Cukai=${cStat} • Billing=${bStat}. `;
    if (!isCustomsCleared && !isBillingPaid) {
        detail += 'Palang keluar terkunci karena SPPB & pelunasan faktur belum selesai.';
    } else if (!isCustomsCleared) {
        detail += 'Palang keluar terkunci: selesaikan SPPB di menu Bea Cukai.';
    } else if (!isBillingPaid) {
        detail += 'Palang keluar terkunci: selesaikan pembayaran di menu Tagihan & Bayar.';
    } else {
        detail += 'Palang keluar menunggu persetujuan Gate-Out (Setujui Keluar).';
    }
    if (window.cidpToast) {
        cidpToast('Dual-Clearance Interlock Gate-Out', detail, 'warning');
    }
}

// ===========================================================================
// UN/EDIFACT CODECO ENGINE JAVASCRIPT
// ===========================================================================
let currentEdifactPayload = "";
window.__lastEdifactPreset = null;

function generateEdifactCodecoString(preset) {
    const s = preset || window.__lastEdifactPreset || { code: 'MSKU7829104', plate: 'B9481UIX', grossKg: 28400, owner: 'MSK', sizeType: '45G1', seal: 'SL-CIDP-01', receiver: 'SHIPPING_LINE' };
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
    const preset = customPreset || { code: 'MSKU7829104', plate: 'B9481UIX', grossKg: 28400, seal: 'SL-CIDP-01', receiver: 'SHIPPING_LINE' };
    window.__lastEdifactPreset = preset;
    currentEdifactPayload = generateEdifactCodecoString(preset);

    const rawPre = document.getElementById('edifact-raw-text');
    const recvTag = document.getElementById('edi-receiver-tag');
    if (rawPre) rawPre.textContent = currentEdifactPayload;
    if (recvTag) recvTag.textContent = preset?.receiver || 'SHIPPING_LINE';

    const modal = document.getElementById('edifactModal');
    if (modal) modal.classList.remove('hidden');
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
    const code = window.__lastEdifactPreset?.code || 'CIDP';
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

// Universal Inter-Module Deep-Linking Initializer (Gate Modul)
window.applyGateUrlDeepLinks = function(isSoft) {
    const urlParams = new URLSearchParams(window.location.search);
    const modeParam = urlParams.get('mode');
    const codeParam = (urlParams.get('code') || '').toUpperCase().trim();
    const laneParam = (urlParams.get('lane') || '').toUpperCase().trim();

    if (modeParam === 'scan_out' || (codeParam && laneParam.startsWith('OUT-'))) {
        switchGateTab('tab-simulasi');
        if (typeof window.setGateScanMode === 'function') window.setGateScanMode('OUT', laneParam || 'AUTO');
        const mInp = document.getElementById('gateBarcodeManualInput');
        const scanBox = document.getElementById('gateBarcodeScannerPanel');
        if (mInp && codeParam) mInp.value = codeParam;
        if (!isSoft && scanBox) {
            scanBox.classList.add('ring-2', 'ring-emerald-500');
            scanBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (!isSoft && window.cidpToast) {
            cidpToast('Siap Scan Gate-Out (Keluar)', `Kode ${codeParam || 'tiket'} siap dipindai lewat Kamera Gate-Out (${laneParam || 'AUTO'}).`, 'info');
        }
        return;
    }
    if (codeParam) {
        switchGateTab('tab-simulasi');
        if (typeof window.setGateScanMode === 'function') window.setGateScanMode('IN', laneParam || 'IN-01');
        const mInp = document.getElementById('gateBarcodeManualInput');
        const lSel = document.getElementById('gateScanLane');
        const scanBox = document.getElementById('gateBarcodeScannerPanel');
        if (mInp) mInp.value = codeParam;
        if (lSel && laneParam) lSel.value = laneParam;
        if (!isSoft && scanBox) {
            scanBox.classList.add('ring-2', 'ring-[#0170b9]');
            scanBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (!isSoft && window.cidpToast) {
            cidpToast('Siap Pindai Tiket Gate Pass', `Kode ${codeParam} dari Pre-Advice siap dipindai lewat Kamera Gate atau klik Scan Masuk.`, 'info');
        }
        return;
    }
    if (isSoft) return;

    if (modeParam === 'pickup_in' || (modeParam === 'trigger_in' && (urlParams.get('flow') || '').toUpperCase() === 'PICKUP_CHASSIS')) {
        if (typeof window.toggleGateFallbackPanel === 'function') window.toggleGateFallbackPanel(true);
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
        if (typeof window.toggleGateFallbackPanel === 'function') window.toggleGateFallbackPanel(true);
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
    } else if (modeParam === 'trigger_out' || urlParams.get('focus') === 'out' || urlParams.get('manual') === '1') {
        if (typeof window.toggleGateFallbackPanel === 'function') window.toggleGateFallbackPanel(true);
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
    }
};
document.addEventListener('DOMContentLoaded', () => window.applyGateUrlDeepLinks(false));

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
            const isWaitOut = (!isOpen && String(st.status || '').toUpperCase() === 'WAITING');
            const isIn = (st.direction === 'IN');
            const statusEl = card.querySelector('[data-lane-status]');
            const plateEl = card.querySelector('[data-lane-plate]');
            const ctrEl = card.querySelector('[data-lane-ctr]');
            const wtEl = card.querySelector('[data-lane-weight]');
            const dotEl = card.querySelector('[data-lane-dot]');
            if (statusEl) {
                statusEl.textContent = isOpen ? 'OPEN' : (isWaitOut ? 'TUNGGU OUT' : 'STANDBY');
                statusEl.className = `px-2 py-0.5 rounded-full text-[9.5px] font-mono font-extrabold border ${isOpen ? 'bg-emerald-100 text-emerald-800 border-emerald-300' : (isWaitOut ? 'bg-amber-100 text-amber-800 border-amber-300' : (isIn ? 'bg-sky-100 text-sky-800 border-sky-200' : 'bg-orange-100 text-orange-800 border-orange-200'))}`;
            }
            if (dotEl) dotEl.className = `w-2 h-2 rounded-full shrink-0 ${isOpen ? 'bg-emerald-500 animate-ping' : (isWaitOut ? 'bg-amber-500 animate-pulse' : (isIn ? 'bg-sky-500' : 'bg-orange-500'))}`;
            if (plateEl) plateEl.textContent = st.truck_plate || 'Standby';
            if (ctrEl) ctrEl.textContent = st.container_number || (isWaitOut ? 'CHASSIS KOSONG' : '-');
            if (wtEl && st.has_weighbridge) {
                const kg = parseFloat(st.weight_kg || 0);
                wtEl.textContent = kg > 0 ? `${Math.round(kg).toLocaleString('id-ID')} kg` : '0 kg (Zeroed)';
            }
        });
    } catch (e) {}
}


</script>
