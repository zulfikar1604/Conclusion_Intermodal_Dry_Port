<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Cek sesi login
if (!isset($_SESSION['login']) || $_SESSION['login'] !== true) {
    header("Location: index.php");
    exit;
}

// Preferensi bahasa sistem (id / en) & Mesin Lokalisasi
require_once __DIR__ . '/config/i18n.php';
require_once __DIR__ . '/config/rbac.php';

require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/api/preadvice_helper.php';
if (isset($pdo) && $pdo instanceof PDO) {
    ensure_integration_schema($pdo);
}
$db_stats = [
    'containers_in_yard' => 0,
    'total_containers' => 0,
    'total_gate_trucks' => 0,
    'loaded_wagons' => 0,
    'total_wagons' => 0,
    'reefer_count' => 0,
    'customs_total' => 0,
    'customs_cleared' => 0,
    'customs_pct' => 100.0,
    'cfs_active_jobs' => 0,
    'billing_paid' => 0,
    'blocks' => ['A' => 0, 'B' => 0, 'C' => 0, 'REEFER' => 0, 'DG' => 0],
    'recent_events' => [],
    'recent_containers' => []
];
try {
    $c_stmt = $pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard'");
    $db_stats['containers_in_yard'] = (int)$c_stmt->fetchColumn();

    $tot_c_stmt = $pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'expected'");
    $db_stats['total_containers'] = (int)$tot_c_stmt->fetchColumn();

    $t_stmt = $pdo->query("SELECT COUNT(*) FROM trucks WHERE status NOT IN ('gate_out', 'scheduled')");
    $db_stats['total_gate_trucks'] = (int)$t_stmt->fetchColumn();

    $w_stmt = $pdo->query("SELECT SUM(loaded_wagons), SUM(total_wagons) FROM trains");
    $row = $w_stmt->fetch(PDO::FETCH_NUM);
    if ($row) {
        $db_stats['loaded_wagons'] = (int)$row[0];
        $db_stats['total_wagons'] = (int)$row[1];
    }

    // Reefer containers count (aktif di dalam terminal, tidak termasuk 'expected')
    $rf_stmt = $pdo->query("SELECT COUNT(*) FROM containers WHERE status IN ('in_yard','in_transit') AND (LOWER(cargo_type) LIKE '%reefer%' OR UPPER(block) IN ('R', 'REEFER'))");
    $db_stats['reefer_count'] = (int)$rf_stmt->fetchColumn();

    // Customs clearance stats (hanya kontainer yang sudah masuk/selesai terminal)
    $db_stats['customs_total'] = $db_stats['total_containers'];
    $cust_clr_stmt = $pdo->query("SELECT COUNT(*) FROM containers WHERE status != 'expected' AND customs_status = 'SPPB_CLEARED'");
    $db_stats['customs_cleared'] = (int)$cust_clr_stmt->fetchColumn();
    if ($db_stats['customs_total'] > 0) {
        $db_stats['customs_pct'] = round(($db_stats['customs_cleared'] / $db_stats['customs_total']) * 100, 1);
    }

    // CFS active jobs
    $cfs_stmt = $pdo->query("SELECT COUNT(*) FROM cfs_jobs WHERE status != 'COMPLETED'");
    $db_stats['cfs_active_jobs'] = (int)$cfs_stmt->fetchColumn();

    // Billing revenue paid
    $bill_stmt = $pdo->query("SELECT COALESCE(SUM(total_amount), 0) FROM billing_invoices WHERE payment_status = 'PAID'");
    $db_stats['billing_paid'] = (float)$bill_stmt->fetchColumn();

    // Blocks occupancy
    $blk_stmt = $pdo->query("SELECT UPPER(block) as blk, COUNT(*) as cnt FROM containers WHERE status != 'expected' GROUP BY block");
    while ($b_row = $blk_stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($b_row['blk'])) {
            $db_stats['blocks'][$b_row['blk']] = (int)$b_row['cnt'];
        }
    }

    // Recent 5 yard events for Live Event Stream
    $ev_stmt = $pdo->query("SELECT * FROM yard_events ORDER BY id DESC LIMIT 5");
    $db_stats['recent_events'] = $ev_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Recent 5 containers for Consignment Tracking
    $rc_stmt = $pdo->query("SELECT * FROM containers WHERE status != 'expected' ORDER BY id DESC LIMIT 5");
    $db_stats['recent_containers'] = $rc_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {}


