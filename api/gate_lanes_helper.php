<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Single Source of Truth (SSoT): Multi-Lane Gate Plaza Configuration & Helpers
 * Architecture: 6 Gate-In (IN-01..IN-06) + 4 Gate-Out (OUT-01..OUT-04) = 10 Automated Lanes
 * File: api/gate_lanes_helper.php
 */

/**
 * Authoritative 10-lane catalog for the CIDP Main Gate Complex.
 * Coordinates map directly into the Digital Twin 3D space (via svgTo3D).
 *
 * @return array<string, array<string, mixed>>
 */
function cidp_gate_lane_catalog(): array {
    static $catalog = null;
    if ($catalog !== null) {
        return $catalog;
    }

    $specs = [
        ['IN-01', 'IN', 1, 'Gate-In 01 (Heavy VGM #1)',         'IN-01 Heavy',     'heavy_vgm',         true,  ['ANPR', 'OCR_ISO6346', 'WEIGHBRIDGE_80T', 'RFID_UHF'], 658, -58],
        ['IN-02', 'IN', 2, 'Gate-In 02 (Heavy VGM #2)',         'IN-02 Heavy',     'heavy_vgm',         true,  ['ANPR', 'OCR_ISO6346', 'WEIGHBRIDGE_80T', 'RFID_UHF'], 692, -58],
        ['IN-03', 'IN', 3, 'Gate-In 03 (Heavy VGM #3)',         'IN-03 Heavy',     'heavy_vgm',         true,  ['ANPR', 'OCR_ISO6346', 'WEIGHBRIDGE_80T', 'RFID_UHF'], 725, -58],
        ['IN-04', 'IN', 4, 'Gate-In 04 (Express Auto-Gate #1)', 'IN-04 Express',   'express',           false, ['ANPR', 'OCR_ISO6346', 'RFID_UHF'],                    759, -58],
        ['IN-05', 'IN', 5, 'Gate-In 05 (Express / Empty #2)',   'IN-05 Empty',     'empty_express',     false, ['ANPR', 'OCR_ISO6346', 'RFID_UHF'],                    792, -58],
        ['IN-06', 'IN', 6, 'Gate-In 06 (Reefer / DG / Red-Lane)', 'IN-06 Reefer/DG', 'reefer_dg',       true,  ['ANPR', 'OCR_ISO6346', 'WEIGHBRIDGE_80T', 'THERMAL'],  826, -58],
        ['OUT-01', 'OUT', 1, 'Gate-Out 01 (SPPB & Billing #1)', 'OUT-01 SPPB',     'outbound_sppb',     false, ['ANPR', 'OCR_ISO6346', 'E_SEAL_JT701'],                893, -58],
        ['OUT-02', 'OUT', 2, 'Gate-Out 02 (SPPB & Billing #2)', 'OUT-02 SPPB',     'outbound_sppb',     false, ['ANPR', 'OCR_ISO6346', 'E_SEAL_JT701'],                926, -58],
        ['OUT-03', 'OUT', 3, 'Gate-Out 03 (Empty / Chassis)',   'OUT-03 Chassis',  'outbound_empty',    false, ['ANPR', 'RFID_UHF'],                                   960, -58],
        ['OUT-04', 'OUT', 4, 'Gate-Out 04 (Reefer / Priority)', 'OUT-04 Reefer',   'outbound_priority', false, ['ANPR', 'OCR_ISO6346', 'E_SEAL_JT701', 'THERMAL'],     994, -58],
    ];

    $catalog = [];
    foreach ($specs as [$code, $dir, $num, $name, $short, $role, $wb, $sensors, $svgX, $svgY]) {
        $catalog[$code] = [
            'code'            => $code,
            'direction'       => $dir,
            'lane_num'        => $num,
            'name'            => $name,
            'short_name'      => $short,
            'role'            => $role,
            'has_weighbridge' => $wb,
            'sensors'         => $sensors,
            'svg_x'           => $svgX,
            'svg_y'           => $svgY,
        ];
    }
    return $catalog;
}

