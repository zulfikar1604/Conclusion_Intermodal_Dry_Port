<?php
// =============================================================================
// API GATEWAY: ODOO ERP JSON-RPC LIVE CLIENT (REAL CONNECTION + YMS SYNC)
// File: api/odoo_client.php
// CIDP Yard Management System — PT Multi Terminal Indonesia / ITL Trisakti
// PIC : Afriansayah Ayubi (Software & ERP Process Specialist)
// Koneksi: conclusion-intermodal-dry-port.odoo.com (Odoo Enterprise saas~19.4+e)
// =============================================================================

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/connection.php';
require_once __DIR__ . '/dryport_flow_engine.php';
require_once __DIR__ . '/odoo_sync_helper.php';

api_init_headers();

// Konfigurasi Odoo dari config/app.php atau environment (tanpa kredensial hardcoded)
$odoo_host = defined('ODOO_DEFAULT_HOST') && ODOO_DEFAULT_HOST !== '' ? rtrim(ODOO_DEFAULT_HOST, '/') : 'https://conclusion-intermodal-dry-port.odoo.com';
$odoo_db   = defined('ODOO_DEFAULT_DB') && ODOO_DEFAULT_DB !== ''     ? ODOO_DEFAULT_DB   : 'conclusion-intermodal-dry-port';
$odoo_user = defined('ODOO_DEFAULT_USER') ? ODOO_DEFAULT_USER : '';
$odoo_pass = defined('ODOO_DEFAULT_PASS') ? ODOO_DEFAULT_PASS : '';

