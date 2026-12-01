<?php
// =============================================================================
// MODUL: MANAJEMEN TRUCKING & ARMADA LANGSIR (TMS - FLEET & GATE TRAFFIC)
// File: pages/trucking.php
// CIDP DPMS — Conclusion Intermodal Dry Port Management System
// Pilar: TMS (Transportation Management System)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/gate_lanes_helper.php';
cidp_ensure_gate_schema($pdo);
$gate_lanes_catalog = cidp_gate_lane_catalog();
$inbound_lanes_list = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'IN'));
$outbound_lanes_list = array_values(array_filter($gate_lanes_catalog, fn($l) => $l['direction'] === 'OUT'));

// Ambil data truk dari database (termasuk Pre-Advice 'scheduled' di luar terminal)
$raw_trucks = [];
try {
    $stmt = $pdo->query("SELECT * FROM trucks ORDER BY (status = 'scheduled') DESC, id ASC");
    $raw_trucks = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
    'RS-02 (Agus Setiawan)',
    'RS-01 (Budi Santoso)',
    'RTG-01 (Joko Susilo)',
    'RS-03 (Rudi Hermawan)'
];

// 1. Truk Eksternal (Highway Drayage / Angkutan Jalan Tol)
$external_trucks = [];
foreach ($raw_trucks as $idx => $t) {
    $t['fleet_type'] = 'external';
    $t['fleet_label'] = 'Truk Eksternal (Highway)';
    $t['unit_model'] = 'Highway Drayage Prime Mover';
    $t['do_number'] = $t['do_number'] ?? ('DO-2026/CIDP/' . str_pad($idx + 101, 4, '0', STR_PAD_LEFT));
    $t['driver_sim'] = $t['driver_sim'] ?? ('SIM B2 Umum #' . (982100 + $idx));
    $resolvedInCode = !empty($t['gate_lane'])
        ? cidp_normalize_gate_lane($t['gate_lane'], 'IN')
        : $inbound_lanes_list[$idx % count($inbound_lanes_list)]['code'];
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
        $mins = round((strtotime($t['gate_out_time']) - strtotime($t['gate_in_time'])) / 60);
        $t['tat_text'] = "{$mins} Menit (Selesai)";
    } elseif (!empty($t['gate_in_time'])) {
        $mins = round((time() - strtotime($t['gate_in_time'])) / 60);
        $t['tat_text'] = "{$mins} Menit (Berjalan)";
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
        'container_number' => 'MSKU9182374',
        'status' => 'loading',
        'mission_type' => 'shunting_rail_yard',
        'mission_label' => 'Langsir KA Siding ↔ Yard Blok A',
        'target_route' => 'Rel Siding Pasoso ↔ Yard Blok A',
        'do_number' => 'SHNT-2026/KA-YARD/112',
        'gate_lane' => 'Jalur Sirkulasi Internal 35 Ha',
        'current_location' => 'Siding Rel KA Pasoso (Proses Lift-On RTG)',
        'handling_equipment' => 'RTG-01 Pasoso (Lift-On Rel)',
        'weight_tare' => 8400,
        'weight_net' => 26850,
        'weight_gross' => 35250,
        'gate_in_time' => date('Y-m-d H:i:s', strtotime('-12 minutes')),
        'gate_out_time' => null,
        'tat_text' => '9.1 Menit (Siklus Langsir)'
    ]
];

// Gabungkan armada: internal shunting di baris atas untuk visualisasi demo
$trucks = array_merge($internal_trucks, $external_trucks);

// Hitung KPI
$total_in_yard = 0;
$total_queuing = 0;
$total_at_gate = 0;
$total_gate_out = 0;
$total_internal = count($internal_trucks);
$total_ext_in_yard = 0;

foreach ($trucks as $t) {
    if ($t['fleet_type'] === 'external') {
        if ($t['status'] === 'in_yard' || $t['status'] === 'loading') {
            $total_ext_in_yard++;
            $total_in_yard++;
        } elseif ($t['status'] === 'queuing') {
            $total_queuing++;
        } elseif ($t['status'] === 'at_gate') {
            $total_at_gate++;
        } elseif ($t['status'] === 'gate_out') {
            $total_gate_out++;
        }
    } else {
        // Internal shunting selalu aktif di area terminal
        $total_in_yard++;
    }
}
$total_trucks = count($trucks);
$appointments_list = [];
$pickup_ready_ctrs = [];
$apt_slots_matrix = [];
$apt_days = [
    date('Y-m-d') => 'Hari Ini (' . date('d M') . ')',
    date('Y-m-d', strtotime('+1 day')) => 'Besok (' . date('d M', strtotime('+1 day')) . ')',
    date('Y-m-d', strtotime('+2 days')) => date('D, d M', strtotime('+2 days')),
];
$apt_windows = [
    '06' => '06:00 - 08:00',
    '08' => '08:00 - 10:00',
    '10' => '10:00 - 12:00',
    '12' => '12:00 - 14:00',
    '14' => '14:00 - 16:00',
    '16' => '16:00 - 18:00',
];
$apt_lanes = ['IN-01', 'IN-02', 'IN-03', 'OUT-01', 'OUT-02'];
$CAP_PER_LANE = 4; // Asumsi kapasitas demo: 4 truk per lajur per jendela 2-jam

