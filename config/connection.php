<?php
// Enforce real-time Western Indonesian Time (WIB / UTC+7) across all PHP & DB logs
if (function_exists('date_default_timezone_set')) {
    @date_default_timezone_set('Asia/Jakarta');
}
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

$__localEnvFile = __DIR__ . '/local.env.php';
$__localEnv = file_exists($__localEnvFile) ? (array)(include $__localEnvFile) : [];

if ($isLocalhost) {
    // 1. MODE LOKAL / LAN HOTSPOT (XAMPP)
    $host = $__localEnv['DB_HOST'] ?? (getenv('CIDP_DB_HOST') ?: '127.0.0.1');
    $user = $__localEnv['DB_USER'] ?? (getenv('CIDP_DB_USER') ?: 'root');
    $pass = $__localEnv['DB_PASS'] ?? (getenv('CIDP_DB_PASS') ?: '');
    $db   = $__localEnv['DB_NAME'] ?? (getenv('CIDP_DB_NAME') ?: 'cidp_yms');
} else {
    // 2. MODE HOSTING / PRODUKSI (Baca dari config/local.env.php atau Environment Variable)
    $host = $__localEnv['DB_HOST'] ?? (getenv('CIDP_DB_HOST') ?: 'localhost');
    $user = $__localEnv['DB_USER'] ?? (getenv('CIDP_DB_USER') ?: '');
    $pass = $__localEnv['DB_PASS'] ?? (getenv('CIDP_DB_PASS') ?: '');
    $db   = $__localEnv['DB_NAME'] ?? (getenv('CIDP_DB_NAME') ?: 'cidp_yms');
}

try {
    // Koneksi utama PDO
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    try { $pdo->exec("SET time_zone = '+07:00'"); } catch (Throwable $tzEx) {}
} catch (PDOException $e) {
    if ($isLocalhost) {
        // Fallback jika di XAMPP lokal database bernama 'cidp'
        try {
            $pdo = new PDO("mysql:host=$host;dbname=cidp;charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
            $db = 'cidp';
            try { $pdo->exec("SET time_zone = '+07:00'"); } catch (Throwable $tzEx) {}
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

// Koneksi MySQLi lazy/opsional (hanya dibuka jika konstanta CIDP_NEED_MYSQLI diaktifkan)
if ((!isset($conn) || !$conn) && defined('CIDP_NEED_MYSQLI') && CIDP_NEED_MYSQLI === true) {
    try {
        $conn = @mysqli_connect($host, $user, $pass, $db);
        if (!$conn && $isLocalhost) {
            $conn = @mysqli_connect($host, $user, $pass, 'cidp');
        }
        if ($conn) {
            mysqli_set_charset($conn, 'utf8mb4');
            @mysqli_query($conn, "SET time_zone = '+07:00'");
        }
    } catch (Throwable $th) {
        $conn = false;
    }
} elseif (!isset($conn)) {
    $conn = false;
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
            'email'    => $_SESSION['email'] ?? 'admin@cidp.ac.id'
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
