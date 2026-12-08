<?php
/**
 * =============================================================================
 * FILE: pages/integration.php
 * FUNGSI: Integrasi Data & EDI Terminal Operating System (TOS)
 *         Alur Gate-to-Yard, Antrean Error (DLQ), Token API & Odoo ERP Sync
 * =============================================================================
 */

require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/oauth_helper.php';
require_once __DIR__ . '/../api/odoo_sync_helper.php';
ensure_integration_schema($pdo);
cidp_ensure_odoo_billing_schema($pdo);
if (function_exists('cidp_auto_replenish_yard_pickup_preadvice')) {
    cidp_auto_replenish_yard_pickup_preadvice($pdo, 50);
}
$odooMeta = cidp_odoo_get_sync_meta();
$odooFailedCnt = 0;
try {
    $odooFailedCnt = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE odoo_sync_status = 'FAILED'")->fetchColumn();
} catch (Throwable $e) {}

$oauth_clients = oauth_registered_clients();

$bcp_state = cidp_get_bcp_state($pdo);
$bookings_rows = [];
$return_inst_rows = [];
$net_sim_mode = 'ONLINE';
$buffered_or_dlq_cnt = 0;
$yard_hold_ctrs = [];
try {
    $nmVal = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'network_sim_mode'")->fetchColumn();
    if (in_array($nmVal, ['ONLINE','SERVER_LAG','SERVER_OFFLINE'], true)) {
        $net_sim_mode = $nmVal;
    }
    $buffered_or_dlq_cnt = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status IN ('BUFFERED','QUARANTINED')")->fetchColumn();
    $yard_hold_ctrs      = $pdo->query("SELECT container_number, flow_direction, hold_flags FROM containers WHERE status = 'in_yard' AND load_status = 'FULL' ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
    $bookings_rows       = $pdo->query("SELECT * FROM bookings_bl ORDER BY FIELD(doc_type,'EXPORT_BOOKING','IMPORT_BL'), COALESCE(closing_time,'2099-12-31') ASC, id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
    $return_inst_rows    = $pdo->query("SELECT * FROM return_instructions ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$init_stats = [
    'outside_scheduled'  => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status IN ('SCHEDULED','HOLD_ANOMALY')")->fetchColumn(),
    'arrived'            => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status='ARRIVED'")->fetchColumn(),
    'containers_in_yard' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status='in_yard'")->fetchColumn(),
    'pickup_fifo_count'  => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE job_type='pick_up' AND COALESCE(cargo_type,'') <> 'lcl' AND status='SCHEDULED' AND COALESCE(gate_scan_locked,0) = 0")->fetchColumn(),
    'events_logged'      => (int)$pdo->query("SELECT COUNT(*) FROM yard_events")->fetchColumn(),
    'dlq_open'           => (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status='QUARANTINED'")->fetchColumn(),
    'dlq_buffered'       => (int)($bcp_state['buffered_count'] ?? 0),
];
?>

<div class="space-y-4">

    <!-- HEADER BAR RINGKAS ALA TERMINAL OPERATING SYSTEM -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-slate-900 text-white flex items-center justify-center text-base shrink-0">
                <i class="fa-solid fa-diagram-project text-sky-400"></i>
            </div>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h1 class="text-base sm:text-lg font-extrabold text-slate-900 tracking-tight">Integrasi API &amp; Pre-Advice</h1>
                    <?php
                    $odooCfg = function_exists('cidp_odoo_config') ? cidp_odoo_config() : ['user' => '', 'pass' => ''];
                    $odooConfigured = (($odooCfg['user'] ?? '') !== '' && ($odooCfg['pass'] ?? '') !== '');
                    $connState = ($net_sim_mode === 'SERVER_OFFLINE' || ($odooConfigured && ($odooMeta['status'] ?? '') === 'ERROR'))
                        ? 'BERMASALAH'
                        : (($buffered_or_dlq_cnt > 0 || ($odooConfigured && $odooFailedCnt > 0) || $net_sim_mode === 'SERVER_LAG') ? 'BUTUH TINDAKAN' : 'TERHUBUNG');
                    $connCls = $connState === 'TERHUBUNG'
                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                        : ($connState === 'BUTUH TINDAKAN' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-rose-50 text-rose-700 border-rose-200');
                    ?>
                    <span id="intGlobalConnBadge" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border <?= $connCls ?>">
                        <span class="w-1.5 h-1.5 rounded-full <?= $connState === 'TERHUBUNG' ? 'bg-emerald-500 animate-pulse' : ($connState === 'BUTUH TINDAKAN' ? 'bg-amber-500' : 'bg-rose-600') ?>"></span> <?= $connState ?>
                    </span>
                    <span class="text-[10.5px] font-mono text-slate-500 bg-slate-50 border border-slate-200 px-2 py-0.5 rounded">
                        Sync: <strong id="intLastSyncDisplay"><?= !empty($odooMeta['last_sync_at']) ? date('d/m H:i:s', strtotime((string)$odooMeta['last_sync_at'])) : 'Belum Pernah' ?></strong>
                    </span>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" onclick="focusInlinePreAdviceForm()" class="px-3.5 py-2 rounded-xl bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold shadow-2xs transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-plus text-amber-300"></i> + Daftar Booking Pre-Advice
            </button>
            <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-2xs transition flex items-center gap-1.5">
                <i class="fa-solid fa-camera"></i>
                <span>Tahap 2: Kamera Scan Gate &rarr;</span>
            </a>
            <a href="dashboard.php?page=trucking" class="px-3 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 text-xs font-bold transition flex items-center gap-1.5">
                <i class="fa-solid fa-route text-[#0170b9]"></i>
                <span>Milestone Truk</span>
            </a>
        </div>
    </div>

    <!-- MODE INPUT MANUAL DARURAT DENGAN JEJAK AUDIT WAJIB (COLLAPSED BY DEFAULT) -->
    <details class="bg-white rounded-2xl p-3.5 border border-slate-200 shadow-2xs">
        <summary class="cursor-pointer select-none flex flex-wrap items-center justify-between gap-2 text-xs font-extrabold text-slate-800">
            <span class="flex items-center gap-2">
                <i class="fa-solid fa-shield-halved text-amber-600"></i>
                <span>Mode Darurat / Input Manual SPPB &amp; D/O (Jejak Audit Wajib)</span>
            </span>
            <span class="text-[11px] font-mono text-slate-500">Antrean Buffer/DLQ: <strong id="manBufferCount"><?= $buffered_or_dlq_cnt ?></strong> &bull; Klik untuk buka &darr;</span>
        </summary>
        <form onsubmit="submitManualAuditOverride(event)" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200 mt-3">
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Mode Darurat (Input Manual)</label>
                <select id="manDocType" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-bold">
                    <option value="SPPB_MANUAL">Input Manual SPPB (CEISA Down)</option>
                    <option value="DO_MANUAL">Input Manual D/O (API Line Down)</option>
                    <option value="NPE_MANUAL">Input Manual NPE Ekspor</option>
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Kontainer di Yard *</label>
                <input type="text" id="manCtr" list="manCtrList" required placeholder="MSCU8100224" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase">
                <datalist id="manCtrList">
                    <?php foreach ($yard_hold_ctrs as $yh): ?>
                        <option value="<?= htmlspecialchars($yh['container_number']) ?>"><?= htmlspecialchars($yh['flow_direction'] . ' • ' . ($yh['hold_flags'] ?: 'READY')) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">No. Dokumen Fisik *</label>
                <input type="text" id="manRefNo" required placeholder="No. SPPB / DO Resmi" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Nama Petugas Otorisasi *</label>
                <input type="text" id="manOfficer" required placeholder="Nama Pejabat / Supervisor" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Alasan Jejak Audit *</label>
                <input type="text" id="manReason" required placeholder="Alasan verifikasi manual..." class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
            </div>
            <div class="flex items-end">
                <button type="submit" class="w-full px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-[#004b87] text-white font-extrabold cursor-pointer">
                    Simpan + Jejak Audit
                </button>
            </div>
        </form>
    </details>
    <script>
    window.submitManualAuditOverride = function(ev) {
        ev.preventDefault();
        const ctr = document.getElementById('manCtr').value.trim().toUpperCase();
        const tp  = document.getElementById('manDocType').value;
        return window.cidpTriggerAction({
            title: 'Verifikasi Input Manual Darurat Ber-Jejak Audit',
            target: ctr + ' • ' + tp,
            message: 'Simpan persetujuan manual darurat untuk ' + ctr + ' beserta nama petugas & alasan audit permanen di Event Log?',
            tone: 'warning',
            confirmText: 'Ya, Simpan Audit',
            cancelText: 'Tidak',
            btn: ev.submitter,
            payload: {
                action: 'manual_override_with_audit',
                manual_doc_type: tp,
                container_number: ctr,
                manual_ref_no: document.getElementById('manRefNo').value,
                officer_name: document.getElementById('manOfficer').value,
                audit_reason: document.getElementById('manReason').value
            }
        });
    };
    </script>

    <!-- PANEL UTAMA 3 JENIS PRA-KEDATANGAN: PRE-ADVICE IMPOR, BOOKING EKSPOR (+CLOSING TIME), & INSTRUKSI RETURN EMPTY -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-2xs space-y-3.5">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 border-b border-slate-100 pb-3">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-file-signature text-[#0170b9]"></i>
                    <span>Registrasi Pre-Advice / Booking</span>
                </h2>
            </div>
            <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-3 py-1.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-xs font-bold transition inline-flex items-center gap-1.5 shrink-0">
                <i class="fa-solid fa-camera"></i>
                <span>Kamera Scan Gate-In &rarr;</span>
            </a>
        </div>

        <form onsubmit="submitNewBookingPreAdvice(event)" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-8 gap-2 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200/80">
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Alur Pergerakan *</label>
                <select id="paFlowDir" onchange="togglePaReturnLoc()" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-bold text-slate-800">
                    <option value="IMPORT_FULL">3.1 Inbound Impor (Isi)</option>
                    <option value="EXPORT_FULL">3.2 Outbound Ekspor (Isi)</option>
                    <option value="EMPTY_RETURN">3.3 Empty Return (Kosong)</option>
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">No. Kontainer *</label>
                <input type="text" id="paCtrNo" required placeholder="MAEU8812345" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Plat Truk (Auto bila kosong)</label>
                <input type="text" id="paTruckPlate" placeholder="Auto (Mis. B 9214 KDP)" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono font-bold uppercase">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">No. B/L atau Booking *</label>
                <input type="text" id="paDocNo" required placeholder="BL-... / BKG-..." class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-mono uppercase">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Shipping Line</label>
                <select id="paShipLine" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                    <?php foreach (array_keys(cidp_shipping_lines_catalog()) as $sln): ?>
                        <option value="<?= htmlspecialchars($sln) ?>"><?= htmlspecialchars($sln) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Consignee / Shipper</label>
                <input type="text" id="paParty" value="PT Industri Cikarang" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200">
            </div>
            <div id="wrapPaClosing">
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Moda / Closing Time</label>
                <select id="paArrMode" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                    <option value="TRUCK">Tiba via Truk</option>
                    <option value="RAIL">Tiba via Kereta</option>
                </select>
            </div>
            <div id="wrapPaReturnLoc" class="hidden">
                <label class="block text-[10px] font-bold text-slate-600 mb-1">Lokasi Return Diizinkan</label>
                <select id="paAllowedLoc" class="w-full px-2 py-1.5 rounded-lg bg-white border border-slate-200 font-semibold">
                    <option value="CIDP_DRY_PORT">CIDP Dry Port (Diizinkan)</option>
                    <option value="EXTERNAL_DEPOT_CAKUNG">Depo Luar Cakung (Tolak di CIDP)</option>
                </select>
            </div>
            <div class="flex items-end">
                <button type="submit" class="w-full px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold transition cursor-pointer flex items-center justify-center gap-1">
                    <i class="fa-solid fa-paper-plane text-[10px]"></i>
                    <span>Simpan EDI</span>
                </button>
            </div>
        </form>

        <div class="grid grid-cols-1 xl:grid-cols-2 gap-3 text-xs">
            <!-- Tabel B/L Impor & Booking Ekspor (+Closing Time) -->
            <div class="border border-slate-200 rounded-xl overflow-hidden">
                <div class="bg-slate-50 px-3 py-2 border-b border-slate-200 font-extrabold text-slate-800 flex items-center justify-between">
                    <span>Daftar B/L Impor &amp; Booking Ekspor (+Closing Time Kapal)</span>
                    <span class="text-[10px] text-slate-500 font-mono"><?= count($bookings_rows) ?> Dokumen</span>
                </div>
                <div class="overflow-x-auto max-h-56">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-white border-b border-slate-100 text-[10px] uppercase text-slate-500">
                            <tr>
                                <th class="py-1.5 px-2.5">Dokumen</th>
                                <th class="py-1.5 px-2.5">Pelayaran &amp; Pihak</th>
                                <th class="py-1.5 px-2.5">Closing Time</th>
                                <th class="py-1.5 px-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($bookings_rows as $bk):
                                $hrsLeft = !empty($bk['closing_time']) ? round((strtotime($bk['closing_time']) - time()) / 3600) : null;
                            ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-1.5 px-2.5 font-mono">
                                    <span class="font-bold text-[#004b87]"><?= htmlspecialchars($bk['doc_number']) ?></span>
                                    <span class="block text-[9.5px] <?= $bk['doc_type'] === 'EXPORT_BOOKING' ? 'text-orange-700 font-bold' : 'text-sky-700 font-bold' ?>"><?= htmlspecialchars($bk['doc_type']) ?></span>
                                </td>
                                <td class="py-1.5 px-2.5">
                                    <div class="font-bold text-slate-800"><?= htmlspecialchars($bk['shipping_line']) ?></div>
                                    <div class="text-[10px] text-slate-500 truncate max-w-[170px]"><?= htmlspecialchars($bk['shipper_consignee']) ?></div>
                                </td>
                                <td class="py-1.5 px-2.5 font-mono text-[10.5px]">
                                    <?php if ($hrsLeft !== null): ?>
                                        <span class="px-1.5 py-0.5 rounded font-bold <?= $hrsLeft <= 24 ? 'bg-rose-100 text-rose-800' : 'bg-amber-50 text-amber-800' ?>">
                                            <?= $hrsLeft ?> jam lagi
                                        </span>
                                    <?php else: ?>
                                        <span class="text-slate-400">Impor (N/A)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-1.5 px-2.5">
                                    <span class="px-2 py-0.5 rounded-full text-[9.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200"><?= htmlspecialchars($bk['status']) ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tabel Return Instructions Empty (Alur 3.3.1) -->
            <div class="border border-slate-200 rounded-xl overflow-hidden">
                <div class="bg-slate-50 px-3 py-2 border-b border-slate-200 font-extrabold text-slate-800 flex items-center justify-between">
                    <span>Instruksi Return Kontainer Kosong (Validasi Lokasi Gate)</span>
                    <span class="text-[10px] text-slate-500 font-mono"><?= count($return_inst_rows) ?> Instruksi</span>
                </div>
                <div class="overflow-x-auto max-h-56">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-white border-b border-slate-100 text-[10px] uppercase text-slate-500">
                            <tr>
                                <th class="py-1.5 px-2.5">Kontainer</th>
                                <th class="py-1.5 px-2.5">Shipping Line</th>
                                <th class="py-1.5 px-2.5">Lokasi Return Diizinkan</th>
                                <th class="py-1.5 px-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($return_inst_rows as $ri):
                                $isAllowedCidp = ($ri['allowed_return_location'] === 'CIDP_DRY_PORT');
                            ?>
                            <tr class="hover:bg-slate-50">
                                <td class="py-1.5 px-2.5 font-mono">
                                    <span class="font-bold text-slate-900"><?= htmlspecialchars($ri['container_number']) ?></span>
                                    <span class="block text-[9.5px] text-slate-500"><?= htmlspecialchars($ri['consignee']) ?></span>
                                </td>
                                <td class="py-1.5 px-2.5 font-semibold text-slate-800"><?= htmlspecialchars($ri['shipping_line']) ?></td>
                                <td class="py-1.5 px-2.5">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= $isAllowedCidp ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200' ?>">
                                        <?= $isAllowedCidp ? 'CIDP DRY PORT (OK)' : htmlspecialchars($ri['allowed_return_location']) . ' (TOLAK)' ?>
                                    </span>
                                </td>
                                <td class="py-1.5 px-2.5 font-mono text-[10px] font-bold text-slate-700"><?= htmlspecialchars($ri['status']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <script>
    window.togglePaReturnLoc = function() {
        const f = document.getElementById('paFlowDir')?.value;
        document.getElementById('wrapPaClosing')?.classList.toggle('hidden', f === 'EMPTY_RETURN');
        document.getElementById('wrapPaReturnLoc')?.classList.toggle('hidden', f !== 'EMPTY_RETURN');
    };
    window.submitNewBookingPreAdvice = function(ev) {
        ev.preventDefault();
        const flow = document.getElementById('paFlowDir').value;
        const ctr  = document.getElementById('paCtrNo').value.trim().toUpperCase();
        const doc  = document.getElementById('paDocNo').value.trim().toUpperCase();
        return window.cidpTriggerAction({
            title: 'Picu Transmisi EDI Pre-Advice / Booking',
            target: ctr + ' • ' + doc,
            message: 'Kirim sinyal EDI (' + flow + ') untuk mendaftarkan kontainer ' + ctr + ' ke antrean Pre-Gate?',
            confirmText: 'Ya, Kirim EDI',
            cancelText: 'Tidak',
            btn: ev.submitter,
            payload: {
                action: 'create_booking_or_preadvice',
                flow_direction: flow,
                container_number: ctr,
                truck_plate: (document.getElementById('paTruckPlate')?.value || '').trim().toUpperCase(),
                doc_number: doc,
                shipping_line: document.getElementById('paShipLine').value,
                shipper_consignee: document.getElementById('paParty').value,
                arrival_mode: document.getElementById('paArrMode').value,
                allowed_return_location: document.getElementById('paAllowedLoc').value,
                closing_time: flow === 'EXPORT_FULL' ? new Date(Date.now() + 20 * 3600 * 1000).toISOString() : null
            }
        });
    };
    </script>

    <!-- VISUAL PIPELINE STATUS (ALUR DATA REAL-TIME TANPA BANYAK TULISAN) -->
    <div class="bg-white rounded-2xl p-3.5 border border-slate-200 shadow-2xs">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <!-- Node 1: Pre-Advice -->
            <div onclick="switchIntegrationTab('tab-simulator')" class="group p-3 rounded-xl bg-amber-50/60 border border-amber-200/80 hover:border-amber-400 transition cursor-pointer flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase tracking-wider text-amber-700">1. Pre-Advice</div>
                    <div class="flex items-baseline gap-1.5 mt-0.5">
                        <span id="kpiOutsideScheduled" class="text-2xl font-black text-slate-900"><?= $init_stats['outside_scheduled'] ?></span>
                        <span class="text-[11px] font-semibold text-slate-500">Truk di luar</span>
                    </div>
                </div>
                <div class="w-9 h-9 rounded-xl bg-white text-amber-600 border border-amber-200 flex items-center justify-center text-sm">
                    <i class="fa-solid fa-clock"></i>
                </div>
            </div>

            <!-- Node 2: Gate-In -->
            <div onclick="switchIntegrationTab('tab-simulator')" class="group p-3 rounded-xl bg-sky-50/60 border border-sky-200/80 hover:border-sky-400 transition cursor-pointer flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase tracking-wider text-sky-700">2. Masuk Gate</div>
                    <div class="flex items-baseline gap-1.5 mt-0.5">
                        <span id="kpiArrived" class="text-2xl font-black text-sky-700"><?= $init_stats['arrived'] ?></span>
                        <span class="text-[11px] font-semibold text-slate-500">Truk OCR</span>
                    </div>
                </div>
                <div class="w-9 h-9 rounded-xl bg-white text-sky-600 border border-sky-200 flex items-center justify-center text-sm">
                    <i class="fa-solid fa-archway"></i>
                </div>
            </div>

            <!-- Node 3: Yard & Log -->
            <div onclick="switchIntegrationTab('tab-simulator')" class="group p-3 rounded-xl bg-teal-50/60 border border-teal-200/80 hover:border-teal-400 transition cursor-pointer flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase tracking-wider text-teal-700">3. Yard Aktif</div>
                    <div class="flex items-baseline gap-2 mt-0.5">
                        <span id="kpiInYard" class="text-2xl font-black text-teal-700"><?= $init_stats['containers_in_yard'] ?></span>
                        <span class="text-[11px] font-semibold text-slate-500">Box</span>
                        <span class="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-white border border-teal-200 text-indigo-700">
                            <span id="kpiEventsLogged"><?= $init_stats['events_logged'] ?></span> Log
                        </span>
                    </div>
                </div>
                <div class="w-9 h-9 rounded-xl bg-white text-teal-600 border border-teal-200 flex items-center justify-center text-sm">
                    <i class="fa-solid fa-boxes-stacked"></i>
                </div>
            </div>

            <!-- Node 4: Error Queue (DLQ) -->
            <div onclick="switchIntegrationTab('tab-dlq')" class="group p-3 rounded-xl <?= $init_stats['dlq_open'] > 0 ? 'bg-rose-50/70 border-rose-200 hover:border-rose-400' : 'bg-emerald-50/60 border-emerald-200 hover:border-emerald-400' ?> border transition cursor-pointer flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase tracking-wider <?= $init_stats['dlq_open'] > 0 ? 'text-rose-700' : 'text-emerald-700' ?>">4. Antrean Error</div>
                    <div class="flex items-baseline gap-1.5 mt-0.5">
                        <span id="kpiDlqOpen" class="text-2xl font-black <?= $init_stats['dlq_open'] > 0 ? 'text-rose-600' : 'text-emerald-600' ?>"><?= $init_stats['dlq_open'] ?></span>
                        <span class="text-[11px] font-semibold text-slate-500">Karantina DLQ</span>
                    </div>
                </div>
                <div class="w-9 h-9 rounded-xl bg-white <?= $init_stats['dlq_open'] > 0 ? 'text-rose-600 border-rose-200' : 'text-emerald-600 border-emerald-200' ?> border flex items-center justify-center text-sm">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- NAVIGASI 3 TAB UTAMA + AKSI UTILITAS (BATAS FUNGSI JELAS) -->
    <div class="bg-white rounded-xl p-1.5 border border-slate-200 shadow-2xs flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap gap-1.5">
            <button type="button" onclick="switchIntegrationTab('tab-simulator')" id="btn-tab-simulator" class="int-tab-btn px-3.5 py-2 rounded-lg text-xs font-extrabold transition flex items-center gap-2 bg-slate-900 text-white shadow-2xs cursor-pointer">
                <i class="fa-solid fa-file-import text-sky-400"></i>
                <span>1. Daftar Booking Pre-Advice (EDI)</span>
            </button>
            <button type="button" onclick="switchIntegrationTab('tab-dlq')" id="btn-tab-dlq" class="int-tab-btn px-3.5 py-2 rounded-lg text-xs font-extrabold transition flex items-center gap-2 text-slate-600 hover:bg-slate-100 cursor-pointer">
                <i class="fa-solid fa-triangle-exclamation text-rose-500"></i>
                <span>2. Proteksi Jaringan &amp; Error (DLQ)</span>
                <span id="tabDlqBadge" class="px-1.5 py-0.5 rounded-full text-[10px] bg-rose-100 text-rose-700 font-black"><?= $init_stats['dlq_open'] + $init_stats['dlq_buffered'] ?></span>
            </button>
            <button type="button" onclick="switchIntegrationTab('tab-connectors')" id="btn-tab-connectors" class="int-tab-btn px-3.5 py-2 rounded-lg text-xs font-extrabold transition flex items-center gap-2 text-slate-600 hover:bg-slate-100 cursor-pointer">
                <i class="fa-solid fa-plug-circle-check text-emerald-600"></i>
                <span>3. Koneksi Cloud Odoo &amp; Token API</span>
            </button>
        </div>
    </div>

    <!-- PANEL RESOLUSI ANOMALI & BERITA ACARA SOP (TERLIHAT DI TAB 1 MAUPUN TAB 2) -->
    <div id="anomalyActionCard" class="hidden bg-gradient-to-r from-rose-50 via-amber-50/70 to-white rounded-2xl border-2 border-rose-300 shadow-md p-4 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-rose-200/80 pb-3">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-xl bg-rose-600 text-white flex items-center justify-center text-base shrink-0 shadow-xs animate-pulse">
                    <i class="fa-solid fa-hand"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-black uppercase bg-rose-600 text-white tracking-wider">INTERLOCK AKTIF — TERTAHAN</span>
                        <span id="anomBadgeCode" class="px-2 py-0.5 rounded-md text-[10px] font-mono font-extrabold bg-rose-100 text-rose-800 border border-rose-300">DOC_DO_EXPIRED</span>
                        <span id="anomBadgeAsset" class="text-xs font-mono font-extrabold text-slate-900 bg-white px-2 py-0.5 rounded border border-slate-300">B 1274 TRB • MAEU9180740</span>
                    </div>
                    <h3 id="anomTitleText" class="text-sm sm:text-base font-black text-rose-950 mt-1">Dokumen e-DO Kadaluarsa &amp; Billing PIB Belum Lunas</h3>
                    <p id="anomDescText" class="text-xs text-slate-700 mt-0.5 leading-relaxed">Masa berlaku Electronic Delivery Order telah habis &amp; palang Gate Inbound dikunci otomatis.</p>
                </div>
            </div>
            <button type="button" onclick="document.getElementById('anomalyActionCard').classList.add('hidden')" class="self-end lg:self-start text-slate-400 hover:text-slate-700 text-xs font-bold px-2 py-1 cursor-pointer">
                <i class="fa-solid fa-xmark mr-1"></i>Tutup
            </button>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
            <div class="bg-white rounded-xl p-3.5 border border-rose-200 flex flex-col justify-between gap-2.5 shadow-2xs">
                <div>
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-black uppercase tracking-wider text-rose-700"><i class="fa-solid fa-ban mr-1"></i>OPSI A — SOP PENOLAKAN GATE (TURN-BACK)</span>
                        <span class="text-[10px] font-mono font-bold text-rose-600 bg-rose-50 px-1.5 py-0.5 rounded">Terbitkan BA Tolak</span>
                    </div>
                    <p id="anomSopRejectText" class="text-[11.5px] text-slate-700 mt-1.5 leading-snug">Tolak akses masuk terminal, kunci palang gate, dan arahkan truk putar balik keluar melalui Jalur Darurat Gate.</p>
                </div>
                <button type="button" onclick="executeAnomalyDecision('reject')" class="w-full py-2 px-3 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-xs transition flex items-center justify-center gap-1.5 cursor-pointer shadow-2xs">
                    <i class="fa-solid fa-truck-arrow-right"></i>
                    <span>Tolak &amp; Putar Balik (Cetak Berita Acara Penolakan)</span>
                </button>
            </div>

            <div class="bg-white rounded-xl p-3.5 border border-emerald-200 flex flex-col justify-between gap-2.5 shadow-2xs">
                <div>
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-black uppercase tracking-wider text-emerald-700"><i class="fa-solid fa-screwdriver-wrench mr-1"></i>OPSI B — SOP PENYELESAIAN / KOREKSI &amp; OVERRIDE</span>
                        <span class="text-[10px] font-mono font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded">Klinik Dokumen / VGM</span>
                    </div>
                    <p id="anomSopResolveText" class="text-[11.5px] text-slate-700 mt-1.5 leading-snug">Verifikasi dokumen pengganti / amandemen VGM / pasang segel baru (Reseal), buka interlock, dan lanjutkan proses truk.</p>
                </div>
                <button type="button" onclick="executeAnomalyDecision('resolve')" class="w-full py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-extrabold text-xs transition flex items-center justify-center gap-1.5 cursor-pointer shadow-2xs">
                    <i class="fa-solid fa-circle-check"></i>
                    <span>Atasi Masalah Sesuai SOP &amp; Lanjutkan Operasi</span>
                </button>
            </div>
        </div>
    </div>

    <div id="baSlipCard" class="hidden bg-white rounded-2xl border-2 border-slate-800 shadow-md p-4 space-y-3 text-xs">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-2.5">
            <div class="flex items-center gap-2.5">
                <span id="baSlipIcon" class="w-8 h-8 rounded-xl bg-slate-900 text-white flex items-center justify-center text-sm"><i class="fa-solid fa-file-signature"></i></span>
                <div>
                    <div class="flex items-center gap-2">
                        <span class="text-[10px] font-black uppercase tracking-wider text-slate-500">BERITA ACARA OPERASIONAL GATE &amp; TOS</span>
                        <span id="baSlipNumber" class="font-mono font-black text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded border border-indigo-200">BA-TOLAK/CIDP/20261118/001</span>
                    </div>
                    <h4 id="baSlipDecision" class="text-sm font-black text-slate-900 mt-0.5">DITOLAK &amp; PUTAR BALIK</h4>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" onclick="printCurrentBaSlip()" class="px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-print"></i> Cetak Slip BA (A4)
                </button>
                <button type="button" onclick="document.getElementById('baSlipCard').classList.add('hidden')" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-xs cursor-pointer">
                    Tutup
                </button>
            </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200">
            <div class="min-w-0"><span class="text-[10px] text-slate-400 block">Plat Truk &amp; Pre-Gate</span><strong id="baSlipTruck" class="font-mono text-slate-900 block break-words [overflow-wrap:anywhere]">-</strong></div>
            <div class="min-w-0"><span class="text-[10px] text-slate-400 block">Nomor Kontainer</span><strong id="baSlipContainer" class="font-mono text-indigo-700 block break-words [overflow-wrap:anywhere]">-</strong></div>
            <div class="min-w-0"><span class="text-[10px] text-slate-400 block">Jenis Masalah / Anomali</span><strong id="baSlipAnomaly" class="text-rose-700 block break-words [overflow-wrap:anywhere]">-</strong></div>
            <div class="min-w-0"><span class="text-[10px] text-slate-400 block">Waktu &amp; Otorisasi</span><strong id="baSlipTime" class="text-slate-800 block break-words [overflow-wrap:anywhere]">-</strong></div>
        </div>
        <div class="p-2.5 rounded-xl bg-amber-50/70 border border-amber-200 text-slate-800">
            <span class="font-extrabold text-amber-900">Tindakan SOP yang Dieksekusi: </span>
            <span id="baSlipAction">-</span>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 1: BOOKING PRE-ADVICE EDI & MITIGASI ANOMALI DOKUMEN AWAL       -->
    <!-- =================================================================== -->
    <div id="tab-simulator" class="int-tab-pane space-y-4">

        <!-- RINGKASAN AKTIVITAS TERKINI (STRIP HORIZONTAL 3-KOLOM PENUH) -->
        <div id="intSplitRight" class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-3.5 space-y-2.5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-extrabold text-slate-900">Aktivitas Sistem Terbaru</span>
                    <span id="consoleStatusBadge" class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-slate-100 text-slate-600">STANDBY</span>
                </div>
                <div class="flex items-center gap-2 text-[11px]">
                    <span class="text-slate-500 font-semibold"><i class="fa-solid fa-shield-halved text-orange-500 mr-1"></i>Client: <code id="ovClient" class="text-slate-800 font-bold">-</code></span>
                    <span id="ovIntegrity" class="px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">READY</span>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-2.5 text-xs">
                <div class="p-2.5 rounded-xl bg-sky-50/70 border border-sky-200/80 flex items-start gap-2.5">
                    <span class="w-6 h-6 rounded-lg bg-sky-600 text-white flex items-center justify-center shrink-0 text-[11px]"><i class="fa-solid fa-truck"></i></span>
                    <div class="min-w-0">
                        <div class="text-[10px] font-extrabold uppercase text-sky-800">Pergerakan Fisik</div>
                        <div id="tfPhysical" class="text-slate-700 text-[11px] mt-0.5 leading-snug">Siap memproses event gate atau yard.</div>
                    </div>
                </div>

                <div class="p-2.5 rounded-xl bg-indigo-50/70 border border-indigo-200/80 flex items-start gap-2.5">
                    <span class="w-6 h-6 rounded-lg bg-indigo-600 text-white flex items-center justify-center shrink-0 text-[11px]"><i class="fa-solid fa-database"></i></span>
                    <div class="min-w-0">
                        <div class="text-[10px] font-extrabold uppercase text-indigo-800">Sinkron Data &amp; Dokumen</div>
                        <div id="tfInformation" class="text-slate-700 text-[11px] mt-0.5 leading-snug">Menunggu scan atau trigger operasi.</div>
                    </div>
                </div>

                <div class="p-2.5 rounded-xl bg-emerald-50/70 border border-emerald-200/80 flex items-start gap-2.5">
                    <span class="w-6 h-6 rounded-lg bg-emerald-600 text-white flex items-center justify-center shrink-0 text-[11px]"><i class="fa-solid fa-receipt"></i></span>
                    <div class="min-w-0">
                        <div class="text-[10px] font-extrabold uppercase text-emerald-800">Tagihan / Billing</div>
                        <div id="tfFinancial" class="text-slate-700 text-[11px] mt-0.5 leading-snug">Invoice otomatis dicatat sesuai layanan.</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- TABEL ANTREAN PRE-ADVICE (LEBAR PENUH 100%, BEBAS TERPOTONG) -->
        <div id="intSplitLeft" class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2.5 border-b border-slate-100 pb-3">
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-sm font-extrabold text-slate-900">Antrean Pre-Advice &amp; Anomali</h2>
                    <button type="button" onclick="document.getElementById('preadviceFilterStatus').value='PICKUP_FIFO'; document.getElementById('preadviceLimitSelect').value='50'; loadPreadviceTable();" class="px-2.5 py-0.5 rounded-full bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 text-[10.5px] font-extrabold cursor-pointer transition inline-flex items-center gap-1" title="Lihat 50 Pre-Advice Truk Kosong Penjemput Kontainer Yard (FIFO Terlama, termasuk Full Reefer)">
                        <i class="fa-solid fa-truck-ramp-box text-[10px] text-indigo-600"></i>
                        <span>Jemput Lapangan (FIFO): <strong id="kpiPickupFifoCount"><?= (int)($init_stats['pickup_fifo_count'] ?? 0) ?></strong>/50</span>
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <select id="preadviceFilterStatus" onchange="loadPreadviceTable()" class="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-bold bg-slate-50 cursor-pointer">
                        <option value="ALL">Semua Status</option>
                        <option value="SCHEDULED" selected>Di Luar &amp; Hold Gate</option>
                        <option value="PICKUP_FIFO">🚛 Truk Kosong Ambil Lapangan (Pick-Up FIFO)</option>
                        <option value="REEFER">❄️ Khusus Kontainer Reefer</option>
                        <option value="ANOMALY">⚠️ Data Anomali</option>
                        <option value="HOLD_ANOMALY">🚨 Sedang Ditahan (Hold Gate)</option>
                        <option value="REJECTED">🚫 Ditolak (Putar Balik)</option>
                        <option value="ARRIVED">✅ Sudah Masuk Gate</option>
                    </select>
                    <input type="text" id="preadviceSearch" oninput="renderPreadviceFiltered()" placeholder="Cari plat / box / anomali..." class="w-36 sm:w-44 px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs bg-slate-50 focus:bg-white focus:outline-none">
                    <select id="preadviceLimitSelect" onchange="renderPreadviceFiltered()" class="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs font-bold bg-slate-50 text-slate-700 cursor-pointer">
                        <option value="all" selected>Semua Data (300+)</option>
                        <option value="10">Tampil: 10</option>
                        <option value="25">Tampil: 25</option>
                        <option value="50">Tampil: 50</option>
                        <option value="100">Tampil: 100</option>
                    </select>
                    <button type="button" onclick="exportPreadviceCsv()" class="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-xs font-bold cursor-pointer flex items-center gap-1" title="Unduh Laporan Pre-Advice (Excel CSV)">
                        <i class="fa-solid fa-file-excel"></i><span>Excel</span>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs" id="preadviceTable" data-cidp-grid="1" data-grid-limit="10">
                    <thead>
                        <tr class="bg-slate-50 text-slate-500 uppercase text-[10px] font-extrabold border-b border-slate-200">
                            <th class="py-2 px-2.5 text-center w-10">No</th>
                            <th class="py-2 px-3">Truk &amp; Kode</th>
                            <th class="py-2 px-3">Kontainer &amp; Pelayaran</th>
                            <th class="py-2 px-3">Kondisi Dokumen / Fisik</th>
                            <th class="py-2 px-3">Blok Tujuan</th>
                            <th class="py-2 px-3">Status</th>
                            <th class="py-2 px-3 whitespace-nowrap">Waktu Aksi (WIB)</th>
                            <th class="py-2 px-3 text-right whitespace-nowrap">Aksi &amp; SOP</th>
                        </tr>
                    </thead>
                    <tbody id="preadviceTableBody" class="divide-y divide-slate-100">
                        <tr data-empty-row><td colspan="8" class="py-6 text-center text-slate-400">Memuat antrean...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 2: ANTREAN ERROR (DLQ), SURGE BUFFER & BCP FAILOVER             -->
    <!-- =================================================================== -->
    <div id="tab-dlq" class="int-tab-pane hidden space-y-4">
        <!-- Ketahanan & BCP Failover Strip (Ringkas Port-TOS) -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="bg-white rounded-xl border border-slate-200 p-3 shadow-2xs flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Status Kontingensi (BCP)</div>
                    <div id="bcpModeBadge" class="text-xs font-black mt-0.5 <?= !empty($bcp_state['failover_active']) ? 'text-amber-600' : 'text-emerald-700' ?>">
                        <?= !empty($bcp_state['failover_active']) ? 'BCP EDGE BUFFER' : 'PRIMARY ONLINE' ?>
                    </div>
                </div>
                <div class="w-8 h-8 rounded-lg bg-slate-50 border border-slate-200 text-slate-700 flex items-center justify-center text-xs"><i class="fa-solid fa-server"></i></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 p-3 shadow-2xs flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Buffer Lonjakan (Surge)</div>
                    <div class="text-xs font-black mt-0.5 text-[#0170b9]"><span id="bcpBufferedCount"><?= $init_stats['dlq_buffered'] ?></span> Antrean Aman</div>
                </div>
                <div class="w-8 h-8 rounded-lg bg-blue-50 border border-blue-200 text-[#0170b9] flex items-center justify-center text-xs"><i class="fa-solid fa-layer-group"></i></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 p-3 shadow-2xs flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Kehilangan Data (RPO)</div>
                    <div class="text-xs font-black mt-0.5 text-emerald-700">0 Data (Zero Loss)</div>
                </div>
                <div class="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center text-xs"><i class="fa-solid fa-database"></i></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 p-3 shadow-2xs flex items-center justify-between">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Waktu Pulih (RTO &amp; ATS)</div>
                    <div class="text-xs font-black mt-0.5 text-indigo-700">&lt; 10 Detik</div>
                </div>
                <div class="w-8 h-8 rounded-lg bg-indigo-50 border border-indigo-200 text-indigo-600 flex items-center justify-center text-xs"><i class="fa-solid fa-bolt"></i></div>
            </div>
        </div>

        <!-- PANEL UJI SIMULASI ERROR, KEAMANAN API & KETAHANAN JARINGAN (BCP) -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                <div class="flex items-center gap-2">
                    <span class="w-7 h-7 rounded-lg bg-rose-50 border border-rose-200 text-rose-600 flex items-center justify-center text-xs">
                        <i class="fa-solid fa-flask-vial"></i>
                    </span>
                    <div>
                        <h2 class="text-sm font-extrabold text-slate-900">Uji Simulasi Error, Keamanan &amp; Gangguan Jaringan</h2>
                        <p class="text-[11px] text-slate-500">Uji penahanan interlock, enkripsi OAuth2/HMAC, lonjakan trafik, dan pemulihan buffer BCP (0% data hilang)</p>
                    </div>
                </div>
                <span id="simTestStatusBadge" class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold bg-slate-100 text-slate-700 border border-slate-200">SIAP DIUJI</span>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 text-xs">
                <!-- 1. Simulasi Gangguan Jaringan & BCP Failover -->
                <div class="p-3 rounded-xl bg-slate-50/80 border border-slate-200 flex flex-col justify-between gap-2.5">
                    <div>
                        <div class="text-[10px] font-black uppercase tracking-wider text-slate-600 mb-2">
                            <i class="fa-solid fa-network-wired text-[#0170b9] mr-1"></i>1. Mode Jaringan &amp; Edge Buffer BCP
                        </div>
                        <div class="grid grid-cols-3 gap-1.5">
                            <button type="button" id="netBtn-ONLINE" onclick="setNetworkSimMode('ONLINE', this)" class="net-mode-btn py-1.5 px-2 rounded-lg text-[10.5px] font-bold border transition cursor-pointer <?= $net_sim_mode === 'ONLINE' ? 'bg-emerald-600 text-white border-emerald-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' ?>">
                                Normal Online
                            </button>
                            <button type="button" id="netBtn-SERVER_LAG" onclick="setNetworkSimMode('SERVER_LAG', this)" class="net-mode-btn py-1.5 px-2 rounded-lg text-[10.5px] font-bold border transition cursor-pointer <?= $net_sim_mode === 'SERVER_LAG' ? 'bg-amber-500 text-white border-amber-500 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' ?>">
                                Simulasi Lag
                            </button>
                            <button type="button" id="netBtn-SERVER_OFFLINE" onclick="setNetworkSimMode('SERVER_OFFLINE', this)" class="net-mode-btn py-1.5 px-2 rounded-lg text-[10.5px] font-bold border transition cursor-pointer <?= $net_sim_mode === 'SERVER_OFFLINE' ? 'bg-rose-600 text-white border-rose-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' ?>">
                                Server Offline
                            </button>
                        </div>
                    </div>
                    <button type="button" onclick="flushBcpRecovery(this)" class="w-full py-2 px-3 rounded-xl bg-slate-900 hover:bg-[#004b87] text-white font-extrabold text-[11px] transition flex items-center justify-center gap-1.5 cursor-pointer">
                        <i class="fa-solid fa-cloud-arrow-up text-emerald-400"></i>
                        <span>Pulihkan Koneksi &amp; Replay Buffer (RPO=0)</span>
                    </button>
                </div>

                <!-- 2. Uji Keamanan API, Surge & Fault Gateway -->
                <div class="p-3 rounded-xl bg-slate-50/80 border border-slate-200 space-y-2">
                    <div class="text-[10px] font-black uppercase tracking-wider text-slate-600">
                        <i class="fa-solid fa-shield-halved text-orange-600 mr-1"></i>2. Injeksi Error Jaringan &amp; Keamanan API
                    </div>
                    <div class="grid grid-cols-2 gap-1.5">
                        <button type="button" onclick="runSimScenario('send_unregistered', 'Uji Truk Tak Terdaftar', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-rose-50 text-slate-800 hover:text-rose-700 border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-truck-xmark text-rose-500 mr-1"></i>Truk Ilegal (DLQ)
                        </button>
                        <button type="button" onclick="runSimScenario('tamper_test', 'Uji Tamper HMAC 401', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-rose-50 text-slate-800 hover:text-rose-700 border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-file-shield text-rose-600 mr-1"></i>Tamper HMAC (401)
                        </button>
                        <button type="button" onclick="runSimScenario('scope_violation_test', 'Uji Scope JWT 403', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-amber-50 text-slate-800 hover:text-amber-800 border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-user-lock text-amber-600 mr-1"></i>Scope Salah (403)
                        </button>
                        <button type="button" onclick="runSimScenario('surge_test', 'Uji Surge 12 Req', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-sky-50 text-slate-800 hover:text-[#0170b9] border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-bolt text-[#0170b9] mr-1"></i>Surge 12 Req
                        </button>
                        <button type="button" onclick="runFaultSim('TIMEOUT_CEISA', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-amber-50 text-slate-800 hover:text-amber-800 border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-hourglass-end text-amber-600 mr-1"></i>Timeout 504 CEISA
                        </button>
                        <button type="button" onclick="runFaultSim('DUPLICATE_PACKET', this)" class="py-1.5 px-2 rounded-lg bg-white hover:bg-indigo-50 text-slate-800 hover:text-indigo-700 border border-slate-200 text-[10.5px] font-bold transition cursor-pointer text-left truncate">
                            <i class="fa-solid fa-clone text-indigo-600 mr-1"></i>Paket Ganda
                        </button>
                    </div>
                </div>

                <!-- 3. Uji 6 Skenario Interlock Anomali Lapangan -->
                <div class="p-3 rounded-xl bg-slate-50/80 border border-slate-200 flex flex-col justify-between gap-2.5">
                    <div>
                        <div class="text-[10px] font-black uppercase tracking-wider text-slate-600 mb-2">
                            <i class="fa-solid fa-triangle-exclamation text-rose-600 mr-1"></i>3. Uji Interlock Anomali &amp; SOP BA
                        </div>
                        <select id="simAnomalyTypeSelect" class="w-full px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 text-[11px] font-bold text-slate-800 cursor-pointer">
                            <option value="doc_expired">DOC_DO_EXPIRED — e-DO Kadaluarsa (Gate-In)</option>
                            <option value="vgm_overweight">VGM_OVERWEIGHT — Timbangan 80T Overweight</option>
                            <option value="seal_tampered">SEAL_TAMPERED — Segel Pelayaran Rusak / Putus</option>
                            <option value="customs_mismatch">CUSTOMS_DOC_MISMATCH — BC 2.3 Tak Sinkron CEISA</option>
                            <option value="ocr_checkdigit">OCR_CHECKDIGIT_ERROR — Check Digit ISO Salah</option>
                            <option value="gate_out_unpaid">GATE_OUT_INTERLOCK_BLOCK — Tagihan / SPPB Kurang</option>
                        </select>
                    </div>
                    <button type="button" onclick="triggerSelectedAnomalyScenario(this)" class="w-full py-2 px-3 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-[11px] transition flex items-center justify-center gap-1.5 cursor-pointer shadow-2xs">
                        <i class="fa-solid fa-play"></i>
                        <span>Picu Simulasi Anomali &amp; Lihat SOP</span>
                    </button>
                </div>
            </div>

            <div id="simLastOutcomeBanner" class="hidden rounded-xl border p-2.5 text-[11.5px] font-semibold flex flex-wrap items-center justify-between gap-2"></div>

            <details class="border-t border-slate-100 pt-2">
                <summary class="text-[11px] font-bold text-slate-400 hover:text-slate-700 cursor-pointer select-none">Lihat Log JSON Respons Pengujian Terbaru (Teknis)</summary>
                <pre id="liveJsonConsole" class="mt-2 bg-slate-900 text-emerald-300 font-mono text-[10.5px] p-3 rounded-xl overflow-x-auto max-h-52">{ "status": "Siap menjalankan uji simulasi error, keamanan HMAC/OAuth2, dan pemulihan BCP." }</pre>
            </details>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                <div>
                    <h2 class="text-sm font-extrabold text-slate-900">Antrean Error (DLQ) &amp; Edge Buffer</h2>
                </div>
                <div class="flex items-center gap-2">
                    <select id="dlqLimitSelect" data-limit-target="#dlqTable" data-observe-body="1" class="px-2.5 py-1.5 rounded-lg bg-slate-50 border border-slate-200 text-xs font-bold text-slate-700 cursor-pointer">
                        <option value="10" selected>Tampil: 10</option>
                        <option value="25">Tampil: 25</option>
                        <option value="50">Tampil: 50</option>
                        <option value="all">Semua</option>
                    </select>
                    <button type="button" onclick="retryAllFailedIntegrations(this)" class="px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer inline-flex items-center gap-1">
                        <i class="ti ti-refresh text-xs"></i> Coba Ulang Semua Gagal
                    </button>
                    <button type="button" onclick="loadDlqTable()" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold cursor-pointer">
                        <i class="fa-solid fa-rotate mr-1"></i> Muat Ulang
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs" id="dlqTable" data-cidp-grid="1" data-grid-limit="10">
                    <thead>
                        <tr class="bg-slate-50 text-slate-500 uppercase text-[10px] font-extrabold border-b border-slate-200">
                            <th class="py-2.5 px-2.5 text-center w-10">No</th>
                            <th class="py-2.5 px-3">Waktu</th>
                            <th class="py-2.5 px-3">Event</th>
                            <th class="py-2.5 px-3">Sumber</th>
                            <th class="py-2.5 px-3">Penyebab</th>
                            <th class="py-2.5 px-3">Status</th>
                            <th class="py-2.5 px-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="dlqTableBody" class="divide-y divide-slate-100">
                        <tr data-empty-row><td colspan="7" class="py-6 text-center text-slate-400">Memuat data error...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 3: KONEKSI EKSTERNAL (ODOO CLOUD & API ACCESS)                  -->
    <!-- =================================================================== -->
    <div id="tab-connectors" class="int-tab-pane hidden space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">

            <!-- Kartu 1: Cloud ERP Odoo -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center">
                            <i class="ti ti-cloud-upload text-lg"></i>
                        </div>
                        <div>
                            <h2 class="text-sm font-extrabold text-slate-900">Cloud ERP Odoo (Sinkron 2-Arah Otomatis)</h2>
                            <p class="text-[11px] font-mono text-slate-400">conclusion-intermodal-dry-port.odoo.com</p>
                        </div>
                    </div>
                    <?php
                    $oSt = $odooMeta['status'] ?? 'UNKNOWN';
                    $oStCls = $oSt === 'CONNECTED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : ($oSt === 'DEGRADED' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-rose-50 text-rose-700 border-rose-200');
                    ?>
                    <span id="odooCardStatusBadge" class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border <?= $oStCls ?>"><?= htmlspecialchars($oSt) ?></span>
                </div>

                <div class="grid grid-cols-3 gap-2 text-[11px] bg-slate-50 border border-slate-200/80 rounded-xl p-2.5">
                    <div>
                        <span class="text-slate-400 block text-[10px]">Sinkron Terakhir</span>
                        <strong id="odooCardLastSync" class="font-mono text-slate-800"><?= !empty($odooMeta['last_sync_at']) ? htmlspecialchars($odooMeta['last_sync_at']) : '-' ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block text-[10px]">Latensi / Gagal</span>
                        <strong id="odooCardLatency" class="font-mono text-slate-800"><?= (int)($odooMeta['latency_ms'] ?? 0) ?> ms &bull; <?= $odooFailedCnt ?> gagal</strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block text-[10px]">Pesan Status</span>
                        <strong id="odooCardErrorTxt" class="text-slate-700 truncate block" title="<?= htmlspecialchars($odooMeta['last_error'] ?? '') ?>"><?= !empty($odooMeta['last_error']) ? htmlspecialchars($odooMeta['last_error']) : 'Sinkronisasi 2-arah normal' ?></strong>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <button type="button" onclick="callOdooApi('test_connection')" class="px-3 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer">
                        <i class="fa-solid fa-plug mr-1"></i> Cek Koneksi
                    </button>
                    <button type="button" onclick="callOdooApi('get_invoices')" class="px-3 py-2 rounded-xl bg-sky-600 hover:bg-sky-500 text-white text-xs font-bold cursor-pointer">
                        <i class="fa-solid fa-file-invoice-dollar mr-1"></i> Tarik Invoice
                    </button>
                    <button type="button" onclick="callOdooApi('retry_sync')" class="px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold cursor-pointer">
                        <i class="fa-solid fa-rotate mr-1"></i> Coba Ulang &amp; Sync 2-Arah
                    </button>
                </div>

                <pre id="odooJsonOutput" class="bg-slate-900 text-emerald-300 font-mono text-[11px] p-3 rounded-xl overflow-x-auto max-h-64">{ "status": "Sinkronisasi 2-arah otomatis aktif. Klik tombol untuk diagnosa manual." }</pre>
            </div>

            <!-- Kartu 2: Token OAuth 2.0 Perangkat -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 space-y-3">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-indigo-50 border border-indigo-200 text-indigo-600 flex items-center justify-center">
                            <i class="fa-solid fa-key"></i>
                        </div>
                        <div>
                            <h2 class="text-sm font-extrabold text-slate-900">Akses Perangkat (OAuth 2.0)</h2>
                            <p class="text-[11px] text-slate-500">Manajemen izin akses sensor gerbang &amp; yard</p>
                        </div>
                    </div>
                    <span id="jwtExpiryBadge" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Siap</span>
                </div>

                <div class="flex flex-wrap gap-2">
                    <select id="oauthClientSelect" class="flex-1 min-w-[200px] px-3 py-2 rounded-xl border border-slate-200 text-xs font-bold bg-slate-50">
                        <?php foreach ($oauth_clients as $cid => $cl): ?>
                            <option value="<?= htmlspecialchars($cid) ?>"><?= htmlspecialchars($cl['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" onclick="requestOAuthToken()" class="px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold cursor-pointer">
                        Buat Token Baru
                    </button>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-[11px]" id="oauthClientsTable">
                        <thead>
                            <tr class="bg-slate-50 text-slate-500 uppercase text-[10px] font-extrabold border-b border-slate-200">
                                <th class="py-2 px-2 text-center w-8">No</th>
                                <th class="py-2 px-2.5">Perangkat</th>
                                <th class="py-2 px-2.5">Izin Akses</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php $o_idx = 0; foreach ($oauth_clients as $cid => $cl): $o_idx++; ?>
                                <tr>
                                    <td class="py-2 px-2 text-center font-mono text-slate-400"><?= $o_idx ?></td>
                                    <td class="py-2 px-2.5 font-bold text-slate-800"><?= htmlspecialchars($cl['name']) ?><div class="text-[10px] font-mono text-slate-400"><?= htmlspecialchars($cid) ?></div></td>
                                    <td class="py-2 px-2.5">
                                        <div class="flex flex-wrap gap-1">
                                            <?php foreach ($cl['scopes'] as $sc): ?>
                                                <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[10px]"><?= htmlspecialchars($sc) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <details class="pt-1 border-t border-slate-100">
                    <summary class="text-[11px] font-bold text-slate-400 hover:text-slate-700 cursor-pointer select-none">Lihat Bearer Token &amp; Klaim JWT</summary>
                    <div class="mt-2 space-y-2">
                        <textarea id="jwtTokenOutput" rows="2" readonly class="w-full bg-slate-900 text-amber-300 font-mono text-[10px] p-2 rounded-lg"></textarea>
                        <pre id="jwtClaimsOutput" class="bg-slate-900 text-sky-200 font-mono text-[10px] p-2.5 rounded-lg overflow-x-auto max-h-36">{}</pre>
                    </div>
                </details>
            </div>
        </div>
    </div>

</div>

<!-- MODAL 2: TIKET BARCODE & QR GATE PASS RESMI (SCANNABLE CODE-128 + QR) -->
<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script src="assets/vendor/qrcode.min.js"></script>
<div id="barcodeTicketModal" class="hidden fixed inset-0 z-50 bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-5 shadow-xl border border-slate-200 space-y-3.5 text-center">
        <div class="flex items-center justify-between border-b border-slate-100 pb-2.5 text-left">
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="text-[10px] font-extrabold uppercase text-sky-600">Gate Pass</span>
                    <span id="btCycleLockBadge" class="px-2 py-0.5 rounded-full text-[9.5px] font-extrabold bg-emerald-50 text-emerald-700 border border-emerald-200">SIKLUS #1 • SIAP SCAN</span>
                </div>
                <h3 id="btCode" class="text-base font-black text-slate-900 font-mono mt-0.5">PG-261025-001</h3>
            </div>
            <button type="button" onclick="document.getElementById('barcodeTicketModal').classList.add('hidden')" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>

        <div class="bg-slate-50 border-2 border-dashed border-slate-300 rounded-xl p-3.5 space-y-2.5">
            <div class="flex flex-col sm:flex-row items-center justify-center gap-3">
                <div class="bg-white p-2 rounded-lg border border-slate-200 flex-1 flex flex-col items-center justify-center overflow-hidden">
                    <svg id="btBarcodeSvg" class="max-w-full h-16"></svg>
                </div>
                <div class="bg-white p-2 rounded-lg border border-slate-200 shrink-0 flex flex-col items-center justify-center">
                    <div id="btQrBox" class="w-[78px] h-[78px] flex items-center justify-center"></div>
                </div>
            </div>
            <div id="btBarcodeText" class="font-mono text-xs font-black tracking-[0.2em] text-slate-900"></div>
            <div id="btRfidText" class="text-[10px] font-mono text-slate-500"></div>
            <p class="text-[10px] text-slate-500 leading-snug">
                Tiket Gate Pass diterbitkan setelah dokumen Pre-Advice valid. Langsung pindai barcode tiket ini melalui <strong>Kamera Scan Gate (Tahap 2)</strong> saat armada tiba di gerbang, lalu pantau perjalanan di <strong>Milestone Truk</strong>.
            </p>
        </div>

        <div class="grid grid-cols-2 gap-2 text-left text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
            <div><span class="text-slate-400 block text-[10px]">Plat Truk</span><strong id="btPlate" class="font-mono"></strong></div>
            <div><span class="text-slate-400 block text-[10px]">Kontainer</span><strong id="btContainer" class="font-mono text-indigo-700"></strong></div>
            <div><span class="text-slate-400 block text-[10px]">Supir</span><strong id="btDriver"></strong></div>
            <div><span class="text-slate-400 block text-[10px]">Tujuan</span><strong id="btBlock"></strong></div>
        </div>

        <div class="flex flex-wrap items-center gap-2 pt-1">
            <button type="button" onclick="printCurrentBarcodeTicket()" class="py-2 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-extrabold cursor-pointer inline-flex items-center gap-1.5" title="Cetak Tiket Pre-Gate & e-Pass Resmi"><i class="fa-solid fa-print"></i><span>Cetak</span></button>
            <button type="button" onclick="downloadCurrentBarcodePng()" class="py-2 px-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-300 text-xs font-extrabold cursor-pointer inline-flex items-center gap-1.5" title="Unduh QR Gate Pass (PNG) untuk uji scan kamera / upload"><i class="fa-solid fa-download"></i><span>PNG</span></button>
            <a id="btTriggerGateBtn" href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="flex-1 py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5">
                <i class="fa-solid fa-camera"></i><span>Scan Gate-In Sekarang &rarr;</span>
            </a>
        </div>
    </div>
</div>

<script>
let allPreadviceRows = [];
let activeAnomalyCtx = null;

function focusInlinePreAdviceForm() {
    switchIntegrationTab('tab-simulator');
    const el = document.getElementById('paFlowDir');
    if (el) {
        const card = el.closest('.bg-white');
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.classList.add('ring-2', 'ring-[#0170b9]');
            setTimeout(() => card.classList.remove('ring-2', 'ring-[#0170b9]'), 1800);
        }
        el.focus();
    }
}

function switchIntegrationTab(tabId) {
    if (tabId === 'tab-oauth' || tabId === 'tab-odoo') tabId = 'tab-connectors';
    document.querySelectorAll('.int-tab-pane').forEach(el => el.classList.add('hidden'));
    document.getElementById(tabId)?.classList.remove('hidden');
    document.querySelectorAll('.int-tab-btn').forEach(btn => {
        btn.classList.remove('bg-slate-900', 'text-white', 'shadow-2xs');
        btn.classList.add('text-slate-600', 'hover:bg-slate-100');
    });
    const activeBtn = document.getElementById('btn-' + tabId);
    if (activeBtn) {
        activeBtn.classList.remove('text-slate-600', 'hover:bg-slate-100');
        activeBtn.classList.add('bg-slate-900', 'text-white', 'shadow-2xs');
    }
    if (tabId === 'tab-dlq') loadDlqTable();
}

function showAnomalyActionCard(anom, dlqId = 0) {
    if (!anom) return;
    activeAnomalyCtx = {
        dlq_id: dlqId || anom.dlq_id || 0,
        pre_gate_code: anom.pre_gate_code || '',
        anomaly_code: anom.anomaly_code || 'OPERATIONAL_EXCEPTION',
        container_number: anom.container_number || '',
        truck_plate: anom.truck_plate || ''
    };
    const card = document.getElementById('anomalyActionCard');
    const slipCard = document.getElementById('baSlipCard');
    if (slipCard) slipCard.classList.add('hidden');
    if (!card) return;

    document.getElementById('anomBadgeCode').textContent = anom.anomaly_code || 'ANOMALY';
    document.getElementById('anomBadgeAsset').textContent = `${anom.truck_plate || '-'} • ${anom.container_number || '-'} (${anom.pre_gate_code || 'GATE'})`;
    document.getElementById('anomTitleText').textContent = anom.anomaly_title || 'Ketidakcocokan Dokumen / Fisik Terdeteksi';
    document.getElementById('anomDescText').textContent = anom.anomaly_notes || 'Interlock mengunci proses untuk mencegah data tidak valid masuk ke yard.';
    document.getElementById('anomSopRejectText').textContent = anom.sop_reject || 'Tolak akses masuk terminal, kunci palang gate, dan arahkan truk putar balik keluar melalui Jalur Darurat Gate.';
    document.getElementById('anomSopResolveText').textContent = anom.sop_resolve || 'Verifikasi dokumen pengganti / amandemen VGM / pasang segel baru (Reseal), buka interlock, dan lanjutkan proses truk.';

    card.classList.remove('hidden');
    card.scrollIntoView({ behavior: 'auto', block: 'nearest' });
}

function openAnomalyFromRow(encodedJson) {
    try {
        const r = JSON.parse(decodeURIComponent(encodedJson));
        showAnomalyActionCard(r, 0);
    } catch (e) {}
}

function showBaSlipCard(slip, isResolve = false) {
    if (!slip) return;
    window.__cidpLastBaSlip = slip;
    const card = document.getElementById('baSlipCard');
    if (!card) return;
    document.getElementById('baSlipNumber').textContent = slip.ba_number || '-';
    const decEl = document.getElementById('baSlipDecision');
    decEl.textContent = slip.decision_label || '-';
    decEl.className = 'text-sm font-black mt-0.5 ' + (isResolve ? 'text-emerald-700' : 'text-rose-700');
    const iconEl = document.getElementById('baSlipIcon');
    if (iconEl) {
        iconEl.className = 'w-8 h-8 rounded-xl text-white flex items-center justify-center text-sm ' + (isResolve ? 'bg-emerald-600' : 'bg-rose-600');
        iconEl.innerHTML = isResolve ? '<i class="fa-solid fa-file-circle-check"></i>' : '<i class="fa-solid fa-file-circle-xmark"></i>';
    }
    document.getElementById('baSlipTruck').textContent = `${slip.truck_plate || '-'} (${slip.pre_gate_code || '-'})`;
    document.getElementById('baSlipContainer').textContent = slip.container_number || '-';
    document.getElementById('baSlipAnomaly').textContent = `${slip.anomaly_code || '-'} — ${slip.anomaly_title || ''}`;
    document.getElementById('baSlipTime').textContent = `${slip.timestamp || '-'} • ${slip.officer || 'Supervisor TOC'}`;
    document.getElementById('baSlipAction').textContent = slip.action_taken || '-';
    card.classList.remove('hidden');
    card.scrollIntoView({ behavior: 'auto', block: 'nearest' });
}

function printCurrentBaSlip(customSlip = null) {
    const s = customSlip || window.__cidpLastBaSlip;
    if (!s) {
        if (window.cidpToast) window.cidpToast('Slip Belum Ada', 'Jalankan SOP Penolakan/Penyelesaian terlebih dahulu.', 'warning');
        return;
    }
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printBeritaAcaraSop === 'function') {
        CIDPPrint.printBeritaAcaraSop(s);
    } else if (s.ba_number) {
        window.open('document.php?type=ba_sop&ba=' + encodeURIComponent(s.ba_number), '_blank');
    }
}

function printDlqBaSlip(encodedJson) {
    try {
        const x = JSON.parse(decodeURIComponent(encodedJson));
        printCurrentBaSlip({
            ba_number: x.ba_number || ('BA-DLQ/' + (x.id || '01')),
            decision_label: x.status === 'RESOLVED' ? 'DISELESAIKAN / OVERRIDE SESUAI SOP (CLEARED TO PROCEED)' : 'DITOLAK & PUTAR BALIK (TURN-BACK GATE)',
            timestamp: x.resolved_at || x.created_at || '-',
            pre_gate_code: x.pre_gate_code || '-',
            truck_plate: x.truck_plate || '-',
            container_number: x.container_number || '-',
            driver_name: 'Pengemudi Ekspedisi',
            company: x.source_device || 'Transporter CIDP',
            anomaly_code: x.anomaly_code || x.event_type || 'INTEGRATION_EXCEPTION',
            anomaly_title: x.anomaly_title || x.human_reason || '-',
            action_taken: x.resolution_notes || x.human_reason || '-',
            officer: 'Supervisor Gate & Klinik Dokumen TOC CIDP'
        });
    } catch (_) {}
}

function printCurrentBarcodeTicket() {
    const r = window.__cidpLastBarcodeTicket;
    if (!r) return;
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printPreGateTicket === 'function') {
        CIDPPrint.printPreGateTicket(r);
    } else {
        window.open('document.php?type=gate_pass&plate=' + encodeURIComponent(r.truck_plate || '') + '&container=' + encodeURIComponent(r.container_number || ''), '_blank');
    }
}

function updateLiveConsole(data, label = 'DONE') {
    const badge = document.getElementById('consoleStatusBadge');
    const pre   = document.getElementById('liveJsonConsole');
    if (pre) pre.textContent = JSON.stringify(data, null, 2);

    let resObj = data?.result || data;
    if (Array.isArray(data?.steps) && data.steps.length > 0) {
        const lastStep = data.steps[data.steps.length - 1];
        resObj = lastStep?.result || lastStep;
    }

    const ok = Boolean(data?.success && (resObj?.success !== false));
    if (badge) {
        badge.textContent = ok ? (label + ' • SUKSES') : (label + ' • INTERLOCK / DITOLAK');
        badge.className = ok
            ? 'px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-50 text-emerald-700 border border-emerald-200'
            : 'px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-rose-50 text-rose-700 border border-rose-200';
    }

    if (resObj?.oauth_verified) {
        document.getElementById('ovClient').textContent = resObj.oauth_verified.client_id || '-';
        document.getElementById('ovIntegrity').textContent = resObj.oauth_verified.integrity_check || 'VALID';
        document.getElementById('ovIntegrity').className = 'px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
    } else if (resObj?.oauth_error) {
        document.getElementById('ovIntegrity').textContent = resObj.oauth_error.toUpperCase();
        document.getElementById('ovIntegrity').className = 'px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-rose-50 text-rose-700 border border-rose-200';
    }

    if (resObj?.tri_flow) {
        document.getElementById('tfPhysical').textContent = resObj.tri_flow.physical || '-';
        document.getElementById('tfInformation').textContent = resObj.tri_flow.information || '-';
        document.getElementById('tfFinancial').textContent = resObj.tri_flow.financial || '-';
    } else if (data?.tri_flow) {
        document.getElementById('tfPhysical').textContent = data.tri_flow.physical || '-';
        document.getElementById('tfInformation').textContent = data.tri_flow.information || '-';
        document.getElementById('tfFinancial').textContent = data.tri_flow.financial || '-';
    } else if (resObj?.error || data?.error) {
        document.getElementById('tfPhysical').textContent = 'Interlock aktif: Palang / Alat Berat dikunci otomatis.';
        document.getElementById('tfInformation').textContent = resObj?.error || data?.error;
        document.getElementById('tfFinancial').textContent = 'Ditahan di Antrean Resolusi Masalah (DLQ); pilih SOP Tolak atau Override.';
    }

    if (resObj?.anomaly) {
        showAnomalyActionCard(resObj.anomaly, resObj.dlq_id || 0);
    }
}

function resolveBtnArg(explicitBtn) {
    if (explicitBtn && explicitBtn.nodeType === 1) return explicitBtn;
    try {
        const ev = window.event;
        if (ev && ev.target && typeof ev.target.closest === 'function') {
            return ev.target.closest('button');
        }
    } catch (_) {}
    return null;
}

async function withBtnLoading(explicitBtn, loadingText, asyncFn) {
    const btn = resolveBtnArg(explicitBtn);
    if (btn && btn.dataset.cidpBusy === '1') return;
    let origHtml = '';
    if (btn) {
        origHtml = btn.innerHTML;
        btn.dataset.cidpBusy = '1';
        btn.disabled = true;
        btn.classList.add('opacity-75', 'pointer-events-none');
        const rect = btn.getBoundingClientRect ? btn.getBoundingClientRect() : { width: 100 };
        btn.innerHTML = rect.width > 95 && loadingText
            ? `<i class="fa-solid fa-spinner fa-spin mr-1"></i><span>${loadingText}</span>`
            : '<i class="fa-solid fa-spinner fa-spin"></i>';
    }
    try {
        return await asyncFn();
    } finally {
        if (btn && btn.dataset.cidpBusy === '1') {
            btn.disabled = false;
            btn.classList.remove('opacity-75', 'pointer-events-none');
            btn.innerHTML = origHtml;
            delete btn.dataset.cidpBusy;
        }
    }
}

function applyIntegrationStatsData(d) {
    if (!d) return;
    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    setTxt('kpiOutsideScheduled', d.outside_scheduled);
    setTxt('kpiArrived', d.arrived);
    setTxt('kpiInYard', d.containers_in_yard);
    if (d.pickup_fifo_count !== undefined) setTxt('kpiPickupFifoCount', d.pickup_fifo_count);
    setTxt('kpiEventsLogged', d.events_logged);
    setTxt('kpiDlqOpen', d.dlq_open);
    const totalQueue = (d.dlq_open || 0) + (d.dlq_buffered || 0);
    setTxt('tabDlqBadge', totalQueue);
    setTxt('manBufferCount', totalQueue);
    setTxt('bcpBufferedCount', d.dlq_buffered ?? 0);
    const bcpEl = document.getElementById('bcpModeBadge');
    if (bcpEl && d.bcp) {
        bcpEl.textContent = d.bcp.failover_active ? 'BCP EDGE BUFFER' : 'PRIMARY ONLINE';
        bcpEl.className = 'text-xs font-black mt-0.5 ' + (d.bcp.failover_active ? 'text-amber-600' : 'text-emerald-700');
    }
    const netMode = d.net_sim_mode || (d.bcp && d.bcp.failover_active ? 'SERVER_OFFLINE' : null);
    if (netMode) {
        updateNetworkModeButtons(netMode);
        const connEl = document.getElementById('intGlobalConnBadge');
        if (connEl) {
            const st = netMode === 'SERVER_OFFLINE' ? 'BERMASALAH' : ((totalQueue > 0 || netMode === 'SERVER_LAG') ? 'BUTUH TINDAKAN' : 'TERHUBUNG');
            const dotCls = st === 'TERHUBUNG' ? 'bg-emerald-500 animate-pulse' : (st === 'BUTUH TINDAKAN' ? 'bg-amber-500' : 'bg-rose-600');
            connEl.className = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border ' + (st === 'TERHUBUNG' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (st === 'BUTUH TINDAKAN' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-rose-50 text-rose-700 border-rose-200'));
            connEl.innerHTML = `<span class="w-1.5 h-1.5 rounded-full ${dotCls}"></span> ${st}`;
        }
    }
}

function updateNetworkModeButtons(mode) {
    const activeCls = {
        ONLINE: 'bg-emerald-600 text-white border-emerald-600 shadow-2xs',
        SERVER_LAG: 'bg-amber-500 text-white border-amber-500 shadow-2xs',
        SERVER_OFFLINE: 'bg-rose-600 text-white border-rose-600 shadow-2xs'
    };
    ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'].forEach(m => {
        const btn = document.getElementById('netBtn-' + m);
        if (!btn) return;
        btn.className = 'net-mode-btn py-1.5 px-2 rounded-lg text-[10.5px] font-bold border transition cursor-pointer ' + (m === mode ? activeCls[m] : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100');
    });
}

function showSimOutcome(ok, title, msg) {
    const badge = document.getElementById('simTestStatusBadge');
    if (badge) {
        badge.textContent = title || (ok ? 'SUKSES' : 'INTERLOCK AKTIF');
        badge.className = 'px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border ' + (ok ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-300');
    }
    const banner = document.getElementById('simLastOutcomeBanner');
    if (banner) {
        banner.className = 'rounded-xl border p-2.5 text-[11.5px] font-semibold flex flex-wrap items-center justify-between gap-2 ' + (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900');
        banner.textContent = msg || title || 'Pengujian selesai.';
        banner.classList.remove('hidden');
    }
}

async function setNetworkSimMode(mode, btnEl = null) {
    return withBtnLoading(btnEl, 'Ubah...', async () => {
        const r = await fetch('api/dryport_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'set_network_sim_mode', mode })
        });
        const d = await r.json();
        updateLiveConsole(d, 'MODE JARINGAN');
        if (d.success) {
            updateNetworkModeButtons(d.mode || mode);
            showSimOutcome(mode === 'ONLINE', d.mode || mode, d.message);
            if (window.cidpToast) cidpToast('Simulasi Jaringan', d.message || mode, mode === 'ONLINE' ? 'success' : 'warning');
        } else if (window.cidpToast) {
            cidpToast('Gagal Ubah Mode', d.message || d.error || 'Akses ditolak.', 'error');
        }
        await syncIntegrationBundle();
        if (typeof window.cidpRefreshGlobalNetworkBanner === 'function') {
            window.cidpRefreshGlobalNetworkBanner();
        }
    });
}

async function flushBcpRecovery(btnEl = null) {
    return withBtnLoading(btnEl, 'Replay...', async () => {
        const r = await fetch(`api/demo_control.php?action=bcp_flush&${bundleQs()}`);
        const d = await r.json();
        updateLiveConsole(d, 'BCP RECOVERY');
        const msg = d.message || d.error || 'Buffer disinkronkan.';
        showSimOutcome(Boolean(d.success), d.success ? 'BCP FLUSH SELESAI' : 'BCP ERROR', msg);
        if (window.cidpToast) cidpToast(d.success ? 'Pemulihan BCP Sukses' : 'Pemulihan BCP Gagal', msg, d.success ? 'success' : 'warning');
        await syncIntegrationBundle(d.bundle || null);
        if (typeof window.cidpRefreshGlobalNetworkBanner === 'function') {
            window.cidpRefreshGlobalNetworkBanner();
        }
    });
}

async function runSimScenario(simAction, label, btnEl = null) {
    return withBtnLoading(btnEl, 'Uji...', async () => {
        const r = await fetch(`api/edge_simulator.php?action=${encodeURIComponent(simAction)}&${bundleQs()}`);
        const d = await r.json();
        updateLiveConsole(d, label.toUpperCase());
        const msg = d.message || d.result?.error || d.error || (label + ' selesai dieksekusi.');
        const isBufferOrPass = Boolean(d.success);
        showSimOutcome(isBufferOrPass, d.expected || label.toUpperCase(), msg);
        if (window.cidpToast) cidpToast(label, msg, isBufferOrPass ? 'success' : 'warning');
        await syncIntegrationBundle(d.bundle || null);
        if (typeof window.cidpRefreshGlobalNetworkBanner === 'function') {
            window.cidpRefreshGlobalNetworkBanner();
        }
    });
}

async function runFaultSim(faultType, btnEl = null) {
    return withBtnLoading(btnEl, 'Simulasi...', async () => {
        const r = await fetch('api/dryport_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'simulate_network_fault', fault_type: faultType })
        });
        const d = await r.json();
        updateLiveConsole(d, faultType);
        const msg = d.message || d.error || 'Gangguan jaringan disimulasikan ke DLQ.';
        showSimOutcome(Boolean(d.success), faultType, msg);
        if (window.cidpToast) cidpToast('Simulasi Jaringan', msg, d.success ? 'warning' : 'error');
        await syncIntegrationBundle();
        if (typeof window.cidpRefreshGlobalNetworkBanner === 'function') {
            window.cidpRefreshGlobalNetworkBanner();
        }
    });
}

async function triggerSelectedAnomalyScenario(btnEl = null) {
    const sel = document.getElementById('simAnomalyTypeSelect');
    const type = sel ? sel.value : 'doc_expired';
    return withBtnLoading(btnEl, 'Memicu...', async () => {
        const r = await fetch(`api/edge_simulator.php?action=trigger_anomaly&type=${encodeURIComponent(type)}&${bundleQs()}`);
        const d = await r.json();
        updateLiveConsole(d, d.anomaly_code || 'ANOMALY');
        const msg = d.message || d.error || d.result?.error || 'Anomali terdeteksi & ditahan Interlock.';
        showSimOutcome(false, d.anomaly_code || 'INTERLOCK', msg);
        if (d.result && d.result.anomaly) {
            showAnomalyActionCard(d.result.anomaly, d.result.dlq_id || 0);
        }
        if (window.cidpToast) cidpToast('Interlock Anomali Aktif', msg, 'warning');
        await syncIntegrationBundle(d.bundle || null);
    });
}

function bundleQs() {
    const st = document.getElementById('preadviceFilterStatus')?.value || 'ALL';
    return 'with_bundle=1&bundle_status=' + encodeURIComponent(st);
}

function applyIntegrationBundlePayload(b) {
    if (!b || !b.success) return false;
    applyIntegrationStatsData(b.stats || b);
    allPreadviceRows = b.preadvice || [];
    renderPreadviceFiltered();
    renderDlqRows(b.dlq || []);
    return true;
}

async function syncIntegrationBundle(prefetchedBundle = null) {
    if (prefetchedBundle && applyIntegrationBundlePayload(prefetchedBundle)) {
        return;
    }
    try {
        const st = document.getElementById('preadviceFilterStatus')?.value || 'ALL';
        const r = await fetch('api/demo_control.php?action=bundle&status=' + encodeURIComponent(st));
        if (!r.ok) throw new Error('HTTP ' + r.status);
        const d = await r.json();
        if (applyIntegrationBundlePayload(d)) return;
    } catch (_) {}
    await Promise.all([refreshIntegrationStats(), loadPreadviceTable(), loadDlqTable()]);
}

async function executeAnomalyDecision(decision, btnEl = null) {
    if (!activeAnomalyCtx) return;
    return withBtnLoading(btnEl, decision === 'reject' ? 'Menolak...' : 'Memproses SOP...', async () => {
        const payload = {
            decision: decision,
            dlq_id: activeAnomalyCtx.dlq_id || 0,
            pre_gate_code: activeAnomalyCtx.pre_gate_code || '',
            anomaly_code: activeAnomalyCtx.anomaly_code || '',
            container_number: activeAnomalyCtx.container_number || '',
            truck_plate: activeAnomalyCtx.truck_plate || ''
        };
        const r = await fetch(`api/demo_control.php?action=handle_anomaly&${bundleQs()}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const d = await r.json();
        document.getElementById('anomalyActionCard')?.classList.add('hidden');
        updateLiveConsole(d, decision === 'reject' ? 'SOP PENOLAKAN' : 'SOP PENYELESAIAN');
        if (d.slip) {
            showBaSlipCard(d.slip, decision !== 'reject');
        }
        await syncIntegrationBundle(d.bundle || null);
    });
}

async function refreshIntegrationStats() {
    try {
        const r = await fetch('api/demo_control.php?action=status');
        const d = await r.json();
        if (d.success) {
            applyIntegrationStatsData(d);
        }
    } catch (e) {}
}

async function loadPreadviceTable() {
    const st = document.getElementById('preadviceFilterStatus').value;
    const tbody = document.getElementById('preadviceTableBody');
    try {
        const r = await fetch('api/demo_control.php?action=list&status=' + encodeURIComponent(st));
        if (!r.ok) throw new Error('HTTP ' + r.status);
        const d = await r.json();
        if (!d || d.success === false) throw new Error((d && d.error) || 'Gagal memuat antrean');
        allPreadviceRows = d.data || [];
        renderPreadviceFiltered();
    } catch (e) {
        allPreadviceRows = [];
        if (tbody) {
            tbody.innerHTML = `<tr data-empty-row><td colspan="8" class="py-6 text-center text-rose-600 text-xs font-semibold">Gagal memuat data Pre-Advice (${(e && e.message) ? e.message : 'Koneksi terganggu'}). <button type="button" onclick="loadPreadviceTable()" class="ml-2 px-2.5 py-1 rounded bg-slate-900 text-white font-bold cursor-pointer">Muat Ulang</button></td></tr>`;
        }
        if (window.CIDPGrid && typeof window.CIDPGrid.refreshForTable === 'function') {
            window.CIDPGrid.refreshForTable('#preadviceTable');
        }
    }
}

function fmtWibTimestamp(raw) {
    if (!raw) return '-';
    const s = String(raw).trim();
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
    if (m) {
        return `${m[3]}/${m[2]} ${m[4] || '00'}:${m[5] || '00'}`;
    }
    return s;
}

function renderPreadviceFiltered() {
    const q = (document.getElementById('preadviceSearch').value || '').toLowerCase().trim();
    const tbody = document.getElementById('preadviceTableBody');
    const rows = allPreadviceRows.filter(r => {
        if (!q) return true;
        return (r.pre_gate_code || '').toLowerCase().includes(q)
            || (r.truck_plate || '').toLowerCase().includes(q)
            || (r.container_number || '').toLowerCase().includes(q)
            || (r.driver_name || '').toLowerCase().includes(q)
            || (r.owner_company || '').toLowerCase().includes(q)
            || (r.anomaly_code || '').toLowerCase().includes(q)
            || (r.anomaly_title || '').toLowerCase().includes(q);
    });

    if (rows.length === 0) {
        tbody.innerHTML = '<tr data-empty-row><td colspan="8" class="py-6 text-center text-slate-400">Tidak ada data antrean sesuai filter.</td></tr>';
        if (window.CIDPGrid && typeof window.CIDPGrid.refreshForTable === 'function') {
            window.CIDPGrid.refreshForTable('#preadviceTable');
        }
        return;
    }

    const limVal = document.getElementById('preadviceLimitSelect')?.value || 'all';
    const limNum = (limVal === 'all') ? 9999 : (parseInt(limVal, 10) || 9999);
    const tblPa  = document.getElementById('preadviceTable');
    if (tblPa) tblPa.dataset.gridLimit = (limVal === 'all') ? '25' : String(limNum);
    const visible = (limVal === 'all') ? rows : rows.slice(0, limNum);

    tbody.innerHTML = visible.map((r, idx) => {
        const isSched = r.status === 'SCHEDULED';
        const isHold  = r.status === 'HOLD_ANOMALY';
        const isRej   = r.status === 'REJECTED';
        const hasAnom = Boolean(r.anomaly_code && r.anomaly_code !== '');
        const isOverridden = r.resolution_status === 'OVERRIDDEN_APPROVED';

        const cargoColors = {
            dry: 'bg-slate-100 text-slate-700',
            reefer: 'bg-cyan-50 text-cyan-700 border border-cyan-200',
            dg: 'bg-rose-50 text-rose-700 border border-rose-200',
            lcl: 'bg-emerald-50 text-emerald-700 border border-emerald-200',
            empty: 'bg-amber-50 text-amber-700'
        };
        const cBadge = cargoColors[r.cargo_type] || cargoColors.dry;
        const rowJson = encodeURIComponent(JSON.stringify(r)).replace(/'/g, '%27');

        let condHtml = `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200"><i class="fa-solid fa-check"></i> Dokumen &amp; VGM Sesuai</span>`;
        if (hasAnom) {
            if (isOverridden) {
                condHtml = `<div class="space-y-0.5">
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-300"><i class="fa-solid fa-screwdriver-wrench"></i> Diatasi SOP (${r.anomaly_code})</span>
                    <div class="text-[10px] font-mono text-slate-500">${r.ba_number || ''}</div>
                </div>`;
            } else if (isRej) {
                condHtml = `<div class="space-y-0.5">
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-rose-100 text-rose-800 border border-rose-300"><i class="fa-solid fa-ban"></i> Ditolak (${r.anomaly_code})</span>
                    <div class="text-[10px] font-mono text-rose-600">${r.ba_number || ''}</div>
                </div>`;
            } else {
                condHtml = `<div class="space-y-0.5 max-w-[250px]">
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-rose-50 text-rose-700 border border-rose-200"><i class="fa-solid fa-triangle-exclamation"></i> ${r.anomaly_code}</span>
                    <div class="text-[10.5px] text-slate-600 font-semibold leading-tight truncate" title="${(r.anomaly_title || '').replace(/"/g, '&quot;')}">${r.anomaly_title || r.anomaly_notes || ''}</div>
                </div>`;
            }
        }

        const isScanLocked = Number(r.gate_scan_locked || 0) === 1;
        const cycleNo = Math.max(1, Number(r.cycle_no || 1));
        const hasAppt = Boolean(r.appointment_code);
        let statusBadge = r.gate_out_completed_at
            ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-800 text-white inline-flex items-center gap-1 whitespace-nowrap"><i class="fa-solid fa-lock text-[9px] text-emerald-400"></i>Selesai Gate-Out (Terkunci)</span>`
            : `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-1 whitespace-nowrap"><i class="fa-solid fa-door-open text-[9px]"></i>Di Terminal (Siap Scan OUT bila selesai)</span>`;
        if (isHold) {
            statusBadge = '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-rose-600 text-white animate-pulse inline-block whitespace-nowrap">HOLD GATE</span>';
        } else if (isRej) {
            statusBadge = '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-slate-200 text-rose-700 border border-rose-300 inline-block whitespace-nowrap"><i class="fa-solid fa-lock text-[9px] mr-1"></i>Putar Balik</span>';
        } else if (isSched && !isScanLocked) {
            if (hasAnom && !isOverridden) {
                statusBadge = '<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800 border border-amber-300 inline-block whitespace-nowrap">Siap Uji Anomali</span>';
            } else {
                statusBadge = '<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 inline-block whitespace-nowrap"><i class="fa-solid fa-camera mr-1 text-[9px]"></i>Valid &bull; Siap Scan Gate</span>';
            }
        } else if (isSched && isScanLocked) {
            statusBadge = '<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-300 inline-block whitespace-nowrap"><i class="fa-solid fa-lock text-[9px] mr-1"></i>Terkunci</span>';
        }

        let actionsHtml = `<button type="button" onclick="openBarcodeTicket('${rowJson}')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-bold cursor-pointer" title="Tiket Barcode Gate Pass"><i class="fa-solid fa-barcode"></i></button>`;
        if (isHold || (hasAnom && !isOverridden && !isRej)) {
            actionsHtml += `
                <button type="button" onclick="openAnomalyFromRow('${rowJson}')" class="px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-[11px] font-bold cursor-pointer" title="Buka Panel Keputusan SOP (Tolak / Atasi)">SOP</button>
            `;
        } else if (isRej) {
            actionsHtml += `
                <button type="button" onclick="openAnomalyFromRow('${rowJson}')" class="px-2 py-1 rounded-lg bg-slate-200 hover:bg-slate-300 text-slate-700 text-[11px] font-bold cursor-pointer">Tinjau Ulang</button>
            `;
        } else if (isSched) {
            const nextGateUrl = `dashboard.php?page=gate&code=${encodeURIComponent(r.pre_gate_code || '')}#gateBarcodeScannerPanel`;
            actionsHtml += `
                <a href="${nextGateUrl}" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold inline-flex items-center gap-1 whitespace-nowrap shrink-0" title="Langsung pindai barcode tiket di Kamera Gate-In (Tahap 2)"><i class="fa-solid fa-camera text-[10px]"></i><span>Scan Gate-In &rarr;</span></a>
            `;
        } else {
            actionsHtml += `
                <a href="dashboard.php?page=yard" class="px-2.5 py-1 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-[11px] font-bold inline-flex items-center gap-1">Tahap 3: Yard &rarr;</a>
            `;
        }

        let primaryTsLabel = 'Daftar';
        let primaryTsVal = fmtWibTimestamp(r.created_at);
        let primaryTsCls = 'text-slate-700';
        if (r.gate_out_completed_at) {
            primaryTsLabel = 'Gate-Out';
            primaryTsVal = fmtWibTimestamp(r.gate_out_completed_at);
            primaryTsCls = 'text-emerald-700';
        } else if (r.gate_in_scanned_at || r.arrived_at) {
            primaryTsLabel = 'Scan In';
            primaryTsVal = fmtWibTimestamp(r.gate_in_scanned_at || r.arrived_at);
            primaryTsCls = 'text-emerald-700';
        } else if (isRej) {
            primaryTsLabel = 'Ditolak';
            primaryTsVal = fmtWibTimestamp(r.action_recorded_at || r.created_at);
            primaryTsCls = 'text-rose-700';
        } else if (isHold) {
            primaryTsLabel = 'Hold Gate';
            primaryTsVal = fmtWibTimestamp(r.action_recorded_at || r.created_at);
            primaryTsCls = 'text-rose-700';
        } else if (isOverridden) {
            primaryTsLabel = 'SOP OK';
            primaryTsVal = fmtWibTimestamp(r.action_recorded_at || r.created_at);
            primaryTsCls = 'text-[#0170b9]';
        }
        const subTsHtml = (r.gate_out_completed_at && (r.gate_in_scanned_at || r.arrived_at))
            ? `In: ${fmtWibTimestamp(r.gate_in_scanned_at || r.arrived_at)}`
            : (r.eta ? `ETA: ${fmtWibTimestamp(r.eta)}` : '');

        const isPickupRow = (r.job_type === 'pick_up');
        const isLclPuRow  = (isPickupRow && r.cargo_type === 'lcl');
        const missionTag  = isPickupRow
            ? (isLclPuRow
                ? `<div class="mt-0.5"><span class="px-1.5 py-0.2 rounded text-[9px] font-extrabold bg-teal-100 text-teal-800 border border-teal-200"><i class="fa-solid fa-boxes-packing mr-0.5"></i>AMBIL LCL CFS</span></div>`
                : `<div class="mt-0.5"><span class="px-1.5 py-0.2 rounded text-[9px] font-extrabold bg-indigo-100 text-indigo-800 border border-indigo-200"><i class="fa-solid fa-truck-ramp-box mr-0.5"></i>TRUK KOSONG AMBIL BOX (FIFO)</span></div>`)
            : '';

        return `<tr class="${isHold ? 'bg-rose-50/60' : (isPickupRow ? 'bg-indigo-50/25 hover:bg-indigo-50/50' : 'hover:bg-slate-50/80')} transition">
            <td class="py-2 px-2.5 text-center font-mono text-slate-400">${idx + 1}</td>
            <td class="py-2 px-2 whitespace-nowrap">
                <div class="font-mono font-extrabold text-slate-900">${r.truck_plate}</div>
                <div class="text-[10px] font-mono text-slate-400">${r.pre_gate_code} &bull; Siklus #${cycleNo}</div>
                ${missionTag}
            </td>
            <td class="py-2 px-2 whitespace-nowrap">
                <span class="font-mono font-bold text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded border border-indigo-200/70">${r.container_number}</span>
                <div class="text-[10.5px] text-slate-500 mt-0.5 truncate max-w-[160px]">${r.owner_company || '-'}</div>
            </td>
            <td class="py-2 px-2">${condHtml}</td>
            <td class="py-2 px-2 whitespace-nowrap">
                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase ${cBadge}">${r.cargo_type}</span>
                <span class="ml-1 font-bold text-slate-700">${r.target_block || 'B'}</span>
            </td>
            <td class="py-2 px-2 whitespace-nowrap">${statusBadge}</td>
            <td class="py-2 px-2.5 whitespace-nowrap font-mono">
                <div class="text-[10.5px] font-bold ${primaryTsCls}">${primaryTsLabel}: ${primaryTsVal} WIB</div>
                ${subTsHtml ? `<div class="text-[9.5px] text-slate-400 mt-0.5">${subTsHtml} WIB</div>` : ''}
            </td>
            <td class="py-2 px-2 text-right whitespace-nowrap"><div class="cidp-cell-actions" data-align="right">${actionsHtml}</div></td>
        </tr>`;
    }).join('');
    if (window.CIDPGrid && typeof window.CIDPGrid.refreshForTable === 'function') {
        window.CIDPGrid.refreshForTable('#preadviceTable');
    }
}

async function requestOAuthToken() {
    const cid = document.getElementById('oauthClientSelect').value;
    const r = await fetch('api/oauth_server.php?action=token', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ grant_type: 'client_credentials', client_id: cid })
    });
    const d = await r.json();
    if (d.success) {
        document.getElementById('jwtTokenOutput').value = 'Bearer ' + d.access_token;
        document.getElementById('jwtExpiryBadge').textContent = 'AKTIF • ' + d.expires_in + ' dtk';
        document.getElementById('jwtClaimsOutput').textContent = JSON.stringify({
            client_id: d.client_id,
            granted_scopes: d.granted_scopes,
            expires_at: d.expires_at,
            jwt_claims: d.claims
        }, null, 2);
    }
}

