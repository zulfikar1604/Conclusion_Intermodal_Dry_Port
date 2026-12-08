<?php
// =============================================================================
// MODUL: KEPABEANAN & BEA CUKAI — INTEGRASI CEISA 4.0 (1 LAYAR RINGKAS)
// File: pages/customs.php
// Fokus: Evaluasi Risiko CEISA 4.0, Scan X-Ray 6 MeV (HW #19), Behandle LHP,
//        Rilis D/O, dan Hardware Smart GPS E-Seal JT701 (HW #26)
// =============================================================================

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/../api/preadvice_helper.php';
require_once __DIR__ . '/../api/dryport_flow_engine.php';
require_once __DIR__ . '/../api/twin_state_helper.php';
if (isset($pdo) && $pdo instanceof PDO) {
    ensure_integration_schema($pdo);
}

// Handle Fallback Form POST jika ada request non-AJAX
$customs_alert = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['customs_action'])) {
    $c_action = $_POST['customs_action'];
    $ctr_num  = strtoupper(trim((string)($_POST['container_number'] ?? '')));
    $officer  = trim((string)($_POST['officer_name'] ?? 'Hanggar DJBC CIDP'));
    $notes    = trim((string)($_POST['customs_notes'] ?? ''));

    if ($ctr_num !== '' && isset($pdo) && $pdo instanceof PDO) {
        try {
            if ($c_action === 'release_sppb') {
                $dec = cidp_apply_ceisa_risk_decision($pdo, $ctr_num, ['issue_green_clearance' => true, 'officer' => $officer]);
                cidp_invalidate_live_twin_cache();
                if (($dec['lane'] ?? 'GREEN') === 'RED') {
                    $customs_alert = [
                        'type'  => 'warning',
                        'title' => 'SPJM Terbit: Kontainer Masuk Jalur Merah (Skor ' . ($dec['score'] ?? 75) . '/100)',
                        'msg'   => "Kontainer <strong>{$ctr_num}</strong> ditetapkan <strong>Jalur Merah</strong>. Work Order Blok E: <strong>" . ($dec['wo_number'] ?? '-') . "</strong>."
                    ];
                } else {
                    $customs_alert = [
                        'type'  => 'success',
                        'title' => 'SPPB Terbit (Jalur Hijau CEISA 4.0)',
                        'msg'   => "Kontainer <strong>{$ctr_num}</strong> lolos evaluasi CEISA 4.0 (" . ($dec['clearance_no'] ?? '-') . "). <a href='dashboard.php?page=billing&search=" . urlencode($ctr_num) . "' class='underline font-extrabold ml-1'>Lanjut ke Billing &rarr;</a>"
                    ];
                }
            } elseif ($c_action === 'hold_red_lane') {
                $dec = cidp_apply_ceisa_risk_decision($pdo, $ctr_num, [
                    'nhi_reason' => $notes !== '' ? $notes : 'Nota Hasil Intelijen (NHI) P2 DJBC',
                    'officer'    => $officer
                ]);
                cidp_invalidate_live_twin_cache();
                $customs_alert = [
                    'type'  => 'warning',
                    'title' => 'Penahanan NHI P2 (Jalur Merah & WO Behandle)',
                    'msg'   => "Kontainer <strong>{$ctr_num}</strong> ditahan ke <strong>Jalur Merah</strong>. Work Order Blok E: <strong>" . ($dec['wo_number'] ?? '-') . "</strong>."
                ];
            }
        } catch (Exception $e) {
            $customs_alert = ['type' => 'error', 'title' => 'Gagal Pembaruan Pabean', 'msg' => htmlspecialchars($e->getMessage())];
        }
    }
}

