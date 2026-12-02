<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Unified 5-Flow Intermodal & Empty Container Management Engine
 * File: api/dryport_flow_engine.php
 *
 * Mengimplementasikan secara utuh:
 * - 3 Prinsip Desain: Kontainer sebagai objek utama, Event-driven bertimestamp, Hard Business Rules
 * - 5 Alur Operasional:
 *   3.1 Inbound (Impor Isi)     : Pre-advice -> Tiba (Kereta/Truk) -> Yard -> Customs (PIB/SPPB) -> D/O Release -> Appointment -> Gate-Out -> Empty Return
 *   3.2 Outbound (Ekspor Isi)   : Booking & Release Order -> Empty Pickup -> Stuffing/Seal -> Gate-In Ekspor (Booking+VGM+Seal) -> PEB/NPE -> Konsolidasi Closing Time -> Loading Kereta/Truk -> Port Gate-In
 *   3.3 Empty Return (Eks-Impor): Return Instruction -> Validasi Lokasi Return di Gate -> Inspeksi EIR & Foto -> Clean/Cleaning/Repair -> Stacking Empty (per Line/Size/Type) -> Stop Detention -> Auto-Match Street Turn
 *   3.4 Empty Release (Ekspor)  : Release Order -> Alokasi FIFO/Best Grade (Reserved) -> Appointment Pickup & EIR -> Empty Gate-Out (Start Detention Shipper)
 *   3.5 Street Turn & Reposisi  : Street Turn (Approval Shipping Line + Lolos EIR + Tipe Cocok) & Reposisi Surplus (>Max) / Defisit (<Min)
 * - 15 Entitas Data Utama, State Machine Isi & Kosong, Penanganan Exception, serta Kalkulasi Otomatis Billing & KPI
 */

if (!defined('CIDP_DRYPORT_FLOW_ENGINE_LOADED')) {
    define('CIDP_DRYPORT_FLOW_ENGINE_LOADED', true);
}
require_once __DIR__ . '/odoo_sync_helper.php';

/**
 * Daftar Shipping Line utama beserta partisi Bay di Blok EMPTY
 */
function cidp_shipping_lines_catalog(): array {
    return [
        'Maersk Line'           => ['prefix' => 'MAEU', 'empty_bays' => [1, 2],  'min_20' => 2, 'max_20' => 8, 'min_40' => 2, 'max_40' => 8],
        'MSC Mediterranean'     => ['prefix' => 'MSCU', 'empty_bays' => [3, 4],  'min_20' => 2, 'max_20' => 8, 'min_40' => 2, 'max_40' => 8],
        'CMA CGM'               => ['prefix' => 'CMAU', 'empty_bays' => [5, 6],  'min_20' => 1, 'max_20' => 6, 'min_40' => 2, 'max_40' => 7],
        'Ocean Network Express' => ['prefix' => 'ONEU', 'empty_bays' => [7, 8],  'min_20' => 1, 'max_20' => 6, 'min_40' => 1, 'max_40' => 6],
        'Hapag-Lloyd'           => ['prefix' => 'HLCU', 'empty_bays' => [9, 10], 'min_20' => 1, 'max_20' => 6, 'min_40' => 1, 'max_40' => 6],
        'Samudera Indonesia'    => ['prefix' => 'TGHU', 'empty_bays' => [11, 12],'min_20' => 1, 'max_20' => 5, 'min_40' => 1, 'max_40' => 5],
    ];
}

/**
 * Helper idempoten menambah kolom pada tabel MySQL bila belum ada
 */
function cidp_add_columns_if_missing(PDO $pdo, string $table, array $columns): void {
    try {
        $existing = [];
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        if ($stmt) {
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $existing[strtolower($r['Field'])] = true;
            }
        }
        foreach ($columns as $col => $def) {
            if (!isset($existing[strtolower($col)])) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
            }
        }
    } catch (Throwable $e) {
        // Abaikan bila tabel belum tersedia saat inisialisasi awal
    }
}

/**
 * Pastikan seluruh 15 entitas data utama tersedia & kolom state machine lengkap (Idempoten)
 */
function cidp_ensure_full_schema(PDO $pdo): void {
    cidp_ensure_dryport_intermodal_schema($pdo);
}

