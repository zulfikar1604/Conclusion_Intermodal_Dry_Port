<?php
/**
 * =============================================================================
 * FILE: config/rbac.php
 * FUNGSI: Kontrol Hak Akses Berbasis Peran (Role-Based Access Control - RBAC)
 *        Memisahkan izin Admin, Operator Gate, Yard Planner, Dispatcher, Billing,
 *        Staf Lapangan, serta Viewer/Driver termasuk proteksi aksi sensitif
 *        (seperti reset data, manajemen akun, & kalibrasi sistem).
 * =============================================================================
 */

if (!function_exists('cidp_normalize_role')) {
    function cidp_normalize_role(?string $raw): string {
        $r = strtolower(trim((string)$raw));
        $map = [
            'superadmin'     => 'superadmin',
            'admin'          => 'admin',
            'administrator'  => 'admin',
            'operator_gate'  => 'operator_gate',
            'gate'           => 'operator_gate',
            'gate_operator'  => 'operator_gate',
            'yard_planner'   => 'yard_planner',
            'yard'           => 'yard_planner',
            'planner'        => 'yard_planner',
            'dispatcher'     => 'dispatcher',
            'trucking'       => 'dispatcher',
            'billing'        => 'billing',
            'finance'        => 'billing',
            'kasir'          => 'billing',
            'staf'           => 'staf',
            'staff'          => 'staf',
            'driver'         => 'driver',
            'user'           => 'user',
        ];
        return $map[$r] ?? 'user';
    }
}

if (!function_exists('cidp_current_role')) {
    function cidp_current_role(): string {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        return cidp_normalize_role($_SESSION['role'] ?? 'user');
    }
}

if (!function_exists('cidp_role_catalog')) {
    function cidp_role_catalog(): array {
        return [
            'superadmin' => [
                'label' => 'Superadmin (Akses Penuh)',
                'badge' => 'bg-purple-100 text-purple-800 border-purple-200',
                'desc'  => 'Akses penuh seluruh modul operasional, ERP Odoo, manajemen akun, dan reset database.',
                'menus' => ['*'],
                'caps'  => ['*'],
            ],
            'admin' => [
                'label' => 'Admin Operasional',
                'badge' => 'bg-purple-100 text-purple-800 border-purple-200',
                'desc'  => 'Akses kendali operasional penuh termasuk pengaturan sistem, akun staf, dan reset data.',
                'menus' => ['*'],
                'caps'  => ['*'],
            ],
            'operator_gate' => [
                'label' => 'Operator Gate & Timbangan',
                'badge' => 'bg-sky-100 text-sky-800 border-sky-200',
                'desc'  => 'Mengelola Gerbang ANPR/OCR, Timbangan 80T VGM, Antrean Truk, Scanner, dan Pre-Advice.',
                'menus' => ['beranda', 'twin', 'simulator', 'gate', 'trucking', 'kontainer', 'integration'],
                'caps'  => ['gate_ops', 'scanner_ops', 'integration_ops'],
            ],
            'yard_planner' => [
                'label' => 'Yard & Warehouse Planner',
                'badge' => 'bg-teal-100 text-teal-800 border-teal-200',
                'desc'  => 'Mengatur Stacking Yard, Alat Berat, Empty Depot, Reefer, Gudang CFS, dan Digital Twin 3D.',
                'menus' => ['beranda', 'twin', 'simulator', 'yard', 'alat', 'empty_depot', 'reefer', 'cfs', 'kontainer'],
                'caps'  => ['yard_ops', 'dispatch_ops', 'scanner_ops'],
            ],
            'dispatcher' => [
                'label' => 'Dispatcher Armada & Rel',
                'badge' => 'bg-amber-100 text-amber-800 border-amber-200',
                'desc'  => 'Memantau Milestone Truk, Armada Langsir, Jadwal Kereta Intermodal, dan Kamera Barcode Gate.',
                'menus' => ['beranda', 'twin', 'simulator', 'trucking', 'intermodal', 'gate', 'kontainer'],
                'caps'  => ['dispatch_ops', 'gate_ops'],
            ],
            'billing' => [
                'label' => 'Staf Billing & Kasir ERP',
                'badge' => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                'desc'  => 'Mengelola faktur terminal, pelunasan tagihan, sinkronisasi Odoo 2-arah, dan status komersial.',
                'menus' => ['beranda', 'billing', 'kontainer', 'integration'],
                'caps'  => ['billing_pay', 'odoo_sync', 'integration_ops'],
            ],
            'staf' => [
                'label' => 'Operator Lapangan (Staf)',
                'badge' => 'bg-blue-100 text-blue-800 border-blue-200',
                'desc'  => 'Akses operasional lapangan lengkap (Gate, Yard, CFS, Customs, Billing) tanpa izin reset data / manajemen akun.',
                'menus' => ['beranda', 'twin', 'simulator', 'integration', 'ai_agent', 'gate', 'trucking', 'intermodal', 'yard', 'alat', 'empty_depot', 'reefer', 'cfs', 'kontainer', 'customs', 'billing'],
                'caps'  => ['gate_ops', 'yard_ops', 'dispatch_ops', 'billing_pay', 'customs_release', 'scanner_ops', 'odoo_sync', 'integration_ops'],
            ],
            'driver' => [
                'label' => 'Pengemudi / Mitra Truk',
                'badge' => 'bg-amber-50 text-amber-800 border-amber-200',
                'desc'  => 'Melihat milestone perjalanan truk, status gate, dan kode tracking kontainer.',
                'menus' => ['beranda', 'trucking', 'kontainer', 'simulator'],
                'caps'  => ['dispatch_ops'],
            ],
            'user' => [
                'label' => 'Mitra Logistik (Read-Only)',
                'badge' => 'bg-slate-100 text-slate-700 border-slate-200',
                'desc'  => 'Akses pantau status kargo, booking truk, dan rincian tagihan tanpa izin ubah sistem.',
                'menus' => ['beranda', 'kontainer', 'trucking', 'billing', 'simulator'],
                'caps'  => [],
            ],
        ];
    }
}