// Query Real-Time Dokumen Kepabeanan & Status Behandle dari MySQL SSoT
$customs_docs       = [];
$red_behandle_rows  = [];
$recent_xray_logs   = [];
$cdMap              = [];
$woMap              = [];
$esealEvMap         = [];

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $stCd = $pdo->query("SELECT * FROM customs_docs ORDER BY id DESC");
        while ($cdr = $stCd->fetch(PDO::FETCH_ASSOC)) {
            $cKey = strtoupper((string)$cdr['container_number']);
            if (!isset($cdMap[$cKey])) {
                $cdMap[$cKey] = $cdr;
            }
        }
        $stWo = $pdo->query("SELECT container_number, wo_number FROM work_orders WHERE wo_type = 'MOVE_TO_INSPECTION' AND status IN ('QUEUED','IN_PROGRESS') ORDER BY id DESC");
        while ($wor = $stWo->fetch(PDO::FETCH_ASSOC)) {
            $woMap[strtoupper((string)$wor['container_number'])] = $wor['wo_number'];
        }
        $stEvEs = $pdo->query("SELECT container_number, event_type, notes, created_at FROM yard_events WHERE event_type IN ('ESEAL_TAMPER_ALARM','ESEAL_OK','ESEAL_UNLOCKED','ESEAL_LOCKED') ORDER BY id DESC LIMIT 120");
        while ($evEs = $stEvEs->fetch(PDO::FETCH_ASSOC)) {
            $cKey = strtoupper((string)($evEs['container_number'] ?? ''));
            if ($cKey !== '' && !isset($esealEvMap[$cKey])) {
                $esealEvMap[$cKey] = $evEs;
            }
        }

        $stmtSync = $pdo->query("SELECT c.*, d.valid_until AS do_exp_date, d.status AS do_tbl_status
            FROM containers c
            LEFT JOIN delivery_orders d ON d.container_number = c.container_number
            WHERE c.load_status = 'FULL' AND c.status IN ('in_yard','in_transit','on_rail')
            ORDER BY (UPPER(COALESCE(c.seal_number,'')) LIKE 'TAMPER%') DESC, (c.customs_status = 'RED_LANE_CHECK' OR c.customs_lane = 'RED') DESC, (c.lifecycle_state = 'HOLD') DESC, c.id DESC
            LIMIT 40");

        $idxDoc = 1;
        while ($r = $stmtSync->fetch(PDO::FETCH_ASSOC)) {
            $cnKey     = strtoupper((string)$r['container_number']);
            $cdRow     = $cdMap[$cnKey] ?? null;
            $pendWo    = $woMap[$cnKey] ?? '';
            $cStat     = $r['customs_status'] ?? 'PENDING';
            $isExp     = (($r['flow_direction'] ?? '') === 'EXPORT_FULL');
            $isCleared = ($cStat === 'SPPB_CLEARED' || $cStat === 'NPE_ISSUED');
            $isRed     = (($cStat === 'RED_LANE_CHECK' || $cStat === 'DOC_HOLD' || ($r['customs_lane'] ?? '') === 'RED') && !$isCleared);

            $riskEval = function_exists('cidp_evaluate_ceisa_risk')
                ? cidp_evaluate_ceisa_risk($pdo, $cnKey, ['disable_random' => $isCleared])
                : ['score' => ($isRed ? 78 : 12), 'profile_tier' => 'AEO / MITA Pabean', 'summary_reason' => 'Validasi Manifest CEISA 4.0', 'reasons' => ['Manifest Sesuai']];

            $riskScore = $isRed ? max(55, (int)$riskEval['score']) : (int)$riskEval['score'];
            $alasanTxt = !empty($cdRow['inspection_notes']) ? $cdRow['inspection_notes'] : ($riskEval['summary_reason'] ?? 'Manifest Sesuai');

            $sppbErrs = function_exists('cidp_get_unresolved_container_errors')
                ? cidp_get_unresolved_container_errors($pdo, $cnKey, ['check_customs_hold' => false])
                : [];
            $doErrs = function_exists('cidp_get_unresolved_container_errors')
                ? cidp_get_unresolved_container_errors($pdo, $cnKey, ['check_customs_hold' => true, 'check_customs_wo' => true])
                : [];

            $cifUsd = 45000 + (((int)$r['id'] % 7) * 12500);
            $cifIdr = $cifUsd * 15800;
            $bm     = round($cifIdr * 0.05);
            $ppn    = round(($cifIdr + $bm) * 0.11);
            $pph    = round(($cifIdr + $bm) * 0.025);

            $docItem = [
                'id'             => $idxDoc,
                'no_aju'         => '000020-001234-' . date('Ymd') . '-' . str_pad((string)$idxDoc, 6, '0', STR_PAD_LEFT),
                'no_daftar'      => $cdRow['doc_number'] ?? (str_pad((string)(42800 + (int)$r['id']), 6, '0', STR_PAD_LEFT) . '/KPU.01/2026'),
                'tgl_daftar'     => !empty($r['gate_in_time']) ? $r['gate_in_time'] : ($r['created_at'] ?? date('Y-m-d H:i')),
                'jenis_dok'      => $isExp ? 'PEB (BC 3.0)' : ($cStat === 'BC23_TRANSIT' ? 'BC 2.3 (PLP/TPB)' : 'PIB (BC 2.0)'),
                'clr_label'      => $isExp ? 'NPE' : 'SPPB',
                'is_exp'         => $isExp,
                'importir'       => $r['consignee_shipper'] ?: ($r['owner_company'] ?? 'Importir Terdaftar CIDP'),
                'npwp'           => '01.000.' . str_pad((string)((int)$r['id'] % 999), 3, '0', STR_PAD_LEFT) . '.8-054.000',
                'kategori_mitra' => $riskEval['profile_tier'] ?? ($isRed ? 'Importir Umum (Risiko Tinggi)' : 'AEO / MITA Pabean'),
                'no_kontainer'   => $cnKey,
                'ukuran'         => strpos((string)($r['size_type'] ?? ''), '20') !== false ? "20' GP" : "40' HC",
                'tipe_box'       => strtoupper((string)($r['cargo_type'] ?? 'DRY')) === 'REEFER' ? 'Reefer' : (strtoupper((string)($r['cargo_type'] ?? '')) === 'DG' ? 'Hazmat DG' : 'Dry Box'),
                'hs_code'        => strtoupper((string)($r['cargo_type'] ?? '')) === 'DG' ? '2905.11.00' : '8708.99.80',
                'uraian_barang'  => 'Kargo ' . ($r['size_type'] ?? '40FT') . ' — ' . ($r['consignee_shipper'] ?: ($r['owner_company'] ?? 'CIDP')),
                'negara_asal'    => $isExp ? 'Indonesia (CIDP)' : 'Singapura / Pelabuhan Priok',
                'cif_usd'        => $cifUsd,
                'cif_idr'        => $cifIdr,
                'total_pungutan' => $bm + $ppn + $pph,
                'ntpn'           => $isCleared ? strtoupper(substr(md5($cnKey), 0, 14)) : '-',
                'jalur'          => $isRed ? 'MERAH' : 'HIJAU',
                'is_cleared'     => $isCleared,
                'is_red'         => $isRed,
                'risk_score'     => $riskScore,
                'pending_wo'     => $pendWo,
                'status'         => $isCleared ? 'SPPB_TERBIT' : ($isRed ? 'DALAM_BEHANDLE' : 'PROSES_VERIFIKASI'),
                'alasan_jalur'   => $alasanTxt,
                'no_sppb'        => $isCleared ? ($r['sppb_npe_no'] ?: ($cdRow['clearance_number'] ?? ('SPPB-' . str_pad((string)(42800 + (int)$r['id']), 6, '0', STR_PAD_LEFT) . '/KPU.01/2026'))) : '-',
                'tgl_sppb'       => $isCleared ? (!empty($cdRow['cleared_at']) ? date('d/m H:i:s', strtotime($cdRow['cleared_at'])) . ' WIB' : (!empty($r['gate_in_time']) ? date('d/m H:i:s', strtotime($r['gate_in_time'])) . ' WIB' : date('d/m H:i:s') . ' WIB')) : '-',
                'do_ok'          => (($r['do_status'] ?? 'PENDING') === 'RELEASED'),
                'do_number'      => $r['do_number'] ?: 'DO-PENDING',
                'do_status'      => $r['do_status'] ?: 'PENDING',
                'do_valid_until' => $r['do_valid_until'] ?: '',
                'lifecycle_state'=> $r['lifecycle_state'] ?: 'HOLD',
                'hold_flags'     => $r['hold_flags'] ?: '',
                'sppb_errs'      => $sppbErrs,
                'do_errs'        => $doErrs,
                'e_seal_id'      => (static function () use ($r): string {
                    $rawS = trim((string)($r['seal_number'] ?? ''));
                    $cleanS = preg_replace('/^(TAMPER|UNLOCKED)-/i', '', $rawS);
                    return (stripos($cleanS, 'JT701') !== false || $cleanS !== '') ? $cleanS : ('JT701-ID-' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT));
                })(),
                'e_seal_status'  => (static function () use ($r): string {
                    $rawS = strtoupper(trim((string)($r['seal_number'] ?? '')));
                    if (strpos($rawS, 'TAMPER') === 0) return 'TAMPER_ALARM';
                    if (strpos($rawS, 'UNLOCKED') === 0) return 'UNLOCKED';
                    return 'LOCKED_GPS';
                })(),
                'e_seal_ping_at' => $esealEvMap[$cnKey]['created_at'] ?? (!empty($r['gate_in_time']) ? $r['gate_in_time'] : ($r['created_at'] ?? null)),
                'e_seal_notes'   => $esealEvMap[$cnKey]['notes'] ?? '',
                'block'          => $r['block'] ?: '-',
                'lokasi_yard'    => 'Blok ' . ($r['block'] ?: 'A') . '-B' . str_pad((string)($r['bay'] ?: 1), 2, '0', STR_PAD_LEFT) . '-R' . str_pad((string)($r['row'] ?: 1), 2, '0', STR_PAD_LEFT) . '-T' . ($r['tier'] ?: 1),
                'behandle_bay'   => (strtoupper((string)($r['block'] ?? '')) === 'E') ? ('Bay 0' . max(1, min(4, (int)($r['bay'] ?? 1)))) : 'Menunggu Relokasi Blok E',
                'iso_valid'      => !function_exists('iso6346_valid') || iso6346_valid($cnKey),
            ];

            $customs_docs[] = $docItem;
            if ($isRed) {
                $red_behandle_rows[] = $docItem;
            }
            $idxDoc++;
        }

        $recent_xray_logs = $pdo->query("SELECT container_number, notes, created_at FROM yard_events WHERE event_type = 'XRAY_SCAN_6MEV' ORDER BY id DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

$total_docs     = count($customs_docs);
$count_hijau    = 0;
$count_merah    = 0;
$count_sppb     = 0;
$count_do_ready = 0;

foreach ($customs_docs as $d) {
    if ($d['is_red']) $count_merah++;
    else $count_hijau++;
    if ($d['is_cleared']) $count_sppb++;
    if (!$d['is_exp'] && $d['do_ok']) $count_do_ready++;
}

// Kandidat untuk dropdown Gantry X-Ray: prioritaskan yang valid ISO & MERAH atau belum SPPB
$xray_candidates = array_values(array_filter($customs_docs, fn($x) => !empty($x['iso_valid'])));
if (empty($xray_candidates)) {
    $xray_candidates = $customs_docs;
}
usort($xray_candidates, function ($a, $b) {
    $pa = ($a['is_red'] ? 0 : ($a['is_cleared'] ? 2 : 1));
    $pb = ($b['is_red'] ? 0 : ($b['is_cleared'] ? 2 : 1));
    return $pa <=> $pb;
});
$eseal_candidates = $xray_candidates;
if (count($eseal_candidates) < 6 && isset($pdo) && $pdo instanceof PDO) {
    try {
        $existingEsCn = array_flip(array_map(fn($x) => $x['no_kontainer'], $eseal_candidates));
        $stPreEseal = $pdo->query("SELECT id, container_number, customs_status, seal_number, owner_company, created_at FROM containers WHERE load_status = 'FULL' ORDER BY (UPPER(COALESCE(seal_number,'')) LIKE 'TAMPER%') DESC, (status IN ('in_yard','in_transit','on_rail')) DESC, id ASC LIMIT 12");
        foreach ($stPreEseal->fetchAll(PDO::FETCH_ASSOC) as $erow) {
            $cnEs = strtoupper((string)$erow['container_number']);
            if (isset($existingEsCn[$cnEs])) continue;
            $rawS = trim((string)($erow['seal_number'] ?? ''));
            $cleanS = preg_replace('/^(TAMPER|UNLOCKED)-/i', '', $rawS) ?: ('JT701-' . substr($cnEs, -4));
            $esSt = (stripos($rawS, 'TAMPER') === 0) ? 'TAMPER_ALARM' : ((stripos($rawS, 'UNLOCKED') === 0) ? 'UNLOCKED' : 'LOCKED_GPS');
            $esCustom = strtoupper((string)($erow['customs_status'] ?? 'PENDING'));
            $eseal_candidates[] = [
                'no_kontainer'   => $cnEs,
                'jalur'          => 'CORRIDOR',
                'is_cleared'     => in_array($esCustom, ['SPPB_CLEARED', 'NPE_ISSUED'], true),
                'e_seal_id'      => $cleanS,
                'e_seal_status'  => $esSt,
                'e_seal_ping_at' => $esealEvMap[$cnEs]['created_at'] ?? ($erow['created_at'] ?? null),
                'e_seal_notes'   => $esealEvMap[$cnEs]['notes'] ?? '',
                'corridor_pre'   => true,
            ];
            if (count($eseal_candidates) >= 6) break;
        }
    } catch (Throwable $e) {}
}
usort($eseal_candidates, function ($a, $b) {
    $rank = ['TAMPER_ALARM' => 0, 'LOCKED_GPS' => 1, 'UNLOCKED' => 2];
    return ($rank[$a['e_seal_status'] ?? 'LOCKED_GPS'] ?? 1) <=> ($rank[$b['e_seal_status'] ?? 'LOCKED_GPS'] ?? 1);
});
$defaultXrayItem = $xray_candidates[0] ?? ($eseal_candidates[0] ?? null);
$defaultXrayCtr  = $defaultXrayItem['no_kontainer'] ?? '';
$latestXray      = $recent_xray_logs[0] ?? null;
?>

<?php if ($customs_alert): ?>
<div class="mb-3 p-3.5 rounded-xl border flex items-start gap-3 animate-fadeIn <?= $customs_alert['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-950' : ($customs_alert['type'] === 'warning' ? 'bg-amber-50 border-amber-200 text-amber-950' : 'bg-rose-50 border-rose-200 text-rose-950') ?>">
    <i class="fa-solid <?= $customs_alert['type'] === 'success' ? 'fa-circle-check text-emerald-600' : 'fa-triangle-exclamation text-amber-600' ?> text-base mt-0.5"></i>
    <div class="flex-1 text-xs">
        <div class="font-extrabold"><?= $customs_alert['title'] ?></div>
        <div class="mt-0.5"><?= $customs_alert['msg'] ?></div>
    </div>
    <button type="button" onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
</div>
<?php endif; ?>

<div class="space-y-4 animate-fadeIn pb-12">

    <!-- HEADER RINGKAS KEPABEANAN -->
    <div class="bg-white rounded-xl px-4 py-3 shadow-2xs border border-slate-200/90 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
        <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-orange-50 border border-orange-200 text-orange-600 flex items-center justify-center text-base shrink-0">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-sm sm:text-base font-extrabold text-slate-900">Bea Cukai CEISA 4.0 &amp; Rilis D/O</h1>
                    <span class="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">KPPBC Cikarang</span>
                </div>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 text-xs shrink-0">
            <button type="button" onclick="runBatchCeisaRisk(this)" class="px-3 py-1.5 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold cursor-pointer flex items-center gap-1.5 shadow-2xs">
                <i class="fa-solid fa-wand-magic-sparkles text-amber-300"></i>
                <span>Analisis Risiko Semua (CEISA)</span>
            </button>
            <a href="dashboard.php?page=billing" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold flex items-center gap-1">
                <span>Tahap 6: Billing &rarr;</span>
            </a>
        </div>
    </div>

    <!-- 4 KARTU KPI RINGKAS -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
        <div class="bg-white rounded-xl p-3 border border-slate-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-400">Kontainer Isi Aktif</div>
                <div class="text-lg font-black text-slate-900 mt-0.5"><?= $total_docs ?> <span class="text-xs font-bold text-slate-500">Box</span></div>
                <div class="text-[10px] text-slate-500">Terhubung CEISA 4.0</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-sm"><i class="fa-solid fa-file-shield"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-emerald-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-emerald-700">Jalur Hijau / SPPB Rilis</div>
                <div class="text-lg font-black text-emerald-700 mt-0.5"><?= $count_sppb ?> <span class="text-xs font-bold">/ <?= $total_docs ?></span></div>
                <div class="text-[10px] text-slate-500">Bebas periksa fisik</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-sm"><i class="fa-solid fa-circle-check"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border <?= $count_merah > 0 ? 'border-rose-300 bg-rose-50/20' : 'border-slate-200' ?> shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-rose-700">Jalur Merah (X-Ray / LHP)</div>
                <div class="text-lg font-black text-rose-700 mt-0.5"><?= $count_merah ?> <span class="text-xs font-bold">Box</span></div>
                <div class="text-[10px] text-slate-500">Periksa Blok E / Gantry X-Ray</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-rose-100 text-rose-700 flex items-center justify-center text-sm"><i class="fa-solid fa-radiation"></i></div>
        </div>

        <div class="bg-white rounded-xl p-3 border border-indigo-200 shadow-2xs flex items-center justify-between">
            <div>
                <div class="text-[10px] font-bold uppercase text-indigo-700">e-D/O Shipping Line Rilis</div>
                <div class="text-lg font-black text-indigo-700 mt-0.5"><?= $count_do_ready ?> <span class="text-xs font-bold">Box</span></div>
                <div class="text-[10px] text-slate-500">Syarat wajib ambil kontainer</div>
            </div>
            <div class="w-8 h-8 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm"><i class="fa-solid fa-stamp"></i></div>
        </div>
    </div>

    <!-- BAGIAN 1: DAFTAR TUNGGAL KONTAINER, JALUR PABEAN, LHP & RILIS D/O -->
    <div id="sectionCustomsDocs" class="bg-white rounded-2xl border border-slate-200 shadow-2xs overflow-hidden">
        <div class="p-4 border-b border-slate-100 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 bg-slate-50/40">
            <div>
                <h2 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-list-check text-[#0170b9]"></i>
                    <span>1. Dokumen Pabean &amp; Rilis D/O (<span id="displayedCount"><?= $total_docs ?></span> Box)</span>
                </h2>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <div class="relative">
                    <input type="text" id="customsSearchInput" onkeyup="filterCustomsTable()" placeholder="Cari kontainer / importir / SPPB..." class="pl-8 pr-3 py-1.5 bg-white border border-slate-200 rounded-xl text-xs w-52 focus:outline-none focus:ring-1 focus:ring-[#0170b9]">
                    <i class="fa-solid fa-magnifying-glass text-slate-400 text-xs absolute left-2.5 top-2.5"></i>
                </div>
                <select id="channelFilterSelect" onchange="filterCustomsTable()" class="px-2.5 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-700">
                    <option value="">Semua Jalur</option>
                    <option value="HIJAU">Jalur Hijau</option>
                    <option value="MERAH">Jalur Merah</option>
                </select>
                <select id="statusFilterSelect" onchange="filterCustomsTable()" class="px-2.5 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-700">
                    <option value="">Semua Status</option>
                    <option value="SPPB_TERBIT">SPPB / NPE Terbit</option>
                    <option value="DALAM_BEHANDLE">Behandle / Jalur Merah</option>
                    <option value="PROSES_VERIFIKASI">Menunggu Evaluasi</option>
                </select>
                <button type="button" onclick="resetCustomsFilter()" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold cursor-pointer">Reset</button>
                <button type="button" onclick="exportCustomsExcel()" class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold cursor-pointer"><i class="fa-solid fa-file-excel mr-1"></i>Excel</button>
                <button type="button" onclick="exportCustomsPDF()" class="px-2.5 py-1.5 bg-rose-600 hover:bg-rose-700 text-white rounded-xl text-xs font-bold cursor-pointer"><i class="fa-solid fa-file-pdf mr-1"></i>PDF</button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse" id="customsTable" data-cidp-grid="1" data-grid-search="false" data-grid-limit="10">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase text-[10px] font-extrabold">
                    <tr>
                        <th class="py-2.5 px-3 text-center w-9">No</th>
                        <th class="py-2.5 px-3">Kontainer &amp; Lokasi Yard</th>
                        <th class="py-2.5 px-3">Dokumen &amp; Pemilik Barang</th>
                        <th class="py-2.5 px-3">Jalur Pabean &amp; SPPB</th>
                        <th class="py-2.5 px-3">Delivery Order (D/O) &amp; Hold</th>
                        <th class="py-2.5 px-3 whitespace-nowrap">Waktu Rekam (WIB)</th>
                        <th class="py-2.5 px-3 text-right whitespace-nowrap">Aksi Resmi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($customs_docs)): ?>
                    <tr data-empty-row>
                        <td colspan="7" class="py-8 text-center text-slate-500">
                            Belum ada kontainer isi di dalam terminal. Terima truk di <a href="dashboard.php?page=gate#gateBarcodeScannerPanel" class="text-[#0170b9] font-bold underline">Tahap 2: Kamera Gate-In</a> terlebih dahulu.
                        </td>
                    </tr>
                    <?php else: foreach ($customs_docs as $idx => $doc):
                        $sText = strtolower($doc['no_kontainer'] . ' ' . $doc['importir'] . ' ' . $doc['no_daftar'] . ' ' . $doc['no_sppb']);
                    ?>
                    <tr class="hover:bg-slate-50/70 transition doc-row" data-id="<?= $doc['id'] ?>" data-jalur="<?= $doc['jalur'] ?>" data-status="<?= $doc['status'] ?>" data-search="<?= htmlspecialchars($sText) ?>">
                        <td class="py-2.5 px-3 text-center font-mono text-slate-400" data-row-num><?= $idx + 1 ?></td>
                        <td class="py-2.5 px-3">
                            <div class="font-mono font-black text-slate-900"><?= htmlspecialchars($doc['no_kontainer']) ?></div>
                            <div class="flex items-center gap-1 mt-0.5 flex-wrap">
                                <span class="px-1.5 py-0.2 rounded text-[9.5px] font-bold <?= $doc['is_exp'] ? 'bg-orange-100 text-orange-800' : 'bg-blue-50 text-[#004b87]' ?>">
                                    <?= $doc['is_exp'] ? 'EKSPOR' : 'IMPOR' ?>
                                </span>
                                <span class="text-[10px] font-mono text-slate-500">Blok <?= htmlspecialchars($doc['block']) ?></span>
                            </div>
                        </td>
                        <td class="py-2.5 px-3">
                            <div class="font-bold text-slate-800 truncate max-w-[200px]" title="<?= htmlspecialchars($doc['importir']) ?>"><?= htmlspecialchars($doc['importir']) ?></div>
                            <div class="text-[10px] font-mono text-slate-500"><?= htmlspecialchars($doc['jenis_dok'] . ' • ' . $doc['no_daftar']) ?></div>
                        </td>
                        <td class="py-2.5 px-3">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold <?= $doc['is_red'] ? 'bg-rose-100 text-rose-800 border border-rose-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200' ?>">
                                    Jalur <?= $doc['jalur'] ?>
                                </span>
                                <span class="text-[10px] font-mono text-slate-500">Skor <?= $doc['risk_score'] ?>/100</span>
                            </div>
                            <div class="text-[10px] mt-0.5 <?= $doc['is_cleared'] ? 'font-mono font-bold text-emerald-700' : 'text-slate-500' ?> truncate max-w-[230px]" title="<?= htmlspecialchars($doc['alasan_jalur']) ?>">
                                <?= $doc['is_cleared'] ? ('✓ ' . htmlspecialchars($doc['no_sppb'])) : htmlspecialchars($doc['alasan_jalur']) ?>
                            </div>
                        </td>
                        <td class="py-2.5 px-3">
                            <?php if ($doc['is_exp']): ?>
                                <span class="text-[10.5px] text-slate-500">Ekspor (NPE CEISA)</span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= $doc['do_ok'] ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' ?>">
                                    <?= htmlspecialchars($doc['do_status']) ?>
                                </span>
                            <?php endif; ?>
                            <div class="text-[10px] font-mono <?= $doc['lifecycle_state'] === 'RELEASED' ? 'text-emerald-700 font-bold' : 'text-rose-600' ?> mt-0.5">
                                <?= htmlspecialchars($doc['lifecycle_state']) ?>
                            </div>
                        </td>
                        <td class="py-2.5 px-3 whitespace-nowrap font-mono">
                            <div class="text-[10.5px] font-bold text-slate-700">In: <?= htmlspecialchars($doc['tgl_daftar'] ? date('d/m H:i:s', strtotime($doc['tgl_daftar'])) : '-') ?> WIB</div>
                            <div class="text-[9.5px] <?= $doc['is_cleared'] ? 'text-emerald-700 font-bold' : 'text-slate-400' ?> mt-0.5">
                                <?= $doc['is_cleared'] ? ('Clear: ' . htmlspecialchars($doc['tgl_sppb'])) : 'Clear: Menunggu' ?>
                            </div>
                        </td>
                        <td class="py-2.5 px-3 text-right whitespace-nowrap">
                            <div class="cidp-cell-actions inline-flex items-center gap-1" data-align="right">
                                <button type="button" onclick="viewDocDetail(<?= $doc['id'] ?>)" class="w-7 h-7 rounded-lg bg-slate-100 hover:bg-blue-100 text-slate-700 hover:text-[#0170b9] inline-flex items-center justify-center cursor-pointer" title="Detail Dokumen PIB">
                                    <i class="fa-solid fa-eye text-[11px]"></i>
                                </button>
                                <button type="button" onclick="focusContainerInXRay('<?= htmlspecialchars($doc['no_kontainer'], ENT_QUOTES) ?>', <?= $doc['is_red'] ? 'true' : 'false' ?>)" class="w-7 h-7 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 inline-flex items-center justify-center cursor-pointer" title="Pindai di Gantry X-Ray 6 MeV (HW #19)">
                                    <i class="fa-solid fa-x-ray text-[11px]"></i>
                                </button>

                                <?php if ($doc['is_cleared']): ?>
                                    <a href="document.php?type=sppb&container=<?= urlencode($doc['no_kontainer']) ?>&autoprint=1" target="_blank" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-600 text-emerald-800 hover:text-white border border-emerald-200 text-[10.5px] font-extrabold transition">
                                        <i class="fa-solid fa-print mr-1"></i><?= $doc['clr_label'] ?>
                                    </a>
                                <?php elseif (!empty($doc['sppb_errs'])): ?>
                                    <span title="<?= htmlspecialchars(implode(' | ', $doc['sppb_errs'])) ?>" class="px-2 py-1 rounded-lg bg-rose-100 text-rose-800 text-[10px] font-bold">
                                        <i class="fa-solid fa-lock mr-1"></i>Terkunci Error
                                    </span>
                                <?php elseif ($doc['is_red']): ?>
                                    <?php if ($doc['pending_wo'] !== ''): ?>
                                        <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[10.5px] font-extrabold">
                                            WO Blok E &rarr;
                                        </a>
                                    <?php else: ?>
                                        <button type="button" onclick="openBehandleModal('<?= htmlspecialchars($doc['no_kontainer'], ENT_QUOTES) ?>', '<?= htmlspecialchars($doc['importir'], ENT_QUOTES) ?>', '<?= htmlspecialchars($doc['behandle_bay'], ENT_QUOTES) ?>', '<?= htmlspecialchars($doc['uraian_barang'], ENT_QUOTES) ?>')" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-extrabold cursor-pointer">
                                            Input LHP &rarr;
                                        </button>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <button type="button" onclick="actCustomsDoc('<?= htmlspecialchars($doc['no_kontainer'], ENT_QUOTES) ?>', 'EVALUATE_RISK', this)" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white text-[10.5px] font-extrabold cursor-pointer">
                                        Cek CEISA
                                    </button>
                                <?php endif; ?>

                                <?php if (!$doc['is_exp'] && !$doc['do_ok']): ?>
                                    <?php if (!empty($doc['do_errs'])): ?>
                                        <span title="<?= htmlspecialchars(implode(' | ', $doc['do_errs'])) ?>" class="px-2 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold">D/O Tunggu</span>
                                    <?php else: ?>
                                        <button type="button" onclick="actReleaseDo('<?= htmlspecialchars($doc['no_kontainer'], ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-extrabold cursor-pointer">
                                            Rilis D/O
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if (!$doc['is_red'] && !$doc['is_cleared']): ?>
                                    <button type="button" onclick="openNhiModal('<?= htmlspecialchars($doc['no_kontainer'], ENT_QUOTES) ?>')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-rose-50 text-slate-600 hover:text-rose-700 border border-slate-200 text-[10px] font-bold cursor-pointer" title="Tahan ke Jalur Merah (NHI P2)">
                                        NHI P2
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- BAGIAN 2: ZONA 5 PEMERIKSAAN FISIK & HARDWARE #19 GANTRY X-RAY 6 MeV   -->
    <!-- ===================================================================== -->
    <div id="sectionXrayBehandle" class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-4 sm:p-5 space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pb-3 border-b border-slate-100">
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-rose-50 text-rose-700 border border-rose-200">
                        <i class="fa-solid fa-radiation mr-1"></i>HARDWARE #19 &bull; ZONA 5 BLOK E
                    </span>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">2. Gantry X-Ray 6 MeV &amp; Behandle Fisik</h2>
                </div>
            </div>

            <!-- Kartu Presentasi Hardware #19 -->
            <div class="bg-slate-50 rounded-xl px-3 py-2 border border-slate-200 flex items-center gap-3 shrink-0">
                <img src="assets/img/hardware/converted/item_19.png" alt="Nuctech MB1215DE 6 MeV" class="w-14 h-14 object-contain bg-white rounded-lg p-1 border border-slate-200" />
                <div class="text-xs">
                    <div class="text-[9.5px] font-extrabold text-orange-600 uppercase">Hardware #19 &bull; CAPEX Rp 12,5 M</div>
                    <div class="font-extrabold text-slate-900">Nuctech MB1215DE 6 MeV</div>
                    <div class="text-[10.5px] text-slate-500">Penetrasi &gt;300 mm Baja &bull; 20–25 Truk/Jam</div>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
            <!-- Kolom Kiri: Pemindai Gantry X-Ray 6 MeV Interaktif -->
            <div class="xl:col-span-7 space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-slate-50 p-2.5 rounded-xl border border-slate-200">
                    <div class="flex flex-wrap items-center gap-2 flex-1">
                        <select id="xrayContainerSelect" onchange="changeXRaySample()" class="px-2.5 py-1.5 bg-white border border-slate-200 rounded-lg text-xs font-mono font-bold text-slate-900 flex-1 min-w-[240px]">
                            <?php if (empty($xray_candidates) && empty($eseal_candidates)): ?>
                                <option value="" data-in-yard="0" data-red="0">Belum ada kontainer penuh terdaftar</option>
                            <?php elseif (!empty($xray_candidates)): foreach ($xray_candidates as $xd): ?>
                                <option value="<?= htmlspecialchars($xd['no_kontainer']) ?>" data-in-yard="1" data-red="<?= ($xd['jalur'] === 'MERAH') ? '1' : '0' ?>"><?= htmlspecialchars($xd['no_kontainer']) ?> (<?= htmlspecialchars($xd['jalur']) ?><?= $xd['is_cleared'] ? ' • SPPB' : '' ?>)</option>
                            <?php endforeach; else: foreach ($eseal_candidates as $xd): ?>
                                <option value="<?= htmlspecialchars($xd['no_kontainer']) ?>" data-in-yard="0" data-red="0"><?= htmlspecialchars($xd['no_kontainer']) ?> (Koridor Transit)</option>
                            <?php endforeach; endif; ?>
                        </select>
                    </div>
                    <button type="button" onclick="triggerXRayScan()" id="btnStartXRay" class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-extrabold shadow-xs flex items-center justify-center gap-1.5 cursor-pointer shrink-0 transition">
                        <i class="fa-solid fa-bolt"></i>
                        <span>Pindai X-Ray 6 MeV</span>
                    </button>
                </div>

                <!-- Kanvas Radiografi SVG -->
                <div class="relative bg-slate-950 rounded-xl p-3.5 overflow-hidden border border-slate-800">
                    <div id="xrayScanLaser" class="absolute top-0 bottom-0 w-1.5 bg-rose-500 shadow-[0_0_18px_#f43f5e] z-20 left-0 hidden transition-all duration-100"></div>

                    <div class="h-48 sm:h-52 flex items-center justify-center relative select-none">
                        <svg viewBox="0 0 700 220" class="w-full h-full" id="xraySvgVisual">
                            <rect x="40" y="22" width="620" height="168" rx="6" fill="#030712" stroke="#475569" stroke-width="2" stroke-dasharray="4 2" />
                            <text x="55" y="42" fill="#94a3b8" font-family="monospace" font-size="11" font-weight="bold">PETI KEMAS: <tspan id="xraySvgContainerId" fill="#f8fafc"><?= htmlspecialchars($defaultXrayCtr) ?></tspan> &bull; DUAL-ENERGY 6 MeV</text>
                            <rect x="55" y="172" width="590" height="10" fill="#1e293b" />

                            <rect x="75" y="68" width="135" height="96" rx="4" fill="#ea580c" opacity="0.72" />
                            <text x="90" y="120" fill="#ffedd5" font-size="9.5" font-family="monospace" font-weight="bold">ORGANIK (Z &lt; 10)</text>

                            <rect x="228" y="60" width="165" height="104" rx="4" fill="#0284c7" opacity="0.78" />
                            <text x="252" y="116" fill="#e0f2fe" font-size="9.5" font-family="monospace" font-weight="bold">LOGAM / BAJA (Z &gt; 26)</text>

                            <rect x="410" y="72" width="110" height="92" rx="4" fill="#10b981" opacity="0.72" />
                            <text x="424" y="122" fill="#d1fae5" font-size="9.5" font-family="monospace" font-weight="bold">ANORGANIK</text>

                            <g id="xraySuspiciousGroup" class="hidden">
                                <rect x="538" y="88" width="88" height="76" rx="4" fill="#dc2626" opacity="0.9" stroke="#fef08a" stroke-width="2" stroke-dasharray="3 2" />
                                <circle cx="582" cy="126" r="15" fill="none" stroke="#fef08a" stroke-width="2" class="animate-ping" />
                                <text x="540" y="180" fill="#fca5a5" font-size="9.5" font-family="monospace" font-weight="bold">! OBJEK ANOMALI</text>
                            </g>

                            <line x1="350" y1="15" x2="350" y2="198" stroke="#f43f5e" stroke-width="0.6" opacity="0.45" stroke-dasharray="2 2" />
                            <line x1="35" y1="112" x2="665" y2="112" stroke="#f43f5e" stroke-width="0.6" opacity="0.45" stroke-dasharray="2 2" />
                        </svg>

                        <div id="xrayStatusOverlay" class="absolute top-2 right-2 bg-slate-900/95 px-2.5 py-1 rounded border border-emerald-500/60 text-[10px] font-mono font-bold text-emerald-400">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 inline-block mr-1"></span>DETEKTOR SIAP
                        </div>
                    </div>

                    <div class="mt-2 pt-2 border-t border-slate-800 flex flex-wrap items-center justify-between gap-2 text-[10px] font-mono text-slate-400">
                        <div class="flex items-center gap-3">
                            <span class="flex items-center"><span class="w-2.5 h-2.5 rounded-xs bg-[#ea580c] mr-1"></span>Organik</span>
                            <span class="flex items-center"><span class="w-2.5 h-2.5 rounded-xs bg-[#10b981] mr-1"></span>Anorganik</span>
                            <span class="flex items-center"><span class="w-2.5 h-2.5 rounded-xs bg-[#0284c7] mr-1"></span>Logam Berat</span>
                        </div>
                        <span id="xrayAiVerdict" class="text-emerald-400 font-bold">Siap Pindai Kontainer Terpilih</span>
                    </div>
                </div>

                <!-- Kotak Hasil Scan X-Ray Permanen (Tidak Hilang Setelah Refresh!) -->
                <div id="xrayLastResultBox" class="p-3 rounded-xl border text-xs <?= $latestXray ? 'bg-slate-50 border-slate-200 text-slate-800' : 'bg-slate-50 border-dashed border-slate-300 text-slate-500' ?>">
                    <?php if ($latestXray): ?>
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-extrabold text-[#004b87]"><i class="fa-solid fa-x-ray text-rose-600 mr-1"></i>Hasil Scan Terbaru: <?= htmlspecialchars($latestXray['container_number']) ?></span>
                            <span class="text-[10px] font-mono text-slate-400"><?= htmlspecialchars($latestXray['created_at']) ?></span>
                        </div>
                        <div class="mt-1 text-[11px]"><?= htmlspecialchars($latestXray['notes']) ?></div>
                    <?php else: ?>
                        <i class="fa-solid fa-circle-info mr-1 text-[#0170b9]"></i>Pilih kontainer &amp; tipe citra di atas, lalu klik <strong>Pindai X-Ray 6 MeV</strong> untuk melihat hasil analisis CEISA secara langsung.
                    <?php endif; ?>
                </div>
            </div>

            <!-- Kolom Kanan: 4 Bay Kanopi Behandle Blok E -->
            <?php
            $bayDefs = [
                1 => ['code' => 'B1', 'title' => 'Bay 01: Hazmat / Kimia B3'],
                2 => ['code' => 'B2', 'title' => 'Bay 02: Periksa Fisik Dry Box'],
                3 => ['code' => 'B3', 'title' => 'Bay 03: Reefer & Karantina'],
                4 => ['code' => 'B4', 'title' => 'Bay 04: General Cargo'],
            ];
            ?>
            <div class="xl:col-span-5 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-extrabold text-slate-800"><i class="fa-solid fa-boxes-packing text-indigo-600 mr-1.5"></i>4 Bay Behandle Fisik (Blok E)</span>
                    <span class="px-2 py-0.5 rounded bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-bold"><?= min(4, count($red_behandle_rows)) ?> / 4 Terisi</span>
                </div>

                <?php foreach ($bayDefs as $bIdx => $bMeta):
                    $bRow = $red_behandle_rows[$bIdx - 1] ?? null;
                ?>
                    <?php if ($bRow):
                        $bPendWo = $bRow['pending_wo'] ?? '';
                    ?>
                    <div class="p-3 rounded-xl border border-rose-200 bg-rose-50/40 flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="w-6 h-6 rounded bg-rose-700 text-white font-bold text-[10.5px] inline-flex items-center justify-center"><?= $bMeta['code'] ?></span>
                                <strong class="text-slate-900"><?= htmlspecialchars($bRow['no_kontainer']) ?></strong>
                                <span class="px-1.5 py-0.2 rounded text-[9px] font-bold <?= $bPendWo !== '' ? 'bg-amber-100 text-amber-900' : 'bg-rose-100 text-rose-800' ?>">
                                    <?= $bPendWo !== '' ? 'Tunggu WO Alat' : 'Siap Input LHP' ?>
                                </span>
                            </div>
                            <div class="text-[10.5px] text-slate-600 mt-0.5 truncate pl-7"><?= htmlspecialchars($bMeta['title']) ?> &bull; <?= htmlspecialchars($bRow['alasan_jalur']) ?></div>
                        </div>
                        <?php if ($bPendWo !== ''): ?>
                            <a href="dashboard.php?page=alat#alatWorkOrderPanel" class="px-2.5 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[10.5px] font-extrabold shrink-0">
                                WO &rarr;
                            </a>
                        <?php else: ?>
                            <button type="button" onclick="openBehandleModal('<?= htmlspecialchars($bRow['no_kontainer'], ENT_QUOTES) ?>', '<?= htmlspecialchars($bRow['importir'], ENT_QUOTES) ?>', '<?= htmlspecialchars($bMeta['title'], ENT_QUOTES) ?>', '<?= htmlspecialchars($bRow['uraian_barang'], ENT_QUOTES) ?>')" class="px-2.5 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[10.5px] font-extrabold shrink-0 cursor-pointer">
                                Input LHP
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <div class="p-3 rounded-xl border border-emerald-200 bg-emerald-50/40 flex items-center justify-between text-xs">
                        <div class="flex items-center gap-2">
                            <span class="w-6 h-6 rounded bg-emerald-700 text-white font-bold text-[10.5px] inline-flex items-center justify-center"><?= $bMeta['code'] ?></span>
                            <span class="font-bold text-slate-800"><?= htmlspecialchars($bMeta['title']) ?></span>
                        </div>
                        <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 text-[10px] font-bold">Kosong (Siap)</span>
                    </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- BAGIAN 3: HARDWARE #26 SMART GPS E-SEAL (JT701) & GEOPOLISI CORRIDOR  -->
    <!-- ===================================================================== -->
    <?php
    $esealRows = array_slice($eseal_candidates, 0, 6);
    $esealTamperCnt = count(array_filter($esealRows, fn($x) => ($x['e_seal_status'] ?? '') === 'TAMPER_ALARM'));
    ?>
    <div id="sectionEsealHardware" class="grid grid-cols-1 xl:grid-cols-12 gap-4">
        <div class="xl:col-span-12 bg-white rounded-2xl border <?= $esealTamperCnt > 0 ? 'border-rose-300' : 'border-slate-200' ?> shadow-2xs p-4 space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                <div class="flex items-center gap-3">
                    <img src="assets/img/hardware/converted/item_26.png" alt="Smart GPS E-Seal JT701" class="w-12 h-12 object-contain bg-slate-50 rounded-xl p-1 border border-slate-200 shrink-0" />
                    <div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <h3 class="text-sm font-extrabold text-slate-900">3. Smart GPS E-Seal (JT701)</h3>
                            <span class="px-2 py-0.2 rounded bg-blue-50 text-[#0170b9] border border-blue-200 text-[9.5px] font-mono font-bold">HW #26</span>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <?php if ($esealTamperCnt > 0): ?>
                    <span class="px-2.5 py-1 rounded-lg bg-rose-100 text-rose-800 border border-rose-300 text-[10.5px] font-extrabold animate-pulse">
                        <i class="fa-solid fa-triangle-exclamation mr-1"></i><?= $esealTamperCnt ?> Alarm Kawat Putus
                    </span>
                    <?php else: ?>
                    <span class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10.5px] font-bold">Geofence Koridor Aktif</span>
                    <?php endif; ?>
                    <button type="button" onclick="printCurrentEsealReport()" class="px-2.5 py-1 bg-slate-900 hover:bg-slate-800 text-white rounded-lg font-bold text-[10.5px] cursor-pointer inline-flex items-center gap-1">
                        <i class="fa-solid fa-print"></i><span>Cetak BAP E-Seal (A4)</span>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead class="bg-slate-50 text-[10px] text-slate-500 uppercase border-b border-slate-200">
                        <tr>
                            <th class="py-2 px-2.5">ID e-Seal</th>
                            <th class="py-2 px-2.5">Kontainer</th>
                            <th class="py-2 px-2.5">Koridor &amp; Status Kawat</th>
                            <th class="py-2 px-2.5 text-center">Status Kunci</th>
                            <th class="py-2 px-2.5 whitespace-nowrap">Waktu Ping</th>
                            <th class="py-2 px-2.5 text-right whitespace-nowrap">Aksi Remote Bea Cukai</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($esealRows)): ?>
                            <tr><td colspan="6" class="py-4 text-center text-slate-400">Belum ada unit e-Seal aktif terpasang.</td></tr>
                        <?php else: foreach ($esealRows as $er):
                            $esSt = $er['e_seal_status'] ?? 'LOCKED_GPS';
                            $esIsTamper = ($esSt === 'TAMPER_ALARM');
                            $esIsUnlock = ($esSt === 'UNLOCKED');
                            $esCanUnlock = !empty($er['is_cleared']);
                        ?>
                        <tr class="<?= $esIsTamper ? 'bg-rose-50/60 hover:bg-rose-50' : 'hover:bg-slate-50' ?>" data-eseal-ctr="<?= htmlspecialchars($er['no_kontainer']) ?>">
                            <td class="py-2 px-2.5 font-mono font-bold text-slate-900 whitespace-nowrap"><?= htmlspecialchars($er['e_seal_id']) ?></td>
                            <td class="py-2 px-2.5 font-mono font-bold text-[#004b87] whitespace-nowrap">
                                <?= htmlspecialchars($er['no_kontainer']) ?>
                                <?php if (!empty($er['is_cleared'])): ?>
                                    <span class="ml-1 px-1.5 py-0.2 rounded text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">SPPB OK</span>
                                <?php else: ?>
                                    <span class="ml-1 px-1.5 py-0.2 rounded text-[9px] font-bold bg-slate-100 text-slate-600 border border-slate-200">Belum SPPB</span>
                                <?php endif; ?>
                            </td>
                            <td class="py-2 px-2.5 font-semibold whitespace-nowrap" data-eseal-corridor>
                                <?php if ($esIsTamper): ?>
                                    <span class="text-rose-700 font-bold"><i class="fa-solid fa-scissors mr-1"></i>Kawat Putus &bull; Terkunci Jalur Merah</span>
                                <?php elseif ($esIsUnlock): ?>
                                    <span class="text-emerald-700 font-bold"><i class="fa-solid fa-lock-open mr-1"></i>Geofence CIDP &bull; Dibuka Sah (SPPB)</span>
                                <?php else: ?>
                                    <span class="text-[#0170b9]"><i class="fa-solid fa-shield-halved mr-1"></i>Koridor Aman &bull; Terkunci Pabean</span>
                                <?php endif; ?>
                            </td>
                            <td class="py-2 px-2.5 text-center whitespace-nowrap" data-eseal-status>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $esIsTamper ? 'bg-rose-100 text-rose-800 border border-rose-300' : ($esIsUnlock ? 'bg-emerald-100 text-emerald-800 border border-emerald-200' : 'bg-amber-100 text-amber-800 border border-amber-200') ?>">
                                    <?= htmlspecialchars($esSt) ?>
                                </span>
                            </td>
                            <td class="py-2 px-2.5 font-mono text-[10.5px] text-slate-600 whitespace-nowrap"><?= !empty($er['e_seal_ping_at']) ? date('d/m H:i:s', strtotime((string)$er['e_seal_ping_at'])) . ' WIB' : date('d/m H:i:s') . ' WIB' ?></td>
                            <td class="py-2 px-2.5 text-right whitespace-nowrap">
                                <div class="inline-flex items-center justify-end gap-1">
                                    <?php if ($esIsTamper): ?>
                                        <button type="button" onclick="remoteEsealCmd('RESET_RESEAL', '<?= htmlspecialchars($er['e_seal_id'], ENT_QUOTES) ?>', '<?= htmlspecialchars($er['no_kontainer'], ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-bold cursor-pointer whitespace-nowrap">
                                            Pasang Segel Ulang
                                        </button>
                                    <?php elseif ($esIsUnlock): ?>
                                        <button type="button" onclick="remoteEsealCmd('LOCK', '<?= htmlspecialchars($er['e_seal_id'], ENT_QUOTES) ?>', '<?= htmlspecialchars($er['no_kontainer'], ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[10.5px] font-bold cursor-pointer whitespace-nowrap">
                                            Kunci GPS
                                        </button>
                                    <?php else: ?>
                                        <button type="button" onclick="remoteEsealCmd('UNLOCK', '<?= htmlspecialchars($er['e_seal_id'], ENT_QUOTES) ?>', '<?= htmlspecialchars($er['no_kontainer'], ENT_QUOTES) ?>', this)" class="px-2.5 py-1 rounded-lg <?= $esCanUnlock ? 'bg-[#0170b9] hover:bg-[#004b87] text-white' : 'bg-slate-200 hover:bg-slate-300 text-slate-700' ?> text-[10.5px] font-bold cursor-pointer whitespace-nowrap" title="<?= $esCanUnlock ? 'SPPB sudah terbit — izinkan buka segel elektronik' : 'Belum SPPB: klik untuk verifikasi aturan interlock Bea Cukai' ?>">
                                            Buka Segel
                                        </button>
                                        <button type="button" onclick="remoteEsealCmd('TAMPER', '<?= htmlspecialchars($er['e_seal_id'], ENT_QUOTES) ?>', '<?= htmlspecialchars($er['no_kontainer'], ENT_QUOTES) ?>', this)" class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-[10.5px] font-bold cursor-pointer whitespace-nowrap" title="Uji sensor kawat putus / keluar geofence -> otomatis kunci Jalur Merah">
                                            Uji Kawat Putus
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" onclick="printCurrentEsealReport('<?= htmlspecialchars($er['no_kontainer'], ENT_QUOTES) ?>')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold cursor-pointer whitespace-nowrap" title="Cetak Berita Acara E-Seal A4">
                                        BAP
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<!-- MODAL DETAIL PIB -->
<div id="modalPIBDetail" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 hidden animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-xl w-full shadow-2xl overflow-hidden border border-gray-200 flex flex-col max-h-[90vh]">
        <div class="bg-[#0170b9] text-white px-6 py-4 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <i class="fa-solid fa-file-invoice text-blue-200"></i>
                <h3 class="font-bold text-sm sm:text-base">Detail Dokumen Pabean &amp; Audit Trail</h3>
            </div>
            <button type="button" onclick="closeModal('modalPIBDetail')" class="w-8 h-8 rounded-full hover:bg-white/10 flex items-center justify-center cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="p-6 overflow-y-auto space-y-4 text-xs" id="pibDetailContent"></div>
        <div class="p-4 bg-gray-50 border-t border-gray-200 flex justify-end">
            <button type="button" onclick="closeModal('modalPIBDetail')" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold cursor-pointer">Tutup</button>
        </div>
    </div>
