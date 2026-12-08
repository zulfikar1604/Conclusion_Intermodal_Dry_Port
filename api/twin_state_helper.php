<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Digital Twin State Helper & Cache Engine
 * File: api/twin_state_helper.php
 */

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/gate_lanes_helper.php';
if (!function_exists('cidp_resolve_rail_inbound_target') && file_exists(__DIR__ . '/dryport_flow_engine.php')) {
    require_once __DIR__ . '/dryport_flow_engine.php';
}

define('TWIN_CACHE_FILE', __DIR__ . '/../cache/twin_state.json');

if (!function_exists('cidp_invalidate_live_twin_cache')) {
    /**
     * Invalidate Digital Twin file cache immediately (< 0.1ms) without synchronously
     * rebuilding the full multi-table snapshot JSON on non-Twin operational requests.
     */
    function cidp_invalidate_live_twin_cache(): void {
        if (defined('TWIN_CACHE_FILE') && is_file(TWIN_CACHE_FILE)) {
            @unlink(TWIN_CACHE_FILE);
        }
    }
}

/**
 * Compute lightweight real-time database content signature across all physical,
 * customs, CFS, rail, equipment, and billing tables (< 2ms in MySQL).
 * Ensures mutations from ANY device, module, AI Agent, or direct SQL are detected immediately.
 */
function get_twin_db_signature(PDO $pdo): string {
    try {
        $sql = "SELECT CONCAT_WS(':',
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, container_number, status, COALESCE(block,''), COALESCE(bay,''), COALESCE(`row`,''), COALESCE(tier,''), COALESCE(customs_status,''), COALESCE(gross_weight_kg,0)))), 0)) FROM containers),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, license_plate, status, COALESCE(gate_lane,''), COALESCE(gate_out_lane,''), COALESCE(gate_out_approved,0), COALESCE(container_number,''), COALESCE(destination,''), COALESCE(weight_gross,0)))), 0)) FROM trucks),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(to_block,''), COALESCE(to_bay,'')))), 0)) FROM work_orders),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, ROUND(COALESCE(gps_x,0),1), ROUND(COALESCE(gps_y,0),1), COALESCE(current_container,''), COALESCE(last_block,'')))), 0)) FROM equipment),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(id), 0)) FROM yard_events),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(rack_location,''), COALESCE(customs_status,''), COALESCE(gross_weight_kg,0)))), 0)) FROM cfs_pallets),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(dock_ramp,''), COALESCE(total_packages,0)))), 0)) FROM cfs_jobs),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(pallet_sscc,'')))), 0)) FROM master_lokasi),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(arrival_kind,'NONE'), COALESCE(loaded_wagons,0), COALESCE(total_wagons,0), COALESCE(UNIX_TIMESTAMP(arrival_time),0), COALESCE(UNIX_TIMESTAMP(departure_time),0)))), 0)) FROM trains),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(id), 0)) FROM reefer_telemetry),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, payment_status, COALESCE(total_amount,0)))), 0)) FROM billing_invoices),
            (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, COALESCE(anomaly_code,''), COALESCE(resolution_status,'')))), 0)) FROM preadvice)
        )";
        return md5((string)$pdo->query($sql)->fetchColumn());
    } catch (Exception $e) {
        return 'sig_' . floor(microtime(true));
    }
}

/**
 * Fetch full unified twin state across the three flows (Physical, Information, Financial)
 */
