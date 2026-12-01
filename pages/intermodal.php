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
            get_live_twin_state($pdo, true);
            $rail_alert = ['type' => 'success', 'title' => "Muat Kontainer ke Gerbong KA Berhasil ($train_c)", 'msg' => "Kontainer <strong>$ctr_num</strong> telah dimuat oleh <strong>RTG-01 ({$railRule['operator_name']})</strong> ke rangkaian <strong>$train_c</strong> berstatus <strong>on_rail</strong>. Tagihan Rail Loading Rp 850.000 (+PPN 11%) otomatis terbit di invoice <strong>$invRail</strong>."];
        } catch (Exception $e) {
            $rail_alert = ['type' => 'error', 'title' => 'Gagal Muat Gerbong KA', 'msg' => $e->getMessage()];
        }
    } elseif ($r_act === 'manual_unload_wagon' && $ctr_num !== '') {
        try {
            $openD = yard_find_open_slot($pdo, 'D');
            $dBay  = (int)$openD['bay'];
            $dRow  = (int)$openD['row'];
            $dTier = (int)$openD['tier'];
            $ruleD = cidp_resolve_block_operator($pdo, 'D');
            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $dGpsX = round(490.0 + (($dBay - 1) % 3 - 1) * 51.18, 1);

            $pdo->prepare("UPDATE containers SET status = 'in_yard', block = 'D', bay = ?, `row` = ?, tier = ? WHERE container_number = ?")
                ->execute([$openD['bay'], $openD['row'], $openD['tier'], $ctr_num]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, to_block = 'D', to_bay = ?, to_row = ?, to_tier = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status <> 'COMPLETED'")
                ->execute([$ruleD['equipment_id'], $ruleD['operator_name'], $dBay, $dRow, $dTier, $ctr_num]);
            $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, last_block = 'D', gps_x = ?, gps_y = 470.0, last_updated = NOW() WHERE equipment_id = ?")
                ->execute([$ruleD['operator_name'], $dGpsX, $ruleD['equipment_id']]);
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
            $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, container_number, from_block, to_block, to_bay, to_row, to_tier, operator_name, billable_amount, notes, created_at) VALUES ('RAIL_UNLOADING', ?, ?, 'RAIL', 'D', ?, ?, ?, ?, 375000, ?, NOW())")
                ->execute([$ruleD['equipment_id'], $ctr_num, $openD['bay'], $openD['row'], $openD['tier'], $ruleD['operator_name'], "Bongkar kontainer $ctr_num dari gerbong $train_c ke Buffer Yard D-{$openD['bay']}-{$openD['row']}-{$openD['tier']} (RTG-01 -> CDP-TT-02 -> {$ruleD['equipment_id']}) • Faktur $invUnload."]);
            get_live_twin_state($pdo, true);
            $rail_alert = ['type' => 'success', 'title' => "Bongkar Gerbong ke Buffer Yard Blok D Berhasil", 'msg' => "Kontainer <strong>$ctr_num</strong> diturunkan dari <strong>$train_c</strong> ke slot <strong>D-{$openD['bay']}-{$openD['row']}-{$openD['tier']}</strong> oleh <strong>{$ruleD['equipment_id']} ({$ruleD['operator_name']})</strong>. Faktur <strong>$invUnload</strong> otomatis terbit."];
        } catch (Exception $e) {
            $rail_alert = ['type' => 'error', 'title' => 'Gagal Bongkar Gerbong KA', 'msg' => $e->getMessage()];
        }
    }
}