try {
    ensure_integration_schema($pdo);
    $appointments_list = $pdo->query("SELECT * FROM truck_appointments ORDER BY id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
    $pickup_ready_ctrs = $pdo->query("SELECT container_number, flow_direction, load_status, lifecycle_state, shipping_line, booking_bl_number FROM containers WHERE status IN ('in_yard','expected') ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($apt_days as $dKey => $_lbl) {
        foreach ($apt_windows as $wKey => $_wLbl) {
            $apt_slots_matrix[$dKey][$wKey] = ['total' => 0, 'lanes' => [], 'items' => []];
        }
    }
    foreach ($appointments_list as $apRow) {
        if (!in_array((string)$apRow['status'], ['BOOKED', 'CHECKED_IN'], true)) continue;
        $ts = strtotime((string)$apRow['slot_start']);
        if (!$ts) continue;
        $dKey = date('Y-m-d', $ts);
        $hr   = (int)date('H', $ts);
        $blk  = str_pad((string)(floor($hr / 2) * 2), 2, '0', STR_PAD_LEFT);
        if (isset($apt_slots_matrix[$dKey][$blk])) {
            $ln = strtoupper((string)($apRow['gate_lane'] ?: 'IN-01'));
            $apt_slots_matrix[$dKey][$blk]['total']++;
            $apt_slots_matrix[$dKey][$blk]['lanes'][$ln] = ($apt_slots_matrix[$dKey][$blk]['lanes'][$ln] ?? 0) + 1;
            $apt_slots_matrix[$dKey][$blk]['items'][] = $apRow['truck_plate'] . ' (' . $ln . ')';
        }
    }
} catch (Throwable $e) {}
?>

<div class="space-y-4">

    <!-- PANEL APPOINTMENT TRUK & KALENDER KAPASITAS SLOT GATE -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 border-b border-slate-100 pb-3">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="ti ti-calendar-time text-[#0170b9] text-lg"></i>
                    <span>Kalender Appointment Truk &amp; Kapasitas Slot Gate</span>
                </h2>
                <p class="text-[11px] text-slate-500">Klik sel jam pada kalender di bawah untuk memilih jadwal kedatangan otomatis. Kapasitas asumsi demo: <strong><?= $CAP_PER_LANE ?> truk/lajur</strong> per jendela 2 jam.</p>
            </div>
            <div class="flex items-center gap-2 shrink-0 flex-wrap">
                <select id="aptCalendarLaneFilter" onchange="renderAptCalendarFilter()" class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 text-xs font-bold text-slate-700">
                    <option value="ALL">Semua Lajur (Kap. <?= $CAP_PER_LANE * count($apt_lanes) ?>/Slot)</option>
                    <?php foreach ($apt_lanes as $al): ?>
                        <option value="<?= $al ?>">Lajur <?= $al ?> (Kap. <?= $CAP_PER_LANE ?>/Slot)</option>
                    <?php endforeach; ?>
                </select>
                <span class="px-2.5 py-1 rounded-lg bg-blue-50 text-[#004b87] border border-blue-200 text-[11px] font-bold">
                    <?= count($appointments_list) ?> Slot Terdaftar
                </span>
            </div>
        </div>

        <!-- MATRIKS KALENDER SLOT 3 HARI x 6 JENDELA JAM -->
        <div class="overflow-x-auto border border-slate-200 rounded-xl">
            <table class="w-full text-left text-[11px] border-collapse" id="aptSlotCalendarTable">
                <thead>
                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200">
                        <th class="py-2 px-3 font-extrabold uppercase text-[10px]">Jendela Waktu</th>
                        <?php foreach ($apt_days as $dKey => $dLabel): ?>
                            <th class="py-2 px-3 font-extrabold text-center"><?= htmlspecialchars($dLabel) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($apt_windows as $wKey => $wLbl): ?>
                        <tr>
                            <td class="py-2 px-3 font-mono font-bold text-slate-700 bg-slate-50/50 whitespace-nowrap"><?= $wLbl ?></td>
                            <?php foreach ($apt_days as $dKey => $dLabel):
                                $cell = $apt_slots_matrix[$dKey][$wKey] ?? ['total' => 0, 'lanes' => [], 'items' => []];
                                $totalCapAll = $CAP_PER_LANE * count($apt_lanes);
                                $used = (int)$cell['total'];
                                $pct = $totalCapAll > 0 ? ($used / $totalCapAll) : 0;
                                $cls = $pct >= 1.0
                                    ? 'bg-rose-50 border-rose-300 text-rose-800 hover:bg-rose-100'
                                    : ($pct >= 0.7 ? 'bg-amber-50 border-amber-300 text-amber-800 hover:bg-amber-100' : 'bg-emerald-50/60 border-emerald-200 text-emerald-800 hover:bg-emerald-100');
                                $lanesJson = htmlspecialchars(json_encode($cell['lanes']), ENT_QUOTES);
                                $itemsTxt = !empty($cell['items']) ? implode(', ', $cell['items']) : 'Belum ada truk';
                            ?>
                                <td class="p-1.5 text-center">
                                    <button type="button"
                                            onclick="pickCalendarSlot('<?= $dKey ?>', '<?= $wKey ?>', this)"
                                            data-used-all="<?= $used ?>"
                                            data-cap-all="<?= $totalCapAll ?>"
                                            data-cap-lane="<?= $CAP_PER_LANE ?>"
                                            data-lanes="<?= $lanesJson ?>"
                                            title="<?= htmlspecialchars($itemsTxt) ?>"
                                            class="apt-cal-cell w-full px-2 py-1.5 rounded-lg border text-left transition cursor-pointer <?= $cls ?>">
                                        <div class="flex items-center justify-between font-mono font-extrabold">
                                            <span class="apt-cal-ratio"><?= $used ?>/<?= $totalCapAll ?></span>
                                            <span class="apt-cal-badge text-[9px] uppercase"><?= $pct >= 1 ? 'Penuh' : ($pct >= 0.7 ? 'Padat' : 'Tersedia') ?></span>
                                        </div>
                                        <div class="text-[9.5px] opacity-80 truncate mt-0.5"><?= htmlspecialchars($itemsTxt) ?></div>
                                    </button>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <form onsubmit="submitTruckAppointment(event)" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-8 gap-2 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200/80">
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Jenis Appointment</label>
                <select id="aptType" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-bold text-slate-800">
                    <option value="IMPORT_PICKUP">Jemput Kontainer Impor (Isi)</option>
                    <option value="EMPTY_PICKUP">Jemput Empty Release (Ekspor)</option>
                    <option value="EXPORT_DROP">Antar Kontainer Isi Ekspor</option>
                    <option value="EMPTY_RETURN">Antar Empty Return (Eks-Impor)</option>
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Plat Nomor Truk *</label>
                <input type="text" id="aptPlate" required placeholder="B 9788 CKR" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Nama Sopir &amp; PT</label>
                <input type="text" id="aptDriver" value="Dedi Kurniawan - PT Mitra Trans" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Nomor Kontainer</label>
                <input type="text" id="aptCtr" list="aptCtrList" placeholder="Pilih / ketik box" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase">
                <datalist id="aptCtrList">
                    <?php foreach ($pickup_ready_ctrs as $pc): ?>
                        <option value="<?= htmlspecialchars($pc['container_number']) ?>"><?= htmlspecialchars($pc['flow_direction'] . ' • ' . $pc['lifecycle_state']) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Tanggal Slot</label>
                <input type="date" id="aptDate" value="<?= date('Y-m-d') ?>" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Jendela Jam</label>
                <select id="aptHourWindow" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold text-slate-800">
                    <?php foreach ($apt_windows as $wKey => $wLbl): ?>
                        <option value="<?= $wKey ?>"><?= $wLbl ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Lajur Gate</label>
                <select id="aptLane" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold text-slate-800">
                    <?php foreach ($apt_lanes as $al): ?>
                        <option value="<?= $al ?>"><?= $al ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" id="aptRef" value="">
            </div>
            <div class="flex items-end">
                <button type="submit" class="w-full px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold transition cursor-pointer flex items-center justify-center gap-1.5">
                    <i class="ti ti-calendar-plus text-sm"></i>
                    <span>Booking</span>
                </button>
            </div>
        </form>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse" id="truckAppointmentsTable" data-cidp-grid="1" data-grid-limit="6">
                <thead>
                    <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10.5px] uppercase">
                        <th class="py-2 px-2.5 font-extrabold">Kode Slot</th>
                        <th class="py-2 px-2.5 font-extrabold">Jenis Pergerakan</th>
                        <th class="py-2 px-2.5 font-extrabold">Armada &amp; Sopir</th>
                        <th class="py-2 px-2.5 font-extrabold">Kontainer &amp; Lajur</th>
                        <th class="py-2 px-2.5 font-extrabold">Jendela Waktu</th>
                        <th class="py-2 px-2.5 font-extrabold">Status</th>
                        <th class="py-2 px-2.5 font-extrabold text-right">Lanjut</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($appointments_list)): ?>
                        <tr data-empty-row><td colspan="7" class="py-4 text-center text-slate-400">Belum ada slot appointment truk terjadwal.</td></tr>
                    <?php else: foreach ($appointments_list as $ap): ?>
                        <tr class="hover:bg-slate-50/80">
                            <td class="py-2 px-2.5 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($ap['appointment_code']) ?></td>
                            <td class="py-2 px-2.5 font-bold text-slate-800"><?= htmlspecialchars($ap['appointment_type']) ?></td>
                            <td class="py-2 px-2.5">
                                <div class="font-mono font-bold text-slate-900"><?= htmlspecialchars($ap['truck_plate']) ?></div>
                                <div class="text-[10.5px] text-slate-500"><?= htmlspecialchars($ap['driver_name'] . ' • ' . $ap['trucking_company']) ?></div>
                            </td>
                            <td class="py-2 px-2.5 font-mono">
                                <span class="font-bold text-slate-900"><?= htmlspecialchars($ap['container_number'] ?: '-') ?></span>
                                <span class="ml-1 px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 text-[9.5px] font-bold"><?= htmlspecialchars($ap['gate_lane'] ?: 'IN-01') ?></span>
                            </td>
                            <td class="py-2 px-2.5 text-[11px] font-mono text-slate-700">
                                <?= date('d/m H:i', strtotime($ap['slot_start'])) ?> &ndash; <?= date('H:i', strtotime($ap['slot_end'])) ?>
                            </td>
                            <td class="py-2 px-2.5">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $ap['status'] === 'COMPLETED' ? 'bg-emerald-100 text-emerald-800' : ($ap['status'] === 'CHECKED_IN' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800') ?>">
                                    <?= htmlspecialchars($ap['status']) ?>
                                </span>
                            </td>
                            <td class="py-2 px-2.5 text-right">
                                <a href="dashboard.php?page=gate&ctr=<?= urlencode((string)$ap['container_number']) ?>&plate=<?= urlencode((string)$ap['truck_plate']) ?>" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1">
                                    <span>Proses di Gate</span>
                                    <i class="ti ti-arrow-right text-xs"></i>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <script>
    window.pickCalendarSlot = function(dateStr, hourStr, btn) {
        const dEl = document.getElementById('aptDate');
        const hEl = document.getElementById('aptHourWindow');
        const laneFilter = document.getElementById('aptCalendarLaneFilter')?.value || 'ALL';
        const lEl = document.getElementById('aptLane');
        if (dEl) dEl.value = dateStr;
        if (hEl) hEl.value = hourStr;
        if (lEl && laneFilter !== 'ALL') {
            lEl.value = laneFilter;
        }
        document.querySelectorAll('.apt-cal-cell').forEach(c => c.classList.remove('ring-2', 'ring-[#0170b9]'));
        if (btn) btn.classList.add('ring-2', 'ring-[#0170b9]');
        if (window.cidpToast) {
            cidpToast('Slot Waktu Dipilih', dateStr + ' pukul ' + hourStr + ':00 WIB' + (laneFilter !== 'ALL' ? ' (' + laneFilter + ')' : ''), 'info');
        }
    };

    window.renderAptCalendarFilter = function() {
        const lane = document.getElementById('aptCalendarLaneFilter')?.value || 'ALL';
        document.querySelectorAll('.apt-cal-cell').forEach(btn => {
            const lanesMap = JSON.parse(btn.dataset.lanes || '{}');
            const cap = lane === 'ALL' ? Number(btn.dataset.capAll || 20) : Number(btn.dataset.capLane || 4);
            const used = lane === 'ALL' ? Number(btn.dataset.usedAll || 0) : Number(lanesMap[lane] || 0);
            const ratioEl = btn.querySelector('.apt-cal-ratio');
            const badgeEl = btn.querySelector('.apt-cal-badge');
            if (ratioEl) ratioEl.textContent = used + '/' + cap;
            const pct = cap > 0 ? used / cap : 0;
            if (badgeEl) badgeEl.textContent = pct >= 1 ? 'Penuh' : (pct >= 0.7 ? 'Padat' : 'Tersedia');
            btn.className = 'apt-cal-cell w-full px-2 py-1.5 rounded-lg border text-left transition cursor-pointer ' + (
                pct >= 1 ? 'bg-rose-50 border-rose-300 text-rose-800 hover:bg-rose-100'
                : (pct >= 0.7 ? 'bg-amber-50 border-amber-300 text-amber-800 hover:bg-amber-100' : 'bg-emerald-50/60 border-emerald-200 text-emerald-800 hover:bg-emerald-100')
            );
        });
    };

    window.submitTruckAppointment = function(ev) {
        ev.preventDefault();
        const rawDrv = document.getElementById('aptDriver').value || 'Sopir Mitra';
        const parts = rawDrv.split('-');
        const plate = document.getElementById('aptPlate').value.trim().toUpperCase();
        const tp = document.getElementById('aptType').value;
        const dStr = document.getElementById('aptDate')?.value || '';
        const hStr = document.getElementById('aptHourWindow')?.value || '08';
        const lane = document.getElementById('aptLane')?.value || 'IN-01';
        const slotStart = (dStr ? dStr : new Date().toISOString().slice(0, 10)) + ' ' + hStr + ':00:00';
        return window.cidpTriggerAction({
            title: 'Konfirmasi Booking Slot Appointment Truk',
            target: plate + ' (' + lane + ' • ' + hStr + ':00)',
            message: 'Daftarkan slot kedatangan/penjemputan untuk armada ' + plate + ' pada ' + slotStart + ' di lajur ' + lane + '?',
            confirmText: 'Ya, Booking Slot',
            cancelText: 'Tidak',
            btn: ev.submitter,
            payload: {
                action: 'create_appointment',
                appointment_type: tp,
                truck_plate: plate,
                driver_name: (parts[0] || 'Sopir').trim(),
                trucking_company: (parts[1] || 'PT Trucking Mitra').trim(),
                container_number: document.getElementById('aptCtr').value,
                booking_or_ro_number: document.getElementById('aptRef')?.value || '',
                slot_start: slotStart,
                gate_lane: lane
            }
        });
    };
    </script>

    <!-- Header & Subtitle (Executive Compact) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/80 shadow-2xs">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-gradient-to-br from-orange-500 to-orange-600 text-white flex items-center justify-center text-xs shadow-xs flex-shrink-0">
                <i class="fa-solid fa-truck-front"></i>
            </div>
            <div>
                <div class="flex items-center space-x-2">
                    <h2 class="text-[13px] font-extrabold text-slate-900 leading-tight">Manajemen Trucking &amp; Armada Langsir</h2>
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[9px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                        <i class="fa-solid fa-route mr-1 text-[8px]"></i> Pilar TMS
                    </span>
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        <span class="w-1.5 h-1.5 mr-1 rounded-full bg-emerald-500 animate-pulse"></span> Gerbang &amp; Timbangan Aktif
                    </span>
                    <span class="px-1.5 py-0.5 text-[9px] font-bold rounded-md bg-orange-50 text-orange-700 border border-orange-200">
                        80T SOLAS VGM
                    </span>
                </div>
                <div class="text-[9px] font-bold text-orange-600 tracking-wider uppercase mt-0.5">Truk Eksternal (Highway) • Head Truck Langsir Internal (Terminal Tractor) • Turnaround Time</div>
            </div>
        </div>
        <div class="flex items-center space-x-1.5 flex-shrink-0 flex-wrap">
            <button onclick="showAddTruckModal()" class="px-2.5 py-1 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white rounded-lg text-[11px] font-bold transition flex items-center space-x-1 shadow-xs">
                <i class="fa-solid fa-plus text-[10px]"></i>
                <span>+ Registrasi Truk</span>
            </button>
            <button onclick="exportTruckingExcel()" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-emerald-50 text-emerald-700 rounded-lg text-[11px] font-bold transition flex items-center space-x-1 shadow-2xs">
                <i class="fa-solid fa-file-excel text-emerald-600 text-[10px]"></i>
                <span>Excel</span>
            </button>
            <button onclick="exportTruckingPDF()" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-rose-50 text-rose-700 rounded-lg text-[11px] font-bold transition flex items-center space-x-1 shadow-2xs">
                <i class="fa-solid fa-file-pdf text-rose-600 text-[10px]"></i>
                <span>PDF</span>
            </button>
            <a href="dashboard.php?page=alat" class="px-2.5 py-1 bg-orange-500 hover:bg-orange-600 text-white text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center">
                <i class="fa-solid fa-dolly mr-1 text-[10px] text-amber-400"></i> Alat Berat YMS
            </a>
        </div>
    </div>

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
                <h3 class="text-[13.5px] font-extrabold text-amber-700 tracking-tight leading-tight mt-0.5"><?= $total_internal ?> <span class="text-[10px] font-medium text-amber-600">Unit Aktif</span></h3>
                <div class="text-[9px] text-amber-700 font-medium">Terminal Tractor (Siding ↔ CFS)</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-tractor"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-blue-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Antrian Gerbang &amp; VGM</p>
                <h3 class="text-[13.5px] font-extrabold text-blue-600 tracking-tight leading-tight mt-0.5"><?= $total_queuing + $total_at_gate ?> <span class="text-[10px] font-medium text-slate-400">Truk</span></h3>
                <div class="text-[9px] text-blue-600 font-medium"><?= $total_at_gate ?> Timbang / <?= $total_queuing ?> Antri</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-scale-balanced"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-emerald-300 transition">
            <div>
                <p class="text-[9px] font-bold uppercase text-slate-400 tracking-wider">Turnaround Time (TAT)</p>
                <h3 class="text-[13.5px] font-extrabold text-emerald-600 tracking-tight leading-tight mt-0.5">21.5 <span class="text-[10px] font-medium text-slate-400">Min</span> / 8.2 <span class="text-[10px] font-medium text-slate-400">Min</span></h3>
                <div class="text-[9px] text-emerald-600 font-medium"><i class="fa-solid fa-circle-check mr-1"></i>Eksternal vs Langsir</div>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-stopwatch-20"></i>
            </div>
        </div>
    </div>

    <!-- Filter & Search Toolbar (Compact) -->
    <div class="bg-white px-3.5 py-2 rounded-xl shadow-2xs border border-slate-200/80 flex flex-col md:flex-row items-center justify-between gap-2.5">
        <div class="relative w-full md:w-80">
            <span class="absolute inset-y-0 left-0 flex items-center pl-2.5 text-slate-400 pointer-events-none">
                <i class="fa-solid fa-magnifying-glass text-xs"></i>
            </span>
            <input type="text" id="searchTruckInput" onkeyup="filterTrucks()" placeholder="Cari Plat Nomor, KTT, Pengemudi, Kontainer..." 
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
                        <th class="py-2 px-3">Gerbang Masuk</th>
                        <th class="py-2 px-3">Muatan Kontainer</th>
                        <th class="py-2 px-3">Status Operasional</th>
                        <th class="py-2 px-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="text-xs divide-y divide-slate-100">
                    <?php foreach ($trucks as $idx => $t): ?>
                        <?php
                        $is_shunting = (($t['fleet_type'] ?? '') === 'internal_shunting');

                        // Status Badge
                        $badge_status = '';
                        if ($is_shunting) {
                            if ($t['status'] === 'loading') {
                                $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-300"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1 animate-pulse"></span>Langsir: Lift-On</span>';
                            } else {
                                $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-indigo-50 text-indigo-800 border border-indigo-200"><span class="w-1.5 h-1.5 rounded-full bg-indigo-500 mr-1 animate-pulse"></span>Langsir Aktif (35 Ha)</span>';
                            }
                        } elseif ($t['status'] === 'loading') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-purple-50 text-purple-700 border border-purple-200"><span class="w-1.5 h-1.5 rounded-full bg-purple-500 mr-1 animate-pulse"></span>Bongkar/Muat</span>';
                        } elseif ($t['status'] === 'in_yard') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200"><span class="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1 animate-pulse"></span>Di Lapangan</span>';
                        } elseif ($t['status'] === 'at_gate') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1 animate-ping"></span>Jembatan Timbang</span>';
                        } elseif ($t['status'] === 'scheduled') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200"><span class="w-1.5 h-1.5 rounded-full bg-indigo-500 mr-1"></span>Pre-Advice (Luar)</span>';
                        } elseif ($t['status'] === 'queuing') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">Antrian Pra-Gate</span>';
                        } elseif ($t['status'] === 'gate_out') {
                            $badge_status = '<span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200"><i class="fa-solid fa-check mr-1 text-[9px]"></i>Gate-Out Selesai</span>';
                        }

                        // Data JSON Lengkap untuk Modal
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
                            'mission_label' => $t['mission_label'] ?? '',
                            'target_route' => $t['target_route'] ?? '',
                            'container_number' => $t['container_number'] ?? 'Chassis Siap Muat',
                            'gate_lane' => $t['gate_lane'],
                            'gate_in_time' => $t['gate_in_time'] ? date('d M Y, H:i \W\I\B', strtotime($t['gate_in_time'])) : 'Belum Masuk Gate',
                            'gate_out_time' => $t['gate_out_time'] ? date('d M Y, H:i \W\I\B', strtotime($t['gate_out_time'])) : ($is_shunting ? 'Sirkulasi Terminal 35 Ha (Non-Gate)' : 'Masih di Dalam Area'),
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
                            data-plate="<?= strtolower($t['license_plate']) ?>"
                            data-driver="<?= strtolower($t['driver_name']) ?>"
                            data-company="<?= strtolower($t['company']) ?>"
                            data-status="<?= strtolower($t['status']) ?>"
                            data-fleet-type="<?= strtolower($t['fleet_type'] ?? 'external') ?>"
                            data-container="<?= strtolower($t['container_number'] ?? '') ?>"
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
                                        <span class="text-slate-400 text-[10px] ml-1.5">• <?= $t['gate_in_time'] ? date('H:i', strtotime($t['gate_in_time'])) : '-' ?></span>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <!-- Muatan Kontainer & Tujuan Yard -->
                            <td class="py-1.5 px-3 whitespace-nowrap">
                                <?php if (!empty($t['container_number'])): ?>
                                    <span class="font-mono font-bold text-orange-600 bg-orange-50 px-2 py-0.5 rounded border border-orange-200 text-[11px] block w-fit">
                                        <?= htmlspecialchars($t['container_number']) ?>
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

                            <!-- Tombol Aksi Detail & Aksi Pintas Lintas Modul -->
                            <td class="py-1.5 px-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center space-x-1" onclick="event.stopPropagation()">
                                    <?php if (($t['status'] ?? '') === 'scheduled'): ?>
                                    <button type="button" onclick="triggerTruckAnprArrival('<?= htmlspecialchars($t['license_plate'], ENT_QUOTES) ?>', '<?= htmlspecialchars($t['container_number'] ?? '', ENT_QUOTES) ?>')" class="px-2 py-1 bg-indigo-600 hover:bg-indigo-700 text-white text-[10px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1 cursor-pointer" title="Trigger Kamera ANPR &amp; RFID Gate-In">
                                        <i class="fa-solid fa-satellite-dish text-[9px]"></i>
                                        <span>Trigger Gate ANPR</span>
                                    </button>
                                    <?php endif; ?>
                                    <button onclick="showGatePassModal(<?= $json_pass ?>)" class="px-2 py-1 bg-slate-100 hover:bg-orange-500 text-slate-700 hover:text-white text-[11px] font-bold rounded transition shadow-2xs inline-flex items-center space-x-1" title="Lihat Detail Tiket Armada">
                                        <i class="fa-solid fa-file-lines text-[9px]"></i>
                                        <span>Milestone</span>
                                    </button>
                                    <?php if (!empty($t['container_number']) && $t['container_number'] !== 'Chassis Siap Muat'): ?>
                                    <a href="dashboard.php?page=kontainer&search=<?= urlencode($t['container_number']) ?>" class="w-6 h-6 rounded bg-blue-50 hover:bg-blue-600 text-blue-600 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Lacak Kontainer <?= $t['container_number'] ?>">
                                        <i class="fa-solid fa-boxes-stacked"></i>
                                    </a>
                                    <a href="dashboard.php?page=twin&focus_box=<?= urlencode($t['container_number']) ?>" class="w-6 h-6 rounded bg-amber-50 hover:bg-amber-500 text-amber-700 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Sorot di Digital Twin 3D">
                                        <i class="fa-solid fa-cube"></i>
                                    </a>
                                    <a href="dashboard.php?page=billing&search=<?= urlencode($t['container_number']) ?>" class="w-6 h-6 rounded bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Cek Faktur Billing">
                                        <i class="fa-solid fa-file-invoice-dollar"></i>
                                    </a>
                                    <?php endif; ?>
                                    <a href="dashboard.php?page=twin&view=gate" class="w-6 h-6 rounded bg-slate-100 hover:bg-slate-700 text-slate-600 hover:text-white flex items-center justify-center text-[10px] transition shadow-2xs" title="Lihat Gerbang di Digital Twin 3D">
                                        <i class="fa-solid fa-archway"></i>
                                    </a>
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
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-indigo-600 ring-4 ring-indigo-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-gray-50 p-3 rounded-xl border border-gray-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-gray-900">1. Pra-Gerbang (ANPR)</span>
                                <span class="text-[10px] text-gray-400">Deteksi Plat Otomatis</span>
                            </div>
                        </div>
                    </div>

                    <!-- Milestone 2: Gate-In & Timbang -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-indigo-600 ring-4 ring-indigo-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div class="bg-indigo-50/60 p-3 rounded-xl border border-indigo-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-indigo-950">2. Gate-In &amp; VGM 80T</span>
                                <span class="text-[10px] text-indigo-700 font-mono font-bold" id="p_gate_in">13:45 WIB</span>
                            </div>
                            <p class="text-gray-700 mt-1"><strong class="text-gray-900" id="p_gate_lane">Gate 01 Lane A</strong> &bull; RFID Tervalidasi</p>
                        </div>
                    </div>

                    <!-- Milestone 3: Manuver & Posisi Yard -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-blue-600 ring-4 ring-blue-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-location-dot"></i>
                        </div>
                        <div class="bg-blue-50/50 p-3 rounded-xl border border-blue-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-blue-950">3. Posisi Yard</span>
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800">AKTIF</span>
                            </div>
                            <p class="text-gray-700 mt-1 font-semibold" id="p_location">Slot Blok B / Bay 08</p>
                            <p class="text-gray-500 mt-0.5">Alat: <strong class="text-gray-800" id="p_equipment">RS-02 (Agus Setiawan)</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 4: Bongkar / Muat Kargo -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-purple-600 ring-4 ring-purple-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-boxes-stacked"></i>
                        </div>
                        <div class="bg-purple-50/50 p-3 rounded-xl border border-purple-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-purple-950">4. Bongkar / Muat</span>
                                <span class="text-[10px] text-purple-700 font-mono font-bold" id="p_container">MSKU9182374</span>
                            </div>
                            <p class="text-gray-700 mt-1">DO: <strong class="text-gray-900 font-mono" id="p_do">DO-2026/CIDP/0101</strong></p>
                        </div>
                    </div>

                    <!-- Milestone 5: Gate-Out -->
                    <div class="relative pl-6">
                        <div class="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-emerald-600 ring-4 ring-emerald-100 flex items-center justify-center text-[8px] text-white">
                            <i class="fa-solid fa-flag-checkered"></i>
                        </div>
                        <div class="bg-emerald-50/50 p-3 rounded-xl border border-emerald-100">
                            <div class="flex justify-between items-center">
                                <span class="font-bold text-emerald-950">5. Gate-Out</span>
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
                            <span class="text-[10px] text-amber-700 font-mono font-bold">DISPATCHED</span>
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
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800">AKTIF</span>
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
        <div class="bg-gray-50 px-6 py-4 border-t border-gray-100 flex items-center justify-between">
            <button onclick="printTruckGatePass()" class="px-4 py-2 bg-gradient-to-r from-orange-500 to-orange-600 hover:bg-[#0170b9] text-white text-xs font-bold rounded-xl transition flex items-center shadow-xs cursor-pointer">
                <i class="fa-solid fa-print mr-1.5"></i> Cetak Surat Jalan Resmi (A4)
            </button>
            <button onclick="closeGatePassModal()" class="px-5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 text-xs font-bold rounded-xl transition">
                Tutup Jendela
            </button>
        </div>

    </div>
