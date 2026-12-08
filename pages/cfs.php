<?php
// =============================================================================
// MODUL: GUDANG LCL (CFS) — RAMPA BONGKAR & AMBIL LANGSUNG (D1 - D5)
// File: pages/cfs.php
// Fokus: Alur sederhana Truk LCL -> Rampa D1-D5 (HW-06) -> Bongkar / Ambil -> Gate-Out
// Terintegrasi penuh dengan Gate, Trucking, Empty Depot, Billing Odoo & Digital Twin 3D
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
if (isset($pdo) && $pdo instanceof PDO) {
    ensure_integration_schema($pdo);
}

$cfsRule = (isset($pdo) && $pdo instanceof PDO) ? cidp_resolve_block_operator($pdo, 'CFS') : ['equipment_id' => 'FL-01', 'operator_name' => 'Ahmad Fauzi'];
$cfsEqId = $cfsRule['equipment_id'] ?: 'FL-01';
$cfsOpNm = $cfsRule['operator_name'] ?: 'Ahmad Fauzi';

$action_alert = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['cfs_action'])) {
    $cfs_action = trim((string)$_POST['cfs_action']);

    try {
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Koneksi database MySQL tidak tersedia.');
        }

        if ($cfs_action === 'auto_dock_in' || $cfs_action === 'create_job') {
            $dock_ramp = strtoupper(trim((string)($_POST['dock_ramp'] ?? '')));
            $ctr_num   = strtoupper(trim((string)($_POST['container_number'] ?? '')));
            $plate     = strtoupper(trim((string)($_POST['truck_plate'] ?? '')));
            $job_type  = strtoupper(trim((string)($_POST['job_type'] ?? 'STRIPPING')));
            $consignee = trim((string)($_POST['shipper_consignee'] ?? ''));
            $bl_no     = trim((string)($_POST['bl_number'] ?? ''));
            $pkgs      = max(1, (int)($_POST['total_packages'] ?? 24));
            $weight    = max(100.0, (float)($_POST['total_weight_kg'] ?? 9500.0));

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
                    throw new Exception('Tidak ada antrean truk/kontainer LCL di lapangan. Silakan pindai masuk truk LCL dari Pre-Advice -> Kamera Scan Gate terlebih dahulu.');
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
            $action_alert = [
                'type'  => 'success',
                'title' => "Rampa {$res['dock_ramp']} Aktif Otomatis ({$res['mode_label']})",
                'msg'   => "Armada <strong>" . htmlspecialchars($res['truck_plate'] ?: 'Terdaftar') . "</strong> dengan referensi <strong>{$res['container_number']}</strong> merapat ke <strong>Rampa {$res['dock_ramp']}</strong> ({$res['job_number']}) &bull; dilayani <strong>{$res['equipment_id']} ({$res['operator_name']})</strong>."
            ];
        } elseif ($cfs_action === 'pickup_cargo_ramp') {
            $sscc  = trim((string)($_POST['pallet_sscc'] ?? ''));
            $plate = strtoupper(trim((string)($_POST['truck_plate'] ?? '')));
            if ($sscc === '') {
                throw new Exception('Pilih muatan kargo LCL yang akan diambil.');
            }
            $pSt = $pdo->prepare("SELECT * FROM cfs_pallets WHERE pallet_sscc = ? LIMIT 1");
            $pSt->execute([$sscc]);
            $pRow = $pSt->fetch(PDO::FETCH_ASSOC);
            if (!$pRow) {
                throw new Exception("Data kargo LCL {$sscc} tidak ditemukan.");
            }
            if (strtoupper((string)$pRow['status']) === 'DISPATCHED') {
                throw new Exception("Kargo LCL {$sscc} sudah diambil sebelumnya.");
            }
            if ($plate === '') {
                $waitPu = $pdo->query("SELECT license_plate FROM trucks WHERE mission_type = 'lcl_pickup' AND status IN ('in_yard','scheduled') ORDER BY (status = 'in_yard') DESC, id DESC LIMIT 1")->fetchColumn();
                $plate  = $waitPu ? strtoupper((string)$waitPu) : ('B ' . rand(9100, 9899) . ' CFS');
            }
            $res = cidp_cfs_assign_free_ramp_auto($pdo, [
                'container_number'  => $sscc,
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
            $action_alert = [
                'type'  => 'success',
                'title' => "Truk Pengambil Sandar di Rampa {$res['dock_ramp']} (AMBIL LCL)",
                'msg'   => "Truk <strong>{$plate}</strong> merapat ke <strong>Rampa {$res['dock_ramp']}</strong> untuk memuat kargo <strong>{$pRow['commodity_name']}</strong> ({$sscc}). Klik <strong>Selesai Ambil</strong> pada kartu Rampa {$res['dock_ramp']} setelah barang naik ke truk."
            ];
        } elseif ($cfs_action === 'complete_job') {
            $job_id    = (int)($_POST['job_id'] ?? 0);
            $dock_ramp = strtoupper(trim((string)($_POST['dock_ramp'] ?? '')));
            $done      = cidp_cfs_complete_job_unified($pdo, $job_id, $dock_ramp !== '' ? $dock_ramp : null);
            cidp_invalidate_live_twin_cache();
            $modeDone = ($done['job_type'] === 'STRIPPING') ? 'Bongkar LCL' : 'Ambil LCL';
            $action_alert = [
                'type'  => 'success',
                'title' => "Selesai {$modeDone} di Rampa {$done['dock_ramp']} — Truk Siap Gate-Out",
                'msg'   => "Job <strong>{$done['job_number']}</strong> tuntas &amp; Rampa <strong>{$done['dock_ramp']}</strong> kembali kosong (Siaga).{$done['extra_desc']} <a href='dashboard.php?page=gate&mode=scan_out#gateBarcodeScannerPanel' class='underline font-extrabold ml-1'>Buka Kamera Scan Gate-Out &rarr;</a>"
            ];
        } elseif ($cfs_action === 'weigh_add_cargo') {
            $ctr_orig  = strtoupper(trim((string)($_POST['container_origin'] ?? '')));
            $commodity = trim((string)($_POST['commodity_name'] ?? 'Kargo Konsolidasi LCL'));
            $consignee = trim((string)($_POST['consignee'] ?? 'PT Mitra Penerima LCL'));
            $cartons   = max(1, (int)($_POST['carton_count'] ?? 24));
            $weight    = max(50.0, (float)($_POST['gross_weight_kg'] ?? 850.0));
            $cbm       = max(0.5, (float)($_POST['cbm'] ?? round($weight / 350, 2)));
            $sscc      = '001899' . date('His') . rand(100000, 999999);

            $pdo->prepare("INSERT INTO cfs_pallets (pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status, entry_date)
                VALUES (?, ?, ?, ?, 'general', ?, ?, ?, 'STAGING-LCL', 'SPPB-LCL', 'CLEARED', 'IN_RACK', NOW())")
                ->execute([$sscc, $ctr_orig ?: 'LCL-DIRECT', $commodity, $consignee, $cartons, $weight, $cbm]);

            $pdo->prepare("INSERT INTO yard_events (event_type, container_number, equipment_id, to_block, operator_name, notes, created_at)
                VALUES ('FLOOR_SCALE_WEIGH', ?, ?, 'CFS', 'HW-21 Scale 3T & HW-19 Barcode', ?, NOW())")
                ->execute([$ctr_orig ?: $sscc, $cfsEqId, "Timbangan HW-21 & Scan HW-19 mencatat kargo LCL {$sscc} ({$commodity}, {$cartons} koli, {$weight} kg, {$cbm} CBM) berstatus Siap Diambil."]);
            cidp_invalidate_live_twin_cache();
            $action_alert = [
                'type'  => 'success',
                'title' => 'Kargo LCL Ditimbang (HW-21) & Siap Diambil',
                'msg'   => "Label <strong>{$sscc}</strong> ({$commodity} &bull; {$weight} kg &bull; {$cbm} CBM) masuk daftar <strong>Siap Diambil</strong> di Gudang LCL &amp; tampil di Digital Twin 3D."
            ];
        } elseif ($cfs_action === 'ping_env') {
            $temp = round(23.8 + (mt_rand(0, 12) / 10), 1);
            $hum  = round(56.0 + (mt_rand(0, 40) / 10), 1);
            $pdo->prepare("INSERT INTO yard_events (event_type, to_block, operator_name, notes, created_at)
                VALUES ('CFS_ENV_TELEMETRY', 'CFS', 'ENV-01 LoRaWAN SHT40', ?, NOW())")
                ->execute(["Sensor suhu & kelembaban Gudang LCL: {$temp}°C, {$hum}% RH (Aman)."]);
            cidp_invalidate_live_twin_cache();
            $action_alert = [
                'type'  => 'success',
                'title' => 'Sensor Lingkungan Gudang LCL (ENV-01) Terbaca',
                'msg'   => "Uplink LoRaWAN 868 MHz mencatat suhu gudang <strong>{$temp}°C</strong> &amp; kelembaban <strong>{$hum}% RH</strong> (Kondisi kargo aman)."
            ];
        }
    } catch (Exception $e) {
        $action_alert = [
            'type'  => 'error',
            'title' => 'Operasi Gudang LCL Tertahan',
            'msg'   => htmlspecialchars($e->getMessage())
        ];
    }
}

// =============================================================================
// QUERY DATA REAL-TIME SSoT MYSQL (RAMPA D1-D5, ANTREAN LCL, & STOK KARGO LCL)
// =============================================================================
$cfs_jobs            = [];
$cfs_pallets         = [];
$cfs_auto_candidates = [];
$env_temp_disp       = '24.2';
$env_hum_disp        = '58.0';

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $cfs_jobs = $pdo->query("SELECT * FROM cfs_jobs WHERE status IN ('IN_PROGRESS','HOLD','PENDING') ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
        $completed_jobs_cnt = (int)$pdo->query("SELECT COUNT(*) FROM cfs_jobs WHERE status = 'COMPLETED'")->fetchColumn();
        $cfs_pallets = $pdo->query("SELECT * FROM cfs_pallets ORDER BY (status <> 'DISPATCHED') DESC, id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);

        $cfs_auto_candidates = $pdo->query("SELECT c.container_number, c.booking_bl_number, c.consignee_shipper, c.owner_company, c.gross_weight_kg, c.flow_direction, c.cargo_type, c.block,
                COALESCE(
                    (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1),
                    (SELECT p.truck_plate FROM preadvice p WHERE p.container_number = c.container_number ORDER BY p.id DESC LIMIT 1),
                    ''
                ) AS truck_plate,
                COALESCE(
                    (SELECT t.mission_type FROM trucks t WHERE t.container_number = c.container_number AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1),
                    ''
                ) AS mission_type
            FROM containers c
            WHERE c.status IN ('in_yard','in_transit')
              AND (c.cargo_type = 'lcl' OR c.block = 'CFS')
              AND NOT EXISTS (SELECT 1 FROM cfs_jobs cj WHERE cj.container_number = c.container_number AND cj.status IN ('IN_PROGRESS','HOLD','COMPLETED'))
            ORDER BY (c.status = 'in_transit') DESC, c.id DESC
            LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);

        $lastEnv = $pdo->query("SELECT notes FROM yard_events WHERE event_type = 'CFS_ENV_TELEMETRY' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($lastEnv && preg_match('/([\d\.]+)\s*°C.*?([\d\.]+)\s*%/u', (string)$lastEnv, $em)) {
            $env_temp_disp = $em[1];
            $env_hum_disp  = $em[2];
        }
    } catch (Exception $e) {}
}

// Susun status 5 Rampa D1 - D5
$dock_status = [];
foreach (['D1', 'D2', 'D3', 'D4', 'D5'] as $dCode) {
    $dock_status[$dCode] = [
        'status'     => 'STANDBY',
        'mode_label' => 'SIAGA',
        'job_id'     => 0,
        'job_num'    => '',
        'job_type'   => '',
        'ctr'        => '',
        'truck'      => '',
        'party'      => '',
        'pkgs'       => 0,
        'weight'     => 0.0,
    ];
}

$active_bongkar_cnt = 0;
$active_ambil_cnt   = 0;
if (!isset($completed_jobs_cnt)) {
    $completed_jobs_cnt = 0;
}

foreach ($cfs_jobs as $jb) {
    $st = strtoupper((string)($jb['status'] ?? ''));
    if ($st === 'COMPLETED') {
        $completed_jobs_cnt++;
        continue;
    }
    $rmp = strtoupper(trim((string)($jb['dock_ramp'] ?? '')));
    if (!isset($dock_status[$rmp]) || $dock_status[$rmp]['status'] !== 'STANDBY') {
        continue;
    }
    $jType = strtoupper((string)($jb['job_type'] ?? 'STRIPPING'));
    $isPickup = ($jType === 'STUFFING');
    if ($isPickup) $active_ambil_cnt++;
    else $active_bongkar_cnt++;

    $plateFound = '';
    if (preg_match('/\[PLAT:([^\]]+)\]/i', (string)($jb['tally_notes'] ?? ''), $pm)) {
        $plateFound = strtoupper(trim($pm[1]));
    }
    if ($plateFound === '' && isset($pdo) && !empty($jb['container_number'])) {
        try {
            $tSt = $pdo->prepare("SELECT license_plate FROM trucks WHERE container_number = ? AND status <> 'gate_out' ORDER BY id DESC LIMIT 1");
            $tSt->execute([$jb['container_number']]);
            $plateFound = strtoupper((string)($tSt->fetchColumn() ?: ''));
        } catch (Exception $e) {}
    }

    $dock_status[$rmp] = [
        'status'     => $st ?: 'IN_PROGRESS',
        'mode_label' => $isPickup ? 'AMBIL LCL' : 'BONGKAR LCL',
        'job_id'     => (int)$jb['id'],
        'job_num'    => (string)$jb['job_number'],
        'job_type'   => $jType,
        'ctr'        => (string)$jb['container_number'],
        'truck'      => $plateFound ?: 'Armada Terdaftar',
        'party'      => (string)($jb['shipper_consignee'] ?: 'Customer LCL'),
        'pkgs'       => (int)($jb['total_packages'] ?? 24),
        'weight'     => (float)($jb['total_weight_kg'] ?? 0),
    ];
}

$active_ramps_total = $active_bongkar_cnt + $active_ambil_cnt;
$standby_ramps_cnt  = 5 - $active_ramps_total;

$ready_cargo_cnt      = 0;
$ready_weight_sum     = 0.0;
$ready_cbm_sum        = 0.0;
$dispatched_cargo_cnt = 0;

foreach ($cfs_pallets as $cp) {
    if (strtoupper((string)($cp['status'] ?? '')) === 'DISPATCHED') {
        $dispatched_cargo_cnt++;
    } else {
        $ready_cargo_cnt++;
        $ready_weight_sum += (float)($cp['gross_weight_kg'] ?? 0);
        $ready_cbm_sum    += (float)($cp['cbm'] ?? 0);
    }
}

$firstFreeRamp = 'D1';
foreach ($dock_status as $dk => $dv) {
    if ($dv['status'] === 'STANDBY') {
        $firstFreeRamp = $dk;
        break;
    }
}
?>

<div id="cfsPageRoot" class="space-y-4 animate-fadeIn pb-12">

    <?php if ($action_alert): ?>
    <div class="p-3.5 rounded-xl border flex items-start justify-between gap-3 shadow-xs <?= $action_alert['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-950' : 'bg-rose-50 border-rose-200 text-rose-950' ?>">
        <div class="flex items-start gap-2.5 text-xs">
            <i class="fa-solid <?= $action_alert['type'] === 'success' ? 'fa-circle-check text-emerald-600' : 'fa-triangle-exclamation text-rose-600' ?> text-sm mt-0.5"></i>
            <div>
                <div class="font-extrabold"><?= $action_alert['title'] ?></div>
                <div class="mt-0.5 leading-relaxed"><?= $action_alert['msg'] ?></div>
            </div>
        </div>
        <button type="button" onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-700 text-xs p-1 cursor-pointer">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <?php endif; ?>

    <!-- HEADER RINGKAS GUDANG LCL (1 HALAMAN LURUS TANPA TAB/LAYOUT RAK) -->
    <div class="bg-white rounded-xl px-3.5 py-2.5 shadow-2xs border border-slate-200/80 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div class="flex items-center gap-2.5">
            <div class="w-8 h-8 rounded-lg bg-orange-50 border border-orange-200 text-orange-600 flex items-center justify-center text-sm shrink-0">
                <i class="fa-solid fa-warehouse"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight">Gudang LCL — Rampa Bongkar &amp; Ambil (D1–D5)</h1>
                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        HW-06 Auto-Rampa
                    </span>
                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-blue-50 text-[#0170b9] border border-blue-200">
                        <?= htmlspecialchars($cfsEqId . ' • ' . $cfsOpNm) ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5 shrink-0 text-[11px]">
            <button type="button" onclick="refreshCfsSilent(true)" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-lg transition flex items-center gap-1 cursor-pointer" title="Sinkronkan status Rampa D1-D5 &amp; kargo tanpa reload halaman">
                <i class="fa-solid fa-rotate text-[10px]"></i>
                <span>Sync</span>
            </button>
            <button type="button" onclick="openCfsModal('modalWeighCargo')" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-white font-bold rounded-lg shadow-2xs transition flex items-center gap-1 cursor-pointer">
                <i class="fa-solid fa-weight-scale text-[10px]"></i>
                <span>+ Timbang Kargo (HW-21)</span>
            </button>
            <a href="dashboard.php?page=twin&view=cfs" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white font-bold rounded-lg shadow-2xs transition flex items-center gap-1">
                <i class="fa-solid fa-cube text-amber-300 text-[10px]"></i>
                <span>Digital Twin 3D</span>
            </a>
            <button type="button" onclick="exportCfsExcel()" class="px-2 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-semibold rounded-lg transition flex items-center gap-1 cursor-pointer">
                <i class="fa-solid fa-file-excel text-emerald-600 text-[10px]"></i>
                <span>Excel</span>
            </button>
            <button type="button" onclick="printCfsRekap()" class="px-2 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-semibold rounded-lg transition flex items-center gap-1 cursor-pointer" title="Cetak Rekap Gudang LCL A4">
                <i class="fa-solid fa-print text-[#0170b9] text-[10px]"></i>
                <span>Cetak</span>
            </button>
        </div>
    </div>

    <!-- 4 KARTU KPI RINGKAS -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
        <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs flex items-center justify-between">
            <div>
                <p class="text-[9.5px] font-bold text-slate-400 uppercase tracking-wider">Rampa D1–D5 Aktif</p>
                <div class="flex items-baseline gap-1.5 mt-0.5">
                    <h3 class="text-base font-extrabold text-slate-900"><?= $active_ramps_total ?> / 5</h3>
                    <span class="text-[10px] font-bold text-emerald-600"><?= $standby_ramps_cnt ?> Siaga</span>
                </div>
                <p class="text-[9.5px] text-slate-500 mt-0.5"><?= $active_bongkar_cnt ?> Bongkar &bull; <?= $active_ambil_cnt ?> Ambil</p>
            </div>
            <div class="w-8 h-8 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-truck-ramp-box"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs flex items-center justify-between">
            <div>
                <p class="text-[9.5px] font-bold text-slate-400 uppercase tracking-wider">Antrean LCL Lapangan</p>
                <div class="flex items-baseline gap-1.5 mt-0.5">
                    <h3 class="text-base font-extrabold text-slate-900"><?= count($cfs_auto_candidates) ?></h3>
                    <span class="text-[10px] font-bold text-amber-600">Siap Rampa</span>
                </div>
                <p class="text-[9.5px] text-slate-500 mt-0.5">Deteksi otomatis HW-06</p>
            </div>
            <div class="w-8 h-8 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-satellite-dish"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs flex items-center justify-between">
            <div>
                <p class="text-[9.5px] font-bold text-slate-400 uppercase tracking-wider">Kargo Siap Diambil</p>
                <div class="flex items-baseline gap-1.5 mt-0.5">
                    <h3 class="text-base font-extrabold text-emerald-700"><?= $ready_cargo_cnt ?></h3>
                    <span class="text-[10px] font-bold text-slate-500">Partai LCL</span>
                </div>
                <p class="text-[9.5px] text-slate-500 mt-0.5"><?= number_format($ready_weight_sum, 0, ',', '.') ?> kg &bull; <?= number_format($ready_cbm_sum, 1) ?> CBM</p>
            </div>
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center text-xs">
                <i class="fa-solid fa-boxes-stacked"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-slate-200/80 shadow-2xs flex items-center justify-between">
            <div>
                <p class="text-[9.5px] font-bold text-slate-400 uppercase tracking-wider">Selesai Diambil / Bongkar</p>
                <div class="flex items-baseline gap-1.5 mt-0.5">
                    <h3 class="text-base font-extrabold text-[#004b87]"><?= $dispatched_cargo_cnt ?></h3>
                    <span class="text-[10px] font-bold text-blue-600">Diambil</span>
                </div>
                <p class="text-[9.5px] text-slate-500 mt-0.5"><?= $completed_jobs_cnt ?> Job Rampa Tuntas</p>
            </div>
            <div class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-xs">
                <i class="fa-solid fa-truck-fast"></i>
            </div>
        </div>
    </div>

    <!-- PITA ALUR LURUS GUDANG LCL (END-TO-END & PARALEL) -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-2xs p-3.5">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
            <div class="space-y-1">
                <div class="text-[10px] font-black uppercase tracking-wider text-[#004b87] flex items-center gap-1.5">
                    <i class="fa-solid fa-route text-orange-500"></i>
                    <span>Alur Sederhana Gudang LCL (Truk Masuk &rarr; Bongkar atau Ambil di Rampa &rarr; Gate-Out)</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                    <span class="px-2 py-0.5 rounded-lg bg-slate-100 text-slate-700 font-bold">1. Truk LCL Masuk Gate-In</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 font-extrabold">2. Auto-Sandar Rampa D1–D5 (HW-06: Bongkar / Ambil)</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 font-bold">3. Kargo Tersimpan / Dimuat (<?= htmlspecialchars($cfsEqId) ?>)</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-blue-50 text-[#004b87] border border-blue-200 font-extrabold">4. Selesai &rarr; Truk Lanjut Trigger Gate-Out</span>
                </div>
                <div class="text-[10px] text-slate-500">
                    <strong>Terhubung Otomatis:</strong> Digital Twin 3D menampilkan truk sandar di pintu Rampa D1–D5 &amp; area staging LCL secara live, kontainer selesai bongkar otomatis masuk <strong>Blok EMPTY</strong>, dan tagihan jasa gudang masuk <strong>Billing Odoo</strong>.
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 shrink-0 text-[11px]">
                <a href="dashboard.php?page=trucking" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold">Milestone Truk</a>
                <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="px-2.5 py-1.5 rounded-lg bg-[#004b87] hover:bg-blue-800 text-white font-bold">Tahap 2: Kamera Gate (IN / OUT) &rarr;</a>
            </div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- BAGIAN 1: 5 PINTU RAMPA GUDANG LCL (D1 - D5) — BONGKAR & AMBIL LIVE   -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4 sm:p-5 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-slate-100">
            <div>
                <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span>1. 5 Pintu Rampa Gudang LCL (D1 – D5)</span>
                </h2>
            </div>
            <div class="flex items-center gap-1.5 text-[10.5px] flex-wrap">
                <span class="px-2 py-0.5 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 font-bold">Bongkar LCL (<?= $active_bongkar_cnt ?>)</span>
                <span class="px-2 py-0.5 rounded-lg bg-cyan-50 text-cyan-800 border border-cyan-200 font-bold">Ambil LCL (<?= $active_ambil_cnt ?>)</span>
                <span class="px-2 py-0.5 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold">Siaga (<?= $standby_ramps_cnt ?>)</span>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3.5">
            <?php foreach ($dock_status as $dock_id => $dock):
                $is_idle   = ($dock['status'] === 'STANDBY');
                $is_ambil  = ($dock['job_type'] === 'STUFFING');
                $cardCls   = $is_idle
                    ? 'border-dashed border-slate-300 bg-slate-50/50'
                    : ($is_ambil ? 'border-2 border-cyan-500 bg-cyan-50/20' : 'border-2 border-amber-500 bg-amber-50/20');
                $badgeCls  = $is_idle
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : ($is_ambil ? 'bg-cyan-600 text-white border-cyan-600' : 'bg-amber-500 text-white border-amber-500');
            ?>
            <div id="dock-card-<?= $dock_id ?>" class="rounded-2xl border p-3.5 shadow-2xs flex flex-col justify-between transition <?= $cardCls ?>">
                <div>
                    <div class="flex items-center justify-between gap-1.5 mb-2.5">
                        <div class="flex items-center gap-2">
                            <span class="w-8 h-8 rounded-xl font-black text-xs flex items-center justify-center <?= $is_idle ? 'bg-slate-200 text-slate-700' : ($is_ambil ? 'bg-cyan-700 text-white' : 'bg-amber-600 text-white') ?>">
                                <?= $dock_id ?>
                            </span>
                            <div>
                                <div class="text-xs font-extrabold text-slate-900 leading-tight">Rampa <?= $dock_id ?></div>
                                <div class="text-[9.5px] font-mono text-slate-500"><?= $is_idle ? 'Hidrolik 15T' : htmlspecialchars($dock['job_num']) ?></div>
                            </div>
                        </div>
                        <span class="px-2 py-0.5 rounded-full text-[9px] font-extrabold border <?= $badgeCls ?>">
                            <?= htmlspecialchars($dock['mode_label']) ?>
                        </span>
                    </div>

                    <?php if (!$is_idle): ?>
                    <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 space-y-1 text-xs">
                        <div class="flex items-center justify-between text-[10px] text-slate-500">
                            <span>Truk di Rampa:</span>
                            <strong class="font-mono text-slate-900"><?= htmlspecialchars($dock['truck']) ?></strong>
                        </div>
                        <div class="flex items-center justify-between text-[10px] text-slate-500">
                            <span>Kontainer/Ref:</span>
                            <strong class="font-mono text-[#004b87]"><?= htmlspecialchars($dock['ctr']) ?></strong>
                        </div>
                        <div class="text-[10px] text-slate-600 truncate pt-0.5 border-t border-slate-100" title="<?= htmlspecialchars($dock['party']) ?>">
                            <?= htmlspecialchars($dock['party']) ?>
                        </div>
                        <div class="text-[10px] font-mono text-slate-500">
                            <?= (int)$dock['pkgs'] ?> Koli &bull; <?= number_format($dock['weight'], 0, ',', '.') ?> kg
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="py-6 text-center">
                        <div class="w-10 h-10 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto mb-1.5 text-base">
                            <i class="fa-solid fa-circle-check"></i>
                        </div>
                        <div class="text-xs font-bold text-slate-700">Rampa Kosong</div>
                        <div class="text-[10px] text-slate-500">Siap Truk Bongkar / Ambil</div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="mt-3 pt-2.5 border-t border-slate-200/70 space-y-1.5">
                    <?php if (!$is_idle): ?>
                        <button type="button"
                            onclick="cfsCompleteRampJob(<?= (int)$dock['job_id'] ?>, '<?= htmlspecialchars($dock_id, ENT_QUOTES) ?>', '<?= htmlspecialchars($dock['mode_label'], ENT_QUOTES) ?>', '<?= htmlspecialchars($dock['truck'], ENT_QUOTES) ?>', '<?= htmlspecialchars($dock['ctr'], ENT_QUOTES) ?>', this)"
                            class="w-full py-1.5 px-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-extrabold shadow-xs transition flex items-center justify-center gap-1 cursor-pointer">
                            <i class="fa-solid fa-check"></i>
                            <span>Selesai <?= $is_ambil ? 'Ambil' : 'Bongkar' ?> &rarr; Gate-Out</span>
                        </button>
                        <button type="button" onclick="printTallySheet('<?= htmlspecialchars($dock['job_num'], ENT_QUOTES) ?>', '<?= htmlspecialchars($dock['ctr'], ENT_QUOTES) ?>')" class="w-full py-1 bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 rounded-lg text-[10px] font-semibold transition cursor-pointer">
                            <i class="fa-solid fa-print mr-1"></i>Bukti Tally Rampa A4
                        </button>
                    <?php else: ?>
                        <?php if (!empty($cfs_auto_candidates)):
                            $nx = $cfs_auto_candidates[0];
                            $nxCtr = strtoupper((string)$nx['container_number']);
                            $nxPlt = strtoupper((string)($nx['truck_plate'] ?? ''));
                            $nxIsPu = (($nx['mission_type'] ?? '') === 'lcl_pickup' || stripos((string)($nx['booking_bl_number'] ?? ''), 'LCL-AMB') === 0);
                            $nxMode = $nxIsPu ? 'STUFFING' : 'STRIPPING';
                        ?>
                        <button type="button"
                            onclick="cfsAutoDockIn('<?= htmlspecialchars($dock_id, ENT_QUOTES) ?>', '<?= htmlspecialchars($nxCtr, ENT_QUOTES) ?>', '<?= htmlspecialchars($nxPlt, ENT_QUOTES) ?>', '<?= htmlspecialchars($nxMode, ENT_QUOTES) ?>', this)"
                            class="w-full py-1.5 px-2 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white text-[10.5px] font-extrabold shadow-xs transition flex items-center justify-center gap-1 cursor-pointer">
                            <i class="fa-solid fa-satellite-dish text-[10px]"></i>
                            <span>Auto HW-06 (<?= htmlspecialchars($nxCtr) ?>)</span>
                        </button>
                        <?php else: ?>
                        <div class="py-1 px-2 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-lg text-[10px] font-bold text-center">
                            <i class="fa-solid fa-wave-square mr-1"></i>HW-06 Siaga (Auto Gate-In)
                        </div>
                        <?php endif; ?>
                        <div class="flex items-center gap-1 text-[10px]">
                            <a href="dashboard.php?page=trucking" class="flex-1 py-1 bg-blue-50 hover:bg-blue-100 text-[#0170b9] font-bold rounded-lg text-center transition">Truk LCL &rarr;</a>
                            <button type="button" onclick="openManualRampModal('<?= $dock_id ?>')" class="flex-1 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold rounded-lg transition cursor-pointer">+ Input</button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- BAGIAN 2: DAFTAR MUATAN LCL DI GUDANG (SIAP DIAMBIL VS SUDAH DIAMBIL) -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 flex flex-col lg:flex-row lg:items-center justify-between gap-3 bg-slate-50/50">
            <div>
                <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-boxes-packing text-orange-600"></i>
                    <span>2. Muatan LCL Gudang (<span id="cfsCargoCountBadge"><?= count($cfs_pallets) ?></span> Partai)</span>
                </h2>
            </div>

            <div class="flex flex-wrap items-center gap-2 text-xs">
                <div class="flex items-center gap-1 bg-white p-1 rounded-xl border border-slate-200">
                    <button type="button" onclick="setCfsCargoFilter('ALL')" data-cfs-filter="ALL" class="cfs-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-extrabold bg-[#004b87] text-white cursor-pointer">Semua</button>
                    <button type="button" onclick="setCfsCargoFilter('READY')" data-cfs-filter="READY" class="cfs-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Siap Diambil (<?= $ready_cargo_cnt ?>)</button>
                    <button type="button" onclick="setCfsCargoFilter('OUT')" data-cfs-filter="OUT" class="cfs-filter-btn px-2.5 py-1 rounded-lg text-[11px] font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Sudah Diambil (<?= $dispatched_cargo_cnt ?>)</button>
                </div>
                <div class="relative">
                    <input type="text" id="searchCfsCargoInput" oninput="applyCfsCargoFilter()" placeholder="Cari SSCC / kontainer / pemilik..." class="pl-8 pr-3 py-1.5 bg-white border border-slate-200 rounded-xl text-xs w-52 focus:outline-none focus:ring-1 focus:ring-orange-500">
                    <i class="fa-solid fa-magnifying-glass text-slate-400 text-xs absolute left-2.5 top-2.5"></i>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse" id="cfsCargoTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                <thead class="bg-slate-50 text-[10px] uppercase font-extrabold text-slate-500 border-b border-slate-200">
                    <tr>
                        <th class="py-2.5 px-3 text-center w-10">No</th>
                        <th class="py-2.5 px-3">Kode Barcode LCL (SSCC-18)</th>
                        <th class="py-2.5 px-3">Ex-Kontainer &amp; Dokumen</th>
                        <th class="py-2.5 px-3">Barang &amp; Penerima (Consignee)</th>
                        <th class="py-2.5 px-3 text-right">Koli / Berat / CBM</th>
                        <th class="py-2.5 px-3 text-center">Status di Gudang</th>
                        <th class="py-2.5 px-3 whitespace-nowrap">Waktu Catat (WIB)</th>
                        <th class="py-2.5 px-3 text-right whitespace-nowrap">Pengambilan / Label</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($cfs_pallets)): ?>
                    <tr>
                        <td colspan="8" class="py-8 text-center text-slate-500">
                            Belum ada kargo LCL tersimpan di gudang. Selesaikan bongkar di Rampa D1–D5 atau klik <strong>+ Timbang Kargo (HW-21)</strong> di atas.
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($cfs_pallets as $idx => $p):
                        $rawSt  = strtoupper((string)($p['status'] ?? 'IN_RACK'));
                        $isOut  = ($rawSt === 'DISPATCHED');
                        $isLoadingRamp = ($rawSt === 'STAGING_OUT');
                        $fState = $isOut ? 'OUT' : 'READY';
                        $sText  = strtolower(($p['pallet_sscc'] ?? '') . ' ' . ($p['container_origin'] ?? '') . ' ' . ($p['commodity_name'] ?? '') . ' ' . ($p['consignee'] ?? ''));
                    ?>
                    <tr class="hover:bg-orange-50/30 transition cfs-cargo-row" data-state="<?= $fState ?>" data-search="<?= htmlspecialchars($sText) ?>">
                        <td class="py-2.5 px-3 text-center font-mono text-slate-400" data-row-num><?= $idx + 1 ?></td>
                        <td class="py-2.5 px-3 font-mono">
                            <div class="font-bold text-slate-900"><?= htmlspecialchars($p['pallet_sscc']) ?></div>
                            <span class="text-[9.5px] text-slate-400">GS1-128 Barcode</span>
                        </td>
                        <td class="py-2.5 px-3 font-mono">
                            <div class="font-bold text-[#004b87]"><?= htmlspecialchars($p['container_origin'] ?: 'LCL-DIRECT') ?></div>
                            <span class="text-[10px] text-slate-500"><?= htmlspecialchars($p['customs_doc'] ?: 'SPPB-LCL') ?></span>
                        </td>
                        <td class="py-2.5 px-3">
                            <div class="font-bold text-slate-900"><?= htmlspecialchars($p['commodity_name'] ?: 'Kargo Konsolidasi LCL') ?></div>
                            <div class="text-[10.5px] text-slate-500"><?= htmlspecialchars($p['consignee'] ?: '-') ?></div>
                        </td>
                        <td class="py-2.5 px-3 text-right font-mono">
                            <div class="font-bold text-slate-800"><?= (int)($p['carton_count'] ?? 0) ?> Koli &bull; <?= number_format((float)($p['gross_weight_kg'] ?? 0), 0, ',', '.') ?> kg</div>
                            <div class="text-[10px] text-slate-500"><?= number_format((float)($p['cbm'] ?? 0), 2) ?> CBM</div>
                        </td>
                        <td class="py-2.5 px-3 text-center">
                            <?php if ($isOut): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600 border border-slate-200">SUDAH DIAMBIL</span>
                            <?php elseif ($isLoadingRamp): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-cyan-50 text-cyan-800 border border-cyan-200">PROSES AMBIL DI RAMPA</span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-50 text-emerald-700 border border-emerald-200">SIAP DIAMBIL</span>
                            <?php endif; ?>
                        </td>
                        <td class="py-2.5 px-3 whitespace-nowrap font-mono text-[10.5px]">
                            <?php $cfsTsRaw = $p['created_at'] ?? ($p['entry_date'] ?? null); ?>
                            <div class="font-bold text-slate-700"><?= $cfsTsRaw ? date('d/m H:i:s', strtotime($cfsTsRaw)) . ' WIB' : '-' ?></div>
                            <div class="text-[9.5px] <?= $isOut ? 'text-emerald-700 font-bold' : 'text-slate-400' ?>"><?= $isOut ? 'Status: Dispatched' : 'Staging Gudang LCL' ?></div>
                        </td>
                        <td class="py-2.5 px-3 text-right whitespace-nowrap">
                            <div class="cidp-cell-actions inline-flex items-center gap-1" data-align="right">
                                <?php if (!$isOut && !$isLoadingRamp): ?>
                                <button type="button"
                                    onclick="cfsPickupCargoRamp('<?= htmlspecialchars($p['pallet_sscc'], ENT_QUOTES) ?>', '<?= htmlspecialchars($p['commodity_name'] ?? 'Kargo LCL', ENT_QUOTES) ?>', this)"
                                    class="px-2.5 py-1 rounded-lg bg-cyan-600 hover:bg-cyan-700 text-white text-[10.5px] font-extrabold shadow-2xs transition cursor-pointer"
                                    title="Arahkan truk pengambil ke rampa kosong untuk memuat kargo ini">
                                    <i class="fa-solid fa-truck-pickup mr-1"></i>Ambil di Rampa &rarr;
                                </button>
                                <?php elseif ($isLoadingRamp): ?>
                                <span class="text-[10px] font-bold text-cyan-700 mr-1">Klik Selesai di Kartu Rampa &uarr;</span>
                                <?php else: ?>
                                <a href="dashboard.php?page=gate&mode=scan_out#gateBarcodeScannerPanel" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10px] font-bold">
                                    Scan Gate-Out &rarr;
                                </a>
                                <?php endif; ?>
                                <button type="button" onclick="showGs1LabelModal('<?= htmlspecialchars($p['pallet_sscc'], ENT_QUOTES) ?>', '<?= htmlspecialchars($p['commodity_name'] ?? '', ENT_QUOTES) ?>', '<?= htmlspecialchars($p['consignee'] ?? '', ENT_QUOTES) ?>', '<?= (int)($p['carton_count'] ?? 0) ?>', '<?= (float)($p['gross_weight_kg'] ?? 0) ?>')" class="w-7 h-7 rounded-lg bg-orange-50 hover:bg-orange-100 text-orange-600 inline-flex items-center justify-center text-xs cursor-pointer" title="Cetak Label Barcode GS1">
                                    <i class="fa-solid fa-barcode"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- MODAL 1: INPUT RAMPA BONGKAR / AMBIL MANUAL -->
<div id="modalManualRamp" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full overflow-hidden border border-slate-100 text-xs">
        <div class="bg-[#004b87] p-4 text-white flex items-center justify-between">
            <div>
                <h3 class="font-extrabold text-sm">Daftarkan Truk ke Rampa Gudang LCL</h3>
                <p class="text-[10.5px] text-blue-100">Pilih misi Bongkar Muatan atau Ambil Barang di Rampa D1–D5</p>
            </div>
            <button type="button" onclick="closeCfsModal('modalManualRamp')" class="text-white/80 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark text-base"></i></button>
        </div>
        <form method="POST" onsubmit="return window.submitCfsModalForm(event, this)" class="p-5 space-y-3.5">
            <input type="hidden" name="cfs_action" value="create_job">
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Jenis Aktivitas *</label>
                    <select name="job_type" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-800">
                        <option value="STRIPPING">BONGKAR LCL (Turun Barang)</option>
                        <option value="STUFFING">AMBIL LCL (Muat Keluar)</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Rampa Tujuan *</label>
                    <select name="dock_ramp" id="manualRampSelect" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold text-slate-800">
                        <?php foreach (['D1', 'D2', 'D3', 'D4', 'D5'] as $dOpt): ?>
                        <option value="<?= $dOpt ?>" <?= $dOpt === $firstFreeRamp ? 'selected' : '' ?>>Rampa <?= $dOpt ?> (<?= $dock_status[$dOpt]['status'] === 'STANDBY' ? 'Kosong' : 'Terisi' ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Plat Nomor Truk *</label>
                    <input type="text" name="truck_plate" required value="B <?= rand(9100, 9899) ?> CFS" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold uppercase">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">No. Kontainer / Kode LCL *</label>
                    <input type="text" name="container_number" required value="<?= htmlspecialchars($cfs_auto_candidates[0]['container_number'] ?? ('LCL-' . date('His'))) ?>" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold uppercase text-[#004b87]">
                </div>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Pemilik Barang / Consignee *</label>
                <input type="text" name="shipper_consignee" required value="PT Mitra Konsolidasi LCL" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Jumlah Koli</label>
                    <input type="number" name="total_packages" value="28" min="1" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Berat Kotor (kg)</label>
                    <input type="number" step="0.1" name="total_weight_kg" value="8500" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono">
                </div>
            </div>
            <div class="pt-2 flex justify-end gap-2">
                <button type="button" onclick="closeCfsModal('modalManualRamp')" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 bg-orange-600 hover:bg-orange-700 text-white font-extrabold rounded-xl cursor-pointer">Aktifkan Rampa</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 2: TIMBANG KARGO LCL (HW-21 FLOOR SCALE 3T & HW-19 BARCODE) -->
<div id="modalWeighCargo" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full overflow-hidden border border-slate-100 text-xs">
        <div class="bg-amber-500 p-4 text-slate-950 flex items-center justify-between">
            <div>
                <h3 class="font-extrabold text-sm">Timbang &amp; Terima Kargo LCL (HW-21 &amp; HW-19)</h3>
                <p class="text-[10.5px] font-medium">Mencatat kargo langsung ke daftar Siap Diambil &amp; Digital Twin 3D</p>
            </div>
            <button type="button" onclick="closeCfsModal('modalWeighCargo')" class="text-slate-900/70 hover:text-slate-950 cursor-pointer"><i class="fa-solid fa-xmark text-base"></i></button>
        </div>
        <form method="POST" onsubmit="return window.submitCfsWeighForm(event, this)" class="p-5 space-y-3.5">
            <input type="hidden" name="cfs_action" value="weigh_add_cargo">
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Ex-Kontainer / Referensi</label>
                    <input type="text" name="container_origin" value="<?= htmlspecialchars($cfs_auto_candidates[0]['container_number'] ?? 'LCL-DIRECT') ?>" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold uppercase">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Jumlah Koli</label>
                    <input type="number" name="carton_count" value="24" min="1" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono">
                </div>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Nama Komoditas Barang *</label>
                <input type="text" name="commodity_name" required value="Komponen Otomotif & Elektronik LCL" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-semibold">
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Penerima / Consignee *</label>
                <input type="text" name="consignee" required value="PT Mitra Distribusi Nusantara" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Berat Sensor HW-21 (kg) *</label>
                    <input type="number" step="0.5" name="gross_weight_kg" value="640.0" required class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold text-amber-800">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Volume Laser (CBM) *</label>
                    <input type="number" step="0.05" name="cbm" value="1.85" required class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono font-bold text-amber-800">
                </div>
            </div>
            <div class="pt-2 flex justify-end gap-2">
                <button type="button" onclick="closeCfsModal('modalWeighCargo')" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold rounded-xl cursor-pointer">Simpan &amp; Terbitkan SSCC</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 3: CETAK LABEL BARCODE GS1 SSCC-18 -->
<div id="modalGs1Label" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-sm w-full overflow-hidden border border-slate-200 text-xs">
        <div class="bg-slate-900 p-4 text-white flex items-center justify-between">
            <span class="font-extrabold">Label Kargo LCL (GS1-128 / SSCC-18)</span>
            <button type="button" onclick="closeCfsModal('modalGs1Label')" class="text-white/70 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="p-5 space-y-2.5 font-mono">
            <div class="border-2 border-slate-900 rounded-xl p-3.5 space-y-1.5 bg-white">
                <div class="text-[10px] text-slate-500">CONSIGNEE:</div>
                <div class="font-bold text-slate-900 font-sans text-sm" id="lblConsignee">-</div>
                <div class="text-[10px] text-slate-500 pt-1 border-t border-slate-200">KOMODITAS &amp; KOLI:</div>
                <div class="font-bold text-slate-800 font-sans" id="lblCommodity">-</div>
                <div class="flex justify-between text-[11px] pt-1">
                    <span id="lblCartons">-</span>
                    <strong id="lblWeight">-</strong>
                </div>
                <div class="pt-2 border-t border-dashed border-slate-300 text-center">
                    <div class="text-xs font-black tracking-widest text-slate-900" id="lblSsccHuman">(00) -</div>
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-1 font-sans">
                <button type="button" onclick="closeCfsModal('modalGs1Label')" class="px-3.5 py-1.5 bg-slate-100 rounded-lg font-bold text-slate-700 cursor-pointer">Tutup</button>
                <button type="button" onclick="printCurrentGs1Label()" class="px-4 py-1.5 bg-[#0170b9] text-white rounded-lg font-bold cursor-pointer"><i class="fa-solid fa-print mr-1"></i>Cetak Label</button>
            </div>
        </div>
    </div>
</div>

<script>
window.cfsPalletsData = <?= json_encode($cfs_pallets) ?>;
window._cidpCfsSync = window._cidpCfsSync || { filter: 'ALL', refreshing: false, started: false, knownSig: '' };
window.currentCfsFilter = window._cidpCfsSync.filter || 'ALL';

window.cfsCompleteRampJob = function(jobId, rampCode, modeLabel, truckPlate, ctrNum, btn) {
    return window.cidpTriggerAction({
        endpoint: 'api/cfs_action.php',
        title: 'Konfirmasi Selesai Rampa ' + rampCode,
        target: (truckPlate || 'Armada') + ' • ' + (ctrNum || '-'),
        message: 'Selesaikan ' + modeLabel + ' di Rampa ' + rampCode + ' sekarang? Truk ' + (truckPlate || '') + ' akan langsung masuk antrean Siap Trigger Gate-Out.',
        tone: 'warning',
        confirmText: 'Ya, Selesai & Siap Gate-Out',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'complete_job', job_id: jobId, dock_ramp: rampCode }
    });
};

window.cfsAutoDockIn = function(rampCode, ctrNum, truckPlate, jobType, btn) {
    return window.cidpTriggerAction({
        endpoint: 'api/cfs_action.php',
        title: 'Aktifkan Rampa ' + rampCode + ' (HW-06)',
        target: ctrNum + (truckPlate ? (' • ' + truckPlate) : ''),
        message: 'Sandarkan ' + ctrNum + ' ke Rampa ' + rampCode + ' (' + (jobType === 'STUFFING' ? 'AMBIL LCL' : 'BONGKAR LCL') + ')?',
        tone: 'primary',
        confirmText: 'Ya, Aktifkan Rampa ' + rampCode,
        cancelText: 'Batal',
        btn: btn,
        payload: {
            action: 'auto_dock_in',
            dock_ramp: rampCode,
            container_number: ctrNum,
            truck_plate: truckPlate || '',
            job_type: jobType || 'STRIPPING'
        }
    });
};

window.cfsPickupCargoRamp = function(sscc, commodity, btn) {
    return window.cidpTriggerAction({
        endpoint: 'api/cfs_action.php',
        title: 'Panggil Truk Pengambil ke Rampa LCL',
        target: 'SSCC ' + sscc,
        message: 'Arahkan truk pengambil ke rampa kosong untuk memuat kargo "' + (commodity || 'LCL') + '"?',
        tone: 'primary',
        confirmText: 'Ya, Sandarkan ke Rampa',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'pickup_cargo_ramp', pallet_sscc: sscc }
    });
};

window.submitCfsModalForm = function(ev, form) {
    if (ev) {
        ev.preventDefault();
        ev.stopPropagation();
    }
    const fd = new FormData(form);
    const submitBtn = form.querySelector('button[type="submit"]');
    closeCfsModal('modalManualRamp');
    window.cidpTriggerAction({
        endpoint: 'api/cfs_action.php',
        title: 'Daftarkan Truk ke Rampa ' + (fd.get('dock_ramp') || 'D1'),
        target: (fd.get('truck_plate') || '-') + ' • ' + (fd.get('container_number') || '-'),
        message: 'Aktifkan tugas ' + (fd.get('job_type') === 'STUFFING' ? 'AMBIL LCL' : 'BONGKAR LCL') + ' di Rampa ' + (fd.get('dock_ramp') || 'D1') + '?',
        tone: 'primary',
        confirmText: 'Ya, Aktifkan Rampa',
        cancelText: 'Batal',
        btn: submitBtn,
        payload: {
            action: 'create_job',
            dock_ramp: fd.get('dock_ramp') || '',
            container_number: fd.get('container_number') || '',
            truck_plate: fd.get('truck_plate') || '',
            job_type: fd.get('job_type') || 'STRIPPING',
            shipper_consignee: fd.get('shipper_consignee') || '',
            total_packages: parseInt(fd.get('total_packages') || '24', 10) || 24,
            total_weight_kg: parseFloat(fd.get('total_weight_kg') || '8500') || 8500
        }
    });
    return false;
};

window.submitCfsWeighForm = function(ev, form) {
    if (ev) {
        ev.preventDefault();
        ev.stopPropagation();
    }
    const fd = new FormData(form);
    const submitBtn = form.querySelector('button[type="submit"]');
    closeCfsModal('modalWeighCargo');
    window.cidpTriggerAction({
        endpoint: 'api/cfs_action.php',
        title: 'Simpan & Terbitkan SSCC-18 (HW-21)',
        target: (fd.get('container_origin') || 'LCL-DIRECT') + ' • ' + (fd.get('gross_weight_kg') || '0') + ' kg',
        message: 'Simpan hasil timbangan kargo "' + (fd.get('commodity_name') || 'Kargo LCL') + '" & terbitkan label SSCC-18?',
        tone: 'primary',
        confirmText: 'Ya, Simpan & Terbitkan',
        cancelText: 'Batal',
        btn: submitBtn,
        payload: {
            action: 'weigh_add_cargo',
            container_origin: fd.get('container_origin') || 'LCL-DIRECT',
            commodity_name: fd.get('commodity_name') || 'Kargo Konsolidasi LCL',
            consignee: fd.get('consignee') || 'PT Mitra Distribusi Nusantara',
            carton_count: parseInt(fd.get('carton_count') || '24', 10) || 24,
            gross_weight_kg: parseFloat(fd.get('gross_weight_kg') || '640') || 640,
            cbm: parseFloat(fd.get('cbm') || '1.85') || 1.85
        }
    });
    return false;
};

window.refreshCfsSilent = async function(showToast) {
    const st = window._cidpCfsSync || (window._cidpCfsSync = { filter: 'ALL', refreshing: false, started: false, knownSig: '' });
    if (st.refreshing || !document.getElementById('cfsPageRoot')) return;
    const modalsOpen = ['#modalManualRamp', '#modalWeighCargo', '#modalGs1Label', '#cidpActionConfirmModal']
        .some(sel => {
            const m = document.querySelector(sel);
            return m && !m.classList.contains('hidden');
        });
    if (modalsOpen) return;
    st.refreshing = true;
    try {
        const res = await fetch(window.location.href, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'CIDP-Soft-Refresh', 'Cache-Control': 'no-cache' }
        });
        if (res.ok && typeof window.cidpApplyHtmlSnapshot === 'function') {
            const htmlTxt = await res.text();
            window.cidpApplyHtmlSnapshot(htmlTxt, { silentToast: true });
            if (showToast && window.cidpToast) {
                window.cidpToast('Data Gudang LCL Tersinkron', 'Status Rampa D1–D5 & daftar muatan diperbarui tanpa reload halaman.', 'info');
            }
        }
    } catch (e) {
        console.warn('CFS live sync skipped:', e);
    } finally {
        st.refreshing = false;
    }
};

function openCfsModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.remove('hidden');
        el.classList.add('flex');
    }
}
function closeCfsModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.add('hidden');
        el.classList.remove('flex');
    }
}
function openManualRampModal(dockId) {
    const sel = document.getElementById('manualRampSelect');
    if (sel && dockId) sel.value = dockId;
    openCfsModal('modalManualRamp');
}

