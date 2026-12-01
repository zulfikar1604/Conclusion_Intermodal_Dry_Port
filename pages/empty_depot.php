<?php
/**
 * =============================================================================
 * FILE: pages/empty_depot.php
 * MODUL UTAMA: MANAJEMEN KONTAINER KOSONG (EMPTY CONTAINER MANAGEMENT)
 * Mencakup Alur 3.3 (Empty Return), 3.4 (Empty Release), & 3.5 (Street Turn & Reposisi)
 * =============================================================================
 */

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';

ensure_integration_schema($pdo);
cidp_ensure_dryport_intermodal_schema($pdo);
cidp_auto_match_street_turns($pdo);

$analytics = cidp_compute_dryport_kpis_and_alerts($pdo);
$kpis      = $analytics['kpis'];
$stockRows = $analytics['stock_by_line'];

$active_tab = $_GET['tab'] ?? 'stock';
if (!in_array($active_tab, ['stock', 'inspection', 'release', 'street_turn', 'reposition'], true)) {
    $active_tab = 'stock';
}

$empty_containers = $pdo->query("SELECT * FROM containers WHERE load_status = 'EMPTY' ORDER BY FIELD(status,'in_yard','in_transit','expected','on_rail','gate_out'), id DESC")->fetchAll(PDO::FETCH_ASSOC);
$repair_orders    = $pdo->query("SELECT * FROM repair_orders ORDER BY (status <> 'COMPLETED_AVAILABLE') DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$empty_eirs       = $pdo->query("SELECT * FROM gate_eir WHERE load_status = 'EMPTY' ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
$release_orders   = $pdo->query("SELECT * FROM release_orders ORDER BY (status = 'OPEN') DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$street_turns     = $pdo->query("SELECT * FROM street_turns ORDER BY FIELD(status,'CANDIDATE','APPROVED_RESERVED','DISPATCHED_TO_SHIPPER','REJECTED'), id DESC")->fetchAll(PDO::FETCH_ASSOC);
$repo_orders      = $pdo->query("SELECT * FROM reposition_orders ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$return_insts     = $pdo->query("SELECT * FROM return_instructions ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);

// Hitung distribusi State Machine Kontainer Kosong (Section 5)
$sm = [
    'EMPTY_GATE_IN'       => 0,
    'INSPECTION'          => 0,
    'CLEAN_REPAIR'        => 0,
    'AVAILABLE'           => 0,
    'RESERVED'            => 0,
    'EMPTY_GATE_OUT'      => 0,
    'REPOSITION_OUTBOUND' => 0,
];
foreach ($empty_containers as $ec) {
    $ls = $ec['lifecycle_state'] ?? '';
    if ($ls === 'EMPTY_GATE_IN') $sm['EMPTY_GATE_IN']++;
    elseif ($ls === 'INSPECTION') $sm['INSPECTION']++;
    elseif (in_array($ls, ['CLEANING','REPAIR','DAMAGED_HOLD'], true)) $sm['CLEAN_REPAIR']++;
    elseif ($ls === 'AVAILABLE') $sm['AVAILABLE']++;
    elseif ($ls === 'RESERVED') $sm['RESERVED']++;
    elseif ($ls === 'EMPTY_GATE_OUT') $sm['EMPTY_GATE_OUT']++;
    elseif ($ls === 'REPOSITION_OUTBOUND') $sm['REPOSITION_OUTBOUND']++;
}

$open_repairs_cnt = count(array_filter($repair_orders, fn($r) => $r['status'] !== 'COMPLETED_AVAILABLE'));
$cand_st_cnt      = count(array_filter($street_turns, fn($s) => $s['status'] === 'CANDIDATE'));
$open_ro_cnt      = count(array_filter($release_orders, fn($r) => $r['status'] === 'OPEN'));
?>

<div class="space-y-4">

    <!-- HEADER MODUL UTAMA EMPTY CONTAINER MANAGEMENT -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-emerald-700 text-white flex items-center justify-center text-lg shrink-0 shadow-xs">
                <i class="fa-solid fa-box-open"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-base sm:text-lg font-extrabold text-slate-900">Manajemen Kontainer Kosong (Empty Depot, Street Turn &amp; Reposisi)</h1>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-50 text-emerald-800 border border-emerald-200">MODUL INTI DRY PORT</span>
                </div>
                <p class="text-[11px] text-slate-500">Siklus penuh kontainer kosong: Instruksi Return &rarr; Inspeksi EIR &amp; Repair &rarr; Stok per Pelayaran (Min/Max) &rarr; Alokasi FIFO Release Order &rarr; Street Turn &amp; Reposisi.</p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="dashboard.php?page=gate" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold transition flex items-center gap-1.5">
                <i class="fa-solid fa-archway text-[#0170b9]"></i>
                <span>Gate-In / Out Empty</span>
            </a>
            <a href="dashboard.php?page=yard" class="px-3 py-1.5 rounded-xl bg-[#004b87] hover:bg-[#0170b9] text-white text-xs font-bold transition flex items-center gap-1.5">
                <i class="fa-solid fa-layer-group text-amber-300"></i>
                <span>Lihat Blok EMPTY di Yard</span>
            </a>
        </div>
    </div>

    <!-- STATE MACHINE KONTAINER KOSONG (SECTION 5) -->
    <div class="bg-white rounded-2xl p-3.5 border border-slate-200 shadow-2xs">
        <div class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500 mb-2 flex items-center justify-between">
            <span><i class="fa-solid fa-diagram-project text-emerald-600 mr-1"></i>State Machine Kontainer Kosong (Real-Time)</span>
            <span class="font-mono text-slate-700">Total Tercatat: <?= count($empty_containers) ?> Kontainer</span>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2 text-xs">
            <?php
            $smCards = [
                ['lbl' => '1. Empty Gate-In',    'cnt' => $sm['EMPTY_GATE_IN'],       'cls' => 'bg-sky-50 border-sky-200 text-sky-900'],
                ['lbl' => '2. Inspection EIR',   'cnt' => $sm['INSPECTION'],          'cls' => 'bg-indigo-50 border-indigo-200 text-indigo-900'],
                ['lbl' => '3. Cleaning / Repair','cnt' => $sm['CLEAN_REPAIR'],        'cls' => 'bg-amber-50 border-amber-200 text-amber-900'],
                ['lbl' => '4. Available (Siap)', 'cnt' => $sm['AVAILABLE'],           'cls' => 'bg-emerald-50 border-emerald-300 text-emerald-900'],
                ['lbl' => '5. Reserved Booking', 'cnt' => $sm['RESERVED'],            'cls' => 'bg-blue-50 border-blue-200 text-[#004b87]'],
                ['lbl' => '6. Empty Gate-Out',   'cnt' => $sm['EMPTY_GATE_OUT'],      'cls' => 'bg-slate-50 border-slate-200 text-slate-800'],
                ['lbl' => '7. Reposisi Port',    'cnt' => $sm['REPOSITION_OUTBOUND'], 'cls' => 'bg-purple-50 border-purple-200 text-purple-900'],
            ];
            foreach ($smCards as $sc): ?>
                <div class="p-2.5 rounded-xl border <?= $sc['cls'] ?> flex items-center justify-between">
                    <span class="text-[10.5px] font-bold leading-tight"><?= $sc['lbl'] ?></span>
                    <span class="text-lg font-black font-mono"><?= (int)$sc['cnt'] ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- KPI KHUSUS EMPTY CONTAINER (SECTION 10) -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-2.5">
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs">
            <div class="text-[10px] font-bold uppercase text-slate-400">Empty Dwell Time</div>
            <div class="text-lg font-black text-slate-900 mt-0.5"><?= number_format($kpis['empty_dwell_days'], 1) ?> Hari</div>
            <div class="text-[10px] text-emerald-700 font-semibold">Target perputaran &le; 4 hari</div>
        </div>
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs">
            <div class="text-[10px] font-bold uppercase text-slate-400">Street Turn Rate</div>
            <div class="text-lg font-black text-emerald-700 mt-0.5"><?= number_format($kpis['street_turn_rate_pct'], 1) ?>%</div>
            <div class="text-[10px] text-slate-500 font-semibold">Hemat Rp <?= number_format($kpis['street_turn_saved_idr'] / 1000000, 2, ',', '.') ?> Jt</div>
        </div>
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs">
            <div class="text-[10px] font-bold uppercase text-slate-400">Empty Trip Ratio</div>
            <div class="text-lg font-black text-[#004b87] mt-0.5"><?= number_format($kpis['empty_trip_ratio_pct'], 1) ?>%</div>
            <div class="text-[10px] text-slate-500 font-semibold">Ditekan lewat Street Turn</div>
        </div>
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs">
            <div class="text-[10px] font-bold uppercase text-slate-400">Damage Rate &amp; Waktu Repair</div>
            <div class="text-lg font-black text-amber-700 mt-0.5"><?= number_format($kpis['damage_rate_pct'], 1) ?>% <span class="text-xs font-bold text-slate-500">(<?= number_format($kpis['avg_repair_hours'], 1) ?> jam)</span></div>
            <div class="text-[10px] text-slate-500 font-semibold">Sesuai inspeksi EIR masuk</div>
        </div>
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs col-span-2 lg:col-span-1">
            <div class="text-[10px] font-bold uppercase text-slate-400">Rasio Impor vs Ekspor</div>
            <div class="text-lg font-black text-indigo-700 mt-0.5"><?= htmlspecialchars($kpis['import_export_ratio']) ?></div>
            <div class="text-[10px] text-slate-500 font-semibold">Indikator kebutuhan reposisi</div>
        </div>
    </div>

    <!-- 5 TAB OPERASIONAL KONTAINER KOSONG -->
    <div class="bg-white rounded-xl p-1.5 border border-slate-200 shadow-2xs flex flex-wrap gap-1.5">
        <button type="button" onclick="switchEmptyTab('stock')" id="empBtn_stock" class="emp-tab-btn px-3 py-2 rounded-lg text-xs font-extrabold transition cursor-pointer flex items-center gap-1.5 <?= $active_tab === 'stock' ? 'bg-[#004b87] text-white' : 'text-slate-700 hover:bg-slate-100' ?>">
            <i class="fa-solid fa-boxes-stacked"></i>
            <span>1. Stok per Pelayaran &amp; Kuota Min/Max</span>
        </button>
        <button type="button" onclick="switchEmptyTab('inspection')" id="empBtn_inspection" class="emp-tab-btn px-3 py-2 rounded-lg text-xs font-extrabold transition cursor-pointer flex items-center gap-1.5 <?= $active_tab === 'inspection' ? 'bg-[#004b87] text-white' : 'text-slate-700 hover:bg-slate-100' ?>">
            <i class="fa-solid fa-screwdriver-wrench"></i>
            <span>2. Inspeksi EIR, Cleaning &amp; Repair</span>
            <?php if ($open_repairs_cnt > 0): ?><span class="px-1.5 py-0.2 rounded-full bg-amber-400 text-slate-950 text-[10px] font-black"><?= $open_repairs_cnt ?></span><?php endif; ?>
        </button>
        <button type="button" onclick="switchEmptyTab('release')" id="empBtn_release" class="emp-tab-btn px-3 py-2 rounded-lg text-xs font-extrabold transition cursor-pointer flex items-center gap-1.5 <?= $active_tab === 'release' ? 'bg-[#004b87] text-white' : 'text-slate-700 hover:bg-slate-100' ?>">
            <i class="fa-solid fa-truck-ramp-box"></i>
            <span>3. Empty Release Order (FIFO Ekspor)</span>
            <?php if ($open_ro_cnt > 0): ?><span class="px-1.5 py-0.2 rounded-full bg-sky-300 text-slate-950 text-[10px] font-black"><?= $open_ro_cnt ?></span><?php endif; ?>
        </button>
        <button type="button" onclick="switchEmptyTab('street_turn')" id="empBtn_street_turn" class="emp-tab-btn px-3 py-2 rounded-lg text-xs font-extrabold transition cursor-pointer flex items-center gap-1.5 <?= $active_tab === 'street_turn' ? 'bg-[#004b87] text-white' : 'text-slate-700 hover:bg-slate-100' ?>">
            <i class="fa-solid fa-arrows-spin"></i>
            <span>4. Street Turn Matching</span>
            <?php if ($cand_st_cnt > 0): ?><span class="px-1.5 py-0.2 rounded-full bg-emerald-400 text-slate-950 text-[10px] font-black"><?= $cand_st_cnt ?></span><?php endif; ?>
        </button>
        <button type="button" onclick="switchEmptyTab('reposition')" id="empBtn_reposition" class="emp-tab-btn px-3 py-2 rounded-lg text-xs font-extrabold transition cursor-pointer flex items-center gap-1.5 <?= $active_tab === 'reposition' ? 'bg-[#004b87] text-white' : 'text-slate-700 hover:bg-slate-100' ?>">
            <i class="fa-solid fa-train-tram"></i>
            <span>5. Reposisi Stok (Pelabuhan / Depo)</span>
        </button>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 1: STOK PER SHIPPING LINE, UKURAN/TIPE & INSTRUKSI RETURN       -->
    <!-- =================================================================== -->
    <div id="empPane_stock" class="emp-pane <?= $active_tab === 'stock' ? '' : 'hidden' ?> space-y-4">
        <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
            <!-- Tabel Kuota Min/Max per Shipping Line -->
            <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-2.5">
                <div class="flex items-center justify-between">
                    <h3 class="text-sm font-extrabold text-slate-900">Stok Empty per Shipping Line &amp; Batas Min/Max</h3>
                    <span class="text-[10.5px] text-slate-500">Dipisah per Pelayaran &amp; Ukuran</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs border-collapse" data-cidp-grid="1" data-grid-limit="6">
                        <thead>
                            <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                                <th class="py-2 px-2.5">Shipping Line</th>
                                <th class="py-2 px-2.5">Tipe</th>
                                <th class="py-2 px-2.5 text-center">Available</th>
                                <th class="py-2 px-2.5 text-center">Reserved</th>
                                <th class="py-2 px-2.5 text-center">Repair</th>
                                <th class="py-2 px-2.5 text-center">Min / Max</th>
                                <th class="py-2 px-2.5">Status Kuota</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($stockRows as $sr):
                                if ($sr['size_group'] === 'REEFER' && $sr['total'] === 0) continue;
                                $qBadge = $sr['quota_status'] === 'BELOW_MIN'
                                    ? ['bg-amber-100 text-amber-900', 'DI BAWAH MIN']
                                    : ($sr['quota_status'] === 'ABOVE_MAX' ? ['bg-purple-100 text-purple-900', 'SURPLUS > MAX'] : ['bg-emerald-50 text-emerald-800', 'IDEAL']);
                            ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-1.5 px-2.5 font-bold text-slate-900"><?= htmlspecialchars($sr['shipping_line']) ?></td>
                                <td class="py-1.5 px-2.5 font-mono text-[11px]"><?= htmlspecialchars($sr['size_group']) ?></td>
                                <td class="py-1.5 px-2.5 text-center font-mono font-black text-emerald-700"><?= $sr['available'] ?></td>
                                <td class="py-1.5 px-2.5 text-center font-mono font-bold text-blue-700"><?= $sr['reserved'] ?></td>
                                <td class="py-1.5 px-2.5 text-center font-mono font-bold text-amber-700"><?= $sr['repair'] ?></td>
                                <td class="py-1.5 px-2.5 text-center font-mono text-slate-500"><?= $sr['min_stock'] ?> / <?= $sr['max_stock'] ?></td>
                                <td class="py-1.5 px-2.5">
                                    <span class="px-2 py-0.5 rounded text-[9.5px] font-extrabold <?= $qBadge[0] ?>"><?= $qBadge[1] ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Daftar Fisik Kontainer Kosong di Blok EMPTY -->
            <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-2.5">
                <div class="flex items-center justify-between">
                    <h3 class="text-sm font-extrabold text-slate-900">Daftar Kontainer Kosong &amp; Lokasi Stacking</h3>
                    <span class="text-[10.5px] font-mono text-[#004b87] font-bold">Blok EMPTY</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs border-collapse" data-cidp-grid="1" data-grid-limit="6">
                        <thead>
                            <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                                <th class="py-2 px-2.5">Kontainer</th>
                                <th class="py-2 px-2.5">Pelayaran &amp; Tipe</th>
                                <th class="py-2 px-2.5">Slot Blok EMPTY</th>
                                <th class="py-2 px-2.5">Klasifikasi EIR</th>
                                <th class="py-2 px-2.5">Lifecycle State</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($empty_containers)): ?>
                                <tr><td colspan="5" class="py-4 text-center text-slate-400">Belum ada kontainer kosong.</td></tr>
                            <?php else: foreach ($empty_containers as $ec): ?>
                                <tr class="hover:bg-slate-50">
                                    <td class="py-2 px-2.5 font-mono font-black text-slate-900"><?= htmlspecialchars($ec['container_number']) ?></td>
                                    <td class="py-2 px-2.5">
                                        <div class="font-bold text-slate-800"><?= htmlspecialchars($ec['shipping_line'] ?: '-') ?></div>
                                        <div class="text-[10px] text-slate-500"><?= htmlspecialchars($ec['size_type'] ?: '40FT HC') ?></div>
                                    </td>
                                    <td class="py-2 px-2.5 font-mono font-bold text-[#004b87]">
                                        <?= $ec['bay'] ? sprintf('%s-B%02d-R%02d-T%02d', $ec['block'], (int)$ec['bay'], (int)$ec['row'], (int)$ec['tier']) : htmlspecialchars($ec['block'] ?: 'OUTSIDE') ?>
                                    </td>
                                    <td class="py-2 px-2.5 text-[10.5px] font-bold"><?= htmlspecialchars($ec['empty_grade']) ?></td>
                                    <td class="py-2 px-2.5">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold <?= $ec['lifecycle_state'] === 'AVAILABLE' ? 'bg-emerald-100 text-emerald-800' : ($ec['lifecycle_state'] === 'RESERVED' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-900') ?>">
                                            <?= htmlspecialchars($ec['lifecycle_state']) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 2: INSPEKSI EIR DIGITAL, CLEANING & REPAIR WORKSHOP             -->
    <!-- =================================================================== -->
    <div id="empPane_inspection" class="emp-pane <?= $active_tab === 'inspection' ? '' : 'hidden' ?> space-y-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900">Order Pencucian &amp; Perbaikan Kontainer Kosong (Workshop EOR)</h3>
                    <p class="text-[11px] text-slate-500">Biaya kerusakan otomatis dibebankan ke pihak penanggung jawab yang tercatat pada <strong>EIR Digital</strong> (Consignee / Trucking / Shipping Line).</p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse" data-cidp-grid="1" data-grid-limit="8">
                    <thead>
                        <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                            <th class="py-2 px-2.5">No. Order &amp; EIR</th>
                            <th class="py-2 px-2.5">Kontainer &amp; Pelayaran</th>
                            <th class="py-2 px-2.5">Jenis Layanan &amp; Temuan</th>
                            <th class="py-2 px-2.5">Biaya &amp; Penanggung (EIR)</th>
                            <th class="py-2 px-2.5">Status</th>
                            <th class="py-2 px-2.5 text-right">Tindakan Workshop</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($repair_orders)): ?>
                            <tr><td colspan="6" class="py-4 text-center text-slate-400">Tidak ada kontainer kosong yang sedang membutuhkan pencucian atau perbaikan.</td></tr>
                        <?php else: foreach ($repair_orders as $rp): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-2 px-2.5 font-mono">
                                    <div class="font-bold text-[#004b87]"><?= htmlspecialchars($rp['order_no']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($rp['eir_number'] ?: '-') ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($rp['container_number']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($rp['shipping_line']) ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 text-[10px] font-bold"><?= htmlspecialchars($rp['service_type']) ?></span>
                                    <div class="text-[11px] text-slate-700 mt-0.5"><?= htmlspecialchars($rp['damage_description']) ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="font-mono font-bold text-rose-700">Rp <?= number_format((float)$rp['estimated_cost'], 0, ',', '.') ?></div>
                                    <span class="text-[10px] font-extrabold text-slate-600">Beban: <?= htmlspecialchars($rp['liable_party']) ?></span>
                                </td>
                                <td class="py-2 px-2.5">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $rp['status'] === 'COMPLETED_AVAILABLE' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' ?>">
                                        <?= htmlspecialchars($rp['status']) ?>
                                    </span>
                                </td>
                                <td class="py-2 px-2.5 text-right">
                                    <?php if ($rp['status'] !== 'COMPLETED_AVAILABLE'): ?>
                                        <button type="button" onclick="finishEmptyRepair(<?= (int)$rp['id'] ?>, '<?= htmlspecialchars($rp['container_number'], ENT_QUOTES) ?>', this)" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] cursor-pointer">
                                            Selesai Repair &rarr; AVAILABLE
                                        </button>
                                    <?php else: ?>
                                        <span class="text-[11px] font-bold text-emerald-700"><i class="fa-solid fa-check-circle mr-1"></i>Siap Pakai</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 3: EMPTY RELEASE ORDER & ALOKASI FIFO UNTUK EKSPOR (ALUR 3.4)   -->
    <!-- =================================================================== -->
    <div id="empPane_release" class="emp-pane <?= $active_tab === 'release' ? '' : 'hidden' ?> space-y-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900">Daftar Release Order (Alokasi Kontainer Kosong untuk Booking Ekspor)</h3>
                    <p class="text-[11px] text-slate-500">Sistem mencari stok <code>AVAILABLE</code> yang cocok (Pelayaran + Ukuran/Tipe) dengan prioritas <strong>FIFO</strong> lalu mengubah statusnya menjadi <code>RESERVED</code>.</p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead>
                        <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                            <th class="py-2 px-2.5">No. Release Order &amp; Booking</th>
                            <th class="py-2 px-2.5">Shipping Line &amp; Shipper</th>
                            <th class="py-2 px-2.5">Ukuran &amp; Kuota</th>
                            <th class="py-2 px-2.5">Kontainer Terikat (RESERVED)</th>
                            <th class="py-2 px-2.5">Batas Pickup</th>
                            <th class="py-2 px-2.5">Status</th>
                            <th class="py-2 px-2.5 text-right">Alokasi Sistem</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($release_orders as $ro): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-2 px-2.5 font-mono">
                                    <div class="font-bold text-[#004b87]"><?= htmlspecialchars($ro['ro_number']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($ro['booking_number']) ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="font-bold text-slate-900"><?= htmlspecialchars($ro['shipping_line']) ?></div>
                                    <div class="text-[10.5px] text-slate-500"><?= htmlspecialchars($ro['shipper']) ?></div>
                                </td>
                                <td class="py-2 px-2.5 font-mono">
                                    <span class="font-bold"><?= htmlspecialchars($ro['size_type']) ?></span>
                                    <div class="text-[10px] text-slate-500"><?= (int)$ro['qty_allocated'] ?> / <?= (int)$ro['qty_requested'] ?> dialokasikan (<?= htmlspecialchars($ro['allocation_strategy']) ?>)</div>
                                </td>
                                <td class="py-2 px-2.5 font-mono font-bold text-emerald-700"><?= htmlspecialchars($ro['allocated_containers_csv'] ?: '-') ?></td>
                                <td class="py-2 px-2.5 font-mono text-[11px]"><?= htmlspecialchars($ro['pickup_deadline']) ?></td>
                                <td class="py-2 px-2.5">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $ro['status'] === 'ALLOCATED' || $ro['status'] === 'PICKED_UP' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' ?>">
                                        <?= htmlspecialchars($ro['status']) ?>
                                    </span>
                                </td>
                                <td class="py-2 px-2.5 text-right">
                                    <?php if ((int)$ro['qty_allocated'] < (int)$ro['qty_requested']): ?>
                                        <button type="button" onclick="allocateReleaseFifo(<?= (int)$ro['id'] ?>, this)" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-[11px] cursor-pointer">
                                            Alokasi FIFO &rarr; RESERVED
                                        </button>
                                    <?php else: ?>
                                        <a href="dashboard.php?page=gate" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold text-[10.5px]">
                                            Siap Empty Gate-Out &rarr;
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 4: STREET TURN MATCHING & PERSETUJUAN SHIPPING LINE (ALUR 3.5)  -->
    <!-- =================================================================== -->
    <div id="empPane_street_turn" class="emp-pane <?= $active_tab === 'street_turn' ? '' : 'hidden' ?> space-y-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div>
                    <h3 class="text-sm font-extrabold text-slate-900">Pencocokan Otomatis Street Turn (Eks-Impor Langsung Dipakai Ekspor)</h3>
                    <p class="text-[11px] text-slate-500">Syarat wajib: (1) Persetujuan Shipping Line, (2) Kondisi lolos inspeksi EIR (<code>CLEAN_AVAILABLE</code>), (3) Ukuran/tipe cocok, &amp; (4) Jarak masuk akal. Menghemat 1 perjalanan kosong ke pelabuhan!</p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead>
                        <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                            <th class="py-2 px-2.5">Kode Street Turn</th>
                            <th class="py-2 px-2.5">Kontainer &amp; Pelayaran</th>
                            <th class="py-2 px-2.5">Asal Impor &rarr; Tujuan Booking Ekspor</th>
                            <th class="py-2 px-2.5">4 Syarat Kelayakan</th>
                            <th class="py-2 px-2.5">Penghematan</th>
                            <th class="py-2 px-2.5 text-right">Persetujuan Pelayaran</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($street_turns)): ?>
                            <tr><td colspan="6" class="py-4 text-center text-slate-400">Belum ada pasangan Street Turn yang cocok saat ini.</td></tr>
                        <?php else: foreach ($street_turns as $st): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-2 px-2.5 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($st['st_number']) ?></td>
                                <td class="py-2 px-2.5">
                                    <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($st['container_number']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($st['shipping_line'] . ' • ' . $st['size_type']) ?></div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="text-[11px] text-slate-700">Eks: <strong><?= htmlspecialchars($st['from_consignee']) ?></strong></div>
                                    <div class="text-[11px] text-emerald-800 font-bold">&rarr; Ke: <?= htmlspecialchars($st['to_shipper']) ?> (<?= htmlspecialchars($st['to_export_booking']) ?>)</div>
                                </td>
                                <td class="py-2 px-2.5">
                                    <div class="flex flex-wrap gap-1 text-[9.5px] font-bold">
                                        <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-800">EIR Lolos</span>
                                        <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-800">Tipe Cocok</span>
                                        <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-800"><?= (float)$st['distance_km'] ?> km</span>
                                        <span class="px-1.5 py-0.5 rounded <?= $st['line_approval'] === 'APPROVED' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' ?>">Line: <?= htmlspecialchars($st['line_approval']) ?></span>
                                    </div>
                                </td>
                                <td class="py-2 px-2.5 font-mono font-bold text-emerald-700">Rp <?= number_format((float)$st['saved_cost_idr'], 0, ',', '.') ?></td>
                                <td class="py-2 px-2.5 text-right">
                                    <?php if ($st['status'] === 'CANDIDATE'): ?>
                                        <button type="button" onclick="approveStreetTurn(<?= (int)$st['id'] ?>, this)" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] cursor-pointer">
                                            Setujui Street Turn
                                        </button>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-extrabold"><?= htmlspecialchars($st['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 5: REPOSISI STOK EMPTY KE/DARI PELABUHAN ATAU DEPO (ALUR 3.5)   -->
    <!-- =================================================================== -->
    <div id="empPane_reposition" class="emp-pane <?= $active_tab === 'reposition' ? '' : 'hidden' ?> space-y-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div>
                <h3 class="text-sm font-extrabold text-slate-900">Order Reposisi Kontainer Kosong (Penyeimbangan Surplus &gt; Max / Defisit &lt; Min)</h3>
                <p class="text-[11px] text-slate-500">Jika stok melebihi maksimum, kirim empty ke pelabuhan/depo lewat kereta atau truk; jika kurang dari minimum, ajukan permintaan pasokan ke Shipping Line.</p>
            </div>

            <form onsubmit="submitRepositionOrder(event)" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
                <div>
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Arah Reposisi</label>
                    <select id="repoDir" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-bold">
                        <option value="SURPLUS_OUT_TO_PORT">Kirim Surplus Empty ke Pelabuhan (&gt;Max)</option>
                        <option value="DEFICIT_IN_FROM_PORT">Minta Pasokan Empty dari Pelabuhan (&lt;Min)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Shipping Line</label>
                    <select id="repoLine" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                        <?php foreach (array_keys(cidp_shipping_lines_catalog()) as $sln): ?>
                            <option value="<?= htmlspecialchars($sln) ?>"><?= htmlspecialchars($sln) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Moda Angkut</label>
                    <select id="repoMode" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                        <option value="RAIL">Kereta Intermodal (Siding KA)</option>
                        <option value="TRUCK">Truk Trailler</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Jumlah &amp; Ukuran</label>
                    <div class="grid grid-cols-2 gap-1.5">
                        <input type="number" id="repoQty" min="1" max="20" value="2" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono">
                        <select id="repoSize" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
                            <option value="40FT HIGH CUBE">40' HC</option>
                            <option value="20FT STANDARD">20' GP</option>
                        </select>
                    </div>
                </div>
                <div class="flex items-end">
                    <button type="submit" class="w-full px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold cursor-pointer">
                        Buat Order Reposisi
                    </button>
                </div>
            </form>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead>
                        <tr class="bg-slate-50 text-slate-600 border-y border-slate-200 text-[10px] uppercase">
                            <th class="py-2 px-2.5">No. Reposisi</th>
                            <th class="py-2 px-2.5">Arah &amp; Rute</th>
                            <th class="py-2 px-2.5">Pelayaran &amp; Moda</th>
                            <th class="py-2 px-2.5">Jumlah / Kontainer</th>
                            <th class="py-2 px-2.5">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($repo_orders)): ?>
                            <tr><td colspan="5" class="py-4 text-center text-slate-400">Belum ada order reposisi aktif.</td></tr>
                        <?php else: foreach ($repo_orders as $rp): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-2 px-2.5 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($rp['repo_number']) ?></td>
                                <td class="py-2 px-2.5">
                                    <div class="font-bold text-slate-900"><?= htmlspecialchars($rp['origin']) ?> &rarr; <?= htmlspecialchars($rp['destination']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($rp['reason'] ?: $rp['direction']) ?></div>
                                </td>
                                <td class="py-2 px-2.5 font-semibold"><?= htmlspecialchars($rp['shipping_line']) ?> (<?= htmlspecialchars($rp['transport_mode']) ?>)</td>
                                <td class="py-2 px-2.5 font-mono"><?= (int)$rp['qty_containers'] ?>x <?= htmlspecialchars($rp['size_type']) ?> <?= $rp['containers_csv'] ? '(' . htmlspecialchars($rp['containers_csv']) . ')' : '' ?></td>
                                <td class="py-2 px-2.5"><span class="px-2 py-0.5 rounded-full bg-purple-100 text-purple-900 text-[10px] font-bold"><?= htmlspecialchars($rp['status']) ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<script>
window.switchEmptyTab = function(tab) {
    document.querySelectorAll('.emp-pane').forEach(p => p.classList.add('hidden'));
    document.getElementById('empPane_' + tab)?.classList.remove('hidden');
    document.querySelectorAll('.emp-tab-btn').forEach(b => {
        b.classList.remove('bg-[#004b87]', 'text-white');
        b.classList.add('text-slate-700', 'hover:bg-slate-100');
    });
    const act = document.getElementById('empBtn_' + tab);
    if (act) {
        act.classList.remove('text-slate-700', 'hover:bg-slate-100');
        act.classList.add('bg-[#004b87]', 'text-white');
    }
};

window.finishEmptyRepair = function(repId, ctr, btn) {
    return window.cidpTriggerAction({
        title: 'Konfirmasi Selesai Pencucian / Perbaikan Empty',
        target: ctr,
        message: 'Nyatakan kontainer kosong ' + ctr + ' lolos inspeksi pasca-perbaikan dan ubah statusnya menjadi AVAILABLE tanpa me-refresh halaman?',
        confirmText: 'Ya, Jadikan Available',
        cancelText: 'Tidak',
        btn: btn,
        payload: { action: 'complete_repair_cleaning', repair_id: repId, container_number: ctr }
    });
};

window.allocateReleaseFifo = function(roId, btn) {
    return window.cidpTriggerAction({
        title: 'Picu Alokasi Otomatis Stok Empty (FIFO)',
        target: 'Release Order #' + roId,
        message: 'Alokasikan kontainer kosong berstatus AVAILABLE tertua (FIFO) ke Release Order ini menjadi RESERVED tanpa me-refresh halaman?',
        confirmText: 'Ya, Alokasi FIFO',
        cancelText: 'Tidak',
        btn: btn,
        payload: { action: 'allocate_empty_release', ro_id: roId }
    });
};

window.approveStreetTurn = function(stId, btn) {
    return window.cidpTriggerAction({
        title: 'Picu Persetujuan Street Turn Shipping Line',
        target: 'Street Turn #' + stId,
        message: 'Setujui penggunaan langsung kontainer kosong eks-impor ini untuk Booking Ekspor (Street Turn) tanpa me-refresh halaman?',
        confirmText: 'Ya, Setujui Street Turn',
        cancelText: 'Tidak',
        btn: btn,
        payload: { action: 'approve_street_turn', st_id: stId }
    });
};

window.submitRepositionOrder = function(ev) {
    ev.preventDefault();
    const line = document.getElementById('repoLine').value;
    const dir  = document.getElementById('repoDir').value;
    const qty  = document.getElementById('repoQty').value;
    return window.cidpTriggerAction({
        title: 'Picu Order Reposisi Kontainer Kosong',
        target: line + ' (' + qty + ' Box)',
        message: 'Proses order reposisi (' + dir + ') untuk ' + line + ' tanpa me-refresh halaman?',
        confirmText: 'Ya, Proses Reposisi',
        cancelText: 'Tidak',
        btn: ev.submitter,
        payload: {
            action: 'create_reposition_order',
            direction: dir,
            shipping_line: line,
            transport_mode: document.getElementById('repoMode').value,
            qty_containers: qty,
            size_type: document.getElementById('repoSize').value
        }
    });
};
</script>