</div>

<!-- MODAL INSPEKSI BEHANDLE & INPUT LHP -->
<div id="modalBehandleAction" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 hidden animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl overflow-hidden border border-gray-200 flex flex-col">
        <div class="bg-rose-900 text-white px-6 py-4 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <i class="fa-solid fa-microscope text-rose-300 text-base"></i>
                <h3 class="font-bold text-sm sm:text-base">Pemeriksaan Fisik Behandle &amp; Input LHP</h3>
            </div>
            <button type="button" onclick="closeModal('modalBehandleAction')" class="w-8 h-8 rounded-full hover:bg-white/10 flex items-center justify-center cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="p-6 space-y-4 text-xs">
            <div class="p-3 bg-slate-50 rounded-xl border border-gray-200 space-y-1">
                <div class="font-bold text-gray-900 text-sm font-mono" id="behModalContainer">-</div>
                <div class="text-gray-500" id="behModalImportir">-</div>
                <div class="text-[11px] text-gray-400" id="behModalLocation">-</div>
            </div>
            <div>
                <label class="block font-bold text-gray-700 uppercase text-[11px] mb-1">Catatan Laporan Hasil Pemeriksaan (LHP):</label>
                <textarea id="behModalNotes" rows="3" class="w-full p-2.5 bg-slate-50 border border-gray-200 rounded-lg text-xs focus:ring-1 focus:ring-[#0170b9] focus:outline-none">Fisik barang sesuai dengan pemberitahuan PIB, jumlah koli tepat, hasil Gantry X-Ray 6 MeV sesuai manifest. Rekomendasi: Terbitkan SPPB Jalur Merah.</textarea>
            </div>
        </div>
        <div class="p-4 bg-gray-50 border-t border-gray-200 flex justify-end space-x-2">
            <button type="button" onclick="closeModal('modalBehandleAction')" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold cursor-pointer">Batal</button>
            <button type="button" onclick="approveBehandleRelease(this)" class="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold shadow-xs cursor-pointer">
                <i class="fa-solid fa-stamp mr-1"></i>Setujui LHP &amp; Rilis SPPB
            </button>
        </div>
    </div>
