<?php
// =============================================================================
// FILE       : landing.php
// PROYEK     : Conclusion Intermodal Dry Port Management System (CIDP DPMS)
// KONSULTAN  : Conclusion Supply Chain Consultant
// TEMA       : Korporat Terang, Segar & Optimis (Bright, Clean, Crisp Corporate)
// IDENTITAS  : Conclusion Orange (#ea580c), Royal Blue (#0170b9), Navy (#002f5e)
// =============================================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/connection.php';

$error_message = '';
$showLoginModal = false; // Tetap di landing page, modal tidak muncul otomatis saat refresh atau logout

// PROSES AUTENTIKASI MASUK (LOGIN)
if (isset($_POST['btn_login'])) {
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($email) || empty($password)) {
        $error_message = 'Alamat email dan kata sandi wajib diisi!';
        $showLoginModal = true;
    } else {
        try {
            $stmt = $pdo->prepare("SELECT iduser, nama, email, password, role FROM login WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['login']  = true;
                $_SESSION['iduser'] = $user['iduser'];
                $_SESSION['nama']   = $user['nama'];
                $_SESSION['email']  = $user['email'];
                $_SESSION['role']   = $user['role'];
                $_SESSION['login_toast'] = [
                    'nama' => $user['nama'],
                    'role' => $user['role'],
                    'time' => date('H:i') . ' WIB'
                ];

                header("Location: dashboard.php");
                exit;
            } else {
                $error_message = 'Email atau kata sandi yang Anda masukkan tidak sesuai!';
                $showLoginModal = true;
            }
        } catch (PDOException $e) {
            $error_message = 'Terjadi kendala pada sistem: ' . $e->getMessage();
            $showLoginModal = true;
        }
    }
}

