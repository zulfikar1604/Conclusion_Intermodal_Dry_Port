<?php
// =============================================================================
// MODUL: MANAJEMEN STACKING CONTAINER YARD REAL-TIME (YMS)
// File: pages/yard.php
// Proyek: Conclusion Intermodal Dry Port (CIDP) 35 Ha — Yard Management System
// PIC: Juan Gamaliel (Yard Planner & Data Integration) & Armansyah Muchtarrom (IoT & RTK GNSS)
// =============================================================================

$yard_info = [
    'pic'    => 'Juan Gamaliel & Armansyah Muchtarrom',
    'role'   => 'Yard Planning Specialist & IoT Infrastructure Specialist',
    'desc'   => 'Matriks Okupansi Yard Real-Time (Blok–Bay–Row–Tier), mitigasi Container Relocation Problem (CRP), dan telemetri RTK GNSS alat berat.',
    'icon'   => 'fa-boxes-stacked',
    'status' => 'Matriks YMS Real-Time & RTK Terintegrasi'
];

// KPI Ringkas Yard Lapangan (dihitung nyata dari SSoT MySQL & Matriks CY)
$yard_kpis = [
    [
        'label' => 'Kapasitas Matriks CY',
        'val' => '1.024',
        'unit' => 'Slot CY',
        'sub' => '8 Blok Penumpukan',
        'icon' => 'fa-cubes-stacked',
        'color' => 'blue'
    ],
    [
        'label' => 'Okupansi Yard Aktif',
        'val' => '0,0%',
        'unit' => '(0 Slot / 0 TEUs)',
        'sub' => 'Real-Time SSoT',
        'icon' => 'fa-chart-pie',
        'color' => 'emerald'
    ],
    [
        'label' => 'Rasio Reshuffle',
        'val' => '4,2%',
        'unit' => 'Rasio CRP',
        'sub' => 'Target < 8%',
        'icon' => 'fa-arrows-rotate',
        'color' => 'purple'
    ],
    [
        'label' => 'Dwell Time',
        'val' => '3,1',
        'unit' => 'Hari',
        'sub' => 'Kawasan Pabean',
        'icon' => 'fa-clock-rotate-left',
        'color' => 'amber'
    ],
    [
        'label' => 'Armada MHE',
        'val' => '15',
        'unit' => 'Unit MHE',
        'sub' => 'RS, RTG, FL & TT',
        'icon' => 'fa-truck-monster',
        'color' => 'cyan'
    ]
];

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
if (isset($pdo) && $pdo instanceof PDO) { ensure_integration_schema($pdo); }

// Handle Form Aksi POST (Relokasi Kontainer / VMT Dispatch)
$yard_alert = null;
$triggerYardTwinSync = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['yard_action'])) {
    if ($_POST['yard_action'] === 'relocate_container') {
        $ctr_num   = strtoupper(trim($_POST['container_number'] ?? ''));
        $to_block  = trim($_POST['to_block'] ?? 'A');
        $to_bay    = intval($_POST['to_bay'] ?? 1);
        $to_row    = intval($_POST['to_row'] ?? 1);
        $to_tier   = intval($_POST['to_tier'] ?? 1);
        $equip_id_raw  = trim($_POST['equipment_id'] ?? '');
        $operator_raw  = trim($_POST['operator_name'] ?? '');

        if (!empty($ctr_num) && isset($pdo)) {
            try {
                // Validasi slot tujuan & anti-bentrok SSoT
                $val = yard_validate_slot($pdo, strtoupper($to_block), $to_bay, $to_row, $to_tier, $ctr_num);
                if (!$val['ok']) {
                    throw new Exception($val['message']);
                }
                $relRule  = cidp_resolve_block_operator($pdo, $val['block'], $equip_id_raw !== '' ? $equip_id_raw : null, $operator_raw !== '' ? $operator_raw : null);
                $equip_id = $relRule['equipment_id'];
                $operator = $relRule['operator_name'];

                // Ambil posisi lama
                $stmtOld = $pdo->prepare("SELECT block, bay, `row`, tier FROM containers WHERE container_number = ? LIMIT 1");
                $stmtOld->execute([$ctr_num]);
                $oldPos = $stmtOld->fetch(PDO::FETCH_ASSOC);
                $from_block = $oldPos['block'] ?? 'A';
                $from_bay   = yard_format_coord($oldPos['bay'] ?? 1);
                $from_row   = yard_format_coord($oldPos['row'] ?? 1);
                $from_tier  = yard_format_coord($oldPos['tier'] ?? 1);

                // Update posisi baru di containers & restack kolom asal jika perlu
                $stmtUp = $pdo->prepare("UPDATE containers SET block = ?, bay = ?, `row` = ?, tier = ?, status = 'in_yard' WHERE container_number = ?");
                $stmtUp->execute([$val['block'], $val['bay'], $val['row'], $val['tier'], $ctr_num]);
                if (function_exists('cidp_restack_column_after_pickup')) {
                    cidp_restack_column_after_pickup($pdo, strtoupper($from_block), max(1, (int)$from_bay), max(1, (int)$from_row), max(1, (int)$from_tier));
                }
                if (strtoupper((string)$val['block']) === 'REEFER' && function_exists('cidp_reefer_auto_plugin')) {
                    cidp_reefer_auto_plugin($pdo, $ctr_num, ['source' => "Relokasi VMT {$equip_id} -> Blok REEFER"]);
                } elseif (strtoupper((string)$val['block']) === 'CFS' && function_exists('cidp_cfs_assign_free_ramp_auto')) {
                    cidp_cfs_assign_free_ramp_auto($pdo, ['container_number' => $ctr_num, 'job_type' => 'STRIPPING', 'source' => "Relokasi VMT {$equip_id} -> CFS"]);
                } elseif (strtoupper((string)$val['block']) === 'D' && function_exists('cidp_mark_block_d_rail_buffer')) {
                    cidp_mark_block_d_rail_buffer($pdo, $ctr_num);
                }
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $ctr_num);
                }

                // Catat ke yard_events
                $stmtEv = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier, to_block, to_bay, to_row, to_tier, operator_name, notes, created_at) VALUES ('RELOCATION', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmtEv->execute([$ctr_num, $equip_id, $from_block, $from_bay, $from_row, $from_tier, $val['block'], $val['bay'], $val['row'], $val['tier'], $operator, "Relokasi VMT oleh $equip_id ke {$val['code']}"]);

                // Update equipment status ke idle, GPS presisi 3D, tutup Work Order shifting/inspeksi, & billing
                $yCenters = ['A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'REEFER' => [770.0, 250.0], 'EMPTY' => [1005.0, 250.0]];
                $yc = $yCenters[$val['block']] ?? [490.0, 250.0];
                $ygx = round($yc[0] + (((int)$val['bay'] - 1) % 3 - 1) * 51.18, 1);
                $ygy = in_array($equip_id, ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true) ? $yc[1] : round($yc[1] + (((int)$val['row'] - 1) % 4 - 1.5) * 33.58, 1);
                $stmtEq = $pdo->prepare("UPDATE equipment SET current_container = NULL, operator_name = ?, last_block = ?, gps_x = ?, gps_y = ?, status = 'idle', hours_today = hours_today + 0.1, last_updated = NOW() WHERE equipment_id = ?");
                $stmtEq->execute([$operator, $val['block'], $ygx, $ygy, $equip_id]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type IN ('SHIFTING_YARD', 'MOVE_TO_INSPECTION', 'MOVE_TO_REPAIR') AND status IN ('QUEUED', 'IN_PROGRESS')")
                    ->execute([$equip_id, $operator, $ctr_num]);
                accrue_billing($pdo, $ctr_num, "Relokasi Yard ($from_block -> {$val['block']})", 'lolo_amount', 200000);

                cidp_invalidate_live_twin_cache();
                $triggerYardTwinSync = true;

                $warnNote = !empty($val['gravity_warning']) ? (' <br><span class="text-amber-700 font-semibold">' . htmlspecialchars($val['gravity_warning']) . '</span>') : '';
                $yard_alert = [
                    'type' => 'success',
                    'title' => 'Relokasi Kontainer Berhasil (VMT RTK Synchronized)',
                    'msg' => "Peti kemas <strong>$ctr_num</strong> berhasil dipindahkan oleh <strong>$equip_id</strong> ke <strong>Blok {$val['block']} (Bay {$val['bay']} &bull; Row {$val['row']} &bull; Tier {$val['tier']})</strong>. Data tersinkronisasi di seluruh modul.{$warnNote}"
                ];
            } catch (Exception $e) {
                $yard_alert = ['type' => 'error', 'title' => 'Gagal Relokasi Yard', 'msg' => $e->getMessage()];
            }
        }
    }
}

// Sinkronisasi Data Nyata dari Basis Data MySQL (containers)
$yard_containers = [];
$db_all_containers = [];
$yard_initial_twin = [];
if (isset($pdo)) {
    try {
        $stmtC = $pdo->query("SELECT * FROM containers WHERE status = 'in_yard' ORDER BY id ASC");
        $rawYard = $stmtC->fetchAll(PDO::FETCH_ASSOC);
        $db_all_containers = $rawYard;
        $validCyBlocks = array_values(array_diff(array_keys(yard_block_catalog()), ['CFS']));

        $live_mapped = [];
        foreach ($rawYard as $c) {
            $blkRaw = !empty($c['block']) ? strtoupper(trim($c['block'])) : '';
            if ($blkRaw === 'RAIL') $blkRaw = 'D';
            // Kecualikan kontainer yang sedang di GATE/OUTSIDE/CFS agar tidak menumpuk palsu ke Blok A
            if ($blkRaw === '' || !in_array($blkRaw, $validCyBlocks, true)) {
                continue;
            }

            $cargoType = strtolower(trim($c['cargo_type'] ?? 'dry'));
            $blk = $blkRaw;

            if ($blk === 'REEFER' || $cargoType === 'reefer') {
                $tipe = 'reefer';
            } elseif ($blk === 'DG' || $blk === 'E' || $cargoType === 'dg') {
                $tipe = 'dg_hazard';
            } elseif ($blk === 'B') {
                $tipe = 'laden_imp';
            } elseif ($blk === 'C' || $blk === 'EMPTY') {
                $tipe = 'domestic';
            } elseif ($blk === 'D') {
                $tipe = 'buffer_rail';
            } else {
                $tipe = 'laden_exp';
            }

            $grossKg = (float)($c['gross_weight_kg'] ?? 24000);
            $cornerLoadKn = round(($grossKg * 9.81 / 4) / 1000, 1);
            $tierNum = max(1, (int)($c['tier'] ?? 1));
            $ginTs = !empty($c['gate_in_time']) ? strtotime($c['gate_in_time']) : (!empty($c['created_at']) ? strtotime($c['created_at']) : time());
            $dwellHours = max(0, (int)round((time() - $ginTs) / 3600));
            $dDays = (int)floor($dwellHours / 24);
            $dRem  = $dwellHours % 24;
            $dwellStr = ($dwellHours === 0) ? '< 1j' : (($dDays > 0 ? "{$dDays}h " : "") . "{$dRem}j");

            $live_mapped[] = [
                'id'               => $c['container_number'],
                'iso'              => $c['iso_code'] ? ($c['iso_code'] . ' (' . ($c['size_type'] ?? '40ft') . ')') : '42G1 (40ft GP)',
                'tipe'             => $tipe,
                'blok'             => $blk,
                'bay'              => max(1, (int)($c['bay'] ?? 1)),
                'row'              => max(1, (int)($c['row'] ?? 1)),
                'tier'             => $tierNum,
                'berat'            => number_format($grossKg, 0, ',', '.') . ' kg',
                'gross_kg'         => $grossKg,
                'point_load'       => $cornerLoadKn . ' kN / corner',
                'pavement_status'  => 'PQC 800 kN/m² (Aman)',
                'stability_factor' => ($grossKg >= 22000 ? 'SF 3.1 (>1.5 BMKG)' : 'SF 2.4 (>1.5 BMKG)'),
                'layer_type'       => ($tierNum === 1 ? 'Tier 1 (Heavy Base Foundation)' : ($tierNum === 2 ? 'Tier 2 (Intermediate)' : 'Tier ' . $tierNum . ' (Top Layer)')),
                'line'             => !empty($c['owner_company']) ? $c['owner_company'] : 'Shipping Carrier',
                'pod'              => ($blk === 'B' ? 'Cikarang (IDCBI)' : ($blk === 'C' ? 'Surabaya (IDSUB)' : 'Tg. Priok / Ekspor')),
                'dwell'            => $dwellStr,
                'pabean'           => (in_array(strtoupper((string)($c['customs_status'] ?? '')), ['SPPB_CLEARED', 'NPE_ISSUED'], true) ? 'Clearence Terbit (Hijau)' : (in_array(strtoupper((string)($c['customs_status'] ?? '')), ['RED_LANE', 'RED_LANE_CHECK', 'DOC_HOLD', 'VGM_HOLD'], true) ? 'Hold / Jalur Merah' : 'Pemeriksaan Pabean')),
                'customs_status'   => $c['customs_status'] ?? 'PENDING',
                'seal'             => !empty($c['seal_number']) ? $c['seal_number'] : '-',
                'rtk'              => ($yard_block_op_rules[$blk]['equipment_id'] ?? 'RS-01') . ' (Akurasi 1.2cm)',
                'is_live_db'       => true
            ];
        }
        $yard_containers = $live_mapped;
        $yard_initial_twin = get_live_twin_state($pdo, true);
        $__initYm = $yard_initial_twin['physical']['yard_matrix_stats'] ?? [];
        $__totSlotsKpi = (int)($__initYm['total_slots'] ?? 1024);
        $__occSlotsKpi = (int)($__initYm['occupied_yard_slots'] ?? count($yard_containers));
        $__teuKpi      = (int)($__initYm['teus_in_yard'] ?? 0);
        $__pctKpi      = (float)($__initYm['occupancy_pct'] ?? ($__totSlotsKpi > 0 ? round(($__occSlotsKpi / $__totSlotsKpi) * 100, 1) : 0.0));
        $yard_kpis[0]['val']  = number_format($__totSlotsKpi, 0, ',', '.');
        $yard_kpis[1]['val']  = number_format($__pctKpi, 1, ',', '.') . '%';
        $yard_kpis[1]['unit'] = "({$__occSlotsKpi} Slot / {$__teuKpi} TEUs)";

        // SSoT KPI dinamis: CRP Reshuffle Ratio, Rata-rata Dwell Time & Armada MHE dari MySQL
        try {
            $evTot = max(1, (int)$pdo->query("SELECT COUNT(*) FROM yard_events")->fetchColumn());
            $evReloc = (int)$pdo->query("SELECT COUNT(*) FROM yard_events WHERE event_type IN ('RELOCATION','CRP_RESHUFFLE')")->fetchColumn();
            $crpPct = round(($evReloc / $evTot) * 100, 1);
            $yard_kpis[2]['val'] = number_format($crpPct, 1, ',', '.') . '%';

            $avgH = $pdo->query("SELECT AVG(TIMESTAMPDIFF(HOUR, gate_in_time, NOW())) FROM containers WHERE status IN ('in_yard','in_transit') AND gate_in_time IS NOT NULL")->fetchColumn();
            $avgD = ($avgH !== false && $avgH !== null) ? round(((float)$avgH) / 24.0, 1) : 0.0;
            $yard_kpis[3]['val'] = count($yard_containers) > 0 ? number_format($avgD, 1, ',', '.') : '0,0';

            $eqAct = (int)$pdo->query("SELECT COUNT(*) FROM equipment WHERE status <> 'maintenance'")->fetchColumn();
            $yard_kpis[4]['val'] = (string)$eqAct;
        } catch (Throwable $e) {}
    } catch (Exception $e) {}
}