/**
 * Idempotently ensures multi-lane tracking columns exist on trucks table.
 */
function cidp_ensure_gate_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM trucks")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('gate_lane', $cols, true)) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN gate_lane VARCHAR(20) NULL DEFAULT NULL AFTER status");
        }
        if (!in_array('gate_out_lane', $cols, true)) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN gate_out_lane VARCHAR(20) NULL DEFAULT NULL AFTER gate_lane");
        }
        if (!in_array('gate_out_approved', $cols, true)) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN gate_out_approved TINYINT(1) NOT NULL DEFAULT 0 AFTER gate_out_lane");
        }
        if (!in_array('gate_out_approved_by', $cols, true)) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN gate_out_approved_by VARCHAR(100) NULL DEFAULT NULL AFTER gate_out_approved");
        }
        if (!in_array('gate_out_approved_at', $cols, true)) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN gate_out_approved_at DATETIME NULL DEFAULT NULL AFTER gate_out_approved_by");
        }
    } catch (Exception $e) {
        // Silently degrade if DB lacks ALTER privileges; runtime still uses catalog mapping
    }
}

/**
 * Normalizes any lane identifier or legacy alias into a valid IN-01..06 or OUT-01..04 code.
 */
function cidp_normalize_gate_lane(?string $raw, string $direction = 'IN'): string {
    $dir = strtoupper($direction) === 'OUT' ? 'OUT' : 'IN';
    $catalog = cidp_gate_lane_catalog();
    $clean = strtoupper(trim((string)$raw));

    if ($clean !== '' && isset($catalog[$clean]) && $catalog[$clean]['direction'] === $dir) {
        return $clean;
    }

    // Legacy / descriptive alias matching
    if ($clean !== '') {
        if (preg_match('/\b(IN|OUT)[-\s_]?0?([1-6])\b/', $clean, $m)) {
            $cand = $m[1] . '-0' . $m[2];
            if (isset($catalog[$cand]) && $catalog[$cand]['direction'] === $dir) {
                return $cand;
            }
        }
        if ($dir === 'IN') {
            if (strpos($clean, 'REEFER') !== false || strpos($clean, 'DG') !== false || strpos($clean, 'QUARANT') !== false) {
                return 'IN-06';
            }
            if (strpos($clean, 'FAST') !== false || strpos($clean, 'EXPRESS') !== false || strpos($clean, 'EMPTY') !== false) {
                return (strpos($clean, '#2') !== false || preg_match('/\b5\b/', $clean)) ? 'IN-05' : 'IN-04';
            }
            if (preg_match('/(?:LANE|GATE)[-\s_]*0?([1-6])\b/', $clean, $m)) {
                $cand = 'IN-0' . $m[1];
                if (isset($catalog[$cand])) {
                    return $cand;
                }
            }
        } else {
            if (strpos($clean, 'REEFER') !== false || strpos($clean, 'PRIOR') !== false) {
                return 'OUT-04';
            }
            if (strpos($clean, 'EMPTY') !== false || strpos($clean, 'CHASSIS') !== false) {
                return 'OUT-03';
            }
            if (preg_match('/(?:LANE|GATE)[-\s_]*0?([1-4])\b/', $clean, $m)) {
                $cand = 'OUT-0' . $m[1];
                if (isset($catalog[$cand])) {
                    return $cand;
                }
            }
        }
    }

    return $dir === 'OUT' ? 'OUT-01' : 'IN-01';
}

/**
 * Selects an explicit lane or assigns the best operational lane based on cargo, mission, and live lane load.
 */