$login_toast_data = null;
if (isset($_SESSION['login_toast'])) {
    $login_toast_data = $_SESSION['login_toast'];
    unset($_SESSION['login_toast']); // Hanya tampil sekali saat login
}

$iduser = $_SESSION['iduser'] ?? 1;
$nama   = (!empty($_SESSION['nama']) && $_SESSION['nama'] !== 'Guest') ? $_SESSION['nama'] : 'Zulfikar Jafarudin Fatah';
$email  = $_SESSION['email'] ?? 'admin@cidp.ac.id';
$role   = cidp_current_role();

// Pembersihan nama display & inisial avatar eksekutif
$display_nama = trim(preg_replace('/\s*\(.*?\)\s*/', '', $nama));
$name_parts   = explode(' ', $display_nama);
$avatar_initials = strtoupper(substr($name_parts[0], 0, 1) . (count($name_parts) > 1 ? substr(end($name_parts), 0, 1) : substr($name_parts[0], 1, 1)));
if (empty($avatar_initials)) {
    $avatar_initials = 'ZF';
}

$page = $_GET['page'] ?? 'beranda';
if ($page === 'denah' || $page === 'simulator') {
    header('Location: dashboard.php?page=twin');
    exit;
}
$isTwinEmbed = ($page === 'twin' && (string)($_GET['embed'] ?? '') === '1');

// Badge & Deskripsi Peran Nyata (RBAC)
$__roleCatalog = cidp_role_catalog();
$__roleMeta    = $__roleCatalog[$role] ?? $__roleCatalog['user'];
$current_badge = ['label' => $__roleMeta['label'], 'color' => $__roleMeta['badge']];
$current_desc  = $__roleMeta['desc'];

// Menu Visibility Logic berbasis RBAC nyata
if (!function_exists('can_view')) {
    function can_view($menu, $role) {
        return cidp_can_view_menu((string)$menu, (string)$role);
    }
}

// Navigation Clusters: 5 Kluster Resmi DPMS (Bilingual via get_localized_menu_clusters)
$menu_clusters = get_localized_menu_clusters($current_lang);

// Flatten for routing and header titles
$menu_items = [];
foreach ($menu_clusters as $c_name => $items) {
    foreach ($items as $k => $v) {
        $menu_items[$k] = $v;
    }
}

// Active cluster for breadcrumb navigation
$current_cluster = __('cluster_yms');
foreach ($menu_clusters as $c_name => $c_items) {
    if (isset($c_items[$page])) {
        $current_cluster = $c_name;
        break;
    }
}