function setCfsCargoFilter(mode) {
    const nextMode = mode || 'ALL';
    window.currentCfsFilter = nextMode;
    if (window._cidpCfsSync) window._cidpCfsSync.filter = nextMode;
    document.querySelectorAll('.cfs-filter-btn').forEach(btn => {
        const active = (btn.getAttribute('data-cfs-filter') === nextMode);
        btn.className = 'cfs-filter-btn px-2.5 py-1 rounded-lg text-[11px] cursor-pointer ' + (active ? 'font-extrabold bg-[#004b87] text-white' : 'font-bold text-slate-600 hover:bg-slate-100');
    });
    applyCfsCargoFilter();
}

window.cidpOnSoftRefresh = function() {
    if (!document.getElementById('cfsPageRoot')) return;
    const st = window._cidpCfsSync || {};
    setCfsCargoFilter(st.filter || 'ALL');
};

(function initCfsLiveSync() {
    const st = window._cidpCfsSync || (window._cidpCfsSync = { filter: 'ALL', refreshing: false, started: false, knownSig: '' });
    if (st.started) return;
    st.started = true;

    async function pollDbSig(triggerRefresh) {
        if (document.hidden || !document.getElementById('cfsPageRoot')) return;
        const modalsOpen = ['#modalManualRamp', '#modalWeighCargo', '#modalGs1Label', '#cidpActionConfirmModal']
            .some(sel => {
                const m = document.querySelector(sel);
                return m && !m.classList.contains('hidden');
            });
        if (modalsOpen) return;
        try {
            const url = 'api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(st.knownSig || '');
            const r = await fetch(url, { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
            if (!r.ok) return;
            const d = await r.json();
            const liveSig = d ? (d.db_signature || (d.system && d.system.db_signature) || '') : '';
            if (liveSig) {
                if (!st.knownSig) {
                    st.knownSig = liveSig;
                } else if (triggerRefresh && !d.unchanged && liveSig !== st.knownSig) {
                    st.knownSig = liveSig;
                    await window.refreshCfsSilent(false);
                }
            }
        } catch (_) {}
    }

    try {
        if (typeof BroadcastChannel !== 'undefined') {
            const bc = new BroadcastChannel('cidp_twin_sync');
            bc.onmessage = () => {
                pollDbSig(true);
            };
        }
    } catch (_) {}

    window.addEventListener('storage', function(ev) {
        if (ev && ev.key === 'cidp_twin_sync_pulse') {
            pollDbSig(true);
        }
    });

    pollDbSig(false);
    setInterval(() => pollDbSig(true), 3500);
})();

function applyCfsCargoFilter() {
    const q = (document.getElementById('searchCfsCargoInput')?.value || '').trim().toLowerCase();
    const st = window.currentCfsFilter || 'ALL';
    const rows = document.querySelectorAll('.cfs-cargo-row');
    let shown = 0;
    rows.forEach(r => {
        const matchState = (st === 'ALL' || r.getAttribute('data-state') === st);
        const matchQ = (!q || (r.getAttribute('data-search') || '').includes(q));
        const ok = (matchState && matchQ);
        r.dataset.filteredOut = ok ? '0' : '1';
        r.classList.toggle('hidden', !ok);
        if (ok) shown++;
    });
    if (window.CIDPTableTools) {
        const res = window.CIDPTableTools.apply('#cfsCargoTable');
        if (res && typeof res.shownCount === 'number') shown = res.shownCount;
    }
    const badge = document.getElementById('cfsCargoCountBadge');
    if (badge) badge.textContent = shown;
}

function showGs1LabelModal(sscc, commodity, consignee, cartons, weight) {
    document.getElementById('lblConsignee').textContent = consignee || '-';
    document.getElementById('lblCommodity').textContent = commodity || '-';
    document.getElementById('lblCartons').textContent = (cartons || 0) + ' Koli';
    document.getElementById('lblWeight').textContent = Number(weight || 0).toFixed(1) + ' kg';
    document.getElementById('lblSsccHuman').textContent = '(00) ' + sscc;
    openCfsModal('modalGs1Label');
}

function printCurrentGs1Label() {
    const sscc = document.getElementById('lblSsccHuman')?.textContent.trim() || '';
    const consignee = document.getElementById('lblConsignee')?.textContent.trim() || '';
    const commodity = document.getElementById('lblCommodity')?.textContent.trim() || '';
    const cartons = document.getElementById('lblCartons')?.textContent.trim() || '';
    const weight = document.getElementById('lblWeight')?.textContent.trim() || '';
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printGS1Label === 'function') {
        CIDPPrint.printGS1Label({ sscc, consignee, commodity, rack: 'GUDANG-LCL', cartons, weight });
    } else if (window.cidpToast) {
        window.cidpToast('Modul Cetak Belum Siap', 'Pastikan print-engine dimuat sebelum mencetak label GS1.', 'warning');
    }
}

function printTallySheet(jobNum, ctrNum) {
    window.open('document.php?type=cfs_tally&job=' + encodeURIComponent(jobNum || '') + '&container=' + encodeURIComponent(ctrNum || '') + '&autoprint=1', '_blank');
}

function exportCfsExcel() {
    const pallets = window.cfsPalletsData || [];
    const exportData = pallets.map((p, idx) => ({
        'No': idx + 1,
        'No. Barcode SSCC-18': p.pallet_sscc,
        'Ex-Kontainer': p.container_origin || 'LCL-DIRECT',
        'Komoditas': p.commodity_name,
        'Penerima / Consignee': p.consignee,
        'Koli': p.carton_count,
        'Berat (kg)': p.gross_weight_kg,
        'Volume (CBM)': p.cbm,
        'Status Gudang': p.status === 'DISPATCHED' ? 'SUDAH DIAMBIL' : 'SIAP DIAMBIL',
        'Waktu Masuk': p.entry_date
    }));
    if (typeof XLSX !== 'undefined' && exportData.length > 0) {
        const ws = XLSX.utils.json_to_sheet(exportData);
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, 'Kargo_Gudang_LCL');
        XLSX.writeFile(wb, 'CIDP_Gudang_LCL_' + new Date().toISOString().slice(0, 10) + '.xlsx');
    } else {
        printCfsRekap();
    }
}

