<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Unified REST Action Controller for 5 Operational Flows & Empty Container Management
 * File: api/dryport_action.php
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/dryport_flow_engine.php';
require_once __DIR__ . '/twin_state_helper.php';
require_once __DIR__ . '/odoo_sync_helper.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Koneksi database tidak tersedia.']);
    exit;
}

ensure_integration_schema($pdo);
cidp_ensure_dryport_intermodal_schema($pdo);

$raw = file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in)) {
    $in = $_POST;
}
$action = trim((string)($in['action'] ?? $_GET['action'] ?? ''));

// Cek status simulasi jaringan (ONLINE | SERVER_LAG | SERVER_OFFLINE)
$netSimMode = 'ONLINE';
try {
    $nm = $pdo->query("SELECT setting_value FROM system_thresholds WHERE setting_key = 'network_sim_mode'")->fetchColumn();
    if (in_array($nm, ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'], true)) {
        $netSimMode = $nm;
    }
} catch (Throwable $e) {}

$lagSuffix = '';
if ($netSimMode === 'SERVER_LAG' && !in_array($action, ['set_network_sim_mode', 'flush_offline_buffer', 'seed_5flows'], true)) {
    usleep(1500000); // Simulasi latensi server eksternal 1.500 ms
    $lagSuffix = ' [SIMULASI SERVER LAG 1.500ms: Sempat melambat, otomatis retry & berhasil]';
}

try {
    // Jika SERVER_OFFLINE aktif dan aksi membutuhkan integrasi eksternal (EDI / CEISA / Payment), tampung ke Buffer Lokal!
    if ($netSimMode === 'SERVER_OFFLINE' && in_array($action, ['create_booking_or_preadvice', 'update_customs_clearance', 'release_delivery_order', 'pay_invoice_smart'], true)) {
        $evId = 'BUF-' . date('His') . '-' . rand(100, 999);
        $cnBuf = strtoupper(trim((string)($in['container_number'] ?? '-')));
        $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, payload_json, status)
            VALUES (?, ?, 'API-GATEWAY-BCP', 'Server Eksternal (CEISA/Pelayaran/Bank) sedang OFFLINE — Transaksi diamankan di Edge Buffer (0% Data Loss).', 'SERVER_OFFLINE_BUFFERED', ?, ?, 'BUFFERED')")
            ->execute([$evId, strtoupper($action), $cnBuf, json_encode($in, JSON_UNESCAPED_UNICODE)]);
        cidp_record_event($pdo, 'API_OFFLINE_BUFFERED', $cnBuf, [
            'actor_role' => 'Edge Buffer BCP',
            'notes' => "Gangguan Server Offline: Request {$action} ditampung aman di antrean Buffer ({$evId}). Gunakan Mode Input Manual Ber-Audit atau Pulihkan Server.",
        ]);
        echo json_encode([
            'success' => true,
            'buffered' => true,
            'message' => "SERVER EKSTERNAL SEDANG OFFLINE: Transaksi tidak hilang dan telah diamankan ke Edge Buffer ({$evId}). Anda dapat memakai 'Input Manual Darurat Ber-Audit' atau klik 'Pulihkan Server & Flush Buffer' di halaman Pre-Advice & Booking.",
        ]);
        exit;
    }

    switch ($action) {

        // =====================================================================
        // 0A. SIMULASI GANGGUAN SERVER (LAG, OFFLINE BCP, SURGE, & INPUT MANUAL BER-AUDIT)
        // =====================================================================
        case 'set_network_sim_mode': {
            $mode = strtoupper(trim($in['mode'] ?? 'ONLINE'));
            if (!in_array($mode, ['ONLINE', 'SERVER_LAG', 'SERVER_OFFLINE'], true)) {
                $mode = 'ONLINE';
            }
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('network_sim_mode', ?, 'Mode simulasi latensi & gangguan server API') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([$mode]);
            if (function_exists('cidp_set_bcp_state')) {
                cidp_set_bcp_state($mode === 'SERVER_OFFLINE', "Mode Jaringan diubah ke {$mode}");
            }
            cidp_record_event($pdo, 'NETWORK_MODE_' . $mode, '-', [
                'actor_role' => 'Admin Sistem',
                'notes' => "Mode simulasi jaringan diubah menjadi {$mode}.",
            ]);
            $desc = $mode === 'SERVER_LAG'
                ? 'Simulasi SERVER LAG (1.500ms High Latency & Auto-Retry) kini AKTIF di seluruh transaksi.'
                : ($mode === 'SERVER_OFFLINE'
                    ? 'Simulasi SERVER EKSTERNAL OFFLINE aktif! Transaksi API otomatis masuk Edge Buffer & Mode Input Manual Ber-Audit terbuka.'
                    : 'Koneksi Server Kembali NORMAL ONLINE (Latensi ~24ms).');
            echo json_encode(['success' => true, 'mode' => $mode, 'message' => $desc]);
            break;
        }

        case 'simulate_network_fault': {
            $fault = strtoupper(trim($in['fault_type'] ?? 'TIMEOUT_CEISA'));
            $evId  = 'FLT-' . date('His') . '-' . rand(10, 99);
            if ($fault === 'TRAFFIC_SURGE') {
                for ($s = 1; $s <= 8; $s++) {
                    $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, status)
                        VALUES (?, 'EDI_COPARN_BURST', 'GATEWAY-RATE-LIMIT', 'Lonjakan trafik 120 req/detik melampaui batas wajar — ditahan sementara di Surge Queue.', 'RATE_LIMIT_SURGE', ?, 'BUFFERED')")
                        ->execute([$evId . '-' . $s, 'MAEU8300' . (10 + $s)]);
                }
                $msg = 'Simulasi Lonjakan Trafik (Traffic Surge): 8 paket beruntun berhasil diredam ke Surge Buffer tanpa membuat server crash!';
            } elseif ($fault === 'DUPLICATE_PACKET') {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, status)
                    VALUES (?, 'DUPLICATE_WEBHOOK', 'IDEMPOTENCY-GUARD', 'Paket EDI ganda dengan kunci event yang sama ditolak otomatis (Anti-Double Input).', 'IDEMPOTENT_BLOCKED', 'MSCU8100224', 'QUARANTINED')")
                    ->execute([$evId]);
                $msg = "Simulasi Kirim Ganda (Idempotency): Paket duplikat {$evId} berhasil dicegat sehingga data kontainer tidak tercatat dua kali!";
            } else {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, status)
                    VALUES (?, 'CEISA_HOST_TIMEOUT', 'INSW-CONNECTOR', 'HTTP 504 Gateway Timeout setelah 3.000ms ke server CEISA — dialihkan ke Karantina DLQ.', 'GATEWAY_TIMEOUT_504', 'CMAU8100336', 'QUARANTINED')")
                    ->execute([$evId]);
                $msg = "Simulasi Timeout 504 Server Eksternal: Gangguan koneksi tercatat di Karantina DLQ ({$evId}) untuk di-retry atau di-input manual.";
            }
            cidp_record_event($pdo, 'FAULT_SIM_' . $fault, '-', ['actor_role' => 'Simulator Jaringan', 'notes' => $msg]);
            echo json_encode(['success' => true, 'message' => $msg]);
            break;
        }

        case 'manual_override_with_audit': {
            // Bab 11 Exception #6: Gangguan integrasi -> Mode Input Manual dengan Jejak Audit Wajib!
            $cn      = strtoupper(trim($in['container_number'] ?? ''));
            $docKind = strtoupper(trim($in['manual_doc_type'] ?? 'SPPB_MANUAL')); // SPPB_MANUAL | DO_MANUAL | NPE_MANUAL
            $refNo   = strtoupper(trim($in['manual_ref_no'] ?? ''));
            $officer = trim($in['officer_name'] ?? '');
            $reason  = trim($in['audit_reason'] ?? '');

            if ($cn === '' || $refNo === '' || $officer === '' || strlen($reason) < 5) {
                throw new Exception('ATURAN AUDIT DARURAT: Nomor Kontainer, Nomor Dokumen Fisik, Nama Petugas, dan Alasan Audit wajib diisi lengkap!');
            }

            if ($docKind === 'DO_MANUAL') {
                $pdo->prepare("UPDATE containers SET do_status = 'RELEASED', do_number = ?, do_valid_until = CURDATE() + INTERVAL 7 DAY WHERE container_number = ?")
                    ->execute([$refNo, $cn]);
            } else {
                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ? WHERE container_number = ?")
                    ->execute([$refNo, $cn]);
            }
            $holdAfter = cidp_recompute_container_holds($pdo, $cn);

            cidp_record_event($pdo, 'MANUAL_FALLBACK_AUDIT', $cn, [
                'actor_role' => $officer . ' (Mode Darurat)',
                'notes' => "[JEJAK AUDIT MANUAL] {$docKind} ({$refNo}) diinput manual oleh {$officer} saat gangguan integrasi. Alasan: {$reason}. State: {$holdAfter['lifecycle_state']}.",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Input Manual Darurat ({$docKind}: {$refNo}) untuk {$cn} berhasil disimpan lengkap dengan Jejak Audit atas nama {$officer}!",
            ]);
            break;
        }

        case 'flush_offline_buffer': {
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM integration_dlq WHERE status IN ('BUFFERED','QUARANTINED')")->fetchColumn();
            $pdo->exec("UPDATE integration_dlq SET status = 'RESOLVED', resolved_at = NOW(), resolution_action = 'AUTO_FLUSH_RECOVERY' WHERE status IN ('BUFFERED','QUARANTINED')");
            $pdo->prepare("INSERT INTO system_thresholds (setting_key, setting_value, description) VALUES ('network_sim_mode', 'ONLINE', 'Mode simulasi latensi & gangguan server API') ON DUPLICATE KEY UPDATE setting_value = 'ONLINE'")->execute();
            if (function_exists('cidp_set_bcp_state')) {
                cidp_set_bcp_state(false, 'Server pulih & seluruh antrean Buffer/DLQ disinkronkan.');
            }
            cidp_record_event($pdo, 'BUFFER_FLUSH_RECOVERED', '-', [
                'actor_role' => 'API Gateway',
                'notes' => "Server kembali NORMAL ONLINE dan {$cnt} transaksi tertunda di Buffer/DLQ berhasil dipulihkan (0% Data Loss).",
            ]);
            echo json_encode([
                'success' => true,
                'message' => "Koneksi Server kembali NORMAL ONLINE! Sebanyak {$cnt} antrean di Edge Buffer / DLQ berhasil disinkronkan ulang.",
            ]);
            break;
        }

        // =====================================================================
        // 0. RESET / SEED MODE (5 ALUR AKTIF vs PRE-GATE KOSONG)
        // =====================================================================
        case 'seed_5flows': {
            $populate = !empty($in['populate']);
            $res = cidp_seed_intermodal_5flows($pdo, $populate);
            echo json_encode($res);
            break;
        }

        // =====================================================================
        // 1. MODUL PRE-ADVICE, BOOKING EKSPOR, RETURN INSTRUCTION & APPOINTMENT
        // =====================================================================
        case 'create_booking_or_preadvice': {
            $flow  = strtoupper(trim($in['flow_direction'] ?? 'IMPORT_FULL'));
            $cn    = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($in['container_number'] ?? '')));
            $docNo = strtoupper(trim($in['doc_number'] ?? ('DOC-' . date('ymdHis'))));
            $line  = trim($in['shipping_line'] ?? 'Maersk Line');
            $party = trim($in['shipper_consignee'] ?? 'PT Mitra Ekspor Impor');
            $size  = trim($in['size_type'] ?? '40FT HIGH CUBE');
            $cargo = strtolower(trim($in['cargo_type'] ?? 'dry'));
            $plate = strtoupper(trim($in['truck_plate'] ?? 'B 9501 UIX'));
            $drv   = trim($in['driver_name'] ?? 'Pengemudi Terdaftar');
            $mode  = strtoupper(trim($in['arrival_mode'] ?? 'TRUCK'));
            $vessel= trim($in['vessel_voyage'] ?? 'MV Nusantara 101N');
            $close = !empty($in['closing_time']) ? date('Y-m-d H:i:s', strtotime($in['closing_time'])) : null;
            $seal  = strtoupper(trim($in['seal_number'] ?? ('SL-' . substr(md5($cn), 0, 6))));
            $wt    = max(2200.0, (float)($in['weight_kg'] ?? ($flow === 'EMPTY_RETURN' ? 3800 : 25400)));

            if (strlen($cn) < 8) {
                throw new Exception('Nomor kontainer wajib diisi minimal 8 karakter alfanumerik (contoh: MAEU8812345).');
            }

            $isLclPuReg = ($cargo === 'lcl_pickup');
            if ($isLclPuReg) {
                $cargo = 'lcl';
                if (stripos((string)$docNo, 'LCL-AMB') !== 0) {
                    $docNo = 'LCL-AMB-' . rand(1000, 9999);
                }
            }
            $loadStatus = ($flow === 'EMPTY_RETURN' || $cargo === 'empty') ? 'EMPTY' : 'FULL';
            $docType    = ($flow === 'EXPORT_FULL') ? 'EXPORT_BOOKING' : 'IMPORT_BL';

            if ($flow !== 'EMPTY_RETURN') {
                $pdo->prepare("INSERT INTO bookings_bl (doc_number, doc_type, shipping_line, shipper_consignee, vessel_name, voyage_no, size_type, cargo_type, qty_containers, closing_time, vgm_verified, peb_status, status)
                    VALUES (?, ?, ?, ?, ?, 'V01', ?, ?, 1, ?, 1, ?, 'ACTIVE')
                    ON DUPLICATE KEY UPDATE shipping_line=VALUES(shipping_line), closing_time=VALUES(closing_time)")
                    ->execute([$docNo, $docType, $line, $party, $vessel, $size, $cargo === 'empty' ? 'dry' : $cargo, $close, $flow === 'EXPORT_FULL' ? 'PEB_SUBMITTED' : 'NONE']);
            } else {
                $allowedLoc = trim($in['allowed_return_location'] ?? 'CIDP_DRY_PORT');
                $retNo = 'RET-' . strtoupper(substr(md5($cn), 0, 6));
                $pdo->prepare("INSERT INTO return_instructions (instruction_no, container_number, bl_number, shipping_line, consignee, size_type, allowed_return_location, free_detention_days, detention_start_at, return_deadline, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 5, NOW() - INTERVAL 3 DAY, CURDATE() + INTERVAL 2 DAY, 'ACTIVE')
                    ON DUPLICATE KEY UPDATE allowed_return_location=VALUES(allowed_return_location)")
                    ->execute([$retNo, $cn, $docNo, $line, $party, $size, $allowedLoc]);
            }

            $pgCode = 'PG-' . strtoupper(substr(md5($cn . microtime(true)), 0, 6));
            $recSlot = cidp_recommend_smart_slot($pdo, [
                'load_status' => $loadStatus, 'cargo_type' => $cargo, 'flow_direction' => $flow,
                'shipping_line' => $line, 'size_type' => $size,
            ]);
            if ($cargo === 'lcl') {
                $recSlot['block'] = 'CFS';
            }
            $inLane = function_exists('cidp_pick_gate_lane')
                ? cidp_pick_gate_lane($pdo, 'IN', ['cargo_type' => $cargo, 'block' => $recSlot['block'], 'job_type' => $isLclPuReg ? 'pick_up' : 'drop_off'])
                : 'IN-02';

            $pdo->prepare("INSERT INTO preadvice
                (pre_gate_code, truck_plate, driver_name, company, job_type, flow_direction, load_status, container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, booking_bl_number, consignee_shipper, vessel_voyage, closing_time, target_block, arrival_mode, eta, status, seal_number, actual_seal_ocr, declared_weight_kg, actual_weight_kg)
                VALUES (?,?,?,'Ekspedisi Terdaftar',?,?,?,?, '45G1', ?,?,?,?,?,?,?,?,?,?, NOW() + INTERVAL 15 MINUTE, 'SCHEDULED', ?,?,?,?)")
                ->execute([$pgCode, $plate, $drv, $isLclPuReg ? 'pick_up' : 'drop_off', $flow, $loadStatus, $cn, $size, $loadStatus === 'EMPTY' ? 'empty' : $cargo, $line, $line, $docNo, $party, $vessel, $close, $recSlot['block'], $mode, $seal, $seal, $wt, $wt]);

            // Daftarkan juga ke antrean fleksibel truk (status scheduled, tanpa terikat hari/jam kalender)
            if ($mode === 'TRUCK') {
                $miss = $isLclPuReg ? 'lcl_pickup' : (($flow === 'EMPTY_RETURN') ? 'empty_return' : ($flow === 'EXPORT_FULL' ? 'drop_export' : 'drop_import'));
                $jTyp = $isLclPuReg ? 'pick_up' : 'drop_off';
                $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, weight_gross, gate_lane, status)
                    VALUES (?, ?, 'Ekspedisi Terdaftar', ?, ?, ?, ?, ?, ?, 'scheduled')
                    ON DUPLICATE KEY UPDATE driver_name=VALUES(driver_name), mission_type=VALUES(mission_type), job_type=VALUES(job_type), container_number=VALUES(container_number), target_block=VALUES(target_block), weight_gross=VALUES(weight_gross), gate_lane=VALUES(gate_lane), status='scheduled'")
                    ->execute([$plate, $drv, $miss, $jTyp, $cn, $recSlot['block'], 12000 + $wt, $inLane]);
            }

            $cDocType = ($flow === 'IMPORT_FULL') ? 'PIB' : (($flow === 'EXPORT_FULL') ? 'PEB' : 'NONE');
            $doStat   = ($flow === 'IMPORT_FULL') ? 'PENDING' : 'NOT_REQUIRED';
            $pdo->prepare("INSERT INTO containers
                (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, vessel_voyage, vessel_closing_time, seal_number, gross_weight_kg, customs_status, customs_doc_type, do_status, block, status, arrival_mode)
                VALUES (?, '45G1', ?, ?, ?, ?, ?, ?, 'EXPECTED', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OUTSIDE', 'expected', ?)
                ON DUPLICATE KEY UPDATE flow_direction=VALUES(flow_direction), load_status=VALUES(load_status), lifecycle_state='EXPECTED', status='expected', block='OUTSIDE', booking_bl_number=VALUES(booking_bl_number), vessel_closing_time=VALUES(vessel_closing_time)")
                ->execute([$cn, $size, $loadStatus === 'EMPTY' ? 'empty' : $cargo, $line, $line, $flow, $loadStatus, $docNo, $party, $vessel, $close, $seal, $wt, $loadStatus === 'EMPTY' ? 'SPPB_CLEARED' : 'PENDING', $cDocType, $doStat, $mode]);

            cidp_record_event($pdo, 'PRE_ADVICE_REGISTERED', $cn, [
                'flow_type' => $flow, 'actor_role' => 'Shipping Line / Agen',
                'notes' => "Registrasi {$flow} ({$docNo}) untuk {$cn} via {$mode} berhasil dicatat (Status: EXPECTED).",
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Pre-Advice / Booking {$docNo} untuk kontainer {$cn} ({$flow}) berhasil didaftarkan dengan status EXPECTED.",
            ]);
            break;
        }

        case 'create_appointment': {
            cidp_enforce_api_capability('dispatch_ops', 'Booking Appointment Truk');
            $plate = strtoupper(trim($in['truck_plate'] ?? ''));
            $drv   = trim($in['driver_name'] ?? 'Pengemudi Mitra');
            $comp  = trim($in['trucking_company'] ?? 'PT Mitra Trucking');
            $type  = strtoupper(trim($in['appointment_type'] ?? 'IMPORT_PICKUP'));
            $cn    = strtoupper(trim($in['container_number'] ?? ''));
            $ref   = strtoupper(trim($in['booking_or_ro_number'] ?? ''));
            $slot  = !empty($in['slot_start']) ? date('Y-m-d H:i:s', strtotime($in['slot_start'])) : date('Y-m-d H:i:s', strtotime('+30 minutes'));
            $end   = date('Y-m-d H:i:s', strtotime($slot . ' +2 hours'));

            if ($plate === '') {
                throw new Exception('Nomor plat truk wajib diisi untuk membuat Appointment.');
            }
            $code = 'APT-' . date('His') . '-' . rand(10, 99);
            $defaultLane = in_array($type, ['IMPORT_PICKUP','EMPTY_PICKUP'], true) ? 'OUT-01' : 'IN-01';
            $lane = strtoupper(trim($in['gate_lane'] ?? $defaultLane));
            if ($lane === '') $lane = $defaultLane;

            // Cek kapasitas jendela waktu per lajur gate (Asumsi kapasitas demo: maks 4 truk per lajur per blok 2-jam)
            $capPerLane = 4;
            $winStart = date('Y-m-d H:i:s', strtotime($slot));
            $winEnd   = date('Y-m-d H:i:s', strtotime($slot . ' +2 hours'));
            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM truck_appointments WHERE gate_lane = ? AND status IN ('BOOKED','CHECKED_IN') AND slot_start < ? AND slot_end > ?");
            $cntSt->execute([$lane, $winEnd, $winStart]);
            $usedSlot = (int)$cntSt->fetchColumn();
            if ($usedSlot >= $capPerLane) {
                throw new Exception("Kapasitas Lajur {$lane} pada jendela waktu " . date('d/m H:i', strtotime($winStart)) . " penuh ({$usedSlot}/{$capPerLane}). Silakan pilih jam atau lajur lain di kalender.");
            }

            $pdo->prepare("INSERT INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                VALUES (?,?,?,?,?,?,?,?,?,?, 'BOOKED')")
                ->execute([$code, $plate, $drv, $comp, $type, $cn ?: null, $ref ?: null, $slot, $end, $lane]);

            cidp_record_event($pdo, 'TRUCK_APPOINTMENT_BOOKED', $cn ?: '-', [
                'flow_type' => $type, 'actor_role' => 'Perusahaan Trucking',
                'notes' => "Appointment {$code} terjadwal untuk truk {$plate} ({$type}) pada slot {$slot}.",
            ]);

            echo json_encode([
                'success' => true,
                'appointment_code' => $code,
                'message' => "Appointment Truk {$code} ({$plate}) berhasil dijadwalkan agar antrean Gate tertib.",
            ]);
            break;
        }

        // =====================================================================
        // 2. GATE MANAGEMENT & EIR DIGITAL (DENGAN HARD BUSINESS RULES SECTION 6)
        // =====================================================================
        case 'gate_in_smart': {
            cidp_enforce_api_capability('gate_ops', 'Gate-In Kontainer');
            $cn     = strtoupper(trim($in['container_number'] ?? ''));
            $ocrCn  = strtoupper(trim($in['ocr_container_number'] ?? $cn));
            $plate  = strtoupper(trim($in['truck_plate'] ?? 'B 9101 UIX'));
            $flow   = strtoupper(trim($in['flow_direction'] ?? 'IMPORT_FULL'));
            $seal   = strtoupper(trim($in['seal_number'] ?? ''));
            $vgmKg  = (float)($in['vgm_weight_kg'] ?? 0);
            $mode   = strtoupper(trim($in['arrival_mode'] ?? 'TRUCK'));
            $struct = strtoupper(trim($in['structural_condition'] ?? 'GOOD'));
            $clean  = strtoupper(trim($in['cleanliness_condition'] ?? 'CLEAN'));
            $liable = strtoupper(trim($in['liable_party'] ?? 'NONE'));
            $dmgTxt = trim($in['damage_notes'] ?? '');
            $forceOverride = !empty($in['force_override']);

            if ($cn === '') {
                throw new Exception('Nomor kontainer wajib diisi untuk proses Gate-In.');
            }

            // Cek data kontainer & preadvice
            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);

            $stPa = $pdo->prepare("SELECT * FROM preadvice WHERE container_number = ? ORDER BY id DESC LIMIT 1");
            $stPa->execute([$cn]);
            $pa = $stPa->fetch(PDO::FETCH_ASSOC);

            $line = $ctr['shipping_line'] ?? $pa['shipping_line'] ?? trim($in['shipping_line'] ?? 'Maersk Line');
            $size = $ctr['size_type'] ?? $pa['size_type'] ?? '40FT HIGH CUBE';
            $reqCargo = strtolower(trim((string)($in['cargo_type'] ?? '')));
            $docNo    = trim($in['booking_bl_number'] ?? $ctr['booking_bl_number'] ?? $pa['booking_bl_number'] ?? '');
            $isLclPickupIn = ($reqCargo === 'lcl_pickup' || stripos((string)$docNo, 'LCL-AMB') === 0 || ($pa && ($pa['job_type'] ?? '') === 'pick_up' && ($pa['cargo_type'] ?? '') === 'lcl'));
            if ($reqCargo === 'lcl_pickup') {
                $reqCargo = 'lcl';
            }
            $cargo= $reqCargo !== '' ? $reqCargo : ($ctr['cargo_type'] ?? $pa['cargo_type'] ?? ($flow === 'EMPTY_RETURN' ? 'empty' : 'dry'));
            if ($isLclPickupIn) {
                $cargo = 'lcl';
            }
            $party= $ctr['consignee_shipper'] ?? $pa['consignee_shipper'] ?? 'Pemilik Barang';
            $reqInLane = trim((string)($in['gate_lane'] ?? $in['lane_id'] ?? ''));

            // ATURAN BISNIS 1: Cocokkan Fisik/OCR dengan Pre-Advice (Section 3.1.2 & Exception 11.1)
            if ($ocrCn !== '' && $ocrCn !== $cn && !$forceOverride) {
                $pdo->prepare("INSERT INTO integration_dlq (event_id, event_type, source_device, reason, anomaly_code, container_number, truck_plate, status)
                    VALUES (?, 'GATE_IN_EXCEPTION', 'OCR-GATE', ?, 'PRE_ADVICE_MISMATCH', ?, ?, 'QUARANTINED')")
                    ->execute(['EX-' . time(), "Fisik OCR ({$ocrCn}) tidak cocok dengan dokumen Pre-Advice ({$cn}).", $cn, $plate]);
                throw new Exception("EXCEPTION PRE-ADVICE MISMATCH: Kamera/Inspeksi membaca nomor fisik {$ocrCn}, tidak cocok dengan Pre-Advice {$cn}! Lakukan verifikasi amandemen manifest terlebih dahulu.");
            }

            // ATURAN BISNIS 2: Gate-In Ekspor HANYA JIKA Booking + VGM + Seal Valid (Section 3.2.4 & Section 6)
            if ($flow === 'EXPORT_FULL') {
                if ($docNo === '') {
                    throw new Exception('DITOLAK GATE-IN EKSPOR: Nomor Booking Ekspor wajib valid!');
                }
                $chkBk = $pdo->prepare("SELECT * FROM bookings_bl WHERE doc_number = ? AND doc_type = 'EXPORT_BOOKING' AND status NOT IN ('CANCELLED') LIMIT 1");
                $chkBk->execute([$docNo]);
                $bkRow = $chkBk->fetch(PDO::FETCH_ASSOC);
                if (!$bkRow && !$forceOverride) {
                    throw new Exception("DITOLAK GATE-IN EKSPOR: Booking Ekspor '{$docNo}' tidak terdaftar atau tidak aktif di sistem Shipping Line!");
                }
                if ($vgmKg < 3000 || $vgmKg > 38000) {
                    throw new Exception("DITOLAK GATE-IN EKSPOR: Berat SOLAS VGM ({$vgmKg} kg) tidak valid! Wajib berada di rentang 3.000 - 38.000 kg.");
                }
                if (strlen($seal) < 4) {
                    throw new Exception('DITOLAK GATE-IN EKSPOR: Kontainer isi ekspor wajib memiliki Nomor Seal (Segel Pelayaran) yang sah!');
                }
            }

            // ATURAN BISNIS 3: Gate-In Empty Return HANYA JIKA Dry Port Ini Lokasi Return yang Diizinkan (Section 3.3.2 & Section 6)
            $detentionFee = 0.0;
            $overDetDays  = 0;
            $emptyGrade   = 'NONE';
            if ($flow === 'EMPTY_RETURN') {
                $chkRet = $pdo->prepare("SELECT * FROM return_instructions WHERE container_number = ? ORDER BY id DESC LIMIT 1");
                $chkRet->execute([$cn]);
                $retRow = $chkRet->fetch(PDO::FETCH_ASSOC);
                if ($retRow && $retRow['allowed_return_location'] !== 'CIDP_DRY_PORT' && !$forceOverride) {
                    $pdo->prepare("UPDATE return_instructions SET status = 'REJECTED_WRONG_DEPOT' WHERE id = ?")->execute([$retRow['id']]);
                    cidp_record_event($pdo, 'EMPTY_RETURN_REJECTED', $cn, [
                        'flow_type' => 'EMPTY_RETURN', 'actor_role' => 'Petugas Gate',
                        'notes' => "Ditolak di Gate: Instruksi return {$line} menunjuk lokasi {$retRow['allowed_return_location']}, bukan CIDP Dry Port!",
                    ]);
                    throw new Exception("DITOLAK GATE-IN EMPTY: Instruksi Return dari {$retRow['shipping_line']} menetapkan lokasi pengembalian di '{$retRow['allowed_return_location']}', BUKAN di CIDP Dry Port!");
                }

                // Hentikan argo Detention otomatis & hitung tagihan bila lewat Free Time (Section 3.3.6)
                if ($retRow) {
                    $line  = $retRow['shipping_line'];
                    $party = $retRow['consignee'];
                    $startDet = !empty($retRow['detention_start_at']) ? strtotime($retRow['detention_start_at']) : time();
                    $usedDays = max(0, (int)floor((time() - $startDet) / 86400));
                    $freeDays = max(1, (int)($retRow['free_detention_days'] ?: 5));
                    if ($usedDays > $freeDays) {
                        $overDetDays = $usedDays - $freeDays;
                        $is20 = stripos($size, '20') !== false;
                        $detentionFee = $overDetDays * ($is20 ? 300000 : 475000);
                    }
                    $pdo->prepare("UPDATE return_instructions SET status = 'RETURNED_AT_CIDP', returned_at = NOW() WHERE id = ?")->execute([$retRow['id']]);
                }

                // Klasifikasi Empty berdasarkan Inspeksi EIR (Section 3.3.3 & 3.3.4)
                if ($struct === 'DAMAGED') {
                    $emptyGrade = 'NEEDS_REPAIR';
                    if ($liable === 'NONE') $liable = 'CONSIGNEE';
                } elseif ($clean !== 'CLEAN') {
                    $emptyGrade = 'NEEDS_CLEANING';
                    if ($liable === 'NONE') $liable = 'CONSIGNEE';
                } else {
                    $emptyGrade = 'CLEAN_AVAILABLE';
                }
            }

            // Rekam EIR Digital Gate-In
            $loadStat = ($flow === 'EMPTY_RETURN') ? 'EMPTY' : 'FULL';
            $eirNo    = 'EIR-IN-' . date('His') . '-' . rand(10, 99);
            $estRepair = ($emptyGrade === 'NEEDS_REPAIR') ? 850000.0 : (($emptyGrade === 'NEEDS_CLEANING') ? 300000.0 : 0.0);
            $eirClass  = ($loadStat === 'FULL') ? 'FULL_OK' : $emptyGrade;

            $pdo->prepare("INSERT INTO gate_eir
                (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, door_gasket_ok, classification_result, damage_notes, photo_evidence_code, estimated_repair_cost, liable_party, inspector_name)
                VALUES (?, ?, ?, 'IN', ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, 'Petugas Gate & Surveyor EIR')")
                ->execute([$eirNo, $cn, $plate, $loadStat, $flow, $line, $seal ?: null, $vgmKg ?: 3800, $struct, $clean, $eirClass, $dmgTxt ?: 'Inspeksi fisik EIR tercatat.', 'PHOTO-' . $eirNo . '.JPG', $estRepair, $liable]);

            // Saran slot otomatis dari Yard Planning Engine (jika LCL otomatis diarahkan ke Gudang CFS)
            $recSlot = cidp_recommend_smart_slot($pdo, [
                'load_status'    => $loadStat,
                'cargo_type'     => $cargo,
                'flow_direction' => $flow,
                'shipping_line'  => $line,
                'size_type'      => $size,
            ]);
            if (empty($recSlot['ok']) || empty($recSlot['code'])) {
                throw new Exception($recSlot['reason'] ?: "Seluruh slot pada zona {$recSlot['block']} terisi penuh. Pilih blok/rampa cadangan sebelum Gate-In.");
            }

            $lifeState = ($loadStat === 'EMPTY') ? 'EMPTY_GATE_IN' : 'GATE_IN';
            $cDocType  = ($flow === 'IMPORT_FULL') ? 'PIB' : (($flow === 'EXPORT_FULL') ? 'PEB' : 'NONE');
            $doStat    = ($flow === 'IMPORT_FULL') ? 'PENDING' : 'NOT_REQUIRED';

            // Update / Insert kontainer (status 'in_transit' menunggu eksekusi Work Order Alat Berat ke Slot Yard!)
            $pdo->prepare("INSERT INTO containers
                (container_number, iso_code, size_type, cargo_type, owner_company, shipping_line, flow_direction, load_status, lifecycle_state, booking_bl_number, consignee_shipper, seal_number, gross_weight_kg, block, bay, `row`, tier, customs_status, customs_doc_type, do_status, empty_grade, detention_stop_at, status, gate_in_time, arrival_mode)
                VALUES (?, '45G1', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'in_transit', NOW(), ?)
                ON DUPLICATE KEY UPDATE
                    flow_direction=VALUES(flow_direction), load_status=VALUES(load_status), lifecycle_state=VALUES(lifecycle_state),
                    shipping_line=VALUES(shipping_line), booking_bl_number=COALESCE(NULLIF(VALUES(booking_bl_number),''), booking_bl_number),
                    seal_number=COALESCE(NULLIF(VALUES(seal_number),''), seal_number), gross_weight_kg=VALUES(gross_weight_kg),
                    block=VALUES(block), bay=VALUES(bay), `row`=VALUES(`row`), tier=VALUES(tier),
                    empty_grade=VALUES(empty_grade), detention_stop_at=VALUES(detention_stop_at),
                    status='in_transit', gate_in_time=NOW(), arrival_mode=VALUES(arrival_mode)")
                ->execute([
                    $cn, $size, $loadStat === 'EMPTY' ? 'empty' : $cargo, $line, $line, $flow, $loadStat, $lifeState,
                    $docNo ?: null, $party, $seal ?: null, $vgmKg ?: 3800,
                    $recSlot['block'], $recSlot['bay'], $recSlot['row'], $recSlot['tier'],
                    $loadStat === 'EMPTY' ? 'SPPB_CLEARED' : 'PENDING', $cDocType, $doStat, $emptyGrade,
                    $flow === 'EMPTY_RETURN' ? date('Y-m-d H:i:s') : null, $mode
                ]);

            if ($pa) {
                $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED', arrived_at = NOW() WHERE id = ?")->execute([$pa['id']]);
            }
            $inLane = function_exists('cidp_pick_gate_lane')
                ? cidp_pick_gate_lane($pdo, 'IN', ['lane' => $reqInLane, 'cargo_type' => $cargo, 'block' => $recSlot['block'], 'job_type' => $isLclPickupIn ? 'pick_up' : 'drop_off'])
                : ($reqInLane ?: 'IN-01');

            $trkJobType = $isLclPickupIn ? 'pick_up' : 'drop_off';
            $trkMission = $isLclPickupIn ? 'lcl_pickup' : ($flow === 'EMPTY_RETURN' ? 'empty_return' : ($flow === 'EXPORT_FULL' ? 'drop_export' : 'drop_import'));
            $trkDestTxt = $isLclPickupIn ? "Menuju Rampa Gudang LCL (Ambil Barang)" : "Menuju Blok {$recSlot['block']} ({$recSlot['code']})";
            $chkTrk = $pdo->prepare("SELECT id FROM trucks WHERE license_plate = ? LIMIT 1");
            $chkTrk->execute([$plate]);
            $trkExId = (int)$chkTrk->fetchColumn();
            if ($trkExId > 0) {
                $pdo->prepare("UPDATE trucks SET status = 'in_yard', job_type = ?, mission_type = ?, gate_lane = ?, gate_in_time = NOW(), container_number = ?, target_block = ?, destination = ?, weight_gross = ? WHERE id = ?")
                    ->execute([$trkJobType, $trkMission, $inLane, $cn, $recSlot['block'], $trkDestTxt, $isLclPickupIn ? 8500 : (12000 + ($vgmKg ?: 18500)), $trkExId]);
            } else {
                $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, mission_type, job_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status, gate_in_time)
                    VALUES (?, 'Pengemudi Terdaftar', 'Ekspedisi Mitra', ?, ?, ?, ?, ?, ?, 12000, ?, 'in_yard', NOW())")
                    ->execute([$plate, $trkMission, $trkJobType, $cn, $recSlot['block'], $trkDestTxt, $isLclPickupIn ? 8500 : (12000 + ($vgmKg ?: 18500)), $inLane]);
            }
            $pdo->prepare("UPDATE truck_appointments SET status = 'CHECKED_IN', checked_in_at = NOW() WHERE (truck_plate = ? OR container_number = ?) AND status = 'BOOKED'")
                ->execute([$plate, $cn]);

            // Buat Dokumen Pabean & D/O awal bila belum ada (untuk Impor FCL / Ekspor; lewati untuk Truk Ambil LCL)
            if ($flow === 'IMPORT_FULL' && !$isLclPickupIn) {
                $pdo->prepare("INSERT IGNORE INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_amount, tax_paid, clearance_type, status)
                    VALUES (?, 'PIB', ?, ?, ?, 'GREEN', 14200000, 0, 'NONE', 'SUBMITTED')")
                    ->execute([$cn, 'PIB-' . date('Y') . '-' . rand(1000, 9999), $docNo ?: ('BL-' . substr($cn, 0, 8)), $party]);
                $pdo->prepare("INSERT IGNORE INTO delivery_orders (do_number, bl_number, container_number, shipping_line, consignee, valid_until, status)
                    VALUES (?, ?, ?, ?, ?, CURDATE() + INTERVAL 7 DAY, 'PENDING')")
                    ->execute(['DO-' . substr($cn, 0, 4) . '-' . rand(100, 999), $docNo ?: ('BL-' . substr($cn, 0, 8)), $cn, $line, $party]);
            } elseif ($flow === 'EXPORT_FULL') {
                $pdo->prepare("INSERT IGNORE INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, clearance_type, status)
                    VALUES (?, 'PEB', ?, ?, ?, 'GREEN', 1, 'NONE', 'SUBMITTED')")
                    ->execute([$cn, 'PEB-' . date('Y') . '-' . rand(1000, 9999), $docNo, $party]);
            }

            // Bila Empty Return butuh Cleaning/Repair -> buat Repair Order & tagih penanggung biaya sesuai EIR!
            if ($flow === 'EMPTY_RETURN' && in_array($emptyGrade, ['NEEDS_CLEANING', 'NEEDS_REPAIR'], true)) {
                $repNo = 'REP-' . date('His') . '-' . rand(10, 99);
                $svcType = ($emptyGrade === 'NEEDS_REPAIR') ? 'STRUCTURAL_REPAIR' : 'CLEANING';
                $pdo->prepare("INSERT INTO repair_orders (order_no, container_number, eir_number, shipping_line, service_type, damage_description, estimated_cost, liable_party, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'OPEN')")
                    ->execute([$repNo, $cn, $eirNo, $line, $svcType, $dmgTxt ?: 'Temuan inspeksi EIR Gate-In Empty', $estRepair, $liable === 'NONE' ? 'CONSIGNEE' : $liable]);

                $billTo = ($liable === 'SHIPPING_LINE') ? $line : (($liable === 'TRUCKING') ? 'Perusahaan Trucking (' . $plate . ')' : $party);
                cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $billTo,
                    'category'       => 'DETENTION_AND_EOR',
                    'column'         => 'cleaning_repair_amount',
                    'amount'         => $estRepair,
                ]);
            }

            // Bila ada Detention lewat Free Time -> terbitkan tagihan otomatis!
            if ($detentionFee > 0) {
                cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party'  => $party,
                    'category'        => 'DETENTION_AND_EOR',
                    'column'          => 'detention_amount',
                    'amount'          => $detentionFee,
                    'free_days'       => 5,
                    'chargeable_days' => $overDetDays,
                ]);
            }

            // 1) Auto-Charge & Auto-Paid Produk Odoo [SRV-GATE-IN] Jasa Gate-In Terminal saat truk masuk Gate-In! (Gate-Out bebas biaya / Rp 0)
            $gateInBill = cidp_charge_gate_in_auto_paid($pdo, $cn, [
                'truck_plate'    => $plate,
                'gate_lane'      => $inLane,
                'billable_party' => $party ?: ("Armada Truk {$plate}"),
            ]);

            // 2) Tagihan Lift-Off & Penanganan Peti Kemas untuk kontainer isi (lewati truk Ambil Barang LCL yang dimuat di Rampa)
            if ($loadStat === 'FULL' && !$isLclPickupIn) {
                $is20In = stripos((string)$size, '20') !== false;
                cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $party,
                    'category'       => 'TERMINAL_HANDLING',
                    'service_type'   => $is20In ? 'Jasa Lift-Off Peti Kemas 20ft' : 'Jasa Lift-Off Peti Kemas 40ft',
                    'column'         => 'lolo_amount',
                    'amount'         => $is20In ? 275000 : 425000,
                ]);
            }

            // Evaluasi Otomatis Mesin Manajemen Risiko CEISA 4.0 saat Gate-In untuk kontainer isi (non Ambil LCL)!
            $ceisaGateSummary = '';
            if ($loadStat === 'FULL' && !$isLclPickupIn && function_exists('cidp_evaluate_ceisa_risk')) {
                $preRisk = cidp_evaluate_ceisa_risk($pdo, $cn, ['source' => 'GATE_IN_AUTO']);
                if ($preRisk['lane'] === 'RED' && strtoupper((string)$recSlot['block']) !== 'E' && strtoupper((string)$recSlot['block']) !== 'DG') {
                    // Arahkan langsung dari Gate-In ke Kanopi Pemeriksaan Behandle Blok E agar tidak kerja dua kali!
                    $slotBeh = yard_find_open_slot($pdo, 'E');
                    $recSlot = [
                        'ok'     => true,
                        'block'  => 'E',
                        'bay'    => $slotBeh['bay'],
                        'row'    => $slotBeh['row'],
                        'tier'   => $slotBeh['tier'],
                        'code'   => "E-{$slotBeh['bay']}-{$slotBeh['row']}-{$slotBeh['tier']}",
                        'reason' => "Dialihkan otomatis oleh Mesin Risiko CEISA 4.0 ({$preRisk['score']}/100) ke Behandle Blok E",
                    ];
                    $pdo->prepare("UPDATE containers SET block = 'E', bay = ?, `row` = ?, tier = ? WHERE container_number = ?")
                        ->execute([$slotBeh['bay'], $slotBeh['row'], $slotBeh['tier'], $cn]);
                    $pdo->prepare("UPDATE trucks SET target_block = 'E', destination = ? WHERE license_plate = ? AND status <> 'gate_out'")
                        ->execute(["Jalur Merah SPJM -> Behandle {$recSlot['code']}", $plate]);
                }
            }

            // Jika kargo bertipe LCL (Bongkar / Ambil) dan masuk ke Zona CFS (tidak dialihkan ke Behandle Blok E):
            // OTOMATIS alokasikan Rampa bebas D1-D5 + Sensor HW-06 & ikat truk (tanpa assign manual!)
            $woNo = '-';
            $woRule = cidp_resolve_block_operator($pdo, $mode === 'RAIL' ? 'RAIL' : (string)$recSlot['block']);
            if (($isLclPickupIn || strtolower((string)$cargo) === 'lcl') && (strtoupper((string)$recSlot['block']) === 'CFS' || $isLclPickupIn)) {
                $cfsRes = cidp_cfs_assign_free_ramp_auto($pdo, [
                    'container_number'  => $cn,
                    'truck_plate'       => $plate,
                    'job_type'          => $isLclPickupIn ? 'STUFFING' : 'STRIPPING',
                    'shipper_consignee' => $party ?: 'Customer Gudang LCL',
                    'bl_number'         => $docNo ?: ('LCL-' . substr($cn, 0, 8)),
                    'total_weight_kg'   => $vgmKg ?: 8500,
                    'source'            => "Auto Gate-In ({$inLane}) + Sensor HW-06 Rampa",
                ]);
                $woNo = (string)($cfsRes['job_number'] ?? 'JO-CFS');
                $recSlot['code'] = 'Rampa ' . ($cfsRes['dock_ramp'] ?? 'D1');
            } else {
                // Buat Work Order otomatis untuk Operator Alat Berat sesuai Aturan Blok!
                $woNo   = 'WO-IN-' . date('His') . '-' . rand(10, 99);
                $woType = ($mode === 'RAIL') ? 'UNLOAD_RAIL_TO_YARD' : 'UNLOAD_TRUCK_TO_YARD';
                $woPrio = ($flow === 'EXPORT_FULL') ? 'URGENT_CLOSING' : 'NORMAL';
                $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, to_bay, to_row, to_tier, equipment_id, operator_name, status, notes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'QUEUED', ?)")
                    ->execute([$woNo, $cn, $woType, $woPrio, $mode === 'RAIL' ? 'SIDING_KA' : 'GATE_IN', $recSlot['block'], $recSlot['bay'], $recSlot['row'], $recSlot['tier'], $woRule['equipment_id'], $woRule['operator_name'], $recSlot['reason']]);
            }

            if ($loadStat === 'FULL' && !$isLclPickupIn && function_exists('cidp_apply_ceisa_risk_decision')) {
                $ceisaRes = cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'GATE_IN_AUTO']);
                if (!empty($ceisaRes['applied'])) {
                    $ceisaGateSummary = ' • [' . ($ceisaRes['lane'] === 'RED' ? "CEISA JALUR MERAH {$ceisaRes['score']}/100" : "CEISA JALUR HIJAU {$ceisaRes['score']}/100") . ']';
                }
            }

            cidp_record_event($pdo, 'GATE_IN', $cn, [
                'equipment_id' => $inLane,
                'to_block'     => $recSlot['block'],
                'flow_type'    => $flow,
                'operator_name'=> $woRule['operator_name'] ?? 'Petugas Gate Inbound',
                'actor_role'   => 'Petugas Gate',
                'notes'        => "[{$inLane}] Gate-In ({$flow}/" . strtoupper($cargo) . ") truk {$plate}. EIR: {$eirNo}. Slot: {$recSlot['code']} -> WO {$woNo} ({$woRule['equipment_id']} • {$woRule['operator_name']}).{$ceisaGateSummary}",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success'         => true,
                'eir_number'      => $eirNo,
                'wo_number'       => $woNo,
                'gate_lane'       => $inLane,
                'target_slot'     => $recSlot['code'],
                'gate_in_invoice' => $gateInBill['invoice_number'],
                'message'         => "Gate-In ({$inLane}) {$cn} berhasil! Produk Odoo Gate-In otomatis ter-charge & LUNAS ({$gateInBill['invoice_number']} • Rp " . number_format($gateInBill['total_amount'], 0, ',', '.') . "). EIR {$eirNo} & WO {$woNo} ke {$woRule['equipment_id']} ({$woRule['operator_name']}) -> {$recSlot['code']}{$ceisaGateSummary}.{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 2B. GATE-IN TRUK PENJEMPUT (MASUK MEMBAWA CHASSIS KOSONG!)
        // =====================================================================
        case 'gate_in_pickup_chassis': {
            $cn    = strtoupper(trim($in['container_number'] ?? ''));
            $plate = strtoupper(trim($in['truck_plate'] ?? ''));
            $drv   = trim($in['driver_name'] ?? 'Sopir Ekspedisi Penjemput');
            if ($cn === '') {
                throw new Exception('Pilih kontainer di Yard yang akan dijemput oleh Truk Chassis Kosong.');
            }
            if ($plate === '') {
                $plate = sprintf('B %d BKS', rand(9501, 9989));
            }

            $st = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? AND status = 'in_yard' LIMIT 1");
            $st->execute([$cn]);
            $ctr = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} belum berada di dalam Yard.");
            }
            if ($ctr['flow_direction'] === 'EXPORT_FULL') {
                throw new Exception("Kontainer Ekspor {$cn} tidak dijemput truk pabrik, melainkan dimuat ke Kereta/Manifest menuju Pelabuhan Laut!");
            }

            // Validasi syarat sebelum Truk Penjemput diizinkan masuk (Exception Bab 11 #5)
            $holdEval = cidp_recompute_container_holds($pdo, $cn);
            if ($ctr['load_status'] === 'FULL' && !empty($holdEval['holds'])) {
                throw new Exception("DITOLAK MASUK GATE PENJEMPUT: Dokumen/pembayaran kontainer {$cn} belum lengkap (" . implode(', ', $holdEval['holds']) . ")! Truk chassis ditahan di luar agar tidak memenuhi lapangan.");
            }
            if ($ctr['load_status'] === 'EMPTY' && !in_array($ctr['lifecycle_state'], ['RESERVED', 'AVAILABLE'], true)) {
                throw new Exception("DITOLAK MASUK GATE PENJEMPUT: Kontainer kosong {$cn} masih dalam tahap {$ctr['lifecycle_state']}!");
            }
            cidp_assert_no_unresolved_errors($pdo, $cn, 'GATE-IN CHASSIS PENJEMPUT', ['check_customs_hold' => true, 'check_customs_wo' => true]);

            $exactSlot = sprintf('%s-B%02d-R%02d-T%02d', $ctr['block'] ?: 'A', (int)($ctr['bay'] ?: 1), (int)($ctr['row'] ?: 1), (int)($ctr['tier'] ?: 1));
            $boxTypeDesc = ($ctr['load_status'] === 'EMPTY')
                ? "Empty {$ctr['shipping_line']} ({$ctr['size_type']})"
                : "Impor Isi ({$ctr['size_type']})";

            $pdo->prepare("INSERT INTO trucks (license_plate, driver_name, company, job_type, mission_type, container_number, target_block, destination, weight_gross, weight_tare, gate_lane, status, gate_in_time)
                VALUES (?, ?, 'PT Armada Penjemput Resmi', 'pick_up', ?, ?, ?, ?, 12000, 12000, 'IN-04', 'in_yard', NOW())")
                ->execute([
                    $plate, $drv,
                    $ctr['load_status'] === 'EMPTY' ? 'empty_release' : 'pick_import',
                    $cn, $ctr['block'] ?: 'A',
                    "Chassis Kosong -> {$exactSlot} | Ambil {$cn} ({$boxTypeDesc})",
                ]);

            $pdo->prepare("UPDATE truck_appointments SET status = 'CHECKED_IN', truck_plate = ?, checked_in_at = NOW() WHERE container_number = ? AND status = 'BOOKED'")
                ->execute([$plate, $cn]);

            // Auto-Charge & Auto-Paid Produk Odoo [SRV-GATE-IN] Jasa Gate-In Terminal saat chassis penjemput masuk Gate-In!
            $gateInPuBill = cidp_charge_gate_in_auto_paid($pdo, $cn, [
                'truck_plate'    => $plate,
                'gate_lane'      => 'IN-04',
                'billable_party' => $ctr['consignee_shipper'] ?: ("PT Armada Penjemput ({$plate})"),
            ]);

            // Buat Work Order Lift-On dari Slot Blok ke atas Chassis Kosong Penjemput ini!
            $chkWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
            $chkWo->execute([$cn]);
            $woNo = $chkWo->fetchColumn();
            if (!$woNo) {
                $woNo = 'WO-PU-' . date('His') . '-' . rand(10, 99);
                $fromSlot = $exactSlot;
                $eqDef = ($ctr['block'] === 'EMPTY') ? 'RS-04' : 'RS-01';
                $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, equipment_id, status, notes)
                    VALUES (?, ?, 'LOAD_YARD_TO_TRUCK', 'HIGH', ?, 'GATE_OUT', ?, 'QUEUED', ?)")
                    ->execute([$woNo, $cn, $fromSlot, $eqDef, "Lift-On {$boxTypeDesc} {$cn} dari {$exactSlot} ke Chassis Kosong {$plate}"]);
            }

            cidp_record_event($pdo, 'PICKUP_CHASSIS_GATE_IN', $cn, [
                'to_block' => $ctr['block'], 'flow_type' => $ctr['flow_direction'], 'actor_role' => 'Petugas Gate',
                'notes' => "Truk Penjemput {$plate} (Chassis Kosong) masuk IN-04 menuju {$exactSlot} untuk ambil {$boxTypeDesc} {$cn}. Gate-In Auto-Paid: {$gateInPuBill['invoice_number']}. WO Lift-On: {$woNo}.",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success'         => true,
                'wo_number'       => $woNo,
                'pickup_slot'     => $exactSlot,
                'gate_in_invoice' => $gateInPuBill['invoice_number'],
                'message'         => "Truk Penjemput {$plate} masuk Gate-In (IN-04 -> {$exactSlot})! Produk Gate-In otomatis LUNAS ({$gateInPuBill['invoice_number']}). Jalankan Work Order Lift-On ({$woNo}) di Alat Berat sebelum Trigger Gate-Out.{$lagSuffix}",
            ]);
            break;
        }

        case 'gate_out_smart': {
            cidp_enforce_api_capability('gate_ops', 'Gate-Out Kontainer');
            $cn           = strtoupper(trim($in['container_number'] ?? ''));
            $ocrCnOut     = strtoupper(trim($in['ocr_container_number'] ?? $cn));
            $plate        = strtoupper(trim($in['truck_plate'] ?? ''));
            $exitMode     = strtoupper(trim($in['exit_mode'] ?? ''));
            $reqOutLane   = trim((string)($in['gate_out_lane'] ?? $in['lane_id'] ?? ''));
            $forceOverride= !empty($in['force_override']);

            // Cek apakah ini Truk Pengantar yang sudah selesai bongkar & menunggu keluar sebagai Chassis Kosong (DROP_OFF_EXIT)!
            $activeTruckRow = null;
            if ($plate !== '') {
                $stTrk = $pdo->prepare("SELECT * FROM trucks WHERE license_plate = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
                $stTrk->execute([$plate]);
                $activeTruckRow = $stTrk->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $isLclPickupOut = ($activeTruckRow && ($activeTruckRow['mission_type'] ?? '') === 'lcl_pickup');
            $isDropOffEmptyExit = ($exitMode === 'EMPTY_CHASSIS')
                || ($cn === '' && $plate !== '')
                || $isLclPickupOut
                || ($activeTruckRow && ($activeTruckRow['job_type'] ?? 'drop_off') === 'drop_off' && empty($activeTruckRow['container_number']));

            // Jika user memasukkan nomor kontainer milik truk pengantar (mis. kontainer Ekspor/CFS/Impor yang sudah turun ke Yard), izinkan truk pengantarnya keluar kosong!
            if (!$isDropOffEmptyExit && $activeTruckRow && ($activeTruckRow['job_type'] ?? '') === 'drop_off') {
                $isDropOffEmptyExit = true;
            }

            if ($isDropOffEmptyExit) {
                if ($plate === '') {
                    throw new Exception('Masukkan atau pilih Plat Nomor Truk yang menunggu di Gate-Out.');
                }
                if (!$activeTruckRow) {
                    throw new Exception("Truk {$plate} tidak ditemukan di dalam terminal atau sudah melakukan Gate-Out sebelumnya.");
                }
                $remBox = strtoupper(trim((string)($activeTruckRow['container_number'] ?? '')));
                // Cek apakah masih ada job Rampa Gudang LCL aktif untuk truk/muatan ini
                $chkCfsAct = $pdo->prepare("SELECT job_number, dock_ramp FROM cfs_jobs WHERE status IN ('IN_PROGRESS','PENDING') AND (container_number = ? OR tally_notes LIKE CONCAT('%', ?, '%')) LIMIT 1");
                $chkCfsAct->execute([$remBox ?: '__NONE__', $plate]);
                if ($cfsActRow = $chkCfsAct->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception("BELUM SELESAI DI RAMPA GUDANG LCL: Armada {$plate} masih aktif di Rampa {$cfsActRow['dock_ramp']} ({$cfsActRow['job_number']})! Klik 'Selesai' di halaman Gudang LCL terlebih dahulu sebelum Trigger Gate-Out.");
                }
                if ($remBox !== '' && !$isLclPickupOut) {
                    $stPendWo = $pdo->prepare("SELECT wo_number FROM work_orders WHERE container_number = ? AND wo_type = 'UNLOAD_TRUCK_TO_YARD' AND status IN ('QUEUED','IN_PROGRESS') LIMIT 1");
                    $stPendWo->execute([$remBox]);
                    $pendWoNo = $stPendWo->fetchColumn();
                    $stCSt = $pdo->prepare("SELECT status FROM containers WHERE container_number = ? LIMIT 1");
                    $stCSt->execute([$remBox]);
                    $cCurStat = $stCSt->fetchColumn();
                    if ($pendWoNo || $cCurStat === 'in_transit') {
                        throw new Exception("BELUM SELESAI BONGKAR: Kontainer {$remBox} masih di atas truk {$plate}" . ($pendWoNo ? " (Work Order {$pendWoNo})" : '') . "! Selesaikan Lift-Off di halaman Alat Berat terlebih dahulu sebelum Trigger Gate-Out.");
                    }
                }

                $outLane = function_exists('cidp_pick_gate_lane')
                    ? cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $reqOutLane ?: ($isLclPickupOut ? 'OUT-02' : 'OUT-03'), 'cargo_type' => $isLclPickupOut ? 'lcl' : 'empty', 'block' => $isLclPickupOut ? 'CFS' : 'EMPTY', 'job_type' => $isLclPickupOut ? 'pick_up' : 'drop_off'])
                    : ($reqOutLane ?: ($isLclPickupOut ? 'OUT-02' : 'OUT-03'));
                $eirOut = 'EIR-OUT-' . date('His') . '-' . rand(10, 99);
                $eirLoad = $isLclPickupOut ? 'FULL' : 'EMPTY';
                $eirFlow = $isLclPickupOut ? 'LCL_PICKUP_OUT' : 'DROP_OFF_EXIT';
                $eirCls  = $isLclPickupOut ? 'LCL_CARGO_OUT' : 'EMPTY_CHASSIS_OUT';
                $eirNote = $isLclPickupOut
                    ? 'Truk pengambil kargo LCL selesai muat di Rampa Gudang & keluar (Gate-Out Rp 0).'
                    : 'Truk pengantar selesai bongkar & keluar chassis kosong (Gate-Out Rp 0).';
                $outWt   = $isLclPickupOut ? (float)($activeTruckRow['weight_gross'] ?: 12500) : (float)($activeTruckRow['weight_tare'] ?: 12000);
                $pdo->prepare("INSERT INTO gate_eir
                    (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, classification_result, damage_notes, inspector_name)
                    VALUES (?, ?, ?, 'OUT', ?, ?, '-', '-', ?, 'GOOD', 'CLEAN', ?, ?, 'Petugas Gate Outbound')")
                    ->execute([$eirOut, $remBox ?: ($isLclPickupOut ? 'KARGO-LCL' : 'CHASSIS-KOSONG'), $plate, $eirLoad, $eirFlow, $outWt, $eirCls, $eirNote]);

                $outDestTxt = $isLclPickupOut ? "Selesai Gate-Out ({$outLane}) • Bawa Kargo LCL" : "Selesai Gate-Out ({$outLane}) • Chassis Kosong";
                $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), container_number = NULL, weight_gross = ?, destination = ? WHERE id = ?")
                    ->execute([$outLane, $outWt, $outDestTxt, $activeTruckRow['id']]);
                if ($isLclPickupOut && $remBox !== '') {
                    $pdo->prepare("UPDATE containers SET status = 'gate_out', lifecycle_state = 'DEPARTED', block = 'OUTSIDE', gate_out_time = NOW() WHERE container_number = ? AND booking_bl_number LIKE 'LCL-AMB%'")
                        ->execute([$remBox]);
                }
                $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE truck_plate = ? AND status IN ('BOOKED','CHECKED_IN')")
                    ->execute([$plate]);

                cidp_record_event($pdo, 'GATE_OUT', $remBox ?: '-', [
                    'equipment_id'    => $outLane,
                    'from_block'      => $activeTruckRow['target_block'] ?: 'YARD',
                    'to_block'        => 'OUTSIDE',
                    'flow_type'       => $eirFlow,
                    'billable_amount' => 0,
                    'actor_role'      => 'Petugas Gate Outbound',
                    'notes'           => "[{$outLane}] Trigger Pencocokan ANPR Gate-Out SUKSES: Truk {$plate} keluar ({$eirCls} • EIR {$eirOut}). Gate-Out bebas biaya (Rp 0).",
                ]);

                get_live_twin_state($pdo, true);
                echo json_encode([
                    'success'    => true,
                    'eir_number' => $eirOut,
                    'gate_lane'  => $outLane,
                    'message'    => "Trigger Gate-Out ({$outLane}) SUKSES! Plat ANPR {$plate} cocok & keluar " . ($isLclPickupOut ? 'membawa Kargo LCL' : 'sebagai Chassis Kosong') . " (EIR {$eirOut} • Bebas Biaya Gate-Out Rp 0).{$lagSuffix}",
                ]);
                break;
            }

            if ($cn === '') {
                throw new Exception('Pilih kontainer atau plat truk yang akan melakukan Trigger Gate-Out.');
            }
            if ($ocrCnOut !== '' && $ocrCnOut !== $cn && !$forceOverride) {
                throw new Exception("OCR GATE-OUT TIDAK COCOK: Kamera portal OUT membaca kontainer {$ocrCnOut}, berbeda dengan dokumen rilis {$cn}!");
            }

            $st = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $st->execute([$cn]);
            $ctr = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan di sistem.");
            }
            if ($ctr['flow_direction'] === 'EXPORT_FULL') {
                throw new Exception("ALUR FISIK: Kontainer Ekspor {$cn} tidak keluar kembali lewat Gate Truk Pabrik, melainkan diangkut menuju Pelabuhan Laut lewat modul '7. Kereta & Manifest'!");
            }

            $holdEval = cidp_recompute_container_holds($pdo, $cn);

            // HARD INTERLOCK ATURAN BISNIS GATE-OUT ISI: Wajib SPPB + D/O Released + Invoice Lunas!
            if ($ctr['load_status'] === 'FULL') {
                if (!empty($holdEval['holds'])) {
                    $humanReasons = [];
                    foreach ($holdEval['holds'] as $h) {
                        if ($h === 'SPPB_PENDING' || $h === 'CUSTOMS_RED_HOLD') $humanReasons[] = 'SPPB Bea Cukai belum terbit';
                        if ($h === 'DO_PENDING') $humanReasons[] = 'Delivery Order (D/O) Shipping Line belum dirilis';
                        if ($h === 'DO_EXPIRED') $humanReasons[] = 'Masa berlaku D/O sudah kadaluarsa';
                        if ($h === 'BILLING_UNPAID') $humanReasons[] = 'Tagihan Invoice belum lunas';
                    }
                    throw new Exception('DITOLAK GATE-OUT (HARD INTERLOCK): ' . implode(' • ', $humanReasons) . '. Penuhi seluruh syarat pelepasan terlebih dahulu!');
                }
            } else {
                if (!empty($holdEval['holds'])) {
                    throw new Exception('DITOLAK EMPTY GATE-OUT: Kontainer kosong masih berstatus HOLD (' . implode(', ', $holdEval['holds']) . ').');
                }
                if (!in_array($ctr['lifecycle_state'], ['RESERVED', 'AVAILABLE'], true)) {
                    throw new Exception("DITOLAK EMPTY GATE-OUT: Kontainer kosong {$cn} harus dialokasikan ke Release Order (RESERVED) terlebih dahulu!");
                }
            }
            cidp_assert_no_unresolved_errors($pdo, $cn, 'GATE-OUT KONTAINER', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);

            // WAJIB LOGIS SECARA FISIK & PENCOCOKAN GATE-OUT: Truk Penjemput + Lift-On + Plat ANPR cocok!
            $puStmt = $pdo->prepare("SELECT license_plate FROM trucks WHERE container_number = ? AND job_type = 'pick_up' AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
            $puStmt->execute([$cn]);
            $puPlate = $puStmt->fetchColumn();

            $loDoneCnt = (int)$pdo->query("SELECT
                (SELECT COUNT(*) FROM work_orders WHERE container_number = " . $pdo->quote($cn) . " AND wo_type = 'LOAD_YARD_TO_TRUCK' AND status = 'COMPLETED') +
                (SELECT COUNT(*) FROM yard_events WHERE container_number = " . $pdo->quote($cn) . " AND event_type = 'LIFT_ON_OUTBOUND')")->fetchColumn();

            if (!$puPlate && $loDoneCnt === 0) {
                throw new Exception("BELUM ADA TRUK PENJEMPUT: Kontainer {$cn} masih tertumpuk di Blok {$ctr['block']}! Masukkan dulu 'Truk Penjemput (Chassis Kosong)' di Jalur 2 Gate-In, lalu jalankan Lift-On di Alat Berat.");
            }
            if ($loDoneCnt === 0) {
                throw new Exception("BELUM DI-LIFT-ON KE TRUK PENJEMPUT: Truk penjemput {$puPlate} masih berupa chassis kosong di dalam yard! Jalankan Work Order Lift-On kontainer {$cn} ke truk {$puPlate} di halaman Alat Berat terlebih dahulu.");
            }
            if ($puPlate && $plate !== '' && strtoupper(trim((string)$puPlate)) !== $plate && !$forceOverride) {
                throw new Exception("ANPR GATE-OUT TIDAK COCOK: Sensor membaca plat {$plate}, sedangkan truk penjemput resmi {$cn} adalah {$puPlate}! Pastikan truk yang keluar sesuai.");
            }
            if ($plate === '') {
                $plate = $puPlate ?: 'B 9711 BKS';
            }

            $outLane = function_exists('cidp_pick_gate_lane')
                ? cidp_pick_gate_lane($pdo, 'OUT', ['lane' => $reqOutLane, 'cargo_type' => $ctr['cargo_type'] ?? 'dry', 'block' => $ctr['block'] ?? 'A', 'job_type' => 'pick_up'])
                : ($reqOutLane ?: 'OUT-01');

            $eirOut = 'EIR-OUT-' . date('His') . '-' . rand(10, 99);
            $newLife = ($ctr['load_status'] === 'EMPTY') ? 'EMPTY_GATE_OUT' : 'GATE_OUT';

            $pdo->prepare("INSERT INTO gate_eir
                (eir_number, container_number, truck_plate, direction, load_status, flow_type, shipping_line, seal_number, vgm_weight_kg, structural_condition, cleanliness_condition, classification_result, damage_notes, inspector_name)
                VALUES (?, ?, ?, 'OUT', ?, ?, ?, ?, ?, 'GOOD', 'CLEAN', ?, 'Pencocokan ANPR + OCR + Dual-Clearance Gate-Out lolos.', 'Petugas Gate Outbound')")
                ->execute([$eirOut, $cn, $plate, $ctr['load_status'], $ctr['flow_direction'], $ctr['shipping_line'], $ctr['seal_number'], (float)$ctr['gross_weight_kg'], $ctr['load_status'] === 'EMPTY' ? 'CLEAN_AVAILABLE' : 'FULL_OK']);

            $pdo->prepare("UPDATE trucks SET status = 'gate_out', gate_out_lane = ?, gate_out_time = NOW(), destination = ? WHERE (license_plate = ? OR container_number = ?) AND job_type = 'pick_up'")
                ->execute([$outLane, "Keluar {$outLane} -> Menuju Pabrik", $plate, $cn]);
            $pdo->prepare("UPDATE truck_appointments SET status = 'COMPLETED', completed_at = NOW() WHERE (container_number = ? OR truck_plate = ?) AND status IN ('BOOKED','CHECKED_IN')")
                ->execute([$cn, $plate]);

            $extraMsg = '';
            if ($ctr['load_status'] === 'FULL' && $ctr['flow_direction'] === 'IMPORT_FULL') {
                $extraMsg = ' ' . cidp_recycle_container_next_cycle($pdo, $ctr, 'IMPORT_GATE_OUT');
            } elseif ($ctr['load_status'] === 'EMPTY') {
                $pdo->prepare("UPDATE release_orders SET status = 'PICKED_UP' WHERE allocated_containers_csv LIKE ?")->execute(["%{$cn}%"]);
                $pdo->prepare("UPDATE street_turns SET status = 'DISPATCHED_TO_SHIPPER' WHERE container_number = ? AND status = 'APPROVED_RESERVED'")->execute([$cn]);
                $extraMsg = ' ' . cidp_recycle_container_next_cycle($pdo, $ctr, 'EMPTY_GATE_OUT');
            }

            cidp_record_event($pdo, 'GATE_OUT', $cn, [
                'equipment_id' => $outLane,
                'from_block'   => $ctr['block'],
                'to_block'     => 'OUTSIDE',
                'flow_type'    => $newLife,
                'actor_role'   => 'Petugas Gate Outbound',
                'notes'        => "[{$outLane}] Pencocokan Gate-Out SUKSES (Plat {$plate} • Box {$cn} • SPPB/DO/Billing OK). Palang {$outLane} dibuka, EIR: {$eirOut}.{$extraMsg}",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success'    => true,
                'eir_number' => $eirOut,
                'gate_lane'  => $outLane,
                'message'    => "Pencocokan Gate-Out ({$outLane}) SUKSES! Truk {$plate} keluar membawa {$cn} (EIR {$eirOut}). Palang {$outLane} terbuka otomatis.{$extraMsg}{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 3. WORK ORDER ALAT BERAT (UNLOADING -> TRUK ANTAR PULANG KOSONG | LOADING -> NAIK KE TRUK JEMPUT)
        // =====================================================================
        case 'execute_work_order': {
            $woId    = (int)($in['wo_id'] ?? 0);
            $eqIdIn  = trim((string)($in['equipment_id'] ?? ''));
            $opNmIn  = trim((string)($in['operator_name'] ?? ''));

            $st = $pdo->prepare("SELECT * FROM work_orders WHERE id = ? LIMIT 1");
            $st->execute([$woId]);
            $wo = $st->fetch(PDO::FETCH_ASSOC);
            if (!$wo) {
                throw new Exception('Work Order tidak ditemukan.');
            }
            $ruleBlk = strtoupper(trim((string)($wo['to_block'] ?: '')));
            if ($ruleBlk === '' || $ruleBlk === 'GATE_OUT') {
                $ruleBlk = strtoupper(explode('-', (string)($wo['from_location'] ?: 'A'))[0]);
            }
            $woResolved = cidp_resolve_block_operator($pdo, $ruleBlk, $eqIdIn !== '' ? $eqIdIn : ($wo['equipment_id'] ?: null), $opNmIn !== '' ? $opNmIn : null);
            $eqId = $woResolved['equipment_id'];
            $opNm = $woResolved['operator_name'];
            $cn = $wo['container_number'];
            $woNoteExtra = '';
            $woBillAmt   = 0.0;

            $cSizeSt = $pdo->prepare("SELECT size_type, consignee_shipper, owner_company FROM containers WHERE container_number = ? LIMIT 1");
            $cSizeSt->execute([$cn]);
            $cSizeRow = $cSizeSt->fetch(PDO::FETCH_ASSOC) ?: [];
            $is20Wo   = stripos((string)($cSizeRow['size_type'] ?? ''), '20') !== false;
            $railWoFee = $is20Wo ? 275000.0 : 375000.0;

            if (in_array($wo['wo_type'], ['UNLOAD_TRUCK_TO_YARD', 'UNLOAD_RAIL_TO_YARD', 'SHIFTING_YARD', 'MOVE_TO_INSPECTION', 'MOVE_TO_REPAIR'], true)) {
                $blk  = strtoupper((string)($wo['to_block'] ?: 'A'));
                $bay  = max(1, (int)($wo['to_bay'] ?: 1));
                $row  = max(1, (int)($wo['to_row'] ?: 1));
                $tier = max(1, (int)($wo['to_tier'] ?: 1));
                $vChk = yard_validate_slot($pdo, $blk, $bay, $row, $tier, $cn);
                if (!$vChk['ok']) {
                    $altSlot = yard_find_open_slot($pdo, $blk);
                    $blk  = $altSlot['block'];
                    $bay  = (int)$altSlot['bay'];
                    $row  = (int)$altSlot['row'];
                    $tier = (int)$altSlot['tier'];
                } else {
                    $blk  = $vChk['block'];
                    $bay  = (int)$vChk['bay'];
                    $row  = (int)$vChk['row'];
                    $tier = (int)$vChk['tier'];
                }
                $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ? WHERE container_number = ?")
                    ->execute([$blk, yard_format_coord($bay), yard_format_coord($row), yard_format_coord($tier), $cn]);

                // LOGIKA TRIGGER GATE-OUT: Setelah kontainer diturunkan (UNLOAD_TRUCK_TO_YARD),
                // truk pengantar diarahkan ke antrean tunggu Gate-Out (status = 'at_gate') untuk konfirmasi Trigger Gate-Out!
                if ($wo['wo_type'] === 'UNLOAD_TRUCK_TO_YARD') {
                    $pdo->prepare("UPDATE trucks SET status = 'at_gate', weight_gross = COALESCE(NULLIF(weight_tare,0), 12000), destination = ?, container_number = NULL WHERE container_number = ? AND job_type = 'drop_off' AND status <> 'gate_out'")
                        ->execute(["Menunggu Trigger Gate-Out (Selesai Antar {$cn})", $cn]);
                    $woNoteExtra = ' Truk pengantar selesai bongkar & kini menunggu konfirmasi di Trigger Gate-Out (Chassis Kosong).';
                }

                $holdInfo = cidp_recompute_container_holds($pdo, $cn);
                if ($holdInfo['lifecycle_state'] === 'AVAILABLE') {
                    cidp_auto_match_street_turns($pdo, $cn);
                }
                if (strtoupper($blk) === 'REEFER') {
                    $rfAuto = cidp_reefer_auto_plugin($pdo, $cn, ['source' => "Auto Lift-Off {$eqId} -> Blok REEFER"]);
                    if (!empty($rfAuto['socket_id'])) {
                        $woNoteExtra .= " Daya 380V otomatis tercolok di Soket {$rfAuto['socket_id']} (HW-23 aktif).";
                    }
                } elseif (strtoupper($blk) === 'CFS') {
                    $cfsAuto = cidp_cfs_assign_free_ramp_auto($pdo, [
                        'container_number' => $cn,
                        'job_type'         => 'STRIPPING',
                        'source'           => "Auto Lift-Off {$eqId} -> Rampa Gudang CFS",
                    ]);
                    $woNoteExtra .= " Rampa {$cfsAuto['dock_ramp']} ({$cfsAuto['job_number']}) otomatis aktif.";
                }
                if ($wo['wo_type'] === 'UNLOAD_RAIL_TO_YARD') {
                    cidp_sync_train_loads($pdo);
                    $invNoWo = cidp_accrue_smart_invoice($pdo, $cn, [
                        'billable_party' => $cSizeRow['consignee_shipper'] ?: ($cSizeRow['owner_company'] ?: 'Consignee / Shipper'),
                        'category'       => 'RAIL_UNLOADING',
                        'service_type'   => "Lift-Off Bongkar Gerbong KA ({$cn})",
                        'column'         => 'lolo_amount',
                        'amount'         => $railWoFee,
                    ]);
                    $woBillAmt   = $railWoFee;
                    $woNoteExtra = " Bongkar KA oleh {$eqId} + Truk Internal ke {$blk}-B{$bay}-R{$row}-T{$tier} & Invoice {$invNoWo} (Rp " . number_format($railWoFee, 0, ',', '.') . ") terbit.";
                }
            } elseif ($wo['wo_type'] === 'LOAD_YARD_TO_RAIL') {
                cidp_assert_no_unresolved_errors($pdo, $cn, 'MUAT KE GERBONG KA', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
                $pdo->prepare("UPDATE containers SET status = 'on_rail', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', block = 'RAIL', departure_mode = 'RAIL' WHERE container_number = ?")
                    ->execute([$cn]);
                cidp_sync_train_loads($pdo);
                $invNoWo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $cSizeRow['consignee_shipper'] ?: ($cSizeRow['owner_company'] ?: 'Shipper Ekspor'),
                    'category'       => 'RAIL_LOADING',
                    'service_type'   => "Lift-On Muat Gerbong KA ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $railWoFee,
                ]);
                $woBillAmt   = $railWoFee;
                $woNoteExtra = " Truk internal & {$eqId} selesai muat ke gerbong Siding KA & Invoice {$invNoWo} (Rp " . number_format($railWoFee, 0, ',', '.') . ") otomatis terbit.";
            } elseif ($wo['wo_type'] === 'LOAD_YARD_TO_TRUCK') {
                cidp_assert_no_unresolved_errors($pdo, $cn, 'LIFT-ON KE TRUK PENJEMPUT', ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
                $pdo->prepare("UPDATE trucks SET status = 'at_gate', weight_gross = weight_tare + COALESCE((SELECT gross_weight_kg FROM containers WHERE container_number = ? LIMIT 1), 22000), destination = 'Menunggu Trigger Gate-Out (Bawa Kontainer)' WHERE container_number = ? AND job_type = 'pick_up' AND status <> 'gate_out'")
                    ->execute([$cn, $cn]);
                cidp_record_event($pdo, 'LIFT_ON_OUTBOUND', $cn, [
                    'equipment_id' => $eqId, 'operator_name' => $opNm,
                    'actor_role' => 'Operator Alat', 'notes' => "Work Order {$wo['wo_number']}: Kontainer {$cn} berhasil di-Lift-On dari Yard ke atas Chassis Truk Penjemput & menuju antrean Trigger Gate-Out.",
                ]);
                $woNoteExtra = ' Kontainer sudah di atas Truk Penjemput & siap dikonfirmasi pada Trigger Gate-Out!';
            }

            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE id = ?")
                ->execute([$eqId, $opNm, $woId]);
            $woBlk = strtoupper((string)($wo['to_block'] ?: ($wo['from_block'] ?: 'A')));
            $woBay = max(1, (int)($wo['to_bay'] ?: ($wo['from_bay'] ?: 1)));
            $woRow = max(1, (int)($wo['to_row'] ?: ($wo['from_row'] ?: 1)));
            $woBlkCenters = [
                'A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0],
                'REEFER' => [770.0, 250.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'EMPTY' => [1005.0, 250.0],
                'RAIL' => [600.0, 615.0], 'CFS' => [145.0, 308.0],
            ];
            $woBase = $woBlkCenters[$woBlk] ?? [490.0, 470.0];
            $isYardBlk = in_array($woBlk, ['A', 'B', 'C', 'D', 'REEFER', 'E', 'DG', 'EMPTY'], true);
            $woGpsX = $isYardBlk ? round($woBase[0] + (($woBay - 1) % 3 - 1) * 51.18, 1) : $woBase[0];
            $woGpsY = ($isYardBlk && !in_array($eqId, ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true))
                ? round($woBase[1] + (($woRow - 1) % 4 - 1.5) * 33.58, 1)
                : $woBase[1];
            $pdo->prepare("UPDATE equipment SET status = 'active', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, hours_today = hours_today + 0.2, last_updated = NOW() WHERE equipment_id = ?")
                ->execute([$opNm, $woBlk, $woGpsX, $woGpsY, $eqId]);

            cidp_record_event($pdo, 'WORK_ORDER_COMPLETED', $cn, [
                'equipment_id' => $eqId, 'to_block' => $wo['to_block'], 'operator_name' => $opNm,
                'actor_role' => 'Operator Alat', 'billable_amount' => $woBillAmt,
                'notes' => "Work Order {$wo['wo_number']} ({$wo['wo_type']}) selesai oleh {$eqId} ({$opNm}).{$woNoteExtra}",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Work Order {$wo['wo_number']} ({$cn}) selesai oleh {$eqId} ({$opNm})!{$woNoteExtra}{$lagSuffix}",
            ]);
            break;
        }

        // =====================================================================
        // 4. CUSTOMS (PIB/SPPB & PEB/NPE) DAN DELIVERY ORDER (D/O RELEASE)
        // =====================================================================
        case 'update_customs_clearance': {
            cidp_enforce_api_capability('customs_release', 'Keputusan Customs Clearance');
            $cn         = strtoupper(trim($in['container_number'] ?? ''));
            $actionType = strtoupper(trim($in['clearance_action'] ?? 'EVALUATE_RISK')); // EVALUATE_RISK | BATCH_EVALUATE_RISK | APPROVE_BEHANDLE_LHP | ISSUE_NHI_HOLD | APPROVE_CLEARANCE

            if ($actionType === 'BATCH_EVALUATE_RISK' || $cn === 'ALL') {
                $pendingRows = $pdo->query("SELECT container_number FROM containers WHERE load_status = 'FULL' AND status IN ('in_yard','in_transit','on_rail') AND COALESCE(customs_status,'') <> 'SPPB_CLEARED'")->fetchAll(PDO::FETCH_COLUMN);
                $cntGreen = 0;
                $cntRed   = 0;
                foreach ($pendingRows as $pCn) {
                    $ev = cidp_apply_ceisa_risk_decision($pdo, (string)$pCn, ['issue_green_clearance' => true, 'source' => 'BATCH_CEISA_ENGINE']);
                    if (($ev['lane'] ?? '') === 'RED') $cntRed++;
                    else $cntGreen++;
                }
                get_live_twin_state($pdo, true);
                echo json_encode([
                    'success' => true,
                    'message' => 'Mesin Manajemen Risiko CEISA 4.0 selesai memproses ' . count($pendingRows) . " kontainer: {$cntGreen} Jalur Hijau (Auto-SPPB/NPE) & {$cntRed} Jalur Merah (SPJM -> Behandle Blok E).",
                ]);
                break;
            }

            if ($cn === '') {
                throw new Exception('Nomor kontainer wajib diisi.');
            }

            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan.");
            }

            $docType = ($ctr['flow_direction'] === 'EXPORT_FULL') ? 'PEB' : 'PIB';
            $clrType = ($docType === 'PEB') ? 'NPE' : 'SPPB';

            if ($actionType === 'EVALUATE_RISK') {
                $ev = cidp_apply_ceisa_risk_decision($pdo, $cn, ['issue_green_clearance' => true, 'source' => 'CEISA_RISK_ENGINE']);
                $msg = $ev['message'] ?? "Evaluasi Risiko CEISA 4.0 selesai untuk {$cn}.";
            } elseif ($actionType === 'SET_RED_LANE' || $actionType === 'ISSUE_NHI_HOLD') {
                $nhiReason = trim((string)($in['nhi_reason'] ?? 'Nota Hasil Intelijen (NHI) P2 DJBC / Temuan Citra X-Ray'));
                $ev = cidp_apply_ceisa_risk_decision($pdo, $cn, ['nhi_reason' => $nhiReason, 'source' => 'NHI_INTELLIGENCE']);
                $msg = $ev['message'] ?? "NHI Jalur Merah diterbitkan untuk {$cn}.";
            } elseif ($actionType === 'APPROVE_BEHANDLE_LHP') {
                // Wajib pastikan Work Order MOVE_TO_INSPECTION sudah dieksekusi & tidak ada error sensor terbuka
                cidp_assert_no_unresolved_errors($pdo, $cn, 'PERSETUJUAN LHP BEHANDLE & SPPB', ['check_customs_hold' => false, 'check_customs_wo' => true]);
                $lhpNotes = trim((string)($in['lhp_notes'] ?? 'Fisik barang sesuai pemberitahuan PIB, jumlah & jenis kemasan cocok, X-Ray bersih.'));
                $lhpNo    = 'LHP-' . date('ymd') . '-' . rand(100, 999) . '/KPU.01';
                $clrNo    = $clrType . '-' . date('ymd') . '-' . rand(100, 999);
                $lhpSummary = mb_strimwidth("[{$lhpNo} DISETUJUI PFPB] {$lhpNotes}", 0, 250, '...');

                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ? WHERE container_number = ?")
                    ->execute([$clrNo, $cn]);
                $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'SPPB_CLEARED' WHERE container_number = ?")->execute([$cn]);
                $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'CLEARED' WHERE container_origin = ?")->execute([$cn]);
                $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, inspection_required, inspection_notes, clearance_type, clearance_number, status, cleared_at)
                    VALUES (?, ?, ?, ?, ?, 'RED', 1, 1, ?, ?, ?, 'CLEARED', NOW())
                    ON DUPLICATE KEY UPDATE tax_paid = 1, inspection_notes = VALUES(inspection_notes), clearance_type = VALUES(clearance_type), clearance_number = VALUES(clearance_number), status = 'CLEARED', cleared_at = NOW()")
                    ->execute([$cn, $docType, $ctr['customs_doc_no'] ?: ($docType . '-' . rand(1000, 9999)), $ctr['booking_bl_number'], $ctr['consignee_shipper'] ?: $ctr['owner_company'], $lhpSummary, $clrType, $clrNo]);

                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                cidp_record_event($pdo, 'BEHANDLE_LHP_APPROVED', $cn, [
                    'flow_type' => $ctr['flow_direction'], 'actor_role' => 'Pemeriksa Fisik PFPB Bea Cukai',
                    'notes' => "Laporan Hasil Pemeriksaan ({$lhpNo}) disetujui -> {$clrType} {$clrNo} terbit untuk {$cn}. Status: {$holdAfter['lifecycle_state']}.",
                ]);
                $msg = "LHP Pemeriksaan Fisik ({$lhpNo}) disetujui! {$clrType} ({$clrNo}) resmi terbit untuk {$cn} pasca-Behandle.";
            } else {
                if (($ctr['customs_lane'] ?? '') === 'RED' || ($ctr['customs_status'] ?? '') === 'RED_LANE_CHECK') {
                    throw new Exception("DITOLAK BYPASS JALUR MERAH: Kontainer {$cn} ditetapkan Jalur Merah (SPJM) — tidak bisa rilis SPPB langsung tanpa melalui Pemeriksaan Fisik Behandle & Persetujuan LHP PFPB!");
                }
                cidp_assert_no_unresolved_errors($pdo, $cn, 'PENERBITAN ' . $clrType, ['check_customs_hold' => false]);
                $clrNo = $clrType . '-' . date('ymd') . '-' . rand(100, 999);
                $pdo->prepare("UPDATE containers SET customs_status = 'SPPB_CLEARED', sppb_npe_no = ?, customs_lane = 'GREEN' WHERE container_number = ?")
                    ->execute([$clrNo, $cn]);
                $pdo->prepare("UPDATE cfs_jobs SET customs_status = 'SPPB_CLEARED' WHERE container_number = ?")->execute([$cn]);
                $pdo->prepare("UPDATE cfs_pallets SET customs_status = 'CLEARED' WHERE container_origin = ?")->execute([$cn]);
                $pdo->prepare("INSERT INTO customs_docs (container_number, doc_type, doc_number, booking_bl_number, consignee_shipper, lane, tax_paid, clearance_type, clearance_number, status, cleared_at)
                    VALUES (?, ?, ?, ?, ?, 'GREEN', 1, ?, ?, 'CLEARED', NOW())
                    ON DUPLICATE KEY UPDATE tax_paid = 1, clearance_type = VALUES(clearance_type), clearance_number = VALUES(clearance_number), status = 'CLEARED', cleared_at = NOW()")
                    ->execute([$cn, $docType, $ctr['customs_doc_no'] ?: ($docType . '-' . rand(1000, 9999)), $ctr['booking_bl_number'], $ctr['consignee_shipper'], $clrType, $clrNo]);

                if ($docType === 'PEB' && !empty($ctr['booking_bl_number'])) {
                    $pdo->prepare("UPDATE bookings_bl SET peb_status = 'NPE_ISSUED' WHERE doc_number = ?")->execute([$ctr['booking_bl_number']]);
                }

                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                cidp_record_event($pdo, $clrType . '_ISSUED', $cn, [
                    'flow_type' => $ctr['flow_direction'], 'actor_role' => 'Bea Cukai',
                    'notes' => "Dokumen {$clrType} ({$clrNo}) resmi diterbitkan untuk {$cn}. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
                ]);
                $msg = "Persetujuan {$clrType} ({$clrNo}) Jalur Hijau berhasil diterbitkan untuk kontainer {$cn}!";
            }

            get_live_twin_state($pdo, true);
            echo json_encode(['success' => true, 'message' => $msg]);
            break;
        }

        case 'release_delivery_order': {
            $cn   = strtoupper(trim($in['container_number'] ?? ''));
            $days = max(3, (int)($in['extend_days'] ?? 7));
            if ($cn === '') {
                throw new Exception('Nomor kontainer wajib dipilih.');
            }
            $validUntil = date('Y-m-d', strtotime("+{$days} days"));
            $doNo = 'DO-REL-' . substr($cn, -5);

            $stC = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $stC->execute([$cn]);
            $ctr = $stC->fetch(PDO::FETCH_ASSOC);
            if (!$ctr) {
                throw new Exception("Kontainer {$cn} tidak ditemukan.");
            }
            cidp_assert_no_unresolved_errors($pdo, $cn, 'RILIS DELIVERY ORDER (D/O)', ['check_customs_hold' => true, 'check_customs_wo' => true]);

            $pdo->prepare("UPDATE containers SET do_status = 'RELEASED', do_number = COALESCE(NULLIF(do_number,''), ?), do_valid_until = ? WHERE container_number = ?")
                ->execute([$doNo, $validUntil, $cn]);
            $pdo->prepare("INSERT INTO delivery_orders (do_number, bl_number, container_number, shipping_line, consignee, valid_until, status, released_at)
                VALUES (?, ?, ?, ?, ?, ?, 'RELEASED', NOW())
                ON DUPLICATE KEY UPDATE status = 'RELEASED', valid_until = VALUES(valid_until), released_at = NOW()")
                ->execute([$ctr['do_number'] ?: $doNo, $ctr['booking_bl_number'] ?: ('BL-' . substr($cn, 0, 6)), $cn, $ctr['shipping_line'] ?: 'Maersk Line', $ctr['consignee_shipper'] ?: 'Consignee', $validUntil]);

            $holdAfter = cidp_recompute_container_holds($pdo, $cn);
            cidp_record_event($pdo, 'DO_RELEASED_BY_LINE', $cn, [
                'flow_type' => 'IMPORT_FULL', 'actor_role' => 'Shipping Line',
                'notes' => "Delivery Order (D/O) dirilis oleh {$ctr['shipping_line']} berlaku s/d {$validUntil}. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Delivery Order (D/O) untuk {$cn} berhasil dirilis oleh Shipping Line (berlaku s/d {$validUntil}).",
            ]);
            break;
        }

        // =====================================================================
        // 5. MODUL UTAMA EMPTY CONTAINER MANAGEMENT (REPAIR, RELEASE, STREET TURN, REPOSISI)
        // =====================================================================
        case 'complete_repair_cleaning': {
            $repId = (int)($in['repair_id'] ?? 0);
            $cn    = strtoupper(trim($in['container_number'] ?? ''));
            $repCost = 0.0;
            $repSvc  = 'CLEANING';
            $repNo   = '';

            if ($repId > 0) {
                $st = $pdo->prepare("SELECT * FROM repair_orders WHERE id = ? LIMIT 1");
                $st->execute([$repId]);
                $rep = $st->fetch(PDO::FETCH_ASSOC);
                if ($rep) {
                    $cn      = $rep['container_number'];
                    $repCost = (float)($rep['estimated_cost'] ?? 350000);
                    $repSvc  = (string)($rep['service_type'] ?? 'CLEANING');
                    $repNo   = (string)($rep['order_no'] ?? ('EOR-' . $repId));
                    $pdo->prepare("UPDATE repair_orders SET status = 'COMPLETED_AVAILABLE', completed_at = NOW() WHERE id = ?")->execute([$repId]);
                }
            }
            if ($cn === '') {
                throw new Exception('Kontainer kosong tidak ditemukan.');
            }
            if ($repCost <= 0) {
                $stCost = $pdo->prepare("SELECT COALESCE(SUM(estimated_cost), 350000), MAX(order_no), MAX(service_type) FROM repair_orders WHERE container_number = ? AND status <> 'COMPLETED_AVAILABLE'");
                $stCost->execute([$cn]);
                [$sumC, $ordN, $sTyp] = $stCost->fetch(PDO::FETCH_NUM) ?: [350000, 'EOR', 'CLEANING'];
                $repCost = max(250000.0, (float)$sumC);
                $repNo   = $ordN ?: ('EOR-' . substr($cn, -4));
                $repSvc  = $sTyp ?: 'CLEANING';
            }

            $pdo->prepare("UPDATE repair_orders SET status = 'COMPLETED_AVAILABLE', completed_at = NOW() WHERE container_number = ?")->execute([$cn]);
            $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND wo_type = 'MOVE_TO_REPAIR' AND status IN ('QUEUED', 'IN_PROGRESS')")->execute([$cn]);
            $pdo->prepare("UPDATE containers SET empty_grade = 'CLEAN_AVAILABLE', lifecycle_state = 'AVAILABLE' WHERE container_number = ?")->execute([$cn]);

            $invEor = accrue_billing($pdo, $cn, "Cleaning & Repair EIR ({$repNo} • {$repSvc})", 'cleaning_repair_amount', $repCost);
            cidp_recompute_container_holds($pdo, $cn);
            $matched = cidp_auto_match_street_turns($pdo, $cn);

            cidp_record_event($pdo, 'EMPTY_CLEAN_AVAILABLE', $cn, [
                'flow_type' => 'EMPTY_RETURN', 'actor_role' => 'Workshop Empty Depot', 'billable_amount' => $repCost,
                'notes' => "Pencucian/perbaikan ({$repNo}) selesai. Kontainer kosong {$cn} berstatus AVAILABLE (IICL-6 Ready) & Faktur EoR {$invEor} (Rp " . number_format($repCost, 0, ',', '.') . ") terbit." . ($matched > 0 ? ' Kandidat Street Turn otomatis ditemukan!' : ''),
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Kontainer {$cn} selesai dicuci/diperbaiki -> masuk stok AVAILABLE! Faktur EoR {$invEor} (Rp " . number_format($repCost, 0, ',', '.') . " + PPN) otomatis terbit di Billing." . ($matched > 0 ? ' Sistem juga menemukan Booking Ekspor yang cocok untuk Street Turn.' : ''),
            ]);
            break;
        }

        case 'allocate_empty_release': {
            $roId = (int)($in['ro_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM release_orders WHERE id = ? LIMIT 1");
            $st->execute([$roId]);
            $ro = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ro) {
                throw new Exception('Release Order tidak ditemukan.');
            }

            $needed = max(0, (int)$ro['qty_requested'] - (int)$ro['qty_allocated']);
            if ($needed <= 0) {
                throw new Exception("Release Order {$ro['ro_number']} sudah terpenuhi penuh.");
            }

            $is20 = strpos(strtoupper($ro['size_type']), '20') !== false;
            $szLike = $is20 ? '%20%' : '%40%';

            // Alokasi stok AVAILABLE sesuai Shipping Line & ukuran dengan prioritas FIFO (gate_in_time terlama), bebas kerusakan/anomali
            $candSt = $pdo->prepare("SELECT * FROM containers
                WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE'
                  AND COALESCE(hold_flags, '') IN ('', 'BILLING_UNPAID')
                  AND shipping_line = ? AND UPPER(size_type) LIKE ?
                ORDER BY COALESCE(gate_in_time, '2020-01-01') ASC, id ASC LIMIT " . ($needed + 10));
            $candSt->execute([$ro['shipping_line'], $szLike]);
            $rawCands = $candSt->fetchAll(PDO::FETCH_ASSOC);
            $cands = [];
            foreach ($rawCands as $rc) {
                if (!empty(cidp_get_unresolved_container_errors($pdo, $rc['container_number']))) {
                    continue;
                }
                $cands[] = $rc;
                if (count($cands) >= $needed) break;
            }

            if (empty($cands)) {
                throw new Exception("Stok kontainer kosong AVAILABLE milik {$ro['shipping_line']} ({$ro['size_type']}) sedang habis! Selesaikan Repair/Cleaning atau ajukan Reposisi Pasokan.");
            }

            $allocatedList = array_filter(array_map('trim', explode(',', (string)$ro['allocated_containers_csv'])));
            foreach ($cands as $c) {
                $cn = $c['container_number'];
                $allocatedList[] = $cn;
                $pdo->prepare("UPDATE containers SET lifecycle_state = 'RESERVED', flow_direction = 'EMPTY_RELEASE', booking_bl_number = ?, consignee_shipper = ? WHERE id = ?")
                    ->execute([$ro['booking_number'], $ro['shipper'], $c['id']]);

                // Buat slot Appointment penjemputan Empty (Lift-On baru dibuat saat Truk Chassis Kosong masuk Gate-In!)
                $aptNo = 'APT-RO-' . substr($cn, -4) . '-' . rand(10, 99);
                $puPlate = sprintf('B %d CKR', rand(9501, 9989));
                $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                    VALUES (?, ?, 'Sopir Penjemput Empty', 'PT Haulage Shipper', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 2 HOUR, 'IN-04', 'BOOKED')")
                    ->execute([$aptNo, $puPlate, $cn, $ro['ro_number']]);

                cidp_record_event($pdo, 'EMPTY_RESERVED_FOR_EXPORT', $cn, [
                    'flow_type' => 'EMPTY_RELEASE', 'actor_role' => 'Planner Empty Depot',
                    'notes' => "Alokasi FIFO mengikat {$cn} ke Release Order {$ro['ro_number']} (RESERVED). Menunggu Truk Penjemput ({$puPlate} - Chassis Kosong) masuk Gate-In.",
                ]);
            }

            $newAllocCnt = count($allocatedList);
            $newStat = ($newAllocCnt >= (int)$ro['qty_requested']) ? 'ALLOCATED' : 'OPEN';
            $pdo->prepare("UPDATE release_orders SET qty_allocated = ?, allocated_containers_csv = ?, status = ? WHERE id = ?")
                ->execute([$newAllocCnt, implode(', ', $allocatedList), $newStat, $roId]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => count($cands) . " kontainer kosong berhasil dialokasikan (FIFO -> RESERVED) ke Release Order {$ro['ro_number']}: " . implode(', ', array_column($cands, 'container_number')),
            ]);
            break;
        }

        case 'approve_street_turn': {
            $stId = (int)($in['st_id'] ?? 0);
            $q = $pdo->prepare("SELECT * FROM street_turns WHERE id = ? LIMIT 1");
            $q->execute([$stId]);
            $stRow = $q->fetch(PDO::FETCH_ASSOC);
            if (!$stRow) {
                throw new Exception('Data kandidat Street Turn tidak ditemukan.');
            }
            $cn = $stRow['container_number'];

            // Validasi syarat Street Turn (Section 3.5 & 6): lolos inspeksi EIR + tidak sedang rusak
            $cChk = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
            $cChk->execute([$cn]);
            $ctr = $cChk->fetch(PDO::FETCH_ASSOC);
            if (!$ctr || $ctr['empty_grade'] !== 'CLEAN_AVAILABLE') {
                throw new Exception("DITOLAK STREET TURN: Kontainer {$cn} belum lolos inspeksi kondisi bersih/layak muat (CLEAN_AVAILABLE)!");
            }

            $pdo->prepare("UPDATE street_turns SET line_approval = 'APPROVED', status = 'APPROVED_RESERVED', approved_at = NOW() WHERE id = ?")->execute([$stId]);
            $pdo->prepare("UPDATE containers SET lifecycle_state = 'RESERVED', flow_direction = 'STREET_TURN', booking_bl_number = ?, consignee_shipper = ? WHERE container_number = ?")
                ->execute([$stRow['to_export_booking'], $stRow['to_shipper'], $cn]);
            $pdo->prepare("UPDATE return_instructions SET status = 'STREET_TURNED' WHERE container_number = ?")->execute([$cn]);

            // Buat slot Appointment penjemputan Street Turn (Lift-On baru dibuat saat Truk Chassis Kosong masuk Gate-In!)
            $aptNo = 'APT-ST-' . substr($cn, -4) . '-' . rand(10, 99);
            $puPlate = sprintf('B %d BKS', rand(9501, 9989));
            $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                VALUES (?, ?, 'Sopir Street Turn', 'PT Ekspedisi Ekspor', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 2 HOUR, 'IN-04', 'BOOKED')")
                ->execute([$aptNo, $puPlate, $cn, $stRow['to_export_booking']]);

            cidp_record_event($pdo, 'STREET_TURN_APPROVED', $cn, [
                'flow_type' => 'STREET_TURN', 'actor_role' => 'Shipping Line',
                'notes' => "Street Turn {$stRow['st_number']} disetujui {$stRow['shipping_line']}! Status RESERVED — menunggu Truk Penjemput ({$puPlate} - Chassis Kosong) masuk Gate-In.",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Street Turn {$stRow['st_number']} ({$cn}) resmi disetujui {$stRow['shipping_line']}! Status berubah menjadi RESERVED untuk Booking {$stRow['to_export_booking']} (Hemat 1 perjalanan kosong).",
            ]);
            break;
        }

        case 'create_reposition_order': {
            $line = trim($in['shipping_line'] ?? 'Maersk Line');
            $dir  = strtoupper(trim($in['direction'] ?? 'SURPLUS_OUT_TO_PORT'));
            $mode = strtoupper(trim($in['transport_mode'] ?? 'RAIL'));
            $size = trim($in['size_type'] ?? '40FT HIGH CUBE');
            $qty  = max(1, (int)($in['qty_containers'] ?? 2));
            $is20Repo = stripos($size, '20') !== false;
            $isoRepo  = $is20Repo ? '22G1' : '45G1';

            $repoNo = 'REPO-' . date('His') . '-' . rand(10, 99);
            $orig   = ($dir === 'SURPLUS_OUT_TO_PORT') ? 'CIDP Cikarang Dry Port' : 'Pelabuhan Tanjung Priok';
            $dest   = ($dir === 'SURPLUS_OUT_TO_PORT') ? 'Pelabuhan Tanjung Priok' : 'CIDP Cikarang Dry Port';
            $picked = [];
            $followUpNote = '';

            if ($dir === 'SURPLUS_OUT_TO_PORT') {
                $cand = $pdo->prepare("SELECT id, container_number, block FROM containers WHERE load_status = 'EMPTY' AND status = 'in_yard' AND lifecycle_state = 'AVAILABLE' AND shipping_line = ? ORDER BY id ASC LIMIT {$qty}");
                $cand->execute([$line]);
                $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
                foreach ($cand->fetchAll(PDO::FETCH_ASSOC) as $idxRp => $r) {
                    $cnRp = $r['container_number'];
                    $picked[] = $cnRp;
                    $pdo->prepare("UPDATE containers SET flow_direction = 'REPOSITION', lifecycle_state = 'RESERVED', departure_mode = ?, booking_bl_number = ? WHERE id = ?")
                        ->execute([$mode, $repoNo, $r['id']]);

                    if ($mode === 'RAIL') {
                        $woRp = 'WO-RPO-' . date('His') . '-' . ($idxRp + 1);
                        $pdo->prepare("INSERT INTO work_orders (wo_number, container_number, wo_type, priority, from_location, to_block, equipment_id, operator_name, status, notes)
                            VALUES (?, ?, 'LOAD_YARD_TO_RAIL', 'NORMAL', ?, 'RAIL', ?, ?, 'QUEUED', ?)")
                            ->execute([$woRp, $cnRp, $r['block'] ?: 'EMPTY', $railRule['equipment_id'], $railRule['operator_name'], "Muat kontainer reposisi {$repoNo} ({$line}) ke gerbong Siding KA"]);
                        accrue_billing($pdo, $cnRp, "Handling Reposisi Empty via KA ({$repoNo})", 'lolo_amount', $is20Repo ? 225000 : 325000);
                    } else {
                        $aptRp = 'APT-RPO-' . substr($cnRp, -4) . '-' . rand(10, 99);
                        $plRp  = sprintf('B %d RPO', rand(9101, 9499));
                        $pdo->prepare("INSERT IGNORE INTO truck_appointments (appointment_code, truck_plate, driver_name, trucking_company, appointment_type, container_number, booking_or_ro_number, slot_start, slot_end, gate_lane, status)
                            VALUES (?, ?, 'Sopir Reposisi Empty', 'PT Haulage Reposisi', 'EMPTY_PICKUP', ?, ?, NOW(), NOW() + INTERVAL 3 HOUR, 'IN-05', 'BOOKED')")
                            ->execute([$aptRp, $plRp, $cnRp, $repoNo]);
                        accrue_billing($pdo, $cnRp, "Handling Reposisi Empty via Truk ({$repoNo})", 'lolo_amount', $is20Repo ? 200000 : 275000);
                    }
                    cidp_recompute_container_holds($pdo, $cnRp);
                }
                $followUpNote = !empty($picked)
                    ? ($mode === 'RAIL' ? ' Work Order muat kereta (RTG-01) diterbitkan di Alat Berat / Intermodal.' : ' Jadwal truk penjemput siap dipicu di halaman Trucking -> Gate-In -> Lift-On RS-04 -> Gate-Out.')
                    : ' (Stok AVAILABLE sedang kosong, dicatat sebagai REQUESTED).';
            } else {
                // DEFICIT_IN_FROM_PORT: Buat pasokan kontainer kosong masuk nyata ke Pre-Advice / Rail Inbound!
                $pfxMap = ['Maersk Line' => 'MSKU', 'MSC' => 'MSCU', 'CMA CGM' => 'CMAU', 'Evergreen' => 'EGHU', 'ONE' => 'ONEU', 'Hapag-Lloyd' => 'HLCU'];
                $pfx = $pfxMap[$line] ?? 'TEMU';
                for ($k = 0; $k < $qty; $k++) {
                    $newCn = $pfx . rand(3100000, 8999999);
                    $picked[] = $newCn;
                    $plIn = sprintf('B %d EPY', rand(9501, 9899));
                    $pgCode = 'PA-RPO-' . date('His') . '-' . ($k + 1);
                    if ($mode === 'RAIL') {
                        $pdo->prepare("INSERT IGNORE INTO containers (container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, owner_company, consignee_shipper, booking_bl_number, block, status, lifecycle_state, empty_grade, arrival_mode, customs_status, do_status, gross_weight_kg)
                            VALUES (?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, ?, 'RAIL', 'on_rail', 'EMPTY_GATE_IN', 'CLEAN_AVAILABLE', 'RAIL', 'SPPB_CLEARED', 'RELEASED', ?)")
                            ->execute([$newCn, $isoRepo, $size, $line, $line, $line, $repoNo, $is20Repo ? 2300 : 3800]);
                    } else {
                        $pdo->prepare("INSERT IGNORE INTO containers (container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, owner_company, consignee_shipper, booking_bl_number, block, status, lifecycle_state, empty_grade, arrival_mode, customs_status, do_status, gross_weight_kg)
                            VALUES (?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, ?, 'EMPTY', 'expected', 'EXPECTED', 'CLEAN_AVAILABLE', 'TRUCK', 'SPPB_CLEARED', 'RELEASED', ?)")
                            ->execute([$newCn, $isoRepo, $size, $line, $line, $line, $repoNo, $is20Repo ? 2300 : 3800]);
                        $pdo->prepare("INSERT IGNORE INTO preadvice (pre_gate_code, truck_plate, driver_name, company, container_number, iso_code, size_type, cargo_type, load_status, flow_direction, shipping_line, booking_bl_number, consignee_shipper, target_block, arrival_mode, declared_weight_kg, actual_weight_kg, status)
                            VALUES (?, ?, 'Sopir Pasokan Empty', 'PT Depo Haulage Priok', ?, ?, ?, 'empty', 'EMPTY', 'EMPTY_RETURN', ?, ?, ?, 'EMPTY', 'TRUCK', ?, ?, 'SCHEDULED')")
                            ->execute([$pgCode, $plIn, $newCn, $isoRepo, $size, $line, $repoNo, $line, $is20Repo ? 2300 : 3800, $is20Repo ? 2300 : 3800]);
                    }
                }
                if ($mode === 'RAIL') {
                    cidp_sync_train_loads($pdo);
                }
                $followUpNote = ($mode === 'RAIL')
                    ? ' Pasokan Empty telah masuk di rangkaian KA Inbound siap bongkar ke Yard.'
                    : ' Truk pasokan Empty telah masuk daftar antrean fleksibel di halaman Trucking siap Gate-In!';
            }

            $stat = !empty($picked) ? 'IN_TRANSIT' : 'REQUESTED';
            $pdo->prepare("INSERT INTO reposition_orders (repo_number, shipping_line, direction, transport_mode, origin, destination, size_type, qty_containers, containers_csv, reason, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $repoNo, $line, $dir, $mode, $orig, $dest, $size, $qty,
                    !empty($picked) ? implode(', ', $picked) : null,
                    $dir === 'SURPLUS_OUT_TO_PORT' ? 'Penyeimbangan stok empty melebihi batas maksimum' : 'Permintaan pasokan stok empty di bawah batas minimum',
                    $stat
                ]);

            cidp_record_event($pdo, 'REPOSITION_ORDER_CREATED', $picked[0] ?? '-', [
                'flow_type' => 'REPOSITION', 'actor_role' => 'Planner Empty Depot',
                'notes' => "Order Reposisi {$repoNo} ({$dir}) untuk {$line} via {$mode}: " . (!empty($picked) ? implode(', ', $picked) : '-') . ".{$followUpNote}",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Order Reposisi {$repoNo} ({$line} • " . count($picked) . "/{$qty} unit {$size}) via {$mode} siap diproses!{$followUpNote}",
            ]);
            break;
        }

        // =====================================================================
        // 6. RAIL / TRANSPORT PLANNING & KONFIRMASI GATE-IN PELABUHAN (ALUR 3.2.6-8)
        // =====================================================================
        case 'dispatch_manifest_to_port': {
            $mode   = strtoupper(trim($in['transport_mode'] ?? 'RAIL'));
            $carrier= trim($in['carrier_unit'] ?? ($mode === 'RAIL' ? 'KA 2519 (30 GD)' : 'Konvoi Haulage Priok'));
            $cList  = $in['containers'] ?? [];
            if (is_string($cList)) {
                $cList = array_filter(array_map('trim', explode(',', $cList)));
            }
            if (empty($cList)) {
                // Ambil otomatis kontainer ekspor isi yang sudah NPE / SPPB_CLEARED berdasarkan prioritas Closing Time terdekat!
                $autoSt = $pdo->query("SELECT container_number FROM containers
                    WHERE flow_direction = 'EXPORT_FULL' AND status IN ('in_yard','on_rail') AND customs_status = 'SPPB_CLEARED'
                    ORDER BY COALESCE(vessel_closing_time, '2099-12-31') ASC LIMIT 6");
                $cList = $autoSt->fetchAll(PDO::FETCH_COLUMN);
            }
            if (empty($cList)) {
                throw new Exception('Belum ada kontainer Ekspor Isi yang sudah terbit NPE untuk diberangkatkan ke pelabuhan!');
            }

            $mnfNo = 'MNF-' . ($mode === 'RAIL' ? 'RAIL' : 'TRK') . '-' . date('His');
            foreach ($cList as $cn) {
                cidp_assert_no_unresolved_errors($pdo, (string)$cn, 'KEBERANGKATAN MANIFEST', ['check_customs_hold' => true, 'check_customs_wo' => true]);
            }
            foreach ($cList as $cn) {
                $pdo->prepare("UPDATE containers SET status = 'departed', lifecycle_state = 'DEPARTED', departure_mode = ? WHERE container_number = ?")
                    ->execute([$mode, $cn]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', completed_at = NOW() WHERE container_number = ? AND status <> 'COMPLETED'")
                    ->execute([$cn]);
                if ($mode === 'RAIL') {
                    $cSzSt = $pdo->prepare("SELECT size_type, consignee_shipper, owner_company FROM containers WHERE container_number = ? LIMIT 1");
                    $cSzSt->execute([$cn]);
                    $cSz = $cSzSt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $is20R = stripos((string)($cSz['size_type'] ?? ''), '20') !== false;
                    $railHaulFee = $is20R ? 1250000.0 : 1850000.0;
                    $chkHaul = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND invoice_category IN ('RAIL_HAULAGE','EXPORT_INTERMODAL_CYCLE')");
                    $chkHaul->execute([$cn]);
                    if ((int)$chkHaul->fetchColumn() === 0) {
                        cidp_accrue_smart_invoice($pdo, (string)$cn, [
                            'billable_party' => $cSz['consignee_shipper'] ?: ($cSz['owner_company'] ?: 'Shipper Ekspor'),
                            'category'       => 'RAIL_HAULAGE',
                            'service_type'   => "Angkutan Kereta Intermodal ({$carrier})",
                            'column'         => 'lolo_amount',
                            'amount'         => $railHaulFee,
                        ]);
                    }
                }
            }

            $pdo->prepare("INSERT INTO transport_manifests (manifest_number, transport_mode, direction, carrier_unit, origin, destination, etd, eta, container_count, containers_csv, status, departed_at)
                VALUES (?, ?, 'DRYPORT_TO_PORT', ?, 'CIDP Cikarang Dry Port', 'Pelabuhan Tanjung Priok', NOW(), NOW() + INTERVAL 3 HOUR, ?, ?, 'IN_TRANSIT_TO_PORT', NOW())")
                ->execute([$mnfNo, $mode, $carrier, count($cList), implode(', ', $cList)]);

            if ($mode === 'RAIL') {
                $pdo->exec("UPDATE trains SET status = 'departed', departure_time = NOW() WHERE train_code LIKE 'KA 2519%' OR status IN ('loading','arrived') ORDER BY id DESC LIMIT 1");
            }
            cidp_sync_train_loads($pdo);

            cidp_record_event($pdo, 'MANIFEST_DEPARTED_TO_PORT', $cList[0], [
                'flow_type' => 'EXPORT_FULL', 'actor_role' => 'Operator Kereta & Transport',
                'notes' => "Manifest {$mnfNo} ({$carrier}) berangkat menuju Pelabuhan Tanjung Priok membawa " . count($cList) . " kontainer (" . implode(', ', $cList) . "). Status: IN TRANSIT TO PORT.",
            ]);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'manifest_number' => $mnfNo,
                'message' => "Manifest {$mnfNo} ({$carrier}) resmi berangkat ke Pelabuhan! Status " . count($cList) . " kontainer kini: IN TRANSIT TO PORT.",
            ]);
            break;
        }

        case 'confirm_port_gate_in': {
            $mnfId = (int)($in['manifest_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM transport_manifests WHERE id = ? LIMIT 1");
            $st->execute([$mnfId]);
            $mnf = $st->fetch(PDO::FETCH_ASSOC);
            if (!$mnf) {
                throw new Exception('Manifest tidak ditemukan.');
            }

            $cList = array_filter(array_map('trim', explode(',', (string)$mnf['containers_csv'])));
            foreach ($cList as $cn) {
                $pdo->prepare("UPDATE containers SET lifecycle_state = 'PORT_GATE_IN_CONFIRMED', port_gate_in_at = NOW() WHERE container_number = ?")
                    ->execute([$cn]);

                $cInfo = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? LIMIT 1");
                $cInfo->execute([$cn]);
                $ci = $cInfo->fetch(PDO::FETCH_ASSOC);
                $is20 = stripos((string)($ci['size_type'] ?? ''), '20') !== false;

                // Picu tagihan final angkutan intermodal & tutup siklus ekspor (Section 3.2.8) — hindari double charge jika RAIL_HAULAGE sudah terbit saat keberangkatan
                $chkBilled = $pdo->prepare("SELECT COUNT(*) FROM billing_invoices WHERE container_number = ? AND invoice_category IN ('RAIL_HAULAGE','EXPORT_INTERMODAL_CYCLE')");
                $chkBilled->execute([$cn]);
                $feeFinal = $is20 ? 1250000.0 : 1850000.0;
                if ((int)$chkBilled->fetchColumn() === 0) {
                    cidp_accrue_smart_invoice($pdo, $cn, [
                        'billable_party' => $ci['consignee_shipper'] ?? 'Shipper Ekspor',
                        'category'       => 'EXPORT_INTERMODAL_CYCLE',
                        'service_type'   => "Angkutan & Gate-In Ekspor ({$mnf['manifest_number']})",
                        'column'         => 'lolo_amount',
                        'amount'         => $feeFinal,
                    ]);
                }
                if (!empty($ci['booking_bl_number'])) {
                    $pdo->prepare("UPDATE bookings_bl SET status = 'COMPLETED' WHERE doc_number = ?")->execute([$ci['booking_bl_number']]);
                }

                $loopMsg = $ci ? cidp_recycle_container_next_cycle($pdo, $ci, 'PORT_GATE_IN_CONFIRMED') : '';

                cidp_record_event($pdo, 'PORT_GATE_IN_CONFIRMED', $cn, [
                    'flow_type' => 'EXPORT_FULL', 'actor_role' => 'Terminal Pelabuhan Laut',
                    'billable_amount' => $is20 ? 1250000 : 1850000,
                    'notes' => "Konfirmasi Gate-In Pelabuhan Tanjung Priok diterima untuk {$cn} (Manifest {$mnf['manifest_number']}). {$loopMsg}",
                ]);
            }

            $pdo->prepare("UPDATE transport_manifests SET status = 'ARRIVED_AT_PORT', port_confirmed_at = NOW() WHERE id = ?")->execute([$mnfId]);
            if (strtoupper((string)($mnf['transport_mode'] ?? '')) === 'RAIL') {
                $pdo->exec("UPDATE trains SET status = 'loading', loaded_wagons = 0, departure_time = NOW() + INTERVAL 5 HOUR WHERE train_code LIKE 'KA 2519%'");
            }
            cidp_sync_train_loads($pdo);

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Konfirmasi Gate-In Pelabuhan Laut untuk Manifest {$mnf['manifest_number']} diterima! Siklus ekspor ditutup & faktur otomatis diterbitkan.",
            ]);
            break;
        }

        // =====================================================================
        // 7. PELUNASAN INVOICE BILLING -> OTOMATIS LEPAS HOLD KONTAINER
        // =====================================================================
        case 'pay_invoice_smart': {
            cidp_enforce_api_capability('billing_pay', 'Pelunasan Invoice Billing');
            $invId = (int)($in['invoice_id'] ?? 0);
            $invNoIn = trim((string)($in['invoice_number'] ?? ''));
            $cn    = strtoupper(trim($in['container_number'] ?? ''));

            if ($invId > 0 || $invNoIn !== '') {
                $st = ($invId > 0)
                    ? $pdo->prepare("SELECT * FROM billing_invoices WHERE id = ? LIMIT 1")
                    : $pdo->prepare("SELECT * FROM billing_invoices WHERE invoice_number = ? LIMIT 1");
                $st->execute([$invId > 0 ? $invId : $invNoIn]);
                $inv = $st->fetch(PDO::FETCH_ASSOC);
                if ($inv) {
                    $cn = $inv['container_number'];
                    $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW() WHERE id = ?")->execute([$inv['id']]);
                    if (!empty($inv['invoice_number'])) {
                        cidp_odoo_push_invoice($pdo, (string)$inv['invoice_number']);
                    }
                }
            } elseif ($cn !== '') {
                $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW() WHERE container_number = ?")->execute([$cn]);
                $qInvs = $pdo->prepare("SELECT invoice_number FROM billing_invoices WHERE container_number = ?");
                $qInvs->execute([$cn]);
                foreach ($qInvs->fetchAll(PDO::FETCH_COLUMN) as $pInvNo) {
                    cidp_odoo_push_invoice($pdo, (string)$pInvNo);
                }
            }

            if ($cn !== '') {
                $holdAfter = cidp_recompute_container_holds($pdo, $cn);
                cidp_record_event($pdo, 'INVOICE_PAID_SETTLED', $cn, [
                    'actor_role' => 'Staf Billing / Payment Gateway',
                    'notes' => "Pelunasan tagihan kontainer {$cn} berhasil dikonfirmasi. Status Lifecycle: {$holdAfter['lifecycle_state']}.",
                ]);
            }

            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'message' => "Pembayaran faktur untuk kontainer {$cn} lunas! Blokir BILLING_UNPAID otomatis dilepas.",
            ]);
            break;
        }

        // =====================================================================
        // 8. EKSEKUSI 1 SIKLUS BONGKAR / MUAT KERETA + TERBIT INVOICE BILLING
        // =====================================================================
        case 'execute_rail_step': {
            $reqDir = strtolower(trim((string)($in['direction'] ?? 'auto')));
            $reqCn  = strtoupper(trim((string)($in['container_number'] ?? '')));
            $chosen = null;
            $dirUsed = '';

            if ($reqDir === 'auto' || $reqDir === 'load') {
                if ($reqCn !== '') {
                    $stL = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? AND status = 'in_yard' LIMIT 1");
                    $stL->execute([$reqCn]);
                    $chosen = $stL->fetch(PDO::FETCH_ASSOC);
                }
                if (!$chosen) {
                    $chosen = $pdo->query("SELECT c.* FROM containers c
                        LEFT JOIN work_orders w ON w.container_number = c.container_number AND w.wo_type = 'LOAD_YARD_TO_RAIL' AND w.status <> 'COMPLETED'
                        WHERE c.status = 'in_yard'
                          AND ((c.flow_direction = 'EXPORT_FULL' AND c.customs_status IN ('SPPB_CLEARED', 'NPE_ISSUED'))
                               OR (c.flow_direction = 'REPOSITION' AND COALESCE(c.departure_mode, '') = 'RAIL'))
                        ORDER BY (w.id IS NOT NULL) DESC, COALESCE(c.vessel_closing_time, '2099-12-31') ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                }
                if ($chosen) {
                    $errs = cidp_get_unresolved_container_errors($pdo, (string)$chosen['container_number'], ['check_customs_hold' => true, 'check_customs_wo' => true, 'require_reefer_unplugged' => true]);
                    if (empty($errs)) {
                        $dirUsed = 'load';
                    } else {
                        $chosen = null;
                    }
                }
            }

            if (!$chosen && ($reqDir === 'auto' || $reqDir === 'unload')) {
                if ($reqCn !== '') {
                    $stU = $pdo->prepare("SELECT * FROM containers WHERE container_number = ? AND status = 'on_rail' LIMIT 1");
                    $stU->execute([$reqCn]);
                    $chosen = $stU->fetch(PDO::FETCH_ASSOC);
                }
                if (!$chosen) {
                    $chosen = $pdo->query("SELECT * FROM containers WHERE status = 'on_rail' ORDER BY (flow_direction IN ('IMPORT_FULL', 'EMPTY_RETURN')) DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                }
                if ($chosen) {
                    $dirUsed = 'unload';
                }
            }

            if (!$chosen || $dirUsed === '') {
                throw new Exception('Tidak ada kontainer ekspor siap muat (NPE/SPPB) maupun kontainer impor di atas gerbong KA untuk diproses.');
            }

            $cn   = (string)$chosen['container_number'];
            $is20 = stripos((string)($chosen['size_type'] ?? ''), '20') !== false;
            $fee  = $is20 ? 275000.0 : 375000.0;
            $party = (string)($chosen['consignee_shipper'] ?: ($chosen['owner_company'] ?: 'Shipper / Consignee'));

            $railRule = cidp_resolve_block_operator($pdo, 'RAIL');
            $railEqId = $railRule['equipment_id'];
            $railOpNm = $railRule['operator_name'];

            if ($dirUsed === 'load') {
                $pdo->prepare("UPDATE containers SET status = 'on_rail', lifecycle_state = 'LOADED_TO_RAIL_TRUCK', block = 'RAIL', departure_mode = 'RAIL' WHERE container_number = ?")
                    ->execute([$cn]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'LOAD_YARD_TO_RAIL' AND status <> 'COMPLETED'")
                    ->execute([$railEqId, $railOpNm, $cn]);
                $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $party,
                    'category'       => 'RAIL_LOADING',
                    'service_type'   => "Lift-On Muat Gerbong KA 2519 ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $fee,
                ]);
                cidp_sync_train_loads($pdo);
                cidp_record_event($pdo, 'RAIL_LOADING', $cn, [
                    'equipment_id' => $railEqId, 'from_block' => (string)($chosen['block'] ?: 'YARD'), 'to_block' => 'RAIL',
                    'operator_name' => "{$railOpNm} ({$railEqId})", 'actor_role' => 'Operator Siding KA', 'billable_amount' => $fee,
                    'notes' => "Truk internal CDP-TT-01 antre di apron & {$railEqId} ({$railOpNm}) memuat {$cn} ke gerbong KA 2519. Invoice {$invNo} (Rp " . number_format($fee, 0, ',', '.') . ") diterbitkan.",
                ]);
                $resMsg = "Muat KA 2519 selesai: {$cn} naik ke gerbong datar via CDP-TT-01 & {$railEqId} ({$railOpNm}). Tagihan {$invNo} otomatis tercatat di Billing!";
                $slotCode = 'KA 2519 (RAIL)';
                $trCode = 'KA 2519';
            } else {
                $rec = cidp_recommend_yard_slot($pdo, $chosen, 'D');
                $yardRule = cidp_resolve_block_operator($pdo, (string)$rec['block']);
                $rBlkMap = ['A' => [270.0, 250.0], 'B' => [490.0, 250.0], 'C' => [270.0, 470.0], 'D' => [490.0, 470.0], 'E' => [770.0, 470.0], 'DG' => [770.0, 470.0], 'REEFER' => [770.0, 250.0], 'EMPTY' => [1005.0, 250.0]];
                $rBc = $rBlkMap[(string)$rec['block']] ?? [490.0, 470.0];
                $rGx = round($rBc[0] + (((int)$rec['bay'] - 1) % 3 - 1) * 51.18, 1);
                $rGy = in_array($yardRule['equipment_id'], ['RTG-02', 'RTG-03', 'RTG-04', 'RTG-05'], true) ? $rBc[1] : round($rBc[1] + (((int)$rec['row'] - 1) % 4 - 1.5) * 33.58, 1);
                $pdo->prepare("UPDATE containers SET status = 'in_yard', block = ?, bay = ?, `row` = ?, tier = ?, gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
                    ->execute([$rec['block'], $rec['bay'], $rec['row'], $rec['tier'], $cn]);
                $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, current_container = NULL, last_block = ?, gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
                    ->execute([$yardRule['operator_name'], $rec['block'], $rGx, $rGy, $yardRule['equipment_id']]);
                $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type = 'UNLOAD_RAIL_TO_YARD' AND status <> 'COMPLETED'")
                    ->execute([$yardRule['equipment_id'], $yardRule['operator_name'], $cn]);
                if (($chosen['load_status'] ?? 'FULL') === 'FULL' && ($chosen['customs_status'] ?? '') !== 'SPPB_CLEARED' && function_exists('cidp_apply_ceisa_risk_decision')) {
                    cidp_apply_ceisa_risk_decision($pdo, $cn, ['source' => 'RAIL_UNLOAD_AUTO']);
                }
                cidp_recompute_container_holds($pdo, $cn);
                $invNo = cidp_accrue_smart_invoice($pdo, $cn, [
                    'billable_party' => $party,
                    'category'       => 'RAIL_UNLOADING',
                    'service_type'   => "Lift-Off Bongkar Gerbong KA 2518 ({$cn})",
                    'column'         => 'lolo_amount',
                    'amount'         => $fee,
                ]);
                cidp_sync_train_loads($pdo);
                cidp_record_event($pdo, 'RAIL_UNLOADING', $cn, [
                    'equipment_id' => $railEqId, 'from_block' => 'RAIL', 'to_block' => $rec['block'],
                    'operator_name' => "{$yardRule['operator_name']} ({$yardRule['equipment_id']})", 'actor_role' => 'Operator Siding KA', 'billable_amount' => $fee,
                    'notes' => "{$railEqId} ({$railOpNm}) membongkar {$cn} dari KA 2518 ke CDP-TT-02 -> diterima {$yardRule['equipment_id']} ({$yardRule['operator_name']}) di {$rec['code']}. Invoice {$invNo} (Rp " . number_format($fee, 0, ',', '.') . ") terbit.",
                ]);
                $resMsg = "Bongkar KA 2518 selesai: {$cn} ditempatkan di {$rec['code']} oleh {$yardRule['equipment_id']} ({$yardRule['operator_name']}). Tagihan {$invNo} terbit!";
                $slotCode = $rec['code'];
                $trCode = 'KA 2518';
            }

            $pdo->exec("UPDATE equipment SET status = 'idle', current_container = NULL, last_block = 'RAIL', last_updated = NOW() WHERE equipment_id IN ('RTG-01','CDP-TT-01','CDP-TT-02')");
            get_live_twin_state($pdo, true);
            echo json_encode([
                'success'          => true,
                'direction'        => $dirUsed,
                'container_number' => $cn,
                'train_code'       => $trCode,
                'slot_code'        => $slotCode,
                'invoice_number'   => $invNo,
                'amount'           => $fee,
                'message'          => $resMsg,
            ]);
            break;
        }

        // =====================================================================
        // 9. SIMPAN ATURAN PENUGASAN OTOMATIS: BLOK YARD -> ALAT & OPERATOR
        // =====================================================================
        case 'save_block_operator_rule': {
            $blk = strtoupper(trim((string)($in['block_code'] ?? '')));
            $eq  = strtoupper(trim((string)($in['equipment_id'] ?? '')));
            $op  = trim((string)($in['operator_name'] ?? ''));
            if ($blk === '' || $eq === '' || $op === '') {
                throw new Exception('Kode Blok, Unit Alat Berat, dan Nama Operator wajib diisi.');
            }
            cidp_ensure_block_operator_rules($pdo);
            $cat = cidp_default_block_operator_catalog();
            $zLbl = $cat[$blk]['zone_label'] ?? ("Blok {$blk}");
            $pdo->prepare("INSERT INTO block_operator_assignments (block_code, zone_label, equipment_id, operator_name)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE equipment_id = VALUES(equipment_id), operator_name = VALUES(operator_name)")
                ->execute([$blk, $zLbl, $eq, $op]);
            $pdo->prepare("UPDATE equipment SET operator_name = ?, last_block = ? WHERE equipment_id = ?")
                ->execute([$op, $blk, $eq]);
            get_live_twin_state($pdo, true);
            echo json_encode([
                'success' => true,
                'block_code' => $blk,
                'equipment_id' => $eq,
                'operator_name' => $op,
                'message' => "Aturan Blok {$blk} disimpan: otomatis ditangani unit {$eq} (Operator: {$op}).",
            ]);
            break;
        }

        default:
            throw new Exception("Aksi API tidak dikenali: {$action}");
    }
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
