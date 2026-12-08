<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Real-Time CFS LCL Warehouse SSoT Operations API (5 Rampa D1-D5 & Staging)
 * File: api/cfs_action.php
 *
 * Actions (POST JSON / Form):
 *  - dispatch_pallet : Keluarkan kargo LCL dari lantai staging & catat pengambilan
 *  - relocate_pallet : Perbarui zona staging/rampa kargo LCL
 *  - quick_putaway   : Registrasi + timbang kargo LCL baru langsung ke lantai staging LCL
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/preadvice_helper.php';
require_once __DIR__ . '/twin_state_helper.php';

global $pdo;
ensure_integration_schema($pdo);

$raw = file_get_contents('php://input');
$body = $raw ? (@json_decode($raw, true) ?: []) : [];
$in = array_merge($_GET, $_POST, is_array($body) ? $body : []);
$action = trim((string)($in['action'] ?? ''));

function cfs_json_out(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cfs_json_out(['success' => false, 'message' => 'Gunakan metode POST untuk mutasi kargo Gudang LCL (CFS).'], 405);
}

$aisleCoords = [
    'AISLE-A' => [75.0, 232.0], 'AISLE-B' => [115.0, 232.0],
    'AISLE-C' => [75.0, 308.0], 'AISLE-D' => [115.0, 308.0],
    'AISLE-E' => [75.0, 384.0], 'AISLE-F' => [115.0, 384.0]
];
$cfsRule = cidp_resolve_block_operator($pdo, 'CFS');
$cfsEqId = $cfsRule['equipment_id'] ?: 'FL-01';
$cfsOpNm = $cfsRule['operator_name'] ?: 'Ahmad Fauzi';

