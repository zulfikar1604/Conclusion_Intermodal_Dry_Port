<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Real-Time CFS Warehouse Rack SSoT Operations API
 * File: api/cfs_action.php
 *
 * Actions (POST JSON / Form):
 *  - dispatch_pallet : Keluarkan palet dari rak gudang & kosongkan slot master_lokasi
 *  - relocate_pallet : Pindahkan palet ke slot rak kosong lain (anti-bentrok)
 *  - quick_putaway   : Registrasi + timbang palet baru langsung ke slot rak terpilih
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
    cfs_json_out(['success' => false, 'message' => 'Gunakan metode POST untuk mutasi lokasi rak CFS.'], 405);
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
            ->execute([$pal['container_origin'] ?: '-', $cfsEqId, $cfsOpNm, "Dispatch palet SSCC {$sscc} keluar dari rak {$pal['rack_location']} via {$cfsEqId} ({$cfsOpNm})"]);

        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'message' => "Palet SSCC {$sscc} dikeluarkan dari {$pal['rack_location']} oleh {$cfsEqId} ({$cfsOpNm}); slot otomatis kosong.",
            'freed_rack' => $pal['rack_location'],
            'state' => $state
        ]);
    } elseif ($action === 'relocate_pallet') {
        $sscc = preg_replace('/\D/', '', (string)($in['pallet_sscc'] ?? ''));
        $targetRaw = trim((string)($in['target_rack'] ?? ''));
        if ($sscc === '' || $targetRaw === '') {
            cfs_json_out(['success' => false, 'message' => 'SSCC palet dan lokasi rak tujuan wajib diisi.'], 400);
        }

        $q = $pdo->prepare("SELECT id, container_origin, rack_location, status FROM cfs_pallets WHERE pallet_sscc = ? LIMIT 1");
        $q->execute([$sscc]);
        $pal = $q->fetch(PDO::FETCH_ASSOC);
        if (!$pal) {
            cfs_json_out(['success' => false, 'message' => "Palet SSCC {$sscc} tidak ditemukan."], 404);
        }
        if ($pal['status'] === 'DISPATCHED') {
            cfs_json_out(['success' => false, 'message' => "Palet {$sscc} sudah DISPATCHED dan tidak berada di rak."], 409);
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
            ->execute([$pal['container_origin'] ?: '-', $cfsEqId, $cfsOpNm, "Relokasi rak palet SSCC {$sscc} oleh {$cfsEqId} ({$cfsOpNm}): {$oldRack} -> {$newRack}"]);

        $state = get_live_twin_state($pdo, true);
        cfs_json_out([
            'success' => true,
            'message' => "Palet SSCC {$sscc} dipindahkan dari {$oldRack} ke {$newRack}.",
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
    } elseif ($action === 'create_cfs_job') {
        $ctr = strtoupper(trim((string)($in['container_number'] ?? '')));
        $opType = strtoupper(trim((string)($in['operation_type'] ?? $in['job_type'] ?? 'STRIPPING')));
        if (!in_array($opType, ['STRIPPING', 'STUFFING', 'CROSS_DOCK'], true)) {
            $opType = 'STRIPPING';
        }
        $rawRamp = strtoupper(trim((string)($in['dock_ramp'] ?? $in['dock_bay'] ?? 'D1')));
        $bay = preg_match('/^D([1-5])$/', $rawRamp) ? $rawRamp : ('D' . max(1, min(5, (int)preg_replace('/\D/', '', $rawRamp) ?: 1)));
        if ($ctr === '') {
            cfs_json_out(['success' => false, 'message' => 'Pilih nomor kontainer LCL terlebih dahulu.'], 400);
        }

        $jobNumber = 'JO-' . ($opType === 'STRIPPING' ? 'STP' : ($opType === 'STUFFING' ? 'STF' : 'CRD')) . '-' . date('ymd') . '-' . mt_rand(100, 999);
        $party = trim((string)($in['shipper_consignee'] ?? 'Customer Konsolidasi LCL'));
        $blNo  = trim((string)($in['bl_number'] ?? ('BL-CFS-' . date('His'))));
        $pdo->prepare("INSERT INTO cfs_jobs (job_number, job_type, container_number, dock_ramp, shipper_consignee, bl_number, total_packages, total_weight_kg, total_cbm, customs_status, status, operator_name, start_time, tally_notes)
                       VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, 'SPPB_CLEARED', 'IN_PROGRESS', ?, NOW(), 'Job order dibuka via API CFS.')")
            ->execute([$jobNumber, $opType, $ctr, $bay, $party, $blNo, $cfsOpNm]);
        $pdo->prepare("UPDATE containers SET block = 'CFS', status = 'in_yard', gate_in_time = COALESCE(gate_in_time, NOW()) WHERE container_number = ?")
            ->execute([$ctr]);
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, billable_amount, created_at)
                       VALUES ('CFS_JOB_START', ?, ?, 'CFS', ?, ?, 150000, NOW())")
            ->execute([$ctr, $cfsEqId, $cfsOpNm, "Mulai {$opType} LCL {$jobNumber} di Rampa {$bay} oleh {$cfsEqId} ({$cfsOpNm})"]);
        accrue_billing($pdo, $ctr, "Jasa {$opType} Gudang CFS ({$jobNumber})", 'cfs_amount', 150000);
        $state = get_live_twin_state($pdo, true);

        cfs_json_out([
            'success' => true,
            'job_number' => $jobNumber,
            'message' => "Job {$opType} {$jobNumber} untuk kontainer {$ctr} aktif di Rampa {$bay} ({$cfsEqId} • {$cfsOpNm}).",
            'state' => $state
        ]);
    } elseif ($action === 'complete_cfs_job') {
        $jobId = (int)($in['job_id'] ?? 0);
        $jb = $pdo->prepare("SELECT * FROM cfs_jobs WHERE id = ? LIMIT 1");
        $jb->execute([$jobId]);
        $row = $jb->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            cfs_json_out(['success' => false, 'message' => 'Job CFS tidak ditemukan.'], 404);
        }
        $pdo->prepare("UPDATE cfs_jobs SET status = 'COMPLETED', completed_time = NOW() WHERE id = ?")->execute([$jobId]);

        $destDesc = '';
        // Jika STRIPPING selesai, kontainer LCL otomatis menjadi EMPTY AVAILABLE di Blok EMPTY Depo Kosong!
        if (strtoupper((string)$row['job_type']) === 'STRIPPING' && !empty($row['container_number'])) {
            $cnBox = $row['container_number'];
            $cMeta = $pdo->prepare("SELECT shipping_line, size_type FROM containers WHERE container_number = ? LIMIT 1");
            $cMeta->execute([$cnBox]);
            $cm = $cMeta->fetch(PDO::FETCH_ASSOC) ?: [];
            $recEmp = function_exists('cidp_recommend_smart_slot')
                ? cidp_recommend_smart_slot($pdo, [
                    'load_status'    => 'EMPTY',
                    'cargo_type'     => 'empty',
                    'flow_direction' => 'EMPTY_RETURN',
                    'shipping_line'  => $cm['shipping_line'] ?? 'Maersk Line',
                    'size_type'      => $cm['size_type'] ?? '40FT HIGH CUBE',
                ])
                : ['block' => 'EMPTY', 'bay' => 1, 'row' => 1, 'tier' => 1, 'code' => 'EMPTY-B01-R01-T01'];
            $eBay  = (int)($recEmp['bay'] ?? 1);
            $eRow  = (int)($recEmp['row'] ?? 1);
            $eTier = (int)($recEmp['tier'] ?? 1);
            $pdo->prepare("UPDATE containers SET load_status = 'EMPTY', flow_direction = 'EMPTY_RETURN', lifecycle_state = 'AVAILABLE', empty_grade = 'CLEAN_AVAILABLE', cargo_type = 'empty', status = 'in_yard', block = 'EMPTY', bay = ?, `row` = ?, tier = ?, customs_status = 'SPPB_CLEARED', do_status = 'NOT_REQUIRED' WHERE container_number = ?")
                ->execute([$eBay, $eRow, $eTier, $cnBox]);
            $destDesc = " Kontainer {$cnBox} kini kosong & masuk stok Blok EMPTY ({$recEmp['code']}).";
        }
        $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, billable_amount, created_at)
                       VALUES ('CFS_JOB_DONE', ?, ?, ?, ?, ?, 0, NOW())")
            ->execute([$row['container_number'] ?: '-', $cfsEqId, (strtoupper((string)$row['job_type']) === 'STRIPPING' ? 'EMPTY' : 'CFS'), $cfsOpNm, "Selesai {$row['job_type']} {$row['job_number']} di Rampa {$row['dock_ramp']}.{$destDesc}"]);
        $state = get_live_twin_state($pdo, true);

        cfs_json_out([
            'success' => true,
            'message' => "Job {$row['job_number']} selesai." . ($destDesc !== '' ? $destDesc : " Stuffing kontainer {$row['container_number']} siap diberangkatkan."),
            'state' => $state
        ]);
    } else {
        cfs_json_out(['success' => false, 'message' => 'Aksi tidak dikenali.'], 400);
    }
} catch (Throwable $e) {
    cfs_json_out(['success' => false, 'message' => $e->getMessage()], 500);
}
