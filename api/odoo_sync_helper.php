<?php
/**
 * =============================================================================
 * FILE: api/odoo_sync_helper.php
 * FUNGSI: Engine Sinkronisasi 2-Arah Otomatis CIDP YMS <-> Odoo ERP (account.move)
 *        - YMS -> Odoo: Auto-push faktur baru/perubahan nominal & pelunasan otomatis
 *        - Odoo -> YMS: Auto-pull faktur & status pelunasan dari Odoo ke billing_invoices
 *        - Resilient Queue: Gagal kirim masuk status FAILED + integration_dlq untuk Retry
 * =============================================================================
 */

require_once __DIR__ . '/../config/app.php';

if (!function_exists('cidp_humanize_integration_error')) {
    function cidp_humanize_integration_error(string $raw): string {
        $r = trim($raw);
        if ($r === '') return 'Tidak ada keterangan kesalahan.';
        $low = strtolower($r);
        if (strpos($low, 'credentials') !== false || strpos($low, 'odoo_user') !== false || strpos($low, 'odoo_pass') !== false) {
            return 'Kredensial Odoo (ODOO_USER / ODOO_PASS) belum dikonfigurasi di config/local.env.php server.';
        }
        if (strpos($low, 'access denied') !== false || strpos($low, 'wrong login') !== false) {
            return 'Username atau password Odoo ditolak oleh server Odoo SaaS.';
        }
        if (strpos($low, '401') !== false || strpos($low, 'hmac') !== false || strpos($low, 'signature') !== false || strpos($low, 'tamper') !== false) {
            return 'Tanda tangan keamanan (HMAC / Token) tidak cocok atau kedaluwarsa — minta token ulang lalu coba ulang.';
        }
        if (strpos($low, '403') !== false || strpos($low, 'scope') !== false) {
            return 'Perangkat API tidak memiliki izin scope yang sesuai untuk jenis transaksi ini.';
        }
        if (strpos($low, 'timed out') !== false || strpos($low, 'timeout') !== false || strpos($low, '504') !== false) {
            return 'Koneksi ke server eksternal melebihi batas waktu (timeout) — aman dicoba ulang.';
        }
        if (strpos($low, 'could not resolve host') !== false || strpos($low, 'connection refused') !== false || strpos($low, 'failed to connect') !== false) {
            return 'Koneksi jaringan keluar ke server tujuan ditolak atau diblokir oleh firewall hosting.';
        }
        if (strpos($low, 'bcp') !== false || strpos($low, 'offline') !== false || strpos($low, 'surge') !== false) {
            return 'Ditampung sementara di Edge Buffer saat mode BCP offline atau lonjakan trafik.';
        }
        return $r;
    }
}

if (!function_exists('cidp_odoo_config')) {
    function cidp_odoo_config(): array {
        $host = defined('ODOO_DEFAULT_HOST') && ODOO_DEFAULT_HOST !== '' ? rtrim(ODOO_DEFAULT_HOST, '/') : 'https://conclusion-intermodal-dry-port.odoo.com';
        $db   = defined('ODOO_DEFAULT_DB') && ODOO_DEFAULT_DB !== ''     ? ODOO_DEFAULT_DB : 'conclusion-intermodal-dry-port';
        $user = defined('ODOO_DEFAULT_USER') ? (string)ODOO_DEFAULT_USER : '';
        $pass = defined('ODOO_DEFAULT_PASS') ? (string)ODOO_DEFAULT_PASS : '';
        return ['host' => $host, 'db' => $db, 'user' => $user, 'pass' => $pass];
    }
}

if (!function_exists('cidp_ensure_odoo_billing_schema')) {
    function cidp_ensure_odoo_billing_schema(PDO $pdo, bool $force = false): void {
        static $done = false;
        if (!$force && $done) return;
        $stamp = rtrim(sys_get_temp_dir(), '/\\') . '/cidp_odoo_schema_v2_' . md5(__DIR__) . '.flag';
        if (!$force && is_file($stamp) && (time() - (int)@filemtime($stamp)) < 600) {
            $done = true;
            return;
        }
        $done = true;
        $cols = [
            'odoo_move_id'      => 'INT NULL DEFAULT NULL',
            'odoo_move_name'    => 'VARCHAR(80) NULL DEFAULT NULL',
            'odoo_sync_status'  => "VARCHAR(30) NOT NULL DEFAULT 'PENDING_SYNC'",
            'odoo_last_sync_at' => 'DATETIME NULL DEFAULT NULL',
            'odoo_last_error'   => 'VARCHAR(255) NULL DEFAULT NULL',
        ];
        try {
            $existing = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `billing_invoices`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $existing[$r['Field']] = true;
            }
            foreach ($cols as $col => $def) {
                if (!isset($existing[$col])) {
                    $pdo->exec("ALTER TABLE `billing_invoices` ADD COLUMN `{$col}` {$def}");
                }
            }
            @file_put_contents($stamp, (string)time());
        } catch (Throwable $e) {
            // Abaikan jika tabel belum siap
        }
    }
}

if (!function_exists('cidp_odoo_get_sync_meta')) {
    function cidp_odoo_get_sync_meta(): array {
        $file = dirname(__DIR__) . '/cache/odoo_sync_meta.json';
        if (file_exists($file)) {
            $d = @json_decode((string)@file_get_contents($file), true);
            if (is_array($d)) return $d;
        }
        return [
            'last_sync_at'   => null,
            'last_sync_ts'   => 0,
            'status'         => 'UNKNOWN',
            'latency_ms'     => 0,
            'last_error'     => '',
            'pushed_count'   => 0,
            'pulled_count'   => 0,
        ];
    }
}