function get_live_twin_state(PDO $pdo, bool $force_refresh = false): array {
    $db_signature = get_twin_db_signature($pdo);

    // Return cached state ONLY when DB signature matches AND cache is fresh (< 3s)
    if (!$force_refresh && file_exists(TWIN_CACHE_FILE)) {
        $mtime = filemtime(TWIN_CACHE_FILE);
        if ((microtime(true) - $mtime) < 3.0) {
            $cached = @json_decode(file_get_contents(TWIN_CACHE_FILE), true);
            if ($cached && is_array($cached) && (($cached['system']['db_signature'] ?? '') === $db_signature)) {
                return $cached;
            }
        }
    }

    $timestamp = microtime(true);
    $time_iso = date('c');

    // 1. ALIRAN FISIK (Physical Flow: Coordinates, Equipment, Trucks, Yard Slots & CFS Interior)
    $defaultCoords = [
        'RS-01'     => [270.0, 205.0, 'A'],
        'RS-02'     => [770.0, 470.0, 'E'],
        'RS-03'     => [770.0, 250.0, 'REEFER'],
        'RS-04'     => [1005.0, 250.0, 'EMPTY'],
        'RTG-01'    => [600.0, 625.0, 'RAIL'],
        'RTG-02'    => [270.0, 250.0, 'A'],
        'RTG-03'    => [490.0, 250.0, 'B'],
        'RTG-04'    => [270.0, 470.0, 'C'],
        'RTG-05'    => [490.0, 470.0, 'D'],
        'FL-01'     => [140.0, 240.0, 'CFS'],
        'FL-02'     => [835.0, 470.0, 'E'],
        'FL-03'     => [148.0, 310.0, 'CFS'],
        'FL-04'     => [90.0,  350.0, 'CFS'],
        'CDP-TT-01' => [360.0, 585.0, 'RAIL'],
        'CDP-TT-02' => [635.0, 470.0, 'E']
    ];
    $equipment = [];
    try {
        $eq_stmt = $pdo->query("SELECT * FROM equipment ORDER BY id ASC");
        while ($eq = $eq_stmt->fetch(PDO::FETCH_ASSOC)) {
            $eqId = $eq['equipment_id'];
            $def = $defaultCoords[$eqId] ?? [350.0, 300.0, 'B'];
            $gx = (float)$eq['gps_x'];
            $gy = (float)$eq['gps_y'];
            if ($gx <= 0 && $gy <= 0) {
                $gx = $def[0];
                $gy = $def[1];
            }
            $equipment[$eqId] = [
                'id' => $eqId,
                'type' => $eq['equipment_type'],
                'brand' => $eq['brand_model'] ?? 'Kalmar DRG450',
                'operator' => $eq['operator_name'] ?? 'Operator Siaga',
                'status' => $eq['status'] ?? 'idle',
                'gps_x' => $gx,
                'gps_y' => $gy,
                'carried_container' => $eq['current_container'],
                'last_block' => $eq['last_block'] ?? $def[2],
                'fuel_percent' => (int)($eq['fuel_percent'] ?? 85),
                'hours_today' => (float)($eq['hours_today'] ?? 4.2),
                'spreader_locked' => !empty($eq['current_container']),
                'last_updated' => $eq['last_updated'] ?? $time_iso
            ];
        }
    } catch (Exception $e) {}

    // Ensure default RS units exist if DB has none
    if (empty($equipment)) {
        $equipment = [
            'RS-01' => ['id' => 'RS-01', 'type' => 'REACH_STACKER', 'brand' => 'Kalmar DRG450', 'operator' => 'Budi Santoso', 'status' => 'idle', 'gps_x' => 270.0, 'gps_y' => 175.0, 'carried_container' => null, 'last_block' => 'A', 'fuel_percent' => 88, 'hours_today' => 3.5, 'spreader_locked' => false, 'last_updated' => $time_iso],
            'RS-02' => ['id' => 'RS-02', 'type' => 'REACH_STACKER', 'brand' => 'Kalmar DRG450', 'operator' => 'Agus Prayitno', 'status' => 'idle', 'gps_x' => 490.0, 'gps_y' => 175.0, 'carried_container' => null, 'last_block' => 'B', 'fuel_percent' => 74, 'hours_today' => 5.2, 'spreader_locked' => false, 'last_updated' => $time_iso],
            'RS-03' => ['id' => 'RS-03', 'type' => 'REACH_STACKER', 'brand' => 'Kalmar DRG450', 'operator' => 'Dedi Suryadi', 'status' => 'idle', 'gps_x' => 770.0, 'gps_y' => 175.0, 'carried_container' => null, 'last_block' => 'REEFER', 'fuel_percent' => 92, 'hours_today' => 2.1, 'spreader_locked' => false, 'last_updated' => $time_iso],
            'RTG-01' => ['id' => 'RTG-01', 'type' => 'RTG_CRANE', 'brand' => 'Kalmar Zero-Emission RTG', 'operator' => 'Hendro Wijaya', 'status' => 'idle', 'gps_x' => 600.0, 'gps_y' => 625.0, 'carried_container' => null, 'last_block' => 'RAIL', 'fuel_percent' => 95, 'hours_today' => 6.0, 'spreader_locked' => false, 'last_updated' => $time_iso],
        ];
    }

    cidp_ensure_gate_schema($pdo);

    // Active Trucks strictly inside terminal / at gate (exclude outside pre-advice 'scheduled' & exited 'gate_out')
    $trucks = [];
    $recent_gate_out = [];
    try {
        // Prioritaskan truk yang sedang bergerak aktif (in_yard / loading terbaru) di urutan atas agar tidak tertutup antrean statis at_gate!
        $tr_stmt = $pdo->query("SELECT * FROM trucks WHERE status IN ('in_yard', 'loading', 'at_gate', 'queuing') ORDER BY FIELD(status, 'in_yard', 'loading', 'at_gate', 'queuing'), COALESCE(gate_in_time, created_at) DESC, id DESC LIMIT 24");
        $trucks = $tr_stmt->fetchAll(PDO::FETCH_ASSOC);

        // Sinkronkan target_block & target_bay truk dari posisi nyata kontainernya agar tujuan 3D selalu 100% sesuai identitas slot kontainer!
        $ctrLocMap = [];
        try {
            $clSt = $pdo->query("SELECT UPPER(container_number) AS cn, block, bay FROM containers WHERE status IN ('in_transit', 'in_yard') AND block IS NOT NULL AND UPPER(block) NOT IN ('OUTSIDE', 'GATE')");
            while ($clr = $clSt->fetch(PDO::FETCH_ASSOC)) {
                $ctrLocMap[$clr['cn']] = $clr;
            }
        } catch (Throwable $e) {}

        $outLaneLoad = ['OUT-01' => 0, 'OUT-02' => 0, 'OUT-03' => 0, 'OUT-04' => 0];
        foreach ($trucks as &$trkRow) {
            $trkCnKey = strtoupper(trim((string)($trkRow['container_number'] ?? '')));
            if ($trkCnKey !== '' && isset($ctrLocMap[$trkCnKey])) {
                $realBlk = strtoupper(trim((string)($ctrLocMap[$trkCnKey]['block'] ?? '')));
                if ($realBlk !== '') {
                    $trkRow['target_block'] = $realBlk;
                }
                $trkRow['target_bay'] = max(1, (int)($ctrLocMap[$trkCnKey]['bay'] ?: 1));
            } else {
                $trkRow['target_bay'] = 1;
            }
            $destTxt = (string)($trkRow['destination'] ?? '');
            $outRaw = trim((string)($trkRow['gate_out_lane'] ?? ''));
            $isWaitOut = (($trkRow['status'] ?? '') === 'at_gate') && (
                stripos($destTxt, 'Gate-Out') !== false
                || stripos($destTxt, 'Siap Out') !== false
                || stripos($destTxt, 'Selesai') !== false
                || $outRaw !== ''
            );
            if ($isWaitOut) {
                if ($outRaw === '') {
                    $jobT = strtolower((string)($trkRow['job_type'] ?? 'drop_off'));
                    $isEmptyCh = ($jobT === 'drop_off' && empty($trkRow['container_number']));
                    $prefOrder = $isEmptyCh
                        ? ['OUT-03', 'OUT-04', 'OUT-01', 'OUT-02']
                        : (stripos($destTxt, 'LCL') !== false
                            ? ['OUT-02', 'OUT-01', 'OUT-04', 'OUT-03']
                            : ['OUT-01', 'OUT-02', 'OUT-04', 'OUT-03']);
                    $bestLane = $prefOrder[0];
                    $bestCnt = $outLaneLoad[$bestLane];
                    foreach ($prefOrder as $cand) {
                        if ($outLaneLoad[$cand] < $bestCnt) {
                            $bestCnt = $outLaneLoad[$cand];
                            $bestLane = $cand;
                        }
                    }
                    $outRaw = $bestLane;
                }
                $normOut = cidp_normalize_gate_lane($outRaw, 'OUT');
                if (isset($outLaneLoad[$normOut])) {
                    $outLaneLoad[$normOut]++;
                }
                $outRaw = $normOut;
            }
            $trkRow['is_waiting_gate_out'] = $isWaitOut;
            $trkRow['assigned_out_lane']   = $outRaw !== '' ? cidp_normalize_gate_lane($outRaw, 'OUT') : null;
            $trkRow['gate_out_approved']   = ((int)($trkRow['gate_out_approved'] ?? 0) === 1);
            $trkRow['billing_paid']        = true;
            $trkRow['unpaid_amount']       = 0;
            $trkRow['unpaid_count']        = 0;
            $trkRow['gate_out_ready']      = $trkRow['gate_out_approved'];
            $trkRow['gate_out_blocked_reason'] = $trkRow['gate_out_approved'] ? '' : 'APPROVAL_REQUIRED';
            if ($isWaitOut) {
                if (!function_exists('cidp_evaluate_gate_out_clearance') && is_file(__DIR__ . '/dryport_flow_engine.php')) {
                    @require_once __DIR__ . '/dryport_flow_engine.php';
                }
                if (function_exists('cidp_evaluate_gate_out_clearance')) {
                    $evTwin = cidp_evaluate_gate_out_clearance($pdo, [
                        'truck_id'         => (int)($trkRow['id'] ?? 0),
                        'truck_plate'      => (string)($trkRow['license_plate'] ?? ''),
                        'container_number' => (string)($trkRow['container_number'] ?? ''),
                        'check_approval'   => true,
                    ]);
                    $trkRow['gate_out_approved']       = (bool)$evTwin['gate_out_approved'];
                    $trkRow['billing_paid']            = (bool)$evTwin['billing_paid'];
                    $trkRow['unpaid_amount']           = (float)$evTwin['unpaid_amount'];
                    $trkRow['unpaid_count']            = (int)$evTwin['unpaid_count'];
                    $trkRow['gate_out_ready']          = (bool)$evTwin['allowed'];
                    $trkRow['gate_out_blocked_reason'] = (string)$evTwin['blocked_reason'];
                }
            }
        }
        unset($trkRow);

        $go_stmt = $pdo->query("SELECT license_plate, driver_name, company, container_number, gate_out_lane, gate_out_time, weight_gross, TIMESTAMPDIFF(SECOND, COALESCE(gate_out_time, created_at), NOW()) AS out_age_sec FROM trucks WHERE status = 'gate_out' ORDER BY COALESCE(gate_out_time, created_at) DESC, id DESC LIMIT 6");
        $recent_gate_out = $go_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    // Map per-container billing status & latest reefer telemetry
    $ctr_billing_map = [];
    try {
        $b_stmt = $pdo->query("SELECT container_number, CASE WHEN SUM(CASE WHEN payment_status <> 'PAID' THEN 1 ELSE 0 END) > 0 THEN 'PENDING' ELSE 'PAID' END AS pay_stat FROM billing_invoices GROUP BY container_number");
        while ($br = $b_stmt->fetch(PDO::FETCH_ASSOC)) {
            $ctr_billing_map[$br['container_number']] = $br['pay_stat'];
        }
    } catch (Exception $e) {}

    $reefer_latest_map = [];
    $reefer_units = [];
    $reefer_alarms = 0;
    $reefer_temp_sum = 0.0;
    $reefer_temp_cnt = 0;
    try {
        $rf_stmt = $pdo->query("SELECT r1.* FROM reefer_telemetry r1 INNER JOIN (SELECT container_number, MAX(id) AS max_id FROM reefer_telemetry GROUP BY container_number) r2 ON r1.id = r2.max_id ORDER BY r1.id DESC");
        while ($rr = $rf_stmt->fetch(PDO::FETCH_ASSOC)) {
            $reefer_latest_map[$rr['container_number']] = $rr;
            if (strtoupper((string)($rr['status'] ?? '')) === 'UNPLUGGED') {
                continue;
            }
            $reefer_units[] = $rr;
            if ($rr['status'] === 'ALARM') $reefer_alarms++;
            if ($rr['supply_temp_c'] !== null) {
                $reefer_temp_sum += (float)$rr['supply_temp_c'];
                $reefer_temp_cnt++;
            }
        }
    } catch (Exception $e) {}

    // Containers in Yard, In Transit, On Rail & Block Distribution
    $containers_count = 0;
    $expected_count = 0;
    $blocks = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0, 'REEFER' => 0, 'DG' => 0, 'EMPTY' => 0];
    $active_slots = [];
    $in_transit_containers = [];
    $on_rail_containers = [];
    try {
        $containers_count = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND UPPER(COALESCE(block, '')) NOT IN ('GATE', 'OUTSIDE', 'RAIL')")->fetchColumn();
        $expected_count = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'expected'")->fetchColumn();

        $railNoteByCn = [];
        try {
            $rnSt = $pdo->query("SELECT container_number, notes FROM yard_events WHERE event_type = 'RAIL_LOADING' ORDER BY id DESC LIMIT 60");
            foreach ($rnSt->fetchAll(PDO::FETCH_ASSOC) as $rn) {
                if (!isset($railNoteByCn[$rn['container_number']])) {
                    $railNoteByCn[$rn['container_number']] = (string)($rn['notes'] ?? '');
                }
            }
        } catch (Throwable $e) {}

        $slot_stmt = $pdo->query("SELECT id, container_number, iso_code, size_type, cargo_type, flow_direction, load_status, lifecycle_state, customs_doc_type, arrival_mode, departure_mode, assigned_train_code, owner_company, seal_number, block, bay, `row`, tier, customs_status, gross_weight_kg, status, gate_in_time FROM containers WHERE status IN ('in_yard','in_transit','on_rail') ORDER BY id DESC LIMIT 250");
        $seenTwinCtrs = [];
        $claimedRailTargets = [];
        while ($c = $slot_stmt->fetch(PDO::FETCH_ASSOC)) {
            $cn = strtoupper(trim((string)($c['container_number'] ?? '')));
            if ($cn === '' || isset($seenTwinCtrs[$cn])) continue;
            $seenTwinCtrs[$cn] = true;
            $bStat = $ctr_billing_map[$cn] ?? 'NO_INVOICE';
            $rfInfo = $reefer_latest_map[$cn] ?? null;
            $cStat = $c['customs_status'] ?? 'PENDING';
            $isHold = in_array($cStat, ['RED_LANE_CHECK', 'INSPECTION', 'RED_LINE', 'DOC_HOLD', 'VGM_HOLD'], true) || ($rfInfo && $rfInfo['status'] === 'ALARM');
            $isInboundUnload = ($c['status'] === 'in_transit') || in_array($cStat, ['PLP_TRANSIT', 'PENDING', 'IMPORT_ARRIVED', 'GATE_IN'], true);
            $isReadyOut = ($cStat === 'SPPB_CLEARED' && in_array($bStat, ['PAID', 'NO_INVOICE'], true));
            $roleFlow = $isHold ? 'hold' : ($isInboundUnload ? 'unload_in' : ($isReadyOut ? 'load_out' : 'stored'));
            $dwellDays = !empty($c['gate_in_time']) ? max(0, (int)floor((time() - strtotime((string)$c['gate_in_time'])) / 86400)) : 0;

            $railNote = $railNoteByCn[$cn] ?? '';
            $assignedTr = strtoupper(trim((string)($c['assigned_train_code'] ?? '')));
            if ($assignedTr === '') {
                if (preg_match('/KA\s*\d{4}/i', $railNote, $mTrN)) {
                    $assignedTr = strtoupper(preg_replace('/\s+/', ' ', trim($mTrN[0])));
                } elseif (strtoupper((string)($c['arrival_mode'] ?? '')) === 'RAIL' || strtoupper((string)($c['flow_direction'] ?? '')) === 'IMPORT_FULL') {
                    $assignedTr = 'KA 2518';
                } elseif (strtoupper((string)($c['departure_mode'] ?? '')) === 'RAIL') {
                    $assignedTr = 'KA 2519';
                }
            }

            $item = [
                'id' => $c['id'],
                'container_number' => $cn,
                'iso_code' => $c['iso_code'] ?? '45G1',
                'size_type' => $c['size_type'] ?? '40FT HIGH CUBE',
                'type' => $c['cargo_type'] ?? 'dry',
                'flow_direction' => $c['flow_direction'] ?? 'IMPORT_FULL',
                'arrival_mode' => $c['arrival_mode'] ?? 'TRUCK',
                'departure_mode' => $c['departure_mode'] ?? null,
                'assigned_train_code' => $assignedTr !== '' ? $assignedTr : null,
                'train_code' => ($c['status'] === 'on_rail') ? ($assignedTr !== '' ? $assignedTr : 'KA 2519') : null,
                'owner' => $c['owner_company'] ?? 'Principal',
                'seal_number' => $c['seal_number'] ?? '-',
                'block' => $c['block'],
                'bay' => $c['bay'],
                'row' => $c['row'],
                'tier' => $c['tier'],
                'customs' => $cStat,
                'billing' => $bStat,
                'weight' => (float)$c['gross_weight_kg'],
                'status' => $c['status'],
                'gate_in_time' => $c['gate_in_time'] ?? null,
                'dwell_days' => $dwellDays,
                'role_flow' => $roleFlow,
                'reefer' => $rfInfo ? [
                    'socket' => $rfInfo['socket_id'],
                    'set_c' => (float)$rfInfo['set_temp_c'],
                    'supply_c' => (float)$rfInfo['supply_temp_c'],
                    'power_kw' => (float)$rfInfo['power_kw'],
                    'status' => strtoupper((string)($rfInfo['status'] ?? 'NORMAL')),
                    'plugged' => (strtoupper((string)($rfInfo['status'] ?? 'NORMAL')) !== 'UNPLUGGED'),
                    'alarm' => (strtoupper((string)($rfInfo['status'] ?? '')) === 'ALARM')
                ] : null
            ];

            if ($c['status'] === 'in_yard') {
                $blk = strtoupper(trim((string)($c['block'] ?? 'A')));
                if (!in_array($blk, ['GATE', 'OUTSIDE', 'RAIL', ''], true)) {
                    $blocks[$blk] = ($blocks[$blk] ?? 0) + 1;
                    $active_slots[] = $item;
                }
            } elseif ($c['status'] === 'in_transit') {
                $in_transit_containers[] = $item;
            } elseif ($c['status'] === 'on_rail') {
                $isOutboundLoad = (strtoupper((string)($c['lifecycle_state'] ?? '')) === 'LOADED_TO_RAIL_TRUCK')
                    || (strtoupper((string)($c['flow_direction'] ?? '')) === 'EXPORT_FULL')
                    || (strtoupper((string)($c['departure_mode'] ?? '')) === 'RAIL' && strtoupper((string)($c['arrival_mode'] ?? 'TRUCK')) !== 'RAIL');
                if (!$isOutboundLoad && function_exists('cidp_resolve_rail_inbound_target')) {
                    $rTarget = cidp_resolve_rail_inbound_target($pdo, $c, $claimedRailTargets);
                    $item['rec_block'] = $rTarget['block'];
                    $item['rec_bay']   = $rTarget['bay'];
                    $item['rec_row']   = $rTarget['row'];
                    $item['rec_tier']  = $rTarget['tier'];
                    $item['rec_code']  = $rTarget['code'];
                    $item['rec_eq']    = $rTarget['equipment_id'];
                }
                $on_rail_containers[] = $item;
            }
        }
    } catch (Exception $e) {}

    // Trains at Rail Siding (with UNIX epochs & recently departed onboard manifest containers so rollout never loses boxes even after page refresh)
    $trains = [];
    try {
        $trn_stmt = $pdo->query("SELECT *, UNIX_TIMESTAMP(arrival_time) AS arrival_epoch, UNIX_TIMESTAMP(departure_time) AS departure_epoch, UNIX_TIMESTAMP() AS sql_server_epoch FROM trains ORDER BY id ASC LIMIT 12");
        $trains = $trn_stmt->fetchAll(PDO::FETCH_ASSOC);
        $mnfSt = $pdo->prepare("SELECT containers_csv FROM transport_manifests
            WHERE transport_mode = 'RAIL' AND UPPER(carrier_unit) LIKE CONCAT(?, '%')
              AND departed_at IS NOT NULL AND departed_at >= DATE_SUB(?, INTERVAL 30 SECOND)
            ORDER BY id DESC LIMIT 1");
        foreach ($trains as &$trRef) {
            $trRef['departing_containers'] = [];
            $tStLow = strtolower(trim((string)($trRef['status'] ?? '')));
            $depEpVal = (int)($trRef['departure_epoch'] ?? 0);
            $srvEpVal = (int)($trRef['sql_server_epoch'] ?? time());
            if ($tStLow === 'departed' && $depEpVal > 0 && ($srvEpVal - $depEpVal) >= -10 && ($srvEpVal - $depEpVal) <= 300 && !empty($trRef['departure_time'])) {
                $tCodeUp = strtoupper(trim((string)($trRef['train_code'] ?? '')));
                if ($tCodeUp !== '') {
                    $mnfSt->execute([$tCodeUp, $trRef['departure_time']]);
                    $csv = (string)($mnfSt->fetchColumn() ?: '');
                    $csvList = array_values(array_filter(array_map(static fn($v) => strtoupper(trim($v)), explode(',', $csv))));
                    if (!empty($csvList)) {
                        $ph = implode(',', array_fill(0, count($csvList), '?'));
                        $depCSt = $pdo->prepare("SELECT id, container_number, iso_code, size_type, cargo_type, flow_direction, assigned_train_code, owner_company, seal_number, block, bay, `row`, tier, customs_status, gross_weight_kg, status FROM containers WHERE UPPER(container_number) IN ({$ph}) ORDER BY COALESCE(NULLIF(bay,''), 'Z99') ASC, id ASC");
                        $depCSt->execute($csvList);
                        foreach ($depCSt->fetchAll(PDO::FETCH_ASSOC) as $dc) {
                            $dcn = strtoupper(trim((string)($dc['container_number'] ?? '')));
                            if ($dcn === '') continue;
                            $dcStat = (string)($dc['customs_status'] ?? 'SPPB_CLEARED');
                            $dcBill = $ctr_billing_map[$dcn] ?? 'NO_INVOICE';
                            $trRef['departing_containers'][] = [
                                'id' => $dc['id'],
                                'container_number' => $dcn,
                                'iso_code' => $dc['iso_code'] ?? '45G1',
                                'size_type' => $dc['size_type'] ?? '40FT HIGH CUBE',
                                'type' => $dc['cargo_type'] ?? 'dry',
                                'flow_direction' => $dc['flow_direction'] ?? 'EXPORT_FULL',
                                'assigned_train_code' => $tCodeUp,
                                'train_code' => $tCodeUp,
                                'owner' => $dc['owner_company'] ?? 'Principal',
                                'seal_number' => $dc['seal_number'] ?? '-',
                                'block' => 'RAIL',
                                'bay' => $dc['bay'] ?? null,
                                'row' => $dc['row'] ?? '1',
                                'tier' => $dc['tier'] ?? '1',
                                'customs' => $dcStat,
                                'billing' => $dcBill,
                                'weight' => (float)($dc['gross_weight_kg'] ?? 24000),
                                'status' => $dc['status'] ?? 'departed',
                                'role_flow' => 'load_out',
                            ];
                        }
                    }
                }
            }
        }
        unset($trRef);
    } catch (Exception $e) {}

    // CFS active jobs, CFS pallets (SSCC-18) inside warehouse & scheduled preadvice queue
    $cfs_jobs = [];
    $cfs_pallets = [];
    $cfs_containers = [];
    $cfs_summary = [
        'active_jobs' => 0,
        'completed_jobs' => 0,
        'pallets_in_rack' => 0,
        'pallets_dispatched' => 0,
        'total_weight_kg' => 0.0,
        'total_cbm' => 0.0,
        'ramps' => [
            'D1' => ['ramp' => 'D1', 'status' => 'STANDBY', 'container' => null, 'job_number' => null],
            'D2' => ['ramp' => 'D2', 'status' => 'STANDBY', 'container' => null, 'job_number' => null],
            'D3' => ['ramp' => 'D3', 'status' => 'STANDBY', 'container' => null, 'job_number' => null],
            'D4' => ['ramp' => 'D4', 'status' => 'STANDBY', 'container' => null, 'job_number' => null],
            'D5' => ['ramp' => 'D5', 'status' => 'STANDBY', 'container' => null, 'job_number' => null],
        ]
    ];
    try {
        $cfsTruckByCtr = [];
        foreach ($trucks as $trRow) {
            $tc = strtoupper(trim((string)($trRow['container_number'] ?? '')));
            if ($tc !== '' && !empty($trRow['license_plate'])) {
                $cfsTruckByCtr[$tc] = strtoupper((string)$trRow['license_plate']);
            }
        }

        $cfs_q = $pdo->query("SELECT id, job_number, job_type, container_number, dock_ramp, shipper_consignee, customs_status, status, total_packages, total_weight_kg, total_cbm, tally_notes FROM cfs_jobs ORDER BY id DESC LIMIT 15");
        $cfs_jobs = $cfs_q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cfs_jobs as $cj) {
            $rmp = strtoupper(trim($cj['dock_ramp'] ?? 'D1'));
            $jType = strtoupper(trim((string)($cj['job_type'] ?? 'STRIPPING')));
            $modeLbl = ($jType === 'STUFFING') ? 'AMBIL LCL' : 'BONGKAR LCL';
            $tPlate = '';
            if (preg_match('/\[PLAT:([^\]]+)\]/i', (string)($cj['tally_notes'] ?? ''), $pm)) {
                $tPlate = strtoupper(trim($pm[1]));
            }
            if ($tPlate === '' && !empty($cj['container_number'])) {
                $tPlate = $cfsTruckByCtr[strtoupper((string)$cj['container_number'])] ?? '';
            }
            if ($cj['status'] === 'IN_PROGRESS' || $cj['status'] === 'HOLD') {
                $cfs_summary['active_jobs']++;
                if (isset($cfs_summary['ramps'][$rmp]) && $cfs_summary['ramps'][$rmp]['status'] === 'STANDBY') {
                    $cfs_summary['ramps'][$rmp] = [
                        'ramp' => $rmp,
                        'status' => $cj['status'],
                        'container' => $cj['container_number'],
                        'truck_plate' => $tPlate ?: 'Truk LCL',
                        'job_number' => $cj['job_number'],
                        'job_type' => $jType,
                        'mode_label' => $modeLbl,
                        'party' => $cj['shipper_consignee'] ?: 'Customer LCL',
                        'packages' => (int)($cj['total_packages'] ?? 0),
                        'weight_kg' => (float)($cj['total_weight_kg'] ?? 0),
                    ];
                }
            } elseif ($cj['status'] === 'COMPLETED') {
                $cfs_summary['completed_jobs']++;
            }
        }

        $pal_q = $pdo->query("SELECT id, job_id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date FROM cfs_pallets ORDER BY id DESC LIMIT 36");
        $raw_pallets = $pal_q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($raw_pallets as $cp) {
            if ($cp['status'] === 'DISPATCHED') {
                $cfs_summary['pallets_dispatched']++;
            } else {
                $cfs_summary['pallets_in_rack']++;
                $cfs_summary['total_weight_kg'] += (float)($cp['gross_weight_kg'] ?? 0);
                $cfs_summary['total_cbm'] += (float)($cp['cbm'] ?? 0);
            }
            $sscc = (string)($cp['pallet_sscc'] ?? '');
            $cp['pallet_code'] = 'LCL-' . substr($sscc, -4);
            $cp['sscc_barcode'] = $sscc;
            $cp['container_number'] = $cp['container_origin'] ?? '-';
            $cp['cargo_description'] = $cp['commodity_name'] ?? 'Kargo LCL';
            $cp['weight_kg'] = (float)($cp['gross_weight_kg'] ?? 0);
            $cp['volume_cbm'] = (float)($cp['cbm'] ?? 0);
            $cfs_pallets[] = $cp;
        }
        $cfs_summary['total_weight_kg'] = round($cfs_summary['total_weight_kg'], 1);
        $cfs_summary['total_cbm'] = round($cfs_summary['total_cbm'], 2);

        $seenRamps = [];
        foreach ($cfs_jobs as $cj) {
            if ($cj['status'] !== 'COMPLETED') {
                $rNo = strtoupper(trim((string)($cj['dock_ramp'] ?: 'D1')));
                if (isset($seenRamps[$rNo])) continue;
                $seenRamps[$rNo] = true;
                $jType = strtoupper(trim((string)($cj['job_type'] ?: 'STRIPPING')));
                $tPlate = '';
                if (preg_match('/\[PLAT:([^\]]+)\]/i', (string)($cj['tally_notes'] ?? ''), $pm)) {
                    $tPlate = strtoupper(trim($pm[1]));
                }
                if ($tPlate === '' && !empty($cj['container_number'])) {
                    $tPlate = $cfsTruckByCtr[strtoupper((string)$cj['container_number'])] ?? 'Truk LCL';
                }
                $cfs_containers[] = [
                    'container_number' => $cj['container_number'],
                    'truck_plate' => $tPlate ?: 'Truk LCL',
                    'ramp_no' => $rNo,
                    'operation_type' => $jType,
                    'mode_label' => ($jType === 'STUFFING') ? 'AMBIL LCL' : 'BONGKAR LCL',
                    'status' => $cj['status'],
                    'processed_pallets' => max(1, (int)($cj['total_packages'] ?? 24)),
                    'weight_kg' => (float)($cj['total_weight_kg'] ?? 0),
                    'bl_number' => 'LCL-' . substr(preg_replace('/\D/', '', $cj['job_number']), -4),
                    'consignee' => $cj['shipper_consignee'] ?: 'Customer Gudang LCL'
                ];
            }
        }
    } catch (Exception $e) {}

    // Live 6-Block CFS Rack Occupancy Matrix (master_lokasi JOIN cfs_pallets)
    $cfs_rack_grid = [];
    $cfs_rack_stats = ['total_blocks' => 6, 'total_sectors' => 0, 'total_slots' => 0, 'filled' => 0, 'empty' => 0, 'occupancy_pct' => 0.0];
    try {
        $ml_stmt = $pdo->query("SELECT ml.blok, ml.bagian, ml.rak, ml.status, ml.pallet_sscc, ml.commodity_name, cp.container_origin, cp.consignee, cp.gross_weight_kg, cp.cbm, cp.carton_count, cp.customs_status, cp.status AS pallet_status FROM master_lokasi ml LEFT JOIN cfs_pallets cp ON cp.pallet_sscc = ml.pallet_sscc AND cp.status IN ('IN_RACK','STAGING_OUT','HOLD') ORDER BY ml.blok ASC, ml.bagian ASC, ml.rak ASC");
        $sectorKeys = [];
        while ($mr = $ml_stmt->fetch(PDO::FETCH_ASSOC)) {
            $b = (string)$mr['blok'];
            $sec = strtoupper(trim($mr['bagian']));
            $rk = (int)$mr['rak'];
            $isTerisi = (strtolower(trim($mr['status'])) === 'terisi');
            $sectorKeys[$b . '|' . $sec] = true;
            $cfs_rack_stats['total_slots']++;
            if ($isTerisi) $cfs_rack_stats['filled']++;
            else $cfs_rack_stats['empty']++;
            $cfs_rack_grid[$b][$sec][(string)$rk] = [
                'rak' => $rk,
                'code' => sprintf('AISLE-%s-%02d-L%d', $sec, (int)$b, $rk),
                'filled' => $isTerisi,
                'pallet_sscc' => $mr['pallet_sscc'] ?: null,
                'commodity_name' => $mr['commodity_name'] ?: null,
                'container_origin' => $mr['container_origin'] ?: null,
                'consignee' => $mr['consignee'] ?: null,
                'weight_kg' => (float)($mr['gross_weight_kg'] ?? 0),
                'cbm' => (float)($mr['cbm'] ?? 0),
                'cartons' => (int)($mr['carton_count'] ?? 0),
                'customs_status' => $mr['customs_status'] ?: 'CLEARED',
                'pallet_status' => $mr['pallet_status'] ?: ($isTerisi ? 'IN_RACK' : 'KOSONG')
            ];
        }
        $cfs_rack_stats['total_blocks'] = max(6, count($cfs_rack_grid));
        $cfs_rack_stats['total_sectors'] = count($sectorKeys);
        $cfs_rack_stats['occupancy_pct'] = $cfs_rack_stats['total_slots'] > 0
            ? round(($cfs_rack_stats['filled'] / $cfs_rack_stats['total_slots']) * 100, 1)
            : 0.0;
    } catch (Exception $e) {}

    $preadvice_queue = [];
    try {
        $pq = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, cargo_type, target_block, status FROM preadvice WHERE status = 'SCHEDULED' ORDER BY id ASC LIMIT 6");
        $preadvice_queue = $pq->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    // 2. ALIRAN INFORMASI (Information Flow: RFID, OCR, CEISA 4.0, Reefer Telematics, Logs)
    $recent_events = [];
    $recent_rail_transfers = [];
    try {
        $ev_stmt = $pdo->query("SELECT *, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec FROM yard_events ORDER BY id DESC LIMIT 12");
        foreach ($ev_stmt->fetchAll(PDO::FETCH_ASSOC) as $evRow) {
            if (!empty($evRow['metadata_json'])) {
                $decEv = json_decode((string)$evRow['metadata_json'], true);
                if (is_array($decEv)) $evRow['meta'] = $decEv;
            }
            $recent_events[] = $evRow;
        }
        $rt_stmt = $pdo->query("SELECT id, event_type, container_number, equipment_id, from_block, to_block, operator_name, notes, metadata_json, created_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec FROM yard_events WHERE event_type IN ('RAIL_LOADING','RAIL_UNLOADING') ORDER BY id DESC LIMIT 16");
        foreach ($rt_stmt->fetchAll(PDO::FETCH_ASSOC) as $rtRow) {
            $metaRt = [];
            if (!empty($rtRow['metadata_json'])) {
                $decRt = json_decode((string)$rtRow['metadata_json'], true);
                if (is_array($decRt)) $metaRt = $decRt;
            }
            $rtRow['meta'] = $metaRt;
            $recent_rail_transfers[] = $rtRow;
        }
    } catch (Exception $e) {}

    // Gatehouse & Weighbridge 10-Lane Status (6 Gate-In + 4 Gate-Out)
    $gate_status = cidp_build_gate_twin_state($pdo, $trucks, $recent_events, $timestamp);

    $customs_summary = [
        'total_audited' => max($containers_count, 1),
        'sppb_cleared' => 0,
        'red_line_inspection' => 0,
        'clearance_rate_pct' => 100.0,
        'last_ceisa_sync' => $time_iso
    ];
    try {
        $c_tot = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'expected'")->fetchColumn();
        $c_clr = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'expected' AND customs_status = 'SPPB_CLEARED'")->fetchColumn();
        $c_red = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'expected' AND customs_status IN ('INSPECTION', 'RED_LINE', 'RED_LANE_CHECK')")->fetchColumn();
        $customs_summary['total_audited'] = max($c_tot, 1);
        $customs_summary['sppb_cleared'] = $c_clr;
        $customs_summary['red_line_inspection'] = $c_red;
        if ($customs_summary['total_audited'] > 0) {
            $customs_summary['clearance_rate_pct'] = min(100.0, round(($c_clr / $customs_summary['total_audited']) * 100, 1));
        }
    } catch (Exception $e) {}

    $reefer_telematics = [
        'active_plugs' => !empty($reefer_latest_map) ? count($reefer_units) : (int)($blocks['REEFER'] ?? 0),
        'total_capacity' => 120,
        'avg_temp_celsius' => $reefer_temp_cnt > 0 ? round($reefer_temp_sum / $reefer_temp_cnt, 1) : -18.4,
        'status' => $reefer_alarms > 0 ? 'ALARM' : 'OPTIMAL',
        'alerts' => $reefer_alarms,
        'units' => $reefer_units
    ];

    // Susun Antrean Kerja Nyata per Alat Berat (RTG-01..05, RS-02..04, FL-CFS) selaras SSoT Blok -> Alat/Operator
    $all_moves_cnt = 0;
    try {
        $all_moves_cnt = (int)$pdo->query("SELECT COUNT(*) FROM yard_events")->fetchColumn();
    } catch (Exception $e) {}

    $equipment_queues = [
        'RTG-02' => ['id' => 'RTG-02', 'zone' => 'Blok A • Ekspor',       'color' => 'sky',     'cam' => 'yard',   'total_moves' => 0, 'jobs' => []],
        'RTG-03' => ['id' => 'RTG-03', 'zone' => 'Blok B • Impor',        'color' => 'sky',     'cam' => 'yard',   'total_moves' => 0, 'jobs' => []],
        'RTG-04' => ['id' => 'RTG-04', 'zone' => 'Blok C • Domestik',     'color' => 'indigo',  'cam' => 'yard',   'total_moves' => 0, 'jobs' => []],
        'RTG-05' => ['id' => 'RTG-05', 'zone' => 'Blok D • Buffer KA',    'color' => 'purple',  'cam' => 'yard',   'total_moves' => 0, 'jobs' => []],
        'RTG-01' => ['id' => 'RTG-01', 'zone' => 'Rail Siding Pasoso',    'color' => 'emerald', 'cam' => 'rail',   'total_moves' => 0, 'jobs' => []],
        'RS-03'  => ['id' => 'RS-03',  'zone' => 'Reefer 380V Hub',       'color' => 'cyan',    'cam' => 'reefer', 'total_moves' => 0, 'jobs' => []],
        'RS-02'  => ['id' => 'RS-02',  'zone' => 'Blok E • DG/Behandle',  'color' => 'orange',  'cam' => 'reefer', 'total_moves' => 0, 'jobs' => []],
        'RS-04'  => ['id' => 'RS-04',  'zone' => 'Empty Container Depot', 'color' => 'slate',   'cam' => 'reefer', 'total_moves' => 0, 'jobs' => []],
        'FL-CFS' => ['id' => 'FL-01',  'zone' => 'Gudang CFS & Rampa',    'color' => 'teal',    'cam' => 'cfs',    'total_moves' => 0, 'jobs' => []]
    ];

    $mapBlkToQueueKey = static function (string $blkRaw, string $typeRaw = ''): string {
        $b = strtoupper(trim($blkRaw));
        if ($b === 'CFS') return 'FL-CFS';
        if ($b === 'RAIL') return 'RTG-01';
        if ($b === 'A') return 'RTG-02';
        if ($b === 'B') return 'RTG-03';
        if ($b === 'C') return 'RTG-04';
        if ($b === 'D') return 'RTG-05';
        if ($b === 'REEFER' || $typeRaw === 'reefer') return 'RS-03';
        if ($b === 'EMPTY' || $typeRaw === 'empty') return 'RS-04';
        if ($b === 'E' || $b === 'DG' || $typeRaw === 'dg') return 'RS-02';
        return 'RTG-03';
    };

    $pushQueueJob = function (string $eqKey, array $job) use (&$equipment_queues) {
        if (!isset($equipment_queues[$eqKey])) return;
        $equipment_queues[$eqKey]['total_moves']++;
        if (count($equipment_queues[$eqKey]['jobs']) < 7) {
            $equipment_queues[$eqKey]['jobs'][] = $job;
        }
    };

    // 0. Prioritaskan Work Orders aktif dari tabel work_orders (QUEUED / IN_PROGRESS)
    try {
        $wo_stmt = $pdo->query("SELECT container_number, wo_type, to_block, to_bay, equipment_id, status FROM work_orders WHERE status IN ('QUEUED', 'IN_PROGRESS') ORDER BY id ASC LIMIT 24");
        while ($wRow = $wo_stmt->fetch(PDO::FETCH_ASSOC)) {
            $wEq = strtoupper(trim((string)($wRow['equipment_id'] ?? '')));
            $wBlk = strtoupper(trim((string)($wRow['to_block'] ?? 'B')));
            $qTarget = isset($equipment_queues[$wEq]) ? $wEq : (str_starts_with($wEq, 'FL-') ? 'FL-CFS' : $mapBlkToQueueKey($wBlk));
            $pushQueueJob($qTarget, [
                'container' => $wRow['container_number'],
                'slot' => $wBlk . ($wRow['to_bay'] ? '-' . str_pad((string)$wRow['to_bay'], 2, '0', STR_PAD_LEFT) : ''),
                'block' => $wBlk,
                'mode' => 'ACTIVE',
                'label' => substr((string)$wRow['container_number'], 0, 7) . ' • ' . str_replace('_', ' ', (string)$wRow['wo_type'])
            ]);
        }
    } catch (Exception $e) {}

    // Map equipment carried containers & active transit/yard/rail/CFS items into work queues
    foreach (['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05', 'RTG-01', 'RS-01', 'RS-02', 'RS-03', 'RS-04', 'FL-01', 'FL-03', 'FL-04'] as $eqId) {
        $eqItem = $equipment[$eqId] ?? null;
        if ($eqItem && !empty($eqItem['carried_container'])) {
            $qKey = str_starts_with($eqId, 'FL-') ? 'FL-CFS' : (isset($equipment_queues[$eqId]) ? $eqId : $mapBlkToQueueKey((string)($eqItem['last_block'] ?? 'A')));
            $pushQueueJob($qKey, [
                'container' => $eqItem['carried_container'],
                'slot' => $eqItem['last_block'] ?: 'YARD',
                'block' => $eqItem['last_block'] ?: 'B',
                'mode' => 'ACTIVE',
                'label' => 'Carrying ' . substr($eqItem['carried_container'], 0, 7)
            ]);
        }
    }

    foreach ($in_transit_containers as $it) {
        $eqTarget = $mapBlkToQueueKey((string)($it['block'] ?? 'B'), (string)($it['type'] ?? ''));
        $pushQueueJob($eqTarget, [
            'container' => $it['container_number'],
            'slot' => ($it['block'] ?: 'GATE') . ' IN',
            'block' => $it['block'] ?: 'B',
            'mode' => 'ACTIVE',
            'label' => 'Unload ' . substr($it['container_number'], 0, 7)
        ]);
    }
    foreach ($active_slots as $sl) {
        $blk = strtoupper($sl['block'] ?? 'A');
        if ($blk === 'CFS') {
            $eqTarget = 'FL-CFS';
            $slotAddr = 'RAMP-' . ($sl['bay'] ?: 'D1');
            $mode = ($sl['role_flow'] === 'load_out') ? 'READY_LOAD' : 'ACTIVE';
        } else {
            $eqTarget = $mapBlkToQueueKey($blk, (string)($sl['type'] ?? ''));
            $mode = ($sl['role_flow'] === 'load_out') ? 'READY_LOAD' : (($sl['role_flow'] === 'hold') ? 'HOLD' : (($sl['role_flow'] === 'unload_in') ? 'ACTIVE' : 'DONE'));
            $slotAddr = $blk . '-' . str_pad((string)($sl['bay'] ?? 1), 2, '0', STR_PAD_LEFT);
        }
        $pushQueueJob($eqTarget, [
            'container' => $sl['container_number'],
            'slot' => $slotAddr,
            'block' => $blk,
            'mode' => $mode,
            'label' => $slotAddr . ' ' . ($sl['role_flow'] === 'load_out' ? 'LOAD' : ($sl['role_flow'] === 'hold' ? 'HOLD' : ($sl['role_flow'] === 'unload_in' ? 'DISCH' : 'IN')))
        ]);
    }
    foreach ($cfs_jobs as $cj) {
        if ($cj['status'] !== 'COMPLETED') {
            $rmp = strtoupper($cj['dock_ramp'] ?? 'D1');
            $pushQueueJob('FL-CFS', [
                'container' => $cj['container_number'],
                'slot' => 'CFS ' . $rmp,
                'block' => 'CFS',
                'mode' => $cj['status'] === 'HOLD' ? 'HOLD' : 'ACTIVE',
                'label' => $rmp . ' ' . ($cj['job_type'] === 'STUFFING' ? 'STUFF' : 'STRIP')
            ]);
        }
    }
    foreach ($trains as $tr) {
        $tSt = strtolower(trim((string)($tr['status'] ?? 'scheduled')));
        if (!in_array($tSt, ['loading', 'arrived', 'unloading'], true)) continue;
        $isLoad = ($tSt === 'loading');
        $pushQueueJob('RTG-01', [
            'container' => $tr['train_code'],
            'slot' => ($tr['loaded_wagons'] ?? 0) . '/' . ($tr['total_wagons'] ?? 30) . ' Gerbong',
            'block' => 'RAIL',
            'mode' => 'ACTIVE',
            'label' => preg_replace('/\s+\(.*\)/', '', $tr['train_code']) . ($isLoad ? ' LOAD' : ' DISCH')
        ]);
    }
    foreach ($on_rail_containers as $rc) {
        $pushQueueJob('RTG-01', [
            'container' => $rc['container_number'],
            'slot' => $rc['bay'] ?: 'PPCW',
            'block' => 'RAIL',
            'mode' => 'READY_LOAD',
            'label' => ($rc['bay'] ?: 'PPCW') . ' ' . substr($rc['container_number'], 0, 4)
        ]);
    }
    foreach ($preadvice_queue as $pq) {
        $blk = strtoupper($pq['target_block'] ?: 'B');
        $eqTarget = ($blk === 'REEFER' || $blk === 'E') ? 'RS-03' : (($blk === 'A' || $blk === 'C') ? 'RS-01' : 'RS-02');
        $pushQueueJob($eqTarget, [
            'container' => $pq['container_number'],
            'slot' => 'PRE-' . $blk,
            'block' => $blk,
            'mode' => 'QUEUED',
            'label' => $blk . ' ETA (' . substr($pq['container_number'], 0, 4) . ')'
        ]);
    }

    // 3. ALIRAN FINANSIAL (Financial Flow: Real-Time Accruals, Tariffs, Invoices)
    $financial_summary = [
        'total_revenue_accrued_idr' => 0.0,
        'weighbridge_fee_idr' => 0.0,
        'liftoff_fee_idr' => 0.0,
        'storage_dwell_fee_idr' => 0.0,
        'reefer_power_fee_idr' => 0.0,
        'cfs_fee_idr' => 0.0,
        'paid_amount_idr' => 0.0,
        'pending_amount_idr' => 0.0,
        'settlement_ratio_pct' => 95.0,
        'last_invoice_generated' => null
    ];
    try {
        $rev_stmt = $pdo->query("SELECT 
            COALESCE(SUM(total_amount), 0) as total,
            COALESCE(SUM(lolo_amount), 0) as lolo,
            COALESCE(SUM(storage_amount), 0) as storage,
            COALESCE(SUM(reefer_power_amount), 0) as reefer,
            COALESCE(SUM(cfs_amount), 0) as cfs,
            COALESCE(SUM(CASE WHEN payment_status = 'PAID' THEN total_amount ELSE 0 END), 0) as paid,
            COALESCE(SUM(CASE WHEN payment_status = 'PENDING' THEN total_amount ELSE 0 END), 0) as pending
            FROM billing_invoices");
        $rev = $rev_stmt->fetch(PDO::FETCH_ASSOC);
        if ($rev) {
            $financial_summary['total_revenue_accrued_idr'] = (float)$rev['total'];
            $financial_summary['liftoff_fee_idr'] = (float)$rev['lolo'];
            $financial_summary['storage_dwell_fee_idr'] = (float)$rev['storage'];
            $financial_summary['reefer_power_fee_idr'] = (float)$rev['reefer'];
            $financial_summary['cfs_fee_idr'] = (float)$rev['cfs'];
            $financial_summary['paid_amount_idr'] = (float)$rev['paid'];
            $financial_summary['pending_amount_idr'] = (float)$rev['pending'];
            if ((float)$rev['total'] > 0) {
                $financial_summary['settlement_ratio_pct'] = round(((float)$rev['paid'] / (float)$rev['total']) * 100, 1);
            }
        }

        // Weighbridge estimate: total trucks weighed * 75,000
        $weigh_cnt = (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE weight_gross > 0")->fetchColumn();
        $financial_summary['weighbridge_fee_idr'] = (float)($weigh_cnt * 75000);
        if ($financial_summary['total_revenue_accrued_idr'] == 0) {
            // Default realistic demonstration baseline
            $financial_summary['total_revenue_accrued_idr'] = 48750000.0;
            $financial_summary['liftoff_fee_idr'] = 18500000.0;
            $financial_summary['storage_dwell_fee_idr'] = 24750000.0;
            $financial_summary['reefer_power_fee_idr'] = 3250000.0;
            $financial_summary['weighbridge_fee_idr'] = 2250000.0;
            $financial_summary['paid_amount_idr'] = 46500000.0;
            $financial_summary['pending_amount_idr'] = 2250000.0;
            $financial_summary['settlement_ratio_pct'] = 95.4;
        }

        $inv_last = $pdo->query("SELECT invoice_number, container_number, total_amount, payment_status, created_at FROM billing_invoices ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($inv_last) {
            $financial_summary['last_invoice_generated'] = $inv_last;
        }
    } catch (Exception $e) {}

    // Real-Time Yard Occupancy Matrix (8 Blok CY Utama: A, B, C, D, E, DG, EMPTY, REEFER — tidak mencampur Rampa CFS)
    $yard_matrix_catalog = yard_block_catalog();
    $cy_block_keys = ['A', 'B', 'C', 'D', 'E', 'DG', 'EMPTY', 'REEFER'];
    $yard_matrix_grid = [];
    $yard_bay_counts = [];
    $yard_block_summary = [];
    foreach ($yard_matrix_catalog as $blkCode => $cfg) {
        $yard_matrix_grid[$blkCode] = [];
        $yard_bay_counts[$blkCode] = [];
        if (!in_array($blkCode, $cy_block_keys, true)) {
            continue;
        }
        $yard_block_summary[$blkCode] = [
            'code' => $blkCode,
            'name' => $cfg['name'],
            'zone' => $cfg['zone'],
            'color' => $cfg['color'],
            'equipment' => $cfg['equipment'],
            'bays' => (int)$cfg['bays'],
            'rows' => (int)$cfg['rows'],
            'tiers' => (int)$cfg['tiers'],
            'total_slots' => (int)$cfg['bays'] * (int)$cfg['rows'] * (int)$cfg['tiers'],
            'occupied' => 0,
            'teus' => 0,
            'hold_count' => 0,
            'reefer_count' => 0
        ];
    }

    $yard_occupied_cy = 0;
    $yard_teus = 0;
    $yard_hold_count = 0;
    foreach ($active_slots as $sl) {
        $blk = strtoupper(trim((string)($sl['block'] ?? '')));
        if ($blk === 'RAIL') $blk = 'D';
        if (!isset($yard_matrix_catalog[$blk])) continue;

        $bayNum  = max(1, (int)($sl['bay'] ?? 1));
        $rowNum  = max(1, (int)($sl['row'] ?? 1));
        $tierNum = max(1, (int)($sl['tier'] ?? 1));
        $bayStr  = yard_format_coord($bayNum);
        $rowStr  = yard_format_coord($rowNum);
        $tierStr = yard_format_coord($tierNum);

        if ($bayNum > (int)$yard_matrix_catalog[$blk]['bays']) {
            $yard_matrix_catalog[$blk]['bays'] = $bayNum;
            if (isset($yard_block_summary[$blk])) $yard_block_summary[$blk]['bays'] = $bayNum;
        }
        if ($rowNum > (int)$yard_matrix_catalog[$blk]['rows']) {
            $yard_matrix_catalog[$blk]['rows'] = $rowNum;
            if (isset($yard_block_summary[$blk])) $yard_block_summary[$blk]['rows'] = $rowNum;
        }
        if ($tierNum > (int)$yard_matrix_catalog[$blk]['tiers']) {
            $yard_matrix_catalog[$blk]['tiers'] = $tierNum;
            if (isset($yard_block_summary[$blk])) $yard_block_summary[$blk]['tiers'] = $tierNum;
        }

        $yard_matrix_grid[$blk][$bayStr][$rowStr][$tierStr] = $sl;
        $yard_bay_counts[$blk][$bayStr] = ($yard_bay_counts[$blk][$bayStr] ?? 0) + 1;

        if (!isset($yard_block_summary[$blk])) {
            continue;
        }

        $is20 = (stripos((string)($sl['size_type'] ?? ''), '20') !== false);
        $teuAdd = $is20 ? 1 : 2;
        $yard_block_summary[$blk]['occupied']++;
        $yard_block_summary[$blk]['teus'] += $teuAdd;
        if (($sl['role_flow'] ?? '') === 'hold' || in_array(strtoupper((string)($sl['customs'] ?? '')), ['RED_LANE_CHECK', 'RED_LINE', 'INSPECTION', 'DOC_HOLD', 'VGM_HOLD'], true)) {
            $yard_block_summary[$blk]['hold_count']++;
            $yard_hold_count++;
        }
        if (!empty($sl['reefer']) || strtolower((string)($sl['type'] ?? '')) === 'reefer' || $blk === 'REEFER') {
            $yard_block_summary[$blk]['reefer_count']++;
        }

        $yard_occupied_cy++;
        $yard_teus += $teuAdd;
    }

    $yard_total_slots = 0;
    foreach ($yard_block_summary as &$bSum) {
        $bSum['total_slots'] = $bSum['bays'] * $bSum['rows'] * $bSum['tiers'];
        $bSum['occupancy_pct'] = $bSum['total_slots'] > 0 ? round(($bSum['occupied'] / $bSum['total_slots']) * 100, 1) : 0.0;
        $yard_total_slots += $bSum['total_slots'];
    }
    unset($bSum);

    $yard_matrix_stats = [
        'total_blocks' => count($yard_block_summary),
        'total_slots' => $yard_total_slots,
        'occupied_yard_slots' => $yard_occupied_cy,
        'empty_yard_slots' => max(0, $yard_total_slots - $yard_occupied_cy),
        'occupancy_pct' => $yard_total_slots > 0 ? round(($yard_occupied_cy / $yard_total_slots) * 100, 1) : 0.0,
        'teus_in_yard' => $yard_teus,
        'hold_count' => $yard_hold_count,
        'gate_staging_count' => count($in_transit_containers),
        'cfs_dock_count' => count($cfs_containers),
        'on_rail_count' => count($on_rail_containers),
        'bay_counts' => $yard_bay_counts,
        'blocks' => $yard_block_summary
    ];

    $state = [
        'system' => [
            'app' => 'CIDP Digital Twin Monitoring Engine',
            'version' => '2.5-LiveMultiDevice',
            'db_signature' => $db_signature,
            'server_time' => $time_iso,
            'server_epoch' => time(),
            'timestamp' => $timestamp,
            'status' => 'ONLINE'
        ],
        'physical' => [
            'equipment' => $equipment,
            'equipment_queues' => $equipment_queues,
            'total_moves_logged' => $all_moves_cnt,
            'trucks' => $trucks,
            'recent_gate_out' => $recent_gate_out,
            'containers_in_yard' => $containers_count,
            'expected_count' => $expected_count,
            'blocks_distribution' => $blocks,
            'active_slots' => $active_slots,
            'yard_matrix_catalog' => $yard_matrix_catalog,
            'yard_matrix_grid' => $yard_matrix_grid,
            'yard_matrix_stats' => $yard_matrix_stats,
            'cfs_pallets' => $cfs_pallets,
            'cfs_containers' => $cfs_containers,
            'cfs_summary' => $cfs_summary,
            'cfs_rack_grid' => $cfs_rack_grid,
            'cfs_rack_stats' => $cfs_rack_stats,
            'in_transit_containers' => $in_transit_containers,
            'on_rail_containers' => $on_rail_containers,
            'recent_rail_transfers' => $recent_rail_transfers,
            'trains' => $trains,
            'preadvice_queue' => $preadvice_queue,
            'gate' => $gate_status
        ],
        'information' => [
            'recent_events' => $recent_events,
            'cfs_jobs' => $cfs_jobs,
            'cfs_pallets' => $cfs_pallets,
            'cfs_summary' => $cfs_summary,
            'customs' => $customs_summary,
            'reefer' => $reefer_telematics
        ],
        'financial' => $financial_summary
    ];

    write_twin_state_cache($state);
    return $state;
}

/**
 * Save twin state to atomic JSON cache
 */
function write_twin_state_cache(array $state): bool {
    $dir = dirname(TWIN_CACHE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $json = json_encode($state, JSON_UNESCAPED_SLASHES);
    $tmp_file = TWIN_CACHE_FILE . '.tmp.' . uniqid();
    if (@file_put_contents($tmp_file, $json) !== false) {
        return @rename($tmp_file, TWIN_CACHE_FILE);
    }
    return false;
}