</div>

<!-- MODAL NHI P2 BEA CUKAI -->
<div id="modalNhiAction" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 hidden animate-fadeIn">
    <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl overflow-hidden border border-rose-200 flex flex-col">
        <div class="bg-gradient-to-r from-rose-700 to-rose-900 text-white px-6 py-4 flex items-center justify-between">
            <div>
                <h3 class="font-bold text-sm sm:text-base">Nota Hasil Intelijen (NHI) P2 Bea Cukai</h3>
                <p class="text-[10px] text-rose-200">Penahanan Khusus ke Jalur Merah (Wajib Bukti Objektif)</p>
            </div>
            <button type="button" onclick="closeModal('modalNhiAction')" class="w-8 h-8 rounded-full hover:bg-white/10 flex items-center justify-center cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="p-5 space-y-3.5 text-xs">
            <div class="p-3 rounded-xl bg-rose-50 border border-rose-200 flex items-center justify-between">
                <div>
                    <span class="text-[10px] uppercase font-bold text-rose-600 block">Target Peti Kemas</span>
                    <strong id="nhiModalContainer" class="font-mono text-sm text-slate-900">-</strong>
                </div>
                <span class="px-2 py-0.5 rounded bg-rose-200 text-rose-900 font-bold text-[10px]">UNIT P2 DJBC</span>
            </div>
            <div>
                <label class="block font-bold text-slate-700 uppercase text-[10.5px] mb-1">Dasar Indikator Risiko:</label>
                <select id="nhiReasonSelect" class="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-lg text-xs font-semibold text-slate-800">
                    <option value="Anomali Citra Gantry X-Ray 6 MeV (Barang Tidak Diberitahukan)">Anomali Citra Gantry X-Ray 6 MeV</option>
                    <option value="Selisih Berat VGM Melampaui Ambang Toleransi Manifest">Selisih Berat VGM Melampaui Toleransi Manifest</option>
                    <option value="Indikasi Komoditas B3 / Lartas Belum Melampirkan Perizinan">Indikasi Komoditas B3 / Lartas</option>
                    <option value="Informasi Intelijen P2 DJBC atas Profil Importir">Informasi Intelijen P2 DJBC</option>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 uppercase text-[10.5px] mb-1">Catatan Analis P2:</label>
                <textarea id="nhiModalNotes" rows="2" class="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-lg text-xs">NHI-0428/P2/2026 — Pemeriksaan fisik mendalam di Kanopi Behandle Blok E.</textarea>
            </div>
        </div>
        <div class="p-4 bg-slate-50 border-t border-slate-200 flex justify-end space-x-2">
            <button type="button" onclick="closeModal('modalNhiAction')" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold cursor-pointer">Batal</button>
            <button type="button" onclick="submitNhiHold(this)" class="px-4 py-2 bg-rose-700 hover:bg-rose-800 text-white rounded-lg text-xs font-bold cursor-pointer">Terbitkan NHI &amp; WO Blok E</button>
        </div>
    </div>