if (!function_exists('cidp_odoo_save_sync_meta')) {
    function cidp_odoo_save_sync_meta(array $meta): void {
        $dir = dirname(__DIR__) . '/cache';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents($dir . '/odoo_sync_meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

if (!function_exists('cidp_odoo_rpc_post')) {
    function cidp_odoo_rpc_post(string $url, array $payload, string $cookies = '', int $timeout = 5): array {
        $json = json_encode($payload);
        $start = microtime(true);
        $resp = false;
        $session_id = '';
        $http_code = 0;
        $err = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $hdrs = ['Content-Type: application/json', 'User-Agent: CIDP-YMS-Gateway/2.5'];
            if ($cookies !== '') $hdrs[] = 'Cookie: ' . $cookies;
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $json,
                CURLOPT_HTTPHEADER     => $hdrs,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER         => true,
                CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $raw = curl_exec($ch);
            $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            if ($raw === false) {
                $err = curl_error($ch) ?: 'cURL gagal menghubungi Odoo';
            } else {
                $rawHdr = substr($raw, 0, $hdrSize);
                $resp   = substr($raw, $hdrSize);
                if (preg_match('/^Set-Cookie:\s*session_id=([^;\r\n]+)/im', $rawHdr, $m)) {
                    $session_id = $m[1];
                }
            }
            curl_close($ch);
        } else {
            $hdr = "Content-Type: application/json\r\nUser-Agent: CIDP-YMS-Gateway/2.5\r\n"
                 . ($cookies !== '' ? "Cookie: {$cookies}\r\n" : '');
            $ctx = stream_context_create([
                'http' => ['method' => 'POST', 'header' => $hdr, 'content' => $json, 'timeout' => $timeout, 'ignore_errors' => true],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            if ($resp === false) {
                $e = error_get_last();
                $err = $e['message'] ?? 'file_get_contents gagal menghubungi Odoo';
            }
            if (isset($http_response_header)) {
                foreach ($http_response_header as $h) {
                    if (preg_match('/^HTTP\/\S+\s+(\d+)/i', $h, $hm)) $http_code = (int)$hm[1];
                    if (preg_match('/^Set-Cookie:\s*session_id=([^;]+)/i', $h, $m)) $session_id = $m[1];
                }
            }
        }

        $ms = round((microtime(true) - $start) * 1000, 2);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if ($err === '' && isset($decoded['error']['data']['message'])) {
            $err = (string)$decoded['error']['data']['message'];
        } elseif ($err === '' && isset($decoded['error']['message'])) {
            $err = (string)$decoded['error']['message'];
        }

        return [
            'latency_ms'      => $ms,
            'http_code'       => $http_code,
            'transport_error' => $err,
            'data'            => $decoded,
            'session_id'      => $session_id,
        ];
    }
}

if (!function_exists('cidp_odoo_auth')) {
    function cidp_odoo_auth(bool $forceFresh = false): array {
        static $memSid = '';
        static $memUid = 0;

        $cfg = cidp_odoo_config();
        if ($cfg['user'] === '' || $cfg['pass'] === '') {
            return ['ok' => false, 'sid' => '', 'uid' => 0, 'latency_ms' => 0, 'error' => 'Kredensial Odoo (ODOO_USER / ODOO_PASS) belum diisi di config/local.env.php.'];
        }

        if (!$forceFresh && $memSid !== '') {
            return ['ok' => true, 'sid' => $memSid, 'uid' => $memUid, 'latency_ms' => 0, 'error' => ''];
        }

        $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/cidp_odoo_sess_' . md5($cfg['host'] . '|' . $cfg['user']) . '.json';
        if (!$forceFresh && file_exists($cacheFile)) {
            $c = @json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($c) && !empty($c['sid']) && (time() - (int)($c['ts'] ?? 0)) < 600) {
                $memSid = (string)$c['sid'];
                $memUid = (int)($c['uid'] ?? 2);
                return ['ok' => true, 'sid' => $memSid, 'uid' => $memUid, 'latency_ms' => 0, 'error' => ''];
            }
        }

        $res = cidp_odoo_rpc_post($cfg['host'] . '/web/session/authenticate', [
            'jsonrpc' => '2.0',
            'method'  => 'call',
            'params'  => ['db' => $cfg['db'], 'login' => $cfg['user'], 'password' => $cfg['pass']],
            'id'      => 1,
        ], '', 6);

        $uid = (int)($res['data']['result']['uid'] ?? 0);
        $sid = (string)($res['session_id'] ?? '');
        if ($uid > 0 && $sid !== '') {
            $memSid = $sid;
            $memUid = $uid;
            @file_put_contents($cacheFile, json_encode(['sid' => $sid, 'uid' => $uid, 'ts' => time()]));
            return ['ok' => true, 'sid' => $sid, 'uid' => $uid, 'latency_ms' => $res['latency_ms'], 'error' => ''];
        }

        $err = $res['transport_error'] ?: 'Autentikasi ke server Odoo gagal (periksa login atau koneksi hosting).';
        return ['ok' => false, 'sid' => '', 'uid' => 0, 'latency_ms' => $res['latency_ms'], 'error' => cidp_humanize_integration_error($err)];
    }
}

if (!function_exists('cidp_odoo_call_kw')) {
    function cidp_odoo_call_kw(string $model, string $method, array $args, array $kwargs = [], int $timeout = 6): array {
        $cfg = cidp_odoo_config();
        $auth = cidp_odoo_auth(false);
        if (!$auth['ok']) return ['ok' => false, 'result' => null, 'latency_ms' => $auth['latency_ms'], 'error' => $auth['error']];

        $payload = [
            'jsonrpc' => '2.0',
            'method'  => 'call',
            'params'  => [
                'model'  => $model,
                'method' => $method,
                'args'   => $args,
                'kwargs' => empty($kwargs) ? new stdClass() : $kwargs,
            ],
            'id'      => rand(100, 99999),
        ];

        $res = cidp_odoo_rpc_post($cfg['host'] . "/web/dataset/call_kw/{$model}/{$method}", $payload, 'session_id=' . $auth['sid'], $timeout);

        // Jika session Odoo kedaluwarsa, refresh sekali
        if (!empty($res['data']['error']) && stripos(json_encode($res['data']['error']), 'session') !== false) {
            $auth = cidp_odoo_auth(true);
            if ($auth['ok']) {
                $res = cidp_odoo_rpc_post($cfg['host'] . "/web/dataset/call_kw/{$model}/{$method}", $payload, 'session_id=' . $auth['sid'], $timeout);
            }
        }

        if ($res['transport_error'] !== '' || isset($res['data']['error'])) {
            return [
                'ok'         => false,
                'result'     => null,
                'latency_ms' => $res['latency_ms'],
                'error'      => cidp_humanize_integration_error($res['transport_error'] ?: 'RPC Odoo gagal'),
            ];
        }

        return [
            'ok'         => true,
            'result'     => $res['data']['result'] ?? null,
            'latency_ms' => $res['latency_ms'],
            'error'      => '',
        ];
    }
}

if (!function_exists('cidp_odoo_find_or_create_partner')) {
    function cidp_odoo_find_or_create_partner(string $customerName): ?int {
        $name = trim($customerName) !== '' ? trim($customerName) : 'Customer Terminal CIDP';
        $sr = cidp_odoo_call_kw('res.partner', 'search_read', [[['name', 'ilike', $name]]], ['fields' => ['id', 'name'], 'limit' => 1]);
        if ($sr['ok'] && !empty($sr['result'][0]['id'])) {
            return (int)$sr['result'][0]['id'];
        }
        $cr = cidp_odoo_call_kw('res.partner', 'create', [[['name' => $name, 'customer_rank' => 1]]]);
        if ($cr['ok']) {
            if (is_array($cr['result']) && !empty($cr['result'][0])) return (int)$cr['result'][0];
            if (is_numeric($cr['result'])) return (int)$cr['result'];
        }
        return null;
    }
}

if (!function_exists('cidp_odoo_master_product_catalog')) {
    /**
     * Katalog Master Produk Jasa Odoo CIDP (SSoT antara billing_tariffs YMS & product.template Odoo).
     * Mengembalikan daftar SKU layanan standar beserta harga, badge aturan, dan alias pencocokan.
     */
    function cidp_odoo_master_product_catalog(?PDO $pdo = null): array {
        $tariffPrices = [];
        if ($pdo instanceof PDO) {
            try {
                foreach ($pdo->query("SELECT tariff_code, rate_20ft, rate_40ft FROM billing_tariffs")->fetchAll(PDO::FETCH_ASSOC) as $tf) {
                    $tariffPrices[(string)$tf['tariff_code']] = [
                        '20' => (float)$tf['rate_20ft'],
                        '40' => (float)$tf['rate_40ft'],
                    ];
                }
            } catch (Throwable $e) {}
        }

        $p = static function (string $code, string $sizeKey, float $fallback) use ($tariffPrices): float {
            $v = (float)($tariffPrices[$code][$sizeKey] ?? 0);
            return $v > 0 ? $v : $fallback;
        };

        return [
            [
                'default_code' => 'SRV-GATE-IN',
                'name'         => 'Jasa Gate-In Terminal',
                'list_price'   => $p('GATE_IN_PASS', '20', 50000.0),
                'badge'        => 'AUTO-PAID SAAT GATE-IN (OUT RP 0)',
                'description'  => 'Biaya akses masuk gerbang otomatis (e-Gate Pass Inbound CIDP) — otomatis lunas saat Gate-In; Gate-Out Rp 0.',
                'aliases'      => ['Gate In', 'Jasa Gate-In Terminal'],
            ],
            [
                'default_code' => 'SRV-LOLO-20',
                'name'         => 'Jasa Lift-Off Peti Kemas 20ft',
                'list_price'   => $p('LOLO_HANDLING', '20', 275000.0),
                'badge'        => 'HANDLING LOLO 20FT',
                'description'  => 'Jasa angkat muat/bongkar (Lift-On / Lift-Off) peti kemas ukuran 20ft di yard terminal CIDP.',
                'aliases'      => ['Jasa Lift-Off Peti Kemas 20ft', 'Jasa Lift-On / Lift-Off Peti Kemas 20ft'],
            ],
            [
                'default_code' => 'SRV-LOLO-40',
                'name'         => 'Jasa Lift-Off Peti Kemas 40ft',
                'list_price'   => $p('LOLO_HANDLING', '40', 425000.0),
                'badge'        => 'HANDLING LOLO 40FT',
                'description'  => 'Jasa angkat muat/bongkar (Lift-On / Lift-Off) peti kemas ukuran 40ft/HC di yard terminal CIDP.',
                'aliases'      => ['Jasa Lift-Off Peti Kemas 40ft', 'Jasa Lift-On / Lift-Off Peti Kemas 40ft'],
            ],
            [
                'default_code' => 'SRV-STORAGE-DAY',
                'name'         => 'Penumpukan Yard / Storage (Per Hari > Free)',
                'list_price'   => $p('YARD_STORAGE', '40', 75000.0),
                'badge'        => 'SEWA PENUMPUKAN (>FREE)',
                'description'  => 'Sewa lapangan penumpukan kontainer melewati masa bebas penumpukan (Free Time 5 hari).',
                'aliases'      => ['SRV-STORAGE-DAY', 'Penumpukan Yard (Masa I s/d Masa II)', 'Penumpukan Yard / Storage (Per Hari > Free)'],
            ],
            [
                'default_code' => 'SRV-REEFER-DAY',
                'name'         => 'Listrik 380V & Monitoring Reefer Cold Chain',
                'list_price'   => 450000.0,
                'badge'        => 'LISTRIK REEFER 380V',
                'description'  => 'Suplai daya listrik 380V, plug-in socket, dan pemantauan suhu real-time kontainer Reefer.',
                'aliases'      => ['SRV-REEFER-DAY', 'Listrik 380V & Monitoring Reefer Cold Chain'],
            ],
            [
                'default_code' => 'SRV-CLEANING',
                'name'         => 'Pencucian & Deodorizing Kontainer Kosong (Cleaning EIR)',
                'list_price'   => $p('EMPTY_CLEANING', '40', 350000.0),
                'badge'        => 'EMPTY CLEANING (EIR)',
                'description'  => 'Pencucian interior, sweeping, steam wash, dan deodorizing kontainer kosong standar IICL-6.',
                'aliases'      => ['Pencucian & Deodorizing Kontainer Kosong (Cleaning EIR)', 'Jasa Cleaning Kontainer Kosong', 'Cleaning & Deodorizing Kontainer'],
            ],
            [
                'default_code' => 'SRV-REPAIR-EOR',
                'name'         => 'Perbaikan Struktur Kontainer Kosong (Repair EIR/EOR)',
                'list_price'   => 850000.0,
                'badge'        => 'EMPTY REPAIR (EOR)',
                'description'  => 'Perbaikan struktur rangka/dinding/pintu/lantai peti kemas kosong berdasarkan Estimate of Repair (EOR).',
                'aliases'      => ['Perbaikan Struktur Kontainer Kosong (Repair EIR/EOR)', 'Perbaikan Struktur Ringan/Sedang (EOR)'],
            ],
            [
                'default_code' => 'SRV-DEMURRAGE',
                'name'         => 'Demurrage Kontainer Isi Melewati Free Time',
                'list_price'   => $p('DEMURRAGE_IMPORT', '40', 550000.0),
                'badge'        => 'DEMURRAGE (>5 HARI)',
                'description'  => 'Denda penumpukan kontainer isi melebihi batas hari bebas (Free Time) di area terminal.',
                'aliases'      => ['Demurrage Kontainer Isi Melewati Free Time'],
            ],
            [
                'default_code' => 'SRV-DETENTION',
                'name'         => 'Detention Kontainer Kosong Melewati Free Time',
                'list_price'   => $p('DETENTION_BOX', '40', 475000.0),
                'badge'        => 'DETENTION EMPTY BOX',
                'description'  => 'Biaya keterlambatan pengembalian peti kemas kosong dari consignee ke depo melebihi masa bebas.',
                'aliases'      => ['Detention Kontainer Kosong Melewati Free Time', 'Detention Kontainer di Luar Melewati Free'],
            ],
            [
                'default_code' => 'SRV-RAIL-HAUL',
                'name'         => 'Angkutan Kereta Intermodal (CIDP <-> Priok)',
                'list_price'   => $p('RAIL_INTERMODAL', '40', 1850000.0),
                'badge'        => 'ANGKUTAN KERETA KA',
                'description'  => 'Layanan angkutan kereta api barang intermodal antara Cikarang Dry Port dan Pelabuhan Tanjung Priok.',
                'aliases'      => ['Angkutan Kereta Intermodal (CIDP <-> Priok)'],
            ],
            [
                'default_code' => 'SRV-RAIL-LOLO',
                'name'         => 'Lift-On / Lift-Off Muat & Bongkar Gerbong KA',
                'list_price'   => 375000.0,
                'badge'        => 'SIDING KERETA API',
                'description'  => 'Penanganan Reach Stacker / RTG untuk muat (Lift-On) dan bongkar (Lift-Off) gerbong datar KA di siding.',
                'aliases'      => ['Lift-On / Lift-Off Muat & Bongkar Gerbong KA'],
            ],
            [
                'default_code' => 'SRV-CFS-LCL',
                'name'         => 'Jasa Gudang CFS Stripping, Consolidation & Palet LCL',
                'list_price'   => 650000.0,
                'badge'        => 'GUDANG CFS / LCL',
                'description'  => 'Layanan gudang Container Freight Station (CFS): stripping/stuffing LCL, putaway palet SSCC, dan rampa.',
                'aliases'      => ['Jasa Gudang CFS Stripping, Consolidation & Palet LCL'],
            ],
            [
                'default_code' => 'SRV-CUSTOMS-SPJM',
                'name'         => 'Pemeriksaan Fisik Bea Cukai (Behandle SPJM)',
                'list_price'   => 350000.0,
                'badge'        => 'BEHANDLE / KARANTINA',
                'description'  => 'Penanganan pembongkaran dan penyiapan kontainer jalur merah untuk pemeriksaan fisik Bea Cukai (SPJM).',
                'aliases'      => ['Pemeriksaan Fisik Bea Cukai (Behandle SPJM)'],
            ],
            [
                'default_code' => 'SRV-SHIFTING-YARD',
                'name'         => 'Relokasi / Shifting & Handling Alat Berat Yard',
                'list_price'   => 250000.0,
                'badge'        => 'SHIFTING / REPOSISI',
                'description'  => 'Biaya relokasi blok penumpukan, shifting lapangan, dan pergerakan alat berat internal terminal.',
                'aliases'      => ['Relokasi / Shifting & Handling Alat Berat Yard'],
            ],
        ];
    }
}

if (!function_exists('cidp_odoo_resolve_sku_for_invoice')) {
    /**
     * Petakan kategori invoice + deskripsi layanan YMS ke default_code produk Odoo yang tepat.
     */
    function cidp_odoo_resolve_sku_for_invoice(string $invoiceCategory, string $serviceDesc = '', float $amount = 0.0): string {
        $cat = strtoupper(trim($invoiceCategory));
        $low = strtolower(trim($serviceDesc));

        if ($cat === 'GATE_IN_PASS' || strpos($low, 'gate-in') !== false || strpos($low, 'gate in') !== false || strpos($low, 'srv-gate-in') !== false) {
            return 'SRV-GATE-IN';
        }
        if ($cat === 'REEFER_MONITORING' || strpos($low, 'reefer') !== false || strpos($low, 'plug-in') !== false || strpos($low, 'electricity') !== false || strpos($low, 'kwh') !== false || strpos($low, 'cold chain') !== false) {
            return 'SRV-REEFER-DAY';
        }

        // Bedakan secara akurat antara Cleaning EIR vs Structural Repair EOR vs Detention
        if (strpos($low, 'structural_repair') !== false || strpos($low, 'cleaning_and_repair') !== false || strpos($low, 'perbaikan struktur') !== false) {
            return 'SRV-REPAIR-EOR';
        }
        if (strpos($low, 'cleaning') !== false || strpos($low, 'pencucian') !== false || strpos($low, 'cuci') !== false || strpos($low, 'deodoriz') !== false) {
            return 'SRV-CLEANING';
        }
        if (strpos($low, 'detention') !== false) {
            return 'SRV-DETENTION';
        }
        if (strpos($low, 'repair') !== false || strpos($low, 'perbaikan') !== false || strpos($low, 'eor') !== false || $cat === 'DETENTION_AND_EOR') {
            return ($amount > 0 && $amount <= 450000.0 && strpos($low, 'repair') === false && strpos($low, 'perbaikan') === false)
                ? 'SRV-CLEANING'
                : 'SRV-REPAIR-EOR';
        }

        if ($cat === 'RAIL_HAULAGE' || $cat === 'EXPORT_INTERMODAL_CYCLE' || (strpos($low, 'angkutan kereta') !== false && strpos($low, 'gerbong') === false)) {
            return 'SRV-RAIL-HAUL';
        }
        if ($cat === 'RAIL_LOADING' || $cat === 'RAIL_UNLOADING' || strpos($low, 'gerbong') !== false || strpos($low, 'siding') !== false || strpos($low, 'rail loading') !== false || strpos($low, 'rail unloading') !== false) {
            return 'SRV-RAIL-LOLO';
        }
        if ($cat === 'CFS_HANDLING' || strpos($low, 'cfs') !== false || strpos($low, 'lcl') !== false || strpos($low, 'stripping') !== false || strpos($low, 'stuffing') !== false || strpos($low, 'putaway') !== false || strpos($low, 'palet') !== false) {
            return 'SRV-CFS-LCL';
        }
        if ($cat === 'DEMURRAGE' || strpos($low, 'overstay') !== false || (strpos($low, 'demurrage') !== false && strpos($low, 'sewa lapangan') === false && strpos($low, 'penumpukan') === false)) {
            return 'SRV-DEMURRAGE';
        }
        if ($cat === 'DEMURRAGE_STORAGE' || strpos($low, 'storage') !== false || strpos($low, 'penumpukan') !== false || strpos($low, 'sewa lapangan') !== false || strpos($low, 'stacking') !== false) {
            return 'SRV-STORAGE-DAY';
        }
        if ((strpos($low, 'behandle') !== false || strpos($low, 'spjm') !== false || strpos($low, 'karantina') !== false) && strpos($low, 'lift-off') === false && strpos($low, 'lift-on') === false) {
            return 'SRV-CUSTOMS-SPJM';
        }
        if (strpos($low, 'relokasi') !== false || strpos($low, 'shifting') !== false || strpos($low, 'alat berat') !== false || strpos($low, 'reposisi') !== false) {
            return 'SRV-SHIFTING-YARD';
        }

        if (strpos($low, '20') !== false) {
            return 'SRV-LOLO-20';
        }
        return 'SRV-LOLO-40';
    }
}

if (!function_exists('cidp_odoo_sync_products_catalog')) {
    /**
     * Sinkronkan seluruh Master Katalog Produk Jasa CIDP ke Odoo product.template/product.product
     * secara idempoten berdasarkan default_code sekaligus mengarsipkan produk duplikat.
     */
    function cidp_odoo_sync_products_catalog(?PDO $pdo = null, bool $force = false, bool $deduplicate = true): array {
        static $cached = null;
        if (!$force && is_array($cached) && !empty($cached['sku_map'])) {
            return $cached;
        }

        $cfg = cidp_odoo_config();
        if ($cfg['user'] === '' || $cfg['pass'] === '') {
            return ['ok' => false, 'skipped' => true, 'sku_map' => [], 'products' => [], 'error' => 'Kredensial Odoo belum dikonfigurasi.'];
        }

        $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/cidp_odoo_prod_catalog_v2_' . md5(__DIR__ . '|' . $cfg['host']) . '.json';
        if (!$force && is_file($cacheFile) && (time() - (int)@filemtime($cacheFile)) < 300) {
            $disk = @json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($disk) && !empty($disk['sku_map']) && count($disk['sku_map']) >= 10) {
                $cached = $disk;
                return $disk;
            }
        }

        $catalog = cidp_odoo_master_product_catalog($pdo);

        // 1. Ambil category 'Services' di product.category jika ada
        $serviceCatId = null;
        $catRes = cidp_odoo_call_kw('product.category', 'search_read', [
            ['|', ['name', '=', 'Services'], ['name', 'ilike', 'Service']]
        ], ['fields' => ['id', 'name'], 'limit' => 5]);
        if ($catRes['ok'] && !empty($catRes['result'][0]['id'])) {
            $serviceCatId = (int)$catRes['result'][0]['id'];
        }

        // 2. Baca seluruh product.template (termasuk arsip agar bisa reaktivasi & deteksi duplikat)
        $tmplRes = cidp_odoo_call_kw('product.template', 'search_read', [[]], [
            'fields'  => ['id', 'name', 'default_code', 'list_price', 'type', 'sale_ok', 'purchase_ok', 'active', 'categ_id', 'product_variant_id', 'product_variant_ids'],
            'order'   => 'id asc',
            'limit'   => 200,
            'context' => ['active_test' => false],
        ]);
        if (!$tmplRes['ok'] || !is_array($tmplRes['result'])) {
            return ['ok' => false, 'sku_map' => [], 'products' => [], 'error' => $tmplRes['error'] ?? 'Gagal membaca product.template Odoo.'];
        }

        $existing = $tmplRes['result'];
        $canonicalTmpls = []; // sku => ['tmpl_id' => int, 'prod_id' => int]
        $aliasToSku = [];
        $managedSkus = [];
        foreach ($catalog as $item) {
            $sku = $item['default_code'];
            $managedSkus[$sku] = true;
            $aliasToSku[strtolower($sku)] = $sku;
            $aliasToSku[strtolower($item['name'])] = $sku;
            foreach ($item['aliases'] as $al) {
                $aliasToSku[strtolower(trim($al))] = $sku;
            }
        }

        // Pilih 1 template kanonik untuk tiap SKU dalam katalog
        $created = 0;
        $updated = 0;
        $archived = 0;

        foreach ($catalog as $item) {
            $sku       = $item['default_code'];
            $wantName  = $item['name'];
            $wantPrice = round((float)$item['list_price'], 2);
            $aliasLow  = array_map(static fn($a) => strtolower(trim($a)), array_merge([$sku, $wantName], $item['aliases']));

            $match = null;
            // Prioritas 1: aktif + cocok default_code
            foreach ($existing as $row) {
                if (!empty($row['active']) && strtoupper(trim((string)($row['default_code'] ?? ''))) === $sku) {
                    $match = $row;
                    break;
                }
            }
            // Prioritas 2: aktif + cocok alias nama & type=service (hindari consu sale_ok=false bila ada opsi lebih baik)
            if (!$match) {
                foreach ($existing as $row) {
                    if (empty($row['active'])) continue;
                    $rowNm = strtolower(trim((string)($row['name'] ?? '')));
                    if (in_array($rowNm, $aliasLow, true) && ($row['type'] ?? '') === 'service') {
                        $match = $row;
                        break;
                    }
                }
            }
            // Prioritas 3: tidak aktif + cocok default_code / alias
            if (!$match) {
                foreach ($existing as $row) {
                    $rowCode = strtoupper(trim((string)($row['default_code'] ?? '')));
                    $rowNm   = strtolower(trim((string)($row['name'] ?? '')));
                    if ($rowCode === $sku || in_array($rowNm, $aliasLow, true)) {
                        $match = $row;
                        break;
                    }
                }
            }

            if ($match) {
                $tid = (int)$match['id'];
                $pid = 0;
                if (!empty($match['product_variant_ids'][0])) {
                    $pid = (int)$match['product_variant_ids'][0];
                } elseif (!empty($match['product_variant_id'][0])) {
                    $pid = (int)$match['product_variant_id'][0];
                }

                $needsWrite = (
                    trim((string)($match['name'] ?? '')) !== $wantName ||
                    strtoupper(trim((string)($match['default_code'] ?? ''))) !== $sku ||
                    abs((float)($match['list_price'] ?? 0) - $wantPrice) > 0.01 ||
                    ($match['type'] ?? '') !== 'service' ||
                    empty($match['sale_ok']) ||
                    !empty($match['purchase_ok']) ||
                    empty($match['active'])
                );
                if ($needsWrite) {
                    $vals = [
                        'name'             => $wantName,
                        'default_code'     => $sku,
                        'list_price'       => $wantPrice,
                        'type'             => 'service',
                        'sale_ok'          => true,
                        'purchase_ok'      => false,
                        'active'           => true,
                        'taxes_id'         => [[6, 0, []]],
                        'description_sale' => $item['description'],
                    ];
                    if ($serviceCatId) {
                        $vals['categ_id'] = $serviceCatId;
                    }
                    $wr = cidp_odoo_call_kw('product.template', 'write', [[$tid], $vals]);
                    if ($wr['ok']) $updated++;
                }
                $canonicalTmpls[$sku] = ['tmpl_id' => $tid, 'prod_id' => $pid > 0 ? $pid : $tid];
            } else {
                $vals = [
                    'name'             => $wantName,
                    'default_code'     => $sku,
                    'list_price'       => $wantPrice,
                    'type'             => 'service',
                    'sale_ok'          => true,
                    'purchase_ok'      => false,
                    'active'           => true,
                    'taxes_id'         => [[6, 0, []]],
                    'description_sale' => $item['description'],
                ];
                if ($serviceCatId) {
                    $vals['categ_id'] = $serviceCatId;
                }
                $cr = cidp_odoo_call_kw('product.template', 'create', [[$vals]]);
                if ($cr['ok']) {
                    $newTid = is_array($cr['result']) ? (int)($cr['result'][0] ?? 0) : (int)$cr['result'];
                    if ($newTid > 0) {
                        $created++;
                        $canonicalTmpls[$sku] = ['tmpl_id' => $newTid, 'prod_id' => 0];
                    }
                }
            }
        }

        // 3. Arsipkan duplikat untuk produk yang dikelola CIDP serta produk legacy Timbangan/VGM
        if ($deduplicate) {
            $keepIds = [];
            foreach ($canonicalTmpls as $info) {
                $keepIds[$info['tmpl_id']] = true;
            }
            $dupIds = [];
            foreach ($existing as $row) {
                $tid = (int)$row['id'];
                if (isset($keepIds[$tid])) continue;
                $code = strtoupper(trim((string)($row['default_code'] ?? '')));
                $nm   = strtolower(trim((string)($row['name'] ?? '')));
                $isManagedDup = isset($managedSkus[$code])
                    || isset($aliasToSku[$nm])
                    || strpos($nm, 'timbang') !== false
                    || strpos($nm, 'vgm') !== false;
                if ($isManagedDup && (!empty($row['active']) || $code !== '')) {
                    $dupIds[] = $tid;
                }
            }
            if (!empty($dupIds)) {
                $ar = cidp_odoo_call_kw('product.template', 'write', [$dupIds, [
                    'active'       => false,
                    'sale_ok'      => false,
                    'purchase_ok'  => false,
                    'default_code' => false,
                ]]);
                if ($ar['ok']) $archived = count($dupIds);
            }
        }

        // 4. Tarik ulang daftar product.product aktif (Penjualan) sebagai hasil final yang terjamin
        $prodRes = cidp_odoo_call_kw('product.product', 'search_read', [
            [['active', '=', true], ['sale_ok', '=', true]]
        ], [
            'fields' => ['id', 'name', 'default_code', 'list_price', 'type', 'product_tmpl_id'],
            'order'  => 'default_code asc, id asc',
            'limit'  => 100,
        ]);

        $skuMap = [];
        $products = ($prodRes['ok'] && is_array($prodRes['result'])) ? $prodRes['result'] : [];
        foreach ($products as $pr) {
            $code = strtoupper(trim((string)($pr['default_code'] ?? '')));
            $pid  = (int)($pr['id'] ?? 0);
            if ($code !== '' && $pid > 0 && !isset($skuMap[$code])) {
                $skuMap[$code] = $pid;
            }
        }
        // Pastikan varian terisi apabila default_code belum muncul di query
        foreach ($canonicalTmpls as $sku => $info) {
            if (!isset($skuMap[$sku]) && $info['prod_id'] > 0) {
                $skuMap[$sku] = (int)$info['prod_id'];
            }
        }

        $out = [
            'ok'       => !empty($skuMap),
            'sku_map'  => $skuMap,
            'products' => $products,
            'created'  => $created,
            'updated'  => $updated,
            'archived' => $archived,
        ];
        if (!empty($skuMap)) {
            $cached = $out;
            @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_UNICODE));
        }
        return $out;
    }
}

