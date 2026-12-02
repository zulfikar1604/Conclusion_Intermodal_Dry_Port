<?php
/**
 * =============================================================================
 * FILE: pages/empty_depot.php
 * MODUL UTAMA: DEPO KONTAINER KOSONG (1 LAYAR SEDERHANA & TERINTEGRASI)
 * Alur lurus: Box Kosong Masuk -> Cek Cuci/Repair -> Siap Pakai (AVAILABLE) -> Dipakai Ekspor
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

$empty_containers = $pdo->query("SELECT * FROM containers WHERE load_status = 'EMPTY' ORDER BY FIELD(status,'in_yard','in_transit','expected','on_rail','gate_out'), FIELD(lifecycle_state,'CLEANING','REPAIR','DAMAGED_HOLD','AVAILABLE','RESERVED','EMPTY_GATE_IN','EXPECTED','EMPTY_GATE_OUT','REPOSITION_OUTBOUND'), id DESC")->fetchAll(PDO::FETCH_ASSOC);
$repair_orders    = $pdo->query("SELECT * FROM repair_orders ORDER BY (status <> 'COMPLETED_AVAILABLE') DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$release_orders   = $pdo->query("SELECT * FROM release_orders ORDER BY (status = 'OPEN') DESC, id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
$street_turns     = $pdo->query("SELECT * FROM street_turns ORDER BY FIELD(status,'CANDIDATE','APPROVED_RESERVED','DISPATCHED_TO_SHIPPER','REJECTED'), id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
$repo_orders      = $pdo->query("SELECT * FROM reposition_orders ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

// Peta cepat order cuci/repair terbuka per nomor kontainer
$open_repair_by_ctr = [];
$open_repairs       = [];
$done_repairs       = [];
foreach ($repair_orders as $rp) {
    $cnKey = strtoupper(trim((string)($rp['container_number'] ?? '')));
    if (($rp['status'] ?? '') !== 'COMPLETED_AVAILABLE') {
        $open_repairs[] = $rp;
        if ($cnKey !== '' && !isset($open_repair_by_ctr[$cnKey])) {
            $open_repair_by_ctr[$cnKey] = $rp;
        }
    } else {
        $done_repairs[] = $rp;
    }
}

// Ringkasan jumlah filter & pastikan box berstatus repair yang belum punya row repair_orders tetap muncul di Bagian 1
$emp_counts = ['ALL' => 0, 'AVAILABLE' => 0, 'RESERVED' => 0, 'REPAIR' => 0, 'OUT' => 0];
foreach ($empty_containers as $ec) {
    $cnKey = strtoupper(trim((string)($ec['container_number'] ?? '')));
    $ls = strtoupper((string)($ec['lifecycle_state'] ?? ''));
    $st = strtolower((string)($ec['status'] ?? 'in_yard'));
    $emp_counts['ALL']++;
    if ($st === 'gate_out' || in_array($ls, ['EMPTY_GATE_OUT', 'REPOSITION_OUTBOUND'], true)) {
        $emp_counts['OUT']++;
    } elseif (in_array($ls, ['CLEANING', 'REPAIR', 'DAMAGED_HOLD', 'INSPECTION'], true) || isset($open_repair_by_ctr[$cnKey])) {
        $emp_counts['REPAIR']++;
        if ($cnKey !== '' && !isset($open_repair_by_ctr[$cnKey])) {
            $synth = [
                'id'                 => 0,
                'order_no'           => 'EIR-YARD',
                'container_number'   => $cnKey,
                'shipping_line'      => $ec['shipping_line'] ?? '-',
                'service_type'       => $ls === 'CLEANING' ? 'CLEANING' : 'STRUCTURAL_REPAIR',
                'damage_description' => 'Temuan inspeksi EIR (butuh penanganan sebelum Siap Pakai)',
                'estimated_cost'     => ($ls === 'CLEANING' ? 300000 : 850000),
                'liable_party'       => 'CONSIGNEE',
                'status'             => 'OPEN',
            ];
            $open_repairs[] = $synth;
            $open_repair_by_ctr[$cnKey] = $synth;
        }
    } elseif ($ls === 'RESERVED') {
        $emp_counts['RESERVED']++;
    } elseif ($ls === 'AVAILABLE') {
        $emp_counts['AVAILABLE']++;
    }
}

// Ringkasan stok per Shipping Line (gabungan ukuran agar mudah dibaca sekilas)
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
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-sm sm:text-base font-extrabold text-slate-900">Depo Kontainer Kosong (Blok EMPTY)</h1>
                    <span class="px-2 py-0.5 rounded text-[9.5px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                        1 Layar Sederhana
                    </span>
                </div>
                <p class="text-[11px] text-slate-500">Pantau stok peti kemas kosong, selesaikan cuci/perbaikan agar <strong>Siap Pakai</strong>, lalu alokasikan untuk kebutuhan Ekspor atau Reposisi.</p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 text-xs shrink-0">
            <a href="dashboard.php?page=gate#gateTriggerSection" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold transition flex items-center gap-1.5">
                <i class="fa-solid fa-archway text-[#0170b9]"></i>
                <span>Gate-In / Out</span>
            </a>
            <a href="dashboard.php?page=twin&zone=YARD_BLOCK&block=EMPTY" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-bold transition flex items-center gap-1.5 shadow-2xs">
                <i class="fa-solid fa-cube text-amber-300"></i>
                <span>Lihat 3D Blok EMPTY</span>
            </a>
        </div>
    </div>

    <!-- 4 KARTU ANGKA UTAMA (MUDAH DIBACA SEKILAS) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-400">Stok Kosong di Blok EMPTY</div>
                <div class="text-lg font-black text-slate-900 mt-0.5"><?= (int)($kpis['in_yard_empty'] ?? 0) ?> <span class="text-xs font-bold text-slate-500">Box</span></div>
                <div class="text-[10px] text-slate-500">Termasuk bekas bongkar LCL</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-slate-100 text-slate-700 flex items-center justify-center text-sm"><i class="fa-solid fa-cubes"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-emerald-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-emerald-700">Siap Pakai (Bersih)</div>
                <div class="text-lg font-black text-emerald-700 mt-0.5"><?= (int)($kpis['empty_available'] ?? 0) ?> <span class="text-xs font-bold">Box</span></div>
                <div class="text-[10px] text-slate-500">Boleh langsung dipesan ekspor</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-sm"><i class="fa-solid fa-circle-check"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border <?= count($open_repairs) > 0 ? 'border-amber-300 bg-amber-50/30' : 'border-slate-200' ?> shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-amber-700">Perlu Cuci / Repair</div>
                <div class="text-lg font-black text-amber-700 mt-0.5"><?= count($open_repairs) ?> <span class="text-xs font-bold">Box</span></div>
                <div class="text-[10px] text-slate-500">Klik Selesai agar Siap Pakai</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-amber-100 text-amber-700 flex items-center justify-center text-sm"><i class="fa-solid fa-screwdriver-wrench"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-blue-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-[#004b87]">Sudah Dipesan Ekspor</div>
                <div class="text-lg font-black text-[#004b87] mt-0.5"><?= (int)($kpis['empty_reserved'] ?? 0) ?> <span class="text-xs font-bold">Box</span></div>
                <div class="text-[10px] text-slate-500">Siap dijemput truk via Gate</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-sm"><i class="fa-solid fa-truck-pickup"></i></div>
        </div>
    </div>

    <!-- PITA ALUR SEDERHANA 3 LANGKAH -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-2xs px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-[11px]">
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="font-black text-[#004b87] uppercase tracking-wider mr-1"><i class="fa-solid fa-route text-emerald-600 mr-1"></i>Alur Mudah:</span>
            <span class="px-2 py-0.5 rounded-lg bg-slate-100 text-slate-700 font-bold">1. Box Kosong Masuk (Return / Selesai Bongkar LCL)</span>
            <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
            <span class="px-2 py-0.5 rounded-lg bg-amber-50 text-amber-900 border border-amber-200 font-bold">2. Jika Kotor/Rusak &rarr; Cuci/Repair; Jika Baik &rarr; Siap Pakai</span>
            <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
            <span class="px-2 py-0.5 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 font-extrabold">3. Pesan Ekspor / Street Turn &rarr; Truk Jemput di Gate</span>
        </div>
        <span class="text-[10px] text-slate-500">Hemat Street Turn: <strong><?= number_format((float)($kpis['street_turn_saved_idr'] ?? 0), 0, ',', '.') ?> IDR</strong></span>
    </div>

    <!-- =================================================================== -->
    <!-- BAGIAN 1: BOX YANG PERLU CUCI / PERBAIKAN (MUNCUL JIKA ADA ANTREAN) -->
    <!-- =================================================================== -->
    <div id="sectionRepair" class="bg-white rounded-2xl border <?= count($open_repairs) > 0 ? 'border-amber-300 shadow-xs' : 'border-slate-200 shadow-2xs' ?> overflow-hidden">
        <?php if (empty($open_repairs)): ?>
        <div class="px-4 py-3 flex flex-wrap items-center justify-between gap-2 bg-emerald-50/50 text-xs">
            <div class="flex items-center gap-2 text-emerald-900 font-bold">
                <i class="fa-solid fa-circle-check text-emerald-600"></i>
                <span>1. Cuci &amp; Perbaikan: Semua kontainer kosong di depo sudah bersih dan Siap Pakai.</span>
            </div>
            <?php if (!empty($done_repairs)): ?>
            <span class="text-[10.5px] font-mono text-slate-500"><?= count($done_repairs) ?> riwayat cuci/perbaikan sudah tuntas</span>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="px-4 py-3 border-b border-amber-200 bg-amber-50/70 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-extrabold text-amber-950 flex items-center gap-2">
                    <i class="fa-solid fa-screwdriver-wrench text-amber-600"></i>
                    <span>1. Perlu Cuci / Perbaikan Sebelum Bisa Dipakai (<?= count($open_repairs) ?> Box)</span>
                </h2>
                <p class="text-[11px] text-amber-900/80">Klik <strong>Selesai Cuci/Repair</strong> setelah dikerjakan agar box langsung berubah menjadi <strong>Siap Pakai</strong> (biaya EoR otomatis masuk ke Billing).</p>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse">
                <thead class="bg-slate-50 text-[10px] uppercase text-slate-600 border-b border-slate-200">
                    <tr>
                        <th class="py-2 px-3">No. Kontainer &amp; Pelayaran</th>
                        <th class="py-2 px-3">Jenis Penanganan</th>
                        <th class="py-2 px-3">Temuan Kerusakan / Kebersihan</th>
                        <th class="py-2 px-3">Biaya &amp; Penanggung</th>
                        <th class="py-2 px-3 text-right">Aksi 1 Klik</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($open_repairs as $rp):
                        $isClean = stripos((string)($rp['service_type'] ?? ''), 'CLEAN') !== false;
                    ?>
                    <tr class="hover:bg-amber-50/30">
                        <td class="py-2.5 px-3">
                            <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($rp['container_number']) ?></div>
                            <div class="text-[10px] text-slate-500"><?= htmlspecialchars($rp['shipping_line']) ?> &bull; <?= htmlspecialchars($rp['order_no']) ?></div>
                        </td>
                        <td class="py-2.5 px-3">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold <?= $isClean ? 'bg-sky-100 text-sky-900' : 'bg-rose-100 text-rose-900' ?>">
                                <?= $isClean ? 'Perlu Cuci' : 'Perlu Perbaikan' ?>
                            </span>
                        </td>
                        <td class="py-2.5 px-3 text-slate-700"><?= htmlspecialchars($rp['damage_description'] ?: '-') ?></td>
                        <td class="py-2.5 px-3">
                            <div class="font-mono font-bold text-rose-700">Rp <?= number_format((float)$rp['estimated_cost'], 0, ',', '.') ?></div>
                            <div class="text-[10px] text-slate-500">Beban: <?= htmlspecialchars($rp['liable_party']) ?></div>
                        </td>
                        <td class="py-2.5 px-3 text-right">
                            <button type="button" onclick="finishEmptyRepair(<?= (int)$rp['id'] ?>, '<?= htmlspecialchars($rp['container_number'], ENT_QUOTES) ?>', this)" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] cursor-pointer shadow-2xs">
                                <i class="fa-solid fa-check mr-1"></i>Selesai &rarr; Siap Pakai
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- =================================================================== -->
    <!-- BAGIAN 2: DAFTAR STOK KONTAINER KOSONG DI BLOK EMPTY (FILTER JELAS) -->
    <!-- =================================================================== -->
    <div id="sectionStock" class="bg-white rounded-2xl border border-slate-200 shadow-2xs overflow-hidden">
        <div class="p-4 border-b border-slate-100 space-y-3 bg-slate-50/40">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
                <div>
                    <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                        <i class="fa-solid fa-boxes-stacked text-emerald-700"></i>
                        <span>2. Daftar Stok Kontainer Kosong (<span id="emptyCountBadge"><?= count($empty_containers) ?></span> Box)</span>
                    </h2>
                    <p class="text-[11px] text-slate-500">Ringkasan stok per Pelayaran &amp; daftar fisik kontainer kosong di Blok EMPTY.</p>
                </div>

                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    <div class="flex items-center gap-1 bg-white p-1 rounded-xl border border-slate-200 flex-wrap">
                        <button type="button" onclick="setEmptyFilter('ALL')" data-emp-filter="ALL" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-extrabold bg-[#004b87] text-white cursor-pointer">Semua (<?= $emp_counts['ALL'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('AVAILABLE')" data-emp-filter="AVAILABLE" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-emerald-800 hover:bg-emerald-50 cursor-pointer">Siap Pakai (<?= $emp_counts['AVAILABLE'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('RESERVED')" data-emp-filter="RESERVED" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-blue-800 hover:bg-blue-50 cursor-pointer">Dipesan (<?= $emp_counts['RESERVED'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('REPAIR')" data-emp-filter="REPAIR" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-amber-800 hover:bg-amber-50 cursor-pointer">Cuci / Repair (<?= $emp_counts['REPAIR'] ?>)</button>
                        <button type="button" onclick="setEmptyFilter('OUT')" data-emp-filter="OUT" class="emp-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Sudah Keluar (<?= $emp_counts['OUT'] ?>)</button>
                    </div>
                    <div class="relative">
                        <input type="text" id="searchEmptyInput" oninput="applyEmptyFilter()" placeholder="Cari nomor box / pelayaran..." class="pl-8 pr-3 py-1.5 bg-white border border-slate-200 rounded-xl text-xs w-48 focus:outline-none focus:ring-1 focus:ring-emerald-600">
                        <i class="fa-solid fa-magnifying-glass text-slate-400 text-xs absolute left-2.5 top-2.5"></i>
                    </div>
                </div>
            </div>

            <!-- Chip Ringkas Stok per Pelayaran (Menggantikan Tabel Kuota Min/Max Terpisah) -->
            <?php if (!empty($line_chips)): ?>
            <div class="flex flex-wrap items-center gap-1.5 text-[10.5px]">
                <span class="font-bold text-slate-500 mr-0.5">Stok per Pelayaran:</span>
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
                        <th class="py-2.5 px-3">Status &amp; Kondisi Fisik</th>
                        <th class="py-2.5 px-3">Booking / Catatan</th>
                        <th class="py-2.5 px-3 text-right">Langkah Berikutnya</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($empty_containers)): ?>
                    <tr><td colspan="6" class="py-6 text-center text-slate-400">Belum ada kontainer kosong tercatat.</td></tr>
                    <?php else: foreach ($empty_containers as $ec):
                        $cn     = strtoupper((string)$ec['container_number']);
                        $ls     = strtoupper((string)($ec['lifecycle_state'] ?? 'AVAILABLE'));
                        $stRaw  = strtolower((string)($ec['status'] ?? 'in_yard'));
                        $repRow = $open_repair_by_ctr[$cn] ?? null;

                        if ($stRaw === 'gate_out' || in_array($ls, ['EMPTY_GATE_OUT', 'REPOSITION_OUTBOUND'], true)) {
                            $fKey = 'OUT';
                            $stBadge = ['bg-slate-100 text-slate-600 border-slate-200', 'Sudah Keluar'];
                        } elseif (in_array($ls, ['CLEANING', 'REPAIR', 'DAMAGED_HOLD', 'INSPECTION'], true) || $repRow) {
                            $fKey = 'REPAIR';
                            $stBadge = ['bg-amber-100 text-amber-900 border-amber-300', 'Butuh Cuci / Repair'];
                        } elseif ($ls === 'RESERVED') {
                            $fKey = 'RESERVED';
                            $stBadge = ['bg-blue-50 text-[#004b87] border-blue-200', 'Dipesan Ekspor (RESERVED)'];
                        } elseif ($ls === 'AVAILABLE') {
                            $fKey = 'AVAILABLE';
                            $stBadge = ['bg-emerald-50 text-emerald-800 border-emerald-300', 'Siap Pakai (AVAILABLE)'];
                        } else {
                            $fKey = 'ALL';
                            $stBadge = ['bg-sky-50 text-sky-800 border-sky-200', $ls ?: 'Proses Masuk'];
                        }

                        $gradeRaw = strtoupper((string)($ec['empty_grade'] ?? 'CLEAN_AVAILABLE'));
                        $gradeLbl = $gradeRaw === 'NEEDS_REPAIR' ? 'Rusak (Perlu Perbaikan)' : ($gradeRaw === 'NEEDS_CLEANING' ? 'Kotor (Perlu Cuci)' : 'Fisik Bersih & Layak');
                        $slotTxt  = $ec['bay'] ? sprintf('%s-B%02d-R%02d-T%02d', $ec['block'] ?: 'EMPTY', (int)$ec['bay'], (int)$ec['row'], (int)$ec['tier']) : ($ec['block'] ?: 'OUTSIDE');
                        $sText    = strtolower($cn . ' ' . ($ec['shipping_line'] ?? '') . ' ' . ($ec['booking_bl_number'] ?? '') . ' ' . ($ec['consignee_shipper'] ?? ''));
                    ?>
                    <tr class="hover:bg-slate-50/80 emp-stock-row" data-state="<?= $fKey ?>" data-search="<?= htmlspecialchars($sText) ?>">
                        <td class="py-2.5 px-3">
                            <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($cn) ?></div>
                            <div class="text-[10px] text-slate-500"><?= htmlspecialchars($ec['size_type'] ?: '40FT HC') ?></div>
                        </td>
                        <td class="py-2.5 px-3 font-bold text-slate-800"><?= htmlspecialchars($ec['shipping_line'] ?: '-') ?></td>
                        <td class="py-2.5 px-3 font-mono font-bold text-[#004b87]"><?= htmlspecialchars($slotTxt) ?></td>
                        <td class="py-2.5 px-3">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold border <?= $stBadge[0] ?>"><?= $stBadge[1] ?></span>
                            <div class="text-[10px] text-slate-500 mt-0.5"><?= $gradeLbl ?></div>
                        </td>
                        <td class="py-2.5 px-3">
                            <div class="font-mono text-[11px] font-bold text-slate-700"><?= htmlspecialchars($ec['booking_bl_number'] ?: '-') ?></div>
                            <div class="text-[10px] text-slate-500 truncate max-w-[180px]"><?= htmlspecialchars($ec['consignee_shipper'] ?: '-') ?></div>
                        </td>
                        <td class="py-2.5 px-3 text-right whitespace-nowrap">
                            <?php if ($fKey === 'REPAIR'): ?>
                                <button type="button" onclick="finishEmptyRepair(<?= (int)($repRow['id'] ?? 0) ?>, '<?= htmlspecialchars($cn, ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-extrabold cursor-pointer">
                                    Selesai Cuci/Repair &rarr;
                                </button>
                            <?php elseif ($fKey === 'RESERVED'): ?>
                                <a href="dashboard.php?page=gate#gateTriggerSection" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white text-[10.5px] font-bold inline-block">
                                    Jemput di Gate &rarr;
                                </a>
                            <?php elseif ($fKey === 'AVAILABLE'): ?>
                                <a href="#sectionRelease" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-[10.5px] font-bold inline-block">
                                    Siap Dipakai Ekspor
                                </a>
                            <?php elseif ($stRaw === 'expected'): ?>
                                <a href="dashboard.php?page=gate#gateTriggerSection" class="px-2.5 py-1 rounded-lg bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 text-[10.5px] font-bold inline-block">
                                    Gate-In Masuk &rarr;
                                </a>
                            <?php else: ?>
                                <span class="text-[10.5px] text-slate-400 font-semibold">Selesai</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- BAGIAN 3: PERMINTAAN EKSPOR (RELEASE / STREET TURN) & REPOSISI STOK -->
    <!-- =================================================================== -->
    <div id="sectionRelease" class="grid grid-cols-1 xl:grid-cols-2 gap-4">

        <!-- KIRI: PERMINTAAN EKSPOR & STREET TURN -->
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-2">
                <div>
                    <h2 class="text-sm font-extrabold text-slate-900">3A. Permintaan Ekspor &amp; Street Turn</h2>
                    <p class="text-[11px] text-slate-500">Alokasikan box <strong>Siap Pakai</strong> untuk Booking Ekspor (FIFO) atau setujui pemakaian ulang (Street Turn).</p>
                </div>
                <div class="flex items-center gap-1 text-[10px] font-bold shrink-0">
                    <?php if ($open_ro_cnt > 0): ?><span class="px-2 py-0.5 rounded bg-blue-50 text-[#004b87] border border-blue-200"><?= $open_ro_cnt ?> Order</span><?php endif; ?>
                    <?php if ($cand_st_cnt > 0): ?><span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-800 border border-emerald-200"><?= $cand_st_cnt ?> Street Turn</span><?php endif; ?>
                </div>
            </div>

            <!-- Release Order Terbuka / Terpenuhi -->
            <div class="space-y-2">
                <div class="text-[10.5px] font-extrabold uppercase text-slate-500">Order Peminjaman Box Ekspor (Release Order)</div>
                <?php if (empty($release_orders)): ?>
                    <div class="p-3 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-[11px] text-slate-500 text-center">Belum ada permintaan Release Order.</div>
                <?php else: foreach ($release_orders as $ro):
                    $isDoneRo = ((int)$ro['qty_allocated'] >= (int)$ro['qty_requested']);
                ?>
                    <div class="p-2.5 rounded-xl border border-slate-200 bg-slate-50/60 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-mono font-black text-[#004b87]"><?= htmlspecialchars($ro['ro_number']) ?></span>
                                <span class="px-1.5 py-0.2 rounded text-[9.5px] font-bold bg-white border border-slate-200"><?= htmlspecialchars($ro['shipping_line']) ?> &bull; <?= htmlspecialchars($ro['size_type']) ?></span>
                                <span class="font-mono font-bold <?= $isDoneRo ? 'text-emerald-700' : 'text-amber-700' ?>"><?= (int)$ro['qty_allocated'] ?>/<?= (int)$ro['qty_requested'] ?> Box</span>
                            </div>
                            <div class="text-[10.5px] text-slate-600 mt-0.5 truncate">
                                <?= htmlspecialchars($ro['shipper']) ?> (Booking: <?= htmlspecialchars($ro['booking_number']) ?>)
                                <?php if (!empty($ro['allocated_containers_csv'])): ?> &bull; Box: <strong class="text-emerald-700"><?= htmlspecialchars($ro['allocated_containers_csv']) ?></strong><?php endif; ?>
                            </div>
                        </div>
                        <div class="shrink-0">
                            <?php if (!$isDoneRo): ?>
                                <button type="button" onclick="allocateReleaseFifo(<?= (int)$ro['id'] ?>, this)" class="px-2.5 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-[10.5px] cursor-pointer">
                                    Alokasi Box (FIFO) &rarr;
                                </button>
                            <?php else: ?>
                                <a href="dashboard.php?page=gate#gateTriggerSection" class="px-2.5 py-1 rounded-lg bg-emerald-100 text-emerald-800 font-bold text-[10.5px] inline-block">
                                    Siap Dijemput &rarr;
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>

            <!-- Street Turn -->
            <div class="space-y-2 pt-2 border-t border-slate-100">
                <div class="text-[10.5px] font-extrabold uppercase text-slate-500">Kandidat Pakai Ulang Langsung (Street Turn: Eks-Impor &rarr; Ekspor)</div>
                <?php if (empty($street_turns)): ?>
                    <div class="p-3 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-[11px] text-slate-500 text-center">Belum ada pasangan Street Turn yang cocok saat ini.</div>
                <?php else: foreach ($street_turns as $st): ?>
                    <div class="p-2.5 rounded-xl border border-emerald-200 bg-emerald-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-mono font-black text-slate-900"><?= htmlspecialchars($st['container_number']) ?></span>
                                <span class="text-[10px] font-bold text-slate-600"><?= htmlspecialchars($st['shipping_line']) ?> &bull; <?= htmlspecialchars($st['size_type']) ?></span>
                                <span class="px-1.5 py-0.2 rounded bg-emerald-100 text-emerald-800 text-[9.5px] font-extrabold">Hemat Rp <?= number_format((float)$st['saved_cost_idr'], 0, ',', '.') ?></span>
                            </div>
                            <div class="text-[10.5px] text-slate-600 mt-0.5 truncate">
                                Dari <?= htmlspecialchars($st['from_consignee']) ?> &rarr; <strong><?= htmlspecialchars($st['to_shipper']) ?></strong> (<?= htmlspecialchars($st['to_export_booking']) ?>)
                            </div>
                        </div>
                        <div class="shrink-0">
                            <?php if (($st['status'] ?? '') === 'CANDIDATE'): ?>
                                <button type="button" onclick="approveStreetTurn(<?= (int)$st['id'] ?>, this)" class="px-2.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] cursor-pointer">
                                    Setujui Pakai Langsung
                                </button>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-extrabold">Disetujui</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <!-- KANAN: KIRIM / MINTA STOK KE PELABUHAN (REPOSISI SEDERHANA) -->
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3">
            <div class="border-b border-slate-100 pb-2">
                <h2 class="text-sm font-extrabold text-slate-900">3B. Penyeimbangan Stok (Kirim Surplus / Minta Pasokan)</h2>
                <p class="text-[11px] text-slate-500">Kirim box kosong berlebih ke Pelabuhan Priok atau datangkan pasokan kosong via Kereta / Truk saat stok kurang.</p>
            </div>

            <form onsubmit="submitRepositionOrder(event)" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
                <div class="sm:col-span-2">
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Arah Pergerakan</label>
                    <select id="repoDir" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-bold text-slate-800">
                        <option value="SURPLUS_OUT_TO_PORT">Kirim Kelebihan Box Kosong ke Pelabuhan</option>
                        <option value="DEFICIT_IN_FROM_PORT">Minta Tambahan Box Kosong dari Pelabuhan</option>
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
                    <label class="block text-[10px] font-bold text-slate-600 mb-1">Angkutan</label>
                    <select id="repoMode" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                        <option value="RAIL">Kereta Api (Siding KA)</option>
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
                        <i class="fa-solid fa-paper-plane mr-1"></i>Kirim Order Reposisi
                    </button>
                </div>
            </form>

            <div class="space-y-1.5">
                <div class="text-[10.5px] font-extrabold uppercase text-slate-500">Riwayat Order Reposisi Terbaru</div>
                <?php if (empty($repo_orders)): ?>
                    <div class="p-3 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-[11px] text-slate-500 text-center">Belum ada order reposisi stok.</div>
                <?php else: foreach ($repo_orders as $rp): ?>
                    <div class="p-2 rounded-lg border border-slate-200 flex items-center justify-between gap-2 text-xs">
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

window.finishEmptyRepair = function(repId, ctr, btn) {
    return window.cidpTriggerAction({
        title: 'Selesaikan Cuci / Perbaikan Box',
        target: ctr,
        message: 'Nyatakan kontainer kosong ' + ctr + ' sudah bersih/selesai diperbaiki dan langsung berstatus Siap Pakai (AVAILABLE)?',
        confirmText: 'Ya, Jadikan Siap Pakai',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'complete_repair_cleaning', repair_id: repId, container_number: ctr }
    });
};

window.allocateReleaseFifo = function(roId, btn) {
    return window.cidpTriggerAction({
        title: 'Alokasikan Box Kosong untuk Ekspor',
        target: 'Release Order #' + roId,
        message: 'Pilih otomatis box kosong Siap Pakai tertua (FIFO) untuk pesanan ekspor ini agar statusnya menjadi Dipesan (RESERVED)?',
        confirmText: 'Ya, Alokasi FIFO',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'allocate_empty_release', ro_id: roId }
    });
};

window.approveStreetTurn = function(stId, btn) {
    return window.cidpTriggerAction({
        title: 'Setujui Street Turn (Pakai Ulang Langsung)',
        target: 'Street Turn #' + stId,
        message: 'Setujui kontainer kosong eks-impor ini langsung dipakai ulang untuk Booking Ekspor tanpa perlu ke pelabuhan?',
        confirmText: 'Ya, Setujui Street Turn',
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
        title: 'Buat Order Reposisi Box Kosong',
        target: line + ' (' + qty + ' Box)',
        message: 'Kirim instruksi reposisi (' + dir + ') untuk ' + qty + ' box milik ' + line + ' sekarang?',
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
        document.getElementById('sectionRepair')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else if (tabParam === 'release' || tabParam === 'street_turn' || tabParam === 'reposition') {
        document.getElementById('sectionRelease')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
})();
</script>