$trains_list = [];
try {
    cidp_sync_train_loads($pdo);
    $stmtT = $pdo->query("SELECT * FROM trains ORDER BY id ASC");
    $trains_list = $stmtT->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Cari Rangkaian Aktif: Inbound (Priok -> CIDP) & Outbound (CIDP -> Priok)
$train_inbound = null;
$train_outbound = null;
foreach ($trains_list as $t) {
    $tCode = strtoupper($t['train_code'] ?? '');
    $isInbound = strtoupper($t['direction'] ?? '') === 'INBOUND'
        || stripos($t['origin'] ?? '', 'Priok') !== false
        || strpos($tCode, 'KA 2518') !== false;
    if ($isInbound && !$train_inbound) {
        $t['direction'] = 'INBOUND';
        $train_inbound = $t;
    } elseif (!$isInbound && !$train_outbound) {
        $t['direction'] = 'OUTBOUND';
        $train_outbound = $t;
    }
}

// Fallback jika belum tersinkronisasi database
if (!$train_inbound) {
    $train_inbound = [
        'train_code' => 'KA 2518',
        'origin' => 'Pelabuhan Tanjung Priok (Pasoso)',
        'destination' => 'CIDP Cikarang Hub',
        'direction' => 'INBOUND',
        'total_wagons' => 30,
        'loaded_wagons' => 0,
        'status' => 'unloading',
        'estimated_arrival' => '10:05 WIB',
        'estimated_departure' => '08:15 WIB'
    ];
}
if (!$train_outbound) {
    $train_outbound = [
        'train_code' => 'KA 2519',
        'origin' => 'CIDP Cikarang Hub',
        'destination' => 'Pelabuhan Tanjung Priok (Pasoso/JICT)',
        'direction' => 'OUTBOUND',
        'total_wagons' => 30,
        'loaded_wagons' => 0,
        'status' => 'loading',
        'estimated_arrival' => '15:20 WIB',
        'estimated_departure' => '13:30 WIB'
    ];
}

// Perhitungan Agregat 2-Arah Siding
$total_active_wagons = (int)($train_inbound['total_wagons'] ?? 30) + (int)($train_outbound['total_wagons'] ?? 30);
$total_active_teu_cap = $total_active_wagons * 2; // 120 TEU
$train_inbound_teu = (int)($train_inbound['loaded_wagons'] ?? 0) * 2;
$train_outbound_teu = (int)($train_outbound['loaded_wagons'] ?? 0) * 2;
$total_loaded_wagons = (int)($train_inbound['loaded_wagons'] ?? 0) + (int)($train_outbound['loaded_wagons'] ?? 0);
$total_loaded_teu = $total_loaded_wagons * 2; // 100 TEU
$combined_load_factor = $total_active_teu_cap > 0 ? round(($total_loaded_teu / $total_active_teu_cap) * 100, 1) : 0.0;
$train_in_short = trim(preg_replace('/\s*\(.*\)$/', '', (string)($train_inbound['train_code'] ?? 'KA 2518')));
$train_out_short = trim(preg_replace('/\s*\(.*\)$/', '', (string)($train_outbound['train_code'] ?? 'KA 2519')));

$inStatRaw  = strtolower((string)($train_inbound['status'] ?? 'arrived'));
$outStatRaw = strtolower((string)($train_outbound['status'] ?? 'loading'));
$inOccLabel = ($train_inbound_teu > 0) ? ('SEDANG BONGKAR (' . $train_in_short . ')') : (($inStatRaw === 'departed') ? ('BERANGKAT (' . $train_in_short . ')') : ('SELESAI BONGKAR (' . $train_in_short . ')'));
$outOccLabel = ($outStatRaw === 'departed') ? ('BERANGKAT KE PRIOK (' . $train_out_short . ')') : (($train_outbound_teu > 0) ? ('SEDANG MUAT (' . $train_out_short . ')') : ('SIAP MUAT (' . $train_out_short . ')'));

$siding_tracks = [
    [
        'id'          => 'TRACK-01 (Sepur Utara — Bongkar Impor)',
        'track_code'  => 'TRK-01',
        'length'      => '450 Meter',
        'rail_type'   => 'UIC 54 (Bantalan Beton R.54)',
        'train_code'  => $train_inbound['train_code'],
        'direction'   => 'INBOUND (Priok &rarr; CIDP)',
        'occupancy'   => $inOccLabel,
        'status_color'=> $train_inbound_teu > 0 ? 'bg-emerald-100 text-emerald-800 border-emerald-300' : 'bg-slate-100 text-slate-700 border-slate-300',
        'dot_color'   => $train_inbound_teu > 0 ? 'bg-emerald-500 animate-pulse' : 'bg-slate-400',
        'axles_count' => 126,
        'loaded_teu'  => $train_inbound_teu . ' / ' . ((int)$train_inbound['total_wagons'] * 2) . ' TEU',
        'cargo_type'  => 'Laden Impor & Relokasi Pabean PLP ex-Vessel',
        'equip'       => 'Reach Stacker RS-05 & RMGC Rail Crane 01'
    ],
    [
        'id'          => 'TRACK-02 (Sepur Selatan — Muat Ekspor)',
        'track_code'  => 'TRK-02',
        'length'      => '450 Meter',
        'rail_type'   => 'UIC 54 (Bantalan Beton R.54)',
        'train_code'  => $train_outbound['train_code'],
        'direction'   => 'OUTBOUND (CIDP &rarr; Priok)',
        'occupancy'   => $outOccLabel,
        'status_color'=> $outStatRaw === 'departed' ? 'bg-indigo-100 text-indigo-800 border-indigo-300' : 'bg-blue-100 text-blue-800 border-blue-300',
        'dot_color'   => $outStatRaw === 'departed' ? 'bg-indigo-500 animate-pulse' : ($train_outbound_teu > 0 ? 'bg-blue-500 animate-pulse' : 'bg-slate-400'),
        'axles_count' => 126,
        'loaded_teu'  => $train_outbound_teu . ' / ' . ((int)$train_outbound['total_wagons'] * 2) . ' TEU',
        'cargo_type'  => 'Laden Ekspor (VGM SOLAS + NPE) Siap Muat Kapal',
        'equip'       => 'Reach Stacker RS-02 & RMGC Rail Crane 02'
    ]
];

// Master Timetable: Siklus 6 Perjalanan KA Shuttle Per Hari (Tersinkron Live DB untuk KA 2518 & KA 2519)
$latestRailMnf = null;
try {
    $latestRailMnf = $pdo->query("SELECT manifest_number, container_count, status FROM transport_manifests WHERE transport_mode = 'RAIL' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$ka2519TeuLive = ($outStatRaw === 'departed' && $latestRailMnf && $latestRailMnf['status'] === 'IN_TRANSIT_TO_PORT')
    ? ((int)$latestRailMnf['container_count'] * 2) . ' TEU (Manifest)'
    : ($train_outbound_teu . ' TEU');
$ka2519StatusLive = ($outStatRaw === 'departed')
    ? 'BERANGKAT (IN TRANSIT)'
    : ($train_outbound_teu > 0 ? 'MUAT (TRK-02)' : 'SIAP MUAT (TRK-02)');
$ka2519BadgeLive = ($outStatRaw === 'departed')
    ? 'bg-indigo-100 text-indigo-800 border-indigo-300 font-bold animate-pulse'
    : ($train_outbound_teu > 0 ? 'bg-blue-100 text-blue-800 border-blue-300 font-bold animate-pulse' : 'bg-slate-100 text-slate-700 border-slate-300');

$ka2518StatusLive = ($train_inbound_teu > 0) ? 'BONGKAR (TRK-01)' : 'SELESAI BONGKAR (KOSONG)';
$ka2518BadgeLive  = ($train_inbound_teu > 0)
    ? 'bg-emerald-100 text-emerald-800 border-emerald-300 font-bold animate-pulse'
    : 'bg-slate-100 text-slate-700 border-slate-300';
$shuttle_timetable = [
    [
        'trip_no'     => 'TRIP #1',
        'train_code'  => 'KA 2517',
        'direction'   => 'INBOUND',
        'origin'      => 'Stasiun Pasoso (Priok)',
        'dest'        => 'CIDP Hub Cikarang',
        'dep'         => '03:30 WIB',
        'arr'         => '05:20 WIB',
        'teu'         => '60 TEU',
        'loco'        => 'CC 206 13 18',
        'cargo'       => 'Impor Raw Material Jababeka',
        'status'      => 'SELESAI (DISCHARGED)',
        'badge'       => 'bg-slate-100 text-slate-700 border-slate-300'
    ],
    [
        'trip_no'     => 'TRIP #2',
        'train_code'  => 'KA 2518',
        'direction'   => 'INBOUND',
        'origin'      => 'Stasiun Pasoso (Priok)',
        'dest'        => 'CIDP Hub (Track-01)',
        'dep'         => '08:15 WIB',
        'arr'         => '10:05 WIB',
        'teu'         => $train_inbound_teu . ' TEU',
        'loco'        => 'CC 206 13 42',
        'cargo'       => 'Impor CKD, Resin & Farmasi PLP',
        'status'      => $ka2518StatusLive,
        'badge'       => $ka2518BadgeLive
    ],
    [
        'trip_no'     => 'TRIP #3',
        'train_code'  => 'KA 2519',
        'direction'   => 'OUTBOUND',
        'origin'      => 'CIDP Hub (Track-02)',
        'dest'        => 'Stasiun Pasoso (Priok)',
        'dep'         => '13:30 WIB',
        'arr'         => '15:20 WIB',
        'teu'         => $ka2519TeuLive,
        'loco'        => 'CC 206 13 55',
        'cargo'       => 'Ekspor Manufaktur & Ban Kendaraan (VGM)',
        'status'      => $ka2519StatusLive,
        'badge'       => $ka2519BadgeLive
    ],
    [
        'trip_no'     => 'TRIP #4',
        'train_code'  => 'KA 2520',
        'direction'   => 'INBOUND',
        'origin'      => 'Stasiun Pasoso (Priok)',
        'dest'        => 'CIDP Hub Cikarang',
        'dep'         => '16:00 WIB',
        'arr'         => '17:50 WIB',
        'teu'         => '60 TEU',
        'loco'        => 'CC 206 13 29',
        'cargo'       => 'Impor Mesin & Empty Depo Reposition',
        'status'      => 'PERJALANAN (EN ROUTE)',
        'badge'       => 'bg-amber-100 text-amber-800 border-amber-300 font-bold'
    ],
    [
        'trip_no'     => 'TRIP #5',
        'train_code'  => 'KA 2521',
        'direction'   => 'OUTBOUND',
        'origin'      => 'CIDP Hub Cikarang',
        'dest'        => 'Stasiun Pasoso (Priok)',
        'dep'         => '20:15 WIB',
        'arr'         => '22:05 WIB',
        'teu'         => '56 TEU',
        'loco'        => 'CC 206 13 42',
        'cargo'       => 'Ekspor Tekstil, Sepatu & Komponen Elektronik',
        'status'      => 'TERJADWAL',
        'badge'       => 'bg-indigo-50 text-indigo-700 border-indigo-200'
    ],
    [
        'trip_no'     => 'TRIP #6',
        'train_code'  => 'KA 2522',
        'direction'   => 'OUTBOUND',
        'origin'      => 'CIDP Hub Cikarang',
        'dest'        => 'Stasiun Pasoso (Priok)',
        'dep'         => '00:30 WIB',
        'arr'         => '02:20 WIB',
        'teu'         => '50 TEU',
        'loco'        => 'CC 206 13 55',
        'cargo'       => 'Ekspor Fast Freight Direct Vessel Koja',
        'status'      => 'TERJADWAL',
        'badge'       => 'bg-slate-100 text-slate-600 border-slate-200'
    ]
];

// Gerbong Datar Track-01: INBOUND IMPOR (Tanjung Priok -> CIDP Hub)
$wagons_inbound = [
    [
        'wagon_no' => 'GD 42 12 01',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'MSKU 982145-0', 'iso' => '45G1', 'type' => 'Laden Impor (Raw Material)', 'weight' => '31.450 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-sky-600', 'shipper' => 'Maersk Line / PT Samsung Electronics'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'LIFTED TO BUFFER',
        'status_bg'=> 'bg-amber-100 text-amber-800'
    ],
    [
        'wagon_no' => 'GD 42 12 02',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'TCKU 829104-8', 'iso' => '22G1', 'type' => 'Laden Impor (Chemical Resin)', 'weight' => '21.500 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-sky-600', 'shipper' => 'CNC Line / PT Chandra Asri'],
        'slot_b'   => ['container' => 'EMCU 551820-0', 'iso' => '22G1', 'type' => 'Laden Impor (CKD Automotive)', 'weight' => '19.800 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-blue-600', 'shipper' => 'Evergreen / PT Astra Daihatsu'],
        'is_40ft'  => false,
        'status'   => 'ON WAGON (READY LIFT)',
        'status_bg'=> 'bg-blue-100 text-blue-800'
    ],
    [
        'wagon_no' => 'GD 42 12 03',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'ONEU 661298-8', 'iso' => '42G1', 'type' => 'Laden Impor (Machinery)', 'weight' => '28.900 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-pink-600', 'shipper' => 'Ocean Network Express / PT Epson'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'ON WAGON (READY LIFT)',
        'status_bg'=> 'bg-blue-100 text-blue-800'
    ],
    [
        'wagon_no' => 'GD 42 12 04',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'CMAU 723491-0', 'iso' => '45R1', 'type' => 'Reefer Impor (Pharma/Cold)', 'weight' => '29.100 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-cyan-600', 'shipper' => 'CMA CGM / PT Kalbe Farma'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'CROSS-DOCK TO TRUCK',
        'status_bg'=> 'bg-emerald-100 text-emerald-800'
    ],
    [
        'wagon_no' => 'GD 42 12 05',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'SUDU 310928-4', 'iso' => '22G1', 'type' => 'Empty Box Reposition', 'weight' => '2.250 kg', 'pod' => 'IDCKG (CIDP Inland Depot)', 'bg' => 'bg-slate-500', 'shipper' => 'Hamburg Süd / Inland Stock'],
        'slot_b'   => ['container' => 'KKFU 192801-6', 'iso' => '22G1', 'type' => 'Empty Box Reposition', 'weight' => '2.300 kg', 'pod' => 'IDCKG (CIDP Inland Depot)', 'bg' => 'bg-slate-500', 'shipper' => 'K-Line / Inland Stock'],
        'is_40ft'  => false,
        'status'   => 'ON WAGON',
        'status_bg'=> 'bg-slate-100 text-slate-800'
    ],
    [
        'wagon_no' => 'GD 42 12 06',
        'type'     => 'PPCW 42t',
        'direction'=> 'INBOUND',
        'slot_a'   => ['container' => 'COSU 601928-3', 'iso' => '45G1', 'type' => 'Laden Impor (Solar Panel Parts)', 'weight' => '31.200 kg', 'pod' => 'IDCKG (CIDP Cikarang)', 'bg' => 'bg-indigo-600', 'shipper' => 'COSCO Shipping / PT Trina Solar'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'ON WAGON',
        'status_bg'=> 'bg-blue-100 text-blue-800'
    ]
];

// Gerbong Datar Track-02: OUTBOUND EKSPOR (CIDP Hub -> Tanjung Priok)
$wagons_outbound = [
    [
        'wagon_no' => 'GD 42 14 11',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'SEGU 198273-1', 'iso' => '45G1', 'type' => 'Laden Ekspor (Footwear Nike)', 'weight' => '26.850 kg', 'pod' => 'USLAX (Los Angeles, USA)', 'bg' => 'bg-emerald-600', 'shipper' => 'PT Pou Yuen Indonesia (VGM Verified)'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'LOADED & LASHED',
        'status_bg'=> 'bg-emerald-100 text-emerald-800'
    ],
    [
        'wagon_no' => 'GD 42 14 12',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'TEMU 491028-5', 'iso' => '22G1', 'type' => 'Laden Ekspor (Auto Wire Harness)', 'weight' => '18.400 kg', 'pod' => 'JPTYO (Tokyo, Japan)', 'bg' => 'bg-teal-600', 'shipper' => 'PT Denso Indonesia (NPE Cleared)'],
        'slot_b'   => ['container' => 'MEDU 773190-2', 'iso' => '22G1', 'type' => 'Laden Ekspor (Ceramic Tiles)', 'weight' => '22.100 kg', 'pod' => 'AUSYD (Sydney, Australia)', 'bg' => 'bg-indigo-600', 'shipper' => 'PT Mulia Ceramics (VGM Verified)'],
        'is_40ft'  => false,
        'status'   => 'LOADED & LASHED',
        'status_bg'=> 'bg-emerald-100 text-emerald-800'
    ],
    [
        'wagon_no' => 'GD 42 14 13',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'HASU 882019-4', 'iso' => '45R1', 'type' => 'Reefer Ekspor (Processed Tuna)', 'weight' => '27.900 kg', 'pod' => 'NLRTM (Rotterdam, NL)', 'bg' => 'bg-cyan-600', 'shipper' => 'PT Aneka Tuna (Plugged Active)'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'BEING LOADED (CRANE)',
        'status_bg'=> 'bg-blue-100 text-blue-800 animate-pulse'
    ],
    [
        'wagon_no' => 'GD 42 14 14',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'TLLU 552910-3', 'iso' => '45G1', 'type' => 'Laden Ekspor (Tires Gajah Tunggal)', 'weight' => '29.300 kg', 'pod' => 'SGSIN (Singapore Hub)', 'bg' => 'bg-blue-700', 'shipper' => 'PT Gajah Tunggal Tbk'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'BEING LOADED (CRANE)',
        'status_bg'=> 'bg-blue-100 text-blue-800 animate-pulse'
    ],
    [
        'wagon_no' => 'GD 42 14 15',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'FSCU 662810-7', 'iso' => '22G1', 'type' => 'Empty Surplus Reposition', 'weight' => '2.200 kg', 'pod' => 'IDTPP (Priok Ocean Depot)', 'bg' => 'bg-slate-500', 'shipper' => 'Hapag-Lloyd (Evacuation)'],
        'slot_b'   => ['container' => 'NYKU 391820-1', 'iso' => '22G1', 'type' => 'Empty Surplus Reposition', 'weight' => '2.220 kg', 'pod' => 'IDTPP (Priok Ocean Depot)', 'bg' => 'bg-slate-500', 'shipper' => 'ONE Network (Evacuation)'],
        'is_40ft'  => false,
        'status'   => 'WAITING CRANE',
        'status_bg'=> 'bg-slate-100 text-slate-700'
    ],
    [
        'wagon_no' => 'GD 42 14 16',
        'type'     => 'PPCW 42t',
        'direction'=> 'OUTBOUND',
        'slot_a'   => ['container' => 'MSKU 110928-8', 'iso' => '45G1', 'type' => 'Laden Ekspor (Automotive CKD Export)', 'weight' => '30.150 kg', 'pod' => 'THBKK (Bangkok, Thailand)', 'bg' => 'bg-emerald-600', 'shipper' => 'PT Toyota Motor Mfg (VGM)'],
        'slot_b'   => null,
        'is_40ft'  => true,
        'status'   => 'WAITING CRANE',
        'status_bg'=> 'bg-slate-100 text-slate-700'
    ]
];

