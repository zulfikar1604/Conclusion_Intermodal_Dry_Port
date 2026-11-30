<?php
// =============================================================================
// FILE: config/connection.php
// FUNGSI: Auto-Switch Koneksi MySQL (XAMPP Lokal vs Hosting InfinityFree)
// =============================================================================

$httpHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
$isLocalhost = (PHP_SAPI === 'cli')
    || in_array($httpHost, ['localhost', '127.0.0.1', '::1'], true)
    || str_starts_with($httpHost, 'localhost:')
    || str_starts_with($httpHost, '127.0.0.1:')
    || str_starts_with($httpHost, '192.168.')
    || str_starts_with($httpHost, '10.');

if ($isLocalhost) {
    // 1. MODE LOKAL / LAN HOTSPOT (XAMPP)
    $host = 'localhost';
    $user = 'root';
    $pass = '';
    $db   = 'cidp_yms';
} else {
    // 2. MODE HOSTING ONLINE (INFINITYFREE) — Akun if0_43561793
    $host = getenv('CIDP_DB_HOST') ?: 'sql107.infinityfree.com';
    $user = getenv('CIDP_DB_USER') ?: 'if0_43561793';
    $pass = getenv('CIDP_DB_PASS') ?: 'zulfikar160403';
    $db   = getenv('CIDP_DB_NAME') ?: 'if0_43561793_cidp_yms';
}

try {
    // Koneksi utama PDO
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    if ($isLocalhost) {
        // Fallback jika di XAMPP lokal database bernama 'cidp'
        try {
            $pdo = new PDO("mysql:host=$host;dbname=cidp;charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
            $db = 'cidp';
        } catch (PDOException $e2) {
            $e = $e2;
        }
    }

    if (!isset($pdo)) {
        if (defined('CIDP_SILENT_DB_FALLBACK') && CIDP_SILENT_DB_FALLBACK === true) {
            $pdo = null;
        } else {
            die("<div style='font-family:sans-serif; padding:20px; color:#b91c1c; background:#fee2e2; border-radius:8px; margin:20px;'>
                <strong>Koneksi Database Gagal!</strong><br>
                Periksa kembali <code>\$host</code>, <code>\$user</code>, <code>\$pass</code>, dan <code>\$db</code> pada <code>config/connection.php</code>.<br>
                <small style='color:#666;'>Detail Error: " . htmlspecialchars($e->getMessage()) . "</small>
            </div>");
        }
    }
}

// Inisialisasi koneksi MySQLi untuk kompatibilitas skrip mysqli_query($conn, ...)
if (!isset($conn) || !$conn) {
    try {
        $conn = @mysqli_connect($host, $user, $pass, $db);
        if (!$conn && $isLocalhost) {
            $conn = @mysqli_connect($host, $user, $pass, 'cidp');
        }
        if ($conn) {
            mysqli_set_charset($conn, 'utf8mb4');
        }
    } catch (Throwable $th) {
        $conn = false;
    }
}


/**
 * Mengembalikan objek koneksi database PDO utama CIDP
 * @return PDO
 */
if (!function_exists('getDb')) {
    function getDb(): PDO {
        global $pdo;
        return $pdo;
    }
}

/**
 * Mengembalikan data operator/pengguna aktif dari sesi login
 * @return array
 */
if (!function_exists('getCurrentUser')) {
    function getCurrentUser(): array {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return [
            'id'       => $_SESSION['iduser'] ?? 1,
            'name'     => $_SESSION['nama'] ?? 'Operator YMS',
            'username' => $_SESSION['nama'] ?? 'admin',
            'role'     => $_SESSION['role'] ?? 'Dispatcher',
            'email'    => $_SESSION['email'] ?? 'admin@cidp.co.id'
        ];
    }
}

/**
 * Validasi otentikasi sesi pengguna, redirect ke login jika belum login
 * @param string $redirectUrl
 * @return void
 */
if (!function_exists('requireAuth')) {
    function requireAuth(string $redirectUrl = 'index.php'): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['login']) || $_SESSION['login'] !== true) {
            header("Location: " . $redirectUrl);
            exit;
        }
    }
}
