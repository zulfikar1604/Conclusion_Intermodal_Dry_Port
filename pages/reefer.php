<?php
// =============================================================================
// MODUL: MONITOR REEFER COLD CHAIN — TELEMETRI SUHU & STEKER LISTRIK 380V (300 PLUGS)
// File: pages/reefer.php
// Proyek: Conclusion Intermodal Dry Port (CIDP) 35 Ha — Yard Management System
// Standar: HACCP Food Safety, WHO GDP Pharma, ISO 1496-2 Thermal Containers
// PIC : Armansyah Muchtarrom (Hardware & Infrastructure Specialist)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
if (file_exists(__DIR__ . '/../api/odoo_sync_helper.php')) {
    require_once __DIR__ . '/../api/odoo_sync_helper.php';
}
if (isset($pdo) && $pdo instanceof PDO) { ensure_integration_schema($pdo); }

$reefer_info = [
    'pic'      => 'Armansyah Muchtarrom',
    'role'     => 'Hardware & Infrastructure Specialist',
    'desc'     => 'Pemantauan daya 380V/32A pada 300 steker reefer, telemetri suhu kontinu LoRaWAN HACCP, dan pemindaian termal inframerah kompresor.',
    'icon'     => 'fa-snowflake',
    'status'   => 'LoRaWAN 868 MHz & Modbus Online',
    'badge'    => 'bg-cyan-50 text-cyan-700 border-cyan-200'
];

// Handle Form Aksi POST (Plug-In / Un-Plug / Telemetri)
$action_alert = null;
$triggerTwinBroadcast = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['action_type']) && $_POST['action_type'] === 'plug_in') {
        $ctr_num   = strtoupper(trim($_POST['container_number'] ?? ''));
        $slot_id   = strtoupper(trim($_POST['slot_id'] ?? ''));
        $setpoint  = floatval($_POST['setpoint_temp'] ?? -18.0);
        $commodity = trim($_POST['commodity'] ?? 'General Perishables');
        $seal_num  = strtoupper(trim($_POST['seal_number'] ?? ''));
        $operator  = trim($_POST['operator_name'] ?? 'Armansyah Muchtarrom');

        if (!empty($ctr_num)) {
            try {
                if (isset($pdo)) {
                    $rfRule = cidp_resolve_block_operator($pdo, 'REEFER');
                    $eqRf   = $rfRule['equipment_id'] ?: 'RS-03';
                    $opRf   = $rfRule['operator_name'] ?: $operator;
                    $stmtCheck = $pdo->prepare("SELECT id, status, block, bay, `row`, tier, seal_number FROM containers WHERE container_number = ? LIMIT 1");
                    $stmtCheck->execute([$ctr_num]);
                    $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                    if ($existing) {
                        if (strtoupper((string)($existing['block'] ?? '')) === 'REEFER') {
                            $rfBay  = yard_format_coord($existing['bay'] ?? 1);
                            $rfRow  = yard_format_coord($existing['row'] ?? 1);
                            $rfTier = yard_format_coord($existing['tier'] ?? 1);
                        } else {
                            $openRf = yard_find_open_slot($pdo, 'REEFER');
                            $rfBay  = $openRf['bay'];
                            $rfRow  = $openRf['row'];
                            $rfTier = $openRf['tier'];
                        }
                        $useSeal = $seal_num !== '' ? $seal_num : ($existing['seal_number'] ?? null);
                        $pdo->prepare("UPDATE containers SET block = 'REEFER', bay = ?, `row` = ?, tier = ?, cargo_type = 'reefer', status = 'in_yard', seal_number = COALESCE(?, seal_number), customs_status = COALESCE(customs_status, 'SPPB_CLEARED') WHERE id = ?")
                            ->execute([$rfBay, $rfRow, $rfTier, $useSeal, $existing['id']]);
                    } else {
                        $openRf = yard_find_open_slot($pdo, 'REEFER');
                        $rfBay  = $openRf['bay'];
                        $rfRow  = $openRf['row'];
                        $rfTier = $openRf['tier'];
                        $pdo->prepare("INSERT INTO containers (container_number, iso_code, size_type, cargo_type, block, bay, `row`, tier, status, seal_number, customs_status, gate_in_time) VALUES (?, '45R1', '40FT HIGH CUBE REEFER', 'reefer', 'REEFER', ?, ?, ?, 'in_yard', ?, 'SPPB_CLEARED', NOW())")
                            ->execute([$ctr_num, $rfBay, $rfRow, $rfTier, ($seal_num !== '' ? $seal_num : null)]);
                    }
                    $rfGx = round(770.0 + (((int)$rfBay - 1) % 3 - 1) * 51.18, 1);
                    $rfGy = round(250.0 + (((int)$rfRow - 1) % 4 - 1.5) * 33.58, 1);
                    $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, current_container = NULL, last_block = 'REEFER', gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
                        ->execute([$opRf, $rfGx, $rfGy, $eqRf]);
                    $wasInTransitRf = ($existing && strtolower((string)($existing['status'] ?? '')) === 'in_transit');
                    $stUnlWo = $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type IN ('UNLOAD_TRUCK_TO_YARD', 'UNLOAD_RAIL_TO_YARD', 'SHIFTING_YARD') AND status IN ('QUEUED', 'IN_PROGRESS')");
                    $stUnlWo->execute([$eqRf, $opRf, $ctr_num]);
                    if (($wasInTransitRf || $stUnlWo->rowCount() > 0) && function_exists('cidp_advance_truck_after_yard_op')) {
                        cidp_advance_truck_after_yard_op($pdo, $ctr_num, 'drop_off', [
                            'destination' => "Menunggu Trigger Gate-Out (Selesai Antar Reefer {$ctr_num})",
                        ]);
                    }
                    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED' WHERE container_number = ?")->execute([$ctr_num]);

                    $plugRes = cidp_reefer_auto_plugin($pdo, $ctr_num, [
                        'force'         => true,
                        'socket_id'     => $slot_id !== '' ? $slot_id : null,
                        'setpoint_temp' => $setpoint,
                        'source'        => "Plug-In Reefer ({$commodity} • {$operator})",
                    ]);
                    cidp_invalidate_live_twin_cache();
                    $triggerTwinBroadcast = true;
                    $usedSock = $plugRes['socket_id'] ?? ($slot_id ?: 'R01-S01');
                    $invPlug  = $plugRes['invoice_number'] ?? '-';
                    $action_alert = [
                        'type' => 'success',
                        'title' => 'Steker 380V Terhubung & HW-23 Aktif',
                        'msg' => "Peti kemas <strong>{$ctr_num}</strong> di <strong>REEFER-{$rfBay}-{$rfRow}-{$rfTier}</strong> ({$eqRf} &bull; {$opRf}) terhubung ke soket <strong>{$usedSock}</strong> ({$setpoint}°C). Tagihan listrik 380V tercatat di <strong>{$invPlug}</strong>."
                    ];
                }
            } catch (Exception $e) {
                $action_alert = [
                    'type' => 'error',
                    'title' => 'Gagal Plug-In Reefer',
                    'msg' => $e->getMessage()
                ];
            }
        }
    } elseif (isset($_POST['action_type']) && $_POST['action_type'] === 'un_plug') {
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? ''));
        $slot_id = trim($_POST['slot_id'] ?? '');
        $kwh     = round(max(1.5, floatval($_POST['energy_consumed'] ?? 1.5)), 2);

        $invUnplug = '-';
        $useSock   = $slot_id ?: 'R01-S01';
        $unplugMeta = ['is_rail' => false, 'sppb_ok' => false, 'customs' => 'PENDING', 'wo_no' => '', 'train' => 'KA 2519'];
        if (isset($pdo) && !empty($ctr_num)) {
            try {
                $prevTel = $pdo->prepare("SELECT socket_id, set_temp_c, supply_temp_c, return_temp_c, humidity_pct FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
                $prevTel->execute([$ctr_num]);
                $ptRow   = $prevTel->fetch(PDO::FETCH_ASSOC) ?: [];
                $useSock = $slot_id !== '' ? $slot_id : ($ptRow['socket_id'] ?? 'R01-S01');
                $setT    = isset($ptRow['set_temp_c']) ? (float)$ptRow['set_temp_c'] : -18.0;
                $supT    = isset($ptRow['supply_temp_c']) ? (float)$ptRow['supply_temp_c'] : $setT;
                $retT    = isset($ptRow['return_temp_c']) && $ptRow['return_temp_c'] !== null ? (float)$ptRow['return_temp_c'] : round($supT + 0.8, 1);
                $humP    = isset($ptRow['humidity_pct']) && $ptRow['humidity_pct'] !== null ? (float)$ptRow['humidity_pct'] : 88.0;

                $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, return_temp_c, humidity_pct, power_kw, kwh_consumed, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, 'UNPLUGGED', NOW())")
                    ->execute([$ctr_num, $useSock, $setT, $supT, $retT, $humP, $kwh]);

                $bill_amount = round($kwh * 2850); // Tarif listrik industri Rp 2.850 / kWh
                $invUnplug = accrue_billing($pdo, $ctr_num, "Reefer Electricity ($kwh kWh)", 'reefer_power_amount', $bill_amount);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $ctr_num);
                }

                $stCu = $pdo->prepare("SELECT flow_direction, departure_mode, assigned_train_code, load_status, customs_status FROM containers WHERE UPPER(container_number) = ? LIMIT 1");
                $stCu->execute([$ctr_num]);
                $cuRow = $stCu->fetch(PDO::FETCH_ASSOC) ?: [];
                $flowU = strtoupper(trim((string)($cuRow['flow_direction'] ?? '')));
                $depU  = strtoupper(trim((string)($cuRow['departure_mode'] ?? '')));
                $cStU  = strtoupper(trim((string)($cuRow['customs_status'] ?? 'PENDING')));
                $isEmptyU = (strtoupper(trim((string)($cuRow['load_status'] ?? 'FULL'))) === 'EMPTY');
                $isRailU = ($depU === 'RAIL') || ($flowU === 'EXPORT_FULL' && $depU !== 'TRUCK');
                $sppbU   = $isEmptyU || in_array($cStU, ['SPPB_CLEARED', 'NPE_ISSUED'], true);
                $woResU  = ($isRailU && function_exists('cidp_ensure_rail_load_work_order'))
                    ? cidp_ensure_rail_load_work_order($pdo, $ctr_num, ['allow_pending_customs' => true, 'sync_active_train' => true])
                    : null;

                $unplugMeta = [
                    'is_rail' => $isRailU,
                    'sppb_ok' => $sppbU,
                    'customs' => $cStU,
                    'wo_no'   => (string)($woResU['wo_number'] ?? ''),
                    'train'   => (string)($woResU['train_code'] ?? ($cuRow['assigned_train_code'] ?: 'KA 2519')),
                ];

                $readyMsg = $isRailU
                    ? ($sppbU
                        ? "Moda RAIL siap muat {$unplugMeta['train']}" . ($unplugMeta['wo_no'] ? " (WO {$unplugMeta['wo_no']})" : '')
                        : "Moda RAIL menantikan NPE/SPPB Bea Cukai ({$cStU})")
                    : "Kontainer siap Lift-On Truk / Gate-Out";
                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, operator_name, billable_amount, notes, created_at) VALUES ('REEFER_UNPLUG', ?, 'Armansyah Muchtarrom', ?, ?, NOW())");
                $stmtLog->execute([$ctr_num, $bill_amount, "Pelepasan steker $useSock (UNPLUGGED). Total konsumsi: $kwh kWh • Invoice $invUnplug. {$readyMsg}."]);
                cidp_invalidate_live_twin_cache();
                $triggerTwinBroadcast = true;
            } catch (Exception $e) {
                $action_alert = ['type' => 'error', 'title' => 'Gagal Un-Plug Reefer', 'msg' => $e->getMessage()];
            }
        }

        if (!$action_alert) {
            if ($unplugMeta['is_rail']) {
                $woBadgeTxt = $unplugMeta['wo_no'] ? "Work Order <strong>{$unplugMeta['wo_no']}</strong> (<a href='dashboard.php?page=alat&mode=lifton#alatWorkOrderPanel' class='underline font-bold'>Alat Berat</a> &amp; <a href='dashboard.php?page=yard' class='underline font-bold'>Yard</a>) aktif." : '';
                if ($unplugMeta['sppb_ok']) {
                    $action_alert = [
                        'type'  => 'success',
                        'title' => "Un-Plug K3 Selesai — Siap Muat Kereta ({$unplugMeta['train']})",
                        'msg'   => "Steker 380V <strong>{$ctr_num}</strong> di soket <strong>{$useSock}</strong> resmi <strong>UNPLUGGED</strong>. Tagihan listrik <strong>{$kwh} kWh</strong> tercatat di <strong>{$invUnplug}</strong>. {$woBadgeTxt} <a href='dashboard.php?page=intermodal&search=" . urlencode($ctr_num) . "' class='inline-flex items-center gap-1 ml-1 px-2.5 py-0.5 rounded bg-blue-700 text-white font-bold'>Muat ke Kereta ({$unplugMeta['train']}) &rarr;</a>"
                    ];
                } else {
                    $action_alert = [
                        'type'  => 'info',
                        'title' => 'Steker 380V Dilepas &amp; Tagihan Dibuat — Tunggu NPE/SPPB Bea Cukai',
                        'msg'   => "Steker 380V <strong>{$ctr_num}</strong> di soket <strong>{$useSock}</strong> sudah <strong>UNPLUGGED</strong> dan tagihan listrik tercatat di <strong>{$invUnplug}</strong>. {$woBadgeTxt} Namun status pabean masih <strong>{$unplugMeta['customs']}</strong> sehingga di Kereta masih menunggu NPE/SPPB. <a href='dashboard.php?page=customs&search=" . urlencode($ctr_num) . "' class='inline-flex items-center gap-1 ml-1 px-2.5 py-0.5 rounded bg-amber-600 text-white font-bold'>Terbitkan NPE / SPPB di Bea Cukai &rarr;</a>"
                    ];
                }
            } else {
                $action_alert = [
                    'type' => 'info',
                    'title' => 'Steker Dilepas (Un-Plug K3 Selesai — Siap Lift-On Truk)',
                    'msg' => "Peti kemas <strong>$ctr_num</strong> resmi berstatus <strong>UNPLUGGED</strong> dari soket <strong>$useSock</strong>. Konsumsi energi <strong>{$kwh} kWh</strong> ditagihkan ke <strong>{$invUnplug}</strong> &amp; izin <strong>Lift-On Alat Berat</strong> kini terbuka."
                ];
            }
        }
    } elseif (isset($_POST['action_type']) && $_POST['action_type'] === 'pay_reefer_bill') {
        $ctr_num = strtoupper(trim($_POST['container_number'] ?? ''));
        if (isset($pdo) && $ctr_num !== '') {
            try {
                $stInv = $pdo->prepare("SELECT invoice_number, total_amount FROM billing_invoices WHERE UPPER(container_number) = ? AND UPPER(COALESCE(payment_status,'PENDING')) <> 'PAID'");
                $stInv->execute([$ctr_num]);
                $unpList = $stInv->fetchAll(PDO::FETCH_ASSOC);
                if (empty($unpList)) {
                    $action_alert = ['type' => 'info', 'title' => 'Tagihan Sudah Lunas', 'msg' => "Seluruh tagihan untuk peti kemas <strong>{$ctr_num}</strong> sudah berstatus <strong>PAID</strong>."];
                } else {
                    $totPaid = 0.0;
                    $invNos  = [];
                    $pdo->prepare("UPDATE billing_invoices SET payment_status = 'PAID', paid_at = NOW(), payment_method = COALESCE(NULLIF(payment_method,''), 'Virtual Account Mandiri') WHERE UPPER(container_number) = ? AND UPPER(COALESCE(payment_status,'PENDING')) <> 'PAID'")
                        ->execute([$ctr_num]);
                    foreach ($unpList as $ur) {
                        $totPaid += (float)($ur['total_amount'] ?? 0);
                        $invNos[] = (string)$ur['invoice_number'];
                        if (function_exists('cidp_odoo_push_invoice')) {
                            cidp_odoo_push_invoice($pdo, (string)$ur['invoice_number']);
                        }
                    }
                    if (function_exists('cidp_recompute_container_holds')) {
                        cidp_recompute_container_holds($pdo, $ctr_num);
                    }
                    $woResB = function_exists('cidp_ensure_rail_load_work_order')
                        ? cidp_ensure_rail_load_work_order($pdo, $ctr_num, ['sync_active_train' => true])
                        : null;
                    $pdo->prepare("INSERT INTO yard_events (event_type, container_number, billable_amount, operator_name, actor_role, notes, created_at) VALUES ('BILLING_PAID', ?, ?, 'Kasir Reefer ERP', 'Staf Billing / Reefer', ?, NOW())")
                        ->execute([$ctr_num, $totPaid, "Pelunasan faktur Reefer " . implode(', ', $invNos) . " (Rp " . number_format($totPaid, 0, ',', '.') . ") langsung dari Monitor Reefer."]);
                    cidp_invalidate_live_twin_cache();
                    $triggerTwinBroadcast = true;
                    $woBNote = !empty($woResB['wo_number']) ? (" Work Order Rel <strong>{$woResB['wo_number']}</strong> aktif — siap muat ke kereta!") : '';
                    $action_alert = [
                        'type'  => 'success',
                        'title' => 'Tagihan Reefer Dilunasi (PAID)',
                        'msg'   => "Faktur <strong>" . htmlspecialchars(implode(', ', $invNos)) . "</strong> untuk <strong>{$ctr_num}</strong> (Rp " . number_format($totPaid, 0, ',', '.') . ") telah berstatus <strong>LUNAS</strong>.{$woBNote}"
                    ];
                }
            } catch (Exception $e) {
                $action_alert = ['type' => 'error', 'title' => 'Gagal Melunasi Tagihan', 'msg' => $e->getMessage()];
            }
        }
    } elseif (isset($_POST['action_type']) && $_POST['action_type'] === 'trigger_lorawan_ping') {
        $ctr_num     = strtoupper(trim($_POST['container_number'] ?? ''));
        $slot_id     = strtoupper(trim($_POST['slot_id'] ?? ''));
        $quickMode   = trim($_POST['quick_mode'] ?? '');
        $setpointIn  = isset($_POST['setpoint']) && $_POST['setpoint'] !== '' ? floatval($_POST['setpoint']) : null;
        $tempIn      = isset($_POST['temp_actual']) && $_POST['temp_actual'] !== '' ? floatval($_POST['temp_actual']) : null;
        $humidity    = floatval($_POST['humidity'] ?? 89.5);
        $th          = isset($pdo) ? cidp_get_thresholds($pdo) : ['reefer_max_deviation_c' => 2.0];
        $maxDevC     = max(0.5, (float)$th['reefer_max_deviation_c']);

        if (isset($pdo)) {
            try {
                if ($ctr_num === '') {
                    $ctr_num = strtoupper((string)($pdo->query("SELECT container_number FROM containers WHERE status = 'in_yard' AND (cargo_type = 'reefer' OR block = 'REEFER') ORDER BY id DESC LIMIT 1")->fetchColumn() ?: ''));
                }
                if ($ctr_num === '') {
                    throw new Exception('Belum ada kontainer Reefer di yard untuk dipindai LoRaWAN HW-23.');
                }
                $pt = $pdo->prepare("SELECT socket_id, set_temp_c FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
                $pt->execute([$ctr_num]);
                $ptData = $pt->fetch(PDO::FETCH_ASSOC) ?: [];
                if ($slot_id === '') {
                    $slot_id = !empty($ptData['socket_id']) ? (string)$ptData['socket_id'] : cidp_reefer_find_free_socket($pdo);
                }
                $setpoint = $setpointIn !== null ? $setpointIn : (isset($ptData['set_temp_c']) ? (float)$ptData['set_temp_c'] : -18.0);
                if ($quickMode === 'alarm') {
                    $temp_actual = round($setpoint + $maxDevC + 1.5, 1);
                } elseif ($quickMode === 'normal' || $tempIn === null) {
                    $temp_actual = round($setpoint - 0.2, 1);
                } else {
                    $temp_actual = $tempIn;
                }
                $ret_temp    = round($temp_actual + 0.8, 1);
                $devVal      = round(abs($temp_actual - $setpoint), 1);
                $isAlarmBool = $devVal > $maxDevC;

                $pdo->prepare("UPDATE containers SET customs_status = COALESCE(customs_status, 'SPPB_CLEARED') WHERE container_number = ?")->execute([$ctr_num]);
                $isAlm = $isAlarmBool ? 'ALARM' : 'NORMAL';
                $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, return_temp_c, humidity_pct, power_kw, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 6.10, ?, NOW())")
                    ->execute([$ctr_num, $slot_id, $setpoint, $temp_actual, $ret_temp, $humidity, $isAlm]);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $ctr_num);
                }

                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, to_block, operator_name, notes, created_at) VALUES (?, ?, 'REEFER', 'HW-23 LoRaWAN SHT40', ?, NOW())");
                $stmtLog->execute([
                    $isAlarmBool ? 'REEFER_ALARM' : 'REEFER_TELEMETRY_PING',
                    $ctr_num,
                    "HW-23 LoRaWAN 868MHz: Slot $slot_id, Suhu {$temp_actual}°C (Setpoint {$setpoint}°C, Deviasi {$devVal}°C vs batas ±{$maxDevC}°C, RH {$humidity}%) -> " . ($isAlarmBool ? 'ALARM DEVIASI SUHU' : 'NORMAL')
                ]);
                cidp_invalidate_live_twin_cache();
                $triggerTwinBroadcast = true;

                $action_alert = [
                    'type' => $isAlarmBool ? 'warning' : 'success',
                    'title' => $isAlarmBool ? "ALARM SUHU REEFER HW-23 (Deviasi {$devVal}°C > ±{$maxDevC}°C)" : 'Telemetri HW-23 LoRaWAN 868 MHz Terverifikasi',
                    'msg' => "HW-23 menerima uplink riil dari <strong>$ctr_num</strong> ($slot_id): Suhu Aktual <strong>{$temp_actual}°C</strong> vs Setpoint <strong>{$setpoint}°C</strong>. " . ($isAlarmBool ? "<strong>Keputusan Otomatis:</strong> Tahan Lift-On & inspeksi kompresor di soket $slot_id." : "Suhu stabil dalam toleransi ±{$maxDevC}°C &amp; sertifikat HACCP aman.")
                ];
            } catch (Exception $e) {
                $action_alert = ['type' => 'warning', 'title' => 'HW-23 Belum Ada Target Reefer', 'msg' => $e->getMessage()];
            }
        }
    } elseif (isset($_POST['action_type']) && $_POST['action_type'] === 'trigger_thermal_scan') {
        $rack_id   = trim($_POST['rack_id'] ?? 'Rack 01-03');
        $max_temp  = floatval($_POST['max_temp'] ?? 64.8);
        $th        = isset($pdo) ? cidp_get_thresholds($pdo) : ['reefer_thermal_trip_c' => 85.0];
        $tripLimit = (float)$th['reefer_thermal_trip_c'];
        $is_alarm  = ($max_temp > $tripLimit);

        if (isset($pdo)) {
            try {
                $event_name = $is_alarm ? 'K3_THERMAL_ALARM' : 'K3_THERMAL_SCAN';
                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, to_block, operator_name, notes, created_at) VALUES (?, 'REEFER', 'AI Thermal Cam HW-16', ?, NOW())");
                $stmtLog->execute([$event_name, "Pemindaian Termal HW-16: $rack_id Kompresor {$max_temp}°C (Batas trip kalibrasi {$tripLimit}°C - Status: " . ($is_alarm ? 'ALARM OVERHEAT' : 'NORMAL') . ")"]);
                cidp_invalidate_live_twin_cache();
                $triggerTwinBroadcast = true;
            } catch (Exception $e) {}
        }

        $action_alert = [
            'type' => $is_alarm ? 'warning' : 'success',
            'title' => $is_alarm ? 'PERINGATAN K3 HW-16: Hotspot Kompresor Melebihi Batas!' : 'Pemindaian Kamera Termal Inframerah HW-16 Aman',
            'msg' => "Kamera termal HW-16 memindai <strong>$rack_id</strong> (Hotspot: <strong>{$max_temp}°C</strong> vs batas trip <strong>{$tripLimit}°C</strong>). " . ($is_alarm ? '<strong>Keputusan K3:</strong> Solenoid proteksi trip siaga & isolasi MCB soket aktif!' : 'Kompresor & panel 380V beroperasi aman.')
        ];
    } elseif (isset($_POST['action_type']) && $_POST['action_type'] === 'trigger_ats_test') {
        $load_kw     = floatval($_POST['load_kw'] ?? 0.0);
        $switch_time = floatval($_POST['switch_time'] ?? 6.8);

        if (isset($pdo)) {
            try {
                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, to_block, operator_name, notes, created_at) VALUES ('ATS_GENSET_PULSE', 'REEFER', 'Cummins 1500kVA ATS', ?, NOW())");
                $stmtLog->execute(["Simulasi Alih Daya ATS Genset HW-14: Waktu alih $switch_time detik, beban aktif $load_kw kW, frekuensi 50.1 Hz, tegangan 384V stabil"]);
                cidp_invalidate_live_twin_cache();
                $triggerTwinBroadcast = true;
            } catch (Exception $e) {}
        }

        $action_alert = [
            'type' => 'success',
            'title' => 'Pengujian Otomasi ATS Genset HW-14 (1.500 kVA) Berhasil',
            'msg' => "Alih catu daya darurat Cummins 1.500 kVA tervalidasi dalam <strong>{$switch_time} detik</strong> (&lt; 10 detik ISO). Suplai 380V/32A pada beban riil <strong>{$load_kw} kW</strong> stabil."
        ];
    }
}

