<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Real-Time Container Yard (CY) Matrix SSoT Operations API
 * File: api/yard_action.php
 *
 * Actions (POST JSON / Form):
 *  - relocate_container : Relokasi VMT kontainer aktif di Yard (Blok-Bay-Row-Tier) + anti-bentrok
 *  - stack_container    : Stacking / putaway kontainer Gate/Rail (in_transit/on_rail) ke slot kosong CY
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/twin_state_helper.php';

global $pdo;
ensure_integration_schema($pdo);

$raw = file_get_contents('php://input');
$body = $raw ? (@json_decode($raw, true) ?: []) : [];
$in = array_merge($_GET, $_POST, is_array($body) ? $body : []);
$action = trim((string)($in['action'] ?? ''));

function yard_json_out(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    yard_json_out(['success' => false, 'message' => 'Gunakan metode POST untuk mutasi slot Container Yard.'], 405);
}

$blkCenterMap = [
    'A'      => [270.0, 250.0, 'RTG-02'],
    'B'      => [490.0, 250.0, 'RTG-03'],
    'C'      => [270.0, 470.0, 'RTG-04'],
    'D'      => [490.0, 470.0, 'RTG-05'],
    'E'      => [770.0, 470.0, 'RS-02'],
    'DG'     => [770.0, 470.0, 'RS-02'],
    'REEFER' => [770.0, 250.0, 'RS-03'],
    'EMPTY'  => [1005.0, 250.0, 'RS-04'],
];

