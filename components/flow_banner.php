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
    ['key' => 'integration', 'lbl' => 'Booking', 'cnt' => $__fc['preadvice']],
    ['key' => 'trucking', 'lbl' => 'Appointment', 'cnt' => $__fc['appt']],
    ['key' => 'gate', 'lbl' => 'Gate', 'cnt' => $__fc['gate_q']],
    ['key' => 'yard', 'lbl' => 'Yard', 'cnt' => $__fc['yard_q']],
    ['key' => 'alat', 'lbl' => 'Work Order', 'cnt' => $__fc['wo_q']],
    ['key' => 'customs', 'lbl' => 'Bea Cukai', 'cnt' => $__fc['customs_do_q']],
    ['key' => 'empty_depot', 'lbl' => 'Kontainer Kosong', 'cnt' => $__fc['empty_stock']],
    ['key' => 'intermodal', 'lbl' => 'Kereta', 'cnt' => $__fc['rail_q']],
    ['key' => 'billing', 'lbl' => 'Billing', 'cnt' => $__fc['billing_q']],
];

$__station_meta = [
    'integration' => ['next_lbl' => 'Gate', 'next_url' => 'dashboard.php?page=gate'],
    'trucking' => ['next_lbl' => 'Gate', 'next_url' => 'dashboard.php?page=gate'],
    'gate' => ['next_lbl' => 'Work Order', 'next_url' => 'dashboard.php?page=alat'],
    'yard' => ['next_lbl' => 'Work Order', 'next_url' => 'dashboard.php?page=alat'],
    'alat' => ['next_lbl' => 'Bea Cukai', 'next_url' => 'dashboard.php?page=customs'],
    'customs' => ['next_lbl' => 'Billing', 'next_url' => 'dashboard.php?page=billing'],
    'empty_depot' => ['next_lbl' => 'Gate', 'next_url' => 'dashboard.php?page=gate'],
    'intermodal' => ['next_lbl' => 'Billing', 'next_url' => 'dashboard.php?page=billing'],
    'billing' => ['next_lbl' => 'Gate', 'next_url' => 'dashboard.php?page=gate#stasiunGateOut'],
    'kontainer' => ['next_lbl' => 'Kontainer Kosong', 'next_url' => 'dashboard.php?page=empty_depot'],
    'reefer' => ['next_lbl' => 'Bea Cukai', 'next_url' => 'dashboard.php?page=customs'],
    'cfs' => ['next_lbl' => 'Scanner', 'next_url' => 'dashboard.php?page=scanner'],
    'scanner' => ['next_lbl' => 'Kontainer', 'next_url' => 'dashboard.php?page=kontainer'],
];

$__cur = $__station_meta[$page] ?? null;
if (!$__cur) return;
?>
<section id="cidpStationFlowBanner" class="bg-white rounded-xl border border-slate-200/90 shadow-2xs px-2.5 py-2">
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
            ?>
                <a href="dashboard.php?page=<?= htmlspecialchars($__m['key']) ?>" class="px-2 py-1 rounded-lg border text-[10.5px] font-extrabold transition flex items-center gap-1 <?= $__cls ?>">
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
