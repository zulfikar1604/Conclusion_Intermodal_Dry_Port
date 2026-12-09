<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Unified REST Action Controller for 5 Operational Flows & Empty Container Management
 * File: api/dryport_action.php
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/dryport_flow_engine.php';
require_once __DIR__ . '/twin_state_helper.php';
require_once __DIR__ . '/odoo_sync_helper.php';

if (!empty($GLOBALS['__cidp_dryport_replay_input']) && is_array($GLOBALS['__cidp_dryport_replay_input'])) {
    $in = $GLOBALS['__cidp_dryport_replay_input'];
} else {
    $raw = file_get_contents('php://input');
    $in  = json_decode($raw, true);
    if (!is_array($in)) {
        $in = $_POST;
    }
}
$isDryportDirectHttp = (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'dryport_action.php') && empty($in['bcp_replay']);
if ($isDryportDirectHttp) {
    if (function_exists('cidp_current_role')) { cidp_current_role(); }
    if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Koneksi database tidak tersedia.']);
    if ($isDryportDirectHttp) exit;
    return;
}

ensure_integration_schema($pdo);
cidp_ensure_dryport_intermodal_schema($pdo);

$action = trim((string)($in['action'] ?? $_GET['action'] ?? ''));

// Cek status simulasi jaringan (ONLINE | SERVER_LAG | SERVER_OFFLINE)
$netSimMode = cidp_get_network_sim_mode($pdo);

$lagSuffix = '';
if ($netSimMode === 'SERVER_LAG' && empty($in['bcp_replay']) && !in_array($action, ['set_network_sim_mode', 'flush_offline_buffer', 'seed_5flows'], true)) {
    usleep(1500000); // Simulasi latensi server eksternal 1.500 ms
    $lagSuffix = ' [SIMULASI SERVER LAG 1.500ms: Sempat melambat, otomatis retry & berhasil]';
}

/**
 * Eksekusi Gate-In Truk Penjemput Kontainer di Lapangan (Chassis Kosong masuk Gate-In -> menuju Blok Yard -> terbitkan WO Lift-On).
 * Mendukung baik kontainer KOSONG (EMPTY) maupun BERISI (FULL: Impor/Ekspor) yang sudah berada di Yard,
 * baik dipicu melalui Scan Barcode Pre-Advice (PG-PU-...) maupun pemicu Gate-In Chassis Penjemput.
 */
