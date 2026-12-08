<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Pre-Advice, Idempotency & Dead Letter Queue (DLQ) Helper
 * File: api/preadvice_helper.php
 *
 * Konsep: truk & kontainer sudah terdaftar (pre-advice / booking / DO) SEBELUM tiba,
 * berstatus "di luar dry port". Proses di dalam dry port baru dimulai ketika
 * sensor (ANPR/OCR/RFID) memicu event TRUCK_GATE_ARRIVAL.
 */

require_once __DIR__ . '/dryport_flow_engine.php';
require_once __DIR__ . '/odoo_sync_helper.php';

/** Exception untuk payload yang ditolak (kontrak/validasi) -> masuk DLQ, HTTP 422 */
class IngestRejection extends Exception {
    public array $anomalyMeta = [];
    public function __construct(string $message = '', array $anomalyMeta = [], int $code = 0, ?Throwable $previous = null) {
        parent::__construct($message, $code, $previous);
        $this->anomalyMeta = $anomalyMeta;
    }
}

/**
 * Katalog 6 Anomali Operasional Nyata di Lapangan (Gate, Timbangan VGM, Segel, Bea Cukai, & OCR)
 * Digunakan untuk menyuntikkan variasi data tidak sempurna (anomali) pada antrean database pre-advice
 * beserta SOP Penolakan (Turn-Back) dan SOP Penyelesaian (Override / Koreksi / Amandemen).
 */
function cidp_preadvice_anomalies_catalog(): array {
    $validAltBox = 'HLCU994012' . iso6346_check_digit('HLCU994012');
    return [
        2 => [
            'anomaly_code'        => 'DOC_DO_EXPIRED',
            'anomaly_title'       => 'Dokumen e-DO Kadaluarsa & Billing PIB Belum Lunas',
            'anomaly_stage'       => 'GATE_IN',
            'anomaly_notes'       => 'Masa berlaku Electronic Delivery Order (DO) telah habis H-2 & billing pajak PIB belum terkonfirmasi di portal Inaportnet/CEISA. Palang Gate Inbound otomatis terkunci (Hard Interlock).',
            'declared_weight_kg'  => 24800.00,
            'actual_weight_kg'    => 24950.00,
            'seal_number'         => 'SL-MAEU-77102',
            'actual_seal_ocr'     => 'SL-MAEU-77102',
            'actual_container_ocr'=> null,
            'sop_reject'          => 'Tolak Masuk Terminal & Terbitkan Berita Acara Putar Balik (Gate Turn-Back Slip) via Jalur Darurat Gate.',
            'sop_resolve'         => 'Verifikasi Bukti Perpanjangan e-DO (DO-EXT) & Bukti Bayar Billing PIB di Klinik Dokumen Gate, lalu Buka Interlock Palang.'
        ],
        5 => [
            'anomaly_code'        => 'CONTAINER_MISMATCH',
            'anomaly_title'       => 'Nomor Kontainer Fisik OCR ≠ Dokumen Pre-Advice (Salah Angkut)',
            'anomaly_stage'       => 'GATE_IN',
            'anomaly_notes'       => "Kamera OCR Gate membaca fisik kontainer {$validAltBox}, berbeda dengan nomor kontainer yang terdaftar pada dokumen EDI COPARN / Surat Jalan (tertukar saat pemuatan di pabrik shipper Cikarang).",
            'declared_weight_kg'  => 27400.00,
            'actual_weight_kg'    => 27520.00,
            'seal_number'         => 'SL-HLCU-55205',
            'actual_seal_ocr'     => 'SL-HLCU-55205',
            'actual_container_ocr'=> $validAltBox,
            'sop_reject'          => 'Tolak Truk Masuk & Perintahkan Pengemudi Kembali ke Gudang Shipper untuk Menukar Kontainer Sesuai Booking.',
            'sop_resolve'         => 'Proses Amandemen Manifest B/L & Pre-Advice (Sinkronisasi Nomor Kontainer Fisik OCR) atas Persetujuan Pelayaran, lalu Buka Gate.'
        ],
        8 => [
            'anomaly_code'        => 'VGM_OVERWEIGHT',
            'anomaly_title'       => 'Selisih Berat Timbangan 80T SOLAS VGM > 5% & Overload (39.250 kg)',
            'anomaly_stage'       => 'WEIGHBRIDGE',
            'anomaly_notes'       => 'Sensor Load-Cell Jembatan Timbang 80T mencatat berat aktual 39.250 kg vs deklarasi B/L 26.000 kg (Deviasi +51,0%, melampaui batas toleransi SOLAS Bab VI Reg 2 ±5% dan batas beban gandar 35 Ton). Work Order Reach Stacker RS-02 diblokir otomatis.',
            'declared_weight_kg'  => 26000.00,
            'actual_weight_kg'    => 39250.00,
            'seal_number'         => 'SL-CMAU-88108',
            'actual_seal_ocr'     => 'SL-CMAU-88108',
            'actual_container_ocr'=> null,
            'sop_reject'          => 'Tolak Penumpukan Yard (Safety Hold) & Putar Balik Truk untuk Pengurangan Muatan (Stripping Sebagian).',
            'sop_resolve'         => 'Terbitkan Sertifikat SOLAS VGM Amendment (Revisi Deklarasi Berat + Biaya Timbang Ulang Rp 150.000) & Buka Blokir Lift-Off RS-02.'
        ],
        11 => [
            'anomaly_code'        => 'SEAL_TAMPERED',
            'anomaly_title'       => 'Segel Pelayaran Putus / Nomor E-Seal Tidak Cocok & Dinding Penyok',
            'anomaly_stage'       => 'GATE_IN',
            'anomaly_notes'       => 'Pemeriksaan Gate Inspection mendeteksi segel pelayaran putus (terbaca TAMPERED-BROKEN vs dokumen SL-HLCU-99111) serta penyok pada panel samping kanan (Damage Grade C).',
            'declared_weight_kg'  => 25200.00,
            'actual_weight_kg'    => 25180.00,
            'seal_number'         => 'SL-HLCU-99111',
            'actual_seal_ocr'     => 'TAMPERED-BROKEN',
            'actual_container_ocr'=> null,
            'sop_reject'          => 'Tolak Serah Terima Kontainer Cacat / Tanpa Segel Sah agar Tanggung Jawab Klaim Tidak Beralih ke Dry Port.',
            'sop_resolve'         => 'Terbitkan EIR Damage Report (Ditandatangani Sopir), Pasang Segel Pengganti Resmi (RESEAL-CIDP) & Arahkan ke Blok E (Karantina/Behandle).'
        ],
        15 => [
            'anomaly_code'        => 'CUSTOMS_DOC_MISMATCH',
            'anomaly_title'       => 'Dokumen BC 2.3 / HS Code Tidak Sinkron CEISA 4.0 (Red Line Hold)',
            'anomaly_stage'       => 'CUSTOMS',
            'anomaly_notes'       => 'Validasi Host-to-Host DJBC CEISA 4.0 menolak rilis SPPB otomatis karena kode HS komoditas & jumlah kemasan pada Packing List tidak cocok dengan pemberitahuan pabean BC 2.3.',
            'declared_weight_kg'  => 29100.00,
            'actual_weight_kg'    => 29150.00,
            'seal_number'         => 'SL-CMAU-44015',
            'actual_seal_ocr'     => 'SL-CMAU-44015',
            'actual_container_ocr'=> null,
            'sop_reject'          => 'Bekukan Pengeluaran Barang (Customs Red-Line Lock) & Tolak Permohonan Rilis Gate-Out.',
            'sop_resolve'         => 'Laksanakan Pemeriksaan Fisik Jalur Merah di Behandle Blok E (FL-02 & X-Ray), Terbitkan Nota Pembetulan BC 2.3 & Rilis SPPB.'
        ],
        18 => [
            'anomaly_code'        => 'OCR_CHECKDIGIT_ERROR',
            'anomaly_title'       => 'Stiker Nomor Kontainer Rusak / Check Digit ISO 6346 Gagal Validasi',
            'anomaly_stage'       => 'GATE_IN',
            'anomaly_notes'       => 'Kamera OCR Gate membaca nomor kontainer TGHU9186669 (Check Digit Modulo-11 tidak valid karena stiker angka terakhir terkelupas akibat cuaca).',
            'declared_weight_kg'  => 22400.00,
            'actual_weight_kg'    => 22450.00,
            'seal_number'         => 'SL-TGHU-31018',
            'actual_seal_ocr'     => 'SL-TGHU-31018',
            'actual_container_ocr'=> 'TGHU9186669',
            'sop_reject'          => 'Tolak Masuk Otomatis & Instruksikan Ekspedisi Memperbaiki Marka Identitas Standar ISO 6346.',
            'sop_resolve'         => 'Verifikasi Fisik Plat CSC Baja Kontainer oleh Petugas Gate, Koreksi Check Digit ISO 6346 di Sistem & Buka Palang.'
        ],
    ];
}

function cidp_get_anomaly_meta(?string $code): ?array {
    if (!$code) return null;
    foreach (cidp_preadvice_anomalies_catalog() as $item) {
        if ($item['anomaly_code'] === $code) return $item;
    }
    if ($code === 'GATE_OUT_INTERLOCK_BLOCK') {
        return [
            'anomaly_code'  => 'GATE_OUT_INTERLOCK_BLOCK',
            'anomaly_title' => 'Penahanan Gate-Out: Faktur Belum Lunas / SPPB Belum Terbit',
            'anomaly_stage' => 'GATE_OUT',
            'anomaly_notes' => 'Interlock Gate-Out mengunci palang keluar karena kontainer masih memiliki tagihan PENDING di Odoo 17 ERP atau status pabean belum SPPB_CLEARED.',
            'sop_reject'    => 'Tolak Gate-Out & Tahan Truk di Area Buffer Outbound hingga Kewajiban Diselesaikan.',
            'sop_resolve'   => 'Lunasi Tagihan H2H / Otorisasi Jaminan Korporat & Rilis SPPB, lalu Buka Palang Gate-Out.'
        ];
    }
    if ($code === 'UNREGISTERED_TRUCK_REJECT') {
        return [
            'anomaly_code'  => 'UNREGISTERED_TRUCK_REJECT',
            'anomaly_title' => 'Truk & Kontainer Ilegal / Tidak Terdaftar di Pre-Advice EDI',
            'anomaly_stage' => 'GATE_IN',
            'anomaly_notes' => 'Sensor ANPR & RFID Gate mendeteksi truk tanpa booking Pre-Advice (EDI COPARN / Surat Jalan tidak ditemukan di database).',
            'sop_reject'    => 'Tolak Akses Gate (Lockout), Cetak Berita Acara Penolakan & Putar Balik via Jalur Darurat.',
            'sop_resolve'   => 'Daftarkan Pre-Advice Darurat (Manual Gate Registration) setelah Verifikasi Dokumen Fisik B/L & DO.'
        ];
    }
    return null;
}

/** Daftar Master Armada & MHE Terminal CIDP 35 Ha (SSoT sinkron dengan Digital Twin 2D/3D, Simulator 3D, CFS & Yard) */
function cidp_master_equipment_fleet(): array {
    return [
        // 4 Unit Reach Stacker 45T (Koridor Yard, Empty Depot, Reefer, South Haul)
        ['equipment_id' => 'RS-01',     'equipment_type' => 'REACH_STACKER',     'brand_model' => 'Kalmar DRG450-65S5',             'operator_name' => 'Budi Santoso',    'operator_id' => 'OP-001', 'gps_x' => 270.00, 'gps_y' => 175.00, 'last_block' => 'A',      'fuel_percent' => 85,  'hours_today' => 4.2],
        ['equipment_id' => 'RS-02',     'equipment_type' => 'REACH_STACKER',     'brand_model' => 'Kalmar DRG450-65S5',             'operator_name' => 'Agus Setiawan',   'operator_id' => 'OP-002', 'gps_x' => 490.00, 'gps_y' => 175.00, 'last_block' => 'B',      'fuel_percent' => 84,  'hours_today' => 5.1],
        ['equipment_id' => 'RS-03',     'equipment_type' => 'REACH_STACKER',     'brand_model' => 'Kalmar DRG450-65S5',             'operator_name' => 'Rudi Hermawan',   'operator_id' => 'OP-003', 'gps_x' => 770.00, 'gps_y' => 175.00, 'last_block' => 'REEFER', 'fuel_percent' => 78,  'hours_today' => 3.4],
        ['equipment_id' => 'RS-04',     'equipment_type' => 'REACH_STACKER',     'brand_model' => 'Kalmar DRG450-65S5',             'operator_name' => 'Slamet Riyadi',   'operator_id' => 'OP-005', 'gps_x' => 270.00, 'gps_y' => 545.00, 'last_block' => 'C',      'fuel_percent' => 90,  'hours_today' => 2.8],

        // 5 Unit RTG / E-RTG Zero-Emission (Rail Siding KA Pasoso + Blok Yard A, B, C, D)
        ['equipment_id' => 'RTG-01',    'equipment_type' => 'RTG_CRANE',         'brand_model' => 'Konecranes RMGC Rail Gantry',    'operator_name' => 'Joko Susilo',     'operator_id' => 'OP-004', 'gps_x' => 600.00, 'gps_y' => 625.00, 'last_block' => 'RAIL',   'fuel_percent' => 100, 'hours_today' => 6.0],
        ['equipment_id' => 'RTG-02',    'equipment_type' => 'RTG_CRANE',         'brand_model' => 'Konecranes Zero-Emission E-RTG', 'operator_name' => 'Hendra Wijaya',   'operator_id' => 'OP-006', 'gps_x' => 270.00, 'gps_y' => 250.00, 'last_block' => 'A',      'fuel_percent' => 100, 'hours_today' => 5.4],
        ['equipment_id' => 'RTG-03',    'equipment_type' => 'RTG_CRANE',         'brand_model' => 'Konecranes Zero-Emission E-RTG', 'operator_name' => 'Dedi Kurniawan',  'operator_id' => 'OP-007', 'gps_x' => 490.00, 'gps_y' => 250.00, 'last_block' => 'B',      'fuel_percent' => 100, 'hours_today' => 4.9],
        ['equipment_id' => 'RTG-04',    'equipment_type' => 'RTG_CRANE',         'brand_model' => 'Konecranes Zero-Emission E-RTG', 'operator_name' => 'Wahyu Pratama',   'operator_id' => 'OP-008', 'gps_x' => 270.00, 'gps_y' => 470.00, 'last_block' => 'C',      'fuel_percent' => 100, 'hours_today' => 4.1],
        ['equipment_id' => 'RTG-05',    'equipment_type' => 'RTG_CRANE',         'brand_model' => 'Konecranes Zero-Emission E-RTG', 'operator_name' => 'Fajar Nugroho',   'operator_id' => 'OP-009', 'gps_x' => 490.00, 'gps_y' => 470.00, 'last_block' => 'D',      'fuel_percent' => 100, 'hours_today' => 3.7],

        // 4 Unit Forklift Elektrik Gudang CFS & Karantina Behandle (Linde E-Series 2.5T - 5.0T)
        ['equipment_id' => 'FL-01',     'equipment_type' => 'ELECTRIC_FORKLIFT', 'brand_model' => 'Linde E35 Electric 3.5T',        'operator_name' => 'Ahmad Fauzi',     'operator_id' => 'OP-010', 'gps_x' => 140.00, 'gps_y' => 240.00, 'last_block' => 'CFS',    'fuel_percent' => 84,  'hours_today' => 4.6],
        ['equipment_id' => 'FL-02',     'equipment_type' => 'ELECTRIC_FORKLIFT', 'brand_model' => 'Linde E50 Heavy Electric 5.0T',  'operator_name' => 'Taufik Hidayat',  'operator_id' => 'OP-011', 'gps_x' => 835.00, 'gps_y' => 470.00, 'last_block' => 'E',      'fuel_percent' => 88,  'hours_today' => 3.9],
        ['equipment_id' => 'FL-03',     'equipment_type' => 'ELECTRIC_FORKLIFT', 'brand_model' => 'Linde E35 Electric 3.5T',        'operator_name' => 'Irwan Maulana',   'operator_id' => 'OP-012', 'gps_x' => 148.00, 'gps_y' => 310.00, 'last_block' => 'CFS',    'fuel_percent' => 91,  'hours_today' => 5.0],
        ['equipment_id' => 'FL-04',     'equipment_type' => 'ELECTRIC_FORKLIFT', 'brand_model' => 'Linde E25 Reach Truck 2.5T',     'operator_name' => 'Eko Prasetyo',    'operator_id' => 'OP-013', 'gps_x' => 90.00,  'gps_y' => 350.00, 'last_block' => 'CFS',    'fuel_percent' => 79,  'hours_today' => 4.3],

        // 2 Unit Head Truck Langsir Internal (Terminal Shuttle Tractor CFS <-> Rail <-> Bea Cukai)
        ['equipment_id' => 'CDP-TT-01', 'equipment_type' => 'TERMINAL_TRACTOR',  'brand_model' => 'Kalmar Ottawa T2 Shuttle',       'operator_name' => 'Yusuf Hakim',     'operator_id' => 'OP-014', 'gps_x' => 360.00, 'gps_y' => 585.00, 'last_block' => 'RAIL',   'fuel_percent' => 86,  'hours_today' => 5.5],
        ['equipment_id' => 'CDP-TT-02', 'equipment_type' => 'TERMINAL_TRACTOR',  'brand_model' => 'Terberg YT220 Terminal Tractor', 'operator_name' => 'Bambang Hermawan','operator_id' => 'OP-015', 'gps_x' => 635.00, 'gps_y' => 470.00, 'last_block' => 'E',      'fuel_percent' => 82,  'hours_today' => 4.8],
    ];
}

/** Membuat tabel pendukung & melebarkan enum status (idempotent, aman dipanggil berulang) */
function cidp_schema_stamp_path(string $scope): string {
    $dbKey = defined('DB_NAME') ? DB_NAME : 'cidp';
    return rtrim(sys_get_temp_dir(), '/\\') . '/cidp_schema_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $scope) . '_v4_' . md5($dbKey . '|' . __DIR__) . '.flag';
}

function cidp_invalidate_schema_cache(): void {
    foreach (['integration', 'intermodal', 'odoo_billing', 'block_ops'] as $scope) {
        $f = cidp_schema_stamp_path($scope);
        if (is_file($f)) @unlink($f);
    }
    $legacyOdoo = rtrim(sys_get_temp_dir(), '/\\') . '/cidp_odoo_schema_v2_' . md5(__DIR__) . '.flag';
    if (is_file($legacyOdoo)) @unlink($legacyOdoo);
    $legacyIntermodal = rtrim(sys_get_temp_dir(), '/\\') . '/cidp_intermodal_schema_v2_' . md5(__DIR__) . '.flag';
    if (is_file($legacyIntermodal)) @unlink($legacyIntermodal);
}

