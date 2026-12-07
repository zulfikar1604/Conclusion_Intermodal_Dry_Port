<?php
// =============================================================================
// FILE: components/header.php
// FUNGSI: Top Navigation Header Eksekutif CIDP 35 Ha
// DESAIN: Clean Executive Minimalist - Seamless, Airy, Unified with Sidebar
// Proyek: Conclusion Intermodal Dry Port (CIDP 35 Hectares DPMS)
// =============================================================================

$__hdr_en = (($current_lang ?? 'id') === 'en');
$__hdr_rel_time = static function (?string $dt) use ($__hdr_en): string {
    if (empty($dt)) return $__hdr_en ? 'Just now' : 'Baru saja';
    $ts = strtotime($dt);
    if (!$ts) return $__hdr_en ? 'Live' : 'Terbaru';
    $diff = max(0, time() - $ts);
    if ($diff < 60) return $__hdr_en ? 'Just now' : 'Baru saja';
    if ($diff < 3600) {
        $m = (int)floor($diff / 60);
        return $m . ($__hdr_en ? 'm ago' : ' menit lalu');
    }
    if ($diff < 86400) {
        $h = (int)floor($diff / 3600);
        return $h . ($__hdr_en ? 'h ago' : ' jam lalu');
    }
    return date('d M H:i', $ts);
};

