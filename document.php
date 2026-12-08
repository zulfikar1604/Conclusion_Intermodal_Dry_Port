<?php
// =============================================================================
// MODUL DEDIKASI PENCETAKAN & DESAIN DOKUMEN KERTAS RESMI (STANDALONE A4 VIEWER)
// File: document.php
// Proyek: Conclusion Intermodal Dry Port (CIDP 35 Hectares)
// PT Multi Terminal Indonesia (Pelindo Logistics) / ITL Trisakti
//
// Standar: Desain Kertas Resmi A4 Mandiri (Bukan Screenshot Web)
// Dilengkapi:
//   - Kop Surat Resmi (Corporate Letterhead & Garuda/Kemenkeu DJBC)
//   - Garis Ganda Pembatas Kop Surat
//   - Tabel Bergaris Rapi, Format Mata Uang & Angka Resmi
//   - Stempel Basah Digital Vektor (High-Res SVG)
//   - QR Code Verifikasi Keabsahan Integritas Dokumen
//   - Kolom Tanda Tangan Pejabat Berwenang
//   - Toolbar Pengendali Cetak (Hilang Otomatis Saat Dicetak ke Kertas / PDF)
// =============================================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/config/i18n.php';
require_once __DIR__ . '/api/gate_lanes_helper.php';

$allowed_types = ['invoice', 'gate_pass', 'sppb', 'cfs_tally', 'reefer_cert', 'ba_sop', 'eseal_bap'];
$type = trim($_GET['type'] ?? 'invoice');
if (!in_array($type, $allowed_types, true)) {
    $type = 'invoice';
}
$ref_id = trim($_GET['id'] ?? ($_GET['no'] ?? ($_GET['container'] ?? ($_GET['plate'] ?? ($_GET['job'] ?? ($_GET['ba'] ?? ''))))));
$from_page = preg_replace('/[^a-z0-9_-]/i', '', $_GET['from'] ?? '');
$auto_print = isset($_GET['autoprint']) && $_GET['autoprint'] == '1';
$doc_format = strtolower(trim($_GET['format'] ?? 'a4'));
if (!in_array($doc_format, ['a4', 'label'], true)) {
    $doc_format = 'a4';
}

$default_back_map = [
    'invoice'     => 'billing',
    'gate_pass'   => 'gate',
    'sppb'        => 'customs',
    'cfs_tally'   => 'cfs',
    'reefer_cert' => 'reefer',
    'ba_sop'      => 'integration',
    'eseal_bap'   => 'customs',
];
$back_page = $from_page ?: ($default_back_map[$type] ?? 'beranda');
$back_href = 'dashboard.php?page=' . rawurlencode($back_page);

// Format tanggal & nomor dokumen resmi berbahasa Indonesia
$doc_date = get_localized_date('id');
$doc_time = date('H:i:s') . ' WIB';

// =============================================================================
// 1. DATA FETCHING SESUAI TIPE DOKUMEN + DAFTAR PILIHAN REAL DATABASE
// =============================================================================

$doc_data = [];
$selector_items = [];
$selector_param = 'no';
$current_selector_val = '';