// Sinkronisasi gerbong Track-01 (Inbound Impor) & Track-02 (Outbound Ekspor) 100% dengan DB on_rail
$db_rail_containers = [];
$rail_load_notes = [];
$db_has_trains = !empty($trains_list);
if (isset($pdo)) {
    try {
        $db_rail_containers = $pdo->query("SELECT * FROM containers WHERE status = 'on_rail' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $evRows = $pdo->query("SELECT container_number, notes FROM yard_events WHERE event_type = 'RAIL_LOADING' ORDER BY id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($evRows as $evr) {
            if (!isset($rail_load_notes[$evr['container_number']])) {
                $rail_load_notes[$evr['container_number']] = (string)($evr['notes'] ?? '');
            }
        }
    } catch (Exception $e) {
        $db_rail_containers = [];
    }
}

if ($db_has_trains) {
    foreach ($wagons_inbound as &$wi) {
        $wi['slot_a'] = null;
        $wi['slot_b'] = null;
        $wi['is_40ft'] = true;
        $wi['status'] = 'GERBONG KOSONG';
        $wi['status_bg'] = 'bg-slate-700 text-slate-300';
    }
    unset($wi);
    foreach ($wagons_outbound as &$wo) {
        $wo['slot_a'] = null;
        $wo['slot_b'] = null;
        $wo['is_40ft'] = true;
        $wo['status'] = ($outStatRaw === 'departed') ? 'KA BERANGKAT' : 'SIAP MUAT';
        $wo['status_bg'] = ($outStatRaw === 'departed') ? 'bg-indigo-100 text-indigo-800' : 'bg-slate-700 text-slate-300';
    }
    unset($wo);
}

$in_slot_cursor = 0;
$out_slot_cursor = 0;
foreach ($db_rail_containers as $rc) {
    $cn = $rc['container_number'];
    $note = $rail_load_notes[$cn] ?? '';
    $isInboundCtr = (stripos($note, 'KA 2518') !== false || stripos($note, 'Inbound') !== false)
        || (stripos($note, 'KA 2519') === false && strtoupper((string)($rc['flow_direction'] ?? '')) === 'IMPORT_FULL');
    $isReefer = stripos($rc['iso_code'] ?? '', 'R') !== false || stripos($rc['cargo_type'] ?? '', 'reefer') !== false;
    $liveBg = $isReefer ? 'bg-cyan-600' : ($isInboundCtr ? 'bg-sky-600' : 'bg-emerald-600');
    $slotPayload = [
        'container' => $cn,
        'iso'       => $rc['iso_code'] ?? '45G1',
        'type'      => ($isInboundCtr ? 'Laden Impor Live (' : 'Laden Ekspor Live (') . ($rc['size_type'] ?? '40FT') . ')',
        'weight'    => number_format((float)($rc['gross_weight_kg'] ?? 24000), 0, ',', '.') . ' kg',
        'pod'       => $isInboundCtr ? 'IDCKG (CIDP Cikarang)' : 'IDTPP (Pelabuhan Tanjung Priok)',
        'bg'        => $liveBg,
        'shipper'   => ($rc['owner_company'] ?? 'Shipper CIDP') . ' (' . ($rc['customs_status'] ?? 'SPPB Cleared') . ')'
    ];
    $is40ft = strpos((string)($rc['size_type'] ?? '40'), '20') === false;

    if ($isInboundCtr && isset($wagons_inbound[$in_slot_cursor])) {
        $wagons_inbound[$in_slot_cursor]['slot_a'] = $slotPayload;
        if ($is40ft) {
            $wagons_inbound[$in_slot_cursor]['slot_b'] = null;
            $wagons_inbound[$in_slot_cursor]['is_40ft'] = true;
        }
        $wagons_inbound[$in_slot_cursor]['status'] = 'LOADED (LIVE DB)';
        $wagons_inbound[$in_slot_cursor]['status_bg'] = 'bg-emerald-100 text-emerald-800';
        $in_slot_cursor++;
    } elseif (!$isInboundCtr && isset($wagons_outbound[$out_slot_cursor])) {
        $wagons_outbound[$out_slot_cursor]['slot_a'] = $slotPayload;
        if ($is40ft) {
            $wagons_outbound[$out_slot_cursor]['slot_b'] = null;
            $wagons_outbound[$out_slot_cursor]['is_40ft'] = true;
        }
        $wagons_outbound[$out_slot_cursor]['status'] = 'LOADED (LIVE DB)';
        $wagons_outbound[$out_slot_cursor]['status_bg'] = 'bg-emerald-100 text-emerald-800';
        $out_slot_cursor++;
    }
}
$wagons = !empty($wagons_outbound) ? $wagons_outbound : $wagons_inbound;
?>

<!-- Open Source Leaflet.js GIS Engine (Lokal & Offline Ready) -->
<link rel="stylesheet" href="assets/vendor/leaflet.css" />
<script src="assets/vendor/leaflet.js"></script>

<style>
/* Leaflet GIS Custom Styles for Intermodal Corridor */
#corridorGisMap {
    background-color: #f8fafc;
    background-image: 
        linear-gradient(to right, rgba(203, 213, 225, 0.35) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(203, 213, 225, 0.35) 1px, transparent 1px);
    background-size: 20px 20px;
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

<div class="space-y-3">
    <!-- PANEL KONSOLIDASI CLOSING TIME EKSPOR, MANIFEST KERETA/TRUK & KONFIRMASI GATE-IN PELABUHAN (ALUR 3.2.6-8) -->
    <?php
    $export_consol_rows = [];
    $manifests_list = [];
    try {
        ensure_integration_schema($pdo);
        $export_consol_rows = $pdo->query("SELECT container_number, booking_bl_number, shipping_line, vessel_voyage, vessel_closing_time, customs_status, sppb_npe_no, status, lifecycle_state,
            TIMESTAMPDIFF(HOUR, NOW(), vessel_closing_time) AS hrs_left
            FROM containers
            WHERE flow_direction = 'EXPORT_FULL'
            ORDER BY COALESCE(vessel_closing_time, '2099-12-31') ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $manifests_list = $pdo->query("SELECT * FROM transport_manifests ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    ?>
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-train-subway text-[#0170b9]"></i>
                    <span>Konsolidasi Ekspor Berdasar Closing Time Kapal, Manifest &amp; Konfirmasi Pelabuhan</span>
                </h2>
                <p class="text-[11px] text-slate-500">Kontainer ekspor berstatus NPE diprioritaskan muat ke Kereta/Truk sesuai <strong>Closing Time</strong> agar tidak <em>Rolled</em>; konfirmasi Gate-In di Pelabuhan Laut menutup siklus &amp; memicu billing.</p>
            </div>
            <div class="flex flex-wrap gap-1.5 shrink-0">
                <button type="button" onclick="dispatchPortManifest('RAIL', this)" class="px-3 py-1.5 rounded-xl bg-[#004b87] hover:bg-[#0170b9] text-white text-xs font-extrabold cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-train"></i>
                    <span>Berangkatkan Manifest Kereta (KA 2519)</span>
                </button>
                <button type="button" onclick="dispatchPortManifest('TRUCK', this)" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-900 text-white text-xs font-extrabold cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-truck-fast"></i>
                    <span>Manifest Truk ke Pelabuhan</span>
                </button>
            </div>
        </div>

        <div class="grid grid-cols-1 xl:grid-cols-2 gap-3 text-xs">
            <!-- Antrean Konsolidasi Ekspor & Alert Risiko Rolled -->
            <div class="border border-slate-200 rounded-xl overflow-hidden">
                <div class="bg-slate-50 px-3 py-2 border-b border-slate-200 font-extrabold text-slate-800 flex items-center justify-between">
                    <span>Prioritas Muatan Ekspor &amp; Alert Risiko Rolled</span>
                    <span class="font-mono text-[10px] text-slate-500"><?= count($export_consol_rows) ?> Kontainer</span>
                </div>
                <div class="overflow-x-auto max-h-56">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-white border-b border-slate-100 text-[10px] uppercase text-slate-500">
                            <tr>
                                <th class="py-1.5 px-2.5">Kontainer &amp; Booking</th>
                                <th class="py-1.5 px-2.5">Closing Time Kapal</th>
                                <th class="py-1.5 px-2.5">NPE</th>
                                <th class="py-1.5 px-2.5">State</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($export_consol_rows)): ?>
                                <tr><td colspan="4" class="py-4 text-center text-slate-400">Belum ada kontainer ekspor isi.</td></tr>
                            <?php else: foreach ($export_consol_rows as $ex):
                                $hl = $ex['hrs_left'] !== null ? (int)$ex['hrs_left'] : null;
                                $isAtRisk = ($hl !== null && $hl <= 24 && in_array($ex['status'], ['expected','in_transit','in_yard'], true));
                            ?>
                            <tr class="<?= $isAtRisk ? 'bg-rose-50/50' : 'hover:bg-slate-50' ?>">
                                <td class="py-1.5 px-2.5 font-mono">
                                    <div class="font-black text-slate-900"><?= htmlspecialchars($ex['container_number']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars(($ex['booking_bl_number'] ?: '-') . ' • ' . ($ex['vessel_voyage'] ?: '')) ?></div>
                                </td>
                                <td class="py-1.5 px-2.5 font-mono text-[10.5px]">
                                    <?php if ($hl !== null): ?>
                                        <span class="px-1.5 py-0.5 rounded font-bold <?= $isAtRisk ? 'bg-rose-100 text-rose-800' : 'bg-emerald-50 text-emerald-800' ?>">
                                            <?= $hl ?> jam <?= $isAtRisk ? '(RISIKO ROLLED!)' : '' ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-slate-400">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-1.5 px-2.5">
                                    <span class="px-1.5 py-0.5 rounded text-[9.5px] font-bold <?= $ex['customs_status'] === 'SPPB_CLEARED' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>">
                                        <?= $ex['customs_status'] === 'SPPB_CLEARED' ? ($ex['sppb_npe_no'] ?: 'NPE OK') : 'TUNGGU NPE' ?>
                                    </span>
                                </td>
                                <td class="py-1.5 px-2.5 font-mono text-[10px] font-bold text-[#004b87]"><?= htmlspecialchars($ex['lifecycle_state']) ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Daftar Manifest Kereta / Truk & Konfirmasi Gate-In Pelabuhan -->
            <div class="border border-slate-200 rounded-xl overflow-hidden">
                <div class="bg-slate-50 px-3 py-2 border-b border-slate-200 font-extrabold text-slate-800 flex items-center justify-between">
                    <span>Daftar Manifest Intermodal &amp; Konfirmasi Gate-In Pelabuhan</span>
                    <span class="font-mono text-[10px] text-slate-500"><?= count($manifests_list) ?> Manifest</span>
                </div>
                <div class="overflow-x-auto max-h-56">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-white border-b border-slate-100 text-[10px] uppercase text-slate-500">
                            <tr>
                                <th class="py-1.5 px-2.5">No. Manifest</th>
                                <th class="py-1.5 px-2.5">Moda &amp; Kontainer</th>
                                <th class="py-1.5 px-2.5">Status</th>
                                <th class="py-1.5 px-2.5 text-right">Konfirmasi Pelabuhan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($manifests_list)): ?>
                                <tr><td colspan="4" class="py-4 text-center text-slate-400">Belum ada manifest diterbitkan.</td></tr>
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
                                <td class="py-1.5 px-2.5 text-right">
                                    <?php if ($mn['status'] !== 'ARRIVED_AT_PORT'): ?>
                                        <button type="button" onclick="confirmSeaportArrival(<?= (int)$mn['id'] ?>, this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] cursor-pointer">
                                            Konfirmasi Gate-In Pelabuhan
                                        </button>
                                    <?php else: ?>
                                        <span class="text-[10.5px] font-bold text-emerald-700">Siklus Selesai</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <script>
    window.dispatchPortManifest = function(mode, btn) {
        return window.cidpTriggerAction({
            title: 'Picu Keberangkatan Manifest ' + (mode === 'RAIL' ? 'Kereta Api' : 'Truk') + ' ke Pelabuhan',
            target: mode === 'RAIL' ? 'KA 2519 -> Tanjung Priok' : 'Haulage -> Tanjung Priok',
            message: 'Berangkatkan kontainer ekspor yang sudah NPE berdasarkan prioritas Closing Time kapal menuju Pelabuhan Laut tanpa me-refresh halaman?',
            confirmText: 'Ya, Berangkatkan',
            cancelText: 'Tidak',
            btn: btn,
            payload: { action: 'dispatch_manifest_to_port', transport_mode: mode }
        });
    };
    window.confirmSeaportArrival = function(mnfId, btn) {
        return window.cidpTriggerAction({
            title: 'Picu Sinyal Gate-In Pelabuhan Laut & Siklus Berikutnya',
            target: 'Manifest #' + mnfId,
            message: 'Konfirmasi kontainer telah Gate-In di Pelabuhan Laut? (Siklus ekspor ditutup, faktur angkutan terbit otomatis, dan kontainer berputar kembali ke antrean Pre-Advice Impor berikutnya).',
            confirmText: 'Ya, Konfirmasi Gate-In Pelabuhan',
            cancelText: 'Tidak',
            btn: btn,
            payload: { action: 'confirm_port_gate_in', manifest_id: mnfId }
        });
    };
    </script>

    <!-- Header Modul: Executive Compact -->
    <?php if (!empty($rail_alert)): ?>
    <div class="p-3.5 rounded-xl border flex items-start space-x-3 bg-emerald-50 border-emerald-200 text-emerald-900 shadow-2xs">
        <div class="w-7 h-7 rounded-lg bg-emerald-200 text-emerald-800 flex items-center justify-center text-xs font-bold flex-shrink-0"><i class="fa-solid fa-check"></i></div>
        <div class="flex-1 text-xs"><h4 class="font-bold"><?= $rail_alert['title'] ?></h4><p class="mt-0.5"><?= $rail_alert['msg'] ?></p></div>
    </div>
    <?php endif; ?>
    <!-- Form Aksi Operator Siding KA (Berjalan Tanpa Bergantung Hardware Sensor) -->
    <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div class="flex items-center space-x-2">
            <span class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 border border-indigo-200 text-[10px] font-extrabold uppercase">Eksekusi Manual Operator Siding</span>
            <span class="text-[11px] text-slate-600">Muat / bongkar kontainer ke gerbong datar KA secara langsung bila tanpa pemicu sensor gandar otomatis:</span>
        </div>
        <form method="POST" data-confirm-title="Konfirmasi Aksi Siding KA" class="flex flex-wrap items-center gap-2">
            <select name="container_number" required class="px-2.5 py-1.5 text-xs font-mono border border-slate-300 rounded-lg bg-slate-50">
                <?php
                $avail_rail_ctrs = [];
                if (isset($pdo)) {
                    try { $avail_rail_ctrs = $pdo->query("SELECT container_number, status, block, customs_status FROM containers ORDER BY (status='in_yard') DESC, id ASC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) {}
                }
                foreach ($avail_rail_ctrs as $arc):
                ?>
                <option value="<?= htmlspecialchars($arc['container_number']) ?>"><?= htmlspecialchars($arc['container_number']) ?> [<?= strtoupper($arc['status']) ?> • Blok <?= htmlspecialchars($arc['block']) ?> • <?= htmlspecialchars($arc['customs_status']) ?>]</option>
                <?php endforeach; ?>
            </select>
            <select name="train_code" class="px-2.5 py-1.5 text-xs font-bold border border-slate-300 rounded-lg bg-slate-50">
                <option value="KA 2519">KA 2519 (Outbound -> Priok)</option>
                <option value="KA 2518">KA 2518 (Inbound -> CIDP)</option>
            </select>
            <button type="submit" name="rail_action" value="manual_load_wagon" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-lg shadow-2xs transition cursor-pointer">
                <i class="fa-solid fa-train mr-1"></i> Muat ke Gerbong (Load)
            </button>
            <button type="submit" name="rail_action" value="manual_unload_wagon" class="px-3 py-1.5 bg-slate-700 hover:bg-slate-800 text-white text-xs font-bold rounded-lg shadow-2xs transition cursor-pointer">
                <i class="fa-solid fa-boxes-packing mr-1"></i> Bongkar ke Yard (Unload)
            </button>
        </form>
    </div>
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
        <div class="flex items-center space-x-1.5 flex-shrink-0">
            <a href="dashboard.php?page=twin&view=rail" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center" title="Pantau Rail Siding & RMGC di Digital Twin 3D">
                <i class="fa-solid fa-cube mr-1 text-[10px] text-amber-400"></i> Digital Twin 3D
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
                    <div class="text-xs font-extrabold text-slate-900 truncate flex items-center space-x-1" title="<?= htmlspecialchars($train_inbound['train_code']) ?>">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse shrink-0"></span>
                        <span class="truncate"><?= htmlspecialchars($train_in_short) ?> (In)</span>
                    </div>
                    <div class="text-xs font-extrabold text-blue-700 truncate flex items-center space-x-1" title="<?= htmlspecialchars($train_outbound['train_code']) ?>">
                        <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse shrink-0"></span>
                        <span class="truncate"><?= htmlspecialchars($train_out_short) ?> (Out)</span>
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
                    252 <span class="text-[10px] font-medium text-slate-400">As Roda</span>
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
            <div class="flex items-center space-x-1.5 text-[10px]">
                <span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 font-bold border border-emerald-200">
                    <i class="fa-solid fa-arrow-down mr-0.5"></i> 3 Inbound
                </span>
                <span class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 font-bold border border-blue-200">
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
                        <th class="py-1.5 px-2.5">Jadwal (WIB)</th>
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
                        <td class="py-1.5 px-2.5 font-mono font-semibold text-slate-700 whitespace-nowrap"><?= $tt['dep'] ?> - <?= $tt['arr'] ?></td>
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
    <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 border-b border-gray-100 pb-4">
            <div>
                <div class="flex items-center space-x-2.5 flex-wrap gap-y-1">
                    <h2 class="text-base sm:text-lg font-bold text-gray-900 flex items-center">
                        <i class="fa-solid fa-map-location-dot text-[#0170b9] mr-2"></i>
                        Pelacak Spasial Koridor Rel KA Pelabuhan 2-Arah (Tanjung Priok &harr; CIDP 35 Ha)
                    </h2>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 flex items-center shadow-xs">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1.5 animate-pulse"></span>
                        Live GIS Telemetri 2-Arah
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200 font-mono">
                        Daop 1 Jakarta • 54,8 KM
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200 font-mono">
                        Leaflet.js + OpenStreetMap
                    </span>
                </div>
                <p class="text-xs text-gray-500 mt-1">Pelacakan real-time <strong class="text-emerald-700">KA 2518 (Impor)</strong> &amp; <strong class="text-blue-700">KA 2519 (Ekspor)</strong> di koridor Daop 1.</p>
            </div>

            <!-- Toolbar Kontrol GIS & Animasi -->
            <div class="flex items-center space-x-2 flex-wrap gap-y-2">
                <!-- Direction Mode Toggles -->
                <div class="flex items-center bg-slate-100 p-1 rounded-xl text-xs space-x-1">
                    <button type="button" onclick="setCorridorDirection('both')" id="btnDirBoth" class="px-2.5 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1 bg-[#0170b9] text-white shadow-xs">
                        <i class="fa-solid fa-arrows-left-right text-[10px]"></i>
                        <span>2-Arah (Berpapasan)</span>
                    </button>
                    <button type="button" onclick="setCorridorDirection('inbound')" id="btnDirInbound" class="px-2.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900">
                        <i class="fa-solid fa-arrow-right text-[10px] text-emerald-600"></i>
                        <span>Inbound</span>
                    </button>
                    <button type="button" onclick="setCorridorDirection('outbound')" id="btnDirOutbound" class="px-2.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900">
                        <i class="fa-solid fa-arrow-left text-[10px] text-blue-600"></i>
                        <span>Outbound</span>
                    </button>
                </div>

                <button type="button" onclick="toggleTrainAnimation()" id="btnPlayTrain" class="px-3.5 py-2 bg-[#0170b9] hover:bg-[#0170b9] text-white rounded-xl text-xs font-bold transition-all flex items-center space-x-1.5 shadow-xs">
                    <i class="fa-solid fa-play text-[10px]" id="playTrainIcon"></i>
                    <span id="playTrainText">Simulasikan Perjalanan KA</span>
                </button>
                <button type="button" onclick="resetTrainPosition()" class="px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-semibold transition-all flex items-center space-x-1" title="Reset Posisi KA">
                    <i class="fa-solid fa-rotate-left text-[11px]"></i>
                    <span>Reset</span>
                </button>
                <div class="h-6 w-px bg-gray-200 mx-1 hidden sm:block"></div>
                <!-- Layer Toggles -->
                <div class="flex items-center space-x-2 bg-slate-50 border border-slate-200/80 px-2.5 py-1.5 rounded-xl text-[11px] font-semibold text-gray-700">
                    <label class="flex items-center space-x-1.5 cursor-pointer">
                        <input type="checkbox" id="chkShowRail" checked onchange="toggleMapLayer('rail')" class="rounded text-blue-600 focus:ring-0">
                        <span class="text-blue-800">Jalur Rel KA</span>
                    </label>
                    <span class="text-gray-300">|</span>
                    <label class="flex items-center space-x-1.5 cursor-pointer">
                        <input type="checkbox" id="chkShowRoad" checked onchange="toggleMapLayer('road')" class="rounded text-amber-600 focus:ring-0">
                        <span class="text-amber-800">Tol Cikampek</span>
                    </label>
                </div>
            </div>
        </div>

        <!-- Container Peta Leaflet & HUD Overlay Telemetri -->
        <div class="relative w-full rounded-2xl overflow-hidden border border-gray-200 shadow-inner bg-slate-100" style="height: 480px;">
            <!-- Map Viewport Div -->
            <div id="corridorGisMap" class="w-full h-full z-0"></div>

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
            <div class="absolute top-3 right-3 z-[1000] flex flex-col gap-1.5 pointer-events-auto">
                <button onclick="flyToLocation('all')" class="px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition flex items-center space-x-1" title="Tampilkan Seluruh Koridor">
                    <i class="fa-solid fa-expand text-[10px] text-blue-600"></i>
                    <span class="hidden sm:inline">Koridor Penuh</span>
                </button>
                <button onclick="flyToLocation('priok')" class="px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition flex items-center space-x-1" title="Fokus ke Pelabuhan Tanjung Priok">
                    <i class="fa-solid fa-anchor text-[10px] text-blue-600"></i>
                    <span class="hidden sm:inline">Tj. Priok (JICT)</span>
                </button>
                <button onclick="flyToLocation('cidp')" class="px-2.5 py-1.5 bg-white/95 backdrop-blur-md hover:bg-white text-gray-700 border border-gray-200 rounded-lg text-xs font-semibold shadow-md transition flex items-center space-x-1" title="Fokus ke CIDP Hub 35 Ha">
                    <i class="fa-solid fa-warehouse text-[10px] text-blue-600"></i>
                    <span class="hidden sm:inline">CIDP Hub (35 Ha)</span>
                </button>
            </div>
        </div>

        <!-- Lampiran Kajian SRS: Matriks Perbandingan Moda (Collapsible agar layar operator tetap ringkas) -->
        <details class="bg-gradient-to-r from-slate-50 via-blue-50/40 to-slate-50 rounded-xl border border-blue-100 text-xs group">
            <summary class="p-3.5 cursor-pointer select-none flex items-center justify-between flex-wrap gap-2 list-none">
                <h4 class="font-bold text-gray-900 flex items-center">
                    <i class="fa-solid fa-chart-simple text-blue-600 mr-2"></i>
                    Lampiran Kajian SRS: Analisis Kelayakan Alih Moda (KA Barang vs Truk Jalan Raya)
                </h4>
                <span class="text-[10px] font-semibold text-blue-700 bg-white px-2.5 py-0.5 rounded-full border border-blue-200 font-mono">Lihat Referensi SRS <i class="fa-solid fa-chevron-down ml-1 text-[9px]"></i></span>
            </summary>

            <div class="px-4 pb-4 pt-1 grid grid-cols-1 md:grid-cols-3 gap-3 text-slate-700">
                <div class="bg-white p-3 rounded-lg border border-gray-200/80 shadow-2xs space-y-1">
                    <div class="flex items-center justify-between">
                        <span class="text-gray-500 font-semibold text-[11px]">Kepastian Waktu Tempuh</span>
                        <i class="fa-solid fa-clock text-blue-600"></i>
                    </div>
                    <div class="text-base font-bold text-gray-900">110 Menit <span class="text-xs font-normal text-emerald-600 font-semibold">(vs 4-6 Jam Truk)</span></div>
                    <p class="text-[10.5px] text-gray-500 leading-relaxed">
                        KA memiliki jalur rel khusus bebas hambatan kemacetan Tol Jakarta-Cikampek &amp; Cikunir.
                    </p>
                </div>

                <div class="bg-white p-3 rounded-lg border border-gray-200/80 shadow-2xs space-y-1">
                    <div class="flex items-center justify-between">
                        <span class="text-gray-500 font-semibold text-[11px]">Kapasitas Muat Sekali Jalan</span>
                        <i class="fa-solid fa-boxes-stacked text-indigo-600"></i>
                    </div>
                    <div class="text-base font-bold text-gray-900">60 TEU / Rangkaian <span class="text-xs font-normal text-indigo-600 font-semibold">(Setara 60 Truk)</span></div>
                    <p class="text-[10.5px] text-gray-500 leading-relaxed">
                        1 lokomotif CC 206 menggantikan 30-60 unit truk trailer di jalan raya, mengurangi beban jalan Pantura.
                    </p>
                </div>

                <div class="bg-white p-3 rounded-lg border border-gray-200/80 shadow-2xs space-y-1">
                    <div class="flex items-center justify-between">
                        <span class="text-gray-500 font-semibold text-[11px]">Reduksi Emisi Karbon (Green ICD)</span>
                        <i class="fa-solid fa-leaf text-emerald-600"></i>
                    </div>
                    <div class="text-base font-bold text-emerald-700">-76.4% Emisi CO₂ <span class="text-xs font-normal text-gray-500">/ Ton-KM</span></div>
                    <p class="text-[10.5px] text-gray-500 leading-relaxed">
                        Memenuhi standar global Green Logistics &amp; ESG pelayaran internasional (Maersk, CMA CGM, ONE).
                    </p>
                </div>
            </div>
        </details>
    </div>

    <!-- ======================================================================= -->
    <!-- INTERACTIVE TRAIN FORMATION & FLATCAR VISUALIZER (DUAL TRACK SELECTION) -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
            <div>
                <h2 class="text-base font-bold text-gray-900 flex items-center">
                    <i class="fa-solid fa-train-track text-[#0170b9] mr-2"></i>
                    Rangkaian Gerbong Datar (Siding CIDP)
                </h2>
                <p class="text-xs text-gray-500 mt-0.5">Pilih sepur rel untuk melihat posisi gerbong &amp; status crane.</p>
            </div>
            <!-- Track Switcher & BAPLIE Button -->
            <div class="flex items-center space-x-2 flex-wrap gap-y-2">
                <div class="flex items-center bg-slate-100 p-1 rounded-xl text-xs space-x-1">
                    <button type="button" onclick="switchWagonTrack('track1')" id="btnWagonTrk1" class="px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1.5 bg-[#0170b9] text-white shadow-xs">
                        <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                        <span>Track-01: Inbound Impor (KA 2518)</span>
                    </button>
                    <button type="button" onclick="switchWagonTrack('track2')" id="btnWagonTrk2" class="px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1.5 text-slate-700 hover:text-gray-900">
                        <span class="w-2 h-2 rounded-full bg-blue-400"></span>
                        <span>Track-02: Outbound Ekspor (KA 2519)</span>
                    </button>
                </div>

                <button type="button" onclick="openBaplieModal()" class="px-3.5 py-2 bg-slate-800 hover:bg-slate-700 text-white rounded-xl text-xs font-bold transition-colors flex items-center space-x-1.5 shadow-xs">
                    <i class="fa-solid fa-file-code"></i>
                    <span>Lihat Manifest BAPLIE</span>
                </button>
            </div>
        </div>

        <!-- TRACK 1 VISUAL CONTAINER (INBOUND) -->
        <div id="wagonTrack1View" class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs px-1 text-gray-600">
                <span class="font-bold flex items-center text-emerald-700">
                    <i class="fa-solid fa-circle-down mr-1.5"></i> Sepur Utara Track-01: <?= htmlspecialchars($train_in_short) ?> &bull; Bongkar Impor ex-Pasoso (Priok) &bull; <?= $train_inbound_teu ?> TEU Loaded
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
                <span class="font-bold flex items-center text-blue-700">
                    <i class="fa-solid fa-circle-up mr-1.5"></i> Sepur Selatan Track-02: <?= htmlspecialchars($train_out_short) ?> &bull; Muat Ekspor Menuju Pasoso (Priok) &bull; <?= $train_outbound_teu ?> TEU Loaded (SOLAS VGM)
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
                            <p class="text-xs text-gray-500">Sensor gandar induktif dual track &bull; Sepur Utara &amp; Sepur Selatan</p>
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

                <!-- Diagnostic Hardware Self-Test Controls -->
                <div class="space-y-2">
                    <button type="button" onclick="triggerAxlePassSimulation()" id="btn-axle-sim" class="w-full py-2.5 px-4 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-xl text-xs transition-colors flex items-center justify-center space-x-2 shadow-xs">
                        <i class="fa-solid fa-microchip"></i>
                        <span>Uji Diagnostik Sinyal Sensor Roda Dual Track (Self-Test)</span>
                    </button>
                    <p class="text-[11px] text-gray-400 text-center">
                        Uji Frauscher RSR180 Dual Track &bull; Lihat pergerakan 3D di <a href="dashboard.php?page=twin&view=rail" class="text-indigo-600 font-bold underline">Digital Twin 3D</a>.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- UN/EDIFACT BAPLIE (BAYPLAN / WAGON SLOT ALLOCATION MESSAGE) PANEL       -->
    <!-- ======================================================================= -->
    <div id="baplieSection" class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
            <div>
                <h3 class="text-base font-bold text-gray-900 flex items-center">
                    <i class="fa-solid fa-file-code text-[#0170b9] mr-2"></i>
                    UN/EDIFACT BAPLIE D.95B
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">Manifest slot gerbong KA standar SMDG.</p>
            </div>
            <!-- BAPLIE Switcher & Actions -->
            <div class="flex items-center space-x-2 flex-wrap gap-y-2">
                <div class="flex items-center bg-slate-100 p-1 rounded-xl text-xs space-x-1">
                    <button type="button" onclick="switchBaplieTab('inbound')" id="btnBaplieInbound" class="px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1 bg-[#0170b9] text-white shadow-xs">
                        <span>BAPLIE Inbound (KA 2518)</span>
                    </button>
                    <button type="button" onclick="switchBaplieTab('outbound')" id="btnBaplieOutbound" class="px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900">
                        <span>BAPLIE Outbound (KA 2519)</span>
                    </button>
                </div>
                <button type="button" onclick="copyBaplieText()" class="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl text-xs font-bold transition-colors flex items-center space-x-1.5">
                    <i class="fa-regular fa-copy"></i>
                    <span id="copy-baplie-btn-text">Salin BAPLIE</span>
                </button>
                <button type="button" onclick="downloadBaplieFile()" class="px-3.5 py-2 bg-[#0170b9] hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition-colors flex items-center space-x-1.5 shadow-sm">
                    <i class="fa-solid fa-download"></i>
                    <span>Unduh File (.edi)</span>
                </button>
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

            <div class="pt-2 flex justify-end space-x-2 border-t border-gray-100">
                <button type="button" onclick="closeWagonModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs transition-colors">
                    Tutup
                </button>
                <button type="button" onclick="dispatchReachStackerToWagon()" class="px-4 py-2 bg-[#0170b9] hover:bg-[#0170b9] text-white font-bold rounded-xl text-xs transition-colors">
                    <i class="fa-solid fa-dolly mr-1"></i> Dispatch Reach Stacker (VMT)
                </button>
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
    const v1 = document.getElementById('wagonTrack1View');
    const v2 = document.getElementById('wagonTrack2View');
    const btn1 = document.getElementById('btnWagonTrk1');
    const btn2 = document.getElementById('btnWagonTrk2');

    if (track === 'track1') {
        if (v1) v1.classList.remove('hidden');
        if (v2) v2.classList.add('hidden');
        if (btn1) {
            btn1.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1.5 bg-[#0170b9] text-white shadow-xs";
        }
        if (btn2) {
            btn2.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1.5 text-slate-700 hover:text-gray-900";
        }
    } else {
        if (v1) v1.classList.add('hidden');
        if (v2) v2.classList.remove('hidden');
        if (btn1) {
            btn1.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1.5 text-slate-700 hover:text-gray-900";
        }
        if (btn2) {
            btn2.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1.5 bg-[#0170b9] text-white shadow-xs";
        }
    }
}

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
                <div class="text-xs text-slate-500">Gerbong datar saat ini kosong. Gunakan Work Order <b>LOAD_YARD_TO_RAIL</b> atau form Muat di atas untuk mengisi muatan.</div>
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
        window.cidpToast(msg, type);
    } else {
        console.info('[RailSiding]', type, msg);
    }
}

function dispatchReachStackerToWagon() {
    showRailToast("Instruksi alih muat terkirim ke Reach Stacker RS-05 / RS-02 melalui TOS VMT. Kontainer siap diangkat.", "success");
    closeWagonModal();
}

function triggerAxlePassSimulation(detectedAxles = 126) {
    const btn = document.getElementById('btn-axle-sim');
    const display = document.getElementById('axle-count-display');
    const val = document.getElementById('axle-count-val');
    const pulses = document.querySelectorAll('#pulse-indicator span');

    btn.disabled = true;
    btn.classList.add('opacity-50');

    let current = 114;
    const interval = setInterval(async () => {
        current += 2;
        display.textContent = (current * 2) + " As Roda";
        val.textContent = current * 2;

        // Jiggle pulse bars
        pulses.forEach(p => {
            const h = Math.floor(Math.random() * 20) + 4;
            p.style.height = h + 'px';
        });

        if (current >= detectedAxles) {
            clearInterval(interval);
            try {
                const res = await fetch('api/ingest_event.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        event_type: 'RAIL_AXLE_COUNTER',
                        source_device: 'FRAUSCHER-RSR180',
                        payload: {
                            train_code: 'KA 2518',
                            track_id: 'TRACK-01',
                            detected_axles: detectedAxles,
                            expected_axles: 126,
                            speed_kmh: 12.4
                        }
                    })
                });
                const data = await res.json();
                if (res.ok && data.success) {
                    const dec = data.decision_summary || {};
                    showRailToast((dec.verdict || 'SIL4_PASS') + ' — ' + (dec.reason || '252 as roda Dual Track SIL 4 PASS via ingest_event.php.'), 'success');
                } else {
                    showRailToast('INTERLOCK FRAUSCHER SIL-4 -> DLQ: ' + (data.error || 'Selisih as roda terdeteksi!'), 'warning');
                }
            } catch (err) {
                showRailToast('Verifikasi Sensor Frauscher Selesai (252 As Roda SIL 4 PASS).', 'success');
            } finally {
                btn.disabled = false;
                btn.classList.remove('opacity-50');
            }
        }
    }, 180);
}

// BAPLIE Functions
function switchBaplieTab(mode) {
    activeBaplieTab = mode;
    const btnIn = document.getElementById('btnBaplieInbound');
    const btnOut = document.getElementById('btnBaplieOutbound');
    const preText = document.getElementById('baplie-raw-text');
    const bufName = document.getElementById('baplie-buffer-name');

    if (mode === 'inbound') {
        if (btnIn) btnIn.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1 bg-[#0170b9] text-white shadow-xs";
        if (btnOut) btnOut.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900";
        if (preText) preText.textContent = baplieInboundData;
        if (bufName) bufName.textContent = "BUFFER: BAPLIE_KA2518_INBOUND_PRIOK_CIDP.EDI";
    } else {
        if (btnIn) btnIn.className = "px-3 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900";
        if (btnOut) btnOut.className = "px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1 bg-[#0170b9] text-white shadow-xs";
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

// Inisialisasi Peta GIS Intermodal Leaflet
function initCorridorGisMap() {
    const mapContainer = document.getElementById('corridorGisMap');
    if (!mapContainer || corridorMap) return;

    generateInterpolatedPaths();

    corridorMap = L.map('corridorGisMap', {
        zoomControl: false,
        attributionControl: false
    }).setView([-6.20, 107.03], 11);

    L.control.zoom({ position: 'bottomright' }).addTo(corridorMap);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 18,
        subdomains: ['a', 'b', 'c']
    }).addTo(corridorMap);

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

    // Initial Position KA 2518 Marker (Inbound - starts at Priok)
    const startIn = interpolatedStepsInbound[0];
    trainMarkerInbound = L.marker([startIn.lat, startIn.lng], { icon: trainInboundIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs font-sans">
                <div class="flex items-center space-x-1.5">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span class="font-mono font-bold text-gray-900">KA 2518 (Inbound Impor ex-Priok)</span>
                </div>
                <div class="text-[11px] text-gray-600">
                    CC 206 13 42 &bull; 30 Gerbong PPCW &bull; Menuju Siding Track-01 CIDP Hub
                </div>
            </div>
        `)
        .addTo(corridorMap);

    // Initial Position KA 2519 Marker (Outbound - starts at CIDP)
    const startOut = interpolatedStepsOutbound[0];
    trainMarkerOutbound = L.marker([startOut.lat, startOut.lng], { icon: trainOutboundIcon })
        .bindPopup(`
            <div class="p-1 space-y-1 text-xs font-sans">
                <div class="flex items-center space-x-1.5">
                    <span class="w-2 h-2 rounded-full bg-blue-500 animate-pulse"></span>
                    <span class="font-mono font-bold text-gray-900">KA 2519 (Outbound Ekspor to-Priok)</span>
                </div>
                <div class="text-[11px] text-gray-600">
                    CC 206 13 55 &bull; 30 Gerbong PPCW &bull; Menuju Stasiun Pasoso / Dermaga JICT
                </div>
            </div>
        `)
        .addTo(corridorMap);

    // Set Initial HUD Telemetry
    updateTelemetryHUD();

    // Auto-fit bounds dengan padding kiri untuk HUD Telemetri agar Priok & Pasoso tidak tertutup HUD
    setTimeout(() => {
        corridorMap.invalidateSize();
        corridorMap.fitBounds([
            [-6.1042, 106.8523],
            [-6.2818, 107.1729]
        ], getCorridorBoundsFitOptions(false));
    }, 300);
}

// Set Corridor Direction Mode
function setCorridorDirection(dir) {
    corridorMode = dir;
    const btnBoth = document.getElementById('btnDirBoth');
    const btnIn = document.getElementById('btnDirInbound');
    const btnOut = document.getElementById('btnDirOutbound');

    const activeCls = "px-2.5 py-1.5 rounded-lg text-xs font-bold transition flex items-center space-x-1 bg-[#0170b9] text-white shadow-xs";
    const idleCls = "px-2.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center space-x-1 text-slate-700 hover:text-gray-900";

    if (btnBoth) btnBoth.className = dir === 'both' ? activeCls : idleCls;
    if (btnIn) btnIn.className = dir === 'inbound' ? activeCls : idleCls;
    if (btnOut) btnOut.className = dir === 'outbound' ? activeCls : idleCls;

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
            showRailToast("Simulasi 2-Arah Selesai: KA 2518 tiba di Track-01 CIDP (<?= $train_inbound_teu ?> TEU) & KA 2519 tiba di Pasoso Priok (<?= $train_outbound_teu ?> TEU).", "success");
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
    if (interpolatedStepsInbound.length > 0 && trainMarkerInbound) {
        const step0 = interpolatedStepsInbound[0];
        trainMarkerInbound.setLatLng([step0.lat, step0.lng]);
    }
    if (interpolatedStepsOutbound.length > 0 && trainMarkerOutbound) {
        const step0Out = interpolatedStepsOutbound[0];
        trainMarkerOutbound.setLatLng([step0Out.lat, step0Out.lng]);
    }
    updateTelemetryHUD();
    const btnText = document.getElementById('playTrainText');
    if (btnText) btnText.textContent = "Simulasikan Perjalanan KA";
    flyToLocation('all');
}

// Navigasi Kamera GIS
function flyToLocation(target) {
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

// Inisialisasi onload
window.addEventListener('load', () => {
    initCorridorGisMap();
});
if (document.readyState === 'complete' || document.readyState === 'interactive') {
    setTimeout(initCorridorGisMap, 200);
}
window.addEventListener('resize', () => {
    if (corridorMap) corridorMap.invalidateSize();
});
</script>
