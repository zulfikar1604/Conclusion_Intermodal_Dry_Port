<?php
/**
 * Conclusion Intermodal Dry Port (CIDP) 35 Ha
 * Modul: Real-Time 3D WebGL (Three.js) & 2D Digital Twin Monitoring Console
 * File: pages/digital_twin.php
 * 
 * Memantau 3 Aliran Sinkron secara Real-Time (Event-Driven):
 * 1. Aliran Fisik (3D WebGL Three.js Scene & 2D Spatial SVG — Alat bergerak HANYA saat ada data masuk/berubah)
 * 2. Aliran Data / Informasi (Telemetri RFID, OCR, CEISA 4.0, IoT Reefer, CAN-Bus Alat Berat)
 * 3. Aliran Finansial (Argo Akrual Tarif, LoLo, VGM, Dwell Time, Invoice)
 */

require_once __DIR__ . '/layout_master.php';
require_once __DIR__ . '/../api/twin_state_helper.php';

// Ambil snapshot awal state & katalog SSoT 10 lajur Gate (6 Gate-In + 4 Gate-Out)
$twin_initial = get_live_twin_state($pdo, false);
$twin_gate_lanes = array_values(cidp_gate_lane_catalog());
?>

<!-- Three.js, OrbitControls & Tween.js (Offline Local Vendor dengan CDN Fallback) -->
<script src="assets/vendor/three.min.js"></script>
<script>if (typeof THREE === 'undefined') document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"><\/script>');</script>
<script src="assets/vendor/OrbitControls.js"></script>
<script>if (typeof THREE !== 'undefined' && typeof THREE.OrbitControls === 'undefined') document.write('<script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"><\/script>');</script>
<script src="assets/vendor/tween.umd.js"></script>
<script>if (typeof TWEEN === 'undefined') document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/tween.js/18.6.4/tween.umd.js"><\/script>');</script>
<script src="assets/js/twin-motion-engine.js?v=<?= @filemtime(__DIR__ . '/../assets/js/twin-motion-engine.js') ?: time() ?>"></script>

<style>
@keyframes twinFloatToast {
    0% { opacity: 0; transform: translateY(12px) scale(0.9); }
    15% { opacity: 1; transform: translateY(0px) scale(1.02); }
    80% { opacity: 1; transform: translateY(-16px) scale(1); }
    100% { opacity: 0; transform: translateY(-32px) scale(0.95); }
}
.twin-toast-anim {
    animation: twinFloatToast 2.8s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
.twin-3d-label {
    position: absolute;
    transform: translate(-50%, -100%);
    pointer-events: auto;
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
    max-width: 195px;
    overflow: hidden;
    text-overflow: ellipsis;
    transition: opacity 0.15s ease;
    will-change: left, top;
}
.tos-scroll::-webkit-scrollbar { height: 5px; width: 5px; }
.tos-scroll::-webkit-scrollbar-track { background: transparent; }
.tos-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }
.tos-bay-cell {
    transition: transform 0.12s ease, box-shadow 0.12s ease;
}
.tos-bay-cell:hover {
    transform: scale(1.32);
    z-index: 10;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.35);
}
@keyframes twinSlotFlash {
    0%, 100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.65); }
    50% { box-shadow: 0 0 0 4px rgba(6, 182, 212, 0.45); }
}
.twin-slot-live-flash {
    animation: twinSlotFlash 1.2s ease-in-out infinite;
}
.twin-blueprint-grid-bg {
    background-color: #f8fafc;
    background-image:
        linear-gradient(to right, rgba(148, 163, 184, 0.14) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(148, 163, 184, 0.14) 1px, transparent 1px);
    background-size: 16px 16px;
}
body.cidp-twin-embed #twinPageRoot > :not(#twinMainSplitGrid),
body.cidp-twin-embed #twinRightPlanCol,
body.cidp-twin-embed #twinLeft3DCol > div:not(:first-child):not(#webglTwinContainer) {
    display: none !important;
}
body.cidp-twin-embed #twinPageRoot {
    height: 100dvh !important;
    margin: 0 !important;
    padding: 0 !important;
    overflow: hidden !important;
}
body.cidp-twin-embed #twinMainSplitGrid {
    display: block !important;
    height: 100dvh !important;
    margin: 0 !important;
}
body.cidp-twin-embed #twinLeft3DCol {
    height: 100dvh !important;
    min-height: 100dvh !important;
    border-radius: 0 !important;
    border: 0 !important;
    padding: 6px 8px !important;
}
body.cidp-twin-embed #webglTwinContainer {
    height: auto !important;
    min-height: 0 !important;
    flex: 1 1 0% !important;
}
</style>

<div id="twinPageRoot" class="space-y-4 font-sans text-slate-800 animate-fadeIn">
    
    <!-- =================================================================== -->
    <!-- 1. TOP HEADER BAR: STATUS ENGINE, KONEKSI REAL-TIME, QUICK TRIGGER -->
    <!-- =================================================================== -->
    <div id="twinTopHeaderBar" class="bg-white/95 backdrop-blur-md rounded-2xl p-4 sm:p-5 shadow-xs border border-slate-200/90 relative overflow-hidden flex flex-col xl:flex-row items-start xl:items-center justify-between gap-4">
        <!-- Subtle Vector Batik Watermark -->
        <div class="absolute -right-6 -top-6 w-36 h-36 pointer-events-none opacity-[0.06] z-0" aria-hidden="true">
            <svg width="100%" height="100%" viewBox="0 0 100 100" fill="none" stroke="#004b87" stroke-width="1.6">
                <ellipse cx="50" cy="22" rx="16" ry="24" />
                <ellipse cx="50" cy="78" rx="16" ry="24" />
                <ellipse cx="22" cy="50" rx="24" ry="16" />
                <ellipse cx="78" cy="50" rx="24" ry="16" />
                <circle cx="50" cy="50" r="4.5" fill="#ea580c" />
            </svg>
        </div>

        <div class="relative z-10">
            <div class="flex items-center gap-2 flex-wrap">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-blue-50 text-[#0170b9] border border-blue-200">
                    <i class="fa-solid fa-cube"></i> WebGL 3D
                </span>
                <span id="twinConnectionBadge" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-700 border border-emerald-200">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>
                    <span id="twinConnectionText">SSE Stream Live</span>
                </span>
                <span id="twinMotionStateBadge" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-slate-100 text-slate-600 border border-slate-200 transition-colors">
                    <i class="fa-solid fa-satellite-dish text-slate-400"></i>
                    <span id="twinMotionStateText">Standby</span>
                </span>
                <span class="text-[11px] font-mono text-slate-400">
                    <strong id="latencyDisplay" class="text-slate-600 font-bold">&lt; 35ms</strong>
                </span>
            </div>
            <h1 class="text-xl sm:text-2xl font-black text-slate-900 tracking-tight mt-1">
                Digital Twin 3D <span class="text-[#0170b9]">WebGL</span> &amp; <span class="text-orange-600">Monitoring Real-Time</span>
            </h1>
        </div>

        <!-- Right Quick Controls -->
        <div class="relative z-10 flex flex-wrap items-center gap-2 w-full xl:w-auto">
            <button type="button" onclick="syncTwinLiveState(this)" id="btnSyncTwinLive" class="px-3.5 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs transition-colors flex items-center gap-1.5 cursor-pointer shadow-xs">
                <i class="ti ti-refresh text-sm"></i>
                <span>Sinkronkan Live</span>
            </button>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 1A-ANOMALY: PANEL INTERLOCK & KEPUTUSAN SOP PENOLAKAN / RESOLUSI    -->
    <!-- =================================================================== -->
    <div id="twinAnomalyBanner" class="hidden bg-gradient-to-r from-rose-50 via-amber-50/70 to-white rounded-2xl border-2 border-rose-400 shadow-md p-3.5 sm:p-4 space-y-3 text-xs">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 border-b border-rose-200 pb-2.5">
            <div class="flex items-start gap-2.5">
                <span class="w-9 h-9 rounded-xl bg-rose-600 text-white flex items-center justify-center text-sm shrink-0 animate-pulse">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </span>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase bg-rose-600 text-white">INTERLOCK 3D AKTIF — OPERASI DITAHAN</span>
                        <span id="twinAnomCode" class="px-2 py-0.5 rounded text-[10px] font-mono font-extrabold bg-rose-100 text-rose-800 border border-rose-300">DOC_DO_EXPIRED</span>
                        <span id="twinAnomAsset" class="font-mono font-extrabold text-slate-900 bg-white px-2 py-0.5 rounded border border-slate-300">-</span>
                    </div>
                    <h3 id="twinAnomTitle" class="text-sm font-black text-rose-950 mt-1">Masalah Validasi Dokumen / Fisik Terdeteksi</h3>
                    <p id="twinAnomDesc" class="text-[11.5px] text-slate-700 mt-0.5 leading-snug">-</p>
                </div>
            </div>
            <button type="button" onclick="document.getElementById('twinAnomalyBanner').classList.add('hidden')" class="self-end lg:self-start text-slate-400 hover:text-slate-700 font-bold px-2 py-1 cursor-pointer">
                <i class="fa-solid fa-xmark mr-1"></i>Tutup
            </button>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-2.5">
            <div class="bg-white rounded-xl p-3 border border-rose-200 flex flex-col justify-between gap-2">
                <div>
                    <span class="text-[10px] font-black uppercase text-rose-700"><i class="fa-solid fa-ban mr-1"></i>OPSI 1 — SOP PENOLAKAN &amp; PUTAR BALIK (TURN-BACK)</span>
                    <p id="twinAnomRejectTxt" class="text-[11px] text-slate-600 mt-1">Tolak truk masuk terminal, kunci palang gate, dan terbitkan Berita Acara Penolakan Gate.</p>
                </div>
                <button type="button" onclick="resolveTwinAnomaly('reject')" class="w-full py-2 px-3 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-xs transition flex items-center justify-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-truck-arrow-right"></i>
                    <span>Tolak &amp; Putar Balik (Cetak BA Penolakan)</span>
                </button>
            </div>
            <div class="bg-white rounded-xl p-3 border border-emerald-200 flex flex-col justify-between gap-2">
                <div>
                    <span class="text-[10px] font-black uppercase text-emerald-700"><i class="fa-solid fa-screwdriver-wrench mr-1"></i>OPSI 2 — SOP PENYELESAIAN / KOREKSI &amp; OVERRIDE</span>
                    <p id="twinAnomResolveTxt" class="text-[11px] text-slate-600 mt-1">Koreksi dokumen / terbitkan amandemen VGM / pasang segel baru, buka interlock, dan lanjutkan ke Yard.</p>
                </div>
                <button type="button" onclick="resolveTwinAnomaly('resolve')" class="w-full py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-extrabold text-xs transition flex items-center justify-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-circle-check"></i>
                    <span>Atasi Masalah Sesuai SOP &amp; Lanjutkan 3D</span>
                </button>
            </div>
        </div>
    </div>

    <div id="twinBaSlipBanner" class="hidden bg-white rounded-2xl border-2 border-slate-800 shadow-md p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div class="flex items-center gap-2.5">
            <span id="twinBaIcon" class="w-8 h-8 rounded-xl bg-emerald-600 text-white flex items-center justify-center text-sm shrink-0"><i class="fa-solid fa-file-signature"></i></span>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <span id="twinBaNo" class="font-mono font-black text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded border border-indigo-200">BA-CIDP</span>
                    <strong id="twinBaTitle" class="text-slate-900 font-black">-</strong>
                </div>
                <div id="twinBaDesc" class="text-[11px] text-slate-600 mt-0.5">-</div>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" onclick="printTwinBaSlip()" class="px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white font-bold cursor-pointer inline-flex items-center gap-1.5">
                <i class="fa-solid fa-print"></i> Cetak Slip BA (A4)
            </button>
            <a href="dashboard.php?page=integration" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold">Lihat Antrean &amp; DLQ</a>
            <button type="button" onclick="document.getElementById('twinBaSlipBanner').classList.add('hidden')" class="px-2.5 py-1.5 rounded-lg bg-slate-900 text-white font-bold cursor-pointer">OK</button>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 1B. PANEL DISPATCH DATA GERAK ALAT REAL-TIME (15 UNIT MHE)          -->
    <!-- =================================================================== -->
    <div class="bg-white rounded-2xl p-3 sm:px-4 shadow-xs border border-slate-200/90 flex flex-col lg:flex-row lg:items-center justify-between gap-3 text-xs">
        <div class="flex items-center gap-2.5 shrink-0">
            <span class="w-8 h-8 rounded-xl bg-blue-50 border border-blue-200 text-[#0170b9] flex items-center justify-center shrink-0">
                <i class="fa-solid fa-tower-broadcast"></i>
            </span>
            <span class="font-extrabold text-slate-800">Kontrol 15 Armada &amp; MHE</span>
        </div>

        <div class="flex flex-wrap items-center gap-1.5">
            <!-- Pilih 1 dari 15 Unit Alat Berat / MHE -->
            <div class="flex items-center gap-1.5 bg-slate-50 px-2.5 py-1.5 rounded-xl border border-slate-200">
                <span class="text-[10px] font-bold text-slate-400 uppercase">Unit:</span>
                <select id="dispatchEquipSelect" class="bg-transparent font-extrabold text-slate-800 focus:outline-none cursor-pointer text-xs">
                    <optgroup label="Reach Stacker (4 Unit)">
                        <option value="RS-02">RS-02 (Kalmar Blok B)</option>
                        <option value="RS-01">RS-01 (Kalmar Blok A)</option>
                        <option value="RS-03">RS-03 (Kalmar Reefer)</option>
                        <option value="RS-04">RS-04 (Kalmar Blok C/D)</option>
                    </optgroup>
                    <optgroup label="E-RTG &amp; Rail Gantry (5 Unit)">
                        <option value="RTG-01">RTG-01 (RMGC Rail Siding)</option>
                        <option value="RTG-02">RTG-02 (E-RTG Blok A)</option>
                        <option value="RTG-03">RTG-03 (E-RTG Blok B)</option>
                        <option value="RTG-04">RTG-04 (E-RTG Blok C)</option>
                        <option value="RTG-05">RTG-05 (E-RTG Blok D)</option>
                    </optgroup>
                    <optgroup label="Forklift Gudang LCL &amp; Behandle (4 Unit)">
                        <option value="FL-01">FL-01 (Forklift 3.5T Rampa D1-D5)</option>
                        <option value="FL-03">FL-03 (Forklift 3.5T Timbangan HW-21)</option>
                        <option value="FL-04">FL-04 (Forklift Zona Staging LCL)</option>
                        <option value="FL-02">FL-02 (Forklift 5T Behandle Blok E)</option>
                    </optgroup>
                    <optgroup label="Shuttle Terminal Tractor (2 Unit)">
                        <option value="CDP-TT-01">CDP-TT-01 (Shuttle LCL &harr; Rail)</option>
                        <option value="CDP-TT-02">CDP-TT-02 (Shuttle Customs &harr; Blok E)</option>
                    </optgroup>
                </select>
            </div>

            <!-- Tombol Target Zona Cepat (Termasuk Gudang LCL & Behandle) -->
            <button type="button" onclick="dispatchEquipmentMoveZone('CFS_DOCK', 145, 308)" class="px-2.5 py-1.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold border border-emerald-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-warehouse text-[10px]"></i><span>Ke Rampa LCL</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('CFS_RACK', 92, 345)" class="px-2.5 py-1.5 rounded-xl bg-teal-50 hover:bg-teal-100 text-teal-700 font-bold border border-teal-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-boxes-packing text-[10px]"></i><span>Ke Staging LCL</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('BLOK_A', 270, 220)" class="px-2.5 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-blue-700 font-bold border border-blue-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-location-dot text-[10px]"></i><span>Blok A</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('BLOK_B', 490, 220)" class="px-2.5 py-1.5 rounded-xl bg-sky-50 hover:bg-sky-100 text-sky-700 font-bold border border-sky-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-location-dot text-[10px]"></i><span>Blok B</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('BLOK_C', 270, 465)" class="px-2.5 py-1.5 rounded-xl bg-purple-50 hover:bg-purple-100 text-purple-700 font-bold border border-purple-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-location-dot text-[10px]"></i><span>Blok C</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('REEFER', 755, 225)" class="px-2.5 py-1.5 rounded-xl bg-cyan-50 hover:bg-cyan-100 text-cyan-700 font-bold border border-cyan-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-snowflake text-[10px]"></i><span>Reefer</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('BEHANDLE_E', 805, 468)" class="px-2.5 py-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold border border-rose-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-x-ray text-[10px]"></i><span>Behandle E</span>
            </button>
            <button type="button" onclick="dispatchEquipmentMoveZone('RAIL_SIDING', 600, 615)" class="px-2.5 py-1.5 rounded-xl bg-orange-50 hover:bg-orange-100 text-orange-700 font-bold border border-orange-200 transition cursor-pointer flex items-center gap-1">
                <i class="fa-solid fa-train text-[10px]"></i><span>Rel KA</span>
            </button>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- 2. MAIN SPLIT-VIEW CONSOLE: 3D TERMINAL (KIRI) & TOS PLAN (KANAN)   -->
    <!-- =================================================================== -->
    <div id="twinMainSplitGrid" class="grid grid-cols-1 xl:grid-cols-12 gap-4 items-stretch">
        
        <!-- KOLOM KIRI (XL:COL-7): KANVAS 3D WEBGL THREE.JS -->
        <div id="twinLeft3DCol" class="xl:col-span-7 bg-white rounded-2xl p-3 sm:p-4 shadow-xs border border-slate-200/90 relative overflow-hidden flex flex-col justify-between min-h-[560px] xl:min-h-[calc(100dvh-145px)] transition-all duration-200">
            
            <!-- Canvas Toolbar: Camera Presets, Color Mode, Coordinates, Lighting -->
            <div class="flex items-center justify-between pb-2.5 mb-2 border-b border-slate-100 flex-wrap gap-2 text-xs">
                <div class="flex items-center gap-2 font-mono flex-wrap">
                    <span id="viewportModeTitle" class="text-[#0170b9] font-extrabold uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-cubes"></i> 3D TERMINAL LIVE (15 MHE + CFS)
                    </span>
                    <span class="text-slate-300">|</span>
                    <span id="canvasGpsHover" class="text-slate-500 text-[10.5px] font-mono">Koordinat: (X: 350, Y: 300)</span>
                </div>

                <!-- 3D Camera Preset & Theme Controls -->
                <div id="toolbar3DCameras" class="flex items-center gap-1 flex-wrap">
                    <button type="button" onclick="setTwin3DCamera('overview')" class="px-2 py-1 rounded-lg bg-[#0170b9] text-white text-[10.5px] font-bold transition cursor-pointer" id="camBtn-overview" title="Sudut Drone 35 Hektar">Drone</button>
                    <button type="button" onclick="setTwin3DCamera('cfs')" class="px-2 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-cfs" title="Zoom Interior Gudang LCL, Rampa D1-D5 (Truk Bongkar &amp; Ambil) &amp; Staging Kargo">LCL</button>
                    <button type="button" onclick="setTwin3DCamera('gate')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-gate" title="Plaza Gate 6-In / 4-Out &amp; Koridor Jarak Yard">Gate</button>
                    <button type="button" onclick="setTwin3DCamera('yard')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-yard" title="Container Yard Blok A-D &amp; E-RTG">Yard</button>
                    <button type="button" onclick="setTwin3DCamera('reefer')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-reefer" title="Reefer Cold Chain &amp; Behandle Blok E">Reefer</button>
                    <button type="button" onclick="setTwin3DCamera('rail')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-rail" title="Intermodal Rail Siding Pasoso">Rel KA</button>
                    <button type="button" onclick="setTwin3DCamera('top')" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer" id="camBtn-top" title="Tampak Atas Orthographic">90&deg;</button>
                    <button type="button" onclick="toggleTwinColorMode()" id="btnColorMode" class="px-2 py-1 rounded-lg bg-sky-50 hover:bg-sky-100 text-[#0170b9] border border-sky-200 text-[10.5px] font-bold transition cursor-pointer" title="Ubah Mode Warna 3D: Merek Pelayaran Nyata -> Flow TOS -> Jenis Kargo">
                        <i class="fa-solid fa-palette mr-0.5"></i><span>Warna: Merek</span>
                    </button>
                    <button type="button" onclick="toggleTwin3DLabels()" class="px-2 py-1 rounded-lg bg-slate-800 text-white text-[10.5px] font-bold transition cursor-pointer" id="btnToggle3DLabels" title="Tampilkan / Sembunyikan Label Mengambang"><i class="fa-solid fa-tag"></i></button>
                    <button type="button" onclick="toggleTwin3DNightMode()" class="w-7 h-7 rounded-lg bg-sky-50 hover:bg-sky-100 text-sky-700 border border-sky-200 flex items-center justify-center text-xs transition cursor-pointer ml-0.5" id="btnTwinNight" title="Ubah Tema Siang Terang (TOS Daylight) / Shift Malam">
                        <i class="fa-solid fa-moon" id="iconTwinLight"></i>
                    </button>
                    <button type="button" onclick="toggleTwin3DExpand()" class="w-7 h-7 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 flex items-center justify-center text-xs transition cursor-pointer ml-0.5" id="btnTwinExpand3D" title="Lebarkan Panel 3D Selayar Penuh">
                        <i class="fa-solid fa-up-right-and-down-left-from-center" id="iconTwinExpand3D"></i>
                    </button>
                </div>

            </div>

            <!-- =========================================================== -->
            <!-- VIEWPORT 1: 3D WEBGL THREE.JS CANVAS CONTAINER (DEFAULT)    -->
            <!-- =========================================================== -->
            <div id="webglTwinContainer" class="relative w-full flex-1 h-[60dvh] sm:h-[66dvh] xl:h-[calc(100dvh-250px)] min-h-[480px] bg-[#cbd5e1] rounded-xl overflow-hidden border border-slate-300 select-none">
                <canvas id="twinWebglCanvas" class="w-full h-full block cursor-grab active:cursor-grabbing"></canvas>

                <!-- Floating 3D HTML Labels Overlay (Projected from 3D world coords) -->
                <div id="twin3DLabelsOverlay" class="absolute inset-0 pointer-events-none overflow-hidden z-10"></div>

                <!-- Floating Financial & Telemetry Toasts Overlay -->
                <div id="twinFloatingToasts" class="absolute bottom-14 right-4 flex flex-col gap-2 pointer-events-none z-30"></div>

                <!-- Top-Left Live WebGL Telemetry + TOS Legend Pill (Matching Reference Image) -->
                <div class="absolute top-2.5 left-2.5 right-2.5 pointer-events-none flex flex-wrap items-center justify-between gap-2 z-20">
                    <div class="bg-white/90 backdrop-blur-md border border-slate-300/90 rounded-xl px-2.5 py-1 text-[10.5px] text-slate-800 font-mono flex items-center gap-2 shadow-sm">
                        <span id="webglPulseDot" class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span class="font-extrabold text-[#0170b9]">3D LIVE TOS</span>
                        <span class="text-slate-300">|</span>
                        <span id="webglActiveActionText" class="text-slate-700 font-semibold max-w-[200px] sm:max-w-xs truncate">Sinkronisasi Realtime DB...</span>
                    </div>
                    <div id="twinLegendPill" class="bg-white/90 backdrop-blur-md border border-slate-300/90 rounded-xl px-2.5 py-1 text-[10px] text-slate-700 font-bold flex flex-wrap items-center gap-2 shadow-sm">
                        <span class="inline-flex items-center gap-1" title="Maersk Line"><span class="w-2.5 h-2.5 rounded-xs bg-sky-400 inline-block"></span>MAEU</span>
                        <span class="inline-flex items-center gap-1" title="MSC Mediterranean"><span class="w-2.5 h-2.5 rounded-xs bg-yellow-500 inline-block"></span>MSCU</span>
                        <span class="inline-flex items-center gap-1" title="CMA CGM"><span class="w-2.5 h-2.5 rounded-xs bg-blue-900 inline-block"></span>CMAU</span>
                        <span class="inline-flex items-center gap-1" title="Ocean Network Express"><span class="w-2.5 h-2.5 rounded-xs bg-pink-600 inline-block"></span>ONEU</span>
                        <span class="inline-flex items-center gap-1" title="Hapag-Lloyd"><span class="w-2.5 h-2.5 rounded-xs bg-orange-500 inline-block"></span>HLCU</span>
                        <span class="inline-flex items-center gap-1" title="Samudera Indonesia"><span class="w-2.5 h-2.5 rounded-xs bg-red-600 inline-block"></span>TGHU</span>
                    </div>
                </div>

                <!-- Bottom-Left Selected 3D Object Inspector Card -->
                <div id="twin3DInspectorCard" class="hidden absolute bottom-3 left-3 bg-slate-900/95 backdrop-blur-md border border-cyan-500/40 rounded-xl p-3 text-xs text-white font-mono shadow-xl z-20 max-w-xs">
                    <div class="flex items-center justify-between pb-1.5 mb-1.5 border-b border-slate-800">
                        <span id="inspTitle" class="font-extrabold text-cyan-400">RS-02 KALMAR DRG450</span>
                        <button type="button" onclick="close3DInspector()" class="text-slate-400 hover:text-white text-xs ml-3 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
                    </div>
                    <div id="inspBody" class="space-y-1 text-[10.5px] text-slate-300"></div>
                </div>
            </div>

            <!-- Interactive Quick Zone Blueprint Trigger Bar -->
            <div class="mt-2.5 pt-2 border-t border-slate-100 space-y-2">
                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <span class="text-[10.5px] font-extrabold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                        <i class="fa-solid fa-compass-drafting text-[#0170b9]"></i>
                        <span>Desain Slot:</span>
                    </span>
                    <div class="flex items-center gap-1 flex-wrap text-[10px] font-bold">
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'A')" class="px-2 py-0.5 rounded-md bg-blue-50 hover:bg-blue-100 text-blue-800 border border-blue-200 transition cursor-pointer">Yard A</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'B')" class="px-2 py-0.5 rounded-md bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 transition cursor-pointer">Yard B</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'C')" class="px-2 py-0.5 rounded-md bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 transition cursor-pointer">Yard C</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'D')" class="px-2 py-0.5 rounded-md bg-violet-50 hover:bg-violet-100 text-violet-800 border border-violet-200 transition cursor-pointer">Yard D</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'REEFER')" class="px-2 py-0.5 rounded-md bg-cyan-50 hover:bg-cyan-100 text-cyan-800 border border-cyan-200 transition cursor-pointer"><i class="fa-solid fa-snowflake mr-0.5"></i>Reefer</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'E')" class="px-2 py-0.5 rounded-md bg-rose-50 hover:bg-rose-100 text-rose-800 border border-rose-200 transition cursor-pointer">Blok E/DG</button>
                        <button type="button" onclick="openTwinZoneBlueprint('YARD_BLOCK', 'EMPTY')" class="px-2 py-0.5 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 transition cursor-pointer">Empty</button>
                        <button type="button" onclick="openTwinZoneBlueprint('CFS', 'CFS')" class="px-2 py-0.5 rounded-md bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 transition cursor-pointer"><i class="fa-solid fa-warehouse mr-0.5"></i>Gudang LCL</button>
                        <button type="button" onclick="openTwinZoneBlueprint('GATE', 'GATE')" class="px-2 py-0.5 rounded-md bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 transition cursor-pointer"><i class="fa-solid fa-torii-gate mr-0.5"></i>Gate 10 Lajur</button>
                        <button type="button" onclick="openTwinZoneBlueprint('RAIL', 'RAIL')" class="px-2 py-0.5 rounded-md bg-orange-50 hover:bg-orange-100 text-orange-800 border border-orange-200 transition cursor-pointer"><i class="fa-solid fa-train mr-0.5"></i>Rel KA</button>
                    </div>
                </div>

                <!-- Bar Kontrol Siklus Bongkar/Muat KA -> Truk Internal & Tagih Invoice -->
                <div class="flex flex-wrap items-center justify-between gap-2 pt-1.5 border-t border-slate-100 bg-slate-50/80 px-2.5 py-2 rounded-xl text-[10.5px]">
                    <div class="flex items-center gap-2 min-w-0">
                        <span class="w-2 h-2 rounded-full bg-amber-500 shrink-0" id="twinRailStatusDot"></span>
                        <span class="font-bold text-slate-700 shrink-0">Operasi KA Siding:</span>
                        <span id="twinRailBatchStatus" class="font-mono font-extrabold text-[#004b87] truncate">Menyiapkan antrean gerbong...</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button" id="btnTwinArriveLoaded" onclick="twinDispatchRailAction('rail_arrive_loaded', this)" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-extrabold cursor-pointer flex items-center gap-1 shadow-2xs" title="Datangkan Kereta Impor (KA 2518) dari Koridor Priok ke Track-01 CIDP">
                            <i class="fa-solid fa-train-subway text-[10px]"></i><span>Datangkan KA Barang</span>
                        </button>
                        <button type="button" id="btnTwinArriveEmpty" onclick="twinDispatchRailAction('rail_arrive_empty', this)" class="px-2.5 py-1 rounded-lg bg-[#004b87] hover:bg-[#0170b9] text-white font-extrabold cursor-pointer flex items-center gap-1 shadow-2xs" title="Datangkan Kereta Kosong (KA 2519) ke Track-02 CIDP">
                            <i class="fa-solid fa-trailer text-[10px]"></i><span>Datangkan KA Kosong</span>
                        </button>
                        <button type="button" id="btnTwinDepartTrain" onclick="twinDispatchRailAction('rail_depart_train', this)" disabled class="px-2.5 py-1 rounded-lg bg-slate-200 text-slate-400 font-bold flex items-center gap-1 cursor-not-allowed" title="Berangkatkan Kereta dari Track Siding menuju Pelabuhan Priok">
                            <i class="fa-solid fa-paper-plane text-[10px]"></i><span>Berangkatkan KA</span>
                        </button>
                        <button type="button" onclick="replayTwinRailBatch()" class="px-2.5 py-1 rounded-lg bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-bold cursor-pointer flex items-center gap-1" title="Putar Ulang Siklus Bongkar/Muat Gerbong 3D">
                            <i class="fa-solid fa-rotate-right text-[10px]"></i><span>Ulangi Siklus KA</span>
                        </button>
                        <button type="button" onclick="executeTwinRealRailStep(this)" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold cursor-pointer flex items-center gap-1 shadow-2xs" title="Eksekusi Nyata 1 Kontainer ke/dari KA &amp; Terbitkan Invoice Billing">
                            <i class="fa-solid fa-file-invoice-dollar text-[10px]"></i><span>Simpan Bongkar/Muat KA + Tagih Invoice</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- AI CO-PILOT 3D QUICK COMMAND BAR (DIRECT IN-TWIN CONTROL) -->
            <div id="twinAiQuickCommandBar" class="mt-2.5 rounded-xl bg-gradient-to-r from-[#002f5e] via-[#003b73] to-[#015596] p-2.5 text-white border border-[#0170b9]/40 shadow-xs space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <div class="flex items-center gap-1.5 text-[11px] font-extrabold tracking-wide shrink-0">
                        <span class="w-6 h-6 rounded-lg bg-gradient-to-br from-[#ea580c] to-amber-500 flex items-center justify-center shadow-xs">
                            <i class="fa-solid fa-robot text-[10px]"></i>
                        </span>
                        <span>AI Co-Pilot 3D</span>
                    </div>
                    <div class="flex-1 min-w-[200px] flex items-center gap-1.5 bg-white/95 rounded-lg px-2.5 py-1 border border-white/40">
                        <input id="twinAiPromptInput" type="text" placeholder="Suruh AI bergerak di 3D (mis: Auto-slot yard, Muat ke KA 2519, Rebalance gate)..."
                            class="flex-1 bg-transparent text-slate-900 placeholder:text-slate-400 text-[11px] font-medium focus:outline-none">
                        <button type="button" id="twinAiRunBtn" onclick="aiTwinQuickExecute()"
                            class="px-2.5 py-1 rounded-md bg-gradient-to-r from-[#ea580c] to-amber-500 hover:opacity-95 text-white text-[10.5px] font-extrabold cursor-pointer shrink-0 flex items-center gap-1 transition">
                            <i class="fa-solid fa-play text-[9px]"></i>
                            <span>Eksekusi 3D</span>
                        </button>
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-[10px]">
                    <div class="flex flex-wrap items-center gap-1">
                        <button type="button" onclick="aiTwinQuickExecute('Jalankan operasional SOP end-to-end 1 kontainer dari Gate-In sampai selesai Gate-Out')" class="px-2 py-0.5 rounded-full bg-emerald-500/25 hover:bg-emerald-500/40 text-emerald-100 font-bold cursor-pointer transition border border-emerald-400/30">SOP End-to-End</button>
                        <button type="button" onclick="aiTwinQuickExecute('Jalankan operasional SOP paralel 3 truk melalui Gate-In dan eksekusi Work Order Alat serentak')" class="px-2 py-0.5 rounded-full bg-cyan-500/25 hover:bg-cyan-500/40 text-cyan-100 font-bold cursor-pointer transition border border-cyan-400/30">SOP Paralel (3 Unit)</button>
                        <button type="button" onclick="aiTwinQuickExecute('Muat kontainer SPPB_CLEARED ke kereta KA 2519')" class="px-2 py-0.5 rounded-full bg-white/10 hover:bg-white/20 text-white/90 font-semibold cursor-pointer transition">Muat KA 2519</button>
                        <button type="button" onclick="aiTwinQuickExecute('Rebalance antrean gate plaza')" class="px-2 py-0.5 rounded-full bg-white/10 hover:bg-white/20 text-white/90 font-semibold cursor-pointer transition">Rebalance Gate</button>
                        <button type="button" onclick="aiTwinQuickExecute('Selamatkan semua reefer alarm dan siagakan RS-03')" class="px-2 py-0.5 rounded-full bg-white/10 hover:bg-white/20 text-white/90 font-semibold cursor-pointer transition">Rescue Reefer</button>
                    </div>
                    <span id="twinAiStatusLine" class="hidden text-[10px] font-mono text-amber-200 truncate max-w-md"></span>
                </div>
            </div>

        </div>

        <!-- KOLOM KANAN (XL:COL-5 ATAU XL:COL-12 SAAT WIDE): BLUEPRINT ZONA INTERAKTIF / TOS OVERVIEW -->
        <div id="twinRightPlanCol" class="xl:col-span-5 flex flex-col gap-4">

            <!-- PANEL DESAIN ARSITEKTUR ZONA REAL-TIME (MUNCUL SAAT KLIK YARD / GUDANG / GATE / REL KA) -->
            <div id="twinZoneBlueprintCard" class="hidden bg-white rounded-2xl p-3.5 sm:p-4 shadow-sm border-2 border-[#0170b9]/35 flex-1 flex flex-col justify-between gap-3 relative overflow-hidden">
                <!-- Header Blueprint & Navigasi Cepat Antar Zona -->
                <div class="space-y-2 border-b border-slate-200 pb-2.5">
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span id="zbHeaderIcon" class="w-8 h-8 rounded-xl bg-[#0170b9] text-white flex items-center justify-center text-sm shrink-0 shadow-2xs">
                                <i class="fa-solid fa-compass-drafting"></i>
                            </span>
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="px-1.5 py-0.2 rounded text-[9px] font-mono font-extrabold uppercase bg-blue-50 text-[#0170b9] border border-blue-200">DESAIN SLOT LIVE</span>
                                    <span id="zbLiveSyncPill" class="inline-flex items-center gap-1 px-1.5 py-0.2 rounded text-[9px] font-mono font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>REAL-TIME DB
                                    </span>
                                </div>
                                <h3 id="zbHeaderTitle" class="text-sm font-black text-slate-900 truncate mt-0.5">Desain Arsitektur Blok Yard</h3>
                                <p id="zbHeaderSubtitle" class="text-[10.5px] text-slate-500 truncate">Pemetaan Slot Kosong vs Terisi secara real-time</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-1 shrink-0">
                            <button type="button" onclick="toggleZoneBlueprintWide()" id="btnZbWide" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10px] font-bold transition cursor-pointer flex items-center gap-1" title="Perlebar / Kembalikan Ukuran Panel Desain">
                                <i class="fa-solid fa-expand text-[10px]"></i><span class="hidden sm:inline">Perlebar</span>
                            </button>
                            <button type="button" onclick="closeTwinZoneBlueprint()" class="px-2 py-1 rounded-lg bg-slate-900 hover:bg-slate-700 text-white text-[10px] font-bold transition cursor-pointer flex items-center gap-1" title="Kembali ke Work Queues &amp; Bay Plan">
                                <i class="fa-solid fa-arrow-left text-[10px]"></i><span>Ringkasan</span>
                            </button>
                        </div>
                    </div>

                    <!-- Switcher Tab Zona Cepat di Dalam Blueprint -->
                    <div id="zbZoneTabs" class="flex items-center gap-1 overflow-x-auto tos-scroll pb-0.5 text-[10px] font-bold"></div>

                    <!-- KPI Ringkasan Kapasitas: Total vs Terisi vs Kosong -->
                    <div id="zbKpiStrip" class="grid grid-cols-4 gap-1.5 text-center font-mono"></div>
                </div>

                <!-- Kanvas Utama Desain Arsitektur (Yard Grid / Gudang LCL 5 Rampa & Staging / Gate 10 Lajur / Rel Gerbong) -->
                <div id="zbBlueprintViewport" class="twin-blueprint-grid-bg rounded-xl border border-slate-200/90 p-2.5 sm:p-3 flex-1 overflow-y-auto max-h-[455px] tos-scroll space-y-3 text-xs">
                </div>

                <!-- Bar Detail Slot / Rampa / Lajur Terpilih di Bawah Blueprint -->
                <div id="zbSelectedDetailBar" class="rounded-xl bg-slate-900 text-white p-2.5 font-mono text-[10.5px] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div class="text-slate-300"><i class="fa-solid fa-hand-pointer text-cyan-400 mr-1.5"></i>Klik kotak <strong class="text-emerald-400">KOSONG</strong> atau <strong class="text-amber-300">TERISI</strong> di atas untuk rincian posisi &amp; muatan.</div>
                </div>
            </div>

            <!-- STACK DEFAULT RINGKASAN KANAN: WORK QUEUES + BAY PLAN -->
            <div id="tosDefaultRightStack" class="flex flex-col gap-4 flex-1">

            <!-- PANEL KANAN ATAS: EQUIPMENT WORK QUEUES (ANTREAN LOADING / UNLOADING) -->
            <div class="bg-white rounded-2xl p-3.5 sm:p-4 shadow-xs border border-slate-200/90 flex flex-col">
                <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-100 gap-2 flex-wrap">
                    <div class="flex items-center gap-2">
                        <span class="w-6 h-6 rounded-lg bg-orange-50 border border-orange-200 text-orange-600 flex items-center justify-center text-[11px]">
                            <i class="fa-solid fa-list-check"></i>
                        </span>
                        <div>
                            <h3 class="text-xs font-extrabold text-slate-900 uppercase tracking-wider">Work Queues &mdash; Antrean Alat Berat</h3>
                        </div>
                    </div>
                    <span id="tosTotalQueueMoves" class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-slate-100 text-slate-700 border border-slate-200">
                        Sync...
                    </span>
                </div>

                <!-- List of Equipment Work Rows (RS-01, RS-02, RS-03, RTG-01, FL-01..04) -->
                <div id="tosEquipmentQueuesList" class="divide-y divide-slate-100 text-xs">
                    <div class="py-4 text-center text-slate-400 text-[11px] font-mono">Memuat antrean kerja alat berat...</div>
                </div>
            </div>

            <!-- PANEL KANAN BAWAH: BAY PLAN / PETA OKUPANSI BLOK & SLOT REAL-TIME -->
            <div class="bg-white rounded-2xl p-3.5 sm:p-4 shadow-xs border border-slate-200/90 flex-1 flex flex-col justify-between relative">
                <div>
                    <div class="flex items-center justify-between pb-2 mb-2.5 border-b border-slate-100 gap-2 flex-wrap">
                        <div class="flex items-center gap-2">
                            <h3 class="text-xs font-black text-slate-900 uppercase tracking-wider">BAY PLAN</h3>
                            <div class="inline-flex rounded-lg bg-slate-100 p-0.5 border border-slate-200 text-[10px] font-bold">
                                <button type="button" onclick="setBayPlanFilter('all')" id="bpTab-all" class="px-2 py-0.5 rounded-md bg-white text-slate-900 shadow-2xs cursor-pointer">Semua</button>
                                <button type="button" onclick="setBayPlanFilter('yard')" id="bpTab-yard" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Yard A-D</button>
                                <button type="button" onclick="setBayPlanFilter('special')" id="bpTab-special" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Reefer/E/Empty</button>
                                <button type="button" onclick="setBayPlanFilter('facility')" id="bpTab-facility" class="px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Rail/CFS/Gate</button>
                            </div>
                        </div>
                        <span id="bayPlanSummaryPill" class="text-[10px] font-mono font-bold text-slate-500">Live condition</span>
                    </div>

                    <!-- Floating Bay Plan Cell Hover Tooltip -->
                    <div id="bayPlanHoverTooltip" class="hidden fixed z-50 pointer-events-none bg-slate-900/95 text-white border border-slate-700 rounded-xl px-3 py-2 text-[10.5px] font-mono shadow-xl max-w-xs"></div>

                    <!-- Multi-Block Bay Matrix Grid (Blok A..D, Reefer, E/DG, Empty, Rail, CFS/Gate) -->
                    <div id="tosBayPlanGrid" class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                        <div class="col-span-full py-6 text-center text-slate-400 text-[11px] font-mono">Memuat peta slot blok...</div>
                    </div>
                </div>

                <!-- Reference TOS Color Legend Footer -->
                <div class="mt-3 pt-2.5 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-[10px] text-slate-600">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-[2px] bg-orange-500 inline-block"></span> Unload Inbound</span>
                        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-[2px] bg-emerald-500 inline-block"></span> Load Outbound</span>
                        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-[2px] bg-slate-500 inline-block"></span> Stored</span>
                        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-[2px] bg-rose-600 inline-block"></span> Hold</span>
                        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-[2px] bg-white border border-slate-300 inline-block"></span> Kosong</span>
                    </div>
                </div>
            </div>

            </div><!-- /#tosDefaultRightStack -->

        </div>

    </div>

    <!-- =================================================================== -->
    <!-- 2B. PANEL SINKRONISASI 3 ALIRAN (GATE/MHE, CFS/CEISA, & FINANSIAL)  -->
    <!-- =================================================================== -->
    <div id="twinLowerThreeGrid" class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-stretch">

        <!-- KARTU 1: SCANNER GERBANG & TELEMETRI CAN-BUS MHE -->
        <div class="lg:col-span-4 bg-white rounded-2xl p-4 shadow-xs border border-slate-200/90 flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-2">
                <h3 class="text-xs font-bold text-slate-900 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-microchip text-blue-600"></i>
                    <span>Telemetri Gate &amp; CAN-Bus MHE</span>
                </h3>
                <span class="w-2 h-2 rounded-full bg-blue-500"></span>
            </div>

            <div class="space-y-2.5 text-xs flex-1">
                <!-- Scanner Card: ANPR, OCR & Multi-Lane Plaza (6 IN + 4 OUT) -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-[11px] font-mono text-slate-500">
                        <span class="font-bold text-slate-700">PLAZA GERBANG (6 IN &bull; 4 OUT)</span>
                        <span id="ocrStatusBadge" class="text-emerald-600 font-bold"><i class="fa-solid fa-circle-check"></i> 10 LAJUR LIVE</span>
                    </div>
                    <div class="flex items-center justify-between font-mono">
                        <span class="text-slate-500 text-[11px]">Truk / Pelat:</span>
                        <span id="liveTruckPlate" class="font-bold text-slate-900 text-sm">-</span>
                    </div>
                    <div class="flex items-center justify-between font-mono">
                        <span class="text-slate-500 text-[11px]">Boks Kontainer:</span>
                        <span id="liveContainerNo" class="font-bold text-blue-600 text-sm">-</span>
                    </div>
                    <div class="flex items-center justify-between font-mono text-[11px]">
                        <span class="text-slate-500">Berat Timbangan:</span>
                        <span id="liveWeightKg" class="font-bold text-slate-500">Belum ada truk aktif</span>
                    </div>
                    <!-- Live 10-Lane Pill Grid: 6 Gate-In + 4 Gate-Out -->
                    <div class="pt-1.5 mt-1 border-t border-slate-200/80 space-y-1">
                        <div class="flex items-center justify-between text-[9.5px] font-mono font-bold text-slate-500">
                            <span>INBOUND (IN-01..06)</span>
                            <span>OUTBOUND (OUT-01..04)</span>
                        </div>
                        <div id="twinGateLanePills" class="grid grid-cols-5 gap-1 font-mono text-[9.5px]"></div>
                    </div>
                </div>

                <!-- Equipment CAN-Bus Live Telemetry Card -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="font-bold text-slate-700">TELEMETRI CAN-BUS ALAT BERAT</span>
                        <span id="rs02TelemetryBadge" class="px-2 py-0.2 rounded text-[9.5px] font-bold bg-orange-100 text-orange-700 border border-orange-200">RS-02 STANDBY</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="text-slate-500">Posisi GPS Spasial:</span>
                        <span id="rs02GpsCoordText" class="font-bold text-slate-800">(X: 350, Y: 300)</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="text-slate-500">Spreader / Mast:</span>
                        <span id="rs02SpreaderText" class="font-bold text-slate-700">UNLOCKED (Kosong)</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- KARTU 2: GUDANG LCL (BONGKAR & AMBIL), CEISA 4.0 & REEFER IOT -->
        <div class="lg:col-span-4 bg-white rounded-2xl p-4 shadow-xs border border-slate-200/90 flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-2">
                <h3 class="text-xs font-bold text-slate-900 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-warehouse text-emerald-600"></i>
                    <span>Gudang LCL, CEISA &amp; Reefer</span>
                </h3>
                <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
            </div>

            <div class="space-y-2.5 text-xs flex-1">
                <!-- Gudang LCL (Rampa Bongkar & Ambil) Live Telemetry Card -->
                <div class="p-3 rounded-xl bg-emerald-50/50 border border-emerald-200 flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="font-bold text-emerald-900 flex items-center gap-1.5">
                            <i class="fa-solid fa-warehouse text-emerald-600"></i>
                            GUDANG LCL (BONGKAR &amp; AMBIL)
                        </span>
                        <span id="cfsActiveJobsBadge" class="px-2 py-0.2 rounded text-[9.5px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-300">
                            <?= (int)($twin_initial['physical']['cfs_summary']['active_jobs'] ?? 0) ?> RAMPA AKTIF
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="text-slate-600">Kargo LCL di Gudang:</span>
                        <span id="cfsPalletsInRackText" class="font-bold text-emerald-700">
                            <?= (int)($twin_initial['physical']['cfs_summary']['pallets_in_rack'] ?? 0) ?> Siap Ambil (<?= (int)($twin_initial['physical']['cfs_summary']['pallets_dispatched'] ?? 0) ?> Diambil)
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="text-slate-600">Timbangan HW-21 / Vol:</span>
                        <span id="cfsTotalWeightCbmText" class="font-bold text-slate-800">
                            <?= number_format((float)($twin_initial['physical']['cfs_summary']['total_weight_kg'] ?? 0), 0, ',', '.') ?> kg &bull; <?= number_format((float)($twin_initial['physical']['cfs_summary']['total_cbm'] ?? 0), 1, ',', '.') ?> CBM
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[10.5px] font-mono">
                        <span class="text-slate-600">Status Pintu D1–D5:</span>
                        <span id="cfsActiveRampsText" class="font-bold text-emerald-800">Rampa D1–D5 Siaga (Auto HW-06)</span>
                    </div>
                </div>

                <!-- CEISA 4.0 Bea Cukai Validation Card -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-[11px] font-mono">
                        <span class="font-bold text-slate-700">INTEGRASI CEISA 4.0 DJBC</span>
                        <span id="ceisaSyncTime" class="text-slate-400">Sync: Real-time</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-500 text-[11px]">Persetujuan Pengeluaran:</span>
                        <span id="ceisaStatusBadge" class="px-2 py-0.5 rounded text-[10px] font-extrabold uppercase bg-emerald-100 text-emerald-700 border border-emerald-200">
                            SPPB CLEARED &#10003;
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-mono text-slate-500">
                        <span>Tingkat Kepatuhan:</span>
                        <span id="ceisaCompliancePct" class="font-bold text-slate-800">100% Zero Defect</span>
                    </div>
                </div>

                <!-- Reefer Telematics Cold Chain -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between">
                    <div>
                        <div class="font-bold text-slate-700 text-[11px]">REEFER MONITORING IOT</div>
                        <div class="text-[10px] text-emerald-600 font-bold mt-0.5">300 Plug Mandiri</div>
                    </div>
                    <div class="text-right">
                        <div id="reeferTempDisplay" class="text-base font-extrabold font-mono text-cyan-600">-18.4 &deg;C</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- KARTU 3: ALIRAN FINANSIAL & BILLING ENGINE LIVE -->
        <div class="lg:col-span-4 bg-white text-slate-800 rounded-2xl p-4 shadow-xs border border-slate-200/90 flex flex-col justify-between gap-3">
            <div>
                <div class="flex items-center justify-between mb-3 border-b border-slate-100 pb-2">
                    <h3 class="text-xs font-extrabold text-slate-900 uppercase tracking-wider flex items-center gap-2">
                        <i class="fa-solid fa-file-invoice-dollar text-orange-600"></i>
                        <span>Aliran Finansial &amp; Billing</span>
                    </h3>
                    <span class="w-2 h-2 rounded-full bg-orange-500"></span>
                </div>

                <!-- Grand Total Accrued Revenue Today -->
                <div class="mb-3 p-3 rounded-xl bg-emerald-50/60 border border-emerald-200">
                    <div class="text-[10.5px] font-bold text-emerald-800 uppercase tracking-wider">Total Akrual Pendapatan</div>
                    <div id="financialTotalRevenue" class="text-2xl font-black text-emerald-700 font-mono tracking-tight mt-0.5">
                        Rp <?= number_format($twin_initial['financial']['total_revenue_accrued_idr'], 0, ',', '.') ?>
                    </div>
                </div>

                <!-- 5 Tariff Breakdown Chips -->
                <div class="grid grid-cols-2 gap-2 text-xs mb-3">
                    <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] text-slate-500 font-semibold">Jasa Timbang 80T:</div>
                        <div id="finWeighFee" class="text-xs font-bold font-mono text-slate-900 mt-0.5">
                            Rp <?= number_format($twin_initial['financial']['weighbridge_fee_idr'], 0, ',', '.') ?>
                        </div>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] text-slate-500 font-semibold">Lift-Off / Lift-On:</div>
                        <div id="finLoLoFee" class="text-xs font-bold font-mono text-slate-900 mt-0.5">
                            Rp <?= number_format($twin_initial['financial']['liftoff_fee_idr'], 0, ',', '.') ?>
                        </div>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] text-slate-500 font-semibold">Dwell Time Yard:</div>
                        <div id="finStorageFee" class="text-xs font-bold font-mono text-slate-900 mt-0.5">
                            Rp <?= number_format($twin_initial['financial']['storage_dwell_fee_idr'], 0, ',', '.') ?>
                        </div>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] text-slate-500 font-semibold">Daya Reefer 380V:</div>
                        <div id="finReeferFee" class="text-xs font-bold font-mono text-slate-900 mt-0.5">
                            Rp <?= number_format($twin_initial['financial']['reefer_power_fee_idr'], 0, ',', '.') ?>
                        </div>
                    </div>
                    <div class="col-span-2 p-2 rounded-xl bg-emerald-50/60 border border-emerald-200 flex items-center justify-between">
                        <div class="text-[10px] text-emerald-800 font-bold uppercase">Jasa Gudang CFS:</div>
                        <div id="finCfsFee" class="text-xs font-extrabold font-mono text-emerald-700">
                            Rp <?= number_format((int)($twin_initial['financial']['cfs_fee_idr'] ?? 0), 0, ',', '.') ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Settlement Status Progress -->
            <div class="pt-2 border-t border-slate-100">
                <div class="flex items-center justify-between text-[11px] font-semibold text-slate-600 mb-1.5">
                    <span>Status Pelunasan Kasir / Bank:</span>
                    <span id="settlementPctDisplay" class="font-bold text-emerald-700 font-mono"><?= $twin_initial['financial']['settlement_ratio_pct'] ?>% Lunas</span>
                </div>
                <div class="w-full bg-slate-100 h-2 rounded-full overflow-hidden border border-slate-200">
                    <div id="settlementBar" class="h-full bg-emerald-500 transition-all duration-500" style="width: <?= $twin_initial['financial']['settlement_ratio_pct'] ?>%;"></div>
                </div>
                <div class="flex items-center justify-between text-[10px] font-mono text-slate-500 mt-2">
                    <span>Lunas: <strong id="paidAmountDisplay" class="text-emerald-700">Rp <?= number_format($twin_initial['financial']['paid_amount_idr'], 0, ',', '.') ?></strong></span>
                    <span>Piutang: <strong id="pendingAmountDisplay" class="text-amber-700">Rp <?= number_format($twin_initial['financial']['pending_amount_idr'], 0, ',', '.') ?></strong></span>
                </div>
            </div>
        </div>

    </div>

    <!-- =================================================================== -->
    <!-- 3. BOTTOM FULL-WIDTH: LIVE HARDWARE BUS & EVENT LOG STREAM TICKER   -->
    <!-- =================================================================== -->
    <div id="twinBottomEventLog" class="bg-white rounded-2xl p-4 shadow-xs border border-slate-200/90 relative overflow-hidden">
        <div class="flex items-center justify-between mb-2">
            <div class="text-xs font-bold text-slate-900 uppercase tracking-wider flex items-center gap-2">
                <i class="fa-solid fa-network-wired text-orange-600"></i>
                <span>Hardware Event Bus &amp; Activity Log (Real-Time Ingestion Feed)</span>
            </div>
            <div class="text-[11px] font-mono text-slate-400">
                Pembaruan Terakhir: <span id="lastEventTime" class="text-slate-700 font-bold"><?= date('d/m H:i:s') ?> WIB</span>
            </div>
        </div>

        <div id="hardwareEventStream" class="space-y-1.5 font-mono text-xs max-h-36 overflow-y-auto pr-1">
            <?php foreach (array_slice($twin_initial['information']['recent_events'], 0, 5) as $ev): ?>
                <div class="flex items-center justify-between p-2 rounded-lg bg-slate-50 border border-slate-200/70 hover:bg-orange-50/50 transition-colors">
                    <div class="flex items-center gap-2.5 truncate">
                        <span class="px-2 py-0.5 rounded text-[9.5px] font-bold uppercase bg-slate-200 text-slate-700">
                            <?= htmlspecialchars($ev['event_type']) ?>
                        </span>
                        <span class="font-bold text-slate-900"><?= htmlspecialchars($ev['container_number'] ?? '-') ?></span>
                        <span class="text-slate-500 truncate"><?= htmlspecialchars($ev['notes'] ?? '') ?></span>
                    </div>
                    <div class="flex items-center gap-3 shrink-0 text-[11px] text-slate-400">
                        <?php if ((float)$ev['billable_amount'] > 0): ?>
                            <span class="text-emerald-600 font-bold">+Rp <?= number_format($ev['billable_amount'], 0, ',', '.') ?></span>
                        <?php endif; ?>
                        <span><?= !empty($ev['created_at']) ? date('d/m H:i:s', strtotime($ev['created_at'])) . ' WIB' : date('d/m H:i:s') . ' WIB' ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

</div>

<!-- ======================================================================= -->
<!-- JAVASCRIPT: THREE.JS WEBGL 3D ENGINE + SSE REAL-TIME EVENT KINEMATICS   -->
<!-- ======================================================================= -->
<script>
/**
 * 3D WebGL (Three.js) & 2D SVG Real-Time Digital Twin Engine
 * Prinsip Utama: EVENT-DRIVEN KINEMATICS
 * Alat berat (RS-01, RS-02, RS-03, RTG-01, Truk, Gate Barrier) diam saat standby,
 * dan HANYA bergerak ketika ada perubahan data/event masuk dari SSE / API!
 */
let currentTwinState = <?= json_encode($twin_initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const TWIN_GATE_LANES = <?= json_encode($twin_gate_lanes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const TWIN_GATE_LANE_MAP = Object.fromEntries(TWIN_GATE_LANES.map(l => [l.code, l]));
let previousEventId = null;
let previousRevenue = <?= (float)($twin_initial['financial']['total_revenue_accrued_idr'] ?? 0) ?>;
let activeRenderMode = '3d'; // '3d' | '2d'

let sseConnection = null;
let reconnectTimer = null;
let pollFallbackTimer = null;

// 2D Canvas Pan & Zoom State
let canvasScale = 1.0;
let canvasTranslateX = 0;
let canvasTranslateY = 0;

// 2D & 3D Target Coordinates (in 1200x760 SVG coordinate space, mapped to 3D world space)
// mencakup 15 Unit MHE Kanonik Perusahaan + 1 Truk Kontainer Aktif
const sprites = {
    truck: { currentX: 658, currentY: -112, targetX: 658, targetY: -112, heading: -Math.PI / 2, isMoving: false, visible: true },
    rs01:  { currentX: 150, currentY: 200, targetX: 150, targetY: 200, heading: 0, isMoving: false, carried: null },
    rs02:  { currentX: 350, currentY: 300, targetX: 350, targetY: 300, heading: 0, isMoving: false, carried: null },
    rs03:  { currentX: 720, currentY: 240, targetX: 720, targetY: 240, heading: 0, isMoving: false, carried: null },
    rs04:  { currentX: 270, currentY: 545, targetX: 270, targetY: 545, heading: 0, isMoving: false, carried: null },
    rtg01: { currentX: 600, currentY: 600, targetX: 600, targetY: 600, heading: 0, isMoving: false, carried: null },
    rtg02: { currentX: 270, currentY: 250, targetX: 270, targetY: 250, heading: 0, isMoving: false, carried: null },
    rtg03: { currentX: 490, currentY: 250, targetX: 490, targetY: 250, heading: 0, isMoving: false, carried: null },
    rtg04: { currentX: 270, currentY: 470, targetX: 270, targetY: 470, heading: 0, isMoving: false, carried: null },
    rtg05: { currentX: 490, currentY: 470, targetX: 490, targetY: 470, heading: 0, isMoving: false, carried: null },
    fl01:  { currentX: 140, currentY: 240, targetX: 140, targetY: 240, heading: 0, isMoving: false, carried: null },
    fl02:  { currentX: 835, currentY: 470, targetX: 835, targetY: 470, heading: 0, isMoving: false, carried: null },
    fl03:  { currentX: 148, currentY: 310, targetX: 148, targetY: 310, heading: 0, isMoving: false, carried: null },
    fl04:  { currentX: 90,  currentY: 350, targetX: 90,  targetY: 350, heading: 0, isMoving: false, carried: null },
    tt01:  { currentX: 360, currentY: 585, targetX: 360, targetY: 585, heading: 0, isMoving: false, carried: null },
    tt02:  { currentX: 635, currentY: 470, targetX: 635, targetY: 470, heading: 0, isMoving: false, carried: null }
};

const EQUIP_ID_TO_KEY = {
    'RS-01': 'rs01', 'RS-02': 'rs02', 'RS-03': 'rs03', 'RS-04': 'rs04',
    'RTG-01': 'rtg01', 'RTG-02': 'rtg02', 'RTG-03': 'rtg03', 'RTG-04': 'rtg04', 'RTG-05': 'rtg05',
    'FL-01': 'fl01', 'FL-02': 'fl02', 'FL-03': 'fl03', 'FL-04': 'fl04',
    'CDP-TT-01': 'tt01', 'CDP-TT-02': 'tt02'
};
const KEY_TO_EQUIP_ID = Object.fromEntries(Object.entries(EQUIP_ID_TO_KEY).map(([k, v]) => [v, k]));

// =========================================================================
// KONVERSI KOORDINAT TUNGGAL: SVG (0..1200, 0..760) -> THREE.JS 3D WORLD
// Ground 3D berukuran 340m (X: -170..+170) x 215m (Z: -107.5..+107.5)
// =========================================================================
function svgTo3D(svgX, svgY) {
    return {
        x: (svgX - 600) * (340 / 1200),
        z: (svgY - 380) * (215 / 760)
    };
}

// =========================================================================
// THREE.JS 3D WEBGL SCENE VARIABLES
// =========================================================================
let twinScene, twinCamera, twinRenderer, twinControls;
let twinAmbientLight, twinDirLight, twinHemiLight;
let isTwinNightMode = false;
let showTwin3DLabels = true;
let twinColorMode = 'brand'; // 'brand' (Merek Pelayaran Nyata) | 'flow' (TOS Unload/Load/Stored/Hold) | 'cargo'
let twinBayPlanFilter = 'all';
let twinYardSlotsGroup = null;
let twinRailYardDropGroup = null;
let twinEmptySlotsGroup = null;
let twinPulseRingsGroup = null;
let twinCfsPalletsGroup = null;
let twinCfsDockBoxesGroup = null;
let twinTransitTrucksGroup = null;
let twinGateTrucksGroup = null;
let twinRailWagonsGroup = null;
let twinTrain1Group = null;
let twinTrain2Group = null;
const twinTrainAnimState = {
    t1: { x: -340, targetX: -340, entryX: -340, exitX: 182, parkX: -88, lastStatus: '', lastCount: -1, lastSig: '', lastTrainCode: '', departedSettled: false, lastContainers: [], wheels: [], wagons: [], carSegments: [] },
    t2: { x: -340, targetX: -340, entryX: -340, exitX: 182, parkX: -88, lastStatus: '', lastCount: -1, lastSig: '', lastTrainCode: '', departedSettled: false, lastContainers: [], wheels: [], wagons: [], carSegments: [] }
};
const CIDP_RAIL_TRANS_STORE_KEY = 'cidp_rail_anim_seen_v1';
function getSeenRailTransitionsMap() {
    try {
        const raw = sessionStorage.getItem(CIDP_RAIL_TRANS_STORE_KEY);
        const parsed = raw ? JSON.parse(raw) : {};
        return (parsed && typeof parsed === 'object') ? parsed : {};
    } catch (_) {
        return {};
    }
}
function hasSeenRailTransition(key) {
    if (!key) return false;
    const m = getSeenRailTransitionsMap();
    return Boolean(m[key]);
}
function markSeenRailTransition(key) {
    if (!key) return;
    try {
        const m = getSeenRailTransitionsMap();
        m[key] = Date.now();
        sessionStorage.setItem(CIDP_RAIL_TRANS_STORE_KEY, JSON.stringify(m));
    } catch (_) {}
}
function applyTrainPortalClipping(animSlot) {
    if (!animSlot || !Array.isArray(animSlot.carSegments)) return;
    for (let i = 0; i < animSlot.carSegments.length; i++) {
        const seg = animSlot.carSegments[i];
        if (seg && seg.obj) {
            const relX = animSlot.x + seg.localX;
            seg.obj.visible = (relX >= -168.5 && relX <= 168.5);
        }
    }
}
const seenRailTransferIds = new Set();
const hiddenLandingContainers = new Set();
const activeRailTransferContainers = new Set();
let twinEnvMeshes = { ground: null, grid: null, pads: [] };
let containerCorrugationTex = null;
let containerDoorTex = null;
const yardPadTexCache = {};
const containerMatCache = {};
const gateBarrierPivots = {};
const gateOcrLaserMeshes = {};
const gateLaneLedMaterials = {};
let lastActiveEquipId = 'RS-02';
let lastKnownDbSignature = <?= json_encode($twin_initial['system']['db_signature'] ?? '') ?>;
let hybridDeltaTimer = null;
let prevLiveSnapshotMap = null;
const recentChangedKeys = new Map(); // key -> timestamp ms

// Cached procedural corrugated steel texture for realistic ISO containers
function getContainerCorrugationTexture() {
    if (containerCorrugationTex || typeof document === 'undefined') return containerCorrugationTex;
    const canvas = document.createElement('canvas');
    canvas.width = 512;
    canvas.height = 256;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#e2e8f0';
    ctx.fillRect(0, 0, 512, 256);

    // Subtle steel plate weathering gradient
    const grad = ctx.createLinearGradient(0, 0, 0, 256);
    grad.addColorStop(0, 'rgba(255,255,255,0.18)');
    grad.addColorStop(0.5, 'rgba(255,255,255,0.0)');
    grad.addColorStop(1, 'rgba(15,23,42,0.16)');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, 512, 256);

    // Vertical ISO corrugation ribs with shadow & highlight bevel
    for (let x = 10; x < 502; x += 12) {
        ctx.fillStyle = 'rgba(15, 23, 42, 0.22)';
        ctx.fillRect(x, 12, 4, 232);
        ctx.fillStyle = 'rgba(255, 255, 255, 0.28)';
        ctx.fillRect(x + 4, 12, 3, 232);
    }

    // Heavy top/bottom side rails & corner posts
    ctx.fillStyle = 'rgba(15, 23, 42, 0.34)';
    ctx.fillRect(0, 0, 512, 12);
    ctx.fillRect(0, 244, 512, 12);
    ctx.fillRect(0, 0, 12, 256);
    ctx.fillRect(500, 0, 12, 256);

    // ISO corner casting pockets & white logistics data stencil patch
    ctx.fillStyle = 'rgba(255, 255, 255, 0.72)';
    ctx.fillRect(392, 32, 78, 22);
    ctx.fillStyle = 'rgba(250, 204, 21, 0.85)';
    ctx.fillRect(476, 32, 14, 28);

    containerCorrugationTex = new THREE.CanvasTexture(canvas);
    containerCorrugationTex.wrapS = THREE.RepeatWrapping;
    containerCorrugationTex.wrapT = THREE.ClampToEdgeWrapping;
    return containerCorrugationTex;
}

// Cached procedural ISO container double-door texture with steel locking bars
function getContainerDoorTexture() {
    if (containerDoorTex || typeof document === 'undefined') return containerDoorTex;
    const canvas = document.createElement('canvas');
    canvas.width = 256;
    canvas.height = 256;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#cbd5e1';
    ctx.fillRect(0, 0, 256, 256);

    // Black EPDM door gasket split
    ctx.strokeStyle = 'rgba(15, 23, 42, 0.65)';
    ctx.lineWidth = 6;
    ctx.strokeRect(10, 10, 236, 236);
    ctx.beginPath();
    ctx.moveTo(128, 10);
    ctx.lineTo(128, 246);
    ctx.stroke();

    // 4 Vertical galvanized steel locking rods + cam handles
    [52, 98, 158, 204].forEach(rx => {
        ctx.fillStyle = 'rgba(226, 232, 240, 0.92)';
        ctx.fillRect(rx - 4, 14, 8, 228);
        ctx.fillStyle = 'rgba(15, 23, 42, 0.45)';
        ctx.fillRect(rx + 4, 14, 3, 228);
        ctx.fillStyle = '#facc15';
        ctx.fillRect(rx - 9, 136, 18, 8);
    });

    // CSC Safety Approval Plate
    ctx.fillStyle = 'rgba(15, 23, 42, 0.75)';
    ctx.fillRect(28, 172, 62, 38);
    ctx.fillStyle = '#f8fafc';
    ctx.fillRect(156, 52, 68, 24);

    containerDoorTex = new THREE.CanvasTexture(canvas);
    return containerDoorTex;
}

// Procedural Concrete Yard Pad Texture with Painted Slot Grid & Block Stencil
function getYardPadConcreteTexture(blockId, blockLabel, hexColor) {
    const key = `${blockId}_${hexColor}`;
    if (yardPadTexCache[key]) return yardPadTexCache[key];
    const c = document.createElement('canvas');
    c.width = 512;
    c.height = 512;
    const ctx = c.getContext('2d');

    // Industrial brushed concrete base
    ctx.fillStyle = '#64748b';
    ctx.fillRect(0, 0, 512, 512);

    // Concrete slab expansion joints
    ctx.strokeStyle = 'rgba(15, 23, 42, 0.24)';
    ctx.lineWidth = 2;
    for (let i = 64; i < 512; i += 64) {
        ctx.beginPath(); ctx.moveTo(i, 0); ctx.lineTo(i, 512); ctx.stroke();
        ctx.beginPath(); ctx.moveTo(0, i); ctx.lineTo(512, i); ctx.stroke();
    }

    // Yellow safety perimeter line
    ctx.strokeStyle = 'rgba(250, 204, 21, 0.78)';
    ctx.lineWidth = 8;
    ctx.strokeRect(14, 14, 484, 484);

    // Painted 3 Bays x 4 Rows container ground slot boxes
    ctx.strokeStyle = 'rgba(248, 250, 252, 0.55)';
    ctx.lineWidth = 3;
    for (let col = 0; col < 3; col++) {
        for (let row = 0; row < 4; row++) {
            const sx = 34 + col * 154;
            const sy = 56 + row * 98;
            ctx.strokeRect(sx, sy, 136, 74);
            // Corner L-markers in safety yellow
            ctx.fillStyle = '#facc15';
            ctx.fillRect(sx - 2, sy - 2, 14, 5);
            ctx.fillRect(sx - 2, sy - 2, 5, 14);
            ctx.fillRect(sx + 124, sy + 71, 14, 5);
            ctx.fillRect(sx + 133, sy + 62, 5, 14);

            ctx.fillStyle = 'rgba(226, 232, 240, 0.55)';
            ctx.font = 'bold 15px monospace';
            ctx.textAlign = 'center';
            ctx.fillText(`B0${col + 1}-R0${row + 1}`, sx + 68, sy + 43);
        }
    }

    // Stenciled Block Header Banner on Apron Edge
    ctx.fillStyle = 'rgba(15, 23, 42, 0.78)';
    ctx.fillRect(22, 452, 468, 42);
    ctx.fillStyle = '#f8fafc';
    ctx.font = 'bold 24px monospace';
    ctx.textAlign = 'center';
    ctx.fillText(`${blockLabel} • KLIK DESAIN SLOT`, 256, 480);

    const tex = new THREE.CanvasTexture(c);
    yardPadTexCache[key] = tex;
    return tex;
}

// 3D Dynamic Equipment Objects (15 MHE + 1 Truck)
const twin3DUnits = {
    truck: null,
    rs01: null, rs02: null, rs03: null, rs04: null,
    rtg01: null, rtg02: null, rtg03: null, rtg04: null, rtg05: null,
    fl01: null, fl02: null, fl03: null, fl04: null,
    tt01: null, tt02: null,
    railQueueLoad: null, railQueueUnload: null
};
let twinRailManualHoldUntil = 0;

// 3D HTML Floating Labels Map
const twin3DLabels = {};

// Raycaster for 3D Object & Zone Blueprint Inspection
let twinRaycaster, twinMouse;
let twinInteractableMeshes = [];
let twinDynamicSlotMeshes = [];
let twinZoneHitMeshes = [];
let twinPointerDownPos = { x: 0, y: 0 };

// =========================================================================
// 1. INISIALISASI ENGINE THREE.JS WEBGL (REALISTIC DAYLIGHT TOS DEFAULT)
// =========================================================================
function initTwinWebGL() {
    const container = document.getElementById('webglTwinContainer');
    const canvas = document.getElementById('twinWebglCanvas');
    if (!container || !canvas || typeof THREE === 'undefined') return;

    const width = container.clientWidth || 800;
    const height = container.clientHeight || 540;

    twinScene = new THREE.Scene();
    twinScene.background = new THREE.Color(0xcbd9e6);
    twinScene.fog = new THREE.FogExp2(0xcbd9e6, 0.00095);

    twinCamera = new THREE.PerspectiveCamera(42, width / height, 1, 1500);
    twinCamera.position.set(0, 195, 278);

    twinRenderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, powerPreference: 'high-performance' });
    twinRenderer.setSize(width, height);
    twinRenderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
    twinRenderer.shadowMap.enabled = true;
    twinRenderer.shadowMap.type = THREE.PCFSoftShadowMap;
    if (THREE.ACESFilmicToneMapping !== undefined) {
        twinRenderer.toneMapping = THREE.ACESFilmicToneMapping;
        twinRenderer.toneMappingExposure = 1.05;
    }

    twinControls = new THREE.OrbitControls(twinCamera, twinRenderer.domElement);
    twinControls.enableDamping = true;
    twinControls.dampingFactor = 0.06;
    twinControls.enableRotate = true;
    twinControls.enableZoom = true;
    twinControls.enablePan = true;
    twinControls.maxPolarAngle = Math.PI / 2 - 0.03;
    twinControls.minDistance = 20;
    twinControls.maxDistance = 520;
    twinControls.target.set(0, 0, -24);

    twinControls.addEventListener('start', function() {
        if (typeof cancelTwinCameraTweens === 'function') cancelTwinCameraTweens();
        const ov = document.getElementById('twin3DLabelsOverlay');
        if (ov) {
            ov.dataset.dragging = '1';
            Array.from(ov.children).forEach(ch => { ch.style.pointerEvents = 'none'; });
        }
    });
    twinControls.addEventListener('end', function() {
        const ov = document.getElementById('twin3DLabelsOverlay');
        if (ov) {
            delete ov.dataset.dragging;
            Array.from(ov.children).forEach(ch => { ch.style.pointerEvents = 'auto'; });
        }
    });

    const labelsOv = document.getElementById('twin3DLabelsOverlay');
    if (labelsOv && !labelsOv._wheelBridgeBound) {
        labelsOv._wheelBridgeBound = true;
        labelsOv.addEventListener('wheel', function(ev) {
            if (!twinRenderer || !twinRenderer.domElement) return;
            ev.preventDefault();
            twinRenderer.domElement.dispatchEvent(new WheelEvent('wheel', {
                deltaX: ev.deltaX,
                deltaY: ev.deltaY,
                deltaZ: ev.deltaZ,
                deltaMode: ev.deltaMode,
                clientX: ev.clientX,
                clientY: ev.clientY,
                ctrlKey: ev.ctrlKey,
                shiftKey: ev.shiftKey,
                altKey: ev.altKey,
                metaKey: ev.metaKey,
                bubbles: false,
                cancelable: true
            }));
        }, { passive: false });
    }

    // Realistic Daylight Lighting (Warm Sun Key + Sky Hemisphere + Subtle Rim Fill)
    twinHemiLight = new THREE.HemisphereLight(0xf8fafc, 0x64748b, 0.94);
    twinHemiLight.position.set(0, 140, 0);
    twinScene.add(twinHemiLight);

    twinDirLight = new THREE.DirectionalLight(0xfffbeb, 1.32);
    twinDirLight.position.set(115, 190, 92);
    twinDirLight.castShadow = true;
    twinDirLight.shadow.mapSize.width = 2048;
    twinDirLight.shadow.mapSize.height = 2048;
    twinDirLight.shadow.camera.near = 10;
    twinDirLight.shadow.camera.far = 520;
    const d = 215;
    twinDirLight.shadow.camera.left = -d;
    twinDirLight.shadow.camera.right = d;
    twinDirLight.shadow.camera.top = d;
    twinDirLight.shadow.camera.bottom = -d;
    twinDirLight.shadow.bias = -0.0004;
    twinScene.add(twinDirLight);

    const rimLight = new THREE.DirectionalLight(0xbae6fd, 0.35);
    rimLight.position.set(-130, 95, -110);
    twinScene.add(rimLight);

    // Build Complete 35 Ha Terminal in 3D
    buildTwin3DTerminalEnvironment();
    buildTwin3DDynamicEquipment();
    createTwin3DFloatingLabels();

    if (typeof TwinMotionEngine !== 'undefined') {
        window.twinMotionController = new TwinMotionEngine.TwinMotionController({
            gateLanes: TWIN_GATE_LANES,
            createTruckMeshFn: createCompactRealisticTruck3D,
            createContainerMeshFn: createTwin3DContainerBox,
            getFlowColorFn: getFlowColorHex,
            setContainerColorFn: setTwin3DContainerColor,
            onPulseRing: spawn3DPulseRing,
            onUpdateLabel: updateLabelStatus
        });
        window.twinMotionController.registerSprites(sprites, twin3DUnits, twinGateTrucksGroup);
    }

    // Setup Raycaster for clicking 3D objects & zones (distinguishes orbit drag vs click)
    twinRaycaster = new THREE.Raycaster();
    twinMouse = new THREE.Vector2();
    canvas.addEventListener('pointerdown', function(ev) {
        twinPointerDownPos = { x: ev.clientX, y: ev.clientY };
    });
    canvas.addEventListener('click', onTwinCanvasClick);
    canvas.addEventListener('mousemove', onTwinCanvasHover);
    window.addEventListener('resize', onTwinWindowResize);
    if (typeof ResizeObserver !== 'undefined' && !container._twinResizeObserver) {
        container._twinResizeObserver = new ResizeObserver(() => onTwinWindowResize());
        container._twinResizeObserver.observe(container);
    }
}

function onTwinWindowResize() {
    const container = document.getElementById('webglTwinContainer');
    if (!container || !twinRenderer || !twinCamera) return;
    const width = container.clientWidth;
    const height = container.clientHeight;
    if (width === 0 || height === 0) return;
    twinCamera.aspect = width / height;
    twinCamera.updateProjectionMatrix();
    twinRenderer.setSize(width, height);
}

// =========================================================================
// 2. PEMBANGUNAN ARSITEKTUR TERMINAL 35 HA DI THREE.JS
//    Gate Complex 10 Lajur (6 Gate-In + 4 Gate-Out) & Koridor Jarak ke Yard
// =========================================================================
function createGateTextTexture(title, subtitle, accentColor, bgColor = '#0f172a') {
    const c = document.createElement('canvas');
    c.width = 1024;
    c.height = 128;
    const ctx = c.getContext('2d');
    ctx.fillStyle = bgColor;
    ctx.fillRect(0, 0, 1024, 128);
    ctx.fillStyle = accentColor;
    ctx.fillRect(0, 0, 18, 128);
    ctx.fillStyle = '#f8fafc';
    ctx.font = 'bold 42px monospace';
    ctx.textBaseline = 'middle';
    ctx.fillText(title, 42, subtitle ? 44 : 64);
    if (subtitle) {
        ctx.fillStyle = accentColor;
        ctx.font = 'bold 26px sans-serif';
        ctx.fillText(subtitle, 42, 92);
    }
    return new THREE.CanvasTexture(c);
}

function createGateLanePavementTexture(code, isInbound, hasWeighbridge) {
    const c = document.createElement('canvas');
    c.width = 128;
    c.height = 256;
    const ctx = c.getContext('2d');
    ctx.fillStyle = '#1e293b';
    ctx.fillRect(0, 0, 128, 256);

    const accent = isInbound ? '#38bdf8' : '#f97316';
    ctx.fillStyle = accent;
    ctx.font = 'bold 30px monospace';
    ctx.textAlign = 'center';
    ctx.fillText(code, 64, 52);

    if (hasWeighbridge) {
        ctx.fillStyle = '#fbbf24';
        ctx.font = 'bold 17px monospace';
        ctx.fillText('VGM 80T', 64, 82);
    }

    // Directional chevron arrow on asphalt (Down/+Z for IN, Up/-Z for OUT)
    ctx.strokeStyle = isInbound ? '#22c55e' : '#ef4444';
    ctx.lineWidth = 10;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.beginPath();
    if (isInbound) {
        ctx.moveTo(64, 115); ctx.lineTo(64, 215);
        ctx.moveTo(32, 178); ctx.lineTo(64, 215); ctx.lineTo(96, 178);
    } else {
        ctx.moveTo(64, 215); ctx.lineTo(64, 115);
        ctx.moveTo(32, 152); ctx.lineTo(64, 115); ctx.lineTo(96, 152);
    }
    ctx.stroke();
    return new THREE.CanvasTexture(c);
}

function buildTwin3DTerminalEnvironment() {
    // A. Lantai Dasar Beton Kawasan Diperluas ke Utara (380m x 305m; Z: -175.5..+129.5)
    // Memberi ruang lapang Gate Plaza 10 Lajur + Buffer Corridor ±87m menuju Container Yard
    const groundGeo = new THREE.PlaneGeometry(380, 305);
    const groundMat = new THREE.MeshStandardMaterial({ color: 0xb8c4d0, roughness: 0.92, metalness: 0.04 });
    const ground = new THREE.Mesh(groundGeo, groundMat);
    ground.rotation.x = -Math.PI / 2;
    ground.position.set(0, 0, -23);
    ground.receiveShadow = true;
    twinScene.add(ground);
    twinEnvMeshes.ground = ground;

    // Concrete Expansion Grid
    const grid = new THREE.GridHelper(360, 72, 0x94a3b8, 0xa3b2c2);
    grid.position.set(0, 0.04, -23);
    if (grid.material) {
        grid.material.transparent = true;
        grid.material.opacity = 0.32;
    }
    twinScene.add(grid);
    twinEnvMeshes.grid = grid;

    // Perimeter Fence & Green Belt Landscaping (diperluas ke Utara Z = -158)
    const fenceMat = new THREE.LineBasicMaterial({ color: 0x0284c7, transparent: true, opacity: 0.55 });
    const fencePts = [
        new THREE.Vector3(-164, 0.3, -158),
        new THREE.Vector3(164, 0.3, -158),
        new THREE.Vector3(164, 0.3, 96),
        new THREE.Vector3(-164, 0.3, 96),
        new THREE.Vector3(-164, 0.3, -158)
    ];
    const fenceLine = new THREE.Line(new THREE.BufferGeometry().setFromPoints(fencePts), fenceMat);
    twinScene.add(fenceLine);

    // High-Mast Terminal Floodlight Towers (termasuk sepanjang koridor utara & apron gate)
    const poleMat = new THREE.MeshStandardMaterial({ color: 0x1e293b, metalness: 0.6, roughness: 0.4 });
    const headMat = new THREE.MeshBasicMaterial({ color: 0xfef08a });
    [[-156, -150], [156, -150], [-156, -88], [156, -88], [-152, 90], [152, 90], [0, -86], [0, 48]].forEach(([lx, lz]) => {
        const pole = new THREE.Mesh(new THREE.CylinderGeometry(0.32, 0.55, 22, 8), poleMat);
        pole.position.set(lx, 11, lz);
        pole.castShadow = true;
        const head = new THREE.Mesh(new THREE.BoxGeometry(2.6, 0.8, 1.4), poleMat);
        head.position.set(lx, 22, lz);
        const lamp = new THREE.Mesh(new THREE.BoxGeometry(2.2, 0.25, 1.1), headMat);
        lamp.position.set(lx, 21.55, lz);
        twinScene.add(pole, head, lamp);
    });

    // Stylized Landscaping Trees Along Northern Perimeter (membuka gap untuk akses jalan tol Gate)
    const trunkMat = new THREE.MeshStandardMaterial({ color: 0x78350f, roughness: 0.9 });
    const leafMat = new THREE.MeshStandardMaterial({ color: 0x15803d, roughness: 0.8 });
    [-145, -125, -105, -85, -45, -18, 134, 150].forEach(tx => {
        const trunk = new THREE.Mesh(new THREE.CylinderGeometry(0.3, 0.45, 2.2, 6), trunkMat);
        trunk.position.set(tx, 1.1, -161);
        const crown = new THREE.Mesh(new THREE.ConeGeometry(1.9, 4.8, 7), leafMat);
        crown.position.set(tx, 4.2, -161);
        crown.castShadow = true;
        twinScene.add(trunk, crown);
    });

    // B. Jalan Sirkulasi Internal Aspal (Haul Roads + Koridor Buffer Gate <-> Yard)
    const roadMat = new THREE.MeshStandardMaterial({ color: 0x334155, roughness: 0.85 });
    const laneStripeMat = new THREE.MeshBasicMaterial({ color: 0xf8fafc, transparent: true, opacity: 0.62 });
    function addRoadStrip(svgX1, svgY1, svgX2, svgY2, widthM, showStripe = true) {
        const p1 = svgTo3D(svgX1, svgY1);
        const p2 = svgTo3D(svgX2, svgY2);
        const dx = p2.x - p1.x;
        const dz = p2.z - p1.z;
        const len = Math.hypot(dx, dz);
        const angle = -Math.atan2(dz, dx);
        const mesh = new THREE.Mesh(new THREE.BoxGeometry(len + widthM, 0.14, widthM), roadMat);
        mesh.position.set((p1.x + p2.x) / 2, 0.07, (p1.z + p2.z) / 2);
        mesh.rotation.y = angle;
        mesh.receiveShadow = true;
        twinScene.add(mesh);

        if (showStripe) {
            const stripe = new THREE.Mesh(new THREE.BoxGeometry(len * 0.94, 0.16, 0.25), laneStripeMat);
            stripe.position.set((p1.x + p2.x) / 2, 0.08, (p1.z + p2.z) / 2);
            stripe.rotation.y = angle;
            twinScene.add(stripe);
        }
    }
    // Loop Roads & Cross Roads Yard (selaras Road Graph)
    addRoadStrip(176, 120, 1110, 120, 10.5);
    addRoadStrip(176, 660, 1110, 660, 9);
    addRoadStrip(176, 120, 176, 660, 6.8, false);
    addRoadStrip(380, 120, 380, 597.5, 7.2, false);
    addRoadStrip(1110, 120, 1110, 660, 9);
    addRoadStrip(600, 120, 600, 660, 8.5);
    addRoadStrip(176, 380, 1110, 380, 7.5);
    addRoadStrip(325, 597.5, 635, 597.5, 7.5, false);

    // Jalan Tol Pendekatan Eksternal (Utara, di luar Plaza Gate: Z = -168m) & Penghubung Plaza Gate
    addRoadStrip(280, -214, 1140, -214, 13.0);
    addRoadStrip(735, -214, 735, -108, 22.0, false);
    addRoadStrip(938, -214, 938, -108, 16.0, false);
    // Aspal Apron Kolektor Langsung di Selatan Exit Barrier Gate menuju Koridor CY
    addRoadStrip(650, 26, 995, 26, 18.0, false);
    // Koridor Kolektor Inbound (menyatukan IN-01..IN-06 melewati buffer apron menuju Loop Road Yard)
    addRoadStrip(735, -18, 735, 120, 15.0);
    // Koridor Kolektor Outbound (dari Loop Road Yard naik menuju OUT-01..OUT-04)
    addRoadStrip(938, -18, 938, 120, 12.0);
    // Jalan Penghubung Kantor HQ Utara <-> Loop Road Yard & Buffer Avenue
    addRoadStrip(355, -20, 970, -20, 10.0);
    addRoadStrip(355, -58, 355, 120, 8.5);

    // Apron Staging Buffer & Pull-Out Re-Weigh Inspection (di antara Gate & Yard Blok REEFER/EMPTY)
    const bufferApron = new THREE.Mesh(
        new THREE.BoxGeometry(46, 0.12, 24),
        new THREE.MeshStandardMaterial({ color: 0x475569, roughness: 0.9 })
    );
    const bufPos = svgTo3D(1070, 35);
    bufferApron.position.set(bufPos.x, 0.06, bufPos.z);
    bufferApron.receiveShadow = true;
    twinScene.add(bufferApron);
    const bufferEdge = new THREE.LineSegments(
        new THREE.EdgesGeometry(new THREE.BoxGeometry(46.2, 0.16, 24.2)),
        new THREE.LineBasicMaterial({ color: 0xf59e0b })
    );
    bufferEdge.position.set(bufPos.x, 0.1, bufPos.z);
    twinScene.add(bufferEdge);

    // C. ZONA 1: GATE PLAZA COMPLEX 10 LAJUR (6 GATE-IN + 4 GATE-OUT) @ Z = -123.9m
    const gatePos = svgTo3D(826, -58);
    const gateGroup = new THREE.Group();
    gateGroup.position.set(gatePos.x, 0, gatePos.z);

    // Plat Aspal Plaza Gate Induk (116m x 62m menghubungkan Tol Luar hingga Buffer Collector)
    const plazaDeck = new THREE.Mesh(
        new THREE.BoxGeometry(118, 0.13, 62),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.88 })
    );
    plazaDeck.position.set(0, 0.065, -2);
    plazaDeck.receiveShadow = true;
    plazaDeck.userData = { zoneType: 'GATE', zoneId: 'GATE', zoneLabel: 'Plaza Gerbang 10 Lajur (6 IN • 4 OUT)' };
    twinZoneHitMeshes.push(plazaDeck);
    gateGroup.add(plazaDeck);

    // Kanopi Baja Utama Plaza Gate (114m x 19m, bentang 10 Lajur)
    const canopyMat = new THREE.MeshStandardMaterial({ color: 0x0284c7, roughness: 0.32, metalness: 0.42 });
    const canopy = new THREE.Mesh(new THREE.BoxGeometry(114, 1.3, 19), canopyMat);
    canopy.position.set(0, 8.8, 0);
    canopy.castShadow = true;
    canopy.userData = { zoneType: 'GATE', zoneId: 'GATE', zoneLabel: 'Plaza Gerbang 10 Lajur (6 IN • 4 OUT)' };
    twinZoneHitMeshes.push(canopy);
    gateGroup.add(canopy);

    // Fascia Strip Oranye PT MTI di Sisi Selatan & Utara Kanopi
    const fasciaMat = new THREE.MeshStandardMaterial({ color: 0xf97316, roughness: 0.4 });
    [-9.55, 9.55].forEach(fz => {
        const fascia = new THREE.Mesh(new THREE.BoxGeometry(114.2, 0.45, 0.25), fasciaMat);
        fascia.position.set(0, 9.2, fz);
        gateGroup.add(fascia);
    });

    // Overhead Signboards pada Fascia Kanopi (Rasio tepat 8:1, sejajar dengan 1024x128 CanvasTexture)
    const inSignMat = new THREE.MeshBasicMaterial({
        map: createGateTextTexture('6 GATE-IN COMPLEX (IN-01..06)', 'ANPR + OCR ISO 6346 + WEIGHBRIDGE 80T', '#38bdf8')
    });
    const inSign = new THREE.Mesh(new THREE.BoxGeometry(36, 4.5, 0.45), inSignMat);
    inSign.position.set(-24, 11.8, 9.5);
    gateGroup.add(inSign);

    const outSignMat = new THREE.MeshBasicMaterial({
        map: createGateTextTexture('4 GATE-OUT (OUT-01..04)', 'SPPB CEISA + BILLING + E-SEAL', '#f97316')
    });
    const outSign = new THREE.Mesh(new THREE.BoxGeometry(28, 3.5, 0.45), outSignMat);
    outSign.position.set(33, 11.3, 9.5);
    gateGroup.add(outSign);

    // Gardu Supervisor / Median Pemisah antara IN-06 dan OUT-01 (localX = +9.5)
    const medianMat = new THREE.MeshStandardMaterial({ color: 0xe2e8f0, roughness: 0.5 });
    const supIsland = new THREE.Mesh(new THREE.BoxGeometry(7.2, 0.45, 22), medianMat);
    supIsland.position.set(9.5, 0.22, 0);
    const supCabin = new THREE.Mesh(new THREE.BoxGeometry(4.8, 3.8, 9.0), new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.25, metalness: 0.5 }));
    supCabin.position.set(9.5, 2.1, 0);
    supCabin.castShadow = true;
    const supRoof = new THREE.Mesh(new THREE.BoxGeometry(5.4, 0.45, 9.6), fasciaMat);
    supRoof.position.set(9.5, 4.1, 0);
    gateGroup.add(supIsland, supCabin, supRoof);

    // Tiang Kolom Baja Utama Penopang Kanopi
    const pillarMat = new THREE.MeshStandardMaterial({ color: 0x94a3b8, metalness: 0.55, roughness: 0.35 });
    [-53.5, -28.5, -4.8, 9.5, 33.2, 53.5].forEach(px => {
        [-7.5, 7.5].forEach(pz => {
            const pillar = new THREE.Mesh(new THREE.CylinderGeometry(0.42, 0.48, 8.8, 12), pillarMat);
            pillar.position.set(px, 4.4, pz);
            pillar.castShadow = true;
            gateGroup.add(pillar);
        });
    });

    // Bangun seluruh 10 Lajur (6 Gate-In + 4 Gate-Out) secara seragam dari TWIN_GATE_LANES
    const boothBodyMat = new THREE.MeshStandardMaterial({ color: 0xcbd5e1, roughness: 0.5 });
    const curbMat = new THREE.MeshStandardMaterial({ color: 0xfbbf24, roughness: 0.4 });
    const wbDeckMat = new THREE.MeshStandardMaterial({ color: 0x475569, metalness: 0.65, roughness: 0.35 });

    TWIN_GATE_LANES.forEach(lane => {
        const laneWorld = svgTo3D(lane.svg_x, lane.svg_y);
        const lx = laneWorld.x - gatePos.x;
        const isInbound = (lane.direction === 'IN');

        // 1. Marka Aspal Kode Lajur & Panah Arah di permukaan lajur
        const paveMesh = new THREE.Mesh(
            new THREE.PlaneGeometry(5.8, 13.0),
            new THREE.MeshBasicMaterial({ map: createGateLanePavementTexture(lane.code, isInbound, Boolean(lane.has_weighbridge)) })
        );
        paveMesh.rotation.x = -Math.PI / 2;
        paveMesh.position.set(lx, 0.15, isInbound ? -14.0 : 14.0);
        paveMesh.userData = { zoneType: 'GATE', zoneId: lane.code, zoneLabel: `Lajur Gerbang ${lane.code}` };
        twinZoneHitMeshes.push(paveMesh);
        gateGroup.add(paveMesh);

        // 2. Pulau Gardu Tol / Kiosk RFID di sisi kiri lajur
        const island = new THREE.Mesh(new THREE.BoxGeometry(1.4, 0.35, 14.0), boothBodyMat);
        island.position.set(lx - 4.35, 0.18, 0);
        const kiosk = new THREE.Mesh(new THREE.BoxGeometry(1.1, 2.8, 2.4), new THREE.MeshStandardMaterial({ color: isInbound ? 0x0369a1 : 0x9a3412, roughness: 0.4 }));
        kiosk.position.set(lx - 4.35, 1.55, 0);
        gateGroup.add(island, kiosk);

        // 3. Portal OCR / ANPR Mini Gantry + Lampu Status LED di Kanopi Depan
        const portalArch = new THREE.Mesh(
            new THREE.BoxGeometry(7.2, 0.38, 0.5),
            new THREE.MeshStandardMaterial({ color: isInbound ? 0x0284c7 : 0xf97316, roughness: 0.3 })
        );
        portalArch.position.set(lx, 6.9, isInbound ? -3.2 : 3.2);
        gateGroup.add(portalArch);

        const ledMat = new THREE.MeshBasicMaterial({ color: isInbound ? 0xef4444 : 0xef4444 });
        const ledMesh = new THREE.Mesh(new THREE.BoxGeometry(2.6, 0.55, 0.35), ledMat);
        ledMesh.position.set(lx, 7.75, 9.6);
        gateGroup.add(ledMesh);
        gateLaneLedMaterials[lane.code] = ledMat;

        // 4. Sinar Laser Pemindai OCR (khusus Gate-In saat truk terdeteksi)
        if (isInbound) {
            const laserMat = new THREE.MeshBasicMaterial({ color: 0x06b6d4, transparent: true, opacity: 0.0, side: THREE.DoubleSide });
            const laserMesh = new THREE.Mesh(new THREE.PlaneGeometry(6.8, 5.2), laserMat);
            laserMesh.position.set(lx, 3.1, -3.2);
            gateGroup.add(laserMesh);
            gateOcrLaserMeshes[lane.code] = laserMesh;
        }

        // 5. Jembatan Timbang VGM 80 Ton (16m x 3.6m) pada lajur yang dilengkapi weighbridge
        if (lane.has_weighbridge) {
            const wbDeck = new THREE.Mesh(new THREE.BoxGeometry(3.6, 0.24, 15.5), wbDeckMat);
            wbDeck.position.set(lx, 0.14, 9.5);
            wbDeck.receiveShadow = true;
            const c1 = new THREE.Mesh(new THREE.BoxGeometry(0.28, 0.42, 15.5), curbMat);
            c1.position.set(lx - 1.9, 0.28, 9.5);
            const c2 = c1.clone();
            c2.position.set(lx + 1.9, 0.28, 9.5);
            gateGroup.add(wbDeck, c1, c2);
        }

        // 6. Palang Barrier Gate Otomatis Independen per Lajur (Berputar mulus via TWEEN)
        const barrierZ = isInbound ? 19.2 : -11.5;
        const bPivot = new THREE.Group();
        bPivot.position.set(lx - 3.6, 1.45, barrierZ);
        const arm = new THREE.Mesh(
            new THREE.BoxGeometry(6.8, 0.24, 0.24),
            new THREE.MeshStandardMaterial({ color: isInbound ? 0xef4444 : 0x22c55e, emissive: isInbound ? 0x7f1d1d : 0x14532d, emissiveIntensity: 0.35 })
        );
        arm.position.set(3.4, 0, 0);
        bPivot.add(arm);
        const post = new THREE.Mesh(new THREE.CylinderGeometry(0.25, 0.3, 1.5, 10), curbMat);
        post.position.set(lx - 3.6, 0.75, barrierZ);
        gateGroup.add(bPivot, post);
        gateBarrierPivots[lane.code] = bPivot;
    });

    twinScene.add(gateGroup);

    // D. ZONA 2: 7 BLOK CONTAINER YARD PENUMPUKAN (+ EMPTY DEPOT)
    const blockDefs = [
        { id: 'A', svgX: 270, svgY: 250, color: 0x3b82f6, label: 'BLOK A (EKSPOR)' },
        { id: 'B', svgX: 490, svgY: 250, color: 0x0ea5e9, label: 'BLOK B (IMPOR)' },
        { id: 'C', svgX: 270, svgY: 470, color: 0x8b5cf6, label: 'BLOK C (DOMESTIK)' },
        { id: 'D', svgX: 490, svgY: 470, color: 0x6366f1, label: 'BLOK D (BUFFER)' },
        { id: 'REEFER', svgX: 770, svgY: 250, color: 0x06b6d4, label: 'REEFER HUB 380V' },
        { id: 'E', svgX: 770, svgY: 470, color: 0xef4444, label: 'BLOK E (DG & BEHANDLE)' },
        { id: 'EMPTY', svgX: 1005, svgY: 250, color: 0x64748b, label: 'EMPTY CONTAINER DEPOT' }
    ];

    blockDefs.forEach(b => {
        const pos = svgTo3D(b.svgX, b.svgY);
        const padTex = getYardPadConcreteTexture(b.id, b.label, b.color);
        const pad = new THREE.Mesh(
            new THREE.BoxGeometry(50, 0.24, 50),
            new THREE.MeshStandardMaterial({
                color: 0xffffff,
                map: padTex,
                roughness: 0.86,
                metalness: 0.05
            })
        );
        pad.position.set(pos.x, 0.12, pos.z);
        pad.receiveShadow = true;
        pad.userData = { zoneType: 'YARD_BLOCK', zoneId: b.id, zoneLabel: b.label };
        twinScene.add(pad);
        twinEnvMeshes.pads.push(pad);
        twinZoneHitMeshes.push(pad);

        // Garis Outline Warna Blok & Painted Slot Bays
        const edges = new THREE.EdgesGeometry(new THREE.BoxGeometry(50.3, 0.28, 50.3));
        const line = new THREE.LineSegments(edges, new THREE.LineBasicMaterial({ color: b.color }));
        line.position.set(pos.x, 0.17, pos.z);
        twinScene.add(line);

        // Rel Beton + Garis Panduan E-RTG (Blok A, B, C, D) tepat di Z = ±23m agar bogie RTG-02..05 melaju presisi
        if (['A', 'B', 'C', 'D'].includes(b.id)) {
            const runwayMat = new THREE.MeshStandardMaterial({ color: 0x334155, roughness: 0.72, metalness: 0.25 });
            const runwayWarnMat = new THREE.MeshBasicMaterial({ color: 0xfacc15, transparent: true, opacity: 0.78 });
            [-23.0, 23.0].forEach(rz => {
                const trackPad = new THREE.Mesh(new THREE.BoxGeometry(49.0, 0.12, 1.5), runwayMat);
                trackPad.position.set(pos.x, 0.26, pos.z + rz);
                trackPad.receiveShadow = true;
                twinScene.add(trackPad);

                const warnLine = new THREE.Mesh(new THREE.PlaneGeometry(49.0, 0.22), runwayWarnMat);
                warnLine.rotation.x = -Math.PI / 2;
                warnLine.position.set(pos.x, 0.33, pos.z + rz);
                twinScene.add(warnLine);
            });
        }

        // Jika Reefer Hub, tambahkan rak Gantry Listrik 380V & Catwalk Inspeksi
        if (b.id === 'REEFER') {
            const rackMat = new THREE.MeshStandardMaterial({ color: 0x06b6d4, metalness: 0.55, roughness: 0.35 });
            for (let rz = -16; rz <= 16; rz += 16) {
                const rack = new THREE.Mesh(new THREE.BoxGeometry(44, 3.2, 0.65), rackMat);
                rack.position.set(pos.x, 1.6, pos.z + rz - 4.5);
                rack.userData = { zoneType: 'YARD_BLOCK', zoneId: 'REEFER', zoneLabel: b.label };
                twinZoneHitMeshes.push(rack);
                twinScene.add(rack);
            }
        }
    });

    // Grup Dinamis untuk Outline Slot Kosong (Ghost Pads), Boks Kontainer Yard, & Pulse Rings Real-Time
    twinEmptySlotsGroup = new THREE.Group();
    twinScene.add(twinEmptySlotsGroup);

    twinYardSlotsGroup = new THREE.Group();
    twinScene.add(twinYardSlotsGroup);

    twinRailYardDropGroup = new THREE.Group();
    twinScene.add(twinRailYardDropGroup);

    twinPulseRingsGroup = new THREE.Group();
    twinScene.add(twinPulseRingsGroup);

    // E. ZONA 3: GEDUNG KANTOR UTAMA, GUDANG CFS CUTAWAY 3D, & WORKSHOP KALMAR
    // 1. Gedung Kantor Utama & CEISA 4.0 (Utara Barat Plaza Gate: SVG 355, -58)
    const hqPos = svgTo3D(355, -58);
    const hqGroup = new THREE.Group();
    hqGroup.position.set(hqPos.x, 0, hqPos.z);
    const hqBody = new THREE.Mesh(
        new THREE.BoxGeometry(64, 11, 14),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.4, metalness: 0.3 })
    );
    hqBody.position.y = 5.5;
    hqBody.castShadow = true;
    const hqGlass = new THREE.Mesh(
        new THREE.BoxGeometry(62, 7.5, 14.3),
        new THREE.MeshStandardMaterial({ color: 0x38bdf8, roughness: 0.15, metalness: 0.8, transparent: true, opacity: 0.65 })
    );
    hqGlass.position.y = 6.0;
    const hqAccent = new THREE.Mesh(
        new THREE.BoxGeometry(65, 0.8, 15),
        new THREE.MeshStandardMaterial({ color: 0x8b5cf6 })
    );
    hqAccent.position.y = 11.2;
    hqGroup.add(hqBody, hqGlass, hqAccent);
    twinScene.add(hqGroup);

    // 2. GUDANG LCL 4.000 m² — CUTAWAY 3D INTERIOR (Barat: SVG 94, 308)
    // Mencakup: Lantai Staging Terbuka (tanpa rak bertingkat), Timbangan Lantai 3 Ton, & 5 Rampa D1-D5 (Bongkar/Ambil)
    const cfsPos = svgTo3D(94, 308);
    const cfsGroup = new THREE.Group();
    cfsGroup.position.set(cfsPos.x, 0, cfsPos.z);

    // Lantai Epoxy Hijau Tua Gudang LCL (30m x 64m) + Marka Jalur Forklift Kuning
    const cfsFloor = new THREE.Mesh(
        new THREE.BoxGeometry(30, 0.28, 64),
        new THREE.MeshStandardMaterial({ color: 0x06382e, roughness: 0.52, metalness: 0.18 })
    );
    cfsFloor.position.y = 0.14;
    cfsFloor.receiveShadow = true;
    cfsFloor.userData = { zoneType: 'CFS', zoneId: 'CFS', zoneLabel: 'Gudang LCL (Rampa Bongkar/Ambil D1-D5 & Lantai Staging)' };
    twinZoneHitMeshes.push(cfsFloor);
    cfsGroup.add(cfsFloor);

    // Marka Kuning Jalur Keselamatan Forklift di Lantai Gudang CFS
    const cfsStripeMat = new THREE.MeshBasicMaterial({ color: 0xfacc15, transparent: true, opacity: 0.7 });
    [3.8, 10.6].forEach(fx => {
        const fLine = new THREE.Mesh(new THREE.PlaneGeometry(0.28, 58), cfsStripeMat);
        fLine.rotation.x = -Math.PI / 2;
        fLine.position.set(fx, 0.30, 0);
        cfsGroup.add(fLine);
    });

    const cfsFloorEdge = new THREE.LineSegments(
        new THREE.EdgesGeometry(new THREE.BoxGeometry(30.2, 0.32, 64.2)),
        new THREE.LineBasicMaterial({ color: 0x10b981 })
    );
    cfsFloorEdge.position.y = 0.16;
    cfsGroup.add(cfsFloorEdge);

    // Rangka Baja Kolom & Truss Atap Gudang CFS (Cutaway agar interior terlihat jelas)
    const cfsSteelMat = new THREE.MeshStandardMaterial({ color: 0x10b981, metalness: 0.5, roughness: 0.35 });
    for (let cz = -30; cz <= 30; cz += 12) {
        [-14.5, 14.5].forEach(cx => {
            const col = new THREE.Mesh(new THREE.BoxGeometry(0.45, 9.2, 0.45), cfsSteelMat);
            col.position.set(cx, 4.6, cz);
            cfsGroup.add(col);
        });
        const roofBeam = new THREE.Mesh(new THREE.BoxGeometry(30, 0.38, 0.45), cfsSteelMat);
        roofBeam.position.set(0, 9.2, cz);
        cfsGroup.add(roofBeam);
    }

    // Atap Skylight & Dinding Kaca Cutaway (Transparan 16% agar Lantai Staging & Forklift terlihat + bisa diklik)
    const cfsCutawayWall = new THREE.Mesh(
        new THREE.BoxGeometry(29.6, 8.8, 63.6),
        new THREE.MeshStandardMaterial({ color: 0x0f172a, transparent: true, opacity: 0.16, roughness: 0.18, depthWrite: false })
    );
    cfsCutawayWall.position.y = 4.6;
    cfsCutawayWall.userData = { zoneType: 'CFS', zoneId: 'CFS', zoneLabel: 'Gudang LCL (Rampa Bongkar/Ambil D1-D5 & Lantai Staging)' };
    twinZoneHitMeshes.push(cfsCutawayWall);
    cfsGroup.add(cfsCutawayWall);

    const cfsWireShell = new THREE.LineSegments(
        new THREE.EdgesGeometry(new THREE.BoxGeometry(30.0, 9.2, 64.0)),
        new THREE.LineBasicMaterial({ color: 0x34d399 })
    );
    cfsWireShell.position.y = 4.6;
    cfsGroup.add(cfsWireShell);

    // Timbangan Lantai 3.0 Ton (Floor Scale HW-21) di Dalam Gudang LCL (Dekat Ramp D1-D2)
    const scalePad = new THREE.Mesh(
        new THREE.BoxGeometry(4.5, 0.18, 5.2),
        new THREE.MeshStandardMaterial({ color: 0xfbbf24, metalness: 0.5, roughness: 0.3 })
    );
    scalePad.position.set(6.5, 0.32, -21);
    cfsGroup.add(scalePad);

    // 5 Pintu Loading Dock Ramps (D1..D5) di Sisi Timur Gudang LCL (Menghadap Yard untuk Truk Bongkar / Ambil)
    const rampMat = new THREE.MeshStandardMaterial({ color: 0x1e293b, metalness: 0.4, roughness: 0.6 });
    const bumperMat = new THREE.MeshStandardMaterial({ color: 0xfacc15 });
    for (let di = 0; di < 5; di++) {
        const dz = -18 + di * 9.5;
        const dockPad = new THREE.Mesh(new THREE.BoxGeometry(4.2, 0.45, 5.5), rampMat);
        dockPad.position.set(16.2, 0.22, dz);
        const dockPortal = new THREE.Mesh(new THREE.BoxGeometry(0.6, 4.2, 4.2), bumperMat);
        dockPortal.position.set(14.8, 2.2, dz);
        cfsGroup.add(dockPad, dockPortal);
    }

    // Lantai Terbuka Zona Staging Muatan LCL (Tanpa Rak Bertingkat: Zona Bongkar & Zona Siap Ambil)
    const stagingZoneConfigs = [
        { z: -12.5, lenZ: 22.0, fill: 0xf59e0b, border: 0xfbbf24 }, // Utara: Zona Bongkar Masuk
        { z: 13.5,  lenZ: 24.0, fill: 0x10b981, border: 0x34d399 }  // Selatan: Zona Kargo Siap Diambil
    ];
    stagingZoneConfigs.forEach(sz => {
        const pad = new THREE.Mesh(
            new THREE.PlaneGeometry(16.5, sz.lenZ),
            new THREE.MeshBasicMaterial({ color: sz.fill, transparent: true, opacity: 0.14, depthWrite: false })
        );
        pad.rotation.x = -Math.PI / 2;
        pad.position.set(-4.2, 0.31, sz.z);
        cfsGroup.add(pad);

        const line = new THREE.LineSegments(
            new THREE.EdgesGeometry(new THREE.BoxGeometry(16.5, 0.08, sz.lenZ)),
            new THREE.LineBasicMaterial({ color: sz.border })
        );
        line.position.set(-4.2, 0.35, sz.z);
        cfsGroup.add(line);
    });

    // Grup Dinamis untuk Kargo LCL di Lantai Staging & Truk Sandar di Rampa D1-D5
    twinCfsPalletsGroup = new THREE.Group();
    cfsGroup.add(twinCfsPalletsGroup);

    twinCfsDockBoxesGroup = new THREE.Group();
    cfsGroup.add(twinCfsDockBoxesGroup);

    twinScene.add(cfsGroup);

    // 3. Workshop M&R Kalmar (Barat Laut di atas Loop Road: SVG 105, 35)
    const wsPos = svgTo3D(105, 35);
    const wsMesh = new THREE.Mesh(
        new THREE.BoxGeometry(25, 8, 25),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.5 })
    );
    wsMesh.position.set(wsPos.x, 4, wsPos.z);
    wsMesh.castShadow = true;
    const wsRoof = new THREE.Mesh(
        new THREE.BoxGeometry(26, 0.6, 26),
        new THREE.MeshStandardMaterial({ color: 0xf97316 })
    );
    wsRoof.position.set(wsPos.x, 8.2, wsPos.z);
    twinScene.add(wsMesh, wsRoof);

    // F. ZONA 4: INTERMODAL RAIL SIDING PASOSO & RANGKAIAN KERETA API (Selatan: SVG 600, 625)
    const railPos = svgTo3D(600, 625);
    const railGroup = new THREE.Group();
    railGroup.position.set(railPos.x, 0, railPos.z);

    // Ballast Batu Kricak Rel + Bantalan Beton Kereta Api (memanjang penuh x=-169..+169 di atas lahan)
    const ballast = new THREE.Mesh(
        new THREE.BoxGeometry(338, 0.35, 14),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.95 })
    );
    ballast.position.y = 0.175;
    ballast.userData = { zoneType: 'RAIL', zoneId: 'RAIL', zoneLabel: 'Intermodal Rail Siding Pasoso (Gerbong KA)' };
    twinZoneHitMeshes.push(ballast);
    railGroup.add(ballast);

    const sleeperMat = new THREE.MeshStandardMaterial({ color: 0x64748b, roughness: 0.85 });
    for (let sx = -166; sx <= 166; sx += 3.2) {
        [-2.2, 2.2].forEach(sz => {
            const sleeper = new THREE.Mesh(new THREE.BoxGeometry(0.55, 0.12, 2.8), sleeperMat);
            sleeper.position.set(sx, 0.36, sz);
            railGroup.add(sleeper);
        });
    }

    // Batang Rel Baja Ganda (permukaan atas rel = y: 0.55)
    const railSteelMat = new THREE.MeshStandardMaterial({ color: 0x94a3b8, metalness: 0.82, roughness: 0.2 });
    [-3.2, -1.2, 1.2, 3.2].forEach(rz => {
        const railBar = new THREE.Mesh(new THREE.BoxGeometry(336, 0.20, 0.18), railSteelMat);
        railBar.position.set(0, 0.45, rz);
        railGroup.add(railBar);
    });

    // Portal Terowongan Rel Masuk/Keluar di ujung Barat (-166) & Timur (+166) agar kereta muncul/menghilang mulus dari terowongan
    const portalMat = new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.45, roughness: 0.65 });
    const tunnelDarkMat = new THREE.MeshStandardMaterial({ color: 0x090d16, roughness: 0.98 });
    [-166, 166].forEach(px => {
        const isWest = px < 0;
        const hoodCenterX = isWest ? (px + 2.5) : (px - 2.5);
        // Dinding & Atap Terowongan Portal Koridor Priok - CIDP
        [-5.4, 5.4].forEach(pz => {
            const sideWall = new THREE.Mesh(new THREE.BoxGeometry(12, 6.8, 0.9), portalMat);
            sideWall.position.set(hoodCenterX, 3.4, pz);
            railGroup.add(sideWall);
        });
        const roof = new THREE.Mesh(new THREE.BoxGeometry(12.2, 1.1, 11.8), portalMat);
        roof.position.set(hoodCenterX, 7.1, 0);
        railGroup.add(roof);
        const portalMask = new THREE.Mesh(new THREE.PlaneGeometry(10.0, 6.2), tunnelDarkMat);
        portalMask.position.set(isWest ? (px - 3.3) : (px + 3.3), 3.3, 0);
        portalMask.rotation.y = isWest ? (Math.PI / 2) : (-Math.PI / 2);
        railGroup.add(portalMask);
        const headerStripe = new THREE.Mesh(new THREE.BoxGeometry(0.45, 0.55, 11.8), new THREE.MeshStandardMaterial({ color: 0xea580c }));
        headerStripe.position.set(isWest ? (px + 8.6) : (px - 8.6), 7.2, 0);
        railGroup.add(headerStripe);
    });
    twinScene.add(railGroup);

    // Rangkaian Kereta Dinamis 2-Arah tepat di permukaan rel y=0 (Track 1: KA 2518 di z=-2.2 | Track 2: KA 2519 di z=+2.2)
    window.twinRailOriginX = railPos.x;
    twinTrain1Group = new THREE.Group();
    twinTrain1Group.position.set(railPos.x + twinTrainAnimState.t1.x, 0, railPos.z - 2.2);
    twinScene.add(twinTrain1Group);

    twinTrain2Group = new THREE.Group();
    twinTrain2Group.position.set(railPos.x + twinTrainAnimState.t2.x, 0, railPos.z + 2.2);
    twinScene.add(twinTrain2Group);

    twinRailWagonsGroup = new THREE.Group();
    twinRailWagonsGroup.position.set(railPos.x, 0, railPos.z);
    twinScene.add(twinRailWagonsGroup);

    // Grup Dinamis untuk Truk In-Transit (Transfer Gate -> Blok) & Truk Multi-Lane Gate
    twinTransitTrucksGroup = new THREE.Group();
    twinScene.add(twinTransitTrucksGroup);

    twinGateTrucksGroup = new THREE.Group();
    twinScene.add(twinGateTrucksGroup);
}

function getContainerSideDoorMats(colorHex) {
    const corrTex = getContainerCorrugationTexture();
    const doorTex = getContainerDoorTexture();

    const matKey = `side_${colorHex}`;
    if (!containerMatCache[matKey]) {
        containerMatCache[matKey] = new THREE.MeshStandardMaterial({
            color: colorHex,
            map: corrTex || null,
            roughness: 0.40,
            metalness: 0.28
        });
    }
    const doorKey = `door_${colorHex}`;
    if (!containerMatCache[doorKey]) {
        containerMatCache[doorKey] = new THREE.MeshStandardMaterial({
            color: colorHex,
            map: doorTex || null,
            roughness: 0.36,
            metalness: 0.34
        });
    }
    return { sideMat: containerMatCache[matKey], endMat: containerMatCache[doorKey] };
}

function setTwin3DContainerColor(boxGroup, colorHex) {
    if (!boxGroup || !boxGroup.children || !boxGroup.children.length) return;
    const hexNum = (typeof colorHex === 'number') ? colorHex : (parseInt(colorHex, 16) || 0x2563eb);
    if (boxGroup.userData && boxGroup.userData._colorHex === hexNum) return;
    const mainBox = boxGroup.children[0];
    if (!mainBox || !mainBox.isMesh) return;
    const { sideMat, endMat } = getContainerSideDoorMats(hexNum);
    const isLongX = (boxGroup.userData && typeof boxGroup.userData._isLongX === 'boolean')
        ? boxGroup.userData._isLongX
        : true;
    mainBox.material = isLongX
        ? [endMat, sideMat, sideMat, sideMat, sideMat, sideMat]
        : [sideMat, sideMat, sideMat, sideMat, endMat, sideMat];
    if (!boxGroup.userData) boxGroup.userData = {};
    boxGroup.userData._colorHex = hexNum;
}

// Helper Pembuat Boks Kontainer 3D Bertekstur Corrugated Steel + Pintu ISO Locking Rods Realistis
function createTwin3DContainerBox(length, height, width, colorHex, isCleared = false, isReefer = false, isHold = false) {
    const group = new THREE.Group();
    const hexNum = (typeof colorHex === 'number') ? colorHex : (parseInt(colorHex, 16) || 0x2563eb);
    const { sideMat, endMat } = getContainerSideDoorMats(hexNum);
    const isLongX = (length >= width);
    const materials = isLongX
        ? [endMat, sideMat, sideMat, sideMat, sideMat, sideMat]
        : [sideMat, sideMat, sideMat, sideMat, endMat, sideMat];

    const mainBox = new THREE.Mesh(new THREE.BoxGeometry(length, height, width), materials);
    mainBox.castShadow = true;
    mainBox.receiveShadow = true;
    group.add(mainBox);
    group.userData._isLongX = isLongX;
    group.userData._colorHex = hexNum;

    const edgeColor = isHold ? 0xfef08a : (isCleared ? 0x10b981 : 0x0f172a);
    const edgeKey = `edge_${edgeColor}`;
    if (!containerMatCache[edgeKey]) {
        containerMatCache[edgeKey] = new THREE.LineBasicMaterial({ color: edgeColor });
    }
    const edges = new THREE.EdgesGeometry(new THREE.BoxGeometry(length + 0.04, height + 0.04, width + 0.04));
    const wire = new THREE.LineSegments(edges, containerMatCache[edgeKey]);
    group.add(wire);

    if (isReefer) {
        const cooler = new THREE.Mesh(
            new THREE.BoxGeometry(isLongX ? 0.46 : width * 0.85, height * 0.84, isLongX ? width * 0.85 : 0.46),
            new THREE.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.28, metalness: 0.25 })
        );
        if (isLongX) cooler.position.set(-length / 2 - 0.18, 0, 0);
        else cooler.position.set(0, 0, -width / 2 - 0.18);
        group.add(cooler);
    }

    if (isHold) {
        const warnBand = new THREE.Mesh(
            new THREE.BoxGeometry(length * 0.92, 0.22, width * 0.92),
            new THREE.MeshBasicMaterial({ color: 0xfef08a })
        );
        warnBand.position.y = height / 2 + 0.12;
        group.add(warnBand);
    }

    return group;
}

// Helper Pembuat Palet Kargo LCL (GS1 SSCC-18) 3D
function createTwin3DPalletMesh(cargoColorHex = 0xd97706) {
    const group = new THREE.Group();
    const base = new THREE.Mesh(
        new THREE.BoxGeometry(1.6, 0.22, 1.5),
        new THREE.MeshStandardMaterial({ color: 0x92400e, roughness: 0.8 })
    );
    base.position.y = 0.11;
    const carton = new THREE.Mesh(
        new THREE.BoxGeometry(1.45, 1.15, 1.35),
        new THREE.MeshStandardMaterial({ color: cargoColorHex, roughness: 0.45 })
    );
    carton.position.y = 0.8;
    carton.castShadow = true;
    const label = new THREE.Mesh(
        new THREE.BoxGeometry(0.65, 0.38, 1.38),
        new THREE.MeshBasicMaterial({ color: 0xffffff })
    );
    label.position.set(0, 0.85, 0);
    group.add(base, carton, label);
    return { group, carton };
}

// =========================================================================
// 3. PEMBANGUNAN 15 UNIT ALAT BERAT DINAMIS 3D + TRUK KONTAINER
// =========================================================================
function buildTwin3DDynamicEquipment() {
    // A. 3D CONTAINER TRUCK (Tersembunyi saat belum ada truk aktif di Gate/Terminal)
    twin3DUnits.truck = createTwin3DTruck();
    const tPos = svgTo3D(sprites.truck.currentX, sprites.truck.currentY);
    twin3DUnits.truck.group.position.set(tPos.x, 0, tPos.z);
    twin3DUnits.truck.group.visible = false;
    twinScene.add(twin3DUnits.truck.group);

    // B. 4 REACH STACKERS (RS-01..04)
    const rsColors = { rs01: 0xf97316, rs02: 0xea580c, rs03: 0x0284c7, rs04: 0xd97706 };
    ['rs01', 'rs02', 'rs03', 'rs04'].forEach(key => {
        const eqId = KEY_TO_EQUIP_ID[key];
        twin3DUnits[key] = createTwin3DReachStacker(eqId, rsColors[key]);
        const p = svgTo3D(sprites[key].currentX, sprites[key].currentY);
        twin3DUnits[key].group.position.set(p.x, 0, p.z);
        twinScene.add(twin3DUnits[key].group);
    });

    // C. 5 RTG / RMGC GANTRY CRANES (RTG-01..05)
    const rtgColors = { rtg01: 0xeab308, rtg02: 0x0284c7, rtg03: 0x0284c7, rtg04: 0x0ea5e9, rtg05: 0x0ea5e9 };
    ['rtg01', 'rtg02', 'rtg03', 'rtg04', 'rtg05'].forEach(key => {
        const eqId = KEY_TO_EQUIP_ID[key];
        twin3DUnits[key] = createTwin3DRTGCrane(eqId, rtgColors[key]);
        const p = svgTo3D(sprites[key].currentX, sprites[key].currentY);
        twin3DUnits[key].group.position.set(p.x, 0, p.z);
        twinScene.add(twin3DUnits[key].group);
    });

    // D. 4 ELECTRIC FORKLIFTS (FL-01..04) DI GUDANG CFS & BEHANDLE
    const flColors = { fl01: 0x10b981, fl02: 0x10b981, fl03: 0x059669, fl04: 0x34d399 };
    ['fl01', 'fl02', 'fl03', 'fl04'].forEach(key => {
        const eqId = KEY_TO_EQUIP_ID[key];
        twin3DUnits[key] = createTwin3DForklift(eqId, flColors[key]);
        const p = svgTo3D(sprites[key].currentX, sprites[key].currentY);
        twin3DUnits[key].group.position.set(p.x, 0, p.z);
        twinScene.add(twin3DUnits[key].group);
    });

    // E. 2 TERMINAL SHUTTLE TRACTORS (CDP-TT-01..02) + 2 ANTREAN SHUTTLE RAIL
    ['tt01', 'tt02'].forEach(key => {
        const eqId = KEY_TO_EQUIP_ID[key];
        twin3DUnits[key] = createTwin3DShuttleTractor(eqId);
        const p = svgTo3D(sprites[key].currentX, sprites[key].currentY);
        twin3DUnits[key].group.position.set(p.x, 0, p.z);
        twinScene.add(twin3DUnits[key].group);
    });
    twin3DUnits.railQueueLoad = createTwin3DShuttleTractor('TT-03 (ANTRE MUAT)', 0x10b981);
    twin3DUnits.railQueueLoad.group.visible = false;
    twinScene.add(twin3DUnits.railQueueLoad.group);

    twin3DUnits.railQueueUnload = createTwin3DShuttleTractor('TT-04 (ANTRE BONGKAR)', 0xf97316);
    twin3DUnits.railQueueUnload.group.visible = false;
    twinScene.add(twin3DUnits.railQueueUnload.group);
}

// Model 3D Truk Kontainer (Kepala Truk + Sasis Trailer + Boks Kontainer)
function createTwin3DTruck() {
    const group = new THREE.Group();
    group.userData = { type: 'TRUCK', id: 'B 9812 UIX' };

    const chassis = new THREE.Mesh(
        new THREE.BoxGeometry(14.5, 0.5, 2.6),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.6 })
    );
    chassis.position.set(0, 1.1, 0);
    chassis.castShadow = true;
    group.add(chassis);

    const cab = new THREE.Mesh(
        new THREE.BoxGeometry(3.4, 3.0, 2.6),
        new THREE.MeshStandardMaterial({ color: 0x0284c7, roughness: 0.3 })
    );
    cab.position.set(6.2, 2.3, 0);
    cab.castShadow = true;
    group.add(cab);

    const glass = new THREE.Mesh(
        new THREE.BoxGeometry(0.2, 1.2, 2.3),
        new THREE.MeshStandardMaterial({ color: 0x7dd3fc, roughness: 0.1, metalness: 0.8 })
    );
    glass.position.set(7.85, 2.8, 0);
    group.add(glass);

    const wheels = [];
    const wheelGeo = new THREE.CylinderGeometry(0.55, 0.55, 0.45, 16);
    wheelGeo.rotateX(Math.PI / 2);
    const wheelMat = new THREE.MeshStandardMaterial({ color: 0x090d16, roughness: 0.85 });
    [-5.5, -3.5, 2.5, 6.5].forEach(wx => {
        [-1.3, 1.3].forEach(wz => {
            const w = new THREE.Mesh(wheelGeo, wheelMat);
            w.position.set(wx, 0.55, wz);
            group.add(w);
            wheels.push(w);
        });
    });

    const cargoContainer = createTwin3DContainerBox(12.2, 2.6, 2.5, 0x2563eb, false, false);
    cargoContainer.position.set(-1.0, 2.65, 0);
    group.add(cargoContainer);

    twinInteractableMeshes.push(cab, chassis);
    cab.userData = { parentUnit: 'TRUCK' };
    chassis.userData = { parentUnit: 'TRUCK' };

    return { group, wheels, cargoContainer };
}

// Model 3D Kalmar DRG450 Reach Stacker (Dengan Boom Teleskopik & Spreader Aktif)
function createTwin3DReachStacker(unitId, bodyColorHex) {
    const group = new THREE.Group();
    group.userData = { type: 'REACH_STACKER', id: unitId };

    const body = new THREE.Mesh(
        new THREE.BoxGeometry(7.2, 2.1, 3.6),
        new THREE.MeshStandardMaterial({ color: bodyColorHex, roughness: 0.35, metalness: 0.25 })
    );
    body.position.set(0, 1.8, 0);
    body.castShadow = true;
    group.add(body);

    const counterweight = new THREE.Mesh(
        new THREE.BoxGeometry(2.2, 2.4, 3.5),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.7 })
    );
    counterweight.position.set(-2.8, 2.0, 0);
    group.add(counterweight);

    const cab = new THREE.Mesh(
        new THREE.BoxGeometry(2.6, 2.2, 2.2),
        new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.2, metalness: 0.6 })
    );
    cab.position.set(0.6, 3.6, 0);
    group.add(cab);

    const beacon = new THREE.Mesh(
        new THREE.CylinderGeometry(0.25, 0.25, 0.4, 12),
        new THREE.MeshBasicMaterial({ color: 0xfbbf24 })
    );
    beacon.position.set(0.6, 4.9, 0);
    group.add(beacon);

    const wheels = [];
    const tireGeo = new THREE.CylinderGeometry(0.95, 0.95, 0.75, 20);
    tireGeo.rotateX(Math.PI / 2);
    const tireMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.85 });
    [-2.2, 2.4].forEach(wx => {
        [-1.8, 1.8].forEach(wz => {
            const tire = new THREE.Mesh(tireGeo, tireMat);
            tire.position.set(wx, 0.95, wz);
            tire.castShadow = true;
            group.add(tire);
            wheels.push(tire);
        });
    });

    const boomPivot = new THREE.Group();
    boomPivot.position.set(-2.0, 3.2, 0);
    boomPivot.rotation.z = 0.32;

    const outerBoom = new THREE.Mesh(
        new THREE.BoxGeometry(9.5, 0.85, 1.1),
        new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.5, roughness: 0.4 })
    );
    outerBoom.position.set(4.2, 0, 0);
    outerBoom.castShadow = true;
    boomPivot.add(outerBoom);

    const spreaderPivot = new THREE.Group();
    spreaderPivot.position.set(8.6, -0.4, 0);
    spreaderPivot.rotation.z = -0.32;

    const spreaderBeam = new THREE.Mesh(
        new THREE.BoxGeometry(2.6, 0.45, 12.0),
        new THREE.MeshStandardMaterial({ color: 0xfacc15, roughness: 0.4 })
    );
    spreaderPivot.add(spreaderBeam);

    const carriedBox = createTwin3DContainerBox(2.5, 2.6, 12.2, 0x2563eb, true, false);
    carriedBox.position.set(0, -1.55, 0);
    carriedBox.visible = false;
    spreaderPivot.add(carriedBox);

    boomPivot.add(spreaderPivot);
    group.add(boomPivot);

    body.userData = { parentUnit: unitId };
    twinInteractableMeshes.push(body);

    return { group, wheels, boomPivot, spreaderPivot, carriedBox, beacon };
}

// Model 3D Kalmar E-RTG / RMGC Gantry Crane (RTG-01..05) dengan Bogie, Trolley, Kabel Hoist, & Spreader
function createTwin3DRTGCrane(unitId, frameColorHex = 0xeab308) {
    const group = new THREE.Group();
    group.userData = { type: 'RTG_CRANE', id: unitId };
    const isRailGantry = (unitId === 'RTG-01');
    // RTG-01 merangkul rel KA + apron (±9.8m); E-RTG Blok A..D merangkul seluruh 4 Row (±14.25m) + lajur truk apron (±18.6m) di rel ±23.0m
    const legSpanZ  = isRailGantry ? 9.8  : 23.0;
    const beamLenZ  = isRailGantry ? 21.6 : 48.0;
    const legH      = isRailGantry ? 13.5 : 15.6;
    const legCenterY = isRailGantry ? 7.6 : 8.4;
    const beamY     = isRailGantry ? 14.4 : 16.4;
    const trolleyY  = isRailGantry ? 14.0 : 16.0;
    const initHoist = isRailGantry ? -3.2 : -2.4;

    const mainMat = new THREE.MeshStandardMaterial({ color: frameColorHex, roughness: 0.38, metalness: 0.3 });
    const darkMat = new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.7 });
    const trimMat = new THREE.MeshStandardMaterial({ color: 0xf59e0b, roughness: 0.4 });
    const bogieTireGeo = new THREE.CylinderGeometry(0.65, 0.65, 0.5, 14);
    bogieTireGeo.rotateX(Math.PI / 2);

    [-7, 7].forEach(px => {
        if (isRailGantry) {
            const sillBeam = new THREE.Mesh(new THREE.BoxGeometry(1.1, 0.7, beamLenZ - 0.5), darkMat);
            sillBeam.position.set(px, 0.9, 0);
            group.add(sillBeam);
        }

        [-legSpanZ, legSpanZ].forEach(pz => {
            if (!isRailGantry) {
                // Bogie individual per kaki sudut agar area bawah gawang terbuka untuk arus truk & stack kontainer
                const cornerSill = new THREE.Mesh(new THREE.BoxGeometry(1.15, 0.75, 4.6), trimMat);
                cornerSill.position.set(px, 1.05, pz);
                group.add(cornerSill);

                [-1.35, 1.35].forEach(rz => {
                    const bTire = new THREE.Mesh(bogieTireGeo, darkMat);
                    bTire.position.set(px, 0.65, pz + rz);
                    group.add(bTire);
                });
            } else {
                const tire = new THREE.Mesh(bogieTireGeo, darkMat);
                tire.position.set(px, 0.65, pz);
                group.add(tire);
            }

            const leg = new THREE.Mesh(new THREE.BoxGeometry(0.85, legH, 0.85), mainMat);
            leg.position.set(px, legCenterY, pz);
            leg.castShadow = true;
            group.add(leg);
        });
    });

    [-7, 7].forEach(px => {
        const beam = new THREE.Mesh(new THREE.BoxGeometry(1.1, 1.3, beamLenZ), mainMat);
        beam.position.set(px, beamY, 0);
        beam.castShadow = true;
        group.add(beam);
    });

    if (isRailGantry) {
        const topBridge = new THREE.Mesh(new THREE.BoxGeometry(15.5, 1.0, 3.8), mainMat);
        topBridge.position.set(0, 15.2, 0);
        group.add(topBridge);

        const cab = new THREE.Mesh(
            new THREE.BoxGeometry(2.2, 1.8, 2.2),
            new THREE.MeshStandardMaterial({ color: 0x0ea5e9, transparent: true, opacity: 0.75, roughness: 0.2 })
        );
        cab.position.set(-4.5, 12.8, 2.2);
        group.add(cab);
    } else {
        // Cross end-ties kaku pada ujung depan-belakang portal Yard E-RTG
        [-legSpanZ, legSpanZ].forEach(ez => {
            const endTie = new THREE.Mesh(new THREE.BoxGeometry(15.4, 1.05, 1.05), mainMat);
            endTie.position.set(0, beamY + 0.1, ez);
            group.add(endTie);
        });
    }

    const trolley = isRailGantry
        ? new THREE.Mesh(new THREE.BoxGeometry(3.8, 0.8, 3.8), darkMat)
        : new THREE.Mesh(new THREE.BoxGeometry(15.0, 0.75, 3.6), trimMat);
    trolley.position.set(0, trolleyY, 0);
    group.add(trolley);

    if (!isRailGantry) {
        const winchHouse = new THREE.Mesh(new THREE.BoxGeometry(4.2, 0.9, 3.8), darkMat);
        winchHouse.position.set(0, 0.65, 0);
        trolley.add(winchHouse);

        const cab = new THREE.Mesh(
            new THREE.BoxGeometry(2.1, 1.75, 2.1),
            new THREE.MeshStandardMaterial({ color: 0x0ea5e9, transparent: true, opacity: 0.8, roughness: 0.2 })
        );
        cab.position.set(-4.5, -1.45, 2.1);
        trolley.add(cab);
    }

    // Hoist Cables (4 Steel Wire Ropes) + Yellow Spreader Rig
    const cableMat = new THREE.MeshBasicMaterial({ color: 0x475569 });
    const hoistCables = [];
    [[-1.6, -1.0], [1.6, -1.0], [-1.6, 1.0], [1.6, 1.0]].forEach(([cx, cz]) => {
        const rope = new THREE.Mesh(new THREE.CylinderGeometry(0.06, 0.06, 1, 6), cableMat);
        rope.position.set(cx, initHoist * 0.5, cz);
        rope.scale.y = Math.abs(initHoist);
        trolley.add(rope);
        hoistCables.push(rope);
    });

    const spreaderRig = new THREE.Group();
    spreaderRig.position.set(0, initHoist, 0);
    const spreaderBeam = new THREE.Mesh(
        new THREE.BoxGeometry(12.2, 0.42, 2.6),
        new THREE.MeshStandardMaterial({ color: 0xfacc15, roughness: 0.35 })
    );
    spreaderRig.add(spreaderBeam);

    const carriedBox = createTwin3DContainerBox(12.2, 2.55, 2.5, 0xf97316, false, false);
    carriedBox.position.set(0, -1.45, 0);
    carriedBox.visible = false;
    spreaderRig.add(carriedBox);
    trolley.add(spreaderRig);

    if (!isRailGantry) trolley.children[0].userData = { parentUnit: unitId };
    trolley.userData = { parentUnit: unitId };
    spreaderBeam.userData = { parentUnit: unitId };
    twinInteractableMeshes.push(trolley, spreaderBeam);

    return { group, trolley, spreaderRig, hoistCables, carriedBox };
}

// Model 3D Electric Counterbalanced Forklift 3.5T-5.0T (FL-01..04) untuk Gudang CFS & Behandle
function createTwin3DForklift(unitId, bodyColorHex = 0x10b981) {
    const group = new THREE.Group();
    group.userData = { type: 'FORKLIFT', id: unitId };

    const body = new THREE.Mesh(
        new THREE.BoxGeometry(2.6, 1.3, 1.6),
        new THREE.MeshStandardMaterial({ color: bodyColorHex, roughness: 0.35, metalness: 0.25 })
    );
    body.position.set(0, 0.95, 0);
    body.castShadow = true;
    group.add(body);

    const cabGuard = new THREE.Mesh(
        new THREE.BoxGeometry(1.6, 1.3, 1.4),
        new THREE.MeshStandardMaterial({ color: 0x0f172a, transparent: true, opacity: 0.65 })
    );
    cabGuard.position.set(0.1, 2.1, 0);
    group.add(cabGuard);

    const mastMat = new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.6 });
    [-0.5, 0.5].forEach(mz => {
        const rail = new THREE.Mesh(new THREE.BoxGeometry(0.18, 3.2, 0.18), mastMat);
        rail.position.set(1.4, 1.7, mz);
        group.add(rail);
    });

    const forkCarriage = new THREE.Group();
    forkCarriage.position.set(2.1, 0.6, 0);
    [-0.4, 0.4].forEach(fz => {
        const tine = new THREE.Mesh(
            new THREE.BoxGeometry(1.4, 0.1, 0.18),
            new THREE.MeshStandardMaterial({ color: 0xfacc15, metalness: 0.5 })
        );
        tine.position.set(0, 0, fz);
        forkCarriage.add(tine);
    });

    const carriedPalletObj = createTwin3DPalletMesh(0xf59e0b);
    carriedPalletObj.group.position.set(0.1, 0.08, 0);
    carriedPalletObj.group.visible = false;
    forkCarriage.add(carriedPalletObj.group);
    group.add(forkCarriage);

    const wheels = [];
    const wheelGeo = new THREE.CylinderGeometry(0.38, 0.38, 0.3, 14);
    wheelGeo.rotateX(Math.PI / 2);
    const wheelMat = new THREE.MeshStandardMaterial({ color: 0x090d16, roughness: 0.85 });
    [-0.85, 0.85].forEach(wx => {
        [-0.8, 0.8].forEach(wz => {
            const w = new THREE.Mesh(wheelGeo, wheelMat);
            w.position.set(wx, 0.38, wz);
            group.add(w);
            wheels.push(w);
        });
    });

    body.userData = { parentUnit: unitId };
    twinInteractableMeshes.push(body);

    return { group, wheels, forkCarriage, carriedBox: carriedPalletObj.group };
}

// Model 3D Kalmar Ottawa T2 Terminal Shuttle Tractor (CDP-TT-01..04)
function createTwin3DShuttleTractor(unitId, cabColorHex = 0x8b5cf6) {
    const group = new THREE.Group();
    group.userData = { type: 'TERMINAL_TRACTOR', id: unitId };

    const chassis = new THREE.Mesh(
        new THREE.BoxGeometry(12.8, 0.45, 2.5),
        new THREE.MeshStandardMaterial({ color: 0x334155, roughness: 0.6 })
    );
    chassis.position.set(0, 1.0, 0);
    group.add(chassis);

    const cab = new THREE.Mesh(
        new THREE.BoxGeometry(2.8, 2.7, 2.4),
        new THREE.MeshStandardMaterial({ color: cabColorHex, roughness: 0.35 })
    );
    cab.position.set(5.2, 2.1, 0);
    cab.castShadow = true;
    group.add(cab);

    const wheels = [];
    const wheelGeo = new THREE.CylinderGeometry(0.5, 0.5, 0.4, 14);
    wheelGeo.rotateX(Math.PI / 2);
    const wheelMat = new THREE.MeshStandardMaterial({ color: 0x090d16, roughness: 0.85 });
    [-4.8, 1.8, 5.4].forEach(wx => {
        [-1.25, 1.25].forEach(wz => {
            const w = new THREE.Mesh(wheelGeo, wheelMat);
            w.position.set(wx, 0.5, wz);
            group.add(w);
            wheels.push(w);
        });
    });

    const carriedBox = createTwin3DContainerBox(12.0, 2.5, 2.45, 0x7c3aed, true, false);
    carriedBox.position.set(-0.6, 2.48, 0);
    carriedBox.visible = false;
    group.add(carriedBox);

    cab.userData = { parentUnit: unitId };
    chassis.userData = { parentUnit: unitId };
    twinInteractableMeshes.push(cab, chassis);

    return { group, wheels, carriedBox };
}

// =========================================================================
// 4. FLOATING 3D HTML LABELS DI ATAS 15 ALAT BERAT & TRUK
// =========================================================================
function createTwin3DFloatingLabels() {
    const overlay = document.getElementById('twin3DLabelsOverlay');
    if (!overlay) return;
    overlay.innerHTML = '';

    const labelConfigs = [
        { key: 'rs02',  title: 'RS-02',     sub: 'Kalmar Active',   color: 'bg-orange-600 border-orange-400' },
        { key: 'rs01',  title: 'RS-01',     sub: 'Blok A Standby',  color: 'bg-slate-800/90 border-orange-500/60' },
        { key: 'rs03',  title: 'RS-03',     sub: 'Reefer Hub',      color: 'bg-slate-800/90 border-cyan-500/60' },
        { key: 'rs04',  title: 'RS-04',     sub: 'Blok C/D',        color: 'bg-slate-800/90 border-amber-500/60' },
        { key: 'rtg01', title: 'RTG-01',    sub: 'Rail Gantry',     color: 'bg-slate-800/90 border-yellow-500/60' },
        { key: 'rtg02', title: 'RTG-02',    sub: 'Gantry Blok A',   color: 'bg-slate-800/90 border-sky-500/60' },
        { key: 'rtg03', title: 'RTG-03',    sub: 'Gantry Blok B',   color: 'bg-slate-800/90 border-sky-500/60' },
        { key: 'rtg04', title: 'RTG-04',    sub: 'Gantry Blok C',   color: 'bg-slate-800/90 border-indigo-500/60' },
        { key: 'rtg05', title: 'RTG-05',    sub: 'Gantry Blok D',   color: 'bg-slate-800/90 border-indigo-500/60' },
        { key: 'fl01',  title: 'FL-01',     sub: 'CFS Ramp D1',     color: 'bg-emerald-700/95 border-emerald-400' },
        { key: 'fl02',  title: 'FL-02',     sub: 'Behandle Blok E', color: 'bg-emerald-800/90 border-emerald-500/60' },
        { key: 'fl03',  title: 'FL-03',     sub: 'CFS Stuffing D3', color: 'bg-emerald-700/95 border-emerald-400' },
        { key: 'fl04',  title: 'FL-04',     sub: 'CFS Racking A-F', color: 'bg-emerald-700/95 border-emerald-400' },
        { key: 'tt01',  title: 'CDP-TT-01', sub: 'Shuttle KA',      color: 'bg-purple-800/90 border-purple-400/60' },
        { key: 'tt02',  title: 'CDP-TT-02', sub: 'Shuttle CFS/E',   color: 'bg-purple-800/90 border-purple-400/60' },
        { key: 'railQueueLoad',   title: 'TT-03', sub: 'Antre Muat KA',    color: 'bg-emerald-800/90 border-emerald-400/60' },
        { key: 'railQueueUnload', title: 'TT-04', sub: 'Antre Bongkar KA', color: 'bg-orange-700/90 border-orange-400/60' },
        { key: 'truck', title: 'TRUK', sub: 'STANDBY', color: 'bg-sky-700 border-sky-400' }
    ];

    labelConfigs.forEach(cfg => {
        const el = document.createElement('div');
        el.className = `twin-3d-label px-1.5 py-0.5 rounded-full border text-white font-mono text-[7.5px] shadow-sm flex items-center gap-1 backdrop-blur-xs transition-all duration-150 ${cfg.color}`;
        el.innerHTML = `
            <span class="w-1.5 h-1.5 rounded-full bg-white shrink-0" id="lblDot-${cfg.key}"></span>
            <strong id="lblTitle-${cfg.key}">${cfg.title}</strong>
            <span class="hidden opacity-90 text-[7.5px] font-semibold" id="lblSub-${cfg.key}">${cfg.sub}</span>
        `;
        let lblDownPos = null;
        el.addEventListener('pointerdown', (ev) => {
            lblDownPos = { x: ev.clientX, y: ev.clientY };
        });
        el.onclick = (ev) => {
            if (lblDownPos && Math.hypot(ev.clientX - lblDownPos.x, ev.clientY - lblDownPos.y) > 5) {
                lblDownPos = null;
                return;
            }
            lblDownPos = null;
            inspectTwinUnit(cfg.key);
        };
        overlay.appendChild(el);
        twin3DLabels[cfg.key] = el;
    });
}

function toggleTwin3DLabels() {
    showTwin3DLabels = !showTwin3DLabels;
    const overlay = document.getElementById('twin3DLabelsOverlay');
    const btn = document.getElementById('btnToggle3DLabels');
    if (overlay) overlay.style.display = showTwin3DLabels ? 'block' : 'none';
    if (btn) {
        btn.className = showTwin3DLabels
            ? 'px-2 py-1 rounded-lg bg-slate-800 text-white text-[10.5px] font-bold transition cursor-pointer'
            : 'px-2 py-1 rounded-lg bg-slate-100 text-slate-600 text-[10.5px] font-bold transition cursor-pointer';
    }
}

function isTwinLabelSubIdle(subText) {
    const s = String(subText || '').trim().toUpperCase();
    return !s || s === 'STANDBY' || s === 'STANDBY REL' || s === 'SIAGA GUDANG LCL' || s.startsWith('SELESAI');
}

function updateTwin3DFloatingLabels() {
    if (!twinCamera || activeRenderMode !== '3d' || !showTwin3DLabels) return;
    const container = document.getElementById('webglTwinContainer');
    if (!container) return;
    const width = container.clientWidth;
    const height = container.clientHeight;
    const camTarget = (twinControls && twinControls.target) ? twinControls.target : new THREE.Vector3(0, 0, -24);
    const camDist = twinCamera.position.distanceTo(camTarget);
    const isFarDrone = camDist > 190;

    const heights = {
        rs01: 6.5, rs02: 7.5, rs03: 6.5, rs04: 6.5,
        rtg01: 16.8, rtg02: 16.8, rtg03: 16.8, rtg04: 16.8, rtg05: 16.8,
        fl01: 4.2, fl02: 4.2, fl03: 4.2, fl04: 4.2,
        tt01: 4.8, tt02: 4.8, railQueueLoad: 4.8, railQueueUnload: 4.8, truck: 5.2
    };

    Object.keys(twin3DLabels).forEach(key => {
        const unit = twin3DUnits[key];
        const el = twin3DLabels[key];
        if (!unit || !el) return;

        if (!unit.group.visible) {
            el.style.opacity = '0';
            el.style.pointerEvents = 'none';
            return;
        }

        const pos = unit.group.position.clone();
        pos.y += (heights[key] || 6.0);
        pos.project(twinCamera);

        if (pos.z > 1) {
            el.style.opacity = '0';
            el.style.pointerEvents = 'none';
            return;
        }

        const x = (pos.x * 0.5 + 0.5) * width;
        const y = (-(pos.y * 0.5) + 0.5) * height;

        const subEl = document.getElementById(`lblSub-${key}`);
        const subTxt = subEl ? subEl.textContent : '';
        const sp = sprites[key];
        const mv = window.twinMotionController && window.twinMotionController.movers.get(key);
        const hasEquipJob = window.twinMotionController && window.twinMotionController.equipJobs.has(key);
        const rtgBusy = (typeof twinYardRtgState !== 'undefined' && twinYardRtgState[key] && twinYardRtgState[key].active);
        const isActiveUnit = Boolean((mv && mv.isMoving) || (sp && (sp.isMoving || sp.carried)) || hasEquipJob || rtgBusy || key === 'truck' || !isTwinLabelSubIdle(subTxt));

        if (subEl) {
            if (isActiveUnit && !isTwinLabelSubIdle(subTxt)) {
                subEl.classList.remove('hidden');
            } else {
                subEl.classList.add('hidden');
            }
        }

        el.style.pointerEvents = 'auto';
        el.style.zIndex = isActiveUnit ? '30' : '10';
        el.style.opacity = isActiveUnit ? '1' : (isFarDrone ? '0.68' : '0.88');
        el.style.left = `${x}px`;
        el.style.top = `${y}px`;
    });
}

// =========================================================================
// 5. RENDER KONTAINER DI YARD & PALET DI DALAM GUDANG CFS (3D & 2D)
// =========================================================================
function getContainerBrandColorHex(containerMeta, fallbackType, blkKey) {
    let cn = '';
    let owner = '';
    if (typeof containerMeta === 'string') {
        cn = containerMeta;
    } else if (containerMeta && typeof containerMeta === 'object') {
        cn = String(containerMeta.container_number || containerMeta.containerNo || containerMeta.container || '');
        owner = String(containerMeta.owner || containerMeta.owner_company || containerMeta.shipping_line || containerMeta.company || '');
    }
    const prefix = cn.trim().toUpperCase().slice(0, 4);
    const ownLow = owner.trim().toLowerCase();

    // Warna kontainer sesuai livery merek pelayaran di dunia nyata
    if (/^(MAEU|MSKU|MRKU|MSDU|SUDU)$/.test(prefix) || ownLow.includes('maersk')) return 0x38bdf8; // Maersk Light Blue
    if (/^(MSCU|MEDU|MSMU)$/.test(prefix) || /\bmsc\b/.test(ownLow) || ownLow.includes('mediterranean')) return 0xeab308; // MSC Gold Yellow
    if (/^(CMAU|CGMU|ECMU|APRU)$/.test(prefix) || ownLow.includes('cma')) return 0x1e3a8a; // CMA CGM Navy Blue
    if (/^(ONEU|NYKU|MOLU|KKFU)$/.test(prefix) || ownLow.includes('ocean network') || /\bone\b/.test(ownLow)) return 0xdb2777; // ONE Magenta
    if (/^(HLCU|HLXU|FANU)$/.test(prefix) || ownLow.includes('hapag')) return 0xf97316; // Hapag-Lloyd Orange
    if (/^(TGHU|SIID|SAMU)$/.test(prefix) || ownLow.includes('samudera')) return 0xdc2626; // Samudera Indonesia Crimson Red
    if (/^(EMCU|EGHU|EISU)$/.test(prefix) || ownLow.includes('evergreen')) return 0x15803d; // Evergreen Dark Green
    if (/^(COSU|CSNU|CBHU)$/.test(prefix) || ownLow.includes('cosco')) return 0x0284c7; // COSCO Blue
    if (prefix === 'OOLU' || ownLow.includes('oocl')) return 0x475569; // OOCL Charcoal Grey
    if (prefix === 'YMLU' || ownLow.includes('yang ming')) return 0xb45309; // Yang Ming Earth Amber
    if (prefix === 'ZIMU' || /\bzim\b/.test(ownLow)) return 0x4f46e5; // ZIM Indigo

    if (fallbackType === 'reefer' || blkKey === 'REEFER') return 0x06b6d4;
    if (blkKey === 'EMPTY') return 0x94a3b8;
    return 0x64748b;
}

function getFlowColorHex(roleFlow, fallbackType, blkKey, containerMeta = null) {
    if (twinColorMode === 'brand') {
        return getContainerBrandColorHex(containerMeta, fallbackType, blkKey);
    }
    if (twinColorMode === 'cargo') {
        if (fallbackType === 'reefer' || blkKey === 'REEFER') return 0x06b6d4;
        if (fallbackType === 'dg' || blkKey === 'E' || blkKey === 'DG') return 0xdc2626;
        if (blkKey === 'EMPTY') return 0x94a3b8;
        if (blkKey === 'C') return 0x7c3aed;
        return 0x2563eb;
    }
    if (roleFlow === 'unload_in') return 0xf97316;
    if (roleFlow === 'load_out') return 0x10b981;
    if (roleFlow === 'hold') return 0xe11d48;
    return 0x64748b;
}

function renderTwinLegendPill() {
    const el = document.getElementById('twinLegendPill');
    if (!el) return;
    if (twinColorMode === 'brand') {
        el.innerHTML = `
            <span class="inline-flex items-center gap-1" title="Maersk Line"><span class="w-2.5 h-2.5 rounded-xs bg-sky-400 inline-block"></span>MAEU</span>
            <span class="inline-flex items-center gap-1" title="MSC Mediterranean"><span class="w-2.5 h-2.5 rounded-xs bg-yellow-500 inline-block"></span>MSCU</span>
            <span class="inline-flex items-center gap-1" title="CMA CGM"><span class="w-2.5 h-2.5 rounded-xs bg-blue-900 inline-block"></span>CMAU</span>
            <span class="inline-flex items-center gap-1" title="Ocean Network Express"><span class="w-2.5 h-2.5 rounded-xs bg-pink-600 inline-block"></span>ONEU</span>
            <span class="inline-flex items-center gap-1" title="Hapag-Lloyd"><span class="w-2.5 h-2.5 rounded-xs bg-orange-500 inline-block"></span>HLCU</span>
            <span class="inline-flex items-center gap-1" title="Samudera Indonesia"><span class="w-2.5 h-2.5 rounded-xs bg-red-600 inline-block"></span>TGHU</span>
        `;
    } else if (twinColorMode === 'cargo') {
        el.innerHTML = `
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-blue-600 inline-block"></span>Dry FCL</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-cyan-500 inline-block"></span>Reefer</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-red-600 inline-block"></span>DG / B3</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-violet-600 inline-block"></span>Domestik</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-slate-400 inline-block"></span>Empty</span>
        `;
    } else {
        el.innerHTML = `
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-orange-500 inline-block"></span>Unload In</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-emerald-500 inline-block"></span>Load Out</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-slate-500 inline-block"></span>Stored</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-rose-600 inline-block"></span>Hold</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs border border-emerald-500 bg-emerald-50 inline-block"></span>Kosong</span>
        `;
    }
}

function toggleTwinColorMode() {
    const order = ['brand', 'flow', 'cargo'];
    const curIdx = order.indexOf(twinColorMode);
    twinColorMode = order[(curIdx + 1) % order.length];
    const btn = document.getElementById('btnColorMode');
    if (btn) {
        if (twinColorMode === 'brand') {
            btn.className = 'px-2 py-1 rounded-lg bg-sky-50 hover:bg-sky-100 text-[#0170b9] border border-sky-200 text-[10.5px] font-bold transition cursor-pointer';
        } else if (twinColorMode === 'flow') {
            btn.className = 'px-2 py-1 rounded-lg bg-orange-50 hover:bg-orange-100 text-orange-700 border border-orange-200 text-[10.5px] font-bold transition cursor-pointer';
        } else {
            btn.className = 'px-2 py-1 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 text-[10.5px] font-bold transition cursor-pointer';
        }
        const span = btn.querySelector('span');
        if (span) {
            span.textContent = (twinColorMode === 'brand')
                ? 'Warna: Merek'
                : (twinColorMode === 'flow' ? 'Warna: Flow' : 'Warna: Kargo');
        }
    }
    renderTwinLegendPill();
    if (currentTwinState && currentTwinState.physical) {
        render3DBlockSlots(currentTwinState.physical.active_slots || []);
        render3DTransitAndRail(currentTwinState.physical);
        renderCfsWarehouseState(
            currentTwinState.physical.cfs_pallets || [],
            currentTwinState.physical.cfs_summary || {},
            currentTwinState.physical.cfs_containers || []
        );
    }
    if (window.twinMotionController && typeof window.twinMotionController.refreshContainerColors === 'function') {
        window.twinMotionController.refreshContainerColors();
    }
}

// Helper Pembuat Truk Kontainer Kompak Realistis (Kabin + Kaca + Lampu + Roda + Sasis)
function createCompactRealisticTruck3D(cabColorHex = 0x0284c7) {
    const g = new THREE.Group();
    const chassis = new THREE.Mesh(
        new THREE.BoxGeometry(13.6, 0.46, 2.45),
        new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.65 })
    );
    chassis.position.set(-0.4, 1.02, 0);
    chassis.castShadow = true;

    const cab = new THREE.Mesh(
        new THREE.BoxGeometry(3.15, 2.75, 2.42),
        new THREE.MeshStandardMaterial({ color: cabColorHex, roughness: 0.32, metalness: 0.22 })
    );
    cab.position.set(5.75, 2.12, 0);
    cab.castShadow = true;

    const windshield = new THREE.Mesh(
        new THREE.BoxGeometry(0.18, 1.05, 2.18),
        new THREE.MeshStandardMaterial({ color: 0xbae6fd, roughness: 0.12, metalness: 0.82 })
    );
    windshield.position.set(7.28, 2.55, 0);

    const grille = new THREE.Mesh(
        new THREE.BoxGeometry(0.16, 0.95, 1.85),
        new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.5 })
    );
    grille.position.set(7.30, 1.48, 0);

    const hlMat = new THREE.MeshBasicMaterial({ color: 0xfef9c3 });
    [-0.92, 0.92].forEach(hz => {
        const hl = new THREE.Mesh(new THREE.BoxGeometry(0.14, 0.24, 0.36), hlMat);
        hl.position.set(7.33, 1.26, hz);
        g.add(hl);
    });

    const wheelGeo = new THREE.CylinderGeometry(0.50, 0.50, 0.40, 12);
    wheelGeo.rotateX(Math.PI / 2);
    const wheelMat = new THREE.MeshStandardMaterial({ color: 0x090d16, roughness: 0.88 });
    [-5.2, -3.3, 2.2, 5.9].forEach(wx => {
        [-1.22, 1.22].forEach(wz => {
            const w = new THREE.Mesh(wheelGeo, wheelMat);
            w.position.set(wx, 0.50, wz);
            g.add(w);
        });
    });

    g.add(chassis, cab, windshield, grille);
    return g;
}

// Efek Gelombang Cincin Cahaya 3D (Pulse Beacon) di Titik Pergerakan Barang Real-Time
function spawn3DPulseRing(worldX, worldZ, colorHex = 0x06b6d4) {
    if (!twinPulseRingsGroup || typeof THREE === 'undefined') return;
    const ringGeo = new THREE.RingGeometry(1.4, 2.5, 28);
    const ringMat = new THREE.MeshBasicMaterial({
        color: colorHex,
        side: THREE.DoubleSide,
        transparent: true,
        opacity: 0.92
    });
    const ring = new THREE.Mesh(ringGeo, ringMat);
    ring.rotation.x = -Math.PI / 2;
    ring.position.set(worldX, 0.36, worldZ);
    twinPulseRingsGroup.add(ring);

    if (typeof TWEEN !== 'undefined') {
        new TWEEN.Tween(ring.scale)
            .to({ x: 5.2, y: 5.2, z: 1 }, 1350)
            .easing(TWEEN.Easing.Cubic.Out)
            .start();
        new TWEEN.Tween(ringMat)
            .to({ opacity: 0.0 }, 1350)
            .onComplete(() => {
                if (ring.parent) ring.parent.remove(ring);
                ringGeo.dispose();
                ringMat.dispose();
            })
            .start();
    } else {
        setTimeout(() => { if (ring.parent) ring.parent.remove(ring); }, 1200);
    }
}

function render3DBlockSlots(slots) {
    if (!twinYardSlotsGroup) return;

    while (twinYardSlotsGroup.children.length > 0) {
        twinYardSlotsGroup.remove(twinYardSlotsGroup.children[0]);
    }
    if (twinEmptySlotsGroup) {
        while (twinEmptySlotsGroup.children.length > 0) {
            twinEmptySlotsGroup.remove(twinEmptySlotsGroup.children[0]);
        }
    }
    twinDynamicSlotMeshes = [];

    const blockCentersSVG = {
        'A': { x: 270, y: 250 },
        'B': { x: 490, y: 250 },
        'C': { x: 270, y: 470 },
        'D': { x: 490, y: 470 },
        'REEFER': { x: 770, y: 250 },
        'E': { x: 770, y: 470 },
        'DG': { x: 770, y: 470 },
        'EMPTY': { x: 1005, y: 250 }
    };

    // Track occupied ground-level (colIdx, rowIdx) cells & 3D stack cells per pad so boxes never clip or float in mid-air
    const occupiedGroundFootprints = new Set();
    const used3DCells = new Set();

    // Sort deterministic by visual pad -> bay -> row -> tier so Tier 1 always lands on the concrete pad before Tier 2+ stacks above it
    const orderedSlots = [...(slots || [])].sort((a, b) => {
        const blkA = String(a.block || 'A').toUpperCase();
        const blkB = String(b.block || 'A').toUpperCase();
        const padA = blkA === 'DG' ? 'E' : blkA;
        const padB = blkB === 'DG' ? 'E' : blkB;
        const padDiff = padA.localeCompare(padB);
        if (padDiff !== 0) return padDiff;
        const bayD = (parseInt(a.bay || '1', 10) || 1) - (parseInt(b.bay || '1', 10) || 1);
        if (bayD !== 0) return bayD;
        const rowD = (parseInt(a.row || '1', 10) || 1) - (parseInt(b.row || '1', 10) || 1);
        if (rowD !== 0) return rowD;
        const tierD = (parseInt(a.tier || '1', 10) || 1) - (parseInt(b.tier || '1', 10) || 1);
        if (tierD !== 0) return tierD;
        return blkA.localeCompare(blkB);
    });

    orderedSlots.forEach((slot) => {
        const blkKey = slot.block ? slot.block.toUpperCase() : 'A';
        if (blkKey === 'CFS') return; // Ditangani oleh renderCfsWarehouseState di dock Rampa D1-D5
        const cnUpper = String(slot.container_number || '').toUpperCase();
        if (cnUpper && hiddenLandingContainers.has(cnUpper)) return; // Menunggu animasi truk/crane mendarat ke slot yard!

        const centerSvg = blockCentersSVG[blkKey] || blockCentersSVG['A'];
        const center3D = svgTo3D(centerSvg.x, centerSvg.y);

        const bay = Math.max(1, parseInt(slot.bay || '1', 10) || 1);
        const row = Math.max(1, parseInt(slot.row || '1', 10) || 1);
        const tier = Math.max(1, parseInt(slot.tier || '1', 10) || 1);

        const colIdx = (bay - 1) % 3;
        const rowIdx = ((row - 1) % 4);
        const padBlk = (blkKey === 'DG') ? 'E' : blkKey;
        occupiedGroundFootprints.add(`${padBlk}_${colIdx}_${rowIdx}`);

        let renderTier = tier;
        while (used3DCells.has(`${padBlk}_${colIdx}_${rowIdx}_${renderTier}`) && renderTier < 8) {
            renderTier++;
        }
        // Hukum gravitasi 3D: pastikan selalu menempel di pad dasar (Tier 1) atau tepat di atas kontainer di bawahnya (tidak melayang)
        while (renderTier > 1 && !used3DCells.has(`${padBlk}_${colIdx}_${rowIdx}_${renderTier - 1}`)) {
            renderTier--;
        }
        used3DCells.add(`${padBlk}_${colIdx}_${rowIdx}_${renderTier}`);

        const offsetX = (colIdx - 1) * 14.5;
        const offsetZ = (rowIdx - 1.5) * 9.5;
        const posY = 1.48 + (renderTier - 1) * 2.68;

        const isReefer = (slot.type === 'reefer' || blkKey === 'REEFER');
        const isHold = (slot.role_flow === 'hold');
        const isCleared = (slot.customs === 'SPPB_CLEARED');
        const colorHex = getFlowColorHex(slot.role_flow || 'stored', slot.type, blkKey, slot);

        const box3D = createTwin3DContainerBox(12.2, 2.55, 2.5, colorHex, isCleared, isReefer, isHold);
        box3D.position.set(center3D.x + offsetX, posY, center3D.z + offsetZ);

        // Animate newly arrived/relocated container smoothly
        const changeKey = `CNT:${slot.container_number}`;
        if (recentChangedKeys.has(changeKey) && (Date.now() - recentChangedKeys.get(changeKey)) < 2500 && typeof TWEEN !== 'undefined') {
            box3D.scale.set(0.85, 0.85, 0.85);
            new TWEEN.Tween(box3D.scale).to({ x: 1, y: 1, z: 1 }, 520).easing(TWEEN.Easing.Back.Out).start();
        }

        box3D.children.forEach(ch => {
            ch.userData = { slotData: slot, zoneType: 'YARD_BLOCK', zoneId: blkKey };
            twinDynamicSlotMeshes.push(ch);
        });

        twinYardSlotsGroup.add(box3D);
    });

    // Render 3D Empty Ground-Slot Ghost Outlines ("KOSONG") on unoccupied cells across all 7 Yard Pads
    if (twinEmptySlotsGroup) {
        const padCenters = {
            'A': { x: 270, y: 250 }, 'B': { x: 490, y: 250 },
            'C': { x: 270, y: 470 }, 'D': { x: 490, y: 470 },
            'REEFER': { x: 770, y: 250 }, 'E': { x: 770, y: 470 }, 'EMPTY': { x: 1005, y: 250 }
        };
        if (!containerMatCache.emptyGhostFill) {
            containerMatCache.emptyGhostFill = new THREE.MeshBasicMaterial({
                color: 0x10b981,
                transparent: true,
                opacity: 0.13,
                depthWrite: false
            });
            containerMatCache.emptyGhostWire = new THREE.LineBasicMaterial({
                color: 0x34d399,
                transparent: true,
                opacity: 0.45
            });
            containerMatCache.emptyGhostGeo = new THREE.PlaneGeometry(11.8, 2.45);
            containerMatCache.emptyGhostEdgeGeo = new THREE.EdgesGeometry(new THREE.BoxGeometry(11.8, 0.18, 2.45));
        }

        Object.entries(padCenters).forEach(([blkId, svgPt]) => {
            const c3d = svgTo3D(svgPt.x, svgPt.y);
            for (let col = 0; col < 3; col++) {
                for (let row = 0; row < 4; row++) {
                    if (occupiedGroundFootprints.has(`${blkId}_${col}_${row}`)) continue;
                    const ox = (col - 1) * 14.5;
                    const oz = (row - 1.5) * 9.5;

                    const ghostPlane = new THREE.Mesh(containerMatCache.emptyGhostGeo, containerMatCache.emptyGhostFill);
                    ghostPlane.rotation.x = -Math.PI / 2;
                    ghostPlane.position.set(c3d.x + ox, 0.27, c3d.z + oz);
                    ghostPlane.userData = {
                        zoneType: 'YARD_BLOCK',
                        zoneId: blkId,
                        emptySlotAddr: `Blok ${blkId} • Bay 0${col + 1} • Row 0${row + 1} • Tier 1 (KOSONG)`
                    };
                    twinDynamicSlotMeshes.push(ghostPlane);
                    twinEmptySlotsGroup.add(ghostPlane);

                    const ghostEdge = new THREE.LineSegments(containerMatCache.emptyGhostEdgeGeo, containerMatCache.emptyGhostWire);
                    ghostEdge.position.set(c3d.x + ox, 0.34, c3d.z + oz);
                    twinEmptySlotsGroup.add(ghostEdge);
                }
            }
        });
    }
}

function render3DTransitAndRail(physical) {
    // 1. Konvoi truk transit kini ditangani persisten oleh twinMotionController (tanpa teleport reset);
    // tetap fallback hanya bila engine eksternal belum termuat.
    if (twinTransitTrucksGroup && (!window.twinMotionController)) {
        while (twinTransitTrucksGroup.children.length > 0) {
            twinTransitTrucksGroup.remove(twinTransitTrucksGroup.children[0]);
        }
        const transit = (physical.in_transit_containers || []).slice(0, 3);
        transit.forEach((tr, idx) => {
            const waypoints = [
                { x: 735, y: 66,  rot: -Math.PI / 2 },
                { x: 690, y: 120, rot: Math.PI },
                { x: 540, y: 120, rot: Math.PI }
            ];
            const wp = waypoints[idx % waypoints.length];
            const p = svgTo3D(wp.x, wp.y);
            const g = createCompactRealisticTruck3D(0xea580c);
            g.position.set(p.x, 0, p.z);
            g.rotation.y = wp.rot;

            const box = createTwin3DContainerBox(12.0, 2.5, 2.4, getFlowColorHex('unload_in', tr.type, tr.block, tr), false, tr.type === 'reefer', false);
            box.position.set(-0.8, 2.55, 0);
            box.children.forEach(ch => {
                ch.userData = { slotData: tr, zoneType: 'GATE', zoneId: 'GATE' };
                twinDynamicSlotMeshes.push(ch);
            });
            g.add(box);
            twinTransitTrucksGroup.add(g);
        });
    } else if (twinTransitTrucksGroup && twinTransitTrucksGroup.children.length > 0) {
        while (twinTransitTrucksGroup.children.length > 0) {
            twinTransitTrucksGroup.remove(twinTransitTrucksGroup.children[0]);
        }
    }

    // 2. Render Rangkaian Kereta Nyata 2-Arah (Track 1: KA 2518 Inbound, Track 2: KA 2519 Outbound) tepat menapak di atas rel baja (y=0.55)
    const wheelGeo = new THREE.CylinderGeometry(0.32, 0.32, 0.22, 12);
    wheelGeo.rotateX(Math.PI / 2);
    const wheelMat = new THREE.MeshStandardMaterial({ color: 0x64748b, metalness: 0.85, roughness: 0.25 });
    const addBogieWheels = (parentGrp, wheelsArr, relCenterX) => {
        [-1.3, 1.3].forEach(ox => {
            [-1.0, 1.0].forEach(oz => {
                const w = new THREE.Mesh(wheelGeo, wheelMat);
                w.position.set(relCenterX + ox, 0.87, oz); // 0.87 - 0.32 = 0.55 tepat di atas rel!
                parentGrp.add(w);
                wheelsArr.push(w);
            });
        });
    };

    const buildTrainConsist3D = (targetGroup, animSlot, trainMeta, containersList, isOutbound) => {
        if (!targetGroup) return false;
        const st = String(trainMeta?.status || 'scheduled').toLowerCase();
        const tCode = String(trainMeta?.train_code || (isOutbound ? 'KA 2519' : 'KA 2518'));
        const isActiveOnTrack = (st === 'loading' || st === 'arrived' || st === 'unloading');
        const depFallbackList = Array.isArray(trainMeta?.departing_containers) ? trainMeta.departing_containers : [];
        const effectiveList = (st === 'departed' && containersList.length === 0)
            ? ((Array.isArray(animSlot.lastContainers) && animSlot.lastContainers.length > 0) ? animSlot.lastContainers : depFallbackList)
            : containersList;
        const reqCap = parseInt(trainMeta?.total_wagons || '8', 10) || 8;
        const wagonCount = Math.max(4, Math.min(12, Math.max(reqCap, effectiveList.length)));
        const sig = `${tCode}|${st}|${wagonCount}|${effectiveList.map(c => c.container_number || '').join(',')}`;

        if (st === 'departed' && typeof twinRailBatch !== 'undefined' && Array.isArray(twinRailBatch.jobs) && twinRailBatch.jobs.length > 0) {
            const slotId = isOutbound ? 't2' : 't1';
            if (twinRailBatch.jobs.some(j => j.trainSlot === slotId)) {
                twinRailBatch.completed = true;
                twinRailBatch.jobs = twinRailBatch.jobs.filter(j => j.trainSlot !== slotId);
            }
        }

        const tailOffset = 17.5 + (wagonCount - 1) * 18.0 + 9.0;
        const entryX = -(166 + tailOffset);
        const parkX = -88;
        const exitX = 180;
        animSlot.entryX = entryX;
        animSlot.parkX = parkX;
        animSlot.exitX = exitX;

        const serverEpoch = Number(trainMeta?.sql_server_epoch || (currentTwinState?.system?.server_epoch) || Math.floor(Date.now() / 1000));
        const arrEp = Number(trainMeta?.arrival_epoch || 0);
        const depEp = Number(trainMeta?.departure_epoch || 0);
        const arrTransKey = `${tCode.toUpperCase()}|ARR|${arrEp}`;
        const depTransKey = `${tCode.toUpperCase()}|DEP|${depEp}`;
        const arrIsFresh = arrEp > 0 && (serverEpoch - arrEp) >= -10 && (serverEpoch - arrEp) <= 180;
        const depIsFresh = depEp > 0 && (serverEpoch - depEp) >= -10 && (serverEpoch - depEp) <= 180;

        let justTriggeredMotion = false;
        let motionToastKind = '';

        // Posisi kereta strict event-driven: keluar penuh dari Terowongan Barat (entryX) -> -88 -> keluar Terowongan Timur (exitX)
        if (animSlot.lastStatus && (animSlot.lastStatus !== st || animSlot.lastTrainCode !== tCode)) {
            if (st === 'departed') {
                if (['loading', 'arrived', 'unloading'].includes(animSlot.lastStatus)) {
                    animSlot.departedSettled = false;
                    animSlot.targetX = exitX;
                    if (animSlot.x < parkX) animSlot.x = parkX;
                    markSeenRailTransition(depTransKey);
                    justTriggeredMotion = true;
                    motionToastKind = 'DEPART';
                } else {
                    animSlot.x = exitX;
                    animSlot.targetX = exitX;
                    animSlot.departedSettled = true;
                }
            } else if (st === 'scheduled') {
                animSlot.x = entryX;
                animSlot.targetX = entryX;
                animSlot.departedSettled = false;
            } else {
                animSlot.departedSettled = false;
                if (animSlot.lastStatus === 'scheduled' || animSlot.lastStatus === 'departed' || animSlot.lastTrainCode !== tCode || animSlot.x < entryX + 2 || animSlot.x > 120) {
                    animSlot.x = entryX;
                    justTriggeredMotion = true;
                    motionToastKind = 'ARRIVE';
                }
                animSlot.targetX = parkX;
                markSeenRailTransition(arrTransKey);
            }
        } else {
            if (st === 'departed') {
                animSlot.targetX = exitX;
                if (!animSlot.lastStatus) {
                    if (depIsFresh && !hasSeenRailTransition(depTransKey)) {
                        markSeenRailTransition(depTransKey);
                        animSlot.x = parkX;
                        animSlot.departedSettled = false;
                        justTriggeredMotion = true;
                        motionToastKind = 'DEPART';
                    } else {
                        animSlot.x = exitX;
                        animSlot.departedSettled = true;
                    }
                } else if (animSlot.x >= exitX - 2.0) {
                    animSlot.departedSettled = true;
                }
            } else if (st === 'scheduled') {
                animSlot.x = entryX;
                animSlot.targetX = entryX;
                animSlot.departedSettled = false;
            } else {
                animSlot.departedSettled = false;
                animSlot.targetX = parkX;
                if (!animSlot.lastStatus) {
                    if (arrIsFresh && !hasSeenRailTransition(arrTransKey)) {
                        markSeenRailTransition(arrTransKey);
                        animSlot.x = entryX;
                        justTriggeredMotion = true;
                        motionToastKind = 'ARRIVE';
                    } else {
                        animSlot.x = parkX;
                    }
                }
            }
        }

        const offLeft  = (st === 'scheduled' || (!isActiveOnTrack && st !== 'departed') || animSlot.x <= entryX + 2.0);
        const offRight = (st === 'departed' && (animSlot.departedSettled || animSlot.x >= exitX - 2.0));
        targetGroup.visible = isActiveOnTrack || (st === 'departed' && !offRight);
        if (offLeft && !isActiveOnTrack) targetGroup.visible = false;

        const railBaseX = (typeof window.twinRailOriginX === 'number') ? window.twinRailOriginX : 0;
        targetGroup.position.x = railBaseX + animSlot.x;

        if (justTriggeredMotion && motionToastKind) {
            setTimeout(() => {
                if (typeof spawnTwinFloatingToast === 'function') {
                    spawnTwinFloatingToast(
                        motionToastKind === 'ARRIVE' ? 'KERETA MEMASUKI REL CIDP' : 'KERETA BERANGKAT KELUAR',
                        motionToastKind === 'ARRIVE'
                            ? `${tCode} bergerak keluar dari Terowongan Barat menuju ${isOutbound ? 'Track-02' : 'Track-01'}.`
                            : `${tCode} melaju meninggalkan rel CIDP menuju Pelabuhan Tanjung Priok.`,
                        'cyan'
                    );
                }
                if (typeof setTwin3DCamera === 'function') setTwin3DCamera('rail');
            }, 220);
        }

        // Jangan hancurkan mesh gerbong jika komposisi DB belum berubah agar animasi bongkar/muat mulus
        if (animSlot.lastSig === sig && targetGroup.children.length > 0) {
            animSlot.lastStatus = st;
            animSlot.lastTrainCode = tCode;
            animSlot.lastCount = effectiveList.length;
            applyTrainPortalClipping(animSlot);
            return false;
        }

        while (targetGroup.children.length > 0) {
            targetGroup.remove(targetGroup.children[0]);
        }
        animSlot.wheels = [];
        animSlot.wagons = [];
        animSlot.carSegments = [];

        const locoColor = isOutbound ? 0x0170b9 : 0xea580c;

        // Sasis + Roda Lokomotif CC 206 menapak di rel (dalam grup segmen x=0 untuk clipping terowongan)
        const locoGroup = new THREE.Group();
        locoGroup.position.set(0, 0, 0);
        const locoChassis = new THREE.Mesh(
            new THREE.BoxGeometry(15.8, 0.35, 3.05),
            new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.7 })
        );
        locoChassis.position.set(0, 1.32, 0);
        addBogieWheels(locoGroup, animSlot.wheels, -4.5);
        addBogieWheels(locoGroup, animSlot.wheels, 4.5);

        const locoBody = new THREE.Mesh(
            new THREE.BoxGeometry(15.5, 3.4, 3.05),
            new THREE.MeshStandardMaterial({ color: locoColor, roughness: 0.32, metalness: 0.25 })
        );
        locoBody.position.set(0, 3.15, 0);
        locoBody.castShadow = true;
        locoBody.userData = {
            zoneType: 'RAIL',
            zoneId: 'RAIL',
            zoneLabel: `Lokomotif CC 206 (${tCode} • ${st.toUpperCase()} • ${effectiveList.length} Kontainer On-Rail)`
        };
        twinDynamicSlotMeshes.push(locoBody);

        const locoStripe = new THREE.Mesh(
            new THREE.BoxGeometry(15.6, 0.65, 3.12),
            new THREE.MeshStandardMaterial({ color: 0xffffff })
        );
        locoStripe.position.set(0, 2.85, 0);
        const locoCab = new THREE.Mesh(
            new THREE.BoxGeometry(4.2, 1.5, 2.85),
            new THREE.MeshStandardMaterial({ color: 0x0f172a })
        );
        locoCab.position.set(isOutbound ? 4.3 : -4.3, 4.2, 0);

        const headlight = new THREE.Mesh(
            new THREE.BoxGeometry(0.4, 0.5, 1.2),
            new THREE.MeshStandardMaterial({ color: 0xfef08a, emissive: 0xfacc15, emissiveIntensity: 1.4 })
        );
        headlight.position.set(isOutbound ? 7.8 : -7.8, 3.4, 0);
        locoGroup.add(locoChassis, locoBody, locoStripe, locoCab, headlight);
        targetGroup.add(locoGroup);
        animSlot.carSegments.push({ localX: 0, obj: locoGroup });

        // Gerbong Datar PPCW Diperpanjang ke 16.8m (Proporsional 40ft / 2x20ft) dengan pitch 18.0m
        for (let idx = 0; idx < wagonCount; idx++) {
            const wx = 17.5 + idx * 18.0;
            const rc = effectiveList.find(c => {
                const wb = String(c.bay || '').toUpperCase();
                return wb === `G${String(idx + 1).padStart(2, '0')}`;
            }) || effectiveList[idx] || null;

            const wagonSeg = new THREE.Group();
            wagonSeg.position.set(wx, 0, 0);
            addBogieWheels(wagonSeg, animSlot.wheels, -5.4);
            addBogieWheels(wagonSeg, animSlot.wheels, 5.4);

            const flatcar = new THREE.Mesh(
                new THREE.BoxGeometry(16.8, 0.56, 2.95),
                new THREE.MeshStandardMaterial({ color: rc ? 0x64748b : 0x94a3b8, roughness: 0.55, metalness: 0.35 })
            );
            flatcar.position.set(0, 1.38, 0);
            flatcar.userData = { zoneType: 'RAIL', zoneId: 'RAIL', zoneLabel: `${tCode} • Gerbong G${String(idx + 1).padStart(2, '0')} (${rc ? rc.container_number : 'KOSONG'})` };
            twinDynamicSlotMeshes.push(flatcar);
            wagonSeg.add(flatcar);

            const is20Box = rc && /20/i.test(String(rc.size_type || ''));
            const boxLen = is20Box ? 6.1 : 12.2;
            const box = createTwin3DContainerBox(
                boxLen, 2.55, 2.45,
                rc ? getFlowColorHex(rc.role_flow || 'stored', rc.type, 'RAIL', rc) : getFlowColorHex('load_out', 'dry', 'RAIL'),
                rc ? (rc.customs === 'SPPB_CLEARED' || rc.customs === 'NPE_ISSUED') : true,
                rc ? (rc.type === 'reefer') : false,
                rc ? (rc.role_flow === 'hold') : false
            );
            box.position.set(0, 2.90, 0);
            box.visible = Boolean(rc);
            box.children.forEach(ch => {
                ch.userData = {
                    slotData: rc || { container_number: `EXP-G${String(idx + 1).padStart(2, '0')}`, block: 'RAIL', bay: `GD-${String(idx + 1).padStart(2, '0')}`, row: 1, tier: 1, size_type: '40FT HIGH CUBE' },
                    zoneType: 'RAIL',
                    zoneId: 'RAIL'
                };
                twinDynamicSlotMeshes.push(ch);
            });
            wagonSeg.add(box);
            targetGroup.add(wagonSeg);
            animSlot.carSegments.push({ localX: wx, obj: wagonSeg });

            animSlot.wagons.push({
                idx,
                wx,
                box,
                flatcar,
                hasDbBox: Boolean(rc),
                containerNumber: rc ? rc.container_number : null
            });
        }

        animSlot.lastStatus = st;
        animSlot.lastTrainCode = tCode;
        animSlot.lastCount = effectiveList.length;
        animSlot.lastContainers = (isActiveOnTrack || st === 'departed') ? [...effectiveList] : [];
        animSlot.lastSig = sig;
        applyTrainPortalClipping(animSlot);
        return true;
    };

    const allTrains = physical.trains || [];
    const inboundList  = allTrains.filter(t => String(t.direction || '').toUpperCase() === 'INBOUND' || /2518|2520/.test(String(t.train_code || '')));
    const outboundList = allTrains.filter(t => !inboundList.includes(t));
    const pickActiveOrTransitioning = (list, animSlot, activeStatuses, fallbackCode) => {
        if (animSlot && animSlot.lastTrainCode && !animSlot.departedSettled && ['loading', 'arrived', 'unloading', 'departed'].includes(String(animSlot.lastStatus || ''))) {
            const departingSame = list.find(t => String(t.train_code || '').toUpperCase() === String(animSlot.lastTrainCode || '').toUpperCase() && String(t.status || '').toLowerCase() === 'departed');
            const stillRollingOut = (String(animSlot.lastStatus || '') !== 'departed') || (Number(animSlot.x || 0) < (Number(animSlot.exitX || 180) - 2.0));
            if (departingSame && stillRollingOut) return departingSame;
        }
        const active = list.find(t => activeStatuses.includes(String(t.status || '').toLowerCase()) && Number(t.loaded_wagons || 0) > 0)
            || list.find(t => activeStatuses.includes(String(t.status || '').toLowerCase()));
        if (active) return active;
        const freshDeparted = list.find(t => {
            if (String(t.status || '').toLowerCase() !== 'departed') return false;
            const depEp = Number(t.departure_epoch || 0);
            const srvEp = Number(t.sql_server_epoch || (currentTwinState?.system?.server_epoch) || Math.floor(Date.now() / 1000));
            const k = `${String(t.train_code || '').toUpperCase()}|DEP|${depEp}`;
            return depEp > 0 && (srvEp - depEp) >= -10 && (srvEp - depEp) <= 180 && !hasSeenRailTransition(k);
        });
        if (freshDeparted) return freshDeparted;
        return list.find(t => String(t.status || '').toLowerCase() === 'scheduled')
            || list[0]
            || { train_code: fallbackCode, direction: activeStatuses.includes('loading') ? 'OUTBOUND' : 'INBOUND', total_wagons: 8, status: 'scheduled' };
    };
    const trIn  = pickActiveOrTransitioning(inboundList,  twinTrainAnimState.t1, ['arrived', 'unloading'], 'KA 2518');
    const trOut = pickActiveOrTransitioning(outboundList, twinTrainAnimState.t2, ['loading', 'arrived'],   'KA 2519');
    const trInCode  = String(trIn.train_code || 'KA 2518').toUpperCase();
    const trOutCode = String(trOut.train_code || 'KA 2519').toUpperCase();
    const allOnRail = physical.on_rail_containers || [];
    const inOnRail  = allOnRail.filter(c => {
        const tc = String(c.assigned_train_code || c.train_code || '').toUpperCase();
        if (tc && tc === trInCode) return true;
        if (tc && (tc.includes('2518') || tc.includes('2520'))) return tc === trInCode;
        if (tc && (tc.includes('2519') || tc.includes('2521') || tc.includes('2522'))) return false;
        return String(c.arrival_mode || '').toUpperCase() === 'RAIL' || String(c.flow_direction || '').toUpperCase() === 'IMPORT_FULL';
    });
    const outOnRail = allOnRail.filter(c => {
        const tc = String(c.assigned_train_code || c.train_code || '').toUpperCase();
        if (tc && tc === trOutCode) return true;
        return !inOnRail.includes(c) && (tc === '' || tc === trOutCode);
    });

    buildTrainConsist3D(twinTrain1Group, twinTrainAnimState.t1, trIn, inOnRail, false);
    buildTrainConsist3D(twinTrain2Group, twinTrainAnimState.t2, trOut, outOnRail, true);
    if (typeof updateTwinRailIdleStatusUI === 'function') {
        updateTwinRailIdleStatusUI();
    }
}

// Render Kargo LCL Siap Ambil di Lantai Staging & Truk Bongkar/Ambil di Rampa D1-D5 (3D & 2D)
function renderCfsWarehouseState(pallets, cfsSummary, cfsContainers) {
    // 1. Render Kargo LCL 1-Lapis di Lantai Terbuka Gudang (Tanpa Rak Bertingkat)
    if (twinCfsPalletsGroup) {
        while (twinCfsPalletsGroup.children.length > 0) {
            twinCfsPalletsGroup.remove(twinCfsPalletsGroup.children[0]);
        }

        const readyCargo = (pallets || []).filter(p => p.status !== 'DISPATCHED').slice(0, 32);
        readyCargo.forEach((p, idx) => {
            const col = idx % 4; // 4 kolom di lantai staging
            const row = Math.floor(idx / 4); // hingga 8 baris memanjang utara-selatan
            const rx = -9.8 + col * 3.7;
            const az = -20.5 + row * 5.8;
            const ry = 0.32; // rata di lantai gudang (1 level)

            const cargoColors = [0x10b981, 0xd97706, 0x0284c7, 0xf59e0b, 0x059669];
            const palObj = createTwin3DPalletMesh(cargoColors[idx % cargoColors.length]);
            palObj.group.position.set(rx, ry, az);
            palObj.carton.userData = { palletData: p };
            twinDynamicSlotMeshes.push(palObj.carton);
            twinCfsPalletsGroup.add(palObj.group);
        });
    }

    // 2. Render Truk LCL + Kontainer/Box Kargo Sandar Mundur di Pintu Rampa D1-D5
    if (twinCfsDockBoxesGroup) {
        while (twinCfsDockBoxesGroup.children.length > 0) {
            twinCfsDockBoxesGroup.remove(twinCfsDockBoxesGroup.children[0]);
        }
        const rampsMap = (cfsSummary && cfsSummary.ramps) ? cfsSummary.ramps : {};
        const activeCfsBoxes = (cfsContainers || []).filter(c => c.status !== 'COMPLETED').slice(0, 5);
        activeCfsBoxes.forEach((c, idx) => {
            const rampNum = parseInt(String(c.ramp_no || '').replace(/\D/g, ''), 10) || (idx + 1);
            const di = Math.max(0, Math.min(4, rampNum - 1));
            const rCode = `D${di + 1}`;
            const dz = -18 + di * 9.5;
            const isPickup = (c.operation_type === 'STUFFING');
            const rInfo = rampsMap[rCode] || {};
            const enriched = Object.assign({}, c, {
                ramp_no: rCode,
                truck_plate: c.truck_plate || rInfo.truck_plate || '-',
                mode_label: c.mode_label || rInfo.mode_label || (isPickup ? 'AMBIL LCL' : 'BONGKAR LCL')
            });
            // Jika truk CFS baru saja di-scan masuk dan sedang melaju dari palang Gate-In menuju rampa, tunggu hingga tiba sebelum menampilkan sandar di Rampa D1-D5!
            if (window.twinMotionController && typeof window.twinMotionController.isCfsTruckEnRoute === 'function' &&
                window.twinMotionController.isCfsTruckEnRoute(enriched.truck_plate, enriched.container_number)) {
                return;
            }

            // Truk mundur menempel ke Rampa D1-D5 (kabin menghadap Timur ke arah Yard, skala rapi di apron)
            const cabColor = isPickup ? 0x0284c7 : 0xd97706;
            const boxColor = getFlowColorHex(isPickup ? 'load_out' : 'unload_in', 'lcl', 'CFS', enriched);
            const truckGrp = createCompactRealisticTruck3D(cabColor);
            truckGrp.position.set(19.2, 0, dz);
            truckGrp.rotation.y = 0;
            truckGrp.scale.set(0.76, 0.90, 0.90);

            const boxMesh = createTwin3DContainerBox(12.0, 2.5, 2.38, boxColor, true, false, false);
            boxMesh.position.set(-0.8, 2.55, 0);
            truckGrp.add(boxMesh);

            truckGrp.traverse(ch => {
                if (ch.isMesh) {
                    ch.userData = { cfsContainerData: enriched };
                    twinDynamicSlotMeshes.push(ch);
                }
            });
            twinCfsDockBoxesGroup.add(truckGrp);
        });
    }

    // 3. Render Kargo Staging 2D SVG di #slotsCfsPallets
    const svgCfsGroup = document.getElementById('slotsCfsPallets');
    if (svgCfsGroup) {
        svgCfsGroup.innerHTML = '';
        const ready2D = (pallets || []).filter(p => p.status !== 'DISPATCHED').slice(0, 24);
        ready2D.forEach((p, idx) => {
            const col = idx % 4;
            const row = Math.floor(idx / 4);
            const px = 16 + col * 10;
            const py = 12 + row * 26;

            const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            rect.setAttribute('x', px);
            rect.setAttribute('y', py);
            rect.setAttribute('width', '8');
            rect.setAttribute('height', '10');
            rect.setAttribute('rx', '1.5');
            rect.setAttribute('fill', '#10b981');
            rect.setAttribute('stroke', '#a7f3d0');
            rect.setAttribute('stroke-width', '0.8');
            rect.style.cursor = 'pointer';
            rect.onmouseover = (e) => showCfsPalletTooltip(e, p);
            rect.onmouseout = hideCanvasTooltip;
            svgCfsGroup.appendChild(rect);
        });
    }
}

window.onTwinCfsTruckArrived = function() {
    if (typeof currentTwinState !== 'undefined' && currentTwinState && currentTwinState.physical) {
        renderCfsWarehouseState(
            currentTwinState.physical.cfs_pallets || [],
            currentTwinState.physical.cfs_summary || {},
            currentTwinState.physical.cfs_containers || []
        );
    }
};

// =========================================================================
// 6. KONEKSI STREAM REAL-TIME MULTI-DEVICE (SSE + HYBRID DELTA SIGNATURE)
// =========================================================================
function initTwinStream() {
    startHybridDeltaWatcher();

    if (window.EventSource) {
        try {
            if (sseConnection) sseConnection.close();
            sseConnection = new EventSource('api/stream_twin.php');

            sseConnection.addEventListener('initial_state', function(e) {
                updateConnectionStatus(true, 'SSE + Multi-Device Live');
                const data = JSON.parse(e.data);
                applyTwinStateUpdate(data, prevLiveSnapshotMap === null);
            });

            sseConnection.addEventListener('state_update', function(e) {
                updateConnectionStatus(true, 'SSE + Multi-Device Live');
                const data = JSON.parse(e.data);
                if (data && data.system && data.system.db_signature && data.system.db_signature === lastKnownDbSignature) {
                    return;
                }
                applyTwinStateUpdate(data, false);
            });

            sseConnection.addEventListener('heartbeat', function(e) {
                updateConnectionStatus(true, 'SSE + Multi-Device Live');
                try {
                    const hb = JSON.parse(e.data || '{}');
                    if (hb.db_signature && hb.db_signature !== lastKnownDbSignature) {
                        fetch('api/stream_twin.php?poll=1&force=1')
                            .then(r => r.json())
                            .then(st => applyTwinStateUpdate(st, false))
                            .catch(() => {});
                    }
                } catch (err) {}
            });

            sseConnection.addEventListener('reconnect_advisory', function() {
                sseConnection.close();
                clearTimeout(reconnectTimer);
                reconnectTimer = setTimeout(initTwinStream, 400);
            });

            sseConnection.onerror = function() {
                updateConnectionStatus(true, 'Live Delta Sync Active');
                sseConnection.close();
                clearTimeout(reconnectTimer);
                reconnectTimer = setTimeout(initTwinStream, 3500);
            };
        } catch (err) {
            startPollingFallback();
        }
    } else {
        startPollingFallback();
    }
}

let isDeltaPollInFlight = false;
function triggerTwinImmediateSync(forceFetch = true) {
    if (isDeltaPollInFlight) return;
    isDeltaPollInFlight = true;
    const t0 = performance.now();
    const q = forceFetch
        ? 'api/stream_twin.php?poll=1&force=1'
        : ('api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(lastKnownDbSignature || ''));
    fetch(q, { credentials: 'same-origin' })
        .then(res => res.json())
        .then(data => {
            const rtt = Math.max(4, Math.round(performance.now() - t0));
            const latEl = document.getElementById('latencyDisplay');
            if (latEl) latEl.textContent = `${rtt}ms`;
            if (data && !data.unchanged && data.physical) {
                updateConnectionStatus(true, 'Multi-Device Sync Live');
                applyTwinStateUpdate(data, false);
            }
        })
        .catch(() => {})
        .finally(() => { isDeltaPollInFlight = false; });
}

function startHybridDeltaWatcher() {
    if (hybridDeltaTimer) return;
    hybridDeltaTimer = setInterval(function() {
        if (isDeltaPollInFlight || document.hidden) return;
        triggerTwinImmediateSync(false);
    }, 1200);
}

function bindTwinCrossTabSyncListeners() {
    if (window._twinCrossSyncBound) return;
    window._twinCrossSyncBound = true;
    try {
        if (typeof BroadcastChannel !== 'undefined') {
            window._twinSyncChannel = new BroadcastChannel('cidp_twin_sync');
            window._twinSyncChannel.onmessage = function(ev) {
                if (ev && ev.data && ev.data.type === 'CIDP_AI_OP_EXECUTED') {
                    if (typeof window.replayAiTwinMotion === 'function') {
                        window.replayAiTwinMotion(ev.data.payload || ev.data);
                    } else if (!document.hidden) {
                        triggerTwinImmediateSync(true);
                    }
                    return;
                }
                if (!document.hidden) triggerTwinImmediateSync(true);
            };
        }
    } catch (e) {}
    window.addEventListener('storage', function(ev) {
        if (ev.key === 'cidp_twin_sync_pulse' && !document.hidden) {
            try {
                const parsed = ev.newValue ? JSON.parse(ev.newValue) : null;
                if (parsed && parsed.type === 'CIDP_AI_OP_EXECUTED' && typeof window.replayAiTwinMotion === 'function') {
                    window.replayAiTwinMotion(parsed.payload || parsed);
                    return;
                }
            } catch (e) {}
            triggerTwinImmediateSync(true);
        }
    });
    window.addEventListener('focus', function() {
        triggerTwinImmediateSync(true);
    });
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden) {
            triggerTwinImmediateSync(true);
        }
    });
    window.addEventListener('pagehide', function() {
        if (sseConnection) {
            try { sseConnection.close(); } catch (e) {}
            sseConnection = null;
        }
        clearTimeout(reconnectTimer);
    });
}

function startPollingFallback() {
    if (pollFallbackTimer) return;
    pollFallbackTimer = setInterval(function() {
        fetch('api/stream_twin.php?poll=1&known_sig=' + encodeURIComponent(lastKnownDbSignature || ''))
            .then(res => res.json())
            .then(data => {
                updateConnectionStatus(true, 'Live Sync Active');
                if (data && !data.unchanged && data.physical) {
                    applyTwinStateUpdate(data, false);
                }
            })
            .catch(() => {
                updateConnectionStatus(false, 'Disconnected');
            });
    }, 1500);
}

// Deteksi perubahan data lintas perangkat (Kontainer, Palet CFS, Lajur Gate, Gerbong KA) & gerakkan 3D otomatis
function buildLiveSnapshotMap(state) {
    const map = { containers: {}, pallets: {}, lanes: {}, trains: {} };
    if (!state || !state.physical) return map;
    const p = state.physical;
    const allCtrs = [].concat(p.active_slots || [], p.in_transit_containers || [], p.on_rail_containers || []);
    allCtrs.forEach(c => {
        if (!c || !c.container_number) return;
        map.containers[c.container_number] = {
            sig: `${c.status}|${c.block || ''}|${c.bay || ''}|${c.row || ''}|${c.tier || ''}|${c.customs || ''}|${c.billing || ''}`,
            data: c
        };
    });
    (p.cfs_pallets || []).forEach(pl => {
        const k = pl.pallet_sscc || pl.sscc_barcode || pl.id;
        if (!k) return;
        map.pallets[k] = {
            sig: `${pl.status}|${pl.rack_location || ''}`,
            data: pl
        };
    });
    const lanes = (p.gate && p.gate.lanes) ? p.gate.lanes : {};
    Object.keys(lanes).forEach(code => {
        const ln = lanes[code] || {};
        map.lanes[code] = `${ln.barrier || ''}|${ln.truck_plate || ''}|${ln.container_number || ''}`;
    });
    (p.trains || []).forEach(tr => {
        if (tr.train_code) map.trains[tr.train_code] = `${tr.status}|${tr.loaded_wagons}`;
    });
    return map;
}

function detectAndAnimateLiveDiffs(state, isInitial) {
    const nextSnap = buildLiveSnapshotMap(state);
    const now = Date.now();
    // Prune expired highlight keys (> 12s)
    recentChangedKeys.forEach((ts, k) => { if (now - ts > 12000) recentChangedKeys.delete(k); });

    if (isInitial || !prevLiveSnapshotMap) {
        prevLiveSnapshotMap = nextSnap;
        return [];
    }

    const diffSummaries = [];
    const blockSvgMap = {
        'A': { x: 270, y: 250, eq: 'rs01' },
        'B': { x: 490, y: 250, eq: 'rs02' },
        'C': { x: 270, y: 470, eq: 'rs04' },
        'D': { x: 490, y: 470, eq: 'rtg05' },
        'REEFER': { x: 770, y: 250, eq: 'rs03' },
        'E': { x: 770, y: 470, eq: 'rs02' },
        'DG': { x: 770, y: 470, eq: 'rs02' },
        'EMPTY': { x: 1005, y: 250, eq: 'rs03' }
    };

    // 1. Check Container movements / arrivals / customs / rail loads
    Object.keys(nextSnap.containers).forEach(cn => {
        const cur = nextSnap.containers[cn];
        const prev = prevLiveSnapshotMap.containers[cn];
        if (!prev || prev.sig !== cur.sig) {
            const c = cur.data;
            const blk = String(c.block || 'A').toUpperCase();
            recentChangedKeys.set(`CNT:${cn}`, now);
            recentChangedKeys.set(`SLOT:${blk}-${String(c.bay || '01').padStart(2, '0')}-${String(c.row || '01').padStart(2, '0')}-${parseInt(c.tier || '1', 10) || 1}`, now);
            recentChangedKeys.set(`ZONE:${c.status === 'on_rail' ? 'RAIL' : (c.status === 'in_transit' ? 'GATE' : blk)}`, now);

            if (c.status === 'on_rail') {
                const r3d = svgTo3D(600, 625);
                spawn3DPulseRing(r3d.x, r3d.z, 0x6366f1);
                diffSummaries.push(`${cn} dimuat ke Gerbong Rel KA`);
            } else if (c.status === 'in_transit') {
                const g3d = svgTo3D(735, 30);
                spawn3DPulseRing(g3d.x, g3d.z, 0xf97316);
                diffSummaries.push(`${cn} masuk koridor Gate-In`);
            } else {
                const bm = blockSvgMap[blk] || blockSvgMap['A'];
                const bayNum = Math.max(1, parseInt(c.bay || '1', 10) || 1);
                const rowNum = Math.max(1, parseInt(c.row || '1', 10) || 1);
                const tierNum = Math.max(1, parseInt(c.tier || '1', 10) || 1);
                if (!activeRailTransferContainers.has(cn) && typeof enqueueTwinYardRtgJob === 'function' && ['A', 'B', 'C', 'D'].includes(blk)) {
                    const prevData = (prevLiveSnapshotMap && prevLiveSnapshotMap.containers && prevLiveSnapshotMap.containers[cn])
                        ? prevLiveSnapshotMap.containers[cn].data : null;
                    const sameBlockMove = prevData && String(prevData.block || '').toUpperCase() === blk
                        && (String(prevData.bay || '') !== String(c.bay || '') || String(prevData.row || '') !== String(c.row || '') || String(prevData.tier || '') !== String(c.tier || ''));
                    enqueueTwinYardRtgJob({
                        block: blk,
                        mode: sameBlockMove ? 'RELOCATE' : 'DROP_STACK',
                        fromBay: sameBlockMove ? (parseInt(prevData.bay || '1', 10) || 1) : bayNum,
                        fromRow: sameBlockMove ? (parseInt(prevData.row || '1', 10) || 1) : rowNum,
                        fromTier: sameBlockMove ? (parseInt(prevData.tier || '1', 10) || 1) : tierNum,
                        bay: bayNum,
                        row: rowNum,
                        tier: tierNum,
                        containerNo: cn
                    });
                } else if (!activeRailTransferContainers.has(cn)) {
                    const p3d = svgTo3D(bm.x, bm.y);
                    spawn3DPulseRing(p3d.x, p3d.z, 0x10b981);
                    if (bm.eq && window.twinMotionController) {
                        const ap = TwinMotionEngine.resolveApronTargetForBlock(blk, bayNum);
                        const slotSvgX = bm.x + (((bayNum - 1) % 3) - 1) * 44;
                        window.twinMotionController.triggerEquipmentWorkCycle(bm.eq, {
                            nodeId: ap.nodeId,
                            lookAtSvg: { x: slotSvgX, y: bm.y },
                            tier: tierNum,
                            hasBox: true,
                            pulseWorld: p3d,
                            pulseColor: 0x10b981,
                            labelId: KEY_TO_EQUIP_ID[bm.eq] || bm.eq.toUpperCase(),
                            statusLabel: `STACK ${blk}-${bayNum}`,
                            doneLabel: `SELESAI ${blk}-${bayNum}`
                        });
                    } else if (bm.eq && sprites[bm.eq]) {
                        sprites[bm.eq].targetX = bm.x + (((bayNum - 1) % 3) - 1) * 28;
                        sprites[bm.eq].targetY = bm.y - 36;
                        sprites[bm.eq].isActiveJob = true;
                    }
                }
                diffSummaries.push(`${cn} ➔ Blok ${blk}-${c.bay}-${c.row}-T${c.tier}`);
            }
        }
    });

    // Check containers that exited (Gate-Out)
    Object.keys(prevLiveSnapshotMap.containers).forEach(cn => {
        if (!nextSnap.containers[cn]) {
            const oldC = prevLiveSnapshotMap.containers[cn].data;
            recentChangedKeys.set(`ZONE:GATE`, now);
            if (oldC && oldC.block) {
                const oldBlk = String(oldC.block).toUpperCase();
                recentChangedKeys.set(`ZONE:${oldBlk}`, now);
                if (typeof enqueueTwinYardRtgJob === 'function' && ['A', 'B', 'C', 'D'].includes(oldBlk)) {
                    enqueueTwinYardRtgJob({
                        block: oldBlk,
                        mode: 'PICK_OUT',
                        bay: Math.max(1, parseInt(oldC.bay || '1', 10) || 1),
                        row: Math.max(1, parseInt(oldC.row || '1', 10) || 1),
                        tier: Math.max(1, parseInt(oldC.tier || '1', 10) || 1),
                        containerNo: cn
                    });
                }
            }
            const out3d = svgTo3D(938, -40);
            spawn3DPulseRing(out3d.x, out3d.z, 0x22c55e);
            diffSummaries.push(`${cn} rilis keluar melalui Gate-Out`);
        }
    });

    // 2. Check CFS Pallets (Putaway / Dispatch)
    Object.keys(nextSnap.pallets).forEach(pk => {
        const cur = nextSnap.pallets[pk];
        const prev = prevLiveSnapshotMap.pallets[pk];
        if (!prev || prev.sig !== cur.sig) {
            const pl = cur.data;
            recentChangedKeys.set(`PAL:${pk}`, now);
            recentChangedKeys.set(`RACK:${String(pl.rack_location || '').toUpperCase()}`, now);
            recentChangedKeys.set(`ZONE:CFS`, now);
            const cfs3d = svgTo3D(103, 308);
            spawn3DPulseRing(cfs3d.x, cfs3d.z, 0x10b981);
            if (window.twinMotionController) {
                const isDispatch = (pl.status === 'DISPATCHED');
                const destNode = isDispatch ? 'CFS_DOOR_3' : 'CFS_RACK_MID';
                const flKey = isDispatch ? 'fl01' : 'fl04';
                window.twinMotionController.triggerEquipmentWorkCycle(flKey, {
                    nodeId: destNode,
                    faceHeading: isDispatch ? 0 : Math.PI,
                    mode: isDispatch ? 'CFS_PICK' : 'CFS_PALLET',
                    pulseWorld: cfs3d,
                    pulseColor: 0x10b981,
                    labelId: KEY_TO_EQUIP_ID[flKey] || 'FL-04',
                    statusLabel: isDispatch ? 'AMBIL PALET LCL' : 'PUTAWAY LCL',
                    doneLabel: 'SIAGA GUDANG LCL'
                });
            } else if (sprites.fl04) {
                sprites.fl04.targetX = 94;
                sprites.fl04.targetY = 290 + (Math.random() * 60);
                sprites.fl04.isActiveJob = true;
            }
            diffSummaries.push(`Palet ${pl.pallet_code || pk.slice(-6)} ➔ ${pl.status === 'DISPATCHED' ? 'KELUAR GUDANG' : (pl.rack_location || 'Rak CFS')}`);
        }
    });

    // 3. Check Gate Lanes
    Object.keys(nextSnap.lanes).forEach(code => {
        if (prevLiveSnapshotMap.lanes[code] !== nextSnap.lanes[code]) {
            recentChangedKeys.set(`LANE:${code}`, now);
            recentChangedKeys.set(`ZONE:GATE`, now);
            const lm = TWIN_GATE_LANE_MAP[code];
            if (lm) {
                const l3d = svgTo3D(lm.svg_x, lm.svg_y);
                spawn3DPulseRing(l3d.x, l3d.z, 0x38bdf8);
            }
        }
    });

    prevLiveSnapshotMap = nextSnap;
    return diffSummaries;
}

function updateConnectionStatus(online, text) {
    const badge = document.getElementById('twinConnectionBadge');
    const label = document.getElementById('twinConnectionText');
    if (!badge || !label) return;

    if (online) {
        badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-700 border border-emerald-200';
        label.textContent = text || 'SSE Stream Live';
    } else {
        badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-red-100 text-red-700 border border-red-200';
        label.textContent = text || 'Offline';
    }
}

// =========================================================================
// 7. SINKRONISASI STATE 3 ALIRAN & PICU GERAKAN 3D SAAT DATA BERUBAH
// =========================================================================
function applyTwinStateUpdate(state, isInitial = false) {
    if (!state || !state.physical) return;
    currentTwinState = state;
    if (state.system && state.system.db_signature) {
        lastKnownDbSignature = state.system.db_signature;
    }

    if (typeof processRecentRailTransfers === 'function') {
        processRecentRailTransfers(state, isInitial);
    }

    const liveDiffs = detectAndAnimateLiveDiffs(state, isInitial);

    const latestEv = (state.information && state.information.recent_events && state.information.recent_events[0])
        ? state.information.recent_events[0]
        : null;
    const latestEvKey = latestEv ? `${latestEv.id}_${latestEv.event_type}_${latestEv.created_at}` : null;
    const isNewEventArrived = (!isInitial && latestEvKey && latestEvKey !== previousEventId);
    if (latestEvKey) previousEventId = latestEvKey;

    if (isNewEventArrived && latestEv) {
        triggerEventVisualFeedback(latestEv);
    } else if (!isInitial && liveDiffs.length > 0) {
        triggerEventVisualFeedback({
            event_type: 'LIVE_DB_SYNC',
            notes: liveDiffs[0] + (liveDiffs.length > 1 ? ` (+${liveDiffs.length - 1} perubahan)` : '')
        });
    }

    // --- ALIRAN 1: FISIK (3D WebGL & Multi-Lane Gate Plaza 6 IN + 4 OUT) ---
    // A. Update 10 Palang Barrier Independen, Lampu LED, & Laser OCR per Lajur
    const gateObj = (state.physical && state.physical.gate) ? state.physical.gate : {};
    const lanesMap = gateObj.lanes || {};
    const activeInLanes = Array.isArray(gateObj.active_inbound_lanes) ? gateObj.active_inbound_lanes : [];
    const activeOutLanes = Array.isArray(gateObj.active_outbound_lanes) ? gateObj.active_outbound_lanes : [];

    TWIN_GATE_LANES.forEach(laneMeta => {
        const code = laneMeta.code;
        const lState = lanesMap[code] || {};
        const isOpen = (lState.barrier === 'OPEN');
        const pivot = gateBarrierPivots[code];
        if (pivot) {
            const targetRot = isOpen ? (Math.PI / 2.2) : 0;
            if (typeof TWEEN !== 'undefined') {
                new TWEEN.Tween(pivot.rotation).to({ z: targetRot }, 580).start();
            } else {
                pivot.rotation.z = targetRot;
            }
        }
        const ledMat = gateLaneLedMaterials[code];
        if (ledMat) {
            ledMat.color.setHex(isOpen ? 0x22c55e : (laneMeta.direction === 'IN' ? 0x0ea5e9 : 0xf97316));
        }
        const laser = gateOcrLaserMeshes[code];
        if (laser && laser.material) {
            laser.material.opacity = isOpen ? 0.55 : 0.0;
        }
    });

    renderTwinGateLanePills(lanesMap);

    // B. Posisi Truk Utama + Konvoi Multi-Truk Lajur Gerbang (Persisten & Mengikuti Road Graph)
    const trucksArr = Array.isArray(state.physical.trucks) ? state.physical.trucks : [];
    const truck = trucksArr[0] || null;
    const outboundOpen = (gateObj.outbound_barrier === 'OPEN') || activeOutLanes.length > 0;

    if (window.twinMotionController) {
        window.twinMotionController.syncTruckFleet(state.physical, TWIN_GATE_LANE_MAP, twin3DUnits, sprites, isInitial);
    } else {
        if (truck) {
            if (twin3DUnits.truck) twin3DUnits.truck.group.visible = true;
            const assignedIn = TWIN_GATE_LANE_MAP[truck.gate_lane] || TWIN_GATE_LANES[0];

            if (truck.status === 'at_gate') {
                const isWaitOut = Boolean(truck.is_waiting_gate_out || /gate-?out|siap out|selesai/i.test(String(truck.destination || '')) || String(truck.gate_out_lane || '').trim() !== '');
                if (isWaitOut) {
                    const outLane = TWIN_GATE_LANE_MAP[truck.assigned_out_lane || truck.gate_out_lane] || TWIN_GATE_LANE_MAP['OUT-03'] || TWIN_GATE_LANE_MAP['OUT-01'];
                    sprites.truck.targetX = outLane.svg_x;
                    sprites.truck.targetY = -16;
                    if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = Boolean(truck.container_number);
                    const clrWaitLbl = truck.gate_out_ready
                ? `${outLane.code} • SIAP OUT ✓`
                : (truck.billing_paid === false ? `${outLane.code} • BELUM BAYAR` : `${outLane.code} • BELUM SETUJU`);
            updateLabelStatus('truck', truck.license_plate, clrWaitLbl);
                } else {
                    sprites.truck.targetX = assignedIn.svg_x;
                    sprites.truck.targetY = assignedIn.svg_y - 4;
                    if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = true;
                    updateLabelStatus('truck', truck.license_plate, `${assignedIn.code} (OCR/VGM)`);
                }
            } else if (truck.status === 'in_yard') {
                sprites.truck.targetX = 490;
                sprites.truck.targetY = 132;
                if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = true;
                updateLabelStatus('truck', truck.license_plate, `MENUJU CY (${assignedIn.code})`);
            } else if (truck.status === 'loading') {
                sprites.truck.targetX = 490;
                sprites.truck.targetY = 152;
                if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = false;
                updateLabelStatus('truck', truck.license_plate, 'KONTAINER DIANGKAT');
            } else {
                sprites.truck.targetX = assignedIn.svg_x;
                sprites.truck.targetY = assignedIn.svg_y - 54;
                updateLabelStatus('truck', truck.license_plate, `BUFFER ${assignedIn.code}`);
            }
        } else if (outboundOpen) {
            const outLane = TWIN_GATE_LANE_MAP[activeOutLanes[0] || 'OUT-01'] || TWIN_GATE_LANE_MAP['OUT-01'];
            sprites.truck.targetX = outLane.svg_x;
            sprites.truck.targetY = outLane.svg_y - 34;
            if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = true;
            updateLabelStatus('truck', 'ARMADA OUT', `${outLane.code} (SPPB OPEN)`);
        } else {
            sprites.truck.targetX = 658;
            sprites.truck.targetY = -98;
            if (twin3DUnits.truck) twin3DUnits.truck.cargoContainer.visible = true;
            updateLabelStatus('truck', 'B 9812 UIX', 'PRE-GATE (IN-01)');
        }

        render3DGateQueueTrucks(trucksArr.slice(1, 7), lanesMap);
    }

    // B. Update Posisi & Spreader/Mast Seluruh 15 Unit Alat Berat (RS-01..04, RTG-01..05, FL-01..04, CDP-TT-01..02)
    if (state.physical.equipment) {
        const railChoreoOwnsUnits = (typeof isTwinRailChoreographyActive === 'function') && isTwinRailChoreographyActive();
        const yardMetaMap = (typeof TWIN_YARD_RTG_META !== 'undefined') ? TWIN_YARD_RTG_META : null;
        Object.keys(EQUIP_ID_TO_KEY).forEach(eqId => {
            const key = EQUIP_ID_TO_KEY[eqId];
            const eqData = state.physical.equipment[eqId];
            if (!eqData || !sprites[key]) return;
            if (railChoreoOwnsUnits && (key === 'rtg01' || key === 'tt01' || key === 'tt02')) return;

            const prevX = sprites[key].targetX;
            const prevY = sprites[key].targetY;
            const newX = parseFloat(eqData.gps_x) || sprites[key].targetX;
            const newY = parseFloat(eqData.gps_y) || sprites[key].targetY;
            const yardMeta = yardMetaMap ? yardMetaMap[key] : null;

            if (yardMeta) {
                // Yard E-RTG gantry selalu terkunci pada lintasan rel Y blok; perpindahan Y diterjemahkan ke posisi trolley Z!
                sprites[key].targetX = Math.max(yardMeta.svgX - 58, Math.min(yardMeta.svgX + 58, newX));
                sprites[key].targetY = yardMeta.svgY;
            } else {
                sprites[key].targetX = newX;
                sprites[key].targetY = newY;
            }

            const hasContainer = Boolean(eqData.carried_container);
            const prevCarried = sprites[key].carried;
            sprites[key].carried = eqData.carried_container || null;
            sprites[key].isActiveJob = (eqData.status === 'operating' || eqData.status === 'loading' || hasContainer);

            const gpsMoved = Math.hypot(newX - prevX, newY - prevY) > 2.5;
            if (!isInitial && (gpsMoved || hasContainer !== Boolean(prevCarried))) {
                lastActiveEquipId = eqId;
            }

            if (yardMeta) {
                const stY = (typeof twinYardRtgState !== 'undefined') ? twinYardRtgState[key] : null;
                if (!isInitial && (gpsMoved || (eqData.status === 'operating' && stY && !stY.active && stY.queue.length === 0))) {
                    const targetTz = Math.max(-19.0, Math.min(19.0, (newY - yardMeta.svgY) * (215 / 760)));
                    enqueueTwinYardRtgJob({
                        block: yardMeta.block,
                        mode: 'MOVE_INSPECT',
                        targetSvgX: sprites[key].targetX,
                        targetTrolleyZ: targetTz,
                        containerNo: eqData.carried_container || '',
                        bay: 2,
                        row: 2,
                        tier: 1
                    });
                }
                if (stY && stY.active) return; // Sedang eksekusi koreografi slot presisi
                const stIdleLabel = hasContainer
                    ? `ANGKUT ${eqData.carried_container}`
                    : (stY && stY.lastDoneLabel ? stY.lastDoneLabel : 'STANDBY REL');
                updateLabelStatus(key, eqId, stIdleLabel);
                return;
            }

            const unit3D = twin3DUnits[key];
            if (unit3D && unit3D.carriedBox) {
                unit3D.carriedBox.visible = hasContainer;
            }

            if (window.twinMotionController) {
                const mv = window.twinMotionController.movers.get(key);
                if (mv) {
                    if (isInitial) {
                        const pInit = svgTo3D(sprites[key].targetX, sprites[key].targetY);
                        mv.setPositionWorld(pInit.x, pInit.z, sprites[key].heading || 0);
                    } else if (gpsMoved || hasContainer !== Boolean(prevCarried)) {
                        window.twinMotionController.triggerEquipmentWorkCycle(key, {
                            targetSvg: { x: newX, y: newY },
                            lookAtSvg: { x: newX, y: newY },
                            hasBox: hasContainer,
                            pulseWorld: svgTo3D(newX, newY),
                            pulseColor: 0x0ea5e9,
                            labelId: eqId,
                            statusLabel: hasContainer ? `ANGKUT ${eqData.carried_container}` : `MENUJU (${Math.round(newX)},${Math.round(newY)})`,
                            doneLabel: hasContainer ? `ANGKUT ${eqData.carried_container}` : 'STANDBY'
                        });
                    }
                }
            } else if (unit3D && unit3D.carriedBox && !isInitial && hasContainer !== Boolean(prevCarried) && typeof TWEEN !== 'undefined') {
                if (unit3D.boomPivot) {
                    new TWEEN.Tween(unit3D.boomPivot.rotation).to({ z: 0.14 }, 450).yoyo(true).repeat(1).start();
                } else if (unit3D.forkCarriage) {
                    new TWEEN.Tween(unit3D.forkCarriage.position).to({ y: 2.1 }, 420).yoyo(true).repeat(1).start();
                } else if (unit3D.trolley) {
                    new TWEEN.Tween(unit3D.trolley.position).to({ z: 3.8 }, 480).yoyo(true).repeat(1).start();
                }
            }

            const activeWork = window.twinMotionController && window.twinMotionController.equipJobs.has(key);
            if (!activeWork) {
                const statusLabel = hasContainer
                    ? `ANGKUT ${eqData.carried_container}`
                    : (eqData.status === 'operating' ? `AKTIF (${Math.round(newX)},${Math.round(newY)})` : 'STANDBY');
                updateLabelStatus(key, eqId, statusLabel);
            }

            if (eqId === 'RS-02') {
                const containerBox2D = document.getElementById('rs02Container');
                if (containerBox2D) containerBox2D.style.display = hasContainer ? 'block' : 'none';
            }
        });

        // Sinkronisasi status active work queue (tanpa memaksa getar loop palsu saat idle)
        const queues = state.physical.equipment_queues || {};
        Object.keys(queues).forEach(qKey => {
            const q = queues[qKey];
            const hasActive = (q.jobs || []).some(j => j.mode === 'ACTIVE');
            if (qKey === 'FL-CFS' && hasActive) {
                if (sprites.fl01) sprites.fl01.isActiveJob = true;
                if (sprites.fl03) sprites.fl03.isActiveJob = true;
            } else if (EQUIP_ID_TO_KEY[qKey]) {
                const k = EQUIP_ID_TO_KEY[qKey];
                if (sprites[k] && hasActive) sprites[k].isActiveJob = true;
            }
        });

        // Update Kartu Telemetri CAN-Bus Kanan dengan Unit MHE yang Paling Baru Aktif
        const focusEq = state.physical.equipment[lastActiveEquipId] || state.physical.equipment['RS-02'];
        if (focusEq) {
            const rsBadge = document.getElementById('rs02TelemetryBadge');
            const rsCoord = document.getElementById('rs02GpsCoordText');
            const rsSpread = document.getElementById('rs02SpreaderText');
            const hasC = Boolean(focusEq.carried_container);
            if (rsCoord) rsCoord.textContent = `${focusEq.id} • (X: ${Math.round(focusEq.gps_x)}, Y: ${Math.round(focusEq.gps_y)})`;
            if (rsSpread) {
                rsSpread.textContent = hasC ? `LOCKED (${focusEq.carried_container})` : 'UNLOCKED (Siaga)';
                rsSpread.className = hasC ? 'font-bold text-emerald-600' : 'font-bold text-slate-700';
            }
            if (rsBadge) {
                rsBadge.textContent = hasC ? `${focusEq.id} CARRYING` : (focusEq.status === 'operating' ? `${focusEq.id} OPERATING` : `${focusEq.id} STANDBY`);
            }
        }
    }

    // C. Render Boks Kontainer di Yard, In-Transit Trucks, On-Rail Wagons, CFS & TOS Right Console
    renderBlockSlots(state.physical.active_slots || []);
    render3DBlockSlots(state.physical.active_slots || []);
    render3DTransitAndRail(state.physical);
    renderCfsWarehouseState(
        state.physical.cfs_pallets || [],
        state.physical.cfs_summary || {},
        state.physical.cfs_containers || []
    );
    renderTosEquipmentQueues(state.physical.equipment_queues || {});
    renderTosBayPlan(state.physical);
    if (typeof activeZoneBlueprintState !== 'undefined' && activeZoneBlueprintState.isOpen) {
        renderActiveZoneBlueprint(!isInitial);
    }

    // D. Update Kartu Telemetri Gudang CFS & Palet LCL di Panel Kanan
    if (state.physical.cfs_summary) {
        const cfsSum = state.physical.cfs_summary;
        const jobBadge = document.getElementById('cfsActiveJobsBadge');
        const palText = document.getElementById('cfsPalletsInRackText');
        const wtText = document.getElementById('cfsTotalWeightCbmText');
        const rampText = document.getElementById('cfsActiveRampsText');

        if (jobBadge) jobBadge.textContent = `${cfsSum.active_jobs || 0} RAMPA AKTIF`;
        if (palText) palText.textContent = `${cfsSum.pallets_in_rack || 0} Siap Ambil (${cfsSum.pallets_dispatched || 0} Diambil)`;
        if (wtText) {
            wtText.textContent = `${Number(cfsSum.total_weight_kg || 0).toLocaleString('id-ID')} kg • ${Number(cfsSum.total_cbm || 0).toFixed(1)} CBM`;
        }
        if (rampText && cfsSum.ramps) {
            const busyRamps = Object.entries(cfsSum.ramps)
                .filter(([, r]) => r && r.status && r.status !== 'IDLE' && r.status !== 'STANDBY')
                .map(([rk, r]) => {
                    const mLbl = (r.job_type || r.status) === 'STRIPPING' ? 'BONGKAR' : 'AMBIL';
                    return `${rk}:${mLbl}${r.truck_plate ? ' (' + r.truck_plate + ')' : ''}`;
                });
            rampText.textContent = busyRamps.length > 0 ? busyRamps.join(' • ') : 'Rampa D1–D5 Siaga Truk Bongkar / Ambil LCL';
        }
    }

    // --- ALIRAN 2: INFORMASI (Information Telemetry Feed) ---
    const livePlate = document.getElementById('liveTruckPlate');
    const liveBox = document.getElementById('liveContainerNo');
    const liveWeight = document.getElementById('liveWeightKg');
    const ocrBadge = document.getElementById('ocrStatusBadge');
    if (truck) {
        if (livePlate) livePlate.textContent = truck.license_plate;
        if (liveBox) liveBox.textContent = truck.container_number || '-';
        if (liveWeight) {
            liveWeight.className = 'font-bold text-amber-600';
            liveWeight.textContent = truck.weight_gross > 0 ? Number(truck.weight_gross).toLocaleString('id-ID') + ' kg (VGM Valid)' : 'Menunggu Timbang';
        }
        if (ocrBadge && truck.gate_lane) {
            ocrBadge.innerHTML = `<i class="fa-solid fa-circle-check"></i> ${truck.gate_lane} AKTIF`;
        }
    } else {
        if (livePlate) livePlate.textContent = '-';
        if (liveBox) liveBox.textContent = '-';
        if (liveWeight) {
            liveWeight.className = 'font-bold text-slate-500';
            liveWeight.textContent = 'Belum ada truk aktif';
        }
        if (ocrBadge) {
            ocrBadge.innerHTML = '<i class="fa-solid fa-circle-check"></i> 10 LAJUR SIAGA';
        }
    }

    if (state.information && state.information.customs) {
        const cBadge = document.getElementById('ceisaStatusBadge');
        const cPct = document.getElementById('ceisaCompliancePct');
        if (cPct) cPct.textContent = state.information.customs.clearance_rate_pct + '% Clearance';
        if (cBadge) {
            if (state.information.customs.sppb_cleared > 0) {
                cBadge.className = 'px-2 py-0.5 rounded text-[10px] font-extrabold uppercase bg-emerald-100 text-emerald-700 border border-emerald-200';
                cBadge.textContent = 'SPPB CLEARED ✓';
            } else {
                cBadge.className = 'px-2 py-0.5 rounded text-[10px] font-extrabold uppercase bg-amber-100 text-amber-700 border border-amber-200';
                cBadge.textContent = 'AWAITING CUSTOMS';
            }
        }
    }

    if (state.information && state.information.reefer) {
        const rTemp = document.getElementById('reeferTempDisplay');
        if (rTemp) rTemp.textContent = state.information.reefer.avg_temp_celsius + ' °C';
    }

    // --- ALIRAN 3: FINANSIAL (Accruals & Billing Ledger) ---
    if (state.financial) {
        const newRev = parseFloat(state.financial.total_revenue_accrued_idr || 0);
        if (!isInitial && newRev > previousRevenue) {
            const diff = newRev - previousRevenue;
            spawnTwinFloatingToast(`+Rp ${diff.toLocaleString('id-ID')}`, 'Akrual Tarif Otomatis', 'amber');
        }
        previousRevenue = newRev;

        const finTotal = document.getElementById('financialTotalRevenue');
        const finWeigh = document.getElementById('finWeighFee');
        const finLoLo = document.getElementById('finLoLoFee');
        const finStorage = document.getElementById('finStorageFee');
        const finReefer = document.getElementById('finReeferFee');
        const finCfs = document.getElementById('finCfsFee');
        const setPct = document.getElementById('settlementPctDisplay');
        const setBar = document.getElementById('settlementBar');
        const paidDisp = document.getElementById('paidAmountDisplay');
        const pendDisp = document.getElementById('pendingAmountDisplay');

        if (finTotal) finTotal.textContent = 'Rp ' + Number(state.financial.total_revenue_accrued_idr).toLocaleString('id-ID');
        if (finWeigh) finWeigh.textContent = 'Rp ' + Number(state.financial.weighbridge_fee_idr).toLocaleString('id-ID');
        if (finLoLo) finLoLo.textContent = 'Rp ' + Number(state.financial.liftoff_fee_idr).toLocaleString('id-ID');
        if (finStorage) finStorage.textContent = 'Rp ' + Number(state.financial.storage_dwell_fee_idr).toLocaleString('id-ID');
        if (finReefer) finReefer.textContent = 'Rp ' + Number(state.financial.reefer_power_fee_idr).toLocaleString('id-ID');
        if (finCfs && state.financial.cfs_fee_idr !== undefined) {
            finCfs.textContent = 'Rp ' + Number(state.financial.cfs_fee_idr).toLocaleString('id-ID');
        }

        const pct = state.financial.settlement_ratio_pct || 95.0;
        if (setPct) setPct.textContent = pct + '% Lunas';
        if (setBar) setBar.style.width = pct + '%';
        if (paidDisp) paidDisp.textContent = 'Rp ' + Number(state.financial.paid_amount_idr).toLocaleString('id-ID');
        if (pendDisp) pendDisp.textContent = 'Rp ' + Number(state.financial.pending_amount_idr).toLocaleString('id-ID');
    }

    if (state.information && state.information.recent_events) {
        renderEventTicker(state.information.recent_events);
    }
}

function updateLabelStatus(key, title, sub) {
    const tEl = document.getElementById(`lblTitle-${key}`);
    const sEl = document.getElementById(`lblSub-${key}`);
    if (tEl) tEl.textContent = title;
    if (sEl) {
        sEl.textContent = sub;
        if (isTwinLabelSubIdle(sub)) {
            sEl.classList.add('hidden');
        } else {
            sEl.classList.remove('hidden');
        }
    }
}

function triggerEventVisualFeedback(ev) {
    const actionText = document.getElementById('webglActiveActionText');
    const motionBadge = document.getElementById('twinMotionStateBadge');
    const motionText = document.getElementById('twinMotionStateText');

    const desc = `${ev.event_type}: ${ev.notes || ev.container_number || ''}`;
    if (actionText) actionText.textContent = desc;

    if (!window.twinMotionController && motionBadge && motionText) {
        motionBadge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-amber-100 text-amber-800 border border-amber-300';
        motionText.textContent = `Data Masuk: ${ev.event_type}`;
        setTimeout(() => {
            motionBadge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-slate-100 text-slate-600 border border-slate-200';
            motionText.textContent = 'Standby';
        }, 3200);
    }

    spawnTwinFloatingToast(ev.event_type, ev.notes || 'Sinkronisasi 3D Selesai', 'cyan');
}

function spawnTwinFloatingToast(title, subtitle, theme = 'cyan') {
    const container = document.getElementById('twinFloatingToasts');
    if (!container) return;
    const toast = document.createElement('div');
    const bgClass = theme === 'amber'
        ? 'bg-amber-500/95 text-slate-950 border-amber-300'
        : 'bg-slate-900/95 text-cyan-300 border-cyan-500/50';
    toast.className = `twin-toast-anim px-3.5 py-2 rounded-xl border shadow-xl font-mono text-xs flex items-center gap-2.5 backdrop-blur-md ${bgClass}`;
    toast.innerHTML = `
        <i class="fa-solid ${theme === 'amber' ? 'fa-coins text-slate-900' : 'fa-bolt text-cyan-400'}"></i>
        <div>
            <div class="font-extrabold text-[11px] leading-tight">${title}</div>
            <div class="text-[9.5px] opacity-85 truncate max-w-[220px]">${subtitle}</div>
        </div>
    `;
    container.appendChild(toast);
    setTimeout(() => { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 2900);
}

// =========================================================================
// 8. LOOP ANIMASI 60 FPS (EVENT-DRIVEN KINEMATICS — DIAM SAAT IDLE)
// =========================================================================
const SPRITE_DOM_MAP = {
    truck: 'spriteTruck',
    rs01: 'spriteRS01', rs02: 'spriteRS02', rs03: 'spriteRS03', rs04: 'spriteRS04',
    rtg01: 'spriteRTG01', rtg02: 'spriteRTG02', rtg03: 'spriteRTG03', rtg04: 'spriteRTG04', rtg05: 'spriteRTG05',
    fl01: 'spriteFL01', fl02: 'spriteFL02', fl03: 'spriteFL03', fl04: 'spriteFL04',
    tt01: 'spriteTT01', tt02: 'spriteTT02'
};

let twinRailPulseMark = -1;

function sampleTwinRoadPath(pts, progress) {
    if (typeof TwinMotionEngine !== 'undefined' && typeof TwinMotionEngine.sampleSmoothPolyline === 'function') {
        return TwinMotionEngine.sampleSmoothPolyline(pts, progress, 5.8);
    }
    const p = Math.max(0, Math.min(1, progress));
    if (pts.length < 2) return { x: pts[0]?.x || 0, y: pts[0]?.y || 0, heading: 0 };
    let total = 0;
    const segs = [];
    for (let i = 0; i < pts.length - 1; i++) {
        const dx = pts[i + 1].x - pts[i].x;
        const dy = pts[i + 1].y - pts[i].y;
        const len = Math.hypot(dx, dy);
        segs.push({ len, dx, dy, x0: pts[i].x, y0: pts[i].y });
        total += len;
    }
    if (total <= 0.001) return { x: pts[0].x, y: pts[0].y, heading: 0 };
    let dist = p * total;
    for (let i = 0; i < segs.length; i++) {
        const s = segs[i];
        if (dist <= s.len || i === segs.length - 1) {
            const frac = s.len > 0 ? Math.min(1, dist / s.len) : 0;
            return {
                x: s.x0 + s.dx * frac,
                y: s.y0 + s.dy * frac,
                heading: -Math.atan2(s.dy, s.dx)
            };
        }
        dist -= s.len;
    }
    const last = segs[segs.length - 1];
    return { x: pts[pts.length - 1].x, y: pts[pts.length - 1].y, heading: -Math.atan2(last.dy, last.dx) };
}

let twinRailBatch = { sig: '', jobs: [], startMs: null, completed: false, jobSec: 12.0 };
let twinRailDoneToastShown = false;
let twinRailYardPulseMark = -1;
let twinRailYardDispatchMark = -1;
let twinRailLoadDispatchMark = -1;

// =========================================================================
// YARD E-RTG PRECISION SLOT CHOREOGRAPHY ENGINE (RTG-02..RTG-05 BLOK A-D)
// Gerakan identik dengan RTG-01 Rail: Gantry melaju pada rel X menuju Bay,
// trolley bergeser presisi ke Row tujuan / apron truk, lalu spreader & kabel turun.
// =========================================================================
const TWIN_YARD_RTG_META = {
    rtg02: { eqId: 'RTG-02', block: 'A', svgX: 270, svgY: 250, truckLocalZ:  18.6, colorHex: 0x0284c7 },
    rtg03: { eqId: 'RTG-03', block: 'B', svgX: 490, svgY: 250, truckLocalZ:  18.6, colorHex: 0x0ea5e9 },
    rtg04: { eqId: 'RTG-04', block: 'C', svgX: 270, svgY: 470, truckLocalZ: -18.6, colorHex: 0x8b5cf6 },
    rtg05: { eqId: 'RTG-05', block: 'D', svgX: 490, svgY: 470, truckLocalZ: -18.6, colorHex: 0x6366f1 }
};
const TWIN_BLOCK_TO_RTG_KEY = { A: 'rtg02', B: 'rtg03', C: 'rtg04', D: 'rtg05' };
const twinYardRtgState = {
    rtg02: { queue: [], active: null, trolleyZ: 0, hoistY: -2.4, lastDoneLabel: '' },
    rtg03: { queue: [], active: null, trolleyZ: 0, hoistY: -2.4, lastDoneLabel: '' },
    rtg04: { queue: [], active: null, trolleyZ: 0, hoistY: -2.4, lastDoneLabel: '' },
    rtg05: { queue: [], active: null, trolleyZ: 0, hoistY: -2.4, lastDoneLabel: '' }
};

function computeYardSlotTarget(block, bay, row, tier) {
    const blk = String(block || 'A').toUpperCase();
    const key = TWIN_BLOCK_TO_RTG_KEY[blk] || 'rtg02';
    const meta = TWIN_YARD_RTG_META[key];
    const bNum = Math.max(1, parseInt(bay, 10) || 1);
    const rNum = Math.max(1, parseInt(row, 10) || 1);
    const tNum = Math.max(1, Math.min(4, parseInt(tier, 10) || 1));
    const colIdx = (bNum - 1) % 3;
    const rowIdx = (rNum - 1) % 4;
    const offsetX = (colIdx - 1) * 14.5;
    const offsetZ = (rowIdx - 1.5) * 9.5;
    const center3D = svgTo3D(meta.svgX, meta.svgY);
    const slotWorldY = 1.48 + (tNum - 1) * 2.68;
    const stackHoistY = Math.max(-13.25, (slotWorldY + 1.50) - 16.0);
    return {
        key,
        meta,
        colIdx,
        rowIdx,
        bayNum: bNum,
        rowNum: rNum,
        tierNum: tNum,
        svgX: meta.svgX + offsetX * (1200 / 340),
        svgY: meta.svgY,
        worldX: center3D.x + offsetX,
        worldZ: center3D.z + offsetZ,
        stackLocalZ: offsetZ,
        truckLocalZ: meta.truckLocalZ,
        stackHoistY,
        truckHoistY: -12.1,
        code: `${blk}-0${colIdx + 1}-0${rowIdx + 1}-T${tNum}`
    };
}

function enqueueTwinYardRtgJob(opts = {}) {
    const blk = String(opts.block || 'A').toUpperCase();
    const key = TWIN_BLOCK_TO_RTG_KEY[blk];
    if (!key || !twinYardRtgState[key]) return;
    const st = twinYardRtgState[key];
    const meta = TWIN_YARD_RTG_META[key];
    const mode = String(opts.mode || 'DROP_STACK').toUpperCase();
    const toTarget = computeYardSlotTarget(blk, opts.bay || 1, opts.row || 1, opts.tier || 1);
    const fromTarget = (mode === 'RELOCATE')
        ? computeYardSlotTarget(blk, opts.fromBay || opts.bay || 1, opts.fromRow || opts.row || 1, opts.fromTier || opts.tier || 1)
        : toTarget;

    const job = {
        mode,
        containerNo: opts.containerNo || '',
        toTarget,
        fromTarget,
        targetSvgX: (typeof opts.targetSvgX === 'number') ? opts.targetSvgX : toTarget.svgX,
        targetTrolleyZ: (typeof opts.targetTrolleyZ === 'number') ? opts.targetTrolleyZ : toTarget.stackLocalZ,
        colorHex: opts.colorHex || meta.colorHex,
        durationSec: opts.durationSec || (mode === 'MOVE_INSPECT' ? 4.2 : (mode === 'RELOCATE' ? 8.2 : 6.4)),
        waitTruckRatio: opts.waitTruckRatio || 0,
        startMs: null,
        pulseDone: false,
        pickDone: false,
        onPicked: (typeof opts.onPicked === 'function') ? opts.onPicked : null,
        onLanded: (typeof opts.onLanded === 'function') ? opts.onLanded : null
    };

    if (opts.immediate) {
        st.active = job;
        st.active.startMs = performance.now();
        st.queue = [];
        return;
    }
    if (st.queue.length >= 6) st.queue.shift();
    st.queue.push(job);
}

function updateTwinYardRtgChoreography(dt = 0.016) {
    const stepDt = Math.min(0.05, Math.max(0.001, dt || 0.016));
    let yardRtgActiveCount = 0;
    const keys = Object.keys(TWIN_YARD_RTG_META);
    for (let i = 0; i < keys.length; i++) {
        const key = keys[i];
        const meta = TWIN_YARD_RTG_META[key];
        const st = twinYardRtgState[key];
        const sp = sprites[key];
        const u3d = twin3DUnits[key];
        if (!sp || !u3d || !u3d.group || !st) continue;

        if (!st.active && st.queue.length > 0) {
            st.active = st.queue.shift();
            st.active.startMs = performance.now();
        }

        let targetSvgX = sp.targetX || meta.svgX;
        let targetTz = st.trolleyZ || 0;
        let targetHy = -2.4;
        let hasBox = false;
        let statusTxt = st.lastDoneLabel || 'STANDBY REL';
        let gantryRate = 5.5;
        let activeMoving = false;

        const job = st.active;
        if (job) {
            yardRtgActiveCount++;
            const dur = job.durationSec || 6.4;
            let elapsedSec = (performance.now() - job.startMs) / 1000.0;
            let u = Math.min(1.0, Math.max(0.0, elapsedSec / dur));
            const tSlot = job.toTarget;
            const fSlot = job.fromTarget || tSlot;
            activeMoving = true;

            if (job.mode === 'DROP_STACK') {
                const waitR = job.waitTruckRatio || 0;
                const p1End = Math.max(0.24, waitR); // fase 1: posisikan gantry & trolley di apron truk
                const p2End = p1End + 0.22;          // fase 2: turun ambil dari sasis truk
                const p3End = p2End + 0.22;          // fase 3: geser trolley ke Row slot target
                const p4End = 0.93;                  // fase 4: turun tumpuk tepat ke Bay/Row/Tier

                // Handshake nyata: jika truk masih dalam perjalanan ke blok ini, tahan sejenak di apron
                if (!waitR && u >= p1End && !job.pickDone && window.twinMotionController) {
                    const pTruck = currentTwinState && currentTwinState.physical && currentTwinState.physical.trucks && currentTwinState.physical.trucks[0];
                    const mvTruck = window.twinMotionController.movers.get('truck');
                    const sameTargetBlock = pTruck && String(pTruck.target_block || '').toUpperCase() === meta.block;
                    if (sameTargetBlock && mvTruck && mvTruck.isMoving) {
                        if (!job._truckHoldStart) job._truckHoldStart = performance.now();
                        if ((performance.now() - job._truckHoldStart) < 4200) {
                            job.startMs = performance.now() - (p1End - 0.005) * dur * 1000;
                            u = p1End - 0.005;
                        }
                    }
                }

                targetSvgX = tSlot.svgX;
                gantryRate = 7.8;
                if (u < p1End) {
                    targetTz = tSlot.truckLocalZ;
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `KE BAY 0${tSlot.colIdx + 1} (APRON)`;
                } else if (u < p2End) {
                    const k = (u - p1End) / (p2End - p1End);
                    targetTz = tSlot.truckLocalZ;
                    targetHy = k < 0.58 ? (-2.4 + (tSlot.truckHoistY + 2.4) * (k / 0.58)) : (tSlot.truckHoistY + (-2.4 - tSlot.truckHoistY) * ((k - 0.58) / 0.42));
                    hasBox = k >= 0.58;
                    if (hasBox && !job.pickDone) {
                        job.pickDone = true;
                        if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer && !waitR) {
                            twin3DUnits.truck.cargoContainer.visible = false;
                        }
                        if (job.onPicked) job.onPicked(job);
                    }
                    statusTxt = `ANGKAT -> BAY 0${tSlot.colIdx + 1}`;
                } else if (u < p3End) {
                    const k = (u - p2End) / (p3End - p2End);
                    targetTz = tSlot.truckLocalZ + (tSlot.stackLocalZ - tSlot.truckLocalZ) * k;
                    targetHy = -2.4;
                    hasBox = true;
                    statusTxt = `TROLI -> ROW 0${tSlot.rowIdx + 1}`;
                } else if (u < p4End) {
                    const k = (u - p3End) / (p4End - p3End);
                    targetTz = tSlot.stackLocalZ;
                    targetHy = k < 0.60
                        ? (-2.4 + (tSlot.stackHoistY + 2.4) * (k / 0.60))
                        : (tSlot.stackHoistY + (-2.4 - tSlot.stackHoistY) * ((k - 0.60) / 0.40));
                    hasBox = k < 0.60;
                    statusTxt = `TUMPUK ${tSlot.code}`;
                    if (k >= 0.60 && !job.pulseDone) {
                        job.pulseDone = true;
                        spawn3DPulseRing(tSlot.worldX, tSlot.worldZ, job.colorHex);
                        if (job.onLanded) job.onLanded(job);
                    }
                } else {
                    const k = (u - p4End) / (1.0 - p4End);
                    targetTz = tSlot.stackLocalZ * (1.0 - 0.45 * k);
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `SLOT ${tSlot.code} ✓`;
                }
            } else if (job.mode === 'PICK_OUT') {
                targetSvgX = tSlot.svgX;
                gantryRate = 7.8;
                if (u < 0.22) {
                    targetTz = tSlot.stackLocalZ;
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `KE ${tSlot.code}`;
                } else if (u < 0.44) {
                    const k = (u - 0.22) / 0.22;
                    targetTz = tSlot.stackLocalZ;
                    targetHy = k < 0.58
                        ? (-2.4 + (tSlot.stackHoistY + 2.4) * (k / 0.58))
                        : (tSlot.stackHoistY + (-2.4 - tSlot.stackHoistY) * ((k - 0.58) / 0.42));
                    hasBox = k >= 0.58;
                    statusTxt = `AMBIL ${tSlot.code}`;
                } else if (u < 0.68) {
                    const k = (u - 0.44) / 0.24;
                    targetTz = tSlot.stackLocalZ + (tSlot.truckLocalZ - tSlot.stackLocalZ) * k;
                    targetHy = -2.4;
                    hasBox = true;
                    statusTxt = `GESER -> APRON TRUK`;
                } else if (u < 0.92) {
                    const k = (u - 0.68) / 0.24;
                    targetTz = tSlot.truckLocalZ;
                    targetHy = k < 0.60
                        ? (-2.4 + (tSlot.truckHoistY + 2.4) * (k / 0.60))
                        : (tSlot.truckHoistY + (-2.4 - tSlot.truckHoistY) * ((k - 0.60) / 0.40));
                    hasBox = k < 0.60;
                    statusTxt = `LIFT-ON TRUK ✓`;
                    if (k >= 0.60 && !job.pulseDone) {
                        job.pulseDone = true;
                        const apPos = svgTo3D(tSlot.svgX, meta.svgY + tSlot.truckLocalZ * (760 / 215));
                        spawn3DPulseRing(apPos.x, apPos.z, 0x22c55e);
                        if (job.onLanded) job.onLanded(job);
                    }
                } else {
                    targetTz = tSlot.truckLocalZ * (1.0 - (u - 0.92) / 0.08 * 0.5);
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `LIFT-ON SELESAI ✓`;
                }
            } else if (job.mode === 'RELOCATE') {
                gantryRate = 7.8;
                if (u < 0.18) {
                    targetSvgX = fSlot.svgX;
                    targetTz = fSlot.stackLocalZ;
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `KE ASAL ${fSlot.code}`;
                } else if (u < 0.38) {
                    const k = (u - 0.18) / 0.20;
                    targetSvgX = fSlot.svgX;
                    targetTz = fSlot.stackLocalZ;
                    targetHy = k < 0.55
                        ? (-2.4 + (fSlot.stackHoistY + 2.4) * (k / 0.55))
                        : (fSlot.stackHoistY + (-2.4 - fSlot.stackHoistY) * ((k - 0.55) / 0.45));
                    hasBox = k >= 0.55;
                    statusTxt = `ANGKAT ${fSlot.code}`;
                } else if (u < 0.64) {
                    const k = (u - 0.38) / 0.26;
                    targetSvgX = fSlot.svgX + (tSlot.svgX - fSlot.svgX) * k;
                    targetTz = fSlot.stackLocalZ + (tSlot.stackLocalZ - fSlot.stackLocalZ) * k;
                    targetHy = -2.4;
                    hasBox = true;
                    statusTxt = `GESER -> ${tSlot.code}`;
                } else if (u < 0.92) {
                    const k = (u - 0.64) / 0.28;
                    targetSvgX = tSlot.svgX;
                    targetTz = tSlot.stackLocalZ;
                    targetHy = k < 0.60
                        ? (-2.4 + (tSlot.stackHoistY + 2.4) * (k / 0.60))
                        : (tSlot.stackHoistY + (-2.4 - tSlot.stackHoistY) * ((k - 0.60) / 0.40));
                    hasBox = k < 0.60;
                    statusTxt = `RELOC -> ${tSlot.code}`;
                    if (k >= 0.60 && !job.pulseDone) {
                        job.pulseDone = true;
                        spawn3DPulseRing(tSlot.worldX, tSlot.worldZ, job.colorHex);
                        if (job.onLanded) job.onLanded(job);
                    }
                } else {
                    targetSvgX = tSlot.svgX;
                    targetTz = tSlot.stackLocalZ * 0.6;
                    targetHy = -2.4;
                    hasBox = false;
                    statusTxt = `RELOC ${tSlot.code} ✓`;
                }
            } else {
                // MOVE_INSPECT
                targetSvgX = job.targetSvgX;
                targetTz = job.targetTrolleyZ;
                if (u < 0.60) {
                    targetHy = -2.4;
                    statusTxt = `POSISI REL X:${Math.round(targetSvgX)}`;
                } else {
                    const k = (u - 0.60) / 0.40;
                    targetHy = -2.4 - Math.sin(k * Math.PI) * 3.8;
                    statusTxt = `SIAP OPERASI REL`;
                }
            }

            if (u >= 1.0) {
                st.lastDoneLabel = statusTxt;
                st.active = null;
            }
        }

        // Gantry hanya bergerak sepanjang sumbu rel X blok (frame-rate independent dt smoothing)
        const gantryLerp = 1 - Math.exp(-gantryRate * stepDt);
        const railSnapLerp = 1 - Math.exp(-10.0 * stepDt);
        const trolleyLerp = 1 - Math.exp(-10.0 * stepDt);
        const hoistLerp = 1 - Math.exp(-12.0 * stepDt);

        sp.targetX = targetSvgX;
        sp.targetY = meta.svgY;
        const dx = targetSvgX - sp.currentX;
        const dy = meta.svgY - sp.currentY;
        if (Math.abs(dx) > 0.20) sp.currentX += dx * gantryLerp;
        else sp.currentX = targetSvgX;
        if (Math.abs(dy) > 0.20) sp.currentY += dy * railSnapLerp;
        else sp.currentY = meta.svgY;

        sp.isMoving = activeMoving || Math.abs(dx) > 0.5;
        const p3d = svgTo3D(sp.currentX, sp.currentY);
        u3d.group.position.set(p3d.x, 0, p3d.z);

        // Smooth trolley & hoist update + skala kabel Wire Rope
        if (u3d.trolley) {
            u3d.trolley.position.z += (targetTz - u3d.trolley.position.z) * trolleyLerp;
            st.trolleyZ = u3d.trolley.position.z;
        }
        if (u3d.spreaderRig) {
            u3d.spreaderRig.position.y += (targetHy - u3d.spreaderRig.position.y) * hoistLerp;
            st.hoistY = u3d.spreaderRig.position.y;
            if (u3d.hoistCables) {
                const cLen = Math.max(0.8, Math.abs(u3d.spreaderRig.position.y));
                u3d.hoistCables.forEach(rope => {
                    rope.scale.y = cLen;
                    rope.position.y = -cLen * 0.5;
                });
            }
        }
        if (u3d.carriedBox) {
            if (hasBox && job && job.containerNo) {
                setTwin3DContainerColor(u3d.carriedBox, getFlowColorHex('unload_in', blk === 'REEFER' ? 'reefer' : 'dry', blk, job.containerNo));
            }
            u3d.carriedBox.visible = hasBox;
        }

        updateLabelStatus(key, meta.eqId, statusTxt);
        const domId = SPRITE_DOM_MAP[key];
        if (domId) {
            const svgEl = document.getElementById(domId);
            if (svgEl) svgEl.setAttribute('transform', `translate(${sp.currentX.toFixed(1)}, ${sp.currentY.toFixed(1)})`);
        }
    }
    return yardRtgActiveCount;
}

function clearTwinRailYardDrops() {
    if (!twinRailYardDropGroup) return;
    while (twinRailYardDropGroup.children.length > 0) {
        twinRailYardDropGroup.remove(twinRailYardDropGroup.children[0]);
    }
}

const TWIN_BLOCK_SPATIAL_META = {
    A:      { centerX: 270,  centerY: 250, apronY: 315.75, eqId: 'RTG-02', eqKey: 'rtg02', spineX: 380, via: null },
    B:      { centerX: 490,  centerY: 250, apronY: 315.75, eqId: 'RTG-03', eqKey: 'rtg03', spineX: 600, via: null },
    C:      { centerX: 270,  centerY: 470, apronY: 404.25, eqId: 'RTG-04', eqKey: 'rtg04', spineX: 380, via: null },
    D:      { centerX: 490,  centerY: 470, apronY: 404.25, eqId: 'RTG-05', eqKey: 'rtg05', spineX: 600, via: null },
    REEFER: { centerX: 770,  centerY: 250, apronY: 148.0,  eqId: 'RS-03',  eqKey: 'rs03',  spineX: 600, via: 120.0 },
    E:      { centerX: 770,  centerY: 470, apronY: 392.0,  eqId: 'RS-03',  eqKey: 'rs03',  spineX: 600, via: 380.0 },
    DG:     { centerX: 770,  centerY: 470, apronY: 392.0,  eqId: 'RS-03',  eqKey: 'rs03',  spineX: 600, via: 380.0 },
    EMPTY:  { centerX: 1005, centerY: 250, apronY: 148.0,  eqId: 'RS-03',  eqKey: 'rs03',  spineX: 600, via: 120.0 }
};

function computeTwinBlockWorldSlot(block, bay, row, tier) {
    const blk = String(block || 'D').toUpperCase();
    const meta = TWIN_BLOCK_SPATIAL_META[blk] || TWIN_BLOCK_SPATIAL_META.D;
    const bNum = Math.max(1, parseInt(bay || '1', 10) || 1);
    const rNum = Math.max(1, parseInt(row || '1', 10) || 1);
    const tNum = Math.max(1, Math.min(4, parseInt(tier || '1', 10) || 1));
    const colIdx = (bNum - 1) % 3;
    const rowIdx = (rNum - 1) % 4;
    const offsetX = (colIdx - 1) * 14.5;
    const offsetZ = (rowIdx - 1.5) * 9.5;
    const c3d = svgTo3D(meta.centerX, meta.centerY);
    const baySvgX = meta.centerX + offsetX * (1200 / 340);
    return {
        block: blk,
        bay: bNum,
        row: rNum,
        tier: tNum,
        meta,
        baySvgX,
        worldX: c3d.x + offsetX,
        worldY: 1.48 + (tNum - 1) * 2.68,
        worldZ: c3d.z + offsetZ,
        code: `${blk}-B0${bNum}-R0${rNum}-T0${tNum}`
    };
}

function buildRailToBlockPath(targetRailX, blkCode, bayNum, reverseForLoad = false) {
    const blk = String(blkCode || 'D').toUpperCase();
    const meta = TWIN_BLOCK_SPATIAL_META[blk] || TWIN_BLOCK_SPATIAL_META.D;
    const apronY = 597.5;
    const bIdx = (Math.max(1, parseInt(bayNum || '1', 10) || 1) - 1) % 3;
    const baySvgX = meta.centerX + (bIdx - 1) * 14.5 * (1200 / 340);
    const pts = [
        { x: targetRailX, y: apronY },
        { x: meta.spineX, y: apronY }
    ];
    if (meta.via !== null) {
        pts.push({ x: meta.spineX, y: meta.via });
        pts.push({ x: baySvgX, y: meta.via });
        pts.push({ x: baySvgX, y: meta.apronY });
    } else {
        pts.push({ x: meta.spineX, y: meta.apronY });
        pts.push({ x: baySvgX, y: meta.apronY });
    }
    return reverseForLoad ? pts.slice().reverse() : pts;
}

function allocateTwinUnloadSlot(usedSet, preferredBlock = 'D') {
    const blk = String(preferredBlock || 'D').toUpperCase();
    const bays = (blk === 'E' || blk === 'DG' || blk === 'EMPTY') ? 3 : 3;
    for (let tier = 1; tier <= 3; tier++) {
        for (let row = 4; row >= 1; row--) {
            for (let bay = 1; bay <= bays; bay++) {
                const key = `${blk}_${bay}_${row}_${tier}`;
                if (!usedSet.has(key)) {
                    usedSet.add(key);
                    return computeTwinBlockWorldSlot(blk, bay, row, tier);
                }
            }
        }
    }
    return computeTwinBlockWorldSlot(blk, 1, 1, 1);
}

function getTwinWagonSvgX(animSlot, wagonIdx) {
    const baseX = (typeof window.twinRailOriginX === 'number') ? window.twinRailOriginX : 0;
    const consistX = (animSlot && typeof animSlot.targetX === 'number' && animSlot.targetX > -200) ? animSlot.targetX : -88;
    const worldX = baseX + consistX + 17.5 + wagonIdx * 18.0;
    return 600 + worldX * (1200 / 340);
}

function updateTwinRailBarUI(text, dotColor = 'amber') {
    const el = document.getElementById('twinRailBatchStatus');
    const dot = document.getElementById('twinRailStatusDot');
    if (el) el.textContent = text;
    if (dot) {
        dot.className = dotColor === 'emerald'
            ? 'w-2 h-2 rounded-full bg-emerald-500 shrink-0'
            : (dotColor === 'slate' ? 'w-2 h-2 rounded-full bg-slate-400 shrink-0' : 'w-2 h-2 rounded-full bg-amber-500 animate-pulse shrink-0');
    }
}

function updateTwinRailIdleStatusUI() {
    const t1 = twinTrainAnimState.t1;
    const t2 = twinTrainAnimState.t2;
    const t1Act = t1 && ['arrived', 'unloading'].includes(String(t1.lastStatus || ''));
    const t2Act = t2 && ['loading', 'arrived'].includes(String(t2.lastStatus || ''));

    const btnDep = document.getElementById('btnTwinDepartTrain');
    if (btnDep) {
        const canDep = Boolean(t1Act || t2Act);
        btnDep.disabled = !canDep;
        btnDep.className = canDep
            ? 'px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-900 text-white font-extrabold cursor-pointer flex items-center gap-1 shadow-2xs'
            : 'px-2.5 py-1 rounded-lg bg-slate-200 text-slate-400 font-bold flex items-center gap-1 cursor-not-allowed';
    }

    if (Array.isArray(twinRailBatch.jobs) && twinRailBatch.jobs.length > 0 && !twinRailBatch.completed) return;
    if (!t1Act && !t2Act) {
        updateTwinRailBarUI('Rel Track-01 & Track-02 KOSONG (Standby — Belum Ada Kereta)', 'slate');
        return;
    }
    const parts = [];
    if (t1Act) parts.push(`Track-01 ${t1.lastTrainCode || 'KA 2518'}: ${t1.lastCount || 0} box`);
    if (t2Act) parts.push(`Track-02 ${t2.lastTrainCode || 'KA 2519'}: ${t2.lastCount || 0} box`);
    updateTwinRailBarUI(parts.join(' • ') + ' • Siap Eksekusi / Berangkatkan', 'amber');
}

function createTempYardDropBoxMesh(slotObj, containerNo, isReefer = false) {
    if (!twinRailYardDropGroup || typeof createTwin3DContainerBox !== 'function') return null;
    const colorHex = getFlowColorHex('unload_in', isReefer ? 'reefer' : 'dry', slotObj.block, { container_number: containerNo });
    const mesh = createTwin3DContainerBox(12.2, 2.55, 2.5, colorHex, false, isReefer, false);
    mesh.position.set(slotObj.worldX, slotObj.worldY, slotObj.worldZ);
    mesh.visible = false;
    mesh.children.forEach(ch => {
        ch.userData = {
            slotData: { container_number: containerNo, block: slotObj.block, bay: slotObj.bay, row: slotObj.row, tier: slotObj.tier, size_type: '40FT HIGH CUBE', owner: 'Hasil Bongkar KA', customs: 'PENDING', billing: 'PENDING', role_flow: 'unload_in' },
            zoneType: 'YARD_BLOCK',
            zoneId: slotObj.block
        };
        twinDynamicSlotMeshes.push(ch);
    });
    twinRailYardDropGroup.add(mesh);
    return mesh;
}

function triggerBlockCraneJobForRail(blkCode, mode, slotObj, containerNo, opts = {}) {
    const blk = String(blkCode || 'D').toUpperCase();
    if (TWIN_BLOCK_TO_RTG_KEY[blk] && typeof enqueueTwinYardRtgJob === 'function') {
        enqueueTwinYardRtgJob({
            block: blk,
            mode,
            bay: slotObj.bay,
            row: slotObj.row,
            tier: slotObj.tier,
            containerNo,
            colorHex: opts.colorHex || 0xf97316,
            durationSec: opts.durationSec || 5.0,
            waitTruckRatio: opts.waitTruckRatio || 0,
            onPicked: opts.onPicked,
            onLanded: opts.onLanded,
            immediate: true
        });
        return;
    }
    const spMeta = TWIN_BLOCK_SPATIAL_META[blk] || TWIN_BLOCK_SPATIAL_META.REEFER;
    const eqKey = spMeta.eqKey || 'rs03';
    if (window.twinMotionController && typeof window.twinMotionController.triggerEquipmentWorkCycle === 'function') {
        window.twinMotionController.triggerEquipmentWorkCycle(eqKey, {
            targetSvg: { x: slotObj.baySvgX, y: spMeta.apronY },
            lookAtSvg: { x: slotObj.baySvgX, y: spMeta.centerY },
            tier: slotObj.tier,
            hasBox: mode === 'DROP_STACK',
            pulseWorld: { x: slotObj.worldX, z: slotObj.worldZ },
            pulseColor: opts.colorHex || 0x10b981,
            labelId: spMeta.eqId || 'RS-03',
            statusLabel: mode === 'PICK_OUT' ? `AMBIL ${slotObj.code}` : `STACK ${slotObj.code}`,
            doneLabel: `SELESAI ${slotObj.code}`
        });
    }
    const pickDelay = opts.pickDelayMs || 1400;
    const landDelay = opts.landDelayMs || 3400;
    if (opts.onPicked) setTimeout(() => { try { opts.onPicked(); } catch (e) {} }, pickDelay);
    if (opts.onLanded) setTimeout(() => { try { opts.onLanded(); } catch (e) {} }, landDelay);
}

function processRecentRailTransfers(state, isInitial = false) {
    const events = (state && state.physical && Array.isArray(state.physical.recent_rail_transfers))
        ? state.physical.recent_rail_transfers : [];
    if (isInitial) {
        events.forEach(ev => { if (ev && ev.id) seenRailTransferIds.add(String(ev.id)); });
        return;
    }
    const newEvents = events
        .filter(ev => ev && ev.id && !seenRailTransferIds.has(String(ev.id)) && (Number(ev.age_sec || 0) <= 180))
        .slice()
        .reverse(); // kronologis lama -> baru
    if (!newEvents.length) return;

    const jobsToAppend = [];
    newEvents.forEach(ev => {
        seenRailTransferIds.add(String(ev.id));
        const meta = (ev.meta && typeof ev.meta === 'object') ? ev.meta : {};
        const cn = String(ev.container_number || '').toUpperCase();
        const isLoad = (String(ev.event_type || '').toUpperCase() === 'RAIL_LOADING' || String(meta.mode || '').toUpperCase() === 'LOAD');
        const wIdx = Math.max(0, parseInt(meta.wagon_idx !== undefined ? meta.wagon_idx : '0', 10) || 0);
        const trCode = String(meta.train_code || (isLoad ? 'KA 2519' : 'KA 2518'));

        if (isLoad) {
            const fromBlk = String(meta.from_block || ev.from_block || 'B').toUpperCase();
            const fromBay = Math.max(1, parseInt(meta.from_bay || '1', 10) || 1);
            const fromRow = Math.max(1, parseInt(meta.from_row || '1', 10) || 1);
            const fromTier = Math.max(1, parseInt(meta.from_tier || '1', 10) || 1);
            const sourceSlot = computeTwinBlockWorldSlot(fromBlk, fromBay, fromRow, fromTier);
            if (cn) activeRailTransferContainers.add(cn);
            jobsToAppend.push({
                id: String(ev.id),
                mode: 'load',
                liveDbEvent: true,
                trainSlot: 't2',
                trainCode: trCode,
                wagonIdx: wIdx,
                wagonNo: wIdx + 1,
                containerNo: cn,
                targetSvgX: getTwinWagonSvgX(twinTrainAnimState.t2, wIdx),
                sourceSlot
            });
        } else {
            const toBlk = String(meta.to_block || ev.to_block || 'D').toUpperCase();
            const toBay = Math.max(1, parseInt(meta.to_bay || '1', 10) || 1);
            const toRow = Math.max(1, parseInt(meta.to_row || '1', 10) || 1);
            const toTier = Math.max(1, parseInt(meta.to_tier || '1', 10) || 1);
            const dropSlot = computeTwinBlockWorldSlot(toBlk, toBay, toRow, toTier);
            const isRf = /reefer/i.test(String(meta.cargo_type || ''));
            if (cn) {
                hiddenLandingContainers.add(cn);
                activeRailTransferContainers.add(cn);
            }
            const yardDropBox = createTempYardDropBoxMesh(dropSlot, cn, isRf);
            const unloadJobRef = {
                id: String(ev.id),
                mode: 'unload',
                liveDbEvent: true,
                trainSlot: 't1',
                trainCode: trCode,
                wagonIdx: wIdx,
                wagonNo: wIdx + 1,
                containerNo: cn,
                targetSvgX: getTwinWagonSvgX(twinTrainAnimState.t1, wIdx),
                dropSlot,
                yardDropBox,
                onLandedCallback: () => {
                    if (cn) {
                        hiddenLandingContainers.delete(cn);
                        activeRailTransferContainers.delete(cn);
                    }
                    if (unloadJobRef.yardDropBox && unloadJobRef.yardDropBox.parent) {
                        unloadJobRef.yardDropBox.parent.remove(unloadJobRef.yardDropBox);
                        unloadJobRef.yardDropBox = null;
                    }
                    if (currentTwinState && currentTwinState.physical) {
                        render3DBlockSlots(currentTwinState.physical.active_slots || []);
                    }
                }
            };
            jobsToAppend.push(unloadJobRef);
        }
    });

    if (!jobsToAppend.length) return;
    if (twinRailBatch.completed || !Array.isArray(twinRailBatch.jobs) || twinRailBatch.jobs.length === 0) {
        clearTwinRailYardDrops();
        jobsToAppend.forEach(j => {
            if (j.yardDropBox && twinRailYardDropGroup) twinRailYardDropGroup.add(j.yardDropBox);
        });
        twinRailBatch = {
            sig: 'LIVE_' + Date.now(),
            jobs: jobsToAppend,
            startMs: performance.now(),
            completed: false,
            jobSec: 13.5
        };
        twinRailPulseMark = -1;
        twinRailYardPulseMark = -1;
        twinRailYardDispatchMark = -1;
        twinRailLoadDispatchMark = -1;
        twinRailDoneToastShown = false;
    } else {
        jobsToAppend.forEach(j => { twinRailBatch.jobs.push(j); });
    }
    twinRailManualHoldUntil = 0;
}

function rebuildTwinRailBatchQueue(forceReplay = false) {
    if (!forceReplay) {
        updateTwinRailIdleStatusUI();
        return;
    }
    const t1 = twinTrainAnimState.t1;
    const t2 = twinTrainAnimState.t2;
    const batchSig = `${t1 ? t1.lastSig : ''}|${t2 ? t2.lastSig : ''}|MANUAL_${Date.now()}`;

    clearTwinRailYardDrops();
    const activeSlots = (currentTwinState && currentTwinState.physical && Array.isArray(currentTwinState.physical.active_slots))
        ? currentTwinState.physical.active_slots : [];
    const onRailCtrs = (currentTwinState && currentTwinState.physical && Array.isArray(currentTwinState.physical.on_rail_containers))
        ? currentTwinState.physical.on_rail_containers : [];
    const usedSlots = new Set();
    activeSlots.forEach(s => {
        const sb = String(s.block || 'D').toUpperCase();
        const b = Math.max(1, parseInt(s.bay || '1', 10) || 1);
        const r = Math.max(1, parseInt(s.row || '1', 10) || 1);
        const t = Math.max(1, parseInt(s.tier || '1', 10) || 1);
        usedSlots.add(`${sb}_${((b - 1) % 3) + 1}_${((r - 1) % 4) + 1}_${t}`);
    });

    const unloadJobs = [];
    const loadJobs = [];
    const t1Active = t1 && (t1.lastStatus === 'arrived' || t1.lastStatus === 'unloading');
    const t2Active = t2 && (t2.lastStatus === 'loading' || t2.lastStatus === 'arrived');

    if (t1Active && Array.isArray(t1.wagons)) {
        t1.wagons.forEach(w => {
            if (w.hasDbBox && unloadJobs.length < 8) {
                const cNo = w.containerNumber || `IMP-GD0${w.idx + 1}`;
                const rcInfo = onRailCtrs.find(r => String(r.container_number || '').toUpperCase() === String(cNo).toUpperCase()) || {};
                const recBlk = String(rcInfo.rec_block || 'D').toUpperCase();
                const dropSlot = (rcInfo.rec_bay && rcInfo.rec_row && rcInfo.rec_tier)
                    ? computeTwinBlockWorldSlot(recBlk, rcInfo.rec_bay, rcInfo.rec_row, rcInfo.rec_tier)
                    : allocateTwinUnloadSlot(usedSlots, recBlk);
                const yardDropBox = createTempYardDropBoxMesh(dropSlot, cNo, String(rcInfo.type || '').toLowerCase() === 'reefer');
                unloadJobs.push({
                    mode: 'unload',
                    liveDbEvent: false,
                    trainSlot: 't1',
                    trainCode: t1.lastTrainCode || 'KA 2518',
                    wagonIdx: w.idx,
                    wagonNo: w.idx + 1,
                    containerNo: cNo,
                    targetSvgX: getTwinWagonSvgX(t1, w.idx),
                    dropSlot,
                    yardDropBox
                });
            }
        });
    }

    if (t2Active && Array.isArray(t2.wagons)) {
        const expPool = activeSlots.filter(s =>
            (String(s.departure_mode || '').toUpperCase() === 'RAIL' || String(s.flow_direction || '').toUpperCase() === 'EXPORT_FULL') &&
            ['SPPB_CLEARED', 'NPE_ISSUED'].includes(String(s.customs || '').toUpperCase())
        );
        const emptyWagons = t2.wagons.filter(w => !w.hasDbBox);
        const maxLoads = (expPool.length === 0) ? 0 : Math.min(emptyWagons.length, expPool.length, 8);
        for (let i = 0; i < maxLoads; i++) {
            const w = emptyWagons[i];
            const cand = expPool[i] || null;
            if (!cand) continue;
            const cBlk = String(cand.block || 'B').toUpperCase();
            const sourceSlot = computeTwinBlockWorldSlot(cBlk, cand.bay || 1, cand.row || 1, cand.tier || 1);
            loadJobs.push({
                mode: 'load',
                liveDbEvent: false,
                trainSlot: 't2',
                trainCode: t2.lastTrainCode || 'KA 2519',
                wagonIdx: w.idx,
                wagonNo: w.idx + 1,
                containerNo: cand.container_number,
                targetSvgX: getTwinWagonSvgX(t2, w.idx),
                sourceSlot
            });
        }
    }

    const jobs = [];
    const maxLen = Math.max(loadJobs.length, unloadJobs.length);
    for (let i = 0; i < maxLen; i++) {
        if (loadJobs[i]) jobs.push(loadJobs[i]);
        if (unloadJobs[i]) jobs.push(unloadJobs[i]);
    }

    twinRailBatch = {
        sig: batchSig,
        jobs,
        startMs: forceReplay ? performance.now() : null,
        completed: (jobs.length === 0),
        jobSec: 13.5
    };
    twinRailPulseMark = -1;
    twinRailYardPulseMark = -1;
    twinRailYardDispatchMark = -1;
    twinRailLoadDispatchMark = -1;
    twinRailDoneToastShown = false;
}

function replayTwinRailBatch() {
    twinRailManualHoldUntil = 0;
    rebuildTwinRailBatchQueue(true);
    if (twinRailBatch.jobs.length === 0) {
        spawnTwinFloatingToast('REL KA STANDBY', 'Tidak ada rangkaian aktif yang perlu bongkar/muat saat ini.', 'cyan');
    } else {
        spawnTwinFloatingToast('SIMULASI KA SIDING', `Memulai ulang siklus ${twinRailBatch.jobs.length} gerbong target dengan truk internal & RTG-01.`, 'cyan');
    }
}

function executeTwinRealRailStep(btn) {
    if (btn) btn.disabled = true;
    fetch('api/dryport_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'execute_rail_step', direction: 'auto' })
    })
    .then(r => r.json())
    .then(res => {
        if (!res || !res.success) {
            throw new Error((res && res.message) ? res.message : 'Gagal memproses transfer kereta.');
        }
        spawnTwinFloatingToast(
            `${res.direction === 'load' ? 'MUAT KA' : 'BONGKAR KA'} + INVOICE TERBIT`,
            `${res.container_number} • ${res.invoice_number} (+Rp ${Number(res.amount || 0).toLocaleString('id-ID')})`,
            'amber'
        );
        return fetch('api/stream_twin.php?poll=1&force=1')
            .then(r => r.json())
            .then(st => applyTwinStateUpdate(st, false));
    })
    .catch(err => {
        spawnTwinFloatingToast('GAGAL EKSEKUSI KA', err.message || 'Periksa status kontainer/izin role.', 'cyan');
    })
    .finally(() => {
        if (btn) btn.disabled = false;
    });
}

function twinDispatchRailAction(actionName, btn) {
    if (btn) btn.disabled = true;
    const t1 = twinTrainAnimState.t1;
    const t2 = twinTrainAnimState.t2;
    const payload = { action: actionName };
    if (actionName === 'rail_arrive_empty') {
        payload.train_code = 'KA 2519';
        payload.total_wagons = 8;
    } else if (actionName === 'rail_arrive_loaded') {
        payload.train_code = 'KA 2518';
        payload.batch_size = 6;
    } else if (actionName === 'rail_depart_train') {
        const t2Act = t2 && ['loading', 'arrived'].includes(String(t2.lastStatus || ''));
        const t1Act = t1 && ['arrived', 'unloading'].includes(String(t1.lastStatus || ''));
        if (t2Act && Number(t2.lastCount || 0) > 0) {
            payload.train_code = t2.lastTrainCode || 'KA 2519';
            payload.allow_partial = true;
        } else if (t1Act && Number(t1.lastCount || 0) === 0) {
            payload.train_code = t1.lastTrainCode || 'KA 2518';
            payload.allow_empty_return = true;
        } else if (t2Act) {
            payload.train_code = t2.lastTrainCode || 'KA 2519';
            payload.allow_partial = true;
            payload.allow_empty_return = true;
        } else if (t1Act) {
            payload.train_code = t1.lastTrainCode || 'KA 2518';
        } else {
            payload.train_code = 'KA 2519';
        }
    }

    fetch('api/dryport_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(res => {
        if (!res || !res.success) {
            throw new Error((res && res.message) ? res.message : 'Gagal menjalankan komando kereta.');
        }
        if (actionName === 'rail_depart_train' && typeof twinRailBatch !== 'undefined') {
            twinRailBatch.completed = true;
            twinRailBatch.jobs = [];
        }
        if (typeof window.cidpNotifyTwinSync === 'function') {
            window.cidpNotifyTwinSync('twin_' + actionName);
        }
        if (typeof setTwin3DCamera === 'function') setTwin3DCamera('rail');
        return fetch('api/stream_twin.php?poll=1&force=1')
            .then(r => r.json())
            .then(st => applyTwinStateUpdate(st, false));
    })
    .catch(err => {
        spawnTwinFloatingToast('PERHATIAN REL KA', err.message || 'Periksa muatan/status gerbong.', 'amber');
    })
    .finally(() => {
        if (btn) btn.disabled = false;
        updateTwinRailIdleStatusUI();
    });
}

function isTwinRailChoreographyActive() {
    if (Date.now() < twinRailManualHoldUntil) return false;
    if (twinRailBatch.completed || !Array.isArray(twinRailBatch.jobs) || twinRailBatch.jobs.length === 0) return false;
    const t1Sliding = twinTrainAnimState.t1 && Math.abs(twinTrainAnimState.t1.targetX - twinTrainAnimState.t1.x) > 1.5;
    const t2Sliding = twinTrainAnimState.t2 && Math.abs(twinTrainAnimState.t2.targetX - twinTrainAnimState.t2.x) > 1.5;
    if (t1Sliding || t2Sliding) return false;
    return true;
}

function syncTwinWagonVisuals(stepIdx, u, isCompleted) {
    ['t1', 't2'].forEach(slotKey => {
        const slot = twinTrainAnimState[slotKey];
        if (!slot || !Array.isArray(slot.wagons) || slot.lastStatus === 'departed') return;
        slot.wagons.forEach(w => {
            if (w.box) w.box.visible = Boolean(w.hasDbBox);
        });
    });

    const jobs = twinRailBatch.jobs || [];
    for (let i = 0; i < jobs.length; i++) {
        const j = jobs[i];
        const slot = twinTrainAnimState[j.trainSlot];
        const w = slot && slot.wagons ? slot.wagons[j.wagonIdx] : null;
        const doneThis = isCompleted || i < stepIdx;
        const isCurrent = !isCompleted && i === stepIdx;

        if (w && w.box && (doneThis || isCurrent)) {
            if (doneThis) {
                w.box.visible = (j.mode === 'load');
                if (j.mode === 'unload' && !j.liveDbEvent) w.box.visible = false;
            } else {
                // LOAD: tunggu RTG-01 menurunkan ke gerbong (u >= 0.78). UNLOAD: tetap tampak di gerbong sebelum diangkat RTG-01 (u < 0.36)
                w.box.visible = (j.mode === 'load') ? (u >= 0.78) : (u < 0.36);
            }
        }
        if (j.mode === 'unload' && j.yardDropBox) {
            j.yardDropBox.visible = doneThis || Boolean(j._rtgLanded) || (isCurrent && u >= 0.98);
        }
    }
}

function positionTwinShuttleAt(key, svgX, svgY, heading, hasBox, moving) {
    const u3d = twin3DUnits[key];
    if (!u3d || !u3d.group) return;
    u3d.group.visible = true;
    const p3d = svgTo3D(svgX, svgY);
    const prevX = u3d.group.position.x;
    const prevZ = u3d.group.position.z;
    const stepDist = Math.hypot(p3d.x - prevX, p3d.z - prevZ);

    u3d.group.position.set(p3d.x, 0, p3d.z);
    let smoothH = heading;
    if (typeof TwinMotionEngine !== 'undefined' && typeof TwinMotionEngine.dampAngle === 'function' && u3d.group.rotation) {
        const dtApprox = (typeof window._twinLastDt === 'number') ? window._twinLastDt : 0.016;
        smoothH = stepDist > 0.005
            ? TwinMotionEngine.dampAngle(u3d.group.rotation.y || heading, heading, 14.0, dtApprox)
            : TwinMotionEngine.dampAngle(u3d.group.rotation.y || heading, heading, 8.0, dtApprox);
    }
    u3d.group.rotation.y = smoothH;
    if (u3d.carriedBox) u3d.carriedBox.visible = Boolean(hasBox);
    if (moving && u3d.wheels) {
        const spin = stepDist > 0.002 && stepDist < 12 ? (stepDist / 0.50) : 0.14;
        u3d.wheels.forEach(w => { w.rotation.z -= spin; });
    }
    if (sprites[key]) {
        sprites[key].currentX = svgX;
        sprites[key].currentY = svgY;
        sprites[key].targetX = svgX;
        sprites[key].targetY = svgY;
        sprites[key].heading = smoothH;
        sprites[key].isMoving = moving;
    }
    if (window.twinMotionController && window.twinMotionController.movers.has(key)) {
        window.twinMotionController.movers.get(key).setPositionWorld(p3d.x, p3d.z, smoothH);
    }
    const domId = SPRITE_DOM_MAP[key];
    if (domId) {
        const svgEl = document.getElementById(domId);
        if (svgEl) svgEl.setAttribute('transform', `translate(${svgX.toFixed(1)}, ${svgY.toFixed(1)})`);
    }
}

function updateTwinRailShuttleChoreography(tSec) {
    if (!isTwinRailChoreographyActive()) {
        if (twin3DUnits.railQueueLoad && twin3DUnits.railQueueLoad.group) twin3DUnits.railQueueLoad.group.visible = false;
        if (twin3DUnits.railQueueUnload && twin3DUnits.railQueueUnload.group) twin3DUnits.railQueueUnload.group.visible = false;
        updateTwinRailIdleStatusUI();
        return false;
    }

    const jobs = twinRailBatch.jobs || [];
    if (jobs.length === 0) {
        syncTwinWagonVisuals(0, 0, true);
        if (twin3DUnits.railQueueLoad && twin3DUnits.railQueueLoad.group) twin3DUnits.railQueueLoad.group.visible = false;
        if (twin3DUnits.railQueueUnload && twin3DUnits.railQueueUnload.group) twin3DUnits.railQueueUnload.group.visible = false;
        updateTwinRailIdleStatusUI();
        return false;
    }

    if (twinRailBatch.startMs === null) {
        twinRailBatch.startMs = performance.now();
    }

    const elapsedSec = (performance.now() - twinRailBatch.startMs) / 1000.0;
    const jobSec = twinRailBatch.jobSec || 13.5;
    const stepIdx = Math.floor(elapsedSec / jobSec);

    if (twinRailBatch.completed || stepIdx >= jobs.length) {
        twinRailBatch.completed = true;
        jobs.forEach(j => {
            if (j.onLandedCallback && !j._finalCbCalled) {
                j._finalCbCalled = true;
                try { j.onLandedCallback(); } catch (e) {}
            }
            if (j.containerNo) activeRailTransferContainers.delete(j.containerNo);
        });
        syncTwinWagonVisuals(jobs.length, 1.0, true);

        const rtgUnit = twin3DUnits.rtg01;
        if (rtgUnit) {
            if (rtgUnit.trolley) rtgUnit.trolley.position.z += (0 - rtgUnit.trolley.position.z) * 0.15;
            if (rtgUnit.spreaderRig) {
                rtgUnit.spreaderRig.position.y += (-2.8 - rtgUnit.spreaderRig.position.y) * 0.15;
                if (rtgUnit.hoistCables) {
                    const cLen = Math.max(0.8, Math.abs(rtgUnit.spreaderRig.position.y));
                    rtgUnit.hoistCables.forEach(rope => { rope.scale.y = cLen; rope.position.y = -cLen * 0.5; });
                }
            }
            if (rtgUnit.carriedBox) rtgUnit.carriedBox.visible = false;
        }
        updateLabelStatus('rtg01', 'RTG-01', `SELESAI (${jobs.length}/${jobs.length} Gerbong)`);
        positionTwinShuttleAt('tt01', 380, 505, -Math.PI / 2, false, false);
        updateLabelStatus('tt01', 'CDP-TT-01', 'STANDBY (MUAT SELESAI)');
        positionTwinShuttleAt('tt02', 630, 505, Math.PI / 2, false, false);
        updateLabelStatus('tt02', 'CDP-TT-02', 'STANDBY (BONGKAR SELESAI)');
        if (twin3DUnits.railQueueLoad && twin3DUnits.railQueueLoad.group) twin3DUnits.railQueueLoad.group.visible = false;
        if (twin3DUnits.railQueueUnload && twin3DUnits.railQueueUnload.group) twin3DUnits.railQueueUnload.group.visible = false;

        const droppedCodes = jobs.filter(j => j.mode === 'unload' && j.dropSlot).map(j => j.dropSlot.code);
        const dropInfo = droppedCodes.length ? ` • Ditumpuk (${droppedCodes.join(', ')})` : '';
        updateTwinRailBarUI(`SELESAI (${jobs.length}/${jobs.length} Gerbong)${dropInfo}`, 'emerald');
        if (!twinRailDoneToastShown) {
            twinRailDoneToastShown = true;
            spawnTwinFloatingToast('OPERASI KA SIDING SELESAI', `${jobs.length} gerbong selesai${dropInfo}.`, 'amber');
        }
        return true;
    }

    const job = jobs[stepIdx];
    const nextJob = jobs[stepIdx + 1] || null;
    const u = (elapsedSec % jobSec) / jobSec; // 0..1
    const mode = job.mode;
    const targetX = job.targetSvgX;
    const apronY = 597.5;
    const rtgCenterY = 619.0;

    syncTwinWagonVisuals(stepIdx, u, false);

    const destLabel = job.dropSlot ? job.dropSlot.code : (job.sourceSlot ? `${job.sourceSlot.code} -> Track-02` : 'Yard');
    updateTwinRailBarUI(
        `G${String(job.wagonNo).padStart(2, '0')} (${stepIdx + 1}/${jobs.length}) • ${job.trainCode} • ${mode === 'load' ? 'MUAT ' + job.containerNo : 'BONGKAR -> ' + destLabel}`,
        'amber'
    );

    const loadRoadPath = (mode === 'load' && job.sourceSlot)
        ? buildRailToBlockPath(targetX, job.sourceSlot.block, job.sourceSlot.bay, true)
        : [{ x: 380, y: 465 }, { x: 380, y: apronY }, { x: targetX, y: apronY }];
    const loadReturnPath = [
        { x: targetX, y: apronY },
        { x: 600, y: apronY },
        { x: 600, y: 465 }
    ];
    const unloadApproachPath = [
        { x: 380, y: 465 },
        { x: 380, y: apronY },
        { x: targetX, y: apronY }
    ];
    const targetDropSlot = job.dropSlot || computeTwinBlockWorldSlot('D', 1, 1, 1);
    const unloadDropPath = buildRailToBlockPath(targetX, targetDropSlot.block, targetDropSlot.bay, false);
    const queueParkX = Math.max(335, targetX - 54);
    const queueApproachPath = [
        { x: 325, y: 465 },
        { x: 325, y: apronY },
        { x: queueParkX, y: apronY }
    ];

    // 1. RTG-01 bergerak tepat menuju gerbong target `targetX`
    const rtgUnit = twin3DUnits.rtg01;
    const rtgSprite = sprites.rtg01;
    if (rtgUnit && rtgUnit.group && rtgSprite) {
        rtgSprite.targetX = targetX;
        rtgSprite.targetY = rtgCenterY;
        rtgSprite.currentX += (targetX - rtgSprite.currentX) * 0.14;
        rtgSprite.currentY += (rtgCenterY - rtgSprite.currentY) * 0.14;
        const p3d = svgTo3D(rtgSprite.currentX, rtgSprite.currentY);
        rtgUnit.group.position.set(p3d.x, 0, p3d.z);
        const svgEl = document.getElementById(SPRITE_DOM_MAP.rtg01);
        if (svgEl) svgEl.setAttribute('transform', `translate(${rtgSprite.currentX.toFixed(1)}, ${rtgSprite.currentY.toFixed(1)})`);

        const trolleyTruckZ = -6.1;
        const trolleyRailZ = (mode === 'load') ? 3.9 : -0.5;
        let tz = trolleyTruckZ;
        let hy = -2.6;
        let rtgHasBox = false;
        let rtgStatus = `G${String(job.wagonNo).padStart(2, '0')} (${stepIdx + 1}/${jobs.length})`;

        if (mode === 'load') {
            if (u < 0.48) {
                tz = trolleyTruckZ; hy = -2.6; rtgHasBox = false;
                rtgStatus = `SIAGA G${String(job.wagonNo).padStart(2, '0')} • TUNGGU TRUK`;
            } else if (u < 0.62) {
                const k = (u - 0.48) / 0.14;
                tz = trolleyTruckZ;
                hy = k < 0.65 ? (-2.6 - 7.3 * (k / 0.65)) : (-9.9 + 7.3 * ((k - 0.65) / 0.35));
                rtgHasBox = k >= 0.65;
                rtgStatus = `ANGKAT DARI CDP-TT-01 (G${String(job.wagonNo).padStart(2, '0')})`;
            } else if (u < 0.74) {
                const k = (u - 0.62) / 0.12;
                tz = trolleyTruckZ + (trolleyRailZ - trolleyTruckZ) * k;
                hy = -2.6; rtgHasBox = true;
                rtgStatus = `GESER -> GERBONG G${String(job.wagonNo).padStart(2, '0')}`;
            } else if (u < 0.88) {
                const k = (u - 0.74) / 0.14;
                tz = trolleyRailZ;
                hy = k < 0.55 ? (-2.6 - 6.8 * (k / 0.55)) : (-9.4 + 6.8 * ((k - 0.55) / 0.45));
                rtgHasBox = k < 0.55;
                rtgStatus = `MUAT KE G${String(job.wagonNo).padStart(2, '0')}`;
                if (k >= 0.55 && twinRailPulseMark !== stepIdx) {
                    twinRailPulseMark = stepIdx;
                    const wp = svgTo3D(targetX, 632.8);
                    spawn3DPulseRing(wp.x, wp.z, 0x10b981);
                }
            } else {
                const k = (u - 0.88) / 0.12;
                tz = trolleyRailZ + (trolleyTruckZ - trolleyRailZ) * k;
                hy = -2.6; rtgHasBox = false;
                rtgStatus = `G${String(job.wagonNo).padStart(2, '0')} TERMUAT ✓`;
            }
        } else {
            if (u < 0.22) {
                tz = trolleyRailZ; hy = -2.6; rtgHasBox = false;
                rtgStatus = `KE GERBONG G${String(job.wagonNo).padStart(2, '0')} (BONGKAR)`;
            } else if (u < 0.38) {
                const k = (u - 0.22) / 0.16;
                tz = trolleyRailZ;
                hy = k < 0.60 ? (-2.6 - 6.8 * (k / 0.60)) : (-9.4 + 6.8 * ((k - 0.60) / 0.40));
                rtgHasBox = k >= 0.60;
                rtgStatus = `ANGKAT DARI G${String(job.wagonNo).padStart(2, '0')}`;
            } else if (u < 0.48) {
                const k = (u - 0.38) / 0.10;
                tz = trolleyRailZ + (trolleyTruckZ - trolleyRailZ) * k;
                hy = -2.6; rtgHasBox = true;
                rtgStatus = `GESER -> CDP-TT-02`;
            } else if (u < 0.58) {
                const k = (u - 0.48) / 0.10;
                tz = trolleyTruckZ;
                hy = k < 0.60 ? (-2.6 - 7.3 * (k / 0.60)) : (-9.9 + 7.3 * ((k - 0.60) / 0.40));
                rtgHasBox = k < 0.60;
                rtgStatus = `TARUH KE CDP-TT-02`;
                if (k >= 0.60 && twinRailPulseMark !== stepIdx) {
                    twinRailPulseMark = stepIdx;
                    const wp = svgTo3D(targetX, apronY);
                    spawn3DPulseRing(wp.x, wp.z, 0xf97316);
                }
            } else {
                const k = Math.min(1, (u - 0.58) / 0.16);
                tz = trolleyTruckZ + (trolleyRailZ - trolleyTruckZ) * k;
                hy = -2.6; rtgHasBox = false;
                rtgStatus = `MENUJU BLOK ${targetDropSlot.block} ✓`;
            }
        }

        if (rtgUnit.trolley) rtgUnit.trolley.position.z += (tz - rtgUnit.trolley.position.z) * 0.24;
        if (rtgUnit.spreaderRig) {
            rtgUnit.spreaderRig.position.y += (hy - rtgUnit.spreaderRig.position.y) * 0.24;
            if (rtgUnit.hoistCables) {
                const cLen = Math.max(0.8, Math.abs(rtgUnit.spreaderRig.position.y));
                rtgUnit.hoistCables.forEach(rope => { rope.scale.y = cLen; rope.position.y = -cLen * 0.5; });
            }
        }
        if (rtgUnit.carriedBox) rtgUnit.carriedBox.visible = rtgHasBox;
        updateLabelStatus('rtg01', 'RTG-01', rtgStatus);
    }

    // 2. Truk Internal + Crane/Reach-Stacker Blok Asal & Blok Tujuan (Sinkron 100%, Non-Hardcode)
    const hasNextLoad = Boolean(nextJob && nextJob.mode === 'load');
    const hasNextUnload = Boolean(nextJob && nextJob.mode === 'unload');

    if (mode === 'load') {
        const srcSlot = job.sourceSlot || computeTwinBlockWorldSlot('B', 1, 1, 1);
        if (twinRailLoadDispatchMark !== stepIdx && u >= 0.01) {
            twinRailLoadDispatchMark = stepIdx;
            triggerBlockCraneJobForRail(srcSlot.block, 'PICK_OUT', srcSlot, job.containerNo, {
                colorHex: 0x0284c7,
                durationSec: 3.2,
                pickDelayMs: 900,
                landDelayMs: 2500,
                onLanded: () => { job._originPickedLoaded = true; }
            });
        }
        const originPose = loadRoadPath[0] || { x: srcSlot.baySvgX, y: srcSlot.meta.apronY };
        let pose1, moving1 = false, box1 = false, lbl1 = `MUAT G${String(job.wagonNo).padStart(2, '0')}`;
        if (u < 0.22) {
            pose1 = { x: originPose.x, y: originPose.y, heading: 0 };
            moving1 = false;
            box1 = Boolean(job._originPickedLoaded) || (u >= 0.18);
            lbl1 = `${srcSlot.meta.eqId} ANGKAT ${srcSlot.block}-B0${srcSlot.bay}`;
        } else if (u < 0.48) {
            pose1 = sampleTwinRoadPath(loadRoadPath, (u - 0.22) / 0.26);
            moving1 = true;
            box1 = true;
            lbl1 = `${srcSlot.block} -> TRACK-02 (#${job.wagonNo})`;
        } else if (u < 0.88) {
            pose1 = { x: targetX, y: apronY, heading: 0 };
            moving1 = false;
            box1 = (u < 0.57);
            lbl1 = u < 0.57 ? `TIBA DI RTG-01 (G${String(job.wagonNo).padStart(2, '0')})` : `RTG-01 MUAT G${String(job.wagonNo).padStart(2, '0')}`;
        } else {
            pose1 = sampleTwinRoadPath(loadReturnPath, (u - 0.88) / 0.12);
            moving1 = true;
            box1 = false;
            lbl1 = 'KOSONG -> KEMBALI YARD';
        }
        positionTwinShuttleAt('tt01', pose1.x, pose1.y, pose1.heading, box1, moving1);
        updateLabelStatus('tt01', 'CDP-TT-01', lbl1);

        if (hasNextLoad) {
            const q2Pose = u < 0.30
                ? sampleTwinRoadPath(queueApproachPath, 0.55 + (u / 0.30) * 0.45)
                : { x: queueParkX, y: apronY, heading: 0 };
            positionTwinShuttleAt('railQueueLoad', q2Pose.x, q2Pose.y, q2Pose.heading, true, u < 0.30);
            updateLabelStatus('railQueueLoad', 'TT-03', `ANTRE MUAT #${nextJob.wagonNo}`);
        } else if (twin3DUnits.railQueueLoad && twin3DUnits.railQueueLoad.group) {
            twin3DUnits.railQueueLoad.group.visible = false;
        }
        positionTwinShuttleAt('tt02', 630, 505, Math.PI / 2, false, false);
        updateLabelStatus('tt02', 'CDP-TT-02', hasNextUnload ? `SIAGA BONGKAR #${nextJob.wagonNo}` : 'SIAGA BONGKAR KA');
        if (twin3DUnits.railQueueUnload && twin3DUnits.railQueueUnload.group) twin3DUnits.railQueueUnload.group.visible = false;
    } else {
        if (twinRailYardDispatchMark !== stepIdx && u >= 0.54) {
            twinRailYardDispatchMark = stepIdx;
            triggerBlockCraneJobForRail(targetDropSlot.block, 'DROP_STACK', targetDropSlot, job.containerNo, {
                colorHex: 0xf97316,
                durationSec: 4.8,
                waitTruckRatio: 0.42,
                pickDelayMs: 2600,
                landDelayMs: 4200,
                onPicked: () => { job._rtgPickedFromTruck = true; },
                onLanded: () => {
                    job._rtgLanded = true;
                    if (job.onLandedCallback && !job._finalCbCalled) {
                        job._finalCbCalled = true;
                        try { job.onLandedCallback(); } catch (e) {}
                    }
                }
            });
        }
        const truckReceivedBox = (u >= 0.54);
        const destPose = unloadDropPath[unloadDropPath.length - 1] || { x: targetDropSlot.baySvgX, y: targetDropSlot.meta.apronY };
        let pose2, moving2 = false, box2 = false, lbl2 = `BONGKAR G${String(job.wagonNo).padStart(2, '0')}`;
        if (u < 0.22) {
            pose2 = sampleTwinRoadPath(unloadApproachPath, u / 0.22);
            moving2 = true;
            box2 = false;
            lbl2 = `KOSONG -> GERBONG G${String(job.wagonNo).padStart(2, '0')}`;
        } else if (u < 0.56) {
            pose2 = { x: targetX, y: apronY, heading: 0 };
            moving2 = false;
            box2 = truckReceivedBox;
            lbl2 = !truckReceivedBox ? `TERIMA BOX DARI G${String(job.wagonNo).padStart(2, '0')}` : 'SIAP ANTAR KE YARD';
        } else if (u < 0.80) {
            pose2 = sampleTwinRoadPath(unloadDropPath, (u - 0.56) / 0.24);
            moving2 = true;
            box2 = true;
            lbl2 = `ANTAR -> BLOK ${targetDropSlot.block} (B0${targetDropSlot.bay})`;
        } else {
            pose2 = { x: destPose.x, y: destPose.y, heading: Math.PI };
            moving2 = false;
            box2 = !job._rtgPickedFromTruck && u < 0.90;
            lbl2 = job._rtgLanded ? `TERTUMPUK ${targetDropSlot.code} ✓` : `${targetDropSlot.meta.eqId} STACK -> ${targetDropSlot.code}`;
            if ((u >= 0.98 || job._rtgLanded) && twinRailYardPulseMark !== stepIdx) {
                twinRailYardPulseMark = stepIdx;
            }
        }
        positionTwinShuttleAt('tt02', pose2.x, pose2.y, pose2.heading, box2, moving2);
        updateLabelStatus('tt02', 'CDP-TT-02', lbl2);

        if (hasNextUnload) {
            const q4Pose = u < 0.28
                ? sampleTwinRoadPath(queueApproachPath, 0.50 + (u / 0.28) * 0.50)
                : { x: queueParkX, y: apronY, heading: 0 };
            positionTwinShuttleAt('railQueueUnload', q4Pose.x, q4Pose.y, q4Pose.heading, false, u < 0.28);
            updateLabelStatus('railQueueUnload', 'TT-04', `ANTRE BONGKAR #${nextJob.wagonNo}`);
        } else if (twin3DUnits.railQueueUnload && twin3DUnits.railQueueUnload.group) {
            twin3DUnits.railQueueUnload.group.visible = false;
        }
        positionTwinShuttleAt('tt01', 380, 505, -Math.PI / 2, false, false);
        updateLabelStatus('tt01', 'CDP-TT-01', hasNextLoad ? `SIAGA MUAT #${nextJob.wagonNo}` : 'SIAGA MUAT KA');
        if (twin3DUnits.railQueueLoad && twin3DUnits.railQueueLoad.group) twin3DUnits.railQueueLoad.group.visible = false;
    }
    return true;
}

function runTwinMasterRenderLoop(timeMs = 0) {
    requestAnimationFrame(runTwinMasterRenderLoop);

    if (typeof TWEEN !== 'undefined') TWEEN.update();

    const nowMs = timeMs || performance.now();
    const dt = (typeof window._twinLastLoopMs === 'number' && window._twinLastLoopMs > 0)
        ? Math.min(0.05, Math.max(0.001, (nowMs - window._twinLastLoopMs) / 1000))
        : 0.016;
    window._twinLastLoopMs = nowMs;
    window._twinLastDt = dt;

    const tSec = nowMs * 0.0016;
    let railChoreoActive = false;
    let yardRtgActiveCount = 0;
    try {
        railChoreoActive = updateTwinRailShuttleChoreography(tSec);
    } catch (err) {
        console.error('[Twin Rail Choreo]', err);
    }
    try {
        yardRtgActiveCount = updateTwinYardRtgChoreography(dt);
    } catch (err) {
        console.error('[Twin Yard RTG Choreo]', err);
    }

    const railBaseX = (typeof window.twinRailOriginX === 'number') ? window.twinRailOriginX : 0;
    const trainPairs = [
        { grp: twinTrain1Group, st: twinTrainAnimState.t1 },
        { grp: twinTrain2Group, st: twinTrainAnimState.t2 }
    ];

    const railActiveCount = (railChoreoActive && typeof twinRailBatch !== 'undefined' && !twinRailBatch.completed && Array.isArray(twinRailBatch.jobs) && twinRailBatch.jobs.length > 0) ? 3 : 0;

    if (window.twinMotionController) {
        try {
            window.twinMotionController.tick(nowMs, {
                sprites,
                twin3DUnits,
                spriteDomMap: SPRITE_DOM_MAP,
                railChoreoActive,
                railActiveCount,
                yardRtgMeta: TWIN_YARD_RTG_META,
                yardRtgActiveCount,
                railOriginX: railBaseX,
                trainPairs
            });
        } catch (err) {
            console.error('[Twin Motion Tick]', err);
        }
    } else {
        Object.keys(sprites).forEach((key, idx) => {
            if (railChoreoActive && (key === 'rtg01' || key === 'tt01' || key === 'tt02')) return;
            if (TWIN_YARD_RTG_META[key]) return;
            const sp = sprites[key];
            const dx = sp.targetX - sp.currentX;
            const dy = sp.targetY - sp.currentY;
            const dist = Math.hypot(dx, dy);
            const isRtg = key.startsWith('rtg');

            if (dist > 0.35) {
                sp.isMoving = true;
                sp.currentX += dx * 0.08;
                sp.currentY += dy * 0.08;

                if (!isRtg && dist > 1.0) {
                    const targetHeading = -Math.atan2(dy, dx);
                    let diffH = targetHeading - sp.heading;
                    while (diffH > Math.PI) diffH -= Math.PI * 2;
                    while (diffH < -Math.PI) diffH += Math.PI * 2;
                    sp.heading += diffH * 0.15;
                }
            } else {
                sp.currentX = sp.targetX;
                sp.currentY = sp.targetY;
                sp.isMoving = false;
            }

            const unit3D = twin3DUnits[key];
            if (unit3D && unit3D.group) {
                const p3d = svgTo3D(sp.currentX, sp.currentY);
                unit3D.group.position.set(p3d.x, 0, p3d.z);
                if (!isRtg) {
                    unit3D.group.rotation.y = sp.heading;
                }

                if (sp.isMoving && unit3D.wheels) {
                    unit3D.wheels.forEach(w => { w.rotation.z -= 0.18; });
                }

                const phase = tSec + idx * 1.15;
                const working = Boolean(sp.isActiveJob || sp.isMoving);

                if (unit3D.boomPivot && unit3D.spreaderPivot) {
                    const targetBoom = working ? (0.31 + Math.sin(phase) * 0.11) : 0.32;
                    unit3D.boomPivot.rotation.z += (targetBoom - unit3D.boomPivot.rotation.z) * 0.08;
                    unit3D.spreaderPivot.rotation.z = -unit3D.boomPivot.rotation.z;
                    if (unit3D.beacon && unit3D.beacon.material) {
                        unit3D.beacon.material.color.setHex(working ? ((Math.sin(phase * 4) > 0) ? 0xf97316 : 0xfacc15) : 0xfbbf24);
                    }
                }

                if (unit3D.trolley && unit3D.spreaderRig) {
                    const targetTz = working ? (Math.sin(phase * 0.75) * 3.6) : 0;
                    const targetHoistY = working ? (-4.5 + Math.cos(phase * 1.1) * 1.7) : -3.2;
                    unit3D.trolley.position.z += (targetTz - unit3D.trolley.position.z) * 0.06;
                    unit3D.spreaderRig.position.y += (targetHoistY - unit3D.spreaderRig.position.y) * 0.06;
                    if (unit3D.hoistCables) {
                        const cableLen = Math.max(0.8, Math.abs(unit3D.spreaderRig.position.y));
                        unit3D.hoistCables.forEach(rope => {
                            rope.scale.y = cableLen;
                            rope.position.y = -cableLen * 0.5;
                        });
                    }
                }

                if (unit3D.forkCarriage) {
                    const targetForkY = working ? (1.25 + Math.sin(phase * 1.2) * 0.75) : 0.6;
                    unit3D.forkCarriage.position.y += (targetForkY - unit3D.forkCarriage.position.y) * 0.08;
                }
            }

            const domId = SPRITE_DOM_MAP[key];
            if (domId) {
                const svgEl = document.getElementById(domId);
                if (svgEl) svgEl.setAttribute('transform', `translate(${sp.currentX.toFixed(1)}, ${sp.currentY.toFixed(1)})`);
            }
        });

        trainPairs.forEach(pair => {
            if (!pair.grp || !pair.st) return;
            const entryX = (typeof pair.st.entryX === 'number') ? pair.st.entryX : -324;
            const exitX  = (typeof pair.st.exitX === 'number') ? pair.st.exitX : 182;
            const diff = pair.st.targetX - pair.st.x;
            if (Math.abs(diff) > 0.25) {
                pair.grp.visible = true;
                const dir = diff > 0 ? 1 : -1;
                const step = Math.min(Math.abs(diff), Math.max(0.28, Math.min(0.65, Math.abs(diff) * 0.045)));
                pair.st.x += dir * step;
                if (pair.st.wheels && pair.st.wheels.length) {
                    pair.st.wheels.forEach(w => { w.rotation.z -= dir * step * 1.4; });
                }
            } else {
                pair.st.x = pair.st.targetX;
                const stL = String(pair.st.lastStatus || 'scheduled').toLowerCase();
                if ((stL === 'departed' && pair.st.x >= exitX - 2.0) || (stL === 'scheduled' && pair.st.x <= entryX + 2.0)) {
                    pair.st.departedSettled = true;
                    pair.grp.visible = false;
                } else if (stL === 'loading' || stL === 'arrived' || stL === 'unloading') {
                    pair.grp.visible = true;
                }
            }
            pair.grp.position.x = railBaseX + pair.st.x;
            applyTrainPortalClipping(pair.st);
        });
    }

    if (activeRenderMode === '3d' && twinRenderer && twinScene && twinCamera) {
        if (twinControls) twinControls.update();
        twinRenderer.render(twinScene, twinCamera);
        updateTwin3DFloatingLabels();
    }
}

// =========================================================================
// 9. KONTROL KAMERA 3D & MODE SIANG/MALAM WEBGL
// =========================================================================
function switchTwinRenderMode() {
    activeRenderMode = '3d';
    const c3d = document.getElementById('webglTwinContainer');
    const t3dCam = document.getElementById('toolbar3DCameras');
    const titleEl = document.getElementById('viewportModeTitle');
    if (c3d) c3d.classList.remove('hidden');
    if (t3dCam) t3dCam.classList.remove('hidden');
    if (titleEl) titleEl.innerHTML = '<i class="fa-solid fa-cubes"></i> 3D TERMINAL LIVE (15 MHE + CFS)';
    if (typeof onTwinWindowResize === 'function') onTwinWindowResize();
}

let activeCamPosTween = null;
let activeCamTarTween = null;
function cancelTwinCameraTweens() {
    if (activeCamPosTween) {
        try { activeCamPosTween.stop(); } catch (e) {}
        activeCamPosTween = null;
    }
    if (activeCamTarTween) {
        try { activeCamTarTween.stop(); } catch (e) {}
        activeCamTarTween = null;
    }
}

function moveTwin3DCamera(pos, tar, activePreset = 'overview', durationMs = 900) {
    if (!twinCamera || !twinControls) return;
    cancelTwinCameraTweens();
    ['overview', 'cfs', 'gate', 'yard', 'reefer', 'rail', 'top'].forEach(k => {
        const btn = document.getElementById(`camBtn-${k}`);
        if (!btn) return;
        if (k === activePreset) {
            btn.className = 'px-2 py-1 rounded-lg bg-[#0170b9] text-white text-[10.5px] font-bold transition cursor-pointer flex items-center gap-1';
        } else if (k === 'cfs') {
            btn.className = 'px-2 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-[10.5px] font-bold transition cursor-pointer flex items-center gap-1';
        } else {
            btn.className = 'px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[10.5px] font-bold transition cursor-pointer';
        }
    });

    if (typeof TWEEN !== 'undefined') {
        activeCamPosTween = new TWEEN.Tween(twinCamera.position)
            .to(pos, durationMs)
            .easing(TWEEN.Easing.Cubic.Out)
            .onComplete(() => { activeCamPosTween = null; })
            .start();
        activeCamTarTween = new TWEEN.Tween(twinControls.target)
            .to(tar, durationMs)
            .easing(TWEEN.Easing.Cubic.Out)
            .onComplete(() => { activeCamTarTween = null; })
            .start();
    } else {
        twinCamera.position.set(pos.x, pos.y, pos.z);
        twinControls.target.set(tar.x, tar.y, tar.z);
    }
}

function setTwin3DCamera(preset) {
    const presets = {
        overview: { pos: { x: 0, y: 195, z: 278 },   tar: { x: 0, y: 0, z: -24 } },
        cfs:      { pos: { x: -78, y: 32, z: 22 },   tar: { x: -140, y: 2, z: -20 } },
        gate:     { pos: { x: 88, y: 118, z: 24 },   tar: { x: 64, y: 0, z: -98 } },
        yard:     { pos: { x: -45, y: 65, z: 45 },   tar: { x: -45, y: 2, z: -30 } },
        reefer:   { pos: { x: 85, y: 60, z: 50 },    tar: { x: 48, y: 2, z: -10 } },
        rail:     { pos: { x: 118, y: 76, z: 292 },  tar: { x: -48, y: 2, z: 68 } },
        top:      { pos: { x: 0, y: 295, z: -20 },   tar: { x: 0, y: 0, z: -22 } }
    };
    const p = presets[preset] || presets.overview;
    moveTwin3DCamera(p.pos, p.tar, preset, 950);
}

function renderTwinGateLanePills(lanesMap) {
    const container = document.getElementById('twinGateLanePills');
    if (!container) return;
    let html = '';
    TWIN_GATE_LANES.forEach(meta => {
        const st = lanesMap[meta.code] || {};
        const isOpen = (st.barrier === 'OPEN');
        const isWaitOut = (!isOpen && String(st.status || '').toUpperCase() === 'WAITING');
        const isIn = (meta.direction === 'IN');
        const baseCls = isOpen
            ? 'bg-emerald-100 text-emerald-800 border-emerald-400 font-extrabold ring-1 ring-emerald-300'
            : (isWaitOut
                ? 'bg-amber-100 text-amber-900 border-amber-400 font-extrabold'
                : (isIn
                    ? 'bg-sky-50 text-sky-800 border-sky-200 hover:bg-sky-100'
                    : 'bg-orange-50 text-orange-800 border-orange-200 hover:bg-orange-100'));
        const dotCls = isOpen ? 'bg-emerald-500 animate-ping' : (isWaitOut ? 'bg-amber-500 animate-pulse' : (isIn ? 'bg-sky-400' : 'bg-orange-400'));
        const tip = `${meta.name}${st.truck_plate ? ' • ' + st.truck_plate : ''} (${isOpen ? 'OPEN' : (isWaitOut ? 'TUNGGU GATE-OUT' : (st.status || 'STANDBY'))})`.replace(/"/g, '&quot;');
        html += `<button type="button" onclick="focusTwinGateLane('${meta.code}')" title="${tip}"
            class="px-1.5 py-1 rounded border text-left flex items-center justify-between gap-1 transition cursor-pointer ${baseCls}">
            <span class="flex items-center gap-1 truncate"><span class="w-1.5 h-1.5 rounded-full ${dotCls} shrink-0"></span>${meta.code}</span>
            ${meta.has_weighbridge ? '<span class="text-[8px] px-1 rounded bg-amber-200/80 text-amber-900 font-bold">80T</span>' : ''}
        </button>`;
    });
    container.innerHTML = html;
}

function focusTwinGateLane(laneCode, skipBlueprint = false) {
    const meta = TWIN_GATE_LANE_MAP[laneCode];
    if (!meta) {
        setTwin3DCamera('gate');
        if (!skipBlueprint && typeof openTwinZoneBlueprint === 'function') {
            openTwinZoneBlueprint('GATE', 'GATE');
        }
        return;
    }
    const target3D = svgTo3D(meta.svg_x, meta.svg_y);
    moveTwin3DCamera(
        { x: target3D.x + 14, y: 28, z: target3D.z + 44 },
        { x: target3D.x, y: 2, z: target3D.z + 6 },
        'gate',
        800
    );
    if (!skipBlueprint && typeof openTwinZoneBlueprint === 'function') {
        openTwinZoneBlueprint('GATE', laneCode, { skipCam: true });
    }
}

function render3DGateQueueTrucks(extraTrucks, lanesMap) {
    if (!twinGateTrucksGroup) return;
    if (window.twinMotionController) return;
    while (twinGateTrucksGroup.children.length > 0) {
        twinGateTrucksGroup.remove(twinGateTrucksGroup.children[0]);
    }
    if (!Array.isArray(extraTrucks) || extraTrucks.length === 0) return;

    extraTrucks.forEach((t, idx) => {
        // Truk yang sedang sandar di Rampa Gudang LCL (in_yard + target CFS) dirender langsung di Rampa D1-D5
        if (t.status === 'in_yard' && String(t.target_block || '').toUpperCase() === 'CFS') {
            return;
        }
        const defCode = `IN-0${(idx % 5) + 2}`;
        const laneMeta = TWIN_GATE_LANE_MAP[t.gate_lane] || TWIN_GATE_LANE_MAP[defCode] || TWIN_GATE_LANES[1];
        let svgX = laneMeta.svg_x;
        let svgY = laneMeta.svg_y - 42 - (Math.floor(idx / 5) * 34);
        const rotY = -Math.PI / 2;

        if (t.status === 'at_gate') {
            svgY = laneMeta.svg_y + 4;
        } else if (t.status === 'in_yard' || t.status === 'loading') {
            svgX = 685 + (idx % 2) * 38;
            svgY = 48 + idx * 18;
        }

        const p = svgTo3D(svgX, svgY);
        const cabPalette = [0x0284c7, 0x0f766e, 0xd97706, 0x4f46e5, 0xe11d48];
        const g = createCompactRealisticTruck3D(cabPalette[idx % cabPalette.length]);
        g.position.set(p.x, 0, p.z);
        g.rotation.y = rotY;

        const hasBox = Boolean(t.container_number);
        if (hasBox) {
            const box = createTwin3DContainerBox(12.0, 2.5, 2.35, 0x2563eb, false, (t.target_block === 'REEFER'), false);
            box.position.set(-0.8, 2.55, 0);
            g.add(box);
        }
        twinGateTrucksGroup.add(g);
    });
}

function toggleTwin3DNightMode() {
    isTwinNightMode = !isTwinNightMode;
    const icon = document.getElementById('iconTwinLight');
    const container = document.getElementById('webglTwinContainer');
    if (!twinScene || !twinDirLight || !twinHemiLight) return;

    if (isTwinNightMode) {
        twinScene.background.setHex(0x070e1a);
        if (twinScene.fog) twinScene.fog.color.setHex(0x070e1a);
        twinDirLight.intensity = 0.58;
        twinDirLight.color.setHex(0x93c5fd);
        twinHemiLight.intensity = 0.44;
        if (twinEnvMeshes.ground) twinEnvMeshes.ground.material.color.setHex(0x0b1324);
        twinEnvMeshes.pads.forEach(p => { if (p && p.material) p.material.color.setHex(0x475569); });
        if (container) container.style.backgroundColor = '#070e1a';
        if (icon) icon.className = 'fa-solid fa-sun text-amber-500';
    } else {
        twinScene.background.setHex(0xcbd9e6);
        if (twinScene.fog) twinScene.fog.color.setHex(0xcbd9e6);
        twinDirLight.intensity = 1.32;
        twinDirLight.color.setHex(0xfffbeb);
        twinHemiLight.intensity = 0.94;
        if (twinEnvMeshes.ground) twinEnvMeshes.ground.material.color.setHex(0xb8c4d0);
        twinEnvMeshes.pads.forEach(p => { if (p && p.material) p.material.color.setHex(0xffffff); });
        if (container) container.style.backgroundColor = '#cbd5e1';
        if (icon) icon.className = 'fa-solid fa-moon text-sky-700';
    }
}

// =========================================================================
// 10. INSPECTOR OBJEK 3D (RAYCASTING KLIK MHE, KONTAINER YARD, & PALET CFS)
// =========================================================================
function inspectTwinUnit(unitKey) {
    const card = document.getElementById('twin3DInspectorCard');
    const title = document.getElementById('inspTitle');
    const body = document.getElementById('inspBody');
    if (!card || !title || !body) return;

    const eqId = KEY_TO_EQUIP_ID[unitKey] || (unitKey === 'truck' ? 'TRUCK' : unitKey);

    if (eqId === 'TRUCK') {
        const t = (currentTwinState.physical && currentTwinState.physical.trucks && currentTwinState.physical.trucks[0])
            ? currentTwinState.physical.trucks[0]
            : { license_plate: '-', container_number: '-', status: 'standby', weight_gross: 0 };
        title.textContent = t.license_plate !== '-' ? `TRUK ${t.license_plate}` : 'TRUK STANDBY';
        body.innerHTML = `
            <div>Kontainer: <strong class="text-white">${t.container_number || '-'}</strong></div>
            <div>Status: <strong class="text-emerald-400 uppercase">${t.status}</strong></div>
            <div>Berat VGM: <strong class="text-amber-300">${Number(t.weight_gross || 0).toLocaleString('id-ID')} kg</strong></div>
        `;
    } else {
        const eq = (currentTwinState.physical && currentTwinState.physical.equipment && currentTwinState.physical.equipment[eqId])
            ? currentTwinState.physical.equipment[eqId]
            : { id: eqId, brand: 'Kalmar MHE', operator: 'Operator Siaga', status: 'idle', gps_x: 350, gps_y: 300, fuel_percent: 85, carried_container: null };
        title.textContent = `${eq.id} • ${eq.brand || 'Kalmar'}`;
        body.innerHTML = `
            <div>Operator: <strong class="text-white">${eq.operator}</strong></div>
            <div>Status: <strong class="text-emerald-400 uppercase">${eq.status}</strong></div>
            <div>Koordinat: <strong class="text-cyan-300">X: ${Math.round(eq.gps_x)}, Y: ${Math.round(eq.gps_y)}</strong></div>
            <div>Muatan Aktif: <strong class="text-amber-300">${eq.carried_container || 'Kosong (Unlocked)'}</strong></div>
            <div>Energi/BBM: <strong class="text-white">${eq.fuel_percent}%</strong></div>
        `;
    }
    card.classList.remove('hidden');
}

function inspectTwinSlotOrPallet(userData) {
    const card = document.getElementById('twin3DInspectorCard');
    const title = document.getElementById('inspTitle');
    const body = document.getElementById('inspBody');
    if (!card || !title || !body) return;

    if (userData.palletData) {
        const p = userData.palletData;
        const stLbl = (p.status === 'DISPATCHED') ? 'SUDAH DIAMBIL' : 'SIAP DIAMBIL';
        title.textContent = `KARGO LCL • ${p.pallet_code}`;
        body.innerHTML = `
            <div>Status Gudang: <strong class="text-emerald-400">${stLbl}</strong></div>
            <div>GS1 SSCC-18: <strong class="text-amber-300">${p.sscc_barcode || '-'}</strong></div>
            <div>Asal / Ref: <strong class="text-white">${p.container_number}</strong></div>
            <div>Kargo: <strong class="text-slate-200">${p.cargo_description}</strong></div>
            <div>Berat / Vol: <strong class="text-cyan-300">${Number(p.weight_kg || 0).toLocaleString('id-ID')} kg • ${p.volume_cbm} CBM</strong></div>
            <div>Pemilik: <strong class="text-white">${p.consignee}</strong></div>
        `;
        card.classList.remove('hidden');
    } else if (userData.cfsContainerData) {
        const c = userData.cfsContainerData;
        const mLbl = c.mode_label || (c.operation_type === 'STUFFING' ? 'AMBIL LCL' : 'BONGKAR LCL');
        title.textContent = `RAMPA ${c.ramp_no} • ${mLbl}`;
        body.innerHTML = `
            <div>Truk Sandar: <strong class="text-amber-300">${c.truck_plate || 'Truk LCL'}</strong></div>
            <div>Kontainer / Ref: <strong class="text-white">${c.container_number}</strong></div>
            <div>Status Rampa: <strong class="text-emerald-400">${mLbl} (${c.status})</strong></div>
            <div>Dokumen: <strong class="text-cyan-300">${c.bl_number || '-'}</strong></div>
            <div>Pemilik Barang: <strong class="text-slate-200">${c.consignee}</strong></div>
        `;
        card.classList.remove('hidden');
    } else if (userData.slotData) {
        const s = userData.slotData;
        title.textContent = `KONTAINER ${s.container_number}`;
        body.innerHTML = `
            <div>Slot Yard: <strong class="text-cyan-300">Blok ${s.block}-${s.bay}-${s.row}-T${s.tier}</strong></div>
            <div>Tipe / Berat: <strong class="text-white">${(s.type || 'dry').toUpperCase()} • ${Number(s.weight || 0).toLocaleString('id-ID')} kg</strong></div>
            <div>Bea Cukai: <strong class="text-emerald-400">${s.customs}</strong></div>
            <div>Pemilik: <strong class="text-slate-200">${s.owner || '-'}</strong></div>
        `;
        card.classList.remove('hidden');
    }
}

function close3DInspector() {
    const card = document.getElementById('twin3DInspectorCard');
    if (card) card.classList.add('hidden');
}

function onTwinCanvasClick(e) {
    if (!twinRaycaster || !twinCamera || !twinRenderer) return;
    // Ignore camera orbit drags (> 6px movement between pointerdown and click)
    if (Math.hypot(e.clientX - (twinPointerDownPos.x || e.clientX), e.clientY - (twinPointerDownPos.y || e.clientY)) > 6) {
        return;
    }

    const rect = twinRenderer.domElement.getBoundingClientRect();
    twinMouse.x = ((e.clientX - rect.left) / rect.width) * 2 - 1;
    twinMouse.y = -((e.clientY - rect.top) / rect.height) * 2 + 1;

    twinRaycaster.setFromCamera(twinMouse, twinCamera);
    const allTargets = twinInteractableMeshes.concat(twinDynamicSlotMeshes, twinZoneHitMeshes);
    const intersects = twinRaycaster.intersectObjects(allTargets, true);
    if (intersects.length > 0) {
        const hit = intersects[0].object;
        const ud = hit.userData || {};

        // 1. Clicked a specific Container, CFS Pallet, or Dock Container -> inspect + open live Zone Blueprint!
        if (ud.palletData) {
            inspectTwinSlotOrPallet(ud);
            openTwinZoneBlueprint('CFS', 'CFS', { pallet: ud.palletData });
            return;
        }
        if (ud.cfsContainerData) {
            inspectTwinSlotOrPallet(ud);
            openTwinZoneBlueprint('CFS', 'CFS', { dockContainer: ud.cfsContainerData });
            return;
        }
        if (ud.slotData) {
            inspectTwinSlotOrPallet(ud);
            const s = ud.slotData;
            if (s.status === 'on_rail' || ud.zoneType === 'RAIL') {
                openTwinZoneBlueprint('RAIL', 'RAIL', { container: s });
            } else if (s.status === 'in_transit' || ud.zoneType === 'GATE') {
                openTwinZoneBlueprint('GATE', 'GATE', { container: s });
            } else {
                openTwinZoneBlueprint('YARD_BLOCK', String(s.block || 'A').toUpperCase(), {
                    bay: s.bay,
                    container: s
                });
            }
            return;
        }

        // 2. Clicked an MHE unit (Reach Stacker, RTG, Forklift, Shuttle, Truck)
        if (ud.parentUnit) {
            const key = EQUIP_ID_TO_KEY[ud.parentUnit] || (ud.parentUnit === 'TRUCK' ? 'truck' : 'rs02');
            inspectTwinUnit(key);
            return;
        }

        // 3. Clicked a 3D Empty Ghost Slot or Architectural Zone (Yard Pad, CFS Warehouse, Gate Plaza, Rail Siding)
        if (ud.zoneType) {
            openTwinZoneBlueprint(ud.zoneType, ud.zoneId || ud.zoneType, {
                emptySlotAddr: ud.emptySlotAddr || null
            });
        }
    }
}

let lastHoverRaycastTs = 0;
function onTwinCanvasHover(e) {
    const canvas = e.currentTarget;
    const rect = canvas.getBoundingClientRect();
    const relX = Math.round(((e.clientX - rect.left) / rect.width) * 1200);
    const relY = Math.round(((e.clientY - rect.top) / rect.height) * 760);
    const hoverEl = document.getElementById('canvasGpsHover');

    const now = performance.now();
    if (twinRaycaster && twinCamera && (now - lastHoverRaycastTs) > 55) {
        lastHoverRaycastTs = now;
        twinMouse.x = ((e.clientX - rect.left) / rect.width) * 2 - 1;
        twinMouse.y = -((e.clientY - rect.top) / rect.height) * 2 + 1;
        twinRaycaster.setFromCamera(twinMouse, twinCamera);
        const hits = twinRaycaster.intersectObjects(twinInteractableMeshes.concat(twinDynamicSlotMeshes, twinZoneHitMeshes), true);
        if (hits.length > 0) {
            const ud = hits[0].object.userData || {};
            canvas.style.cursor = 'pointer';
            if (hoverEl) {
                if (ud.slotData) {
                    hoverEl.textContent = `Kontainer ${ud.slotData.container_number} (Blok ${ud.slotData.block}-${ud.slotData.bay}-${ud.slotData.row}-T${ud.slotData.tier}) • Klik Desain`;
                } else if (ud.palletData) {
                    hoverEl.textContent = `Kargo LCL ${ud.palletData.pallet_code} (Siap Diambil) • Klik Detail Gudang`;
                } else if (ud.cfsContainerData) {
                    hoverEl.textContent = `Rampa ${ud.cfsContainerData.ramp_no}: ${ud.cfsContainerData.mode_label || 'LCL'} (${ud.cfsContainerData.truck_plate || ud.cfsContainerData.container_number}) • Klik Detail`;
                } else if (ud.emptySlotAddr) {
                    hoverEl.textContent = `${ud.emptySlotAddr} • Klik Desain Slot`;
                } else if (ud.zoneLabel) {
                    hoverEl.textContent = `${ud.zoneLabel} • Klik Buka Desain`;
                } else if (ud.parentUnit) {
                    hoverEl.textContent = `Unit MHE: ${ud.parentUnit} • Klik Telemetri`;
                } else {
                    hoverEl.textContent = `Koordinat: (X: ${relX}, Y: ${relY})`;
                }
            }
            return;
        }
        canvas.style.cursor = 'grab';
    }

    if (hoverEl && canvas.style.cursor !== 'pointer') {
        hoverEl.textContent = `Koordinat: (X: ${relX}, Y: ${relY})`;
    }
}

// =========================================================================
// 11. DISPATCH PERINTAH GERAK ALAT REAL-TIME, STEP 1-6, & AKTIVITAS CFS/YARD
// =========================================================================
function dispatchEquipmentMoveZone(zoneName, targetX, targetY) {
    const select = document.getElementById('dispatchEquipSelect');
    const eqId = select ? select.value : 'RS-02';
    if (eqId === 'RTG-01' || eqId === 'CDP-TT-01' || eqId === 'CDP-TT-02') {
        twinRailManualHoldUntil = Date.now() + 10000;
    }
    lastActiveEquipId = eqId;

    const formData = new URLSearchParams();
    formData.append('action', 'move_equipment');
    formData.append('equipment_id', eqId);
    formData.append('gps_x', targetX);
    formData.append('gps_y', targetY);
    formData.append('status', 'operating');

    fetch('api/edge_simulator.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData.toString()
    })
    .then(res => res.json())
    .then(() => {
        fetch('api/stream_twin.php?poll=1&force=1')
            .then(r => r.json())
            .then(st => applyTwinStateUpdate(st, false));
    });
}

let currentTwinAnomalyCtx = null;
let lastTwinBaSlip = null;

function printTwinBaSlip() {
    if (!lastTwinBaSlip) return;
    if (typeof CIDPPrint !== 'undefined' && typeof CIDPPrint.printBeritaAcaraSop === 'function') {
        CIDPPrint.printBeritaAcaraSop(lastTwinBaSlip);
    } else if (lastTwinBaSlip.ba_number) {
        window.open('document.php?type=ba_sop&ba=' + encodeURIComponent(lastTwinBaSlip.ba_number), '_blank');
    }
}

function syncTwinLiveState(btn) {
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="ti ti-loader-2 animate-spin text-sm"></i> <span>Menyinkronkan...</span>';
    }
    fetch('api/stream_twin.php?poll=1&force=1')
        .then(r => r.json())
        .then(st => {
            applyTwinStateUpdate(st, false);
            if (typeof spawnTwinFloatingToast === 'function') {
                spawnTwinFloatingToast('TELEMETRI LIVE', 'Snapshot real-time dari database berhasil disinkronkan.', 'cyan');
            }
        })
        .finally(() => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="ti ti-refresh text-sm"></i> <span>Sinkronkan Live</span>';
            }
        });
}

function resolveTwinAnomaly(decision) {
    if (!currentTwinAnomalyCtx) return;
    fetch('api/demo_control.php?action=handle_anomaly', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            decision: decision,
            dlq_id: currentTwinAnomalyCtx.dlq_id || 0,
            pre_gate_code: currentTwinAnomalyCtx.pre_gate_code || '',
            anomaly_code: currentTwinAnomalyCtx.anomaly_code || '',
            container_number: currentTwinAnomalyCtx.container_number || '',
            truck_plate: currentTwinAnomalyCtx.truck_plate || ''
        })
    })
    .then(res => res.json())
    .then(d => {
        document.getElementById('twinAnomalyBanner')?.classList.add('hidden');
        const slipBanner = document.getElementById('twinBaSlipBanner');
        if (slipBanner && d.slip) {
            lastTwinBaSlip = d.slip;
            const isRes = decision !== 'reject';
            document.getElementById('twinBaNo').textContent = d.slip.ba_number || '-';
            document.getElementById('twinBaTitle').textContent = `${d.slip.decision_label} • ${d.slip.truck_plate || ''} (${d.slip.container_number || ''})`;
            document.getElementById('twinBaDesc').textContent = d.slip.action_taken || d.message || '-';
            const icon = document.getElementById('twinBaIcon');
            if (icon) {
                icon.className = 'w-8 h-8 rounded-xl text-white flex items-center justify-center text-sm shrink-0 ' + (isRes ? 'bg-emerald-600' : 'bg-rose-600');
                icon.innerHTML = isRes ? '<i class="fa-solid fa-file-circle-check"></i>' : '<i class="fa-solid fa-file-circle-xmark"></i>';
            }
            slipBanner.classList.remove('hidden');
        }
        spawnTwinFloatingToast(d.ba_number || 'SOP SELESAI', d.message || 'Keputusan SOP diterapkan', decision === 'reject' ? 'amber' : 'cyan');
        fetch('api/stream_twin.php?poll=1&force=1')
            .then(r => r.json())
            .then(st => applyTwinStateUpdate(st, false));
    });
}

// =========================================================================
// 12. FUNGSI PENDUKUNG 2D SVG & TICKER LOG
// =========================================================================
function renderBlockSlots(slots) {
    const blocks = { 'A': 'slotsBlockA', 'B': 'slotsBlockB', 'C': 'slotsBlockC', 'D': 'slotsBlockD', 'E': 'slotsBlockDG', 'REEFER': 'slotsBlockReefer' };
    Object.values(blocks).forEach(id => {
        const el = document.getElementById(id);
        if (el) el.innerHTML = '';
    });

    slots.forEach(slot => {
        const blkId = blocks[slot.block ? slot.block.toUpperCase() : 'A'];
        const container = document.getElementById(blkId);
        if (!container) return;

        const bay = parseInt(slot.bay || '1', 10);
        const x = ((bay - 1) % 4) * 40;
        const y = Math.floor((bay - 1) / 4) * 32;

        let fill = '#2563eb';
        if (slot.type === 'reefer') fill = '#06b6d4';
        else if (slot.type === 'dg') fill = '#dc2626';
        else if (slot.type === 'empty') fill = '#64748b';

        let stroke = '#1d4ed8';
        if (slot.customs === 'SPPB_CLEARED') stroke = '#10b981';

        const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        g.setAttribute('transform', `translate(${x}, ${y})`);
        g.style.cursor = 'pointer';
        g.onmouseover = (e) => showCanvasTooltip(e, slot);
        g.onmouseout = hideCanvasTooltip;

        g.innerHTML = `
            <rect width="36" height="26" fill="${fill}" stroke="${stroke}" stroke-width="1.5" rx="2" />
            <text x="18" y="16" fill="#fff" font-size="7" font-weight="bold" font-family="monospace" text-anchor="middle">${slot.container_number.substring(0, 4)}</text>
        `;
        container.appendChild(g);
    });
}

function fmtTwinEventWib(rawTs) {
    if (!rawTs) return '';
    const m = String(rawTs).match(/^(\d{4})-(\d{2})-(\d{2})[T\s](\d{2}:\d{2}:\d{2})/);
    if (m) return `${m[3]}/${m[2]} ${m[4]} WIB`;
    return String(rawTs) + ' WIB';
}

function nowTwinWibLabel() {
    try {
        const d = new Date();
        const dd = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', day: '2-digit', month: '2-digit' }).format(d);
        const tt = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(d);
        return `${dd} ${tt} WIB`;
    } catch (_) {
        return new Date().toTimeString().slice(0, 8) + ' WIB';
    }
}

function renderEventTicker(events) {
    const stream = document.getElementById('hardwareEventStream');
    if (!stream) return;
    const list = Array.isArray(events) ? events : [];
    stream.innerHTML = list.slice(0, 6).map(ev => `
        <div class="flex items-center justify-between p-2 rounded-lg bg-slate-50 border border-slate-200/70 hover:bg-orange-50/50 transition-colors">
            <div class="flex items-center gap-2.5 truncate">
                <span class="px-2 py-0.5 rounded text-[9.5px] font-bold uppercase bg-slate-200 text-slate-700">
                    ${ev.event_type}
                </span>
                <span class="font-bold text-slate-900">${ev.container_number || '-'}</span>
                <span class="text-slate-500 truncate">${ev.notes || ''}</span>
            </div>
            <div class="flex items-center gap-3 shrink-0 text-[11px] text-slate-400">
                ${parseFloat(ev.billable_amount) > 0 ? `<span class="text-emerald-600 font-bold">+Rp ${Number(ev.billable_amount).toLocaleString('id-ID')}</span>` : ''}
                <span>${fmtTwinEventWib(ev.created_at) || nowTwinWibLabel()}</span>
            </div>
        </div>
    `).join('');

    const lastTime = document.getElementById('lastEventTime');
    if (lastTime) {
        lastTime.textContent = (list[0] && list[0].created_at) ? fmtTwinEventWib(list[0].created_at) : nowTwinWibLabel();
    }
}

function zoomCanvas(factor) {
    canvasScale = Math.max(0.6, Math.min(3.0, canvasScale * factor));
    applyCanvasTransform();
}

function resetCanvasView() {
    canvasScale = 1.0;
    canvasTranslateX = 0;
    canvasTranslateY = 0;
    applyCanvasTransform();
}

function applyCanvasTransform() {
    const svg = document.getElementById('twinSvg');
    const disp = document.getElementById('zoomLevelDisplay');
    if (svg) svg.style.transform = `translate(${canvasTranslateX}px, ${canvasTranslateY}px) scale(${canvasScale})`;
    if (disp) disp.textContent = Math.round(canvasScale * 100) + '%';
}

function handleCanvasMouseMove(e) {
    const rect = e.currentTarget.getBoundingClientRect();
    const x = Math.round((e.clientX - rect.left) / canvasScale);
    const y = Math.round((e.clientY - rect.top) / canvasScale);
    const hoverEl = document.getElementById('canvasGpsHover');
    if (hoverEl) hoverEl.textContent = `Koordinat: (X: ${x}, Y: ${y})`;
}

function showCanvasTooltip(e, slot) {
    const tooltip = document.getElementById('canvasTooltip');
    if (!tooltip) return;
    tooltip.innerHTML = `
        <div class="font-bold text-orange-400">${slot.container_number}</div>
        <div class="text-[10px] text-slate-300">Slot: Blok ${slot.block}-${slot.bay}-${slot.row}-${slot.tier}</div>
        <div class="text-[10px] text-slate-300">Tipe: ${(slot.type || 'dry').toUpperCase()} • Berat: ${Number(slot.weight || 0).toLocaleString('id-ID')} kg</div>
        <div class="text-[10px] text-emerald-400 font-bold">Bea Cukai: ${slot.customs}</div>
    `;
    tooltip.classList.remove('hidden');
    tooltip.style.left = (e.pageX + 15) + 'px';
    tooltip.style.top = (e.pageY + 10) + 'px';
}

function showCfsPalletTooltip(e, p) {
    const tooltip = document.getElementById('canvasTooltip');
    if (!tooltip) return;
    const stLbl = (p.status === 'DISPATCHED') ? 'SUDAH DIAMBIL' : 'SIAP DIAMBIL';
    tooltip.innerHTML = `
        <div class="font-bold text-emerald-400">${escapeHtmlTwin(p.pallet_code || 'LCL')} • ${stLbl}</div>
        <div class="text-[10px] text-amber-300">SSCC-18: ${escapeHtmlTwin(p.sscc_barcode || '-')}</div>
        <div class="text-[10px] text-slate-300">${escapeHtmlTwin(p.cargo_description || 'Kargo LCL')} (${Number(p.weight_kg || 0).toLocaleString('id-ID')} kg • ${p.volume_cbm || 0} CBM)</div>
        <div class="text-[10px] text-slate-400">Asal/Ref: ${escapeHtmlTwin(p.container_number || '-')} • ${escapeHtmlTwin(p.consignee || '-')}</div>
    `;
    tooltip.classList.remove('hidden');
    tooltip.style.left = (e.pageX + 15) + 'px';
    tooltip.style.top = (e.pageY + 10) + 'px';
}

function hideCanvasTooltip() {
    const tooltip = document.getElementById('canvasTooltip');
    if (tooltip) tooltip.classList.add('hidden');
}

// =========================================================================
// 13. TOS WORK QUEUES & INTERACTIVE BAY PLAN RENDERER (MATCHING REFERENCE)
// =========================================================================
function escapeHtmlTwin(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function getBlockCameraPreset(blk) {
    const b = String(blk || '').toUpperCase();
    if (b === 'CFS') return 'cfs';
    if (b === 'GATE') return 'gate';
    if (b === 'RAIL') return 'rail';
    if (b === 'REEFER' || b === 'E' || b === 'DG' || b === 'EMPTY') return 'reefer';
    return 'yard';
}

function setBayPlanFilter(filterKey) {
    twinBayPlanFilter = filterKey || 'all';
    ['all', 'yard', 'special', 'facility'].forEach(k => {
        const btn = document.getElementById(`bpTab-${k}`);
        if (!btn) return;
        btn.className = (k === twinBayPlanFilter)
            ? 'px-2 py-0.5 rounded-md bg-white text-slate-900 shadow-2xs cursor-pointer'
            : 'px-2 py-0.5 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer';
    });
    if (currentTwinState && currentTwinState.physical) {
        renderTosBayPlan(currentTwinState.physical);
    }
}

function renderTosEquipmentQueues(queues) {
    const listEl = document.getElementById('tosEquipmentQueuesList');
    const totalPill = document.getElementById('tosTotalQueueMoves');
    if (!listEl) return;

    const entries = Object.entries(queues || {});
    if (entries.length === 0) {
        listEl.innerHTML = '<div class="py-3 text-center text-slate-400 text-[11px] font-mono">Belum ada antrean aktif</div>';
        if (totalPill) totalPill.textContent = '0 Moves';
        return;
    }

    let grandMoves = 0;
    const badgePalette = {
        sky:     'text-sky-700 bg-sky-50 border-sky-200',
        indigo:  'text-indigo-700 bg-indigo-50 border-indigo-200',
        purple:  'text-purple-700 bg-purple-50 border-purple-200',
        orange:  'text-orange-700 bg-orange-50 border-orange-200',
        cyan:    'text-cyan-700 bg-cyan-50 border-cyan-200',
        emerald: 'text-emerald-700 bg-emerald-50 border-emerald-200',
        teal:    'text-teal-700 bg-teal-50 border-teal-200',
        slate:   'text-slate-700 bg-slate-100 border-slate-300'
    };

    listEl.innerHTML = entries.map(([qKey, q]) => {
        const totalMoves = Number(q.total_moves ?? (q.jobs || []).length);
        grandMoves += totalMoves;
        const jobs = q.jobs || [];
        const hasActive = jobs.some(j => j.mode === 'ACTIVE');
        const camPreset = q.cam || 'overview';
        const palette = badgePalette[q.color] || badgePalette.sky;

        const pillsHtml = jobs.length > 0
            ? jobs.map((j, idx) => {
                let cls = 'border-slate-200 bg-slate-50 text-slate-600 hover:bg-slate-100';
                let dot = '';
                if (j.mode === 'ACTIVE') {
                    cls = 'border-2 border-orange-500 bg-orange-50 text-orange-950 font-extrabold shadow-2xs';
                    dot = '<span class="w-1.5 h-1.5 rounded-full bg-orange-500 animate-ping shrink-0"></span>';
                } else if (j.mode === 'READY_LOAD') {
                    cls = 'border border-emerald-400 bg-emerald-50/90 text-emerald-900 font-bold hover:bg-emerald-100';
                    dot = '<span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0"></span>';
                } else if (j.mode === 'HOLD') {
                    cls = 'border border-rose-400 bg-rose-50 text-rose-900 font-bold';
                    dot = '<span class="w-1.5 h-1.5 rounded-full bg-rose-600 shrink-0"></span>';
                }
                const targetBlk = escapeHtmlTwin(j.block || q.zone || 'A');
                const targetCnt = escapeHtmlTwin(j.container || '');
                return `
                    <button type="button" onclick="focusFromQueueJob('${targetBlk}', '${targetCnt}')"
                        class="px-2 py-1 rounded-md text-[10px] font-mono whitespace-nowrap inline-flex items-center gap-1 transition cursor-pointer shrink-0 ${cls}"
                        title="${escapeHtmlTwin(j.container)} • ${escapeHtmlTwin(j.slot)} (${escapeHtmlTwin(j.mode)})">
                        <span class="text-slate-400 font-semibold">${idx + 1}</span>
                        ${dot}
                        <span>${escapeHtmlTwin(j.label)}</span>
                    </button>
                `;
            }).join('')
            : '<span class="text-[10px] font-mono text-slate-400 italic">Standby — Menunggu Work Order</span>';

        return `
            <div class="py-2 flex items-center gap-2.5">
                <button type="button" onclick="setTwin3DCamera('${escapeHtmlTwin(camPreset)}'); inspectTwinUnit('${escapeHtmlTwin(EQUIP_ID_TO_KEY[q.id] || 'rs02')}');"
                    class="w-24 sm:w-28 shrink-0 text-left group cursor-pointer">
                    <div class="flex items-center gap-1.5">
                        <span class="px-1.5 py-0.5 rounded border text-[10px] font-black font-mono ${palette} group-hover:brightness-95">${escapeHtmlTwin(q.id)}</span>
                        ${hasActive ? '<span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse" title="Aktif Beroperasi"></span>' : ''}
                    </div>
                    <div class="text-[9.5px] font-mono text-slate-500 mt-0.5 truncate">${totalMoves} jobs • ${escapeHtmlTwin(q.zone)}</div>
                </button>
                <div class="flex-1 flex items-center gap-1.5 overflow-x-auto tos-scroll pb-0.5">
                    ${pillsHtml}
                </div>
            </div>
        `;
    }).join('');

    if (totalPill) {
        totalPill.textContent = `${entries.length} Unit • ${grandMoves} Antrean`;
    }
}

function renderTosBayPlan(physical) {
    const gridEl = document.getElementById('tosBayPlanGrid');
    const summaryEl = document.getElementById('bayPlanSummaryPill');
    if (!gridEl) return;

    const activeSlots = physical.active_slots || [];
    const inTransit = physical.in_transit_containers || [];
    const onRail = physical.on_rail_containers || [];
    const trains = physical.trains || [];

    const allBlocks = [
        { key: 'A',      title: 'BLOK A',      sub: 'Ekspor',       group: 'yard',     cols: 6, tiers: 4, cam: 'yard' },
        { key: 'B',      title: 'BLOK B',      sub: 'Impor',        group: 'yard',     cols: 6, tiers: 4, cam: 'yard' },
        { key: 'C',      title: 'BLOK C',      sub: 'Domestik',     group: 'yard',     cols: 6, tiers: 4, cam: 'yard' },
        { key: 'D',      title: 'BLOK D',      sub: 'Buffer',       group: 'yard',     cols: 6, tiers: 4, cam: 'yard' },
        { key: 'REEFER', title: 'REEFER 380V', sub: 'Cold Chain',   group: 'special',  cols: 6, tiers: 3, cam: 'reefer' },
        { key: 'EDG',    title: 'BLOK E / DG', sub: 'Behandle',     group: 'special',  cols: 6, tiers: 3, cam: 'reefer' },
        { key: 'EMPTY',  title: 'EMPTY DEPOT', sub: 'Kosong',       group: 'special',  cols: 6, tiers: 3, cam: 'reefer' },
        { key: 'RAIL',   title: 'RAIL KA',     sub: 'Pasoso',       group: 'facility', cols: 6, tiers: 3, cam: 'rail' },
        { key: 'CFSGATE',title: 'CFS & GATE',  sub: 'Ramp/Transit', group: 'facility', cols: 6, tiers: 3, cam: 'cfs' }
    ];

    const visibleBlocks = allBlocks.filter(b => twinBayPlanFilter === 'all' || b.group === twinBayPlanFilter);

    // Bucket containers cleanly per Bay Plan Card
    const buckets = { A: [], B: [], C: [], D: [], REEFER: [], EDG: [], EMPTY: [], RAIL: [], CFSGATE: [] };
    activeSlots.forEach(s => {
        const blk = String(s.block || 'A').toUpperCase();
        if (blk === 'E' || blk === 'DG') buckets.EDG.push(s);
        else if (blk === 'CFS') buckets.CFSGATE.push(s);
        else if (buckets[blk]) buckets[blk].push(s);
        else buckets.A.push(s);
    });
    inTransit.forEach(t => buckets.CFSGATE.push(t));
    onRail.forEach(r => buckets.RAIL.push(r));

    let totalUnload = inTransit.length;
    let totalLoad = 0;
    let totalHold = 0;

    gridEl.innerHTML = visibleBlocks.map(def => {
        const items = buckets[def.key] || [];
        let uCnt = 0, lCnt = 0, hCnt = 0, sCnt = 0;
        items.forEach(it => {
            if (it.role_flow === 'unload_in') uCnt++;
            else if (it.role_flow === 'load_out') lCnt++;
            else if (it.role_flow === 'hold') hCnt++;
            else sCnt++;
        });
        totalLoad += lCnt;
        totalHold += hCnt;

        // Place items cleanly into a cols x tiers visual matrix (Tier 1 at bottom, Tier N at top)
        const matrix = Array.from({ length: def.tiers }, () => Array(def.cols).fill(null));
        items.slice(0, def.tiers * def.cols).forEach((item, i) => {
            let tIdx = (parseInt(item.tier || '0', 10) || 0) - 1;
            let cIdx = ((parseInt(item.bay || '1', 10) || 1) - 1 + ((parseInt(item.row || '1', 10) || 1) - 1) * 2) % def.cols;
            if (tIdx < 0 || tIdx >= def.tiers || isNaN(tIdx)) {
                tIdx = Math.floor(i / def.cols) % def.tiers;
                cIdx = i % def.cols;
            }
            // Prevent overlap inside visual cell by finding nearest free column at that tier or next tier
            if (matrix[tIdx][cIdx]) {
                let placed = false;
                for (let step = 0; step < def.tiers * def.cols; step++) {
                    const tryT = (tIdx + Math.floor((cIdx + step) / def.cols)) % def.tiers;
                    const tryC = (cIdx + step) % def.cols;
                    if (!matrix[tryT][tryC]) {
                        matrix[tryT][tryC] = item;
                        placed = true;
                        break;
                    }
                }
                if (!placed) matrix[tIdx][cIdx] = item;
            } else {
                matrix[tIdx][cIdx] = item;
            }
        });

        // Build rows top-down (Highest Tier on top, Tier 1 resting on base bar like ship/yard cross-section)
        let rowsHtml = '';
        for (let t = def.tiers - 1; t >= 0; t--) {
            let cellsHtml = '';
            for (let c = 0; c < def.cols; c++) {
                const cellItem = matrix[t][c];
                if (cellItem) {
                    let colorCls = 'bg-slate-500 border-slate-600';
                    if (cellItem.role_flow === 'unload_in') colorCls = 'bg-orange-500 border-orange-600';
                    else if (cellItem.role_flow === 'load_out') colorCls = 'bg-emerald-500 border-emerald-600';
                    else if (cellItem.role_flow === 'hold') colorCls = 'bg-rose-600 border-rose-700 animate-pulse';

                    const payloadAttr = escapeHtmlTwin(JSON.stringify(cellItem));
                    cellsHtml += `<button type="button" data-slot="${payloadAttr}" onmouseenter="showBayPlanCellTooltip(event, this)" onmouseleave="hideBayPlanCellTooltip()" onclick="focusFromBayPlan(this, '${def.cam}', '${def.key}')" class="tos-bay-cell w-3.5 h-3.5 rounded-[2px] border cursor-pointer ${colorCls}"></button>`;
                } else {
                    const emptyAddr = `${def.title} • Bay 0${c + 1} • Tier ${t + 1} (Kosong)`;
                    cellsHtml += `<button type="button" onmouseenter="showEmptySlotTooltip(event, '${escapeHtmlTwin(emptyAddr)}')" onmouseleave="hideBayPlanCellTooltip()" onclick="openBlueprintFromBayCard('${def.key}', '${escapeHtmlTwin(emptyAddr)}')" class="tos-bay-cell w-3.5 h-3.5 rounded-[2px] border border-slate-300 bg-white hover:border-emerald-500 cursor-pointer"></button>`;
                }
            }
            rowsHtml += `<div class="flex items-center justify-center gap-0.5">${cellsHtml}</div>`;
        }

        const rightBadge = hCnt > 0
            ? `<span class="text-rose-600 font-extrabold">H:${hCnt}</span> <span class="text-emerald-600">L:${lCnt}</span>`
            : `<span class="text-orange-600">U:${uCnt}</span> <span class="text-slate-300">&bull;</span> <span class="text-emerald-600">L:${lCnt}</span>`;

        return `
            <div class="p-2 rounded-xl bg-slate-50/80 border border-slate-200/90 hover:border-blue-400 transition flex flex-col justify-between">
                <div class="flex items-center justify-between gap-1 mb-1.5">
                    <button type="button" onclick="openBlueprintFromBayCard('${def.key}')" class="text-[10px] font-black text-slate-900 hover:text-[#0170b9] truncate cursor-pointer flex items-center gap-1" title="Buka Desain Slot ${def.title}">
                        <span>${def.title}</span>
                        <i class="fa-solid fa-up-right-from-square text-[8px] text-[#0170b9]"></i>
                    </button>
                    <span class="text-[9.5px] font-mono font-bold whitespace-nowrap">${rightBadge}</span>
                </div>
                <div class="flex flex-col gap-0.5 py-1 border-b-2 border-slate-400/70 bg-white/70 rounded-t px-1">
                    ${rowsHtml}
                </div>
                <div class="flex items-center justify-between text-[9px] text-slate-400 font-mono mt-1">
                    <span>${def.sub}</span>
                    <span class="font-bold text-slate-600">${items.length} unit</span>
                </div>
            </div>
        `;
    }).join('');

    if (summaryEl) {
        const kaLoaded = trains.slice(0, 2).reduce((acc, t) => acc + Number(t.loaded_wagons || 0), 0);
        summaryEl.textContent = `${activeSlots.length} Yard • ${inTransit.length} Transit • ${onRail.length} Rail (${kaLoaded} Grb)`;
    }
}

function showBayPlanCellTooltip(e, el) {
    const tip = document.getElementById('bayPlanHoverTooltip');
    if (!tip || !el || !el.dataset.slot) return;
    try {
        const s = JSON.parse(el.dataset.slot);
        const flowText = s.role_flow === 'unload_in' ? 'UNLOAD INBOUND'
            : (s.role_flow === 'load_out' ? 'LOAD OUTBOUND (CLEARED)'
            : (s.role_flow === 'hold' ? 'HOLD / INTERLOCK' : 'STORED IN YARD'));
        const flowCls = s.role_flow === 'unload_in' ? 'text-orange-400'
            : (s.role_flow === 'load_out' ? 'text-emerald-400'
            : (s.role_flow === 'hold' ? 'text-rose-400' : 'text-slate-300'));
        const addr = `Blok ${s.block || '-'} • Bay ${s.bay || '-'} • Row ${s.row || '-'} • Tier ${s.tier || '-'}`;
        tip.innerHTML = `
            <div class="font-extrabold text-white">${escapeHtmlTwin(s.container_number)}</div>
            <div class="text-[9.5px] font-bold ${flowCls} mt-0.5">${flowText}</div>
            <div class="text-[9.5px] text-cyan-300 mt-1">${escapeHtmlTwin(addr)}</div>
            <div class="text-[9.5px] text-slate-300">${escapeHtmlTwin(s.owner || '-')} • ${Number(s.weight || 0).toLocaleString('id-ID')} kg</div>
            <div class="text-[9px] text-slate-400 mt-0.5">Pabean: ${escapeHtmlTwin(s.customs)} • Billing: ${escapeHtmlTwin(s.billing || '-')}</div>
        `;
        tip.classList.remove('hidden');
        tip.style.left = Math.min(window.innerWidth - 250, e.clientX + 14) + 'px';
        tip.style.top = Math.min(window.innerHeight - 130, e.clientY + 14) + 'px';
    } catch (err) {}
}

function showEmptySlotTooltip(e, addr) {
    const tip = document.getElementById('bayPlanHoverTooltip');
    if (!tip) return;
    tip.innerHTML = `<div class="font-bold text-slate-300">${addr}</div><div class="text-[9.5px] text-slate-400">Siap diisi (Available Slot)</div>`;
    tip.classList.remove('hidden');
    tip.style.left = Math.min(window.innerWidth - 230, e.clientX + 14) + 'px';
    tip.style.top = Math.min(window.innerHeight - 80, e.clientY + 14) + 'px';
}

function hideBayPlanCellTooltip() {
    const tip = document.getElementById('bayPlanHoverTooltip');
    if (tip) tip.classList.add('hidden');
}

function focusFromBayPlan(el, camPreset, bayCardKey = '') {
    try {
        const s = JSON.parse(el.dataset.slot);
        inspectTwinSlotOrPallet({ slotData: s });
        if (s.status === 'on_rail' || bayCardKey === 'RAIL') {
            openTwinZoneBlueprint('RAIL', 'RAIL', { container: s });
        } else if (s.status === 'in_transit') {
            openTwinZoneBlueprint('GATE', 'GATE', { container: s });
        } else if (String(s.block || '').toUpperCase() === 'CFS') {
            openTwinZoneBlueprint('CFS', 'CFS', { container: s });
        } else {
            openTwinZoneBlueprint('YARD_BLOCK', String(s.block || 'A').toUpperCase(), { bay: s.bay, container: s });
        }
    } catch (err) {
        if (activeRenderMode === '3d') setTwin3DCamera(camPreset || 'yard');
    }
}

function openBlueprintFromBayCard(cardKey, emptyAddr = '') {
    const k = String(cardKey || 'A').toUpperCase();
    if (k === 'RAIL') {
        openTwinZoneBlueprint('RAIL', 'RAIL');
    } else if (k === 'CFSGATE') {
        openTwinZoneBlueprint('CFS', 'CFS');
    } else if (k === 'EDG') {
        openTwinZoneBlueprint('YARD_BLOCK', 'E', { emptySlotAddr: emptyAddr });
    } else {
        openTwinZoneBlueprint('YARD_BLOCK', k, { emptySlotAddr: emptyAddr });
    }
}

function focusFromQueueJob(blk, containerNo) {
    if (activeRenderMode === '3d') {
        setTwin3DCamera(getBlockCameraPreset(blk));
    }
    const slots = (currentTwinState.physical && currentTwinState.physical.active_slots) || [];
    const transit = (currentTwinState.physical && currentTwinState.physical.in_transit_containers) || [];
    const onRail = (currentTwinState.physical && currentTwinState.physical.on_rail_containers) || [];
    const match = slots.concat(transit, onRail).find(s => s.container_number === containerNo);
    if (match) {
        inspectTwinSlotOrPallet({ slotData: match });
        if (match.status === 'on_rail') openTwinZoneBlueprint('RAIL', 'RAIL', { container: match });
        else if (match.status === 'in_transit') openTwinZoneBlueprint('GATE', 'GATE', { container: match });
        else openTwinZoneBlueprint('YARD_BLOCK', String(match.block || 'A').toUpperCase(), { bay: match.bay, container: match });
    }
}

// =========================================================================
// 14. INTERAKTIF DESAIN ARSITEKTUR ZONA LIVE (KOSONG VS TERISI REAL-TIME)
//     Mendukung: Yard Blok (A..E, Reefer, DG, Empty), Gudang CFS, Gate 10 Lajur, & Rel KA
// =========================================================================
const activeZoneBlueprintState = {
    isOpen: false,
    isWide: false,
    zoneType: 'YARD_BLOCK',
    zoneId: 'A',
    selectedBay: '01',
    selectedCfsBlock: 'ALL',
    selectedGateLane: '',
    detailHtml: ''
};
var zbCellPayloadStore = {};
var zbCellSeq = 0;
window.zbCellPayloadStore = zbCellPayloadStore;

function registerZbCellPayload(payload) {
    zbCellSeq++;
    const key = `zbc_${zbCellSeq}`;
    zbCellPayloadStore[key] = payload;
    window.zbCellPayloadStore = zbCellPayloadStore;
    return key;
}

function zoomTwinCameraToZone(zoneType, zoneId) {
    if (activeRenderMode !== '3d') return;
    if (zoneType === 'CFS') {
        setTwin3DCamera('cfs');
        return;
    }
    if (zoneType === 'GATE') {
        if (zoneId && zoneId !== 'GATE' && TWIN_GATE_LANE_MAP[zoneId]) {
            focusTwinGateLane(zoneId, true);
        } else {
            setTwin3DCamera('gate');
        }
        return;
    }
    if (zoneType === 'RAIL') {
        setTwin3DCamera('rail');
        return;
    }

    const blockSvgCenters = {
        'A': { x: 270, y: 250, preset: 'yard' },
        'B': { x: 490, y: 250, preset: 'yard' },
        'C': { x: 270, y: 470, preset: 'yard' },
        'D': { x: 490, y: 470, preset: 'yard' },
        'REEFER': { x: 770, y: 250, preset: 'reefer' },
        'E': { x: 770, y: 470, preset: 'reefer' },
        'DG': { x: 790, y: 480, preset: 'reefer' },
        'EMPTY': { x: 1005, y: 250, preset: 'reefer' }
    };
    const b = blockSvgCenters[String(zoneId || 'A').toUpperCase()] || blockSvgCenters['A'];
    const c3d = svgTo3D(b.x, b.y);
    moveTwin3DCamera(
        { x: c3d.x + 24, y: 48, z: c3d.z + 58 },
        { x: c3d.x, y: 3, z: c3d.z },
        b.preset,
        850
    );
}

function openTwinZoneBlueprint(zoneType, zoneId, opts = {}) {
    const zType = String(zoneType || 'YARD_BLOCK').toUpperCase();
    let zId = String(zoneId || (zType === 'YARD_BLOCK' ? 'A' : zType)).toUpperCase();
    if (zType === 'YARD_BLOCK' && zId === 'CFS') {
        return openTwinZoneBlueprint('CFS', 'CFS', opts);
    }

    const prevZoneId = activeZoneBlueprintState.zoneId;
    activeZoneBlueprintState.isOpen = true;
    activeZoneBlueprintState.zoneType = zType;
    activeZoneBlueprintState.zoneId = (zType === 'GATE' && zId !== 'GATE') ? 'GATE' : zId;
    if (zType === 'GATE' && zId !== 'GATE') {
        activeZoneBlueprintState.selectedGateLane = zId;
    } else if (zType !== 'GATE') {
        activeZoneBlueprintState.selectedGateLane = '';
    }

    if (opts && opts.bay) {
        activeZoneBlueprintState.selectedBay = String(parseInt(opts.bay, 10) || 1).padStart(2, '0');
    } else if (zType === 'YARD_BLOCK' && (prevZoneId !== zId || !activeZoneBlueprintState.selectedBay)) {
        // Auto-select first Bay that has at least 1 occupied container so user sees both TERISI & KOSONG immediately
        let firstOccupiedBay = '01';
        const bGrid = currentTwinState?.physical?.yard_matrix_grid?.[zId] || {};
        const bayKeys = Object.keys(bGrid).sort();
        for (const bk of bayKeys) {
            const rowsObj = bGrid[bk] || {};
            let found = false;
            for (const rk of Object.keys(rowsObj)) {
                if (Object.keys(rowsObj[rk] || {}).length > 0) { found = true; break; }
            }
            if (found) { firstOccupiedBay = bk; break; }
        }
        activeZoneBlueprintState.selectedBay = firstOccupiedBay;
    }

    if (opts && opts.container) {
        const c = opts.container;
        activeZoneBlueprintState.detailHtml = buildBlueprintDetailBannerHtml({ kind: 'CONTAINER_OCCUPIED', data: c });
    } else if (opts && opts.pallet) {
        activeZoneBlueprintState.detailHtml = buildBlueprintDetailBannerHtml({ kind: 'CFS_PALLET_OCCUPIED', data: opts.pallet });
    } else if (opts && opts.dockContainer) {
        activeZoneBlueprintState.detailHtml = buildBlueprintDetailBannerHtml({ kind: 'CFS_DOCK_OCCUPIED', data: opts.dockContainer });
    } else if (opts && opts.emptySlotAddr) {
        activeZoneBlueprintState.detailHtml = buildBlueprintDetailBannerHtml({ kind: 'SLOT_EMPTY', addr: opts.emptySlotAddr });
    } else {
        activeZoneBlueprintState.detailHtml = '';
    }

    const bpCard = document.getElementById('twinZoneBlueprintCard');
    const defStack = document.getElementById('tosDefaultRightStack');
    if (bpCard) bpCard.classList.remove('hidden');
    if (defStack) defStack.classList.add('hidden');

    if (!opts || !opts.skipCam) {
        zoomTwinCameraToZone(zType, zId);
    }

    renderActiveZoneBlueprint(false);
}

let isTwin3DExpanded = false;
function applyTwinSplitLayout(mode) {
    const leftCol = document.getElementById('twinLeft3DCol');
    const rightCol = document.getElementById('twinRightPlanCol');
    const viewport = document.getElementById('webglTwinContainer');
    const btn = document.getElementById('btnTwinExpand3D');
    const icon = document.getElementById('iconTwinExpand3D');

    const baseLeft = 'bg-white rounded-2xl p-3 sm:p-4 shadow-xs border border-slate-200/90 relative overflow-hidden flex flex-col justify-between transition-all duration-200';
    isTwin3DExpanded = (mode === 'expanded3d');

    if (mode === 'expanded3d') {
        if (leftCol) leftCol.className = `xl:col-span-12 ${baseLeft} min-h-[600px] xl:min-h-[calc(100dvh-115px)]`;
        if (rightCol) rightCol.className = 'xl:col-span-12 grid grid-cols-1 xl:grid-cols-2 gap-4 items-start';
    } else if (mode === 'wideBlueprint') {
        if (leftCol) leftCol.className = `xl:col-span-5 ${baseLeft} min-h-[540px]`;
        if (rightCol) rightCol.className = 'xl:col-span-7 flex flex-col gap-4';
    } else {
        if (leftCol) leftCol.className = `xl:col-span-7 ${baseLeft} min-h-[560px] xl:min-h-[calc(100dvh-145px)]`;
        if (rightCol) rightCol.className = 'xl:col-span-5 flex flex-col gap-4';
    }

    if (viewport) {
        viewport.classList.toggle('xl:h-[calc(100dvh-250px)]', !isTwin3DExpanded);
        viewport.classList.toggle('xl:h-[calc(100dvh-190px)]', isTwin3DExpanded);
    }
    if (btn) btn.title = isTwin3DExpanded ? 'Kembalikan Ukuran Split Panel 3D' : 'Lebarkan Panel 3D Selayar Penuh';
    if (icon) {
        icon.className = isTwin3DExpanded
            ? 'fa-solid fa-down-left-and-up-right-to-center'
            : 'fa-solid fa-up-right-and-down-left-from-center';
    }
    setTimeout(onTwinWindowResize, 60);
}

function toggleTwin3DExpand() {
    if (!isTwin3DExpanded) {
        activeZoneBlueprintState.isWide = false;
        applyTwinSplitLayout('expanded3d');
    } else {
        applyTwinSplitLayout('normal');
    }
}

function closeTwinZoneBlueprint() {
    activeZoneBlueprintState.isOpen = false;
    activeZoneBlueprintState.isWide = false;
    const bpCard = document.getElementById('twinZoneBlueprintCard');
    const defStack = document.getElementById('tosDefaultRightStack');
    if (bpCard) bpCard.classList.add('hidden');
    if (defStack) defStack.classList.remove('hidden');
    applyTwinSplitLayout('normal');
}

function toggleZoneBlueprintWide() {
    activeZoneBlueprintState.isWide = !activeZoneBlueprintState.isWide;
    const btn = document.getElementById('btnZbWide');
    const viewport = document.getElementById('zbBlueprintViewport');

    if (activeZoneBlueprintState.isWide) {
        applyTwinSplitLayout('wideBlueprint');
        if (viewport) viewport.style.maxHeight = '560px';
        if (btn) btn.innerHTML = '<i class="fa-solid fa-compress text-[10px]"></i><span class="hidden sm:inline">Normal</span>';
    } else {
        applyTwinSplitLayout('normal');
        if (viewport) viewport.style.maxHeight = '455px';
        if (btn) btn.innerHTML = '<i class="fa-solid fa-expand text-[10px]"></i><span class="hidden sm:inline">Perlebar</span>';
    }
}

function selectBlueprintBay(bayStr) {
    activeZoneBlueprintState.selectedBay = bayStr;
    renderActiveZoneBlueprint(false);
}

function selectBlueprintCfsBlock(blkFilter) {
    activeZoneBlueprintState.selectedCfsBlock = blkFilter;
    renderActiveZoneBlueprint(false);
}

function selectBlueprintCellById(cellId) {
    const payload = zbCellPayloadStore[cellId];
    if (!payload) return;
    activeZoneBlueprintState.detailHtml = buildBlueprintDetailBannerHtml(payload);
    const bar = document.getElementById('zbSelectedDetailBar');
    if (bar) bar.innerHTML = activeZoneBlueprintState.detailHtml;

    if (payload.kind === 'GATE_LANE' && payload.laneCode) {
        activeZoneBlueprintState.selectedGateLane = payload.laneCode;
        focusTwinGateLane(payload.laneCode, true);
    }
}

function buildBlueprintDetailBannerHtml(payload) {
    if (!payload) return '';
    if (payload.kind === 'CONTAINER_OCCUPIED' && payload.data) {
        const s = payload.data;
        const loc = s.status === 'on_rail' ? 'Gerbong Rel KA Pasoso' : `Blok ${s.block || '-'}-Bay ${s.bay || '-'}-Row ${s.row || '-'}-Tier ${s.tier || '-'}`;
        const rfTxt = s.reefer ? ` • Suhu ${s.reefer.supply_c}°C` : '';
        return `
            <div class="space-y-0.5">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="px-1.5 py-0.2 rounded bg-amber-400 text-slate-950 font-black text-[9.5px]">TERISI</span>
                    <strong class="text-cyan-300 text-xs">${escapeHtmlTwin(s.container_number)}</strong>
                    <span class="text-slate-400">(${escapeHtmlTwin(s.size_type || '40HC')} • ${escapeHtmlTwin((s.type || 'dry').toUpperCase())}${escapeHtmlTwin(rfTxt)})</span>
                </div>
                <div class="text-slate-300 text-[10px]">Posisi: <strong class="text-white">${escapeHtmlTwin(loc)}</strong> • Pemilik: <strong class="text-white">${escapeHtmlTwin(s.owner || '-')}</strong> • Berat: <strong class="text-amber-300">${Number(s.weight || 0).toLocaleString('id-ID')} kg</strong></div>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <span class="px-2 py-0.5 rounded bg-slate-800 border border-slate-700 text-emerald-400 font-bold text-[9.5px]">${escapeHtmlTwin(s.customs || 'PENDING')}</span>
                <span class="px-2 py-0.5 rounded bg-slate-800 border border-slate-700 text-sky-300 font-bold text-[9.5px]">${escapeHtmlTwin(s.billing || 'NO_INVOICE')}</span>
            </div>
        `;
    }
    if (payload.kind === 'SLOT_EMPTY') {
        return `
            <div class="flex items-center justify-between w-full gap-2 flex-wrap">
                <div>
                    <span class="px-1.5 py-0.2 rounded bg-emerald-500 text-slate-950 font-black text-[9.5px] mr-1.5">SLOT KOSONG</span>
                    <strong class="text-emerald-300">${escapeHtmlTwin(payload.addr || 'Slot Tersedia')}</strong>
                    <div class="text-slate-400 text-[10px] mt-0.5">${escapeHtmlTwin(payload.note || 'Area kosong — siap menerima penempatan barang / kontainer masuk secara real-time.')}</div>
                </div>
                <span class="px-2 py-0.5 rounded bg-emerald-950 border border-emerald-600 text-emerald-300 font-bold text-[9.5px]">AVAILABLE &#10003;</span>
            </div>
        `;
    }
    if (payload.kind === 'CFS_PALLET_OCCUPIED' && payload.data) {
        const p = payload.data;
        const sscc = p.pallet_sscc || p.sscc_barcode || '-';
        const desc = p.commodity_name || p.cargo_description || 'Kargo LCL';
        const wt = p.weight_kg || p.gross_weight_kg || 0;
        const cbm = p.cbm || p.volume_cbm || 0;
        const isDispatched = (p.status === 'DISPATCHED');
        return `
            <div class="space-y-0.5">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="px-1.5 py-0.2 rounded ${isDispatched ? 'bg-slate-400 text-slate-950' : 'bg-emerald-400 text-slate-950'} font-black text-[9.5px]">${isDispatched ? 'SUDAH DIAMBIL' : 'SIAP DIAMBIL'}</span>
                    <strong class="text-amber-300">${escapeHtmlTwin(p.pallet_code || p.code || 'STAGING-LCL')}</strong>
                    <span class="text-white font-bold">SSCC: ${escapeHtmlTwin(sscc)}</span>
                </div>
                <div class="text-slate-300 text-[10px]">Komoditas: <strong class="text-white">${escapeHtmlTwin(desc)}</strong> • Asal: <strong class="text-cyan-300">${escapeHtmlTwin(p.container_origin || p.container_number || '-')}</strong> • <strong class="text-emerald-300">${Number(wt).toLocaleString('id-ID')} kg (${cbm} CBM)</strong></div>
            </div>
        `;
    }
    if (payload.kind === 'CFS_DOCK_OCCUPIED' && payload.data) {
        const d = payload.data;
        const mLbl = d.mode_label || ((d.job_type || d.operation_type) === 'STUFFING' ? 'AMBIL LCL' : 'BONGKAR LCL');
        return `
            <div class="space-y-0.5">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="px-1.5 py-0.2 rounded ${(d.job_type || d.operation_type) === 'STUFFING' ? 'bg-sky-400 text-slate-950' : 'bg-amber-400 text-slate-950'} font-black text-[9.5px]">${escapeHtmlTwin(mLbl)}</span>
                    <strong class="text-white">Rampa ${escapeHtmlTwin(d.ramp || d.ramp_no || 'D1')} • Truk: ${escapeHtmlTwin(d.truck_plate || 'Sandar')}</strong>
                </div>
                <div class="text-slate-300 text-[10px]">Kontainer/Ref: <strong class="text-emerald-300">${escapeHtmlTwin(d.container || d.container_number || '-')}</strong> • Pemilik: <strong class="text-cyan-300">${escapeHtmlTwin(d.party || d.consignee || '-')}</strong> • Job: <strong class="text-amber-300">${escapeHtmlTwin(d.job_number || d.bl_number || '-')}</strong></div>
            </div>
        `;
    }
    if (payload.kind === 'GATE_LANE') {
        const st = payload.state || {};
        const isOpen = st.barrier === 'OPEN' || Boolean(st.truck_plate);
        return `
            <div class="flex items-center justify-between w-full gap-2 flex-wrap">
                <div>
                    <span class="px-1.5 py-0.2 rounded ${isOpen ? 'bg-amber-400 text-slate-950' : 'bg-emerald-500 text-slate-950'} font-black text-[9.5px] mr-1.5">${isOpen ? 'LAJUR AKTIF' : 'LAJUR KOSONG'}</span>
                    <strong class="text-cyan-300">${escapeHtmlTwin(payload.laneCode)} (${escapeHtmlTwin(payload.laneName || '')})</strong>
                    <div class="text-slate-300 text-[10px] mt-0.5">${isOpen ? `Truk: <strong class="text-white">${escapeHtmlTwin(st.truck_plate || '-')}</strong> • Kontainer: <strong class="text-amber-300">${escapeHtmlTwin(st.container_number || '-')}</strong> • Berat: <strong>${Number(st.weight_kg || 0).toLocaleString('id-ID')} kg</strong>` : 'Palang tertutup, jembatan timbang & kamera ANPR/OCR siaga menerima truk berikutnya.'}</div>
                </div>
                <span class="px-2 py-0.5 rounded bg-slate-800 border border-slate-700 text-white font-bold text-[9.5px]">PALANG: ${escapeHtmlTwin(st.barrier || 'CLOSED')}</span>
            </div>
        `;
    }
    return '';
}

function renderZoneSwitcherTabs() {
    const tabsEl = document.getElementById('zbZoneTabs');
    if (!tabsEl) return;
    const tabs = [
        { type: 'YARD_BLOCK', id: 'A', label: 'Blok A' },
        { type: 'YARD_BLOCK', id: 'B', label: 'Blok B' },
        { type: 'YARD_BLOCK', id: 'C', label: 'Blok C' },
        { type: 'YARD_BLOCK', id: 'D', label: 'Blok D' },
        { type: 'YARD_BLOCK', id: 'REEFER', label: 'Reefer' },
        { type: 'YARD_BLOCK', id: 'E', label: 'Blok E' },
        { type: 'YARD_BLOCK', id: 'DG', label: 'DG' },
        { type: 'YARD_BLOCK', id: 'EMPTY', label: 'Empty' },
        { type: 'CFS', id: 'CFS', label: 'Gudang LCL' },
        { type: 'GATE', id: 'GATE', label: 'Gate 10 Lajur' },
        { type: 'RAIL', id: 'RAIL', label: 'Rel KA' }
    ];
    tabsEl.innerHTML = tabs.map(t => {
        const isActive = (activeZoneBlueprintState.zoneType === t.type && activeZoneBlueprintState.zoneId === t.id);
        const zonePulse = recentChangedKeys.has(`ZONE:${t.id}`);
        const cls = isActive
            ? 'bg-[#0170b9] text-white border-[#0170b9] shadow-2xs'
            : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200';
        return `<button type="button" onclick="openTwinZoneBlueprint('${t.type}', '${t.id}')" class="px-2 py-1 rounded-lg border whitespace-nowrap transition cursor-pointer flex items-center gap-1 ${cls}">
            ${zonePulse ? '<span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>' : ''}
            <span>${t.label}</span>
        </button>`;
    }).join('');
}

function renderBlueprintKpis(items) {
    const kpiEl = document.getElementById('zbKpiStrip');
    if (!kpiEl) return;
    kpiEl.innerHTML = items.map(k => `
        <div class="p-1.5 rounded-xl border ${k.cls || 'bg-slate-50 border-slate-200 text-slate-800'}">
            <div class="text-[8.5px] uppercase font-bold opacity-75 truncate">${escapeHtmlTwin(k.label)}</div>
            <div class="text-xs sm:text-sm font-black mt-0.5">${escapeHtmlTwin(k.value)}</div>
        </div>
    `).join('');
}

function renderActiveZoneBlueprint(flashLiveBadge = false) {
    if (!activeZoneBlueprintState.isOpen || !currentTwinState || !currentTwinState.physical) return;
    zbCellPayloadStore = {};
    zbCellSeq = 0;

    renderZoneSwitcherTabs();

    if (flashLiveBadge) {
        const pill = document.getElementById('zbLiveSyncPill');
        if (pill) {
            pill.className = 'inline-flex items-center gap-1 px-1.5 py-0.2 rounded text-[9px] font-mono font-extrabold bg-amber-100 text-amber-900 border border-amber-400 animate-pulse';
            pill.innerHTML = '<span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-ping"></span>DATA BERGERAK LIVE';
            setTimeout(() => {
                if (pill) {
                    pill.className = 'inline-flex items-center gap-1 px-1.5 py-0.2 rounded text-[9px] font-mono font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
                    pill.innerHTML = '<span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>REAL-TIME DB';
                }
            }, 2400);
        }
    }

    const physical = currentTwinState.physical;
    const zt = activeZoneBlueprintState.zoneType;
    const zid = activeZoneBlueprintState.zoneId;

    if (zt === 'CFS') {
        renderCfsWarehouseBlueprint(physical);
    } else if (zt === 'GATE') {
        renderGatePlazaBlueprint(physical);
    } else if (zt === 'RAIL') {
        renderRailSidingBlueprint(physical);
    } else {
        renderYardBlockBlueprint(physical, zid);
    }

    const bar = document.getElementById('zbSelectedDetailBar');
    if (bar && activeZoneBlueprintState.detailHtml) {
        bar.innerHTML = activeZoneBlueprintState.detailHtml;
    }
}

// 14A. DESAIN ARSITEKTUR CONTAINER YARD BLOCK (BAY x ROW x TIER: KOSONG VS TERISI)
function renderYardBlockBlueprint(physical, blkKey) {
    const blk = String(blkKey || 'A').toUpperCase();
    const cat = (physical.yard_matrix_catalog && physical.yard_matrix_catalog[blk])
        ? physical.yard_matrix_catalog[blk]
        : { name: `Blok ${blk}`, zone: 'Container Yard', equipment: 'MHE Yard', bays: 4, rows: 4, tiers: 4 };
    const blockTitle = cat.name || cat.label || `Blok ${blk}`;
    const blockSub = cat.equipment ? `Alat: ${cat.equipment} (${cat.zone || 'YARD'})` : (cat.role || 'Container Stacking');
    const grid = (physical.yard_matrix_grid && physical.yard_matrix_grid[blk]) ? physical.yard_matrix_grid[blk] : {};

    // Fallback check from active_slots in case any slot wasn't indexed
    const slotLookup = {};
    let occupiedCount = 0;
    for (let b = 1; b <= cat.bays; b++) {
        const bStr = String(b).padStart(2, '0');
        for (let r = 1; r <= cat.rows; r++) {
            const rStr = String(r).padStart(2, '0');
            for (let t = 1; t <= cat.tiers; t++) {
                const tStr = String(t);
                const tPad = String(t).padStart(2, '0');
                const rowMap = (grid[bStr] && grid[bStr][rStr]) ? grid[bStr][rStr] : null;
                const item = rowMap ? (rowMap[tPad] || rowMap[tStr] || null) : null;
                if (item) {
                    slotLookup[`${bStr}-${rStr}-${tStr}`] = item;
                    occupiedCount++;
                }
            }
        }
    }

    const totalSlots = cat.bays * cat.rows * cat.tiers;
    const emptySlots = Math.max(0, totalSlots - occupiedCount);
    const occPct = totalSlots > 0 ? Math.round((occupiedCount / totalSlots) * 100) : 0;

    const iconEl = document.getElementById('zbHeaderIcon');
    const titleEl = document.getElementById('zbHeaderTitle');
    const subEl = document.getElementById('zbHeaderSubtitle');
    if (iconEl) {
        iconEl.className = 'w-8 h-8 rounded-xl bg-[#0170b9] text-white flex items-center justify-center text-sm shrink-0 shadow-2xs';
        iconEl.innerHTML = '<i class="fa-solid fa-cubes-stacked"></i>';
    }
    if (titleEl) titleEl.textContent = `Desain Slot ${blockTitle} (${cat.bays} Bay × ${cat.rows} Row × ${cat.tiers} Tier)`;
    if (subEl) subEl.textContent = `${blockSub} • Klik Bay di atas untuk melihat tumpukan Tier Kosong vs Terisi`;

    renderBlueprintKpis([
        { label: 'Kapasitas', value: `${totalSlots} Slot`, cls: 'bg-slate-50 border-slate-200 text-slate-800' },
        { label: 'Slot Terisi', value: `${occupiedCount} Box`, cls: 'bg-blue-50 border-blue-200 text-blue-800' },
        { label: 'Slot Kosong', value: `${emptySlots} Kosong`, cls: 'bg-emerald-50 border-emerald-300 text-emerald-800' },
        { label: 'Utilisasi', value: `${occPct}%`, cls: occPct > 80 ? 'bg-rose-50 border-rose-200 text-rose-700' : 'bg-amber-50 border-amber-200 text-amber-800' }
    ]);

    let selBayNum = parseInt(activeZoneBlueprintState.selectedBay || '1', 10) || 1;
    if (selBayNum < 1 || selBayNum > cat.bays) selBayNum = 1;
    const selBayStr = String(selBayNum).padStart(2, '0');
    activeZoneBlueprintState.selectedBay = selBayStr;

    // 1. Top-Down Footprint Matrix (Bay x Row)
    let topDownHeaderCols = `<div class="text-[9.5px] font-mono font-bold text-slate-400 flex items-center justify-center">ROW \\ BAY</div>`;
    for (let b = 1; b <= cat.bays; b++) {
        const bStr = String(b).padStart(2, '0');
        const isSel = (bStr === selBayStr);
        topDownHeaderCols += `
            <button type="button" onclick="selectBlueprintBay('${bStr}')"
                class="py-1 px-1.5 rounded-lg font-mono text-[10px] font-extrabold border transition cursor-pointer ${isSel ? 'bg-[#0170b9] text-white border-[#0170b9] shadow-2xs' : 'bg-white hover:bg-blue-50 text-slate-700 border-slate-300'}">
                BAY ${bStr} ${isSel ? '&#9662;' : ''}
            </button>
        `;
    }

    let topDownRowsHtml = '';
    for (let r = 1; r <= cat.rows; r++) {
        const rStr = String(r).padStart(2, '0');
        let rowCells = `<div class="text-[9.5px] font-mono font-extrabold text-slate-600 bg-slate-100 rounded-lg px-1.5 py-1.5 flex items-center justify-center border border-slate-200">ROW ${rStr}</div>`;
        for (let b = 1; b <= cat.bays; b++) {
            const bStr = String(b).padStart(2, '0');
            const isSelBay = (bStr === selBayStr);
            let stackCnt = 0;
            let topItem = null;
            let hasHold = false;
            for (let t = 1; t <= cat.tiers; t++) {
                const it = slotLookup[`${bStr}-${rStr}-${t}`];
                if (it) {
                    stackCnt++;
                    topItem = it;
                    if (it.role_flow === 'hold') hasHold = true;
                }
            }
            const isEmptyStack = (stackCnt === 0);
            const ringCls = isSelBay ? 'ring-2 ring-[#0170b9]/50' : '';
            if (isEmptyStack) {
                const cid = registerZbCellPayload({
                    kind: 'SLOT_EMPTY',
                    addr: `Blok ${blk} • Bay ${bStr} • Row ${rStr} (T1..T${cat.tiers} KOSONG)`,
                    note: `Seluruh ${cat.tiers} tingkat pada titik Bay ${bStr} Row ${rStr} masih kosong dan siap diisi.`
                });
                rowCells += `
                    <button type="button" onclick="selectBlueprintBay('${bStr}'); selectBlueprintCellById('${cid}');"
                        class="p-1.5 rounded-lg border border-dashed border-emerald-400 bg-emerald-50/55 hover:bg-emerald-100/70 text-emerald-800 transition cursor-pointer flex flex-col items-center justify-center min-h-[42px] ${ringCls}">
                        <span class="text-[9px] font-black uppercase tracking-wider">KOSONG</span>
                        <span class="text-[8.5px] font-mono opacity-75">0/${cat.tiers} Tier</span>
                    </button>
                `;
            } else {
                const cid = registerZbCellPayload({ kind: 'CONTAINER_OCCUPIED', data: topItem });
                const bgCls = hasHold
                    ? 'bg-rose-600 text-white border-rose-700'
                    : (topItem.role_flow === 'load_out'
                        ? 'bg-emerald-600 text-white border-emerald-700'
                        : (topItem.role_flow === 'unload_in' ? 'bg-orange-500 text-white border-orange-600' : 'bg-slate-700 text-white border-slate-800'));
                rowCells += `
                    <button type="button" onclick="selectBlueprintBay('${bStr}'); selectBlueprintCellById('${cid}');"
                        class="p-1.5 rounded-lg border shadow-2xs hover:brightness-105 transition cursor-pointer flex flex-col items-center justify-center min-h-[42px] ${bgCls} ${ringCls}">
                        <span class="text-[9px] font-mono font-black truncate max-w-full">${escapeHtmlTwin(topItem.container_number.slice(0, 9))}</span>
                        <span class="text-[8.5px] font-mono opacity-90">${stackCnt}/${cat.tiers} Terisi</span>
                    </button>
                `;
            }
        }
        topDownRowsHtml += `<div class="grid gap-1.5" style="grid-template-columns: 64px repeat(${cat.bays}, minmax(0, 1fr));">${rowCells}</div>`;
    }

    // 2. Cross-Section Elevation Matrix for Selected Bay (Tier N down to Tier 1)
    let elevationRowsHtml = '';
    for (let t = cat.tiers; t >= 1; t--) {
        let tierCells = `<div class="text-[9.5px] font-mono font-extrabold text-slate-700 bg-slate-200/80 rounded-lg px-1.5 py-2 flex items-center justify-center border border-slate-300">TIER ${t}</div>`;
        for (let r = 1; r <= cat.rows; r++) {
            const rStr = String(r).padStart(2, '0');
            const item = slotLookup[`${selBayStr}-${rStr}-${t}`];
            const slotCoord = `${blk}-${selBayStr}-${rStr}-T${t}`;
            const isChanged = recentChangedKeys.has(`SLOT:${blk}-${selBayStr}-${rStr}-${t}`) || (item && recentChangedKeys.has(`CNT:${item.container_number}`));
            const flashCls = isChanged ? 'twin-slot-live-flash ring-2 ring-cyan-400' : '';

            if (item) {
                const cid = registerZbCellPayload({ kind: 'CONTAINER_OCCUPIED', data: item });
                let boxCls = 'bg-slate-700 border-slate-800 text-white';
                let tagTxt = 'STORED';
                if (item.role_flow === 'unload_in') { boxCls = 'bg-orange-500 border-orange-600 text-white'; tagTxt = 'INBOUND'; }
                else if (item.role_flow === 'load_out') { boxCls = 'bg-emerald-600 border-emerald-700 text-white'; tagTxt = 'SPPB READY'; }
                else if (item.role_flow === 'hold') { boxCls = 'bg-rose-600 border-rose-700 text-white'; tagTxt = 'HOLD'; }

                tierCells += `
                    <button type="button" onclick="selectBlueprintCellById('${cid}')"
                        class="p-1.5 rounded-lg border-2 text-left transition hover:scale-[1.02] cursor-pointer flex flex-col justify-between min-h-[54px] shadow-2xs ${boxCls} ${flashCls}">
                        <div class="flex items-center justify-between gap-1 w-full">
                            <span class="text-[8px] font-mono px-1 rounded bg-black/25 font-bold">${escapeHtmlTwin(slotCoord)}</span>
                            <span class="text-[7.5px] font-black uppercase px-1 rounded bg-white/20">TERISI • ${tagTxt}</span>
                        </div>
                        <div class="font-mono font-black text-[10px] truncate mt-1">${escapeHtmlTwin(item.container_number)}</div>
                        <div class="text-[8.5px] font-mono opacity-90 truncate">${escapeHtmlTwin((item.type || 'dry').toUpperCase())} • ${(Number(item.weight || 0) / 1000).toFixed(1)}T</div>
                    </button>
                `;
            } else {
                const hasSupportBelow = (t === 1) || Boolean(slotLookup[`${selBayStr}-${rStr}-${t - 1}`]);
                const cid = registerZbCellPayload({
                    kind: 'SLOT_EMPTY',
                    addr: `Slot ${slotCoord} (KOSONG)`,
                    note: hasSupportBelow
                        ? 'Slot kosong siap penumpukan langsung (Supported Ground / Stack).'
                        : `Slot kosong di atas udara — isi Tier ${t - 1} terlebih dahulu sesuai aturan keselamatan stacking.`
                });
                tierCells += `
                    <button type="button" onclick="selectBlueprintCellById('${cid}')"
                        class="p-1.5 rounded-lg border border-dashed ${hasSupportBelow ? 'border-emerald-400 bg-white/90 hover:bg-emerald-50 text-emerald-800' : 'border-slate-300 bg-slate-50/70 hover:bg-slate-100 text-slate-400'} transition cursor-pointer flex flex-col items-center justify-center min-h-[54px] ${flashCls}">
                        <span class="text-[9.5px] font-black uppercase tracking-wider">${hasSupportBelow ? 'KOSONG' : 'KOSONG'}</span>
                        <span class="text-[8.5px] font-mono">${escapeHtmlTwin(slotCoord)}</span>
                        <span class="text-[8px] opacity-80">${hasSupportBelow ? 'Siap Isi' : 'Tier Atas'}</span>
                    </button>
                `;
            }
        }
        elevationRowsHtml += `<div class="grid gap-1.5" style="grid-template-columns: 58px repeat(${cat.rows}, minmax(0, 1fr));">${tierCells}</div>`;
    }

    let elevHeaderCols = `<div></div>`;
    for (let r = 1; r <= cat.rows; r++) {
        elevHeaderCols += `<div class="text-center text-[9.5px] font-mono font-extrabold text-slate-600">ROW ${String(r).padStart(2, '0')}</div>`;
    }

    const minTopW = Math.max(380, cat.bays * 68 + 72);
    const vp = document.getElementById('zbBlueprintViewport');
    if (vp) {
        vp.innerHTML = `
            <div class="bg-white/90 rounded-xl p-2.5 border border-slate-200 space-y-1.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10.5px] font-extrabold uppercase text-slate-800"><i class="fa-solid fa-table-cells text-[#0170b9] mr-1"></i>1. Denah Tampak Atas (${escapeHtmlTwin(blockTitle)})</span>
                    <span class="text-[9.5px] font-mono text-slate-500">Klik kolom Bay untuk lihat potongan Tier</span>
                </div>
                <div class="overflow-x-auto tos-scroll space-y-1.5 pb-1">
                    <div class="grid gap-1.5" style="min-width:${minTopW}px; grid-template-columns: 64px repeat(${cat.bays}, minmax(0, 1fr));">${topDownHeaderCols}</div>
                    <div class="space-y-1.5" style="min-width:${minTopW}px;">${topDownRowsHtml}</div>
                </div>
            </div>

            <div class="bg-white/95 rounded-xl p-2.5 border-2 border-[#0170b9]/25 space-y-1.5">
                <div class="flex items-center justify-between flex-wrap gap-1">
                    <span class="text-[10.5px] font-extrabold uppercase text-[#0170b9]"><i class="fa-solid fa-layer-group mr-1"></i>2. Potongan Melintang Slot — BAY ${selBayStr} (Tier ${cat.tiers} s/d Tier 1)</span>
                    <span class="text-[9.5px] font-mono font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200">Kotak Putus-Putus = KOSONG</span>
                </div>
                <div class="overflow-x-auto tos-scroll space-y-1.5 pb-1 border-b-4 border-slate-500 rounded-b">
                    <div class="grid gap-1.5 min-w-[340px]" style="grid-template-columns: 58px repeat(${cat.rows}, minmax(0, 1fr));">${elevHeaderCols}</div>
                    <div class="space-y-1.5 min-w-[340px]">${elevationRowsHtml}</div>
                </div>
            </div>
        `;
    }
}

// 14B. DESAIN OPERASIONAL GUDANG LCL (5 PINTU RAMPA D1-D5 BONGKAR/AMBIL + ZONA STAGING KARGO TANPA LAYOUT RAK)
function renderCfsWarehouseBlueprint(physical) {
    const iconEl = document.getElementById('zbHeaderIcon');
    const titleEl = document.getElementById('zbHeaderTitle');
    const subEl = document.getElementById('zbHeaderSubtitle');
    if (iconEl) {
        iconEl.className = 'w-8 h-8 rounded-xl bg-emerald-600 text-white flex items-center justify-center text-sm shrink-0 shadow-2xs';
        iconEl.innerHTML = '<i class="fa-solid fa-truck-ramp-box"></i>';
    }
    if (titleEl) titleEl.textContent = 'Operasional Gudang LCL — Bongkar & Ambil (4.000 m²)';
    if (subEl) subEl.textContent = '5 Pintu Rampa D1–D5 (Truk Sandar Langsung) & Daftar Kargo LCL di Lantai Staging';

    const cfsSum = physical.cfs_summary || {};
    const rampsMap = cfsSum.ramps || {};
    const allPallets = Array.isArray(physical.cfs_pallets) ? physical.cfs_pallets : [];
    const readyPallets = allPallets.filter(p => p.status !== 'DISPATCHED');
    const takenPallets = allPallets.filter(p => p.status === 'DISPATCHED');

    let bongkarCount = 0;
    let ambilCount = 0;
    ['D1', 'D2', 'D3', 'D4', 'D5'].forEach(rk => {
        const r = rampsMap[rk];
        if (r && r.status && r.status !== 'STANDBY' && r.status !== 'IDLE') {
            if ((r.job_type || '') === 'STUFFING') ambilCount++;
            else bongkarCount++;
        }
    });

    renderBlueprintKpis([
        { label: 'Rampa Bongkar', value: `${bongkarCount} Pintu`, cls: 'bg-amber-50 border-amber-300 text-amber-900' },
        { label: 'Rampa Ambil', value: `${ambilCount} Pintu`, cls: 'bg-sky-50 border-sky-300 text-sky-900' },
        { label: 'Siap Diambil', value: `${readyPallets.length} Kargo`, cls: 'bg-emerald-50 border-emerald-300 text-emerald-800' },
        { label: 'Sudah Diambil', value: `${takenPallets.length} Kargo`, cls: 'bg-slate-50 border-slate-200 text-slate-700' }
    ]);

    // Section 1: 5 Loading Dock Ramps (D1-D5)
    const rampsHtml = ['D1', 'D2', 'D3', 'D4', 'D5'].map(rCode => {
        const rInfo = rampsMap[rCode] || { ramp: rCode, status: 'STANDBY', container: null };
        const isBusy = rInfo.container && rInfo.status !== 'STANDBY' && rInfo.status !== 'IDLE';
        if (isBusy) {
            const isPickup = (rInfo.job_type === 'STUFFING');
            const modeBadge = rInfo.mode_label || (isPickup ? 'AMBIL LCL' : 'BONGKAR LCL');
            const boxBorder = isPickup ? 'border-sky-500 bg-sky-50 hover:bg-sky-100' : 'border-amber-500 bg-amber-50 hover:bg-amber-100';
            const badgeCls = isPickup ? 'bg-sky-600 text-white' : 'bg-amber-500 text-slate-950';
            const cid = registerZbCellPayload({ kind: 'CFS_DOCK_OCCUPIED', data: rInfo });
            return `
                <button type="button" onclick="selectBlueprintCellById('${cid}')"
                    class="p-2 rounded-xl border-2 ${boxBorder} text-left transition cursor-pointer flex flex-col justify-between min-h-[76px]">
                    <div class="flex items-center justify-between gap-1">
                        <span class="font-mono font-black text-[10px] text-slate-900">RAMPA ${rCode}</span>
                        <span class="px-1.5 py-0.2 rounded ${badgeCls} text-[7.5px] font-black">${escapeHtmlTwin(modeBadge)}</span>
                    </div>
                    <div class="font-mono font-extrabold text-[10px] text-slate-900 truncate mt-1"><i class="fa-solid fa-truck text-slate-600 mr-1"></i>${escapeHtmlTwin(rInfo.truck_plate || 'Truk Sandar')}</div>
                    <div class="text-[8.5px] font-mono text-slate-600 truncate">${escapeHtmlTwin(rInfo.container)}</div>
                </button>
            `;
        }
        const cid = registerZbCellPayload({
            kind: 'SLOT_EMPTY',
            addr: `Pintu Rampa Gudang LCL ${rCode} (SIAGA)`,
            note: 'Rampa dock kosong & sensor ultrasonik HW-06 siaga — siap menerima truk Bongkar LCL atau Ambil LCL langsung dari Gate-In.'
        });
        return `
            <button type="button" onclick="selectBlueprintCellById('${cid}')"
                class="p-2 rounded-xl border border-dashed border-emerald-400 bg-white hover:bg-emerald-50 text-center transition cursor-pointer flex flex-col items-center justify-center min-h-[76px]">
                <span class="font-mono font-black text-[10px] text-slate-700">RAMPA ${rCode}</span>
                <span class="text-[9px] font-extrabold text-emerald-700 mt-0.5">SIAGA</span>
                <span class="text-[8px] font-mono text-slate-400">Siap Sandar Truk</span>
            </button>
        `;
    }).join('');

    // Section 2: Lantai Staging Kargo LCL (Siap Diambil vs Sudah Diambil)
    const selMode = activeZoneBlueprintState.selectedCfsBlock || 'READY';
    const filterPills = [
        { id: 'READY', label: `Siap Diambil (${readyPallets.length})` },
        { id: 'TAKEN', label: `Sudah Diambil (${takenPallets.length})` },
        { id: 'ALL',   label: `Semua (${allPallets.length})` }
    ].map(f => `<button type="button" onclick="selectBlueprintCfsBlock('${f.id}')" class="px-2 py-0.5 rounded-md text-[9.5px] font-mono font-bold border cursor-pointer ${selMode === f.id ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100'}">${f.label}</button>`).join('');

    const shownCargo = selMode === 'TAKEN'
        ? takenPallets
        : (selMode === 'ALL' ? allPallets : readyPallets);

    let cargoCardsHtml = '';
    if (shownCargo.length === 0) {
        cargoCardsHtml = `
            <div class="col-span-full py-6 text-center text-[10.5px] text-slate-500 bg-slate-50 rounded-xl border border-dashed border-slate-300">
                Belum ada muatan LCL pada kategori ini. Truk yang selesai <strong>Bongkar LCL</strong> di Rampa D1–D5 otomatis menghasilkan kargo <strong>Siap Diambil</strong>.
            </div>
        `;
    } else {
        cargoCardsHtml = shownCargo.slice(0, 24).map(p => {
            const isDone = (p.status === 'DISPATCHED');
            const sscc = p.sscc_barcode || p.pallet_sscc || '';
            const flash = (sscc && recentChangedKeys.has(`PAL:${sscc}`));
            const flashCls = flash ? 'twin-slot-live-flash ring-2 ring-cyan-400' : '';
            const cid = registerZbCellPayload({ kind: 'CFS_PALLET_OCCUPIED', data: p });
            return `
                <button type="button" onclick="selectBlueprintCellById('${cid}')"
                    class="p-2 rounded-xl border ${isDone ? 'border-slate-200 bg-slate-50 text-slate-500' : 'border-2 border-emerald-500 bg-emerald-50/70 hover:bg-emerald-100 text-slate-900'} text-left transition cursor-pointer flex flex-col justify-between min-h-[64px] ${flashCls}">
                    <div class="flex items-center justify-between gap-1">
                        <span class="text-[9px] font-mono font-black">${escapeHtmlTwin(p.pallet_code || 'LCL')}</span>
                        <span class="px-1.5 py-0.2 rounded ${isDone ? 'bg-slate-300 text-slate-700' : 'bg-emerald-600 text-white'} text-[7.5px] font-black">${isDone ? 'DIAMBIL' : 'SIAP AMBIL'}</span>
                    </div>
                    <div class="text-[9.5px] font-bold truncate mt-0.5">${escapeHtmlTwin(p.cargo_description || 'Muatan LCL')}</div>
                    <div class="flex items-center justify-between text-[8px] font-mono text-slate-500 mt-0.5">
                        <span class="truncate">${escapeHtmlTwin(p.container_number || '-')}</span>
                        <span>${Number(p.weight_kg || 0).toLocaleString('id-ID')} kg</span>
                    </div>
                </button>
            `;
        }).join('');
    }

    const vp = document.getElementById('zbBlueprintViewport');
    if (vp) {
        vp.innerHTML = `
            <div class="bg-white/95 rounded-xl p-2.5 border border-slate-200 space-y-1.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10.5px] font-extrabold uppercase text-slate-800"><i class="fa-solid fa-truck-ramp-box text-amber-600 mr-1"></i>1. Pintu Rampa Gudang LCL (D1 s/d D5 — Bongkar & Ambil)</span>
                    <span class="text-[9.5px] font-mono text-slate-500">Auto-Detect HW-06</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-1.5">${rampsHtml}</div>
            </div>

            <div class="bg-white/95 rounded-xl p-2.5 border border-slate-200 space-y-2">
                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <span class="text-[10.5px] font-extrabold uppercase text-emerald-900"><i class="fa-solid fa-boxes-packing text-emerald-600 mr-1"></i>2. Zona Staging Muatan LCL di Lantai Gudang</span>
                    <div class="flex items-center gap-1 flex-wrap">${filterPills}</div>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-1.5">${cargoCardsHtml}</div>
                <div class="pt-1 border-t border-slate-100 flex items-center justify-between text-[9.5px] text-slate-500">
                    <span>Alur: <strong>Gate-In Truk LCL</strong> &rarr; <strong>Rampa D1–D5 (Bongkar / Ambil)</strong> &rarr; <strong>Gate-Out</strong></span>
                    <a href="dashboard.php?page=cfs" class="font-bold text-[#004b87] hover:underline">Buka Halaman Gudang LCL &rarr;</a>
                </div>
            </div>
        `;
    }
}

// 14C. DESAIN ARSITEKTUR PLAZA GERBANG 10 LAJUR (6 GATE-IN + 4 GATE-OUT: KOSONG VS AKTIF)
function renderGatePlazaBlueprint(physical) {
    const iconEl = document.getElementById('zbHeaderIcon');
    const titleEl = document.getElementById('zbHeaderTitle');
    const subEl = document.getElementById('zbHeaderSubtitle');
    if (iconEl) {
        iconEl.className = 'w-8 h-8 rounded-xl bg-amber-600 text-white flex items-center justify-center text-sm shrink-0 shadow-2xs';
        iconEl.innerHTML = '<i class="fa-solid fa-torii-gate"></i>';
    }
    if (titleEl) titleEl.textContent = 'Desain Arsitektur Plaza Gerbang Otomatis (10 Lajur)';
    if (subEl) subEl.textContent = '6 Gate-In (ANPR + OCR + VGM 80T) & 4 Gate-Out (SPPB + Billing Interlock)';

    const gateObj = physical.gate || {};
    const lanesMap = gateObj.lanes || {};
    const preQueue = physical.preadvice_queue || [];
    const trucks = physical.trucks || [];
    const recentOut = physical.recent_gate_out || [];

    // Also map any truck currently 'at_gate' to its lane so lane occupancy is 100% accurate
    const laneTruckFallback = {};
    trucks.forEach(t => {
        if (t.status !== 'at_gate') return;
        const isWaitOut = Boolean(t.is_waiting_gate_out || /gate-?out|siap out|selesai/i.test(String(t.destination || '')) || String(t.gate_out_lane || '').trim() !== '');
        if (isWaitOut) {
            const oCode = t.assigned_out_lane || t.gate_out_lane || 'OUT-03';
            laneTruckFallback[oCode] = t;
        } else if (t.gate_lane) {
            laneTruckFallback[t.gate_lane] = t;
        }
    });

    let activeLanesCnt = 0;
    const renderLaneCard = (meta) => {
        const st = Object.assign({}, lanesMap[meta.code] || {});
        const fbTruck = laneTruckFallback[meta.code];
        if (!st.truck_plate && fbTruck) {
            st.truck_plate = fbTruck.license_plate;
            st.container_number = fbTruck.container_number;
            st.weight_kg = fbTruck.weight_gross;
        }
        const isOpen = (st.barrier === 'OPEN');
        const isWaitOut = (!isOpen && (String(st.status || '').toUpperCase() === 'WAITING' || (meta.direction === 'OUT' && Boolean(st.truck_plate))));
        const isOccupied = isOpen || Boolean(st.truck_plate);
        if (isOccupied) activeLanesCnt++;

        const isSel = (activeZoneBlueprintState.selectedGateLane === meta.code);
        const flash = recentChangedKeys.has(`LANE:${meta.code}`);
        const cid = registerZbCellPayload({
            kind: 'GATE_LANE',
            laneCode: meta.code,
            laneName: meta.name,
            state: st
        });

        if (isOccupied) {
            const fbUnpaid = Boolean(fbTruck && fbTruck.billing_paid === false);
            const fbReady = Boolean(fbTruck && fbTruck.gate_out_ready);
            const stBadgeHtml = isOpen
                ? '<span class="px-1.5 py-0.2 rounded bg-emerald-600 text-white text-[8px] font-black">TERISI / OPEN</span>'
                : (isWaitOut
                    ? (fbReady
                        ? '<span class="px-1.5 py-0.2 rounded bg-emerald-600 text-white text-[8px] font-black">SIAP OUT ✓</span>'
                        : (fbUnpaid
                            ? '<span class="px-1.5 py-0.2 rounded bg-rose-600 text-white text-[8px] font-black">BELUM BAYAR</span>'
                            : '<span class="px-1.5 py-0.2 rounded bg-amber-600 text-white text-[8px] font-black">BELUM SETUJU</span>'))
                    : '<span class="px-1.5 py-0.2 rounded bg-slate-600 text-white text-[8px] font-black">TERISI</span>');
            return `
                <button type="button" onclick="selectBlueprintCellById('${cid}')"
                    class="p-2 rounded-xl border-2 border-amber-500 bg-amber-50 hover:bg-amber-100 text-left transition cursor-pointer flex flex-col justify-between min-h-[82px] ${isSel ? 'ring-2 ring-[#0170b9]' : ''} ${flash ? 'twin-slot-live-flash' : ''}">
                    <div class="flex items-center justify-between gap-1">
                        <span class="font-mono font-black text-[10.5px] text-slate-900">${meta.code}</span>
                        ${stBadgeHtml}
                    </div>
                    <div class="mt-1">
                        <div class="font-mono font-black text-[10.5px] text-blue-900 truncate"><i class="fa-solid fa-truck-front mr-1"></i>${escapeHtmlTwin(st.truck_plate || 'TRUK AKTIF')}</div>
                        <div class="font-mono text-[9px] text-slate-700 truncate">${escapeHtmlTwin(st.container_number || (isWaitOut ? 'CHASSIS KOSONG' : 'Scan OCR...'))}</div>
                    </div>
                    <div class="flex items-center justify-between text-[8px] font-mono text-amber-900 mt-1 pt-1 border-t border-amber-200">
                        <span>${meta.has_weighbridge ? 'VGM 80T' : 'RFID/OCR'}</span>
                        <span>${isOpen ? 'Palang Buka' : (isWaitOut ? 'Palang Tutup' : (st.weight_kg ? (Number(st.weight_kg) / 1000).toFixed(1) + 'T' : 'Standby'))}</span>
                    </div>
                </button>
            `;
        }

        return `
            <button type="button" onclick="selectBlueprintCellById('${cid}')"
                class="p-2 rounded-xl border border-dashed border-emerald-400 bg-white hover:bg-emerald-50/80 text-center transition cursor-pointer flex flex-col items-center justify-between min-h-[82px] ${isSel ? 'ring-2 ring-[#0170b9]' : ''} ${flash ? 'twin-slot-live-flash' : ''}">
                <div class="flex items-center justify-between w-full text-[9.5px] font-mono">
                    <strong class="text-slate-700">${meta.code}</strong>
                    ${meta.has_weighbridge ? '<span class="px-1 rounded bg-slate-100 text-slate-600 text-[8px] font-bold">80T</span>' : '<span class="text-[8px] text-slate-400">OCR</span>'}
                </div>
                <div class="my-1">
                    <div class="text-[10px] font-black text-emerald-700 uppercase">LAJUR KOSONG</div>
                    <div class="text-[8.5px] font-mono text-slate-400">Siaga Terima Truk</div>
                </div>
                <div class="w-full h-1.5 rounded-full bg-rose-500/75" title="Palang Barrier Tertutup (Aman)"></div>
            </button>
        `;
    };

    const inHtml = TWIN_GATE_LANES.filter(l => l.direction === 'IN').map(renderLaneCard).join('');
    const outHtml = TWIN_GATE_LANES.filter(l => l.direction === 'OUT').map(renderLaneCard).join('');
    const emptyLanesCnt = Math.max(0, TWIN_GATE_LANES.length - activeLanesCnt);

    renderBlueprintKpis([
        { label: 'Total Lajur', value: '10 Lajur', cls: 'bg-slate-50 border-slate-200 text-slate-800' },
        { label: 'Lajur Aktif', value: `${activeLanesCnt} Terisi`, cls: 'bg-amber-50 border-amber-300 text-amber-900' },
        { label: 'Lajur Kosong', value: `${emptyLanesCnt} Siaga`, cls: 'bg-emerald-50 border-emerald-300 text-emerald-800' },
        { label: 'Pre-Gate Queue', value: `${preQueue.length} Truk`, cls: 'bg-sky-50 border-sky-200 text-sky-800' }
    ]);

    const queuePills = preQueue.length > 0
        ? preQueue.map(pq => `<span class="px-2 py-1 rounded-lg bg-sky-50 border border-sky-200 font-mono text-[9.5px] text-sky-900"><strong>${escapeHtmlTwin(pq.truck_plate)}</strong> &bull; ${escapeHtmlTwin(pq.container_number)} &rarr; Blok ${escapeHtmlTwin(pq.target_block || 'A')}</span>`).join('')
        : '<span class="text-[10px] font-mono text-slate-400 italic">Tidak ada antrean pre-gate tertunda (Zero Congestion).</span>';

    const outHistoryPills = recentOut.length > 0
        ? recentOut.slice(0, 3).map(go => `<span class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 font-mono text-[9px] text-slate-700">${escapeHtmlTwin(go.license_plate)} (${escapeHtmlTwin(go.container_number || '-')}) &#10003;</span>`).join('')
        : '<span class="text-[9.5px] font-mono text-slate-400">Belum ada riwayat rilis baru</span>';

    const vp = document.getElementById('zbBlueprintViewport');
    if (vp) {
        vp.innerHTML = `
            <div class="bg-white/95 rounded-xl p-2.5 border border-sky-200 space-y-1.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10.5px] font-extrabold uppercase text-sky-900"><i class="fa-solid fa-arrow-down text-sky-600 mr-1"></i>Zona Inbound — 6 Lajur Gate-In (IN-01 s/d IN-06)</span>
                    <span class="text-[9px] font-mono text-slate-500">Klik lajur = Zoom 3D</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-1.5">${inHtml}</div>
            </div>

            <div class="bg-white/95 rounded-xl p-2.5 border border-orange-200 space-y-1.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10.5px] font-extrabold uppercase text-orange-900"><i class="fa-solid fa-arrow-up text-orange-600 mr-1"></i>Zona Outbound — 4 Lajur Gate-Out (OUT-01 s/d OUT-04)</span>
                    <span class="text-[9px] font-mono text-slate-500">Interlock SPPB &amp; Lunas</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">${outHtml}</div>
            </div>

            <div class="bg-white/90 rounded-xl p-2.5 border border-slate-200 space-y-1.5">
                <div class="text-[10px] font-extrabold uppercase text-slate-700">Antrean Pre-Advice Mendekat &amp; Gate-Out Terakhir</div>
                <div class="flex flex-wrap gap-1.5">${queuePills}</div>
                <div class="pt-1 border-t border-slate-100 flex flex-wrap items-center gap-1.5">
                    <span class="text-[9px] font-mono font-bold text-slate-400">Gate-Out Terakhir:</span>
                    ${outHistoryPills}
                </div>
            </div>
        `;
    }
}

// 14D. DESAIN ARSITEKTUR INTERMODAL RAIL SIDING PASOSO (GERBONG DATAR KOSONG VS TERISI)
function renderRailSidingBlueprint(physical) {
    const iconEl = document.getElementById('zbHeaderIcon');
    const titleEl = document.getElementById('zbHeaderTitle');
    const subEl = document.getElementById('zbHeaderSubtitle');
    if (iconEl) {
        iconEl.className = 'w-8 h-8 rounded-xl bg-orange-600 text-white flex items-center justify-center text-sm shrink-0 shadow-2xs';
        iconEl.innerHTML = '<i class="fa-solid fa-train"></i>';
    }
    if (titleEl) titleEl.textContent = 'Desain Jalur Rel Intermodal & Gerbong Datar PPCW';
    if (subEl) subEl.textContent = 'Pemetaan Rangkaian Kereta Api Barang Pasoso & Kapasitas Gerbong Kosong vs Terisi';

    const allTrainsRaw = (physical.trains && physical.trains.length > 0)
        ? physical.trains
        : [{ train_code: 'KA 2518', origin: 'Stasiun Pasoso', destination: 'CIDP Dry Port', total_wagons: 8, loaded_wagons: 0, status: 'scheduled', direction: 'INBOUND' }];
    const inCandsBp  = allTrainsRaw.filter(t => String(t.direction || '').toUpperCase() === 'INBOUND' || /2518|2520/.test(String(t.train_code || '')));
    const outCandsBp = allTrainsRaw.filter(t => !inCandsBp.includes(t));
    const bpIn  = inCandsBp.find(t => ['arrived', 'unloading'].includes(String(t.status || '').toLowerCase()) && Number(t.loaded_wagons || 0) > 0) || inCandsBp[0];
    const bpOut = outCandsBp.find(t => ['loading', 'arrived'].includes(String(t.status || '').toLowerCase())) || outCandsBp[0];
    const trains = [bpIn, bpOut].filter(Boolean);
    const onRail = physical.on_rail_containers || [];
    const rtg01 = (physical.equipment && physical.equipment['RTG-01']) ? physical.equipment['RTG-01'] : { status: 'idle' };

    let totalWagonsAll = 0;
    let loadedWagonsAll = 0;

    const consistsHtml = trains.map((tr, tIdx) => {
        const totW = Math.max(4, Math.min(12, parseInt(tr.total_wagons || '8', 10) || 8));
        const trCodeUp = String(tr.train_code || '').toUpperCase();
        const trDirUp = String(tr.direction || '').toUpperCase();
        const ctrsForTr = onRail.filter(c => {
            const cTr = String(c.assigned_train_code || c.train_code || '').toUpperCase();
            if (cTr) return cTr === trCodeUp;
            return trDirUp === 'INBOUND'
                ? (String(c.arrival_mode || '').toUpperCase() === 'RAIL' || String(c.flow_direction || '').toUpperCase() === 'IMPORT_FULL')
                : String(c.flow_direction || '').toUpperCase() !== 'IMPORT_FULL';
        });
        totalWagonsAll += totW;

        let wagonsHtml = `
            <div class="p-2 rounded-xl bg-slate-900 text-white border-2 border-orange-500 flex flex-col justify-between min-h-[68px]">
                <div class="flex items-center justify-between text-[9px] font-mono text-orange-400 font-bold">
                    <span>LOKOMOTIF</span>
                    <i class="fa-solid fa-train"></i>
                </div>
                <div class="font-mono font-black text-[10.5px]">${escapeHtmlTwin(tr.locomotive_no || ('CC 206-' + (13 + tIdx)))}</div>
                <div class="text-[8.5px] font-mono text-emerald-400">${escapeHtmlTwin(String(tr.status || 'SCHEDULED').toUpperCase())}</div>
            </div>
        `;

        let thisLoaded = 0;
        for (let w = 1; w <= totW; w++) {
            const wCode = `GRB-${String(w).padStart(2, '0')}`;
            const assignedCtr = ctrsForTr[w - 1] || null;

            if (assignedCtr) {
                thisLoaded++;
                loadedWagonsAll++;
                const cid = registerZbCellPayload({ kind: 'CONTAINER_OCCUPIED', data: assignedCtr });
                const flash = recentChangedKeys.has(`CNT:${assignedCtr.container_number}`);
                wagonsHtml += `
                    <button type="button" onclick="selectBlueprintCellById('${cid}')"
                        class="p-2 rounded-xl border-2 border-indigo-600 bg-indigo-50 hover:bg-indigo-100 text-left transition cursor-pointer flex flex-col justify-between min-h-[68px] ${flash ? 'twin-slot-live-flash' : ''}">
                        <div class="flex items-center justify-between gap-1">
                            <span class="text-[8.5px] font-mono font-black text-indigo-950">${wCode}</span>
                            <span class="px-1 rounded bg-indigo-600 text-white text-[7.5px] font-black">TERISI</span>
                        </div>
                        <div class="font-mono font-black text-[9.5px] text-slate-900 truncate mt-1">${escapeHtmlTwin(assignedCtr.container_number)}</div>
                        <div class="text-[8px] font-mono text-indigo-700">${(Number(assignedCtr.weight || 24000) / 1000).toFixed(1)}T • ${escapeHtmlTwin(assignedCtr.customs || 'SPPB')}</div>
                    </button>
                `;
            } else {
                const cid = registerZbCellPayload({
                    kind: 'SLOT_EMPTY',
                    addr: `${tr.train_code} • Gerbong Datar ${wCode} (KOSONG)`,
                    note: 'Twistlock gerbong datar terbuka & kosong — siap pemuatan Lo-Lo kontainer oleh Gantry Crane RTG-01.'
                });
                wagonsHtml += `
                    <button type="button" onclick="selectBlueprintCellById('${cid}')"
                        class="p-2 rounded-xl border border-dashed border-emerald-400 bg-white hover:bg-emerald-50 text-center transition cursor-pointer flex flex-col items-center justify-center min-h-[68px]">
                        <span class="text-[8.5px] font-mono font-bold text-slate-600">${wCode}</span>
                        <span class="text-[9.5px] font-black text-emerald-700 mt-0.5">KOSONG</span>
                        <span class="text-[8px] font-mono text-slate-400">Siap Muat</span>
                    </button>
                `;
            }
        }

        return `
            <div class="bg-white/95 rounded-xl p-2.5 border border-slate-200 space-y-2">
                <div class="flex items-center justify-between flex-wrap gap-1 text-[10px] font-mono">
                    <div>
                        <strong class="text-slate-900 text-[11px]">RANGKAIAN ${escapeHtmlTwin(tr.train_code)}</strong>
                        <span class="text-slate-500 ml-1">(${escapeHtmlTwin(tr.origin || 'CIDP')} &rarr; ${escapeHtmlTwin(tr.destination || 'Pelabuhan')})</span>
                    </div>
                    <span><strong class="text-indigo-700">${thisLoaded} Terisi</strong> &bull; <strong class="text-emerald-700">${totW - thisLoaded} Gerbong Kosong</strong></span>
                </div>
                <div class="grid grid-cols-3 sm:grid-cols-5 gap-1.5 border-b-4 border-slate-600 pb-2">${wagonsHtml}</div>
            </div>
        `;
    }).join('');

    const emptyWagonsAll = Math.max(0, totalWagonsAll - loadedWagonsAll);
    renderBlueprintKpis([
        { label: 'Kapasitas Rel', value: `${totalWagonsAll} Gerbong`, cls: 'bg-slate-50 border-slate-200 text-slate-800' },
        { label: 'Gerbong Terisi', value: `${loadedWagonsAll} Box`, cls: 'bg-indigo-50 border-indigo-300 text-indigo-900' },
        { label: 'Gerbong Kosong', value: `${emptyWagonsAll} Kosong`, cls: 'bg-emerald-50 border-emerald-300 text-emerald-800' },
        { label: 'Gantry RTG-01', value: String(rtg01.status || 'STANDBY').toUpperCase(), cls: 'bg-amber-50 border-amber-200 text-amber-900' }
    ]);

    const vp = document.getElementById('zbBlueprintViewport');
    if (vp) {
        vp.innerHTML = `<div class="space-y-2.5">${consistsHtml}</div>`;
    }
}

function initTwinDeepLinking() {
    const p = new URLSearchParams(window.location.search);
    const focusBox = p.get('focus_box') || p.get('ctr') || p.get('search');
    const viewParam = (p.get('view') || p.get('zone') || '').toLowerCase();
    const blockParam = (p.get('highlight_block') || p.get('block') || '').toUpperCase();
    const facParam = (p.get('fac_id') || '').toLowerCase();

    setTimeout(() => {
        if (viewParam === 'cfs') {
            setTwin3DCamera('cfs');
        } else if (viewParam === 'reefer' || blockParam === 'REEFER' || blockParam === 'R') {
            setTwin3DCamera('reefer');
        } else if (viewParam === 'rail' || blockParam === 'D' || blockParam === 'RAIL') {
            setTwin3DCamera('rail');
        } else if (viewParam === 'gate' || facParam.includes('gate')) {
            setTwin3DCamera('gate');
        } else if (blockParam) {
            setTwin3DCamera(getBlockCameraPreset(blockParam));
        } else if (viewParam === 'yard') {
            setTwin3DCamera('yard');
        }

        if (focusBox) {
            const clean = focusBox.replace(/[^A-Z0-9]/gi, '').toUpperCase();
            const slots = (currentTwinState?.physical?.active_slots) || [];
            const transit = (currentTwinState?.physical?.in_transit_containers) || [];
            const onRail = (currentTwinState?.physical?.on_rail_containers) || [];
            const match = slots.concat(transit, onRail).find(s =>
                String(s.container_number || '').replace(/[^A-Z0-9]/gi, '').toUpperCase() === clean
            );
            if (match) {
                setTwin3DCamera(getBlockCameraPreset(match.block));
                inspectTwinSlotOrPallet({ slotData: match });
            }
        }
    }, 250);
}

window._twinLastAiReplayTs = 0;
window.replayAiTwinMotion = function(payload) {
    if (!payload || typeof payload !== 'object') return;
    const nowTs = Date.now();
    if (nowTs - (window._twinLastAiReplayTs || 0) < 120) return;
    window._twinLastAiReplayTs = nowTs;

    const validZones = ['overview', 'cfs', 'gate', 'yard', 'reefer', 'rail', 'top'];
    const zone = validZones.includes(String(payload.focus_zone || '').toLowerCase())
        ? String(payload.focus_zone).toLowerCase()
        : 'overview';
    if (typeof setTwin3DCamera === 'function') {
        setTwin3DCamera(zone);
    }

    if (typeof triggerTwinImmediateSync === 'function') {
        triggerTwinImmediateSync(true);
    }

    if (Array.isArray(payload.events) && payload.events.length > 0 && typeof renderEventTicker === 'function') {
        renderEventTicker(payload.events);
    }

    const blkSvgCenters = {
        A: { x: 270, y: 250, eq: 'rtg02', color: 0x06b6d4 },
        B: { x: 490, y: 250, eq: 'rtg03', color: 0x06b6d4 },
        C: { x: 270, y: 470, eq: 'rtg04', color: 0x06b6d4 },
        D: { x: 490, y: 470, eq: 'rtg05', color: 0x0ea5e9 },
        REEFER: { x: 770, y: 250, eq: 'rs03', color: 0x10b981 },
        E: { x: 770, y: 470, eq: 'rs02', color: 0xf59e0b },
        DG: { x: 770, y: 470, eq: 'rs02', color: 0xf59e0b },
        EMPTY: { x: 1005, y: 250, eq: 'rs04', color: 0x38bdf8 },
        RAIL: { x: 490, y: 635, eq: 'rtg01', color: 0x6366f1 },
        CFS: { x: 103, y: 308, eq: 'fl04', color: 0x10b981 },
        GATE: { x: 735, y: 30, eq: null, color: 0xf97316 }
    };

    const ops = Array.isArray(payload.ops) ? payload.ops : [];
    const evs = Array.isArray(payload.events) ? payload.events : [];
    const items = ops.length > 0 ? ops : evs;

    items.forEach((item, i) => {
        setTimeout(() => {
            const zKey = String(item.block || item.to_block || item.zone || zone).toUpperCase();
            const mapKey = blkSvgCenters[zKey] ? zKey : (zKey === 'YARD' ? 'A' : (blkSvgCenters[zone.toUpperCase()] ? zone.toUpperCase() : 'A'));
            const meta = blkSvgCenters[mapKey] || blkSvgCenters.A;

            if (typeof svgTo3D === 'function' && typeof spawn3DPulseRing === 'function') {
                const p3 = svgTo3D(meta.x, meta.y);
                spawn3DPulseRing(p3.x, p3.z, meta.color);
            }
            if (window.twinMotionController && meta.eq) {
                const eqKey = String(item.equipment_id || meta.eq).toLowerCase().replace(/[^a-z0-9]/g, '');
                let nodeId = 'YARD_BLOCK_A_APRON';
                if (mapKey === 'RAIL') nodeId = 'RAIL_TRACK_TOP';
                else if (mapKey === 'CFS') nodeId = (String(item.event_type || '').indexOf('OUT') >= 0) ? 'CFS_DOOR_3' : 'CFS_RACK_MID';
                else if (window.TwinMotionEngine && typeof TwinMotionEngine.resolveApronTargetForBlock === 'function') {
                    nodeId = TwinMotionEngine.resolveApronTargetForBlock(mapKey, Number(item.bay || 1)).nodeId;
                }
                if (eqKey && typeof window.twinMotionController.triggerEquipmentWorkCycle === 'function') {
                    window.twinMotionController.triggerEquipmentWorkCycle(eqKey, {
                        nodeId: nodeId,
                        lookAtSvg: { x: meta.x, y: meta.y },
                        tier: 1,
                        mode: 'AI_EXEC'
                    });
                }
            }
            if (typeof triggerEventVisualFeedback === 'function') {
                triggerEventVisualFeedback({
                    event_type: item.event_type || item.tool || 'AI_3D_ACTION',
                    container_number: item.container_number || '',
                    notes: item.message || item.notes || ('AI menggerakkan zona ' + mapKey)
                });
            }
        }, i * 320);
    });
};

window.addEventListener('message', function(ev) {
    if (ev.origin !== window.location.origin) return;
    if (ev.data && ev.data.type === 'CIDP_AI_OP_EXECUTED') {
        window.replayAiTwinMotion(ev.data.payload || ev.data);
    }
});

window.aiTwinQuickExecute = async function(presetPrompt) {
    const inp = document.getElementById('twinAiPromptInput');
    const btn = document.getElementById('twinAiRunBtn');
    const stLine = document.getElementById('twinAiStatusLine');
    const prompt = String(presetPrompt || (inp ? inp.value : '') || '').trim();
    if (!prompt) {
        if (inp) inp.focus();
        return;
    }
    if (presetPrompt && inp) inp.value = presetPrompt;
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-[9px]"></i><span>Memproses...</span>';
    }
    if (stLine) {
        stLine.classList.remove('hidden');
        stLine.textContent = 'AI sedang merencanakan & mengeksekusi operasi 3D...';
    }
    try {
        const res = await fetch('api/ai_agent.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ action: 'prompt', session_key: 'twin_3d', prompt: prompt })
        });
        const data = await res.json();
        const shortText = String(data.summary || data.message || 'Selesai').replace(/\s+/g, ' ').slice(0, 140);
        if (stLine) stLine.textContent = shortText;
        if (data.twin_sync && data.twin_sync.mutated) {
            window.replayAiTwinMotion(data.twin_sync);
            try {
                if (window._twinSyncChannel) {
                    window._twinSyncChannel.postMessage({ type: 'CIDP_AI_OP_EXECUTED', payload: data.twin_sync });
                }
                localStorage.setItem('cidp_twin_sync_pulse', JSON.stringify({ ts: Date.now(), type: 'CIDP_AI_OP_EXECUTED', payload: data.twin_sync }));
            } catch (e) {}
            if (inp && !presetPrompt) inp.value = '';
        } else if (typeof triggerTwinImmediateSync === 'function') {
            triggerTwinImmediateSync(true);
        }
    } catch (e) {
        if (stLine) stLine.textContent = 'Gagal memanggil AI Agent.';
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-play text-[9px]"></i><span>Eksekusi 3D</span>';
        }
    }
};

// Start 3D WebGL Digital Twin & SSE Stream on DOM Ready
document.addEventListener('DOMContentLoaded', function() {
    initTwinWebGL();
    try {
        applyTwinStateUpdate(currentTwinState, true);
    } catch (err) {
        console.error('[Twin Initial Update]', err);
    }
    initTwinStream();
    bindTwinCrossTabSyncListeners();
    runTwinMasterRenderLoop();
    initTwinDeepLinking();
    const twinAiInput = document.getElementById('twinAiPromptInput');
    if (twinAiInput) {
        twinAiInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                window.aiTwinQuickExecute();
            }
        });
    }
});
</script>