if ($type === 'invoice') {
    // 1. FAKTUR PENAGIHAN JASA KEPELABUHANAN (INVOICE)
    $selector_param = 'no';
    if (isset($pdo)) {
        try {
            $list_stmt = $pdo->query("SELECT invoice_number, container_number, customer_name, total_amount, payment_status FROM billing_invoices ORDER BY id DESC LIMIT 35");
            foreach ($list_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $amt = number_format((float)$row['total_amount'], 0, ',', '.');
                $selector_items[] = [
                    'val'   => $row['invoice_number'],
                    'label' => $row['invoice_number'] . ' • ' . $row['container_number'] . ' — ' . $row['customer_name'] . ' (Rp ' . $amt . ' | ' . strtoupper($row['payment_status'] ?? 'PENDING') . ')'
                ];
            }
        } catch (Exception $e) {}
    }

    $inv = null;
    if (!empty($ref_id) && isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM billing_invoices WHERE invoice_number = ? OR container_number = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$ref_id, $ref_id]);
            $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    if (!$inv && isset($pdo)) {
        try {
            $stmt = $pdo->query("SELECT * FROM billing_invoices ORDER BY id DESC LIMIT 1");
            $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    $c_num = $inv['container_number'] ?? 'MSKU9180379';
    $ctr_meta = null;
    if (isset($pdo) && !empty($c_num)) {
        try {
            $cs = $pdo->prepare("SELECT size_type, owner_company FROM containers WHERE container_number = ? LIMIT 1");
            $cs->execute([$c_num]);
            $ctr_meta = $cs->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    $cust = $inv['customer_name'] ?? ($ctr_meta['owner_company'] ?? 'PT Samudera Logistik Prima');
    $inv_no = $inv['invoice_number'] ?? ('INV-L-' . date('Ymd') . '-82df');
    $current_selector_val = $inv['invoice_number'] ?? $inv_no;
    $status = strtoupper($inv['payment_status'] ?? 'PENDING');
    $lolo = (float)($inv['lolo_amount'] ?? 200000);
    $storage = (float)($inv['storage_amount'] ?? 275000);
    $cfs = (float)($inv['cfs_amount'] ?? 0);
    $reefer = (float)($inv['reefer_power_amount'] ?? 0);
    $tot = (float)($inv['total_amount'] ?? ($lolo + $storage + $cfs + $reefer));

    $items = [];
    if ($lolo > 0) {
        $items[] = ['desc' => 'Jasa Lift-On / Lift-Off & Penanganan Terminal / Gate (HW-08)', 'qty' => 1, 'unit' => 'Paket', 'rate' => $lolo, 'amount' => $lolo];
    }
    if ($storage > 0) {
        $dwell = max(1, (int)($inv['dwell_days'] ?? 1));
        $items[] = ['desc' => 'Jasa Penumpukan Lapangan Container Yard (' . $dwell . ' Hari)', 'qty' => $dwell, 'unit' => 'Hari', 'rate' => $storage / $dwell, 'amount' => $storage];
    }
    if ($cfs > 0) {
        $items[] = ['desc' => 'Jasa Gudang CFS Stripping/Stuffing & Manajemen Palet SSCC-18', 'qty' => 1, 'unit' => 'Paket', 'rate' => $cfs, 'amount' => $cfs];
    }
    if ($reefer > 0) {
        $items[] = ['desc' => 'Jasa Kelistrikan & Pemantauan Reefer 380V (IoT LoRaWAN)', 'qty' => 1, 'unit' => 'Sesi', 'rate' => $reefer, 'amount' => $reefer];
    }
    $sum_items = $lolo + $storage + $cfs + $reefer;
    if ($tot <= 0) {
        $weigh = 75000.0;
        $tot = $sum_items + $weigh;
        $items[] = ['desc' => 'Jasa Penimbangan Kendaraan & SOLAS VGM 80 Ton (Load Cell HW-03)', 'qty' => 1, 'unit' => 'Truk', 'rate' => $weigh, 'amount' => $weigh];
    } elseif ($tot > $sum_items) {
        $extra = $tot - $sum_items;
        $svc = trim($inv['service_type'] ?? '');
        $desc = !empty($svc) && $sum_items == 0 ? $svc : 'Biaya Penimbangan VGM 80T / Administrasi EDI / Lainnya';
        $items[] = ['desc' => $desc, 'qty' => 1, 'unit' => 'Dokumen', 'rate' => $extra, 'amount' => $extra];
    }
    if (empty($items)) {
        $items[] = ['desc' => ($inv['service_type'] ?? 'Terminal Handling & Storage Service'), 'qty' => 1, 'unit' => 'Paket', 'rate' => $tot, 'amount' => $tot];
    }

    $ppn = round($tot * 0.11);
    $grand_total = $tot + $ppn + 10000; // Bea Meterai Digital Rp 10.000
    $inv_hash = abs(crc32($cust));
    $due_base = !empty($inv['created_at']) ? $inv['created_at'] : 'now';

    $doc_data = [
        'title' => 'FAKTUR PENAGIHAN JASA TERMINAL (INVOICE)',
        'doc_no' => $inv_no,
        'tax_serial' => '010.004-26.' . str_pad(substr((string)abs(crc32($inv_no)), 0, 8), 8, '0', STR_PAD_LEFT),
        'customer' => $cust,
        'customer_npwp' => '01.' . str_pad($inv_hash % 999, 3, '0', STR_PAD_LEFT) . '.' . str_pad(($inv_hash >> 3) % 999, 3, '0', STR_PAD_LEFT) . '.' . ($inv_hash % 9) . '-054.000',
        'customer_addr' => 'Kawasan Industri Cikarang / Jababeka Koridor Timur, Jawa Barat',
        'container_number' => $c_num,
        'size_type' => $ctr_meta['size_type'] ?? '40FT HIGH CUBE',
        'service_type' => $inv['service_type'] ?? 'Terminal Handling & Storage Service',
        'status' => $status,
        'due_date' => date('d F Y', strtotime($due_base . ' +14 days')),
        'items' => $items,
        'subtotal' => $tot,
        'ppn' => $ppn,
        'meterai' => 10000,
        'grand_total' => $grand_total,
        'terbilang' => terbilangRupiah($grand_total)
    ];

} elseif ($type === 'gate_pass') {
    // 2. SURAT JALAN & EQUIPMENT INTERCHANGE RECEIPT (EIR / GATE PASS)
    $selector_param = 'plate';
    if (isset($pdo)) {
        try {
            $list_stmt = $pdo->query("SELECT license_plate, container_number, driver_name, company, weight_gross, status FROM trucks ORDER BY (weight_gross > 0) DESC, (status IN ('in_yard','loading','weighed','gate_out')) DESC, id DESC LIMIT 40");
            foreach ($list_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $wt_lbl = ((float)$row['weight_gross'] > 0) ? number_format((float)$row['weight_gross'], 0, ',', '.') . ' kg' : 'Belum Timbang';
                $selector_items[] = [
                    'val'   => $row['license_plate'],
                    'label' => $row['license_plate'] . ' • ' . ($row['container_number'] ?: '-') . ' — ' . ($row['driver_name'] ?: 'Sopir') . ' (' . $wt_lbl . ')'
                ];
            }
        } catch (Exception $e) {}
    }

    $truk = null;
    $plate = trim($_GET['plate'] ?? ($_GET['container'] ?? ($_GET['id'] ?? '')));
    if (!empty($plate) && isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM trucks WHERE license_plate = ? OR container_number = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$plate, $plate]);
            $truk = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    if (!$truk && isset($pdo)) {
        try {
            $stmt = $pdo->query("SELECT * FROM trucks WHERE status != 'scheduled' ORDER BY (weight_gross > 0) DESC, (status IN ('in_yard','loading','weighed','gate_out')) DESC, id DESC LIMIT 1");
            $truk = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    $t_plate = $truk['license_plate'] ?? ($plate ?: 'B 2918 CKR');
    $c_num   = trim((string)($truk['container_number'] ?? ''));
    if ($c_num === '' && !empty($_GET['container'])) {
        $c_num = strtoupper(trim((string)$_GET['container']));
    }
    if ($c_num === '' && !empty($truk['destination']) && preg_match('/\b([A-Z]{4}\d{7})\b/i', (string)$truk['destination'], $mDestCn)) {
        $c_num = strtoupper($mDestCn[1]);
    }
    if ($c_num === '' && isset($pdo) && $t_plate !== '') {
        try {
            $stCnPa = $pdo->prepare("SELECT container_number FROM preadvice WHERE UPPER(truck_plate) = ? AND container_number <> '' ORDER BY (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, id DESC LIMIT 1");
            $stCnPa->execute([strtoupper($t_plate)]);
            $c_num = strtoupper(trim((string)($stCnPa->fetchColumn() ?: '')));
            if ($c_num === '') {
                $stCnEir = $pdo->prepare("SELECT container_number FROM gate_eir WHERE UPPER(truck_plate) = ? AND container_number NOT IN ('', '-', 'CHASSIS-KOSONG', 'CHASSIS KOSONG') ORDER BY id DESC LIMIT 1");
                $stCnEir->execute([strtoupper($t_plate)]);
                $c_num = strtoupper(trim((string)($stCnEir->fetchColumn() ?: '')));
            }
        } catch (Exception $e) {}
    }
    if ($c_num === '') {
        $c_num = 'MAEU9185181';
    }
    $current_selector_val = $t_plate;
    $driver = !empty($truk['driver_name']) ? $truk['driver_name'] : 'Zulfikar Jafarudin Fatah';
    $gross = (float)($truk['weight_gross'] ?? 0);
    $tare = (!empty($truk['weight_tare']) && (float)$truk['weight_tare'] > 0) ? (float)$truk['weight_tare'] : ($gross > 0 ? 12500.0 : 0.0);
    $net = max(0, $gross - $tare);

    $ctr_meta = null;
    if (isset($pdo) && !empty($c_num)) {
        try {
            $cs = $pdo->prepare("SELECT size_type, iso_code, seal_number, block, bay, row, tier FROM containers WHERE container_number = ? LIMIT 1");
            $cs->execute([$c_num]);
            $ctr_meta = $cs->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    $blk = !empty($ctr_meta['block']) ? $ctr_meta['block'] : ($truk['target_block'] ?? 'B');
    if (!empty($ctr_meta['bay'])) {
        $yard_slot = 'Blok ' . $blk . ' / Bay ' . str_pad((string)$ctr_meta['bay'], 2, '0', STR_PAD_LEFT) . ' - Row ' . str_pad((string)$ctr_meta['row'], 2, '0', STR_PAD_LEFT) . ' - Tier ' . str_pad((string)$ctr_meta['tier'], 2, '0', STR_PAD_LEFT);
    } elseif (in_array(strtoupper((string)$blk), ['OUTSIDE', 'GATE'], true)) {
        $yard_slot = strtoupper((string)$blk) . ' — Antrean / Gate Check-In';
    } else {
        $yard_slot = 'Blok ' . $blk . ' (Alokasi Yard Stacking)';
    }

    $p_hash = abs(crc32($t_plate));
    $size_lbl = !empty($ctr_meta['size_type']) ? $ctr_meta['size_type'] . (!empty($ctr_meta['iso_code']) ? ' (' . $ctr_meta['iso_code'] . ')' : '') : '40FT HIGH CUBE (45G1)';

    $pg_row = null;
    if (isset($pdo)) {
        try {
            $tPltUpper = strtoupper($t_plate);
            $cNumUpper = strtoupper($c_num);
            $isActTrkDoc = isset($truk['status']) && in_array($truk['status'], ['at_gate', 'in_yard', 'loading', 'queuing'], true);
            if ($tPltUpper !== '') {
                $stPgP = $pdo->prepare("SELECT pre_gate_code, cycle_no, gate_scan_locked FROM preadvice WHERE UPPER(truck_plate) = ? ORDER BY (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, (status = 'ARRIVED') DESC, cycle_no DESC, id DESC LIMIT 1");
                $stPgP->execute([$tPltUpper]);
                $pg_row = $stPgP->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$pg_row && $cNumUpper !== '') {
                $stPg = $pdo->prepare("SELECT pre_gate_code, cycle_no, gate_scan_locked, status, gate_out_completed_at FROM preadvice WHERE UPPER(container_number) = ? " . ($isActTrkDoc ? "AND status = 'ARRIVED' AND gate_out_completed_at IS NULL " : '') . "ORDER BY (status = 'ARRIVED' AND gate_out_completed_at IS NULL) DESC, cycle_no DESC, id DESC LIMIT 1");
                $stPg->execute([$cNumUpper]);
                $pg_row = $stPg->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        } catch (Exception $e) {}
    }

    $gate_cat = cidp_gate_lane_catalog();
    $is_gate_out_doc = (($truk['status'] ?? '') === 'gate_out' || !empty($truk['gate_out_lane']));
    $lane_dir = $is_gate_out_doc ? 'OUT' : 'IN';
    $lane_raw = $is_gate_out_doc ? ($truk['gate_out_lane'] ?? '') : ($truk['gate_lane'] ?? (($truk['job_type'] ?? '') === 'pick_up' ? 'IN-04' : 'IN-01'));
    $lane_code = cidp_normalize_gate_lane($lane_raw, $lane_dir);
    $lane_label = $gate_cat[$lane_code]['name'] ?? $lane_code;

    $doc_data = [
        'title' => 'SURAT JALAN & TANDA TERIMA ALAT (GATE PASS / EIR)',
        'doc_no' => 'EIR-' . $lane_dir . '-' . date('Ymd') . '-' . str_pad(substr((string)$p_hash, 0, 4), 4, '0', STR_PAD_LEFT),
        'pre_gate_code' => $pg_row['pre_gate_code'] ?? $c_num,
        'cycle_no' => (int)($pg_row['cycle_no'] ?? 1),
        'gate_scan_locked' => (int)($pg_row['gate_scan_locked'] ?? 0),
        'transporter' => !empty($truk['company']) ? $truk['company'] : (!empty($truk['transporter']) ? $truk['transporter'] : 'PT Samudera Logistik Prima'),
        'license_plate' => $t_plate,
        'driver_name' => $driver,
        'driver_sim' => 'SIM B2 Umum #' . (900000 + ($p_hash % 99999)),
        'rfid_tid' => !empty($truk['rfid_tag']) ? $truk['rfid_tag'] : 'E28011700000020489110014',
        'container_number' => $c_num,
        'seal_number' => !empty($ctr_meta['seal_number']) ? $ctr_meta['seal_number'] : 'SL-CIDP-' . str_pad(substr((string)abs(crc32($c_num)), 0, 5), 5, '0', STR_PAD_LEFT),
        'size_type' => $size_lbl,
        'gate_lane' => $lane_label,
        'weight_gross' => $gross,
        'weight_tare' => $tare,
        'weight_net' => $net,
        'yard_slot' => $yard_slot,
        'equipment' => (strtoupper((string)$blk) === 'S' || strtoupper((string)$blk) === 'D') ? 'RMGC Rail Crane 01' : 'Reach Stacker RS-02',
        'vgm_cert' => ($gross > 0) ? ('VGM-SOLAS-' . date('Ymd') . '-OK') : 'MENUNGGU TIMBANG VGM',
        'condition' => 'BAIK / UTUH (CLEAN - NO APPARENT DAMAGE)'
    ];

} elseif ($type === 'sppb') {
    // 3. SURAT PERSETUJUAN PENGELUARAN BARANG (SPPB CEISA 4.0 DJBC)
    $selector_param = 'container';
    if (isset($pdo)) {
        try {
            $list_stmt = $pdo->query("SELECT container_number, owner_company, size_type, customs_status FROM containers ORDER BY (customs_status = 'SPPB_CLEARED') DESC, id DESC LIMIT 40");
            foreach ($list_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $selector_items[] = [
                    'val'   => $row['container_number'],
                    'label' => $row['container_number'] . ' • ' . ($row['owner_company'] ?: 'Importir') . ' (' . ($row['customs_status'] ?: 'CLEARANCE') . ')'
                ];
            }
        } catch (Exception $e) {}
    }

    $c_num = trim($_GET['container'] ?? ($_GET['id'] ?? ($_GET['no'] ?? '')));
    $ctr_db = null;
    if (isset($pdo)) {
        try {
            if (!empty($c_num)) {
                $stmt = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                $stmt->execute([$c_num]);
                $ctr_db = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$ctr_db) {
                $stmt = $pdo->query("SELECT * FROM containers ORDER BY (customs_status = 'SPPB_CLEARED') DESC, id DESC LIMIT 1");
                $ctr_db = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {}
    }

    $c_num = $ctr_db['container_number'] ?? ($c_num ?: 'MSKU7829104');
    $current_selector_val = $c_num;
    $c_hash = abs(crc32($c_num));
    $importer = !empty($ctr_db['owner_company']) ? $ctr_db['owner_company'] : 'PT Unilever Indonesia Tbk';
    $seal = !empty($ctr_db['seal_number']) ? $ctr_db['seal_number'] : ('DJBC-SEAL-' . str_pad((string)($c_hash % 90000 + 10000), 5, '0', STR_PAD_LEFT));
    $size = !empty($ctr_db['size_type']) ? $ctr_db['size_type'] : "40' High Cube";
    $commodity_raw = !empty($ctr_db['cargo_type']) ? strtoupper($ctr_db['cargo_type']) : 'GENERAL';
    $commodity = match ($commodity_raw) {
        'REEFER' => 'Kargo Berpendingin (Cold Chain Reefer - Temperature Controlled)',
        'DG'     => 'Kargo Bahan Kimia / Dangerous Goods (IMO Class)',
        'EMPTY'  => 'Peti Kemas Kosong (Empty Container Repositioning)',
        default  => (!empty($ctr_db['cargo_type']) ? $ctr_db['cargo_type'] . ' — General Container Cargo (Non-Lartas)' : 'Bahan Baku Industri & Kargo Kontainer Umum')
    };
    $cust_st = strtoupper($ctr_db['customs_status'] ?? 'SPPB_CLEARED');
    if ($cust_st === 'RED_LANE') {
        $channel = 'JALUR MERAH (PEMERIKSAAN FISIK & X-RAY ZONA 5)';
        $stamp_label = 'RED LANE';
        $ntpn_status = 'MENUNGGU LHP & BEHANDLE';
    } elseif ($cust_st === 'AWAITING_CLEARANCE') {
        $channel = 'PROSES PENELITIAN DOKUMEN CEISA 4.0';
        $stamp_label = 'IN CLEARANCE';
        $ntpn_status = 'VERIFIKASI BILLING PABEAN';
    } else {
        $channel = 'JALUR HIJAU (AUTOMATIC CLEARANCE CEISA 4.0)';
        $stamp_label = 'SPPB CLEARED';
        $ntpn_status = 'LUNAS (NTPN: ' . strtoupper(substr(md5($c_num), 0, 16)) . ')';
    }
    $pib_ts = !empty($ctr_db['gate_in_time']) ? strtotime($ctr_db['gate_in_time']) : (!empty($ctr_db['created_at']) ? strtotime($ctr_db['created_at']) : time());

    $doc_data = [
        'title' => 'SURAT PERSETUJUAN PENGELUARAN BARANG (SPPB)',
        'doc_no' => 'SPPB-' . str_pad((string)(100000 + ($c_hash % 899999)), 6, '0', STR_PAD_LEFT) . '/KPU.01/' . date('Y', $pib_ts),
        'pib_no' => '04' . str_pad((string)($c_hash % 9999), 4, '0', STR_PAD_LEFT) . '/KPU.01/' . date('Y', $pib_ts),
        'pib_date' => date('d-m-Y', $pib_ts),
        'pib_aju' => '000020-001234-' . date('Ymd', $pib_ts) . '-' . str_pad((string)($ctr_db['id'] ?? ($c_hash % 999)), 6, '0', STR_PAD_LEFT),
        'importer' => $importer,
        'importer_npwp' => '01.' . str_pad($c_hash % 999, 3, '0', STR_PAD_LEFT) . '.' . str_pad(($c_hash >> 2) % 999, 3, '0', STR_PAD_LEFT) . '.8-054.000',
        'importer_addr' => 'Kawasan Industri Cikarang / Jababeka / MM2100, Bekasi',
        'container_number' => $c_num,
        'size_type' => $size,
        'seal_number' => $seal,
        'commodity' => $commodity,
        'channel' => $channel,
        'customs_status' => $cust_st,
        'stamp_label' => $stamp_label,
        'ntpn_status' => $ntpn_status,
        'customs_office' => 'KANTOR PENGAWASAN DAN PELAYANAN TIPE MADYA PABEAN CIKARANG',
        'officer_name' => 'HENDRA KUSUMA, S.E.',
        'officer_nip' => '19850412 200801 1 003'
    ];

} elseif ($type === 'cfs_tally') {
    // 4. CFS TALLY SHEET & STRIPPING MANIFEST
    $selector_param = 'job';
    if (isset($pdo)) {
        try {
            $list_stmt = $pdo->query("SELECT job_number, container_number, job_type, shipper_consignee, status FROM cfs_jobs ORDER BY id DESC LIMIT 30");
            foreach ($list_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $selector_items[] = [
                    'val'   => $row['job_number'],
                    'label' => $row['job_number'] . ' • ' . $row['container_number'] . ' — ' . $row['shipper_consignee'] . ' (' . $row['job_type'] . ')'
                ];
            }
        } catch (Exception $e) {}
    }

    $c_num = trim($_GET['container'] ?? ($_GET['id'] ?? ''));
    $job_param = trim($_GET['job'] ?? ($_GET['no'] ?? ''));
    $job_db = null;
    if (isset($pdo)) {
        try {
            if (!empty($job_param)) {
                $stmt = $pdo->prepare("SELECT * FROM cfs_jobs WHERE job_number = ? OR container_number = ? ORDER BY id DESC LIMIT 1");
                $stmt->execute([$job_param, $job_param]);
                $job_db = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($c_num)) {
                $stmt = $pdo->prepare("SELECT * FROM cfs_jobs WHERE container_number = ? ORDER BY id DESC LIMIT 1");
                $stmt->execute([$c_num]);
                $job_db = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$job_db) {
                $stmt = $pdo->query("SELECT * FROM cfs_jobs ORDER BY id DESC LIMIT 1");
                $job_db = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {}
    }

    $c_num = $job_db['container_number'] ?? ($c_num ?: 'CMAU7234910');
    $job_no = $job_db['job_number'] ?? 'CFS-JOB-2610-03';
    $current_selector_val = $job_no;
    $consignee = $job_db['shipper_consignee'] ?? 'PT Kalbe Farma Tbk';
    $ramp = $job_db['dock_ramp'] ?? 'Dock 01 (Gudang CFS 4.000 m²)';
    $tallyman = $job_db['operator_name'] ?? 'Tally Master Rudi';
    $pkgs = (int)($job_db['total_packages'] ?? 120);
    $weight = (float)($job_db['total_weight_kg'] ?? 12400);
    $job_type = strtoupper($job_db['job_type'] ?? 'STRIPPING');
    $job_status = strtoupper($job_db['status'] ?? 'COMPLETED');

    // Ambil baris palet nyata dari cfs_pallets bila tersedia
    $pallets = [];
    if (isset($pdo) && !empty($job_db['id'])) {
        try {
            $ps = $pdo->prepare("SELECT pallet_sscc, commodity_name, carton_count, gross_weight_kg, status, rack_location FROM cfs_pallets WHERE job_id = ? OR container_origin = ? ORDER BY id ASC");
            $ps->execute([(int)$job_db['id'], $c_num]);
            foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                $pallets[] = [
                    'sscc'   => $pr['pallet_sscc'],
                    'desc'   => $pr['commodity_name'],
                    'qty'    => (int)$pr['carton_count'],
                    'weight' => number_format((float)$pr['gross_weight_kg'], 0, ',', '.') . ' kg',
                    'cond'   => strtoupper($pr['status'] ?: 'BAIK (OK)'),
                    'slot'   => (!empty($pr['rack_location']) && !preg_match('/^AISLE-/i', (string)$pr['rack_location'])) ? $pr['rack_location'] : 'Zona Staging LCL'
                ];
            }
        } catch (Exception $e) {}
    }

    if (empty($pallets)) {
        // Susun rincian palet proporsional sesuai total_packages & total_weight_kg dari Job DB
        $job_seed = abs(crc32($job_no));
        $base_sscc = 389912345000000100 + (($job_db['id'] ?? 1) * 10);
        $note_line = trim(strtok((string)($job_db['tally_notes'] ?? ''), "\n"));
        $cargo_prefix = !empty($note_line) ? mb_strimwidth($note_line, 0, 38, '...') : ($job_type . ' Cargo — ' . $consignee);
        $parts = 4;
        $rem_qty = $pkgs;
        $rem_wt = (int)round($weight);
        $rack_prefix = ['A', 'B', 'C', 'D'][($job_seed) % 4];
        for ($i = 1; $i <= $parts; $i++) {
            $q = ($i === $parts) ? max(1, $rem_qty) : max(1, (int)round($pkgs / $parts));
            $w = ($i === $parts) ? max(10, $rem_wt) : max(10, (int)round($weight / $parts));
            $rem_qty -= $q;
            $rem_wt -= $w;
            $pallets[] = [
                'sscc'   => '(00)' . ($base_sscc + $i),
                'desc'   => 'Lot #' . $i . ' — ' . $cargo_prefix,
                'qty'    => $q,
                'weight' => number_format($w, 0, ',', '.') . ' kg',
                'cond'   => 'BAIK (OK)',
                'slot'   => 'Staging LCL #0' . $i
            ];
        }
    }

    $doc_data = [
        'title' => 'CFS CARGO TALLY SHEET & ' . $job_type . ' MANIFEST',
        'doc_no' => 'TALLY-CFS-' . date('Ymd') . '-' . str_pad(substr((string)abs(crc32($job_no)), 0, 4), 4, '0', STR_PAD_LEFT),
        'job_no' => $job_no,
        'job_type' => $job_type,
        'bl_number' => $job_db['bl_number'] ?? '-',
        'container_number' => $c_num,
        'size_type' => '40FT DRY VAN',
        'consignee' => $consignee,
        'ramp_id' => $ramp,
        'tallyman' => $tallyman,
        'supervisor' => 'Armansyah Muchtarrom, S.T.',
        'pallets' => $pallets,
        'total_koli' => $pkgs,
        'total_weight' => number_format($weight, 0, ',', '.') . ' kg',
        'status' => $job_status
    ];

} elseif ($type === 'reefer_cert') {
    // 5. REEFER COLD CHAIN INTEGRITY CERTIFICATE (HACCP)
    $selector_param = 'container';
    if (isset($pdo)) {
        try {
            $list_stmt = $pdo->query("SELECT container_number, owner_company, size_type, cargo_type FROM containers WHERE LOWER(cargo_type) LIKE '%reefer%' OR UPPER(block) LIKE '%REEFER%' OR size_type LIKE '%RF%' ORDER BY id DESC LIMIT 30");
            foreach ($list_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $selector_items[] = [
                    'val'   => $row['container_number'],
                    'label' => $row['container_number'] . ' • ' . ($row['owner_company'] ?: 'Shipper') . ' (' . ($row['size_type'] ?: 'Reefer') . ')'
                ];
            }
        } catch (Exception $e) {}
    }

    $c_num = trim($_GET['container'] ?? ($_GET['id'] ?? ($_GET['no'] ?? '')));
    $rf_db = null;
    $ctr_db = null;
    if (isset($pdo)) {
        try {
            if (empty($c_num)) {
                $rf_first = $pdo->query("SELECT container_number FROM reefer_telemetry ORDER BY id DESC LIMIT 1")->fetchColumn();
                $c_num = $rf_first ?: ($selector_items[0]['val'] ?? 'MAEU9185181');
            }
            $stmt = $pdo->prepare("SELECT * FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$c_num]);
            $rf_db = $stmt->fetch(PDO::FETCH_ASSOC);

            $stmt2 = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stmt2->execute([$c_num]);
            $ctr_db = $stmt2->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    $c_num = $c_num ?: 'MAEU9185181';
    $current_selector_val = $c_num;
    $r_hash = abs(crc32($c_num));
    $sock_num = str_pad((string)(($r_hash % 30) + 1), 2, '0', STR_PAD_LEFT);
    $rack_num = str_pad((string)(($r_hash % 10) + 1), 2, '0', STR_PAD_LEFT);

    $base_set = ($r_hash % 2 === 0) ? -18.0 : -20.0;
    $base_sup = $base_set - 0.3;
    $socket = $rf_db['socket_id'] ?? ('Rack R-' . $rack_num . ' / Soket #' . $sock_num . ' (Marechal 380V/32A)');
    $set_val = isset($rf_db['set_temp_c']) ? (float)$rf_db['set_temp_c'] : $base_set;
    $sup_val = isset($rf_db['supply_temp_c']) ? (float)$rf_db['supply_temp_c'] : $base_sup;
    $set_temp = number_format($set_val, 1) . '°C';
    $avg_temp = number_format($sup_val, 1) . '°C';
    $shipper = $ctr_db['owner_company'] ?? 'PT Dua Putra Utama Makmur Tbk';
    $commodity = (!empty($ctr_db['cargo_type']) && strtolower($ctr_db['cargo_type']) !== 'reefer')
        ? $ctr_db['cargo_type']
        : ($ctr_db['size_type'] ?? 'Frozen Cold Chain Cargo') . ' (' . $set_temp . ' HACCP Grade)';
    $hrs = 24 + ($r_hash % 48);
    $kwhVal = (isset($rf_db['kwh_consumed']) && (float)$rf_db['kwh_consumed'] > 0)
        ? (float)$rf_db['kwh_consumed']
        : round($hrs * 3.9, 1);
    $kwh = number_format($kwhVal, 1);

    $doc_data = [
        'title' => 'REEFER COLD CHAIN HACCP INTEGRITY CERTIFICATE',
        'doc_no' => 'HACCP-RF-' . date('Ymd') . '-' . str_pad(substr((string)$r_hash, 0, 4), 4, '0', STR_PAD_LEFT),
        'container_number' => $c_num,
        'shipper' => $shipper,
        'commodity' => $commodity,
        'socket_id' => $socket,
        'set_point' => $set_temp,
        'avg_temp' => $avg_temp,
        'temp_min' => number_format($sup_val - 0.4, 1) . '°C',
        'temp_max' => number_format($sup_val + 0.3, 1) . '°C',
        'total_hours' => $hrs . ' Jam ' . (($r_hash % 5) * 10 + 10) . ' Menit',
        'total_kwh' => $kwh . ' kWh',
        'technician' => 'Armansyah Muchtarrom',
        'qa_inspector' => 'Naufal Andika Heditya, S.Log.',
        'compliance' => 'MEMENUHI SYARAT (100% HACCP COMPLIANT - ZERO TEMPERATURE ABUSE)'
    ];
} elseif ($type === 'ba_sop') {
    // 6. BERITA ACARA PENOLAKAN / PENYELESAIAN SOP GATE & DLQ
    $selector_param = 'ba';
    $ba_req = trim($_GET['ba'] ?? ($_GET['id'] ?? ($_GET['no'] ?? '')));
    if (isset($pdo)) {
        try {
            $ls1 = $pdo->query("SELECT ba_number, truck_plate, container_number, anomaly_code, resolution_status FROM preadvice WHERE ba_number IS NOT NULL AND ba_number <> '' ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($ls1 as $r1) {
                $selector_items[] = ['val' => $r1['ba_number'], 'label' => $r1['ba_number'] . ' • ' . ($r1['truck_plate'] ?: '-') . ' (' . ($r1['container_number'] ?: '-') . ')'];
            }
            $ls2 = $pdo->query("SELECT ba_number, truck_plate, container_number, anomaly_code, status FROM integration_dlq WHERE ba_number IS NOT NULL AND ba_number <> '' ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
            $seenBa = array_column($selector_items, 'val');
            foreach ($ls2 as $r2) {
                if (!in_array($r2['ba_number'], $seenBa, true)) {
                    $selector_items[] = ['val' => $r2['ba_number'], 'label' => $r2['ba_number'] . ' • ' . ($r2['truck_plate'] ?: '-') . ' (' . ($r2['container_number'] ?: '-') . ')'];
                }
            }
        } catch (Exception $e) {}
    }

    $baRow = null;
    if (isset($pdo)) {
        try {
            if ($ba_req !== '') {
                $s1 = $pdo->prepare("SELECT pre_gate_code, truck_plate, container_number, driver_name, company, anomaly_code, anomaly_title, resolution_status, resolution_notes, ba_number, created_at AS ba_time FROM preadvice WHERE ba_number = ? LIMIT 1");
                $s1->execute([$ba_req]);
                $baRow = $s1->fetch(PDO::FETCH_ASSOC);
                if (!$baRow) {
                    $s2 = $pdo->prepare("SELECT pre_gate_code, truck_plate, container_number, 'Pengemudi Ekspedisi' AS driver_name, COALESCE(source_device, 'Transporter') AS company, anomaly_code, reason AS anomaly_title, status AS resolution_status, resolution_notes, ba_number, COALESCE(resolved_at, created_at) AS ba_time FROM integration_dlq WHERE ba_number = ? LIMIT 1");
                    $s2->execute([$ba_req]);
                    $baRow = $s2->fetch(PDO::FETCH_ASSOC);
                }
            }
            if (!$baRow) {
                $baRow = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, driver_name, company, anomaly_code, anomaly_title, resolution_status, resolution_notes, ba_number, created_at AS ba_time FROM preadvice WHERE ba_number IS NOT NULL AND ba_number <> '' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
            if (!$baRow) {
                $baRow = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, 'Pengemudi Ekspedisi' AS driver_name, COALESCE(source_device, 'Transporter') AS company, anomaly_code, reason AS anomaly_title, status AS resolution_status, resolution_notes, ba_number, COALESCE(resolved_at, created_at) AS ba_time FROM integration_dlq WHERE ba_number IS NOT NULL AND ba_number <> '' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {}
    }

    $baNo = $baRow['ba_number'] ?? ($ba_req !== '' ? $ba_req : 'BA-CIDP/' . date('Ymd') . '/001');
    $current_selector_val = $baNo;
    $resStat = strtoupper((string)($baRow['resolution_status'] ?? ''));
    $isRej = (strpos($resStat, 'REJECT') !== false || strpos($resStat, 'DISCARD') !== false || stripos($baNo, 'TOLAK') !== false);
    $doc_data = [
        'title'            => $isRej ? 'BERITA ACARA PENOLAKAN MASUK GATE (TURN-BACK)' : 'BERITA ACARA PENYELESAIAN & OVERRIDE SOP GATE',
        'doc_no'           => $baNo,
        'is_reject'        => $isRej,
        'decision_label'   => $isRej ? 'DITOLAK & PUTAR BALIK (TURN-BACK GATE)' : 'DISELESAIKAN / OVERRIDE SESUAI SOP (CLEARED TO PROCEED)',
        'pre_gate_code'    => $baRow['pre_gate_code'] ?? '-',
        'truck_plate'      => $baRow['truck_plate'] ?? '-',
        'container_number' => $baRow['container_number'] ?? '-',
        'driver_name'      => $baRow['driver_name'] ?? 'Pengemudi Ekspedisi',
        'company'          => $baRow['company'] ?? 'Perusahaan Angkutan',
        'anomaly_code'     => $baRow['anomaly_code'] ?? '-',
        'anomaly_title'    => $baRow['anomaly_title'] ?? 'Anomali Dokumen / Sensor Gate',
        'action_taken'     => $baRow['resolution_notes'] ?? ($isRej ? 'Armada ditolak di lajur Gate-In dan diarahkan putar balik.' : 'Koreksi data diverifikasi, interlock dibuka dan dilanjutkan ke yard.'),
        'timestamp'        => !empty($baRow['ba_time']) ? date('d M Y H:i:s', strtotime((string)$baRow['ba_time'])) . ' WIB' : ($doc_date . ' • ' . $doc_time),
        'officer'          => 'Supervisor Gate & Klinik Dokumen TOC CIDP',
    ];
} elseif ($type === 'eseal_bap') {
    // 7. BERITA ACARA PENGAWASAN SMART GPS E-SEAL (JT701 — BEA CUKAI / PLP)
    $selector_param = 'container';
    if (isset($pdo)) {
        try {
            $lsEs = $pdo->query("SELECT container_number, owner_company, customs_status, seal_number FROM containers WHERE load_status = 'FULL' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($lsEs as $re) {
                $selector_items[] = ['val' => $re['container_number'], 'label' => $re['container_number'] . ' • ' . ($re['seal_number'] ?: 'JT701') . ' (' . ($re['owner_company'] ?: 'Importir') . ')'];
            }
        } catch (Exception $e) {}
    }
    $c_num = trim($_GET['container'] ?? ($_GET['no'] ?? ''));
    $ctr_db = null;
    $ev_db  = null;
    if (isset($pdo)) {
        try {
            if ($c_num !== '') {
                $sC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                $sC->execute([$c_num]);
                $ctr_db = $sC->fetch(PDO::FETCH_ASSOC);
            }
            if (!$ctr_db) {
                $ctr_db = $pdo->query("SELECT * FROM containers WHERE load_status = 'FULL' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
            $c_num = $ctr_db['container_number'] ?? ($c_num ?: 'MSKU7829104');
            $sE = $pdo->prepare("SELECT * FROM yard_events WHERE container_number = ? AND event_type IN ('ESEAL_TAMPER_ALARM','ESEAL_OK','ESEAL_UNLOCKED','ESEAL_LOCKED') ORDER BY id DESC LIMIT 1");
            $sE->execute([$c_num]);
            $ev_db = $sE->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }
    $c_num = $c_num ?: 'MSKU7829104';
    $current_selector_val = $c_num;
    $sealRaw = (string)($ctr_db['seal_number'] ?? 'JT701-ID-8821');
    $cleanSealDisp = preg_replace('/^(TAMPER|UNLOCKED)-/i', '', $sealRaw) ?: 'JT701-ID-8821';
    $isBreach = stripos($sealRaw, 'TAMPER') === 0 || ($ev_db && $ev_db['event_type'] === 'ESEAL_TAMPER_ALARM' && stripos($sealRaw, 'TAMPER') !== false);
    $isUnlockedSeal = !$isBreach && stripos($sealRaw, 'UNLOCKED') === 0;
    $doc_data = [
        'title'            => 'BERITA ACARA PENGAWASAN SMART GPS E-SEAL (JT701)',
        'doc_no'           => 'BAP-ESEAL/' . date('Ymd') . '/' . substr(preg_replace('/[^A-Z0-9]/', '', $c_num), -4),
        'container_number' => $c_num,
        'seal_id'          => $cleanSealDisp,
        'owner_company'    => $ctr_db['owner_company'] ?? 'Mitra Importir CIDP',
        'is_breach'        => $isBreach,
        'is_unlocked'      => $isUnlockedSeal,
        'wire_status'      => $isBreach ? 'BROKEN_TAMPERED' : ($isUnlockedSeal ? 'UNLOCKED (SPPB SAH)' : 'LOCKED_GPS (INTACT)'),
        'geofence_label'   => $isBreach ? 'DEVIATION / DI LUAR KORIDOR GEOFENCE' : 'CIDP GEOFENCE AMAN (TERVERIFIKASI)',
        'notes'            => $ev_db['notes'] ?? ($isBreach ? 'Alarm tamper kawat terputus memicu kunci Jalur Merah CEISA.' : ($isUnlockedSeal ? 'Segel elektronik telah dibuka secara sah di dalam Geofence CIDP pasca terbit SPPB.' : 'Telemetri Jointech JT701 aktif mengunci kontainer tanpa pelanggaran.')),
        'timestamp'        => !empty($ev_db['created_at']) ? date('d M Y H:i:s', strtotime((string)$ev_db['created_at'])) . ' WIB' : ($doc_date . ' • ' . $doc_time),
    ];
}

// Hitung navigasi Sebelumnya / Berikutnya berdasarkan daftar $selector_items
$prev_val = null;
$next_val = null;
if (!empty($selector_items)) {
    $vals = array_column($selector_items, 'val');
    $cur_idx = array_search($current_selector_val, $vals, true);
    if ($cur_idx === false) {
        $cur_idx = 0;
    }
    if ($cur_idx > 0) {
        $prev_val = $vals[$cur_idx - 1];
    }
    if ($cur_idx < count($vals) - 1) {
        $next_val = $vals[$cur_idx + 1];
    }
}
$from_qs = $from_page ? '&from=' . rawurlencode($from_page) : '';

function terbilangRupiah($n) {
    $satuan = ["", "Satu", "Dua", "Tiga", "Empat", "Lima", "Enam", "Tujuh", "Delapan", "Sembilan", "Sepuluh", "Sebelas"];
    $n = (int)$n;
    if ($n < 12) return " " . $satuan[$n];
    if ($n < 20) return terbilangRupiah($n - 10) . " Belas";
    if ($n < 100) return terbilangRupiah((int)($n / 10)) . " Puluh" . terbilangRupiah($n % 10);
    if ($n < 200) return " Seratus" . terbilangRupiah($n - 100);
    if ($n < 1000) return terbilangRupiah((int)($n / 100)) . " Ratus" . terbilangRupiah($n % 100);
    if ($n < 2000) return " Seribu" . terbilangRupiah($n - 1000);
    if ($n < 1000000) return terbilangRupiah((int)($n / 1000)) . " Ribu" . terbilangRupiah($n % 1000);
    if ($n < 1000000000) return terbilangRupiah((int)($n / 1000000)) . " Juta" . terbilangRupiah($n % 1000000);
    return terbilangRupiah((int)($n / 1000000000)) . " Miliar" . terbilangRupiah($n % 1000000000);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($doc_data['title']) ?> — <?= htmlspecialchars($doc_data['doc_no']) ?></title>
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&family=JetBrains+Mono:wght@500;700;800&family=Caveat:wght@700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
    <script src="assets/vendor/tailwindcss.js"></script>

    <style>
        @page {
            size: A4 portrait;
            margin: 10mm 12mm 10mm 12mm;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: 'Plus Jakarta Sans', Arial, sans-serif;
            background-color: #f1f5f9;
            color: #0f172a;
            margin: 0;
            padding: 0;
        }
        .font-mono-code {
            font-family: 'JetBrains Mono', monospace;
        }
        .font-signature {
            font-family: 'Caveat', cursive;
        }
        /* Lembaran Kertas A4 Otentik */
        .paper-sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 20px auto 40px auto;
            background: #ffffff;
            box-shadow: 0 10px 35px rgba(0, 47, 94, 0.12), 0 0 0 1px rgba(15, 23, 42, 0.08);
            border-radius: 4px;
            padding: 12mm 14mm;
            position: relative;
            overflow: hidden;
        }
        table.formal-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
            margin: 8px 0;
        }
        table.formal-table th {
            background-color: #f1f5f9 !important;
            color: #0f172a !important;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 6px 8px;
            border: 1px solid #94a3b8;
            border-top: 2px solid #0f172a;
            border-bottom: 2px solid #0f172a;
            text-align: left;
            font-size: 10px;
        }
        table.formal-table td {
            padding: 6px 8px;
            border: 1px solid #cbd5e1;
            color: #1e293b;
            vertical-align: middle;
        }
        table.formal-table tr:nth-child(even) td {
            background-color: #f8fafc !important;
        }

        /* Kop Surat Garis Ganda Resmi */
        .kop-separator {
            height: 3px;
            background: #0f172a;
            margin-top: 8px;
            position: relative;
        }
        .kop-separator::after {
            content: '';
            display: block;
            height: 1px;
            background: #ea580c;
            margin-top: 2px;
        }
        .kop-customs-separator {
            height: 3px;
            background: #000000;
            margin-top: 8px;
            position: relative;
        }
        .kop-customs-separator::after {
            content: '';
            display: block;
            height: 1px;
            background: #000000;
            margin-top: 2px;
        }

        @media print {
            html, body {
                background: #ffffff !important;
                height: auto !important;
                min-height: auto !important;
            }
            .no-print {
                display: none !important;
            }
            .paper-sheet {
                width: 100% !important;
                max-width: none !important;
                min-height: auto !important;
                height: auto !important;
                overflow: visible !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }
        }
    </style>
</head>
<body>

    <!-- ======================================================================= -->
    <!-- FLOATING ACTION BAR: PENGENDALI CETAK & NAVIGASI DOKUMEN (NO-PRINT)     -->
    <!-- ======================================================================= -->
    <header class="no-print sticky top-0 z-50 bg-white text-slate-800 border-b border-slate-200 shadow-2xs">
        <div class="max-w-[1050px] mx-auto px-4 py-2.5 space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2.5">
                <div class="flex items-center gap-2.5">
                    <a href="<?= htmlspecialchars($back_href) ?>" class="px-3 py-1.5 rounded-lg bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-bold flex items-center gap-1.5 transition border border-slate-200">
                        <i class="fa-solid fa-arrow-left text-[10px]"></i>
                        <span>Kembali</span>
                    </a>
                    <span class="text-slate-300">|</span>
                    <div class="flex items-center gap-1.5 text-xs min-w-0">
                        <span class="font-extrabold text-orange-600 uppercase tracking-wide whitespace-nowrap">Dokumen Resmi A4:</span>
                        <span class="text-slate-700 font-bold truncate max-w-[440px]"><?= htmlspecialchars($doc_data['title']) ?></span>
                    </div>
                </div>

                <!-- Pilihan Cepat Format Dokumen Lain -->
                <div class="flex items-center gap-1.5 flex-wrap text-xs">
                    <div class="flex items-center bg-slate-100 p-0.5 rounded-lg border border-slate-200 text-[10.5px]">
                        <a href="document.php?type=invoice<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'invoice') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">Faktur Billing</a>
                        <a href="document.php?type=gate_pass<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'gate_pass') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">Surat Jalan EIR</a>
                        <a href="document.php?type=sppb<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'sppb') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">SPPB Bea Cukai</a>
                        <a href="document.php?type=cfs_tally<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'cfs_tally') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">Tally CFS</a>
                        <a href="document.php?type=reefer_cert<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'reefer_cert') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">Reefer HACCP</a>
                        <a href="document.php?type=ba_sop<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'ba_sop') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">BA SOP</a>
                        <a href="document.php?type=eseal_bap<?= $from_qs ?>" class="px-2.5 py-1 rounded-md <?= ($type === 'eseal_bap') ? 'bg-orange-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900 font-semibold' ?>">BAP E-Seal</a>
                    </div>

                    <?php if ($type === 'gate_pass'):
                        $curPltQs = !empty($doc_data['license_plate']) ? ('&plate=' . urlencode($doc_data['license_plate'])) : '';
                        $curCtrQs = !empty($doc_data['container_number']) ? ('&container=' . urlencode($doc_data['container_number'])) : '';
                    ?>
                        <?php if ($doc_format === 'label'): ?>
                        <a href="document.php?type=gate_pass<?= $curPltQs . $curCtrQs . $from_qs ?>&format=a4" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-white font-bold text-xs flex items-center gap-1.5 transition">
                            <i class="fa-solid fa-file-lines"></i>
                            <span>Surat Jalan A4</span>
                        </a>
                        <?php else: ?>
                        <a href="document.php?type=gate_pass<?= $curPltQs . $curCtrQs . $from_qs ?>&format=label" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold text-xs flex items-center gap-1.5 transition">
                            <i class="fa-solid fa-qrcode"></i>
                            <span>Beralih ke Label QR</span>
                        </a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <button type="button" onclick="window.print()" class="px-3.5 py-1.5 rounded-lg bg-orange-600 hover:bg-orange-500 text-white font-extrabold text-xs flex items-center gap-1.5 shadow-2xs transition cursor-pointer">
                        <i class="fa-solid fa-print"></i>
                        <span><?= ($type === 'gate_pass' && $doc_format === 'label') ? 'Cetak Label QR' : 'Cetak PDF (A4)' ?></span>
                    </button>
                </div>
            </div>

            <?php if (!empty($selector_items)): ?>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100 text-xs">
                <form method="GET" action="document.php" class="flex items-center gap-2 flex-1 min-w-0">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">
                    <?php if ($from_page): ?>
                    <input type="hidden" name="from" value="<?= htmlspecialchars($from_page) ?>">
                    <?php endif; ?>
                    <label for="docRecordSelect" class="text-[11px] font-bold text-slate-500 uppercase tracking-wider whitespace-nowrap flex items-center gap-1.5">
                        <i class="fa-solid fa-database text-[#0170b9]"></i>
                        <span>Pilih Data (<?= count($selector_items) ?>):</span>
                    </label>
                    <select id="docRecordSelect" name="<?= htmlspecialchars($selector_param) ?>" onchange="this.form.submit()" class="flex-1 min-w-[220px] max-w-[540px] px-2.5 py-1 bg-slate-50 hover:bg-white border border-slate-200 rounded-lg text-xs font-mono font-semibold text-slate-800 focus:outline-none focus:border-orange-500 cursor-pointer">
                        <?php foreach ($selector_items as $opt): ?>
                        <option value="<?= htmlspecialchars($opt['val']) ?>" <?= ($opt['val'] === $current_selector_val) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['label']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </form>

                <div class="flex items-center gap-1.5 flex-shrink-0">
                    <?php if ($prev_val !== null): ?>
                    <a href="document.php?type=<?= urlencode($type) ?>&<?= urlencode($selector_param) ?>=<?= urlencode($prev_val) ?><?= $from_qs ?>" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] flex items-center gap-1 transition">
                        <i class="fa-solid fa-chevron-left text-[9px]"></i>
                        <span>Sebelumnya</span>
                    </a>
                    <?php else: ?>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-50 text-slate-300 font-bold text-[11px] flex items-center gap-1 cursor-not-allowed">
                        <i class="fa-solid fa-chevron-left text-[9px]"></i>
                        <span>Sebelumnya</span>
                    </span>
                    <?php endif; ?>

                    <?php if ($next_val !== null): ?>
                    <a href="document.php?type=<?= urlencode($type) ?>&<?= urlencode($selector_param) ?>=<?= urlencode($next_val) ?><?= $from_qs ?>" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] flex items-center gap-1 transition">
                        <span>Berikutnya</span>
                        <i class="fa-solid fa-chevron-right text-[9px]"></i>
                    </a>
                    <?php else: ?>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-50 text-slate-300 font-bold text-[11px] flex items-center gap-1 cursor-not-allowed">
                        <span>Berikutnya</span>
                        <i class="fa-solid fa-chevron-right text-[9px]"></i>
                    </span>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </header>

    <!-- ======================================================================= -->
    <!-- LEMBAR DOKUMEN RESMI A4 (THE PAPER SHEET)                               -->
    <!-- ======================================================================= -->
    <main class="paper-sheet">

        <?php if ($type === 'gate_pass' && $doc_format === 'label'):
            $lblPg = (string)($doc_data['pre_gate_code'] ?: ($doc_data['container_number'] ?: $doc_data['license_plate']));
            $lblCtr = trim((string)($doc_data['container_number'] ?? ''));
        ?>
            <!-- =============================================================== -->
            <!-- LABEL QR GATE PASS & BARCODE CODE128 (FORMAT THERMAL / STIKER)  -->
            <!-- =============================================================== -->
            <div style="max-width:440px; margin:16px auto; border:2px solid #0f172a; border-radius:12px; padding:16px 18px; background:#ffffff;">
                <div class="flex items-center justify-between gap-2 border-b-2 border-slate-900 pb-2 mb-2.5">
                    <div class="flex items-center gap-2">
                        <img src="assets/img/logo.png" alt="CIDP" style="width:28px; height:28px;" class="object-contain flex-shrink-0">
                        <div>
                            <div class="flex items-center gap-1.5">
                                <span class="text-xs font-black text-slate-900 tracking-wide">CIDP 35 HA &bull; GATE PASS</span>
                                <img src="assets/img/Logo_Baru_Pelindo_(2021).png" alt="Pelindo" style="height:12px; width:auto;" class="object-contain">
                            </div>
                            <div class="text-[9px] font-bold text-slate-600">PT Multi Terminal Indonesia (Pelindo Logistics)</div>
                        </div>
                    </div>
                    <span class="px-2 py-0.5 rounded bg-[#004b87] text-white text-[9.5px] font-mono font-black flex-shrink-0"><?= htmlspecialchars($doc_data['gate_lane']) ?></span>
                </div>

                <div class="text-center p-2 rounded-lg bg-slate-50 border border-slate-300 mb-3">
                    <div class="text-[10px] font-black text-[#004b87] uppercase tracking-wider">LABEL QR &amp; BARCODE GATE PASS GERBANG</div>
                    <div class="text-[10px] font-mono text-slate-600 mt-0.5">Cetak Real-Time: <strong><?= htmlspecialchars($doc_date . ' ' . $doc_time) ?></strong></div>
                </div>

                <div class="text-center p-3 rounded-xl border border-slate-300 bg-white mb-3">
                    <div class="text-[9px] font-extrabold text-slate-500 uppercase tracking-wider mb-2">Pindai QR / Barcode pada Kamera Scanner Gerbang</div>
                    <div id="docLabelQrBox" class="inline-flex items-center justify-center p-2 bg-white border border-slate-200 rounded-lg mb-2" style="min-width:140px;min-height:140px;"></div>
                    <svg id="docLabelBarcodeSvg" class="mx-auto block"></svg>
                    <div class="font-mono-code font-black text-sm text-slate-900 mt-1"><?= htmlspecialchars($lblPg) ?></div>
                </div>

                <table class="formal-table text-[11px] mb-2">
                    <tbody>
                        <tr>
                            <td class="font-bold text-slate-500 w-32">No. Polisi Truk</td>
                            <td class="font-mono-code font-black text-slate-900"><?= htmlspecialchars($doc_data['license_plate']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-500">Peti Kemas</td>
                            <td class="font-mono-code font-black text-[#004b87]"><?= htmlspecialchars($lblCtr ?: 'CHASSIS KOSONG') ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-500">No. EIR / Tiket</td>
                            <td class="font-mono-code font-bold"><?= htmlspecialchars($doc_data['doc_no']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-500">Pengemudi / Mitra</td>
                            <td class="font-bold"><?= htmlspecialchars($doc_data['driver_name'] . ' (' . $doc_data['transporter'] . ')') ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-500">Slot Yard / Tujuan</td>
                            <td class="font-bold text-slate-700"><?= htmlspecialchars($doc_data['yard_slot']) ?></td>
                        </tr>
                    </tbody>
                </table>
                <div class="text-[9px] text-slate-500 text-center border-t border-dashed border-slate-300 pt-1.5">
                    Label QR Resmi CIDP DPMS &bull; <?= htmlspecialchars($doc_data['vgm_cert']) ?>
                </div>
            </div>
        <?php elseif ($type === 'sppb'): ?>
            <!-- =============================================================== -->
            <!-- KOP SURAT RESMI PABEAN: KEMENTERIAN KEUANGAN RI - DJBC         -->
            <!-- =============================================================== -->
            <div class="pb-2">
                <div class="flex items-center justify-between gap-3">
                    <!-- Logo Resmi Kementerian Keuangan RI & DJBC Bea Cukai -->
                    <img src="assets/img/Bea%20cukai.png" alt="Kementerian Keuangan &amp; Bea Cukai" style="height:54px; width:auto;" class="object-contain flex-shrink-0">
                    <div class="flex-1 text-center">
                        <h2 class="text-xs font-bold uppercase tracking-wider text-slate-800 m-0">KEMENTERIAN KEUANGAN REPUBLIK INDONESIA</h2>
                        <h1 class="text-sm font-black uppercase tracking-wide text-slate-900 m-0">DIREKTORAT JENDERAL BEA DAN CUKAI</h1>
                        <h3 class="text-xs font-extrabold uppercase text-slate-800 m-0"><?= htmlspecialchars($doc_data['customs_office']) ?></h3>
                        <p class="text-[9.5px] text-slate-600 m-0 mt-0.5">Kawasan Pabean Terpadu, Jl. Dry Port Raya Kav. 1, Cikarang, Jawa Barat &bull; Telp: (021) 8983-0000</p>
                    </div>
                    <div class="w-12 flex flex-col items-center flex-shrink-0">
                        <img src="assets/img/logo.png" alt="CIDP" style="width:36px; height:36px;" class="object-contain">
                        <span class="text-[7px] font-black text-slate-600 uppercase mt-0.5">KPPBC-CIDP</span>
                    </div>
                </div>
                <div class="kop-customs-separator"></div>
            </div>

            <!-- Judul Dokumen SPPB -->
            <div class="text-center my-3">
                <h2 class="text-sm font-black uppercase tracking-wider text-slate-900 underline"><?= htmlspecialchars($doc_data['title']) ?></h2>
                <div class="font-mono-code text-xs font-extrabold text-slate-800 mt-0.5">Nomor: <?= htmlspecialchars($doc_data['doc_no']) ?></div>
            </div>

            <p class="text-[11px] text-justify leading-relaxed text-slate-800 mb-2">
                Berdasarkan <strong>Pemberitahuan Impor Barang (PIB)</strong> yang diajukan dan telah dipenuhinya segala kewajiban kepabeanan serta ketentuan larangan/pembatasan sesuai peraturan perundang-undangan, dengan ini diberikan <strong>Persetujuan Pengeluaran Barang</strong> dari Kawasan Pabean Conclusion Intermodal Dry Port (CIDP 35 Ha) kepada:
            </p>

            <table class="w-full text-[11px] border border-slate-300 mb-3">
                <tr class="border-b border-slate-200">
                    <td class="w-1/3 p-2 font-bold bg-slate-50 border-r border-slate-200">Nama Importir / Pemilik:</td>
                    <td class="p-2 font-extrabold text-slate-900"><?= htmlspecialchars($doc_data['importer']) ?></td>
                </tr>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">NPWP Importir:</td>
                    <td class="p-2 font-mono-code font-bold text-slate-800"><?= htmlspecialchars($doc_data['importer_npwp']) ?></td>
                </tr>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Nomor &amp; Tanggal PIB:</td>
                    <td class="p-2 font-mono-code"><?= htmlspecialchars($doc_data['pib_no']) ?> tanggal <?= htmlspecialchars($doc_data['pib_date']) ?></td>
                </tr>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Nomor Peti Kemas (Container):</td>
                    <td class="p-2 font-mono-code font-black text-emerald-800 text-xs"><?= htmlspecialchars($doc_data['container_number']) ?> (<?= htmlspecialchars($doc_data['size_type']) ?>)</td>
                </tr>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Nomor Segel Elektronik:</td>
                    <td class="p-2 font-mono-code font-bold text-slate-800"><?= htmlspecialchars($doc_data['seal_number']) ?></td>
                </tr>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Uraian Jenis Muatan Kargo:</td>
                    <td class="p-2 text-slate-800"><?= htmlspecialchars($doc_data['commodity']) ?></td>
                </tr>
                <?php
                $is_red_sppb = (($doc_data['customs_status'] ?? '') === 'RED_LANE');
                $is_wait_sppb = (($doc_data['customs_status'] ?? '') === 'AWAITING_CLEARANCE');
                $chan_cls = $is_red_sppb ? 'text-rose-700 bg-rose-50/70' : ($is_wait_sppb ? 'text-amber-700 bg-amber-50/70' : 'text-emerald-700 bg-emerald-50/50');
                $stamp_hex = $is_red_sppb ? '#dc2626' : ($is_wait_sppb ? '#d97706' : '#059669');
                $stamp_bg = $is_red_sppb ? '#fef2f2' : ($is_wait_sppb ? '#fffbeb' : '#ecfdf5');
                ?>
                <tr class="border-b border-slate-200">
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Kanal Pelayanan / Penetapan:</td>
                    <td class="p-2 font-black <?= $chan_cls ?>"><?= htmlspecialchars($doc_data['channel']) ?></td>
                </tr>
                <tr>
                    <td class="p-2 font-bold bg-slate-50 border-r border-slate-200">Status Pelunasan Pungutan (NTPN):</td>
                    <td class="p-2 font-mono-code font-extrabold <?= $is_red_sppb ? 'text-rose-700' : ($is_wait_sppb ? 'text-amber-700' : 'text-emerald-700') ?>"><?= htmlspecialchars($doc_data['ntpn_status']) ?></td>
                </tr>
            </table>

            <div class="p-2.5 bg-slate-50 border border-slate-200 rounded text-[10.5px] text-slate-700 mb-4">
                <strong>Catatan Gate Out Terminal:</strong> Dokumen SPPB ini telah terhubung secara host-to-host dengan sistem gerbang CIDP. Pengeluaran melalui Outbound Gate dapat dilakukan secara otomatis melalui verifikasi plat nomor ANPR dan palang otomatis.
            </div>

            <!-- Tanda Tangan & Stempel Resmi DJBC -->
            <div class="pt-2 flex items-end justify-between">
                <div class="flex items-center gap-2">
                    <div id="docRealQrBox" class="w-16 h-16 border border-slate-500 p-1 bg-white flex items-center justify-center flex-shrink-0 overflow-hidden">
                        <i class="fa-solid fa-qrcode text-4xl text-slate-800"></i>
                    </div>
                    <div class="text-[8.5px] text-slate-500 leading-snug">
                        <div class="font-bold text-slate-800">QR CODE CEISA 4.0 NASIONAL</div>
                        <div>Pindai untuk verifikasi keabsahan pabean resmi DJBC.</div>
                        <div class="font-mono-code font-bold mt-0.5">SHA256-<?= substr(md5($doc_data['doc_no']), 0, 12) ?></div>
                    </div>
                </div>

                <div class="text-center relative pr-8">
                    <div class="text-[9.5px] font-bold text-slate-600">Ditetapkan di Cikarang, <?= $doc_date ?></div>
                    <div class="text-[10px] font-extrabold text-slate-900">a.n. KEPALA KANTOR PELAYANAN BEA DAN CUKAI</div>
                    <div class="h-16 flex items-center justify-center relative my-1">
                        <!-- Stempel Vektor Bea Cukai -->
                        <svg viewBox="0 0 120 120" width="68" height="68" class="absolute opacity-85" style="transform: rotate(-5deg);">
                            <circle cx="60" cy="60" r="54" fill="<?= $stamp_bg ?>" fill-opacity="0.5" stroke="<?= $stamp_hex ?>" stroke-width="2.5"/>
                            <circle cx="60" cy="60" r="49" fill="none" stroke="<?= $stamp_hex ?>" stroke-width="1" stroke-dasharray="3 2"/>
                            <rect x="14" y="47" width="92" height="24" rx="3" fill="<?= $stamp_hex ?>" fill-opacity="0.12" stroke="<?= $stamp_hex ?>" stroke-width="1.3"/>
                            <text x="60" y="61" font-size="9" font-weight="900" fill="<?= $stamp_hex ?>" text-anchor="middle" letter-spacing="0.8"><?= htmlspecialchars($doc_data['stamp_label'] ?? 'SPPB CLEARED') ?></text>
                            <text x="60" y="34" font-size="6.5" font-weight="800" fill="<?= $stamp_hex ?>" text-anchor="middle">BEA DAN CUKAI</text>
                            <text x="60" y="88" font-size="6" font-weight="700" fill="<?= $stamp_hex ?>" text-anchor="middle">KPU CIKARANG</text>
                        </svg>
                        <span class="font-signature text-2xl text-slate-900 relative z-10">Hendra Kusuma</span>
                    </div>
                    <div class="border-t border-slate-700 pt-0.5">
                        <div class="text-[10px] font-black text-slate-900"><?= htmlspecialchars($doc_data['officer_name']) ?></div>
                        <div class="text-[8.5px] font-mono-code text-slate-600">NIP. <?= htmlspecialchars($doc_data['officer_nip']) ?></div>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <!-- =============================================================== -->
            <!-- KOP SURAT RESMI PERUSAHAAN (PT MTI / CONCLUSION INTERMODAL)     -->
            <!-- =============================================================== -->
            <div class="pb-2">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 pb-1.5 mb-2">
                    <div class="flex items-center gap-2">
                        <span class="text-[7.5px] font-extrabold uppercase tracking-wider text-slate-600">Operator Pelabuhan:</span>
                        <img src="assets/img/Logo_Baru_Pelindo_(2021).png" alt="Pelindo" style="height:16px; width:auto;" class="object-contain">
                        <span class="h-3 w-px bg-slate-300"></span>
                        <img src="assets/img/PT-Pelindo-Terminal-Petikemas.png" alt="Pelindo Terminal Petikemas" style="height:16px; width:auto;" class="object-contain">
                    </div>
                    <?php if ($type === 'eseal_bap'): ?>
                    <div class="flex items-center gap-2">
                        <span class="text-[7.5px] font-extrabold uppercase tracking-wider text-slate-600">Pengawasan PLP:</span>
                        <img src="assets/img/Bea%20cukai.png" alt="Kemenkeu Bea Cukai" style="height:24px; width:auto;" class="object-contain">
                    </div>
                    <?php else: ?>
                    <div class="text-[7.5px] font-bold uppercase tracking-wider text-slate-500">Kawasan Pabean Terpadu &bull; KMK-412/KM.4/2026</div>
                    <?php endif; ?>
                </div>
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <img src="assets/img/logo.png" alt="Logo CIDP" style="width:52px; height:52px;" class="object-contain flex-shrink-0">
                        <div>
                            <h1 class="text-sm font-black uppercase tracking-tight text-slate-900 m-0">PT MULTI TERMINAL INDONESIA (PELINDO LOGISTICS)</h1>
                            <div class="text-xs font-black text-orange-600 tracking-wide uppercase m-0">CONCLUSION INTERMODAL DRY PORT (CIDP 35 HA)</div>
                            <p class="text-[9.5px] text-slate-600 m-0 mt-0.5 leading-snug">
                                Kawasan Industri Jababeka, Cikarang Dry Port Hub, Jawa Barat &bull; Telp: (021) 8983-4567<br>
                                Email: commercial@conclusion-dryport.com &bull; Web: www.conclusion-dryport.com &bull; NPWP: 01.061.821.4-054.000
                            </p>
                        </div>
                    </div>

                    <!-- Kotak Nomor Dokumen Kanan Atas -->
                    <div class="text-right min-w-[200px]">
                        <span class="inline-block px-2 py-0.5 rounded text-[8.5px] font-black uppercase tracking-wide bg-blue-50 text-[#0170b9] border border-blue-200">
                            Dokumen Operasional Resmi
                        </span>
                        <div class="text-xs font-mono-code font-black text-slate-900 mt-1">
                            No: <?= htmlspecialchars($doc_data['doc_no']) ?>
                        </div>
                        <div class="text-[10px] text-slate-500 mt-0.5">
                            Tanggal: <strong><?= $doc_date ?></strong>
                        </div>
                    </div>
                </div>
                <div class="kop-separator"></div>
            </div>

            <!-- Judul Dokumen -->
            <div class="text-center my-2.5">
                <h2 class="text-sm font-black uppercase tracking-wider text-slate-900 underline"><?= htmlspecialchars($doc_data['title']) ?></h2>
            </div>

            <?php if ($type === 'invoice'): ?>
                <!-- =========================================================== -->
                <!-- ISI DOKUMEN FAKTUR PENAGIHAN (INVOICE)                      -->
                <!-- =========================================================== -->
                <div class="grid grid-cols-2 gap-3 mb-2 text-[11px] bg-slate-50 p-2.5 rounded border border-slate-200">
                    <div>
                        <span class="text-[9.5px] text-slate-400 font-bold uppercase block">Ditagihkan Kepada (Shipper / Consignee):</span>
                        <strong class="text-slate-900 text-xs block"><?= htmlspecialchars($doc_data['customer']) ?></strong>
                        <span class="font-mono-code text-[10px] text-slate-600 block">NPWP: <?= htmlspecialchars($doc_data['customer_npwp']) ?></span>
                        <span class="text-slate-500 text-[10px] block"><?= htmlspecialchars($doc_data['customer_addr']) ?></span>
                    </div>
                    <div class="text-right text-[10.5px] space-y-0.5">
                        <div><span class="text-slate-500">No. Peti Kemas:</span> <strong class="font-mono-code text-slate-900 font-bold"><?= htmlspecialchars($doc_data['container_number']) ?></strong></div>
                        <div><span class="text-slate-500">Tipe / Ukuran:</span> <strong class="text-slate-800"><?= htmlspecialchars($doc_data['size_type']) ?></strong></div>
                        <div><span class="text-slate-500">Jatuh Tempo:</span> <strong class="text-rose-600 font-bold"><?= htmlspecialchars($doc_data['due_date']) ?></strong></div>
                        <div><span class="text-slate-500">Status Pembayaran:</span> <span class="px-1.5 py-0.2 rounded font-extrabold text-[9px] <?= ($doc_data['status'] === 'PAID') ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>"><?= htmlspecialchars($doc_data['status']) ?></span></div>
                    </div>
                </div>

                <table class="formal-table">
                    <thead>
                        <tr>
                            <th class="w-8 text-center">No</th>
                            <th>Uraian Jasa Kepelabuhanan &amp; Penanganan Terminal</th>
                            <th class="w-16 text-center">Qty</th>
                            <th class="w-16 text-center">Satuan</th>
                            <th class="w-24 text-right">Tarif (Rp)</th>
                            <th class="w-28 text-right">Total (Rp)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($doc_data['items'] as $idx => $it): ?>
                        <tr>
                            <td class="text-center font-bold text-slate-500"><?= $idx + 1 ?></td>
                            <td>
                                <strong class="text-slate-900"><?= htmlspecialchars($it['desc']) ?></strong>
                            </td>
                            <td class="text-center font-mono-code"><?= $it['qty'] ?></td>
                            <td class="text-center"><?= htmlspecialchars($it['unit']) ?></td>
                            <td class="text-right font-mono-code"><?= number_format($it['rate'], 0, ',', '.') ?></td>
                            <td class="text-right font-mono-code font-bold text-slate-900"><?= number_format($it['amount'], 0, ',', '.') ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="bg-slate-50 font-bold">
                            <td colspan="5" class="text-right">Subtotal DPP:</td>
                            <td class="text-right font-mono-code">Rp <?= number_format($doc_data['subtotal'], 0, ',', '.') ?></td>
                        </tr>
                        <tr class="bg-slate-50 font-bold">
                            <td colspan="5" class="text-right">PPN 11% (UU Harmonisasi Perpajakan):</td>
                            <td class="text-right font-mono-code">Rp <?= number_format($doc_data['ppn'], 0, ',', '.') ?></td>
                        </tr>
                        <tr class="bg-slate-50 font-bold">
                            <td colspan="5" class="text-right">Bea Meterai Elektronik Lunas:</td>
                            <td class="text-right font-mono-code">Rp <?= number_format($doc_data['meterai'], 0, ',', '.') ?></td>
                        </tr>
                        <tr class="bg-blue-50/60 font-black text-xs text-slate-900">
                            <td colspan="5" class="text-right uppercase">TOTAL TAGIHAN KESELURUHAN:</td>
                            <td class="text-right font-mono-code text-sm text-blue-900">Rp <?= number_format($doc_data['grand_total'], 0, ',', '.') ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="p-2 bg-slate-50 border border-slate-200 rounded text-[10px] mb-3">
                    <span class="font-bold text-slate-600 uppercase block">Terbilang:</span>
                    <em class="font-bold text-slate-900 font-serif"># <?= htmlspecialchars($doc_data['terbilang']) ?> Rupiah #</em>
                </div>

                <!-- Rekening Pembayaran Bank H2H -->
                <div class="grid grid-cols-2 gap-3 text-[10px] text-slate-600 mb-3">
                    <div class="p-2 bg-slate-50 border border-slate-200 rounded">
                        <strong class="text-slate-800 block mb-0.5">Instruksi Pembayaran Mandiri H2H / Virtual Account:</strong>
                        <div>Bank Mandiri Escrow: <strong>120-00-9812048-1</strong> a.n. PT Multi Terminal Indonesia</div>
                        <div>BCA Virtual Account: <strong>89012 08912304</strong></div>
                    </div>
                    <div class="p-2 bg-slate-50 border border-slate-200 rounded">
                        <strong class="text-slate-800 block mb-0.5">Integrasi Akuntansi ERP:</strong>
                        <div>Faktur ini telah terbit dan tersinkronisasi otomatis dengan <strong>Odoo 17 Enterprise Cloud</strong> melalui host-to-host API REST.</div>
                    </div>
                </div>

            <?php elseif ($type === 'gate_pass'): ?>
                <!-- =========================================================== -->
                <!-- ISI DOKUMEN SURAT JALAN & EIR                               -->
                <!-- =========================================================== -->
                <div class="grid grid-cols-2 gap-3 mb-2 text-[11px]">
                    <div class="bg-slate-50 p-2.5 rounded border border-slate-200 space-y-1">
                        <div class="font-extrabold text-slate-900 border-b border-slate-200 pb-0.5 text-[10.5px] uppercase">Data Armada &amp; Pengemudi</div>
                        <div><span class="text-slate-500">No. Polisi Truk:</span> <strong class="font-mono-code text-amber-900 font-extrabold text-xs"><?= htmlspecialchars($doc_data['license_plate']) ?></strong></div>
                        <div><span class="text-slate-500">Pengemudi:</span> <strong class="text-slate-900"><?= htmlspecialchars($doc_data['driver_name']) ?></strong></div>
                        <div><span class="text-slate-500">Nomor SIM:</span> <span class="font-mono-code"><?= htmlspecialchars($doc_data['driver_sim']) ?></span></div>
                        <div><span class="text-slate-500">Tag RFID UHF:</span> <span class="font-mono-code text-purple-800 font-bold"><?= htmlspecialchars($doc_data['rfid_tid']) ?></span></div>
                        <div><span class="text-slate-500">Lajur Gerbang:</span> <strong class="font-mono-code text-blue-800"><?= htmlspecialchars($doc_data['gate_lane']) ?></strong></div>
                        <div><span class="text-slate-500">Transporter:</span> <span class="text-slate-800 font-bold"><?= htmlspecialchars($doc_data['transporter']) ?></span></div>
                    </div>

                    <div class="bg-slate-50 p-2.5 rounded border border-slate-200 space-y-1">
                        <div class="font-extrabold text-slate-900 border-b border-slate-200 pb-0.5 text-[10.5px] uppercase">Data Peti Kemas &amp; Timbangan VGM</div>
                        <div><span class="text-slate-500">No. Peti Kemas:</span> <strong class="font-mono-code text-blue-900 font-black text-xs"><?= htmlspecialchars($doc_data['container_number']) ?></strong></div>
                        <div><span class="text-slate-500">Spesifikasi:</span> <span class="text-slate-800"><?= htmlspecialchars($doc_data['size_type']) ?></span></div>
                        <div><span class="text-slate-500">No. Segel:</span> <span class="font-mono-code font-bold text-slate-800"><?= htmlspecialchars($doc_data['seal_number']) ?></span></div>
                        <div><span class="text-slate-500">Berat Kotor (Gross):</span> <strong class="font-mono-code text-slate-900"><?= number_format($doc_data['weight_gross'], 0, ',', '.') ?> kg</strong></div>
                        <div><span class="text-slate-500">Berat Bersih (Netto VGM):</span> <strong class="font-mono-code text-emerald-700"><?= number_format($doc_data['weight_net'], 0, ',', '.') ?> kg</strong> (SOLAS OK)</div>
                    </div>
                </div>

                <div class="p-2.5 bg-blue-50/50 border border-blue-200 rounded text-[11px] mb-3">
                    <div class="flex justify-between items-center">
                        <div>
                            <span class="text-[9.5px] font-bold text-blue-800 uppercase block">Disposisi Penempatan Lapangan (Yard Stacking Slot):</span>
                            <strong class="text-slate-900 text-xs font-mono-code font-black"><?= htmlspecialchars($doc_data['yard_slot']) ?></strong>
                        </div>
                        <div class="text-right">
                            <span class="text-[9.5px] font-bold text-blue-800 uppercase block">Alat Berat Penangan:</span>
                            <strong class="text-slate-800"><?= htmlspecialchars($doc_data['equipment']) ?></strong>
                        </div>
                    </div>
                </div>

                <div class="p-2 bg-slate-50 border border-slate-200 rounded text-[10px] text-slate-600 mb-3">
                    <strong>Pemeriksaan Fisik Peti Kemas (EIR Condition):</strong> <?= htmlspecialchars($doc_data['condition']) ?>. Tanda tangan di bawah membuktikan pertukaran alat telah diverifikasi tanpa cacat fisik tampak luar.
                </div>

            <?php elseif ($type === 'cfs_tally'): ?>
                <!-- =========================================================== -->
                <!-- ISI DOKUMEN TALLY SHEET CFS                                -->
                <!-- =========================================================== -->
                <div class="grid grid-cols-2 gap-3 mb-2 text-[11px] bg-slate-50 p-2.5 rounded border border-slate-200">
                    <div>
                        <div><span class="text-slate-500">Nomor Job Order:</span> <strong class="font-mono-code text-slate-900"><?= htmlspecialchars($doc_data['job_no']) ?></strong></div>
                        <div><span class="text-slate-500">Peti Kemas Asal:</span> <strong class="font-mono-code text-blue-900"><?= htmlspecialchars($doc_data['container_number']) ?></strong></div>
                        <div><span class="text-slate-500">Consignee:</span> <strong class="text-slate-800"><?= htmlspecialchars($doc_data['consignee']) ?></strong></div>
                    </div>
                    <div class="text-right">
                        <div><span class="text-slate-500">Lokasi Rampa:</span> <strong class="text-slate-900"><?= htmlspecialchars($doc_data['ramp_id']) ?></strong></div>
                        <div><span class="text-slate-500">Tally Clerk:</span> <strong class="text-slate-800"><?= htmlspecialchars($doc_data['tallyman']) ?></strong></div>
                        <div><span class="text-slate-500">Status:</span> <span class="px-1.5 py-0.2 rounded font-bold text-[9px] <?= ($doc_data['status'] === 'COMPLETED') ? 'bg-emerald-100 text-emerald-800' : 'bg-blue-100 text-blue-800' ?>"><?= htmlspecialchars($doc_data['status']) ?></span></div>
                    </div>
                </div>

                <table class="formal-table">
                    <thead>
                        <tr>
                            <th class="w-8 text-center">No</th>
                            <th>Kode Barcode Palet GS1 SSCC-18</th>
                            <th>Deskripsi Muatan Kargo Koli</th>
                            <th class="w-16 text-center">Koli</th>
                            <th class="w-24 text-right">Berat Koli</th>
                            <th class="w-20 text-center">Kondisi</th>
                            <th class="w-24 text-center">Area LCL</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($doc_data['pallets'] as $idx => $pal): ?>
                        <tr>
                            <td class="text-center font-bold text-slate-500"><?= $idx + 1 ?></td>
                            <td class="font-mono-code font-bold text-blue-900 text-[10px]"><?= htmlspecialchars($pal['sscc']) ?></td>
                            <td><?= htmlspecialchars($pal['desc']) ?></td>
                            <td class="text-center font-mono-code font-bold"><?= $pal['qty'] ?></td>
                            <td class="text-right font-mono-code"><?= $pal['weight'] ?></td>
                            <td class="text-center font-bold text-emerald-700 text-[9.5px]"><?= $pal['cond'] ?></td>
                            <td class="text-center font-mono-code text-slate-700"><?= $pal['slot'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="bg-slate-50 font-black">
                            <td colspan="3" class="text-right uppercase">TOTAL MUATAN TERVERIFIKASI:</td>
                            <td class="text-center font-mono-code"><?= $doc_data['total_koli'] ?> Koli</td>
                            <td class="text-right font-mono-code"><?= $doc_data['total_weight'] ?></td>
                            <td colspan="2" class="text-center text-emerald-700">100% SESUAI</td>
                        </tr>
                    </tbody>
                </table>

            <?php elseif ($type === 'reefer_cert'): ?>
                <!-- =========================================================== -->
                <!-- ISI SERTIFIKAT KEPATUHAN SUHU REEFER (HACCP)                -->
                <!-- =========================================================== -->
                <div class="grid grid-cols-2 gap-3 mb-2 text-[11px] bg-slate-50 p-2.5 rounded border border-slate-200">
                    <div>
                        <div><span class="text-slate-500">No. Peti Kemas:</span> <strong class="font-mono-code text-cyan-900 font-black text-xs"><?= htmlspecialchars($doc_data['container_number']) ?></strong></div>
                        <div><span class="text-slate-500">Shipper:</span> <strong class="text-slate-900"><?= htmlspecialchars($doc_data['shipper']) ?></strong></div>
                        <div><span class="text-slate-500">Komoditas Kargo:</span> <strong class="text-slate-800"><?= htmlspecialchars($doc_data['commodity']) ?></strong></div>
                    </div>
                    <div class="text-right">
                        <div><span class="text-slate-500">Titik Soket Listrik:</span> <strong class="font-mono-code text-slate-900"><?= htmlspecialchars($doc_data['socket_id']) ?></strong></div>
                        <div><span class="text-slate-500">Durasi Terhubung:</span> <strong class="text-slate-800"><?= htmlspecialchars($doc_data['total_hours']) ?></strong></div>
                        <div><span class="text-slate-500">Total Daya Terpakai:</span> <strong class="font-mono-code text-slate-900"><?= htmlspecialchars($doc_data['total_kwh']) ?></strong></div>
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-2 text-center text-xs mb-3">
                    <div class="p-2 rounded bg-cyan-50 border border-cyan-200">
                        <span class="text-[9.5px] font-bold text-cyan-800 uppercase block">Suhu Target (Set Point):</span>
                        <strong class="font-mono-code text-base text-cyan-950 font-black"><?= htmlspecialchars($doc_data['set_point']) ?></strong>
                    </div>
                    <div class="p-2 rounded bg-emerald-50 border border-emerald-200">
                        <span class="text-[9.5px] font-bold text-emerald-800 uppercase block">Rata-Rata Suhu Pasokan:</span>
                        <strong class="font-mono-code text-base text-emerald-950 font-black"><?= htmlspecialchars($doc_data['avg_temp']) ?></strong>
                    </div>
                    <div class="p-2 rounded bg-blue-50 border border-blue-200">
                        <span class="text-[9.5px] font-bold text-blue-800 uppercase block">Fluktuasi Min / Max:</span>
                        <strong class="font-mono-code text-xs text-blue-950 font-bold"><?= htmlspecialchars($doc_data['temp_min']) ?> / <?= htmlspecialchars($doc_data['temp_max']) ?></strong>
                    </div>
                </div>

                <div class="p-2 bg-emerald-50/70 border border-emerald-300 rounded text-[10.5px] text-emerald-900 mb-3">
                    <strong>Pernyataan Kepatuhan HACCP:</strong> <?= htmlspecialchars($doc_data['compliance']) ?>. Tidak terdeteksi lonjakan suhu (<em>temperature abuse</em>) melampaui toleransi 2.0°C sepanjang masa penyimpanan di reefer yard CIDP 35 Ha.
                </div>

            <?php elseif ($type === 'ba_sop'): ?>
                <!-- =========================================================== -->
                <!-- ISI BERITA ACARA PENOLAKAN / PENYELESAIAN SOP GATE          -->
                <!-- =========================================================== -->
                <?php $baRej = !empty($doc_data['is_reject']); ?>
                <div class="p-3 rounded border mb-3 <?= $baRej ? 'bg-rose-50 border-rose-300 text-rose-950' : 'bg-emerald-50 border-emerald-300 text-emerald-950' ?>">
                    <div class="text-[9px] font-black uppercase tracking-wider <?= $baRej ? 'text-rose-700' : 'text-emerald-700' ?>">Keputusan Resmi Gate Automation &amp; TOC CIDP</div>
                    <div class="text-xs font-black mt-0.5"><?= htmlspecialchars($doc_data['decision_label']) ?></div>
                </div>

                <table class="formal-table mb-3">
                    <thead>
                        <tr>
                            <th colspan="2">Data Armada &amp; Peti Kemas</th>
                            <th colspan="2">Parameter Deteksi &amp; Otorisasi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="font-bold text-slate-600 w-32">No. Berita Acara</td>
                            <td class="font-mono-code font-bold"><?= htmlspecialchars($doc_data['doc_no']) ?></td>
                            <td class="font-bold text-slate-600 w-32">Kode Anomali</td>
                            <td class="font-mono-code font-bold <?= $baRej ? 'text-rose-700' : 'text-emerald-700' ?>"><?= htmlspecialchars($doc_data['anomaly_code']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-600">Kode Pre-Gate</td>
                            <td class="font-mono-code font-bold"><?= htmlspecialchars($doc_data['pre_gate_code']) ?></td>
                            <td class="font-bold text-slate-600">Kendala Terdeteksi</td>
                            <td class="font-bold"><?= htmlspecialchars($doc_data['anomaly_title']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-600">No. Polisi Truk</td>
                            <td class="font-mono-code font-black"><?= htmlspecialchars($doc_data['truck_plate']) ?></td>
                            <td class="font-bold text-slate-600">Waktu Keputusan</td>
                            <td class="font-mono-code"><?= htmlspecialchars($doc_data['timestamp']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-600">No. Peti Kemas</td>
                            <td class="font-mono-code font-black text-blue-900"><?= htmlspecialchars($doc_data['container_number']) ?></td>
                            <td class="font-bold text-slate-600">Pengemudi / Mitra</td>
                            <td><?= htmlspecialchars($doc_data['driver_name']) ?> &bull; <?= htmlspecialchars($doc_data['company']) ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="p-2.5 bg-slate-50 border border-slate-300 rounded text-[11px] mb-3">
                    <span class="font-extrabold text-slate-800 block uppercase text-[9.5px] mb-0.5">Tindakan SOP &amp; Instruksi Lapangan:</span>
                    <div><?= htmlspecialchars($doc_data['action_taken']) ?></div>
                </div>

            <?php elseif ($type === 'eseal_bap'): ?>
                <!-- =========================================================== -->
                <!-- ISI BERITA ACARA PENGAWASAN SMART GPS E-SEAL (JT701)        -->
                <!-- =========================================================== -->
                <?php $esBreach = !empty($doc_data['is_breach']); $esUnlockDoc = !empty($doc_data['is_unlocked']); ?>
                <div class="p-3 rounded border mb-3 <?= $esBreach ? 'bg-rose-50 border-rose-300 text-rose-950' : ($esUnlockDoc ? 'bg-emerald-50 border-emerald-300 text-emerald-950' : 'bg-sky-50 border-sky-300 text-slate-950') ?>">
                    <div class="text-[9px] font-black uppercase tracking-wider <?= $esBreach ? 'text-rose-700' : ($esUnlockDoc ? 'text-emerald-700' : 'text-[#0170b9]') ?>">Status Pengawasan PLP Koridor (PER-09/BC/2020)</div>
                    <div class="text-xs font-black mt-0.5"><?= $esBreach ? 'ALARM TAMPER AKTIF — KAWAT TERPUTUS / DEVIASI GEOFENCE' : ($esUnlockDoc ? 'SEGEL E-SEAL DIBUKA SAH DI GEOFENCE CIDP (SPPB VERIFIED)' : 'KAWAT SEGEL UTUH (LOCKED GPS) &amp; KORIDOR GEOFENCE AMAN') ?></div>
                </div>

                <table class="formal-table mb-3">
                    <tbody>
                        <tr>
                            <td class="font-bold text-slate-600 w-36">ID Smart GPS E-Seal</td>
                            <td class="font-mono-code font-bold"><?= htmlspecialchars($doc_data['seal_id']) ?></td>
                            <td class="font-bold text-slate-600 w-36">Status Kawat</td>
                            <td class="font-mono-code font-black <?= $esBreach ? 'text-rose-700' : 'text-emerald-700' ?>"><?= htmlspecialchars($doc_data['wire_status']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-600">No. Peti Kemas</td>
                            <td class="font-mono-code font-black text-blue-900"><?= htmlspecialchars($doc_data['container_number']) ?></td>
                            <td class="font-bold text-slate-600">Status Geofence</td>
                            <td class="font-bold"><?= htmlspecialchars($doc_data['geofence_label']) ?></td>
                        </tr>
                        <tr>
                            <td class="font-bold text-slate-600">Pemilik Barang</td>
                            <td class="font-bold"><?= htmlspecialchars($doc_data['owner_company']) ?></td>
                            <td class="font-bold text-slate-600">Waktu Telemetri</td>
                            <td class="font-mono-code"><?= htmlspecialchars($doc_data['timestamp']) ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="p-2.5 bg-slate-50 border border-slate-300 rounded text-[11px] mb-3">
                    <span class="font-extrabold text-slate-800 block uppercase text-[9.5px] mb-0.5">Catatan Kejadian Telemetri &amp; Pabean:</span>
                    <div><?= htmlspecialchars($doc_data['notes']) ?></div>
                </div>

            <?php endif; ?>

            <!-- =============================================================== -->
            <!-- PENGESAHAN DOKUMEN PERUSAHAAN (STEMPEL, QR & TANDA TANGAN)      -->
            <!-- =============================================================== -->
            <div class="pt-2 border-t-2 border-slate-800 mt-2">
                <div class="flex items-end justify-between">
                    <!-- QR Code Keabsahan Integritas -->
                    <div class="flex items-center gap-2">
                        <div id="docRealQrBox" class="w-16 h-16 border border-slate-300 p-1 bg-white flex items-center justify-center flex-shrink-0 overflow-hidden">
                            <i class="fa-solid fa-qrcode text-4xl text-slate-800"></i>
                        </div>
                        <div class="text-[8.5px] text-slate-500 leading-snug">
                            <div class="font-extrabold text-slate-900 uppercase">Keabsahan Dokumen Elektronik</div>
                            <div>Diterbitkan oleh CIDP DPMS Core Database sesuai UU ITE No. 11/2008.</div>
                            <div class="font-mono-code font-bold text-slate-800 mt-0.5"><?= ($type === 'gate_pass' && !empty($doc_data['pre_gate_code'])) ? htmlspecialchars($doc_data['pre_gate_code'] . ' • SIKLUS #' . (int)($doc_data['cycle_no'] ?? 1)) : ('SHA256-' . substr(md5($doc_data['doc_no']), 0, 16)) ?></div>
                        </div>
                    </div>

                    <!-- Tanda Tangan 1: Driver / Customer (Khusus Gate Pass) -->
                    <?php if ($type === 'gate_pass'): ?>
                    <div class="text-center w-36">
                        <div class="text-[8.5px] font-bold text-slate-500 uppercase">Diterima Oleh Pengemudi:</div>
                        <div class="h-14 flex items-center justify-center">
                            <span class="font-signature text-xl text-slate-900"><?= htmlspecialchars($doc_data['driver_name']) ?></span>
                        </div>
                        <div class="border-t border-slate-400 pt-0.5">
                            <div class="text-[9px] font-black text-slate-900"><?= htmlspecialchars($doc_data['driver_name']) ?></div>
                            <div class="text-[7.5px] text-slate-500">Transporter Driver</div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Tanda Tangan Utama & Stempel Basah Digital Vektor -->
                    <div class="text-center relative w-48">
                        <div class="text-[8.5px] font-bold text-slate-500 uppercase">Cikarang, <?= $doc_date ?></div>
                        <div class="text-[9px] font-extrabold text-slate-900">
                            <?= ($type === 'invoice') ? 'Head of Commercial & Billing' : (($type === 'cfs_tally') ? 'Head of CFS & Warehousing' : (($type === 'gate_pass' || $type === 'ba_sop') ? 'Kepala Operasional Gerbang' : (($type === 'eseal_bap') ? 'Pejabat Pengawas Pabean & E-Seal' : 'QA & Cold Chain Compliance'))) ?>
                        </div>
                        <div class="h-14 flex items-center justify-center relative my-0.5">
                            <!-- Stempel Basah Vektor Biru Pelindo / MTI -->
                            <svg viewBox="0 0 120 120" width="62" height="62" class="absolute opacity-85" style="transform: rotate(-4deg);">
                                <circle cx="60" cy="60" r="54" fill="#f0f7ff" fill-opacity="0.5" stroke="#002f5e" stroke-width="2.5"/>
                                <circle cx="60" cy="60" r="49" fill="none" stroke="#002f5e" stroke-width="1" stroke-dasharray="3 2"/>
                                <rect x="14" y="47" width="92" height="24" rx="3" fill="#002f5e" fill-opacity="0.1" stroke="#002f5e" stroke-width="1.3"/>
                                <text x="60" y="61" font-size="10" font-weight="900" fill="#002f5e" text-anchor="middle" letter-spacing="1">VERIFIED</text>
                                <text x="60" y="34" font-size="6.5" font-weight="800" fill="#002f5e" text-anchor="middle">CIDP DRY PORT 35HA</text>
                                <text x="60" y="88" font-size="6" font-weight="700" fill="#002f5e" text-anchor="middle">PT MULTI TERMINAL</text>
                            </svg>
                            <span class="font-signature text-2xl text-slate-900 relative z-10">
                                <?= ($type === 'invoice') ? 'Afriansayah Ayubi' : (($type === 'cfs_tally') ? 'Juan Gamaliel' : (($type === 'gate_pass' || $type === 'ba_sop') ? 'Armansyah M.' : (($type === 'eseal_bap') ? 'Hendra Kusuma' : 'Naufal Andika H.'))) ?>
                            </span>
                        </div>
                        <div class="border-t border-slate-700 pt-0.5">
                            <div class="text-[9.5px] font-black text-slate-900">
                                <?= ($type === 'invoice') ? 'AFRIANSAYAH AYUBI, S.Log.' : (($type === 'cfs_tally') ? 'JUAN GAMALIEL, S.Log.' : (($type === 'gate_pass' || $type === 'ba_sop') ? 'ARMANSYAH MUCHTARROM, S.T.' : (($type === 'eseal_bap') ? 'HENDRA KUSUMA, S.E.' : 'NAUFAL ANDIKA HEDITYA, S.Log.'))) ?>
                            </div>
                            <div class="text-[7.5px] text-slate-500">PT Multi Terminal Indonesia</div>
                        </div>
                    </div>
                </div>
            </div>

        <?php endif; ?>

    </main>

    <script src="assets/vendor/qrcode.min.js"></script>
    <script>
        (function() {
            const box = document.getElementById('docRealQrBox');
            const qrVal = <?= json_encode((string)(($type === 'gate_pass' && !empty($doc_data['pre_gate_code'])) ? $doc_data['pre_gate_code'] : ($doc_data['doc_no'] ?? 'CIDP-DOC'))) ?>;
            if (box && typeof QRCode !== 'undefined' && qrVal) {
                box.innerHTML = '';
                try {
                    new QRCode(box, {
                        text: qrVal,
                        width: 56,
                        height: 56,
                        colorDark: '#0f172a',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                } catch (e) {}
            }
        })();
    </script>
    <?php if ($type === 'gate_pass' && $doc_format === 'label'): ?>
    <script src="assets/vendor/JsBarcode.all.min.js"></script>
    <script>
        (function() {
            var lblVal = <?= json_encode((string)($doc_data['pre_gate_code'] ?: ($doc_data['container_number'] ?: $doc_data['license_plate']))) ?>;
            var qrBox = document.getElementById('docLabelQrBox');
            if (qrBox && typeof QRCode !== 'undefined' && lblVal) {
                try {
                    qrBox.innerHTML = '';
                    new QRCode(qrBox, {
                        text: lblVal,
                        width: 132,
                        height: 132,
                        colorDark: '#0f172a',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                } catch (e) {}
            }
            var bcSvg = document.getElementById('docLabelBarcodeSvg');
            if (bcSvg && typeof JsBarcode !== 'undefined' && lblVal) {
                try {
                    JsBarcode(bcSvg, lblVal, {
                        format: 'CODE128',
                        width: 2.0,
                        height: 48,
                        displayValue: true,
                        fontSize: 11,
                        font: 'monospace',
                        lineColor: '#004b87',
                        margin: 4
                    });
                } catch (e) {}
            }
        })();
    </script>
    <?php endif; ?>
    <?php if ($auto_print): ?>
    <script>
        window.addEventListener('load', function() {
            setTimeout(function() {
                window.print();
            }, 500);
        });
    </script>
    <?php endif; ?>

</body>
</html>