if (!function_exists('cidp_odoo_ensure_gate_in_product')) {
    /**
     * Pastikan katalog produk lengkap CIDP tersinkron ke Odoo dan kembalikan ID product.product SRV-GATE-IN.
     */
    function cidp_odoo_ensure_gate_in_product(?PDO $pdo = null): ?int {
        $sync = cidp_odoo_sync_products_catalog($pdo, false, true);
        $id = (int)($sync['sku_map']['SRV-GATE-IN'] ?? 0);
        return $id > 0 ? $id : null;
    }
}

if (!function_exists('cidp_odoo_resolve_product_id')) {
    /**
     * Petakan kategori tagihan YMS ke ID product.product di Odoo Cloud secara presisi.
     */
    function cidp_odoo_resolve_product_id(string $invoiceCategory, string $serviceDesc = '', ?PDO $pdo = null, float $amount = 0.0): ?int {
        $sync = cidp_odoo_sync_products_catalog($pdo, false, true);
        $skuMap = $sync['sku_map'] ?? [];
        if (empty($skuMap)) {
            return null;
        }
        $targetSku = cidp_odoo_resolve_sku_for_invoice($invoiceCategory, $serviceDesc, $amount);
        if (!empty($skuMap[$targetSku])) {
            return (int)$skuMap[$targetSku];
        }
        // Jika SKU baru belum ada di cache lokal, paksa sync ulang 1 kali
        $fresh = cidp_odoo_sync_products_catalog($pdo, true, true);
        $freshMap = $fresh['sku_map'] ?? [];
        if (!empty($freshMap[$targetSku])) {
            return (int)$freshMap[$targetSku];
        }
        return (int)($freshMap['SRV-LOLO-40'] ?? ($freshMap['SRV-LOLO-20'] ?? 0)) ?: null;
    }
}

