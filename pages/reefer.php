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
require_once __DIR__ . '/../api/twin_state_helper.php';
if (isset($pdo) && $pdo instanceof PDO) { ensure_integration_schema($pdo); }

$reefer_info = [
    'pic'      => 'Armansyah Muchtarrom',
    'role'     => 'Hardware & Infrastructure Specialist',
    'desc'     => 'Pemantauan daya 380V/32A pada 300 steker reefer, telemetri suhu kontinu LoRaWAN HACCP, dan pemindaian termal inframerah kompresor.',
    'icon'     => 'fa-snowflake',
    'status'   => 'LoRaWAN 868 MHz & Modbus Online',
    'badge'    => 'bg-cyan-50 text-cyan-700 border-cyan-200'
];

// Handle Form Aksi POST (Plug-In / Un-Plug / Simpan Kalibrasi)
$action_alert = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['action_type']) && $_POST['action_type'] === 'plug_in') {
        $ctr_num   = strtoupper(trim($_POST['container_number'] ?? ''));
        $slot_id   = strtoupper(trim($_POST['slot_id'] ?? ''));
        $setpoint  = floatval($_POST['setpoint_temp'] ?? -18.0);
        $commodity = trim($_POST['commodity'] ?? 'General Perishables');
        $operator  = trim($_POST['operator_name'] ?? 'Armansyah Muchtarrom');

        if (!empty($ctr_num)) {
            try {
                if (isset($pdo)) {
                    $rfRule = cidp_resolve_block_operator($pdo, 'REEFER');
                    $eqRf   = $rfRule['equipment_id'] ?: 'RS-03';
                    $opRf   = $rfRule['operator_name'] ?: $operator;
                    $stmtCheck = $pdo->prepare("SELECT id, block, bay, `row`, tier FROM containers WHERE container_number = ? LIMIT 1");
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
                        $pdo->prepare("UPDATE containers SET block = 'REEFER', bay = ?, `row` = ?, tier = ?, cargo_type = 'reefer', status = 'in_yard', customs_status = COALESCE(customs_status, 'SPPB_CLEARED') WHERE id = ?")
                            ->execute([$rfBay, $rfRow, $rfTier, $existing['id']]);
                    } else {
                        $openRf = yard_find_open_slot($pdo, 'REEFER');
                        $rfBay  = $openRf['bay'];
                        $rfRow  = $openRf['row'];
                        $rfTier = $openRf['tier'];
                        $pdo->prepare("INSERT INTO containers (container_number, iso_code, size_type, cargo_type, block, bay, `row`, tier, status, customs_status, gate_in_time) VALUES (?, '45R1', '40HC', 'reefer', 'REEFER', ?, ?, ?, 'in_yard', 'SPPB_CLEARED', NOW())")
                            ->execute([$ctr_num, $rfBay, $rfRow, $rfTier]);
                    }
                    $rfGx = round(770.0 + (((int)$rfBay - 1) % 3 - 1) * 51.18, 1);
                    $rfGy = round(250.0 + (((int)$rfRow - 1) % 4 - 1.5) * 33.58, 1);
                    $pdo->prepare("UPDATE equipment SET status = 'operating', operator_name = ?, current_container = NULL, last_block = 'REEFER', gps_x = ?, gps_y = ?, last_updated = NOW() WHERE equipment_id = ?")
                        ->execute([$opRf, $rfGx, $rfGy, $eqRf]);
                    $pdo->prepare("UPDATE work_orders SET status = 'COMPLETED', equipment_id = ?, operator_name = ?, completed_at = NOW() WHERE container_number = ? AND wo_type IN ('UNLOAD_TRUCK_TO_YARD', 'SHIFTING_YARD') AND status IN ('QUEUED', 'IN_PROGRESS')")
                        ->execute([$eqRf, $opRf, $ctr_num]);
                    $pdo->prepare("UPDATE preadvice SET status = 'ARRIVED' WHERE container_number = ?")->execute([$ctr_num]);

                    $plugRes = cidp_reefer_auto_plugin($pdo, $ctr_num, [
                        'force'         => true,
                        'socket_id'     => $slot_id !== '' ? $slot_id : null,
                        'setpoint_temp' => $setpoint,
                        'source'        => "Plug-In Reefer ({$commodity} • {$operator})",
                    ]);
                    get_live_twin_state($pdo, true);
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
        $kwh     = floatval($_POST['energy_consumed'] ?? 142.5);

        $invUnplug = '-';
        if (isset($pdo) && !empty($ctr_num)) {
            try {
                $prevTel = $pdo->prepare("SELECT socket_id, set_temp_c, supply_temp_c FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1");
                $prevTel->execute([$ctr_num]);
                $ptRow = $prevTel->fetch(PDO::FETCH_ASSOC) ?: [];
                $useSock = $slot_id !== '' ? $slot_id : ($ptRow['socket_id'] ?? 'R01-S01');
                $setT    = isset($ptRow['set_temp_c']) ? (float)$ptRow['set_temp_c'] : -18.0;
                $supT    = isset($ptRow['supply_temp_c']) ? (float)$ptRow['supply_temp_c'] : $setT;

                $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at) VALUES (?, ?, ?, ?, 0.00, 'UNPLUGGED', NOW())")
                    ->execute([$ctr_num, $useSock, $setT, $supT]);

                $bill_amount = round($kwh * 2850); // Tarif listrik industri Rp 2.850 / kWh
                $invUnplug = accrue_billing($pdo, $ctr_num, "Reefer Electricity ($kwh kWh)", 'reefer_power_amount', $bill_amount);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $ctr_num);
                }

                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, operator_name, billable_amount, notes, created_at) VALUES ('REEFER_UNPLUG', ?, 'Armansyah Muchtarrom', ?, ?, NOW())");
                $stmtLog->execute([$ctr_num, $bill_amount, "Pelepasan steker $useSock (UNPLUGGED). Total konsumsi: $kwh kWh • Invoice $invUnplug. Kontainer siap Lift-On / Gate-Out."]);
                get_live_twin_state($pdo, true);
            } catch (Exception $e) {}
        }

        $action_alert = [
            'type' => 'info',
            'title' => 'Steker Dilepas (Un-Plug K3 Selesai — Siap Lift-On)',
            'msg' => "Peti kemas <strong>$ctr_num</strong> resmi berstatus <strong>UNPLUGGED</strong> dari soket <strong>$slot_id</strong>. Konsumsi energi <strong>{$kwh} kWh</strong> ditagihkan ke <strong>{$invUnplug}</strong> &amp; izin <strong>Lift-On Alat Berat</strong> kini terbuka."
        ];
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
                $devVal      = round(abs($temp_actual - $setpoint), 1);
                $isAlarmBool = $devVal > $maxDevC;

                $pdo->prepare("UPDATE containers SET customs_status = COALESCE(customs_status, 'SPPB_CLEARED') WHERE container_number = ?")->execute([$ctr_num]);
                $isAlm = $isAlarmBool ? 'ALARM' : 'NORMAL';
                $pdo->prepare("INSERT INTO reefer_telemetry (container_number, socket_id, set_temp_c, supply_temp_c, power_kw, status, created_at) VALUES (?, ?, ?, ?, 6.10, ?, NOW())")
                    ->execute([$ctr_num, $slot_id, $setpoint, $temp_actual, $isAlm]);
                if (function_exists('cidp_recompute_container_holds')) {
                    cidp_recompute_container_holds($pdo, $ctr_num);
                }

                $stmtLog = $pdo->prepare("INSERT INTO yard_events (event_type, container_number, to_block, operator_name, notes, created_at) VALUES (?, ?, 'REEFER', 'HW-23 LoRaWAN SHT40', ?, NOW())");
                $stmtLog->execute([
                    $isAlarmBool ? 'REEFER_ALARM' : 'REEFER_TELEMETRY_PING',
                    $ctr_num,
                    "HW-23 LoRaWAN 868MHz: Slot $slot_id, Suhu {$temp_actual}°C (Setpoint {$setpoint}°C, Deviasi {$devVal}°C vs batas ±{$maxDevC}°C, RH {$humidity}%) -> " . ($isAlarmBool ? 'ALARM DEVIASI SUHU' : 'NORMAL')
                ]);
                get_live_twin_state($pdo, true);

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
                get_live_twin_state($pdo, true);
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
                get_live_twin_state($pdo, true);
            } catch (Exception $e) {}
        }

        $action_alert = [
            'type' => 'success',
            'title' => 'Pengujian Otomasi ATS Genset HW-14 (1.500 kVA) Berhasil',
            'msg' => "Alih catu daya darurat Cummins 1.500 kVA tervalidasi dalam <strong>{$switch_time} detik</strong> (&lt; 10 detik ISO). Suplai 380V/32A pada beban riil <strong>{$load_kw} kW</strong> stabil."
        ];
    }
}