$yard_block_op_rules = isset($pdo) ? cidp_get_block_operator_map($pdo) : cidp_default_block_operator_catalog();
$yard_eq_list = [];
if (isset($pdo)) {
    try {
        $yard_eq_list = $pdo->query("SELECT equipment_id, equipment_type, brand_model, operator_name FROM equipment ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

// Data Antrean Alokasi Slot Masuk (Yard Planner), Kontainer Sudah Dialokasikan (Menunggu Alat Berat), & Riwayat Penataan Yard
$slot_unassigned_rows = [];
$slot_assigned_rows   = [];
$yard_active_wos      = [];
$yard_history_logs    = [];

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        if (function_exists('cidp_auto_sync_rail_work_orders')) {
            cidp_auto_sync_rail_work_orders($pdo);
        }
        // 1. Kontainer baru masuk Gate/Rel (in_transit / on_rail): pisahkan yang BELUM punya koordinat slot vs SUDAH dialokasikan
        $stmtPutQ = $pdo->query("
            SELECT c.*,
                   COALESCE((SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number ORDER BY t.id DESC LIMIT 1),
                            (SELECT p.truck_plate FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                            'Kereta / Gate') AS carrier_ref,
                   COALESCE((SELECT t.target_block FROM trucks t WHERE t.container_number = c.container_number ORDER BY t.id DESC LIMIT 1),
                            (SELECT p.target_block FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                            '') AS pref_block
            FROM containers c
            WHERE (c.status = 'in_transit' OR (c.status = 'on_rail' AND COALESCE(c.flow_direction,'IMPORT_FULL') NOT LIKE 'EXPORT%' AND COALESCE(c.lifecycle_state,'') <> 'LOADED_TO_RAIL_TRUCK'))
            ORDER BY c.id DESC
        ");
        foreach ($stmtPutQ->fetchAll(PDO::FETCH_ASSOC) as $pq) {
            if (!empty($pq['bay'])) {
                $slot_assigned_rows[] = $pq;
                continue;
            }
            $prefB = strtoupper(trim((string)($pq['pref_block'] ?: '')));
            if (!in_array($prefB, ['A','B','C','D','E','DG','EMPTY','REEFER'], true)) {
                $cg = strtolower((string)($pq['cargo_type'] ?? 'dry'));
                $prefB = ($cg === 'reefer') ? 'REEFER' : (($cg === 'dg') ? 'DG' : (($cg === 'empty') ? 'EMPTY' : 'B'));
            }
            $recSlot = function_exists('cidp_recommend_yard_slot')
                ? cidp_recommend_yard_slot($pdo, $pq, $prefB)
                : ['block' => $prefB, 'bay' => 1, 'row' => 1, 'tier' => 1];
            $pq['rec_block'] = $recSlot['block'] ?? $prefB;
            $pq['rec_bay']   = (int)($recSlot['bay'] ?? 1);
            $pq['rec_row']   = (int)($recSlot['row'] ?? 1);
            $pq['rec_tier']  = (int)($recSlot['tier'] ?? 1);
            $slot_unassigned_rows[] = $pq;
        }

        // 2. Sinkronkan Work Order Aktif Lapangan (Rail, Lift-On, Lift-Off, Relokasi)
        try {
            $stmtYWo = $pdo->query("
                SELECT w.*, c.cargo_type, c.customs_status, c.load_status, c.departure_mode,
                       (SELECT rt.status FROM reefer_telemetry rt WHERE UPPER(rt.container_number) = UPPER(w.container_number) ORDER BY rt.id DESC LIMIT 1) AS reefer_plug_status
                FROM work_orders w
                LEFT JOIN containers c ON UPPER(c.container_number) = UPPER(w.container_number)
                WHERE w.status IN ('QUEUED', 'IN_PROGRESS')
                ORDER BY FIELD(w.priority, 'URGENT_CLOSING', 'RED_LANE', 'HIGH', 'NORMAL'), w.id DESC
                LIMIT 30
            ");
            $yard_active_wos = $stmtYWo->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $yard_active_wos = [];
        }

        // 3. Laporan Riwayat Alokasi Slot & Penataan Yard
        $stmtHist = $pdo->query("
            SELECT id, event_type, container_number, equipment_id, from_block, from_bay, from_row, from_tier,
                   to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at
            FROM yard_events
            WHERE event_type IN ('SLOT_ASSIGNED','STACKING','CONTAINER_STACK','RELOCATION','CRP_RESHUFFLE','LIFT_ON_OUTBOUND','PICKING_OUTBOUND')
            ORDER BY id DESC
            LIMIT 40
        ");
        $yard_history_logs = $stmtHist->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}
$yard_occupied_map = (isset($pdo) && function_exists('cidp_get_occupied_yard_map')) ? cidp_get_occupied_yard_map($pdo) : [];
$yard_block_cat    = function_exists('yard_block_catalog') ? yard_block_catalog() : [];
$__woContainers = [];
foreach ($yard_active_wos as $__yw) { $__woContainers[strtoupper((string)$__yw['container_number'])] = true; }
foreach ($slot_assigned_rows as $__sa) { $__woContainers[strtoupper((string)$__sa['container_number'])] = true; }
$yard_wo_total_cnt = count($__woContainers);
?>

<!-- Alert Feedback Pasca Aksi Relokasi -->
<?php if ($yard_alert): ?>
<div class="mb-4 p-4 rounded-xl border flex items-start space-x-3 animate-fadeIn <?= $yard_alert['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-900' ?>">
    <div class="w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 <?= $yard_alert['type'] === 'success' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700' ?>">
        <i class="fa-solid <?= $yard_alert['type'] === 'success' ? 'fa-check' : 'fa-info' ?>"></i>
    </div>
    <div class="flex-1 min-w-0">
        <h4 class="text-sm font-bold"><?= $yard_alert['title'] ?></h4>
        <p class="text-xs mt-0.5"><?= $yard_alert['msg'] ?></p>
    </div>
    <button onclick="this.parentElement.remove()" class="text-gray-400 hover:text-gray-600">
        <i class="fa-solid fa-xmark"></i>
    </button>
</div>
<?php endif; ?>

<div id="yardPageRoot" class="space-y-2.5 pb-12" data-trigger-sync="<?= $triggerYardTwinSync ? '1' : '0' ?>">
    <!-- Header Modul: Compact Executive Style (Aligned with Sidebar) -->
    <div class="bg-white rounded-xl px-3 py-2 shadow-2xs border border-slate-200/80 mb-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-orange-50 border border-orange-200/70 text-orange-600 flex items-center justify-center text-xs shadow-2xs flex-shrink-0">
                <i class="fa-solid <?= $yard_info['icon'] ?>"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13px] font-extrabold tracking-tight text-slate-900">Manajemen Stacking Yard &amp; Matriks Okupansi (Blok–Bay–Row–Tier)</h1>
                    <span class="px-1.5 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded text-[9px] font-bold flex items-center">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1 animate-pulse"></span><?= $yard_info['status'] ?>
                    </span>
                    <span id="yardHeaderBoxCount" class="px-1.5 py-0.5 bg-blue-50 text-blue-700 border border-blue-200 rounded text-[9px] font-bold">
                        MySQL Sync (<?= count($yard_containers) ?> Box)
                    </span>
                    <span class="px-1.5 py-0.5 bg-orange-50 text-orange-700 border border-orange-200 rounded text-[9px] font-bold">
                        RTK GNSS &lt;1.4cm
                    </span>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5 self-start sm:self-auto flex-shrink-0">
            <a href="dashboard.php?page=twin&view=yard" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center space-x-1.5">
                <i class="fa-solid fa-cubes text-[#0170b9] text-[10px]"></i>
                <span>Digital Twin 3D</span>
            </a>
            <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white text-[11px] font-bold rounded-lg shadow-xs transition flex items-center space-x-1.5">
                <i class="fa-solid fa-dolly text-amber-300 text-[10px]"></i>
                <span>Ke Tahap 4: Alat Berat (<?= $yard_wo_total_cnt ?> Work Order)</span>
            </a>
            <button onclick="openModalYardRelocate()" class="px-2.5 py-1 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white text-[11px] font-bold rounded-lg shadow-xs transition flex items-center space-x-1.5 cursor-pointer">
                <i class="fa-solid fa-arrows-up-down-left-right text-[10px]"></i>
                <span>Shifting / Relokasi Slot</span>
            </button>
        </div>
    </div>

    <!-- KPI Micro-Cards (High-Density Executive Grid) -->
    <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-5 gap-2 mb-2.5">
        <?php foreach ($yard_kpis as $kIdx => $kpi): ?>
            <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between transition-all hover:border-orange-200">
                <div class="min-w-0 pr-2">
                    <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5"><?= $kpi['label'] ?></p>
                    <div class="flex items-baseline space-x-1">
                        <h3 id="yardKpiVal-<?= (int)$kIdx ?>" class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight truncate"><?= $kpi['val'] ?></h3>
                        <span id="yardKpiUnit-<?= (int)$kIdx ?>" class="text-[9px] text-<?= $kpi['color'] ?>-600 font-bold"><?= $kpi['unit'] ?></span>
                    </div>
                    <p class="text-[9px] text-slate-500 font-semibold mt-0.5 truncate"><?= $kpi['sub'] ?></p>
                </div>
                <div class="w-7 h-7 rounded-lg bg-slate-50 text-<?= $kpi['color'] ?>-600 flex items-center justify-center text-[11px] flex-shrink-0 shadow-2xs">
                    <i class="fa-solid <?= $kpi['icon'] ?>"></i>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- ======================================================================= -->
    <!-- STASIUN TAHAP 3 (YARD PLANNER): ALOKASI KOORDINAT SLOT BLOK-BAY-ROW-TIER -->
    <!-- ======================================================================= -->
    <div id="yardStationRelayPanel" class="bg-white rounded-2xl p-4 border border-slate-200/90 shadow-xs space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
            <div class="flex items-center gap-2">
                <span class="w-8 h-8 rounded-xl bg-blue-50 text-[#004b87] border border-blue-200 flex items-center justify-center text-xs shrink-0">
                    <i class="fa-solid fa-map-pin"></i>
                </span>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h3 class="text-xs sm:text-sm font-extrabold text-slate-900">Alokasi Slot Yard</h3>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-black bg-amber-100 text-amber-900 border border-amber-200"><?= count($slot_unassigned_rows) ?> Menunggu Slot</span>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-1.5 text-[11px]">
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold flex items-center gap-1.5">
                    <span>Tahap 4: Buka Alat Berat (Work Order)</span>
                    <span class="px-1.5 py-0.2 rounded-full bg-amber-400 text-slate-950 font-mono text-[9.5px]"><?= $yard_wo_total_cnt ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>

        <?php if (!empty($slot_assigned_rows)): ?>
        <div class="p-3 rounded-xl bg-emerald-50/80 border border-emerald-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
            <div class="flex items-center gap-2 flex-wrap">
                <i class="fa-solid fa-circle-check text-emerald-600"></i>
                <span class="font-bold text-emerald-950"><?= count($slot_assigned_rows) ?> kontainer sudah ditetapkan slotnya &amp; siap di-Lift-Off oleh Alat Berat:</span>
                <?php foreach (array_slice($slot_assigned_rows, 0, 5) as $sa): ?>
                    <span class="px-2 py-0.5 rounded bg-white border border-emerald-200 font-mono font-bold text-emerald-800 text-[10.5px]">
                        <?= htmlspecialchars($sa['container_number']) ?> &rarr; <?= htmlspecialchars($sa['block']) ?>-B<?= str_pad((string)$sa['bay'], 2, '0', STR_PAD_LEFT) ?>-R<?= str_pad((string)$sa['row'], 2, '0', STR_PAD_LEFT) ?>-T<?= str_pad((string)$sa['tier'], 2, '0', STR_PAD_LEFT) ?>
                    </span>
                <?php endforeach; ?>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                <button type="button" onclick="runBatchLiftOffToYard(<?= count($slot_assigned_rows) + count($slot_unassigned_rows) ?>, this)" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-[11px] shadow-2xs cursor-pointer inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-layer-group"></i>
                    <span>Tumpuk Semua ke Yard (<?= count($slot_assigned_rows) + count($slot_unassigned_rows) ?> Box)</span>
                </button>
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] shrink-0">
                    Buka Alat Berat &rarr;
                </a>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($yard_active_wos)): ?>
        <div class="p-3 rounded-xl bg-blue-50/70 border border-blue-200 space-y-2 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2 font-bold text-[#004b87]">
                    <i class="fa-solid fa-clipboard-check text-[#0170b9]"></i>
                    <span>Work Order Aktif Lapangan &amp; Siding Rel (<?= count($yard_active_wos) ?> Antrean)</span>
                </div>
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-[10.5px]">
                    Jalankan di Alat Berat &rarr;
                </a>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
                <?php foreach (array_slice($yard_active_wos, 0, 9) as $ywo):
                    $isRailYwo = (($ywo['wo_type'] ?? '') === 'LOAD_YARD_TO_RAIL');
                    $ywoDest = $isRailYwo
                        ? ('Rel ' . ($ywo['train_code'] ?: 'KA 2519'))
                        : (($ywo['to_block'] ?: 'YARD') . (!empty($ywo['to_bay']) ? sprintf('-B%02d', (int)$ywo['to_bay']) : ''));
                    $ywoCust = strtoupper((string)($ywo['customs_status'] ?? 'PENDING'));
                    $ywoFull = (strtoupper((string)($ywo['load_status'] ?? 'FULL')) === 'FULL');
                    $ywoNpeOk = !$ywoFull || in_array($ywoCust, ['SPPB_CLEARED', 'NPE_ISSUED'], true);
                    $ywoRfStat = strtoupper((string)($ywo['reefer_plug_status'] ?? ''));
                    $ywoRfPlug = (strtolower((string)($ywo['cargo_type'] ?? '')) === 'reefer' && in_array($ywoRfStat, ['NORMAL', 'ALARM', 'PLUGGED'], true));
                ?>
                <div class="p-2.5 rounded-lg bg-white border border-slate-200 flex items-center justify-between gap-2">
                    <div class="min-w-0">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="font-mono font-extrabold text-[#004b87] text-[11px]"><?= htmlspecialchars($ywo['wo_number']) ?></span>
                            <span class="px-1.5 py-0.2 rounded text-[9px] font-bold <?= $isRailYwo ? 'bg-indigo-100 text-indigo-800' : 'bg-slate-100 text-slate-700' ?>"><?= htmlspecialchars($ywo['wo_type']) ?></span>
                        </div>
                        <div class="font-mono font-bold text-slate-900 text-[11px] mt-0.5">
                            <?= htmlspecialchars($ywo['container_number']) ?> &bull; <span class="text-slate-500"><?= htmlspecialchars($ywo['from_location'] ?: '-') ?> &rarr; <?= htmlspecialchars($ywoDest) ?></span>
                        </div>
                        <div class="text-[9.5px] text-slate-500 mt-0.5">
                            Alat: <strong><?= htmlspecialchars($ywo['equipment_id'] ?: 'RTG-01') ?></strong>
                            <?php if ($isRailYwo && !$ywoNpeOk): ?>
                                &bull; <span class="text-amber-700 font-bold">Tunggu NPE/SPPB</span>
                            <?php elseif ($ywoRfPlug): ?>
                                &bull; <span class="text-rose-700 font-bold">Steker 380V Aktif</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="shrink-0">
                        <?php if ($isRailYwo && $ywoNpeOk && !$ywoRfPlug): ?>
                            <a href="dashboard.php?page=intermodal&search=<?= urlencode($ywo['container_number']) ?>" class="px-2 py-1 rounded bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10px] whitespace-nowrap">
                                Muat KA &rarr;
                            </a>
                        <?php elseif ($isRailYwo && !$ywoNpeOk): ?>
                            <a href="dashboard.php?page=customs&search=<?= urlencode($ywo['container_number']) ?>" class="px-2 py-1 rounded bg-amber-500 hover:bg-amber-600 text-white font-extrabold text-[10px] whitespace-nowrap">
                                NPE BC &rarr;
                            </a>
                        <?php else: ?>
                            <a href="dashboard.php?page=alat&mode=<?= $isRailYwo ? 'lifton' : 'all' ?>#alatWorkOrderPanel" class="px-2 py-1 rounded bg-[#0170b9] hover:bg-[#004b87] text-white font-extrabold text-[10px] whitespace-nowrap">
                                Alat Berat &rarr;
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (empty($slot_unassigned_rows)): ?>
        <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-sm shrink-0"><i class="fa-solid fa-check"></i></span>
                <div>
                    <strong class="text-slate-800 block">Semua kontainer sudah dialokasikan slot.</strong>
                </div>
            </div>
            <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3 py-1.5 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white font-extrabold text-[11px] shrink-0">
                <i class="fa-solid fa-camera mr-1"></i>Tahap 2: Scan Gate-In
            </a>
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-slate-500 uppercase text-[10px] font-extrabold border-b border-slate-200">
                        <th class="py-2 px-2.5">Kontainer &amp; Truk Pengantar</th>
                        <th class="py-2 px-2.5">Tipe Kargo &amp; Berat VGM</th>
                        <th class="py-2 px-2.5">Tentukan Koordinat Kosong (Blok &bull; Bay &bull; Row &bull; Tier)</th>
                        <th class="py-2 px-2.5 text-right">Kirim Work Order ke Alat Berat</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($slot_unassigned_rows as $pIdx => $pq):
                        $rowKey = 'pq_' . (int)$pIdx;
                        $rowRule = $yard_block_op_rules[strtoupper((string)$pq['rec_block'])] ?? $yard_block_op_rules['A'];
                    ?>
                    <tr class="hover:bg-blue-50/40 transition">
                        <td class="py-2.5 px-2.5">
                            <div class="font-mono font-black text-[#004b87] text-xs"><?= htmlspecialchars($pq['container_number']) ?></div>
                            <div class="text-[10.5px] text-slate-500">Pengantar: <strong class="font-mono text-slate-800"><?= htmlspecialchars($pq['carrier_ref']) ?></strong> &bull; <?= $pq['status'] === 'on_rail' ? 'Asal Siding KA' : 'Habis Gate-In' ?></div>
                        </td>
                        <td class="py-2.5 px-2.5">
                            <span class="px-1.5 py-0.5 rounded bg-blue-50 text-blue-800 border border-blue-200 font-bold uppercase text-[10px]"><?= htmlspecialchars($pq['cargo_type'] ?? 'dry') ?></span>
                            <span class="font-mono font-bold text-slate-700 ml-1"><?= number_format((float)($pq['gross_weight_kg'] ?? 24000), 0, ',', '.') ?> kg</span>
                        </td>
                        <td class="py-2.5 px-2.5">
                            <div class="inline-flex flex-wrap items-center gap-1.5">
                                <select id="<?= $rowKey ?>_blk" onchange="cidpPopulateEmptyYardSelect(this.value, '<?= htmlspecialchars($pq['container_number'], ENT_QUOTES) ?>', document.getElementById('<?= $rowKey ?>_slot'), { bay: <?= (int)$pq['rec_bay'] ?>, row: <?= (int)$pq['rec_row'] ?>, tier: <?= (int)$pq['rec_tier'] ?> }, document.getElementById('<?= $rowKey ?>_btn')); cidpUpdateRowAutoOpBadge('<?= $rowKey ?>_autoOp', this.value);" class="px-2.5 py-1 bg-white border border-slate-200 rounded-lg text-[11px] font-mono font-extrabold text-slate-900">
                                    <?php foreach (['A','B','C','D','E','REEFER','DG','EMPTY','CFS'] as $bOpt): ?>
                                        <option value="<?= $bOpt ?>" <?= ($pq['rec_block'] === $bOpt) ? 'selected' : '' ?>>Blok <?= $bOpt ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select id="<?= $rowKey ?>_slot" data-row-slot-init="1" data-ctr="<?= htmlspecialchars($pq['container_number'], ENT_QUOTES) ?>" data-blk="<?= htmlspecialchars($pq['rec_block'], ENT_QUOTES) ?>" data-bay="<?= (int)$pq['rec_bay'] ?>" data-row="<?= (int)$pq['rec_row'] ?>" data-tier="<?= (int)$pq['rec_tier'] ?>" data-btn="<?= $rowKey ?>_btn" class="px-2.5 py-1 bg-emerald-50 border border-emerald-200 rounded-lg text-[11px] font-mono font-bold text-emerald-900 min-w-[165px]">
                                    <option value="<?= (int)$pq['rec_bay'] ?>-<?= (int)$pq['rec_row'] ?>-<?= (int)$pq['rec_tier'] ?>">
                                        <?= sprintf('%s-B%02d-R%02d-T%02d', $pq['rec_block'], (int)$pq['rec_bay'], (int)$pq['rec_row'], (int)$pq['rec_tier']) ?> (Kosong)
                                    </option>
                                </select>
                                <span id="<?= $rowKey ?>_autoOp" class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-800 border border-indigo-200 text-[10px] font-bold">
                                    <i class="fa-solid fa-user-check mr-0.5"></i><?= htmlspecialchars($rowRule['equipment_id'] . ' • ' . $rowRule['operator_name']) ?>
                                </span>
                            </div>
                        </td>
                        <td class="py-2.5 px-2.5 text-right">
                            <button id="<?= $rowKey ?>_btn" type="button" onclick="executeRowSlotAssign('<?= htmlspecialchars($pq['container_number'], ENT_QUOTES) ?>', '<?= $rowKey ?>', this)" class="px-3 py-1.5 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white font-extrabold text-[11px] shadow-2xs transition cursor-pointer inline-flex items-center gap-1.5">
                                <i class="fa-solid fa-thumbtack"></i>
                                <span>Tetapkan Slot (&rarr; Alat Berat)</span>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- ======================================================================= -->
    <!-- MATRIKS OKUPANSI & PENAMPANG LAPANGAN REAL-TIME (BLOK - BAY - ROW - TIER) -->
    <!-- ======================================================================= -->
    <div id="yardMatrixSection" class="bg-white rounded-2xl p-4 sm:p-5 border border-slate-200/80 shadow-xs space-y-4">
        <!-- Header & Live SSoT Status -->
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-slate-100 pb-3">
            <div>
                <div class="flex items-center flex-wrap gap-2">
                    <span class="w-7 h-7 rounded-lg bg-blue-50 text-[#0170b9] border border-blue-200 flex items-center justify-center text-xs">
                        <i class="fa-solid fa-table-cells"></i>
                    </span>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900 tracking-tight">
                        Matriks Okupansi &amp; Penampang Yard Real-Time (Blok &ndash; Bay &ndash; Row &ndash; Tier)
                    </h2>
                    <span id="yardLiveStreamBadge" class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>
                        <span id="yardLiveStreamText">Live SSE Sync (SSoT)</span>
                    </span>
                </div>
            </div>

            <!-- KPI & Staging Pills -->
            <div class="flex flex-wrap items-center gap-1.5 text-[10.5px]">
                <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 font-bold text-slate-700">
                    Gate Staging: <span id="yardGateStageCnt" class="font-mono text-[#0170b9]">0</span>
                </span>
                <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 font-bold text-slate-700">
                    Rampa CFS: <span id="yardCfsStageCnt" class="font-mono text-orange-600">0</span>
                </span>
                <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 font-bold text-slate-700">
                    On Rail KA: <span id="yardRailStageCnt" class="font-mono text-purple-700">0</span>
                </span>
                <span class="px-2.5 py-1 rounded-lg bg-red-50 border border-red-200 font-bold text-red-700">
                    Hold Pabean: <span id="yardHoldCnt" class="font-mono">0</span>
                </span>
            </div>
        </div>

        <!-- Summary Strip & Dynamic Progress Bar -->
        <?php
            $__ymStats   = $yard_initial_twin['physical']['yard_matrix_stats'] ?? [];
            $__ymBlocks  = (int)($__ymStats['total_blocks'] ?? 8);
            $__ymOcc     = (int)($__ymStats['occupied_yard_slots'] ?? 0);
            $__ymTotSlot = (int)($__ymStats['total_slots'] ?? 1024);
            $__ymEmpty   = (int)($__ymStats['empty_yard_slots'] ?? max(0, $__ymTotSlot - $__ymOcc));
            $__ymTeus    = (int)($__ymStats['teus_in_yard'] ?? 0);
            $__ymPct     = (float)($__ymStats['occupancy_pct'] ?? 0.0);
        ?>
        <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-2.5 items-center bg-slate-50/80 p-3 rounded-xl border border-slate-200/80">
            <div class="bg-white rounded-lg p-2 border border-slate-200/70 text-center">
                <div class="text-[9.5px] font-bold uppercase text-slate-400">Blok CY</div>
                <div class="text-sm font-black font-mono text-slate-900" id="yardSumBlocks"><?= $__ymBlocks ?></div>
            </div>
            <div class="bg-white rounded-lg p-2 border border-slate-200/70 text-center">
                <div class="text-[9.5px] font-bold uppercase text-slate-400">Slot Terisi</div>
                <div class="text-sm font-black font-mono text-[#0170b9]" id="yardSumOccupied"><?= $__ymOcc ?></div>
            </div>
            <div class="bg-white rounded-lg p-2 border border-slate-200/70 text-center">
                <div class="text-[9.5px] font-bold uppercase text-slate-400">Slot Kosong</div>
                <div class="text-sm font-black font-mono text-emerald-700" id="yardSumEmpty"><?= $__ymEmpty ?></div>
            </div>
            <div class="bg-white rounded-lg p-2 border border-slate-200/70 text-center">
                <div class="text-[9.5px] font-bold uppercase text-slate-400">Total TEUs CY</div>
                <div class="text-sm font-black font-mono text-indigo-700" id="yardSumTeus"><?= $__ymTeus ?></div>
            </div>
            <div class="col-span-2 bg-white rounded-lg p-2.5 border border-slate-200/70">
                <div class="flex items-center justify-between text-[10.5px] font-bold text-slate-700 mb-1">
                    <span>Okupansi Matriks CY (Blok A–REEFER)</span>
                    <span id="yardOccPctLabel" class="font-mono text-[#0170b9]"><?= number_format($__ymPct, 1, '.', '') ?>%</span>
                </div>
                <div class="w-full h-2.5 rounded-full bg-slate-200 overflow-hidden">
                    <div id="yardOccBarFill" class="h-full rounded-full bg-gradient-to-r from-[#0170b9] via-sky-500 to-emerald-500 transition-all duration-300" style="width: <?= max(0, min(100, $__ymPct)) ?>%;"></div>
                </div>
                <div id="yardOccText" class="text-[10px] text-slate-500 font-mono mt-1"><?= $__ymOcc ?> dari <?= $__ymTotSlot ?> slot CY terisi aktif (<?= $__ymTeus ?> TEUs di <?= $__ymBlocks ?> Blok CY)</div>
            </div>
        </div>

        <!-- Live Update Toast -->
        <div id="yardMatrixToast" class="hidden p-3 rounded-xl bg-emerald-50 border border-emerald-300 text-emerald-900 text-xs flex items-center justify-between gap-2 animate-fadeIn">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-bolt text-orange-500"></i>
                <span id="yardMatrixToastMsg" class="font-semibold">Mutasi posisi kontainer CY terdeteksi real-time.</span>
            </div>
            <button type="button" onclick="document.getElementById('yardMatrixToast').classList.add('hidden')" class="text-emerald-700 hover:text-emerald-950 font-bold text-sm cursor-pointer">&times;</button>
        </div>

        <!-- LAYER 1: HEATMAP 8 BLOK YARD & MINI-BAY SELECTOR -->
        <div>
            <div class="flex items-center justify-between mb-2">
                <span class="text-[11px] font-extrabold uppercase tracking-wider text-slate-600">
                    <i class="fa-solid fa-layer-group text-orange-500 mr-1"></i> 1. Peta Okupansi Blok &amp; Bay (Klik Bay untuk Membuka Penampang Row &times; Tier)
                </span>
                <span class="text-[10px] text-slate-400 font-mono">Biru/Berwarna = Terisi &bull; Merah = Hold Pabean &bull; Abu = Kosong</span>
            </div>
            <div id="yardBlocksOverviewGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5"></div>
        </div>

        <!-- LAYER 2: CROSS-SECTION PENAMPANG BAY (ROW x TIER INTERAKTIF) -->
        <div id="yardCrossSectionPanel" class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4 space-y-3">
            <!-- Toolbar Block & Bay Switcher -->
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-2.5 border-b border-slate-200/80 pb-3">
                <div class="flex items-center flex-wrap gap-1.5" id="yardMatrixBlockTabs"></div>
                <div class="flex items-center flex-wrap gap-1.5" id="yardMatrixBayPills"></div>
            </div>

            <!-- Cross-Section Title & Active Equipment -->
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                <div class="flex items-center gap-2">
                    <span id="yardActiveBayTitle" class="font-extrabold text-slate-900 text-sm">BLOK A &bull; BAY 01</span>
                    <span id="yardActiveBayZone" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-[#0170b9] border border-blue-200">Laden Ekspor</span>
                    <span id="yardActiveBayOcc" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-white text-slate-700 border border-slate-200 font-mono">0/16 Slot</span>
                </div>
                <div class="flex items-center gap-2 flex-wrap">
                    <div class="text-[11px] text-slate-500 font-mono" id="yardActiveBayEquip">
                        <i class="fa-solid fa-truck-monster text-orange-500 mr-1"></i>Alat Penumpuk: RS-01 / RTG-02
                    </div>
                    <button type="button" onclick="showBayMatrixView()" class="px-2.5 py-1 bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 rounded-lg text-[10.5px] font-bold transition flex items-center gap-1 cursor-pointer">
                        <i class="fa-solid fa-expand text-[#0170b9]"></i>
                        <span>Pop-out Bay 2D</span>
                    </button>
                </div>
            </div>

            <!-- Cross Section Grid -->
            <div class="overflow-x-auto pb-1">
                <div class="min-w-0 sm:min-w-[500px] space-y-2">
                    <div class="flex items-center justify-between text-[10px] font-semibold text-slate-400 uppercase px-1">
                        <span><i class="fa-solid fa-ship mr-1"></i>Sisi Laut / Rel Siding (Kiri)</span>
                        <span>Penampang Vertikal (Tier Atas &rarr; Tanah &times; Row)</span>
                        <span>Sisi Jalur Truk VMT (Kanan)<i class="fa-solid fa-truck ml-1"></i></span>
                    </div>

                    <div id="yardCrossSectionGrid" class="space-y-1.5"></div>

                    <div class="h-2.5 bg-slate-700 rounded-full w-full shadow-inner flex items-center justify-center"></div>
                    <div class="text-center text-[10px] text-slate-500 font-mono font-semibold">
                        LANTAI BETON RIGID PAVEMENT (PQC K-450 fc&apos; 40 MPa) &bull; KAPASITAS BEBAN 800 kN/m&sup2;
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- LAPORAN RIWAYAT PERGERAKAN BLOK, ALAT BERAT & OPERATOR (LIVE DB AUDIT)  -->
    <!-- ======================================================================= -->
    <div id="yardAuditHistorySection" class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3 flex-wrap gap-2">
            <div class="flex items-center space-x-2.5">
                <div class="w-8 h-8 rounded-lg bg-purple-100 text-purple-700 flex items-center justify-center font-bold text-sm">
                    <i class="fa-solid fa-clipboard-list"></i>
                </div>
                <div>
                    <h3 class="font-bold text-sm text-gray-900">Riwayat Pergerakan Yard</h3>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="exportYardHistoryCsv()" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-xs font-bold cursor-pointer flex items-center gap-1">
                    <i class="fa-solid fa-file-excel"></i><span>Export Excel</span>
                </button>
                <button type="button" onclick="printYardHistoryReport()" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 text-xs font-bold cursor-pointer flex items-center gap-1">
                    <i class="fa-solid fa-print text-[#0170b9]"></i><span>Cetak A4</span>
                </button>
                <select id="yardVmtLimitSelect" data-limit-target="#yardVmtTable" class="px-2.5 py-1 bg-slate-50 border border-slate-200 rounded-lg text-xs font-bold text-slate-700">
                    <option value="10" selected>Tampil: 10</option>
                    <option value="25">Tampil: 25</option>
                    <option value="all">Semua</option>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs" id="yardVmtTable" data-cidp-grid="1" data-grid-limit="10">
                <thead>
                    <tr class="bg-slate-50 text-gray-500 uppercase tracking-wider font-semibold border-b border-gray-200">
                        <th class="py-2.5 px-2.5 text-center w-10">No</th>
                        <th class="py-2.5 px-3">Waktu</th>
                        <th class="py-2.5 px-3">Tahap / Aktivitas</th>
                        <th class="py-2.5 px-3">Nomor Kontainer</th>
                        <th class="py-2.5 px-3">Lokasi Asal &rarr; Tujuan</th>
                        <th class="py-2.5 px-3">Alat Berat &amp; Eksekutor</th>
                        <th class="py-2.5 px-3 text-right">Biaya Layanan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 text-gray-700">
                    <?php if (empty($yard_history_logs)): ?>
                    <tr><td colspan="7" class="py-6 text-center text-slate-400">Belum ada riwayat aktivitas yard tercatat.</td></tr>
                    <?php else: ?>
                    <?php foreach ($yard_history_logs as $v_idx => $ev):
                        $evType = strtoupper((string)($ev['event_type'] ?? ''));
                        $evLabelMap = [
                            'SLOT_ASSIGNED'    => ['ALOKASI SLOT YARD', 'bg-blue-50 text-[#004b87] border-blue-200'],
                            'STACKING'         => ['LIFT-OFF ALAT BERAT', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
                            'CONTAINER_STACK'  => ['LIFT-OFF ALAT BERAT', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
                            'RELOCATION'       => ['SHIFTING / RELOKASI', 'bg-amber-50 text-amber-800 border-amber-200'],
                            'CRP_RESHUFFLE'    => ['RESHUFFLE CRP', 'bg-amber-50 text-amber-800 border-amber-200'],
                            'LIFT_ON_OUTBOUND' => ['LIFT-ON TRUK OUT', 'bg-indigo-50 text-indigo-700 border-indigo-200'],
                            'PICKING_OUTBOUND' => ['LIFT-ON TRUK OUT', 'bg-indigo-50 text-indigo-700 border-indigo-200'],
                        ];
                        $evMeta = $evLabelMap[$evType] ?? [$evType, 'bg-slate-100 text-slate-700 border-slate-200'];
                        $fromTxt = !empty($ev['from_block'])
                            ? ($ev['from_block'] . (!empty($ev['from_bay']) ? "-B{$ev['from_bay']}-R{$ev['from_row']}-T{$ev['from_tier']}" : ''))
                            : 'GATE / TRUK';
                        $toTxt = !empty($ev['to_block'])
                            ? ($ev['to_block'] . (!empty($ev['to_bay']) ? "-B{$ev['to_bay']}-R{$ev['to_row']}-T{$ev['to_tier']}" : ''))
                            : ($evType === 'GATE_OUT' ? 'KELUAR TERMINAL' : '-');
                    ?>
                    <tr class="hover:bg-slate-50/70 transition-colors">
                        <td class="py-2.5 px-2.5 text-center font-mono text-gray-400" data-row-num><?= $v_idx + 1 ?></td>
                        <td class="py-2.5 px-3 font-mono text-[11px] text-slate-500 whitespace-nowrap"><?= !empty($ev['created_at']) ? date('d/m H:i:s', strtotime($ev['created_at'])) . ' WIB' : '-' ?></td>
                        <td class="py-2.5 px-3">
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-extrabold border <?= $evMeta[1] ?>"><?= htmlspecialchars($evMeta[0]) ?></span>
                        </td>
                        <td class="py-2.5 px-3 font-mono font-bold text-blue-700"><?= htmlspecialchars($ev['container_number'] ?: '-') ?></td>
                        <td class="py-2.5 px-3 font-mono text-[11px]">
                            <span class="text-slate-500"><?= htmlspecialchars($fromTxt) ?></span>
                            <i class="fa-solid fa-arrow-right text-[9px] text-orange-500 mx-1"></i>
                            <strong class="text-slate-900"><?= htmlspecialchars($toTxt) ?></strong>
                        </td>
                        <td class="py-2.5 px-3">
                            <strong class="text-gray-900 font-mono"><?= htmlspecialchars($ev['equipment_id'] ?: '-') ?></strong>
                            <span class="text-[11px] text-gray-500 block">Petugas: <?= htmlspecialchars($ev['operator_name'] ?: 'Operator Yard') ?></span>
                        </td>
                        <td class="py-2.5 px-3 text-right font-mono font-bold text-slate-800">
                            <?= ((float)($ev['billable_amount'] ?? 0) > 0) ? ('Rp ' . number_format((float)$ev['billable_amount'], 0, ',', '.')) : '-' ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL PENAMPANG 2D BAY MATRIX (REAL-TIME SSoT DARI MYSQL) -->
    <div id="bayMatrixModal" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4 animate-fadeIn">
        <div class="bg-white rounded-2xl max-w-4xl w-full p-6 shadow-2xl border border-gray-100 space-y-4">
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <div class="flex items-center space-x-2.5">
                    <span class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center font-bold">
                        <i class="fa-solid fa-table-cells"></i>
                    </span>
                    <div>
                        <h3 id="bayMatrixModalTitle" class="font-bold text-base text-gray-900">Penampang 2D Matrix &mdash; Blok A (Bay 01)</h3>
                        <p id="bayMatrixModalSub" class="text-xs text-gray-500"></p>
                    </div>
                </div>
                <button onclick="closeBayMatrixModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 flex items-center justify-center cursor-pointer">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>

            <div class="overflow-x-auto pb-1">
                <div id="bayMatrixModalBody" class="min-w-[540px] space-y-2"></div>
            </div>

            <div class="pt-2 border-t border-gray-100 flex items-center justify-end text-xs">
                <button type="button" onclick="closeBayMatrixModal()" class="px-4 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl transition cursor-pointer">Tutup</button>
            </div>
        </div>
    </div>

    <!-- MODAL INSPEKTOR SLOT YARD REAL-TIME -->
    <div id="modalYardSlotInspector" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-4 hidden animate-fadeIn">
        <div class="bg-white rounded-3xl shadow-2xl max-w-lg w-full overflow-hidden border border-gray-100 transform transition-all text-xs">
            <div class="bg-gradient-to-r from-[#0170b9] to-slate-900 p-5 text-white flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 rounded-xl bg-white/15 flex items-center justify-center text-lg shadow-inner">
                        <i class="fa-solid fa-box"></i>
                    </div>
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <h3 id="ysInspCtr" class="text-base font-extrabold font-mono leading-tight">-</h3>
                            <span id="ysInspBadge" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-white/20 text-white">-</span>
                        </div>
                        <p id="ysInspCoord" class="text-[11px] text-blue-100 font-mono mt-0.5">-</p>
                    </div>
                </div>
                <button type="button" onclick="closeModalById('modalYardSlotInspector')" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <div class="p-5 space-y-3">
                <div class="grid grid-cols-2 gap-2.5">
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] font-bold uppercase text-slate-400">Operator / Principal</div>
                        <div id="ysInspOwner" class="font-bold text-slate-900 text-xs mt-0.5 truncate">-</div>
                        <div id="ysInspSize" class="text-[10.5px] font-mono text-slate-500 mt-0.5">-</div>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] font-bold uppercase text-slate-400">Berat &amp; Status Pabean</div>
                        <div id="ysInspWeight" class="font-bold font-mono text-slate-900 text-xs mt-0.5">-</div>
                        <div id="ysInspCustoms" class="text-[10.5px] font-bold text-emerald-700 mt-0.5">-</div>
                    </div>
                </div>

                <div class="p-3 rounded-xl bg-blue-50/60 border border-blue-100 flex items-center justify-between text-[11px]">
                    <span class="text-slate-600 font-semibold"><i class="fa-solid fa-satellite-dish text-emerald-600 mr-1"></i>Billing Status:</span>
                    <span id="ysInspBilling" class="font-mono font-bold text-[#0170b9]">-</span>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <a id="ysInspTrackLink" href="dashboard.php?page=kontainer" class="px-3 py-2 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold rounded-xl transition flex items-center gap-1.5">
                        <i class="fa-solid fa-route"></i>
                        <span>Lacak Siklus</span>
                    </a>
                    <a id="ysInspTwinLink" href="dashboard.php?page=twin&view=yard" class="px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold rounded-xl transition flex items-center gap-1.5">
                        <i class="fa-solid fa-cubes text-[#0170b9]"></i>
                        <span>Lihat di Twin 3D</span>
                    </a>
                    <button type="button" id="ysInspRelocBtn" class="px-3.5 py-2 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-bold rounded-xl shadow-xs transition flex items-center gap-1.5 cursor-pointer">
                        <i class="fa-solid fa-arrows-up-down-left-right"></i>
                        <span>Relokasi VMT</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL STACKING / PUTAWAY SLOT KOSONG YARD REAL-TIME -->
    <div id="modalYardSlotPutaway" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-4 hidden animate-fadeIn">
        <div class="bg-white rounded-3xl shadow-2xl max-w-lg w-full overflow-hidden border border-gray-100 transform transition-all text-xs">
            <div class="bg-gradient-to-r from-[#0170b9] to-indigo-700 p-5 text-white flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 rounded-xl bg-white/15 flex items-center justify-center text-lg shadow-inner">
                        <i class="fa-solid fa-layer-group"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-extrabold leading-tight">Alokasi Slot Peti Kemas</h3>
                    </div>
                </div>
                <button type="button" onclick="closeModalById('modalYardSlotPutaway')" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <form onsubmit="submitYardPutaway(event)" class="p-5 space-y-4">
                <div>
                    <label class="block text-[11px] font-bold text-gray-700 mb-1">Pilih Kontainer *</label>
                    <select id="putawayContainerSelect" required class="w-full px-3 py-2 bg-gray-50 border border-gray-200 rounded-xl font-mono text-xs font-bold text-gray-900"></select>
                </div>

                <div class="bg-slate-50 p-3.5 rounded-2xl border border-slate-200 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-[11px] font-bold text-[#0170b9] uppercase">Target Slot Penumpukan</span>
                        <div class="flex items-center gap-2">
                            <button type="button" onclick="applyAutoSlotRecommendation()" class="px-2 py-0.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-md text-[10px] font-bold transition cursor-pointer flex items-center gap-1" title="Pilih slot otomatis berdasarkan pabean, jenis kargo &amp; bobot untuk menekan reshuffle (CRP)">
                                <i class="fa-solid fa-wand-magic-sparkles text-[9px]"></i>
                                <span>Auto-Slot Optimal</span>
                            </button>
                            <span id="putawaySlotCodePreview" class="font-mono font-black text-slate-900 text-xs">A-B01-R01-T01</span>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <div>
                            <label class="block text-[10px] font-bold text-gray-600 mb-0.5">Blok</label>
                            <select id="putawayBlockSelect" onchange="cidpRefreshPutawayEmptySlots()" class="w-full px-2 py-1.5 bg-white border border-gray-200 rounded-lg text-xs font-bold">
                                <option value="A">Blok A (Ekspor)</option>
                                <option value="B">Blok B (Impor)</option>
                                <option value="C">Blok C (Domestik)</option>
                                <option value="D">Blok D (KA Buffer)</option>
                                <option value="E">Blok E (Karantina)</option>
                                <option value="DG">Blok DG (Hazard)</option>
                                <option value="EMPTY">Blok Empty</option>
                                <option value="REEFER">Blok Reefer</option>
                                <option value="CFS">Gudang CFS (LCL)</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-[10px] font-bold text-gray-600 mb-0.5">Pilih Slot Kosong Tersedia (Terisi Tidak Ditampilkan)</label>
                            <select id="putawayEmptySlotSelect" onchange="cidpSyncPutawayCoordsFromSelect()" class="w-full px-2.5 py-1.5 bg-emerald-50 border border-emerald-200 rounded-lg text-xs font-mono font-bold text-emerald-950"></select>
                            <input type="hidden" id="putawayBayInput" value="1">
                            <input type="hidden" id="putawayRowInput" value="1">
                            <input type="hidden" id="putawayTierInput" value="1">
                        </div>
                    </div>
                    <div id="putawaySlotStatusPill" class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">SLOT KOSONG — SIAP</div>
                    <div id="putawayAutoSlotReason" class="hidden px-2.5 py-1.5 rounded-xl text-[11px] font-semibold bg-indigo-50 text-indigo-800 border border-indigo-200"></div>
                    <div id="putawayGravityHint" class="hidden px-2.5 py-1.5 rounded-xl text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200"></div>
                </div>

                <div id="putawayErrorBox" class="hidden p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-[11px] font-semibold"></div>

                <div class="pt-2 border-t border-gray-100 flex items-center justify-end gap-2">
                    <button type="button" onclick="closeModalById('modalYardSlotPutaway')" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl transition cursor-pointer">Batal</button>
                    <button type="submit" id="btnSubmitYardPutaway" class="px-4 py-2 bg-[#0170b9] hover:bg-blue-700 text-white font-bold rounded-xl shadow-sm transition flex items-center gap-1.5 cursor-pointer">
                        <i class="fa-solid fa-location-crosshairs"></i>
                        <span>Tetapkan Slot &amp; Kirim WO</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- DATASET JAVASCRIPT & REAL-TIME SSoT ENGINE -->
<script>
let currentYardTwinState = <?= json_encode($yard_initial_twin, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function number_format_js(num) {
    return Number(num).toLocaleString('id-ID');
}

// =========================================================================
// REAL-TIME YARD OCCUPANCY MATRIX (BLOK - BAY - ROW - TIER SSoT ENGINE)
// =========================================================================
let selectedMatrixBlock = 'A';
let selectedMatrixBay = '01';
let prevYardSlotMap = null;
let yardToastTimer = null;
let yardEventSource = null;
let yardFallbackTimer = null;

function closeModalById(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('hidden');
}

function escapeYardHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function pad2(v) {
    return String(Math.max(1, parseInt(v, 10) || 1)).padStart(2, '0');
}

function normObj(v) {
    return (v && typeof v === 'object' && !Array.isArray(v)) ? v : {};
}

function getYardBlockTheme(color) {
    const map = {
        blue:    { chip: 'bg-blue-600 text-white',    soft: 'bg-blue-50 text-blue-700 border-blue-200',       cell: 'bg-[#0170b9] text-white border-b-2 border-orange-400', mini: 'bg-blue-600 text-white' },
        sky:     { chip: 'bg-sky-600 text-white',     soft: 'bg-sky-50 text-sky-700 border-sky-200',         cell: 'bg-sky-700 text-white border-b-2 border-sky-300',      mini: 'bg-sky-600 text-white' },
        emerald: { chip: 'bg-emerald-600 text-white', soft: 'bg-emerald-50 text-emerald-700 border-emerald-200', cell: 'bg-emerald-700 text-white border-b-2 border-emerald-300', mini: 'bg-emerald-600 text-white' },
        purple:  { chip: 'bg-purple-600 text-white',  soft: 'bg-purple-50 text-purple-700 border-purple-200', cell: 'bg-purple-700 text-white border-b-2 border-purple-300', mini: 'bg-purple-600 text-white' },
        rose:    { chip: 'bg-rose-600 text-white',    soft: 'bg-rose-50 text-rose-700 border-rose-200',       cell: 'bg-rose-700 text-white border-b-2 border-rose-300',     mini: 'bg-rose-600 text-white' },
        red:     { chip: 'bg-red-600 text-white',     soft: 'bg-red-50 text-red-700 border-red-200',         cell: 'bg-red-700 text-white border-b-2 border-amber-300',     mini: 'bg-red-600 text-white' },
        slate:   { chip: 'bg-slate-600 text-white',   soft: 'bg-slate-100 text-slate-700 border-slate-300',   cell: 'bg-slate-700 text-white border-b-2 border-slate-400',   mini: 'bg-slate-600 text-white' },
        cyan:    { chip: 'bg-cyan-600 text-white',    soft: 'bg-cyan-50 text-cyan-700 border-cyan-200',       cell: 'bg-cyan-700 text-white border-b-2 border-cyan-300',     mini: 'bg-cyan-600 text-white' }
    };
    return map[color] || map.blue;
}

function isCustomsHoldStatus(customs) {
    const c = String(customs || '').toUpperCase();
    return ['RED_LANE_CHECK', 'RED_LANE', 'RED_LINE', 'INSPECTION', 'DOC_HOLD', 'VGM_HOLD'].includes(c);
}

function showYardMatrixToast(msg, tone = 'emerald') {
    const el = document.getElementById('yardMatrixToast');
    const txt = document.getElementById('yardMatrixToastMsg');
    if (!el || !txt) return;
    el.className = tone === 'red'
        ? 'p-3 rounded-xl bg-red-50 border border-red-300 text-red-900 text-xs flex items-center justify-between gap-2 animate-fadeIn'
        : 'p-3 rounded-xl bg-emerald-50 border border-emerald-300 text-emerald-900 text-xs flex items-center justify-between gap-2 animate-fadeIn';
    txt.textContent = msg;
    if (yardToastTimer) clearTimeout(yardToastTimer);
    yardToastTimer = setTimeout(() => el.classList.add('hidden'), 6500);
}

function selectYardMatrixSlot(blk, bayStr) {
    selectedMatrixBlock = String(blk || 'A').toUpperCase();
    selectedMatrixBay = pad2(bayStr || 1);
    const phys = currentYardTwinState?.physical;
    if (phys) {
        renderYardBlockTabsAndMatrix(phys, new Set(), new Set());
    }
}

function selectYardMatrixBlock(blk) {
    let bCode = String(blk || 'A').toUpperCase();
    if (bCode === 'R') bCode = 'REEFER';
    if (bCode === 'RAIL') bCode = 'D';
    const grid = normObj(currentYardTwinState?.physical?.yard_matrix_grid?.[bCode]);
    const occupiedBays = Object.keys(grid).sort();
    const firstBay = occupiedBays.length > 0 ? occupiedBays[0] : '01';
    selectYardMatrixSlot(bCode, firstBay);
}

function openYardSlotInspector(slot) {
    if (!slot) return;
    const ctr = slot.container_number || '-';
    const blk = String(slot.block || 'A').toUpperCase();
    const bay = pad2(slot.bay || 1);
    const row = pad2(slot.row || 1);
    const tier = pad2(slot.tier || 1);
    const isHold = isCustomsHoldStatus(slot.customs);

    document.getElementById('ysInspCtr').textContent = ctr;
    document.getElementById('ysInspCoord').textContent = `BLOK ${blk} • BAY ${bay} • ROW ${row} • TIER ${tier}`;
    document.getElementById('ysInspOwner').textContent = slot.owner || '-';
    document.getElementById('ysInspSize').textContent = slot.size_type || '40FT HIGH CUBE';
    document.getElementById('ysInspWeight').textContent = (slot.weight ? number_format_js(Math.round(slot.weight)) : '0') + ' kg';
    document.getElementById('ysInspBilling').textContent = slot.billing || 'NO_INVOICE';

    const custEl = document.getElementById('ysInspCustoms');
    custEl.textContent = slot.customs || 'PENDING';
    custEl.className = isHold
        ? 'text-[10.5px] font-bold text-red-700 mt-0.5'
        : 'text-[10.5px] font-bold text-emerald-700 mt-0.5';

    const badgeEl = document.getElementById('ysInspBadge');
    badgeEl.textContent = isHold ? 'CUSTOMS HOLD' : (slot.customs || 'IN YARD');
    badgeEl.className = isHold
        ? 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500 text-white'
        : 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-400 text-slate-900';

    const clean = ctr.replace(/[^A-Z0-9]/gi, '');
    document.getElementById('ysInspTrackLink').href = 'dashboard.php?page=kontainer&search=' + encodeURIComponent(clean) + '&open=1';
    const twinLink = document.getElementById('ysInspTwinLink');
    if (twinLink) twinLink.href = 'dashboard.php?page=twin&focus_box=' + encodeURIComponent(clean);

    document.getElementById('ysInspRelocBtn').onclick = () => {
        closeModalById('modalYardSlotInspector');
        closeBayMatrixModal();
        openModalYardRelocate(ctr);
    };

    document.getElementById('modalYardSlotInspector')?.classList.remove('hidden');
}

function openYardPutawayModal(blk = null, bay = 1, row = 1, tier = 1) {
    const sel = document.getElementById('putawayContainerSelect');
    const phys = currentYardTwinState?.physical || {};
    if (sel) {
        sel.innerHTML = '';
        const gateArr = Array.isArray(phys.in_transit_containers) ? phys.in_transit_containers : [];
        const railArr = Array.isArray(phys.on_rail_containers) ? phys.on_rail_containers : [];
        const yardArr = Array.isArray(phys.active_slots)
            ? phys.active_slots.filter(s => !['CFS', 'GATE', 'OUTSIDE'].includes(String(s.block || '').toUpperCase()))
            : [];

        const addGroup = (label, arr, tag) => {
            if (!arr.length) return;
            const grp = document.createElement('optgroup');
            grp.label = label;
            arr.forEach(item => {
                const o = document.createElement('option');
                o.value = item.container_number;
                o.dataset.mode = (item.status === 'in_yard') ? 'relocate_container' : 'assign_slot';
                const posInfo = item.status === 'in_yard'
                    ? `(${item.block}-B${pad2(item.bay)}-R${pad2(item.row)}-T${pad2(item.tier)})`
                    : `(${tag} • ${item.customs || 'MENUNGGU ALOKASI'})`;
                o.textContent = `${item.container_number} — ${item.size_type || '40ft'} ${posInfo}`;
                grp.appendChild(o);
            });
            sel.appendChild(grp);
        };

        addGroup('Antrean Gate-In (Alokasi Slot Kosong)', gateArr, 'GATE');
        addGroup('Antrean Kereta Api (Alokasi Slot Kosong)', railArr, 'RAIL');
        addGroup('Kontainer Aktif di Yard (Pindah / Shifting)', yardArr, 'YARD');

        if (!sel.options.length) {
            const o = document.createElement('option');
            o.value = '';
            o.textContent = 'Tidak ada kontainer tersedia';
            sel.appendChild(o);
        }
    }

    const bSel = document.getElementById('putawayBlockSelect');
    const targetBlk = String(blk || selectedMatrixBlock || 'A').toUpperCase();
    if (bSel) bSel.value = targetBlk;

    document.getElementById('putawayErrorBox')?.classList.add('hidden');
    cidpRefreshPutawayEmptySlots({
        bay: parseInt(bay || selectedMatrixBay || 1, 10) || 1,
        row: parseInt(row || 1, 10) || 1,
        tier: parseInt(tier || 1, 10) || 1
    });
    document.getElementById('modalYardSlotPutaway')?.classList.remove('hidden');
}

window.YARD_OCCUPIED_MAP = <?= json_encode($yard_occupied_map, JSON_UNESCAPED_UNICODE) ?>;
window.YARD_BLOCK_CATALOG = <?= json_encode($yard_block_cat, JSON_UNESCAPED_UNICODE) ?>;
window.YARD_BLOCK_OP_RULES = <?= json_encode($yard_block_op_rules, JSON_UNESCAPED_UNICODE) ?>;

function cidpUpdateRowAutoOpBadge(badgeId, blk) {
    const el = document.getElementById(badgeId);
    const rule = window.YARD_BLOCK_OP_RULES?.[String(blk || 'A').toUpperCase()];
    if (el && rule) {
        el.innerHTML = `<i class="fa-solid fa-user-check mr-0.5"></i>${rule.equipment_id} • ${rule.operator_name}`;
    }
}

function cidpSyncRelocateOperatorByBlock(blkVal) {
    const blk = String(blkVal || document.getElementById('relocateToBlock')?.value || 'A').toUpperCase();
    const rule = window.YARD_BLOCK_OP_RULES?.[blk];
    const eqSel = document.getElementById('relocateEquipSelect');
    const opInp = document.getElementById('relocateOperatorInput');
    const hint = document.getElementById('relocateRuleHint');
    if (rule) {
        if (eqSel) eqSel.value = rule.equipment_id;
        if (opInp) opInp.value = rule.operator_name;
        if (hint) hint.textContent = `Otomatis Blok ${blk}: ${rule.equipment_id} (${rule.operator_name})`;
    }
}

function cidpSyncRelocateOperatorByEquip(selEl) {
    const opInp = document.getElementById('relocateOperatorInput');
    const opt = selEl && selEl.selectedIndex >= 0 ? selEl.options[selEl.selectedIndex] : null;
    if (opInp && opt && opt.dataset.op) {
        opInp.value = opt.dataset.op;
    }
}

function cidpIsYardSlotOccupied(blk, bay, row, tier, excludeCtr = '') {
    const bKey = String(blk || 'A').toUpperCase();
    const exc  = String(excludeCtr || '').toUpperCase();
    const rawKey = `${parseInt(bay, 10)}-${parseInt(row, 10)}-${parseInt(tier, 10)}`;
    const mapOcc = window.YARD_OCCUPIED_MAP?.[bKey]?.[rawKey];
    if (mapOcc && String(mapOcc).toUpperCase() !== exc) return mapOcc;
    const gridOcc = currentYardTwinState?.physical?.yard_matrix_grid?.[bKey]?.[pad2(bay)]?.[pad2(row)]?.[pad2(tier)];
    if (gridOcc && String(gridOcc.container_number || '').toUpperCase() !== exc) {
        return gridOcc.container_number || 'TERISI';
    }
    return null;
}

function cidpPopulateEmptyYardSelect(blk, excludeCtr, selectEl, prefer = {}, submitBtn = null) {
    if (!selectEl) return 0;
    const bKey = String(blk || 'A').toUpperCase();
    const cat = (currentYardTwinState?.physical?.yard_matrix_catalog?.[bKey]) || (window.YARD_BLOCK_CATALOG?.[bKey]) || { bays: 10, rows: 4, tiers: 4 };
    const maxBay  = Math.min(10, Math.max(1, parseInt(cat.bays || 6, 10)));
    const maxRow  = Math.min(4, Math.max(1, parseInt(cat.rows || 4, 10)));
    const maxTier = Math.min(4, Math.max(1, parseInt(cat.tiers || 4, 10)));

    const preferKey = (prefer.bay && prefer.row && prefer.tier)
        ? `${parseInt(prefer.bay, 10)}-${parseInt(prefer.row, 10)}-${parseInt(prefer.tier, 10)}`
        : '';

    selectEl.innerHTML = '';
    let freeCount = 0;
    let firstVal = '';
    for (let t = 1; t <= maxTier; t++) {
        for (let b = 1; b <= maxBay; b++) {
            for (let r = 1; r <= maxRow; r++) {
                if (cidpIsYardSlotOccupied(bKey, b, r, t, excludeCtr)) {
                    continue; // Slot terisi/dipesan tidak ditampilkan sebagai pilihan
                }
                const val = `${b}-${r}-${t}`;
                const code = `${bKey}-B${pad2(b)}-R${pad2(r)}-T${pad2(t)}`;
                const opt = document.createElement('option');
                opt.value = val;
                opt.textContent = `${code} (Kosong)`;
                selectEl.appendChild(opt);
                if (!firstVal) firstVal = val;
                freeCount++;
            }
        }
    }
    if (freeCount === 0) {
        const opt = document.createElement('option');
        opt.value = '';
        opt.textContent = `Blok ${bKey} penuh — tidak ada pilihan slot kosong`;
        selectEl.appendChild(opt);
        selectEl.disabled = true;
        if (submitBtn) submitBtn.disabled = true;
    } else {
        selectEl.disabled = false;
        if (submitBtn) submitBtn.disabled = false;
        const hasPrefer = preferKey && Array.from(selectEl.options).some(o => o.value === preferKey);
        selectEl.value = hasPrefer ? preferKey : firstVal;
    }
    return freeCount;
}

function cidpRefreshPutawayEmptySlots(prefer = {}) {
    const blk = document.getElementById('putawayBlockSelect')?.value || 'A';
    const ctr = document.getElementById('putawayContainerSelect')?.value || '';
    const sel = document.getElementById('putawayEmptySlotSelect');
    const btn = document.getElementById('btnSubmitYardPutaway');
    cidpPopulateEmptyYardSelect(blk, ctr, sel, prefer, btn);
    cidpSyncPutawayCoordsFromSelect();
}

function cidpSyncPutawayCoordsFromSelect() {
    const val = document.getElementById('putawayEmptySlotSelect')?.value || '';
    const parts = val.split('-');
    if (parts.length === 3) {
        if (document.getElementById('putawayBayInput')) document.getElementById('putawayBayInput').value = parts[0];
        if (document.getElementById('putawayRowInput')) document.getElementById('putawayRowInput').value = parts[1];
        if (document.getElementById('putawayTierInput')) document.getElementById('putawayTierInput').value = parts[2];
    }
    updatePutawaySlotPreview();
}

function cidpRefreshRelocateEmptySlots(prefer = {}) {
    const ctr = document.getElementById('relocateContainerSelect')?.value || '';
    const blk = document.getElementById('relocateToBlock')?.value || 'A';
    const sel = document.getElementById('relocateEmptySlotSelect');
    const btn = document.getElementById('btnSubmitYardReloc');
    cidpPopulateEmptyYardSelect(blk, ctr, sel, prefer, btn);
    cidpSyncRelocateCoordsFromSelect();
}

function cidpSyncRelocateCoordsFromSelect() {
    const val = document.getElementById('relocateEmptySlotSelect')?.value || '';
    const parts = val.split('-');
    if (parts.length === 3) {
        if (document.getElementById('relocateToBay')) document.getElementById('relocateToBay').value = parts[0];
        if (document.getElementById('relocateToRow')) document.getElementById('relocateToRow').value = parts[1];
        if (document.getElementById('relocateToTier')) document.getElementById('relocateToTier').value = parts[2];
    }
    updateYardRelocateSlotPreview();
}

function inspectSlotOccupancy(blk, bay, row, tier, excludeCtr = '') {
    const bKey = String(blk || 'A').toUpperCase();
    const bayS = pad2(bay);
    const rowS = pad2(row);
    const tierN = Math.max(1, parseInt(tier || 1, 10));
    const tierS = pad2(tierN);
    const code = `${bKey}-B${bayS}-R${rowS}-T${tierS}`;

    const rowMap = normObj(currentYardTwinState?.physical?.yard_matrix_grid?.[bKey]?.[bayS]?.[rowS]);
    const occupant = rowMap[tierS] || null;
    const isConflict = occupant && String(occupant.container_number || '').toUpperCase() !== String(excludeCtr || '').toUpperCase();

    const missingBelow = [];
    for (let t = 1; t < tierN; t++) {
        const tS = pad2(t);
        if (!rowMap[tS]) missingBelow.push('T' + tS);
    }

    return { code, isConflict, occupant, missingBelow };
}

function updatePutawaySlotPreview() {
    const blk = document.getElementById('putawayBlockSelect')?.value || 'A';
    const bay = document.getElementById('putawayBayInput')?.value || 1;
    const row = document.getElementById('putawayRowInput')?.value || 1;
    const tier = document.getElementById('putawayTierInput')?.value || 1;
    const sel = document.getElementById('putawayContainerSelect');
    const ctr = sel ? sel.value : '';

    const check = inspectSlotOccupancy(blk, bay, row, tier, ctr);
    const codeEl = document.getElementById('putawaySlotCodePreview');
    const pillEl = document.getElementById('putawaySlotStatusPill');
    const gravEl = document.getElementById('putawayGravityHint');

    if (codeEl) codeEl.textContent = check.code;
    if (pillEl) {
        if (check.isConflict) {
            pillEl.className = 'px-2.5 py-1.5 rounded-xl text-[11px] font-bold bg-red-50 text-red-700 border border-red-200';
            pillEl.textContent = `SLOT TERISI OLEH ${check.occupant.container_number} — ANTI-BENTROK`;
        } else {
            pillEl.className = 'px-2.5 py-1.5 rounded-xl text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
            pillEl.textContent = `SLOT KOSONG (${check.code}) — SIAP PENUMPUKAN`;
        }
    }
    if (gravEl) {
        if (check.missingBelow.length > 0 && !check.isConflict) {
            gravEl.className = 'px-2.5 py-1.5 rounded-xl text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200';
            gravEl.textContent = `Peringatan Stabilitas: Level di bawahnya (${check.missingBelow.join(', ')}) masih kosong — tumpukan disarankan mulai T01.`;
            gravEl.classList.remove('hidden');
        } else {
            gravEl.classList.add('hidden');
        }
    }
}

async function applyAutoSlotRecommendation() {
    const sel = document.getElementById('putawayContainerSelect');
    const ctr = sel ? sel.value : '';
    if (!ctr) return;
    try {
        const res = await fetch('api/yard_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'recommend_slot', container_number: ctr })
        });
        const data = await res.json();
        const rec = data && data.recommendation;
        if (rec && rec.ok !== false && rec.code) {
            const bSel = document.getElementById('putawayBlockSelect');
            if (bSel) bSel.value = rec.block;
            cidpRefreshPutawayEmptySlots({
                bay: parseInt(rec.bay, 10) || 1,
                row: parseInt(rec.row, 10) || 1,
                tier: parseInt(rec.tier, 10) || 1
            });
            const recEl = document.getElementById('putawayAutoSlotReason');
            if (recEl) {
                recEl.textContent = 'Rekomendasi Keputusan Auto-Slotting: ' + rec.reason;
                recEl.classList.remove('hidden');
            }
        } else if (rec) {
            if (window.cidpToast) cidpToast('Blok Penuh', rec.reason || 'Semua slot di blok ini terisi penuh.', 'warning');
        }
    } catch (err) {
        if (window.cidpToast) cidpToast('Auto-Slot Gagal', err.message, 'error');
    }
}

async function submitYardPutaway(event) {
    if (event) event.preventDefault();
    const sel = document.getElementById('putawayContainerSelect');
    const ctr = sel ? sel.value : '';
    const opt = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
    const apiAction = opt?.dataset?.mode || 'assign_slot';

    const blk = document.getElementById('putawayBlockSelect')?.value || 'A';
    const bay = parseInt(document.getElementById('putawayBayInput')?.value || '1', 10);
    const row = parseInt(document.getElementById('putawayRowInput')?.value || '1', 10);
    const tier = parseInt(document.getElementById('putawayTierInput')?.value || '1', 10);
    const opName = 'Yard Planner CIDP';

    if (window.cidpConfirm) {
        const slotStr = `${blk}-B${String(bay).padStart(2, '0')}-R${String(row).padStart(2, '0')}-T${String(tier).padStart(2, '0')}`;
        const isReloc = (apiAction === 'relocate_container');
        const ok = await window.cidpConfirm({
            title: isReloc ? 'Konfirmasi Relokasi / Shifting Yard' : 'Konfirmasi Alokasi Slot (Yard Planner)',
            target: `${ctr} → ${slotStr}`,
            message: isReloc
                ? `Pindahkan posisi kontainer ${ctr} ke slot baru ${slotStr}?`
                : `Tetapkan slot kosong ${slotStr} untuk kontainer ${ctr} dan teruskan Work Order Lift-Off ke halaman Alat Berat?`,
            confirmText: isReloc ? 'Ya, Pindahkan' : 'Ya, Tetapkan Slot',
            cancelText: 'Tidak, Batal',
            tone: 'primary'
        });
        if (!ok) return;
    }

    const errEl = document.getElementById('putawayErrorBox');
    const btn = document.getElementById('btnSubmitYardPutaway');
    errEl?.classList.add('hidden');
    if (btn) { btn.disabled = true; btn.classList.add('opacity-70'); }

    try {
        const res = await fetch('api/yard_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: apiAction,
                container_number: ctr,
                to_block: blk,
                to_bay: bay,
                to_row: row,
                to_tier: tier,
                operator_name: opName
            })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            if (errEl) {
                errEl.textContent = data.message || 'Gagal menetapkan slot kontainer.';
                errEl.classList.remove('hidden');
            }
            return;
        }

        closeModalById('modalYardSlotPutaway');
        if (apiAction === 'assign_slot') {
            if (window.cidpSoftRefreshContent) {
                await window.cidpSoftRefreshContent({ title: 'Slot Ditetapkan & Work Order Terkirim', message: data.message, type: 'success' });
            } else if (window.cidpToast) {
                window.cidpToast('Slot Ditetapkan', data.message, 'success');
            }
            return;
        }
        selectedMatrixBlock = blk;
        selectedMatrixBay = pad2(bay);
        if (typeof window.cidpNotifyTwinSync === 'function') {
            window.cidpNotifyTwinSync('yard_relocate_putaway');
        }
        const msg = data.gravity_warning ? `${data.message} (${data.gravity_warning})` : data.message;
        if (data.state && data.state.physical) {
            renderLiveYardMatrix(data.state.physical, msg, true);
        }
    } catch (err) {
        if (errEl) {
            errEl.textContent = 'Koneksi ke api/yard_action.php gagal: ' + err.message;
            errEl.classList.remove('hidden');
        }
    } finally {
        if (btn) { btn.disabled = false; btn.classList.remove('opacity-70'); }
    }
}

function updateYardRelocateSlotPreview() {
    const ctr = document.getElementById('relocateContainerSelect')?.value || '';
    const blk = document.getElementById('relocateToBlock')?.value || 'A';
    const bay = document.getElementById('relocateToBay')?.value || 1;
    const row = document.getElementById('relocateToRow')?.value || 1;
    const tier = document.getElementById('relocateToTier')?.value || 1;

    const pill = document.getElementById('relocYardSlotPreview');
    if (!pill) return;
    const check = inspectSlotOccupancy(blk, bay, row, tier, ctr);
    if (check.isConflict) {
        pill.className = 'mt-2 px-2.5 py-1.5 rounded-xl text-[10.5px] font-bold bg-red-50 text-red-700 border border-red-200';
        pill.textContent = `TERISI (${check.code} ditempati ${check.occupant.container_number}) — Pilih slot lain!`;
    } else {
        const gravTxt = check.missingBelow.length > 0 ? ` • Peringatan: ${check.missingBelow.join(', ')} kosong` : '';
        pill.className = 'mt-2 px-2.5 py-1.5 rounded-xl text-[10.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
        pill.textContent = `SLOT KOSONG (${check.code}) — SIAP VMT${gravTxt}`;
    }
}

function renderBayCrossSectionHtml(blk, bayStr, changedSlotKeys = new Set(), compactModal = false) {
    const cat = currentYardTwinState?.physical?.yard_matrix_catalog || {};
    const cfg = cat[blk] || { rows: 4, tiers: 4, color: 'blue', name: 'Blok ' + blk, equipment: 'RS-01' };
    const bayMap = normObj(currentYardTwinState?.physical?.yard_matrix_grid?.[blk]?.[bayStr]);

    let maxRow = Math.max(1, parseInt(cfg.rows || 4, 10));
    let maxTier = Math.max(1, parseInt(cfg.tiers || 4, 10));
    Object.keys(bayMap).forEach(rK => {
        maxRow = Math.max(maxRow, parseInt(rK, 10) || maxRow);
        const rObj = normObj(bayMap[rK]);
        Object.keys(rObj).forEach(tK => { maxTier = Math.max(maxTier, parseInt(tK, 10) || maxTier); });
    });

    const theme = getYardBlockTheme(cfg.color);
    const colsStyle = `grid-template-columns: 52px repeat(${maxRow}, minmax(0, 1fr));`;
    let html = `<div class="grid gap-1.5 items-center text-center" style="${colsStyle}">`;
    html += `<div class="text-[10px] font-mono font-bold text-slate-400 uppercase">Tier \\ Row</div>`;
    for (let r = 1; r <= maxRow; r++) {
        html += `<div class="text-[11px] font-mono font-bold text-slate-600 bg-white border border-slate-200 rounded-lg py-1">Row ${pad2(r)}</div>`;
    }
    html += `</div>`;

    for (let t = maxTier; t >= 1; t--) {
        const tierStr = pad2(t);
        html += `<div class="grid gap-1.5 items-stretch" style="${colsStyle}">`;
        html += `<div class="flex items-center justify-center rounded-lg bg-slate-200/70 text-slate-700 font-mono font-black text-[9.5px] leading-tight text-center px-0.5">T${tierStr}${t === 1 ? '<br>(GND)' : ''}</div>`;

        for (let r = 1; r <= maxRow; r++) {
            const rowStr = pad2(r);
            const slot = bayMap[rowStr] ? bayMap[rowStr][tierStr] : null;
            const slotKey = `${blk}-${bayStr}-${rowStr}-${tierStr}`;
            const isChanged = changedSlotKeys.has(slotKey);
            const ringCls = isChanged ? ' ring-4 ring-orange-400 shadow-lg' : '';

            if (slot) {
                const hold = isCustomsHoldStatus(slot.customs);
                const cellCls = hold
                    ? 'bg-red-600 text-white border-b-2 border-amber-300'
                    : theme.cell;
                const wtTon = (parseFloat(slot.weight || 0) / 1000).toFixed(1);
                const custShort = hold ? 'HOLD' : String(slot.customs || 'SPPB').replace(/_/g, ' ');
                const hCls = compactModal ? 'min-h-[68px]' : 'min-h-[82px]';

                html += `
                    <button type="button" data-slot-filled="${escapeYardHtml(slot.container_number)}" data-slot-blk="${blk}" data-slot-bay="${bayStr}" data-slot-row="${rowStr}" data-slot-tier="${tierStr}"
                        class="${hCls} rounded-xl ${cellCls}${ringCls} p-2 flex flex-col justify-between gap-0.5 text-left shadow-xs hover:brightness-110 transition cursor-pointer relative overflow-hidden">
                        <div class="flex items-center justify-between gap-1 w-full">
                            <span class="font-mono font-black text-[11px] truncate">${escapeYardHtml(slot.container_number)}</span>
                            ${hold ? '<i class="fa-solid fa-triangle-exclamation text-amber-300 text-[10px] shrink-0"></i>' : ''}
                        </div>
                        <div class="text-[9.5px] opacity-90 truncate w-full font-medium">${escapeYardHtml(slot.owner || '-')}</div>
                        <div class="flex items-center justify-between gap-1 w-full text-[9px] font-mono opacity-95">
                            <span class="shrink-0">${wtTon}t &bull; ${String(slot.size_type || '').includes('20') ? '20ft' : '40ft'}</span>
                            <span class="px-1 rounded bg-black/25 truncate max-w-[66px]">${escapeYardHtml(custShort)}</span>
                        </div>
                    </button>
                `;
            } else {
                const hCls = compactModal ? 'min-h-[68px]' : 'min-h-[82px]';
                html += `
                    <button type="button" data-slot-empty="${slotKey}" data-slot-blk="${blk}" data-slot-bay="${parseInt(bayStr, 10)}" data-slot-row="${r}" data-slot-tier="${t}"
                        class="${hCls} rounded-xl border border-dashed border-slate-300 bg-white/80 hover:bg-blue-50/70 hover:border-[#0170b9] text-slate-400 hover:text-[#0170b9] flex flex-col items-center justify-center p-1.5 transition cursor-pointer group${ringCls}">
                        <span class="text-[9.5px] font-mono font-bold group-hover:hidden">KOSONG (R${rowStr}-T${tierStr})</span>
                        <span class="hidden group-hover:inline-flex items-center gap-1 text-[10px] font-bold"><i class="fa-solid fa-plus"></i> Stack T${tierStr}</span>
                    </button>
                `;
            }
        }
        html += `</div>`;
    }
    return html;
}

function bindCrossSectionSlotEvents(containerEl) {
    if (!containerEl) return;
    containerEl.querySelectorAll('[data-slot-filled]').forEach(btn => {
        btn.addEventListener('click', () => {
            const b = btn.getAttribute('data-slot-blk');
            const bay = btn.getAttribute('data-slot-bay');
            const r = btn.getAttribute('data-slot-row');
            const t = btn.getAttribute('data-slot-tier');
            const slot = currentYardTwinState?.physical?.yard_matrix_grid?.[b]?.[bay]?.[r]?.[t];
            if (slot) openYardSlotInspector(slot);
        });
    });
    containerEl.querySelectorAll('[data-slot-empty]').forEach(btn => {
        btn.addEventListener('click', () => {
            const b = btn.getAttribute('data-slot-blk');
            const bay = parseInt(btn.getAttribute('data-slot-bay') || '1', 10);
            const r = parseInt(btn.getAttribute('data-slot-row') || '1', 10);
            const t = parseInt(btn.getAttribute('data-slot-tier') || '1', 10);
            openYardPutawayModal(b, bay, r, t);
        });
    });
}

function renderYardBlockTabsAndMatrix(physical, changedBayKeys = new Set(), changedSlotKeys = new Set()) {
    const stats = physical.yard_matrix_stats || {};
    const blocks = stats.blocks || {};
    const bayCountsAll = stats.bay_counts || {};
    const grid = physical.yard_matrix_grid || {};

    if (!blocks[selectedMatrixBlock]) selectedMatrixBlock = 'A';
    const curBlkSum = blocks[selectedMatrixBlock] || { name: 'Blok A', zone: 'LADEN_EXP', bays: 10, rows: 4, tiers: 4, equipment: 'RS-01', color: 'blue' };
    const maxBayForBlk = Math.max(1, parseInt(curBlkSum.bays || 10, 10));
    if (parseInt(selectedMatrixBay, 10) > maxBayForBlk) selectedMatrixBay = '01';
    // Jika bay terpilih kosong padahal blok ini punya isi di bay lain, arahkan otomatis ke bay terisi pertama agar user langsung melihat tumpukannya
    const selBlkBayCounts = normObj(bayCountsAll[selectedMatrixBlock]);
    if (parseInt(selBlkBayCounts[selectedMatrixBay] || 0, 10) === 0) {
        const occBayKeys = Object.keys(selBlkBayCounts).filter(k => parseInt(selBlkBayCounts[k] || 0, 10) > 0).sort();
        if (occBayKeys.length > 0) {
            selectedMatrixBay = pad2(occBayKeys[0]);
        }
    }

    // Render Block Overview Cards (Layer 1)
    const overviewEl = document.getElementById('yardBlocksOverviewGrid');
    if (overviewEl) {
        let cardsHtml = '';
        Object.keys(blocks).forEach(bCode => {
            const bs = blocks[bCode];
            const theme = getYardBlockTheme(bs.color);
            const isSelectedBlk = (bCode === selectedMatrixBlock);
            const bCounts = normObj(bayCountsAll[bCode]);
            const blkGrid = normObj(grid[bCode]);
            const maxBays = Math.max(1, parseInt(bs.bays || 4, 10));
            const tileColsCls = (maxBays <= 4) ? 'grid-cols-4' : ((maxBays === 6) ? 'grid-cols-3' : ((maxBays <= 10) ? 'grid-cols-5' : 'grid-cols-4'));

            let bayTiles = '';
            for (let b = 1; b <= maxBays; b++) {
                const bayStr = pad2(b);
                const cnt = parseInt(bCounts[bayStr] || 0, 10);
                const isSelBay = isSelectedBlk && (bayStr === selectedMatrixBay);
                const isChangedBay = changedBayKeys.has(`${bCode}-${bayStr}`);

                // Detect any customs hold in this bay
                let bayHold = false;
                const bayData = normObj(blkGrid[bayStr]);
                Object.values(bayData).forEach(rObj => {
                    Object.values(normObj(rObj)).forEach(sl => {
                        if (isCustomsHoldStatus(sl.customs)) bayHold = true;
                    });
                });

                const tileCls = bayHold
                    ? 'bg-red-600 text-white border-red-700'
                    : (cnt > 0 ? `${theme.mini} border-transparent shadow-2xs` : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200');
                const ring = isSelBay ? ' ring-2 ring-orange-500 ring-offset-1 scale-105' : (isChangedBay ? ' ring-2 ring-amber-400 animate-pulse' : '');

                bayTiles += `
                    <button type="button" onclick="selectYardMatrixSlot('${bCode}', '${bayStr}')"
                        title="Blok ${bCode} Bay ${bayStr}: ${cnt} kontainer terisi"
                        class="px-1.5 py-1 rounded-md border text-[9.5px] font-mono font-bold transition cursor-pointer flex items-center justify-between gap-1 ${tileCls}${ring}">
                        <span>B${bayStr}</span>
                        ${cnt > 0 ? `<span class="px-1 rounded bg-black/20 text-[8.5px]">${cnt}</span>` : ''}
                    </button>
                `;
            }

            cardsHtml += `
                <div class="rounded-xl p-3 border transition-all bg-white h-full flex flex-col justify-between ${isSelectedBlk ? 'border-[#0170b9] ring-2 ring-blue-100 shadow-xs' : 'border-slate-200 hover:border-slate-300'}">
                    <div class="flex items-start justify-between gap-2 mb-2">
                        <button type="button" onclick="selectYardMatrixBlock('${bCode}')" class="text-left cursor-pointer min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span class="px-1.5 py-0.5 rounded font-mono font-black text-[10px] ${theme.chip}">${escapeYardHtml(bCode)}</span>
                                <span class="font-bold text-slate-800 text-[11px] truncate">${escapeYardHtml(bs.name.replace(/^Blok [^—]+—\s*/i, ''))}</span>
                            </div>
                        </button>
                        <div class="flex items-center gap-1 shrink-0">
                            ${bs.hold_count > 0 ? `<span class="px-1.5 py-0.5 rounded-full bg-red-50 text-red-700 border border-red-200 font-bold text-[9px]">${bs.hold_count} HOLD</span>` : ''}
                            <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-mono font-bold text-[10px]">${bs.occupied}/${bs.total_slots}</span>
                        </div>
                    </div>
                    <div class="grid ${tileColsCls} gap-1 mt-auto">${bayTiles}</div>
                </div>
            `;
        });
        overviewEl.innerHTML = cardsHtml;
    }

    // Render Block Tabs in Cross Section
    const tabsEl = document.getElementById('yardMatrixBlockTabs');
    if (tabsEl) {
        let tHtml = '';
        Object.keys(blocks).forEach(bCode => {
            const bs = blocks[bCode];
            const active = (bCode === selectedMatrixBlock);
            tHtml += `
                <button type="button" onclick="selectYardMatrixBlock('${bCode}')"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer ${active ? 'bg-[#0170b9] text-white shadow-xs' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-100'}">
                    ${escapeYardHtml(bCode)} <span class="font-mono opacity-80">(${bs.occupied})</span>
                </button>
            `;
        });
        tabsEl.innerHTML = tHtml;
    }

    // Render Bay Pills for Selected Block
    const bayPillsEl = document.getElementById('yardMatrixBayPills');
    const curBayCounts = normObj(bayCountsAll[selectedMatrixBlock]);
    if (bayPillsEl) {
        let pHtml = '';
        for (let b = 1; b <= maxBayForBlk; b++) {
            const bayStr = pad2(b);
            const cnt = parseInt(curBayCounts[bayStr] || 0, 10);
            const active = (bayStr === selectedMatrixBay);
            pHtml += `
                <button type="button" onclick="selectYardMatrixSlot('${selectedMatrixBlock}', '${bayStr}')"
                    class="px-2 py-1 rounded-lg text-[10.5px] font-mono font-bold transition cursor-pointer ${active ? 'bg-orange-500 text-white shadow-xs' : (cnt > 0 ? 'bg-blue-50 text-[#0170b9] border border-blue-200 hover:bg-blue-100' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-100')}">
                    B${bayStr}${cnt > 0 ? ` (${cnt})` : ''}
                </button>
            `;
        }
        bayPillsEl.innerHTML = pHtml;
    }

    // Update Cross-Section Titles
    const occCurBay = parseInt(curBayCounts[selectedMatrixBay] || 0, 10);
    const maxBayCap = (parseInt(curBlkSum.rows || 4, 10) * parseInt(curBlkSum.tiers || 4, 10));
    const titleEl = document.getElementById('yardActiveBayTitle');
    const zoneEl = document.getElementById('yardActiveBayZone');
    const occEl = document.getElementById('yardActiveBayOcc');
    const eqEl = document.getElementById('yardActiveBayEquip');

    if (titleEl) titleEl.textContent = `BLOK ${selectedMatrixBlock} • BAY ${selectedMatrixBay}`;
    if (zoneEl) zoneEl.textContent = curBlkSum.name || 'Container Yard';
    if (occEl) occEl.textContent = `${occCurBay}/${maxBayCap} Slot Terisi`;
    if (eqEl) eqEl.innerHTML = `<i class="fa-solid fa-truck-monster text-orange-500 mr-1"></i>Alat Penumpuk: ${escapeYardHtml(curBlkSum.equipment || 'RS-01')}`;

    const gridEl = document.getElementById('yardCrossSectionGrid');
    if (gridEl) {
        gridEl.innerHTML = renderBayCrossSectionHtml(selectedMatrixBlock, selectedMatrixBay, changedSlotKeys, false);
        bindCrossSectionSlotEvents(gridEl);
    }

    // Also update Dynamic Modal Bay Matrix if currently open
    const bayModal = document.getElementById('bayMatrixModal');
    if (bayModal && !bayModal.classList.contains('hidden')) {
        renderDynamicBayMatrixModal(selectedMatrixBlock, selectedMatrixBay, changedSlotKeys);
    }
}

function renderDynamicBayMatrixModal(blk, bayStr, changedSlotKeys = new Set()) {
    const titleEl = document.getElementById('bayMatrixModalTitle');
    const subEl = document.getElementById('bayMatrixModalSub');
    const bodyEl = document.getElementById('bayMatrixModalBody');
    const cfg = currentYardTwinState?.physical?.yard_matrix_catalog?.[blk] || { name: 'Blok ' + blk, rows: 4, tiers: 4 };
    if (titleEl) titleEl.textContent = `Penampang 2D Matrix — Blok ${blk} (Bay ${bayStr})`;
    if (subEl) subEl.textContent = `${cfg.name} • ${cfg.rows || 4} Row × ${cfg.tiers || 4} Tier Real-Time SSoT`;
    if (bodyEl) {
        bodyEl.innerHTML = renderBayCrossSectionHtml(blk, bayStr, changedSlotKeys, true);
        bindCrossSectionSlotEvents(bodyEl);
    }
}

function showBayMatrixView() {
    const blk = selectedMatrixBlock || 'A';
    const bayStr = selectedMatrixBay || '01';
    renderDynamicBayMatrixModal(blk === 'RAIL' ? 'D' : blk, bayStr);
    const m = document.getElementById('bayMatrixModal');
    if (m) m.classList.remove('hidden');
}

function closeBayMatrixModal() {
    const m = document.getElementById('bayMatrixModal');
    if (m) m.classList.add('hidden');
}

function renderLiveYardMatrix(physical, toastHint = null, force3DRebuild = false) {
    if (!physical || !physical.yard_matrix_catalog) return;
    if (!currentYardTwinState || typeof currentYardTwinState !== 'object') currentYardTwinState = {};
    currentYardTwinState.physical = physical;

    const grid = physical.yard_matrix_grid || {};
    const stats = physical.yard_matrix_stats || {};
    const nextSlotMap = {};
    const changedBayKeys = new Set();
    const changedSlotKeys = new Set();
    const changeNotes = [];

    Object.keys(grid).forEach(blk => {
        const blkObj = normObj(grid[blk]);
        Object.keys(blkObj).forEach(bayS => {
            const bayObj = normObj(blkObj[bayS]);
            Object.keys(bayObj).forEach(rowS => {
                const rowObj = normObj(bayObj[rowS]);
                Object.keys(rowObj).forEach(tierS => {
                    const sl = rowObj[tierS];
                    if (!sl) return;
                    const key = `${blk}-${bayS}-${rowS}-${tierS}`;
                    const ctr = String(sl.container_number || '');
                    nextSlotMap[key] = ctr;
                    if (prevYardSlotMap !== null && prevYardSlotMap[key] !== ctr) {
                        changedBayKeys.add(`${blk}-${bayS}`);
                        changedSlotKeys.add(key);
                        changeNotes.push(`+ ${ctr} -> ${key}`);
                    }
                });
            });
        });
    });

    if (prevYardSlotMap !== null) {
        Object.keys(prevYardSlotMap).forEach(oldKey => {
            if (!nextSlotMap[oldKey]) {
                const parts = oldKey.split('-');
                if (parts.length >= 2) changedBayKeys.add(`${parts[0]}-${parts[1]}`);
                changedSlotKeys.add(oldKey);
            }
        });
    }

    const hadChanges = (prevYardSlotMap !== null && changedSlotKeys.size > 0);
    prevYardSlotMap = nextSlotMap;

    // Update Summary Counters & KPI Micro-Cards
    const occCnt = parseInt(stats.occupied_yard_slots ?? 0, 10);
    const totalSlots = parseInt(stats.total_slots ?? 928, 10);
    const emptyCnt = parseInt(stats.empty_yard_slots ?? (totalSlots - occCnt), 10);
    const teus = parseInt(stats.teus_in_yard ?? 0, 10);
    const occPct = Number(stats.occupancy_pct || 0);

    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(v); };
    setTxt('yardHeaderBoxCount', `MySQL Sync (${occCnt} Box)`);
    setTxt('yardKpiVal-0', String(totalSlots).replace(/\B(?=(\d{3})+(?!\d))/g, '.'));
    setTxt('yardKpiVal-1', `${occPct.toFixed(1).replace('.', ',')}%`);
    setTxt('yardKpiUnit-1', `(${occCnt} Slot / ${teus} TEUs)`);
    setTxt('yardGateStageCnt', stats.gate_staging_count ?? 0);
    setTxt('yardCfsStageCnt', stats.cfs_dock_count ?? 0);
    setTxt('yardRailStageCnt', stats.on_rail_count ?? 0);
    setTxt('yardHoldCnt', stats.hold_count ?? 0);
    setTxt('yardSumBlocks', stats.total_blocks ?? 8);
    setTxt('yardSumOccupied', occCnt);
    setTxt('yardSumEmpty', emptyCnt);
    setTxt('yardSumTeus', teus);
    setTxt('yardOccPctLabel', `${occPct.toFixed(1)}%`);

    const fillEl = document.getElementById('yardOccBarFill');
    if (fillEl) fillEl.style.width = `${Math.max(0, Math.min(100, occPct))}%`;
    const occTextEl = document.getElementById('yardOccText');
    if (occTextEl) occTextEl.textContent = `${occCnt} dari ${totalSlots} slot CY terisi aktif (${teus} TEUs di ${stats.total_blocks ?? 8} Blok CY)`;

    // Refresh #relocateContainerSelect options dynamically
    const relocSel = document.getElementById('relocateContainerSelect');
    if (relocSel && Array.isArray(physical.active_slots)) {
        const prevVal = relocSel.value;
        const validCY = physical.active_slots.filter(s => !['CFS', 'GATE', 'OUTSIDE'].includes(String(s.block || '').toUpperCase()));
        relocSel.innerHTML = '';
        validCY.forEach(s => {
            const o = document.createElement('option');
            o.value = s.container_number;
            o.textContent = `${s.container_number} (${s.size_type || '40ft'}) — Blok ${s.block} Bay ${pad2(s.bay)} Row ${pad2(s.row)} Tier ${pad2(s.tier)}`;
            relocSel.appendChild(o);
        });
        if (prevVal) relocSel.value = prevVal;
    }

    renderYardBlockTabsAndMatrix(physical, changedBayKeys, changedSlotKeys);

    // Sync open Putaway / Relocate preview badges if open
    const putModal = document.getElementById('modalYardSlotPutaway');
    if (putModal && !putModal.classList.contains('hidden')) updatePutawaySlotPreview();
    const relModal = document.getElementById('modalRelocateYard');
    if (relModal && !relModal.classList.contains('hidden')) updateYardRelocateSlotPreview();

    if (toastHint) {
        showYardMatrixToast(toastHint, 'emerald');
    } else if (changeNotes.length > 0) {
        showYardMatrixToast('Sync Real-Time CY SSoT: ' + changeNotes.slice(0, 3).join(' | '), 'emerald');
    }

    // State matriks & modal telah tersinkron langsung (3D terpusat di Digital Twin)
}

function dispatchWorkOrderFromInspector() {
    openModalYardRelocate('');
}

// Universal Deep-Linking Handler
function initYardDeepLinking() {
    const urlParams = new URLSearchParams(window.location.search);
    const focusBox = urlParams.get('focus_box') || urlParams.get('ctr') || urlParams.get('find') || urlParams.get('search');
    const blockParam = urlParams.get('block');
    const actionParam = urlParams.get('action');

    if (blockParam) {
        selectYardMatrixBlock(blockParam.toUpperCase());
    }
    if (focusBox) {
        const cleanBox = focusBox.replace(/[^A-Z0-9]/gi, '').toUpperCase();
        const foundSlot = (currentYardTwinState?.physical?.active_slots || []).find(s =>
            String(s.container_number || '').replace(/[^A-Z0-9]/gi, '').toUpperCase() === cleanBox
        );
        if (foundSlot && foundSlot.block && foundSlot.bay) {
            const normBlk = foundSlot.block === 'RAIL' ? 'D' : String(foundSlot.block).toUpperCase();
            selectYardMatrixSlot(normBlk, foundSlot.bay);
            setTimeout(() => {
                const cell = document.querySelector(`[data-slot-filled="${foundSlot.container_number}"]`);
                if (cell) {
                    cell.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    cell.classList.add('ring-4', 'ring-orange-400', 'shadow-lg');
                    setTimeout(() => cell.classList.remove('ring-4', 'ring-orange-400', 'shadow-lg'), 4000);
                }
            }, 150);
        }
    }
    if (actionParam === 'relocate') {
        openModalYardRelocate(focusBox || '');
    }
}

// Modal Relokasi Kontainer VMT
function openModalYardRelocate(prefillId = '') {
    const m = document.getElementById('modalRelocateYard');
    document.getElementById('relocYardErrorBox')?.classList.add('hidden');
    if (m) {
        m.classList.remove('hidden');
        if (prefillId) {
            const sel = document.getElementById('relocateContainerSelect');
            if (sel) sel.value = prefillId;
        }
        cidpRefreshRelocateEmptySlots();
        cidpSyncRelocateOperatorByBlock();
    }
}

function closeModalYardRelocate() {
    const m = document.getElementById('modalRelocateYard');
    if (m) m.classList.add('hidden');
}

function initYardLiveSync() {
    // Wire AJAX VMT Relocation Form
    const relocForm = document.getElementById('modalRelocateYardForm');
    if (relocForm && !relocForm.dataset.boundAjax) {
        relocForm.dataset.boundAjax = '1';
        relocForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            const fd = new FormData(relocForm);
            const ctr = String(fd.get('container_number') || '');
            const tBlk = String(fd.get('to_block') || 'A');
            const tBay = pad2(fd.get('to_bay') || 1);
            const tRow = pad2(fd.get('to_row') || 1);
            const tTier = pad2(fd.get('to_tier') || 1);
            if (window.cidpConfirm) {
                const okReloc = await window.cidpConfirm({
                    title: 'Konfirmasi Relokasi VMT Kontainer',
                    target: `${ctr} → ${tBlk}-B${tBay}-R${tRow}-T${tTier}`,
                    message: `Pindahkan peti kemas ${ctr} ke slot ${tBlk}-B${tBay}-R${tRow}-T${tTier} dengan unit ${fd.get('equipment_id') || 'RS-01'}?`,
                    confirmText: 'Ya, Eksekusi Relokasi',
                    cancelText: 'Batal',
                    tone: 'primary'
                });
                if (!okReloc) return;
            }
            const errBox = document.getElementById('relocYardErrorBox');
            const btn = document.getElementById('btnSubmitYardReloc');
            errBox?.classList.add('hidden');
            if (btn) { btn.disabled = true; btn.classList.add('opacity-70'); }

            try {
                const res = await fetch('api/yard_action.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'relocate_container',
                        container_number: fd.get('container_number') || '',
                        equipment_id: fd.get('equipment_id') || 'RS-01',
                        operator_name: fd.get('operator_name') || 'Juan Gamaliel',
                        to_block: fd.get('to_block') || 'A',
                        to_bay: parseInt(fd.get('to_bay') || '1', 10),
                        to_row: parseInt(fd.get('to_row') || '1', 10),
                        to_tier: parseInt(fd.get('to_tier') || '1', 10)
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    if (errBox) {
                        errBox.textContent = data.message || 'Relokasi kontainer ditolak.';
                        errBox.classList.remove('hidden');
                    }
                    return;
                }
                closeModalYardRelocate();
                selectedMatrixBlock = String(fd.get('to_block') || 'A').toUpperCase();
                selectedMatrixBay = pad2(fd.get('to_bay') || 1);
                if (typeof window.cidpNotifyTwinSync === 'function') {
                    window.cidpNotifyTwinSync('yard_relocate_vmt');
                }
                const msg = data.gravity_warning ? `${data.message} (${data.gravity_warning})` : data.message;
                if (data.state && data.state.physical) {
                    renderLiveYardMatrix(data.state.physical, msg, true);
                }
            } catch (err) {
                if (errBox) {
                    errBox.textContent = 'Koneksi ke api/yard_action.php gagal: ' + err.message;
                    errBox.classList.remove('hidden');
                }
            } finally {
                if (btn) { btn.disabled = false; btn.classList.remove('opacity-70'); }
            }
        });
    }

    if (currentYardTwinState && currentYardTwinState.physical) {
        renderLiveYardMatrix(currentYardTwinState.physical);
    }

    if (!window._cidpYardSyncMeta) {
        window._cidpYardSyncMeta = { knownSig: (currentYardTwinState?.system?.db_signature || ''), bcBound: false };
    }
    const yRoot = document.getElementById('yardPageRoot');
    if (yRoot && yRoot.getAttribute('data-trigger-sync') === '1' && typeof window.cidpNotifyTwinSync === 'function') {
        yRoot.setAttribute('data-trigger-sync', '0');
        window.cidpNotifyTwinSync('yard_post_action');
    }
    if (!window._cidpYardSyncMeta.bcBound) {
        window._cidpYardSyncMeta.bcBound = true;
        const handleExternalPulse = async () => {
            try {
                const r = await fetch('api/stream_twin.php?poll=1', { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
                if (!r.ok) return;
                const d = await r.json();
                if (d && d.physical) {
                    if (d.system && d.system.db_signature) window._cidpYardSyncMeta.knownSig = d.system.db_signature;
                    renderLiveYardMatrix(d.physical);
                }
            } catch (e) {}
        };
        try {
            if (typeof BroadcastChannel !== 'undefined') {
                const bcY = new BroadcastChannel('cidp_twin_sync');
                bcY.onmessage = handleExternalPulse;
            }
        } catch (e) {}
        window.addEventListener('storage', ev => {
            if (ev && ev.key === 'cidp_twin_sync_pulse') handleExternalPulse();
        });
    }

    const startFallback = () => {
        if (yardFallbackTimer) return;
        yardFallbackTimer = setInterval(async () => {
            if (document.hidden || !document.getElementById('yardMatrixSection')) return;
            try {
                const kSig = window._cidpYardSyncMeta ? (window._cidpYardSyncMeta.knownSig || '') : '';
                const res = await fetch('api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(kSig), { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
                if (!res.ok) return;
                const payload = await res.json();
                const liveSig = payload ? (payload.db_signature || (payload.system && payload.system.db_signature) || '') : '';
                if (liveSig && window._cidpYardSyncMeta) {
                    if (!payload.unchanged) {
                        window._cidpYardSyncMeta.knownSig = liveSig;
                        if (payload.physical) renderLiveYardMatrix(payload.physical);
                    }
                } else if (payload && payload.physical) {
                    renderLiveYardMatrix(payload.physical);
                }
            } catch (e) {}
        }, 4500);
    };

    const connectSse = () => {
        if (typeof EventSource === 'undefined') {
            startFallback();
            return;
        }
        if (yardEventSource) {
            try { yardEventSource.close(); } catch (e) {}
        }

        const badge = document.getElementById('yardLiveStreamBadge');
        const badgeTxt = document.getElementById('yardLiveStreamText');
        const es = new EventSource('api/stream_twin.php');
        yardEventSource = es;

        const handleSse = (ev) => {
            if (yardFallbackTimer) {
                clearInterval(yardFallbackTimer);
                yardFallbackTimer = null;
            }
            if (badge && badgeTxt) {
                badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
                badgeTxt.textContent = 'Live SSE Sync (SSoT)';
            }
            try {
                const payload = JSON.parse(ev.data);
                if (payload && payload.physical) renderLiveYardMatrix(payload.physical);
            } catch (err) {}
        };

        es.addEventListener('initial_state', handleSse);
        es.addEventListener('state_update', handleSse);
        es.addEventListener('reconnect_advisory', () => {
            try { es.close(); } catch (e) {}
            setTimeout(connectSse, 400);
        });
        es.onerror = () => {
            if (badge && badgeTxt) {
                badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200';
                badgeTxt.textContent = 'Sync Polling (Fallback)';
            }
            startFallback();
        };
    };

    connectSse();
}

function switchYardStationTab(tab) {
    const pPut = document.getElementById('paneYardTabPutaway');
    const pPck = document.getElementById('paneYardTabPicking');
    const bPut = document.getElementById('btnYardTabPutaway');
    const bPck = document.getElementById('btnYardTabPicking');
    const isPut = (tab !== 'picking');
    if (pPut) pPut.classList.toggle('hidden', !isPut);
    if (pPck) pPck.classList.toggle('hidden', isPut);
    if (bPut) bPut.className = isPut
        ? 'px-3 py-1.5 rounded-xl text-xs font-extrabold transition flex items-center gap-1.5 bg-[#004b87] text-white shadow-2xs cursor-pointer'
        : 'px-3 py-1.5 rounded-xl text-xs font-extrabold transition flex items-center gap-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 cursor-pointer';
    if (bPck) bPck.className = !isPut
        ? 'px-3 py-1.5 rounded-xl text-xs font-extrabold transition flex items-center gap-1.5 bg-[#004b87] text-white shadow-2xs cursor-pointer'
        : 'px-3 py-1.5 rounded-xl text-xs font-extrabold transition flex items-center gap-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 cursor-pointer';
}

function syncRowOperator(selEl, opInputId) {
    const inp = document.getElementById(opInputId);
    const opt = selEl && selEl.selectedIndex >= 0 ? selEl.options[selEl.selectedIndex] : null;
    if (inp && opt && opt.dataset.op) {
        inp.value = opt.dataset.op;
    }
}

window.runBatchLiftOffToYard = function(cnt, btnEl) {
    return window.cidpTriggerAction({
        title: 'Tumpuk Semua Kontainer Antrean ke Lapangan Yard',
        target: cnt + ' Kontainer (Auto-Stacking Vertikal Tier 1-4)',
        message: 'Eksekusi seluruh Work Order Lift-Off untuk ' + cnt + ' kontainer yang sudah Gate-In agar langsung masuk dan bertumpuk vertikal di Blok Yard serta tampil real-time di Digital Twin 3D?',
        confirmText: 'Ya, Tumpuk Semua Sekarang',
        cancelText: 'Batal',
        btn: btnEl,
        endpoint: 'api/dryport_action.php',
        payload: { action: 'execute_batch_work_orders', limit: Math.max(50, cnt), wo_mode: 'LIFTOFF' }
    });
};

window.executeRowSlotAssign = function(ctr, rowKey, btnEl) {
    const blk = document.getElementById(rowKey + '_blk')?.value || 'B';
    const slotVal = document.getElementById(rowKey + '_slot')?.value || '';
    const parts = slotVal.split('-');
    if (parts.length !== 3) {
        if (window.cidpToast) window.cidpToast('Slot Tidak Tersedia', 'Tidak ada slot kosong di Blok ' + blk + '. Pilih blok lain yang masih kosong.', 'warning');
        return;
    }
    const bay  = parseInt(parts[0], 10);
    const row  = parseInt(parts[1], 10);
    const tier = parseInt(parts[2], 10);
    const slotTxt = `${blk}-B${String(bay).padStart(2,'0')}-R${String(row).padStart(2,'0')}-T${String(tier).padStart(2,'0')}`;

    return window.cidpTriggerAction({
        title: 'Konfirmasi Alokasi Slot Kosong (Yard Planner)',
        target: `${ctr} -> ${slotTxt}`,
        message: `Tetapkan koordinat slot ${slotTxt} untuk kontainer ${ctr} dan kirim Work Order ke Alat Berat tanpa me-refresh halaman?`,
        confirmText: 'Ya, Tetapkan Slot',
        cancelText: 'Tidak',
        btn: btnEl,
        endpoint: 'api/yard_action.php',
        payload: { action: 'assign_slot', container_number: ctr, operator_name: 'Yard Planner CIDP', to_block: blk, to_bay: bay, to_row: row, to_tier: tier }
    });
};

function exportYardHistoryCsv() {
    const tbl = document.getElementById('yardVmtTable');
    if (!tbl) return;
    const rows = Array.from(tbl.querySelectorAll('tr'));
    const csv = rows.map(tr => Array.from(tr.querySelectorAll('th,td')).map(td => '"' + td.innerText.replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"').join(',')).join('\r\n');
    const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'Laporan_Pergerakan_Blok_Yard_CIDP_' + new Date().toISOString().slice(0, 10) + '.csv';
    a.click();
}

function printYardHistoryReport() {
    const headers = ['Waktu', 'Tahap / Aktivitas', 'Nomor Kontainer', 'Lokasi Asal → Tujuan', 'Alat Berat & Eksekutor', 'Biaya Layanan'];
    const rows = [];
    document.querySelectorAll('#yardVmtTable tbody tr').forEach(tr => {
        if (tr.hasAttribute('data-empty-row') || tr.dataset.filteredOut === '1') return;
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
        if (window.cidpToast) window.cidpToast('Data Kosong', 'Belum ada riwayat pergerakan yard untuk dicetak.', 'warning');
        return;
    }
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printTableReport === 'function') {
        CIDPPrint.printTableReport('LAPORAN AUDIT PERGERAKAN BLOK YARD & ALAT BERAT (VMT)', headers, rows, {
            category: 'YARD-VMT',
            stats: [
                { label: 'Total Aktivitas Tercatat', value: rows.length + ' Log' },
                { label: 'Standar Akurasi RTK', value: '±2 cm GPS' },
                { label: 'Status SSoT', value: 'TERVERIFIKASI' }
            ]
        });
    } else if (window.cidpToast) {
        window.cidpToast('Modul Cetak Belum Siap', 'Muat ulang halaman agar modul cetak A4 tersedia.', 'warning');
    }
}

function cidpInitRowSlotDropdowns() {
    document.querySelectorAll('select[data-row-slot-init="1"]').forEach(sel => {
        const blk = sel.dataset.blk || 'A';
        const ctr = sel.dataset.ctr || '';
        const btn = sel.dataset.btn ? document.getElementById(sel.dataset.btn) : null;
        cidpPopulateEmptyYardSelect(blk, ctr, sel, {
            bay: parseInt(sel.dataset.bay || '1', 10),
            row: parseInt(sel.dataset.row || '1', 10),
            tier: parseInt(sel.dataset.tier || '1', 10)
        }, btn);
    });
}

// Jalankan saat DOM siap
document.addEventListener('DOMContentLoaded', () => {
    initYardLiveSync();
    cidpInitRowSlotDropdowns();
    setTimeout(initYardDeepLinking, 150);
});
window.cidpOnSoftRefresh = function() {
    initYardLiveSync();
    cidpInitRowSlotDropdowns();
};
</script>

<!-- MODAL RELOKASI KONTAINER LAPANGAN (VMT JOB ORDER) -->
<div id="modalRelocateYard" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-4 hidden animate-fadeIn">
    <div class="bg-white rounded-3xl shadow-2xl max-w-lg w-full overflow-hidden border border-gray-100 transform transition-all text-xs">
        <div class="bg-gradient-to-r from-orange-500 via-orange-600 to-[#0170b9] p-5 text-white flex items-center justify-between">
            <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-white/20 backdrop-blur-sm flex items-center justify-center text-lg shadow-inner">
                    <i class="fa-solid fa-arrows-up-down-left-right"></i>
                </div>
                <div>
                    <h3 class="text-base font-extrabold leading-tight">Relokasi Kontainer Lapangan (VMT Dispatch)</h3>
                    <p class="text-[11px] text-blue-100">Sinkronisasi Posisi Bay-Row-Tier ke Basis Data &amp; Log Peristiwa</p>
                </div>
            </div>
            <button onclick="closeModalYardRelocate()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" id="modalRelocateYardForm" data-cidp-bypass="1" data-no-intercept="1" class="p-6 space-y-4">
            <input type="hidden" name="yard_action" value="relocate_container">

            <div>
                <label class="block text-[11px] font-bold text-gray-700 mb-1">Pilih Peti Kemas / Kontainer *</label>
                <select name="container_number" id="relocateContainerSelect" onchange="cidpRefreshRelocateEmptySlots()" required class="w-full px-3 py-2 bg-gray-50 border border-gray-200 rounded-xl font-mono text-xs font-bold text-gray-900 focus:ring-2 focus:ring-blue-500">
                    <?php foreach ($yard_containers as $yc): ?>
                        <option value="<?= $yc['id'] ?>">
                            <?= $yc['id'] ?> (<?= $yc['iso'] ?>) — Blok <?= $yc['blok'] ?> Bay <?= $yc['bay'] ?> Row <?= $yc['row'] ?> Tier <?= $yc['tier'] ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="text-[10px] text-gray-400 mt-1 block">Tersambung langsung ke master record tabel <code>containers</code>.</span>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] font-bold text-gray-700 mb-1">Alat Berat Eksekutor *</label>
                    <select name="equipment_id" id="relocateEquipSelect" onchange="cidpSyncRelocateOperatorByEquip(this)" class="w-full px-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500">
                        <?php foreach ($yard_eq_list as $ye): ?>
                            <option value="<?= htmlspecialchars($ye['equipment_id']) ?>" data-op="<?= htmlspecialchars($ye['operator_name'] ?? 'Operator') ?>">
                                <?= htmlspecialchars($ye['equipment_id']) ?> (<?= htmlspecialchars($ye['brand_model'] ?? 'MHE') ?> — <?= htmlspecialchars($ye['operator_name'] ?? '-') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-[11px] font-bold text-gray-700">Nama Operator VMT</label>
                        <span id="relocateRuleHint" class="text-[9.5px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-1.5 py-0.2 rounded">Auto per Blok</span>
                    </div>
                    <input type="text" name="operator_name" id="relocateOperatorInput" value="<?= htmlspecialchars($yard_block_op_rules['A']['operator_name'] ?? 'Budi Santoso') ?>" class="w-full px-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500">
                </div>
            </div>

            <div class="bg-blue-50/60 p-3.5 rounded-2xl border border-blue-100">
                <div class="text-[11px] font-bold text-blue-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-location-crosshairs text-blue-600"></i>
                    <span>Koordinat Posisi Baru di Lapangan</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-600 mb-0.5">Blok Yard *</label>
                        <select name="to_block" id="relocateToBlock" onchange="cidpRefreshRelocateEmptySlots(); cidpSyncRelocateOperatorByBlock(this.value);" class="w-full px-2 py-1.5 bg-white border border-gray-200 rounded-lg text-xs font-bold text-gray-800">
                            <option value="A">Blok A (Ekspor)</option>
                            <option value="B">Blok B (Impor)</option>
                            <option value="C">Blok C (Domestik)</option>
                            <option value="D">Blok D (KA Buffer)</option>
                            <option value="E">Blok E (Karantina)</option>
                            <option value="DG">Blok DG (Hazard)</option>
                            <option value="EMPTY">Blok Empty</option>
                            <option value="REEFER">Blok Reefer</option>
                            <option value="CFS">Gudang CFS (LCL)</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-[10px] font-bold text-gray-600 mb-0.5">Pilih Slot Kosong Tersedia (Terisi Tidak Ditampilkan)</label>
                        <select id="relocateEmptySlotSelect" onchange="cidpSyncRelocateCoordsFromSelect()" class="w-full px-2.5 py-1.5 bg-emerald-50 border border-emerald-200 rounded-lg text-xs font-mono font-bold text-emerald-950"></select>
                        <input type="hidden" name="to_bay" id="relocateToBay" value="1">
                        <input type="hidden" name="to_row" id="relocateToRow" value="1">
                        <input type="hidden" name="to_tier" id="relocateToTier" value="1">
                    </div>
                </div>
                <div id="relocYardSlotPreview" class="mt-2 px-2.5 py-1.5 rounded-xl text-[10.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">SLOT KOSONG — SIAP VMT</div>
            </div>

            <div id="relocYardErrorBox" class="hidden p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-[11px] font-semibold"></div>

            <div class="pt-3 border-t border-gray-100 flex items-center justify-end space-x-2">
                <button type="button" onclick="closeModalYardRelocate()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" id="btnSubmitYardReloc" class="px-5 py-2 bg-[#004b87] hover:bg-[#0170b9] text-white font-bold rounded-xl shadow-md transition flex items-center space-x-1.5 cursor-pointer">
                    <i class="fa-solid fa-check"></i>
                    <span>Eksekusi Relokasi</span>
                </button>
            </div>
        </form>
    </div>
</div>