if (!function_exists('cidp_odoo_queue_dlq_failure')) {
    function cidp_odoo_queue_dlq_failure(PDO $pdo, string $invoiceNumber, string $containerNo, string $reason): void {
        try {
            $evId = 'ODOO-SYNC-' . preg_replace('/[^A-Z0-9\-]/i', '', $invoiceNumber);
            $chk = $pdo->prepare("SELECT id FROM integration_dlq WHERE event_id = ? AND status IN ('BUFFERED','QUARANTINED') LIMIT 1");
            $chk->execute([$evId]);
            $id = (int)$chk->fetchColumn();
            $payload = json_encode(['invoice_number' => $invoiceNumber, 'container_number' => $containerNo], JSON_UNESCAPED_UNICODE);
            if ($id > 0) {
                $pdo->prepare("UPDATE integration_dlq SET reason = ?, retry_count = retry_count + 1 WHERE id = ?")
                    ->execute([$reason, $id]);
            } else {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, payload_json, reason, status, container_number, created_at)
                    VALUES (?, 'ODOO_INVOICE_SYNC', 'ODOO-ERP-BRIDGE', ?, ?, 'BUFFERED', ?, NOW())")
                    ->execute([$evId, $payload, $reason, $containerNo]);
            }
        } catch (Throwable $e) {}
    }
}

