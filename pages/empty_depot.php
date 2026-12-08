<?php
/**
 * =============================================================================
 * FILE: pages/empty_depot.php
 * MODUL UTAMA: DEPO KONTAINER KOSONG (BLOK EMPTY — RINGKAS & TERINTEGRASI)
 * =============================================================================
 */

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';

ensure_integration_schema($pdo);
cidp_ensure_dryport_intermodal_schema($pdo);
cidp_auto_match_street_turns($pdo);
if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
    cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
}

$analytics = cidp_compute_dryport_kpis_and_alerts($pdo);
$kpis      = $analytics['kpis'];
$stockRows = $analytics['stock_by_line'];

$empty_containers = $pdo->query("SELECT * FROM containers WHERE load_status = 'EMPTY' ORDER BY FIELD(status,'in_yard','in_transit','expected','on_rail','gate_out'), FIELD(lifecycle_state,'CLEANING','REPAIR','DAMAGED_HOLD','AVAILABLE','RESERVED','EMPTY_GATE_IN','EXPECTED','EMPTY_GATE_OUT','REPOSITION_OUTBOUND'), id DESC")->fetchAll(PDO::FETCH_ASSOC);
$repair_orders    = $pdo->query("SELECT * FROM repair_orders ORDER BY (status <> 'COMPLETED_AVAILABLE') DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$release_orders   = $pdo->query("SELECT * FROM release_orders ORDER BY (status = 'OPEN') DESC, id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
$street_turns     = $pdo->query("SELECT * FROM street_turns ORDER BY FIELD(status,'CANDIDATE','APPROVED_RESERVED','DISPATCHED_TO_SHIPPER','REJECTED'), id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
$repo_orders      = $pdo->query("SELECT * FROM reposition_orders ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

// Peta order cuci/repair terbuka per nomor kontainer
$open_repair_by_ctr = [];
foreach ($repair_orders as $rp) {
    $cnKey = strtoupper(trim((string)($rp['container_number'] ?? '')));
    if (($rp['status'] ?? '') !== 'COMPLETED_AVAILABLE' && $cnKey !== '' && !isset($open_repair_by_ctr[$cnKey])) {
        $open_repair_by_ctr[$cnKey] = $rp;
    }
}

// Hitung kategori filter agar jumlah Semua = penjumlahan tepat seluruh sub-tab
$emp_counts = ['ALL' => 0, 'AVAILABLE' => 0, 'RESERVED' => 0, 'REPAIR' => 0, 'INBOUND' => 0, 'OUT' => 0];
$classified_empties = [];
foreach ($empty_containers as $ec) {
    $cnKey = strtoupper(trim((string)($ec['container_number'] ?? '')));
    $ls = strtoupper((string)($ec['lifecycle_state'] ?? ''));
    $st = strtolower((string)($ec['status'] ?? 'in_yard'));
    $emp_counts['ALL']++;

    if ($st === 'gate_out' || in_array($ls, ['EMPTY_GATE_OUT', 'REPOSITION_OUTBOUND'], true)) {
        $fKey = 'OUT';
        $emp_counts['OUT']++;
    } elseif (in_array($ls, ['CLEANING', 'REPAIR', 'DAMAGED_HOLD', 'INSPECTION'], true) || isset($open_repair_by_ctr[$cnKey])) {
        $fKey = 'REPAIR';
        $emp_counts['REPAIR']++;
        if ($cnKey !== '' && !isset($open_repair_by_ctr[$cnKey])) {
            $open_repair_by_ctr[$cnKey] = [
                'id'                 => 0,
                'order_no'           => 'EIR-YARD',
                'container_number'   => $cnKey,
                'shipping_line'      => $ec['shipping_line'] ?? '-',
                'service_type'       => $ls === 'CLEANING' ? 'CLEANING' : 'STRUCTURAL_REPAIR',
                'damage_description' => 'Perlu penanganan kebersihan / perbaikan fisik',
                'estimated_cost'     => ($ls === 'CLEANING' ? 300000 : 850000),
                'liable_party'       => 'CONSIGNEE',
                'status'             => 'OPEN',
            ];
        }
    } elseif ($ls === 'RESERVED') {
        $fKey = 'RESERVED';
        $emp_counts['RESERVED']++;
    } elseif ($st === 'in_yard' && $ls === 'AVAILABLE') {
        $fKey = 'AVAILABLE';
        $emp_counts['AVAILABLE']++;
    } else {
        $fKey = 'INBOUND';
        $emp_counts['INBOUND']++;
    }
    $ec['_filter_key'] = $fKey;
    $classified_empties[] = $ec;
}
$empty_containers = $classified_empties;

// Ringkasan stok per Shipping Line
$line_chips = [];
foreach ($stockRows as $sr) {
    $sln = (string)($sr['shipping_line'] ?? '');
    if ($sln === '') continue;
    if (!isset($line_chips[$sln])) {
        $line_chips[$sln] = ['line' => $sln, 'avail' => 0, 'res' => 0, 'rep' => 0, 'min' => 0, 'max' => 0];
    }
    $line_chips[$sln]['avail'] += (int)($sr['available'] ?? 0);
    $line_chips[$sln]['res']   += (int)($sr['reserved'] ?? 0);
    $line_chips[$sln]['rep']   += (int)($sr['repair'] ?? 0);
    $line_chips[$sln]['min']   += (int)($sr['min_stock'] ?? 0);
    $line_chips[$sln]['max']   += (int)($sr['max_stock'] ?? 0);
}

$open_ro_cnt = count(array_filter($release_orders, fn($r) => ($r['status'] ?? '') === 'OPEN'));
$cand_st_cnt = count(array_filter($street_turns, fn($s) => ($s['status'] ?? '') === 'CANDIDATE'));
$url_tab     = trim((string)($_GET['tab'] ?? ''));
?>

<div class="space-y-4 pb-10">

    <!-- HEADER RINGKAS DEPO KONTAINER KOSONG -->
    <div class="bg-white rounded-xl px-4 py-3 border border-slate-200/90 shadow-2xs flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-emerald-700 text-white flex items-center justify-center text-base shrink-0 shadow-xs">
                <i class="fa-solid fa-box-open"></i>
            </div>
            <h1 class="text-sm sm:text-base font-extrabold text-slate-900">Depo Kontainer Kosong (Blok EMPTY)</h1>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 text-xs shrink-0">
            <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold transition flex items-center gap-1.5">
                <i class="fa-solid fa-archway text-[#0170b9]"></i>
                <span>Gate-In / Out</span>
            </a>
            <a href="dashboard.php?page=twin&zone=YARD_BLOCK&block=EMPTY" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-bold transition flex items-center gap-1.5 shadow-2xs">
                <i class="fa-solid fa-cube text-amber-300"></i>
                <span>Lihat 3D Blok EMPTY</span>
            </a>
        </div>
    </div>

    <!-- 4 KARTU RINGKAS STATUS (KLIK UNTUK FILTER TABEL) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
        <button type="button" onclick="setEmptyFilter('ALL')" class="text-left bg-white rounded-xl p-3 border border-slate-200 hover:border-slate-300 shadow-2xs flex items-center justify-between cursor-pointer transition">
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-400">Di Blok EMPTY</div>
                <div class="text-lg font-black text-slate-900 mt-0.5"><?= (int)($kpis['in_yard_empty'] ?? 0) ?> <span class="text-xs font-bold text-slate-500">Box</span></div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-slate-100 text-slate-700 flex items-center justify-center text-sm"><i class="fa-solid fa-cubes"></i></div>
        </button>

        <button type="button" onclick="setEmptyFilter('AVAILABLE')" class="text-left bg-white rounded-xl p-3 border border-emerald-200 hover:border-emerald-300 shadow-2xs flex items-center justify-between cursor-pointer transition">
            <div>
                <div class="text-[10px] font-bold uppercase text-emerald-700">Siap Pakai</div>
                <div class="text-lg font-black text-emerald-700 mt-0.5"><?= $emp_counts['AVAILABLE'] ?> <span class="text-xs font-bold">Box</span></div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-sm"><i class="fa-solid fa-circle-check"></i></div>
        </button>

        <button type="button" onclick="setEmptyFilter('REPAIR')" class="text-left bg-white rounded-xl p-3 border <?= $emp_counts['REPAIR'] > 0 ? 'border-amber-300 bg-amber-50/30 hover:border-amber-400' : 'border-slate-200 hover:border-slate-300' ?> shadow-2xs flex items-center justify-between cursor-pointer transition">
            <div>
                <div class="text-[10px] font-bold uppercase text-amber-700">Perlu Cuci / Repair</div>
                <div class="text-lg font-black text-amber-700 mt-0.5"><?= $emp_counts['REPAIR'] ?> <span class="text-xs font-bold">Box</span></div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-amber-100 text-amber-700 flex items-center justify-center text-sm"><i class="fa-solid fa-screwdriver-wrench"></i></div>
        </button>

        <button type="button" onclick="setEmptyFilter('RESERVED')" class="text-left bg-white rounded-xl p-3 border border-blue-200 hover:border-blue-300 shadow-2xs flex items-center justify-between cursor-pointer transition">
            <div>
                <div class="text-[10px] font-bold uppercase text-[#004b87]">Siap Diambil Ekspor</div>
                <div class="text-lg font-black text-[#004b87] mt-0.5"><?= $emp_counts['RESERVED'] ?> <span class="text-xs font-bold">Box</span></div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-sm"><i class="fa-solid fa-truck-pickup"></i></div>
        </button>
    </div>

    <!-- =================================================================== -->
    <!-- 1. STOK KONTAINER KOSONG                                            -->
    <!-- =================================================================== -->
    <div id="sectionStock" class="bg-white rounded-2xl border border-slate-200 shadow-2xs overflow-hidden">
        <div class="p-4 border-b border-slate-100 space-y-2.5 bg-slate-50/40">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
                <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-boxes-stacked text-emerald-700"></i>
                    <span>1. Stok Kontainer Kosong (<span id="emptyCountBadge"><?= $emp_counts['ALL'] ?></span> Box)</span>
                </h2>

                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    <div class="flex items-center gap-1 bg-white p-1 rounded-xl border border-slate-200 flex-wrap">
                        <button type="button" onclick="setEmptyFilter('ALL')" data-emp-filter="ALL" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-extrabold bg-[#004b87] text-white cursor-pointer">Semua (<?= $emp_counts['ALL'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('AVAILABLE')" data-emp-filter="AVAILABLE" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-emerald-800 hover:bg-emerald-50 cursor-pointer">Siap Pakai (<?= $emp_counts['AVAILABLE'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('RESERVED')" data-emp-filter="RESERVED" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-blue-800 hover:bg-blue-50 cursor-pointer">Dipesan (<?= $emp_counts['RESERVED'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('REPAIR')" data-emp-filter="REPAIR" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-amber-800 hover:bg-amber-50 cursor-pointer">Cuci / Repair (<?= $emp_counts['REPAIR'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('INBOUND')" data-emp-filter="INBOUND" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-sky-800 hover:bg-sky-50 cursor-pointer">Akan Datang (<?= $emp_counts['INBOUND'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('OUT')" data-emp-filter="OUT" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Sudah Keluar (<?= $emp_counts['OUT'] ?>)</button>
                    </div>
                    <div class="relative">
                        <input type="text" id="searchEmptyInput" oninput="applyEmptyFilter()" placeholder="Cari nomor box / pelayaran..." class="pl-8 pr-3 py-1.5 bg-white border border-slate-200 rounded-xl text-xs w-48 focus:outline-none focus:ring-1 focus:ring-emerald-600">
                        <i class="fa-solid fa-magnifying-glass text-slate-400 text-xs absolute left-2.5 top-2.5"></i>
                    </div>
                </div>
            </div>

            <?php if (!empty($line_chips)): ?>
            <div class="flex flex-wrap items-center gap-1.5 text-[10.5px]">
                <span class="font-bold text-slate-500 mr-0.5">Stok Pelayaran:</span>
                <?php foreach ($line_chips as $lc):
                    $isLow  = ($lc['min'] > 0 && $lc['avail'] < $lc['min']);
                    $isHigh = ($lc['max'] > 0 && $lc['avail'] > $lc['max']);
                    $chipCls = $isLow
                        ? 'bg-amber-50 border-amber-300 text-amber-900'
                        : ($isHigh ? 'bg-purple-50 border-purple-300 text-purple-900' : 'bg-white border-slate-200 text-slate-700');
                ?>
                <span class="px-2 py-0.5 rounded-lg border font-semibold <?= $chipCls ?>">
                    <strong><?= htmlspecialchars($lc['line']) ?>:</strong>
                    <span class="text-emerald-700 font-bold"><?= $lc['avail'] ?> Siap</span>
                    <?php if ($lc['res'] > 0): ?> &bull; <span class="text-blue-700"><?= $lc['res'] ?> Dipesan</span><?php endif; ?>
                    <?php if ($lc['rep'] > 0): ?> &bull; <span class="text-amber-700"><?= $lc['rep'] ?> Repair</span><?php endif; ?>
                    <?php if ($isLow): ?> <span class="text-[9px] font-black text-amber-800">(Kurang)</span><?php elseif ($isHigh): ?> <span class="text-[9px] font-black text-purple-800">(Surplus)</span><?php endif; ?>
                </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse" id="emptyStockTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                <thead class="bg-slate-50 text-[10px] uppercase font-extrabold text-slate-500 border-b border-slate-200">
                    <tr>
                        <th class="py-2.5 px-3">No. Kontainer &amp; Ukuran</th>
                        <th class="py-2.5 px-3">Pelayaran</th>
                        <th class="py-2.5 px-3">Lokasi Blok</th>
                        <th class="py-2.5 px-3">Status &amp; Kondisi</th>
                        <th class="py-2.5 px-3">Order / Catatan</th>
                        <th class="py-2.5 px-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($empty_containers)): ?>
                    <tr><td colspan="6" class="py-6 text-center text-slate-400">Belum ada kontainer kosong tercatat.</td></tr>
                    <?php else: foreach ($empty_containers as $ec):
                        $cn     = strtoupper((string)$ec['container_number']);
                        $stRaw  = strtolower((string)($ec['status'] ?? 'in_yard'));
                        $fKey   = $ec['_filter_key'] ?? 'INBOUND';
                        $repRow = $open_repair_by_ctr[$cn] ?? null;

                        if ($fKey === 'OUT') {
                            $stBadge = ['bg-slate-100 text-slate-600 border-slate-200', 'Sudah Keluar'];
                        } elseif ($fKey === 'REPAIR') {
                            $stBadge = ['bg-amber-100 text-amber-900 border-amber-300', 'Perlu Cuci / Repair'];
                        } elseif ($fKey === 'RESERVED') {
                            $stBadge = ['bg-blue-50 text-[#004b87] border-blue-200', 'Dipesan (Siap Diambil)'];
                        } elseif ($fKey === 'AVAILABLE') {
                            $stBadge = ['bg-emerald-50 text-emerald-800 border-emerald-300', 'Siap Pakai'];
                        } else {
                            $stBadge = ['bg-sky-50 text-sky-800 border-sky-200', $stRaw === 'in_transit' ? 'Menuju Blok EMPTY' : ($stRaw === 'on_rail' ? 'Di Atas Gerbong KA' : 'Akan Datang')];
                        }

                        $gradeRaw = strtoupper((string)($ec['empty_grade'] ?? 'CLEAN_AVAILABLE'));
                        $gradeLbl = $gradeRaw === 'NEEDS_REPAIR' ? 'Rusak (Perlu Perbaikan)' : ($gradeRaw === 'NEEDS_CLEANING' ? 'Kotor (Perlu Cuci)' : 'Fisik Bersih & Layak');
                        $slotTxt  = $ec['bay'] ? sprintf('%s-B%02d-R%02d-T%02d', $ec['block'] ?: 'EMPTY', (int)$ec['bay'], (int)$ec['row'], (int)$ec['tier']) : ($stRaw === 'expected' ? 'Pre-Gate' : ($ec['block'] ?: 'OUTSIDE'));
                        $sText    = strtolower($cn . ' ' . ($ec['shipping_line'] ?? '') . ' ' . ($ec['booking_bl_number'] ?? '') . ' ' . ($ec['consignee_shipper'] ?? ''));
                        $orderNotePrimary = $repRow ? ($repRow['order_no'] . ' • Rp ' . number_format((float)$repRow['estimated_cost'], 0, ',', '.')) : ($ec['booking_bl_number'] ?: '-');
                        $orderNoteSub     = $repRow ? ($repRow['damage_description'] ?: 'Order Cuci/Repair') : ($ec['consignee_shipper'] ?: '-');
                    ?>
                    <tr class="hover:bg-slate-50/80 emp-stock-row" data-state="<?= $fKey ?>" data-search="<?= htmlspecialchars($sText) ?>">
                        <td class="py-2.5 px-3">
                            <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($cn) ?></div>
                            <div class="text-[10px] text-slate-500"><?= htmlspecialchars($ec['size_type'] ?: '40FT HC') ?></div>
                        </td>
                        <td class="py-2.5 px-3 font-bold text-slate-800"><?= htmlspecialchars($ec['shipping_line'] ?: '-') ?></td>
                        <td class="py-2.5 px-3 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($slotTxt) ?></td>
                        <td class="py-2.5 px-3 whitespace-nowrap">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold border <?= $stBadge[0] ?>"><?= $stBadge[1] ?></span>
                            <div class="text-[10px] text-slate-500 mt-0.5"><?= $gradeLbl ?></div>
                            <div class="text-[9.5px] font-mono text-slate-400 mt-0.5"><?= !empty($ec['gate_in_time']) ? 'Masuk: ' . date('d/m H:i:s', strtotime($ec['gate_in_time'])) . ' WIB' : (!empty($ec['created_at']) ? 'Terdaftar: ' . date('d/m H:i:s', strtotime($ec['created_at'])) . ' WIB' : '-') ?></div>
                        </td>
                        <td class="py-2.5 px-3">
                            <div class="font-mono text-[11px] font-bold text-slate-700"><?= htmlspecialchars($orderNotePrimary) ?></div>
                            <div class="text-[10px] text-slate-500 truncate max-w-[190px]"><?= htmlspecialchars($orderNoteSub) ?></div>
                        </td>
                        <td class="py-2.5 px-3 text-right whitespace-nowrap">
                            <?php if ($fKey === 'REPAIR'): ?>
                                <button type="button" onclick="finishEmptyRepair(<?= (int)($repRow['id'] ?? 0) ?>, '<?= htmlspecialchars($cn, ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-extrabold cursor-pointer">
                                    Selesai Cuci / Repair
                                </button>
                            <?php elseif ($fKey === 'RESERVED'): ?>
                                <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white text-[10.5px] font-bold inline-block">
                                    Jemput di Gate &rarr;
                                </a>
                            <?php elseif ($fKey === 'AVAILABLE'): ?>
                                <button type="button" onclick="openEmptyActionTab('release', true)" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-[10.5px] font-bold cursor-pointer">
                                    Siap Dipakai Ekspor
                                </button>
                            <?php elseif ($fKey === 'INBOUND'): ?>
                                <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-2.5 py-1 rounded-lg bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 text-[10.5px] font-bold inline-block">
                                    Gate-In Masuk &rarr;
                                </a>
                            <?php else: ?>
                                <span class="text-[10.5px] text-slate-400 font-semibold">Keluar</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 2. PESANAN & PENGELUARAN BOX KOSONG (1 PANEL BERTAB RINGKAS)        -->
    <!-- =================================================================== -->
    <div id="sectionRelease" class="bg-white rounded-2xl border border-slate-200 shadow-2xs overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 bg-slate-50/40 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                <i class="fa-solid fa-dolly text-[#0170b9]"></i>
                <span>2. Pesanan &amp; Pengeluaran Box Kosong</span>
            </h2>
            <div class="flex items-center gap-1 bg-white p-1 rounded-xl border border-slate-200 flex-wrap text-xs">
                <button type="button" onclick="openEmptyActionTab('release', false)" data-empty-act-tab="release" class="emp-act-tab px-3 py-1 rounded-lg text-[11px] font-extrabold bg-[#004b87] text-white cursor-pointer">
                    Pesanan Ekspor (<?= count($release_orders) ?>)
                </button>
                <button type="button" onclick="openEmptyActionTab('street_turn', false)" data-empty-act-tab="street_turn" class="emp-act-tab px-3 py-1 rounded-lg text-[11px] font-bold text-slate-700 hover:bg-emerald-50 cursor-pointer">
                    Pakai Ulang Langsung (<?= $cand_st_cnt > 0 ? $cand_st_cnt : count($street_turns) ?>)
                </button>
                <button type="button" onclick="openEmptyActionTab('reposition', false)" data-empty-act-tab="reposition" class="emp-act-tab px-3 py-1 rounded-lg text-[11px] font-bold text-slate-700 hover:bg-slate-100 cursor-pointer">
                    Kirim / Minta Stok (<?= count($repo_orders) ?>)
                </button>
            </div>
        </div>

        <div class="p-4">
            <!-- TAB 1: PESANAN EKSPOR (RELEASE ORDER) -->
            <div id="emptyPaneRelease" data-empty-act-pane="release" class="space-y-2">
                <?php if (empty($release_orders)): ?>
                    <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-400 text-center">Belum ada pesanan ekspor box kosong.</div>
                <?php else: ?>
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-2.5">
                        <?php foreach ($release_orders as $ro):
                            $isDoneRo = ((int)$ro['qty_allocated'] >= (int)$ro['qty_requested']);
                        ?>
                        <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="font-mono font-black text-[#004b87]"><?= htmlspecialchars($ro['ro_number']) ?></span>
                                    <span class="px-1.5 py-0.2 rounded text-[9.5px] font-bold bg-white border border-slate-200"><?= htmlspecialchars($ro['shipping_line']) ?> &bull; <?= htmlspecialchars($ro['size_type']) ?></span>
                                    <span class="font-mono font-bold <?= $isDoneRo ? 'text-emerald-700' : 'text-amber-700' ?>"><?= (int)$ro['qty_allocated'] ?>/<?= (int)$ro['qty_requested'] ?> Box</span>
                                </div>
                                <div class="text-[10.5px] text-slate-600 mt-0.5 truncate">
                                    <?= htmlspecialchars($ro['shipper']) ?> (<?= htmlspecialchars($ro['booking_number']) ?>)
                                    <?php if (!empty($ro['allocated_containers_csv'])): ?> &bull; <strong class="text-emerald-700"><?= htmlspecialchars($ro['allocated_containers_csv']) ?></strong><?php endif; ?>
                                </div>
                            </div>
                            <div class="shrink-0">
                                <?php if (!$isDoneRo): ?>
                                    <button type="button" onclick="allocateReleaseFifo(<?= (int)$ro['id'] ?>, this)" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-[10.5px] cursor-pointer">
                                        Pilih &amp; Kunci Box &rarr;
                                    </button>
                                <?php else: ?>
                                    <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3 py-1.5 rounded-lg bg-emerald-100 text-emerald-800 font-bold text-[10.5px] inline-block">
                                        Siap Diambil di Gate &rarr;
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: PAKAI ULANG LANGSUNG (STREET TURN) -->
            <div id="emptyPaneStreetTurn" data-empty-act-pane="street_turn" class="hidden space-y-2">
                <?php if (empty($street_turns)): ?>
                    <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-400 text-center">Belum ada pasangan box bekas impor untuk langsung dipakai ekspor.</div>
                <?php else: ?>
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-2.5">
                        <?php foreach ($street_turns as $st): ?>
                        <div class="p-3 rounded-xl border border-emerald-200 bg-emerald-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="font-mono font-black text-slate-900"><?= htmlspecialchars($st['container_number']) ?></span>
                                    <span class="text-[10px] font-bold text-slate-600"><?= htmlspecialchars($st['shipping_line']) ?> &bull; <?= htmlspecialchars($st['size_type']) ?></span>
                                    <span class="px-1.5 py-0.2 rounded bg-emerald-100 text-emerald-800 text-[9.5px] font-extrabold">Hemat Rp <?= number_format((float)$st['saved_cost_idr'], 0, ',', '.') ?></span>
                                </div>
                                <div class="text-[10.5px] text-slate-600 mt-0.5 truncate">
                                    <?= htmlspecialchars($st['from_consignee']) ?> &rarr; <strong><?= htmlspecialchars($st['to_shipper']) ?></strong> (<?= htmlspecialchars($st['to_export_booking']) ?>)
                                </div>
                            </div>
                            <div class="shrink-0">
                                <?php if (($st['status'] ?? '') === 'CANDIDATE'): ?>
                                    <button type="button" onclick="approveStreetTurn(<?= (int)$st['id'] ?>, this)" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] cursor-pointer">
                                        Setujui Pakai Langsung
                                    </button>
                                <?php else: ?>
                                    <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-extrabold inline-block">Siap Diambil di Gate &rarr;</a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: KIRIM / MINTA STOK KE PELABUHAN -->
            <div id="emptyPaneReposition" data-empty-act-pane="reposition" class="hidden grid grid-cols-1 lg:grid-cols-12 gap-4">
                <form onsubmit="submitRepositionOrder(event)" class="lg:col-span-6 grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs bg-slate-50 p-3.5 rounded-xl border border-slate-200">
                    <div class="sm:col-span-2">
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">Arah Pergerakan</label>
                        <select id="repoDir" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-bold text-slate-800">
                            <option value="SURPLUS_OUT_TO_PORT">Kirim Kelebihan Box Kosong ke Pelabuhan</option>
                            <option value="DEFICIT_IN_FROM_PORT">Minta Tambahan Box Kosong dari Pelabuhan</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">Pelayaran</label>
                        <select id="repoLine" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                            <?php foreach (array_keys(cidp_shipping_lines_catalog()) as $sln): ?>
                                <option value="<?= htmlspecialchars($sln) ?>"><?= htmlspecialchars($sln) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">Angkutan</label>
                        <select id="repoMode" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                            <option value="RAIL">Kereta Api</option>
                            <option value="TRUCK">Truk Trailler</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">Jumlah &amp; Ukuran</label>
                        <div class="grid grid-cols-2 gap-1.5">
                            <input type="number" id="repoQty" min="1" max="20" value="2" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold">
                            <select id="repoSize" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
                                <option value="40FT HIGH CUBE">40' HC</option>
                                <option value="20FT STANDARD">20' GP</option>
                            </select>
                        </div>
                    </div>
                    <div class="flex items-end">
                        <button type="submit" class="w-full py-1.5 px-3 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold cursor-pointer transition">
                            <i class="fa-solid fa-paper-plane mr-1"></i>Kirim Order Stok
                        </button>
                    </div>
                </form>

                <div class="lg:col-span-6 space-y-1.5 max-h-48 overflow-y-auto">
                    <?php if (empty($repo_orders)): ?>
                        <div class="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-400 text-center">Belum ada riwayat kirim/minta stok.</div>
                    <?php else: foreach ($repo_orders as $rp): ?>
                        <div class="p-2.5 rounded-lg border border-slate-200 flex items-center justify-between gap-2 text-xs">
                            <div class="min-w-0">
                                <div class="font-mono font-bold text-[#004b87]"><?= htmlspecialchars($rp['repo_number']) ?> &bull; <span class="text-slate-800 font-sans"><?= htmlspecialchars($rp['shipping_line']) ?> (<?= (int)$rp['qty_containers'] ?>x <?= htmlspecialchars($rp['transport_mode']) ?>)</span></div>
                                <div class="text-[10px] text-slate-500 truncate"><?= htmlspecialchars($rp['origin']) ?> &rarr; <?= htmlspecialchars($rp['destination']) ?></div>
                            </div>
                            <span class="px-2 py-0.5 rounded-full bg-purple-50 text-purple-800 border border-purple-200 text-[9.5px] font-bold shrink-0"><?= htmlspecialchars($rp['status']) ?></span>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
    </div>

</div>

<script>
window.currentEmptyFilter = 'ALL';

window.setEmptyFilter = function(mode) {
    window.currentEmptyFilter = mode || 'ALL';
    document.querySelectorAll('.emp-filter-btn').forEach(btn => {
        const act = (btn.getAttribute('data-emp-filter') === window.currentEmptyFilter);
        btn.className = 'emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] cursor-pointer ' + (act ? 'font-extrabold bg-[#004b87] text-white' : 'font-bold text-slate-700 hover:bg-slate-100');
    });
    window.applyEmptyFilter();
};

window.applyEmptyFilter = function() {
    const q = (document.getElementById('searchEmptyInput')?.value || '').trim().toLowerCase();
    const st = window.currentEmptyFilter || 'ALL';
    const rows = document.querySelectorAll('.emp-stock-row');
    let shown = 0;
    rows.forEach(r => {
        const okState = (st === 'ALL' || r.getAttribute('data-state') === st);
        const okQ = (!q || (r.getAttribute('data-search') || '').includes(q));
        const ok = (okState && okQ);
        r.dataset.filteredOut = ok ? '0' : '1';
        r.classList.toggle('hidden', !ok);
        if (ok) shown++;
    });
    if (window.CIDPTableTools) {
        const res = window.CIDPTableTools.apply('#emptyStockTable');
        if (res && typeof res.shownCount === 'number') shown = res.shownCount;
    }
    const badge = document.getElementById('emptyCountBadge');
    if (badge) badge.textContent = shown;
};

window.openEmptyActionTab = function(tabKey, doScroll) {
    const key = tabKey || 'release';
    document.querySelectorAll('.emp-act-tab').forEach(btn => {
        const act = (btn.getAttribute('data-empty-act-tab') === key);
        btn.className = 'emp-act-tab px-3 py-1 rounded-lg text-[11px] cursor-pointer ' + (act ? 'font-extrabold bg-[#004b87] text-white' : 'font-bold text-slate-700 hover:bg-slate-100');
    });
    document.querySelectorAll('[data-empty-act-pane]').forEach(p => {
        p.classList.toggle('hidden', p.getAttribute('data-empty-act-pane') !== key);
    });
    if (doScroll) {
        document.getElementById('sectionRelease')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
};

window.finishEmptyRepair = function(repId, ctr, btn) {
    return window.cidpTriggerAction({
        title: 'Selesai Cuci / Perbaikan Box',
        target: ctr,
        message: 'Nyatakan kontainer kosong ' + ctr + ' sudah bersih/selesai diperbaiki dan masuk stok Siap Pakai?',
        confirmText: 'Ya, Jadikan Siap Pakai',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'complete_repair_cleaning', repair_id: repId, container_number: ctr }
    });
};

window.allocateReleaseFifo = function(roId, btn) {
    return window.cidpTriggerAction({
        title: 'Pilih & Kunci Box Ekspor',
        target: 'Pesanan #' + roId,
        message: 'Pilih otomatis box kosong Siap Pakai tertua agar terkunci (Dipesan) dan siap diambil truk ekspor di Gate?',
        confirmText: 'Ya, Pilih & Kunci Box',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'allocate_empty_release', ro_id: roId }
    });
};

window.approveStreetTurn = function(stId, btn) {
    return window.cidpTriggerAction({
        title: 'Setujui Pakai Ulang Langsung',
        target: 'Box #' + stId,
        message: 'Setujui kontainer kosong ex-impor ini langsung dipakai ulang untuk pesanan ekspor dan disiapkan untuk diambil di Gate?',
        confirmText: 'Ya, Setujui Pakai Langsung',
        cancelText: 'Batal',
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
        title: 'Kirim Order Stok Pelabuhan',
        target: line + ' (' + qty + ' Box)',
        message: 'Kirim order pergerakan stok kosong (' + qty + ' box ' + line + ')?',
        confirmText: 'Ya, Kirim Order',
        cancelText: 'Batal',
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

(function() {
    const tabParam = <?= json_encode($url_tab) ?>;
    if (tabParam === 'inspection') {
        window.setEmptyFilter('REPAIR');
        document.getElementById('sectionStock')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else if (tabParam === 'street_turn') {
        window.openEmptyActionTab('street_turn', true);
    } else if (tabParam === 'reposition') {
        window.openEmptyActionTab('reposition', true);
    } else if (tabParam === 'release') {
        window.openEmptyActionTab('release', true);
    }
})();
</script>