</div>

<script>
var customsData = <?= json_encode($customs_docs) ?>;

window.actCustomsDoc = function(ctr, act, btn) {
    return window.cidpTriggerAction({
        title: 'Analisis Risiko Otomatis CEISA 4.0',
        target: ctr,
        message: 'Jalankan evaluasi CEISA 4.0 untuk ' + ctr + ' guna menentukan Jalur Hijau (Auto SPPB) atau Jalur Merah (SPJM Blok E)?',
        tone: 'primary',
        confirmText: 'Ya, Evaluasi CEISA',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'update_customs_clearance', container_number: ctr, clearance_action: act || 'EVALUATE_RISK' }
    });
};

window.runBatchCeisaRisk = function(btn) {
    return window.cidpTriggerAction({
        title: 'Analisis Risiko Semua Kontainer (CEISA 4.0)',
        target: 'Semua Kontainer Pending',
        message: 'Evaluasi otomatis seluruh kontainer yang belum memiliki SPPB menggunakan aturan risiko CEISA 4.0?',
        tone: 'primary',
        confirmText: 'Ya, Proses Semua',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'update_customs_clearance', container_number: 'ALL', clearance_action: 'BATCH_EVALUATE_RISK' }
    });
};

window.actReleaseDo = function(ctr, btn) {
    return window.cidpTriggerAction({
        title: 'Rilis e-D/O Shipping Line',
        target: ctr,
        message: 'Rilis Delivery Order (D/O) untuk kontainer ' + ctr + '?',
        confirmText: 'Ya, Rilis D/O',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'release_delivery_order', container_number: ctr }
    });
};