function cidp_pick_gate_lane(PDO $pdo, string $direction = 'IN', array $ctx = []): string {
    $dir = strtoupper($direction) === 'OUT' ? 'OUT' : 'IN';
    $explicit = strtoupper(trim((string)($ctx['lane'] ?? $ctx['gate_lane'] ?? $ctx['lane_id'] ?? '')));
    if ($explicit !== '' && $explicit !== 'AUTO') {
        $norm = cidp_normalize_gate_lane($explicit, $dir);
        $catalog = cidp_gate_lane_catalog();
        if (isset($catalog[$norm]) && $catalog[$norm]['direction'] === $dir) {
            return $norm;
        }
    }

    $cargo = strtolower(trim((string)($ctx['cargo_type'] ?? '')));
    $block = strtoupper(trim((string)($ctx['block'] ?? $ctx['target_block'] ?? '')));
    $job   = strtolower(trim((string)($ctx['job_type'] ?? 'drop_off')));

    // Hitung beban lajur aktif (at_gate / in_yard / loading) + riwayat terbaru agar truk menyebar merata ke IN-01..06 & OUT-01..04
    $load = [];
    $lastUsed = '';
    try {
        if ($dir === 'IN') {
            $stmt = $pdo->query("SELECT gate_lane FROM trucks WHERE status IN ('at_gate','in_yard','loading') AND gate_lane IS NOT NULL ORDER BY id DESC LIMIT 24");
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $idx => $bLane) {
                $n = cidp_normalize_gate_lane((string)$bLane, 'IN');
                if ($idx === 0) $lastUsed = $n;
                $load[$n] = ($load[$n] ?? 0) + 1;
            }
        } else {
            $stmt = $pdo->query("SELECT gate_out_lane FROM trucks WHERE (status = 'at_gate' OR (status = 'gate_out' AND gate_out_time >= DATE_SUB(NOW(), INTERVAL 3 MINUTE))) AND gate_out_lane IS NOT NULL ORDER BY id DESC LIMIT 16");
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $idx => $bLane) {
                $n = cidp_normalize_gate_lane((string)$bLane, 'OUT');
                if ($idx === 0) $lastUsed = $n;
                $load[$n] = ($load[$n] ?? 0) + 1;
            }
        }
    } catch (Exception $e) {}

    $pickLeastLoaded = static function (array $candidates) use ($load, $lastUsed): string {
        $best = $candidates[0];
        $bestScore = PHP_INT_MAX;
        foreach ($candidates as $cand) {
            $score = (($load[$cand] ?? 0) * 10) + ($cand === $lastUsed ? 3 : 0);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $cand;
            }
        }
        return $best;
    };

    if ($dir === 'IN') {
        if ($cargo === 'reefer' || $cargo === 'dg' || in_array($block, ['REEFER', 'R', 'E', 'DG'], true)) {
            return $pickLeastLoaded(['IN-06', 'IN-05', 'IN-04', 'IN-03']);
        }
        if ($cargo === 'lcl' || $block === 'CFS') {
            return $pickLeastLoaded(['IN-02', 'IN-03', 'IN-01', 'IN-04', 'IN-05']);
        }
        $candidates = ($job === 'pick_up' || $cargo === 'empty' || $block === 'EMPTY')
            ? ['IN-04', 'IN-05', 'IN-03', 'IN-02', 'IN-01', 'IN-06']
            : ['IN-01', 'IN-02', 'IN-03', 'IN-04', 'IN-05', 'IN-06'];
        return $pickLeastLoaded($candidates);
    }

    // Outbound lane selection (terdistribusi otomatis ke OUT-01..04)
    if ($cargo === 'reefer' || $cargo === 'dg' || in_array($block, ['REEFER', 'R', 'E', 'DG'], true)) {
        return $pickLeastLoaded(['OUT-04', 'OUT-01', 'OUT-02', 'OUT-03']);
    }
    if ($job === 'drop_off' && !empty($ctx['empty_chassis_out'])) {
        return $pickLeastLoaded(['OUT-03', 'OUT-04', 'OUT-01', 'OUT-02']);
    }
    $outCandidates = ($job === 'pick_up') ? ['OUT-01', 'OUT-02', 'OUT-04', 'OUT-03'] : ['OUT-03', 'OUT-04', 'OUT-02', 'OUT-01'];
    return $pickLeastLoaded($outCandidates);
}

/**
 * Builds the full 10-lane Gate Complex telemetry structure (6 IN + 4 OUT) for twin state & gate UI.
 *
 * @param array<int, array<string, mixed>> $trucks
 * @param array<int, array<string, mixed>> $recent_events
 * @return array<string, mixed>
 */
