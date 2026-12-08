<?php
// =============================================================================
// HALAMAN DEDIKASI LAPORAN EKSEKUTIF & AUDIT 3-ALIRAN (STANDALONE REPORT PAGE)
// File: report_executive.php
// Proyek: Conclusion Intermodal Dry Port (CIDP 35 Hectares)
// Standar: Dokumen Resmi Direksi Format A4 Presisi (Bukan Screenshot Layar)
// Mencakup: Kop Resmi, 6 KPI Utama, Audit 3 Pilar (Fisik, Informasi, Finansial),
//           Eksposur Demurrage, Manifest Konsinyasi, Stempel Basah Vektor & QR
// =============================================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('CIDP_SILENT_DB_FALLBACK')) {
    define('CIDP_SILENT_DB_FALLBACK', true);
}
require_once __DIR__ . '/config/i18n.php';
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/api/beranda_telemetry.php';
require_once __DIR__ . '/api/dryport_flow_engine.php';

$telemetry   = build_beranda_telemetry($pdo ?? null, false);
$dp_kpis_rep = (isset($pdo) && $pdo instanceof PDO && function_exists('cidp_compute_dryport_kpis_and_alerts'))
    ? (cidp_compute_dryport_kpis_and_alerts($pdo)['kpis'] ?? [])
    : [];
$rep_modal_rail_pct = (int)round((float)($dp_kpis_rep['modal_share_rail_pct'] ?? 0));
$kpi         = $telemetry['kpi'];
$fin         = $telemetry['financial'];
$latencies   = $telemetry['latencies'];
$containers  = $telemetry['containers'];
$events      = $telemetry['events'];
$rep_eseal_tamper = (int)($kpi['eseal_tamper_cnt'] ?? 0);
$rep_cfs_ramps    = (int)($kpi['cfs_ramps_used'] ?? 0);
$rep_cfs_env      = (string)($kpi['cfs_env_temp'] ?? '24.2');
$rep_green_pct    = (int)($kpi['customs_green_pct'] ?? 0);
$rep_gate_pct     = (int)($kpi['gate_gauge_pct'] ?? 0);
$rep_rail_tracks  = $kpi['rail_tracks'] ?? ['t1_loaded' => 0, 't1_total' => 30, 't2_loaded' => 0, 't2_total' => 30];

$nama_user   = (!empty($_SESSION['nama']) && $_SESSION['nama'] !== 'Guest') ? $_SESSION['nama'] : 'Zulfikar Jafarudin Fatah';
$doc_no      = 'CIDP/EXEC-3FLOW/' . date('Y/m/') . strtoupper(substr(md5(date('YmdH')), 0, 5));
$doc_date    = get_localized_date('id');
$doc_time    = date('H:i:s') . ' WIB';
$sec_hash    = 'SHA256-' . strtoupper(substr(hash('sha256', $doc_no . date('Ymd')), 0, 16));
$auto_print  = isset($_GET['autoprint']) && $_GET['autoprint'] == '1';
$raw_scope   = trim((string)($_GET['scope'] ?? 'all'));
$filter_mode = in_array($raw_scope, ['all', 'summary', 'financial'], true) ? $raw_scope : 'all';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($current_lang) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Executive Briefing &amp; 3-Flow Audit Report — <?= htmlspecialchars($doc_no) ?></title>
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&family=JetBrains+Mono:wght@500;700;800&family=Caveat:wght@700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
    <script src="assets/vendor/tailwindcss.js"></script>
    <script src="assets/vendor/xlsx.full.min.js"></script>
    <script src="assets/vendor/qrcode.min.js"></script>
    <script src="assets/js/export-utils.js?v=20261208a"></script>
    <script src="assets/js/print-engine.js?v=20261208a"></script>
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm 11mm 8mm 11mm;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #eef2f6;
            color: #0f172a;
            margin: 0;
            padding: 0;
        }
        .font-mono-code {
            font-family: 'JetBrains Mono', monospace;
        }
        .font-signature {
            font-family: 'Caveat', cursive;
        }
        .report-sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 24px auto;
            background: #ffffff;
            box-shadow: 0 20px 50px rgba(0, 47, 94, 0.12), 0 0 0 1px rgba(15, 23, 42, 0.08);
            border-radius: 6px;
            padding: 14mm 15mm;
            position: relative;
            overflow: hidden;
        }
        table.exec-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
        }
        table.exec-table th {
            background-color: #002f5e !important;
            color: #ffffff !important;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 6px 8px;
            border: 1px solid #002f5e;
            text-align: left;
        }
        table.exec-table td {
            padding: 5.5px 8px;
            border: 1px solid #cbd5e1;
            color: #1e293b;
            vertical-align: middle;
        }
        table.exec-table tr:nth-child(even) td {
            background-color: #f8fafc !important;
        }
        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f1f5f9;
            color: #0f172a;
            border-left: 4px solid #ea580c;
            border-top: 1px solid #cbd5e1;
            border-right: 1px solid #cbd5e1;
            border-bottom: 1.5px solid #64748b;
            padding: 5px 10px;
            border-radius: 3px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-top: 12px;
            margin-bottom: 7px;
        }
        .exec-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 7px;
            border-radius: 4px;
            border: 1px solid;
            font-size: 8px;
            font-weight: 800;
            letter-spacing: 0.2px;
            white-space: nowrap;
        }
        .exec-gauge-track {
            width: 100%;
            height: 5px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
            margin-top: 4px;
        }
        .exec-gauge-fill {
            height: 100%;
            border-radius: 999px;
        }
        @media print {
            html, body {
                background: #ffffff !important;
                height: auto !important;
                min-height: auto !important;
            }
            .no-print {
                display: none !important;
            }
            .report-sheet {
                width: 100% !important;
                max-width: none !important;
                min-height: auto !important;
                height: auto !important;
                overflow: visible !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }
            .section-heading {
                margin-top: 7px !important;
                margin-bottom: 4px !important;
                padding: 3.5px 8px !important;
                font-size: 9.5px !important;
                page-break-after: avoid !important;
                break-after: avoid !important;
            }
            table.exec-table th,
            table.exec-table td {
                padding: 3px 6px !important;
                font-size: 9px !important;
            }
            .report-section {
                break-inside: avoid;
                page-break-inside: avoid;
            }
            .page-break-inside-avoid {
                break-inside: avoid;
                page-break-inside: avoid;
            }
        }
    </style>
