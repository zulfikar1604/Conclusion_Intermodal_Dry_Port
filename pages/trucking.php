<?php
// =============================================================================
// MODUL: MANAJEMEN TRUCKING & ARMADA LANGSIR (TMS - FLEET & GATE TRAFFIC)
// File: pages/trucking.php
// CIDP DPMS — Conclusion Intermodal Dry Port Management System
// Pilar: TMS (Transportation Management System)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/gate_lanes_helper.php';
cidp_ensure_gate_schema($pdo);
if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
    cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
}
$gate_lanes_catalog = cidp_gate_lane_catalog();
$inbound_lanes_list = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'IN'));
$outbound_lanes_list = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'OUT'));

// Ambil data truk dari database (termasuk Pre-Advice 'scheduled' di luar terminal)
$raw_trucks = [];
$apptsByCtr = [];
$apptsByPlate = [];
$pgByCtr = [];
try {
    $stmt = $pdo->query("SELECT * FROM trucks ORDER BY FIELD(status, 'at_gate', 'in_yard', 'loading', 'queuing', 'gate_out', 'scheduled'), GREATEST(COALESCE(UNIX_TIMESTAMP(gate_out_time), 0), COALESCE(UNIX_TIMESTAMP(gate_in_time), 0), COALESCE(UNIX_TIMESTAMP(created_at), 0)) DESC, id DESC");
    $raw_trucks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stApAll = $pdo->query("SELECT appointment_code, truck_plate, container_number, slot_start, slot_end, gate_lane, status FROM truck_appointments WHERE status IN ('BOOKED','CHECKED_IN') ORDER BY id DESC LIMIT 400");
    foreach ($stApAll->fetchAll(PDO::FETCH_ASSOC) as $apr) {
        $acn = strtoupper(trim((string)($apr['container_number'] ?? '')));
        $apl = strtoupper(trim((string)($apr['truck_plate'] ?? '')));
        if ($acn !== '' && !isset($apptsByCtr[$acn])) $apptsByCtr[$acn] = $apr;
        if ($apl !== '' && !isset($apptsByPlate[$apl])) $apptsByPlate[$apl] = $apr;
    }
    $pgByPlate = [];
    $stPgMap = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, status, anomaly_code, resolution_status, gate_out_completed_at FROM preadvice WHERE status IN ('SCHEDULED','HOLD_ANOMALY','ARRIVED') ORDER BY (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, id DESC LIMIT 1000");
    foreach ($stPgMap->fetchAll(PDO::FETCH_ASSOC) as $pgr) {
        $pcn = strtoupper(trim((string)($pgr['container_number'] ?? '')));
        $ppl = strtoupper(trim((string)($pgr['truck_plate'] ?? '')));
        if ($pcn !== '' && !isset($pgByCtr[$pcn])) $pgByCtr[$pcn] = $pgr;
        if ($ppl !== '' && !isset($pgByPlate[$ppl])) {
            $pgByPlate[$ppl] = $pgr;
        }
    }
} catch (Exception $e) {
    $raw_trucks = [];
}

// Data Gerbang 6-In / 4-Out, Posisi Lapangan & Alat Berat
$lanes_in  = array_map(fn($l) => $l['name'], $inbound_lanes_list);
$lanes_out = array_map(fn($l) => $l['name'], $outbound_lanes_list);

$yard_locations = [
    'scheduled' => 'Di Luar Terminal (Manifest Pre-Advice EDI)',
    'loading' => 'Slot Blok B / Bay 08 (Proses Lift-Off oleh RS-02)',
    'in_yard' => 'Jalur Sirkulasi Blok A / Koridor Buffer Gate–Yard',
    'at_gate' => 'Kompleks Gate-In & Jembatan Timbang VGM 80T',
    'queuing' => 'Jalur Antrian Pra-Gerbang Luar (Pre-Gate Buffer)',
    'gate_out' => 'Plaza Gate-Out (Selesai Keluar Menuju Tol)'
];

$assigned_rs = [
    'RTG-02 (Budi Santoso)',
    'RTG-03 (Agus Prayitno)',
    'RTG-04 (Slamet Riyadi)',
    'RTG-05 (Wahyu Hidayat)',
    'RTG-01 (Hendro Wijaya)',
    'RS-03 (Dedi Suryadi)',
    'RS-04 (Eko Prasetyo)'
];

// 1. Truk Eksternal (Highway Drayage / Angkutan Jalan Tol)
$external_trucks = [];
$extDoneTatSum = 0.0;
$extDoneTatCnt = 0;
$extRunTatSum  = 0.0;
$extRunTatCnt  = 0;
foreach ($raw_trucks as $idx => $t) {
    $t['fleet_type'] = 'external';
    $t['fleet_label'] = 'Truk Eksternal (Highway)';
    $t['unit_model'] = 'Highway Drayage Prime Mover';
    $t['do_number'] = $t['do_number'] ?? ('DO-2026/CIDP/' . str_pad($idx + 101, 4, '0', STR_PAD_LEFT));
    $t['driver_sim'] = $t['driver_sim'] ?? ('SIM B2 Umum #' . (982100 + $idx));
    $resolvedInCode = !empty($t['gate_lane'])
        ? cidp_normalize_gate_lane($t['gate_lane'], 'IN')
        : $inbound_lanes_list[$idx % count($inbound_lanes_list)]['code'];
    $tCtrKey = strtoupper(trim((string)($t['container_number'] ?? '')));
    $tPltKey = strtoupper(trim((string)($t['license_plate'] ?? '')));
    $tAppt   = ($tCtrKey !== '' && isset($apptsByCtr[$tCtrKey])) ? $apptsByCtr[$tCtrKey] : ($tPltKey !== '' && isset($apptsByPlate[$tPltKey]) ? $apptsByPlate[$tPltKey] : null);
    $tPgRow  = ($tCtrKey !== '' && isset($pgByCtr[$tCtrKey])) ? $pgByCtr[$tCtrKey] : (($tPltKey !== '' && isset($pgByPlate[$tPltKey])) ? $pgByPlate[$tPltKey] : null);
    $tRefCtr = cidp_extract_truck_ref_container($t, $tPgRow);
    if (!$tPgRow && $tRefCtr !== '' && isset($pgByCtr[$tRefCtr])) {
        $tPgRow = $pgByCtr[$tRefCtr];
    }
    $t['ref_container']    = $tRefCtr;
    $t['appointment_code'] = $tAppt['appointment_code'] ?? '';
    $t['appt_lane']        = $tAppt['gate_lane'] ?? $resolvedInCode;
    $t['pre_gate_code']    = $tPgRow['pre_gate_code'] ?? '';
    $t['pa_has_anomaly']   = (!empty($tPgRow['anomaly_code']) && (($tPgRow['resolution_status'] ?? 'NONE') !== 'OVERRIDDEN_APPROVED')) || (($tPgRow['status'] ?? '') === 'HOLD_ANOMALY');
    $resolvedOutCode = !empty($t['gate_out_lane'])
        ? cidp_normalize_gate_lane($t['gate_out_lane'], 'OUT')
        : $outbound_lanes_list[$idx % count($outbound_lanes_list)]['code'];
    if (($t['status'] ?? '') === 'scheduled') {
        $t['gate_lane'] = 'Menunggu Sensor ANPR (6 Gate-In)';
    } elseif (($t['status'] ?? '') === 'gate_out') {
        $t['gate_lane'] = $gate_lanes_catalog[$resolvedOutCode]['name'] ?? $resolvedOutCode;
    } else {
        $t['gate_lane'] = $gate_lanes_catalog[$resolvedInCode]['name'] ?? $resolvedInCode;
    }
    $t['current_location'] = $yard_locations[$t['status']] ?? 'Area Lapangan';
    $t['handling_equipment'] = (!empty($t['container_number'])) ? $assigned_rs[$idx % count($assigned_rs)] : 'Menunggu Penugasan';

    // Data Timbangan VGM
    $has_cont = !empty($t['container_number']);
    $db_gross = floatval($t['weight_gross'] ?? 0);
    $db_tare = floatval($t['weight_tare'] ?? 0);
    if ($db_gross > 0 && $db_tare > 0) {
        $gross = $db_gross;
        $tare = $db_tare;
        $net = max(0, $gross - $tare);
    } else {
        $tare = 12500 + ($idx * 150);
        $net = $has_cont ? (14000 + ($idx * 2100)) : 0;
        $gross = $tare + $net;
    }

    $t['weight_tare'] = $tare;
    $t['weight_net'] = $net;
    $t['weight_gross'] = $gross;

    // Turnaround Time
    if (!empty($t['gate_in_time']) && !empty($t['gate_out_time'])) {
        $mins = max(1, round((strtotime($t['gate_out_time']) - strtotime($t['gate_in_time'])) / 60, 1));
        $t['tat_text'] = "{$mins} Menit (Selesai)";
        if ($mins <= 1440) {
            $extDoneTatSum += $mins;
            $extDoneTatCnt++;
        }
    } elseif (!empty($t['gate_in_time'])) {
        $mins = max(0, round((time() - strtotime($t['gate_in_time'])) / 60, 1));
        $t['tat_text'] = "{$mins} Menit (Berjalan)";
        if ($mins <= 1440) {
            $extRunTatSum += $mins;
            $extRunTatCnt++;
        }
    } else {
        $t['tat_text'] = "Menunggu Gate-In";
    }
    $external_trucks[] = $t;
}

// 2. Head Truck Langsir Internal (Terminal Tractor / Shunting Truck CIDP 35 Ha)
// Hanya aktif membawa kontainer jika di dalam terminal sudah ada kontainer aktif; jika terminal kosong tampil Siaga Standby
$active_inside_boxes = [];
try {
    $active_inside_boxes = $pdo->query("SELECT container_number, block FROM containers WHERE status IN ('in_yard','in_transit','on_rail') ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$tt1_box = $active_inside_boxes[0]['container_number'] ?? null;
$tt2_box = $active_inside_boxes[1]['container_number'] ?? null;

$internal_trucks = [
    [
        'id' => 901,
        'fleet_type' => 'internal_shunting',
        'fleet_label' => 'Head Truck Langsir (Internal CIDP)',
        'license_plate' => 'CDP-TT-01 (Kalmar Ottawa)',
        'unit_model' => 'Kalmar Ottawa T2 4x2 Terminal Tractor',
        'rfid_tag' => 'E280117000000000CDPTT01',
        'driver_name' => 'Yusuf Hakim',
        'driver_sim' => 'Lisensi Operator VMT #OP-014',
        'company' => 'CIDP Terminal Fleet (Internal)',
        'container_number' => $tt1_box,
        'status' => $tt1_box ? 'in_yard' : 'queuing',
        'mission_type' => 'shunting_rail_cfs',
        'mission_label' => $tt1_box ? 'Langsir KA Siding ↔ CFS Rampa' : 'Siaga Standby (Terminal Kosong)',
        'target_route' => 'Rel Siding Pasoso ↔ CFS Rampa D2',
        'do_number' => $tt1_box ? 'SHNT-2026/KA-CFS/041' : '-',
        'gate_lane' => 'Jalur Sirkulasi Internal 35 Ha',
        'current_location' => $tt1_box ? 'Jalur Sirkulasi Internal Siding KA ↔ CFS Gudang' : 'Pool Parkir Alat Berat (Idle)',
        'handling_equipment' => $tt1_box ? 'RTG-01 Pasoso' : 'Standby Idle',
        'weight_tare' => 8200,
        'weight_net' => $tt1_box ? 22400 : 0,
        'weight_gross' => $tt1_box ? 30600 : 8200,
        'gate_in_time' => $tt1_box ? date('Y-m-d H:i:s', strtotime('-15 minutes')) : null,
        'gate_out_time' => null,
        'tat_text' => $tt1_box ? '8.5 Menit (Siklus Langsir)' : 'Siaga Standby'
    ],
    [
        'id' => 902,
        'fleet_type' => 'internal_shunting',
        'fleet_label' => 'Head Truck Langsir (Internal CIDP)',
        'license_plate' => 'CDP-TT-02 (Terberg YT220)',
        'unit_model' => 'Terberg YT220 4x2 Heavy Duty Yard Tractor',
        'rfid_tag' => 'E280117000000000CDPTT02',
        'driver_name' => 'Bambang Hermawan',
        'driver_sim' => 'Lisensi Operator VMT #OP-015',
        'company' => 'CIDP Terminal Fleet (Internal)',
        'container_number' => $tt2_box,
        'status' => $tt2_box ? 'in_yard' : 'queuing',
        'mission_type' => 'shunting_yard_cfs',
        'mission_label' => $tt2_box ? 'Langsir Yard ↔ CFS Rampa' : 'Siaga Standby (Terminal Kosong)',
        'target_route' => 'Stacking Blok C ↔ CFS Rampa D4',
        'do_number' => $tt2_box ? 'SHNT-2026/YARD-CFS/089' : '-',
        'gate_lane' => 'Jalur Sirkulasi Internal 35 Ha',
        'current_location' => $tt2_box ? 'Rampa D4 Gudang Konsolidasi CFS' : 'Pool Parkir Alat Berat (Idle)',
        'handling_equipment' => $tt2_box ? 'RS-02 (Agus Setiawan)' : 'Standby Idle',
        'weight_tare' => 8400,
        'weight_net' => $tt2_box ? 19800 : 0,
        'weight_gross' => $tt2_box ? 28200 : 8400,
        'gate_in_time' => $tt2_box ? date('Y-m-d H:i:s', strtotime('-10 minutes')) : null,
        'gate_out_time' => null,
        'tat_text' => $tt2_box ? '7.2 Menit (Siklus Langsir)' : 'Siaga Standby'
    ],
    [
        'id' => 903,
        'fleet_type' => 'internal_shunting',
        'fleet_label' => 'Head Truck Langsir (Reserve Stand-By)',
        'license_plate' => 'KTT-03 (Terberg YT220)',
        'unit_model' => 'Terberg YT220 4x2 Heavy Duty Yard Tractor',
        'rfid_tag' => 'E28011700000000000KTT03',
        'driver_name' => 'Juan Gamaliel',
        'driver_sim' => 'Lisensi Operator KTT CIDP #OP-03',
        'company' => 'CIDP Terminal Fleet (Internal)',
        'container_number' => $tt2_box ?: '-',
        'status' => $tt2_box ? 'loading' : 'queuing',
        'mission_type' => 'shunting_rail_yard',
        'mission_label' => $tt2_box ? 'Langsir KA Siding ↔ Yard Blok A' : 'Siaga Standby (Cadangan)',
        'target_route' => 'Rel Siding Pasoso ↔ Yard Blok A',
        'do_number' => $tt2_box ? 'SHNT-2026/KA-YARD/112' : '-',
        'gate_lane' => 'Jalur Sirkulasi Internal 35 Ha',
        'current_location' => $tt2_box ? 'Siding Rel KA Pasoso (Proses Lift-On RTG)' : 'Pool Parkir Alat Berat (Standby)',
        'handling_equipment' => $tt2_box ? 'RTG-01 Pasoso (Lift-On Rel)' : 'Standby Idle',
        'weight_tare' => 8400,
        'weight_net' => $tt2_box ? 26850 : 0,
        'weight_gross' => $tt2_box ? 35250 : 8400,
        'gate_in_time' => $tt2_box ? date('Y-m-d H:i:s', strtotime('-12 minutes')) : null,
        'gate_out_time' => null,
        'tat_text' => '9.1 Menit (Siklus Langsir)'
    ]
];

// Gabungkan armada: internal shunting di baris atas untuk visualisasi demo
$trucks = array_merge($internal_trucks, $external_trucks);

$waitOutIds = [];
$waitOutClearance = [];
$flex_trucks = [];
$flex_counts = ['ALL' => 0, 'IMPORT' => 0, 'EXPORT' => 0, 'EMPTY' => 0, 'REEFER' => 0, 'CFS' => 0, 'DG' => 0, 'PICKUP' => 0, 'GATE_OUT' => 0];
$flex_lanes_in = ['IN-01', 'IN-02', 'IN-03', 'IN-04', 'IN-05', 'IN-06'];

try {
    ensure_integration_schema($pdo);
    if (function_exists('cidp_sync_preadvice_appointments')) {
        cidp_sync_preadvice_appointments($pdo, 0);
    }

    // 1. Ambil seluruh kandidat truk masuk fleksibel (Pre-Advice & Truk Siap Masuk)
    $paRows = $pdo->query("SELECT id, pre_gate_code, truck_plate, driver_name, company, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, shipping_line, booking_bl_number, consignee_shipper, target_block, arrival_mode, seal_number, actual_weight_kg, declared_weight_kg, anomaly_code, anomaly_title, resolution_status, status, created_at, eta, arrived_at, gate_in_scanned_at, action_recorded_at
        FROM preadvice
        WHERE status IN ('SCHEDULED','HOLD_ANOMALY') AND COALESCE(arrival_mode, 'TRUCK') = 'TRUCK'
        ORDER BY (LOWER(COALESCE(cargo_type,'')) IN ('lcl','dg','reefer')) DESC, id ASC
        LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($paRows as $pa) {
        $cn    = strtoupper(trim((string)($pa['container_number'] ?? '')));
        $flow  = strtoupper(trim((string)($pa['flow_direction'] ?? 'IMPORT_FULL')));
        $cargo = strtolower(trim((string)($pa['cargo_type'] ?? 'dry')));
        $load  = strtoupper(trim((string)($pa['load_status'] ?? ($flow === 'EMPTY_RETURN' ? 'EMPTY' : 'FULL'))));

        if ($cargo === 'lcl') $cat = 'CFS';
        elseif ($cargo === 'dg') $cat = 'DG';
        elseif ($cargo === 'reefer') $cat = 'REEFER';
        elseif ($flow === 'EMPTY_RETURN' || $cargo === 'empty' || $load === 'EMPTY') $cat = 'EMPTY';
        elseif ($flow === 'EXPORT_FULL') $cat = 'EXPORT';
        else $cat = 'IMPORT';

        $blk = strtoupper(trim((string)($pa['target_block'] ?? '')));
        if ($blk === '') {
            $blk = ($cat === 'CFS') ? 'CFS' : (($cat === 'DG') ? 'DG' : (($cat === 'REEFER') ? 'REEFER' : (($cat === 'EMPTY') ? 'EMPTY' : (($cat === 'EXPORT') ? 'C' : 'A'))));
        }
        $lane = ($cat === 'REEFER' || $cat === 'DG') ? 'IN-06' : (($cat === 'EMPTY') ? 'IN-05' : (($cat === 'CFS') ? 'IN-02' : 'IN-01'));
        $ruleOp = function_exists('cidp_resolve_block_operator')
            ? cidp_resolve_block_operator($pdo, $blk)
            : ['equipment_id' => 'RS-01', 'operator_name' => 'Budi Santoso'];
        $wt = (float)($pa['actual_weight_kg'] ?: ($pa['declared_weight_kg'] ?: ($cat === 'EMPTY' ? 3800 : 25400)));

        $apMatch = ($cn !== '' && isset($apptsByCtr[$cn])) ? $apptsByCtr[$cn] : null;
        $apLaneUse = !empty($apMatch['gate_lane']) ? strtoupper((string)$apMatch['gate_lane']) : $lane;
        $apSlotTxt = (!empty($apMatch['slot_start']) && !empty($apMatch['slot_end']))
            ? (date('d/m H:i', strtotime($apMatch['slot_start'])) . '–' . date('H:i', strtotime($apMatch['slot_end'])))
            : '';

        $flex_trucks[] = [
            'row_mode'    => 'GATE_IN',
            'cat'         => $cat,
            'code'        => $pa['pre_gate_code'] ?: ('TRK-' . $pa['id']),
            'pg_code'     => (string)($pa['pre_gate_code'] ?? ''),
            'plate'       => strtoupper(trim((string)($pa['truck_plate'] ?: 'B 9101 UIX'))),
            'driver'      => trim((string)($pa['driver_name'] ?: 'Sopir Mitra')),
            'company'     => trim((string)($pa['company'] ?: 'PT Ekspedisi Mitra')),
            'container'   => $cn,
            'size_type'   => $pa['size_type'] ?: '40FT HIGH CUBE',
            'flow'        => $flow,
            'cargo'       => $cargo,
            'line'        => $pa['shipping_line'] ?: 'Maersk Line',
            'party'       => $pa['consignee_shipper'] ?: 'Customer CIDP',
            'doc_no'      => $pa['booking_bl_number'] ?: '',
            'seal'        => $pa['seal_number'] ?: '',
            'weight_kg'   => $wt,
            'target_block'=> $blk,
            'gate_lane'   => $apLaneUse,
            'appointment_code' => (string)($apMatch['appointment_code'] ?? ''),
            'appt_slot_label'  => $apSlotTxt,
            'eq_id'       => $ruleOp['equipment_id'],
            'op_name'     => $ruleOp['operator_name'],
            'anomaly_code'=> (!empty($pa['anomaly_code']) && ($pa['resolution_status'] ?? 'NONE') !== 'OVERRIDDEN_APPROVED') ? $pa['anomaly_code'] : null,
            'event_ts'    => $pa['action_recorded_at'] ?? ($pa['gate_in_scanned_at'] ?? ($pa['eta'] ?? ($pa['created_at'] ?? null))),
        ];
    }

    // 2. Tambahkan kontainer siap jemput di Yard / Empty Depot yang BELUM memiliki truk penjemput aktif di dalam terminal
    $puRows = $pdo->query("SELECT c.*,
            (SELECT COUNT(*) FROM billing_invoices b WHERE b.container_number = c.container_number AND b.payment_status <> 'PAID') AS unpaid_cnt,
            (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1) AS active_pickup_plate,
            (SELECT ta.truck_plate FROM truck_appointments ta WHERE ta.container_number = c.container_number ORDER BY ta.id DESC LIMIT 1) AS appt_plate,
            (SELECT ta.booking_or_ro_number FROM truck_appointments ta WHERE ta.container_number = c.container_number ORDER BY ta.id DESC LIMIT 1) AS appt_doc_no
        FROM containers c
        WHERE c.status = 'in_yard'
          AND ((c.load_status = 'FULL' AND COALESCE(c.flow_direction, 'IMPORT_FULL') = 'IMPORT_FULL')
               OR (c.load_status = 'EMPTY' AND COALESCE(c.departure_mode, 'TRUCK') <> 'RAIL'))
        ORDER BY (c.lifecycle_state IN ('RESERVED','RELEASED')) DESC, c.id DESC
        LIMIT 16")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($puRows as $idxPu => $pr) {
        if (!empty($pr['active_pickup_plate'])) continue;
        $cn = strtoupper(trim((string)$pr['container_number']));
        $blk = strtoupper(trim((string)($pr['block'] ?: 'A')));
        $isFullPu = (($pr['load_status'] ?? 'FULL') === 'FULL');
        $customsOkPu = !$isFullPu || (($pr['customs_status'] ?? '') === 'SPPB_CLEARED' && ($pr['do_status'] ?? '') === 'RELEASED');
        $docReadyPu = $isFullPu
            ? ($customsOkPu && (int)($pr['unpaid_cnt'] ?? 0) === 0)
            : (in_array($pr['lifecycle_state'] ?? '', ['RESERVED', 'AVAILABLE'], true) && empty($pr['hold_flags']));
        $ruleOp = function_exists('cidp_resolve_block_operator')
            ? cidp_resolve_block_operator($pdo, $blk)
            : ['equipment_id' => 'RS-01', 'operator_name' => 'Budi Santoso'];
        $puPlate = $pr['appt_plate'] ?: sprintf('B %04d CKR', 9610 + $idxPu);
        $puApMatch = ($cn !== '' && isset($apptsByCtr[$cn])) ? $apptsByCtr[$cn] : null;
        $puLaneUse = !empty($puApMatch['gate_lane']) ? strtoupper((string)$puApMatch['gate_lane']) : 'IN-04';
        $puSlotTxt = (!empty($puApMatch['slot_start']) && !empty($puApMatch['slot_end']))
            ? (date('d/m H:i', strtotime($puApMatch['slot_start'])) . '–' . date('H:i', strtotime($puApMatch['slot_end'])))
            : '';

        $flex_trucks[] = [
            'row_mode'    => 'PICKUP_CHASSIS_IN',
            'cat'         => 'PICKUP',
            'code'        => 'JEMPUT-' . substr($cn, -4),
            'pg_code'     => '',
            'plate'       => $puPlate,
            'driver'      => 'Sopir Penjemput Chassis',
            'company'     => 'PT Armada Penjemput Resmi',
            'container'   => $cn,
            'size_type'   => $pr['size_type'] ?: '40FT HIGH CUBE',
            'flow'        => 'PICKUP_CHASSIS',
            'cargo'       => $pr['cargo_type'] ?: 'dry',
            'line'        => $pr['shipping_line'] ?: 'Maersk Line',
            'party'       => $pr['consignee_shipper'] ?: 'Consignee / Shipper',
            'doc_no'      => $pr['appt_doc_no'] ?: ($pr['do_number'] ?: ($pr['booking_bl_number'] ?: '')),
            'seal'        => $pr['seal_number'] ?: '',
            'weight_kg'   => 12000,
            'target_block'=> $blk,
            'gate_lane'   => $puLaneUse,
            'appointment_code' => (string)($puApMatch['appointment_code'] ?? ''),
            'appt_slot_label'  => $puSlotTxt,
            'eq_id'       => $ruleOp['equipment_id'],
            'op_name'     => $ruleOp['operator_name'],
            'doc_ready'   => $docReadyPu,
            'customs_ok'  => $customsOkPu,
            'anomaly_code'=> null,
            'event_ts'    => $pr['gate_in_time'] ?? ($pr['created_at'] ?? null),
        ];
    }

    // 3. HANYA tampilkan di kategori Siap Gate-Out jika truk SUDAH 100% SELESAI BONGKAR (Lift-Off / Stripping CFS) atau SUDAH SELESAI MUAT (Lift-On / LCL Stuffing)!
    $waitOutRows = cidp_fetch_ready_gate_out_trucks($pdo, 200);
    foreach ($waitOutRows as $wor) {
        $waitOutIds[(int)$wor['id']] = true;
        $isLclPuTrk = (($wor['mission_type'] ?? '') === 'lcl_pickup');
        $isPuTrk    = (($wor['job_type'] ?? 'drop_off') === 'pick_up') && !$isLclPuTrk;
        $wCtr       = strtoupper(trim((string)($wor['container_number'] ?? '')));
        $wBlk       = strtoupper(trim((string)($wor['target_block'] ?: ($isLclPuTrk ? 'CFS' : 'A'))));
        $wSavedOut  = strtoupper(trim((string)($wor['gate_out_lane'] ?? '')));
        $wLane      = $wSavedOut !== '' ? cidp_normalize_gate_lane($wSavedOut, 'OUT') : ($isLclPuTrk ? 'OUT-02' : ($isPuTrk ? 'OUT-01' : 'OUT-03'));
        $ruleOp  = function_exists('cidp_resolve_block_operator')
            ? cidp_resolve_block_operator($pdo, $wBlk)
            : ['equipment_id' => 'RS-01', 'operator_name' => 'Budi Santoso'];
        $wPlate  = strtoupper(trim((string)$wor['license_plate']));
        $wPgMatch = ($wCtr !== '' && isset($pgByCtr[$wCtr]) && ($pgByCtr[$wCtr]['status'] ?? '') === 'ARRIVED')
            ? (string)$pgByCtr[$wCtr]['pre_gate_code']
            : (($wPlate !== '' && isset($pgByPlate[$wPlate])) ? (string)$pgByPlate[$wPlate]['pre_gate_code'] : '');
        if (!function_exists('cidp_evaluate_gate_out_clearance') && is_file(__DIR__ . '/../api/dryport_flow_engine.php')) {
            require_once __DIR__ . '/../api/dryport_flow_engine.php';
        }
        $evalOutTrk = function_exists('cidp_evaluate_gate_out_clearance')
            ? cidp_evaluate_gate_out_clearance($pdo, [
                'truck_id'         => (int)$wor['id'],
                'truck_plate'      => $wPlate,
                'container_number' => $wCtr,
                'exit_mode'        => $isPuTrk ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS',
                'check_approval'   => true,
            ])
            : ['allowed' => false, 'billing_paid' => false, 'gate_out_approved' => false, 'can_approve' => false, 'unpaid_amount' => 0];
        $waitOutClearance[(int)$wor['id']] = $evalOutTrk;
        array_unshift($flex_trucks, [
            'row_mode'    => 'TRUCK_GATE_OUT',
            'cat'         => 'GATE_OUT',
            'code'        => 'OUT-' . $wor['id'],
            'pg_code'     => $wPgMatch,
            'plate'       => $wPlate,
            'driver'      => trim((string)($wor['driver_name'] ?: 'Pengemudi Terdaftar')),
            'company'     => trim((string)($wor['company'] ?: 'Ekspedisi Mitra')),
            'container'   => $isPuTrk ? $wCtr : ($isLclPuTrk ? ($wCtr ?: 'KARGO LCL') : 'CHASSIS KOSONG'),
            'raw_ctr'     => $isPuTrk ? $wCtr : '',
            'exit_mode'   => $isPuTrk ? 'PICKUP_CONTAINER' : 'EMPTY_CHASSIS',
            'size_type'   => $isLclPuTrk ? 'Selesai Muat LCL' : ($isPuTrk ? 'Selesai Lift-On' : 'Selesai Bongkar'),
            'flow'        => $isLclPuTrk ? 'LCL_PICKUP_OUT' : ($isPuTrk ? 'PICKUP_OUT' : 'DROP_OFF_EXIT'),
            'cargo'       => 'dry',
            'line'        => '-',
            'party'       => $wor['destination'] ?: 'Siap Keluar di Gate-Out',
            'doc_no'      => $wor['do_number'] ?: ($evalOutTrk['allowed'] ? 'SIAP KELUAR ✓' : (!$evalOutTrk['billing_paid'] ? 'TAGIHAN BELUM LUNAS' : 'BELUM SETUJU OUT')),
            'seal'        => '',
            'weight_kg'   => (float)($wor['weight_gross'] ?: 12000),
            'target_block'=> $wBlk,
            'gate_lane'   => $wLane,
            'eq_id'       => $ruleOp['equipment_id'],
            'op_name'     => $ruleOp['operator_name'],
            'anomaly_code'=> null,
            'event_ts'    => $wor['gate_in_time'] ?? ($wor['created_at'] ?? null),
            'clearance'   => $evalOutTrk,
        ]);
    }

    foreach ($flex_trucks as $ft) {
        $flex_counts['ALL']++;
        if (isset($flex_counts[$ft['cat']])) {
            $flex_counts[$ft['cat']]++;
        }
    }
} catch (Throwable $e) {}
?>

<div class="space-y-4">

    <?php
    $msStageCounts = ['ALL' => count($trucks), 'pregate' => 0, 'at_gate' => 0, 'yard' => 0, 'ready_out' => 0, 'gate_out' => 0, 'shunting' => 0];
    $total_in_yard = 0;
    $total_queuing = 0;
    $total_at_gate_vgm = 0;
    $total_ready_out = 0;
    $total_gate_out = 0;
    $total_ext_in_yard = 0;
    $total_internal = count($internal_trucks);
    $total_internal_active = 0;
    foreach ($trucks as $mt) {
        $isSh = (($mt['fleet_type'] ?? '') === 'internal_shunting');
        $st = (string)($mt['status'] ?? '');
        if ($isSh) {
            $msStageCounts['shunting']++;
            if (in_array($st, ['in_yard', 'loading'], true)) {
                $total_internal_active++;
                $total_in_yard++;
            }
            continue;
        }
        if ($st === 'gate_out') {
            $msStageCounts['gate_out']++;
            $total_gate_out++;
        } elseif ($st === 'at_gate' && !empty($waitOutIds[(int)($mt['id'] ?? 0)])) {
            $msStageCounts['ready_out']++;
            $total_ready_out++;
        } elseif ($st === 'at_gate') {
            $msStageCounts['at_gate']++;
            $total_at_gate_vgm++;
        } elseif (in_array($st, ['in_yard', 'loading'], true)) {
            $msStageCounts['yard']++;
            $total_ext_in_yard++;
            $total_in_yard++;
        } else {
            $msStageCounts['pregate']++;
            $total_queuing++;
        }
    }
    $total_trucks = count($trucks);
    $extTatNumStr = $extDoneTatCnt > 0
        ? (string)round($extDoneTatSum / $extDoneTatCnt, 1)
        : ($extRunTatCnt > 0 ? (string)round($extRunTatSum / $extRunTatCnt, 1) : '--');
    $extTatSubLbl = $extDoneTatCnt > 0
        ? ('Avg ' . $extDoneTatCnt . ' Trip Selesai')
        : ($extRunTatCnt > 0 ? ($extRunTatCnt . ' Truk Berjalan') : 'Belum ada Gate-In');
    $intTatNumStr = $total_internal_active > 0 ? '8.2' : 'Standby';
    $preGateValidList = array_values(array_filter($flex_trucks, fn($fx) => ($fx['row_mode'] ?? '') === 'GATE_IN' && empty($fx['anomaly_code'])));
    $readyOutFlexList = array_values(array_filter($flex_trucks, fn($fx) => ($fx['row_mode'] ?? '') === 'TRUCK_GATE_OUT'));
    ?>

    <!-- HEADER UTAMA: MILESTONE TRUK & PERGERAKAN ARMADA (READ-ONLY AUDIT SELARAS LACAK KONTAINER) -->
    <div id="truckMilestoneOverview" class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-slate-100 pb-3">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-[#004b87] to-[#0170b9] text-white flex items-center justify-center text-base shadow-xs shrink-0">
                    <i class="fa-solid fa-route"></i>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Milestone Truk &amp; Pergerakan Armada</h2>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-[#0170b9] border border-blue-200">
                            <i class="fa-solid fa-timeline mr-1"></i>5 Tahap Siklus Riil
                        </span>
                    </div>
                    <p class="text-[11px] text-slate-500 mt-0.5">Monitor posisi &amp; milestone setiap truk eksternal (Pre-Advice &rarr; Scan Gate-In &rarr; Yard/Alat/CFS &rarr; Siap Gate-Out &rarr; Selesai) serta Head Truck Langsir 35 Ha secara langsung tanpa jadwal appointment kaku.</p>
                </div>
            </div>
            <div class="flex items-center gap-1.5 shrink-0 flex-wrap">
                <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold transition flex items-center gap-1.5 shadow-2xs">
                    <i class="fa-solid fa-camera text-[11px]"></i>
                    <span>Kamera Scan Gate (IN / OUT)</span>
                </a>
                <a href="dashboard.php?page=kontainer" class="px-3 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-[#004b87] border border-blue-200 text-xs font-bold transition flex items-center gap-1.5">
                    <i class="fa-solid fa-boxes-stacked text-[11px]"></i>
                    <span>Lacak Kontainer</span>
                </a>
                <button type="button" onclick="exportTruckingExcel()" class="px-2.5 py-1.5 bg-white border border-slate-200 hover:bg-emerald-50 text-emerald-700 rounded-xl text-xs font-bold transition flex items-center gap-1 shadow-2xs cursor-pointer">
                    <i class="fa-solid fa-file-excel text-emerald-600 text-[11px]"></i>
                    <span>Excel</span>
                </button>
                <button type="button" onclick="exportTruckingPDF()" class="px-2.5 py-1.5 bg-white border border-slate-200 hover:bg-rose-50 text-rose-700 rounded-xl text-xs font-bold transition flex items-center gap-1 shadow-2xs cursor-pointer">
                    <i class="fa-solid fa-file-pdf text-rose-600 text-[11px]"></i>
                    <span>PDF</span>
                </button>
            </div>
        </div>

        <!-- RINGKASAN ANTREAN PRE-GATE & KESIAPAN GERBANG (MIRIP LACAK KONTAINER) -->
        <div id="expectedTruckQueueBanner" class="bg-slate-50 border border-slate-200/90 rounded-xl px-3.5 py-2.5 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-extrabold text-slate-800 inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-barcode text-[#0170b9]"></i>
                    <span>Antrean Tiket Siap Pindai Gate:</span>
                </span>
                <span class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-800 border border-indigo-200 font-bold text-[11px]"><?= count($preGateValidList) ?> Siap Scan Gate-In</span>
                <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200 font-bold text-[11px]"><?= count($readyOutFlexList) ?> Siap Scan Gate-Out</span>
                <?php foreach (array_slice($preGateValidList, 0, 3) as $pgPreview): ?>
                    <a href="dashboard.php?page=gate&code=<?= urlencode($pgPreview['pg_code'] ?: $pgPreview['code']) ?>&lane=<?= urlencode($pgPreview['gate_lane']) ?>#gateBarcodeScannerPanel" class="px-2 py-0.5 rounded-lg bg-white hover:bg-emerald-50 border border-slate-200 hover:border-emerald-300 text-[10.5px] font-mono font-bold text-[#004b87] inline-flex items-center gap-1 transition" title="Langsung buka Kamera Scan Gate untuk tiket ini">
                        <span><?= htmlspecialchars($pgPreview['pg_code'] ?: $pgPreview['code']) ?></span>
                        <span class="text-slate-400">&bull;</span>
                        <span><?= htmlspecialchars($pgPreview['plate']) ?></span>
                        <i class="fa-solid fa-arrow-right text-[9px] text-emerald-600"></i>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <button type="button" onclick="togglePreGateDrawer()" id="btnTogglePreGateDrawer" class="px-3 py-1 rounded-lg bg-white hover:bg-slate-100 text-slate-800 border border-slate-300 text-[11px] font-bold transition cursor-pointer inline-flex items-center gap-1.5 shadow-2xs">
                    <i class="fa-solid fa-list-check text-[#0170b9]"></i>
                    <span>Lihat Daftar Pre-Gate &amp; Pickup (<?= count($flex_trucks) ?>)</span>
                    <i id="chevronPreGateDrawer" class="fa-solid fa-chevron-down text-[9px]"></i>
                </button>
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 bg-orange-500 hover:bg-orange-600 text-white text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center gap-1">
                    <i class="fa-solid fa-dolly text-[10px]"></i>
                    <span>Tahap 4: Alat Berat &rarr;</span>
                </a>
            </div>
        </div>

        <!-- DRAWER OPSIONAL: DAFTAR ANTREAN PRE-GATE, PICK-UP & SIAP GATE-OUT (TANPA SLOT APPOINTMENT) -->
        <div id="flexDispatchDrawer" class="hidden space-y-2.5 pt-1 animate-fadeIn">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 bg-slate-50 border border-slate-200/80 rounded-xl p-2.5">
                <div class="flex items-center gap-1.5 flex-wrap text-[11px]" id="flexCatFilterBar">
                    <?php
                    $flexTabs = [
                        'ALL'      => ['Semua', 'bg-[#0170b9] text-white border-[#0170b9]'],
                        'IMPORT'   => ['Impor Isi', 'bg-white text-blue-700 border-blue-200 hover:bg-blue-50'],
                        'EXPORT'   => ['Ekspor Isi', 'bg-white text-indigo-700 border-indigo-200 hover:bg-indigo-50'],
                        'EMPTY'    => ['Empty Return', 'bg-white text-slate-700 border-slate-300 hover:bg-slate-100'],
                        'REEFER'   => ['Reefer (380V)', 'bg-white text-cyan-700 border-cyan-200 hover:bg-cyan-50'],
                        'CFS'      => ['Gudang CFS (LCL)', 'bg-white text-orange-700 border-orange-200 hover:bg-orange-50'],
                        'DG'       => ['Hazard DG', 'bg-white text-rose-700 border-rose-200 hover:bg-rose-50'],
                        'PICKUP'   => ['Jemput Kontainer', 'bg-white text-teal-700 border-teal-200 hover:bg-teal-50'],
                        'GATE_OUT' => ['Siap Scan Gate-Out', 'bg-emerald-50 text-emerald-800 border-emerald-300 hover:bg-emerald-100'],
                    ];
                    foreach ($flexTabs as $k => [$lbl, $defCls]):
                    ?>
                        <button type="button" onclick="filterFlexTruckTable('<?= $k ?>')" data-flex-cat="<?= $k ?>" class="flex-cat-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer <?= $defCls ?>">
                            <?= htmlspecialchars($lbl) ?> <span class="ml-0.5 opacity-80 font-mono">(<?= (int)($flex_counts[$k] ?? 0) ?>)</span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <div class="relative">
                        <i class="ti ti-search text-slate-400 text-xs absolute left-2.5 top-1/2 -translate-y-1/2"></i>
                        <input type="text" id="flexTruckSearch" oninput="applyFlexTruckFilters()" placeholder="Cari plat, kontainer, B/L..." class="pl-7 pr-2.5 py-1 rounded-lg bg-white border border-slate-200 text-xs w-44 sm:w-52">
                    </div>
                    <select id="flexTruckLimit" data-limit-target="#flexTruckDispatchTable" class="px-2 py-1 rounded-lg bg-white border border-slate-200 text-xs font-bold text-slate-700">
                        <option value="12" selected>Tampil: 12</option>
                        <option value="25">Tampil: 25</option>
                        <option value="50">Tampil: 50</option>
                        <option value="all">Semua</option>
                    </select>
                </div>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl">
                <table class="w-full text-left text-xs border-collapse" id="flexTruckDispatchTable" data-cidp-grid="1" data-grid-limit="12">
                    <thead>
                        <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[10px] uppercase">
                            <th class="py-2 px-2.5 font-extrabold">Kategori</th>
                            <th class="py-2 px-2.5 font-extrabold">Armada &amp; Supir</th>
                            <th class="py-2 px-2.5 font-extrabold">Kontainer &amp; Dokumen</th>
                            <th class="py-2 px-2.5 font-extrabold">Tujuan &amp; Operator Blok</th>
                            <th class="py-2 px-2.5 font-extrabold whitespace-nowrap">Waktu (WIB)</th>
                            <th class="py-2 px-2.5 font-extrabold text-center whitespace-nowrap">Lajur &amp; Milestone Gate</th>
                            <th class="py-2 px-2.5 font-extrabold text-right whitespace-nowrap">Aksi Lanjut</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($flex_trucks)): ?>
                            <tr data-empty-row><td colspan="7" class="py-6 text-center text-slate-400">Semua tiket Pre-Gate sudah masuk Gate atau belum ada antrean baru.</td></tr>
                        <?php else: foreach ($flex_trucks as $ft):
                            $catBadges = [
                                'IMPORT'   => ['Impor Isi', 'bg-blue-100 text-blue-800 border-blue-200'],
                                'EXPORT'   => ['Ekspor Isi', 'bg-indigo-100 text-indigo-800 border-indigo-200'],
                                'EMPTY'    => ['Empty Return', 'bg-slate-100 text-slate-800 border-slate-300'],
                                'REEFER'   => ['Reefer 380V', 'bg-cyan-100 text-cyan-800 border-cyan-200'],
                                'CFS'      => ['Gudang CFS LCL', 'bg-orange-100 text-orange-800 border-orange-200'],
                                'DG'       => ['Hazard DG', 'bg-rose-100 text-rose-800 border-rose-200'],
                                'PICKUP'   => ['Jemput Kontainer', 'bg-teal-100 text-teal-800 border-teal-200'],
                                'GATE_OUT' => ['Siap Gate-Out', 'bg-emerald-100 text-emerald-800 border-emerald-300'],
                            ];
                            [$cLabel, $cCls] = $catBadges[$ft['cat']] ?? ['Umum', 'bg-slate-100 text-slate-700 border-slate-200'];
                            $searchBlob = strtolower($ft['plate'] . ' ' . $ft['container'] . ' ' . $ft['doc_no'] . ' ' . $ft['party'] . ' ' . $ft['line'] . ' ' . $cLabel . ' ' . $ft['target_block']);
                            if ($ft['row_mode'] === 'TRUCK_GATE_OUT') {
                                $scanOutCode = !empty($ft['pg_code']) ? $ft['pg_code'] : (!empty($ft['raw_ctr']) ? $ft['raw_ctr'] : $ft['plate']);
                                $gateUrl = 'dashboard.php?page=gate&mode=scan_out&code=' . urlencode($scanOutCode) . '&lane=' . urlencode($ft['gate_lane']) . '#gateBarcodeScannerPanel';
                            } elseif ($ft['row_mode'] === 'PICKUP_CHASSIS_IN') {
                                $gateUrl = 'dashboard.php?page=gate&mode=pickup_in&ctr=' . urlencode($ft['container']) . '&plate=' . urlencode($ft['plate']) . '#gateBarcodeScannerPanel';
                            } else {
                                $pgCodeUse = $ft['pg_code'] ?: $ft['code'];
                                $gateUrl = 'dashboard.php?page=gate&code=' . urlencode($pgCodeUse) . '&lane=' . urlencode($ft['gate_lane']) . '#gateBarcodeScannerPanel';
                            }
                        ?>
                            <tr class="hover:bg-blue-50/30 transition flex-truck-row" data-cat="<?= htmlspecialchars($ft['cat']) ?>" data-search="<?= htmlspecialchars($searchBlob) ?>">
                                <td class="py-2 px-2.5 whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded-full text-[9.5px] font-extrabold border <?= $cCls ?>"><?= $cLabel ?></span>
                                    <?php if (!empty($ft['anomaly_code'])): ?>
                                        <div class="text-[9px] font-bold text-rose-700 mt-0.5"><i class="fa-solid fa-triangle-exclamation mr-0.5"></i><?= htmlspecialchars($ft['anomaly_code']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="font-mono font-extrabold text-slate-900"><?= htmlspecialchars($ft['plate']) ?></div>
                                    <div class="text-[10.5px] text-slate-500 truncate max-w-[175px]"><?= htmlspecialchars($ft['driver'] . ' • ' . $ft['company']) ?></div>
                                </td>
                                <td class="py-2 px-2.5 font-mono">
                                    <div class="font-bold text-[#004b87]"><?= htmlspecialchars($ft['container'] ?: '-') ?> <span class="text-[9.5px] font-sans text-slate-400">(<?= htmlspecialchars($ft['size_type']) ?>)</span></div>
                                    <div class="text-[10px] text-slate-500 font-sans truncate max-w-[200px]"><?= htmlspecialchars(($ft['doc_no'] ?: '-') . ' • ' . $ft['party']) ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="font-bold text-slate-800 text-[11px]">
                                        <?= $ft['target_block'] === 'CFS' ? 'Gudang CFS (Rampa D1–D5)' : ('Yard Blok ' . htmlspecialchars($ft['target_block'])) ?>
                                    </div>
                                    <div class="text-[10px] font-semibold text-indigo-700">
                                        <i class="fa-solid fa-crane mr-0.5"></i><?= htmlspecialchars($ft['eq_id'] . ' • ' . $ft['op_name']) ?>
                                    </div>
                                </td>
                                <td class="py-2 px-2.5 whitespace-nowrap font-mono text-[10.5px] text-slate-600">
                                    <?= !empty($ft['event_ts']) ? date('d/m H:i', strtotime($ft['event_ts'])) . ' WIB' : '-' ?>
                                </td>
                                <td class="py-2 px-2.5 text-center font-mono whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-slate-700 font-bold text-[10px]"><?= htmlspecialchars($ft['gate_lane']) ?></span>
                                    <?php if ($ft['row_mode'] === 'TRUCK_GATE_OUT'):
                                        $clrFt = $ft['clearance'] ?? ['allowed' => false, 'billing_paid' => false, 'gate_out_approved' => false, 'unpaid_amount' => 0];
                                    ?>
                                        <?php if (!empty($clrFt['allowed'])): ?>
                                            <div class="text-[9.5px] font-bold text-emerald-700 mt-0.5">Lunas &amp; Disetujui &bull; Siap Gate-Out</div>
                                        <?php elseif (empty($clrFt['billing_paid'])): ?>
                                            <div class="text-[9.5px] font-bold text-rose-700 mt-0.5">Ada Tagihan Rp <?= number_format((float)($clrFt['unpaid_amount'] ?? 0), 0, ',', '.') ?></div>
                                        <?php else: ?>
                                            <div class="text-[9.5px] font-bold text-amber-700 mt-0.5">Lunas &bull; Belum Disetujui Keluar</div>
                                        <?php endif; ?>
                                    <?php elseif (!empty($ft['anomaly_code'])): ?>
                                        <div class="text-[9.5px] font-bold text-rose-700 mt-0.5">Tahap 1/5 &bull; Hold Anomali</div>
                                    <?php elseif ($ft['row_mode'] === 'PICKUP_CHASSIS_IN'): ?>
                                        <div class="text-[9.5px] font-bold text-teal-700 mt-0.5"><?= !empty($ft['doc_ready']) ? 'Tahap 1/5 &bull; Siap Masuk Pickup' : 'Menunggu SPPB / Lunas' ?></div>
                                    <?php else: ?>
                                        <div class="text-[9.5px] font-semibold text-[#0170b9] mt-0.5">Tahap 1/5 &bull; <?= htmlspecialchars($ft['pg_code'] ?: 'Pre-Gate Valid') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2 px-2.5 text-right whitespace-nowrap">
                                    <?php if (!empty($ft['anomaly_code'])): ?>
                                        <a href="dashboard.php?page=integration" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1">
                                            <i class="fa-solid fa-shield-halved text-[10px]"></i>
                                            <span>Tahap 1: SOP &rarr;</span>
                                        </a>
                                    <?php elseif ($ft['row_mode'] === 'TRUCK_GATE_OUT'):
                                        $clrFtBtn = $ft['clearance'] ?? ['allowed' => false, 'billing_paid' => false, 'gate_out_approved' => false, 'primary_container' => ''];
                                        $billSearchKey = !empty($clrFtBtn['primary_container']) ? $clrFtBtn['primary_container'] : (!empty($ft['raw_ctr']) ? $ft['raw_ctr'] : $ft['plate']);
                                    ?>
                                        <?php if (empty($clrFtBtn['billing_paid'])): ?>
                                            <a href="dashboard.php?page=billing&amp;search=<?= urlencode($billSearchKey) ?>" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-extrabold inline-flex items-center gap-1 shadow-2xs" title="Selesaikan tagihan sebelum Gate-Out">
                                                <i class="fa-solid fa-file-invoice-dollar text-[10px]"></i>
                                                <span>Bayar Tagihan &rarr;</span>
                                            </a>
                                        <?php elseif (empty($clrFtBtn['gate_out_approved'])): ?>
                                            <a href="dashboard.php?page=gate&amp;focus=out#gateTriggerSection" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[10.5px] font-extrabold inline-flex items-center gap-1 shadow-2xs" title="Tagihan sudah lunas. Beri Persetujuan Keluar di modul Gate.">
                                                <i class="fa-solid fa-stamp text-[10px]"></i>
                                                <span>Setujui di Gate &rarr;</span>
                                            </a>
                                        <?php else: ?>
                                            <a href="<?= htmlspecialchars($gateUrl) ?>" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-extrabold inline-flex items-center gap-1 shadow-2xs">
                                                <i class="fa-solid fa-camera text-[10px]"></i>
                                                <span>Scan Gate-Out &rarr;</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php elseif ($ft['row_mode'] === 'PICKUP_CHASSIS_IN'): ?>
                                        <?php if (empty($ft['doc_ready'])): ?>
                                            <a href="dashboard.php?page=<?= empty($ft['customs_ok']) ? 'customs' : 'billing' ?>&search=<?= urlencode($ft['container']) ?>" class="px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-[10.5px] font-bold inline-flex items-center gap-1 shadow-2xs">
                                                <i class="fa-solid fa-lock text-[10px]"></i>
                                                <span><?= empty($ft['customs_ok']) ? 'Tahap 5: SPPB & D/O' : 'Tahap 6: Billing' ?> &rarr;</span>
                                            </a>
                                        <?php else: ?>
                                            <a href="<?= htmlspecialchars($gateUrl) ?>" class="px-2.5 py-1 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1 shadow-2xs">
                                                <i class="fa-solid fa-camera text-[10px]"></i>
                                                <span>Scan Masuk Pickup &rarr;</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <a href="<?= htmlspecialchars($gateUrl) ?>" class="px-2.5 py-1 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white text-[10.5px] font-bold inline-flex items-center gap-1 shadow-2xs" title="Langsung pindai barcode tiket di Kamera Gate-In">
                                            <i class="fa-solid fa-camera text-[10px]"></i>
                                            <span>Scan Gate-In &rarr;</span>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <script>
    window.activeFlexCat = 'ALL';
    window.togglePreGateDrawer = function() {
        const d = document.getElementById('flexDispatchDrawer');
        const c = document.getElementById('chevronPreGateDrawer');
        if (!d) return;
        const willOpen = d.classList.contains('hidden');
        d.classList.toggle('hidden', !willOpen);
        if (c) {
            c.classList.toggle('fa-chevron-down', !willOpen);
            c.classList.toggle('fa-chevron-up', willOpen);
        }
        if (willOpen && window.CIDPTableTools) window.CIDPTableTools.apply('#flexTruckDispatchTable');
    };
    window.filterFlexTruckTable = function(cat) {
        window.activeFlexCat = cat || 'ALL';
        document.querySelectorAll('.flex-cat-btn').forEach(b => {
            const k = b.getAttribute('data-flex-cat');
            if (k === window.activeFlexCat) {
                b.className = 'flex-cat-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-[#0170b9] text-white border-[#0170b9]';
            } else {
                b.className = 'flex-cat-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-slate-700 border-slate-200 hover:bg-slate-100';
            }
        });
        window.applyFlexTruckFilters();
    };
    window.applyFlexTruckFilters = function() {
        const q = (document.getElementById('flexTruckSearch')?.value || '').trim().toLowerCase();
        const cat = window.activeFlexCat || 'ALL';
        document.querySelectorAll('#flexTruckDispatchTable tbody tr.flex-truck-row').forEach(tr => {
            const matchCat = (cat === 'ALL' || tr.getAttribute('data-cat') === cat);
            const matchQ = (!q || (tr.getAttribute('data-search') || '').includes(q));
            tr.classList.toggle('hidden', !(matchCat && matchQ));
            tr.dataset.gridExcluded = (matchCat && matchQ) ? '0' : '1';
        });
        if (window.CIDPTableTools) window.CIDPTableTools.apply('#flexTruckDispatchTable');
    };
</script>

    <!-- 4 KPI Summary Cards (Micro Compact Grid) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2">
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-orange-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Truk Eksternal (Yard)</p>
                <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5"><?= $total_ext_in_yard ?> <span class="text-[10px] font-medium text-slate-400">Armada</span></h3>
                <div class="text-[9px] text-slate-500 font-medium">Highway Drayage (Tol)</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-truck-moving"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-amber-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Head Truck Langsir</p>
                <h3 class="text-[13.5px] font-extrabold text-amber-700 tracking-tight leading-tight mt-0.5"><?= $total_internal_active ?>/<?= $total_internal ?> <span class="text-[10px] font-medium text-amber-600"><?= $total_internal_active > 0 ? 'Unit Aktif' : 'Siaga' ?></span></h3>
                <div class="text-[9px] text-amber-700 font-medium">Terminal Tractor (Siding ↔ CFS)</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-tractor"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-blue-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Gerbang In/VGM &amp; Siap Out</p>
                <h3 class="text-[13.5px] font-extrabold text-blue-600 tracking-tight leading-tight mt-0.5"><?= $total_at_gate_vgm + $total_ready_out ?> <span class="text-[10px] font-medium text-slate-400">Di Gate</span></h3>
                <div class="text-[9px] text-blue-600 font-medium"><?= $total_at_gate_vgm ?> VGM / <?= $total_ready_out ?> Siap Out / <?= $total_queuing ?> Antre</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-scale-balanced"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-emerald-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Turnaround Time (TAT)</p>
                <h3 class="text-[13.5px] font-extrabold text-emerald-600 tracking-tight leading-tight mt-0.5"><?= htmlspecialchars($extTatNumStr) ?> <span class="text-[10px] font-medium text-slate-400">Min</span> / <?= htmlspecialchars($intTatNumStr) ?><?= $intTatNumStr !== 'Standby' ? ' <span class="text-[10px] font-medium text-slate-400">Min</span>' : '' ?></h3>
                <div class="text-[9px] text-emerald-600 font-medium"><i class="fa-solid fa-circle-check mr-1"></i><?= htmlspecialchars($extTatSubLbl) ?> vs Langsir</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-stopwatch-20"></i>
            </div>
        </div>
    </div>

    <!-- Milestone Stage Quick Filter Pills (Selaras Lacak Kontainer) -->
    <div class="bg-white px-3.5 py-2.5 rounded-xl shadow-2xs border border-slate-200/80 flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap items-center gap-1.5 text-[11px]" id="milestoneStageBar">
            <button type="button" onclick="setTruckMilestoneFilter('')" data-ms-stage="" data-idle-cls="bg-white text-slate-700 border-slate-200 hover:bg-slate-100" class="truck-ms-btn px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer bg-[#004b87] text-white border-[#004b87]">
                Semua Milestone <span class="font-mono opacity-85">(<?= (int)$msStageCounts['ALL'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('pregate')" data-ms-stage="pregate" data-idle-cls="bg-white text-indigo-700 border-indigo-200 hover:bg-indigo-50" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-indigo-700 border-indigo-200 hover:bg-indigo-50">
                1. Pre-Advice / Antre Gate <span class="font-mono opacity-80">(<?= (int)$msStageCounts['pregate'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('at_gate')" data-ms-stage="at_gate" data-idle-cls="bg-white text-sky-700 border-sky-200 hover:bg-sky-50" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-sky-700 border-sky-200 hover:bg-sky-50">
                2. Gate-In / Timbang VGM <span class="font-mono opacity-80">(<?= (int)$msStageCounts['at_gate'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('yard')" data-ms-stage="yard" data-idle-cls="bg-white text-amber-800 border-amber-200 hover:bg-amber-50" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-amber-800 border-amber-200 hover:bg-amber-50">
                3. Yard / Alat / CFS <span class="font-mono opacity-80">(<?= (int)$msStageCounts['yard'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('ready_out')" data-ms-stage="ready_out" data-idle-cls="bg-white text-emerald-700 border-emerald-200 hover:bg-emerald-50" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-emerald-700 border-emerald-200 hover:bg-emerald-50">
                4. Siap Scan Gate-Out <span class="font-mono opacity-80">(<?= (int)$msStageCounts['ready_out'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('gate_out')" data-ms-stage="gate_out" data-idle-cls="bg-white text-teal-800 border-teal-200 hover:bg-teal-50" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-white text-teal-800 border-teal-200 hover:bg-teal-50">
                5. Selesai Keluar <span class="font-mono opacity-80">(<?= (int)$msStageCounts['gate_out'] ?>)</span>
            </button>
            <button type="button" onclick="setTruckMilestoneFilter('shunting')" data-ms-stage="shunting" data-idle-cls="bg-amber-50 text-amber-900 border-amber-300 hover:bg-amber-100" class="truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer bg-amber-50 text-amber-900 border-amber-300 hover:bg-amber-100">
                Langsir 35 Ha <span class="font-mono opacity-80">(<?= (int)$msStageCounts['shunting'] ?>)</span>
            </button>
        </div>
    </div>

    <!-- Filter & Search Toolbar (Compact) -->
    <div class="bg-white px-3.5 py-2 rounded-xl shadow-2xs border border-slate-200/80 flex flex-col md:flex-row items-center justify-between gap-2.5">
        <div class="relative w-full md:w-80">
            <span class="absolute inset-y-0 left-0 flex items-center pl-2.5 text-slate-400 pointer-events-none">
                <i class="fa-solid fa-magnifying-glass text-xs"></i>
            </span>
            <input type="text" id="searchTruckInput" onkeyup="filterTrucks()" placeholder="Cari Plat Nomor, PG-..., KTT, Pengemudi, Kontainer..." 
                   class="w-full pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-lg text-xs focus:outline-none focus:ring-1 focus:ring-orange-500 focus:bg-white transition">
        </div>

        <div class="flex flex-wrap items-center gap-1.5 w-full md:w-auto">
            <!-- Filter Tipe Armada -->
            <select id="filterFleetType" onchange="filterTrucks()" class="px-2.5 py-1.5 bg-slate-50 border border-slate-200 rounded-lg text-xs font-semibold text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="">Semua Tipe Armada</option>
                <option value="external">🚛 Truk Eksternal (Highway Drayage)</option>
                <option value="internal_shunting">🚜 Head Truck Langsir (Shunting Internal)</option>
            </select>

            <select id="filterStatus" onchange="filterTrucks()" class="px-2.5 py-1.5 bg-slate-50 border border-slate-200 rounded-lg text-xs text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="">Semua Status Operasi</option>
                <option value="scheduled">Pre-Advice (Luar Terminal)</option>
                <option value="in_yard">Di Lapangan / Langsir</option>
                <option value="loading">Bongkar/Muat</option>
                <option value="at_gate">Jembatan Timbang</option>
                <option value="queuing">Antrian Pra-Gate</option>
                <option value="gate_out">Selesai Gate-Out</option>
            </select>

            <select id="truckLimitSelect" data-limit-target="#truckTable" data-limit-callback="filterTrucks" data-count-target="#truckRowCountDisplay" data-count-unit="Armada" class="px-2.5 py-1.5 bg-slate-50 border border-slate-200 rounded-lg text-xs font-bold text-slate-700 focus:outline-none focus:ring-1 focus:ring-orange-500">
                <option value="10" selected>Tampil: 10</option>
                <option value="25">Tampil: 25</option>
                <option value="50">Tampil: 50</option>
                <option value="all">Semua</option>
            </select>

            <button onclick="resetTruckFilter()" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-600 text-xs font-semibold rounded-lg transition">
                <i class="fa-solid fa-rotate-left mr-1 text-[10px]"></i> Reset
            </button>
        </div>
    </div>

    <!-- CLEAN & COMPACT TRUCK TABLE -->
    <div class="bg-white rounded-xl shadow-2xs border border-slate-200/80 overflow-hidden">
        <div class="px-3.5 py-2 border-b border-slate-200/80 flex items-center justify-between bg-slate-50/70">
            <div class="flex items-center space-x-2">
                <h3 class="font-extrabold text-slate-900 text-xs flex items-center">
                    <i class="fa-solid fa-truck-front mr-1.5 text-orange-600"></i>Daftar Arus Armada Truk
                </h3>
                <span class="text-[9px] font-bold text-slate-400">• Klik baris untuk detail milestone</span>
            </div>
            <span class="text-[10px] font-bold text-slate-600 bg-white px-2 py-0.5 rounded border border-slate-200" id="truckRowCountDisplay">
                Menampilkan <?= count($trucks) ?> Armada
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse min-w-[720px]" id="truckTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                <thead>
                    <tr class="bg-slate-50/90 text-slate-500 text-[10px] uppercase font-bold tracking-wider border-b border-slate-200/80">
                        <th class="py-2 px-2.5 text-center w-10">No</th>
                        <th class="py-2 px-3">Armada / Plat Truk</th>
                        <th class="py-2 px-3">Pengemudi</th>
                        <th class="py-2 px-3">Tugas / Misi</th>
                        <th class="py-2 px-3">Gerbang &amp; Waktu (WIB)</th>
                        <th class="py-2 px-3">Muatan Kontainer</th>
                        <th class="py-2 px-3">Tahap Milestone Truk</th>
                        <th class="py-2 px-3 text-right">Aksi Lanjut</th>
                    </tr>
                </thead>
                <tbody class="text-xs divide-y divide-slate-100">
                    <?php foreach ($trucks as $idx => $t): ?>
                        <?php
                        $is_shunting = (($t['fleet_type'] ?? '') === 'internal_shunting');
                        $isReadyGateOut = (!$is_shunting && ($t['status'] ?? '') === 'at_gate' && !empty($waitOutIds[(int)($t['id'] ?? 0)]));
                        $msKey = 'pregate';
                        $msStepNum = 1;
                        if ($is_shunting) {
                            $msKey = 'shunting';
                            $msStepNum = ($t['status'] === 'loading') ? 4 : (($t['status'] === 'in_yard') ? 3 : 1);
                        } elseif ($t['status'] === 'gate_out') {
                            $msKey = 'gate_out';
                            $msStepNum = 5;
                        } elseif ($isReadyGateOut) {
                            $msKey = 'ready_out';
                            $msStepNum = 4;
                        } elseif ($t['status'] === 'at_gate') {
                            $msKey = 'at_gate';
                            $msStepNum = 2;
                        } elseif (in_array($t['status'], ['in_yard', 'loading'], true)) {
                            $msKey = 'yard';
                            $msStepNum = 3;
                        }

                        // Milestone & Status Badge (5-Tahap)
                        $badge_status = '';
                        if ($is_shunting) {
                            if ($t['status'] === 'loading') {
                                $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-300"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1 animate-pulse"></span>Langsir: Lift-On (35 Ha)</span>';
                            } elseif ($t['status'] === 'in_yard') {
                                $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-indigo-50 text-indigo-800 border border-indigo-200"><span class="w-1.5 h-1.5 rounded-full bg-indigo-500 mr-1 animate-pulse"></span>Langsir Aktif (35 Ha)</span>';
                            } else {
                                $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">Siaga Standby (Pool KTT)</span>';
                            }
                        } elseif ($t['status'] === 'loading') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-purple-50 text-purple-700 border border-purple-200"><span class="w-1.5 h-1.5 rounded-full bg-purple-500 mr-1 animate-pulse"></span>3/5 &bull; Bongkar/Muat Alat</span>';
                        } elseif ($t['status'] === 'in_yard') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200"><span class="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1 animate-pulse"></span>3/5 &bull; Di Lapangan / CFS</span>';
                        } elseif ($isReadyGateOut) {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-emerald-50 text-emerald-800 border border-emerald-300"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1 animate-ping"></span>4/5 &bull; Siap Scan Gate-Out</span>';
                        } elseif ($t['status'] === 'at_gate') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-sky-50 text-sky-800 border border-sky-200"><span class="w-1.5 h-1.5 rounded-full bg-sky-500 mr-1 animate-pulse"></span>2/5 &bull; Gate-In / Timbang VGM</span>';
                        } elseif ($t['status'] === 'scheduled') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200"><span class="w-1.5 h-1.5 rounded-full bg-indigo-500 mr-1"></span>1/5 &bull; Pre-Advice (Luar)</span>';
                        } elseif ($t['status'] === 'queuing') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">1/5 &bull; Antre Pra-Gerbang</span>';
                        } elseif ($t['status'] === 'gate_out') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200"><i class="fa-solid fa-check mr-1 text-[9px]"></span>5/5 &bull; Selesai Gate-Out</span>';
                        }
                        if (!$is_shunting) {
                            $segBars = '';
                            for ($s = 1; $s <= 5; $s++) {
                                $c = ($s < $msStepNum || ($msStepNum === 5 && $s === 5)) ? 'bg-emerald-500' : (($s === $msStepNum) ? 'bg-[#0170b9]' : 'bg-slate-200');
                                $segBars .= '<span class="h-1 flex-1 rounded-full ' . $c . '"></span>';
                            }
                            $badge_status .= '<div class="flex items-center gap-0.5 mt-1 w-28" title="Tahap ' . $msStepNum . ' dari 5 Milestone Truk">' . $segBars . '</div>';
                        }

                        // Data JSON Lengkap untuk Modal
                        $rowRefCtr = $t['ref_container'] ?? '';
                        $rowClr    = $waitOutClearance[(int)($t['id'] ?? 0)] ?? null;
                        $json_pass = htmlspecialchars(json_encode([
                            'fleet_type' => $t['fleet_type'] ?? 'external',
                            'fleet_label' => $t['fleet_label'] ?? 'Truk Eksternal (Highway)',
                            'license_plate' => $t['license_plate'],
                            'unit_model' => $t['unit_model'] ?? 'Highway Prime Mover',
                            'rfid_tag' => $t['rfid_tag'],
                            'driver_name' => $t['driver_name'],
                            'driver_sim' => $t['driver_sim'],
                            'company' => $t['company'],
                            'do_number' => $t['do_number'],
                            'pre_gate_code' => $t['pre_gate_code'] ?? '',
                            'milestone_step' => $msStepNum,
                            'milestone_key' => $msKey,
                            'mission_label' => $t['mission_label'] ?? '',
                            'target_route' => $t['target_route'] ?? '',
                            'container_number' => $t['container_number'] ?: ($rowRefCtr !== '' ? "Chassis Kosong (Eks {$rowRefCtr})" : 'Chassis Siap Muat'),
                            'ref_container' => $rowRefCtr,
                            'gate_lane' => $t['gate_lane'],
                            'gate_in_time' => $t['gate_in_time'] ? date('d M Y, H:i:s \W\I\B', strtotime($t['gate_in_time'])) : 'Belum Masuk Gate',
                            'gate_out_time' => $t['gate_out_time'] ? date('d M Y, H:i:s \W\I\B', strtotime($t['gate_out_time'])) : ($is_shunting ? 'Sirkulasi Terminal 35 Ha (Non-Gate)' : ($isReadyGateOut ? (!empty($rowClr['allowed']) ? 'Siap Scan Gate-Out Sekarang' : (empty($rowClr['billing_paid']) ? 'Menunggu Pelunasan Tagihan' : 'Menunggu Setujui Keluar Gate')) : 'Masih di Dalam Area')),
                            'gate_out_ready' => $rowClr ? !empty($rowClr['allowed']) : false,
                            'current_location' => $t['current_location'],
                            'handling_equipment' => $t['handling_equipment'],
                            'weight_gross' => number_format($t['weight_gross'], 0, ',', '.') . ' kg',
                            'weight_tare' => number_format($t['weight_tare'], 0, ',', '.') . ' kg',
                            'weight_net' => number_format($t['weight_net'], 0, ',', '.') . ' kg',
                            'tat_text' => $t['tat_text'],
                            'status_raw' => $t['status'],
                            'status_text' => strtoupper($t['status'])
                        ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <tr class="hover:bg-orange-50/30 transition cursor-pointer truck-row group"
                            onclick='showGatePassModal(<?= $json_pass ?>)'
                            data-truck-json="<?= $json_pass ?>"
                            data-plate="<?= strtolower($t['license_plate']) ?>"
                            data-driver="<?= strtolower($t['driver_name']) ?>"
                            data-company="<?= strtolower($t['company']) ?>"
                            data-status="<?= strtolower($t['status']) ?>"
                            data-milestone="<?= htmlspecialchars($msKey) ?>"
                            data-pg="<?= strtolower($t['pre_gate_code'] ?? '') ?>"
                            data-fleet-type="<?= strtolower($t['fleet_type'] ?? 'external') ?>"
                            data-container="<?= strtolower($rowRefCtr ?: ($t['container_number'] ?? '')) ?>"
                            data-do="<?= strtolower($t['do_number']) ?>">
                            
                            <!-- No -->
                            <td class="py-1.5 px-2.5 text-center font-mono text-slate-400" data-row-num><?= $idx + 1 ?></td>

                            <!-- Armada / Plat Truk -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <div class="flex items-center space-x-1.5">
                                    <?php if ($is_shunting): ?>
                                        <span class="font-mono font-extrabold text-amber-950 bg-amber-100 group-hover:bg-amber-200 border border-amber-300 px-2 py-0.5 rounded text-[11px] transition shadow-2xs flex items-center">
                                            <i class="fa-solid fa-tractor mr-1 text-amber-700 text-[10px]"></i>
                                            <?= htmlspecialchars($t['license_plate']) ?>
                                        </span>
                                        <span class="text-[9px] font-extrabold text-amber-800 bg-amber-50 border border-amber-200 px-1 py-0.5 rounded">
                                            KTT CIDP
                                        </span>
                                    <?php else: ?>
                                        <span class="font-mono font-bold text-slate-900 bg-slate-100 group-hover:bg-white group-hover:border-orange-300 px-2 py-0.5 rounded border border-slate-200 text-[11px] transition">
                                            <?= htmlspecialchars($t['license_plate']) ?>
                                        </span>
                                        <span class="text-slate-500 text-[11px] truncate max-w-[130px]">
                                            <?= htmlspecialchars($t['company']) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <!-- Pengemudi -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <div class="font-semibold text-slate-800 text-xs flex items-center">
                                    <i class="<?= $is_shunting ? 'fa-solid fa-id-badge text-amber-600' : 'fa-solid fa-user text-slate-400' ?> mr-1.5 text-[10px]"></i>
                                    <span><?= htmlspecialchars($t['driver_name']) ?></span>
                                </div>
                            </td>

                            <!-- Tugas / Misi -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php if ($is_shunting): ?>
                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">
                                        <i class="fa-solid fa-arrows-split-up-and-left mr-1 text-[9px] text-indigo-600"></i><?= htmlspecialchars($t['mission_label'] ?? 'Langsir Internal') ?>
                                    </span>
                                    <div class="text-[9px] text-slate-500 mt-0.5 flex items-center">
                                        <i class="fa-solid fa-route mr-1 text-slate-400 text-[8px]"></i><?= htmlspecialchars($t['target_route'] ?? '') ?>
                                    </div>
                                <?php else: ?>
                                    <?php
                                    $mType = $t['mission_type'] ?? '';
                                    if ($mType === 'drop_export'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                                            <i class="fa-solid fa-arrow-down-to-bracket mr-1 text-[9px] text-blue-600"></i>Drop Ekspor
                                        </span>
                                    <?php elseif ($mType === 'pick_import'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                            <i class="fa-solid fa-arrow-up-from-bracket mr-1 text-[9px] text-amber-600"></i>Pick-Up Impor
                                        </span>
                                    <?php elseif ($mType === 'empty_return'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
                                            <i class="fa-solid fa-rotate-left mr-1 text-[9px] text-slate-600"></i>Empty Return
                                        </span>
                                    <?php elseif ($mType === 'empty_release'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-cyan-50 text-cyan-800 border border-cyan-200">
                                            <i class="fa-solid fa-box-open mr-1 text-[9px] text-cyan-600"></i>Empty Release
                                        </span>
                                    <?php elseif ($mType === 'dual_cycle'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-purple-50 text-purple-700 border border-purple-200">
                                            <i class="fa-solid fa-arrows-rotate mr-1 text-[9px] text-purple-600"></i>Dual Cycle
                                        </span>
                                    <?php elseif (($t['job_type'] ?? 'drop_off') === 'pick_up'): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                            <i class="fa-solid fa-arrow-up-from-bracket mr-1 text-[9px] text-amber-600"></i>Pick-Up
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                                            <i class="fa-solid fa-arrow-down-to-bracket mr-1 text-[9px] text-blue-600"></i>Drop-Off
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>

                            <!-- Gerbang Masuk -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php if ($is_shunting): ?>
                                    <div class="text-xs text-amber-800 font-semibold flex items-center">
                                        <i class="fa-solid fa-road mr-1.5 text-amber-600 text-[10px]"></i>
                                        <span>Sirkulasi 35 Ha</span>
                                        <span class="text-amber-500 text-[10px] ml-1.5">• Non-Gate</span>
                                    </div>
                                <?php else: ?>
                                    <div class="text-xs text-slate-700 flex items-center">
                                        <i class="fa-solid fa-door-open text-orange-500 mr-1.5 text-[10px]"></i>
                                        <span class="font-medium"><?= explode('(', $t['gate_lane'])[0] ?></span>
                                        <span class="text-slate-500 font-mono text-[10px] ml-1.5">&bull; <?= $t['gate_in_time'] ? date('d/m H:i:s', strtotime($t['gate_in_time'])) . ' WIB' : (!empty($t['created_at']) ? 'Daftar ' . date('d/m H:i:s', strtotime($t['created_at'])) . ' WIB' : '-') ?><?= !empty($t['gate_out_time']) ? ' &rarr; <span class="text-emerald-700 font-bold">Out ' . date('d/m H:i:s', strtotime($t['gate_out_time'])) . ' WIB</span>' : '' ?></span>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <!-- Muatan Kontainer & Tujuan Yard -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php if (!empty($t['container_number'])): ?>
                                    <span class="font-mono font-bold text-orange-600 bg-orange-50 px-2 py-0.5 rounded border border-orange-200 text-[11px] block w-fit">
                                        <?= htmlspecialchars($t['container_number']) ?>
                                    </span>
                                <?php elseif ($rowRefCtr !== ''): ?>
                                    <span class="text-slate-600 text-[11px] block font-semibold">
                                        Chassis Kosong <span class="font-mono text-slate-500 font-bold">(Eks <?= htmlspecialchars($rowRefCtr) ?>)</span>
                                    </span>
                                <?php else: ?>
                                    <span class="text-slate-400 italic text-[11px] block">Chassis Kosong</span>
                                <?php endif; ?>
                                <?php if (!empty($t['destination']) || !empty($t['target_block'])): ?>
                                    <span class="text-[9px] text-slate-500 flex items-center mt-0.5">
                                        <i class="fa-solid fa-location-dot mr-1 text-rose-500"></i><?= htmlspecialchars($t['destination'] ?: ('Blok ' . $t['target_block'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Status Operasional -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?= $badge_status ?>
                            </td>

                            <!-- Tombol Navigasi Tahap Selanjutnya & Detail Milestone (Tanpa Duplikasi Trigger Gate) -->
                            <td class="py-1.5 px-3 text-right whitespace-nowrap">
                                <div class="cidp-cell-actions inline-flex items-center justify-end gap-1 whitespace-nowrap" data-align="right" onclick="event.stopPropagation()">
                                    <?php if (!$is_shunting && in_array($t['status'] ?? '', ['scheduled', 'queuing'], true)): ?>
                                        <?php if (!empty($t['pa_has_anomaly'])): ?>
                                            <a href="dashboard.php?page=integration" class="px-2 py-1 bg-rose-600 hover:bg-rose-700 text-white text-[10px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Selesaikan Anomali di Pre-Advice">
                                                <i class="fa-solid fa-shield-halved text-[9px]"></i>
                                                <span>Tahap 1: SOP &rarr;</span>
                                            </a>
                                        <?php else: ?>
                                            <a href="dashboard.php?page=gate&code=<?= urlencode($t['pre_gate_code'] ?: ($t['container_number'] ?? $t['license_plate'])) ?>&lane=<?= urlencode($t['appt_lane'] ?? 'IN-01') ?>#gateBarcodeScannerPanel" class="px-2 py-1 bg-emerald-600 hover:bg-emerald-700 text-white text-[10px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Langsung pindai barcode tiket di Kamera Gate-In">
                                                <i class="fa-solid fa-camera text-[9px]"></i>
                                                <span>Scan Gate-In &rarr;</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php elseif (!$is_shunting && in_array($t['status'] ?? '', ['in_yard', 'loading'], true)): ?>
                                        <a href="dashboard.php?page=<?= (($t['target_block'] ?? '') === 'CFS') ? 'cfs' : 'alat#alatWorkOrderPanel' ?>" class="px-2 py-1 bg-amber-500 hover:bg-amber-600 text-white text-[10px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Selesaikan Bongkar/Muat terlebih dahulu sebelum Gate-Out">
                                            <i class="fa-solid fa-gears text-[9px]"></i>
                                            <span><?= (($t['target_block'] ?? '') === 'CFS') ? 'Proses CFS &rarr;' : 'Proses Alat Berat &rarr;' ?></span>
                                        </a>
                                    <?php elseif ($isReadyGateOut):
                                        $trkIsLclPu  = (($t['mission_type'] ?? '') === 'lcl_pickup');
                                        $trkIsPickup = (($t['job_type'] ?? 'drop_off') === 'pick_up') && !$trkIsLclPu;
                                        $trkOutCtr   = $trkIsPickup ? ($t['container_number'] ?? '') : '';
                                        $trkSavedOut = strtoupper(trim((string)($t['gate_out_lane'] ?? '')));
                                        $trkOutLane  = $trkSavedOut !== '' ? cidp_normalize_gate_lane($trkSavedOut, 'OUT') : ($trkIsLclPu ? 'OUT-02' : ($trkIsPickup ? 'OUT-01' : 'OUT-03'));
                                        $trkScanCode = !empty($t['pre_gate_code']) ? $t['pre_gate_code'] : ($trkOutCtr !== '' ? $trkOutCtr : $t['license_plate']);
                                        $clrRowBtn   = $rowClr ?: ['allowed' => true, 'billing_paid' => true, 'gate_out_approved' => true];
                                        $billKeyBtn  = !empty($clrRowBtn['primary_container']) ? $clrRowBtn['primary_container'] : ($rowRefCtr !== '' ? $rowRefCtr : $t['license_plate']);
                                    ?>
                                        <?php if (empty($clrRowBtn['billing_paid'])): ?>
                                            <a href="dashboard.php?page=billing&amp;search=<?= urlencode($billKeyBtn) ?>" class="px-2 py-1 bg-rose-600 hover:bg-rose-700 text-white text-[10px] font-extrabold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Lunasi tagihan sebelum Scan Gate-Out">
                                                <i class="fa-solid fa-file-invoice-dollar text-[9px]"></i>
                                                <span>Bayar Tagihan &rarr;</span>
                                            </a>
                                        <?php elseif (empty($clrRowBtn['gate_out_approved'])): ?>
                                            <a href="dashboard.php?page=gate&amp;focus=out#gateTriggerSection" class="px-2 py-1 bg-amber-600 hover:bg-amber-700 text-white text-[10px] font-extrabold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Beri persetujuan Gate-Out di modul Gate">
                                                <i class="fa-solid fa-stamp text-[9px]"></i>
                                                <span>Setujui di Gate &rarr;</span>
                                            </a>
                                        <?php else: ?>
                                            <a href="dashboard.php?page=gate&mode=scan_out&code=<?= urlencode($trkScanCode) ?>&lane=<?= urlencode($trkOutLane) ?>#gateBarcodeScannerPanel" class="px-2 py-1 bg-emerald-600 hover:bg-emerald-700 text-white text-[10px] font-extrabold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Scan Barcode Gate-Out di Kamera Gerbang Keluar">
                                                <i class="fa-solid fa-camera text-[9px]"></i>
                                                <span>Scan Gate-Out &rarr;</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php elseif (!$is_shunting && ($t['status'] ?? '') === 'at_gate'): ?>
                                        <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2 py-1 bg-[#0170b9] hover:bg-[#004b87] text-white text-[10px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Masuk dari Gate — lanjutkan penugasan Yard / Alat Berat">
                                            <i class="fa-solid fa-crane text-[9px]"></i>
                                            <span>Ke Alat Berat &rarr;</span>
                                        </a>
                                    <?php endif; ?>
                                    <button onclick="showGatePassModal(<?= $json_pass ?>)" class="px-2 py-1 bg-slate-100 hover:bg-orange-500 text-slate-700 hover:text-white text-[11px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1 cursor-pointer" title="Lihat Detail Tiket Armada">
                                        <i class="fa-solid fa-file-lines text-[9px]"></i>
                                        <span>Milestone</span>
                                    </button>
                                    <?php $trkTraceCtr = $rowRefCtr !== '' ? $rowRefCtr : (($t['container_number'] ?? '') !== 'Chassis Siap Muat' ? ($t['container_number'] ?? '') : ''); ?>
                                    <?php if ($trkTraceCtr !== ''): ?>
                                    <a href="dashboard.php?page=kontainer&search=<?= urlencode($trkTraceCtr) ?>" class="w-6 h-6 rounded bg-blue-50 hover:bg-blue-600 text-blue-600 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Lacak Kontainer <?= htmlspecialchars($trkTraceCtr) ?>">
                                        <i class="fa-solid fa-boxes-stacked"></i>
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

<!-- MODAL INTERAKTIF: MILESTONE & DETAIL LENGKAP ARMADA (TRUCK MILESTONE MODAL) -->
<div id="gatePassModal" class="fixed inset-0 z-50 hidden overflow-y-auto bg-gray-900/60 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-2xl w-full overflow-hidden animate-fadeIn border border-gray-100">
        
        <!-- Header -->
        <div class="bg-gradient-to-r from-orange-500 via-orange-600 to-amber-600 text-white p-6 relative">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <div class="w-12 h-12 bg-white/10 rounded-xl flex items-center justify-center text-2xl border border-white/20">
                        <i class="fa-solid fa-truck-ramp-box"></i>
                    </div>
                    <div>
                        <div class="flex items-center space-x-2">
                            <h3 class="text-xl font-bold font-mono" id="p_plate">B 9182 TE</h3>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-white/20 text-white" id="p_status_badge">LOADING</span>
                        </div>
                        <p class="text-xs text-blue-100 mt-0.5">
                            <span id="p_driver">Soleh Marzuki</span> • <span id="p_company">PT Trans Logistik Prima</span>
                        </p>
                    </div>
                </div>
                <button onclick="closeGatePassModal()" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 flex items-center justify-center text-white transition">
                    <i class="fa-solid fa-xmark text-base"></i>
                </button>
            </div>

            <!-- Subheader Barcode & Ticket -->
            <div class="mt-4 flex items-center justify-between bg-white/10 px-4 py-2 rounded-xl text-xs text-blue-100">
                <div>No. Dokumen / Tiket: <strong class="text-white font-mono" id="p_ticket_no">E-GATE-9182</strong></div>
                <div>Tag RFID: <strong class="text-purple-200 font-mono" id="p_rfid">RFID-TRK-001</strong></div>
            </div>
        </div>

        <!-- Body: Milestone 5 Tahap & Data Rincian -->
        <div class="p-6 max-h-[70vh] overflow-y-auto space-y-6 text-xs">
            
            <!-- Tahap Milestone Perjalanan Truk -->
            <div>
                <h4 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-4 flex items-center">
                    <i class="fa-solid fa-timeline mr-2 text-indigo-600"></i><span id="p_milestone_title">Kronologi Milestone Pergerakan Truk</span>
                </h4>

                <!-- 1. Milestone Truk Eksternal (Highway Drayage) -->
                <div id="milestoneExternal" class="relative border-l-2 border-indigo-200 ml-4 space-y-5">
                    <!-- Milestone 1: Pra-Gerbang -->
                    <div id="ms_ext_1" class="relative pl-6 transition">
                        <div id="ms_ext_dot_1" class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-indigo-600 ring-4 ring-indigo-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div id="ms_ext_card_1" class="bg-gray-50 p-3 rounded-xl border border-gray-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-gray-900">1. Pra-Gerbang &amp; Pre-Advice</span>
                                <span id="ms_ext_state_1" class="text-[10px] text-gray-500 font-bold">Validasi Dokumen &amp; ANPR</span>
                            </div>
                        </div>
                    </div>

                    <!-- Milestone 2: Gate-In & Timbang -->
                    <div id="ms_ext_2" class="relative pl-6 transition">
                        <div id="ms_ext_dot_2" class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-indigo-600 ring-4 ring-indigo-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div id="ms_ext_card_2" class="bg-indigo-50/60 p-3 rounded-xl border border-indigo-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-indigo-950">2. Scan Barcode Gate-In &amp; VGM 80T</span>
                                <span class="text-[10px] text-indigo-700 font-mono font-bold" id="p_gate_in">13:45 WIB</span>
                            </div>
                            <p class="text-gray-700 mt-1"><strong class="text-gray-900" id="p_gate_lane">Gate 01 Lane A</strong> &bull; <span id="ms_ext_state_2">RFID &amp; Billing Auto-Paid Tervalidasi</span></p>
                        </div>
                    </div>

                    <!-- Milestone 3: Manuver & Posisi Yard -->
                    <div id="ms_ext_3" class="relative pl-6 transition">
                        <div id="ms_ext_dot_3" class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-location-dot"></i>
                        </div>
                        <div id="ms_ext_card_3" class="bg-blue-50/50 p-3 rounded-xl border border-blue-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-blue-950">3. Penumpukan Yard / Gudang CFS</span>
                                <span id="ms_ext_state_3" class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800">AKTIF</span>
                            </div>
                            <p class="text-gray-700 mt-1 font-semibold" id="p_location">Slot Blok B / Bay 08</p>
                            <p class="text-gray-500 mt-0.5">Alat: <strong class="text-gray-800" id="p_equipment">RS-02 (Agus Setiawan)</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 4: Bongkar / Muat & Siap Gate-Out -->
                    <div id="ms_ext_4" class="relative pl-6 transition">
                        <div id="ms_ext_dot_4" class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-purple-600 ring-4 ring-purple-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-boxes-stacked"></i>
                        </div>
                        <div id="ms_ext_card_4" class="bg-purple-50/50 p-3 rounded-xl border border-purple-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-purple-950">4. Bongkar / Muat &amp; Klirens Gate-Out</span>
                                <span class="text-[10px] text-purple-700 font-mono font-bold" id="p_container">-</span>
                            </div>
                            <p class="text-gray-700 mt-1">DO: <strong class="text-gray-900 font-mono" id="p_do">DO-2026/CIDP/0101</strong> &bull; <span id="ms_ext_state_4" class="font-bold">Menunggu</span></p>
                        </div>
                    </div>

                    <!-- Milestone 5: Gate-Out -->
                    <div id="ms_ext_5" class="relative pl-6 transition">
                        <div id="ms_ext_dot_5" class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-emerald-600 ring-4 ring-emerald-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-flag-checkered"></i>
                        </div>
                        <div id="ms_ext_card_5" class="bg-emerald-50/50 p-3 rounded-xl border border-emerald-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-emerald-950">5. Scan Barcode Gate-Out Selesai</span>
                                <span class="text-[10px] text-emerald-700 font-bold" id="p_tat">TAT: 21 Menit</span>
                            </div>
                            <p class="text-gray-700 mt-1">Keluar: <span id="p_gate_out" class="font-mono text-gray-800 font-semibold">Sedang di Yard</span></p>
                        </div>
                    </div>
                </div>

                <!-- 2. Milestone Head Truck Langsir Internal (Terminal Tractor) -->
                <div id="milestoneInternal" class="hidden relative border-l-2 border-amber-300 ml-4 space-y-4">
                    <!-- Milestone 1: Dispatching YMS/TMS -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-amber-600 ring-4 ring-amber-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-amber-50/70 p-3 rounded-xl border border-amber-200 flex justify-between items-center">
                            <span class="font-bold text-amber-950">1. Dispatch Langsir (DPMS)</span>
                            <span id="pi_step1_state" class="text-[10px] text-amber-700 font-mono font-bold">DISPATCHED</span>
                        </div>
                    </div>

                    <!-- Milestone 2: Gandeng Chassis & Posisi Muat -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-amber-600 ring-4 ring-amber-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-gray-200">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-gray-900">2. Asal &amp; Gandeng Chassis</span>
                                <span class="text-[10px] text-indigo-700 font-mono font-bold" id="pi_route_origin">Siding KA Pasoso</span>
                            </div>
                            <p class="text-gray-700 mt-1">Alat: <strong class="text-gray-900" id="pi_equipment">RTG-01 Pasoso</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 3: Manuver Sirkulasi Internal -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-location-dot"></i>
                        </div>
                        <div class="bg-blue-50/50 p-3 rounded-xl border border-blue-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-blue-950">3. Sirkulasi Internal 35 Ha</span>
                                <span id="pi_step3_state" class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800">AKTIF</span>
                            </div>
                            <p class="text-gray-700 mt-1 font-semibold" id="pi_location">Jalur Sirkulasi Siding KA &harr; CFS Gudang</p>
                            <p class="text-gray-500 mt-0.5"><i class="fa-solid fa-shield-halved mr-1 text-emerald-600"></i>Batas kecepatan yard: <strong class="text-gray-800">Max 20 km/jam</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 4: Penanganan Kargo di Titik Tujuan -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-purple-600 ring-4 ring-purple-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-boxes-stacked"></i>
                        </div>
                        <div class="bg-purple-50/50 p-3 rounded-xl border border-purple-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-purple-950">4. Penanganan Rampa / Yard</span>
                                <span class="text-[10px] text-purple-700 font-mono font-bold" id="pi_container">TCLU8192031</span>
                            </div>
                            <p class="text-gray-700 mt-1">Surat Tugas: <strong class="text-gray-900 font-mono" id="pi_do">SHNT-2026/KA-CFS/041</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 5: Siklus Selesai & Siap Tugas Baru -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-emerald-600 ring-4 ring-emerald-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-flag-checkered"></i>
                        </div>
                        <div class="bg-emerald-50/50 p-3 rounded-xl border border-emerald-100 flex justify-between items-center">
                            <span class="font-bold text-emerald-950">5. Selesai (Standby Yard)</span>
                            <span class="text-[10px] text-emerald-700 font-bold" id="pi_tat">Siklus: 8.5 Menit</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Rincian Dokumen & Timbangan (Slip VGM / Spesifikasi Armada) -->
            <div class="border border-gray-200 rounded-xl p-4 bg-white">
                <h5 class="font-bold text-gray-800 flex items-center border-b border-gray-100 pb-2 mb-3">
                    <i class="fa-solid fa-scale-balanced mr-2 text-indigo-600"></i><span id="p_weight_title">Hasil Penimbangan Jembatan Timbang (SOLAS VGM)</span>
                </h5>

                <div class="grid grid-cols-3 gap-3 text-center mb-3">
                    <div class="p-2.5 bg-gray-50 rounded-lg">
                        <span class="text-[10px] text-gray-400 block uppercase font-semibold">Berat Kotor (Gross):</span>
                        <span class="font-bold text-sm text-gray-900" id="p_gross">38.450 kg</span>
                    </div>
                    <div class="p-2.5 bg-gray-50 rounded-lg">
                        <span class="text-[10px] text-gray-400 block uppercase font-semibold" id="p_lbl_tare">Berat Kosong (Tare):</span>
                        <span class="font-bold text-sm text-gray-700" id="p_tare">12.850 kg</span>
                    </div>
                    <div class="p-2.5 bg-emerald-50 rounded-lg border border-emerald-200">
                        <span class="text-[10px] text-emerald-700 block uppercase font-semibold">Berat Bersih (Net):</span>
                        <span class="font-bold text-sm text-emerald-800" id="p_net">25.600 kg</span>
                    </div>
                </div>

                <div class="text-[11px] text-gray-500 flex justify-between items-center pt-1 border-t border-gray-100">
                    <span>Pengemudi/Operator: <strong class="text-gray-800" id="p_sim">SIM B2 Umum</strong></span>
                    <span id="p_cert_badge" class="text-emerald-600 font-bold"><i class="fa-solid fa-circle-check mr-1"></i>VGM Certified</span>
                </div>
            </div>

        </div>

        <!-- Aksi Pintas Lintas Modul -->
        <div class="bg-indigo-50/70 border-t border-b border-indigo-100 px-6 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
            <span class="font-bold text-orange-600 flex items-center">
                <i class="fa-solid fa-compass mr-1.5 text-indigo-600"></i>Aksi Pintas Lintas Modul:
            </span>
            <div class="flex items-center space-x-2 flex-wrap gap-y-1" id="truckModalShortcuts">
                <a id="btnTrkCont" href="#" class="px-3 py-1 bg-white hover:bg-gradient-to-r from-orange-500 to-orange-600 text-slate-700 hover:text-white border border-slate-200 rounded-lg font-semibold transition flex items-center shadow-2xs hidden">
                    <i class="fa-solid fa-boxes-stacked mr-1 text-[#0170b9]"></i>Lacak Kontainer
                </a>
                <a id="btnTrk3D" href="#" class="px-3 py-1 bg-amber-500 hover:bg-amber-600 text-gray-950 font-bold rounded-lg transition flex items-center shadow-2xs hidden">
                    <i class="fa-solid fa-cube mr-1"></i>Digital Twin 3D
                </a>
                <a id="btnTrkBilling" href="#" class="px-3 py-1 bg-white hover:bg-emerald-600 text-slate-700 hover:text-white border border-slate-200 rounded-lg font-semibold transition flex items-center shadow-2xs hidden">
                    <i class="fa-solid fa-file-invoice-dollar mr-1 text-emerald-600"></i>Faktur Billing
                </a>
                <a href="dashboard.php?page=twin&view=gate" class="px-3 py-1 bg-white hover:bg-slate-700 text-slate-700 hover:text-white border border-slate-200 rounded-lg font-semibold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-archway mr-1 text-blue-500"></i>Gerbang Twin 3D
                </a>
            </div>
        </div>

        <!-- Footer -->
        <div class="bg-gray-50 px-6 py-4 border-t border-gray-100 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="printTruckGateQrLabel()" class="px-4 py-2 bg-[#004b87] hover:bg-[#0170b9] text-white text-xs font-extrabold rounded-xl transition flex items-center shadow-xs cursor-pointer">
                    <i class="fa-solid fa-qrcode mr-1.5"></i> Cetak Label QR Gate Pass
                </button>
                <button type="button" onclick="printTruckGatePass()" class="px-4 py-2 bg-gradient-to-r from-orange-500 to-orange-600 hover:bg-[#0170b9] text-white text-xs font-bold rounded-xl transition flex items-center shadow-xs cursor-pointer">
                    <i class="fa-solid fa-print mr-1.5"></i> Cetak Surat Jalan Resmi (A4)
                </button>
            </div>
            <button onclick="closeGatePassModal()" class="px-5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 text-xs font-bold rounded-xl transition">
                Tutup Jendela
            </button>
        </div>

    </div>
</div>

<script>
// Filter realtime tabel trucking (Search + Status + Tipe Armada + Tahap Milestone)
window.activeTruckMilestone = '';
function setTruckMilestoneFilter(msVal) {
    window.activeTruckMilestone = msVal || '';
    document.querySelectorAll('#milestoneStageBar .truck-ms-btn').forEach(btn => {
        const key = btn.getAttribute('data-ms-stage') || '';
        const idleCls = btn.getAttribute('data-idle-cls') || 'bg-white text-slate-700 border-slate-200';
        const active = (key === window.activeTruckMilestone);
        btn.className = active
            ? 'truck-ms-btn px-2.5 py-1 rounded-lg font-extrabold border transition cursor-pointer bg-[#004b87] text-white border-[#004b87]'
            : ('truck-ms-btn px-2.5 py-1 rounded-lg font-bold border transition cursor-pointer ' + idleCls);
    });
    filterTrucks();
}

function filterTrucks() {
    const searchVal = document.getElementById('searchTruckInput').value.toLowerCase();
    const statusVal = document.getElementById('filterStatus').value.toLowerCase();
    const fleetVal = document.getElementById('filterFleetType') ? document.getElementById('filterFleetType').value.toLowerCase() : '';
    const msVal = (window.activeTruckMilestone || '').toLowerCase();

    const rows = document.querySelectorAll('#truckTable tbody tr.truck-row');

    rows.forEach(row => {
        const plate = row.getAttribute('data-plate') || '';
        const driver = row.getAttribute('data-driver') || '';
        const company = row.getAttribute('data-company') || '';
        const status = row.getAttribute('data-status') || '';
        const ms = row.getAttribute('data-milestone') || '';
        const pg = row.getAttribute('data-pg') || '';
        const fleetType = row.getAttribute('data-fleet-type') || '';
        const container = row.getAttribute('data-container') || '';
        const doNum = row.getAttribute('data-do') || '';

        const matchSearch = (plate.includes(searchVal) || pg.includes(searchVal) || driver.includes(searchVal) || company.includes(searchVal) || container.includes(searchVal) || doNum.includes(searchVal));
        const matchStatus = (!statusVal || status === statusVal);
        const matchFleet = (!fleetVal || fleetType === fleetVal);
        const matchMs = (!msVal || ms === msVal);

        row.dataset.filteredOut = (matchSearch && matchStatus && matchFleet && matchMs) ? '0' : '1';
    });

    if (window.CIDPTableTools) {
        window.CIDPTableTools.apply('#truckTable');
    }
}

function resetTruckFilter() {
    document.getElementById('searchTruckInput').value = '';
    document.getElementById('filterStatus').value = '';
    if (document.getElementById('filterFleetType')) document.getElementById('filterFleetType').value = '';
    setTruckMilestoneFilter('');
}

// Buka Modal Tiket & Milestone Dokumen Resmi
let currentGatePassData = null;

function printTruckGateQrLabel() {
    if (!currentGatePassData) return;
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printGateQrLabel === 'function') {
        CIDPPrint.printGateQrLabel({
            pre_gate_code: currentGatePassData.pre_gate_code || '',
            license_plate: currentGatePassData.license_plate || '',
            container_number: currentGatePassData.container_number || '',
            driver_name: currentGatePassData.driver_name || '',
            company: currentGatePassData.company || '',
            gate_lane: currentGatePassData.gate_lane || '',
            gate_out_time: currentGatePassData.gate_out_time || '',
            status: currentGatePassData.status_raw || '',
            destination: currentGatePassData.current_location || ''
        });
        return;
    }
    const plate = encodeURIComponent(currentGatePassData.license_plate || '');
    const ctr = encodeURIComponent(currentGatePassData.container_number || '');
    window.open(`document.php?type=gate_pass&format=label&plate=${plate}&container=${ctr}&autoprint=1`, '_blank');
}

function printTruckGatePass() {
    if (!currentGatePassData) return;
    const plate = encodeURIComponent(currentGatePassData.license_plate || '');
    const ctr = encodeURIComponent(currentGatePassData.container_number || '');
    window.open(`document.php?type=gate_pass&plate=${plate}&container=${ctr}&autoprint=1`, '_blank');
}

function showGatePassModal(data) {
    currentGatePassData = data;
    const isShunting = (data.fleet_type === 'internal_shunting');

    document.getElementById('p_ticket_no').innerText = isShunting 
        ? ('TASK-SHNT-' + data.license_plate.split(' ')[0] + '-' + Math.floor(100 + Math.random() * 900))
        : ('E-PASS-' + data.license_plate.replace(/\s+/g, '') + '-' + Math.floor(1000 + Math.random() * 9000));
        
    document.getElementById('p_status_badge').innerText = data.status_text;

    document.getElementById('p_plate').innerText = data.license_plate;
    document.getElementById('p_rfid').innerText = data.rfid_tag;
    document.getElementById('p_driver').innerText = data.driver_name;
    document.getElementById('p_sim').innerText = data.driver_sim;
    document.getElementById('p_company').innerText = data.company;

    document.getElementById('p_gross').innerText = data.weight_gross;
    document.getElementById('p_tare').innerText = data.weight_tare;
    document.getElementById('p_net').innerText = data.weight_net;
    document.getElementById('p_container').innerText = data.container_number;
    document.getElementById('p_do').innerText = data.do_number;

    // Toggle tampilan milestone berdasarkan tipe armada
    const elExt = document.getElementById('milestoneExternal');
    const elInt = document.getElementById('milestoneInternal');
    const titleMilestone = document.getElementById('p_milestone_title');
    const titleWeight = document.getElementById('p_weight_title');
    const certBadge = document.getElementById('p_cert_badge');
    const lblTare = document.getElementById('p_lbl_tare');

    if (isShunting) {
        if (elExt) elExt.classList.add('hidden');
        if (elInt) elInt.classList.remove('hidden');
        if (titleMilestone) titleMilestone.innerText = 'Milestone Siklus Langsir Internal (Siding ↔ Yard ↔ CFS)';
        if (titleWeight) titleWeight.innerText = 'Spesifikasi Terminal Tractor & Muatan Internal';
        if (lblTare) lblTare.innerText = 'Bobot Traktor (Tare):';
        if (certBadge) certBadge.innerHTML = '<i class="fa-solid fa-shield-check mr-1 text-amber-600"></i>Internal Terminal Only (Non-Highway)';

        // Isi data internal sesuai status aktif vs standby
        const isShIdle = (data.status_raw === 'queuing');
        if (document.getElementById('pi_step1_state')) document.getElementById('pi_step1_state').innerText = isShIdle ? 'SIAGA STANDBY' : 'DISPATCHED';
        if (document.getElementById('pi_step3_state')) {
            const st3 = document.getElementById('pi_step3_state');
            st3.innerText = isShIdle ? 'STANDBY POOL' : (data.status_raw === 'loading' ? 'LIFT-ON AKTIF' : 'AKTIF');
            st3.className = isShIdle
                ? 'px-2 py-0.5 rounded text-[10px] font-bold bg-slate-100 text-slate-700'
                : 'px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800';
        }
        if (document.getElementById('pi_route_origin')) document.getElementById('pi_route_origin').innerText = data.target_route || 'Siding KA Pasoso';
        if (document.getElementById('pi_equipment')) document.getElementById('pi_equipment').innerText = data.handling_equipment;
        if (document.getElementById('pi_location')) document.getElementById('pi_location').innerText = data.current_location;
        if (document.getElementById('pi_container')) document.getElementById('pi_container').innerText = data.container_number;
        if (document.getElementById('pi_do')) document.getElementById('pi_do').innerText = data.do_number;
        if (document.getElementById('pi_tat')) document.getElementById('pi_tat').innerText = data.tat_text;
    } else {
        if (elExt) elExt.classList.remove('hidden');
        if (elInt) elInt.classList.add('hidden');
        if (titleMilestone) titleMilestone.innerText = 'Kronologi Milestone Pergerakan Truk Eksternal';
        if (titleWeight) titleWeight.innerText = 'Hasil Penimbangan Jembatan Timbang (SOLAS VGM)';
        if (lblTare) lblTare.innerText = 'Berat Kosong (Tare):';
        if (certBadge) certBadge.innerHTML = '<i class="fa-solid fa-circle-check mr-1 text-emerald-600"></i>VGM Certified';

        // Isi data eksternal + sorot milestone aktif 1..5
        document.getElementById('p_gate_lane').innerText = data.gate_lane;
        document.getElementById('p_gate_in').innerText = data.gate_in_time;
        document.getElementById('p_gate_out').innerText = data.gate_out_time;
        document.getElementById('p_tat').innerText = 'TAT: ' + data.tat_text;
        document.getElementById('p_location').innerText = data.current_location;
        document.getElementById('p_equipment').innerText = data.handling_equipment;

        const pgTxt = data.pre_gate_code ? ` (${data.pre_gate_code})` : '';
        const activeStep = parseInt(data.milestone_step || 1, 10);
        const stateText = (s) => (s < activeStep || activeStep === 5) ? 'SELESAI' : (s === activeStep ? 'TAHAP AKTIF' : 'MENUNGGU');
        for (let s = 1; s <= 5; s++) {
            const rowEl = document.getElementById('ms_ext_' + s);
            const dotEl = document.getElementById('ms_ext_dot_' + s);
            const cardEl = document.getElementById('ms_ext_card_' + s);
            const stEl = document.getElementById('ms_ext_state_' + s);
            if (!rowEl || !dotEl || !cardEl) continue;
            const isDone = (s < activeStep) || (activeStep === 5);
            const isCur  = (s === activeStep && activeStep < 5);
            rowEl.classList.toggle('opacity-55', !isDone && !isCur);
            dotEl.className = isDone
                ? 'absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-emerald-600 ring-4 ring-emerald-100 flex items-center justify-center text-[8px] text-white'
                : (isCur
                    ? 'absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-[#0170b9] ring-4 ring-blue-200 animate-pulse flex items-center justify-center text-[8px] text-white'
                    : 'absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-slate-300 ring-2 ring-slate-100 flex items-center justify-center text-[8px] text-white');
            cardEl.className = isDone
                ? 'bg-emerald-50/60 p-3 rounded-xl border border-emerald-200'
                : (isCur
                    ? 'bg-blue-50/70 p-3 rounded-xl border-2 border-[#0170b9] shadow-2xs'
                    : 'bg-slate-50 p-3 rounded-xl border border-slate-200');
            if (stEl) {
                if (s === 1) stEl.textContent = isDone ? `Pre-Advice${pgTxt} Valid & Masuk` : `Siap Scan Gate-In${pgTxt}`;
                if (s === 2) stEl.textContent = isDone ? 'RFID & Billing Auto-Paid Tervalidasi' : (isCur ? 'Proses Gate-In & Timbang VGM' : 'Menunggu Scan Barcode Masuk');
                if (s === 3) stEl.textContent = stateText(3);
                if (s === 4) stEl.textContent = isDone ? 'Siap / Selesai Klirens' : (isCur ? (data.gate_out_ready ? 'Siap Scan Barcode Gate-Out' : (data.gate_out_time || 'Menunggu Klirens Gate-Out')) : 'Menunggu Selesai Bongkar/Muat');
            }
        }
    }

    // Tombol Lintas Modul (dukung juga ref_container saat Chassis Kosong pasca Lift-Off)
    const btnC = document.getElementById('btnTrkCont');
    const btn3 = document.getElementById('btnTrk3D');
    const btnB = document.getElementById('btnTrkBilling');
    const modalTraceCtr = (data.ref_container && data.ref_container !== '-')
        ? data.ref_container
        : ((data.container_number && data.container_number !== '-' && data.container_number !== 'Chassis Siap Muat' && !String(data.container_number).startsWith('Chassis Kosong')) ? data.container_number : '');
    if (modalTraceCtr !== '') {
        if (btnC) {
            btnC.classList.remove('hidden');
            btnC.href = `dashboard.php?page=kontainer&search=${encodeURIComponent(modalTraceCtr)}&open=1`;
        }
        if (btn3) {
            btn3.classList.remove('hidden');
            btn3.href = `dashboard.php?page=twin&focus_box=${encodeURIComponent(modalTraceCtr)}`;
        }
        if (btnB) {
            btnB.classList.remove('hidden');
            btnB.href = `dashboard.php?page=billing&search=${encodeURIComponent(modalTraceCtr)}`;
        }
    } else {
        if (btnC) btnC.classList.add('hidden');
        if (btn3) btn3.classList.add('hidden');
        if (btnB) btnB.classList.add('hidden');
    }

    document.getElementById('gatePassModal').classList.remove('hidden');
}

function closeGatePassModal() {
    document.getElementById('gatePassModal').classList.add('hidden');
}

// URL Deep-Linking Initializer for Trucking Monitor
setTimeout(() => {
    try {
        const urlParams = new URLSearchParams(window.location.search);
        const searchParam = urlParams.get('search') || urlParams.get('plate') || urlParams.get('q');
        const statusParam = urlParams.get('status');
        const fleetParam = urlParams.get('fleet');
        const milestoneParam = urlParams.get('milestone');
        const pgParam = urlParams.get('pg');
        if (pgParam) {
            const input = document.getElementById('searchTruckInput');
            if (input) {
                input.value = pgParam;
                filterTrucks();
            }
            if (window.cidpToast) {
                cidpToast('Milestone Truk', `Menampilkan progress milestone untuk tiket ${pgParam}.`, 'info');
            }
        }
        if (milestoneParam) {
            setTruckMilestoneFilter(milestoneParam);
        }
        if (searchParam) {
            const input = document.getElementById('searchTruckInput');
            if (input) {
                input.value = searchParam;
                filterTrucks();
            }
        }
        if (statusParam) {
            const select = document.getElementById('filterStatus');
            if (select) {
                select.value = statusParam;
                filterTrucks();
            }
        }
        if (fleetParam) {
            const fleetSelect = document.getElementById('filterFleetType');
            if (fleetSelect) {
                fleetSelect.value = fleetParam;
                filterTrucks();
            }
        }
    } catch(e) {}
}, 200);

window.addEventListener('click', function(e) {
    const modal = document.getElementById('gatePassModal');
    if (e.target === modal) {
        closeGatePassModal();
    }
});

function getTruckingExportData() {
    const headers = ['Nopol', 'Nama Supir', 'Perusahaan', 'No. Kontainer', 'Lokasi Saat Ini', 'Status', 'Gate In', 'Gate Out', 'Turnaround Time (TAT)'];
    const rows = [];
    const tableRows = document.querySelectorAll('#truckTable tbody tr.truck-row');

    tableRows.forEach(row => {
        if (row.dataset.filteredOut !== '1') {
            const rawJson = row.getAttribute('data-truck-json');
            if (!rawJson) return;
            try {
                const data = JSON.parse(rawJson);
                rows.push([
                    data.license_plate,
                    data.driver_name,
                    data.company,
                    data.container_number,
                    data.current_location,
                    data.status_text,
                    data.gate_in_time,
                    data.gate_out_time,
                    data.tat_text
                ]);
            } catch (e) {
                console.error("Error parsing row data", e);
            }
        }
    });
    return { headers, rows };
}

function exportTruckingExcel() {
    const { headers, rows } = getTruckingExportData();
    CIDPExport.toExcel(headers, rows, 'Data Trucking', 'Laporan_Trucking_CIDP');
}

function exportTruckingPDF() {
    const { headers, rows } = getTruckingExportData();
    CIDPExport.toPDF('Laporan Manajemen Trucking & Gate', headers, rows, 'Laporan_Trucking_CIDP');
}
</script>
<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script src="assets/vendor/qrcode.min.js"></script>