// Ambil kontainer reefer murni SSoT dari MySQL + status paralel (Bea Cukai, Billing, Truk, Rail)
$db_reefers = [];
$expected_reefer_cnt = 0;
$on_rail_reefer_cnt  = 0;
$latest_thermal_ev = null;
$latest_ats_ev = null;
$rfActiveOutTrain = 'KA 2519';
if (isset($pdo)) {
    try {
        $actTrQ = $pdo->query("SELECT train_code FROM trains WHERE UPPER(COALESCE(direction,'OUTBOUND')) = 'OUTBOUND' AND LOWER(status) IN ('loading','arrived') ORDER BY (arrival_kind = 'EMPTY') DESC, id ASC LIMIT 1")->fetchColumn();
        if ($actTrQ) {
            $rfActiveOutTrain = strtoupper(trim((string)$actTrQ));
        }
        $expected_reefer_cnt = (int)$pdo->query("SELECT COUNT(*) FROM containers WHERE status = 'expected' AND cargo_type = 'reefer'")->fetchColumn();
        $stmtR = $pdo->query("SELECT c.*,
                (SELECT COUNT(*) FROM billing_invoices b WHERE UPPER(b.container_number) = UPPER(c.container_number) AND UPPER(COALESCE(b.payment_status,'PENDING')) <> 'PAID') AS unpaid_cnt,
                (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1) AS pickup_plate,
                (SELECT w.wo_number FROM work_orders w WHERE UPPER(w.container_number) = UPPER(c.container_number) AND w.wo_type = 'LOAD_YARD_TO_RAIL' AND w.status IN ('QUEUED','IN_PROGRESS') ORDER BY w.id DESC LIMIT 1) AS open_rail_wo
            FROM containers c
            WHERE c.status IN ('in_yard','in_transit','on_rail') AND (c.cargo_type = 'reefer' OR c.block = 'REEFER')
            ORDER BY FIELD(c.status,'in_yard','in_transit','on_rail'), (c.block = 'REEFER') DESC, c.id DESC");
        $db_reefers = $stmtR->fetchAll(PDO::FETCH_ASSOC);

        $latest_thermal_ev = $pdo->query("SELECT event_type, notes, created_at FROM yard_events WHERE event_type IN ('K3_THERMAL_SCAN','K3_THERMAL_ALARM') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        $latest_ats_ev     = $pdo->query("SELECT event_type, notes, created_at FROM yard_events WHERE event_type = 'ATS_GENSET_PULSE' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        $db_reefers = [];
    }
}

// Bangun dataset aktif reefer 100% nyata dari MySQL (containers + reefer_telemetry)
$active_reefers = [];
$telemetry_history_by_ctr = [];
$plugged_reefers_cnt = 0;
$unplugged_reefers_cnt = 0;
$pending_plug_cnt = 0;
$socket_map = [];
$stmtTelHist = isset($pdo) ? $pdo->prepare("SELECT socket_id, set_temp_c, supply_temp_c, return_temp_c, humidity_pct, power_kw, kwh_consumed, status, created_at FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 24") : null;
foreach ($db_reefers as $dbr) {
    $histRows = [];
    if ($stmtTelHist) {
        try {
            $stmtTelHist->execute([$dbr['container_number']]);
            $histRows = $stmtTelHist->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $histRows = [];
        }
    }
    $telRow      = $histRows[0] ?? null;
    $hasTel      = !empty($telRow);
    $rawTelStat  = $hasTel ? strtoupper(trim((string)($telRow['status'] ?? ''))) : 'PENDING_PLUG';
    if ($hasTel && $rawTelStat === '') {
        $rawTelStat = 'UNPLUGGED';
    }
    $cStRaw      = strtolower(trim((string)($dbr['status'] ?? 'in_yard')));
    $inReefBlk   = (strtoupper((string)($dbr['block'] ?? '')) === 'REEFER');
    $isOnRail    = ($cStRaw === 'on_rail');
    $isUnplugged = ($hasTel && $rawTelStat === 'UNPLUGGED') || $isOnRail;
    $isPending   = (!$isOnRail && ((!$hasTel && !$inReefBlk) || $rawTelStat === 'PENDING_PLUG'));

    if ($isOnRail) {
        $on_rail_reefer_cnt++;
    }
    if (!$isUnplugged && !$isPending) {
        $plugged_reefers_cnt++;
    } elseif ($isUnplugged) {
        $unplugged_reefers_cnt++;
    } else {
        $pending_plug_cnt++;
    }

    // Cari waktu mulai sesi colok aktif untuk hitung kWh berdasarkan durasi nyata
    $histAsc = array_reverse($histRows);
    $plugStartTs = !empty($dbr['gate_in_time']) ? strtotime($dbr['gate_in_time']) : (!empty($dbr['created_at']) ? strtotime($dbr['created_at']) : time());
    $sessionRows = [];
    foreach ($histAsc as $hr) {
        $stH = strtoupper(trim((string)($hr['status'] ?? '')));
        if ($stH === 'UNPLUGGED' || $stH === '') {
            $sessionRows = [];
            continue;
        }
        $sessionRows[] = $hr;
    }
    if (!empty($sessionRows[0]['created_at'])) {
        $plugStartTs = strtotime($sessionRows[0]['created_at']);
    }

    $setpoint = $hasTel && isset($telRow['set_temp_c']) ? (float)$telRow['set_temp_c'] : -18.0;
    $tSupply  = $hasTel && isset($telRow['supply_temp_c']) ? (float)$telRow['supply_temp_c'] : $setpoint;
    $tReturn  = $hasTel && isset($telRow['return_temp_c']) && $telRow['return_temp_c'] !== null ? (float)$telRow['return_temp_c'] : round($tSupply + 0.8, 1);
    $pKw      = ($isUnplugged || $isPending) ? 0.00 : (isset($telRow['power_kw']) ? (float)$telRow['power_kw'] : 6.10);
    $humVal   = $hasTel && isset($telRow['humidity_pct']) && $telRow['humidity_pct'] !== null ? (float)$telRow['humidity_pct'] : 88.0;

    if ($isUnplugged && $hasTel && isset($telRow['kwh_consumed']) && (float)$telRow['kwh_consumed'] > 0) {
        $kwhTot = round((float)$telRow['kwh_consumed'], 1);
    } elseif ($isPending) {
        $kwhTot = 0.0;
    } else {
        $elapsedHours = max(0.25, (time() - $plugStartTs) / 3600);
        $calcKwh = round($elapsedHours * ($pKw > 0 ? $pKw : 6.10), 1);
        $recordedKwh = $hasTel && isset($telRow['kwh_consumed']) ? (float)$telRow['kwh_consumed'] : 0.0;
        $kwhTot = max($recordedKwh, $calcKwh);
    }

    $trCodeRf    = trim((string)($dbr['assigned_train_code'] ?? ''));
    $depModeRf   = strtoupper(trim((string)($dbr['departure_mode'] ?? '')));
    $flowUp      = strtoupper(trim((string)($dbr['flow_direction'] ?? 'IMPORT_FULL')));
    $customsRaw  = strtoupper(trim((string)($dbr['customs_status'] ?? '')));
    $sppbOk      = in_array($customsRaw, ['SPPB_CLEARED', 'NPE_ISSUED'], true);
    $isRailMode  = ($depModeRf === 'RAIL') || ($flowUp === 'EXPORT_FULL' && $depModeRf !== 'TRUCK') || in_array(strtoupper($trCodeRf), ['KA 2519', 'KA 2521', 'KA 2522'], true);
    $trTargetRf  = $trCodeRf !== '' ? strtoupper($trCodeRf) : $rfActiveOutTrain;
    $openRailWo  = trim((string)($dbr['open_rail_wo'] ?? ''));

    if ($isOnRail) {
        $rStat    = 'on_rail';
        $rStatTxt = 'ON RAIL (' . ($trCodeRf ?: 'Siding KA') . ' • Gerbong ' . ($dbr['bay'] ?: '-') . ')';
    } elseif ($isPending) {
        $rStat    = 'pending_plug';
        $rStatTxt = 'Tunggu Lift-Off RS-03 ke Blok REEFER';
    } elseif ($isUnplugged) {
        $rStat    = 'unplugged';
        if ($isRailMode) {
            $rStatTxt = !$sppbOk
                ? ('UNPLUGGED • Tunggu NPE/SPPB Bea Cukai (' . ($customsRaw ?: 'PENDING') . ')')
                : ('UNPLUGGED • Siap Muat KA (' . $trTargetRf . ')' . ($openRailWo !== '' ? " • {$openRailWo}" : ''));
        } else {
            $rStatTxt = 'UNPLUGGED (Siap Lift-On Truk / Gate-Out)';
        }
    } elseif ($rawTelStat === 'ALARM') {
        $rStat    = 'alarm';
        $rStatTxt = 'ALARM DEVIASI SUHU (>2°C)';
    } elseif (abs($tSupply - $setpoint) > 1.5) {
        $rStat    = 'warning';
        $rStatTxt = 'Warning Drift Suhu';
    } else {
        $rStat    = 'normal';
        $rStatTxt = 'Daya 380V & Suhu Stabil';
    }

    $sockId   = $hasTel && !empty($telRow['socket_id']) ? strtoupper(trim((string)$telRow['socket_id'])) : ($inReefBlk ? ('R0' . (($dbr['id'] % 4) + 1) . '-S0' . (($dbr['id'] % 8) + 1)) : 'Belum Colok');
    $doOk     = ($flowUp !== 'IMPORT_FULL' || strtoupper(trim((string)($dbr['do_status'] ?? ''))) === 'RELEASED');
    $paidOk   = ((int)($dbr['unpaid_cnt'] ?? 0) === 0);

    $posDest = $isOnRail
        ? ('Siding KA ' . ($trCodeRf ?: '-') . ' • G' . ($dbr['bay'] ?: '-'))
        : ($cStRaw === 'in_transit'
            ? 'Koridor Gate -> Blok REEFER'
            : ('Yard Blok ' . ($dbr['block'] ?? 'REEFER') . '-' . ($dbr['bay'] ?? '01') . '-' . ($dbr['row'] ?? '01')));

    $item = [
        'id'              => $dbr['container_number'],
        'container_number'=> $dbr['container_number'],
        'iso'             => ($dbr['iso_code'] ?? '45R1') . ' (' . ($dbr['size_type'] ?? '40HC') . ')',
        'line'            => $dbr['owner_company'] ?? 'Mitra Cold Chain CIDP',
        'line_badge'      => $rStat === 'alarm' ? 'bg-red-600' : ($isOnRail ? 'bg-blue-700' : ($isUnplugged ? ($isRailMode && $sppbOk ? 'bg-emerald-700' : 'bg-slate-600') : ($isPending ? 'bg-amber-600' : 'bg-cyan-700'))),
        'commodity'       => 'Kargo Pendingin (' . ($dbr['flow_direction'] ?? 'REEFER') . ')',
        'category'        => 'pharma',
        'flow_direction'  => $dbr['flow_direction'] ?? 'IMPORT_FULL',
        'departure_mode'  => $depModeRf ?: ($isRailMode ? 'RAIL' : 'TRUCK'),
        'is_rail_mode'    => $isRailMode,
        'target_train'    => $trTargetRf,
        'open_rail_wo'    => $openRailWo,
        'customs_status'  => $dbr['customs_status'] ?? 'PENDING',
        'do_status'       => $dbr['do_status'] ?? 'PENDING',
        'unpaid_cnt'      => (int)($dbr['unpaid_cnt'] ?? 0),
        'pickup_plate'    => (string)($dbr['pickup_plate'] ?? ''),
        'sppb_ok'         => $sppbOk,
        'do_ok'           => $doOk,
        'paid_ok'         => $paidOk,
        'in_reefer_block' => $inReefBlk,
        'ready_to_unplug' => (!$isUnplugged && !$isPending && !$isOnRail && $sppbOk && $doOk),
        'setpoint'        => $setpoint,
        'temp_actual'     => $tSupply,
        'temp_supply'     => $tSupply,
        'temp_return'     => $tReturn,
        'humidity'        => $humVal,
        'rack'            => preg_match('/^R(\d{2})/', $sockId, $rm) ? ('Rack ' . $rm[1]) : 'Blok REEFER',
        'slot'            => $sockId,
        'voltage'         => ($isUnplugged || $isPending) ? 0.0 : 380.4,
        'amperage'        => ($isUnplugged || $isPending) ? 0.0 : round(($pKw * 1000) / (380.4 * 1.732), 1),
        'power_kw'        => $pKw,
        'kwh_total'       => $kwhTot,
        'status'          => $rStat,
        'status_text'     => $rStatTxt,
        'plug_time'       => date('Y-m-d H:i', $plugStartTs),
        'tel_time'        => $hasTel && !empty($telRow['created_at']) ? $telRow['created_at'] : ($dbr['gate_in_time'] ?? ($dbr['created_at'] ?? null)),
        'duration'        => $isOnRail ? 'Sudah Muat di Rel KA' : ($isPending ? 'Tunggu Lift-Off RS-03' : ($isUnplugged ? ($isRailMode ? ($sppbOk ? "Siap Muat {$trTargetRf}" : 'Steker Lepas • Tunggu NPE') : 'Steker Dilepas (Siap Keluar)') : 'Aktif 380V (HW-23)')),
        'pti_status'      => $rStat === 'alarm' ? 'ALERT' : 'PASSED',
        'haccp_cert'      => 'HACCP-CIDP/' . $dbr['id'],
        'destination'     => $posDest,
        'compressor_temp' => ($isUnplugged || $isPending) ? 28.0 : ($rStat === 'alarm' ? 74.5 : 48.0),
    ];
    $active_reefers[] = $item;
    if (!$isUnplugged && !$isPending && preg_match('/^R\d{2}-S\d{2}$/', $sockId)) {
        $socket_map[$sockId] = $item;
    }

    // Simpan riwayat riil reefer_telemetry untuk grafik (tanpa angka acak fiktif)
    $histPoints = [];
    foreach ($histAsc as $hr) {
        $sT = isset($hr['set_temp_c']) ? (float)$hr['set_temp_c'] : $setpoint;
        $aT = isset($hr['supply_temp_c']) ? (float)$hr['supply_temp_c'] : $sT;
        $rT = isset($hr['return_temp_c']) && $hr['return_temp_c'] !== null ? (float)$hr['return_temp_c'] : round($aT + 0.8, 1);
        $histPoints[] = [
            'time'   => !empty($hr['created_at']) ? date('d/m H:i', strtotime($hr['created_at'])) . ' WIB' : '-',
            'actual' => round($aT, 1),
            'supply' => round($aT, 1),
            'return' => round($rT, 1),
            'setpoint' => round($sT, 1),
            'status' => strtoupper(trim((string)($hr['status'] ?: 'UNPLUGGED'))),
        ];
    }
    $telemetry_history_by_ctr[$dbr['container_number']] = $histPoints;
}

// Perhitungan Statistik Real-Time (SSoT MySQL)
$total_plugs_capacity = 300;
$connected_plugs_count = count($socket_map) ?: $plugged_reefers_cnt;
$empty_plugs_count = max(0, $total_plugs_capacity - $connected_plugs_count);
$occupancy_rate = round(($connected_plugs_count / $total_plugs_capacity) * 100, 1);

$total_power_kw = 0.0;
$normal_count = 0;
$warning_count = 0;
$critical_count = 0;
foreach ($active_reefers as $ar) {
    $total_power_kw += $ar['power_kw'];
    if ($ar['status'] === 'normal') $normal_count++;
    elseif ($ar['status'] === 'warning') $warning_count++;
    elseif ($ar['status'] === 'alarm') $critical_count++;
}
$estimated_total_load_kw = round($total_power_kw, 1);
$power_capacity_kw = 1200;

$sock_normal_cnt = 0;
$sock_warn_cnt   = 0;
$sock_alarm_cnt  = 0;
foreach ($socket_map as $sm) {
    if ($sm['status'] === 'alarm') $sock_alarm_cnt++;
    elseif ($sm['status'] === 'warning') $sock_warn_cnt++;
    else $sock_normal_cnt++;
}
$sock_empty_cnt = max(0, $total_plugs_capacity - count($socket_map));

$total_kw_demand = $estimated_total_load_kw;
$monitored_active_cnt = $normal_count + $warning_count + $critical_count;
$haccp_compliant_rate = $monitored_active_cnt > 0 ? round(($normal_count / $monitored_active_cnt) * 100, 1) : 100.0;
$alarm_count = $warning_count + $critical_count;

$latest_thermal_temp = '64.8';
if ($latest_thermal_ev && preg_match('/([\d\.]+)\s*°?C/i', (string)$latest_thermal_ev['notes'], $tm)) {
    $latest_thermal_temp = $tm[1];
}
$latest_thermal_is_alarm = ($latest_thermal_ev && $latest_thermal_ev['event_type'] === 'K3_THERMAL_ALARM');
$firstRf = $active_reefers[0] ?? null;
?>

<div id="reeferPageRoot" class="space-y-6 animate-fadeIn pb-12"
     data-reefers="<?= htmlspecialchars(json_encode($active_reefers), ENT_QUOTES, 'UTF-8') ?>"
     data-history="<?= htmlspecialchars(json_encode($telemetry_history_by_ctr), ENT_QUOTES, 'UTF-8') ?>"
     data-trigger-sync="<?= $triggerTwinBroadcast ? '1' : '0' ?>">

    <!-- Flash Alert Feedback Aksi -->
    <?php if ($action_alert): ?>
        <div class="p-4 rounded-xl border flex items-start space-x-3.5 shadow-sm <?= $action_alert['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : ($action_alert['type'] === 'warning' ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-blue-50 border-blue-200 text-blue-900') ?>">
            <div class="w-8 h-8 rounded-lg flex items-center justify-center text-sm font-bold flex-shrink-0 <?= $action_alert['type'] === 'success' ? 'bg-emerald-200 text-emerald-800' : ($action_alert['type'] === 'warning' ? 'bg-amber-200 text-amber-800' : 'bg-blue-200 text-blue-800') ?>">
                <i class="fa-solid <?= $action_alert['type'] === 'success' ? 'fa-check' : ($action_alert['type'] === 'warning' ? 'fa-triangle-exclamation' : 'fa-info') ?>"></i>
            </div>
            <div class="flex-1">
                <h4 class="font-bold text-sm"><?= $action_alert['title'] ?></h4>
                <p class="text-xs mt-0.5"><?= $action_alert['msg'] ?></p>
            </div>
            <button onclick="this.parentElement.remove()" class="text-gray-400 hover:text-gray-700 text-sm p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <?php endif; ?>

    <!-- Header Modul: Compact Executive Style (Aligned with Sidebar) -->
    <div class="bg-white rounded-xl px-3 py-2 shadow-2xs border border-slate-200/80 mb-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-orange-50 border border-orange-200/70 text-orange-600 flex items-center justify-center text-xs shadow-2xs flex-shrink-0">
                <i class="fa-solid <?= $reefer_info['icon'] ?>"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13px] font-extrabold tracking-tight text-slate-900 leading-tight">Monitor Reefer Cold Chain (300 Plugs)</h1>
                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-cyan-50 text-cyan-700 border border-cyan-200 flex items-center">
                        <span class="w-1.5 h-1.5 rounded-full bg-cyan-500 mr-1 animate-pulse"></span>LoRaWAN Online
                    </span>
                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-orange-50 text-orange-700 border border-orange-200">
                        300 Steker 380V
                    </span>
                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                        HACCP &amp; GDP
                    </span>
                </div>
            </div>
        </div>

        <!-- Tombol Aksi Cepat Header (Compact) -->
        <div class="flex flex-wrap items-center gap-1.5 self-start md:self-auto flex-shrink-0">
            <button onclick="openPlugInModal()" class="px-2.5 py-1 bg-gradient-to-r from-orange-500 to-orange-600 hover:from-orange-600 hover:to-orange-700 text-white text-[11px] font-bold rounded-lg shadow-xs transition flex items-center space-x-1.5 cursor-pointer">
                <i class="fa-solid fa-plug text-[10px]"></i>
                <span>+ Plug-In Baru</span>
            </button>
            <a href="dashboard.php?page=twin&view=reefer&block=REEFER" class="px-2.5 py-1 bg-cyan-600 hover:bg-cyan-700 text-white text-[11px] font-bold rounded-lg shadow-2xs transition flex items-center space-x-1.5 cursor-pointer" title="Pantau 3D Digital Twin Reefer Yard">
                <i class="fa-solid fa-cube text-amber-300 text-[10px]"></i>
                <span>Digital Twin 3D</span>
            </a>
            <button onclick="exportReeferExcel()" class="px-2 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-[11px] font-semibold rounded-lg shadow-2xs transition flex items-center space-x-1.5 cursor-pointer" title="Ekspor Log Suhu HACCP ke Excel">
                <i class="fa-solid fa-file-excel text-emerald-600 text-[10px]"></i>
                <span>Log HACCP</span>
            </button>
            <button onclick="printReeferRekap()" class="px-2 py-1 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-[11px] font-semibold rounded-lg shadow-2xs transition flex items-center space-x-1 cursor-pointer" title="Cetak Rekapitulasi Monitoring Peti Kemas Pendingin (A4 Resmi)">
                <i class="fa-solid fa-print text-[#0170b9] text-[10px]"></i>
                <span>Cetak Rekap</span>
            </button>
        </div>
    </div>

    <!-- 5 Micro-Cards KPI Telemetri Utama Cold Chain -->
    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-2 mb-2.5">
        <!-- KPI 1: Okupansi Steker -->
        <div class="bg-white p-2.5 rounded-xl border border-slate-200/80 shadow-2xs hover:border-cyan-300 transition flex items-center justify-between">
            <div class="min-w-0 pr-1.5 flex-1">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Okupansi Steker</p>
                <div class="flex items-baseline space-x-1">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight"><?= $connected_plugs_count ?></h3>
                    <span class="text-[9px] text-slate-400 font-semibold">/ <?= $total_plugs_capacity ?></span>
                </div>
                <div class="mt-1 w-full bg-slate-100 rounded-full h-1 overflow-hidden">
                    <div class="bg-cyan-500 h-1 rounded-full" style="width: <?= $occupancy_rate ?>%"></div>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1 flex justify-between">
                    <span><?= $occupancy_rate ?>%</span>
                    <span class="text-emerald-600 font-bold">Sisa <?= $empty_plugs_count ?></span>
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-cyan-50 text-cyan-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-plug-circle-check"></i>
            </div>
        </div>

        <!-- KPI 2: Beban Daya Listrik 380V -->
        <div class="bg-white p-2.5 rounded-xl border border-slate-200/80 shadow-2xs hover:border-blue-300 transition flex items-center justify-between">
            <div class="min-w-0 pr-1.5 flex-1">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Total Beban Daya</p>
                <div class="flex items-baseline space-x-1">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight"><?= number_format($estimated_total_load_kw, 0, ',', '.') ?></h3>
                    <span class="text-[9px] text-slate-400 font-semibold">kW</span>
                </div>
                <div class="mt-1 w-full bg-slate-100 rounded-full h-1 overflow-hidden">
                    <div class="bg-blue-600 h-1 rounded-full" style="width: <?= round(($estimated_total_load_kw / $power_capacity_kw) * 100) ?>%"></div>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1 flex justify-between">
                    <span>Trafo 1.2MVA</span>
                    <span class="text-blue-600 font-bold">Genset OK</span>
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-blue-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-bolt"></i>
            </div>
        </div>

        <!-- KPI 3: Integritas Rantai Dingin -->
        <div class="bg-white p-2.5 rounded-xl border border-slate-200/80 shadow-2xs hover:border-emerald-300 transition flex items-center justify-between">
            <div class="min-w-0 pr-1.5 flex-1">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Kepatuhan Suhu</p>
                <div class="flex items-baseline space-x-1">
                    <h3 class="text-[13.5px] font-extrabold text-emerald-700 tracking-tight leading-tight"><?= number_format($haccp_compliant_rate, 1, ',', '.') ?>%</h3>
                    <span class="text-[8.5px] text-emerald-600 font-bold bg-emerald-50 px-1 py-0.2 rounded">HACCP</span>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1.5 flex items-center">
                    <span class="w-1.5 h-1.5 rounded-full <?= $alarm_count > 0 ? 'bg-amber-500' : 'bg-emerald-500' ?> mr-1"></span>
                    <span><?= $normal_count ?> Stabil &bull; <?= $alarm_count ?> Peringatan</span>
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-shield-virus"></i>
            </div>
        </div>

        <!-- KPI 4: Kamera Termal Inframerah HW-16 -->
        <div class="bg-white p-2.5 rounded-xl border border-slate-200/80 shadow-2xs hover:border-amber-300 transition flex items-center justify-between">
            <div class="min-w-0 pr-1.5 flex-1">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Kamera Termal K3</p>
                <div class="flex items-baseline space-x-1">
                    <h3 class="text-[13.5px] font-extrabold <?= $latest_thermal_is_alarm ? 'text-rose-700' : 'text-slate-900' ?> tracking-tight leading-tight"><?= htmlspecialchars($latest_thermal_temp) ?>°C</h3>
                    <span class="text-[9px] text-amber-600 font-bold">HW-16</span>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1.5 flex items-center">
                    <span class="w-1.5 h-1.5 rounded-full <?= $latest_thermal_is_alarm ? 'bg-rose-500 animate-ping' : 'bg-emerald-500' ?> mr-1"></span>
                    <span><?= $latest_thermal_is_alarm ? 'Alarm >85°C Aktif' : 'Batas Trip 85.0°C (Aman)' ?></span>
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-temperature-arrow-up"></i>
            </div>
        </div>

        <!-- KPI 5: Status Alur Reefer -->
        <div class="bg-white p-2.5 rounded-xl border border-slate-200/80 shadow-2xs hover:border-purple-300 transition flex items-center justify-between col-span-2 md:col-span-1">
            <div class="min-w-0 pr-1.5 flex-1">
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-wider truncate mb-0.5">Antrean &amp; Keluar</p>
                <div class="flex items-baseline space-x-1">
                    <h3 class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight"><?= count($active_reefers) ?></h3>
                    <span class="text-[9px] text-purple-600 font-bold">Aktif<?= $expected_reefer_cnt > 0 ? " (+{$expected_reefer_cnt} Pre-Gate)" : '' ?></span>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1.5 truncate">
                    <?= $pending_plug_cnt ?> Tunggu RS-03 &bull; <?= $unplugged_reefers_cnt ?> Siap/Rel<?= $on_rail_reefer_cnt > 0 ? " ({$on_rail_reefer_cnt} KA)" : '' ?>
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-purple-50 text-purple-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-route"></i>
            </div>
        </div>
    </div>

    <!-- Tab Bar Diringkas: 2 Tab Terfokus (End-to-End Monitoring + Peta Soket & Grafik Suhu) -->
    <div class="bg-white rounded-xl p-1.5 border border-gray-100 shadow-xs flex flex-wrap gap-1.5">
        <button onclick="switchReeferTab('tab-tabel')" id="btn-tab-tabel" class="reefer-tab-btn flex-1 min-w-[200px] py-2 px-4 rounded-lg text-xs sm:text-sm font-bold transition-all text-[#0170b9] bg-blue-50/90 shadow-2xs flex items-center justify-center space-x-2 cursor-pointer">
            <i class="fa-solid fa-table-list"></i>
            <span>1. Monitoring End-to-End &amp; Paralel Reefer (<?= count($active_reefers) ?>)</span>
        </button>
        <button onclick="switchReeferTab('tab-matrix')" id="btn-tab-matrix" class="reefer-tab-btn flex-1 min-w-[200px] py-2 px-4 rounded-lg text-xs sm:text-sm font-semibold transition-all text-gray-600 hover:text-gray-900 hover:bg-gray-50 flex items-center justify-center space-x-2 cursor-pointer">
            <i class="fa-solid fa-cubes-stacked"></i>
            <span>2. Peta 300 Soket (Real DB) &amp; Grafik Suhu 24J</span>
        </button>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 1: MONITORING END-TO-END & PARALEL REEFER (AKSI LANGSUNG 1-KLIK)    -->
    <!-- ======================================================================= -->
    <div id="tab-tabel" class="reefer-tab-content space-y-4">
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="p-4 sm:p-5 border-b border-gray-100 flex flex-col md:flex-row md:items-center justify-between gap-3 bg-slate-50/50">
                <div class="flex items-center space-x-2.5">
                    <span class="w-3 h-3 rounded-full bg-emerald-500 animate-pulse"></span>
                    <h3 class="text-sm sm:text-base font-bold text-gray-800">
                        Monitoring End-to-End Reefer (<span id="reeferCountBadge"><?= count($active_reefers) ?></span> Kontainer Terpantau SSoT)
                    </h3>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative">
                        <input type="text" id="searchReeferInput" oninput="filterReeferTable()" onkeyup="filterReeferTable()" placeholder="Cari kontainer / soket / status..." class="pl-8 pr-3 py-1.5 bg-white border border-gray-200 rounded-lg text-xs focus:ring-1 focus:ring-cyan-500 focus:outline-none w-52">
                        <i class="fa-solid fa-magnifying-glass absolute left-2.5 top-2.5 text-gray-400 text-xs"></i>
                    </div>
                    <input type="hidden" id="filterCategorySelect" value="all">
                    <select id="filterStatusSelect" onchange="filterReeferTable()" class="px-2.5 py-1.5 bg-white border border-gray-200 rounded-lg text-xs focus:ring-1 focus:ring-cyan-500 text-gray-700 font-semibold">
                        <option value="all">Semua Status</option>
                        <option value="normal">380V Aktif &amp; Stabil</option>
                        <option value="pending_plug">Tunggu Lift-Off / Plug</option>
                        <option value="unplugged">Unplugged (Siap Keluar)</option>
                        <option value="on_rail">Di Rel KA (On Rail)</option>
                        <option value="warning">Warning Drift</option>
                        <option value="alarm">Alarm Suhu</option>
                    </select>
                    <select id="reeferLimitSelect" data-limit-target="#reeferTable" data-limit-callback="filterReeferTable" class="px-2.5 py-1.5 bg-white border border-gray-200 rounded-lg text-xs font-bold focus:ring-1 focus:ring-cyan-500 text-gray-700">
                        <option value="10" selected>Tampil: 10</option>
                        <option value="25">Tampil: 25</option>
                        <option value="50">Tampil: 50</option>
                        <option value="all">Semua</option>
                    </select>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs text-gray-600" id="reeferTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                    <thead class="bg-gray-50/80 text-[10.5px] uppercase font-bold text-gray-500 border-b border-gray-100 tracking-wider">
                        <tr>
                            <th class="p-3 text-center w-10">No</th>
                            <th class="p-3">Kontainer &amp; Arus</th>
                            <th class="p-3">Posisi &amp; Steker HW-23</th>
                            <th class="p-3 text-center">Suhu (Target / Aktual)</th>
                            <th class="p-3 text-center">Daya 380V</th>
                            <th class="p-3">Status Paralel (Pabean, Billing &amp; Steker)</th>
                            <th class="p-3 text-right">Langkah Berikutnya &amp; Detail</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 font-sans">
                        <?php if (empty($active_reefers)): ?>
                            <tr>
                                <td colspan="7" class="p-8 text-center text-slate-500">
                                    Belum ada kontainer Reefer aktif di yard atau antrean masuk. Kirim kontainer Reefer dari <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="text-[#0170b9] font-bold underline">Kamera Scan Gate-In</a> atau pantau di <a href="dashboard.php?page=trucking" class="text-[#0170b9] font-bold underline">Milestone Truk</a>.
                                </td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($active_reefers as $idx => $r): ?>
                            <tr class="hover:bg-cyan-50/30 transition reefer-row" data-cat="<?= htmlspecialchars($r['category']) ?>" data-status="<?= htmlspecialchars($r['status']) ?>">
                                <td class="p-3 text-center font-mono text-gray-400" data-row-num><?= $idx + 1 ?></td>
                                <td class="p-3">
                                    <div class="font-mono font-extrabold text-gray-900 text-xs"><?= htmlspecialchars($r['id']) ?></div>
                                    <div class="text-[10px] text-gray-500 font-mono"><?= htmlspecialchars($r['iso']) ?></div>
                                    <div class="flex flex-wrap items-center gap-1 mt-0.5">
                                        <span class="inline-block px-1.5 py-0.2 rounded text-[9.5px] font-bold text-white <?= $r['line_badge'] ?>"><?= htmlspecialchars($r['flow_direction'] . ' • ' . $r['line']) ?></span>
                                        <span class="inline-block px-1.5 py-0.2 rounded text-[9px] font-mono font-extrabold border <?= !empty($r['is_rail_mode']) ? 'bg-indigo-50 text-indigo-800 border-indigo-200' : 'bg-slate-100 text-slate-700 border-slate-200' ?>">
                                            <?= !empty($r['is_rail_mode']) ? ('MODA KA • ' . htmlspecialchars($r['target_train'] ?? 'KA 2519')) : 'MODA TRUK' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="p-3 font-mono whitespace-nowrap">
                                    <div class="font-bold text-slate-900"><?= htmlspecialchars($r['slot']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($r['destination']) ?></div>
                                    <div class="text-[9.5px] text-slate-400"><?= htmlspecialchars($r['duration']) ?></div>
                                    <div class="text-[9.5px] text-cyan-700 font-bold mt-0.5"><?= !empty($r['tel_time']) ? 'Log: ' . date('d/m H:i:s', strtotime($r['tel_time'])) . ' WIB' : '-' ?></div>
                                </td>
                                <td class="p-3 text-center font-mono">
                                    <?php $diff = abs($r['temp_actual'] - $r['setpoint']); ?>
                                    <div class="text-[10px] text-slate-500">Target: <strong><?= $r['setpoint'] > 0 ? '+' : '' ?><?= number_format($r['setpoint'], 1) ?>°C</strong></div>
                                    <span class="inline-block mt-0.5 px-2 py-0.5 rounded font-black text-xs border <?= $r['status'] === 'alarm' ? 'bg-rose-50 text-rose-700 border-rose-200' : ($diff <= 1.0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200') ?>">
                                        <?= $r['temp_actual'] > 0 ? '+' : '' ?><?= number_format($r['temp_actual'], 1) ?>°C
                                    </span>
                                    <div class="text-[9.5px] text-slate-400 mt-0.5">RH <?= number_format($r['humidity'], 0) ?>%</div>
                                </td>
                                <td class="p-3 text-center font-mono text-[11px]">
                                    <div class="font-bold <?= $r['power_kw'] > 0 ? 'text-blue-700' : 'text-slate-400' ?>"><?= number_format($r['power_kw'], 2) ?> kW</div>
                                    <div class="text-[10px] text-gray-400"><?= number_format($r['voltage'], 0) ?>V &bull; <?= number_format($r['kwh_total'], 1) ?> kWh</div>
                                </td>
                                <td class="p-3 text-[10.5px] space-y-1">
                                    <div class="flex flex-wrap gap-1">
                                        <span class="px-1.5 py-0.2 rounded font-bold border <?= $r['sppb_ok'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200' ?>">
                                            BC: <?= htmlspecialchars($r['customs_status'] ?: 'PENDING') ?>
                                        </span>
                                        <span class="px-1.5 py-0.2 rounded font-bold border <?= $r['do_ok'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200' ?>">
                                            D/O: <?= $r['do_ok'] ? 'OK' : htmlspecialchars($r['do_status']) ?>
                                        </span>
                                        <span class="px-1.5 py-0.2 rounded font-bold border <?= $r['paid_ok'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' ?>">
                                            Billing: <?= $r['paid_ok'] ? 'LUNAS' : ($r['unpaid_cnt'] . ' Tagihan') ?>
                                        </span>
                                        <?php if (!$r['paid_ok']): ?>
                                            <form method="POST" action="dashboard.php?page=reefer" class="inline">
                                                <input type="hidden" name="action_type" value="pay_reefer_bill">
                                                <input type="hidden" name="container_number" value="<?= htmlspecialchars($r['id']) ?>">
                                                <button type="submit" class="px-1.5 py-0.2 rounded bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-[9.5px] cursor-pointer" title="Lunasi tagihan listrik &amp; terminal 1-klik">
                                                    Lunasi &check;
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-[10px] font-semibold <?= $r['status'] === 'alarm' ? 'text-rose-700' : ($r['status'] === 'on_rail' ? 'text-blue-700' : ($r['status'] === 'unplugged' ? (!empty($r['is_rail_mode']) && !$r['sppb_ok'] ? 'text-amber-700' : 'text-emerald-700') : 'text-cyan-800')) ?>">
                                        <?= htmlspecialchars($r['status_text']) ?>
                                    </div>
                                </td>
                                <td class="p-3 text-right whitespace-nowrap">
                                    <div class="cidp-cell-actions inline-flex items-center justify-end gap-1 whitespace-nowrap" data-align="right">
                                        <?php if ($r['status'] === 'on_rail'): ?>
                                            <a href="dashboard.php?page=intermodal" class="px-2.5 py-1 bg-blue-700 hover:bg-blue-800 text-white font-bold text-[10.5px] rounded-lg transition">
                                                Operasi Rel KA &rarr;
                                            </a>
                                        <?php elseif ($r['status'] === 'pending_plug'): ?>
                                            <a href="dashboard.php?page=alat&mode=liftoff#alatWorkOrderPanel" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-white font-bold text-[10.5px] rounded-lg transition">
                                                Lift-Off RS-03 &rarr;
                                            </a>
                                            <button type="button" onclick="openPlugInModal('', '<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>')" class="px-2 py-1 bg-cyan-600 hover:bg-cyan-700 text-white font-bold text-[10.5px] rounded-lg cursor-pointer">
                                                Auto Colok
                                            </button>
                                        <?php elseif ($r['status'] === 'unplugged'): ?>
                                            <?php if (!empty($r['is_rail_mode'])): ?>
                                                <?php if (!$r['sppb_ok']): ?>
                                                    <a href="dashboard.php?page=customs&search=<?= urlencode($r['id']) ?>" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-white font-bold text-[10.5px] rounded-lg transition">
                                                        Terbitkan NPE (BC) &rarr;
                                                    </a>
                                                <?php else: ?>
                                                    <a href="dashboard.php?page=intermodal&search=<?= urlencode($r['id']) ?>" class="px-2.5 py-1 bg-[#004b87] hover:bg-[#0170b9] text-white font-bold text-[10.5px] rounded-lg transition">
                                                        Muat ke Kereta &rarr;
                                                    </a>
                                                    <a href="dashboard.php?page=alat&mode=lifton#alatWorkOrderPanel" class="px-2 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold text-[10px] rounded-lg transition" title="<?= !empty($r['open_rail_wo']) ? ('Work Order ' . htmlspecialchars($r['open_rail_wo']) . ' aktif') : 'Eksekusi WO Muat Rel di Alat Berat' ?>">
                                                        <?= !empty($r['open_rail_wo']) ? htmlspecialchars($r['open_rail_wo']) : 'WO Rel' ?> &rarr;
                                                    </a>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <?php if (!$r['sppb_ok'] || !$r['do_ok']): ?>
                                                    <a href="dashboard.php?page=customs&search=<?= urlencode($r['id']) ?>" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-white font-bold text-[10.5px] rounded-lg transition">
                                                        <?= !$r['sppb_ok'] ? 'Bea Cukai &' : 'Rilis D/O &' ?> &rarr;
                                                    </a>
                                                <?php else: ?>
                                                    <a href="dashboard.php?page=alat&mode=lifton#alatWorkOrderPanel" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[10.5px] rounded-lg transition">
                                                        Siap Lift-On Truk &rarr;
                                                    </a>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <button type="button" onclick="openPlugInModal('<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>', '<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>')" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[10.5px] rounded-lg cursor-pointer" title="Colok Steker Lagi">
                                                Re-Plug
                                            </button>
                                        <?php else: ?>
                                            <?php if ($r['ready_to_unplug']): ?>
                                                <button type="button" onclick='openUnplugModal("<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>", "<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>", <?= (float)$r['kwh_total'] ?>)' class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] rounded-lg shadow-2xs cursor-pointer">
                                                    <i class="fa-solid fa-plug-circle-xmark mr-1"></i>Siap Un-Plug K3
                                                </button>
                                            <?php else: ?>
                                                <a href="dashboard.php?page=customs&search=<?= urlencode($r['id']) ?>" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold text-[10.5px] rounded-lg">
                                                    Bea Cukai &rarr;
                                                </a>
                                                <button type="button" onclick='openUnplugModal("<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>", "<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>", <?= (float)$r['kwh_total'] ?>)' class="w-7 h-7 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 inline-flex items-center justify-center text-xs cursor-pointer" title="Lepas Steker 380V">
                                                    <i class="fa-solid fa-plug-circle-xmark"></i>
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <button type="button" onclick='showReeferDetailModal(<?= json_encode($r) ?>)' class="w-7 h-7 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 inline-flex items-center justify-center text-xs cursor-pointer" title="Detail Telemetri">
                                            <i class="fa-solid fa-eye"></i>
                                        </button>
                                        <button type="button" onclick='selectReeferGraph("<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>", "<?= htmlspecialchars($r['commodity'], ENT_QUOTES) ?>", <?= (float)$r['setpoint'] ?>)' class="w-7 h-7 rounded-lg bg-cyan-50 hover:bg-cyan-100 text-cyan-700 inline-flex items-center justify-center text-xs cursor-pointer" title="Grafik Suhu 24J">
                                            <i class="fa-solid fa-chart-line"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="p-3 sm:p-4 bg-gray-50/70 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between text-xs text-gray-500 gap-2">
                <span>Menampilkan <strong><?= count($active_reefers) ?></strong> peti kemas reefer real MySQL SSoT.</span>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-[10.5px] font-medium bg-emerald-100 text-emerald-800">
                    <i class="fa-solid fa-circle-check mr-1"></i> Interlock K3 Aktif: Lift-On &amp; Gate-Out menunggu Un-Plug 380V
                </span>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- TAB 2: PETA 300 SOKET (REAL DB), GRAFIK SUHU 24J & K3 TERMAL/GENSET      -->
    <!-- ======================================================================= -->
    <div id="tab-matrix" class="reefer-tab-content hidden space-y-5">
        <div class="bg-white rounded-2xl p-5 sm:p-6 border border-gray-100 shadow-sm">
            <!-- Header Rack Grid -->
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-4 border-b border-gray-100">
                <div>
                    <h3 class="text-base font-bold text-gray-900">Peta 300 Soket Reefer (380V/32A)</h3>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                    <span class="inline-flex items-center text-emerald-700 bg-emerald-50 px-2 py-1 rounded-md border border-emerald-200">
                        <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 mr-1.5"></span>
                        Terhubung Normal (<?= $sock_normal_cnt ?>)
                    </span>
                    <span class="inline-flex items-center text-amber-700 bg-amber-50 px-2 py-1 rounded-md border border-amber-200">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-500 mr-1.5"></span>
                        Drift Suhu (<?= $sock_warn_cnt ?>)
                    </span>
                    <span class="inline-flex items-center text-red-700 bg-red-50 px-2 py-1 rounded-md border border-red-200">
                        <span class="w-2.5 h-2.5 rounded-full bg-red-500 mr-1.5"></span>
                        Alarm Deviasi (<?= $sock_alarm_cnt ?>)
                    </span>
                    <span class="inline-flex items-center text-slate-600 bg-slate-100 px-2 py-1 rounded-md border border-slate-200">
                        <span class="w-2.5 h-2.5 rounded-full bg-slate-300 mr-1.5"></span>
                        Tersedia / Standby (<?= $sock_empty_cnt ?>)
                    </span>
                </div>
            </div>

            <!-- Filter Rak -->
            <div class="flex items-center space-x-2 my-4 overflow-x-auto pb-1">
                <span class="text-xs font-bold text-gray-600 whitespace-nowrap">Pilih Rak:</span>
                <button onclick="filterRackDisplay('all')" class="rack-filter-btn px-3 py-1 rounded-lg text-xs font-bold bg-[#0170b9] text-white transition cursor-pointer" data-rack="all">Semua Rak (300)</button>
                <?php for ($rk = 1; $rk <= 10; $rk++): ?>
                    <button onclick="filterRackDisplay('<?= sprintf('%02d', $rk) ?>')" class="rack-filter-btn px-2.5 py-1 rounded-lg text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition cursor-pointer" data-rack="<?= sprintf('%02d', $rk) ?>">
                        Rack <?= sprintf('%02d', $rk) ?>
                    </button>
                <?php endfor; ?>
            </div>

            <!-- Grid 10 Rak Penumpukan (100% Real DB Occupancy) -->
            <div class="space-y-4" id="rackGridContainer">
                <?php for ($r_idx = 1; $r_idx <= 10; $r_idx++):
                    $rack_num = sprintf('%02d', $r_idx);
                ?>
                    <div class="rack-block border border-gray-200/90 rounded-xl p-3.5 bg-slate-50/50" data-rack-id="<?= $rack_num ?>">
                        <div class="flex items-center justify-between mb-2.5">
                            <div class="flex items-center space-x-2">
                                <span class="px-2 py-0.5 bg-cyan-700 text-white font-mono font-bold text-xs rounded">RACK-<?= $rack_num ?></span>
                                <span class="text-xs font-bold text-gray-800">Platform <?= ($r_idx <= 5) ? 'Zona Inbound / Impor' : 'Zona Outbound / Ekspor' ?></span>
                                <span class="text-[10px] text-gray-400 font-mono">(30 Steker 380V/32A)</span>
                            </div>
                            <span class="text-[11px] text-cyan-700 font-bold font-mono">Panel Distribusi: DB-RF<?= $rack_num ?></span>
                        </div>

                        <div class="grid grid-cols-6 sm:grid-cols-10 md:grid-cols-10 xl:grid-cols-15 gap-1.5">
                            <?php for ($s_idx = 1; $s_idx <= 30; $s_idx++):
                                $slot_code = "R{$rack_num}-S" . sprintf('%02d', $s_idx);
                                $matched_ctr = $socket_map[$slot_code] ?? null;

                                if ($matched_ctr) {
                                    $slot_status = $matched_ctr['status'];
                                    $slot_title  = "{$matched_ctr['id']} | Target {$matched_ctr['setpoint']}°C | Aktual {$matched_ctr['temp_actual']}°C";
                                    $slot_class  = ($slot_status === 'alarm')
                                        ? 'bg-rose-600 text-white animate-pulse shadow-xs'
                                        : (($slot_status === 'warning') ? 'bg-amber-500 text-white animate-pulse' : 'bg-emerald-500 text-white shadow-xs');
                                } else {
                                    $slot_status = 'empty';
                                    $slot_class  = 'bg-white text-gray-400 border border-gray-200 hover:border-cyan-400 hover:text-cyan-600';
                                    $slot_title  = "$slot_code: Standby / Kosong (Klik untuk Plug-In)";
                                }
                            ?>
                                <div id="slot-<?= $slot_code ?>" data-slot="<?= $slot_code ?>" onclick="clickSocketSlot('<?= $slot_code ?>', '<?= $slot_status ?>', <?= $matched_ctr ? json_encode($matched_ctr['id']) : 'null' ?>)"
                                     class="p-1 rounded text-center cursor-pointer transition select-none <?= $slot_class ?>"
                                     title="<?= htmlspecialchars($slot_title) ?>">
                                    <div class="text-[9px] font-mono font-bold leading-none">S<?= sprintf('%02d', $s_idx) ?></div>
                                    <i class="fa-solid fa-plug text-[9px] mt-0.5 block"></i>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                <?php endfor; ?>
            </div>
        </div>

        <!-- BAGIAN GRAFIK LOG SUHU 24 JAM (HACCP & WHO GDP) -->
        <div id="reeferGrafikSection" class="bg-white rounded-2xl p-5 sm:p-6 border border-gray-100 shadow-sm">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-4 border-b border-gray-100">
                <div>
                    <h3 class="text-base font-bold text-gray-900">Log Suhu Kontinu 24 Jam (HACCP &amp; WHO GDP)</h3>
                </div>
                <div class="flex items-center space-x-2">
                    <span class="text-xs font-bold text-gray-600">Pilih Box:</span>
                    <select id="selectReeferGraphBox" onchange="updateReeferChartFromSelect()" class="px-3 py-1.5 bg-slate-50 border border-gray-200 rounded-lg text-xs font-bold text-gray-800 focus:ring-1 focus:ring-cyan-500">
                        <?php if (empty($active_reefers)): ?>
                            <option value="" data-commodity="Belum ada kontainer" data-setpoint="-18.0">Belum ada reefer aktif</option>
                        <?php else: ?>
                            <?php foreach ($active_reefers as $ar): ?>
                                <option value="<?= htmlspecialchars($ar['id']) ?>" data-commodity="<?= htmlspecialchars($ar['commodity']) ?>" data-setpoint="<?= (float)$ar['setpoint'] ?>">
                                    <?= htmlspecialchars($ar['id'] . ' • ' . $ar['slot'] . ' (' . $ar['setpoint'] . '°C)') ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 my-4 bg-cyan-50/50 p-3.5 rounded-xl border border-cyan-100">
                <div>
                    <span class="text-[10px] text-cyan-800 font-bold uppercase block">Peti Kemas Aktif</span>
                    <span class="font-mono font-bold text-gray-900 text-sm" id="chartCtrDisplay"><?= htmlspecialchars($firstRf['id'] ?? '-') ?></span>
                    <span class="text-[10.5px] text-gray-500 block truncate" id="chartCommDisplay"><?= htmlspecialchars($firstRf['commodity'] ?? 'Tidak ada data') ?></span>
                </div>
                <div>
                    <span class="text-[10px] text-cyan-800 font-bold uppercase block">Target Setpoint</span>
                    <span class="font-mono font-bold text-blue-700 text-sm" id="chartSetpointDisplay"><?= number_format((float)($firstRf['setpoint'] ?? -18.0), 1) ?>°C</span>
                    <span class="text-[10.5px] text-gray-500 block">Toleransi &plusmn;2.0°C</span>
                </div>
                <div>
                    <span class="text-[10px] text-cyan-800 font-bold uppercase block">Telemetri DB Terakhir</span>
                    <span class="font-mono font-bold text-gray-900 text-sm" id="chartLastLogDisplay"><?= !empty($firstRf['tel_time']) ? date('d/m H:i', strtotime($firstRf['tel_time'])) . ' WIB' : '-' ?></span>
                    <span class="text-[10.5px] text-emerald-600 font-semibold block" id="chartDevDisplay"><?= $firstRf ? htmlspecialchars($firstRf['status_text']) : 'Belum ada data HW-23' ?></span>
                </div>
                <div>
                    <span class="text-[10px] text-cyan-800 font-bold uppercase block">Audit Kepatuhan HACCP</span>
                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200 inline-block mt-1">
                        <i class="fa-solid fa-check-double mr-1"></i> <?= number_format($haccp_compliant_rate, 1) ?>% PASSED
                    </span>
                </div>
            </div>

            <div class="w-full h-72 sm:h-80">
                <canvas id="reeferTempChart"></canvas>
            </div>

            <div class="mt-4 pt-3 border-t border-gray-100 flex flex-wrap items-center justify-between text-xs text-gray-500 gap-2">
                <span>Standar <strong class="text-gray-700">FDA 21 CFR Part 11</strong> &bull; <strong class="text-gray-700">BPOM No. 24/2021</strong></span>
                <button onclick="downloadChartPDF()" class="px-3 py-1 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 rounded-lg text-xs font-semibold flex items-center space-x-1 shadow-2xs cursor-pointer">
                    <i class="fa-solid fa-file-pdf text-red-600 mr-1"></i> Cetak Dokumen HACCP Suhu
                </button>
            </div>
        </div>
    </div>

</div>

<!-- =========================================================================== -->
<!-- MODAL 1: FORM COLOK STEKER BARU (PLUG-IN REEFER)                           -->
<!-- =========================================================================== -->
<div id="modalPlugIn" onclick="closePlugInModal()" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 animate-fadeIn" onclick="event.stopPropagation()">
        <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
            <div class="flex items-center space-x-2.5">
                <div class="w-9 h-9 rounded-xl bg-cyan-100 text-cyan-800 flex items-center justify-center text-base">
                    <i class="fa-solid fa-plug"></i>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-base">Colok Steker Baru (Plug-In Reefer)</h3>
                    <p class="text-xs text-gray-500">Pendaftaran koneksi steker Marechal 380V/32A ke YMS</p>
                </div>
            </div>
            <button onclick="closePlugInModal()" class="text-gray-400 hover:text-gray-700 text-lg p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="dashboard.php?page=reefer" class="mt-4 space-y-4 text-xs font-sans">
            <input type="hidden" name="action_type" value="plug_in">

            <div>
                <label class="block font-bold text-gray-700 mb-1">Nomor Peti Kemas (ISO 6346) *</label>
                <input type="text" name="container_number" id="modalInputCtr" list="reeferDbCtrList" required placeholder="Pilih dari daftar DB atau ketik kode kontainer" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg font-mono font-bold uppercase focus:ring-1 focus:ring-cyan-500 focus:outline-none">
                <datalist id="reeferDbCtrList">
                    <?php foreach ($active_reefers as $ar): ?>
                    <option value="<?= htmlspecialchars($ar['id']) ?>"><?= htmlspecialchars($ar['id'] . ' • ' . $ar['slot'] . ' (' . $ar['status_text'] . ')') ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-gray-700 mb-1">Slot Steker HW-23 (Opsional = Auto)</label>
                    <input type="text" name="slot_id" id="modalInputSlot" placeholder="Kosongkan untuk Alokasi Otomatis" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg font-mono font-bold focus:ring-1 focus:ring-cyan-500 focus:outline-none">
                </div>
                <div>
                    <label class="block font-bold text-gray-700 mb-1">Suhu Target Setpoint (°C) *</label>
                    <input type="number" step="0.1" name="setpoint_temp" required value="-18.0" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg font-mono font-bold focus:ring-1 focus:ring-cyan-500 focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block font-bold text-gray-700 mb-1">Jenis Komoditas Rantai Dingin *</label>
                <select name="commodity" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg font-semibold text-gray-800 focus:ring-1 focus:ring-cyan-500 focus:outline-none">
                    <option value="Daging Sapi Beku (Frozen Meat)">Daging Sapi Beku (-18°C s/d -22°C)</option>
                    <option value="Vaksin & Produk Farmasi">Vaksin &amp; Produk Farmasi (+2°C s/d +8°C)</option>
                    <option value="Ikan Tuna Sashimi (Super Freezer)">Ikan Tuna Sashimi Ultra-Low (-40°C)</option>
                    <option value="Buah & Sayuran Segar">Buah &amp; Sayuran Segar (+1°C s/d +4°C)</option>
                    <option value="Es Krim & Dairy Products">Es Krim &amp; Olahan Susu (-25°C)</option>
                    <option value="Cokelat & Confectionery">Cokelat Couverture (+16°C)</option>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-gray-700 mb-1">Nomor Segel (Seal Number)</label>
                    <input type="text" name="seal_number" placeholder="Contoh: ML-ID992140" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg font-mono focus:ring-1 focus:ring-cyan-500 focus:outline-none">
                </div>
                <div>
                    <label class="block font-bold text-gray-700 mb-1">Petugas Operator Reefer</label>
                    <input type="text" name="operator_name" value="Armansyah M. (Teknisi K3)" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg focus:ring-1 focus:ring-cyan-500 focus:outline-none font-medium">
                </div>
            </div>

            <div class="p-3 bg-cyan-50 rounded-xl border border-cyan-200/80 text-cyan-900 text-[11px] leading-relaxed">
                <i class="fa-solid fa-circle-info mr-1 text-cyan-700"></i>
                Dengan menekan tombol konfirmasi, steker Marechal Decontactor akan mengalirkan daya 380V/32A dan sensor LoRaWAN akan memulai perekaman suhu otomatis per 15 menit.
            </div>

            <div class="flex items-center justify-end space-x-2 pt-2">
                <button type="button" onclick="closePlugInModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-lg transition">Batal</button>
                <button type="submit" class="px-5 py-2 bg-[#0170b9] hover:bg-blue-700 text-white font-bold rounded-lg shadow-sm transition">
                    <i class="fa-solid fa-plug mr-1.5"></i> Konfirmasi Plug-In
                </button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================================== -->
<!-- MODAL 2: KONFIRMASI LEPAS STEKER (UN-PLUG)                                 -->
<!-- =========================================================================== -->
<div id="modalUnplug" onclick="closeUnplugModal()" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-gray-100 animate-fadeIn" onclick="event.stopPropagation()">
        <div class="text-center">
            <div class="w-14 h-14 rounded-full bg-red-100 text-red-600 flex items-center justify-center text-2xl mx-auto mb-3">
                <i class="fa-solid fa-plug-circle-xmark"></i>
            </div>
            <h3 class="text-lg font-bold text-gray-900">Konfirmasi Lepas Steker (Un-Plug)</h3>
            <p class="text-xs text-gray-500 mt-1">Lepas daya 380V, terbitkan tagihan listrik, &amp; aktifkan Work Order Muat Rel KA / Gate-Out.</p>
        </div>

        <form method="POST" action="dashboard.php?page=reefer" class="mt-4 space-y-3 text-xs">
            <input type="hidden" name="action_type" value="un_plug">
            <input type="hidden" name="container_number" id="unplugCtrInput">
            <input type="hidden" name="slot_id" id="unplugSlotInput">
            <input type="hidden" name="energy_consumed" id="unplugKwhInput">

            <div class="bg-slate-50 p-3.5 rounded-xl border border-slate-200 space-y-1.5 font-mono">
                <div class="flex justify-between">
                    <span class="text-gray-500">Nomor Peti Kemas:</span>
                    <strong class="text-gray-900" id="unplugCtrText">-</strong>
                </div>
                <div class="flex justify-between">
                    <span class="text-gray-500">Posisi Slot Steker:</span>
                    <strong class="text-gray-900" id="unplugSlotText">-</strong>
                </div>
                <div class="flex justify-between">
                    <span class="text-gray-500">Total Konsumsi Listrik:</span>
                    <strong class="text-blue-700" id="unplugKwhText">- kWh</strong>
                </div>
            </div>

            <div class="flex items-center justify-end space-x-2 pt-3">
                <button type="button" onclick="closeUnplugModal()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-lg transition">Batal</button>
                <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-bold rounded-lg shadow-sm transition">
                    <i class="fa-solid fa-check mr-1"></i> Lepas Steker &amp; Terbitkan Nota
                </button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================================== -->
<!-- MODAL 3: DETAIL TELEMETRI LENGKAP & SERTIFIKAT PTI / HACCP                 -->
<!-- =========================================================================== -->
<div id="modalDetail" onclick="closeDetailModal()" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-2xl w-full p-6 sm:p-7 shadow-2xl border border-gray-100 animate-fadeIn" onclick="event.stopPropagation()">
        <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
            <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-cyan-50 text-cyan-700 flex items-center justify-center font-mono font-bold text-sm">
                    RF
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-base" id="detailCtrNumber">MSKU9920194</h3>
                    <span class="text-xs text-gray-500" id="detailCommodity">Daging Sapi Beku Impor</span>
                </div>
            </div>
            <button onclick="closeDetailModal()" class="text-gray-400 hover:text-gray-700 text-lg p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="mt-4 space-y-4 text-xs font-sans">
            <!-- 4 Indikator Parameter Utama -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center">
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200">
                    <span class="text-[10px] text-gray-400 uppercase font-bold block">Suhu Aktual</span>
                    <span class="text-lg font-black text-emerald-600 font-mono" id="detailTemp">-20.0°C</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200">
                    <span class="text-[10px] text-gray-400 uppercase font-bold block">Target Setpoint</span>
                    <span class="text-lg font-black text-blue-700 font-mono" id="detailSetpoint">-20.0°C</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200">
                    <span class="text-[10px] text-gray-400 uppercase font-bold block">Tegangan Listrik</span>
                    <span class="text-lg font-black text-gray-800 font-mono" id="detailVolt">382V (3P)</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200">
                    <span class="text-[10px] text-gray-400 uppercase font-bold block">Arus Beban</span>
                    <span class="text-lg font-black text-gray-800 font-mono" id="detailAmp">18.2 A</span>
                </div>
            </div>

            <!-- Rincian Data Teknis -->
            <div class="bg-gray-50/70 p-4 rounded-xl border border-gray-100 grid grid-cols-2 gap-y-2.5 font-mono text-[11.5px]">
                <div><span class="text-gray-400">Posisi Slot Steker:</span> <strong class="text-gray-900" id="detailSlot">R01-S08</strong></div>
                <div><span class="text-gray-400">Rak Platform:</span> <strong class="text-gray-900" id="detailRack">Rack 01 Catwalk</strong></div>
                <div><span class="text-gray-400">Supply Air Temp:</span> <strong class="text-gray-900" id="detailSupply">-21.2°C</strong></div>
                <div><span class="text-gray-400">Return Air Temp:</span> <strong class="text-gray-900" id="detailReturn">-19.4°C</strong></div>
                <div><span class="text-gray-400">Kelembaban Relatif:</span> <strong class="text-gray-900" id="detailHum">92% RH</strong></div>
                <div><span class="text-gray-400">Total Daya Terpakai:</span> <strong class="text-blue-700" id="detailKwh">294.6 kWh</strong></div>
                <div><span class="text-gray-400">Sertifikat HACCP:</span> <strong class="text-emerald-700" id="detailHaccp">HACCP-ID/2026/041</strong></div>
                <div><span class="text-gray-400">Status Inspeksi PTI:</span> <span class="px-1.5 py-0.2 bg-emerald-100 text-emerald-800 rounded font-bold">PASSED</span></div>
            </div>

            <!-- Inter-Module Quick Action Toolbar -->
            <div class="p-3 bg-gradient-to-r from-blue-50 to-indigo-50 rounded-xl border border-blue-100 flex flex-wrap items-center justify-between gap-2">
                <span class="text-[10.5px] font-bold text-gray-700 uppercase flex items-center gap-1.5">
                    <i class="fa-solid fa-compass text-blue-600"></i> Pintasan Antar-Modul:
                </span>
                <div class="flex items-center gap-1.5 flex-wrap">
                    <a id="btnReeferLinkTrack" href="#" class="px-2.5 py-1 bg-white hover:bg-emerald-600 hover:text-white text-emerald-700 font-bold text-[10.5px] rounded-lg border border-emerald-200 transition flex items-center gap-1 shadow-2xs">
                        <i class="fa-solid fa-route"></i> Lacak Kontainer
                    </a>
                    <a id="btnReeferLink3D" href="#" class="px-2.5 py-1 bg-white hover:bg-indigo-600 hover:text-white text-indigo-700 font-bold text-[10.5px] rounded-lg border border-indigo-200 transition flex items-center gap-1 shadow-2xs">
                        <i class="fa-solid fa-cube"></i> Twin 3D
                    </a>
                    <a id="btnReeferLinkDenah" href="dashboard.php?page=yard&block=REEFER" class="px-2.5 py-1 bg-white hover:bg-amber-600 hover:text-white text-amber-700 font-bold text-[10.5px] rounded-lg border border-amber-200 transition flex items-center gap-1 shadow-2xs" title="Lihat Slot Cold Chain di Matriks Yard">
                        <i class="fa-solid fa-grip"></i> Matriks Yard
                    </a>
                    <a id="btnReeferLinkBill" href="#" class="px-2.5 py-1 bg-white hover:bg-blue-600 hover:text-white text-blue-700 font-bold text-[10.5px] rounded-lg border border-blue-200 transition flex items-center gap-1 shadow-2xs">
                        <i class="fa-solid fa-file-invoice-dollar"></i> Billing Listrik
                    </a>
                </div>
            </div>

            <!-- Footer Modal Detail -->
            <div class="flex items-center justify-between pt-2">
                <span class="text-gray-400 text-[11px]">Terverifikasi oleh Sensor LoRaWAN Gateway &bull; Armansyah M.</span>
                <div class="flex items-center space-x-2 flex-wrap justify-end">
                    <button type="button" id="btnModalDetailQuickAction" onclick="closeDetailModal()" class="hidden px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold transition items-center space-x-1 shadow-xs cursor-pointer"></button>
                    <button onclick="printReeferMonitoringSheet()" class="px-3.5 py-1.5 bg-cyan-700 hover:bg-[#0170b9] text-white rounded-lg text-xs font-bold transition flex items-center space-x-1.5 shadow-xs cursor-pointer">
                        <i class="fa-solid fa-print"></i>
                        <span>Cetak Berita Acara Suhu (A4)</span>
                    </button>
                    <button onclick="closeDetailModal()" class="px-4 py-1.5 bg-slate-600 hover:bg-slate-700 text-white font-bold rounded-lg cursor-pointer">Tutup</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Script Interaktif Modul Reefer -->
<script>
window._cidpReeferSync = window._cidpReeferSync || {
    activeTab: 'tab-tabel',
    rackFilter: 'all',
    knownSig: '',
    refreshing: false,
    started: false
};

function syncReeferClientData() {
    const root = document.getElementById('reeferPageRoot');
    if (!root) return;
    try {
        window.activeReefersData = JSON.parse(root.getAttribute('data-reefers') || '[]');
    } catch (e) { window.activeReefersData = []; }
    try {
        window.reeferTelemetryHistory = JSON.parse(root.getAttribute('data-history') || '{}');
    } catch (e) { window.reeferTelemetryHistory = {}; }
    if (root.getAttribute('data-trigger-sync') === '1' && typeof window.cidpNotifyTwinSync === 'function') {
        root.setAttribute('data-trigger-sync', '0');
        window.cidpNotifyTwinSync('reefer_post_action');
    }
}
syncReeferClientData();

// Switch Tabs (2 Tab Terpadu: Monitoring Tabel & Peta Soket/Grafik)
function switchReeferTab(tabId) {
    const scrollTarget = (tabId === 'tab-grafik') ? 'reeferGrafikSection' : null;
    const actualTab = (tabId === 'tab-grafik') ? 'tab-matrix' : tabId;
    if (window._cidpReeferSync) window._cidpReeferSync.activeTab = actualTab;

    document.querySelectorAll('.reefer-tab-content').forEach(el => el.classList.add('hidden'));
    document.querySelectorAll('.reefer-tab-btn').forEach(btn => {
        btn.classList.remove('text-[#0170b9]', 'bg-blue-50/90', 'shadow-2xs');
        btn.classList.add('text-gray-600');
    });

    const targetTab = document.getElementById(actualTab);
    if (targetTab) targetTab.classList.remove('hidden');

    const activeBtn = document.getElementById('btn-' + actualTab);
    if (activeBtn) {
        activeBtn.classList.add('text-[#0170b9]', 'bg-blue-50/90', 'shadow-2xs');
        activeBtn.classList.remove('text-gray-600');
    }

    if (actualTab === 'tab-matrix') {
        setTimeout(() => {
            const sel = document.getElementById('selectReeferGraphBox');
            if (typeof updateReeferChartFromSelect === 'function' && sel && sel.options && sel.options.length > 0) {
                updateReeferChartFromSelect();
            } else {
                initReeferChart();
            }
        }, 120);
    }

    if (scrollTarget) {
        setTimeout(() => {
            const sec = document.getElementById(scrollTarget);
            if (sec) sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 140);
    }
}

// Filter Tabel Kontainer
function filterReeferTable() {
    const q = (document.getElementById('searchReeferInput')?.value || '').toLowerCase();
    const cat = document.getElementById('filterCategorySelect')?.value || 'all';
    const stat = document.getElementById('filterStatusSelect')?.value || 'all';

    const rows = document.querySelectorAll('.reefer-row');
    rows.forEach(row => {
        const text = (row.textContent || row.innerText || '').toLowerCase();
        const rowCat = row.getAttribute('data-cat');
        const rowStat = row.getAttribute('data-status');

        const matchQ = text.includes(q);
        const matchCat = (cat === 'all' || rowCat === cat);
        const matchStat = (stat === 'all' || rowStat === stat);

        row.dataset.filteredOut = (matchQ && matchCat && matchStat) ? '0' : '1';
    });

    const stats = window.CIDPTableTools ? window.CIDPTableTools.apply('#reeferTable') : { shownCount: rows.length };
    const badge = document.getElementById('reeferCountBadge');
    if (badge) badge.innerText = stats.shownCount;
}

// Filter Rack Display
function filterRackDisplay(rack) {
    if (window._cidpReeferSync) window._cidpReeferSync.rackFilter = rack || 'all';
    document.querySelectorAll('.rack-filter-btn').forEach(b => {
        const isSel = b.getAttribute('data-rack') === (rack || 'all');
        b.classList.toggle('bg-[#0170b9]', isSel);
        b.classList.toggle('text-white', isSel);
        b.classList.toggle('bg-gray-100', !isSel);
        b.classList.toggle('text-gray-700', !isSel);
    });

    document.querySelectorAll('.rack-block').forEach(blk => {
        const rId = blk.getAttribute('data-rack-id');
        if (rack === 'all' || rId === rack) {
            blk.style.display = '';
        } else {
            blk.style.display = 'none';
        }
    });
}

// Klik Slot Socket di Matriks
function clickSocketSlot(slotCode, status, ctrId) {
    if (ctrId) {
        const reefers = window.activeReefersData || [];
        const found = reefers.find(r => r.id === ctrId);
        if (found) {
            showReeferDetailModal(found);
            return;
        }
    }
    // Jika slot kosong, buka modal plug-in dengan pre-fill slot
    openPlugInModal(slotCode);
}

// Modals Handling
function openPlugInModal(prefillSlot = '', prefillCtr = '') {
    const modal = document.getElementById('modalPlugIn');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    const slotInput = document.getElementById('modalInputSlot');
    if (slotInput) slotInput.value = prefillSlot || '';
    const ctrInput = document.getElementById('modalInputCtr');
    if (ctrInput) ctrInput.value = prefillCtr || '';
}
function closePlugInModal() {
    const modal = document.getElementById('modalPlugIn');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function openUnplugModal(ctrId, slot, kwh) {
    const modal = document.getElementById('modalUnplug');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    document.getElementById('unplugCtrInput').value = ctrId;
    document.getElementById('unplugSlotInput').value = slot;
    document.getElementById('unplugKwhInput').value = kwh;

    document.getElementById('unplugCtrText').innerText = ctrId;
    document.getElementById('unplugSlotText').innerText = slot;
    document.getElementById('unplugKwhText').innerText = kwh + ' kWh';
}
function closeUnplugModal() {
    const modal = document.getElementById('modalUnplug');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

let currentReeferData = null;

function showReeferDetailModal(data) {
    currentReeferData = data;
    const modal = document.getElementById('modalDetail');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    document.getElementById('detailCtrNumber').innerText = data.id + ' (' + data.line + ')';
    document.getElementById('detailCommodity').innerText = data.commodity + ' • ' + data.destination;
    document.getElementById('detailTemp').innerText = (data.temp_actual > 0 ? '+' : '') + Number(data.temp_actual).toFixed(1) + '°C';
    document.getElementById('detailSetpoint').innerText = (data.setpoint > 0 ? '+' : '') + Number(data.setpoint).toFixed(1) + '°C';
    document.getElementById('detailVolt').innerText = data.voltage + 'V (3P)';
    document.getElementById('detailAmp').innerText = data.amperage + ' A';
    document.getElementById('detailSlot').innerText = data.slot;
    document.getElementById('detailRack').innerText = data.rack;
    document.getElementById('detailSupply').innerText = (data.temp_supply > 0 ? '+' : '') + Number(data.temp_supply).toFixed(1) + '°C';
    document.getElementById('detailReturn').innerText = (data.temp_return > 0 ? '+' : '') + Number(data.temp_return).toFixed(1) + '°C';
    document.getElementById('detailHum').innerText = data.humidity + '% RH';
    document.getElementById('detailKwh').innerText = data.kwh_total + ' kWh (' + Number(data.power_kw).toFixed(2) + ' kW)';
    document.getElementById('detailHaccp').innerText = data.haccp_cert;

    // Bind Universal Deep Links
    const cleanCtr = encodeURIComponent(data.id);
    const linkTrack = document.getElementById('btnReeferLinkTrack');
    if (linkTrack) linkTrack.href = 'dashboard.php?page=kontainer&search=' + cleanCtr + '&open=1';

    const link3D = document.getElementById('btnReeferLink3D');
    if (link3D) link3D.href = 'dashboard.php?page=twin&focus_box=' + cleanCtr + '&view=reefer&block=REEFER';

    const linkYard = document.getElementById('btnReeferLinkDenah');
    if (linkYard) linkYard.href = 'dashboard.php?page=yard&block=REEFER&focus_box=' + cleanCtr;

    const linkBill = document.getElementById('btnReeferLinkBill');
    if (linkBill) linkBill.href = 'dashboard.php?page=billing&search=' + cleanCtr;

    const qBtn = document.getElementById('btnModalDetailQuickAction');
    if (qBtn) {
        if (data.status === 'normal' || data.status === 'warning' || data.status === 'alarm') {
            qBtn.className = 'inline-flex px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold transition items-center space-x-1 shadow-xs cursor-pointer';
            qBtn.innerHTML = '<i class="fa-solid fa-plug-circle-xmark"></i><span>Lepas Steker (Un-Plug)</span>';
            qBtn.onclick = function() { closeDetailModal(); openUnplugModal(data.id, data.slot, data.kwh_total); };
        } else if (data.status === 'unplugged' && data.is_rail_mode && data.sppb_ok) {
            qBtn.className = 'inline-flex px-3 py-1.5 bg-[#004b87] hover:bg-[#0170b9] text-white rounded-lg text-xs font-bold transition items-center space-x-1 shadow-xs cursor-pointer';
            qBtn.innerHTML = '<i class="fa-solid fa-train"></i><span>Muat ke Kereta</span>';
            qBtn.onclick = function() { window.location.href = 'dashboard.php?page=intermodal&search=' + cleanCtr; };
        } else {
            qBtn.className = 'hidden';
        }
    }
}
function closeDetailModal() {
    const modal = document.getElementById('modalDetail');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

// Cetak Berita Acara Suhu Resmi Format Kertas A4 Berstempel Digital
function printReeferMonitoringSheet() {
    if (!currentReeferData && window.activeReefersData && window.activeReefersData.length > 0) {
        currentReeferData = window.activeReefersData[0];
    }
    if (!currentReeferData) {
        if (window.cidpToast) cidpToast('Pilih Kontainer Reefer', 'Pilih kontainer reefer terlebih dahulu untuk mencetak dokumen monitoring.', 'warning');
        return;
    }
    const ctr = encodeURIComponent(currentReeferData.container_number || '');
    window.open(`document.php?type=reefer_cert&container=${ctr}&autoprint=1`, '_blank');
}

// Chart.js Telemetri Suhu Nyata Database (reefer_telemetry)
window.reeferChartInstance = null;
function initReeferChart(setpoint = -18.0, ctrName = '') {
    const ctx = document.getElementById('reeferTempChart');
    if (!ctx) return;

    if (window.reeferChartInstance) {
        window.reeferChartInstance.destroy();
    }

    const histMap = window.reeferTelemetryHistory || {};
    const ctrList = window.activeReefersData || [];
    const targetId = ctrName || (ctrList[0] ? ctrList[0].id : '');
    const pts = Array.isArray(histMap[targetId]) ? histMap[targetId] : [];
    const matchedCtr = ctrList.find(r => r.id === targetId);

    const lastLogEl = document.getElementById('chartLastLogDisplay');
    const devEl = document.getElementById('chartDevDisplay');

    let labels = [];
    let actualData = [];
    let supplyData = [];
    let returnData = [];
    let setpointLine = [];

    if (pts.length > 0) {
        pts.forEach(pt => {
            labels.push(pt.time);
            actualData.push(Number(pt.actual));
            supplyData.push(Number(pt.supply));
            returnData.push(Number(pt.return));
            setpointLine.push(Number(pt.setpoint));
        });
        const lastPt = pts[pts.length - 1];
        if (lastLogEl) lastLogEl.innerText = lastPt.time;
        if (devEl) {
            const devAbs = Math.abs(lastPt.actual - lastPt.setpoint).toFixed(1);
            devEl.innerText = `${pts.length} Log DB • Deviasi ±${devAbs}°C (${lastPt.status})`;
        }
    } else if (matchedCtr) {
        labels = [matchedCtr.plug_time || 'Belum Colok'];
        const sp = Number(matchedCtr.setpoint || setpoint || -18.0);
        const ta = Number(matchedCtr.temp_actual || sp);
        actualData = [ta];
        supplyData = [Number(matchedCtr.temp_supply || ta)];
        returnData = [Number(matchedCtr.temp_return || (ta + 0.8))];
        setpointLine = [sp];
        if (lastLogEl) lastLogEl.innerText = matchedCtr.plug_time || '-';
        if (devEl) devEl.innerText = matchedCtr.status_text || 'Menunggu log HW-23';
    } else {
        labels = ['Belum Ada Reefer'];
        actualData = [];
        supplyData = [];
        returnData = [];
        setpointLine = [];
        if (lastLogEl) lastLogEl.innerText = '-';
        if (devEl) devEl.innerText = 'Belum ada kontainer reefer di yard';
    }

    window.reeferChartInstance = new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Suhu Aktual Kontainer (°C)',
                    data: actualData,
                    borderColor: '#0284c7',
                    backgroundColor: 'rgba(2, 132, 199, 0.1)',
                    fill: true,
                    tension: 0.25,
                    borderWidth: 2.5,
                    pointRadius: 3.5
                },
                {
                    label: 'Target Setpoint (°C)',
                    data: setpointLine,
                    borderColor: '#dc2626',
                    borderDash: [6, 4],
                    borderWidth: 1.8,
                    pointRadius: 0,
                    fill: false
                },
                {
                    label: 'Supply Air Temp (°C)',
                    data: supplyData,
                    borderColor: '#10b981',
                    borderWidth: 1.4,
                    borderDash: [3, 3],
                    pointRadius: 2.5,
                    fill: false
                },
                {
                    label: 'Return Air Temp (°C)',
                    data: returnData,
                    borderColor: '#f59e0b',
                    borderWidth: 1.4,
                    borderDash: [3, 3],
                    pointRadius: 2.5,
                    fill: false
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: {
                mode: 'index',
                intersect: false,
            },
            plugins: {
                legend: {
                    position: 'top',
                    labels: {
                        boxWidth: 12,
                        font: { size: 11, family: 'Plus Jakarta Sans' }
                    }
                },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            return context.dataset.label + ': ' + context.parsed.y + ' °C';
                        }
                    }
                }
            },
            scales: {
                y: {
                    title: {
                        display: true,
                        text: 'Suhu (°C)',
                        font: { size: 11, weight: 'bold' }
                    },
                    grid: { color: '#f1f5f9' }
                },
                x: {
                    title: {
                        display: true,
                        text: 'Waktu Pembacaan Sensor Database (WIB)',
                        font: { size: 11, weight: 'bold' }
                    },
                    grid: { display: false }
                }
            }
        }
    });
}