function cidp_ensure_dryport_intermodal_schema(PDO $pdo): void {
    // 1. Perluas tabel containers untuk State Machine Isi & Kosong + Dokumen + Detention
    try {
        $cSt = $pdo->query("SHOW COLUMNS FROM containers LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($cSt && strpos((string)$cSt['Type'], "'departed'") === false) {
            $pdo->exec("ALTER TABLE containers MODIFY status ENUM('expected','in_transit','in_yard','on_rail','departed','gate_out') NOT NULL DEFAULT 'expected'");
        }
    } catch (Throwable $e) {}

    cidp_add_columns_if_missing($pdo, 'containers', [
        'flow_direction'      => "ENUM('IMPORT_FULL','EXPORT_FULL','EMPTY_RETURN','EMPTY_RELEASE','STREET_TURN','REPOSITION') NOT NULL DEFAULT 'IMPORT_FULL'",
        'load_status'         => "ENUM('FULL','EMPTY') NOT NULL DEFAULT 'FULL'",
        'lifecycle_state'     => "VARCHAR(40) NOT NULL DEFAULT 'EXPECTED'",
        'shipping_line'       => "VARCHAR(80) NULL DEFAULT 'Maersk Line'",
        'booking_bl_number'   => "VARCHAR(50) NULL DEFAULT NULL",
        'consignee_shipper'   => "VARCHAR(120) NULL DEFAULT NULL",
        'vessel_voyage'       => "VARCHAR(100) NULL DEFAULT NULL",
        'vessel_closing_time' => "DATETIME NULL DEFAULT NULL",
        'do_number'           => "VARCHAR(50) NULL DEFAULT NULL",
        'do_status'           => "ENUM('NOT_REQUIRED','PENDING','RELEASED','EXPIRED') NOT NULL DEFAULT 'PENDING'",
        'do_valid_until'      => "DATE NULL DEFAULT NULL",
        'customs_doc_type'    => "ENUM('PIB','PEB','BC23','NONE') NOT NULL DEFAULT 'PIB'",
        'customs_doc_no'      => "VARCHAR(50) NULL DEFAULT NULL",
        'sppb_npe_no'         => "VARCHAR(50) NULL DEFAULT NULL",
        'customs_lane'        => "ENUM('GREEN','YELLOW','RED','NONE') NOT NULL DEFAULT 'GREEN'",
        'empty_grade'         => "ENUM('NONE','CLEAN_AVAILABLE','NEEDS_CLEANING','NEEDS_REPAIR','DAMAGED_HOLD') NOT NULL DEFAULT 'NONE'",
        'hold_flags'          => "VARCHAR(180) NULL DEFAULT NULL",
        'free_time_days'      => "INT NOT NULL DEFAULT 5",
        'detention_start_at'  => "DATETIME NULL DEFAULT NULL",
        'detention_stop_at'   => "DATETIME NULL DEFAULT NULL",
        'arrival_mode'        => "ENUM('TRUCK','RAIL') NOT NULL DEFAULT 'TRUCK'",
        'departure_mode'      => "ENUM('TRUCK','RAIL') NULL DEFAULT NULL",
        'port_gate_in_at'     => "DATETIME NULL DEFAULT NULL",
    ]);

    // Perluas cargo_type pada containers & preadvice agar mendukung Gudang CFS ('lcl') & DG secara penuh
    foreach (['containers', 'preadvice'] as $cargoTbl) {
        try {
            $cgCol = $pdo->query("SHOW COLUMNS FROM `{$cargoTbl}` LIKE 'cargo_type'")->fetch(PDO::FETCH_ASSOC);
            if ($cgCol && strpos((string)$cgCol['Type'], "'lcl'") === false) {
                $pdo->exec("ALTER TABLE `{$cargoTbl}` MODIFY cargo_type ENUM('dry','reefer','dg','lcl','empty') NOT NULL DEFAULT 'dry'");
            }
        } catch (Throwable $e) {}
    }

    // Perluas preadvice agar mendukung 4 jenis kedatangan (Impor Isi, Ekspor Isi, Empty Return, Empty Pickup)
    cidp_add_columns_if_missing($pdo, 'preadvice', [
        'flow_direction'    => "VARCHAR(30) NOT NULL DEFAULT 'IMPORT_FULL'",
        'load_status'       => "ENUM('FULL','EMPTY') NOT NULL DEFAULT 'FULL'",
        'shipping_line'     => "VARCHAR(80) NULL DEFAULT 'Maersk Line'",
        'booking_bl_number' => "VARCHAR(50) NULL DEFAULT NULL",
        'consignee_shipper' => "VARCHAR(120) NULL DEFAULT NULL",
        'vessel_voyage'     => "VARCHAR(100) NULL DEFAULT NULL",
        'closing_time'      => "DATETIME NULL DEFAULT NULL",
        'arrival_mode'      => "ENUM('TRUCK','RAIL') NOT NULL DEFAULT 'TRUCK'",
    ]);

    // Perluas billing_invoices untuk Smart Invoicing, Tax PPN 11%, Demurrage, Detention, Cleaning/Repair & Penanggung Biaya
    cidp_add_columns_if_missing($pdo, 'billing_invoices', [
        'service_type'           => "VARCHAR(120) NOT NULL DEFAULT 'Layanan Terminal CIDP'",
        'lolo_amount'            => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'storage_amount'         => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'cfs_amount'             => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'reefer_power_amount'    => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'reefer_amount'          => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'demurrage_amount'       => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'detention_amount'       => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'cleaning_repair_amount' => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'free_time_days'         => "INT NOT NULL DEFAULT 5",
        'chargeable_days'        => "INT NOT NULL DEFAULT 0",
        'subtotal'               => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'tax_ppn'                => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        'billable_party'         => "VARCHAR(120) NULL DEFAULT NULL",
        'invoice_category'       => "VARCHAR(40) NOT NULL DEFAULT 'TERMINAL_HANDLING'",
        'issued_at'              => "DATETIME NULL DEFAULT NULL",
    ]);

    // Perluas yard_events untuk Event Log komprehensif
    cidp_add_columns_if_missing($pdo, 'yard_events', [
        'flow_type'     => "VARCHAR(35) NULL DEFAULT NULL",
        'actor_role'    => "VARCHAR(50) NULL DEFAULT NULL",
        'metadata_json' => "TEXT NULL",
    ]);

    // 2. Entitas Booking & B/L (Impor B/L & Ekspor Booking + Closing Time Kapal)
    $pdo->exec("CREATE TABLE IF NOT EXISTS bookings_bl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        doc_number VARCHAR(50) NOT NULL UNIQUE,
        doc_type ENUM('IMPORT_BL','EXPORT_BOOKING') NOT NULL DEFAULT 'IMPORT_BL',
        shipping_line VARCHAR(80) NOT NULL,
        shipper_consignee VARCHAR(120) NOT NULL,
        vessel_name VARCHAR(80) NULL,
        voyage_no VARCHAR(30) NULL,
        pol_pod VARCHAR(80) NULL,
        size_type VARCHAR(30) NOT NULL DEFAULT '40FT HIGH CUBE',
        cargo_type ENUM('dry','reefer','dg','lcl') NOT NULL DEFAULT 'dry',
        qty_containers INT NOT NULL DEFAULT 1,
        closing_time DATETIME NULL,
        vgm_verified TINYINT(1) NOT NULL DEFAULT 1,
        peb_status ENUM('NONE','DRAFT','PEB_SUBMITTED','NPE_ISSUED') NOT NULL DEFAULT 'NONE',
        status ENUM('OPEN','ACTIVE','COMPLETED','ROLLED','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_type (doc_type), KEY idx_line (shipping_line)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 3. Entitas Dokumen Pabean (PIB Impor -> SPPB & PEB Ekspor -> NPE)
    $pdo->exec("CREATE TABLE IF NOT EXISTS customs_docs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        container_number VARCHAR(20) NOT NULL,
        doc_type ENUM('PIB','PEB','BC23') NOT NULL DEFAULT 'PIB',
        doc_number VARCHAR(50) NOT NULL,
        booking_bl_number VARCHAR(50) NULL,
        consignee_shipper VARCHAR(120) NULL,
        lane ENUM('GREEN','YELLOW','RED') NOT NULL DEFAULT 'GREEN',
        tax_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        tax_paid TINYINT(1) NOT NULL DEFAULT 0,
        inspection_required TINYINT(1) NOT NULL DEFAULT 0,
        inspection_notes VARCHAR(255) NULL,
        clearance_type ENUM('SPPB','NPE','NONE') NOT NULL DEFAULT 'NONE',
        clearance_number VARCHAR(50) NULL,
        status ENUM('SUBMITTED','INSPECTION_HOLD','TAX_PENDING','CLEARED','REJECTED') NOT NULL DEFAULT 'SUBMITTED',
        cleared_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_ctr_doc (container_number, doc_type),
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 4. Entitas Delivery Order (D/O Shipping Line untuk Impor)
    $pdo->exec("CREATE TABLE IF NOT EXISTS delivery_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        do_number VARCHAR(50) NOT NULL UNIQUE,
        bl_number VARCHAR(50) NOT NULL,
        container_number VARCHAR(20) NOT NULL,
        shipping_line VARCHAR(80) NOT NULL,
        consignee VARCHAR(120) NOT NULL,
        valid_until DATE NOT NULL,
        demurrage_settled TINYINT(1) NOT NULL DEFAULT 1,
        status ENUM('PENDING','RELEASED','EXPIRED','REVOKED') NOT NULL DEFAULT 'PENDING',
        released_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ctr (container_number), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 5. Entitas Appointment Truk (Slot Waktu Kedatangan & Penjemputan agar Gate Tidak Menumpuk)
    $pdo->exec("CREATE TABLE IF NOT EXISTS truck_appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        appointment_code VARCHAR(30) NOT NULL UNIQUE,
        truck_plate VARCHAR(20) NOT NULL,
        driver_name VARCHAR(100) NOT NULL,
        trucking_company VARCHAR(120) NOT NULL,
        appointment_type ENUM('IMPORT_PICKUP','EXPORT_DROP','EMPTY_RETURN','EMPTY_PICKUP') NOT NULL,
        container_number VARCHAR(20) NULL,
        booking_or_ro_number VARCHAR(50) NULL,
        slot_start DATETIME NOT NULL,
        slot_end DATETIME NOT NULL,
        gate_lane VARCHAR(15) NULL,
        status ENUM('BOOKED','CHECKED_IN','COMPLETED','NO_SHOW','CANCELLED') NOT NULL DEFAULT 'BOOKED',
        checked_in_at DATETIME NULL,
        completed_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ctr (container_number), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 6. Entitas Gate Transaction / EIR Digital (Equipment Interchange Receipt + Foto/Kerusakan + Penanggung Biaya)
    $pdo->exec("CREATE TABLE IF NOT EXISTS gate_eir (
        id INT AUTO_INCREMENT PRIMARY KEY,
        eir_number VARCHAR(35) NOT NULL UNIQUE,
        container_number VARCHAR(20) NOT NULL,
        truck_plate VARCHAR(20) NOT NULL,
        direction ENUM('IN','OUT') NOT NULL,
        load_status ENUM('FULL','EMPTY') NOT NULL,
        flow_type VARCHAR(30) NOT NULL,
        shipping_line VARCHAR(80) NULL,
        seal_number VARCHAR(35) NULL,
        vgm_weight_kg DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        structural_condition ENUM('GOOD','MINOR_WEAR','DAMAGED') NOT NULL DEFAULT 'GOOD',
        cleanliness_condition ENUM('CLEAN','DIRTY_STAINED','ODOR_CONTAMINATED') NOT NULL DEFAULT 'CLEAN',
        door_gasket_ok TINYINT(1) NOT NULL DEFAULT 1,
        classification_result ENUM('FULL_OK','CLEAN_AVAILABLE','NEEDS_CLEANING','NEEDS_REPAIR','DAMAGED_HOLD') NOT NULL DEFAULT 'FULL_OK',
        damage_notes VARCHAR(255) NULL,
        photo_evidence_code VARCHAR(80) NULL,
        estimated_repair_cost DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        liable_party ENUM('NONE','CONSIGNEE','SHIPPER','TRUCKING','SHIPPING_LINE') NOT NULL DEFAULT 'NONE',
        inspector_name VARCHAR(80) NOT NULL DEFAULT 'Petugas Gate EIR',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ctr (container_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 7. Entitas Work Order Alat Berat (RTG / Reach Stacker / Forklift / Terminal Tractor)
    $pdo->exec("CREATE TABLE IF NOT EXISTS work_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        wo_number VARCHAR(35) NOT NULL UNIQUE,
        container_number VARCHAR(20) NOT NULL,
        wo_type ENUM('UNLOAD_TRUCK_TO_YARD','UNLOAD_RAIL_TO_YARD','SHIFTING_YARD','MOVE_TO_INSPECTION','MOVE_TO_REPAIR','LOAD_YARD_TO_TRUCK','LOAD_YARD_TO_RAIL') NOT NULL,
        priority ENUM('NORMAL','HIGH','RED_LANE','URGENT_CLOSING') NOT NULL DEFAULT 'NORMAL',
        from_location VARCHAR(40) NOT NULL,
        to_block VARCHAR(15) NOT NULL,
        to_bay INT NULL,
        to_row INT NULL,
        to_tier INT NULL,
        equipment_id VARCHAR(20) NULL,
        operator_name VARCHAR(80) NULL,
        status ENUM('QUEUED','IN_PROGRESS','COMPLETED','CANCELLED') NOT NULL DEFAULT 'QUEUED',
        notes VARCHAR(255) NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL,
        KEY idx_status (status), KEY idx_ctr (container_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 8. Entitas Rail / Truck Manifest (Angkutan Intermodal Dry Port <-> Pelabuhan Laut)
    $pdo->exec("CREATE TABLE IF NOT EXISTS transport_manifests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        manifest_number VARCHAR(35) NOT NULL UNIQUE,
        transport_mode ENUM('RAIL','TRUCK') NOT NULL DEFAULT 'RAIL',
        direction ENUM('PORT_TO_DRYPORT','DRYPORT_TO_PORT') NOT NULL DEFAULT 'DRYPORT_TO_PORT',
        carrier_unit VARCHAR(50) NOT NULL,
        origin VARCHAR(80) NOT NULL,
        destination VARCHAR(80) NOT NULL,
        vessel_closing_cutoff DATETIME NULL,
        etd DATETIME NULL,
        eta DATETIME NULL,
        container_count INT NOT NULL DEFAULT 0,
        containers_csv TEXT NULL,
        status ENUM('PLANNED','LOADING','IN_TRANSIT_TO_PORT','ARRIVED_AT_PORT','UNLOADED_AT_DRYPORT') NOT NULL DEFAULT 'PLANNED',
        departed_at DATETIME NULL,
        port_confirmed_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 9. Entitas Return Instruction (Instruksi Pengembalian Kontainer Kosong Eks-Impor dari Shipping Line)
    $pdo->exec("CREATE TABLE IF NOT EXISTS return_instructions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        instruction_no VARCHAR(35) NOT NULL UNIQUE,
        container_number VARCHAR(20) NOT NULL,
        bl_number VARCHAR(50) NULL,
        shipping_line VARCHAR(80) NOT NULL,
        consignee VARCHAR(120) NOT NULL,
        size_type VARCHAR(30) NOT NULL DEFAULT '40FT HIGH CUBE',
        allowed_return_location ENUM('CIDP_DRY_PORT','EXTERNAL_DEPOT_CAKUNG','SEAPORT_PRIOK') NOT NULL DEFAULT 'CIDP_DRY_PORT',
        free_detention_days INT NOT NULL DEFAULT 5,
        detention_start_at DATETIME NULL,
        return_deadline DATE NOT NULL,
        status ENUM('ACTIVE','RETURNED_AT_CIDP','STREET_TURNED','REJECTED_WRONG_DEPOT') NOT NULL DEFAULT 'ACTIVE',
        returned_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ctr (container_number), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 10. Entitas Empty Release Order (Permintaan Pengeluaran Kontainer Kosong untuk Booking Ekspor)
    $pdo->exec("CREATE TABLE IF NOT EXISTS release_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ro_number VARCHAR(35) NOT NULL UNIQUE,
        booking_number VARCHAR(50) NOT NULL,
        shipping_line VARCHAR(80) NOT NULL,
        shipper VARCHAR(120) NOT NULL,
        size_type VARCHAR(30) NOT NULL DEFAULT '40FT HIGH CUBE',
        cargo_type ENUM('dry','reefer') NOT NULL DEFAULT 'dry',
        qty_requested INT NOT NULL DEFAULT 1,
        qty_allocated INT NOT NULL DEFAULT 0,
        allocated_containers_csv VARCHAR(255) NULL,
        allocation_strategy ENUM('FIFO','BEST_CONDITION') NOT NULL DEFAULT 'FIFO',
        pickup_deadline DATE NOT NULL,
        status ENUM('OPEN','ALLOCATED','PICKED_UP','EXPIRED') NOT NULL DEFAULT 'OPEN',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_status (status), KEY idx_line (shipping_line)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 11. Entitas Cleaning & Repair Order (Perbaikan / Pencucian Kontainer Kosong di Workshop)
    $pdo->exec("CREATE TABLE IF NOT EXISTS repair_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_no VARCHAR(35) NOT NULL UNIQUE,
        container_number VARCHAR(20) NOT NULL,
        eir_number VARCHAR(35) NULL,
        shipping_line VARCHAR(80) NOT NULL,
        service_type ENUM('CLEANING','STRUCTURAL_REPAIR','CLEANING_AND_REPAIR') NOT NULL,
        damage_description VARCHAR(255) NOT NULL,
        estimated_cost DECIMAL(14,2) NOT NULL DEFAULT 350000.00,
        liable_party ENUM('CONSIGNEE','TRUCKING','SHIPPING_LINE','SHIPPER') NOT NULL DEFAULT 'CONSIGNEE',
        dispute_status ENUM('AGREED','DISPUTED','RESOLVED') NOT NULL DEFAULT 'AGREED',
        status ENUM('OPEN','IN_WORKSHOP','COMPLETED_AVAILABLE') NOT NULL DEFAULT 'OPEN',
        started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL,
        KEY idx_status (status), KEY idx_ctr (container_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 12. Entitas Street Turn Matching & Approval (Kosong Impor Langsung Dipakai Ekspor)
    $pdo->exec("CREATE TABLE IF NOT EXISTS street_turns (
        id INT AUTO_INCREMENT PRIMARY KEY,
        st_number VARCHAR(35) NOT NULL UNIQUE,
        container_number VARCHAR(20) NOT NULL,
        shipping_line VARCHAR(80) NOT NULL,
        size_type VARCHAR(30) NOT NULL,
        from_import_bl VARCHAR(50) NULL,
        from_consignee VARCHAR(120) NOT NULL,
        to_export_booking VARCHAR(50) NOT NULL,
        to_shipper VARCHAR(120) NOT NULL,
        distance_km DECIMAL(6,1) NOT NULL DEFAULT 12.5,
        inspection_passed TINYINT(1) NOT NULL DEFAULT 1,
        line_approval ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
        saved_cost_idr DECIMAL(14,2) NOT NULL DEFAULT 1450000.00,
        status ENUM('CANDIDATE','APPROVED_RESERVED','DISPATCHED_TO_SHIPPER','REJECTED') NOT NULL DEFAULT 'CANDIDATE',
        approved_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_status (status), KEY idx_ctr (container_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 13. Entitas Reposition Order (Pengiriman Surplus Empty > Max ke Pelabuhan/Depo atau Permintaan Pasokan < Min)
    $pdo->exec("CREATE TABLE IF NOT EXISTS reposition_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        repo_number VARCHAR(35) NOT NULL UNIQUE,
        shipping_line VARCHAR(80) NOT NULL,
        direction ENUM('SURPLUS_OUT_TO_PORT','DEFICIT_IN_FROM_PORT') NOT NULL,
        transport_mode ENUM('RAIL','TRUCK') NOT NULL DEFAULT 'RAIL',
        origin VARCHAR(80) NOT NULL,
        destination VARCHAR(80) NOT NULL,
        size_type VARCHAR(30) NOT NULL DEFAULT '40FT HIGH CUBE',
        qty_containers INT NOT NULL DEFAULT 2,
        containers_csv VARCHAR(255) NULL,
        manifest_number VARCHAR(35) NULL,
        reason VARCHAR(180) NULL,
        status ENUM('REQUESTED','IN_TRANSIT','COMPLETED') NOT NULL DEFAULT 'REQUESTED',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL,
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 14. Kebijakan Stok Min/Max Kontainer Kosong per Shipping Line
    $pdo->exec("CREATE TABLE IF NOT EXISTS empty_stock_quotas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        shipping_line VARCHAR(80) NOT NULL,
        size_group ENUM('20FT','40FT','REEFER') NOT NULL DEFAULT '40FT',
        min_stock INT NOT NULL DEFAULT 2,
        max_stock INT NOT NULL DEFAULT 8,
        UNIQUE KEY uniq_line_sz (shipping_line, size_group)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 15. Master Tarif Resmi Dry Port & Free Time (Rule-Driven Billing)
    $pdo->exec("CREATE TABLE IF NOT EXISTS billing_tariffs (
        tariff_code VARCHAR(35) PRIMARY KEY,
        service_name VARCHAR(100) NOT NULL,
        category ENUM('HANDLING','STORAGE','DEMURRAGE','DETENTION','CLEANING_REPAIR','RAIL_HAULAGE') NOT NULL,
        unit_label VARCHAR(30) NOT NULL DEFAULT 'per kontainer',
        free_days INT NOT NULL DEFAULT 0,
        rate_20ft DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        rate_40ft DECIMAL(14,2) NOT NULL DEFAULT 0.00
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Seed kuota Min/Max & Master Tarif secara idempoten
    $insQ = $pdo->prepare("INSERT IGNORE INTO empty_stock_quotas (shipping_line, size_group, min_stock, max_stock) VALUES (?, ?, ?, ?)");
    foreach (cidp_shipping_lines_catalog() as $lineName => $meta) {
        $insQ->execute([$lineName, '20FT', $meta['min_20'], $meta['max_20']]);
        $insQ->execute([$lineName, '40FT', $meta['min_40'], $meta['max_40']]);
        $insQ->execute([$lineName, 'REEFER', 1, 4]);
    }

    $tariffs = [
        ['GATE_IN_PASS',     'Jasa Gate-In Terminal (Auto-Paid Inbound)', 'HANDLING',        'per truk masuk',   0,  50000,   50000],
        ['LOLO_HANDLING',    'Lift-On / Lift-Off Peti Kemas',             'HANDLING',        'per gerakan',      0, 275000,  425000],
        ['YARD_STORAGE',     'Penumpukan Yard (Masa I s/d Masa II)',      'STORAGE',         'per hari (>Free)', 5,  45000,   75000],
        ['DEMURRAGE_IMPORT', 'Demurrage Kontainer Isi Melewati Free Time','DEMURRAGE',       'per hari (>5 hr)', 5, 350000,  550000],
        ['DETENTION_BOX',    'Detention Kontainer di Luar Melewati Free', 'DETENTION',       'per hari (>5 hr)', 5, 300000,  475000],
        ['EMPTY_CLEANING',   'Pencucian & Deodorizing Kontainer Kosong',  'CLEANING_REPAIR', 'per box',          0, 250000,  350000],
        ['EMPTY_REPAIR_MIN', 'Perbaikan Struktur Ringan/Sedang (EOR)',    'CLEANING_REPAIR', 'per estimasi EOR', 0, 650000,  950000],
        ['RAIL_INTERMODAL',  'Angkutan Kereta Intermodal CIDP <-> Priok', 'RAIL_HAULAGE',    'per trip',         0,1250000, 1850000],
    ];
    $insT = $pdo->prepare("INSERT INTO billing_tariffs (tariff_code, service_name, category, unit_label, free_days, rate_20ft, rate_40ft)
        VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE service_name = VALUES(service_name), unit_label = VALUES(unit_label), rate_20ft = VALUES(rate_20ft), rate_40ft = VALUES(rate_40ft)");
    foreach ($tariffs as $tf) {
        $insT->execute($tf);
    }
    try {
        $pdo->exec("DELETE FROM billing_tariffs WHERE tariff_code LIKE '%VGM%' OR service_name LIKE '%Timbang%'");
    } catch (Throwable $e) {}

    // Inisialisasi skenario 135 Kontainer (Pre-Gate >100 + Stok Empty Depot)
    try {
        $v2Flag = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'intermodal_5flows_135_v2'")->fetchColumn();
        if ($v2Flag !== '1') {
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('intermodal_5flows_135_v2', '1', 'Inisialisasi 135 Kontainer Pre-Gate & Empty Depot') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
            cidp_seed_intermodal_5flows($pdo, true);
        }
        cidp_ensure_pregate_cargo_variety($pdo);
    } catch (Throwable $e) {}
}

/**
 * Catat event bertimestamp pada objek kontainer (Prinsip #1 & #2)
 */
function cidp_record_event(PDO $pdo, string $eventType, string $containerNumber, array $opts = []): void {
    $eq   = $opts['equipment_id'] ?? null;
    $fBlk = $opts['from_block'] ?? null;
    $tBlk = $opts['to_block'] ?? null;
    $op   = $opts['operator_name'] ?? 'Sistem Otomatis TOS';
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['nama']) && $_SESSION['nama'] !== 'Guest') {
        $sessName = trim((string)$_SESSION['nama']);
        if ($op === 'Sistem Otomatis TOS' || $op === '') {
            $op = $sessName;
        } elseif (stripos($op, $sessName) === false) {
            $op .= ' (' . $sessName . ')';
        }
    }
    $role = $opts['actor_role'] ?? 'System';
    $flow = $opts['flow_type'] ?? null;
    $amt  = (float)($opts['billable_amount'] ?? 0);
    $note = $opts['notes'] ?? '';
    $meta = isset($opts['meta']) ? json_encode($opts['meta'], JSON_UNESCAPED_UNICODE) : null;

    $stmt = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, from_block, to_block, operator_name, billable_amount, notes, flow_type, actor_role, metadata_json, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->execute([$eventType, $containerNumber ?: '-', $eq, $fBlk, $tBlk, $op, $amt, $note, $flow, $role, $meta]);
}

/**
 * Tambah atau perbarui tagihan faktur kontainer secara otomatis dari event & tarif
 */
function cidp_accrue_smart_invoice(PDO $pdo, string $containerNumber, array $charge): string {
    $party    = $charge['billable_party'] ?? null;
    $category = $charge['category'] ?? 'TERMINAL_HANDLING';
    $col      = $charge['column'] ?? 'lolo_amount';
    if ($col === 'reefer_power_amount') {
        $col = 'reefer_amount';
    }
    $allowedCols = ['lolo_amount','storage_amount','cfs_amount','reefer_amount','demurrage_amount','detention_amount','cleaning_repair_amount'];
    if (!in_array($col, $allowedCols, true)) {
        $col = 'lolo_amount';
    }
    $amount   = max(0.0, (float)($charge['amount'] ?? 0));
    $freeDays = (int)($charge['free_days'] ?? 5);
    $chgDays  = (int)($charge['chargeable_days'] ?? 0);
    $defaultServiceLabels = [
        'RAIL_LOADING'           => 'Lift-On Muat Gerbong KA Intermodal',
        'RAIL_UNLOADING'         => 'Lift-Off Bongkar Gerbong KA Intermodal',
        'RAIL_HAULAGE'           => 'Angkutan Kereta Intermodal (CIDP - Priok)',
        'EXPORT_INTERMODAL_CYCLE'=> 'Angkutan & Gate-In Ekspor Intermodal',
        'DEMURRAGE_STORAGE'      => 'Sewa Lapangan & Demurrage Kontainer',
        'DETENTION_AND_EOR'      => 'Detention & Perbaikan/Cuci EIR',
        'CFS_HANDLING'           => 'Penanganan Konsolidasi Gudang CFS',
        'REEFER_MONITORING'      => 'Listrik 380V & Monitoring Reefer Cold Chain',
        'TERMINAL_HANDLING'      => 'Penanganan Terminal & LoLo Peti Kemas',
    ];
    $serviceLabel = trim((string)($charge['service_type'] ?? ($defaultServiceLabels[$category] ?? $category)));

    if (!$party) {
        $stC = $pdo->prepare("SELECT COALESCE(NULLIF(consignee_shipper,''), NULLIF(owner_company,''), 'Consignee / Shipper') FROM containers WHERE container_number = ? LIMIT 1");
        $stC->execute([$containerNumber]);
        $party = (string)($stC->fetchColumn() ?: 'Consignee / Shipper');
    }

    $chk = $pdo->prepare("SELECT id, invoice_number, service_type FROM billing_invoices WHERE container_number = ? AND payment_status <> 'PAID' AND invoice_category = ? ORDER BY id DESC LIMIT 1");
    $chk->execute([$containerNumber, $category]);
    $ex = $chk->fetch(PDO::FETCH_ASSOC);

    if ($ex) {
        $invNo = $ex['invoice_number'];
        $curSvc = trim((string)($ex['service_type'] ?? ''));
        $mergedSvc = ($curSvc === '')
            ? $serviceLabel
            : ((stripos($curSvc, $serviceLabel) === false && strlen($curSvc) < 180) ? ($curSvc . ' + ' . $serviceLabel) : $curSvc);
        $sumExpr = "COALESCE(storage_amount,0)+COALESCE(lolo_amount,0)+COALESCE(cfs_amount,0)+COALESCE(reefer_amount,0)+COALESCE(reefer_power_amount,0)+COALESCE(demurrage_amount,0)+COALESCE(detention_amount,0)+COALESCE(cleaning_repair_amount,0)";
        $pdo->prepare("UPDATE billing_invoices
            SET `{$col}` = COALESCE(`{$col}`, 0) + ?,
                service_type = ?,
                free_time_days = ?,
                chargeable_days = GREATEST(COALESCE(chargeable_days,0), ?),
                billable_party = COALESCE(NULLIF(?,''), billable_party),
                subtotal = ({$sumExpr}) + ?,
                tax_ppn = ROUND((({$sumExpr}) + ?) * 0.11, 2),
                total_amount = ROUND((({$sumExpr}) + ?) * 1.11, 2)
            WHERE id = ?")->execute([$amount, $mergedSvc, $freeDays, $chgDays, $party, $amount, $amount, $amount, $ex['id']]);
    } else {
        $invNo = 'INV-' . date('ymd') . '-' . strtoupper(substr(md5($containerNumber . microtime(true)), 0, 5));
        $sub   = $amount;
        $ppn   = round($sub * 0.11, 2);
        $tot   = round($sub + $ppn, 2);
        $pdo->prepare("INSERT INTO billing_invoices
            (invoice_number, container_number, customer_name, billable_party, service_type, invoice_category, `{$col}`, free_time_days, chargeable_days, subtotal, tax_ppn, total_amount, payment_status, payment_method, issued_at, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', 'Bank Transfer (Mandiri H2H)', NOW(), NOW())")
            ->execute([$invNo, $containerNumber, $party, $party, $serviceLabel, $category, $amount, $freeDays, $chgDays, $sub, $ppn, $tot]);
    }
    if (empty($charge['skip_odoo_sync'])) {
        cidp_odoo_push_invoice($pdo, $invNo);
    }
    return $invNo;
}

/**
 * Tagih otomatis & langsung tandai LUNAS (Auto-Paid) produk Odoo [SRV-GATE-IN] Jasa Gate-In Terminal
 * hanya pada saat truk melewati Gate-In (Gate-Out tidak dikenakan biaya / Rp 0, dan Timbangan tidak ditagihkan).
 */
function cidp_charge_gate_in_auto_paid(PDO $pdo, string $containerNumber, array $opts = []): array {
    $cn        = strtoupper(trim($containerNumber));
    $plate     = strtoupper(trim((string)($opts['truck_plate'] ?? '')));
    $gateLane  = strtoupper(trim((string)($opts['gate_lane'] ?? 'IN-01')));
    $party     = trim((string)($opts['billable_party'] ?? ''));
    $baseRate  = max(1000.0, (float)($opts['amount'] ?? 50000.0));
    $refCtr    = $cn !== '' ? $cn : ($plate !== '' ? ('TRK-' . preg_replace('/[^A-Z0-9]/', '', $plate)) : 'GATE-IN');

    if ($party === '' && $cn !== '') {
        $stC = $pdo->prepare("SELECT COALESCE(NULLIF(consignee_shipper,''), NULLIF(owner_company,''), 'Mitra Ekspedisi Gate-In') FROM containers WHERE container_number = ? LIMIT 1");
        $stC->execute([$cn]);
        $party = (string)($stC->fetchColumn() ?: 'Mitra Ekspedisi Gate-In');
    }
    if ($party === '') {
        $party = $plate !== '' ? ("Armada Truk {$plate}") : 'Mitra Ekspedisi Gate-In';
    }

    $invNo = 'INV-GIN-' . date('ymd') . '-' . strtoupper(substr(md5($refCtr . '|' . $plate . '|' . microtime(true)), 0, 5));
    $sub   = round($baseRate, 2);
    $ppn   = round($sub * 0.11, 2);
    $tot   = round($sub + $ppn, 2);
    $svcLabel = 'Jasa Gate-In Terminal [SRV-GATE-IN] (' . $gateLane . ($plate !== '' ? ' • ' . $plate : '') . ')';

    $pdo->prepare("INSERT INTO billing_invoices
        (invoice_number, container_number, customer_name, billable_party, service_type, invoice_category, lolo_amount, free_time_days, chargeable_days, subtotal, tax_ppn, total_amount, payment_status, payment_method, paid_at, issued_at, created_at)
        VALUES (?, ?, ?, ?, ?, 'GATE_IN_PASS', ?, 0, 0, ?, ?, ?, 'PAID', 'Auto-Debit Gate-In (e-Pass Inbound)', NOW(), NOW(), NOW())")
        ->execute([$invNo, $refCtr, $party, $party, $svcLabel, $sub, $sub, $ppn, $tot]);

    $odooRes = ['ok' => false];
    if (empty($opts['skip_odoo_sync']) && function_exists('cidp_odoo_push_invoice')) {
        $odooRes = cidp_odoo_push_invoice($pdo, $invNo);
    }

    cidp_record_event($pdo, 'BILLING_GATE_IN_AUTO_PAID', $refCtr, [
        'equipment_id'    => $gateLane,
        'billable_amount' => $tot,
        'actor_role'      => 'Odoo Auto-Billing Gate-In',
        'notes'           => "[{$gateLane}] Auto-Charge & Auto-Paid Produk Odoo [SRV-GATE-IN] Jasa Gate-In Terminal ({$invNo}: Rp " . number_format($tot, 0, ',', '.') . " LUNAS). Gate-Out bebas biaya.",
    ]);

    return [
        'invoice_number' => $invNo,
        'total_amount'   => $tot,
        'odoo_synced'    => !empty($odooRes['ok']),
        'odoo_move_name' => $odooRes['odoo_move_name'] ?? '',
    ];
}

/**
 * Evaluasi otomatis seluruh status HOLD vs RELEASED / AVAILABLE pada kontainer (Section 5 & 6)
 */
function cidp_recompute_container_holds(PDO $pdo, string $containerNumber): array {
    $st = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $st->execute([$containerNumber]);
    $ctr = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ctr) {
        return ['holds' => [], 'lifecycle_state' => 'UNKNOWN', 'gate_out_ready' => false];
    }

    // Hitung otomatis Storage / Demurrage jika kontainer isi sudah melewati Free Time di Yard
    if ($ctr['load_status'] === 'FULL' && $ctr['status'] === 'in_yard' && !empty($ctr['gate_in_time'])) {
        $dwellDays = max(0, (int)floor((time() - strtotime((string)$ctr['gate_in_time'])) / 86400));
        $freeDays  = max(1, (int)($ctr['free_time_days'] ?: 5));
        if ($dwellDays > $freeDays) {
            $overDays = $dwellDays - $freeDays;
            $is20 = stripos((string)$ctr['size_type'], '20') !== false;
            $demRate = $is20 ? 350000 : 550000;
            $expectedDem = $overDays * $demRate;
            $curDem = (float)$pdo->query("SELECT COALESCE(SUM(demurrage_amount),0) FROM billing_invoices WHERE container_number = " . $pdo->quote($containerNumber))->fetchColumn();
            if ($curDem < $expectedDem) {
                cidp_accrue_smart_invoice($pdo, $containerNumber, [
                    'category'        => 'DEMURRAGE_STORAGE',
                    'column'          => 'demurrage_amount',
                    'amount'          => ($expectedDem - $curDem),
                    'free_days'       => $freeDays,
                    'chargeable_days' => $overDays,
                ]);
            }
        }
    }

    $holds = [];
    $flow  = $ctr['flow_direction'] ?? 'IMPORT_FULL';
    $load  = $ctr['load_status'] ?? 'FULL';

    // Cek tagihan belum lunas
    $stB = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND payment_status <> 'PAID'");
    $stB->execute([$containerNumber]);
    $unpaidCnt = (int)$stB->fetchColumn();
    if ($unpaidCnt > 0) {
        $holds[] = 'BILLING_UNPAID';
    }

    if ($load === 'FULL') {
        if ($flow === 'IMPORT_FULL') {
            if (($ctr['customs_status'] ?? '') !== 'SPPB_CLEARED') {
                $holds[] = (($ctr['customs_lane'] ?? '') === 'RED' || ($ctr['customs_status'] ?? '') === 'RED_LANE_CHECK')
                    ? 'CUSTOMS_RED_HOLD'
                    : 'SPPB_PENDING';
            }
            $doStat = $ctr['do_status'] ?? 'PENDING';
            $doExp  = !empty($ctr['do_valid_until']) && strtotime((string)$ctr['do_valid_until'] . ' 23:59:59') < time();
            if ($doStat !== 'RELEASED' || $doExp) {
                $holds[] = $doExp ? 'DO_EXPIRED' : 'DO_PENDING';
            }
        } elseif ($flow === 'EXPORT_FULL') {
            if (!in_array($ctr['customs_status'] ?? '', ['SPPB_CLEARED', 'NPE_ISSUED'], true) && empty($ctr['sppb_npe_no'])) {
                $holds[] = 'NPE_PEB_PENDING';
            }
        }

        $newLife = $ctr['lifecycle_state'];
        if ($ctr['status'] === 'in_yard') {
            $newLife = empty($holds) ? 'RELEASED' : 'HOLD';
        } elseif ($ctr['status'] === 'expected') {
            $newLife = 'EXPECTED';
        } elseif ($ctr['status'] === 'in_transit') {
            $newLife = 'GATE_IN';
        } elseif ($ctr['status'] === 'on_rail') {
            $newLife = 'LOADED_TO_RAIL_TRUCK';
        } elseif ($ctr['status'] === 'departed') {
            $newLife = !empty($ctr['port_gate_in_at']) ? 'PORT_GATE_IN_CONFIRMED' : 'DEPARTED';
        } elseif ($ctr['status'] === 'gate_out') {
            $newLife = 'GATE_OUT';
        }
    } else {
        // State Machine Kontainer Kosong (Section 5)
        $grade = $ctr['empty_grade'] ?? 'NONE';
        $stRep = $pdo->prepare("SELECT COUNT(*) FROM repair_orders WHERE container_number = ? AND status <> 'COMPLETED_AVAILABLE'");
        $stRep->execute([$containerNumber]);
        $openRepair = (int)$stRep->fetchColumn();

        if ($grade === 'DAMAGED_HOLD') {
            $holds[] = 'DAMAGED_HOLD';
        } elseif ($openRepair > 0 || in_array($grade, ['NEEDS_CLEANING', 'NEEDS_REPAIR'], true)) {
            $holds[] = 'CLEANING_REPAIR_HOLD';
        }

        $newLife = $ctr['lifecycle_state'];
        if ($ctr['status'] === 'gate_out') {
            $newLife = ($flow === 'REPOSITION') ? 'REPOSITION_OUTBOUND' : 'EMPTY_GATE_OUT';
        } elseif ($ctr['status'] === 'on_rail' || $ctr['status'] === 'departed') {
            $newLife = 'REPOSITION_OUTBOUND';
        } elseif ($ctr['status'] === 'in_transit') {
            $newLife = 'EMPTY_GATE_IN';
        } elseif ($ctr['status'] === 'in_yard') {
            if (in_array($ctr['lifecycle_state'], ['RESERVED'], true) && empty($holds)) {
                $newLife = 'RESERVED';
            } elseif ($grade === 'DAMAGED_HOLD') {
                $newLife = 'DAMAGED_HOLD';
            } elseif ($openRepair > 0 || $grade === 'NEEDS_REPAIR') {
                $newLife = 'REPAIR';
            } elseif ($grade === 'NEEDS_CLEANING') {
                $newLife = 'CLEANING';
            } elseif ($grade === 'CLEAN_AVAILABLE') {
                $newLife = 'AVAILABLE';
            } else {
                $newLife = 'INSPECTION';
            }
        }
    }

    $holdStr = empty($holds) ? null : implode(',', $holds);
    $pdo->prepare("UPDATE containers SET hold_flags = ?, lifecycle_state = ? WHERE id = ?")
        ->execute([$holdStr, $newLife, $ctr['id']]);

    return [
        'holds'           => $holds,
        'hold_flags'      => $holdStr,
        'lifecycle_state' => $newLife,
        'gate_out_ready'  => empty($holds),
    ];
}

/**
 * Mengumpulkan seluruh error/anomali/hold aktif yang belum diselesaikan pada suatu kontainer.
 * Digunakan untuk mengunci proses lanjutan (D/O, SPPB, Manifest, Gate-Out) sampai error diatasi.
 */
function cidp_get_unresolved_container_errors(PDO $pdo, string $containerNumber, array $opts = []): array {
    $cn = strtoupper(trim($containerNumber));
    if ($cn === '') return [];
    $errs = [];

    $stC = $pdo->prepare("SELECT container_number, cargo_type, block, customs_status, customs_lane, empty_grade, hold_flags FROM containers WHERE container_number = ? LIMIT 1");
    $stC->execute([$cn]);
    $ctr = $stC->fetch(PDO::FETCH_ASSOC);

    // 1. Anomali Pre-Gate / Gate belum diselesaikan
    try {
        $stPa = $pdo->prepare("SELECT anomaly_code, anomaly_title, status, resolution_status FROM preadvice
            WHERE container_number = ?
              AND (status = 'HOLD_ANOMALY'
                   OR (anomaly_code IS NOT NULL AND anomaly_code <> '' AND COALESCE(resolution_status, '') NOT IN ('OVERRIDDEN_APPROVED', 'REJECTED', 'REJECTED_TURNBACK')))
            ORDER BY id DESC LIMIT 1");
        $stPa->execute([$cn]);
        if ($pa = $stPa->fetch(PDO::FETCH_ASSOC)) {
            $errs[] = 'Anomali Gate (' . ($pa['anomaly_code'] ?: 'HOLD_ANOMALY') . '): ' . ($pa['anomaly_title'] ?: 'Selesaikan dulu di Integrasi / Pusat Pengecualian');
        }
    } catch (Throwable $e) {}

    // 2. Error / Karantina Integrasi & Sensor (DLQ) yang masih terbuka
    try {
        $stDlq = $pdo->prepare("SELECT event_type, anomaly_code, reason, status FROM integration_dlq
            WHERE container_number = ? AND status IN ('QUARANTINED', 'BUFFERED')
            ORDER BY id DESC LIMIT 1");
        $stDlq->execute([$cn]);
        if ($dlq = $stDlq->fetch(PDO::FETCH_ASSOC)) {
            $tag = $dlq['anomaly_code'] ?: ($dlq['event_type'] ?: 'DLQ');
            $errs[] = "Error Integrasi/Sensor [{$tag} - {$dlq['status']}]: " . mb_strimwidth((string)$dlq['reason'], 0, 85, '...');
        }
    } catch (Throwable $e) {}

    // 3. Alarm Reefer aktif (ALARM/OVERHEAT) & proteksi wajib Un-Plug sebelum keluar yard
    try {
        $stRf = $pdo->prepare("SELECT socket_id, status, supply_temp_c, set_temp_c FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
        $stRf->execute([$cn]);
        if ($rf = $stRf->fetch(PDO::FETCH_ASSOC)) {
            $rfStat = strtoupper((string)($rf['status'] ?? 'NORMAL'));
            if (in_array($rfStat, ['ALARM', 'OVERHEAT', 'CRITICAL'], true)) {
                $errs[] = 'Alarm Reefer Aktif (' . $rf['status'] . ': ' . number_format((float)$rf['supply_temp_c'], 1) . '°C vs set ' . number_format((float)$rf['set_temp_c'], 1) . '°C)';
            } elseif (!empty($opts['require_reefer_unplugged']) && in_array($rfStat, ['NORMAL', 'PLUGGED'], true)) {
                $sock = $rf['socket_id'] ?: 'Soket 380V';
                $errs[] = "Steker Reefer 380V ({$sock}) masih terhubung — silakan klik Un-Plug di modul Reefer terlebih dahulu sebelum Lift-On / Gate-Out";
            }
        }
    } catch (Throwable $e) {}

    // 4. Kerusakan fisik / DAMAGED_HOLD
    if ($ctr && strtoupper((string)($ctr['empty_grade'] ?? '')) === 'DAMAGED_HOLD') {
        $errs[] = 'Status DAMAGED_HOLD (inspeksi/perbaikan kerusakan belum diselesaikan)';
    }

    // 5. Hold Kepabeanan / Jalur Merah / Behandle Blok E (untuk proses hilir seperti D/O, Manifest, Gate-Out)
    if (!empty($opts['check_customs_hold']) && $ctr) {
        $cStat = strtoupper((string)($ctr['customs_status'] ?? ''));
        $cLane = strtoupper((string)($ctr['customs_lane'] ?? ''));
        if (in_array($cStat, ['RED_LANE_CHECK', 'DOC_HOLD', 'INSPECTION'], true) || ($cLane === 'RED' && $cStat !== 'SPPB_CLEARED')) {
            $errs[] = "Tertahan Pemeriksaan Pabean / Jalur Merah ({$cStat}) — selesaikan Behandle & terbitkan SPPB terlebih dahulu";
        }
    }
    if (!empty($opts['check_customs_wo'])) {
        try {
            $stWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'MOVE_TO_INSPECTION' AND status IN ('QUEUED', 'IN_PROGRESS') ORDER BY id DESC LIMIT 1");
            $stWo->execute([$cn]);
            if ($woNo = $stWo->fetchColumn()) {
                $errs[] = "Work Order Pemeriksaan Blok E ({$woNo}) belum diselesaikan di Alat Berat";
            }
        } catch (Throwable $e) {}
    }

    return $errs;
}

function cidp_assert_no_unresolved_errors(PDO $pdo, string $containerNumber, string $actionLabel, array $opts = []): void {
    $errs = cidp_get_unresolved_container_errors($pdo, $containerNumber, $opts);
    if (!empty($errs)) {
        throw new Exception("DITOLAK — TIDAK DAPAT PROSES {$actionLabel}: Kontainer {$containerNumber} masih memiliki error/hold yang belum diatasi (" . implode(' • ', $errs) . "). Atasi kendala tersebut terlebih dahulu!");
    }
}

/**
 * Mesin Manajemen Risiko Otomatis CEISA 4.0 DJBC (PMK 185/PMK.04/2022 & PMK 190/PMK.04/2022)
 * Menentukan Jalur HIJAU vs MERAH (SPJM) berdasarkan 5 indikator objektif, bukan klik manual sembarang.
 */
function cidp_evaluate_ceisa_risk(PDO $pdo, string $containerNumber, array $ctx = []): array {
    $cn = strtoupper(trim($containerNumber));
    $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $stC->execute([$cn]);
    $ctr = $stC->fetch(PDO::FETCH_ASSOC) ?: [];

    $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE container_number = ? ORDER BY id DESC LIMIT 1");
    $stPa->execute([$cn]);
    $pa = $stPa->fetch(PDO::FETCH_ASSOC) ?: [];

    $score   = 10;
    $reasons = [];
    $party   = trim((string)($ctr['consignee_shipper'] ?? ($pa['consignee_shipper'] ?? ($ctr['owner_company'] ?? 'Importir Terdaftar'))));
    $cargo   = strtolower(trim((string)($ctr['cargo_type'] ?? ($pa['cargo_type'] ?? 'dry'))));
    $blk     = strtoupper(trim((string)($ctr['block'] ?? '')));
    $flow    = strtoupper(trim((string)($ctr['flow_direction'] ?? 'IMPORT_FULL')));

    // 1. Profil Kepatuhan Mitra (AEO / MITA vs Importir Umum / High Risk)
    $aeoKeywords  = ['unilever', 'astra', 'toyota', 'honda', 'samsung', 'indofood', 'kalbe', 'panasonic', 'yamaha', 'lg ', 'maersk', 'mitsui'];
    $highKeywords = ['chemindo', 'kimia', 'scrap', 'limbah', 'tekstil', 'importir baru', 'high risk'];
    $pLow = strtolower($party);
    $isAeo = false;
    foreach ($aeoKeywords as $kw) {
        if (strpos($pLow, $kw) !== false) { $isAeo = true; break; }
    }
    $isHighProfile = false;
    foreach ($highKeywords as $kw) {
        if (strpos($pLow, $kw) !== false) { $isHighProfile = true; break; }
    }

    if ($isHighProfile) {
        $score += 38;
        $profileTier = 'Importir Umum — High Risk';
        $reasons[] = "Profil Risiko Tinggi ({$party})";
    } elseif ($isAeo) {
        $score = 6;
        $profileTier = 'AEO / MITA Kepabeanan';
    } else {
        $score += 22;
        $profileTier = 'Importir Umum (Non-AEO)';
    }

    // 2. Komoditas B3 / Dangerous Goods / Karantina Lartas
    if ($cargo === 'dg' || $blk === 'DG' || !empty($ctx['hazmat_lartas'])) {
        $score += 55;
        $reasons[] = 'Komoditas B3 / Lartas Wajib Periksa Fisik & Karantina';
    } elseif ($cargo === 'lcl') {
        $score += 12;
    }

    // 3. Deviasi Berat Timbangan Jembatan 80T (SOLAS VGM vs Manifest PIB)
    $th = function_exists('cidp_get_thresholds') ? cidp_get_thresholds($pdo) : ['vgm_max_offset_kg' => 500];
    $maxOff = max(250.0, (float)($th['vgm_max_offset_kg'] ?? 500));
    $declKg = (float)($pa['declared_weight_kg'] ?? 0);
    $actKg  = (float)($ctr['gross_weight_kg'] ?? ($pa['actual_weight_kg'] ?? 0));
    if ($declKg > 0 && $actKg > 0 && abs($actKg - $declKg) > $maxOff) {
        $diffKg = round(abs($actKg - $declKg));
        $score += 62;
        $reasons[] = "Selisih Timbangan VGM {$diffKg} kg > batas {$maxOff} kg";
    }

    // 4. Anomali Sensor / E-Seal / Dokumen / Hasil Pindai Gantry X-Ray 6 MeV / NHI Intelijen
    $anomCode = strtoupper(trim((string)($pa['anomaly_code'] ?? '')));
    if ($anomCode !== '' && ($pa['resolution_status'] ?? '') !== 'OVERRIDDEN_APPROVED') {
        $score += 65;
        $reasons[] = "Anomali Sensor Gate ({$anomCode})";
    }
    if (!empty($ctx['xray_anomaly'])) {
        $score += 75;
        $reasons[] = 'Citra Gantry X-Ray 6 MeV Mendeteksi Anomali Densitas Muatan';
    }
    if (!empty($ctx['nhi_reason'])) {
        $score = max(88, $score + 70);
        $reasons[] = 'Nota Hasil Intelijen (NHI P2 DJBC): ' . trim((string)$ctx['nhi_reason']);
    }

    // 5. Selective Random Check CEISA 4.0 (~20% untuk Importir Non-AEO agar realistis sesuai PMK 185/2022)
    if (!$isAeo && $flow !== 'EXPORT_FULL' && $score < 50 && empty($ctx['disable_random'])) {
        $hashMod = abs(crc32($cn . '|CEISA40')) % 100;
        if ($hashMod < 20) {
            $score += 25;
            $reasons[] = 'Terpilih Random Sampling Algoritma Mesin Risiko CEISA 4.0';
        }
    }

    $score = min(99, max(5, $score));
    $lane  = ($score >= 50) ? 'RED' : 'GREEN';
    if ($lane === 'GREEN' && empty($reasons)) {
        $reasons[] = $isAeo
            ? 'Mitra AEO/MITA Patuh, VGM & Manifest Sesuai — Auto-Release SPPB'
            : 'Skor Risiko Rendah (<50), VGM & Manifest Sesuai — Jalur Hijau';
    }

    return [
        'container_number' => $cn,
        'score'            => $score,
        'lane'             => $lane,
        'profile_tier'     => $profileTier,
        'is_aeo'           => $isAeo,
        'flow'             => $flow,
        'reasons'          => $reasons,
        'summary_reason'   => "Skor Risiko {$score}/100 ({$profileTier}): " . implode('; ', $reasons),
    ];
}

function cidp_apply_ceisa_risk_decision(PDO $pdo, string $containerNumber, array $ctx = []): array {
    $cn = strtoupper(trim($containerNumber));
    $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
    $stC->execute([$cn]);
    $ctr = $stC->fetch(PDO::FETCH_ASSOC);
    if (!$ctr || ($ctr['load_status'] ?? 'FULL') === 'EMPTY') {
        return ['applied' => false, 'lane' => 'GREEN', 'score' => 0, 'message' => 'Bukan kontainer muatan wajib pabean.'];
    }

    $eval    = cidp_evaluate_ceisa_risk($pdo, $cn, $ctx);
    $docType = (($ctr['flow_direction'] ?? 'IMPORT_FULL') === 'EXPORT_FULL') ? 'PEB' : 'PIB';
    $clrType = ($docType === 'PEB') ? 'NPE' : 'SPPB';
    $docNo   = $ctr['customs_doc_no'] ?: ($docType . '-' . date('Y') . '-' . substr(str_pad((string)abs(crc32($cn)), 4, '0', STR_PAD_LEFT), 0, 4));
    $note255 = mb_strimwidth($eval['summary_reason'], 0, 250, '...');

    if ($eval['lane'] === 'RED') {
        $spjmNo = 'SPJM-' . date('ymd') . '-' . substr(str_pad((string)abs(crc32($cn)), 3, '0', STR_PAD_LEFT), 0, 3);
        $pdo->prepare("UPDATE containers SET customs_lane = 'RED', customs_status = 'RED_LANE_CHECK', customs_doc_no = COALESCE(NULLIF(customs_doc_no,''), ?), sppb_npe_no = NULL WHERE container_number = ?")
            ->execute([$docNo, $cn]);
        $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'HOLD' WHERE container_number = ?")->execute([$cn]);
        $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'HOLD' WHERE container_origin = ?")->execute([$cn]);
        $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, inspection_required, inspection_notes, clearance_type, clearance_number, status)
            VALUES (?, ?, ?, ?, ?, 'RED', 1, ?, 'NONE', ?, 'INSPECTION_HOLD')
            ON DUPLICATE KEY UPDATE lane = 'RED', inspection_required = 1, inspection_notes = VALUES(inspection_notes), clearance_type = 'NONE', clearance_number = VALUES(clearance_number), status = 'INSPECTION_HOLD'")
            ->execute([$cn, $docType, $docNo, $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: $ctr['owner_company'], $note255, $spjmNo]);

        // Buat Work Order relokasi ke Blok E Behandle jika belum ada
        $woChk = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'MOVE_TO_INSPECTION' AND status IN ('QUEUED', 'IN_PROGRESS') LIMIT 1");
        $woChk->execute([$cn]);
        $woNo = (string)($woChk->fetchColumn() ?: '');
        $slotCodeE = 'Blok E';
        if ($woNo === '' && strtoupper((string)($ctr['block'] ?? '')) !== 'E') {
            $slotE = yard_find_open_slot($pdo, 'E');
            $ruleE = cidp_resolve_block_operator($pdo, 'E');
            $woNo  = 'WO-SPJM-' . date('His') . '-' . rand(10, 99);
            $slotCodeE = "E-{$slotE['bay']}-{$slotE['row']}-{$slotE['tier']}";
            $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes)
                VALUES (?, ?, 'MOVE_TO_INSPECTION', 'RED_LANE', ?, 'E', ?, ?, ?, ?, ?, 'QUEUED', ?)")
                ->execute([$woNo, $cn, $ctr['block'] ?: 'B', (int)$slotE['bay'], (int)$slotE['row'], (int)$slotE['tier'], $ruleE['equipment_id'], $ruleE['operator_name'], "SPJM Otomatis CEISA ({$eval['score']}/100): Relokasi wajib ke Behandle {$slotCodeE}"]);
            accrue_billing($pdo, $cn, "Pemeriksaan Fisik Behandle SPJM ({$spjmNo})", 'lolo_amount', 350000);
        }

        cidp_recompute_container_holds($pdo, $cn);
        cidp_record_event($pdo, 'CEISA_AUTO_RED_SPJM', $cn, [
            'to_block' => 'E', 'flow_type' => $ctr['flow_direction'], 'actor_role' => 'CEISA 4.0 Risk Engine',
            'notes' => "SPJM {$spjmNo} terbit otomatis ({$eval['summary_reason']})." . ($woNo !== '' ? " Work Order {$woNo} menuju {$slotCodeE} aktif." : ''),
        ]);

        return array_merge($eval, [
            'applied'     => true,
            'spjm_no'     => $spjmNo,
            'wo_number'   => $woNo,
            'target_slot' => $slotCodeE,
            'message'     => "CEISA 4.0 menetapkan JALUR MERAH ({$spjmNo} • Skor {$eval['score']}/100) — {$eval['reasons'][0]}." . ($woNo ? " Work Order {$woNo} ke {$slotCodeE} diterbitkan." : ''),
        ]);
    }

    // JALUR HIJAU: Terbitkan SPPB/NPE otomatis jika mitra AEO/MITA, Ekspor PEB, atau diminta evaluasi eksplisit
    $autoIssue = !empty($eval['is_aeo']) || $docType === 'PEB' || !empty($ctx['issue_green_clearance']);
    if ($autoIssue) {
        $errs = cidp_get_unresolved_container_errors($pdo, $cn, ['check_customs_hold' => false]);
        if (!empty($errs)) {
            $autoIssue = false;
        }
    }

    if ($autoIssue) {
        $clrNo = $clrType . '-' . date('ymd') . '-' . substr(str_pad((string)abs(crc32($cn . microtime(true))), 3, '0', STR_PAD_LEFT), 0, 3);
        $pdo->prepare("UPDATE containers SET customs_lane = 'GREEN', customs_status = 'SPPB_CLEARED', customs_doc_no = COALESCE(NULLIF(customs_doc_no,''), ?), sppb_npe_no = ? WHERE container_number = ?")
            ->execute([$docNo, $clrNo, $cn]);
        $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'SPPB_CLEARED' WHERE container_number = ?")->execute([$cn]);
        $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'CLEARED' WHERE container_origin = ?")->execute([$cn]);
        $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, inspection_required, inspection_notes, clearance_type, clearance_number, status, cleared_at)
            VALUES (?, ?, ?, ?, ?, 'GREEN', 1, 0, ?, ?, ?, 'CLEARED', NOW())
            ON DUPLICATE KEY UPDATE lane = 'GREEN', tax_paid = 1, inspection_required = 0, inspection_notes = VALUES(inspection_notes), clearance_type = VALUES(clearance_type), clearance_number = VALUES(clearance_number), status = 'CLEARED', cleared_at = NOW()")
            ->execute([$cn, $docType, $docNo, $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: $ctr['owner_company'], $note255, $clrType, $clrNo]);
        if ($docType === 'PEB' && !empty($ctr['booking_bl_number'])) {
            $pdo->prepare("UPDATE bookings_bl SET peb_status = 'NPE_ISSUED' WHERE doc_number = ?")->execute([$ctr['booking_bl_number']]);
        }
        cidp_recompute_container_holds($pdo, $cn);
        cidp_record_event($pdo, 'CEISA_AUTO_GREEN_RELEASE', $cn, [
            'flow_type' => $ctr['flow_direction'], 'actor_role' => 'CEISA 4.0 Risk Engine',
            'notes' => "{$clrType} {$clrNo} terbit otomatis Jalur Hijau ({$eval['summary_reason']}).",
        ]);
        return array_merge($eval, [
            'applied'      => true,
            'clearance_no' => $clrNo,
            'message'      => "CEISA 4.0 menetapkan JALUR HIJAU (Skor {$eval['score']}/100) — {$clrType} {$clrNo} otomatis diterbitkan!",
        ]);
    }

    // Jalur Hijau namun menunggu pelunasan pajak MPN PIB (Non-AEO saat baru masuk Gate-In)
    $pdo->prepare("UPDATE containers SET customs_lane = 'GREEN', customs_doc_no = COALESCE(NULLIF(customs_doc_no,''), ?) WHERE container_number = ?")
        ->execute([$docNo, $cn]);
    $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_amount, tax_paid, inspection_required, inspection_notes, clearance_type, status)
        VALUES (?, ?, ?, ?, ?, 'GREEN', 14200000, 0, 0, ?, 'NONE', 'TAX_PENDING')
        ON DUPLICATE KEY UPDATE lane = 'GREEN', inspection_notes = VALUES(inspection_notes)")
        ->execute([$cn, $docType, $docNo, $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: $ctr['owner_company'], $note255]);
    cidp_recompute_container_holds($pdo, $cn);

    return array_merge($eval, [
        'applied' => true,
        'message' => "CEISA 4.0 menetapkan JALUR HIJAU (Skor {$eval['score']}/100) — Menunggu verifikasi billing pajak MPN PIB untuk rilis {$clrType}.",
    ]);
}

/**
 * Menyinkronkan jumlah gerbong terisi (loaded_wagons) dan status rangkaian di tabel `trains`
 * dengan kondisi aktual kontainer berstatus `on_rail` serta `transport_manifests`.
 */
function cidp_sync_train_loads(PDO $pdo): array {
    $res = ['inbound_count' => 0, 'outbound_count' => 0];
    try {
        $rows = $pdo->query("SELECT container_number, flow_direction, size_type FROM containers WHERE status = 'on_rail' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $evNotes = [];
        try {
            $evSt = $pdo->query("SELECT container_number, notes FROM yard_events WHERE event_type = 'RAIL_LOADING' ORDER BY id DESC LIMIT 60");
            foreach ($evSt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                if (!isset($evNotes[$ev['container_number']])) {
                    $evNotes[$ev['container_number']] = (string)($ev['notes'] ?? '');
                }
            }
        } catch (Throwable $e) {}

        $inWagons = 0;
        $outWagons = 0;
        foreach ($rows as $r) {
            $cn = (string)$r['container_number'];
            $note = $evNotes[$cn] ?? '';
            $isIn = (stripos($note, 'KA 2518') !== false || stripos($note, 'Inbound') !== false)
                || (stripos($note, 'KA 2519') === false && strtoupper((string)$r['flow_direction']) === 'IMPORT_FULL');
            if ($isIn) {
                $inWagons++;
            } else {
                $outWagons++;
            }
        }
        $res['inbound_count']  = $inWagons;
        $res['outbound_count'] = $outWagons;

        $inStatus = ($inWagons > 0) ? 'arrived' : 'unloading';
        $pdo->prepare("UPDATE trains SET loaded_wagons = CASE WHEN total_wagons < ? THEN total_wagons ELSE ? END, status = CASE WHEN status = 'departed' THEN status ELSE ? END WHERE train_code LIKE 'KA 2518%'")
            ->execute([$inWagons, $inWagons, $inStatus]);

        // Cek manifest kereta aktif menuju pelabuhan
        $hasActiveRailMnf = false;
        try {
            $hasActiveRailMnf = ((int)$pdo->query("SELECT COUNT(*) FROM transport_manifests WHERE transport_mode = 'RAIL' AND status = 'IN_TRANSIT_TO_PORT'")->fetchColumn()) > 0;
        } catch (Throwable $e) {}

        if ($outWagons > 0) {
            $pdo->prepare("UPDATE trains SET loaded_wagons = CASE WHEN total_wagons < ? THEN total_wagons ELSE ? END, status = 'loading' WHERE train_code LIKE 'KA 2519%'")
                ->execute([$outWagons, $outWagons]);
        } elseif ($hasActiveRailMnf) {
            $pdo->prepare("UPDATE trains SET loaded_wagons = 0, status = 'departed' WHERE train_code LIKE 'KA 2519%'")
                ->execute();
        } else {
            $pdo->prepare("UPDATE trains SET loaded_wagons = 0, status = 'loading' WHERE train_code LIKE 'KA 2519%'")
                ->execute();
        }
    } catch (Throwable $e) {}
    return $res;
}

/**
 * Mode Tabel Fleksibel (On-Demand): Membersihkan slot kalender siklik otomatis (APT-CYC-*)
 * agar operator bebas memilih truk apa saja dari tabel antrean tanpa terkunci hari/jam tertentu.
 */
function cidp_sync_preadvice_appointments(PDO $pdo, int $horizonDays = 5): int {
    try {
        $stmt = $pdo->exec("DELETE FROM truck_appointments WHERE appointment_code LIKE 'APT-CYC-%' AND status = 'BOOKED'");
        return is_int($stmt) ? $stmt : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Pastikan antrean Pre-Gate selalu memiliki sampel lengkap lintas kategori:
 * Gudang CFS (lcl) & Hazard DG (dg) di samping Impor, Ekspor, Empty Return, dan Reefer.
 */
function cidp_ensure_pregate_cargo_variety(PDO $pdo): int {
    $added = 0;
    try {
        $hasLcl = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED' AND LOWER(COALESCE(cargo_type,'')) = 'lcl'")->fetchColumn();
        $hasDg  = (int)$pdo->query("SELECT COUNT(*) FROM preadvice WHERE status = 'SCHEDULED' AND LOWER(COALESCE(cargo_type,'')) = 'dg'")->fetchColumn();

        $samples = [];
        if ($hasLcl === 0) {
            $samples[] = ['PG-CFS01', 'B 9411 CFS', 'Hendro Wibowo',  'PT Mitra LCL Nusantara', 'IMPORT_FULL', 'FULL', 'MSKU441290', '45G1', '40FT HIGH CUBE', 'lcl', 'Maersk Line',           'BL-MAEU-LCL01', 'PT Astra Honda Motor',       'CFS', 'SL-LCL-4401', 18400, 'IN-02'];
            $samples[] = ['PG-CFS02', 'B 9412 CFS', 'Bambang Sutrisno','PT Konsolidasi Jaya',    'IMPORT_FULL', 'FULL', 'ONEU662180', '22G1', '20FT STANDARD',  'lcl', 'Ocean Network Express', 'BL-ONEU-LCL02', 'PT Sharp Electronics ID',    'CFS', 'SL-LCL-4402', 14200, 'IN-03'];
            $samples[] = ['PG-CFS03', 'B 9413 CFS', 'Agus Priyanto',  'PT Ekspor LCL Prima',    'EXPORT_FULL', 'FULL', 'CMAU339810', '45G1', '40FT HIGH CUBE', 'lcl', 'CMA CGM',               'BKG-CMAU-990203','PT Pan Brothers Tbk',        'CFS', 'SL-LCL-4403', 16800, 'IN-02'];
        }
        if ($hasDg === 0) {
            $samples[] = ['PG-DG01',  'B 9661 IMD', 'Dedi Supriadi',  'PT Kimia Trans Aman',    'IMPORT_FULL', 'FULL', 'HLCU772019', '22G1', '20FT STANDARD',  'dg',  'Hapag-Lloyd',           'BL-HLCU-DG01',  'PT Polychem Industri Bekasi','DG',  'SL-DG-7701',  21500, 'IN-06'];
            $samples[] = ['PG-DG02',  'B 9662 IMD', 'Suryadi Putra',  'PT Petrologis Armada',   'EXPORT_FULL', 'FULL', 'MSCU883104', '22G1', '20FT STANDARD',  'dg',  'MSC Mediterranean',     'BKG-MSCU-990202','PT Hankook Tire Cikarang',   'DG',  'SL-DG-7702',  22100, 'IN-06'];
        }
        if (empty($samples)) return 0;

        $insPa = $pdo->prepare("INSERT IGNORE INTO preadvice
            (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
            VALUES (?,?,?,?,'drop_off',?,?,?,?,?,?,?,?,?,?,?,'TRUCK', NOW() + INTERVAL 15 MINUTE, 'SCHEDULED', ?,?,?,?)");
        $insCt = $pdo->prepare("INSERT IGNORE INTO containers
            (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, seal_number, gross_weight_kg, customs_status, customs_doc_type, do_status, block, status, arrival_mode)
            VALUES (?,?,?,?,?,?,?,'FULL','EXPECTED',?,?,?,?, 'PENDING', ?, 'PENDING', 'OUTSIDE', 'expected', 'TRUCK')");
        $insTr = $pdo->prepare("INSERT IGNORE INTO trucks
            (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, weight_gross, gate_lane, status)
            VALUES (?,?,?,?,'drop_off',?,?,?,'IN-01','scheduled')");

        foreach ($samples as $s) {
            [$pg, $pl, $drv, $co, $flow, $load, $b10, $iso, $sz, $cargo, $line, $doc, $party, $blk, $seal, $wt, $lane] = $s;
            $cn = function_exists('iso6346_check_digit') ? ($b10 . iso6346_check_digit($b10)) : ($b10 . '0');
            $insPa->execute([$pg, $pl, $drv, $co, $flow, $load, $cn, $iso, $sz, $cargo, $line, $line, $doc, $party, $blk, $seal, $seal, $wt, $wt]);
            if ($insPa->rowCount() > 0) $added++;
            $cDocType = ($flow === 'EXPORT_FULL') ? 'PEB' : 'PIB';
            $insCt->execute([$cn, $iso, $sz, $cargo, $line, $line, $flow, $doc, $party, $seal, $wt, $cDocType]);
            $miss = ($flow === 'EXPORT_FULL') ? 'drop_export' : 'drop_import';
            $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, weight_gross, gate_lane, status)
                SELECT ?,?,?,?,?,?,?,?,?, 'scheduled' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM trucks WHERE license_plate = ? OR container_number = ?)")
                ->execute([$pl, $drv, $co, $miss, $cn, $blk, 12000 + $wt, $lane, $pl, $cn]);
        }
    } catch (Throwable $e) {}
    return $added;
}

/**
 * Rekomendasi Slot Otomatis Yard Planning (Section 3.1.3 & 3.3.5):
 * - Jalur Merah / Pemeriksaan -> Blok E
 * - Reefer -> Blok REEFER (colokan listrik 380V)
 * - DG -> Blok DG
 * - Kontainer Kosong (EMPTY) -> Blok EMPTY dipisah per Shipping Line & ukuran
 * - Ekspor Isi -> Blok C / D (dekat Siding Kereta Api)
 * - Impor Isi -> Blok A / B (dekat Gate Outbound)
 */
function cidp_recommend_smart_slot(PDO $pdo, array $ctrInfo): array {
    $load   = strtoupper($ctrInfo['load_status'] ?? 'FULL');
    $cargo  = strtolower($ctrInfo['cargo_type'] ?? 'dry');
    $lane   = strtoupper($ctrInfo['customs_lane'] ?? 'GREEN');
    $cStat  = strtoupper($ctrInfo['customs_status'] ?? 'PENDING');
    $flow   = strtoupper($ctrInfo['flow_direction'] ?? 'IMPORT_FULL');
    $line   = $ctrInfo['shipping_line'] ?? 'Maersk Line';
    $size   = strtoupper($ctrInfo['size_type'] ?? '40FT HIGH CUBE');

    $targetBlock = 'A';
    $candidateBays = [1, 2, 3, 4, 5, 6];
    $reason = 'Dekat koridor Gate Outbound untuk minimisasi re-handling impor.';

    if ($load === 'EMPTY' || $cargo === 'empty') {
        $targetBlock = 'EMPTY';
        $cat = cidp_shipping_lines_catalog();
        $candidateBays = $cat[$line]['empty_bays'] ?? [1, 2];
        $is20 = strpos($size, '20') !== false;
        $reason = "Zona Empty terpartisi khusus {$line} (" . ($is20 ? "20'" : "40'/HC") . ") pada Bay " . implode('-', $candidateBays) . ".";
    } elseif ($lane === 'RED' || in_array($cStat, ['RED_LANE_CHECK', 'INSPECTION'], true)) {
        $targetBlock = 'E';
        $candidateBays = [1, 2, 3, 4];
        $reason = 'Jalur Merah Bea Cukai ditempatkan langsung di Blok E dekat Lapangan Pemeriksaan Fisik (Behandle).';
    } elseif ($cargo === 'reefer') {
        $targetBlock = 'REEFER';
        $candidateBays = [1, 2, 3, 4];
        $reason = 'Kontainer berpendingin wajib di Blok REEFER dengan rak colokan listrik 380V & pantauan suhu.';
    } elseif ($cargo === 'dg') {
        $targetBlock = 'DG';
        $candidateBays = [1, 2];
        $reason = 'Kargo berbahaya (IMDG) ditempatkan di zona isolasi Blok DG.';
    } elseif ($cargo === 'lcl') {
        $targetBlock = 'CFS';
        $candidateBays = [1, 2, 3, 4, 5];
        $reason = 'Kargo konsolidasi LCL terdeteksi di Gate -> diarahkan langsung ke Rampa D1–D5 Gudang CFS untuk proses stripping paralel ke rak palet.';
    } elseif ($flow === 'EXPORT_FULL') {
        $targetBlock = 'C';
        $candidateBays = [1, 2, 3, 4, 5, 6];
        $reason = 'Kontainer isi Ekspor ditempatkan di Blok C dekat Siding Kereta Api agar pemuatan cepat sesuai Closing Time.';
    } elseif (!empty($preferredBlock) && in_array(strtoupper($preferredBlock), ['A', 'B', 'C', 'D'], true)) {
        $targetBlock = strtoupper($preferredBlock);
        $candidateBays = [1, 2, 3, 4, 5, 6];
        $reason = ($targetBlock === 'D')
            ? 'Penempatan langsung di Blok D (Buffer Siding KA) hasil bongkar rangkaian kereta api.'
            : "Penempatan otomatis sesuai target Blok {$targetBlock}.";
    } else {
        $targetBlock = 'A';
        $candidateBays = [1, 2, 3, 4, 5, 6];
    }

    // Cari koordinat kosong murni (baik in_yard, in_transit, maupun on_rail yang sudah dipesan tidak boleh direkomendasikan)
    $occStmt = $pdo->prepare("SELECT bay, `row`, tier FROM containers WHERE UPPER(block) = ? AND status IN ('in_yard','in_transit','on_rail') AND bay IS NOT NULL");
    $occStmt->execute([$targetBlock]);
    $occupied = [];
    while ($o = $occStmt->fetch(PDO::FETCH_ASSOC)) {
        $occupied[(int)$o['bay'] . '-' . (int)$o['row'] . '-' . (int)$o['tier']] = true;
    }

    $maxTiers = ($targetBlock === 'CFS') ? 1 : 4;
    $maxRows  = ($targetBlock === 'CFS') ? 2 : 4;
    $rowStart = ($load === 'EMPTY' && strpos($size, '20') !== false) ? 1 : (($load === 'EMPTY') ? 3 : 1);
    for ($tier = 1; $tier <= $maxTiers; $tier++) {
        foreach ($candidateBays as $bay) {
            for ($row = $rowStart; $row <= $maxRows; $row++) {
                if (!isset($occupied["{$bay}-{$row}-{$tier}"])) {
                    return [
                        'ok'     => true,
                        'block'  => $targetBlock,
                        'bay'    => $bay,
                        'row'    => $row,
                        'tier'   => $tier,
                        'code'   => sprintf('%s-B%02d-R%02d-T%02d', $targetBlock, $bay, $row, $tier),
                        'reason' => $reason,
                    ];
                }
            }
        }
    }

    // Cari slot kosong cadangan di bay lain pada blok yang sama (tanpa pernah menyarankan slot terisi!)
    for ($tier = 1; $tier <= $maxTiers; $tier++) {
        for ($bay = 1; $bay <= 10; $bay++) {
            for ($row = 1; $row <= $maxRows; $row++) {
                if (!isset($occupied["{$bay}-{$row}-{$tier}"])) {
                    return [
                        'ok'     => true,
                        'block'  => $targetBlock,
                        'bay'    => $bay,
                        'row'    => $row,
                        'tier'   => $tier,
                        'code'   => sprintf('%s-B%02d-R%02d-T%02d', $targetBlock, $bay, $row, $tier),
                        'reason' => $reason . ' (slot cadangan kosong pada blok yang sama)',
                    ];
                }
            }
        }
    }

    return ['ok' => false, 'block' => $targetBlock, 'bay' => 0, 'row' => 0, 'tier' => 0, 'code' => '', 'reason' => "Seluruh slot di Blok {$targetBlock} terisi penuh."];
}

/**
 * Matching Otomatis Street Turn (Section 3.3.7 & 3.5):
 * Begitu kontainer kosong berstatus AVAILABLE, cek apakah ada Booking Ekspor aktif
 * dengan Shipping Line dan ukuran/tipe yang cocok untuk diusulkan sebagai Street Turn!
 */
function cidp_auto_match_street_turns(PDO $pdo, ?string $specificCtr = null): int {
    $sql = "SELECT * FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE' AND empty_grade = 'CLEAN_AVAILABLE'";
    $params = [];
    if ($specificCtr) {
        $sql .= " AND container_number = ?";
        $params[] = $specificCtr;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $availList = $st->fetchAll(PDO::FETCH_ASSOC);

    $created = 0;
    foreach ($availList as $ctr) {
        $cn = $ctr['container_number'];
        // Cek apakah sudah punya kandidat aktif
        $chk = $pdo->prepare("SELECT COUNT(*) FROM street_turns WHERE container_number = ? AND status IN ('CANDIDATE','APPROVED_RESERVED')");
        $chk->execute([$cn]);
        if ((int)$chk->fetchColumn() > 0) {
            continue;
        }

        // Cari booking ekspor yang cocok (Shipping Line sama + ukuran kompatibel)
        $is20 = strpos(strtoupper((string)$ctr['size_type']), '20') !== false;
        $sizePattern = $is20 ? '%20%' : '%40%';
        $bkSt = $pdo->prepare("SELECT * FROM bookings_bl WHERE doc_type = 'EXPORT_BOOKING' AND status IN ('OPEN','ACTIVE') AND shipping_line = ? AND UPPER(size_type) LIKE ? ORDER BY COALESCE(closing_time, '2099-12-31') ASC LIMIT 1");
        $bkSt->execute([$ctr['shipping_line'], $sizePattern]);
        $bk = $bkSt->fetch(PDO::FETCH_ASSOC);
        if ($bk) {
            $stNo = 'ST-' . date('ymd') . '-' . strtoupper(substr(md5($cn . $bk['doc_number']), 0, 4));
            $pdo->prepare("INSERT IGNORE INTO street_turns
                (st_number, container_number, shipping_line, size_type, from_import_bl, from_consignee, to_export_booking, to_shipper, distance_km, inspection_passed, line_approval, saved_cost_idr, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 11.8, 1, 'PENDING', 1450000.00, 'CANDIDATE', NOW())")
                ->execute([
                    $stNo, $cn, $ctr['shipping_line'], $ctr['size_type'] ?: '40FT HIGH CUBE',
                    $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: 'Consignee Impor',
                    $bk['doc_number'], $bk['shipper_consignee'],
                ]);
            $created++;
        }
    }
    return $created;
}

/**
 * Hitung KPI Umum, KPI Empty Container (Section 10) & Alert Otomatis Aturan Bisnis (Section 6)
 */
function cidp_compute_dryport_kpis_and_alerts(PDO $pdo): array {
    $kpis = [
        // KPI Umum
        'avg_dwell_days'        => 0.0,
        'avg_turnaround_min'    => 18.5,
        'yard_occupancy_pct'    => 0.0,
        'in_yard_full'          => 0,
        'in_yard_empty'         => 0,
        'in_yard_total'         => 0,
        'modal_share_rail_pct'  => 0.0,
        'modal_share_truck_pct' => 0.0,
        'rolled_rate_pct'       => 0.0,
        'at_risk_closing_cnt'   => 0,
        'total_revenue_billed'  => 0.0,
        'total_revenue_paid'    => 0.0,
        // KPI Empty Container
        'empty_available'       => 0,
        'empty_reserved'        => 0,
        'empty_repair_cleaning' => 0,
        'empty_dwell_days'      => 0.0,
        'street_turn_rate_pct'  => 0.0,
        'street_turn_saved_idr' => 0.0,
        'empty_trip_ratio_pct'  => 0.0,
        'damage_rate_pct'       => 0.0,
        'avg_repair_hours'      => 0.0,
        'import_export_ratio'   => '1.0 : 1.0',
    ];
    $alerts = [];
    $stockByLine = [];

    try {
        $kpis['in_yard_full']  = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND load_status = 'FULL'")->fetchColumn();
        $kpis['in_yard_empty'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'in_yard' AND load_status = 'EMPTY'")->fetchColumn();
        $kpis['in_yard_total'] = $kpis['in_yard_full'] + $kpis['in_yard_empty'];
        // Kapasitas efektif blok simulasi 240 slot aktif (35 Ha skala matriks)
        $kpis['yard_occupancy_pct'] = min(100.0, round(($kpis['in_yard_total'] / 120.0) * 100, 1));

        $dwellFull = $pdo->query("SELECT AVG(TIMESTAMPDIFF(HOUR, gate_in_time, COALESCE(gate_out_time, NOW())) / 24.0) FROM containers WHERE gate_in_time IS NOT NULL AND load_status = 'FULL'")->fetchColumn();
        $kpis['avg_dwell_days'] = round(max(0.4, (float)$dwellFull), 1);

        $dwellEmp = $pdo->query("SELECT AVG(TIMESTAMPDIFF(HOUR, gate_in_time, COALESCE(gate_out_time, NOW())) / 24.0) FROM containers WHERE gate_in_time IS NOT NULL AND load_status = 'EMPTY'")->fetchColumn();
        $kpis['empty_dwell_days'] = round(max(0.3, (float)$dwellEmp), 1);

        $tat = $pdo->query("SELECT AVG(TIMESTAMPDIFF(MINUTE, gate_in_time, gate_out_time)) FROM trucks WHERE gate_in_time IS NOT NULL AND gate_out_time IS NOT NULL AND TIMESTAMPDIFF(MINUTE, gate_in_time, gate_out_time) BETWEEN 5 AND 180")->fetchColumn();
        if ($tat !== null && (float)$tat > 0) {
            $kpis['avg_turnaround_min'] = round((float)$tat, 1);
        }

        // Modal share (Kereta vs Truk)
        $railCnt  = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE arrival_mode = 'RAIL' OR departure_mode = 'RAIL' OR status = 'on_rail'")->fetchColumn();
        $truckCnt = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status <> 'expected' AND COALESCE(arrival_mode,'TRUCK') = 'TRUCK' AND COALESCE(departure_mode,'') <> 'RAIL'")->fetchColumn();
        $totMode  = max(1, $railCnt + $truckCnt);
        $kpis['modal_share_rail_pct']  = round(($railCnt / $totMode) * 100, 1);
        $kpis['modal_share_truck_pct'] = round(100.0 - $kpis['modal_share_rail_pct'], 1);

        // Rolled container rate & Closing time risk
        $totExpBk = max(1, (int)$pdo->query("SELECT COUNT(*) FROM bookings_bl WHERE doc_type = 'EXPORT_BOOKING'")->fetchColumn());
        $rolledBk = (int)$pdo->query("SELECT COUNT(*) FROM bookings_bl WHERE doc_type = 'EXPORT_BOOKING' AND status = 'ROLLED'")->fetchColumn();
        $kpis['rolled_rate_pct'] = round(($rolledBk / $totExpBk) * 100, 1);

        // Billing totals
        $kpis['total_revenue_billed'] = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices")->fetchColumn();
        $kpis['total_revenue_paid']   = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM billing_invoices WHERE payment_status = 'PAID'")->fetchColumn();

        // Empty breakdown
        $kpis['empty_available']       = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE'")->fetchColumn();
        $kpis['empty_reserved']        = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'RESERVED'")->fetchColumn();
        $kpis['empty_repair_cleaning'] = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state IN ('CLEANING','REPAIR','DAMAGED_HOLD','INSPECTION')")->fetchColumn();

        // Street Turn Rate
        $totEmpRet = max(1, (int)$pdo->query("SELECT COUNT(*) FROM return_instructions")->fetchColumn());
        $stApproved = (int)$pdo->query("SELECT COUNT(*) FROM street_turns WHERE status IN ('APPROVED_RESERVED','DISPATCHED_TO_SHIPPER')")->fetchColumn();
        $kpis['street_turn_rate_pct']  = round(($stApproved / $totEmpRet) * 100, 1);
        $kpis['street_turn_saved_idr'] = (float)$pdo->query("SELECT COALESCE(SUM(saved_cost_idr),0) FROM street_turns WHERE status IN ('APPROVED_RESERVED','DISPATCHED_TO_SHIPPER')")->fetchColumn();

        // Empty Trip Ratio & Damage Rate
        $totEir = max(1, (int)$pdo->query("SELECT COUNT(*) FROM gate_eir")->fetchColumn());
        $empEir = (int)$pdo->query("SELECT COUNT(*) FROM gate_eir WHERE load_status = 'EMPTY'")->fetchColumn();
        $kpis['empty_trip_ratio_pct'] = round(($empEir / $totEir) * 100, 1);

        $empInEir = max(1, (int)$pdo->query("SELECT COUNT(*) FROM gate_eir WHERE load_status = 'EMPTY' AND direction = 'IN'")->fetchColumn());
        $dmgEir   = (int)$pdo->query("SELECT COUNT(*) FROM gate_eir WHERE load_status = 'EMPTY' AND direction = 'IN' AND classification_result IN ('NEEDS_REPAIR','DAMAGED_HOLD')")->fetchColumn();
        $kpis['damage_rate_pct'] = round(($dmgEir / $empInEir) * 100, 1);

        $repHrs = $pdo->query("SELECT AVG(TIMESTAMPDIFF(HOUR, started_at, COALESCE(completed_at, NOW()))) FROM repair_orders")->fetchColumn();
        $kpis['avg_repair_hours'] = round(max(2.0, (float)$repHrs), 1);

        $impCnt = max(1, (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE flow_direction = 'IMPORT_FULL'")->fetchColumn());
        $expCnt = max(1, (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE flow_direction = 'EXPORT_FULL'")->fetchColumn());
        $kpis['import_export_ratio'] = round($impCnt / $expCnt, 2) . ' : 1';

        // ALERT 1: Closing Time Kapal Mendekat (< 36 jam) tapi belum dimuat ke kereta/truk (Risiko Rolled!)
        $riskStmt = $pdo->query("SELECT container_number, booking_bl_number, vessel_voyage, vessel_closing_time, TIMESTAMPDIFF(HOUR, NOW(), vessel_closing_time) AS hrs_left
            FROM containers
            WHERE flow_direction = 'EXPORT_FULL' AND status IN ('expected','in_transit','in_yard')
              AND vessel_closing_time IS NOT NULL AND TIMESTAMPDIFF(HOUR, NOW(), vessel_closing_time) <= 36
            ORDER BY vessel_closing_time ASC");
        $riskRows = $riskStmt->fetchAll(PDO::FETCH_ASSOC);
        $kpis['at_risk_closing_cnt'] = count($riskRows);
        foreach ($riskRows as $rk) {
            $hrs = (int)$rk['hrs_left'];
            $alerts[] = [
                'severity' => $hrs <= 12 ? 'critical' : 'warning',
                'type'     => 'CLOSING_TIME_RISK',
                'title'    => "Risiko Rolled Ekspor: {$rk['container_number']} (Closing " . ($hrs >= 0 ? "{$hrs} jam lagi" : "Terlewat") . ")",
                'detail'   => "Booking {$rk['booking_bl_number']} • Kapal {$rk['vessel_voyage']}. Segera prioritaskan NPE & muat ke Manifest Kereta/Truk.",
                'href'     => 'dashboard.php?page=intermodal',
                'cta'      => 'Jadwalkan Angkut',
            ];
        }

        // ALERT 2: Free Time Penumpukan / Detention Hampir Habis (>= Free - 1 hari)
        $ftStmt = $pdo->query("SELECT container_number, consignee_shipper, free_time_days, TIMESTAMPDIFF(DAY, gate_in_time, NOW()) AS used_days
            FROM containers
            WHERE status = 'in_yard' AND load_status = 'FULL' AND gate_in_time IS NOT NULL
              AND TIMESTAMPDIFF(DAY, gate_in_time, NOW()) >= (COALESCE(free_time_days, 5) - 1)
            LIMIT 4");
        foreach ($ftStmt->fetchAll(PDO::FETCH_ASSOC) as $ft) {
            $over = (int)$ft['used_days'] - (int)$ft['free_time_days'];
            $alerts[] = [
                'severity' => $over > 0 ? 'critical' : 'warning',
                'type'     => 'FREE_TIME_ALERT',
                'title'    => $over > 0
                    ? "Lewat Free Time (+{$over} Hari Demurrage): {$ft['container_number']}"
                    : "Free Time Hampir Habis (H-1): {$ft['container_number']}",
                'detail'   => "Pemilik: {$ft['consignee_shipper']} • Dwell {$ft['used_days']}/{$ft['free_time_days']} hari.",
                'href'     => 'dashboard.php?page=billing',
                'cta'      => 'Cek Tagihan',
            ];
        }

        // ALERT 3: Stok Empty per Shipping Line (< Min atau > Max) -> Trigger Reposisi!
        $quotas = $pdo->query("SELECT * FROM empty_stock_quotas ORDER BY shipping_line, size_group")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($quotas as $q) {
            $ln = $q['shipping_line'];
            $sz = $q['size_group'];
            $szCond = ($sz === '20FT')
                ? "UPPER(size_type) LIKE '%20%' AND LOWER(cargo_type) <> 'reefer'"
                : (($sz === 'REEFER') ? "LOWER(cargo_type) = 'reefer'" : "UPPER(size_type) LIKE '%40%' AND LOWER(cargo_type) <> 'reefer'");

            $cntSt = $pdo->prepare("SELECT
                SUM(CASE WHEN lifecycle_state = 'AVAILABLE' THEN 1 ELSE 0 END) AS avail_cnt,
                SUM(CASE WHEN lifecycle_state = 'RESERVED' THEN 1 ELSE 0 END) AS res_cnt,
                SUM(CASE WHEN lifecycle_state IN ('CLEANING','REPAIR','DAMAGED_HOLD','INSPECTION') THEN 1 ELSE 0 END) AS rep_cnt,
                COUNT(*) AS total_cnt
                FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND shipping_line = ? AND {$szCond}");
            $cntSt->execute([$ln]);
            $cRow = $cntSt->fetch(PDO::FETCH_ASSOC);
            $avail = (int)($cRow['avail_cnt'] ?? 0);
            $tot   = (int)($cRow['total_cnt'] ?? 0);

            $statusQuota = 'NORMAL';
            if ($avail < (int)$q['min_stock']) {
                $statusQuota = 'BELOW_MIN';
                if ($sz === '40FT') {
                    $alerts[] = [
                        'severity' => 'warning',
                        'type'     => 'EMPTY_BELOW_MIN',
                        'title'    => "Stok Empty {$ln} ({$sz}) di Bawah Minimum ({$avail}/{$q['min_stock']})",
                        'detail'   => 'Ajukan permintaan pasokan reposisi empty dari pelabuhan/depo ke Shipping Line.',
                        'href'     => 'dashboard.php?page=empty_depot&tab=reposition',
                        'cta'      => 'Minta Pasokan',
                    ];
                }
            } elseif ($tot > (int)$q['max_stock']) {
                $statusQuota = 'ABOVE_MAX';
                $alerts[] = [
                    'severity' => 'info',
                    'type'     => 'EMPTY_ABOVE_MAX',
                    'title'    => "Surplus Stok Empty {$ln} ({$sz}) Melebihi Maksimum ({$tot}/{$q['max_stock']})",
                    'detail'   => 'Jadwalkan Reposisi Outbound via kereta/truk ke Pelabuhan Tanjung Priok.',
                    'href'     => 'dashboard.php?page=empty_depot&tab=reposition',
                    'cta'      => 'Reposisi Keluar',
                ];
            }

            $stockByLine[] = [
                'shipping_line' => $ln,
                'size_group'    => $sz,
                'available'     => $avail,
                'reserved'      => (int)($cRow['res_cnt'] ?? 0),
                'repair'        => (int)($cRow['rep_cnt'] ?? 0),
                'total'         => $tot,
                'min_stock'     => (int)$q['min_stock'],
                'max_stock'     => (int)$q['max_stock'],
                'quota_status'  => $statusQuota,
            ];
        }
    } catch (Throwable $e) {}

    return [
        'kpis'          => $kpis,
        'alerts'        => $alerts,
        'stock_by_line' => $stockByLine,
    ];
}

/**
 * CLOSED-LOOP RECYCLING (SIKLUS BERULANG OTOMATIS TANPA HABIS):
 * Mengembalikan kontainer yang selesai keluar terminal ke tahap Pre-Gate alur berikutnya:
 * - IMPORT_GATE_OUT        -> setelah unstuffing di pabrik consignee, kembali antre di Pre-Gate sebagai 3.3 EMPTY_RETURN!
 * - EMPTY_GATE_OUT         -> setelah stuffing di pabrik shipper, kembali antre di Pre-Gate sebagai 3.2 EXPORT_FULL (+Seal & VGM)!
 * - PORT_GATE_IN_CONFIRMED -> setelah tiba di pelabuhan laut, berputar kembali ke Pre-Gate sebagai 3.1 IMPORT_FULL pelayaran berikutnya!
 */
function cidp_recycle_container_next_cycle(PDO $pdo, array $ctr, string $exitStage): string {
    $cn   = $ctr['container_number'];
    $line = $ctr['shipping_line'] ?: 'Maersk Line';
    $size = $ctr['size_type'] ?: '40FT HIGH CUBE';
    $iso  = $ctr['iso_code'] ?: '45G1';
    $plate = sprintf('B %d %s', rand(9001, 9899), ['UIX','KFA','CKR','BKS','TRB'][rand(0, 4)]);
    $pgCode = 'PG-CYC-' . substr(md5($cn . microtime(true)), 0, 6);

    if ($exitStage === 'IMPORT_GATE_OUT') {
        // Selesai Impor Isi -> Unstuffing di gudang Consignee -> Berputar jadi Pre-Gate EMPTY_RETURN (3.3)
        $retNo = 'RET-CYC-' . substr($cn, -5) . '-' . rand(10, 99);
        $cons  = $ctr['consignee_shipper'] ?: 'Consignee Cikarang';
        $pdo->prepare("INSERT INTO return_instructions
            (instruction_no, container_number, bl_number, shipping_line, consignee, size_type, allowed_return_location, free_detention_days, detention_start_at, return_deadline, status)
            VALUES (?, ?, ?, ?, ?, ?, 'CIDP_DRY_PORT', 5, NOW(), CURDATE() + INTERVAL 5 DAY, 'ACTIVE')")
            ->execute([$retNo, $cn, $ctr['booking_bl_number'], $line, $cons, $size]);

        $pdo->prepare("INSERT INTO preadvice
            (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, target_block, arrival_mode, eta, status, declared_weight_kg, actual_weight_kg)
            VALUES (?, ?, 'Sopir Pengembalian Kosong', 'PT Mitra Trucking', 'drop_off', 'EMPTY_RETURN', 'EMPTY', ?, ?, ?, 'empty', ?, ?, ?, ?, 'EMPTY', 'TRUCK', NOW() + INTERVAL 45 MINUTE, 'SCHEDULED', 3800, 3800)")
            ->execute([$pgCode, $plate, $cn, $iso, $size, $line, $line, $ctr['booking_bl_number'], $cons]);

        $pdo->prepare("UPDATE containers
            SET status = 'expected', block = 'OUTSIDE', bay = NULL, `row` = NULL, tier = NULL,
                flow_direction = 'EMPTY_RETURN', load_status = 'EMPTY', lifecycle_state = 'EXPECTED',
                cargo_type = 'empty', seal_number = NULL, gross_weight_kg = 3800,
                customs_status = 'SPPB_CLEARED', customs_doc_type = 'NONE', do_status = 'NOT_REQUIRED',
                empty_grade = 'NONE', hold_flags = NULL, detention_start_at = NOW()
            WHERE container_number = ?")->execute([$cn]);

        return "Siklus Berulang: Setelah unstuffing di pabrik, {$cn} otomatis masuk kembali ke antrean Pre-Gate sebagai EMPTY RETURN ({$retNo}).";
    }

    if ($exitStage === 'EMPTY_GATE_OUT') {
        // Selesai Empty Release / Street Turn -> Stuffing di pabrik Shipper -> Berputar jadi Pre-Gate EXPORT_FULL (3.2)
        $bkgNo = $ctr['booking_bl_number'] && strpos($ctr['booking_bl_number'], 'BKG-') === 0
            ? $ctr['booking_bl_number']
            : ('BKG-CYC-' . strtoupper(substr(md5($cn . time()), 0, 5)));
        $shipper = $ctr['consignee_shipper'] ?: 'PT Eksportir Industri Jawa Barat';
        $closeAt = date('Y-m-d H:i:s', strtotime('+28 hours'));
        $newSeal = 'SL-EXP-' . rand(10000, 99999);
        $newVgm  = strpos(strtoupper($size), '20') !== false ? 21800 : 26900;

        $pdo->prepare("INSERT IGNORE INTO bookings_bl
            (doc_number, doc_type, shipping_line, shipper_consignee, vessel_name, voyage_no, pol_pod, size_type, cargo_type, qty_containers, closing_time, vgm_verified, peb_status, status)
            VALUES (?, 'EXPORT_BOOKING', ?, ?, 'MV Nusantara Express', '802N', 'CIDP -> Priok -> Singapore', ?, 'dry', 1, ?, 1, 'PEB_SUBMITTED', 'ACTIVE')")
            ->execute([$bkgNo, $line, $shipper, $size, $closeAt]);

        $pdo->prepare("INSERT INTO preadvice
            (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, vessel_voyage, closing_time, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
            VALUES (?, ?, 'Sopir Muatan Ekspor', 'PT Haulage Ekspor', 'drop_off', 'EXPORT_FULL', 'FULL', ?, ?, ?, 'dry', ?, ?, ?, ?, 'MV Nusantara Express 802N', ?, 'C', 'TRUCK', NOW() + INTERVAL 60 MINUTE, 'SCHEDULED', ?, ?, ?, ?)")
            ->execute([$pgCode, $plate, $cn, $iso, $size, $line, $line, $bkgNo, $shipper, $closeAt, $newSeal, $newSeal, $newVgm, $newVgm]);

        $pdo->prepare("UPDATE containers
            SET status = 'expected', block = 'OUTSIDE', bay = NULL, `row` = NULL, tier = NULL,
                flow_direction = 'EXPORT_FULL', load_status = 'FULL', lifecycle_state = 'EXPECTED',
                cargo_type = 'dry', booking_bl_number = ?, consignee_shipper = ?,
                vessel_voyage = 'MV Nusantara Express 802N', vessel_closing_time = ?,
                seal_number = ?, gross_weight_kg = ?, customs_status = 'PENDING',
                customs_doc_type = 'PEB', sppb_npe_no = NULL, do_status = 'NOT_REQUIRED',
                empty_grade = 'NONE', hold_flags = NULL, detention_start_at = NOW()
            WHERE container_number = ?")->execute([$bkgNo, $shipper, $closeAt, $newSeal, $newVgm, $cn]);

        return "Siklus Berulang: Setelah stuffing & pasang segel ({$newSeal}) di pabrik Shipper, {$cn} otomatis masuk kembali ke Pre-Gate sebagai EKSPOR ISI ({$bkgNo}).";
    }

    // PORT_GATE_IN_CONFIRMED -> Tiba di pelabuhan laut -> Berputar kembali jadi Pre-Gate IMPORT_FULL (3.1)
    $blNo = 'BL-CYC-' . strtoupper(substr(md5($cn . time()), 0, 6));
    $cons = 'PT Manufaktur Kawasan Cikarang';
    $seal = 'SL-IMP-' . rand(10000, 99999);
    $vgm  = strpos(strtoupper($size), '20') !== false ? 20900 : 27200;
    $arrMode = (rand(0, 1) === 1) ? 'RAIL' : 'TRUCK';

    $pdo->prepare("INSERT IGNORE INTO bookings_bl
        (doc_number, doc_type, shipping_line, shipper_consignee, vessel_name, voyage_no, pol_pod, size_type, cargo_type, qty_containers, vgm_verified, status)
        VALUES (?, 'IMPORT_BL', ?, ?, 'MV Pacific Feeder', '305S', 'Port Klang -> Priok -> CIDP', ?, 'dry', 1, 1, 'ACTIVE')")
        ->execute([$blNo, $line, $cons, $size]);

    $pdo->prepare("INSERT INTO preadvice
        (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, vessel_voyage, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
        VALUES (?, ?, 'Masinis / Sopir Inbound', 'PT Intermodal Line', 'drop_off', 'IMPORT_FULL', 'FULL', ?, ?, ?, 'dry', ?, ?, ?, ?, 'MV Pacific Feeder 305S', 'A', ?, NOW() + INTERVAL 90 MINUTE, 'SCHEDULED', ?, ?, ?, ?)")
        ->execute([$pgCode, $plate, $cn, $iso, $size, $line, $line, $blNo, $cons, $arrMode, $seal, $seal, $vgm, $vgm]);

    $pdo->prepare("UPDATE containers
        SET status = 'expected', block = 'OUTSIDE', bay = NULL, `row` = NULL, tier = NULL,
            flow_direction = 'IMPORT_FULL', load_status = 'FULL', lifecycle_state = 'EXPECTED',
            cargo_type = 'dry', booking_bl_number = ?, consignee_shipper = ?,
            vessel_voyage = 'MV Pacific Feeder 305S', vessel_closing_time = NULL,
            seal_number = ?, gross_weight_kg = ?, customs_status = 'PENDING',
            customs_doc_type = 'PIB', sppb_npe_no = NULL, do_status = 'PENDING',
            empty_grade = 'NONE', hold_flags = NULL, port_gate_in_at = NOW(), arrival_mode = ?
        WHERE container_number = ?")->execute([$blNo, $cons, $seal, $vgm, $arrMode, $cn]);

    return "Siklus Berulang: Setelah Gate-In Pelabuhan selesai, {$cn} otomatis terjadwal kembali pada Pre-Advice IMPOR ISI berikutnya ({$blNo}).";
}

/**
 * Seed ekosistem 135 Kontainer (Pre-Gate >100 + Stok Empty Depot) untuk 5 Alur Operasional Dry Port Intermodal:
 * - Jika $withActiveOperations = true: 112 Kontainer Pre-Gate + 23 Kontainer Aktif di Yard & Depot Empty (Total 135 Kontainer)
 * - Jika $withActiveOperations = false: 135 Kontainer seluruhnya di tahap Pre-Gate (0 di dalam terminal)
 */
function cidp_seed_intermodal_5flows(PDO $pdo, bool $withActiveOperations = true): array {
    if (function_exists('cidp_ensure_gate_schema')) {
        cidp_ensure_gate_schema($pdo);
    }

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $tablesToClear = [
        'yard_events', 'billing_invoices', 'cfs_pallets', 'cfs_jobs', 'reefer_telemetry',
        'trains', 'integration_dlq', 'processed_events', 'preadvice', 'trucks', 'containers',
        'bookings_bl', 'customs_docs', 'delivery_orders', 'truck_appointments', 'gate_eir',
        'work_orders', 'transport_manifests', 'return_instructions', 'release_orders',
        'repair_orders', 'street_turns', 'reposition_orders'
    ];
    foreach ($tablesToClear as $tbl) {
        try { $pdo->exec("DELETE FROM `{$tbl}`"); } catch (Throwable $e) {}
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    try {
        $pdo->exec("UPDATE equipment SET status='idle', current_container=NULL, hours_today=0.0, last_updated=NOW()");
        if (function_exists('cfs_ensure_master_lokasi_grid')) {
            cfs_ensure_master_lokasi_grid($pdo);
            $pdo->exec("UPDATE master_lokasi SET status='kosong', pallet_sscc=NULL, commodity_name=NULL");
        }
    } catch (Throwable $e) {}

    $pdo->beginTransaction();

    // 1. Kereta Intermodal terjadwal di Siding KA
    $pdo->prepare("INSERT INTO trains (train_code, origin, destination, total_wagons, loaded_wagons, status, arrival_time, departure_time) VALUES
        ('KA 2518', 'Pelabuhan Tanjung Priok (Pasoso)', 'CIDP Cikarang Dry Port', 30, ?, ?, NOW() - INTERVAL 3 HOUR, NULL),
        ('KA 2519', 'CIDP Cikarang Dry Port', 'Pelabuhan Tanjung Priok (Pasoso)', 30, ?, ?, NOW() - INTERVAL 1 HOUR, NOW() + INTERVAL 5 HOUR)")
        ->execute([
            $withActiveOperations ? 6 : 0,
            $withActiveOperations ? 'arrived' : 'scheduled',
            $withActiveOperations ? 4 : 0,
            $withActiveOperations ? 'loading' : 'scheduled',
        ]);

    $linesList = [
        ['Maersk Line',           'MAEU', [1, 2]],
        ['MSC Mediterranean',     'MSCU', [3, 4]],
        ['CMA CGM',               'CMAU', [5, 6]],
        ['Ocean Network Express', 'ONEU', [7, 8]],
        ['Hapag-Lloyd',           'HLCU', [9, 10]],
        ['Samudera Indonesia',    'TGHU', [11, 12]],
    ];
    $consignees = [
        'PT Astra Komponen Cikarang', 'PT Indofood Cold Chain', 'PT Polychem Industri Bekasi',
        'PT Elektronik Nusantara', 'PT Unilever Cikarang', 'PT Kalbe Farma Bekasi',
        'PT Bridgestone Karawang', 'PT Yamaha Motor Mfg', 'PT Epson Indonesia', 'PT Denso Cikarang'
    ];
    $shippers = [
        'PT Mayora Ekspor Global', 'PT Garudafood Ekspor', 'PT Tekstil Karawang Jaya',
        'PT Pou Yuen Indonesia', 'PT Mulia Ceramics', 'PT Kao Indonesia', 'PT Hankook Tire Cikarang'
    ];
    $drivers = [
        'Rahmat Hidayat','Slamet Riyadi','Joko Susilo','Anton Wijaya','Bambang Hermawan',
        'Dedi Kurniawan','Wahyu Pratama','Fajar Nugroho','Gunawan Saputra','Hendra Setiawan',
        'Irwan Maulana','Yusuf Hakim','Taufik Hidayat','Bambang Supriyadi','Agus Salim'
    ];
    $truckCos = [
        'PT Samudera Trucking', 'PT Cikarang Haulage', 'PT Bekasi Trans Logistik',
        'PT Jababeka Angkut', 'PT Mitra Kontainer Nusantara'
    ];

    // 2. Seed Master B/L Impor & Booking Ekspor Utama (+Closing Time)
    $insBk = $pdo->prepare("INSERT IGNORE INTO bookings_bl (doc_number, doc_type, shipping_line, shipper_consignee, vessel_name, voyage_no, pol_pod, size_type, cargo_type, qty_containers, closing_time, vgm_verified, peb_status, status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $coreBookings = [
        ['BL-MAEU-880101', 'IMPORT_BL',      'Maersk Line',           'PT Astra Komponen Cikarang',  'Maersk Semarang',   '412S', 'Singapore -> Priok -> CIDP', '40FT HIGH CUBE',        'dry',    6, null, 1, 'NONE',         'ACTIVE'],
        ['BL-MSCU-880102', 'IMPORT_BL',      'MSC Mediterranean',     'PT Indofood Cold Chain',      'MSC Aurelia',       '209E', 'Busan -> Priok -> CIDP',     '40FT HIGH CUBE REEFER', 'reefer', 4, null, 1, 'NONE',         'ACTIVE'],
        ['BL-CMAU-880103', 'IMPORT_BL',      'CMA CGM',               'PT Polychem Industri Bekasi', 'CMA CGM Mekong',    '114W', 'Shanghai -> Priok -> CIDP',  '40FT HIGH CUBE',        'dry',    6, null, 1, 'NONE',         'ACTIVE'],
        ['BL-ONEU-880104', 'IMPORT_BL',      'Ocean Network Express', 'PT Elektronik Nusantara',     'ONE Commitment',    '088N', 'Tokyo -> Priok -> CIDP',     '20FT STANDARD',         'dry',    6, null, 1, 'NONE',         'ACTIVE'],
        ['BKG-MAEU-990201','EXPORT_BOOKING', 'Maersk Line',           'PT Mayora Ekspor Global',     'Maersk Pelepas',    '501N', 'CIDP -> Priok -> Rotterdam', '40FT HIGH CUBE',        'dry',    6, date('Y-m-d H:i:s', strtotime('+18 hours')), 1, 'NPE_ISSUED',    'ACTIVE'],
        ['BKG-MSCU-990202','EXPORT_BOOKING', 'MSC Mediterranean',     'PT Garudafood Ekspor',        'MSC Valencia',      '318W', 'CIDP -> Priok -> Los Angeles','40FT HIGH CUBE',       'dry',    6, date('Y-m-d H:i:s', strtotime('+42 hours')), 1, 'PEB_SUBMITTED', 'ACTIVE'],
        ['BKG-CMAU-990203','EXPORT_BOOKING', 'CMA CGM',               'PT Tekstil Karawang Jaya',    'CMA CGM Tigris',    '702E', 'CIDP -> Priok -> Jebel Ali', '20FT STANDARD',         'dry',    6, date('Y-m-d H:i:s', strtotime('+11 hours')), 1, 'PEB_SUBMITTED', 'ACTIVE'],
        ['BKG-ONEU-990204','EXPORT_BOOKING', 'Ocean Network Express', 'PT Pou Yuen Indonesia',       'ONE Apus',          '604N', 'CIDP -> Priok -> Yokohama',  '40FT HIGH CUBE',        'dry',    5, date('Y-m-d H:i:s', strtotime('+28 hours')), 1, 'PEB_SUBMITTED', 'ACTIVE'],
        ['BKG-HLCU-990205','EXPORT_BOOKING', 'Hapag-Lloyd',           'PT Hankook Tire Cikarang',    'Berlin Express',    '212W', 'CIDP -> Priok -> Hamburg',   '40FT HIGH CUBE',        'dry',    5, date('Y-m-d H:i:s', strtotime('+54 hours')), 1, 'PEB_SUBMITTED', 'ACTIVE'],
        ['BKG-TGHU-990206','EXPORT_BOOKING', 'Samudera Indonesia',    'PT Kao Indonesia',            'Sinar Sangir',      '109S', 'CIDP -> Priok -> Singapore', '20FT STANDARD',         'dry',    5, date('Y-m-d H:i:s', strtotime('+34 hours')), 1, 'PEB_SUBMITTED', 'ACTIVE'],
    ];
    foreach ($coreBookings as $cb) { $insBk->execute($cb); }

    // 3. Seed Empty Release Orders untuk seluruh 6 Shipping Line (Alur 3.4)
    $insRo = $pdo->prepare("INSERT INTO release_orders (ro_number, booking_number, shipping_line, shipper, size_type, cargo_type, qty_requested, qty_allocated, allocated_containers_csv, allocation_strategy, pickup_deadline, status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    $relOrders = [
        ['RO-MAEU-501', 'BKG-MAEU-990201', 'Maersk Line',           'PT Mayora Ekspor Global',  '40FT HIGH CUBE', 'dry', 3, $withActiveOperations ? 1 : 0, $withActiveOperations ? 'MAEU7056789' : null, 'FIFO',           date('Y-m-d', strtotime('+3 days')), 'OPEN'],
        ['RO-MSCU-502', 'BKG-MSCU-990202', 'MSC Mediterranean',     'PT Garudafood Ekspor',     '40FT HIGH CUBE', 'dry', 3, 0, null, 'FIFO',           date('Y-m-d', strtotime('+4 days')), 'OPEN'],
        ['RO-CMAU-503', 'BKG-CMAU-990203', 'CMA CGM',               'PT Tekstil Karawang Jaya', '20FT STANDARD',  'dry', 2, 0, null, 'BEST_CONDITION', date('Y-m-d', strtotime('+2 days')), 'OPEN'],
        ['RO-ONEU-504', 'BKG-ONEU-990204', 'Ocean Network Express', 'PT Pou Yuen Indonesia',    '40FT HIGH CUBE', 'dry', 2, 0, null, 'FIFO',           date('Y-m-d', strtotime('+3 days')), 'OPEN'],
        ['RO-HLCU-505', 'BKG-HLCU-990205', 'Hapag-Lloyd',           'PT Hankook Tire Cikarang', '40FT HIGH CUBE', 'dry', 2, 0, null, 'FIFO',           date('Y-m-d', strtotime('+5 days')), 'OPEN'],
        ['RO-TGHU-506', 'BKG-TGHU-990206', 'Samudera Indonesia',    'PT Kao Indonesia',         '20FT STANDARD',  'dry', 2, 0, null, 'FIFO',           date('Y-m-d', strtotime('+4 days')), 'OPEN'],
    ];
    foreach ($relOrders as $ro) { $insRo->execute($ro); }

    // 4. BANGUN 112 ANTREAN PRE-GATE REALISTIS (48 Impor Isi + 38 Ekspor Isi + 26 Empty Return)
    //    Jika $withActiveOperations == false, tambahkan lagi 23 sehingga genap 135 Pre-Gate!
    $preGateTotal = $withActiveOperations ? 112 : 135;
    $insPa = $pdo->prepare("INSERT INTO preadvice
        (pre_gate_code, truck_plate, rfid_tag, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, vessel_voyage, closing_time, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
        VALUES (?,?,?,?,?,'drop_off',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'SCHEDULED', ?,?,?,?)");
    $insCtExp = $pdo->prepare("INSERT INTO containers
        (container_number, iso_code, size_type, cargo_type, rfid_tag, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, vessel_voyage, vessel_closing_time, seal_number, gross_weight_kg, customs_status, customs_doc_type, do_status, block, status, arrival_mode)
        VALUES (?,?,?,?,?,?,?,?,?, 'EXPECTED', ?,?,?,?,?,?, ?, ?, ?, 'OUTSIDE', 'expected', ?)");
    $insTrSch = $pdo->prepare("INSERT INTO trucks (license_plate, rfid_tag, driver_name, company, job_type, mission_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status)
        VALUES (?,?,?,?,'drop_off',?,?,?, 'Pre-Gate Scheduled', ?, 12000, ?, 'scheduled')");
    $insRet = $pdo->prepare("INSERT INTO return_instructions (instruction_no, container_number, bl_number, shipping_line, consignee, size_type, allowed_return_location, free_detention_days, detention_start_at, return_deadline, status)
        VALUES (?,?,?,?,?,?,?,?,?,?, 'ACTIVE')");

    for ($i = 1; $i <= $preGateTotal; $i++) {
        $lnMeta  = $linesList[($i - 1) % count($linesList)];
        $lineNm  = $lnMeta[0];
        $prefix  = $lnMeta[1];
        $is20    = ($i % 3 === 0);
        $isReef  = (!$is20 && ($i % 11 === 0));
        $iso     = $isReef ? '45R1' : ($is20 ? '22G1' : '45G1');
        $size    = $isReef ? '40FT HIGH CUBE REEFER' : ($is20 ? '20FT STANDARD' : '40FT HIGH CUBE');

        // Distribusi 3 jenis kedatangan Pre-Gate: ~43% Impor Isi, ~34% Ekspor Isi, ~23% Empty Return
        if ($i === 4) {
            // Kontainer uji spesifik penolakan lokasi return bukan CIDP
            $flow = 'EMPTY_RETURN';
            $cn   = 'HLCU7045678';
            $lineNm = 'Hapag-Lloyd';
            $iso  = '45G1';
            $size = '40FT HIGH CUBE';
        } elseif ($i % 9 === 0 || $i % 9 === 4) {
            $flow = 'EMPTY_RETURN';
            $base10 = $prefix . str_pad((string)(610000 + $i * 19), 6, '0', STR_PAD_LEFT);
            $cn = function_exists('iso6346_check_digit') ? ($base10 . iso6346_check_digit($base10)) : ($base10 . ($i % 10));
        } elseif ($i % 3 === 2) {
            $flow = 'EXPORT_FULL';
            $base10 = $prefix . str_pad((string)(830000 + $i * 23), 6, '0', STR_PAD_LEFT);
            $cn = function_exists('iso6346_check_digit') ? ($base10 . iso6346_check_digit($base10)) : ($base10 . ($i % 10));
        } else {
            $flow = 'IMPORT_FULL';
            $base10 = $prefix . str_pad((string)(520000 + $i * 17), 6, '0', STR_PAD_LEFT);
            $cn = function_exists('iso6346_check_digit') ? ($base10 . iso6346_check_digit($base10)) : ($base10 . ($i % 10));
        }

        $isLcl   = (!$is20 && $flow !== 'EMPTY_RETURN' && ($i % 13 === 0));
        $isDg    = ($is20 && $flow !== 'EMPTY_RETURN' && !$isLcl && ($i % 17 === 0));
        $load   = ($flow === 'EMPTY_RETURN') ? 'EMPTY' : 'FULL';
        $cargo  = ($load === 'EMPTY') ? 'empty' : ($isLcl ? 'lcl' : ($isDg ? 'dg' : ($isReef ? 'reefer' : 'dry')));
        $plate  = sprintf('B %04d %s', 8000 + $i, ['UIX','KFA','CKR','TRB','BKS','DPL'][$i % 6]);
        $rfid   = sprintf('E2801170000002026%06d', $i);
        $drv    = $drivers[($i - 1) % count($drivers)];
        $tCo    = $truckCos[($i - 1) % count($truckCos)];
        $pgCode = sprintf('PG-%03d', $i);
        $eta    = date('Y-m-d H:i:s', strtotime('+' . (8 + $i * 4) . ' minutes'));

        if ($flow === 'IMPORT_FULL') {
            $docNo   = sprintf('BL-%s-%04d', $prefix, 1000 + $i);
            $party   = $consignees[($i - 1) % count($consignees)];
            $vessel  = $prefix . ' Feeder ' . (200 + ($i % 30)) . 'S';
            $close   = null;
            $tBlk    = $isLcl ? 'CFS' : ($isDg ? 'DG' : ($isReef ? 'REEFER' : (($i % 2 === 0) ? 'A' : 'B')));
            $arrMode = (!$isLcl && !$isDg && ($i % 4 === 0)) ? 'RAIL' : 'TRUCK';
            $seal    = sprintf('SL-%s-%05d', $prefix, 30000 + $i);
            $wt      = $is20 ? (18500 + ($i % 5) * 900) : (24500 + ($i % 6) * 850);
            $insBk->execute([$docNo, 'IMPORT_BL', $lineNm, $party, $vessel, 'V' . ($i % 9 + 1), 'Priok -> CIDP', $size, $cargo === 'empty' ? 'dry' : $cargo, 1, null, 1, 'NONE', 'ACTIVE']);
        } elseif ($flow === 'EXPORT_FULL') {
            $expMap  = [
                'Maersk Line' => 'BKG-MAEU-990201', 'MSC Mediterranean' => 'BKG-MSCU-990202',
                'CMA CGM' => 'BKG-CMAU-990203', 'Ocean Network Express' => 'BKG-ONEU-990204',
                'Hapag-Lloyd' => 'BKG-HLCU-990205', 'Samudera Indonesia' => 'BKG-TGHU-990206',
            ];
            $docNo   = $expMap[$lineNm] ?? 'BKG-MAEU-990201';
            $party   = $shippers[($i - 1) % count($shippers)];
            $vessel  = $prefix . ' Ocean ' . (500 + ($i % 20)) . 'N';
            $close   = date('Y-m-d H:i:s', strtotime('+' . (10 + ($i % 48)) . ' hours'));
            $tBlk    = $isLcl ? 'CFS' : ($isDg ? 'DG' : ($isReef ? 'REEFER' : 'C'));
            $arrMode = 'TRUCK';
            $seal    = sprintf('SL-EXP-%05d', 50000 + $i);
            $wt      = $is20 ? (19200 + ($i % 4) * 750) : (25200 + ($i % 5) * 800);
        } else {
            $docNo   = sprintf('BL-RET-%04d', 4000 + $i);
            $party   = $consignees[($i - 1) % count($consignees)];
            $vessel  = null;
            $close   = null;
            $tBlk    = 'EMPTY';
            $arrMode = 'TRUCK';
            $seal    = null;
            $wt      = $is20 ? 2300 : 3800;
            // 3 kontainer sengaja lokasi return di luar CIDP untuk uji tolak otomatis di Gate!
            $allowed = ($i === 4 || $i === 22) ? 'EXTERNAL_DEPOT_CAKUNG' : (($i === 40) ? 'SEAPORT_PRIOK' : 'CIDP_DRY_PORT');
            $detDaysAgo = ($i % 7 === 0) ? 7 : 3; // Sebagian lewat free time 5 hari untuk demo Detention otomatis!
            $insRet->execute([
                sprintf('RET-%03d', $i), $cn, $docNo, $lineNm, $party, $size, $allowed, 5,
                date('Y-m-d H:i:s', strtotime("-{$detDaysAgo} days")),
                date('Y-m-d', strtotime((5 - $detDaysAgo) . ' days')),
            ]);
        }

        $insPa->execute([
            $pgCode, $plate, $rfid, $drv, $tCo, $flow, $load, $cn, $iso, $size, $cargo,
            $lineNm, $lineNm, $docNo, $party, $vessel, $close, $tBlk, $arrMode, $eta,
            $seal, $seal, $wt, $wt
        ]);

        $cDocType = ($flow === 'IMPORT_FULL') ? 'PIB' : (($flow === 'EXPORT_FULL') ? 'PEB' : 'NONE');
        $doSt     = ($flow === 'IMPORT_FULL') ? 'PENDING' : 'NOT_REQUIRED';
        $insCtExp->execute([
            $cn, $iso, $size, $cargo, $rfid, $lineNm, $lineNm, $flow, $load,
            $docNo, $party, $vessel, $close, $seal, $wt,
            ($load === 'EMPTY' ? 'SPPB_CLEARED' : 'PENDING'), $cDocType, $doSt, $arrMode
        ]);

        $laneIn = ($load === 'EMPTY') ? 'IN-05' : (($isReef || $isDg) ? 'IN-06' : ('IN-0' . (($i % 3) + 1)));
        $insTrSch->execute([
            $plate, $rfid, $drv, $tCo,
            ($load === 'EMPTY' ? 'empty_return' : ($flow === 'EXPORT_FULL' ? 'drop_export' : 'drop_import')),
            $cn, $tBlk, 12000 + $wt, $laneIn
        ]);
    }

    cidp_ensure_pregate_cargo_variety($pdo);

    if ($withActiveOperations) {
        // A. 3 Kontainer IMPOR ISI di dalam Yard (Siap Gate-Out, Menunggu D/O, & Jalur Merah lewat Free Time)
        $activeImports = [
            ['MAEU8100112', '45G1', '40FT HIGH CUBE',        'dry',    'Maersk Line',       'BL-MAEU-880101', 'PT Astra Komponen Cikarang',  'Maersk Semarang 412S', 'A',      1, 1, 1, 'SPPB_CLEARED',   'GREEN', 'PIB-2026-1001', 'SPPB-091101', 'DO-MAEU-701', 'RELEASED', date('Y-m-d', strtotime('+5 days')), 26400, '-2 days', 'RAIL'],
            ['MSCU8100224', '45R1', '40FT HIGH CUBE REEFER', 'reefer', 'MSC Mediterranean', 'BL-MSCU-880102', 'PT Indofood Cold Chain',      'MSC Aurelia 209E',     'REEFER', 1, 1, 1, 'SPPB_CLEARED',   'GREEN', 'PIB-2026-1002', 'SPPB-091102', 'DO-MSCU-702', 'PENDING',  date('Y-m-d', strtotime('+4 days')), 27900, '-3 days', 'RAIL'],
            ['CMAU8100336', '45G1', '40FT HIGH CUBE',        'dry',    'CMA CGM',           'BL-CMAU-880103', 'PT Polychem Industri Bekasi', 'CMA CGM Mekong 114W',  'E',      1, 1, 1, 'RED_LANE_CHECK', 'RED',   'PIB-2026-1003', null,          'DO-CMAU-703', 'PENDING',  date('Y-m-d', strtotime('+3 days')), 28500, '-6 days', 'TRUCK'],
        ];
        $insActImp = $pdo->prepare("INSERT INTO containers
            (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, vessel_voyage, seal_number, gross_weight_kg, block, bay, `row`, tier, customs_status, customs_lane, customs_doc_type, customs_doc_no, sppb_npe_no, do_number, do_status, do_valid_until, free_time_days, status, gate_in_time, arrival_mode)
            VALUES (?,?,?,?,?,?,'IMPORT_FULL','FULL','IN_YARD',?,?,?, 'SL-IMP-901', ?,?,?,?,?,?, 'PIB', ?,?,?,?,?, 5, 'in_yard', ?, ?)");
        foreach ($activeImports as $ai) {
            $gTime = date('Y-m-d H:i:s', strtotime($ai[20]));
            $insActImp->execute([
                $ai[0], $ai[1], $ai[2], $ai[3], $ai[4], $ai[4], $ai[5], $ai[6], $ai[7],
                $ai[19], $ai[8], $ai[9], $ai[10], $ai[11], $ai[12], $ai[13], $ai[14], $ai[15],
                $ai[16], $ai[17], $ai[18], $gTime, $ai[21]
            ]);
            $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_amount, tax_paid, inspection_required, clearance_type, clearance_number, status, cleared_at)
                VALUES (?, 'PIB', ?, ?, ?, ?, 18500000, 1, ?, ?, ?, ?, ?)")
                ->execute([$ai[0], $ai[14], $ai[5], $ai[6], $ai[13], $ai[13] === 'RED' ? 1 : 0, $ai[15] ? 'SPPB' : 'NONE', $ai[15], $ai[15] ? 'CLEARED' : 'INSPECTION_HOLD', $ai[15] ? date('Y-m-d H:i:s', strtotime('-1 day')) : null]);
            $pdo->prepare("INSERT INTO delivery_orders (do_number, bl_number, container_number, shipping_line, consignee, valid_until, status, released_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$ai[16], $ai[5], $ai[0], $ai[4], $ai[6], $ai[18], $ai[17], $ai[17] === 'RELEASED' ? date('Y-m-d H:i:s', strtotime('-6 hours')) : null]);

            $invNo = cidp_accrue_smart_invoice($pdo, $ai[0], ['billable_party' => $ai[6], 'category' => 'TERMINAL_HANDLING', 'column' => 'lolo_amount', 'amount' => 375000]);
            if ($ai[0] === 'MAEU8100112') {
                $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW() WHERE invoice_number = ?")->execute([$invNo]);
            }
            if ($ai[3] === 'reefer') {
                $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at) VALUES (?, 'R01-S01', -18.0, -17.9, 5.80, 'NORMAL', NOW())")->execute([$ai[0]]);
            }
            cidp_recompute_container_holds($pdo, $ai[0]);
        }

        // B. 2 Kontainer EKSPOR ISI di Blok C
        $activeExports = [
            ['MAEU8200441', '45G1', '40FT HIGH CUBE', 'dry', 'Maersk Line',       'BKG-MAEU-990201', 'PT Mayora Ekspor Global', 'Maersk Pelepas 501N', date('Y-m-d H:i:s', strtotime('+18 hours')), 'C', 2, 1, 1, 'SPPB_CLEARED', 'PEB-2026-3001', 'NPE-550101', 25800],
            ['MSCU8200553', '45G1', '40FT HIGH CUBE', 'dry', 'MSC Mediterranean', 'BKG-MSCU-990202', 'PT Garudafood Ekspor',    'MSC Valencia 318W',   date('Y-m-d H:i:s', strtotime('+42 hours')), 'C', 3, 1, 1, 'PENDING',      'PEB-2026-3002', null,         24900],
        ];
        $insActExp = $pdo->prepare("INSERT INTO containers
            (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, vessel_voyage, vessel_closing_time, seal_number, gross_weight_kg, block, bay, `row`, tier, customs_status, customs_lane, customs_doc_type, customs_doc_no, sppb_npe_no, do_status, status, gate_in_time, arrival_mode, departure_mode)
            VALUES (?,?,?,?,?,?,'EXPORT_FULL','FULL','IN_YARD',?,?,?,?, 'SL-EXP-771', ?,?,?,?,?,?, 'GREEN', 'PEB', ?,?, 'NOT_REQUIRED', 'in_yard', NOW() - INTERVAL 10 HOUR, 'TRUCK', 'RAIL')");
        foreach ($activeExports as $ae) {
            $insActExp->execute([$ae[0], $ae[1], $ae[2], $ae[3], $ae[4], $ae[4], $ae[5], $ae[6], $ae[7], $ae[8], $ae[16], $ae[9], $ae[10], $ae[11], $ae[12], $ae[13], $ae[14], $ae[15]]);
            $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, clearance_type, clearance_number, status, cleared_at)
                VALUES (?, 'PEB', ?, ?, ?, 'GREEN', 1, ?, ?, ?, ?)")
                ->execute([$ae[0], $ae[14], $ae[5], $ae[6], $ae[15] ? 'NPE' : 'NONE', $ae[15], $ae[15] ? 'CLEARED' : 'SUBMITTED', $ae[15] ? date('Y-m-d H:i:s', strtotime('-2 hours')) : null]);
            cidp_recompute_container_holds($pdo, $ae[0]);
        }

        // C. 18 STOK KONTAINER KOSONG DI BLOK EMPTY (3 per Shipping Line: 20FT & 40FT HC, AVAILABLE / RESERVED / REPAIR)
        $insEmp = $pdo->prepare("INSERT INTO containers
            (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, gross_weight_kg, block, bay, `row`, tier, customs_status, customs_doc_type, do_status, empty_grade, status, gate_in_time)
            VALUES (?,?,?,'empty',?,?,'EMPTY_RETURN','EMPTY',?,?,?, ?, 'EMPTY', ?,?,?, 'SPPB_CLEARED', 'NONE', 'NOT_REQUIRED', ?, 'in_yard', NOW() - INTERVAL ? HOUR)");

        $empSeq = 1;
        foreach ($linesList as $lIdx => $lMeta) {
            $lnName = $lMeta[0];
            $lnPref = $lMeta[1];
            $bay40  = $lMeta[2][0];
            $bay20  = $lMeta[2][1];

            for ($k = 1; $k <= 3; $k++) {
                $is20Box = ($k === 3);
                $szTxt   = $is20Box ? '20FT STANDARD' : '40FT HIGH CUBE';
                $isoTxt  = $is20Box ? '22G1' : '45G1';
                $bayUse  = $is20Box ? $bay20 : $bay40;
                $rowUse  = $is20Box ? 1 : (2 + $k);
                $wtBox   = $is20Box ? 2300 : 3800;

                if ($lIdx === 0 && $k === 1) {
                    $cnBox = 'MAEU7012340'; $grade = 'CLEAN_AVAILABLE'; $life = 'AVAILABLE';
                } elseif ($lIdx === 0 && $k === 2) {
                    $cnBox = 'MAEU7056789'; $grade = 'CLEAN_AVAILABLE'; $life = 'RESERVED';
                } elseif ($lIdx === 1 && $k === 1) {
                    $cnBox = 'MSCU7023456'; $grade = 'NEEDS_REPAIR';    $life = 'REPAIR';
                } elseif ($lIdx === 2 && $k === 2) {
                    $cnBox = 'CMAU7088122'; $grade = 'NEEDS_CLEANING';  $life = 'CLEANING';
                } else {
                    $b10   = $lnPref . str_pad((string)(710000 + $empSeq * 31), 6, '0', STR_PAD_LEFT);
                    $cnBox = function_exists('iso6346_check_digit') ? ($b10 . iso6346_check_digit($b10)) : ($b10 . ($empSeq % 10));
                    $grade = 'CLEAN_AVAILABLE';
                    $life  = 'AVAILABLE';
                }

                $partyBox = $consignees[$empSeq % count($consignees)];
                $blRef    = sprintf('BL-%s-77%02d', $lnPref, $empSeq);
                $insEmp->execute([$cnBox, $isoTxt, $szTxt, $lnName, $lnName, $life, $blRef, $partyBox, $wtBox, $bayUse, $rowUse, 1, $grade, 6 + ($empSeq * 3)]);

                $eirNo = sprintf('EIR-EMP-%03d', $empSeq);
                $isBad = in_array($grade, ['NEEDS_REPAIR', 'NEEDS_CLEANING'], true);
                $pdo->prepare("INSERT INTO gate_eir
                    (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, structural_condition, cleanliness_condition, door_gasket_ok, classification_result, damage_notes, photo_evidence_code, estimated_repair_cost, liable_party, inspector_name)
                    VALUES (?, ?, 'B 9621 KFA', 'IN', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, 1, ?, ?, ?, ?, ?, 'Surveyor IICL Gate')")
                    ->execute([
                        $eirNo, $cnBox, $lnName,
                        $grade === 'NEEDS_REPAIR' ? 'DAMAGED' : 'GOOD',
                        $grade === 'NEEDS_CLEANING' ? 'DIRTY_STAINED' : 'CLEAN',
                        $grade,
                        $isBad ? 'Temuan residu lantai / penyok ringan panel samping saat inspeksi Empty Return.' : 'Kondisi bersih kedap air (IICL-6 Ready).',
                        'IMG-' . $eirNo . '.JPG',
                        $grade === 'NEEDS_REPAIR' ? 850000 : ($grade === 'NEEDS_CLEANING' ? 300000 : 0),
                        $isBad ? 'CONSIGNEE' : 'NONE',
                    ]);

                if ($isBad) {
                    $repNo = sprintf('REP-2026-%03d', $empSeq);
                    $cost  = ($grade === 'NEEDS_REPAIR') ? 850000 : 300000;
                    $pdo->prepare("INSERT INTO repair_orders (order_no, container_number, eir_number, shipping_line, service_type, damage_description, estimated_cost, liable_party, status)
                        VALUES (?, ?, ?, ?, ?, 'Perbaikan/pencucian kontainer kosong sesuai temuan EIR Gate-In', ?, 'CONSIGNEE', 'IN_WORKSHOP')")
                        ->execute([$repNo, $cnBox, $eirNo, $lnName, $grade === 'NEEDS_REPAIR' ? 'CLEANING_AND_REPAIR' : 'CLEANING', $cost]);
                    cidp_accrue_smart_invoice($pdo, $cnBox, ['billable_party' => $partyBox, 'category' => 'DETENTION_AND_EOR', 'column' => 'cleaning_repair_amount', 'amount' => $cost]);
                }

                if ($life !== 'RESERVED') {
                    cidp_recompute_container_holds($pdo, $cnBox);
                }
                $empSeq++;
            }
        }

        // D. Appointment Truk, Work Order Aktif & Manifest Kereta
        $todayStr = date('Y-m-d');
        $tmrStr   = date('Y-m-d', strtotime('+1 day'));
        $pdo->prepare("INSERT INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status) VALUES
            ('APT-IMP-101', 'B 9711 BKS', 'Hendra Setiawan', 'PT Astra Mitra Trans', 'IMPORT_PICKUP', 'MAEU8100112', 'DO-MAEU-701', ?, ?, 'OUT-01', 'CHECKED_IN'),
            ('APT-EMP-102', 'B 9844 CKR', 'Wahyu Pratama',   'PT Mayora Fleet',      'EMPTY_PICKUP',  'MAEU7056789', 'RO-MAEU-501', ?, ?, 'OUT-02', 'BOOKED')")->execute([
                $todayStr . ' 08:00:00', $todayStr . ' 10:00:00',
                $todayStr . ' 10:00:00', $todayStr . ' 12:00:00',
            ]);
        cidp_sync_preadvice_appointments($pdo);

        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes) VALUES
            ('WO-OUT-001', 'MAEU8100112', 'LOAD_YARD_TO_TRUCK', 'HIGH', 'A-B01-R01-T01', 'GATE_OUT', NULL, NULL, NULL, 'RS-01', 'Budi Santoso', 'QUEUED', 'Muat kontainer impor lolos SPPB+DO+Lunas ke chassis B 9711 BKS'),
            ('WO-RAIL-002','MAEU8200441', 'LOAD_YARD_TO_RAIL',  'URGENT_CLOSING', 'C-B02-R01-T01', 'RAIL', NULL, NULL, NULL, 'RTG-01', 'Joko Susilo', 'QUEUED', 'Prioritas Closing Time < 18 jam menuju KA 2519 ke Tanjung Priok')")->execute();

        $pdo->prepare("INSERT INTO transport_manifests (manifest_number, transport_mode, direction, carrier_unit, origin, destination, vessel_closing_cutoff, etd, eta, container_count, containers_csv, status)
            VALUES ('MNF-KA2519-01', 'RAIL', 'DRYPORT_TO_PORT', 'KA 2519 (30 GD)', 'CIDP Cikarang Dry Port', 'Pelabuhan Tanjung Priok (Pasoso)', ?, NOW() + INTERVAL 4 HOUR, NOW() + INTERVAL 7 HOUR, 1, 'MAEU8200441', 'PLANNED')")
            ->execute([date('Y-m-d H:i:s', strtotime('+18 hours'))]);

        cidp_auto_match_street_turns($pdo);
        cidp_sync_train_loads($pdo);
    }

    $pdo->commit();

    if (function_exists('get_live_twin_state')) {
        get_live_twin_state($pdo, true);
    }

    return [
        'success' => true,
        'mode'    => $withActiveOperations ? 'POPULATED_135_LOOP' : 'CLEAN_PREGATE_135',
        'message' => $withActiveOperations
            ? '135 Kontainer siap beroperasi (112 antrean Pre-Gate + 18 Stok Empty Depot + 5 Impor/Ekspor aktif di Yard) dengan siklus berulang otomatis.'
            : '135 Kontainer disiapkan penuh di tahap Pre-Gate (0 di dalam terminal) dan siap dipicu lewat tombol sinyal hardware/EDI.',
    ];
}
