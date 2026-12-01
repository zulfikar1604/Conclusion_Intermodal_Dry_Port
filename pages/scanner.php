<?php
// =============================================================================
// MODUL: SCANNER OPTIK MULTI-FORMAT — SSCC-18, GS1-128 & ISO 6346
// File: pages/scanner.php
// Proyek: Conclusion Intermodal Dry Port (CIDP) 35 Ha — Yard Management System
// Standardisasi: GS1 General Specifications v23, ISO 6346:2022, CEISA 4.0
// PIC : Naufal Andika Heditya (Business Analyst & QA Specialist)
// Arsitek: Zulfikar Jafarudin Fatah (Lead System Architect)
// Engine: Open Source html5-qrcode (GitHub: mebjas/html5-qrcode) + JsBarcode
// =============================================================================

$scanner_info = [
    'pic'    => 'Naufal Andika Heditya',
    'role'   => 'Business Analyst & QA Specialist',
    'desc'   => 'Pemindaian optik otomatis nomor kontainer ISO 6346, label palet GS1 SSCC-18, dan QR Code pabean CEISA 4.0 via kamera & upload berkas.',
    'icon'   => 'fa-barcode',
    'status' => 'Operasional — Engine Optik Terbuka Aktif'
];

// Tarik data kontainer, palet Gudang CFS, truk armada, & preadvice aktif dari database secara real-time
$known_containers = [];
$known_pallets = [];
$known_trucks = [];
$known_anomalies = [];
if (isset($pdo)) {
    try {
        $stmt = $pdo->query("SELECT id, container_number, iso_code, size_type, cargo_type, rfid_tag, sscc_code, seal_number, owner_company, block, bay, `row`, tier, customs_status, gross_weight_kg, status FROM containers ORDER BY id DESC");
        $known_containers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $known_containers = [];
    }
    try {
        $pstmt = $pdo->query("SELECT id, pallet_sscc, container_origin, commodity_name, consignee, category, carton_count, gross_weight_kg, cbm, rack_location, customs_doc, customs_status, status FROM cfs_pallets ORDER BY id DESC");
        $known_pallets = $pstmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $known_pallets = [];
    }
    try {
        $tstmt = $pdo->query("SELECT id, license_plate, rfid_tag, driver_name, company, job_type, container_number, target_block, do_number, weight_gross, status, gate_lane FROM trucks ORDER BY id DESC");
        $known_trucks = $tstmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $known_trucks = [];
    }
    try {
        $astmt = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, owner_company, anomaly_code, anomaly_title, seal_number, actual_seal_ocr, actual_container_ocr, status FROM preadvice WHERE anomaly_code IS NOT NULL AND anomaly_code <> '' ORDER BY id ASC LIMIT 8");
        $known_anomalies = $astmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $known_anomalies = [];
    }
    $known_preadvice = [];
    $unpaid_by_container = [];
    try {
        $known_preadvice = $pdo->query("SELECT pre_gate_code, truck_plate, container_number, owner_company, cargo_type, target_block, status, anomaly_code, anomaly_title FROM preadvice ORDER BY id DESC LIMIT 120")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
    try {
        $bst = $pdo->query("SELECT container_number, COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS amt, MAX(invoice_number) AS last_inv FROM billing_invoices WHERE payment_status <> 'PAID' GROUP BY container_number");
        foreach ($bst->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $unpaid_by_container[strtoupper((string)$br['container_number'])] = [
                'cnt' => (int)$br['cnt'],
                'amt' => (float)$br['amt'],
                'last_inv' => (string)$br['last_inv'],
            ];
        }
    } catch (Exception $e) {}
    $known_aidc_logs = [];
    try {
        $lStmt = $pdo->query("SELECT id, container_number, notes, created_at FROM yard_events WHERE event_type = 'AIDC_SCAN_AUDIT' ORDER BY id DESC LIMIT 25");
        foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $rawNote = (string)($lr['notes'] ?? '');
            $codeParsed = $lr['container_number'] ?: '-';
            $stdParsed = 'AIDC Audit DB';
            $cdParsed = 'VALID';
            if (preg_match('/Scanner AIDC \[([^\]]+)\]:\s*([^\s->]+)\s*->\s*([^\s(]+)/', $rawNote, $mm)) {
                $stdParsed = $mm[1];
                $codeParsed = $mm[2];
                $ver = strtoupper($mm[3]);
                $cdParsed = (strpos($ver, 'REJECT') !== false || strpos($ver, 'INVALID') !== false) ? 'INVALID' : 'VALID';
            }
            $known_aidc_logs[] = [
                'id'         => (int)$lr['id'],
                'time'       => date('H.i.s', strtotime((string)$lr['created_at'])),
                'code'       => $codeParsed,
                'standard'   => $stdParsed,
                'checkDigit' => $cdParsed,
                'entity'     => $lr['container_number'] ?: 'Eksternal / Umum',
                'status'     => 'TEREKAM DB',
                'dbSaved'    => true,
                'note'       => $rawNote,
            ];
        }
    } catch (Exception $e) {}
}
$total_db_identities = count($known_containers) + count($known_pallets) + count($known_trucks);
?>

<!-- Script Library Pendukung Open Source (Lokal dengan Fallback CDN) -->
<script src="assets/vendor/html5-qrcode.min.js"></script>
<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script src="assets/vendor/qrcode.min.js"></script>