if (!function_exists('cidp_can_view_menu')) {
    function cidp_can_view_menu(string $menu, ?string $role = null): bool {
        $norm = cidp_normalize_role($role ?? cidp_current_role());
        $cat = cidp_role_catalog();
        $allowed = $cat[$norm]['menus'] ?? ['beranda'];
        if (in_array('*', $allowed, true)) return true;
        return in_array($menu, $allowed, true);
    }
}

if (!function_exists('cidp_has_capability')) {
    function cidp_has_capability(string $capability, ?string $role = null): bool {
        $norm = cidp_normalize_role($role ?? cidp_current_role());
        $cat = cidp_role_catalog();
        $caps = $cat[$norm]['caps'] ?? [];
        if (in_array('*', $caps, true)) return true;
        return in_array($capability, $caps, true);
    }
}

if (!function_exists('cidp_enforce_api_capability')) {
    /**
     * Cek otorisasi API untuk request yang datang dari sesi browser dashboard.
     */
    function cidp_enforce_api_capability(string $capability, string $actionLabel = ''): void {
        if (PHP_SAPI === 'cli') return;
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        // Jika request berasal dari sesi login pengguna dashboard, cek izin role-nya
        if (!empty($_SESSION['login'])) {
            $role = cidp_current_role();
            if (!cidp_has_capability($capability, $role)) {
                $cat = cidp_role_catalog();
                $roleTitle = $cat[$role]['label'] ?? strtoupper($role);
                $label = $actionLabel !== '' ? $actionLabel : $capability;
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'error_code' => 'RBAC_FORBIDDEN',
                    'message' => "Akses ditolak (403): Peran '{$roleTitle}' tidak memiliki izin untuk aksi '{$label}'. Hubungi Admin/Superadmin."
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
    }
}