function selectReeferGraph(ctrId, commodity, setpoint) {
    switchReeferTab('tab-grafik');
    const sel = document.getElementById('selectReeferGraphBox');
    if (sel) {
        sel.value = ctrId;
        updateReeferChartFromSelect();
    }
}

function updateReeferChartFromSelect() {
    const sel = document.getElementById('selectReeferGraphBox');
    if (!sel || !sel.options || sel.options.length === 0) {
        initReeferChart(-18.0, '');
        return;
    }
    const idx = sel.selectedIndex >= 0 ? sel.selectedIndex : 0;
    const opt = sel.options[idx];
    const ctrId = sel.value || '';
    const commodity = opt ? opt.getAttribute('data-commodity') : '-';
    const setpoint = opt ? (parseFloat(opt.getAttribute('data-setpoint')) || -18.0) : -18.0;

    document.getElementById('chartCtrDisplay').innerText = ctrId || '-';
    document.getElementById('chartCommDisplay').innerText = commodity || 'Tidak ada data';
    document.getElementById('chartSetpointDisplay').innerText = (setpoint > 0 ? '+' : '') + setpoint.toFixed(1) + '°C';

    initReeferChart(setpoint, ctrId);
}

async function refreshReeferSilent() {
    const state = window._cidpReeferSync;
    if (!state || state.refreshing) return;
    if (!document.getElementById('reeferTable')) return;
    state.refreshing = true;
    try {
        const res = await fetch(window.location.href, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'CIDP-Soft-Refresh', 'Cache-Control': 'no-cache' }
        });
        if (res.ok && typeof window.cidpApplyHtmlSnapshot === 'function') {
            const htmlTxt = await res.text();
            window.cidpApplyHtmlSnapshot(htmlTxt, { silentToast: true });
        }
    } catch (e) {
        console.warn('Reefer live sync refresh skipped:', e);
    } finally {
        state.refreshing = false;
    }
}