function renderDlqRows(rows) {
    const tbody = document.getElementById('dlqTableBody');
    if (!tbody) return;
    if (!rows || rows.length === 0) {
        tbody.innerHTML = '<tr data-empty-row><td colspan="7" class="py-6 text-center text-emerald-600 font-bold"><i class="fa-solid fa-circle-check mr-1"></i> Bersih — tidak ada error atau antrean buffer DLQ.</td></tr>';
        if (window.CIDPGrid && typeof window.CIDPGrid.refreshForTable === 'function') window.CIDPGrid.refreshForTable('#dlqTable');
        return;
    }
    tbody.innerHTML = rows.map((x, idx) => {
        const stBadge = x.status === 'QUARANTINED'
            ? '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-rose-100 text-rose-700">Tertahan (Quarantined)</span>'
            : (x.status === 'BUFFERED'
                ? '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-blue-100 text-[#0170b9]">Antre Coba Ulang (Buffer)</span>'
                : (x.status === 'RESOLVED'
                    ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-100 text-emerald-700">Selesai SOP</span><div class="text-[9.5px] font-mono text-slate-400 mt-0.5">${x.ba_number || ''}</div>`
                    : `<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-slate-200 text-rose-700">Ditolak (Turn-Back)</span><div class="text-[9.5px] font-mono text-rose-500 mt-0.5">${x.ba_number || ''}</div>`));
        const retryCnt = parseInt(x.retry_count || 0, 10);
        const reasonTxt = x.human_reason || x.reason || '-';
        const acts = x.status === 'QUARANTINED'
            ? `<button type="button" onclick="resolveDlq(${x.id}, 'dlq_resolve', this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-[10px] font-bold cursor-pointer" title="${(x.sop_resolve || '').replace(/"/g, '&quot;')}"><i class="fa-solid fa-screwdriver-wrench mr-0.5"></i>SOP Atasi</button>
               <button type="button" onclick="resolveDlq(${x.id}, 'dlq_discard', this)" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-500 text-white text-[10px] font-bold cursor-pointer" title="${(x.sop_reject || '').replace(/"/g, '&quot;')}"><i class="fa-solid fa-ban mr-0.5"></i>Tolak &amp; BA</button>`
            : (x.status === 'BUFFERED'
                ? `<button type="button" onclick="retryDlqItem(${x.id}, this)" class="px-2.5 py-1 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[10px] font-bold cursor-pointer inline-flex items-center gap-1"><i class="ti ti-refresh text-xs"></i> Coba Ulang</button>`
                : (x.ba_number
                    ? `<button type="button" onclick="printDlqBaSlip('${encodeURIComponent(JSON.stringify(x)).replace(/'/g, '%27')}')" class="px-2.5 py-1 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[10px] font-bold cursor-pointer inline-flex items-center gap-1" title="Cetak Berita Acara A4"><i class="fa-solid fa-print"></i> Cetak BA</button>`
                    : `<span class="text-[10px] text-slate-500 font-mono">${x.resolution_action || 'Selesai'}</span>`));
        return `
        <tr class="hover:bg-slate-50">
            <td class="py-2.5 px-2.5 text-center font-mono text-slate-400" data-row-num>${idx + 1}</td>
            <td class="py-2.5 px-3 font-mono text-[10.5px] text-slate-600 whitespace-nowrap">
                <div class="font-bold text-slate-800">#${x.id} &bull; ${fmtWibTimestamp(x.created_at)} WIB</div>
                ${x.resolved_at ? `<div class="text-[9.5px] text-emerald-700 font-semibold mt-0.5">Selesai: ${fmtWibTimestamp(x.resolved_at)} WIB</div>` : (retryCnt > 0 ? `<div class="text-[9.5px] text-slate-400">Retry: ${retryCnt}x</div>` : '')}
            </td>
            <td class="py-2.5 px-3 font-mono font-bold text-slate-900 whitespace-nowrap">
                <div>${x.event_type || '-'}</div>
                ${x.anomaly_code ? `<span class="px-1.5 py-0.2 rounded text-[9.5px] bg-rose-50 text-rose-700 border border-rose-200 font-extrabold">${x.anomaly_code}</span>` : ''}
            </td>
            <td class="py-2.5 px-3 font-mono text-xs text-slate-700 whitespace-nowrap">
                <div>${x.source_device || '-'}</div>
                ${x.truck_plate || x.container_number ? `<div class="text-[10px] text-indigo-700 font-bold">${x.truck_plate || ''} ${x.container_number || ''}</div>` : ''}
            </td>
            <td class="py-2.5 px-3 text-slate-700 font-semibold max-w-md">
                <div>${reasonTxt}</div>
                ${x.resolution_notes ? `<div class="text-[10.5px] text-emerald-700 font-bold mt-0.5"><i class="fa-solid fa-check-double mr-1"></i>SOP: ${x.resolution_notes}</div>` : ''}
            </td>
            <td class="py-2.5 px-3 whitespace-nowrap">${stBadge}</td>
            <td class="py-2.5 px-3 text-right whitespace-nowrap"><div class="cidp-cell-actions" data-align="right">${acts}</div></td>
        </tr>`;
    }).join('');
    if (window.CIDPGrid && typeof window.CIDPGrid.refreshForTable === 'function') {
        window.CIDPGrid.refreshForTable('#dlqTable');
    }
}

