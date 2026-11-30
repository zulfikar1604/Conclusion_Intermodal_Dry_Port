<?php
/**
 * =============================================================================
 * FILE: components/flow_banner.php
 * FUNGSI: Pita Navigasi 9 Modul & 5 Alur Operasional Dry Port Intermodal:
 *   3.1 Inbound Impor (Isi)  | 3.2 Outbound Ekspor (Isi) | 3.3 Empty Return
 *   3.4 Empty Release        | 3.5 Street Turn & Reposisi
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
    'preadvice'   => 0,
    'appt'        => 0,
    'gate_q'      => 0,
    'yard_q'      => 0,
    'wo_q'        => 0,
    'customs_do_q'=> 0,
    'empty_stock' => 0,
    'rail_q'      => 0,
    'billing_q'   => 0,
];

$__net_mode_banner = 'ONLINE';
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $__nmv = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'network_sim_mode'")->fetchColumn();
        if (in_array($__nmv, ['ONLINE','SERVER_LAG','SERVER_OFFLINE'], true)) $__net_mode_banner = $__nmv;
        $__fc['preadvice']    = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED'")->fetchColumn();
        $__fc['appt']         = (int)$pdo->query("SELECT COUNT(*) FROM truck_appointments WHERE status IN ('BOOKED','CHECKED_IN')")->fetchColumn();
        $__fc['gate_q']       = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE lifecycle_state IN ('EXPECTED','RELEASED','RESERVED') AND status IN ('expected','in_yard')")->fetchColumn();
        $__fc['yard_q']       = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard'")->fetchColumn();
        $__fc['wo_q']         = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE status IN ('QUEUED','IN_PROGRESS')")->fetchColumn();
        $__fc['customs_do_q'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND load_status = 'FULL' AND (customs_status <> 'SPPB_CLEARED' OR (flow_direction = 'IMPORT_FULL' AND do_status <> 'RELEASED'))")->fetchColumn();
        $__fc['empty_stock']  = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard'")->fetchColumn();
        $__fc['rail_q']       = (int)$pdo->query("SELECT COUNT(*) FROM transport_manifests WHERE status IN ('PLANNED','LOADING','IN_TRANSIT_TO_PORT')")->fetchColumn();
        $__fc['billing_q']    = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE payment_status <> 'PAID'")->fetchColumn();
    } catch (Throwable $__e) {}
}

$__station_meta = [
    'integration' => [
        'badge'    => 'MODUL 1 • PRE-ADVICE, BOOKING EKSPOR & INSTRUKSI RETURN',
        'duty'     => 'Kelola Pre-Advice Impor (Expected), Booking Ekspor (+Closing Time), Instruksi Lokasi Return Empty, & Exception EDI.',
        'rule'     => 'Data Pre-Advice jadi acuan validasi Gate; Closing Time memantau risiko Rolled',
        'next_lbl' => 'Appointment Truk / Gate',
        'next_url' => 'dashboard.php?page=gate',
    ],
    'trucking' => [
        'badge'    => 'MODUL 1B • APPOINTMENT TRUK (PENJADWALAN SLOT GATE)',
        'duty'     => 'Booking slot waktu kedatangan truk (Jemput Impor, Antar Ekspor, Empty Return, & Empty Pickup) agar gerbang tidak antre.',
        'rule'     => 'Truk terjadwal per jendela waktu 2 jam (Turnaround Time terkendali)',
        'next_lbl' => 'Gate & EIR Digital',
        'next_url' => 'dashboard.php?page=gate',
    ],
    'gate' => [
        'badge'    => 'MODUL 2 • GATE MANAGEMENT & EIR DIGITAL',
        'duty'     => 'Validasi Gate-In/Out 4 Alur (Impor, Ekspor, Empty Return, Empty Release), timbang VGM, OCR, & catat kondisi EIR Digital.',
        'rule'     => 'Gate-Out Isi wajib SPPB+D/O+Lunas • Ekspor wajib Booking+VGM+Seal • Empty wajib Lokasi Return CIDP',
        'next_lbl' => 'Alat & Work Order',
        'next_url' => 'dashboard.php?page=alat',
    ],
    'yard' => [
        'badge'    => 'MODUL 3 • YARD PLANNING (BLOK–BAY–ROW–TIER)',
        'duty'     => 'Aturan penempatan otomatis: Jalur Merah ke Blok E, Reefer ke Blok REEFER (380V), Ekspor dekat Rel, & Empty dipisah per Shipping Line.',
        'rule'     => 'Minimisasi re-handling & pemisahan stok kosong per Shipping Line + Ukuran',
        'next_lbl' => 'Alat & Work Order',
        'next_url' => 'dashboard.php?page=alat',
    ],
    'alat' => [
        'badge'    => 'MODUL 4 • EQUIPMENT & WORK ORDER (RTG / REACH STACKER)',
        'duty'     => 'Eksekusi Work Order berprioritas (Unloading ke Yard, Pindah Pemeriksaan/Repair, Muat ke Truk atau Kereta).',
        'rule'     => 'Prioritas otomatis untuk Closing Time Ekspor & Jalur Merah Bea Cukai',
        'next_lbl' => 'Bea Cukai & D/O',
        'next_url' => 'dashboard.php?page=customs',
    ],
    'customs' => [
        'badge'    => 'MODUL 5 • CUSTOMS (PIB/PEB/SPPB/NPE) & DELIVERY ORDER (D/O)',
        'duty'     => 'Lacak PIB -> Jalur -> SPPB & D/O Released untuk Impor, serta PEB -> NPE untuk Ekspor.',
        'rule'     => 'Status HOLD otomatis memblokir Gate-Out sampai SPPB + D/O aktif',
        'next_lbl' => 'Billing & Tarif',
        'next_url' => 'dashboard.php?page=billing',
    ],
    'empty_depot' => [
        'badge'    => 'MODUL 6 (UTAMA) • MANAJEMEN KONTAINER KOSONG, STREET TURN & REPOSISI',
        'duty'     => 'Kelola Stok Empty per Shipping Line (Min/Max), Inspeksi EIR & Repair, Alokasi FIFO Release Order, Street Turn, & Reposisi.',
        'rule'     => 'Street Turn wajib persetujuan Shipping Line + lolos inspeksi EIR + tipe cocok',
        'next_lbl' => 'Gate Out Empty / Ekspor',
        'next_url' => 'dashboard.php?page=gate',
    ],
    'intermodal' => [
        'badge'    => 'MODUL 7 • RAIL / TRANSPORT PLANNING & MANIFEST PELABUHAN',
        'duty'     => 'Konsolidasi muatan kereta/truk berdasarkan Closing Time kapal, terbitkan Manifest, & konfirmasi Gate-In di Pelabuhan Laut.',
        'rule'     => 'Alert otomatis kontainer berisiko Rolled (<36 jam sebelum Closing Time)',
        'next_lbl' => 'Billing & Tarif',
        'next_url' => 'dashboard.php?page=billing',
    ],
    'billing' => [
        'badge'    => 'MODUL 8 • BILLING OTOMATIS (HANDLING, STORAGE, DEMURRAGE, DETENTION, REPAIR)',
        'duty'     => 'Hitung otomatis biaya dari Event bertimestamp & Free Time; bebankan biaya kerusakan ke pihak tercatat di EIR Digital.',
        'rule'     => 'Detention berhenti otomatis saat Empty Gate-In; belum lunas memblokir Gate-Out',
        'next_lbl' => 'Rilis Gate-Out',
        'next_url' => 'dashboard.php?page=gate#stasiunGateOut',
    ],
    'kontainer' => [
        'badge'    => 'OBJEK UTAMA • STATE MACHINE KONTAINER ISI & KOSONG + EVENT LOG',
        'duty'     => 'Pantau siklus penuh setiap kontainer (Isi maupun Kosong), flag HOLD aktif, Dwell Time, Detention, & riwayat Event bertimestamp.',
        'rule'     => 'Semua perubahan proses tercatat sebagai Event bertimestamp (Single Source of Truth)',
        'next_lbl' => 'Kontainer Kosong',
        'next_url' => 'dashboard.php?page=empty_depot',
    ],
    'reefer' => [
        'badge'    => 'ZONA KHUSUS REEFER • MONITORING SUHU & DAYA LISTRIK 380V',
        'duty'     => 'Pantau kontainer berpendingin di Blok REEFER agar rantai dingin terjaga.',
        'rule'     => 'Penempatan wajib di area bercolokan listrik dengan alarm deviasi suhu',
        'next_lbl' => 'Bea Cukai & D/O',
        'next_url' => 'dashboard.php?page=customs',
    ],
    'cfs' => [
        'badge'    => 'GUDANG CFS • STUFFING & STRIPPING KARGO LCL',
        'duty'     => 'Konsolidasi muatan LCL ekspor (Stuffing + pasang Seal) & pembongkaran LCL impor (Stripping palet).',
        'rule'     => 'Mendukung proses Stuffing LCL sebelum masuk alur Gate/Ekspor',
        'next_lbl' => 'Scan QR / Box',
        'next_url' => 'dashboard.php?page=scanner',
    ],
    'scanner' => [
        'badge'    => 'VERIFIKASI OPTIK • SCAN KONTAINER, E-SEAL & PALET',
        'duty'     => 'Validasi nomor kontainer ISO 6346, segel pelayaran, & barcode kargo.',
        'rule'     => 'Deteksi ketidaksesuaian fisik kontainer vs dokumen manifest',
        'next_lbl' => 'State Kontainer',
        'next_url' => 'dashboard.php?page=kontainer',
    ],
];

$__cur = $__station_meta[$page] ?? null;
if (!$__cur) {
    return;
}

$__mod_nav = [
    ['key' => 'integration', 'lbl' => '1. Booking & Pre-Advice', 'cnt' => $__fc['preadvice']],
    ['key' => 'trucking',    'lbl' => 'Appointment',             'cnt' => $__fc['appt']],
    ['key' => 'gate',        'lbl' => '2. Gate & EIR',           'cnt' => $__fc['gate_q']],
    ['key' => 'yard',        'lbl' => '3. Yard Plan',            'cnt' => $__fc['yard_q']],
    ['key' => 'alat',        'lbl' => '4. Work Order',           'cnt' => $__fc['wo_q']],
    ['key' => 'customs',     'lbl' => '5. BC & D/O',             'cnt' => $__fc['customs_do_q']],
    ['key' => 'empty_depot', 'lbl' => '6. Empty & Street Turn',  'cnt' => $__fc['empty_stock']],
    ['key' => 'intermodal',  'lbl' => '7. Kereta & Manifest',    'cnt' => $__fc['rail_q']],
    ['key' => 'billing',     'lbl' => '8. Billing',              'cnt' => $__fc['billing_q']],
];
?>
<section id="cidpStationFlowBanner" class="bg-white rounded-xl border border-slate-200/90 shadow-2xs p-2.5 sm:p-3 space-y-2">
    <!-- Baris 1: Pita 9 Modul Sistem Dry Port Intermodal -->
    <div class="flex items-center justify-between gap-1.5 overflow-x-auto pb-0.5">
        <div class="flex items-center gap-1 min-w-max">
            <?php foreach ($__mod_nav as $__m):
                $__isAct = ($page === $__m['key']);
                $__isEmp = ($__m['key'] === 'empty_depot');
                $__cls = $__isAct
                    ? 'bg-[#004b87] text-white border-[#004b87] shadow-2xs'
                    : ($__isEmp
                        ? 'bg-emerald-50 hover:bg-emerald-100 text-emerald-900 border-emerald-300'
                        : 'bg-slate-50 hover:bg-blue-50/70 text-slate-700 border-slate-200');
                $__cCls = $__isAct
                    ? 'bg-amber-400 text-slate-950'
                    : ($__m['cnt'] > 0 ? 'bg-blue-100 text-[#004b87]' : 'bg-slate-200/80 text-slate-600');
            ?>
                <a href="dashboard.php?page=<?= htmlspecialchars($__m['key']) ?>" class="px-2 py-1 rounded-lg border text-[10.5px] font-extrabold transition flex items-center gap-1 <?= $__cls ?>">
                    <span><?= htmlspecialchars($__m['lbl']) ?></span>
                    <span class="px-1.5 py-0.2 rounded-full text-[9px] font-mono font-black <?= $__cCls ?>"><?= (int)$__m['cnt'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="flex items-center gap-1.5 shrink-0">
            <a href="dashboard.php?page=integration" class="px-2 py-1 rounded-lg border text-[10px] font-extrabold transition flex items-center gap-1 <?= $__net_mode_banner === 'SERVER_OFFLINE' ? 'bg-rose-600 text-white border-rose-600 animate-pulse' : ($__net_mode_banner === 'SERVER_LAG' ? 'bg-amber-500 text-white border-amber-500' : 'bg-emerald-50 text-emerald-800 border-emerald-200') ?>" title="Klik untuk atur Simulasi Server Lag / Offline di halaman Pre-Advice & Booking">
                <i class="fa-solid fa-server text-[9px]"></i>
                <span><?= $__net_mode_banner === 'SERVER_OFFLINE' ? 'SERVER OFFLINE' : ($__net_mode_banner === 'SERVER_LAG' ? 'LAG 1.5s' : 'API NORMAL') ?></span>
            </a>
            <a href="dashboard.php?page=kontainer" class="px-2 py-1 rounded-lg border text-[10.5px] font-extrabold transition flex items-center gap-1 <?= $page === 'kontainer' ? 'bg-orange-600 text-white border-orange-600' : 'bg-orange-50 hover:bg-orange-100 text-orange-800 border-orange-200' ?>">
                <i class="fa-solid fa-diagram-project text-[10px]"></i>
                <span>State &amp; Event</span>
            </a>
            <button type="button" onclick="cidpSeedScenario(true, this)" class="px-2 py-1 rounded-lg border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 text-[10.5px] font-extrabold transition flex items-center gap-1 cursor-pointer" title="Muat 135 kontainer (112 Pre-Gate + 23 Aktif Yard/Empty Depot) siklus berulang">
                <i class="fa-solid fa-rotate text-[9px]"></i>
                <span>Reset 135 Stok &amp; Siklus</span>
            </button>
            <button type="button" onclick="cidpSeedScenario(false, this)" class="px-2 py-1 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 text-[10.5px] font-extrabold transition flex items-center gap-1 cursor-pointer" title="Kosongkan isi dalam terminal & siapkan 135 kontainer di Pre-Gate">
                <i class="fa-solid fa-rotate-left text-[9.5px]"></i>
                <span>135 Pre-Gate (Nol Yard)</span>
            </button>
        </div>
    </div>

    <!-- Baris 2: Peran Modul Aktif & Aturan Bisnis Tertanam -->
    <div class="pt-2 border-t border-slate-100 flex flex-col lg:flex-row lg:items-center justify-between gap-2 text-xs">
        <div class="flex flex-wrap items-center gap-2 min-w-0">
            <span class="px-2 py-0.5 rounded-md bg-blue-50 text-[#004b87] border border-blue-200 text-[10px] font-black tracking-wide shrink-0">
                <?= htmlspecialchars($__cur['badge']) ?>
            </span>
            <span class="text-[11.5px] text-slate-700 font-semibold leading-snug">
                <?= htmlspecialchars($__cur['duty']) ?>
            </span>
            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-50 text-amber-900 border border-amber-200 text-[10px] font-bold shrink-0">
                <i class="fa-solid fa-gavel text-amber-600"></i>
                <span>Aturan Bisnis: <?= htmlspecialchars($__cur['rule']) ?></span>
            </span>
        </div>

        <?php if (!empty($__cur['next_url'])): ?>
        <div class="flex items-center gap-1.5 shrink-0 self-end lg:self-auto">
            <a href="<?= htmlspecialchars($__cur['next_url']) ?>" class="px-3 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-extrabold shadow-2xs transition flex items-center gap-1.5">
                <span>Ke <?= htmlspecialchars($__cur['next_lbl']) ?></span>
                <i class="fa-solid fa-arrow-right text-[9.5px]"></i>
            </a>
        </div>
        <?php endif; ?>
    </div>
</section>
<script>
window.cidpSeedScenario = function(populate, btn) {
    return window.cidpTriggerAction({
        title: populate ? 'Reset 135 Stok Kontainer & Siklus Berulang' : 'Mulai dari 135 Pre-Gate (Kosongkan Dalam Yard)',
        target: populate ? '112 Pre-Gate + 23 Yard/Empty Depot' : '135 Kontainer di Pre-Gate',
        message: populate
            ? 'Muat ulang 135 kontainer (112 antrean Pre-Gate + 18 Stok Empty Depot + 5 Impor/Ekspor di Yard) dengan siklus berulang otomatis tanpa me-refresh halaman?'
            : 'Kosongkan isi dalam terminal dan tempatkan seluruh 135 kontainer di antrean Pre-Gate tanpa me-refresh halaman?',
        tone: populate ? 'primary' : 'danger',
        confirmText: 'Ya, Terapkan',
        cancelText: 'Tidak',
        btn: btn,
        payload: { action: 'seed_5flows', populate: populate }
    });
};
window.cidpGlobalResetToPreGate = function(btn) { return window.cidpSeedScenario(false, btn); };
</script>