window.filterCustomsTable = function() {
    const q = (document.getElementById('customsSearchInput')?.value || '').toLowerCase();
    const ch = document.getElementById('channelFilterSelect')?.value || '';
    const st = document.getElementById('statusFilterSelect')?.value || '';
    const rows = document.querySelectorAll('.doc-row');

    rows.forEach(row => {
        const matchQ = (!q || (row.getAttribute('data-search') || '').includes(q));
        const matchCh = (!ch || (row.getAttribute('data-jalur') || '') === ch);
        const matchSt = (!st || (row.getAttribute('data-status') || '') === st);
        const ok = (matchQ && matchCh && matchSt);
        row.dataset.filteredOut = ok ? '0' : '1';
        row.classList.toggle('hidden', !ok);
    });

    const stats = window.CIDPTableTools ? window.CIDPTableTools.apply('#customsTable') : { shownCount: rows.length };
    const counter = document.getElementById('displayedCount');
    if (counter && typeof stats.shownCount === 'number') counter.textContent = stats.shownCount;
};

window.resetCustomsFilter = function() {
    if (document.getElementById('customsSearchInput')) document.getElementById('customsSearchInput').value = '';
    if (document.getElementById('channelFilterSelect')) document.getElementById('channelFilterSelect').value = '';
    if (document.getElementById('statusFilterSelect')) document.getElementById('statusFilterSelect').value = '';
    window.filterCustomsTable();
};