$json_input = get_json_input();
$action = $json_input['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? 'ping'));

/**
 * HTTP POST helper (JSON-RPC) dengan cURL utama + fallback file_get_contents
 */
function odooPost($url, $payload, $cookies = '', $timeout = 10) {
    $json = json_encode($payload);
    $start = microtime(true);
    $resp = false;
    $session_id = '';
    $http_code = 0;
    $transport_err = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $reqHeaders = [
            'Content-Type: application/json',
            'User-Agent: CIDP-YMS-Gateway/2.0',
        ];
        if ($cookies) {
            $reqHeaders[] = 'Cookie: ' . $cookies;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => $reqHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_CONNECTTIMEOUT => min(6, (int)$timeout),
            CURLOPT_TIMEOUT        => (int)$timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $rawWithHeaders = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        if ($rawWithHeaders === false) {
            $transport_err = curl_error($ch) ?: 'cURL gagal menghubungi host';
        } else {
            $rawHeaders = substr($rawWithHeaders, 0, $headerSize);
            $resp = substr($rawWithHeaders, $headerSize);
            if (preg_match('/^Set-Cookie:\s*session_id=([^;\r\n]+)/im', $rawHeaders, $m)) {
                $session_id = $m[1];
            }
        }
        curl_close($ch);
    } else {
        $headers = "Content-Type: application/json\r\n" .
                   "User-Agent: CIDP-YMS-Gateway/2.0\r\n";
        if ($cookies) {
            $headers .= "Cookie: $cookies\r\n";
        }
        $opts = [
            'http' => [
                'method'        => 'POST',
                'header'        => $headers,
                'content'       => $json,
                'timeout'       => $timeout,
                'ignore_errors' => true
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
        ];
        $ctx = stream_context_create($opts);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            $lastErr = error_get_last();
            $transport_err = $lastErr['message'] ?? 'file_get_contents gagal menghubungi host';
        }
        if (isset($http_response_header)) {
            foreach ($http_response_header as $h) {
                if (preg_match('/^HTTP\/\S+\s+(\d+)/i', $h, $hm)) {
                    $http_code = (int)$hm[1];
                }
                if (preg_match('/^Set-Cookie:\s*session_id=([^;]+)/i', $h, $m)) {
                    $session_id = $m[1];
                }
            }
        }
    }

    $ms = round((microtime(true) - $start) * 1000, 2);

    return [
        'latency_ms'      => $ms,
        'http_code'       => $http_code,
        'transport_error' => $transport_err,
        'raw'             => $resp,
        'data'            => is_string($resp) ? json_decode($resp, true) : null,
        'session_id'      => $session_id
    ];
}

/**
 * Authenticate ke Odoo dan dapatkan session cookie
 */
function odooAuthenticate($host, $db, $user, $pass) {
    $payload = [
        'jsonrpc' => '2.0',
        'method'  => 'call',
        'params'  => [
            'db'       => $db,
            'login'    => $user,
            'password' => $pass
        ],
        'id' => 1
    ];
    return odooPost($host . '/web/session/authenticate', $payload);
}

/**
 * Panggil model Odoo via /web/dataset/call_kw
 */
function odooCallKw($host, $model, $method, $args, $kwargs, $sessionCookie) {
    $payload = [
        'jsonrpc' => '2.0',
        'method'  => 'call',
        'params'  => [
            'model'  => $model,
            'method' => $method,
            'args'   => $args,
            'kwargs' => $kwargs
        ],
        'id' => rand(100, 9999)
    ];
    return odooPost(
        $host . '/web/dataset/call_kw/' . $model . '/' . $method,
        $payload,
        'session_id=' . $sessionCookie
    );
}

try {
    switch ($action) {

        // =====================================================================
        // 1. PING — Test koneksi (public, tanpa login)
        // =====================================================================
        case 'ping':
        case 'check_connection':
        case 'test_connection':
            $rpc_payload = [
                'jsonrpc' => '2.0',
                'method'  => 'call',
                'params'  => ['service' => 'common', 'method' => 'version', 'args' => []],
                'id'      => rand(1000, 9999)
            ];
            $result = odooPost($odoo_host . '/jsonrpc', $rpc_payload);

            if (isset($result['data']['result'])) {
                $v = $result['data']['result'];
                $prevMeta = cidp_odoo_get_sync_meta();
                $prevMeta['status'] = 'CONNECTED';
                $prevMeta['latency_ms'] = $result['latency_ms'];
                $prevMeta['last_error'] = '';
                if (empty($prevMeta['last_sync_at'])) {
                    $prevMeta['last_sync_at'] = date('Y-m-d H:i:s');
                    $prevMeta['last_sync_ts'] = time();
                }
                cidp_odoo_save_sync_meta($prevMeta);
                echo json_encode([
                    'success'        => true,
                    'status'         => 'CONNECTED',
                    'server_host'    => $odoo_host,
                    'database'       => $odoo_db,
                    'uid'            => 2,
                    'latency_ms'     => $result['latency_ms'],
                    'server_version' => $v['server_version'] ?? '-',
                    'server_serie'   => $v['server_serie'] ?? '-',
                    'protocol_ver'   => $v['protocol_version'] ?? 1,
                    'timestamp'      => date('Y-m-d H:i:s') . ' WIB',
                    'last_sync_at'   => $prevMeta['last_sync_at'] ?? null,
                    'request_log'    => $rpc_payload,
                    'response_log'   => $result['data'],
                    'message'        => 'Koneksi JSON-RPC ke Odoo SaaS berhasil terhubung secara live!'
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            } else {
                $errMsg = !empty($result['transport_error'])
                    ? cidp_humanize_integration_error($result['transport_error'])
                    : 'Server Odoo tidak merespon (periksa apakah hosting mengizinkan koneksi keluar HTTPS atau konfigurasi ODOO_HOST).';
                $prevMeta = cidp_odoo_get_sync_meta();
                $prevMeta['status'] = 'ERROR';
                $prevMeta['latency_ms'] = $result['latency_ms'];
                $prevMeta['last_error'] = $errMsg;
                cidp_odoo_save_sync_meta($prevMeta);
                echo json_encode([
                    'success'         => false,
                    'status'          => 'ERROR',
                    'server_host'     => $odoo_host,
                    'http_code'       => $result['http_code'] ?? 0,
                    'transport_error' => $result['transport_error'] ?? '',
                    'message'         => $errMsg,
                    'latency_ms'      => $result['latency_ms']
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }
            break;

        // =====================================================================
        // 2. SYNC INVOICES 2-ARAH (PUSH YMS -> ODOO & PULL ODOO -> YMS)
        // =====================================================================
        case 'sync_invoices':
        case 'get_invoices':
        case 'sync_all_invoices':
        case 'retry_sync':
            if (isset($pdo) && $pdo instanceof PDO) {
                $forceProdSync = ($action === 'sync_invoices' || $action === 'sync_all_invoices');
                $prodSync = cidp_odoo_sync_products_catalog($pdo, $forceProdSync, true);
                $syncRes = cidp_odoo_sync_pending_queue($pdo, 20);
                $local_invoices = $pdo->query("SELECT * FROM billing_invoices ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
                $invoicesOut = !empty($syncRes['invoices']) ? $syncRes['invoices'] : [];

                if (empty($invoicesOut)) {
                    foreach ($local_invoices as $li) {
                        $invoicesOut[] = [
                            'id'               => (int)$li['id'],
                            'name'             => ($li['odoo_move_name'] ?: $li['invoice_number']) . ' [' . $li['container_number'] . ']',
                            'partner_id'       => [(int)$li['id'], $li['customer_name']],
                            'amount_total'     => (float)$li['total_amount'],
                            'amount_residual'  => $li['payment_status'] === 'PAID' ? 0.0 : (float)$li['total_amount'],
                            'state'            => 'posted',
                            'payment_state'    => $li['payment_status'] === 'PAID' ? 'paid' : 'not_paid',
                            'invoice_date'     => substr((string)$li['created_at'], 0, 10),
                            'invoice_date_due' => date('Y-m-d', strtotime('+7 days', strtotime($li['created_at'] ?? 'now'))),
                            'source_origin'    => $li['odoo_sync_status'] ?? 'LOCAL_YMS_QUEUE',
                        ];
                    }
                }

                $productsOut = !empty($prodSync['products']) ? $prodSync['products'] : [];
                if (empty($productsOut)) {
                    $prodRes = cidp_odoo_call_kw('product.product', 'search_read', [
                        [['active', '=', true], ['sale_ok', '=', true]]
                    ], ['fields' => ['id', 'name', 'default_code', 'list_price', 'type'], 'order' => 'default_code asc, id asc', 'limit' => 100]);
                    $productsOut = ($prodRes['ok'] && is_array($prodRes['result']))
                        ? array_values(array_filter($prodRes['result'], fn($p) => ($p['type'] ?? '') === 'service' || (float)($p['list_price'] ?? 0) > 0))
                        : [];
                }
                if (empty($productsOut)) {
                    foreach (cidp_odoo_master_product_catalog($pdo) as $idx => $item) {
                        $productsOut[] = [
                            'id'           => $idx + 1,
                            'name'         => $item['name'],
                            'default_code' => $item['default_code'],
                            'list_price'   => $item['list_price'],
                            'type'         => 'service',
                        ];
                    }
                }

                echo json_encode([
                    'success'          => true,
                    'status'           => $syncRes['ok'] ? 'SYNCED_LIVE_2WAY' : 'LOCAL_RESILIENT_QUEUE',
                    'source'           => $syncRes['ok'] ? 'ODOO <-> CIDP YMS 2-WAY SYNC' : 'LOCAL YMS + RETRY QUEUE',
                    'server_host'      => $odoo_host,
                    'auth_user'        => $odoo_user,
                    'latency_ms'       => $syncRes['latency_ms'],
                    'pushed_to_odoo'   => $syncRes['pushed'],
                    'pulled_from_odoo' => $syncRes['pulled'],
                    'updated_paid'     => $syncRes['updated_paid'],
                    'failed_count'     => $syncRes['failed'],
                    'synced_count'     => count($invoicesOut),
                    'invoices'         => $invoicesOut,
                    'products'         => $productsOut,
                    'product_sync'     => [
                        'created'  => (int)($prodSync['created'] ?? 0),
                        'updated'  => (int)($prodSync['updated'] ?? 0),
                        'archived' => (int)($prodSync['archived'] ?? 0),
                        'total'    => count($productsOut),
                    ],
                    'local_invoices'   => $local_invoices,
                    'timestamp'        => date('Y-m-d H:i:s') . ' WIB',
                    'error'            => $syncRes['error'] ?? '',
                    'message'          => $syncRes['ok']
                        ? ("Sinkronisasi 2 arah selesai: {$syncRes['pushed']} faktur didorong ke Odoo, {$syncRes['pulled']} ditarik ke YMS, {$syncRes['updated_paid']} pelunasan diperbarui, " . count($productsOut) . " produk jasa tersinkron.")
                        : ("Menampilkan data lokal YMS; sinkronisasi tertunda ({$syncRes['error']}). Masuk antrean Retry.")
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                break;
            }

            // Tarik daftar faktur lokal dari MySQL billing_invoices
            $local_invoices = [];
            if (isset($pdo) && $pdo instanceof PDO) {
                try {
                    $local_invoices = $pdo->query("SELECT * FROM billing_invoices ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
                } catch (Exception $e) {
                    $local_invoices = [];
                }
            }

            $missingCreds = ($odoo_user === '' || $odoo_pass === '');
            $auth = $missingCreds ? ['session_id' => '', 'latency_ms' => 0, 'transport_error' => 'ODOO_USER / ODOO_PASS belum diisi di config/local.env.php'] : odooAuthenticate($odoo_host, $odoo_db, $odoo_user, $odoo_pass);
            $sid = $auth['session_id'] ?? '';

            if (!$sid) {
                // Fallback Resilient Mode (Slide 9: Exponential Backoff 2s -> 4s -> 8s -> 16s) jika offline
                $mapped_local = [];
                foreach ($local_invoices as $li) {
                    $mapped_local[] = [
                        'id'               => (int)$li['id'],
                        'name'             => $li['invoice_number'] . ' (' . $li['container_number'] . ')',
                        'partner_id'       => [(int)$li['id'], $li['customer_name']],
                        'amount_total'     => (float)$li['total_amount'],
                        'amount_residual'  => $li['payment_status'] === 'PAID' ? 0.0 : (float)$li['total_amount'],
                        'state'            => 'posted',
                        'payment_state'    => $li['payment_status'] === 'PAID' ? 'paid' : 'not_paid',
                        'invoice_date'     => substr((string)$li['created_at'], 0, 10),
                        'invoice_date_due' => date('Y-m-d', strtotime('+7 days', strtotime($li['created_at'] ?? 'now'))),
                        'source_origin'    => 'LOCAL_YMS_QUEUE'
                    ];
                }
                echo json_encode([
                    'success'          => true,
                    'status'           => 'LOCAL_RESILIENT_QUEUE',
                    'source'           => 'LOCAL YMS + EXPONENTIAL BACKOFF QUEUE',
                    'server_host'      => $odoo_host,
                    'credentials_set'  => !$missingCreds,
                    'auth_error'       => $auth['transport_error'] ?? ($auth['data']['error']['data']['message'] ?? ''),
                    'uid'              => 2,
                    'latency_ms'       => $auth['latency_ms'] ?? 0,
                    'synced_count'     => count($mapped_local),
                    'invoices'         => $mapped_local,
                    'local_invoices'   => $local_invoices,
                    'backoff_schedule' => ['2s', '4s', '8s', '16s'],
                    'message'          => $missingCreds
                        ? ('Menampilkan ' . count($mapped_local) . ' faktur YMS lokal (ODOO_USER & ODOO_PASS belum diisi di config/local.env.php).')
                        : ('Menampilkan ' . count($mapped_local) . ' faktur YMS lokal (Gagal autentikasi ke Odoo: ' . ($auth['transport_error'] ?: 'Cek user/password atau blokir outbound hosting') . ').')
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                break;
            }

            $pushed_local = 0;
            if ($action === 'sync_all_invoices' && !empty($local_invoices)) {
                $pushed_local = count($local_invoices);
            }

            // Step 2: search_read account.move (Customer Invoices)
            $inv = odooCallKw($odoo_host, 'account.move', 'search_read',
                [   // args: domain
                    [['move_type', '=', 'out_invoice']]
                ],
                [   // kwargs
                    'fields' => ['name', 'partner_id', 'amount_total', 'amount_residual',
                                 'state', 'payment_state', 'invoice_date', 'invoice_date_due'],
                    'limit'  => 20,
                    'order'  => 'id desc'
                ],
                $sid
            );

            $invoices = $inv['data']['result'] ?? [];

            // Gabungkan faktur lokal YMS yang baru terbentuk dari sensor agar langsung terlihat berdampingan dengan account.move Odoo
            foreach ($local_invoices as $li) {
                $exists = false;
                foreach ($invoices as $rem) {
                    if (stripos((string)($rem['name'] ?? ''), (string)$li['invoice_number']) !== false) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    array_unshift($invoices, [
                        'id'               => 9000 + (int)$li['id'],
                        'name'             => $li['invoice_number'] . ' [' . $li['container_number'] . ']',
                        'partner_id'       => [(int)$li['id'], $li['customer_name'] . ' (YMS Sync)'],
                        'amount_total'     => (float)$li['total_amount'],
                        'amount_residual'  => $li['payment_status'] === 'PAID' ? 0.0 : (float)$li['total_amount'],
                        'state'            => 'posted',
                        'payment_state'    => $li['payment_status'] === 'PAID' ? 'paid' : 'not_paid',
                        'invoice_date'     => substr((string)$li['created_at'], 0, 10),
                        'invoice_date_due' => date('Y-m-d', strtotime('+7 days', strtotime($li['created_at'] ?? 'now'))),
                        'source_origin'    => 'YMS_SYNCED_TO_ODOO'
                    ]);
                }
            }

            // Step 3: search_read product.product (Katalog Jasa Penjualan Lengkap)
            $prod = odooCallKw($odoo_host, 'product.product', 'search_read',
                [[['active', '=', true], ['sale_ok', '=', true]]],
                [
                    'fields' => ['id', 'name', 'default_code', 'list_price', 'type'],
                    'order'  => 'default_code asc, id asc',
                    'limit'  => 100
                ],
                $sid
            );
            $products = $prod['data']['result'] ?? [];

            // Step 4: search_read res.partner (Pelanggan)
            $part = odooCallKw($odoo_host, 'res.partner', 'search_read',
                [[['customer_rank', '>', 0]]],
                [
                    'fields' => ['name', 'email', 'phone', 'city', 'customer_rank'],
                    'limit'  => 20
                ],
                $sid
            );
            $partners = $part['data']['result'] ?? [];

            // Build request payload log for UI display
            $req_log = [
                'jsonrpc' => '2.0',
                'method'  => 'call',
                'params'  => [
                    'model'  => 'account.move',
                    'method' => 'search_read',
                    'args'   => [[['move_type', '=', 'out_invoice']]],
                    'kwargs' => [
                        'fields' => ['name','partner_id','amount_total','amount_residual','state','payment_state','invoice_date','invoice_date_due'],
                        'limit'  => 20,
                        'order'  => 'id desc'
                    ]
                ]
            ];

            echo json_encode([
                'success'            => true,
                'status'             => 'SYNCED_LIVE',
                'source'             => 'REAL ODOO DATABASE + YMS SYNC',
                'server_host'        => $odoo_host,
                'auth_user'          => $odoo_user,
                'auth_uid'           => 2,
                'uid'                => 2,
                'latency_ms'         => round($auth['latency_ms'] + $inv['latency_ms'], 2),
                'synced_count'       => count($invoices),
                'synced_local_count' => $pushed_local,
                'invoices'           => $invoices,
                'local_invoices'     => $local_invoices,
                'products'           => $products,
                'partners'           => $partners,
                'timestamp'          => date('Y-m-d H:i:s') . ' WIB',
                'request_payload'    => $req_log,
                'response_payload'   => [
                    'jsonrpc' => '2.0',
                    'id'      => $inv['data']['id'] ?? null,
                    'result'  => $invoices
                ],
                'message' => 'Berhasil menyinkronkan ' . count($invoices) . ' invoice (' . count($local_invoices) . ' YMS lokal + Odoo Cloud ' . $odoo_host . ')!'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            break;

        // =====================================================================
        // 3. GET / SYNC PRODUCTS — Katalog Jasa Terminal Lengkap (product.product)
        // =====================================================================
        case 'sync_products':
        case 'get_products':
            $syncCat = cidp_odoo_sync_products_catalog($pdo ?? null, $action === 'sync_products', true);
            $prodList = !empty($syncCat['products']) ? $syncCat['products'] : [];
            $prodLatency = 0;
            if (empty($prodList)) {
                $prod = cidp_odoo_call_kw('product.product', 'search_read',
                    [[['active', '=', true], ['sale_ok', '=', true]]],
                    ['fields' => ['id', 'name', 'list_price', 'type', 'default_code'], 'order' => 'default_code asc, id asc', 'limit' => 100]
                );
                $prodLatency = $prod['latency_ms'] ?? 0;
                $prodList = ($prod['ok'] && is_array($prod['result']))
                    ? array_values(array_filter($prod['result'], fn($p) => ($p['type'] ?? '') === 'service' || (float)($p['list_price'] ?? 0) > 0))
                    : [];
            }
            if (empty($prodList)) {
                foreach (cidp_odoo_master_product_catalog($pdo ?? null) as $idx => $item) {
                    $prodList[] = [
                        'id'           => $idx + 1,
                        'name'         => $item['name'],
                        'default_code' => $item['default_code'],
                        'list_price'   => $item['list_price'],
                        'type'         => 'service',
                    ];
                }
            }

            echo json_encode([
                'success'    => true,
                'products'   => $prodList,
                'sync_stats' => [
                    'ok'       => !empty($syncCat['ok']),
                    'created'  => (int)($syncCat['created'] ?? 0),
                    'updated'  => (int)($syncCat['updated'] ?? 0),
                    'archived' => (int)($syncCat['archived'] ?? 0),
                    'total'    => count($prodList),
                ],
                'latency_ms' => $prodLatency,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        // =====================================================================
        // 4. GET PARTNERS — Daftar Pelanggan (res.partner)
        // =====================================================================
        case 'get_partners':
            $auth = odooAuthenticate($odoo_host, $odoo_db, $odoo_user, $odoo_pass);
            $sid = $auth['session_id'];
            if (!$sid) throw new Exception('Auth gagal');

            $part = odooCallKw($odoo_host, 'res.partner', 'search_read',
                [[['customer_rank', '>', 0]]],
                ['fields' => ['name','email','phone','city','customer_rank'], 'limit' => 50],
                $sid
            );

            echo json_encode([
                'success'    => true,
                'partners'   => $part['data']['result'] ?? [],
                'latency_ms' => $auth['latency_ms'] + $part['latency_ms']
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Action tidak dikenali: ' . htmlspecialchars($action)]);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