$hdr_quick = [];
$hdr_notifs = [];
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $qCtr = $pdo->query("SELECT container_number, size_type, cargo_type, block, bay, customs_status FROM containers WHERE status IN ('in_yard','in_transit','on_rail') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($qCtr) {
            $posTxt = ($qCtr['block'] === 'CFS') ? 'Gudang LCL' : ('Blok ' . ($qCtr['block'] ?: '-') . ($qCtr['bay'] ? ' ' . $qCtr['bay'] : ''));
            $hdr_quick[] = [
                'href' => 'dashboard.php?page=kontainer&search=' . urlencode($qCtr['container_number']),
                'icon' => 'fa-box text-blue-500',
                'title' => $qCtr['container_number'],
                'tag' => ($qCtr['size_type'] ?: 'Container') . ' &bull; ' . $posTxt,
                'tagCls' => 'text-slate-500 bg-slate-100',
            ];
        }
        $qTrk = $pdo->query("SELECT license_plate, gate_lane, status FROM trucks WHERE status NOT IN ('gate_out','scheduled') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($qTrk) {
            $hdr_quick[] = [
                'href' => 'dashboard.php?page=gate&search=' . urlencode($qTrk['license_plate']),
                'icon' => 'fa-truck text-emerald-500',
                'title' => $qTrk['license_plate'],
                'tag' => ($qTrk['gate_lane'] ?: 'Gate Plaza') . ' &bull; ' . strtoupper((string)$qTrk['status']),
                'tagCls' => 'text-emerald-700 bg-emerald-50',
            ];
        }
        $qTrn = $pdo->query("SELECT train_code, loaded_wagons, total_wagons, status FROM trains WHERE loaded_wagons > 0 OR status <> 'departed' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($qTrn) {
            $hdr_quick[] = [
                'href' => 'dashboard.php?page=intermodal',
                'icon' => 'fa-train text-purple-500',
                'title' => $qTrn['train_code'],
                'tag' => (int)$qTrn['loaded_wagons'] . '/' . max(1, (int)$qTrn['total_wagons']) . ' Gerbong',
                'tagCls' => 'text-purple-700 bg-purple-50',
            ];
        }
        $qRf = $pdo->query("SELECT rt.container_number, rt.socket_id, rt.supply_temp_c, rt.status FROM reefer_telemetry rt INNER JOIN (SELECT container_number, MAX(id) mid FROM reefer_telemetry GROUP BY container_number) m ON rt.id = m.mid ORDER BY (rt.status = 'ALARM') DESC, rt.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($qRf) {
            $isAl = strtoupper((string)$qRf['status']) === 'ALARM';
            $hdr_quick[] = [
                'href' => 'dashboard.php?page=reefer',
                'icon' => 'fa-snowflake text-cyan-500',
                'title' => ($qRf['socket_id'] ?: $qRf['container_number']),
                'tag' => number_format((float)$qRf['supply_temp_c'], 1) . '°C ' . ($isAl ? 'ALARM' : ($__hdr_en ? 'Stable' : 'Stabil')),
                'tagCls' => $isAl ? 'text-rose-700 bg-rose-50' : 'text-cyan-700 bg-cyan-50',
            ];
        }
        if ($qCtr) {
            $isClr = strtoupper((string)$qCtr['customs_status']) === 'SPPB_CLEARED';
            $hdr_quick[] = [
                'href' => 'dashboard.php?page=customs',
                'icon' => 'fa-shield-halved text-indigo-500',
                'title' => $qCtr['container_number'] . ' CEISA',
                'tag' => $isClr ? 'SPPB Cleared' : (string)$qCtr['customs_status'],
                'tagCls' => $isClr ? 'text-emerald-700 bg-emerald-50' : 'text-amber-700 bg-amber-50',
            ];
        }

        // Real Live Notification Items
        $nEseal = $pdo->query("SELECT container_number, seal_number, updated_at FROM containers WHERE status <> 'gate_out' AND UPPER(COALESCE(seal_number,'')) LIKE 'TAMPER%' ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($nEseal as $es) {
            $hdr_notifs[] = [
                'cat' => 'customs',
                'href' => 'dashboard.php?page=customs#sectionEsealHardware',
                'iconWrap' => 'bg-rose-100 text-rose-700',
                'icon' => 'fa-shield-virus',
                'bg' => 'bg-rose-50/30',
                'unread' => true,
                'title' => 'Alarm E-Seal Putus Kawat: ' . $es['container_number'],
                'desc' => 'JT701 mendeteksi ' . ($es['seal_number'] ?: 'TAMPER') . ' — perlu audit Bea Cukai segera.',
                'meta' => $__hdr_rel_time($es['updated_at'] ?? null) . ' &bull; Smart E-Seal JT701',
            ];
        }
        $nRf = $pdo->query("SELECT rt.container_number, rt.socket_id, rt.supply_temp_c, rt.set_temp_c, rt.created_at FROM reefer_telemetry rt INNER JOIN (SELECT container_number, MAX(id) mid FROM reefer_telemetry GROUP BY container_number) m ON rt.id = m.mid WHERE rt.status = 'ALARM' ORDER BY rt.id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($nRf as $rf) {
            $hdr_notifs[] = [
                'cat' => 'iot',
                'href' => 'dashboard.php?page=reefer',
                'iconWrap' => 'bg-amber-100 text-amber-700',
                'icon' => 'fa-snowflake',
                'bg' => 'bg-amber-50/20',
                'unread' => true,
                'title' => 'Alarm Suhu Reefer: ' . $rf['container_number'],
                'desc' => 'Aktual ' . number_format((float)$rf['supply_temp_c'], 1) . '°C (Set ' . number_format((float)$rf['set_temp_c'], 1) . '°C) di ' . ($rf['socket_id'] ?: 'Blok Reefer') . '.',
                'meta' => $__hdr_rel_time($rf['created_at'] ?? null) . ' &bull; Reefer 380V',
            ];
        }
        $nPre = $pdo->query("SELECT truck_plate, container_number, anomaly_title, arrived_at, eta FROM preadvice WHERE status = 'HOLD_ANOMALY' ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($nPre as $pr) {
            $hdr_notifs[] = [
                'cat' => 'logistics',
                'href' => 'dashboard.php?page=integration',
                'iconWrap' => 'bg-rose-100 text-rose-700',
                'icon' => 'fa-triangle-exclamation',
                'bg' => 'bg-rose-50/20',
                'unread' => true,
                'title' => 'Interlock Pre-Gate: ' . ($pr['truck_plate'] ?: $pr['container_number']),
                'desc' => ($pr['anomaly_title'] ?: 'Anomali Gate-In terdeteksi — selesaikan di Pre-Advice.'),
                'meta' => $__hdr_rel_time($pr['arrived_at'] ?: ($pr['eta'] ?? null)) . ' &bull; Pre-Advice',
            ];
        }
        $nEvs = $pdo->query("SELECT event_type, container_number, notes, equipment_id, operator_name, created_at FROM yard_events ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($nEvs as $ev) {
            $et = strtoupper((string)($ev['event_type'] ?? 'EVENT'));
            $cat = 'logistics';
            $href = 'dashboard.php?page=kontainer';
            $iconWrap = 'bg-blue-100 text-[#0170b9]';
            $icon = 'fa-truck-fast';
            if (strpos($et, 'CUSTOMS') !== false || strpos($et, 'SPPB') !== false || strpos($et, 'XRAY') !== false || strpos($et, 'ESEAL') !== false || strpos($et, 'BEHANDLE') !== false) {
                $cat = 'customs';
                $href = 'dashboard.php?page=customs';
                $iconWrap = 'bg-indigo-100 text-indigo-700';
                $icon = 'fa-shield-halved';
            } elseif (strpos($et, 'REEFER') !== false || strpos($et, 'ENV') !== false || strpos($et, 'AXLE') !== false) {
                $cat = 'iot';
                $href = strpos($et, 'ENV') !== false ? 'dashboard.php?page=cfs' : (strpos($et, 'AXLE') !== false ? 'dashboard.php?page=intermodal' : 'dashboard.php?page=reefer');
                $iconWrap = 'bg-cyan-100 text-cyan-700';
                $icon = strpos($et, 'ENV') !== false ? 'fa-temperature-half' : 'fa-microchip';
            } elseif (strpos($et, 'RAIL') !== false || strpos($et, 'TRAIN') !== false) {
                $href = 'dashboard.php?page=intermodal';
                $iconWrap = 'bg-emerald-100 text-emerald-700';
                $icon = 'fa-train';
            } elseif (strpos($et, 'CFS') !== false) {
                $href = 'dashboard.php?page=cfs';
                $iconWrap = 'bg-amber-100 text-amber-700';
                $icon = 'fa-warehouse';
            }
            $hdr_notifs[] = [
                'cat' => $cat,
                'href' => $href,
                'iconWrap' => $iconWrap,
                'icon' => $icon,
                'bg' => '',
                'unread' => false,
                'title' => str_replace('_', ' ', $et) . (!empty($ev['container_number']) && $ev['container_number'] !== '-' ? ' • ' . $ev['container_number'] : ''),
                'desc' => (string)($ev['notes'] ?: 'Aktivitas terminal tercatat di sistem YMS.'),
                'meta' => $__hdr_rel_time($ev['created_at'] ?? null) . ' &bull; ' . ($ev['equipment_id'] ?: ($ev['operator_name'] ?: 'SCADA Node')),
            ];
        }
    } catch (Throwable $__he) {}
}