try {
    if ($action === 'dispatch_pallet') {
        $sscc = preg_replace('/\D/', '', (string)($in['pallet_sscc'] ?? ''));
        if ($sscc === '') {
            cfs_json_out(['success' => false, 'message' => 'Nomor barcode SSCC-18 wajib disertakan.'], 400);
        }

        $q = $pdo->prepare("SELECT id, container_origin, commodity_name, rack_location, customs_status, status FROM cfs_pallets WHERE pallet_sscc = ? LIMIT 1");
        $q->execute([$sscc]);
        $pal = $q->fetch(PDO::FETCH_ASSOC);
        if (!$pal) {
            cfs_json_out(['success' => false, 'message' => "Palet SSCC {$sscc} tidak ditemukan."], 404);
        }
        if ($pal['status'] === 'DISPATCHED') {
            cfs_json_out(['success' => false, 'message' => "Palet SSCC {$sscc} sudah pernah dikeluarkan sebelumnya."], 409);
        }
        if (in_array(strtoupper((string)$pal['customs_status']), ['HOLD', 'RED_LANE', 'RED_LANE_CHECK'], true)) {
            cfs_json_out([
                'success' => false,
                'message' => "INTERLOCK BEA CUKAI: Palet SSCC {$sscc} berstatus {$pal['customs_status']}; dispatch keluar gudang ditahan hingga SPPB CLEARED!"
            ], 403);
        }

        $pdo->prepare("UPDATE cfs_pallets SET status = 'DISPATCHED' WHERE id = ?")->execute([$pal['id']]);
        cfs_sync_master_lokasi($pdo);

        $shortPal = 'OUT-' . substr($sscc, -4);
        $pdo->prepare("UPDATE equipment SET status = 'operating', current_container = ?, last_block = 'CFS', gps_x = 148.0, gps_y = 392.0, last_updated = NOW() WHERE equipment_id = ?")
            ->execute([$shortPal, $cfsEqId]);
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, notes, billable_amount, created_at) VALUES ('CFS_PALLET_OUT', ?, ?, ?, ?, 0, NOW())")
            ->execute([$pal['container_origin'] ?: '-', $cfsEqId, $cfsOpNm, "Dispatch kargo SSCC {$sscc} dari Gudang LCL via {$cfsEqId} ({$cfsOpNm})"]);

        cidp_invalidate_live_twin_cache();
        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'message' => "Kargo SSCC {$sscc} diserahkan dari lantai staging Gudang LCL oleh {$cfsEqId} ({$cfsOpNm}).",
            'freed_rack' => $pal['rack_location'],
            'state' => $state
        ]);
    } elseif ($action === 'relocate_pallet') {
        $sscc = preg_replace('/\D/', '', (string)($in['pallet_sscc'] ?? ''));
        $targetRaw = trim((string)($in['target_rack'] ?? ''));
        if ($sscc === '' || $targetRaw === '') {
            cfs_json_out(['success' => false, 'message' => 'SSCC kargo dan area tujuan Gudang LCL wajib diisi.'], 400);
        }

        $q = $pdo->prepare("SELECT id, container_origin, rack_location, status FROM cfs_pallets WHERE pallet_sscc = ? LIMIT 1");
        $q->execute([$sscc]);
        $pal = $q->fetch(PDO::FETCH_ASSOC);
        if (!$pal) {
            cfs_json_out(['success' => false, 'message' => "Palet SSCC {$sscc} tidak ditemukan."], 404);
        }
        if ($pal['status'] === 'DISPATCHED') {
            cfs_json_out(['success' => false, 'message' => "Kargo {$sscc} sudah DISPATCHED dan keluar dari Gudang LCL."], 409);
        }

        $alloc = cfs_allocate_or_validate_rack($pdo, $targetRaw, false);
        if (!$alloc['ok']) {
            cfs_json_out(['success' => false, 'message' => $alloc['message']], 409);
        }

        $newRack = $alloc['code'];
        $oldRack = $pal['rack_location'] ?: '-';
        $pdo->prepare("UPDATE cfs_pallets SET rack_location = ? WHERE id = ?")->execute([$newRack, $pal['id']]);
        cfs_sync_master_lokasi($pdo);

        $rkXY = $aisleCoords[substr($newRack, 0, 7)] ?? [92.0, 308.0];
        $pdo->prepare("UPDATE equipment SET status = 'carrying', current_container = ?, last_block = 'CFS', gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
            ->execute(['SSCC-' . substr($sscc, -4), $rkXY[0], $rkXY[1], $cfsEqId]);
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, notes, billable_amount, created_at) VALUES ('CFS_PALLET_RELOC', ?, ?, ?, ?, 0, NOW())")
            ->execute([$pal['container_origin'] ?: '-', $cfsEqId, $cfsOpNm, "Pemindahan area staging SSCC {$sscc} oleh {$cfsEqId} ({$cfsOpNm}): {$oldRack} -> {$newRack}"]);

        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'message' => "Kargo SSCC {$sscc} dipindahkan di lantai staging ke {$newRack}.",
            'old_rack' => $oldRack,
            'new_rack' => $newRack,
            'state' => $state
        ]);
    } elseif ($action === 'quick_putaway') {
        $ctr_orig  = strtoupper(trim((string)($in['container_origin'] ?? 'MSKU8821940')));
        $commodity = trim((string)($in['commodity_name'] ?? 'Kargo LCL Konsolidasi'));
        $consignee = trim((string)($in['consignee'] ?? 'PT Penerima Logistik'));
        $category  = trim((string)($in['category'] ?? 'general'));
        $cartons   = max(1, (int)($in['carton_count'] ?? 24));
        $weight    = max(1.0, (float)($in['gross_weight_kg'] ?? 450.0));
        $cbm       = max(0.05, (float)($in['cbm'] ?? 1.25));
        $reqRack   = trim((string)($in['rack_location'] ?? 'AISLE-A-01-L1'));
        $autoFb    = isset($in['auto_fallback']) ? (bool)$in['auto_fallback'] : false;

        $alloc = cfs_allocate_or_validate_rack($pdo, $reqRack, $autoFb);
        if (!$alloc['ok']) {
            cfs_json_out(['success' => false, 'message' => $alloc['message']], 409);
        }
        $rackCode = $alloc['code'];

        $base17 = '0018991200' . str_pad((string)mt_rand(1000000, 9999999), 7, '0', STR_PAD_LEFT);
        $sscc = $base17 . gs1_check_digit($base17);

        $jobId = null;
        $jbStmt = $pdo->prepare("SELECT id FROM cfs_jobs WHERE container_number = ? AND status IN ('IN_PROGRESS','PENDING') ORDER BY id DESC LIMIT 1");
        $jbStmt->execute([$ctr_orig]);
        if ($jid = $jbStmt->fetchColumn()) {
            $jobId = (int)$jid;
        }

        $pdo->prepare("INSERT INTO cfs_pallets (job_id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'SPPB-CEISA', 'CLEARED', 'IN_RACK', NOW())")
            ->execute([$jobId, $sscc, $ctr_orig, $commodity, $consignee, $category, $cartons, $weight, $cbm, $rackCode]);

        if ($jobId) {
            $pdo->prepare("UPDATE cfs_jobs SET total_packages = COALESCE(total_packages,0) + ?, total_weight_kg = COALESCE(total_weight_kg,0) + ?, total_cbm = COALESCE(total_cbm,0) + ? WHERE id = ?")
                ->execute([$cartons, $weight, $cbm, $jobId]);
        }

        accrue_billing($pdo, $ctr_orig, "CFS LCL Putaway ({$sscc})", 'cfs_amount', 35000);
        cfs_sync_master_lokasi($pdo);

        $rkXY = $aisleCoords[substr($rackCode, 0, 7)] ?? [92.0, 308.0];
        $shortPal = 'SSCC-' . substr($sscc, -4);
        $pdo->prepare("UPDATE equipment SET status = 'carrying', current_container = ?, operator_name = ?, last_block = 'CFS', gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
            ->execute([$shortPal, $cfsOpNm, $rkXY[0], $rkXY[1], $cfsEqId]);
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, operator_name, notes, billable_amount, created_at) VALUES ('CFS_PALLET_IN', ?, ?, ?, ?, 35000, NOW())")
            ->execute([$ctr_orig, $cfsEqId, $cfsOpNm, "Putaway palet SSCC {$sscc} ({$weight} kg) ke {$rackCode} oleh {$cfsEqId} ({$cfsOpNm})"]);

        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'pallet_sscc' => $sscc,
            'rack_location' => $rackCode,
            'message' => "Palet {$sscc} berhasil ditempatkan di {$rackCode} oleh {$cfsEqId} ({$cfsOpNm}) — Master Lokasi & 3D Twin tersinkron.",
            'state' => $state
        ]);
    } elseif ($action === 'auto_detect_ramp_truck') {
        $ctr = strtoupper(trim((string)($in['container_number'] ?? '')));
        if ($ctr === '') {
            cfs_json_out(['success' => false, 'message' => 'Pilih atau pindai kontainer LCL terlebih dahulu.'], 400);
        }
        $resRamp = cidp_cfs_assign_free_ramp_auto($pdo, [
            'container_number'  => $ctr,
            'dock_ramp'         => $in['dock_ramp'] ?? null,
            'truck_plate'       => $in['truck_plate'] ?? '',
            'job_type'          => $in['job_type'] ?? 'STRIPPING',
            'shipper_consignee' => $in['shipper_consignee'] ?? '',
            'bl_number'         => $in['bl_number'] ?? '',
            'source'            => 'HW-06 Sensor Ultrasonik Rampa',
        ]);
        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'data'    => $resRamp,
            'message' => "HW-06 Deteksi Rampa {$resRamp['dock_ramp']}: Kontainer {$resRamp['container_number']} (" . ($resRamp['truck_plate'] ?: 'Gate-In') . ") otomatis aktif ({$resRamp['job_number']}) oleh {$resRamp['equipment_id']}!",
            'state'   => $state,
        ]);
    } elseif ($action === 'create_cfs_job') {
        $ctr = strtoupper(trim((string)($in['container_number'] ?? '')));
        if ($ctr === '') {
            cfs_json_out(['success' => false, 'message' => 'Pilih nomor kontainer LCL terlebih dahulu.'], 400);
        }
        $resJob = cidp_cfs_assign_free_ramp_auto($pdo, [
            'container_number'  => $ctr,
            'dock_ramp'         => $in['dock_ramp'] ?? $in['dock_bay'] ?? null,
            'job_type'          => $in['operation_type'] ?? $in['job_type'] ?? 'STRIPPING',
            'shipper_consignee' => $in['shipper_consignee'] ?? '',
            'bl_number'         => $in['bl_number'] ?? '',
            'source'            => 'Rampa CFS',
        ]);
        cidp_invalidate_live_twin_cache();
        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success'    => true,
            'job_number' => $resJob['job_number'],
            'message'    => "Job {$resJob['job_type']} {$resJob['job_number']} untuk kontainer {$ctr} aktif di Rampa {$resJob['dock_ramp']} ({$resJob['equipment_id']} • {$resJob['operator_name']}).",
            'state'      => $state
        ]);
    } elseif ($action === 'auto_dock_in' || $action === 'create_job') {
        $dock_ramp = strtoupper(trim((string)($in['dock_ramp'] ?? '')));
        $ctr_num   = strtoupper(trim((string)($in['container_number'] ?? '')));
        $plate     = strtoupper(trim((string)($in['truck_plate'] ?? '')));
        $job_type  = strtoupper(trim((string)($in['job_type'] ?? 'STRIPPING')));
        $consignee = trim((string)($in['shipper_consignee'] ?? ''));
        $bl_no     = trim((string)($in['bl_number'] ?? ''));
        $pkgs      = max(1, (int)($in['total_packages'] ?? 24));
        $weight    = max(100.0, (float)($in['total_weight_kg'] ?? 9500.0));

        if ($ctr_num === '') {
            $autoRow = $pdo->query("SELECT c.container_number, c.booking_bl_number, c.consignee_shipper, c.gross_weight_kg,
                    COALESCE(
                        (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1),
                        (SELECT p.truck_plate FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                        ''
                    ) AS auto_plate,
                    COALESCE(
                        (SELECT t.mission_type FROM trucks t WHERE t.container_number = c.container_number AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1),
                        ''
                    ) AS auto_mission
                FROM containers c
                WHERE c.status IN ('in_yard','in_transit')
                  AND (c.cargo_type = 'lcl' OR c.block = 'CFS')
                  AND NOT EXISTS (SELECT 1 FROM cfs_jobs cj WHERE cj.container_number = c.container_number AND cj.status IN ('IN_PROGRESS','HOLD','COMPLETED'))
                ORDER BY (c.status = 'in_transit') DESC, c.id DESC
                LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$autoRow) {
                cfs_json_out(['success' => false, 'message' => 'Tidak ada antrean truk/kontainer LCL di lapangan. Pindai masuk truk LCL dari Pre-Advice -> Kamera Scan Gate terlebih dahulu.'], 409);
            }
            $ctr_num   = strtoupper((string)$autoRow['container_number']);
            $plate     = $plate !== '' ? $plate : strtoupper((string)$autoRow['auto_plate']);
            $consignee = $consignee !== '' ? $consignee : (string)($autoRow['consignee_shipper'] ?: 'Customer Gudang LCL');
            $bl_no     = $bl_no !== '' ? $bl_no : (string)($autoRow['booking_bl_number'] ?: '');
            $weight    = (float)($autoRow['gross_weight_kg'] ?: $weight);
            if (($autoRow['auto_mission'] ?? '') === 'lcl_pickup' || stripos($bl_no, 'LCL-AMB') === 0) {
                $job_type = 'STUFFING';
            }
        }

        $res = cidp_cfs_assign_free_ramp_auto($pdo, [
            'container_number'  => $ctr_num,
            'dock_ramp'         => $dock_ramp !== '' ? $dock_ramp : null,
            'truck_plate'       => $plate,
            'job_type'          => $job_type,
            'shipper_consignee' => $consignee ?: 'Customer Gudang LCL',
            'bl_number'         => $bl_no,
            'total_packages'    => $pkgs,
            'total_weight_kg'   => $weight,
            'source'            => 'Sensor Ultrasonik HW-06 Rampa',
        ]);
        cidp_invalidate_live_twin_cache();
        cfs_json_out([
            'success' => true,
            'title'   => "Rampa {$res['dock_ramp']} Aktif ({$res['mode_label']})",
            'message' => "Armada " . ($res['truck_plate'] ?: 'Terdaftar') . " ({$res['container_number']}) merapat ke Rampa {$res['dock_ramp']} ({$res['job_number']}) • dilayani {$res['equipment_id']} ({$res['operator_name']}).",
            'data'    => $res,
        ]);
    } elseif ($action === 'pickup_cargo_ramp') {
        $sscc  = trim((string)($in['pallet_sscc'] ?? ''));
        $plate = strtoupper(trim((string)($in['truck_plate'] ?? '')));
        if ($sscc === '') {
            cfs_json_out(['success' => false, 'message' => 'Pilih muatan kargo LCL yang akan diambil.'], 400);
        }
        $pSt = $pdo->prepare("SELECT * FROM cfs_pallets WHERE pallet_sscc = ? LIMIT 1");
        $pSt->execute([$sscc]);
        $pRow = $pSt->fetch(PDO::FETCH_ASSOC);
        if (!$pRow) {
            cfs_json_out(['success' => false, 'message' => "Data kargo LCL {$sscc} tidak ditemukan."], 404);
        }
        if (strtoupper((string)$pRow['status']) === 'DISPATCHED') {
            cfs_json_out(['success' => false, 'message' => "Kargo LCL {$sscc} sudah diambil sebelumnya."], 409);
        }
        if ($plate === '') {
            $waitPu = $pdo->query("SELECT license_plate FROM trucks WHERE mission_type = 'lcl_pickup' AND status IN ('in_yard','scheduled') ORDER BY (status = 'in_yard') DESC, id DESC LIMIT 1")->fetchColumn();
            $plate  = $waitPu ? strtoupper((string)$waitPu) : ('B ' . rand(9100, 9899) . ' CFS');
        }
        $res = cidp_cfs_assign_free_ramp_auto($pdo, [
            'container_number'  => $sscc,
            'dock_ramp'         => $in['dock_ramp'] ?? null,
            'truck_plate'       => $plate,
            'job_type'          => 'STUFFING',
            'shipper_consignee' => (string)($pRow['consignee'] ?: 'Penerima Kargo LCL'),
            'bl_number'         => (string)($pRow['customs_doc'] ?: 'LCL-AMB'),
            'total_packages'    => max(1, (int)($pRow['carton_count'] ?: 20)),
            'total_weight_kg'   => max(100.0, (float)($pRow['gross_weight_kg'] ?: 1200.0)),
            'total_cbm'         => max(0.5, (float)($pRow['cbm'] ?: 2.0)),
            'source'            => 'Panggilan Ambil Kargo LCL (HW-06 Rampa)',
        ]);
        $pdo->prepare("UPDATE cfs_pallets SET status = 'STAGING_OUT' WHERE id = ?")->execute([$pRow['id']]);
        cidp_invalidate_live_twin_cache();
        cfs_json_out([
            'success' => true,
            'title'   => "Truk Pengambil Sandar di Rampa {$res['dock_ramp']} (AMBIL LCL)",
            'message' => "Truk {$plate} merapat ke Rampa {$res['dock_ramp']} untuk memuat {$pRow['commodity_name']} ({$sscc}). Klik Selesai Ambil di kartu Rampa {$res['dock_ramp']} setelah barang naik ke truk.",
            'data'    => $res,
        ]);
    } elseif ($action === 'weigh_add_cargo') {
        $ctr_orig  = strtoupper(trim((string)($in['container_origin'] ?? '')));
        $commodity = trim((string)($in['commodity_name'] ?? 'Kargo Konsolidasi LCL'));
        $consignee = trim((string)($in['consignee'] ?? 'PT Mitra Penerima LCL'));
        $cartons   = max(1, (int)($in['carton_count'] ?? 24));
        $weight    = max(50.0, (float)($in['gross_weight_kg'] ?? 850.0));
        $cbm       = max(0.5, (float)($in['cbm'] ?? round($weight / 350, 2)));
        $sscc      = '001899' . date('His') . rand(100000, 999999);

        $pdo->prepare("INSERT INTO cfs_pallets (pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date)
            VALUES (?, ?, ?, ?, 'general', ?, ?, ?, 'STAGING-LCL', 'SPPB-LCL', 'CLEARED', 'IN_RACK', NOW())")
            ->execute([$sscc, $ctr_orig ?: 'LCL-DIRECT', $commodity, $consignee, $cartons, $weight, $cbm]);

        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, created_at)
            VALUES ('FLOOR_SCALE_WEIGH', ?, ?, 'CFS', 'HW-21 Scale 3T & HW-19 Barcode', ?, NOW())")
            ->execute([$ctr_orig ?: $sscc, $cfsEqId, "Timbangan HW-21 & Scan HW-19 mencatat kargo LCL {$sscc} ({$commodity}, {$cartons} koli, {$weight} kg, {$cbm} CBM) berstatus Siap Diambil."]);
        cidp_invalidate_live_twin_cache();
        cfs_json_out([
            'success'     => true,
            'pallet_sscc' => $sscc,
            'title'       => 'Kargo LCL Ditimbang (HW-21) & Siap Diambil',
            'message'     => "Label {$sscc} ({$commodity} • {$weight} kg • {$cbm} CBM) masuk daftar Siap Diambil & tampil di Digital Twin 3D.",
        ]);
    } elseif ($action === 'complete_cfs_job' || $action === 'complete_job') {
        $jobId = (int)($in['job_id'] ?? 0);
        $dockRamp = strtoupper(trim((string)($in['dock_ramp'] ?? '')));
        $resDone = cidp_cfs_complete_job_unified($pdo, $jobId, $dockRamp !== '' ? $dockRamp : null);
        cidp_invalidate_live_twin_cache();
        $modeDone = ($resDone['job_type'] === 'STRIPPING') ? 'Bongkar LCL' : 'Ambil LCL';

        cfs_json_out([
            'success' => true,
            'title'   => "Selesai {$modeDone} di Rampa {$resDone['dock_ramp']} — Truk Siap Gate-Out",
            'message' => "Job {$resDone['job_number']} selesai & Rampa {$resDone['dock_ramp']} kembali kosong (Siaga)." . ($resDone['extra_desc'] ?? ''),
            'data'    => $resDone,
        ]);
    } else {
        cfs_json_out(['success' => false, 'message' => 'Aksi tidak dikenali.'], 400);
    }
} catch (Throwable $e) {
    cfs_json_out(['success' => false, 'message' => $e->getMessage()], 500);
}