<div class="space-y-3 animate-fadeIn pb-12">
    <!-- Header Modul: Executive Compact -->
    <div class="bg-white rounded-xl px-3.5 py-2.5 shadow-2xs border border-slate-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
        <div class="flex items-center space-x-2.5">
            <div class="w-7 h-7 rounded-lg bg-gradient-to-br from-orange-500 to-orange-600 text-white flex items-center justify-center text-xs shadow-xs flex-shrink-0">
                <i class="fa-solid fa-barcode"></i>
            </div>
            <div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <h1 class="text-[13px] font-extrabold text-slate-900 leading-tight">Scanner Optik SSCC-18, GS1 &amp; ISO 6346</h1>
                    <span class="px-1.5 py-0.5 rounded-md text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 flex items-center">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1 animate-pulse"></span>AIDC Active
                    </span>
                    <span class="px-1.5 py-0.5 rounded-md text-[9px] font-bold bg-orange-50 text-orange-700 border border-orange-200">
                        GS1-128 / SSCC-18
                    </span>
                    <span class="px-1.5 py-0.5 rounded-md text-[9px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                        ISO 6346 &amp; CEISA QR
                    </span>
                </div>
                <div class="text-[9px] font-bold text-orange-600 tracking-wider uppercase mt-0.5">Pemindai Barcode / QR • Validasi Check Digit • Integrasi YMS CIDP</div>
            </div>
        </div>

        <div class="flex items-center gap-1.5 flex-shrink-0">
            <a href="dashboard.php?page=twin" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-700 text-white font-bold text-[11px] rounded-lg transition flex items-center gap-1 shadow-2xs" title="Pantau Digital Twin 3D">
                <i class="fa-solid fa-cube text-[10px] text-amber-400"></i><span>Digital Twin 3D</span>
            </a>
        </div>
    </div>

    <!-- 4 Kartu KPI & Parameter Mutu (Micro Compact Grid) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2">
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-blue-300 transition">
            <div>
                <span class="text-[9px] font-bold uppercase text-slate-400 tracking-wider block">Total Pindai Sesi Ini</span>
                <span class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5 block" id="statScanCount">0 Box</span>
            </div>
            <div class="w-7 h-7 rounded-lg bg-blue-50 text-[#0170b9] flex items-center justify-center text-xs">
                <i class="fa-solid fa-expand"></i>
            </div>
        </div>
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-emerald-300 transition">
            <div>
                <span class="text-[9px] font-bold uppercase text-slate-400 tracking-wider block">Akurasi Validasi</span>
                <span class="text-[13.5px] font-extrabold text-emerald-700 tracking-tight leading-tight mt-0.5 block">99.8% (Valid)</span>
            </div>
            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-check-double"></i>
            </div>
        </div>
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-indigo-300 transition">
            <div>
                <span class="text-[9px] font-bold uppercase text-slate-400 tracking-wider block">Latensi Dekoder</span>
                <span class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5 block" id="statLatency">&lt; 85 ms</span>
            </div>
            <div class="w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-stopwatch"></i>
            </div>
        </div>
        <div class="bg-white rounded-xl p-2.5 border border-slate-200/80 shadow-2xs flex items-center justify-between hover:border-amber-300 transition">
            <div>
                <span class="text-[9px] font-bold uppercase text-slate-400 tracking-wider block">Identitas DB Terhubung</span>
                <span class="text-[13.5px] font-extrabold text-slate-900 tracking-tight leading-tight mt-0.5 block" id="statDbIdentities"><?= $total_db_identities ?> Kode Aktif</span>
                <span class="text-[9px] text-slate-400 font-mono"><?= count($known_containers) ?> Box &bull; <?= count($known_pallets) ?> Palet &bull; <?= count($known_trucks) ?> Truk</span>
            </div>
            <div class="w-7 h-7 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center text-xs">
                <i class="fa-solid fa-database"></i>
            </div>
        </div>
    </div>

    <!-- AREA UTAMA: KONSOL SCANNER & INSPECTOR HASIL (2 KOLOM) -->
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
        
        <!-- KOLOM KIRI: KONSOL PEMINDAI KAMERA & BERKAS (Span 7 Kolom) -->
        <div class="xl:col-span-7 bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4">
            
            <!-- Tab Mode Pemindaian -->
            <div class="flex items-center justify-between border-b border-gray-100 pb-3 flex-wrap gap-2">
                <div class="flex items-center space-x-1 sm:space-x-2">
                    <button onclick="switchScannerMode('webcam')" id="tabBtnWebcam" class="px-3.5 py-1.5 rounded-lg text-xs font-bold bg-[#0170b9] text-white shadow-xs transition-all flex items-center space-x-1.5">
                        <i class="fa-solid fa-video"></i>
                        <span>Kamera Langsung</span>
                    </button>
                    <button onclick="switchScannerMode('file')" id="tabBtnFile" class="px-3.5 py-1.5 rounded-lg text-xs font-medium text-gray-600 hover:text-gray-900 hover:bg-gray-100 transition-all flex items-center space-x-1.5">
                        <i class="fa-solid fa-file-image"></i>
                        <span>Unggah Gambar / Dokumen</span>
                    </button>
                    <button onclick="switchScannerMode('quick')" id="tabBtnQuick" class="px-3.5 py-1.5 rounded-lg text-xs font-medium text-gray-600 hover:text-gray-900 hover:bg-gray-100 transition-all flex items-center space-x-1.5">
                        <i class="fa-solid fa-bolt"></i>
                        <span>Uji Sampel Instan</span>
                    </button>
                </div>
                
                <!-- Suara Beep Toggle -->
                <button onclick="toggleAudioFeedback()" id="btnAudioToggle" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-gray-600 bg-gray-50 border border-gray-200 hover:bg-gray-100 flex items-center space-x-1.5" title="Aktifkan/Nonaktifkan Suara Beep">
                    <i class="fa-solid fa-volume-high text-blue-600" id="audioIcon"></i>
                    <span id="audioText">Audio: Aktif</span>
                </button>
            </div>

            <!-- MODE 1: LIVE WEBCAM SCANNER -->
            <div id="modeWebcam" class="space-y-4">
                <!-- Toolbar Kontrol Kamera -->
                <div class="flex items-center justify-between gap-2.5 flex-wrap bg-slate-50 p-3 rounded-xl border border-slate-200/80 text-xs">
                    <div class="flex items-center space-x-2 flex-1 min-w-[200px]">
                        <i class="ti ti-camera text-slate-500 text-base"></i>
                        <select id="cameraSelect" onchange="handleCameraSelectChange()" class="w-full bg-white border border-slate-200 text-slate-700 text-xs rounded-lg p-1.5 focus:ring-1 focus:ring-[#0170b9] focus:outline-none">
                            <option value="facing:environment">Kamera Belakang (Utama / Auto)</option>
                            <option value="facing:user">Kamera Depan (Selfie / Webcam)</option>
                        </select>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <button type="button" onclick="switchCameraFacing()" id="btnSwitchFacing" class="px-3 py-1.5 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-semibold rounded-lg transition-colors flex items-center gap-1.5 cursor-pointer" title="Ganti cepat antara kamera belakang dan kamera depan">
                            <i class="ti ti-camera-rotate text-sm text-[#0170b9]"></i>
                            <span id="facingModeLabel">Belakang</span>
                        </button>
                        <button type="button" onclick="toggleCameraMirror()" id="btnToggleMirror" class="px-2.5 py-1.5 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-semibold rounded-lg transition-colors flex items-center gap-1 cursor-pointer" title="Balik tampilan horizontal bila kamera depan terbalik (mirror)">
                            <i class="ti ti-flip-horizontal text-sm text-slate-500"></i>
                            <span id="mirrorStateLabel">Normal</span>
                        </button>
                        <button type="button" onclick="startCameraScanner()" id="btnStartCamera" class="px-3.5 py-1.5 bg-[#0170b9] hover:bg-[#004b87] text-white font-bold rounded-lg transition-colors flex items-center space-x-1.5 cursor-pointer">
                            <i class="ti ti-player-play text-xs"></i>
                            <span>Nyalakan Kamera</span>
                        </button>
                        <button type="button" onclick="stopCameraScanner()" id="btnStopCamera" class="hidden px-3.5 py-1.5 bg-red-600 hover:bg-red-700 text-white font-bold rounded-lg transition-colors flex items-center space-x-1.5 cursor-pointer">
                            <i class="ti ti-player-stop text-xs"></i>
                            <span>Matikan</span>
                        </button>
                    </div>
                </div>

                <!-- Box Viewport Kamera Video (Kotak 1:1 tanpa mirror agar pas di iOS/Android & QR/Barcode) -->
                <style>
                    #reader {
                        width: 100% !important;
                        height: 100% !important;
                    }
                    #reader__scan_region {
                        width: 100% !important;
                        height: 100% !important;
                        min-height: 240px !important;
                        display: flex !important;
                        align-items: center !important;
                        justify-content: center !important;
                    }
                    #reader video {
                        width: 100% !important;
                        height: 100% !important;
                        object-fit: cover !important;
                        border-radius: 0.75rem;
                        transform: none !important;
                        -webkit-transform: none !important;
                    }
                    #reader.cidp-flip-x video {
                        transform: scaleX(-1) !important;
                        -webkit-transform: scaleX(-1) !important;
                    }
                </style>
                <div class="relative w-full max-w-[360px] mx-auto aspect-square bg-slate-900 rounded-2xl overflow-hidden border-2 border-slate-200 flex items-center justify-center" id="scannerViewportBox">
                    
                    <!-- html5-qrcode video viewport container -->
                    <div id="reader" class="w-full h-full"></div>

                    <!-- Placeholder Sebelum Kamera Nyala -->
                    <div id="cameraStandbyPlaceholder" class="absolute inset-0 flex flex-col items-center justify-center p-5 text-center bg-white/95 text-slate-700 z-10 space-y-3">
                        <div class="w-14 h-14 rounded-2xl bg-slate-100 border border-slate-200 flex items-center justify-center text-2xl text-[#0170b9]">
                            <i class="ti ti-camera"></i>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-900">Kamera Belum Aktif</h3>
                            <p class="text-xs text-slate-500 mt-1">Arahkan barcode balok atau QR ke dalam kotak scan.</p>
                            <p id="cameraDiagnosticText" class="text-[11px] font-mono text-slate-400 mt-1.5"></p>
                        </div>
                        <button type="button" onclick="startCameraScanner()" class="px-4 py-2 bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold rounded-xl transition-colors flex items-center space-x-2 cursor-pointer">
                            <i class="ti ti-video text-sm"></i>
                            <span>Izinkan Akses Kamera</span>
                        </button>
                    </div>

                    <!-- Scanning Laser Beam Overlay Kotak 1:1 (Aktif saat kamera menyala) -->
                    <div id="scanLaserEffect" class="hidden absolute inset-0 pointer-events-none z-20 flex items-center justify-center p-8 sm:p-10">
                        <!-- Framing Corners Kotak -->
                        <div class="w-full aspect-square max-w-[260px] border-2 border-dashed border-blue-400/50 rounded-xl relative">
                            <div class="absolute -top-1 -left-1 w-6 h-6 border-t-4 border-l-4 border-blue-400"></div>
                            <div class="absolute -top-1 -right-1 w-6 h-6 border-t-4 border-r-4 border-blue-400"></div>
                            <div class="absolute -bottom-1 -left-1 w-6 h-6 border-b-4 border-l-4 border-blue-400"></div>
                            <div class="absolute -bottom-1 -right-1 w-6 h-6 border-b-4 border-r-4 border-blue-400"></div>
                            
                            <!-- Animated Red Laser Line -->
                            <div class="w-full h-0.5 bg-red-500 shadow-[0_0_12px_#ef4444] animate-bounce-slow absolute top-1/2 -translate-y-1/2"></div>
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-between text-[11px] text-gray-500 px-1">
                    <span class="flex items-center">
                        <i class="fa-solid fa-circle-info text-blue-500 mr-1.5"></i>
                        Arahkan barcode / QR code kontainer ke dalam kotak pembidik.
                    </span>
                    <span class="font-mono text-gray-400">html5-qrcode v2.3.8</span>
                </div>
            </div>

            <!-- MODE 2: UNGGAH GAMBAR / DOKUMEN -->
            <div id="modeFile" class="hidden space-y-4">
                <div class="border-2 border-dashed border-gray-300 hover:border-[#0170b9] rounded-2xl p-8 text-center transition-all bg-slate-50/50 hover:bg-blue-50/30 cursor-pointer" id="dropZone" onclick="document.getElementById('fileInput').click()">
                    <input type="file" id="fileInput" accept="image/*" class="hidden" onchange="handleFileScan(event)">
                    <div class="w-14 h-14 rounded-2xl bg-blue-50 text-[#0170b9] flex items-center justify-center text-2xl mx-auto mb-3 shadow-inner">
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                    </div>
                    <h3 class="text-sm font-bold text-gray-800">Tarik & Jatuhkan Gambar ke Sini</h3>
                    <p class="text-xs text-gray-500 mt-1 max-w-sm mx-auto">
                        Mendukung foto stiker kontainer, scan surat jalan (EIR), atau tangkapan layar barcode (PNG, JPG, WEBP).
                    </p>
                    <button type="button" onclick="event.stopPropagation(); document.getElementById('fileInput').click();" class="mt-4 px-4 py-2 bg-white border border-gray-200 text-gray-700 text-xs font-bold rounded-xl shadow-xs hover:bg-gray-50 transition cursor-pointer">
                        Pilih Berkas dari Komputer
                    </button>
                </div>
                
                <div id="fileScanPreviewBox" class="hidden p-3 bg-slate-50 rounded-xl border border-slate-200 flex items-center justify-between">
                    <div class="flex items-center space-x-3 overflow-hidden">
                        <img id="filePreviewImg" src="" alt="Preview" class="w-12 h-12 object-contain bg-white rounded-lg border border-gray-200 p-1">
                        <div class="truncate">
                            <p id="fileName" class="text-xs font-bold text-gray-800 truncate">foto_kontainer.jpg</p>
                            <span id="fileScanStatus" class="text-[10px] text-blue-600 font-semibold">Sedang menganalisis optik...</span>
                        </div>
                    </div>
                    <button onclick="clearFileScan()" class="text-gray-400 hover:text-red-500 p-2 text-sm transition">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                </div>
            </div>

            <!-- MODE 3: GENERATOR & PENGUJI KODE DINAMIS + SAMPEL CEPAT -->
            <div id="modeQuick" class="hidden space-y-4">
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5 space-y-3">
                    <div class="flex items-center justify-between gap-2 flex-wrap">
                        <div class="text-xs font-extrabold text-slate-800 flex items-center gap-1.5">
                            <i class="fa-solid fa-wand-magic-sparkles text-[#0170b9]"></i>
                            <span>Generator &amp; Uji Validasi Barcode / QR Kustom</span>
                        </div>
                        <span class="text-[10px] font-mono text-slate-500">Ketik kode bebas atau pilih dari DB untuk buat barcode &amp; cek keaslian</span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-2">
                        <select id="customGenType" onchange="fillSampleForCustomGen()" class="sm:col-span-4 bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs font-bold text-slate-700 focus:outline-none focus:border-[#0170b9]">
                            <option value="ISO">ISO 6346 Kontainer (Code-128)</option>
                            <option value="SSCC">GS1 SSCC-18 Palet (Code-128)</option>
                            <option value="ESEAL">CEISA 4.0 Smart E-Seal (QR)</option>
                            <option value="GATEPASS">Gate Pass Truk Trailer (QR)</option>
                        </select>
                        <input type="text" id="customGenInput" value="<?= htmlspecialchars($known_containers[0]['container_number'] ?? 'MSKU9182374') ?>" placeholder="Ketik kode kontainer / SSCC / QR..." class="sm:col-span-5 bg-white border border-slate-300 rounded-lg px-3 py-1.5 text-xs font-mono font-bold text-slate-900 focus:outline-none focus:border-[#0170b9]">
                        <button type="button" onclick="generateAndScanCustomCode(false)" class="sm:col-span-3 px-3 py-1.5 bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold rounded-lg transition cursor-pointer flex items-center justify-center gap-1.5">
                            <i class="fa-solid fa-barcode"></i>
                            <span>Buat &amp; Uji</span>
                        </button>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <div class="flex flex-wrap items-center gap-1.5 text-[10.5px]">
                            <button type="button" onclick="autoFixCheckDigitInput()" class="px-2.5 py-1 rounded-md bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold cursor-pointer">
                                <i class="fa-solid fa-calculator mr-1"></i>Hitung Check Digit Valid
                            </button>
                            <button type="button" onclick="corruptCheckDigitInput()" class="px-2.5 py-1 rounded-md bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold cursor-pointer">
                                <i class="fa-solid fa-bug mr-1"></i>Simulasikan Kode Palsu/Salah Digit
                            </button>
                        </div>
                        <button type="button" onclick="downloadCustomGeneratedPng()" class="px-2.5 py-1 rounded-md bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 text-[10.5px] font-bold cursor-pointer">
                            <i class="fa-solid fa-download mr-1 text-[#0170b9]"></i>Unduh Gambar PNG
                        </button>
                    </div>
                    <!-- Live Preview Box of Custom Generated Barcode / QR -->
                    <div id="customGenPreviewWrap" class="bg-white rounded-xl border border-slate-200 p-3 flex flex-col items-center justify-center min-h-[104px]">
                        <svg id="customGenBarcodeSvg" class="max-w-full h-auto"></svg>
                        <div id="customGenQrDiv" class="hidden mx-auto"></div>
                    </div>
                </div>
            </div>

        </div>

        <!-- KOLOM KANAN: INSPECTOR HASIL VERIFIKASI & METADATA LOGISTIK (Span 5 Kolom) -->
        <div class="xl:col-span-5 bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4">
            
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <div class="flex items-center space-x-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-blue-500"></span>
                    <h3 class="text-xs font-bold uppercase tracking-wider text-gray-700">Inspector Hasil Pemindaian</h3>
                </div>
                <span id="inspectFormatBadge" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-100 text-gray-600 border border-gray-200 font-mono">
                    MENUNGGU SCAN
                </span>
            </div>

            <!-- Kartu Status Dekode Utama -->
            <div id="inspectEmptyState" class="py-12 px-4 text-center text-gray-400 space-y-2">
                <div class="w-12 h-12 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-center text-xl text-gray-300 mx-auto">
                    <i class="fa-solid fa-barcode"></i>
                </div>
                <p class="text-xs font-medium text-gray-500">Belum ada barcode/QR yang dipindai</p>
                <p class="text-[11px] text-gray-400 max-w-xs mx-auto">
                    Nyalakan kamera atau pilih uji sampel di sebelah kiri untuk melihat rincian dekonstruksi metadata.
                </p>
            </div>

            <div id="inspectResultCard" class="hidden space-y-4 animate-fadeIn">
                <!-- Raw Code Box -->
                <div class="bg-slate-900 text-white border border-slate-800 rounded-xl p-3.5 space-y-1 relative group shadow-xs">
                    <div class="flex items-center justify-between text-[10px] text-slate-400">
                        <span class="uppercase tracking-wider font-mono">Decoded Raw String</span>
                        <button onclick="copyRawCode()" class="hover:text-white transition cursor-pointer" title="Salin Kode">
                            <i class="fa-regular fa-copy"></i>
                        </button>
                    </div>
                    <p id="inspectRawText" class="font-mono font-bold text-sm sm:text-base text-emerald-400 break-all leading-tight"></p>
                    <span id="inspectStandardLabel" class="text-[10px] text-slate-300 block mt-1 font-medium"></span>
                </div>

                <!-- Hasil Audit Check Digit & Integritas -->
                <div class="p-3 rounded-xl border flex items-center justify-between text-xs" id="inspectCheckDigitBox">
                    <div class="flex items-center space-x-2">
                        <i class="fa-solid fa-shield-check text-base" id="inspectCheckDigitIcon"></i>
                        <div>
                            <strong id="inspectCheckDigitTitle" class="block leading-tight">Check Digit Valid</strong>
                            <span id="inspectCheckDigitDesc" class="text-[10px] text-gray-500">Algoritma Modulo 10 / ISO 6346 Sesuai</span>
                        </div>
                    </div>
                    <span id="inspectCheckDigitBadge" class="px-2 py-0.5 rounded text-[10px] font-bold">PASSED</span>
                </div>

                <!-- Dekonstruksi Field Metadata GS1 / ISO -->
                <div class="bg-gray-50/70 rounded-xl p-3.5 border border-gray-100 space-y-2 text-xs">
                    <span class="text-[10px] uppercase font-bold text-gray-400 block tracking-wider">Dekonstruksi Struktur Data:</span>
                    <div class="space-y-1.5" id="inspectFieldList">
                        <!-- Populated by JS -->
                    </div>
                </div>

                <!-- Pencocokan Basis Data Yard (YMS Cross-Reference) -->
                <div class="p-3.5 rounded-xl border border-blue-100 bg-blue-50/40 space-y-2 text-xs" id="inspectYmsBox">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] uppercase font-bold text-blue-700 tracking-wider flex items-center">
                            <i class="fa-solid fa-server mr-1.5"></i>Status Database CIDP
                        </span>
                        <span id="inspectYmsStatusBadge" class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800">
                            TERDATA DI SISTEM
                        </span>
                    </div>
                    <div class="grid grid-cols-2 gap-2 text-[11px]" id="inspectYmsGrid">
                        <!-- Populated by JS -->
                    </div>
                </div>

                <!-- Tombol Aksi Lanjutan -->
                <div class="space-y-2 pt-1">
                    <button onclick="logCurrentScan()" class="w-full py-2 bg-[#0170b9] hover:bg-[#004b87] text-white text-xs font-bold rounded-xl transition-all shadow-xs flex items-center justify-center space-x-1.5">
                        <i class="fa-solid fa-bookmark text-[11px]"></i>
                        <span>Simpan ke Log Pemeriksaan QA</span>
                    </button>
                    <a id="btnGoToDenah" href="dashboard.php?page=twin" class="w-full py-2 bg-slate-100 hover:bg-slate-200 text-gray-700 text-xs font-bold rounded-xl transition-all flex items-center justify-center space-x-1.5">
                        <i class="fa-solid fa-cubes text-[11px] text-[#0170b9]"></i>
                        <span>Pantau Kawasan di Digital Twin 3D</span>
                    </a>
                </div>
            </div>

        </div>

    </div>

    <!-- ======================================================================= -->
    <!-- GALERI BARCODE & QR DINAMIS DARI DATABASE MYSQL + SKENARIO ANOMALI      -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-2xl p-5 sm:p-6 border border-gray-100 shadow-sm space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between border-b border-gray-100 pb-3.5 gap-3">
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h3 class="text-sm font-extrabold text-gray-900 flex items-center">
                        <i class="fa-solid fa-qrcode text-[#0170b9] mr-2"></i>
                        Galeri Barcode &amp; QR Dinamis (Live Database MySQL)
                    </h3>
                    <span id="galleryTotalBadge" class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        Sinkron DB Aktif
                    </span>
                </div>
                <p class="text-xs text-gray-500 mt-0.5">Menampilkan seluruh barcode Kontainer, Palet Gudang CFS, Smart E-Seal, Truk Gate Pass, serta Uji Kode Palsu/Anomali secara dinamis.</p>
            </div>

            <!-- Pencarian Cepat & Tombol Sinkronisasi Live -->
            <div class="flex items-center gap-2 flex-wrap">
                <div class="relative">
                    <i class="fa-solid fa-magnifying-glass text-slate-400 text-[11px] absolute left-2.5 top-1/2 -translate-y-1/2"></i>
                    <input type="text" id="gallerySearchInput" oninput="filterDynamicBarcodeGallery(true)" placeholder="Cari kontainer, SSCC, plat, pemilik..." class="pl-7 pr-3 py-1.5 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white text-xs text-slate-800 focus:outline-none focus:border-[#0170b9] w-56 sm:w-64">
                </div>
                <button type="button" onclick="refreshScannerCatalogFromLiveStream()" id="btnRefreshGalleryDb" class="px-3 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-[#0170b9] border border-blue-200 text-xs font-bold transition cursor-pointer flex items-center gap-1.5" title="Tarik ulang data kontainer, palet CFS, & truk terbaru dari database">
                    <i class="fa-solid fa-rotate text-[11px]"></i>
                    <span>Sync DB Terbaru</span>
                </button>
            </div>
        </div>

        <!-- Filter Kategori Tab Dinamis -->
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-center gap-1.5 flex-wrap text-xs" id="galleryCategoryTabs">
                <button type="button" onclick="setBarcodeGalleryCategory('ALL')" id="galTab-ALL" class="px-3 py-1.5 rounded-lg font-bold bg-[#0170b9] text-white shadow-2xs cursor-pointer transition">Semua (<span id="cntGal-ALL">0</span>)</button>
                <button type="button" onclick="setBarcodeGalleryCategory('SSCC')" id="galTab-SSCC" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-pallet mr-1 text-blue-600"></i>Palet GS1 SSCC-18 (<span id="cntGal-SSCC">0</span>)</button>
                <button type="button" onclick="setBarcodeGalleryCategory('ISO')" id="galTab-ISO" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-box mr-1 text-indigo-600"></i>Kontainer ISO 6346 (<span id="cntGal-ISO">0</span>)</button>
                <button type="button" onclick="setBarcodeGalleryCategory('ESEAL')" id="galTab-ESEAL" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-lock mr-1 text-emerald-600"></i>CEISA Smart E-Seal (<span id="cntGal-ESEAL">0</span>)</button>
                <button type="button" onclick="setBarcodeGalleryCategory('GATEPASS')" id="galTab-GATEPASS" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition"><i class="fa-solid fa-truck-front mr-1 text-amber-600"></i>Truk Gate Pass (<span id="cntGal-GATEPASS">0</span>)</button>
                <button type="button" onclick="setBarcodeGalleryCategory('ANOMALY')" id="galTab-ANOMALY" class="px-3 py-1.5 rounded-lg font-semibold bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100 cursor-pointer transition"><i class="fa-solid fa-triangle-exclamation mr-1"></i>Uji Kode Palsu / Anomali (<span id="cntGal-ANOMALY">0</span>)</button>
            </div>

            <!-- Pagination Controls -->
            <div class="flex items-center gap-1.5 text-xs font-mono">
                <button type="button" onclick="changeBarcodeGalleryPage(-1)" id="btnGalPrev" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold cursor-pointer disabled:opacity-40">&larr; Prev</button>
                <span id="galPageIndicator" class="text-[11px] text-slate-600 font-bold px-1">Hal 1/1</span>
                <button type="button" onclick="changeBarcodeGalleryPage(1)" id="btnGalNext" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold cursor-pointer disabled:opacity-40">Next &rarr;</button>
            </div>
        </div>

        <!-- Dynamic Grid Container -->
        <div id="dynamicBarcodeGalleryGrid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- TABEL RIWAYAT AUDIT & PENJAMINAN MUTU (QA INSPECTION LOG) -->
    <!-- ======================================================================= -->
    <div class="bg-white rounded-2xl p-6 border border-gray-100 shadow-sm space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3 flex-wrap gap-2">
            <div class="flex items-center space-x-2">
                <h3 class="text-sm font-bold text-gray-900 flex items-center">
                    <i class="fa-solid fa-list-check text-blue-600 mr-2"></i>
                    Log Pemeriksaan Mutu AIDC Sesi Ini (Audit Trail)
                </h3>
            </div>
            <div class="flex items-center space-x-2">
                <select id="scanLogLimitSelect" onchange="renderScanLogTable()" class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-gray-50 text-gray-700 border border-gray-200 cursor-pointer">
                    <option value="10" selected>Tampil: 10</option>
                    <option value="25">Tampil: 25</option>
                    <option value="50">Tampil: 50</option>
                    <option value="all">Semua</option>
                </select>
                <button onclick="exportScanLogCSV()" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-gray-50 text-gray-700 hover:bg-gray-100 border border-gray-200 transition flex items-center space-x-1">
                    <i class="fa-solid fa-file-excel text-emerald-600"></i>
                    <span>Export CSV</span>
                </button>
                <button onclick="clearScanLog()" class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-red-600 hover:bg-red-50 transition">
                    Bersihkan Log
                </button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs" id="tableScanLog">
                <thead>
                    <tr class="bg-slate-50 text-gray-500 uppercase tracking-wider font-semibold border-b border-gray-200">
                        <th class="py-3 px-3 text-center w-12">No.</th>
                        <th class="py-3 px-3.5">Waktu</th>
                        <th class="py-3 px-3.5">Kode Terdeteksi</th>
                        <th class="py-3 px-3.5">Format Standar</th>
                        <th class="py-3 px-3.5">Hasil Audit Check Digit</th>
                        <th class="py-3 px-3.5">Entitas / Pemilik Terkait</th>
                        <th class="py-3 px-3.5 text-center">Status YMS / DB</th>
                        <th class="py-3 px-3.5 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 text-gray-700" id="scanLogBody">
                    <tr id="emptyLogRow">
                        <td colspan="8" class="py-8 text-center text-gray-400">
                            Belum ada aktivitas pemindaian yang dicatat. Silakan lakukan pemindaian di atas.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- =========================================================================== -->