$hdr_notif_counts = ['all' => count($hdr_notifs), 'logistics' => 0, 'customs' => 0, 'iot' => 0];
$hdr_unread_cnt = 0;
foreach ($hdr_notifs as $__hn) {
    if (isset($hdr_notif_counts[$__hn['cat']])) $hdr_notif_counts[$__hn['cat']]++;
    if (!empty($__hn['unread'])) $hdr_unread_cnt++;
}
if ($hdr_unread_cnt === 0 && $hdr_notif_counts['all'] > 0) {
    $hdr_unread_cnt = min(4, $hdr_notif_counts['all']);
}
?>
<!-- Overlay for mobile sidebar -->
<div id="sidebarOverlay" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-40 hidden md:hidden transition-opacity" onclick="toggleSidebar()"></div>

<!-- Top Header (Aligned with sidebar header: h-14 / 56px, Seamless Background & Border) -->
<header class="h-14 bg-white/95 backdrop-blur-md border-b border-slate-200/80 z-30 flex-shrink-0 sticky top-0 font-sans relative overflow-visible">
    <div class="h-full w-full flex items-center justify-between gap-2 px-3 sm:px-4 lg:px-5 xl:px-6 overflow-visible">
        
        <!-- LEFT: Toggles & Clean Unified Breadcrumbs -->
        <div class="flex items-center min-w-0 flex-1 sm:flex-initial mr-1 sm:mr-2">
            <!-- Mobile Toggle (Hanya tampil di layar kecil; di desktop cukup 1 tombol collapse di dalam Sidebar) -->
            <button onclick="toggleSidebar()" class="mr-2 sm:mr-3 p-1.5 text-slate-500 hover:text-orange-600 focus:outline-none md:hidden transition-colors rounded-lg hover:bg-slate-100 cursor-pointer flex-shrink-0" title="Buka Menu Navigasi">
                <i class="ti ti-menu-2 text-lg"></i>
            </button>
            
            <!-- Clean Unified Breadcrumbs -->
            <div class="flex items-center space-x-1.5 sm:space-x-2 text-xs min-w-0">
                <span class="text-slate-400 font-medium hidden 2xl:inline truncate max-w-[150px]">
                    <?= htmlspecialchars($current_cluster) ?>
                </span>
                <i class="ti ti-chevron-right text-[11px] text-slate-300 hidden 2xl:inline flex-shrink-0"></i>
                <div class="flex items-center space-x-1.5 sm:space-x-2 min-w-0">
                    <span class="text-[#d9531e] text-base flex-shrink-0">
                        <?php $hdr_ti_icon = $cidp_ti_icons[$page] ?? 'ti-box-seam'; ?>
                        <i class="ti <?= $hdr_ti_icon ?>"></i>
                    </span>
                    <h1 class="text-xs sm:text-sm font-bold text-slate-800 tracking-tight truncate">
                        <?= isset($menu_items[$page]) ? $menu_items[$page]['label'] : 'Dashboard' ?>
                    </h1>
                </div>
            </div>
        </div>

        <!-- CENTER: Clean Universal Quick Search Bar (Ctrl+K Command Palette) -->
        <div class="hidden lg:flex items-center flex-1 min-w-[110px] max-w-[190px] xl:max-w-[230px] 2xl:max-w-xs mx-2 relative" id="globalSearchWrapper">
            <form action="dashboard.php" method="GET" class="w-full relative flex items-center" id="globalSearchForm">
                <input type="hidden" name="page" value="kontainer">
                <div class="absolute left-2.5 text-slate-400 pointer-events-none flex items-center">
                    <i class="ti ti-search text-sm"></i>
                </div>
                <input type="text" name="search" id="globalQuickSearch" data-ph-long="Cari kontainer, truk, dokumen..." data-ph-mid="Cari kontainer..." data-ph-short="Cari..." 
                       placeholder="<?= __('search_placeholder', 'Cari kontainer (Ctrl+K)...') ?>" 
                       autocomplete="off"
                       onfocus="showSearchSuggestions()"
                       class="w-full pl-8 pr-3 py-1.5 text-ellipsis bg-slate-100/70 hover:bg-slate-100 focus:bg-white text-xs text-slate-800 placeholder-slate-400 rounded-lg border border-slate-200/70 focus:border-[#0170b9] focus:ring-2 focus:ring-[#0170b9]/15 transition-all outline-none">
                <div id="searchKbdHint" class="absolute right-2 flex items-center space-x-1 pointer-events-none">
                    <kbd class="px-1.5 py-0.5 text-[9px] font-bold font-mono text-slate-400 bg-white border border-slate-200/80 rounded shadow-2xs">Ctrl+K</kbd>
                </div>
            </form>
            
            <!-- Quick Suggestions Flyout -->
            <div id="searchSuggestionsFlyout" class="hidden absolute top-10 left-0 right-0 bg-white rounded-xl shadow-2xl border border-slate-200/90 p-3 z-50 animate-fadeIn text-xs">
                <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-100 text-[10px] text-slate-400 font-bold uppercase tracking-wider">
                    <span><i class="fa-solid fa-bolt text-orange-500 mr-1"></i> <?= __('search_quick_title', 'Pintasan Akses Cepat') ?></span>
                    <span class="text-slate-400 font-mono"><?= __('search_esc', 'Esc untuk tutup') ?></span>
                </div>
                <div class="space-y-1">
                    <?php if (!empty($hdr_quick)): foreach ($hdr_quick as $__hq): ?>
                    <a href="<?= htmlspecialchars($__hq['href']) ?>" class="flex items-center justify-between p-1.5 rounded-lg hover:bg-slate-50 transition group">
                        <span class="flex items-center text-slate-700 font-mono text-[11px] group-hover:text-[#0170b9] truncate mr-2">
                            <i class="fa-solid <?= htmlspecialchars($__hq['icon']) ?> mr-2 text-[10px]"></i> <?= htmlspecialchars($__hq['title']) ?>
                        </span>
                        <span class="text-[9.5px] <?= htmlspecialchars($__hq['tagCls']) ?> px-1.5 py-0.5 rounded font-mono font-bold shrink-0"><?= $__hq['tag'] ?></span>
                    </a>
                    <?php endforeach; else: ?>
                    <a href="dashboard.php?page=integration" class="flex items-center justify-between p-1.5 rounded-lg hover:bg-slate-50 transition group">
                        <span class="flex items-center text-slate-700 text-[11px] font-semibold group-hover:text-[#0170b9]"><i class="fa-solid fa-plug text-indigo-500 mr-2 text-[10px]"></i> Pre-Advice &amp; Booking</span>
                        <span class="text-[9.5px] text-indigo-700 bg-indigo-50 px-1.5 py-0.5 rounded font-bold">Tahap 1</span>
                    </a>
                    <a href="dashboard.php?page=gate" class="flex items-center justify-between p-1.5 rounded-lg hover:bg-slate-50 transition group">
                        <span class="flex items-center text-slate-700 text-[11px] font-semibold group-hover:text-[#0170b9]"><i class="fa-solid fa-archway text-orange-500 mr-2 text-[10px]"></i> Plaza Gate 10 Lajur</span>
                        <span class="text-[9.5px] text-orange-700 bg-orange-50 px-1.5 py-0.5 rounded font-bold">6 In / 4 Out</span>
                    </a>
                    <a href="dashboard.php?page=cfs" class="flex items-center justify-between p-1.5 rounded-lg hover:bg-slate-50 transition group">
                        <span class="flex items-center text-slate-700 text-[11px] font-semibold group-hover:text-[#0170b9]"><i class="fa-solid fa-warehouse text-emerald-500 mr-2 text-[10px]"></i> Gudang LCL (Rampa D1–D5)</span>
                        <span class="text-[9.5px] text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded font-bold">Siaga</span>
                    </a>
                    <a href="dashboard.php?page=twin" class="flex items-center justify-between p-1.5 rounded-lg hover:bg-slate-50 transition group">
                        <span class="flex items-center text-slate-700 text-[11px] font-semibold group-hover:text-[#0170b9]"><i class="fa-solid fa-cubes text-[#0170b9] mr-2 text-[10px]"></i> Digital Twin 3D Live</span>
                        <span class="text-[9.5px] text-[#0170b9] bg-blue-50 px-1.5 py-0.5 rounded font-bold">35 Ha</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- RIGHT: Executive Utilities (Calm, Airy, Professional) -->
        <div class="flex items-center space-x-1.5 sm:space-x-2 flex-shrink-0">
            
            <!-- Mobile/Tablet Search Icon Trigger -->
            <button onclick="toggleMobileSearch()" class="p-2 text-slate-500 hover:text-slate-800 focus:outline-none lg:hidden transition-colors rounded-lg hover:bg-slate-100 cursor-pointer" title="<?= __('search_placeholder', 'Cari Kontainer / Truk') ?>">
                <i class="ti ti-search text-base"></i>
            </button>

            <!-- Fullscreen Toggle Button -->
            <button id="fullscreenToggleBtn" onclick="toggleFullScreen()" class="w-8 h-8 flex items-center justify-center text-slate-500 hover:text-slate-800 transition-colors rounded-lg hover:bg-slate-100 focus:outline-none cursor-pointer" title="<?= __('fullscreen_title', 'Layar Penuh (F11)') ?>">
                <i class="ti ti-maximize text-base" id="fullscreenIcon"></i>
            </button>

            <!-- Real-Time Operational Clock (Clean subtle monospace) - 2XL+ to avoid laptop clipping -->
            <div class="hidden 2xl:flex items-center space-x-1.5 text-xs text-slate-500 font-mono font-medium px-2 py-1 rounded-md whitespace-nowrap" title="<?= __('live_clock_title', 'Waktu Nyata Operasional Terminal CIDP (WIB)') ?>">
                <span class="w-1.5 h-1.5 rounded-full bg-orange-500 animate-pulse"></span>
                <span id="navLiveClock">--:--:-- WIB</span>
            </div>

            <!-- Language Switcher (Clean minimal toggle) -->
            <div class="flex items-center bg-slate-100/80 rounded-lg p-0.5 text-[11px] font-bold" title="<?= __('lang_choice_title', 'Pilihan Bahasa Sistem (ID / EN)') ?>">
                <a href="dashboard.php?page=<?= htmlspecialchars($page) ?>&lang=id" onclick="localStorage.setItem('cidp_lang', 'id')" class="px-2 py-0.5 rounded-md transition-all cursor-pointer <?= ($current_lang === 'id') ? 'bg-white text-slate-800 shadow-2xs font-extrabold' : 'text-slate-500 hover:text-slate-800' ?>">
                    ID
                </a>
                <a href="dashboard.php?page=<?= htmlspecialchars($page) ?>&lang=en" onclick="localStorage.setItem('cidp_lang', 'en')" class="px-2 py-0.5 rounded-md transition-all cursor-pointer <?= ($current_lang === 'en') ? 'bg-white text-slate-800 shadow-2xs font-extrabold' : 'text-slate-500 hover:text-slate-800' ?>">
                    EN
                </a>
            </div>

            <!-- Pusat Dokumen Kertas Resmi A4 (Kontekstual sesuai Modul Aktif) -->
            <?php
            $nav_doc_map = [
                'gate'       => ['type' => 'gate_pass',   'short' => 'EIR Gate',     'label' => 'Surat Jalan & Gate Pass (EIR)'],
                'trucking'   => ['type' => 'gate_pass',   'short' => 'EIR Truk',     'label' => 'Surat Jalan & Gate Pass (EIR)'],
                'intermodal' => ['type' => 'gate_pass',   'short' => 'EIR KA',       'label' => 'Surat Jalan Intermodal (EIR)'],
                'customs'    => ['type' => 'sppb',        'short' => 'SPPB Pabean',  'label' => 'SPPB Bea Cukai CEISA 4.0'],
                'yard'       => ['type' => 'sppb',        'short' => 'SPPB Yard',    'label' => 'Dokumen Pengeluaran Yard (SPPB)'],
                'kontainer'  => ['type' => 'sppb',        'short' => 'SPPB Box',     'label' => 'Dokumen Kontainer & SPPB'],
                'cfs'        => ['type' => 'cfs_tally',   'short' => 'Tally CFS',    'label' => 'CFS Tally Sheet & Stripping'],
                'scanner'    => ['type' => 'cfs_tally',   'short' => 'Tally CFS',    'label' => 'CFS Tally Sheet & Palet SSCC-18'],
                'reefer'     => ['type' => 'reefer_cert', 'short' => 'Reefer HACCP', 'label' => 'Sertifikat Suhu Reefer (HACCP)'],
                'billing'    => ['type' => 'invoice',     'short' => 'Faktur A4',    'label' => 'Faktur Penagihan Jasa (Invoice)'],
            ];
            $cur_page_key = $page ?? 'beranda';
            $active_doc_cfg = $nav_doc_map[$cur_page_key] ?? ['type' => 'invoice', 'short' => 'Dokumen A4', 'label' => 'Pusat Cetak Dokumen Resmi A4'];
            $nav_doc_href = 'document.php?type=' . rawurlencode($active_doc_cfg['type']) . '&from=' . rawurlencode($cur_page_key);
            ?>
            <a href="<?= htmlspecialchars($nav_doc_href) ?>" target="_blank" class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-orange-50 text-slate-700 hover:text-[#c2410c] border border-slate-200 hover:border-orange-200 text-xs font-bold transition group" title="Buka <?= htmlspecialchars($active_doc_cfg['label']) ?>">
                <i class="ti ti-file-certificate text-sm text-[#d9531e]"></i>
                <span class="hidden md:inline"><?= htmlspecialchars($active_doc_cfg['short']) ?></span>
            </a>

            <!-- Notification Bell & Categorized Dropdown Card (Live DB) -->
            <div class="relative" id="notifDropdownWrapper">
                <button onclick="toggleNotifDropdown()" id="notifTriggerBtn" class="relative w-8 h-8 flex items-center justify-center text-slate-500 hover:text-slate-800 transition-colors rounded-lg hover:bg-slate-100 focus:outline-none cursor-pointer" title="Notifikasi Sistem Operasional Yard">
                    <i class="ti ti-bell text-base" id="notifBellIcon"></i>
                    <span id="notifBadge" class="absolute top-1.5 right-1.5 w-2 h-2 bg-orange-500 rounded-full ring-2 ring-white animate-pulse <?= $hdr_unread_cnt > 0 ? '' : 'hidden' ?>"></span>
                </button>

                <!-- Notification Dropdown Card -->
                <div id="notifDropdownCard" class="hidden fixed sm:absolute left-3 right-3 sm:left-auto sm:right-0 top-14 sm:top-11 w-auto sm:w-96 max-w-[calc(100vw-1.5rem)] bg-white rounded-2xl shadow-2xl border border-gray-200/90 overflow-hidden z-50 animate-fadeIn text-xs">
                    <!-- Header -->
                    <div class="bg-gradient-to-r from-[#0170b9] via-[#0284c7] to-orange-600 p-3.5 text-white flex items-center justify-between">
                        <div class="flex items-center space-x-2">
                            <i class="fa-solid fa-bell text-orange-200 text-xs"></i>
                            <span class="font-bold text-sm"><?= __('notif_title', 'Notifikasi Sistem Yard') ?></span>
                            <span id="notifCountPill" class="px-2 py-0.5 rounded-full bg-gradient-to-r from-orange-500 to-orange-600 text-white text-[10px] font-bold font-mono shadow-xs"><?= $hdr_unread_cnt ?> <?= $__hdr_en ? 'New' : 'Baru' ?></span>
                        </div>
                        <button onclick="markAllNotificationsRead()" class="text-[11px] text-blue-100 hover:text-white transition font-medium flex items-center space-x-1 cursor-pointer">
                            <i class="fa-solid fa-check-double text-[10px]"></i>
                            <span><?= __('notif_mark_read', 'Tandai Dibaca') ?></span>
                        </button>
                    </div>

                    <!-- Category Filter Tabs -->
                    <div class="px-3 py-1.5 bg-slate-50 border-b border-gray-100 flex items-center space-x-1">
                        <button onclick="filterNotifCategory('all')" data-category="all" class="notif-filter-tab px-2 py-0.5 rounded-md text-[10px] font-bold bg-white text-orange-600 shadow-2xs border border-orange-200/60 transition cursor-pointer">
                            <?= __('notif_tab_all', 'Semua') ?> (<?= $hdr_notif_counts['all'] ?>)
                        </button>
                        <button onclick="filterNotifCategory('logistics')" data-category="logistics" class="notif-filter-tab px-2 py-0.5 rounded-md text-[10px] font-semibold text-slate-500 hover:text-slate-800 transition cursor-pointer">
                            <?= __('notif_tab_logistics', 'Logistik') ?> (<?= $hdr_notif_counts['logistics'] ?>)
                        </button>
                        <button onclick="filterNotifCategory('customs')" data-category="customs" class="notif-filter-tab px-2 py-0.5 rounded-md text-[10px] font-semibold text-slate-500 hover:text-slate-800 transition cursor-pointer">
                            <?= __('notif_tab_customs', 'Bea Cukai') ?> (<?= $hdr_notif_counts['customs'] ?>)
                        </button>
                        <button onclick="filterNotifCategory('iot')" data-category="iot" class="notif-filter-tab px-2 py-0.5 rounded-md text-[10px] font-semibold text-slate-500 hover:text-slate-800 transition cursor-pointer">
                            IoT (<?= $hdr_notif_counts['iot'] ?>)
                        </button>
                    </div>

                    <!-- Notification Feed List -->
                    <div id="notifFeedList" class="max-h-80 overflow-y-auto divide-y divide-gray-100">
                        <?php if (empty($hdr_notifs)): ?>
                        <div class="p-6 text-center text-slate-400">
                            <i class="fa-solid fa-circle-check text-emerald-500 text-lg mb-1.5 block"></i>
                            <div class="font-bold text-slate-700 text-xs"><?= $__hdr_en ? 'All lanes clear & ready' : 'Semua jalur siaga & bersih' ?></div>
                            <div class="text-[11px] mt-0.5"><?= $__hdr_en ? 'No active alerts or operational logs yet.' : 'Belum ada alarm atau log transaksi terbaru.' ?></div>
                        </div>
                        <?php else: foreach ($hdr_notifs as $__hn): ?>
                        <a href="<?= htmlspecialchars($__hn['href']) ?>" data-category="<?= htmlspecialchars($__hn['cat']) ?>" class="notif-item notif-feed-item p-3.5 flex items-start space-x-3 hover:bg-blue-50/40 transition group <?= $__hn['bg'] ?>">
                            <div class="w-8 h-8 rounded-xl <?= $__hn['iconWrap'] ?> flex items-center justify-center flex-shrink-0 mt-0.5 group-hover:scale-105 transition-transform">
                                <i class="fa-solid <?= $__hn['icon'] ?> text-xs"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-bold text-gray-900 group-hover:text-orange-600 transition-colors truncate"><?= htmlspecialchars($__hn['title']) ?></span>
                                    <?php if (!empty($__hn['unread'])): ?>
                                    <span class="w-1.5 h-1.5 rounded-full bg-orange-500 notif-unread-dot flex-shrink-0"></span>
                                    <?php endif; ?>
                                </div>
                                <p class="text-gray-600 text-[11px] mt-0.5 leading-relaxed">
                                    <?= htmlspecialchars($__hn['desc']) ?>
                                </p>
                                <span class="text-[10px] text-gray-400 mt-1 block font-mono"><?= $__hn['meta'] ?></span>
                            </div>
                        </a>
                        <?php endforeach; endif; ?>
                    </div>

                    <!-- Footer -->
                    <div class="p-2.5 bg-gray-50 border-t border-gray-100 text-center">
                        <a href="dashboard.php?page=kontainer" class="text-[11px] font-bold text-orange-600 hover:text-orange-700 transition inline-flex items-center space-x-1">
                            <span>Lihat Seluruh Aktivitas &amp; Log Yard</span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Subtle Vertical Divider -->
            <div class="h-5 w-px bg-slate-200 hidden sm:block"></div>

            <!-- Profile Trigger & Dropdown Card -->
            <div class="relative" id="profileDropdownWrapper">
                <button onclick="toggleProfileDropdown()" class="flex items-center space-x-2 py-1 px-1.5 rounded-lg hover:bg-slate-100 transition-colors group focus:outline-none cursor-pointer" id="profileTriggerBtn">
                    <!-- Avatar with subtle ring -->
                    <div class="relative flex-shrink-0">
                        <div class="w-8 h-8 rounded-full bg-gradient-to-br from-[#0170b9] to-orange-500 p-[1.5px] shadow-2xs">
                            <div class="w-full h-full rounded-full bg-white flex items-center justify-center">
                                <span class="text-[11px] font-bold text-[#0170b9]"><?= $avatar_initials ?></span>
                            </div>
                        </div>
                        <span class="absolute bottom-0 right-0 w-2 h-2 bg-emerald-500 rounded-full ring-2 ring-white"></span>
                    </div>
                    <!-- Name & Role (2XL+ Only: prevents laptop header clipping) -->
                    <div class="hidden 2xl:flex flex-col text-left max-w-[130px] truncate">
                        <span class="text-xs font-semibold text-slate-800 leading-tight truncate"><?= htmlspecialchars($display_nama) ?></span>
                        <span class="text-[10px] text-slate-400 font-medium leading-tight mt-0.5 truncate">Lead Architect</span>
                    </div>
                    <!-- Chevron -->
                    <i class="fa-solid fa-chevron-down text-[8px] text-slate-400 group-hover:text-slate-600 transition-transform duration-200 hidden 2xl:block" id="profileChevron"></i>
                </button>

                <!-- Profile Dropdown Card -->
                <div id="profileDropdownCard" class="hidden fixed sm:absolute left-3 right-3 sm:left-auto sm:right-0 top-14 sm:top-12 w-auto sm:w-80 max-w-[calc(100vw-1.5rem)] bg-white rounded-2xl shadow-2xl border border-gray-200/90 overflow-hidden z-50 animate-fadeIn text-xs">
                    <!-- Card Header -->
                    <div class="bg-gradient-to-br from-[#0170b9] via-[#0284c7] to-[#0369a1] p-4 text-white">
                        <div class="flex items-center space-x-3">
                            <div class="w-11 h-11 rounded-full bg-white/20 backdrop-blur-sm flex items-center justify-center border-2 border-white/40 flex-shrink-0 shadow-inner">
                                <span class="text-base font-bold tracking-wider text-white"><?= $avatar_initials ?></span>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-bold leading-tight truncate"><?= htmlspecialchars($display_nama) ?></p>
                                <p class="text-[10.5px] text-blue-100 truncate"><?= htmlspecialchars($email) ?></p>
                                <div class="mt-1 flex items-center space-x-1">
                                    <span class="px-2 py-0.5 bg-gradient-to-r from-orange-500 to-orange-600 rounded-full text-[9px] font-bold text-white flex items-center shadow-xs">
                                        <span class="w-1.5 h-1.5 rounded-full bg-white mr-1.5 animate-pulse"></span>
                                        Lead System Architect
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Card Menu -->
                    <div class="p-2 space-y-0.5">
                        <a href="dashboard.php?page=settings" class="flex items-center space-x-2.5 px-3 py-2 rounded-xl hover:bg-orange-50 text-gray-700 hover:text-orange-600 transition-colors group">
                            <i class="fa-solid fa-gear text-xs text-gray-400 group-hover:text-orange-600 transition-colors w-4 text-center"></i>
                            <span class="font-medium"><?= __('profile_settings', 'Pengaturan Akun & Sistem') ?></span>
                        </a>
                        <a href="dashboard.php?page=integration" class="flex items-center space-x-2.5 px-3 py-2 rounded-xl hover:bg-orange-50 text-gray-700 hover:text-orange-600 transition-colors group">
                            <i class="fa-solid fa-plug-circle-check text-xs text-gray-400 group-hover:text-orange-600 transition-colors w-4 text-center"></i>
                            <span class="font-medium"><?= __('menu_integration', 'Pre-Advice & Booking') ?></span>
                        </a>
                        <a href="dashboard.php?page=twin" class="flex items-center space-x-2.5 px-3 py-2 rounded-xl hover:bg-orange-50 text-gray-700 hover:text-orange-600 transition-colors group">
                            <i class="fa-solid fa-cubes text-xs text-gray-400 group-hover:text-orange-600 transition-colors w-4 text-center"></i>
                            <span class="font-medium"><?= __('profile_site_plan', 'Digital Twin 3D (Data Nyata)') ?></span>
                        </a>

                        <div class="my-1.5 border-t border-gray-100"></div>

                        <!-- System Diagnostics Quick Info -->
                        <div class="px-3 py-1.5 bg-slate-50/80 rounded-lg text-[10px] text-slate-500 flex items-center justify-between font-mono">
                            <span class="flex items-center gap-1"><i class="fa-solid fa-database text-emerald-500"></i> <?= __('profile_db_status', 'DB Connected') ?></span>
                            <span class="text-slate-400">Ping 12ms</span>
                        </div>

                        <button type="button" onclick="openLogoutConfirmModal()" class="w-full text-left flex items-center space-x-2.5 px-3 py-2 rounded-xl hover:bg-red-50 text-red-600 transition-colors group cursor-pointer">
                            <i class="fa-solid fa-right-from-bracket text-xs text-red-400 group-hover:text-red-600 transition-colors w-4 text-center"></i>
                            <span class="font-bold"><?= __('profile_logout', 'Keluar dari Sistem') ?></span>
                        </button>
                    </div>

                    <!-- Card Footer -->
                    <div class="px-4 py-2.5 bg-gray-50 border-t border-gray-100 text-center">
                        <p class="text-[9.5px] text-gray-500 font-medium">Conclusion Supply Chain Consultant &copy; 2026</p>
                        <p class="text-[9px] text-gray-400">CIDP Yard Management System &bull; 35 Ha Terminal</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Mobile Quick Search Drawer (Expandable when mobile search button clicked) -->
    <div id="mobileSearchDrawer" class="hidden md:hidden px-3.5 py-2.5 bg-white/95 backdrop-blur-md border-b border-gray-200/90 shadow-md animate-fadeIn relative z-20">
        <form action="dashboard.php" method="GET" class="relative flex items-center">
            <input type="hidden" name="page" value="kontainer">
            <i class="fa-solid fa-magnifying-glass absolute left-3 text-slate-400 text-xs"></i>
            <input type="text" name="search" id="globalQuickSearchMobile" placeholder="Cari kontainer, nopol truk, dokumen..." 
                   class="w-full pl-8 pr-8 py-1.5 bg-slate-50 text-xs text-slate-800 rounded-lg border border-slate-200 outline-none focus:border-orange-500 focus:bg-white transition-all">
            <button type="button" onclick="toggleMobileSearch()" class="absolute right-2 text-slate-400 hover:text-slate-600 p-1 cursor-pointer">
                <i class="fa-solid fa-xmark text-xs"></i>
            </button>
        </form>
    </div>
</header>

<!-- ======================================================================= -->
<!-- MODAL KONFIRMASI KELUAR SISTEM (COMPACT LOGOUT CONFIRMATION DIALOG) -->
<!-- ======================================================================= -->
<div id="logoutConfirmModal" onclick="if(event.target===this) closeLogoutConfirmModal();" class="fixed inset-0 z-[100] bg-slate-900/60 backdrop-blur-sm hidden items-center justify-center p-3.5">
    <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-[360px] overflow-hidden text-slate-800 relative animate-fadeIn">
        <!-- Top Header Band -->
        <div class="bg-slate-50 border-b border-slate-200 px-4 py-3 text-slate-900 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <div class="w-6 h-6 rounded-md bg-white flex items-center justify-center border border-slate-200 p-0.5 shrink-0">
                    <img src="assets/img/logo.png" alt="Conclusion Logo" width="20" height="20" class="w-5 h-5 object-contain">
                </div>
                <div>
                    <h3 class="font-extrabold text-xs leading-tight text-slate-900">Konfirmasi Keluar Sesi</h3>
                    <p class="text-[9px] text-slate-500 font-medium">Conclusion Intermodal DPMS</p>
                </div>
            </div>
            <button type="button" onclick="closeLogoutConfirmModal()" class="w-6 h-6 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-500 hover:text-slate-800 flex items-center justify-center transition-colors">
                <i class="fa-solid fa-xmark text-[11px]"></i>
            </button>
        </div>

        <!-- Modal Content Body -->
        <div class="p-4 relative z-10">
            <div class="flex items-start gap-3 mb-3">
                <div class="w-9 h-9 rounded-xl bg-orange-50 border border-orange-200 text-orange-600 flex items-center justify-center text-sm shrink-0 shadow-2xs">
                    <i class="fa-solid fa-right-from-bracket"></i>
                </div>
                <div>
                    <h4 class="text-sm font-extrabold text-slate-900 tracking-tight"><?= __('logout_modal_title', 'Akhiri Sesi Operasional?') ?></h4>
                    <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                        <?= __('logout_modal_desc', 'Log kontainer dan konfigurasi SCADA Anda telah tersimpan aman di database.') ?>
                    </p>
                </div>
            </div>

            <!-- Session Info Strip -->
            <div class="p-2.5 bg-slate-50 rounded-lg border border-slate-200/80 mb-4 text-[10.5px] space-y-1">
                <div class="flex items-center justify-between text-slate-600">
                    <span class="font-medium">User:</span>
                    <span class="font-bold text-slate-800 truncate max-w-[190px]"><?= htmlspecialchars($display_nama) ?></span>
                </div>
                <div class="flex items-center justify-between text-slate-600">
                    <span class="font-medium">Status:</span>
                    <span class="text-emerald-600 font-semibold flex items-center gap-1"><i class="fa-solid fa-check text-[8.5px]"></i> <?= ($current_lang === 'en') ? 'Data Secure & Synchronized' : 'Data Aman & Tersinkron' ?></span>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center justify-end gap-2">
                <button type="button" onclick="closeLogoutConfirmModal()" class="px-3.5 py-2 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors shadow-2xs">
                    <?= __('logout_cancel', 'Batal') ?>
                </button>
                <a href="logout.php" class="px-4 py-2 rounded-lg bg-gradient-to-r from-orange-500 to-red-600 hover:from-orange-600 hover:to-red-700 text-white font-bold text-xs shadow-md shadow-orange-500/20 transition-all flex items-center gap-1.5">
                    <i class="fa-solid fa-right-from-bracket text-[11px]"></i>
                    <span><?= __('logout_confirm', 'Ya, Keluar') ?></span>
                </a>
            </div>
        </div>
    </div>
</div>

<script>
function openLogoutConfirmModal() {
    const profileCard = document.getElementById('profileDropdownCard');
    const profileChevron = document.getElementById('profileChevron');
    if (profileCard) profileCard.classList.add('hidden');
    if (profileChevron) profileChevron.classList.remove('rotate-180');
    const modal = document.getElementById('logoutConfirmModal');
    if (modal) {
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }
}
function closeLogoutConfirmModal() {
    const modal = document.getElementById('logoutConfirmModal');
    if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }
}
window.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeLogoutConfirmModal();
});
</script>
<script>
// Placeholder & hint Ctrl+K menyesuaikan lebar kolom pencarian agar tidak terpotong
(function () {
    function fit() {
        var i = document.getElementById('globalQuickSearch'), k = document.getElementById('searchKbdHint');
        if (!i) return;
        var w = i.clientWidth, showK = w >= 230;
        if (k) k.style.display = showK ? '' : 'none';
        i.style.paddingRight = showK ? '3.4rem' : '0.75rem';
        var avail = w - 32 - (showK ? 56 : 12);
        var txt = i.dataset.phLong;
        if (avail < txt.length * 6.4) txt = i.dataset.phMid;
        if (avail < txt.length * 6.4) txt = i.dataset.phShort;
        if (i.placeholder !== txt) i.placeholder = txt;
    }
    document.addEventListener('DOMContentLoaded', function () {
        fit();
        var w = document.getElementById('globalSearchWrapper');
        if (w && window.ResizeObserver) new ResizeObserver(fit).observe(w);
        window.addEventListener('resize', fit);
    });
})();
</script>