$updateEquipGps = static function (PDO $pdo, string $eqId, string $blk, int $bay, int $row) use ($blkCenterMap): void {
    $bcInfo = $blkCenterMap[$blk] ?? [350.0, 300.0, null];
    $colIdx = ($bay - 1) % 3;
    $rowIdx = ($row - 1) % 4;
    // Skala eksak 3D Digital Twin: offsetX = (colIdx-1)*14.5m -> SVG (1200/340), offsetZ = (rowIdx-1.5)*9.5m -> SVG (760/215)
    $relX = round($bcInfo[0] + ($colIdx - 1) * 51.18, 1);
    $relY = round($bcInfo[1] + ($rowIdx - 1.5) * 33.58, 1);
    $isYardRtg = in_array($eqId, ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true);
    $pdo->prepare("UPDATE equipment SET status = 'idle', current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, hours_today = hours_today + 0.1, last_updated = NOW() WHERE equipment_id = ?")
        ->execute([$blk, $relX, $isYardRtg ? $bcInfo[1] : $relY, $eqId]);
    if (!empty($bcInfo[2]) && $bcInfo[2] !== $eqId) {
        $pdo->prepare("UPDATE equipment SET status = 'idle', last_block = ?, gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
            ->execute([$blk, $relX, $bcInfo[1], $bcInfo[2]]);
    }
};

try {
    $ctr = strtoupper(trim((string)($in['container_number'] ?? '')));
    $toBlock = strtoupper(trim((string)($in['to_block'] ?? 'A')));
    $toBay   = max(1, (int)($in['to_bay'] ?? 1));
    $toRow   = max(1, (int)($in['to_row'] ?? 1));
    $toTier  = max(1, (int)($in['to_tier'] ?? 1));
    $eqIdRaw = strtoupper(trim((string)($in['equipment_id'] ?? '')));
    $opRaw   = trim((string)($in['operator_name'] ?? ''));
    $resolveBlk = ($action === 'pick_for_outbound') ? '' : $toBlock;

    if ($ctr === '') {
        yard_json_out(['success' => false, 'message' => 'Nomor kontainer (ISO 6346) wajib dipilih.'], 400);
    }

    $q = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $q->execute([$ctr]);
    $cur = $q->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        yard_json_out(['success' => false, 'message' => "Kontainer {$ctr} tidak ditemukan di basis data."], 404);
    }
    if ($resolveBlk === '') {
        $resolveBlk = strtoupper(trim((string)($cur['block'] ?: 'A')));
    }
    $blkRule = cidp_resolve_block_operator($pdo, $resolveBlk, $eqIdRaw !== '' ? $eqIdRaw : null, $opRaw !== '' ? $opRaw : null);
    $eqId    = $blkRule['equipment_id'];
    $opName  = $blkRule['operator_name'];

    if ($action === 'recommend_slot') {
        $prefBlk = trim((string)($in['preferred_block'] ?? ''));
        $rec = function_exists('cidp_recommend_smart_slot') && $prefBlk === ''
            ? cidp_recommend_smart_slot($pdo, $cur)
            : cidp_recommend_yard_slot($pdo, $cur, $prefBlk !== '' ? $prefBlk : null);
        yard_json_out([
            'success' => true,
            'recommendation' => $rec
        ]);
    } elseif ($action === 'relocate_container') {
        if ($cur['status'] !== 'in_yard') {
            yard_json_out([
                'success' => false,
                'message' => "Kontainer {$ctr} berstatus '{$cur['status']}' (bukan di dalam Yard); gunakan aksi Stacking untuk penempatan awal."
            ], 409);
        }

        $val = yard_validate_slot($pdo, $toBlock, $toBay, $toRow, $toTier, $ctr);
        if (!$val['ok']) {
            yard_json_out(['success' => false, 'message' => $val['message']], 409);
        }

        $fromBlock = (string)($cur['block'] ?: '-');
        $fromBay   = (string)($cur['bay'] ?: '01');
        $fromRow   = (string)($cur['row'] ?: '01');
        $fromTier  = (string)($cur['tier'] ?: '01');
        $fromStr   = "{$fromBlock}-B" . yard_format_coord($fromBay) . "-R" . yard_format_coord($fromRow) . "-T" . yard_format_coord($fromTier);

        $pdo->prepare("UPDATE containers SET block = ?, bay = ?, `row` = ?, tier = ?, status = 'in_yard' WHERE id = ?")
            ->execute([$val['block'], $val['bay'], $val['row'], $val['tier'], $cur['id']]);
        if (function_exists('cidp_restack_column_after_pickup')) {
            cidp_restack_column_after_pickup($pdo, strtoupper($fromBlock), max(1, (int)$fromBay), max(1, (int)$fromRow), max(1, (int)$fromTier));
        }
        $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type IN ('SHIFTING_YARD','MOVE_TO_INSPECTION','MOVE_TO_REPAIR') AND status IN ('QUEUED','IN_PROGRESS')")
            ->execute([$eqId, $opName, $ctr]);
        if (strtoupper((string)$val['block']) === 'REEFER' && function_exists('cidp_reefer_auto_plugin')) {
            cidp_reefer_auto_plugin($pdo, $ctr, ['source' => "Relokasi VMT {$eqId} -> Blok REEFER"]);
        } elseif (strtoupper((string)$val['block']) === 'CFS' && function_exists('cidp_cfs_assign_free_ramp_auto')) {
            cidp_cfs_assign_free_ramp_auto($pdo, ['container_number' => $ctr, 'job_type' => 'STRIPPING', 'source' => "Relokasi VMT {$eqId} -> CFS"]);
        } elseif (strtoupper((string)$val['block']) === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
            cidp_mark_block_d_rail_buffer($pdo, $ctr);
        }
        if (function_exists('cidp_recompute_container_holds')) {
            cidp_recompute_container_holds($pdo, $ctr);
        }

        $updateEquipGps($pdo, $eqId, $val['block'], $toBay, $toRow);
        $relocFee = 200000.0;
        $invNo = accrue_billing($pdo, $ctr, "Relokasi Yard ({$fromBlock} -> {$val['block']})", 'lolo_amount', $relocFee);

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at) VALUES ('RELOCATION', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([$ctr, $eqId, $fromBlock, $fromBay, $fromRow, $fromTier, $val['block'], $val['bay'], $val['row'], $val['tier'], $opName, $relocFee, "Relokasi VMT oleh {$eqId} ({$opName}): {$fromStr} -> {$val['code']} (Faktur {$invNo})"]);

        cidp_invalidate_live_twin_cache();
        $state = get_live_twin_state($pdo, true);
        yard_json_out([
            'success' => true,
            'message' => "Kontainer {$ctr} berhasil direlokasi oleh {$eqId} dari {$fromStr} ke {$val['code']}.",
            'from' => $fromStr,
            'to' => $val['code'],
            'gravity_warning' => $val['gravity_warning'],
            'state' => $state
        ]);
    } elseif ($action === 'assign_slot') {
        // Tahap 3 (Yard Planner): Menetapkan koordinat slot tujuan (Blok-Bay-Row-Tier) TANPA mengeksekusi alat berat;
        // status kontainer tetap 'in_transit'/'on_rail' agar muncul sebagai Work Order Lift-Off di halaman Alat Berat (Tahap 4)!
        $val = yard_validate_slot($pdo, $toBlock, $toBay, $toRow, $toTier, $ctr);
        if (!$val['ok']) {
            yard_json_out(['success' => false, 'message' => $val['message']], 409);
        }

        // Cegah reservasi ganda oleh kontainer in_transit lain yang sudah memesan koordinat sama
        $chkRes = $pdo->prepare("SELECT container_number FROM containers WHERE status IN ('in_transit','on_rail') AND UPPER(block) = ? AND CAST(bay AS UNSIGNED) = ? AND CAST(`row` AS UNSIGNED) = ? AND CAST(tier AS UNSIGNED) = ? AND container_number <> ? LIMIT 1");
        $chkRes->execute([$val['block'], (int)$val['bay'], (int)$val['row'], (int)$val['tier'], $ctr]);
        $otherRes = $chkRes->fetchColumn();
        if ($otherRes) {
            yard_json_out(['success' => false, 'message' => "Slot {$val['code']} sudah dialokasikan untuk Work Order kontainer {$otherRes}. Pilih slot kosong lain."], 409);
        }

        $nextStat = ($cur['status'] === 'on_rail') ? 'on_rail' : 'in_transit';
        $planner  = trim((string)($in['operator_name'] ?? 'Yard Planner CIDP'));

        $pdo->prepare("UPDATE containers SET block = ?, bay = ?, `row` = ?, tier = ?, status = ? WHERE id = ?")
            ->execute([$val['block'], $val['bay'], $val['row'], $val['tier'], $nextStat, $cur['id']]);
        if (strtoupper((string)$val['block']) === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
            cidp_mark_block_d_rail_buffer($pdo, $ctr);
        }
        $pdo->prepare("UPDATE trucks SET target_block = ?, destination = ? WHERE container_number = ? AND status <> 'gate_out'")
            ->execute([$val['block'], "Menuju Blok {$val['block']} ({$val['code']})", $ctr]);

        // Pastikan Work Order tercatat tanpa duplikasi (perbarui WO QUEUED yang ada atau buat baru) memakai Alat & Operator otomatis sesuai Blok tujuan
        $woRule = cidp_resolve_block_operator($pdo, $val['block']);
        $woType = ($nextStat === 'on_rail') ? 'UNLOAD_RAIL_TO_YARD' : 'UNLOAD_TRUCK_TO_YARD';
        $woNotes = "Alokasi slot Yard Planner ({$val['code']} • Auto: {$woRule['equipment_id']} / {$woRule['operator_name']})";

        $stExistWo = $pdo->prepare("SELECT id, wo_number FROM work_orders WHERE container_number = ? AND wo_type IN ('UNLOAD_TRUCK_TO_YARD','UNLOAD_RAIL_TO_YARD') AND status IN ('QUEUED','IN_PROGRESS') ORDER BY id DESC LIMIT 1");
        $stExistWo->execute([$ctr]);
        $existWo = $stExistWo->fetch(PDO::FETCH_ASSOC);
        if ($existWo) {
            $woNo = (string)$existWo['wo_number'];
            $pdo->prepare("UPDATE work_orders SET to_block = ?, to_bay = ?, to_row = ?, to_tier = ?, equipment_id = ?, operator_name = ?, notes = ? WHERE id = ?")
                ->execute([$val['block'], (int)$val['bay'], (int)$val['row'], (int)$val['tier'], $woRule['equipment_id'], $woRule['operator_name'], $woNotes, (int)$existWo['id']]);
        } else {
            $woNo = 'WO-YRD-' . date('His') . '-' . rand(10, 99);
            $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes)
                VALUES (?, ?, ?, 'NORMAL', ?, ?, ?, ?, ?, ?, ?, 'QUEUED', ?)")
                ->execute([$woNo, $ctr, $woType, $nextStat === 'on_rail' ? 'SIDING_KA' : 'GATE_IN', $val['block'], $val['bay'], $val['row'], $val['tier'], $woRule['equipment_id'], $woRule['operator_name'], $woNotes]);
        }

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at) VALUES ('SLOT_ASSIGNED', ?, ?, 'GATE', ?, ?, ?, ?, ?, 0, ?, NOW())")
            ->execute([$ctr, $woRule['equipment_id'], $val['block'], $val['bay'], $val['row'], $val['tier'], $planner, "Yard Planner ({$planner}) mengalokasikan slot {$val['code']} -> Work Order {$woNo} ditugaskan otomatis ke {$woRule['equipment_id']} ({$woRule['operator_name']})."]);

        cidp_invalidate_live_twin_cache();
        $state = get_live_twin_state($pdo, true);
        yard_json_out([
            'success' => true,
            'message' => "Slot {$val['code']} ditetapkan untuk {$ctr}. Tugas otomatis diarahkan ke {$woRule['equipment_id']} (Operator: {$woRule['operator_name']})!",
            'slot' => $val['code'],
            'assigned_equipment' => $woRule['equipment_id'],
            'assigned_operator' => $woRule['operator_name'],
            'gravity_warning' => $val['gravity_warning'],
            'state' => $state
        ]);
    } elseif ($action === 'stack_container' || $action === 'execute_lift_off') {
        $val = yard_validate_slot($pdo, $toBlock, $toBay, $toRow, $toTier, $ctr);
        if (!$val['ok']) {
            yard_json_out(['success' => false, 'message' => $val['message']], 409);
        }

        $fromBlock = (string)($cur['block'] ?: ($cur['status'] === 'on_rail' ? 'RAIL' : 'GATE'));
        $fromBay   = $cur['bay'] ?: null;
        $fromRow   = $cur['row'] ?: null;
        $fromTier  = $cur['tier'] ?: null;

        $pdo->prepare("UPDATE containers SET block = ?, bay = ?, `row` = ?, tier = ?, status = 'in_yard', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE id = ?")
            ->execute([$val['block'], $val['bay'], $val['row'], $val['tier'], $cur['id']]);
        if (function_exists('cidp_recompute_container_holds')) {
            cidp_recompute_container_holds($pdo, $ctr);
        }

        // LOGIKA TRIGGER GATE-OUT: Begitu kontainer diturunkan (Lift-Off) ke Yard, truk pengantar menuju antrean tunggu Trigger Gate-Out (status = 'at_gate')!
        cidp_advance_truck_after_yard_op($pdo, $ctr, 'drop_off');
        $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type IN ('UNLOAD_TRUCK_TO_YARD','UNLOAD_RAIL_TO_YARD') AND status <> 'COMPLETED'")
            ->execute([$eqId, $opName, $ctr]);

        if (strtoupper((string)$val['block']) === 'REEFER' && function_exists('cidp_reefer_auto_plugin')) {
            cidp_reefer_auto_plugin($pdo, $ctr, ['source' => "Auto Lift-Off {$eqId} -> Blok REEFER"]);
        } elseif (strtoupper((string)$val['block']) === 'CFS' && function_exists('cidp_cfs_assign_free_ramp_auto')) {
            cidp_cfs_assign_free_ramp_auto($pdo, [
                'container_number' => $ctr,
                'job_type'         => 'STRIPPING',
                'source'           => "Auto Lift-Off {$eqId} -> Gudang CFS",
            ]);
        } elseif (strtoupper((string)$val['block']) === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
            cidp_mark_block_d_rail_buffer($pdo, $ctr);
        }

        $updateEquipGps($pdo, $eqId, $val['block'], $toBay, $toRow);
        $stackFee = 325000.0;
        $invNo = accrue_billing($pdo, $ctr, "Lift-Off Alat Berat ({$eqId}) & Stacking Blok {$val['block']}", 'storage_amount', $stackFee);

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at) VALUES ('STACKING', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([$ctr, $eqId, $fromBlock, $fromBay, $fromRow, $fromTier, $val['block'], $val['bay'], $val['row'], $val['tier'], $opName, $stackFee, "Lift-Off oleh {$eqId} ({$opName}) ke {$val['code']}. Truk pengantar kini menunggu konfirmasi Trigger Gate-Out."]);

        $state = get_live_twin_state($pdo, true);
        yard_json_out([
            'success' => true,
            'message' => "Lift-Off selesai: {$ctr} ditumpuk di {$val['code']} oleh {$eqId}. Truk pengantar kini menunggu di Trigger Gate-Out (Chassis Kosong).",
            'slot' => $val['code'],
            'gravity_warning' => $val['gravity_warning'],
            'state' => $state
        ]);
    } elseif ($action === 'pick_for_outbound') {
        $fromBlock = (string)($cur['block'] ?: 'A');
        $fromBay   = (string)($cur['bay'] ?: '01');
        $fromRow   = (string)($cur['row'] ?: '01');
        $fromTier  = (string)($cur['tier'] ?: '01');
        $fromStr   = "{$fromBlock}-B" . yard_format_coord($fromBay) . "-R" . yard_format_coord($fromRow) . "-T" . yard_format_coord($fromTier);

        $updateEquipGps($pdo, $eqId, $fromBlock, (int)$fromBay, (int)$fromRow);
        $pickFee = 250000.0;
        $invNo = accrue_billing($pdo, $ctr, "Lift-On ({$eqId}) dari {$fromStr} ke Chassis Truk Outbound", 'lolo_amount', $pickFee);
        cidp_advance_truck_after_yard_op($pdo, $ctr, 'pick_up', ['destination' => "Menunggu Trigger Gate-Out (Bawa {$ctr})"]);
        $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status <> 'COMPLETED'")
            ->execute([$eqId, $opName, $ctr]);

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier, to_block, operator_name, billable_amount, notes, created_at) VALUES ('LIFT_ON_OUTBOUND', ?, ?, ?, ?, ?, ?, 'GATE_OUT', ?, ?, ?, NOW())")
            ->execute([$ctr, $eqId, $fromBlock, $fromBay, $fromRow, $fromTier, $opName, $pickFee, "Lift-On muat keluar oleh {$eqId} ({$opName}) dari slot {$fromStr} ke chassis truk menuju Gate-Out (Faktur {$invNo})"]);

        $state = get_live_twin_state($pdo, true);
        yard_json_out([
            'success' => true,
            'message' => "Lift-On selesai: {$ctr} dimuat ke chassis truk dari {$fromStr} oleh {$eqId} ({$opName}) & siap rilis Gate-Out.",
            'from' => $fromStr,
            'state' => $state
        ]);
    } else {
        yard_json_out(['success' => false, 'message' => 'Aksi Yard tidak dikenali.'], 400);
    }
} catch (Throwable $e) {
    yard_json_out(['success' => false, 'message' => $e->getMessage()], 500);
}
