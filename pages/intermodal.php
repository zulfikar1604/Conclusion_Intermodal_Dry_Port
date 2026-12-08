<?php
// =============================================================================
// MODUL: INTERMODAL RAIL SIDING & INTEGRASI MODA LOGISTIK KERETA API
// File: pages/intermodal.php
// CIDP Yard Management System — PT Multi Terminal Indonesia / ITL Trisakti
// PIC : Juan Gamaliel & Afriansayah Ayubi (Data Integration & Software ERP Specialist)
// Standar: Frauscher Axle Counter RSR180 + UN/EDIFACT BAPLIE D.95B Standard SMDG
// =============================================================================
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
if (isset($pdo) && $pdo instanceof PDO) { ensure_integration_schema($pdo); }

$rail_alert = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['rail_action']) && isset($pdo)) {
    $r_act = $_POST['rail_action'];
    $ctr_num = strtoupper(trim($_POST['container_number'] ?? ''));
    $train_c = trim($_POST['train_code'] ?? 'KA 2519');
    $findTrainStmt = $pdo->prepare("SELECT id, train_code FROM trains WHERE train_code = ? OR train_code LIKE CONCAT(?, ' %') ORDER BY id ASC LIMIT 1");
    if ($r_act === 'manual_load_wagon' && $ctr_num !== '') {
        try {
            cidp_assert_no_unresolved_errors($pdo, $ctr_num, 'MUAT GERBONG KA', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $isOutboundTrain = (stripos($train_c, '2519') !== false || stripos($train_c, 'Outbound') !== false);
            $pdo->prepare("UPDATE containers SET status = 'on_rail', block = 'RAIL', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', departure_mode = CASE WHEN ? = 1 THEN 'RAIL' ELSE departure_mode END, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                ->execute([$isOutboundTrain ? 1 : 0, $ctr_num]);
            $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED' WHERE container_number = ?")->execute([$ctr_num]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_RAIL' AND status <> 'COMPLETED'")
                ->execute([$railRule['equipment_id'], $railRule['operator_name'], $ctr_num]);
            $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, last_block = 'RAIL', gps_x = 600.0, gps_y = 615.0, last_updated = NOW() WHERE equipment_id = 'RTG-01'")
                ->execute([$railRule['operator_name']]);
            $findTrainStmt->execute([$train_c, $train_c]);
            $matchedTrain = $findTrainStmt->fetch(PDO::FETCH_ASSOC);
            if ($matchedTrain) {
                $train_c = $matchedTrain['train_code'];
                $pdo->prepare("UPDATE trains SET status = 'loading' WHERE id = ?")->execute([$matchedTrain['id']]);
            } else {
                $pdo->prepare("INSERT INTO trains (train_code, origin, destination, total_wagons, loaded_wagons, status, arrival_time, departure_time) VALUES (?, 'CIDP Cikarang Hub', 'Pelabuhan Tanjung Priok (Pasoso)', 30, 1, 'loading', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR))")->execute([$train_c]);
            }
            $invRail = cidp_accrue_smart_invoice($pdo, $ctr_num, [
                'category'     => 'RAIL_LOADING',
                'service_type' => "Intermodal Rail Loading ({$train_c})",
                'column'       => 'lolo_amount',
                'amount'       => 850000.0,
            ]);
            $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, container_number, to_block, operator_name, billable_amount, notes, created_at) VALUES ('RAIL_LOADING', 'RTG-01', ?, 'RAIL', ?, 850000, ?, NOW())")->execute([$ctr_num, $railRule['operator_name'], "Pemuatan kontainer $ctr_num ke gerbong datar $train_c (RTG-01 & Truk Internal CDP-TT-01) • Faktur $invRail."]);
            cidp_sync_train_loads($pdo);
            cidp_invalidate_live_twin_cache();
            $rail_alert = ['type' => 'success', 'title' => "Muat Kontainer ke Gerbong KA Berhasil ($train_c)", 'msg' => "Kontainer <strong>$ctr_num</strong> telah dimuat oleh <strong>RTG-01 ({$railRule['operator_name']})</strong> ke rangkaian <strong>$train_c</strong> berstatus <strong>on_rail</strong>. Tagihan Rail Loading Rp 850.000 (+PPN 11%) otomatis terbit di invoice <strong>$invRail</strong>."];
        } catch (Exception $e) {
            $rail_alert = ['type' => 'error', 'title' => 'Gagal Muat Gerbong KA', 'msg' => $e->getMessage()];
        }
    } elseif ($r_act === 'manual_unload_wagon' && $ctr_num !== '') {
        try {
            $stCUnl = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stCUnl->execute([$ctr_num]);
            $cRowUnl = $stCUnl->fetch(PDO::FETCH_ASSOC) ?: ['container_number' => $ctr_num];
            $claimedUnl = [];
            $openSlot = cidp_resolve_rail_inbound_target($pdo, $cRowUnl, $claimedUnl);
            $tgtBlk   = (string)($openSlot['block'] ?? 'D');
            $dBay     = (int)($openSlot['bay_num'] ?? 1);
            $dRow     = (int)($openSlot['row_num'] ?? 1);
            $dTier    = (int)($openSlot['tier_num'] ?? 1);
            $ruleY    = cidp_resolve_block_operator($pdo, $tgtBlk);
            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $rBlkMap  = ['A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'REEFER' => [770.0, 250.0], 'EMPTY' => [1005.0, 250.0]];
            $rBc      = $rBlkMap[$tgtBlk] ?? [490.0, 470.0];
            $dGpsX    = round($rBc[0] + (($dBay - 1) % 3 - 1) * 51.18, 1);

            $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, lifecycle_state = 'STACKED_IN_YARD', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                ->execute([$tgtBlk, $openSlot['bay'], $openSlot['row'], $openSlot['tier'], $ctr_num]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, to_block = ?, to_bay = ?, to_row = ?, to_tier = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status <> 'COMPLETED'")
                ->execute([$ruleY['equipment_id'], $ruleY['operator_name'], $tgtBlk, $dBay, $dRow, $dTier, $ctr_num]);
            $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, last_block = ?, gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
                ->execute([$ruleY['operator_name'], $tgtBlk, $dGpsX, $rBc[1], $ruleY['equipment_id']]);
            $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, last_block = 'RAIL', gps_x = 600.0, gps_y = 615.0, last_updated = NOW() WHERE equipment_id = 'RTG-01'")
                ->execute([$railRule['operator_name']]);

            $findTrainStmt->execute([$train_c, $train_c]);
            $matchedTrain = $findTrainStmt->fetch(PDO::FETCH_ASSOC);
            if ($matchedTrain) {
                $train_c = $matchedTrain['train_code'];
            }
            if (function_exists('cidp_apply_ceisa_risk_decision')) {
                cidp_apply_ceisa_risk_decision($pdo, $ctr_num, ['source' => 'RAIL_UNLOAD_AUTO']);
            }
            cidp_recompute_container_holds($pdo, $ctr_num);
            cidp_sync_train_loads($pdo);
            $invUnload = cidp_accrue_smart_invoice($pdo, $ctr_num, [
                'category'     => 'RAIL_UNLOADING',
                'service_type' => "Lift-Off Bongkar Gerbong KA ({$train_c})",
                'column'       => 'lolo_amount',
                'amount'       => 375000.0,
            ]);
            cidp_record_event($pdo, 'RAIL_UNLOADING', $ctr_num, [
                'equipment_id'    => $ruleY['equipment_id'],
                'from_block'      => 'RAIL',
                'to_block'        => $tgtBlk,
                'operator_name'   => $ruleY['operator_name'],
                'actor_role'      => 'Operator Siding KA',
                'billable_amount' => 375000.0,
                'notes'           => "Bongkar kontainer $ctr_num dari gerbong $train_c ke {$openSlot['code']} (RTG-01 -> CDP-TT-02 -> {$ruleY['equipment_id']}) • Faktur $invUnload.",
                'meta'            => [
                    'mode'       => 'UNLOAD',
                    'train_code' => $train_c,
                    'wagon_code' => (string)($cRowUnl['bay'] ?? 'G01'),
                    'wagon_idx'  => max(0, (int)preg_replace('/\D/', '', (string)($cRowUnl['bay'] ?? '1')) - 1),
                    'to_block'   => $tgtBlk,
                    'to_bay'     => $dBay,
                    'to_row'     => $dRow,
                    'to_tier'    => $dTier,
                    'to_code'    => $openSlot['code'],
                    'dest_eq'    => $ruleY['equipment_id'],
                    'rail_eq'    => $railRule['equipment_id'],
                    'truck_id'   => 'CDP-TT-02',
                ],
            ]);
            cidp_invalidate_live_twin_cache();
            $rail_alert = ['type' => 'success', 'title' => "Bongkar Gerbong ke Blok {$tgtBlk} Berhasil", 'msg' => "Kontainer <strong>$ctr_num</strong> diturunkan dari <strong>$train_c</strong> ke slot <strong>{$openSlot['human_label']}</strong> oleh <strong>{$ruleY['equipment_id']} ({$ruleY['operator_name']})</strong>. Faktur <strong>$invUnload</strong> otomatis terbit."];
        } catch (Exception $e) {
            $rail_alert = ['type' => 'error', 'title' => 'Gagal Bongkar Gerbong KA', 'msg' => $e->getMessage()];
        }
    }
}

cidp_sync_train_loads($pdo);
$trains_list = [];
try {
    $stmtT = $pdo->query("SELECT * FROM trains ORDER BY FIELD(train_code, 'KA 2518', 'KA 2519', 'KA 2520', 'KA 2521', 'KA 2522'), id ASC");
    $trains_list = $stmtT->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$inbound_schedules  = [];
$outbound_schedules = [];
$train_by_code      = [];
foreach ($trains_list as $tRow) {
    $tDir = strtoupper((string)($tRow['direction'] ?? ''));
    if ($tDir === '') {
        $tCodeU = strtoupper((string)($tRow['train_code'] ?? ''));
        $tDir = (strpos($tCodeU, '2518') !== false || strpos($tCodeU, '2520') !== false || stripos((string)($tRow['origin'] ?? ''), 'Priok') !== false || stripos((string)($tRow['origin'] ?? ''), 'Pasoso') !== false)
            ? 'INBOUND' : 'OUTBOUND';
    }
    $tRow['direction'] = $tDir;
    $tCodeKey = strtoupper(trim((string)($tRow['train_code'] ?? '')));
    $train_by_code[$tCodeKey] = $tRow;
    if ($tDir === 'INBOUND') {
        $inbound_schedules[] = $tRow;
    } else {
        $outbound_schedules[] = $tRow;
    }
}

// Pilih rangkaian Inbound aktif di Track-01 HANYA jika status arrived/unloading (strict event-driven: standby Track-01 = KOSONG)
$train_inbound = null;
foreach ($inbound_schedules as $candIn) {
    $stL = strtolower((string)($candIn['status'] ?? 'scheduled'));
    if (in_array($stL, ['arrived', 'unloading'], true)) {
        if (!$train_inbound || (int)$candIn['loaded_wagons'] > (int)($train_inbound['loaded_wagons'] ?? 0)) {
            $train_inbound = $candIn;
        }
    }
}
$inOnTrack = ($train_inbound !== null);
if (!$train_inbound && !empty($inbound_schedules)) {
    $train_inbound = $inbound_schedules[0];
}

// Pilih rangkaian Outbound aktif di Track-02 HANYA jika status loading/arrived (strict event-driven: standby Track-02 = KOSONG)
$train_outbound = null;
foreach ($outbound_schedules as $candOut) {
    $stL = strtolower((string)($candOut['status'] ?? 'scheduled'));
    if (in_array($stL, ['loading', 'arrived'], true)) {
        if (!$train_outbound || (($candOut['arrival_kind'] ?? '') === 'EMPTY') || (int)$candOut['loaded_wagons'] > (int)($train_outbound['loaded_wagons'] ?? 0)) {
            $train_outbound = $candOut;
        }
    }
}
$outOnTrack = ($train_outbound !== null);
if (!$train_outbound && !empty($outbound_schedules)) {
    $train_outbound = $outbound_schedules[0];
}

if (!$train_inbound) {
    $train_inbound = [
        'train_code' => 'KA 2518', 'origin' => 'Stasiun Pasoso (Tg. Priok)', 'destination' => 'CIDP Hub (Track-01)',
        'direction' => 'INBOUND', 'total_wagons' => 8, 'loaded_wagons' => 0, 'status' => 'scheduled',
        'locomotive_no' => 'CC 206 13 42', 'sched_time' => null, 'arrival_time' => null, 'departure_time' => null, 'arrival_kind' => 'NONE',
    ];
}
if (!$train_outbound) {
    $train_outbound = [
        'train_code' => 'KA 2519', 'origin' => 'CIDP Hub (Track-02)', 'destination' => 'Stasiun Pasoso (Tg. Priok)',
        'direction' => 'OUTBOUND', 'total_wagons' => 8, 'loaded_wagons' => 0, 'status' => 'scheduled',
        'locomotive_no' => 'CC 206 13 55', 'sched_time' => null, 'arrival_time' => null, 'departure_time' => null, 'arrival_kind' => 'NONE',
    ];
}

// Perhitungan Agregat 2-Arah Siding (Hanya rangkaian yang sedang terparkir di Track-01/Track-02)
$inCapWagons  = $inOnTrack ? max(4, (int)($train_inbound['total_wagons'] ?? 8)) : 0;
$outCapWagons = $outOnTrack ? max(4, (int)($train_outbound['total_wagons'] ?? 8)) : 0;
$inSchedCapWagons  = max(4, (int)($train_inbound['total_wagons'] ?? 8));
$outSchedCapWagons = max(4, (int)($train_outbound['total_wagons'] ?? 8));
$total_active_wagons = $inCapWagons + $outCapWagons;
$total_active_teu_cap = $total_active_wagons * 2;
$train_inbound_loaded_w  = $inOnTrack ? (int)($train_inbound['loaded_wagons'] ?? 0) : 0;
$train_outbound_loaded_w = $outOnTrack ? (int)($train_outbound['loaded_wagons'] ?? 0) : 0;
$train_inbound_teu = $train_inbound_loaded_w * 2;
$train_outbound_teu = $train_outbound_loaded_w * 2;
$total_loaded_wagons = $train_inbound_loaded_w + $train_outbound_loaded_w;
$total_loaded_teu = $total_loaded_wagons * 2;
$combined_load_factor = $total_active_teu_cap > 0 ? round(($total_loaded_teu / $total_active_teu_cap) * 100, 1) : 0.0;
$train_in_short  = trim(preg_replace('/\s*\(.*\)$/', '', (string)($train_inbound['train_code'] ?? 'KA 2518')));
$train_out_short = trim(preg_replace('/\s*\(.*\)$/', '', (string)($train_outbound['train_code'] ?? 'KA 2519')));

$inStatRaw  = strtolower((string)($train_inbound['status'] ?? 'scheduled'));
$outStatRaw = strtolower((string)($train_outbound['status'] ?? 'scheduled'));
$inOccLabel = !$inOnTrack
    ? 'KOSONG (Standby — Belum Ada Kereta)'
    : ($train_inbound_loaded_w > 0
        ? ("BAWA BARANG {$train_inbound_loaded_w} BOX (" . $train_in_short . ')')
        : ('SELESAI BONGKAR — SIAP BERANGKAT (' . $train_in_short . ')'));
$outOccLabel = !$outOnTrack
    ? 'KOSONG (Standby — Belum Ada Kereta)'
    : (($train_outbound_loaded_w >= $outCapWagons)
        ? ("FULL {$train_outbound_loaded_w}/{$outCapWagons} — SIAP BERANGKAT (" . $train_out_short . ')')
        : ($train_outbound_loaded_w > 0
            ? ("MENGISI {$train_outbound_loaded_w}/{$outCapWagons} GD (" . $train_out_short . ')')
            : ("KERETA KOSONG 0/{$outCapWagons} GD SIAP MUAT (" . $train_out_short . ')')));

$siding_tracks = [
    [
        'id'          => 'TRACK-01 (Sepur Utara — Bongkar Impor)',
        'track_code'  => 'TRK-01',
        'length'      => '450 Meter',
        'rail_type'   => 'UIC 54 (Bantalan Beton R.54)',
        'train_code'  => $inOnTrack ? $train_inbound['train_code'] : 'TIDAK ADA KERETA',
        'direction'   => 'INBOUND (Priok &rarr; CIDP)',
        'occupancy'   => $inOccLabel,
        'status_color'=> $inOnTrack ? ($train_inbound_teu > 0 ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-emerald-100 text-emerald-800 border-emerald-300') : 'bg-slate-100 text-slate-600 border-slate-300',
        'dot_color'   => $inOnTrack ? 'bg-amber-500 animate-pulse' : 'bg-slate-300',
        'axles_count' => $inOnTrack ? ($inCapWagons * 4 + 6) : 0,
        'loaded_teu'  => $inOnTrack ? ($train_inbound_teu . ' / ' . ($inCapWagons * 2) . ' TEU') : '0 / 0 TEU (Rel Kosong)',
        'cargo_type'  => $inOnTrack ? 'Laden Impor & Relokasi Pabean PLP ex-Vessel' : 'Rel Kosong — Menunggu Kedatangan Kereta Bawa Barang',
        'equip'       => 'Reach Stacker RS-05 & RMGC Rail Crane 01'
    ],
    [
        'id'          => 'TRACK-02 (Sepur Selatan — Muat Ekspor)',
        'track_code'  => 'TRK-02',
        'length'      => '450 Meter',
        'rail_type'   => 'UIC 54 (Bantalan Beton R.54)',
        'train_code'  => $outOnTrack ? $train_outbound['train_code'] : 'TIDAK ADA KERETA',
        'direction'   => 'OUTBOUND (CIDP &rarr; Priok)',
        'occupancy'   => $outOccLabel,
        'status_color'=> $outOnTrack ? 'bg-blue-100 text-blue-800 border-blue-300' : 'bg-slate-100 text-slate-600 border-slate-300',
        'dot_color'   => $outOnTrack ? 'bg-blue-500 animate-pulse' : 'bg-slate-300',
        'axles_count' => $outOnTrack ? ($outCapWagons * 4 + 6) : 0,
        'loaded_teu'  => $outOnTrack ? ($train_outbound_teu . ' / ' . ($outCapWagons * 2) . ' TEU') : '0 / 0 TEU (Rel Kosong)',
        'cargo_type'  => $outOnTrack ? 'Laden Ekspor (VGM SOLAS + NPE) Siap Muat Kapal' : 'Rel Kosong — Menunggu Kedatangan Kereta Kosong',
        'equip'       => 'Reach Stacker RS-02 & RMGC Rail Crane 02'
    ]
];

// Master Timetable: Siklus Shuttle KA Harian (Tersinkronisasi 100% Live DB)
$latestRailMnf = null;
try {
    $latestRailMnf = $pdo->query("SELECT manifest_number, container_count, status FROM transport_manifests WHERE transport_mode = 'RAIL' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$shuttle_timetable = [];
foreach ($trains_list as $tIdxS => $tSched) {
    $tcS    = (string)($tSched['train_code'] ?? ('KA ' . (2518 + $tIdxS)));
    $tDirS  = strtoupper((string)($tSched['direction'] ?? 'OUTBOUND'));
    $tStS   = strtolower((string)($tSched['status'] ?? 'scheduled'));
    $tLoadW = (int)($tSched['loaded_wagons'] ?? 0);
    $tCapW  = max(1, (int)($tSched['total_wagons'] ?? 8));
    $arrTs  = !empty($tSched['arrival_time']) ? strtotime((string)$tSched['arrival_time']) : false;
    $depTs  = !empty($tSched['departure_time']) ? strtotime((string)$tSched['departure_time']) : false;
    $depT   = $arrTs ? date('H:i:s', $arrTs) : '-';
    $arrT   = $depTs ? date('H:i:s', $depTs) : '-';
    if ($arrTs && $depTs) {
        $actionTimeLbl = 'Tiba ' . date('H:i:s', $arrTs) . ' → Brgkt ' . date('H:i:s', $depTs) . ' WIB';
    } elseif ($arrTs) {
        $actionTimeLbl = 'Tiba ' . date('H:i:s', $arrTs) . ' WIB';
    } elseif ($depTs) {
        $actionTimeLbl = 'Brgkt ' . date('H:i:s', $depTs) . ' WIB';
    } else {
        $actionTimeLbl = '- (Menunggu Aksi)';
    }

    if ($tStS === 'departed') {
        $stLabelS = ($tDirS === 'OUTBOUND') ? 'BERANGKAT KE PRIOK' : 'KELUAR KOSONG';
        $stBadgeS = 'bg-indigo-100 text-indigo-800 border-indigo-300 font-bold';
    } elseif ($tStS === 'scheduled') {
        $stLabelS = 'TERJADWAL (BELUM TIBA)';
        $stBadgeS = 'bg-slate-100 text-slate-700 border-slate-300';
    } elseif ($tDirS === 'INBOUND') {
        $stLabelS = $tLoadW > 0 ? "BAWA BARANG ({$tLoadW} BOX)" : 'KOSONG (SELESAI BONGKAR)';
        $stBadgeS = $tLoadW > 0 ? 'bg-emerald-100 text-emerald-800 border-emerald-300 font-bold animate-pulse' : 'bg-teal-50 text-teal-800 border-teal-200 font-bold';
    } else {
        if ($tLoadW >= $tCapW) {
            $stLabelS = "FULL ({$tLoadW}/{$tCapW} GD) • SIAP BERANGKAT";
            $stBadgeS = 'bg-emerald-100 text-emerald-800 border-emerald-300 font-bold animate-pulse';
        } elseif ($tLoadW > 0) {
            $stLabelS = "MEMUAT ({$tLoadW}/{$tCapW} GD)";
            $stBadgeS = 'bg-blue-100 text-blue-800 border-blue-300 font-bold animate-pulse';
        } else {
            $stLabelS = "DATANG KOSONG (0/{$tCapW} GD)";
            $stBadgeS = 'bg-sky-100 text-sky-800 border-sky-300 font-bold';
        }
    }

    $shuttle_timetable[] = [
        'trip_no'     => 'TRIP #' . ($tIdxS + 1),
        'train_code'  => $tcS,
        'direction'   => $tDirS,
        'origin'      => $tSched['origin'] ?: ($tDirS === 'INBOUND' ? 'Stasiun Pasoso (Priok)' : 'CIDP Hub (Track-02)'),
        'dest'        => $tSched['destination'] ?: ($tDirS === 'INBOUND' ? 'CIDP Hub (Track-01)' : 'Stasiun Pasoso (Priok)'),
        'dep'         => $depT,
        'arr'         => $arrT,
        'action_time' => $actionTimeLbl,
        'has_time'    => ($arrTs !== false || $depTs !== false),
        'teu'         => "{$tLoadW}/{$tCapW} GD (" . ($tLoadW * 2) . ' TEU)',
        'loco'        => $tSched['locomotive_no'] ?: 'CC 206 13 42',
        'cargo'       => $tSched['cargo_notes'] ?: ($tDirS === 'INBOUND' ? 'Muatan Impor PLP ex-Priok' : 'Muatan Ekspor & Reposisi CIDP'),
        'status'      => $stLabelS,
        'badge'       => $stBadgeS,
    ];
}
if (empty($shuttle_timetable)) {
    $shuttle_timetable = [];
}

// Bangun array gerbong datar dinamis sesuai kapasitas rangkaian & isi live database on_rail
$makeBlankWagons = static function (string $prefix, string $dir, int $cap, string $emptyLabel, string $emptyCls): array {
    $cnt = max(6, min(12, $cap));
    $out = [];
    for ($i = 0; $i < $cnt; $i++) {
        $out[] = [
            'wagon_no'  => sprintf('%s %02d', $prefix, $i + 1),
            'type'      => 'PPCW 42t',
            'direction' => $dir,
            'slot_a'    => null,
            'slot_b'    => null,
            'is_40ft'   => true,
            'status'    => $emptyLabel,
            'status_bg' => $emptyCls,
        ];
    }
    return $out;
};

$wagons_inbound  = $inOnTrack  ? $makeBlankWagons('GD 42 12', 'INBOUND',  $inCapWagons,  'KOSONG',    'bg-slate-700 text-slate-300') : [];
$wagons_outbound = $outOnTrack ? $makeBlankWagons('GD 42 14', 'OUTBOUND', $outCapWagons, 'SIAP MUAT', 'bg-slate-700 text-slate-300') : [];

$db_rail_containers = [];
$rail_load_notes = [];
$rail_in_expected_by_train = ['KA 2518' => 0, 'KA 2520' => 0];
$rail_in_onboard_rows = [];
$rail_yard_out_rows = [];
$rail_out_counts_by_train = [];
foreach ($outbound_schedules as $os) {
    $rail_out_counts_by_train[strtoupper($os['train_code'])] = ['total' => 0, 'yard_ready' => 0, 'yard_wait' => 0, 'wo_sent' => 0, 'on_rail' => 0];
}
if (isset($pdo)) {
    try {
        $db_rail_containers = $pdo->query("SELECT * FROM containers WHERE status = 'on_rail' ORDER BY assigned_train_code ASC, COALESCE(NULLIF(bay,''), 'Z99') ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $evRows = $pdo->query("SELECT container_number, notes FROM yard_events WHERE event_type IN ('RAIL_LOADING','RAIL_ARRIVED_LOADED') ORDER BY id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($evRows as $evr) {
            if (!isset($rail_load_notes[$evr['container_number']])) {
                $rail_load_notes[$evr['container_number']] = (string)($evr['notes'] ?? '');
            }
        }
        foreach ($pdo->query("SELECT COALESCE(NULLIF(assigned_train_code,''), 'KA 2518') AS trc, COUNT(*) AS cnt FROM containers WHERE status = 'expected' AND arrival_mode = 'RAIL' GROUP BY trc")->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $kEr = strtoupper(trim((string)$er['trc']));
            $rail_in_expected_by_train[$kEr] = ($rail_in_expected_by_train[$kEr] ?? 0) + (int)$er['cnt'];
        }
        if ($inOnTrack) {
            $rail_in_onboard_rows = $pdo->query("SELECT c.*,
                (SELECT w.wo_number FROM work_orders w WHERE w.container_number = c.container_number AND w.wo_type = 'UNLOAD_RAIL_TO_YARD' AND w.status IN ('QUEUED','IN_PROGRESS') ORDER BY w.id DESC LIMIT 1) AS open_wo_no,
                (SELECT w.to_block FROM work_orders w WHERE w.container_number = c.container_number AND w.wo_type = 'UNLOAD_RAIL_TO_YARD' AND w.status IN ('QUEUED','IN_PROGRESS') ORDER BY w.id DESC LIMIT 1) AS wo_block
                FROM containers c
                WHERE c.status = 'on_rail'
                  AND UPPER(COALESCE(c.assigned_train_code,'')) = " . $pdo->quote(strtoupper($train_in_short)) . "
                ORDER BY COALESCE(NULLIF(c.bay,''),'G99') ASC, c.id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $claimedInTargets = [];
            foreach ($rail_in_onboard_rows as &$obRow) {
                $recObs = cidp_resolve_rail_inbound_target($pdo, $obRow, $claimedInTargets);
                $obRow['rec_block'] = $recObs['block'] ?? 'D';
                $obRow['rec_code']  = $recObs['code'] ?? 'Blok D';
                $obRow['rec_human'] = $recObs['human_label'] ?? ('Blok ' . ($obRow['rec_block']));
                $obRow['rec_eq']    = $recObs['equipment_id'] ?? 'RTG-03';
            }
            unset($obRow);
        }

        $rail_yard_out_rows = $pdo->query("SELECT c.*,
            (SELECT w.wo_number FROM work_orders w WHERE UPPER(w.container_number) = UPPER(c.container_number) AND w.wo_type = 'LOAD_YARD_TO_RAIL' AND w.status IN ('QUEUED','IN_PROGRESS') ORDER BY w.id DESC LIMIT 1) AS open_wo_no,
            (SELECT w.train_code FROM work_orders w WHERE UPPER(w.container_number) = UPPER(c.container_number) AND w.wo_type = 'LOAD_YARD_TO_RAIL' AND w.status IN ('QUEUED','IN_PROGRESS') ORDER BY w.id DESC LIMIT 1) AS open_wo_train,
            (SELECT rt.status FROM reefer_telemetry rt WHERE UPPER(rt.container_number) = UPPER(c.container_number) ORDER BY rt.id DESC LIMIT 1) AS reefer_plug_status,
            (SELECT COUNT(*) FROM billing_invoices b WHERE UPPER(b.container_number) = UPPER(c.container_number) AND UPPER(COALESCE(b.payment_status,'PENDING')) <> 'PAID') AS unpaid_cnt
            FROM containers c
            WHERE c.status IN ('in_yard','in_transit','on_rail')
              AND UPPER(COALESCE(c.block,'')) <> 'CFS'
              AND (
                  UPPER(COALESCE(c.block,'')) = 'D'
                  OR UPPER(COALESCE(c.departure_mode,'')) = 'RAIL'
                  OR UPPER(COALESCE(c.assigned_train_code,'')) IN ('KA 2519','KA 2521','KA 2522')
                  OR UPPER(COALESCE(c.flow_direction,'')) IN ('EXPORT_FULL','REPOSITION','EMPTY_RETURN')
                  OR UPPER(COALESCE(c.load_status,'')) = 'EMPTY'
              )
              AND NOT (c.status = 'on_rail' AND UPPER(COALESCE(c.assigned_train_code,'')) IN ('KA 2518','KA 2520'))
            ORDER BY FIELD(c.status, 'in_yard', 'on_rail', 'in_transit'),
                     (UPPER(COALESCE(c.block,'')) = 'D') DESC,
                     (UPPER(COALESCE(c.departure_mode,'')) = 'RAIL') DESC,
                     (UPPER(COALESCE(c.assigned_train_code,'')) = " . $pdo->quote(strtoupper($train_out_short)) . ") DESC,
                     ((c.load_status = 'EMPTY' OR UPPER(COALESCE(c.customs_status,'')) IN ('SPPB_CLEARED','NPE_ISSUED')) AND UPPER(COALESCE(c.customs_status,'')) NOT IN ('RED_LANE_CHECK','INSPECTION','RED_LINE','DOC_HOLD','VGM_HOLD')) DESC,
                     (LOWER(COALESCE(c.cargo_type,'')) = 'reefer') DESC,
                     COALESCE(c.vessel_closing_time, '2099-12-31 23:59:59') ASC,
                     COALESCE(c.gate_in_time, '2099-12-31 23:59:59') ASC,
                     c.id ASC
            LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        $outRemainingCap = $outOnTrack ? max(0, $outCapWagons - $train_outbound_loaded_w) : $outSchedCapWagons;
        $autoChkQuota = $outRemainingCap;
        foreach ($rail_yard_out_rows as &$ryRow) {
            $atc = strtoupper(trim((string)($ryRow['assigned_train_code'] ?? '')));
            if ($atc === '') $atc = $train_out_short;
            $ryRow['effective_train'] = $atc;
            if (!isset($rail_out_counts_by_train[$atc])) {
                $rail_out_counts_by_train[$atc] = ['total' => 0, 'yard_ready' => 0, 'yard_wait' => 0, 'wo_sent' => 0, 'on_rail' => 0];
            }
            $isReefCtr  = (strtolower((string)($ryRow['cargo_type'] ?? '')) === 'reefer' || strtoupper((string)($ryRow['block'] ?? '')) === 'REEFER');
            $isReefPlug = ($isReefCtr && in_array(strtoupper((string)($ryRow['reefer_plug_status'] ?? '')), ['NORMAL','ALARM','PLUGGED'], true));
            $cStatUp    = strtoupper((string)($ryRow['customs_status'] ?? ''));
            $isHoldCust = in_array($cStatUp, ['RED_LANE_CHECK','INSPECTION','RED_LINE','DOC_HOLD','VGM_HOLD'], true);
            $npeOk      = (($ryRow['load_status'] ?? 'FULL') === 'EMPTY') || in_array($cStatUp, ['SPPB_CLEARED','NPE_ISSUED'], true);
            $ryRow['is_reefer']      = $isReefCtr;
            $ryRow['npe_ok']         = $npeOk;
            $ryRow['hold_cust']      = $isHoldCust;
            $ryRow['reefer_plugged'] = $isReefPlug;
            $ryRow['rail_ready']     = ($ryRow['status'] === 'in_yard' && $npeOk && !$isReefPlug && !$isHoldCust);
            $ryRow['auto_checked']   = false;
            if ($ryRow['rail_ready'] && $autoChkQuota > 0 && ($atc === strtoupper($train_out_short) || strtoupper((string)($ryRow['departure_mode'] ?? '')) === 'RAIL' || ($ryRow['flow_direction'] ?? '') === 'EXPORT_FULL')) {
                $ryRow['auto_checked'] = true;
                $autoChkQuota--;
            }
            $rail_out_counts_by_train[$atc]['total']++;
            if ($ryRow['status'] === 'on_rail') {
                $rail_out_counts_by_train[$atc]['on_rail']++;
            } elseif (!empty($ryRow['open_wo_no'])) {
                $rail_out_counts_by_train[$atc]['wo_sent']++;
            } elseif ($ryRow['rail_ready']) {
                $rail_out_counts_by_train[$atc]['yard_ready']++;
            } else {
                $rail_out_counts_by_train[$atc]['yard_wait']++;
            }
        }
        unset($ryRow);
    } catch (Exception $e) {
        $db_rail_containers = [];
    }
}

$in_slot_cursor = 0;
$out_slot_cursor = 0;
foreach ($db_rail_containers as $rc) {
    $cn = $rc['container_number'];
    $atc = strtoupper(trim((string)($rc['assigned_train_code'] ?? '')));
    $note = $rail_load_notes[$cn] ?? '';
    $isInboundCtr = ($atc !== '' && isset($train_by_code[$atc]) && ($train_by_code[$atc]['direction'] ?? '') === 'INBOUND')
        || ($atc === '' && ((stripos($note, 'KA 2518') !== false || stripos($note, 'Inbound') !== false) || (stripos($note, 'KA 2519') === false && strtoupper((string)($rc['flow_direction'] ?? '')) === 'IMPORT_FULL')));
    $isReefer = stripos($rc['iso_code'] ?? '', 'R') !== false || stripos($rc['cargo_type'] ?? '', 'reefer') !== false;
    $liveBg = $isReefer ? 'bg-cyan-600' : ($isInboundCtr ? 'bg-sky-600' : 'bg-emerald-600');
    $slotPayload = [
        'container' => $cn,
        'iso'       => $rc['iso_code'] ?? '45G1',
        'type'      => ($isInboundCtr ? 'Muatan Kereta Datang (' : 'Muatan Kereta Keluar (') . ($rc['size_type'] ?? '40FT') . ')',
        'weight'    => number_format((float)($rc['gross_weight_kg'] ?? 24000), 0, ',', '.') . ' kg',
        'pod'       => $isInboundCtr ? 'IDCKG (CIDP Cikarang)' : 'IDTPP (Pelabuhan Tanjung Priok)',
        'bg'        => $liveBg,
        'shipper'   => ($rc['owner_company'] ?? 'Shipper CIDP') . ' • ' . ($atc ?: ($isInboundCtr ? $train_in_short : $train_out_short)),
    ];

    if ($isInboundCtr && isset($wagons_inbound[$in_slot_cursor])) {
        if ($atc !== '' && strtoupper($train_in_short) !== $atc) continue;
        $wagons_inbound[$in_slot_cursor]['slot_a'] = $slotPayload;
        $wagons_inbound[$in_slot_cursor]['slot_b'] = null;
        $wagons_inbound[$in_slot_cursor]['is_40ft'] = true;
        $wagons_inbound[$in_slot_cursor]['status'] = 'SIAP BONGKAR';
        $wagons_inbound[$in_slot_cursor]['status_bg'] = 'bg-amber-100 text-amber-800';
        $in_slot_cursor++;
    } elseif (!$isInboundCtr && isset($wagons_outbound[$out_slot_cursor])) {
        if ($atc !== '' && strtoupper($train_out_short) !== $atc) continue;
        $wagons_outbound[$out_slot_cursor]['slot_a'] = $slotPayload;
        $wagons_outbound[$out_slot_cursor]['slot_b'] = null;
        $wagons_outbound[$out_slot_cursor]['is_40ft'] = true;
        $wagons_outbound[$out_slot_cursor]['status'] = 'DI GERBONG ✓';
        $wagons_outbound[$out_slot_cursor]['status_bg'] = 'bg-emerald-100 text-emerald-800';
        $out_slot_cursor++;
    }
}
$wagons = !empty($wagons_outbound) ? $wagons_outbound : $wagons_inbound;
$expected_rail_total = array_sum($rail_in_expected_by_train);
?>

<!-- Open Source Leaflet.js GIS Engine (Lokal & Offline Ready) -->
<link rel="stylesheet" href="assets/vendor/leaflet.css?v=20261207g" />
<script src="assets/vendor/leaflet.js?v=20261207g"></script>

<style>
/* Leaflet GIS Custom Styles for Intermodal Corridor */
#corridorGisMap {
    width: 100%;
    height: 480px;
    min-height: 480px;
    display: block;
    position: relative;
    background-color: #eef4fa;
    background-image: 
        linear-gradient(to right, rgba(148, 163, 184, 0.22) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(148, 163, 184, 0.22) 1px, transparent 1px);
    background-size: 24px 24px;
}
#corridorGisMap .leaflet-map-pane {
    z-index: 1;
}
#corridorGisMap img.leaflet-tile,
#corridorGisMap .leaflet-tile {
    max-width: none !important;
    max-height: none !important;
}
.train-radar-pulse {
    position: absolute;
    width: 100%;
    height: 100%;
    border-radius: 9999px;
    background-color: rgba(245, 158, 11, 0.45);
    animation: trainPulseAnim 1.8s cubic-bezier(0, 0, 0.2, 1) infinite;
}
@keyframes trainPulseAnim {
    0% { transform: scale(0.8); opacity: 1; }
    100% { transform: scale(2.8); opacity: 0; }
}
.leaflet-popup-content-wrapper {
    border-radius: 14px !important;
    padding: 4px !important;
    box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15) !important;
    font-family: 'Plus Jakarta Sans', sans-serif !important;
    border: 1px solid #e2e8f0;
}
.leaflet-popup-tip {
    background: white !important;
}
</style>

<div id="intermodalPageRoot" class="space-y-3">
    <!-- ======================================================================= -->
    <!-- LANGKAH 1 & 2: KOMANDO KEDATANGAN KERETA, PERINTAH OPERATOR, & KEBERANGKATAN -->
    <!-- ======================================================================= -->
    <?php if (!empty($rail_alert)): ?>
    <?php $isErrAlert = (($rail_alert['type'] ?? '') === 'error'); ?>
    <div class="p-3.5 rounded-xl border flex items-start space-x-3 <?= $isErrAlert ? 'bg-rose-50 border-rose-200 text-rose-900' : 'bg-emerald-50 border-emerald-200 text-emerald-900' ?> shadow-2xs">
        <div class="w-7 h-7 rounded-lg <?= $isErrAlert ? 'bg-rose-200 text-rose-800' : 'bg-emerald-200 text-emerald-800' ?> flex items-center justify-center text-xs font-bold flex-shrink-0"><i class="fa-solid <?= $isErrAlert ? 'fa-triangle-exclamation' : 'fa-check' ?>"></i></div>
        <div class="flex-1 text-xs"><h4 class="font-bold"><?= $rail_alert['title'] ?></h4><p class="mt-0.5"><?= $rail_alert['msg'] ?></p></div>
    </div>
    <?php endif; ?>

    <?php
    $manifests_list = [];
    try {
        $manifests_list = $pdo->query("SELECT * FROM transport_manifests ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    $outPct = $outCapWagons > 0 ? min(100, round(($train_outbound_loaded_w / $outCapWagons) * 100)) : 0;
    $outIsFull = ($train_outbound_loaded_w >= $outCapWagons && $train_outbound_loaded_w > 0);
    $outArrivedAtTrack = in_array($outStatRaw, ['loading', 'arrived'], true);
    $inArrivedAtTrack  = in_array($inStatRaw, ['arrived', 'unloading'], true);
    ?>

    <!-- KOMANDO UTAMA: KLIK KERETA DATANG KOSONG / BAWA BARANG & BERANGKATKAN -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-3.5">
        <!-- 1A. KERETA DATANG KOSONG (JADWAL MUAT OUTBOUND -> BERANGKAT SAAT FULL) -->
        <div class="bg-white rounded-2xl p-4 border border-blue-200/80 shadow-2xs space-y-3">
            <div class="flex items-start justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <span class="px-2 py-0.5 rounded bg-blue-50 text-[#004b87] border border-blue-200 text-[9.5px] font-black uppercase">1A &bull; Track-02 Outbound (CIDP &rarr; Priok)</span>
                    <h2 class="text-sm font-extrabold text-slate-900 mt-1 flex items-center gap-1.5">
                        <i class="fa-solid fa-train text-[#0170b9]"></i>
                        <span>Kereta Datang Kosong &amp; Berangkatkan</span>
                    </h2>
                </div>
                <a href="dashboard.php?page=twin&amp;view=rail" class="px-2.5 py-1 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white text-[10.5px] font-bold shrink-0">
                    <i class="fa-solid fa-cube mr-1 text-amber-300"></i>Lihat 3D Rel
                </a>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end text-xs">
                <div class="sm:col-span-5">
                    <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Pilih Jadwal Kereta Keluar</label>
                    <select id="railEmptyTrainSelect" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-slate-50 font-mono font-bold text-slate-800">
                        <?php foreach ($outbound_schedules as $os):
                            $osCode = strtoupper($os['train_code']);
                            $osCnts = $rail_out_counts_by_train[$osCode] ?? ['total' => 0, 'yard_ready' => 0];
                            $selMe = ($osCode === strtoupper($train_out_short)) ? 'selected' : '';
                            $osTNote = !empty($os['departure_time'])
                                ? (' • Brgkt ' . date('H:i:s', strtotime((string)$os['departure_time'])) . ' WIB')
                                : (!empty($os['arrival_time']) ? (' • Tiba ' . date('H:i:s', strtotime((string)$os['arrival_time'])) . ' WIB') : '');
                        ?>
                        <option value="<?= htmlspecialchars($osCode) ?>" <?= $selMe ?>>
                            <?= htmlspecialchars($osCode . $osTNote . ' • ' . $osCnts['total'] . ' box dialokasikan') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-3">
                    <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Jumlah Gerbong</label>
                    <select id="railEmptyWagonsSelect" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-slate-50 font-mono font-bold text-slate-800">
                        <option value="4" <?= $outSchedCapWagons === 4 ? 'selected' : '' ?>>4 GD (8 TEU)</option>
                        <option value="6" <?= $outSchedCapWagons === 6 ? 'selected' : '' ?>>6 GD (12 TEU)</option>
                        <option value="8" <?= ($outSchedCapWagons === 8 || !in_array($outSchedCapWagons, [4,6,12,30], true)) ? 'selected' : '' ?>>8 GD (16 TEU)</option>
                        <option value="12" <?= $outSchedCapWagons === 12 ? 'selected' : '' ?>>12 GD (24 TEU)</option>
                        <option value="30" <?= $outSchedCapWagons === 30 ? 'selected' : '' ?>>30 GD (60 TEU)</option>
                    </select>
                </div>
                <div class="sm:col-span-4">
                    <button type="button" id="btnRailArriveEmpty" onclick="railArriveEmpty(this)" class="w-full px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5 shadow-2xs">
                        <i class="fa-solid fa-trailer"></i>
                        <span>Datangkan Kereta Kosong</span>
                    </button>
                </div>
            </div>

            <!-- Live Status Rangkaian Track-02 + Berangkatkan Kereta -->
            <div class="p-3 rounded-xl border <?= $outOnTrack ? ($outIsFull ? 'bg-emerald-50 border-emerald-300' : 'bg-blue-50/50 border-blue-200') : 'bg-slate-50 border-slate-200' ?> space-y-2 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-mono font-extrabold text-slate-900">
                        <span>Track-02 Outbound: <?= $outOnTrack ? htmlspecialchars($train_out_short) : 'REL KOSONG' ?></span>
                        <span class="ml-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold <?= !$outOnTrack ? 'bg-slate-200 text-slate-700' : ($outIsFull ? 'bg-emerald-600 text-white' : 'bg-blue-100 text-blue-800') ?>">
                            <?= htmlspecialchars($outOccLabel) ?>
                        </span>
                        <?php if ($outOnTrack && !empty($train_outbound['arrival_time'])): ?>
                        <span class="ml-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-sky-100 text-sky-900 border border-sky-200">
                            <i class="fa-regular fa-clock mr-0.5"></i>Tiba <?= date('H:i:s', strtotime((string)$train_outbound['arrival_time'])) ?> WIB
                        </span>
                        <?php endif; ?>
                    </div>
                    <span class="font-mono font-black <?= $outOnTrack ? ($outIsFull ? 'text-emerald-700' : 'text-[#004b87]') : 'text-slate-400' ?>">
                        <?= $outOnTrack ? "{$train_outbound_loaded_w} / {$outCapWagons} Gerbong ({$outPct}%)" : '0 / 0 Gerbong (Kosong)' ?>
                    </span>
                </div>
                <div class="w-full h-2.5 rounded-full bg-slate-200 overflow-hidden">
                    <div class="h-full transition-all duration-300 <?= $outIsFull ? 'bg-emerald-600' : 'bg-[#0170b9]' ?>" style="width: <?= $outOnTrack ? $outPct : 0 ?>%"></div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                    <span class="text-[11px] text-slate-600">
                        <?php if (!$outOnTrack): ?>
                            Rel Track-02 Standby (Kosong)
                        <?php elseif ($outIsFull): ?>
                            <strong class="text-emerald-800">Penuh (<?= $train_outbound_loaded_w ?>/<?= $outCapWagons ?> Gerbong)</strong>
                        <?php else: ?>
                            <?= htmlspecialchars($train_out_short) ?> &bull; Sisa <strong><?= $outRemainingCap ?></strong> gerbong kosong
                        <?php endif; ?>
                    </span>
                    <button type="button" id="btnRailDepartTrain"
                        <?= !$outOnTrack ? 'disabled' : '' ?>
                        onclick="railDepartTrain('<?= htmlspecialchars($train_out_short, ENT_QUOTES) ?>', <?= (int)$train_outbound_loaded_w ?>, <?= (int)$outCapWagons ?>, false, this)"
                        class="px-3.5 py-1.5 rounded-lg font-extrabold text-xs inline-flex items-center gap-1.5 whitespace-nowrap shadow-2xs <?= !$outOnTrack ? 'bg-slate-200 text-slate-400 cursor-not-allowed opacity-70' : ($outIsFull ? 'bg-emerald-600 hover:bg-emerald-700 text-white animate-pulse cursor-pointer' : ($train_outbound_loaded_w > 0 ? 'bg-amber-600 hover:bg-amber-700 text-white cursor-pointer' : 'bg-slate-700 hover:bg-slate-800 text-white cursor-pointer')) ?>">
                        <i class="fa-solid fa-paper-plane"></i>
                        <span><?= !$outOnTrack ? 'Berangkatkan Kereta (Rel Kosong)' : ($outIsFull ? "Berangkatkan Kereta ({$train_out_short} FULL!)" : "Berangkatkan Kereta ({$train_outbound_loaded_w}/{$outCapWagons})") ?></span>
                    </button>
                </div>
            </div>
        </div>

        <!-- 1B. KERETA DATANG BAWA BARANG (INBOUND PRIOK -> BONGKAR KE YARD) -->
        <div class="bg-white rounded-2xl p-4 border border-amber-200/80 shadow-2xs space-y-3">
            <div class="flex items-start justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <span class="px-2 py-0.5 rounded bg-amber-50 text-amber-900 border border-amber-200 text-[9.5px] font-black uppercase">1B &bull; Track-01 Inbound (Priok &rarr; CIDP)</span>
                    <h2 class="text-sm font-extrabold text-slate-900 mt-1 flex items-center gap-1.5">
                        <i class="fa-solid fa-boxes-stacked text-amber-600"></i>
                        <span>Datangkan Kereta Bawa Barang</span>
                    </h2>
                </div>
                <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-extrabold shrink-0">
                    <?= $expected_rail_total ?> Box Siap Tiba Rel
                </span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end text-xs">
                <div class="sm:col-span-5">
                    <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Pilih Jadwal Kereta Datang</label>
                    <select id="railLoadedTrainSelect" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-slate-50 font-mono font-bold text-slate-800">
                        <?php foreach ($inbound_schedules as $is):
                            $isCode = strtoupper($is['train_code']);
                            $expCntI = $rail_in_expected_by_train[$isCode] ?? 0;
                            $selMeI = ($isCode === strtoupper($train_in_short)) ? 'selected' : '';
                            $isTNote = !empty($is['departure_time'])
                                ? (' • Brgkt ' . date('H:i:s', strtotime((string)$is['departure_time'])) . ' WIB')
                                : (!empty($is['arrival_time']) ? (' • Tiba ' . date('H:i:s', strtotime((string)$is['arrival_time'])) . ' WIB') : '');
                        ?>
                        <option value="<?= htmlspecialchars($isCode) ?>" <?= $selMeI ?>>
                            <?= htmlspecialchars($isCode . $isTNote . ' • ' . $expCntI . ' siap tiba') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-3">
                    <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Muatan Datang</label>
                    <select id="railLoadedBatchSelect" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-slate-50 font-mono font-bold text-slate-800">
                        <option value="4">4 Kontainer</option>
                        <option value="6" selected>6 Kontainer</option>
                        <option value="8">8 Kontainer</option>
                    </select>
                </div>
                <div class="sm:col-span-4">
                    <button type="button" id="btnRailArriveLoaded" onclick="railArriveLoaded(this)" class="w-full px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5 shadow-2xs">
                        <i class="fa-solid fa-train-subway"></i>
                        <span>Datangkan Kereta Bawa Barang</span>
                    </button>
                </div>
            </div>

            <!-- Live Status Rangkaian Track-01 + Aksi Cepat Bongkar / Berangkatkan -->
            <div class="p-3 rounded-xl border <?= $inOnTrack ? ($train_inbound_loaded_w > 0 ? 'bg-amber-50/70 border-amber-300' : 'bg-emerald-50 border-emerald-200') : 'bg-slate-50 border-slate-200' ?> space-y-2 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-mono font-extrabold text-slate-900">
                        <span>Track-01 Inbound: <?= $inOnTrack ? htmlspecialchars($train_in_short) : 'REL KOSONG' ?></span>
                        <span class="ml-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold <?= !$inOnTrack ? 'bg-slate-200 text-slate-700' : ($train_inbound_loaded_w > 0 ? 'bg-amber-600 text-white' : 'bg-emerald-600 text-white') ?>">
                            <?= htmlspecialchars($inOccLabel) ?>
                        </span>
                        <?php if ($inOnTrack && !empty($train_inbound['arrival_time'])): ?>
                        <span class="ml-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-200">
                            <i class="fa-regular fa-clock mr-0.5"></i>Tiba <?= date('H:i:s', strtotime((string)$train_inbound['arrival_time'])) ?> WIB
                        </span>
                        <?php endif; ?>
                    </div>
                    <span class="font-mono font-black <?= $inOnTrack ? 'text-amber-800' : 'text-slate-400' ?>">
                        <?= $inOnTrack ? "{$train_inbound_loaded_w} Box Di Atas Gerbong" : '0 Box (Rel Kosong)' ?>
                    </span>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                    <?php if ($inOnTrack && count($rail_in_onboard_rows) > 0): ?>
                        <span class="text-[11px] text-amber-950 font-semibold">
                            <?= count($rail_in_onboard_rows) ?> kontainer siap bongkar
                        </span>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button type="button" onclick="railUnloadAllAuto('<?= htmlspecialchars($train_in_short, ENT_QUOTES) ?>', this)" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] cursor-pointer">
                                <i class="fa-solid fa-bolt mr-1"></i>Bongkar Semua Otomatis
                            </button>
                            <button type="button" disabled class="px-3 py-1.5 rounded-lg bg-slate-200 text-slate-400 font-bold text-[11px] cursor-not-allowed">
                                <i class="fa-solid fa-paper-plane mr-1"></i>Berangkatkan Kereta
                            </button>
                        </div>
                    <?php elseif ($inOnTrack): ?>
                        <span class="text-[11px] text-emerald-800 font-semibold"><?= htmlspecialchars($train_in_short) ?> siap berangkat kosong</span>
                        <button type="button" id="btnRailDepartInbound" onclick="railDepartTrain('<?= htmlspecialchars($train_in_short, ENT_QUOTES) ?>', 0, <?= (int)$inCapWagons ?>, true, this)" class="px-3.5 py-1.5 rounded-lg bg-slate-700 hover:bg-slate-800 text-white font-extrabold text-[11px] cursor-pointer">
                            <i class="fa-solid fa-paper-plane mr-1"></i>Berangkatkan Kereta (Kosong)
                        </button>
                    <?php else: ?>
                        <span class="text-[11px] text-slate-600">Rel Track-01 Standby (Kosong)</span>
                        <button type="button" disabled class="px-3 py-1.5 rounded-lg bg-slate-200 text-slate-400 font-bold text-[11px] cursor-not-allowed">
                            <i class="fa-solid fa-paper-plane mr-1"></i>Berangkatkan Kereta (Rel Kosong)
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- LANGKAH 2: TABEL EKSEKUSI LANGSUNG OUTBOUND & INBOUND -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-3.5 text-xs">
        <!-- 2A. TABEL KONTAINER SIAP MUAT (AUTO-SELECTION OUTBOUND -> TRACK-02) -->
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-2.5">
            <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900 flex items-center gap-1.5">
                        <i class="fa-solid fa-dolly text-emerald-600"></i>
                        <span>2A. Kontainer Siap Muat &rarr; <?= htmlspecialchars($train_out_short) ?></span>
                    </h3>
                    <p class="text-[10px] text-slate-500 mt-0.5">Menampilkan seluruh kontainer Ekspor &amp; Empty di lapangan (moda Rel maupun alih-muat ke Kereta).</p>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <button type="button" id="btnAutoLoadCapacity"
                        <?= (!$outOnTrack || $outRemainingCap <= 0) ? 'disabled' : '' ?>
                        onclick="railAutoLoadCapacity('<?= htmlspecialchars($train_out_short, ENT_QUOTES) ?>', this)"
                        class="px-2.5 py-1.5 rounded-lg font-extrabold text-[10.5px] inline-flex items-center gap-1 <?= (!$outOnTrack || $outRemainingCap <= 0) ? 'bg-slate-200 text-slate-400 cursor-not-allowed' : 'bg-emerald-600 hover:bg-emerald-700 text-white cursor-pointer shadow-2xs' ?>"
                        title="Muat otomatis kontainer prioritas teratas hingga gerbong Track-02 penuh">
                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                        <span>Muat Otomatis Sesuai Kapasitas Gerbong</span>
                    </button>
                    <button type="button" id="btnLoadSelectedRail"
                        <?= (!$outOnTrack || $outRemainingCap <= 0) ? 'disabled' : '' ?>
                        onclick="railLoadSelected('<?= htmlspecialchars($train_out_short, ENT_QUOTES) ?>', this)"
                        class="px-2.5 py-1.5 rounded-lg font-extrabold text-[10.5px] inline-flex items-center gap-1 <?= (!$outOnTrack || $outRemainingCap <= 0) ? 'bg-slate-200 text-slate-400 cursor-not-allowed' : 'bg-[#004b87] hover:bg-[#0170b9] text-white cursor-pointer shadow-2xs' ?>"
                        title="Muat hanya kontainer yang dicentang pada tabel di bawah">
                        <i class="fa-solid fa-check-double"></i>
                        <span>Muat Kontainer Tercentang (<span id="railSelectedCountLabel">0</span>)</span>
                    </button>
                </div>
            </div>

            <!-- Filter Pill per Jadwal Kereta + Info Auto-Select -->
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-1.5">
                    <button type="button" onclick="filterOutRailTable('ALL')" data-rail-flt="ALL" class="rail-flt-btn px-2.5 py-1 rounded-lg text-[10.5px] font-bold bg-[#004b87] text-white border border-[#004b87] cursor-pointer">
                        Semua (<?= count($rail_yard_out_rows) ?>)
                    </button>
                    <?php foreach ($outbound_schedules as $os):
                        $osCode = strtoupper($os['train_code']);
                        $osC = $rail_out_counts_by_train[$osCode] ?? ['total' => 0, 'on_rail' => 0, 'yard_ready' => 0];
                    ?>
                    <button type="button" onclick="filterOutRailTable('<?= htmlspecialchars($osCode, ENT_QUOTES) ?>')" data-rail-flt="<?= htmlspecialchars($osCode) ?>" class="rail-flt-btn px-2.5 py-1 rounded-lg text-[10.5px] font-bold bg-slate-100 text-slate-700 border border-slate-200 hover:bg-blue-50 cursor-pointer">
                        <?= htmlspecialchars($osCode) ?> (Siap: <?= (int)($osC['yard_ready'] + ($osC['wo_sent'] ?? 0)) ?> &bull; Rel: <?= $osC['on_rail'] ?>)
                    </button>
                    <?php endforeach; ?>
                </div>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $outOnTrack ? 'bg-blue-50 text-[#004b87] border border-blue-200' : 'bg-slate-100 text-slate-500 border border-slate-200' ?>">
                    <?= $outOnTrack ? "Sisa Gerbong: {$outRemainingCap}" : 'Track-02 Kosong' ?>
                </span>
            </div>

            <div class="overflow-x-auto max-h-80 border border-slate-200 rounded-xl">
                <table class="w-full text-left border-collapse" id="railOutAllocTable">
                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 border-b border-slate-200 sticky top-0 z-10">
                        <tr>
                            <th class="py-1.5 px-2 w-8 text-center">
                                <input type="checkbox" id="railChkSelectAll" onchange="toggleAllRailOutCheckboxes(this.checked)" class="rounded border-slate-300 cursor-pointer" title="Centang / Lepas semua kontainer siap muat">
                            </th>
                            <th class="py-1.5 px-2">No. Kontainer &amp; Ukuran</th>
                            <th class="py-1.5 px-2">Posisi Slot Asal (Blok-Bay-Row-Tier)</th>
                            <th class="py-1.5 px-2">Prioritas / Status Dokumen</th>
                            <th class="py-1.5 px-2 text-right">Aksi Langsung</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($rail_yard_out_rows)): ?>
                            <tr>
                                <td colspan="5" class="py-5 px-3 text-center text-slate-400">
                                    Belum ada kontainer siap muat di lapangan.
                                </td>
                            </tr>
                        <?php else: foreach ($rail_yard_out_rows as $ry):
                            $effTr = $ry['effective_train'];
                            $slotPos = ($ry['status'] === 'on_rail')
                                ? "Di Gerbong {$effTr} ({$ry['bay']})"
                                : ($ry['status'] === 'in_transit'
                                    ? 'Baru Gate-In (Bongkar di Alat Berat)'
                                    : sprintf('Blok %s - B%02d - R%02d - T%02d', $ry['block'] ?: 'C', (int)($ry['bay'] ?: 1), (int)($ry['row'] ?: 1), (int)($ry['tier'] ?: 1)));
                            $closeTs = !empty($ry['vessel_closing_time']) ? strtotime((string)$ry['vessel_closing_time']) : null;
                            $closeStr = $closeTs ? date('d M H:i', $closeTs) : 'Reguler FIFO';
                            $isUrgent = ($closeTs && ($closeTs - time()) <= 86400 * 2);
                            $canClickLoad = ($outOnTrack && $outRemainingCap > 0 && $ry['rail_ready']);
                            $loadTargetTrain = $outOnTrack ? strtoupper($train_out_short) : $effTr;
                        ?>
                        <tr class="rail-out-row hover:bg-blue-50/30 <?= $ry['auto_checked'] ? 'bg-emerald-50/25' : '' ?>" data-train="<?= htmlspecialchars($effTr) ?>" data-ctr="<?= htmlspecialchars($ry['container_number']) ?>">
                            <td class="py-1.5 px-2 text-center">
                                <input type="checkbox"
                                    class="rail-out-chk rounded border-slate-300 cursor-pointer disabled:opacity-40"
                                    value="<?= htmlspecialchars($ry['container_number']) ?>"
                                    data-train="<?= htmlspecialchars($effTr) ?>"
                                    onchange="updateRailSelCount()"
                                    <?= $ry['auto_checked'] ? 'checked' : '' ?>
                                    <?= !$ry['rail_ready'] ? 'disabled' : '' ?>>
                            </td>
                            <td class="py-1.5 px-2 font-mono">
                                <div class="font-black text-slate-900"><?= htmlspecialchars($ry['container_number']) ?></div>
                                <div class="text-[9.5px] font-sans text-slate-500">
                                    <?= htmlspecialchars(($ry['size_type'] ?? '40FT') . ' • ' . ($ry['flow_direction'] ?? 'EXPORT_FULL')) ?>
                                    <?php if (strtoupper((string)($ry['block'] ?? '')) === 'D'): ?>
                                        <span class="ml-1 px-1 py-0.2 rounded bg-orange-50 text-orange-700 border border-orange-200 text-[8.5px] font-bold">Buffer Rel D</span>
                                    <?php elseif (strtoupper((string)($ry['departure_mode'] ?? 'RAIL')) !== 'RAIL'): ?>
                                        <span class="ml-1 px-1 py-0.2 rounded bg-sky-50 text-sky-700 border border-sky-200 text-[8.5px] font-bold">Alih Rel</span>
                                    <?php endif; ?>
                                </div>
                                <select onchange="railAssignContainerTrain('<?= htmlspecialchars($ry['container_number'], ENT_QUOTES) ?>', this.value)" <?= $ry['status'] === 'on_rail' ? 'disabled' : '' ?> class="mt-0.5 px-1 py-0.2 rounded border border-slate-200 bg-white font-mono font-bold text-[9.5px] text-[#004b87]">
                                    <?php foreach ($outbound_schedules as $os):
                                        $osCode = strtoupper($os['train_code']);
                                    ?>
                                    <option value="<?= htmlspecialchars($osCode) ?>" <?= $effTr === $osCode ? 'selected' : '' ?>><?= htmlspecialchars($osCode) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="py-1.5 px-2 font-mono">
                                <div class="text-[10.5px] font-bold <?= $ry['status'] === 'on_rail' ? 'text-emerald-700' : 'text-slate-800' ?>">
                                    <i class="fa-solid <?= $ry['status'] === 'on_rail' ? 'fa-train' : 'fa-location-dot' ?> mr-1 text-[#0170b9]"></i><?= htmlspecialchars($slotPos) ?>
                                </div>
                            </td>
                            <td class="py-1.5 px-2 space-y-0.5">
                                <div class="flex flex-wrap items-center gap-1">
                                    <?php if ($ry['hold_cust']): ?>
                                        <a href="dashboard.php?page=customs&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-1.5 py-0.2 rounded bg-rose-100 text-rose-800 border border-rose-300 text-[9.5px] font-bold">HOLD: <?= htmlspecialchars($ry['customs_status']) ?> &rarr;</a>
                                    <?php elseif (!$ry['npe_ok']): ?>
                                        <a href="dashboard.php?page=customs&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 border border-amber-300 text-[9.5px] font-bold">Tunggu <?= htmlspecialchars($ry['customs_status'] ?: 'NPE/SPPB') ?> &rarr;</a>
                                    <?php else: ?>
                                        <span class="px-1.5 py-0.2 rounded bg-emerald-100 text-emerald-800 border border-emerald-200 text-[9.5px] font-extrabold"><?= htmlspecialchars(($ry['load_status'] ?? '') === 'EMPTY' ? 'EMPTY SIAP' : ($ry['customs_status'] ?: 'NPE/SPPB')) ?> &check;</span>
                                    <?php endif; ?>

                                    <?php if (!empty($ry['is_reefer'])): ?>
                                        <?php if ($ry['reefer_plugged']): ?>
                                            <a href="dashboard.php?page=reefer&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-1.5 py-0.2 rounded bg-cyan-100 text-cyan-800 border border-cyan-300 text-[9.5px] font-bold">Cabut Steker 380V &rarr;</a>
                                        <?php else: ?>
                                            <span class="px-1.5 py-0.2 rounded bg-cyan-50 text-cyan-800 border border-cyan-200 text-[9.5px] font-extrabold">Steker: UNPLUGGED &check;</span>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <?php if (!empty($ry['open_wo_no'])): ?>
                                        <a href="dashboard.php?page=alat&amp;mode=lifton#alatWorkOrderPanel" class="px-1.5 py-0.2 rounded bg-indigo-50 text-indigo-800 border border-indigo-200 text-[9.5px] font-bold">WO: <?= htmlspecialchars($ry['open_wo_no']) ?></a>
                                    <?php endif; ?>

                                    <?php if ((int)($ry['unpaid_cnt'] ?? 0) > 0): ?>
                                        <a href="dashboard.php?page=billing&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-1.5 py-0.2 rounded bg-rose-50 text-rose-700 border border-rose-200 text-[9.5px] font-bold">Tagihan: <?= (int)$ry['unpaid_cnt'] ?></a>
                                    <?php endif; ?>
                                </div>
                                <div class="text-[9.5px] font-mono <?= $isUrgent ? 'text-rose-700 font-extrabold' : 'text-slate-500' ?>">
                                    Closing: <?= htmlspecialchars($closeStr) ?>
                                </div>
                            </td>
                            <td class="py-1.5 px-2 text-right whitespace-nowrap">
                                <?php if ($ry['status'] === 'on_rail'): ?>
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-600 text-white font-extrabold text-[10px] inline-flex items-center gap-1">
                                        <i class="fa-solid fa-check"></i>Di <?= htmlspecialchars($effTr) ?>
                                    </span>
                                <?php elseif ($ry['status'] === 'in_transit'): ?>
                                    <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2 py-1 rounded-lg bg-amber-100 text-amber-900 border border-amber-300 font-bold text-[10px]">Bongkar Truk &rarr;</a>
                                <?php elseif (!$ry['rail_ready']): ?>
                                    <?php if ($ry['hold_cust']): ?>
                                        <a href="dashboard.php?page=customs&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-2 py-1 rounded-lg bg-rose-100 text-rose-800 font-bold text-[10px]">Hold Pabean &rarr;</a>
                                    <?php elseif ($ry['reefer_plugged']): ?>
                                        <a href="dashboard.php?page=reefer&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-2 py-1 rounded-lg bg-cyan-100 text-cyan-800 font-bold text-[10px]">Cabut Steker &rarr;</a>
                                    <?php else: ?>
                                        <a href="dashboard.php?page=customs&amp;search=<?= urlencode($ry['container_number']) ?>" class="px-2 py-1 rounded-lg bg-amber-100 text-amber-900 font-bold text-[10px]">Tunggu NPE/SPPB &rarr;</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <button type="button"
                                        <?= !$canClickLoad ? 'disabled' : '' ?>
                                        onclick="railOrderOperator('LOAD', '<?= htmlspecialchars($loadTargetTrain, ENT_QUOTES) ?>', ['<?= htmlspecialchars($ry['container_number'], ENT_QUOTES) ?>'], true, this)"
                                        class="px-2.5 py-1 rounded-lg font-extrabold text-[10.5px] inline-flex items-center gap-1 <?= $canClickLoad ? 'bg-emerald-600 hover:bg-emerald-700 text-white cursor-pointer shadow-2xs' : 'bg-slate-200 text-slate-400 cursor-not-allowed' ?>"
                                        title="<?= $outOnTrack ? ("Muat langsung ke gerbong {$loadTargetTrain} di Track-02") : 'Datangkan Kereta Kosong terlebih dahulu' ?>">
                                        <i class="fa-solid fa-bolt text-[9px]"></i>
                                        <span><?= $outOnTrack ? ("Muat ke " . htmlspecialchars($loadTargetTrain)) : 'Muat Sekarang' ?></span>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 2B. TABEL MUATAN KERETA DATANG (AUTO-SLOTTING -> YARD) -->
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-2.5">
            <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900 flex items-center gap-1.5">
                        <i class="fa-solid fa-boxes-packing text-amber-600"></i>
                        <span>2B. Muatan Kereta Datang &rarr; Yard</span>
                    </h3>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= ($inOnTrack && count($rail_in_onboard_rows) > 0) ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-slate-100 text-slate-600' ?>">
                        <?= count($rail_in_onboard_rows) ?> Di Atas Gerbong
                    </span>
                    <button type="button" id="btnUnloadAllAuto"
                        <?= (!$inOnTrack || empty($rail_in_onboard_rows)) ? 'disabled' : '' ?>
                        onclick="railUnloadAllAuto('<?= htmlspecialchars($train_in_short, ENT_QUOTES) ?>', this)"
                        class="px-2.5 py-1.5 rounded-lg font-extrabold text-[10.5px] inline-flex items-center gap-1 <?= ($inOnTrack && !empty($rail_in_onboard_rows)) ? 'bg-emerald-600 hover:bg-emerald-700 text-white cursor-pointer shadow-2xs' : 'bg-slate-200 text-slate-400 cursor-not-allowed' ?>">
                        <i class="fa-solid fa-bolt"></i>
                        <span>Bongkar Semua Otomatis</span>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto max-h-80 border border-slate-200 rounded-xl">
                <table class="w-full text-left border-collapse">
                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 border-b border-slate-200 sticky top-0 z-10">
                        <tr>
                            <th class="py-1.5 px-2.5">No. Gerbong</th>
                            <th class="py-1.5 px-2.5">No. Kontainer</th>
                            <th class="py-1.5 px-2.5">Target Blok &amp; Slot Kosong Otomatis</th>
                            <th class="py-1.5 px-2.5 text-right">Aksi Langsung</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (!$inOnTrack || empty($rail_in_onboard_rows)): ?>
                            <tr>
                                <td colspan="4" class="py-6 px-3 text-center text-slate-400">
                                    <?= !$inOnTrack ? 'Rel Track-01 kosong.' : 'Seluruh muatan kereta sudah dibongkar ke Yard.' ?>
                                </td>
                            </tr>
                        <?php else: foreach ($rail_in_onboard_rows as $ob):
                            $obTrain = strtoupper(trim((string)($ob['assigned_train_code'] ?: $train_in_short)));
                        ?>
                        <tr class="hover:bg-amber-50/40">
                            <td class="py-1.5 px-2.5 font-mono">
                                <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-300 font-black text-[10.5px]"><?= htmlspecialchars($ob['bay'] ?: 'G01') ?></span>
                                <div class="text-[9.5px] text-slate-500 mt-0.5"><?= htmlspecialchars($obTrain) ?></div>
                            </td>
                            <td class="py-1.5 px-2.5 font-mono">
                                <div class="font-black text-slate-900"><?= htmlspecialchars($ob['container_number']) ?></div>
                                <div class="text-[9.5px] font-sans text-slate-500"><?= htmlspecialchars(($ob['size_type'] ?? '40FT') . ' • ' . ($ob['cargo_type'] ?? 'dry') . ' • ' . ($ob['booking_bl_number'] ?: '-')) ?></div>
                            </td>
                            <td class="py-1.5 px-2.5">
                                <div class="font-mono font-extrabold text-[#004b87]"><?= htmlspecialchars($ob['rec_human']) ?></div>
                                <div class="text-[9.5px] text-slate-500 font-mono font-bold"><?= htmlspecialchars($ob['rec_code'] . ' • ' . $ob['rec_eq']) ?></div>
                            </td>
                            <td class="py-1.5 px-2.5 text-right whitespace-nowrap">
                                <button type="button"
                                    onclick="railOrderOperator('UNLOAD', '<?= htmlspecialchars($obTrain, ENT_QUOTES) ?>', ['<?= htmlspecialchars($ob['container_number'], ENT_QUOTES) ?>'], true, this)"
                                    class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] cursor-pointer inline-flex items-center gap-1 shadow-2xs">
                                    <i class="fa-solid fa-bolt text-[9px]"></i>
                                    <span>Bongkar Sekarang</span>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- DAFTAR MANIFEST KERETA & KONFIRMASI GATE-IN PELABUHAN -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-2.5 text-xs">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2">
            <h3 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                <i class="fa-solid fa-file-contract text-[#0170b9]"></i>
                <span>Manifest Kereta Berangkat &amp; Konfirmasi Gate-In Pelabuhan</span>
            </h3>
            <span class="font-mono text-[10.5px] font-bold text-slate-500"><?= count($manifests_list) ?> Manifest</span>
        </div>
        <div class="overflow-x-auto max-h-48 border border-slate-200 rounded-xl">
            <table class="w-full text-left border-collapse">
                <thead class="bg-slate-50 border-b border-slate-100 text-[10px] uppercase text-slate-500">
                    <tr>
                        <th class="py-1.5 px-2.5">No. Manifest</th>
                        <th class="py-1.5 px-2.5">Rangkaian / Moda &amp; Kontainer</th>
                        <th class="py-1.5 px-2.5">Status</th>
                        <th class="py-1.5 px-2.5 text-right">Konfirmasi Pelabuhan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($manifests_list)): ?>
                        <tr><td colspan="4" class="py-4 text-center text-slate-400">Belum ada manifest kereta berangkat.</td></tr>
                    <?php else: foreach ($manifests_list as $mn): ?>
                    <tr class="hover:bg-slate-50">
                        <td class="py-1.5 px-2.5 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($mn['manifest_number']) ?></td>
                        <td class="py-1.5 px-2.5">
                            <div class="font-bold text-slate-800"><?= htmlspecialchars($mn['transport_mode'] . ' • ' . $mn['carrier_unit']) ?></div>
                            <div class="font-mono text-[10px] text-slate-500"><?= htmlspecialchars($mn['containers_csv'] ?: '-') ?></div>
                        </td>
                        <td class="py-1.5 px-2.5">
                            <span class="px-2 py-0.5 rounded-full text-[9.5px] font-bold <?= $mn['status'] === 'ARRIVED_AT_PORT' ? 'bg-emerald-100 text-emerald-800' : 'bg-blue-100 text-blue-800' ?>">
                                <?= htmlspecialchars($mn['status']) ?>
                            </span>
                        </td>
                        <td class="py-1.5 px-2.5 text-right whitespace-nowrap">
                            <?php if ($mn['status'] !== 'ARRIVED_AT_PORT'): ?>
                                <button type="button" onclick="confirmSeaportArrival(<?= (int)$mn['id'] ?>, this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] cursor-pointer inline-flex items-center gap-1 whitespace-nowrap">
                                    <i class="fa-solid fa-check text-[9px]"></i>
                                    <span>Konfirmasi Gate-In Pelabuhan</span>
                                </button>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10.5px] font-bold inline-flex items-center gap-1 whitespace-nowrap">
                                    <i class="fa-solid fa-circle-check text-[9px]"></i>Siklus Selesai
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    window.confirmSeaportArrival = function(mnfId, btn) {
        return window.cidpTriggerAction({
            title: 'Konfirmasi Gate-In Pelabuhan Laut',
            target: 'Manifest #' + mnfId,
            message: 'Konfirmasi kereta/kontainer pada manifest ini telah tiba dan Gate-In di Pelabuhan Tanjung Priok?',
            confirmText: 'Ya, Konfirmasi Gate-In Pelabuhan',
            cancelText: 'Batal',
            btn: btn,
            payload: { action: 'confirm_port_gate_in', manifest_id: mnfId }
        });
    };
    window.railArriveEmpty = function(btn) {
        const trainCode = document.getElementById('railEmptyTrainSelect')?.value || 'KA 2519';
        const capWagons = parseInt(document.getElementById('railEmptyWagonsSelect')?.value || '8', 10) || 8;
        return window.cidpTriggerAction({
            title: 'Kedatangan Kereta Kosong (' + trainCode + ')',
            target: trainCode + ' • ' + capWagons + ' Gerbong Datar Siap Muat',
            message: 'Datangkan rangkaian kosong ' + trainCode + ' (' + capWagons + ' gerbong) masuk ke jalur Track-02? Rangkaian akan bergerak masuk di Digital Twin 3D.',
            confirmText: 'Ya, Kereta Datang Kosong',
            cancelText: 'Batal',
            btn: btn,
            payload: { action: 'rail_arrive_empty', train_code: trainCode, total_wagons: capWagons }
        });
    };
    window.railArriveLoaded = function(btn) {
        const trainCode = document.getElementById('railLoadedTrainSelect')?.value || 'KA 2518';
        const batchCnt  = parseInt(document.getElementById('railLoadedBatchSelect')?.value || '6', 10) || 6;
        return window.cidpTriggerAction({
            title: 'Kedatangan Kereta Bawa Barang (' + trainCode + ')',
            target: trainCode + ' • Maks ' + batchCnt + ' Kontainer',
            message: 'Datangkan ' + trainCode + ' membawa hingga ' + batchCnt + ' kontainer impor dari Pelabuhan Tanjung Priok ke Track-01 untuk dibongkar ke Yard?',
            confirmText: 'Ya, Kereta Datang Bawa Barang',
            cancelText: 'Batal',
            btn: btn,
            payload: { action: 'rail_arrive_loaded', train_code: trainCode, batch_size: batchCnt }
        });
    };
    window.railAssignContainerTrain = function(cn, trainCode) {
        return window.cidpTriggerAction({
            title: 'Ubah Jadwal Kereta Kontainer',
            target: cn + ' -> ' + trainCode,
            message: 'Atur kontainer ' + cn + ' agar masuk alokasi jadwal kereta ' + trainCode + '?',
            confirmText: 'Ya, Simpan Alokasi',
            cancelText: 'Batal',
            payload: { action: 'rail_assign_container_train', container_number: cn, train_code: trainCode }
        });
    };
    window.railOrderOperator = function(mode, trainCode, containers, execNow, btn) {
        const isLoad = (mode === 'LOAD');
        const tgt = (Array.isArray(containers) && containers.length > 0) ? containers.join(', ') : ('Semua yang siap (' + trainCode + ')');
        return window.cidpTriggerAction({
            title: (execNow ? 'Eksekusi Langsung ' : 'Perintahkan Operator ') + (isLoad ? 'Muat ke Kereta' : 'Bongkar ke Yard'),
            target: trainCode + ' • ' + tgt,
            message: execNow
                ? (isLoad ? ('Jalankan pemuatan ' + tgt + ' dari Yard langsung ke atas gerbong ' + trainCode + '?') : ('Jalankan pembongkaran ' + tgt + ' dari gerbong ' + trainCode + ' menuju Yard?'))
                : (isLoad ? ('Kirim Work Order muat ke gerbong ' + trainCode + ' ke Operator Alat Berat (RTG-01)?') : ('Kirim Work Order bongkar dari ' + trainCode + ' ke Operator Alat Berat?')),
            confirmText: execNow ? 'Ya, Jalankan Sekarang' : 'Ya, Perintahkan Operator',
            cancelText: 'Batal',
            btn: btn,
            payload: { action: 'rail_order_operator', order_mode: mode, train_code: trainCode, containers: containers || [], execute_now: Boolean(execNow) }
        });
    };
    window.railDepartTrain = function(trainCode, loaded, total, forcePartial, btn) {
        const isFull = (loaded >= total && loaded > 0);
        const allowPartial = true; // Setelah user klik "Ya, Berangkatkan Kereta" pada modal konfirmasi parsial/penuh, izinkan keberangkatan
        const msgTxt = loaded <= 0
            ? ('Rangkaian ' + trainCode + ' belum terisi kontainer. Keluarkan rangkaian kosong dari rel sekarang?')
            : (isFull
                ? ('Muatan ' + trainCode + ' sudah FULL (' + loaded + '/' + total + ' gerbong)! Berangkatkan kereta menuju Pelabuhan Tanjung Priok sekarang?')
                : ('Muatan ' + trainCode + ' baru ' + loaded + '/' + total + ' gerbong (belum penuh). Tetap berangkatkan kereta sekarang secara parsial menuju Pelabuhan?'));
        return window.cidpTriggerAction({
            title: loaded <= 0 ? ('Keluarkan Kereta Kosong (' + trainCode + ')') : (isFull ? ('Berangkatkan Kereta Full (' + trainCode + ')') : ('Berangkatkan Kereta (' + trainCode + ')')),
            target: trainCode + ' • ' + loaded + '/' + total + ' Gerbong Terisi',
            message: msgTxt,
            confirmText: 'Ya, Berangkatkan Kereta',
            cancelText: 'Batal',
            btn: btn,
            payload: { action: 'rail_depart_train', train_code: trainCode, allow_partial: allowPartial, allow_empty_return: loaded <= 0 }
        });
    };
    window.railAutoLoadCapacity = function(trainCode, btn) {
        return window.railOrderOperator('LOAD', trainCode, [], true, btn);
    };
    window.railLoadSelected = function(trainCode, btn) {
        const checked = Array.from(document.querySelectorAll('#railOutAllocTable tbody tr.rail-out-row'))
            .filter(tr => tr.style.display !== 'none')
            .map(tr => tr.querySelector('.rail-out-chk'))
            .filter(chk => chk && chk.checked && !chk.disabled)
            .map(chk => chk.value);
        if (!checked.length) {
            if (typeof window.showRailToast === 'function') {
                window.showRailToast('Centang minimal 1 kontainer siap muat pada tabel 2A terlebih dahulu.', 'warning');
            }
            return Promise.resolve();
        }
        return window.railOrderOperator('LOAD', trainCode, checked, true, btn);
    };
    window.railUnloadAllAuto = function(trainCode, btn) {
        return window.railOrderOperator('UNLOAD', trainCode, [], true, btn);
    };
    window._cidpIntermodalSync = window._cidpIntermodalSync || {
        outFilter: 'ALL',
        wagonTrack: 'track1',
        baplieTab: 'inbound',
        refreshing: false,
        started: false,
        knownSig: ''
    };
    window.updateRailSelCount = function() {
        const badge = document.getElementById('railSelectedCountLabel');
        const allChks = Array.from(document.querySelectorAll('.rail-out-chk:not(:disabled)'));
        const cnt = allChks.filter(c => c.checked).length;
        if (badge) badge.textContent = String(cnt);
        const master = document.getElementById('railChkSelectAll');
        if (master && allChks.length > 0) {
            master.checked = (cnt === allChks.length);
            master.indeterminate = (cnt > 0 && cnt < allChks.length);
        }
    };
    window.toggleAllRailOutCheckboxes = function(state) {
        document.querySelectorAll('#railOutAllocTable tbody tr.rail-out-row').forEach(tr => {
            if (tr.style.display === 'none') return;
            const chk = tr.querySelector('.rail-out-chk');
            if (chk && !chk.disabled) chk.checked = Boolean(state);
        });
        window.updateRailSelCount();
    };
    window.filterOutRailTable = function(trainCode) {
        const tgt = trainCode || 'ALL';
        if (window._cidpIntermodalSync) window._cidpIntermodalSync.outFilter = tgt;
        document.querySelectorAll('.rail-flt-btn').forEach(b => {
            const act = (b.getAttribute('data-rail-flt') === tgt);
            b.className = act
                ? 'rail-flt-btn px-2.5 py-1 rounded-lg text-[10.5px] font-bold bg-[#004b87] text-white border border-[#004b87] cursor-pointer'
                : 'rail-flt-btn px-2.5 py-1 rounded-lg text-[10.5px] font-bold bg-slate-100 text-slate-700 border border-slate-200 hover:bg-blue-50 cursor-pointer';
        });
        document.querySelectorAll('#railOutAllocTable tbody tr.rail-out-row').forEach(tr => {
            const trn = tr.getAttribute('data-train') || '';
            tr.style.display = (tgt === 'ALL' || trn === tgt) ? '' : 'none';
        });
    };
    setTimeout(function() {
        window.updateRailSelCount();
        try {
            const sp = new URLSearchParams(window.location.search).get('search');
            if (sp) {
                const norm = sp.trim().toUpperCase();
                const hit = document.querySelector('#railOutAllocTable tbody tr.rail-out-row[data-ctr="' + norm + '"]');
                if (hit) {
                    hit.classList.add('ring-2', 'ring-amber-400', 'bg-amber-50/60');
                    hit.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            }
        } catch (e) {}
    }, 30);
    </script>
    <div class="bg-white rounded-xl px-3.5 py-2.5 shadow-2xs border border-slate-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-gradient-to-br from-orange-500 to-orange-600 text-white flex items-center justify-center text-xs shadow-xs flex-shrink-0">
                <i class="fa-solid fa-train-subway"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13px] font-extrabold text-slate-900 leading-tight">Intermodal Rail Siding &amp; KA Logistik 2-Arah</h1>
                    <span class="px-1.5 py-0.5 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-md text-[9px] font-bold flex items-center">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1 animate-pulse"></span>Track Siding Aktif
                    </span>
                    <span class="px-1.5 py-0.5 bg-orange-50 text-orange-700 border border-orange-200 rounded-md text-[9px] font-bold">
                        Dual Track 2 &times; 450M
                    </span>
                    <span class="px-1.5 py-0.5 bg-blue-50 text-blue-700 border border-blue-200 rounded-md text-[9px] font-bold">
                        Pasoso &harr; CIDP
                    </span>
                </div>
                <div class="text-[9px] font-bold text-orange-600 tracking-wider uppercase mt-0.5">Shuttle Rel 2-Arah • Sensor Axle Frauscher • RMGC Rail Crane</div>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 flex-shrink-0">
            <button type="button" onclick="refreshIntermodalSilent(true)" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-bold rounded-lg transition inline-flex items-center gap-1 whitespace-nowrap cursor-pointer" title="Sinkronkan status kereta &amp; muatan tanpa refresh halaman">
                <i class="fa-solid fa-rotate text-[10px]"></i><span>Sync</span>
            </button>
            <a href="#corridorGisPanel" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 text-[11px] font-bold rounded-lg shadow-2xs transition inline-flex items-center gap-1 whitespace-nowrap">
                <i class="fa-solid fa-map-location-dot text-[10px] text-[#0170b9]"></i><span>Peta GIS Koridor</span>
            </a>
            <a href="dashboard.php?page=twin&view=rail" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white text-[11px] font-bold rounded-lg shadow-2xs transition inline-flex items-center gap-1 whitespace-nowrap" title="Pantau Rail Siding &amp; RMGC di Digital Twin 3D">
                <i class="fa-solid fa-cube text-[10px] text-amber-400"></i><span>Digital Twin 3D</span>
            </a>
        </div>
    </div>

    <!-- 4 Key Metrics Bar (Micro Compact Grid) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2">
        <!-- Metric 1: Dual Active Trains -->
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-orange-300 transition">
            <div class="min-w-0 pr-1">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Rangkaian KA 2-Arah</p>
                <div class="mt-0.5 space-y-0.5">
                    <div class="text-xs font-extrabold <?= $inOnTrack ? 'text-slate-900' : 'text-slate-400' ?> truncate flex items-center space-x-1" title="<?= $inOnTrack ? htmlspecialchars($train_inbound['train_code']) : 'Track-01 Kosong' ?>">
                        <span class="w-1.5 h-1.5 rounded-full <?= $inOnTrack ? 'bg-emerald-500 animate-pulse' : 'bg-slate-300' ?> shrink-0"></span>
                        <span class="truncate"><?= $inOnTrack ? htmlspecialchars($train_in_short) . ' (In)' : 'Track-01: KOSONG' ?></span>
                    </div>
                    <div class="text-xs font-extrabold <?= $outOnTrack ? 'text-blue-700' : 'text-slate-400' ?> truncate flex items-center space-x-1" title="<?= $outOnTrack ? htmlspecialchars($train_outbound['train_code']) : 'Track-02 Kosong' ?>">
                        <span class="w-1.5 h-1.5 rounded-full <?= $outOnTrack ? 'bg-blue-500 animate-pulse' : 'bg-slate-300' ?> shrink-0"></span>
                        <span class="truncate"><?= $outOnTrack ? htmlspecialchars($train_out_short) . ' (Out)' : 'Track-02: KOSONG' ?></span>
                    </div>
                </div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-xs flex-shrink-0">
                <i class="fa-solid fa-arrows-left-right"></i>
            </div>
        </div>

        <!-- Metric 2: Kapasitas Angkut TEU 2-Arah -->
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-emerald-300 transition">
            <div class="min-w-0 pr-1">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Total Muatan Siding</p>
                <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5">
                    <?= $total_loaded_teu ?>/<?= $total_active_teu_cap ?> <span class="text-[10px] font-medium text-slate-400">TEU</span>
                    <span class="text-[10px] text-emerald-700 font-bold ml-1">(<?= $combined_load_factor ?>%)</span>
                </h3>
                <div class="text-[9px] text-slate-400 font-medium"><?= $total_active_wagons ?> Gerbong PPCW 42t</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-xs flex-shrink-0">
                <i class="fa-solid fa-boxes-stacked"></i>
            </div>
        </div>

        <!-- Metric 3: Frauscher Axle Counter -->
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-indigo-300 transition">
            <div class="min-w-0 pr-1">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Axle Counter Frauscher</p>
                <h3 id="axle-count-display" class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5 font-mono">
                    <?= ($inOnTrack || $outOnTrack) ? ((($inCapWagons + $outCapWagons) * 4) + ($inOnTrack ? 6 : 0) + ($outOnTrack ? 6 : 0)) : 0 ?> <span class="text-[10px] font-medium text-slate-400">As Roda</span>
                </h3>
                <div class="text-[9px] text-indigo-600 font-bold">SIL 4 • Trk-01 &amp; Trk-02</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-xs flex-shrink-0">
                <i class="fa-solid fa-microchip"></i>
            </div>
        </div>

        <!-- Metric 4: Turnaround Time (TAT) -->
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-amber-300 transition">
            <div class="min-w-0 pr-1">
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Target Alih Muat (TAT)</p>
                <h3 class="text-[13.5px] font-extrabold text-amber-600 tracking-tight leading-tight mt-0.5">
                    54 / 110 <span class="text-[10px] font-medium text-slate-400">Menit</span>
                </h3>
                <div class="text-[9px] text-emerald-600 font-bold"><i class="fa-solid fa-circle-check mr-0.5"></i>On Schedule • 6 Loop/24j</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-xs flex-shrink-0">
                <i class="fa-solid fa-stopwatch"></i>
            </div>
        </div>
    </div>

    <!-- Siding Track Status Bar (Dual Track: Sepur Utara vs Sepur Selatan) -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
        <?php foreach ($siding_tracks as $track): ?>
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex flex-col justify-between gap-1.5">
            <div class="space-y-1">
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center space-x-1.5 min-w-0">
                        <span class="w-2 h-2 rounded-full <?= $track['dot_color'] ?> shrink-0"></span>
                        <h3 class="font-extrabold text-xs text-slate-900 truncate"><?= $track['id'] ?></h3>
                    </div>
                    <span class="px-2 py-0.5 rounded text-[10px] font-bold border whitespace-nowrap shrink-0 <?= $track['status_color'] ?>">
                        <?= $track['occupancy'] ?>
                    </span>
                </div>
                <p class="text-[11px] text-slate-600">
                    <span class="font-semibold text-slate-800">Muatan:</span> <?= $track['cargo_type'] ?>
                </p>
                <div class="flex items-center space-x-3 text-[11px] text-slate-500 font-mono">
                    <span>Panjang: <b><?= $track['length'] ?></b></span>
                    <span>Alokasi: <b class="text-slate-900"><?= $track['loaded_teu'] ?></b></span>
                    <span>Rel: <b>UIC 54</b></span>
                </div>
            </div>
            <div class="pt-1.5 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-500">
                <span>Alat Crane: <strong class="text-slate-700"><?= $track['equip'] ?></strong></span>
                <span class="font-mono text-indigo-600 font-bold"><?= $track['axles_count'] ?> As Roda</span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- ======================================================================= -->
    <!-- MASTER TIMETABLE: JADWAL SHUTTLE REL 2-ARAH (TANJUNG PRIOK <-> CIDP)   -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs space-y-2.5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-200/80 pb-2">
            <div>
                <h3 class="text-xs font-extrabold text-slate-900 flex items-center">
                    <i class="fa-solid fa-clock text-orange-600 mr-1.5"></i>
                    Jadwal Harian KA Kontainer 2-Arah
                </h3>
                <p class="text-[9px] text-slate-400 mt-0.5">6 siklus PP Pasoso (Priok) &harr; CIDP Hub Cikarang.</p>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
                <span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 font-bold border border-emerald-200 whitespace-nowrap">
                    <i class="fa-solid fa-arrow-down mr-0.5"></i> 3 Inbound
                </span>
                <span class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 font-bold border border-blue-200 whitespace-nowrap">
                    <i class="fa-solid fa-arrow-up mr-0.5"></i> 3 Outbound
                </span>
                <select id="railScheduleLimitSelect" data-limit-target="#intermodalScheduleTable" class="px-2 py-0.5 bg-slate-50 border border-slate-200 rounded text-[10px] font-bold text-slate-700 cursor-pointer">
                    <option value="10" selected>Tampil: 10</option>
                    <option value="25">Tampil: 25</option>
                    <option value="all">Semua</option>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs" id="intermodalScheduleTable" data-cidp-grid="1" data-grid-limit="10">
                <thead class="bg-slate-50/90 text-slate-500 uppercase font-bold text-[10px] tracking-wider border-b border-slate-200/80">
                    <tr>
                        <th class="py-1.5 px-2 text-center w-9">No</th>
                        <th class="py-1.5 px-2.5">Trip #</th>
                        <th class="py-1.5 px-2.5">Nomor KA</th>
                        <th class="py-1.5 px-2.5">Arah Relasi</th>
                        <th class="py-1.5 px-2.5">Asal &rarr; Tujuan</th>
                        <th class="py-1.5 px-2.5">Waktu Aksi (WIB)</th>
                        <th class="py-1.5 px-2.5">Kapasitas</th>
                        <th class="py-1.5 px-2.5">Lokomotif</th>
                        <th class="py-1.5 px-2.5">Manifest Kargo</th>
                        <th class="py-1.5 px-2.5">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 font-sans">
                    <?php foreach ($shuttle_timetable as $tt_idx => $tt): ?>
                    <tr class="hover:bg-orange-50/30 transition <?= strpos($tt['badge'], 'pulse') !== false ? 'bg-orange-50/20' : '' ?>">
                        <td class="py-1.5 px-2 text-center font-mono text-slate-400" data-row-num><?= $tt_idx + 1 ?></td>
                        <td class="py-1.5 px-2.5 font-mono font-bold text-slate-500 whitespace-nowrap"><?= $tt['trip_no'] ?></td>
                        <td class="py-1.5 px-2.5 font-mono font-bold text-slate-900 whitespace-nowrap"><?= $tt['train_code'] ?></td>
                        <td class="py-1.5 px-2.5 whitespace-nowrap">
                            <?php if ($tt['direction'] === 'INBOUND'): ?>
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-300 whitespace-nowrap">
                                    <i class="fa-solid fa-arrow-down mr-0.5"></i> INBOUND
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-blue-100 text-blue-800 border border-blue-300 whitespace-nowrap">
                                    <i class="fa-solid fa-arrow-up mr-0.5"></i> OUTBOUND
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="py-1.5 px-2.5 font-semibold text-slate-800 whitespace-nowrap"><?= $tt['origin'] ?> &rarr; <?= $tt['dest'] ?></td>
                        <td class="py-1.5 px-2.5 font-mono font-semibold whitespace-nowrap">
                            <?php if (!empty($tt['has_time'])): ?>
                                <span class="px-2 py-0.5 rounded bg-blue-50 text-[#004b87] border border-blue-200 font-bold text-[10.5px]"><?= htmlspecialchars($tt['action_time']) ?></span>
                            <?php else: ?>
                                <span class="text-slate-400 text-[10.5px]">- (Menunggu Aksi)</span>
                            <?php endif; ?>
                        </td>
                        <td class="py-1.5 px-2.5 font-bold text-slate-900 whitespace-nowrap"><?= $tt['teu'] ?></td>
                        <td class="py-1.5 px-2.5 font-mono text-slate-600 whitespace-nowrap"><?= $tt['loco'] ?></td>
                        <td class="py-1.5 px-2.5 text-slate-600 max-w-[180px] truncate" title="<?= $tt['cargo'] ?>"><?= $tt['cargo'] ?></td>
                        <td class="py-1.5 px-2.5">
                            <span class="inline-flex items-center whitespace-nowrap px-2 py-0.5 rounded text-[10px] font-bold border <?= $tt['badge'] ?>">
                                <?= $tt['status'] ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- REAL-TIME GIS INTERMODAL CORRIDOR TRACKER (TANJUNG PRIOK <-> CIDP 35 HA) -->
    <!-- ======================================================================= -->
    <div id="corridorGisPanel" class="bg-white rounded-2xl p-4 sm:p-5 border border-gray-100 shadow-sm space-y-3">
        <div class="space-y-2.5 border-b border-gray-100 pb-3.5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm sm:text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fa-solid fa-map-location-dot text-[#0170b9]"></i>
                    <span>Pelacak Spasial Koridor Rel KA Pelabuhan 2-Arah (Tanjung Priok &harr; CIDP 35 Ha)</span>
                </h2>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-1.5 whitespace-nowrap">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>Live GIS Telemetri 2-Arah</span>
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200 font-mono whitespace-nowrap">
                        Daop 1 Jakarta • 54,8 KM
                    </span>
                    <span id="gisBasemapBadge" class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200 font-mono whitespace-nowrap">
                        Leaflet.js + OpenStreetMap
                    </span>
                </div>
            </div>

            <!-- Toolbar Kontrol GIS & Animasi (Baris Tersendiri agar Tidak Bertumpuk di Laptop) -->
            <div class="flex flex-wrap items-center justify-between gap-2 bg-slate-50/90 border border-slate-200/80 rounded-xl p-2">
                <div class="inline-flex flex-wrap items-center gap-1 bg-white border border-slate-200 p-1 rounded-xl text-xs">
                    <button type="button" onclick="setCorridorDirection('both')" id="btnDirBoth" class="px-2.5 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer">
                        <i class="fa-solid fa-arrows-left-right text-[10px]"></i>
                        <span>2-Arah</span>
                    </button>
                    <button type="button" onclick="setCorridorDirection('inbound')" id="btnDirInbound" class="px-2.5 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:bg-slate-100 whitespace-nowrap cursor-pointer">
                        <i class="fa-solid fa-arrow-right text-[10px] text-emerald-600"></i>
                        <span><?= htmlspecialchars($train_in_short) ?> Inbound</span>
                    </button>
                    <button type="button" onclick="setCorridorDirection('outbound')" id="btnDirOutbound" class="px-2.5 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:bg-slate-100 whitespace-nowrap cursor-pointer">
                        <i class="fa-solid fa-arrow-left text-[10px] text-blue-600"></i>
                        <span><?= htmlspecialchars($train_out_short) ?> Outbound</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex flex-wrap items-center gap-2 bg-white border border-slate-200/80 px-2.5 py-1.5 rounded-xl text-[11px] font-semibold text-gray-700">
                        <label class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap">
                            <input type="checkbox" id="chkShowRail" checked onchange="toggleMapLayer('rail')" class="rounded text-blue-600 focus:ring-0">
                            <span class="text-blue-800">Jalur Rel KA</span>
                        </label>
                        <span class="text-gray-300">|</span>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap">
                            <input type="checkbox" id="chkShowRoad" checked onchange="toggleMapLayer('road')" class="rounded text-amber-600 focus:ring-0">
                            <span class="text-amber-800">Tol Cikampek</span>
                        </label>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button" onclick="toggleTrainAnimation()" id="btnPlayTrain" class="px-3.5 py-1.5 bg-[#0170b9] hover:bg-[#004b87] text-white rounded-xl text-xs font-bold transition-all inline-flex items-center gap-1.5 shadow-xs whitespace-nowrap cursor-pointer">
                            <i class="fa-solid fa-play text-[10px]" id="playTrainIcon"></i>
                            <span id="playTrainText">Simulasikan Perjalanan KA</span>
                        </button>
                        <button type="button" onclick="resetTrainPosition()" class="px-3 py-1.5 bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 rounded-xl text-xs font-semibold transition-all inline-flex items-center gap-1 whitespace-nowrap cursor-pointer" title="Reset Posisi KA">
                            <i class="fa-solid fa-rotate-left text-[11px]"></i>
                            <span>Reset</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Container Peta Leaflet & HUD Overlay Telemetri -->
        <div class="relative w-full rounded-2xl overflow-hidden border border-gray-200 shadow-inner bg-slate-100" style="width: 100%; height: 480px; min-height: 480px;">
            <!-- Map Viewport Div (Explicit px size so Leaflet never mounts at 0px before CSS/Tailwind settles) -->
            <div id="corridorGisMap" class="w-full h-full z-0" style="width: 100%; height: 480px; min-height: 480px;"></div>

            <!-- Floating Telemetri HUD (Pojok Kiri Atas Peta) -->
            <div class="absolute top-3 left-3 z-[1000] bg-white/95 backdrop-blur-md rounded-xl p-2.5 border border-gray-200/80 shadow-lg text-xs space-y-1.5 w-[260px] max-w-[calc(100%-64px)] pointer-events-auto">
                <div class="flex items-center justify-between border-b border-gray-100 pb-2">
                    <div class="flex items-center space-x-1.5">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span>
                        <strong id="hudTrainTitle" class="font-bold text-gray-800">Telemetri GPS KA 2-Arah</strong>
                    </div>
                    <span id="hudTrainSpeed" class="font-mono text-[10px] font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">
                        65 km/jam
                    </span>
                </div>

                <!-- HUD Train Switcher Tabs -->
                <div class="flex items-center bg-gray-100 p-0.5 rounded-lg text-[10.5px] font-semibold">
                    <button type="button" onclick="setHudActiveTrain('inbound')" id="hudTabInbound" class="flex-1 py-1 rounded-md text-center bg-white text-emerald-800 shadow-2xs font-bold">
                        KA 2518 (Inbound)
                    </button>
                    <button type="button" onclick="setHudActiveTrain('outbound')" id="hudTabOutbound" class="flex-1 py-1 rounded-md text-center text-gray-600 hover:text-gray-900">
                        KA 2519 (Outbound)
                    </button>
                </div>

                <div class="space-y-1 font-mono text-[11px]">
                    <div class="flex justify-between text-gray-500">
                        <span>Lokasi Terkini:</span>
                        <strong id="hudTrainLoc" class="text-gray-900">Stasiun Bekasi (KM 26.5)</strong>
                    </div>
                    <div class="flex justify-between text-gray-500">
                        <span>Jarak Tempuh:</span>
                        <span id="hudTrainProgress" class="font-bold text-blue-600">26.5 / 54.8 km (48%)</span>
                    </div>
                    <div class="flex justify-between text-gray-500">
                        <span>Estimasi Tiba (ETA):</span>
                        <strong id="hudTrainEta" class="text-gray-900">42 Menit Lagi</strong>
                    </div>
                    <div class="flex justify-between text-gray-500">
                        <span>Status Pabean:</span>
                        <strong id="hudTrainCustoms" class="text-emerald-600">Jalur Hijau PLP (CEISA 4.0)</strong>
                    </div>
                </div>
                <!-- Progress Bar -->
                <div class="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden">
                    <div id="hudProgressBar" class="h-full bg-gradient-to-r from-blue-500 to-emerald-500 transition-all duration-300" style="width: 48%;"></div>
                </div>
            </div>

            <!-- Floating Quick Navigation Buttons (Pojok Kanan Atas Peta) -->
            <div class="absolute top-2.5 right-2.5 z-[1000] flex flex-col gap-1.5 pointer-events-auto">
                <button type="button" id="btnFlyAll" onclick="flyToLocation('all')" class="px-2.5 py-1.5 bg-[#0170b9] text-white border border-[#0170b9] rounded-lg text-xs font-bold shadow-md transition inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer" title="Tampilkan Seluruh Koridor">
                    <i class="fa-solid fa-expand text-[10px]"></i>
                    <span class="hidden sm:inline">Koridor Penuh</span>
                </button>
                <button type="button" id="btnFlyPriok" onclick="flyToLocation('priok')" class="px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer" title="Fokus ke Pelabuhan Tanjung Priok">
                    <i class="fa-solid fa-anchor text-[10px] text-blue-600"></i>
                    <span class="hidden sm:inline">Tj. Priok (JICT)</span>
                </button>
                <button type="button" id="btnFlyCidp" onclick="flyToLocation('cidp')" class="px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer" title="Fokus ke CIDP Hub 35 Ha">
                    <i class="fa-solid fa-warehouse text-[10px] text-blue-600"></i>
                    <span class="hidden sm:inline">CIDP Hub (35 Ha)</span>
                </button>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- INTERACTIVE TRAIN FORMATION & FLATCAR VISUALIZER (DUAL TRACK SELECTION) -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-2xl p-4 sm:p-5 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-2.5 border-b border-gray-100 pb-3.5">
            <div>
                <h2 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fa-solid fa-train-track text-[#0170b9]"></i>
                    <span>Rangkaian Gerbong Datar (Siding CIDP)</span>
                </h2>
            </div>
            <!-- Track Switcher & BAPLIE Button (Rapi & Dinamis) -->
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex flex-wrap items-center bg-slate-100 p-1 rounded-xl text-xs gap-1">
                    <button type="button" onclick="switchWagonTrack('track1')" id="btnWagonTrk1" class="px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1.5 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer">
                        <span class="w-2 h-2 rounded-full <?= $inOnTrack ? 'bg-emerald-400' : 'bg-slate-400' ?>"></span>
                        <span>Track-01: <?= $inOnTrack ? htmlspecialchars($train_in_short) . " ({$train_inbound_teu} TEU)" : 'KOSONG (Standby)' ?></span>
                    </button>
                    <button type="button" onclick="switchWagonTrack('track2')" id="btnWagonTrk2" class="px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1.5 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer">
                        <span class="w-2 h-2 rounded-full <?= $outOnTrack ? 'bg-blue-400' : 'bg-slate-400' ?>"></span>
                        <span>Track-02: <?= $outOnTrack ? htmlspecialchars($train_out_short) . " ({$train_outbound_teu} TEU)" : 'KOSONG (Standby)' ?></span>
                    </button>
                </div>

                <button type="button" onclick="openBaplieModal()" class="px-3.5 py-1.5 bg-slate-800 hover:bg-slate-700 text-white rounded-xl text-xs font-bold transition-colors inline-flex items-center gap-1.5 shadow-xs whitespace-nowrap cursor-pointer">
                    <i class="fa-solid fa-file-code"></i>
                    <span>Lihat Manifest BAPLIE</span>
                </button>
            </div>
        </div>

        <!-- TRACK 1 VISUAL CONTAINER (INBOUND) -->
        <div id="wagonTrack1View" class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs px-1 text-gray-600">
                <span class="font-bold flex items-center <?= $inOnTrack ? 'text-emerald-700' : 'text-slate-500' ?>">
                    <i class="fa-solid fa-circle-down mr-1.5"></i> <?= $inOnTrack ? ("Sepur Utara Track-01: " . htmlspecialchars($train_in_short) . " &bull; Bongkar Impor ex-Pasoso (Priok) &bull; {$train_inbound_teu} TEU Loaded") : 'Sepur Utara Track-01: REL KOSONG (0 Kereta di Rel)' ?>
                </span>
                <span class="font-mono text-slate-600 font-semibold text-[11px]">Alat: Reach Stacker RS-05 &amp; RMGC 01</span>
            </div>

            <div class="bg-slate-50/80 rounded-2xl p-6 overflow-x-auto shadow-xs border border-slate-200/80">
                <!-- Legend Indicators -->
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs mb-5 text-slate-700 border-b border-slate-200 pb-3">
                    <div class="flex flex-wrap items-center gap-4">
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-sky-600"></span>
                            <span class="text-[11px]">40ft/20ft Laden Impor (Raw Mat / CKD)</span>
                        </div>
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-cyan-600"></span>
                            <span class="text-[11px]">40ft Reefer Impor (Pharma/Cold)</span>
                        </div>
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-slate-500"></span>
                            <span class="text-[11px]">Empty Reposition Stock</span>
                        </div>
                    </div>
                    <div class="text-[11px] font-mono font-semibold text-emerald-700 flex items-center">
                        <i class="fa-solid fa-arrow-right mr-1"></i> Arah Masuk dari Stasiun Lemahabang (Timur)
                    </div>
                </div>

                <!-- Train Visual Composition Track-01 -->
                <?php if (!$inOnTrack): ?>
                <div class="rounded-xl border border-dashed border-slate-300 bg-white/80 px-6 py-8 text-center">
                    <div class="text-xs font-extrabold text-slate-500 uppercase tracking-wider"><i class="fa-solid fa-road-barrier text-slate-400 mr-1.5"></i>Track-01 Kosong</div>
                </div>
                <?php else: ?>
                <div class="flex items-center space-x-3 min-w-[900px] pt-2 pb-5">
                    <!-- Locomotive CC 206 13 42 -->
                    <div class="flex-shrink-0 w-44 bg-gradient-to-r from-amber-600 via-orange-600 to-amber-500 rounded-xl p-3 text-white border-2 border-amber-400 shadow-lg relative flex flex-col justify-between min-h-[132px]">
                        <div class="flex justify-between items-start text-[10px] font-mono font-bold">
                            <span>LOKOMOTIF</span>
                            <span class="px-1.5 py-0.5 bg-black/40 rounded">CC 206</span>
                        </div>
                        <div class="text-center my-auto py-1">
                            <i class="fa-solid fa-train text-3xl opacity-90 drop-shadow"></i>
                            <span class="block text-[11px] font-mono font-bold mt-1 tracking-wider">CC 206 13 42</span>
                        </div>
                        <div class="flex justify-between items-center text-[9px] text-amber-100 font-mono">
                            <span>2.250 HP</span>
                            <span>KAI LOGISTIK</span>
                        </div>
                        <div class="absolute -bottom-2.5 left-4 right-4 flex justify-between">
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                        </div>
                    </div>

                    <div class="w-3 h-2 bg-slate-600 flex-shrink-0"></div>

                    <!-- Flatcars Iteration Track 1 -->
                    <?php foreach ($wagons_inbound as $idx => $wg): ?>
                    <div onclick="inspectWagon('track1', <?= $idx ?>)" class="flex-shrink-0 w-60 bg-slate-800 hover:bg-slate-750 cursor-pointer rounded-xl p-2.5 border-2 border-slate-700 hover:border-emerald-400 transition-all shadow-md relative flex flex-col justify-between gap-2 min-h-[132px] group">
                        <div class="flex justify-between items-center gap-2 text-[10px] font-mono text-slate-300">
                            <span class="font-bold text-slate-100 whitespace-nowrap shrink-0"><?= $wg['wagon_no'] ?></span>
                            <span class="text-[8.5px] leading-tight px-1.5 py-0.5 rounded font-bold whitespace-nowrap truncate max-w-[130px] <?= $wg['status_bg'] ?>" title="<?= htmlspecialchars($wg['status']) ?>"><?= $wg['status'] ?></span>
                        </div>
                        <div class="my-auto flex items-center gap-1.5">
                            <?php if (empty($wg['slot_a']) || !is_array($wg['slot_a'])): ?>
                                <div class="w-full border border-dashed border-slate-600 text-slate-400 rounded-lg px-2 py-3 text-center text-[10px] font-mono">
                                    GERBONG KOSONG (SIAP)
                                </div>
                            <?php elseif ($wg['is_40ft']): ?>
                                <div class="w-full <?= $wg['slot_a']['bg'] ?> text-white rounded-lg px-2 py-2 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-xs block truncate"><?= $wg['slot_a']['container'] ?></span>
                                    <div class="flex justify-between items-center text-[9px] text-white/90 font-mono mt-0.5">
                                        <span><?= $wg['slot_a']['iso'] ?></span>
                                        <span><?= $wg['slot_a']['weight'] ?></span>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="w-1/2 <?= $wg['slot_a']['bg'] ?? 'bg-slate-600' ?> text-white rounded-lg p-1.5 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-[10px] block truncate"><?= $wg['slot_a']['container'] ?? '-' ?></span>
                                    <span class="text-[8px] text-white/90 block font-mono"><?= $wg['slot_a']['iso'] ?? '20GP' ?></span>
                                </div>
                                <?php if (!empty($wg['slot_b']) && is_array($wg['slot_b'])): ?>
                                <div class="w-1/2 <?= $wg['slot_b']['bg'] ?? 'bg-slate-600' ?> text-white rounded-lg p-1.5 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-[10px] block truncate"><?= $wg['slot_b']['container'] ?? '-' ?></span>
                                    <span class="text-[8px] text-white/90 block font-mono"><?= $wg['slot_b']['iso'] ?? '20GP' ?></span>
                                </div>
                                <?php else: ?>
                                <div class="w-1/2 border border-dashed border-slate-600 text-slate-300 rounded-lg p-1.5 text-center text-[9px] font-mono">KOSONG (20ft)</div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <div class="flex justify-between items-center text-[9px] text-slate-300 border-t border-slate-700/80 pt-1.5 pb-0.5 font-mono">
                            <span>PPCW 42t</span>
                            <span class="text-emerald-300 font-semibold group-hover:underline">Bongkar &rarr;</span>
                        </div>
                        <div class="absolute -bottom-2.5 left-3 right-3 flex justify-between">
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                        </div>
                    </div>
                    <?php if ($idx < count($wagons_inbound) - 1): ?>
                    <div class="w-2.5 h-1.5 bg-slate-600 flex-shrink-0"></div>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="w-full h-3 border-t-2 border-b-2 border-slate-300 bg-slate-200 flex items-center justify-around opacity-60">
                    <?php for ($i = 0; $i < 30; $i++): ?>
                    <div class="w-1 h-3 bg-amber-900/60"></div>
                    <?php endfor; ?>
                </div>
            </div>
        </div>

        <!-- TRACK 2 VISUAL CONTAINER (OUTBOUND) -->
        <div id="wagonTrack2View" class="space-y-2 hidden">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs px-1 text-gray-600">
                <span class="font-bold flex items-center <?= $outOnTrack ? 'text-blue-700' : 'text-slate-500' ?>">
                    <i class="fa-solid fa-circle-up mr-1.5"></i> <?= $outOnTrack ? ("Sepur Selatan Track-02: " . htmlspecialchars($train_out_short) . " &bull; Muat Ekspor Menuju Pasoso (Priok) &bull; {$train_outbound_teu} TEU Loaded (SOLAS VGM)") : 'Sepur Selatan Track-02: REL KOSONG (0 Kereta di Rel)' ?>
                </span>
                <span class="font-mono text-slate-600 font-semibold text-[11px]">Alat: Reach Stacker RS-02 &amp; RMGC 02</span>
            </div>

            <div class="bg-slate-50/80 rounded-2xl p-6 overflow-x-auto shadow-xs border border-slate-200/80">
                <!-- Legend Indicators Track 2 -->
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs mb-5 text-slate-700 border-b border-slate-200 pb-3">
                    <div class="flex flex-wrap items-center gap-4">
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-emerald-600"></span>
                            <span class="text-[11px]">40ft Laden Ekspor (VGM Verified)</span>
                        </div>
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-teal-600"></span>
                            <span class="text-[11px]">20ft Laden Ekspor (NPE Cleared)</span>
                        </div>
                        <div class="flex items-center space-x-1.5">
                            <span class="w-3 h-3 rounded bg-cyan-600"></span>
                            <span class="text-[11px]">40ft Reefer Ekspor (Active Plug)</span>
                        </div>
                    </div>
                    <div class="text-[11px] font-mono font-semibold text-blue-700 flex items-center">
                        <i class="fa-solid fa-arrow-left mr-1"></i> Arah Keluar Menuju Stasiun Pasoso / Dermaga Priok (Barat)
                    </div>
                </div>

                <!-- Train Visual Composition Track-02 -->
                <?php if (!$outOnTrack): ?>
                <div class="rounded-xl border border-dashed border-slate-300 bg-white/80 px-6 py-8 text-center">
                    <div class="text-xs font-extrabold text-slate-500 uppercase tracking-wider"><i class="fa-solid fa-road-barrier text-slate-400 mr-1.5"></i>Track-02 Kosong</div>
                </div>
                <?php else: ?>
                <div class="flex items-center space-x-3 min-w-[900px] pt-2 pb-5">
                    <!-- Locomotive CC 206 13 55 -->
                    <div class="flex-shrink-0 w-44 bg-gradient-to-r from-blue-700 via-sky-600 to-blue-600 rounded-xl p-3 text-white border-2 border-blue-400 shadow-lg relative flex flex-col justify-between min-h-[132px]">
                        <div class="flex justify-between items-start text-[10px] font-mono font-bold">
                            <span>LOKOMOTIF</span>
                            <span class="px-1.5 py-0.5 bg-black/40 rounded">CC 206</span>
                        </div>
                        <div class="text-center my-auto py-1">
                            <i class="fa-solid fa-train text-3xl opacity-90 drop-shadow"></i>
                            <span class="block text-[11px] font-mono font-bold mt-1 tracking-wider">CC 206 13 55</span>
                        </div>
                        <div class="flex justify-between items-center text-[9px] text-blue-100 font-mono">
                            <span>2.250 HP</span>
                            <span>KAI LOGISTIK</span>
                        </div>
                        <div class="absolute -bottom-2.5 left-4 right-4 flex justify-between">
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                            <span class="w-4 h-4 rounded-full bg-slate-400 border-2 border-slate-500 shadow"></span>
                        </div>
                    </div>

                    <div class="w-3 h-2 bg-slate-600 flex-shrink-0"></div>

                    <!-- Flatcars Iteration Track 2 -->
                    <?php foreach ($wagons_outbound as $idx => $wg): ?>
                    <div onclick="inspectWagon('track2', <?= $idx ?>)" class="flex-shrink-0 w-60 bg-slate-800 hover:bg-slate-750 cursor-pointer rounded-xl p-2.5 border-2 border-slate-700 hover:border-blue-400 transition-all shadow-md relative flex flex-col justify-between gap-2 min-h-[132px] group">
                        <div class="flex justify-between items-center gap-2 text-[10px] font-mono text-slate-300">
                            <span class="font-bold text-slate-100 whitespace-nowrap shrink-0"><?= $wg['wagon_no'] ?></span>
                            <span class="text-[8.5px] leading-tight px-1.5 py-0.5 rounded font-bold whitespace-nowrap truncate max-w-[130px] <?= $wg['status_bg'] ?>" title="<?= htmlspecialchars($wg['status']) ?>"><?= $wg['status'] ?></span>
                        </div>
                        <div class="my-auto flex items-center gap-1.5">
                            <?php if (empty($wg['slot_a']) || !is_array($wg['slot_a'])): ?>
                                <div class="w-full border border-dashed border-slate-600 text-slate-400 rounded-lg px-2 py-3 text-center text-[10px] font-mono">
                                    GERBONG KOSONG (SIAP)
                                </div>
                            <?php elseif ($wg['is_40ft']): ?>
                                <div class="w-full <?= $wg['slot_a']['bg'] ?> text-white rounded-lg px-2 py-2 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-xs block truncate"><?= $wg['slot_a']['container'] ?></span>
                                    <div class="flex justify-between items-center text-[9px] text-white/90 font-mono mt-0.5">
                                        <span><?= $wg['slot_a']['iso'] ?></span>
                                        <span><?= $wg['slot_a']['weight'] ?></span>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="w-1/2 <?= $wg['slot_a']['bg'] ?? 'bg-slate-600' ?> text-white rounded-lg p-1.5 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-[10px] block truncate"><?= $wg['slot_a']['container'] ?? '-' ?></span>
                                    <span class="text-[8px] text-white/90 block font-mono"><?= $wg['slot_a']['iso'] ?? '20GP' ?></span>
                                </div>
                                <?php if (!empty($wg['slot_b']) && is_array($wg['slot_b'])): ?>
                                <div class="w-1/2 <?= $wg['slot_b']['bg'] ?? 'bg-slate-600' ?> text-white rounded-lg p-1.5 text-center shadow transition-transform group-hover:scale-95">
                                    <span class="font-mono font-bold text-[10px] block truncate"><?= $wg['slot_b']['container'] ?? '-' ?></span>
                                    <span class="text-[8px] text-white/90 block font-mono"><?= $wg['slot_b']['iso'] ?? '20GP' ?></span>
                                </div>
                                <?php else: ?>
                                <div class="w-1/2 border border-dashed border-slate-600 text-slate-300 rounded-lg p-1.5 text-center text-[9px] font-mono">KOSONG (20ft)</div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <div class="flex justify-between items-center text-[9px] text-slate-300 border-t border-slate-700/80 pt-1.5 pb-0.5 font-mono">
                            <span>PPCW 42t</span>
                            <span class="text-sky-300 font-semibold group-hover:underline">Muat &rarr;</span>
                        </div>
                        <div class="absolute -bottom-2.5 left-3 right-3 flex justify-between">
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                            <span class="w-3.5 h-3.5 rounded-full bg-slate-500 border border-slate-300 shadow"></span>
                        </div>
                    </div>
                    <?php if ($idx < count($wagons_outbound) - 1): ?>
                    <div class="w-2.5 h-1.5 bg-slate-600 flex-shrink-0"></div>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="w-full h-3 border-t-2 border-b-2 border-slate-300 bg-slate-200 flex items-center justify-around opacity-60">
                    <?php for ($i = 0; $i < 30; $i++): ?>
                    <div class="w-1 h-3 bg-amber-900/60"></div>
                    <?php endfor; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- TELEMETRI SENSOR FRAUSCHER AXLE COUNTER DUAL TRACK                      -->
    <!-- ======================================================================= -->
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-6">
        <!-- Frauscher Axle Counter Telemetry & Pulse Simulator (12 cols) -->
        <div class="xl:col-span-12 space-y-4">
            <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-5">
                <div class="flex items-center justify-between border-b border-gray-100 pb-4">
                    <div class="flex items-center space-x-3">
                        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center font-bold text-lg">
                            <i class="fa-solid fa-microchip"></i>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-gray-900">Frauscher Axle Counter RSR180 &amp; ACS2000</h3>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 bg-emerald-100 text-emerald-800 text-[11px] font-bold rounded-full">
                        ONLINE &bull; SIL 4 PASS
                    </span>
                </div>

                <!-- Sensor Diagram & Diagnostics -->
                <div class="bg-slate-50 text-slate-800 rounded-xl p-4 border border-slate-200 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs font-mono">
                        <span class="text-slate-600 font-bold">SENSOR DUAL CHANNEL (TRACK 1 &amp; TRACK 2)</span>
                        <span class="text-emerald-700 font-bold flex items-center">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 mr-1.5 animate-pulse"></span>
                            ACTIVE INTERLOCKING
                        </span>
                    </div>

                    <div class="grid grid-cols-3 gap-3 text-center">
                        <div class="bg-white p-3 rounded-xl border border-slate-200 shadow-2xs">
                            <span class="text-[10px] text-slate-500 block uppercase font-mono font-bold">Total Gandar</span>
                            <span id="axle-count-val" class="text-2xl font-bold font-mono text-emerald-700">252</span>
                            <span class="text-[9px] text-slate-500 block">60 GD + 2 Loco</span>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-slate-200 shadow-2xs">
                            <span class="text-[10px] text-slate-500 block uppercase font-mono font-bold">Kecepatan Langsir</span>
                            <span class="text-2xl font-bold font-mono text-slate-900">12.4</span>
                            <span class="text-[9px] text-slate-500 block">km/jam (Siding)</span>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-slate-200 shadow-2xs">
                            <span class="text-[10px] text-slate-500 block uppercase font-mono font-bold">Arah Gerak</span>
                            <span class="text-sm font-bold font-mono text-orange-600 mt-1 block">DUAL LOOP &harr;</span>
                            <span class="text-[9px] text-slate-500 block">In &amp; Outbound</span>
                        </div>
                    </div>

                    <!-- Pulse Waveform Graphic Animation -->
                    <div class="relative h-12 bg-slate-100 rounded-lg border border-slate-200 overflow-hidden flex items-center px-3 text-slate-700">
                        <div class="text-[10px] font-mono text-slate-500 mr-2 flex-shrink-0">PULSE INDUKTIF DUAL-TRACK:</div>
                        <div id="pulse-indicator" class="flex-1 flex items-center space-x-1 overflow-hidden h-6">
                            <?php for ($pulse_i = 0; $pulse_i < 24; $pulse_i++): ?>
                            <span class="w-1 bg-emerald-500 rounded-full transition-all duration-150" style="height: <?= ($pulse_i % 2 == 0 ? 18 : 6) ?>px;"></span>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- UN/EDIFACT BAPLIE (BAYPLAN / WAGON SLOT ALLOCATION MESSAGE) PANEL       -->
    <!-- ======================================================================= -->
    <div id="baplieSection" class="bg-white rounded-2xl p-4 sm:p-5 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-2.5 border-b border-gray-100 pb-3.5">
            <div>
                <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fa-solid fa-file-code text-[#0170b9]"></i>
                    <span>UN/EDIFACT BAPLIE D.95B</span>
                </h3>
            </div>
            <!-- BAPLIE Switcher & Actions -->
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex flex-wrap items-center bg-slate-100 p-1 rounded-xl text-xs gap-1">
                    <button type="button" onclick="switchBaplieTab('inbound')" id="btnBaplieInbound" class="px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer">
                        <span>BAPLIE Inbound (<?= htmlspecialchars($train_in_short) ?>)</span>
                    </button>
                    <button type="button" onclick="switchBaplieTab('outbound')" id="btnBaplieOutbound" class="px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer">
                        <span>BAPLIE Outbound (<?= htmlspecialchars($train_out_short) ?>)</span>
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <button type="button" onclick="copyBaplieText()" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl text-xs font-bold transition-colors inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer">
                        <i class="fa-regular fa-copy"></i>
                        <span id="copy-baplie-btn-text">Salin BAPLIE</span>
                    </button>
                    <button type="button" onclick="downloadBaplieFile()" class="px-3 py-1.5 bg-[#0170b9] hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition-colors inline-flex items-center gap-1.5 shadow-sm whitespace-nowrap cursor-pointer">
                        <i class="fa-solid fa-download"></i>
                        <span>Unduh File (.edi)</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Raw EDIFACT BAPLIE Block (Inbound vs Outbound High Contrast Dark Terminal) -->
        <div class="relative bg-slate-900 rounded-xl p-4 border border-slate-700 shadow-inner text-slate-200">
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2 mb-2 border-b border-slate-700 text-[11px] font-mono text-slate-300">
                <span id="baplie-buffer-name" class="font-semibold text-slate-200">BUFFER: BAPLIE_KA2518_INBOUND_PRIOK_CIDP.EDI</span>
                <span class="text-emerald-400 font-bold">STANDARD SMDG BAPLIE 2.2 / D.95B</span>
            </div>
            <pre id="baplie-raw-text" class="font-mono text-xs text-emerald-300 leading-relaxed overflow-x-auto whitespace-pre selection:bg-blue-600 selection:text-white max-h-60">UNA:+.? '
UNB+UNOA:2+TANJUNG_PRIOK_TOS+CIDP_RAIL_YMS+20261001:0815+BAP251801'
BGM+BAPLIE+KA2518-INBOUND-20261001+9'
DTM+137:202610011005:203'
TDT+20+KA2518+1++KAILOG:172:20+++CC2061342:103::CC206'
LOC+5+IDTPP:139:6+TANJUNG PRIOK CONTAINER TERMINAL'
LOC+61+IDCKG:139:6+CIDP CIKARANG DRY PORT HUB'
EQD+CN+MSKU9821450+45G1:102:5++2+5'
LOC+147+GD421201:W01:BAY01'
MEA+WT++KGM:31450'
LOC+11+IDCKG:139:6'
EQD+CN+TCKU8291048+22G1:102:5++2+5'
LOC+147+GD421202:W02:BAY01'
MEA+WT++KGM:21500'
LOC+11+IDCKG:139:6'
EQD+CN+EMCU5518200+22G1:102:5++2+5'
LOC+147+GD421202:W02:BAY02'
MEA+WT++KGM:19800'
LOC+11+IDCKG:139:6'
EQD+CN+ONEU6612988+42G1:102:5++2+5'
LOC+147+GD421203:W03:BAY01'
MEA+WT++KGM:28900'
LOC+11+IDCKG:139:6'
EQD+CN+CMAU7234910+45R1:102:5++2+5'
LOC+147+GD421204:W04:BAY01'
MEA+WT++KGM:29100'
LOC+11+IDCKG:139:6'
UNT+22+BAP251801'
UNZ+1+BAP251801'</pre>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL: WAGON INSPECTOR MODAL -->
<!-- ======================================================================= -->
<div id="wagonModal" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4 animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-lg w-full border border-gray-200 shadow-2xl overflow-hidden">
        <div class="bg-[#0170b9] text-white px-6 py-4 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <i class="fa-solid fa-train text-blue-300"></i>
                <h3 id="modal-wagon-title" class="font-bold text-sm">Inspeksi Gerbong Datar</h3>
            </div>
            <button onclick="closeWagonModal()" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition-colors">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="p-6 space-y-4 text-xs">
            <div class="grid grid-cols-2 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200">
                <div>
                    <span class="text-gray-500 font-bold block">Tipe Gerbong</span>
                    <span id="modal-wagon-type" class="font-mono font-bold text-gray-900">PPCW 42t</span>
                </div>
                <div>
                    <span class="text-gray-500 font-bold block">Status Transshipment</span>
                    <span id="modal-wagon-status" class="font-bold text-emerald-700">LIFTED</span>
                </div>
            </div>

            <div id="modal-container-details" class="space-y-2">
                <!-- Dynamically filled by inspectWagon() -->
            </div>

            <div class="pt-2 flex flex-wrap justify-end gap-2 border-t border-gray-100">
                <button type="button" onclick="closeWagonModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs transition-colors cursor-pointer">
                    Tutup
                </button>
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-4 py-2 bg-[#0170b9] hover:bg-[#004b87] text-white font-bold rounded-xl text-xs transition-colors inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-dolly"></i><span>Eksekusi Alat Berat (WO) &rarr;</span>
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- JAVASCRIPT LOGIC INTERMODAL -->
<!-- ======================================================================= -->
<script>
var wagonsInbound = <?= json_encode($wagons_inbound) ?>;
var wagonsOutbound = <?= json_encode($wagons_outbound) ?>;
var railLiveState = <?= json_encode(['inOnTrack' => $inOnTrack, 'outOnTrack' => $outOnTrack, 'inCode' => $train_in_short, 'outCode' => $train_out_short, 'inTeu' => $train_inbound_teu, 'outTeu' => $train_outbound_teu]) ?>;

const baplieInboundData = `UNA:+.? '
UNB+UNOA:2+TANJUNG_PRIOK_TOS+CIDP_RAIL_YMS+20261001:0815+BAP251801'
BGM+BAPLIE+KA2518-INBOUND-20261001+9'
DTM+137:202610011005:203'
TDT+20+KA2518+1++KAILOG:172:20+++CC2061342:103::CC206'
LOC+5+IDTPP:139:6+TANJUNG PRIOK CONTAINER TERMINAL'
LOC+61+IDCKG:139:6+CIDP CIKARANG DRY PORT HUB'
EQD+CN+MSKU9821450+45G1:102:5++2+5'
LOC+147+GD421201:W01:BAY01'
MEA+WT++KGM:31450'
LOC+11+IDCKG:139:6'
EQD+CN+TCKU8291048+22G1:102:5++2+5'
LOC+147+GD421202:W02:BAY01'
MEA+WT++KGM:21500'
LOC+11+IDCKG:139:6'
EQD+CN+EMCU5518200+22G1:102:5++2+5'
LOC+147+GD421202:W02:BAY02'
MEA+WT++KGM:19800'
LOC+11+IDCKG:139:6'
EQD+CN+ONEU6612988+42G1:102:5++2+5'
LOC+147+GD421203:W03:BAY01'
MEA+WT++KGM:28900'
LOC+11+IDCKG:139:6'
EQD+CN+CMAU7234910+45R1:102:5++2+5'
LOC+147+GD421204:W04:BAY01'
MEA+WT++KGM:29100'
LOC+11+IDCKG:139:6'
UNT+22+BAP251801'
UNZ+1+BAP251801'`;

const baplieOutboundData = `UNA:+.? '
UNB+UNOA:2+CIDP_RAIL_YMS+TANJUNG_PRIOK_TOS+20261001:1330+BAP251901'
BGM+BAPLIE+KA2519-OUTBOUND-20261001+9'
DTM+137:202610011520:203'
TDT+20+KA2519+1++KAILOG:172:20+++CC2061355:103::CC206'
LOC+5+IDCKG:139:6+CIDP CIKARANG DRY PORT HUB'
LOC+61+IDTPP:139:6+TANJUNG PRIOK CONTAINER TERMINAL'
EQD+CN+SEGU1982731+45G1:102:5++2+5'
LOC+147+GD421411:W01:BAY01'
MEA+WT++KGM:26850'
LOC+11+USLAX:139:6'
EQD+CN+TEMU4910285+22G1:102:5++2+5'
LOC+147+GD421412:W02:BAY01'
MEA+WT++KGM:18400'
LOC+11+JPTYO:139:6'
EQD+CN+MEDU7731902+22G1:102:5++2+5'
LOC+147+GD421412:W02:BAY02'
MEA+WT++KGM:22100'
LOC+11+AUSYD:139:6'
EQD+CN+HASU8820194+45R1:102:5++2+5'
LOC+147+GD421413:W03:BAY01'
MEA+WT++KGM:27900'
LOC+11+NLRTM:139:6'
EQD+CN+TLLU5529103+45G1:102:5++2+5'
LOC+147+GD421414:W04:BAY01'
MEA+WT++KGM:29300'
LOC+11+SGSIN:139:6'
UNT+22+BAP251901'
UNZ+1+BAP251901'`;

let activeBaplieTab = 'inbound';

// Switch Wagon View between Track 1 (Inbound) and Track 2 (Outbound)
function switchWagonTrack(track) {
    if (window._cidpIntermodalSync) window._cidpIntermodalSync.wagonTrack = track || 'track1';
    const v1 = document.getElementById('wagonTrack1View');
    const v2 = document.getElementById('wagonTrack2View');
    const btn1 = document.getElementById('btnWagonTrk1');
    const btn2 = document.getElementById('btnWagonTrk2');

    if (track === 'track1') {
        if (v1) v1.classList.remove('hidden');
        if (v2) v2.classList.add('hidden');
        if (btn1) {
            btn1.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1.5 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer";
        }
        if (btn2) {
            btn2.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1.5 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer";
        }
    } else {
        if (v1) v1.classList.add('hidden');
        if (v2) v2.classList.remove('hidden');
        if (btn1) {
            btn1.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1.5 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer";
        }
        if (btn2) {
            btn2.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1.5 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer";
        }
    }
}

window.syncRailOpButtons = function() {};

// Inspect Wagon Modal
function inspectWagon(track, idx) {
    const list = track === 'track1' ? wagonsInbound : wagonsOutbound;
    const wg = list[idx];
    if (!wg) return;

    document.getElementById('modal-wagon-title').textContent = `Inspeksi ${wg.wagon_no} (${wg.type}) — ${wg.direction}`;
    document.getElementById('modal-wagon-type').textContent = `${wg.type} • ${wg.direction}`;
    document.getElementById('modal-wagon-status').textContent = wg.status;

    const containerBox = document.getElementById('modal-container-details');
    let html = '';

    if (!wg.slot_a) {
        html = `
            <div class="bg-slate-50 border border-slate-200 p-4 rounded-xl text-center space-y-1">
                <div class="font-mono font-bold text-sm text-slate-700">${wg.wagon_no} &bull; ${wg.status}</div>
                <div class="text-xs text-slate-500">Gerbong datar kosong (siap muat).</div>
            </div>
        `;
    } else if (wg.is_40ft) {
        html = `
            <div class="bg-blue-50 border border-blue-200 p-3.5 rounded-xl space-y-1.5">
                <div class="flex justify-between items-center">
                    <span class="text-[10px] font-bold uppercase text-blue-700">Slot 40ft (Full Bed)</span>
                    <span class="font-mono text-[10px] bg-blue-200 text-blue-900 px-1.5 py-0.5 rounded font-bold">${wg.slot_a.iso}</span>
                </div>
                <div class="font-mono font-bold text-sm text-gray-900">${wg.slot_a.container}</div>
                <div class="text-[11px] text-gray-600">Muatan: <b>${wg.slot_a.type}</b> &bull; Berat: <b>${wg.slot_a.weight}</b></div>
                <div class="text-[11px] text-gray-600">Pelabuhan: <b class="text-blue-800">${wg.slot_a.pod}</b></div>
                <div class="text-[10.5px] text-gray-500 pt-1 border-t border-blue-100">Shipper / Forwarder: <b>${wg.slot_a.shipper}</b></div>
            </div>
        `;
    } else {
        html = `
            <div class="space-y-2">
                <div class="bg-sky-50 border border-sky-200 p-3 rounded-xl space-y-1">
                    <div class="flex justify-between items-center">
                        <span class="text-[10px] font-bold uppercase text-sky-700">Slot A (20ft Front)</span>
                        <span class="font-mono text-[10px] bg-sky-200 text-sky-900 px-1.5 py-0.5 rounded font-bold">${wg.slot_a.iso}</span>
                    </div>
                    <div class="font-mono font-bold text-sm text-gray-900">${wg.slot_a.container}</div>
                    <div class="text-[11px] text-gray-600">Muatan: <b>${wg.slot_a.type}</b> &bull; Berat: <b>${wg.slot_a.weight}</b></div>
                    <div class="text-[11px] text-gray-600">Pelabuhan: <b class="text-sky-800">${wg.slot_a.pod}</b></div>
                    <div class="text-[10.5px] text-gray-500 pt-1 border-t border-sky-100">Shipper: <b>${wg.slot_a.shipper}</b></div>
                </div>
                ${wg.slot_b ? `
                <div class="bg-indigo-50 border border-indigo-200 p-3 rounded-xl space-y-1">
                    <div class="flex justify-between items-center">
                        <span class="text-[10px] font-bold uppercase text-indigo-700">Slot B (20ft Rear)</span>
                        <span class="font-mono text-[10px] bg-indigo-200 text-indigo-900 px-1.5 py-0.5 rounded font-bold">${wg.slot_b.iso}</span>
                    </div>
                    <div class="font-mono font-bold text-sm text-gray-900">${wg.slot_b.container}</div>
                    <div class="text-[11px] text-gray-600">Muatan: <b>${wg.slot_b.type}</b> &bull; Berat: <b>${wg.slot_b.weight}</b></div>
                    <div class="text-[11px] text-gray-600">Pelabuhan: <b class="text-indigo-800">${wg.slot_b.pod}</b></div>
                    <div class="text-[10.5px] text-gray-500 pt-1 border-t border-indigo-100">Shipper: <b>${wg.slot_b.shipper}</b></div>
                </div>` : ''}
            </div>
        `;
    }

    containerBox.innerHTML = html;
    document.getElementById('wagonModal').classList.remove('hidden');
}

function closeWagonModal() {
    document.getElementById('wagonModal').classList.add('hidden');
}

function showRailToast(msg, type = 'info') {
    if (typeof window.cidpToast === 'function') {
        window.cidpToast('Info Rel Intermodal', msg, type || 'info');
    } else {
        console.info('[RailSiding]', type, msg);
    }
}

// BAPLIE Functions
function switchBaplieTab(mode) {
    activeBaplieTab = mode;
    if (window._cidpIntermodalSync) window._cidpIntermodalSync.baplieTab = mode || 'inbound';
    const btnIn = document.getElementById('btnBaplieInbound');
    const btnOut = document.getElementById('btnBaplieOutbound');
    const preText = document.getElementById('baplie-raw-text');
    const bufName = document.getElementById('baplie-buffer-name');

    if (mode === 'inbound') {
        if (btnIn) btnIn.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer";
        if (btnOut) btnOut.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer";
        if (preText) preText.textContent = baplieInboundData;
        if (bufName) bufName.textContent = "BUFFER: BAPLIE_KA2518_INBOUND_PRIOK_CIDP.EDI";
    } else {
        if (btnIn) btnIn.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:text-gray-900 whitespace-nowrap cursor-pointer";
        if (btnOut) btnOut.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer";
        if (preText) preText.textContent = baplieOutboundData;
        if (bufName) bufName.textContent = "BUFFER: BAPLIE_KA2519_OUTBOUND_CIDP_PRIOK.EDI";
    }
}

function copyBaplieText() {
    const text = document.getElementById('baplie-raw-text').textContent;
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(() => {
            const btn = document.getElementById('copy-baplie-btn-text');
            if (btn) {
                btn.textContent = "Tersalin!";
                setTimeout(() => btn.textContent = "Salin BAPLIE", 2000);
            }
            showRailToast("Manifest UN/EDIFACT BAPLIE D.95B berhasil disalin ke clipboard.", "success");
        }).catch(() => {
            showRailToast("Manifest BAPLIE ditampilkan pada terminal EDIFACT di bawah — gunakan Unduh File (.edi) bila perlu.", "info");
        });
    } else {
        const range = document.createRange();
        const pre = document.getElementById('baplie-raw-text');
        if (pre) {
            range.selectNodeContents(pre);
            const sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            try { document.execCommand('copy'); } catch (_) {}
            sel.removeAllRanges();
        }
        showRailToast("Manifest UN/EDIFACT BAPLIE siap digunakan dari buffer terminal EDI.", "success");
    }
}

function downloadBaplieFile() {
    const text = document.getElementById('baplie-raw-text').textContent;
    const filename = activeBaplieTab === 'inbound' ? "BAPLIE_KA2518_INBOUND_CIDP.edi" : "BAPLIE_KA2519_OUTBOUND_PRIOK.edi";
    const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
}

function openBaplieModal() {
    const target = document.getElementById('baplieSection') || document.getElementById('baplie-raw-text');
    if (target) {
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

// =======================================================================
// GIS CORRIDOR TRACKER LOGIC (LEAFLET.JS) — 2-ARAH SHUTTLE SIMULATOR
// =======================================================================
let corridorMap = null;
let corridorMapResizeObserver = null;
let railLayerGroup = null;
let roadLayerGroup = null;
let trainMarkerInbound = null;
let trainMarkerOutbound = null;
let trainAnimInterval = null;
let isTrainPlaying = false;
let corridorMode = 'both'; // 'both' | 'inbound' | 'outbound'
let hudActiveTrain = 'inbound'; // 'inbound' | 'outbound'

let currentStepInbound = 0;
let currentStepOutbound = 0;
let interpolatedStepsInbound = [];
let interpolatedStepsOutbound = [];

// Waypoints Geospasial Lintas Rel KA Barang Daop 1 (Tj. Priok - CIDP Cikarang Hub 35 Ha)
const railCorridorPoints = [
    { lat: -6.1042, lng: 106.8856, name: "Pelabuhan Tanjung Priok (JICT)", km: 0.0, speed: 30, desc: "Quay Crane & Dermaga Petikemas Ekspor-Impor Internasional" },
    { lat: -6.1158, lng: 106.8887, name: "Stasiun Pasoso (Freight Terminal)", km: 1.5, speed: 35, desc: "Marshalling Yard Petikemas Daop 1 & Gate Rel Pelabuhan" },
    { lat: -6.1105, lng: 106.8809, name: "Stasiun Tanjung Priuk", km: 2.8, speed: 40, desc: "Emplasemen Utama KA Daop 1" },
    { lat: -6.1328, lng: 106.8523, name: "Ancol - Kampung Bandan", km: 7.2, speed: 50, desc: "Lintas Lingkar Rel Daop 1" },
    { lat: -6.1620, lng: 106.8450, name: "Kemayoran", km: 9.8, speed: 55, desc: "Koridor Lintas Tengah" },
    { lat: -6.1751, lng: 106.8451, name: "Stasiun Pasar Senen", km: 12.0, speed: 50, desc: "Lintas Utama Timur Daop 1" },
    { lat: -6.2151, lng: 106.8704, name: "Stasiun Jatinegara (KM 11.8)", km: 17.5, speed: 60, desc: "Percabangan Strategis Jalur Pantura & Lintas Selatan" },
    { lat: -6.2135, lng: 106.8998, name: "Stasiun Klender", km: 21.0, speed: 70, desc: "Double-Double Track (DDT) Paket B" },
    { lat: -6.2198, lng: 106.9532, name: "Stasiun Cakung", km: 27.2, speed: 75, desc: "Batas Wilayah Administrasi DKI Jakarta - Jawa Barat" },
    { lat: -6.2241, lng: 106.9793, name: "Stasiun Kranji", km: 30.5, speed: 75, desc: "Koridor Laju Aglomerasi Kota Bekasi" },
    { lat: -6.2361, lng: 107.0002, name: "Stasiun Bekasi (KM 33.0)", km: 33.0, speed: 70, desc: "Simpul Transit & Stasiun Sentral Kota Bekasi" },
    { lat: -6.2608, lng: 107.0601, name: "Stasiun Tambun", km: 40.2, speed: 75, desc: "Lintas Kecepatan Tinggi KA Logistik" },
    { lat: -6.2642, lng: 107.0988, name: "Stasiun Cibitung", km: 45.0, speed: 70, desc: "Koridor Kawasan Industri Logistik MM2100" },
    { lat: -6.2553, lng: 107.1472, name: "Stasiun Cikarang", km: 50.4, speed: 60, desc: "Stasiun Hub Industri Terbesar Kabupaten Bekasi" },
    { lat: -6.2818, lng: 107.1729, name: "Stasiun Lemahabang (Spur Junction)", km: 53.6, speed: 40, desc: "Percabangan Jalur Rel Khusus (Spur Line) Menuju CIDP" },
    { lat: -6.2731, lng: 107.1652, name: "CIDP Hub Rail Siding Track-01/02", km: 54.8, speed: 20, desc: "Terminal Intermodal 35 Ha, Dual Track 450m, Bea Cukai Terpadu" }
];

// Rute Tol Jakarta - Cikampek
const roadCorridorCoords = [
    [-6.1042, 106.8856],
    [-6.1265, 106.8912],
    [-6.1820, 106.8760],
    [-6.2415, 106.8722],
    [-6.2450, 106.9050],
    [-6.2512, 106.9421],
    [-6.2482, 106.9891],
    [-6.2570, 107.0420],
    [-6.2680, 107.0930],
    [-6.2890, 107.1250],
    [-6.3101, 107.1352],
    [-6.2950, 107.1550],
    [-6.2731, 107.1652]
];

// Generate Interpolated Sub-steps
function generateInterpolatedPaths() {
    interpolatedStepsInbound = [];
    const stepsPerSegment = 16;
    for (let i = 0; i < railCorridorPoints.length - 1; i++) {
        const p1 = railCorridorPoints[i];
        const p2 = railCorridorPoints[i + 1];
        for (let j = 0; j < stepsPerSegment; j++) {
            const frac = j / stepsPerSegment;
            interpolatedStepsInbound.push({
                lat: p1.lat + (p2.lat - p1.lat) * frac,
                lng: p1.lng + (p2.lng - p1.lng) * frac,
                km: p1.km + (p2.km - p1.km) * frac,
                speed: Math.round(p1.speed + (p2.speed - p1.speed) * frac),
                name: frac < 0.5 ? p1.name : p2.name,
                direction: 'INBOUND (Priok &rarr; CIDP)'
            });
        }
    }
    const lastP = railCorridorPoints[railCorridorPoints.length - 1];
    interpolatedStepsInbound.push({
        lat: lastP.lat,
        lng: lastP.lng,
        km: lastP.km,
        speed: lastP.speed,
        name: lastP.name,
        direction: 'INBOUND (Priok &rarr; CIDP)'
    });

    // Outbound path is reverse of inbound path with km relative to CIDP
    interpolatedStepsOutbound = [];
    for (let i = interpolatedStepsInbound.length - 1; i >= 0; i--) {
        const p = interpolatedStepsInbound[i];
        interpolatedStepsOutbound.push({
            lat: p.lat,
            lng: p.lng,
            km: 54.8 - p.km,
            speed: p.speed,
            name: p.name,
            direction: 'OUTBOUND (CIDP &rarr; Priok)'
        });
    }
}

// Basemap Vektor Jabodetabek-Cikarang bawaan (di pane zIndex 150 agar otomatis tertutup saat tile asli tampil)
function addOfflineCorridorGeoLayer(map) {
    if (!map.getPane('offlineGeoBasePane')) {
        const gp = map.createPane('offlineGeoBasePane');
        gp.style.zIndex = '150';
        gp.style.pointerEvents = 'none';
    }
    if (!map.getPane('offlineGeoBaseLblPane')) {
        const gl = map.createPane('offlineGeoBaseLblPane');
        gl.style.zIndex = '155';
        gl.style.pointerEvents = 'none';
    }
    const baseGroup = L.layerGroup().addTo(map);
    // Perairan Teluk Jakarta & Laut Jawa (Utara Garis Pantai -6.10..-6.03)
    L.polygon([
        [-5.85, 106.50], [-5.85, 107.45], [-6.06, 107.45],
        [-6.095, 107.18], [-6.102, 107.01], [-6.092, 106.89],
        [-6.104, 106.82], [-6.098, 106.68], [-6.06, 106.50]
    ], {
        pane: 'offlineGeoBasePane',
        color: '#93c5fd', weight: 1.5, opacity: 0.85,
        fillColor: '#dbeafe', fillOpacity: 0.72, interactive: false
    }).addTo(baseGroup);

    // Zona Wilayah Daratan DKI Jakarta - Bekasi - Cikarang
    const zones = [
        { name: 'JAKARTA UTARA & PELABUHAN', coords: [[-6.095, 106.76], [-6.095, 106.95], [-6.165, 106.95], [-6.165, 106.76]], fill: '#f1f5f9', labelAt: [-6.130, 106.815] },
        { name: 'DKI JAKARTA PUSAT / TIMUR', coords: [[-6.165, 106.76], [-6.165, 106.95], [-6.275, 106.95], [-6.275, 106.76]], fill: '#f8fafc', labelAt: [-6.205, 106.825] },
        { name: 'KOTA BEKASI', coords: [[-6.185, 106.95], [-6.185, 107.055], [-6.310, 107.055], [-6.310, 106.95]], fill: '#f1f5f9', labelAt: [-6.278, 106.995] },
        { name: 'KAB. BEKASI & KAWASAN INDUSTRI CIKARANG', coords: [[-6.185, 107.055], [-6.185, 107.28], [-6.345, 107.28], [-6.345, 107.055]], fill: '#ecfdf5', labelAt: [-6.225, 107.145] }
    ];
    zones.forEach(z => {
        L.polygon(z.coords, {
            pane: 'offlineGeoBasePane',
            color: '#cbd5e1', weight: 1, dashArray: '4, 4',
            fillColor: z.fill, fillOpacity: 0.65, interactive: false
        }).addTo(baseGroup);
        L.marker(z.labelAt, {
            pane: 'offlineGeoBaseLblPane',
            interactive: false,
            icon: L.divIcon({
                className: 'gis-region-lbl',
                html: `<div style="font:700 9px/1.1 'Plus Jakarta Sans',sans-serif;color:#64748b;letter-spacing:.08em;white-space:nowrap;opacity:.8;pointer-events:none;">${z.name}</div>`,
                iconSize: [120, 14], iconAnchor: [60, 7]
            })
        }).addTo(baseGroup);
    });
    return baseGroup;
}

// Tile loader dengan fallback otomatis + timeout watchdog 3.5 detik (OSM -> CartoDB -> ESRI -> Vektor Lokal)
function attachResilientTileLayer(map) {
    const badgeEl = document.getElementById('gisBasemapBadge');
    const providers = [
        {
            name: 'Leaflet.js + OpenStreetMap',
            url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
            opts: { maxZoom: 18, subdomains: ['a', 'b', 'c'], referrerPolicy: 'strict-origin-when-cross-origin' }
        },
        {
            name: 'Leaflet.js + CartoDB Voyager',
            url: 'https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png',
            opts: { maxZoom: 19, subdomains: ['a', 'b', 'c', 'd'] }
        },
        {
            name: 'Leaflet.js + ESRI Street Map',
            url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
            opts: { maxZoom: 18 }
        }
    ];
    let providerIdx = 0;
    let activeTileLayer = null;
    let watchdogTimer = null;

    function mountProvider(idx) {
        if (watchdogTimer) { clearTimeout(watchdogTimer); watchdogTimer = null; }
        if (activeTileLayer) {
            try { map.removeLayer(activeTileLayer); } catch (_) {}
            activeTileLayer = null;
        }
        if (idx >= providers.length) {
            if (badgeEl) badgeEl.textContent = 'Leaflet.js + Vektor Koridor Lokal';
            const lblP = map.getPane('offlineGeoBaseLblPane');
            if (lblP) lblP.style.opacity = '1';
            return;
        }
        const cfg = providers[idx];
        let loadedAny = false;
        let errCount = 0;
        let switched = false;
        if (badgeEl) badgeEl.textContent = cfg.name;

        const layer = L.tileLayer(cfg.url, cfg.opts);
        const triggerFallback = () => {
            if (switched) return;
            switched = true;
            providerIdx = idx + 1;
            mountProvider(providerIdx);
        };
        layer.on('tileload', () => {
            loadedAny = true;
            if (watchdogTimer) { clearTimeout(watchdogTimer); watchdogTimer = null; }
            const lblP = map.getPane('offlineGeoBaseLblPane');
            if (lblP) lblP.style.opacity = '0';
        });
        layer.on('tileerror', () => {
            errCount++;
            if (!loadedAny && errCount >= 3) triggerFallback();
        });
        watchdogTimer = setTimeout(() => {
            if (!loadedAny) triggerFallback();
        }, 3500);
        layer.addTo(map);
        activeTileLayer = layer;
    }

    mountProvider(0);
}

// Inisialisasi Peta GIS Intermodal Leaflet
function destroyCorridorGisMap() {
    if (trainAnimInterval) {
        clearInterval(trainAnimInterval);
        trainAnimInterval = null;
    }
    isTrainPlaying = false;
    if (corridorMapResizeObserver) {
        try { corridorMapResizeObserver.disconnect(); } catch (_) {}
        corridorMapResizeObserver = null;
    }
    if (corridorMap) {
        try { corridorMap.remove(); } catch (_) {}
        corridorMap = null;
    }
    railLayerGroup = null;
    roadLayerGroup = null;
    trainMarkerInbound = null;
    trainMarkerOutbound = null;
}

function getRailLiveStateSafe() {
    return window.railLiveState || {
        inOnTrack: <?= json_encode($inOnTrack) ?>,
        outOnTrack: <?= json_encode($outOnTrack) ?>,
        inCode: <?= json_encode($train_in_short) ?>,
        outCode: <?= json_encode($train_out_short) ?>,
        inTeu: <?= (int)$train_inbound_teu ?>,
        outTeu: <?= (int)$train_outbound_teu ?>
    };
}

function initCorridorGisMap() {
    const mapContainer = document.getElementById('corridorGisMap');
    if (!mapContainer) return;
    if (corridorMap) {
        try {
            if (corridorMap.getContainer() === mapContainer) return;
        } catch (_) {}
        destroyCorridorGisMap();
    }
    if (typeof L === 'undefined' || typeof L.map !== 'function') {
        setTimeout(initCorridorGisMap, 120);
        return;
    }

    try {
        if (!mapContainer.style.height || mapContainer.clientHeight < 100) {
            mapContainer.style.height = '480px';
            mapContainer.style.width = '100%';
        }
        generateInterpolatedPaths();

        corridorMap = L.map('corridorGisMap', {
            zoomControl: false,
            attributionControl: false
        }).setView([-6.20, 107.03], 11);

        L.control.zoom({ position: 'bottomright' }).addTo(corridorMap);

        // Layer vektor wilayah Jabodetabek-Cikarang permanen + basemap tile multi-provider
        addOfflineCorridorGeoLayer(corridorMap);
        attachResilientTileLayer(corridorMap);

    railLayerGroup = L.layerGroup().addTo(corridorMap);
    roadLayerGroup = L.layerGroup().addTo(corridorMap);

    // Icons
    const priokIcon = L.divIcon({
        className: 'custom-gis-pin',
        html: `
            <div class="relative flex items-center justify-center pointer-events-auto">
                <span class="absolute w-8 h-8 rounded-full bg-blue-500/30 animate-ping"></span>
                <div class="w-8 h-8 rounded-full bg-[#004b87] border-2 border-white shadow-lg flex items-center justify-center text-white text-xs font-bold">
                    <i class="fa-solid fa-anchor"></i>
                </div>
                <div class="absolute -bottom-6 left-1/2 -translate-x-1/2 whitespace-nowrap bg-white/95 px-2 py-0.5 rounded shadow text-[10px] font-bold text-[#004b87] border border-blue-100">
                    Tj. Priok (Pasoso/JICT)
                </div>
            </div>
        `,
        iconSize: [32, 32],
        iconAnchor: [16, 16]
    });

    const cidpIcon = L.divIcon({
        className: 'custom-gis-pin',
        html: `
            <div class="relative flex items-center justify-center pointer-events-auto">
                <span class="absolute w-10 h-10 rounded-full bg-emerald-500/40 animate-ping"></span>
                <div class="w-9 h-9 rounded-full bg-emerald-600 border-2 border-white shadow-xl flex items-center justify-center text-white text-sm font-bold">
                    <i class="fa-solid fa-warehouse"></i>
                </div>
                <div class="absolute -bottom-6 left-1/2 -translate-x-1/2 whitespace-nowrap bg-emerald-900 text-white px-2 py-0.5 rounded shadow text-[10px] font-bold border border-emerald-400">
                    CIDP Hub (35 Ha)
                </div>
            </div>
        `,
        iconSize: [36, 36],
        iconAnchor: [18, 18]
    });

    function createStationIcon(label, code, align = 'bottom') {
        const posCls = align === 'right'
            ? 'top-1/2 -translate-y-1/2 left-7'
            : (align === 'top' ? '-top-5 left-1/2 -translate-x-1/2' : '-bottom-5 left-1/2 -translate-x-1/2');
        return L.divIcon({
            className: 'custom-gis-pin',
            html: `
                <div class="relative flex items-center justify-center pointer-events-auto">
                    <div class="w-6 h-6 rounded-full bg-white border-2 border-[#0170b9] shadow flex items-center justify-center text-[#0170b9] text-[9px] font-bold">
                        ${code}
                    </div>
                    <div class="absolute ${posCls} whitespace-nowrap bg-white/95 px-1.5 py-0.5 rounded shadow-xs text-[9px] font-semibold text-gray-800 border border-gray-200">
                        ${label}
                    </div>
                </div>
            `,
            iconSize: [24, 24],
            iconAnchor: [12, 12]
        });
    }

    const cikunirIcon = L.divIcon({
        className: 'custom-gis-pin',
        html: `
            <div class="relative flex items-center justify-center pointer-events-auto">
                <span class="absolute w-7 h-7 rounded-full bg-amber-500/30 animate-pulse"></span>
                <div class="w-7 h-7 rounded-full bg-amber-500 border-2 border-white shadow flex items-center justify-center text-white text-xs font-bold">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <div class="absolute -bottom-5 left-1/2 -translate-x-1/2 whitespace-nowrap bg-amber-100 text-amber-900 px-1.5 py-0.5 rounded shadow text-[9px] font-bold border border-amber-300">
                    Macet Cikunir (Delay 3 Jam)
                </div>
            </div>
        `,
        iconSize: [28, 28],
        iconAnchor: [14, 14]
    });

    // Inbound Train Marker (Amber/Orange)
    const trainInboundIcon = L.divIcon({
        className: 'custom-gis-pin',
        html: `
            <div class="relative flex items-center justify-center pointer-events-auto">
                <div class="train-radar-pulse"></div>
                <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-amber-600 via-orange-500 to-amber-400 border-2 border-white shadow-xl flex items-center justify-center text-white text-sm z-10">
                    <i class="fa-solid fa-train"></i>
                </div>
                <div class="absolute -top-7 left-1/2 -translate-x-1/2 whitespace-nowrap bg-white/95 text-amber-700 border border-amber-300 shadow-sm px-2 py-0.5 rounded-full shadow text-[10px] font-mono font-bold border border-amber-500/50 z-20 flex items-center space-x-1">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>
                    <span>KA 2518 [Inbound]</span>
                </div>
            </div>
        `,
        iconSize: [36, 36],
        iconAnchor: [18, 18]
    });

    // Outbound Train Marker (Blue/Emerald)
    const trainOutboundIcon = L.divIcon({
        className: 'custom-gis-pin',
        html: `
            <div class="relative flex items-center justify-center pointer-events-auto">
                <div class="absolute w-full h-full rounded-full bg-blue-500/40 animate-ping"></div>
                <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-blue-700 via-sky-600 to-blue-500 border-2 border-white shadow-xl flex items-center justify-center text-white text-sm z-10">
                    <i class="fa-solid fa-train-subway"></i>
                </div>
                <div class="absolute -top-7 left-1/2 -translate-x-1/2 whitespace-nowrap bg-white/95 text-sky-700 border border-sky-300 shadow-sm px-2 py-0.5 rounded-full shadow text-[10px] font-mono font-bold border border-sky-500/50 z-20 flex items-center space-x-1">
                    <span class="w-1.5 h-1.5 rounded-full bg-blue-400 animate-ping"></span>
                    <span>KA 2519 [Outbound]</span>
                </div>
            </div>
        `,
        iconSize: [36, 36],
        iconAnchor: [18, 18]
    });

    // Polyline tracks
    const railCoords = railCorridorPoints.map(p => [p.lat, p.lng]);
    L.polyline(railCoords, { color: '#0170b9', weight: 6, opacity: 0.85 }).addTo(railLayerGroup);
    L.polyline(railCoords, { color: '#38bdf8', weight: 3.5, opacity: 0.95, dashArray: '8, 8' }).addTo(railLayerGroup);

    L.polyline(roadCorridorCoords, { color: '#f59e0b', weight: 4, opacity: 0.75, dashArray: '6, 6' }).addTo(roadLayerGroup);

    // Priok Marker
    const pPriok = railCorridorPoints[0];
    L.marker([pPriok.lat, pPriok.lng], { icon: priokIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs">
                <span class="px-2 py-0.5 bg-blue-100 text-blue-800 rounded font-bold text-[10px]">ORIGIN / DESTINATION PORT</span>
                <h4 class="font-bold text-gray-900 text-sm mt-1">${pPriok.name}</h4>
                <p class="text-gray-600">${pPriok.desc}</p>
                <div class="text-[11px] text-gray-500 pt-1 border-t border-gray-100">
                    Gate Rel: <b>Stasiun Pasoso</b> &bull; Kapasitas: <b>7,2 Juta TEU/thn</b>
                </div>
            </div>
        `)
        .addTo(railLayerGroup);

    // CIDP Marker
    const pCidp = railCorridorPoints[railCorridorPoints.length - 1];
    L.marker([pCidp.lat, pCidp.lng], { icon: cidpIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs">
                <span class="px-2 py-0.5 bg-emerald-100 text-emerald-800 rounded font-bold text-[10px]">CIDP DRY PORT HUB (35 HA)</span>
                <h4 class="font-bold text-gray-900 text-sm mt-1">${pCidp.name}</h4>
                <p class="text-gray-600">${pCidp.desc}</p>
                <div class="text-[11px] text-gray-500 pt-1 border-t border-gray-100">
                    Dual Siding Track: <b>Track-01 (Impor) &amp; Track-02 (Ekspor)</b> &bull; Sensor: <b>Frauscher 252 As</b>
                </div>
            </div>
        `)
        .addTo(railLayerGroup);

    // Stasiun Antara (offset label untuk PSO & LBH agar tidak bertumpukan dengan terminal utama)
    const stations = [
        { idx: 1, code: "PSO", label: "Pasoso", align: "right" },
        { idx: 6, code: "JNG", label: "Jatinegara", align: "bottom" },
        { idx: 10, code: "BKS", label: "Bekasi", align: "top" },
        { idx: 14, code: "LBH", label: "Lemahabang", align: "right" }
    ];
    stations.forEach(st => {
        const pt = railCorridorPoints[st.idx];
        L.marker([pt.lat, pt.lng], { icon: createStationIcon(st.label, st.code, st.align) })
            .bindPopup(`
                <div class="p-1 space-y-1 text-xs">
                    <span class="px-1.5 py-0.5 bg-slate-100 text-slate-800 rounded font-mono font-bold text-[10px]">STASIUN DAOP 1</span>
                    <h4 class="font-bold text-gray-900 mt-1">${pt.name}</h4>
                    <p class="text-gray-600 text-[11px]">${pt.desc}</p>
                    <div class="text-[10px] text-blue-600 font-mono">KM ${pt.km.toFixed(1)} dari Priok</div>
                </div>
            `)
            .addTo(railLayerGroup);
    });

    // Cikunir
    L.marker([-6.2512, 106.9421], { icon: cikunirIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs">
                <span class="px-2 py-0.5 bg-amber-100 text-amber-800 rounded font-bold text-[10px]">ROAD BOTTLENECK</span>
                <h4 class="font-bold text-gray-900 text-sm mt-1">Simpang Susun Cikunir (Tol Jkt-Cikampek)</h4>
                <p class="text-gray-600">Titik kemacetan kronis harian antrean truk kontainer menuju Pelabuhan. Rata-rata delay 2,5 - 4 jam.</p>
                <div class="text-[11px] text-emerald-700 font-bold pt-1 border-t border-gray-100">
                    Solusi Intermodal: Kereta api barang memangkas dwell time dan bebas macet jalan raya.
                </div>
            </div>
        `)
        .addTo(roadLayerGroup);

    // Status nyata keberadaan kereta di siding Track-01 & Track-02
    const RAIL_LIVE_STATE = getRailLiveStateSafe();

    // Position KA 2518 Marker (Inbound): tampil di CIDP hanya jika sudah Datang (Track-01 aktif)
    const startIn = RAIL_LIVE_STATE.inOnTrack
        ? interpolatedStepsInbound[interpolatedStepsInbound.length - 1]
        : interpolatedStepsInbound[0];
    trainMarkerInbound = L.marker([startIn.lat, startIn.lng], { icon: trainInboundIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs font-sans">
                <div class="flex items-center space-x-1.5">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span class="font-mono font-bold text-gray-900">${RAIL_LIVE_STATE.inCode} (Inbound Impor ex-Priok)</span>
                </div>
                <div class="text-[11px] text-gray-600">
                    ${RAIL_LIVE_STATE.inOnTrack ? 'Sudah tiba & terparkir di Siding Track-01 CIDP Hub' : 'Simulasi rute dari Stasiun Pasoso (Priok) ke Track-01 CIDP'}
                </div>
            </div>
        `);
    if (RAIL_LIVE_STATE.inOnTrack) {
        trainMarkerInbound.addTo(corridorMap);
    }

    // Position KA 2519 Marker (Outbound): tampil di CIDP hanya jika sudah klik 'Datangkan Kereta Kosong'
    const startOut = interpolatedStepsOutbound[0];
    trainMarkerOutbound = L.marker([startOut.lat, startOut.lng], { icon: trainOutboundIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs font-sans">
                <div class="flex items-center space-x-1.5">
                    <span class="w-2 h-2 rounded-full bg-blue-500 animate-pulse"></span>
                    <span class="font-mono font-bold text-gray-900">${RAIL_LIVE_STATE.outCode} (Outbound Ekspor to-Priok)</span>
                </div>
                <div class="text-[11px] text-gray-600">
                    ${RAIL_LIVE_STATE.outOnTrack ? 'Standby di Siding Track-02 CIDP Hub menuju Pelabuhan Tanjung Priok' : 'Simulasi rute Siding Track-02 CIDP menuju Stasiun Pasoso / Dermaga JICT'}
                </div>
            </div>
        `);
    if (RAIL_LIVE_STATE.outOnTrack) {
        trainMarkerOutbound.addTo(corridorMap);
    }

    // Set Initial HUD Telemetry
    updateTelemetryHUD();

    // Auto-fit bounds + pastikan invalidateSize berjalan ulang setelah font/Tailwind selesai merender
    const syncMapSizeAndBounds = () => {
        if (!corridorMap) return;
        corridorMap.invalidateSize(false);
        corridorMap.fitBounds([
            [-6.1042, 106.8523],
            [-6.2818, 107.1729]
        ], getCorridorBoundsFitOptions(false));
    };
    setTimeout(syncMapSizeAndBounds, 180);
    setTimeout(syncMapSizeAndBounds, 650);
    setTimeout(() => { if (corridorMap) corridorMap.invalidateSize(false); }, 1400);

    if (typeof ResizeObserver !== 'undefined' && mapContainer) {
        try {
            corridorMapResizeObserver = new ResizeObserver(() => {
                if (corridorMap) corridorMap.invalidateSize(false);
            });
            corridorMapResizeObserver.observe(mapContainer);
        } catch (_) {}
    }
    } catch (gisErr) {
        console.error('[GIS Intermodal Init]', gisErr);
        corridorMap = null;
    }
}

// Set Corridor Direction Mode (Dinamis tampilkan/sembunyikan marker kereta & update tombol simulasi)
function setCorridorDirection(dir) {
    corridorMode = dir;
    const btnBoth = document.getElementById('btnDirBoth');
    const btnIn = document.getElementById('btnDirInbound');
    const btnOut = document.getElementById('btnDirOutbound');
    const playTxt = document.getElementById('playTrainText');

    const activeCls = "px-2.5 py-1.5 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 bg-[#0170b9] text-white shadow-xs whitespace-nowrap cursor-pointer";
    const idleCls = "px-2.5 py-1.5 rounded-lg text-xs font-semibold transition inline-flex items-center gap-1 text-slate-700 hover:bg-slate-100 whitespace-nowrap cursor-pointer";

    if (btnBoth) btnBoth.className = dir === 'both' ? activeCls : idleCls;
    if (btnIn) btnIn.className = dir === 'inbound' ? activeCls : idleCls;
    if (btnOut) btnOut.className = dir === 'outbound' ? activeCls : idleCls;

    if (corridorMap && trainMarkerInbound && trainMarkerOutbound) {
        const liveState = getRailLiveStateSafe();
        const showIn  = liveState.inOnTrack || isTrainPlaying;
        const showOut = liveState.outOnTrack || isTrainPlaying;
        if (dir === 'inbound') {
            if (showIn && !corridorMap.hasLayer(trainMarkerInbound)) trainMarkerInbound.addTo(corridorMap);
            if (corridorMap.hasLayer(trainMarkerOutbound)) corridorMap.removeLayer(trainMarkerOutbound);
        } else if (dir === 'outbound') {
            if (corridorMap.hasLayer(trainMarkerInbound)) corridorMap.removeLayer(trainMarkerInbound);
            if (showOut && !corridorMap.hasLayer(trainMarkerOutbound)) trainMarkerOutbound.addTo(corridorMap);
        } else {
            if (showIn && !corridorMap.hasLayer(trainMarkerInbound)) trainMarkerInbound.addTo(corridorMap);
            if (showOut && !corridorMap.hasLayer(trainMarkerOutbound)) trainMarkerOutbound.addTo(corridorMap);
        }
    }

    if (playTxt && !isTrainPlaying) {
        playTxt.textContent = dir === 'inbound'
            ? 'Simulasikan KA Inbound'
            : (dir === 'outbound' ? 'Simulasikan KA Outbound' : 'Simulasikan Perjalanan KA');
    }

    if (dir === 'inbound') {
        setHudActiveTrain('inbound');
    } else if (dir === 'outbound') {
        setHudActiveTrain('outbound');
    }
}

// Toggle HUD Active Train
function setHudActiveTrain(train) {
    hudActiveTrain = train;
    const tabIn = document.getElementById('hudTabInbound');
    const tabOut = document.getElementById('hudTabOutbound');

    if (train === 'inbound') {
        if (tabIn) tabIn.className = "flex-1 py-1 rounded-md text-center bg-white text-emerald-800 shadow-2xs font-bold";
        if (tabOut) tabOut.className = "flex-1 py-1 rounded-md text-center text-gray-600 hover:text-gray-900";
    } else {
        if (tabIn) tabIn.className = "flex-1 py-1 rounded-md text-center text-gray-600 hover:text-gray-900";
        if (tabOut) tabOut.className = "flex-1 py-1 rounded-md text-center bg-white text-blue-800 shadow-2xs font-bold";
    }
    updateTelemetryHUD();
}

// Update HUD Display
function updateTelemetryHUD() {
    const isIb = hudActiveTrain === 'inbound';
    const step = isIb ? interpolatedStepsInbound[currentStepInbound] : interpolatedStepsOutbound[currentStepOutbound];
    if (!step) return;

    const elTitle = document.getElementById('hudTrainTitle');
    const elSpeed = document.getElementById('hudTrainSpeed');
    const elLoc = document.getElementById('hudTrainLoc');
    const elProgress = document.getElementById('hudTrainProgress');
    const elEta = document.getElementById('hudTrainEta');
    const elCustoms = document.getElementById('hudTrainCustoms');
    const elBar = document.getElementById('hudProgressBar');

    if (elTitle) {
        elTitle.textContent = isIb ? "Telemetri GPS KA 2518 (Inbound)" : "Telemetri GPS KA 2519 (Outbound)";
    }
    if (elSpeed) {
        elSpeed.textContent = `${step.speed} km/jam`;
        elSpeed.className = isIb ? 
            "font-mono text-[10px] font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200" :
            "font-mono text-[10px] font-bold text-blue-700 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200";
    }
    if (elLoc) elLoc.textContent = step.name;

    const pct = Math.min(100, Math.round((step.km / 54.8) * 100));
    if (elProgress) elProgress.textContent = `${step.km.toFixed(1)} / 54.8 km (${pct}%)`;
    if (elBar) elBar.style.width = `${pct}%`;

    const remainingKm = Math.max(0, 54.8 - step.km);
    const etaMin = Math.round((remainingKm / 54.8) * 110);
    if (elEta) {
        if (etaMin === 0) {
            elEta.textContent = isIb ? "Tiba di Siding Track-01 CIDP" : "Tiba di Stasiun Pasoso (Priok)";
            elEta.className = "text-emerald-600 font-bold";
        } else {
            elEta.textContent = `${etaMin} Menit Lagi`;
            elEta.className = "text-gray-900";
        }
    }
    if (elCustoms) {
        elCustoms.textContent = isIb ? "Jalur Hijau PLP (CEISA 4.0)" : "NPE Ekspor & VGM Valid";
    }
}

// Animation Controls
function toggleTrainAnimation() {
    if (!isTrainPlaying) {
        startTrainAnimation();
    } else {
        pauseTrainAnimation();
    }
}

function startTrainAnimation() {
    if (!trainMarkerInbound || !trainMarkerOutbound) return;
    if (currentStepInbound >= interpolatedStepsInbound.length - 1 && currentStepOutbound >= interpolatedStepsOutbound.length - 1) {
        currentStepInbound = 0;
        currentStepOutbound = 0;
    }
    if (corridorMap) {
        if ((corridorMode === 'both' || corridorMode === 'inbound') && !corridorMap.hasLayer(trainMarkerInbound)) {
            trainMarkerInbound.addTo(corridorMap);
        }
        if ((corridorMode === 'both' || corridorMode === 'outbound') && !corridorMap.hasLayer(trainMarkerOutbound)) {
            trainMarkerOutbound.addTo(corridorMap);
        }
    }
    isTrainPlaying = true;
    const btnText = document.getElementById('playTrainText');
    const btnIcon = document.getElementById('playTrainIcon');
    if (btnText) btnText.textContent = "Jeda Perjalanan KA";
    if (btnIcon) btnIcon.className = "fa-solid fa-pause text-[10px]";

    trainAnimInterval = setInterval(() => {
        let reachedIn = currentStepInbound >= interpolatedStepsInbound.length - 1;
        let reachedOut = currentStepOutbound >= interpolatedStepsOutbound.length - 1;

        if (corridorMode === 'both' || corridorMode === 'inbound') {
            if (!reachedIn) {
                currentStepInbound++;
                const stepIn = interpolatedStepsInbound[currentStepInbound];
                trainMarkerInbound.setLatLng([stepIn.lat, stepIn.lng]);
            }
        }
        if (corridorMode === 'both' || corridorMode === 'outbound') {
            if (!reachedOut) {
                currentStepOutbound++;
                const stepOut = interpolatedStepsOutbound[currentStepOutbound];
                trainMarkerOutbound.setLatLng([stepOut.lat, stepOut.lng]);
            }
        }

        updateTelemetryHUD();

        // Check completion
        const finished = (corridorMode === 'both' && reachedIn && reachedOut) ||
                         (corridorMode === 'inbound' && reachedIn) ||
                         (corridorMode === 'outbound' && reachedOut);

        if (finished) {
            pauseTrainAnimation();
            const btnText = document.getElementById('playTrainText');
            if (btnText) btnText.textContent = "Simulasikan Ulang";
            const liveState = getRailLiveStateSafe();
            showRailToast(`Simulasi 2-Arah Selesai: ${liveState.inCode || 'KA 2518'} tiba di Track-01 CIDP (${liveState.inTeu || 0} TEU) & ${liveState.outCode || 'KA 2519'} tiba di Pasoso Priok (${liveState.outTeu || 0} TEU).`, "success");
        }
    }, 90);
}

function getCorridorBoundsFitOptions(animate = true) {
    const mapEl = document.getElementById('corridorGisMap');
    const isWide = mapEl ? mapEl.clientWidth >= 640 : window.innerWidth >= 640;
    return {
        paddingTopLeft: isWide ? [290, 52] : [20, 48],
        paddingBottomRight: isWide ? [115, 55] : [30, 48],
        animate: animate,
        duration: animate ? 1.2 : 0
    };
}

function pauseTrainAnimation() {
    isTrainPlaying = false;
    if (trainAnimInterval) clearInterval(trainAnimInterval);
    const btnText = document.getElementById('playTrainText');
    const btnIcon = document.getElementById('playTrainIcon');
    if (btnText) btnText.textContent = "Lanjutkan Perjalanan KA";
    if (btnIcon) btnIcon.className = "fa-solid fa-play text-[10px]";
}

function resetTrainPosition() {
    pauseTrainAnimation();
    currentStepInbound = 0;
    currentStepOutbound = 0;
    const liveState = getRailLiveStateSafe();
    if (interpolatedStepsInbound.length > 0 && trainMarkerInbound) {
        const step0 = liveState.inOnTrack
            ? interpolatedStepsInbound[interpolatedStepsInbound.length - 1]
            : interpolatedStepsInbound[0];
        trainMarkerInbound.setLatLng([step0.lat, step0.lng]);
        if (corridorMap && !liveState.inOnTrack && corridorMap.hasLayer(trainMarkerInbound)) {
            corridorMap.removeLayer(trainMarkerInbound);
        }
    }
    if (interpolatedStepsOutbound.length > 0 && trainMarkerOutbound) {
        const step0Out = interpolatedStepsOutbound[0];
        trainMarkerOutbound.setLatLng([step0Out.lat, step0Out.lng]);
        if (corridorMap && !liveState.outOnTrack && corridorMap.hasLayer(trainMarkerOutbound)) {
            corridorMap.removeLayer(trainMarkerOutbound);
        }
    }
    updateTelemetryHUD();
    const btnText = document.getElementById('playTrainText');
    if (btnText) btnText.textContent = "Simulasikan Perjalanan KA";
    flyToLocation('all');
}

// Navigasi Kamera GIS
function flyToLocation(target) {
    const mapBtns = { all: 'btnFlyAll', priok: 'btnFlyPriok', cidp: 'btnFlyCidp' };
    Object.entries(mapBtns).forEach(([k, id]) => {
        const el = document.getElementById(id);
        if (!el) return;
        const on = (k === target);
        el.className = on
            ? 'px-2.5 py-1.5 bg-[#0170b9] text-white border border-[#0170b9] rounded-lg text-xs font-bold shadow-md transition inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer'
            : 'px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer';
    });
    if (!corridorMap) return;
    if (target === 'all') {
        corridorMap.flyToBounds([
            [-6.1042, 106.8523],
            [-6.2818, 107.1729]
        ], getCorridorBoundsFitOptions(true));
    } else if (target === 'priok') {
        corridorMap.flyTo([-6.1100, 106.8856], 14, { duration: 1.2 });
    } else if (target === 'cidp') {
        corridorMap.flyTo([-6.2731, 107.1652], 14, { duration: 1.2 });
    }
}

// Toggle Layer Rel KA & Jalan Tol
function toggleMapLayer(layerType) {
    if (!corridorMap) return;
    if (layerType === 'rail') {
        const chk = document.getElementById('chkShowRail');
        if (chk && chk.checked) {
            if (!corridorMap.hasLayer(railLayerGroup)) corridorMap.addLayer(railLayerGroup);
        } else {
            if (corridorMap.hasLayer(railLayerGroup)) corridorMap.removeLayer(railLayerGroup);
        }
    } else if (layerType === 'road') {
        const chk = document.getElementById('chkShowRoad');
        if (chk && chk.checked) {
            if (!corridorMap.hasLayer(roadLayerGroup)) corridorMap.addLayer(roadLayerGroup);
        } else {
            if (corridorMap.hasLayer(roadLayerGroup)) corridorMap.removeLayer(roadLayerGroup);
        }
    }
}

window.refreshIntermodalSilent = async function(showToast) {
    const st = window._cidpIntermodalSync || (window._cidpIntermodalSync = { outFilter: 'ALL', wagonTrack: 'track1', baplieTab: 'inbound', refreshing: false, started: false, knownSig: '' });
    if (st.refreshing || !document.getElementById('intermodalPageRoot')) return;
    const confirmModal = document.getElementById('cidpActionConfirmModal');
    const wagModal = document.getElementById('wagonModal');
    if ((confirmModal && !confirmModal.classList.contains('hidden')) || (wagModal && !wagModal.classList.contains('hidden'))) {
        return;
    }
    st.refreshing = true;
    try {
        // Simpan pilihan checkbox aktif sebelum snapshot mengganti DOM
        st.savedChecked = Array.from(document.querySelectorAll('.rail-out-chk:checked:not(:disabled)')).map(c => c.value);
        const res = await fetch(window.location.href, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'CIDP-Soft-Refresh', 'Cache-Control': 'no-cache' }
        });
        if (res.ok && typeof window.cidpApplyHtmlSnapshot === 'function') {
            const htmlTxt = await res.text();
            window.cidpApplyHtmlSnapshot(htmlTxt, { silentToast: true });
            if (showToast && window.cidpToast) {
                window.cidpToast('Data Kereta Tersinkron', 'Status rel, rangkaian & manifest diperbarui tanpa reload halaman.', 'info');
            }
        }
    } catch (e) {
        console.warn('Intermodal live sync skipped:', e);
    } finally {
        st.refreshing = false;
    }
};

window.cidpOnSoftRefresh = function() {
    if (!document.getElementById('intermodalPageRoot')) return;
    const st = window._cidpIntermodalSync || {};
    if (st.outFilter && typeof window.filterOutRailTable === 'function') {
        window.filterOutRailTable(st.outFilter);
    }
    if (st.wagonTrack && typeof window.switchWagonTrack === 'function') {
        window.switchWagonTrack(st.wagonTrack);
    }
    if (st.baplieTab && typeof window.switchBaplieTab === 'function') {
        window.switchBaplieTab(st.baplieTab);
    }
    if (Array.isArray(st.savedChecked) && st.savedChecked.length > 0) {
        const savedSet = new Set(st.savedChecked);
        document.querySelectorAll('.rail-out-chk:not(:disabled)').forEach(chk => {
            chk.checked = savedSet.has(chk.value);
        });
        st.savedChecked = null;
    }
    if (typeof window.updateRailSelCount === 'function') {
        window.updateRailSelCount();
    }
    destroyCorridorGisMap();
    setTimeout(initCorridorGisMap, 40);
};

// Inisialisasi onload & Sinkronisasi Real-Time Multi-Tab / Server
window.addEventListener('load', () => {
    initCorridorGisMap();
});
if (document.readyState === 'complete' || document.readyState === 'interactive') {
    setTimeout(initCorridorGisMap, 120);
}
window.addEventListener('resize', () => {
    if (corridorMap) corridorMap.invalidateSize();
});
(function initIntermodalLiveSync() {
    const st = window._cidpIntermodalSync || (window._cidpIntermodalSync = { outFilter: 'ALL', wagonTrack: 'track1', baplieTab: 'inbound', refreshing: false, started: false, knownSig: '' });
    if (st.started) return;
    st.started = true;

    async function pollDbSig(triggerRefresh) {
        if (document.hidden || !document.getElementById('intermodalPageRoot')) return;
        const cModal = document.getElementById('cidpActionConfirmModal');
        const wModal = document.getElementById('wagonModal');
        if ((cModal && !cModal.classList.contains('hidden')) || (wModal && !wModal.classList.contains('hidden'))) return;
        try {
            const url = 'api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(st.knownSig || '');
            const r = await fetch(url, { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
            if (!r.ok) return;
            const d = await r.json();
            const liveSig = d ? (d.db_signature || (d.system && d.system.db_signature) || '') : '';
            if (liveSig) {
                if (!st.knownSig) {
                    st.knownSig = liveSig;
                } else if (triggerRefresh && !d.unchanged && liveSig !== st.knownSig) {
                    st.knownSig = liveSig;
                    await window.refreshIntermodalSilent(false);
                }
            }
        } catch (_) {}
    }

    try {
        if (typeof BroadcastChannel !== 'undefined') {
            const bc = new BroadcastChannel('cidp_twin_sync');
            bc.onmessage = () => {
                pollDbSig(true);
            };
        }
    } catch (_) {}

    window.addEventListener('storage', function(ev) {
        if (ev && ev.key === 'cidp_twin_sync_pulse') {
            pollDbSig(true);
        }
    });

    pollDbSig(false);
    setInterval(() => pollDbSig(true), 3500);
})();
</script>
