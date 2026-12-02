<?php
/**
 * =============================================================================
 * FILE: components/flow_banner.php
 * FUNGSI: Pita navigasi modul operasional Dry Port Intermodal
 * =============================================================================
 */

$__flow_pages = [
    'integration', 'trucking', 'gate', 'yard', 'alat', 'empty_depot',
    'reefer', 'intermodal', 'cfs', 'scanner', 'customs', 'billing', 'kontainer'
];

if (!in_array($page ?? '', $__flow_pages, true)) {
    return;
}

$__fc = [
    'preadvice' => 0,
    'appt' => 0,
    'gate_q' => 0,
    'yard_q' => 0,
    'wo_q' => 0,
    'customs_do_q' => 0,
    'empty_stock' => 0,
    'rail_q' => 0,
    'billing_q' => 0,
];

$__net_mode_banner = 'ONLINE';
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $__nmv = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'network_sim_mode'")->fetchColumn();
        if (in_array($__nmv, ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'], true)) $__net_mode_banner = $__nmv;
        $__fc['preadvice'] = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED'")->fetchColumn();
        $__fc['appt'] = (int)$pdo->query("SELECT COUNT(*) FROM truck_appointments WHERE status IN ('BOOKED','CHECKED_IN')")->fetchColumn();
        $__fc['gate_q'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE lifecycle_state IN ('EXPECTED','RELEASED','RESERVED') AND status IN ('expected','in_yard')")->fetchColumn();
        $__fc['yard_q'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard'")->fetchColumn();
        $__fc['wo_q'] = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE status IN ('QUEUED','IN_PROGRESS')")->fetchColumn();
        $__fc['customs_do_q'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND load_status = 'FULL' AND (customs_status <> 'SPPB_CLEARED' OR (flow_direction = 'IMPORT_FULL' AND do_status <> 'RELEASED'))")->fetchColumn();
        $__fc['empty_stock'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard'")->fetchColumn();
        $__fc['rail_q'] = (int)$pdo->query("SELECT COUNT(*) FROM transport_manifests WHERE status IN ('PLANNED','LOADING','IN_TRANSIT_TO_PORT')")->fetchColumn();
        $__fc['billing_q'] = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE payment_status <> 'PAID'")->fetchColumn();
    } catch (Throwable $__e) {}
}

$__mod_nav = [
    ['key' => 'integration', 'step' => '1', 'lbl' => 'Pre-Advice & Booking', 'cnt' => $__fc['preadvice']],
    ['key' => 'trucking',    'step' => '2', 'lbl' => 'Appointment Truk',     'cnt' => $__fc['appt']],
    ['key' => 'gate',        'step' => '3', 'lbl' => 'Gate-In / Out',        'cnt' => $__fc['gate_q']],
    ['key' => 'yard',        'step' => '4', 'lbl' => 'Yard Planning',        'cnt' => $__fc['yard_q']],
    ['key' => 'alat',        'step' => '5', 'lbl' => 'Alat Berat (WO)',      'cnt' => $__fc['wo_q']],
    ['key' => 'customs',     'step' => '6', 'lbl' => 'Bea Cukai & D/O',      'cnt' => $__fc['customs_do_q']],
    ['key' => 'billing',     'step' => '7', 'lbl' => 'Billing & Odoo',       'cnt' => $__fc['billing_q']],
    ['key' => 'intermodal',  'step' => '8', 'lbl' => 'Kereta Api',           'cnt' => $__fc['rail_q']],
    ['key' => 'empty_depot', 'step' => 'D', 'lbl' => 'Depo Kosong',          'cnt' => $__fc['empty_stock']],
];

$__station_meta = [
    'integration' => ['next_lbl' => '2. Appointment Truk', 'next_url' => 'dashboard.php?page=trucking', 'focus' => 'Tahap 1 — Pre-Advice & Booking: Khusus daftar kedatangan B/L Impor, Booking Ekspor, & mitigasi DLQ sebelum truk dijadwalkan.'],
    'trucking'    => ['next_lbl' => '3. Gate-In',          'next_url' => 'dashboard.php?page=gate#gateTriggerSection', 'focus' => 'Tahap 2 — Appointment Truk: Khusus pilih/tambah jadwal armada menuju Gate (tidak ada tombol buka palang di sini).'],
    'gate'        => ['next_lbl' => '5. Alat Berat (WO)',  'next_url' => 'dashboard.php?page=alat#alatWorkOrderPanel', 'focus' => 'Tahap 3 & 8 — Gate & EIR: Khusus Trigger Gate-In (Auto-Paid Odoo) & Trigger Gate-Out (khusus truk yang sudah selesai bongkar/muat).'],
    'yard'        => ['next_lbl' => '5. Alat Berat (WO)',  'next_url' => 'dashboard.php?page=alat#alatWorkOrderPanel', 'focus' => 'Tahap 4 — Yard Planning: Khusus atur slot Blok-Bay-Row-Tier & pantau kepadatan lapangan (eksekusi crane dilakukan di Alat Berat).'],
    'alat'        => ['next_lbl' => '6. Bea Cukai & D/O',  'next_url' => 'dashboard.php?page=customs', 'focus' => 'Tahap 5 — Alat Berat (1 Daftar WO Terpadu): Khusus eksekusi Lift-Off, Lift-On, Behandle Blok E, & Relokasi sampai truk siap Gate-Out.'],
    'customs'     => ['next_lbl' => '7. Billing & Odoo',   'next_url' => 'dashboard.php?page=billing', 'focus' => 'Tahap 6 — Bea Cukai & e-D/O (1 Layar): Evaluasi CEISA (Hijau/Merah), Scan X-Ray 6 MeV (HW #19), LHP Behandle, Rilis SPPB/NPE & e-D/O, serta Smart E-Seal (HW #26).'],
    'billing'     => ['next_lbl' => '8. Gate-Out / Lift-On', 'next_url' => 'dashboard.php?page=alat&mode=lifton#alatWorkOrderPanel', 'focus' => 'Tahap 7 — Billing & Odoo SaaS: Khusus pelunasan faktur terminal non-Gate-In (LoLo, Storage, Behandle, Reefer) & sinkron 2 arah Odoo.'],
    'intermodal'  => ['next_lbl' => '5. Alat Berat (KA)',  'next_url' => 'dashboard.php?page=alat#alatWorkOrderPanel', 'focus' => 'Tahap 8B — Siding Kereta Api: Khusus manifest rel & pengajuan muat/bongkar gerbong intermodal.'],
    'empty_depot' => ['next_lbl' => '2. Jemput Kosong',    'next_url' => 'dashboard.php?page=trucking', 'focus' => 'Depo Kontainer Kosong (1 Layar): Pantau stok Box Kosong (Blok EMPTY), selesaikan Cuci/Repair -> Siap Pakai (AVAILABLE), dan alokasi Ekspor / Reposisi.'],
    'reefer'      => ['next_lbl' => '5. Alat Berat (Lift-On)', 'next_url' => 'dashboard.php?page=alat#alatWorkOrderPanel', 'focus' => 'Zona Reefer 380V (Paralel): Auto Plug-In HW-23 saat Lift-Off ke Blok REEFER + pantau suhu HACCP & Termal K3 paralel bersama Bea Cukai/Billing. Wajib Un-Plug sebelum Lift-On Gate-Out/KA.'],
    'cfs'         => ['next_lbl' => '8. Gate-Out Truk',    'next_url' => 'dashboard.php?page=gate#gateTriggerSection', 'focus' => 'Zona Gudang LCL (Bongkar & Ambil): Truk LCL masuk langsung sandar ke Rampa D1–D5 (HW-06) untuk Bongkar Muatan atau Ambil Barang tanpa layout rak bertingkat. Selesai di rampa -> truk siap Gate-Out.'],
    'scanner'     => ['next_lbl' => '6. Bea Cukai',        'next_url' => 'dashboard.php?page=customs', 'focus' => 'Scan QR / Barcode: Khusus pindai & verifikasi kode kontainer/SSCC/truk serta arahkan ke tahap operasional terkait.'],
    'kontainer'   => ['next_lbl' => '5. Alat Berat',       'next_url' => 'dashboard.php?page=alat#alatWorkOrderPanel', 'focus' => 'Lacak Kontainer (Read-Only): Khusus pantau posisi yard, riwayat perjalanan, status pabean & faktur (tidak ada trigger operasi di halaman ini).'],
];

$__cur = $__station_meta[$page] ?? null;
if (!$__cur) return;
?>
<section id="cidpStationFlowBanner" class="bg-white rounded-xl border border-slate-200/90 shadow-2xs px-2.5 py-2 space-y-1.5">
    <div class="flex items-center justify-between gap-2 overflow-x-auto no-scrollbar">
        <nav class="flex items-center gap-1 min-w-max" aria-label="Navigasi modul operasional">
            <?php foreach ($__mod_nav as $__m):
                $__isAct = ($page === $__m['key']);
                $__isEmp = ($__m['key'] === 'empty_depot');
                $__cls = $__isAct
                    ? 'bg-[#004b87] text-white border-[#004b87]'
                    : ($__isEmp
                        ? 'bg-emerald-50 text-emerald-900 border-emerald-300 hover:bg-emerald-100'
                        : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-blue-50/70');
                $__cCls = $__isAct
                    ? 'bg-amber-400 text-slate-950'
                    : ($__m['cnt'] > 0 ? 'bg-blue-100 text-[#004b87]' : 'bg-slate-200/80 text-slate-600');
                $__sCls = $__isAct ? 'bg-white/20 text-white' : 'bg-slate-200/90 text-slate-700';
            ?>
                <a href="dashboard.php?page=<?= htmlspecialchars($__m['key']) ?>" class="px-2 py-1 rounded-lg border text-[10.5px] font-extrabold transition flex items-center gap-1 <?= $__cls ?>">
                    <span class="w-4 h-4 rounded text-[9px] font-mono font-black inline-flex items-center justify-center <?= $__sCls ?>"><?= htmlspecialchars($__m['step']) ?></span>
                    <span><?= htmlspecialchars($__m['lbl']) ?></span>
                    <span class="px-1.5 py-0.2 rounded-full text-[9px] font-mono font-black <?= $__cCls ?>"><?= (int)$__m['cnt'] ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="flex items-center gap-1.5 shrink-0">
            <?php
            $__netCls = $__net_mode_banner === 'SERVER_OFFLINE'
                ? 'bg-rose-50 text-rose-700 border-rose-200'
                : ($__net_mode_banner === 'SERVER_LAG' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-emerald-50 text-emerald-700 border-emerald-200');
            $__netTxt = $__net_mode_banner === 'SERVER_OFFLINE' ? 'Offline' : ($__net_mode_banner === 'SERVER_LAG' ? 'Lag' : 'Online');
            ?>
            <a href="dashboard.php?page=integration" class="px-2 py-1 rounded-lg border text-[10.5px] font-bold transition flex items-center gap-1 <?= $__netCls ?>" title="Mode Simulasi Server &amp; Antrean API">
                <i class="ti ti-server text-xs"></i>
                <span><?= $__netTxt ?></span>
            </a>
            <a href="dashboard.php?page=kontainer" class="px-2 py-1 rounded-lg border border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100 text-[10.5px] font-bold transition flex items-center gap-1">
                <i class="ti ti-checklist text-xs"></i>
                <span>Kontainer</span>
            </a>
            <details class="relative">
                <summary class="list-none cursor-pointer px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 text-[10.5px] font-bold transition flex items-center gap-1">
                    <i class="ti ti-dots text-xs"></i>
                    <span>Simulasi</span>
                </summary>
                <div class="absolute right-0 top-full mt-1 w-52 bg-white border border-slate-200 rounded-xl shadow-lg p-1.5 z-50 space-y-1">
                    <button type="button" onclick="cidpSeedScenario(true, this)" class="w-full text-left px-2.5 py-2 rounded-lg hover:bg-indigo-50 text-indigo-800 text-[11px] font-bold">
                        Muat 135 stok &amp; siklus
                    </button>
                    <button type="button" onclick="cidpSeedScenario(false, this)" class="w-full text-left px-2.5 py-2 rounded-lg hover:bg-rose-50 text-rose-700 text-[11px] font-bold">
                        135 pre-gate, tanpa yard
                    </button>
                </div>
            </details>
            <?php if (!empty($__cur['next_url'])): ?>
            <a href="<?= htmlspecialchars($__cur['next_url']) ?>" class="px-2.5 py-1 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-[10.5px] font-bold transition flex items-center gap-1">
                <span><?= htmlspecialchars($__cur['next_lbl']) ?></span>
                <i class="ti ti-arrow-right text-xs"></i>
            </a>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($__cur['focus'])): ?>
    <div class="px-2.5 py-1 rounded-lg bg-blue-50/70 border border-blue-100 text-[10.5px] text-slate-700 flex items-center justify-between gap-2">
        <span><i class="fa-solid fa-compass text-[#0170b9] mr-1"></i><strong>Tugas Khusus Halaman Ini:</strong> <?= htmlspecialchars($__cur['focus']) ?></span>
    </div>
    <?php endif; ?>
</section>
<script>
window.cidpSeedScenario = function(populate, btn) {
    return window.cidpTriggerAction({
        title: populate ? 'Reset 135 Stok Kontainer & Siklus' : 'Mulai dari 135 Pre-Gate',
        target: populate ? 'Kontainer dalam yard dan antrean' : '135 kontainer di pre-gate',
        message: populate
            ? 'Muat 135 kontainer untuk siklus operasional?' 
            : 'Kosongkan isi dalam yard dan pindahkan 135 kontainer ke pre-gate?',
        tone: populate ? 'primary' : 'danger',
        confirmText: 'Ya, Terapkan',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'seed_5flows', populate: populate }
    });
};
window.cidpGlobalResetToPreGate = function(btn) { return window.cidpSeedScenario(false, btn); };
</script>
