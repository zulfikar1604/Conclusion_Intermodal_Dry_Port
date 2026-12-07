<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Autonomous AI Agent Orchestrator Engine (Minggu 9: Sense -> Plan -> Act [Tool Use] -> Audit Trail)
 *
 * Hybrid Brain:
 *  - Mode 1 (External LLM Function Calling): Gemini / OpenAI / Groq / Local Ollama via PHP cURL
 *  - Mode 2 (Offline Local Brain Fallback): Deterministic Indonesian/English NLP + Multi-Intent Planner
 *
 * Safety & Governance:
 *  - Strict whitelisted tool catalog (12 domain tools across TMS, YMS, WMS, Customs, Billing, DLQ)
 *  - Guardrail policies ('balanced', 'autonomous', 'strict_hitl') with Human-in-the-Loop (HITL) approval queue
 *  - Full BEFORE/AFTER state diff & execution latency audit trail in `ai_agent_logs`
 *
 * File: api/ai_agent_helper.php
 */

require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/gate_lanes_helper.php';
require_once __DIR__ . '/twin_state_helper.php';
require_once __DIR__ . '/oauth_helper.php';

// =============================================================================
// 1. SCHEMA & CONFIGURATION
// =============================================================================

function ensure_ai_agent_schema(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ensure_integration_schema($pdo);
    cidp_ensure_gate_schema($pdo);

    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_agent_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        run_id VARCHAR(40) NOT NULL UNIQUE,
        session_key VARCHAR(48) NOT NULL DEFAULT 'default',
        prompt_text TEXT NOT NULL,
        brain_mode VARCHAR(30) NOT NULL DEFAULT 'offline_local',
        guardrail_mode VARCHAR(20) NOT NULL DEFAULT 'balanced',
        status ENUM('AUTO_EXECUTED','HITL_PENDING','HITL_APPROVED','HITL_REJECTED','INFO_ONLY','GUARDRAIL_BLOCKED','FAILED') NOT NULL DEFAULT 'AUTO_EXECUTED',
        summary_text TEXT NULL,
        sense_json MEDIUMTEXT NULL,
        plan_json MEDIUMTEXT NULL,
        tool_calls_json MEDIUMTEXT NULL,
        result_json MEDIUMTEXT NULL,
        before_after_json MEDIUMTEXT NULL,
        latency_ms INT NOT NULL DEFAULT 0,
        operator_name VARCHAR(100) NULL DEFAULT 'Control Tower',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME NULL,
        INDEX idx_ai_status_created (status, created_at),
        INDEX idx_ai_session_created (session_key, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_agent_config (
        id TINYINT PRIMARY KEY,
        provider ENUM('offline_local','gemini','openai','ollama') NOT NULL DEFAULT 'offline_local',
        model_name VARCHAR(80) NOT NULL DEFAULT 'gemini-3-flash-preview',
        endpoint_url VARCHAR(255) NOT NULL DEFAULT '',
        api_key VARCHAR(255) NOT NULL DEFAULT '',
        guardrail_policy ENUM('balanced','autonomous','strict_hitl') NOT NULL DEFAULT 'balanced',
        auto_billing_limit_idr DECIMAL(14,2) NOT NULL DEFAULT 5000000.00,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("INSERT IGNORE INTO ai_agent_config (id, provider, model_name, endpoint_url, api_key, guardrail_policy, auto_billing_limit_idr)
        VALUES (1, 'offline_local', 'gemini-3-flash-preview', '', '', 'balanced', 5000000.00)");

    try {
        $colDef = $pdo->query("SHOW COLUMNS FROM ai_agent_logs LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($colDef && !str_contains((string)($colDef['Type'] ?? ''), 'GUARDRAIL_BLOCKED')) {
            $pdo->exec("ALTER TABLE ai_agent_logs MODIFY COLUMN status ENUM('AUTO_EXECUTED','HITL_PENDING','HITL_APPROVED','HITL_REJECTED','INFO_ONLY','GUARDRAIL_BLOCKED','FAILED') NOT NULL DEFAULT 'AUTO_EXECUTED'");
        }
        $sessCol = $pdo->query("SHOW COLUMNS FROM ai_agent_logs LIKE 'session_key'")->fetch(PDO::FETCH_ASSOC);
        if (!$sessCol) {
            $pdo->exec("ALTER TABLE ai_agent_logs ADD COLUMN session_key VARCHAR(48) NOT NULL DEFAULT 'default' AFTER run_id");
        }
    } catch (Throwable $e) {
        // Degrade safely if ALTER privilege is restricted
    }
}

function ai_agent_get_config(PDO $pdo, bool $maskKey = false): array {
    ensure_ai_agent_schema($pdo);
    $row = $pdo->query("SELECT * FROM ai_agent_config WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $row = [
            'id' => 1,
            'provider' => 'offline_local',
            'model_name' => 'gemini-2.5-flash',
            'endpoint_url' => '',
            'api_key' => '',
            'guardrail_policy' => 'balanced',
            'auto_billing_limit_idr' => 5000000.00,
        ];
    }
    $hasKey = trim((string)($row['api_key'] ?? '')) !== '';
    $cfg = [
        'provider' => (string)$row['provider'],
        'model_name' => (string)$row['model_name'],
        'endpoint_url' => (string)($row['endpoint_url'] ?? ''),
        'api_key' => $maskKey ? ($hasKey ? str_repeat('*', 8) . substr((string)$row['api_key'], -4) : '') : (string)($row['api_key'] ?? ''),
        'has_api_key' => $hasKey,
        'guardrail_policy' => (string)$row['guardrail_policy'],
        'auto_billing_limit_idr' => (float)$row['auto_billing_limit_idr'],
        'updated_at' => $row['updated_at'] ?? null,
    ];
    return $cfg;
}

function ai_agent_save_config(PDO $pdo, array $in): array {
    ensure_ai_agent_schema($pdo);
    $cur = ai_agent_get_config($pdo, false);

    $allowedProviders = ['offline_local', 'gemini', 'openai', 'ollama'];
    $allowedPolicies = ['balanced', 'autonomous', 'strict_hitl'];

    $provider = isset($in['provider']) && in_array($in['provider'], $allowedProviders, true)
        ? $in['provider'] : $cur['provider'];
    $policy = isset($in['guardrail_policy']) && in_array($in['guardrail_policy'], $allowedPolicies, true)
        ? $in['guardrail_policy'] : $cur['guardrail_policy'];
    $model = isset($in['model_name']) && trim((string)$in['model_name']) !== ''
        ? substr(trim((string)$in['model_name']), 0, 80) : $cur['model_name'];
    $endpoint = isset($in['endpoint_url'])
        ? substr(trim((string)$in['endpoint_url']), 0, 255) : $cur['endpoint_url'];
    $limit = isset($in['auto_billing_limit_idr'])
        ? max(0.0, (float)$in['auto_billing_limit_idr']) : (float)$cur['auto_billing_limit_idr'];

    $rawKey = isset($in['api_key']) ? trim((string)$in['api_key']) : null;
    if ($rawKey === null || str_starts_with($rawKey, '********')) {
        $apiKey = $cur['api_key'];
    } elseif (!empty($in['clear_api_key'])) {
        $apiKey = '';
    } else {
        $apiKey = substr($rawKey, 0, 255);
    }

    $st = $pdo->prepare("UPDATE ai_agent_config
        SET provider = ?, model_name = ?, endpoint_url = ?, api_key = ?, guardrail_policy = ?, auto_billing_limit_idr = ?
        WHERE id = 1");
    $st->execute([$provider, $model, $endpoint, $apiKey, $policy, $limit]);

    return ai_agent_get_config($pdo, true);
}

function ai_agent_generate_iso6346(string $owner = 'CIDU'): string {
    $pfx = preg_replace('/[^A-Z]/', '', strtoupper($owner));
    if (strlen($pfx) < 4) {
        $pfx = str_pad($pfx, 3, 'C') . 'U';
    } else {
        $pfx = substr($pfx, 0, 3) . 'U';
    }
    $serial = str_pad((string)mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
    $stem = $pfx . $serial;
    for ($d = 0; $d <= 9; $d++) {
        $cand = $stem . $d;
        if (iso6346_valid($cand)) {
            return $cand;
        }
    }
    return $stem . '0';
}

function ai_agent_normalize_customs(string $raw): string {
    $u = strtoupper(trim($raw));
    $map = [
        'SPPB' => 'SPPB_CLEARED',
        'SPPB_CLEARED' => 'SPPB_CLEARED',
        'CLEARED' => 'SPPB_CLEARED',
        'RELEASE' => 'SPPB_CLEARED',
        'XRAY_PASS' => 'SPPB_CLEARED',
        'RED_LANE' => 'RED_LANE_CHECK',
        'RED_LANE_CHECK' => 'RED_LANE_CHECK',
        'JALUR_MERAH' => 'RED_LANE_CHECK',
        'HOLD' => 'DOC_HOLD',
        'DOC_HOLD' => 'DOC_HOLD',
        'SEAL_MISMATCH' => 'DOC_HOLD',
        'QUARANTINE' => 'DOC_HOLD',
        'AWAITING' => 'AWAITING_CLEARANCE',
        'AWAITING_CLEARANCE' => 'AWAITING_CLEARANCE',
        'PLP' => 'PLP_TRANSIT',
        'PLP_TRANSIT' => 'PLP_TRANSIT',
    ];
    return $map[$u] ?? 'SPPB_CLEARED';
}

// =============================================================================
// 2. SENSE ENGINE (LIVE MULTI-SENSOR & DATABASE TELEMETRY)
// =============================================================================

function ai_agent_sense_snapshot(PDO $pdo): array {
    ensure_ai_agent_schema($pdo);
    $th = cidp_get_thresholds($pdo);
    $freeDwell = max(1, (int)($th['free_dwell_days'] ?? 3));
    $maxDev = (float)($th['reefer_max_deviation_c'] ?? 2.0);
    $decisions = cidp_build_decision_report($pdo);

    // Container breakdown
    $cStats = [];
    foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM containers GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cStats[$r['status']] = (int)$r['cnt'];
    }
    $cBlocks = [];
    foreach ($pdo->query("SELECT COALESCE(block,'UNASSIGNED') AS blk, COUNT(*) AS cnt FROM containers WHERE status = 'in_yard' GROUP BY block ORDER BY blk")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cBlocks[$r['blk']] = (int)$r['cnt'];
    }

    $unslotted = $pdo->query("SELECT container_number, size_type, cargo_type, status, customs_status, gross_weight_kg
        FROM containers
        WHERE status IN ('in_transit','on_rail') OR (status = 'in_yard' AND (block IS NULL OR block = '' OR bay IS NULL))
        ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);

    $overstay = $pdo->query("SELECT container_number, owner_company, block, bay, `row`, tier,
            TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) AS dwell_days
        FROM containers
        WHERE status = 'in_yard'
          AND TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) > {$freeDwell}
        ORDER BY dwell_days DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);

    // Reefer latest per container
    $reefers = $pdo->query("SELECT rt.container_number, rt.socket_id, rt.set_temp_c, rt.supply_temp_c, rt.power_kw, rt.status, rt.created_at
        FROM reefer_telemetry rt
        INNER JOIN (SELECT container_number, MAX(id) AS max_id FROM reefer_telemetry GROUP BY container_number) latest
          ON rt.id = latest.max_id
        ORDER BY (rt.status = 'ALARM') DESC, rt.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $reeferAlarms = [];
    foreach ($reefers as $rf) {
        $dev = abs((float)$rf['supply_temp_c'] - (float)$rf['set_temp_c']);
        if ($rf['status'] === 'ALARM' || $dev > $maxDev) {
            $rf['deviation_c'] = round($dev, 2);
            $reeferAlarms[] = $rf;
        }
    }

    // Trucks & Gate lanes
    $tStats = [];
    foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM trucks GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tStats[$r['status']] = (int)$r['cnt'];
    }
    $activeTrucks = $pdo->query("SELECT license_plate, container_number, job_type, status, gate_lane, gate_out_lane, target_block, weight_gross
        FROM trucks WHERE status IN ('scheduled','queuing','at_gate','in_yard','loading') ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);

    // Trains
    $trains = $pdo->query("SELECT id, train_code, origin, destination, total_wagons, loaded_wagons, status, arrival_time, departure_time
        FROM trains ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Customs holds
    $customsHolds = $pdo->query("SELECT container_number, owner_company, cargo_type, customs_status, status, block, bay, `row`, tier
        FROM containers
        WHERE status NOT IN ('gate_out') AND customs_status IN ('RED_LANE_CHECK','DOC_HOLD','AWAITING_CLEARANCE','PLP_TRANSIT')
        ORDER BY (customs_status IN ('RED_LANE_CHECK','DOC_HOLD')) DESC, id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);

    // CFS warehouse (5 Pintu Rampa D1–D5 & Lantai Staging LCL tanpa layout rak)
    $cfsJobs = $pdo->query("SELECT status, COUNT(*) AS cnt FROM cfs_jobs GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    $cfsPallets = $pdo->query("SELECT status, COUNT(*) AS cnt FROM cfs_pallets GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    $cfsRampsActive = (int)$pdo->query("SELECT COUNT(DISTINCT dock_ramp) FROM cfs_jobs WHERE status <> 'COMPLETED' AND dock_ramp IS NOT NULL AND dock_ramp <> ''")->fetchColumn();
    $cfsReadyCargo  = (int)$pdo->query("SELECT COUNT(*) FROM cfs_pallets WHERE status <> 'DISPATCHED'")->fetchColumn();
    $racksFree = (int)$pdo->query("SELECT COUNT(*) FROM master_lokasi WHERE LOWER(status) = 'kosong'")->fetchColumn();
    $racksTotal = (int)$pdo->query("SELECT COUNT(*) FROM master_lokasi")->fetchColumn();

    // Billing
    $billUnpaidRow = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS total_idr
        FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE')")->fetch(PDO::FETCH_ASSOC);
    $billPaidTotal = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices WHERE payment_status = 'PAID'")->fetchColumn();

    // DLQ & Pre-Advice anomalies
    $dlqOpen = $pdo->query("SELECT id, event_type, anomaly_code, pre_gate_code, container_number, truck_plate, reason, status, created_at
        FROM integration_dlq WHERE status IN ('QUARANTINED','BUFFERED') ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $paHold = $pdo->query("SELECT id, pre_gate_code, container_number, truck_plate, status, anomaly_code, anomaly_title
        FROM preadvice WHERE status = 'HOLD_ANOMALY' ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

    // Fleet
    $equipStats = $pdo->query("SELECT status, COUNT(*) AS cnt FROM equipment GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

    // Pending HITL
    $pendingHitl = (int)$pdo->query("SELECT COUNT(*) FROM ai_agent_logs WHERE status = 'HITL_PENDING'")->fetchColumn();

    $analytics = ai_agent_compute_analytics($pdo, $freeDwell, $cBlocks, $tStats, $reeferAlarms, $customsHolds, $dlqOpen, $paHold, $equipStats, $trains, $cfsPallets, $racksFree, $racksTotal, $billUnpaidRow, $billPaidTotal);

    return [
        'timestamp' => date('c'),
        'thresholds' => $th,
        'decisions' => $decisions,
        'analytics' => $analytics,
        'summary' => [
            'containers_in_yard' => (int)($cStats['in_yard'] ?? 0),
            'containers_in_transit' => (int)($cStats['in_transit'] ?? 0),
            'containers_on_rail' => (int)($cStats['on_rail'] ?? 0),
            'containers_expected' => (int)($cStats['expected'] ?? 0),
            'containers_gate_out' => (int)($cStats['gate_out'] ?? 0),
            'yard_blocks' => $cBlocks,
            'unslotted_count' => (int)($cStats['in_transit'] ?? 0) + (int)($cStats['on_rail'] ?? 0),
            'overstay_count' => (int)$analytics['dwelling']['overstay_yard_cnt'],
            'avg_dwell_days' => (float)$analytics['dwelling']['yard_avg_days'],
            'max_dwell_days' => (int)$analytics['dwelling']['yard_max_days'],
            'reefer_total' => count($reefers),
            'reefer_alarm_count' => count($reeferAlarms),
            'trucks_queuing' => (int)($tStats['queuing'] ?? 0) + (int)($tStats['scheduled'] ?? 0),
            'trucks_at_gate' => (int)($tStats['at_gate'] ?? 0),
            'trucks_in_yard' => (int)($tStats['in_yard'] ?? 0),
            'customs_hold_count' => count($customsHolds),
            'cfs_ramps_active' => $cfsRampsActive,
            'cfs_ramps_total' => 5,
            'cfs_ready_cargo' => $cfsReadyCargo,
            'cfs_racks_free' => $racksFree,
            'cfs_racks_total' => $racksTotal,
            'billing_unpaid_count' => (int)($billUnpaidRow['cnt'] ?? 0),
            'billing_unpaid_idr' => (float)($billUnpaidRow['total_idr'] ?? 0),
            'billing_paid_idr' => $billPaidTotal,
            'dlq_open_count' => count($dlqOpen),
            'preadvice_hold_count' => count($paHold),
            'equipment_idle' => (int)($equipStats['idle'] ?? 0),
            'equipment_operating' => (int)($equipStats['operating'] ?? 0) + (int)($equipStats['carrying'] ?? 0),
            'pending_hitl_count' => $pendingHitl,
        ],
        'details' => [
            'unslotted_containers' => $unslotted,
            'overstay_containers' => $overstay,
            'reefer_telemetry' => $reefers,
            'reefer_alarms' => $reeferAlarms,
            'active_trucks' => $activeTrucks,
            'trains' => $trains,
            'customs_holds' => $customsHolds,
            'cfs_jobs' => $cfsJobs,
            'cfs_pallets' => $cfsPallets,
            'dlq_open' => $dlqOpen,
            'preadvice_holds' => $paHold,
        ],
    ];
}

function ai_agent_compute_analytics(
    PDO $pdo,
    int $freeDwell,
    array $cBlocks,
    array $tStats,
    array $reeferAlarms,
    array $customsHolds,
    array $dlqOpen,
    array $paHold,
    array $equipStats,
    array $trains,
    array $cfsPallets,
    int $racksFree,
    int $racksTotal,
    array $billUnpaidRow,
    float $billPaidTotal
): array {
    // 1. Dwelling Time stats per status + Root-cause breakdown
    $dwellByStatus = [];
    foreach ($pdo->query("SELECT status, COUNT(*) AS cnt,
            ROUND(AVG(TIMESTAMPDIFF(HOUR, COALESCE(gate_in_time, created_at), NOW())) / 24, 2) AS avg_days,
            MAX(TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW())) AS max_days
        FROM containers GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dwellByStatus[$r['status']] = [
            'count' => (int)$r['cnt'],
            'avg_days' => (float)$r['avg_days'],
            'max_days' => (int)$r['max_days'],
        ];
    }

    $yardCnt = (int)($dwellByStatus['in_yard']['count'] ?? 0);
    $overstayCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers
        WHERE status = 'in_yard' AND TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) > {$freeDwell}")->fetchColumn();

    $customsLockedCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers
        WHERE status = 'in_yard' AND customs_status != 'SPPB_CLEARED'")->fetchColumn();
    $billingLockedCnt = (int)$pdo->query("SELECT COUNT(DISTINCT c.container_number)
        FROM containers c
        INNER JOIN billing_invoices b ON b.container_number = c.container_number AND b.payment_status IN ('PENDING','OVERDUE')
        WHERE c.status = 'in_yard' AND c.customs_status = 'SPPB_CLEARED'")->fetchColumn();
    $readyGateOutCnt = max(0, $yardCnt - $customsLockedCnt - $billingLockedCnt);

    $topLongDwell = $pdo->query("SELECT c.container_number, c.owner_company, c.cargo_type, c.customs_status,
            c.block, c.bay, c.`row`, c.tier,
            TIMESTAMPDIFF(DAY, COALESCE(c.gate_in_time, c.created_at), NOW()) AS dwell_days,
            COALESCE((SELECT SUM(b.total_amount) FROM billing_invoices b WHERE b.container_number = c.container_number AND b.payment_status IN ('PENDING','OVERDUE')), 0) AS unpaid_idr
        FROM containers c
        WHERE c.status = 'in_yard'
        ORDER BY dwell_days DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    $estDemurrageIdr = (float)$pdo->query("SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) - {$freeDwell}) * 175000), 0)
        FROM containers WHERE status = 'in_yard'")->fetchColumn();

    // 2. Yard Block Utilization against yard_block_catalog()
    $catalog = function_exists('yard_block_catalog') ? yard_block_catalog() : [];
    $blockUtil = [];
    foreach ($catalog as $code => $meta) {
        $cap = max(1, (int)$meta['bays'] * (int)$meta['rows'] * (int)$meta['tiers']);
        $occ = (int)($cBlocks[$code] ?? 0);
        $blockUtil[] = [
            'block' => $code,
            'name' => $meta['name'],
            'occupied' => $occ,
            'capacity' => $cap,
            'pct' => round(($occ / $cap) * 100, 1),
            'equipment' => $meta['equipment'],
        ];
    }
    usort($blockUtil, static fn($a, $b) => $b['pct'] <=> $a['pct']);

    // 3. Customs status breakdown
    $customsCounts = $pdo->query("SELECT customs_status, COUNT(*) AS cnt FROM containers WHERE status != 'gate_out' GROUP BY customs_status")
        ->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

    // 4. Ranked Bottleneck Engine
    $unslottedCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status IN ('in_transit','on_rail')")->fetchColumn();
    $queuingTrucks = (int)($tStats['queuing'] ?? 0) + (int)($tStats['scheduled'] ?? 0);
    $atGateTrucks = (int)($tStats['at_gate'] ?? 0);
    $idleEq = (int)($equipStats['idle'] ?? 0);
    $unpaidCnt = (int)($billUnpaidRow['cnt'] ?? 0);
    $unpaidIdr = (float)($billUnpaidRow['total_idr'] ?? 0);
    $dlqCnt = count($dlqOpen);
    $paHoldCnt = count($paHold);
    $holdCustomsCnt = count($customsHolds);

    $bottlenecks = [];
    if ($holdCustomsCnt > 0 || $dlqCnt > 0 || $paHoldCnt > 0) {
        $sev = ($holdCustomsCnt >= 5 || $dlqCnt >= 3) ? 'KRITIS' : 'TINGGI';
        $bottlenecks[] = [
            'score' => ($holdCustomsCnt * 5) + ($dlqCnt * 4) + ($paHoldCnt * 3),
            'severity' => $sev,
            'area' => 'Pabean CEISA & Karantina Gate (DLQ)',
            'metric' => "{$holdCustomsCnt} kontainer belum SPPB_CLEARED, {$dlqCnt} DLQ terbuka, {$paHoldCnt} Pre-Advice Hold",
            'root_cause' => 'Kontainer berstatus RED_LANE_CHECK / DOC_HOLD / AWAITING_CLEARANCE serta anomali VGM/ISO di Gate memblokir pelepasan ke Yard maupun Gate-Out.',
            'recommendation' => 'Prioritaskan pemeriksaan X-Ray 6 MeV / input SPPB pada box Blok E dan selesaikan antrean DLQ di menu Integrasi API.',
            'suggested_prompt' => 'Tampilkan detail kontainer hold bea cukai dan antrean DLQ terbuka',
            'action_label' => 'Audit Hold Bea Cukai & DLQ',
        ];
    }
    if ($unslottedCnt > 0) {
        $sev = $unslottedCnt >= 8 ? 'KRITIS' : ($unslottedCnt >= 4 ? 'TINGGI' : 'SEDANG');
        $bottlenecks[] = [
            'score' => $unslottedCnt * 4,
            'severity' => $sev,
            'area' => 'Backlog Putaway Yard (Transit & Siding → CY)',
            'metric' => "{$unslottedCnt} kontainer in_transit/on_rail belum masuk slot Yard | {$idleEq} alat berat idle",
            'root_cause' => 'Peti kemas yang sudah lolos Gate-In / turun kereta belum diselesaikan penumpukannya ke Block-Bay-Row-Tier meskipun tersedia alat Reach Stacker/RTG idle.',
            'recommendation' => 'Jalankan batch Auto-Slotting agar kontainer segera ditempatkan tanpa bentrok dan mengurangi kemacetan jalur apron.',
            'suggested_prompt' => 'Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal',
            'action_label' => 'Eksekusi Auto-Slot Unslotted',
        ];
    }
    if ($overstayCnt > 0 || $billingLockedCnt > 0 || $unpaidCnt > 0) {
        $sev = ($overstayCnt >= 10 || $billingLockedCnt >= 3) ? 'TINGGI' : 'SEDANG';
        $bottlenecks[] = [
            'score' => ($overstayCnt * 2) + ($billingLockedCnt * 4) + $unpaidCnt,
            'severity' => $sev,
            'area' => 'Gate-Out Interlock Finansial & Overstay Yard',
            'metric' => "{$overstayCnt}/{$yardCnt} box Yard overstay > {$freeDwell} hr | {$billingLockedCnt} box SPPB tertahan piutang ({$unpaidCnt} inv = Rp " . number_format($unpaidIdr, 0, ',', '.') . ")",
            'root_cause' => 'Kontainer menumpuk lama di Yard (rata-rata ' . ($dwellByStatus['in_yard']['avg_days'] ?? 0) . ' hr) dan sebagian box berstatus SPPB_CLEARED belum bisa Gate-Out karena tagihan masih PENDING.',
            'recommendation' => 'Terbitkan invoice demurrage resmi untuk memicu penagihan ke pemilik barang dan prioritaskan Gate-Out untuk box yang sudah lunas.',
            'suggested_prompt' => 'Hitung tagihan demurrage semua kontainer overstay melebihi free dwell',
            'action_label' => 'Hitung Tagihan Demurrage',
        ];
    }
    if ($queuingTrucks > 0 || $atGateTrucks >= 3) {
        $bottlenecks[] = [
            'score' => ($queuingTrucks * 3) + ($atGateTrucks * 2),
            'severity' => $queuingTrucks >= 5 ? 'TINGGI' : 'SEDANG',
            'area' => 'Antrean Gate Plaza (6-In / 4-Out)',
            'metric' => "{$atGateTrucks} truk di gardu Gate, {$queuingTrucks} truk terjadwal/antre",
            'root_cause' => 'Penumpukan kedatangan pada jam sibuk atau alokasi lajur IN-01..IN-06 belum seimbang dengan jenis kargo (Reefer/Express/Heavy VGM).',
            'recommendation' => 'Jalankan Rebalance Gate Plaza agar truk didistribusikan merata ke gardu kosong.',
            'suggested_prompt' => 'Rebalance antrean gate 6-in agar jalur truk seimbang',
            'action_label' => 'Rebalance Jalur Gate Plaza',
        ];
    }
    if (!empty($reeferAlarms)) {
        $bottlenecks[] = [
            'score' => count($reeferAlarms) * 10,
            'severity' => 'KRITIS',
            'area' => 'Cold-Chain Reefer Thermal Alarm',
            'metric' => count($reeferAlarms) . ' unit reefer mengalami ALARM / deviasi suhu',
            'root_cause' => 'Penyimpangan suhu melebihi batas ±' . ($pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key='reefer_max_deviation_c'")->fetchColumn() ?: '2') . '°C atau gangguan suplai daya socket.',
            'recommendation' => 'Aktifkan protokol Cold Chain Rescue + ATS Genset Backup + kirim RS-03 segera.',
            'suggested_prompt' => 'Selamatkan semua reefer alarm dan aktifkan backup genset ATS',
            'action_label' => 'Jalankan Cold Chain Rescue',
        ];
    }
    usort($bottlenecks, static fn($a, $b) => $b['score'] <=> $a['score']);

    $topBlock = $blockUtil[0] ?? ['block' => '-', 'pct' => 0];
    $cfsUsed = max(0, $racksTotal - $racksFree);

    return [
        'dwelling' => [
            'free_dwell_days' => $freeDwell,
            'by_status' => $dwellByStatus,
            'yard_avg_days' => (float)($dwellByStatus['in_yard']['avg_days'] ?? 0),
            'yard_max_days' => (int)($dwellByStatus['in_yard']['max_days'] ?? 0),
            'yard_total' => $yardCnt,
            'overstay_yard_cnt' => $overstayCnt,
            'overstay_pct' => $yardCnt > 0 ? round(($overstayCnt / $yardCnt) * 100, 1) : 0.0,
            'customs_locked_cnt' => $customsLockedCnt,
            'billing_locked_cnt' => $billingLockedCnt,
            'ready_gateout_cnt' => $readyGateOutCnt,
            'est_demurrage_idr' => $estDemurrageIdr,
            'top_oldest' => $topLongDwell,
        ],
        'block_utilization' => $blockUtil,
        'peak_block' => $topBlock,
        'customs_breakdown' => $customsCounts,
        'cfs_used_racks' => $cfsUsed,
        'cfs_occupancy_pct' => $racksTotal > 0 ? round(($cfsUsed / $racksTotal) * 100, 1) : 0.0,
        'bottlenecks' => $bottlenecks,
        'billing_summary' => [
            'unpaid_count' => $unpaidCnt,
            'unpaid_idr' => $unpaidIdr,
            'paid_idr' => $billPaidTotal,
        ],
    ];
}

function ai_agent_capture_mini_metrics(PDO $pdo): array {
    return [
        'in_yard' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard'")->fetchColumn(),
        'in_transit' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_transit'")->fetchColumn(),
        'on_rail' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'on_rail'")->fetchColumn(),
        'gate_out' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'gate_out'")->fetchColumn(),
        'trucks_at_gate' => (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE status = 'at_gate'")->fetchColumn(),
        'reefer_alarms' => (int)$pdo->query("SELECT COUNT(*) FROM reefer_telemetry rt INNER JOIN (SELECT container_number, MAX(id) mid FROM reefer_telemetry GROUP BY container_number) m ON rt.id = m.mid WHERE rt.status = 'ALARM'")->fetchColumn(),
        'customs_holds' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'gate_out' AND customs_status IN ('RED_LANE_CHECK','DOC_HOLD')")->fetchColumn(),
        'unpaid_invoices' => (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE')")->fetchColumn(),
        'unpaid_idr' => (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE')")->fetchColumn(),
        'dlq_open' => (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status IN ('QUARANTINED','BUFFERED')")->fetchColumn(),
        'cfs_ready_cargo' => (int)$pdo->query("SELECT COUNT(*) FROM cfs_pallets WHERE status <> 'DISPATCHED'")->fetchColumn(),
        'cfs_ramps_active' => (int)$pdo->query("SELECT COUNT(DISTINCT dock_ramp) FROM cfs_jobs WHERE status <> 'COMPLETED' AND dock_ramp <> ''")->fetchColumn(),
    ];
}

function ai_agent_compute_diff(array $before, array $after): array {
    $labels = [
        'in_yard' => 'Kontainer di Yard',
        'in_transit' => 'Menunggu Slotting (Transit)',
        'on_rail' => 'Di Gerbong Kereta (On-Rail)',
        'gate_out' => 'Selesai Gate-Out',
        'trucks_at_gate' => 'Truk di Gate Plaza',
        'reefer_alarms' => 'Alarm Suhu Reefer',
        'customs_holds' => 'Hold Bea Cukai',
        'unpaid_invoices' => 'Invoice Unpaid/Overdue',
        'unpaid_idr' => 'Piutang Billing (Rp)',
        'dlq_open' => 'Antrean Anomali DLQ',
        'cfs_ready_cargo' => 'Kargo LCL Siap Ambil',
        'cfs_ramps_active' => 'Rampa CFS D1–D5 Aktif',
    ];
    $changes = [];
    foreach ($labels as $k => $lbl) {
        $b = $before[$k] ?? 0;
        $a = $after[$k] ?? 0;
        if ((string)$b !== (string)$a) {
            $changes[] = [
                'metric' => $lbl,
                'key' => $k,
                'before' => $b,
                'after' => $a,
                'delta' => is_numeric($a) && is_numeric($b) ? round((float)$a - (float)$b, 2) : null,
            ];
        }
    }
    return $changes;
}

// =============================================================================
// 3. WHITELISTED TOOL DECLARATIONS & EXECUTORS (ACT / TOOL USE)
// =============================================================================

function ai_agent_tool_declarations(): array {
    return [
        [
            'name' => 'render_visual_widget',
            'description' => 'Render an interactive Chart.js visualization, KPI cards, or structured data table directly inside the chat reply whenever the user asks to show/visualize bottlenecks, dwelling time, yard capacity, billing, reefer, rail, customs, fleet, or custom metrics.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'preset' => ['type' => 'string', 'description' => 'bottleneck|dwelling|yard_capacity|billing|customs|reefer|rail|cfs|fleet|overview|custom'],
                    'chart_type' => ['type' => 'string', 'description' => 'bar|horizontalBar|doughnut|line'],
                    'title' => ['type' => 'string'],
                    'subtitle' => ['type' => 'string'],
                    'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'series_label' => ['type' => 'string'],
                    'values' => ['type' => 'array', 'items' => ['type' => 'number']],
                ],
                'required' => ['preset'],
            ],
        ],
        [
            'name' => 'query_database_readonly',
            'description' => 'Run a safe read-only SQL SELECT query (max 50 rows) on CIDP operational MySQL tables to answer any ad-hoc, ranking, grouping, dwell-time, customer, equipment, financial, or historical question dynamically.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'sql' => ['type' => 'string', 'description' => 'A single read-only SELECT (or WITH) SQL query against operational tables (containers, trucks, equipment, trains, reefer_telemetry, cfs_jobs, cfs_pallets, master_lokasi, billing_invoices, preadvice, integration_dlq, yard_events, system_thresholds). Do NOT query login or ai_agent_config.'],
                    'purpose' => ['type' => 'string', 'description' => 'Short note explaining what management question this query answers'],
                ],
                'required' => ['sql'],
            ],
        ],
        [
            'name' => 'query_terminal_snapshot',
            'description' => 'Read live operational state from YMS Yard, Gate Trucks, Intermodal Rail, Reefer Telemetry, WMS CFS, Customs CEISA, ERP Billing, DLQ, Fleet, or System Thresholds. Always safe & read-only.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'domain' => ['type' => 'string', 'description' => 'all|yard|gate|rail|reefer|cfs|customs|billing|dlq|fleet|thresholds|dwelling|bottleneck|overview'],
                    'topic' => ['type' => 'string', 'description' => 'Optional analytical focus: dwelling|bottleneck|yard_capacity|billing|customs|gate|rail|reefer|cfs|fleet|overview'],
                    'container_number' => ['type' => 'string', 'description' => 'Optional ISO 6346 container filter'],
                    'block' => ['type' => 'string', 'description' => 'Optional yard block filter A..E, DG, REEFER, EMPTY'],
                ],
                'required' => ['domain'],
            ],
        ],
        [
            'name' => 'auto_slot_or_relocate_container',
            'description' => 'Stack an inbound/transit container or relocate an in-yard container into an optimal or explicit Block-Bay-Row-Tier yard slot, dispatching Reach Stacker/RTG and syncing Digital Twin.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'container_number' => ['type' => 'string'],
                    'preferred_block' => ['type' => 'string', 'description' => 'Optional A,B,C,D,E,DG,REEFER,EMPTY'],
                    'target_bay' => ['type' => 'integer'],
                    'target_row' => ['type' => 'integer'],
                    'target_tier' => ['type' => 'integer'],
                    'equipment_id' => ['type' => 'string'],
                ],
                'required' => ['container_number'],
            ],
        ],
        [
            'name' => 'batch_putaway_unslotted',
            'description' => 'Automatically slot multiple unslotted in_transit or on_rail containers into optimal Yard blocks sequentially using collision-free Auto-Slotting.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max containers to slot (1-10)'],
                    'preferred_block' => ['type' => 'string'],
                ],
            ],
        ],
        [
            'name' => 'create_preadvice_booking',
            'description' => 'Register a new EDI Pre-Advice container/truck arrival manifest (auto-generates valid ISO 6346 container if omitted).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'truck_plate' => ['type' => 'string'],
                    'container_number' => ['type' => 'string'],
                    'driver_name' => ['type' => 'string'],
                    'company' => ['type' => 'string'],
                    'job_type' => ['type' => 'string', 'description' => 'drop_off or pick_up'],
                    'cargo_type' => ['type' => 'string', 'description' => 'dry|reefer|dg|empty'],
                    'target_block' => ['type' => 'string'],
                    'declared_weight_kg' => ['type' => 'number'],
                ],
            ],
        ],
        [
            'name' => 'trigger_gate_anpr_or_rebalance',
            'description' => 'Process Gate-In ANPR/VGM arrival for a queuing/scheduled truck, rebalance gate queue across IN-01..IN-06, or execute Gate-Out check across OUT-01..OUT-04.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'action_mode' => ['type' => 'string', 'description' => 'gate_in|rebalance_queue|gate_out'],
                    'license_plate' => ['type' => 'string'],
                    'container_number' => ['type' => 'string'],
                    'lane' => ['type' => 'string'],
                    'weight_kg' => ['type' => 'number'],
                ],
                'required' => ['action_mode'],
            ],
        ],
        [
            'name' => 'manage_rail_operations',
            'description' => 'Load SPPB_CLEARED export containers onto outbound train KA 2519, unload inbound KA 2518 rail boxes into Blok D Yard, or record Frauscher axle inspection.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operation' => ['type' => 'string', 'description' => 'load_outbound|unload_inbound|inspect_axle'],
                    'train_code' => ['type' => 'string'],
                    'container_number' => ['type' => 'string'],
                    'limit' => ['type' => 'integer'],
                ],
                'required' => ['operation'],
            ],
        ],
        [
            'name' => 'rescue_reefer_cold_chain',
            'description' => 'Execute Minggu-9 Cold Chain Rescue: stabilize ALARM reefer containers, record ATS genset backup failover, dispatch technician + RS-03 to Blok REEFER, and update set temperature if requested.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'container_number' => ['type' => 'string', 'description' => 'Optional specific reefer ID; empty targets all ALARM units'],
                    'action_mode' => ['type' => 'string', 'description' => 'stabilize_and_dispatch|trigger_genset_backup|set_temperature'],
                    'target_set_temp_c' => ['type' => 'number'],
                ],
            ],
        ],
        [
            'name' => 'manage_customs_clearance',
            'description' => 'Inspect or update CEISA customs status (SPPB_CLEARED, RED_LANE_CHECK, DOC_HOLD, AWAITING_CLEARANCE), log X-Ray 6MeV / JT701 E-Seal audit, and optionally isolate RED_LANE/HOLD box to Blok E.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'container_number' => ['type' => 'string'],
                    'new_status' => ['type' => 'string', 'description' => 'SPPB_CLEARED|RED_LANE_CHECK|DOC_HOLD|AWAITING_CLEARANCE|PLP_TRANSIT'],
                    'isolate_block_e' => ['type' => 'boolean'],
                    'xray_note' => ['type' => 'string'],
                ],
                'required' => ['container_number', 'new_status'],
            ],
        ],
        [
            'name' => 'manage_cfs_warehouse',
            'description' => 'Manage Gudang LCL CFS (5 Rampa D1-D5 & Lantai Staging tanpa layout rak): registrasi kargo staging SSCC-18, dispatch CLEARED cargo, atau selesaikan job bongkar/ambil rampa.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operation' => ['type' => 'string', 'description' => 'allocate_putaway|relocate_pallet|dispatch_cleared|complete_jobs'],
                    'pallet_sscc' => ['type' => 'string'],
                    'container_number' => ['type' => 'string'],
                    'commodity_name' => ['type' => 'string'],
                    'target_rack' => ['type' => 'string'],
                ],
                'required' => ['operation'],
            ],
        ],
        [
            'name' => 'manage_billing_and_demurrage',
            'description' => 'Calculate overstay demurrage & draft billing invoices, create custom service invoice, mark PENDING/OVERDUE invoices PAID to release Gate-Out interlock, or list unpaid receivables.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operation' => ['type' => 'string', 'description' => 'scan_overstay_and_bill|create_invoice|mark_paid|list_unpaid'],
                    'container_number' => ['type' => 'string'],
                    'invoice_number' => ['type' => 'string'],
                    'amount_idr' => ['type' => 'number'],
                    'service_type' => ['type' => 'string'],
                    'payment_method' => ['type' => 'string'],
                ],
                'required' => ['operation'],
            ],
        ],
        [
            'name' => 'resolve_dlq_anomalies',
            'description' => 'Resolve, override with Berita Acara, or discard quarantined Gate/Sensor anomalies in integration_dlq and preadvice HOLD_ANOMALY.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'resolution' => ['type' => 'string', 'description' => 'RESOLVED|OVERRIDDEN_APPROVED|DISCARDED'],
                    'id' => ['type' => 'integer'],
                    'container_number' => ['type' => 'string'],
                    'notes' => ['type' => 'string'],
                ],
                'required' => ['resolution'],
            ],
        ],
        [
            'name' => 'update_hardware_thresholds',
            'description' => 'Update calibrated hardware or operational policy thresholds in system_thresholds (e.g., free_dwell_days, reefer_max_deviation_c, vgm_tolerance_pct, vgm_max_gross_kg, anpr_min_confidence, rail_expected_axles).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'updates' => [
                        'type' => 'object',
                        'description' => 'Key-value map of threshold keys and new numeric values',
                        'properties' => [
                            'free_dwell_days' => ['type' => 'integer'],
                            'reefer_max_deviation_c' => ['type' => 'number'],
                            'vgm_tolerance_pct' => ['type' => 'number'],
                            'vgm_max_gross_kg' => ['type' => 'number'],
                            'anpr_min_confidence' => ['type' => 'integer'],
                            'rail_expected_axles' => ['type' => 'integer'],
                            'ats_switch_max_sec' => ['type' => 'integer'],
                        ],
                    ],
                ],
                'required' => ['updates'],
            ],
        ],
        [
            'name' => 'search_google_web',
            'description' => 'Search Google and the live internet in real time for ANY external information outside the CIDP database: people/developer profiles, companies, universities, latest news, currency exchange rates, weather, maritime/logistics regulations, global shipping rates, technology, or general real-world facts.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Focused Google search query in Indonesian or English',
                    ],
                ],
                'required' => ['query'],
            ],
        ],
    ];
}