window.focusContainerInXRay = function(ctrNo, isRed) {
    const sel = document.getElementById('xrayContainerSelect');
    if (sel) {
        let opt = Array.from(sel.options).find(o => o.value === ctrNo);
        if (!opt) {
            opt = document.createElement('option');
            opt.value = ctrNo;
            opt.textContent = ctrNo + (isRed ? ' (MERAH)' : '');
            opt.dataset.inYard = '1';
            sel.prepend(opt);
        }
        opt.dataset.red = isRed ? '1' : '0';
        sel.value = ctrNo;
    }
    window.changeXRaySample();
    document.getElementById('sectionXrayBehandle')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
};

window.changeXRaySample = function() {
    const selEl = document.getElementById('xrayContainerSelect');
    const selectedOpt = selEl && selEl.selectedIndex >= 0 ? selEl.options[selEl.selectedIndex] : null;
    const isRed = selectedOpt ? (selectedOpt.dataset.red === '1') : false;
    const selCtr = selEl?.value || '<?= htmlspecialchars($defaultXrayCtr, ENT_QUOTES) ?>';
    const suspGroup = document.getElementById('xraySuspiciousGroup');
    const aiVerdict = document.getElementById('xrayAiVerdict');
    const containerId = document.getElementById('xraySvgContainerId');

    if (containerId) containerId.textContent = selCtr;
    if (isRed) {
        suspGroup?.classList.remove('hidden');
        if (aiVerdict) {
            aiVerdict.className = 'text-amber-400 font-bold';
            aiVerdict.textContent = 'Pratinjau Citra: Terdeteksi Jalur Merah / Anomali (Siap Pindai)';
        }
    } else {
        suspGroup?.classList.add('hidden');
        if (aiVerdict) {
            aiVerdict.className = 'text-emerald-400 font-bold';
            aiVerdict.textContent = 'Pratinjau Citra: Densitas Homogen Bersih (Siap Pindai)';
        }
    }
};

window.applyLastXrayVisual = function(resInfo) {
    if (!resInfo) return;
    const statusOverlay = document.getElementById('xrayStatusOverlay');
    const aiVerdict     = document.getElementById('xrayAiVerdict');
    const lastBox       = document.getElementById('xrayLastResultBox');
    const sel           = document.getElementById('xrayContainerSelect');

    if (sel && resInfo.container_number) {
        const opt = Array.from(sel.options).find(o => o.value === resInfo.container_number);
        if (opt) {
            opt.dataset.red = resInfo.isAnomaly ? '1' : '0';
            sel.value = resInfo.container_number;
        }
    }
    window.changeXRaySample();

    const okTone = !resInfo.rejected && !resInfo.isAnomaly;
    if (statusOverlay) {
        statusOverlay.innerHTML = `<span class="w-1.5 h-1.5 rounded-full ${okTone ? 'bg-emerald-400' : 'bg-rose-400'} inline-block mr-1"></span>${resInfo.badgeText}`;
        statusOverlay.className = `absolute top-2 right-2 bg-slate-900/95 px-2.5 py-1 rounded border ${okTone ? 'border-emerald-500 text-emerald-400' : 'border-rose-500 text-rose-400'} text-[10px] font-mono font-bold`;
    }
    if (aiVerdict) {
        aiVerdict.className = okTone ? 'text-emerald-400 font-bold' : 'text-rose-400 font-bold';
        aiVerdict.textContent = resInfo.verdictLine;
    }
    if (lastBox) {
        lastBox.className = 'p-3.5 rounded-xl border text-xs ' + (resInfo.rejected || resInfo.isAnomaly ? 'bg-rose-50 border-rose-300 text-rose-950' : 'bg-emerald-50 border-emerald-300 text-emerald-950');
        lastBox.innerHTML = `
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <strong class="text-sm"><i class="fa-solid ${okTone ? 'fa-circle-check text-emerald-600' : 'fa-triangle-exclamation text-rose-600'} mr-1.5"></i>Hasil X-Ray ${resInfo.container_number}: ${resInfo.badgeText}</strong>
                <span class="text-[10px] font-mono opacity-75">Baru saja diproses</span>
            </div>
            <div class="mt-1">${resInfo.reason}</div>
            ${resInfo.nextAction ? `<div class="mt-1 font-bold text-[11px]">Langkah Berikutnya: ${resInfo.nextAction}</div>` : ''}
        `;
    }
};

window.triggerXRayScan = function() {
    const laser      = document.getElementById('xrayScanLaser');
    const overlay    = document.getElementById('xrayStatusOverlay');
    const btn        = document.getElementById('btnStartXRay');
    const selCtrEl   = document.getElementById('xrayContainerSelect');
    const selectedOpt = selCtrEl && selCtrEl.selectedIndex >= 0 ? selCtrEl.options[selCtrEl.selectedIndex] : null;
    const isRedFlag  = selectedOpt ? (selectedOpt.dataset.red === '1') : false;
    const sampleMode = isRedFlag ? 'sample_suspicious' : 'sample_clean';
    const ctrNo      = (selCtrEl?.value || document.getElementById('xraySvgContainerId')?.textContent || '').trim();
    if (!ctrNo || (selectedOpt && selectedOpt.dataset.inYard === '0')) {
        const preMsg = ctrNo
            ? `Kontainer ${ctrNo} masih di koridor Pre-Gate (belum Gate-In). Jalankan Gate-In terlebih dahulu sebelum pemindaian X-Ray 6 MeV.`
            : 'Belum ada kontainer penuh di terminal untuk dipindai X-Ray 6 MeV.';
        const preRes = {
            container_number: ctrNo || 'PRE-GATE',
            sampleMode,
            rejected: true,
            isAnomaly: true,
            badgeText: 'MENUNGGU GATE-IN',
            verdictLine: 'Menunggu Kedatangan Gate Inbound',
            reason: preMsg,
            nextAction: 'Lakukan Gate-In pada modul Gate & EIR atau Pre-Advice.'
        };
        window.__cidpLastXrayResult = preRes;
        window.applyLastXrayVisual(preRes);
        if (window.cidpToast) window.cidpToast('Menunggu Gate-In (' + (ctrNo || '-') + ')', preMsg, 'warning');
        return;
    }

    if (!laser || !btn) return;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>Memindai 6 MeV...</span>';

    laser.classList.remove('hidden');
    laser.style.left = '0%';
    if (overlay) {
        overlay.innerHTML = '<span class="w-1.5 h-1.5 rounded-full bg-rose-400 inline-block mr-1 animate-ping"></span>MEMINDAI 6 MeV...';
        overlay.className = 'absolute top-2 right-2 bg-slate-900/95 px-2.5 py-1 rounded border border-rose-500 text-[10px] font-mono font-bold text-rose-400';
    }

    let pos = 0;
    const interval = setInterval(() => {
        pos += 18;
        laser.style.left = Math.min(98, pos) + '%';
        if (pos >= 100) {
            clearInterval(interval);
            setTimeout(async () => {
                laser.classList.add('hidden');
                const isAnomaly = (sampleMode === 'sample_suspicious' || sampleMode === 'sample_chemicals');
                const scanResultCode = sampleMode === 'sample_chemicals' ? 'HAZMAT_UNDECLARED' : (isAnomaly ? 'ANOMALY' : 'CLEAR');

                try {
                    const res = await fetch('api/ingest_event.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            event_type: 'XRAY_SCAN_RESULT',
                            source_device: 'GANTRY-XRAY-6MEV',
                            defer_twin_refresh: true,
                            payload: { container_number: ctrNo, scan_result: scanResultCode }
                        })
                    });
                    const data = await res.json();
                    const dec = data.decision_summary || {};
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fa-solid fa-check text-emerald-300"></i><span>Scan Selesai &bull; Pindai Lagi</span>';

                    if (!res.ok || !data.success) {
                        const errRes = {
                            container_number: ctrNo,
                            sampleMode,
                            rejected: true,
                            isAnomaly: true,
                            badgeText: 'DITOLAK / KARANTINA DLQ',
                            verdictLine: 'Gagal: ' + (data.error || data.message || 'Validasi gagal'),
                            reason: data.error || data.message || 'Kontainer belum masuk gate atau validasi gagal.',
                            nextAction: 'Pastikan kontainer sudah Gate-In dan memiliki format ISO valid.'
                        };
                        window.__cidpLastXrayResult = errRes;
                        window.applyLastXrayVisual(errRes);
                        if (window.cidpToast) window.cidpToast('X-Ray Ditolak (' + ctrNo + ')', errRes.reason, 'warning');
                        return;
                    }

                    const okRes = {
                        container_number: ctrNo,
                        sampleMode,
                        rejected: false,
                        isAnomaly,
                        badgeText: dec.verdict || (isAnomaly ? 'JALUR MERAH (BEHANDLE)' : 'BERSIH / LOLOS'),
                        verdictLine: 'Hasil Scan: ' + (dec.verdict || (isAnomaly ? 'ANOMALI TERDETEKSI' : 'SESUAI MANIFEST')),
                        reason: dec.reason || data.tri_flow?.information || 'Hasil pemindaian 6 MeV tersimpan ke CEISA.',
                        nextAction: dec.next_action || ''
                    };
                    window.__cidpLastXrayResult = okRes;
                    window.applyLastXrayVisual(okRes);
                    if (window.cidpToast) {
                        window.cidpToast('Hasil X-Ray 6 MeV (' + ctrNo + ')', okRes.reason, isAnomaly ? 'warning' : 'success');
                    }
                } catch (err) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fa-solid fa-bolt"></i><span>Pindai X-Ray 6 MeV</span>';
                    const netRes = {
                        container_number: ctrNo,
                        sampleMode,
                        rejected: true,
                        isAnomaly: true,
                        badgeText: 'GANGGUAN KONEKSI',
                        verdictLine: 'Gagal menghubungi API X-Ray',
                        reason: err?.message || 'Periksa koneksi server.',
                        nextAction: ''
                    };
                    window.applyLastXrayVisual(netRes);
                }
            }, 40);
        }
    }, 22);
};

window.cidpOnSoftRefresh = function() {
    if (window.__cidpLastXrayResult) {
        window.applyLastXrayVisual(window.__cidpLastXrayResult);
    }
    window.filterCustomsTable();
};

function openNhiModal(containerNo) {
    const el = document.getElementById('nhiModalContainer');
    if (el) el.textContent = containerNo;
    document.getElementById('modalNhiAction')?.classList.remove('hidden');
}