<!-- JAVASCRIPT: LOGIKA ENJIN SCANNER, PARSER GS1/ISO & AUDIO SYNTH -->
<!-- =========================================================================== -->
<script>
// Basis Data Kontainer, Palet CFS, Truk & Anomali CIDP yang diinjeksi dari PHP (Live SSoT)
let knownContainersDb = <?= json_encode($known_containers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let knownPalletsDb = <?= json_encode($known_pallets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let knownTrucksDb = <?= json_encode($known_trucks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let knownAnomaliesDb = <?= json_encode($known_anomalies, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let knownPreadviceDb = <?= json_encode($known_preadvice ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let unpaidBillingByCtr = <?= json_encode($unpaid_by_container ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let initialAidcLogsDb = <?= json_encode($known_aidc_logs ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let lastCamScanCode = '';
let lastCamScanTs = 0;
let cameraFlipHorizontal = false;

let html5QrCodeScanner = null;
let isCameraRunning = false;
let audioEnabled = true;
let scanCounter = 0;
let scanLog = [];
let dynamicGalleryCatalog = [];
let filteredGalleryItems = [];
let activeGalleryCategory = 'ALL';
let activeGalleryPage = 1;
const GALLERY_PAGE_SIZE = 8;

// Audio Beep Generator via Web Audio API (Tidak perlu file audio eksternal)
function playBeepSound(type = 'success') {
    if (!audioEnabled) return;
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();

        osc.connect(gain);
        gain.connect(audioCtx.destination);

        if (type === 'success') {
            osc.frequency.setValueAtTime(1046.50, audioCtx.currentTime); // C6 Note
            gain.gain.setValueAtTime(0.12, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.12);
            osc.start(audioCtx.currentTime);
            osc.stop(audioCtx.currentTime + 0.12);
        } else {
            // Warn / Error dual tone
            osc.frequency.setValueAtTime(329.63, audioCtx.currentTime); // E4 Note
            gain.gain.setValueAtTime(0.15, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.25);
            osc.start(audioCtx.currentTime);
            osc.stop(audioCtx.currentTime + 0.25);
        }
    } catch (e) {
        console.warn('Web Audio not allowed without user gesture:', e);
    }
}

function toggleAudioFeedback() {
    audioEnabled = !audioEnabled;
    const icon = document.getElementById('audioIcon');
    const text = document.getElementById('audioText');
    if (audioEnabled) {
        icon.className = "fa-solid fa-volume-high text-blue-600";
        text.textContent = "Audio: Aktif";
    } else {
        icon.className = "fa-solid fa-volume-xmark text-gray-400";
        text.textContent = "Audio: Mute";
    }
}

// Switch Mode Tab (Webcam / File / Quick)
function switchScannerMode(mode) {
    document.getElementById('modeWebcam').classList.add('hidden');
    document.getElementById('modeFile').classList.add('hidden');
    document.getElementById('modeQuick').classList.add('hidden');

    const btnW = document.getElementById('tabBtnWebcam');
    const btnF = document.getElementById('tabBtnFile');
    const btnQ = document.getElementById('tabBtnQuick');

    [btnW, btnF, btnQ].forEach(btn => {
        btn.className = "px-3.5 py-1.5 rounded-lg text-xs font-medium text-gray-600 hover:text-gray-900 hover:bg-gray-100 transition-all flex items-center space-x-1.5";
    });

    if (mode === 'webcam') {
        document.getElementById('modeWebcam').classList.remove('hidden');
        btnW.className = "px-3.5 py-1.5 rounded-lg text-xs font-bold bg-[#0170b9] text-white shadow-xs transition-all flex items-center space-x-1.5";
    } else if (mode === 'file') {
        document.getElementById('modeFile').classList.remove('hidden');
        btnF.className = "px-3.5 py-1.5 rounded-lg text-xs font-bold bg-[#0170b9] text-white shadow-xs transition-all flex items-center space-x-1.5";
        if (isCameraRunning) stopCameraScanner();
    } else if (mode === 'quick') {
        document.getElementById('modeQuick').classList.remove('hidden');
        btnQ.className = "px-3.5 py-1.5 rounded-lg text-xs font-bold bg-[#0170b9] text-white shadow-xs transition-all flex items-center space-x-1.5";
        renderCustomGeneratorPreview();
    }
}

let currentFacingMode = 'environment';
let isCameraSwitching = false;
let detectedCameras = [];

function setCameraDiagnostic(msg, isError = false) {
    const el = document.getElementById('cameraDiagnosticText');
    if (!el) return;
    el.textContent = msg || '';
    el.className = isError
        ? 'text-[11px] font-mono text-rose-600 mt-1.5 font-semibold'
        : 'text-[11px] font-mono text-slate-500 mt-1.5';
}

function updateFacingBadge() {
    const lbl = document.getElementById('facingModeLabel');
    const select = document.getElementById('cameraSelect');
    if (!lbl) return;
    const val = select ? select.value : ('facing:' + currentFacingMode);
    if (val === 'facing:user') {
        lbl.textContent = 'Depan';
    } else if (val === 'facing:environment' || !val) {
        lbl.textContent = 'Belakang';
    } else {
        const txt = select.options[select.selectedIndex]?.text || '';
        if (/front|depan|user|webcam|facetime/i.test(txt)) {
            lbl.textContent = 'Depan';
        } else if (/back|rear|belakang|environment/i.test(txt)) {
            lbl.textContent = 'Belakang';
        } else {
            lbl.textContent = 'Manual';
        }
    }
}

// Inisialisasi Daftar Kamera tanpa memanggil getUserMedia (aman di iOS Safari)
function initCameraDevices(preserveSelection = false) {
    const select = document.getElementById('cameraSelect');
    if (!select) return;
    const prevValue = preserveSelection ? select.value : ('facing:' + currentFacingMode);

    select.innerHTML = '';
    const optBack = document.createElement('option');
    optBack.value = 'facing:environment';
    optBack.text = 'Kamera Belakang (Utama / Auto)';
    select.appendChild(optBack);

    const optFront = document.createElement('option');
    optFront.value = 'facing:user';
    optFront.text = 'Kamera Depan (Selfie / Webcam)';
    select.appendChild(optFront);

    if (!navigator.mediaDevices || typeof navigator.mediaDevices.enumerateDevices !== 'function') {
        updateFacingBadge();
        return;
    }

    navigator.mediaDevices.enumerateDevices().then(devices => {
        detectedCameras = (devices || []).filter(d => d.kind === 'videoinput');
        detectedCameras.forEach((device, index) => {
            if (!device.deviceId) return;
            const opt = document.createElement('option');
            opt.value = device.deviceId;
            opt.text = device.label ? `Lensa: ${device.label}` : `Lensa Perangkat #${index + 1}`;
            select.appendChild(opt);
        });
        if (prevValue && Array.from(select.options).some(o => o.value === prevValue)) {
            select.value = prevValue;
        }
        updateFacingBadge();
    }).catch(err => {
        console.warn('enumerateDevices error:', err);
        updateFacingBadge();
    });
}

function buildCameraAttemptList() {
    const select = document.getElementById('cameraSelect');
    const val = select ? select.value : '';

    if (val && val !== 'facing:environment' && val !== 'facing:user') {
        return [{ config: { deviceId: { exact: val } }, label: select.options[select.selectedIndex]?.text || 'Kamera Manual' }];
    }

    if (val === 'facing:user') {
        currentFacingMode = 'user';
        return [{ config: { facingMode: 'user' }, label: 'Kamera Depan' }];
    }

    currentFacingMode = 'environment';
    return [{ config: { facingMode: 'environment' }, label: 'Kamera Belakang' }];
}

function handleCameraSelectChange() {
    updateFacingBadge();
    if (isCameraRunning && !isCameraSwitching) {
        restartCameraWithNewConfig();
    }
}

function switchCameraFacing() {
    const select = document.getElementById('cameraSelect');
    currentFacingMode = (currentFacingMode === 'environment') ? 'user' : 'environment';
    if (select) {
        select.value = 'facing:' + currentFacingMode;
    }
    updateFacingBadge();

    if (isCameraRunning && !isCameraSwitching) {
        restartCameraWithNewConfig();
    } else if (window.cidpToast) {
        cidpToast(
            'Mode Kamera Dipilih',
            currentFacingMode === 'user' ? 'Siap memakai Kamera Depan saat dinyalakan.' : 'Siap memakai Kamera Belakang saat dinyalakan.',
            'info'
        );
    }
}

function restartCameraWithNewConfig() {
    if (!html5QrCodeScanner || !isCameraRunning) {
        startCameraScanner();
        return;
    }
    isCameraSwitching = true;
    html5QrCodeScanner.stop().then(() => {
        isCameraRunning = false;
        isCameraSwitching = false;
        startCameraScanner();
    }).catch(err => {
        console.warn('Camera switch stop error:', err);
        isCameraRunning = false;
        isCameraSwitching = false;
        startCameraScanner();
    });
}

// Mulai Pemindai Kamera Langsung (Kotak 1:1 + iOS Safari Safe)
function startCameraScanner() {
    if (typeof Html5Qrcode === 'undefined') {
        if (window.cidpToast) cidpToast('Engine Belum Siap', 'Library html5-qrcode belum selesai dimuat.', 'warning');
        return;
    }

    if (!window.isSecureContext && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
        setCameraDiagnostic('Browser memblokir kamera pada HTTP. Gunakan HTTPS.', true);
        if (window.cidpToast) {
            cidpToast('Butuh Koneksi HTTPS untuk Kamera', 'Browser memblokir kamera pada HTTP non-localhost. Buka via HTTPS atau gunakan tab Unggah Gambar.', 'warning');
        }
        return;
    }

    // Kotak 1:1 adaptif agar proporsional di iOS Safari & Android untuk barcode balok maupun QR
    const config = {
        fps: 15,
        qrbox: (viewfinderWidth, viewfinderHeight) => {
            const side = Math.max(80, Math.min(Math.floor(Math.min(viewfinderWidth, viewfinderHeight) * 0.78), 270));
            return { width: side, height: side };
        }
    };

    if (!html5QrCodeScanner) {
        const formats = (typeof Html5QrcodeSupportedFormats !== 'undefined') ? [
            Html5QrcodeSupportedFormats.QR_CODE,
            Html5QrcodeSupportedFormats.CODE_128,
            Html5QrcodeSupportedFormats.CODE_39,
            Html5QrcodeSupportedFormats.EAN_13,
            Html5QrcodeSupportedFormats.UPC_A
        ] : undefined;
        html5QrCodeScanner = new Html5Qrcode("reader", formats ? { formatsToSupport: formats, verbose: false } : undefined);
    }

    const attempts = buildCameraAttemptList();
    const targetAttempt = attempts[0];
    updateFacingBadge();
    setCameraDiagnostic('Membuka ' + targetAttempt.label + '...', false);

    html5QrCodeScanner.start(
        targetAttempt.config,
        config,
        (decodedText, decodedResult) => {
            handleDecodedCode(decodedText, decodedResult ? decodedResult.result.format.formatName : 'AUTOMATIC', true);
        },
        () => {}
    ).then(() => {
        isCameraRunning = true;
        setCameraDiagnostic('Aktif: ' + targetAttempt.label, false);
        document.getElementById('cameraStandbyPlaceholder').classList.add('hidden');
        document.getElementById('scanLaserEffect').classList.remove('hidden');
        document.getElementById('btnStartCamera').classList.add('hidden');
        document.getElementById('btnStopCamera').classList.remove('hidden');
        // Hanya enumerateDevices (tanpa getUserMedia) supaya stream kamera aktif iOS tidak terputus
        initCameraDevices(true);
    }).catch(err => {
        const errMsg = (err && (err.message || String(err))) || 'Kamera tidak dapat diakses.';
        setCameraDiagnostic('Gagal: ' + errMsg, true);
        if (window.cidpToast) {
            cidpToast(
                'Kamera Tidak Dapat Dibuka',
                'Detail: ' + errMsg + '. Pastikan izin kamera Safari/Chrome diizinkan.',
                'warning'
            );
        }
        console.warn('Camera start error:', err);
    });
}

// Matikan Pemindai Kamera
function stopCameraScanner() {
    if (html5QrCodeScanner && isCameraRunning) {
        html5QrCodeScanner.stop().then(() => {
            isCameraRunning = false;
            document.getElementById('cameraStandbyPlaceholder').classList.remove('hidden');
            document.getElementById('scanLaserEffect').classList.add('hidden');
            document.getElementById('btnStartCamera').classList.remove('hidden');
            document.getElementById('btnStopCamera').classList.add('hidden');
        }).catch(err => {
            console.error('Failed to stop camera:', err);
        });
    }
}

// Handle Pindai dari File Unggahan
function handleFileScan(e) {
    const file = e.target.files[0];
    if (!file) return;

    const previewBox = document.getElementById('fileScanPreviewBox');
    const previewImg = document.getElementById('filePreviewImg');
    const fileNameEl = document.getElementById('fileName');
    const fileStatus = document.getElementById('fileScanStatus');

    fileNameEl.textContent = file.name;
    fileStatus.textContent = 'Menganalisis citra optik...';
    previewBox.classList.remove('hidden');

    const reader = new FileReader();
    reader.onload = (event) => {
        previewImg.src = event.target.result;
    };
    reader.readAsDataURL(file);

    if (!html5QrCodeScanner) {
        html5QrCodeScanner = new Html5Qrcode("reader");
    }

    html5QrCodeScanner.scanFile(file, true)
        .then(decodedText => {
            fileStatus.innerHTML = '<span class="text-emerald-600 font-bold">Berhasil Didekode &check;</span>';
            handleDecodedCode(decodedText, 'IMAGE_FILE');
        })
        .catch(err => {
            fileStatus.innerHTML = '<span class="text-red-500 font-semibold">Gagal mendeteksi barcode pada gambar ini.</span>';
            playBeepSound('warn');
        });
}

function clearFileScan() {
    document.getElementById('fileInput').value = '';
    document.getElementById('fileScanPreviewBox').classList.add('hidden');
}

// =============================================================================
// PARSER LOGISTIK PINTAR: GS1 SSCC-18, ISO 6346 & CEISA 4.0
// =============================================================================

function escapeScannerHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// Hitung Check Digit ISO 6346 untuk 10 karakter pertama (4 Huruf + 6 Angka)
function calcIso6346CheckDigit10(first10) {
    const clean10 = String(first10 || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    if (!/^[A-Z]{4}[0-9]{6}$/.test(clean10)) return null;
    const charValues = {
        'A':10, 'B':12, 'C':13, 'D':14, 'E':15, 'F':16, 'G':17, 'H':18, 'I':19, 'J':20,
        'K':21, 'L':23, 'M':24, 'N':25, 'O':26, 'P':27, 'Q':28, 'R':29, 'S':30, 'T':31,
        'U':32, 'V':34, 'W':35, 'X':36, 'Y':37, 'Z':38
    };
    let sum = 0;
    for (let i = 0; i < 10; i++) {
        const ch = clean10[i];
        const val = (ch >= '0' && ch <= '9') ? parseInt(ch, 10) : charValues[ch];
        sum += val * Math.pow(2, i);
    }
    return (sum % 11) % 10;
}

// Validasi Check Digit ISO 6346 (Container Check Digit Algorithm)
function validateIso6346CheckDigit(cntrNum) {
    if (!cntrNum || cntrNum.length !== 11) return false;
    const expected = calcIso6346CheckDigit10(cntrNum.slice(0, 10));
    if (expected === null) return false;
    return expected === parseInt(cntrNum[10], 10);
}

// Hitung Check Digit GS1 Modulo-10 dari 17 digit pertama SSCC
function calcGs1Modulo10Digit17(digits17) {
    const clean17 = String(digits17 || '').replace(/\D/g, '').slice(0, 17);
    if (clean17.length !== 17) return null;
    let sum = 0;
    for (let i = clean17.length - 1; i >= 0; i--) {
        const num = parseInt(clean17[i], 10);
        const weight = ((clean17.length - 1 - i) % 2 === 0) ? 3 : 1;
        sum += num * weight;
    }
    const nextTen = Math.ceil(sum / 10) * 10;
    return (nextTen - sum) % 10;
}

// Validasi Check Digit GS1 Modulo 10 (SSCC-18)
function validateGs1Modulo10(digits) {
    const clean = String(digits || '').replace(/\D/g, '');
    if (clean.length < 18) return false;
    const sscc18 = clean.slice(-18);
    const expected = calcGs1Modulo10Digit17(sscc18.slice(0, 17));
    const actualCheck = parseInt(sscc18.slice(-1), 10);
    return expected === actualCheck;
}

// Fungsi Pusat Pemrosesan Hasil Scan (Terhubung Kontainer, Palet CFS, E-Seal, Truk, & Deteksi Kode Palsu)
function handleDecodedCode(rawText, formatName = 'AUTO', fromCamera = false) {
    const cleanCheck = String(rawText || '').trim();
    const nowTs = Date.now();
    if (fromCamera && cleanCheck !== '' && lastCamScanCode === cleanCheck && (nowTs - lastCamScanTs) < 3500) {
        return; // Anti-spam cooldown agar tidak bunyi berulang untuk kode yang sama
    }
    if (fromCamera && cleanCheck !== '') {
        lastCamScanCode = cleanCheck;
        lastCamScanTs = nowTs;
        if (window.cidpToast) {
            cidpToast('Barcode/QR Terbaca', cleanCheck, 'info');
        }
    }
    const t0 = performance.now();
    scanCounter++;
    document.getElementById('statScanCount').textContent = scanCounter + ' Scan';

    document.getElementById('inspectEmptyState').classList.add('hidden');
    document.getElementById('inspectResultCard').classList.remove('hidden');

    const clean = String(rawText || '').trim();
    document.getElementById('inspectRawText').textContent = clean;

    let standardType = 'GENERIC_BARCODE';
    let checkDigitValid = true;
    let checkDigitNote = 'Algoritma Modulo 10 / ISO 6346 Sesuai';
    let suggestedFixCode = null;
    let fields = [];
    let matchedContainer = null;
    let matchedPallet = null;
    let matchedTruck = null;
    let securityAlertMsg = null;

    const digitsOnlyAll = clean.replace(/\D/g, '');

    // 1. Analisis: Apakah ini GS1 SSCC-18 Palet Gudang CFS?
    if (clean.includes('(00)') || (digitsOnlyAll.length >= 18 && (clean.startsWith('00') || clean.startsWith('389') || clean.startsWith('(00)')))) {
        standardType = 'GS1-128 / SSCC-18 (Palet Gudang CFS)';
        const sscc18 = digitsOnlyAll.slice(-18);
        const expectedMod10 = calcGs1Modulo10Digit17(sscc18.slice(0, 17));
        checkDigitValid = (sscc18.length === 18 && expectedMod10 === parseInt(sscc18.slice(-1), 10));
        if (!checkDigitValid && sscc18.length === 18 && expectedMod10 !== null) {
            suggestedFixCode = `(00)${sscc18.slice(0, 17)}${expectedMod10}`;
            checkDigitNote = `Digit ke-18 tertulis '${sscc18.slice(-1)}', seharusnya '${expectedMod10}' (Modulo-10).`;
        } else {
            checkDigitNote = 'Rumus GS1 Modulo-10 Terverifikasi Akurat';
        }

        fields.push({ label: 'Application Identifier (AI)', val: '(00) — Unit Logistik Palet SSCC-18' });
        fields.push({ label: 'GS1 Company Prefix', val: sscc18.slice(1, 7) || '389912' });
        fields.push({ label: 'Serial Reference Palet', val: sscc18.slice(7, 17) || '-' });
        fields.push({ label: 'Check Digit (Modulo-10)', val: sscc18.slice(-1) + (checkDigitValid ? ' (Valid ✓)' : ` (Salah ✗ • Seharusnya ${expectedMod10})`) });

        matchedPallet = (knownPalletsDb || []).find(p => {
            const pDigits = String(p.pallet_sscc || '').replace(/\D/g, '');
            return pDigits !== '' && (pDigits.slice(-18) === sscc18 || pDigits === digitsOnlyAll);
        });
        if (matchedPallet && matchedPallet.container_origin) {
            matchedContainer = (knownContainersDb || []).find(c =>
                String(c.container_number || '').toUpperCase() === String(matchedPallet.container_origin || '').toUpperCase()
            );
        }
        if (!matchedPallet && !matchedContainer) {
            matchedContainer = (knownContainersDb || []).find(c => {
                const dbSscc = String(c.sscc_code || '').replace(/\D/g, '');
                return dbSscc.length >= 18 && dbSscc.slice(-18) === sscc18;
            });
        }
    }
    // 2. Analisis: Apakah ini Segel Pintar Bea Cukai (E-Seal CEISA 4.0)?
    else if (/^(CEISA|JT701|ESEAL)/i.test(clean) || clean.includes('CEISA4-') || clean.includes('TAMPERED')) {
        standardType = 'CEISA 4.0 DJBC (Smart E-Seal GPS)';
        const isTampered = /TAMPERED|BROKEN|PUTUS|RUSAK/i.test(clean);
        checkDigitValid = !isTampered;
        checkDigitNote = isTampered
            ? 'PERINGATAN KEAMANAN: Kawat segel elektronik terdeteksi PUTUS / DIBUKA PAKSA!'
            : 'Tanda Tangan Digital E-Seal & Status Kawat Utuh';
        if (isTampered) {
            securityAlertMsg = 'Segel kontainer terdeteksi putus (Tampering). Wajib tahan ke Blok E Behandle / Jalur Merah!';
        }

        const cntrMatch = clean.match(/[A-Z]{4}[0-9]{7}/i);
        if (cntrMatch) {
            const cCode = cntrMatch[0].toUpperCase();
            matchedContainer = (knownContainersDb || []).find(c => String(c.container_number || '').toUpperCase() === cCode);
        }

        fields.push({ label: 'Protokol Kepabeanan', val: 'CEISA 4.0 Host-to-Host DJBC' });
        fields.push({ label: 'Kode Segel Terbaca', val: escapeScannerHtml(clean) });
        fields.push({ label: 'Kontainer Terkait', val: matchedContainer ? matchedContainer.container_number : (cntrMatch ? cntrMatch[0].toUpperCase() : 'Transit Pelabuhan') });
        fields.push({ label: 'Integritas Kawat Segel', val: isTampered ? 'DIBUKA PAKSA / PUTUS ✗' : 'UTUH & TERKUNCI AMAN ✓' });
    }
    // 3. Analisis: Apakah ini Tiket Gate e-Pass Truk?
    else if (/^(TRK-|GATEPASS\||EPASS\|)/i.test(clean)) {
        standardType = 'CIDP Smart Gate e-Pass (Truk Armada)';
        const parts = clean.split('|');
        let plate = '';
        let cntrFromQr = '';
        let doNo = '';
        if (parts.length >= 2) {
            plate = parts[1].trim();
            cntrFromQr = (parts[2] || '').trim().toUpperCase();
            doNo = (parts[3] || '').trim();
        } else {
            plate = clean.replace(/^TRK-/i, '').replace(/-/g, ' ');
        }

        const isFakeTruck = /0000|FAKE|ILEGAL/i.test(clean);
        const matchedPreAnom = (knownAnomaliesDb || []).find(a =>
            (plate && String(a.truck_plate || '').replace(/\s+/g, '').toUpperCase() === plate.replace(/\s+/g, '').toUpperCase()) ||
            (doNo && (String(a.pre_gate_code || '').toUpperCase() === doNo.toUpperCase() || String(a.anomaly_code || '').toUpperCase() === doNo.toUpperCase()))
        );
        matchedTruck = (knownTrucksDb || []).find(t =>
            String(t.license_plate || '').replace(/\s+/g, '').toUpperCase() === plate.replace(/\s+/g, '').toUpperCase()
        );
        if (cntrFromQr) {
            matchedContainer = (knownContainersDb || []).find(c => String(c.container_number || '').toUpperCase() === cntrFromQr);
        } else if (matchedTruck && matchedTruck.container_number) {
            matchedContainer = (knownContainersDb || []).find(c => String(c.container_number || '').toUpperCase() === String(matchedTruck.container_number).toUpperCase());
        }

        if (matchedPreAnom) {
            checkDigitValid = false;
            checkDigitNote = `INTERLOCK ANOMALI PRE-GATE (${matchedPreAnom.anomaly_code}): ${matchedPreAnom.anomaly_title}`;
            securityAlertMsg = `Tiket ${matchedPreAnom.pre_gate_code} (${matchedPreAnom.truck_plate} • ${matchedPreAnom.container_number}) ditahan sistem: ${matchedPreAnom.anomaly_title}`;
        } else {
            checkDigitValid = !isFakeTruck;
            checkDigitNote = isFakeTruck
                ? 'DITOLAK GATE: Truk tidak memiliki booking Pre-Advice sah!'
                : 'QR Signature Tiket Gerbang Otomatis Valid';
            if (isFakeTruck) {
                securityAlertMsg = `Truk ${plate || 'B 0000 XXX'} tidak terdaftar di manifest Pre-Advice EDI!`;
            }
        }

        fields.push({ label: 'Nomor Polisi Truk', val: escapeScannerHtml(matchedTruck ? matchedTruck.license_plate : (matchedPreAnom ? matchedPreAnom.truck_plate : (plate || clean))) });
        fields.push({ label: 'Pengemudi / Perusahaan', val: escapeScannerHtml(matchedTruck ? `${matchedTruck.driver_name || '-'} • ${matchedTruck.company || '-'}` : (matchedPreAnom ? matchedPreAnom.owner_company : 'Ekspedisi Eksternal')) });
        fields.push({ label: 'Kontainer Diangkut', val: escapeScannerHtml(matchedTruck?.container_number || matchedPreAnom?.container_number || cntrFromQr || '-') });
        fields.push({ label: 'Lajur / Status Gate', val: escapeScannerHtml(matchedPreAnom ? `HOLD ANOMALI (${matchedPreAnom.anomaly_code})` : (matchedTruck ? `${matchedTruck.gate_lane || 'IN-01'} (${String(matchedTruck.status || 'scheduled').toUpperCase()})` : (doNo || 'Pre-Gate Check'))) });
    }
    // 4. Analisis: Apakah ini Kode Kontainer ISO 6346? (Format: 4 Huruf + 7 Angka)
    else if (/^[A-Z]{4}[0-9]{6,7}$/i.test(clean.replace(/[\s\-]/g, ''))) {
        standardType = 'ISO 6346:2022 (Identitas Peti Kemas)';
        const cntrClean = clean.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
        const first10 = cntrClean.slice(0, 10);
        const expectedIso = calcIso6346CheckDigit10(first10);

        matchedContainer = (knownContainersDb || []).find(c => String(c.container_number || '').toUpperCase() === cntrClean);
        const matchedOcrAnom = (knownAnomaliesDb || []).find(a =>
            String(a.actual_container_ocr || '').toUpperCase() === cntrClean && a.anomaly_code === 'OCR_CHECKDIGIT_ERROR'
        );

        let isLegacyWhitelisted = false;
        if (cntrClean.length === 11 && expectedIso !== null) {
            const strictMod11Ok = (expectedIso === parseInt(cntrClean[10], 10));
            if (matchedOcrAnom) {
                checkDigitValid = false;
                suggestedFixCode = matchedOcrAnom.container_number || `${first10}${expectedIso}`;
                checkDigitNote = `ANOMALI ${matchedOcrAnom.pre_gate_code}: Stiker terbaca '${cntrClean}', seharusnya '${suggestedFixCode}' (ISO Modulo-11).`;
                securityAlertMsg = `${matchedOcrAnom.anomaly_title} (${matchedOcrAnom.owner_company} • Truk ${matchedOcrAnom.truck_plate}).`;
            } else if (strictMod11Ok) {
                checkDigitValid = true;
                checkDigitNote = 'Rumus ISO 6346 Modulo-11 Sesuai Standar Internasional';
            } else if (matchedContainer) {
                checkDigitValid = true;
                isLegacyWhitelisted = true;
                checkDigitNote = `Terverifikasi Manifest SSoT CIDP (Whitelisted Yard ID • ISO Mod-11=${expectedIso})`;
            } else {
                checkDigitValid = false;
                suggestedFixCode = `${first10}${expectedIso}`;
                checkDigitNote = `Angka ke-11 tertulis '${cntrClean[10]}', padahal menurut rumus ISO Modulo-11 seharusnya '${expectedIso}'.`;
            }
        } else {
            checkDigitValid = false;
            if (expectedIso !== null) {
                suggestedFixCode = `${first10}${expectedIso}`;
                checkDigitNote = `Kurang 1 angka Check Digit! Kode lengkap yang valid adalah ${suggestedFixCode}.`;
            } else {
                checkDigitNote = 'Format wajib 4 huruf pemilik + 6 angka seri + 1 angka cek.';
            }
        }

        const ownerCode = cntrClean.slice(0, 3);
        const catId = cntrClean.slice(3, 4);
        const serialNo = cntrClean.slice(4, 10);
        const checkDigit = cntrClean.slice(10, 11) || '?';

        fields.push({ label: 'Owner Code (Pelayaran)', val: ownerCode + ' (Prefix BIC)' });
        fields.push({ label: 'Category Identifier', val: catId + (catId === 'U' ? ' (Freight Container)' : ' (Equipment)') });
        fields.push({ label: 'Nomor Seri 6-Digit', val: serialNo });
        fields.push({ label: 'Check Digit (Modulo-11)', val: checkDigit + (checkDigitValid ? (isLegacyWhitelisted ? ` (Manifest SSoT ✓)` : ' (Valid ✓)') : ` (Salah ✗${expectedIso !== null ? ' • Seharusnya ' + expectedIso : ''})`) });
    }
    // 5. Barcode Umum Lainnya (EAN-13, Code-39, QR Teks Bebas)
    else {
        standardType = 'Simbologi Standar (' + formatName + ')';
        checkDigitValid = true;
        checkDigitNote = 'Kode optik berhasil dibaca mesin dekoder';
        fields.push({ label: 'Format Optik', val: escapeScannerHtml(formatName) });
        fields.push({ label: 'Panjang Data', val: clean.length + ' karakter' });
    }

    playBeepSound(checkDigitValid ? 'success' : 'warn');
    const elapsedMs = Math.max(8, Math.round(performance.now() - t0) + 14);
    const latEl = document.getElementById('statLatency');
    if (latEl) latEl.textContent = elapsedMs + ' ms';

    document.getElementById('inspectFormatBadge').textContent = formatName;
    document.getElementById('inspectStandardLabel').textContent = standardType;

    // Check digit box styling + Auto-Fix Action Button when invalid!
    const cdBox = document.getElementById('inspectCheckDigitBox');
    const cdIcon = document.getElementById('inspectCheckDigitIcon');
    const cdTitle = document.getElementById('inspectCheckDigitTitle');
    const cdDesc = document.getElementById('inspectCheckDigitDesc');
    const cdBadge = document.getElementById('inspectCheckDigitBadge');

    if (checkDigitValid) {
        cdBox.className = "p-3 rounded-xl border border-emerald-200 bg-emerald-50/70 flex items-center justify-between gap-2 text-xs text-emerald-900";
        cdIcon.className = "fa-solid fa-circle-check text-emerald-600 text-base shrink-0";
        cdTitle.textContent = "Audit Keaslian & Check Digit Valid";
        if (cdDesc) cdDesc.innerHTML = escapeScannerHtml(checkDigitNote);
        cdBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800 shrink-0";
        cdBadge.textContent = "PASSED";
    } else {
        cdBox.className = "p-3 rounded-xl border-2 border-rose-300 bg-rose-50 flex items-center justify-between gap-2 text-xs text-rose-950";
        cdIcon.className = "fa-solid fa-triangle-exclamation text-rose-600 text-base shrink-0";
        cdTitle.textContent = securityAlertMsg ? "Interlock Keamanan Aktif!" : "Kode Palsu / Check Digit Tidak Sesuai!";
        if (cdDesc) {
            cdDesc.innerHTML = escapeScannerHtml(checkDigitNote) + (suggestedFixCode
                ? ` <button type="button" onclick="applySuggestedValidCode('${escapeScannerHtml(suggestedFixCode)}')" class="ml-1 underline font-extrabold text-[#0170b9] hover:text-blue-900 cursor-pointer">Koreksi ke ${escapeScannerHtml(suggestedFixCode)} &rarr;</button>`
                : '');
        }
        cdBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-rose-600 text-white shrink-0";
        cdBadge.textContent = "FAILED";
    }

    // Render Field List
    const fList = document.getElementById('inspectFieldList');
    fList.innerHTML = '';
    fields.forEach(f => {
        const row = document.createElement('div');
        row.className = "flex items-center justify-between gap-2 py-1 border-b border-gray-100/80 last:border-0";
        row.innerHTML = `<span class="text-gray-500">${f.label}:</span><strong class="text-gray-800 font-mono text-right">${f.val}</strong>`;
        fList.appendChild(row);
    });

    // Render Cross-Reference against Live MySQL Database (Pallets, Containers, Trucks, or Security Rejection)
    const ymsGrid = document.getElementById('inspectYmsGrid');
    const ymsBadge = document.getElementById('inspectYmsStatusBadge');
    let logEntity = 'Eksternal / Baru';
    let logStatus = 'NEW_SCAN';

    if (!checkDigitValid) {
        ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-800";
        ymsBadge.textContent = "DITOLAK SISTEM QA";
        logEntity = securityAlertMsg ? 'Anomali Keamanan' : 'Barcode Rusak / Palsu';
        logStatus = 'REJECTED';
        ymsGrid.innerHTML = `
            <div class="col-span-2 text-rose-800 text-[11px] leading-relaxed">
                <strong>Pencegahan Error Otomatis:</strong> ${escapeScannerHtml(securityAlertMsg || 'Kode ini ditolak masuk ke database gudang/lapangan karena gagal uji matematis Check Digit.')}
            </div>
            <div class="col-span-2 pt-2 mt-1 border-t border-rose-200 flex flex-wrap gap-1.5">
                <a href="dashboard.php?page=customs" class="px-2.5 py-1 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-[11px] font-bold transition flex items-center">
                    <i class="fa-solid fa-shield-halved mr-1"></i>Tahan di Pemeriksaan Bea Cukai
                </a>
                <a href="dashboard.php?page=gate" class="px-2.5 py-1 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 rounded-lg text-[11px] font-semibold transition flex items-center">
                    <i class="fa-solid fa-calculator mr-1 text-[#0170b9]"></i>Kalkulator OCR Gate
                </a>
            </div>
        `;
    } else if (matchedPallet) {
        const isDisp = String(matchedPallet.status || '').toUpperCase() === 'DISPATCHED';
        ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold " + (isDisp ? "bg-slate-200 text-slate-700" : "bg-emerald-100 text-emerald-800");
        ymsBadge.textContent = isDisp ? "PALET SUDAH DISPATCH" : "PALET TERDATA DI GUDANG CFS";
        logEntity = matchedPallet.consignee || matchedPallet.commodity_name || 'Gudang CFS';
        logStatus = matchedPallet.status || 'IN_RACK';
        ymsGrid.innerHTML = `
            <div><span class="text-gray-400 block">Komoditas LCL:</span><strong class="text-gray-900 font-bold">${escapeScannerHtml(matchedPallet.commodity_name || '-')}</strong></div>
            <div><span class="text-gray-400 block">Lokasi Rak CFS:</span><strong class="text-emerald-700 font-mono font-bold">${escapeScannerHtml(matchedPallet.rack_location || 'STAGING')}</strong></div>
            <div><span class="text-gray-400 block">Kontainer Asal:</span><strong class="text-blue-700 font-mono">${escapeScannerHtml(matchedPallet.container_origin || '-')}</strong></div>
            <div><span class="text-gray-400 block">Berat / Status:</span><strong class="text-slate-800 font-mono">${Number(matchedPallet.gross_weight_kg || 0).toLocaleString('id-ID')} kg &bull; ${escapeScannerHtml(matchedPallet.status || 'IN_RACK')}</strong></div>
            <div class="col-span-2 pt-2 mt-1 border-t border-slate-200 flex flex-wrap gap-1.5">
                ${!isDisp ? `<button type="button" onclick="scannerDispatchPallet('${escapeScannerHtml(matchedPallet.pallet_sscc)}', this)" class="px-2.5 py-1 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-[11px] font-bold transition flex items-center cursor-pointer"><i class="ti ti-truck-delivery mr-1"></i>Dispatch Palet Keluar</button>` : ''}
                <a href="dashboard.php?page=cfs" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-bold transition flex items-center">
                    <i class="fa-solid fa-warehouse mr-1"></i>Buka Rak di Gudang CFS
                </a>
                <a href="dashboard.php?page=twin&view=cfs" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-slate-950 rounded-lg text-[11px] font-bold transition flex items-center">
                    <i class="fa-solid fa-cube mr-1"></i>Lihat Gudang 3D Live
                </a>
            </div>
        `;
    } else if (matchedTruck && !matchedContainer) {
        const preT = (knownPreadviceDb || []).find(p => String(p.truck_plate || '').replace(/\s+/g,'').toUpperCase() === String(matchedTruck.license_plate || '').replace(/\s+/g,'').toUpperCase());
        const canGateIn = preT && preT.status === 'SCHEDULED';
        ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-sky-100 text-sky-800";
        ymsBadge.textContent = "ARMADA TRUK TERDAFTAR";
        logEntity = matchedTruck.company || matchedTruck.license_plate;
        logStatus = String(matchedTruck.status || 'ACTIVE').toUpperCase();
        ymsGrid.innerHTML = `
            <div><span class="text-gray-400 block">Plat Nomor:</span><strong class="text-gray-900 font-mono font-bold">${escapeScannerHtml(matchedTruck.license_plate)}</strong></div>
            <div><span class="text-gray-400 block">Lajur / Status:</span><strong class="text-blue-700 font-mono font-bold">${escapeScannerHtml(matchedTruck.gate_lane || 'IN-01')} (${escapeScannerHtml(matchedTruck.status)})</strong></div>
            <div><span class="text-gray-400 block">Nama Pengemudi:</span><span class="text-gray-800 font-medium">${escapeScannerHtml(matchedTruck.driver_name || '-')}</span></div>
            <div><span class="text-gray-400 block">Kontainer / Berat:</span><strong class="text-amber-700 font-mono">${escapeScannerHtml(matchedTruck.container_number || '-')} &bull; ${Number(matchedTruck.weight_gross || 0).toLocaleString('id-ID')} kg</strong></div>
            <div class="col-span-2 pt-2 mt-1 border-t border-slate-200 flex flex-wrap gap-1.5">
                ${canGateIn ? `<button type="button" onclick="scannerTriggerGateIn('${escapeScannerHtml(preT.pre_gate_code)}', '${escapeScannerHtml(matchedTruck.container_number || preT.container_number || '')}', this)" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-bold transition flex items-center cursor-pointer"><i class="ti ti-barrier-block mr-1"></i>Catat Kedatangan Gate-In</button>` : ''}
                <a href="document.php?type=gate_pass&plate=${encodeURIComponent(matchedTruck.license_plate)}&container=${encodeURIComponent(matchedTruck.container_number || '')}" target="_blank" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-800 text-white rounded-lg text-[11px] font-bold transition flex items-center">
                    <i class="fa-solid fa-print mr-1"></i>Cetak Surat Jalan A4
                </a>
                <a href="dashboard.php?page=gate" class="px-2.5 py-1 bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 rounded-lg text-[11px] font-semibold transition flex items-center">
                    <i class="fa-solid fa-archway mr-1 text-[#0170b9]"></i>Buka Gerbang &amp; Timbang
                </a>
            </div>
        `;
    } else if (matchedContainer) {
        const cnUpper = String(matchedContainer.container_number || '').toUpperCase();
        const billInfo = (unpaidBillingByCtr || {})[cnUpper] || null;
        const preC = (knownPreadviceDb || []).find(p => String(p.container_number || '').toUpperCase() === cnUpper);
        const canGateInC = preC && preC.status === 'SCHEDULED';
        const isCleared = String(matchedContainer.customs_status || '').toUpperCase() === 'SPPB_CLEARED';
        const billText = billInfo && Number(billInfo.amt) > 0
            ? `<span class="text-rose-700 font-bold">Rp ${Number(billInfo.amt).toLocaleString('id-ID')} (${billInfo.cnt} Faktur)</span>`
            : `<span class="text-emerald-700 font-bold">LUNAS / Rp 0</span>`;

        ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800";
        ymsBadge.textContent = "KONTAINER TERDATA DI YMS";
        logEntity = matchedContainer.owner_company || 'Pelayaran';
        logStatus = String(matchedContainer.status || 'IN_YARD').toUpperCase();
        ymsGrid.innerHTML = `
            <div><span class="text-gray-400 block">No. Kontainer:</span><strong class="text-gray-900 font-mono font-bold">${escapeScannerHtml(matchedContainer.container_number)}</strong></div>
            <div><span class="text-gray-400 block">Lokasi Aktual:</span><strong class="text-blue-700 font-mono font-bold">Blok ${escapeScannerHtml(matchedContainer.block || '-')}-${escapeScannerHtml(matchedContainer.bay || '01')}-${escapeScannerHtml(matchedContainer.row || '01')}-T${escapeScannerHtml(matchedContainer.tier || '1')}</strong></div>
            <div><span class="text-gray-400 block">Status Bea Cukai:</span><strong class="${isCleared ? 'text-emerald-700' : 'text-amber-700'} font-semibold">${escapeScannerHtml(matchedContainer.customs_status || 'PENDING')}</strong></div>
            <div><span class="text-gray-400 block">Status Tagihan:</span>${billText}</div>
            <div class="col-span-2 pt-2 mt-1 border-t border-slate-200 flex flex-wrap gap-1.5">
                ${canGateInC ? `<button type="button" onclick="scannerTriggerGateIn('${escapeScannerHtml(preC.pre_gate_code)}', '${escapeScannerHtml(cnUpper)}', this)" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-bold transition flex items-center cursor-pointer"><i class="ti ti-barrier-block mr-1"></i>Catat Gate-In Sekarang</button>` : ''}
                ${(billInfo && Number(billInfo.amt) > 0) ? `<button type="button" onclick="scannerPayBilling('${escapeScannerHtml(cnUpper)}', ${Number(billInfo.amt)}, this)" class="px-2.5 py-1 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-[11px] font-bold transition flex items-center cursor-pointer"><i class="ti ti-cash mr-1"></i>Lunasi Tagihan &amp; Sync Odoo</button>` : ''}
                ${!isCleared ? `<a href="dashboard.php?page=customs" class="px-2.5 py-1 bg-purple-600 hover:bg-purple-700 text-white rounded-lg text-[11px] font-bold transition flex items-center"><i class="ti ti-shield-check mr-1"></i>Rilis Bea Cukai</a>` : ''}
                <a href="dashboard.php?page=kontainer&search=${encodeURIComponent(matchedContainer.container_number)}&open=1" class="px-2.5 py-1 bg-white hover:bg-[#0170b9] text-slate-700 hover:text-white border border-slate-200 rounded-lg text-[11px] font-semibold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-boxes-stacked mr-1 text-[#0170b9]"></i>Lacak Perjalanan
                </a>
                <a href="dashboard.php?page=twin&focus_box=${encodeURIComponent(matchedContainer.container_number)}" class="px-2.5 py-1 bg-amber-500 hover:bg-amber-600 text-gray-950 rounded-lg text-[11px] font-bold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-cube mr-1"></i>Sorot Peta 3D Live
                </a>
                <a href="dashboard.php?page=billing&search=${encodeURIComponent(matchedContainer.container_number)}" class="px-2.5 py-1 bg-white hover:bg-emerald-600 text-slate-700 hover:text-white border border-slate-200 rounded-lg text-[11px] font-semibold transition flex items-center shadow-2xs">
                    <i class="fa-solid fa-file-invoice-dollar mr-1 text-emerald-600"></i>Cek Tagihan
                </a>
            </div>
        `;
    } else {
        const preAny = (knownPreadviceDb || []).find(p =>
            String(p.pre_gate_code || '').toUpperCase() === clean.toUpperCase() ||
            String(p.container_number || '').toUpperCase() === clean.toUpperCase()
        );
        if (preAny) {
            ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-indigo-100 text-indigo-800";
            ymsBadge.textContent = "TERJADWAL PRE-ADVICE (" + preAny.status + ")";
            logEntity = preAny.owner_company || preAny.truck_plate;
            logStatus = preAny.status || 'SCHEDULED';
            ymsGrid.innerHTML = `
                <div><span class="text-gray-400 block">Kode Pre-Gate:</span><strong class="font-mono text-slate-900">${escapeScannerHtml(preAny.pre_gate_code)}</strong></div>
                <div><span class="text-gray-400 block">Truk / Kontainer:</span><strong class="font-mono text-blue-700">${escapeScannerHtml(preAny.truck_plate)} &bull; ${escapeScannerHtml(preAny.container_number)}</strong></div>
                <div><span class="text-gray-400 block">Pelayaran:</span><span>${escapeScannerHtml(preAny.owner_company || '-')}</span></div>
                <div><span class="text-gray-400 block">Rencana Blok:</span><strong class="font-mono text-slate-800">Blok ${escapeScannerHtml(preAny.target_block || 'B')} (${escapeScannerHtml(preAny.cargo_type || 'dry')})</strong></div>
                <div class="col-span-2 pt-2 mt-1 border-t border-slate-200 flex flex-wrap gap-1.5">
                    ${preAny.status === 'SCHEDULED' ? `<button type="button" onclick="scannerTriggerGateIn('${escapeScannerHtml(preAny.pre_gate_code)}', '${escapeScannerHtml(preAny.container_number)}', this)" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-bold transition flex items-center cursor-pointer"><i class="ti ti-barrier-block mr-1"></i>Catat Kedatangan Gate-In Sekarang</button>` : ''}
                    <a href="dashboard.php?page=gate" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-800 text-white rounded-lg text-[11px] font-semibold transition flex items-center"><i class="fa-solid fa-door-open mr-1"></i>Buka Halaman Gate</a>
                </div>
            `;
        } else {
            ymsBadge.className = "px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800";
            ymsBadge.textContent = "VALID OPTIK • BELUM MASUK YARD";
            ymsGrid.innerHTML = `
                <div class="col-span-2 text-gray-600 text-[11px]">
                    Kode ini sah secara standar matematis internasional, namun kontainer/kargo belum tercatat masuk di lapangan penumpukan CIDP.
                </div>
                <div class="col-span-2 pt-2 mt-1 border-t border-slate-200 flex flex-wrap gap-1.5">
                    <a href="dashboard.php?page=gate" class="px-2.5 py-1 bg-[#0170b9] hover:bg-blue-800 text-white rounded-lg text-[11px] font-semibold transition flex items-center shadow-2xs">
                        <i class="fa-solid fa-door-open mr-1"></i>Daftarkan Masuk di Gerbang
                    </a>
                </div>
            `;
        }
    }

    scanLog.unshift({
        no: scanCounter,
        time: new Date().toLocaleTimeString('id-ID'),
        code: clean,
        standard: standardType,
        checkDigit: checkDigitValid ? 'VALID' : 'INVALID',
        entity: logEntity,
        status: logStatus,
        dbSaved: false
    });
    renderScanLogTable();
    // Otomatis rekam ke database (yard_events -> AIDC_SCAN_AUDIT) agar terekam permanen
    if (formatName !== 'INSPECT_ONLY') {
        autoPersistScanToDb(clean, formatName, scanLog[0]);
    }
}

async function autoPersistScanToDb(code, formatName, logRowObj) {
    if (!code) return;
    try {
        const res = await fetch('api/ingest_event.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                event_type: 'HANDHELD_AIDC_SCAN',
                source_device: 'AIDC-OPTICAL-SCANNER',
                payload: { code: code, format: formatName || 'AUTO' }
            })
        });
        const data = await res.json();
        if (res.ok && data && data.success && logRowObj) {
            logRowObj.dbSaved = true;
            logRowObj.verdict = (data.decision_summary && data.decision_summary.verdict) ? data.decision_summary.verdict : 'RECORDED';
            renderScanLogTable();
        }
    } catch (e) {}
}

function applySuggestedValidCode(validCode) {
    const inp = document.getElementById('customGenInput');
    if (inp) inp.value = validCode;
    renderCustomGeneratorPreview();
    handleDecodedCode(validCode, 'AUTO_FIXED');
}

// =============================================================================
// GENERATOR KUSTOM & GALERI BARCODE/QR DINAMIS DARI DATABASE MYSQL
// =============================================================================
function fillSampleForCustomGen() {
    const tp = document.getElementById('customGenType')?.value || 'ISO';
    const inp = document.getElementById('customGenInput');
    if (!inp) return;
    if (tp === 'ISO') {
        inp.value = (knownContainersDb[0]?.container_number) || 'MSKU9182374';
    } else if (tp === 'SSCC') {
        const sscc = knownPalletsDb[0]?.pallet_sscc || '389912345000000004';
        inp.value = sscc.startsWith('(00)') ? sscc : `(00)${sscc}`;
    } else if (tp === 'ESEAL') {
        const c = knownContainersDb[0] || { seal_number: 'JT701-8842', container_number: 'MSKU9182374' };
        inp.value = `CEISA4-${c.seal_number || 'JT701'}-${c.container_number}`;
    } else {
        const t = knownTrucksDb[0] || { license_plate: 'B 9812 UIX', container_number: 'MSKU9182374', do_number: 'DO-CIDP-01' };
        inp.value = `GATEPASS|${t.license_plate}|${t.container_number || ''}|${t.do_number || 'VGM-OK'}`;
    }
    renderCustomGeneratorPreview();
}

function autoFixCheckDigitInput() {
    const tp = document.getElementById('customGenType')?.value || 'ISO';
    const inp = document.getElementById('customGenInput');
    if (!inp) return;
    const raw = inp.value.trim();
    if (tp === 'ISO' || /^[A-Za-z]{4}[0-9]{6,7}$/.test(raw.replace(/\s+/g, ''))) {
        const clean10 = raw.replace(/[^A-Za-z0-9]/g, '').toUpperCase().slice(0, 10);
        const cd = calcIso6346CheckDigit10(clean10);
        if (cd !== null) {
            inp.value = `${clean10}${cd}`;
            generateAndScanCustomCode(false);
            return;
        }
    }
    const digits = raw.replace(/\D/g, '');
    if (tp === 'SSCC' || digits.length >= 17) {
        const base17 = (digits.length >= 18 ? digits.slice(-18, -1) : digits.padEnd(17, '0').slice(0, 17));
        const cd = calcGs1Modulo10Digit17(base17);
        if (cd !== null) {
            inp.value = `(00)${base17}${cd}`;
            generateAndScanCustomCode(false);
            return;
        }
    }
    if (window.cidpToast) cidpToast('Info Check Digit', 'Masukkan minimal 4 huruf + 6 angka (ISO 6346) atau 17 digit (SSCC-18).', 'info');
}

function corruptCheckDigitInput() {
    const tp = document.getElementById('customGenType')?.value || 'ISO';
    const inp = document.getElementById('customGenInput');
    if (!inp) return;
    if (tp === 'ESEAL') {
        inp.value = 'CEISA4-TAMPERED-BROKEN-' + (knownContainersDb[0]?.container_number || 'TGHU9191100');
    } else if (tp === 'GATEPASS') {
        inp.value = 'GATEPASS|B 0000 XXX|FAKE1234560|NO-PRE-ADVICE';
    } else if (tp === 'SSCC') {
        const digits = (inp.value || '').replace(/\D/g, '');
        const base17 = (digits.length >= 18 ? digits.slice(-18, -1) : '38991234500000000');
        const validCd = calcGs1Modulo10Digit17(base17) ?? 4;
        const wrongCd = (validCd + 5) % 10;
        inp.value = `(00)${base17}${wrongCd}`;
    } else {
        let cur = (inp.value || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
        if (!/^[A-Z]{4}[0-9]{6,7}$/.test(cur)) cur = 'TGHU9191100';
        const first10 = cur.slice(0, 10);
        const validCd = calcIso6346CheckDigit10(first10) ?? 0;
        let wrongCd = (validCd + 5) % 10;
        if ((knownContainersDb || []).some(c => String(c.container_number || '').toUpperCase() === `${first10}${wrongCd}`)) {
            wrongCd = (validCd + 7) % 10;
        }
        inp.value = `${first10}${wrongCd}`;
    }
    generateAndScanCustomCode(false);
}

function renderCustomGeneratorPreview() {
    const tp = document.getElementById('customGenType')?.value || 'ISO';
    const val = (document.getElementById('customGenInput')?.value || '').trim();
    const svgEl = document.getElementById('customGenBarcodeSvg');
    const qrDiv = document.getElementById('customGenQrDiv');
    if (!svgEl || !qrDiv || !val) return;

    const useQr = (tp === 'ESEAL' || tp === 'GATEPASS' || val.includes('|') || val.startsWith('CEISA'));
    if (useQr) {
        svgEl.classList.add('hidden');
        qrDiv.classList.remove('hidden');
        qrDiv.innerHTML = '';
        if (typeof QRCode !== 'undefined') {
            new QRCode(qrDiv, {
                text: val,
                width: 92,
                height: 92,
                colorDark: val.includes('TAMPERED') || val.includes('0000') ? '#be123c' : '#0170b9',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        }
    } else {
        qrDiv.classList.add('hidden');
        svgEl.classList.remove('hidden');
        if (typeof JsBarcode !== 'undefined') {
            try {
                JsBarcode('#customGenBarcodeSvg', val, {
                    format: 'CODE128',
                    width: 1.55,
                    height: 52,
                    displayValue: true,
                    fontSize: 11,
                    font: 'monospace'
                });
            } catch (e) {}
        }
    }
}

function generateAndScanCustomCode() {
    const val = (document.getElementById('customGenInput')?.value || '').trim();
    if (!val) return;
    renderCustomGeneratorPreview();
    const useQr = val.includes('|') || val.startsWith('CEISA');
    handleDecodedCode(val, useQr ? 'QR_CUSTOM' : 'CODE_128');
}

function downloadCustomGeneratedPng() {
    const val = (document.getElementById('customGenInput')?.value || 'CIDP_CODE').trim();
    const qrImg = document.querySelector('#customGenQrDiv canvas');
    if (qrImg && !document.getElementById('customGenQrDiv').classList.contains('hidden')) {
        triggerDataUrlDownload(qrImg.toDataURL('image/png'), `QR_${val.replace(/[^A-Za-z0-9]/g, '_')}.png`);
        return;
    }
    const svgEl = document.getElementById('customGenBarcodeSvg');
    if (svgEl) downloadSvgElementAsPng(svgEl, `BARCODE_${val.replace(/[^A-Za-z0-9]/g, '_')}.png`);
}

function triggerDataUrlDownload(dataUrl, fileName) {
    const a = document.createElement('a');
    a.href = dataUrl;
    a.download = fileName;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
}

function downloadSvgElementAsPng(svgEl, fileName) {
    try {
        const xml = new XMLSerializer().serializeToString(svgEl);
        const svg64 = btoa(unescape(encodeURIComponent(xml)));
        const img = new Image();
        img.onload = function() {
            const canvas = document.createElement('canvas');
            canvas.width = (img.width || 280) + 24;
            canvas.height = (img.height || 90) + 24;
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(img, 12, 12);
            triggerDataUrlDownload(canvas.toDataURL('image/png'), fileName);
        };
        img.src = 'data:image/svg+xml;base64,' + svg64;
    } catch (e) {}
}

function downloadGalleryCardPng(idx) {
    const item = filteredGalleryItems[idx];
    if (!item) return;
    if (item.renderKind === 'QR') {
        const canvas = document.querySelector(`#galQr_${idx} canvas`);
        if (canvas) triggerDataUrlDownload(canvas.toDataURL('image/png'), `QR_${item.title.replace(/[^A-Za-z0-9]/g, '_')}.png`);
    } else {
        const svg = document.getElementById(`galSvg_${idx}`);
        if (svg) downloadSvgElementAsPng(svg, `BARCODE_${item.title.replace(/[^A-Za-z0-9]/g, '_')}.png`);
    }
}

function buildDynamicGalleryItems() {
    const ssccItems = (knownPalletsDb || []).map((p, i) => {
        let rawSscc = String(p.pallet_sscc || '').replace(/\D/g, '');
        if (rawSscc.length === 17) {
            const cd = calcGs1Modulo10Digit17(rawSscc);
            rawSscc = rawSscc + String(cd ?? 0);
        } else if (rawSscc.length === 18 && !validateGs1Modulo10(rawSscc)) {
            const cd = calcGs1Modulo10Digit17(rawSscc.slice(0, 17));
            if (cd !== null) rawSscc = rawSscc.slice(0, 17) + String(cd);
        }
        const codeStr = `(00)${rawSscc || ('3899123450000000' + String(i + 1).padStart(2, '0'))}`;
        return {
            category: 'SSCC',
            badge: `GS1 SSCC-18 • ${p.rack_location || 'GUDANG CFS'}`,
            badgeCls: 'text-blue-700 bg-blue-100/70',
            title: p.commodity_name || `Palet LCL #${i + 1}`,
            sub: `${p.consignee || 'Konsolidasi CFS'} • Ex: ${p.container_origin || '-'}`,
            code: codeStr,
            renderKind: 'BARCODE',
            formatLabel: 'CODE_128',
            isAnomaly: false
        };
    });

    const sortedContainers = [...(knownContainersDb || [])].sort((a, b) => {
        const va = validateIso6346CheckDigit(a.container_number) ? 0 : 1;
        const vb = validateIso6346CheckDigit(b.container_number) ? 0 : 1;
        return va - vb;
    });

    const isoItems = sortedContainers.map((c) => {
        const loc = c.status === 'on_rail' ? 'Siding Rel KA' : (c.status === 'expected' ? 'Pre-Advice Luar' : `Blok ${c.block || 'A'}-${c.bay || '01'}-${c.row || '01'}-T${c.tier || '1'}`);
        return {
            category: 'ISO',
            badge: `ISO 6346 • ${loc}`,
            badgeCls: 'text-indigo-700 bg-indigo-100/70',
            title: c.container_number,
            sub: `${c.owner_company || 'Shipping Line'} (${c.size_type || '40HC'})`,
            code: c.container_number,
            renderKind: 'BARCODE',
            formatLabel: 'CODE_128',
            isAnomaly: false
        };
    });

    const esealItems = sortedContainers.slice(0, 18).map((c, idx) => {
        const seal = (c.seal_number && c.seal_number !== '-' && c.seal_number !== 'NONE-EMPTY')
            ? c.seal_number
            : `JT701-${8810 + idx}`;
        const cStat = c.customs_status || 'PENDING';
        return {
            category: 'ESEAL',
            badge: `CEISA E-SEAL • ${cStat === 'SPPB_CLEARED' ? 'HIJAU' : cStat}`,
            badgeCls: 'text-emerald-700 bg-emerald-100/70',
            title: `${seal} (${c.container_number})`,
            sub: `${c.owner_company || 'Importir'} • GPS E-Lock`,
            code: `CEISA4-${seal}-${c.container_number}`,
            renderKind: 'QR',
            formatLabel: 'QR_CODE',
            isAnomaly: false
        };
    });

    const anomPlates = new Set((knownAnomaliesDb || []).map(a => String(a.truck_plate || '').replace(/\s+/g, '').toUpperCase()));
    const gatepassItems = (knownTrucksDb || [])
        .filter(t => !anomPlates.has(String(t.license_plate || '').replace(/\s+/g, '').toUpperCase()))
        .slice(0, 18)
        .map((t) => {
        return {
            category: 'GATEPASS',
            badge: `GATE PASS • ${t.gate_lane || 'PRE-GATE'}`,
            badgeCls: 'text-amber-800 bg-amber-100/80',
            title: `${t.license_plate} (${String(t.status || 'scheduled').toUpperCase()})`,
            sub: `${t.driver_name || 'Sopir'} • Box: ${t.container_number || '-'}`,
            code: `GATEPASS|${t.license_plate}|${t.container_number || ''}|${t.do_number || 'VGM-80T'}`,
            renderKind: 'QR',
            formatLabel: 'QR_CODE',
            isAnomaly: false
        };
    });

    // Kartu khusus Uji Kegagalan / Kode Palsu / Segel Putus + Data Anomali Nyata Pre-Advice DB
    const baseSampleCntr = (sortedContainers[0]?.container_number) || 'TGHU9191100';
    const validSampleCd = calcIso6346CheckDigit10(baseSampleCntr.slice(0, 10)) ?? 0;
    const wrongDigit = String((validSampleCd + 5) % 10);
    const fakeIsoCode = baseSampleCntr.slice(0, 10) + wrongDigit;

    const anomalyItems = [
        {
            category: 'ANOMALY',
            badge: 'UJI GAGAL #1 • CHECK DIGIT ISO SALAH',
            badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
            title: `${fakeIsoCode} (Stiker Palsu/Rusak)`,
            sub: `Angka terakhir salah (seharusnya ${validSampleCd}) -> Otomatis FAILED`,
            code: fakeIsoCode,
            renderKind: 'BARCODE',
            formatLabel: 'CODE_128',
            isAnomaly: true
        },
        {
            category: 'ANOMALY',
            badge: 'UJI GAGAL #2 • SSCC MODULO-10 SALAH',
            badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
            title: 'Palet Barcode Cacat Cetak',
            sub: 'Digit ke-18 sengaja disalahkan -> Ditolak Masuk Rak CFS',
            code: '(00)389912345000000009',
            renderKind: 'BARCODE',
            formatLabel: 'CODE_128',
            isAnomaly: true
        },
        {
            category: 'ANOMALY',
            badge: 'UJI GAGAL #3 • KAWAT E-SEAL PUTUS',
            badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
            title: 'Segel Dibuka Paksa di Jalan',
            sub: 'Status TAMPERED-BROKEN -> Wajib Karantina Jalur Merah',
            code: `CEISA4-TAMPERED-BROKEN-${baseSampleCntr}`,
            renderKind: 'QR',
            formatLabel: 'QR_CODE',
            isAnomaly: true
        },
        {
            category: 'ANOMALY',
            badge: 'UJI GAGAL #4 • TRUK LIAR TANPA BOOKING',
            badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
            title: 'B 0000 XXX (Tanpa Pre-Advice)',
            sub: 'QR Tiket Palsu -> Palang Gate Otomatis Mengunci',
            code: 'GATEPASS|B 0000 XXX|FAKE1234560|ILEGAL',
            renderKind: 'QR',
            formatLabel: 'QR_CODE',
            isAnomaly: true
        }
    ];

    // Tambahkan seluruh skenario anomali nyata dari tabel `preadvice` MySQL
    (knownAnomaliesDb || []).forEach((an) => {
        if (an.anomaly_code === 'OCR_CHECKDIGIT_ERROR' && an.actual_container_ocr) {
            anomalyItems.push({
                category: 'ANOMALY',
                badge: `DB ANOMALI • ${an.pre_gate_code} (OCR ERROR)`,
                badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
                title: `${an.actual_container_ocr} (${an.owner_company || 'Importir'})`,
                sub: an.anomaly_title || 'Check Digit OCR Gagal Validasi',
                code: an.actual_container_ocr,
                renderKind: 'BARCODE',
                formatLabel: 'CODE_128',
                isAnomaly: true
            });
        } else if (an.anomaly_code === 'SEAL_TAMPERED') {
            anomalyItems.push({
                category: 'ANOMALY',
                badge: `DB ANOMALI • ${an.pre_gate_code} (SEAL PUTUS)`,
                badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
                title: `${an.container_number} (${an.truck_plate})`,
                sub: an.anomaly_title || 'Segel Pelayaran Putus',
                code: `CEISA4-TAMPERED-BROKEN-${an.container_number}`,
                renderKind: 'QR',
                formatLabel: 'QR_CODE',
                isAnomaly: true
            });
        } else {
            anomalyItems.push({
                category: 'ANOMALY',
                badge: `DB ANOMALI • ${an.pre_gate_code} (${an.anomaly_code})`,
                badgeCls: 'text-rose-800 bg-rose-100 border border-rose-300',
                title: `${an.truck_plate} • ${an.container_number}`,
                sub: an.anomaly_title || 'Tertahan Pre-Gate Interlock',
                code: `GATEPASS|${an.truck_plate}|${an.container_number}|${an.pre_gate_code}`,
                renderKind: 'QR',
                formatLabel: 'QR_CODE',
                isAnomaly: true
            });
        }
    });

    // Interleave untuk tab 'ALL' agar Halaman 1 langsung menampilkan variasi Palet, Kontainer, E-Seal, Truk, & Anomali
    const interleaved = [];
    const maxLen = Math.max(ssccItems.length, isoItems.length, esealItems.length, gatepassItems.length, anomalyItems.length);
    for (let i = 0; i < maxLen; i++) {
        if (ssccItems[i]) interleaved.push(ssccItems[i]);
        if (isoItems[i]) interleaved.push(isoItems[i]);
        if (esealItems[i]) interleaved.push(esealItems[i]);
        if (gatepassItems[i]) interleaved.push(gatepassItems[i]);
        if (i === 0 && anomalyItems[0]) interleaved.push(anomalyItems[0]);
        else if (i > 0 && anomalyItems[i]) interleaved.push(anomalyItems[i]);
    }

    dynamicGalleryCatalog = interleaved;

    const setCnt = (id, n) => { const el = document.getElementById(id); if (el) el.textContent = n; };
    setCnt('cntGal-ALL', dynamicGalleryCatalog.length);
    setCnt('cntGal-SSCC', ssccItems.length);
    setCnt('cntGal-ISO', isoItems.length);
    setCnt('cntGal-ESEAL', esealItems.length);
    setCnt('cntGal-GATEPASS', gatepassItems.length);
    setCnt('cntGal-ANOMALY', anomalyItems.length);

    const badge = document.getElementById('galleryTotalBadge');
    if (badge) badge.textContent = `${dynamicGalleryCatalog.length} Barcode & QR Siap Pindai`;
}

function setBarcodeGalleryCategory(cat) {
    activeGalleryCategory = cat || 'ALL';
    ['ALL', 'SSCC', 'ISO', 'ESEAL', 'GATEPASS', 'ANOMALY'].forEach(k => {
        const btn = document.getElementById(`galTab-${k}`);
        if (!btn) return;
        if (k === activeGalleryCategory) {
            btn.className = (k === 'ANOMALY')
                ? 'px-3 py-1.5 rounded-lg font-bold bg-rose-600 text-white shadow-2xs cursor-pointer transition'
                : 'px-3 py-1.5 rounded-lg font-bold bg-[#0170b9] text-white shadow-2xs cursor-pointer transition';
        } else {
            btn.className = (k === 'ANOMALY')
                ? 'px-3 py-1.5 rounded-lg font-semibold bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100 cursor-pointer transition'
                : 'px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer transition';
        }
    });
    filterDynamicBarcodeGallery(true);
}

function filterDynamicBarcodeGallery(resetPage = false) {
    if (resetPage) activeGalleryPage = 1;
    const q = (document.getElementById('gallerySearchInput')?.value || '').trim().toLowerCase();
    filteredGalleryItems = dynamicGalleryCatalog.filter(it => {
        if (activeGalleryCategory !== 'ALL' && it.category !== activeGalleryCategory) return false;
        if (q !== '') {
            const hay = `${it.title} ${it.sub} ${it.code} ${it.badge}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
    renderDynamicBarcodeGalleryPage();
}

function changeBarcodeGalleryPage(delta) {
    const totalPages = Math.max(1, Math.ceil(filteredGalleryItems.length / GALLERY_PAGE_SIZE));
    activeGalleryPage = Math.max(1, Math.min(totalPages, activeGalleryPage + delta));
    renderDynamicBarcodeGalleryPage();
}

function scanFromDynamicGalleryIdx(globalFilteredIdx) {
    const item = filteredGalleryItems[globalFilteredIdx];
    if (!item) return;
    handleDecodedCode(item.code, item.formatLabel);
    document.getElementById('inspectResultCard')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function renderDynamicBarcodeGalleryPage() {
    const grid = document.getElementById('dynamicBarcodeGalleryGrid');
    if (!grid) return;

    const totalPages = Math.max(1, Math.ceil(filteredGalleryItems.length / GALLERY_PAGE_SIZE));
    if (activeGalleryPage > totalPages) activeGalleryPage = totalPages;

    const pageInd = document.getElementById('galPageIndicator');
    const prevBtn = document.getElementById('btnGalPrev');
    const nextBtn = document.getElementById('btnGalNext');
    if (pageInd) pageInd.textContent = `Hal ${activeGalleryPage}/${totalPages}`;
    if (prevBtn) prevBtn.disabled = (activeGalleryPage <= 1);
    if (nextBtn) nextBtn.disabled = (activeGalleryPage >= totalPages);

    if (filteredGalleryItems.length === 0) {
        grid.innerHTML = `<div class="col-span-full py-10 text-center text-slate-400 text-xs">Tidak ada barcode/QR yang cocok dengan kata kunci pencarian.</div>`;
        return;
    }

    const startIdx = (activeGalleryPage - 1) * GALLERY_PAGE_SIZE;
    const slice = filteredGalleryItems.slice(startIdx, startIdx + GALLERY_PAGE_SIZE);

    grid.innerHTML = slice.map((item, localIdx) => {
        const gIdx = startIdx + localIdx;
        const cardBorder = item.isAnomaly ? 'border-rose-300 bg-rose-50/40' : 'border-slate-200/90 bg-slate-50/70 hover:border-blue-300';
        const mediaBox = item.renderKind === 'QR'
            ? `<div id="galQr_${gIdx}" class="mx-auto"></div>`
            : `<svg id="galSvg_${gIdx}" class="max-w-full h-auto"></svg>`;

        return `
            <div class="p-3.5 border rounded-xl text-center space-y-2 flex flex-col justify-between transition ${cardBorder}">
                <div>
                    <span class="text-[9px] font-bold uppercase px-2 py-0.5 rounded block w-fit mx-auto mb-1.5 ${item.badgeCls}">${escapeScannerHtml(item.badge)}</span>
                    <h5 class="text-xs font-extrabold text-gray-900 truncate" title="${escapeScannerHtml(item.title)}">${escapeScannerHtml(item.title)}</h5>
                    <p class="text-[10px] text-gray-500 truncate" title="${escapeScannerHtml(item.sub)}">${escapeScannerHtml(item.sub)}</p>
                </div>
                <div class="bg-white p-2 rounded-lg border border-gray-200 flex flex-col items-center justify-center min-h-[96px]">
                    ${mediaBox}
                    ${item.renderKind === 'QR' ? `<span class="text-[9px] font-mono text-slate-400 mt-1 truncate max-w-[180px]">${escapeScannerHtml(item.code)}</span>` : ''}
                </div>
                <div class="flex items-center gap-1.5">
                    <button type="button" onclick="scanFromDynamicGalleryIdx(${gIdx})" class="flex-1 py-1.5 px-2 text-[11px] font-bold ${item.isAnomaly ? 'bg-rose-600 hover:bg-rose-700 text-white' : 'bg-white hover:bg-[#0170b9] text-[#0170b9] hover:text-white border border-blue-200'} rounded-lg transition cursor-pointer">
                        ${item.isAnomaly ? 'Uji Deteksi Gagal &rarr;' : 'Uji Dekode Ini &rarr;'}
                    </button>
                    <button type="button" onclick="downloadGalleryCardPng(${gIdx})" class="px-2 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 text-[11px] cursor-pointer" title="Unduh Gambar PNG untuk Uji Upload File">
                        <i class="fa-solid fa-download"></i>
                    </button>
                </div>
            </div>
        `;
    }).join('');

    // Render live JsBarcode & QRCode onto each visible card
    slice.forEach((item, localIdx) => {
        const gIdx = startIdx + localIdx;
        if (item.renderKind === 'QR') {
            const qEl = document.getElementById(`galQr_${gIdx}`);
            if (qEl && typeof QRCode !== 'undefined') {
                try {
                    new QRCode(qEl, {
                        text: item.code,
                        width: 78,
                        height: 78,
                        colorDark: item.isAnomaly ? '#be123c' : '#0170b9',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                } catch (e) {}
            }
        } else {
            const sEl = document.getElementById(`galSvg_${gIdx}`);
            if (sEl && typeof JsBarcode !== 'undefined') {
                try {
                    JsBarcode(`#galSvg_${gIdx}`, item.code, {
                        format: 'CODE128',
                        width: item.code.length > 14 ? 1.25 : 1.55,
                        height: 46,
                        displayValue: true,
                        fontSize: 10,
                        font: 'monospace',
                        lineColor: item.isAnomaly ? '#9f1239' : '#0f172a'
                    });
                } catch (e) {}
            }
        }
    });
}

async function refreshScannerCatalogFromLiveStream() {
    const btn = document.getElementById('btnRefreshGalleryDb');
    if (btn) btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-[11px]"></i><span>Sync...</span>';
    try {
        const res = await fetch('api/stream_twin.php?poll=1&force=1');
        const st = await res.json();
        if (st && st.physical) {
            const liveSlots = [].concat(st.physical.active_slots || [], st.physical.in_transit_containers || [], st.physical.on_rail_containers || []);
            if (liveSlots.length > 0) {
                knownContainersDb = liveSlots.map(s => ({
                    container_number: s.container_number,
                    size_type: s.size_type,
                    cargo_type: s.type,
                    seal_number: s.seal_number,
                    owner_company: s.owner,
                    block: s.block,
                    bay: s.bay,
                    row: s.row,
                    tier: s.tier,
                    customs_status: s.customs,
                    gross_weight_kg: s.weight,
                    status: s.status
                }));
            }
            if (Array.isArray(st.physical.cfs_pallets)) {
                knownPalletsDb = st.physical.cfs_pallets;
            }
            if (Array.isArray(st.physical.trucks)) {
                knownTrucksDb = st.physical.trucks;
            }
            buildDynamicGalleryItems();
            filterDynamicBarcodeGallery(false);
            const totEl = document.getElementById('statDbIdentities');
            if (totEl) totEl.textContent = `${knownContainersDb.length + knownPalletsDb.length + knownTrucksDb.length} Kode Aktif`;
            if (window.cidpToast) cidpToast('Galeri Barcode Diperbarui', 'Data kontainer, palet CFS, & truk terbaru berhasil ditarik dari database.', 'success');
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Gagal Sync DB', e.message, 'warning');
    } finally {
        if (btn) btn.innerHTML = '<i class="fa-solid fa-rotate text-[11px]"></i><span>Sync DB Terbaru</span>';
    }
}

// Render Tabel Riwayat Scan
function renderScanLogTable() {
    const tbody = document.getElementById('scanLogBody');
    if (!scanLog || scanLog.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" class="py-8 text-center text-gray-400">Belum ada aktivitas pemindaian yang dicatat.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    const limVal = document.getElementById('scanLogLimitSelect')?.value || '10';
    const itemsToShow = (limVal === 'all') ? scanLog : scanLog.slice(0, parseInt(limVal, 10) || 10);
    itemsToShow.forEach((item, idx) => {
        const tr = document.createElement('tr');
        tr.className = "hover:bg-slate-50/70 transition-colors";
        const safeCode = escapeScannerHtml(item.code || '');
        const isExpected = String(item.status || '').toUpperCase() === 'EXPECTED';
        const preMatch = (knownPreadviceDb || []).find(p => String(p.container_number || '').toUpperCase() === String(item.code || '').toUpperCase() && p.status === 'SCHEDULED');
        const dbBadge = item.dbSaved
            ? '<span class="block text-[9.5px] font-mono text-emerald-700 font-bold mt-0.5"><i class="ti ti-database-check"></i> Terekam DB</span>'
            : '<span class="block text-[9.5px] font-mono text-slate-400 mt-0.5">Menyimpan...</span>';
        tr.innerHTML = `
            <td class="py-2.5 px-3 text-center font-bold text-gray-400 font-mono">${idx + 1}</td>
            <td class="py-2.5 px-3.5 text-gray-500 font-mono text-[11px] whitespace-nowrap">${escapeScannerHtml(item.time || '-')}</td>
            <td class="py-2.5 px-3.5 font-bold font-mono text-gray-900">${safeCode}</td>
            <td class="py-2.5 px-3.5"><span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-700">${escapeScannerHtml((item.standard || '').split('(')[0])}</span></td>
            <td class="py-2.5 px-3.5">
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold ${item.checkDigit === 'VALID' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'}">
                    ${escapeScannerHtml(item.checkDigit || 'VALID')}
                </span>
            </td>
            <td class="py-2.5 px-3.5 text-gray-700 font-medium">${escapeScannerHtml(item.entity || '-')}</td>
            <td class="py-2.5 px-3.5 text-center">
                <span class="px-2 py-0.5 rounded text-[10px] font-bold ${item.status === 'IN_YARD' || item.status === 'TEREKAM DB' ? 'bg-blue-50 text-blue-700' : 'bg-amber-50 text-amber-700'}">
                    ${escapeScannerHtml(item.status || '-')}
                </span>
                ${dbBadge}
            </td>
            <td class="py-2.5 px-3.5 text-right whitespace-nowrap space-x-1">
                <button type="button" onclick="inspectFromScanLog('${safeCode}')" class="px-2 py-1 rounded-lg bg-[#0170b9] hover:bg-[#004b87] text-white text-[10.5px] font-bold cursor-pointer inline-flex items-center gap-1" title="Buka detail & tombol aksi di Inspector atas">
                    <i class="ti ti-focus-2 text-xs"></i> Aksi
                </button>
                ${(isExpected && preMatch) ? `<button type="button" onclick="scannerTriggerGateIn('${escapeScannerHtml(preMatch.pre_gate_code)}', '${safeCode}', this)" class="px-2 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10.5px] font-bold cursor-pointer inline-flex items-center gap-1"><i class="ti ti-barrier-block text-xs"></i> Gate-In</button>` : ''}
                <a href="dashboard.php?page=gate&ctr=${encodeURIComponent(item.code || '')}" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold inline-flex items-center" title="Proses di modul Gate"><i class="ti ti-arrow-right text-xs"></i></a>
            </td>
        `;
        tbody.appendChild(tr);
    });
}

function inspectFromScanLog(code) {
    handleDecodedCode(code, 'INSPECT_ONLY', false);
    const card = document.getElementById('inspectResultCard');
    if (card) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function clearScanLog() {
    scanLog = [];
    renderScanLogTable();
}

function copyRawCode() {
    const text = document.getElementById('inspectRawText').textContent;
    if (!text) return;
    navigator.clipboard.writeText(text).then(() => {
        if (window.cidpToast) cidpToast('Kode Disalin', text, 'success');
    });
}

function toggleCameraMirror() {
    cameraFlipHorizontal = !cameraFlipHorizontal;
    const readerEl = document.getElementById('reader');
    const lbl = document.getElementById('mirrorStateLabel');
    if (readerEl) readerEl.classList.toggle('cidp-flip-x', cameraFlipHorizontal);
    if (lbl) lbl.textContent = cameraFlipHorizontal ? 'Un-Mirror' : 'Normal';
}

async function scannerDispatchPallet(sscc, btn) {
    if (window.cidpConfirm) {
        const ok = await window.cidpConfirm({
            title: 'Konfirmasi Dispatch Palet CFS',
            target: sscc,
            message: 'Keluarkan palet ' + sscc + ' dari rak gudang CFS (status menjadi DISPATCHED)?',
            confirmText: 'Ya, Dispatch Palet',
            cancelText: 'Tidak',
            tone: 'primary'
        });
        if (!ok) return;
    }
    if (btn) btn.disabled = true;
    try {
        const res = await fetch('api/cfs_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'dispatch_pallet', pallet_sscc: sscc })
        });
        const d = await res.json();
        if (res.ok && d.success) {
            (knownPalletsDb || []).forEach(p => {
                if (String(p.pallet_sscc || '').includes(sscc.replace(/\D/g, '').slice(-18))) {
                    p.status = 'DISPATCHED';
                }
            });
            if (window.cidpToast) cidpToast('Palet Berhasil Di-Dispatch', d.message || 'Status palet diperbarui.', 'success');
            handleDecodedCode(sscc, 'ACTION_UPDATED', false);
        } else {
            if (window.cidpToast) cidpToast('Dispatch Gagal', d.message || 'Periksa status SPPB/palet.', 'warning');
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Kesalahan Jaringan', e.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function scannerTriggerGateIn(preCode, containerNo, btn) {
    if (window.cidpConfirm) {
        const ok = await window.cidpConfirm({
            title: 'Konfirmasi Gate-In Armada',
            target: (preCode || '-') + ' • ' + (containerNo || '-'),
            message: 'Catat kedatangan & buka palang Gate-In untuk kontainer ' + (containerNo || preCode) + '?',
            confirmText: 'Ya, Proses Gate-In',
            cancelText: 'Tidak',
            tone: 'primary'
        });
        if (!ok) return;
    }
    if (btn) btn.disabled = true;
    try {
        const res = await fetch('api/edge_simulator.php?action=run_step&step_id=1&code=' + encodeURIComponent(preCode), { method: 'POST' });
        const d = await res.json();
        if (d && d.success) {
            (knownPreadviceDb || []).forEach(p => {
                if (p.pre_gate_code === preCode) p.status = 'ARRIVED';
            });
            if (window.cidpToast) cidpToast('Gate-In Berhasil', d.message || ('Kontainer ' + containerNo + ' masuk ke gerbang.'), 'success');
            handleDecodedCode(containerNo || preCode, 'GATE_IN_OK', false);
        } else {
            if (window.cidpToast) cidpToast('Interlock Gate', (d && (d.error || d.message)) || 'Tertahan validasi gate.', 'warning');
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Kesalahan Jaringan', e.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function scannerPayBilling(containerNo, amount, btn) {
    if (window.cidpConfirm) {
        const ok = await window.cidpConfirm({
            title: 'Konfirmasi Pelunasan Tagihan',
            target: containerNo + ' • Rp ' + Number(amount || 0).toLocaleString('id-ID'),
            message: 'Lunasi seluruh tagihan tertunggak kontainer ' + containerNo + ' dan sinkronkan otomatis ke Odoo ERP?',
            confirmText: 'Ya, Lunasi & Sync Odoo',
            cancelText: 'Tidak',
            tone: 'primary'
        });
        if (!ok) return;
    }
    if (btn) btn.disabled = true;
    try {
        const res = await fetch('api/dryport_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'pay_invoice_smart', container_number: containerNo })
        });
        const d = await res.json();
        if (res.ok && d.success) {
            if (unpaidBillingByCtr && unpaidBillingByCtr[containerNo]) {
                delete unpaidBillingByCtr[containerNo];
            }
            if (window.cidpToast) cidpToast('Tagihan Lunas & Tersinkron', d.message || 'Faktur lunas dan didorong ke Odoo.', 'success');
            handleDecodedCode(containerNo, 'BILLING_PAID', false);
        } else {
            if (window.cidpToast) cidpToast('Gagal Pelunasan', d.message || 'Periksa status faktur.', 'warning');
        }
    } catch (e) {
        if (window.cidpToast) cidpToast('Kesalahan Jaringan', e.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function logCurrentScan() {
    const code = (document.getElementById('inspectRawText')?.textContent || '').trim();
    if (!code) {
        if (window.cidpToast) cidpToast('Belum Ada Hasil Pindai', 'Pilih sampel atau pindai barcode/QR terlebih dahulu.', 'warning');
        return;
    }
    try {
        const res = await fetch('api/ingest_event.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                event_type: 'HANDHELD_AIDC_SCAN',
                source_device: 'AIDC-OPTICAL-SCANNER',
                payload: {
                    code: code,
                    format: document.getElementById('inspectFormatBadge')?.textContent || 'AUTO'
                }
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            const dec = data.decision_summary || {};
            if (window.cidpToast) {
                cidpToast('Audit AIDC Tercatat (' + (dec.verdict || 'OK') + ')', (dec.reason || data.tri_flow?.information || 'Data scan terkirim ke api/ingest_event.php.'), 'success');
            }
        } else {
            if (window.cidpToast) cidpToast('Gagal Catat Audit AIDC', data.error || data.message || 'Ditolak ingest API', 'warning');
        }
    } catch (err) {
        if (window.cidpToast) cidpToast('Kesalahan Jaringan Scanner', err.message, 'error');
    }
}

function exportScanLogCSV() {
    if (!scanLog || scanLog.length === 0) {
        if (window.cidpToast) cidpToast('Log Kosong', 'Belum ada data scan untuk diekspor.', 'warning');
        return;
    }

    let csv = "No,Waktu,Kode,Format,CheckDigit,Entitas,Status\n";
    scanLog.forEach(row => {
        csv += `"${row.no}","${row.time}","${row.code}","${row.standard}","${row.checkDigit}","${row.entity}","${row.status}"\n`;
    });

    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement("a");
    const url = URL.createObjectURL(blob);
    link.setAttribute("href", url);
    link.setAttribute("download", `CIDP_QA_AIDC_SCAN_LOG_${Date.now()}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// Inisialisasi Galeri Barcode & QR Dinamis dari Database Saat Halaman Dimuat
document.addEventListener('DOMContentLoaded', () => {
    setTimeout(initCameraDevices, 300);

    if (Array.isArray(initialAidcLogsDb) && initialAidcLogsDb.length) {
        scanLog = initialAidcLogsDb.slice();
        scanCounter = scanLog.length;
        const statEl = document.getElementById('statScanCount');
        if (statEl) statEl.textContent = scanCounter + ' Scan';
        renderScanLogTable();
    }

    buildDynamicGalleryItems();
    filterDynamicBarcodeGallery(true);
    renderCustomGeneratorPreview();

    const customInput = document.getElementById('customGenInput');
    if (customInput) {
        customInput.addEventListener('input', renderCustomGeneratorPreview);
        customInput.addEventListener('keydown', (ev) => {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                generateAndScanCustomCode();
            }
        });
    }

    const urlParams = new URLSearchParams(window.location.search);
    const queryCode = urlParams.get('query') || urlParams.get('code');
    if (queryCode) {
        setTimeout(() => {
            handleDecodedCode(queryCode, 'AUTO_QUERY');
        }, 400);
    }
});
</script>