$isLoggedIn = isset($_SESSION['login']) && $_SESSION['login'] === true;
$userName   = $_SESSION['nama'] ?? 'Pengguna';
$userRole   = $_SESSION['role'] ?? 'Tamu';
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conclusion Intermodal Dry Port &bull; Integrated DPMS Hub 35 Ha</title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <link rel="apple-touch-icon" href="assets/img/logo.png">
    
    <!-- Google Fonts: Plus Jakarta Sans & JetBrains Mono -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    
    <!-- FontAwesome 6 (Local with CDN fallback) -->
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA==" crossorigin="anonymous" referrerpolicy="no-referrer" />
    
    <!-- Tailwind CSS (Local with CDN fallback) -->
    <script src="assets/vendor/tailwindcss.js"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        cdp: {
                            navy: '#004b87',
                            dark: '#002f5e',
                            blue: '#0170b9',
                            sky: '#0284c7',
                            light: '#f8fafc',
                            orange: '#ea580c',
                            'orange-hover': '#c2410c',
                            accent: '#f97316'
                        }
                    },
                    fontFamily: {
                        sans: ['Plus Jakarta Sans', 'system-ui', 'sans-serif'],
                        mono: ['JetBrains Mono', 'monospace']
                    }
                }
            }
        };
    </script>
    
    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
        }

        /* Anti-FOUC Mobile Logo Lock (mencegah logo membesar di layar HP sebelum JS selesai dimuat) */
        .cidp-nav-logo {
            height: 32px;
            width: 32px;
            max-height: 40px;
            max-width: 40px;
            object-fit: contain;
        }
        @media (min-width: 640px) {
            .cidp-nav-logo {
                height: 36px;
                width: 36px;
            }
        }
        @media (min-width: 1280px) {
            .cidp-nav-logo {
                height: 40px;
                width: 40px;
            }
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
        }
        ::-webkit-scrollbar-track {
            background: #f1f5f9;
        }
        ::-webkit-scrollbar-thumb {
            background: #ea580c;
            border-radius: 4px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: #c2410c;
        }

        /* Hero Carousel Slider */
        .hero-slide {
            position: absolute;
            inset: 0;
            opacity: 0;
            visibility: hidden;
            transition: opacity 1s cubic-bezier(0.4, 0, 0.2, 1);
            background-size: cover;
            background-position: center;
        }
        .hero-slide.active {
            opacity: 1;
            visibility: visible;
            z-index: 10;
        }

        /* Hero Daylight Contrast Vignette (Cerah, tidak hitam pekat) */
        .hero-daylight-vignette {
            background: linear-gradient(90deg, rgba(15, 23, 42, 0.85) 0%, rgba(15, 23, 42, 0.5) 55%, rgba(15, 23, 42, 0.15) 100%),
                        linear-gradient(180deg, rgba(15, 23, 42, 0.4) 0%, transparent 40%, rgba(15, 23, 42, 0.7) 100%);
        }

        /* Hero Bottom Progress Bar */
        .hero-tab {
            cursor: pointer;
            transition: all 0.25s ease;
        }
        .hero-tab .tab-name {
            color: rgba(255, 255, 255, 0.7);
            transition: color 0.25s ease;
        }
        .hero-tab.active .tab-name {
            color: #ffffff;
            font-weight: 800;
        }
        .hero-tab .track-bar {
            height: 3px;
            background: rgba(255, 255, 255, 0.3);
            border-radius: 999px;
            overflow: hidden;
            margin-top: 6px;
        }
        .hero-tab .fill-bar {
            height: 100%;
            width: 0%;
            background: #ea580c;
            border-radius: 999px;
            transition: width 0.1s linear;
        }

        /* Tall Cards (Tridharma DPMS) */
        .pillar-box {
            position: relative;
            height: 480px;
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 10px 30px -10px rgba(0, 75, 135, 0.15);
            transition: all 0.4s ease;
            border: 1px solid rgba(226, 232, 240, 0.8);
        }
        .pillar-box .box-img {
            position: absolute;
            inset: 0;
            background-size: cover;
            background-position: center;
            transition: transform 0.7s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .pillar-box:hover .box-img {
            transform: scale(1.06);
        }
        .pillar-box .box-grad {
            position: absolute;
            inset: 0;
            background: linear-gradient(180deg, rgba(0, 47, 94, 0.15) 0%, rgba(0, 75, 135, 0.75) 60%, rgba(0, 47, 94, 0.95) 100%);
            transition: background 0.4s ease;
        }
        .pillar-box:hover .box-grad {
            background: linear-gradient(180deg, rgba(0, 47, 94, 0.35) 0%, rgba(0, 75, 135, 0.9) 45%, rgba(0, 47, 94, 1) 100%);
        }
        .pillar-box .box-base {
            position: absolute;
            bottom: 24px;
            left: 24px;
            right: 24px;
            transition: all 0.35s ease;
        }
        .pillar-box .box-hover {
            position: absolute;
            bottom: 24px;
            left: 24px;
            right: 24px;
            opacity: 0;
            transform: translateY(20px);
            transition: all 0.35s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .pillar-box:hover .box-base {
            opacity: 0;
            transform: translateY(-16px);
        }
        .pillar-box:hover .box-hover {
            opacity: 1;
            transform: translateY(0);
        }

        /* Floating Side Nav */
        .side-nav-float {
            position: fixed;
            right: 0;
            top: 50%;
            transform: translateY(-50%);
            z-index: 35;
        }
        .side-nav-float .float-btn {
            width: 42px;
            height: 42px;
            background: #ffffff;
            border-left: 3px solid #ea580c;
            border-radius: 8px 0 0 8px;
            box-shadow: -2px 4px 12px rgba(0, 0, 0, 0.08);
            margin-bottom: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #004b87;
            cursor: pointer;
            transition: all 0.2s ease;
            position: relative;
        }
        .side-nav-float .float-btn:hover {
            background: #ea580c;
            color: #ffffff;
            width: 48px;
        }
        .side-nav-float .popover-social {
            position: absolute;
            right: 44px;
            top: 0;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px 0 0 8px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
            opacity: 0;
            pointer-events: none;
            transform: translateX(10px);
            transition: all 0.25s ease;
            box-shadow: -4px 4px 16px rgba(0,0,0,0.1);
        }
        .side-nav-float .float-social:hover .popover-social {
            opacity: 1;
            pointer-events: auto;
            transform: translateX(0);
        }

        /* Signature Readmore Link (Petronas-style) */
        .link-arrow-circle {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 700;
            transition: all 0.2s ease;
        }
        .link-arrow-circle i {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 24px;
            height: 24px;
            border-radius: 999px;
            background: #ea580c;
            color: #ffffff;
            font-size: 10px;
            transition: transform 0.2s ease;
        }
        .link-arrow-circle:hover i {
            transform: translateX(4px);
        }

        /* ===================================================================
           UNIFIED & PHASE-SYNCHRONIZED BATIK KAWUNG MARITIM WATERMARK SYSTEM
           =================================================================== */
        .cidp-batik-layer {
            position: absolute;
            inset: 0;
            pointer-events: none;
            user-select: none;
            z-index: 0;
            opacity: 0.055;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='64' height='64' viewBox='0 0 64 64'%3E%3Cg fill='none' stroke='%23004b87' stroke-width='1.15'%3E%3Cellipse cx='32' cy='16' rx='8.5' ry='14'/%3E%3Cellipse cx='32' cy='48' rx='8.5' ry='14'/%3E%3Cellipse cx='16' cy='32' rx='14' ry='8.5'/%3E%3Cellipse cx='48' cy='32' rx='14' ry='8.5'/%3E%3Cellipse cx='0' cy='0' rx='8.5' ry='14'/%3E%3Cellipse cx='64' cy='0' rx='8.5' ry='14'/%3E%3Cellipse cx='0' cy='64' rx='8.5' ry='14'/%3E%3Cellipse cx='64' cy='64' rx='8.5' ry='14'/%3E%3Cellipse cx='0' cy='0' rx='14' ry='8.5'/%3E%3Cellipse cx='64' cy='0' rx='14' ry='8.5'/%3E%3Cellipse cx='0' cy='64' rx='14' ry='8.5'/%3E%3Cellipse cx='64' cy='64' rx='14' ry='8.5'/%3E%3C/g%3E%3Ccircle cx='32' cy='32' r='2.2' fill='%23ea580c'/%3E%3Ccircle cx='0' cy='0' r='2' fill='%23ea580c'/%3E%3Ccircle cx='64' cy='0' r='2' fill='%23ea580c'/%3E%3Ccircle cx='0' cy='64' r='2' fill='%23ea580c'/%3E%3Ccircle cx='64' cy='64' r='2' fill='%23ea580c'/%3E%3Cpolygon points='32,0 34,3 32,6 30,3' fill='%23004b87' opacity='0.65'/%3E%3Cpolygon points='32,58 34,61 32,64 30,61' fill='%23004b87' opacity='0.65'/%3E%3Cpolygon points='0,32 3,34 6,32 3,30' fill='%23004b87' opacity='0.65'/%3E%3Cpolygon points='58,32 61,34 64,32 61,30' fill='%23004b87' opacity='0.65'/%3E%3C/svg%3E");
            background-size: 64px 64px;
            background-position: center top;
            background-attachment: fixed;
            -webkit-mask-image: linear-gradient(180deg, transparent 0%, rgba(0, 0, 0, 0.9) 14%, rgba(0, 0, 0, 0.9) 86%, transparent 100%);
            mask-image: linear-gradient(180deg, transparent 0%, rgba(0, 0, 0, 0.9) 14%, rgba(0, 0, 0, 0.9) 86%, transparent 100%);
        }

        .cidp-batik-layer-dark {
            position: absolute;
            inset: 0;
            pointer-events: none;
            user-select: none;
            z-index: 0;
            opacity: 0.075;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='64' height='64' viewBox='0 0 64 64'%3E%3Cg fill='none' stroke='%23ffffff' stroke-width='1.15'%3E%3Cellipse cx='32' cy='16' rx='8.5' ry='14'/%3E%3Cellipse cx='32' cy='48' rx='8.5' ry='14'/%3E%3Cellipse cx='16' cy='32' rx='14' ry='8.5'/%3E%3Cellipse cx='48' cy='32' rx='14' ry='8.5'/%3E%3Cellipse cx='0' cy='0' rx='8.5' ry='14'/%3E%3Cellipse cx='64' cy='0' rx='8.5' ry='14'/%3E%3Cellipse cx='0' cy='64' rx='8.5' ry='14'/%3E%3Cellipse cx='64' cy='64' rx='8.5' ry='14'/%3E%3Cellipse cx='0' cy='0' rx='14' ry='8.5'/%3E%3Cellipse cx='64' cy='0' rx='14' ry='8.5'/%3E%3Cellipse cx='0' cy='64' rx='14' ry='8.5'/%3E%3Cellipse cx='64' cy='64' rx='14' ry='8.5'/%3E%3C/g%3E%3Ccircle cx='32' cy='32' r='2.2' fill='%23fcd34d'/%3E%3Ccircle cx='0' cy='0' r='2' fill='%23fcd34d'/%3E%3Ccircle cx='64' cy='0' r='2' fill='%23fcd34d'/%3E%3Ccircle cx='0' cy='64' r='2' fill='%23fcd34d'/%3E%3Ccircle cx='64' cy='64' r='2' fill='%23fcd34d'/%3E%3C/svg%3E");
            background-size: 64px 64px;
            background-position: center top;
            background-attachment: fixed;
            -webkit-mask-image: linear-gradient(180deg, transparent 0%, rgba(0, 0, 0, 0.9) 14%, rgba(0, 0, 0, 0.9) 86%, transparent 100%);
            mask-image: linear-gradient(180deg, transparent 0%, rgba(0, 0, 0, 0.9) 14%, rgba(0, 0, 0, 0.9) 86%, transparent 100%);
        }
    </style>
    <!-- Multilingual Engine (Indonesian / English - 100% Local Offline Fast) -->
    <script src="assets/js/landing-i18n.js?v=<?= @filemtime(__DIR__ . '/assets/js/landing-i18n.js') ?: '20261208b' ?>"></script>
</head>
<body class="bg-white text-slate-800 antialiased selection:bg-orange-500 selection:text-white">

    <?php if (isset($_GET['status']) && $_GET['status'] === 'logout_success'): ?>
    <!-- =================================================================== -->
    <!-- TOAST NOTIFIKASI KELUAR SISTEM (COMPACT LOGOUT SUCCESS TOAST)         -->
    <!-- =================================================================== -->
    <div id="logoutToast" class="fixed top-16 sm:top-20 right-4 sm:right-6 z-[70] max-w-[320px] w-[calc(100%-2rem)] transition-all duration-300 transform translate-y-0 opacity-100 animate-fadeIn" role="alert">
        <div class="bg-white/95 backdrop-blur-md rounded-xl shadow-xl border border-slate-200/90 p-2.5 sm:p-3 relative overflow-hidden flex items-center gap-2.5">
            <!-- Subtle Luxury Batik Kawung Rosette Watermark in Toast -->
            <div class="absolute -right-3 -bottom-3 w-16 h-16 pointer-events-none opacity-[0.09] z-0" aria-hidden="true">
                <svg width="100%" height="100%" viewBox="0 0 100 100" fill="none" stroke="#004b87" stroke-width="1.6">
                    <ellipse cx="50" cy="22" rx="16" ry="24" />
                    <ellipse cx="50" cy="78" rx="16" ry="24" />
                    <ellipse cx="22" cy="50" rx="24" ry="16" />
                    <ellipse cx="78" cy="50" rx="24" ry="16" />
                    <circle cx="50" cy="50" r="4.5" fill="#ea580c" />
                </svg>
            </div>

            <!-- Left Security Icon Badge -->
            <div class="w-8 h-8 rounded-lg bg-blue-50 border border-blue-200/80 text-[#0170b9] flex items-center justify-center shrink-0 shadow-2xs text-xs relative z-10">
                <i class="fa-solid fa-right-from-bracket"></i>
            </div>

            <!-- Content Body -->
            <div class="flex-1 min-w-0 relative z-10">
                <div class="flex items-center justify-between gap-1">
                    <span class="text-[9.5px] font-extrabold uppercase tracking-wider text-blue-600 flex items-center gap-1">
                        Logout Berhasil
                    </span>
                    <button type="button" onclick="dismissLogoutToast()" class="text-slate-400 hover:text-slate-600 p-0.5 transition-colors leading-none" title="Tutup">
                        <i class="fa-solid fa-xmark text-xs"></i>
                    </button>
                </div>
                <p class="text-xs font-semibold text-slate-800 leading-snug mt-0.5 truncate">
                    Sesi konsol DPMS telah ditutup.
                </p>
                <div class="flex items-center gap-2 mt-1">
                    <button type="button" onclick="dismissLogoutToast(); openLoginModal();" class="text-[10px] font-bold text-orange-600 hover:text-orange-700 underline flex items-center gap-1">
                        <span>Masuk Kembali &rarr;</span>
                    </button>
                </div>
            </div>

            <!-- Timer Progress Bar (2.4s) -->
            <div class="absolute bottom-0 left-0 right-0 h-0.5 bg-slate-100 overflow-hidden">
                <div id="logoutToastProgress" class="h-full bg-gradient-to-r from-[#0170b9] to-orange-500 w-full transition-all duration-[2400ms] ease-linear"></div>
            </div>
        </div>
    </div>

    <script>
    function dismissLogoutToast() {
        const toast = document.getElementById('logoutToast');
        if (toast) {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(-10px)';
            setTimeout(() => toast.remove(), 250);
        }
    }
    document.addEventListener('DOMContentLoaded', function() {
        const bar = document.getElementById('logoutToastProgress');
        if (bar) setTimeout(() => bar.style.width = '0%', 40);
        setTimeout(dismissLogoutToast, 2400);

        if (window.history && window.history.replaceState) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.delete('status');
                window.history.replaceState({}, document.title, url.pathname + (url.search ? url.search : '') + url.hash);
            } catch(e) {}
        }
    });
    </script>
    <?php endif; ?>

    <!-- =================================================================== -->
    <!-- 1. BILAH NAVIGASI DUA TINGKAT (Clean Bright White Corporate Header) -->
    <!-- TIDAK TERTABRAK: Header solid putih dengan batas tegas              -->
    <!-- =================================================================== -->
    <header id="mainHeader" class="fixed top-0 left-0 right-0 z-50 bg-white/95 backdrop-blur-md border-b border-slate-200 shadow-xs">
        <div class="w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- BARIS ATAS: LOGO & UTILITAS PENCARIAN -->
            <div class="flex items-center justify-between py-2.5 lg:py-2 lg:border-b lg:border-slate-100 gap-2">
                
                <!-- BRAND LOGO -->
                <a href="index.php" class="flex items-center gap-2 sm:gap-3 group min-w-0 shrink">
                    <img src="assets/img/logo.png" alt="Conclusion Logo" width="36" height="36" class="cidp-nav-logo h-8 w-8 sm:h-9 sm:w-9 xl:h-10 xl:w-10 object-contain shrink-0 group-hover:scale-105 transition-transform">
                    <div class="min-w-0">
                        <div class="flex items-center gap-1.5 sm:gap-2">
                            <span class="font-black text-sm sm:text-base xl:text-lg tracking-tight uppercase text-cdp-navy leading-none">CONCLUSION</span>
                            <span class="text-[8px] sm:text-[8.5px] xl:text-[9px] uppercase font-bold tracking-widest bg-orange-600 text-white px-1.5 sm:px-2 py-0.5 rounded-full shadow-xs shrink-0">CIDP</span>
                        </div>
                        <div class="text-[9px] sm:text-[9.5px] xl:text-[10px] font-medium tracking-wide text-slate-500 truncate mt-0.5">Intermodal Dry Port &bull; 35 Ha Hub</div>
                    </div>
                </a>

                <!-- LINK UTILITAS KANAN (Desktop) -->
                <div class="hidden lg:flex items-center gap-3 xl:gap-5 2xl:gap-6 text-[11px] xl:text-xs font-semibold text-slate-600 shrink-0">
                    <a href="#about" class="hover:text-orange-600 transition-colors" data-i18n="nav_about">Tentang Kami</a>
                    <a href="#updates" class="hover:text-orange-600 transition-colors" data-i18n="nav_updates">Berita &amp; Rilis</a>
                    <a href="#performance" class="hover:text-orange-600 transition-colors" data-i18n="nav_perf">Kinerja 35 Ha</a>
                    <a href="#highlights" class="hover:text-orange-600 transition-colors" data-i18n="nav_facilities">Fasilitas &amp; NOC</a>
                    <a href="#network" class="hover:text-orange-600 transition-colors" data-i18n="nav_network">Mitra Ekosistem</a>
                    <a href="#team" class="hover:text-orange-600 transition-colors font-bold text-cdp-navy" data-i18n="nav_team">Our Team</a>
                    
                    <span class="text-slate-200">|</span>
                    
                    <!-- Search Trigger -->
                    <button onclick="toggleSearchModal(true)" class="p-1 hover:text-orange-600 text-slate-500 transition-colors" title="Pencarian Cepat" data-i18n-title="search_btn_title">
                        <i class="fa-solid fa-magnifying-glass"></i>
                    </button>
                    
                    <!-- Language Box (Functional ID / EN Switcher) -->
                    <div class="flex items-center gap-1 bg-slate-100 border border-slate-200/60 px-2 py-0.5 rounded text-[10.5px] xl:text-[11px] font-mono text-slate-700">
                        <button type="button" id="langBtnID" onclick="setLanguage('id')" class="font-bold text-orange-600 transition-colors focus:outline-none">ID</button>
                        <span class="text-slate-300">/</span>
                        <button type="button" id="langBtnEN" onclick="setLanguage('en')" class="text-slate-500 hover:text-slate-900 transition-colors focus:outline-none">EN</button>
                    </div>
                </div>

                <!-- MOBILE CTA + BURGER MENU BUTTON -->
                <div class="flex lg:hidden items-center gap-1.5 shrink-0">
                    <?php if ($isLoggedIn): ?>
                        <a href="dashboard.php" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-orange-600 hover:bg-orange-700 text-white font-bold text-[11px] shadow-xs">
                            <i class="fa-solid fa-gauge-high text-[10px]"></i>
                            <span>Dashboard</span>
                        </a>
                    <?php else: ?>
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-orange-600 hover:bg-orange-700 text-white font-bold text-[11px] shadow-xs">
                            <i class="fa-solid fa-right-to-bracket text-[10px]"></i>
                            <span>Masuk</span>
                        </button>
                    <?php endif; ?>
                    <button onclick="toggleMobileMenu()" class="p-2 text-slate-700 hover:text-orange-600 focus:outline-none" aria-label="Menu">
                        <i class="fa-solid fa-bars text-xl" id="burgerIcon"></i>
                    </button>
                </div>
            </div>

            <!-- BARIS BAWAH: NAVIGASI UTAMA & TOMBOL MASUK PORTAL -->
            <div class="hidden lg:flex items-center justify-between py-2 sm:py-2.5">
                <nav class="flex items-center gap-3.5 xl:gap-6 2xl:gap-8 text-[11px] xl:text-xs font-bold tracking-wide text-slate-700 uppercase shrink-0">
                    
                    <!-- Mega Menu 1: Ekosistem Intermodal -->
                    <div class="relative group">
                        <button class="flex items-center gap-1.5 py-1 hover:text-orange-600 transition-colors focus:outline-none">
                            <span data-i18n="mega_1_title">Ekosistem Intermodal</span>
                            <i class="fa-solid fa-chevron-down text-[9px] group-hover:rotate-180 transition-transform"></i>
                        </button>
                        <div class="absolute left-0 top-full mt-2 w-72 bg-white border border-slate-200 rounded-2xl p-3 shadow-xl opacity-0 invisible group-hover:opacity-100 group-hover:visible transition-all duration-200 transform group-hover:translate-y-0 translate-y-2 z-50">
                            <a href="#pillars" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-orange-50/60 transition-colors">
                                <i class="fa-solid fa-cubes-stacked text-orange-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_1_sub1">Yard Management (YMS)</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_1_sub1_desc">Blok A-E, 4-tier stacking & RTG</div>
                                </div>
                            </a>
                            <a href="#pillars" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-blue-50/60 transition-colors">
                                <i class="fa-solid fa-train text-cdp-blue mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_1_sub2">Rail Siding Pasoso (TMS)</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_1_sub2_desc">60 TEU rangkaian kereta logistik</div>
                                </div>
                            </a>
                            <a href="#pillars" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-emerald-50/60 transition-colors">
                                <i class="fa-solid fa-warehouse text-emerald-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_1_sub3">CFS & Konsolidasi (WMS)</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_1_sub3_desc">Cross-docking & barcode palet GS1</div>
                                </div>
                            </a>
                            <a href="#highlights" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-cyan-50/60 transition-colors">
                                <i class="fa-solid fa-snowflake text-cyan-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_1_sub4">Reefer Cold Chain Hub</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_1_sub4_desc">300 soket telemetri IoT real-time presisi</div>
                                </div>
                            </a>
                        </div>
                    </div>

                    <!-- Mega Menu 2: Green Dry Port -->
                    <div class="relative group">
                        <button class="flex items-center gap-1.5 py-1 hover:text-orange-600 transition-colors focus:outline-none">
                            <span data-i18n="mega_2_title">Keberlanjutan & Green Port</span>
                            <i class="fa-solid fa-chevron-down text-[9px] group-hover:rotate-180 transition-transform"></i>
                        </button>
                        <div class="absolute left-0 top-full mt-2 w-72 bg-white border border-slate-200 rounded-2xl p-3 shadow-xl opacity-0 invisible group-hover:opacity-100 group-hover:visible transition-all duration-200 transform group-hover:translate-y-0 translate-y-2 z-50">
                            <a href="#performance" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-emerald-50/60 transition-colors">
                                <i class="fa-solid fa-leaf text-emerald-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_2_sub1">Reduksi Emisi -76% CO₂</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_2_sub1_desc">Modal shift dari truk ke kereta api</div>
                                </div>
                            </a>
                            <a href="#highlights" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-amber-50/60 transition-colors">
                                <i class="fa-solid fa-bolt text-amber-500 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_2_sub2">Elektrifikasi Alat Terminal</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_2_sub2_desc">E-RTG & efisiensi solar Kalmar</div>
                                </div>
                            </a>
                        </div>
                    </div>

                    <!-- Mega Menu 3: Kinerja & Dokumen -->
                    <div class="relative group">
                        <button class="flex items-center gap-1.5 py-1 hover:text-orange-600 transition-colors focus:outline-none">
                            <span data-i18n="mega_3_title">Kinerja & Laporan</span>
                            <i class="fa-solid fa-chevron-down text-[9px] group-hover:rotate-180 transition-transform"></i>
                        </button>
                        <div class="absolute left-0 top-full mt-2 w-72 bg-white border border-slate-200 rounded-2xl p-3 shadow-xl opacity-0 invisible group-hover:opacity-100 group-hover:visible transition-all duration-200 transform group-hover:translate-y-0 translate-y-2 z-50">
                            <a href="#performance" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-blue-50/60 transition-colors">
                                <i class="fa-solid fa-chart-line text-blue-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_3_sub1">Indikator Dwell Time 1.8 Hari</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_3_sub1_desc">Efisiensi operasional 2026</div>
                                </div>
                            </a>
                            <a href="#documents" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-orange-50/60 transition-colors">
                                <i class="fa-solid fa-file-contract text-orange-600 mt-1"></i>
                                <div>
                                    <div class="font-bold text-slate-900 text-xs normal-case" data-i18n="mega_3_sub2">SOP & Regulasi CEISA 4.0</div>
                                    <div class="text-[11px] text-slate-500 normal-case" data-i18n="mega_3_sub2_desc">Dokumen kepabeanan & kepatuhan K3</div>
                                </div>
                            </a>
                        </div>
                    </div>

                    <!-- 3D Digital Twin Link -->
                    <a href="dashboard.php?page=twin" class="hover:text-orange-600 transition-colors flex items-center gap-1.5 text-cdp-blue">
                        <i class="fa-solid fa-vr-cardboard"></i>
                        <span data-i18n="nav_3d">3D Digital Twin</span>
                    </a>
                </nav>

                <!-- TOMBOL CTA MASUK SISTEM -->
                <div class="flex items-center gap-2.5 xl:gap-3 shrink-0">
                    <?php if ($isLoggedIn): ?>
                        <a href="dashboard.php" class="inline-flex items-center gap-2 px-3.5 py-2 xl:px-5 xl:py-2.5 rounded-full bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-bold text-[11px] xl:text-xs uppercase tracking-wider shadow-md shadow-orange-500/25 transition-all transform hover:-translate-y-0.5 whitespace-nowrap">
                            <i class="fa-solid fa-gauge-high"></i>
                            <span data-i18n="nav_dashboard">Buka Dashboard (<?= htmlspecialchars($userName) ?>)</span>
                            <i class="fa-solid fa-arrow-right text-[9px] xl:text-[10px]"></i>
                        </a>
                    <?php else: ?>
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-2 px-4 py-2 xl:px-6 xl:py-2.5 rounded-full bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white font-bold text-[11px] xl:text-xs uppercase tracking-wider shadow-md shadow-orange-500/25 transition-all transform hover:-translate-y-0.5 whitespace-nowrap">
                            <i class="fa-solid fa-right-to-bracket"></i>
                            <span data-i18n="nav_cta">Masuk Portal DPMS</span>
                            <i class="fa-solid fa-arrow-right text-[9px] xl:text-[10px]"></i>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- MENU MOBILE POPUP -->
        <div id="mobileMenu" class="hidden lg:hidden bg-white border-b border-slate-200 px-6 py-5 text-slate-700 shadow-xl">
            <!-- Mobile Language Switcher -->
            <div class="flex items-center justify-between pb-3 mb-2 border-b border-slate-100 text-xs">
                <span class="text-slate-500 font-medium" data-i18n="mobile_lang_label">Pilih Bahasa:</span>
                <div class="flex items-center gap-1 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded font-mono">
                    <button type="button" id="mobileLangBtnID" onclick="setLanguage('id')" class="font-bold text-orange-600 px-1">ID</button>
                    <span class="text-slate-300">/</span>
                    <button type="button" id="mobileLangBtnEN" onclick="setLanguage('en')" class="text-slate-500 hover:text-slate-900 px-1">EN</button>
                </div>
            </div>
            
            <div class="flex flex-col gap-2.5 text-sm font-semibold">
                <a href="#about" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100" data-i18n="mobile_link_about">Tentang CIDP 35 Ha</a>
                <a href="#pillars" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100" data-i18n="mobile_link_pillars">Pilar YMS &bull; TMS &bull; WMS</a>
                <a href="#performance" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100" data-i18n="mobile_link_perf">Kinerja & Reduksi Emisi</a>
                <a href="#highlights" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100" data-i18n="mobile_link_facilities">Fasilitas NOC & Gatehouse</a>
                <a href="#network" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100" data-i18n="mobile_link_network">Jejak Modul & Kemitraan</a>
                <a href="#team" onclick="toggleMobileMenu()" class="py-2 hover:text-orange-600 border-b border-slate-100 font-bold text-cdp-navy" data-i18n="mobile_link_team">Our Team &amp; Konsultan</a>
                <a href="dashboard.php?page=twin" class="py-2 text-cdp-blue hover:text-blue-700 border-b border-slate-100 flex items-center gap-2">
                    <i class="fa-solid fa-vr-cardboard"></i>
                    <span data-i18n="mobile_link_3d">Simulasi 3D Digital Twin</span>
                </a>
                <div class="pt-3">
                    <?php if ($isLoggedIn): ?>
                        <a href="dashboard.php" class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-xl bg-orange-600 text-white font-bold text-xs uppercase tracking-wider">
                            <i class="fa-solid fa-gauge-high"></i>
                            <span data-i18n="nav_dashboard">Buka Dashboard</span>
                        </a>
                    <?php else: ?>
                        <button type="button" onclick="openLoginModal(); toggleMobileMenu();" class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-xl bg-orange-600 text-white font-bold text-xs uppercase tracking-wider">
                            <i class="fa-solid fa-right-to-bracket"></i>
                            <span data-i18n="nav_cta">Masuk Portal DPMS</span>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </header>

    <!-- =================================================================== -->
    <!-- 2. FLOATING RIGHT-SIDE VERTICAL QUICK-NAV (Petronas JsideNavi)       -->
    <!-- =================================================================== -->
    <div class="side-nav-float hidden md:block">
        <a href="#updates" class="float-btn" title="Pembaruan Terkini" data-i18n-title="float_updates">
            <i class="fa-solid fa-bullhorn text-sm"></i>
        </a>
        <div onclick="toggleSearchModal(true)" class="float-btn" title="Cari di Situs" data-i18n-title="float_search">
            <i class="fa-solid fa-magnifying-glass text-sm"></i>
        </div>
        <div class="float-btn float-social" title="Bagikan & Media Sosial" data-i18n-title="float_social">
            <i class="fa-solid fa-share-nodes text-sm"></i>
            <div class="popover-social">
                <a href="https://linkedin.com" target="_blank" class="text-slate-600 hover:text-blue-600 transition-colors" title="LinkedIn"><i class="fa-brands fa-linkedin text-lg"></i></a>
                <a href="https://youtube.com" target="_blank" class="text-slate-600 hover:text-red-600 transition-colors" title="YouTube"><i class="fa-brands fa-youtube text-lg"></i></a>
                <a href="https://instagram.com" target="_blank" class="text-slate-600 hover:text-pink-600 transition-colors" title="Instagram"><i class="fa-brands fa-instagram text-lg"></i></a>
                <a href="https://twitter.com" target="_blank" class="text-slate-600 hover:text-sky-500 transition-colors" title="Twitter / X"><i class="fa-brands fa-x-twitter text-lg"></i></a>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 3. HERO BANNER CAROUSEL DENGAN PROGRESS BAR (Petronas Banner Nav)  -->
    <!-- PERBAIKAN TOTAL TUMPANG TINDIH:                                     -->
    <!-- 1. Tabs ditaruh absolute di bottom-0 secara eksplisit              -->
    <!-- 2. Konten diberi jarak pt-36 pb-32 agar aman dari header & tabs    -->
    <!-- =================================================================== -->
    <section class="relative w-full h-[100vh] min-h-[660px] max-h-[860px] overflow-hidden bg-slate-900">
        
        <!-- SLIDE 1: Solusi Logistik Intermodal 35 Ha -->
        <div class="hero-slide active" style="background-image: url('assets/img/facilities/stacking_yard.jpg');" data-index="0">
            <div class="absolute inset-0 hero-daylight-vignette"></div>
            <div class="relative w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 h-full flex flex-col justify-center pt-28 pb-28 text-white">
                <div class="max-w-3xl">
                    <span class="inline-flex items-center gap-2 bg-orange-600 text-white text-[11px] font-bold uppercase tracking-widest px-3 py-1 rounded-full mb-4 shadow-sm">
                        <i class="fa-solid fa-network-wired"></i> <span data-i18n="hero_1_badge">Hub Intermodal 35 Hektare</span>
                    </span>
                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-tight text-white mb-4" data-i18n-html="hero_1_title">
                        Solusi Logistik <br><span class="text-transparent bg-clip-text bg-gradient-to-r from-orange-400 via-amber-300 to-yellow-200">Terintegrasi Intermodal</span>
                    </h1>
                    <p class="text-sm sm:text-base lg:text-lg text-slate-100 font-normal leading-relaxed mb-8 max-w-2xl drop-shadow" data-i18n="hero_1_desc">
                        Menghubungkan simpul pelabuhan laut, jalur ganda kereta api logistik, dan armada angkutan darat dengan kapasitas throughput 45.000 TEU per tahun demi efisiensi rantai pasok nasional.
                    </p>
                    <div class="flex flex-wrap items-center gap-4">
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-3 px-7 py-3.5 rounded-full bg-orange-600 hover:bg-orange-500 text-white font-bold text-sm tracking-wide shadow-xl shadow-orange-950/40 transition-all transform hover:scale-105">
                            <span data-i18n="hero_1_btn1">Jelajahi Portal DPMS</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <a href="#about" class="link-arrow-circle text-white hover:text-orange-400 px-3 py-2">
                            <i><i class="fa-solid fa-arrow-right"></i></i>
                            <span data-i18n="hero_1_btn2">Pelajari Profil Terminal</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- SLIDE 2: Rail Siding Pasoso Connection -->
        <div class="hero-slide" style="background-image: url('assets/img/facilities/rail_siding.jpg');" data-index="1">
            <div class="absolute inset-0 hero-daylight-vignette"></div>
            <div class="relative w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 h-full flex flex-col justify-center pt-28 pb-28 text-white">
                <div class="max-w-3xl">
                    <span class="inline-flex items-center gap-2 bg-blue-600 text-white text-[11px] font-bold uppercase tracking-widest px-3 py-1 rounded-full mb-4 shadow-sm">
                        <i class="fa-solid fa-train"></i> <span data-i18n="hero_2_badge">Konektivitas Rel Pasoso</span>
                    </span>
                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-tight text-white mb-4" data-i18n-html="hero_2_title">
                        Akses Kereta Api <br><span class="text-transparent bg-clip-text bg-gradient-to-r from-sky-400 via-cyan-300 to-blue-200">Langsung ke Tanjung Priok</span>
                    </h1>
                    <p class="text-sm sm:text-base lg:text-lg text-slate-100 font-normal leading-relaxed mb-8 max-w-2xl drop-shadow" data-i18n="hero_2_desc">
                        Rangkaian 60 TEU kereta kargo intermodal memotong dwell time pelabuhan dari 3,8 hari menjadi 1,8 hari tanpa hambatan kemacetan jalan arteri.
                    </p>
                    <div class="flex flex-wrap items-center gap-4">
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-3 px-7 py-3.5 rounded-full bg-blue-600 hover:bg-blue-500 text-white font-bold text-sm tracking-wide shadow-xl transition-all transform hover:scale-105">
                            <span data-i18n="hero_2_btn1">Buka Modul TMS</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <a href="#pillars" class="link-arrow-circle text-white hover:text-sky-300 px-3 py-2">
                            <i><i class="fa-solid fa-arrow-right"></i></i>
                            <span data-i18n="hero_2_btn2">Sistem Shunting Kereta</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- SLIDE 3: CFS Warehouse & Smart Consolidation -->
        <div class="hero-slide" style="background-image: url('assets/img/facilities/cfs_warehouse.jpg');" data-index="2">
            <div class="absolute inset-0 hero-daylight-vignette"></div>
            <div class="relative w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 h-full flex flex-col justify-center pt-28 pb-28 text-white">
                <div class="max-w-3xl">
                    <span class="inline-flex items-center gap-2 bg-emerald-600 text-white text-[11px] font-bold uppercase tracking-widest px-3 py-1 rounded-full mb-4 shadow-sm">
                        <i class="fa-solid fa-warehouse"></i> <span data-i18n="hero_3_badge">CFS Warehouse Modern</span>
                    </span>
                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-tight text-white mb-4" data-i18n-html="hero_3_title">
                        Konsolidasi Pintar & <br><span class="text-transparent bg-clip-text bg-gradient-to-r from-emerald-400 via-teal-300 to-green-200">Gudang CFS Berstandar WMS</span>
                    </h1>
                    <p class="text-sm sm:text-base lg:text-lg text-slate-100 font-normal leading-relaxed mb-8 max-w-2xl drop-shadow" data-i18n="hero_3_desc">
                        Stuffing, stripping, dan cross-docking LCL/FCL otomatis dengan pembacaan barcode palet GS1 serta integrasi faktur perpajakan kepabeanan.
                    </p>
                    <div class="flex flex-wrap items-center gap-4">
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-3 px-7 py-3.5 rounded-full bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-sm tracking-wide shadow-xl transition-all transform hover:scale-105">
                            <span data-i18n="hero_3_btn1">Buka Modul WMS</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <a href="#pillars" class="link-arrow-circle text-white hover:text-emerald-300 px-3 py-2">
                            <i><i class="fa-solid fa-arrow-right"></i></i>
                            <span data-i18n="hero_3_btn2">Pelajari Alur Konsolidasi</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- SLIDE 4: Reefer Terminal & Precision Cold Chain -->
        <div class="hero-slide" style="background-image: url('assets/img/facilities/reefer_terminal.jpg');" data-index="3">
            <div class="absolute inset-0 hero-daylight-vignette"></div>
            <div class="relative w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 h-full flex flex-col justify-center pt-28 pb-28 text-white">
                <div class="max-w-3xl">
                    <span class="inline-flex items-center gap-2 bg-cyan-600 text-white text-[11px] font-bold uppercase tracking-widest px-3 py-1 rounded-full mb-4 shadow-sm">
                        <i class="fa-solid fa-snowflake"></i> <span data-i18n="hero_4_badge">Rantai Pendingin Presisi</span>
                    </span>
                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-tight text-white mb-4" data-i18n-html="hero_4_title">
                        Terminal Reefer & <br><span class="text-transparent bg-clip-text bg-gradient-to-r from-cyan-400 via-blue-300 to-sky-200">Pemantauan Suhu IoT Real-Time</span>
                    </h1>
                    <p class="text-sm sm:text-base lg:text-lg text-slate-100 font-normal leading-relaxed mb-8 max-w-2xl drop-shadow" data-i18n="hero_4_desc">
                        300 soket plug points mandiri dengan sistem deteksi deviasi suhu real-time untuk kargo farmasi, daging, susu, dan buah bernilai tinggi.
                    </p>
                    <div class="flex flex-wrap items-center gap-4">
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-3 px-7 py-3.5 rounded-full bg-cyan-600 hover:bg-cyan-500 text-white font-bold text-sm tracking-wide shadow-xl transition-all transform hover:scale-105">
                            <span data-i18n="hero_4_btn1">Monitoring Reefer</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <a href="#highlights" class="link-arrow-circle text-white hover:text-cyan-300 px-3 py-2">
                            <i><i class="fa-solid fa-arrow-right"></i></i>
                            <span data-i18n="hero_4_btn2">Spesifikasi Terminal</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- SLIDE 5: Customs CEISA 4.0 & Smart Gate -->
        <div class="hero-slide" style="background-image: url('assets/img/facilities/gatehouse_in.jpg');" data-index="4">
            <div class="absolute inset-0 hero-daylight-vignette"></div>
            <div class="relative w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 h-full flex flex-col justify-center pt-28 pb-28 text-white">
                <div class="max-w-3xl">
                    <span class="inline-flex items-center gap-2 bg-amber-600 text-white text-[11px] font-bold uppercase tracking-widest px-3 py-1 rounded-full mb-4 shadow-sm">
                        <i class="fa-solid fa-shield-halved"></i> <span data-i18n="hero_5_badge">Otomasi Gerbang & CEISA 4.0</span>
                    </span>
                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-tight text-white mb-4" data-i18n-html="hero_5_title">
                        Smart Gate Otomatis & <br><span class="text-transparent bg-clip-text bg-gradient-to-r from-amber-400 via-orange-300 to-yellow-200">Clearance Bea Cukai Instan</span>
                    </h1>
                    <p class="text-sm sm:text-base lg:text-lg text-slate-100 font-normal leading-relaxed mb-8 max-w-2xl drop-shadow" data-i18n="hero_5_desc">
                        Pembacaan RFID UHF ISO 18000-6C, kamera OCR pelat nomor, dan timbangan gantry 80 ton otomatis yang tersinkronisasi langsung dengan SPPB DJBC.
                    </p>
                    <div class="flex flex-wrap items-center gap-4">
                        <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-3 px-7 py-3.5 rounded-full bg-amber-600 hover:bg-amber-500 text-white font-bold text-sm tracking-wide shadow-xl transition-all transform hover:scale-105">
                            <span data-i18n="hero_5_btn1">Buka Modul Gate</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <a href="#documents" class="link-arrow-circle text-white hover:text-amber-300 px-3 py-2">
                            <i><i class="fa-solid fa-arrow-right"></i></i>
                            <span data-i18n="hero_5_btn2">Standar Keselamatan Gate</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- PROGRESS BAR BOTTOM TABS (TERLETAK PASTI DI BOTTOM: 0, TIDAK BISA TERTABRAK HEADER!) -->
        <div class="absolute bottom-0 left-0 right-0 z-30 pt-6 pb-5 bg-gradient-to-t from-slate-950 via-slate-950/70 to-transparent">
            <div class="w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 sm:gap-4 border-t border-white/20 pt-3">
                    
                    <div class="hero-tab active" onclick="switchHeroSlide(0)">
                        <div class="text-[11px] sm:text-xs tracking-wider uppercase tab-name truncate font-semibold" data-i18n="tab_0">Solusi Intermodal</div>
                        <div class="track-bar">
                            <div class="fill-bar" id="progressBar0"></div>
                        </div>
                    </div>

                    <div class="hero-tab" onclick="switchHeroSlide(1)">
                        <div class="text-[11px] sm:text-xs tracking-wider uppercase tab-name truncate font-semibold" data-i18n="tab_1">Rail Siding Pasoso</div>
                        <div class="track-bar">
                            <div class="fill-bar" id="progressBar1"></div>
                        </div>
                    </div>

                    <div class="hero-tab" onclick="switchHeroSlide(2)">
                        <div class="text-[11px] sm:text-xs tracking-wider uppercase tab-name truncate font-semibold" data-i18n="tab_2">CFS & Konsolidasi</div>
                        <div class="track-bar">
                            <div class="fill-bar" id="progressBar2"></div>
                        </div>
                    </div>

                    <div class="hero-tab" onclick="switchHeroSlide(3)">
                        <div class="text-[11px] sm:text-xs tracking-wider uppercase tab-name truncate font-semibold" data-i18n="tab_3">Reefer Cold Chain</div>
                        <div class="track-bar">
                            <div class="fill-bar" id="progressBar3"></div>
                        </div>
                    </div>

                    <div class="hero-tab col-span-2 sm:col-span-1" onclick="switchHeroSlide(4)">
                        <div class="text-[11px] sm:text-xs tracking-wider uppercase tab-name truncate font-semibold" data-i18n="tab_4">Smart Gate CEISA 4.0</div>
                        <div class="track-bar">
                            <div class="fill-bar" id="progressBar4"></div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 4. LATEST UPDATES (Petronas Media Releases / News Section - CERAH)  -->
    <!-- =================================================================== -->
    <section id="updates" class="py-14 sm:py-16 bg-white text-slate-800 relative overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer -->
        <div class="cidp-batik-layer" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- Section Header -->
            <div class="flex flex-col md:flex-row md:items-end justify-between mb-8 gap-4">
                <div>
                    <h2 class="text-2xl sm:text-4xl font-extrabold tracking-tight text-slate-900" data-i18n-html="upd_title">
                        <span class="text-orange-600 font-black">Pembaruan</span> Terkini &amp; Rilis Operasional
                    </h2>
                    <p class="text-slate-500 text-xs sm:text-sm mt-1.5 max-w-xl" data-i18n="upd_desc">
                        Pengumuman kepabeanan, jadwal shunting kereta api, dan pembaruan telemetri operasional.
                    </p>
                </div>
                <a href="#documents" class="link-arrow-circle text-orange-600 hover:text-orange-700">
                    <i><i class="fa-solid fa-arrow-right"></i></i>
                    <span data-i18n="upd_all">Lihat Semua Dokumen &amp; Rilis</span>
                </a>
            </div>

            <!-- News Grid: 1 Large Featured Card + 3 Side Cards (Petronas Layout) -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-stretch">
                
                <!-- FEATURED CARD (Col 5) -->
                <div class="lg:col-span-5">
                    <div onclick="openLoginModal()" class="group relative block h-full min-h-[440px] rounded-3xl overflow-hidden shadow-md hover:shadow-xl border border-slate-200 cursor-pointer transition-all">
                        <div class="absolute inset-0 bg-cover bg-center transition-transform duration-700 group-hover:scale-105" style="background-image: url('assets/img/facilities/customs_office.jpg');"></div>
                        <div class="absolute inset-0 bg-gradient-to-t from-slate-950 via-slate-950/50 to-transparent"></div>
                        
                        <!-- Badge Featured -->
                        <div class="absolute top-6 left-6">
                            <span class="bg-orange-600 text-white font-bold text-[11px] uppercase tracking-wider px-3.5 py-1.5 rounded-full shadow-md" data-i18n="upd_f_badge">
                                Rilis Utama
                            </span>
                        </div>

                        <!-- Content Bottom -->
                        <div class="absolute bottom-6 left-6 right-6 text-white">
                            <div class="flex items-center justify-between text-xs font-mono text-orange-400 mb-2">
                                <span data-i18n="upd_f_cat">KEPABEANAN & CEISA</span>
                                <span data-i18n="upd_date_1">12 Oktober 2026</span>
                            </div>
                            <h3 class="text-xl sm:text-2xl font-bold leading-snug group-hover:text-orange-300 transition-colors" data-i18n="upd_f_title">
                                CIDP Resmikan Integrasi API Host-to-Host CEISA 4.0 Bea Cukai untuk Otomasi SPPB Real-Time
                            </h3>
                            <div class="mt-4 flex items-center gap-2 text-xs font-semibold text-slate-200 group-hover:text-white transition-colors">
                                <span data-i18n="upd_f_btn">Buka Akses Konsol Sistem</span>
                                <i class="fa-solid fa-arrow-right text-[10px] transform group-hover:translate-x-1 transition-transform"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- RIGHT CARDS (Col 7 - 3 Cards Horizontal / Stack) -->
                <div class="lg:col-span-7 flex flex-col justify-between gap-5">
                    
                    <!-- Card 1 -->
                    <div onclick="openLoginModal()" class="group flex flex-col sm:flex-row gap-5 p-5 rounded-2xl bg-slate-50 border border-slate-200 hover:border-orange-500 hover:bg-orange-50/20 hover:shadow-md transition-all cursor-pointer">
                        <div class="w-full sm:w-44 h-32 rounded-xl overflow-hidden flex-shrink-0 bg-cover bg-center shadow-xs" style="background-image: url('assets/img/facilities/workshop_mr.jpg');"></div>
                        <div class="flex flex-col justify-center">
                            <div class="flex items-center justify-between text-xs font-mono text-slate-500 mb-1.5">
                                <span class="text-blue-600 font-bold" data-i18n="upd_c1_cat">MAINTENANCE & REPAIR</span>
                                <span data-i18n="upd_date_2">8 Oktober 2026</span>
                            </div>
                            <h4 class="text-base font-bold text-slate-900 group-hover:text-orange-600 transition-colors leading-snug" data-i18n="upd_c1_title">
                                Workshop M&R Rampungkan Kalibrasi Berkala 3 Unit Reach Stacker Kalmar DRG450
                            </h4>
                            <p class="text-xs text-slate-500 mt-2 line-clamp-2 leading-relaxed" data-i18n="upd_c1_desc">
                                Uji beban dinamis dan pemeriksaan sertifikasi twistlock memastikan kesiapan alat berat dalam melayani penumpukan 4-tier berstandar keselamatan internasional.
                            </p>
                        </div>
                    </div>

                    <!-- Card 2 -->
                    <div onclick="openLoginModal()" class="group flex flex-col sm:flex-row gap-5 p-5 rounded-2xl bg-slate-50 border border-slate-200 hover:border-orange-500 hover:bg-orange-50/20 hover:shadow-md transition-all cursor-pointer">
                        <div class="w-full sm:w-44 h-32 rounded-xl overflow-hidden flex-shrink-0 bg-cover bg-center shadow-xs" style="background-image: url('assets/img/facilities/datacenter_noc.jpg');"></div>
                        <div class="flex flex-col justify-center">
                            <div class="flex items-center justify-between text-xs font-mono text-slate-500 mb-1.5">
                                <span class="text-purple-600 font-bold" data-i18n="upd_c2_cat">INFRASTRUKTUR NOC</span>
                                <span data-i18n="upd_date_3">1 Oktober 2026</span>
                            </div>
                            <h4 class="text-base font-bold text-slate-900 group-hover:text-orange-600 transition-colors leading-snug" data-i18n="upd_c2_title">
                                Peningkatan Data Center Tier-3 CIDP Mencapai Uptime 99.98% untuk Sistem Billing & IoT
                            </h4>
                            <p class="text-xs text-slate-500 mt-2 line-clamp-2 leading-relaxed" data-i18n="upd_c2_desc">
                                Pemantauan telemetri terpadu 26 titik hardware IoT dan sistem redundansi cloud multi-zona menjamin kelancaran operasional gerbang dan penumpukan tanpa henti.
                            </p>
                        </div>
                    </div>

                    <!-- Card 3 -->
                    <div onclick="openLoginModal()" class="group flex flex-col sm:flex-row gap-5 p-5 rounded-2xl bg-slate-50 border border-slate-200 hover:border-orange-500 hover:bg-orange-50/20 hover:shadow-md transition-all cursor-pointer">
                        <div class="w-full sm:w-44 h-32 rounded-xl overflow-hidden flex-shrink-0 bg-cover bg-center shadow-xs" style="background-image: url('assets/img/facilities/kantor_utama.jpg');"></div>
                        <div class="flex flex-col justify-center">
                            <div class="flex items-center justify-between text-xs font-mono text-slate-500 mb-1.5">
                                <span class="text-emerald-600 font-bold" data-i18n="upd_c3_cat">KEMITRAAN EKOSISTEM</span>
                                <span data-i18n="upd_date_4">24 September 2026</span>
                            </div>
                            <h4 class="text-base font-bold text-slate-900 group-hover:text-orange-600 transition-colors leading-snug" data-i18n="upd_c3_title">
                                Pembukaan Loket Satu Atap Bea Cukai, Bank Mandiri, dan Kantor Perwakilan ALFI
                            </h4>
                            <p class="text-xs text-slate-500 mt-2 line-clamp-2 leading-relaxed" data-i18n="upd_c3_desc">
                                Percepat proses pengurusan dokumen ekspor-impor dan pembayaran nota tagihan jasa pelabuhan kering hanya dalam hitungan menit di Gedung Utama.
                            </p>
                        </div>
                    </div>

                </div>

            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 5. OUR INTERMODAL JOURNEY (Petronas 3-Card Transition Journey)       -->
    <!-- =================================================================== -->
    <section id="pillars" class="py-14 sm:py-16 bg-slate-50/90 border-y border-slate-200/60 relative overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer -->
        <div class="cidp-batik-layer" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- Section Header -->
            <div class="flex flex-col md:flex-row md:items-end justify-between mb-8 sm:mb-10 gap-4">
                <div>
                    <span class="text-xs font-bold uppercase tracking-widest text-orange-600" data-i18n="pil_tag">TRIDHARMA LOGISTIK CIDP</span>
                    <h2 class="text-2xl sm:text-4xl font-extrabold tracking-tight text-slate-900 mt-1.5" data-i18n-html="pil_title">
                        Pilar <span class="text-orange-600">Ekosistem Digital</span> Terpadu
                    </h2>
                    <p class="text-slate-600 text-xs sm:text-sm mt-1.5 max-w-xl" data-i18n="pil_desc">
                        Tiga sistem inti untuk melacak, menggerakkan, dan mengonsolidasi muatan kargo antarmoda secara presisi.
                    </p>
                </div>
                <button type="button" onclick="openLoginModal()" class="link-arrow-circle text-orange-600 hover:text-orange-700">
                    <i><i class="fa-solid fa-arrow-right"></i></i>
                    <span data-i18n="pil_all">Buka Seluruh Modul Terpadu</span>
                </button>
            </div>

            <!-- 3 Tall Rounded Image Cards with Slide-Up Hover Overlays -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                
                <!-- CARD 1: Yard Management System (YMS) -->
                <div class="pillar-box group">
                    <div class="box-img" style="background-image: url('assets/img/facilities/stacking_yard.jpg');"></div>
                    <div class="box-grad"></div>
                    
                    <!-- Default State -->
                    <div class="box-base text-white">
                        <div class="text-xs font-mono text-amber-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card1_base_tag">01 &bull; MANAJEMEN LAPANGAN</div>
                        <h3 class="text-2xl font-black" data-i18n="pil_card1_base_title">Yard Management System</h3>
                        <div class="mt-3 flex items-center gap-2 text-xs text-slate-200">
                            <span data-i18n="pil_hover_hint">Arahkan kursor untuk rincian</span>
                            <i class="fa-solid fa-arrow-up text-[10px]"></i>
                        </div>
                    </div>

                    <!-- Hover State -->
                    <div class="box-hover text-white">
                        <div class="text-xs font-mono text-amber-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card1_hover_tag">01 &bull; YMS ENGINE</div>
                        <h4 class="text-xl font-black mb-2" data-i18n="pil_card1_hover_title">Presisi Spasial & Zero Misplacement</h4>
                        <p class="text-xs text-slate-200 leading-relaxed mb-4" data-i18n="pil_card1_hover_desc">
                            Otomasi penataan Blok A hingga E dengan batasan 4-tier stacking, kalkulasi dwell time otomatis, dan pelacakan GPS alat berat Kalmar Reach Stacker dalam visualisasi denah interaktif.
                        </p>
                        <div class="pt-3 border-t border-white/20 flex items-center justify-between">
                            <span class="text-[11px] font-mono text-emerald-300"><i class="fa-solid fa-check mr-1"></i> <span data-i18n="pil_card1_hover_stat">100% Akurasi Slot</span></span>
                            <button type="button" onclick="openLoginModal()" class="text-xs font-bold text-amber-300 hover:text-white flex items-center gap-1.5">
                                <span data-i18n="pil_card1_btn">Buka Modul</span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- CARD 2: Transport Management System (TMS) -->
                <div class="pillar-box group">
                    <div class="box-img" style="background-image: url('assets/img/facilities/rail_siding.jpg');"></div>
                    <div class="box-grad"></div>
                    
                    <!-- Default State -->
                    <div class="box-base text-white">
                        <div class="text-xs font-mono text-cyan-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card2_base_tag">02 &bull; ANTARMODA KERETA & TRUK</div>
                        <h3 class="text-2xl font-black" data-i18n="pil_card2_base_title">Transport Management System</h3>
                        <div class="mt-3 flex items-center gap-2 text-xs text-slate-200">
                            <span data-i18n="pil_hover_hint">Arahkan kursor untuk rincian</span>
                            <i class="fa-solid fa-arrow-up text-[10px]"></i>
                        </div>
                    </div>

                    <!-- Hover State -->
                    <div class="box-hover text-white">
                        <div class="text-xs font-mono text-cyan-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card2_hover_tag">02 &bull; TMS ENGINE</div>
                        <h4 class="text-xl font-black mb-2" data-i18n="pil_card2_hover_title">Sinkronisasi Shunting Pasoso</h4>
                        <p class="text-xs text-slate-200 leading-relaxed mb-4" data-i18n-html="pil_card2_hover_desc">
                            Manajemen jadwal rangkaian 60 TEU kereta api logistik rute Tanjung Priok &ndash; CIDP, serta pengaturan internal shunting Head Truck KTT-01/02/03 demi kelancaran gate dispatch.
                        </p>
                        <div class="pt-3 border-t border-white/20 flex items-center justify-between">
                            <span class="text-[11px] font-mono text-cyan-300"><i class="fa-solid fa-train mr-1"></i> <span data-i18n="pil_card2_hover_stat">Rangkaian 60 TEU</span></span>
                            <button type="button" onclick="openLoginModal()" class="text-xs font-bold text-cyan-300 hover:text-white flex items-center gap-1.5">
                                <span data-i18n="pil_card2_btn">Buka Modul</span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- CARD 3: Warehouse Management System (WMS & CFS) -->
                <div class="pillar-box group">
                    <div class="box-img" style="background-image: url('assets/img/facilities/cfs_warehouse.jpg');"></div>
                    <div class="box-grad"></div>
                    
                    <!-- Default State -->
                    <div class="box-base text-white">
                        <div class="text-xs font-mono text-emerald-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card3_base_tag">03 &bull; CFS & GUDANG KONSOLIDASI</div>
                        <h3 class="text-2xl font-black" data-i18n="pil_card3_base_title">Warehouse Management System</h3>
                        <div class="mt-3 flex items-center gap-2 text-xs text-slate-200">
                            <span data-i18n="pil_hover_hint">Arahkan kursor untuk rincian</span>
                            <i class="fa-solid fa-arrow-up text-[10px]"></i>
                        </div>
                    </div>

                    <!-- Hover State -->
                    <div class="box-hover text-white">
                        <div class="text-xs font-mono text-emerald-300 uppercase tracking-widest mb-1" data-i18n-html="pil_card3_hover_tag">03 &bull; WMS & CFS ENGINE</div>
                        <h4 class="text-xl font-black mb-2" data-i18n="pil_card3_hover_title">Stripping, Stuffing & Barcoding</h4>
                        <p class="text-xs text-slate-200 leading-relaxed mb-4" data-i18n="pil_card3_hover_desc">
                            Pengelolaan alur konsolidasi LCL/FCL, pelacakan barcode palet berstandar GS1, penataan racking gudang CFS, dan koneksi langsung dengan penagihan biaya storage ERP.
                        </p>
                        <div class="pt-3 border-t border-white/20 flex items-center justify-between">
                            <span class="text-[11px] font-mono text-emerald-300"><i class="fa-solid fa-barcode mr-1"></i> <span data-i18n="pil_card3_hover_stat">Barcode GS1 Ready</span></span>
                            <button type="button" onclick="openLoginModal()" class="text-xs font-bold text-emerald-300 hover:text-white flex items-center gap-1.5">
                                <span data-i18n="pil_card3_btn">Buka Modul</span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </button>
                        </div>
                    </div>
                </div>

            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 6. OPERATIONAL & FINANCIAL RESULTS (Bright Blue Corporate Section)  -->
    <!-- =================================================================== -->
    <section id="performance" class="relative py-14 sm:py-16 bg-gradient-to-br from-[#004b87] via-[#0170b9] to-[#002f5e] text-white overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer (Dark Theme) -->
        <div class="cidp-batik-layer-dark" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- Heading -->
            <div class="max-w-2xl mb-8">
                <span class="text-xs font-mono text-amber-300 uppercase tracking-widest font-bold" data-i18n="perf_tag">KINERJA OPERASIONAL &amp; HSSE</span>
                <h2 class="text-2xl sm:text-4xl font-black text-white mt-1.5 leading-tight" data-i18n-html="perf_title">
                    Hasil Kinerja Terminal <br><span class="text-amber-300">Tahun Berjalan 2026</span>
                </h2>
                <p class="text-blue-100 text-xs sm:text-sm mt-2 leading-relaxed font-normal" data-i18n="perf_desc">
                    Efisiensi teruji melalui integrasi digital penuh dan koridor kereta kargo antarmoda terpadu.
                </p>
            </div>

            <!-- 3 Rounded Glass Stat Cards (Frosted Glass Cerah & Elegan) -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8 sm:mb-10">
                
                <div class="rounded-2xl p-6 bg-white/15 backdrop-blur-md border border-white/25 shadow-xl">
                    <div class="text-xs font-mono text-blue-100 uppercase tracking-wider font-semibold" data-i18n="perf_kpi1_title">Kapasitas Throughput</div>
                    <div class="text-3xl sm:text-4xl font-extrabold text-white my-3 font-mono">45.000 <span class="text-xl text-amber-300" data-i18n="perf_kpi1_unit">TEU</span></div>
                    <div class="text-xs text-blue-100 flex items-center gap-1.5">
                        <i class="fa-solid fa-arrow-trend-up text-amber-300"></i>
                        <span data-i18n="perf_kpi1_sub">Meningkat 28% dibandingkan tahun lalu</span>
                    </div>
                </div>

                <div class="rounded-2xl p-6 bg-white/15 backdrop-blur-md border border-white/25 shadow-xl">
                    <div class="text-xs font-mono text-blue-100 uppercase tracking-wider font-semibold" data-i18n="perf_kpi2_title">Rata-Rata Dwell Time</div>
                    <div class="text-3xl sm:text-4xl font-extrabold text-white my-3 font-mono">1.8 <span class="text-xl text-cyan-300" data-i18n="perf_kpi2_unit">Hari</span></div>
                    <div class="text-xs text-blue-100 flex items-center gap-1.5">
                        <i class="fa-solid fa-clock text-cyan-300"></i>
                        <span data-i18n="perf_kpi2_sub">Di bawah rata-rata konvensional 3.8 hari</span>
                    </div>
                </div>

                <div class="rounded-2xl p-6 bg-white/15 backdrop-blur-md border border-white/25 shadow-xl">
                    <div class="text-xs font-mono text-blue-100 uppercase tracking-wider font-semibold" data-i18n="perf_kpi3_title">Reduksi Emisi Gas Buang (CO₂)</div>
                    <div class="text-3xl sm:text-4xl font-extrabold text-white my-3 font-mono">-76% <span class="text-xl text-emerald-300" data-i18n="perf_kpi3_unit">CO₂</span></div>
                    <div class="text-xs text-blue-100 flex items-center gap-1.5">
                        <i class="fa-solid fa-leaf text-emerald-300"></i>
                        <span data-i18n="perf_kpi3_sub">Pengalihan ke moda kereta logistik hijau</span>
                    </div>
                </div>

            </div>

            <!-- KEY DOCUMENTS DOWNLOAD ROWS -->
            <div id="documents" class="pt-8 border-t border-white/20">
                <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 mb-6">
                    <h3 class="text-lg font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-file-pdf text-amber-300"></i>
                        <span data-i18n="perf_doc_title">Dokumen Regulasi, SOP & Laporan Resmi</span>
                    </h3>
                    <span class="text-xs font-mono text-blue-200" data-i18n="perf_doc_format">Format: Dokumen Resmi Terverifikasi</span>
                </div>

                <div class="space-y-3">
                    
                    <!-- Document Row 1 -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between p-4 rounded-2xl bg-white/10 border border-white/20 hover:bg-white/15 transition-colors gap-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-orange-500 text-white flex items-center justify-center font-bold text-xs shadow-xs">
                                SOP
                            </div>
                            <div>
                                <div class="text-sm font-bold text-white" data-i18n="perf_doc1_title">Standar Operasional Prosedur (SOP) Gate In/Out & Pemeriksaan CEISA 4.0</div>
                                <div class="text-[11px] text-blue-100" data-i18n="perf_doc1_desc">Pedoman resmi pengemudi truk, kartu RFID, dan validasi SPPB Bea Cukai</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-mono text-blue-100">
                            <span data-i18n="perf_doc1_date">28 Feb 2026</span>
                            <a href="docs/CIDP_DPMS_Comprehensive_Tutorial_Guide.docx" download class="px-4 py-2 rounded-xl bg-white text-cdp-navy hover:bg-orange-500 hover:text-white font-bold transition-all shadow-xs flex items-center gap-2">
                                <i class="fa-solid fa-download text-xs"></i>
                                <span data-i18n="perf_doc_btn">Unduh</span>
                            </a>
                        </div>
                    </div>

                    <!-- Document Row 2 -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between p-4 rounded-2xl bg-white/10 border border-white/20 hover:bg-white/15 transition-colors gap-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-cyan-500 text-white flex items-center justify-center font-bold text-xs shadow-xs">
                                LPR
                            </div>
                            <div>
                                <div class="text-sm font-bold text-white" data-i18n="perf_doc2_title">Laporan Kinerja Integrasi Antarmoda Dry Port FY2025/2026</div>
                                <div class="text-[11px] text-blue-100" data-i18n="perf_doc2_desc">Analisis statistik dwell time, penghematan bahan bakar, dan throughput kontainer</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-mono text-blue-100">
                            <span data-i18n="perf_doc2_date">15 Jan 2026</span>
                            <a href="docs/CIDP_DPMS_Comprehensive_Tutorial_Guide.docx" download class="px-4 py-2 rounded-xl bg-white text-cdp-navy hover:bg-cyan-500 hover:text-white font-bold transition-all shadow-xs flex items-center gap-2">
                                <i class="fa-solid fa-download text-xs"></i>
                                <span data-i18n="perf_doc_btn">Unduh</span>
                            </a>
                        </div>
                    </div>

                    <!-- Document Row 3 -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between p-4 rounded-2xl bg-white/10 border border-white/20 hover:bg-white/15 transition-colors gap-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center font-bold text-xs shadow-xs">
                                K3
                            </div>
                            <div>
                                <div class="text-sm font-bold text-white" data-i18n="perf_doc3_title">Manual Kepatuhan HSSE & Tanggap Darurat Dangerous Goods (DG Yard)</div>
                                <div class="text-[11px] text-blue-100" data-i18n="perf_doc3_desc">Protokol keselamatan kerja zona penumpukan muatan B3 berstandar IMO</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-mono text-blue-100">
                            <span data-i18n="perf_doc3_date">10 Jan 2026</span>
                            <a href="docs/CIDP_DPMS_Comprehensive_Tutorial_Guide.docx" download class="px-4 py-2 rounded-xl bg-white text-cdp-navy hover:bg-emerald-500 hover:text-white font-bold transition-all shadow-xs flex items-center gap-2">
                                <i class="fa-solid fa-download text-xs"></i>
                                <span data-i18n="perf_doc_btn">Unduh</span>
                            </a>
                        </div>
                    </div>

                </div>
            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 7. HIGHLIGHTS (Petronas Accordion + Dynamic Image Swap - CERAH)      -->
    <!-- =================================================================== -->
    <section id="highlights" class="py-14 sm:py-16 bg-white text-slate-800 relative overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer -->
        <div class="cidp-batik-layer" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- Section Header -->
            <div class="mb-8">
                <span class="text-xs font-mono text-orange-600 uppercase tracking-widest font-bold" data-i18n="fac_tag">INFRASTRUKTUR TERMINAL 35 HA</span>
                <h2 class="text-2xl sm:text-4xl font-extrabold text-slate-900 mt-1" data-i18n-html="fac_title">
                    Sorotan <span class="text-orange-600">Fasilitas Unggulan</span>
                </h2>
                <p class="text-slate-500 text-xs sm:text-sm mt-1 max-w-xl" data-i18n="fac_desc">
                    Pilih fasilitas untuk memeriksa spesifikasi teknis dan visualisasi operasional.
                </p>
            </div>

            <!-- 2-Column: Left Dynamic Image Stage + Right Compact Accordion -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                
                <!-- LEFT IMAGE STAGE (Desktop) -->
                <div class="lg:col-span-6 hidden lg:block">
                    <div class="relative w-full h-[450px] rounded-2xl overflow-hidden shadow-lg border border-slate-200">
                        <div id="highlightImageDisplay" class="absolute inset-0 bg-cover bg-center transition-all duration-300" style="background-image: url('assets/img/facilities/datacenter_noc.jpg');"></div>
                        <div class="absolute inset-0 bg-gradient-to-t from-slate-950 via-slate-950/40 to-transparent"></div>
                        <div class="absolute bottom-6 left-6 right-6 text-white">
                            <span id="highlightBadge" class="bg-orange-600 text-white text-[10px] font-bold uppercase tracking-wider px-3 py-1 rounded-full shadow-xs">
                                PUSAT KENDALI NOC
                            </span>
                            <h4 id="highlightCaption" class="text-lg sm:text-xl font-bold mt-2">
                                Data Center Tier-3 & Network Operations Center (NOC)
                            </h4>
                            <div id="highlightSpecs" class="mt-2.5 flex flex-wrap gap-2 text-[10px] text-slate-200">
                                <span class="bg-white/15 px-2.5 py-0.5 rounded backdrop-blur-xs font-mono">Tier-3 Uptime 99.98%</span>
                                <span class="bg-white/15 px-2.5 py-0.5 rounded backdrop-blur-xs font-mono">26 Sensor IoT</span>
                                <span class="bg-white/15 px-2.5 py-0.5 rounded backdrop-blur-xs font-mono">Redundansi Cloud</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- RIGHT ACCORDION LIST -->
                <div class="lg:col-span-6 space-y-3">
                    
                    <!-- Accordion Item 1 (Active by default) -->
                    <div class="accordion-item-box p-4 rounded-2xl bg-orange-50/50 border border-orange-500 cursor-pointer transition-all shadow-xs" onclick="selectHighlight(0)">
                        <!-- Mobile Thumbnail -->
                        <div class="lg:hidden w-full h-40 rounded-xl bg-cover bg-center mb-3 shadow-xs" style="background-image: url('assets/img/facilities/datacenter_noc.jpg');"></div>
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-lg bg-orange-600 text-white flex items-center justify-center font-bold text-xs shrink-0 shadow-xs">
                                    01
                                </div>
                                <div>
                                    <h3 class="font-bold text-slate-900 text-sm sm:text-base" data-i18n="fac_item1_title">Data Center Tier-3 & NOC CIDP</h3>
                                    <div class="text-[11px] text-slate-500" data-i18n="fac_item1_sub">Pusat Komando Jaringan & Telemetri</div>
                                </div>
                            </div>
                            <i class="fa-solid fa-chevron-right text-orange-600 text-xs"></i>
                        </div>
                        <div class="accordion-desc mt-2.5 text-xs text-slate-600 leading-relaxed pl-11">
                            <p class="mb-2" data-i18n="fac_item1_desc">Pusat kontrol 26 perangkat hardware IoT, server redundansi DPMS, dan pengawasan CCTV AI perimeter berkesinambungan.</p>
                            <div class="flex flex-wrap gap-1.5 text-[10px]">
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item1_tag1">Tier-3 Uptime 99.98%</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item1_tag2">26 Hardware IoT</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item1_tag3">AI Perimeter CCTV</span>
                            </div>
                        </div>
                    </div>

                    <!-- Accordion Item 2 -->
                    <div class="accordion-item-box p-4 rounded-2xl bg-slate-50 border border-slate-200 cursor-pointer hover:border-slate-300 transition-all" onclick="selectHighlight(1)">
                        <!-- Mobile Thumbnail -->
                        <div class="lg:hidden w-full h-40 rounded-xl bg-cover bg-center mb-3 shadow-xs" style="background-image: url('assets/img/facilities/workshop_mr.jpg');"></div>
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-lg bg-slate-200 text-slate-700 flex items-center justify-center font-bold text-xs shrink-0">
                                    02
                                </div>
                                <div>
                                    <h3 class="font-bold text-slate-900 text-sm sm:text-base" data-i18n="fac_item2_title">Workshop Maintenance & Repair (M&R)</h3>
                                    <div class="text-[11px] text-slate-500" data-i18n="fac_item2_sub">Bengkel Kalmar & Rekondisi Kontainer</div>
                                </div>
                            </div>
                            <i class="fa-solid fa-chevron-right text-slate-400 text-xs"></i>
                        </div>
                        <div class="accordion-desc mt-2.5 text-xs text-slate-600 leading-relaxed pl-11 hidden">
                            <p class="mb-2" data-i18n="fac_item2_desc">Pemeliharaan alat berat Kalmar Reach Stacker, pengelasan struktur kontainer, dan pencucian kimia standar IICL.</p>
                            <div class="flex flex-wrap gap-1.5 text-[10px]">
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item2_tag1">Standar IICL</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item2_tag2">Kalmar DRG450 Care</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item2_tag3">Uji Segel ISO</span>
                            </div>
                        </div>
                    <!-- Accordion Item 3 -->
                    <div class="accordion-item-box p-4 rounded-2xl bg-slate-50 border border-slate-200 cursor-pointer hover:border-slate-300 transition-all" onclick="selectHighlight(2)">
                        <!-- Mobile Thumbnail -->
                        <div class="lg:hidden w-full h-40 rounded-xl bg-cover bg-center mb-3 shadow-xs" style="background-image: url('assets/img/facilities/gatehouse_in.jpg');"></div>
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-lg bg-slate-200 text-slate-700 flex items-center justify-center font-bold text-xs shrink-0">
                                    03
                                </div>
                                <div>
                                    <h3 class="font-bold text-slate-900 text-sm sm:text-base" data-i18n="fac_item3_title">Plaza Gate Otomatis 10 Lajur & Timbangan</h3>
                                    <div class="text-[11px] text-slate-500" data-i18n="fac_item3_sub">6 Lajur Gate-In & 4 Lajur Gate-Out</div>
                                </div>
                            </div>
                            <i class="fa-solid fa-chevron-right text-slate-400 text-xs"></i>
                        </div>
                        <div class="accordion-desc mt-2.5 text-xs text-slate-600 leading-relaxed pl-11 hidden">
                            <p class="mb-2" data-i18n="fac_item3_desc">Sepuluh lajur terintegrasi (6 Masuk + 4 Keluar) dengan kamera OCR nomor kontainer & pelat truk, scanner RFID UHF, dan 4 timbangan VGM 80 ton.</p>
                            <div class="flex flex-wrap gap-1.5 text-[10px]">
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item3_tag1">10 Lajur (6 In / 4 Out)</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item3_tag2">OCR & RFID UHF</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item3_tag3">Jembatan Timbang 80 Ton</span>
                            </div>
                        </div>
                    </div>

                    <!-- Accordion Item 4 -->
                    <div class="accordion-item-box p-4 rounded-2xl bg-slate-50 border border-slate-200 cursor-pointer hover:border-slate-300 transition-all" onclick="selectHighlight(3)">
                        <!-- Mobile Thumbnail -->
                        <div class="lg:hidden w-full h-40 rounded-xl bg-cover bg-center mb-3 shadow-xs" style="background-image: url('assets/img/facilities/kantor_utama.jpg');"></div>
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-lg bg-slate-200 text-slate-700 flex items-center justify-center font-bold text-xs shrink-0">
                                    04
                                </div>
                                <div>
                                    <h3 class="font-bold text-slate-900 text-sm sm:text-base" data-i18n="fac_item4_title">Gedung Kantor Utama & Bea Cukai</h3>
                                    <div class="text-[11px] text-slate-500" data-i18n="fac_item4_sub">Pusat Pelayanan Terpadu & Perbankan</div>
                                </div>
                            </div>
                            <i class="fa-solid fa-chevron-right text-slate-400 text-xs"></i>
                        </div>
                        <div class="accordion-desc mt-2.5 text-xs text-slate-600 leading-relaxed pl-11 hidden">
                            <p class="mb-2" data-i18n="fac_item4_desc">Pelayanan satu atap (One Stop Service) terpadu: perwakilan Hanggar Bea Cukai, perbankan, dan loket verifikasi dokumen.</p>
                            <div class="flex flex-wrap gap-1.5 text-[10px]">
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item4_tag1">Hanggar Bea Cukai</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item4_tag2">One Stop Service</span>
                                <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-slate-700 font-mono" data-i18n="fac_item4_tag3">Validasi CEISA 4.0</span>
                            </div>
                        </div>
                    </div>

                </div>

            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 8. OUR NETWORK (Petronas Collapsible Discover More Section - CERAH) -->
    <!-- =================================================================== -->
    <section id="network" class="py-14 sm:py-16 bg-slate-50/90 text-slate-800 border-t border-slate-200/60 relative overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer -->
        <div class="cidp-batik-layer" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">
            
            <!-- Collapsible Section Header (Petronas discover-more header) -->
            <div class="flex items-center justify-between mb-6 cursor-pointer" onclick="toggleNetworkSection()">
                <div>
                    <span class="text-xs font-mono text-orange-600 uppercase tracking-widest font-bold" data-i18n="net_tag">JEJAK JARINGAN KAMI</span>
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1" data-i18n-html="net_title">
                        Modul Sistem DPMS &amp; Jaringan Mitra
                    </h2>
                </div>
                <button class="w-10 h-10 rounded-full bg-white border border-slate-200 hover:bg-orange-600 hover:text-white text-slate-700 flex items-center justify-center transition-all shadow-xs" title="Buka/Tutup Jaringan">
                    <i class="fa-solid fa-chevron-down transition-transform duration-300" id="networkToggleCaret"></i>
                </button>
            </div>

            <!-- Collapsible Body Content -->
            <div id="networkContent" class="transition-all duration-500 overflow-hidden">
                
                <!-- 8 Core Modules of DPMS (Clean Bright Cards) -->
                <div class="mb-8">
                    <div class="text-xs font-mono text-slate-500 uppercase tracking-wider mb-5 flex items-center gap-2 font-bold">
                        <i class="fa-solid fa-layer-group text-orange-600"></i>
                        <span data-i18n="net_mod_title">8 Modul Fungsional Conclusion DPMS</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-5">
                        
                        <!-- Card 1: Gate -->
                        <div onclick="openLoginModal()" class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[140px]">
                            <div class="flex items-start justify-between">
                                <div class="w-9 h-9 rounded-xl bg-orange-100 text-orange-600 flex items-center justify-center text-base">
                                    <i class="fa-solid fa-id-card-clip"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">01</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m1_title">Gate Automation</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m1_desc">RFID UHF, kamera OCR, timbangan gantry otomatis & cetak e-Ticket SPK.</p>
                            </div>
                        </div>

                        <!-- Card 2: Yard Stacking -->
                        <div onclick="openLoginModal()" class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[140px]">
                            <div class="flex items-start justify-between">
                                <div class="w-9 h-9 rounded-xl bg-blue-100 text-cdp-blue flex items-center justify-center text-base">
                                    <i class="fa-solid fa-cubes"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">02</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m2_title">Yard Stacking Engine</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m2_desc">Slot Blok A-E, 4-tier stacking, dan optimasi Port of Discharge.</p>
                            </div>
                        </div>

                        <!-- Card 3: Rail Siding -->
                        <div onclick="openLoginModal()" class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[140px]">
                            <div class="flex items-start justify-between">
                                <div class="w-9 h-9 rounded-xl bg-purple-100 text-purple-600 flex items-center justify-center text-base">
                                    <i class="fa-solid fa-train-subway"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">03</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m3_title">Rail Siding Pasoso</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m3_desc">Rangkaian 60 TEU kereta kargo langsung terhubung Pelabuhan Tanjung Priok.</p>
                            </div>
                        </div>

                        <!-- Card 4: CFS & Konsolidasi -->
                        <div onclick="openLoginModal()" class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[140px]">
                            <div class="flex items-start justify-between">
                                <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center text-base">
                                    <i class="fa-solid fa-dolly"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">04</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m4_title">CFS Consolidation</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m4_desc">Stripping/stuffing kargo LCL dan pelacakan barcode palet berstandar GS1.</p>
                            </div>
                        </div>

                        <!-- Card 5: Reefer Telematics -->
                        <div onclick="openLoginModal()" class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[140px]">
                            <div class="flex items-start justify-between">
                                <div class="w-9 h-9 rounded-xl bg-cyan-100 text-cyan-600 flex items-center justify-center text-base">
                                    <i class="fa-solid fa-temperature-arrow-down"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">05</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m5_title">Reefer Telematics</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m5_desc">300 soket plug points 380V mandiri dengan telemetri suhu real-time presisi.</p>
                            </div>
                        </div>

                        <!-- Card 6: Kalmar Equipment GPS -->
                        <div onclick="openLoginModal()" class="p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[145px]">
                            <div class="flex items-start justify-between">
                                <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center text-lg">
                                    <i class="fa-solid fa-truck-moving"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">06</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m6_title">Equipment Telemetry</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m6_desc">Telemetri BBM, jam kerja, dan GPS presisi Kalmar DRG450 Reach Stacker.</p>
                            </div>
                        </div>

                        <!-- Card 7: Customs CEISA 4.0 -->
                        <div onclick="openLoginModal()" class="p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[145px]">
                            <div class="flex items-start justify-between">
                                <div class="w-10 h-10 rounded-xl bg-red-100 text-red-600 flex items-center justify-center text-lg">
                                    <i class="fa-solid fa-stamp"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">07</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m7_title">Bea Cukai CEISA 4.0</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m7_desc">Pertukaran data elektronik manifes, SPPB, PEB, PIB instan DJBC.</p>
                            </div>
                        </div>

                        <!-- Card 8: Billing ERP & Tarif -->
                        <div onclick="openLoginModal()" class="p-5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all cursor-pointer flex flex-col justify-between min-h-[145px]">
                            <div class="flex items-start justify-between">
                                <div class="w-10 h-10 rounded-xl bg-green-100 text-green-600 flex items-center justify-center text-lg">
                                    <i class="fa-solid fa-receipt"></i>
                                </div>
                                <span class="text-slate-400 text-xs font-mono">08</span>
                            </div>
                            <div class="mt-3">
                                <h4 class="font-bold text-slate-900 text-sm" data-i18n="net_m8_title">Billing ERP Engine</h4>
                                <p class="text-xs text-slate-500 mt-1 line-clamp-2" data-i18n="net_m8_desc">Otomasi kalkulasi lift-on/off, penumpukan progresif & faktur e-Tax.</p>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- Mitra Terintegrasi -->
                <?php
                $cidpPartners = [
                    [
                        'name' => 'KAI LOGISTIK',
                        'logo' => 'assets/img/partners/kai-logistik.svg',
                        'i18n' => 'net_p1_role',
                        'role' => 'Operator Kereta Intermodal',
                        'badge' => 'H2H Rail Siding',
                    ],
                    [
                        'name' => 'PELINDO',
                        'logo' => 'assets/img/Logo_Baru_Pelindo_(2021).png',
                        'i18n' => 'net_p2_role',
                        'role' => 'Pelabuhan Tanjung Priok',
                        'badge' => 'Priok Seaport Hub',
                    ],
                    [
                        'name' => 'BEA CUKAI',
                        'logo' => 'assets/img/Bea%20cukai.png',
                        'i18n' => 'net_p3_role',
                        'role' => 'CEISA 4.0 H2H Clearance',
                        'badge' => 'DJBC Kemenkeu RI',
                    ],
                    [
                        'name' => 'ALFI / ILFA',
                        'logo' => 'assets/img/partners/alfi-ilfa.png',
                        'i18n' => 'net_p4_role',
                        'role' => 'Asosiasi Forwarder Indonesia',
                        'badge' => 'Logistics Network',
                    ],
                ];

                $cidpClients = [
                    // Pelayaran Global (14)
                    ['name' => 'Maersk',            'logo' => 'assets/img/clients/maersk.svg',             'cat' => 'shipping_global',   'tag' => 'Global Shipping • Denmark'],
                    ['name' => 'MSC',               'logo' => 'assets/img/clients/msc.svg',                'cat' => 'shipping_global',   'tag' => 'Global Shipping • Switzerland'],
                    ['name' => 'CMA CGM',           'logo' => 'assets/img/clients/cma-cgm.svg',            'cat' => 'shipping_global',   'tag' => 'Global Shipping • France'],
                    ['name' => 'COSCO Shipping',    'logo' => 'assets/img/clients/cosco.svg',              'cat' => 'shipping_global',   'tag' => 'Global Shipping • China'],
                    ['name' => 'Hapag-Lloyd',       'logo' => 'assets/img/clients/hapag-lloyd.svg',        'cat' => 'shipping_global',   'tag' => 'Global Shipping • Germany'],
                    ['name' => 'ONE Line',          'logo' => 'assets/img/clients/one-line.svg',           'cat' => 'shipping_global',   'tag' => 'Ocean Network Express'],
                    ['name' => 'Evergreen Line',    'logo' => 'assets/img/clients/evergreen.svg',          'cat' => 'shipping_global',   'tag' => 'Global Shipping • Taiwan'],
                    ['name' => 'HMM',               'logo' => 'assets/img/clients/hmm.svg',                'cat' => 'shipping_global',   'tag' => 'Global Shipping • South Korea'],
                    ['name' => 'ZIM',               'logo' => 'assets/img/clients/zim.svg',                'cat' => 'shipping_global',   'tag' => 'Integrated Shipping • Global'],
                    ['name' => 'OOCL',              'logo' => 'assets/img/clients/oocl.svg',               'cat' => 'shipping_global',   'tag' => 'Container Line • Hong Kong'],
                    ['name' => 'K Line',            'logo' => 'assets/img/clients/k-line.png',             'cat' => 'shipping_global',   'tag' => 'Kawasaki Kisen • Japan'],
                    ['name' => 'SITC',              'logo' => 'assets/img/clients/sitc.svg',               'cat' => 'shipping_global',   'tag' => 'Intra-Asia Shipping'],
                    ['name' => 'RCL',               'logo' => 'assets/img/clients/rcl.png',                'cat' => 'shipping_global',   'tag' => 'Regional Container Lines'],
                    ['name' => 'Matson',            'logo' => 'assets/img/clients/matson.png',             'cat' => 'shipping_global',   'tag' => 'Pacific Container Line'],

                    // Pelayaran Nasional (6)
                    ['name' => 'Meratus Line',       'logo' => 'assets/img/clients/meratus.png',           'cat' => 'shipping_national', 'tag' => 'Pelayaran Nasional • ID'],
                    ['name' => 'SPIL',               'logo' => 'assets/img/clients/spil.svg',              'cat' => 'shipping_national', 'tag' => 'Salam Pacific Lines • ID'],
                    ['name' => 'Samudera Indonesia', 'logo' => 'assets/img/clients/samudera-indonesia.png','cat' => 'shipping_national', 'tag' => 'Shipping & Logistics • ID'],
                    ['name' => 'PT Temas Tbk',       'logo' => 'assets/img/clients/temas.png',             'cat' => 'shipping_national', 'tag' => 'Pelayaran Nusantara • ID'],
                    ['name' => 'Tanto Intim Line',   'logo' => 'assets/img/clients/tanto.png',             'cat' => 'shipping_national', 'tag' => 'Domestic Container • ID'],
                    ['name' => 'PT PELNI',           'logo' => 'assets/img/clients/pelni.svg',             'cat' => 'shipping_national', 'tag' => 'BUMN Tol Laut • ID'],

                    // Logistik, Freight Forwarding & 3PL (16)
                    ['name' => 'DHL',                'logo' => 'assets/img/clients/dhl.svg',               'cat' => 'logistics_3pl',     'tag' => 'Global Forwarding & 3PL'],
                    ['name' => 'Kuehne+Nagel',       'logo' => 'assets/img/clients/kuehne-nagel.png',      'cat' => 'logistics_3pl',     'tag' => 'Sea & Air Freight • Global'],
                    ['name' => 'DB Schenker',        'logo' => 'assets/img/clients/db-schenker.svg',       'cat' => 'logistics_3pl',     'tag' => 'Contract Logistics • Global'],
                    ['name' => 'DSV',                'logo' => 'assets/img/clients/dsv.png',               'cat' => 'logistics_3pl',     'tag' => 'Global Transport & Logistics'],
                    ['name' => 'Nippon Express',     'logo' => 'assets/img/clients/nippon-express.svg',    'cat' => 'logistics_3pl',     'tag' => 'NX Group Logistics • Japan'],
                    ['name' => 'CEVA Logistics',     'logo' => 'assets/img/clients/ceva-logistics.svg',    'cat' => 'logistics_3pl',     'tag' => '3PL & Freight Management'],
                    ['name' => 'Expeditors',         'logo' => 'assets/img/clients/expeditors.svg',        'cat' => 'logistics_3pl',     'tag' => 'Customs & Global Logistics'],
                    ['name' => 'GEODIS',             'logo' => 'assets/img/clients/geodis.svg',            'cat' => 'logistics_3pl',     'tag' => 'Supply Chain Operator'],
                    ['name' => 'Bollore Logistics',  'logo' => 'assets/img/clients/bollore-logistics.svg', 'cat' => 'logistics_3pl',     'tag' => 'International Forwarding'],
                    ['name' => 'FedEx Express',      'logo' => 'assets/img/clients/fedex.svg',             'cat' => 'logistics_3pl',     'tag' => 'Global Express Cargo'],
                    ['name' => 'UPS',                'logo' => 'assets/img/clients/ups.svg',               'cat' => 'logistics_3pl',     'tag' => 'Supply Chain & Parcel'],
                    ['name' => 'Puninar Logistics',  'logo' => 'assets/img/clients/puninar.png',           'cat' => 'logistics_3pl',     'tag' => 'Integrated Logistics • ID'],
                    ['name' => 'Pos Indonesia',      'logo' => 'assets/img/clients/pos-indonesia.svg',     'cat' => 'logistics_3pl',     'tag' => 'PosIND Logistik • ID'],
                    ['name' => 'JNE Express',        'logo' => 'assets/img/clients/jne.png',               'cat' => 'logistics_3pl',     'tag' => 'Cargo & Express • ID'],
                    ['name' => 'J&T Express',        'logo' => 'assets/img/clients/jnt-express.svg',       'cat' => 'logistics_3pl',     'tag' => 'Distribution Network • ID'],
                    ['name' => 'SiCepat Ekspres',    'logo' => 'assets/img/clients/sicepat.svg',           'cat' => 'logistics_3pl',     'tag' => 'Domestic Logistics • ID'],
                ];
                ?>
                <div class="pt-8 border-t border-slate-200">
                    <div class="text-xs font-mono text-slate-500 uppercase tracking-wider mb-6 flex items-center gap-2 font-bold">
                        <i class="fa-solid fa-handshake text-cdp-blue"></i>
                        <span data-i18n="net_part_title">Ekosistem Mitra Logistik Terintegrasi</span>
                    </div>

                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-center">
                        <?php foreach ($cidpPartners as $pt): ?>
                        <div class="p-4 sm:p-5 rounded-2xl bg-white border border-slate-200 hover:border-orange-500 hover:shadow-md transition-all shadow-2xs flex flex-col items-center justify-between group">
                            <div class="h-14 sm:h-16 w-full flex items-center justify-center px-2 mb-2.5">
                                <img src="<?= htmlspecialchars($pt['logo']) ?>" alt="Logo <?= htmlspecialchars($pt['name']) ?>" loading="lazy" class="max-h-12 sm:max-h-14 max-w-[175px] w-auto object-contain transition-transform duration-200 group-hover:scale-105">
                            </div>
                            <div class="w-full pt-2.5 border-t border-slate-100">
                                <div class="font-extrabold text-sm sm:text-base text-cdp-navy"><?= htmlspecialchars($pt['name']) ?></div>
                                <div class="text-[11px] text-slate-500 mt-0.5" data-i18n="<?= htmlspecialchars($pt['i18n']) ?>"><?= htmlspecialchars($pt['role']) ?></div>
                                <span class="inline-block mt-1.5 px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[9.5px] font-mono font-semibold"><?= htmlspecialchars($pt['badge']) ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Our Client: Perusahaan Pelayaran & Logistik -->
                <div class="pt-8 mt-8 border-t border-slate-200">
                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 mb-5">
                        <div>
                            <div class="text-xs font-mono text-slate-500 uppercase tracking-wider flex flex-wrap items-center gap-2 font-bold">
                                <i class="fa-solid fa-ship text-orange-600"></i>
                                <span data-i18n="net_client_title">Our Client &bull; Perusahaan Pelayaran &amp; Logistik</span>
                                <span class="px-2.5 py-0.5 rounded-full bg-orange-50 text-orange-700 border border-orange-200 text-[10px] font-extrabold tracking-normal normal-case" data-i18n="net_client_badge">36 Perusahaan Terkemuka</span>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-1" data-i18n="net_cli_note">
                                Mendukung operasional kontainer ekspor, impor &amp; domestik terhubung langsung dengan Koridor Tanjung Priok.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5" id="clientFilterTabs">
                            <button type="button" onclick="filterClientLogos('all', this)" data-filter="all" class="client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-[#002f5e] text-white shadow-2xs transition cursor-pointer" data-i18n="net_cli_all">Semua (36)</button>
                            <button type="button" onclick="filterClientLogos('shipping_global', this)" data-filter="shipping_global" class="client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-white border border-slate-200 text-slate-600 hover:border-orange-400 hover:text-orange-600 transition cursor-pointer" data-i18n="net_cli_global">Pelayaran Global (14)</button>
                            <button type="button" onclick="filterClientLogos('shipping_national', this)" data-filter="shipping_national" class="client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-white border border-slate-200 text-slate-600 hover:border-orange-400 hover:text-orange-600 transition cursor-pointer" data-i18n="net_cli_nat">Pelayaran Nasional (6)</button>
                            <button type="button" onclick="filterClientLogos('logistics_3pl', this)" data-filter="logistics_3pl" class="client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-white border border-slate-200 text-slate-600 hover:border-orange-400 hover:text-orange-600 transition cursor-pointer" data-i18n="net_cli_3pl">Logistik &amp; 3PL (16)</button>
                        </div>
                    </div>

                    <div id="ourClientLogoGrid" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-3">
                        <?php foreach ($cidpClients as $cl): ?>
                        <div data-client-cat="<?= htmlspecialchars($cl['cat']) ?>" class="client-logo-card p-3 rounded-xl bg-white border border-slate-200/90 hover:border-orange-500 hover:shadow-md transition-all shadow-2xs flex flex-col items-center justify-between text-center group min-h-[104px]">
                            <div class="h-12 w-full flex items-center justify-center px-1.5">
                                <img src="<?= htmlspecialchars($cl['logo']) ?>" alt="Logo <?= htmlspecialchars($cl['name']) ?>" loading="lazy" class="max-h-10 max-w-full w-auto object-contain transition-transform duration-200 group-hover:scale-105">
                            </div>
                            <div class="w-full pt-1.5 mt-1.5 border-t border-slate-100">
                                <div class="text-[11px] font-extrabold text-slate-800 truncate"><?= htmlspecialchars($cl['name']) ?></div>
                                <div class="text-[9.5px] font-medium text-slate-400 truncate"><?= htmlspecialchars($cl['tag']) ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 8B. OUR TEAM (GEN-Z EDITORIAL SHOWCASE & 5 KONSULTAN KELOMPOK 3)     -->
    <!-- =================================================================== -->
    <?php
    // Disusun berurutan persis dari kiri ke kanan pada foto assets/img/Foto bersama.jpeg
    $cidpTeamMembers = [
        [
            'no'       => '01',
            'name'     => 'Afriansyah Ayubi',
            'nim'      => '24D507001026',
            'short'    => 'Afriansyah',
            'pin_x'    => '34.5%',
            'badge'    => 'FINTECH & ERP',
            'role_key' => 'team_m1_role',
            'role_def' => 'Billing, Tariff Engine & Cloud ERP Odoo 17 Specialist',
            'job_key'  => 'team_m1_job',
            'job_def'  => 'Smart Billing [SRV-GATE-IN] & Gate-Out Rp 0, sinkronisasi Odoo 17 account.move, model finansial 10 tahun (NPV/IRR/PBP) & Tour Simulator 3D.',
            'icon'     => 'fa-file-invoice-dollar',
            'accent'   => 'from-amber-500 to-orange-500',
            'ring'     => 'ring-orange-400 border-orange-500',
            'pill_bg'  => 'bg-orange-50 text-orange-700 border-orange-200',
            'tags'     => ['Smart Billing', 'Odoo 17 ERP', 'NPV / IRR'],
        ],
        [
            'no'       => '02',
            'name'     => 'Zulfikar Jafarudin Fatah',
            'nim'      => '24D507001001',
            'short'    => 'Zulfikar',
            'pin_x'    => '42.2%',
            'badge'    => 'SYSTEM ARCH',
            'role_key' => 'team_m2_role',
            'role_def' => 'Lead System Architect & Full-Stack Lead',
            'job_key'  => 'team_m2_job',
            'job_def'  => 'Arsitektur 4-Layer, Engine SSoT 32 tabel, AI Agent Otonom 16 tools + HITL, keamanan OAuth 2.0/HMAC/BCP & 3D Digital Twin SSE real-time.',
            'icon'     => 'fa-layer-group',
            'accent'   => 'from-[#0170b9] to-[#002f5e]',
            'ring'     => 'ring-sky-400 border-[#0170b9]',
            'pill_bg'  => 'bg-sky-50 text-[#002f5e] border-sky-200',
            'tags'     => ['4-Layer SSoT', 'AI 16 Tools', '3D Twin SSE'],
        ],
        [
            'no'       => '03',
            'name'     => 'Naufal Andika Heditya',
            'nim'      => '24D507001012',
            'short'    => 'Naufal',
            'pin_x'    => '50.0%',
            'badge'    => 'CEISA & QA',
            'role_key' => 'team_m3_role',
            'role_def' => 'Business Analyst, Bea Cukai CEISA 4.0, AIDC & QA Specialist',
            'job_key'  => 'team_m3_job',
            'job_def'  => 'Kliring CEISA 4.0, X-Ray 6 MeV & E-Seal, validasi barcode ISO 6346/SSCC-18, dokumen SRS & matriks pengujian QA-TC-01..15 (Zero Leakage).',
            'icon'     => 'fa-shield-halved',
            'accent'   => 'from-cyan-500 to-blue-600',
            'ring'     => 'ring-cyan-400 border-cyan-500',
            'pill_bg'  => 'bg-cyan-50 text-cyan-800 border-cyan-200',
            'tags'     => ['CEISA 4.0', 'X-Ray 6 MeV', 'Audit QA'],
        ],
        [
            'no'       => '04',
            'name'     => 'Armansyah Muchtarrom',
            'nim'      => '24D507001010',
            'short'    => 'Armansyah',
            'pin_x'    => '57.0%',
            'badge'    => 'IOT & HARDWARE',
            'role_key' => 'team_m4_role',
            'role_def' => 'Hardware, Gate Automation, VMT Alat Berat & Reefer Specialist',
            'job_key'  => 'team_m4_job',
            'job_def'  => 'Spesifikasi 26 hardware IoT (1.099 unit), Plaza Gate 10 lajur ANPR/RFID/VGM, VMT MHE lapangan, 300 soket Reefer 380V & panel ATS.',
            'icon'     => 'fa-microchip',
            'accent'   => 'from-emerald-500 to-teal-600',
            'ring'     => 'ring-emerald-400 border-emerald-500',
            'pill_bg'  => 'bg-emerald-50 text-emerald-800 border-emerald-200',
            'tags'     => ['Gate 10 Lajur', '26 IoT Spec', 'Reefer 380V'],
        ],
        [
            'no'       => '05',
            'name'     => 'Juan Gamaliel Kudamassa',
            'nim'      => '24D507001015',
            'short'    => 'Juan',
            'pin_x'    => '64.2%',
            'badge'    => 'YARD & API',
            'role_key' => 'team_m5_role',
            'role_def' => 'Yard Planning, Gudang CFS (LCL), Rel KA & API Specialist',
            'job_key'  => 'team_m5_job',
            'job_def'  => 'Masterplan yard 35 Ha (8 Blok CY & rel KA 2519), 50 SOP operasional, Gudang CFS 5 Rampa D1-D5, Empty Depot & integrasi Node-RED API.',
            'icon'     => 'fa-diagram-project',
            'accent'   => 'from-violet-500 to-fuchsia-600',
            'ring'     => 'ring-violet-400 border-violet-500',
            'pill_bg'  => 'bg-violet-50 text-violet-800 border-violet-200',
            'tags'     => ['Yard 35 Ha', 'CFS 5 Rampa', 'Node-RED API'],
        ],
    ];
    ?>
    <section id="team" class="scroll-mt-20 lg:scroll-mt-28 py-14 sm:py-16 bg-gradient-to-b from-white via-slate-50 to-slate-100/90 border-t border-slate-200 relative overflow-hidden">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer (Light Theme) -->
        <div class="cidp-batik-layer" aria-hidden="true"></div>
        <div class="pointer-events-none absolute -top-24 -left-24 w-80 h-80 rounded-full bg-orange-400/10 blur-3xl" aria-hidden="true"></div>
        <div class="pointer-events-none absolute -bottom-24 -right-24 w-96 h-96 rounded-full bg-sky-500/10 blur-3xl" aria-hidden="true"></div>

        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14">

            <!-- Header Section -->
            <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 mb-7">
                <div>
                    <span class="inline-flex items-center gap-2 px-3.5 py-1 rounded-full bg-[#002f5e] text-white text-[10px] font-mono font-bold uppercase tracking-widest shadow-sm mb-3">
                        <span class="w-2 h-2 rounded-full bg-orange-400 animate-pulse"></span>
                        <span data-i18n="team_badge">OUR TEAM • KELOMPOK 3 ITL TRISAKTI • TOPIK 7</span>
                    </span>
                    <h2 class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight text-cdp-navy leading-tight" data-i18n-html="team_title">
                        Di Balik Layar <span class="text-transparent bg-clip-text bg-gradient-to-r from-orange-500 via-amber-500 to-[#0170b9]">CIDP 35 Ha</span>: Konsultan Gen-Z Logistik
                    </h2>
                    <p class="text-xs sm:text-sm text-slate-600 mt-2 max-w-3xl leading-relaxed" data-i18n="team_desc">
                        Lima konsultan muda S1 Logistik ITL Trisakti yang merancang arsitektur, perangkat keras IoT, kepabeanan CEISA 4.0, yard 35 Ha, hingga mesin billing Odoo ERP terintegrasi.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white border border-slate-200 text-[11px] font-bold text-slate-700 shadow-2xs">
                        <i class="fa-solid fa-graduation-cap text-orange-600"></i>
                        <span>ITL Trisakti Jakarta • S1 Logistik</span>
                    </span>
                    <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-900 text-white text-[11px] font-mono font-bold shadow-sm">
                        <i class="fa-solid fa-users text-amber-400"></i>
                        <span>KIRI &rarr; KANAN (01–05)</span>
                    </span>
                </div>
            </div>

            <!-- Gen-Z Editorial Visual Frame + Interactive Photo Pins -->
            <div class="max-w-[1140px] mx-auto rounded-3xl bg-[#041223] p-2 sm:p-3 shadow-2xl border border-slate-200/80 ring-1 ring-slate-900/5">
                <div class="relative rounded-2xl overflow-hidden aspect-[16/9] w-full bg-slate-950">
                    <img
                        src="assets/img/Foto%20bersama.jpeg"
                        alt="Our Team Kelompok 3 CIDP — Dari kiri ke kanan: Afriansyah Ayubi, Zulfikar Jafarudin Fatah, Naufal Andika Heditya, Armansyah Muchtarrom, Juan Gamaliel Kudamassa"
                        loading="lazy"
                        class="w-full h-full object-cover object-center select-none"
                    >

                    <!-- Subtle Editorial Vignette (never covers faces) -->
                    <div class="hidden sm:block pointer-events-none absolute inset-x-0 top-0 h-20 bg-gradient-to-b from-[#041223]/65 via-[#041223]/15 to-transparent"></div>
                    <div class="pointer-events-none absolute inset-x-0 bottom-0 h-24 sm:h-28 bg-gradient-to-t from-[#041223]/90 via-[#041223]/30 to-transparent"></div>

                    <!-- Top Editorial Metadata Strip (Desktop & Tablet only — mobile unobstructed!) -->
                    <div class="hidden sm:flex absolute inset-x-0 top-0 flex-wrap items-center justify-between gap-2 px-5 pt-4 pointer-events-none">
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-950/70 backdrop-blur-md border border-white/15 text-white text-[10px] font-mono tracking-wider shadow-sm">
                            <i class="fa-solid fa-location-dot text-orange-400"></i>
                            <span data-i18n="team_photo_loc">CIKARANG – TANJUNG PRIOK CORRIDOR • KELOMPOK 3</span>
                        </span>
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-gradient-to-r from-orange-500 to-amber-500 text-white text-[10px] font-black tracking-wider shadow-lg">
                            <i class="fa-solid fa-bolt"></i>
                            <span data-i18n="team_photo_tag">GEN-Z TECH CREW • 5 SPECIALISTS</span>
                        </span>
                    </div>

                    <!-- 5 Interactive Bottom-Edge Member Pins Aligned Strictly Left-to-Right -->
                    <div class="hidden md:block absolute inset-x-0 bottom-3 h-9 z-10 pointer-events-none">
                        <?php foreach ($cidpTeamMembers as $idx => $tm): ?>
                        <button
                            type="button"
                            data-team-pin="<?= $idx ?>"
                            onmouseenter="highlightTeamMember(<?= $idx ?>)"
                            onclick="highlightTeamMember(<?= $idx ?>, true)"
                            style="left: <?= $tm['pin_x'] ?>; transform: translateX(-50%);"
                            title="<?= htmlspecialchars($tm['no'] . ' ' . $tm['name']) ?>"
                            class="team-photo-pin pointer-events-auto absolute bottom-0 inline-flex items-center gap-1 px-2 py-1 rounded-full bg-slate-950/85 hover:bg-orange-600 text-white border border-white/30 backdrop-blur-md shadow-xl transition-all duration-200 cursor-pointer whitespace-nowrap"
                        >
                            <span class="w-4 h-4 rounded-full bg-gradient-to-r <?= $tm['accent'] ?> text-[9px] font-black flex items-center justify-center text-white shrink-0"><?= $tm['no'] ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Helper Caption & Quick Switcher Bar Inside Showcase Frame -->
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 px-3 sm:px-4 pt-2.5 pb-1 text-[11px] text-slate-300">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="inline-flex items-center gap-1.5 mr-1 text-slate-400">
                            <i class="fa-solid fa-hand-pointer text-orange-400"></i>
                            <span data-i18n="team_order_hint">Urutan Kiri &rarr; Kanan:</span>
                        </span>
                        <?php foreach ($cidpTeamMembers as $idx => $tm): ?>
                        <button
                            type="button"
                            data-team-chip="<?= $idx ?>"
                            onmouseenter="highlightTeamMember(<?= $idx ?>)"
                            onclick="highlightTeamMember(<?= $idx ?>, true)"
                            class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-white/10 hover:bg-orange-600 text-slate-100 text-[10.5px] font-bold transition cursor-pointer"
                        >
                            <span class="text-amber-300 font-mono"><?= $tm['no'] ?></span>
                            <span><?= htmlspecialchars($tm['short']) ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <div id="activeTeamSpotlightLabel" class="font-mono text-[10.5px] font-bold text-amber-300 truncate">
                        01 Afriansyah &bull; 02 Zulfikar &bull; 03 Naufal &bull; 04 Armansyah &bull; 05 Juan
                    </div>
                </div>
            </div>

            <!-- 5-Column Bento Member Cards Strictly Aligned Left-to-Right -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3.5 mt-5" id="ourTeamCardsGrid">
                <?php foreach ($cidpTeamMembers as $idx => $tm): ?>
                <article
                    data-team-card="<?= $idx ?>"
                    data-active-ring="<?= htmlspecialchars($tm['ring']) ?>"
                    onmouseenter="highlightTeamMember(<?= $idx ?>)"
                    onclick="highlightTeamMember(<?= $idx ?>)"
                    class="team-member-card relative rounded-2xl bg-white border border-slate-200 hover:shadow-xl hover:-translate-y-1 transition-all duration-200 overflow-hidden flex flex-col justify-between cursor-pointer group shadow-2xs"
                >
                    <!-- Top Gen-Z Gradient Strip -->
                    <div class="h-1.5 w-full bg-gradient-to-r <?= $tm['accent'] ?>"></div>

                    <div class="p-4 flex-1 flex flex-col">
                        <!-- Top Index + Badge Row -->
                        <div class="flex items-center justify-between gap-1.5 mb-2.5">
                            <div class="flex items-center gap-1.5">
                                <span class="w-6 h-6 rounded-lg bg-gradient-to-br <?= $tm['accent'] ?> text-white text-[10px] font-mono font-black flex items-center justify-center shadow-xs">
                                    <?= $tm['no'] ?>
                                </span>
                                <span class="text-[10px] font-mono font-bold text-slate-500"><?= htmlspecialchars($tm['nim']) ?></span>
                            </div>
                            <span class="px-2 py-0.5 rounded-full border text-[9px] font-black tracking-wider uppercase <?= $tm['pill_bg'] ?>">
                                <?= htmlspecialchars($tm['badge']) ?>
                            </span>
                        </div>

                        <!-- Name & Functional Title -->
                        <h3 class="text-sm font-black text-cdp-navy leading-snug group-hover:text-orange-600 transition-colors">
                            <?= htmlspecialchars($tm['name']) ?>
                        </h3>
                        <div class="mt-1 flex items-start gap-1.5 text-[11px] font-bold text-orange-600 leading-snug">
                            <i class="fa-solid <?= $tm['icon'] ?> mt-0.5 text-[10px] shrink-0"></i>
                            <span data-i18n="<?= htmlspecialchars($tm['role_key']) ?>"><?= htmlspecialchars($tm['role_def']) ?></span>
                        </div>

                        <!-- Job Desk Description -->
                        <p class="mt-2.5 pt-2.5 border-t border-slate-100 text-[11px] text-slate-600 leading-relaxed flex-1" data-i18n="<?= htmlspecialchars($tm['job_key']) ?>">
                            <?= htmlspecialchars($tm['job_def']) ?>
                        </p>

                        <!-- Tech / Scope Chips -->
                        <div class="mt-3 pt-2.5 border-t border-slate-100 flex flex-wrap gap-1">
                            <?php foreach ($tm['tags'] as $tg): ?>
                            <span class="px-2 py-0.5 rounded-md bg-slate-100 group-hover:bg-slate-900 group-hover:text-white text-slate-700 text-[9.5px] font-mono font-semibold transition-colors">
                                <?= htmlspecialchars($tg) ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>

        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 9. ABOUT / CALL TO ACTION (Vibrant Orange & Blue Corporate Banner)  -->
    <!-- =================================================================== -->
    <section id="about" class="py-12 sm:py-14 bg-gradient-to-r from-orange-600 via-orange-500 to-[#0170b9] text-white relative overflow-hidden shadow-inner">
        <!-- Unified Phase-Synchronized Batik Kawung Maritim Layer (Dark Theme) -->
        <div class="cidp-batik-layer-dark" aria-hidden="true"></div>
        
        <div class="relative z-10 w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 text-center">
            <span class="inline-flex items-center gap-2 bg-white/20 text-white text-[10px] font-bold uppercase tracking-widest px-3.5 py-1 rounded-full mb-4 backdrop-blur-sm">
                <i class="fa-solid fa-crown text-amber-300"></i> <span data-i18n="cta_badge">Solusi Dry Port Terdepan di Indonesia</span>
            </span>
            <h2 class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight max-w-3xl mx-auto leading-tight drop-shadow-sm" data-i18n="cta_title">
                Siap Meningkatkan Efisiensi Rantai Pasok Anda Bersama Conclusion DPMS?
            </h2>
            <p class="text-orange-50 text-xs sm:text-sm mt-2.5 max-w-2xl mx-auto leading-relaxed font-normal" data-i18n="cta_desc">
                Akses konsol kendali operasional, pantau pergerakan kontainer real-time, atau jalankan simulasi 3D Digital Twin sekarang.
            </p>

            <div class="mt-6 flex flex-wrap items-center justify-center gap-3.5">
                <button type="button" onclick="openLoginModal()" class="inline-flex items-center gap-2.5 px-7 py-3 rounded-full bg-white hover:bg-slate-50 text-cdp-navy font-bold text-xs uppercase tracking-wider shadow-xl transition-all duration-200 transform hover:scale-105">
                    <i class="fa-solid fa-right-to-bracket text-orange-600"></i>
                    <span data-i18n="cta_btn1">Masuk ke Konsol DPMS</span>
                </button>
                <a href="dashboard.php?page=twin" class="inline-flex items-center gap-2 px-7 py-3 rounded-full bg-white/20 hover:bg-white/30 text-white font-bold text-xs uppercase tracking-wider backdrop-blur-md border border-white/30 transition-all">
                    <i class="fa-solid fa-vr-cardboard"></i>
                    <span data-i18n="cta_btn2">Buka Simulasi 3D Real-Time</span>
                </a>
            </div>
        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 10. FOOTER (Petronas Multilevel Corporate Footer)                  -->
    <!-- =================================================================== -->
    <footer class="bg-[#002244] text-slate-300 text-xs border-t border-blue-900/40 relative z-20">
        <div class="w-full max-w-[1840px] mx-auto px-4 sm:px-6 lg:px-8 xl:px-10 2xl:px-14 xl:pr-24 py-12 sm:py-14">
            
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-12 gap-10 mb-10">
                
                <!-- Col 1: Corporate Profile & Certifications (lg:col-span-4) -->
                <div class="lg:col-span-4 space-y-4">
                    <div class="flex items-center gap-3">
                        <img src="assets/img/logo.png" alt="Conclusion Logo" width="44" height="44" style="height:44px;width:44px;" class="h-11 w-11 object-contain shrink-0 bg-white/10 rounded-xl p-1.5 border border-white/10">
                        <div>
                            <span class="font-black text-lg tracking-tight uppercase text-white block leading-tight">CONCLUSION</span>
                            <div class="text-[10px] text-orange-400 font-bold uppercase tracking-wider" data-i18n-html="foot_platform">Intermodal Dry Port &bull; DPMS Platform</div>
                        </div>
                    </div>
                    <p class="text-xs text-slate-300 leading-relaxed max-w-sm" data-i18n="foot_desc">
                        Konsorsium infrastruktur pelabuhan darat 35 Hektare berstandar kelas dunia yang menghubungkan multimoda kereta api logistik, terminal peti kemas digital, serta ekosistem kepabeanan CEISA 4.0 secara berkesinambungan.
                    </p>
                    
                    <!-- Certification badges -->
                    <div class="pt-2">
                        <div class="text-[10px] uppercase font-bold tracking-wider text-slate-400 mb-2" data-i18n="foot_col1_title">Standar & Kepatuhan Terakreditasi</div>
                        <div class="flex flex-wrap gap-2">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/5 border border-white/10 text-[10px] text-slate-200 font-mono">
                                <i class="fa-solid fa-shield-halved text-orange-400"></i> ISPS Code
                            </span>
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/5 border border-white/10 text-[10px] text-slate-200 font-mono">
                                <i class="fa-solid fa-network-wired text-blue-400"></i> CEISA 4.0 B2B
                            </span>
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/5 border border-white/10 text-[10px] text-slate-200 font-mono">
                                <i class="fa-solid fa-certificate text-emerald-400"></i> ISO 9001 &bull; 27001
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Col 2: Solusi Fungsional DPMS (lg:col-span-3) -->
                <div class="lg:col-span-3">
                    <h5 class="text-white font-bold uppercase tracking-wider text-xs mb-4 flex items-center gap-2">
                        <span class="w-1.5 h-3 bg-orange-500 rounded-full inline-block"></span>
                        <span data-i18n="foot_col2_title">Solusi Sistem DPMS</span>
                    </h5>
                    <ul class="space-y-2.5 text-xs text-slate-300">
                        <li><a href="#pillars" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_yms">Yard Management System (YMS)</span></a></li>
                        <li><a href="#pillars" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_tms">Transport & Shunting KA (TMS)</span></a></li>
                        <li><a href="#pillars" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_wms">CFS Warehouse & Konsolidasi (WMS)</span></a></li>
                        <li><a href="#highlights" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_reefer">Terminal Rantai Pendingin (Reefer Hub)</span></a></li>
                        <li><a href="dashboard.php?page=twin" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_3d">3D Digital Twin Engine Simulator</span></a></li>
                        <li><a href="#network" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_sol_gate">Gerbang Otomatis RFID & ANPR</span></a></li>
                    </ul>
                </div>

                <!-- Col 3: Regulasi & Tata Kelola (lg:col-span-2) -->
                <div class="lg:col-span-2">
                    <h5 class="text-white font-bold uppercase tracking-wider text-xs mb-4 flex items-center gap-2">
                        <span class="w-1.5 h-3 bg-blue-500 rounded-full inline-block"></span>
                        <span data-i18n="foot_col3_title">Tata Kelola & HSSE</span>
                    </h5>
                    <ul class="space-y-2.5 text-xs text-slate-300">
                        <li><a href="#documents" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_gov_sop">SOP Gate & CEISA 4.0</span></a></li>
                        <li><a href="#documents" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_gov_k3">Kebijakan K3 & HSSE Terminal</span></a></li>
                        <li><a href="#documents" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_gov_green">Inisiatif Dekarbonisasi Green Port</span></a></li>
                        <li><a href="#documents" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_gov_driver">Pedoman Pengemudi Truk Logistik</span></a></li>
                        <li><a href="#documents" class="hover:text-orange-400 transition-colors flex items-center gap-2"><i class="fa-solid fa-chevron-right text-[9px] text-slate-500"></i> <span data-i18n="foot_gov_wbs">Whistleblowing System (WBS)</span></a></li>
                    </ul>
                </div>

                <!-- Col 4: Pusat Operasi & Komando (lg:col-span-3) -->
                <div class="lg:col-span-3 pr-4">
                    <h5 class="text-white font-bold uppercase tracking-wider text-xs mb-4 flex items-center gap-2">
                        <span class="w-1.5 h-3 bg-emerald-500 rounded-full inline-block"></span>
                        <span data-i18n="foot_col4_title">Pusat Operasi & Komando</span>
                    </h5>
                    <div class="space-y-3 text-xs text-slate-300">
                        <div class="flex items-start gap-2.5">
                            <i class="fa-solid fa-location-dot text-orange-400 mt-0.5 text-xs shrink-0"></i>
                            <div>
                                <span class="text-slate-400 text-[11px] block" data-i18n="foot_hq_label">Terminal & Kantor Pusat:</span>
                                <span class="text-white font-medium" data-i18n-html="foot_hq_address">Kawasan Intermodal Pasoso, Km 32 Koridor Cikarang &ndash; Tanjung Priok</span>
                            </div>
                        </div>
                        <div class="flex items-start gap-2.5">
                            <i class="fa-solid fa-phone text-orange-400 mt-0.5 text-xs shrink-0"></i>
                            <div>
                                <span class="text-slate-400 text-[11px] block" data-i18n="foot_tel_label">Layanan Informasi Korporat:</span>
                                <span class="text-white font-medium">(021) 893-7890 (Hunting)</span>
                            </div>
                        </div>
                        <div class="flex items-start gap-2.5">
                            <i class="fa-solid fa-tower-broadcast text-blue-400 mt-0.5 text-xs shrink-0"></i>
                            <div>
                                <span class="text-slate-400 text-[11px] block" data-i18n="foot_noc_label">Pusat Kendali Operasi NOC:</span>
                                <span class="text-white font-medium">noc-support@conclusion-dryport.com</span>
                            </div>
                        </div>
                        
                        <!-- Prestigious Operational Status Card -->
                        <div class="mt-4 p-3.5 rounded-xl bg-white/[0.04] border border-white/10">
                            <div class="flex items-center gap-2.5 mb-1.5">
                                <span class="relative flex h-2 w-2">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                                </span>
                                <span class="text-[11px] font-bold text-white tracking-wide uppercase" data-i18n="foot_status_title">Kesiapan Operasional Penuh</span>
                            </div>
                            <p class="text-[10px] text-slate-400 leading-relaxed" data-i18n="foot_status_desc">
                                Seluruh subsistem gerbang RFID, reach stacker, rel, dan telemetri IoT beroperasi berkesinambungan dengan siklus multi-shift non-stop.
                            </p>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Petronas Governance & Policy Row -->
            <div class="pt-8 border-t border-white/10 flex flex-wrap items-center justify-between gap-4 text-xs text-slate-400">
                <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-[11px]">
                    <a href="#documents" class="hover:text-white transition-colors" data-i18n="foot_pol1">Syarat &amp; Ketentuan Layanan</a>
                    <span class="text-white/20">&bull;</span>
                    <a href="#documents" class="hover:text-white transition-colors" data-i18n="foot_pol2">Kebijakan Privasi &amp; Data</a>
                    <span class="text-white/20">&bull;</span>
                    <a href="#documents" class="hover:text-white transition-colors" data-i18n="foot_pol3">Whistleblowing System (WBS)</a>
                    <span class="text-white/20">&bull;</span>
                    <a href="#documents" class="hover:text-white transition-colors" data-i18n="foot_pol4">Kebijakan HSSE &amp; K3L</a>
                    <span class="text-white/20">&bull;</span>
                    <a href="#network" class="hover:text-white transition-colors" data-i18n="foot_pol5">Peta Ekosistem Antarmoda</a>
                </div>
                <div class="text-[11px] text-slate-400 font-mono" data-i18n-html="foot_security_std">
                    Sistem Manajemen Keamanan Informasi &bull; ISO/IEC 27001
                </div>
            </div>

            <!-- Footer Bottom: Copyright & Social Media Links -->
            <div class="mt-6 pt-6 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-4">
                <div class="text-[11px] text-slate-400 text-center sm:text-left" data-i18n-html="foot_copy">
                    Hak Cipta &copy; <?= date('Y') ?> PT Conclusion Intermodal Dry Port Tbk. Seluruh hak cipta dilindungi undang-undang.
                </div>

                <div class="flex items-center gap-2.5 text-xs text-slate-400">
                    <a href="https://linkedin.com" target="_blank" class="w-8 h-8 rounded-full bg-white/5 hover:bg-orange-600 hover:text-white border border-white/10 flex items-center justify-center transition-all" title="LinkedIn"><i class="fa-brands fa-linkedin text-xs"></i></a>
                    <a href="https://youtube.com" target="_blank" class="w-8 h-8 rounded-full bg-white/5 hover:bg-orange-600 hover:text-white border border-white/10 flex items-center justify-center transition-all" title="YouTube"><i class="fa-brands fa-youtube text-xs"></i></a>
                    <a href="https://instagram.com" target="_blank" class="w-8 h-8 rounded-full bg-white/5 hover:bg-orange-600 hover:text-white border border-white/10 flex items-center justify-center transition-all" title="Instagram"><i class="fa-brands fa-instagram text-xs"></i></a>
                    <a href="https://twitter.com" target="_blank" class="w-8 h-8 rounded-full bg-white/5 hover:bg-orange-600 hover:text-white border border-white/10 flex items-center justify-center transition-all" title="Twitter / X"><i class="fa-brands fa-x-twitter text-xs"></i></a>
                </div>
            </div>

        </div>
    </footer>

    <!-- =================================================================== -->
    <!-- 11. SEARCH OVERLAY MODAL (Petronas-style Fullscreen Search)         -->
    <!-- =================================================================== -->
    <div id="searchOverlayModal" class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-md hidden flex items-start justify-center pt-20 px-4 transition-all">
        <div class="w-full max-w-3xl bg-white border border-slate-200 rounded-3xl p-6 sm:p-8 shadow-2xl relative text-slate-800">
            
            <button onclick="toggleSearchModal(false)" class="absolute top-6 right-6 w-9 h-9 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-600 flex items-center justify-center transition-colors">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>

            <h3 class="text-xl font-bold mb-4 flex items-center gap-2 text-slate-900">
                <i class="fa-solid fa-magnifying-glass text-orange-600"></i>
                <span data-i18n="search_modal_title">Pencarian Cepat CIDP DPMS</span>
            </h3>

            <div class="relative mb-6">
                <input type="text" id="quickSearchInput" oninput="handleQuickSearch(this.value)" data-i18n-placeholder="search_placeholder" placeholder="Ketik kata kunci: YMS, Reefer, CEISA, SOP, Shunting, atau Tarif..." class="w-full px-5 py-3.5 pl-12 rounded-2xl bg-slate-50 border border-slate-300 text-slate-900 placeholder-slate-400 focus:outline-none focus:border-orange-500 font-medium text-sm">
                <i class="fa-solid fa-magnifying-glass absolute left-4 top-1/2 -translate-y-1/2 text-slate-400"></i>
            </div>

            <div class="flex flex-wrap items-center gap-2 mb-6 text-xs">
                <span class="text-slate-500" data-i18n="search_popular_label">Paling Sering Dicari:</span>
                <button onclick="fillSearchKeyword('YMS')" data-i18n="search_tag_yms" class="px-2.5 py-1 rounded-lg bg-orange-50 hover:bg-orange-100 text-orange-700 border border-orange-200 transition-colors">YMS Stacking</button>
                <button onclick="fillSearchKeyword('Reefer')" data-i18n="search_tag_reefer" class="px-2.5 py-1 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 transition-colors">Reefer Plug</button>
                <button onclick="fillSearchKeyword('CEISA')" data-i18n="search_tag_ceisa" class="px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-700 border border-amber-200 transition-colors">CEISA 4.0</button>
                <button onclick="fillSearchKeyword('Rail')" data-i18n="search_tag_rail" class="px-2.5 py-1 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 border border-purple-200 transition-colors">Kereta Pasoso</button>
                <button onclick="fillSearchKeyword('SOP')" data-i18n="search_tag_sop" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 transition-colors">Unduh SOP</button>
            </div>

            <div id="searchResultsBox" class="space-y-2 max-h-60 overflow-y-auto pr-2">
                <div class="text-xs text-slate-400 italic p-3 text-center" data-i18n="search_empty_hint">
                    Masukkan kata kunci di atas untuk mencari data fasilitas, modul, atau dokumen.
                </div>
            </div>

        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 12. MODAL MASUK SISTEM DPMS (Satu-satunya Pintu Masuk Terpadu)      -->
    <!-- =================================================================== -->
    <div id="loginModal" class="fixed inset-0 z-[60] bg-slate-900/50 backdrop-blur-sm <?= $showLoginModal ? '' : 'hidden' ?> flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl border border-slate-200 w-full max-w-xs text-slate-800 relative animate-fadeIn">
            <button type="button" onclick="closeLoginModal()" class="absolute top-3 right-3 w-7 h-7 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-100 flex items-center justify-center transition-colors" aria-label="Tutup">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>

            <div class="px-6 pt-6 pb-2 text-center">
                <img src="assets/img/logo.png" alt="Conclusion Logo" width="40" height="40" style="width:40px;height:40px;" class="w-10 h-10 object-contain mx-auto mb-2">
                <h3 class="font-bold text-sm text-slate-900" data-i18n="login_modal_title">Masuk Portal DPMS</h3>
            </div>

            <div class="px-6 pb-6 pt-2">
                <?php if (!empty($error_message)): ?>
                    <div class="mb-3 p-2.5 rounded-lg bg-red-50 border border-red-200 text-[11px] text-red-700 flex items-start gap-2">
                        <i class="fa-solid fa-circle-exclamation text-red-500 mt-0.5 shrink-0"></i>
                        <span class="font-medium leading-snug"><?= htmlspecialchars($error_message); ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" action="landing.php" id="formLoginModal" class="space-y-3">
                    <input type="email" id="modalEmail" name="email" value="admin@cidp.ac.id" required
                           placeholder="Email" autocomplete="username"
                           class="w-full px-3 py-2 rounded-lg border border-slate-300 text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-orange-500/60 focus:border-orange-500 transition-all">

                    <div class="relative">
                        <input type="password" id="modalPassword" name="password" value="admin123" required
                               data-i18n-placeholder="login_pass_placeholder" placeholder="Kata Sandi" autocomplete="current-password"
                               class="w-full pl-3 pr-9 py-2 rounded-lg border border-slate-300 text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-orange-500/60 focus:border-orange-500 transition-all">
                        <button type="button" onclick="togglePasswordVisibility()" class="absolute inset-y-0 right-0 pr-3 flex items-center text-slate-400 hover:text-slate-600 text-xs focus:outline-none" aria-label="Tampilkan sandi">
                            <i class="fa-regular fa-eye" id="iconEye"></i>
                        </button>
                    </div>

                    <button type="submit" name="btn_login"
                            class="w-full py-2.5 rounded-lg bg-orange-600 hover:bg-orange-700 text-white font-bold text-xs transition-colors">
                        <span data-i18n="login_submit">Masuk</span>
                    </button>
                </form>

                <p class="mt-3 text-center text-[10px] text-slate-400">Mode demo &middot; terisi otomatis <span class="font-mono">admin@cidp.ac.id</span></p>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- JAVASCRIPT CONTROLLERS                                             -->
    <!-- =================================================================== -->
    <script>
        // 1. MOBILE MENU TOGGLE
        function toggleMobileMenu() {
            const menu = document.getElementById('mobileMenu');
            const icon = document.getElementById('burgerIcon');
            if (menu.classList.contains('hidden')) {
                menu.classList.remove('hidden');
                icon.classList.remove('fa-bars');
                icon.classList.add('fa-xmark');
            } else {
                menu.classList.add('hidden');
                icon.classList.remove('fa-xmark');
                icon.classList.add('fa-bars');
            }
        }

        // 2. HERO CAROUSEL ENGINE WITH AUTOPLAY PROGRESS BARS
        let currentSlide = 0;
        const totalSlides = 5;
        const slideDuration = 6000;
        let progressStart = Date.now();
        let animationFrameId = null;

        const slides = document.querySelectorAll('.hero-slide');
        const tabItems = document.querySelectorAll('.hero-tab');
        const progressBars = [
            document.getElementById('progressBar0'),
            document.getElementById('progressBar1'),
            document.getElementById('progressBar2'),
            document.getElementById('progressBar3'),
            document.getElementById('progressBar4')
        ];

        function switchHeroSlide(targetIndex) {
            currentSlide = targetIndex;
            progressStart = Date.now();

            slides.forEach((slide, idx) => {
                if (idx === targetIndex) {
                    slide.classList.add('active');
                } else {
                    slide.classList.remove('active');
                }
            });

            tabItems.forEach((tab, idx) => {
                if (idx === targetIndex) {
                    tab.classList.add('active');
                } else {
                    tab.classList.remove('active');
                }
            });

            progressBars.forEach((bar, idx) => {
                if (bar) {
                    if (idx < targetIndex) bar.style.width = '100%';
                    else if (idx > targetIndex) bar.style.width = '0%';
                }
            });
        }

        function runCarouselLoop() {
            const now = Date.now();
            const elapsed = now - progressStart;
            const percentage = Math.min((elapsed / slideDuration) * 100, 100);

            if (progressBars[currentSlide]) {
                progressBars[currentSlide].style.width = percentage + '%';
            }

            if (elapsed >= slideDuration) {
                const nextSlide = (currentSlide + 1) % totalSlides;
                switchHeroSlide(nextSlide);
            }

            animationFrameId = requestAnimationFrame(runCarouselLoop);
        }

        switchHeroSlide(0);
        runCarouselLoop();

        // 3. HIGHLIGHTS ACCORDION IMAGE SWAP ENGINE
        function selectHighlight(index, imagePath, badgeText, captionText, specs = []) {
            const imgDisplay = document.getElementById('highlightImageDisplay');
            const cards = document.querySelectorAll('.accordion-item-box');

            const fac = (typeof cidpFacilities !== 'undefined' && cidpFacilities[index]) ? cidpFacilities[index] : null;
            const bgImg = imagePath || (fac ? fac.image : '');

            if (imgDisplay && bgImg) {
                imgDisplay.style.opacity = '0.3';
                setTimeout(() => {
                    imgDisplay.style.backgroundImage = `url('${bgImg}')`;
                    if (typeof updateHighlightDisplay === 'function') {
                        updateHighlightDisplay(index);
                    } else {
                        const badge = document.getElementById('highlightBadge');
                        const caption = document.getElementById('highlightCaption');
                        const specsEl = document.getElementById('highlightSpecs');
                        if (badge && badgeText) badge.innerText = badgeText;
                        if (caption && captionText) caption.innerText = captionText;
                        if (specsEl && specs && specs.length) {
                            specsEl.innerHTML = specs.map(s => `<span class="bg-white/15 px-2.5 py-0.5 rounded backdrop-blur-xs font-mono">${s}</span>`).join('');
                        }
                    }
                    imgDisplay.style.opacity = '1';
                }, 150);
            }

            cards.forEach((card, idx) => {
                const desc = card.querySelector('.accordion-desc');
                const chevron = card.querySelector('.fa-chevron-right');
                const numBox = card.querySelector('.w-8.h-8');

                if (idx === index) {
                    card.classList.remove('bg-slate-50', 'border-slate-200');
                    card.classList.add('bg-orange-50/50', 'border-orange-500');
                    if (desc) desc.classList.remove('hidden');
                    if (chevron) {
                        chevron.classList.remove('text-slate-400');
                        chevron.classList.add('text-orange-600');
                    }
                    if (numBox) {
                        numBox.classList.remove('bg-slate-200', 'text-slate-700');
                        numBox.classList.add('bg-orange-600', 'text-white', 'shadow-xs');
                    }
                } else {
                    card.classList.add('bg-slate-50', 'border-slate-200');
                    card.classList.remove('bg-orange-50/50', 'border-orange-500');
                    if (desc) desc.classList.add('hidden');
                    if (chevron) {
                        chevron.classList.add('text-slate-400');
                        chevron.classList.remove('text-orange-600');
                    }
                    if (numBox) {
                        numBox.classList.add('bg-slate-200', 'text-slate-700');
                        numBox.classList.remove('bg-orange-600', 'text-white', 'shadow-xs');
                    }
                }
            });
        }

        // 4. OUR NETWORK COLLAPSIBLE SECTION TOGGLE
        let networkOpen = true;
        function toggleNetworkSection() {
            const content = document.getElementById('networkContent');
            const caret = document.getElementById('networkToggleCaret');
            networkOpen = !networkOpen;

            if (networkOpen) {
                content.style.maxHeight = Math.max(content.scrollHeight + 120, 4800) + 'px';
                content.style.opacity = '1';
                caret.style.transform = 'rotate(0deg)';
            } else {
                content.style.maxHeight = '0px';
                content.style.opacity = '0';
                caret.style.transform = 'rotate(-90deg)';
            }
        }

        function filterClientLogos(cat, btn) {
            const cards = document.querySelectorAll('#ourClientLogoGrid .client-logo-card');
            cards.forEach(card => {
                const c = card.getAttribute('data-client-cat');
                if (cat === 'all' || c === cat) {
                    card.classList.remove('hidden');
                } else {
                    card.classList.add('hidden');
                }
            });
            document.querySelectorAll('#clientFilterTabs .client-tab-btn').forEach(b => {
                b.className = 'client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-white border border-slate-200 text-slate-600 hover:border-orange-400 hover:text-orange-600 transition cursor-pointer';
            });
            if (btn) {
                btn.className = 'client-tab-btn px-3 py-1.5 rounded-full text-[11px] font-bold bg-[#002f5e] text-white shadow-2xs transition cursor-pointer';
            }
        }

        // 5. SEARCH MODAL INTERACTION
        function toggleSearchModal(show) {
            const modal = document.getElementById('searchOverlayModal');
            const input = document.getElementById('quickSearchInput');
            if (show) {
                modal.classList.remove('hidden');
                setTimeout(() => input.focus(), 100);
            } else {
                modal.classList.add('hidden');
            }
        }

        window.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                toggleSearchModal(false);
                closeLoginModal();
            }
        });

        const searchDatabase = [
            {
                title: { id: 'Yard Management System (YMS)', en: 'Yard Management System (YMS)' },
                desc: { id: 'Penataan kontainer blok A-E, 4-tier stacking, dan alat berat Kalmar RS-01..03', en: 'Container stacking blocks A-E, 4-tier limits, and Kalmar reach stackers RS-01..03' },
                action: 'openLoginModal()'
            },
            {
                title: { id: 'Rail Siding Pasoso (TMS)', en: 'Pasoso Rail Siding (TMS)' },
                desc: { id: 'Konektivitas rangkaian 60 TEU kereta api logistik langsung ke Tanjung Priok', en: '60-TEU dedicated freight train connectivity direct to Tanjung Priok seaport' },
                action: 'openLoginModal()'
            },
            {
                title: { id: 'CFS Warehouse (WMS)', en: 'CFS Warehouse (WMS)' },
                desc: { id: 'Gudang konsolidasi LCL/FCL, auto-dock leveller, dan pelacakan barcode palet GS1', en: 'LCL/FCL consolidation warehouse, dock levellers, and GS1 barcode pallet tracking' },
                action: 'openLoginModal()'
            },
            {
                title: { id: 'Reefer Cold Chain Terminal', en: 'Reefer Cold Chain Terminal' },
                desc: { id: '300 soket plug points telemetri IoT real-time presisi untuk kargo dingin bernilai tinggi', en: '300 precision real-time IoT telemetry plug points for high-value cold chain cargo' },
                link: '#highlights'
            },
            {
                title: { id: 'Integrasi Host-to-Host CEISA 4.0', en: 'Host-to-Host CEISA 4.0 Integration' },
                desc: { id: 'Otomasi validasi SPPB, PEB, PIB, dan gate in clearance Bea Cukai', en: 'Automated SPPB, PEB, PIB validation and Customs clearance at gate' },
                link: '#documents'
            },
            {
                title: { id: 'SOP Gate & Panduan Pengemudi', en: 'Gate SOP & Truck Driver Guidelines' },
                desc: { id: 'Dokumen panduan kartu RFID UHF dan standar keselamatan operasional', en: 'Official guide for UHF RFID cards and terminal operational safety standards' },
                link: 'docs/CIDP_DPMS_Comprehensive_Tutorial_Guide.docx'
            },
            {
                title: { id: '3D Digital Twin Simulation', en: '3D Digital Twin Simulation' },
                desc: { id: 'Simulasi spasial visualisasi interaktif denah terminal Three.js 1:1 ISO scale', en: 'Interactive Three.js 1:1 ISO scale spatial terminal layout twin simulator' },
                link: 'dashboard.php?page=twin'
            },
            {
                title: { id: 'Our Team Kelompok 3 CIDP (Afriansyah, Zulfikar, Naufal, Armansyah, Juan)', en: 'Our Team Group 3 CIDP (Afriansyah, Zulfikar, Naufal, Armansyah, Juan)' },
                desc: { id: 'Profil lengkap 5 konsultan S1 Logistik ITL Trisakti & pembagian job desk teknis sistem CIDP', en: 'Full profile of the 5 ITL Trisakti Logistics consultants & technical job descriptions' },
                link: '#team',
                action: "toggleSearchModal(false); document.getElementById('team').scrollIntoView({behavior:'smooth'});"
            }
        ];

        function fillSearchKeyword(word) {
            const input = document.getElementById('quickSearchInput');
            input.value = word;
            handleQuickSearch(word);
        }

        function handleQuickSearch(query) {
            const resultsBox = document.getElementById('searchResultsBox');
            const q = query.trim().toLowerCase();
            const lang = (typeof currentLanguage !== 'undefined' ? currentLanguage : 'id');
            const trans = (typeof cidpTranslations !== 'undefined' && cidpTranslations[lang]) ? cidpTranslations[lang] : null;

            if (!q) {
                const emptyHint = (trans && trans.search_empty_hint) ? trans.search_empty_hint : 'Masukkan kata kunci di atas untuk mencari data fasilitas, modul, atau dokumen.';
                resultsBox.innerHTML = `
                    <div class="text-xs text-slate-400 italic p-3 text-center" data-i18n="search_empty_hint">
                        ${emptyHint}
                    </div>
                `;
                return;
            }

            const matched = searchDatabase.filter(item => {
                const tID = item.title.id.toLowerCase();
                const tEN = item.title.en.toLowerCase();
                const dID = item.desc.id.toLowerCase();
                const dEN = item.desc.en.toLowerCase();
                return tID.includes(q) || tEN.includes(q) || dID.includes(q) || dEN.includes(q);
            });

            if (matched.length === 0) {
                const notFoundPrefix = (trans && trans.search_not_found) ? trans.search_not_found : 'Tidak ditemukan hasil yang cocok dengan';
                const notFoundHint = lang === 'en' ? 'Try other keywords like YMS, Reefer, or Rail.' : 'Coba kata kunci lain seperti YMS, Reefer, atau Kereta.';
                resultsBox.innerHTML = `
                    <div class="text-xs text-slate-500 p-4 text-center">
                        ${notFoundPrefix} "<strong>${query}</strong>". ${notFoundHint}
                    </div>
                `;
            } else {
                resultsBox.innerHTML = matched.map(item => {
                    const itemTitle = item.title[lang] || item.title.id;
                    const itemDesc = item.desc[lang] || item.desc.id;
                    return `
                    <div onclick="${item.action || "window.location.href='" + item.link + "'"}" class="block p-3 rounded-xl bg-slate-50 hover:bg-orange-50 border border-slate-200 hover:border-orange-400 transition-colors cursor-pointer">
                        <div class="font-bold text-slate-900 text-xs flex items-center justify-between">
                            <span>${itemTitle}</span>
                            <i class="fa-solid fa-arrow-right text-[10px] text-orange-600"></i>
                        </div>
                        <div class="text-[11px] text-slate-500 mt-1">${itemDesc}</div>
                    </div>
                    `;
                }).join('');
            }
        }

        // 6. LOGIN MODAL LOGIC
        // Bersihkan parameter query ?login= jika ada, agar saat di-refresh tidak memicu modal
        if (window.history && window.history.replaceState) {
            try {
                const currentUrl = new URL(window.location.href);
                if (currentUrl.searchParams.has('login')) {
                    currentUrl.searchParams.delete('login');
                    const newQuery = currentUrl.searchParams.toString();
                    const newUrl = currentUrl.pathname + (newQuery ? '?' + newQuery : '') + currentUrl.hash;
                    window.history.replaceState({}, document.title, newUrl);
                }
            } catch (err) {}
        }

        function openLoginModal() {
            document.getElementById('loginModal').classList.remove('hidden');
        }

        function closeLoginModal() {
            document.getElementById('loginModal').classList.add('hidden');
        }

        function togglePasswordVisibility() {
            const passInput = document.getElementById('modalPassword');
            const eyeIcon = document.getElementById('iconEye');
            if (passInput.type === 'password') {
                passInput.type = 'text';
                eyeIcon.classList.remove('fa-eye');
                eyeIcon.classList.add('fa-eye-slash');
            } else {
                passInput.type = 'password';
                eyeIcon.classList.remove('fa-eye-slash');
                eyeIcon.classList.add('fa-eye');
            }
        }

        function setDemoCredentials(email, password) {
            document.getElementById('modalEmail').value = email;
            document.getElementById('modalPassword').value = password;
        }

        function quickDirectLogin() {
            document.getElementById('modalEmail').value = 'admin@cidp.ac.id';
            document.getElementById('modalPassword').value = 'admin123';
            const form = document.getElementById('formLoginModal');
            if (form) {
                const hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.name = 'btn_login';
                hiddenInput.value = '1';
                form.appendChild(hiddenInput);
                form.submit();
            }
        }

        // 7. OUR TEAM INTERACTIVE SPOTLIGHT
        const cidpTeamSummary = [
            '01 Afriansyah Ayubi — Billing, Tariff Engine & Odoo 17 ERP',
            '02 Zulfikar Jafarudin Fatah — Lead System Architect & AI / 3D Twin',
            '03 Naufal Andika Heditya — Business Analyst, CEISA 4.0, AIDC & QA',
            '04 Armansyah Muchtarrom — Hardware IoT, Smart Gate 10 Lajur & Reefer 380V',
            '05 Juan Gamaliel Kudamassa — Yard 35 Ha, CFS LCL, Rail KA 2519 & API'
        ];
        let cidpTeamScrollLockUntil = 0;
        function highlightTeamMember(idx, fromClick = false) {
            if (!fromClick && Date.now() < cidpTeamScrollLockUntil) return;
            if (fromClick) cidpTeamScrollLockUntil = Date.now() + 650;

            const pins  = document.querySelectorAll('[data-team-pin]');
            const chips = document.querySelectorAll('[data-team-chip]');
            const cards = document.querySelectorAll('[data-team-card]');
            pins.forEach(p => {
                const isCur = Number(p.dataset.teamPin) === idx;
                p.classList.toggle('bg-orange-600', isCur);
                p.classList.toggle('scale-110', isCur);
                p.classList.toggle('ring-2', isCur);
                p.classList.toggle('ring-amber-300', isCur);
                p.classList.toggle('bg-slate-950/85', !isCur);
            });
            chips.forEach(ch => {
                const isCur = Number(ch.dataset.teamChip) === idx;
                ch.classList.toggle('bg-orange-600', isCur);
                ch.classList.toggle('text-white', isCur);
                ch.classList.toggle('bg-white/10', !isCur);
            });
            cards.forEach(c => {
                const isCur = Number(c.dataset.teamCard) === idx;
                const ringClasses = (c.dataset.activeRing || 'ring-orange-400 border-orange-500').split(/\s+/);
                c.classList.toggle('ring-2', isCur);
                c.classList.toggle('shadow-xl', isCur);
                c.classList.toggle('-translate-y-1', isCur);
                ringClasses.forEach(cls => { if (cls) c.classList.toggle(cls, isCur); });
                c.classList.toggle('border-slate-200', !isCur);
                if (isCur && fromClick) {
                    const r = c.getBoundingClientRect();
                    if (r.top < 80 || r.bottom > window.innerHeight) {
                        c.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                }
            });
            const lbl = document.getElementById('activeTeamSpotlightLabel');
            if (lbl && cidpTeamSummary[idx]) {
                lbl.textContent = cidpTeamSummary[idx];
            }
        }
    </script>
</body>
</html>