function cidp_build_gate_twin_state(PDO $pdo, array $trucks, array $recent_events, float $now_ts): array {
    $catalog = cidp_gate_lane_catalog();
    $lanes = [];
    foreach ($catalog as $code => $meta) {
        $lanes[$code] = array_merge($meta, [
            'barrier'          => 'CLOSED',
            'status'           => 'STANDBY',
            'truck_plate'      => null,
            'container_number' => null,
            'weight_kg'        => 0.0,
            'ocr_confidence'   => null,
            'last_event_at'    => null,
        ]);
    }

    $activeInLanes = [];
    $activeOutLanes = [];
    $primaryPlate = null;
    $primaryContainer = null;
    $primaryWeight = 0.0;

    // 1. Bind active trucks at_gate into their designated IN or OUT holding lane
    $atGateFallbackIdx = 0;
    $inCodes = ['IN-01', 'IN-02', 'IN-03', 'IN-04', 'IN-05', 'IN-06'];
    $outCodes = ['OUT-01', 'OUT-02', 'OUT-03', 'OUT-04'];
    foreach ($trucks as $trk) {
        if (($trk['status'] ?? '') !== 'at_gate') {
            continue;
        }
        $destTxt = (string)($trk['destination'] ?? '');
        $outRaw  = trim((string)($trk['assigned_out_lane'] ?? $trk['gate_out_lane'] ?? ''));
        $isWaitOut = !empty($trk['is_waiting_gate_out'])
            || stripos($destTxt, 'Gate-Out') !== false
            || stripos($destTxt, 'Siap Out') !== false
            || stripos($destTxt, 'Selesai') !== false
            || $outRaw !== '';

        $wKg = (float)($trk['weight_gross'] ?? 0);
        if ($isWaitOut) {
            if ($outRaw === '') {
                $jobT = strtolower((string)($trk['job_type'] ?? 'drop_off'));
                $outRaw = ($jobT === 'drop_off' && empty($trk['container_number']))
                    ? 'OUT-03'
                    : (stripos($destTxt, 'LCL') !== false ? 'OUT-02' : 'OUT-01');
            }
            $outLane = cidp_normalize_gate_lane($outRaw, 'OUT');
            if ($lanes[$outLane]['truck_plate'] !== null) {
                foreach ($outCodes as $altOut) {
                    if ($lanes[$altOut]['truck_plate'] === null) {
                        $outLane = $altOut;
                        break;
                    }
                }
            }
            // Outbound holding bay: keep barrier CLOSED until Trigger Gate-Out (GATE_OUT) fires
            $lanes[$outLane]['barrier']          = 'CLOSED';
            $lanes[$outLane]['status']           = 'WAITING';
            $lanes[$outLane]['truck_plate']      = $trk['license_plate'] ?? null;
            $lanes[$outLane]['container_number'] = $trk['container_number'] ?? null;
            $lanes[$outLane]['weight_kg']        = $wKg > 0 ? $wKg : 12000.0;
            $lanes[$outLane]['ocr_confidence']   = 'READY OUT';
            $lanes[$outLane]['last_event_at']    = $trk['gate_in_time'] ?? date('Y-m-d H:i:s');
            continue;
        }

        $rawLane = $trk['gate_lane'] ?? '';
        $laneCode = $rawLane !== ''
            ? cidp_normalize_gate_lane($rawLane, 'IN')
            : $inCodes[$atGateFallbackIdx % count($inCodes)];
        $atGateFallbackIdx++;

        if ($lanes[$laneCode]['truck_plate'] !== null) {
            foreach ($inCodes as $alt) {
                if ($lanes[$alt]['truck_plate'] === null) {
                    $laneCode = $alt;
                    break;
                }
            }
        }

        $inWKg = $wKg > 0 ? $wKg : 34850.0;
        $lanes[$laneCode]['barrier']          = 'OPEN';
        $lanes[$laneCode]['status']           = 'ACTIVE';
        $lanes[$laneCode]['truck_plate']      = $trk['license_plate'] ?? null;
        $lanes[$laneCode]['container_number'] = $trk['container_number'] ?? null;
        $lanes[$laneCode]['weight_kg']        = $inWKg;
        $lanes[$laneCode]['ocr_confidence']   = '99.4%';
        $lanes[$laneCode]['last_event_at']    = $trk['gate_in_time'] ?? date('Y-m-d H:i:s');
        $activeInLanes[$laneCode] = true;

        if ($primaryPlate === null) {
            $primaryPlate     = $trk['license_plate'] ?? null;
            $primaryContainer = $trk['container_number'] ?? null;
            $primaryWeight    = $inWKg;
        }
    }

    // 2. Bind recent gate events (<= 18s) to open individual IN/OUT lane barriers
    foreach ($recent_events as $ev) {
        $evType = strtoupper((string)($ev['event_type'] ?? ''));
        if (isset($ev['age_sec']) && is_numeric($ev['age_sec'])) {
            $ageSec = (int)$ev['age_sec'];
            $isFresh = ($ageSec >= -5 && $ageSec <= 18);
        } else {
            $evTs = strtotime($ev['created_at'] ?? 'now');
            $isFresh = ($now_ts - $evTs) <= 18;
        }
        if (!$isFresh) {
            continue;
        }

        $eqRaw = (string)($ev['equipment_id'] ?? '');
        if (in_array($evType, ['GATE_OUT', 'AI_GATE_OUT'], true)) {
            $outLane = cidp_normalize_gate_lane($eqRaw, 'OUT');
            $lanes[$outLane]['barrier']          = 'OPEN';
            $lanes[$outLane]['status']           = 'ACTIVE';
            $lanes[$outLane]['container_number'] = $ev['container_number'] ?? $lanes[$outLane]['container_number'];
            $lanes[$outLane]['ocr_confidence']   = '99.7%';
            $lanes[$outLane]['last_event_at']    = $ev['created_at'] ?? null;
            $activeOutLanes[$outLane] = true;
        } elseif (in_array($evType, ['GATE_IN', 'GATE_IN_ANPR', 'AI_GATE_IN', 'ANPR_CAPTURE', 'OCR_CAPTURE', 'WEIGHBRIDGE_VGM'], true)) {
            $inLane = cidp_normalize_gate_lane($eqRaw, 'IN');
            if ($lanes[$inLane]['barrier'] !== 'OPEN') {
                $lanes[$inLane]['barrier']          = 'OPEN';
                $lanes[$inLane]['status']           = 'PROCESSING';
                $lanes[$inLane]['container_number'] = $ev['container_number'] ?? $lanes[$inLane]['container_number'];
                $lanes[$inLane]['ocr_confidence']   = '99.5%';
                $lanes[$inLane]['last_event_at']    = $ev['created_at'] ?? null;
                $activeInLanes[$inLane] = true;
            }
        }
    }

    $inList  = array_keys($activeInLanes);
    $outList = array_keys($activeOutLanes);

    return [
        'config' => [
            'inbound_lanes'     => 6,
            'outbound_lanes'    => 4,
            'total_lanes'       => 10,
            'corridor_distance_m' => 87,
        ],
        // Legacy compatibility top-level summary fields
        'inbound_barrier'       => count($inList) > 0 ? 'OPEN' : 'CLOSED',
        'outbound_barrier'      => count($outList) > 0 ? 'OPEN' : 'CLOSED',
        'weighbridge_active_kg' => $primaryWeight,
        'weighbridge_truck'     => $primaryPlate,
        'current_ocr_plate'     => $primaryPlate,
        'current_ocr_container' => $primaryContainer,
        'last_anpr_scan'        => !empty($recent_events) ? ($recent_events[0]['created_at'] ?? null) : null,
        // Multi-lane 6-IN / 4-OUT live maps
        'active_inbound_lanes'  => $inList,
        'active_outbound_lanes' => $outList,
        'lanes'                 => $lanes,
    ];
}