function ensure_integration_schema(PDO $pdo, bool $force = false): void {
    static $done = false;
    if (!$force && $done) {
        return;
    }
    $stamp = cidp_schema_stamp_path('integration_v4');
    if (!$force && is_file($stamp) && (time() - (int)@filemtime($stamp)) < 300) {
        $done = true;
        return;
    }
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS preadvice (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pre_gate_code VARCHAR(20) NOT NULL UNIQUE,
        truck_plate VARCHAR(20) NOT NULL,
        rfid_tag VARCHAR(50) NULL,
        driver_name VARCHAR(100) NULL,
        company VARCHAR(100) NULL,
        job_type ENUM('drop_off','pick_up') NOT NULL DEFAULT 'drop_off',
        do_number VARCHAR(50) NULL,
        container_number VARCHAR(20) NOT NULL,
        iso_code VARCHAR(10) NULL,
        size_type VARCHAR(30) NULL,
        cargo_type ENUM('dry','reefer','dg','lcl','empty') NOT NULL DEFAULT 'dry',
        owner_company VARCHAR(100) NULL,
        target_block VARCHAR(15) NULL,
        eta DATETIME NULL,
        status ENUM('SCHEDULED','ARRIVED','CANCELLED') NOT NULL DEFAULT 'SCHEDULED',
        source VARCHAR(30) NOT NULL DEFAULT 'EDI-940',
        arrived_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_plate (truck_plate), KEY idx_container (container_number), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS integration_dlq (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_id VARCHAR(60) NULL,
        event_type VARCHAR(40) NULL,
        source_device VARCHAR(60) NULL,
        reason VARCHAR(255) NOT NULL,
        payload_json MEDIUMTEXT NULL,
        retry_count INT NOT NULL DEFAULT 0,
        status ENUM('QUARANTINED','RESOLVED','DISCARDED') NOT NULL DEFAULT 'QUARANTINED',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS processed_events (
        event_id VARCHAR(60) PRIMARY KEY,
        event_type VARCHAR(40) NULL,
        response_json MEDIUMTEXT NULL,
        processed_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS reefer_telemetry (
        id INT AUTO_INCREMENT PRIMARY KEY,
        container_number VARCHAR(20) NOT NULL,
        socket_id VARCHAR(20) NULL,
        set_temp_c DECIMAL(5,1) NULL,
        supply_temp_c DECIMAL(5,1) NULL,
        return_temp_c DECIMAL(5,1) NULL,
        humidity_pct DECIMAL(5,1) NULL,
        power_kw DECIMAL(6,2) NULL,
        kwh_consumed DECIMAL(8,2) NULL,
        status ENUM('NORMAL','ALARM','UNPLUGGED','PLUGGED','PENDING_PLUG') NOT NULL DEFAULT 'NORMAL',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cn (container_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    try {
        $rfStatCol = $pdo->query("SHOW COLUMNS FROM reefer_telemetry LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($rfStatCol && strpos((string)($rfStatCol['Type'] ?? ''), "'UNPLUGGED'") === false) {
            $pdo->exec("ALTER TABLE reefer_telemetry MODIFY status ENUM('NORMAL','ALARM','UNPLUGGED','PLUGGED','PENDING_PLUG') NOT NULL DEFAULT 'NORMAL'");
        }
        $pdo->exec("UPDATE reefer_telemetry SET status = 'UNPLUGGED' WHERE status = ''");
        foreach ([
            'return_temp_c' => 'DECIMAL(5,1) NULL DEFAULT NULL',
            'humidity_pct'  => 'DECIMAL(5,1) NULL DEFAULT NULL',
            'kwh_consumed'  => 'DECIMAL(8,2) NULL DEFAULT NULL',
        ] as $rfColNm => $rfColDef) {
            if (!$pdo->query("SHOW COLUMNS FROM reefer_telemetry LIKE '{$rfColNm}'")->fetch()) {
                $pdo->exec("ALTER TABLE reefer_telemetry ADD COLUMN `{$rfColNm}` {$rfColDef}");
            }
        }
    } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS system_thresholds (
        setting_key VARCHAR(60) PRIMARY KEY,
        setting_value VARCHAR(160) NOT NULL,
        description VARCHAR(255) NULL,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $defThresholds = [
        'vgm_tolerance_pct'      => ['5.0', 'Batas toleransi selisih berat SOLAS VGM (%)'],
        'vgm_max_gross_kg'       => ['35000', 'Batas berat kotor maksimal kontainer (kg)'],
        'anpr_min_confidence'    => ['85', 'Ambang batas keyakinan minimal OCR/ANPR (%)'],
        'reefer_max_deviation_c' => ['2.0', 'Deviasi maksimal suhu Reefer vs Setpoint (C)'],
        'reefer_thermal_trip_c'  => ['85.0', 'Ambang batas alarm overheat kamera termal HW-16 (C)'],
        'free_dwell_days'        => ['3', 'Masa bebas penumpukan kontainer di yard (hari)'],
        'rail_expected_axles'    => ['126', 'Jumlah gandar standar 1 rangkaian KA 30 gerbong + loko'],
        'ats_switch_max_sec'     => ['10.0', 'Batas waktu alih daya ATS genset darurat (detik)'],
        'vgm_zero_offset_kg'     => ['0.0', 'Kalibrasi zero tare offset timbangan 80T (kg)'],
    ];
    $insTh = $pdo->prepare("INSERT IGNORE INTO system_thresholds (setting_key, setting_value, description) VALUES (?, ?, ?)");
    foreach ($defThresholds as $tk => $tv) {
        $insTh->execute([$tk, $tv[0], $tv[1]]);
    }
    // Tambah status "belum masuk" pada truk & kontainer (tidak mengubah nilai lama)
    $t = $pdo->query("SHOW COLUMNS FROM trucks LIKE 'status'")->fetch();
    if ($t && strpos($t['Type'], "'scheduled'") === false) {
        $pdo->exec("ALTER TABLE trucks MODIFY status ENUM('scheduled','queuing','at_gate','in_yard','loading','gate_out') NOT NULL DEFAULT 'queuing'");
    }
    $c = $pdo->query("SHOW COLUMNS FROM containers LIKE 'status'")->fetch();
    if ($c && strpos($c['Type'], "'expected'") === false) {
        $pdo->exec("ALTER TABLE containers MODIFY status ENUM('expected','in_yard','in_transit','gate_out','on_rail') NOT NULL DEFAULT 'expected'");
    }
    $dlq = $pdo->query("SHOW COLUMNS FROM integration_dlq LIKE 'status'")->fetch();
    if ($dlq && strpos($dlq['Type'], "'BUFFERED'") === false) {
        $pdo->exec("ALTER TABLE integration_dlq MODIFY status ENUM('QUARANTINED','BUFFERED','RESOLVED','DISCARDED') NOT NULL DEFAULT 'QUARANTINED'");
    }

    // Perlebar status preadvice & tambahkan kolom anomali operasional nyata (idempoten)
    $paSt = $pdo->query("SHOW COLUMNS FROM preadvice LIKE 'status'")->fetch();
    if ($paSt && strpos($paSt['Type'], "'HOLD_ANOMALY'") === false) {
        $pdo->exec("ALTER TABLE preadvice MODIFY status ENUM('SCHEDULED','ARRIVED','HOLD_ANOMALY','REJECTED','CANCELLED') NOT NULL DEFAULT 'SCHEDULED'");
    }
    $paCols = [
        'anomaly_code'         => "VARCHAR(40) NULL DEFAULT NULL",
        'anomaly_title'        => "VARCHAR(160) NULL DEFAULT NULL",
        'anomaly_stage'        => "VARCHAR(30) NULL DEFAULT NULL",
        'anomaly_notes'        => "TEXT NULL",
        'declared_weight_kg'   => "DECIMAL(10,2) NULL DEFAULT 26500.00",
        'actual_weight_kg'     => "DECIMAL(10,2) NULL DEFAULT 26800.00",
        'seal_number'          => "VARCHAR(35) NULL DEFAULT NULL",
        'actual_seal_ocr'      => "VARCHAR(35) NULL DEFAULT NULL",
        'actual_container_ocr' => "VARCHAR(25) NULL DEFAULT NULL",
        'resolution_status'    => "ENUM('NONE','HOLD_AT_GATE','REJECTED_TURNBACK','OVERRIDDEN_APPROVED') NOT NULL DEFAULT 'NONE'",
        'resolution_notes'     => "VARCHAR(255) NULL DEFAULT NULL",
        'ba_number'            => "VARCHAR(50) NULL DEFAULT NULL",
        'cycle_no'             => "INT NOT NULL DEFAULT 1",
        'gate_scan_locked'     => "TINYINT(1) NOT NULL DEFAULT 0",
        'gate_in_scanned_at'   => "DATETIME NULL DEFAULT NULL",
        'gate_out_completed_at'=> "DATETIME NULL DEFAULT NULL",
        'action_recorded_at'   => "DATETIME NULL DEFAULT NULL"
    ];
    foreach ($paCols as $colName => $colDef) {
        if (!$pdo->query("SHOW COLUMNS FROM preadvice LIKE '$colName'")->fetch()) {
            $pdo->exec("ALTER TABLE preadvice ADD COLUMN `$colName` $colDef");
        }
    }
    try {
        $pdo->exec("UPDATE preadvice SET gate_scan_locked = 1, gate_in_scanned_at = COALESCE(gate_in_scanned_at, arrived_at, NOW()) WHERE status IN ('ARRIVED','REJECTED') AND COALESCE(gate_scan_locked, 0) = 0");
        $pdo->exec("UPDATE preadvice SET action_recorded_at = COALESCE(gate_out_completed_at, gate_in_scanned_at, arrived_at, created_at) WHERE action_recorded_at IS NULL");
    } catch (Throwable $e) {}

    $dlqCols = [
        'anomaly_code'      => "VARCHAR(40) NULL DEFAULT NULL",
        'pre_gate_code'     => "VARCHAR(30) NULL DEFAULT NULL",
        'container_number'  => "VARCHAR(25) NULL DEFAULT NULL",
        'truck_plate'       => "VARCHAR(25) NULL DEFAULT NULL",
        'resolution_action' => "VARCHAR(40) NULL DEFAULT NULL",
        'resolution_notes'  => "VARCHAR(255) NULL DEFAULT NULL",
        'ba_number'         => "VARCHAR(50) NULL DEFAULT NULL"
    ];
    foreach ($dlqCols as $colName => $colDef) {
        if (!$pdo->query("SHOW COLUMNS FROM integration_dlq LIKE '$colName'")->fetch()) {
            $pdo->exec("ALTER TABLE integration_dlq ADD COLUMN `$colName` $colDef");
        }
    }

    foreach ([
        'gate_out_approved'    => "TINYINT(1) NOT NULL DEFAULT 0",
        'gate_out_approved_by' => "VARCHAR(100) NULL DEFAULT NULL",
        'gate_out_approved_at' => "DATETIME NULL DEFAULT NULL",
    ] as $trkCol => $trkDef) {
        if (!$pdo->query("SHOW COLUMNS FROM trucks LIKE '$trkCol'")->fetch()) {
            $pdo->exec("ALTER TABLE trucks ADD COLUMN `$trkCol` $trkDef");
        }
    }

    foreach ([
        'direction'     => "ENUM('INBOUND','OUTBOUND') NOT NULL DEFAULT 'OUTBOUND'",
        'locomotive_no' => "VARCHAR(30) NULL DEFAULT NULL",
        'sched_time'    => "VARCHAR(40) NULL DEFAULT NULL",
        'arrival_kind'  => "ENUM('NONE','EMPTY','LOADED') NOT NULL DEFAULT 'NONE'",
        'cargo_notes'   => "VARCHAR(180) NULL DEFAULT NULL",
    ] as $trCol => $trDef) {
        if (!$pdo->query("SHOW COLUMNS FROM trains LIKE '$trCol'")->fetch()) {
            $pdo->exec("ALTER TABLE trains ADD COLUMN `$trCol` $trDef");
        }
    }
    if (!$pdo->query("SHOW COLUMNS FROM containers LIKE 'assigned_train_code'")->fetch()) {
        $pdo->exec("ALTER TABLE containers ADD COLUMN `assigned_train_code` VARCHAR(30) NULL DEFAULT NULL");
    }
    if (!$pdo->query("SHOW COLUMNS FROM preadvice LIKE 'assigned_train_code'")->fetch()) {
        $pdo->exec("ALTER TABLE preadvice ADD COLUMN `assigned_train_code` VARCHAR(30) NULL DEFAULT NULL");
    }
    if (!$pdo->query("SHOW COLUMNS FROM work_orders LIKE 'train_code'")->fetch()) {
        $pdo->exec("ALTER TABLE work_orders ADD COLUMN `train_code` VARCHAR(30) NULL DEFAULT NULL");
    }
    try {
        $hasUniqCtr = (bool)$pdo->query("SHOW INDEX FROM containers WHERE Column_name = 'container_number' AND Non_unique = 0")->fetch();
        if (!$hasUniqCtr) {
            // Hapus duplikat baris container_number (pertahankan ID terbaru) lalu pasang UNIQUE KEY agar tidak pernah ganda lagi
            $pdo->exec("DELETE c1 FROM containers c1 INNER JOIN containers c2 ON UPPER(c1.container_number) = UPPER(c2.container_number) AND c1.id < c2.id");
            $pdo->exec("ALTER TABLE containers ADD UNIQUE KEY uniq_ctr_num (container_number)");
        }
    } catch (Throwable $e) {}

    foreach (['reefer_telemetry', 'trains', 'yard_events', 'cfs_jobs', 'cfs_pallets', 'billing_invoices', 'containers', 'trucks', 'equipment', 'preadvice', 'integration_dlq'] as $tbl) {
        try {
            $idCol = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE 'id'")->fetch(PDO::FETCH_ASSOC);
            if ($idCol && stripos($idCol['Extra'] ?? '', 'auto_increment') === false) {
                $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `$tbl` WHERE id > 0")->fetchColumn();
                $pdo->exec("UPDATE `$tbl` SET id = " . ($maxId + 1) . " WHERE id = 0 LIMIT 1");
                $pdo->exec("DELETE FROM `$tbl` WHERE id = 0");
                $pdo->exec("ALTER TABLE `$tbl` MODIFY id INT NOT NULL AUTO_INCREMENT");
            }
        } catch (Exception $e) {}
    }

    // Normalisasi SSoT: kontainer OUTSIDE berstatus kosong dipastikan 'expected' & status equipment kosong ('active' terpotong ENUM) -> 'idle'
    try {
        $pdo->exec("UPDATE containers SET status = 'expected' WHERE (status = '' OR status IS NULL) AND UPPER(COALESCE(block,'')) = 'OUTSIDE'");
        $pdo->exec("UPDATE equipment SET status = 'idle' WHERE status = '' OR status IS NULL");

        // Hidrasi idempoten 6 skenario anomali nyata pada antrean preadvice hanya bila mode baseline bersih / reset 200 tidak aktif
        $isCleanBaseline = false;
        try {
            $isCleanBaseline = ((int)$pdo->query("SELECT COUNT(*) FROM system_thresholds WHERE setting_key IN ('completed_ready_baseline_v1','clean_200_pregate_reset_v1') AND setting_value = '1'")->fetchColumn()) > 0;
        } catch (Throwable $e) {}
        $anomCnt = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE anomaly_code IS NOT NULL AND anomaly_code <> ''")->fetchColumn();
        if ($anomCnt === 0 && !$isCleanBaseline) {
            $allPa = $pdo->query("SELECT id, pre_gate_code, container_number, truck_plate FROM preadvice ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $catalog = cidp_preadvice_anomalies_catalog();
            $updAnom = $pdo->prepare("UPDATE preadvice SET anomaly_code=?, anomaly_title=?, anomaly_stage=?, anomaly_notes=?, declared_weight_kg=?, actual_weight_kg=?, seal_number=?, actual_seal_ocr=?, actual_container_ocr=? WHERE id=?");
            foreach ($allPa as $idx0 => $paRow) {
                $seq = $idx0 + 1;
                if (isset($catalog[$seq])) {
                    $ca = $catalog[$seq];
                    $updAnom->execute([
                        $ca['anomaly_code'], $ca['anomaly_title'], $ca['anomaly_stage'], $ca['anomaly_notes'],
                        $ca['declared_weight_kg'], $ca['actual_weight_kg'],
                        $ca['seal_number'], $ca['actual_seal_ocr'], $ca['actual_container_ocr'],
                        $paRow['id']
                    ]);
                } else {
                    $defSeal = 'SL-CIDP-' . str_pad((string)(80000 + $seq), 5, '0', STR_PAD_LEFT);
                    $pdo->prepare("UPDATE preadvice SET seal_number = COALESCE(seal_number, ?), actual_seal_ocr = COALESCE(actual_seal_ocr, ?), declared_weight_kg = COALESCE(declared_weight_kg, 26500.00), actual_weight_kg = COALESCE(actual_weight_kg, 26750.00) WHERE id = ?")
                        ->execute([$defSeal, $defSeal, $paRow['id']]);
                }
            }
        }

        $fleet = cidp_master_equipment_fleet();
        $chkEq = $pdo->prepare("SELECT COUNT(*) FROM equipment WHERE equipment_id = ?");
        $insEq = $pdo->prepare("INSERT INTO equipment (equipment_id, equipment_type, brand_model, operator_name, operator_id, status, gps_x, gps_y, last_block, fuel_percent, hours_today, last_updated) VALUES (?, ?, ?, ?, ?, 'idle', ?, ?, ?, ?, ?, NOW())");
        $stEq  = $pdo->prepare("UPDATE equipment SET gps_x = ?, gps_y = ?, last_block = COALESCE(NULLIF(last_block,''), ?) WHERE equipment_id = ? AND (gps_x <= 0 OR gps_y <= 0 OR (status = 'idle' AND equipment_id NOT IN ('RS-01','RS-02','RS-03','RTG-01')))");
        foreach ($fleet as $fm) {
            $chkEq->execute([$fm['equipment_id']]);
            if ((int)$chkEq->fetchColumn() === 0) {
                $insEq->execute([
                    $fm['equipment_id'], $fm['equipment_type'], $fm['brand_model'],
                    $fm['operator_name'], $fm['operator_id'],
                    $fm['gps_x'], $fm['gps_y'], $fm['last_block'],
                    $fm['fuel_percent'], $fm['hours_today']
                ]);
            } else {
                $stEq->execute([$fm['gps_x'], $fm['gps_y'], $fm['last_block'], $fm['equipment_id']]);
            }
        }
        cidp_ensure_block_operator_rules($pdo);

        // Hidrasi idempoten reefer_telemetry jika kosong tetapi sudah ada reefer aktif di dalam yard
        $rtCnt = (int)$pdo->query("SELECT COUNT(*) FROM reefer_telemetry")->fetchColumn();
        if ($rtCnt === 0) {
            $rfRows = $pdo->query("SELECT id, container_number, owner_company FROM containers WHERE status IN ('in_yard','in_transit') AND (LOWER(cargo_type) = 'reefer' OR UPPER(block) = 'REEFER') ORDER BY id ASC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rfRows)) {
                $insRt = $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at) VALUES (?,?,?,?,?, 'NORMAL', NOW())");
                foreach ($rfRows as $idx => $rr) {
                    $sock = sprintf('R0%d-S%02d', ($idx % 4) + 1, ($idx * 3) + 2);
                    $setT = ($idx % 2 === 0) ? -20.0 : 4.0;
                    $supT = ($idx % 2 === 0) ? -19.8 : 4.1;
                    $kw   = ($idx % 2 === 0) ? 6.45 : 4.85;
                    $insRt->execute([$rr['container_number'], $sock, $setT, $supT, $kw]);
                }
            }
        }

        // Hidrasi idempoten cfs_pallets jika kosong tetapi sudah ada job order di cfs_jobs
        $palCnt = (int)$pdo->query("SELECT COUNT(*) FROM cfs_pallets")->fetchColumn();
        if ($palCnt === 0) {
            $jobRows = $pdo->query("SELECT id, container_number, shipper_consignee FROM cfs_jobs ORDER BY id ASC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($jobRows)) {
                $insPal = $pdo->prepare("INSERT INTO cfs_pallets (job_id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date) VALUES (?,?,?,?,?, 'general', ?,?,?,?, 'SPPB-CEISA', 'CLEARED', 'IN_RACK', NOW())");
                foreach ($jobRows as $jIdx => $jr) {
                    for ($pNum = 1; $pNum <= 2; $pNum++) {
                        $base17 = '0018991200' . str_pad((string)(1000000 + ($jr['id'] * 10) + $pNum), 7, '0', STR_PAD_LEFT);
                        $sscc = $base17 . gs1_check_digit($base17);
                        $rack = sprintf('AISLE-%s-0%d-L%d', chr(65 + ($jIdx % 4)), ($pNum + 1), (($jIdx + $pNum) % 2) + 1);
                        $insPal->execute([
                            $jr['id'],
                            $sscc,
                            $jr['container_number'],
                            'Kargo Konsolidasi LCL (' . $jr['container_number'] . ' #' . $pNum . ')',
                            $jr['shipper_consignee'] ?: 'Customer LCL CIDP',
                            20 + ($pNum * 8),
                            380.0 + ($pNum * 75.5),
                            1.20 + ($pNum * 0.25),
                            $rack
                        ]);
                    }
                }
            }
        }

        // Rekonsiliasi awal master_lokasi agar selalu selaras SSoT dengan cfs_pallets (tanpa ghost row lama)
        cfs_ensure_master_lokasi_grid($pdo);
        $staleCnt = (int)$pdo->query("SELECT COUNT(*) FROM master_lokasi WHERE status = 'terisi' AND (pallet_sscc IS NULL OR pallet_sscc = '')")->fetchColumn();
        if ($staleCnt > 0) {
            cfs_sync_master_lokasi($pdo);
        }

        // Pastikan skema 15 entitas Dry Port Intermodal & Empty Container Management aktif penuh
        if (function_exists('cidp_ensure_dryport_intermodal_schema')) {
            cidp_ensure_dryport_intermodal_schema($pdo, $force);
        }
        @file_put_contents($stamp, (string)time());
    } catch (Throwable $e) {}
}

/**
 * Parse format lokasi rak gudang CFS (contoh: 'AISLE-E-02-L1' atau 'BLOK2-E-R1')
 * menjadi koordinat kanonik ['blok' => '1..6', 'bagian' => 'A..F', 'rak' => 1..4, 'code' => 'AISLE-E-02-L1'].
 */
function cfs_parse_rack_location(?string $rack_loc): ?array {
    $raw = strtoupper(trim((string)$rack_loc));
    if ($raw === '') return null;

    if (preg_match('/AISLE-([A-F])-0?([1-6])-L([1-4])/i', $raw, $m)) {
        $bagian = strtoupper($m[1]);
        $blok   = (string)intval($m[2]);
        $rak    = intval($m[3]);
    } elseif (preg_match('/BLOK-?([1-6])-([A-F])-R?([1-4])/i', $raw, $m)) {
        $blok   = (string)intval($m[1]);
        $bagian = strtoupper($m[2]);
        $rak    = intval($m[3]);
    } elseif (preg_match('/^([A-F])([1-6])[-_ ]?R?([1-4])$/i', $raw, $m)) {
        $bagian = strtoupper($m[1]);
        $blok   = (string)intval($m[2]);
        $rak    = intval($m[3]);
    } else {
        return null;
    }

    return [
        'blok'   => $blok,
        'bagian' => $bagian,
        'rak'    => $rak,
        'code'   => sprintf('AISLE-%s-%02d-L%d', $bagian, (int)$blok, $rak),
    ];
}

/**
 * Pastikan seluruh 144 slot kanonik Gudang CFS (Blok 1..6 x Sektor A..F x Level R1..R4) tersedia di master_lokasi.
 */
function cfs_ensure_master_lokasi_grid(PDO $pdo): void {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS master_lokasi (
            id INT AUTO_INCREMENT PRIMARY KEY,
            blok VARCHAR(10) NOT NULL,
            bagian VARCHAR(20) NOT NULL,
            rak INT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'kosong',
            pallet_sscc VARCHAR(35) NULL,
            commodity_name VARCHAR(150) NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_blok_bagian_rak (blok, bagian, rak)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $existingCnt = (int)$pdo->query("SELECT COUNT(*) FROM master_lokasi")->fetchColumn();
        if ($existingCnt >= 144) return;

        $existingMap = [];
        $stAll = $pdo->query("SELECT blok, bagian, rak FROM master_lokasi");
        while ($r = $stAll->fetch(PDO::FETCH_ASSOC)) {
            $existingMap[$r['blok'] . '|' . strtoupper($r['bagian']) . '|' . (int)$r['rak']] = true;
        }

        $ins = $pdo->prepare("INSERT INTO master_lokasi (blok, bagian, rak, status, pallet_sscc, commodity_name) VALUES (?, ?, ?, 'kosong', NULL, NULL)");
        foreach (['1', '2', '3', '4', '5', '6'] as $b) {
            foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $sec) {
                for ($rk = 1; $rk <= 4; $rk++) {
                    $k = $b . '|' . $sec . '|' . $rk;
                    if (!isset($existingMap[$k])) {
                        $ins->execute([$b, $sec, $rk]);
                    }
                }
            }
        }
    } catch (Throwable $e) {}
}

/**
 * Sinkronisasi penuh Single Source of Truth (SSoT):
 * Memetakan setiap palet aktif di cfs_pallets (IN_RACK / STAGING_OUT / HOLD) langsung ke slot master_lokasi.
 */
function cfs_sync_master_lokasi(PDO $pdo): void {
    try {
        cfs_ensure_master_lokasi_grid($pdo);
        $pdo->exec("UPDATE master_lokasi SET status = 'kosong', pallet_sscc = NULL, commodity_name = NULL");

        $pallets = $pdo->query("SELECT id, pallet_sscc, commodity_name, rack_location FROM cfs_pallets WHERE status IN ('IN_RACK', 'STAGING_OUT', 'HOLD') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $used = [];
        $updSlot = $pdo->prepare("UPDATE master_lokasi SET status = 'terisi', pallet_sscc = ?, commodity_name = ? WHERE blok = ? AND bagian = ? AND rak = ?");
        $updPalLoc = $pdo->prepare("UPDATE cfs_pallets SET rack_location = ? WHERE id = ?");

        foreach ($pallets as $p) {
            $parsed = cfs_parse_rack_location($p['rack_location'] ?? '');
            if (!$parsed) {
                $parsed = ['blok' => '1', 'bagian' => 'A', 'rak' => 1, 'code' => 'AISLE-A-01-L1'];
            }
            $slotKey = $parsed['blok'] . '|' . $parsed['bagian'] . '|' . $parsed['rak'];

            // Hindari bentrok 2 palet di 1 rak level yang sama saat rekonsiliasi
            if (isset($used[$slotKey])) {
                $foundFree = null;
                for ($tryRak = 1; $tryRak <= 4; $tryRak++) {
                    $tk = $parsed['blok'] . '|' . $parsed['bagian'] . '|' . $tryRak;
                    if (!isset($used[$tk])) {
                        $foundFree = ['blok' => $parsed['blok'], 'bagian' => $parsed['bagian'], 'rak' => $tryRak];
                        break;
                    }
                }
                if (!$foundFree) {
                    foreach (['1','2','3','4','5','6'] as $tb) {
                        for ($tr = 1; $tr <= 4; $tr++) {
                            $tk = $tb . '|' . $parsed['bagian'] . '|' . $tr;
                            if (!isset($used[$tk])) {
                                $foundFree = ['blok' => $tb, 'bagian' => $parsed['bagian'], 'rak' => $tr];
                                break 2;
                            }
                        }
                    }
                }
                if ($foundFree) {
                    $parsed = [
                        'blok'   => $foundFree['blok'],
                        'bagian' => $foundFree['bagian'],
                        'rak'    => $foundFree['rak'],
                        'code'   => sprintf('AISLE-%s-%02d-L%d', $foundFree['bagian'], (int)$foundFree['blok'], $foundFree['rak'])
                    ];
                    $slotKey = $parsed['blok'] . '|' . $parsed['bagian'] . '|' . $parsed['rak'];
                    $updPalLoc->execute([$parsed['code'], $p['id']]);
                }
            }

            $used[$slotKey] = true;
            $updSlot->execute([
                $p['pallet_sscc'],
                mb_substr((string)($p['commodity_name'] ?: 'Kargo LCL Terverifikasi'), 0, 145),
                $parsed['blok'],
                $parsed['bagian'],
                $parsed['rak']
            ]);
        }
    } catch (Throwable $e) {}
}

/**
 * Validasi ketersediaan slot rak di master_lokasi (anti-bentrok).
 * Bila $auto_fallback = true dan slot terisi, otomatis mencari level/blok kosong terdekat di sektor yang sama.
 */
function cfs_allocate_or_validate_rack(PDO $pdo, ?string $requested_rack, bool $auto_fallback = true): array {
    cfs_ensure_master_lokasi_grid($pdo);
    $parsed = cfs_parse_rack_location($requested_rack) ?: ['blok' => '1', 'bagian' => 'A', 'rak' => 1, 'code' => 'AISLE-A-01-L1'];

    $chk = $pdo->prepare("SELECT status, pallet_sscc FROM master_lokasi WHERE blok = ? AND bagian = ? AND rak = ? LIMIT 1");
    $chk->execute([$parsed['blok'], $parsed['bagian'], $parsed['rak']]);
    $cur = $chk->fetch(PDO::FETCH_ASSOC);

    if (!$cur || strtolower(trim((string)$cur['status'])) !== 'terisi') {
        return ['ok' => true, 'code' => $parsed['code'], 'parsed' => $parsed, 'fallback_used' => false];
    }

    if (!$auto_fallback) {
        return [
            'ok' => false,
            'code' => $parsed['code'],
            'occupied_by' => $cur['pallet_sscc'] ?: 'PALET-AKTIF',
            'message' => "Slot {$parsed['code']} sudah terisi oleh SSCC " . ($cur['pallet_sscc'] ?: '-') . "."
        ];
    }

    // 1) Cari level kosong pada blok & sektor yang sama
    $stSame = $pdo->prepare("SELECT blok, bagian, rak FROM master_lokasi WHERE blok = ? AND bagian = ? AND status <> 'terisi' ORDER BY rak ASC LIMIT 1");
    $stSame->execute([$parsed['blok'], $parsed['bagian']]);
    $free = $stSame->fetch(PDO::FETCH_ASSOC);

    // 2) Cari di blok lain dalam sektor yang sama
    if (!$free) {
        $stSec = $pdo->prepare("SELECT blok, bagian, rak FROM master_lokasi WHERE bagian = ? AND status <> 'terisi' ORDER BY blok ASC, rak ASC LIMIT 1");
        $stSec->execute([$parsed['bagian']]);
        $free = $stSec->fetch(PDO::FETCH_ASSOC);
    }

    // 3) Cari di seluruh gudang
    if (!$free) {
        $free = $pdo->query("SELECT blok, bagian, rak FROM master_lokasi WHERE status <> 'terisi' ORDER BY blok ASC, bagian ASC, rak ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }

    if (!$free) {
        return ['ok' => false, 'code' => $parsed['code'], 'occupied_by' => $cur['pallet_sscc'], 'message' => 'Area staging Gudang LCL penuh (100% terisi).'];
    }

    $newCode = sprintf('AISLE-%s-%02d-L%d', strtoupper($free['bagian']), (int)$free['blok'], (int)$free['rak']);
    return [
        'ok' => true,
        'code' => $newCode,
        'parsed' => ['blok' => (string)$free['blok'], 'bagian' => strtoupper($free['bagian']), 'rak' => (int)$free['rak'], 'code' => $newCode],
        'fallback_used' => true,
        'requested_code' => $parsed['code']
    ];
}

/** Check digit ISO 6346 (Modulo 11). Input 10 karakter pertama (4 huruf + 6 angka). */
function iso6346_check_digit(string $first10): int {
    $map = []; $n = 10;
    foreach (range('A', 'Z') as $ch) { if ($n % 11 === 0) $n++; $map[$ch] = $n++; }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $ch = $first10[$i];
        $v = ctype_alpha($ch) ? $map[$ch] : (int)$ch;
        $sum += $v * (2 ** $i);
    }
    return ($sum % 11) % 10;
}

function iso6346_valid(string $no): bool {
    $no = strtoupper(trim($no));
    if (!preg_match('/^[A-Z]{4}[0-9]{7}$/', $no)) return false;
    return iso6346_check_digit(substr($no, 0, 10)) === (int)$no[10];
}

/** Masukkan payload gagal atau ter-buffer ke DLQ / Backpressure Queue tanpa menghentikan alur utama */
function dlq_push(PDO $pdo, ?string $event_id, ?string $event_type, ?string $source, string $reason, $payload, string $status = 'QUARANTINED', array $anomalyMeta = []): int {
    try {
        $allowed = ['QUARANTINED', 'BUFFERED', 'RESOLVED', 'DISCARDED'];
        $safeStatus = in_array($status, $allowed, true) ? $status : 'QUARANTINED';
        $pInner = is_array($payload) ? ($payload['payload'] ?? $payload) : [];
        $anomCode = $anomalyMeta['anomaly_code'] ?? ($pInner['anomaly_code'] ?? null);
        $pgCode   = $anomalyMeta['pre_gate_code'] ?? ($pInner['pre_gate_code'] ?? null);
        $cNo      = $anomalyMeta['container_number'] ?? ($pInner['container_number'] ?? null);
        $plate    = $anomalyMeta['truck_plate'] ?? ($pInner['truck_plate'] ?? null);
        $st = $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, payload_json, status, anomaly_code, pre_gate_code, container_number, truck_plate) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $st->execute([$event_id, $event_type, $source, mb_substr($reason, 0, 250), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $safeStatus, $anomCode, $pgCode, $cNo, $plate]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        return 0;
    }
}

function cidp_bcp_cache_file(): string {
    return dirname(__DIR__) . '/cache/bcp_mode.json';
}

function cidp_rate_cache_file(): string {
    return dirname(__DIR__) . '/cache/rate_limit_window.json';
}

function cidp_get_bcp_state(?PDO $pdo = null): array {
    $file = cidp_bcp_cache_file();
    $state = [
        'failover_active' => false,
        'mode'            => 'PRIMARY_ONLINE',
        'reason'          => 'Sistem cloud ERP Odoo & CEISA 4.0 aktif normal.',
        'updated_at'      => date('c'),
        'buffered_count'  => 0,
        'rpo_seconds'     => 0,
        'rto_target_sec'  => 10,
        'ats_genset'      => 'STANDBY (1500kVA / <7s)'
    ];
    if (file_exists($file)) {
        $raw = @json_decode((string)@file_get_contents($file), true);
        if (is_array($raw)) {
            $state['failover_active'] = !empty($raw['failover_active']);
            $state['mode']            = $state['failover_active'] ? 'BCP_EDGE_BUFFER' : 'PRIMARY_ONLINE';
            if (!empty($raw['reason'])) $state['reason'] = (string)$raw['reason'];
            if (!empty($raw['updated_at'])) $state['updated_at'] = (string)$raw['updated_at'];
        }
    }
    if ($pdo instanceof PDO) {
        try {
            $state['buffered_count'] = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status = 'BUFFERED'")->fetchColumn();
        } catch (Throwable $e) {}
    }
    return $state;
}

function cidp_set_bcp_state(bool $active, string $reason = ''): array {
    $dir = dirname(cidp_bcp_cache_file());
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $payload = [
        'failover_active' => $active,
        'mode'            => $active ? 'BCP_EDGE_BUFFER' : 'PRIMARY_ONLINE',
        'reason'          => $reason !== '' ? $reason : ($active
            ? 'Mode BCP Store-and-Forward aktif: event dialihkan aman ke Edge Buffer lokal (Zero Data Loss).'
            : 'Koneksi utama pulih: Primary Cloud & Database Sinkron aktif.'),
        'updated_at'      => date('c')
    ];
    @file_put_contents(cidp_bcp_cache_file(), json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return cidp_get_bcp_state();
}

if (!function_exists('cidp_get_network_sim_mode')) {
    function cidp_get_network_sim_mode(PDO $pdo): string {
        try {
            $nm = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'network_sim_mode'")->fetchColumn();
            if (in_array($nm, ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'], true)) {
                return (string)$nm;
            }
        } catch (Throwable $e) {}
        return 'ONLINE';
    }
}

if (!function_exists('cidp_replay_dlq_buffered_row')) {
    /**
     * Memutar ulang (replay) 1 baris integration_dlq berstatus BUFFERED ke handler aslinya
     * (Odoo ERP sync, dryport_action REST Gateway, atau ingest_event Telemetry/IoT).
     */
    function cidp_replay_dlq_buffered_row(PDO $pdo, array $br): array {
        require_once __DIR__ . '/oauth_helper.php';
        require_once __DIR__ . '/odoo_sync_helper.php';

        $dlqId  = (int)($br['id'] ?? 0);
        $orig   = @json_decode((string)($br['payload_json'] ?? ''), true);
        if (!is_array($orig)) $orig = [];
        $evType = strtoupper(trim((string)($br['event_type'] ?: ($orig['event_type'] ?? 'EQUIPMENT_MOVE'))));
        $evId   = (string)($br['event_id'] ?? ('RPL-' . $dlqId . '-' . date('His')));

        // 1. Sinkronisasi Faktur Odoo ERP
        if ($evType === 'ODOO_INVOICE_SYNC') {
            $invNo = (string)($orig['invoice_number'] ?? '');
            if ($invNo === '' && preg_match('/ODOO-SYNC-(.+)$/', $evId, $mInv)) {
                $invNo = $mInv[1];
            }
            $pushRes = $invNo !== '' ? cidp_odoo_push_invoice($pdo, $invNo) : ['ok' => false, 'error' => 'Nomor invoice tidak ditemukan pada payload.'];
            if (!empty($pushRes['ok'])) {
                $note = "Berhasil dikirim ulang ke Odoo ({$pushRes['odoo_move_name']}).";
                $pdo->prepare("UPDATE integration_dlq SET status = 'RESOLVED', retry_count = retry_count + 1, resolution_action = 'RETRY_ODOO_SYNCED', resolution_notes = ?, resolved_at = NOW() WHERE id = ?")
                    ->execute([$note, $dlqId]);
                cidp_record_event($pdo, 'ODOO_RETRY_SUCCESS', (string)($br['container_number'] ?: '-'), [
                    'actor_role' => 'Tim Integrasi / ERP',
                    'notes' => "Retry sinkronisasi faktur {$invNo} ke Odoo berhasil ({$pushRes['odoo_move_name']}).",
                ]);
                return ['ok' => true, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RESOLVED', 'message' => "Sinkronisasi faktur {$invNo} ke Odoo berhasil ({$pushRes['odoo_move_name']})!"];
            }
            $err = (string)($pushRes['error'] ?? 'Gagal push ke Odoo');
            $pdo->prepare("UPDATE integration_dlq SET retry_count = retry_count + 1, reason = ? WHERE id = ?")->execute([$err, $dlqId]);
            return ['ok' => false, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RETRY_FAILED', 'error' => $err];
        }

        // 2. Aksi API Gateway dryport_action.php yang tertampung saat SERVER_OFFLINE
        $dryportActions = ['CREATE_BOOKING_OR_PREADVICE', 'UPDATE_CUSTOMS_CLEARANCE', 'RELEASE_DELIVERY_ORDER', 'PAY_INVOICE_SMART'];
        $rawAct = strtolower(trim((string)($orig['action'] ?? '')));
        if (in_array($evType, $dryportActions, true) || ($rawAct !== '' && ($br['source_device'] ?? '') === 'API-GATEWAY-BCP')) {
            $replayIn = $orig;
            $replayIn['action']     = $rawAct !== '' ? $rawAct : strtolower($evType);
            $replayIn['bcp_replay'] = true;

            $prevPost = $_POST;
            $_POST = $replayIn;
            $GLOBALS['__cidp_dryport_replay_input'] = $replayIn;
            ob_start();
            try {
                include __DIR__ . '/dryport_action.php';
            } finally {
                $rawOut = ob_get_clean();
                $_POST = $prevPost;
                unset($GLOBALS['__cidp_dryport_replay_input']);
                if (function_exists('http_response_code')) @http_response_code(200);
            }
            $res = @json_decode((string)$rawOut, true);
            if (!empty($res['success'])) {
                $note = trim((string)($res['message'] ?? "Aksi {$replayIn['action']} berhasil diputar ulang pasca-offline."));
                $pdo->prepare("UPDATE integration_dlq SET status = 'RESOLVED', retry_count = retry_count + 1, resolution_action = 'RETRY_BUFFER_REPLAYED', resolution_notes = ?, resolved_at = NOW() WHERE id = ?")
                    ->execute([mb_substr($note, 0, 240), $dlqId]);
                return ['ok' => true, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RESOLVED', 'message' => $note];
            }
            $err = (string)($res['message'] ?? ($res['error'] ?? 'Gagal replay aksi API Gateway'));
            $pdo->prepare("UPDATE integration_dlq SET retry_count = retry_count + 1, reason = ? WHERE id = ?")
                ->execute([mb_substr($err, 0, 250), $dlqId]);
            return ['ok' => false, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RETRY_FAILED', 'error' => $err];
        }

        // 3. Event IoT / Telemetry -> ingest_event.php (signed OAuth2 + HMAC envelope)
        $evPayload = $orig['payload'] ?? $orig;
        if (!is_array($evPayload)) $evPayload = [];
        if ($evType === 'EDI_COPARN_BURST' || $evType === '') {
            $evType = 'EQUIPMENT_MOVE';
        }
        if ($evType === 'EQUIPMENT_MOVE' && empty($evPayload['equipment_id'])) {
            $evPayload = [
                'equipment_id' => 'RS-01',
                'gps_x'        => 260,
                'gps_y'        => 175,
                'fuel_percent' => 84,
                'status'       => 'operating',
            ];
        }
        $env = oauth_build_signed_envelope($evType, $evPayload);
        $prevPost = $_POST;
        $_POST = [
            'event_id'         => $evId,
            'source_device'    => $br['source_device'] ?: 'EDGE-BCP-REPLAY',
            'event_type'       => $evType,
            'bearer_token'     => $env['bearer_token'],
            'signature_hmac'   => $env['signature_hmac'],
            'enforce_security' => true,
            'bcp_replay'       => true,
            'payload'          => $evPayload,
        ];
        ob_start();
        try {
            include __DIR__ . '/ingest_event.php';
        } finally {
            $rawOut = ob_get_clean();
            $_POST = $prevPost;
            if (function_exists('http_response_code')) @http_response_code(200);
        }
        $res = @json_decode((string)$rawOut, true);
        if (!empty($res['success'])) {
            $note = "Event buffer #{$dlqId} ({$evType}) diputar ulang dan diproses sukses.";
            $pdo->prepare("UPDATE integration_dlq SET status = 'RESOLVED', retry_count = retry_count + 1, resolution_action = 'RETRY_BUFFER_REPLAYED', resolution_notes = ?, resolved_at = NOW() WHERE id = ?")
                ->execute([$note, $dlqId]);
            return ['ok' => true, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RESOLVED', 'message' => $note];
        }
        $err = (string)($res['error'] ?? ($res['message'] ?? 'Unknown replay error'));
        $pdo->prepare("UPDATE integration_dlq SET retry_count = retry_count + 1 WHERE id = ?")->execute([$dlqId]);
        return ['ok' => false, 'dlq_id' => $dlqId, 'event_id' => $evId, 'event_type' => $evType, 'status' => 'RETRY_FAILED', 'error' => $err];
    }
}

if (!function_exists('cidp_flush_bcp_buffer_all')) {
    /**
     * Memulihkan koneksi ke ONLINE + PRIMARY_ONLINE dan memutar ulang seluruh antrean BUFFERED.
     */
    function cidp_flush_bcp_buffer_all(PDO $pdo, string $actorRole = 'BCP Recovery Engine'): array {
        $t0 = microtime(true);
        try {
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('network_sim_mode', 'ONLINE', 'Mode simulasi latensi & gangguan server API') ON DUPLICATE KEY UPDATE setting_value = 'ONLINE'")
                ->execute();
        } catch (Throwable $e) {}
        cidp_set_bcp_state(false, 'Primary pulih & antrean Edge Buffer disinkronkan ulang (Zero Data Loss).');

        $bufRows = $pdo->query("SELECT * FROM integration_dlq WHERE status = 'BUFFERED' ORDER BY id ASC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        $resolved = 0; $failed = 0; $details = [];
        foreach ($bufRows as $br) {
            $rp = cidp_replay_dlq_buffered_row($pdo, $br);
            if (!empty($rp['ok'])) {
                $resolved++;
            } else {
                $failed++;
            }
            $details[] = $rp;
        }
        $elapsedMs = round((microtime(true) - $t0) * 1000, 1);
        // Pastikan alat yang hanya menerima telemetri move (tanpa kontainer) kembali standby
        try {
            $pdo->exec("UPDATE equipment SET status = 'idle' WHERE status = 'operating' AND (current_container IS NULL OR current_container = '')");
        } catch (Throwable $e) {}
        if ($resolved > 0 || !empty($bufRows)) {
            cidp_record_event($pdo, 'BCP_BUFFER_FLUSH', '-', [
                'actor_role' => $actorRole,
                'notes' => "Flush Edge Buffer selesai: {$resolved} transaksi dipulihkan penuh (gagal: {$failed}, RPO=0) dalam {$elapsedMs} ms.",
            ]);
        }
        cidp_invalidate_live_twin_cache();
        return [
            'success'     => ($failed === 0),
            'replayed'    => count($bufRows),
            'resolved'    => $resolved,
            'failed'      => $failed,
            'elapsed_ms'  => $elapsedMs,
            'rpo_seconds' => 0,
            'net_sim_mode'=> 'ONLINE',
            'bcp'         => cidp_get_bcp_state($pdo),
            'details'     => $details,
            'message'     => count($bufRows) > 0
                ? "{$resolved} dari " . count($bufRows) . " event di Edge Store-and-Forward Buffer dipulihkan (RPO = 0 dalam {$elapsedMs} ms)" . ($failed > 0 ? ", {$failed} masih butuh pengecekan." : '.')
                : 'Koneksi Primary Online & antrean Edge Buffer sudah bersih (0 event tertunda).'
        ];
    }
}

function cidp_check_rate_limit(string $client_key, int $max_per_window = 20, int $window_sec = 5, bool $bypass = false): array {
    if ($bypass) {
        return ['allowed' => true, 'count' => 0, 'limit' => $max_per_window, 'window_sec' => $window_sec, 'bypassed' => true];
    }
    $file = cidp_rate_cache_file();
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);

    $now = microtime(true);
    $fp = @fopen($file, 'c+');
    $buckets = [];
    if ($fp) {
        @flock($fp, LOCK_EX);
        $content = stream_get_contents($fp);
        $decoded = @json_decode((string)$content, true);
        if (is_array($decoded)) $buckets = $decoded;

        $arr = isset($buckets[$client_key]) && is_array($buckets[$client_key]) ? $buckets[$client_key] : [];
        $cutoff = $now - $window_sec;
        $arr = array_values(array_filter($arr, static function ($ts) use ($cutoff) {
            return (float)$ts >= $cutoff;
        }));
        $current_count = count($arr);
        $allowed = ($current_count < $max_per_window);
        if ($allowed) {
            $arr[] = $now;
            $current_count++;
        }
        $buckets[$client_key] = $arr;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($buckets));
        fflush($fp);
        @flock($fp, LOCK_UN);
        fclose($fp);
        return ['allowed' => $allowed, 'count' => $current_count, 'limit' => $max_per_window, 'window_sec' => $window_sec];
    }
    return ['allowed' => true, 'count' => 1, 'limit' => $max_per_window, 'window_sec' => $window_sec];
}

/** GS1 Modulo 10: check digit untuk 17 digit pertama SSCC-18 */
function gs1_check_digit(string $first17): int {
    $sum = 0; $len = strlen($first17);
    for ($i = 0; $i < $len; $i++) {
        $w = (($len - $i) % 2 === 1) ? 3 : 1;
        $sum += (int)$first17[$i] * $w;
    }
    return (10 - ($sum % 10)) % 10;
}
function sscc18_valid(string $s): bool {
    return (bool)preg_match('/^[0-9]{18}$/', $s) && gs1_check_digit(substr($s, 0, 17)) === (int)$s[17];
}

/** Akrual tagihan: tambahkan ke invoice PENDING yang sama (container + layanan), atau buat baru */
function accrue_billing(PDO $pdo, string $container_no, string $service, string $field, float $amount): string {
    $allowed = ['lolo_amount', 'storage_amount', 'reefer_power_amount', 'reefer_amount', 'cfs_amount', 'cleaning_repair_amount', 'demurrage_amount', 'detention_amount'];
    if (!in_array($field, $allowed, true)) throw new Exception("Kolom billing tidak valid: {$field}");
    if (!function_exists('cidp_accrue_smart_invoice')) {
        $flowPath = __DIR__ . '/dryport_flow_engine.php';
        if (is_file($flowPath)) {
            require_once $flowPath;
        }
    }
    $cat = (stripos($service, 'rail') !== false || stripos($service, 'kereta') !== false || stripos($service, 'ka ') !== false)
        ? 'RAIL_LOADING'
        : (($field === 'storage_amount' || $field === 'demurrage_amount') ? 'DEMURRAGE_STORAGE'
            : (($field === 'cfs_amount') ? 'CFS_HANDLING'
                : (($field === 'reefer_power_amount' || $field === 'reefer_amount') ? 'REEFER_MONITORING'
                    : (($field === 'cleaning_repair_amount' || $field === 'detention_amount') ? 'DETENTION_AND_EOR' : 'TERMINAL_HANDLING'))));

    if (function_exists('cidp_accrue_smart_invoice')) {
        $invNo = cidp_accrue_smart_invoice($pdo, $container_no, [
            'category'     => $cat,
            'service_type' => $service,
            'column'       => ($field === 'reefer_power_amount') ? 'reefer_amount' : $field,
            'amount'       => $amount,
        ]);
        if (function_exists('cidp_recompute_container_holds') && $container_no !== '' && $container_no !== '-') {
            cidp_recompute_container_holds($pdo, $container_no);
        }
        return $invNo;
    }

    $q = $pdo->prepare("SELECT id, invoice_number FROM billing_invoices WHERE container_number = ? AND service_type = ? AND payment_status = 'PENDING' LIMIT 1");
    $q->execute([$container_no, $service]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    $ppnAdd = round($amount * 0.11, 2);
    $totAdd = round($amount + $ppnAdd, 2);
    if ($inv) {
        $pdo->prepare("UPDATE billing_invoices SET $field = COALESCE($field,0) + ?, subtotal = COALESCE(subtotal,0) + ?, tax_ppn = COALESCE(tax_ppn,0) + ?, total_amount = COALESCE(total_amount,0) + ? WHERE id = ?")
            ->execute([$amount, $amount, $ppnAdd, $totAdd, $inv['id']]);
        cidp_odoo_push_invoice($pdo, (string)$inv['invoice_number']);
        return $inv['invoice_number'];
    }
    $own = $pdo->prepare("SELECT COALESCE(NULLIF(consignee_shipper,''), NULLIF(owner_company,''), 'Customer') FROM containers WHERE container_number = ? LIMIT 1");
    $own->execute([$container_no]);
    $customer = $own->fetchColumn() ?: 'Customer';
    $pfx = ['lolo_amount' => 'L', 'storage_amount' => 'S', 'reefer_power_amount' => 'R', 'reefer_amount' => 'R', 'cfs_amount' => 'C', 'cleaning_repair_amount' => 'E', 'demurrage_amount' => 'D', 'detention_amount' => 'T'][$field] ?? 'L';
    $no = 'INV-' . $pfx . '-' . date('Ymd') . '-' . substr(uniqid(), -4);
    $pdo->prepare("INSERT INTO billing_invoices (invoice_number, container_number, customer_name, billable_party, service_type, invoice_category, $field, subtotal, tax_ppn, total_amount, payment_status, payment_method, issued_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,'PENDING','Bank Transfer (Mandiri H2H)',NOW(),NOW())")
        ->execute([$no, $container_no, $customer, $customer, $service, $cat, $amount, $amount, $ppnAdd, $totAdd]);
    cidp_odoo_push_invoice($pdo, $no);
    return $no;
}

// =============================================================================
// YARD OCCUPANCY MATRIX SSoT HELPERS (BLOK - BAY - ROW - TIER)
// =============================================================================
function yard_block_catalog(): array {
    return [
        'A'      => ['code' => 'A',      'name' => 'Blok A — Laden Ekspor',        'zone' => 'LADEN_EXP',   'bays' => 10, 'rows' => 4, 'tiers' => 4, 'color' => 'blue',    'equipment' => 'RS-01 / RTG-02'],
        'B'      => ['code' => 'B',      'name' => 'Blok B — Laden Impor',         'zone' => 'LADEN_IMP',   'bays' => 10, 'rows' => 4, 'tiers' => 4, 'color' => 'sky',     'equipment' => 'RS-02 / RTG-03'],
        'C'      => ['code' => 'C',      'name' => 'Blok C — Domestik Fast-Turn',  'zone' => 'DOMESTIC',    'bays' => 10, 'rows' => 4, 'tiers' => 4, 'color' => 'emerald', 'equipment' => 'RS-04 / RTG-04'],
        'D'      => ['code' => 'D',      'name' => 'Blok D — Buffer Siding KA',    'zone' => 'BUFFER_RAIL', 'bays' => 10, 'rows' => 4, 'tiers' => 4, 'color' => 'purple',  'equipment' => 'RS-03 / RTG-05'],
        'E'      => ['code' => 'E',      'name' => 'Blok E — Karantina / Behandle','zone' => 'QUARANTINE',  'bays' => 6,  'rows' => 4, 'tiers' => 4, 'color' => 'rose',    'equipment' => 'RS-02'],
        'DG'     => ['code' => 'DG',     'name' => 'Blok DG — Hazard IMDG B3',     'zone' => 'DG_HAZARD',   'bays' => 4,  'rows' => 4, 'tiers' => 3, 'color' => 'red',     'equipment' => 'RS-02'],
        'EMPTY'  => ['code' => 'EMPTY',  'name' => 'Blok Empty — Depo Kosong',     'zone' => 'EMPTY_DEPO',  'bays' => 12, 'rows' => 4, 'tiers' => 4, 'color' => 'slate',   'equipment' => 'RS-04'],
        'REEFER' => ['code' => 'REEFER', 'name' => 'Blok Reefer — Cold Chain',     'zone' => 'REEFER_380V', 'bays' => 4,  'rows' => 4, 'tiers' => 3, 'color' => 'cyan',    'equipment' => 'RS-03'],
        'CFS'    => ['code' => 'CFS',    'name' => 'Gudang CFS — Rampa LCL (D1–D5)','zone' => 'CFS_WAREHOUSE','bays' => 5, 'rows' => 2, 'tiers' => 1, 'color' => 'amber',  'equipment' => 'FL-01 / FL-04'],
    ];
}

function yard_format_coord($val): string {
    $n = max(1, (int)$val);
    return sprintf('%02d', $n);
}

function yard_normalize_block_key(?string $raw): string {
    $b = strtoupper(trim((string)$raw));
    if ($b === 'RAIL') return 'D';
    $cat = yard_block_catalog();
    return isset($cat[$b]) ? $b : 'A';
}

function yard_validate_slot(PDO $pdo, string $block, int $bay, int $row, int $tier, ?string $excludeContainer = null): array {
    $cat = yard_block_catalog();
    $blkKey = strtoupper(trim($block));
    if (!isset($cat[$blkKey])) {
        return [
            'ok' => false,
            'code' => '',
            'conflict_container' => null,
            'gravity_warning' => null,
            'message' => "Blok Yard '{$blkKey}' tidak terdaftar dalam tata letak CY standar."
        ];
    }

    $cfg = $cat[$blkKey];
    $maxBay  = max(12, (int)$cfg['bays']);
    $maxRow  = max(6, (int)$cfg['rows']);
    $maxTier = max(5, (int)$cfg['tiers']);
    if ($bay < 1 || $bay > $maxBay || $row < 1 || $row > $maxRow || $tier < 1 || $tier > $maxTier) {
        return [
            'ok' => false,
            'code' => '',
            'conflict_container' => null,
            'gravity_warning' => null,
            'message' => "Koordinat slot di luar batas Blok {$blkKey} (Bay 1–{$maxBay}, Row 1–{$maxRow}, Tier 1–{$maxTier})."
        ];
    }

    $bayStr  = yard_format_coord($bay);
    $rowStr  = yard_format_coord($row);
    $tierStr = yard_format_coord($tier);
    $code    = "{$blkKey}-B{$bayStr}-R{$rowStr}-T{$tierStr}";

    $sql = "SELECT container_number, status FROM containers
            WHERE status IN ('in_yard','in_transit','on_rail')
              AND UPPER(TRIM(COALESCE(block,''))) = ?
              AND CAST(COALESCE(NULLIF(bay,''), '0') AS UNSIGNED) = ?
              AND CAST(COALESCE(NULLIF(`row`,''), '0') AS UNSIGNED) = ?
              AND CAST(COALESCE(NULLIF(tier,''), '0') AS UNSIGNED) = ?";
    $params = [$blkKey, $bay, $row, $tier];
    if ($excludeContainer !== null && trim($excludeContainer) !== '') {
        $sql .= " AND container_number <> ?";
        $params[] = strtoupper(trim($excludeContainer));
    }
    $sql .= " LIMIT 1";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $conflictRow = $st->fetch(PDO::FETCH_ASSOC);
    if ($conflictRow) {
        $conflict = (string)$conflictRow['container_number'];
        $cStatTxt = ($conflictRow['status'] === 'in_yard') ? 'sudah terisi oleh' : 'sudah dipesan/dialokasikan untuk';
        return [
            'ok' => false,
            'code' => $code,
            'conflict_container' => $conflict,
            'gravity_warning' => null,
            'message' => "ANTI-BENTROK: Slot {$code} {$cStatTxt} peti kemas {$conflict} sehingga tidak dapat dipilih!"
        ];
    }

    $gravityWarning = null;
    if ($tier > 1) {
        $stBelow = $pdo->prepare("SELECT CAST(COALESCE(NULLIF(tier,''), '0') AS UNSIGNED) AS t
            FROM containers
            WHERE status IN ('in_yard','in_transit','on_rail')
              AND UPPER(TRIM(COALESCE(block,''))) = ?
              AND CAST(COALESCE(NULLIF(bay,''), '0') AS UNSIGNED) = ?
              AND CAST(COALESCE(NULLIF(`row`,''), '0') AS UNSIGNED) = ?
              AND CAST(COALESCE(NULLIF(tier,''), '0') AS UNSIGNED) < ?");
        $stBelow->execute([$blkKey, $bay, $row, $tier]);
        $occupiedBelow = array_map('intval', $stBelow->fetchAll(PDO::FETCH_COLUMN));
        $missing = [];
        for ($t = 1; $t < $tier; $t++) {
            if (!in_array($t, $occupiedBelow, true)) $missing[] = "T" . yard_format_coord($t);
        }
        if (!empty($missing)) {
            $gravityWarning = "Catatan Stabilitas Stacking: Level di bawahnya (" . implode(', ', $missing) . ") masih kosong pada {$blkKey}-B{$bayStr}-R{$rowStr}.";
        }
    }

    return [
        'ok' => true,
        'block' => $blkKey,
        'bay' => $bayStr,
        'row' => $rowStr,
        'tier' => $tierStr,
        'code' => $code,
        'conflict_container' => null,
        'gravity_warning' => $gravityWarning,
        'message' => "Slot {$code} tersedia."
    ];
}

/** Ambil seluruh parameter kalibrasi threshold hardware & rule keputusan dari DB */
function cidp_get_thresholds(PDO $pdo): array {
    $defaults = [
        'vgm_tolerance_pct'      => 5.0,
        'vgm_max_gross_kg'       => 35000.0,
        'anpr_min_confidence'    => 85.0,
        'reefer_max_deviation_c' => 2.0,
        'reefer_thermal_trip_c'  => 85.0,
        'free_dwell_days'        => 3,
        'rail_expected_axles'    => 126,
        'ats_switch_max_sec'     => 10.0,
        'vgm_zero_offset_kg'     => 0.0,
        'total_area_ha'          => 35.0,
        'yard_capacity_teus'     => 12500,
        'reefer_plugs_total'     => 300,
        'cfs_area_m2'            => 4000,
        'empty_capacity_teus'    => 2500,
        'annual_target_teus'     => 250000,
        'target_truck_tat_min'   => 25,
        'terminal_name'          => 'Conclusion Intermodal Dry Port (CIDP)',
        'operator_company'       => 'PT Multi Terminal Indonesia (MTI) / Pelindo Group',
        'terminal_corridor'      => 'Cikarang Logistik Koridor Timur Jakarta (Jababeka / EJIP / MM2100)',
        'rail_length_label'      => '2 x 450',
        'gate_lanes_label'       => '6 In / 4 Out',
    ];
    try {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM system_thresholds")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($defaults as $k => $v) {
            if (!isset($rows[$k])) continue;
            if (is_string($v)) {
                $valStr = trim((string)$rows[$k]);
                if ($valStr !== '') $defaults[$k] = $valStr;
            } elseif (is_numeric($rows[$k])) {
                $defaults[$k] = is_int($v) ? (int)$rows[$k] : (float)$rows[$k];
            }
        }
    } catch (Throwable $e) {}
    return $defaults;
}

/** Simpan pembaruan parameter kalibrasi threshold ke database */
function cidp_save_thresholds(PDO $pdo, array $updates): array {
    ensure_integration_schema($pdo);
    $stmt = $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
    foreach ($updates as $k => $v) {
        if ($v === null || $v === '') continue;
        $stmt->execute([mb_substr((string)$k, 0, 60), mb_substr((string)$v, 0, 158)]);
    }
    return cidp_get_thresholds($pdo);
}

/**
 * Mesin Rekomendasi Slot Yard Otomatis (Anti-Bentrok & Minimalkan Shifting/CRP)
 * Menentukan blok & koordinat Bay-Row-Tier terbaik berdasarkan pabean, jenis kargo, dan berat kotor.
 */
function cidp_recommend_yard_slot(PDO $pdo, array $container, ?string $preferredBlock = null): array {
    $customs = strtoupper(trim((string)($container['customs_status'] ?? '')));
    $cargo   = strtolower(trim((string)($container['cargo_type'] ?? 'dry')));
    $size    = strtoupper(trim((string)($container['size_type'] ?? '40FT')));
    $weight  = (float)($container['gross_weight_kg'] ?? 20000);
    $ctrNo   = strtoupper(trim((string)($container['container_number'] ?? '')));

    $blk = strtoupper(trim((string)$preferredBlock));
    $reasonParts = [];

    if ($blk === '') {
        if (in_array($customs, ['RED_LANE_CHECK', 'RED_LANE', 'DOC_HOLD'], true)) {
            $blk = 'E';
            $reasonParts[] = "Status pabean {$customs} -> isolasi Blok E (Behandle/Karantina)";
        } elseif ($cargo === 'reefer' || strpos($size, 'R') !== false) {
            $blk = 'REEFER';
            $reasonParts[] = "Kargo Reefer -> zona daya listrik 380V (Blok REEFER)";
        } elseif ($cargo === 'dg') {
            $blk = 'DG';
            $reasonParts[] = "Kargo Dangerous Goods IMO -> zona bunding aman (Blok DG)";
        } elseif ($cargo === 'empty') {
            $blk = 'EMPTY';
            $reasonParts[] = "Empty Reposition -> zona depot kosong (Blok EMPTY)";
        } elseif ($cargo === 'lcl') {
            $blk = 'CFS';
            $reasonParts[] = "Kargo LCL konsolidasi -> Rampa D1–D5 Gudang CFS (bongkar langsung ke lantai staging LCL)";
        } elseif (strpos($size, '20') !== false) {
            $blk = 'B';
            $reasonParts[] = "Kontainer 20ft dry/impor -> Blok B";
        } else {
            $blk = 'A';
            $reasonParts[] = "Kontainer 40ft/HC reguler -> Blok A";
        }
    } else {
        $reasonParts[] = "Penempatan ke Blok {$blk} ({$cargo})";
    }

    $cat = yard_block_catalog();
    $cfg = $cat[$blk] ?? $cat['A'];
    $maxBay  = min(10, max(3, (int)$cfg['bays']));
    $maxRow  = min(4, max(2, (int)$cfg['rows']));
    $maxTier = ($blk === 'CFS') ? 1 : min(4, max(2, (int)$cfg['tiers']));

    if ($weight >= 24000) {
        $reasonParts[] = "berat ≥ 24t (prioritas Tier rendah agar stabil & minim CRP)";
    }

    // Penumpukan vertikal Bay-per-Bay pada Bay 1..3 terlebih dahulu (agar langsung menumpuk T1->T2->T3 di 2D Matrix & 3D Digital Twin)
    $primaryBays  = ($blk === 'CFS') ? range(1, $maxBay) : range(1, min(3, $maxBay));
    $overflowBays = ($blk === 'CFS' || $maxBay <= 3) ? [] : range(4, $maxBay);
    $stackCap     = ($blk === 'CFS') ? 1 : min($maxTier, 3);

    $scanBays = static function (array $bays, int $tMin, int $tMax) use ($pdo, $blk, $maxRow, $ctrNo, $reasonParts): ?array {
        foreach ($bays as $b) {
            for ($t = $tMin; $t <= $tMax; $t++) {
                for ($r = 1; $r <= $maxRow; $r++) {
                    $val = yard_validate_slot($pdo, $blk, $b, $r, $t, $ctrNo);
                    if ($val['ok'] && empty($val['gravity_warning'])) {
                        return [
                            'ok'     => true,
                            'block'  => $val['block'],
                            'bay'    => $val['bay'],
                            'row'    => $val['row'],
                            'tier'   => $val['tier'],
                            'code'   => $val['code'],
                            'reason' => implode('; ', $reasonParts) . " — slot {$val['code']} bertumpuk rapi & bebas bentrok."
                        ];
                    }
                }
            }
        }
        return null;
    };

    if ($hit = $scanBays($primaryBays, 1, $stackCap)) {
        return $hit;
    }
    if ($maxTier >= 4 && ($hit = $scanBays($primaryBays, 4, $maxTier))) {
        return $hit;
    }
    if (!empty($overflowBays) && ($hit = $scanBays($overflowBays, 1, $maxTier))) {
        return $hit;
    }

    return [
        'ok'     => false,
        'block'  => $blk,
        'bay'    => '',
        'row'    => '',
        'tier'   => '',
        'code'   => '',
        'reason' => "Seluruh slot pada Blok {$blk} sudah terisi/dipesan. Tidak ada slot tersedia untuk direkomendasikan di blok ini."
    ];
}

/**
 * Cari satu slot kosong tervalidasi pada blok CY target untuk alokasi otomatis (Behandle Blok E, Reefer, Buffer D, dll.).
 */
function yard_find_open_slot(PDO $pdo, string $block = 'A', ?string $excludeContainer = null): array {
    $blkKey = yard_normalize_block_key($block);
    $rec = cidp_recommend_yard_slot($pdo, [
        'container_number' => (string)$excludeContainer,
        'gross_weight_kg'  => 20000,
    ], $blkKey);
    if (!empty($rec['ok'])) {
        return $rec;
    }

    $cat = yard_block_catalog();
    $cfg = $cat[$blkKey] ?? $cat['A'];
    for ($t = 1; $t <= max(3, (int)$cfg['tiers']); $t++) {
        for ($b = 1; $b <= max(4, (int)$cfg['bays']); $b++) {
            for ($r = 1; $r <= max(2, (int)$cfg['rows']); $r++) {
                $val = yard_validate_slot($pdo, $blkKey, $b, $r, $t, $excludeContainer);
                if (!empty($val['ok'])) {
                    return [
                        'ok'     => true,
                        'block'  => $val['block'],
                        'bay'    => $val['bay'],
                        'row'    => $val['row'],
                        'tier'   => $val['tier'],
                        'code'   => $val['code'],
                        'reason' => "Slot alternatif tersedia pada {$val['code']}.",
                    ];
                }
            }
        }
    }

    return [
        'ok'     => false,
        'block'  => $blkKey,
        'bay'    => '01',
        'row'    => '01',
        'tier'   => '01',
        'code'   => "{$blkKey}-B01-R01-T01",
        'reason' => "Fallback koordinat dasar Blok {$blkKey}.",
    ];
}

/**
 * Mengembalikan peta koordinat slot yang terisi / sudah dipesan serta daftar slot kosong murni per blok
 * sehingga dropdown slotting hanya menampilkan slot yang benar-benar tersedia.
 */
function cidp_get_occupied_yard_map(PDO $pdo, ?string $excludeContainer = null): array {
    $occupied = [];
    $sql = "SELECT container_number, UPPER(TRIM(COALESCE(block,''))) AS blk,
                   CAST(COALESCE(NULLIF(bay,''),'0') AS UNSIGNED) AS b,
                   CAST(COALESCE(NULLIF(`row`,''),'0') AS UNSIGNED) AS r,
                   CAST(COALESCE(NULLIF(tier,''),'0') AS UNSIGNED) AS t
            FROM containers
            WHERE status IN ('in_yard','in_transit','on_rail')
              AND bay IS NOT NULL AND `row` IS NOT NULL AND tier IS NOT NULL";
    $params = [];
    if ($excludeContainer !== null && trim($excludeContainer) !== '') {
        $sql .= " AND container_number <> ?";
        $params[] = strtoupper(trim($excludeContainer));
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        if ($row['blk'] === '' || (int)$row['b'] <= 0 || (int)$row['r'] <= 0 || (int)$row['t'] <= 0) {
            continue;
        }
        $key = (int)$row['b'] . '-' . (int)$row['r'] . '-' . (int)$row['t'];
        $occupied[$row['blk']][$key] = $row['container_number'];
    }
    return $occupied;
}

/**
 * Mesin Rekomendasi Keputusan Operasional Terpadu (Control Tower Decision Engine)
 * Mengolah status aktual sensor & database menjadi tindakan prioritas berbasis aturan.
 */
function cidp_build_decision_report(PDO $pdo): array {
    $th = cidp_get_thresholds($pdo);
    $freeDays = max(1, (int)$th['free_dwell_days']);
    $decisions = [];

    try {
        // 1. Reefer ALARM keputusan darurat suhu/ATS (hanya status terbaru yang masih aktif tercolok)
        $rfAlms = cidp_get_latest_active_reefer_alerts($pdo, 3);
        if (!empty($rfAlms)) {
            $first = $rfAlms[0];
            $decisions[] = [
                'priority' => 'critical',
                'source'   => 'Sensor Suhu LoRaWAN + ATS',
                'title'    => count($rfAlms) . " Alarm Suhu Reefer (> ±{$th['reefer_max_deviation_c']}°C)",
                'reason'   => "{$first['container_number']} ({$first['socket_id']}) terbaca {$first['supply_temp_c']}°C vs setpoint {$first['set_temp_c']}°C.",
                'action'   => 'Inspeksi kompresor segera & verifikasi backup ATS Genset.',
                'href'     => 'dashboard.php?page=reefer',
                'cta'      => 'Tangani Reefer'
            ];
        }

        // 2. Kontainer HOLD / Jalur Merah / E-Seal Tamper
        $redCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status NOT IN ('gate_out','expected') AND customs_status IN ('RED_LANE_CHECK','DOC_HOLD')")->fetchColumn();
        if ($redCnt > 0) {
            $decisions[] = [
                'priority' => 'high',
                'source'   => 'CEISA 4.0 + X-Ray + JT701 E-Seal',
                'title'    => "{$redCnt} Box Terkunci Interlock Pabean",
                'reason'   => 'Status RED_LANE_CHECK / DOC_HOLD terdeteksi pada manifest pabean/segel.',
                'action'   => 'Prioritaskan pemindahan Blok E untuk X-Ray 6 MeV / input LHP Behandle.',
                'href'     => 'dashboard.php?page=customs',
                'cta'      => 'Buka Bea Cukai'
            ];
        }

        // 3. Antrean DLQ Anomali Gate/Sensor
        $dlqCnt = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status = 'QUARANTINED'")->fetchColumn();
        if ($dlqCnt > 0) {
            $decisions[] = [
                'priority' => 'high',
                'source'   => 'ANPR + Weighbridge 80T + DLQ',
                'title'    => "{$dlqCnt} Payload Anomali di Karantina DLQ",
                'reason'   => "Payload gagal aturan (deviasi VGM > {$th['vgm_tolerance_pct']}%, e-DO expired, atau mismatch OCR).",
                'action'   => 'Putuskan SOP Putar Balik (Turn-Back) atau Verifikasi & Override.',
                'href'     => 'dashboard.php?page=integration',
                'cta'      => 'Resolusi DLQ'
            ];
        }

        // 4. Demurrage / Overstay vs Masa Bebas
        $overStay = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND gate_in_time IS NOT NULL AND DATEDIFF(NOW(), gate_in_time) > {$freeDays}")->fetchColumn();
        if ($overStay > 0) {
            $decisions[] = [
                'priority' => 'medium',
                'source'   => 'Timer Dwell Time YMS vs Billing',
                'title'    => "{$overStay} Box Melewati Free Time (> {$freeDays} Hari)",
                'reason'   => "Dwell time melampaui batas free storage {$freeDays} hari dan mulai terkena argo progresif.",
                'action'   => 'Dorong percepatan Gate-Out / muat KA Outbound & validasi tagihan penumpukan.',
                'href'     => 'dashboard.php?page=yard',
                'cta'      => 'Kelola Yard'
            ];
        }

        // 5. Antrean Truk Gate vs Pilihan Moda Rel
        $gateQueue = (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE status IN ('queuing','at_gate')")->fetchColumn();
        if ($gateQueue >= 4) {
            $decisions[] = [
                'priority' => 'medium',
                'source'   => 'ANPR Gate + Frauscher Siding',
                'title'    => "Kepadatan Gate Terdeteksi ({$gateQueue} Truk Antre)",
                'reason'   => 'Volume truk di kompleks gerbang tinggi; potensi bottleneck buffer.',
                'action'   => 'Aktifkan seluruh 6 lajur Gate-In dan alihkan muatan ekspor siap ke Siding KA.',
                'href'     => 'dashboard.php?page=gate',
                'cta'      => 'Atur Gate'
            ];
        }
    } catch (Throwable $e) {}

    if (empty($decisions)) {
        $decisions[] = [
            'priority' => 'ok',
            'source'   => 'Seluruh Sensor 4-Layer',
            'title'    => 'Operasi Seluruh Zona Sehat & Terkendali',
            'reason'   => 'Tidak ada pelanggaran ambang batas VGM, suhu Reefer, segel JT701, ataupun DLQ aktif.',
            'action'   => 'Pertahankan dispatch standar dan pantau stream telemetri masuk.',
            'href'     => 'dashboard.php?page=twin',
            'cta'      => 'Pantau Live 3D'
        ];
    }

    return $decisions;
}

/**
 * Bangun 30 baris master Pre-Advice EDI deterministik (berada DI LUAR terminal / Pre-Gate)
 */
function cidp_build_preadvice_seed(): array {
    $lines = [
        ['MSCU', 'MSC Indonesia', '42G1', '40FT HIGH CUBE'],
        ['MAEU', 'Maersk Line', '22G1', '20FT STANDARD'],
        ['CMAU', 'CMA CGM', '42G1', '40FT HIGH CUBE'],
        ['ONEU', 'Ocean Network Express', '22G1', '20FT STANDARD'],
        ['HLCU', 'Hapag-Lloyd', '45G1', '40FT HIGH CUBE'],
        ['TGHU', 'PT Samudera Logistik Prima', '22G1', '20FT STANDARD'],
    ];
    $drivers  = ['Rahmat Hidayat','Slamet Riyadi','Joko Susilo','Anton Wijaya','Bambang Hermawan','Dedi Kurniawan','Wahyu Pratama','Fajar Nugroho','Gunawan Saputra','Hendra Setiawan','Irwan Maulana','Yusuf Hakim','Taufik Hidayat','Bambang Supriyadi','Agus Salim'];
    $trucking = ['PT Samudera Logistik Prima','PT Cikarang Trans Logistik','PT Bekasi Karya Angkut','PT Mitra Kontainer Nusantara','PT Jababeka Lintas Raya'];
    $blocks   = ['A','B','C','D','E'];
    $anomCatalog = cidp_preadvice_anomalies_catalog();
    $rows = [];
    for ($i = 1; $i <= 30; $i++) {
        $ln = $lines[($i - 1) % count($lines)];
        $cargo = 'dry';
        $iso = $ln[2];
        $size = $ln[3];
        if (in_array($i, [4, 9, 14, 19, 24], true)) {
            $cargo = 'reefer'; $iso = '45R1'; $size = '40FT HIGH CUBE REEFER';
        } elseif (in_array($i, [7, 21], true)) {
            $cargo = 'dg';
        } elseif (in_array($i, [12, 26, 30], true)) {
            $cargo = 'empty';
        }
        $anom = $anomCatalog[$i] ?? null;
        $defSeal = 'SL-CIDP-' . str_pad((string)(80000 + $i), 5, '0', STR_PAD_LEFT);
        $first10 = $ln[0] . str_pad((string)(918000 + $i * 37), 6, '0', STR_PAD_LEFT);
        $cn = $first10 . iso6346_check_digit($first10);
        $rows[] = [
            'pre_gate_code'        => sprintf('PG-%s-%03d', date('ymd'), $i),
            'truck_plate'          => sprintf('B %d %s', 1000 + ($i * 137) % 8999, ['UIX','KFA','TRB','DPL','CKR'][$i % 5]),
            'rfid_tag'             => sprintf('E2801170000002048911%04d', $i),
            'driver_name'          => $drivers[($i - 1) % count($drivers)],
            'company'              => $trucking[($i - 1) % count($trucking)],
            'job_type'             => 'drop_off',
            'mission_type'         => $cargo === 'empty' ? 'empty_return' : 'drop_export',
            'do_number'            => sprintf('DO-%s-%04d', date('Y'), 7000 + $i),
            'container_number'     => $cn,
            'iso_code'             => $iso,
            'size_type'            => $size,
            'cargo_type'           => $cargo,
            'owner_company'        => $ln[1],
            'target_block'         => $cargo === 'reefer' ? 'REEFER' : ($cargo === 'dg' ? 'DG' : ($cargo === 'empty' ? 'EMPTY' : $blocks[($i - 1) % count($blocks)])),
            'eta'                  => date('Y-m-d H:i:s', strtotime('+' . (10 + $i * 7) . ' minutes')),
            'anomaly_code'         => $anom['anomaly_code'] ?? null,
            'anomaly_title'        => $anom['anomaly_title'] ?? null,
            'anomaly_stage'        => $anom['anomaly_stage'] ?? null,
            'anomaly_notes'        => $anom['anomaly_notes'] ?? null,
            'declared_weight_kg'   => $anom['declared_weight_kg'] ?? 26500.00,
            'actual_weight_kg'     => $anom['actual_weight_kg'] ?? 26750.00,
            'seal_number'          => $anom['seal_number'] ?? $defSeal,
            'actual_seal_ocr'      => $anom['actual_seal_ocr'] ?? $defSeal,
            'actual_container_ocr' => $anom['actual_container_ocr'] ?? null,
        ];
    }
    return $rows;
}

/**
 * Kosongkan 100% isi di dalam terminal Dry Port & kembalikan seluruh kontainer/truk ke tahap awal Pre-Gate (di luar terminal).
 */
function cidp_reset_all_to_pregate(PDO $pdo): array {
    cidp_invalidate_schema_cache();
    if (function_exists('cidp_ensure_dryport_intermodal_schema')) {
        cidp_ensure_dryport_intermodal_schema($pdo, true);
    }
    if (function_exists('cidp_seed_200_pregate_reset')) {
        $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('clean_200_pregate_reset_v1', '1', 'Reset penuh & 200 Pre-Advice semua proses siap operasional') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
        return cidp_seed_200_pregate_reset($pdo);
    }
    if (function_exists('cidp_seed_intermodal_5flows')) {
        return cidp_seed_intermodal_5flows($pdo, false);
    }
    if (function_exists('cidp_ensure_gate_schema')) {
        cidp_ensure_gate_schema($pdo);
    }

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach (['yard_events', 'billing_invoices', 'cfs_pallets', 'cfs_jobs', 'reefer_telemetry', 'trains', 'integration_dlq', 'processed_events', 'preadvice', 'trucks', 'containers'] as $tbl) {
        try {
            $pdo->exec("DELETE FROM `{$tbl}`");
        } catch (Throwable $e) {}
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    // Seluruh 15 unit alat berat kembali idle tanpa muatan
    try {
        $pdo->exec("UPDATE equipment SET status='idle', current_container=NULL, hours_today=0.0, last_updated=NOW()");
        $stResetEq = $pdo->prepare("UPDATE equipment SET gps_x=?, gps_y=?, last_block=?, status='idle', current_container=NULL WHERE equipment_id=?");
        foreach (cidp_master_equipment_fleet() as $fm) {
            $stResetEq->execute([$fm['gps_x'], $fm['gps_y'], $fm['last_block'], $fm['equipment_id']]);
        }
    } catch (Throwable $e) {}

    // Kosongkan 100% slot rak Gudang CFS (master_lokasi)
    try {
        cfs_ensure_master_lokasi_grid($pdo);
        $pdo->exec("UPDATE master_lokasi SET status='kosong', pallet_sscc=NULL, commodity_name=NULL");
    } catch (Throwable $e) {}

    // Tanam 30 booking Pre-Advice beserta truk ('scheduled') & kontainer ('expected') yang 100% masih di LUAR terminal
    $seed = cidp_build_preadvice_seed();
    $pdo->beginTransaction();
    $insPa = $pdo->prepare("INSERT INTO preadvice (pre_gate_code, truck_plate, rfid_tag, driver_name, company, job_type, do_number, container_number, iso_code, size_type, cargo_type, owner_company, target_block, eta, status, source, anomaly_code, anomaly_title, anomaly_stage, anomaly_notes, declared_weight_kg, actual_weight_kg, seal_number, actual_seal_ocr, actual_container_ocr)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'SCHEDULED', 'EDI-940', ?,?,?,?,?,?,?,?,?)");
    $insTr = $pdo->prepare("INSERT INTO trucks (license_plate, rfid_tag, driver_name, company, job_type, mission_type, do_number, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, 'scheduled')");
    $insCt = $pdo->prepare("INSERT INTO containers (container_number, iso_code, size_type, cargo_type, rfid_tag, owner_company, seal_number, gross_weight_kg, customs_status, block, bay, `row`, tier, status)
        VALUES (?,?,?,?,?,?,?,?, 'PENDING', 'OUTSIDE', NULL, NULL, NULL, 'expected')");

    foreach ($seed as $idx => $r) {
        $insPa->execute([
            $r['pre_gate_code'], $r['truck_plate'], $r['rfid_tag'], $r['driver_name'], $r['company'],
            $r['job_type'], $r['do_number'], $r['container_number'], $r['iso_code'], $r['size_type'],
            $r['cargo_type'], $r['owner_company'], $r['target_block'], $r['eta'],
            $r['anomaly_code'], $r['anomaly_title'], $r['anomaly_stage'], $r['anomaly_notes'],
            $r['declared_weight_kg'], $r['actual_weight_kg'],
            $r['seal_number'], $r['actual_seal_ocr'], $r['actual_container_ocr']
        ]);

        $tareKg  = 12500.00;
        $grossKg = ($r['cargo_type'] === 'empty') ? ($tareKg + 2300.00) : ($tareKg + (float)$r['actual_weight_kg']);
        $recLane = ($r['cargo_type'] === 'reefer' || $r['cargo_type'] === 'dg')
            ? 'IN-06'
            : ($r['cargo_type'] === 'empty' ? 'IN-05' : ('IN-0' . (($idx % 3) + 1)));

        $insTr->execute([
            $r['truck_plate'], $r['rfid_tag'], $r['driver_name'], $r['company'],
            $r['job_type'], $r['mission_type'], $r['do_number'], $r['container_number'],
            $r['target_block'], 'Menunggu di Pre-Gate -> Blok ' . $r['target_block'],
            $grossKg, $tareKg, $recLane
        ]);

        $insCt->execute([
            $r['container_number'], $r['iso_code'], $r['size_type'], $r['cargo_type'],
            $r['rfid_tag'], $r['owner_company'], $r['seal_number'],
            ($r['cargo_type'] === 'empty') ? 2300.00 : (float)$r['declared_weight_kg']
        ]);
    }

    // Rangkaian kereta dijadwalkan kosong (0 gerbong terisi di dalam siding)
    $stmtTrSeed = $pdo->prepare("INSERT INTO trains (train_code, origin, destination, total_wagons, loaded_wagons, status, arrival_time, departure_time) VALUES (?, ?, ?, 30, 0, 'scheduled', NULL, NULL)");
    $stmtTrSeed->execute(['KA 2518', 'Pelabuhan Tanjung Priok (Pasoso)', 'CIDP Cikarang Hub']);
    $stmtTrSeed->execute(['KA 2519', 'CIDP Cikarang Hub', 'Pelabuhan Tanjung Priok (Pasoso)']);
    $pdo->commit();

    cidp_set_bcp_state(false, 'Terminal dikosongkan & dimulai dari awal (Pre-Gate).');
    @unlink(cidp_rate_cache_file());
    if (function_exists('cidp_invalidate_live_twin_cache')) {
        cidp_invalidate_live_twin_cache();
    }

    return [
        'success'          => true,
        'preadvice_seeded' => count($seed),
        'inside_terminal'  => 0,
        'message'          => 'Seluruh isi di dalam Dry Port telah dikosongkan (0 kontainer di Yard/CFS/Reefer, 0 tagihan, 0 riwayat). 30 kontainer & truk kini siap dari awal di Pre-Gate.'
    ];
}

// =============================================================================
// PENUGASAN OTOMATIS ALAT BERAT & OPERATOR BERDASARKAN BLOK (SSoT)
// =============================================================================
function cidp_default_block_operator_catalog(): array {
    return [
        'A'      => ['block_code' => 'A',      'zone_label' => 'Blok A — Laden Ekspor',           'equipment_id' => 'RS-01',  'operator_name' => 'Budi Santoso'],
        'B'      => ['block_code' => 'B',      'zone_label' => 'Blok B — Laden Impor',            'equipment_id' => 'RS-02',  'operator_name' => 'Agus Setiawan'],
        'C'      => ['block_code' => 'C',      'zone_label' => 'Blok C — Domestik Fast-Turn',     'equipment_id' => 'RTG-04', 'operator_name' => 'Wahyu Pratama'],
        'D'      => ['block_code' => 'D',      'zone_label' => 'Blok D — Buffer Siding KA',       'equipment_id' => 'RTG-05', 'operator_name' => 'Fajar Nugroho'],
        'E'      => ['block_code' => 'E',      'zone_label' => 'Blok E — Behandle / Karantina',   'equipment_id' => 'FL-02',  'operator_name' => 'Taufik Hidayat'],
        'DG'     => ['block_code' => 'DG',     'zone_label' => 'Blok DG — Hazard IMDG B3',        'equipment_id' => 'RS-02',  'operator_name' => 'Agus Setiawan'],
        'REEFER' => ['block_code' => 'REEFER', 'zone_label' => 'Blok Reefer — Cold Chain 380V',   'equipment_id' => 'RS-03',  'operator_name' => 'Rudi Hermawan'],
        'EMPTY'  => ['block_code' => 'EMPTY',  'zone_label' => 'Blok Empty — Depo Kosong',        'equipment_id' => 'RS-04',  'operator_name' => 'Slamet Riyadi'],
        'CFS'    => ['block_code' => 'CFS',    'zone_label' => 'Gudang CFS — Rampa D1–D5 LCL',    'equipment_id' => 'FL-01',  'operator_name' => 'Ahmad Fauzi'],
        'RAIL'   => ['block_code' => 'RAIL',   'zone_label' => 'Rel Siding KA Pasoso (RMGC)',     'equipment_id' => 'RTG-01', 'operator_name' => 'Joko Susilo'],
    ];
}

function cidp_ensure_block_operator_rules(PDO $pdo, bool $force = false): void {
    static $done = false;
    if (!$force && $done) return;
    $stamp = cidp_schema_stamp_path('block_ops');
    if (!$force && is_file($stamp) && (time() - (int)@filemtime($stamp)) < 600) {
        $done = true;
        return;
    }
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS block_operator_assignments (
            block_code VARCHAR(20) PRIMARY KEY,
            zone_label VARCHAR(100) NOT NULL,
            equipment_id VARCHAR(30) NOT NULL,
            operator_name VARCHAR(100) NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ins = $pdo->prepare("INSERT IGNORE INTO block_operator_assignments (block_code, zone_label, equipment_id, operator_name) VALUES (?, ?, ?, ?)");
        foreach (cidp_default_block_operator_catalog() as $r) {
            $ins->execute([$r['block_code'], $r['zone_label'], $r['equipment_id'], $r['operator_name']]);
        }
        @file_put_contents($stamp, (string)time());
    } catch (Throwable $e) {}
}

function cidp_get_block_operator_map(PDO $pdo): array {
    cidp_ensure_block_operator_rules($pdo);
    $map = cidp_default_block_operator_catalog();
    try {
        $rows = $pdo->query("SELECT block_code, zone_label, equipment_id, operator_name FROM block_operator_assignments")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $k = strtoupper(trim((string)$row['block_code']));
            if ($k !== '') {
                $map[$k] = $row;
            }
        }
    } catch (Throwable $e) {}
    return $map;
}

function cidp_resolve_block_operator(PDO $pdo, string $blockCode, ?string $explicitEq = null, ?string $explicitOp = null): array {
    $blk = strtoupper(trim($blockCode));
    if ($blk === 'YARD' || $blk === '') $blk = 'A';
    if ($blk === 'GATE_OUT' || $blk === 'GATE') $blk = 'A';

    $map  = cidp_get_block_operator_map($pdo);
    $rule = $map[$blk] ?? $map['A'];

    $eqId = trim((string)($explicitEq ?? ''));
    $opNm = trim((string)($explicitOp ?? ''));

    if ($eqId === '') {
        $eqId = $rule['equipment_id'];
        if ($opNm === '') {
            $opNm = $rule['operator_name'];
        }
    } elseif ($opNm === '') {
        try {
            $st = $pdo->prepare("SELECT operator_name FROM equipment WHERE equipment_id = ? LIMIT 1");
            $st->execute([$eqId]);
            $opNm = (string)($st->fetchColumn() ?: '');
        } catch (Throwable $e) {}
        if ($opNm === '') {
            $opNm = $rule['operator_name'];
        }
    }

    return [
        'block'         => $blk,
        'zone_label'    => $rule['zone_label'] ?? ("Blok {$blk}"),
        'equipment_id'  => $eqId,
        'operator_name' => $opNm,
        'rule_eq'       => $rule['equipment_id'],
        'rule_op'       => $rule['operator_name'],
    ];
}

// =============================================================================
// OTOMASI RAMPA GUDANG CFS (HW-06 ULTRASONIK & FL-01..04) - END TO END
// =============================================================================
function cidp_cfs_find_free_ramp(PDO $pdo, ?string $preferredRamp = null): string {
    $allRamps = ['D1', 'D2', 'D3', 'D4', 'D5'];
    $busy = [];
    try {
        $rows = $pdo->query("SELECT DISTINCT UPPER(TRIM(dock_ramp)) FROM cfs_jobs WHERE status IN ('IN_PROGRESS','PENDING','HOLD') AND COALESCE(dock_ramp,'') <> ''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $r) {
            if ($r !== '') $busy[$r] = true;
        }
    } catch (Throwable $e) {}

    $pref = strtoupper(trim((string)$preferredRamp));
    if (in_array($pref, $allRamps, true) && !isset($busy[$pref])) {
        return $pref;
    }
    foreach ($allRamps as $d) {
        if (!isset($busy[$d])) return $d;
    }
    return in_array($pref, $allRamps, true) ? $pref : 'D1';
}

function cidp_cfs_assign_free_ramp_auto(PDO $pdo, array $ctx): array {
    $ctr = strtoupper(trim((string)($ctx['container_number'] ?? '')));
    if ($ctr === '') {
        $ctr = 'LCL-' . date('His') . '-' . rand(10, 99);
    }

    $cfsRule = cidp_resolve_block_operator($pdo, 'CFS');
    $cfsEqId = $cfsRule['equipment_id'] ?: 'FL-01';
    $cfsOpNm = $cfsRule['operator_name'] ?: 'Ahmad Fauzi';

    $cStmt = $pdo->prepare("SELECT booking_bl_number, consignee_shipper, owner_company, gross_weight_kg FROM containers WHERE container_number = ? LIMIT 1");
    $cStmt->execute([$ctr]);
    $cRow = $cStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $plate = strtoupper(trim((string)($ctx['truck_plate'] ?? '')));
    if ($plate === '') {
        $tStmt = $pdo->prepare("SELECT license_plate FROM trucks WHERE container_number = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
        $tStmt->execute([$ctr]);
        $plate = strtoupper(trim((string)($tStmt->fetchColumn() ?: '')));
    }
    if ($plate === '') {
        $pStmt = $pdo->prepare("SELECT truck_plate FROM preadvice WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $pStmt->execute([$ctr]);
        $plate = strtoupper(trim((string)($pStmt->fetchColumn() ?: '')));
    }

    $rawJobType = strtoupper(trim((string)($ctx['job_type'] ?? 'STRIPPING')));
    if ($rawJobType === 'PICKUP' || $rawJobType === 'AMBIL' || $rawJobType === 'OUTBOUND') {
        $jobType = 'STUFFING';
    } elseif (!in_array($rawJobType, ['STRIPPING', 'STUFFING', 'CROSS_DOCK'], true)) {
        $jobType = 'STRIPPING';
    } else {
        $jobType = $rawJobType;
    }
    $isPickupMode = ($jobType === 'STUFFING');

    $party  = trim((string)($ctx['shipper_consignee'] ?? $cRow['consignee_shipper'] ?? $cRow['owner_company'] ?? 'Customer Gudang LCL'));
    $blNo   = trim((string)($ctx['bl_number'] ?? $cRow['booking_bl_number'] ?? ('LCL-' . substr($ctr, 0, 8))));
    $pkgs   = max(1, (int)($ctx['total_packages'] ?? 24));
    $wtKg   = (float)($ctx['total_weight_kg'] ?? ($cRow['gross_weight_kg'] ?: 8500));
    $cbm    = (float)($ctx['total_cbm'] ?? round(max(1.2, $wtKg / 350), 2));
    $source = trim((string)($ctx['source'] ?? 'HW-06 Sensor Ultrasonik Rampa'));
    $modeLbl = $isPickupMode ? 'AMBIL LCL' : 'BONGKAR LCL';
    $plateTag = $plate !== '' ? "[PLAT:{$plate}] " : '';

    // Cek apakah kontainer/kode kargo sudah memiliki job CFS terbuka
    $chkEx = $pdo->prepare("SELECT * FROM cfs_jobs WHERE container_number = ? AND status IN ('PENDING','IN_PROGRESS') ORDER BY id DESC LIMIT 1");
    $chkEx->execute([$ctr]);
    $exJob = $chkEx->fetch(PDO::FETCH_ASSOC);

    if ($exJob) {
        $ramp = (!empty($ctx['dock_ramp']) && preg_match('/^D[1-5]$/i', (string)$ctx['dock_ramp']))
            ? strtoupper((string)$ctx['dock_ramp'])
            : (preg_match('/^D[1-5]$/i', (string)$exJob['dock_ramp']) ? strtoupper((string)$exJob['dock_ramp']) : cidp_cfs_find_free_ramp($pdo));
        $jobNo = (string)$exJob['job_number'];
        $jobId = (int)$exJob['id'];
        $pdo->prepare("UPDATE cfs_jobs SET job_type = ?, status = 'IN_PROGRESS', dock_ramp = ?, operator_name = ?, start_time = COALESCE(start_time, NOW()), tally_notes = CONCAT(IFNULL(tally_notes,''), '\n', ?) WHERE id = ?")
            ->execute([$jobType, $ramp, $cfsOpNm, "{$plateTag}{$modeLbl} di Rampa {$ramp} via {$source}.", $jobId]);
    } else {
        $ramp  = cidp_cfs_find_free_ramp($pdo, $ctx['dock_ramp'] ?? null);
        $jobNo = 'JO-' . ($isPickupMode ? 'AMB' : 'BKR') . '-' . date('ymd') . '-' . rand(100, 999);
        $pdo->prepare("INSERT INTO cfs_jobs (job_number, job_type, container_number, dock_ramp, shipper_consignee, bl_number, total_packages, total_weight_kg, total_cbm, customs_status, status, operator_name, start_time, tally_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'SPPB_CLEARED', 'IN_PROGRESS', ?, NOW(), ?)")
            ->execute([$jobNo, $jobType, $ctr, $ramp, $party, $blNo, $pkgs, $wtKg, $cbm, $cfsOpNm, "{$plateTag}{$modeLbl} di Rampa {$ramp} dari {$source}."]);
        $jobId = (int)$pdo->lastInsertId();
    }

    $bayNo = max(1, min(5, (int)preg_replace('/\D/', '', $ramp) ?: 1));
    if (!empty($cRow)) {
        $pdo->prepare("UPDATE containers SET block = 'CFS', bay = ?, status = 'in_yard', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
            ->execute([str_pad((string)$bayNo, 2, '0', STR_PAD_LEFT), $ctr]);
    }
    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = COALESCE(arrived_at, NOW()) WHERE container_number = ?")
        ->execute([$ctr]);

    if ($plate !== '') {
        $tEx = $pdo->prepare("SELECT id FROM trucks WHERE license_plate = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
        $tEx->execute([$plate]);
        $tid = $tEx->fetchColumn();
        $tJob = $isPickupMode ? 'pick_up' : 'drop_off';
        $tMis = $isPickupMode ? 'lcl_pickup' : 'drop_import';
        $tDst = "Rampa {$ramp} ({$modeLbl} • {$cfsEqId})";
        if ($tid) {
            $pdo->prepare("UPDATE trucks SET status = 'in_yard', job_type = ?, mission_type = ?, target_block = 'CFS', container_number = ?, destination = ? WHERE id = ?")
                ->execute([$tJob, $tMis, $ctr, $tDst, $tid]);
        } else {
            $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, job_type, mission_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status, gate_in_time)
                VALUES (?, 'Driver Gudang LCL', ?, ?, ?, ?, 'CFS', ?, ?, 8000, 'IN-02', 'in_yard', NOW())")
                ->execute([$plate, $party ?: 'PT Ekspedisi LCL', $tJob, $tMis, $ctr, $tDst, $isPickupMode ? 8000 : (8000 + $wtKg)]);
        }
    }

    $dockY = 232.0 + ($bayNo - 1) * 38.0;
    $pdo->prepare("UPDATE equipment SET status = 'operating', current_container = ?, operator_name = ?, last_block = 'CFS', gps_x = 148.0, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
        ->execute([$ctr, $cfsOpNm, $dockY, $cfsEqId]);

    $invCfs = function_exists('accrue_billing')
        ? accrue_billing($pdo, $ctr, "Gudang LCL {$modeLbl} Rampa {$ramp} ({$jobNo})", 'cfs_amount', 650000)
        : '-';
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, billable_amount, notes, created_at)
        VALUES ('CFS_DOCK_IN', ?, ?, 'CFS', ?, 650000, ?, NOW())")
        ->execute([$ctr, $cfsEqId, $cfsOpNm, "{$source}: {$modeLbl} {$ctr} (" . ($plate ?: 'Gate-In') . ") aktif di Rampa {$ramp} ({$jobNo}) oleh {$cfsEqId} ({$cfsOpNm})."]);

    return [
        'job_id'           => $jobId,
        'job_number'       => $jobNo,
        'job_type'         => $jobType,
        'mode_label'       => $modeLbl,
        'dock_ramp'        => $ramp,
        'container_number' => $ctr,
        'truck_plate'      => $plate,
        'equipment_id'     => $cfsEqId,
        'operator_name'    => $cfsOpNm,
        'invoice_number'   => $invCfs,
    ];
}

function cidp_cfs_complete_job_unified(PDO $pdo, int $jobId = 0, ?string $dockRamp = null, string $actorLabel = ''): array {
    $cfsRule = cidp_resolve_block_operator($pdo, 'CFS');
    $cfsEqId = $cfsRule['equipment_id'] ?: 'FL-01';
    $cfsOpNm = $actorLabel !== '' ? $actorLabel : ($cfsRule['operator_name'] ?: 'Ahmad Fauzi');

    if ($jobId > 0) {
        $jbStmt = $pdo->prepare("SELECT * FROM cfs_jobs WHERE id = ? LIMIT 1");
        $jbStmt->execute([$jobId]);
    } elseif ($dockRamp !== null && $dockRamp !== '') {
        $jbStmt = $pdo->prepare("SELECT * FROM cfs_jobs WHERE dock_ramp = ? AND status IN ('IN_PROGRESS','PENDING','HOLD') ORDER BY id DESC LIMIT 1");
        $jbStmt->execute([strtoupper(trim($dockRamp))]);
    } else {
        throw new Exception('Job ID atau Rampa Gudang LCL wajib dipilih.');
    }

    $row = $jbStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new Exception('Job aktif di Rampa Gudang LCL tidak ditemukan.');
    }

    $pdo->prepare("UPDATE cfs_jobs SET status = 'COMPLETED', completed_time = NOW() WHERE id = ?")
        ->execute([$row['id']]);

    $extraDesc = '';
    $cnBox = strtoupper(trim((string)($row['container_number'] ?? '')));
    $jType = strtoupper((string)($row['job_type'] ?? 'STRIPPING'));
    $savedPlate = '';
    if (preg_match('/\[PLAT:([^\]]+)\]/i', (string)($row['tally_notes'] ?? ''), $pm)) {
        $savedPlate = strtoupper(trim($pm[1]));
    }

    if ($jType === 'STRIPPING') {
        // 1. Pastikan muatan LCL hasil bongkar tercatat sebagai SIAP DIAMBIL di gudang (staging sederhana tanpa layout rak)
        if ($cnBox !== '') {
            $chkPal = $pdo->prepare("SELECT COUNT(*) FROM cfs_pallets WHERE container_origin = ?");
            $chkPal->execute([$cnBox]);
            if ((int)$chkPal->fetchColumn() === 0) {
                $newSscc = '001899' . date('His') . rand(100000, 999999);
                $ptyName = trim((string)($row['shipper_consignee'] ?: 'Customer LCL CIDP'));
                $pkgCnt  = max(1, (int)($row['total_packages'] ?: 24));
                $wtVal   = max(150.0, (float)($row['total_weight_kg'] ?: 8500.0));
                $cbmVal  = max(1.2, (float)($row['total_cbm'] ?: round($wtVal / 350, 2)));
                $pdo->prepare("INSERT INTO cfs_pallets (job_id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date)
                    VALUES (?, ?, ?, ?, ?, 'general', ?, ?, ?, 'STAGING-LCL', ?, 'CLEARED', 'IN_RACK', NOW())")
                    ->execute([(int)$row['id'], $newSscc, $cnBox, "Kargo LCL Ex-{$cnBox}", $ptyName, $pkgCnt, $wtVal, $cbmVal, $row['bl_number'] ?: 'SPPB-LCL']);
            }
        }

        // 2. Jika ada kontainer fisik ISO di tabel containers, ubah jadi EMPTY ke Blok EMPTY
        if ($cnBox !== '') {
            $cMeta = $pdo->prepare("SELECT id, shipping_line, size_type FROM containers WHERE container_number = ? LIMIT 1");
            $cMeta->execute([$cnBox]);
            $cm = $cMeta->fetch(PDO::FETCH_ASSOC);
            if ($cm) {
                $recEmp = function_exists('cidp_recommend_smart_slot')
                    ? cidp_recommend_smart_slot($pdo, [
                        'load_status'    => 'EMPTY',
                        'cargo_type'     => 'empty',
                        'flow_direction' => 'EMPTY_RETURN',
                        'shipping_line'  => $cm['shipping_line'] ?? 'Maersk Line',
                        'size_type'      => $cm['size_type'] ?? '40FT HIGH CUBE',
                    ])
                    : ['block' => 'EMPTY', 'bay' => 1, 'row' => 1, 'tier' => 1, 'code' => 'EMPTY-B01-R01-T01'];
                $pdo->prepare("UPDATE containers SET load_status = 'EMPTY', flow_direction = 'EMPTY_RETURN', lifecycle_state = 'AVAILABLE', empty_grade = 'CLEAN_AVAILABLE', cargo_type = 'empty', status = 'in_yard', block = 'EMPTY', bay = ?, `row` = ?, tier = ?, customs_status = 'SPPB_CLEARED', do_status = 'NOT_REQUIRED' WHERE container_number = ?")
                    ->execute([(int)($recEmp['bay'] ?? 1), (int)($recEmp['row'] ?? 1), (int)($recEmp['tier'] ?? 1), $cnBox]);
                $extraDesc .= " Kontainer {$cnBox} kosong masuk Blok EMPTY ({$recEmp['code']}).";
            }
        }

        // 3. Truk pengantar selesai bongkar -> arahkan ke Trigger Gate-Out
        if ($cnBox !== '') {
            $pdo->prepare("UPDATE trucks SET status = 'at_gate', weight_gross = COALESCE(NULLIF(weight_tare,0), 8000), destination = ?, container_number = NULL WHERE container_number = ? AND status <> 'gate_out'")
                ->execute(["Menunggu Trigger Gate-Out (Selesai Bongkar LCL {$cnBox})", $cnBox]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_TRUCK_TO_YARD' AND status <> 'COMPLETED'")
                ->execute([$cnBox]);
        }
        if ($savedPlate !== '') {
            $pdo->prepare("UPDATE trucks SET status = 'at_gate', weight_gross = COALESCE(NULLIF(weight_tare,0), 8000), destination = ?, container_number = NULL WHERE license_plate = ? AND status <> 'gate_out'")
                ->execute(["Menunggu Trigger Gate-Out (Selesai Bongkar LCL)", $savedPlate]);
        }
        $extraDesc .= " Muatan LCL kini berstatus Siap Diambil di gudang & truk pengantar siap Trigger Gate-Out.";
    } else {
        // Selesai AMBIL LCL (Outbound): tandai kargo LCL sudah diambil (DISPATCHED) & arahkan truk pengambil ke Trigger Gate-Out!
        $dispCnt = 0;
        if ($cnBox !== '') {
            $uPal = $pdo->prepare("UPDATE cfs_pallets SET status = 'DISPATCHED', rack_location = 'OUTBOUND' WHERE (pallet_sscc = ? OR container_origin = ?) AND status <> 'DISPATCHED'");
            $uPal->execute([$cnBox, $cnBox]);
            $dispCnt = $uPal->rowCount();
        }
        if ($dispCnt === 0) {
            $oldPalId = $pdo->query("SELECT id FROM cfs_pallets WHERE status <> 'DISPATCHED' ORDER BY id ASC LIMIT 1")->fetchColumn();
            if ($oldPalId) {
                $pdo->prepare("UPDATE cfs_pallets SET status = 'DISPATCHED', rack_location = 'OUTBOUND' WHERE id = ?")->execute([$oldPalId]);
            }
        }
        $wtLoad = max(500.0, (float)($row['total_weight_kg'] ?: 4500.0));
        if ($savedPlate !== '') {
            $pdo->prepare("UPDATE trucks SET status = 'at_gate', job_type = 'pick_up', mission_type = 'lcl_pickup', target_block = 'CFS', weight_gross = COALESCE(NULLIF(weight_tare,0), 8000) + ?, destination = ? WHERE license_plate = ? AND status <> 'gate_out'")
                ->execute([$wtLoad, "Menunggu Trigger Gate-Out (Bawa Kargo LCL {$cnBox})", $savedPlate]);
        } elseif ($cnBox !== '') {
            $pdo->prepare("UPDATE trucks SET status = 'at_gate', job_type = 'pick_up', mission_type = 'lcl_pickup', target_block = 'CFS', weight_gross = COALESCE(NULLIF(weight_tare,0), 8000) + ?, destination = ? WHERE container_number = ? AND status <> 'gate_out'")
                ->execute([$wtLoad, "Menunggu Trigger Gate-Out (Bawa Kargo LCL {$cnBox})", $cnBox]);
        }
        $extraDesc .= " Kargo LCL resmi diambil (Outbound) & truk pengambil siap Trigger Gate-Out.";
    }

    $pdo->prepare("UPDATE equipment SET status = 'idle', current_container = NULL, last_block = 'CFS', last_updated = NOW() WHERE equipment_id = ?")
        ->execute([$cfsEqId]);
    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, created_at)
        VALUES ('CFS_JOB_DONE', ?, ?, ?, ?, ?, NOW())")
        ->execute([
            $cnBox ?: '-',
            $cfsEqId,
            ($jType === 'STRIPPING' ? 'EMPTY' : 'CFS'),
            $cfsOpNm,
            "Selesai " . ($jType === 'STRIPPING' ? 'BONGKAR LCL' : 'AMBIL LCL') . " {$row['job_number']} di Rampa {$row['dock_ramp']}.{$extraDesc}",
        ]);

    return [
        'job_id'           => (int)$row['id'],
        'job_number'       => (string)$row['job_number'],
        'job_type'         => $jType,
        'dock_ramp'        => (string)$row['dock_ramp'],
        'container_number' => $cnBox,
        'extra_desc'       => $extraDesc,
    ];
}

// =============================================================================
// MILESTONE TRUK TERPADU: CLAIM GATE-IN, TRANSISI YARD -> GATE-OUT, & DETEKSI
// =============================================================================

/**
 * Klaim baris trucks berstatus 'scheduled'/'queuing' (atau truk aktif di terminal)
 * saat Gate-In tanpa menimpa riwayat 'gate_out' dan tanpa meninggalkan baris hantu 'scheduled'.
 */
function cidp_claim_or_upsert_gate_in_truck(PDO $pdo, array $opts): int {
    $plate   = strtoupper(trim((string)($opts['license_plate'] ?? '')));
    $cn      = strtoupper(trim((string)($opts['container_number'] ?? '')));
    $jobType = (($opts['job_type'] ?? 'drop_off') === 'pick_up') ? 'pick_up' : 'drop_off';
    $mission = trim((string)($opts['mission_type'] ?? ($jobType === 'pick_up' ? 'pick_import' : 'drop_import')));
    $blk     = strtoupper(trim((string)($opts['target_block'] ?? 'A'))) ?: 'A';
    $lane    = strtoupper(trim((string)($opts['gate_lane'] ?? 'IN-01'))) ?: 'IN-01';
    $dest    = trim((string)($opts['destination'] ?? ("Menuju Blok {$blk}")));
    $status  = trim((string)($opts['status'] ?? 'in_yard')) ?: 'in_yard';
    $drvIn   = trim((string)($opts['driver_name'] ?? ''));
    $cmpIn   = trim((string)($opts['company'] ?? ''));
    $tare    = max(0.0, (float)($opts['weight_tare'] ?? 12000));
    $gross   = max(0.0, (float)($opts['weight_gross'] ?? $tare));
    $overMeta = !empty($opts['overwrite_meta']);

    if ($plate === '') {
        return 0;
    }

    $stPend = $pdo->prepare("SELECT * FROM trucks
        WHERE status IN ('scheduled', 'queuing')
          AND (UPPER(license_plate) = ? OR (? <> '' AND UPPER(container_number) = ?))
        ORDER BY (UPPER(license_plate) = ?) DESC, id DESC
        LIMIT 1");
    $stPend->execute([$plate, $cn, $cn, $plate]);
    $ex = $stPend->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$ex) {
        $stAct = $pdo->prepare("SELECT * FROM trucks WHERE status <> 'gate_out' AND UPPER(license_plate) = ? ORDER BY id DESC LIMIT 1");
        $stAct->execute([$plate]);
        $ex = $stAct->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($ex) {
        $useDrv = ($overMeta && $drvIn !== '') ? $drvIn : (trim((string)($ex['driver_name'] ?? '')) ?: ($drvIn ?: 'Pengemudi Terdaftar'));
        $useCmp = ($overMeta && $cmpIn !== '') ? $cmpIn : (trim((string)($ex['company'] ?? '')) ?: ($cmpIn ?: 'Ekspedisi Mitra'));
        $useCn  = $cn !== '' ? $cn : ($ex['container_number'] ?: null);
        $pdo->prepare("UPDATE trucks
            SET license_plate = ?, driver_name = ?, company = ?, status = ?, job_type = ?, mission_type = ?,
                gate_lane = ?, gate_in_time = NOW(), gate_out_time = NULL, gate_out_lane = NULL,
                gate_out_approved = 0, gate_out_approved_by = NULL, gate_out_approved_at = NULL,
                container_number = ?, target_block = ?, destination = ?, weight_gross = ?, weight_tare = ?
            WHERE id = ?")
            ->execute([$plate, $useDrv, $useCmp, $status, $jobType, $mission, $lane, $useCn, $blk, $dest, $gross, $tare, (int)$ex['id']]);
        $trkId = (int)$ex['id'];
    } else {
        $useDrv = $drvIn !== '' ? $drvIn : 'Pengemudi Terdaftar';
        $useCmp = $cmpIn !== '' ? $cmpIn : 'Ekspedisi Mitra';
        $pdo->prepare("INSERT INTO trucks
            (license_plate, driver_name, company, job_type, mission_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status, gate_in_time, gate_out_approved, gate_out_approved_by, gate_out_approved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 0, NULL, NULL)")
            ->execute([$plate, $useDrv, $useCmp, $jobType, $mission, $cn !== '' ? $cn : null, $blk, $dest, $gross, $tare, $lane, $status]);
        $trkId = (int)$pdo->lastInsertId();
    }

    // Bersihkan duplikat antrean 'scheduled'/'queuing' untuk kontainer yang sama jika plat sempat diubah operator saat Gate-In.
    if ($trkId > 0 && $cn !== '') {
        try {
            $pdo->prepare("DELETE FROM trucks WHERE status IN ('scheduled', 'queuing') AND id <> ? AND UPPER(container_number) = ?")
                ->execute([$trkId, $cn]);
        } catch (Throwable $e) {}
    }
    return $trkId;
}

/**
 * Majukan milestone truk dari Yard/Alat (Tahap 3) ke Siap Scan Gate-Out (Tahap 4 / status 'at_gate')
 * secara seragam setelah Lift-Off, Lift-On, VMT dispatch, maupun Reefer Plug-In selesai.
 */
function cidp_advance_truck_after_yard_op(PDO $pdo, string $ctr, string $mode = 'drop_off', array $opts = []): void {
    $cn = strtoupper(trim($ctr));
    if ($cn === '') {
        return;
    }
    $outLane = strtoupper(trim((string)($opts['gate_out_lane'] ?? '')));
    if ($mode === 'pick_up') {
        $boxWt = isset($opts['box_weight_kg']) ? (float)$opts['box_weight_kg'] : 0.0;
        if ($boxWt <= 0) {
            $stW = $pdo->prepare("SELECT gross_weight_kg FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
            $stW->execute([$cn]);
            $boxWt = (float)($stW->fetchColumn() ?: 22000.0);
        }
        $dest = trim((string)($opts['destination'] ?? "Menunggu Trigger Gate-Out (Bawa Kontainer {$cn})"));
        $sql = $outLane !== ''
            ? "UPDATE trucks SET status = 'at_gate', gate_out_lane = COALESCE(NULLIF(gate_out_lane,''), ?), weight_gross = COALESCE(NULLIF(weight_tare,0), 12000) + ?, destination = ? WHERE UPPER(container_number) = ? AND job_type = 'pick_up' AND status <> 'gate_out'"
            : "UPDATE trucks SET status = 'at_gate', weight_gross = COALESCE(NULLIF(weight_tare,0), 12000) + ?, destination = ? WHERE UPPER(container_number) = ? AND job_type = 'pick_up' AND status <> 'gate_out'";
        $params = $outLane !== '' ? [$outLane, $boxWt, $dest, $cn] : [$boxWt, $dest, $cn];
        $pdo->prepare($sql)->execute($params);
        return;
    }

    $dest = trim((string)($opts['destination'] ?? "Menunggu Trigger Gate-Out (Selesai Antar {$cn})"));
    $sql = $outLane !== ''
        ? "UPDATE trucks SET status = 'at_gate', gate_out_lane = COALESCE(NULLIF(gate_out_lane,''), ?), weight_gross = COALESCE(NULLIF(weight_tare,0), 12000), destination = ?, container_number = NULL WHERE UPPER(container_number) = ? AND COALESCE(job_type, 'drop_off') = 'drop_off' AND status <> 'gate_out'"
        : "UPDATE trucks SET status = 'at_gate', weight_gross = COALESCE(NULLIF(weight_tare,0), 12000), destination = ?, container_number = NULL WHERE UPPER(container_number) = ? AND COALESCE(job_type, 'drop_off') = 'drop_off' AND status <> 'gate_out'";
    $params = $outLane !== '' ? [$outLane, $dest, $cn] : [$dest, $cn];
    $pdo->prepare($sql)->execute($params);
}

/**
 * Ambil nomor kontainer referensi truk termasuk saat Drop-Off sudah kosong (container_number = NULL).
 */
function cidp_extract_truck_ref_container(array $truckRow, ?array $pgRow = null): string {
    $cn = strtoupper(trim((string)($truckRow['container_number'] ?? '')));
    if ($cn !== '' && $cn !== '-' && $cn !== 'CHASSIS SIAP MUAT') {
        return $cn;
    }
    if ($pgRow && !empty($pgRow['container_number'])) {
        $pgCn = strtoupper(trim((string)$pgRow['container_number']));
        if ($pgCn !== '') {
            return $pgCn;
        }
    }
    $dest = strtoupper((string)($truckRow['destination'] ?? ''));
    if (preg_match('/\b([A-Z]{4}\d{7})\b/', $dest, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Query kanonik daftar truk berstatus 'at_gate' yang benar-benar siap di Gate-Out (Tahap 4/5):
 * mencakup Drop-Off chassis kosong, LCL Pickup selesai rampa CFS, dan Pick-Up selesai Lift-On.
 */
function cidp_fetch_ready_gate_out_trucks(PDO $pdo, int $limit = 200): array {
    $lim = max(1, min(500, $limit));
    $sql = "SELECT t.*
        FROM trucks t
        WHERE t.status = 'at_gate'
          AND (
            (COALESCE(t.job_type, 'drop_off') = 'drop_off'
             AND (t.container_number IS NULL OR t.container_number = '')
             AND NOT EXISTS (
                 SELECT 1 FROM work_orders w
                 WHERE w.wo_type = 'UNLOAD_TRUCK_TO_YARD'
                   AND w.status IN ('QUEUED', 'IN_PROGRESS')
                   AND w.notes LIKE CONCAT('%', t.license_plate, '%')
             )
             AND NOT EXISTS (
                 SELECT 1 FROM cfs_jobs cj
                 WHERE cj.status IN ('IN_PROGRESS', 'PENDING')
                   AND cj.tally_notes LIKE CONCAT('%', t.license_plate, '%')
             ))
            OR
            (t.mission_type = 'lcl_pickup'
             AND t.target_block = 'CFS'
             AND NOT EXISTS (
                 SELECT 1 FROM cfs_jobs cj
                 WHERE cj.status IN ('IN_PROGRESS', 'PENDING')
                   AND cj.tally_notes LIKE CONCAT('%', t.license_plate, '%')
             ))
            OR
            (t.job_type = 'pick_up'
             AND COALESCE(t.mission_type, '') <> 'lcl_pickup'
             AND t.container_number IS NOT NULL AND t.container_number <> ''
             AND (
                 EXISTS (SELECT 1 FROM work_orders w WHERE UPPER(w.container_number) = UPPER(t.container_number) AND w.wo_type = 'LOAD_YARD_TO_TRUCK' AND w.status = 'COMPLETED')
                 OR EXISTS (SELECT 1 FROM yard_events y WHERE UPPER(y.container_number) = UPPER(t.container_number) AND y.event_type IN ('LIFT_ON_OUTBOUND', 'PICKING_OUTBOUND'))
             ))
          )
        ORDER BY t.id DESC
        LIMIT {$lim}";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Ambil alert alarm Reefer aktif terbaru per kontainer (mengecualikan yang sudah UNPLUGGED/gate_out).
 */
function cidp_get_latest_active_reefer_alerts(PDO $pdo, int $limit = 12): array {
    $lim = max(1, min(200, $limit));
    try {
        $sql = "SELECT rt.id, rt.container_number, rt.socket_id, rt.supply_temp_c, rt.set_temp_c, rt.status, rt.created_at
            FROM reefer_telemetry rt
            INNER JOIN (
                SELECT container_number, MAX(id) AS mid
                FROM reefer_telemetry
                GROUP BY container_number
            ) m ON rt.id = m.mid
            LEFT JOIN containers c ON UPPER(c.container_number) = UPPER(rt.container_number)
            WHERE UPPER(COALESCE(rt.status, '')) NOT IN ('', 'UNPLUGGED', 'PENDING_PLUG')
              AND (c.id IS NULL OR LOWER(COALESCE(c.status, '')) NOT IN ('gate_out', 'departed', 'expected'))
              AND (UPPER(COALESCE(rt.status, '')) = 'ALARM' OR rt.supply_temp_c > -15)
            ORDER BY (UPPER(COALESCE(rt.status, '')) = 'ALARM') DESC, rt.id DESC
            LIMIT {$lim}";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Hitung rata-rata suhu suplai Reefer dari telemetri terbaru unit yang sedang aktif tercolok 380V.
 */
function cidp_get_active_reefer_avg_temp(PDO $pdo): ?float {
    try {
        $val = $pdo->query("SELECT AVG(rt.supply_temp_c)
            FROM reefer_telemetry rt
            INNER JOIN (SELECT container_number, MAX(id) AS mid FROM reefer_telemetry GROUP BY container_number) m ON rt.id = m.mid
            LEFT JOIN containers c ON UPPER(c.container_number) = UPPER(rt.container_number)
            WHERE UPPER(COALESCE(rt.status, '')) NOT IN ('', 'UNPLUGGED', 'PENDING_PLUG')
              AND (c.id IS NULL OR LOWER(COALESCE(c.status, '')) NOT IN ('gate_out', 'departed', 'expected'))")->fetchColumn();
        if ($val !== false && $val !== null) {
            return round((float)$val, 1);
        }
    } catch (Throwable $e) {}
    return null;
}

/**
 * Hitung Turnaround Time (TAT) truk eksternal riil dalam menit dari tabel trucks.
 */
function cidp_compute_live_truck_tat(PDO $pdo, float $fallback = 0.0): float {
    try {
        $done = $pdo->query("SELECT AVG(GREATEST(1, TIMESTAMPDIFF(MINUTE, gate_in_time, gate_out_time)))
            FROM trucks
            WHERE gate_in_time IS NOT NULL AND gate_out_time IS NOT NULL
              AND TIMESTAMPDIFF(MINUTE, gate_in_time, gate_out_time) BETWEEN 0 AND 1440")->fetchColumn();
        if ($done !== false && $done !== null && (float)$done > 0) {
            return round((float)$done, 1);
        }
        $run = $pdo->query("SELECT AVG(GREATEST(1, TIMESTAMPDIFF(MINUTE, gate_in_time, NOW())))
            FROM trucks
            WHERE gate_in_time IS NOT NULL
              AND status IN ('in_yard','loading','at_gate','queuing')
              AND TIMESTAMPDIFF(MINUTE, gate_in_time, NOW()) BETWEEN 0 AND 1440")->fetchColumn();
        if ($run !== false && $run !== null && (float)$run > 0) {
            return round((float)$run, 1);
        }
    } catch (Throwable $e) {}
    return $fallback;
}

/**
 * Ringkasan Alur 5-Tahap & Mitigasi Live untuk Beranda dan endpoint telemetry polling.
 */
function cidp_compute_flow_summary(?PDO $pdo = null): array {
    $out = [
        'preadvice_total' => 0,
        'dlq_issue'       => 0,
        'gate_queue'      => 0,
        'gate_anom'       => 0,
        'storage_total'   => 0,
        'reefer_alert'    => 0,
        'customs_hold'    => 0,
        'billing_unpaid'  => 0,
        'gate_out_done'   => 0,
        'ready_out_count' => 0,
    ];
    if (!$pdo instanceof PDO) {
        return $out;
    }
    try {
        $yardCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard'")->fetchColumn();
        $palCnt  = (int)$pdo->query("SELECT COUNT(*) FROM cfs_pallets WHERE status != 'DISPATCHED'")->fetchColumn();
        $out['preadvice_total'] = (int)$pdo->query("SELECT COUNT(*) FROM preadvice")->fetchColumn();
        $out['dlq_issue']       = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status IN ('QUARANTINED','BUFFERED')")->fetchColumn();
        $out['gate_queue']      = (int)$pdo->query("SELECT COUNT(*) FROM trucks WHERE status IN ('queuing','at_gate')")->fetchColumn();
        $out['gate_anom']       = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'HOLD_ANOMALY' OR (anomaly_code IS NOT NULL AND anomaly_code <> '' AND status = 'SCHEDULED' AND COALESCE(resolution_status,'') NOT IN ('OVERRIDDEN_APPROVED','REJECTED'))")->fetchColumn();
        $out['storage_total']   = $yardCnt + $palCnt;
        $out['reefer_alert']    = count(cidp_get_latest_active_reefer_alerts($pdo, 100));
        $out['customs_hold']    = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status IN ('in_yard','in_transit','on_rail') AND customs_status <> 'SPPB_CLEARED'")->fetchColumn();
        $out['billing_unpaid']  = (int)$pdo->query("SELECT COUNT(*) FROM billing_invoices WHERE payment_status <> 'PAID'")->fetchColumn();
        $out['gate_out_done']   = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'gate_out'")->fetchColumn();
        $out['ready_out_count'] = count(cidp_fetch_ready_gate_out_trucks($pdo, 200));
    } catch (Throwable $e) {}
    return $out;
}

// =============================================================================
// OTOMASI STEKER REEFER 380V (HW-23 LORAWAN SMART PLUG) - END TO END & PARALEL
// =============================================================================
function cidp_reefer_find_free_socket(PDO $pdo, ?string $preferredSocket = null): string {
    $occupied = [];
    try {
        $rows = $pdo->query("SELECT rt.socket_id, rt.status
            FROM reefer_telemetry rt
            INNER JOIN (SELECT container_number, MAX(id) AS mid FROM reefer_telemetry GROUP BY container_number) l
                ON l.mid = rt.id
            WHERE UPPER(COALESCE(rt.status, '')) NOT IN ('', 'UNPLUGGED', 'PENDING_PLUG')")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $sk = strtoupper(trim((string)($r['socket_id'] ?? '')));
            if ($sk !== '') $occupied[$sk] = true;
        }
    } catch (Throwable $e) {}

    $pref = strtoupper(trim((string)$preferredSocket));
    if (preg_match('/^R\d{2}-S\d{2}$/', $pref) && !isset($occupied[$pref])) {
        return $pref;
    }
    for ($rk = 1; $rk <= 10; $rk++) {
        for ($sk = 1; $sk <= 30; $sk++) {
            $code = sprintf('R%02d-S%02d', $rk, $sk);
            if (!isset($occupied[$code])) {
                return $code;
            }
        }
    }
    return 'R01-S01';
}

function cidp_reefer_auto_plugin(PDO $pdo, string $ctrNo, array $opts = []): array {
    $cn = strtoupper(trim($ctrNo));
    if ($cn === '') return ['ok' => false];

    $rfRule = cidp_resolve_block_operator($pdo, 'REEFER');
    $eqRf   = $rfRule['equipment_id'] ?: 'RS-03';
    $opRf   = $rfRule['operator_name'] ?: 'Rudi Hermawan';

    // Cek apakah sudah tercolok (bukan UNPLUGGED) dan bukan force re-plug
    if (empty($opts['force'])) {
        $stCur = $pdo->prepare("SELECT socket_id, set_temp_c, supply_temp_c, status FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $stCur->execute([$cn]);
        $last = $stCur->fetch(PDO::FETCH_ASSOC);
        if ($last && !in_array(strtoupper((string)$last['status']), ['', 'UNPLUGGED', 'PENDING_PLUG'], true)) {
            return [
                'ok'           => true,
                'already'      => true,
                'socket_id'    => (string)$last['socket_id'],
                'set_temp_c'   => (float)$last['set_temp_c'],
                'equipment_id' => $eqRf,
                'operator_name'=> $opRf,
            ];
        }
    }

    $socketId = cidp_reefer_find_free_socket($pdo, $opts['socket_id'] ?? null);
    $setTemp  = isset($opts['setpoint_temp']) ? (float)$opts['setpoint_temp'] : -18.0;
    $supTemp  = isset($opts['supply_temp_c']) ? (float)$opts['supply_temp_c'] : round($setTemp - 0.2, 1);
    $retTemp  = isset($opts['return_temp_c']) ? (float)$opts['return_temp_c'] : round($supTemp + 0.8, 1);
    $humPct   = isset($opts['humidity_pct']) ? (float)$opts['humidity_pct'] : 88.0;

    $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, return_temp_c, humidity_pct, power_kw, kwh_consumed, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 6.10, 0.00, 'NORMAL', NOW())")
        ->execute([$cn, $socketId, $setTemp, $supTemp, $retTemp, $humPct]);

    $invPlug = function_exists('accrue_billing')
        ? accrue_billing($pdo, $cn, "Reefer Plug-In & Monitoring ({$socketId})", 'reefer_power_amount', 350000)
        : '-';
    $srcTxt = trim((string)($opts['source'] ?? 'Auto Lift-Off RS-03 & HW-23 Smart Plug'));
    $pdo->prepare("INSERT INTO yard_events (event_type, equipment_id, container_number, to_block, operator_name, billable_amount, notes, created_at)
        VALUES ('REEFER_PLUG_IN', ?, ?, 'REEFER', ?, 350000, ?, NOW())")
        ->execute([$eqRf, $cn, $opRf, "{$srcTxt}: Soket 380V {$socketId} otomatis aktif ({$setTemp}°C) & LoRaWAN HW-23 mulai memantau. Invoice: {$invPlug}."]);

    if (function_exists('cidp_recompute_container_holds')) {
        cidp_recompute_container_holds($pdo, $cn);
    }

    return [
        'ok'             => true,
        'already'        => false,
        'socket_id'      => $socketId,
        'set_temp_c'     => $setTemp,
        'equipment_id'   => $eqRf,
        'operator_name'  => $opRf,
        'invoice_number' => $invPlug,
    ];
}

if (!function_exists('cidp_build_integration_bundle')) {
    function cidp_build_integration_bundle(PDO $pdo, string $stFilter = 'ALL', string $dlqFilter = 'ACTIVE'): array {
        $stNorm = strtoupper(trim($stFilter));
        $dlqNorm = strtoupper(trim($dlqFilter));

        if ($stNorm === 'ALL' || $stNorm === '') {
            $paRows = $pdo->query("SELECT * FROM preadvice ORDER BY (status='HOLD_ANOMALY') DESC, (anomaly_code IS NOT NULL AND anomaly_code <> '' AND resolution_status='NONE') DESC, (job_type='pick_up' AND status='SCHEDULED') DESC, (status='SCHEDULED') DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($stNorm === 'PICKUP_FIFO') {
            $paRows = $pdo->query("SELECT * FROM preadvice WHERE job_type = 'pick_up' AND COALESCE(cargo_type, '') <> 'lcl' AND status IN ('SCHEDULED','ARRIVED') ORDER BY (status='SCHEDULED') DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($stNorm === 'REEFER') {
            $paRows = $pdo->query("SELECT * FROM preadvice WHERE LOWER(COALESCE(cargo_type, '')) = 'reefer' ORDER BY (job_type='pick_up' AND status='SCHEDULED') DESC, (status='SCHEDULED') DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($stNorm === 'ANOMALY') {
            $paRows = $pdo->query("SELECT * FROM preadvice WHERE anomaly_code IS NOT NULL AND anomaly_code <> '' ORDER BY (status='HOLD_ANOMALY') DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($stNorm === 'SCHEDULED') {
            $paRows = $pdo->query("SELECT * FROM preadvice WHERE status IN ('SCHEDULED','HOLD_ANOMALY') ORDER BY (status='HOLD_ANOMALY') DESC, (job_type='pick_up') DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE status = ? ORDER BY id ASC");
            $stPa->execute([$stNorm]);
            $paRows = $stPa->fetchAll(PDO::FETCH_ASSOC);
        }
        $apptsByCtr = [];
        try {
            $apSt = $pdo->query("SELECT appointment_code, container_number, truck_plate, slot_start, slot_end, gate_lane, status FROM truck_appointments WHERE status IN ('BOOKED','CHECKED_IN') ORDER BY id DESC LIMIT 300");
            foreach ($apSt->fetchAll(PDO::FETCH_ASSOC) as $apR) {
                $ck = strtoupper(trim((string)($apR['container_number'] ?? '')));
                if ($ck !== '' && !isset($apptsByCtr[$ck])) {
                    $apptsByCtr[$ck] = $apR;
                }
            }
        } catch (Throwable $e) {}

        $metaCache = [];
        foreach ($paRows as &$rw) {
            $ck = strtoupper(trim((string)($rw['container_number'] ?? '')));
            $apInfo = ($ck !== '' && isset($apptsByCtr[$ck])) ? $apptsByCtr[$ck] : null;
            $rw['appointment_code'] = $apInfo['appointment_code'] ?? null;
            $rw['appt_status']      = $apInfo['status'] ?? null;
            $rw['appt_gate_lane']   = $apInfo['gate_lane'] ?? null;
            $rw['appt_slot_start']  = $apInfo['slot_start'] ?? null;
            $rw['appt_slot_end']    = $apInfo['slot_end'] ?? null;

            $ac = (string)($rw['anomaly_code'] ?? '');
            if ($ac !== '') {
                if (!isset($metaCache[$ac])) {
                    $metaCache[$ac] = cidp_get_anomaly_meta($ac);
                }
                $rw['sop_reject']  = $metaCache[$ac]['sop_reject'] ?? null;
                $rw['sop_resolve'] = $metaCache[$ac]['sop_resolve'] ?? null;
            } else {
                $rw['sop_reject']  = null;
                $rw['sop_resolve'] = null;
            }
        }
        unset($rw);

        $dlqWhere = $dlqNorm === 'ALL' ? '1=1' : "status IN ('QUARANTINED','BUFFERED','RESOLVED','DISCARDED')";
        $dlqRows = $pdo->query("SELECT id, event_id, event_type, source_device, reason, retry_count, status, anomaly_code, pre_gate_code, container_number, truck_plate, resolution_action, resolution_notes, ba_number, created_at, resolved_at FROM integration_dlq WHERE {$dlqWhere} ORDER BY (status IN ('QUARANTINED','BUFFERED')) DESC, id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dlqRows as &$dr) {
            $ac = (string)($dr['anomaly_code'] ?? '');
            if ($ac !== '' && !isset($metaCache[$ac])) {
                $metaCache[$ac] = cidp_get_anomaly_meta($ac);
            }
            $meta = ($ac !== '') ? ($metaCache[$ac] ?? null) : null;
            $dr['anomaly_title'] = $meta['anomaly_title'] ?? null;
            $dr['human_reason']  = cidp_humanize_integration_error((string)($dr['reason'] ?? ''));
            $dr['sop_reject']    = $meta['sop_reject'] ?? 'Tolak Transaksi & Terbitkan Berita Acara Penolakan Gate (Turn-Back Slip).';
            $dr['sop_resolve']   = $meta['sop_resolve'] ?? 'Verifikasi Koreksi Dokumen / Otorisasi Supervisor & Proses Ulang Transaksi.';
        }
        unset($dr);

        $bcpState   = cidp_get_bcp_state($pdo);
        $netMode    = function_exists('cidp_get_network_sim_mode') ? cidp_get_network_sim_mode($pdo) : 'ONLINE';
        $dlqOpenCnt = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status='QUARANTINED'")->fetchColumn();
        return [
            'success' => true,
            'stats' => [
                'outside_scheduled'  => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status IN ('SCHEDULED','HOLD_ANOMALY')")->fetchColumn(),
                'arrived'            => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status='ARRIVED'")->fetchColumn(),
                'containers_in_yard' => (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status='in_yard'")->fetchColumn(),
                'pickup_fifo_count'  => (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE job_type='pick_up' AND COALESCE(cargo_type,'') <> 'lcl' AND status='SCHEDULED' AND COALESCE(gate_scan_locked,0) = 0")->fetchColumn(),
                'events_logged'      => (int)$pdo->query("SELECT COUNT(*) FROM yard_events")->fetchColumn(),
                'dlq_open'           => $dlqOpenCnt,
                'dlq_buffered'       => (int)($bcpState['buffered_count'] ?? 0),
                'net_sim_mode'       => $netMode,
                'bcp'                => $bcpState
            ],
            'preadvice'    => $paRows,
            'dlq'          => $dlqRows,
            'dlq_open'     => $dlqOpenCnt,
            'dlq_buffered' => (int)($bcpState['buffered_count'] ?? 0),
            'net_sim_mode' => $netMode,
            'bcp'          => $bcpState,
        ];
    }
}