async function loadDlqTable() {
    try {
        const r = await fetch('api/demo_control.php?action=dlq');
        const d = await r.json();
        renderDlqRows(d.data || []);
    } catch (e) {}
}

async function retryDlqItem(id, btn) {
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="ti ti-loader-2 animate-spin text-xs"></i> Proses...';
    }
    try {
        const r = await fetch(`api/demo_control.php?action=dlq_retry&id=${encodeURIComponent(id)}`);
        const d = await r.json();
        updateLiveConsole(d, d.success ? 'RETRY SUKSES' : 'RETRY GAGAL');
        if (window.cidpToast) {
            cidpToast(d.success ? 'Retry Berhasil' : 'Retry Belum Berhasil', d.message || '-', d.success ? 'success' : 'warning');
        }
        await syncIntegrationBundle();
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="ti ti-refresh text-xs"></i> Coba Ulang';
        }
    }
}

async function retryAllFailedIntegrations(btn) {
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="ti ti-loader-2 animate-spin text-xs"></i> Memproses...';
    }
    try {
        const r = await fetch('api/demo_control.php?action=dlq_retry&all=1');
        const d = await r.json();
        updateLiveConsole(d, 'RETRY MASSAL');
        if (window.cidpToast) {
            cidpToast('Coba Ulang Selesai', d.message || 'Antrean gagal diproses ulang.', d.success ? 'success' : 'warning');
        }
        await syncIntegrationBundle();
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="ti ti-refresh text-xs"></i> Coba Ulang Semua Gagal';
        }
    }
}