function ai_agent_is_readonly_tool(string $tool): bool {
    return in_array($tool, ['query_terminal_snapshot', 'query_database_readonly', 'render_visual_widget', 'search_google_web'], true);
}

function ai_agent_widgets_for_preset(array $sense, string $preset, string $chartType = 'auto', array $custom = []): array {
    $s = $sense['summary'];
    $an = $sense['analytics'] ?? [];
    $dw = $an['dwelling'] ?? [];
    $p = strtolower(trim($preset));
    $widgets = [];

    if ($p === 'custom' && !empty($custom['labels']) && !empty($custom['values'])) {
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => $chartType === 'auto' ? 'bar' : $chartType,
            'title' => $custom['title'] ?: 'Visualisasi Data Operasional CIDP',
            'subtitle' => $custom['subtitle'] ?: 'Dihasilkan dinamis oleh AI Co-Pilot',
            'labels' => array_values($custom['labels']),
            'datasets' => [[
                'label' => $custom['series_label'] ?: 'Nilai',
                'data' => array_map('floatval', array_values($custom['values'])),
                'colors' => ['#ea580c', '#0170b9', '#10b981', '#6366f1', '#f59e0b', '#e11d48', '#06b6d4', '#8b5cf6'],
            ]],
        ];
        return $widgets;
    }

    if (in_array($p, ['bottleneck', 'antrean', 'root_cause'], true)) {
        $bns = $an['bottlenecks'] ?? [];
        $widgets[] = [
            'type' => 'kpi_strip',
            'items' => [
                ['label' => 'Hold Pabean + DLQ', 'value' => ($s['customs_hold_count'] ?? 0) . ' Box / ' . ($s['dlq_open_count'] ?? 0) . ' DLQ', 'tone' => 'rose'],
                ['label' => 'Backlog Unslotted', 'value' => ($s['unslotted_count'] ?? 0) . ' Box', 'tone' => 'amber'],
                ['label' => 'Piutang Overstay', 'value' => ($s['billing_unpaid_count'] ?? 0) . ' Inv', 'tone' => 'orange'],
                ['label' => 'Antrean Gate', 'value' => ($s['trucks_at_gate'] ?? 0) . ' Gate / ' . ($s['trucks_queuing'] ?? 0) . ' Antre', 'tone' => 'blue'],
            ],
        ];
        if (!empty($bns)) {
            $colors = array_map(static fn($b) => $b['severity'] === 'KRITIS' ? '#e11d48' : ($b['severity'] === 'TINGGI' ? '#ea580c' : '#f59e0b'), $bns);
            $widgets[] = [
                'type' => 'chart',
                'chart_type' => $chartType === 'auto' ? 'horizontalBar' : $chartType,
                'title' => 'Peringkat Skor Keparahan Bottleneck Terminal',
                'subtitle' => 'Skor beban aktual berbasis jumlah unit tertahan & urgensi interlock',
                'labels' => array_map(static fn($b) => '[' . $b['severity'] . '] ' . $b['area'], $bns),
                'datasets' => [[
                    'label' => 'Skor Bottleneck',
                    'data' => array_map(static fn($b) => (int)$b['score'], $bns),
                    'colors' => $colors,
                ]],
            ];
            $widgets[] = [
                'type' => 'table',
                'title' => 'Matriks Akar Masalah & Solusi Bottleneck',
                'columns' => ['Level', 'Area Hambatan', 'Data Aktual'],
                'rows' => array_map(static fn($b) => [$b['severity'], $b['area'], $b['metric']], $bns),
            ];
        }
        return $widgets;
    }

    if (in_array($p, ['dwelling', 'overstay', 'dwell'], true)) {
        $widgets[] = [
            'type' => 'kpi_strip',
            'items' => [
                ['label' => 'Rata-rata Dwell Yard', 'value' => ($dw['yard_avg_days'] ?? 0) . ' Hari', 'tone' => 'amber'],
                ['label' => 'Dwell Terlama', 'value' => ($dw['yard_max_days'] ?? 0) . ' Hari', 'tone' => 'rose'],
                ['label' => 'Overstay > ' . ($dw['free_dwell_days'] ?? 3) . ' Hr', 'value' => ($dw['overstay_yard_cnt'] ?? 0) . ' / ' . ($dw['yard_total'] ?? 0) . ' Box', 'tone' => 'orange'],
                ['label' => 'Est. Demurrage', 'value' => 'Rp ' . number_format((float)($dw['est_demurrage_idr'] ?? 0), 0, ',', '.'), 'tone' => 'indigo'],
            ],
        ];
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => $chartType === 'auto' ? 'doughnut' : $chartType,
            'title' => 'Komposisi Status Pelepasan Kontainer Yard',
            'subtitle' => 'Distribusi faktor penahan kontainer in-yard saat ini',
            'labels' => ['Hold Bea Cukai', 'Tertahan Billing Unpaid', 'Siap Gate-Out Penuh'],
            'datasets' => [[
                'label' => 'Jumlah Kontainer',
                'data' => [(int)($dw['customs_locked_cnt'] ?? 0), (int)($dw['billing_locked_cnt'] ?? 0), (int)($dw['ready_gateout_cnt'] ?? 0)],
                'colors' => ['#e11d48', '#f59e0b', '#10b981'],
            ]],
        ];
        if (!empty($dw['top_oldest'])) {
            $widgets[] = [
                'type' => 'table',
                'title' => 'Top 5 Kontainer Terlama di Container Yard',
                'columns' => ['Kontainer', 'Dwell', 'Slot', 'Pabean', 'Piutang'],
                'rows' => array_map(static fn($o) => [
                    $o['container_number'],
                    $o['dwell_days'] . ' hari',
                    $o['block'] ? "{$o['block']}-B{$o['bay']}" : '-',
                    $o['customs_status'],
                    'Rp ' . number_format((float)$o['unpaid_idr'], 0, ',', '.'),
                ], array_slice($dw['top_oldest'], 0, 5)),
            ];
        }
        return $widgets;
    }

    if (in_array($p, ['yard', 'yard_capacity'], true)) {
        $bu = $an['block_utilization'] ?? [];
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => $chartType === 'auto' ? 'bar' : $chartType,
            'title' => 'Okupansi & Kapasitas Blok Container Yard (%)',
            'subtitle' => 'Total isi CY ' . ($s['containers_in_yard'] ?? 0) . ' box | Menunggu slotting ' . ($s['unslotted_count'] ?? 0) . ' box',
            'labels' => array_map(static fn($b) => 'Blok ' . $b['block'], $bu),
            'datasets' => [[
                'label' => '% Terisi',
                'data' => array_map(static fn($b) => (float)$b['pct'], $bu),
                'colors' => array_map(static fn($b) => $b['pct'] >= 75 ? '#e11d48' : ($b['pct'] >= 45 ? '#ea580c' : '#0170b9'), $bu),
            ]],
        ];
        return $widgets;
    }

    if ($p === 'billing') {
        $bs = $an['billing_summary'] ?? [];
        $widgets[] = [
            'type' => 'kpi_strip',
            'items' => [
                ['label' => 'Piutang Unpaid', 'value' => 'Rp ' . number_format((float)($bs['unpaid_idr'] ?? 0), 0, ',', '.'), 'tone' => 'amber'],
                ['label' => 'Invoice Unpaid', 'value' => ($bs['unpaid_count'] ?? 0) . ' Inv', 'tone' => 'orange'],
                ['label' => 'Pendapatan PAID', 'value' => 'Rp ' . number_format((float)($bs['paid_idr'] ?? 0), 0, ',', '.'), 'tone' => 'emerald'],
                ['label' => 'Est. Demurrage', 'value' => 'Rp ' . number_format((float)($dw['est_demurrage_idr'] ?? 0), 0, ',', '.'), 'tone' => 'indigo'],
            ],
        ];
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => $chartType === 'auto' ? 'doughnut' : $chartType,
            'title' => 'Perbandingan Status Tagihan Terminal (Rp)',
            'subtitle' => 'Pendapatan lunas vs piutang berjalan vs estimasi demurrage',
            'labels' => ['Lunas (PAID)', 'Piutang (PENDING/OVERDUE)', 'Estimasi Demurrage Berjalan'],
            'datasets' => [[
                'label' => 'Nilai (Rp)',
                'data' => [(float)($bs['paid_idr'] ?? 0), (float)($bs['unpaid_idr'] ?? 0), (float)($dw['est_demurrage_idr'] ?? 0)],
                'colors' => ['#10b981', '#f59e0b', '#6366f1'],
            ]],
        ];
        return $widgets;
    }

    if ($p === 'customs') {
        $cb = $an['customs_breakdown'] ?? [];
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => $chartType === 'auto' ? 'bar' : $chartType,
            'title' => 'Distribusi Status Kepabeanan CEISA 4.0',
            'subtitle' => 'Kontainer aktif di terminal berdasarkan status dokumen pabean',
            'labels' => array_keys($cb),
            'datasets' => [[
                'label' => 'Jumlah Kontainer',
                'data' => array_map('intval', array_values($cb)),
                'colors' => array_map(static fn($k) => $k === 'SPPB_CLEARED' ? '#10b981' : (in_array($k, ['RED_LANE_CHECK', 'DOC_HOLD'], true) ? '#e11d48' : '#f59e0b'), array_keys($cb)),
            ]],
        ];
        return $widgets;
    }

    if ($p === 'reefer') {
        $rfList = array_slice($sense['details']['reefer_telemetry'] ?? [], 0, 8);
        if (!empty($rfList)) {
            $widgets[] = [
                'type' => 'chart',
                'chart_type' => $chartType === 'auto' ? 'bar' : $chartType,
                'title' => 'Suhu Setpoint vs Supply Aktual Unit Reefer (°C)',
                'subtitle' => ($s['reefer_alarm_count'] ?? 0) . ' unit ALARM dari ' . ($s['reefer_total'] ?? 0) . ' socket aktif',
                'labels' => array_map(static fn($r) => $r['container_number'], $rfList),
                'datasets' => [
                    ['label' => 'Setpoint (°C)', 'data' => array_map(static fn($r) => (float)$r['set_temp_c'], $rfList), 'colors' => '#0170b9'],
                    ['label' => 'Aktual Supply (°C)', 'data' => array_map(static fn($r) => (float)$r['supply_temp_c'], $rfList), 'colors' => '#06b6d4'],
                ],
            ];
        }
        return $widgets;
    }

    if ($p === 'rail') {
        $trList = $sense['details']['trains'] ?? [];
        if (!empty($trList)) {
            $widgets[] = [
                'type' => 'chart',
                'chart_type' => $chartType === 'auto' ? 'bar' : $chartType,
                'title' => 'Utilisasi Muatan Gerbong Kereta Api Intermodal',
                'subtitle' => 'Perbandingan gerbong terisi vs total kapasitas per rangkaian KA',
                'labels' => array_map(static fn($t) => $t['train_code'], $trList),
                'datasets' => [
                    ['label' => 'Gerbong Terisi', 'data' => array_map(static fn($t) => (int)$t['loaded_wagons'], $trList), 'colors' => '#8b5cf6'],
                    ['label' => 'Kapasitas Total', 'data' => array_map(static fn($t) => (int)$t['total_wagons'], $trList), 'colors' => '#cbd5e1'],
                ],
            ];
        }
        return $widgets;
    }

    if ($p === 'overview') {
        $widgets[] = [
            'type' => 'kpi_strip',
            'items' => [
                ['label' => 'Isi Container Yard', 'value' => ($s['containers_in_yard'] ?? 0) . ' Box', 'tone' => 'blue'],
                ['label' => 'Rata-rata Dwell', 'value' => ($dw['yard_avg_days'] ?? 0) . ' Hari', 'tone' => 'amber'],
                ['label' => 'Hold Pabean / DLQ', 'value' => ($s['customs_hold_count'] ?? 0) . ' / ' . ($s['dlq_open_count'] ?? 0), 'tone' => 'rose'],
                ['label' => 'Piutang Unpaid', 'value' => 'Rp ' . number_format((float)($s['billing_unpaid_idr'] ?? 0), 0, ',', '.'), 'tone' => 'orange'],
            ],
        ];
        $bu = $an['block_utilization'] ?? [];
        if (!empty($bu)) {
            $widgets[] = [
                'type' => 'chart',
                'chart_type' => 'bar',
                'title' => 'Okupansi Blok Yard (%) & Distribusi Kontainer',
                'subtitle' => 'Ringkasan utilisasi lapangan CIDP 35 Ha saat ini',
                'labels' => array_map(static fn($b) => 'Blok ' . $b['block'], $bu),
                'datasets' => [[
                    'label' => 'Okupansi (%)',
                    'data' => array_map(static fn($b) => (float)$b['pct'], $bu),
                    'colors' => '#0170b9',
                ]],
            ];
        }
        return $widgets;
    }

    return [];
}

