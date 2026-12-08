<?php
/**
 * =============================================================================
 * KOMPONEN: PUSAT PENGECUALIAN OPERASIONAL (OPERATIONAL EXCEPTION CENTER)
 * Menyatukan: Customs Hold, Invoice Belum Lunas, Alarm Reefer,
 *             Antrean/Anomali Gate, dan Kegagalan Integrasi (DLQ/Odoo)
 * dalam satu daftar tindakan berprioritas.
 * =============================================================================
 */

$cidpExceptions = [];
$excCounts = ['KRITIS' => 0, 'TINGGI' => 0, 'SEDANG' => 0];

if (isset($pdo) && $pdo instanceof PDO) {
    // 0. Alarm Smart E-Seal Putus Kawat JT701 (KRITIS)
    try {
        $rows = $pdo->query("SELECT container_number, owner_company, seal_number, block, updated_at, gate_in_time FROM containers WHERE status <> 'gate_out' AND UPPER(COALESCE(seal_number,'')) LIKE 'TAMPER%' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $cidpExceptions[] = [
                'prio'     => 'KRITIS',
                'weight'   => 1,
                'category' => 'E-Seal Putus Kawat',
                'badgeCls' => 'bg-rose-100 text-rose-800 border-rose-200',
                'title'    => $r['container_number'] . ' (' . ($r['seal_number'] ?: 'TAMPER') . ')',
                'detail'   => 'Segel elektronik JT701 mendeteksi putus kawat / deviasi koridor • ' . ($r['owner_company'] ?: 'Karantina'),
                'time'     => $r['updated_at'] ?: ($r['gate_in_time'] ?: date('Y-m-d H:i:s')),
                'owner'    => 'Petugas Bea Cukai / K9',
                'action'   => '<a href="dashboard.php?page=customs#sectionEsealHardware" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-shield-off text-xs"></i> Tangani E-Seal</a>',
            ];
            $excCounts['KRITIS']++;
        }
    } catch (Throwable $e) {}

    // 1. Alarm Reefer (KRITIS — hanya unit aktif terbaru yang masih tercolok 380V)
    try {
        $rows = function_exists('cidp_get_latest_active_reefer_alerts')
            ? cidp_get_latest_active_reefer_alerts($pdo, 12)
            : [];
        foreach ($rows as $r) {
            $cidpExceptions[] = [
                'prio'     => 'KRITIS',
                'weight'   => 1,
                'category' => 'Alarm Reefer',
                'badgeCls' => 'bg-rose-100 text-rose-800 border-rose-200',
                'title'    => $r['container_number'] . ' (' . ($r['socket_id'] ?: 'Reefer') . ')',
                'detail'   => 'Suhu Aktual ' . number_format((float)$r['supply_temp_c'], 1) . '°C (Set ' . number_format((float)$r['set_temp_c'], 1) . '°C) • Status ' . $r['status'],
                'time'     => $r['created_at'] ?? date('Y-m-d H:i:s'),
                'owner'    => 'Operator Reefer / Yard',
                'action'   => '<a href="dashboard.php?page=reefer" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-temperature text-xs"></i> Atasi Alarm</a>',
            ];
            $excCounts['KRITIS']++;
        }
    } catch (Throwable $e) {}

    // 2. Anomali / Hold Pre-Gate (KRITIS)
    try {
        $rows = $pdo->query("SELECT id, pre_gate_code, truck_plate, container_number, anomaly_code, anomaly_title, eta, arrived_at FROM preadvice WHERE status = 'HOLD_ANOMALY' OR (anomaly_code IS NOT NULL AND anomaly_code <> '' AND COALESCE(resolution_status,'') NOT IN ('OVERRIDDEN_APPROVED','REJECTED')) ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $cidpExceptions[] = [
                'prio'     => 'KRITIS',
                'weight'   => 1,
                'category' => 'Interlock Gate',
                'badgeCls' => 'bg-rose-100 text-rose-800 border-rose-200',
                'title'    => ($r['truck_plate'] ?: '-') . ' • ' . ($r['container_number'] ?: $r['pre_gate_code']),
                'detail'   => ($r['anomaly_code'] ?: 'HOLD') . ': ' . ($r['anomaly_title'] ?: 'Truk tertahan di Pre-Gate'),
                'time'     => $r['arrived_at'] ?: ($r['eta'] ?: date('Y-m-d H:i:s')),
                'owner'    => 'Operator Gate',
                'action'   => '<a href="dashboard.php?page=integration" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-shield-exclamation text-xs"></i> Proses SOP</a>',
            ];
            $excCounts['KRITIS']++;
        }
    } catch (Throwable $e) {}

    // 3. Kegagalan Integrasi / DLQ & Odoo Sync (TINGGI)
    try {
        $rows = $pdo->query("SELECT id, event_id, event_type, source_device, container_number, reason, status, created_at FROM integration_dlq WHERE status IN ('QUARANTINED','BUFFERED') ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $human = function_exists('cidp_humanize_integration_error') ? cidp_humanize_integration_error((string)$r['reason']) : (string)$r['reason'];
            $did = (int)$r['id'];
            $cidpExceptions[] = [
                'prio'     => 'TINGGI',
                'weight'   => 2,
                'category' => 'Kegagalan Integrasi',
                'badgeCls' => 'bg-amber-100 text-amber-900 border-amber-300',
                'title'    => ($r['event_type'] ?: 'API_EVENT') . ' (' . ($r['source_device'] ?: 'EDGE') . ')',
                'detail'   => mb_strimwidth($human, 0, 95, '...'),
                'time'     => $r['created_at'] ?? date('Y-m-d H:i:s'),
                'owner'    => 'Tim Integrasi / ERP',
                'action'   => '<div class="cidp-cell-actions inline-flex items-center justify-end gap-1 whitespace-nowrap" data-align="right"><button type="button" onclick="cidpRetryDlqFromCenter(' . $did . ', this)" class="px-2.5 py-1 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[10.5px] font-bold inline-flex items-center gap-1 cursor-pointer whitespace-nowrap"><i class="ti ti-refresh text-xs"></i> Coba Ulang</button><a href="dashboard.php?page=integration" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold whitespace-nowrap">Detail</a></div>',
            ];
            $excCounts['TINGGI']++;
        }
    } catch (Throwable $e) {}

    // 4. Customs Hold (TINGGI)
    try {
        $rows = $pdo->query("SELECT container_number, owner_company, block, bay, `row`, tier, customs_status, customs_lane, updated_at, gate_in_time FROM containers WHERE status IN ('in_yard','in_transit','on_rail') AND customs_status <> 'SPPB_CLEARED' ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $cidpExceptions[] = [
                'prio'     => 'TINGGI',
                'weight'   => 2,
                'category' => 'Customs Hold',
                'badgeCls' => 'bg-purple-100 text-purple-800 border-purple-200',
                'title'    => $r['container_number'] . ' (' . ($r['owner_company'] ?: '-') . ')',
                'detail'   => 'Status: ' . $r['customs_status'] . ' • Kanal ' . ($r['customs_lane'] ?: 'PENDING') . ' • Blok ' . ($r['block'] ?: '-'),
                'time'     => $r['updated_at'] ?: ($r['gate_in_time'] ?: date('Y-m-d H:i:s')),
                'owner'    => 'Petugas Bea Cukai / Customs',
                'action'   => '<a href="dashboard.php?page=customs" class="px-2.5 py-1 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-shield-check text-xs"></i> Rilis SPPB</a>',
            ];
            $excCounts['TINGGI']++;
        }
    } catch (Throwable $e) {}

    // 5. Invoice Belum Lunas (TINGGI jika OVERDUE / SEDANG jika PENDING)
    try {
        $rows = $pdo->query("SELECT invoice_number, container_number, customer_name, total_amount, payment_status, created_at FROM billing_invoices WHERE payment_status <> 'PAID' ORDER BY (payment_status='OVERDUE') DESC, id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $isOver = strtoupper((string)$r['payment_status']) === 'OVERDUE';
            $prio = $isOver ? 'TINGGI' : 'SEDANG';
            $cidpExceptions[] = [
                'prio'     => $prio,
                'weight'   => $isOver ? 2 : 3,
                'category' => 'Tagihan Belum Lunas',
                'badgeCls' => $isOver ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-sky-100 text-sky-800 border-sky-200',
                'title'    => $r['invoice_number'] . ' • ' . ($r['container_number'] ?: '-'),
                'detail'   => ($r['customer_name'] ?: '-') . ' • Rp ' . number_format((float)$r['total_amount'], 0, ',', '.') . ' (' . $r['payment_status'] . ')',
                'time'     => $r['created_at'] ?? date('Y-m-d H:i:s'),
                'owner'    => 'Staf Billing / Kasir ERP',
                'action'   => '<a href="dashboard.php?page=billing" class="px-2.5 py-1 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-receipt text-xs"></i> Lunasi Faktur</a>',
            ];
            $excCounts[$prio]++;
        }
    } catch (Throwable $e) {}

    // 6. Antrean Truk di Gate (SEDANG — bedakan antre masuk vs siap Gate-Out)
    try {
        $readyOutMap = [];
        if (function_exists('cidp_fetch_ready_gate_out_trucks')) {
            foreach (cidp_fetch_ready_gate_out_trucks($pdo, 100) as $__ro) {
                $readyOutMap[(int)$__ro['id']] = true;
            }
        }
        $rows = $pdo->query("SELECT id, license_plate, company, container_number, destination, gate_lane, gate_out_lane, status, gate_in_time FROM trucks WHERE status IN ('at_gate','queuing') ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $isRoExc = !empty($readyOutMap[(int)$r['id']]);
            $refBox  = function_exists('cidp_extract_truck_ref_container') ? cidp_extract_truck_ref_container($r) : (string)($r['container_number'] ?? '');
            $cidpExceptions[] = [
                'prio'     => 'SEDANG',
                'weight'   => 3,
                'category' => $isRoExc ? 'Siap Gate-Out' : 'Antrean Gate',
                'badgeCls' => $isRoExc ? 'bg-emerald-100 text-emerald-800 border-emerald-200' : 'bg-slate-100 text-slate-700 border-slate-300',
                'title'    => ($r['license_plate'] ?: '-') . ($refBox !== '' ? ' (' . $refBox . ')' : ''),
                'detail'   => $isRoExc
                    ? ('Tahap 4/5 Siap Gate-Out di ' . ($r['gate_out_lane'] ?: 'Plaza Gate-Out'))
                    : ('Status: ' . strtoupper((string)$r['status']) . ' di ' . ($r['gate_lane'] ?: 'Gate In')),
                'time'     => $r['gate_in_time'] ?: date('Y-m-d H:i:s'),
                'owner'    => 'Operator Gate',
                'action'   => '<a href="' . ($isRoExc ? 'dashboard.php?page=gate&focus=out#gateTriggerSection' : 'dashboard.php?page=gate') . '" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-bold inline-flex items-center gap-1"><i class="ti ti-barrier-block text-xs"></i> ' . ($isRoExc ? 'Rilis Gate-Out' : 'Proses Gate') . '</a>',
            ];
            $excCounts['SEDANG']++;
        }
    } catch (Throwable $e) {}

    usort($cidpExceptions, function ($a, $b) {
        if ($a['weight'] !== $b['weight']) return $a['weight'] <=> $b['weight'];
        return strcmp((string)$b['time'], (string)$a['time']);
    });
}
$totalExceptions = count($cidpExceptions);
?>