async function submitNhiHold(btn) {
    const ctrNo = (document.getElementById('nhiModalContainer')?.textContent || '').trim();
    const basis = document.getElementById('nhiReasonSelect')?.value || 'Nota Hasil Intelijen P2';
    const extra = (document.getElementById('nhiModalNotes')?.value || '').trim();
    const fullReason = extra ? (basis + ' — ' + extra) : basis;
    closeModal('modalNhiAction');
    return window.cidpTriggerAction({
        title: 'Terbitkan NHI P2 DJBC',
        target: ctrNo,
        message: 'Tahan kontainer ' + ctrNo + ' ke Jalur Merah dan buat Work Order Blok E?',
        tone: 'danger',
        confirmText: 'Ya, Terbitkan NHI',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'update_customs_clearance', container_number: ctrNo, clearance_action: 'ISSUE_NHI_HOLD', nhi_reason: fullReason }
    });
}

function openBehandleModal(containerNo, importir, bay, goods) {
    document.getElementById('behModalContainer').textContent = containerNo;
    document.getElementById('behModalImportir').textContent = importir;
    document.getElementById('behModalLocation').textContent = 'Lokasi: ' + bay + ' • ' + goods;
    document.getElementById('modalBehandleAction').classList.remove('hidden');
}

async function approveBehandleRelease(btn) {
    const ctrNo = (document.getElementById('behModalContainer')?.textContent || '').trim();
    const lhpNotes = (document.getElementById('behModalNotes')?.value || '').trim();
    closeModal('modalBehandleAction');
    return window.cidpTriggerAction({
        title: 'Pengesahan LHP PFPB & Terbit SPPB',
        target: ctrNo,
        message: 'Sahkan LHP pemeriksaan fisik untuk ' + ctrNo + ' di Blok E dan terbitkan SPPB resmi?',
        tone: 'primary',
        confirmText: 'Sahkan LHP & Rilis SPPB',
        cancelText: 'Batal',
        btn: btn,
        payload: { action: 'update_customs_clearance', container_number: ctrNo, clearance_action: 'APPROVE_BEHANDLE_LHP', lhp_notes: lhpNotes }
    });
}

function viewDocDetail(docId) {
    const doc = customsData.find(d => d.id === docId);
    if (!doc) return;
    const content = document.getElementById('pibDetailContent');
    content.innerHTML = `
        <div class="p-3 bg-slate-50 rounded-xl border border-gray-200 flex justify-between items-start">
            <div>
                <span class="text-[10px] text-gray-400 font-mono">NOMOR AJU:</span>
                <div class="font-bold font-mono text-gray-900">${doc.no_aju}</div>
                <div class="text-[11px] text-blue-600 font-semibold mt-0.5">${doc.jenis_dok} &bull; ${doc.no_daftar}</div>
            </div>
            <span class="px-2.5 py-1 rounded text-xs font-bold ${doc.jalur === 'HIJAU' ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'}">JALUR ${doc.jalur}</span>
        </div>
        <div class="grid grid-cols-2 gap-3 text-xs">
            <div class="p-2.5 bg-gray-50 rounded-lg"><span class="text-gray-400 text-[10px] block">IMPORTIR / PEMILIK</span><strong>${doc.importir}</strong><div class="font-mono text-[10px] text-gray-500">${doc.npwp}</div></div>
            <div class="p-2.5 bg-gray-50 rounded-lg"><span class="text-gray-400 text-[10px] block">PETI KEMAS &amp; LOKASI</span><strong class="font-mono">${doc.no_kontainer} (${doc.ukuran})</strong><div class="text-[10px] text-gray-500">${doc.lokasi_yard}</div></div>
        </div>
        <div class="p-3 bg-blue-50/70 border border-blue-200 rounded-xl space-y-1 text-[11px]">
            <strong class="text-[#0170b9]">Alasan Penetapan Jalur:</strong>
            <div class="text-slate-700">${doc.alasan_jalur}</div>
            <div class="pt-1 font-mono text-emerald-700 font-bold">SPPB / NPE: ${doc.no_sppb} &bull; E-Seal: ${doc.e_seal_id} (${doc.e_seal_status})</div>
        </div>
    `;
    document.getElementById('modalPIBDetail')?.classList.remove('hidden');
}

function syncEsealRowVisual(containerNo, mode, sealId = 'JT701-ID-8821') {
    const tr = document.querySelector(`#sectionEsealHardware tr[data-eseal-ctr="${containerNo}"]`);
    if (!tr) return;
    const corrCell = tr.querySelector('[data-eseal-corridor]');
    const statCell = tr.querySelector('[data-eseal-status] span');
    if (mode === 'BROKEN_TAMPERED') {
        if (corrCell) corrCell.innerHTML = '<span class="text-rose-700 font-bold"><i class="fa-solid fa-scissors mr-1"></i>Kawat Putus &bull; Keluar Geofence</span>';
        if (statCell) {
            statCell.className = 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800';
            statCell.textContent = 'TAMPER_ALARM';
        }
    } else if (mode === 'UNLOCKED') {
        if (corrCell) corrCell.innerHTML = '<span class="text-emerald-700"><i class="fa-solid fa-link mr-1"></i>CIDP Geofence Aman (95%)</span>';
        if (statCell) {
            statCell.className = 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800';
            statCell.textContent = 'UNLOCKED';
        }
    } else {
        if (corrCell) corrCell.innerHTML = '<span class="text-emerald-700"><i class="fa-solid fa-link mr-1"></i>CIDP Geofence Aman (95%)</span>';
        if (statCell) {
            statCell.className = 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800';
            statCell.textContent = 'LOCKED_GPS';
        }
    }
}

function setCustomsBtnBusy(btn, busy, busyHtml) {
    if (!btn) return;
    if (busy) {
        if (btn.dataset.cidpBusy === '1') return;
        btn.dataset.cidpBusy = '1';
        btn.dataset.origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.classList.add('opacity-75', 'pointer-events-none');
        btn.innerHTML = busyHtml || '<i class="fa-solid fa-spinner fa-spin mr-1"></i>Proses...';
    } else if (btn.dataset.cidpBusy === '1') {
        btn.disabled = false;
        btn.classList.remove('opacity-75', 'pointer-events-none');
        if (btn.dataset.origHtml !== undefined) btn.innerHTML = btn.dataset.origHtml;
        delete btn.dataset.cidpBusy;
        delete btn.dataset.origHtml;
    }
}

async function remoteEsealCmd(command, sealId, containerNo, btnEl = null) {
    const cfgMap = {
        UNLOCK: {
            title: 'Buka Segel Smart GPS E-Seal (SPPB)',
            msg: 'Verifikasi kontainer berada di Geofence CIDP dan buka kunci E-Seal? (Syarat Bea Cukai: SPPB / NPE harus sudah terbit).',
            yes: 'Ya, Buka Segel',
            tone: 'primary'
        },
        LOCK: {
            title: 'Kunci Ulang Smart GPS E-Seal',
            msg: 'Aktifkan kembali penguncian GPS E-Seal JT701 untuk pengawasan koridor pabean?',
            yes: 'Ya, Kunci GPS',
            tone: 'warning'
        },
        TAMPER: {
            title: 'Uji Alarm Kawat Putus / Deviasi Geofence',
            msg: 'Kirim sinyal alarm kawat putus E-Seal ke sistem? Kontainer akan otomatis dikunci ke JALUR MERAH (RED_LANE_CHECK) & notifikasi Bea Cukai aktif.',
            yes: 'Ya, Picu Alarm Tamper',
            tone: 'danger'
        },
        RESET_RESEAL: {
            title: 'Pasang Segel Ulang & Cabut Alarm Tamper',
            msg: 'Konfirmasi pemeriksaan fisik segel selesai dan pasang ulang Smart E-Seal baru (JT701)? Alarm merah Bea Cukai akan dicabut.',
            yes: 'Ya, Pasang Segel Ulang',
            tone: 'primary'
        }
    };
    const c = cfgMap[command] || cfgMap.UNLOCK;
    return window.cidpTriggerAction({
        title: c.title,
        target: sealId + ' • ' + containerNo,
        message: c.msg,
        confirmText: c.yes,
        cancelText: 'Batal',
        tone: c.tone,
        btn: btnEl,
        payload: {
            action: 'eseal_control',
            command: command,
            seal_id: sealId,
            container_number: containerNo
        }
    });
}

function remoteUnlockESeal(sealId, containerNo, btnEl = null) {
    return remoteEsealCmd('UNLOCK', sealId, containerNo, btnEl);
}

window.__cidpLastEsealReport = null;

window.printCurrentEsealReport = function(ctrParam = '') {
    const targetCtr = ctrParam || document.getElementById('xrayContainerSelect')?.value || customsData[0]?.no_kontainer || '<?= htmlspecialchars($defaultXrayCtr, ENT_QUOTES) ?>';
    window.open('document.php?type=eseal_bap&container=' + encodeURIComponent(targetCtr), '_blank');
};

function closeModal(id) { document.getElementById(id)?.classList.add('hidden'); }

function getCustomsExportData() {
    const headers = ['No. Daftar', 'Kontainer', 'Importir', 'Jalur', 'Status', 'No. SPPB', 'Status D/O'];
    const rows = [];
    document.querySelectorAll('#customsTable tbody tr.doc-row').forEach(row => {
        if (row.dataset.filteredOut !== '1') {
            const doc = customsData.find(d => d.id === parseInt(row.getAttribute('data-id'), 10));
            if (doc) rows.push([doc.no_daftar, doc.no_kontainer, doc.importir, doc.jalur, doc.status, doc.no_sppb, doc.do_status]);
        }
    });
    return { headers, rows };
}
function exportCustomsExcel() { const d = getCustomsExportData(); CIDPExport.toExcel(d.headers, d.rows, 'Bea Cukai CEISA', 'Laporan_Pabean_CIDP'); }
function exportCustomsPDF() { const d = getCustomsExportData(); CIDPExport.toPDF('Laporan Kepabeanan CEISA 4.0', d.headers, d.rows, 'Laporan_Pabean_CIDP'); }

setTimeout(() => {
    try {
        const p = new URLSearchParams(window.location.search);
        const searchParam = p.get('search') || p.get('ctr') || p.get('doc');
        if (searchParam) {
            const input = document.getElementById('customsSearchInput');
            if (input) {
                input.value = searchParam;
                window.filterCustomsTable();
            }
        }
    } catch (e) {}
}, 150);
</script>