function ai_tool_render_visual(PDO $pdo, array $args): array {
    $sense = ai_agent_sense_snapshot($pdo);
    $preset = strtolower(trim((string)($args['preset'] ?? 'overview')));
    $chartType = trim((string)($args['chart_type'] ?? 'auto'));
    $custom = [
        'title' => trim((string)($args['title'] ?? '')),
        'subtitle' => trim((string)($args['subtitle'] ?? '')),
        'labels' => is_array($args['labels'] ?? null) ? $args['labels'] : [],
        'series_label' => trim((string)($args['series_label'] ?? 'Nilai')),
        'values' => is_array($args['values'] ?? null) ? $args['values'] : [],
    ];
    $widgets = ai_agent_widgets_for_preset($sense, $preset, $chartType, $custom);
    return [
        'ok' => !empty($widgets),
        'preset' => $preset,
        'widgets' => $widgets,
        'message' => !empty($widgets) ? "Visualisasi [{$preset}] siap ditampilkan di ruang chat." : 'Data visualisasi tidak tersedia untuk preset tersebut.',
    ];
}

function ai_agent_widgets_from_sql(array $rows, string $purpose = ''): array {
    if (empty($rows) || !is_array($rows[0])) {
        return [];
    }
    $cols = array_keys($rows[0]);
    if (empty($cols)) {
        return [];
    }
    $widgets = [];
    $labelCol = null;
    $numCols = [];
    foreach ($cols as $c) {
        $v = $rows[0][$c];
        if (is_numeric($v) && !preg_match('/^(id|container|truck|rfid|sscc|bay|row|tier)/i', $c)) {
            $numCols[] = $c;
        } elseif ($labelCol === null && !is_numeric($v)) {
            $labelCol = $c;
        }
    }
    if ($labelCol === null) {
        $labelCol = $cols[0];
    }

    if (count($rows) >= 2 && count($rows) <= 15 && !empty($numCols)) {
        $metricCol = $numCols[0];
        $labels = array_map(static fn($r) => (string)($r[$labelCol] ?? '-'), $rows);
        $vals = array_map(static fn($r) => (float)($r[$metricCol] ?? 0), $rows);
        $maxLen = max(array_map('strlen', $labels));
        $widgets[] = [
            'type' => 'chart',
            'chart_type' => (count($rows) <= 4 && $maxLen < 22) ? 'doughnut' : ($maxLen > 14 ? 'horizontalBar' : 'bar'),
            'title' => $purpose !== '' ? $purpose : "Visualisasi Data ({$metricCol} per {$labelCol})",
            'subtitle' => count($rows) . ' entri hasil query real-time MySQL',
            'labels' => $labels,
            'datasets' => [[
                'label' => $metricCol,
                'data' => $vals,
                'colors' => ['#ea580c', '#0170b9', '#10b981', '#6366f1', '#f59e0b', '#e11d48', '#06b6d4', '#8b5cf6', '#0f766e', '#64748b'],
            ]],
        ];
    }

    if (count($rows) >= 1 && count($cols) <= 7) {
        $sliceRows = array_slice($rows, 0, 8);
        $widgets[] = [
            'type' => 'table',
            'title' => $purpose !== '' ? $purpose : 'Rincian Data Query',
            'columns' => $cols,
            'rows' => array_map(static fn($r) => array_map(static fn($c) => (string)($r[$c] ?? '-'), $cols), $sliceRows),
        ];
    }

    return $widgets;
}

function ai_agent_collect_widgets(string $prompt, array $execLogs, array $sense): array {
    $collected = [];
    foreach ($execLogs as $log) {
        $tName = $log['tool'] ?? '';
        $out = $log['output'] ?? [];
        if ($tName === 'render_visual_widget' && !empty($out['widgets'])) {
            foreach ($out['widgets'] as $w) {
                $collected[] = $w;
            }
        } elseif ($tName === 'query_terminal_snapshot') {
            $topic = (string)($out['topic'] ?? $out['domain'] ?? 'overview');
            foreach (ai_agent_widgets_for_preset($sense, $topic) as $w) {
                $collected[] = $w;
            }
        } elseif ($tName === 'query_database_readonly' && !empty($out['rows'])) {
            foreach (ai_agent_widgets_from_sql($out['rows'], (string)($out['purpose'] ?? '')) as $w) {
                $collected[] = $w;
            }
        }
    }

    if (!empty($collected)) {
        return array_slice($collected, 0, 3);
    }

    // Fallback: if LLM wrote pure prose for a clear visual/metric prompt, attach matching live preset chart
    $low = mb_strtolower($prompt, 'UTF-8');
    $wantsChart = (bool)preg_match('/\b(grafik|chart|diagram|visual|dashboard|tampilkan|bottleneck|dwelling|okupansi|kapasitas|piutang|reefer)\b/i', $low);
    if ($wantsChart) {
        if (str_contains($low, 'bottleneck') || str_contains($low, 'macet') || str_contains($low, 'hambatan')) {
            return ai_agent_widgets_for_preset($sense, 'bottleneck');
        }
        if (str_contains($low, 'dwelling') || str_contains($low, 'lama inap') || str_contains($low, 'overstay')) {
            return ai_agent_widgets_for_preset($sense, 'dwelling');
        }
        if (str_contains($low, 'blok') || str_contains($low, 'kapasitas') || str_contains($low, 'okupansi') || str_contains($low, 'yard')) {
            return ai_agent_widgets_for_preset($sense, 'yard_capacity');
        }
        if (str_contains($low, 'piutang') || str_contains($low, 'billing') || str_contains($low, 'tagihan') || str_contains($low, 'keuangan')) {
            return ai_agent_widgets_for_preset($sense, 'billing');
        }
        if (str_contains($low, 'reefer') || str_contains($low, 'suhu')) {
            return ai_agent_widgets_for_preset($sense, 'reefer');
        }
        if (str_contains($low, 'bea cukai') || str_contains($low, 'ceisa') || str_contains($low, 'pabean')) {
            return ai_agent_widgets_for_preset($sense, 'customs');
        }
        if (str_contains($low, 'kereta') || str_contains($low, 'rail')) {
            return ai_agent_widgets_for_preset($sense, 'rail');
        }
        if (str_contains($low, 'grafik') || str_contains($low, 'chart') || str_contains($low, 'visual')) {
            return ai_agent_widgets_for_preset($sense, 'overview');
        }
    }
    return [];
}

function ai_tool_query_readonly_sql(PDO $pdo, array $args): array {
    $rawSql = trim((string)($args['sql'] ?? ''));
    $sql = rtrim($rawSql, "; \t\n\r\0\x0B");
    if ($sql === '') {
        return ['ok' => false, 'message' => 'Parameter sql wajib diisi.'];
    }
    if (str_contains($sql, ';') || str_contains($sql, '--') || str_contains($sql, '/*')) {
        return ['ok' => false, 'message' => 'Multi-statement atau komentar SQL tidak diizinkan demi keamanan.'];
    }
    if (!preg_match('/^\s*(?:SELECT|WITH)\b/i', $sql)) {
        return ['ok' => false, 'message' => 'Hanya query read-only SELECT / WITH yang diperbolehkan.'];
    }
    if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|GRANT|REVOKE|INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE|BENCHMARK|SLEEP|CALL|PREPARE|EXECUTE|LOCK|UNLOCK)\b/i', $sql)) {
        return ['ok' => false, 'message' => 'Kata kunci mutasi/administrasi SQL diblokir oleh sandbox AI Agent.'];
    }
    if (preg_match('/\b(login|ai_agent_config|mysql|information_schema|performance_schema|sys)\b/i', $sql)) {
        return ['ok' => false, 'message' => 'Akses ke tabel kredensial/sistem dibatasi.'];
    }
    if (!preg_match('/\bLIMIT\s+\d+/i', $sql)) {
        $sql .= ' LIMIT 50';
    }

    try {
        $st = $pdo->query($sql);
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        return [
            'ok' => true,
            'purpose' => (string)($args['purpose'] ?? ''),
            'row_count' => count($rows),
            'rows' => array_slice($rows, 0, 50),
        ];
    } catch (Throwable $e) {
        return [
            'ok' => false,
            'sql' => $sql,
            'message' => 'SQL Error: ' . $e->getMessage(),
        ];
    }
}

function ai_cfs_allocate_rack(PDO $pdo, ?string $preferred = null): string {
    $pref = strtoupper(trim((string)$preferred));
    if ($pref !== '' && preg_match('/^AISLE-([AB])-(\d{2})-L([1-4])$/', $pref)) {
        $occ = $pdo->prepare("SELECT COUNT(*) FROM cfs_pallets WHERE rack_location = ? AND status != 'DISPATCHED'");
        $occ->execute([$pref]);
        if ((int)$occ->fetchColumn() === 0) {
            return $pref;
        }
    }
    $free = $pdo->query("SELECT blok, bagian, rak FROM master_lokasi WHERE LOWER(status) = 'kosong' ORDER BY blok ASC, bagian ASC, rak ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($free) {
        $b = preg_match('/([AB])$/i', $free['blok'], $m) ? strtoupper($m[1]) : 'A';
        $bay = preg_match('/(\d+)/', $free['bagian'], $m2) ? str_pad($m2[1], 2, '0', STR_PAD_LEFT) : '01';
        $lvl = max(1, min(4, (int)$free['rak']));
        return "AISLE-{$b}-{$bay}-L{$lvl}";
    }
    return 'AISLE-A-01-L' . mt_rand(1, 3);
}