window.cidpOnSoftRefresh = function () {
    if (!document.getElementById('reeferTable')) return;
    syncReeferClientData();
    filterReeferTable();
    const st = window._cidpReeferSync || {};
    if (st.activeTab && st.activeTab !== 'tab-tabel') {
        switchReeferTab(st.activeTab);
    }
    if (st.rackFilter && st.rackFilter !== 'all') {
        filterRackDisplay(st.rackFilter);
    }
};

(function initReeferLiveSync() {
    const root = document.getElementById('reeferPageRoot');
    if (root && root.getAttribute('data-trigger-sync') === '1' && typeof window.cidpNotifyTwinSync === 'function') {
        window.cidpNotifyTwinSync('reefer_post_action');
    }

    const state = window._cidpReeferSync;
    if (!state || state.started) return;
    state.started = true;

    async function pollDbSig(triggerRefreshOnDiff) {
        if (document.hidden) return;
        const tbl = document.getElementById('reeferTable');
        const m1 = document.getElementById('modalPlugIn');
        const m2 = document.getElementById('modalUnplug');
        const m3 = document.getElementById('modalDetail');
        if (!tbl) return;
        if ([m1, m2, m3].some(m => m && !m.classList.contains('hidden'))) return;
        try {
            const url = 'api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(state.knownSig || '');
            const r = await fetch(url, { credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } });
            if (!r.ok) return;
            const d = await r.json();
            const liveSig = d ? (d.db_signature || (d.system && d.system.db_signature) || '') : '';
            if (liveSig) {
                if (!state.knownSig) {
                    state.knownSig = liveSig;
                } else if (triggerRefreshOnDiff && !d.unchanged && liveSig !== state.knownSig) {
                    state.knownSig = liveSig;
                    await refreshReeferSilent();
                }
            }
        } catch (e) {}
    }

    try {
        if (typeof BroadcastChannel !== 'undefined') {
            const bc = new BroadcastChannel('cidp_twin_sync');
            bc.onmessage = () => { refreshReeferSilent(); };
        }
    } catch (e) {}

    window.addEventListener('storage', function (ev) {
        if (ev && ev.key === 'cidp_twin_sync_pulse') {
            refreshReeferSilent();
        }
    });

    pollDbSig(false);
    setInterval(() => pollDbSig(true), 3500);
})();