function cidp_execute_pickup_chassis_gate_in_core(PDO $pdo, array $in, string $lagSuffix = ''): array {
    $cn         = strtoupper(trim((string)($in['container_number'] ?? '')));
    $plate      = strtoupper(trim((string)($in['truck_plate'] ?? '')));
    $drv        = trim((string)($in['driver_name'] ?? 'Sopir Ekspedisi Penjemput'));
    $reqInLane  = trim((string)($in['gate_lane'] ?? $in['lane_id'] ?? ''));
    $scanSource = strtoupper(trim((string)($in['scan_source'] ?? '')));
    $pa         = is_array($in['pre_gate_row'] ?? null) ? $in['pre_gate_row'] : null;

    if ($cn === '') {
        throw new Exception('Pilih kontainer di Yard yang akan dijemput oleh Truk Chassis Kosong.');
    }

    if (!$pa && !empty($in['pre_gate_id'])) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE id = ? LIMIT 1");
        $stPa->execute([(int)$in['pre_gate_id']]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif (!$pa && !empty($in['pre_gate_code'])) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(pre_gate_code) = ? ORDER BY id DESC LIMIT 1");
        $stPa->execute([strtoupper(trim((string)$in['pre_gate_code']))]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$pa) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(container_number) = ? AND job_type = 'pick_up' ORDER BY (status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0) DESC, id DESC LIMIT 1");
        $stPa->execute([$cn]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($plate === '') {
        $plate = !empty($pa['truck_plate']) ? strtoupper(trim((string)$pa['truck_plate'])) : sprintf('B %d BKS', rand(9501, 9989));
    }
    if (!empty($pa['driver_name']) && $drv === 'Sopir Ekspedisi Penjemput') {
        $drv = (string)$pa['driver_name'];
    }
    $comp = trim((string)($pa['company'] ?? 'PT Armada Penjemput Resmi'));

    $st = $pdo->prepare("SELECT * FROM containers WHERE UPPER(container_number) = ? AND status = 'in_yard' LIMIT 1");
    $st->execute([$cn]);
    $ctr = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ctr) {
        throw new Exception("Kontainer {$cn} belum berada di dalam Lapangan Yard (atau sudah sedang diangkut keluar).");
    }

    // Validasi syarat dokumen/kondisi sebelum Truk Penjemput masuk (tagihan tetap dapat dilunasi sebelum Setujui Gate-Out)
    $holdEval = cidp_recompute_container_holds($pdo, $cn);
    if ($ctr['load_status'] === 'FULL') {
        $nonBillHolds = array_values(array_diff($holdEval['holds'] ?? [], ['BILLING_UNPAID']));
        if (!empty($nonBillHolds) && ($ctr['flow_direction'] ?? 'IMPORT_FULL') === 'IMPORT_FULL') {
            throw new Exception("DITOLAK MASUK GATE PENJEMPUT: Dokumen kontainer {$cn} belum lengkap (" . implode(', ', $nonBillHolds) . ")! Selesaikan SPPB/D/O terlebih dahulu.");
        }
    } else {
        if (!in_array($ctr['lifecycle_state'], ['RESERVED', 'AVAILABLE'], true)) {
            throw new Exception("DITOLAK MASUK GATE PENJEMPUT: Kontainer kosong {$cn} masih dalam tahap {$ctr['lifecycle_state']}!");
        }
        if ($ctr['lifecycle_state'] === 'AVAILABLE') {
            $pdo->prepare("UPDATE containers SET lifecycle_state = 'RESERVED', flow_direction = CASE WHEN flow_direction = 'STREET_TURN' THEN 'STREET_TURN' ELSE 'EMPTY_RELEASE' END, departure_mode = 'TRUCK' WHERE id = ?")
                ->execute([(int)$ctr['id']]);
            $ctr['lifecycle_state'] = 'RESERVED';
        }
    }
    cidp_assert_no_unresolved_errors($pdo, $cn, 'GATE-IN CHASSIS PENJEMPUT', [
        'check_customs_hold'       => true,
        'check_customs_wo'         => true,
        'require_reefer_unplugged' => false,
    ]);

    $blkPick   = strtoupper(trim((string)($ctr['block'] ?: 'A')));
    $exactSlot = sprintf('%s-B%02d-R%02d-T%02d', $blkPick, (int)($ctr['bay'] ?: 1), (int)($ctr['row'] ?: 1), (int)($ctr['tier'] ?: 1));
    $isEmpPick = ($ctr['load_status'] === 'EMPTY');
    $flowPick  = strtoupper(trim((string)($ctr['flow_direction'] ?: ($isEmpPick ? 'EMPTY_RELEASE' : 'IMPORT_FULL'))));
    $boxTypeDesc = $isEmpPick
        ? "Empty {$ctr['shipping_line']} ({$ctr['size_type']})"
        : (($flowPick === 'EXPORT_FULL' ? 'Ekspor Isi' : 'Impor Isi') . " ({$ctr['size_type']})");

    $inLane = function_exists('cidp_pick_gate_lane')
        ? cidp_pick_gate_lane($pdo, 'IN', [
            'lane'       => $reqInLane,
            'cargo_type' => $isEmpPick ? 'empty' : ($ctr['cargo_type'] ?? 'dry'),
            'block'      => $blkPick,
            'job_type'   => 'pick_up',
        ])
        : ($reqInLane ?: 'IN-04');

    $eirNo = 'EIR-IN-' . date('His') . '-' . rand(10, 99);
    $pdo->prepare("INSERT INTO gate_eir
        (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, door_gasket_ok, classification_result, damage_notes, photo_evidence_code, estimated_repair_cost, liable_party, inspector_name)
        VALUES (?, ?, ?, 'IN', 'EMPTY', ?, ?, NULL, 12000, 'GOOD', 'CLEAN', 1, 'CLEAN_AVAILABLE', ?, ?, 0, 'NONE', 'Petugas Gate & Surveyor EIR')")
        ->execute([
            $eirNo, $cn, $plate, $flowPick, $ctr['shipping_line'] ?? 'Maersk Line',
            ($scanSource !== '' ? "Scan Barcode {$scanSource}: " : '') . "Chassis Kosong Penjemput masuk {$inLane} menuju {$exactSlot}.",
            'PHOTO-' . $eirNo . '.JPG',
        ]);

    $scannedNow = date('Y-m-d H:i:s');
    if ($pa) {
        $pdo->prepare("UPDATE preadvice SET truck_plate = ?, status = 'ARRIVED', arrived_at = NOW(), gate_scan_locked = 1, gate_in_scanned_at = COALESCE(gate_in_scanned_at, NOW()), action_recorded_at = NOW() WHERE id = ?")
            ->execute([$plate, (int)$pa['id']]);
    }

    $missionPick = $isEmpPick ? 'empty_release' : ($flowPick === 'EXPORT_FULL' ? 'pick_export' : 'pick_import');
    $destPick    = "Chassis Kosong -> {$exactSlot} | Ambil {$cn} ({$boxTypeDesc})";
    cidp_claim_or_upsert_gate_in_truck($pdo, [
        'license_plate'    => $plate,
        'driver_name'      => $drv,
        'company'          => $comp,
        'job_type'         => 'pick_up',
        'mission_type'     => $missionPick,
        'container_number' => $cn,
        'target_block'     => $blkPick,
        'destination'      => $destPick,
        'weight_gross'     => 12000,
        'weight_tare'      => 12000,
        'gate_lane'        => $inLane,
        'status'           => 'in_yard',
        'overwrite_meta'   => true,
    ]);

    $pdo->prepare("UPDATE containers SET departure_mode = 'TRUCK' WHERE id = ?")->execute([(int)$ctr['id']]);
    $pdo->prepare("UPDATE truck_appointments SET status = 'CHECKED_IN', truck_plate = ?, checked_in_at = NOW() WHERE UPPER(container_number) = ? AND status = 'BOOKED'")
        ->execute([$plate, $cn]);

    $gateInPuBill = cidp_charge_gate_in_auto_paid($pdo, $cn, [
        'truck_plate'    => $plate,
        'gate_lane'      => $inLane,
        'billable_party' => $ctr['consignee_shipper'] ?: ("{$comp} ({$plate})"),
        'skip_odoo_sync' => true,
    ]);

    $chkWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE UPPER(container_number) = ? AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
    $chkWo->execute([$cn]);
    $woNo = (string)($chkWo->fetchColumn() ?: '');
    if ($woNo === '') {
        $woNo = 'WO-PU-' . date('His') . '-' . rand(10, 99);
        $opRule = cidp_resolve_block_operator($pdo, $blkPick);
        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes)
            VALUES (?, ?, 'LOAD_YARD_TO_TRUCK', 'HIGH', ?, 'GATE_OUT', ?, ?, ?, ?, ?, 'QUEUED', ?)")
            ->execute([
                $woNo, $cn, $exactSlot,
                (int)($ctr['bay'] ?: 1), (int)($ctr['row'] ?: 1), (int)($ctr['tier'] ?: 1),
                $opRule['equipment_id'], $opRule['operator_name'],
                "Lift-On {$boxTypeDesc} {$cn} dari {$exactSlot} ke Chassis Kosong {$plate}",
            ]);
    }

    cidp_record_event($pdo, 'PICKUP_CHASSIS_GATE_IN', $cn, [
        'equipment_id'    => $inLane,
        'to_block'        => $blkPick,
        'flow_type'       => $flowPick,
        'actor_role'      => 'Petugas Gate',
        'billable_amount' => (float)$gateInPuBill['total_amount'],
        'notes'           => ($scanSource !== '' ? "[SCAN BARCODE {$scanSource} • " . ($pa['pre_gate_code'] ?? $cn) . "] " : '')
            . "Truk Penjemput {$plate} (Chassis Kosong) masuk {$inLane} menuju {$exactSlot} untuk jemput {$boxTypeDesc} {$cn}. EIR: {$eirNo} • Gate-In LUNAS: {$gateInPuBill['invoice_number']} • WO Lift-On: {$woNo}.",
    ]);

    cidp_invalidate_live_twin_cache();
    return [
        'success'            => true,
        'direction'          => 'IN',
        'job_type'           => 'pick_up',
        'eir_number'         => $eirNo,
        'gate_lane'          => $inLane,
        'target_slot'        => $exactSlot,
        'pickup_slot'        => $exactSlot,
        'wo_number'          => $woNo,
        'empty_grade'        => $ctr['empty_grade'] ?? 'NONE',
        'gate_in_invoice'    => $gateInPuBill['invoice_number'],
        'gate_in_fee_paid'   => (float)$gateInPuBill['total_amount'],
        'gate_in_odoo_sync'  => 'QUEUED_ASYNC',
        'odoo_sync_queued'   => true,
        'gate_scan_locked'   => 1,
        'pre_gate_code'      => $pa['pre_gate_code'] ?? null,
        'cycle_no'           => (int)($pa['cycle_no'] ?? 1),
        'scanned_at'         => $scannedNow,
        'truck_plate'        => $plate,
        'container_number'   => $cn,
        'message'            => "Truk Penjemput {$plate} (Chassis Kosong) masuk {$inLane} menuju {$exactSlot} untuk ambil {$cn} ({$boxTypeDesc})! Tagihan Gate-In LUNAS ({$gateInPuBill['invoice_number']}). Lanjutkan WO Lift-On ({$woNo}) di Alat Berat sebelum Gate-Out.{$lagSuffix}",
    ];
}

/**
 * Eksekusi inti Gate-In (ANPR + OCR + VGM + EIR + Work Order + Auto-Paid Billing Gate-In)
 * sekaligus mengunci tiket Pre-Advice pada siklus berjalan (anti-double-scan).
 */
function cidp_execute_gate_in_core(PDO $pdo, array $in, string $lagSuffix = ''): array {
    $cn     = strtoupper(trim($in['container_number'] ?? ''));
    $ocrCn  = strtoupper(trim($in['ocr_container_number'] ?? $cn));
    $plate  = strtoupper(trim($in['truck_plate'] ?? 'B 9101 UIX'));
    $flow   = strtoupper(trim($in['flow_direction'] ?? 'IMPORT_FULL'));
    $seal   = strtoupper(trim($in['seal_number'] ?? ''));
    $vgmKg  = (float)($in['vgm_weight_kg'] ?? 0);
    $mode   = strtoupper(trim($in['arrival_mode'] ?? 'TRUCK'));
    $struct = strtoupper(trim($in['structural_condition'] ?? 'GOOD'));
    $clean  = strtoupper(trim($in['cleanliness_condition'] ?? 'CLEAN'));
    $liable = strtoupper(trim($in['liable_party'] ?? 'NONE'));
    $dmgTxt = trim($in['damage_notes'] ?? '');
    $forceOverride = !empty($in['force_override']);
    $scanSource    = strtoupper(trim((string)($in['scan_source'] ?? '')));

    if ($cn === '') {
        throw new Exception('Nomor kontainer wajib diisi untuk proses Gate-In.');
    }

    // Cek data kontainer & preadvice
    $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $stC->execute([$cn]);
    $ctr = $stC->fetch(PDO::FETCH_ASSOC);

    $pa = null;
    if (!empty($in['pre_gate_id'])) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE id = ? LIMIT 1");
        $stPa->execute([(int)$in['pre_gate_id']]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif (!empty($in['pre_gate_code'])) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE pre_gate_code = ? ORDER BY id DESC LIMIT 1");
        $stPa->execute([strtoupper(trim((string)$in['pre_gate_code']))]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$pa) {
        $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE container_number = ? ORDER BY (status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0) DESC, cycle_no DESC, id DESC LIMIT 1");
        $stPa->execute([$cn]);
        $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // Anti-Double-Scan: jika tiket preadvice pada siklus ini sudah terkunci/masuk, cegah eksekusi ulang
    $allowPreClaimed = !empty($in['allow_preclaimed_lock']) && ($pa && ($pa['status'] ?? '') === 'SCHEDULED');
    if ($pa && !$allowPreClaimed && ((int)($pa['gate_scan_locked'] ?? 0) === 1 || in_array($pa['status'], ['ARRIVED', 'REJECTED', 'HOLD_ANOMALY'], true))) {
        $scanTimeLbl = !empty($pa['gate_in_scanned_at']) ? date('d/m H:i:s', strtotime($pa['gate_in_scanned_at'])) : (!empty($pa['arrived_at']) ? date('d/m H:i:s', strtotime($pa['arrived_at'])) : '-');
        throw new Exception("TIKET TERKUNCI (ANTI-DOUBLE-SCAN): Barcode {$pa['pre_gate_code']} ({$cn} • Siklus #" . (int)($pa['cycle_no'] ?? 1) . ") sudah dipindai / berstatus {$pa['status']} (pukul {$scanTimeLbl}) dan tidak dapat masuk ulang sebelum siklus berulang dari awal.");
    }

    $line = $ctr['shipping_line'] ?? $pa['shipping_line'] ?? trim($in['shipping_line'] ?? 'Maersk Line');
    $size = $ctr['size_type'] ?? $pa['size_type'] ?? '40FT HIGH CUBE';
    $reqCargo = strtolower(trim((string)($in['cargo_type'] ?? '')));
    $docNo    = trim($in['booking_bl_number'] ?? $ctr['booking_bl_number'] ?? $pa['booking_bl_number'] ?? $pa['do_number'] ?? '');
    $isLclPickupIn = ($reqCargo === 'lcl_pickup' || stripos((string)$docNo, 'LCL-AMB') === 0 || ($pa && ($pa['job_type'] ?? '') === 'pick_up' && ($pa['cargo_type'] ?? '') === 'lcl'));
    $isYardContainerPickup = !$isLclPickupIn && (
        strtolower(trim((string)($in['job_type'] ?? ($pa['job_type'] ?? '')))) === 'pick_up'
        || ($ctr && ($ctr['status'] ?? '') === 'in_yard' && $pa && ($pa['job_type'] ?? '') === 'pick_up')
    );
    if ($isYardContainerPickup) {
        return cidp_execute_pickup_chassis_gate_in_core($pdo, array_merge($in, [
            'pre_gate_row' => $pa,
        ]), $lagSuffix);
    }
    if ($reqCargo === 'lcl_pickup') {
        $reqCargo = 'lcl';
    }
    $cargo= $reqCargo !== '' ? $reqCargo : ($ctr['cargo_type'] ?? $pa['cargo_type'] ?? ($flow === 'EMPTY_RETURN' ? 'empty' : 'dry'));
    if ($isLclPickupIn) {
        $cargo = 'lcl';
    }
    $party= $ctr['consignee_shipper'] ?? $pa['consignee_shipper'] ?? 'Pemilik Barang';
    $reqInLane = trim((string)($in['gate_lane'] ?? $in['lane_id'] ?? ''));

    // ATURAN BISNIS 1: Cocokkan Fisik/OCR dengan Pre-Advice (Section 3.1.2 & Exception 11.1)
    if ($ocrCn !== '' && $ocrCn !== $cn && !$forceOverride) {
        $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, truck_plate, status)
            VALUES (?, 'GATE_IN_EXCEPTION', 'OCR-GATE', ?, 'PRE_ADVICE_MISMATCH', ?, ?, 'QUARANTINED')")
            ->execute(['EX-' . time(), "Fisik OCR ({$ocrCn}) tidak cocok dengan dokumen Pre-Advice ({$cn}).", $cn, $plate]);
        throw new Exception("EXCEPTION PRE-ADVICE MISMATCH: Kamera/Inspeksi membaca nomor fisik {$ocrCn}, tidak cocok dengan Pre-Advice {$cn}! Lakukan verifikasi amandemen manifest terlebih dahulu.");
    }

    // ATURAN BISNIS 2: Gate-In Ekspor HANYA JIKA Booking + VGM + Seal Valid (Section 3.2.4 & Section 6)
    if ($flow === 'EXPORT_FULL') {
        if ($docNo === '') {
            throw new Exception('DITOLAK GATE-IN EKSPOR: Nomor Booking Ekspor wajib valid!');
        }
        $chkBk = $pdo->prepare("SELECT * FROM bookings_bl WHERE doc_number = ? AND doc_type = 'EXPORT_BOOKING' AND status NOT IN ('CANCELLED') LIMIT 1");
        $chkBk->execute([$docNo]);
        $bkRow = $chkBk->fetch(PDO::FETCH_ASSOC);
        if (!$bkRow && !$forceOverride) {
            throw new Exception("DITOLAK GATE-IN EKSPOR: Booking Ekspor '{$docNo}' tidak terdaftar atau tidak aktif di sistem Shipping Line!");
        }
        if ($vgmKg < 3000 || $vgmKg > 38000) {
            throw new Exception("DITOLAK GATE-IN EKSPOR: Berat SOLAS VGM ({$vgmKg} kg) tidak valid! Wajib berada di rentang 3.000 - 38.000 kg.");
        }
        if (strlen($seal) < 4) {
            throw new Exception('DITOLAK GATE-IN EKSPOR: Kontainer isi ekspor wajib memiliki Nomor Seal (Segel Pelayaran) yang sah!');
        }
    }

    // ATURAN BISNIS 3: Gate-In Empty Return HANYA JIKA Dry Port Ini Lokasi Return yang Diizinkan (Section 3.3.2 & Section 6)
    $detentionFee = 0.0;
    $overDetDays  = 0;
    $emptyGrade   = 'NONE';
    if ($flow === 'EMPTY_RETURN') {
        $chkRet = $pdo->prepare("SELECT * FROM return_instructions WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $chkRet->execute([$cn]);
        $retRow = $chkRet->fetch(PDO::FETCH_ASSOC);
        if ($retRow && $retRow['allowed_return_location'] !== 'CIDP_DRY_PORT' && !$forceOverride) {
            $pdo->prepare("UPDATE return_instructions SET status = 'REJECTED_WRONG_DEPOT' WHERE id = ?")->execute([$retRow['id']]);
            cidp_record_event($pdo, 'EMPTY_RETURN_REJECTED', $cn, [
                'flow_type' => 'EMPTY_RETURN', 'actor_role' => 'Petugas Gate',
                'notes' => "Ditolak di Gate: Instruksi return {$line} menunjuk lokasi {$retRow['allowed_return_location']}, bukan CIDP Dry Port!",
            ]);
            throw new Exception("DITOLAK GATE-IN EMPTY: Instruksi Return dari {$retRow['shipping_line']} menetapkan lokasi pengembalian di '{$retRow['allowed_return_location']}', BUKAN di CIDP Dry Port!");
        }

        if ($retRow) {
            $line  = $retRow['shipping_line'];
            $party = $retRow['consignee'];
            $startDet = !empty($retRow['detention_start_at']) ? strtotime($retRow['detention_start_at']) : time();
            $usedDays = max(0, (int)floor((time() - $startDet) / 86400));
            $freeDays = max(1, (int)($retRow['free_detention_days'] ?: 5));
            if ($usedDays > $freeDays) {
                $overDetDays = $usedDays - $freeDays;
                $is20 = stripos($size, '20') !== false;
                $detentionFee = $overDetDays * ($is20 ? 300000 : 475000);
            }
            $pdo->prepare("UPDATE return_instructions SET status = 'RETURNED_AT_CIDP', returned_at = NOW() WHERE id = ?")->execute([$retRow['id']]);
        }

        if ($struct === 'DAMAGED') {
            $emptyGrade = 'NEEDS_REPAIR';
            if ($liable === 'NONE') $liable = 'CONSIGNEE';
        } elseif ($clean !== 'CLEAN') {
            $emptyGrade = 'NEEDS_CLEANING';
            if ($liable === 'NONE') $liable = 'CONSIGNEE';
        } else {
            $emptyGrade = 'CLEAN_AVAILABLE';
        }
    }

    // Rekam EIR Digital Gate-In
    $loadStat = in_array($flow, ['EMPTY_RETURN', 'REPOSITION'], true) ? 'EMPTY' : 'FULL';
    if ($flow === 'REPOSITION' && $emptyGrade === 'NONE') {
        $emptyGrade = 'CLEAN_AVAILABLE';
    }
    $eirNo    = 'EIR-IN-' . date('His') . '-' . rand(10, 99);
    $estRepair = ($emptyGrade === 'NEEDS_REPAIR') ? 850000.0 : (($emptyGrade === 'NEEDS_CLEANING') ? 300000.0 : 0.0);
    $eirClass  = ($loadStat === 'FULL') ? 'FULL_OK' : $emptyGrade;

    $pdo->prepare("INSERT INTO gate_eir
        (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, door_gasket_ok, classification_result, damage_notes, photo_evidence_code, estimated_repair_cost, liable_party, inspector_name)
        VALUES (?, ?, ?, 'IN', ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, 'Petugas Gate & Surveyor EIR')")
        ->execute([$eirNo, $cn, $plate, $loadStat, $flow, $line, $seal ?: null, $vgmKg ?: 3800, $struct, $clean, $eirClass, $dmgTxt ?: ($scanSource !== '' ? "Verifikasi Barcode {$scanSource} & inspeksi EIR tercatat." : 'Inspeksi fisik EIR tercatat.'), 'PHOTO-' . $eirNo . '.JPG', $estRepair, $liable]);

    // Saran slot otomatis dari Yard Planning Engine (jika LCL otomatis diarahkan ke Gudang CFS; hormati target_block dari Pre-Advice)
    $prefBlkIn = strtoupper(trim((string)($in['target_block'] ?? ($pa['target_block'] ?? ''))));
    $recSlot = cidp_recommend_smart_slot($pdo, [
        'load_status'     => $loadStat,
        'cargo_type'      => $cargo,
        'flow_direction'  => $flow,
        'shipping_line'   => $line,
        'size_type'       => $size,
        'customs_lane'    => $ctr['customs_lane'] ?? 'GREEN',
        'customs_status'  => $ctr['customs_status'] ?? 'PENDING',
        'preferred_block' => $prefBlkIn,
    ]);
    if (empty($recSlot['ok']) || empty($recSlot['code'])) {
        throw new Exception($recSlot['reason'] ?: "Seluruh slot pada zona {$recSlot['block']} terisi penuh. Pilih blok/rampa cadangan sebelum Gate-In.");
    }

    $lifeState = ($loadStat === 'EMPTY') ? 'EMPTY_GATE_IN' : 'GATE_IN';
    $cDocType  = ($flow === 'IMPORT_FULL') ? 'PIB' : (($flow === 'EXPORT_FULL') ? 'PEB' : 'NONE');
    $doStat    = ($flow === 'IMPORT_FULL') ? 'PENDING' : 'NOT_REQUIRED';

    $paTrainAssign = strtoupper(trim((string)($pa['assigned_train_code'] ?? ($in['assigned_train_code'] ?? ''))));
    if ($paTrainAssign === '' && (($flow === 'EXPORT_FULL' && !empty($pa['departure_mode']) && $pa['departure_mode'] === 'RAIL') || $flow === 'REPOSITION')) {
        $paTrainAssign = 'KA 2519';
    }

    $pdo->prepare("INSERT INTO containers
        (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, seal_number, gross_weight_kg, block, bay, `row`, tier, customs_status, customs_doc_type, do_status, empty_grade, detention_stop_at, status, gate_in_time, arrival_mode, assigned_train_code)
        VALUES (?, '45G1', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'in_transit', NOW(), ?, ?)
        ON DUPLICATE KEY UPDATE
            flow_direction=VALUES(flow_direction), load_status=VALUES(load_status), lifecycle_state=VALUES(lifecycle_state),
            shipping_line=VALUES(shipping_line), booking_bl_number=COALESCE(NULLIF(VALUES(booking_bl_number),''), booking_bl_number),
            seal_number=COALESCE(NULLIF(VALUES(seal_number),''), seal_number), gross_weight_kg=VALUES(gross_weight_kg),
            block=VALUES(block), bay=VALUES(bay), `row`=VALUES(`row`), tier=VALUES(tier),
            empty_grade=VALUES(empty_grade), detention_stop_at=VALUES(detention_stop_at),
            status='in_transit', gate_in_time=NOW(), arrival_mode=VALUES(arrival_mode),
            assigned_train_code=COALESCE(NULLIF(VALUES(assigned_train_code),''), assigned_train_code)")
        ->execute([
            $cn, $size, $loadStat === 'EMPTY' ? 'empty' : $cargo, $line, $line, $flow, $loadStat, $lifeState,
            $docNo ?: null, $party, $seal ?: null, $vgmKg ?: 3800,
            $recSlot['block'], $recSlot['bay'], $recSlot['row'], $recSlot['tier'],
            $loadStat === 'EMPTY' ? 'SPPB_CLEARED' : 'PENDING', $cDocType, $doStat, $emptyGrade,
            $flow === 'EMPTY_RETURN' ? date('Y-m-d H:i:s') : null, $mode, $paTrainAssign !== '' ? $paTrainAssign : null
        ]);

    $scannedNow = date('Y-m-d H:i:s');
    if ($pa) {
        $pdo->prepare("UPDATE preadvice SET truck_plate = ?, status = 'ARRIVED', arrived_at = NOW(), gate_scan_locked = 1, gate_in_scanned_at = COALESCE(gate_in_scanned_at, NOW()), action_recorded_at = NOW() WHERE id = ?")
            ->execute([$plate, $pa['id']]);
    }
    $inLane = function_exists('cidp_pick_gate_lane')
        ? cidp_pick_gate_lane($pdo, 'IN', ['lane' => $reqInLane, 'cargo_type' => $cargo, 'block' => $recSlot['block'], 'job_type' => $isLclPickupIn ? 'pick_up' : 'drop_off'])
        : ($reqInLane ?: 'IN-01');

    $trkJobType = $isLclPickupIn ? 'pick_up' : 'drop_off';
    $trkMission = $isLclPickupIn ? 'lcl_pickup' : ($flow === 'EMPTY_RETURN' ? 'empty_return' : ($flow === 'EXPORT_FULL' ? 'drop_export' : 'drop_import'));
    $trkDestTxt = $isLclPickupIn ? "Menuju Rampa Gudang LCL (Ambil Barang)" : "Menuju Blok {$recSlot['block']} ({$recSlot['code']})";
    cidp_claim_or_upsert_gate_in_truck($pdo, [
        'license_plate'    => $plate,
        'driver_name'      => trim((string)($in['driver_name'] ?? '')),
        'company'          => $party !== '' ? $party : '',
        'job_type'         => $trkJobType,
        'mission_type'     => $trkMission,
        'container_number' => $cn,
        'target_block'     => $recSlot['block'],
        'destination'      => $trkDestTxt,
        'weight_gross'     => $isLclPickupIn ? 8500 : (12000 + ($vgmKg ?: 18500)),
        'weight_tare'      => 12000,
        'gate_lane'        => $inLane,
        'status'           => 'in_yard',
        'overwrite_meta'   => false,
    ]);
    $pdo->prepare("UPDATE truck_appointments SET status = 'CHECKED_IN', checked_in_at = NOW() WHERE (truck_plate = ? OR container_number = ?) AND status = 'BOOKED'")
        ->execute([$plate, $cn]);

    if ($flow === 'IMPORT_FULL' && !$isLclPickupIn) {
        $pdo->prepare("INSERT IGNORE INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_amount, tax_paid, clearance_type, status)
            VALUES (?, 'PIB', ?, ?, ?, 'GREEN', 14200000, 0, 'NONE', 'SUBMITTED')")
            ->execute([$cn, 'PIB-' . date('Y') . '-' . rand(1000, 9999), $docNo ?: ('BL-' . substr($cn, 0, 8)), $party]);
        $pdo->prepare("INSERT IGNORE INTO delivery_orders (do_number, bl_number, container_number, shipping_line, consignee, valid_until, status)
            VALUES (?, ?, ?, ?, ?, CURDATE() + INTERVAL 7 DAY, 'PENDING')")
            ->execute(['DO-' . substr($cn, 0, 4) . '-' . rand(100, 999), $docNo ?: ('BL-' . substr($cn, 0, 8)), $cn, $line, $party]);
    } elseif ($flow === 'EXPORT_FULL') {
        $pdo->prepare("INSERT IGNORE INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, clearance_type, status)
            VALUES (?, 'PEB', ?, ?, ?, 'GREEN', 1, 'NONE', 'SUBMITTED')")
            ->execute([$cn, 'PEB-' . date('Y') . '-' . rand(1000, 9999), $docNo, $party]);
    }

    if ($flow === 'EMPTY_RETURN' && in_array($emptyGrade, ['NEEDS_CLEANING', 'NEEDS_REPAIR'], true)) {
        $repNo = 'REP-' . date('His') . '-' . rand(10, 99);
        $svcType = ($emptyGrade === 'NEEDS_REPAIR') ? 'STRUCTURAL_REPAIR' : 'CLEANING';
        $pdo->prepare("INSERT INTO repair_orders (order_no, container_number, eir_number, shipping_line, service_type, damage_description, estimated_cost, liable_party, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'OPEN')")
            ->execute([$repNo, $cn, $eirNo, $line, $svcType, $dmgTxt ?: 'Temuan inspeksi EIR Gate-In Empty', $estRepair, $liable === 'NONE' ? 'CONSIGNEE' : $liable]);

        $billTo = ($liable === 'SHIPPING_LINE') ? $line : (($liable === 'TRUCKING') ? 'Perusahaan Trucking (' . $plate . ')' : $party);
        cidp_accrue_smart_invoice($pdo, $cn, [
            'billable_party' => $billTo,
            'category'       => 'DETENTION_AND_EOR',
            'service_type'   => ($emptyGrade === 'NEEDS_REPAIR')
                ? "Perbaikan Struktur Kontainer Kosong ({$repNo} • STRUCTURAL_REPAIR)"
                : "Pencucian & Deodorizing Kontainer Kosong ({$repNo} • CLEANING)",
            'column'         => 'cleaning_repair_amount',
            'amount'         => $estRepair,
        ]);
    }

    if ($detentionFee > 0) {
        cidp_accrue_smart_invoice($pdo, $cn, [
            'billable_party'  => $party,
            'category'        => 'DETENTION_AND_EOR',
            'column'          => 'detention_amount',
            'amount'          => $detentionFee,
            'free_days'       => 5,
            'chargeable_days' => $overDetDays,
        ]);
    }

    $gateInBill = cidp_charge_gate_in_auto_paid($pdo, $cn, [
        'truck_plate'    => $plate,
        'gate_lane'      => $inLane,
        'billable_party' => $party ?: ("Armada Truk {$plate}"),
        'skip_odoo_sync' => true,
    ]);

    if ($loadStat === 'FULL' && !$isLclPickupIn) {
        $is20In = stripos((string)$size, '20') !== false;
        cidp_accrue_smart_invoice($pdo, $cn, [
            'billable_party' => $party,
            'category'       => 'TERMINAL_HANDLING',
            'service_type'   => $is20In ? 'Jasa Lift-Off Peti Kemas 20ft' : 'Jasa Lift-Off Peti Kemas 40ft',
            'column'         => 'lolo_amount',
            'amount'         => $is20In ? 275000 : 425000,
            'skip_odoo_sync' => true,
        ]);
    }

    $ceisaGateSummary = '';
    if ($loadStat === 'FULL' && !$isLclPickupIn && function_exists('cidp_evaluate_ceisa_risk')) {
        $preRisk = cidp_evaluate_ceisa_risk($pdo, $cn, ['source' => 'GATE_IN_AUTO']);
        if ($preRisk['lane'] === 'RED' && strtoupper((string)$recSlot['block']) !== 'E' && strtoupper((string)$recSlot['block']) !== 'DG') {
            $slotBeh = yard_find_open_slot($pdo, 'E');
            $recSlot = [
                'ok'     => true,
                'block'  => 'E',
                'bay'    => $slotBeh['bay'],
                'row'    => $slotBeh['row'],
                'tier'   => $slotBeh['tier'],
                'code'   => "E-{$slotBeh['bay']}-{$slotBeh['row']}-{$slotBeh['tier']}",
                'reason' => "Dialihkan otomatis oleh Mesin Risiko CEISA 4.0 ({$preRisk['score']}/100) ke Behandle Blok E",
            ];
            $pdo->prepare("UPDATE containers SET block = 'E', bay = ?, `row` = ?, tier = ? WHERE container_number = ?")
                ->execute([$slotBeh['bay'], $slotBeh['row'], $slotBeh['tier'], $cn]);
            $pdo->prepare("UPDATE trucks SET target_block = 'E', destination = ? WHERE license_plate = ? AND status <> 'gate_out'")
                ->execute(["Jalur Merah SPJM -> Behandle {$recSlot['code']}", $plate]);
        }
    }

    $woNo = '-';
    $woRule = cidp_resolve_block_operator($pdo, $mode === 'RAIL' ? 'RAIL' : (string)$recSlot['block']);
    if (($isLclPickupIn || strtolower((string)$cargo) === 'lcl') && (strtoupper((string)$recSlot['block']) === 'CFS' || $isLclPickupIn)) {
        $cfsRes = cidp_cfs_assign_free_ramp_auto($pdo, [
            'container_number'  => $cn,
            'truck_plate'       => $plate,
            'job_type'          => $isLclPickupIn ? 'STUFFING' : 'STRIPPING',
            'shipper_consignee' => $party ?: 'Customer Gudang LCL',
            'bl_number'         => $docNo ?: ('LCL-' . substr($cn, 0, 8)),
            'total_weight_kg'   => $vgmKg ?: 8500,
            'source'            => "Auto Gate-In ({$inLane}) + Sensor HW-06 Rampa",
        ]);
        $woNo = (string)($cfsRes['job_number'] ?? 'JO-CFS');
        $recSlot['code'] = 'Rampa ' . ($cfsRes['dock_ramp'] ?? 'D1');
    } else {
        $woNo   = 'WO-IN-' . date('His') . '-' . rand(10, 99);
        $woType = ($mode === 'RAIL') ? 'UNLOAD_RAIL_TO_YARD' : 'UNLOAD_TRUCK_TO_YARD';
        $woPrio = ($flow === 'EXPORT_FULL') ? 'URGENT_CLOSING' : 'NORMAL';
        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'QUEUED', ?)")
            ->execute([$woNo, $cn, $woType, $woPrio, $mode === 'RAIL' ? 'SIDING_KA' : 'GATE_IN', $recSlot['block'], $recSlot['bay'], $recSlot['row'], $recSlot['tier'], $woRule['equipment_id'], $woRule['operator_name'], $recSlot['reason']]);
    }

    if ($loadStat === 'FULL' && !$isLclPickupIn && function_exists('cidp_apply_ceisa_risk_decision')) {
        $ceisaRes = cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'GATE_IN_AUTO']);
        if (!empty($ceisaRes['applied'])) {
            $ceisaGateSummary = ' • [' . ($ceisaRes['lane'] === 'RED' ? "CEISA JALUR MERAH {$ceisaRes['score']}/100" : "CEISA JALUR HIJAU {$ceisaRes['score']}/100") . ']';
        }
    }

    $scanPrefix = $scanSource !== '' ? "[SCAN BARCODE {$scanSource} • " . ($pa['pre_gate_code'] ?? $cn) . "] " : '';
    cidp_record_event($pdo, 'GATE_IN', $cn, [
        'equipment_id' => $inLane,
        'to_block'     => $recSlot['block'],
        'flow_type'    => $flow,
        'operator_name'=> $woRule['operator_name'] ?? 'Petugas Gate Inbound',
        'actor_role'   => 'Petugas Gate',
        'notes'        => "{$scanPrefix}[{$inLane}] Gate-In ({$flow}/" . strtoupper($cargo) . ") truk {$plate}. EIR: {$eirNo}. Slot: {$recSlot['code']} -> WO {$woNo} ({$woRule['equipment_id']} • {$woRule['operator_name']}).{$ceisaGateSummary}",
    ]);

    cidp_invalidate_live_twin_cache();
    return [
        'success'          => true,
        'pre_gate_code'    => $pa['pre_gate_code'] ?? null,
        'cycle_no'         => (int)($pa['cycle_no'] ?? 1),
        'gate_scan_locked' => 1,
        'scanned_at'       => $scannedNow,
        'container_number' => $cn,
        'truck_plate'      => $plate,
        'flow_direction'   => $flow,
        'cargo_type'       => $cargo,
        'eir_number'       => $eirNo,
        'wo_number'        => $woNo,
        'gate_lane'        => $inLane,
        'target_slot'      => $recSlot['code'],
        'gate_in_invoice'  => $gateInBill['invoice_number'],
        'gate_in_amount'   => $gateInBill['total_amount'],
        'odoo_sync_queued' => true,
        'message'          => "Gate-In ({$inLane}) {$cn} berhasil & palang terbuka! Tagihan Gate-In ({$gateInBill['invoice_number']} • Rp " . number_format($gateInBill['total_amount'], 0, ',', '.') . " LUNAS) langsung tercatat di Billing. EIR {$eirNo} & WO {$woNo} -> {$recSlot['code']}{$ceisaGateSummary}.{$lagSuffix}",
    ];
}

/**
 * Eksekusi inti Gate-Out (Drop-Off Chassis Kosong / LCL Pickup / Pick-Up Kontainer)
 * sekaligus menutup siklus tiket Pre-Advice (gate_out_completed_at = NOW()).
 */
function cidp_execute_gate_out_core(PDO $pdo, array $in, string $lagSuffix = ''): array {
    $cn            = strtoupper(trim((string)($in['container_number'] ?? '')));
    $ocrCnOut      = strtoupper(trim((string)($in['ocr_container_number'] ?? $cn)));
    $plate         = strtoupper(trim((string)($in['truck_plate'] ?? '')));
    $exitMode      = strtoupper(trim((string)($in['exit_mode'] ?? '')));
    $reqOutLane    = trim((string)($in['gate_out_lane'] ?? $in['lane_id'] ?? ''));
    $preGateId     = (int)($in['pre_gate_id'] ?? 0);
    $preGateCodeIn = strtoupper(trim((string)($in['pre_gate_code'] ?? '')));
    $scanSource    = strtoupper(trim((string)($in['scan_source'] ?? '')));
    $forceOverride = !empty($in['force_override']);

    // Cek apakah ini Truk Pengantar yang sudah selesai bongkar & menunggu keluar sebagai Chassis Kosong (DROP_OFF_EXIT)!
    $activeTruckRow = null;
    if ($plate !== '') {
        $stTrk = $pdo->prepare("SELECT * FROM trucks WHERE license_plate = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
        $stTrk->execute([$plate]);
        $activeTruckRow = $stTrk->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$activeTruckRow && $cn !== '') {
        $stTrkC = $pdo->prepare("SELECT * FROM trucks WHERE container_number = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
        $stTrkC->execute([$cn]);
        $activeTruckRow = $stTrkC->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($activeTruckRow && $plate === '') {
            $plate = strtoupper(trim((string)($activeTruckRow['license_plate'] ?? '')));
        }
    }

    $isLclPickupOut = ($activeTruckRow && ($activeTruckRow['mission_type'] ?? '') === 'lcl_pickup');
    $isDropOffEmptyExit = ($exitMode === 'EMPTY_CHASSIS')
        || ($cn === '' && $plate !== '')
        || $isLclPickupOut
        || ($activeTruckRow && ($activeTruckRow['job_type'] ?? 'drop_off') === 'drop_off' && empty($activeTruckRow['container_number']));

    // Jika user memasukkan nomor kontainer milik truk pengantar (mis. kontainer Ekspor/CFS/Impor yang sudah turun ke Yard), izinkan truk pengantarnya keluar kosong!
    if (!$isDropOffEmptyExit && $activeTruckRow && ($activeTruckRow['job_type'] ?? '') === 'drop_off') {
        $isDropOffEmptyExit = true;
    }

    $scanOutPrefix = $scanSource !== '' ? "[SCAN BARCODE OUT {$scanSource}" . ($preGateCodeIn !== '' ? " • {$preGateCodeIn}" : '') . "] " : '';

    if ($isDropOffEmptyExit) {
        if ($plate === '') {
            throw new Exception('Masukkan atau pilih Plat Nomor Truk yang menunggu di Gate-Out.');
        }
        if (!$activeTruckRow) {
            throw new Exception("Truk {$plate} tidak ditemukan di dalam terminal atau sudah melakukan Gate-Out sebelumnya.");
        }
        $remBox = strtoupper(trim((string)($activeTruckRow['container_number'] ?? '')));
        $chkCfsAct = $pdo->prepare("SELECT job_number, dock_ramp FROM cfs_jobs WHERE status IN ('IN_PROGRESS','PENDING') AND (container_number = ? OR tally_notes LIKE CONCAT('%', ?, '%')) LIMIT 1");
        $chkCfsAct->execute([$remBox ?: '__NONE__', $plate]);
        if ($cfsActRow = $chkCfsAct->fetch(PDO::FETCH_ASSOC)) {
            throw new Exception("BELUM SELESAI DI RAMPA GUDANG LCL: Armada {$plate} masih aktif di Rampa {$cfsActRow['dock_ramp']} ({$cfsActRow['job_number']})! Klik 'Selesai' di halaman Gudang LCL terlebih dahulu sebelum Gate-Out.");
        }
        if ($remBox !== '' && !$isLclPickupOut) {
            $stPendWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'UNLOAD_TRUCK_TO_YARD' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
            $stPendWo->execute([$remBox]);
            $pendWoNo = $stPendWo->fetchColumn();
            $stCSt = $pdo->prepare("SELECT status FROM containers WHERE container_number = ? LIMIT 1");
            $stCSt->execute([$remBox]);
            $cCurStat = $stCSt->fetchColumn();
            if ($pendWoNo || $cCurStat === 'in_transit') {
                throw new Exception("BELUM SELESAI BONGKAR: Kontainer {$remBox} masih di atas truk {$plate}" . ($pendWoNo ? " (Work Order {$pendWoNo})" : '') . "! Selesaikan Lift-Off di halaman Alat Berat terlebih dahulu sebelum Gate-Out.");
            }
        }

        // Aturan keras: belum bayar / ada tagihan belum lunas & belum disetujui ('Setujui Keluar') TIDAK BOLEH keluar!
        $outClearance = cidp_evaluate_gate_out_clearance($pdo, [
            'truck_id'         => (int)($activeTruckRow['id'] ?? 0),
            'truck_plate'      => $plate,
            'container_number' => $remBox ?: $cn,
            'exit_mode'        => 'EMPTY_CHASSIS',
            'pre_gate_id'      => $preGateId,
            'check_approval'   => true,
        ]);
        if (!$outClearance['allowed']) {
            throw new Exception('DITOLAK GATE-OUT: ' . implode(' • ', $outClearance['reasons']) . '.');
        }

        $savedOutLane = strtoupper(trim((string)($activeTruckRow['gate_out_lane'] ?? '')));
        $useOutHint = $reqOutLane !== '' ? $reqOutLane : ($savedOutLane !== '' ? $savedOutLane : '');
        $outLane = function_exists('cidp_pick_gate_lane')
            ? cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $useOutHint, 'cargo_type' => $isLclPickupOut ? 'lcl' : 'empty', 'block' => $isLclPickupOut ? 'CFS' : 'EMPTY', 'job_type' => $isLclPickupOut ? 'pick_up' : 'drop_off', 'empty_chassis_out' => !$isLclPickupOut])
            : ($useOutHint ?: ($isLclPickupOut ? 'OUT-02' : 'OUT-03'));
        $eirOut  = 'EIR-OUT-' . date('His') . '-' . rand(10, 99);
        $eirLoad = $isLclPickupOut ? 'FULL' : 'EMPTY';
        $eirFlow = $isLclPickupOut ? 'LCL_PICKUP_OUT' : 'DROP_OFF_EXIT';
        $eirCls  = $isLclPickupOut ? 'LCL_CARGO_OUT' : 'EMPTY_CHASSIS_OUT';
        $eirNote = $isLclPickupOut
            ? 'Truk pengambil kargo LCL selesai muat di Rampa Gudang & keluar (Gate-Out Rp 0).'
            : 'Truk pengantar selesai bongkar & keluar chassis kosong (Gate-Out Rp 0).';
        $outWt = $isLclPickupOut ? (float)($activeTruckRow['weight_gross'] ?: 12500) : (float)($activeTruckRow['weight_tare'] ?: 12000);
        $pdo->prepare("INSERT INTO gate_eir
            (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, classification_result, damage_notes, inspector_name)
            VALUES (?, ?, ?, 'OUT', ?, ?, '-', '-', ?, 'GOOD', 'CLEAN', ?, ?, 'Petugas Gate Outbound')")
            ->execute([$eirOut, $remBox ?: ($isLclPickupOut ? 'KARGO-LCL' : 'CHASSIS-KOSONG'), $plate, $eirLoad, $eirFlow, $outWt, $eirCls, $eirNote]);

        $outDestTxt = $isLclPickupOut ? "Selesai Gate-Out ({$outLane}) • Bawa Kargo LCL" : "Selesai Gate-Out ({$outLane}) • Chassis Kosong";
        $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), container_number = NULL, weight_gross = ?, destination = ? WHERE id = ?")
            ->execute([$outLane, $outWt, $outDestTxt, $activeTruckRow['id']]);
        try {
            if ($preGateId > 0) {
                $pdo->prepare("UPDATE preadvice SET gate_out_completed_at = COALESCE(gate_out_completed_at, NOW()), action_recorded_at = NOW(), gate_scan_locked = 1 WHERE id = ?")
                    ->execute([$preGateId]);
            }
            $pdo->prepare("UPDATE preadvice SET gate_out_completed_at = COALESCE(gate_out_completed_at, NOW()), action_recorded_at = NOW(), gate_scan_locked = 1 WHERE (UPPER(truck_plate) = ? OR (COALESCE(job_type, 'drop_off') = 'drop_off' AND ? <> '' AND UPPER(container_number) = ?)) AND status = 'ARRIVED'")
                ->execute([$plate, $remBox ?: $cn, $remBox ?: $cn]);
        } catch (Throwable $e) {}
        if ($isLclPickupOut && $remBox !== '') {
            $pdo->prepare("UPDATE containers SET status = 'gate_out', lifecycle_state = 'DEPARTED', block = 'OUTSIDE', gate_out_time = NOW() WHERE container_number = ? AND booking_bl_number LIKE 'LCL-AMB%'")
                ->execute([$remBox]);
        }
        $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE truck_plate = ? AND status IN ('BOOKED','CHECKED_IN')")
            ->execute([$plate]);

        cidp_record_event($pdo, 'GATE_OUT', $remBox ?: ($cn ?: '-'), [
            'equipment_id'    => $outLane,
            'from_block'      => $activeTruckRow['target_block'] ?: 'YARD',
            'to_block'        => 'OUTSIDE',
            'flow_type'       => $eirFlow,
            'billable_amount' => 0,
            'actor_role'      => 'Petugas Gate Outbound',
            'notes'           => "{$scanOutPrefix}[{$outLane}] Pencocokan ANPR Gate-Out SUKSES: Truk {$plate} keluar ({$eirCls} • EIR {$eirOut}). Gate-Out bebas biaya (Rp 0).",
        ]);

        if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
            cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
        }
        cidp_invalidate_live_twin_cache();
        return [
            'success'               => true,
            'direction'             => 'OUT',
            'gate_scan_locked'      => 1,
            'pre_gate_code'         => $preGateCodeIn ?: null,
            'container_number'      => $remBox ?: ($cn ?: '-'),
            'truck_plate'           => $plate,
            'eir_number'            => $eirOut,
            'gate_lane'             => $outLane,
            'gate_out_completed_at' => date('Y-m-d H:i:s'),
            'message'               => "Gate-Out ({$outLane}) SUKSES! Plat {$plate} cocok & keluar " . ($isLclPickupOut ? 'membawa Kargo LCL' : 'sebagai Chassis Kosong') . " (EIR {$eirOut} • Bebas Biaya Gate-Out Rp 0).{$lagSuffix}",
        ];
    }

    if ($cn === '') {
        throw new Exception('Pilih kontainer atau plat truk yang akan melakukan Gate-Out.');
    }
    if ($ocrCnOut !== '' && $ocrCnOut !== $cn && !$forceOverride) {
        throw new Exception("OCR GATE-OUT TIDAK COCOK: Kamera portal OUT membaca kontainer {$ocrCnOut}, berbeda dengan dokumen rilis {$cn}!");
    }

    $st = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $st->execute([$cn]);
    $ctr = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ctr) {
        throw new Exception("Kontainer {$cn} tidak ditemukan di sistem.");
    }

    $puStmt = $pdo->prepare("SELECT license_plate, gate_out_lane FROM trucks WHERE UPPER(container_number) = ? AND job_type = 'pick_up' AND status NOT IN ('scheduled','gate_out') ORDER BY (status = 'at_gate') DESC, id DESC LIMIT 1");
    $puStmt->execute([$cn]);
    $puRow   = $puStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $puPlate = $puRow ? (string)$puRow['license_plate'] : false;
    $savedPuOutLane = $puRow ? strtoupper(trim((string)($puRow['gate_out_lane'] ?? ''))) : '';
    if ($ctr['flow_direction'] === 'EXPORT_FULL' && !$puPlate && strtoupper((string)($ctr['departure_mode'] ?? 'RAIL')) !== 'TRUCK') {
        throw new Exception("ALUR FISIK: Kontainer Ekspor {$cn} dijadwalkan diangkut via Kereta/Manifest! Masuk dulu Truk Penjemput bila ingin drayage via jalan raya.");
    }
    $chkPuPlate = $plate !== '' ? $plate : strtoupper(trim((string)($puPlate ?: '')));

    $holdEval = cidp_recompute_container_holds($pdo, $cn);
    $puClearancePre = cidp_evaluate_gate_out_clearance($pdo, [
        'truck_plate'      => $chkPuPlate,
        'container_number' => $cn,
        'exit_mode'        => 'PICKUP_CONTAINER',
        'pre_gate_id'      => $preGateId,
        'check_approval'   => true,
    ]);

    if ($ctr['load_status'] === 'FULL') {
        if (!empty($holdEval['holds'])) {
            $humanReasons = [];
            foreach ($holdEval['holds'] as $h) {
                if ($h === 'SPPB_PENDING' || $h === 'CUSTOMS_RED_HOLD') $humanReasons[] = 'SPPB Bea Cukai belum terbit';
                if ($h === 'DO_PENDING') $humanReasons[] = 'Delivery Order (D/O) Shipping Line belum dirilis';
                if ($h === 'DO_EXPIRED') $humanReasons[] = 'Masa berlaku D/O sudah kadaluarsa';
                if ($h === 'BILLING_UNPAID') $humanReasons[] = 'Belum bayar / tagihan Invoice belum lunas';
            }
            if (!$puClearancePre['gate_out_approved']) {
                $humanReasons[] = "Persetujuan Gate-Out belum diberikan (wajib klik 'Setujui Keluar')";
            }
            throw new Exception('DITOLAK GATE-OUT (HARD INTERLOCK): ' . implode(' • ', $humanReasons) . '. Penuhi seluruh syarat pembayaran & persetujuan terlebih dahulu!');
        }
    } else {
        if (!empty($holdEval['holds'])) {
            throw new Exception('DITOLAK EMPTY GATE-OUT: Kontainer kosong masih berstatus HOLD (' . implode(', ', $holdEval['holds']) . ').');
        }
        if (!in_array($ctr['lifecycle_state'], ['RESERVED', 'AVAILABLE'], true)) {
            throw new Exception("DITOLAK EMPTY GATE-OUT: Kontainer kosong {$cn} harus dialokasikan ke Release Order (RESERVED) terlebih dahulu!");
        }
    }
    cidp_assert_no_unresolved_errors($pdo, $cn, 'GATE-OUT KONTAINER', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);

    $loDoneCnt = (int)$pdo->query("SELECT
        (SELECT COUNT(*) FROM work_orders WHERE container_number = " . $pdo->quote($cn) . " AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status = 'COMPLETED') +
        (SELECT COUNT(*) FROM yard_events WHERE container_number = " . $pdo->quote($cn) . " AND event_type = 'LIFT_ON_OUTBOUND')")->fetchColumn();

    if (!$puPlate && $loDoneCnt === 0) {
        throw new Exception("BELUM ADA TRUK PENJEMPUT: Kontainer {$cn} masih tertumpuk di Blok {$ctr['block']}! Masukkan dulu Truk Penjemput (Chassis Kosong) di Gate-In, lalu jalankan Lift-On di Alat Berat.");
    }
    if ($loDoneCnt === 0) {
        throw new Exception("BELUM DI-LIFT-ON KE TRUK PENJEMPUT: Truk penjemput {$puPlate} masih berupa chassis kosong di dalam yard! Jalankan Work Order Lift-On kontainer {$cn} ke truk {$puPlate} di halaman Alat Berat terlebih dahulu.");
    }
    if ($puPlate && $plate !== '' && strtoupper(trim((string)$puPlate)) !== $plate && !$forceOverride) {
        throw new Exception("ANPR GATE-OUT TIDAK COCOK: Sensor membaca plat {$plate}, sedangkan truk penjemput resmi {$cn} adalah {$puPlate}! Pastikan truk yang keluar sesuai.");
    }
    if ($plate === '') {
        $plate = $puPlate ?: 'B 9711 BKS';
    }

    $puClearance = cidp_evaluate_gate_out_clearance($pdo, [
        'truck_plate'      => $plate,
        'container_number' => $cn,
        'exit_mode'        => 'PICKUP_CONTAINER',
        'pre_gate_id'      => $preGateId,
        'check_approval'   => true,
    ]);
    if (!$puClearance['allowed']) {
        throw new Exception('DITOLAK GATE-OUT: ' . implode(' • ', $puClearance['reasons']) . '.');
    }

    $outLane = ($reqOutLane !== '' && strtoupper($reqOutLane) !== 'AUTO')
        ? cidp_normalize_gate_lane($reqOutLane, 'OUT')
        : ($savedPuOutLane !== ''
            ? cidp_normalize_gate_lane($savedPuOutLane, 'OUT')
            : (function_exists('cidp_pick_gate_lane')
                ? cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $reqOutLane, 'cargo_type' => $ctr['cargo_type'] ?? 'dry', 'block' => $ctr['block'] ?? 'A', 'job_type' => 'pick_up'])
                : 'OUT-01'));

    $eirOut = 'EIR-OUT-' . date('His') . '-' . rand(10, 99);
    $newLife = ($ctr['load_status'] === 'EMPTY') ? 'EMPTY_GATE_OUT' : 'GATE_OUT';

    $pdo->prepare("INSERT INTO gate_eir
        (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, classification_result, damage_notes, inspector_name)
        VALUES (?, ?, ?, 'OUT', ?, ?, ?, ?, ?, 'GOOD', 'CLEAN', ?, 'Pencocokan ANPR + OCR + Dual-Clearance Gate-Out lolos.', 'Petugas Gate Outbound')")
        ->execute([$eirOut, $cn, $plate, $ctr['load_status'], $ctr['flow_direction'], $ctr['shipping_line'], $ctr['seal_number'], (float)$ctr['gross_weight_kg'], $ctr['load_status'] === 'EMPTY' ? 'CLEAN_AVAILABLE' : 'FULL_OK']);

    $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), destination = ? WHERE (UPPER(license_plate) = ? OR UPPER(container_number) = ?) AND job_type = 'pick_up' AND status NOT IN ('scheduled','gate_out')")
        ->execute([$outLane, "Keluar {$outLane} -> Menuju Pabrik", $plate, $cn]);
    $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE (container_number = ? OR truck_plate = ?) AND status IN ('BOOKED','CHECKED_IN')")
        ->execute([$cn, $plate]);
    if ($preGateId > 0) {
        try {
            $pdo->prepare("UPDATE preadvice SET gate_out_completed_at = COALESCE(gate_out_completed_at, NOW()), action_recorded_at = NOW(), gate_scan_locked = 1 WHERE id = ?")
                ->execute([$preGateId]);
        } catch (Throwable $e) {}
    }

    $extraMsg = '';
    if ($ctr['load_status'] === 'FULL' && $ctr['flow_direction'] === 'IMPORT_FULL') {
        $extraMsg = ' ' . cidp_recycle_container_next_cycle($pdo, $ctr, 'IMPORT_GATE_OUT');
    } elseif ($ctr['load_status'] === 'FULL' && $ctr['flow_direction'] === 'EXPORT_FULL') {
        $extraMsg = ' ' . cidp_recycle_container_next_cycle($pdo, $ctr, 'PORT_GATE_IN_CONFIRMED');
    } elseif ($ctr['load_status'] === 'EMPTY') {
        $pdo->prepare("UPDATE release_orders SET status = 'PICKED_UP' WHERE allocated_containers_csv LIKE ?")->execute(["%{$cn}%"]);
        $pdo->prepare("UPDATE street_turns SET status = 'DISPATCHED_TO_SHIPPER' WHERE container_number = ? AND status = 'APPROVED_RESERVED'")->execute([$cn]);
        $extraMsg = ' ' . cidp_recycle_container_next_cycle($pdo, $ctr, 'EMPTY_GATE_OUT');
    }
    if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
        cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
    }
    try {
        $pdo->prepare("UPDATE preadvice SET action_recorded_at = NOW() WHERE container_number = ? AND gate_out_completed_at IS NOT NULL")
            ->execute([$cn]);
    } catch (Throwable $e) {}

    cidp_record_event($pdo, 'GATE_OUT', $cn, [
        'equipment_id' => $outLane,
        'from_block'   => $ctr['block'],
        'to_block'     => 'OUTSIDE',
        'flow_type'    => $newLife,
        'actor_role'   => 'Petugas Gate Outbound',
        'notes'        => "{$scanOutPrefix}[{$outLane}] Pencocokan Gate-Out SUKSES (Plat {$plate} • Box {$cn} • SPPB/DO/Billing OK). Palang {$outLane} dibuka, EIR: {$eirOut}.{$extraMsg}",
    ]);

    cidp_invalidate_live_twin_cache();
    return [
        'success'               => true,
        'direction'             => 'OUT',
        'gate_scan_locked'      => 1,
        'pre_gate_code'         => $preGateCodeIn ?: null,
        'container_number'      => $cn,
        'truck_plate'           => $plate,
        'eir_number'            => $eirOut,
        'gate_lane'             => $outLane,
        'gate_out_completed_at' => date('Y-m-d H:i:s'),
        'message'               => "Pencocokan Gate-Out ({$outLane}) SUKSES! Truk {$plate} keluar membawa {$cn} (EIR {$eirOut}). Palang {$outLane} terbuka otomatis.{$extraMsg}{$lagSuffix}",
    ];
}

try {
    // Jika SERVER_OFFLINE aktif dan aksi membutuhkan integrasi eksternal (EDI / CEISA / Payment), tampung ke Buffer Lokal!
    if ($netSimMode === 'SERVER_OFFLINE' && empty($in['bcp_replay']) && in_array($action, ['create_booking_or_preadvice', 'update_customs_clearance', 'release_delivery_order', 'pay_invoice_smart'], true)) {
        $evId = 'BUF-' . date('His') . '-' . rand(100, 999);
        $cnBuf = strtoupper(trim((string)($in['container_number'] ?? '-')));
        $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, payload_json, status)
            VALUES (?, ?, 'API-GATEWAY-BCP', 'Server Eksternal (CEISA/Pelayaran/Bank) sedang OFFLINE — Transaksi diamankan di Edge Buffer (0% Data Loss).', 'SERVER_OFFLINE_BUFFERED', ?, ?, 'BUFFERED')")
            ->execute([$evId, strtoupper($action), $cnBuf, json_encode($in, JSON_UNESCAPED_UNICODE)]);
        cidp_record_event($pdo, 'API_OFFLINE_BUFFERED', $cnBuf, [
            'actor_role' => 'Edge Buffer BCP',
            'notes' => "Gangguan Server Offline: Request {$action} ditampung aman di antrean Buffer ({$evId}). Gunakan Mode Input Manual Ber-Audit atau Pulihkan Server.",
        ]);
        echo json_encode([
            'success' => true,
            'buffered' => true,
            'message' => "SERVER EKSTERNAL SEDANG OFFLINE: Transaksi tidak hilang dan telah diamankan ke Edge Buffer ({$evId}). Anda dapat memakai 'Input Manual Darurat Ber-Audit' atau klik 'Pulihkan Server & Flush Buffer' di halaman Pre-Advice & Booking.",
        ]);
        if ($isDryportDirectHttp) exit;
        return;
    }

    switch ($action) {

        // =====================================================================
        // 0A. SIMULASI GANGGUAN SERVER (LAG, OFFLINE BCP, SURGE, & INPUT MANUAL BER-AUDIT)
        // =====================================================================
        case 'set_network_sim_mode': {
            cidp_enforce_api_capability('integration_ops', 'Ubah Mode Simulasi Jaringan');
            $mode = strtoupper(trim($in['mode'] ?? 'ONLINE'));
            if (!in_array($mode, ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'], true)) {
                $mode = 'ONLINE';
            }
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('network_sim_mode', ?, 'Mode simulasi latensi & gangguan server API') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([$mode]);
            if (function_exists('cidp_set_bcp_state')) {
                cidp_set_bcp_state($mode === 'SERVER_OFFLINE', "Mode Jaringan diubah ke {$mode}");
            }
            cidp_record_event($pdo, 'NETWORK_MODE_' . $mode, '-', [
                'actor_role' => 'Admin Sistem',
                'notes' => "Mode simulasi jaringan diubah menjadi {$mode}.",
            ]);
            $desc = $mode === 'SERVER_LAG'
                ? 'Simulasi SERVER LAG (1.500ms High Latency & Auto-Retry) kini AKTIF di seluruh transaksi.'
                : ($mode === 'SERVER_OFFLINE'
                    ? 'Simulasi SERVER EKSTERNAL OFFLINE aktif! Transaksi API otomatis masuk Edge Buffer & Mode Input Manual Ber-Audit terbuka.'
                    : 'Koneksi Server Kembali NORMAL ONLINE (Latensi ~24ms).');
            echo json_encode(['success' => true, 'mode' => $mode, 'net_sim_mode' => $mode, 'bcp' => cidp_get_bcp_state($pdo), 'message' => $desc]);
            break;
        }

        case 'simulate_network_fault': {
            cidp_enforce_api_capability('integration_ops', 'Simulasi Gangguan Jaringan API');
            $fault = strtoupper(trim($in['fault_type'] ?? 'TIMEOUT_CEISA'));
            $evId  = 'FLT-' . date('His') . '-' . rand(10, 99);
            // Gunakan nomor aset sandbox khusus simulasi agar tidak mengunci kontainer in_yard demo utama
            $simPrefix = ($fault === 'DUPLICATE_PACKET') ? 'SIMU990409' : 'SIMU990504';
            $sampleCn  = $simPrefix . (function_exists('iso6346_check_digit') ? iso6346_check_digit($simPrefix) : '0');
            $samplePl  = 'B 9999 SIM';

            if ($fault === 'TRAFFIC_SURGE') {
                for ($s = 1; $s <= 8; $s++) {
                    $eq = ($s % 2 === 0) ? 'RS-02' : 'RS-01';
                    $surgePayload = [
                        'event_type'    => 'EQUIPMENT_MOVE',
                        'source_device' => 'GATEWAY-RATE-LIMIT',
                        'payload'       => [
                            'equipment_id' => $eq,
                            'gps_x'        => 260 + ($s * 10),
                            'gps_y'        => 175 + (($s % 3) * 8),
                            'fuel_percent' => 84,
                            'status'       => 'operating',
                        ],
                    ];
                    $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, payload_json, status)
                        VALUES (?, 'EQUIPMENT_MOVE', 'GATEWAY-RATE-LIMIT', 'Lonjakan trafik 120 req/detik melampaui batas wajar — ditahan sementara di Surge Queue (Zero Loss).', 'RATE_LIMIT_SURGE', '-', ?, 'BUFFERED')")
                        ->execute([$evId . '-' . $s, json_encode($surgePayload, JSON_UNESCAPED_UNICODE)]);
                }
                $msg = 'Simulasi Lonjakan Trafik (Traffic Surge): 8 paket telemetri beruntun diamankan ke Edge Surge Buffer siap diputar ulang!';
            } elseif ($fault === 'DUPLICATE_PACKET') {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, truck_plate, status)
                    VALUES (?, 'DUPLICATE_WEBHOOK', 'IDEMPOTENCY-GUARD', 'Paket EDI ganda dengan kunci idempotency yang sama ditolak otomatis (Anti-Double Input).', 'IDEMPOTENT_BLOCKED', ?, ?, 'QUARANTINED')")
                    ->execute([$evId, $sampleCn, $samplePl]);
                $msg = "Simulasi Kirim Ganda (Idempotency): Paket duplikat {$evId} ({$sampleCn}) dicegat sehingga data tidak tercatat dua kali!";
            } else {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, truck_plate, status)
                    VALUES (?, 'CEISA_HOST_TIMEOUT', 'INSW-CONNECTOR', 'HTTP 504 Gateway Timeout setelah 3.000ms ke server CEISA — dialihkan ke Karantina DLQ.', 'GATEWAY_TIMEOUT_504', ?, ?, 'QUARANTINED')")
                    ->execute([$evId, $sampleCn, $samplePl]);
                $msg = "Simulasi Timeout 504 Server Eksternal: Gangguan koneksi ({$sampleCn}) tercatat di Karantina DLQ ({$evId}) untuk ditindaklanjuti SOP.";
            }
            cidp_record_event($pdo, 'FAULT_SIM_' . $fault, $fault === 'TRAFFIC_SURGE' ? '-' : $sampleCn, ['actor_role' => 'Simulator Jaringan', 'notes' => $msg]);
            echo json_encode(['success' => true, 'fault_type' => $fault, 'event_id' => $evId, 'message' => $msg]);
            break;
        }

        case 'manual_override_with_audit': {
            cidp_enforce_api_capability('integration_ops', 'Input Manual Darurat Ber-Audit');
            // Bab 11 Exception #6: Gangguan integrasi -> Mode Input Manual dengan Jejak Audit Wajib!
            $cn      = strtoupper(trim($in['container_number'] ?? ''));
            $docKind = strtoupper(trim($in['manual_doc_type'] ?? 'SPPB_MANUAL')); // SPPB_MANUAL | DO_MANUAL | NPE_MANUAL
            $refNo   = strtoupper(trim($in['manual_ref_no'] ?? ''));
            $officer = trim($in['officer_name'] ?? '');
            $reason  = trim($in['audit_reason'] ?? '');

            if ($cn === '' || $refNo === '' || $officer === '' || strlen($reason) < 5) {
                throw new Exception('ATURAN AUDIT DARURAT: Nomor Kontainer, Nomor Dokumen Fisik, Nama Petugas, dan Alasan Audit wajib diisi lengkap!');
            }

            $chkExist = $pdo->prepare("SELECT id, status FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
            $chkExist->execute([$cn]);
            $ctrRow = $chkExist->fetch(PDO::FETCH_ASSOC);
            if (!$ctrRow) {
                throw new Exception("Kontainer {$cn} tidak ditemukan di database terminal. Pastikan nomor kontainer sesuai dengan daftar kontainer aktif!");
            }

            if ($docKind === 'DO_MANUAL') {
                $pdo->prepare("UPDATE containers SET do_status = 'RELEASED', do_number = ?, do_valid_until = CURDATE() + INTERVAL 7 DAY WHERE id = ?")
                    ->execute([$refNo, $ctrRow['id']]);
            } else {
                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ? WHERE id = ?")
                    ->execute([$refNo, $ctrRow['id']]);
            }
            $holdAfter = cidp_recompute_container_holds($pdo, $cn);
            $lifeState = $holdAfter['lifecycle_state'] ?? ($ctrRow['status'] ?? '-');

            cidp_record_event($pdo, 'MANUAL_FALLBACK_AUDIT', $cn, [
                'actor_role' => $officer . ' (Mode Darurat)',
                'notes' => "[JEJAK AUDIT MANUAL] {$docKind} ({$refNo}) diinput manual oleh {$officer} saat gangguan integrasi. Alasan: {$reason}. State: {$lifeState}.",
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Input Manual Darurat ({$docKind}: {$refNo}) untuk {$cn} berhasil disimpan lengkap dengan Jejak Audit atas nama {$officer}!",
            ]);
            break;
        }

        case 'flush_offline_buffer': {
            cidp_enforce_api_capability('integration_ops', 'Pulihkan & Flush Buffer Offline');
            $flushRes = cidp_flush_bcp_buffer_all($pdo, 'API Gateway');
            echo json_encode($flushRes);
            break;
        }

        // =====================================================================
        // 0. RESET / SEED MODE (5 ALUR AKTIF vs PRE-GATE KOSONG)
        // =====================================================================
        case 'seed_5flows': {
            cidp_enforce_api_capability('reset_data', 'Seed 5 Alur Operasional');
            $populate = !empty($in['populate']);
            $res = cidp_seed_intermodal_5flows($pdo, $populate);
            echo json_encode($res);
            break;
        }

        case 'seed_completed_baseline': {
            cidp_enforce_api_capability('reset_data', 'Seed Baseline Selesai');
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('completed_ready_baseline_v1', '1', 'Baseline Dashboard lengkap & posisi operasi selesai siap input') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
            $res = cidp_seed_completed_dashboard_baseline($pdo);
            echo json_encode($res);
            break;
        }

        case 'seed_200_pregate': {
            cidp_enforce_api_capability('reset_data', 'Reset 200 Pre-Advice Penuh');
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('clean_200_pregate_reset_v1', '1', 'Reset penuh & 200 Pre-Advice semua proses siap operasional') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('completed_ready_baseline_v1', '0', 'Dinonaktifkan saat mode Reset 200 Pre-Advice') ON DUPLICATE KEY UPDATE setting_value = '0'")->execute();
            $res = cidp_seed_200_pregate_reset($pdo);
            echo json_encode($res);
            break;
        }

        // =====================================================================
        // 1. MODUL PRE-ADVICE, BOOKING EKSPOR, RETURN INSTRUCTION & APPOINTMENT
        // =====================================================================
        case 'create_booking_or_preadvice': {
            $flow  = strtoupper(trim($in['flow_direction'] ?? 'IMPORT_FULL'));
            $cn    = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($in['container_number'] ?? '')));
            $docNo = strtoupper(trim($in['doc_number'] ?? ('DOC-' . date('ymdHis'))));
            $line  = trim($in['shipping_line'] ?? 'Maersk Line');
            $party = trim($in['shipper_consignee'] ?? 'PT Mitra Ekspor Impor');
            $size  = trim($in['size_type'] ?? '40FT HIGH CUBE');
            $cargo = strtolower(trim($in['cargo_type'] ?? 'dry'));
            $plate = strtoupper(trim((string)($in['truck_plate'] ?? '')));
            $drv   = trim($in['driver_name'] ?? 'Pengemudi Terdaftar');
            $mode  = strtoupper(trim($in['arrival_mode'] ?? 'TRUCK'));
            $vessel= trim($in['vessel_voyage'] ?? 'MV Nusantara 101N');
            $close = !empty($in['closing_time']) ? date('Y-m-d H:i:s', strtotime($in['closing_time'])) : null;
            $seal  = strtoupper(trim($in['seal_number'] ?? ('SL-' . substr(md5($cn), 0, 6))));
            $wt    = max(2200.0, (float)($in['weight_kg'] ?? ($flow === 'EMPTY_RETURN' ? 3800 : 25400)));

            if (strlen($cn) < 8) {
                throw new Exception('Nomor kontainer wajib diisi minimal 8 karakter alfanumerik (contoh: MAEU8812345).');
            }

            // Proteksi: tolak jika kontainer masih aktif di dalam terminal atau sudah memiliki preadvice terbuka
            $stExCtr = $pdo->prepare("SELECT id, status, block FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
            $stExCtr->execute([$cn]);
            $exCtr = $stExCtr->fetch(PDO::FETCH_ASSOC);
            if ($exCtr && in_array($exCtr['status'], ['in_yard', 'in_transit', 'on_rail'], true)) {
                throw new Exception("TIDAK DAPAT DAFTAR PRE-ADVICE: Kontainer {$cn} sudah aktif berada di dalam terminal (status: {$exCtr['status']}, Blok " . ($exCtr['block'] ?: '-') . ").");
            }
            $stExPa = $pdo->prepare("SELECT pre_gate_code, status FROM preadvice WHERE UPPER(container_number) = ? AND status IN ('SCHEDULED','HOLD_ANOMALY','ARRIVED') AND gate_out_completed_at IS NULL ORDER BY id DESC LIMIT 1");
            $stExPa->execute([$cn]);
            if ($exPa = $stExPa->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception("DUPLIKAT PRE-ADVICE: Kontainer {$cn} sudah terdaftar di antrean Pre-Advice aktif ({$exPa['pre_gate_code']} • status {$exPa['status']}).");
            }

            if ($plate === '') {
                $chkPl = $pdo->prepare("SELECT COUNT(*) FROM preadvice WHERE UPPER(truck_plate) = ? AND status IN ('SCHEDULED','HOLD_ANOMALY','ARRIVED') AND gate_out_completed_at IS NULL");
                for ($pi = 0; $pi < 12; $pi++) {
                    $cand = sprintf('B %04d %s', random_int(9001, 9899), chr(random_int(65, 90)) . chr(random_int(65, 90)) . 'P');
                    $chkPl->execute([$cand]);
                    if ((int)$chkPl->fetchColumn() === 0) {
                        $plate = $cand;
                        break;
                    }
                }
                if ($plate === '') {
                    $plate = 'B ' . substr((string)time(), -4) . ' CID';
                }
            }

            $isLclPuReg = ($cargo === 'lcl_pickup');
            if ($isLclPuReg) {
                $cargo = 'lcl';
                if (stripos((string)$docNo, 'LCL-AMB') !== 0) {
                    $docNo = 'LCL-AMB-' . rand(1000, 9999);
                }
            }
            $loadStatus = ($flow === 'EMPTY_RETURN' || $cargo === 'empty') ? 'EMPTY' : 'FULL';
            $docType    = ($flow === 'EXPORT_FULL') ? 'EXPORT_BOOKING' : 'IMPORT_BL';

            if ($flow !== 'EMPTY_RETURN') {
                $pdo->prepare("INSERT INTO bookings_bl (doc_number, doc_type, shipping_line, shipper_consignee, vessel_name, voyage_no, size_type, cargo_type, qty_containers, closing_time, vgm_verified, peb_status, status)
                    VALUES (?, ?, ?, ?, ?, 'V01', ?, ?, 1, ?, 1, ?, 'ACTIVE')
                    ON DUPLICATE KEY UPDATE shipping_line=VALUES(shipping_line), closing_time=VALUES(closing_time)")
                    ->execute([$docNo, $docType, $line, $party, $vessel, $size, $cargo === 'empty' ? 'dry' : $cargo, $close, $flow === 'EXPORT_FULL' ? 'PEB_SUBMITTED' : 'NONE']);
            } else {
                $allowedLoc = trim($in['allowed_return_location'] ?? 'CIDP_DRY_PORT');
                $retNo = 'RET-' . strtoupper(substr(md5($cn), 0, 6));
                $pdo->prepare("INSERT INTO return_instructions (instruction_no, container_number, bl_number, shipping_line, consignee, size_type, allowed_return_location, free_detention_days, detention_start_at, return_deadline, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 5, NOW() - INTERVAL 3 DAY, CURDATE() + INTERVAL 2 DAY, 'ACTIVE')
                    ON DUPLICATE KEY UPDATE allowed_return_location=VALUES(allowed_return_location)")
                    ->execute([$retNo, $cn, $docNo, $line, $party, $size, $allowedLoc]);
            }

            $pgCode = 'PG-' . strtoupper(substr(md5($cn . microtime(true)), 0, 6));
            $recSlot = cidp_recommend_smart_slot($pdo, [
                'load_status'     => $loadStatus,
                'cargo_type'      => $cargo,
                'flow_direction'  => $flow,
                'shipping_line'   => $line,
                'size_type'       => $size,
                'preferred_block' => strtoupper(trim((string)($in['target_block'] ?? ''))),
            ]);
            if ($cargo === 'lcl') {
                $recSlot['block'] = 'CFS';
            }
            $inLane = function_exists('cidp_pick_gate_lane')
                ? cidp_pick_gate_lane($pdo, 'IN', ['cargo_type' => $cargo, 'block' => $recSlot['block'], 'job_type' => $isLclPuReg ? 'pick_up' : 'drop_off'])
                : 'IN-02';

            $pdo->prepare("INSERT INTO preadvice
                (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, vessel_voyage, closing_time, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
                VALUES (?,?,?,'Ekspedisi Terdaftar',?,?,?,?, '45G1', ?,?,?,?,?,?,?,?,?,?, NOW() + INTERVAL 15 MINUTE, 'SCHEDULED', ?,?,?,?)")
                ->execute([$pgCode, $plate, $drv, $isLclPuReg ? 'pick_up' : 'drop_off', $flow, $loadStatus, $cn, $size, $loadStatus === 'EMPTY' ? 'empty' : $cargo, $line, $line, $docNo, $party, $vessel, $close, $recSlot['block'], $mode, $seal, $seal, $wt, $wt]);

            // Daftarkan juga ke antrean fleksibel truk (status scheduled, tanpa terikat hari/jam kalender)
            if ($mode === 'TRUCK') {
                $miss = $isLclPuReg ? 'lcl_pickup' : (($flow === 'EMPTY_RETURN') ? 'empty_return' : ($flow === 'EXPORT_FULL' ? 'drop_export' : 'drop_import'));
                $jTyp = $isLclPuReg ? 'pick_up' : 'drop_off';
                $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, weight_gross, gate_lane, status)
                    VALUES (?, ?, 'Ekspedisi Terdaftar', ?, ?, ?, ?, ?, ?, 'scheduled')
                    ON DUPLICATE KEY UPDATE driver_name=VALUES(driver_name), mission_type=VALUES(mission_type), job_type=VALUES(job_type), container_number=VALUES(container_number), target_block=VALUES(target_block), weight_gross=VALUES(weight_gross), gate_lane=VALUES(gate_lane), status='scheduled'")
                    ->execute([$plate, $drv, $miss, $jTyp, $cn, $recSlot['block'], 12000 + $wt, $inLane]);
            }

            $depModeReg   = strtoupper(trim($in['departure_mode'] ?? ($flow === 'EXPORT_FULL' ? 'RAIL' : 'TRUCK')));
            $assignTrReg  = strtoupper(trim($in['assigned_train_code'] ?? ($mode === 'RAIL' ? 'KA 2518' : ($depModeReg === 'RAIL' ? 'KA 2519' : ''))));
            $cDocType = ($flow === 'IMPORT_FULL') ? 'PIB' : (($flow === 'EXPORT_FULL') ? 'PEB' : 'NONE');
            $doStat   = ($flow === 'IMPORT_FULL') ? 'PENDING' : 'NOT_REQUIRED';
            $pdo->prepare("INSERT INTO containers
                (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, vessel_voyage, vessel_closing_time, seal_number, gross_weight_kg, customs_status, customs_doc_type, do_status, block, status, arrival_mode, departure_mode, assigned_train_code)
                VALUES (?, '45G1', ?, ?, ?, ?, ?, ?, 'EXPECTED', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OUTSIDE', 'expected', ?, ?, ?)
                ON DUPLICATE KEY UPDATE flow_direction=VALUES(flow_direction), load_status=VALUES(load_status), lifecycle_state='EXPECTED', status='expected', block='OUTSIDE', booking_bl_number=VALUES(booking_bl_number), vessel_closing_time=VALUES(vessel_closing_time), arrival_mode=VALUES(arrival_mode), departure_mode=VALUES(departure_mode), assigned_train_code=VALUES(assigned_train_code)")
                ->execute([$cn, $size, $loadStatus === 'EMPTY' ? 'empty' : $cargo, $line, $line, $flow, $loadStatus, $docNo, $party, $vessel, $close, $seal, $wt, $loadStatus === 'EMPTY' ? 'SPPB_CLEARED' : 'PENDING', $cDocType, $doStat, $mode, $depModeReg, $assignTrReg !== '' ? $assignTrReg : null]);

            cidp_record_event($pdo, 'PRE_ADVICE_REGISTERED', $cn, [
                'flow_type' => $flow, 'actor_role' => 'Shipping Line / Agen',
                'notes' => "Registrasi {$flow} ({$docNo}) untuk {$cn} via {$mode} berhasil dicatat (Status: EXPECTED).",
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Pre-Advice / Booking {$docNo} untuk kontainer {$cn} ({$flow}) berhasil didaftarkan dengan status EXPECTED.",
            ]);
            break;
        }

        case 'create_appointment': {
            cidp_enforce_api_capability('dispatch_ops', 'Booking Appointment Truk');
            $plate = strtoupper(trim($in['truck_plate'] ?? ''));
            $drv   = trim($in['driver_name'] ?? 'Pengemudi Mitra');
            $comp  = trim($in['trucking_company'] ?? 'PT Mitra Trucking');
            $type  = strtoupper(trim($in['appointment_type'] ?? 'IMPORT_DROPOFF'));
            $cn    = strtoupper(trim($in['container_number'] ?? ''));
            $pgIn  = strtoupper(trim($in['pre_gate_code'] ?? ''));
            $ref   = strtoupper(trim($in['booking_or_ro_number'] ?? ''));
            $slot  = !empty($in['slot_start']) ? date('Y-m-d H:i:s', strtotime($in['slot_start'])) : date('Y-m-d H:i:s', strtotime('+30 minutes'));
            $end   = date('Y-m-d H:i:s', strtotime($slot . ' +2 hours'));

            if ($plate === '') {
                throw new Exception('Nomor plat truk wajib diisi untuk membuat Appointment.');
            }
            if ($pgIn === '' && $cn === '') {
                throw new Exception('Pilih Pre-Advice (Tahap 1) atau Kontainer yang sudah terdaftar terlebih dahulu.');
            }

            // Validasi batasan antar-tahap: Pre-Advice tidak boleh HOLD_ANOMALY / REJECTED saat dijadwalkan di Tahap 2
            $matchedPa = null;
            if ($pgIn !== '') {
                $stPaChk = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(pre_gate_code) = ? ORDER BY id DESC LIMIT 1");
                $stPaChk->execute([$pgIn]);
                $matchedPa = $stPaChk->fetch(PDO::FETCH_ASSOC) ?: null;
            } elseif ($cn !== '') {
                $stPaChk = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(container_number) = ? ORDER BY id DESC LIMIT 1");
                $stPaChk->execute([$cn]);
                $matchedPa = $stPaChk->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($matchedPa) {
                $pgIn = (string)$matchedPa['pre_gate_code'];
                if ($cn === '') {
                    $cn = strtoupper(trim((string)($matchedPa['container_number'] ?? '')));
                }
                if ($ref === '' && !empty($matchedPa['booking_bl_number'])) {
                    $ref = (string)$matchedPa['booking_bl_number'];
                }
                $paSt = strtoupper((string)($matchedPa['status'] ?? ''));
                $hasUnresolvedAnom = !empty($matchedPa['anomaly_code']) && (($matchedPa['resolution_status'] ?? 'NONE') !== 'OVERRIDDEN_APPROVED');
                if ($paSt === 'REJECTED') {
                    throw new Exception("TIDAK DAPAT DIJADWALKAN: Tiket {$pgIn} berstatus DITOLAK/PUTAR BALIK di Tahap 1 Pre-Advice.");
                }
                if ($paSt === 'HOLD_ANOMALY' || $hasUnresolvedAnom) {
                    throw new Exception("TAHAP 1 BELUM SELESAI: Tiket {$pgIn} ({$cn}) masih terkena anomali {$matchedPa['anomaly_code']}. Selesaikan SOP di halaman Pre-Advice & Booking terlebih dahulu.");
                }
                if ($paSt === 'ARRIVED') {
                    throw new Exception("TIKET SUDAH MASUK GATE: Tiket {$pgIn} ({$cn}) sudah melakukan Gate-In.");
                }
            }

            $code = 'APT-' . date('His') . '-' . rand(10, 99);
            $defaultLane = in_array($type, ['IMPORT_PICKUP','EMPTY_PICKUP'], true) ? 'IN-04' : 'IN-01';
            $lane = strtoupper(trim($in['gate_lane'] ?? $defaultLane));
            if ($lane === '') $lane = $defaultLane;

            // Cek kapasitas jendela waktu per lajur gate (Asumsi kapasitas: maks 6 truk per lajur per blok 2-jam)
            $capPerLane = 6;
            $winStart = date('Y-m-d H:i:s', strtotime($slot));
            $winEnd   = date('Y-m-d H:i:s', strtotime($slot . ' +2 hours'));
            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM truck_appointments WHERE gate_lane = ? AND status IN ('BOOKED','CHECKED_IN') AND slot_start < ? AND slot_end > ? AND COALESCE(container_number,'') <> ?");
            $cntSt->execute([$lane, $winEnd, $winStart, $cn]);
            $usedSlot = (int)$cntSt->fetchColumn();
            if ($usedSlot >= $capPerLane) {
                throw new Exception("Kapasitas Lajur {$lane} pada jendela waktu " . date('d/m H:i', strtotime($winStart)) . " penuh ({$usedSlot}/{$capPerLane}). Silakan pilih jam atau lajur lain.");
            }

            // Perbarui slot BOOKED yang sudah ada untuk kontainer ini jika dijadwal ulang, atau buat baru
            $existingAptId = 0;
            if ($cn !== '') {
                $exApSt = $pdo->prepare("SELECT id, appointment_code FROM truck_appointments WHERE UPPER(container_number) = ? AND status = 'BOOKED' ORDER BY id DESC LIMIT 1");
                $exApSt->execute([$cn]);
                $exAp = $exApSt->fetch(PDO::FETCH_ASSOC);
                if ($exAp) {
                    $existingAptId = (int)$exAp['id'];
                    $code = (string)$exAp['appointment_code'];
                }
            }

            if ($existingAptId > 0) {
                $pdo->prepare("UPDATE truck_appointments SET truck_plate = ?, driver_name = ?, trucking_company = ?, appointment_type = ?, booking_or_ro_number = ?, slot_start = ?, slot_end = ?, gate_lane = ? WHERE id = ?")
                    ->execute([$plate, $drv, $comp, $type, $ref ?: null, $slot, $end, $lane, $existingAptId]);
            } else {
                $pdo->prepare("INSERT INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                    VALUES (?,?,?,?,?,?,?,?,?,?, 'BOOKED')")
                    ->execute([$code, $plate, $drv, $comp, $type, $cn ?: null, $ref ?: null, $slot, $end, $lane]);
            }

            // Sinkronkan identitas armada (plat & supir) & waktu ke Pre-Advice (Tahap 1) + antrean truk agar siap di-scan di Gate (Tahap 3)
            if ($matchedPa) {
                $pdo->prepare("UPDATE preadvice SET truck_plate = ?, driver_name = ?, company = ?, eta = ?, action_recorded_at = NOW() WHERE id = ? AND status = 'SCHEDULED'")
                    ->execute([$plate, $drv, $comp, $slot, (int)$matchedPa['id']]);
            }
            if ($cn !== '') {
                $oldTrk = $pdo->prepare("SELECT id FROM trucks WHERE UPPER(container_number) = ? AND status = 'scheduled' ORDER BY id DESC LIMIT 1");
                $oldTrk->execute([$cn]);
                $oldTrkId = (int)$oldTrk->fetchColumn();
                if ($oldTrkId > 0) {
                    $pdo->prepare("UPDATE trucks SET license_plate = ?, driver_name = ?, company = ?, gate_lane = ? WHERE id = ?")
                        ->execute([$plate, $drv, $comp, $lane, $oldTrkId]);
                }
            }

            $slotLbl = date('d/m H:i', strtotime($slot)) . '–' . date('H:i', strtotime($end)) . ' WIB';
            cidp_record_event($pdo, 'TRUCK_APPOINTMENT_BOOKED', $cn ?: '-', [
                'equipment_id' => $lane, 'flow_type' => $type, 'actor_role' => 'Perusahaan Trucking / Dispatcher',
                'notes' => "Appointment {$code} ({$slotLbl}) di Lajur {$lane} untuk truk {$plate} • {$drv}" . ($pgIn ? " ({$pgIn})" : '') . " siap menuju Gate.",
            ]);

            echo json_encode([
                'success'          => true,
                'appointment_code' => $code,
                'pre_gate_code'    => $pgIn ?: null,
                'gate_lane'        => $lane,
                'slot_label'       => $slotLbl,
                'message'          => "Slot Appointment {$code} ({$plate} • Lajur {$lane} • {$slotLbl}) tersimpan! Lanjut Tahap 3: Scan Barcode di Gate.",
            ]);
            break;
        }

        // =====================================================================
        // 2. GATE MANAGEMENT & EIR DIGITAL (DENGAN HARD BUSINESS RULES SECTION 6)
        // =====================================================================
        case 'gate_in_smart': {
            cidp_enforce_api_capability('gate_ops', 'Gate-In Kontainer');
            echo json_encode(cidp_execute_gate_in_core($pdo, $in, $lagSuffix));
            break;
        }

        // =====================================================================
        // 2A-SCAN. PEMINDAIAN KAMERA BARCODE/QR GATE IN & GATE OUT
        // =====================================================================
        case 'gate_barcode_scan': {
            cidp_enforce_api_capability('gate_ops', 'Scan Barcode Gate');
            $rawCode  = strtoupper(trim((string)($in['barcode'] ?? $in['scan_code'] ?? $in['code'] ?? '')));
            $reqLane  = strtoupper(trim((string)($in['gate_lane'] ?? $in['lane_id'] ?? '')));
            if ($reqLane === 'AUTO') { $reqLane = ''; }
            $reqMode  = strtoupper(trim((string)($in['scan_mode'] ?? 'IN')));
            $scanSrc  = strtoupper(trim((string)($in['scan_source'] ?? 'CAMERA')));
            $scanMode = ($reqMode === 'OUT' || strpos($reqLane, 'OUT-') === 0) ? 'OUT' : 'IN';

            if ($rawCode === '') {
                http_response_code(422);
                echo json_encode([
                    'success'        => false,
                    'locked'         => false,
                    'direction'      => $scanMode,
                    'blocked_reason' => 'EMPTY_CODE',
                    'message'        => 'Kode barcode/QR kosong. Arahkan kamera ke tiket Gate Pass terlebih dahulu.',
                ]);
                break;
            }

            // Ekstrak kode Pre-Gate (PG-...), Appointment (APT-...), EIR (EIR-...), atau nomor kontainer/plat dari payload barcode/QR
            $token = $rawCode;
            if (preg_match('/(PG-[A-Z0-9-]+)/', $rawCode, $mPg)) {
                $token = $mPg[1];
            } elseif (preg_match('/(APT-[A-Z0-9-]+)/', $rawCode, $mApt)) {
                $token = $mApt[1];
            } elseif (preg_match('/(EIR-[A-Z0-9-]+)/', $rawCode, $mEir)) {
                $token = $mEir[1];
            } elseif (strpos($rawCode, '|') !== false) {
                $parts = array_values(array_filter(array_map('trim', explode('|', $rawCode)), fn($v) => $v !== '' && $v !== 'CIDP'));
                if (!empty($parts[0])) {
                    $token = $parts[0];
                }
            }

            // Jika scan dilakukan pada Mode IN dengan lajur AUTO (user langsung scan keluar tanpa pindah toggle),
            // otomatis arahkan ke Gate-Out ONLY jika truk tiket tersebut SUDAH berstatus fisik 'at_gate' (siklus yard/CFS selesai & siap keluar).
            if ($scanMode === 'IN' && $reqLane === '') {
                $tokNoSpAuto = str_replace(' ', '', $token);
                $stAutoPa = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(pre_gate_code) = ? OR UPPER(container_number) = ? OR UPPER(truck_plate) = ? OR REPLACE(UPPER(truck_plate), ' ', '') = ? ORDER BY (UPPER(pre_gate_code) = ?) DESC, (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, cycle_no DESC, id DESC LIMIT 1");
                $stAutoPa->execute([$token, $token, $token, $tokNoSpAuto, $token]);
                $autoPa = $stAutoPa->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($autoPa && $autoPa['status'] === 'ARRIVED' && empty($autoPa['gate_out_completed_at'])) {
                    $autoPlt = strtoupper(trim((string)($autoPa['truck_plate'] ?? '')));
                    $autoCtr = strtoupper(trim((string)($autoPa['container_number'] ?? '')));
                    $autoPltNs = str_replace(' ', '', $autoPlt);
                    $stAutoTrk = $pdo->prepare("SELECT id, status FROM trucks
                        WHERE status = 'at_gate'
                          AND ((? <> '' AND (UPPER(license_plate) = ? OR REPLACE(UPPER(license_plate), ' ', '') = ?))
                               OR (? <> '' AND UPPER(container_number) = ?))
                        ORDER BY id DESC LIMIT 1");
                    $stAutoTrk->execute([$autoPlt, $autoPlt, $autoPltNs, $autoCtr, $autoCtr]);
                    if ($stAutoTrk->fetch(PDO::FETCH_ASSOC)) {
                        $scanMode = 'OUT';
                    }
                } elseif (!$autoPa) {
                    $stAutoTrkOnly = $pdo->prepare("SELECT id FROM trucks
                        WHERE status = 'at_gate'
                          AND (UPPER(container_number) = ? OR UPPER(license_plate) = ? OR REPLACE(UPPER(license_plate), ' ', '') = ?)
                        ORDER BY id DESC LIMIT 1");
                    $stAutoTrkOnly->execute([$token, $token, $tokNoSpAuto]);
                    if ($stAutoTrkOnly->fetch(PDO::FETCH_ASSOC)) {
                        $scanMode = 'OUT';
                    }
                }
            }

            if ($scanMode === 'OUT') {
                // Helper internal pencari truk aktif di terminal (STRICT: exclude 'scheduled' & 'gate_out', termasuk Drop-Off yang container_number=NULL)
                $findActiveOutTruck = static function (PDO $pdo, string $pltRef, string $ctrRef): ?array {
                    $pClean = strtoupper(trim($pltRef));
                    $cClean = strtoupper(trim($ctrRef));
                    if ($pClean !== '') {
                        $pNs = str_replace(' ', '', $pClean);
                        $st = $pdo->prepare("SELECT * FROM trucks
                            WHERE status IN ('at_gate', 'in_yard', 'loading', 'queuing')
                              AND (UPPER(license_plate) = ? OR REPLACE(UPPER(license_plate), ' ', '') = ?)
                            ORDER BY FIELD(status, 'at_gate', 'in_yard', 'loading', 'queuing'), (gate_out_approved = 1) DESC, id DESC LIMIT 1");
                        $st->execute([$pClean, $pNs]);
                        if ($hit = $st->fetch(PDO::FETCH_ASSOC)) {
                            return $hit;
                        }
                    }
                    if ($cClean !== '') {
                        $stC = $pdo->prepare("SELECT * FROM trucks
                            WHERE status IN ('at_gate', 'in_yard', 'loading', 'queuing')
                              AND UPPER(container_number) = ?
                            ORDER BY FIELD(status, 'at_gate', 'in_yard', 'loading', 'queuing'), (gate_out_approved = 1) DESC, id DESC LIMIT 1");
                        $stC->execute([$cClean]);
                        if ($hit = $stC->fetch(PDO::FETCH_ASSOC)) {
                            return $hit;
                        }
                        // Jika truk Drop-Off sudah Lift-Off (container_number = NULL), cocokkan lewat preadvice ARRIVED aktif / EIR IN / destination
                        $stViaPa = $pdo->prepare("SELECT t.* FROM trucks t
                            INNER JOIN preadvice p ON UPPER(p.truck_plate) = UPPER(t.license_plate)
                            WHERE t.status IN ('at_gate', 'in_yard', 'loading', 'queuing')
                              AND UPPER(p.container_number) = ?
                              AND p.status = 'ARRIVED'
                              AND p.gate_out_completed_at IS NULL
                            ORDER BY FIELD(t.status, 'at_gate', 'in_yard', 'loading', 'queuing'), (t.gate_out_approved = 1) DESC, t.id DESC LIMIT 1");
                        $stViaPa->execute([$cClean]);
                        if ($hit = $stViaPa->fetch(PDO::FETCH_ASSOC)) {
                            return $hit;
                        }
                        $stViaEir = $pdo->prepare("SELECT t.* FROM trucks t
                            INNER JOIN gate_eir ge ON UPPER(ge.truck_plate) = UPPER(t.license_plate)
                            WHERE t.status IN ('at_gate', 'in_yard', 'loading', 'queuing')
                              AND ge.direction = 'IN'
                              AND UPPER(ge.container_number) = ?
                            ORDER BY FIELD(t.status, 'at_gate', 'in_yard', 'loading', 'queuing'), ge.id DESC, t.id DESC LIMIT 1");
                        $stViaEir->execute([$cClean]);
                        if ($hit = $stViaEir->fetch(PDO::FETCH_ASSOC)) {
                            return $hit;
                        }
                        $stViaDest = $pdo->prepare("SELECT * FROM trucks
                            WHERE status IN ('at_gate', 'in_yard', 'loading', 'queuing')
                              AND UPPER(COALESCE(destination, '')) LIKE CONCAT('%', ?, '%')
                            ORDER BY FIELD(status, 'at_gate', 'in_yard', 'loading', 'queuing'), id DESC LIMIT 1");
                        $stViaDest->execute([$cClean]);
                        if ($hit = $stViaDest->fetch(PDO::FETCH_ASSOC)) {
                            return $hit;
                        }
                    }
                    return null;
                };

                // Dukungan penuh scan keluar lewat Kode PG-..., APT-..., EIR-..., Nomor Kontainer, maupun Plat Truk
                $paOut = null;
                $aptOut = null;
                $eirOutLookup = null;
                if (strpos($token, 'APT-') === 0) {
                    $stApt = $pdo->prepare("SELECT * FROM truck_appointments WHERE UPPER(appointment_code) = ? ORDER BY id DESC LIMIT 1");
                    $stApt->execute([$token]);
                    $aptOut = $stApt->fetch(PDO::FETCH_ASSOC) ?: null;
                } elseif (strpos($token, 'EIR-') === 0) {
                    $stEirL = $pdo->prepare("SELECT * FROM gate_eir WHERE UPPER(eir_number) = ? ORDER BY id DESC LIMIT 1");
                    $stEirL->execute([$token]);
                    $eirOutLookup = $stEirL->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if (strpos($token, 'PG-') === 0) {
                    $stFindOut = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(pre_gate_code) = ? ORDER BY cycle_no DESC, id DESC LIMIT 1");
                    $stFindOut->execute([$token]);
                    $paOut = $stFindOut->fetch(PDO::FETCH_ASSOC) ?: null;
                } else {
                    $lookupCtr = $aptOut
                        ? strtoupper(trim((string)($aptOut['container_number'] ?? $token)))
                        : ($eirOutLookup ? strtoupper(trim((string)($eirOutLookup['container_number'] ?? $token))) : $token);
                    $lookupPlt = $aptOut
                        ? strtoupper(trim((string)($aptOut['truck_plate'] ?? $token)))
                        : ($eirOutLookup ? strtoupper(trim((string)($eirOutLookup['truck_plate'] ?? $token))) : $token);
                    $lookupPltNoSp = str_replace(' ', '', $lookupPlt);
                    $stOutCtr = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(container_number) = ? OR UPPER(truck_plate) = ? OR REPLACE(UPPER(truck_plate), ' ', '') = ? ORDER BY (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, (status = 'ARRIVED') DESC, cycle_no DESC, id DESC LIMIT 1");
                    $stOutCtr->execute([$lookupCtr, $lookupPlt, $lookupPltNoSp]);
                    $paOut = $stOutCtr->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                $outCtrRef = strtoupper(trim((string)($paOut['container_number'] ?? ($aptOut['container_number'] ?? ($eirOutLookup['container_number'] ?? '')))));
                $outPltRef = strtoupper(trim((string)($paOut['truck_plate'] ?? ($aptOut['truck_plate'] ?? ($eirOutLookup['truck_plate'] ?? '')))));
                $tokNoSp   = str_replace(' ', '', $token);
                if ($outCtrRef === '' && $outPltRef === '') {
                    $chkCtr = $pdo->prepare("SELECT container_number FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
                    $chkCtr->execute([$token]);
                    if ($cHit = $chkCtr->fetchColumn()) {
                        $outCtrRef = strtoupper((string)$cHit);
                    } else {
                        $chkTrkAny = $pdo->prepare("SELECT license_plate, container_number FROM trucks WHERE UPPER(license_plate) = ? OR REPLACE(UPPER(license_plate), ' ', '') = ? ORDER BY (status IN ('at_gate','in_yard','loading','queuing')) DESC, id DESC LIMIT 1");
                        $chkTrkAny->execute([$token, $tokNoSp]);
                        if ($tHit = $chkTrkAny->fetch(PDO::FETCH_ASSOC)) {
                            $outPltRef = strtoupper(trim((string)($tHit['license_plate'] ?? '')));
                            $outCtrRef = strtoupper(trim((string)($tHit['container_number'] ?? '')));
                        }
                    }
                }

                // Cek apakah truk aktif masih ada di terminal (jika scan non-PG & punya kontainer, utamakan truk aktif yg benar-benar sedang memegang proses kontainer tsb)
                $activeOutTrk = null;
                if (strpos($token, 'PG-') !== 0 && $outCtrRef !== '' && $token === $outCtrRef) {
                    $activeOutTrk = $findActiveOutTruck($pdo, '', $outCtrRef);
                    if (!$activeOutTrk && $outPltRef !== '') {
                        $activeOutTrk = $findActiveOutTruck($pdo, $outPltRef, $outCtrRef);
                    }
                } else {
                    $activeOutTrk = $findActiveOutTruck($pdo, $outPltRef, $outCtrRef);
                }

                // Jika PG- lama (Siklus #1) sudah Gate-Out namun kontainer yang sama sudah masuk ulang pada Siklus #2+ (ARRIVED & gate_out_completed_at IS NULL),
                // promosikan otomatis ke tiket Siklus aktif agar stiker PG- awal tetap valid saat Scan Gate-Out Siklus berulang!
                if ($paOut && !empty($paOut['gate_out_completed_at']) && $outCtrRef !== '') {
                    $stActiveCycPa = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(container_number) = ? AND status = 'ARRIVED' AND gate_out_completed_at IS NULL ORDER BY cycle_no DESC, id DESC LIMIT 1");
                    $stActiveCycPa->execute([$outCtrRef]);
                    $cycActPa = $stActiveCycPa->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($cycActPa) {
                        $paOut     = $cycActPa;
                        $outPltRef = strtoupper(trim((string)($paOut['truck_plate'] ?? $outPltRef)));
                        if (!$activeOutTrk) {
                            $activeOutTrk = $findActiveOutTruck($pdo, $outPltRef, $outCtrRef);
                        }
                    }
                }

                // Selaraskan kembali $paOut ke tiket ARRIVED milik truk aktif yang sebenarnya jika $paOut sebelumnya mengarah ke tiket SCHEDULED lain
                if ($activeOutTrk && $paOut && $paOut['status'] === 'SCHEDULED') {
                    $actPltKey = strtoupper(trim((string)($activeOutTrk['license_plate'] ?? '')));
                    $stFixPa = $pdo->prepare("SELECT * FROM preadvice WHERE status = 'ARRIVED' AND gate_out_completed_at IS NULL AND (UPPER(truck_plate) = ? OR (? <> '' AND UPPER(container_number) = ?)) ORDER BY (UPPER(truck_plate) = ?) DESC, cycle_no DESC, id DESC LIMIT 1");
                    $stFixPa->execute([$actPltKey, $outCtrRef, $outCtrRef, $actPltKey]);
                    if ($fixedPa = $stFixPa->fetch(PDO::FETCH_ASSOC)) {
                        $paOut = $fixedPa;
                        $outPltRef = strtoupper(trim((string)($paOut['truck_plate'] ?? $actPltKey)));
                    } elseif (strtoupper(trim((string)($paOut['truck_plate'] ?? ''))) !== $actPltKey) {
                        $paOut = null;
                    }
                }

                if (!$paOut && !$aptOut && $outCtrRef === '' && $outPltRef === '') {
                    http_response_code(404);
                    echo json_encode([
                        'success'        => false,
                        'locked'         => false,
                        'direction'      => 'OUT',
                        'blocked_reason' => 'NOT_FOUND',
                        'scanned_code'   => $token,
                        'message'        => "Kode '{$token}' tidak ditemukan di daftar Pre-Gate, Appointment, maupun armada aktif terminal.",
                    ]);
                    break;
                }

                // Tolak jika tiket tersebut belum pernah Gate-In sama sekali
                if ($paOut && $paOut['status'] === 'SCHEDULED' && !$activeOutTrk) {
                    http_response_code(409);
                    echo json_encode([
                        'success'          => false,
                        'locked'           => false,
                        'direction'        => 'OUT',
                        'blocked_reason'   => 'NOT_GATED_IN_YET',
                        'pre_gate_code'    => $paOut['pre_gate_code'],
                        'container_number' => $paOut['container_number'],
                        'truck_plate'      => $paOut['truck_plate'],
                        'cycle_no'         => (int)($paOut['cycle_no'] ?? 1),
                        'status'           => $paOut['status'],
                        'message'          => "BELUM MASUK GATE-IN: Tiket {$paOut['pre_gate_code']} ({$paOut['container_number']}) masih berstatus SCHEDULED dan belum dipindai di Gate-In! Pindai di Mode Masuk (IN) terlebih dahulu.",
                    ]);
                    break;
                }

                if ($paOut && in_array($paOut['status'], ['HOLD_ANOMALY', 'REJECTED'], true)) {
                    http_response_code(409);
                    echo json_encode([
                        'success'          => false,
                        'locked'           => true,
                        'direction'        => 'OUT',
                        'blocked_reason'   => $paOut['status'],
                        'pre_gate_code'    => $paOut['pre_gate_code'],
                        'container_number' => $paOut['container_number'],
                        'truck_plate'      => $paOut['truck_plate'],
                        'cycle_no'         => (int)($paOut['cycle_no'] ?? 1),
                        'status'           => $paOut['status'],
                        'message'          => "TIKET DITAHAN/DITOLAK ({$paOut['status']}): Tiket {$paOut['pre_gate_code']} tidak dapat melakukan Gate-Out.",
                    ]);
                    break;
                }

                // Kunci Anti-Double-Scan Gate-Out: jika sudah selesai Gate-Out pada tiket/appointment ini & tidak ada truk aktif baru
                $alreadyOutPg  = ($paOut && !empty($paOut['gate_out_completed_at']) && !$activeOutTrk);
                $alreadyOutApt = ($aptOut && ($aptOut['status'] ?? '') === 'COMPLETED' && !$activeOutTrk);
                $lastDoneTrkTime = null;
                if (!$alreadyOutPg && !$alreadyOutApt && !$activeOutTrk && ($outPltRef !== '' || $outCtrRef !== '')) {
                    $stPrevOut = $pdo->prepare("SELECT gate_out_time FROM trucks WHERE (UPPER(license_plate) = ? OR (? <> '' AND UPPER(container_number) = ?)) AND status = 'gate_out' ORDER BY id DESC LIMIT 1");
                    $stPrevOut->execute([$outPltRef ?: '__NONE__', $outCtrRef, $outCtrRef]);
                    $lastDoneTrkTime = $stPrevOut->fetchColumn() ?: null;
                }
                if ($alreadyOutPg || $alreadyOutApt || $lastDoneTrkTime) {
                    $outDoneAt = $paOut['gate_out_completed_at'] ?? ($aptOut['completed_at'] ?? $lastDoneTrkTime);
                    $outTimeFmt = $outDoneAt ? date('d M Y H:i:s', strtotime((string)$outDoneAt)) . ' WIB' : '-';
                    $refLbl = $paOut['pre_gate_code'] ?? ($aptOut['appointment_code'] ?? ($outCtrRef ?: $outPltRef));
                    http_response_code(409);
                    echo json_encode([
                        'success'          => false,
                        'locked'           => true,
                        'direction'        => 'OUT',
                        'blocked_reason'   => 'ALREADY_GATED_OUT',
                        'pre_gate_code'    => $refLbl,
                        'container_number' => $outCtrRef ?: '-',
                        'truck_plate'      => $outPltRef ?: '-',
                        'cycle_no'         => (int)($paOut['cycle_no'] ?? 1),
                        'status'           => 'GATE_OUT_COMPLETED',
                        'scanned_at'       => $outTimeFmt,
                        'message'          => "BARCODE TERKUNCI (SUDAH GATE-OUT): Tiket {$refLbl} ({$outCtrRef} / {$outPltRef}) sudah menyelesaikan Gate-Out pada {$outTimeFmt} dan tidak dapat dipindai ulang sebelum siklus berulang dari awal.",
                    ]);
                    break;
                }

                // Tentukan mode keluar otomatis dari kondisi truk / muatan
                $matchedPgId = 0;
                $matchedPgCode = $aptOut['appointment_code'] ?? $token;
                if ($paOut) {
                    $paPltUp = strtoupper(trim((string)($paOut['truck_plate'] ?? '')));
                    $actPltUp = $activeOutTrk ? strtoupper(trim((string)($activeOutTrk['license_plate'] ?? ''))) : '';
                    if (!$activeOutTrk || $paPltUp === $actPltUp || ($paOut['status'] === 'ARRIVED' && empty($paOut['gate_out_completed_at']))) {
                        $matchedPgId = (int)($paOut['id'] ?? 0);
                        $matchedPgCode = (string)($paOut['pre_gate_code'] ?? $matchedPgCode);
                    } else {
                        $matchedPgCode = $actPltUp ?: $matchedPgCode;
                    }
                }
                $outPayload = [
                    'gate_out_lane' => $reqLane,
                    'scan_source'   => $scanSrc,
                    'pre_gate_id'   => $matchedPgId,
                    'pre_gate_code' => $matchedPgCode,
                ];
                if ($activeOutTrk) {
                    $isLclPuActive = (($activeOutTrk['mission_type'] ?? '') === 'lcl_pickup');
                    $isDropActive  = (($activeOutTrk['job_type'] ?? 'drop_off') === 'drop_off');
                    $outPayload['truck_plate'] = strtoupper(trim((string)$activeOutTrk['license_plate']));
                    $savedScanOutLane = strtoupper(trim((string)($activeOutTrk['gate_out_lane'] ?? '')));
                    if ($isDropActive || $isLclPuActive) {
                        $outPayload['exit_mode'] = 'EMPTY_CHASSIS';
                        $outPayload['container_number'] = $isLclPuActive ? (string)($activeOutTrk['container_number'] ?? '') : '';
                        if ($reqLane === '') {
                            $outPayload['gate_out_lane'] = $savedScanOutLane !== ''
                                ? $savedScanOutLane
                                : cidp_pick_gate_lane($pdo, 'OUT', [
                                    'cargo_type'        => $isLclPuActive ? 'lcl' : 'empty',
                                    'block'             => $isLclPuActive ? 'CFS' : 'EMPTY',
                                    'job_type'          => $isLclPuActive ? 'pick_up' : 'drop_off',
                                    'empty_chassis_out' => !$isLclPuActive,
                                ]);
                        }
                    } else {
                        $outPayload['exit_mode'] = 'PICKUP_CONTAINER';
                        $outPayload['container_number'] = strtoupper(trim((string)($activeOutTrk['container_number'] ?: $outCtrRef)));
                        if ($reqLane === '' && $savedScanOutLane !== '') {
                            $outPayload['gate_out_lane'] = $savedScanOutLane;
                        }
                    }
                } else {
                    $outPayload['container_number'] = $outCtrRef;
                    $outPayload['truck_plate']      = $outPltRef;
                    $outPayload['exit_mode']        = 'AUTO';
                }

                try {
                    $resOut = cidp_execute_gate_out_core($pdo, $outPayload, $lagSuffix);
                } catch (Exception $outEx) {
                    $evalOut = cidp_evaluate_gate_out_clearance($pdo, [
                        'truck_id'         => (int)($activeOutTrk['id'] ?? 0),
                        'truck_plate'      => $outPayload['truck_plate'] ?? '',
                        'container_number' => $outCtrRef ?: ($outPayload['container_number'] ?? ''),
                        'exit_mode'        => $outPayload['exit_mode'] ?? 'AUTO',
                        'pre_gate_id'      => (int)($outPayload['pre_gate_id'] ?? 0),
                        'check_approval'   => true,
                    ]);
                    $blockedCode = !empty($evalOut['blocked_reason']) ? $evalOut['blocked_reason'] : 'PROCESS_NOT_COMPLETED';
                    http_response_code(409);
                    echo json_encode([
                        'success'           => false,
                        'locked'            => false,
                        'direction'         => 'OUT',
                        'blocked_reason'    => $blockedCode,
                        'billing_paid'      => $evalOut['billing_paid'] ?? true,
                        'unpaid_count'      => $evalOut['unpaid_count'] ?? 0,
                        'unpaid_amount'     => $evalOut['unpaid_amount'] ?? 0,
                        'unpaid_invoices'   => $evalOut['unpaid_invoices'] ?? [],
                        'gate_out_approved' => $evalOut['gate_out_approved'] ?? false,
                        'customs_ok'        => $evalOut['customs_ok'] ?? true,
                        'do_ok'             => $evalOut['do_ok'] ?? true,
                        'can_approve'       => $evalOut['can_approve'] ?? false,
                        'ref_containers'    => $evalOut['ref_containers'] ?? [],
                        'reasons'           => $evalOut['reasons'] ?? [$outEx->getMessage()],
                        'pre_gate_code'     => $paOut['pre_gate_code'] ?? ($aptOut['appointment_code'] ?? $token),
                        'container_number'  => $outCtrRef ?: '-',
                        'truck_plate'       => $outPayload['truck_plate'] ?: '-',
                        'cycle_no'          => (int)($paOut['cycle_no'] ?? 1),
                        'status'            => $blockedCode === 'PROCESS_NOT_COMPLETED' ? 'IN_PROCESS_HOLD' : $blockedCode,
                        'scanned_at'        => !empty($paOut['gate_in_scanned_at']) ? date('d M Y H:i:s', strtotime($paOut['gate_in_scanned_at'])) . ' WIB' : '-',
                        'message'           => $outEx->getMessage(),
                    ]);
                    break;
                }

                $resOut['cycle_no']    = (int)($paOut['cycle_no'] ?? 1);
                $resOut['scan_source'] = $scanSrc;
                $resOut['message']     = "Scan Gate-Out " . ($resOut['pre_gate_code'] ?: $token) . " (Siklus #{$resOut['cycle_no']}) SUKSES & TERKUNCI PENUH! " . $resOut['message'];
                echo json_encode($resOut);
                break;
            }

            $stFind = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(pre_gate_code) = ? ORDER BY cycle_no DESC, id DESC LIMIT 1");
            $stFind->execute([$token]);
            $pa = $stFind->fetch(PDO::FETCH_ASSOC) ?: null;

            if (!$pa) {
                $stByCtr = $pdo->prepare("SELECT * FROM preadvice WHERE UPPER(container_number) = ? OR UPPER(truck_plate) = ? ORDER BY (status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0) DESC, cycle_no DESC, id DESC LIMIT 1");
                $stByCtr->execute([$token, $token]);
                $pa = $stByCtr->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if (!$pa) {
                http_response_code(404);
                echo json_encode([
                    'success'        => false,
                    'locked'         => false,
                    'blocked_reason' => 'NOT_FOUND',
                    'scanned_code'   => $token,
                    'message'        => "Barcode '{$token}' tidak terdaftar pada antrean Pre-Advice / Gate Pass CIDP.",
                ]);
                break;
            }

            $recycledNotice = '';
            $isLocked = ((int)($pa['gate_scan_locked'] ?? 0) === 1 || $pa['status'] !== 'SCHEDULED');

            if ($isLocked) {
                // Cek apakah kontainer sudah menuntaskan siklus lama & berulang ke awal (Siklus baru SCHEDULED + containers = expected)
                $canRecycle = false;
                if ($pa['status'] === 'ARRIVED' || (int)($pa['gate_scan_locked'] ?? 0) === 1) {
                    $stAnomChk = $pdo->prepare("SELECT COUNT(*) FROM preadvice WHERE container_number = ? AND status = 'HOLD_ANOMALY'");
                    $stAnomChk->execute([$pa['container_number']]);
                    $hasHold = (int)$stAnomChk->fetchColumn() > 0;

                    if (!$hasHold) {
                        $stNextCyc = $pdo->prepare("SELECT p.* FROM preadvice p
                            JOIN containers c ON c.container_number = p.container_number
                            WHERE p.container_number = ?
                              AND p.status = 'SCHEDULED'
                              AND COALESCE(p.gate_scan_locked, 0) = 0
                              AND p.cycle_no > ?
                              AND c.status = 'expected'
                            ORDER BY p.cycle_no DESC, p.id DESC LIMIT 1");
                        $stNextCyc->execute([$pa['container_number'], (int)($pa['cycle_no'] ?? 1)]);
                        $nextPa = $stNextCyc->fetch(PDO::FETCH_ASSOC) ?: null;
                        if ($nextPa) {
                            $recycledNotice = "Siklus berulang terdeteksi (dari {$pa['pre_gate_code']} Siklus #" . (int)($pa['cycle_no'] ?? 1) . " -> lanjut {$nextPa['pre_gate_code']} Siklus #" . (int)($nextPa['cycle_no'] ?? 2) . ").";
                            $pa = $nextPa;
                            $canRecycle = true;
                        }
                    }
                }

                if (!$canRecycle) {
                    $scanTimeStr = !empty($pa['gate_in_scanned_at'])
                        ? date('d M Y H:i:s', strtotime($pa['gate_in_scanned_at'])) . ' WIB'
                        : (!empty($pa['arrived_at']) ? date('d M Y H:i:s', strtotime($pa['arrived_at'])) . ' WIB' : null);

                    if ($pa['status'] === 'HOLD_ANOMALY') {
                        $reasonCode = 'HOLD_ANOMALY';
                        $msg = "INTERLOCK GATE: Tiket {$pa['pre_gate_code']} ({$pa['container_number']}) berstatus HOLD ANOMALI ({$pa['anomaly_code']}). Selesaikan di SOP Klinik Pre-Advice terlebih dahulu.";
                    } elseif ($pa['status'] === 'REJECTED') {
                        $reasonCode = 'REJECTED';
                        $msg = "DITOLAK PERMANEN: Tiket {$pa['pre_gate_code']} ({$pa['truck_plate']}) berstatus PUTAR BALIK (BA: " . ($pa['ba_number'] ?: '-') . ") dan terkunci.";
                    } else {
                        $reasonCode = 'ALREADY_SCANNED';
                        $msg = "BARCODE TERKUNCI (ANTI-DOUBLE-SCAN): Tiket {$pa['pre_gate_code']} ({$pa['container_number']} / {$pa['truck_plate']}) pada Siklus #" . (int)($pa['cycle_no'] ?? 1) . " SUDAH DIPINDAI & MASUK" . ($scanTimeStr ? " pada {$scanTimeStr}" : '') . ". Tidak dapat dipindai ulang sebelum siklus selesai dan berulang dari awal.";
                    }

                    http_response_code(409);
                    echo json_encode([
                        'success'          => false,
                        'locked'           => true,
                        'blocked_reason'   => $reasonCode,
                        'pre_gate_code'    => $pa['pre_gate_code'],
                        'container_number' => $pa['container_number'],
                        'truck_plate'      => $pa['truck_plate'],
                        'cycle_no'         => (int)($pa['cycle_no'] ?? 1),
                        'status'           => $pa['status'],
                        'scanned_at'       => $scanTimeStr,
                        'message'          => $msg,
                    ]);
                    break;
                }
            }

            // Cek anomali aktif pada tiket SCHEDULED sebelum membuka palang
            $isResolved = (($pa['resolution_status'] ?? 'NONE') === 'OVERRIDDEN_APPROVED');
            if (!$isResolved && !empty($pa['anomaly_code'])) {
                $pdo->prepare("UPDATE preadvice SET status = 'HOLD_ANOMALY', action_recorded_at = NOW() WHERE id = ? AND status = 'SCHEDULED'")->execute([$pa['id']]);
                http_response_code(409);
                echo json_encode([
                    'success'          => false,
                    'locked'           => true,
                    'blocked_reason'   => 'ANOMALY_INTERLOCK',
                    'pre_gate_code'    => $pa['pre_gate_code'],
                    'container_number' => $pa['container_number'],
                    'truck_plate'      => $pa['truck_plate'],
                    'cycle_no'         => (int)($pa['cycle_no'] ?? 1),
                    'status'           => 'HOLD_ANOMALY',
                    'message'          => "INTERLOCK ANOMALI ({$pa['anomaly_code']}): Tiket {$pa['pre_gate_code']} ({$pa['container_number']}) ditahan di gerbang — {$pa['anomaly_title']}. Selesaikan via SOP di Pre-Advice.",
                ]);
                break;
            }

            // Susun payload resmi dari tiket Pre-Advice untuk eksekusi Gate-In lengkap
            $stCtrMeta = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stCtrMeta->execute([$pa['container_number']]);
            $ctrMeta = $stCtrMeta->fetch(PDO::FETCH_ASSOC) ?: [];

            $flowDir = strtoupper(trim((string)($pa['flow_direction'] ?? ($ctrMeta['flow_direction'] ?? ''))));
            if ($flowDir === '') {
                $flowDir = (($pa['cargo_type'] ?? '') === 'empty') ? 'EMPTY_RETURN' : 'IMPORT_FULL';
            }
            $cargoType = strtolower(trim((string)($pa['cargo_type'] ?? ($ctrMeta['cargo_type'] ?? 'dry'))));
            if ($cargoType === 'lcl' && ($pa['job_type'] ?? '') === 'pick_up') {
                $cargoType = 'lcl_pickup';
            }
            $vgmVal = (float)($pa['actual_weight_kg'] ?: ($pa['declared_weight_kg'] ?: ($ctrMeta['gross_weight_kg'] ?? 24500)));
            $sealVal = trim((string)($pa['seal_number'] ?: ($ctrMeta['seal_number'] ?? '')));
            if ($flowDir === 'EXPORT_FULL' && strlen($sealVal) < 4) {
                $sealVal = 'SL-EXP-' . substr(str_replace('-', '', $pa['pre_gate_code']), -5);
            }

            // Kunci baris secara atomik agar request ganda bersamaan (concurrent scan) tidak bisa lolos dua kali
            $stClaim = $pdo->prepare("UPDATE preadvice SET gate_scan_locked = 1 WHERE id = ? AND status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0");
            $stClaim->execute([(int)$pa['id']]);
            if ($stClaim->rowCount() === 0) {
                http_response_code(409);
                echo json_encode([
                    'success'          => false,
                    'locked'           => true,
                    'blocked_reason'   => 'ALREADY_SCANNED',
                    'pre_gate_code'    => $pa['pre_gate_code'],
                    'container_number' => $pa['container_number'],
                    'truck_plate'      => $pa['truck_plate'],
                    'cycle_no'         => (int)($pa['cycle_no'] ?? 1),
                    'status'           => 'ARRIVED',
                    'message'          => "BARCODE TERKUNCI (ANTI-DOUBLE-SCAN): Tiket {$pa['pre_gate_code']} sedang atau sudah dipindai masuk dan tidak dapat dipindai ulang.",
                ]);
                break;
            }

            try {
                $resGateIn = cidp_execute_gate_in_core($pdo, [
                    'pre_gate_id'           => (int)$pa['id'],
                    'pre_gate_code'         => $pa['pre_gate_code'],
                    'container_number'      => $pa['container_number'],
                    'ocr_container_number'  => $pa['container_number'],
                    'truck_plate'           => $pa['truck_plate'],
                    'flow_direction'        => $flowDir,
                    'cargo_type'            => $cargoType,
                    'arrival_mode'          => $pa['arrival_mode'] ?? 'TRUCK',
                    'booking_bl_number'     => $pa['booking_bl_number'] ?? $pa['do_number'] ?? $ctrMeta['booking_bl_number'] ?? '',
                    'seal_number'           => $sealVal,
                    'vgm_weight_kg'         => $vgmVal,
                    'gate_lane'             => $reqLane,
                    'job_type'              => $pa['job_type'] ?? 'drop_off',
                    'driver_name'           => $pa['driver_name'] ?? 'Pengemudi Terdaftar',
                    'scan_source'           => $scanSrc,
                    'shipping_line'         => $pa['shipping_line'] ?? $pa['owner_company'] ?? 'Maersk Line',
                    'allow_preclaimed_lock' => true,
                ], $lagSuffix);
            } catch (Throwable $scanEx) {
                $pdo->prepare("UPDATE preadvice SET gate_scan_locked = 0 WHERE id = ? AND status = 'SCHEDULED'")->execute([(int)$pa['id']]);
                throw $scanEx;
            }

            $resGateIn['recycled_notice'] = $recycledNotice;
            $resGateIn['scan_source']     = $scanSrc;
            if ($recycledNotice !== '') {
                $resGateIn['message'] = $recycledNotice . ' ' . $resGateIn['message'];
            } else {
                $resGateIn['message'] = "Scan Barcode {$pa['pre_gate_code']} (Siklus #" . (int)($pa['cycle_no'] ?? 1) . ") SUKSES & TERKUNCI! " . $resGateIn['message'];
            }
            echo json_encode($resGateIn);
            break;
        }

        // =====================================================================
        // 2B. GATE-IN TRUK PENJEMPUT (MASUK MEMBAWA CHASSIS KOSONG!)
        // =====================================================================
        case 'gate_in_pickup_chassis': {
            echo json_encode(cidp_execute_pickup_chassis_gate_in_core($pdo, $in, $lagSuffix));
            break;
        }

        case 'gate_out_smart': {
            cidp_enforce_api_capability('gate_ops', 'Gate-Out Kontainer');
            echo json_encode(cidp_execute_gate_out_core($pdo, $in, $lagSuffix));
            break;
        }

        // =====================================================================
        // 3. WORK ORDER ALAT BERAT (UNLOADING -> TRUK ANTAR PULANG KOSONG | LOADING -> NAIK KE TRUK JEMPUT)
        // =====================================================================
        case 'execute_work_order': {
            $woId    = (int)($in['wo_id'] ?? 0);
            $eqIdIn  = trim((string)($in['equipment_id'] ?? ''));
            $opNmIn  = trim((string)($in['operator_name'] ?? ''));

            $st = $pdo->prepare("SELECT * FROM work_orders WHERE id = ? LIMIT 1");
            $st->execute([$woId]);
            $wo = $st->fetch(PDO::FETCH_ASSOC);
            if (!$wo) {
                throw new Exception('Work Order tidak ditemukan.');
            }
            $ruleBlk = strtoupper(trim((string)($wo['to_block'] ?: '')));
            if ($ruleBlk === '' || $ruleBlk === 'GATE_OUT') {
                $ruleBlk = strtoupper(explode('-', (string)($wo['from_location'] ?: 'A'))[0]);
            }
            $woResolved = cidp_resolve_block_operator($pdo, $ruleBlk, $eqIdIn !== '' ? $eqIdIn : ($wo['equipment_id'] ?: null), $opNmIn !== '' ? $opNmIn : null);
            $eqId = $woResolved['equipment_id'];
            $opNm = $woResolved['operator_name'];
            $cn = $wo['container_number'];
            $woNoteExtra = '';
            $woBillAmt   = 0.0;

            $cSizeSt = $pdo->prepare("SELECT size_type, cargo_type, block, bay, `row`, tier, consignee_shipper, owner_company, assigned_train_code, flow_direction, load_status, customs_status FROM containers WHERE container_number = ? LIMIT 1");
            $cSizeSt->execute([$cn]);
            $cSizeRow = $cSizeSt->fetch(PDO::FETCH_ASSOC) ?: [];
            $is20Wo   = stripos((string)($cSizeRow['size_type'] ?? ''), '20') !== false;
            $railWoFee = $is20Wo ? 275000.0 : 375000.0;

            if (in_array($wo['wo_type'], ['UNLOAD_TRUCK_TO_YARD', 'UNLOAD_RAIL_TO_YARD', 'SHIFTING_YARD', 'MOVE_TO_INSPECTION', 'MOVE_TO_REPAIR'], true)) {
                $blk  = strtoupper((string)($wo['to_block'] ?: 'A'));
                $bay  = max(1, (int)($wo['to_bay'] ?: 1));
                $row  = max(1, (int)($wo['to_row'] ?: 1));
                $tier = max(1, (int)($wo['to_tier'] ?: 1));
                $vChk = yard_validate_slot($pdo, $blk, $bay, $row, $tier, $cn);
                if (!$vChk['ok']) {
                    $altSlot = yard_find_open_slot($pdo, $blk);
                    $blk  = $altSlot['block'];
                    $bay  = (int)$altSlot['bay'];
                    $row  = (int)$altSlot['row'];
                    $tier = (int)$altSlot['tier'];
                } else {
                    $blk  = $vChk['block'];
                    $bay  = (int)$vChk['bay'];
                    $row  = (int)$vChk['row'];
                    $tier = (int)$vChk['tier'];
                }
                $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ? WHERE container_number = ?")
                    ->execute([$blk, yard_format_coord($bay), yard_format_coord($row), yard_format_coord($tier), $cn]);

                // LOGIKA TRIGGER GATE-OUT: Setelah kontainer diturunkan (UNLOAD_TRUCK_TO_YARD),
                // truk pengantar diarahkan ke antrean tunggu Gate-Out (status = 'at_gate') untuk konfirmasi Trigger Gate-Out!
                if ($wo['wo_type'] === 'UNLOAD_TRUCK_TO_YARD') {
                    cidp_advance_truck_after_yard_op($pdo, $cn, 'drop_off');
                    $woNoteExtra = ' Truk pengantar selesai bongkar & kini menunggu konfirmasi di Trigger Gate-Out (Chassis Kosong).';
                }

                $holdInfo = cidp_recompute_container_holds($pdo, $cn);
                if ($holdInfo['lifecycle_state'] === 'AVAILABLE') {
                    cidp_auto_match_street_turns($pdo, $cn);
                }
                if (strtoupper($blk) === 'REEFER') {
                    $rfAuto = cidp_reefer_auto_plugin($pdo, $cn, ['source' => "Auto Lift-Off {$eqId} -> Blok REEFER"]);
                    if (!empty($rfAuto['socket_id'])) {
                        $woNoteExtra .= " Daya 380V otomatis tercolok di Soket {$rfAuto['socket_id']} (HW-23 aktif).";
                    }
                } elseif (strtoupper($blk) === 'CFS') {
                    $cfsAuto = cidp_cfs_assign_free_ramp_auto($pdo, [
                        'container_number' => $cn,
                        'job_type'         => 'STRIPPING',
                        'source'           => "Auto Lift-Off {$eqId} -> Rampa Gudang CFS",
                    ]);
                    $woNoteExtra .= " Rampa {$cfsAuto['dock_ramp']} ({$cfsAuto['job_number']}) otomatis aktif.";
                } elseif (strtoupper($blk) === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
                    $bufTr = cidp_mark_block_d_rail_buffer($pdo, $cn);
                    $woNoteExtra .= " Masuk Blok D (Buffer KA • {$bufTr}).";
                }
                if ($wo['wo_type'] === 'UNLOAD_RAIL_TO_YARD') {
                    if (($cSizeRow['load_status'] ?? 'FULL') === 'FULL' && ($cSizeRow['customs_status'] ?? '') !== 'SPPB_CLEARED' && function_exists('cidp_apply_ceisa_risk_decision')) {
                        cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'RAIL_UNLOAD_AUTO']);
                        cidp_recompute_container_holds($pdo, $cn);
                    }
                    $srcTrain = strtoupper(trim((string)($wo['train_code'] ?: ($cSizeRow['assigned_train_code'] ?? 'KA 2518'))));
                    cidp_sync_train_loads($pdo);
                    $invNoWo = cidp_accrue_smart_invoice($pdo, $cn, [
                        'billable_party' => $cSizeRow['consignee_shipper'] ?: ($cSizeRow['owner_company'] ?: 'Consignee / Shipper'),
                        'category'       => 'RAIL_UNLOADING',
                        'service_type'   => "Lift-Off Bongkar Gerbong {$srcTrain} ({$cn})",
                        'column'         => 'lolo_amount',
                        'amount'         => $railWoFee,
                    ]);
                    $woBillAmt   = $railWoFee;
                    $woNoteExtra = " Bongkar dari {$srcTrain} oleh {$eqId} + Truk Internal ke {$blk}-B{$bay}-R{$row}-T{$tier} & Invoice {$invNoWo} (Rp " . number_format($railWoFee, 0, ',', '.') . ") terbit.";
                }
            } elseif ($wo['wo_type'] === 'LOAD_YARD_TO_RAIL') {
                if (($cSizeRow['load_status'] ?? 'FULL') === 'FULL' && !in_array(strtoupper((string)($cSizeRow['customs_status'] ?? '')), ['SPPB_CLEARED', 'NPE_ISSUED'], true)) {
                    throw new Exception("DITOLAK — TIDAK DAPAT MUAT KA: Kontainer {$cn} belum berstatus NPE_ISSUED / SPPB_CLEARED Bea Cukai (" . ($cSizeRow['customs_status'] ?? 'PENDING') . ").");
                }
                cidp_assert_no_unresolved_errors($pdo, $cn, 'MUAT KE GERBONG KA', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);

                cidp_ensure_rail_schedules($pdo);
                $reqTrain = strtoupper(trim((string)($wo['train_code'] ?: ($cSizeRow['assigned_train_code'] ?? 'KA 2519'))));
                $stActTr = $pdo->prepare("SELECT * FROM trains WHERE UPPER(COALESCE(direction,'OUTBOUND')) = 'OUTBOUND' AND LOWER(status) IN ('loading','arrived') ORDER BY (UPPER(train_code) = ?) DESC, (arrival_kind = 'EMPTY') DESC, id ASC LIMIT 1");
                $stActTr->execute([$reqTrain]);
                $actTr = $stActTr->fetch(PDO::FETCH_ASSOC);
                if (!$actTr) {
                    throw new Exception("Track-02 masih KOSONG — datangkan Kereta Kosong di halaman Kereta & Manifest atau Peta 3D terlebih dahulu sebelum memuat {$cn}!");
                }
                $dstTrain = strtoupper(trim((string)$actTr['train_code']));
                $totWag = max(1, (int)($actTr['total_wagons'] ?? 8));

                $usedWagons = [];
                $stUsedW = $pdo->prepare("SELECT bay FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = ?");
                $stUsedW->execute([$dstTrain]);
                foreach ($stUsedW->fetchAll(PDO::FETCH_COLUMN) as $wb) {
                    $wn = (int)preg_replace('/\D/', '', (string)$wb);
                    if ($wn >= 1) $usedWagons[$wn] = true;
                }
                $wIdx = 0;
                $foundFree = false;
                for ($w = 1; $w <= $totWag; $w++) {
                    if (empty($usedWagons[$w])) {
                        $wIdx = $w - 1;
                        $foundFree = true;
                        break;
                    }
                }
                if (!$foundFree) {
                    throw new Exception("Seluruh gerbong {$dstTrain} ({$totWag} GD) sudah FULL! Berangkatkan kereta terlebih dahulu.");
                }
                $wagonCode = sprintf('G%02d', $wIdx + 1);
                $oldBlkR  = strtoupper(trim((string)($cSizeRow['block'] ?? 'REEFER')));
                $oldBayR  = max(1, (int)($cSizeRow['bay'] ?? 1));
                $oldRowR  = max(1, (int)($cSizeRow['row'] ?? 1));
                $oldTierR = max(1, (int)($cSizeRow['tier'] ?? 1));

                $pdo->prepare("UPDATE containers SET status = 'on_rail', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', block = 'RAIL', bay = ?, `row` = '1', tier = '1', departure_mode = 'RAIL', assigned_train_code = ? WHERE container_number = ?")
                    ->execute([$wagonCode, $dstTrain, $cn]);
                if ($oldBlkR !== '' && !in_array($oldBlkR, ['YARD', 'GATE', 'OUTSIDE', 'RAIL', 'CFS'], true) && function_exists('cidp_restack_column_after_pickup')) {
                    cidp_restack_column_after_pickup($pdo, $oldBlkR, $oldBayR, $oldRowR, $oldTierR);
                }
                $pdo->prepare("UPDATE trains SET status = 'loading' WHERE id = ?")->execute([$actTr['id']]);
                cidp_sync_train_loads($pdo);
                $invNoWo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $cSizeRow['consignee_shipper'] ?: ($cSizeRow['owner_company'] ?: 'Shipper Ekspor'),
                    'category'       => 'RAIL_LOADING',
                    'service_type'   => "Lift-On Muat Gerbong {$dstTrain} ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $railWoFee,
                ]);
                $woBillAmt   = $railWoFee;
                $woNoteExtra = " Truk internal & {$eqId} selesai muat ke gerbong {$wagonCode} ({$dstTrain}) & Invoice {$invNoWo} (Rp " . number_format($railWoFee, 0, ',', '.') . ") otomatis terbit.";
            } elseif ($wo['wo_type'] === 'LOAD_YARD_TO_TRUCK') {
                // Unplug otomatis soket Reefer 380V normal sebelum diangkat ke atas truk penjemput
                try {
                    $pdo->prepare("UPDATE reefer_telemetry SET status = 'UNPLUGGED' WHERE UPPER(container_number) = ? AND status IN ('NORMAL', 'PLUGGED')")->execute([$cn]);
                } catch (Throwable $e) {}
                cidp_assert_no_unresolved_errors($pdo, $cn, 'LIFT-ON KE TRUK PENJEMPUT', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);

                $oldBlk  = strtoupper(trim((string)($cSizeRow['block'] ?? 'A')));
                $oldBay  = max(1, (int)($cSizeRow['bay'] ?? 1));
                $oldRow  = max(1, (int)($cSizeRow['row'] ?? 1));
                $oldTier = max(1, (int)($cSizeRow['tier'] ?? 1));

                // Angkat kontainer dari slot lapangan ke atas sasis truk (block = 'GATE' agar hilang dari tumpukan 3D blok)
                $pdo->prepare("UPDATE containers SET block = 'GATE', bay = NULL, `row` = NULL, tier = NULL, departure_mode = 'TRUCK' WHERE container_number = ?")
                    ->execute([$cn]);
                if (function_exists('cidp_restack_column_after_pickup')) {
                    cidp_restack_column_after_pickup($pdo, $oldBlk, $oldBay, $oldRow, $oldTier);
                }

                $puOutLane = function_exists('cidp_pick_gate_lane')
                    ? cidp_pick_gate_lane($pdo, 'OUT', ['cargo_type' => $cSizeRow['cargo_type'] ?? 'dry', 'block' => $oldBlk, 'job_type' => 'pick_up'])
                    : 'OUT-01';
                cidp_advance_truck_after_yard_op($pdo, $cn, 'pick_up', ['gate_out_lane' => $puOutLane]);
                cidp_record_event($pdo, 'LIFT_ON_OUTBOUND', $cn, [
                    'equipment_id' => $eqId, 'from_block' => $oldBlk, 'to_block' => 'GATE', 'operator_name' => $opNm,
                    'actor_role' => 'Operator Alat', 'notes' => "Work Order {$wo['wo_number']}: Kontainer {$cn} berhasil di-Lift-On dari {$oldBlk}-B" . str_pad((string)$oldBay, 2, '0', STR_PAD_LEFT) . " ke atas Chassis Truk Penjemput & menuju antrean {$puOutLane}.",
                ]);
                $woNoteExtra = " Kontainer diangkat dari Blok {$oldBlk} ke atas Truk Penjemput & siap disetujui keluar di {$puOutLane}!";
            }

            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE id = ?")
                ->execute([$eqId, $opNm, $woId]);
            $woBlk = strtoupper((string)($wo['to_block'] ?? ($wo['from_block'] ?? 'A') ?: 'A'));
            $woBay = max(1, (int)($wo['to_bay'] ?? ($wo['from_bay'] ?? 1) ?: 1));
            $woRow = max(1, (int)($wo['to_row'] ?? ($wo['from_row'] ?? 1) ?: 1));
            $woBlkCenters = [
                'A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0],
                'REEFER' => [770.0, 250.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'EMPTY' => [1005.0, 250.0],
                'RAIL' => [600.0, 615.0], 'CFS' => [145.0, 308.0],
            ];
            $woBase = $woBlkCenters[$woBlk] ?? [490.0, 470.0];
            $isYardBlk = in_array($woBlk, ['A', 'B', 'C', 'D', 'REEFER', 'E', 'DG', 'EMPTY'], true);
            $woGpsX = $isYardBlk ? round($woBase[0] + (($woBay - 1) % 3 - 1) * 51.18, 1) : $woBase[0];
            $woGpsY = ($isYardBlk && !in_array($eqId, ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true))
                ? round($woBase[1] + (($woRow - 1) % 4 - 1.5) * 33.58, 1)
                : $woBase[1];
            $pdo->prepare("UPDATE equipment SET status = 'idle', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, hours_today = hours_today + 0.2, last_updated = NOW() WHERE equipment_id = ?")
                ->execute([$opNm, $woBlk, $woGpsX, $woGpsY, $eqId]);

            cidp_record_event($pdo, 'WORK_ORDER_COMPLETED', $cn, [
                'equipment_id' => $eqId, 'to_block' => $wo['to_block'], 'operator_name' => $opNm,
                'actor_role' => 'Operator Alat', 'billable_amount' => $woBillAmt,
                'notes' => "Work Order {$wo['wo_number']} ({$wo['wo_type']}) selesai oleh {$eqId} ({$opNm}).{$woNoteExtra}",
            ]);

            if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
                cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
            }
            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Work Order {$wo['wo_number']} ({$cn}) selesai oleh {$eqId} ({$opNm})!{$woNoteExtra}{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 3B. EKSEKUSI MASSAL WORK ORDER LIFT-OFF & LIFT-ON (SOP TERINTEGRASI)
        // =====================================================================
        case 'execute_batch_work_orders': {
            cidp_enforce_api_capability('equipment_ops', 'Eksekusi Massal Work Order Alat Berat');
            $limit  = max(1, min(100, (int)($in['limit'] ?? 50)));
            $woMode = strtoupper(trim((string)($in['wo_mode'] ?? 'ALL')));

            // 1. Jika ada kontainer in_transit yang belum punya koordinat/WO (misal dari input manual lama), auto-alokasikan slot vertikal + WO
            $unslotted = $pdo->query("SELECT * FROM containers WHERE status = 'in_transit' AND (bay IS NULL OR bay = '' OR block IS NULL OR block = '' OR UPPER(block) = 'GATE') ORDER BY id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($unslotted as $us) {
                $usCn = strtoupper(trim((string)$us['container_number']));
                if ($usCn === '') continue;
                $recU = cidp_recommend_smart_slot($pdo, $us);
                if (empty($recU['ok'])) continue;
                $uBlk = (string)$recU['block'];
                $uBay = str_pad((string)$recU['bay'], 2, '0', STR_PAD_LEFT);
                $uRow = str_pad((string)$recU['row'], 2, '0', STR_PAD_LEFT);
                $uTir = str_pad((string)$recU['tier'], 2, '0', STR_PAD_LEFT);
                $pdo->prepare("UPDATE containers SET block = ?, bay = ?, `row` = ?, tier = ? WHERE id = ?")
                    ->execute([$uBlk, $uBay, $uRow, $uTir, (int)$us['id']]);
                $hasWo = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE container_number = " . $pdo->quote($usCn) . " AND wo_type = 'UNLOAD_TRUCK_TO_YARD' AND status IN ('QUEUED','IN_PROGRESS')")->fetchColumn();
                if ($hasWo === 0) {
                    $uRule = cidp_resolve_block_operator($pdo, $uBlk);
                    $uWoNo = 'WO-AUTO-' . date('His') . '-' . rand(10, 99);
                    $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes) VALUES (?, ?, 'UNLOAD_TRUCK_TO_YARD', 'NORMAL', 'GATE_IN', ?, ?, ?, ?, ?, ?, 'QUEUED', ?)")
                        ->execute([$uWoNo, $usCn, $uBlk, $uBay, $uRow, $uTir, $uRule['equipment_id'], $uRule['operator_name'], "Auto-slotting vertikal {$recU['code']} untuk antrean Gate-In."]);
                }
            }

            $typeFilterSql = $woMode === 'LIFTON'
                ? "wo_type IN ('LOAD_YARD_TO_TRUCK')"
                : ($woMode === 'LIFTOFF'
                    ? "wo_type IN ('UNLOAD_TRUCK_TO_YARD','UNLOAD_RAIL_TO_YARD')"
                    : "wo_type IN ('UNLOAD_TRUCK_TO_YARD','UNLOAD_RAIL_TO_YARD','LOAD_YARD_TO_TRUCK')");

            // 2. Ambil seluruh Work Order Lift-Off & Lift-On Truk yang sedang antre
            $qWos = $pdo->query("SELECT * FROM work_orders WHERE status IN ('QUEUED','IN_PROGRESS') AND {$typeFilterSql} ORDER BY FIELD(wo_type, 'LOAD_YARD_TO_TRUCK', 'UNLOAD_TRUCK_TO_YARD', 'UNLOAD_RAIL_TO_YARD'), FIELD(priority, 'URGENT_CLOSING', 'RED_LANE', 'HIGH', 'NORMAL'), id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($qWos)) {
                echo json_encode(['success' => false, 'message' => 'Tidak ada Work Order Lift-Off / Lift-On yang sedang menunggu eksekusi.']);
                break;
            }

            $woCenterMap = [
                'A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0],
                'D' => [490.0, 470.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0],
                'REEFER' => [770.0, 250.0], 'EMPTY' => [1005.0, 250.0], 'CFS' => [110.0, 430.0],
            ];
            $doneSlots = [];
            $railTouched = false;

            foreach ($qWos as $wo) {
                $cn = strtoupper(trim((string)($wo['container_number'] ?? '')));
                if ($cn === '') continue;

                $cSt = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                $cSt->execute([$cn]);
                $cRow = $cSt->fetch(PDO::FETCH_ASSOC);
                if (!$cRow) continue;

                if ($wo['wo_type'] === 'LOAD_YARD_TO_TRUCK') {
                    try {
                        $pdo->prepare("UPDATE reefer_telemetry SET status = 'UNPLUGGED' WHERE UPPER(container_number) = ? AND status IN ('NORMAL', 'PLUGGED')")->execute([$cn]);
                    } catch (Throwable $e) {}
                    if (!empty(cidp_get_unresolved_container_errors($pdo, $cn, ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]))) {
                        continue;
                    }
                    $fromBlk  = strtoupper(trim((string)($cRow['block'] ?: 'A')));
                    $fromBay  = max(1, (int)($cRow['bay'] ?: 1));
                    $fromRow  = max(1, (int)($cRow['row'] ?: 1));
                    $fromTier = max(1, (int)($cRow['tier'] ?: 1));
                    $bRuleLo  = cidp_resolve_block_operator($pdo, $fromBlk, !empty($wo['equipment_id']) ? (string)$wo['equipment_id'] : null, !empty($wo['operator_name']) ? (string)$wo['operator_name'] : null);
                    $eqIdLo   = $bRuleLo['equipment_id'];
                    $opNmLo   = $bRuleLo['operator_name'];

                    $pdo->prepare("UPDATE containers SET block = 'GATE', bay = NULL, `row` = NULL, tier = NULL, departure_mode = 'TRUCK' WHERE container_number = ?")
                        ->execute([$cn]);
                    if (function_exists('cidp_restack_column_after_pickup')) {
                        cidp_restack_column_after_pickup($pdo, $fromBlk, $fromBay, $fromRow, $fromTier);
                    }
                    $puOutLn = cidp_pick_gate_lane($pdo, 'OUT', ['cargo_type' => $cRow['cargo_type'] ?? 'dry', 'block' => $fromBlk, 'job_type' => 'pick_up']);
                    cidp_advance_truck_after_yard_op($pdo, $cn, 'pick_up', [
                        'gate_out_lane' => $puOutLn,
                        'box_weight_kg' => (float)($cRow['gross_weight_kg'] ?: 22000),
                    ]);
                    $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE id = ?")
                        ->execute([$eqIdLo, $opNmLo, (int)$wo['id']]);
                    $woBaseLo = $woCenterMap[$fromBlk] ?? [490.0, 250.0];
                    $pdo->prepare("UPDATE equipment SET status = 'idle', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, hours_today = hours_today + 0.1, last_updated = NOW() WHERE equipment_id = ?")
                        ->execute([$opNmLo, $fromBlk, $woBaseLo[0], $woBaseLo[1], $eqIdLo]);
                    cidp_record_event($pdo, 'LIFT_ON_OUTBOUND', $cn, [
                        'equipment_id'  => $eqIdLo,
                        'from_block'    => $fromBlk,
                        'to_block'      => 'GATE',
                        'operator_name' => $opNmLo,
                        'actor_role'    => 'Operator Alat',
                        'notes'         => "Batch Lift-On WO {$wo['wo_number']} oleh {$eqIdLo} ({$opNmLo}): {$cn} diangkat ke Truk Penjemput -> antre {$puOutLn}.",
                    ]);
                    $doneSlots[] = "{$cn} ↗ Truk ({$puOutLn})";
                    continue;
                }

                $toBlk = strtoupper(trim((string)($wo['to_block'] ?: ($cRow['block'] ?: 'A'))));
                $toBay = max(1, (int)($wo['to_bay'] ?: ($cRow['bay'] ?: 1)));
                $toRow = max(1, (int)($wo['to_row'] ?: ($cRow['row'] ?: 1)));
                $toTir = max(1, (int)($wo['to_tier'] ?: ($cRow['tier'] ?: 1)));

                // Validasi ulang slot (anti bentrok & anti melayang saat banyak kontainer dieksekusi sekaligus)
                $needReassign = false;
                $chkOcc = $pdo->prepare("SELECT container_number FROM containers WHERE status = 'in_yard' AND UPPER(block) = ? AND CAST(bay AS UNSIGNED) = ? AND CAST(`row` AS UNSIGNED) = ? AND CAST(tier AS UNSIGNED) = ? AND container_number <> ? LIMIT 1");
                $chkOcc->execute([$toBlk, $toBay, $toRow, $toTir, $cn]);
                if ($chkOcc->fetchColumn()) {
                    $needReassign = true;
                } elseif ($toBlk !== 'CFS' && $toTir > 1) {
                    $chkBel = $pdo->prepare("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND UPPER(block) = ? AND CAST(bay AS UNSIGNED) = ? AND CAST(`row` AS UNSIGNED) = ? AND CAST(tier AS UNSIGNED) = ?");
                    $chkBel->execute([$toBlk, $toBay, $toRow, $toTir - 1]);
                    if ((int)$chkBel->fetchColumn() === 0) {
                        $needReassign = true;
                    }
                }
                if ($needReassign) {
                    $recFix = cidp_recommend_smart_slot($pdo, $cRow);
                    if (!empty($recFix['ok'])) {
                        $toBlk = (string)$recFix['block'];
                        $toBay = (int)$recFix['bay'];
                        $toRow = (int)$recFix['row'];
                        $toTir = (int)$recFix['tier'];
                    }
                }

                $bayPad = str_pad((string)$toBay, 2, '0', STR_PAD_LEFT);
                $rowPad = str_pad((string)$toRow, 2, '0', STR_PAD_LEFT);
                $tirPad = str_pad((string)$toTir, 2, '0', STR_PAD_LEFT);
                $slotCode = "{$toBlk}-B{$bayPad}-R{$rowPad}-T{$tirPad}";

                $bRule = cidp_resolve_block_operator($pdo, $toBlk, !empty($wo['equipment_id']) ? (string)$wo['equipment_id'] : null, !empty($wo['operator_name']) ? (string)$wo['operator_name'] : null);
                $eqId  = $bRule['equipment_id'];
                $opNm  = $bRule['operator_name'];

                $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, gate_in_time = COALESCE(gate_in_time, NOW()), lifecycle_state = CASE WHEN load_status = 'EMPTY' AND COALESCE(empty_grade,'') = 'CLEAN_AVAILABLE' THEN 'AVAILABLE' WHEN load_status = 'EMPTY' THEN COALESCE(NULLIF(lifecycle_state,''),'INSPECTED') ELSE 'IN_YARD' END WHERE container_number = ?")
                    ->execute([$toBlk, $bayPad, $rowPad, $tirPad, $cn]);
                cidp_recompute_container_holds($pdo, $cn);

                if ($toBlk === 'REEFER' && function_exists('cidp_reefer_auto_plugin')) {
                    cidp_reefer_auto_plugin($pdo, $cn, ['source' => "Batch Lift-Off {$eqId} -> Blok REEFER"]);
                } elseif ($toBlk === 'CFS' && function_exists('cidp_cfs_assign_free_ramp_auto')) {
                    cidp_cfs_assign_free_ramp_auto($pdo, [
                        'container_number' => $cn,
                        'job_type'         => 'STRIPPING',
                        'source'           => "Batch Lift-Off {$eqId} -> Gudang CFS",
                    ]);
                } elseif ($toBlk === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
                    cidp_mark_block_d_rail_buffer($pdo, $cn);
                }

                if ($wo['wo_type'] === 'UNLOAD_TRUCK_TO_YARD') {
                    // Truk pengantar lanjut antre di Gate-Out dengan lajur keluar terdistribusi tetap (OUT-01..04)
                    $batchOutLane = cidp_pick_gate_lane($pdo, 'OUT', ['empty_chassis_out' => true, 'job_type' => 'drop_off']);
                    cidp_advance_truck_after_yard_op($pdo, $cn, 'drop_off', ['gate_out_lane' => $batchOutLane]);
                } elseif ($wo['wo_type'] === 'UNLOAD_RAIL_TO_YARD') {
                    $railTouched = true;
                }

                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', to_block = ?, to_bay = ?, to_row = ?, to_tier = ?, equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE id = ?")
                    ->execute([$toBlk, $bayPad, $rowPad, $tirPad, $eqId, $opNm, (int)$wo['id']]);

                $woBase = $woCenterMap[$toBlk] ?? [490.0, 250.0];
                $isYBlk = isset($woCenterMap[$toBlk]) && $toBlk !== 'CFS';
                $woGpsX = $isYBlk ? round($woBase[0] + (($toBay - 1) % 3 - 1) * 51.18, 1) : $woBase[0];
                $woGpsY = ($isYBlk && !in_array($eqId, ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true))
                    ? round($woBase[1] + (($toRow - 1) % 4 - 1.5) * 33.58, 1)
                    : $woBase[1];
                $pdo->prepare("UPDATE equipment SET status = 'idle', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, hours_today = hours_today + 0.1, last_updated = NOW() WHERE equipment_id = ?")
                    ->execute([$opNm, $toBlk, $woGpsX, $woGpsY, $eqId]);

                $stackFee = 325000.0;
                accrue_billing($pdo, $cn, "Lift-Off Alat Berat ({$eqId}) & Stacking {$slotCode}", 'storage_amount', $stackFee);
                cidp_record_event($pdo, 'STACKING', $cn, [
                    'equipment_id'    => $eqId,
                    'from_block'      => $wo['wo_type'] === 'UNLOAD_RAIL_TO_YARD' ? 'RAIL' : 'GATE',
                    'to_block'        => $toBlk,
                    'to_bay'          => $bayPad,
                    'to_row'          => $rowPad,
                    'to_tier'         => $tirPad,
                    'operator_name'   => $opNm,
                    'actor_role'      => 'Operator Alat',
                    'billable_amount' => $stackFee,
                    'notes'           => "Batch Lift-Off WO {$wo['wo_number']} oleh {$eqId} ({$opNm}) -> tertumpuk rapi di {$slotCode}.",
                ]);

                $doneSlots[] = "{$cn} → {$slotCode}";
            }

            if ($railTouched && function_exists('cidp_sync_train_loads')) {
                cidp_sync_train_loads($pdo);
            }
            if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
                cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
            }
            cidp_invalidate_live_twin_cache();
            $cntDone = count($doneSlots);
            echo json_encode([
                'success'        => true,
                'executed_count' => $cntDone,
                'slots'          => $doneSlots,
                'message'        => "Eksekusi massal Work Order selesai! {$cntDone} kontainer berhasil diproses & tersinkron ke Digital Twin 3D (" . implode(', ', array_slice($doneSlots, 0, 5)) . ($cntDone > 5 ? ', ...' : '') . ").{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 4. CUSTOMS (PIB/SPPB & PEB/NPE) DAN DELIVERY ORDER (D/O RELEASE)
        // =====================================================================
        case 'update_customs_clearance': {
            cidp_enforce_api_capability('customs_release', 'Keputusan Customs Clearance');
            $cn         = strtoupper(trim($in['container_number'] ?? ''));
            $actionType = strtoupper(trim($in['clearance_action'] ?? 'EVALUATE_RISK')); // EVALUATE_RISK | BATCH_EVALUATE_RISK | APPROVE_BEHANDLE_LHP | ISSUE_NHI_HOLD | APPROVE_CLEARANCE

            if ($actionType === 'BATCH_EVALUATE_RISK' || $cn === 'ALL') {
                $pendingRows = $pdo->query("SELECT container_number FROM containers WHERE load_status = 'FULL' AND status IN ('in_yard','in_transit','on_rail') AND COALESCE(customs_status,'') <> 'SPPB_CLEARED'")->fetchAll(PDO::FETCH_COLUMN);
                $cntGreen = 0;
                $cntRed   = 0;
                foreach ($pendingRows as $pCn) {
                    $ev = cidp_apply_ceisa_risk_decision($pdo, (string)$pCn, ['issue_green_clearance' => true, 'source' => 'BATCH_CEISA_ENGINE']);
                    if (($ev['lane'] ?? '') === 'RED') $cntRed++;
                    else $cntGreen++;
                }
                cidp_invalidate_live_twin_cache();
                echo json_encode([
                    'success' => true,
                    'message' => 'Mesin Manajemen Risiko CEISA 4.0 selesai memproses ' . count($pendingRows) . " kontainer: {$cntGreen} Jalur Hijau (Auto-SPPB/NPE) & {$cntRed} Jalur Merah (SPJM -> Behandle Blok E).",
                ]);
                break;
            }

            if ($cn === '') {
                throw new Exception('Nomor kontainer wajib diisi.');
            }

            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan.");
            }

            $docType = ($ctr['flow_direction'] === 'EXPORT_FULL') ? 'PEB' : 'PIB';
            $clrType = ($docType === 'PEB') ? 'NPE' : 'SPPB';

            if ($actionType === 'EVALUATE_RISK') {
                $ev = cidp_apply_ceisa_risk_decision($pdo, $cn, ['issue_green_clearance' => true, 'source' => 'CEISA_RISK_ENGINE']);
                $msg = $ev['message'] ?? "Evaluasi Risiko CEISA 4.0 selesai untuk {$cn}.";
            } elseif ($actionType === 'SET_RED_LANE' || $actionType === 'ISSUE_NHI_HOLD') {
                $nhiReason = trim((string)($in['nhi_reason'] ?? 'Nota Hasil Intelijen (NHI) P2 DJBC / Temuan Citra X-Ray'));
                $ev = cidp_apply_ceisa_risk_decision($pdo, $cn, ['nhi_reason' => $nhiReason, 'source' => 'NHI_INTELLIGENCE']);
                $msg = $ev['message'] ?? "NHI Jalur Merah diterbitkan untuk {$cn}.";
            } elseif ($actionType === 'APPROVE_BEHANDLE_LHP') {
                // Wajib pastikan Work Order MOVE_TO_INSPECTION sudah dieksekusi & tidak ada error sensor terbuka
                cidp_assert_no_unresolved_errors($pdo, $cn, 'PERSETUJUAN LHP BEHANDLE & SPPB', ['check_customs_hold' => false, 'check_customs_wo' => true]);
                $lhpNotes = trim((string)($in['lhp_notes'] ?? 'Fisik barang sesuai pemberitahuan PIB, jumlah & jenis kemasan cocok, X-Ray bersih.'));
                $lhpNo    = 'LHP-' . date('ymd') . '-' . rand(100, 999) . '/KPU.01';
                $clrNo    = $clrType . '-' . date('ymd') . '-' . rand(100, 999);
                $lhpSummary = mb_strimwidth("[{$lhpNo} DISETUJUI PFPB] {$lhpNotes}", 0, 250, '...');

                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ? WHERE container_number = ?")
                    ->execute([$clrNo, $cn]);
                $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'SPPB_CLEARED' WHERE container_number = ?")->execute([$cn]);
                $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'CLEARED' WHERE container_origin = ?")->execute([$cn]);
                $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, inspection_required, inspection_notes, clearance_type, clearance_number, status, cleared_at)
                    VALUES (?, ?, ?, ?, ?, 'RED', 1, 1, ?, ?, ?, 'CLEARED', NOW())
                    ON DUPLICATE KEY UPDATE tax_paid = 1, inspection_notes = VALUES(inspection_notes), clearance_type = VALUES(clearance_type), clearance_number = VALUES(clearance_number), status = 'CLEARED', cleared_at = NOW()")
                    ->execute([$cn, $docType, $ctr['customs_doc_no'] ?: ($docType . '-' . rand(1000, 9999)), $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: $ctr['owner_company'], $lhpSummary, $clrType, $clrNo]);

                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                if (function_exists('cidp_ensure_rail_load_work_order')) {
                    cidp_ensure_rail_load_work_order($pdo, $cn, ['sync_active_train' => true]);
                }
                cidp_record_event($pdo, 'BEHANDLE_LHP_APPROVED', $cn, [
                    'flow_type' => $ctr['flow_direction'], 'actor_role' => 'Pemeriksa Fisik PFPB Bea Cukai',
                    'notes' => "Laporan Hasil Pemeriksaan ({$lhpNo}) disetujui -> {$clrType} {$clrNo} terbit untuk {$cn}. Status: {$holdAfter['lifecycle_state']}.",
                ]);
                $msg = "LHP Pemeriksaan Fisik ({$lhpNo}) disetujui! {$clrType} ({$clrNo}) resmi terbit untuk {$cn} pasca-Behandle.";
            } else {
                if (($ctr['customs_lane'] ?? '') === 'RED' || ($ctr['customs_status'] ?? '') === 'RED_LANE_CHECK') {
                    throw new Exception("DITOLAK BYPASS JALUR MERAH: Kontainer {$cn} ditetapkan Jalur Merah (SPJM) — tidak bisa rilis SPPB langsung tanpa melalui Pemeriksaan Fisik Behandle & Persetujuan LHP PFPB!");
                }
                cidp_assert_no_unresolved_errors($pdo, $cn, 'PENERBITAN ' . $clrType, ['check_customs_hold' => false]);
                $clrNo = $clrType . '-' . date('ymd') . '-' . rand(100, 999);
                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ?, customs_lane = 'GREEN' WHERE container_number = ?")
                    ->execute([$clrNo, $cn]);
                $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'SPPB_CLEARED' WHERE container_number = ?")->execute([$cn]);
                $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'CLEARED' WHERE container_origin = ?")->execute([$cn]);
                $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, clearance_type, clearance_number, status, cleared_at)
                    VALUES (?, ?, ?, ?, ?, 'GREEN', 1, ?, ?, 'CLEARED', NOW())
                    ON DUPLICATE KEY UPDATE tax_paid = 1, clearance_type = VALUES(clearance_type), clearance_number = VALUES(clearance_number), status = 'CLEARED', cleared_at = NOW()")
                    ->execute([$cn, $docType, $ctr['customs_doc_no'] ?: ($docType . '-' . rand(1000, 9999)), $ctr['booking_bl_number'], $ctr['consignee_shipper'], $clrType, $clrNo]);

                if ($docType === 'PEB' && !empty($ctr['booking_bl_number'])) {
                    $pdo->prepare("UPDATE bookings_bl SET peb_status = 'NPE_ISSUED' WHERE doc_number = ?")->execute([$ctr['booking_bl_number']]);
                }

                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                if (function_exists('cidp_ensure_rail_load_work_order')) {
                    cidp_ensure_rail_load_work_order($pdo, $cn, ['sync_active_train' => true]);
                }
                cidp_record_event($pdo, $clrType . '_ISSUED', $cn, [
                    'flow_type' => $ctr['flow_direction'], 'actor_role' => 'Bea Cukai',
                    'notes' => "Dokumen {$clrType} ({$clrNo}) resmi diterbitkan untuk {$cn}. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
                ]);
                $msg = "Persetujuan {$clrType} ({$clrNo}) Jalur Hijau berhasil diterbitkan untuk kontainer {$cn}!";
            }

            cidp_invalidate_live_twin_cache();
            echo json_encode(['success' => true, 'message' => $msg]);
            break;
        }

        case 'release_delivery_order': {
            $cn   = strtoupper(trim($in['container_number'] ?? ''));
            $days = max(3, (int)($in['extend_days'] ?? 7));
            if ($cn === '') {
                throw new Exception('Nomor kontainer wajib dipilih.');
            }
            $validUntil = date('Y-m-d', strtotime("+{$days} days"));
            $doNo = 'DO-REL-' . substr($cn, -5);

            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan.");
            }
            cidp_assert_no_unresolved_errors($pdo, $cn, 'RILIS DELIVERY ORDER (D/O)', ['check_customs_hold' => true, 'check_customs_wo' => true]);

            $pdo->prepare("UPDATE containers SET do_status = 'RELEASED', do_number = COALESCE(NULLIF(do_number,''), ?), do_valid_until = ? WHERE container_number = ?")
                ->execute([$doNo, $validUntil, $cn]);
            $pdo->prepare("INSERT INTO delivery_orders (do_number, bl_number, container_number, shipping_line, consignee, valid_until, status, released_at)
                VALUES (?, ?, ?, ?, ?, ?, 'RELEASED', NOW())
                ON DUPLICATE KEY UPDATE status = 'RELEASED', valid_until = VALUES(valid_until), released_at = NOW()")
                ->execute([$ctr['do_number'] ?: $doNo, $ctr['booking_bl_number'] ?: ('BL-' . substr($cn, 0, 6)), $cn, $ctr['shipping_line'] ?: 'Maersk Line', $ctr['consignee_shipper'] ?: 'Consignee', $validUntil]);

            $holdAfter = cidp_recompute_container_holds($pdo, $cn);
            cidp_record_event($pdo, 'DO_RELEASED_BY_LINE', $cn, [
                'flow_type' => 'IMPORT_FULL', 'actor_role' => 'Shipping Line',
                'notes' => "Delivery Order (D/O) dirilis oleh {$ctr['shipping_line']} berlaku s/d {$validUntil}. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Delivery Order (D/O) untuk {$cn} berhasil dirilis oleh Shipping Line (berlaku s/d {$validUntil}).",
            ]);
            break;
        }

        // =====================================================================
        // 5. MODUL UTAMA EMPTY CONTAINER MANAGEMENT (REPAIR, RELEASE, STREET TURN, REPOSISI)
        // =====================================================================
        case 'complete_repair_cleaning': {
            $repId = (int)($in['repair_id'] ?? 0);
            $cn    = strtoupper(trim($in['container_number'] ?? ''));
            $repCost = 0.0;
            $repSvc  = 'CLEANING';
            $repNo   = '';

            if ($repId > 0) {
                $st = $pdo->prepare("SELECT * FROM repair_orders WHERE id = ? LIMIT 1");
                $st->execute([$repId]);
                $rep = $st->fetch(PDO::FETCH_ASSOC);
                if ($rep) {
                    $cn      = $rep['container_number'];
                    $repCost = (float)($rep['estimated_cost'] ?? 350000);
                    $repSvc  = (string)($rep['service_type'] ?? 'CLEANING');
                    $repNo   = (string)($rep['order_no'] ?? ('EOR-' . $repId));
                    $pdo->prepare("UPDATE repair_orders SET status = 'COMPLETED_AVAILABLE', completed_at = NOW() WHERE id = ?")->execute([$repId]);
                }
            }
            if ($cn === '') {
                throw new Exception('Kontainer kosong tidak ditemukan.');
            }
            if ($repCost <= 0) {
                $stCost = $pdo->prepare("SELECT COALESCE(SUM(estimated_cost), 350000), MAX(order_no), MAX(service_type) FROM repair_orders WHERE container_number = ? AND status <> 'COMPLETED_AVAILABLE'");
                $stCost->execute([$cn]);
                [$sumC, $ordN, $sTyp] = $stCost->fetch(PDO::FETCH_NUM) ?: [350000, 'EOR', 'CLEANING'];
                $repCost = max(250000.0, (float)$sumC);
                $repNo   = $ordN ?: ('EOR-' . substr($cn, -4));
                $repSvc  = $sTyp ?: 'CLEANING';
            }

            $pdo->prepare("UPDATE repair_orders SET status = 'COMPLETED_AVAILABLE', completed_at = NOW() WHERE container_number = ?")->execute([$cn]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND wo_type = 'MOVE_TO_REPAIR' AND status IN ('QUEUED', 'IN_PROGRESS')")->execute([$cn]);
            $pdo->prepare("UPDATE containers SET empty_grade = 'CLEAN_AVAILABLE', lifecycle_state = 'AVAILABLE' WHERE container_number = ?")->execute([$cn]);

            $invEorSvc = ($repSvc === 'CLEANING')
                ? "Pencucian & Deodorizing Kontainer Kosong ({$repNo} • CLEANING)"
                : "Perbaikan & Cleaning EIR ({$repNo} • {$repSvc})";
            $invEor = accrue_billing($pdo, $cn, $invEorSvc, 'cleaning_repair_amount', $repCost);
            cidp_recompute_container_holds($pdo, $cn);
            $matched = cidp_auto_match_street_turns($pdo, $cn);

            cidp_record_event($pdo, 'EMPTY_CLEAN_AVAILABLE', $cn, [
                'flow_type' => 'EMPTY_RETURN', 'actor_role' => 'Workshop Empty Depot', 'billable_amount' => $repCost,
                'notes' => "Pencucian/perbaikan ({$repNo}) selesai. Kontainer kosong {$cn} berstatus AVAILABLE (IICL-6 Ready) & Faktur EoR {$invEor} (Rp " . number_format($repCost, 0, ',', '.') . ") terbit." . ($matched > 0 ? ' Kandidat Street Turn otomatis ditemukan!' : ''),
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Kontainer {$cn} selesai dicuci/diperbaiki -> masuk stok AVAILABLE! Faktur EoR {$invEor} (Rp " . number_format($repCost, 0, ',', '.') . " + PPN) otomatis terbit di Billing." . ($matched > 0 ? ' Sistem juga menemukan Booking Ekspor yang cocok untuk Street Turn.' : ''),
            ]);
            break;
        }

        case 'allocate_empty_release': {
            $roId = (int)($in['ro_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM release_orders WHERE id = ? LIMIT 1");
            $st->execute([$roId]);
            $ro = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ro) {
                throw new Exception('Release Order tidak ditemukan.');
            }

            $needed = max(0, (int)$ro['qty_requested'] - (int)$ro['qty_allocated']);
            if ($needed <= 0) {
                throw new Exception("Release Order {$ro['ro_number']} sudah terpenuhi penuh.");
            }

            $is20 = strpos(strtoupper($ro['size_type']), '20') !== false;
            $szLike = $is20 ? '%20%' : '%40%';

            // Alokasi stok AVAILABLE sesuai Shipping Line & ukuran dengan prioritas FIFO (gate_in_time terlama), bebas kerusakan/anomali
            $candSt = $pdo->prepare("SELECT * FROM containers
                WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE'
                  AND COALESCE(hold_flags, '') IN ('', 'BILLING_UNPAID')
                  AND shipping_line = ? AND UPPER(size_type) LIKE ?
                ORDER BY COALESCE(gate_in_time, '2020-01-01') ASC, id ASC LIMIT " . ($needed + 10));
            $candSt->execute([$ro['shipping_line'], $szLike]);
            $rawCands = $candSt->fetchAll(PDO::FETCH_ASSOC);
            $cands = [];
            foreach ($rawCands as $rc) {
                if (!empty(cidp_get_unresolved_container_errors($pdo, $rc['container_number']))) {
                    continue;
                }
                $cands[] = $rc;
                if (count($cands) >= $needed) break;
            }

            if (empty($cands)) {
                throw new Exception("Stok kontainer kosong AVAILABLE milik {$ro['shipping_line']} ({$ro['size_type']}) sedang habis! Selesaikan Repair/Cleaning atau ajukan Reposisi Pasokan.");
            }

            $allocatedList = array_filter(array_map('trim', explode(',', (string)$ro['allocated_containers_csv'])));
            foreach ($cands as $c) {
                $cn = $c['container_number'];
                $allocatedList[] = $cn;
                $pdo->prepare("UPDATE containers SET lifecycle_state = 'RESERVED', flow_direction = 'EMPTY_RELEASE', booking_bl_number = ?, consignee_shipper = ? WHERE id = ?")
                    ->execute([$ro['booking_number'], $ro['shipper'], $c['id']]);

                // Buat slot Appointment penjemputan Empty (Lift-On baru dibuat saat Truk Chassis Kosong masuk Gate-In!)
                $aptNo = 'APT-RO-' . substr($cn, -4) . '-' . rand(10, 99);
                $puPlate = sprintf('B %d CKR', rand(9501, 9989));
                $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                    VALUES (?, ?, 'Sopir Penjemput Empty', 'PT Haulage Shipper', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 2 HOUR, 'IN-04', 'BOOKED')")
                    ->execute([$aptNo, $puPlate, $cn, $ro['ro_number']]);

                cidp_record_event($pdo, 'EMPTY_RESERVED_FOR_EXPORT', $cn, [
                    'flow_type' => 'EMPTY_RELEASE', 'actor_role' => 'Planner Empty Depot',
                    'notes' => "Alokasi FIFO mengikat {$cn} ke Release Order {$ro['ro_number']} (RESERVED). Menunggu Truk Penjemput ({$puPlate} - Chassis Kosong) masuk Gate-In.",
                ]);
            }

            $newAllocCnt = count($allocatedList);
            $newStat = ($newAllocCnt >= (int)$ro['qty_requested']) ? 'ALLOCATED' : 'OPEN';
            $pdo->prepare("UPDATE release_orders SET qty_allocated = ?, allocated_containers_csv = ?, status = ? WHERE id = ?")
                ->execute([$newAllocCnt, implode(', ', $allocatedList), $newStat, $roId]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => count($cands) . " kontainer kosong berhasil dialokasikan (FIFO -> RESERVED) ke Release Order {$ro['ro_number']}: " . implode(', ', array_column($cands, 'container_number')),
            ]);
            break;
        }

        case 'approve_street_turn': {
            $stId = (int)($in['st_id'] ?? 0);
            $q = $pdo->prepare("SELECT * FROM street_turns WHERE id = ? LIMIT 1");
            $q->execute([$stId]);
            $stRow = $q->fetch(PDO::FETCH_ASSOC);
            if (!$stRow) {
                throw new Exception('Data kandidat Street Turn tidak ditemukan.');
            }
            $cn = $stRow['container_number'];

            // Validasi syarat Street Turn (Section 3.5 & 6): lolos inspeksi EIR + tidak sedang rusak
            $cChk = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $cChk->execute([$cn]);
            $ctr = $cChk->fetch(PDO::FETCH_ASSOC);
            if (!$ctr || $ctr['empty_grade'] !== 'CLEAN_AVAILABLE') {
                throw new Exception("DITOLAK STREET TURN: Kontainer {$cn} belum lolos inspeksi kondisi bersih/layak muat (CLEAN_AVAILABLE)!");
            }

            $pdo->prepare("UPDATE street_turns SET line_approval = 'APPROVED', status = 'APPROVED_RESERVED', approved_at = NOW() WHERE id = ?")->execute([$stId]);
            $pdo->prepare("UPDATE containers SET lifecycle_state = 'RESERVED', flow_direction = 'STREET_TURN', booking_bl_number = ?, consignee_shipper = ? WHERE container_number = ?")
                ->execute([$stRow['to_export_booking'], $stRow['to_shipper'], $cn]);
            $pdo->prepare("UPDATE return_instructions SET status = 'STREET_TURNED' WHERE container_number = ?")->execute([$cn]);

            // Buat slot Appointment penjemputan Street Turn (Lift-On baru dibuat saat Truk Chassis Kosong masuk Gate-In!)
            $aptNo = 'APT-ST-' . substr($cn, -4) . '-' . rand(10, 99);
            $puPlate = sprintf('B %d BKS', rand(9501, 9989));
            $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                VALUES (?, ?, 'Sopir Street Turn', 'PT Ekspedisi Ekspor', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 2 HOUR, 'IN-04', 'BOOKED')")
                ->execute([$aptNo, $puPlate, $cn, $stRow['to_export_booking']]);

            cidp_record_event($pdo, 'STREET_TURN_APPROVED', $cn, [
                'flow_type' => 'STREET_TURN', 'actor_role' => 'Shipping Line',
                'notes' => "Street Turn {$stRow['st_number']} disetujui {$stRow['shipping_line']}! Status RESERVED — menunggu Truk Penjemput ({$puPlate} - Chassis Kosong) masuk Gate-In.",
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Street Turn {$stRow['st_number']} ({$cn}) resmi disetujui {$stRow['shipping_line']}! Status berubah menjadi RESERVED untuk Booking {$stRow['to_export_booking']} (Hemat 1 perjalanan kosong).",
            ]);
            break;
        }

        case 'create_reposition_order': {
            $line = trim($in['shipping_line'] ?? 'Maersk Line');
            $dir  = strtoupper(trim($in['direction'] ?? 'SURPLUS_OUT_TO_PORT'));
            $mode = strtoupper(trim($in['transport_mode'] ?? 'RAIL'));
            $size = trim($in['size_type'] ?? '40FT HIGH CUBE');
            $qty  = max(1, (int)($in['qty_containers'] ?? 2));
            $is20Repo = stripos($size, '20') !== false;
            $isoRepo  = $is20Repo ? '22G1' : '45G1';

            $repoNo = 'REPO-' . date('His') . '-' . rand(10, 99);
            $orig   = ($dir === 'SURPLUS_OUT_TO_PORT') ? 'CIDP Cikarang Dry Port' : 'Pelabuhan Tanjung Priok';
            $dest   = ($dir === 'SURPLUS_OUT_TO_PORT') ? 'Pelabuhan Tanjung Priok' : 'CIDP Cikarang Dry Port';
            $picked = [];
            $followUpNote = '';

            if ($dir === 'SURPLUS_OUT_TO_PORT') {
                $cand = $pdo->prepare("SELECT id, container_number, block FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE' AND shipping_line = ? ORDER BY id ASC LIMIT {$qty}");
                $cand->execute([$line]);
                $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
                foreach ($cand->fetchAll(PDO::FETCH_ASSOC) as $idxRp => $r) {
                    $cnRp = $r['container_number'];
                    $picked[] = $cnRp;
                    $pdo->prepare("UPDATE containers SET flow_direction = 'REPOSITION', lifecycle_state = 'RESERVED', departure_mode = ?, booking_bl_number = ? WHERE id = ?")
                        ->execute([$mode, $repoNo, $r['id']]);

                    if ($mode === 'RAIL') {
                        $woRp = 'WO-RPO-' . date('His') . '-' . ($idxRp + 1);
                        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, equipment_id, operator_name, status, notes)
                            VALUES (?, ?, 'LOAD_YARD_TO_RAIL', 'NORMAL', ?, 'RAIL', ?, ?, 'QUEUED', ?)")
                            ->execute([$woRp, $cnRp, $r['block'] ?: 'EMPTY', $railRule['equipment_id'], $railRule['operator_name'], "Muat kontainer reposisi {$repoNo} ({$line}) ke gerbong Siding KA"]);
                        accrue_billing($pdo, $cnRp, "Handling Reposisi Empty via KA ({$repoNo})", 'lolo_amount', $is20Repo ? 225000 : 325000);
                    } else {
                        $aptRp = 'APT-RPO-' . substr($cnRp, -4) . '-' . rand(10, 99);
                        $plRp  = sprintf('B %d RPO', rand(9101, 9499));
                        $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                            VALUES (?, ?, 'Sopir Reposisi Empty', 'PT Haulage Reposisi', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 3 HOUR, 'IN-05', 'BOOKED')")
                            ->execute([$aptRp, $plRp, $cnRp, $repoNo]);
                        accrue_billing($pdo, $cnRp, "Handling Reposisi Empty via Truk ({$repoNo})", 'lolo_amount', $is20Repo ? 200000 : 275000);
                    }
                    cidp_recompute_container_holds($pdo, $cnRp);
                }
                $followUpNote = !empty($picked)
                    ? ($mode === 'RAIL' ? ' Work Order muat kereta (RTG-01) diterbitkan di Alat Berat / Intermodal.' : ' Jadwal truk penjemput siap dipicu di halaman Trucking -> Gate-In -> Lift-On RS-04 -> Gate-Out.')
                    : ' (Stok AVAILABLE sedang kosong, dicatat sebagai REQUESTED).';
            } else {
                // DEFICIT_IN_FROM_PORT: Buat pasokan kontainer kosong masuk nyata ke Pre-Advice / Rail Inbound!
                $pfxMap = ['Maersk Line' => 'MSKU', 'MSC' => 'MSCU', 'CMA CGM' => 'CMAU', 'Evergreen' => 'EGHU', 'ONE' => 'ONEU', 'Hapag-Lloyd' => 'HLCU'];
                $pfx = $pfxMap[$line] ?? 'TEMU';
                for ($k = 0; $k < $qty; $k++) {
                    $newCn = $pfx . rand(3100000, 8999999);
                    $picked[] = $newCn;
                    $plIn = sprintf('B %d EPY', rand(9501, 9899));
                    $pgCode = 'PA-RPO-' . date('His') . '-' . ($k + 1);
                    if ($mode === 'RAIL') {
                        $pdo->prepare("INSERT IGNORE INTO containers (container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, owner_company, consignee_shipper, booking_bl_number, block, status, lifecycle_state, empty_grade, arrival_mode, customs_status, do_status, gross_weight_kg)
                            VALUES (?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, ?, 'RAIL', 'on_rail', 'EMPTY_GATE_IN', 'CLEAN_AVAILABLE', 'RAIL', 'SPPB_CLEARED', 'RELEASED', ?)")
                            ->execute([$newCn, $isoRepo, $size, $line, $line, $line, $repoNo, $is20Repo ? 2300 : 3800]);
                    } else {
                        $pdo->prepare("INSERT IGNORE INTO containers (container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, owner_company, consignee_shipper, booking_bl_number, block, status, lifecycle_state, empty_grade, arrival_mode, customs_status, do_status, gross_weight_kg)
                            VALUES (?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, ?, 'EMPTY', 'expected', 'EXPECTED', 'CLEAN_AVAILABLE', 'TRUCK', 'SPPB_CLEARED', 'RELEASED', ?)")
                            ->execute([$newCn, $isoRepo, $size, $line, $line, $line, $repoNo, $is20Repo ? 2300 : 3800]);
                        $pdo->prepare("INSERT IGNORE INTO preadvice (pre_gate_code, truck_plate, driver_name, company, container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, booking_bl_number, consignee_shipper, target_block, arrival_mode, declared_weight_kg, actual_weight_kg, status)
                            VALUES (?, ?, 'Sopir Pasokan Empty', 'PT Depo Haulage Priok', ?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, 'EMPTY', 'TRUCK', ?, ?, 'SCHEDULED')")
                            ->execute([$pgCode, $plIn, $newCn, $isoRepo, $size, $line, $repoNo, $line, $is20Repo ? 2300 : 3800, $is20Repo ? 2300 : 3800]);
                    }
                }
                if ($mode === 'RAIL') {
                    cidp_sync_train_loads($pdo);
                }
                $followUpNote = ($mode === 'RAIL')
                    ? ' Pasokan Empty telah masuk di rangkaian KA Inbound siap bongkar ke Yard.'
                    : ' Truk pasokan Empty telah masuk daftar antrean fleksibel di halaman Trucking siap Gate-In!';
            }

            $stat = !empty($picked) ? 'IN_TRANSIT' : 'REQUESTED';
            $pdo->prepare("INSERT INTO reposition_orders (repo_number, shipping_line, direction, transport_mode, origin, destination, size_type, qty_containers, containers_csv, reason, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $repoNo, $line, $dir, $mode, $orig, $dest, $size, $qty,
                    !empty($picked) ? implode(', ', $picked) : null,
                    $dir === 'SURPLUS_OUT_TO_PORT' ? 'Penyeimbangan stok empty melebihi batas maksimum' : 'Permintaan pasokan stok empty di bawah batas minimum',
                    $stat
                ]);

            cidp_record_event($pdo, 'REPOSITION_ORDER_CREATED', $picked[0] ?? '-', [
                'flow_type' => 'REPOSITION', 'actor_role' => 'Planner Empty Depot',
                'notes' => "Order Reposisi {$repoNo} ({$dir}) untuk {$line} via {$mode}: " . (!empty($picked) ? implode(', ', $picked) : '-') . ".{$followUpNote}",
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Order Reposisi {$repoNo} ({$line} • " . count($picked) . "/{$qty} unit {$size}) via {$mode} siap diproses!{$followUpNote}",
            ]);
            break;
        }

        // =====================================================================
        // 5B. ALUR KERETA JADWAL & OPERATOR-DRIVEN (KOSONG vs BAWA BARANG)
        // =====================================================================
        case 'rail_arrive_empty': {
            cidp_enforce_api_capability('dispatch_ops', 'Kedatangan Kereta Kosong');
            cidp_ensure_rail_schedules($pdo);
            $trainCode = strtoupper(trim((string)($in['train_code'] ?? 'KA 2519')));
            $wagonsCap = max(4, min(30, (int)($in['total_wagons'] ?? 8)));

            $stTr = $pdo->prepare("SELECT * FROM trains WHERE UPPER(train_code) = ? LIMIT 1");
            $stTr->execute([$trainCode]);
            $tr = $stTr->fetch(PDO::FETCH_ASSOC);
            if (!$tr) {
                throw new Exception("Jadwal kereta {$trainCode} tidak ditemukan.");
            }
            if (strtoupper((string)($tr['direction'] ?? 'OUTBOUND')) !== 'OUTBOUND') {
                throw new Exception("{$trainCode} adalah jadwal INBOUND dari pelabuhan. Pilih jadwal OUTBOUND untuk Kereta Datang Kosong.");
            }

            // Kembalikan kereta keluar lain yang sedang kosong di Track-02 ke status scheduled
            $pdo->prepare("UPDATE trains SET status = 'scheduled', arrival_kind = 'NONE', loaded_wagons = 0, arrival_time = NULL, departure_time = NULL, sched_time = NULL WHERE direction = 'OUTBOUND' AND train_code <> ? AND loaded_wagons = 0 AND status IN ('loading','arrived')")
                ->execute([$trainCode]);

            $arrClock = date('H:i:s') . ' WIB';
            $schedArrTxt = "Tiba {$arrClock}";
            $pdo->prepare("UPDATE trains SET status = 'loading', arrival_kind = 'EMPTY', loaded_wagons = 0, total_wagons = ?, sched_time = ?, arrival_time = NOW(), departure_time = NULL WHERE id = ?")
                ->execute([$wagonsCap, $schedArrTxt, $tr['id']]);
            cidp_sync_train_loads($pdo);

            $stYardAssigned = $pdo->prepare("SELECT COUNT(*) FROM containers WHERE assigned_train_code = ? AND status = 'in_yard'");
            $stYardAssigned->execute([$trainCode]);
            $yardAssigned = (int)$stYardAssigned->fetchColumn();

            cidp_record_event($pdo, 'RAIL_ARRIVED_EMPTY', '-', [
                'equipment_id' => 'TRK-02', 'flow_type' => 'RAIL_EMPTY_ARRIVAL',
                'actor_role' => 'Dispatcher Siding KA',
                'notes' => "[{$trainCode}] Rangkaian Kereta Datang KOSONG tiba di Track-02 pukul {$arrClock} ({$wagonsCap} gerbong siap muat • {$yardAssigned} kontainer lapangan terjadwal ke {$trainCode}).",
            ]);
            cidp_invalidate_live_twin_cache();

            echo json_encode([
                'success'             => true,
                'train_code'          => $trainCode,
                'action_time'         => $arrClock,
                'total_wagons'        => $wagonsCap,
                'assigned_yard_count' => $yardAssigned,
                'message'             => "{$trainCode} tiba di Track-02 pukul {$arrClock} sebagai Kereta Datang Kosong ({$wagonsCap} Gerbong Siap Muat)! Ada {$yardAssigned} kontainer siap dialokasikan.",
            ]);
            break;
        }

        case 'rail_arrive_loaded': {
            cidp_enforce_api_capability('dispatch_ops', 'Kedatangan Kereta Bawa Barang');
            cidp_ensure_rail_schedules($pdo);
            $trainCode = strtoupper(trim((string)($in['train_code'] ?? 'KA 2518')));
            $batchSize = max(1, min(30, (int)($in['batch_size'] ?? 6)));

            $stTr = $pdo->prepare("SELECT * FROM trains WHERE UPPER(train_code) = ? LIMIT 1");
            $stTr->execute([$trainCode]);
            $tr = $stTr->fetch(PDO::FETCH_ASSOC);
            if (!$tr) {
                throw new Exception("Jadwal kereta {$trainCode} tidak ditemukan.");
            }
            if (strtoupper((string)($tr['direction'] ?? 'INBOUND')) !== 'INBOUND') {
                throw new Exception("{$trainCode} adalah jadwal OUTBOUND ke pelabuhan. Pilih jadwal INBOUND (mis. KA 2518 / KA 2520) untuk Kereta Datang Bawa Barang.");
            }

            // Jika ada kereta INBOUND lain yang kosong di Track-01, kembalikan ke standby scheduled
            $pdo->prepare("UPDATE trains SET status = 'scheduled', arrival_kind = 'NONE', loaded_wagons = 0, arrival_time = NULL, departure_time = NULL, sched_time = NULL WHERE direction = 'INBOUND' AND train_code <> ? AND loaded_wagons = 0 AND status IN ('arrived','unloading')")
                ->execute([$trainCode]);

            $stExp = $pdo->prepare("SELECT * FROM containers
                WHERE status = 'expected' AND arrival_mode = 'RAIL'
                ORDER BY (UPPER(COALESCE(assigned_train_code,'')) = ?) DESC, id ASC
                LIMIT {$batchSize}");
            $stExp->execute([$trainCode]);
            $incomingRows = $stExp->fetchAll(PDO::FETCH_ASSOC);

            // Jika stok pre-advice RAIL expected habis, buat manifest batch impor RAIL beragam tipe/blok otomatis
            if (empty($incomingRows)) {
                $linesAuto   = [['Maersk Line','MAEU'],['MSC Mediterranean','MSCU'],['CMA CGM','CMAU'],['Ocean Network Express','ONEU'],['Evergreen Line','EGLV'],['Hapag-Lloyd','HLXU']];
                $partiesAuto = ['PT Astra Komponen Cikarang','PT Polychem Industri Bekasi','PT Unilever Cikarang','PT Denso Cikarang','PT Honda Prospect Motor','PT Panasonic Manufacturing'];
                $profiles    = [
                    ['45G1', '40FT HIGH CUBE',        'dry',    'IMPORT_FULL', 'FULL',  'PENDING', 'PIB'],
                    ['22G1', '20FT STANDARD',         'dry',    'IMPORT_FULL', 'FULL',  'PENDING', 'PIB'],
                    ['45G1', '40FT HIGH CUBE',        'dry',    'IMPORT_FULL', 'FULL',  'PENDING', 'PIB'],
                    ['45R1', '40FT HIGH CUBE REEFER', 'reefer', 'IMPORT_FULL', 'FULL',  'PENDING', 'PIB'],
                    ['22G1', '20FT STANDARD',         'dry',    'IMPORT_FULL', 'FULL',  'PENDING', 'PIB'],
                    ['45G1', '40FT EMPTY',            'empty',  'EMPTY_RETURN','EMPTY', 'SPPB_CLEARED', 'PIB'],
                ];
                $spawnCnt = min(6, $batchSize);
                $insAutoC = $pdo->prepare("INSERT INTO containers
                    (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, seal_number, gross_weight_kg, customs_status, customs_doc_type, do_status, block, status, arrival_mode, departure_mode, assigned_train_code)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'EXPECTED', ?, ?, ?, ?, ?, ?, 'PENDING', 'OUTSIDE', 'expected', 'RAIL', 'TRUCK', ?)");
                $incomingRows = [];
                for ($s = 0; $s < $spawnCnt; $s++) {
                    $lnA   = $linesAuto[$s % count($linesAuto)];
                    $prof  = $profiles[$s % count($profiles)];
                    $cnNew = $lnA[1] . rand(7100000, 7999999);
                    $wtN   = ($prof[4] === 'EMPTY') ? 3850 : (21500 + $s * 950);
                    $blN   = 'BL-RAIL-' . date('His') . '-' . ($s + 1);
                    $insAutoC->execute([
                        $cnNew, $prof[0], $prof[1], $prof[2], $lnA[0], $lnA[0],
                        $prof[3], $prof[4], $blN, $partiesAuto[$s % count($partiesAuto)],
                        'SL-RL-' . rand(10000, 99999), $wtN, $prof[5], $prof[6], $trainCode
                    ]);
                    $incomingRows[] = [
                        'container_number'  => $cnNew,
                        'iso_code'          => $prof[0],
                        'size_type'         => $prof[1],
                        'cargo_type'        => $prof[2],
                        'flow_direction'    => $prof[3],
                        'load_status'       => $prof[4],
                        'customs_status'    => $prof[5],
                        'customs_doc_type'  => $prof[6],
                        'booking_bl_number' => $blN,
                    ];
                }
            }

            $arrivedCns = [];
            $claimedTargets = [];
            $targetSummary = [];
            foreach ($incomingRows as $idxR => $ir) {
                $cn = (string)$ir['container_number'];
                $wagonNo = 'G' . str_pad((string)($idxR + 1), 2, '0', STR_PAD_LEFT);
                $recTgt = cidp_resolve_rail_inbound_target($pdo, $ir, $claimedTargets);
                $pdo->prepare("UPDATE containers SET status = 'on_rail', block = 'RAIL', bay = ?, `row` = '1', tier = '1', lifecycle_state = 'ON_RAIL_INBOUND', arrival_mode = 'RAIL', assigned_train_code = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                    ->execute([$wagonNo, $trainCode, $cn]);
                try {
                    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW(), gate_scan_locked = 1, assigned_train_code = ?, target_block = ?, action_recorded_at = NOW() WHERE container_number = ?")
                        ->execute([$trainCode, $recTgt['block'], $cn]);
                } catch (Throwable $e) {}
                $arrivedCns[] = $cn;
                $targetSummary[] = "{$cn} -> {$recTgt['code']}";
            }

            $totalOnTr = max($tr['total_wagons'] ?: 8, count($arrivedCns));
            $arrClockIn = date('H:i:s') . ' WIB';
            $schedArrIn = "Tiba {$arrClockIn}";
            $pdo->prepare("UPDATE trains SET status = 'arrived', arrival_kind = 'LOADED', total_wagons = ?, sched_time = ?, arrival_time = NOW(), departure_time = NULL WHERE id = ?")
                ->execute([$totalOnTr, $schedArrIn, $tr['id']]);
            cidp_sync_train_loads($pdo);

            cidp_record_event($pdo, 'RAIL_ARRIVED_LOADED', $arrivedCns[0] ?? '-', [
                'equipment_id' => 'TRK-01', 'flow_type' => 'RAIL_LOADED_ARRIVAL',
                'actor_role' => 'Dispatcher Siding KA',
                'notes' => "[{$trainCode}] Kereta Datang BAWA BARANG tiba di Track-01 pukul {$arrClockIn} membawa " . count($arrivedCns) . " kontainer (" . implode(', ', $targetSummary) . "). Siap dibongkar otomatis ke Yard.",
            ]);
            cidp_invalidate_live_twin_cache();

            echo json_encode([
                'success'     => true,
                'train_code'  => $trainCode,
                'action_time' => $arrClockIn,
                'count'       => count($arrivedCns),
                'containers'  => $arrivedCns,
                'targets'     => $targetSummary,
                'message'     => "{$trainCode} tiba di Track-01 pukul {$arrClockIn} membawa " . count($arrivedCns) . " kontainer dengan slot tujuan otomatis!",
            ]);
            break;
        }

        case 'rail_assign_container_train': {
            cidp_enforce_api_capability('dispatch_ops', 'Atur Alokasi Kereta Kontainer');
            cidp_ensure_rail_schedules($pdo);
            $cn = strtoupper(trim((string)($in['container_number'] ?? '')));
            $trainCode = strtoupper(trim((string)($in['train_code'] ?? '')));
            if ($cn === '' || $trainCode === '') {
                throw new Exception('Nomor kontainer dan jadwal kereta tujuan wajib dipilih.');
            }
            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan.");
            }
            if ($ctr['status'] === 'on_rail' && strtoupper((string)$ctr['assigned_train_code']) !== $trainCode) {
                throw new Exception("Kontainer {$cn} sudah berada di atas gerbong {$ctr['assigned_train_code']}. Bongkar dulu jika ingin memindahkan jadwal.");
            }
            $stT = $pdo->prepare("SELECT direction FROM trains WHERE UPPER(train_code) = ? LIMIT 1");
            $stT->execute([$trainCode]);
            $tDir = strtoupper((string)($stT->fetchColumn() ?: 'OUTBOUND'));

            if ($tDir === 'INBOUND') {
                $pdo->prepare("UPDATE containers SET arrival_mode = 'RAIL', assigned_train_code = ? WHERE container_number = ?")->execute([$trainCode, $cn]);
            } else {
                $pdo->prepare("UPDATE containers SET departure_mode = 'RAIL', assigned_train_code = ? WHERE container_number = ?")->execute([$trainCode, $cn]);
            }
            try {
                $pdo->prepare("UPDATE preadvice SET assigned_train_code = ? WHERE container_number = ?")->execute([$trainCode, $cn]);
                $pdo->prepare("UPDATE work_orders SET train_code = ? WHERE container_number = ? AND status IN ('QUEUED','IN_PROGRESS')")->execute([$trainCode, $cn]);
            } catch (Throwable $e) {}

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success'          => true,
                'container_number' => $cn,
                'train_code'       => $trainCode,
                'message'          => "Kontainer {$cn} berhasil diatur ke jadwal kereta {$trainCode}.",
            ]);
            break;
        }

        case 'rail_order_operator': {
            cidp_enforce_api_capability('dispatch_ops', 'Perintah Operator Siding KA');
            cidp_ensure_rail_schedules($pdo);
            $orderMode = strtoupper(trim((string)($in['order_mode'] ?? 'LOAD')));
            $trainCode = strtoupper(trim((string)($in['train_code'] ?? ($orderMode === 'UNLOAD' ? 'KA 2518' : 'KA 2519'))));
            $execNow   = !empty($in['execute_now']);
            $targets   = $in['containers'] ?? [];
            if (is_string($targets)) {
                $targets = array_filter(array_map('trim', explode(',', $targets)));
            }
            if (empty($targets) && !empty($in['container_number'])) {
                $targets = [strtoupper(trim((string)$in['container_number']))];
            }

            $stTr = $pdo->prepare("SELECT * FROM trains WHERE UPPER(train_code) = ? LIMIT 1");
            $stTr->execute([$trainCode]);
            $tr = $stTr->fetch(PDO::FETCH_ASSOC);
            if (!$tr) {
                throw new Exception("Jadwal kereta {$trainCode} tidak ditemukan.");
            }

            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $ordered = [];
            $skipped = [];

            if ($orderMode === 'LOAD') {
                if (strtoupper((string)($tr['direction'] ?? 'OUTBOUND')) !== 'OUTBOUND') {
                    throw new Exception("{$trainCode} bukan kereta OUTBOUND (Track-02).");
                }
                if (!in_array(strtolower((string)$tr['status']), ['loading', 'arrived'], true)) {
                    throw new Exception("Track-02 KOSONG — {$trainCode} belum tiba di rel! Klik 'Datangkan Kereta Kosong' terlebih dahulu.");
                }
                cidp_sync_train_loads($pdo);
                $stTrR = $pdo->prepare("SELECT * FROM trains WHERE id = ? LIMIT 1");
                $stTrR->execute([$tr['id']]);
                $tr = $stTrR->fetch(PDO::FETCH_ASSOC) ?: $tr;
                $totWagons = max(1, (int)$tr['total_wagons']);
                $freeCap = max(0, $totWagons - (int)$tr['loaded_wagons']);
                if ($freeCap <= 0) {
                    throw new Exception("Seluruh gerbong {$trainCode} ({$totWagons} GD) sudah FULL! Silakan klik 'Berangkatkan Kereta'.");
                }

                // Peta nomor gerbong yang sudah terpakai (G01..Gxx)
                $usedWagons = [];
                $stUsedW = $pdo->prepare("SELECT bay FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = ?");
                $stUsedW->execute([$trainCode]);
                foreach ($stUsedW->fetchAll(PDO::FETCH_COLUMN) as $wb) {
                    $wn = (int)preg_replace('/\D/', '', (string)$wb);
                    if ($wn >= 1) $usedWagons[$wn] = true;
                }
                $nextFreeWagonIdx = function () use (&$usedWagons, $totWagons): int {
                    for ($w = 1; $w <= $totWagons; $w++) {
                        if (empty($usedWagons[$w])) {
                            $usedWagons[$w] = true;
                            return $w - 1;
                        }
                    }
                    return count($usedWagons);
                };

                if (empty($targets)) {
                    $stQ = $pdo->prepare("SELECT container_number FROM containers
                        WHERE status = 'in_yard'
                          AND UPPER(COALESCE(block,'')) NOT IN ('GATE','OUTSIDE','RAIL','CFS','')
                          AND (
                              UPPER(COALESCE(block,'')) = 'D'
                              OR UPPER(COALESCE(assigned_train_code,'')) = ?
                              OR UPPER(COALESCE(departure_mode,'')) = 'RAIL'
                              OR UPPER(COALESCE(flow_direction,'')) IN ('EXPORT_FULL','REPOSITION','EMPTY_RETURN')
                              OR UPPER(COALESCE(load_status,'')) = 'EMPTY'
                          )
                          AND (load_status = 'EMPTY' OR UPPER(COALESCE(customs_status,'')) IN ('SPPB_CLEARED','NPE_ISSUED'))
                          AND UPPER(COALESCE(customs_status,'')) NOT IN ('RED_LANE_CHECK','INSPECTION','RED_LINE','DOC_HOLD','VGM_HOLD')
                        ORDER BY
                          (UPPER(COALESCE(block,'')) = 'D') DESC,
                          (UPPER(COALESCE(departure_mode,'')) = 'RAIL') DESC,
                          (UPPER(COALESCE(assigned_train_code,'')) = ?) DESC,
                          (UPPER(COALESCE(customs_status,'')) IN ('SPPB_CLEARED','NPE_ISSUED')) DESC,
                          COALESCE(vessel_closing_time,'2099-12-31 23:59:59') ASC,
                          COALESCE(gate_in_time,'2099-12-31 23:59:59') ASC,
                          id ASC
                        LIMIT {$freeCap}");
                    $stQ->execute([$trainCode, $trainCode]);
                    $targets = $stQ->fetchAll(PDO::FETCH_COLUMN);
                }
                if (empty($targets)) {
                    throw new Exception("Belum ada kontainer Ekspor / Empty di lapangan (NPE_ISSUED / SPPB_CLEARED / Empty bebas Hold) yang siap dimuat ke {$trainCode}.");
                }

                foreach ($targets as $cnRaw) {
                    $cn = strtoupper(trim((string)$cnRaw));
                    if ($cn === '') continue;
                    $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                    $stC->execute([$cn]);
                    $cRow = $stC->fetch(PDO::FETCH_ASSOC);
                    if (!$cRow || $cRow['status'] !== 'in_yard') {
                        $skipped[] = "{$cn}: bukan berstatus di Yard (status=" . ($cRow['status'] ?? '?') . ")";
                        continue;
                    }
                    if (($cRow['load_status'] ?? 'FULL') === 'FULL' && !in_array(strtoupper((string)($cRow['customs_status'] ?? '')), ['SPPB_CLEARED', 'NPE_ISSUED'], true)) {
                        $skipped[] = "{$cn}: belum NPE/SPPB Bea Cukai ({$cRow['customs_status']})";
                        continue;
                    }
                    $errs = cidp_get_unresolved_container_errors($pdo, $cn, ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
                    if (!empty($errs)) {
                        $skipped[] = "{$cn}: " . $errs[0];
                        continue;
                    }
                    if (count($ordered) >= $freeCap) {
                        $skipped[] = "{$cn}: kapasitas gerbong {$trainCode} sudah FULL";
                        continue;
                    }

                    $fromBlock   = strtoupper(trim((string)($cRow['block'] ?: 'YARD')));
                    $fromBayNum  = max(1, (int)($cRow['bay'] ?: 1));
                    $fromRowNum  = max(1, (int)($cRow['row'] ?: 1));
                    $fromTierNum = max(1, (int)($cRow['tier'] ?: 1));
                    $fromCode    = !empty($cRow['block'])
                        ? sprintf('%s-B%02d-R%02d-T%02d', $fromBlock, $fromBayNum, $fromRowNum, $fromTierNum)
                        : 'YARD';
                    $fromRule    = cidp_resolve_block_operator($pdo, ($fromBlock !== 'YARD' && $fromBlock !== '') ? $fromBlock : 'B');

                    $pdo->prepare("UPDATE containers SET assigned_train_code = ?, departure_mode = 'RAIL' WHERE container_number = ?")->execute([$trainCode, $cn]);

                    $chkWo = $pdo->prepare("SELECT id, wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_RAIL' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
                    $chkWo->execute([$cn]);
                    $exWo = $chkWo->fetch(PDO::FETCH_ASSOC);
                    if ($exWo) {
                        $woNo = $exWo['wo_number'];
                        $pdo->prepare("UPDATE work_orders SET train_code = ?, notes = ? WHERE id = ?")
                            ->execute([$trainCode, "Perintah Operator Muat {$cn} ({$fromCode}) ke gerbong {$trainCode}", $exWo['id']]);
                    } else {
                        $woNo = 'WO-RL-' . substr(md5($cn . microtime(true)), 0, 5) . '-' . rand(10, 99);
                        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, equipment_id, operator_name, train_code, status, notes)
                            VALUES (?, ?, 'LOAD_YARD_TO_RAIL', 'HIGH', ?, 'RAIL', ?, ?, ?, 'QUEUED', ?)")
                            ->execute([$woNo, $cn, $fromCode, $railRule['equipment_id'], $railRule['operator_name'], $trainCode, "Perintah Operator Muat {$cn} dari {$fromCode} ke gerbong {$trainCode}"]);
                    }

                    if ($execNow) {
                        $is20 = stripos((string)($cRow['size_type'] ?? ''), '20') !== false;
                        $fee  = $is20 ? 275000.0 : 375000.0;
                        $wIdx = $nextFreeWagonIdx();
                        $wagonCode = sprintf('G%02d', $wIdx + 1);

                        $pdo->prepare("UPDATE containers SET status = 'on_rail', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', block = 'RAIL', bay = ?, `row` = '1', tier = '1', assigned_train_code = ?, departure_mode = 'RAIL' WHERE container_number = ?")
                            ->execute([$wagonCode, $trainCode, $cn]);
                        if ($fromBlock !== '' && !in_array($fromBlock, ['YARD', 'GATE', 'OUTSIDE', 'RAIL', 'CFS'], true)) {
                            cidp_restack_column_after_pickup($pdo, $fromBlock, $fromBayNum, $fromRowNum, $fromTierNum);
                        }
                        $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_RAIL' AND status <> 'COMPLETED'")
                            ->execute([$cn]);
                        $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                            'billable_party' => $cRow['consignee_shipper'] ?: ($cRow['owner_company'] ?: 'Shipper Ekspor'),
                            'category'       => 'RAIL_LOADING',
                            'service_type'   => "Lift-On Muat Gerbong {$trainCode} ({$cn})",
                            'column'         => 'lolo_amount',
                            'amount'         => $fee,
                        ]);
                        cidp_record_event($pdo, 'RAIL_LOADING', $cn, [
                            'equipment_id'    => $railRule['equipment_id'],
                            'from_block'      => $fromBlock,
                            'to_block'        => 'RAIL',
                            'operator_name'   => $railRule['operator_name'],
                            'actor_role'      => 'Operator Siding KA',
                            'billable_amount' => $fee,
                            'notes'           => "[{$trainCode}] Operator memuat {$cn} dari {$fromCode} via {$fromRule['equipment_id']} + CDP-TT-01 ke {$wagonCode} ({$trainCode}) • Faktur {$invNo}.",
                            'meta'            => [
                                'mode'       => 'LOAD',
                                'train_code' => $trainCode,
                                'wagon_code' => $wagonCode,
                                'wagon_idx'  => $wIdx,
                                'from_block' => $fromBlock,
                                'from_bay'   => $fromBayNum,
                                'from_row'   => $fromRowNum,
                                'from_tier'  => $fromTierNum,
                                'from_code'  => $fromCode,
                                'src_eq'     => $fromRule['equipment_id'],
                                'rail_eq'    => $railRule['equipment_id'],
                                'truck_id'   => 'CDP-TT-01',
                                'size_type'  => (string)($cRow['size_type'] ?? '40FT HIGH CUBE'),
                                'cargo_type' => (string)($cRow['cargo_type'] ?? 'dry'),
                            ],
                        ]);
                    } else {
                        cidp_record_event($pdo, 'WO_RAIL_LOAD_ORDERED', $cn, [
                            'equipment_id' => $railRule['equipment_id'], 'from_block' => $fromBlock, 'to_block' => 'RAIL',
                            'operator_name' => $railRule['operator_name'], 'actor_role' => 'Dispatcher Siding KA',
                            'notes' => "[{$trainCode}] Perintah WO Muat Kereta {$woNo} dikirim ke Operator {$railRule['equipment_id']} ({$railRule['operator_name']}) untuk memindahkan {$cn} ke {$trainCode}.",
                        ]);
                    }
                    $ordered[] = "{$cn} ({$woNo})";
                }
            } else {
                // UNLOAD: Bongkar dari kereta datang Track-01 ke Yard
                if (strtoupper((string)($tr['direction'] ?? 'INBOUND')) !== 'INBOUND') {
                    throw new Exception("{$trainCode} bukan kereta INBOUND (Track-01).");
                }
                if (!in_array(strtolower((string)$tr['status']), ['arrived', 'unloading'], true)) {
                    throw new Exception("Track-01 KOSONG — kereta {$trainCode} belum tiba! Klik 'Datangkan Kereta Bawa Barang' terlebih dahulu.");
                }
                if (empty($targets)) {
                    $stU = $pdo->prepare("SELECT container_number FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = ? ORDER BY id ASC LIMIT 30");
                    $stU->execute([$trainCode]);
                    $targets = $stU->fetchAll(PDO::FETCH_COLUMN);
                }
                if (empty($targets)) {
                    throw new Exception("Tidak ada kontainer di atas gerbong {$trainCode} yang perlu dibongkar ke Yard.");
                }
                $claimedUnloadKeys = [];
                foreach ($targets as $seqIdx => $cnRaw) {
                    $cn = strtoupper(trim((string)$cnRaw));
                    if ($cn === '') continue;
                    $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                    $stC->execute([$cn]);
                    $cRow = $stC->fetch(PDO::FETCH_ASSOC);
                    if (!$cRow || $cRow['status'] !== 'on_rail') {
                        $skipped[] = "{$cn}: bukan berstatus on_rail";
                        continue;
                    }
                    $wagonStr = strtoupper(trim((string)($cRow['bay'] ?? '')));
                    $wIdxNum  = (int)preg_replace('/\D/', '', $wagonStr);
                    $wIdx     = ($wIdxNum >= 1) ? ($wIdxNum - 1) : (int)$seqIdx;
                    $wagonCode = $wagonStr !== '' ? $wagonStr : sprintf('G%02d', $wIdx + 1);

                    $rec   = cidp_resolve_rail_inbound_target($pdo, $cRow, $claimedUnloadKeys);
                    $yRule = cidp_resolve_block_operator($pdo, (string)$rec['block']);

                    $chkWo = $pdo->prepare("SELECT id, wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
                    $chkWo->execute([$cn]);
                    $exWo = $chkWo->fetch(PDO::FETCH_ASSOC);
                    if ($exWo) {
                        $woNo = $exWo['wo_number'];
                        $pdo->prepare("UPDATE work_orders SET to_block = ?, to_bay = ?, to_row = ?, to_tier = ?, equipment_id = ?, operator_name = ?, train_code = ?, notes = ? WHERE id = ?")
                            ->execute([$rec['block'], $rec['bay'], $rec['row'], $rec['tier'], $yRule['equipment_id'], $yRule['operator_name'], $trainCode, "Bongkar dari {$trainCode} ({$wagonCode}) ke slot Yard {$rec['code']}", $exWo['id']]);
                    } else {
                        $woNo = 'WO-RU-' . substr(md5($cn . microtime(true)), 0, 5) . '-' . rand(10, 99);
                        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, train_code, status, notes)
                            VALUES (?, ?, 'UNLOAD_RAIL_TO_YARD', 'HIGH', ?, ?, ?, ?, ?, ?, ?, ?, 'QUEUED', ?)")
                            ->execute([$woNo, $cn, "{$trainCode} ({$wagonCode})", $rec['block'], $rec['bay'], $rec['row'], $rec['tier'], $yRule['equipment_id'], $yRule['operator_name'], $trainCode, "Bongkar {$cn} dari gerbong {$trainCode} ({$wagonCode}) menuju Yard {$rec['code']}"]);
                    }

                    if ($execNow) {
                        $is20 = stripos((string)($cRow['size_type'] ?? ''), '20') !== false;
                        $fee  = $is20 ? 275000.0 : 375000.0;
                        $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, lifecycle_state = 'STACKED_IN_YARD', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                            ->execute([$rec['block'], $rec['bay'], $rec['row'], $rec['tier'], $cn]);
                        $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status <> 'COMPLETED'")
                            ->execute([$cn]);
                        if (($cRow['load_status'] ?? 'FULL') === 'FULL' && ($cRow['customs_status'] ?? '') !== 'SPPB_CLEARED' && function_exists('cidp_apply_ceisa_risk_decision')) {
                            cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'RAIL_UNLOAD_AUTO']);
                        }
                        cidp_recompute_container_holds($pdo, $cn);
                        $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                            'billable_party' => $cRow['consignee_shipper'] ?: ($cRow['owner_company'] ?: 'Consignee Impor'),
                            'category'       => 'RAIL_UNLOADING',
                            'service_type'   => "Lift-Off Bongkar Gerbong {$trainCode} ({$cn})",
                            'column'         => 'lolo_amount',
                            'amount'         => $fee,
                        ]);
                        cidp_record_event($pdo, 'RAIL_UNLOADING', $cn, [
                            'equipment_id'    => $yRule['equipment_id'],
                            'from_block'      => 'RAIL',
                            'to_block'        => $rec['block'],
                            'operator_name'   => $yRule['operator_name'],
                            'actor_role'      => 'Operator Siding KA',
                            'billable_amount' => $fee,
                            'notes'           => "[{$trainCode}] Operator membongkar {$cn} dari {$wagonCode} -> {$railRule['equipment_id']} -> CDP-TT-02 -> {$yRule['equipment_id']} ke Yard {$rec['code']} (WO {$woNo}) • Faktur {$invNo}.",
                            'meta'            => [
                                'mode'       => 'UNLOAD',
                                'train_code' => $trainCode,
                                'wagon_code' => $wagonCode,
                                'wagon_idx'  => $wIdx,
                                'to_block'   => $rec['block'],
                                'to_bay'     => $rec['bay_num'],
                                'to_row'     => $rec['row_num'],
                                'to_tier'    => $rec['tier_num'],
                                'to_code'    => $rec['code'],
                                'dest_eq'    => $yRule['equipment_id'],
                                'rail_eq'    => $railRule['equipment_id'],
                                'truck_id'   => 'CDP-TT-02',
                                'size_type'  => (string)($cRow['size_type'] ?? '40FT HIGH CUBE'),
                                'cargo_type' => (string)($cRow['cargo_type'] ?? 'dry'),
                            ],
                        ]);
                    } else {
                        cidp_record_event($pdo, 'WO_RAIL_UNLOAD_ORDERED', $cn, [
                            'equipment_id' => $yRule['equipment_id'], 'from_block' => 'RAIL', 'to_block' => $rec['block'],
                            'operator_name' => $yRule['operator_name'], 'actor_role' => 'Dispatcher Siding KA',
                            'notes' => "[{$trainCode}] Perintah WO Bongkar Kereta {$woNo} dikirim ke Operator {$yRule['equipment_id']} untuk memindahkan {$cn} ke Yard {$rec['code']}.",
                        ]);
                    }
                    $ordered[] = "{$cn} -> {$rec['code']} ({$woNo})";
                }
            }

            if (empty($ordered) && !empty($skipped)) {
                throw new Exception("Tidak ada kontainer yang dapat diproses: " . implode(' • ', array_slice($skipped, 0, 3)));
            }

            cidp_sync_train_loads($pdo);
            if ($orderMode === 'UNLOAD' && $execNow) {
                $stRemU = $pdo->prepare("SELECT COUNT(*) FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = ?");
                $stRemU->execute([$trainCode]);
                if ((int)$stRemU->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE trains SET arrival_kind = 'EMPTY' WHERE id = ?")->execute([$tr['id']]);
                } else {
                    $pdo->prepare("UPDATE trains SET status = 'unloading' WHERE id = ?")->execute([$tr['id']]);
                }
            }
            cidp_invalidate_live_twin_cache();
            $actionWord = $execNow ? ($orderMode === 'LOAD' ? 'dimuat ke gerbong' : 'dibongkar ke Yard') : ($orderMode === 'LOAD' ? 'diperintahkan Work Order muat ke gerbong' : 'diperintahkan Work Order bongkar ke Yard');
            $skipNote = !empty($skipped) ? ' (Dilewati: ' . implode('; ', array_slice($skipped, 0, 3)) . ')' : '';
            echo json_encode([
                'success'    => true,
                'order_mode' => $orderMode,
                'train_code' => $trainCode,
                'ordered'    => $ordered,
                'skipped'    => $skipped,
                'message'    => count($ordered) . " kontainer berhasil {$actionWord} ({$trainCode}).{$skipNote}",
            ]);
            break;
        }

        case 'rail_depart_train': {
            cidp_enforce_api_capability('dispatch_ops', 'Berangkatkan Kereta Api');
            cidp_ensure_rail_schedules($pdo);
            $trainCode    = strtoupper(trim((string)($in['train_code'] ?? 'KA 2519')));
            $allowPartial = !empty($in['allow_partial']);

            $stTr = $pdo->prepare("SELECT * FROM trains WHERE UPPER(train_code) = ? LIMIT 1");
            $stTr->execute([$trainCode]);
            $tr = $stTr->fetch(PDO::FETCH_ASSOC);
            if (!$tr) {
                throw new Exception("Rangkaian kereta {$trainCode} tidak ditemukan.");
            }
            $tDir = strtoupper((string)($tr['direction'] ?? 'OUTBOUND'));
            $tStNow = strtolower(trim((string)($tr['status'] ?? 'scheduled')));
            if ($tDir === 'INBOUND' && !in_array($tStNow, ['arrived', 'unloading'], true)) {
                throw new Exception("Track-01 KOSONG — kereta {$trainCode} tidak sedang berada di rel.");
            }
            if ($tDir === 'OUTBOUND' && !in_array($tStNow, ['loading', 'arrived'], true)) {
                throw new Exception("Track-02 KOSONG — kereta {$trainCode} tidak sedang berada di rel.");
            }

            $stOn = $pdo->prepare("SELECT * FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = ? ORDER BY id ASC");
            $stOn->execute([$trainCode]);
            $onRailCtrs = $stOn->fetchAll(PDO::FETCH_ASSOC);

            $depClock = date('H:i:s') . ' WIB';
            $arrPrefix = !empty($tr['arrival_time']) ? ('Tiba ' . date('H:i:s', strtotime((string)$tr['arrival_time'])) . ' • ') : '';
            $schedDepTxt = $arrPrefix . "Brgkt {$depClock}";

            if ($tDir === 'INBOUND') {
                if (!empty($onRailCtrs)) {
                    throw new Exception("Masih ada " . count($onRailCtrs) . " kontainer di atas gerbong {$trainCode}! Perintahkan operator membongkar ke Yard terlebih dahulu sebelum memberangkatkan rangkaian kosong.");
                }
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE trains SET status = 'departed', loaded_wagons = 0, arrival_kind = 'NONE', sched_time = ?, departure_time = NOW() WHERE id = ?")->execute([$schedDepTxt, $tr['id']]);
                cidp_record_event($pdo, 'RAIL_EMPTY_DEPARTED', '-', [
                    'equipment_id' => 'TRK-01', 'flow_type' => 'RAIL_EMPTY_RETURN',
                    'actor_role' => 'Operator Kereta & Transport',
                    'notes' => "[{$trainCode}] Rangkaian kosong selesai bongkar & diberangkatkan kembali dari Track-01 pukul {$depClock} menuju Pelabuhan.",
                ]);
                $pdo->commit();
                cidp_invalidate_live_twin_cache();
                echo json_encode([
                    'success'     => true,
                    'train_code'  => $trainCode,
                    'action_time' => $depClock,
                    'message'     => "Rangkaian {$trainCode} (Kosong selesai bongkar) diberangkatkan dari Track-01 pukul {$depClock}!",
                ]);
                break;
            }

            if (empty($onRailCtrs)) {
                if (!empty($in['allow_empty_return'])) {
                    $pdo->beginTransaction();
                    $pdo->prepare("UPDATE trains SET status = 'departed', loaded_wagons = 0, arrival_kind = 'NONE', sched_time = ?, departure_time = NOW() WHERE id = ?")->execute([$schedDepTxt, $tr['id']]);
                    cidp_record_event($pdo, 'RAIL_EMPTY_DEPARTED', '-', [
                        'equipment_id' => 'TRK-02', 'flow_type' => 'RAIL_EMPTY_RETURN',
                        'actor_role' => 'Operator Kereta & Transport',
                        'notes' => "[{$trainCode}] Rangkaian kosong diberangkatkan keluar dari Track-02 pukul {$depClock}.",
                    ]);
                    $pdo->commit();
                    cidp_invalidate_live_twin_cache();
                    echo json_encode([
                        'success'     => true,
                        'train_code'  => $trainCode,
                        'action_time' => $depClock,
                        'loaded'      => 0,
                        'message'     => "Rangkaian {$trainCode} (kosong) diberangkatkan keluar dari Track-02 pukul {$depClock}!",
                    ]);
                    break;
                }
                throw new Exception("Gerbong {$trainCode} masih KOSONG (0 kontainer)! Perintahkan operator untuk memuat kontainer dari Yard terlebih dahulu sebelum memberangkatkan kereta.");
            }
            $totWag = max(1, (int)($tr['total_wagons'] ?? 8));
            if (!$allowPartial && count($onRailCtrs) < $totWag) {
                http_response_code(409);
                echo json_encode([
                    'success'              => false,
                    'need_confirm_partial' => true,
                    'loaded'               => count($onRailCtrs),
                    'total'                => $totWag,
                    'train_code'           => $trainCode,
                    'message'              => "Muatan {$trainCode} baru " . count($onRailCtrs) . "/{$totWag} gerbong (belum FULL). Muat sisa kontainer atau konfirmasi Berangkat Parsial.",
                ]);
                break;
            }

            $cList = array_map(static fn($r) => (string)$r['container_number'], $onRailCtrs);
            foreach ($cList as $cnChk) {
                cidp_assert_no_unresolved_errors($pdo, $cnChk, 'BERANGKAT KERETA', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
            }

            // Eksekusi keberangkatan kereta secara atomik agar stream/SSE tidak pernah membaca kontainer hilang sebelum status kereta ikut menjadi 'departed'
            $mnfNo = 'MNF-RAIL-' . date('His');
            $queuedOdooInvs = [];
            $pdo->beginTransaction();
            foreach ($onRailCtrs as $cRow) {
                $cn = (string)$cRow['container_number'];
                $pdo->prepare("UPDATE containers SET status = 'departed', lifecycle_state = 'DEPARTED', departure_mode = 'RAIL' WHERE container_number = ?")
                    ->execute([$cn]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND status <> 'COMPLETED'")
                    ->execute([$cn]);
                $is20R = stripos((string)($cRow['size_type'] ?? ''), '20') !== false;
                $railHaulFee = $is20R ? 1250000.0 : 1850000.0;
                $chkHaul = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND invoice_category IN ('RAIL_HAULAGE','EXPORT_INTERMODAL_CYCLE')");
                $chkHaul->execute([$cn]);
                if ((int)$chkHaul->fetchColumn() === 0) {
                    $invCreated = cidp_accrue_smart_invoice($pdo, $cn, [
                        'billable_party' => $cRow['consignee_shipper'] ?: ($cRow['owner_company'] ?: 'Shipper Ekspor'),
                        'category'       => 'RAIL_HAULAGE',
                        'service_type'   => "Angkutan Kereta Intermodal ({$trainCode})",
                        'column'         => 'lolo_amount',
                        'amount'         => $railHaulFee,
                        'skip_odoo_sync' => true,
                    ]);
                    if ($invCreated !== '') {
                        $queuedOdooInvs[] = $invCreated;
                    }
                }
            }

            $pdo->prepare("INSERT INTO transport_manifests (manifest_number, transport_mode, direction, carrier_unit, origin, destination, etd, eta, container_count, containers_csv, status, departed_at)
                VALUES (?, 'RAIL', 'DRYPORT_TO_PORT', ?, 'CIDP Cikarang Dry Port', 'Pelabuhan Tanjung Priok (Pasoso)', NOW(), NOW() + INTERVAL 3 HOUR, ?, ?, 'IN_TRANSIT_TO_PORT', NOW())")
                ->execute([$mnfNo, "{$trainCode} (" . count($cList) . "/{$totWag} GD)", count($cList), implode(', ', $cList)]);

            $pdo->prepare("UPDATE trains SET status = 'departed', loaded_wagons = 0, arrival_kind = 'NONE', sched_time = ?, departure_time = NOW() WHERE id = ?")
                ->execute([$schedDepTxt, $tr['id']]);
            cidp_record_event($pdo, 'MANIFEST_DEPARTED_TO_PORT', $cList[0], [
                'equipment_id' => 'TRK-02', 'flow_type' => 'EXPORT_FULL',
                'actor_role' => 'Operator Kereta & Transport',
                'notes' => "[{$trainCode}] Kereta Api BERANGKAT ke Pelabuhan Tanjung Priok pukul {$depClock} membawa " . count($cList) . " kontainer (Manifest {$mnfNo}: " . implode(', ', $cList) . ").",
            ]);
            $pdo->commit();
            cidp_invalidate_live_twin_cache();

            if (!empty($queuedOdooInvs) && function_exists('cidp_odoo_push_invoice')) {
                foreach ($queuedOdooInvs as $invPush) {
                    try {
                        cidp_odoo_push_invoice($pdo, $invPush);
                    } catch (Throwable $ignoreOdoo) {}
                }
            }

            echo json_encode([
                'success'         => true,
                'train_code'      => $trainCode,
                'action_time'     => $depClock,
                'manifest_number' => $mnfNo,
                'loaded'          => count($cList),
                'message'         => "Kereta {$trainCode} BERANGKAT ke Pelabuhan Tanjung Priok pukul {$depClock} membawa " . count($cList) . " kontainer (Manifest {$mnfNo})!",
            ]);
            break;
        }

        // =====================================================================
        // 6. RAIL / TRANSPORT PLANNING & KONFIRMASI GATE-IN PELABUHAN (ALUR 3.2.6-8)
        // =====================================================================
        case 'dispatch_manifest_to_port': {
            $mode   = strtoupper(trim($in['transport_mode'] ?? 'RAIL'));
            $carrier= trim($in['carrier_unit'] ?? ($mode === 'RAIL' ? 'KA 2519 (30 GD)' : 'Konvoi Haulage Priok'));
            $cList  = $in['containers'] ?? [];
            if (is_string($cList)) {
                $cList = array_filter(array_map('trim', explode(',', $cList)));
            }
            if (empty($cList)) {
                // Ambil otomatis kontainer ekspor isi yang sudah NPE / SPPB_CLEARED berdasarkan prioritas Closing Time terdekat!
                $autoSt = $pdo->query("SELECT container_number FROM containers
                    WHERE flow_direction = 'EXPORT_FULL' AND status IN ('in_yard','on_rail') AND customs_status = 'SPPB_CLEARED'
                    ORDER BY COALESCE(vessel_closing_time, '2099-12-31') ASC LIMIT 6");
                $cList = $autoSt->fetchAll(PDO::FETCH_COLUMN);
            }
            if (empty($cList)) {
                throw new Exception('Belum ada kontainer Ekspor Isi yang sudah terbit NPE untuk diberangkatkan ke pelabuhan!');
            }

            $mnfNo = 'MNF-' . ($mode === 'RAIL' ? 'RAIL' : 'TRK') . '-' . date('His');
            foreach ($cList as $cn) {
                cidp_assert_no_unresolved_errors($pdo, (string)$cn, 'KEBERANGKATAN MANIFEST', ['check_customs_hold' => true, 'check_customs_wo' => true]);
            }
            foreach ($cList as $cn) {
                $pdo->prepare("UPDATE containers SET status = 'departed', lifecycle_state = 'DEPARTED', departure_mode = ? WHERE container_number = ?")
                    ->execute([$mode, $cn]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND status <> 'COMPLETED'")
                    ->execute([$cn]);
                if ($mode === 'RAIL') {
                    $cSzSt = $pdo->prepare("SELECT size_type, consignee_shipper, owner_company FROM containers WHERE container_number = ? LIMIT 1");
                    $cSzSt->execute([$cn]);
                    $cSz = $cSzSt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $is20R = stripos((string)($cSz['size_type'] ?? ''), '20') !== false;
                    $railHaulFee = $is20R ? 1250000.0 : 1850000.0;
                    $chkHaul = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND invoice_category IN ('RAIL_HAULAGE','EXPORT_INTERMODAL_CYCLE')");
                    $chkHaul->execute([$cn]);
                    if ((int)$chkHaul->fetchColumn() === 0) {
                        cidp_accrue_smart_invoice($pdo, (string)$cn, [
                            'billable_party' => $cSz['consignee_shipper'] ?: ($cSz['owner_company'] ?: 'Shipper Ekspor'),
                            'category'       => 'RAIL_HAULAGE',
                            'service_type'   => "Angkutan Kereta Intermodal ({$carrier})",
                            'column'         => 'lolo_amount',
                            'amount'         => $railHaulFee,
                        ]);
                    }
                }
            }

            $pdo->prepare("INSERT INTO transport_manifests (manifest_number, transport_mode, direction, carrier_unit, origin, destination, etd, eta, container_count, containers_csv, status, departed_at)
                VALUES (?, ?, 'DRYPORT_TO_PORT', ?, 'CIDP Cikarang Dry Port', 'Pelabuhan Tanjung Priok', NOW(), NOW() + INTERVAL 3 HOUR, ?, ?, 'IN_TRANSIT_TO_PORT', NOW())")
                ->execute([$mnfNo, $mode, $carrier, count($cList), implode(', ', $cList)]);

            if ($mode === 'RAIL') {
                $pdo->exec("UPDATE trains SET status = 'departed', departure_time = NOW() WHERE train_code LIKE 'KA 2519%' OR status IN ('loading','arrived') ORDER BY id DESC LIMIT 1");
            }
            cidp_sync_train_loads($pdo);

            cidp_record_event($pdo, 'MANIFEST_DEPARTED_TO_PORT', $cList[0], [
                'flow_type' => 'EXPORT_FULL', 'actor_role' => 'Operator Kereta & Transport',
                'notes' => "Manifest {$mnfNo} ({$carrier}) berangkat menuju Pelabuhan Tanjung Priok membawa " . count($cList) . " kontainer (" . implode(', ', $cList) . "). Status: IN TRANSIT TO PORT.",
            ]);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'manifest_number' => $mnfNo,
                'message' => "Manifest {$mnfNo} ({$carrier}) resmi berangkat ke Pelabuhan! Status " . count($cList) . " kontainer kini: IN TRANSIT TO PORT.",
            ]);
            break;
        }

        case 'confirm_port_gate_in': {
            $mnfId = (int)($in['manifest_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM transport_manifests WHERE id = ? LIMIT 1");
            $st->execute([$mnfId]);
            $mnf = $st->fetch(PDO::FETCH_ASSOC);
            if (!$mnf) {
                throw new Exception('Manifest tidak ditemukan.');
            }

            $cList = array_filter(array_map('trim', explode(',', (string)$mnf['containers_csv'])));
            foreach ($cList as $cn) {
                $pdo->prepare("UPDATE containers SET lifecycle_state = 'PORT_GATE_IN_CONFIRMED', port_gate_in_at = NOW() WHERE container_number = ?")
                    ->execute([$cn]);

                $cInfo = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                $cInfo->execute([$cn]);
                $ci = $cInfo->fetch(PDO::FETCH_ASSOC);
                $is20 = stripos((string)($ci['size_type'] ?? ''), '20') !== false;

                // Picu tagihan final angkutan intermodal & tutup siklus ekspor (Section 3.2.8) — hindari double charge jika RAIL_HAULAGE sudah terbit saat keberangkatan
                $chkBilled = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND invoice_category IN ('RAIL_HAULAGE','EXPORT_INTERMODAL_CYCLE')");
                $chkBilled->execute([$cn]);
                $feeFinal = $is20 ? 1250000.0 : 1850000.0;
                if ((int)$chkBilled->fetchColumn() === 0) {
                    cidp_accrue_smart_invoice($pdo, $cn, [
                        'billable_party' => $ci['consignee_shipper'] ?? 'Shipper Ekspor',
                        'category'       => 'EXPORT_INTERMODAL_CYCLE',
                        'service_type'   => "Angkutan & Gate-In Ekspor ({$mnf['manifest_number']})",
                        'column'         => 'lolo_amount',
                        'amount'         => $feeFinal,
                    ]);
                }
                if (!empty($ci['booking_bl_number'])) {
                    $pdo->prepare("UPDATE bookings_bl SET status = 'COMPLETED' WHERE doc_number = ?")->execute([$ci['booking_bl_number']]);
                }

                $loopMsg = $ci ? cidp_recycle_container_next_cycle($pdo, $ci, 'PORT_GATE_IN_CONFIRMED') : '';

                cidp_record_event($pdo, 'PORT_GATE_IN_CONFIRMED', $cn, [
                    'flow_type' => 'EXPORT_FULL', 'actor_role' => 'Terminal Pelabuhan Laut',
                    'billable_amount' => $is20 ? 1250000 : 1850000,
                    'notes' => "Konfirmasi Gate-In Pelabuhan Tanjung Priok diterima untuk {$cn} (Manifest {$mnf['manifest_number']}). {$loopMsg}",
                ]);
            }

            $pdo->prepare("UPDATE transport_manifests SET status = 'ARRIVED_AT_PORT', port_confirmed_at = NOW() WHERE id = ?")->execute([$mnfId]);
            if (strtoupper((string)($mnf['transport_mode'] ?? '')) === 'RAIL') {
                $carrierNm = strtoupper(trim((string)($mnf['carrier_unit'] ?? 'KA 2519')));
                if (preg_match('/KA\s*\d{4}/i', $carrierNm, $mTr)) {
                    $trReset = strtoupper(preg_replace('/\s+/', ' ', trim($mTr[0])));
                    $pdo->prepare("UPDATE trains SET status = 'scheduled', arrival_kind = 'NONE', loaded_wagons = 0, departure_time = NULL WHERE UPPER(train_code) = ?")->execute([$trReset]);
                } else {
                    $pdo->exec("UPDATE trains SET status = 'scheduled', arrival_kind = 'NONE', loaded_wagons = 0, departure_time = NULL WHERE train_code LIKE 'KA 2519%'");
                }
            }
            cidp_sync_train_loads($pdo);

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Konfirmasi Gate-In Pelabuhan Laut untuk Manifest {$mnf['manifest_number']} diterima! Siklus ekspor ditutup & faktur otomatis diterbitkan.",
            ]);
            break;
        }

        // =====================================================================
        // 6C. PERSETUJUAN GATE-OUT EKSPLISIT (WAJIB TAGIHAN LUNAS + DOKUMEN OK)
        // =====================================================================
        case 'approve_gate_out': {
            cidp_enforce_api_capability('gate_ops', 'Persetujuan Gate-Out');
            $trkIdIn   = (int)($in['truck_id'] ?? 0);
            $plateIn   = strtoupper(trim((string)($in['truck_plate'] ?? $in['license_plate'] ?? '')));
            $ctrIn     = strtoupper(trim((string)($in['container_number'] ?? '')));
            $preGateIn = (int)($in['pre_gate_id'] ?? 0);

            $evalAppr = cidp_evaluate_gate_out_clearance($pdo, [
                'truck_id'         => $trkIdIn,
                'truck_plate'      => $plateIn,
                'container_number' => $ctrIn,
                'pre_gate_id'      => $preGateIn,
                'check_approval'   => false,
            ]);

            if ((int)$evalAppr['truck_id'] <= 0) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => 'Data armada truk yang menunggu Gate-Out tidak ditemukan.',
                ]);
                break;
            }

            if (!$evalAppr['can_approve']) {
                http_response_code(409);
                echo json_encode([
                    'success'         => false,
                    'blocked_reason'  => $evalAppr['blocked_reason'] ?: 'BILLING_UNPAID',
                    'billing_paid'    => $evalAppr['billing_paid'],
                    'unpaid_count'    => $evalAppr['unpaid_count'],
                    'unpaid_amount'   => $evalAppr['unpaid_amount'],
                    'unpaid_invoices' => $evalAppr['unpaid_invoices'],
                    'customs_ok'      => $evalAppr['customs_ok'],
                    'do_ok'           => $evalAppr['do_ok'],
                    'ops_ready'       => $evalAppr['ops_ready'],
                    'ref_containers'  => $evalAppr['ref_containers'],
                    'reasons'         => $evalAppr['reasons'],
                    'message'         => 'BELUM BISA DISETUJUI KELUAR: ' . implode(' • ', $evalAppr['reasons']),
                ]);
                break;
            }

            if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
                @session_start();
            }
            $approver = trim((string)($_SESSION['nama_lengkap'] ?? $_SESSION['username'] ?? 'Supervisor Gate Outbound'));
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }

            $apprTrkRow = $pdo->query("SELECT job_type, mission_type, gate_out_lane, container_number FROM trucks WHERE id = " . (int)$evalAppr['truck_id'] . " LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
            $apprOutLane = strtoupper(trim((string)($apprTrkRow['gate_out_lane'] ?? '')));
            if ($apprOutLane === '') {
                $isLclAppr = (($apprTrkRow['mission_type'] ?? '') === 'lcl_pickup');
                $isDropAppr = (($apprTrkRow['job_type'] ?? 'drop_off') === 'drop_off') && empty($apprTrkRow['container_number']);
                $apprOutLane = cidp_pick_gate_lane($pdo, 'OUT', [
                    'cargo_type'        => $isLclAppr ? 'lcl' : ($isDropAppr ? 'empty' : 'dry'),
                    'job_type'          => ($isDropAppr && !$isLclAppr) ? 'drop_off' : 'pick_up',
                    'empty_chassis_out' => $isDropAppr,
                ]);
            }
            $pdo->prepare("UPDATE trucks SET gate_out_approved = 1, gate_out_approved_by = ?, gate_out_approved_at = NOW(), gate_out_lane = COALESCE(NULLIF(gate_out_lane,''), ?) WHERE id = ?")
                ->execute([$approver, $apprOutLane, (int)$evalAppr['truck_id']]);

            $ctrEvent = $evalAppr['primary_container'] ?: ($evalAppr['ref_containers'][0] ?? '-');
            $plateShow = $evalAppr['license_plate'] ?: $plateIn;
            cidp_record_event($pdo, 'GATE_OUT_APPROVED', $ctrEvent, [
                'actor_role' => $approver,
                'notes'      => "Persetujuan Gate-Out DIBERIKAN oleh {$approver} untuk armada {$plateShow}" . ($ctrEvent !== '-' ? " (Ref {$ctrEvent})" : '') . " setelah seluruh tagihan lunas & syarat terpenuhi.",
            ]);
            cidp_invalidate_live_twin_cache();

            echo json_encode([
                'success'           => true,
                'truck_id'          => (int)$evalAppr['truck_id'],
                'license_plate'     => $plateShow,
                'container_number'  => $ctrEvent,
                'gate_out_lane'     => $apprOutLane,
                'gate_out_approved' => true,
                'approved_by'       => $approver,
                'approved_at'       => date('Y-m-d H:i:s'),
                'message'           => "Persetujuan Gate-Out DISETUJUI untuk armada {$plateShow} di lajur {$apprOutLane} (oleh {$approver}). Armada siap rilis/scan keluar!{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 6B. SNAPSHOT RINGAN GATE (SYNC TANPA RELOAD HALAMAN)
        // =====================================================================
        case 'gate_live_snapshot': {
            $autoPuRes = function_exists('cidp_auto_replenish_yard_pickup_preadvice')
                ? cidp_auto_replenish_yard_pickup_preadvice($pdo, 50)
                : ['max_quota' => 50];
            $readyInCnt  = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED' AND COALESCE(gate_scan_locked, 0) = 0 AND COALESCE(arrival_mode, 'TRUCK') = 'TRUCK'")->fetchColumn();
            $lockedCnt   = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'ARRIVED' OR COALESCE(gate_scan_locked, 0) = 1")->fetchColumn();

            $autoPickupList = $pdo->query("SELECT p.pre_gate_code, p.truck_plate, p.driver_name, p.company, p.container_number, p.load_status, p.cargo_type, p.flow_direction, p.size_type, p.target_block, p.cycle_no,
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
            foreach ($autoPickupList as &$apRow) {
                $apRow['slot_code'] = sprintf('%s-B%02d-R%02d-T%02d', $apRow['block'] ?: ($apRow['target_block'] ?: 'A'), (int)($apRow['bay'] ?: 1), (int)($apRow['row'] ?: 1), (int)($apRow['tier'] ?: 1));
                $dm = max(0, (int)($apRow['dwell_mins'] ?? 0));
                $apRow['dwell_label'] = $dm >= 1440 ? (floor($dm / 1440) . 'h ' . floor(($dm % 1440) / 60) . 'j') : ($dm >= 60 ? (floor($dm / 60) . 'j ' . ($dm % 60) . 'm') : ($dm . ' mnt'));
            }
            unset($apRow);

            echo json_encode([
                'success'             => true,
                'ready_in_count'      => $readyInCnt,
                'locked_count'        => $lockedCnt,
                'auto_pickup_quota'   => (int)($autoPuRes['max_quota'] ?? 50),
                'auto_pickup_tickets' => $autoPickupList,
            ]);
            break;
        }

        // =====================================================================
        // 7. PELUNASAN INVOICE BILLING -> OTOMATIS LEPAS HOLD KONTAINER
        // =====================================================================
        case 'pay_invoice_smart': {
            cidp_enforce_api_capability('billing_pay', 'Pelunasan Invoice Billing');
            $invId = (int)($in['invoice_id'] ?? 0);
            $invNoIn = trim((string)($in['invoice_number'] ?? ''));
            $cn    = strtoupper(trim($in['container_number'] ?? ''));

            if ($invId > 0 || $invNoIn !== '') {
                $st = ($invId > 0)
                    ? $pdo->prepare("SELECT * FROM billing_invoices WHERE id = ? LIMIT 1")
                    : $pdo->prepare("SELECT * FROM billing_invoices WHERE invoice_number = ? LIMIT 1");
                $st->execute([$invId > 0 ? $invId : $invNoIn]);
                $inv = $st->fetch(PDO::FETCH_ASSOC);
                if ($inv) {
                    $cn = $inv['container_number'];
                    $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW() WHERE id = ?")->execute([$inv['id']]);
                    if (!empty($inv['invoice_number'])) {
                        cidp_odoo_push_invoice($pdo, (string)$inv['invoice_number']);
                    }
                }
            } elseif ($cn !== '') {
                $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW() WHERE container_number = ?")->execute([$cn]);
                $qInvs = $pdo->prepare("SELECT invoice_number FROM billing_invoices WHERE container_number = ?");
                $qInvs->execute([$cn]);
                foreach ($qInvs->fetchAll(PDO::FETCH_COLUMN) as $pInvNo) {
                    cidp_odoo_push_invoice($pdo, (string)$pInvNo);
                }
            }

            if ($cn !== '') {
                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                cidp_record_event($pdo, 'INVOICE_PAID_SETTLED', $cn, [
                    'actor_role' => 'Staf Billing / Payment Gateway',
                    'notes' => "Pelunasan tagihan kontainer {$cn} berhasil dikonfirmasi. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
                ]);
            }

            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'message' => "Pembayaran faktur untuk kontainer {$cn} lunas! Blokir BILLING_UNPAID otomatis dilepas.",
            ]);
            break;
        }

        // =====================================================================
        // 7B. KENDALI SMART GPS E-SEAL JT701 (BUKA SEGEL / KUNCI / TAMPER / RESEAL)
        // =====================================================================
        case 'eseal_control': {
            cidp_enforce_api_capability('customs_release', 'Kendali Smart GPS E-Seal JT701');
            $cn      = strtoupper(trim((string)($in['container_number'] ?? '')));
            $cmd     = strtoupper(trim((string)($in['command'] ?? ($in['wire_status'] ?? 'UNLOCK'))));
            $reqSeal = trim((string)($in['seal_id'] ?? ''));

            if ($cn === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Nomor kontainer wajib diisi untuk kontrol Smart E-Seal.']);
                break;
            }
            $stC = $pdo->prepare("SELECT * FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => "Kontainer {$cn} tidak ditemukan di sistem."]);
                break;
            }

            $rawSeal = trim((string)($ctr['seal_number'] ?? ''));
            $baseSeal = preg_replace('/^(TAMPER|UNLOCKED)-/i', '', $reqSeal !== '' ? $reqSeal : $rawSeal);
            if ($baseSeal === '') {
                $baseSeal = 'JT701-ID-' . str_pad((string)$ctr['id'], 4, '0', STR_PAD_LEFT);
            }
            $curCustoms = strtoupper(trim((string)($ctr['customs_status'] ?? 'PENDING')));
            $isTampered = (stripos($rawSeal, 'TAMPER') === 0);

            if ($cmd === 'TAMPER' || $cmd === 'BROKEN_TAMPERED') {
                $newSeal = 'TAMPER-' . $baseSeal;
                $pdo->prepare("UPDATE containers SET seal_number = ?, customs_status = 'RED_LANE_CHECK', customs_lane = 'RED' WHERE id = ?")
                    ->execute([$newSeal, (int)$ctr['id']]);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $cn);
                }
                cidp_record_event($pdo, 'ESEAL_TAMPER_ALARM', $cn, [
                    'equipment_id' => $baseSeal,
                    'actor_role'   => 'Smart E-Seal JT701 (Koridor PLP)',
                    'notes'        => "ALARM KAWAT PUTUS {$baseSeal}: Segel elektronik terputus / keluar geofence -> Kontainer {$cn} otomatis dikunci ke JALUR MERAH (RED_LANE_CHECK) & gate-out ditahan!",
                ]);
                cidp_invalidate_live_twin_cache();
                echo json_encode([
                    'success'       => true,
                    'container_number' => $cn,
                    'seal_id'       => $baseSeal,
                    'e_seal_status' => 'TAMPER_ALARM',
                    'message'       => "ALARM E-SEAL AKTIF ({$baseSeal}): Kawat {$cn} terdeteksi putus! Sistem otomatis mengunci ke Jalur Merah (RED_LANE_CHECK) dan menyalakan notifikasi Bea Cukai.",
                ]);
                break;
            }

            if ($cmd === 'RESET_RESEAL' || $cmd === 'RESEAL') {
                $nextCustoms = ($curCustoms === 'RED_LANE_CHECK') ? 'AWAITING_CLEARANCE' : $curCustoms;
                $pdo->prepare("UPDATE containers SET seal_number = ?, customs_status = ? WHERE id = ?")
                    ->execute([$baseSeal, $nextCustoms, (int)$ctr['id']]);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $cn);
                }
                cidp_record_event($pdo, 'ESEAL_OK', $cn, [
                    'equipment_id' => $baseSeal,
                    'actor_role'   => 'Petugas P2 Bea Cukai',
                    'notes'        => "BAP PENGGANTIAN SEGEL {$baseSeal}: Kawat putus {$cn} telah diperiksa & dipasang segel pengganti utuh (LOCKED_GPS). Alarm merah dicabut.",
                ]);
                cidp_invalidate_live_twin_cache();
                echo json_encode([
                    'success'       => true,
                    'container_number' => $cn,
                    'seal_id'       => $baseSeal,
                    'e_seal_status' => 'LOCKED_GPS',
                    'message'       => "Segel {$baseSeal} pada {$cn} telah diperiksa & dipasang ulang (LOCKED_GPS). Alarm TAMPER dicabut dan siap diproses pabean!",
                ]);
                break;
            }

            if ($cmd === 'UNLOCK' || $cmd === 'UNLOCKED') {
                if ($isTampered) {
                    http_response_code(422);
                    echo json_encode([
                        'success'    => false,
                        'error_code' => 'ESEAL_TAMPER_HOLD',
                        'message'    => "DITOLAK: Smart E-Seal {$baseSeal} ({$cn}) berstatus TAMPER ALARM! Klik 'Pasang Segel Ulang' dan periksa fisik terlebih dahulu.",
                    ]);
                    break;
                }
                if (($ctr['load_status'] ?? 'FULL') === 'FULL' && !in_array($curCustoms, ['SPPB_CLEARED', 'NPE_ISSUED'], true)) {
                    http_response_code(422);
                    echo json_encode([
                        'success'    => false,
                        'error_code' => 'ESEAL_SPPB_REQUIRED',
                        'message'    => "SEGEL BEA CUKAI TERKUNCI: E-Seal {$baseSeal} pada {$cn} belum boleh dibuka karena status pabean masih {$curCustoms} (wajib SPPB/NPE terlebih dahulu!).",
                    ]);
                    break;
                }
                $newSeal = 'UNLOCKED-' . $baseSeal;
                $pdo->prepare("UPDATE containers SET seal_number = ? WHERE id = ?")->execute([$newSeal, (int)$ctr['id']]);
                cidp_record_event($pdo, 'ESEAL_UNLOCKED', $cn, [
                    'equipment_id' => $baseSeal,
                    'actor_role'   => 'Petugas Bea Cukai / PLP',
                    'notes'        => "REMOTE UNLOCK SAH ({$baseSeal}): Dokumen {$curCustoms} terverifikasi & unit {$cn} berada dalam Geofence CIDP. Segel elektronik dibuka (UNLOCKED).",
                ]);
                cidp_invalidate_live_twin_cache();
                echo json_encode([
                    'success'       => true,
                    'container_number' => $cn,
                    'seal_id'       => $baseSeal,
                    'e_seal_status' => 'UNLOCKED',
                    'message'       => "Smart E-Seal {$baseSeal} ({$cn}) berhasil dibuka secara sah (UNLOCKED) karena {$curCustoms} terverifikasi di Geofence CIDP!",
                ]);
                break;
            }

            // Default: LOCK / LOCKED_GPS
            if ($isTampered) {
                http_response_code(422);
                echo json_encode([
                    'success'    => false,
                    'error_code' => 'ESEAL_TAMPER_HOLD',
                    'message'    => "Segel {$baseSeal} masih dalam kondisi TAMPER ALARM — gunakan tombol 'Pasang Segel Ulang' terlebih dahulu.",
                ]);
                break;
            }
            $pdo->prepare("UPDATE containers SET seal_number = ? WHERE id = ?")->execute([$baseSeal, (int)$ctr['id']]);
            cidp_record_event($pdo, 'ESEAL_LOCKED', $cn, [
                'equipment_id' => $baseSeal,
                'actor_role'   => 'Petugas Bea Cukai / PLP',
                'notes'        => "KUNCI GPS AKTIF ({$baseSeal}): Segel elektronik {$cn} dikunci ulang (LOCKED_GPS) untuk pengawasan koridor PLP / transit pabean.",
            ]);
            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success'       => true,
                'container_number' => $cn,
                'seal_id'       => $baseSeal,
                'e_seal_status' => 'LOCKED_GPS',
                'message'       => "Smart E-Seal {$baseSeal} ({$cn}) dikunci ulang (LOCKED_GPS) & dilindungi pengawasan Geofence.",
            ]);
            break;
        }

        // =====================================================================
        // 8. EKSEKUSI 1 SIKLUS BONGKAR / MUAT KERETA + TERBIT INVOICE BILLING
        // =====================================================================
        case 'execute_rail_step': {
            $reqDir = strtolower(trim((string)($in['direction'] ?? 'auto')));
            $reqCn  = strtoupper(trim((string)($in['container_number'] ?? '')));
            $chosen = null;
            $dirUsed = '';

            if ($reqDir === 'auto' || $reqDir === 'load') {
                if ($reqCn !== '') {
                    $stL = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? AND status = 'in_yard' LIMIT 1");
                    $stL->execute([$reqCn]);
                    $chosen = $stL->fetch(PDO::FETCH_ASSOC);
                }
                if (!$chosen) {
                    $chosen = $pdo->query("SELECT c.* FROM containers c
                        LEFT JOIN work_orders w ON w.container_number = c.container_number AND w.wo_type = 'LOAD_YARD_TO_RAIL' AND w.status <> 'COMPLETED'
                        WHERE c.status = 'in_yard'
                          AND ((c.flow_direction = 'EXPORT_FULL' AND c.customs_status IN ('SPPB_CLEARED', 'NPE_ISSUED'))
                               OR (c.flow_direction = 'REPOSITION' AND COALESCE(c.departure_mode, '') = 'RAIL'))
                        ORDER BY (w.id IS NOT NULL) DESC, COALESCE(c.vessel_closing_time, '2099-12-31') ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                }
                if ($chosen) {
                    $errs = cidp_get_unresolved_container_errors($pdo, (string)$chosen['container_number'], ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
                    if (empty($errs)) {
                        $dirUsed = 'load';
                    } else {
                        $chosen = null;
                    }
                }
            }

            if (!$chosen && ($reqDir === 'auto' || $reqDir === 'unload')) {
                if ($reqCn !== '') {
                    $stU = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? AND status = 'on_rail' LIMIT 1");
                    $stU->execute([$reqCn]);
                    $chosen = $stU->fetch(PDO::FETCH_ASSOC);
                }
                if (!$chosen) {
                    $chosen = $pdo->query("SELECT * FROM containers WHERE status = 'on_rail' ORDER BY (flow_direction IN ('IMPORT_FULL', 'EMPTY_RETURN')) DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                }
                if ($chosen) {
                    $dirUsed = 'unload';
                }
            }

            if (!$chosen || $dirUsed === '') {
                throw new Exception('Tidak ada kontainer ekspor siap muat (NPE/SPPB) maupun kontainer impor di atas gerbong KA untuk diproses.');
            }

            $cn   = (string)$chosen['container_number'];
            $is20 = stripos((string)($chosen['size_type'] ?? ''), '20') !== false;
            $fee  = $is20 ? 275000.0 : 375000.0;
            $party = (string)($chosen['consignee_shipper'] ?: ($chosen['owner_company'] ?: 'Shipper / Consignee'));

            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $railEqId = $railRule['equipment_id'];
            $railOpNm = $railRule['operator_name'];

            if ($dirUsed === 'load') {
                $fromBlock   = strtoupper(trim((string)($chosen['block'] ?: 'YARD')));
                $fromBayNum  = max(1, (int)($chosen['bay'] ?: 1));
                $fromRowNum  = max(1, (int)($chosen['row'] ?: 1));
                $fromTierNum = max(1, (int)($chosen['tier'] ?: 1));
                $fromRule    = cidp_resolve_block_operator($pdo, ($fromBlock !== 'YARD' && $fromBlock !== '') ? $fromBlock : 'B');
                $wIdxStep    = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'on_rail' AND UPPER(COALESCE(assigned_train_code,'')) = 'KA 2519'")->fetchColumn();
                $wagonCodeS  = sprintf('G%02d', $wIdxStep + 1);

                $pdo->prepare("UPDATE containers SET status = 'on_rail', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', block = 'RAIL', bay = ?, `row` = '1', tier = '1', departure_mode = 'RAIL', assigned_train_code = COALESCE(NULLIF(assigned_train_code,''), 'KA 2519') WHERE container_number = ?")
                    ->execute([$wagonCodeS, $cn]);
                if ($fromBlock !== '' && !in_array($fromBlock, ['YARD', 'GATE', 'OUTSIDE', 'RAIL', 'CFS'], true)) {
                    cidp_restack_column_after_pickup($pdo, $fromBlock, $fromBayNum, $fromRowNum, $fromTierNum);
                }
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_RAIL' AND status <> 'COMPLETED'")
                    ->execute([$railEqId, $railOpNm, $cn]);
                $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $party,
                    'category'       => 'RAIL_LOADING',
                    'service_type'   => "Lift-On Muat Gerbong KA 2519 ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $fee,
                ]);
                cidp_sync_train_loads($pdo);
                cidp_record_event($pdo, 'RAIL_LOADING', $cn, [
                    'equipment_id' => $railEqId, 'from_block' => $fromBlock, 'to_block' => 'RAIL',
                    'operator_name' => "{$railOpNm} ({$railEqId})", 'actor_role' => 'Operator Siding KA', 'billable_amount' => $fee,
                    'notes' => "Truk internal CDP-TT-01 antre di apron & {$railEqId} ({$railOpNm}) memuat {$cn} ke gerbong {$wagonCodeS} KA 2519. Invoice {$invNo} (Rp " . number_format($fee, 0, ',', '.') . ") diterbitkan.",
                    'meta' => [
                        'mode'       => 'LOAD',
                        'train_code' => (string)($chosen['assigned_train_code'] ?: 'KA 2519'),
                        'wagon_code' => $wagonCodeS,
                        'wagon_idx'  => $wIdxStep,
                        'from_block' => $fromBlock,
                        'from_bay'   => $fromBayNum,
                        'from_row'   => $fromRowNum,
                        'from_tier'  => $fromTierNum,
                        'src_eq'     => $fromRule['equipment_id'],
                        'rail_eq'    => $railEqId,
                        'truck_id'   => 'CDP-TT-01',
                        'size_type'  => (string)($chosen['size_type'] ?? '40FT HIGH CUBE'),
                        'cargo_type' => (string)($chosen['cargo_type'] ?? 'dry'),
                    ],
                ]);
                $resMsg = "Muat KA 2519 selesai: {$cn} naik ke gerbong datar {$wagonCodeS} via CDP-TT-01 & {$railEqId} ({$railOpNm}). Tagihan {$invNo} otomatis tercatat di Billing!";
                $slotCode = "KA 2519 ({$wagonCodeS})";
                $trCode = 'KA 2519';
            } else {
                $claimedStep = [];
                $rec = cidp_resolve_rail_inbound_target($pdo, $chosen, $claimedStep);
                $yardRule = cidp_resolve_block_operator($pdo, (string)$rec['block']);
                $rBlkMap = ['A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'REEFER' => [770.0, 250.0], 'EMPTY' => [1005.0, 250.0]];
                $rBc = $rBlkMap[(string)$rec['block']] ?? [490.0, 470.0];
                $rGx = round($rBc[0] + (((int)$rec['bay'] - 1) % 3 - 1) * 51.18, 1);
                $rGy = in_array($yardRule['equipment_id'], ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true) ? $rBc[1] : round($rBc[1] + (((int)$rec['row'] - 1) % 4 - 1.5) * 33.58, 1);
                $wStrS = strtoupper(trim((string)($chosen['bay'] ?? 'G01')));
                $wIdxS = max(0, (int)preg_replace('/\D/', '', $wStrS) - 1);
                $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, lifecycle_state = 'STACKED_IN_YARD', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                    ->execute([$rec['block'], $rec['bay'], $rec['row'], $rec['tier'], $cn]);
                $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
                    ->execute([$yardRule['operator_name'], $rec['block'], $rGx, $rGy, $yardRule['equipment_id']]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status <> 'COMPLETED'")
                    ->execute([$yardRule['equipment_id'], $yardRule['operator_name'], $cn]);
                if (($chosen['load_status'] ?? 'FULL') === 'FULL' && ($chosen['customs_status'] ?? '') !== 'SPPB_CLEARED' && function_exists('cidp_apply_ceisa_risk_decision')) {
                    cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'RAIL_UNLOAD_AUTO']);
                }
                cidp_recompute_container_holds($pdo, $cn);
                $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $party,
                    'category'       => 'RAIL_UNLOADING',
                    'service_type'   => "Lift-Off Bongkar Gerbong KA 2518 ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $fee,
                ]);
                cidp_sync_train_loads($pdo);
                cidp_record_event($pdo, 'RAIL_UNLOADING', $cn, [
                    'equipment_id' => $railEqId, 'from_block' => 'RAIL', 'to_block' => $rec['block'],
                    'operator_name' => "{$yardRule['operator_name']} ({$yardRule['equipment_id']})", 'actor_role' => 'Operator Siding KA', 'billable_amount' => $fee,
                    'notes' => "{$railEqId} ({$railOpNm}) membongkar {$cn} dari KA 2518 ({$wStrS}) ke CDP-TT-02 -> diterima {$yardRule['equipment_id']} ({$yardRule['operator_name']}) di {$rec['code']}. Invoice {$invNo} (Rp " . number_format($fee, 0, ',', '.') . ") terbit.",
                    'meta' => [
                        'mode'       => 'UNLOAD',
                        'train_code' => (string)($chosen['assigned_train_code'] ?: 'KA 2518'),
                        'wagon_code' => $wStrS ?: 'G01',
                        'wagon_idx'  => $wIdxS,
                        'to_block'   => $rec['block'],
                        'to_bay'     => $rec['bay_num'],
                        'to_row'     => $rec['row_num'],
                        'to_tier'    => $rec['tier_num'],
                        'to_code'    => $rec['code'],
                        'dest_eq'    => $yardRule['equipment_id'],
                        'rail_eq'    => $railEqId,
                        'truck_id'   => 'CDP-TT-02',
                        'size_type'  => (string)($chosen['size_type'] ?? '40FT HIGH CUBE'),
                        'cargo_type' => (string)($chosen['cargo_type'] ?? 'dry'),
                    ],
                ]);
                $resMsg = "Bongkar KA 2518 selesai: {$cn} ditempatkan di {$rec['code']} oleh {$yardRule['equipment_id']} ({$yardRule['operator_name']}). Tagihan {$invNo} terbit!";
                $slotCode = $rec['code'];
                $trCode = 'KA 2518';
            }

            $pdo->exec("UPDATE equipment SET status = 'idle', current_container = NULL, last_block = 'RAIL', last_updated = NOW() WHERE equipment_id IN ('RTG-01','CDP-TT-01','CDP-TT-02')");
            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success'          => true,
                'direction'        => $dirUsed,
                'container_number' => $cn,
                'train_code'       => $trCode,
                'slot_code'        => $slotCode,
                'invoice_number'   => $invNo,
                'amount'           => $fee,
                'message'          => $resMsg,
            ]);
            break;
        }

        // =====================================================================
        // 9. SIMPAN ATURAN PENUGASAN OTOMATIS: BLOK YARD -> ALAT & OPERATOR
        // =====================================================================
        case 'save_block_operator_rule': {
            $blk = strtoupper(trim((string)($in['block_code'] ?? '')));
            $eq  = strtoupper(trim((string)($in['equipment_id'] ?? '')));
            $op  = trim((string)($in['operator_name'] ?? ''));
            if ($blk === '' || $eq === '' || $op === '') {
                throw new Exception('Kode Blok, Unit Alat Berat, dan Nama Operator wajib diisi.');
            }
            cidp_ensure_block_operator_rules($pdo);
            $cat = cidp_default_block_operator_catalog();
            $zLbl = $cat[$blk]['zone_label'] ?? ("Blok {$blk}");
            $pdo->prepare("INSERT INTO block_operator_assignments (block_code, zone_label, equipment_id, operator_name)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE equipment_id = VALUES(equipment_id), operator_name = VALUES(operator_name)")
                ->execute([$blk, $zLbl, $eq, $op]);
            $pdo->prepare("UPDATE equipment SET operator_name = ?, last_block = ? WHERE equipment_id = ?")
                ->execute([$op, $blk, $eq]);
            cidp_invalidate_live_twin_cache();
            echo json_encode([
                'success' => true,
                'block_code' => $blk,
                'equipment_id' => $eq,
                'operator_name' => $op,
                'message' => "Aturan Blok {$blk} disimpan: otomatis ditangani unit {$eq} (Operator: {$op}).",
            ]);
            break;
        }

        default:
            throw new Exception("Aksi API tidak dikenali: {$action}");
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable $ignoreRb) {}
    }
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