// Helper untuk format tanggal sesuai bahasa aktif
$tanggal_sekarang = get_localized_date($current_lang);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($current_lang) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CIDP DPMS — Conclusion Intermodal Dry Port Management System</title>
    <!-- Favicon -->
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    
    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- FontAwesome 6 & Tabler Icons (Offline Local Vendors) -->
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="assets/vendor/tabler-icons/tabler-icons.min.css?v=3.31.0">
    
    <!-- Chart.js (Offline Local Vendor) -->
    <script src="assets/vendor/chart.umd.min.js"></script>
    
    <!-- Tailwind CSS (Offline Local Vendor) -->
    <script src="assets/vendor/tailwindcss.js"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                    },
                    colors: {
                        // Palet Maritim CIDP: Selaras 100% dengan Landing Page & Sidebar Baru
                        'cdp-navy': '#004b87',
                        'cdp-dark': '#002f5e',
                        'cdp-blue': '#0170b9',
                        'cdp-light': '#f4f8fc',
                        'cdp-orange': '#ea580c',
                        'cdp-orange-light': '#fff7ed',
                        'ink': '#002f5e',
                        'ink-2': '#002447',
                        'paper': '#ffffff',
                        'brass': '#0170b9',
                        'brass-deep': '#004b87',
                    }
                }
            }
        }
    </script>
    <style>
        body { font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif; background-color: #f4f8fc; }
        .sidebar-transition { transition: width 0.3s ease-in-out; }
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
        ::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
        #sidebar nav { scrollbar-width: thin; scrollbar-color: rgba(148,163,184,.35) transparent; }
        #sidebar nav::-webkit-scrollbar { width: 3px; }
        #sidebar nav::-webkit-scrollbar-thumb { background: rgba(148,163,184,.35); border-radius: 10px; }
        #sidebar nav::-webkit-scrollbar-thumb:hover { background: rgba(100,116,139,.55); }
        /* Motif Batik Kawung Maritim global: menempel di container scroll <main>,
           sehingga menutupi seluruh area (termasuk gutter/padding) tanpa celah polos. */
        .cdp-batik-canvas {
            background-color: #f3f5f8;
            background-image: none;
        }
        /* ================================================================
           INSET CANVAS FRAME (MODERN-MATTE) — Sidebar + Header menyatu datar
           ================================================================ */
        #sidebar {
            border-right: 1px solid #e2e8f0 !important;
            box-shadow: none !important;
            background-color: #f8fafc !important;
        }
        #sidebar > .h-14 { border-bottom-color: #e2e8f0 !important; background-color: #f8fafc !important; }
        #appFrame { background-color: #f3f5f8; }
        #appFrame > header { border-bottom: 1px solid #e2e8f0 !important; background-color: rgba(255, 255, 255, 0.96); }
        #appFrame > main {
            border-top: 0;
            box-shadow: none;
        }
        @media (min-width: 768px) {
            #appFrame > main {
                border-left: 0;
                border-top-left-radius: 0;
                box-shadow: none;
            }
        }
        .timeline-dot { position: absolute; left: -5px; top: 5px; width: 10px; height: 10px; border-radius: 50%; }
        @keyframes fadeInScale {
            from { opacity: 0; transform: translateY(-8px) scale(0.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .animate-fadeIn {
            animation: fadeInScale 0.16s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }
    </style>
    <!-- SheetJS for Excel Export (Offline Local Vendor) -->
    <script src="assets/vendor/xlsx.full.min.js"></script>
    <!-- QRCode for Scannable Print & Document QR (Offline Local Vendor) -->
    <script src="assets/vendor/qrcode.min.js"></script>
    <!-- jsPDF for PDF Export (Offline Local Vendor) -->
    <script src="assets/vendor/jspdf.umd.min.js"></script>
    <script src="assets/vendor/jspdf.plugin.autotable.min.js"></script>
    <!-- CIDP Export Utilities -->
    <script src="assets/js/export-utils.js?v=20261208a"></script>
    <!-- CIDP Official Print Engine & Digital Stamp System -->
    <link rel="stylesheet" href="assets/css/print-document.css?v=20261208a">
    <script src="assets/js/print-engine.js?v=20261208a"></script>
    <!-- Grid.js (Offline Local Vendor) -->
    <link rel="stylesheet" href="assets/vendor/gridjs/mermaid.min.css?v=6.2.0">
    <!-- CIDP Executive UX Layer (Modern-Matte + Responsive Container Queries) -->
    <link rel="stylesheet" href="assets/css/executive-ux.css?v=20261207f">
    <script src="assets/js/executive-ux.js?v=20261206a"></script>
</head>
<body class="text-gray-800 antialiased min-h-screen h-[100dvh] w-full max-w-[100vw] overflow-hidden flex <?= $isTwinEmbed ? 'cidp-twin-embed bg-slate-950' : 'bg-cdp-light' ?>">

    <?php if (!$isTwinEmbed): ?>
    <!-- Sidebar Component -->
    <?php include_once __DIR__ . '/components/sidebar.php'; ?>
    <?php endif; ?>

    <!-- Main Wrapper -->
    <div id="appFrame" class="flex-1 min-w-0 w-full max-w-full flex flex-col h-full overflow-hidden relative">
        
        <?php if (!$isTwinEmbed): ?>
        <!-- Header & Top Navigation Component -->
        <?php include_once __DIR__ . '/components/header.php'; ?>
        <?php endif; ?>

        <?php if (!empty($login_toast_data)): ?>
        <!-- ======================================================================= -->
        <!-- TOAST NOTIFIKASI LOGIN BERHASIL (COMPACT EXECUTIVE TOAST)                -->
        <!-- ======================================================================= -->
        <div id="loginWelcomeToast" class="fixed top-16 sm:top-20 right-4 sm:right-6 z-[90] max-w-[320px] w-[calc(100%-2rem)] transition-all duration-300 transform translate-y-0 opacity-100 shadow-xl rounded-xl overflow-hidden bg-white/95 backdrop-blur-md border border-slate-200/90 animate-fadeIn" role="alert">
            <!-- Top Accent Gradient Line -->
            <div class="h-0.5 bg-gradient-to-r from-[#0170b9] via-emerald-500 to-[#ea580c] w-full"></div>
            
            <div class="p-2.5 sm:p-3 relative overflow-hidden flex items-center gap-2.5">
                <!-- Subtle Batik Rosette Watermark -->
                <div class="absolute -right-3 -bottom-3 w-16 h-16 pointer-events-none opacity-[0.09] z-0" aria-hidden="true">
                    <svg width="100%" height="100%" viewBox="0 0 100 100" fill="none" stroke="#004b87" stroke-width="1.6">
                        <ellipse cx="50" cy="22" rx="16" ry="24" />
                        <ellipse cx="50" cy="78" rx="16" ry="24" />
                        <ellipse cx="22" cy="50" rx="24" ry="16" />
                        <ellipse cx="78" cy="50" rx="24" ry="16" />
                        <circle cx="50" cy="50" r="4.5" fill="#ea580c" />
                    </svg>
                </div>

                <!-- Icon Badge -->
                <div class="w-8 h-8 rounded-lg bg-emerald-500 text-white flex items-center justify-center shrink-0 shadow-xs text-xs relative z-10">
                    <i class="fa-solid fa-check"></i>
                </div>

                <!-- Text Details -->
                <div class="flex-1 min-w-0 relative z-10">
                    <div class="flex items-center justify-between gap-1">
                        <span class="text-[9.5px] font-extrabold uppercase tracking-wider text-emerald-700 flex items-center gap-1">
                            Login Berhasil
                        </span>
                        <button type="button" onclick="dismissLoginToast()" class="text-slate-400 hover:text-slate-600 p-0.5 transition-colors leading-none" title="Tutup">
                            <i class="fa-solid fa-xmark text-xs"></i>
                        </button>
                    </div>
                    <p class="text-xs font-bold text-slate-800 truncate leading-snug mt-0.5">
                        <?= htmlspecialchars($login_toast_data['nama'] ?? $display_nama) ?>
                    </p>
                    <div class="flex items-center gap-2 text-[9.5px] text-slate-500 mt-0.5">
                        <span class="text-slate-600 font-medium"><i class="fa-regular fa-clock text-[9px] text-[#0170b9]"></i> <?= htmlspecialchars($login_toast_data['time'] ?? (date('H:i') . ' WIB')) ?></span>
                        <span>&bull;</span>
                        <span class="text-emerald-600 font-semibold flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500 inline-block animate-pulse"></span> Sesi Aktif</span>
                    </div>
                </div>

                <!-- Timer Progress Bar (2.4s) -->
                <div class="absolute bottom-0 left-0 right-0 h-0.5 bg-slate-100 overflow-hidden">
                    <div id="loginToastProgress" class="h-full bg-gradient-to-r from-emerald-500 via-[#0170b9] to-[#ea580c] w-full transition-all duration-[2400ms] ease-linear"></div>
                </div>
            </div>
        </div>

        <script>
        function dismissLoginToast() {
            const toast = document.getElementById('loginWelcomeToast');
            if (toast) {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-10px)';
                setTimeout(() => toast.remove(), 250);
            }
        }
        document.addEventListener('DOMContentLoaded', function() {
            const bar = document.getElementById('loginToastProgress');
            if (bar) setTimeout(() => bar.style.width = '0%', 40);
            setTimeout(dismissLoginToast, 2400);
        });
        </script>
        <?php endif; ?>

        <!-- Main Content Scrollable Area (Fluid Edge-to-Edge Container) -->
        <main class="flex-1 <?= $isTwinEmbed ? 'overflow-hidden bg-slate-950' : 'overflow-x-hidden overflow-y-auto cdp-batik-canvas' ?> relative" style="container-type: inline-size; container-name: cidp-main;">
            <!-- Print-Only Official Corporate Letterhead (when printing directly from browser) -->
            <div id="cidpPrintGlobalLetterhead" class="hidden p-4 pb-3 border-b-2 border-[#002f5e] bg-white">
                <div class="flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <img src="assets/img/logo.png" alt="Logo CIDP" style="width:44px; height:44px;" class="object-contain">
                        <div>
                            <div class="text-sm font-black text-[#002f5e] uppercase leading-tight">CONCLUSION INTERMODAL DRY PORT (35 HA)</div>
                            <div class="text-[10px] font-bold text-slate-600">PT Multi Terminal Indonesia (Pelindo Group) &bull; Sistem Manajemen Dry Port Terpadu</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <img src="assets/img/Logo_Baru_Pelindo_(2021).png" alt="Pelindo" style="height:18px; width:auto;" class="object-contain">
                        <img src="assets/img/Bea%20cukai.png" alt="Kemenkeu Bea Cukai" style="height:26px; width:auto;" class="object-contain">
                        <div class="text-right text-[9px] text-slate-600 border-l border-slate-300 pl-2">
                            <div class="font-bold text-slate-900">RINGKASAN CONTROL TOWER</div>
                            <div>Dicetak: <?= date('d/m/Y H:i') ?> WIB</div>
                        </div>
                    </div>
                </div>
            </div>
            <div id="cidpMainContentWrap" class="<?= $isTwinEmbed ? 'p-0 w-full h-full' : 'p-3 sm:p-4 lg:p-5 xl:p-6 w-full space-y-3.5 sm:space-y-4' ?>">

                <?php if (!$isTwinEmbed): ?>
                <!-- Banner Peringatan Global Saat Simulasi Gangguan Jaringan / Edge Buffer Aktif -->
                <?php include_once __DIR__ . '/components/network_sim_banner.php'; ?>

                <!-- Strip Status Eksekutif untuk Pusat Kendali; Penunjuk Estafet Alur untuk Halaman Stasiun Operasional -->
                <?php if (in_array($page, ['beranda', 'twin', 'settings'], true)) { include_once __DIR__ . '/components/exec_status.php'; } ?>
                <?php include_once __DIR__ . '/components/flow_banner.php'; ?>
                <?php endif; ?>

                <?php if ($page !== 'beranda' && !can_view($page, $role)): ?>
                <div class="bg-white rounded-2xl p-8 sm:p-10 border border-rose-200 text-center flex flex-col items-center justify-center max-w-xl mx-auto my-8 animate-fadeIn">
                    <div class="w-16 h-16 bg-rose-50 text-rose-600 border border-rose-200 rounded-2xl flex items-center justify-center mb-4 text-2xl">
                        <i class="ti ti-shield-lock"></i>
                    </div>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-rose-100 text-rose-700 mb-2">HTTP 403 &bull; Akses Peran Dibatasi</span>
                    <h2 class="text-lg font-extrabold text-slate-900 mb-1.5">Akses Modul Dibatasi untuk Peran Anda</h2>
                    <p class="text-xs text-slate-600 leading-relaxed mb-5">
                        Akun Anda saat ini masuk sebagai <strong><?= htmlspecialchars($current_badge['label']) ?></strong>. Halaman <code><?= htmlspecialchars($page) ?></code> hanya tersedia untuk peran operasional yang berwenang.
                    </p>
                    <a href="dashboard.php?page=beranda" class="px-4 py-2 bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold rounded-xl transition">
                        <i class="ti ti-arrow-left mr-1"></i>Kembali ke Beranda
                    </a>
                </div>
                <?php elseif ($page === 'beranda'): ?>
                    <?php include_once __DIR__ . '/pages/beranda.php'; ?>
                <?php elseif ($page === 'twin'): ?>
                    <?php include_once __DIR__ . '/pages/digital_twin.php'; ?>
                <?php elseif ($page === 'integration'): ?>
                    <?php include_once __DIR__ . '/pages/integration.php'; ?>
                <?php elseif ($page === 'ai_agent'): ?>
                    <?php include_once __DIR__ . '/pages/ai_agent.php'; ?>
                <?php elseif ($page === 'kontainer'): ?>
                    <?php include_once __DIR__ . '/pages/kontainer.php'; ?>
                <?php elseif ($page === 'trucking'): ?>
                    <?php include_once __DIR__ . '/pages/trucking.php'; ?>
                <?php elseif ($page === 'alat'): ?>
                    <?php include_once __DIR__ . '/pages/alat.php'; ?>
                <?php elseif ($page === 'empty_depot'): ?>
                    <?php include_once __DIR__ . '/pages/empty_depot.php'; ?>
                <?php elseif ($page === 'gate'): ?>
                    <?php include_once __DIR__ . '/pages/gate.php'; ?>
                <?php elseif ($page === 'intermodal'): ?>
                    <?php include_once __DIR__ . '/pages/intermodal.php'; ?>
                <?php elseif ($page === 'yard'): ?>
                    <?php include_once __DIR__ . '/pages/yard.php'; ?>
                <?php elseif ($page === 'reefer'): ?>
                    <?php include_once __DIR__ . '/pages/reefer.php'; ?>
                <?php elseif ($page === 'cfs'): ?>
                    <?php include_once __DIR__ . '/pages/cfs.php'; ?>
                <?php elseif ($page === 'billing'): ?>
                    <?php include_once __DIR__ . '/pages/billing.php'; ?>
                <?php elseif ($page === 'customs'): ?>
                    <?php include_once __DIR__ . '/pages/customs.php'; ?>
                <?php elseif ($page === 'settings'): ?>
                    <?php include_once __DIR__ . '/pages/settings.php'; ?>
                <?php else: ?>
                <!-- Fallback: Halaman Tidak Ditemukan -->
                <div class="bg-white rounded-2xl p-8 sm:p-12 shadow-sm border border-gray-100 text-center flex flex-col items-center justify-center max-w-2xl mx-auto my-8 animate-fadeIn">
                    <div class="w-20 h-20 bg-red-50 text-red-500 rounded-2xl flex items-center justify-center mb-5 shadow-inner text-3xl">
                        <i class="fa-solid fa-circle-exclamation"></i>
                    </div>
                    <h2 class="text-2xl font-bold text-gray-800 mb-2">Halaman Tidak Ditemukan</h2>
                    <p class="text-gray-600 text-sm leading-relaxed mb-6">Modul yang Anda cari tidak tersedia atau belum terdaftar dalam sistem.</p>
                    <a href="dashboard.php?page=beranda" class="px-6 py-2.5 bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold rounded-lg transition-colors shadow-sm inline-flex items-center space-x-2">
                        <i class="fa-solid fa-arrow-left"></i>
                        <span>Kembali ke Beranda Eksekutif</span>
                    </a>
                </div>
                <?php endif; ?>

            </div>
            
            <?php if (!$isTwinEmbed): ?>
            <!-- Footer Component -->
            <?php include_once __DIR__ . '/components/footer.php'; ?>
            <?php endif; ?>
        </main>
    </div>

    <!-- Dashboard UI, Grid.js & Live Clock Scripts -->
    <script src="assets/vendor/gridjs/gridjs.umd.js?v=6.2.0"></script>
    <script src="assets/js/cidp-grid.js?v=20261207f"></script>
    <script src="assets/js/table-tools.js?v=20261206a"></script>
    <script src="assets/js/dashboard.js?v=20261206a"></script>
    <script src="assets/js/action-guard.js?v=20261208b"></script>
</body>
</html>