function printCfsRekap() {
    if (typeof CIDPPrint === 'undefined' || typeof CIDPPrint.printTableReport !== 'function') {
        window.open('document.php?type=cfs_tally&autoprint=1', '_blank');
        return;
    }
    const headers = ['SSCC-18', 'Ex-Kontainer', 'Komoditas', 'Consignee', 'Koli', 'Berat (kg)', 'Status'];
    const rows = (window.cfsPalletsData || []).map(p => [
        p.pallet_sscc,
        p.container_origin || 'LCL-DIRECT',
        p.commodity_name || '-',
        p.consignee || '-',
        (p.carton_count || 0) + ' Koli',
        Number(p.gross_weight_kg || 0).toLocaleString('id-ID') + ' kg',
        p.status === 'DISPATCHED' ? 'SUDAH DIAMBIL' : 'SIAP DIAMBIL'
    ]);
    CIDPPrint.printTableReport('LAPORAN OPERASIONAL GUDANG LCL (RAMPA BONGKAR & AMBIL D1-D5)', headers, rows, {
        category: 'GUDANG-LCL',
        stats: [
            { label: 'Rampa Aktif', value: '<?= $active_ramps_total ?> / 5 Rampa' },
            { label: 'Kargo Siap Diambil', value: '<?= $ready_cargo_cnt ?> Partai' },
            { label: 'Sudah Diambil', value: '<?= $dispatched_cargo_cnt ?> Partai' }
        ]
    });
}
</script>