if (!function_exists('cidp_odoo_resolve_dlq_item')) {
    function cidp_odoo_resolve_dlq_item(PDO $pdo, string $invoiceNumber): void {
        try {
            $evId = 'ODOO-SYNC-' . preg_replace('/[^A-Z0-9\-]/i', '', $invoiceNumber);
            $pdo->prepare("UPDATE integration_dlq SET status = 'RESOLVED', resolution_action = 'ODOO_AUTO_SYNCED', resolution_notes = 'Faktur berhasil tersinkronisasi ke Odoo ERP.', resolved_at = NOW() WHERE event_id = ? AND status IN ('BUFFERED','QUARANTINED')")
                ->execute([$evId]);
        } catch (Throwable $e) {}
    }
}

if (!function_exists('cidp_odoo_push_invoice')) {
    /**
     * Dorong 1 invoice YMS ke Odoo (create/post account.move + register payment jika PAID)
     */
    function cidp_odoo_push_invoice(PDO $pdo, string $invoiceNumber): array {
        $cfg = cidp_odoo_config();
        if ($cfg['user'] === '' || $cfg['pass'] === '') {
            return ['ok' => false, 'skipped' => true, 'error' => 'Kredensial Odoo (ODOO_USER / ODOO_PASS) belum diisi di config/local.env.php.'];
        }
        cidp_ensure_odoo_billing_schema($pdo);

        $st = $pdo->prepare("SELECT * FROM billing_invoices WHERE invoice_number = ? LIMIT 1");
        $st->execute([$invoiceNumber]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            return ['ok' => false, 'error' => "Invoice {$invoiceNumber} tidak ditemukan."];
        }

        $totalAmt = round((float)($inv['total_amount'] ?? 0), 2);
        if ($totalAmt <= 0) {
            return ['ok' => false, 'error' => 'Nilai invoice 0, tidak perlu dikirim ke Odoo.'];
        }

        $partnerName = trim((string)($inv['billable_party'] ?? ($inv['customer_name'] ?? 'Consignee CIDP')));
        $containerNo = (string)($inv['container_number'] ?? '-');
        $serviceDesc = trim((string)($inv['service_type'] ?? ($inv['invoice_category'] ?? 'Jasa Terminal CIDP')));
        $isPaid      = strtoupper((string)($inv['payment_status'] ?? 'PENDING')) === 'PAID';

        try {
            // 1. Cek apakah account.move sudah ada di Odoo berdasarkan ref atau name
            $moveId = (int)($inv['odoo_move_id'] ?? 0);
            $moveRow = null;
            if ($moveId > 0) {
                $sr = cidp_odoo_call_kw('account.move', 'search_read', [[['id', '=', $moveId]]], ['fields' => ['id', 'name', 'state', 'payment_state', 'amount_total'], 'limit' => 1]);
                if ($sr['ok'] && !empty($sr['result'][0])) $moveRow = $sr['result'][0];
            }
            if (!$moveRow) {
                $sr2 = cidp_odoo_call_kw('account.move', 'search_read', [[['move_type', '=', 'out_invoice'], '|', ['ref', '=', $invoiceNumber], ['name', '=', $invoiceNumber]]], ['fields' => ['id', 'name', 'state', 'payment_state', 'amount_total'], 'limit' => 1]);
                if (!$sr2['ok']) {
                    throw new RuntimeException($sr2['error']);
                }
                if (!empty($sr2['result'][0])) $moveRow = $sr2['result'][0];
            }

            // 2. Jika belum ada di Odoo, buat baru account.move + post
            if (!$moveRow) {
                $partnerId = cidp_odoo_find_or_create_partner($partnerName);
                if (!$partnerId) {
                    throw new RuntimeException('Gagal membuat/menemukan Customer (res.partner) di Odoo.');
                }

                $invDate = substr((string)($inv['issued_at'] ?? ($inv['created_at'] ?? date('Y-m-d'))), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $invDate)) $invDate = date('Y-m-d');

                $odooProdId = cidp_odoo_resolve_product_id((string)($inv['invoice_category'] ?? ''), $serviceDesc, $pdo, $totalAmt);
                $lineVals = [
                    'name'       => "[{$containerNo}] {$serviceDesc}",
                    'quantity'   => 1.0,
                    'price_unit' => $totalAmt,
                    'tax_ids'    => [[6, 0, []]],
                ];
                if ($odooProdId && $odooProdId > 0) {
                    $lineVals['product_id'] = $odooProdId;
                }

                $createVals = [
                    'move_type'        => 'out_invoice',
                    'partner_id'       => $partnerId,
                    'ref'              => $invoiceNumber,
                    'invoice_origin'   => 'CIDP-YMS:' . $containerNo,
                    'invoice_date'     => $invDate,
                    'invoice_line_ids' => [[0, 0, $lineVals]],
                ];

                $cr = cidp_odoo_call_kw('account.move', 'create', [[$createVals]]);
                if (!$cr['ok']) {
                    throw new RuntimeException($cr['error']);
                }
                $newId = is_array($cr['result']) ? (int)($cr['result'][0] ?? 0) : (int)$cr['result'];
                if ($newId <= 0) {
                    throw new RuntimeException('Odoo tidak mengembalikan ID account.move.');
                }

                // Posting agar masuk status posted
                cidp_odoo_call_kw('account.move', 'action_post', [[$newId]]);
                $srNew = cidp_odoo_call_kw('account.move', 'search_read', [[['id', '=', $newId]]], ['fields' => ['id', 'name', 'state', 'payment_state', 'amount_total'], 'limit' => 1]);
                $moveRow = $srNew['result'][0] ?? ['id' => $newId, 'name' => $invoiceNumber, 'state' => 'posted', 'payment_state' => 'not_paid'];
            } else {
                // Pastikan ter-post jika masih draft dan lokal sudah PAID atau aktif
                if (($moveRow['state'] ?? '') === 'draft') {
                    cidp_odoo_call_kw('account.move', 'action_post', [[(int)$moveRow['id']]]);
                    $moveRow['state'] = 'posted';
                }
            }

            $moveId   = (int)$moveRow['id'];
            $moveName = (string)($moveRow['name'] ?? $invoiceNumber);
            $payState = (string)($moveRow['payment_state'] ?? 'not_paid');

            // 3. Jika lokal sudah PAID tetapi di Odoo belum paid/in_payment, register payment otomatis!
            if ($isPaid && !in_array($payState, ['paid', 'in_payment'], true)) {
                $bankRes = cidp_odoo_call_kw('account.journal', 'search_read', [[['type', 'in', ['bank', 'cash']]]], ['fields' => ['id', 'type'], 'limit' => 5]);
                $journalId = 0;
                if ($bankRes['ok'] && !empty($bankRes['result'])) {
                    foreach ($bankRes['result'] as $jr) {
                        if (($jr['type'] ?? '') === 'bank') { $journalId = (int)$jr['id']; break; }
                    }
                    if ($journalId === 0) $journalId = (int)$bankRes['result'][0]['id'];
                }

                $regVals = ['communication' => 'Pelunasan CIDP ' . $invoiceNumber];
                if ($journalId > 0) $regVals['journal_id'] = $journalId;

                $regCreate = cidp_odoo_call_kw(
                    'account.payment.register',
                    'create',
                    [[$regVals]],
                    ['context' => ['active_model' => 'account.move', 'active_ids' => [$moveId]]]
                );
                if ($regCreate['ok']) {
                    $wizId = is_array($regCreate['result']) ? (int)($regCreate['result'][0] ?? 0) : (int)$regCreate['result'];
                    if ($wizId > 0) {
                        cidp_odoo_call_kw(
                            'account.payment.register',
                            'action_create_payments',
                            [[$wizId]],
                            ['context' => ['active_model' => 'account.move', 'active_ids' => [$moveId]]]
                        );
                    }
                }
            }

            $pdo->prepare("UPDATE billing_invoices
                SET odoo_move_id = ?, odoo_move_name = ?, odoo_sync_status = 'SYNCED', odoo_last_sync_at = NOW(), odoo_last_error = NULL
                WHERE invoice_number = ?")->execute([$moveId, $moveName, $invoiceNumber]);
            cidp_odoo_resolve_dlq_item($pdo, $invoiceNumber);

            return ['ok' => true, 'odoo_move_id' => $moveId, 'odoo_move_name' => $moveName, 'error' => ''];
        } catch (Throwable $e) {
            $humanErr = cidp_humanize_integration_error($e->getMessage());
            $pdo->prepare("UPDATE billing_invoices SET odoo_sync_status = 'FAILED', odoo_last_error = ?, odoo_last_sync_at = NOW() WHERE invoice_number = ?")
                ->execute([mb_substr($humanErr, 0, 250), $invoiceNumber]);
            cidp_odoo_queue_dlq_failure($pdo, $invoiceNumber, $containerNo, $humanErr);
            return ['ok' => false, 'error' => $humanErr];
        }
    }
}

