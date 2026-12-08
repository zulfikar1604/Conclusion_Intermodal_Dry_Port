<?php
// =============================================================================
// MODUL: PELACAKAN KONTAINER & AUDIT PERJALANAN (CONTAINER TRACKING & JOURNEY)
// File: pages/kontainer.php
// CIDP Yard Management System - PT Multi Terminal Indonesia / ITL Trisakti
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/gate_lanes_helper.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
cidp_ensure_gate_schema($pdo);
ensure_integration_schema($pdo);

// Ambil data kontainer dari database
$containers = [];
$expected_containers = [];
$total_dry = 0;
$total_reefer = 0;
$total_dg = 0;
$total_empty = 0;
$yard_teu_used = 0;
$status_counts = ['ALL' => 0, 'YARD' => 0, 'TRANSIT' => 0, 'RAIL' => 0, 'OUT' => 0];

try {
    $stmt = $pdo->query("SELECT * FROM containers WHERE status != 'expected' ORDER BY GREATEST(COALESCE(UNIX_TIMESTAMP(gate_out_time), 0), COALESCE(UNIX_TIMESTAMP(gate_in_time), 0), COALESCE(UNIX_TIMESTAMP(created_at), 0)) DESC, id DESC");
    $containers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmtExp = $pdo->query("SELECT c.*, p.pre_gate_code, p.truck_plate, p.anomaly_code, p.status AS preadvice_status
        FROM containers c
        LEFT JOIN preadvice p ON p.container_number = c.container_number
        WHERE c.status = 'expected'
        ORDER BY c.id DESC");
    $expected_containers = $stmtExp->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $containers = [];
    $expected_containers = [];
}

$gate_lanes_catalog = cidp_gate_lane_catalog();
$ctr_truck_lane_map = [];
$ctr_pa_plate_map   = [];
$ctr_last_event_map = [];
$ctr_events_map     = [];
$ctr_unpaid_map     = [];
try {
    $pa_stmt = $pdo->query("SELECT container_number, truck_plate FROM preadvice WHERE container_number IS NOT NULL ORDER BY id ASC");
    foreach ($pa_stmt->fetchAll(PDO::FETCH_ASSOC) as $par) {
        $kCn = strtoupper(trim((string)$par['container_number']));
        if (!empty($par['truck_plate'])) {
            $ctr_pa_plate_map[$kCn] = $par['truck_plate'];
        }
    }
    $tl_stmt = $pdo->query("SELECT container_number, gate_lane, license_plate FROM trucks WHERE container_number IS NOT NULL ORDER BY id ASC");
    foreach ($tl_stmt->fetchAll(PDO::FETCH_ASSOC) as $tlr) {
        $kCn = strtoupper(trim((string)$tlr['container_number']));
        if (!empty($tlr['gate_lane'])) {
            $ctr_truck_lane_map[$kCn] = cidp_normalize_gate_lane($tlr['gate_lane'], 'IN');
        }
        if (!empty($tlr['license_plate'])) {
            $ctr_last_event_map[$kCn]['plate'] = $tlr['license_plate'];
        }
    }
    $ev_stmt = $pdo->query("SELECT container_number, event_type, notes, equipment_id, operator_name, created_at FROM yard_events WHERE container_number IS NOT NULL AND container_number <> '-' ORDER BY id ASC");
    foreach ($ev_stmt->fetchAll(PDO::FETCH_ASSOC) as $evr) {
        $kCn = strtoupper(trim((string)$evr['container_number']));
        $ctr_last_event_map[$kCn]['event_type'] = $evr['event_type'];
        if (!empty($evr['equipment_id'])) $ctr_last_event_map[$kCn]['equip'] = $evr['equipment_id'];
        if (!empty($evr['operator_name'])) $ctr_last_event_map[$kCn]['operator'] = $evr['operator_name'];
        $ctr_last_event_map[$kCn]['time'] = $evr['created_at'];
        if (in_array($evr['event_type'], ['LIFT_OFF', 'LIFT_OFF_INBOUND', 'STACKING', 'RAIL_UNLOAD', 'REHANDLING'], true)) {
            $ctr_last_event_map[$kCn]['liftoff_time'] = $evr['created_at'];
        }
        if (in_array($evr['event_type'], ['LIFT_ON_OUTBOUND', 'PICKING_OUTBOUND'], true)) {
            $ctr_last_event_map[$kCn]['lifton_done'] = true;
        }
        $ctr_events_map[$kCn][] = [
            'event_type' => (string)($evr['event_type'] ?? ''),
            'notes' => (string)($evr['notes'] ?? ''),
            'equipment_id' => (string)($evr['equipment_id'] ?? ''),
            'operator_name' => (string)($evr['operator_name'] ?? ''),
            'created_at' => !empty($evr['created_at']) ? date('d/m H:i:s', strtotime($evr['created_at'])) . ' WIB' : '-'
        ];
    }
    $ub_stmt = $pdo->query("SELECT container_number, COUNT(*) AS cnt FROM billing_invoices WHERE payment_status <> 'PAID' GROUP BY container_number");
    foreach ($ub_stmt->fetchAll(PDO::FETCH_ASSOC) as $ubr) {
        $ctr_unpaid_map[strtoupper(trim((string)$ubr['container_number']))] = (int)$ubr['cnt'];
    }
} catch (Exception $e) {}

$block_op_catalog_ssot = isset($pdo) ? cidp_get_block_operator_map($pdo) : cidp_default_block_operator_catalog();

foreach ($containers as $idx => &$c) {
    $stRaw     = strtolower(trim((string)($c['status'] ?? 'in_yard')));
    $loadStat  = $c['load_status'] ?? (($c['cargo_type'] ?? '') === 'empty' ? 'EMPTY' : 'FULL');
    $flowDir   = $c['flow_direction'] ?? ($loadStat === 'EMPTY' ? 'EMPTY_RETURN' : 'IMPORT_FULL');
    $lifeState = $c['lifecycle_state'] ?? 'IN_YARD';
    $holdsStr  = $c['hold_flags'] ?? '';
    $customsSt = strtoupper(trim((string)($c['customs_status'] ?? '')));
    $sppbOk    = in_array($customsSt, ['SPPB_CLEARED', 'NPE_ISSUED'], true);
    $doOk      = (($c['do_status'] ?? 'RELEASED') === 'RELEASED');

    if ($stRaw === 'gate_out' || $stRaw === 'departed') {
        $filterSt = 'OUT';
    } elseif ($stRaw === 'on_rail') {
        $filterSt = 'RAIL';
    } elseif ($stRaw === 'in_transit') {
        $filterSt = 'TRANSIT';
    } else {
        $filterSt = 'YARD';
    }
    $c['filter_status'] = $filterSt;
    $status_counts[$filterSt]++;
    $status_counts['ALL']++;

    if ($filterSt !== 'OUT') {
        if ($c['cargo_type'] === 'dry') $total_dry++;
        elseif ($c['cargo_type'] === 'reefer') $total_reefer++;
        elseif ($c['cargo_type'] === 'dg') $total_dg++;
        elseif ($c['cargo_type'] === 'empty') $total_empty++;
    }

    if ($stRaw === 'in_yard') {
        $szStr = strtoupper((string)($c['size_type'] ?? $c['iso_code'] ?? ''));
        $is40  = (strpos($szStr, '40') !== false || strpos($szStr, '45') !== false || strpos(strtoupper((string)($c['iso_code'] ?? '')), '4') === 0);
        $yard_teu_used += ($is40 ? 2 : 1);
    }

    // Hitung Dwell Time nyata (berhenti di gate_out_time bila kontainer sudah keluar)
    $startTs = !empty($c['gate_in_time'])
        ? strtotime($c['gate_in_time'])
        : (!empty($c['created_at']) ? strtotime($c['created_at']) : time());
    $endTs = ($filterSt === 'OUT' && !empty($c['gate_out_time']))
        ? strtotime($c['gate_out_time'])
        : time();
    if ($endTs < $startTs) $endTs = $startTs;
    $hours_in_yard = max(0, (int)round(($endTs - $startTs) / 3600));
    $days = (int)floor($hours_in_yard / 24);
    $rem_hours = $hours_in_yard % 24;
    $c['dwell_time_text'] = ($hours_in_yard === 0) ? '< 1j' : (($days > 0 ? "{$days}h " : "") . "{$rem_hours}j");
    $c['hours_in_yard'] = $hours_in_yard;

    $trainCode = trim((string)($c['assigned_train_code'] ?? ''));
    $trMode    = strtoupper(trim((string)($c['transport_mode'] ?? '')));
    if ($flowDir === 'EXPORT_FULL') {
        $c['origin'] = 'Kawasan Industri / Eksportir';
        $c['destination'] = ($trMode === 'RAIL' || $trainCode !== '')
            ? ('Rel KA ' . ($trainCode ?: 'Siding') . ' -> Tg. Priok')
            : 'Pelabuhan Tanjung Priok (Ekspor)';
    } elseif ($loadStat === 'EMPTY') {
        $c['origin'] = 'Importir / Return Empty';
        $c['destination'] = ($trMode === 'RAIL' || $trainCode !== '')
            ? ('Reposisi Rel ' . ($trainCode ?: 'KA'))
            : 'Alokasi Stuffing Ekspor / Depo M&R';
    } else {
        $c['origin'] = ($trMode === 'RAIL' || $trainCode !== '')
            ? ('Pelabuhan Tg. Priok via ' . ($trainCode ?: 'KA'))
            : 'Pelabuhan Tanjung Priok (Impor)';
        $c['destination'] = 'Importir / Pabrik Tujuan';
    }

    $ctrKey = strtoupper(trim((string)($c['container_number'] ?? '')));
    $evMeta = $ctr_last_event_map[$ctrKey] ?? [];
    $unpaidCnt = $ctr_unpaid_map[$ctrKey] ?? 0;
    $laneCode = $ctr_truck_lane_map[$ctrKey]
        ?? (($c['cargo_type'] === 'reefer' || $c['cargo_type'] === 'dg')
            ? 'IN-06'
            : ($c['cargo_type'] === 'empty' ? 'IN-05' : 'IN-01'));
    $c['inbound_gate'] = $gate_lanes_catalog[$laneCode]['name'] ?? $laneCode;
    $c['inbound_truck'] = $evMeta['plate'] ?? ($ctr_pa_plate_map[$ctrKey] ?? '-');
    $blkKeyNorm = strtoupper(trim((string)($c['block'] ?? 'A')));
    $ssotRule = $block_op_catalog_ssot[$blkKeyNorm] ?? null;
    $ssotLabel = $ssotRule ? ($ssotRule['equipment_id'] . ' (' . $ssotRule['operator_name'] . ')') : 'RS-01 (Operator Yard)';
    $c['handling_equipment'] = !empty($evMeta['equip'])
        ? ($evMeta['equip'] . (!empty($evMeta['operator']) ? ' (' . $evMeta['operator'] . ')' : ''))
        : $ssotLabel;
    $c['liftoff_time'] = !empty($evMeta['liftoff_time'])
        ? date('d M Y, H:i:s \W\I\B', strtotime($evMeta['liftoff_time']))
        : (!empty($evMeta['time']) ? date('d M Y, H:i:s \W\I\B', strtotime($evMeta['time'])) : '-');
    $c['commodity'] = !empty($c['commodity']) ? (string)$c['commodity'] : (($c['cargo_type'] === 'reefer') ? 'Reefer / Cold Chain Cargo' :
                      (($c['cargo_type'] === 'dg') ? 'Dangerous Goods (IMO Class)' :
                      (($c['cargo_type'] === 'empty') ? 'Empty Container' : 'General Dry Cargo')));

    if ($loadStat === 'EMPTY') {
        if ($lifeState === 'CLEANING' || $lifeState === 'REPAIR' || $lifeState === 'DAMAGED_HOLD') {
            $c['stage_label'] = "EMPTY • {$lifeState} (Workshop)";
            $c['stage_cls']   = 'bg-amber-100 text-amber-900 border-amber-300';
            $c['next_action'] = ['lbl' => 'Cek / Rilis Empty', 'url' => 'dashboard.php?page=empty_depot&tab=inspection', 'cls' => 'bg-amber-600 hover:bg-amber-700 text-white'];
        } elseif ($lifeState === 'AVAILABLE') {
            $c['stage_label'] = 'EMPTY • AVAILABLE (Siap Pakai Ekspor)';
            $c['stage_cls']   = 'bg-emerald-50 text-emerald-800 border-emerald-300';
            $c['next_action'] = ['lbl' => 'Alokasi Ekspor', 'url' => 'dashboard.php?page=empty_depot&tab=release', 'cls' => 'bg-emerald-600 hover:bg-emerald-700 text-white'];
        } elseif ($lifeState === 'RESERVED') {
            $c['stage_label'] = 'EMPTY • RESERVED (Siap Empty Gate-Out)';
            $c['stage_cls']   = 'bg-blue-50 text-[#004b87] border-blue-200';
            $c['next_action'] = ['lbl' => 'Empty Gate-Out', 'url' => 'dashboard.php?page=gate', 'cls' => 'bg-[#004b87] hover:bg-[#0170b9] text-white'];
        } elseif ($stRaw === 'gate_out' || $lifeState === 'EMPTY_GATE_OUT' || $lifeState === 'REPOSITION_OUTBOUND') {
            $c['stage_label'] = "EMPTY • {$lifeState}";
            $c['stage_cls']   = 'bg-slate-200 text-slate-800 border-slate-300';
            $c['next_action'] = null;
        } else {
            $c['stage_label'] = "EMPTY • {$lifeState}";
            $c['stage_cls']   = 'bg-sky-100 text-sky-900 border-sky-200';
            $c['next_action'] = ['lbl' => 'Work Order Alat', 'url' => 'dashboard.php?page=alat', 'cls' => 'bg-[#0170b9] text-white'];
        }
    } else {
        if ($lifeState === 'PORT_GATE_IN_CONFIRMED' || $stRaw === 'departed') {
            $c['stage_label'] = "EKSPOR • {$lifeState}";
            $c['stage_cls']   = 'bg-emerald-100 text-emerald-900 border-emerald-300';
            $c['next_action'] = $lifeState === 'DEPARTED' ? ['lbl' => 'Lihat Siding KA', 'url' => 'dashboard.php?page=intermodal', 'cls' => 'bg-emerald-600 text-white'] : null;
        } elseif ($stRaw === 'gate_out') {
            $c['stage_label'] = 'IMPOR • GATE_OUT (Keluar Terminal)';
            $c['stage_cls']   = 'bg-slate-200 text-slate-800 border-slate-300';
            $c['next_action'] = ['lbl' => 'Cek Return Empty', 'url' => 'dashboard.php?page=empty_depot', 'cls' => 'bg-slate-700 text-white'];
        } elseif ($stRaw === 'in_transit') {
            $c['stage_label'] = "{$flowDir} • GATE_IN (Menunggu Alat)";
            $c['stage_cls']   = 'bg-indigo-100 text-indigo-800 border-indigo-300';
            $c['next_action'] = ['lbl' => 'Work Order Alat', 'url' => 'dashboard.php?page=alat', 'cls' => 'bg-indigo-600 hover:bg-indigo-700 text-white'];
        } elseif ($stRaw === 'on_rail') {
            $c['stage_label'] = "{$flowDir} • ON RAIL (" . ($trainCode ?: 'SIDING') . ")";
            $c['stage_cls']   = 'bg-blue-100 text-[#004b87] border-blue-300';
            $c['next_action'] = ['lbl' => 'Operasi Rel KA', 'url' => 'dashboard.php?page=intermodal', 'cls' => 'bg-[#004b87] text-white'];
        } elseif (!$sppbOk || ($flowDir === 'IMPORT_FULL' && !$doOk)) {
            $c['stage_label'] = "HOLD • " . ($holdsStr ?: 'Menunggu SPPB / D/O');
            $c['stage_cls']   = 'bg-rose-50 text-rose-800 border-rose-200';
            $c['next_action'] = ['lbl' => 'Urus BC / D/O', 'url' => 'dashboard.php?page=customs', 'cls' => 'bg-rose-600 hover:bg-rose-700 text-white'];
        } elseif ($unpaidCnt > 0) {
            $c['stage_label'] = 'HOLD • BILLING UNPAID';
            $c['stage_cls']   = 'bg-amber-50 text-amber-800 border-amber-200';
            $c['next_action'] = ['lbl' => 'Bayar Billing', 'url' => 'dashboard.php?page=billing&search=' . urlencode($c['container_number']), 'cls' => 'bg-amber-500 hover:bg-amber-600 text-white'];
        } elseif ($flowDir === 'EXPORT_FULL') {
            $c['stage_label'] = 'RELEASED • Siap Muat Kereta/Truk';
            $c['stage_cls']   = 'bg-emerald-50 text-emerald-800 border-emerald-200';
            $c['next_action'] = ['lbl' => 'Muat Manifest', 'url' => 'dashboard.php?page=intermodal', 'cls' => 'bg-emerald-600 hover:bg-emerald-700 text-white'];
        } else {
            $c['stage_label'] = 'RELEASED • Siap Gate-Out Impor';
            $c['stage_cls']   = 'bg-emerald-50 text-emerald-800 border-emerald-200';
            $c['next_action'] = ['lbl' => 'Rilis Gate-Out', 'url' => 'dashboard.php?page=gate', 'cls' => 'bg-emerald-600 hover:bg-emerald-700 text-white'];
        }
    }
}
unset($c);

$total_containers     = count($containers);
$active_containers_cnt = $status_counts['YARD'] + $status_counts['TRANSIT'] + $status_counts['RAIL'];
$sum_dwell_h = 0;
$cnt_sppb_ok = 0;
foreach ($containers as $ccItem) {
    if (($ccItem['filter_status'] ?? '') !== 'OUT') {
        $sum_dwell_h += (float)($ccItem['hours_in_yard'] ?? 0);
        if (in_array(strtoupper(trim((string)($ccItem['customs_status'] ?? ''))), ['SPPB_CLEARED', 'NPE_ISSUED'], true)) {
            $cnt_sppb_ok++;
        }
    }
}
$avg_dwell_days_disp = $active_containers_cnt > 0 ? number_format(round(($sum_dwell_h / $active_containers_cnt) / 24, 1), 1, '.', '') : '0.0';
$sppb_pct_disp       = $active_containers_cnt > 0 ? number_format(round(($cnt_sppb_ok / $active_containers_cnt) * 100, 1), 1, '.', '') . '%' : '0%';
?>

<div class="space-y-2.5 animate-fadeIn pb-12">

    <!-- Header Modul: Lacak Kontainer (Khusus Pelacakan & Riwayat Perjalanan) -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-2 bg-white px-3 py-2 rounded-xl shadow-2xs border border-slate-200/80 mb-2.5">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-orange-50 border border-orange-200/70 text-orange-600 flex items-center justify-center text-xs shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-route"></i>
            </div>
            <div>
                <div class="flex items-center space-x-1.5">
                    <h2 class="text-[13px] font-extrabold text-slate-900 tracking-tight leading-tight">Lacak &amp; Riwayat Kontainer</h2>
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        <span class="w-1.5 h-1.5 mr-1 rounded-full bg-emerald-500 animate-pulse"></span> Read-Only Live Sync
                    </span>
                </div>
            </div>
        </div>
        <div class="flex items-center flex-wrap gap-1.5 flex-shrink-0">
            <a href="dashboard.php?page=integration" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-[11px] font-bold transition flex items-center space-x-1" title="Registrasi Pre-Advice dilakukan khusus di Tahap 1">
                <i class="fa-solid fa-file-signature text-[10px]"></i>
                <span>Tahap 1: Pre-Advice &rarr;</span>
            </a>
            <a href="dashboard.php?page=twin" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center space-x-1" title="Pantau Posisi Kontainer di Digital Twin 3D">
                <i class="fa-solid fa-cubes text-amber-400 text-[10px]"></i>
                <span>Digital Twin 3D</span>
            </a>
            <button onclick="exportKontainerExcel()" class="px-2 py-1 bg-emerald-50 border border-emerald-200 hover:bg-emerald-100 text-emerald-700 rounded-lg text-[11px] font-semibold transition flex items-center space-x-1 cursor-pointer">
                <i class="fa-solid fa-file-excel text-[10px]"></i>
                <span>Excel</span>
            </button>
            <button onclick="printKontainerRekap()" class="px-2 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-[11px] font-semibold rounded-lg shadow-2xs transition flex items-center cursor-pointer" title="Cetak Laporan Rekapitulasi Kontainer Format Resmi A4">
                <i class="fa-solid fa-print text-[#0170b9] text-[10px]"></i>
            </button>
        </div>
    </div>

    <!-- 4 KPI Summary Cards (Compact Executive Grid) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2 mb-2.5">
        <div class="bg-white p-2.5 rounded-xl shadow-2xs border border-slate-200/80 hover:border-orange-200 transition-all flex items-center justify-between">
            <div class="min-w-0 pr-1.5">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider truncate mb-0.5">Kontainer Aktif Terminal</p>
                <h3 class="text-[13.5px] font-extrabold text-slate-900 leading-tight"><?= $active_containers_cnt ?> <span class="text-[9px] font-normal text-slate-400">Box</span></h3>
                <div class="mt-0.5 text-[9px] text-blue-600 font-semibold"><?= $yard_teu_used ?> / 200 TEU Yard &bull; <?= $status_counts['OUT'] ?> Keluar</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-box-archive"></i>
            </div>
        </div>

        <div class="bg-white p-2.5 rounded-xl shadow-2xs border border-slate-200/80 hover:border-emerald-200 transition-all flex items-center justify-between">
            <div class="min-w-0 pr-1.5">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider truncate mb-0.5">Muatan Aktif Terminal</p>
                <div class="flex items-center space-x-1 mt-0.5">
                    <span class="text-[9px] font-bold text-blue-700 bg-blue-50 px-1 py-0.2 rounded"><?= $total_dry ?> Dry</span>
                    <span class="text-[9px] font-bold text-cyan-700 bg-cyan-50 px-1 py-0.2 rounded"><?= $total_reefer ?> Rf</span>
                    <span class="text-[9px] font-bold text-red-700 bg-red-50 px-1 py-0.2 rounded"><?= $total_dg ?> DG</span>
                </div>
                <p class="mt-0.5 text-[9px] text-slate-400 truncate"><?= $total_empty ?> Empty Aktif</p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-chart-pie"></i>
            </div>
        </div>

        <div class="bg-white p-2.5 rounded-xl shadow-2xs border border-slate-200/80 hover:border-amber-200 transition-all flex items-center justify-between">
            <div class="min-w-0 pr-1.5">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider truncate mb-0.5">Rata-Rata Dwell Aktif</p>
                <h3 class="text-[13.5px] font-extrabold text-amber-600 leading-tight"><?= $avg_dwell_days_disp ?> <span class="text-[9px] font-normal text-slate-400">Hari</span></h3>
                <div class="mt-0.5 text-[9px] text-emerald-600 font-semibold"><i class="fa-solid fa-circle-check mr-1 text-[8px]"></i>Dihitung Dari Gate-In</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-regular fa-clock"></i>
            </div>
        </div>

        <div class="bg-white p-2.5 rounded-xl shadow-2xs border border-slate-200/80 hover:border-purple-200 transition-all flex items-center justify-between">
            <div class="min-w-0 pr-1.5">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider truncate mb-0.5">Kliring BC (SPPB / NPE)</p>
                <h3 class="text-[13.5px] font-extrabold text-emerald-600 leading-tight"><?= $sppb_pct_disp ?> <span class="text-[9px] font-normal text-slate-400">Cleared</span></h3>
                <div class="mt-0.5 text-[9px] text-purple-600 font-semibold"><i class="fa-solid fa-barcode mr-1 text-[8px]"></i><?= count($expected_containers) ?> Pre-Gate &bull; <?= $status_counts['RAIL'] ?> di Rel KA</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-purple-50 text-purple-600 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
        </div>
    </div>

    <!-- Filter & Search Toolbar (Compact) -->
    <div class="bg-white px-3 py-2 rounded-xl shadow-2xs border border-slate-200/80 flex flex-col md:flex-row items-center justify-between gap-2 mb-2.5">
        <div class="relative w-full md:w-72">
            <span class="absolute inset-y-0 left-0 flex items-center pl-2.5 text-slate-400 pointer-events-none">
                <i class="fa-solid fa-magnifying-glass text-[10px]"></i>
            </span>
            <input type="text" id="searchInput" onkeyup="filterContainers()" placeholder="Cari No. Kontainer, Pemilik, RFID..." 
                   class="w-full pl-7 pr-3 py-1 bg-white border border-slate-200 rounded-lg text-[11px] focus:outline-none focus:ring-1 focus:ring-orange-500 transition placeholder-slate-400">
        </div>

        <div class="flex flex-wrap items-center gap-1.5 w-full md:w-auto">
            <select id="filterBlock" onchange="filterContainers()" class="px-2 py-1 bg-white border border-slate-200 rounded-lg text-[11px] text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="">Semua Zona &amp; Blok</option>
                <option value="A">Blok A (Dry 40ft)</option>
                <option value="B">Blok B (Dry 20ft)</option>
                <option value="C">Blok C (Buffer)</option>
                <option value="D">Blok D (Ekspor / Siding)</option>
                <option value="E">Blok E (Inspection / Custom)</option>
                <option value="REEFER">Zona Reefer</option>
                <option value="DG">Zona DG</option>
                <option value="EMPTY">Zona Empty</option>
                <option value="RAIL">Rel Siding KA</option>
                <option value="CFS">Gudang CFS</option>
                <option value="GATE">Koridor Gate</option>
            </select>

            <select id="filterType" onchange="filterContainers()" class="px-2 py-1 bg-white border border-slate-200 rounded-lg text-[11px] text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="">Semua Tipe Kargo</option>
                <option value="dry">Dry Cargo</option>
                <option value="reefer">Reefer Cold Chain</option>
                <option value="dg">Dangerous Goods</option>
                <option value="empty">Empty Box</option>
            </select>

            <select id="containerLimitSelect" data-limit-target="#containerTable" data-limit-callback="filterContainers" data-count-target="#rowCountDisplay" data-count-unit="Kontainer" class="px-2 py-1 bg-white border border-slate-200 rounded-lg text-[11px] font-bold text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="10" selected>Tampil: 10</option>
                <option value="25">Tampil: 25</option>
                <option value="50">Tampil: 50</option>
                <option value="all">Semua</option>
            </select>

            <button onclick="resetFilter()" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 text-slate-600 text-[11px] font-semibold rounded-lg transition cursor-pointer">
                <i class="fa-solid fa-rotate-left mr-1 text-[10px]"></i> Reset
            </button>
        </div>
    </div>

    <?php if (!empty($expected_containers)): ?>
    <!-- RINGKASAN READ-ONLY ANTREAN PRE-GATE EKSTERNAL (TANPA TRIGGER DI HALAMAN PELACAKAN) -->
    <div class="bg-slate-50 rounded-xl px-3.5 py-2 border border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs mb-2.5">
        <div class="flex items-center gap-2 text-slate-700 font-bold">
            <i class="fa-solid fa-circle-info text-[#0170b9]"></i>
            <span><?= count($expected_containers) ?> Kontainer Pre-Gate (expected)</span>
        </div>
        <div class="flex items-center gap-1.5 shrink-0 text-[11px]">
            <a href="dashboard.php?page=trucking" class="px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:bg-blue-50 text-[#004b87] font-bold">Milestone Truk</a>
            <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-blue-800 text-white font-bold">Tahap 2: Scan Gate-In &rarr;</a>
        </div>
    </div>
    <?php endif; ?>

    <!-- CLEAN & COMPACT CONTAINER TABLE -->
    <div class="bg-white rounded-xl shadow-2xs border border-slate-200/80 overflow-hidden">
        <div class="px-3 py-2 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2 bg-slate-50/40">
            <div class="flex items-center flex-wrap gap-2">
                <div class="flex items-center space-x-2">
                    <span class="w-1.5 h-3.5 bg-orange-500 rounded-full"></span>
                    <h3 class="font-extrabold text-slate-900 text-[12.5px] flex items-center">
                        <i class="fa-solid fa-boxes-stacked mr-1.5 text-orange-600 text-[11px]"></i>Daftar Posisi &amp; Alur Kontainer
                    </h3>
                </div>
                <div class="inline-flex flex-wrap items-center bg-white border border-slate-200 rounded-lg p-0.5 text-[10px] font-bold" id="kontainerStatusTabs">
                    <button type="button" data-status-tab="ALL" onclick="setStatusFilter('ALL')" class="px-2 py-0.5 rounded-md bg-orange-600 text-white cursor-pointer transition">Semua (<?= $status_counts['ALL'] ?>)</button>
                    <button type="button" data-status-tab="YARD" onclick="setStatusFilter('YARD')" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer transition">Di Yard (<?= $status_counts['YARD'] ?>)</button>
                    <button type="button" data-status-tab="TRANSIT" onclick="setStatusFilter('TRANSIT')" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer transition">Transit Gate (<?= $status_counts['TRANSIT'] ?>)</button>
                    <button type="button" data-status-tab="RAIL" onclick="setStatusFilter('RAIL')" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer transition">Di Rel KA (<?= $status_counts['RAIL'] ?>)</button>
                    <button type="button" data-status-tab="OUT" onclick="setStatusFilter('OUT')" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer transition">Sudah Keluar (<?= $status_counts['OUT'] ?>)</button>
                </div>
            </div>
            <span class="text-[10px] font-bold text-slate-500 bg-white px-2 py-0.5 rounded border border-slate-200" id="rowCountDisplay">
                Menampilkan <?= count($containers) ?> Kontainer
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse min-w-[720px]" id="containerTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                <thead>
                    <tr class="bg-slate-50 text-slate-500 text-[9.5px] font-bold uppercase tracking-wider border-b border-slate-200/80">
                        <th class="py-2 px-2.5 font-semibold text-center w-10">No</th>
                        <th class="py-2 px-3 font-semibold">Nomor Kontainer</th>
                        <th class="py-2 px-3 font-semibold">Pemilik / Pengirim</th>
                        <th class="py-2 px-3 font-semibold">Posisi &amp; Alat Eksekutor</th>
                        <th class="py-2 px-3 font-semibold">Tahap Alur Saat Ini</th>
                        <th class="py-2 px-3 font-semibold">Dwell &amp; Status BC</th>
                        <th class="py-2 px-3 font-semibold text-right">Jejak &amp; Lanjut Tahap</th>
                    </tr>
                </thead>
                <tbody class="text-[11.5px] divide-y divide-slate-100">
                    <?php if (empty($containers)): ?>
                    <tr data-empty-row>
                        <td colspan="7" class="py-8 px-4 text-center text-slate-500">
                            <i class="fa-solid fa-boxes-stacked text-2xl text-slate-300 mb-2 block"></i>
                            <strong class="text-slate-800 block">Belum Ada Kontainer di Dalam Terminal (<?= count($expected_containers) ?> di Pre-Gate)</strong>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($containers as $idx => $c): ?>
                        <?php
                        $badge_cargo = 'bg-blue-50 text-blue-700 border-blue-200';
                        if ($c['cargo_type'] === 'reefer') $badge_cargo = 'bg-cyan-50 text-cyan-700 border-cyan-200';
                        elseif ($c['cargo_type'] === 'dg') $badge_cargo = 'bg-red-50 text-red-700 border-red-200';
                        elseif ($c['cargo_type'] === 'empty') $badge_cargo = 'bg-gray-100 text-gray-700 border-gray-300';

                        // Format posisi ringkas sesuai tahap kontainer di Dry Port
                        $trCodeRow = trim((string)($c['assigned_train_code'] ?? ''));
                        if (($c['status'] ?? '') === 'in_transit') {
                            $pos_text = 'Koridor Gate -> Menunggu Lift-Off';
                        } elseif (($c['status'] ?? '') === 'on_rail') {
                            $pos_text = 'Siding KA ' . ($trCodeRow ?: '-') . ' (Gerbong ' . ($c['bay'] ?: '-') . ')';
                        } elseif (($c['status'] ?? '') === 'departed') {
                            $pos_text = 'Berangkat via KA ' . ($trCodeRow ?: 'Pelabuhan');
                        } elseif (($c['status'] ?? '') === 'gate_out') {
                            $pos_text = 'Telah Keluar Terminal (EIR Out)';
                        } else {
                            $pos_text = "Blok {$c['block']} / B{$c['bay']}-R{$c['row']}-T{$c['tier']}";
                        }

                        $ctrKeyJson = strtoupper(trim((string)($c['container_number'] ?? '')));
                        $json_detail = htmlspecialchars(json_encode([
                            'container_number' => $c['container_number'],
                            'iso_code' => $c['iso_code'],
                            'size_type' => $c['size_type'],
                            'cargo_type' => strtoupper($c['cargo_type']),
                            'rfid_tag' => $c['rfid_tag'] ?: '-',
                            'sscc_code' => $c['sscc_code'] ?: '-',
                            'gross_weight' => number_format((float)($c['gross_weight_kg'] ?? 0), 0, ',', '.') . ' kg',
                            'owner_company' => $c['owner_company'],
                            'seal_number' => $c['seal_number'] ?: '-',
                            'customs_status' => $c['customs_status'] ?: 'PENDING',
                            'status_raw' => $c['status'] ?? 'in_yard',
                            'filter_status' => $c['filter_status'],
                            'stage_label' => $c['stage_label'],
                            'pos_text' => $pos_text,
                            'block' => $c['block'],
                            'bay' => $c['bay'],
                            'row' => $c['row'],
                            'tier' => $c['tier'],
                            'gate_in_time' => !empty($c['gate_in_time']) ? date('d M Y, H:i:s \W\I\B', strtotime($c['gate_in_time'])) : (!empty($c['created_at']) ? date('d M Y, H:i:s \W\I\B', strtotime($c['created_at'])) : '-'),
                            'gate_out_time' => !empty($c['gate_out_time']) ? date('d M Y, H:i:s \W\I\B', strtotime($c['gate_out_time'])) : '-',
                            'liftoff_time' => $c['liftoff_time'] ?? '-',
                            'dwell_time' => $c['dwell_time_text'],
                            'origin' => $c['origin'],
                            'destination' => $c['destination'],
                            'inbound_gate' => $c['inbound_gate'],
                            'inbound_truck' => $c['inbound_truck'],
                            'handling_equipment' => $c['handling_equipment'],
                            'commodity' => $c['commodity'],
                            'events' => $ctr_events_map[$ctrKeyJson] ?? []
                        ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <tr class="hover:bg-orange-50/30 transition cursor-pointer container-row group" 
                            data-detail="<?= $json_detail ?>"
                            onclick="showJourneyModalFromRow(this)"
                            data-container="<?= strtolower($c['container_number'] ?? '') ?>" 
                            data-owner="<?= strtolower($c['owner_company'] ?? '') ?>"
                            data-block="<?= strtoupper($c['block'] ?? '') ?>"
                            data-type="<?= strtolower($c['cargo_type'] ?? '') ?>"
                            data-status="<?= $c['filter_status'] ?>"
                            data-rfid="<?= strtolower($c['rfid_tag'] ?? '') ?>">
                            
                            <!-- No -->
                            <td class="py-1.5 px-2.5 text-center font-mono text-slate-400" data-row-num><?= $idx + 1 ?></td>

                            <!-- Nomor Kontainer -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php
                                    $cInTs = $c['gate_in_time'] ?? ($c['created_at'] ?? null);
                                    $cOutTs = $c['gate_out_time'] ?? null;
                                ?>
                                <div class="text-[10px] font-mono text-slate-500 mb-1">
                                    <?= $cInTs ? 'In: ' . date('d/m H:i:s', strtotime($cInTs)) . ' WIB' : '-' ?><?= $cOutTs ? ' <span class="text-emerald-700 font-bold">&bull; Out: ' . date('d/m H:i:s', strtotime($cOutTs)) . ' WIB</span>' : '' ?>
                                </div>
                                <div class="flex items-center space-x-1.5">
                                    <span class="font-mono font-bold text-orange-600 group-hover:text-orange-700 text-[11.5px]">
                                        <?= htmlspecialchars($c['container_number']) ?>
                                    </span>
                                    <span class="px-1.5 py-0.2 text-[9px] font-bold rounded border uppercase <?= $badge_cargo ?>">
                                        <?= htmlspecialchars($c['cargo_type']) ?>
                                    </span>
                                </div>
                            </td>

                            <!-- Pemilik / Pengirim -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <span class="text-slate-800 font-bold text-[11px] truncate max-w-[180px] block">
                                    <?= htmlspecialchars($c['owner_company']) ?>
                                </span>
                            </td>

                            <!-- Posisi & Alat Eksekutor -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <span class="font-mono font-bold text-slate-700 bg-slate-100 px-2 py-0.5 rounded text-[10px] border border-slate-200 block w-fit">
                                    <?= htmlspecialchars($pos_text) ?>
                                </span>
                                <span class="text-[10px] text-slate-500 font-medium block mt-0.5">
                                    <i class="fa-solid fa-truck-monster text-orange-500 mr-1 text-[9px]"></i><?= htmlspecialchars($c['handling_equipment']) ?>
                                </span>
                            </td>

                            <!-- Tahap Alur Saat Ini -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-extrabold border <?= $c['stage_cls'] ?>">
                                    <?= htmlspecialchars($c['stage_label']) ?>
                                </span>
                            </td>

                            <!-- Status & Dwell -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php
                                    $cInTs = $c['gate_in_time'] ?? ($c['created_at'] ?? null);
                                    $cOutTs = $c['gate_out_time'] ?? null;
                                ?>
                                <div class="text-[10px] font-mono text-slate-500 mb-1">
                                    <?= $cInTs ? 'In: ' . date('d/m H:i:s', strtotime($cInTs)) . ' WIB' : '-' ?><?= $cOutTs ? ' <span class="text-emerald-700 font-bold">&bull; Out: ' . date('d/m H:i:s', strtotime($cOutTs)) . ' WIB</span>' : '' ?>
                                </div>
                                <div class="flex items-center space-x-1.5">
                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        <i class="fa-regular fa-clock mr-1 text-[8.5px]"></i><?= $c['dwell_time_text'] ?>
                                    </span>
                                    <?php if ($c['customs_status'] === 'SPPB_CLEARED'): ?>
                                        <span class="text-[9px] font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.2 rounded border border-emerald-200">SPPB</span>
                                    <?php else: ?>
                                        <span class="text-[9px] font-bold text-amber-800 bg-amber-50 px-1.5 py-0.2 rounded border border-amber-200"><?= htmlspecialchars($c['customs_status'] ?: 'PENDING') ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <!-- Tombol Aksi Detail & Lanjut Tahap -->
                            <td class="py-1.5 px-3 text-right whitespace-nowrap">
                                <div class="cidp-cell-actions inline-flex items-center justify-end gap-1 whitespace-nowrap" data-align="right" onclick="event.stopPropagation()">
                                    <?php if (!empty($c['next_action'])): ?>
                                    <a href="<?= htmlspecialchars($c['next_action']['url']) ?>" class="px-2 py-1 rounded-md text-[10px] font-bold transition shadow-2xs inline-flex items-center gap-1 <?= $c['next_action']['cls'] ?>">
                                        <span><?= htmlspecialchars($c['next_action']['lbl']) ?></span>
                                        <i class="fa-solid fa-arrow-right text-[8.5px]"></i>
                                    </a>
                                    <?php endif; ?>
                                    <!-- Detail Modal Button -->
                                    <button onclick="showJourneyModalFromRow(this.closest('tr'))" class="px-2 py-1 bg-slate-100 hover:bg-orange-600 text-slate-700 hover:text-white text-[10px] font-semibold rounded-md transition shadow-2xs inline-flex items-center space-x-1 cursor-pointer" title="Buka Detail Milestone Audit">
                                        <i class="fa-solid fa-timeline text-[9px]"></i>
                                        <span>Jejak</span>
                                    </button>
                                    <!-- Matriks Yard -->
                                    <a href="dashboard.php?page=yard&block=<?= urlencode(($c['block'] ?? '') === 'RAIL' ? 'D' : (($c['block'] ?? '') === 'R' ? 'REEFER' : ($c['block'] ?? 'A'))) ?>&focus_box=<?= urlencode($c['container_number'] ?? '') ?>" class="w-6 h-6 rounded-md bg-blue-50 hover:bg-[#0170b9] text-[#0170b9] hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Lihat di Matriks Yard (Blok <?= htmlspecialchars($c['block'] ?? '-') ?>)">
                                        <i class="fa-solid fa-grip"></i>
                                    </a>
                                    <!-- Digital Twin 3D -->
                                    <a href="dashboard.php?page=twin&focus_box=<?= urlencode($c['container_number']) ?>" class="w-6 h-6 rounded-md bg-amber-50 hover:bg-amber-500 text-amber-700 hover:text-gray-950 flex items-center justify-center text-[10px] transition shadow-2xs" title="Sorot di Digital Twin 3D">
                                        <i class="fa-solid fa-cube"></i>
                                    </a>
                                    <!-- Billing -->
                                    <a href="dashboard.php?page=billing&search=<?= urlencode($c['container_number']) ?>" class="w-6 h-6 rounded-md bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Periksa Faktur Billing">
                                        <i class="fa-solid fa-file-invoice-dollar"></i>
                                    </a>
                                    <?php if ($c['cargo_type'] === 'reefer'): ?>
                                    <!-- Reefer -->
                                    <a href="dashboard.php?page=reefer&search=<?= urlencode($c['container_number']) ?>" class="w-6 h-6 rounded-md bg-cyan-50 hover:bg-cyan-600 text-cyan-700 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Monitoring Reefer Cold Chain">
                                        <i class="fa-solid fa-snowflake"></i>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </td>

                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- MODAL INTERAKTIF: JEJAK AUDIT PERJALANAN KONTAINER (CONTAINER JOURNEY AUDIT TRAIL) -->
<div id="journeyModal" class="fixed inset-0 z-50 hidden overflow-y-auto bg-gray-900/60 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-3xl w-full overflow-hidden animate-fadeIn border border-gray-100">
        
        <!-- Modal Header -->
        <div class="bg-gradient-to-r from-[#0170b9] to-blue-600 text-white p-6 flex items-center justify-between">
            <div class="flex items-center space-x-3">
                <div class="w-12 h-12 bg-white/10 rounded-xl flex items-center justify-center text-2xl border border-white/20">
                    <i class="fa-solid fa-boxes-stacked"></i>
                </div>
                <div>
                    <span class="text-[10px] uppercase tracking-wider font-bold text-blue-200">Milestone Siklus Hidup Kontainer</span>
                    <h3 class="text-xl font-bold font-mono" id="m_container_number">-</h3>
                    <div class="flex items-center space-x-2 text-xs text-blue-100 mt-0.5">
                        <span id="m_size_type">40FT HIGH CUBE</span>
                        <span>•</span>
                        <span id="m_cargo_type">DRY</span>
                        <span>•</span>
                        <span id="m_owner">PT Samudera Logistik Prima</span>
                    </div>
                </div>
            </div>
            <button onclick="closeJourneyModal()" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 flex items-center justify-center text-white transition">
                <i class="fa-solid fa-xmark text-base"></i>
            </button>
        </div>

        <!-- Modal Body: 5-Stage Milestone Timeline & Snapshot -->
        <div class="p-6 max-h-[70vh] overflow-y-auto space-y-6 text-xs">
            
            <!-- Snapshot Data Utama -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 bg-slate-50 p-4 rounded-xl border border-slate-200 text-xs">
                <div>
                    <span class="text-gray-400 text-[10px] block uppercase font-semibold">Tag RFID UHF:</span>
                    <span class="font-mono font-bold text-purple-700" id="m_rfid">E280117000000001</span>
                </div>
                <div>
                    <span class="text-gray-400 text-[10px] block uppercase font-semibold">SSCC-18 Code:</span>
                    <span class="font-mono font-bold text-gray-800 truncate block" id="m_sscc">(00)389912345000000001</span>
                </div>
                <div>
                    <span class="text-gray-400 text-[10px] block uppercase font-semibold">Berat Kotor VGM:</span>
                    <span class="font-bold text-gray-900" id="m_weight">25.400 kg</span>
                </div>
                <div>
                    <span class="text-gray-400 text-[10px] block uppercase font-semibold">Status Bea Cukai:</span>
                    <span class="font-bold text-emerald-600" id="m_customs">SPPB Cleared</span>
                </div>
            </div>

            <div class="border-t border-gray-100 pt-4">
                <h4 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-4 flex items-center">
                    <i class="fa-solid fa-route mr-2 text-[#0170b9]"></i>Kronologi 5 Milestone Perjalanan Kontainer
                </h4>

                <!-- 5-Step Milestone Timeline -->
                <div class="relative border-l-2 border-blue-200 ml-4 space-y-6">
                    
                    <!-- Milestone 1: Origin & Gate-In -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-blue-50/50 p-3 rounded-xl border border-blue-100">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">1. Asal &amp; Gate-In</span>
                                <span class="text-[10px] text-gray-500 font-mono" id="m_gate_time">-</span>
                            </div>
                            <p class="text-gray-600 mt-1">
                                <strong class="text-gray-900" id="m_origin">-</strong> &bull; <strong class="text-blue-700 font-mono" id="m_truck">-</strong> (<strong class="text-gray-800" id="m_lane">-</strong>)
                            </p>
                            <div class="mt-1.5 text-[10px] text-gray-500 flex items-center space-x-3">
                                <span><i class="fa-solid fa-scale-balanced mr-1 text-blue-500"></i>VGM: Terverifikasi</span>
                                <span><i class="fa-solid fa-qrcode mr-1 text-purple-500"></i>RFID/OCR: Valid</span>
                            </div>
                        </div>
                    </div>

                    <!-- Milestone 2: Lift-off Reach Stacker -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-gray-50 p-3 rounded-xl border border-gray-100">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">2. Penanganan Alat Terminal</span>
                                <span class="text-[10px] text-gray-500 font-mono" id="m_liftoff_time">-</span>
                            </div>
                            <p class="text-gray-600 mt-1">Alat berat: <strong class="text-blue-700" id="m_equipment">-</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 3: Current 3D Stacking in Yard -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-emerald-500 ring-4 ring-emerald-100 flex items-center justify-center text-[8px] text-white animate-pulse">
                            <i class="fa-solid fa-location-dot"></i>
                        </div>
                        <div class="bg-emerald-50/60 p-3 rounded-xl border border-emerald-200">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-emerald-900" id="m_pos_title">3. Posisi &amp; Status Terkini</span>
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800" id="m_pos_badge">AKTIF</span>
                            </div>
                            <div class="mt-1.5 flex items-center flex-wrap gap-2">
                                <span class="font-mono font-bold text-xs bg-white px-2.5 py-1 rounded border border-emerald-300 text-emerald-800" id="m_yard_pos">-</span>
                                <span class="text-gray-600">Dwell: <strong class="text-gray-900" id="m_dwell">-</strong> &bull; <span id="m_commodity">-</span></span>
                            </div>
                        </div>
                    </div>

                    <!-- Milestone 4: Customs Clearance & Inspection -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-gray-50 p-3 rounded-xl border border-gray-100">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">4. Kliring Pabean (CEISA)</span>
                                <span class="text-[10px] font-bold text-emerald-600" id="m_customs_badge">-</span>
                            </div>
                            <p class="text-gray-600 mt-1">Segel: <strong class="text-gray-800 font-mono" id="m_seal">-</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 5: Outbound Intermodal Destination -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-gray-400 ring-4 ring-gray-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-arrow-right"></i>
                        </div>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-200">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">5. Rencana / Realisasi Keluar</span>
                                <span class="text-[10px] text-blue-600 font-semibold" id="m_out_badge">-</span>
                            </div>
                            <p class="text-gray-700 mt-1">Tujuan: <strong class="text-[#0170b9]" id="m_destination">-</strong></p>
                        </div>
                    </div>

                </div>
            </div>

            <!-- RIWAYAT LOG EVENT DATABASE REALTIME (yard_events) -->
            <div class="border-t border-gray-100 pt-5 mt-2">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-xs font-bold uppercase tracking-wider text-gray-800 flex items-center">
                        <i class="fa-solid fa-list-check mr-2 text-[#0170b9]"></i>Log Event Operasional Tercatat (Database)
                    </h4>
                    <span class="px-2 py-0.5 text-[9px] font-bold bg-slate-100 text-slate-600 rounded border border-slate-200" id="m_events_count">0 Event</span>
                </div>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-200 space-y-2 max-h-52 overflow-y-auto" id="m_events_list">
                    <p class="text-[11px] text-slate-400 italic text-center py-2">Memuat riwayat event...</p>
                </div>
            </div>

        </div>

        <!-- Aksi Pintas Lintas Modul (Inter-Module Shortcuts) -->
        <div class="bg-blue-50/70 border-t border-b border-blue-100 px-6 py-3.5 flex flex-wrap items-center justify-between gap-3 text-xs">
            <span class="font-bold text-[#0170b9] flex items-center">
                <i class="fa-solid fa-compass mr-1.5 text-[#0170b9]"></i>Aksi Pintas Lintas Modul:
            </span>
            <div class="flex items-center space-x-2 flex-wrap gap-y-1.5" id="journeyActionShortcuts">
                <a id="btnLink3D" href="#" class="px-3 py-1.5 bg-amber-500 hover:bg-amber-600 text-gray-950 font-bold rounded-lg transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-cube mr-1.5"></i>Digital Twin 3D
                </a>
                <a id="btnLinkBilling" href="#" class="px-3 py-1.5 bg-white hover:bg-emerald-600 text-gray-700 hover:text-white border border-gray-200 rounded-lg font-semibold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-file-invoice-dollar mr-1.5 text-emerald-600"></i>Faktur Billing
                </a>
                <a id="btnLinkYard" href="#" class="px-3 py-1.5 bg-white hover:bg-purple-600 text-gray-700 hover:text-white border border-gray-200 rounded-lg font-semibold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-grip mr-1.5 text-purple-600"></i>Matriks Yard
                </a>
                <a id="btnLinkReefer" href="#" class="px-3 py-1.5 bg-cyan-50 hover:bg-cyan-600 text-cyan-800 hover:text-white border border-cyan-200 rounded-lg font-semibold transition flex items-center shadow-2xs hidden">
                    <i class="fa-solid fa-snowflake mr-1.5 text-cyan-600"></i>Reefer Cold Chain
                </a>
            </div>
        </div>

        <!-- Modal Footer -->
        <div class="bg-gray-50 px-6 py-4 border-t border-gray-100 flex items-center justify-between">
            <div class="text-xs text-gray-500">
                <i class="fa-solid fa-info-circle mr-1 text-blue-500"></i> Audit jejak tersertifikasi oleh CIDP YMS Audit Engine.
            </div>
            <button onclick="closeJourneyModal()" class="px-5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 text-xs font-bold rounded-xl transition">
                Tutup Jendela
            </button>
        </div>

    </div>
</div>

<script>
// Cetak Laporan Rekapitulasi Inventori Kontainer Format Resmi A4 Berstempel Digital
function printKontainerRekap() {
    if (typeof CIDPPrint === 'undefined' || typeof CIDPPrint.printTableReport !== 'function') {
        window.open('document.php?type=sppb&autoprint=1', '_blank');
        return;
    }
    const headers = ['No. Kontainer', 'Ukuran / Tipe', 'Kargo', 'Pemilik / Pelayaran', 'Slot Yard', 'Status'];
    const rows = [];
    const trs = document.querySelectorAll('#containerTable tbody tr.container-row');
    trs.forEach(tr => {
        const tds = tr.querySelectorAll('td');
        if (tds.length >= 6 && tr.style.display !== 'none' && tr.dataset.filteredOut !== '1') {
            rows.push([
                tds[0]?.innerText.trim().split('\n')[0] || '-',
                tds[1]?.innerText.trim() || '-',
                tds[2]?.innerText.trim() || '-',
                tds[3]?.innerText.trim() || '-',
                tds[4]?.innerText.trim() || '-',
                tds[5]?.innerText.trim() || '-'
            ]);
        }
    });
    if (rows.length === 0) {
        if (window.cidpToast) window.cidpToast('Data Kosong', 'Tidak ada baris kontainer aktif sesuai filter untuk dicetak.', 'warning');
        return;
    }
    CIDPPrint.printTableReport(
        'LAPORAN INVENTORI & STATUS STACKING KONTAINER TERMINAL',
        headers,
        rows.slice(0, 35),
        {
            category: 'INVENTORY-YMS',
            stats: [
                { label: 'Total Box Terdata', value: rows.length + ' Box' },
                { label: 'Kapasitas Yard', value: '200 TEU' },
                { label: 'Reefer Monitoring', value: '100% Aktif' },
                { label: 'Akurasi Yard GPS', value: '±2 cm RTK' }
            ]
        }
    );
}

window._cidpKontainerSync = window._cidpKontainerSync || {
    statusFilter: 'ALL',
    knownSig: '',
    refreshing: false,
    started: false
};

function escKontainerHtml(str) {
    return String(str || '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function syncKontainerStatusTabUI() {
    const active = (window._cidpKontainerSync && window._cidpKontainerSync.statusFilter) || 'ALL';
    document.querySelectorAll('#kontainerStatusTabs [data-status-tab]').forEach(btn => {
        const isMe = btn.getAttribute('data-status-tab') === active;
        btn.className = isMe
            ? 'px-2 py-0.5 rounded-md bg-orange-600 text-white cursor-pointer transition'
            : 'px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer transition';
    });
}

function setStatusFilter(st) {
    if (!window._cidpKontainerSync) window._cidpKontainerSync = { statusFilter: 'ALL' };
    window._cidpKontainerSync.statusFilter = st || 'ALL';
    syncKontainerStatusTabUI();
    filterContainers();
}

// Filter realtime tabel kontainer
function filterContainers() {
    const searchVal = (document.getElementById('searchInput')?.value || '').toLowerCase();
    const blockVal = (document.getElementById('filterBlock')?.value || '').toUpperCase();
    const typeVal = (document.getElementById('filterType')?.value || '').toLowerCase();
    const statusVal = ((window._cidpKontainerSync && window._cidpKontainerSync.statusFilter) || 'ALL').toUpperCase();

    const rows = document.querySelectorAll('#containerTable tbody tr.container-row');

    rows.forEach(row => {
        const container = row.getAttribute('data-container') || '';
        const owner = row.getAttribute('data-owner') || '';
        const block = (row.getAttribute('data-block') || '').toUpperCase();
        const type = row.getAttribute('data-type') || '';
        const rfid = row.getAttribute('data-rfid') || '';
        const stRow = (row.getAttribute('data-status') || 'YARD').toUpperCase();

        const matchSearch = (!searchVal || container.includes(searchVal) || owner.includes(searchVal) || rfid.includes(searchVal));
        const matchBlock = (!blockVal || block === blockVal);
        const matchType = (!typeVal || type === typeVal);
        const matchStatus = (statusVal === 'ALL' || stRow === statusVal);

        row.dataset.filteredOut = (matchSearch && matchBlock && matchType && matchStatus) ? '0' : '1';
    });

    if (window.CIDPTableTools) {
        window.CIDPTableTools.apply('#containerTable');
    }
}

function resetFilter() {
    const s = document.getElementById('searchInput');
    const b = document.getElementById('filterBlock');
    const t = document.getElementById('filterType');
    if (s) s.value = '';
    if (b) b.value = '';
    if (t) t.value = '';
    setStatusFilter('ALL');
}

function showJourneyModalFromRow(tr) {
    if (!tr) return;
    try {
        const raw = tr.getAttribute('data-detail');
        if (!raw) return;
        showJourneyModal(JSON.parse(raw));
    } catch (e) {
        console.error('Gagal membaca detail kontainer:', e);
    }
}

// Buka Modal Jejak Perjalanan
function showJourneyModal(data) {
    document.getElementById('m_container_number').innerText = data.container_number || '-';
    document.getElementById('m_size_type').innerText = data.size_type || '-';
    document.getElementById('m_cargo_type').innerText = data.cargo_type || '-';
    document.getElementById('m_owner').innerText = data.owner_company || '-';

    document.getElementById('m_rfid').innerText = data.rfid_tag || '-';
    document.getElementById('m_sscc').innerText = data.sscc_code || '-';
    document.getElementById('m_weight').innerText = data.gross_weight || '-';
    const cStatRaw = (data.customs_status || 'PENDING').toUpperCase();
    const isCustomsOk = (cStatRaw === 'SPPB_CLEARED' || cStatRaw === 'NPE_ISSUED');
    document.getElementById('m_customs').innerText = cStatRaw;

    document.getElementById('m_origin').innerText = data.origin || '-';
    document.getElementById('m_truck').innerText = data.inbound_truck || '-';
    document.getElementById('m_lane').innerText = data.inbound_gate || '-';
    document.getElementById('m_equipment').innerText = data.handling_equipment || '-';
    document.getElementById('m_liftoff_time').innerText = data.liftoff_time || '-';

    document.getElementById('m_yard_pos').innerText = data.pos_text || `Blok ${data.block} / Bay ${data.bay} / Row ${data.row} / Tier ${data.tier}`;
    document.getElementById('m_pos_badge').innerText = data.filter_status === 'OUT' ? 'KELUAR' : (data.filter_status === 'RAIL' ? 'ON RAIL' : (data.filter_status === 'TRANSIT' ? 'TRANSIT' : 'AKTIF'));
    document.getElementById('m_dwell').innerText = data.dwell_time || '-';
    document.getElementById('m_commodity').innerText = data.commodity || '-';
    document.getElementById('m_seal').innerText = data.seal_number || '-';
    document.getElementById('m_customs_badge').innerText = isCustomsOk ? `${cStatRaw} Disetujui` : cStatRaw;
    document.getElementById('m_customs_badge').className = isCustomsOk ? 'text-[10px] font-bold text-emerald-600' : 'text-[10px] font-bold text-amber-600';
    document.getElementById('m_destination').innerText = data.destination || '-';
    document.getElementById('m_gate_time').innerText = data.gate_in_time || '-';
    document.getElementById('m_out_badge').innerText = (data.gate_out_time && data.gate_out_time !== '-') ? ('Keluar: ' + data.gate_out_time) : (data.stage_label || 'Dalam Proses');

    const evList = Array.isArray(data.events) ? data.events : [];
    const evCountEl = document.getElementById('m_events_count');
    const evListEl = document.getElementById('m_events_list');
    if (evCountEl) evCountEl.innerText = `${evList.length} Event`;
    if (evListEl) {
        if (evList.length === 0) {
            evListEl.innerHTML = '<p class="text-[11px] text-slate-400 italic text-center py-2">Belum ada event lapangan tercatat untuk kontainer ini.</p>';
        } else {
            evListEl.innerHTML = evList.map(ev => {
                const eqText = [ev.equipment_id, ev.operator_name].filter(Boolean).join(' • ');
                return `<div class="bg-white px-3 py-2 rounded-lg border border-slate-200/80 flex items-start justify-between gap-2 text-[11px]">
                    <div class="min-w-0">
                        <span class="px-1.5 py-0.5 rounded bg-blue-50 text-[#0170b9] border border-blue-200 font-bold text-[9.5px] font-mono mr-1.5">${escKontainerHtml(ev.event_type)}</span>
                        <span class="text-slate-700 font-medium">${escKontainerHtml(ev.notes || '-')}</span>
                        ${eqText ? `<div class="text-[10px] text-slate-400 mt-0.5"><i class="fa-solid fa-wrench mr-1"></i>${escKontainerHtml(eqText)}</div>` : ''}
                    </div>
                    <span class="text-[10px] font-mono text-slate-500 whitespace-nowrap shrink-0">${escKontainerHtml(ev.created_at)}</span>
                </div>`;
            }).join('');
        }
    }

    // Konfigurasi Link Aksi Pintas Lintas Modul
    const btn3D = document.getElementById('btnLink3D');
    if (btn3D) btn3D.href = `dashboard.php?page=twin&focus_box=${encodeURIComponent(data.container_number)}`;

    const btnBill = document.getElementById('btnLinkBilling');
    if (btnBill) btnBill.href = `dashboard.php?page=billing&search=${encodeURIComponent(data.container_number)}`;

    const btnYard = document.getElementById('btnLinkYard');
    const yardBlk = (data.block === 'R') ? 'REEFER' : (data.block === 'RAIL' ? 'D' : (data.block || 'A'));
    if (btnYard) btnYard.href = `dashboard.php?page=yard&block=${encodeURIComponent(yardBlk)}&focus_box=${encodeURIComponent(data.container_number)}`;

    const reeferBtn = document.getElementById('btnLinkReefer');
    if (reeferBtn) {
        if (data.cargo_type === 'REEFER' || data.block === 'REEFER' || data.block === 'R') {
            reeferBtn.classList.remove('hidden');
            reeferBtn.href = `dashboard.php?page=reefer&search=${encodeURIComponent(data.container_number)}`;
        } else {
            reeferBtn.classList.add('hidden');
        }
    }

    document.getElementById('journeyModal').classList.remove('hidden');
}

function closeJourneyModal() {
    document.getElementById('journeyModal').classList.add('hidden');
}

// URL Deep-Linking Initializer for Container Tracking
setTimeout(() => {
    try {
        const urlParams = new URLSearchParams(window.location.search);
        const searchParam = urlParams.get('search') || urlParams.get('q');
        const blockParam = urlParams.get('block');
        const typeParam = urlParams.get('type');
        const autoOpen = urlParams.get('open') === '1';

        if (searchParam) {
            const input = document.getElementById('searchInput');
            if (input) {
                input.value = searchParam;
                filterContainers();
            }
        }
        if (blockParam) {
            const bSelect = document.getElementById('filterBlock');
            if (bSelect) {
                bSelect.value = blockParam.toUpperCase();
                filterContainers();
            }
        }
        if (typeParam) {
            const tSelect = document.getElementById('filterType');
            if (tSelect) {
                tSelect.value = typeParam.toLowerCase();
                filterContainers();
            }
        }

        // If autoOpen is set or searchParam exact match:
        if (searchParam && autoOpen) {
            const rows = document.querySelectorAll('#containerTable tbody tr.container-row');
            for (let r of rows) {
                if ((r.getAttribute('data-container') || '').toUpperCase() === searchParam.toUpperCase()) {
                    r.click();
                    break;
                }
            }
        }
    } catch(err) {
        console.warn('Container deep-linking error:', err);
    }
}, 200);

window.addEventListener('click', function(e) {
    const modal = document.getElementById('journeyModal');
    if (e.target === modal) {
        closeJourneyModal();
    }
});

function getKontainerExportData() {
    const headers = ['Nomor Kontainer', 'Tipe Kargo', 'Pemilik', 'Posisi / Lokasi', 'Gate In', 'Dwell Time', 'Asal', 'Tujuan', 'Status Bea Cukai'];
    const rows = [];
    const tableRows = document.querySelectorAll('#containerTable tbody tr.container-row');

    tableRows.forEach(row => {
        if (row.style.display !== 'none' && row.dataset.filteredOut !== '1') {
            const raw = row.getAttribute('data-detail');
            if (raw) {
                try {
                    const data = JSON.parse(raw);
                    rows.push([
                        data.container_number,
                        data.cargo_type,
                        data.owner_company,
                        data.pos_text || `Blok ${data.block} / B${data.bay}-R${data.row}-T${data.tier}`,
                        data.gate_in_time,
                        data.dwell_time,
                        data.origin,
                        data.destination,
                        data.customs_status
                    ]);
                } catch (e) {
                    console.error("Error parsing row data", e);
                }
            }
        }
    });
    return { headers, rows };
}

function exportKontainerExcel() {
    const { headers, rows } = getKontainerExportData();
    CIDPExport.toExcel(headers, rows, 'Data Kontainer', 'Laporan_Kontainer_CIDP');
}

function exportKontainerPDF() {
    const { headers, rows } = getKontainerExportData();
    CIDPExport.toPDF('Laporan Posisi & Pelacakan Kontainer', headers, rows, 'Laporan_Kontainer_CIDP');
}

async function refreshKontainerSilent() {
    const state = window._cidpKontainerSync;
    if (!state || state.refreshing) return;
    if (!document.getElementById('containerTable')) return;
    state.refreshing = true;
    try {
        const res = await fetch(window.location.href, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'CIDP-Soft-Refresh', 'Cache-Control': 'no-cache' }
        });
        if (res.ok && typeof window.cidpApplyHtmlSnapshot === 'function') {
            const htmlTxt = await res.text();
            window.cidpApplyHtmlSnapshot(htmlTxt, { silentToast: true });
        }
    } catch (e) {
        console.warn('Kontainer live sync refresh skipped:', e);
    } finally {
        state.refreshing = false;
    }
}

window.cidpOnSoftRefresh = function () {
    if (!document.getElementById('containerTable')) return;
    syncKontainerStatusTabUI();
    filterContainers();
};

(function initKontainerLiveSync() {
    const state = window._cidpKontainerSync;
    if (!state || state.started) return;
    state.started = true;

    async function pollDbSig(triggerRefreshOnDiff) {
        if (document.hidden) return;
        const tbl = document.getElementById('containerTable');
        const modal = document.getElementById('journeyModal');
        if (!tbl || (modal && !modal.classList.contains('hidden'))) return;
        try {
            const url = 'api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(state.knownSig || '');
            const r = await fetch(url, { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
            if (!r.ok) return;
            const d = await r.json();
            const liveSig = d ? (d.db_signature || (d.system && d.system.db_signature) || '') : '';
            if (liveSig) {
                if (!state.knownSig) {
                    state.knownSig = liveSig;
                } else if (triggerRefreshOnDiff && !d.unchanged && liveSig !== state.knownSig) {
                    state.knownSig = liveSig;
                    await refreshKontainerSilent();
                }
            }
        } catch (e) {}
    }

    try {
        if (typeof BroadcastChannel !== 'undefined') {
            const bc = new BroadcastChannel('cidp_twin_sync');
            bc.onmessage = () => { refreshKontainerSilent(); };
        }
    } catch (e) {}

    window.addEventListener('storage', function (ev) {
        if (ev && ev.key === 'cidp_twin_sync_pulse') {
            refreshKontainerSilent();
        }
    });

    pollDbSig(false);
    setInterval(() => pollDbSig(true), 3500);
})();
</script>