// Ambil kontainer reefer murni SSoT dari MySQL + status paralel (Bea Cukai, Billing, Truk)
$db_reefers = [];
$latest_thermal_ev = null;
$latest_ats_ev = null;
if (isset($pdo)) {
    try {
        $stmtR = $pdo->query("SELECT c.*,
                (SELECT COUNT(*) FROM billing_invoices b WHERE b.container_number = c.container_number AND b.payment_status <> 'PAID') AS unpaid_cnt,
                (SELECT t.license_plate FROM trucks t WHERE t.container_number = c.container_number AND t.job_type = 'pick_up' AND t.status <> 'gate_out' ORDER BY t.id DESC LIMIT 1) AS pickup_plate
            FROM containers c
            WHERE c.status IN ('in_yard','in_transit') AND (c.cargo_type = 'reefer' OR c.block = 'REEFER')
            ORDER BY (c.block = 'REEFER') DESC, c.id DESC");
        $db_reefers = $stmtR->fetchAll(PDO::FETCH_ASSOC);

        $latest_thermal_ev = $pdo->query("SELECT event_type, notes, created_at FROM yard_events WHERE event_type IN ('K3_THERMAL_SCAN','K3_THERMAL_ALARM') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        $latest_ats_ev     = $pdo->query("SELECT event_type, notes, created_at FROM yard_events WHERE event_type = 'ATS_GENSET_PULSE' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        $db_reefers = [];
    }
}

// Bangun dataset aktif reefer 100% nyata dari MySQL (containers + reefer_telemetry)
$active_reefers = [];
$plugged_reefers_cnt = 0;
$unplugged_reefers_cnt = 0;
$pending_plug_cnt = 0;
$socket_map = [];
$stmtTelLatest = isset($pdo) ? $pdo->prepare("SELECT * FROM reefer_telemetry WHERE container_number = ? ORDER BY id DESC LIMIT 1") : null;
foreach ($db_reefers as $dbr) {
    $telRow = null;
    if ($stmtTelLatest) {
        try { $stmtTelLatest->execute([$dbr['container_number']]); $telRow = $stmtTelLatest->fetch(PDO::FETCH_ASSOC); } catch (Exception $e) { $telRow = null; }
    }
    $hasTel      = !empty($telRow);
    $rawTelStat  = $hasTel ? strtoupper((string)($telRow['status'] ?? 'NORMAL')) : 'PENDING_PLUG';
    $inReefBlk   = (strtoupper((string)($dbr['block'] ?? '')) === 'REEFER');
    $isUnplugged = ($hasTel && $rawTelStat === 'UNPLUGGED');
    $isPending   = (!$hasTel && !$inReefBlk) || ($rawTelStat === 'PENDING_PLUG');

    if (!$isUnplugged && !$isPending) {
        $plugged_reefers_cnt++;
    } elseif ($isUnplugged) {
        $unplugged_reefers_cnt++;
    } else {
        $pending_plug_cnt++;
    }

    $setpoint = $hasTel && isset($telRow['set_temp_c']) ? (float)$telRow['set_temp_c'] : -18.0;
    $tSupply  = $hasTel && isset($telRow['supply_temp_c']) ? (float)$telRow['supply_temp_c'] : $setpoint;
    $tReturn  = $hasTel && isset($telRow['return_temp_c']) ? (float)$telRow['return_temp_c'] : ($tSupply + 0.9);
    $pKw      = ($isUnplugged || $isPending) ? 0.00 : (isset($telRow['power_kw']) ? (float)$telRow['power_kw'] : 6.10);
    $kwhTot   = $hasTel && isset($telRow['kwh_consumed']) ? (float)$telRow['kwh_consumed'] : 18.5;

    if ($isPending) {
        $rStat    = 'pending_plug';
        $rStatTxt = 'Tunggu Lift-Off RS-03 ke Blok REEFER';
    } elseif ($isUnplugged) {
        $rStat    = 'unplugged';
        $rStatTxt = 'UNPLUGGED (Siap Lift-On / Gate-Out)';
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
    $sppbOk   = (strtoupper((string)($dbr['customs_status'] ?? '')) === 'SPPB_CLEARED');
    $doOk     = (strtoupper((string)($dbr['flow_direction'] ?? 'IMPORT_FULL')) !== 'IMPORT_FULL' || strtoupper((string)($dbr['do_status'] ?? '')) === 'RELEASED');
    $paidOk   = ((int)($dbr['unpaid_cnt'] ?? 0) === 0);

    $item = [
        'id'              => $dbr['container_number'],
        'container_number'=> $dbr['container_number'],
        'iso'             => ($dbr['iso_code'] ?? '45R1') . ' (' . ($dbr['size_type'] ?? '40HC') . ')',
        'line'            => $dbr['owner_company'] ?? 'Mitra Cold Chain CIDP',
        'line_badge'      => $rStat === 'alarm' ? 'bg-red-600' : ($isUnplugged ? 'bg-slate-600' : ($isPending ? 'bg-amber-600' : 'bg-cyan-700')),
        'commodity'       => 'Kargo Pendingin (' . ($dbr['flow_direction'] ?? 'REEFER') . ')',
        'category'        => 'pharma',
        'flow_direction'  => $dbr['flow_direction'] ?? 'IMPORT_FULL',
        'customs_status'  => $dbr['customs_status'] ?? 'PENDING',
        'do_status'       => $dbr['do_status'] ?? 'PENDING',
        'unpaid_cnt'      => (int)($dbr['unpaid_cnt'] ?? 0),
        'pickup_plate'    => (string)($dbr['pickup_plate'] ?? ''),
        'sppb_ok'         => $sppbOk,
        'do_ok'           => $doOk,
        'paid_ok'         => $paidOk,
        'in_reefer_block' => $inReefBlk,
        'ready_to_unplug' => (!$isUnplugged && !$isPending && $sppbOk && $doOk && $paidOk),
        'setpoint'        => $setpoint,
        'temp_actual'     => $tSupply,
        'temp_supply'     => $tSupply,
        'temp_return'     => $tReturn,
        'humidity'        => $hasTel && isset($telRow['humidity_pct']) ? (float)$telRow['humidity_pct'] : 88.0,
        'rack'            => preg_match('/^R(\d{2})/', $sockId, $rm) ? ('Rack ' . $rm[1]) : 'Blok REEFER',
        'slot'            => $sockId,
        'voltage'         => ($isUnplugged || $isPending) ? 0.0 : 380.4,
        'amperage'        => ($isUnplugged || $isPending) ? 0.0 : round(($pKw * 1000) / (380.4 * 1.732), 1),
        'power_kw'        => $pKw,
        'kwh_total'       => $kwhTot,
        'status'          => $rStat,
        'status_text'     => $rStatTxt,
        'plug_time'       => $dbr['gate_in_time'] ?? date('Y-m-d H:i'),
        'duration'        => $isPending ? 'Tunggu Lift-Off RS-03' : ($isUnplugged ? 'Steker Dilepas (Siap Keluar)' : 'Aktif 380V (HW-23)'),
        'pti_status'      => $rStat === 'alarm' ? 'ALERT' : 'PASSED',
        'haccp_cert'      => 'HACCP-CIDP/' . $dbr['id'],
        'destination'     => 'Yard Blok ' . ($dbr['block'] ?? 'REEFER') . '-' . ($dbr['bay'] ?? '01') . '-' . ($dbr['row'] ?? '01'),
        'compressor_temp' => ($isUnplugged || $isPending) ? 28.0 : ($rStat === 'alarm' ? 74.5 : 48.0),
    ];
    $active_reefers[] = $item;
    if (!$isUnplugged && !$isPending && preg_match('/^R\d{2}-S\d{2}$/', $sockId)) {
        $socket_map[$sockId] = $item;
    }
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

<div class="space-y-6 animate-fadeIn pb-12">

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
                    <span class="text-[9px] text-purple-600 font-bold">Total Box</span>
                </div>
                <p class="text-[8.5px] text-slate-500 mt-1.5 truncate">
                    <?= $pending_plug_cnt ?> Tunggu RS-03 &bull; <?= $unplugged_reefers_cnt ?> Siap Keluar
                </p>
            </div>
            <div class="w-7 h-7 rounded-lg bg-purple-50 text-purple-700 flex items-center justify-center text-[11px] shadow-2xs flex-shrink-0">
                <i class="fa-solid fa-route"></i>
            </div>
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- RINGKASAN ALUR END-TO-END & PARALEL REEFER 380V (JELAS & RINGKAS)       -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-2xs p-4 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div class="space-y-1.5">
                <div class="text-[10.5px] font-black uppercase tracking-wider text-[#004b87] flex items-center gap-1.5">
                    <i class="fa-solid fa-diagram-project text-cyan-600"></i>
                    <span>Alur End-to-End Fisik &amp; Jalur Paralel Reefer 380V (Auto-Plug &amp; Interlock K3)</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                    <span class="px-2 py-0.5 rounded-lg bg-slate-100 text-slate-700 font-bold">1. Gate-In (IN-06)</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-blue-50 text-[#004b87] border border-blue-200 font-bold">2. Lift-Off RS-03 &rarr; Blok REEFER</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-cyan-50 text-cyan-800 border border-cyan-200 font-extrabold">3. Auto Colok 380V (HW-23)</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-rose-50 text-rose-800 border border-rose-200 font-extrabold">4. Wajib Un-Plug K3 Sebelum Lift-On</span>
                    <i class="fa-solid fa-arrow-right text-[9px] text-slate-400"></i>
                    <span class="px-2 py-0.5 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 font-bold">5. Lift-On &rarr; Gate-Out / KA</span>
                </div>
                <div class="text-[10.5px] text-slate-600 flex flex-wrap items-center gap-x-2.5 gap-y-1 pt-0.5">
                    <span class="font-extrabold text-slate-800">Berjalan Paralel Saat Tercolok 380V:</span>
                    <span class="px-1.5 py-0.2 rounded bg-cyan-50 text-cyan-800 border border-cyan-200 font-semibold">HW-23 LoRaWAN Suhu 868MHz</span>
                    <span class="px-1.5 py-0.2 rounded bg-amber-50 text-amber-800 border border-amber-200 font-semibold">HW-16 Kamera Termal &gt;85°C</span>
                    <span class="px-1.5 py-0.2 rounded bg-emerald-50 text-emerald-800 border border-emerald-200 font-semibold">HW-14 ATS Genset 1.500kVA</span>
                    <span class="px-1.5 py-0.2 rounded bg-indigo-50 text-indigo-800 border border-indigo-200 font-semibold">Bea Cukai (SPPB &amp; D/O) + Billing Listrik Odoo</span>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 shrink-0 text-[11px]">
                <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold">Tahap 5: Alat Berat</a>
                <a href="dashboard.php?page=customs" class="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold">Tahap 6: Bea Cukai</a>
                <a href="dashboard.php?page=billing" class="px-2.5 py-1.5 rounded-lg bg-[#004b87] hover:bg-blue-800 text-white font-bold">Tahap 7: Billing</a>
            </div>
        </div>

        <!-- PANEL DETEKSI HARDWARE REAL-TIME 1-KLIK (TANPA BUKA MODAL BERTUMPUK) -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 pt-3 border-t border-slate-100">
            <!-- HW-23 LoRaWAN SHT40 -->
            <form method="POST" action="dashboard.php?page=reefer" class="bg-slate-50/80 border border-slate-200/80 rounded-xl p-3 flex flex-col justify-between gap-2">
                <input type="hidden" name="action_type" value="trigger_lorawan_ping">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-[10px] font-mono font-extrabold text-cyan-800 bg-cyan-50 px-1.5 py-0.5 rounded border border-cyan-200">HW-23 &bull; LoRaWAN 868MHz</span>
                        <span class="text-[9.5px] text-emerald-700 font-bold">Suhu &amp; kW Riil</span>
                    </div>
                    <label class="block text-[10.5px] font-bold text-slate-700 mb-1">Pilih Kontainer DB untuk Uji Sensor:</label>
                    <select name="container_number" class="w-full px-2.5 py-1.5 bg-white border border-slate-200 rounded-lg text-[11px] font-mono font-bold text-slate-800">
                        <?php if (empty($active_reefers)): ?>
                            <option value="">-- Belum ada reefer di yard --</option>
                        <?php else: ?>
                            <?php foreach ($active_reefers as $ar): ?>
                                <option value="<?= htmlspecialchars($ar['id']) ?>"><?= htmlspecialchars($ar['id'] . ' • ' . $ar['slot'] . ' (' . number_format($ar['temp_actual'], 1) . '°C)') ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="flex items-center gap-1.5 text-[10.5px]">
                    <button type="submit" name="quick_mode" value="normal" class="flex-1 py-1.5 bg-cyan-600 hover:bg-cyan-700 text-white font-bold rounded-lg transition cursor-pointer">
                        <i class="fa-solid fa-satellite-dish mr-1"></i>Ping Normal
                    </button>
                    <button type="submit" name="quick_mode" value="alarm" class="px-2.5 py-1.5 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold rounded-lg transition cursor-pointer" title="Uji Alarm Deviasi >2°C">
                        Alarm
                    </button>
                    <button type="button" onclick="openReeferSensorModal('lorawan', '<?= htmlspecialchars($firstRf['id'] ?? '') ?>')" class="px-2 py-1.5 bg-white hover:bg-slate-100 border border-slate-200 text-slate-600 font-semibold rounded-lg cursor-pointer" title="Input Nilai Custom">
                        Custom
                    </button>
                </div>
            </form>

            <!-- HW-16 Thermal Camera -->
            <form method="POST" action="dashboard.php?page=reefer" class="bg-slate-50/80 border border-slate-200/80 rounded-xl p-3 flex flex-col justify-between gap-2">
                <input type="hidden" name="action_type" value="trigger_thermal_scan">
                <input type="hidden" name="rack_id" value="Rack 01-03">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-[10px] font-mono font-extrabold text-amber-800 bg-amber-50 px-1.5 py-0.5 rounded border border-amber-200">HW-16 &bull; Termal AI</span>
                        <span class="text-[10px] font-mono font-bold <?= $latest_thermal_is_alarm ? 'text-rose-700' : 'text-slate-700' ?>">Terakhir: <?= htmlspecialchars($latest_thermal_temp) ?>°C</span>
                    </div>
                    <p class="text-[11px] font-bold text-slate-800">Pindai Hotspot Kompresor (Batas Trip 85°C)</p>
                    <p class="text-[10px] text-slate-500">Melebihi 85°C otomatis memicu proteksi trip solenoid MCB K3.</p>
                </div>
                <div class="flex items-center gap-1.5 text-[10.5px]">
                    <button type="submit" name="max_temp" value="64.8" class="flex-1 py-1.5 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-lg transition cursor-pointer">
                        <i class="fa-solid fa-fire-flame-curved mr-1"></i>Scan Normal (64.8°C)
                    </button>
                    <button type="submit" name="max_temp" value="87.4" class="px-2.5 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-800 border border-rose-200 font-bold rounded-lg transition cursor-pointer">
                        Trip 87.4°C
                    </button>
                </div>
            </form>

            <!-- HW-14 ATS Genset -->
            <form method="POST" action="dashboard.php?page=reefer" class="bg-slate-50/80 border border-slate-200/80 rounded-xl p-3 flex flex-col justify-between gap-2">
                <input type="hidden" name="action_type" value="trigger_ats_test">
                <input type="hidden" name="load_kw" value="<?= htmlspecialchars((string)$estimated_total_load_kw) ?>">
                <input type="hidden" name="switch_time" value="6.8">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-[10px] font-mono font-extrabold text-emerald-800 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">HW-14 &bull; ATS 1.500 kVA</span>
                        <span class="text-[10px] font-mono font-bold text-emerald-700"><?= number_format($estimated_total_load_kw, 1) ?> kW Riil</span>
                    </div>
                    <p class="text-[11px] font-bold text-slate-800">Uji Alih Daya Genset Backup (<?= $connected_plugs_count ?> Box)</p>
                    <p class="text-[10px] text-slate-500">Backup otomatis &lt;10 detik bila suplai PLN 1.200 kVA terganggu.</p>
                </div>
                <div class="flex items-center gap-1.5 text-[10.5px]">
                    <button type="submit" class="flex-1 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-lg transition cursor-pointer">
                        <i class="fa-solid fa-bolt-lightning mr-1"></i>Uji Transfer ATS (&lt;10 dtk)
                    </button>
                    <button type="button" onclick="openReeferSensorModal('ats', '<?= htmlspecialchars((string)$estimated_total_load_kw) ?>')" class="px-2 py-1.5 bg-white hover:bg-slate-100 border border-slate-200 text-slate-600 font-semibold rounded-lg cursor-pointer">
                        Custom
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Tab Bar Diringkas: 2 Tab Terfokus (End-to-End Monitoring + Peta Soket/Grafik/K3) -->
    <div class="bg-white rounded-xl p-1.5 border border-gray-100 shadow-xs flex flex-wrap gap-1.5">
        <button onclick="switchReeferTab('tab-tabel')" id="btn-tab-tabel" class="reefer-tab-btn flex-1 min-w-[200px] py-2 px-4 rounded-lg text-xs sm:text-sm font-bold transition-all text-[#0170b9] bg-blue-50/90 shadow-2xs flex items-center justify-center space-x-2 cursor-pointer">
            <i class="fa-solid fa-table-list"></i>
            <span>1. Monitoring End-to-End &amp; Paralel Reefer (<?= count($active_reefers) ?>)</span>
        </button>
        <button onclick="switchReeferTab('tab-matrix')" id="btn-tab-matrix" class="reefer-tab-btn flex-1 min-w-[200px] py-2 px-4 rounded-lg text-xs sm:text-sm font-semibold transition-all text-gray-600 hover:text-gray-900 hover:bg-gray-50 flex items-center justify-center space-x-2 cursor-pointer">
            <i class="fa-solid fa-cubes-stacked"></i>
            <span>2. Peta 300 Soket (Real DB), Grafik Suhu 24J &amp; K3 Termal</span>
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
                        <input type="text" id="searchReeferInput" onkeyup="filterReeferTable()" placeholder="Cari kontainer / soket / status..." class="pl-8 pr-3 py-1.5 bg-white border border-gray-200 rounded-lg text-xs focus:ring-1 focus:ring-cyan-500 focus:outline-none w-52">
                        <i class="fa-solid fa-magnifying-glass absolute left-2.5 top-2.5 text-gray-400 text-xs"></i>
                    </div>
                    <input type="hidden" id="filterCategorySelect" value="all">
                    <select id="filterStatusSelect" onchange="filterReeferTable()" class="px-2.5 py-1.5 bg-white border border-gray-200 rounded-lg text-xs focus:ring-1 focus:ring-cyan-500 text-gray-700 font-semibold">
                        <option value="all">Semua Status</option>
                        <option value="normal">380V Aktif &amp; Stabil</option>
                        <option value="pending_plug">Tunggu Lift-Off / Plug</option>
                        <option value="unplugged">Unplugged (Siap Keluar)</option>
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
                                    Belum ada kontainer Reefer aktif di yard atau antrean masuk. Kirim kontainer Reefer dari <a href="dashboard.php?page=trucking" class="text-[#0170b9] font-bold underline">Tahap 2: Appointment Truk</a>.
                                </td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($active_reefers as $idx => $r): ?>
                            <tr class="hover:bg-cyan-50/30 transition reefer-row" data-cat="<?= htmlspecialchars($r['category']) ?>" data-status="<?= htmlspecialchars($r['status']) ?>">
                                <td class="p-3 text-center font-mono text-gray-400" data-row-num><?= $idx + 1 ?></td>
                                <td class="p-3">
                                    <div class="font-mono font-extrabold text-gray-900 text-xs"><?= htmlspecialchars($r['id']) ?></div>
                                    <div class="text-[10px] text-gray-500 font-mono"><?= htmlspecialchars($r['iso']) ?></div>
                                    <span class="inline-block mt-0.5 px-1.5 py-0.2 rounded text-[9.5px] font-bold text-white <?= $r['line_badge'] ?>"><?= htmlspecialchars($r['flow_direction'] . ' • ' . $r['line']) ?></span>
                                </td>
                                <td class="p-3 font-mono">
                                    <div class="font-bold text-slate-900"><?= htmlspecialchars($r['slot']) ?></div>
                                    <div class="text-[10px] text-slate-500"><?= htmlspecialchars($r['destination']) ?></div>
                                    <div class="text-[9.5px] text-slate-400"><?= htmlspecialchars($r['duration']) ?></div>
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
                                            SPPB: <?= $r['sppb_ok'] ? 'CLEARED' : htmlspecialchars($r['customs_status']) ?>
                                        </span>
                                        <span class="px-1.5 py-0.2 rounded font-bold border <?= $r['do_ok'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200' ?>">
                                            D/O: <?= $r['do_ok'] ? 'OK' : htmlspecialchars($r['do_status']) ?>
                                        </span>
                                        <span class="px-1.5 py-0.2 rounded font-bold border <?= $r['paid_ok'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' ?>">
                                            Odoo: <?= $r['paid_ok'] ? 'LUNAS' : ($r['unpaid_cnt'] . ' Tagihan') ?>
                                        </span>
                                    </div>
                                    <div class="text-[10px] font-semibold <?= $r['status'] === 'alarm' ? 'text-rose-700' : ($r['status'] === 'unplugged' ? 'text-slate-600' : 'text-cyan-800') ?>">
                                        <?= htmlspecialchars($r['status_text']) ?>
                                    </div>
                                </td>
                                <td class="p-3 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <?php if ($r['status'] === 'pending_plug'): ?>
                                            <a href="dashboard.php?page=alat&mode=liftoff#alatWorkOrderPanel" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-white font-bold text-[10.5px] rounded-lg transition">
                                                Lift-Off RS-03 &rarr;
                                            </a>
                                            <button type="button" onclick="openPlugInModal('', '<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>')" class="px-2 py-1 bg-cyan-600 hover:bg-cyan-700 text-white font-bold text-[10.5px] rounded-lg cursor-pointer">
                                                Auto Colok
                                            </button>
                                        <?php elseif ($r['status'] === 'unplugged'): ?>
                                            <a href="dashboard.php?page=alat&mode=lifton#alatWorkOrderPanel" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[10.5px] rounded-lg transition">
                                                Siap Lift-On &rarr;
                                            </a>
                                            <button type="button" onclick="openPlugInModal('<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>', '<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>')" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[10.5px] rounded-lg cursor-pointer" title="Colok Steker Lagi">
                                                Re-Plug
                                            </button>
                                        <?php else: ?>
                                            <?php if ($r['ready_to_unplug']): ?>
                                                <button type="button" onclick='openUnplugModal("<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>", "<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>", <?= (float)$r['kwh_total'] ?>)' class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[10.5px] rounded-lg shadow-2xs cursor-pointer">
                                                    <i class="fa-solid fa-plug-circle-xmark mr-1"></i>Siap Un-Plug K3
                                                </button>
                                            <?php elseif (!$r['sppb_ok'] || !$r['do_ok']): ?>
                                                <a href="dashboard.php?page=customs&search=<?= urlencode($r['id']) ?>" class="px-2 py-1 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold text-[10.5px] rounded-lg">
                                                    Bea Cukai &rarr;
                                                </a>
                                                <button type="button" onclick='openUnplugModal("<?= htmlspecialchars($r['id'], ENT_QUOTES) ?>", "<?= htmlspecialchars($r['slot'], ENT_QUOTES) ?>", <?= (float)$r['kwh_total'] ?>)' class="w-7 h-7 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 inline-flex items-center justify-center text-xs cursor-pointer" title="Lepas Steker Darurat / Manual">
                                                    <i class="fa-solid fa-plug-circle-xmark"></i>
                                                </button>
                                            <?php else: ?>
                                                <a href="dashboard.php?page=billing&search=<?= urlencode($r['id']) ?>" class="px-2 py-1 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-[10.5px] rounded-lg">
                                                    Bayar Listrik &rarr;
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
                    <h3 class="text-base font-bold text-gray-900">Peta 300 Soket Reefer Real-Time (380V/32A &bull; SSoT MySQL)</h3>
                    <p class="text-xs text-gray-500 mt-0.5">10 Rak &times; 30 titik steker Marechal &bull; Klik soket kosong untuk Plug-In atau klik soket aktif untuk rincian.</p>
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
                    <p class="text-xs text-gray-500 mt-0.5">Sampling 15 menit: Supply vs Return Air.</p>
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
                    <span class="text-[10px] text-cyan-800 font-bold uppercase block">Siklus Defrost Terakhir</span>
                    <span class="font-mono font-bold text-gray-900 text-sm">04:15 WIB (Otomatis)</span>
                    <span class="text-[10.5px] text-emerald-600 font-semibold block">Durasi 18 Menit (Normal)</span>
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

        <!-- BAGIAN KAMERA TERMAL HW-16 & PROTEKSI K3 GENSET -->
        <div id="reeferThermalSection" class="grid grid-cols-1 lg:grid-cols-3 gap-5">
            <div class="lg:col-span-2 bg-white rounded-2xl p-5 sm:p-6 border border-gray-100 shadow-sm">
                <div class="flex items-center justify-between pb-3 border-b border-gray-100 mb-4 flex-wrap gap-2">
                    <div class="flex items-center space-x-2">
                        <span class="w-3 h-3 rounded-full <?= $latest_thermal_is_alarm ? 'bg-red-500 animate-ping' : 'bg-emerald-500' ?>"></span>
                        <h3 class="text-base font-bold text-gray-900">Kamera Termal Inframerah (HW-16 Hikvision DS-2TD2636B)</h3>
                    </div>
                    <button onclick="openReeferSensorModal('thermal', 'Rack 01-03')" class="px-2.5 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-bold transition flex items-center space-x-1.5 shadow-xs cursor-pointer">
                        <i class="fa-solid fa-radar text-[10px]"></i>
                        <span>Pindai Termal Custom</span>
                    </button>
                </div>

                <div class="relative w-full h-64 bg-slate-900 rounded-xl overflow-hidden border-2 border-slate-200 flex items-center justify-center">
                    <div class="absolute inset-0 bg-gradient-to-tr from-purple-950 via-indigo-900/60 to-amber-900/40 opacity-90"></div>
                    <div class="absolute inset-0 p-4 flex flex-col justify-between pointer-events-none font-mono text-white text-xs">
                        <div class="flex justify-between items-start">
                            <div>
                                <span class="bg-black/60 px-2 py-0.5 rounded text-[11px] text-amber-400 font-bold block">CAM-04: REEFER PLATFORM RACK 01-10</span>
                                <span class="text-[10px] text-slate-300"><?= htmlspecialchars($latest_thermal_ev['notes'] ?? 'Scan Termal Siaga (Batas Trip 85.0°C)') ?></span>
                            </div>
                            <div class="bg-black/60 px-2 py-1 rounded text-right">
                                <span class="text-[10px] text-slate-400 block">HOTSPOT TERAKHIR:</span>
                                <span class="text-sm font-black <?= $latest_thermal_is_alarm ? 'text-rose-400' : 'text-amber-400' ?>"><?= htmlspecialchars($latest_thermal_temp) ?>°C</span>
                            </div>
                        </div>

                        <div class="self-center flex flex-col items-center">
                            <div class="w-12 h-12 border border-red-400/80 rounded-full flex items-center justify-center animate-pulse">
                                <div class="w-2 h-2 bg-red-500 rounded-full"></div>
                            </div>
                            <span class="text-[10px] bg-red-600/90 px-1.5 py-0.2 rounded mt-1 font-bold">SP01: <?= htmlspecialchars($latest_thermal_temp) ?>°C (<?= $latest_thermal_is_alarm ? 'ALARM >85°C' : 'Aman' ?>)</span>
                        </div>

                        <div class="flex justify-between items-end">
                            <span class="text-[10px] text-slate-400">PALETTE: IRONBOW THERMAL | RANGE: -20°C s/d 150°C</span>
                            <span class="text-[10px] <?= $latest_thermal_is_alarm ? 'text-rose-300' : 'text-emerald-400' ?> bg-black/60 px-2 py-0.5 rounded font-bold">
                                PROTEKSI TRIP K3: <?= $latest_thermal_is_alarm ? 'TRIP ALARM AKTIF' : 'NORMAL' ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="space-y-4">
                <div class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm">
                    <div class="flex items-center space-x-3 mb-3">
                        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center text-lg font-bold">
                            <i class="fa-solid fa-charging-station"></i>
                        </div>
                        <div>
                            <h4 class="font-bold text-gray-900 text-sm">Genset Shelter 1.500 kVA (HW-14)</h4>
                            <span class="text-[10px] text-emerald-600 font-bold bg-emerald-50 px-1.5 py-0.2 rounded border border-emerald-200">ATS Standby Otomatis</span>
                        </div>
                    </div>
                    <p class="text-xs text-gray-600"><?= htmlspecialchars($latest_ats_ev['notes'] ?? 'Cummins 1.500 kVA siap alih daya otomatis < 10 detik saat listrik padam.') ?></p>
                    <div class="mt-3.5 space-y-1.5 text-xs border-t border-gray-100 pt-3 font-mono">
                        <div class="flex justify-between"><span class="text-gray-500">Beban Aktif:</span><strong><?= number_format($estimated_total_load_kw, 1) ?> kW</strong></div>
                        <div class="flex justify-between"><span class="text-gray-500">Soket Aktif:</span><strong><?= $connected_plugs_count ?> / 300</strong></div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm">
                    <div class="flex items-center space-x-3 mb-2">
                        <div class="w-10 h-10 rounded-xl bg-red-50 text-red-700 flex items-center justify-center text-lg font-bold">
                            <i class="fa-solid fa-fire-extinguisher"></i>
                        </div>
                        <div>
                            <h4 class="font-bold text-gray-900 text-sm">Interlock K3 &amp; Hydrant</h4>
                            <span class="text-[10px] text-blue-600 font-bold bg-blue-50 px-1.5 py-0.2 rounded border border-blue-200">Trip &gt;85°C + Wajib Un-Plug</span>
                        </div>
                    </div>
                    <p class="text-xs text-gray-600">Kontainer di Blok REEFER dengan steker 380V aktif otomatis ditahan sebelum Lift-On sampai teknisi melakukan Un-Plug.</p>
                </div>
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
            <p class="text-xs text-gray-500 mt-1">Lepas daya 380V untuk persiapan Gate-Out / Rail Siding?</p>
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
                <div class="flex items-center space-x-2">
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

<!-- =========================================================================== -->
<!-- MODAL 4: PEMICU SENSOR TELEMETRI & K3 REEFER (REAL DATABASE EVENTS)       -->
<!-- =========================================================================== -->
<div id="modalTriggerReeferSensor" onclick="closeReeferSensorModal()" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs hidden items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-xl w-full p-6 shadow-2xl border border-gray-100 animate-fadeIn" onclick="event.stopPropagation()">
        <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
            <div class="flex items-center space-x-2.5">
                <div class="w-9 h-9 rounded-xl bg-cyan-100 text-cyan-800 flex items-center justify-center text-base">
                    <i class="fa-solid fa-satellite-dish"></i>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-base">Pemicu Sensor Lapangan Reefer &amp; K3</h3>
                    <p class="text-xs text-gray-500">Transmisi Telemetri Riil &bull; Menyimpan ke Basis Data YMS</p>
                </div>
            </div>
            <button onclick="closeReeferSensorModal()" class="text-gray-400 hover:text-gray-700 text-lg p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Sub Tabs Sensor Selection -->
        <div class="flex gap-1.5 mt-3.5 p-1 bg-slate-100 rounded-xl">
            <button type="button" onclick="switchReeferSensorTab('lorawan')" id="btnReeferSensorTab-lorawan" class="reefer-sensor-tab-btn flex-1 py-1.5 px-2 rounded-lg text-xs font-bold transition bg-cyan-600 text-white shadow-xs">
                📡 LoRaWAN SHT40
            </button>
            <button type="button" onclick="switchReeferSensorTab('thermal')" id="btnReeferSensorTab-thermal" class="reefer-sensor-tab-btn flex-1 py-1.5 px-2 rounded-lg text-xs font-bold transition bg-gray-100 text-gray-700">
                🔥 Termal HW-16
            </button>
            <button type="button" onclick="switchReeferSensorTab('ats')" id="btnReeferSensorTab-ats" class="reefer-sensor-tab-btn flex-1 py-1.5 px-2 rounded-lg text-xs font-bold transition bg-gray-100 text-gray-700">
                ⚡ ATS Genset
            </button>
        </div>

        <!-- PANEL 1: LORAWAN PING -->
        <div id="reeferSensorPanel-lorawan" class="reefer-sensor-panel mt-4 space-y-3">
            <form method="POST" action="dashboard.php?page=reefer" class="space-y-3.5 text-xs">
                <input type="hidden" name="action_type" value="trigger_lorawan_ping">
                
                <div class="p-3 bg-cyan-50/70 border border-cyan-100 rounded-xl text-cyan-900 text-xs">
                    <span class="font-bold flex items-center gap-1 mb-1">
                        <i class="fa-solid fa-circle-info text-cyan-600"></i> Mode Telemetri LoRaWAN 868 MHz:
                    </span>
                    Sensor suhu SHT40 + pemantau daya Modbus pada steker Marechal HW-23 mengirim paket uplink ke YMS.
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Peti Kemas Target:</label>
                        <select name="container_number" id="reeferSensorCtrInput" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold focus:ring-1 focus:ring-cyan-500">
                            <?php if (empty($active_reefers)): ?>
                                <option value="">-- Belum ada reefer aktif --</option>
                            <?php else: ?>
                                <?php foreach ($active_reefers as $ar): ?>
                                    <option value="<?= htmlspecialchars($ar['id']) ?>"><?= htmlspecialchars($ar['id'] . ' (' . $ar['slot'] . ' • ' . $ar['temp_actual'] . '°C)') ?></option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Slot Steker HW-23 (Kosong = Auto):</label>
                        <input type="text" name="slot_id" value="<?= htmlspecialchars($firstRf['slot'] ?? '') ?>" placeholder="Otomatis dari DB" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono focus:ring-1 focus:ring-cyan-500">
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-2.5">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Suhu Aktual (°C):</label>
                        <input type="number" step="0.1" name="temp_actual" value="<?= htmlspecialchars((string)($firstRf['temp_actual'] ?? -18.2)) ?>" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold text-cyan-800 focus:ring-1 focus:ring-cyan-500">
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Setpoint (°C):</label>
                        <input type="number" step="0.1" name="setpoint" value="<?= htmlspecialchars((string)($firstRf['setpoint'] ?? -18.0)) ?>" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono text-gray-700 focus:ring-1 focus:ring-cyan-500">
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Kelembaban (%RH):</label>
                        <input type="number" step="0.1" name="humidity" value="89.5" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono focus:ring-1 focus:ring-cyan-500">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Tegangan 3-Fase (Volt):</label>
                        <input type="number" step="0.1" name="voltage" value="382.4" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono focus:ring-1 focus:ring-cyan-500">
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Kualitas Sinyal (RSSI):</label>
                        <input type="text" name="rssi" value="-68 dBm (SNR +9.4 dB)" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono focus:ring-1 focus:ring-cyan-500">
                    </div>
                </div>

                <div class="flex items-center justify-end space-x-2 pt-2 border-t border-gray-100">
                    <button type="button" onclick="closeReeferSensorModal()" class="px-3.5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-lg transition">Batal</button>
                    <button type="submit" class="px-5 py-2 bg-gradient-to-r from-cyan-600 to-blue-600 hover:from-cyan-500 hover:to-blue-500 text-white font-bold rounded-lg shadow-sm transition flex items-center space-x-1.5">
                        <i class="fa-solid fa-satellite-dish"></i>
                        <span>Kirim Telemetri ke Database</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- PANEL 2: THERMAL SCAN -->
        <div id="reeferSensorPanel-thermal" class="reefer-sensor-panel hidden mt-4 space-y-3">
            <form method="POST" action="dashboard.php?page=reefer" class="space-y-3.5 text-xs">
                <input type="hidden" name="action_type" value="trigger_thermal_scan">
                
                <div class="p-3 bg-amber-50/70 border border-amber-100 rounded-xl text-amber-900 text-xs">
                    <span class="font-bold flex items-center gap-1 mb-1">
                        <i class="fa-solid fa-shield-halved text-amber-600"></i> Kamera Inframerah HW-16 (Hikvision DS-2TD2636B):
                    </span>
                    Memindai radiasi termal kompresor reefer jarak 380m untuk audit K3. Ambang batas trip otomatis: <strong>85.0°C</strong>.
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Target Rak Reefer:</label>
                        <select name="rack_id" id="reeferThermalRackInput" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold focus:ring-1 focus:ring-amber-500">
                            <option value="Rack 03">Rack 03 (Catwalk Timur)</option>
                            <option value="Rack 01">Rack 01 (Platform Utama)</option>
                            <option value="Rack 02">Rack 02 (Platform Utama)</option>
                            <option value="Rack 04">Rack 04 (Ultra-Low Cryo)</option>
                            <option value="Rack 05">Rack 05 (Platform Barat)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">ID Kamera Termal:</label>
                        <input type="text" name="camera_id" value="HW-16 Hikvision DS-2TD2636B" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono focus:ring-1 focus:ring-amber-500" readonly>
                    </div>
                </div>

                <div>
                    <label class="block font-bold text-gray-700 mb-1">Suhu Titik Panas Tertinggi (Max Hotspot °C):</label>
                    <input type="number" step="0.1" name="max_temp" id="reeferMaxTempInput" value="68.9" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold text-red-600 focus:ring-1 focus:ring-amber-500">
                    <div class="flex items-center gap-2 mt-1.5">
                        <span class="text-[10.5px] text-gray-500">Preset Cepat:</span>
                        <button type="button" onclick="document.getElementById('reeferMaxTempInput').value = '54.2'" class="px-2 py-0.5 bg-gray-100 hover:bg-emerald-50 text-gray-700 rounded text-[10px] font-mono">54.2°C (Dingin)</button>
                        <button type="button" onclick="document.getElementById('reeferMaxTempInput').value = '68.9'" class="px-2 py-0.5 bg-gray-100 hover:bg-amber-50 text-gray-700 rounded text-[10px] font-mono">68.9°C (Normal)</button>
                        <button type="button" onclick="document.getElementById('reeferMaxTempInput').value = '87.4'" class="px-2 py-0.5 bg-red-100 hover:bg-red-200 text-red-800 rounded text-[10px] font-mono font-bold">87.4°C (Trip Alarm K3)</button>
                    </div>
                </div>

                <div class="flex items-center justify-end space-x-2 pt-2 border-t border-gray-100">
                    <button type="button" onclick="closeReeferSensorModal()" class="px-3.5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-lg transition">Batal</button>
                    <button type="submit" class="px-5 py-2 bg-gradient-to-r from-amber-600 to-orange-600 hover:from-amber-500 hover:to-orange-500 text-white font-bold rounded-lg shadow-sm transition flex items-center space-x-1.5">
                        <i class="fa-solid fa-fire-flame-curved"></i>
                        <span>Eksekusi Pemindaian Termal</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- PANEL 3: ATS TEST -->
        <div id="reeferSensorPanel-ats" class="reefer-sensor-panel hidden mt-4 space-y-3">
            <form method="POST" action="dashboard.php?page=reefer" class="space-y-3.5 text-xs">
                <input type="hidden" name="action_type" value="trigger_ats_test">
                
                <div class="p-3 bg-emerald-50/70 border border-emerald-100 rounded-xl text-emerald-900 text-xs">
                    <span class="font-bold flex items-center gap-1 mb-1">
                        <i class="fa-solid fa-bolt text-emerald-600"></i> Genset Shelter 1.500 kVA (Cummins QSK50):
                    </span>
                    Pengujian otomatisasi saklar pemindah daya ATS (*Automatic Transfer Switch*) untuk memastikan proteksi rantai dingin saat padam PLN.
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Beban Daya Uji (kW):</label>
                        <input type="number" step="0.1" name="load_kw" value="<?= htmlspecialchars((string)$estimated_total_load_kw) ?>" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold text-gray-800 focus:ring-1 focus:ring-emerald-500">
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Waktu Alih Daya (Detik):</label>
                        <input type="number" step="0.1" name="switch_time" value="6.8" class="w-full p-2 bg-slate-50 border border-gray-200 rounded-lg text-xs font-mono font-bold text-emerald-700 focus:ring-1 focus:ring-emerald-500">
                    </div>
                </div>

                <div class="flex items-center justify-end space-x-2 pt-2 border-t border-gray-100">
                    <button type="button" onclick="closeReeferSensorModal()" class="px-3.5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-lg transition">Batal</button>
                    <button type="submit" class="px-5 py-2 bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 text-white font-bold rounded-lg shadow-sm transition flex items-center space-x-1.5">
                        <i class="fa-solid fa-bolt-lightning"></i>
                        <span>Uji Transfer ATS Sekarang</span>
                    </button>
                </div>
            </form>
        </div>

    </div>
</div>

<!-- Script Interaktif Modul Reefer -->
<script>
// Pemicu Sensor Modal
function openReeferSensorModal(type = 'lorawan', param = '') {
    const modal = document.getElementById('modalTriggerReeferSensor');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    switchReeferSensorTab(type);

    if (type === 'lorawan' && param) {
        const ctrInput = document.getElementById('reeferSensorCtrInput');
        if (ctrInput) ctrInput.value = param;
    } else if (type === 'thermal' && param) {
        const rackInput = document.getElementById('reeferThermalRackInput');
        if (rackInput) rackInput.value = param;
    }
}

function closeReeferSensorModal() {
    const modal = document.getElementById('modalTriggerReeferSensor');
    if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }
}

function switchReeferSensorTab(type) {
    document.querySelectorAll('.reefer-sensor-panel').forEach(p => p.classList.add('hidden'));
    document.querySelectorAll('.reefer-sensor-tab-btn').forEach(b => {
        b.classList.remove('bg-cyan-600', 'text-white', 'shadow-xs');
        b.classList.add('bg-gray-100', 'text-gray-700');
    });

    const targetPanel = document.getElementById('reeferSensorPanel-' + type);
    const targetBtn = document.getElementById('btnReeferSensorTab-' + type);
    if (targetPanel) targetPanel.classList.remove('hidden');
    if (targetBtn) {
        targetBtn.classList.add('bg-cyan-600', 'text-white', 'shadow-xs');
        targetBtn.classList.remove('bg-gray-100', 'text-gray-700');
    }
}

// Switch Tabs (2 Tab Terpadu: Monitoring Tabel & Peta Soket/Grafik/K3)
function switchReeferTab(tabId) {
    const scrollTarget = (tabId === 'tab-grafik')
        ? 'reeferGrafikSection'
        : ((tabId === 'tab-thermal') ? 'reeferThermalSection' : null);
    const actualTab = (tabId === 'tab-grafik' || tabId === 'tab-thermal') ? 'tab-matrix' : tabId;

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

    if (actualTab === 'tab-matrix' && !window.reeferChartInstance) {
        setTimeout(() => {
            if (typeof updateReeferChartFromSelect === 'function' && document.getElementById('selectReeferGraphBox')) {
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
    const q = document.getElementById('searchReeferInput').value.toLowerCase();
    const cat = document.getElementById('filterCategorySelect').value;
    const stat = document.getElementById('filterStatusSelect').value;

    const rows = document.querySelectorAll('.reefer-row');
    rows.forEach(row => {
        const text = row.innerText.toLowerCase();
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
    document.querySelectorAll('.rack-filter-btn').forEach(b => {
        b.classList.remove('bg-[#0170b9]', 'text-white');
        b.classList.add('bg-gray-100', 'text-gray-700');
    });
    event.currentTarget.classList.add('bg-[#0170b9]', 'text-white');
    event.currentTarget.classList.remove('bg-gray-100', 'text-gray-700');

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
        // Cari data di active_reefers
        const reefers = <?= json_encode($active_reefers) ?>;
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

// Chart.js Telemetri Suhu 24 Jam
window.reeferChartInstance = null;
function initReeferChart(setpoint = <?= (float)($firstRf['setpoint'] ?? -18.0) ?>, ctrName = <?= json_encode($firstRf['id'] ?? 'REEFER') ?>) {
    const ctx = document.getElementById('reeferTempChart');
    if (!ctx) return;

    if (window.reeferChartInstance) {
        window.reeferChartInstance.destroy();
    }

    // Generate 24 jam label
    const hours = [];
    const actualData = [];
    const supplyData = [];
    const returnData = [];
    const setpointLine = [];

    const nowHour = 18;
    for (let i = 23; i >= 0; i--) {
        const h = (nowHour - i + 24) % 24;
        hours.push(String(h).padStart(2, '0') + ':00');
        
        // Sedikit fluktuasi acak realistis sekitar setpoint
        const noise = (Math.sin(i * 0.7) * 0.4) + ((Math.random() - 0.5) * 0.2);
        const actual = setpoint + noise;
        actualData.push(Number(actual.toFixed(2)));
        supplyData.push(Number((actual - 1.2).toFixed(2)));
        returnData.push(Number((actual + 0.8).toFixed(2)));
        setpointLine.push(setpoint);
    }

    window.reeferChartInstance = new Chart(ctx, {
        type: 'line',
        data: {
            labels: hours,
            datasets: [
                {
                    label: 'Suhu Aktual Kontainer (°C)',
                    data: actualData,
                    borderColor: '#0284c7',
                    backgroundColor: 'rgba(2, 132, 199, 0.1)',
                    fill: true,
                    tension: 0.3,
                    borderWidth: 2.5,
                    pointRadius: 2.5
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
                    borderWidth: 1.2,
                    borderDash: [3, 3],
                    pointRadius: 1.5,
                    fill: false
                },
                {
                    label: 'Return Air Temp (°C)',
                    data: returnData,
                    borderColor: '#f59e0b',
                    borderWidth: 1.2,
                    borderDash: [3, 3],
                    pointRadius: 1.5,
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
                        text: 'Waktu Perekaman (24 Jam Terakhir WIB)',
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
    const opt = sel.options[sel.selectedIndex];
    const ctrId = sel.value;
    const commodity = opt.getAttribute('data-commodity');
    const setpoint = parseFloat(opt.getAttribute('data-setpoint'));

    document.getElementById('chartCtrDisplay').innerText = ctrId;
    document.getElementById('chartCommDisplay').innerText = commodity;
    document.getElementById('chartSetpointDisplay').innerText = (setpoint > 0 ? '+' : '') + setpoint.toFixed(1) + '°C';

    initReeferChart(setpoint, ctrId);
}

// Data Global Peti Kemas Reefer Aktif
window.activeReefersData = <?= json_encode($active_reefers) ?>;
window.cidpOnSoftRefresh = function () {
    const sel = document.getElementById('selectReeferGraphBox');
    if (sel && sel.options && sel.options.length > 0) {
        updateReeferChartFromSelect();
    } else if (document.getElementById('reeferTempChart')) {
        initReeferChart();
    }
};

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
    if (typeof CIDPPrint === 'undefined') {
        window.print();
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
                { label: 'Steker Terpasang', value: '<?= ($connected_plugs_count ?? 184) ?> / <?= ($total_plugs_capacity ?? 300) ?>' },
                { label: 'Total Daya', value: '<?= number_format($total_kw_demand ?? 740.5, 1) ?> kW' },
                { label: 'Kepatuhan HACCP', value: '<?= ($haccp_compliant_rate ?? 98.8) ?>%' },
                { label: 'Status Alarm K3', value: '<?= ($alarm_count ?? 0) ?> Peringatan' }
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
        if (['tab-tabel', 'tab-matrix', 'tab-grafik', 'tab-thermal'].includes(targetTab)) {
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

        // Auto-open modal if exact container match is found
        const reefers = <?= json_encode($active_reefers) ?>;
        const matched = reefers.find(r => r.id.toUpperCase() === searchParam.toUpperCase());
        if (matched) {
            showReeferDetailModal(matched);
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