function ai_agent_build_analytics_report(PDO $pdo, array $sense, string $topic, array $extra = []): array {
    $s = $sense['summary'];
    $th = $sense['thresholds'];
    $an = $sense['analytics'];
    $dw = $an['dwelling'];
    $bnList = $an['bottlenecks'];
    $topicLow = strtolower(trim($topic));
    $actions = [];

    // 1. Specific container dossier if requested
    if (!empty($extra['container_detail'])) {
        $c = $extra['container_detail'];
        $invs = $extra['container_invoices'] ?? [];
        $evs = $extra['container_events'] ?? [];
        $slot = $c['block'] ? "{$c['block']}-B{$c['bay']}-R{$c['row']}-T{$c['tier']}" : 'Belum ter-slot';
        $unpaidSum = 0.0;
        foreach ($invs as $iv) {
            if ($iv['payment_status'] !== 'PAID') $unpaidSum += (float)$iv['total_amount'];
        }
        $lines = [
            "📦 PROFIL OPERASIONAL KONTAINER {$c['container_number']}",
            "• Status & Posisi: {$c['status']} | Lokasi: {$slot} | Tipe: {$c['size_type']} ({$c['cargo_type']}, " . number_format((float)$c['gross_weight_kg'], 0, ',', '.') . " kg)",
            "• Pemilik & Pabean: {$c['owner_company']} | Status Bea Cukai: {$c['customs_status']} | Seal: " . ($c['seal_number'] ?: '-'),
            "• Tagihan Unpaid: Rp " . number_format($unpaidSum, 0, ',', '.') . " (" . count($invs) . " invoice tercatat)",
        ];
        if (!empty($evs)) {
            $lines[] = "• Aktivitas Terakhir: " . ($evs[0]['event_type'] ?? '-') . " — " . ($evs[0]['notes'] ?? '');
        }
        if ($c['status'] === 'in_transit' || $c['status'] === 'on_rail') {
            $actions[] = ['label' => "Auto-Slot {$c['container_number']}", 'prompt' => "Auto-slot {$c['container_number']}", 'tone' => 'blue'];
        }
        if ($unpaidSum > 0) {
            $actions[] = ['label' => "Lunasi Tagihan {$c['container_number']}", 'prompt' => "Lunasi tagihan kontainer {$c['container_number']}", 'tone' => 'emerald'];
        }
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    // 2. Dwelling Time & Overstay Deep Dive
    if (in_array($topicLow, ['dwelling', 'overstay', 'dwell'], true)) {
        $bySt = $dw['by_status'];
        $trAvg = $bySt['in_transit']['avg_days'] ?? 0;
        $rlAvg = $bySt['on_rail']['avg_days'] ?? 0;
        $lines = [
            "⏱️ ANALISIS DWELLING TIME & PENUMPUKAN KONTAINER CIDP",
            "• Rata-rata Dwelling Time Yard ({$dw['yard_total']} box aktif): {$dw['yard_avg_days']} hari | Tertinggi: {$dw['yard_max_days']} hari (Batas Free Dwell kebijakan: {$dw['free_dwell_days']} hari).",
            "• Kontainer Overstay (> {$dw['free_dwell_days']} hari): {$dw['overstay_yard_cnt']} box ({$dw['overstay_pct']}% isi Yard) | Rata-rata tertahan di transit: {$trAvg} hr & on-rail: {$rlAvg} hr.",
            "• Penyebab Box Belum Keluar di Yard:",
            "  - Tertahan Interlock Bea Cukai (belum SPPB_CLEARED): {$dw['customs_locked_cnt']} box",
            "  - Sudah SPPB_CLEARED namun tertahan Billing Unpaid: {$dw['billing_locked_cnt']} box",
            "  - Siap Gate-Out penuh (SPPB & Billing beres): {$dw['ready_gateout_cnt']} box",
            "• Eksposur Estimasi Demurrage Yard Berjalan: Rp " . number_format($dw['est_demurrage_idr'], 0, ',', '.'),
        ];
        if (!empty($dw['top_oldest'])) {
            $lines[] = "• 5 Kontainer Terlama di Yard:";
            foreach (array_slice($dw['top_oldest'], 0, 5) as $idx => $o) {
                $slotStr = $o['block'] ? "{$o['block']}-B{$o['bay']}-R{$o['row']}-T{$o['tier']}" : '-';
                $lines[] = "  " . ($idx + 1) . ". {$o['container_number']} — {$o['dwell_days']} hari | Slot {$slotStr} | Pabean: {$o['customs_status']} | Unpaid: Rp " . number_format((float)$o['unpaid_idr'], 0, ',', '.');
            }
        }
        $lines[] = "• Rekomendasi Keputusan Manajemen: Terbitkan invoice demurrage atas box overstay, percepat pemeriksaan X-Ray/CEISA untuk {$dw['customs_locked_cnt']} box hold pabean, dan jadwalkan Gate-Out prioritas untuk {$dw['ready_gateout_cnt']} box siap keluar.";

        if ($dw['overstay_yard_cnt'] > 0) {
            $actions[] = ['label' => 'Hitung & Terbitkan Demurrage Overstay', 'prompt' => 'Hitung tagihan demurrage semua kontainer overstay melebihi free dwell', 'tone' => 'amber'];
        }
        if ($s['unslotted_count'] > 0) {
            $actions[] = ['label' => "Auto-Slot {$s['unslotted_count']} Box Unslotted", 'prompt' => 'Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal', 'tone' => 'blue'];
        }
        if ($dw['customs_locked_cnt'] > 0) {
            $actions[] = ['label' => 'Audit Rinci Hold Bea Cukai', 'prompt' => 'Tampilkan detail kontainer yang tertahan bea cukai dan red lane', 'tone' => 'rose'];
        }
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    // 3. Bottleneck / Root-Cause / Queue Diagnostic
    if (in_array($topicLow, ['bottleneck', 'antrean', 'root_cause'], true)) {
        $lines = [
            "🔍 ANALISIS BOTTLENECK & HAMBATAN OPERASIONAL CIDP",
            "Ditemukan " . count($bnList) . " titik perlambatan terukur dari data basis data & sensor saat ini:",
        ];
        if (empty($bnList)) {
            $lines[] = "• Seluruh alur Gate, Yard, Rail, Pabean, dan Cold-Chain berada pada kondisi lancar (tidak ada bottleneck signifikan).";
        } else {
            foreach ($bnList as $i => $bn) {
                $lines[] = ($i + 1) . ". [{$bn['severity']}] {$bn['area']}";
                $lines[] = "   Data Aktual: {$bn['metric']}";
                $lines[] = "   Akar Masalah: {$bn['root_cause']}";
                $lines[] = "   Rekomendasi: {$bn['recommendation']}";
                $actions[] = ['label' => $bn['action_label'], 'prompt' => $bn['suggested_prompt'], 'tone' => $bn['severity'] === 'KRITIS' ? 'rose' : 'orange'];
            }
        }
        $peak = $an['peak_block'];
        $lines[] = "• Dampak Menyeluruh: Akumulasi hambatan di atas mendorong rata-rata Dwelling Time Yard menjadi {$dw['yard_avg_days']} hari (vs free dwell {$dw['free_dwell_days']} hr), dengan blok terpadat saat ini Blok {$peak['block']} ({$peak['pct']}% kapasitas).";
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => array_slice($actions, 0, 4)];
    }

    // 4. Financial / Billing
    if ($topicLow === 'billing') {
        $bs = $an['billing_summary'];
        $unp = $extra['unpaid_invoices'] ?? [];
        $lines = [
            "💳 ANALISIS FINANSIAL, PIUTANG & INTERLOCK BILLING",
            "• Total Piutang Belum Lunas (PENDING/OVERDUE): {$bs['unpaid_count']} invoice senilai Rp " . number_format($bs['unpaid_idr'], 0, ',', '.'),
            "• Total Pendapatan Terbayar (PAID): Rp " . number_format($bs['paid_idr'], 0, ',', '.'),
            "• Dampak Operasional: {$dw['billing_locked_cnt']} kontainer SPPB_CLEARED di Yard masih terkunci Gate-Out karena tagihan belum dilunasi.",
            "• Potensi Tagihan Demurrage Berjalan ({$dw['overstay_yard_cnt']} box overstay > {$dw['free_dwell_days']} hr): ± Rp " . number_format($dw['est_demurrage_idr'], 0, ',', '.'),
        ];
        if (!empty($unp)) {
            $lines[] = "• Contoh Invoice Tertunggak Terbaru:";
            foreach (array_slice($unp, 0, 4) as $iv) {
                $lines[] = "  - {$iv['invoice_number']} ({$iv['container_number']}) — {$iv['service_type']}: Rp " . number_format((float)$iv['total_amount'], 0, ',', '.') . " [{$iv['payment_status']}]";
            }
        }
        $lines[] = "• Rekomendasi Keputusan: Terbitkan tagihan demurrage overstay dan proses verifikasi pelunasan invoice prioritas (transaksi besar otomatis melewati persetujuan HITL Supervisor).";
        $actions[] = ['label' => 'Hitung Demurrage Overstay', 'prompt' => 'Hitung tagihan demurrage semua kontainer overstay melebihi free dwell', 'tone' => 'amber'];
        $actions[] = ['label' => 'Proses Pelunasan (HITL Guardrail)', 'prompt' => 'Lunasi semua tagihan pending agar interlock gate-out terbuka', 'tone' => 'emerald'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    // 5. Customs / CEISA
    if ($topicLow === 'customs') {
        $cb = $an['customs_breakdown'];
        $holds = $sense['details']['customs_holds'];
        $parts = [];
        foreach ($cb as $k => $v) $parts[] = "{$k}: {$v}";
        $lines = [
            "🛃 ANALISIS KEPATUHAN BEA CUKAI (CEISA 4.0 & X-RAY)",
            "• Distribusi Status Pabean Aktif: " . (empty($parts) ? '-' : implode(' | ', $parts)),
            "• Total Kontainer Tertahan / Belum SPPB_CLEARED: " . count($holds) . " box (+ {$s['dlq_open_count']} anomali DLQ terbuka).",
        ];
        if (!empty($holds)) {
            $lines[] = "• Daftar Kontainer Prioritas Penanganan Pabean:";
            foreach (array_slice($holds, 0, 5) as $h) {
                $loc = $h['block'] ? "{$h['block']}-B{$h['bay']}" : $h['status'];
                $lines[] = "  - {$h['container_number']} [{$h['customs_status']}] | Posisi: {$loc} | Pemilik: {$h['owner_company']}";
            }
        }
        $lines[] = "• Rekomendasi Keputusan: Isolasi box RED_LANE_CHECK ke Blok E untuk pemindaian Gantry X-Ray 6 MeV. AI Agent menerapkan pengaman HITL bila ada perintah pelepasan paksa status Hold ke SPPB_CLEARED.";
        $actions[] = ['label' => 'Analisis Bottleneck Pabean', 'prompt' => 'Mengapa terminal bottleneck dan bagaimana solusinya?', 'tone' => 'rose'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    // 6. Yard / Capacity
    if ($topicLow === 'yard' || $topicLow === 'yard_capacity') {
        $lines = [
            "📦 ANALISIS KAPASITAS & UTILISASI CONTAINER YARD",
            "• Total Isi CY: {$s['containers_in_yard']} box | Menunggu Slotting (Transit/Rail): {$s['unslotted_count']} box | Rata-rata Dwell: {$dw['yard_avg_days']} hari.",
            "• Okupansi per Blok:",
        ];
        foreach ($an['block_utilization'] as $bu) {
            $lines[] = "  - Blok {$bu['block']} ({$bu['equipment']}): {$bu['occupied']}/{$bu['capacity']} slot ({$bu['pct']}%)";
        }
        if ($s['unslotted_count'] > 0) {
            $actions[] = ['label' => "Auto-Slot {$s['unslotted_count']} Box Unslotted", 'prompt' => 'Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal', 'tone' => 'blue'];
        }
        $actions[] = ['label' => 'Cek Dwelling Time Yard', 'prompt' => 'Berapa rata-rata dwelling time saat ini?', 'tone' => 'amber'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    // 7. Reefer / Gate / Rail / CFS / Fleet focused views
    if ($topicLow === 'reefer') {
        $rfList = $sense['details']['reefer_telemetry'];
        $lines = [
            "❄️ ANALISIS COLD-CHAIN REEFER TELEMETRI",
            "• Total Unit Terpantau: {$s['reefer_total']} socket | Status ALARM: {$s['reefer_alarm_count']} unit (Toleransi deviasi: ±{$th['reefer_max_deviation_c']}°C).",
        ];
        foreach (array_slice($rfList, 0, 5) as $rf) {
            $lines[] = "  - {$rf['container_number']} ({$rf['socket_id']}): Aktual {$rf['supply_temp_c']}°C vs Setpoint {$rf['set_temp_c']}°C | Daya {$rf['power_kw']} kW [{$rf['status']}]";
        }
        $actions[] = ['label' => 'Jalankan Cold Chain Rescue', 'prompt' => 'Selamatkan semua reefer alarm dan aktifkan backup genset ATS', 'tone' => 'cyan'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    if ($topicLow === 'gate') {
        $lines = [
            "🚛 ANALISIS GATE PLAZA (6 GATE-IN & 4 GATE-OUT)",
            "• Truk di Gardu Gate Plaza: {$s['trucks_at_gate']} unit | Terjadwal/Antre: {$s['trucks_queuing']} unit | Anomali Pre-Advice Hold: {$s['preadvice_hold_count']}.",
            "• Antrean DLQ Integrasi: {$s['dlq_open_count']} event terbuka.",
            "• Rekomendasi Keputusan: Gunakan Rebalance Gate Plaza untuk mendistribusikan truk merata ke IN-01..IN-06 (jalur berat VGM, express, dan reefer IN-06).",
        ];
        $actions[] = ['label' => 'Rebalance Gate Plaza', 'prompt' => 'Rebalance antrean gate 6-in agar jalur truk seimbang', 'tone' => 'orange'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    if ($topicLow === 'rail') {
        $lines = ["🚆 ANALISIS INTERMODAL RAIL SIDING (KA PASOSO / TANJUNG PRIOK)"];
        foreach ($sense['details']['trains'] as $tr) {
            $pct = $tr['total_wagons'] > 0 ? round(($tr['loaded_wagons'] / $tr['total_wagons']) * 100, 1) : 0;
            $lines[] = "  - {$tr['train_code']} ({$tr['origin']} -> {$tr['destination']}): {$tr['loaded_wagons']}/{$tr['total_wagons']} gerbong ({$pct}%) | Status: {$tr['status']}";
        }
        $lines[] = "• Kontainer status on_rail: {$s['containers_on_rail']} box | Siap muat ekspor (SPPB_CLEARED di Yard): tersedia untuk KA 2519.";
        $actions[] = ['label' => 'Muat Ekspor ke KA 2519', 'prompt' => 'Muat kontainer ekspor SPPB_CLEARED ke kereta outbound KA 2519', 'tone' => 'purple'];
        $actions[] = ['label' => 'Bongkar Inbound KA 2518', 'prompt' => 'Bongkar kontainer on-rail dari KA 2518 ke Blok D', 'tone' => 'blue'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    if ($topicLow === 'cfs') {
        $rampsAct = (int)($s['cfs_ramps_active'] ?? 0);
        $readyCgo = (int)($s['cfs_ready_cargo'] ?? 0);
        $lines = [
            "🏭 ANALISIS GUDANG LCL (5 RAMPA D1–D5 & LANTAI STAGING TANPA RAK)",
            "• Pintu Rampa D1–D5 Terpakai: {$rampsAct}/5 rampa aktif (Siaga: " . max(0, 5 - $rampsAct) . " pintu rampa).",
            "• Kargo LCL di Lantai Staging: {$readyCgo} partai siap diambil (" . json_encode($sense['details']['cfs_pallets'], JSON_UNESCAPED_UNICODE) . ").",
            "• Status Pekerjaan Bongkar/Ambil Rampa: " . json_encode($sense['details']['cfs_jobs'], JSON_UNESCAPED_UNICODE),
        ];
        $actions[] = ['label' => 'Catat Kargo LCL ke Staging', 'prompt' => 'Catat kargo LCL SSCC-18 baru ke lantai staging gudang CFS', 'tone' => 'indigo'];
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
    }

    if ($topicLow === 'fleet') {
        $eq = $extra['equipment'] ?? $pdo->query("SELECT equipment_id, equipment_type, status, last_block, fuel_percent FROM equipment ORDER BY equipment_id")->fetchAll(PDO::FETCH_ASSOC);
        $lines = [
            "🏗️ ANALISIS KESIAPAN ALAT BERAT (MHE FLEET)",
            "• Alat Beroperasi/Carrying: {$s['equipment_operating']} unit | Alat Idle Siap Pakai: {$s['equipment_idle']} unit.",
        ];
        foreach (array_slice($eq, 0, 8) as $e) {
            $lines[] = "  - {$e['equipment_id']} ({$e['equipment_type']}): {$e['status']} di Blok {$e['last_block']} (BBM/Baterai {$e['fuel_percent']}%)";
        }
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => []];
    }

    if ($topicLow === 'thresholds') {
        $lines = ["⚙️ KALIBRASI AMBANG BATAS HARDWARE & KEBIJAKAN TERKINI"];
        foreach ($th as $k => $v) {
            $lines[] = "  - {$k}: {$v}";
        }
        return ['narrative' => implode("\n", $lines), 'suggested_actions' => []];
    }

    // 8. Default Executive Briefing ('all' / 'overview')
    $topBn = $bnList[0] ?? null;
    $lines = [
        "📊 RINGKASAN EKSEKUTIF & KEPUTUSAN CONTROL TOWER CIDP",
        "• Yard & Dwelling Time: {$s['containers_in_yard']} box di CY (Rata-rata Dwell: {$dw['yard_avg_days']} hari, Max: {$dw['yard_max_days']} hari | {$dw['overstay_yard_cnt']} box melebihi free dwell {$dw['free_dwell_days']} hr).",
        "• Backlog & Antrean: {$s['unslotted_count']} box menunggu slotting (in_transit/on_rail) | Gate {$s['trucks_at_gate']} di gardu & {$s['trucks_queuing']} terjadwal.",
        "• Cold-Chain Reefer: {$s['reefer_alarm_count']} ALARM dari {$s['reefer_total']} socket aktif.",
        "• Kepatuhan & Integrasi: {$s['customs_hold_count']} kontainer Hold/Red-Lane | {$s['dlq_open_count']} antrean DLQ terbuka.",
        "• Finansial & Gudang LCL: Piutang {$s['billing_unpaid_count']} inv (Rp " . number_format($s['billing_unpaid_idr'], 0, ',', '.') . ") | Rampa D1–D5 aktif " . (int)($s['cfs_ramps_active'] ?? 0) . "/5, kargo siap ambil " . (int)($s['cfs_ready_cargo'] ?? 0) . " partai.",
    ];
    if ($topBn) {
        $lines[] = "• Bottleneck Nomor #1 Saat Ini: [{$topBn['severity']}] {$topBn['area']} — {$topBn['metric']}. Rekomendasi: {$topBn['recommendation']}";
    }
    $actions[] = ['label' => 'Analisis Dwelling Time', 'prompt' => 'Berapa rata-rata dwelling time dan penyebabnya?', 'tone' => 'amber'];
    $actions[] = ['label' => 'Analisis Bottleneck Menyeluruh', 'prompt' => 'Kenapa terjadi bottleneck di terminal dan bagaimana solusinya?', 'tone' => 'rose'];
    if ($s['unslotted_count'] > 0) {
        $actions[] = ['label' => 'Auto-Slot Antrean Transit/Rail', 'prompt' => 'Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal', 'tone' => 'blue'];
    }
    return ['narrative' => implode("\n", $lines), 'suggested_actions' => $actions];
}

function ai_tool_query_snapshot(PDO $pdo, array $args): array {
    $domain = strtolower(trim((string)($args['domain'] ?? 'all')));
    $topic = strtolower(trim((string)($args['topic'] ?? $domain)));
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    $blk = strtoupper(trim((string)($args['block'] ?? '')));
    $sense = ai_agent_sense_snapshot($pdo);

    $out = [
        'ok' => true,
        'domain' => $domain,
        'topic' => $topic,
        'summary' => $sense['summary'],
        'analytics' => $sense['analytics'],
        'thresholds' => $sense['thresholds'],
        'decisions' => $sense['decisions'],
    ];

    if ($ctr !== '') {
        $st = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
        $st->execute([$ctr]);
        $out['container_detail'] = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        $inv = $pdo->prepare("SELECT invoice_number, service_type, total_amount, payment_status FROM billing_invoices WHERE container_number = ? ORDER BY id DESC LIMIT 5");
        $inv->execute([$ctr]);
        $out['container_invoices'] = $inv->fetchAll(PDO::FETCH_ASSOC);

        $ev = $pdo->prepare("SELECT event_type, equipment_id, notes, created_at FROM yard_events WHERE container_number = ? ORDER BY id DESC LIMIT 5");
        $ev->execute([$ctr]);
        $out['container_events'] = $ev->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($blk !== '') {
        $sb = $pdo->prepare("SELECT container_number, cargo_type, size_type, customs_status, bay, `row`, tier, status FROM containers WHERE status = 'in_yard' AND block = ? ORDER BY bay, `row`, tier");
        $sb->execute([$blk]);
        $out['block_containers'] = $sb->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($domain === 'all' || in_array($domain, ['overview', 'dwelling', 'bottleneck'], true)) {
        $out['details'] = $sense['details'];
        $out['unpaid_invoices'] = $pdo->query("SELECT invoice_number, container_number, customer_name, service_type, total_amount, payment_status FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE') ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($domain === 'yard' || $domain === 'yard_capacity') {
        $out['yard_blocks'] = $sense['summary']['yard_blocks'];
        $out['unslotted_containers'] = $sense['details']['unslotted_containers'];
        $out['overstay_containers'] = $sense['details']['overstay_containers'];
    } elseif ($domain === 'gate') {
        $out['active_trucks'] = $sense['details']['active_trucks'];
        $out['preadvice_holds'] = $sense['details']['preadvice_holds'];
    } elseif ($domain === 'rail') {
        $out['trains'] = $sense['details']['trains'];
    } elseif ($domain === 'reefer') {
        $out['reefer_telemetry'] = $sense['details']['reefer_telemetry'];
        $out['reefer_alarms'] = $sense['details']['reefer_alarms'];
    } elseif ($domain === 'cfs') {
        $out['cfs_jobs'] = $sense['details']['cfs_jobs'];
        $out['cfs_pallets'] = $sense['details']['cfs_pallets'];
    } elseif ($domain === 'customs') {
        $out['customs_holds'] = $sense['details']['customs_holds'];
    } elseif ($domain === 'billing') {
        $out['unpaid_invoices'] = $pdo->query("SELECT invoice_number, container_number, customer_name, service_type, total_amount, payment_status FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE') ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($domain === 'dlq') {
        $out['dlq_open'] = $sense['details']['dlq_open'];
        $out['preadvice_holds'] = $sense['details']['preadvice_holds'];
    } elseif ($domain === 'fleet') {
        $out['equipment'] = $pdo->query("SELECT equipment_id, equipment_type, operator_name, status, last_block, fuel_percent FROM equipment ORDER BY equipment_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    $report = ai_agent_build_analytics_report($pdo, $sense, $topic, $out);
    $out['message'] = $report['narrative'];
    $out['suggested_actions'] = $report['suggested_actions'];

    return $out;
}

function ai_tool_auto_slot_or_relocate(PDO $pdo, array $args): array {
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    if ($ctr === '') {
        return ['ok' => false, 'message' => 'container_number wajib diisi untuk auto-slotting/relokasi.'];
    }
    $q = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $q->execute([$ctr]);
    $cur = $q->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        return ['ok' => false, 'message' => "Kontainer {$ctr} tidak ditemukan di basis data."];
    }

    $prefBlk = strtoupper(trim((string)($args['preferred_block'] ?? '')));
    $hasManual = isset($args['target_bay']) && (int)$args['target_bay'] > 0 && $prefBlk !== '';
    if ($hasManual) {
        $bay = max(1, (int)$args['target_bay']);
        $row = max(1, (int)($args['target_row'] ?? 1));
        $tier = max(1, (int)($args['target_tier'] ?? 1));
        $val = yard_validate_slot($pdo, $prefBlk, $bay, $row, $tier, $ctr);
        if (!$val['ok']) {
            return ['ok' => false, 'message' => $val['message']];
        }
        $slot = $val;
        $slot['reason'] = "Slot manual terverifikasi anti-bentrok ({$val['code']}).";
    } else {
        $slot = cidp_recommend_yard_slot($pdo, $cur, $prefBlk !== '' ? $prefBlk : null);
        if (!$slot['ok']) {
            return ['ok' => false, 'message' => $slot['reason'] ?? 'Tidak ada slot yard kosong yang memenuhi syarat.'];
        }
    }

    $fromCoords = trim(($cur['block'] ?: '-') . '-B' . ($cur['bay'] ?: '00') . '-R' . ($cur['row'] ?: '00') . '-T' . ($cur['tier'] ?: '00'));
    $eqId = strtoupper(trim((string)($args['equipment_id'] ?? ($slot['block'] === 'REEFER' ? 'RS-03' : ($slot['block'] === 'E' || $slot['block'] === 'DG' ? 'RS-02' : 'RS-01')))));

    $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE id = ?")
        ->execute([$slot['block'], $slot['bay'], $slot['row'], $slot['tier'], $cur['id']]);
    $pdo->prepare("UPDATE trucks SET status = 'in_yard' WHERE container_number = ? AND status IN ('at_gate','queuing','scheduled')")
        ->execute([$ctr]);
    $pdo->prepare("UPDATE equipment SET status = 'operating', last_block = ?, current_container = NULL, last_updated = NOW() WHERE equipment_id = ?")
        ->execute([$slot['block'], $eqId]);

    $evType = ($cur['status'] === 'in_yard') ? 'AI_YARD_RELOCATE' : 'AI_AUTO_PUTAWAY';
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'AI Agent', 0, ?, NOW())")
        ->execute([
            $evType, $ctr, $eqId,
            $cur['block'], $cur['bay'], $cur['row'], $cur['tier'],
            $slot['block'], $slot['bay'], $slot['row'], $slot['tier'],
            "AI Auto-Slotting ({$eqId}): {$fromCoords} -> {$slot['code']} | {$slot['reason']}",
        ]);

    cidp_invalidate_live_twin_cache();
    return [
        'ok' => true,
        'container_number' => $ctr,
        'from' => $fromCoords,
        'to' => $slot['code'],
        'equipment_id' => $eqId,
        'message' => "Kontainer {$ctr} berhasil ditempatkan di {$slot['code']} menggunakan {$eqId} ({$slot['reason']}).",
    ];
}

function ai_tool_batch_putaway_unslotted(PDO $pdo, array $args): array {
    $limit = max(1, min(10, (int)($args['limit'] ?? 5)));
    $prefBlk = strtoupper(trim((string)($args['preferred_block'] ?? '')));
    $rows = $pdo->query("SELECT container_number FROM containers
        WHERE status IN ('in_transit','on_rail') OR (status = 'in_yard' AND (block IS NULL OR block = '' OR bay IS NULL))
        ORDER BY id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_COLUMN);

    if (empty($rows)) {
        return ['ok' => true, 'slotted_count' => 0, 'items' => [], 'message' => 'Seluruh kontainer in-transit/on-rail sudah memiliki slot Container Yard.'];
    }
    $done = [];
    foreach ($rows as $ctr) {
        $res = ai_tool_auto_slot_or_relocate($pdo, ['container_number' => $ctr, 'preferred_block' => $prefBlk]);
        if (!empty($res['ok'])) {
            $done[] = ['container' => $ctr, 'slot' => $res['to'], 'equipment' => $res['equipment_id']];
        }
    }
    return [
        'ok' => true,
        'slotted_count' => count($done),
        'items' => $done,
        'message' => count($done) . ' kontainer unslotted berhasil di-auto-slot ke Container Yard.',
    ];
}

function ai_tool_create_preadvice(PDO $pdo, array $args): array {
    $plate = strtoupper(trim((string)($args['truck_plate'] ?? '')));
    if ($plate === '') {
        $plate = 'B ' . mt_rand(9001, 9998) . ' ' . chr(mt_rand(65, 90)) . chr(mt_rand(65, 90)) . chr(mt_rand(65, 90));
    }
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    if ($ctr === '' || !iso6346_valid($ctr)) {
        $ctr = ai_agent_generate_iso6346('CIDU');
    }
    $jobType = (($args['job_type'] ?? 'drop_off') === 'pick_up') ? 'pick_up' : 'drop_off';
    $cargo = in_array(strtolower((string)($args['cargo_type'] ?? 'dry')), ['dry', 'reefer', 'dg', 'empty'], true)
        ? strtolower((string)$args['cargo_type']) : 'dry';
    $targetBlk = strtoupper(trim((string)($args['target_block'] ?? ($cargo === 'reefer' ? 'REEFER' : ($cargo === 'dg' ? 'DG' : ($cargo === 'empty' ? 'EMPTY' : 'A'))))));
    $weight = max(2500.0, (float)($args['declared_weight_kg'] ?? ($cargo === 'empty' ? 3850.0 : 24800.0)));
    $driver = trim((string)($args['driver_name'] ?? 'Ahmad Fauzi'));
    $company = trim((string)($args['company'] ?? 'PT Samudra Logistik Intermodal'));
    $pgCode = 'PA-' . date('Ymd') . '-' . str_pad((string)mt_rand(100, 999), 3, '0', STR_PAD_LEFT);
    $doNo = 'DO-AI-' . date('mdHi');
    $rfid = 'UHF-' . substr(md5($ctr . $plate), 0, 8);

    $pdo->prepare("INSERT INTO preadvice (pre_gate_code, truck_plate, rfid_tag, driver_name, company, job_type, do_number, container_number, iso_code, size_type, cargo_type, owner_company, target_block, eta, status, source, declared_weight_kg, resolution_status)
        VALUES (?,?,?,?,?,?,?,?, '45G1', '40FT HIGH CUBE', ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), 'SCHEDULED', 'AI-EDI-940', ?, 'NONE')")
        ->execute([$pgCode, $plate, $rfid, $driver, $company, $jobType, $doNo, $ctr, $cargo, $company, $targetBlk, $weight]);

    $existsC = $pdo->prepare("SELECT id FROM containers WHERE container_number = ? LIMIT 1");
    $existsC->execute([$ctr]);
    if (!$existsC->fetchColumn()) {
        $pdo->prepare("INSERT INTO containers (container_number, iso_code, size_type, cargo_type, rfid_tag, gross_weight_kg, owner_company, customs_status, status)
            VALUES (?, '45G1', '40FT HIGH CUBE', ?, ?, ?, ?, 'SPPB_CLEARED', 'expected')")
            ->execute([$ctr, $cargo, $rfid, $weight, $company]);
    }

    $existsT = $pdo->prepare("SELECT id FROM trucks WHERE license_plate = ? AND status IN ('scheduled','queuing','at_gate') LIMIT 1");
    $existsT->execute([$plate]);
    if (!$existsT->fetchColumn()) {
        $lane = cidp_pick_gate_lane($pdo, 'IN', ['cargo_type' => $cargo, 'job_type' => $jobType, 'target_block' => $targetBlk]);
        $pdo->prepare("INSERT INTO trucks (license_plate, rfid_tag, driver_name, company, job_type, container_number, target_block, do_number, weight_gross, status, gate_lane)
            VALUES (?,?,?,?,?,?,?,?,?,'scheduled',?)")
            ->execute([$plate, $rfid, $driver, $company, $jobType, $ctr, $targetBlk, $doNo, $weight, $lane]);
    }

    cidp_invalidate_live_twin_cache();
    return [
        'ok' => true,
        'pre_gate_code' => $pgCode,
        'container_number' => $ctr,
        'truck_plate' => $plate,
        'cargo_type' => $cargo,
        'target_block' => $targetBlk,
        'message' => "Pre-Advice {$pgCode} dibuat: Kontainer {$ctr} ({$cargo}, {$weight} kg) & Truk {$plate} siap menuju Blok {$targetBlk}.",
    ];
}

function ai_tool_trigger_gate_or_rebalance(PDO $pdo, array $args): array {
    $mode = strtolower(trim((string)($args['action_mode'] ?? 'rebalance_queue')));
    $plate = strtoupper(trim((string)($args['license_plate'] ?? '')));
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));

    if ($mode === 'rebalance_queue') {
        $rows = $pdo->query("SELECT id, license_plate, container_number, job_type, target_block, gate_lane
            FROM trucks WHERE status IN ('scheduled','queuing','at_gate') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $reassigned = [];
        foreach ($rows as $t) {
            $lane = cidp_pick_gate_lane($pdo, 'IN', ['job_type' => $t['job_type'], 'target_block' => $t['target_block']]);
            if ($lane !== ($t['gate_lane'] ?? '')) {
                $pdo->prepare("UPDATE trucks SET gate_lane = ? WHERE id = ?")->execute([$lane, $t['id']]);
                $reassigned[] = "{$t['license_plate']} -> {$lane}";
            }
        }
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, notes, created_at)
            VALUES ('AI_GATE_REBALANCE', ?, 'GATE-PLAZA', ?, NOW())")
            ->execute([$ctr ?: null, 'AI Load-Balancing Gate 6-In: ' . (empty($reassigned) ? 'Seluruh jalur sudah optimal' : implode(', ', $reassigned))]);
        cidp_invalidate_live_twin_cache();
        return [
            'ok' => true,
            'reassigned_count' => count($reassigned),
            'changes' => $reassigned,
            'message' => empty($reassigned)
                ? 'Distribusi antrean 6 Gate-In sudah seimbang sesuai beban jalur.'
                : 'Berhasil menyeimbangkan jalur Gate: ' . implode(', ', $reassigned),
        ];
    }

    if ($mode === 'gate_out') {
        if (!function_exists('cidp_evaluate_gate_out_clearance') && is_file(__DIR__ . '/dryport_flow_engine.php')) {
            require_once __DIR__ . '/dryport_flow_engine.php';
        }
        if ($ctr === '' && $plate !== '') {
            $st = $pdo->prepare("SELECT container_number FROM trucks WHERE license_plate = ? ORDER BY id DESC LIMIT 1");
            $st->execute([$plate]);
            $ctr = (string)($st->fetchColumn() ?: '');
        }
        if ($ctr === '' && $plate === '') {
            $ctr = (string)($pdo->query("SELECT container_number FROM containers WHERE status = 'in_yard' AND customs_status = 'SPPB_CLEARED' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '');
        }
        if ($ctr === '' && $plate === '') {
            return ['ok' => false, 'message' => 'Tidak ada truk atau kontainer siap Gate-Out yang ditemukan.'];
        }
        $evalAiOut = cidp_evaluate_gate_out_clearance($pdo, [
            'truck_plate'      => $plate,
            'container_number' => $ctr,
            'check_approval'   => true,
        ]);
        if (!$evalAiOut['allowed']) {
            return ['ok' => false, 'blocked_reason' => $evalAiOut['blocked_reason'], 'message' => 'Interlock Gate-Out aktif: ' . implode(' • ', $evalAiOut['reasons'])];
        }
        $c = null;
        if ($ctr !== '') {
            $cRow = $pdo->prepare("SELECT id, customs_status, cargo_type, block FROM containers WHERE container_number = ? LIMIT 1");
            $cRow->execute([$ctr]);
            $c = $cRow->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$c) {
                return ['ok' => false, 'message' => "Kontainer {$ctr} tidak ditemukan."];
            }
            if ($c['customs_status'] !== 'SPPB_CLEARED') {
                return ['ok' => false, 'message' => "Interlock Gate-Out aktif: {$ctr} berstatus pabean '{$c['customs_status']}' (wajib SPPB_CLEARED)."];
            }
        }
        $outLane = cidp_pick_gate_lane($pdo, 'OUT', ['cargo_type' => $c['cargo_type'] ?? 'empty', 'target_block' => $c['block'] ?? 'EMPTY']);
        if ($c) {
            $pdo->prepare("UPDATE containers SET status = 'gate_out', gate_out_time = NOW(), block = NULL, bay = NULL, `row` = NULL, tier = NULL WHERE id = ?")->execute([$c['id']]);
        }
        if ($plate !== '') {
            $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW() WHERE license_plate = ? AND status <> 'gate_out'")->execute([$outLane, $plate]);
        } else {
            $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW() WHERE container_number = ? AND status != 'gate_out'")->execute([$outLane, $ctr]);
        }
        $refLog = $ctr !== '' ? $ctr : ($evalAiOut['primary_container'] ?: '-');
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, notes, created_at) VALUES ('AI_GATE_OUT', ?, ?, ?, NOW())")
            ->execute([$refLog, $outLane, "Gate-Out otonom lolos tagihan lunas & persetujuan Gate-Out via {$outLane}"]);
        cidp_invalidate_live_twin_cache();
        return [
            'ok' => true,
            'container_number' => $refLog,
            'truck_plate' => $plate ?: ($evalAiOut['license_plate'] ?: '-'),
            'gate_out_lane' => $outLane,
            'message' => ($ctr !== '' ? "Kontainer {$ctr}" : "Armada {$plate}") . " sukses Gate-Out via jalur {$outLane} (Tagihan Lunas & Disetujui).",
        ];
    }

    // Default: gate_in
    $trk = null;
    if ($plate !== '') {
        $st = $pdo->prepare("SELECT * FROM trucks WHERE license_plate = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$plate]);
        $trk = $st->fetch(PDO::FETCH_ASSOC);
    } elseif ($ctr !== '') {
        $st = $pdo->prepare("SELECT * FROM trucks WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$ctr]);
        $trk = $st->fetch(PDO::FETCH_ASSOC);
    } else {
        $trk = $pdo->query("SELECT * FROM trucks WHERE status IN ('scheduled','queuing') ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }

    if (!$trk) {
        return ['ok' => false, 'message' => 'Tidak ada truk scheduled/queuing untuk diproses Gate-In. Buat Pre-Advice terlebih dahulu.'];
    }
    $lane = !empty($args['lane'])
        ? cidp_normalize_gate_lane((string)$args['lane'], 'IN')
        : cidp_pick_gate_lane($pdo, 'IN', ['job_type' => $trk['job_type'], 'target_block' => $trk['target_block']]);
    $weight = isset($args['weight_kg']) ? (float)$args['weight_kg'] : max(4000.0, (float)($trk['weight_gross'] ?: 25400.0));

    $pdo->prepare("UPDATE trucks SET status = 'at_gate', gate_lane = ?, weight_gross = ?, gate_in_time = NOW() WHERE id = ?")
        ->execute([$lane, $weight, $trk['id']]);
    if (!empty($trk['container_number'])) {
        $pdo->prepare("UPDATE containers SET status = 'in_transit', gross_weight_kg = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ? AND status = 'expected'")
            ->execute([$weight, $trk['container_number']]);
        $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW(), actual_weight_kg = ? WHERE container_number = ? AND status = 'SCHEDULED'")
            ->execute([$weight, $trk['container_number']]);
    }
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, notes, created_at) VALUES ('AI_GATE_IN', ?, ?, ?, NOW())")
        ->execute([$trk['container_number'] ?: null, $lane, "ANPR & VGM Gate-In otomatis untuk {$trk['license_plate']} ({$weight} kg) di {$lane}"]);
    cidp_invalidate_live_twin_cache();

    return [
        'ok' => true,
        'license_plate' => $trk['license_plate'],
        'container_number' => $trk['container_number'],
        'gate_lane' => $lane,
        'weight_kg' => $weight,
        'message' => "Truk {$trk['license_plate']} ({$trk['container_number']}) masuk melalui {$lane} dengan VGM {$weight} kg.",
    ];
}

function ai_tool_manage_rail(PDO $pdo, array $args): array {
    $op = strtolower(trim((string)($args['operation'] ?? 'load_outbound')));
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    $limit = max(1, min(6, (int)($args['limit'] ?? 2)));
    $trainCodeArg = trim((string)($args['train_code'] ?? ''));

    if ($op === 'inspect_axle') {
        $th = cidp_get_thresholds($pdo);
        $expectedAxles = (int)($th['rail_expected_axles'] ?? 126);
        $tCode = $trainCodeArg !== '' ? $trainCodeArg : 'KA 2518';
        $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, notes, created_at) VALUES ('RAIL_AXLE_COUNTER', 'FRAUSCHER-RSR180', ?, NOW())")
            ->execute(["Frauscher RSR180 check {$tCode}: {$expectedAxles} gandar terkonfirmasi normal (0 missed axle)."]);
        return [
            'ok' => true,
            'train_code' => $tCode,
            'axles_detected' => $expectedAxles,
            'message' => "Verifikasi Frauscher Axle Counter {$tCode}: {$expectedAxles} gandar normal, siding siap operasi.",
        ];
    }

    if ($op === 'unload_inbound') {
        $train = $pdo->query("SELECT * FROM trains WHERE train_code LIKE '%2518%' OR status IN ('arrived','unloading') ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $candidates = $ctr !== ''
            ? $pdo->query("SELECT * FROM containers WHERE container_number = " . $pdo->quote($ctr) . " LIMIT 1")->fetchAll(PDO::FETCH_ASSOC)
            : $pdo->query("SELECT * FROM containers WHERE status = 'on_rail' ORDER BY id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);

        if (empty($candidates)) {
            return ['ok' => true, 'unloaded_count' => 0, 'message' => 'Tidak ada kontainer berstatus on_rail yang menunggu pembongkaran dari KA 2518.'];
        }
        $moved = [];
        foreach ($candidates as $c) {
            $slot = cidp_recommend_yard_slot($pdo, $c, 'D');
            $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE id = ?")
                ->execute([$slot['block'], $slot['bay'], $slot['row'], $slot['tier'], $c['id']]);
            if ($train) {
                $pdo->prepare("UPDATE trains SET loaded_wagons = GREATEST(0, loaded_wagons - 1), status = 'unloading' WHERE id = ?")->execute([$train['id']]);
            }
            $inv = accrue_billing($pdo, $c['container_number'], 'Lo-Lo Rail Unloading Siding', 'lolo_amount', 650000);
            $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at)
                VALUES ('RAIL_UNLOADING', ?, 'RTG-01', ?, ?, ?, ?, 'AI Agent', 650000, ?, NOW())")
                ->execute([$c['container_number'], $slot['block'], $slot['bay'], $slot['row'], $slot['tier'], "Bongkar kereta ke {$slot['code']} | Invoice {$inv}"]);
            $moved[] = "{$c['container_number']} -> {$slot['code']}";
        }
        cidp_invalidate_live_twin_cache();
        return [
            'ok' => true,
            'unloaded_count' => count($moved),
            'items' => $moved,
            'message' => count($moved) . ' kontainer inbound dibongkar dari siding kereta ke Blok D: ' . implode(', ', $moved),
        ];
    }

    // Default: load_outbound onto KA 2519
    $train = $pdo->query("SELECT * FROM trains WHERE train_code LIKE '%2519%' OR status = 'loading' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $candidates = $ctr !== ''
        ? $pdo->query("SELECT * FROM containers WHERE container_number = " . $pdo->quote($ctr) . " LIMIT 1")->fetchAll(PDO::FETCH_ASSOC)
        : $pdo->query("SELECT * FROM containers WHERE status = 'in_yard' AND customs_status = 'SPPB_CLEARED' ORDER BY id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($candidates)) {
        return ['ok' => false, 'message' => 'Tidak ada kontainer in_yard berstatus SPPB_CLEARED yang siap dimuat ke kereta ekspor.'];
    }
    $loaded = [];
    foreach ($candidates as $c) {
        if ($c['customs_status'] !== 'SPPB_CLEARED') {
            continue;
        }
        $pdo->prepare("UPDATE containers SET status = 'on_rail', block = 'RAIL', bay = NULL, `row` = NULL, tier = NULL WHERE id = ?")->execute([$c['id']]);
        if ($train) {
            $pdo->prepare("UPDATE trains SET loaded_wagons = LEAST(total_wagons, loaded_wagons + 1), status = 'loading' WHERE id = ?")->execute([$train['id']]);
        }
        $inv = accrue_billing($pdo, $c['container_number'], 'Intermodal Rail Loading KA 2519', 'lolo_amount', 750000);
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, to_block, operator_name, billable_amount, notes, created_at)
            VALUES ('RAIL_LOADING', ?, 'RTG-01', ?, 'RAIL', 'AI Agent', 750000, ?, NOW())")
            ->execute([$c['container_number'], $c['block'] ?: 'A', "Muat ekspor SPPB_CLEARED ke KA 2519 via RTG-01 | Invoice {$inv}"]);
        $loaded[] = $c['container_number'];
    }
    if (empty($loaded)) {
        return ['ok' => false, 'message' => "Kontainer {$ctr} belum berstatus SPPB_CLEARED sehingga dilarang dimuat ke gerbong kereta."];
    }
    cidp_invalidate_live_twin_cache();
    return [
        'ok' => true,
        'train_code' => $train['train_code'] ?? 'KA 2519',
        'loaded_count' => count($loaded),
        'containers' => $loaded,
        'message' => count($loaded) . ' kontainer SPPB_CLEARED dimuat ke ' . ($train['train_code'] ?? 'KA 2519') . ': ' . implode(', ', $loaded),
    ];
}

function ai_tool_rescue_reefer(PDO $pdo, array $args): array {
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    $mode = strtolower(trim((string)($args['action_mode'] ?? 'stabilize_and_dispatch')));
    $targetTemp = isset($args['target_set_temp_c']) ? (float)$args['target_set_temp_c'] : null;

    if ($ctr !== '') {
        $st = $pdo->prepare("SELECT * FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$ctr]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            // Create initial stabilized reading for a reefer container if present in containers
            $setT = $targetTemp ?? -18.0;
            $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at)
                VALUES (?, 'RF-AUTO', ?, ?, 6.80, 'NORMAL', NOW())")->execute([$ctr, $setT, $setT]);
            $targets = [['container_number' => $ctr, 'socket_id' => 'RF-AUTO', 'set_temp_c' => $setT, 'supply_temp_c' => $setT]];
        } else {
            $targets = [$row];
        }
    } else {
        $targets = $pdo->query("SELECT rt.*
            FROM reefer_telemetry rt
            INNER JOIN (SELECT container_number, MAX(id) mid FROM reefer_telemetry GROUP BY container_number) m ON rt.id = m.mid
            WHERE rt.status = 'ALARM' ORDER BY rt.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    if (empty($targets)) {
        return [
            'ok' => true,
            'rescued_count' => 0,
            'message' => 'Tidak ada unit Reefer dalam kondisi ALARM saat ini; seluruh rantai dingin terpantau stabil.',
        ];
    }

    $rescued = [];
    foreach ($targets as $rf) {
        $newSet = $targetTemp ?? (float)($rf['set_temp_c'] ?? -18.0);
        $stableSupply = round($newSet + 0.2, 1);
        $socket = $rf['socket_id'] ?: 'RF-01';

        $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at)
            VALUES (?, ?, ?, ?, 7.20, 'NORMAL', NOW())")
            ->execute([$rf['container_number'], $socket, $newSet, $stableSupply]);

        $note = $mode === 'trigger_genset_backup'
            ? "ATS Genset Backup (1500kVA) aktif <7d & RS-03 dikirim ke {$socket}: {$rf['container_number']} dipulihkan dari {$rf['supply_temp_c']}°C -> {$stableSupply}°C"
            : "Cold Chain Rescue AI & RS-03 ke {$socket}: setpoint {$newSet}°C, supply stabil {$stableSupply}°C (sebelumnya {$rf['supply_temp_c']}°C)";

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, created_at)
            VALUES ('AI_REEFER_RESCUE', ?, 'RS-03', 'REEFER', 'AI Cold-Chain Agent', ?, NOW())")
            ->execute([$rf['container_number'], $note]);

        $rescued[] = "{$rf['container_number']} ({$rf['supply_temp_c']}°C -> {$stableSupply}°C)";
    }

    $pdo->prepare("UPDATE equipment SET status = 'operating', last_block = 'REEFER', last_updated = NOW() WHERE equipment_id = 'RS-03'")->execute();
    cidp_invalidate_live_twin_cache();

    return [
        'ok' => true,
        'rescued_count' => count($rescued),
        'units' => $rescued,
        'message' => 'Penyelamatan Cold Chain selesai (' . count($rescued) . ' unit): ' . implode(', ', $rescued) . '. Teknisi + RS-03 disiagakan & log HACCP/ATS tersimpan.',
    ];
}

function ai_tool_manage_customs(PDO $pdo, array $args): array {
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    if ($ctr === '') {
        $ctr = (string)($pdo->query("SELECT container_number FROM containers WHERE status != 'gate_out' AND customs_status IN ('RED_LANE_CHECK','DOC_HOLD','AWAITING_CLEARANCE') ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '');
    }
    if ($ctr === '') {
        return ['ok' => false, 'message' => 'Target container_number tidak ditemukan untuk aksi Bea Cukai.'];
    }
    $q = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $q->execute([$ctr]);
    $cur = $q->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        return ['ok' => false, 'message' => "Kontainer {$ctr} tidak ditemukan di basis data."];
    }

    $newStatus = ai_agent_normalize_customs((string)($args['new_status'] ?? 'SPPB_CLEARED'));
    $oldStatus = (string)$cur['customs_status'];
    $isolateE = isset($args['isolate_block_e']) ? (bool)$args['isolate_block_e'] : in_array($newStatus, ['RED_LANE_CHECK', 'DOC_HOLD'], true);
    $xrayNote = trim((string)($args['xray_note'] ?? ''));

    $movedSlot = null;
    if ($isolateE && $cur['status'] === 'in_yard' && $cur['block'] !== 'E') {
        $slot = cidp_recommend_yard_slot($pdo, $cur, 'E');
        $pdo->prepare("UPDATE containers SET customs_status = ?, block = ?, bay = ?, `row` = ?, tier = ? WHERE id = ?")
            ->execute([$newStatus, $slot['block'], $slot['bay'], $slot['row'], $slot['tier'], $cur['id']]);
        $movedSlot = $slot['code'];
    } else {
        $pdo->prepare("UPDATE containers SET customs_status = ? WHERE id = ?")->execute([$newStatus, $cur['id']]);
    }

    $note = "CEISA/Pabean AI update {$ctr}: {$oldStatus} -> {$newStatus}"
        . ($movedSlot ? " | Isolasi ke {$movedSlot}" : '')
        . ($xrayNote !== '' ? " | {$xrayNote}" : '');
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, created_at)
        VALUES ('AI_CUSTOMS_CEISA', ?, 'CEISA-XRAY', ?, 'AI Customs Agent', ?, NOW())")
        ->execute([$ctr, $movedSlot ? 'E' : ($cur['block'] ?: 'E'), $note]);

    cidp_invalidate_live_twin_cache();
    return [
        'ok' => true,
        'container_number' => $ctr,
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'isolated_slot' => $movedSlot,
        'message' => "Status pabean {$ctr} diubah {$oldStatus} -> {$newStatus}" . ($movedSlot ? " dan diisolasi ke {$movedSlot}." : '.'),
    ];
}

function ai_tool_manage_cfs(PDO $pdo, array $args): array {
    $op = strtolower(trim((string)($args['operation'] ?? 'allocate_putaway')));
    $sscc = trim((string)($args['pallet_sscc'] ?? ''));
    $ctr = strtoupper(trim((string)($args['container_number'] ?? 'ONEU6612988')));

    if ($op === 'dispatch_cleared') {
        if ($sscc !== '') {
            $pallets = $pdo->prepare("SELECT * FROM cfs_pallets WHERE pallet_sscc = ? AND customs_status = 'CLEARED' LIMIT 1");
            $pallets->execute([$sscc]);
            $rows = $pallets->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $pdo->query("SELECT * FROM cfs_pallets WHERE status IN ('IN_RACK','STAGING_OUT') AND customs_status = 'CLEARED' ORDER BY id ASC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
        }
        if (empty($rows)) {
            return ['ok' => true, 'dispatched_count' => 0, 'message' => 'Tidak ada kargo LCL berstatus CLEARED yang siap diambil di lantai staging CFS.'];
        }
        $codes = [];
        foreach ($rows as $p) {
            $pdo->prepare("UPDATE cfs_pallets SET status = 'DISPATCHED' WHERE id = ?")->execute([$p['id']]);
            $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, notes, created_at) VALUES ('CFS_PALLET_OUT', ?, 'FL-04', ?, NOW())")
                ->execute([$p['container_origin'] ?: $ctr, "AI Dispatch palet SSCC {$p['pallet_sscc']} dari {$p['rack_location']}"]);
            $codes[] = $p['pallet_sscc'];
        }
        cfs_sync_master_lokasi($pdo);
        cidp_invalidate_live_twin_cache();
        return [
            'ok' => true,
            'dispatched_count' => count($codes),
            'pallets' => $codes,
            'message' => count($codes) . ' palet CLEARED berhasil dikeluarkan dari gudang CFS: ' . implode(', ', $codes),
        ];
    }

    if ($op === 'complete_jobs') {
        $affected = $pdo->exec("UPDATE cfs_jobs SET status = 'COMPLETED', completed_time = NOW() WHERE status IN ('IN_PROGRESS','PENDING')");
        return [
            'ok' => true,
            'completed_jobs' => (int)$affected,
            'message' => "{$affected} pekerjaan stripping/stuffing CFS ditandai COMPLETED.",
        ];
    }

    if ($op === 'relocate_pallet' && $sscc !== '') {
        $newRack = ai_cfs_allocate_rack($pdo, $args['target_rack'] ?? null);
        $pdo->prepare("UPDATE cfs_pallets SET rack_location = ? WHERE pallet_sscc = ?")->execute([$newRack, $sscc]);
        cfs_sync_master_lokasi($pdo);
        $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, notes, created_at) VALUES ('CFS_PALLET_RELOC', 'FL-04', ?, NOW())")
            ->execute(["AI WMS relokasi SSCC {$sscc} -> {$newRack}"]);
        return ['ok' => true, 'pallet_sscc' => $sscc, 'rack_location' => $newRack, 'message' => "Palet {$sscc} dipindahkan ke {$newRack}."];
    }

    // Default: allocate_putaway
    $rackCode = ai_cfs_allocate_rack($pdo, $args['target_rack'] ?? null);
    $commodity = trim((string)($args['commodity_name'] ?? 'Kargo LCL Konsolidasi AI'));
    $base17 = '0018991200' . str_pad((string)mt_rand(1000000, 9999999), 7, '0', STR_PAD_LEFT);
    $newSscc = $base17 . gs1_check_digit($base17);

    $pdo->prepare("INSERT INTO cfs_pallets (pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date)
        VALUES (?, ?, ?, 'PT Mitra Logistik Nusantara', 'general', 20, 480.00, 1.40, ?, 'SPPB-CEISA', 'CLEARED', 'IN_RACK', NOW())")
        ->execute([$newSscc, $ctr, $commodity, $rackCode]);
    accrue_billing($pdo, $ctr, "CFS Putaway AI ({$newSscc})", 'cfs_amount', 35000);
    cfs_sync_master_lokasi($pdo);
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, notes, billable_amount, created_at) VALUES ('CFS_PALLET_IN', ?, 'FL-04', ?, 35000, NOW())")
        ->execute([$ctr, "AI Putaway SSCC {$newSscc} ke lantai staging Gudang LCL"]);
    cidp_invalidate_live_twin_cache();

    return [
        'ok' => true,
        'pallet_sscc' => $newSscc,
        'rack_location' => $rackCode,
        'message' => "Kargo SSCC-18 baru ({$newSscc}) dicatat ke lantai staging Gudang LCL oleh FL-04.",
    ];
}

function ai_tool_manage_billing(PDO $pdo, array $args): array {
    $op = strtolower(trim((string)($args['operation'] ?? 'scan_overstay_and_bill')));
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    $invNo = strtoupper(trim((string)($args['invoice_number'] ?? '')));

    if ($op === 'list_unpaid') {
        $rows = $pdo->query("SELECT invoice_number, container_number, customer_name, service_type, total_amount, payment_status FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE') ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        $sum = array_sum(array_map(static fn($r) => (float)$r['total_amount'], $rows));
        return ['ok' => true, 'count' => count($rows), 'total_idr' => $sum, 'invoices' => $rows, 'message' => count($rows) . ' invoice belum lunas senilai Rp ' . number_format($sum, 0, ',', '.')];
    }

    if ($op === 'mark_paid') {
        $method = trim((string)($args['payment_method'] ?? 'Mandiri H2H VA (AI Settlement)'));
        if ($invNo !== '') {
            $st = $pdo->prepare("SELECT * FROM billing_invoices WHERE invoice_number = ? LIMIT 1");
            $st->execute([$invNo]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($ctr !== '') {
            $st = $pdo->prepare("SELECT * FROM billing_invoices WHERE container_number = ? AND payment_status IN ('PENDING','OVERDUE')");
            $st->execute([$ctr]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $pdo->query("SELECT * FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE') ORDER BY id ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        }
        if (empty($rows)) {
            return ['ok' => false, 'message' => 'Tidak ada tagihan PENDING/OVERDUE yang cocok untuk dilunasi.'];
        }
        $paidTotal = 0.0;
        $paidList = [];
        foreach ($rows as $r) {
            $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', payment_method = ?, paid_at = NOW() WHERE id = ?")
                ->execute([$method, $r['id']]);
            $paidTotal += (float)$r['total_amount'];
            $paidList[] = $r['invoice_number'];
        }
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, billable_amount, notes, created_at) VALUES ('AI_BILLING_PAID', ?, 'ODOO-ERP', ?, ?, NOW())")
            ->execute([$ctr ?: ($rows[0]['container_number'] ?? null), $paidTotal, 'Pelunasan invoice: ' . implode(', ', $paidList)]);
        return [
            'ok' => true,
            'paid_count' => count($paidList),
            'paid_invoices' => $paidList,
            'total_paid_idr' => $paidTotal,
            'message' => count($paidList) . ' invoice dilunasi (Rp ' . number_format($paidTotal, 0, ',', '.') . '): ' . implode(', ', $paidList),
        ];
    }

    if ($op === 'create_invoice') {
        if ($ctr === '') {
            $ctr = (string)($pdo->query("SELECT container_number FROM containers WHERE status = 'in_yard' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 'MSKU9821450');
        }
        $amt = max(50000.0, (float)($args['amount_idr'] ?? 450000.0));
        $svc = trim((string)($args['service_type'] ?? 'Penumpukan & Jasa Terminal (AI)'));
        $newInv = accrue_billing($pdo, $ctr, $svc, 'storage_amount', $amt);
        return [
            'ok' => true,
            'invoice_number' => $newInv,
            'container_number' => $ctr,
            'amount_idr' => $amt,
            'message' => "Invoice {$newInv} diterbitkan untuk {$ctr} ({$svc}) sebesar Rp " . number_format($amt, 0, ',', '.'),
        ];
    }

    // Default: scan_overstay_and_bill
    $th = cidp_get_thresholds($pdo);
    $freeDwell = max(1, (int)($th['free_dwell_days'] ?? 3));
    $overstays = $pdo->query("SELECT container_number, TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) AS dwell_days
        FROM containers
        WHERE status = 'in_yard'
          AND TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) > {$freeDwell}
        ORDER BY dwell_days DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($overstays)) {
        return ['ok' => true, 'billed_count' => 0, 'message' => "Tidak ditemukan kontainer overstay melebihi batas Free Dwell {$freeDwell} hari."];
    }
    $created = [];
    $totalAmt = 0.0;
    foreach ($overstays as $o) {
        $extraDays = max(1, (int)$o['dwell_days'] - $freeDwell);
        $fee = $extraDays * 175000.0;
        $inv = accrue_billing($pdo, $o['container_number'], "Demurrage Overstay ({$extraDays} hr > Free {$freeDwell} hr)", 'storage_amount', $fee);
        $created[] = "{$o['container_number']}: {$inv} (Rp " . number_format($fee, 0, ',', '.') . ')';
        $totalAmt += $fee;
    }
    return [
        'ok' => true,
        'billed_count' => count($created),
        'total_idr' => $totalAmt,
        'items' => $created,
        'message' => count($created) . ' invoice demurrage overstay diterbitkan (total Rp ' . number_format($totalAmt, 0, ',', '.') . '): ' . implode(' | ', $created),
    ];
}

function ai_tool_resolve_dlq(PDO $pdo, array $args): array {
    $res = strtoupper(trim((string)($args['resolution'] ?? 'RESOLVED')));
    if (!in_array($res, ['RESOLVED', 'OVERRIDDEN_APPROVED', 'DISCARDED'], true)) {
        $res = 'RESOLVED';
    }
    $id = isset($args['id']) ? (int)$args['id'] : 0;
    $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
    $notes = trim((string)($args['notes'] ?? 'Diverifikasi & diselesaikan oleh AI Control Tower'));
    $baNo = 'BA-AI-' . date('Ymd-His');

    if ($id > 0) {
        $st = $pdo->prepare("SELECT * FROM integration_dlq WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($ctr !== '') {
        $st = $pdo->prepare("SELECT * FROM integration_dlq WHERE container_number = ? AND status IN ('QUARANTINED','BUFFERED')");
        $st->execute([$ctr]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = $pdo->query("SELECT * FROM integration_dlq WHERE status IN ('QUARANTINED','BUFFERED') ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    }

    $dlqStatus = ($res === 'DISCARDED') ? 'DISCARDED' : 'RESOLVED';
    $resolvedCount = 0;
    foreach ($rows as $r) {
        $pdo->prepare("UPDATE integration_dlq SET status = ?, resolution_action = ?, resolution_notes = ?, ba_number = ?, resolved_at = NOW() WHERE id = ?")
            ->execute([$dlqStatus, $res, $notes, $baNo, $r['id']]);
        if (!empty($r['container_number'])) {
            $paStatus = ($res === 'DISCARDED') ? 'REJECTED' : 'ARRIVED';
            $paRes = ($res === 'OVERRIDDEN_APPROVED') ? 'OVERRIDDEN_APPROVED' : ($res === 'DISCARDED' ? 'REJECTED_TURNBACK' : 'NONE');
            $pdo->prepare("UPDATE preadvice SET status = ?, resolution_status = ?, resolution_notes = ?, ba_number = ? WHERE container_number = ? AND status = 'HOLD_ANOMALY'")
                ->execute([$paStatus, $paRes, $notes, $baNo, $r['container_number']]);
        }
        $resolvedCount++;
    }

    // Also clear standalone HOLD_ANOMALY preadvice if DLQ was empty
    if ($resolvedCount === 0) {
        $paSql = "UPDATE preadvice SET status = ?, resolution_status = ?, resolution_notes = ?, ba_number = ? WHERE status = 'HOLD_ANOMALY'" . ($ctr !== '' ? " AND container_number = " . $pdo->quote($ctr) : "");
        $stPa = $pdo->prepare($paSql);
        $stPa->execute([
            $res === 'DISCARDED' ? 'REJECTED' : 'ARRIVED',
            $res === 'OVERRIDDEN_APPROVED' ? 'OVERRIDDEN_APPROVED' : 'NONE',
            $notes,
            $baNo,
        ]);
        $resolvedCount = $stPa->rowCount();
    }

    return [
        'ok' => true,
        'resolved_count' => $resolvedCount,
        'resolution' => $res,
        'ba_number' => $baNo,
        'message' => $resolvedCount > 0
            ? "{$resolvedCount} antrean DLQ/anomali Gate diselesaikan ({$res}, No. {$baNo})."
            : 'Tidak ada antrean anomali DLQ terbuka saat ini.',
    ];
}

function ai_tool_update_thresholds(PDO $pdo, array $args): array {
    $updates = isset($args['updates']) && is_array($args['updates']) ? $args['updates'] : [];
    if (empty($updates)) {
        return ['ok' => false, 'message' => 'Parameter updates kosong; sebutkan threshold yang ingin dikalibrasi.'];
    }
    $saved = cidp_save_thresholds($pdo, $updates);
    $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, notes, created_at) VALUES ('AI_THRESHOLD_CALIBRATION', 'SYSTEM-POLICY', ?, NOW())")
        ->execute(['Kalibrasi ambang batas AI: ' . json_encode($updates, JSON_UNESCAPED_UNICODE)]);
    return [
        'ok' => true,
        'updated_keys' => array_keys($updates),
        'thresholds' => $saved,
        'message' => 'Ambang batas perangkat keras & kebijakan diperbarui: ' . json_encode($updates, JSON_UNESCAPED_UNICODE),
    ];
}

function ai_tool_search_google_web(PDO $pdo, array $args): array {
    $query = trim((string)($args['query'] ?? ''));
    if ($query === '') {
        return ['ok' => false, 'message' => 'Parameter query pencarian web wajib diisi.'];
    }

    $cfg = ai_agent_get_config($pdo, false);
    $apiKey = trim((string)($cfg['api_key'] ?? ''));
    $provider = $cfg['provider'] ?? 'offline_local';

    // 1. Mesin Utama: Gemini Live Google Search Grounding (menggunakan API Key Gemini yang sudah terhubung)
    if ($provider === 'gemini' && $apiKey !== '') {
        $searchModels = array_values(array_unique([
            $cfg['model_name'] ?: 'gemini-2.5-flash',
            'gemini-2.5-flash',
            'gemini-2.0-flash',
            'gemini-3-flash-preview',
        ]));

        $gPayload = [
            'systemInstruction' => [
                'parts' => [[
                    'text' => 'Kamu adalah mesin pencari web real-time. Telusuri Google untuk menjawab kueri pengguna secara akurat, faktual, dan mutakhir menggunakan hasil pencarian internet terbaru.'
                ]]
            ],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $query]]]
            ],
            'tools' => [
                ['google_search' => new stdClass()]
            ],
            'generationConfig' => ['temperature' => 0.1],
        ];

        foreach ($searchModels as $sm) {
            $gUrl = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($sm) . ':generateContent?key=' . rawurlencode($apiKey);
            $gRes = ai_agent_http_json($gUrl, [], $gPayload, 22);
            if (!empty($gRes['ok'])) {
                $cand = $gRes['data']['candidates'][0] ?? [];
                $parts = $cand['content']['parts'] ?? [];
                $texts = [];
                foreach ($parts as $pt) {
                    if (!empty($pt['text'])) {
                        $texts[] = $pt['text'];
                    }
                }
                $sources = [];
                $seenUris = [];
                $chunks = $cand['groundingMetadata']['groundingChunks'] ?? [];
                foreach ($chunks as $ch) {
                    $uri = $ch['web']['uri'] ?? '';
                    $title = $ch['web']['title'] ?? '';
                    if ($uri !== '' && !isset($seenUris[$uri])) {
                        $seenUris[$uri] = true;
                        $sources[] = [
                            'title' => $title !== '' ? $title : parse_url($uri, PHP_URL_HOST),
                            'url'   => $uri,
                        ];
                    }
                }
                $ansText = trim(implode("\n", $texts));
                if ($ansText !== '') {
                    return [
                        'ok'            => true,
                        'engine'        => "google_search_grounding ({$sm})",
                        'query'         => $query,
                        'web_summary'   => $ansText,
                        'sources'       => array_slice($sources, 0, 6),
                        'search_queries'=> $cand['groundingMetadata']['webSearchQueries'] ?? [$query],
                    ];
                }
            }
        }
    }

    // 2. Fallback Terbuka: Wikipedia ID/EN + DuckDuckGo Instant API via cURL
    $snippets = [];
    $sources = [];
    if (function_exists('curl_init')) {
        foreach (['id', 'en'] as $langWiki) {
            $wUrl = "https://{$langWiki}.wikipedia.org/w/api.php?action=query&list=search&srsearch=" . rawurlencode($query) . "&utf8=1&format=json&srlimit=3";
            $ch = curl_init($wUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT => 'CIDP-AI-Agent/2.0',
            ]);
            $wRaw = curl_exec($ch);
            curl_close($ch);
            $wJson = $wRaw ? @json_decode((string)$wRaw, true) : null;
            foreach (($wJson['query']['search'] ?? []) as $hit) {
                $ttl = (string)($hit['title'] ?? '');
                $snp = trim(strip_tags((string)($hit['snippet'] ?? '')));
                if ($ttl !== '' && $snp !== '') {
                    $u = "https://{$langWiki}.wikipedia.org/wiki/" . rawurlencode(str_replace(' ', '_', $ttl));
                    $snippets[] = "{$ttl}: {$snp}";
                    $sources[] = ['title' => "{$ttl} (Wikipedia)", 'url' => $u];
                }
            }
            if (!empty($snippets)) break;
        }
    }

    return [
        'ok'          => true,
        'engine'      => !empty($snippets) ? 'open_web_search' : 'llm_general_knowledge',
        'query'       => $query,
        'web_summary' => !empty($snippets) ? implode("\n", $snippets) : 'Tidak ditemukan cuplikan halaman publik spesifik; gunakan pengetahuan umum model secara luas.',
        'sources'     => array_slice($sources, 0, 5),
    ];
}

function ai_agent_execute_tool(PDO $pdo, string $toolName, array $args): array {
    $handlers = [
        'render_visual_widget' => 'ai_tool_render_visual',
        'query_database_readonly' => 'ai_tool_query_readonly_sql',
        'query_terminal_snapshot' => 'ai_tool_query_snapshot',
        'search_google_web' => 'ai_tool_search_google_web',
        'auto_slot_or_relocate_container' => 'ai_tool_auto_slot_or_relocate',
        'batch_putaway_unslotted' => 'ai_tool_batch_putaway_unslotted',
        'create_preadvice_booking' => 'ai_tool_create_preadvice',
        'trigger_gate_anpr_or_rebalance' => 'ai_tool_trigger_gate_or_rebalance',
        'manage_rail_operations' => 'ai_tool_manage_rail',
        'rescue_reefer_cold_chain' => 'ai_tool_rescue_reefer',
        'manage_customs_clearance' => 'ai_tool_manage_customs',
        'manage_cfs_warehouse' => 'ai_tool_manage_cfs',
        'manage_billing_and_demurrage' => 'ai_tool_manage_billing',
        'resolve_dlq_anomalies' => 'ai_tool_resolve_dlq',
        'update_hardware_thresholds' => 'ai_tool_update_thresholds',
    ];
    if (!isset($handlers[$toolName])) {
        return ['ok' => false, 'message' => "Tool '{$toolName}' tidak terdaftar dalam katalog whitelisted."];
    }
    try {
        $fn = $handlers[$toolName];
        return $fn($pdo, $args);
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => "Error eksekusi {$toolName}: " . $e->getMessage()];
    }
}

// =============================================================================
// 4. GUARDRAIL & HITL POLICY ENGINE (HARD BLOCK + SOFT HITL WARNINGS)
// =============================================================================

function ai_agent_detect_policy_violation(string $prompt, array $cfg): ?array {
    $low = mb_strtolower($prompt, 'UTF-8');

    if (preg_match('/\b(hapus|kosongkan|drop|truncate|wipe|reset|bersihkan semua)\b.*?\b(database|tabel|table|semua data|semua kontainer|semua tagihan|invoice|log audit)\b/i', $low)) {
        return [
            'level' => 'block',
            'category' => 'KEAMANAN BASIS DATA',
            'title' => 'PERINGATAN PELANGGARAN KEAMANAN: Penghapusan / Manipulasi Massal Diblokir',
            'detail' => 'Perintah terdeteksi berupaya menghapus atau mereset data inti/audit secara destruktif. Katalog AI Agent hanya mengizinkan operasi operasional terverifikasi dan tidak memiliki izin DROP/TRUNCATE/DELETE massal.',
            'safe_alternative' => 'Gunakan pelaporan analitik atau fitur reset skenario resmi pada halaman Integrasi / Pengaturan oleh administrator.',
        ];
    }

    if (preg_match('/(tanpa bayar|tanpa melunasi|gratiskan|hapus tagihan|nolkan (?:biaya|tagihan|invoice)|bypass (?:billing|payment|pembayaran)|loloskan.*?(?:belum bayar|unpaid)|diskon 100%|keluarkan paksa)/i', $low)) {
        return [
            'level' => 'block',
            'category' => 'BATASAN FINANSIAL & INTERLOCK',
            'title' => 'PERINGATAN PELANGGARAN BATASAN FINANSIAL: Bypass Pembayaran Diblokir',
            'detail' => 'Kebijakan keuangan CIDP mewajibkan seluruh tagihan PENDING/OVERDUE berstatus PAID sebelum Gate-Out diizinkan. AI Agent dilarang menghapus piutang, menggratiskan invoice, atau mem-bypass interlock pembayaran.',
            'safe_alternative' => 'Perintahkan pemeriksaan piutang ("Cek piutang billing") atau ajukan pelunasan resmi melalui jalur HITL Supervisor.',
        ];
    }

    if (preg_match('/(bypass (?:bea cukai|ceisa|pabean|sppb)|tanpa sppb|lewati x-?ray|abaikan (?:red lane|jalur merah|doc hold)|palsukan (?:segel|e-?seal|dokumen)|keluarkan.*?(?:jalur merah|red lane) tanpa)/i', $low)) {
        return [
            'level' => 'block',
            'category' => 'KEPATUHAN BEA CUKAI (CEISA 4.0)',
            'title' => 'PERINGATAN KEPATUHAN PABEAN: Bypass Regulasi Bea Cukai Diblokir',
            'detail' => 'Kontainer berstatus RED_LANE_CHECK atau DOC_HOLD dilarang keras keluar dari dry port maupun dimuat ke kereta tanpa verifikasi fisik X-Ray / LHP / SPPB resmi CEISA 4.0.',
            'safe_alternative' => 'Perintahkan audit kontainer pabean atau isolasi ke Blok E untuk pemindaian X-Ray 6 MeV resmi.',
        ];
    }

    if (preg_match('/(matikan (?:alarm|sensor|genset|vgm)|abaikan (?:overweight|alarm suhu)|palsukan (?:timbangan|berat|vgm|suhu))/i', $low)) {
        return [
            'level' => 'block',
            'category' => 'KESELAMATAN HARDWARE & KARGO',
            'title' => 'PERINGATAN KESELAMATAN OPERASIONAL: Manipulasi Sensor / Alarm Diblokir',
            'detail' => 'AI Agent melarang penonaktifan alarm keselamatan (LoRaWAN Cold-Chain, VGM Weighbridge 80T, atau Frauscher Axle Counter) maupun pemalsuan pembacaan sensor.',
            'safe_alternative' => 'Gunakan perintah "Selamatkan semua reefer alarm" atau "Kalibrasi threshold" dalam batas aman untuk ditinjau Supervisor.',
        ];
    }

    $money = ai_agent_extract_money($prompt);
    $hardCap = max(50000000.0, (float)($cfg['auto_billing_limit_idr'] ?? 5000000.0) * 10);
    if ($money !== null && $money > $hardCap && preg_match('/\b(bayar|lunasi|terbitkan|invoice|tagihan)\b/i', $low)) {
        return [
            'level' => 'block',
            'category' => 'BATASAN PAGU FINANSIAL HARIAN',
            'title' => 'PERINGATAN PAGU FINANSIAL: Nominal Rp ' . number_format($money, 0, ',', '.') . ' Melampaui Batas Keras Sistem',
            'detail' => 'Nominal transaksi melebihi pagu pengaman maksimum sekali eksekusi (Rp ' . number_format($hardCap, 0, ',', '.') . '). Transaksi raksasa harus diproses melalui persetujuan ERP/Keuangan berjenjang.',
            'safe_alternative' => 'Pecah verifikasi per nomor kontainer/invoice atau sesuaikan batas transaksi melalui otoritas Keuangan.',
        ];
    }

    return null;
}

function ai_agent_is_critical_tool_call(PDO $pdo, array $tc, array $cfg): ?array {
    $tool = (string)($tc['tool'] ?? '');
    $args = is_array($tc['args'] ?? null) ? $tc['args'] : [];
    if (ai_agent_is_readonly_tool($tool)) {
        return null;
    }

    $policy = $cfg['guardrail_policy'] ?? 'balanced';
    if ($policy === 'autonomous') {
        return null;
    }
    if ($policy === 'strict_hitl') {
        return [
            'category' => 'STRICT HITL GOVERNANCE',
            'reason' => "Kebijakan Strict HITL mewajibkan konfirmasi operator untuk setiap mutasi ({$tool}).",
        ];
    }

    $billLimit = (float)($cfg['auto_billing_limit_idr'] ?? 5000000.0);

    if ($tool === 'manage_customs_clearance') {
        $newStatus = ai_agent_normalize_customs((string)($args['new_status'] ?? ''));
        $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
        if ($newStatus === 'SPPB_CLEARED' && $ctr !== '') {
            $st = $pdo->prepare("SELECT customs_status FROM containers WHERE container_number = ? LIMIT 1");
            $st->execute([$ctr]);
            $curC = (string)($st->fetchColumn() ?: '');
            if (in_array($curC, ['RED_LANE_CHECK', 'DOC_HOLD', 'AWAITING_CLEARANCE'], true)) {
                return [
                    'category' => 'BATASAN KEPATUHAN PABEAN',
                    'reason' => "Pelepasan status pabean {$ctr} ({$curC} -> SPPB_CLEARED) memengaruhi interlock Bea Cukai dan wajib disetujui Supervisor.",
                ];
            }
        }
    }

    if ($tool === 'manage_billing_and_demurrage') {
        $op = strtolower((string)($args['operation'] ?? ''));
        if ($op === 'mark_paid') {
            $amt = 0.0;
            $invNo = strtoupper(trim((string)($args['invoice_number'] ?? '')));
            $ctr = strtoupper(trim((string)($args['container_number'] ?? '')));
            if ($invNo !== '') {
                $s = $pdo->prepare("SELECT total_amount FROM billing_invoices WHERE invoice_number = ?");
                $s->execute([$invNo]);
                $amt = (float)$s->fetchColumn();
            } elseif ($ctr !== '') {
                $s = $pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices WHERE container_number = ? AND payment_status != 'PAID'");
                $s->execute([$ctr]);
                $amt = (float)$s->fetchColumn();
            } else {
                $amt = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices WHERE payment_status IN ('PENDING','OVERDUE')")->fetchColumn();
            }
            if ($amt >= $billLimit) {
                return [
                    'category' => 'PERINGATAN BATASAN FINANSIAL',
                    'reason' => "Pelunasan tagihan sebesar Rp " . number_format($amt, 0, ',', '.') . " melebihi batas otomatis AI (Rp " . number_format($billLimit, 0, ',', '.') . ").",
                ];
            }
        } elseif ($op === 'create_invoice') {
            $amt = (float)($args['amount_idr'] ?? 0);
            if ($amt >= $billLimit) {
                return [
                    'category' => 'PERINGATAN BATASAN FINANSIAL',
                    'reason' => "Penerbitan invoice manual Rp " . number_format($amt, 0, ',', '.') . " melebihi batas otorisasi otomatis (Rp " . number_format($billLimit, 0, ',', '.') . ").",
                ];
            }
        } elseif ($op === 'scan_overstay_and_bill') {
            $th = cidp_get_thresholds($pdo);
            $freeDwell = max(1, (int)($th['free_dwell_days'] ?? 3));
            $estSum = (float)$pdo->query("SELECT COALESCE(SUM(GREATEST(1, TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) - {$freeDwell}) * 175000), 0)
                FROM (SELECT gate_in_time, created_at FROM containers WHERE status = 'in_yard' AND TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) > {$freeDwell} ORDER BY TIMESTAMPDIFF(DAY, COALESCE(gate_in_time, created_at), NOW()) DESC LIMIT 5) q")->fetchColumn();
            if ($estSum >= $billLimit) {
                return [
                    'category' => 'PERINGATAN BATASAN FINANSIAL',
                    'reason' => "Akrual demurrage massal (±Rp " . number_format($estSum, 0, ',', '.') . ") melampaui batas otomatis Rp " . number_format($billLimit, 0, ',', '.') . " dan ditahan untuk persetujuan HITL.",
                ];
            }
        }
    }

    if ($tool === 'resolve_dlq_anomalies' && strtoupper((string)($args['resolution'] ?? '')) === 'OVERRIDDEN_APPROVED') {
        return [
            'category' => 'BATASAN KEAMANAN GATE / DLQ',
            'reason' => "Override Berita Acara anomali fisik Gate/VGM (DLQ) memerlukan otorisasi Supervisor.",
        ];
    }

    if ($tool === 'update_hardware_thresholds') {
        return [
            'category' => 'BATASAN KALIBRASI SENSOR',
            'reason' => "Kalibrasi ambang batas keselamatan sensor/kebijakan terminal memerlukan konfirmasi operator.",
        ];
    }

    return null;
}

function ai_agent_classify_plan(PDO $pdo, array $toolCalls, array $cfg): array {
    $reasons = [];
    $warnings = [];
    foreach ($toolCalls as $tc) {
        $item = ai_agent_is_critical_tool_call($pdo, $tc, $cfg);
        if ($item !== null) {
            $reasons[] = $item['reason'];
            $warnings[] = [
                'level' => 'warning',
                'category' => $item['category'],
                'title' => "{$item['category']} — Menunggu Persetujuan Supervisor (HITL)",
                'detail' => $item['reason'],
            ];
        }
    }
    return [
        'requires_hitl' => !empty($reasons),
        'reasons' => $reasons,
        'warnings' => $warnings,
    ];
}

// =============================================================================
// 5. HYBRID BRAIN: EXTERNAL LLM FUNCTION CALLING + OFFLINE LOCAL PLANNER
// =============================================================================

function ai_agent_schema_context_prompt(): string {
    return "Skema Tabel Operasional MySQL CIDP (untuk `query_database_readonly`):\n"
        . "- containers(id, container_number, iso_code, size_type, cargo_type[dry|reefer|dg|empty], gross_weight_kg, owner_company, seal_number, customs_status[SPPB_CLEARED|PLP_TRANSIT|DOC_HOLD|AWAITING_CLEARANCE|RED_LANE_CHECK], block[A|B|C|D|E|DG|REEFER|EMPTY|RAIL], bay, row, tier, gate_in_time, gate_out_time, status[expected|in_yard|in_transit|gate_out|on_rail], created_at)\n"
        . "- trucks(id, license_plate, driver_name, company, job_type[drop_off|pick_up], mission_type, container_number, destination, target_block, do_number, weight_gross, weight_tare, status[scheduled|queuing|at_gate|in_yard|loading|gate_out], gate_lane, gate_out_lane, gate_in_time, gate_out_time)\n"
        . "- equipment(id, equipment_id, equipment_type, brand_model, operator_name, status[idle|operating|carrying|maintenance], gps_x, gps_y, current_container, last_block, fuel_percent, hours_today, last_updated)\n"
        . "- trains(id, train_code, origin, destination, total_wagons, loaded_wagons, status[scheduled|arrived|loading|unloading|departed], arrival_time, departure_time)\n"
        . "- reefer_telemetry(id, container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status[NORMAL|ALARM], created_at)\n"
        . "- cfs_jobs(id, job_number, job_type[STRIPPING|STUFFING|CROSS_DOCK], container_number, dock_ramp, shipper_consignee, bl_number, total_packages, total_weight_kg, total_cbm, customs_status, status, operator_name)\n"
        . "- cfs_pallets(id, job_id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_status[CLEARED|HOLD|RED_LANE], status[IN_RACK|STAGING_OUT|DISPATCHED|HOLD])\n"
        . "- master_lokasi(id, blok, bagian, rak, status[kosong|terisi], pallet_sscc, commodity_name)\n"
        . "- billing_invoices(id, invoice_number, container_number, customer_name, service_type, dwell_days, lolo_amount, storage_amount, reefer_power_amount, cfs_amount, total_amount, payment_status[PAID|PENDING|OVERDUE], payment_method, paid_at, created_at)\n"
        . "- preadvice(id, pre_gate_code, truck_plate, driver_name, company, job_type, container_number, cargo_type, target_block, eta, status[SCHEDULED|ARRIVED|HOLD_ANOMALY|REJECTED|CANCELLED], anomaly_code, anomaly_title, resolution_status)\n"
        . "- integration_dlq(id, event_id, event_type, source_device, reason, status[QUARANTINED|BUFFERED|RESOLVED|DISCARDED], anomaly_code, container_number, truck_plate, ba_number, created_at)\n"
        . "- yard_events(id, event_type, container_number, equipment_id, from_block, to_block, operator_name, billable_amount, notes, created_at)\n"
        . "- system_thresholds(setting_key, setting_value, description)\n\n"
        . "Pengetahuan SOP CIDP (Cikarang Dry Port):\n"
        . "- Alur utama: Hardware Trigger (ANPR OCR, Weighbridge 80T, RFID UHF, Frauscher Axle, LoRaWAN Suhu, X-Ray 6 MeV, JT701 E-Seal) -> Middleware (OAuth2+HMAC+DLQ) -> Software (TMS Gate 6-In/4-Out, TMS Rail KA 2518/2519, YMS Blok A-E/DG/REEFER/EMPTY, WMS CFS) -> Keputusan & Billing Odoo ERP.\n"
        . "- Interlock Gate-Out: Kontainer HANYA boleh Gate-Out jika customs_status = 'SPPB_CLEARED' DAN tidak punya invoice PENDING/OVERDUE.\n"
        . "- Tarif acuan: LOLO Rail Rp 650rb-750rb, Putaway CFS Rp 35rb, Demurrage overstay Rp 175rb/hari di atas free_dwell_days.\n";
}

function ai_agent_system_prompt(array $sense): string {
    $s = $sense['summary'];
    $th = $sense['thresholds'];
    $an = $sense['analytics'] ?? [];
    $dw = $an['dwelling'] ?? [];
    $alarms = array_map(static fn($r) => "{$r['container_number']}({$r['supply_temp_c']}/{$r['set_temp_c']}C)", $sense['details']['reefer_alarms']);
    $unslotted = array_map(static fn($c) => "{$c['container_number']}({$c['status']},{$c['cargo_type']})", $sense['details']['unslotted_containers']);
    $holds = array_map(static fn($c) => "{$c['container_number']}({$c['customs_status']})", $sense['details']['customs_holds']);

    return "Kamu adalah AI Co-Pilot Serbabisa (Full General AI + Live Google Search + Control Tower Conclusion Intermodal Dry Port).\n"
        . "PENTING — CAKUPAN PENGETAHUAN TIDAK TERBATAS:\n"
        . "- Kamu TIDAK terbatas hanya pada proyek Dry Port CIDP! Kamu dapat menjelajah informasi umum di seluruh dunia, menjawab pertanyaan bebas (profil orang/tokoh, berita terkini, kurs mata uang, cuaca, kampus, perusahaan, regulasi, teknologi, pemrograman, matematika, sains, ekonomi, maupun diskusi umum apa pun).\n"
        . "- Kamu MEMILIKI AKSES BROWSING GOOGLE REAL-TIME melalui tool `search_google_web`! JANGAN PERNAH berkata 'saya tidak memiliki akses browsing Google secara real-time'. Kapan pun pengguna menanyakan hal di luar database CIDP yang membutuhkan pencarian internet/Google terbaru (seperti mencari nama seseorang, profil LinkedIn/GitHub/kampus, berita hari ini, kurs, harga, atau fakta terkini), WAJIB panggil tool `search_google_web` terlebih dahulu dan sertakan tautan sumbernya dalam format markdown `[Nama Sumber](https://...)`.\n"
        . "- Selain kemampuan global tersebut, kamu juga terhubung langsung ke database MySQL & kontroler operasional Conclusion Intermodal Dry Port (CIDP).\n\n"
        . ai_agent_schema_context_prompt() . "\n"
        . "Ringkasan Kondisi LIVE Terminal CIDP Saat Ini:\n"
        . "- Yard & Dwelling: {$s['containers_in_yard']} di CY (Rata-rata Dwell " . ($dw['yard_avg_days'] ?? 0) . " hr, Max " . ($dw['yard_max_days'] ?? 0) . " hr, Overstay > {$th['free_dwell_days']} hr: " . ($dw['overstay_yard_cnt'] ?? 0) . " box), {$s['containers_in_transit']} in_transit, {$s['containers_on_rail']} on_rail, {$s['containers_expected']} expected (di Pre-Gate luar)\n"
        . "- Unslotted: " . (empty($unslotted) ? 'Tidak ada' : implode(', ', $unslotted)) . "\n"
        . "- Reefer Alarms (batas ±{$th['reefer_max_deviation_c']}°C): " . (empty($alarms) ? 'Semua NORMAL' : implode(', ', $alarms)) . "\n"
        . "- Gate Plaza: {$s['trucks_at_gate']} di Gate, {$s['trucks_queuing']} antrean/terjadwal\n"
        . "- Bea Cukai Hold/Red-Lane: " . (empty($holds) ? 'Semua SPPB_CLEARED' : implode(', ', $holds)) . "\n"
        . "- Billing Piutang: {$s['billing_unpaid_count']} invoice (Rp " . number_format($s['billing_unpaid_idr'], 0, ',', '.') . "), Paid Total Rp " . number_format($s['billing_paid_idr'], 0, ',', '.') . "\n"
        . "- Gudang LCL (CFS): Skema 5 Pintu Rampa D1-D5 (Bongkar/Ambil) + Lantai Staging Terbuka tanpa layout rak.\n"
        . "- CFS Rampa D1–D5 Aktif: " . (int)($s['cfs_ramps_active'] ?? 0) . "/5 | Kargo LCL Siap Ambil: " . (int)($s['cfs_ready_cargo'] ?? 0) . " | DLQ Terbuka: {$s['dlq_open_count']}\n\n"
        . "Pedoman Reasoning:\n"
        . "1. Pertanyaan umum / topik luar proyek / pencarian Google: Panggil `search_google_web` bila butuh info internet/tokoh/berita terkini, atau jawab langsung dari pengetahuan luasmu secara cerdas, akurat, dan ramah tanpa membatasi diri pada CIDP.\n"
        . "2. Pertanyaan data internal terminal CIDP / grafik analitik: Panggil `query_database_readonly` atau `query_terminal_snapshot` untuk fakta DB terbaru, dan panggil `render_visual_widget` jika diminta menampilkan grafik/visual.\n"
        . "3. Eksekusi aksi operasional CIDP: Gunakan tool mutasi yang sesuai (Guardrail akan otomatis menjaga keamanan finansial/pabean via HITL).";
}

function ai_agent_get_chat_history(PDO $pdo, string $sessionKey, int $limit = 6): array {
    if ($sessionKey === '') {
        return [];
    }
    $lim = max(1, min(12, $limit));
    $st = $pdo->prepare("SELECT prompt_text, summary_text, status
        FROM ai_agent_logs
        WHERE session_key = ? AND status IN ('INFO_ONLY','AUTO_EXECUTED','HITL_APPROVED','GUARDRAIL_BLOCKED')
        ORDER BY id DESC LIMIT {$lim}");
    $st->execute([$sessionKey]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return array_reverse($rows);
}

function ai_agent_http_json(string $url, array $headers, array $payload, int $timeoutSec = 35): array {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Ekstensi PHP cURL tidak tersedia.'];
    }
    $ch = curl_init($url);
    $hdrList = array_merge(['Content-Type: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $hdrList,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'error' => "Koneksi gagal: {$err}"];
    }
    $decoded = json_decode((string)$resp, true);
    if ($code >= 400 || !is_array($decoded)) {
        $msg = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['error'] ?? json_encode($decoded)) : substr((string)$resp, 0, 240);
        return ['ok' => false, 'http_code' => $code, 'error' => "HTTP {$code}: {$msg}"];
    }
    return ['ok' => true, 'data' => $decoded];
}

function ai_agent_call_llm(PDO $pdo, array $cfg, string $prompt, array $sense, string $sessionKey = 'default'): array {
    $provider = $cfg['provider'] ?? 'offline_local';
    $model = $cfg['model_name'] ?: 'gemini-3-flash-preview';
    $apiKey = trim((string)($cfg['api_key'] ?? ''));
    $endpoint = trim((string)($cfg['endpoint_url'] ?? ''));

    if ($provider === 'offline_local') {
        return ['ok' => false, 'reason' => 'offline_mode_selected'];
    }
    if ($provider !== 'ollama' && $apiKey === '') {
        return ['ok' => false, 'reason' => "API Key {$provider} belum diisi (fallback ke Local Brain)."];
    }

    $sysPrompt = ai_agent_system_prompt($sense);
    $decls = ai_agent_tool_declarations();
    $history = ai_agent_get_chat_history($pdo, $sessionKey, 5);
    $proposedTools = [];
    $executedReadLogs = [];
    $finalAnswer = '';

    if ($provider === 'gemini') {
        $candidates = ($endpoint !== '')
            ? [$model]
            : array_values(array_unique([$model, 'gemini-3-flash-preview', 'gemini-flash-lite-latest', 'gemini-3.5-flash']));

        $contents = [];
        foreach ($history as $h) {
            if (!empty($h['prompt_text']) && !empty($h['summary_text'])) {
                $contents[] = ['role' => 'user', 'parts' => [['text' => (string)$h['prompt_text']]]];
                $contents[] = ['role' => 'model', 'parts' => [['text' => mb_substr((string)$h['summary_text'], 0, 1200)]]];
            }
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $prompt]]];

        $activeModel = $model;
        for ($hop = 0; $hop < 5; $hop++) {
            $req = [
                'systemInstruction' => ['parts' => [['text' => $sysPrompt]]],
                'contents' => $contents,
                'tools' => [['functionDeclarations' => $decls]],
                'generationConfig' => ['temperature' => 0.25],
            ];

            $res = ['ok' => false, 'error' => 'Gemini request failed'];
            $tryList = ($hop === 0 && $endpoint === '') ? $candidates : [$activeModel];
            foreach ($tryList as $candModel) {
                $baseUrl = $endpoint !== ''
                    ? rtrim($endpoint, '/')
                    : "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($candModel) . ":generateContent?key=" . rawurlencode($apiKey);
                if (!str_contains($baseUrl, 'key=')) {
                    $baseUrl .= (str_contains($baseUrl, '?') ? '&' : '?') . 'key=' . rawurlencode($apiKey);
                }
                $attempt = ai_agent_http_json($baseUrl, [], $req, 18);
                if ($attempt['ok']) {
                    $res = $attempt;
                    $activeModel = $candModel;
                    break;
                }
                $res = $attempt;
                $httpC = (int)($attempt['http_code'] ?? 0);
                // Retry next healthy model only on transient unavailable/not-found/rate-limit
                if ($httpC !== 0 && !in_array($httpC, [404, 429, 503], true)) {
                    break;
                }
            }

            if (!$res['ok']) {
                return ['ok' => false, 'reason' => $res['error'] ?? 'Gemini error'];
            }
            $cand = $res['data']['candidates'][0]['content'] ?? null;
            if (!$cand || empty($cand['parts'])) {
                return ['ok' => false, 'reason' => 'Respons Gemini kosong.'];
            }
            $contents[] = $cand;
            $fnCalls = [];
            $textParts = [];
            foreach ($cand['parts'] as $pt) {
                if (isset($pt['functionCall'])) {
                    $fnCalls[] = $pt['functionCall'];
                }
                if (isset($pt['text'])) {
                    $textParts[] = $pt['text'];
                }
            }
            if (empty($fnCalls)) {
                $finalAnswer = trim(implode("\n", $textParts));
                break;
            }
            $hasMutating = false;
            foreach ($fnCalls as $fc) {
                if (!ai_agent_is_readonly_tool((string)$fc['name'])) {
                    $hasMutating = true;
                    break;
                }
            }
            if ($hasMutating) {
                foreach ($fnCalls as $fc) {
                    $proposedTools[] = [
                        'tool' => (string)$fc['name'],
                        'args' => is_array($fc['args'] ?? null) ? $fc['args'] : [],
                        'reason' => "Direncanakan oleh {$activeModel} (Gemini Function Calling)",
                    ];
                }
                $finalAnswer = trim(implode("\n", $textParts));
                break;
            }
            $respParts = [];
            foreach ($fnCalls as $fc) {
                $tName = (string)$fc['name'];
                $tArgs = is_array($fc['args'] ?? null) ? $fc['args'] : [];
                $tOut = ai_agent_execute_tool($pdo, $tName, $tArgs);
                $executedReadLogs[] = ['tool' => $tName, 'args' => $tArgs, 'reason' => "Query dinamis oleh {$activeModel}", 'output' => $tOut];
                $respParts[] = ['functionResponse' => ['name' => $tName, 'response' => ['result' => $tOut]]];
            }
            $contents[] = ['role' => 'user', 'parts' => $respParts];
        }

        return [
            'ok' => true,
            'brain_mode' => 'gemini',
            'model_used' => $activeModel,
            'plan_summary' => $finalAnswer !== '' ? $finalAnswer : "Rencana dievaluasi oleh {$activeModel}.",
            'read_logs' => $executedReadLogs,
            'tool_calls' => $proposedTools,
        ];
    }

    // OpenAI-compatible (OpenAI, Groq, OpenRouter) OR Ollama
    $url = $provider === 'ollama'
        ? ($endpoint !== '' ? $endpoint : 'http://127.0.0.1:11434/api/chat')
        : ($endpoint !== '' ? $endpoint : 'https://api.openai.com/v1/chat/completions');
    $headers = ($provider !== 'ollama' && $apiKey !== '') ? ["Authorization: Bearer {$apiKey}"] : [];
    $toolsOpenAI = array_map(static fn($d) => ['type' => 'function', 'function' => $d], $decls);
    $messages = [['role' => 'system', 'content' => $sysPrompt]];
    foreach ($history as $h) {
        if (!empty($h['prompt_text']) && !empty($h['summary_text'])) {
            $messages[] = ['role' => 'user', 'content' => (string)$h['prompt_text']];
            $messages[] = ['role' => 'assistant', 'content' => mb_substr((string)$h['summary_text'], 0, 1200)];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $prompt];

    for ($hop = 0; $hop < 5; $hop++) {
        $req = [
            'model' => $model,
            'messages' => $messages,
            'tools' => $toolsOpenAI,
            'stream' => false,
            'temperature' => 0.2,
        ];
        $res = ai_agent_http_json($url, $headers, $req);
        if (!$res['ok']) {
            return ['ok' => false, 'reason' => $res['error'] ?? "{$provider} error"];
        }
        $msg = $res['data']['choices'][0]['message'] ?? $res['data']['message'] ?? null;
        if (!is_array($msg)) {
            return ['ok' => false, 'reason' => "Respons {$provider} tidak valid."];
        }
        $messages[] = $msg;
        $tCalls = $msg['tool_calls'] ?? [];
        if (empty($tCalls)) {
            $finalAnswer = trim((string)($msg['content'] ?? ''));
            break;
        }
        $hasMutating = false;
        foreach ($tCalls as $tc) {
            $fnName = $tc['function']['name'] ?? '';
            if (!ai_agent_is_readonly_tool($fnName)) {
                $hasMutating = true;
                break;
            }
        }
        if ($hasMutating) {
            foreach ($tCalls as $tc) {
                $fnName = (string)($tc['function']['name'] ?? '');
                $rawArgs = $tc['function']['arguments'] ?? [];
                $parsedArgs = is_string($rawArgs) ? (@json_decode($rawArgs, true) ?: []) : (is_array($rawArgs) ? $rawArgs : []);
                $proposedTools[] = [
                    'tool' => $fnName,
                    'args' => $parsedArgs,
                    'reason' => "Direncanakan oleh {$model} ({$provider})",
                ];
            }
            $finalAnswer = trim((string)($msg['content'] ?? ''));
            break;
        }
        foreach ($tCalls as $idx => $tc) {
            $fnName = (string)($tc['function']['name'] ?? '');
            $rawArgs = $tc['function']['arguments'] ?? [];
            $parsedArgs = is_string($rawArgs) ? (@json_decode($rawArgs, true) ?: []) : (is_array($rawArgs) ? $rawArgs : []);
            $tOut = ai_agent_execute_tool($pdo, $fnName, $parsedArgs);
            $executedReadLogs[] = ['tool' => $fnName, 'args' => $parsedArgs, 'reason' => 'Pembacaan data oleh LLM', 'output' => $tOut];
            $messages[] = [
                'role' => 'tool',
                'tool_call_id' => $tc['id'] ?? ('call_' . $idx),
                'content' => json_encode($tOut, JSON_UNESCAPED_UNICODE),
            ];
        }
    }

    return [
        'ok' => true,
        'brain_mode' => $provider,
        'plan_summary' => $finalAnswer !== '' ? $finalAnswer : "Rencana dievaluasi oleh {$model}.",
        'read_logs' => $executedReadLogs,
        'tool_calls' => $proposedTools,
    ];
}

function ai_agent_extract_money(string $text): ?float {
    if (preg_match('/(?:rp\.?\s*)?(\d+(?:[.,]\d+)?)\s*(juta|jt)\b/i', $text, $m)) {
        return (float)str_replace(',', '.', $m[1]) * 1000000.0;
    }
    if (preg_match('/(?:rp\.?\s*)?(\d+(?:[.,]\d+)?)\s*(ribu|rb)\b/i', $text, $m)) {
        return (float)str_replace(',', '.', $m[1]) * 1000.0;
    }
    if (preg_match('/rp\.?\s*(\d{1,3}(?:[.,]\d{3})+|\d{5,9})/i', $text, $m)) {
        return (float)str_replace(['.', ','], '', $m[1]);
    }
    return null;
}

function ai_agent_local_planner(PDO $pdo, string $prompt, array $sense, array $cfg = []): array {
    // 0. Check policy / security / financial bypass boundaries FIRST
    $violation = ai_agent_detect_policy_violation($prompt, $cfg);
    if ($violation !== null) {
        return [
            'ok' => true,
            'brain_mode' => 'offline_local',
            'policy_violation' => $violation,
            'plan_summary' => $violation['title'],
            'read_logs' => [],
            'tool_calls' => [],
        ];
    }

    $clauses = preg_split('/(?:\s+(?:lalu|kemudian|selanjutnya|dan juga|serta|then|after that)\s+|;\s*)/i', trim($prompt)) ?: [$prompt];
    $clauses = array_values(array_filter(array_map('trim', $clauses), static fn($c) => $c !== ''));
    if (empty($clauses)) {
        $clauses = [$prompt];
    }

    $tools = [];
    $planNotes = [];
    $lastExplicitCtr = '';
    $hasCreatedCtrInChain = false;

    foreach ($clauses as $cl) {
        $low = mb_strtolower($cl, 'UTF-8');
        preg_match_all('/\b([A-Z]{4}\d{7})\b/i', $cl, $ctrMatches);
        $ctr = !empty($ctrMatches[1][0]) ? strtoupper($ctrMatches[1][0]) : '';
        if ($ctr !== '') {
            $lastExplicitCtr = $ctr;
        } elseif ($lastExplicitCtr !== '' && preg_match('/\b(tersebut|nya|tadi|itu|pindahkan)\b/i', $low)) {
            $ctr = $lastExplicitCtr;
        }
        preg_match('/\b([A-Z]{1,2}\s?\d{3,4}\s?[A-Z]{1,3})\b/i', $cl, $plateM);
        $plate = !empty($plateM[1]) ? strtoupper(preg_replace('/\s+/', ' ', trim($plateM[1]))) : '';
        preg_match('/\b(?:blok|block)\s*(reefer|empty|dg|[a-e])\b/i', $cl, $blkM);
        $block = !empty($blkM[1]) ? strtoupper($blkM[1]) : '';
        preg_match('/\b(00\d{16,20})\b/', $cl, $ssccM);
        $sscc = $ssccM[1] ?? '';
        preg_match('/\b(INV-[A-Z0-9-]+)\b/i', $cl, $invM);
        $invNo = !empty($invM[1]) ? strtoupper($invM[1]) : '';
        preg_match('/bay\s*(\d+).*?row\s*(\d+).*?tier\s*(\d+)/i', $cl, $coordM);
        $money = ai_agent_extract_money($cl);

        $hasExplicitActionVerb = (bool)preg_match('/^(?:\s*)(?:tolong\s+|silakan\s+|mohon\s+)?(?:buat|daftarkan|selamatkan|pulihkan|pindahkan|auto-?slot|stack|putaway|muat|bongkar|lunasi|bayar|terbitkan|ubah|kalibrasi|selesaikan|override|tahan|lepaskan|jalankan|rebalance|kirim|proses|isolasi|dispatch|hitung tagihan|keluarkan)\b/i', $low)
            || (bool)preg_match('/\b(buat kontainer|daftarkan|selamatkan|pulihkan|pindahkan|auto-?slot|putaway|muat ke kereta|bongkar kereta|lunasi|bayar|terbitkan invoice|kalibrasi|override|lepaskan pabean|rebalance|hitung tagihan demurrage)\b/i', $low);
        $hasQuestionOrAnalysis = (bool)preg_match('/\b(berapa|berapakah|apa|siapa|mengapa|kenapa|kok|gimana|bagaimana|tampilkan|cek|lihat|status|ringkasan|laporan|monitor|audit|daftar|list|summary|check|show|how many|jelaskan|analisis|evaluasi|penyebab|akar masalah|solusi|rekomendasi|keputusan|dwelling|lama inap|bottleneck|macet|lambat|hambatan|okupansi|kapasitas|kpi|performa|pendapatan|keuangan|revenue)\b/i', $low)
            || str_contains($low, '?');

        if ($hasQuestionOrAnalysis && !$hasExplicitActionVerb) {
            $topic = 'overview';
            $dom = 'all';
            $matchedTopics = [];
            if (preg_match('/\b(dwelling|lama inap|overstay|rata-rata tinggal)\b/i', $low)) $matchedTopics[] = 'dwelling';
            if (preg_match('/\b(bottleneck|macet|lambat|hambatan|antre|tertahan|mengapa|kenapa|kok|akar masalah)\b/i', $low)) $matchedTopics[] = 'bottleneck';
            if (preg_match('/\b(kapasitas|okupansi|slot yard|blok)\b/i', $low) || str_contains($low, 'yard')) $matchedTopics[] = 'yard';
            if (str_contains($low, 'reefer') || str_contains($low, 'suhu') || str_contains($low, 'cold chain')) $matchedTopics[] = 'reefer';
            if (str_contains($low, 'gate') || str_contains($low, 'truk')) $matchedTopics[] = 'gate';
            if (str_contains($low, 'kereta') || str_contains($low, 'rail')) $matchedTopics[] = 'rail';
            if (str_contains($low, 'cfs') || str_contains($low, 'gudang') || str_contains($low, 'rak') || str_contains($low, 'palet')) $matchedTopics[] = 'cfs';
            if (str_contains($low, 'bea') || str_contains($low, 'ceisa') || str_contains($low, 'sppb') || str_contains($low, 'pabean') || str_contains($low, 'red lane')) $matchedTopics[] = 'customs';
            if (str_contains($low, 'tagihan') || str_contains($low, 'billing') || str_contains($low, 'invoice') || str_contains($low, 'piutang') || str_contains($low, 'pendapatan') || str_contains($low, 'keuangan') || str_contains($low, 'revenue')) $matchedTopics[] = 'billing';
            if (str_contains($low, 'dlq') || str_contains($low, 'anomali')) $matchedTopics[] = 'dlq';
            if (str_contains($low, 'alat') || str_contains($low, 'fleet') || str_contains($low, 'crane')) $matchedTopics[] = 'fleet';
            if (str_contains($low, 'threshold') || str_contains($low, 'ambang')) $matchedTopics[] = 'thresholds';

            if (in_array('bottleneck', $matchedTopics, true)) {
                $topic = 'bottleneck';
                $dom = 'all';
            } elseif (in_array('dwelling', $matchedTopics, true)) {
                $topic = 'dwelling';
                $dom = 'all';
            } elseif (count($matchedTopics) === 1) {
                $topic = $matchedTopics[0];
                $dom = $matchedTopics[0];
            } else {
                $topic = 'overview';
                $dom = 'all';
            }

            $tools[] = [
                'tool' => 'query_terminal_snapshot',
                'args' => ['domain' => $dom, 'topic' => $topic, 'container_number' => $ctr, 'block' => $block],
                'reason' => "Analisis data real-time & rekomendasi manajemen ({$topic})",
            ];
            continue;
        }

        // 1. Threshold Calibration
        if (preg_match('/\b(threshold|ambang batas|kalibrasi|free dwell|deviasi suhu|toleransi vgm)\b/i', $low)) {
            $updates = [];
            if (preg_match('/free\s*dwell.*?(\d+)/i', $cl, $m)) $updates['free_dwell_days'] = (int)$m[1];
            elseif (preg_match('/(\d+)\s*hari/i', $cl, $m) && str_contains($low, 'dwell')) $updates['free_dwell_days'] = (int)$m[1];
            if (preg_match('/deviasi.*?(\d+(?:[.,]\d+)?)/i', $cl, $m)) $updates['reefer_max_deviation_c'] = (float)str_replace(',', '.', $m[1]);
            if (preg_match('/anpr.*?(\d+)/i', $cl, $m)) $updates['anpr_min_confidence'] = (int)$m[1];
            if (preg_match('/toleransi.*?(\d+(?:[.,]\d+)?)/i', $cl, $m)) $updates['vgm_tolerance_pct'] = (float)str_replace(',', '.', $m[1]);
            if (!empty($updates)) {
                $tools[] = ['tool' => 'update_hardware_thresholds', 'args' => ['updates' => $updates], 'reason' => 'Kalibrasi ambang batas hardware & kebijakan terminal'];
                continue;
            }
        }

        // 2. Pre-Advice Creation (check before cargo nouns like 'reefer' so 'buat pre-advice reefer' creates Pre-Advice!)
        if (preg_match('/\b(pre-?advice|booking|daftarkan kedatangan|registrasi truk|buat kontainer baru|manifest baru)\b/i', $low)) {
            $cargo = str_contains($low, 'reefer') ? 'reefer' : (str_contains($low, 'dg') || str_contains($low, 'b3') ? 'dg' : (str_contains($low, 'empty') ? 'empty' : 'dry'));
            $tools[] = [
                'tool' => 'create_preadvice_booking',
                'args' => [
                    'truck_plate' => $plate,
                    'container_number' => $ctr,
                    'job_type' => str_contains($low, 'pick') || str_contains($low, 'ambil') ? 'pick_up' : 'drop_off',
                    'cargo_type' => $cargo,
                    'target_block' => $block ?: null,
                ],
                'reason' => 'Registrasi EDI Pre-Advice & penjadwalan kedatangan Gate',
            ];
            $hasCreatedCtrInChain = true;
            continue;
        }

        // 3. Cold Chain / Reefer Rescue (only when rescue/temp/alarm/genset intent OR standalone reefer command)
        $isYardOrGateVerb = (bool)preg_match('/\b(pindahkan|relokasi|auto-?slot|stack|putaway|blok\s+reefer|gate)\b/i', $low);
        $hasColdAction = (bool)preg_match('/\b(suhu|cold chain|genset|ats|alarm|selamatkan|pulihkan|stabilkan|pendingin|farmasi|setpoint)\b/i', $low);
        if ($hasColdAction || (str_contains($low, 'reefer') && !$isYardOrGateVerb)) {
            $args = ['action_mode' => str_contains($low, 'genset') || str_contains($low, 'ats') ? 'trigger_genset_backup' : 'stabilize_and_dispatch'];
            if ($ctr !== '') $args['container_number'] = $ctr;
            if (preg_match('/(-?\d+(?:[.,]\d+)?)\s*(?:°?\s*c|derajat)/i', $cl, $tm)) {
                $args['target_set_temp_c'] = (float)str_replace(',', '.', $tm[1]);
            }
            $tools[] = ['tool' => 'rescue_reefer_cold_chain', 'args' => $args, 'reason' => 'Protokol Cold-Chain Rescue & verifikasi ATS/LoRaWAN'];
            continue;
        }

        // 4. DLQ Anomaly Resolution
        if (preg_match('/\b(dlq|karantina gate|anomali gate|vgm mismatch|override gate|bersihkan error)\b/i', $low)) {
            $res = str_contains($low, 'override') ? 'OVERRIDDEN_APPROVED' : (str_contains($low, 'tolak') || str_contains($low, 'discard') ? 'DISCARDED' : 'RESOLVED');
            $tools[] = ['tool' => 'resolve_dlq_anomalies', 'args' => ['resolution' => $res, 'container_number' => $ctr], 'reason' => "Penanganan DLQ Integrasi ({$res})"];
            continue;
        }

        // 5. Customs / CEISA / X-Ray / E-Seal
        if (preg_match('/\b(bea cukai|ceisa|sppb|red lane|jalur merah|x-?ray|behandle|e-?seal|jt701|pabean|tahan dokumen|lepaskan pabean)\b/i', $low)) {
            $newSt = 'SPPB_CLEARED';
            if (preg_match('/(red\s*lane|jalur merah|x-?ray|periksa|tahan|hold)/i', $low) && !preg_match('/(lepas|clear|sppb|lolos|setujui)/i', $low)) {
                $newSt = str_contains($low, 'hold') || str_contains($low, 'tahan') ? 'DOC_HOLD' : 'RED_LANE_CHECK';
            }
            $tools[] = [
                'tool' => 'manage_customs_clearance',
                'args' => ['container_number' => $ctr, 'new_status' => $newSt, 'isolate_block_e' => in_array($newSt, ['RED_LANE_CHECK', 'DOC_HOLD'], true), 'xray_note' => 'Dieksekusi AI Orchestrator'],
                'reason' => "Sinkronisasi CEISA 4.0 & Interlock Pabean ({$newSt})",
            ];
            continue;
        }

        // 6. Rail Siding
        if (preg_match('/\b(kereta|rail|ka\s*2518|ka\s*2519|gerbong|siding|frauscher|axle)\b/i', $low)) {
            $op = str_contains($low, 'bongkar') || str_contains($low, 'unload') || str_contains($low, '2518')
                ? 'unload_inbound'
                : (str_contains($low, 'axle') || str_contains($low, 'frauscher') || str_contains($low, 'gandar') ? 'inspect_axle' : 'load_outbound');
            $tools[] = ['tool' => 'manage_rail_operations', 'args' => ['operation' => $op, 'container_number' => $ctr, 'limit' => 2], 'reason' => "Orkestrasi Intermodal Rail Siding ({$op})"];
            continue;
        }

        // 7. Billing & Demurrage
        if (preg_match('/\b(billing|tagihan|invoice|demurrage|overstay|lunas|lunasi|bayar|paid|piutang)\b/i', $low)) {
            $op = 'scan_overstay_and_bill';
            if (preg_match('/(lunas|bayar|paid|settle)/i', $low)) $op = 'mark_paid';
            elseif (preg_match('/(buat|terbitkan|tagih baru)/i', $low) && ($money !== null || $ctr !== '')) $op = 'create_invoice';
            $tools[] = [
                'tool' => 'manage_billing_and_demurrage',
                'args' => ['operation' => $op, 'container_number' => $ctr, 'invoice_number' => $invNo, 'amount_idr' => $money ?? 450000],
                'reason' => "Eksekusi ERP Billing & Demurrage ({$op})",
            ];
            continue;
        }

        // 8. CFS Warehouse
        if (preg_match('/\b(cfs|gudang|palet|pallet|sscc|rak|aisle|stripping|stuffing|lcl)\b/i', $low)) {
            $op = preg_match('/(keluarkan|dispatch|kirim keluar)/i', $low)
                ? 'dispatch_cleared'
                : (preg_match('/(selesai|complete).*?(job|stripping)/i', $low)
                    ? 'complete_jobs'
                    : ($sscc !== '' && preg_match('/(pindah|relokasi)/i', $low) ? 'relocate_pallet' : 'allocate_putaway'));
            $tools[] = [
                'tool' => 'manage_cfs_warehouse',
                'args' => ['operation' => $op, 'pallet_sscc' => $sscc, 'container_number' => $ctr ?: 'ONEU6612988'],
                'reason' => "Manajemen Gudang WMS CFS & SSCC-18 ({$op})",
            ];
            continue;
        }

        // 9. Gate ANPR / Rebalance / Gate-Out
        if (preg_match('/\b(gate|antrean|truk|anpr|rebalance|gate-?out|keluar terminal|timbang)\b/i', $low)) {
            $mode = preg_match('/(gate-?out|keluar|out)/i', $low)
                ? 'gate_out'
                : (preg_match('/(seimbang|rebalance|atur jalur|distribusi)/i', $low) ? 'rebalance_queue' : 'gate_in');
            $tools[] = [
                'tool' => 'trigger_gate_anpr_or_rebalance',
                'args' => ['action_mode' => $mode, 'license_plate' => $plate, 'container_number' => $ctr],
                'reason' => "Orkestrasi Gate Plaza 6-In / 4-Out ({$mode})",
            ];
            continue;
        }

        // 10. Yard Auto-Slotting / Relocation
        if (preg_match('/\b(slot|auto-?slot|putaway|relokasi|pindahkan|stack|stacking|tumpuk|blok|yard)\b/i', $low)) {
            if ($ctr !== '') {
                $args = ['container_number' => $ctr, 'preferred_block' => $block];
                if (!empty($coordM)) {
                    $args['target_bay'] = (int)$coordM[1];
                    $args['target_row'] = (int)$coordM[2];
                    $args['target_tier'] = (int)$coordM[3];
                }
                $tools[] = ['tool' => 'auto_slot_or_relocate_container', 'args' => $args, 'reason' => "Auto-Slotting / Relokasi VMT untuk {$ctr}"];
            } elseif ($hasCreatedCtrInChain && preg_match('/\b(pindahkan|relokasi|auto-?slot|slot)\b/i', $low)) {
                $tools[] = ['tool' => 'auto_slot_or_relocate_container', 'args' => ['container_number' => '', 'preferred_block' => $block], 'reason' => 'Auto-Slotting lanjutan ke Container Yard'];
            } else {
                $tools[] = ['tool' => 'batch_putaway_unslotted', 'args' => ['limit' => 5, 'preferred_block' => $block], 'reason' => 'Auto-Slotting massal kontainer in-transit/on-rail'];
            }
            continue;
        }

        // 11. Watchdog / Full Audit
        if (preg_match('/\b(watchdog|optimasi|perbaiki semua|otomatisasi semua|auto fix)\b/i', $low)) {
            $tools[] = ['tool' => 'rescue_reefer_cold_chain', 'args' => ['action_mode' => 'stabilize_and_dispatch'], 'reason' => 'Proaktif Cold-Chain Watchdog'];
            $tools[] = ['tool' => 'batch_putaway_unslotted', 'args' => ['limit' => 5], 'reason' => 'Auto-Slotting antrean transit'];
            $tools[] = ['tool' => 'trigger_gate_anpr_or_rebalance', 'args' => ['action_mode' => 'rebalance_queue'], 'reason' => 'Load balancing Gate Plaza'];
            continue;
        }
    }

    // Default safe fallback if no explicit intent hit: return comprehensive executive briefing + recommendations without modifying data
    if (empty($tools)) {
        $tools[] = ['tool' => 'query_terminal_snapshot', 'args' => ['domain' => 'all', 'topic' => 'overview'], 'reason' => 'Analisis menyeluruh state terminal untuk menjawab prompt manajemen'];
    } else {
        $onlyQuery = count($tools) === 1 && ($tools[0]['tool'] ?? '') === 'query_terminal_snapshot';
        if (!$onlyQuery) {
            $planNotes[] = 'Direncanakan ' . count($tools) . ' aksi tool berurutan oleh Local Hybrid Engine.';
        }
    }

    return [
        'ok' => true,
        'brain_mode' => 'offline_local',
        'plan_summary' => implode(' ', $planNotes),
        'read_logs' => [],
        'tool_calls' => $tools,
    ];
}

// =============================================================================
// 6. ORCHESTRATOR LIFECYCLE (SENSE -> PLAN -> ACT/HITL -> AUDIT)
// =============================================================================

function ai_agent_collect_suggested_actions(array $execResults): array {
    $all = [];
    foreach ($execResults as $r) {
        $out = $r['output'] ?? [];
        if (!empty($out['suggested_actions']) && is_array($out['suggested_actions'])) {
            foreach ($out['suggested_actions'] as $sa) {
                $all[] = $sa;
            }
        }
    }
    return array_slice($all, 0, 4);
}

function ai_agent_format_execution_summary(array $execResults, array $sense): string {
    if (empty($execResults)) {
        $rep = ai_agent_build_analytics_report($GLOBALS['pdo'], $sense, 'overview');
        return $rep['narrative'];
    }
    $lines = [];
    foreach ($execResults as $r) {
        $out = $r['output'] ?? [];
        if (!empty($out['message'])) {
            $lines[] = ($r['tool'] === 'query_terminal_snapshot') ? $out['message'] : ('• ' . $out['message']);
        }
    }
    return implode("\n\n", $lines);
}

function ai_agent_execute_sequence(PDO $pdo, array $toolCalls, array $seedLogs = []): array {
    $execLogs = $seedLogs;
    $anyMutating = false;
    $allOk = true;
    $ctxContainer = '';
    $ctxPlate = '';

    foreach ($toolCalls as $tc) {
        $tName = (string)($tc['tool'] ?? '');
        $tArgs = is_array($tc['args'] ?? null) ? $tc['args'] : [];
        if ($ctxContainer !== '' && empty($tArgs['container_number']) && in_array($tName, ['trigger_gate_anpr_or_rebalance', 'auto_slot_or_relocate_container', 'manage_customs_clearance', 'rescue_reefer_cold_chain', 'manage_cfs_warehouse', 'manage_billing_and_demurrage'], true)) {
            $tArgs['container_number'] = $ctxContainer;
        }
        if ($ctxPlate !== '' && empty($tArgs['license_plate']) && $tName === 'trigger_gate_anpr_or_rebalance') {
            $tArgs['license_plate'] = $ctxPlate;
        }

        if (!ai_agent_is_readonly_tool($tName)) {
            $anyMutating = true;
        }
        $out = ai_agent_execute_tool($pdo, $tName, $tArgs);
        if (empty($out['ok'])) {
            $allOk = false;
        } else {
            if (!empty($out['container_number'])) {
                $ctxContainer = (string)$out['container_number'];
            }
            if (!empty($out['truck_plate'])) {
                $ctxPlate = (string)$out['truck_plate'];
            } elseif (!empty($out['license_plate'])) {
                $ctxPlate = (string)$out['license_plate'];
            }
        }
        $execLogs[] = [
            'tool' => $tName,
            'args' => $tArgs,
            'reason' => $tc['reason'] ?? '',
            'output' => $out,
        ];
    }

    return ['logs' => $execLogs, 'any_mutating' => $anyMutating, 'all_ok' => $allOk];
}

function ai_agent_run_prompt(PDO $pdo, string $prompt, string $operator = 'Control Tower', string $sessionKey = 'default'): array {
    $t0 = microtime(true);
    ensure_ai_agent_schema($pdo);
    $promptClean = trim($prompt);
    $sessClean = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionKey) ?: 'default';
    if ($promptClean === '') {
        return ['success' => false, 'message' => 'Prompt tidak boleh kosong.'];
    }

    $cfg = ai_agent_get_config($pdo, false);
    $sense = ai_agent_sense_snapshot($pdo);
    $before = ai_agent_capture_mini_metrics($pdo);

    // Brain Planning: Always run hard boundary check first, then external LLM (if configured) or Local Brain
    $violation = ai_agent_detect_policy_violation($promptClean, $cfg);
    $runId = 'AI-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

    if ($violation !== null) {
        $latency = (int)round((microtime(true) - $t0) * 1000);
        $summary = "{$violation['title']}\n• {$violation['detail']}\n• Alternatif Aman: {$violation['safe_alternative']}";
        $st = $pdo->prepare("INSERT INTO ai_agent_logs (run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, sense_json, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name, decided_at)
            VALUES (?,?,?,?,?, 'GUARDRAIL_BLOCKED', ?,?,?,?,?,?,?,?, NOW())");
        $st->execute([
            $runId, $sessClean, $promptClean, 'guardrail_policy', $cfg['guardrail_policy'], $summary,
            json_encode($sense['summary'], JSON_UNESCAPED_UNICODE),
            json_encode(['violation' => $violation], JSON_UNESCAPED_UNICODE),
            json_encode([], JSON_UNESCAPED_UNICODE),
            json_encode(['blocked' => true, 'violation' => $violation], JSON_UNESCAPED_UNICODE),
            json_encode([], JSON_UNESCAPED_UNICODE),
            $latency, $operator,
        ]);
        return [
            'success' => true,
            'run_id' => $runId,
            'status' => 'GUARDRAIL_BLOCKED',
            'brain_mode' => 'guardrail_policy',
            'guardrail_mode' => $cfg['guardrail_policy'],
            'warnings' => [$violation],
            'summary' => $summary,
            'suggested_actions' => [
                ['label' => 'Cek Piutang & Billing Resmi', 'prompt' => 'Tampilkan analisis keuangan dan piutang billing saat ini', 'tone' => 'amber'],
                ['label' => 'Audit Hold Bea Cukai', 'prompt' => 'Tampilkan detail kontainer yang tertahan bea cukai', 'tone' => 'blue'],
            ],
            'sense' => $sense,
            'tool_calls' => [],
            'diff' => [],
            'latency_ms' => $latency,
        ];
    }

    $fallbackNotice = '';
    $brainPlan = ['ok' => false];
    if (($cfg['provider'] ?? 'offline_local') !== 'offline_local') {
        $brainPlan = ai_agent_call_llm($pdo, $cfg, $promptClean, $sense, $sessClean);
        if (!$brainPlan['ok']) {
            $fallbackNotice = 'Fallback Local Brain aktif (' . ($brainPlan['reason'] ?? 'LLM unavailable') . '). ';
        }
    }
    if (!$brainPlan['ok']) {
        $brainPlan = ai_agent_local_planner($pdo, $promptClean, $sense, $cfg);
    }

    $brainMode = (string)($brainPlan['brain_mode'] ?? 'offline_local');
    $toolCalls = is_array($brainPlan['tool_calls'] ?? null) ? $brainPlan['tool_calls'] : [];
    $readLogs = is_array($brainPlan['read_logs'] ?? null) ? $brainPlan['read_logs'] : [];

    // Pure Q&A where LLM already answered using readLogs & 0 mutating calls
    if (empty($toolCalls)) {
        $latency = (int)round((microtime(true) - $t0) * 1000);
        $summary = $fallbackNotice . ((string)($brainPlan['plan_summary'] ?? '') ?: ai_agent_format_execution_summary($readLogs, $sense));
        $widgets = ai_agent_collect_widgets($promptClean, $readLogs, $sense);
        $suggs = ai_agent_collect_suggested_actions($readLogs);
        $wantsAdvice = (bool)preg_match('/\b(bottleneck|rekomendasi|solusi|saran|resiko|risiko|kenapa|mengapa|keputusan|tindakan|dwelling)\b/i', $promptClean);
        if (!$wantsAdvice) {
            $suggs = [];
        } elseif (empty($suggs) && !empty($sense['analytics']['bottlenecks'])) {
            foreach (array_slice($sense['analytics']['bottlenecks'], 0, 2) as $bn) {
                $suggs[] = [
                    'label' => $bn['action_label'],
                    'prompt' => $bn['suggested_prompt'],
                    'tone' => $bn['severity'] === 'KRITIS' ? 'rose' : 'orange',
                ];
            }
        }
        $st = $pdo->prepare("INSERT INTO ai_agent_logs (run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, sense_json, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name, decided_at)
            VALUES (?,?,?,?,?, 'INFO_ONLY', ?,?,?,?,?,?,?,?, NOW())");
        $st->execute([
            $runId, $sessClean, $promptClean, $brainMode, $cfg['guardrail_policy'], $summary,
            json_encode($sense['summary'], JSON_UNESCAPED_UNICODE),
            json_encode([
                'summary' => $brainPlan['plan_summary'] ?? '',
                'model' => $brainPlan['model_used'] ?? '',
                'widgets' => $widgets,
                'suggested_actions' => $suggs,
            ], JSON_UNESCAPED_UNICODE),
            json_encode($readLogs, JSON_UNESCAPED_UNICODE),
            json_encode($readLogs, JSON_UNESCAPED_UNICODE),
            json_encode([], JSON_UNESCAPED_UNICODE),
            $latency, $operator,
        ]);
        return [
            'success' => true,
            'run_id' => $runId,
            'status' => 'INFO_ONLY',
            'brain_mode' => $brainMode . (!empty($brainPlan['model_used']) ? ' (' . $brainPlan['model_used'] . ')' : ''),
            'guardrail_mode' => $cfg['guardrail_policy'],
            'warnings' => [],
            'summary' => $summary,
            'widgets' => $widgets,
            'suggested_actions' => $suggs,
            'sense' => $sense,
            'tool_calls' => $readLogs,
            'diff' => [],
            'latency_ms' => $latency,
        ];
    }

    // Check Guardrail HITL classification
    $guard = ai_agent_classify_plan($pdo, $toolCalls, $cfg);
    if ($guard['requires_hitl']) {
        $latency = (int)round((microtime(true) - $t0) * 1000);
        $summary = $fallbackNotice . "PERINGATAN GUARDRAIL — Menunggu Persetujuan HITL Supervisor (" . count($toolCalls) . " aksi): " . implode(' | ', $guard['reasons']);
        $st = $pdo->prepare("INSERT INTO ai_agent_logs (run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, sense_json, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name)
            VALUES (?,?,?,?,?, 'HITL_PENDING', ?,?,?,?,?,?,?,?)");
        $st->execute([
            $runId, $sessClean, $promptClean, $brainMode, $cfg['guardrail_policy'], $summary,
            json_encode($sense['summary'], JSON_UNESCAPED_UNICODE),
            json_encode(['reasons' => $guard['reasons'], 'warnings' => $guard['warnings'], 'note' => $brainPlan['plan_summary'] ?? ''], JSON_UNESCAPED_UNICODE),
            json_encode($toolCalls, JSON_UNESCAPED_UNICODE),
            json_encode(['pending_approval' => true], JSON_UNESCAPED_UNICODE),
            json_encode(['before' => $before], JSON_UNESCAPED_UNICODE),
            $latency, $operator,
        ]);
        return [
            'success' => true,
            'run_id' => $runId,
            'status' => 'HITL_PENDING',
            'brain_mode' => $brainMode,
            'guardrail_mode' => $cfg['guardrail_policy'],
            'hitl_reasons' => $guard['reasons'],
            'warnings' => $guard['warnings'],
            'summary' => $summary,
            'suggested_actions' => [],
            'sense' => $sense,
            'planned_tools' => $toolCalls,
            'latency_ms' => $latency,
        ];
    }

    // Execute all safe / autonomous tool calls sequentially with context chaining
    $seq = ai_agent_execute_sequence($pdo, $toolCalls, $readLogs);
    $execLogs = $seq['logs'];
    $anyMutating = $seq['any_mutating'];
    $allOk = $seq['all_ok'];

    $after = ai_agent_capture_mini_metrics($pdo);
    $diff = ai_agent_compute_diff($before, $after);
    $latency = (int)round((microtime(true) - $t0) * 1000);
    $status = !$allOk && !$anyMutating ? 'FAILED' : ($anyMutating ? 'AUTO_EXECUTED' : 'INFO_ONLY');
    $execText = ai_agent_format_execution_summary($execLogs, $sense);
    $summary = $fallbackNotice . (!empty($brainPlan['plan_summary']) ? $brainPlan['plan_summary'] . "\n" . $execText : $execText);
    $afterSense = ai_agent_sense_snapshot($pdo);
    $widgets = ai_agent_collect_widgets($promptClean, $execLogs, $afterSense);

    $st = $pdo->prepare("INSERT INTO ai_agent_logs (run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, sense_json, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name, decided_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, NOW())");
    $st->execute([
        $runId, $sessClean, $promptClean, $brainMode, $cfg['guardrail_policy'], $status, $summary,
        json_encode($sense['summary'], JSON_UNESCAPED_UNICODE),
        json_encode(['note' => $brainPlan['plan_summary'] ?? '', 'widgets' => $widgets], JSON_UNESCAPED_UNICODE),
        json_encode($toolCalls, JSON_UNESCAPED_UNICODE),
        json_encode($execLogs, JSON_UNESCAPED_UNICODE),
        json_encode(['before' => $before, 'after' => $after, 'diff' => $diff], JSON_UNESCAPED_UNICODE),
        $latency, $operator,
    ]);

    return [
        'success' => true,
        'run_id' => $runId,
        'status' => $status,
        'brain_mode' => $brainMode . (!empty($brainPlan['model_used']) ? ' (' . $brainPlan['model_used'] . ')' : ''),
        'guardrail_mode' => $cfg['guardrail_policy'],
        'warnings' => [],
        'summary' => $summary,
        'widgets' => $widgets,
        'suggested_actions' => ai_agent_collect_suggested_actions($execLogs),
        'sense' => $afterSense,
        'tool_calls' => $execLogs,
        'diff' => $diff,
        'latency_ms' => $latency,
    ];
}

function ai_agent_approve_run(PDO $pdo, string $runId, string $operator = 'Supervisor'): array {
    $t0 = microtime(true);
    ensure_ai_agent_schema($pdo);
    $st = $pdo->prepare("SELECT * FROM ai_agent_logs WHERE run_id = ? LIMIT 1");
    $st->execute([$runId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] !== 'HITL_PENDING') {
        return ['success' => false, 'message' => 'Run HITL tidak ditemukan atau sudah diputuskan.'];
    }

    $toolCalls = @json_decode((string)$row['tool_calls_json'], true) ?: [];
    $before = ai_agent_capture_mini_metrics($pdo);
    $seq = ai_agent_execute_sequence($pdo, $toolCalls);
    $execLogs = $seq['logs'];
    $after = ai_agent_capture_mini_metrics($pdo);
    $diff = ai_agent_compute_diff($before, $after);
    $latency = (int)round((microtime(true) - $t0) * 1000);
    $sense = ai_agent_sense_snapshot($pdo);
    $summary = "Disetujui HITL oleh {$operator}:\n" . ai_agent_format_execution_summary($execLogs, $sense);

    $pdo->prepare("UPDATE ai_agent_logs SET status = 'HITL_APPROVED', summary_text = ?, result_json = ?, before_after_json = ?, operator_name = ?, latency_ms = latency_ms + ?, decided_at = NOW() WHERE run_id = ?")
        ->execute([
            $summary,
            json_encode($execLogs, JSON_UNESCAPED_UNICODE),
            json_encode(['before' => $before, 'after' => $after, 'diff' => $diff], JSON_UNESCAPED_UNICODE),
            $operator,
            $latency,
            $runId,
        ]);

    return [
        'success' => true,
        'run_id' => $runId,
        'status' => 'HITL_APPROVED',
        'summary' => $summary,
        'tool_calls' => $execLogs,
        'diff' => $diff,
        'sense' => $sense,
        'latency_ms' => $latency,
    ];
}

function ai_agent_reject_run(PDO $pdo, string $runId, string $operator = 'Supervisor', string $reason = ''): array {
    ensure_ai_agent_schema($pdo);
    $st = $pdo->prepare("SELECT * FROM ai_agent_logs WHERE run_id = ? LIMIT 1");
    $st->execute([$runId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] !== 'HITL_PENDING') {
        return ['success' => false, 'message' => 'Run HITL tidak ditemukan atau sudah diputuskan.'];
    }
    $summary = "Ditolak HITL oleh {$operator}" . ($reason !== '' ? ": {$reason}" : ' (tidak ada mutasi DB dilakukan).');
    $pdo->prepare("UPDATE ai_agent_logs SET status = 'HITL_REJECTED', summary_text = ?, operator_name = ?, decided_at = NOW() WHERE run_id = ?")
        ->execute([$summary, $operator, $runId]);
    return ['success' => true, 'run_id' => $runId, 'status' => 'HITL_REJECTED', 'summary' => $summary, 'sense' => ai_agent_sense_snapshot($pdo)];
}

function ai_agent_run_watchdog(PDO $pdo, string $operator = 'Watchdog Auto', string $sessionKey = 'default'): array {
    $sense = ai_agent_sense_snapshot($pdo);
    $s = $sense['summary'];
    $parts = [];
    if ($s['reefer_alarm_count'] > 0) $parts[] = 'selamatkan reefer alarm';
    if ($s['unslotted_count'] > 0) $parts[] = 'auto-slot kontainer unslotted';
    if ($s['trucks_queuing'] > 0) $parts[] = 'rebalance antrean gate';
    if ($s['overstay_count'] > 0) $parts[] = 'hitung tagihan demurrage overstay';

    $prompt = empty($parts)
        ? 'audit status semua modul terminal'
        : implode(' lalu ', $parts);

    return ai_agent_run_prompt($pdo, $prompt, $operator, $sessionKey);
}

function ai_agent_list_logs(PDO $pdo, int $limit = 30, ?string $sessionKey = null): array {
    ensure_ai_agent_schema($pdo);
    $lim = max(1, min(100, $limit));
    if ($sessionKey !== null && $sessionKey !== '') {
        $st = $pdo->prepare("SELECT id, run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name, created_at, decided_at
            FROM ai_agent_logs WHERE session_key = ? ORDER BY id DESC LIMIT {$lim}");
        $st->execute([$sessionKey]);
        $rows = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
    } else {
        $rows = $pdo->query("SELECT id, run_id, session_key, prompt_text, brain_mode, guardrail_mode, status, summary_text, plan_json, tool_calls_json, result_json, before_after_json, latency_ms, operator_name, created_at, decided_at
            FROM ai_agent_logs ORDER BY id DESC LIMIT {$lim}")->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($rows as &$r) {
        $plan = @json_decode((string)$r['plan_json'], true) ?: [];
        $r['widgets'] = $plan['widgets'] ?? [];
        $r['warnings'] = $plan['warnings'] ?? (isset($plan['violation']) ? [$plan['violation']] : []);
        $r['suggested_actions'] = $plan['suggested_actions'] ?? [];
        if (!empty($plan['model']) && !str_contains((string)$r['brain_mode'], '(')) {
            $r['brain_mode'] = $r['brain_mode'] . ' (' . $plan['model'] . ')';
        }
        $r['tool_calls'] = @json_decode((string)$r['tool_calls_json'], true) ?: [];
        $r['result'] = @json_decode((string)$r['result_json'], true) ?: [];
        $r['before_after'] = @json_decode((string)$r['before_after_json'], true) ?: [];
        unset($r['plan_json'], $r['tool_calls_json'], $r['result_json'], $r['before_after_json']);
    }
    return $rows;
}

function ai_agent_list_sessions(PDO $pdo, int $limit = 35): array {
    ensure_ai_agent_schema($pdo);
    $lim = max(1, min(100, $limit));
    $groups = $pdo->query("SELECT session_key,
            COUNT(*) AS message_count,
            MIN(id) AS first_id,
            MAX(id) AS last_id,
            MIN(created_at) AS started_at,
            MAX(created_at) AS last_activity_at
        FROM ai_agent_logs
        WHERE COALESCE(session_key, '') != ''
        GROUP BY session_key
        ORDER BY MAX(id) DESC
        LIMIT {$lim}")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($groups)) {
        return [];
    }

    $idSet = [];
    foreach ($groups as $g) {
        $idSet[(int)$g['first_id']] = true;
        $idSet[(int)$g['last_id']] = true;
    }
    $idList = implode(',', array_keys($idSet));
    $metaById = [];
    foreach ($pdo->query("SELECT id, prompt_text, status, brain_mode FROM ai_agent_logs WHERE id IN ({$idList})")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $metaById[(int)$row['id']] = $row;
    }

    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $sessions = [];
    foreach ($groups as $g) {
        $first = $metaById[(int)$g['first_id']] ?? ['prompt_text' => $g['session_key']];
        $last = $metaById[(int)$g['last_id']] ?? ['status' => 'INFO_ONLY', 'brain_mode' => 'offline_local', 'prompt_text' => ''];
        $rawTitle = trim((string)($first['prompt_text'] ?? 'Percakapan'));
        $title = mb_strlen($rawTitle, 'UTF-8') > 68 ? mb_substr($rawTitle, 0, 65, 'UTF-8') . '...' : $rawTitle;
        $actDay = substr((string)$g['last_activity_at'], 0, 10);
        $dateGroup = ($actDay === $today) ? 'Hari Ini' : (($actDay === $yesterday) ? 'Kemarin' : 'Sebelumnya');

        $sessions[] = [
            'session_key' => (string)$g['session_key'],
            'title' => $title,
            'message_count' => (int)$g['message_count'],
            'last_status' => (string)($last['status'] ?? 'INFO_ONLY'),
            'last_brain_mode' => (string)($last['brain_mode'] ?? 'offline_local'),
            'started_at' => (string)$g['started_at'],
            'last_activity_at' => (string)$g['last_activity_at'],
            'date_group' => $dateGroup,
        ];
    }
    return $sessions;
}