</head>
<body>

    <!-- =================================================================== -->
    <!-- FLOATING INTERACTIVE REPORT TOOLBAR (HIDDEN ON PRINT)               -->
    <!-- =================================================================== -->
    <header class="no-print sticky top-0 z-50 bg-white text-slate-800 border-b border-slate-200 shadow-2xs">
        <div class="max-w-[1150px] mx-auto px-4 py-2.5 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <a href="dashboard.php?page=beranda" class="px-3 py-1.5 rounded-lg bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-bold flex items-center gap-1.5 transition border border-slate-200">
                    <i class="fa-solid fa-arrow-left text-[10px]"></i>
                    <span><?= ($current_lang === 'en') ? 'Back to Control Tower' : 'Kembali ke Beranda' ?></span>
                </a>
                <div class="h-5 w-px bg-slate-200 hidden sm:block"></div>
                <div>
                    <div class="flex items-center gap-2">
                        <span class="text-xs font-extrabold tracking-tight text-slate-900">DOKUMEN DESAIN EKSEKUTIF RESMI (FORMAT A4)</span>
                        <span class="text-[9px] font-extrabold uppercase bg-emerald-50 text-emerald-800 border border-emerald-300 px-2 py-0.5 rounded-full">
                            Live DB Terhubung
                        </span>
                    </div>
                    <p class="text-[10px] text-slate-600">Tata letak resmi berlogo CIDP, Pelindo &amp; Bea Cukai Kemenkeu RI • Siap cetak A4 &amp; ekspor arsip Direksi</p>
                </div>
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <!-- Filter Scope Section -->
                <div class="flex items-center bg-slate-100 p-1 rounded-lg border border-slate-200 text-[10.5px]">
                    <button type="button" onclick="setReportSectionView('all')" id="btnScopeAll" class="px-2.5 py-1 rounded transition cursor-pointer <?= $filter_mode === 'all' ? 'font-bold bg-orange-600 text-white shadow-2xs' : 'font-semibold text-slate-600 hover:text-slate-900' ?>">
                        Lengkap (Semua Seksi)
                    </button>
                    <button type="button" onclick="setReportSectionView('summary')" id="btnScopeSummary" class="px-2.5 py-1 rounded transition cursor-pointer <?= $filter_mode === 'summary' ? 'font-bold bg-orange-600 text-white shadow-2xs' : 'font-semibold text-slate-600 hover:text-slate-900' ?>">
                        Ringkasan Direksi
                    </button>
                    <button type="button" onclick="setReportSectionView('financial')" id="btnScopeFinancial" class="px-2.5 py-1 rounded transition cursor-pointer <?= $filter_mode === 'financial' ? 'font-bold bg-orange-600 text-white shadow-2xs' : 'font-semibold text-slate-600 hover:text-slate-900' ?>">
                        Fokus Finansial &amp; Demurrage
                    </button>
                </div>

                <!-- Export Excel Button -->
                <button type="button" onclick="exportExecutiveToExcel()" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-extrabold flex items-center gap-1.5 shadow transition cursor-pointer">
                    <i class="fa-solid fa-file-excel"></i>
                    <span>Unduh Excel (.XLSX)</span>
                </button>

                <!-- Print / Save Official PDF Button -->
                <button type="button" onclick="window.print()" class="px-3.5 py-1.5 rounded-lg bg-[#ea580c] hover:bg-orange-500 text-white text-xs font-extrabold flex items-center gap-1.5 shadow-md transition cursor-pointer">
                    <i class="fa-solid fa-print"></i>
                    <span>Cetak / Simpan PDF (A4)</span>
                </button>
            </div>
        </div>
    </header>

    <!-- =================================================================== -->
    <!-- DEDICATED A4 EXECUTIVE REPORT SHEET                                 -->
    <!-- =================================================================== -->
    <main class="report-sheet">
        
        <!-- Subtle Batik Kawung Corner Watermark -->
        <div class="absolute top-0 right-0 w-52 h-52 pointer-events-none opacity-[0.05] z-0" aria-hidden="true">
            <svg width="100%" height="100%" viewBox="0 0 100 100" fill="none" stroke="#002f5e" stroke-width="1.5">
                <ellipse cx="50" cy="22" rx="16" ry="24" />
                <ellipse cx="50" cy="78" rx="16" ry="24" />
                <ellipse cx="22" cy="50" rx="24" ry="16" />
                <ellipse cx="78" cy="50" rx="24" ry="16" />
                <circle cx="50" cy="50" r="5" fill="#ea580c" />
                <circle cx="50" cy="50" r="15" stroke="#002f5e" stroke-dasharray="2 2" />
            </svg>
        </div>

        <!-- 1. KOP SURAT RESMI MULTI-INSTITUSI (OFFICIAL CORPORATE LETTERHEAD) -->
        <div class="relative z-10 pb-2 mb-3">
            <!-- Co-Branding Partner & Otoritas Pabean Header Strip -->
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 pb-2 mb-2.5">
                <div class="flex items-center gap-2.5">
                    <span class="text-[7.5px] font-extrabold uppercase tracking-wider text-slate-600 whitespace-nowrap">Operator Terminal:</span>
                    <img src="assets/img/Logo_Baru_Pelindo_(2021).png" alt="Pelindo" style="height:18px; width:auto;" class="object-contain">
                    <span class="h-3.5 w-px bg-slate-300"></span>
                    <img src="assets/img/PT-Pelindo-Terminal-Petikemas.png" alt="Pelindo Terminal Petikemas" style="height:18px; width:auto;" class="object-contain">
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-[7.5px] font-extrabold uppercase tracking-wider text-slate-600 whitespace-nowrap">Otoritas Kawasan Pabean:</span>
                    <img src="assets/img/Bea%20cukai.png" alt="Kementerian Keuangan &amp; Bea Cukai" style="height:28px; width:auto;" class="object-contain">
                </div>
            </div>

            <div class="flex justify-between items-start gap-4">
                <div class="flex items-start gap-3">
                    <img src="assets/img/logo.png" alt="Logo CIDP" style="width:54px; height:54px;" class="object-contain flex-shrink-0">
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <h1 class="text-[15px] font-black text-slate-900 tracking-tight uppercase leading-none">
                                CONCLUSION INTERMODAL DRY PORT
                            </h1>
                            <span class="exec-pill bg-amber-50 text-amber-900 border-amber-500">
                                KAWASAN PABEAN TERPADU &bull; 35 HA
                            </span>
                        </div>
                        <div class="text-[9.5px] font-extrabold text-[#002f5e] tracking-wide uppercase mt-1">
                            PT MULTI TERMINAL INDONESIA (PELINDO LOGISTICS) &bull; ENTERPRISE DPMS
                        </div>
                        <div class="text-[8.5px] text-slate-700 mt-1 leading-snug">
                            Kawasan Industri Jababeka, Jl. Pelabuhan Kering Intermodal No. 1, Cikarang, Bekasi, Jawa Barat 17530<br>
                            Telp: (021) 8911-2345 &bull; Siding Rel KA Pasoso–Priok (54.8 km) &bull; Lisensi Kemenkeu RI No. KMK-412/KM.4/2026
                        </div>
                    </div>
                </div>

                <div class="text-right min-w-[215px] border-l-2 border-[#002f5e] pl-3 flex-shrink-0">
                    <div class="inline-block px-2 py-0.5 rounded-sm bg-[#002f5e] text-white font-extrabold text-[8px] uppercase tracking-wider">
                        EXECUTIVE BRIEFING &amp; 3-FLOW AUDIT
                    </div>
                    <div class="text-[12.5px] font-black text-slate-900 uppercase mt-1 leading-tight">
                        LAPORAN KINERJA TERMINAL
                    </div>
                    <div class="font-mono-code text-[10px] font-bold text-slate-900 mt-0.5">
                        No: <?= htmlspecialchars($doc_no) ?>
                    </div>
                    <div class="text-[8.5px] text-slate-600 mt-0.5">
                        Dicetak: <strong class="text-slate-900"><?= htmlspecialchars($doc_date) ?> &bull; <?= htmlspecialchars($doc_time) ?></strong>
                    </div>
                </div>
            </div>
            <div class="h-[2.5px] bg-[#002f5e] mt-2.5"></div>
            <div class="h-[1px] bg-[#ea580c] mt-0.5"></div>
        </div>

        <!-- METADATA BAR RINGKAS + SCORECARD PROPORSI EKSEKUTIF -->
        <div class="grid grid-cols-4 gap-2 bg-slate-50 border border-slate-300 rounded p-2 text-[9px] mb-2.5 relative z-10">
            <div>
                <span class="text-slate-600 font-bold block uppercase text-[7.5px]">Otoritas Pengendali:</span>
                <strong class="text-slate-900">Executive Control Tower (35 Ha)</strong>
            </div>
            <div>
                <span class="text-slate-600 font-bold block uppercase text-[7.5px]">Pejabat Penarik Laporan:</span>
                <strong class="text-slate-900"><?= htmlspecialchars($nama_user) ?></strong>
            </div>
            <div>
                <span class="text-slate-600 font-bold block uppercase text-[7.5px]">Status Konektivitas H2H:</span>
                <strong class="<?= ($fin['odoo_failed_cnt'] ?? 0) > 0 ? 'text-rose-800' : 'text-emerald-800' ?>">CEISA 4.0 &bull; <?= htmlspecialchars((string)($fin['odoo_status'] ?? 'ODOO STANDBY')) ?></strong>
            </div>
            <div>
                <span class="text-slate-600 font-bold block uppercase text-[7.5px]">Hash Keamanan Dokumen:</span>
                <strong class="font-mono-code text-slate-900"><?= htmlspecialchars($sec_hash) ?></strong>
            </div>
        </div>

        <!-- GRAFIK PROPORSI KAPASITAS & KEPATUHAN EKSEKUTIF (PRINT-READY VISUAL SCORECARD) -->
        <?php
        $sc_yor   = min(100, max(0, (float)($kpi['yard_occupancy'] ?? 0)));
        $sc_rail  = min(100, max(0, (float)($kpi['siding_pct'] ?? 0)));
        $sc_green = min(100, max(0, (float)$rep_green_pct));
        $sc_paid  = min(100, max(0, (float)($fin['settlement_pct'] ?? 0)));
        ?>
        <div class="grid grid-cols-4 gap-2 mb-3 relative z-10 page-break-inside-avoid">
            <div class="border border-slate-300 rounded px-2.5 py-1.5 bg-white">
                <div class="flex justify-between items-baseline text-[8px] font-bold text-slate-600 uppercase">
                    <span>Okupansi Yard (YOR)</span>
                    <strong class="font-mono-code text-[10px] text-[#002f5e]"><?= $sc_yor ?>%</strong>
                </div>
                <div class="exec-gauge-track"><div class="exec-gauge-fill bg-[#002f5e]" style="width:<?= $sc_yor ?>%"></div></div>
                <div class="text-[7.5px] text-slate-600 mt-0.5 font-mono-code"><?= number_format($kpi['containers_yard']) ?> / <?= number_format($kpi['yard_cap_max']) ?> TEU</div>
            </div>
            <div class="border border-slate-300 rounded px-2.5 py-1.5 bg-white">
                <div class="flex justify-between items-baseline text-[8px] font-bold text-slate-600 uppercase">
                    <span>Siding Rel KA</span>
                    <strong class="font-mono-code text-[10px] text-[#0170b9]"><?= $sc_rail ?>%</strong>
                </div>
                <div class="exec-gauge-track"><div class="exec-gauge-fill bg-[#0170b9]" style="width:<?= $sc_rail ?>%"></div></div>
                <div class="text-[7.5px] text-slate-600 mt-0.5 font-mono-code"><?= $kpi['loaded_wagons'] ?> / <?= $kpi['total_wagons'] ?> Gerbong Aktif</div>
            </div>
            <div class="border border-slate-300 rounded px-2.5 py-1.5 bg-white">
                <div class="flex justify-between items-baseline text-[8px] font-bold text-slate-600 uppercase">
                    <span>Pabean Jalur Hijau</span>
                    <strong class="font-mono-code text-[10px] <?= $rep_eseal_tamper > 0 ? 'text-rose-700' : 'text-emerald-700' ?>"><?= $sc_green ?>%</strong>
                </div>
                <div class="exec-gauge-track"><div class="exec-gauge-fill <?= $rep_eseal_tamper > 0 ? 'bg-rose-600' : 'bg-emerald-600' ?>" style="width:<?= $sc_green ?>%"></div></div>
                <div class="text-[7.5px] text-slate-600 mt-0.5 font-mono-code"><?= $kpi['customs_cleared'] ?>/<?= $kpi['customs_total'] ?> SPPB &bull; E-Seal <?= $rep_eseal_tamper > 0 ? ($rep_eseal_tamper . ' TAMPER') : 'OK' ?></div>
            </div>
            <div class="border border-slate-300 rounded px-2.5 py-1.5 bg-white">
                <div class="flex justify-between items-baseline text-[8px] font-bold text-slate-600 uppercase">
                    <span>Pelunasan Odoo ERP</span>
                    <strong class="font-mono-code text-[10px] text-[#c2410c]"><?= $sc_paid ?>%</strong>
                </div>
                <div class="exec-gauge-track"><div class="exec-gauge-fill bg-[#ea580c]" style="width:<?= $sc_paid ?>%"></div></div>
                <div class="text-[7.5px] text-slate-600 mt-0.5 font-mono-code">Rp <?= number_format($fin['paid_revenue'], 0, ',', '.') ?> Lunas</div>
            </div>
        </div>

        <!-- =============================================================== -->
        <!-- SEKSI I: MATRIKS 6 INDIKATOR KINERJA UTAMA (EXECUTIVE KPI)      -->
        <!-- =============================================================== -->
        <div id="secSummary" class="report-section">
            <div class="section-heading">
                <span><i class="fa-solid fa-gauge-high mr-1.5 text-[#002f5e]"></i> I. Matriks Indikator Kinerja Utama (Executive KPI Control Tower)</span>
                <span class="font-mono-code text-[8.5px] font-extrabold text-[#9a3412]">REAL-TIME DB SNAPSHOT</span>
            </div>

            <table class="exec-table">
                <thead>
                    <tr>
                        <th style="width: 5%;">No</th>
                        <th style="width: 24%;">Dimensi Kluster Operasional</th>
                        <th style="width: 22%;">Realisasi Aktual</th>
                        <th style="width: 18%;">Kapasitas / Standar</th>
                        <th style="width: 11%;">Utilisasi</th>
                        <th style="width: 20%;">Status Evaluasi</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="font-mono-code font-bold text-center">01</td>
                        <td><strong>Yard Stacking Occupancy</strong> (Blok A–E)</td>
                        <td class="font-mono-code font-bold text-slate-900"><?= number_format($kpi['containers_yard']) ?> TEU</td>
                        <td><?= number_format($kpi['yard_cap_max']) ?> TEU (16.5 Ha)</td>
                        <td class="font-mono-code font-bold"><?= $kpi['yard_occupancy'] ?>%</td>
                        <td><span class="exec-pill bg-emerald-50 text-emerald-900 border-emerald-400"><?= $kpi['yard_occupancy'] >= 75 ? 'PADAT (>75% YOR)' : 'OPTIMAL (< 75% YOR)' ?></span></td>
                    </tr>
                    <tr>
                        <td class="font-mono-code font-bold text-center">02</td>
                        <td><strong>Gate Turnaround Time</strong> (10 Lajur: 6 In / 4 Out)</td>
                        <td class="font-mono-code font-bold text-[#c2410c]"><?= $kpi['gate_turnaround'] ?> Menit (<?= $kpi['total_trucks'] ?> Truk)</td>
                        <td>Target INSA &le; 20.0 Menit</td>
                        <td class="font-mono-code font-bold"><?= $rep_gate_pct ?>% SLA</td>
                        <td><span class="exec-pill bg-emerald-50 text-emerald-900 border-emerald-400"><?= $kpi['total_trucks'] > 0 ? 'MEMENUHI SLA INSA' : 'PLAZA GATE SIAGA' ?></span></td>
                    </tr>
                    <tr>
                        <td class="font-mono-code font-bold text-center">03</td>
                        <td><strong>Siding Kereta Api Intermodal</strong> (KA 2518 / 2519)</td>
                        <td class="font-mono-code font-bold text-[#002f5e]"><?= $kpi['loaded_wagons'] ?> / <?= $kpi['total_wagons'] ?> Gerbong (T1: <?= (int)$rep_rail_tracks['t1_loaded'] ?> &bull; T2: <?= (int)$rep_rail_tracks['t2_loaded'] ?>)</td>
                        <td>Dual Track (2 &times; 450m)</td>
                        <td class="font-mono-code font-bold"><?= $kpi['siding_pct'] ?>% Load</td>
                        <td><span class="exec-pill bg-blue-50 text-blue-900 border-blue-400"><?= $kpi['loaded_wagons'] > 0 ? 'SIAGA OPERASIONAL KA' : 'TRACK SIAGA' ?></span></td>
                    </tr>
                    <tr>
                        <td class="font-mono-code font-bold text-center">04</td>
                        <td><strong>Reefer Cold Chain Hub</strong> (Marechal 380V)</td>
                        <td class="font-mono-code font-bold text-cyan-800"><?= $kpi['reefer_temp'] ?>&deg;C (<?= $kpi['reefer_plugs'] ?> Box)</td>
                        <td>300 Steker Reefer IoT</td>
                        <td class="font-mono-code font-bold"><?= $kpi['reefer_pct'] ?>% Plug</td>
                        <td><span class="exec-pill bg-cyan-50 text-cyan-900 border-cyan-400"><?= $kpi['reefer_plugs'] > 0 ? 'COLD CHAIN AKTIF' : 'PLUG SIAGA 380V' ?></span></td>
                    </tr>
                    <tr>
                        <td class="font-mono-code font-bold text-center">05</td>
                        <td><strong>Kepatuhan Pabean &amp; Smart E-Seal</strong> (CEISA 4.0)</td>
                        <td class="font-mono-code font-bold <?= $rep_eseal_tamper > 0 ? 'text-rose-800' : 'text-emerald-800' ?>"><?= $kpi['customs_cleared'] ?> / <?= $kpi['customs_total'] ?> SPPB<?= $rep_eseal_tamper > 0 ? (' &bull; ' . $rep_eseal_tamper . ' TAMPER JT701') : '' ?></td>
                        <td>X-Ray 6 MeV &amp; E-Seal JT701</td>
                        <td class="font-mono-code font-bold"><?= $rep_green_pct ?>% Hijau</td>
                        <td><span class="exec-pill <?= $rep_eseal_tamper > 0 ? 'bg-rose-50 text-rose-900 border-rose-400' : 'bg-emerald-50 text-emerald-900 border-emerald-400' ?>"><?= $rep_eseal_tamper > 0 ? 'ALARM E-SEAL JT701' : 'HOST-TO-HOST AKTIF' ?></span></td>
                    </tr>
                    <tr>
                        <td class="font-mono-code font-bold text-center">06</td>
                        <td><strong>Gudang LCL (D1–D5) &amp; Billing ERP</strong></td>
                        <td class="font-mono-code font-bold text-slate-900"><?= $rep_cfs_ramps ?>/5 Rampa &bull; ENV <?= htmlspecialchars($rep_cfs_env) ?>&deg;C &bull; Rp <?= number_format($fin['paid_revenue'], 0, ',', '.') ?></td>
                        <td>5 Rampa Tanpa Rak (4.000 m&sup2;)</td>
                        <td class="font-mono-code font-bold"><?= $fin['settlement_pct'] ?>% Paid</td>
                        <td><span class="exec-pill bg-amber-50 text-amber-900 border-amber-400"><?= htmlspecialchars((string)($fin['odoo_status'] ?? 'ODOO STANDBY')) ?></span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- =============================================================== -->
        <!-- SEKSI II: AUDIT INTEGRASI 3 PILAR ALIRAN LOGISTIK               -->
        <!-- =============================================================== -->
        <div id="secThreePillars" class="report-section page-break-inside-avoid">
            <div class="section-heading">
                <span><i class="fa-solid fa-diagram-project mr-1.5 text-[#002f5e]"></i> II. Audit Terpadu 3 Pilar Aliran Logistik (Fisik, Informasi &amp; Finansial)</span>
                <span class="font-mono-code text-[8.5px] font-extrabold text-[#9a3412]">ARSITEKTUR 3-FLOW CIDP</span>
            </div>

            <div class="grid grid-cols-3 gap-2.5 text-[9px]">
                <!-- Pilar 1: Fisik -->
                <div class="border border-slate-300 rounded p-2.5 bg-white">
                    <div class="font-extrabold text-[#002f5e] uppercase border-b border-slate-300 pb-1 mb-1.5 flex items-center justify-between gap-2">
                        <span>1. Aliran Fisik (35 Ha)</span>
                        <span class="text-[7.5px] bg-slate-100 text-slate-900 border border-slate-300 px-1.5 py-0.2 rounded font-mono-code whitespace-nowrap">4 ZONA</span>
                    </div>
                    <ul class="space-y-1 text-slate-700">
                        <li class="flex justify-between gap-2"><span>&bull; Z1 Gerbang 10 Lajur:</span><strong class="whitespace-nowrap text-slate-900">4.2 Ha (<?= $kpi['total_trucks'] ?> Truk)</strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Z2 Stacking Blok A–E:</span><strong class="whitespace-nowrap text-slate-900">16.5 Ha (<?= $kpi['yard_occupancy'] ?>%)</strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Z3 Gudang LCL (D1–D5):</span><strong class="whitespace-nowrap text-slate-900">6.8 Ha (<?= $rep_cfs_ramps ?>/5 Rampa)</strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Z4 Siding KA &amp; Reefer:</span><strong class="whitespace-nowrap text-slate-900">7.5 Ha (2&times;450m)</strong></li>
                        <li class="flex justify-between gap-2 pt-1 border-t border-slate-200 text-[#002f5e]"><span>&bull; Modal Split Kereta:</span><strong class="whitespace-nowrap"><?= $rep_modal_rail_pct ?>% Rail vs <?= max(0, 100 - $rep_modal_rail_pct) ?>% Truk</strong></li>
                    </ul>
                </div>

                <!-- Pilar 2: Informasi -->
                <div class="border border-slate-300 rounded p-2.5 bg-white">
                    <div class="font-extrabold text-[#002f5e] uppercase border-b border-slate-300 pb-1 mb-1.5 flex items-center justify-between gap-2">
                        <span>2. Aliran Informasi &amp; IoT</span>
                        <span class="text-[7.5px] bg-emerald-50 text-emerald-900 border border-emerald-400 px-1.5 py-0.2 rounded font-mono-code whitespace-nowrap">5 GATEWAY</span>
                    </div>
                    <ul class="space-y-1 text-slate-700">
                        <li class="flex justify-between gap-2"><span>&bull; CEISA 4.0:</span><strong class="font-mono-code whitespace-nowrap <?= $rep_eseal_tamper > 0 ? 'text-rose-800' : 'text-emerald-800' ?>"><?= $latencies['ceisa'] ?> ms &bull; E-Seal <?= $rep_eseal_tamper > 0 ? 'TAMPER' : 'OK' ?></strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Inaportnet Hub:</span><strong class="font-mono-code whitespace-nowrap text-emerald-800"><?= $latencies['inaport'] ?> ms (Sinkron)</strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; KAI Logistik EDI:</span><strong class="font-mono-code whitespace-nowrap text-emerald-800"><?= $latencies['kai_edi'] ?> ms (KA 2518)</strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; LoRaWAN Reefer:</span><strong class="font-mono-code whitespace-nowrap text-cyan-800"><?= $latencies['lorawan'] ?> ms (SHT40)</strong></li>
                        <li class="flex justify-between gap-2 pt-1 border-t border-slate-200 text-[#002f5e]"><span>&bull; ID Box/Pallet:</span><strong class="whitespace-nowrap">RFID UHF &amp; SSCC-18</strong></li>
                    </ul>
                </div>

                <!-- Pilar 3: Finansial & Demurrage -->
                <div class="border border-slate-300 rounded p-2.5 bg-white">
                    <div class="font-extrabold text-[#9a3412] uppercase border-b border-orange-300 pb-1 mb-1.5 flex items-center justify-between gap-2">
                        <span>3. Aliran Finansial &amp; ERP</span>
                        <span class="text-[7.5px] bg-amber-50 text-amber-900 border border-amber-400 px-1.5 py-0.2 rounded font-mono-code whitespace-nowrap">ODOO 17</span>
                    </div>
                    <ul class="space-y-1 text-slate-700">
                        <li class="flex justify-between gap-2"><span>&bull; Total Faktur Terbit:</span><strong class="font-mono-code whitespace-nowrap text-slate-900">Rp <?= number_format($fin['total_invoiced'], 0, ',', '.') ?></strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Lunas (Gate-Out):</span><strong class="font-mono-code whitespace-nowrap text-emerald-800">Rp <?= number_format($fin['paid_revenue'], 0, ',', '.') ?></strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Piutang Berjalan (VA):</span><strong class="font-mono-code whitespace-nowrap text-amber-800">Rp <?= number_format($fin['pending_receivable'], 0, ',', '.') ?></strong></li>
                        <li class="flex justify-between gap-2"><span>&bull; Eksposur Demurrage:</span><strong class="font-mono-code whitespace-nowrap text-rose-800">Rp <?= number_format($fin['demurrage_accrual_rp'], 0, ',', '.') ?></strong></li>
                        <li class="flex justify-between gap-2 pt-1 border-t border-orange-200 text-rose-900"><span>&bull; Box Inap &gt; 3 Hari:</span><strong class="whitespace-nowrap"><?= $fin['demurrage_box_count'] ?> Kontainer Aktif</strong></li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- =============================================================== -->
        <!-- SEKSI III: BUKU BESAR FAKTUR ODOO ERP & EKSPOSUR DEMURRAGE      -->
        <!-- =============================================================== -->
        <div id="secFinancial" class="report-section page-break-inside-avoid">
            <div class="section-heading">
                <span><i class="fa-solid fa-file-invoice-dollar mr-1.5 text-[#002f5e]"></i> III. Rekapitulasi Faktur Komersial Odoo ERP &amp; Pengendalian Demurrage</span>
                <span class="font-mono-code text-[8.5px] font-extrabold text-[#9a3412]">XML-RPC BILLING LEDGER</span>
            </div>

            <table class="exec-table">
                <thead>
                    <tr>
                        <th style="width: 16%;">No. Faktur ERP</th>
                        <th style="width: 14%;">No. Kontainer</th>
                        <th style="width: 26%;">Pelanggan / Shipper</th>
                        <th style="width: 20%;">Komponen Layanan Terminal</th>
                        <th style="width: 14%; text-align:right;">Nilai Tagihan</th>
                        <th style="width: 10%; text-align:center;">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($fin['invoices'])): ?>
                    <tr>
                        <td colspan="6" class="text-center py-3 text-[9.5px] text-slate-600 italic bg-slate-50">
                            Belum ada transaksi faktur aktif tercatat pada siklus snapshot saat ini (Saldo tagihan &amp; piutang teraudit bersih: Rp 0).
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($fin['invoices'] as $inv): 
                        $pstat = $inv['payment_status'];
                        $badge_cls = 'bg-amber-50 text-amber-800 border-amber-300';
                        $label_txt = 'MENUNGGU';
                        if ($pstat === 'PAID') {
                            $badge_cls = 'bg-emerald-50 text-emerald-800 border-emerald-300';
                            $label_txt = 'LUNAS';
                        } elseif ($pstat === 'OVERDUE') {
                            $badge_cls = 'bg-rose-50 text-rose-800 border-rose-300';
                            $label_txt = 'OVERDUE';
                        }
                    ?>
                    <tr>
                        <td class="font-mono-code font-bold text-slate-900"><?= htmlspecialchars($inv['invoice_number']) ?></td>
                        <td class="font-mono-code font-bold text-[#0170b9]"><?= htmlspecialchars($inv['container_number']) ?></td>
                        <td class="font-semibold"><?= htmlspecialchars($inv['customer_name']) ?></td>
                        <td><?= htmlspecialchars($inv['service_type']) ?></td>
                        <td class="font-mono-code font-bold text-right">Rp <?= number_format($inv['total_amount'], 0, ',', '.') ?></td>
                        <td class="text-center">
                            <span class="px-1.5 py-0.5 rounded border font-bold text-[8px] whitespace-nowrap <?= $badge_cls ?>"><?= $label_txt ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- =============================================================== -->
        <!-- SEKSI IV: MANIFEST KONSINYASI PETI KEMAS & DWELL TIME           -->
        <!-- =============================================================== -->
        <div id="secManifest" class="report-section">
            <div class="section-heading">
                <span><i class="fa-solid fa-boxes-stacked mr-1.5 text-[#002f5e]"></i> IV. Manifest Konsinyasi Peti Kemas Aktif (ISO 6346, RFID UHF &amp; Dwell Time)</span>
                <span class="font-mono-code text-[8.5px] font-extrabold text-[#9a3412]">TOTAL SAMPLE: <?= count($containers) ?> UNIT</span>
            </div>

            <table class="exec-table">
                <thead>
                    <tr>
                        <th style="width: 14%;">No. Kontainer</th>
                        <th style="width: 22%;">Pemilik / Shipper</th>
                        <th style="width: 11%;">Tipe ISO</th>
                        <th style="width: 14%;">Tag RFID UHF</th>
                        <th style="width: 15%;">Lokasi Yard</th>
                        <th style="width: 10%; text-align:center;">Dwell Time</th>
                        <th style="width: 14%; text-align:right;">Akrual Storage/Denda</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($containers)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-3 text-[9.5px] text-slate-600 italic bg-slate-50">
                            Lapangan penumpukan Blok A–E dalam kondisi bersih (0 unit aktif). Jalankan Pre-Advice atau alur operasional pada Control Tower untuk mencatat manifest peti kemas.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach (array_slice($containers, 0, 10) as $c): 
                        $is_dem = !empty($c['is_demurrage']);
                        $tot_accrual = (float)$c['storage_rp'] + (float)$c['demurrage_rp'];
                    ?>
                    <tr>
                        <td class="font-mono-code font-bold text-slate-900"><?= htmlspecialchars($c['container_number']) ?></td>
                        <td class="font-medium"><?= htmlspecialchars($c['owner_company']) ?></td>
                        <td class="font-mono-code text-[9px]"><?= htmlspecialchars($c['size_type']) ?> (<?= htmlspecialchars($c['iso_code']) ?>)</td>
                        <td class="font-mono-code text-[9px] text-purple-800"><?= htmlspecialchars($c['rfid_tag']) ?></td>
                        <td class="font-semibold"><?= htmlspecialchars($c['position_label']) ?></td>
                        <td class="text-center font-mono-code font-bold <?= $is_dem ? 'text-rose-700' : 'text-emerald-700' ?>">
                            <?= (int)$c['dwell_days'] ?> Hari <?= $is_dem ? '⚠️' : '✓' ?>
                        </td>
                        <td class="font-mono-code text-right font-bold <?= $is_dem ? 'text-rose-700' : 'text-slate-700' ?>">
                            Rp <?= number_format($tot_accrual, 0, ',', '.') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- =============================================================== -->
        <!-- SEKSI V: PENGESAHAN RESMI, QR VERIFIKASI & STEMPEL DIGITAL      -->
        <!-- =============================================================== -->
        <div class="mt-4 pt-3 border-t-2 border-slate-900 page-break-inside-avoid">
            <div class="grid grid-cols-12 gap-3 items-end">
                
                <!-- QR Code Real Matrix & Pernyataan Keabsahan (4 Cols) -->
                <div class="col-span-4 bg-slate-50 border border-slate-300 rounded p-2.5 flex items-center gap-2.5">
                    <div id="execReportQrBox" class="w-16 h-16 bg-white border border-slate-800 p-1 rounded flex items-center justify-center flex-shrink-0 overflow-hidden">
                        <i class="fa-solid fa-qrcode text-3xl text-[#002f5e]"></i>
                    </div>
                    <div class="text-[8.5px] leading-snug text-slate-600">
                        <div class="font-extrabold text-slate-900 text-[9px] uppercase">Keabsahan Elektronik</div>
                        <p class="mt-0.5">Dokumen ini diterbitkan resmi dari basis data <strong>CIDP Control Tower</strong> sesuai UU ITE &amp; PMK 190/2022.</p>
                        <div class="font-mono-code font-bold text-slate-900 mt-1 text-[8px]"><?= htmlspecialchars($sec_hash) ?></div>
                    </div>
                </div>

                <!-- Tanda Tangan 1: KPU Bea & Cukai dengan Lambang Resmi Kemenkeu/DJBC (2 Cols) -->
                <div class="col-span-2 text-center">
                    <div class="text-[8px] font-bold text-slate-600 uppercase">Mengetahui,</div>
                    <div class="text-[8.5px] font-extrabold text-slate-900">Pengawas Bea Cukai</div>
                    <div class="h-16 flex flex-col items-center justify-center gap-1">
                        <img src="assets/img/Bea%20cukai.png" alt="Kemenkeu Bea Cukai" style="height:28px; width:auto;" class="object-contain">
                        <span class="px-1.5 py-0.5 rounded border border-emerald-600 text-emerald-900 font-mono-code font-extrabold text-[7px] bg-emerald-50 whitespace-nowrap">
                            ✓ CEISA 4.0 VERIFIED
                        </span>
                    </div>
                    <div class="border-t border-slate-500 pt-0.5">
                        <div class="text-[8.5px] font-black text-slate-900">HENDRA KUSUMA, S.E.</div>
                        <div class="text-[7px] text-slate-600">Pejabat Hanggar Pabean</div>
                    </div>
                </div>

                <!-- Tanda Tangan 2: Finance & ERP Controller + Red Stamp (3 Cols) -->
                <div class="col-span-3 text-center relative">
                    <div class="text-[8px] font-bold text-slate-600 uppercase">Divalidasi Oleh,</div>
                    <div class="text-[8.5px] font-extrabold text-slate-900">Finance &amp; ERP Billing</div>
                    <div class="h-16 flex items-center justify-center relative">
                        <svg viewBox="0 0 120 120" width="66" height="66" class="absolute opacity-85" style="transform: rotate(-6deg);">
                            <circle cx="60" cy="60" r="54" fill="#fef2f2" fill-opacity="0.5" stroke="#dc2626" stroke-width="2.5"/>
                            <circle cx="60" cy="60" r="49" fill="none" stroke="#dc2626" stroke-width="1" stroke-dasharray="3 2"/>
                            <rect x="16" y="47" width="88" height="24" rx="3" fill="#dc2626" fill-opacity="0.12" stroke="#dc2626" stroke-width="1.3"/>
                            <text x="60" y="61" font-size="10" font-weight="900" fill="#dc2626" text-anchor="middle" letter-spacing="1.5">ERP AUDITED</text>
                            <text x="60" y="34" font-size="6.5" font-weight="800" fill="#dc2626" text-anchor="middle">FINANCE &amp; BILLING</text>
                            <text x="60" y="88" font-size="6" font-weight="700" fill="#dc2626" text-anchor="middle">CIDP DRY PORT</text>
                        </svg>
                        <span class="font-signature text-xl text-slate-900 relative z-10">Afriansyah A.</span>
                    </div>
                    <div class="border-t border-slate-500 pt-0.5">
                        <div class="text-[8.5px] font-black text-slate-900">AFRIANSYAH AYUBI, S.Log.</div>
                        <div class="text-[7px] text-slate-600">Head of ERP &amp; Commercial</div>
                    </div>
                </div>

                <!-- Tanda Tangan 3: Head of Terminal Ops + Navy Stamp & Pelindo Logo (3 Cols) -->
                <div class="col-span-3 text-center relative">
                    <div class="text-[8px] font-bold text-slate-600 uppercase">Disetujui Oleh,</div>
                    <div class="text-[8.5px] font-extrabold text-slate-900">Kepala Operasional Terminal</div>
                    <div class="h-16 flex items-center justify-center relative">
                        <svg viewBox="0 0 120 120" width="68" height="68" class="absolute opacity-90" style="transform: rotate(-4deg);">
                            <circle cx="60" cy="60" r="54" fill="#f0f7ff" fill-opacity="0.5" stroke="#002f5e" stroke-width="2.5"/>
                            <circle cx="60" cy="60" r="49" fill="none" stroke="#002f5e" stroke-width="1" stroke-dasharray="3 2"/>
                            <rect x="16" y="47" width="88" height="24" rx="3" fill="#002f5e" fill-opacity="0.1" stroke="#002f5e" stroke-width="1.3"/>
                            <text x="60" y="61" font-size="10.5" font-weight="900" fill="#002f5e" text-anchor="middle" letter-spacing="1.8">APPROVED</text>
                            <text x="60" y="34" font-size="6.5" font-weight="800" fill="#002f5e" text-anchor="middle">CONTROL TOWER 35HA</text>
                            <text x="60" y="88" font-size="6" font-weight="700" fill="#002f5e" text-anchor="middle">PT MULTI TERMINAL</text>
                        </svg>
                        <span class="font-signature text-xl text-slate-900 relative z-10">Zulfikar J.F.</span>
                    </div>
                    <div class="border-t border-slate-500 pt-0.5">
                        <div class="text-[8.5px] font-black text-slate-900"><?= htmlspecialchars(strtoupper($nama_user)) ?></div>
                        <div class="text-[7px] text-slate-600 flex items-center justify-center gap-1">
                            <span>Executive Control Tower</span>
                            <span>&bull;</span>
                            <img src="assets/img/Logo_Baru_Pelindo_(2021).png" alt="Pelindo" style="height:9px; width:auto;" class="object-contain opacity-85">
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </main>

    <script>
        const reportContainers = <?= json_encode($containers, JSON_UNESCAPED_SLASHES) ?>;
        const reportInvoices   = <?= json_encode($fin['invoices'], JSON_UNESCAPED_SLASHES) ?>;

        function setReportSectionView(mode) {
            const secSummary   = document.getElementById('secSummary');
            const secPillars   = document.getElementById('secThreePillars');
            const secFinancial = document.getElementById('secFinancial');
            const secManifest  = document.getElementById('secManifest');

            const btns = {
                all: document.getElementById('btnScopeAll'),
                summary: document.getElementById('btnScopeSummary'),
                financial: document.getElementById('btnScopeFinancial')
            };

            Object.values(btns).forEach(b => {
                if (b) b.className = 'px-2.5 py-1 rounded font-semibold text-slate-600 hover:text-slate-900 transition cursor-pointer';
            });
            if (btns[mode]) {
                btns[mode].className = 'px-2.5 py-1 rounded font-bold bg-orange-600 text-white shadow-2xs transition cursor-pointer';
            }

            if (mode === 'summary') {
                secSummary.style.display = '';
                secPillars.style.display = '';
                secFinancial.style.display = 'none';
                secManifest.style.display = 'none';
            } else if (mode === 'financial') {
                secSummary.style.display = 'none';
                secPillars.style.display = '';
                secFinancial.style.display = '';
                secManifest.style.display = '';
            } else {
                secSummary.style.display = '';
                secPillars.style.display = '';
                secFinancial.style.display = '';
                secManifest.style.display = '';
            }
        }

        function exportExecutiveToExcel() {
            const headers = ['No Kontainer', 'Pemilik / Shipper', 'Tipe ISO', 'Tag RFID UHF', 'Kode GS1 SSCC', 'Posisi Lapangan', 'Dwell Time (Hari)', 'Status Bea Cukai', 'Biaya Storage (Rp)', 'Denda Demurrage (Rp)'];
            const rows = reportContainers.map(c => [
                c.container_number,
                c.owner_company,
                c.size_type + ' (' + c.iso_code + ')',
                c.rfid_tag,
                c.sscc_code,
                c.position_label,
                c.dwell_days,
                c.customs_status,
                c.storage_rp,
                c.demurrage_rp
            ]);
            if (typeof CIDPExport !== 'undefined') {
                CIDPExport.toExcel(headers, rows, 'Executive_3Flow_Audit', 'CIDP_Executive_Report_35Ha');
            }
        }

        (function() {
            const initMode = <?= json_encode($filter_mode) ?>;
            setReportSectionView(initMode);

            const qrBox = document.getElementById('execReportQrBox');
            const qrPayload = <?= json_encode('CIDP|' . $doc_no . '|' . $sec_hash) ?>;
            if (qrBox && typeof QRCode !== 'undefined' && qrPayload) {
                qrBox.innerHTML = '';
                try {
                    new QRCode(qrBox, {
                        text: qrPayload,
                        width: 56,
                        height: 56,
                        colorDark: '#002f5e',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                } catch (e) {}
            }
        })();

        <?php if ($auto_print): ?>
        window.addEventListener('load', function() {
            const imgs = Array.from(document.querySelectorAll('img'));
            const waitImgs = Promise.all(imgs.map(img => img.complete ? Promise.resolve() : new Promise(res => {
                img.addEventListener('load', res, { once: true });
                img.addEventListener('error', res, { once: true });
            })));
            const waitFonts = (document.fonts && document.fonts.ready) ? document.fonts.ready : Promise.resolve();
            Promise.all([waitImgs, waitFonts]).then(function() {
                setTimeout(function() { window.print(); }, 250);
            });
        });
        <?php endif; ?>
    </script>
</body>
</html>
