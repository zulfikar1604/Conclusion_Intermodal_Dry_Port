<?php
/**
 * =============================================================================
 * FILE: components/network_sim_banner.php
 * FUNGSI: Banner Peringatan Global Saat Mode Simulasi Jaringan (SERVER_OFFLINE / SERVER_LAG)
 *         atau Antrean Edge Buffer (BUFFERED) Aktif Lintas Halaman
 * =============================================================================
 */
$__cidp_net_mode = 'ONLINE';
$__cidp_bcp_state = ['failover_active' => false, 'buffered_count' => 0];
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        if (function_exists('cidp_get_network_sim_mode')) {
            $__cidp_net_mode = cidp_get_network_sim_mode($pdo);
        }
        if (function_exists('cidp_get_bcp_state')) {
            $__cidp_bcp_state = cidp_get_bcp_state($pdo);
        }
    } catch (Throwable $__e) {}
}
$__cidp_buf_cnt = (int)($__cidp_bcp_state['buffered_count'] ?? 0);
$__cidp_is_off  = ($__cidp_net_mode === 'SERVER_OFFLINE' || !empty($__cidp_bcp_state['failover_active']));
$__cidp_is_lag  = (!$__cidp_is_off && $__cidp_net_mode === 'SERVER_LAG');
$__cidp_show_nb = ($__cidp_is_off || $__cidp_is_lag || $__cidp_buf_cnt > 0);
?>
<div id="cidpGlobalNetworkBannerSlot">
<?php if ($__cidp_show_nb):
    $__nbWrapCls = $__cidp_is_off
        ? 'bg-rose-50 border-rose-300 text-rose-900'
        : ($__cidp_is_lag ? 'bg-amber-50 border-amber-300 text-amber-900' : 'bg-sky-50 border-sky-300 text-slate-900');
    $__nbIconCls = $__cidp_is_off
        ? 'bg-rose-600 text-white'
        : ($__cidp_is_lag ? 'bg-amber-500 text-white' : 'bg-[#0170b9] text-white');
    $__nbTitle = $__cidp_is_off
        ? 'MODE SIMULASI SERVER OFFLINE (BCP EDGE BUFFER AKTIF)'
        : ($__cidp_is_lag ? 'MODE SIMULASI SERVER LAG (+1.500ms LATENSI EKSTERNAL AKTIF)' : 'ANTREAN EDGE BUFFER BCP MENUNGGU PEMULIHAN');
    $__nbDesc = $__cidp_is_off
        ? "Transaksi eksternal (Pre-Advice, CEISA/D/O, Pembayaran Billing, & Telemetri IoT) ditampung sementara di Edge Buffer ({$__cidp_buf_cnt} antrean, 0% data hilang) sampai koneksi dipulihkan."
        : ($__cidp_is_lag
            ? "Seluruh request API mengalami jeda 1.500 ms untuk menyimulasikan jaringan lambat (tetap auto-retry & berhasil)."
            : "Terdapat {$__cidp_buf_cnt} transaksi di Edge Buffer hasil mode Offline / Surge yang siap diputar ulang (RPO=0).");
?>
<div id="cidpGlobalNetworkBanner" class="rounded-xl border px-3.5 py-2.5 shadow-2xs flex flex-wrap items-center justify-between gap-2.5 text-xs <?= $__nbWrapCls ?>">
    <div class="flex items-center gap-2.5 min-w-0 flex-1">
        <div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 <?= $__nbIconCls ?>">
            <i class="fa-solid <?= $__cidp_is_off ? 'fa-cloud-bolt' : ($__cidp_is_lag ? 'fa-hourglass-half' : 'fa-clock-rotate-left') ?>"></i>
        </div>
        <div class="min-w-0">
            <div class="font-extrabold text-[11px] tracking-wide uppercase"><?= $__nbTitle ?></div>
            <p class="text-[11px] opacity-90 leading-snug mt-0.5"><?= htmlspecialchars($__nbDesc) ?></p>
        </div>
    </div>
    <div class="flex items-center gap-2 shrink-0">
        <a href="dashboard.php?page=integration&tab=dlq" class="px-2.5 py-1.5 rounded-lg bg-white/90 hover:bg-white border border-slate-300 text-slate-800 font-bold text-[11px] transition">
            Buka Tab DLQ
        </a>
        <button type="button" onclick="window.cidpRestoreOnlineFromBanner(this)" class="px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-[#004b87] text-white font-extrabold text-[11px] transition inline-flex items-center gap-1.5 cursor-pointer shadow-2xs">
            <i class="fa-solid fa-cloud-arrow-up text-emerald-400"></i>
            <span>Pulihkan Normal Online<?= $__cidp_buf_cnt > 0 ? " &amp; Replay ({$__cidp_buf_cnt})" : '' ?></span>
        </button>
    </div>
</div>
<?php endif; ?>
</div>