</div>

<script>
// Filter realtime tabel trucking (Search + Status + Tipe Armada)
function filterTrucks() {
    const searchVal = document.getElementById('searchTruckInput').value.toLowerCase();
    const statusVal = document.getElementById('filterStatus').value.toLowerCase();
    const fleetVal = document.getElementById('filterFleetType') ? document.getElementById('filterFleetType').value.toLowerCase() : '';

    const rows = document.querySelectorAll('#truckTable tbody tr.truck-row');

    rows.forEach(row => {
        const plate = row.getAttribute('data-plate') || '';
        const driver = row.getAttribute('data-driver') || '';
        const company = row.getAttribute('data-company') || '';
        const status = row.getAttribute('data-status') || '';
        const fleetType = row.getAttribute('data-fleet-type') || '';
        const container = row.getAttribute('data-container') || '';
        const doNum = row.getAttribute('data-do') || '';

        const matchSearch = (plate.includes(searchVal) || driver.includes(searchVal) || company.includes(searchVal) || container.includes(searchVal) || doNum.includes(searchVal));
        const matchStatus = (!statusVal || status === statusVal);
        const matchFleet = (!fleetVal || fleetType === fleetVal);

        row.dataset.filteredOut = (matchSearch && matchStatus && matchFleet) ? '0' : '1';
    });

    if (window.CIDPTableTools) {
        window.CIDPTableTools.apply('#truckTable');
    }
}