<div class="bg-white rounded-2xl border border-slate-200 p-4 space-y-3" id="operationalExceptionCenter">
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 border-b border-slate-100 pb-3">
        <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-xl <?= $totalExceptions > 0 ? 'bg-rose-50 text-rose-600 border-rose-200' : 'bg-emerald-50 text-emerald-600 border-emerald-200' ?> border flex items-center justify-center shrink-0">
                <i class="ti ti-urgent text-lg"></i>
            </div>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Pusat Pengecualian Operasional</h2>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold <?= $totalExceptions > 0 ? 'bg-rose-600 text-white' : 'bg-emerald-100 text-emerald-800' ?>">
                        <?= $totalExceptions ?> Item Aktif
                    </span>
                </div>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-bold shrink-0">
            <span class="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200">Kritis: <?= $excCounts['KRITIS'] ?></span>
            <span class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200">Tinggi: <?= $excCounts['TINGGI'] ?></span>
            <span class="px-2.5 py-1 rounded-lg bg-sky-50 text-sky-700 border border-sky-200">Sedang: <?= $excCounts['SEDANG'] ?></span>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs" id="exceptionCenterTable" data-cidp-grid="1" data-grid-limit="6">
            <thead>
                <tr class="bg-slate-50 text-slate-500 uppercase text-[10px] font-extrabold border-b border-slate-200">
                    <th class="py-2 px-2.5 text-center w-10">No</th>
                    <th class="py-2 px-2.5">Prioritas</th>
                    <th class="py-2 px-3">Kategori &amp; Masalah</th>
                    <th class="py-2 px-3 whitespace-nowrap">Waktu (WIB)</th>
                    <th class="py-2 px-3">Pemilik Tugas</th>
                    <th class="py-2 px-3 text-right whitespace-nowrap">Penyelesaian</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if (empty($cidpExceptions)): ?>
                    <tr data-empty-row>
                        <td colspan="6" class="py-6 text-center text-emerald-700 font-bold">
                            <i class="ti ti-circle-check text-base mr-1"></i> Seluruh operasional bersih — tidak ada pengecualian atau masalah tertunda.
                        </td>
                    </tr>
                <?php else: foreach ($cidpExceptions as $idx => $ex):
                    $pBadge = $ex['prio'] === 'KRITIS'
                        ? 'bg-rose-600 text-white'
                        : ($ex['prio'] === 'TINGGI' ? 'bg-amber-500 text-white' : 'bg-slate-700 text-white');
                ?>
                    <tr class="hover:bg-slate-50/80">
                        <td class="py-2 px-2.5 text-center font-mono text-slate-400" data-row-num><?= $idx + 1 ?></td>
                        <td class="py-2 px-2.5 whitespace-nowrap">
                            <span class="px-2 py-0.5 rounded-full text-[9.5px] font-extrabold <?= $pBadge ?>"><?= $ex['prio'] ?></span>
                        </td>
                        <td class="py-2 px-3">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="px-1.5 py-0.5 rounded text-[9.5px] font-bold border <?= $ex['badgeCls'] ?>"><?= htmlspecialchars($ex['category']) ?></span>
                                <span class="font-mono font-bold text-slate-900"><?= htmlspecialchars($ex['title']) ?></span>
                            </div>
                            <div class="text-[11px] text-slate-600 mt-0.5"><?= htmlspecialchars($ex['detail']) ?></div>
                        </td>
                        <td class="py-2 px-3 font-mono text-[10.5px] text-slate-500 whitespace-nowrap"><?= date('d/m H:i', strtotime((string)$ex['time'])) ?> WIB</td>
                        <td class="py-2 px-3 font-semibold text-slate-700 whitespace-nowrap"><?= htmlspecialchars($ex['owner']) ?></td>
                        <td class="py-2 px-3 text-right whitespace-nowrap"><?= $ex['action'] ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
window.cidpRetryDlqFromCenter = async function(dlqId, btn) {
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="ti ti-loader-2 animate-spin text-xs"></i> Proses...';
    }
    try {
        const res = await fetch('api/demo_control.php?action=dlq_retry&id=' + encodeURIComponent(dlqId));
        const d = await res.json();
        if (window.cidpToast) {
            cidpToast(d.success ? 'Retry Berhasil' : 'Retry Belum Berhasil', d.message || '-', d.success ? 'success' : 'warning');
        }
        if (d.success && typeof window.cidpSoftRefreshContent === 'function') {
            window.cidpSoftRefreshContent(window.location.href);
        } else if (d.success) {
            window.location.reload();
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Kesalahan Jaringan', e.message, 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="ti ti-refresh text-xs"></i> Coba Ulang';
        }
    }
};
</script>