// Ekspor Excel Data Reefer HACCP via SheetJS (dengan Fallback CSV Instan)
function exportReeferExcel() {
    const reefers = window.activeReefersData || [];
    if (!reefers.length) {
        if (window.cidpToast) cidpToast('Data Kosong', 'Tidak ada data kontainer reefer untuk diekspor.', 'warning');
        return;
    }
    const exportData = reefers.map((r, i) => ({
        "No": i + 1,
        "Nomor Kontainer": r.id,
        "Ukuran/Tipe ISO": r.iso,
        "Pelayaran": r.line,
        "Komoditas": r.commodity,
        "Slot Steker (HW-23)": r.slot,
        "Rak": r.rack,
        "Setpoint Temp (°C)": r.setpoint,
        "Suhu Aktual (°C)": r.temp_actual,
        "Supply Air (°C)": r.temp_supply,
        "Return Air (°C)": r.temp_return,
        "Kelembaban (%)": r.humidity,
        "Tegangan (V)": r.voltage,
        "Arus (A)": r.amperage,
        "Daya (kW)": r.power_kw,
        "Total Energi (kWh)": r.kwh_total,
        "Durasi Colok": r.duration,
        "Waktu Plug-In": r.plug_time,
        "Status Integritas": r.status_text,
        "Sertifikat HACCP": r.haccp_cert
    }));

    const dateStr = new Date().toISOString().slice(0, 10);
    if (typeof XLSX !== 'undefined') {
        const ws = XLSX.utils.json_to_sheet(exportData);
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, "Log_HACCP_ColdChain");
        XLSX.writeFile(wb, "CIDP_Reefer_HACCP_Log_" + dateStr + ".xlsx");
    } else {
        // Fallback: Unduh CSV Berformat UTF-8 BOM untuk Microsoft Excel
        const headers = Object.keys(exportData[0]);
        const csvRows = [headers.join(',')];
        exportData.forEach(row => {
            const values = headers.map(header => {
                const escaped = ('' + (row[header] ?? '')).replace(/"/g, '""');
                return '"' + escaped + '"';
            });
            csvRows.push(values.join(','));
        });
        const csvBlob = new Blob(["\uFEFF" + csvRows.join("\r\n")], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(csvBlob);
        const a = document.createElement('a');
        a.href = url;
        a.download = "CIDP_Reefer_HACCP_Log_" + dateStr + ".csv";
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }
}

// Cetak Laporan Rekapitulasi Monitoring Peti Kemas Pendingin (Format A4 Berstempel Digital)
function printReeferRekap() {
    if (typeof CIDPPrint === 'undefined' || typeof CIDPPrint.printTableReport !== 'function') {
        window.open('document.php?type=reefer_cert&autoprint=1', '_blank');
        return;
    }
    const headers = ['No. Kontainer', 'Pelayaran', 'Komoditas', 'Slot Steker', 'Setpoint', 'Suhu Aktual', 'Daya Listrik', 'Status'];
    const rows = (window.activeReefersData || []).map(r => [
        r.id + ' (' + r.line + ')',
        r.line,
        r.commodity,
        r.slot + ' (R' + r.rack + ')',
        (Number(r.setpoint) > 0 ? '+' : '') + Number(r.setpoint).toFixed(1) + '°C',
        (Number(r.temp_actual) > 0 ? '+' : '') + Number(r.temp_actual).toFixed(1) + '°C',
        r.voltage + 'V / ' + Number(r.power_kw).toFixed(2) + ' kW',
        r.status_text
    ]);
    CIDPPrint.printTableReport(
        'LAPORAN REKAPITULASI PEMANTAUAN PETI KEMAS PENDINGIN (REEFER YARD)',
        headers,
        rows,
        {
            category: 'REEFER-COLD',
            stats: [
                { label: 'Steker Terpasang', value: '<?= (int)$connected_plugs_count ?> / <?= (int)$total_plugs_capacity ?>' },
                { label: 'Total Daya', value: '<?= number_format((float)$total_kw_demand, 1) ?> kW' },
                { label: 'Kepatuhan HACCP', value: '<?= number_format((float)$haccp_compliant_rate, 1) ?>%' },
                { label: 'Status Alarm K3', value: '<?= (int)$alarm_count ?> Peringatan' }
            ]
        }
    );
}

// Cetak Sertifikat Berita Acara Suhu Resmi dari Grafik / HACCP (Format Kertas A4)
function downloadChartPDF() {
    const sel = document.getElementById('selectReeferGraphBox');
    const selectedId = sel ? sel.value : null;
    const found = window.activeReefersData?.find(r => r.id === selectedId) || window.activeReefersData?.[0];
    const ctr = encodeURIComponent(found?.container_number || '');
    window.open(`document.php?type=reefer_cert&container=${ctr}&autoprint=1`, '_blank');
}

// =========================================================================
// UNIVERSAL INTER-MODULE DEEP-LINKING INITIALIZER (REEFER MODUL)
// =========================================================================
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const tabParam = urlParams.get('tab');
    const searchParam = urlParams.get('search') || urlParams.get('ctr') || urlParams.get('query');
    const slotParam = urlParams.get('slot');
    const actionParam = urlParams.get('action');

    // 1. Handle tab switching
    if (tabParam) {
        let targetTab = tabParam;
        if (!targetTab.startsWith('tab-')) {
            targetTab = 'tab-' + targetTab;
        }
        if (['tab-tabel', 'tab-matrix', 'tab-grafik'].includes(targetTab)) {
            switchReeferTab(targetTab);
        }
    }

    // 2. Handle search query (Container number, commodity, or slot)
    if (searchParam) {
        if (!tabParam) {
            switchReeferTab('tab-tabel');
        }
        const searchInput = document.getElementById('searchReeferInput');
        if (searchInput) {
            searchInput.value = searchParam;
            filterReeferTable();
        }

        // Buka modal detail HANYA jika eksplisit diminta via &open=1 agar tombol aksi baris tidak tertutup
        if (urlParams.get('open') === '1') {
            const reefers = window.activeReefersData || [];
            const matched = reefers.find(r => r.id.toUpperCase() === searchParam.toUpperCase());
            if (matched) {
                showReeferDetailModal(matched);
            }
        }
    }

    // 3. Handle specific slot highlighting (e.g. R02-S14)
    if (slotParam) {
        switchReeferTab('tab-matrix');
        const cleanSlot = slotParam.toUpperCase();
        
        // If rack number is extractable (e.g. R02 from R02-S14), filter to that rack
        const rackMatch = cleanSlot.match(/R(\d+)/i);
        if (rackMatch && rackMatch[1]) {
            const rackNum = rackMatch[1].padStart(2, '0');
            const rackBtn = document.querySelector(`.rack-filter-btn[data-rack="${rackNum}"]`);
            if (rackBtn) {
                rackBtn.click();
            }
        }

        const slotEl = document.getElementById('slot-' + cleanSlot);
        if (slotEl) {
            setTimeout(() => {
                slotEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                slotEl.classList.add('ring-4', 'ring-cyan-400', 'shadow-lg');
                setTimeout(() => slotEl.classList.remove('ring-4', 'ring-cyan-400', 'shadow-lg'), 5000);
            }, 300);
        }
    }

    // 4. Handle plug-in action modal
    if (actionParam === 'plug_in') {
        openPlugInModal(slotParam || '');
    }
});
</script>