async function resolveDlq(id, act, btnEl = null) {
    return withBtnLoading(btnEl, act === 'dlq_resolve' ? 'SOP...' : 'Tolak...', async () => {
        const r = await fetch(`api/demo_control.php?action=${act}&id=${id}&${bundleQs()}`);
        const d = await r.json();
        updateLiveConsole(d, act === 'dlq_resolve' ? 'SOP PENYELESAIAN' : 'SOP PENOLAKAN');
        if (d.slip) {
            showBaSlipCard(d.slip, act === 'dlq_resolve');
        }
        await syncIntegrationBundle(d.bundle || null);
    });
}

function openBarcodeTicket(encodedJson) {
    const r = JSON.parse(decodeURIComponent(encodedJson));
    window.__cidpLastBarcodeTicket = r;
    const cyc = Math.max(1, Number(r.cycle_no || 1));
    const isLocked = Number(r.gate_scan_locked || 0) === 1 || r.status !== 'SCHEDULED';
    const pgCode = String(r.pre_gate_code || 'PG-CIDP');

    document.getElementById('btCode').textContent = pgCode;
    document.getElementById('btBarcodeText').textContent = `${pgCode} • ${r.container_number || '-'}`;
    document.getElementById('btRfidText').textContent = 'RFID EPC: ' + (r.rfid_tag || '-');
    document.getElementById('btPlate').textContent = r.truck_plate || '-';
    document.getElementById('btContainer').textContent = r.container_number || '-';
    document.getElementById('btDriver').textContent = r.driver_name || '-';
    document.getElementById('btBlock').textContent = (r.cargo_type || 'dry').toUpperCase() + ' → Blok ' + (r.target_block || 'B');

    const lockBadge = document.getElementById('btCycleLockBadge');
    if (lockBadge) {
        if (isLocked) {
            lockBadge.innerHTML = `<i class="fa-solid fa-lock mr-1"></i>SIKLUS #${cyc} • TERKUNCI (${r.status || 'MASUK'})`;
            lockBadge.className = 'px-2 py-0.5 rounded-full text-[9.5px] font-extrabold bg-rose-50 text-rose-700 border border-rose-200';
        } else {
            lockBadge.innerHTML = `<i class="fa-solid fa-circle-check mr-1"></i>SIKLUS #${cyc} • SIAP SCAN GATE`;
            lockBadge.className = 'px-2 py-0.5 rounded-full text-[9.5px] font-extrabold bg-emerald-50 text-emerald-700 border border-emerald-200';
        }
    }

    const svgEl = document.getElementById('btBarcodeSvg');
    if (svgEl && typeof JsBarcode !== 'undefined') {
        svgEl.innerHTML = '';
        try {
            JsBarcode(svgEl, pgCode, {
                format: 'CODE128',
                width: 1.7,
                height: 52,
                displayValue: true,
                fontSize: 11,
                font: 'monospace',
                lineColor: isLocked ? '#9f1239' : '#0f172a',
                margin: 4
            });
        } catch (e) {}
    }

    const qrBox = document.getElementById('btQrBox');
    if (qrBox && typeof QRCode !== 'undefined') {
        qrBox.innerHTML = '';
        try {
            new QRCode(qrBox, {
                text: pgCode,
                width: 76,
                height: 76,
                colorDark: isLocked ? '#9f1239' : '#002f5e',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        } catch (e) {}
    }

    const btNextBtn = document.getElementById('btTriggerGateBtn');
    if (btNextBtn) {
        if (r.gate_out_completed_at) {
            btNextBtn.href = `dashboard.php?page=trucking&search=${encodeURIComponent(pgCode)}`;
            btNextBtn.className = 'flex-1 py-2 px-3 rounded-xl bg-slate-700 hover:bg-slate-800 text-white text-xs font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5';
            btNextBtn.innerHTML = '<i class="fa-solid fa-route"></i><span>Lihat Milestone Truk &rarr;</span>';
        } else if (isLocked) {
            btNextBtn.href = `dashboard.php?page=gate&mode=scan_out&code=${encodeURIComponent(pgCode)}#gateBarcodeScannerPanel`;
            btNextBtn.className = 'flex-1 py-2 px-3 rounded-xl bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5';
            btNextBtn.innerHTML = '<i class="fa-solid fa-camera"></i><span>Kamera Scan Gate-Out &rarr;</span>';
        } else {
            btNextBtn.href = `dashboard.php?page=gate&code=${encodeURIComponent(pgCode)}#gateBarcodeScannerPanel`;
            btNextBtn.className = 'flex-1 py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold cursor-pointer inline-flex items-center justify-center gap-1.5';
            btNextBtn.innerHTML = '<i class="fa-solid fa-camera"></i><span>Scan Gate-In Sekarang &rarr;</span>';
        }
    }

    document.getElementById('barcodeTicketModal').classList.remove('hidden');
}

function downloadCurrentBarcodePng() {
    const r = window.__cidpLastBarcodeTicket;
    const pgCode = (r && r.pre_gate_code) ? r.pre_gate_code : 'PG-CIDP';
    const qrCanvas = document.querySelector('#btQrBox canvas');
    if (qrCanvas) {
        const a = document.createElement('a');
        a.href = qrCanvas.toDataURL('image/png');
        a.download = `GATEPASS_QR_${pgCode}.png`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        return;
    }
    const qrImg = document.querySelector('#btQrBox img');
    if (qrImg && qrImg.src) {
        const a = document.createElement('a');
        a.href = qrImg.src;
        a.download = `GATEPASS_QR_${pgCode}.png`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    }
}

function exportPreadviceCsv() {
    if (!Array.isArray(allPreadviceRows) || !allPreadviceRows.length) {
        if (window.cidpToast) window.cidpToast('Data Kosong', 'Belum ada baris Pre-Advice untuk diekspor.', 'warning');
        return;
    }
    const headers = ['Kode Pre-Gate', 'Plat Truk', 'Nomor Kontainer', 'Pengemudi', 'Perusahaan', 'Pelayaran', 'Jenis Kargo', 'Blok Tujuan', 'Status', 'Kode Anomali', 'No. Berita Acara'];
    const lines = [headers.join(',')];
    allPreadviceRows.forEach(r => {
        const vals = [
            r.pre_gate_code || '', r.truck_plate || '', r.container_number || '',
            r.driver_name || '', r.company || '', r.owner_company || '',
            r.cargo_type || '', r.target_block || '', r.status || '',
            r.anomaly_code || 'NORMAL', r.ba_number || '-'
        ].map(v => '"' + String(v).replace(/"/g, '""') + '"');
        lines.push(vals.join(','));
    });
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'Laporan_Booking_PreAdvice_CIDP_' + new Date().toISOString().slice(0, 10) + '.csv';
    a.click();
}

async function callOdooApi(act) {
    const out = document.getElementById('odooJsonOutput');
    out.textContent = 'Menghubungi Odoo Cloud...';
    try {
        const r = await fetch('api/odoo_client.php?action=' + encodeURIComponent(act));
        const d = await r.json();
        out.textContent = JSON.stringify(d, null, 2);
        const badge = document.getElementById('odooCardStatusBadge');
        const ls = document.getElementById('odooCardLastSync');
        const lat = document.getElementById('odooCardLatency');
        const errEl = document.getElementById('odooCardErrorTxt');
        const topLs = document.getElementById('intLastSyncDisplay');
        const ok = d.status === 'CONNECTED' || d.status === 'SYNCED_LIVE_2WAY' || d.success;
        if (badge) {
            badge.textContent = d.status || (ok ? 'CONNECTED' : 'ERROR');
            badge.className = 'px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border ' + (d.status === 'ERROR' || d.status === 'LOCAL_RESILIENT_QUEUE' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-emerald-50 text-emerald-700 border-emerald-200');
        }
        if (ls && d.timestamp) ls.textContent = d.timestamp;
        if (topLs && d.timestamp) topLs.textContent = d.timestamp;
        if (lat && d.latency_ms !== undefined) lat.textContent = Math.round(d.latency_ms) + ' ms • ' + (d.failed_count || 0) + ' gagal';
        if (errEl) errEl.textContent = d.error || d.message || 'OK';
    } catch (e) {
        out.textContent = JSON.stringify({ success: false, error: e.message }, null, 2);
    }
}

window.cidpOnSoftRefresh = function () {
    if (typeof refreshIntegrationStats === 'function') refreshIntegrationStats();
    if (typeof loadPreadviceTable === 'function') loadPreadviceTable();
    const dlqPane = document.getElementById('tab-dlq');
    if (dlqPane && !dlqPane.classList.contains('hidden') && typeof loadDlqTable === 'function') {
        loadDlqTable();
    }
};

document.addEventListener('DOMContentLoaded', () => {
    refreshIntegrationStats();
    loadPreadviceTable();
    requestOAuthToken();
    // Sinkronisasi Odoo non-blocking di latar belakang agar halaman Integrasi terbuka seketika
    setTimeout(() => { fetch('api/odoo_client.php?action=sync_invoices', { credentials: 'same-origin' }).catch(() => {}); }, 600);
});
</script>
