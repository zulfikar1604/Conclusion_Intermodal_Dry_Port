<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Server-Sent Events (SSE) Stream Endpoint for 2D Digital Twin
 * File: api/stream_twin.php
 */

require_once __DIR__ . '/twin_state_helper.php';

// Release PHP session lock immediately so multi-device / multi-tab operations never block
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Support fast one-shot JSON polling & delta-signature check (compatible with XAMPP & shared hosting)
if (isset($_GET['poll']) && $_GET['poll'] == '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    $force = isset($_GET['force']) && $_GET['force'] == '1';
    $known_sig = isset($_GET['known_sig']) ? trim((string)$_GET['known_sig']) : '';

    if (!$force && $known_sig !== '') {
        $live_sig = get_twin_db_signature($pdo);
        if ($live_sig === $known_sig) {
            echo json_encode([
                'unchanged' => true,
                'db_signature' => $live_sig,
                'server_time' => date('c')
            ]);
            exit;
        }
        echo json_encode(get_live_twin_state($pdo, true), JSON_UNESCAPED_SLASHES);
        exit;
    }

    echo json_encode(get_live_twin_state($pdo, $force), JSON_UNESCAPED_SLASHES);
    exit;
}

// Disable all output buffering
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
while (ob_get_level()) {
    ob_end_flush();
}
ob_implicit_flush(1);

// Set SSE Headers
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
header('Access-Control-Allow-Origin: *');

set_time_limit(35);
ignore_user_abort(false);

$cache_file = TWIN_CACHE_FILE;

// 1. Send initial state immediately (auto-validates DB signature)
$initial_state = get_live_twin_state($pdo, false);
$last_sig = $initial_state['system']['db_signature'] ?? '';
clearstatcache(false, $cache_file);
$last_mtime = file_exists($cache_file) ? filemtime($cache_file) : 0;

echo "retry: 1000\n";
echo "event: initial_state\n";
echo "id: " . uniqid('msg_') . "\n";
echo "data: " . json_encode($initial_state, JSON_UNESCAPED_SLASHES) . "\n\n";
flush();

$start_time = time();
$last_heartbeat = time();
$tick = 0;

// 2. Event loop: watches BOTH cache file mtime AND live MySQL signature across devices
while (!connection_aborted()) {
    $tick++;
    clearstatcache(false, $cache_file);
    $current_mtime = file_exists($cache_file) ? filemtime($cache_file) : 0;

    $db_changed = false;
    if (($tick % 2) === 0) {
        $live_sig = get_twin_db_signature($pdo);
        if ($live_sig !== '' && $live_sig !== $last_sig) {
            $db_changed = true;
        }
    }

    if ($db_changed || $current_mtime > $last_mtime) {
        $fresh_state = get_live_twin_state($pdo, $db_changed);
        $last_sig = $fresh_state['system']['db_signature'] ?? $last_sig;
        clearstatcache(false, $cache_file);
        $last_mtime = file_exists($cache_file) ? filemtime($cache_file) : $current_mtime;

        $singleLine = json_encode($fresh_state, JSON_UNESCAPED_SLASHES);
        if ($singleLine) {
            echo "event: state_update\n";
            echo "id: " . uniqid('msg_') . "\n";
            echo "data: " . $singleLine . "\n\n";
            flush();
        }
    }

    // Periodic heartbeat every 4 seconds
    if (time() - $last_heartbeat >= 4) {
        $last_heartbeat = time();
        echo "event: heartbeat\n";
        echo "data: {\"time\":\"" . date('c') . "\",\"status\":\"ONLINE\",\"db_signature\":\"" . $last_sig . "\"}\n\n";
        flush();
    }

    // Graceful cycle renewal after 25 seconds (keeps Apache worker pool free for multi-device demos)
    if (time() - $start_time >= 25) {
        echo "event: reconnect_advisory\n";
        echo "data: {\"message\":\"cycle_refresh\"}\n\n";
        flush();
        break;
    }

    usleep(450000); // 450 ms check interval
}