if (!function_exists('cidp_odoo_pull_invoices')) {
    /**
     * Tarik invoice & status pelunasan dari Odoo -> upsert ke billing_invoices lokal
     */
    function cidp_odoo_pull_invoices(PDO $pdo, int $limit = 30): array {
        cidp_ensure_odoo_billing_schema($pdo);

        $sr = cidp_odoo_call_kw('account.move', 'search_read', [
            [['move_type', '=', 'out_invoice'], ['state', 'in', ['draft', 'posted']]]
        ], [
            'fields' => ['id', 'name', 'ref', 'invoice_origin', 'partner_id', 'amount_total', 'amount_residual', 'state', 'payment_state', 'invoice_date', 'invoice_date_due'],
            'limit'  => $limit,
            'order'  => 'id desc',
        ]);

        if (!$sr['ok']) {
            return ['ok' => false, 'pulled' => 0, 'updated_paid' => 0, 'invoices' => [], 'error' => $sr['error']];
        }

        $moves = is_array($sr['result']) ? $sr['result'] : [];
        $pulled = 0;
        $updatedPaid = 0;

        foreach ($moves as $m) {
            $moveId   = (int)($m['id'] ?? 0);
            $moveName = trim((string)($m['name'] ?? ''));
            $ref      = trim((string)($m['ref'] ?? ''));
            $origin   = trim((string)($m['invoice_origin'] ?? ''));
            $partner  = is_array($m['partner_id'] ?? null) ? (string)($m['partner_id'][1] ?? 'Customer Odoo') : 'Customer Odoo';
            $total    = round((float)($m['amount_total'] ?? 0), 2);
            $odooPaid = in_array((string)($m['payment_state'] ?? ''), ['paid', 'in_payment'], true);
            $invDate  = !empty($m['invoice_date']) ? ($m['invoice_date'] . ' 08:00:00') : date('Y-m-d H:i:s');

            // Cari kecocokan invoice lokal berdasarkan odoo_move_id, ref, atau moveName
            $q = $pdo->prepare("SELECT * FROM billing_invoices WHERE odoo_move_id = ? OR invoice_number = ? OR invoice_number = ? LIMIT 1");
            $q->execute([$moveId, $ref !== '' ? $ref : '__NONE__', $moveName !== '' ? $moveName : '__NONE__']);
            $local = $q->fetch(PDO::FETCH_ASSOC);

            if ($local) {
                $localPaid = strtoupper((string)$local['payment_status']) === 'PAID';
                if ($odooPaid && !$localPaid) {
                    $pdo->prepare("UPDATE billing_invoices
                        SET payment_status = 'PAID', paid_at = NOW(), payment_method = 'Odoo ERP Settlement',
                            odoo_move_id = ?, odoo_move_name = ?, odoo_sync_status = 'SYNCED', odoo_last_sync_at = NOW(), odoo_last_error = NULL
                        WHERE id = ?")->execute([$moveId, $moveName, $local['id']]);
                    $updatedPaid++;
                    if (!empty($local['container_number']) && function_exists('cidp_recompute_container_holds')) {
                        cidp_recompute_container_holds($pdo, (string)$local['container_number']);
                    }
                    if (function_exists('cidp_record_event')) {
                        cidp_record_event($pdo, 'BILLING_PAID_FROM_ODOO', (string)$local['container_number'], [
                            'actor_role' => 'Odoo ERP Auto-Sync',
                            'notes' => "Pelunasan faktur {$local['invoice_number']} ({$moveName}) tersinkron otomatis dari Odoo ERP.",
                        ]);
                    }
                } else {
                    $pdo->prepare("UPDATE billing_invoices
                        SET odoo_move_id = ?, odoo_move_name = ?, odoo_sync_status = 'SYNCED', odoo_last_sync_at = NOW(), odoo_last_error = NULL
                        WHERE id = ?")->execute([$moveId, $moveName, $local['id']]);
                }
            } elseif ($moveName !== '' && $moveName !== '/') {
                // Invoice dibuat langsung di Odoo -> masukkan otomatis ke billing_invoices YMS!
                $invNumber = $ref !== '' ? $ref : $moveName;
                $cntrNo = 'ODOO-EXT';
                if (preg_match('/([A-Z]{4}\d{7})/i', $origin . ' ' . $ref, $cm)) {
                    $cntrNo = strtoupper($cm[1]);
                }
                $sub = round($total / 1.11, 2);
                $ppn = round($total - $sub, 2);
                $payStatus = $odooPaid ? 'PAID' : 'PENDING';
                try {
                    $pdo->prepare("INSERT INTO billing_invoices
                        (invoice_number, container_number, customer_name, billable_party, invoice_category, service_type, subtotal, tax_ppn, total_amount, payment_status, payment_method, paid_at, issued_at, created_at, odoo_move_id, odoo_move_name, odoo_sync_status, odoo_last_sync_at)
                        VALUES (?, ?, ?, ?, 'ODOO_ERP_INVOICE', 'Faktur Komersial Odoo ERP', ?, ?, ?, ?, 'Odoo ERP Cloud', ?, ?, ?, ?, ?, 'SYNCED', NOW())")
                        ->execute([$invNumber, $cntrNo, $partner, $partner, $sub, $ppn, $total, $payStatus, $odooPaid ? date('Y-m-d H:i:s') : null, $invDate, $invDate, $moveId, $moveName]);
                    $pulled++;
                } catch (Throwable $e) {
                    // Lewati jika bentrok UNIQUE invoice_number
                }
            }
        }

        return ['ok' => true, 'pulled' => $pulled, 'updated_paid' => $updatedPaid, 'invoices' => $moves, 'latency_ms' => $sr['latency_ms'], 'error' => ''];
    }
}

if (!function_exists('cidp_odoo_sync_pending_queue')) {
    /**
     * Sinkronisasi 2 arah penuh: Push invoice YMS yang belum SYNCED + Pull update dari Odoo
     */
    function cidp_odoo_sync_pending_queue(PDO $pdo, int $limit = 10): array {
        cidp_ensure_odoo_billing_schema($pdo);
        $start = microtime(true);

        // Pastikan seluruh katalog produk jasa YMS tersinkronisasi terlebih dahulu sebelum push faktur
        $prodSync = cidp_odoo_sync_products_catalog($pdo, false, true);

        // 1. Push invoice lokal yang belum SYNCED ke Odoo
        $pushed = 0;
        $failed = 0;
        $lastErr = '';

        $pending = $pdo->query("SELECT invoice_number FROM billing_invoices WHERE odoo_sync_status IN ('PENDING_SYNC','FAILED') ORDER BY id DESC LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($pending as $invNo) {
            $res = cidp_odoo_push_invoice($pdo, (string)$invNo);
            if ($res['ok']) {
                $pushed++;
            } else {
                $failed++;
                $lastErr = $res['error'] ?? '';
                if (stripos($lastErr, 'Kredensial') !== false || stripos($lastErr, 'firewall') !== false || stripos($lastErr, 'ditolak') !== false) {
                    break; // Jangan spam loop jika auth/koneksi global gagal
                }
            }
        }

        // 2. Pull invoice & pelunasan dari Odoo ke YMS
        $pull = cidp_odoo_pull_invoices($pdo, 30);
        if (!$pull['ok'] && $lastErr === '') {
            $lastErr = $pull['error'] ?? '';
        }

        $elapsed = round((microtime(true) - $start) * 1000, 2);
        $status = $pull['ok'] ? ($failed > 0 ? 'DEGRADED' : 'CONNECTED') : 'ERROR';
        cidp_odoo_save_sync_meta([
            'last_sync_at' => date('Y-m-d H:i:s'),
            'last_sync_ts' => time(),
            'status'       => $status,
            'latency_ms'   => $elapsed,
            'last_error'   => $lastErr,
            'pushed_count' => $pushed,
            'pulled_count' => (int)($pull['pulled'] ?? 0) + (int)($pull['updated_paid'] ?? 0),
        ]);

        return [
            'ok'           => $pull['ok'],
            'status'       => $status,
            'pushed'       => $pushed,
            'failed'       => $failed,
            'pulled'       => (int)($pull['pulled'] ?? 0),
            'updated_paid' => (int)($pull['updated_paid'] ?? 0),
            'invoices'     => $pull['invoices'] ?? [],
            'latency_ms'   => $elapsed,
            'error'        => $lastErr,
        ];
    }
}

if (!function_exists('cidp_odoo_auto_sync_if_stale')) {
    /**
     * Dipanggil otomatis saat membuka halaman Billing / Integrasi (throttled agar cepat)
     */
    function cidp_odoo_auto_sync_if_stale(PDO $pdo, int $ttlSeconds = 45): array {
        $cfg = cidp_odoo_config();
        $meta = cidp_odoo_get_sync_meta();
        if ($cfg['user'] === '' || $cfg['pass'] === '') {
            return ['ok' => false, 'skipped' => true, 'unconfigured' => true, 'cached' => true, 'meta' => $meta];
        }
        $age = time() - (int)($meta['last_sync_ts'] ?? 0);
        $hasPending = false;
        try {
            cidp_ensure_odoo_billing_schema($pdo);
            $hasPending = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE odoo_sync_status = 'PENDING_SYNC'")->fetchColumn() > 0;
        } catch (Throwable $e) {}

        if ($hasPending || $age >= $ttlSeconds) {
            return cidp_odoo_sync_pending_queue($pdo, 6);
        }
        return ['ok' => ($meta['status'] === 'CONNECTED'), 'cached' => true, 'meta' => $meta];
    }
}