function resetTruckFilter() {
    document.getElementById('searchTruckInput').value = '';
    document.getElementById('filterStatus').value = '';
    if (document.getElementById('filterFleetType')) document.getElementById('filterFleetType').value = '';
    filterTrucks();
}

// Buka Modal Tiket & Milestone Dokumen Resmi
let currentGatePassData = null;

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

        // Isi data internal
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

        // Isi data eksternal
        document.getElementById('p_gate_lane').innerText = data.gate_lane;
        document.getElementById('p_gate_in').innerText = data.gate_in_time;
        document.getElementById('p_gate_out').innerText = data.gate_out_time;
        document.getElementById('p_tat').innerText = 'TAT: ' + data.tat_text;
        document.getElementById('p_location').innerText = data.current_location;
        document.getElementById('p_equipment').innerText = data.handling_equipment;
    }

    // Tombol Lintas Modul
    const btnC = document.getElementById('btnTrkCont');
    const btn3 = document.getElementById('btnTrk3D');
    const btnB = document.getElementById('btnTrkBilling');
    if (data.container_number && data.container_number !== '-' && data.container_number !== 'Chassis Siap Muat') {
        if (btnC) {
            btnC.classList.remove('hidden');
            btnC.href = `dashboard.php?page=kontainer&search=${encodeURIComponent(data.container_number)}&open=1`;
        }
        if (btn3) {
            btn3.classList.remove('hidden');
            btn3.href = `dashboard.php?page=twin&focus_box=${encodeURIComponent(data.container_number)}`;
        }
        if (btnB) {
            btnB.classList.remove('hidden');
            btnB.href = `dashboard.php?page=billing&search=${encodeURIComponent(data.container_number)}`;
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
        if (row.style.display !== 'none') {
            const onclickStr = row.getAttribute('onclick') || '';
            const match = onclickStr.match(/showGatePassModal\((.*?)\)/);
            if (match && match[1]) {
                try {
                    const data = JSON.parse(match[1]);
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

function showAddTruckModal() {
    document.getElementById('addTruckModal').classList.remove('hidden');
}
function closeAddTruckModal() {
    document.getElementById('addTruckModal').classList.add('hidden');
}

async function submitAddTruck(e) {
    e.preventDefault();
    const form = e.target;
    const plateVal = (form.querySelector('[name="license_plate"]')?.value || '').trim();
    if (window.cidpConfirm) {
        const ok = await window.cidpConfirm({
            title: 'Konfirmasi Registrasi Armada',
            target: plateVal || 'Armada Baru',
            message: 'Simpan registrasi truk masuk ini ke antrean gerbang dry port?',
            confirmText: 'Ya, Daftarkan',
            cancelText: 'Tidak, Batal',
            tone: 'primary'
        });
        if (!ok) return;
    }

    const formData = new FormData(form);
    try {
        const res = await fetch('api/crud.php?action=add_truck', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();
        if (data.success) {
            closeAddTruckModal();
            form.reset();
            if (window.cidpSoftRefreshContent) {
                await window.cidpSoftRefreshContent({
                    title: 'Pre-Advice Truk Terdaftar (Status Scheduled)',
                    message: data.message || `Armada ${plateVal || ''} tercatat di luar terminal dan menunggu trigger ANPR Gate.`,
                    type: 'success'
                });
            }
        } else {
            if (window.cidpToast) cidpToast('Gagal Mendaftarkan Pre-Advice', data.message || 'Terjadi kesalahan', 'error');
        }
    } catch (err) {
        console.error(err);
        if (window.cidpToast) cidpToast('Terjadi Kesalahan', err.message || 'Koneksi gagal', 'error');
    }
}

async function triggerTruckAnprArrival(plate, ctrNo) {
    try {
        const res = await fetch('api/ingest_event.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                event_type: 'TRUCK_GATE_ARRIVAL',
                source_device: 'ANPR-GATE-CAM',
                payload: {
                    truck_plate: plate,
                    container_number: ctrNo
                }
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            if (window.cidpSoftRefreshContent) {
                await window.cidpSoftRefreshContent({
                    title: 'ANPR Gate-In Berhasil (' + plate + ')',
                    message: (data.decision_summary?.reason || data.tri_flow?.information || 'Truk memasuki gerbang terminal.'),
                    type: 'success'
                });
            }
        } else {
            if (window.cidpToast) cidpToast('Interlock ANPR Gate (' + plate + ')', data.error || data.message || 'Ditahan DLQ.', 'warning');
            if (window.cidpSoftRefreshContent) await window.cidpSoftRefreshContent();
        }
    } catch (err) {
        if (window.cidpToast) cidpToast('Gagal Memicu ANPR', err.message, 'error');
    }
}
</script>

<!-- Add Truck Modal (Pre-Advice Feed) -->
<div id="addTruckModal" class="fixed inset-0 z-50 hidden overflow-y-auto bg-gray-900/60 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full overflow-hidden animate-fadeIn border border-gray-100">
        <div class="bg-gradient-to-r from-orange-500 via-orange-600 to-amber-600 text-white p-4 flex items-center justify-between">
            <div>
                <h3 class="font-bold text-base">Pre-Advice Kedatangan Truk (Pra-Gate)</h3>
                <p class="text-[11px] text-orange-100">Status awal <code>scheduled</code> (di luar terminal) hingga kamera ANPR aktif.</p>
            </div>
            <button onclick="closeAddTruckModal()" class="text-white hover:text-gray-200"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form onsubmit="submitAddTruck(event)" class="p-5 space-y-3.5">
            <!-- Pilihan Tugas / Misi -->
            <div>
                <label class="block text-xs font-bold text-gray-700 mb-1.5">Jenis Tugas / Misi Operasional:</label>
                <div class="grid grid-cols-2 gap-2">
                    <label class="flex items-center p-2.5 border border-blue-200 rounded-xl bg-blue-50/50 cursor-pointer hover:bg-blue-50 transition">
                        <input type="radio" name="job_type" value="drop_off" checked onchange="toggleJobType(this.value)" class="text-blue-600 focus:ring-blue-500 mr-2">
                        <div>
                            <span class="text-xs font-bold text-blue-900 block">📥 Drop-Off</span>
                            <span class="text-[10px] text-blue-700">Antar kontainer ke yard</span>
                        </div>
                    </label>
                    <label class="flex items-center p-2.5 border border-amber-200 rounded-xl bg-amber-50/50 cursor-pointer hover:bg-amber-50 transition">
                        <input type="radio" name="job_type" value="pick_up" onchange="toggleJobType(this.value)" class="text-amber-600 focus:ring-amber-500 mr-2">
                        <div>
                            <span class="text-xs font-bold text-amber-900 block">📤 Pick-Up</span>
                            <span class="text-[10px] text-amber-700">Ambil kontainer dari yard</span>
                        </div>
                    </label>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Plat Nomor Truk</label>
                    <input type="text" name="license_plate" required placeholder="mis: B 9182 TE" class="w-full border border-gray-200 p-2 rounded-lg text-xs font-mono font-bold focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Nama Pengemudi</label>
                    <input type="text" name="driver_name" required placeholder="mis: Soleh Marzuki" class="w-full border border-gray-200 p-2 rounded-lg text-xs focus:ring-2 focus:ring-indigo-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 mb-1">Perusahaan Ekspedisi / Transporter</label>
                <input type="text" name="company" required placeholder="mis: PT Trans Logistik Prima" class="w-full border border-gray-200 p-2 rounded-lg text-xs focus:ring-2 focus:ring-indigo-500">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label id="lblContainer" class="block text-xs font-bold text-gray-700 mb-1">Nomor Kontainer</label>
                    <input type="text" name="container_number" id="inpContainer" placeholder="mis: MSKU7829104" class="w-full border border-gray-200 p-2 rounded-lg text-xs font-mono uppercase focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">No. DO / SPPB Bea Cukai</label>
                    <input type="text" name="do_number" placeholder="mis: DO-2026-09-001" class="w-full border border-gray-200 p-2 rounded-lg text-xs font-mono focus:ring-2 focus:ring-indigo-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 mb-1">Lajur Gate-In Tujuan (6 Gate-In)</label>
                <select name="gate_lane" class="w-full border border-gray-200 p-2 rounded-lg text-xs font-mono font-bold bg-white focus:ring-2 focus:ring-indigo-500">
                    <option value="">Otomatis (Distribusi 6 Gate-In)</option>
                    <?php foreach ($inbound_lanes_list as $il): ?>
                        <option value="<?= htmlspecialchars($il['code']) ?>"><?= htmlspecialchars($il['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="pt-3 flex justify-end space-x-2 border-t border-gray-100">
                <button type="button" onclick="closeAddTruckModal()" class="px-4 py-2 border border-gray-200 hover:bg-gray-50 rounded-lg text-xs font-bold text-gray-700 transition">Batal</button>
                <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-bold transition shadow-xs">Simpan Registrasi</button>
            </div>
        </form>

        <script>
        function toggleJobType(val) {
            const lbl = document.getElementById('lblContainer');
            const inp = document.getElementById('inpContainer');
            if (val === 'pick_up') {
                lbl.innerHTML = 'Kontainer Tujuan <span class="text-[10px] text-amber-600">(Yang Diambil)</span>';
                inp.placeholder = 'mis: TGHU9021845';
            } else {
                lbl.innerHTML = 'Nomor Kontainer <span class="text-[10px] text-blue-600">(Yang Diantar)</span>';
                inp.placeholder = 'mis: MSKU7829104';
            }
        }
        </script>
    </div>
</div>
