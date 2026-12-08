<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Konsol Chat AI Agent Co-Pilot (Clean Conversational UI + Dynamic Chart.js Visual Artifacts)
 * File: pages/ai_agent.php
 */
require_once __DIR__ . '/../api/ai_agent_helper.php';
ensure_ai_agent_schema($pdo);

$initConfig = ai_agent_get_config($pdo, true);
$initLogs = ai_agent_list_logs($pdo, 40);
$initSessions = ai_agent_list_sessions($pdo, 35);
$initTools = array_map(static fn($d) => [
    'name' => $d['name'],
    'description' => $d['description'],
], ai_agent_tool_declarations());
$initSense = ai_agent_sense_snapshot($pdo);
$initLive = $initSense['summary'] ?? [];
?>

<style>
.ai-canvas-bg {
    background-color: #fbfcfe;
    background-image:
        radial-gradient(at 100% 0%, rgba(1, 112, 185, 0.07) 0px, transparent 48%),
        radial-gradient(at 0% 100%, rgba(234, 88, 12, 0.06) 0px, transparent 45%),
        radial-gradient(#cbd5e1 0.65px, transparent 0.65px);
    background-size: 100% 100%, 100% 100%, 22px 22px;
}
.ai-orb-ring {
    background: conic-gradient(from 140deg, #002f5e, #0170b9, #ea580c, #f59e0b, #002f5e);
}
@keyframes aiWave {
    0%, 80%, 100% { transform: scale(0.7); opacity: 0.45; }
    40% { transform: scale(1.15); opacity: 1; }
}
.ai-wave-dot { animation: aiWave 1.2s infinite ease-in-out both; }
.ai-wave-dot:nth-child(2) { animation-delay: 0.16s; }
.ai-wave-dot:nth-child(3) { animation-delay: 0.32s; }
@keyframes aiCardIn {
    from { opacity: 0; transform: translateY(6px); }
    to { opacity: 1; transform: translateY(0); }
}
.ai-msg-in { animation: aiCardIn 0.24s ease-out both; }
</style>

<div class="bg-white border border-slate-200/90 rounded-3xl shadow-[0_22px_55px_-24px_rgba(0,47,94,0.22)] flex flex-col h-[calc(100vh-132px)] min-h-[580px] max-h-[880px] overflow-hidden relative">
    <!-- HEADER BAR ELEGAN MARITIM -->
    <div class="relative px-4 sm:px-5 py-2.5 bg-gradient-to-r from-[#002244] via-[#003a70] to-[#01579b] text-white flex flex-wrap xl:flex-nowrap items-center justify-between gap-2 shrink-0 overflow-hidden">
        <div class="pointer-events-none absolute -right-12 -top-12 w-44 h-44 rounded-full bg-orange-500/20 blur-2xl"></div>
        <div class="pointer-events-none absolute left-1/3 -bottom-16 w-52 h-32 rounded-full bg-sky-400/15 blur-2xl"></div>

        <div class="relative flex items-center gap-2.5 min-w-0">
            <div class="w-9 h-9 rounded-2xl bg-gradient-to-br from-[#ea580c] to-amber-500 text-white flex items-center justify-center shadow-lg shadow-orange-600/35 ring-2 ring-white/20 shrink-0">
                <i class="fa-solid fa-wand-magic-sparkles text-sm"></i>
            </div>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-sm sm:text-[15px] font-extrabold tracking-tight text-white whitespace-nowrap">AI Co-Pilot Control Tower</h1>
                    <button type="button" id="aiOpenConfigBtn" onclick="aiOpenConfigModal()"
                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 backdrop-blur-md text-[11px] font-bold text-white/95 transition-all cursor-pointer">
                        <span id="aiBrainDot" class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>
                        <span id="aiBrainLabel"><?= htmlspecialchars(strtoupper($initConfig['provider'])) ?></span>
                        <i class="fa-solid fa-sliders text-white/70 text-[10px]"></i>
                    </button>
                </div>
                <p class="text-[11px] text-sky-100/80 hidden 2xl:block truncate">Universal AI Co-Pilot &bull; Radar Mitigasi Risiko Terminal CIDP</p>
            </div>
        </div>

        <div class="relative flex flex-wrap items-center gap-1.5 shrink-0">
            <div class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-white/15 bg-white/10 backdrop-blur-md">
                <i class="fa-solid fa-shield-halved text-amber-300 text-[11px]"></i>
                <select id="aiGuardrailSelect" onchange="aiQuickChangeGuardrail(this.value)"
                    class="text-[11px] font-bold text-white bg-transparent focus:outline-none cursor-pointer [&>option]:text-slate-900">
                    <option value="balanced" <?= $initConfig['guardrail_policy'] === 'balanced' ? 'selected' : '' ?>>Seimbang</option>
                    <option value="autonomous" <?= $initConfig['guardrail_policy'] === 'autonomous' ? 'selected' : '' ?>>Otonom</option>
                    <option value="strict_hitl" <?= $initConfig['guardrail_policy'] === 'strict_hitl' ? 'selected' : '' ?>>Strict HITL</option>
                </select>
            </div>

            <button type="button" id="aiToggleRiskBtn" onclick="aiToggleRiskPanel()"
                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-amber-300/60 bg-white/20 hover:bg-white/25 backdrop-blur-md text-xs font-semibold text-white transition-all cursor-pointer">
                <i class="fa-solid fa-heart-pulse text-amber-300"></i>
                <span class="hidden md:inline">Radar &amp; 3D</span>
            </button>

            <button type="button" id="aiHeaderLiveTwinBtn" onclick="aiSwitchRightTab('twin3d', true)"
                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-cyan-300/45 bg-cyan-500/20 hover:bg-cyan-500/35 backdrop-blur-md text-xs font-semibold text-white transition-all cursor-pointer" title="Tampilkan Live 3D Twin di sebelah chat">
                <i class="fa-solid fa-cube text-cyan-300"></i>
                <span class="hidden md:inline">Live 3D</span>
            </button>

            <button type="button" id="aiToggleHistoryBtn" onclick="aiToggleHistorySidebar()"
                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-white/20 bg-white/10 hover:bg-white/20 backdrop-blur-md text-xs font-semibold text-white transition-all cursor-pointer">
                <i class="fa-solid fa-clock-rotate-left text-sky-200"></i>
                <span class="hidden md:inline">Riwayat</span>
                <span id="aiSessionCountBadge" class="px-1.5 py-0.5 rounded-full bg-white/20 text-white text-[10px] font-bold"><?= count($initSessions) ?></span>
            </button>

            <button type="button" id="aiOpenDrawerBtn" onclick="aiOpenDrawer('audit')"
                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-white/20 bg-white/10 hover:bg-white/20 backdrop-blur-md text-xs font-semibold text-white transition-all cursor-pointer">
                <i class="fa-solid fa-layer-group text-amber-300"></i>
                <span class="hidden md:inline">Audit &amp; Tools</span>
                <span id="aiHitlBadgeTop" class="hidden px-1.5 py-0.5 rounded-full bg-amber-400 text-slate-950 text-[10px] font-extrabold animate-pulse"></span>
            </button>

            <button type="button" onclick="aiNewChatSession()"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-gradient-to-r from-[#ea580c] to-amber-500 hover:from-orange-500 hover:to-amber-400 text-white text-xs font-extrabold shadow-md shadow-orange-600/30 transition-all cursor-pointer">
                <i class="fa-solid fa-plus text-[11px]"></i>
                <span>Sesi Baru</span>
            </button>
        </div>
    </div>

    <!-- BODY: COLLAPSIBLE CHAT HISTORY SIDEBAR + KOLOM CHAT UTAMA -->
    <div class="flex-1 min-h-0 flex overflow-hidden relative">
        <!-- Sidebar Riwayat Percakapan -->
        <aside id="aiHistorySidebar"
            class="hidden absolute md:static inset-y-0 left-0 z-20 w-72 border-r border-slate-200/80 bg-white/95 md:bg-slate-50/80 backdrop-blur-md flex-col shrink-0 shadow-xl md:shadow-none">
            <div class="px-4 py-3 border-b border-slate-200/80 flex items-center justify-between gap-2">
                <span class="text-xs font-extrabold text-[#002f5e] tracking-wide uppercase">Riwayat Percakapan</span>
                <button type="button" onclick="aiToggleHistorySidebar(false)" class="w-6 h-6 rounded-lg hover:bg-slate-200/70 text-slate-400 hover:text-slate-700 text-xs flex items-center justify-center cursor-pointer" title="Tutup panel">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="p-2.5 border-b border-slate-200/60">
                <input id="aiHistorySearch" type="text" oninput="aiRenderHistorySidebar()" placeholder="Cari percakapan lama..."
                    class="w-full px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:border-[#0170b9]">
            </div>
            <div id="aiHistoryList" class="flex-1 overflow-y-auto p-2 space-y-1"></div>
        </aside>

        <!-- Kolom Chat Utama (Kanvas Scroll + Floating Input Dock) -->
        <div class="flex-1 min-w-0 flex flex-col overflow-hidden ai-canvas-bg">
            <!-- KANVAS CHAT -->
            <div id="aiChatScroll" class="flex-1 overflow-y-auto px-4 sm:px-8 py-6">
        <div class="max-w-3xl mx-auto space-y-5">
            <!-- Welcome Empty State Elegan & Cethar -->
            <div id="aiWelcomeState" class="py-6 sm:py-10 space-y-6">
                <div class="text-center space-y-3">
                    <div class="inline-flex p-[2px] rounded-3xl ai-orb-ring shadow-xl shadow-[#0170b9]/20 mx-auto">
                        <div class="w-14 h-14 rounded-[22px] bg-[#002244] text-white flex items-center justify-center text-2xl relative">
                            <i class="fa-solid fa-robot text-amber-300"></i>
                            <span class="absolute -bottom-1 -right-1 w-4 h-4 rounded-full bg-emerald-400 border-2 border-[#002244]"></span>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white border border-slate-200/90 shadow-xs text-[11px] font-semibold text-slate-600">
                            <span class="w-1.5 h-1.5 rounded-full bg-[#ea580c] animate-pulse"></span>
                            <span>CY <?= (int)($initLive['containers_in_yard'] ?? 0) ?> Box</span>
                            <span class="text-slate-300">&bull;</span>
                            <span>Gate <?= (int)($initLive['trucks_at_gate'] ?? 0) ?> Aktif</span>
                            <span class="text-slate-300">&bull;</span>
                            <span><?= (int)($initLive['trucks_scheduled'] ?? 0) ?> Pre-Advice</span>
                        </div>
                        <h2 class="text-2xl sm:text-3xl font-extrabold text-[#002f5e] tracking-tight">
                            Universal AI &amp; Risk Co-Pilot
                        </h2>
                        <p class="text-xs sm:text-sm text-slate-500 max-w-lg mx-auto leading-relaxed">
                            Bebas tanya topik umum apa saja (penulisan, kode, kurs, berita web), atau pantau risiko, mitigasi &amp; orkestrasi live terminal CIDP.
                        </p>
                    </div>
                </div>

                <!-- 4 Kartu Aksi Cerdas -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-2xl mx-auto">
                    <button type="button" onclick="aiSendText('Analisis risiko operasional terminal saat ini dan berikan langkah mitigasinya')"
                        class="group text-left p-3.5 rounded-2xl bg-white border border-slate-200/90 hover:border-orange-300 shadow-xs hover:shadow-md hover:-translate-y-0.5 transition-all cursor-pointer flex items-start gap-3">
                        <div class="w-9 h-9 rounded-xl bg-orange-50 text-[#ea580c] border border-orange-100 flex items-center justify-center shrink-0 group-hover:bg-[#ea580c] group-hover:text-white transition-colors">
                            <i class="fa-solid fa-shield-halved text-sm"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="text-xs font-extrabold text-slate-900 flex items-center justify-between">
                                <span>Analisis Risiko &amp; Mitigasi</span>
                                <i class="fa-solid fa-arrow-right text-[10px] text-slate-300 group-hover:text-[#ea580c] transition-colors"></i>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-0.5 leading-snug">Audit hambatan Gate, Yard, Pabean &amp; rekomendasi solusi</p>
                        </div>
                    </button>

                    <button type="button" onclick="aiSendText('Dwelling time berapa sekarang? Tampilkan grafik')"
                        class="group text-left p-3.5 rounded-2xl bg-white border border-slate-200/90 hover:border-amber-300 shadow-xs hover:shadow-md hover:-translate-y-0.5 transition-all cursor-pointer flex items-start gap-3">
                        <div class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 border border-amber-100 flex items-center justify-center shrink-0 group-hover:bg-amber-500 group-hover:text-white transition-colors">
                            <i class="fa-solid fa-clock text-sm"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="text-xs font-extrabold text-slate-900 flex items-center justify-between">
                                <span>Dwelling Time &amp; Overstay</span>
                                <i class="fa-solid fa-arrow-right text-[10px] text-slate-300 group-hover:text-amber-600 transition-colors"></i>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-0.5 leading-snug">Rata-rata lama inap CY &amp; eksposur demurrage</p>
                        </div>
                    </button>

                    <button type="button" onclick="aiSendText('Berapa kurs 1 USD ke Rupiah hari ini dan ringkasan berita logistik Tanjung Priok terbaru?')"
                        class="group text-left p-3.5 rounded-2xl bg-white border border-slate-200/90 hover:border-sky-300 shadow-xs hover:shadow-md hover:-translate-y-0.5 transition-all cursor-pointer flex items-start gap-3">
                        <div class="w-9 h-9 rounded-xl bg-sky-50 text-[#0170b9] border border-sky-100 flex items-center justify-center shrink-0 group-hover:bg-[#0170b9] group-hover:text-white transition-colors">
                            <i class="fa-solid fa-globe text-sm"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="text-xs font-extrabold text-slate-900 flex items-center justify-between">
                                <span>Universal Web: Kurs &amp; Berita</span>
                                <i class="fa-solid fa-arrow-right text-[10px] text-slate-300 group-hover:text-[#0170b9] transition-colors"></i>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-0.5 leading-snug">Live USD/IDR, berita terkini, atau tanya topik umum bebas</p>
                        </div>
                    </button>

                    <button type="button" onclick="aiSendText('Siapa 3 pemilik kontainer terbanyak saat ini dan cek kesiapan Blok D KA 2519')"
                        class="group text-left p-3.5 rounded-2xl bg-white border border-slate-200/90 hover:border-indigo-300 shadow-xs hover:shadow-md hover:-translate-y-0.5 transition-all cursor-pointer flex items-start gap-3">
                        <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 border border-indigo-100 flex items-center justify-center shrink-0 group-hover:bg-indigo-600 group-hover:text-white transition-colors">
                            <i class="fa-solid fa-train-subway text-sm"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="text-xs font-extrabold text-slate-900 flex items-center justify-between">
                                <span>Top Pemilik &amp; Blok D Rel KA</span>
                                <i class="fa-solid fa-arrow-right text-[10px] text-slate-300 group-hover:text-indigo-600 transition-colors"></i>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-0.5 leading-snug">Peringkat shipping line &amp; kesiapan muat KA 2519</p>
                        </div>
                    </button>
                </div>
            </div>

            <!-- STREAM PERCAKAPAN -->
            <div id="aiChatMessages" class="space-y-6"></div>

            <!-- INDIKATOR THINKING -->
            <div id="aiThinkingBubble" class="hidden ai-msg-in">
                <div class="flex items-start gap-3">
                    <div class="w-8 h-8 rounded-xl bg-gradient-to-br from-[#ea580c] to-amber-500 text-white flex items-center justify-center shrink-0 mt-0.5 shadow-sm shadow-orange-500/25">
                        <i class="fa-solid fa-robot text-xs"></i>
                    </div>
                    <div class="rounded-2xl border border-slate-200/90 bg-white/95 backdrop-blur-sm px-4 py-3 text-xs text-slate-600 shadow-sm inline-flex items-center gap-3">
                        <span class="inline-flex items-center gap-1">
                            <span class="w-1.5 h-1.5 rounded-full bg-[#ea580c] ai-wave-dot"></span>
                            <span class="w-1.5 h-1.5 rounded-full bg-[#0170b9] ai-wave-dot"></span>
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500 ai-wave-dot"></span>
                        </span>
                        <span class="font-medium text-slate-700">Menyinkronkan data terminal &amp; merangkai jawaban...</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- INPUT COMPOSER DOCK BAWAH (ELEVATED) -->
    <div class="px-4 sm:px-8 py-3.5 border-t border-slate-200/70 bg-white/90 backdrop-blur-md shrink-0 relative">
        <!-- Popover Aksi Cepat (muncul saat klik tombol +) -->
        <div id="aiQuickMenu" class="hidden max-w-3xl mx-auto mb-2.5 p-3 rounded-2xl border border-slate-200/90 bg-white shadow-xl shadow-slate-900/10">
            <div class="flex items-center justify-between px-1 mb-2">
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-[#002f5e]">Jalan Pintas Aksi Operasional</span>
                <button type="button" onclick="aiToggleQuickMenu(false)" class="text-slate-400 hover:text-slate-600 text-xs cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="aiRunWatchdog()"
                    class="px-3 py-1.5 rounded-xl bg-gradient-to-r from-[#ea580c] to-amber-500 hover:opacity-95 text-white text-[11px] font-bold shadow-xs cursor-pointer">
                    <i class="fa-solid fa-satellite-dish mr-1"></i>Watchdog Auto-Fix
                </button>
                <button type="button" onclick="aiSendText('Jalankan operasional SOP end-to-end 1 kontainer dari Pre-Advice Gate-In hingga selesai Gate-Out')"
                    class="px-3 py-1.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 text-emerald-800 text-[11px] font-bold cursor-pointer">
                    <i class="fa-solid fa-diagram-project mr-1"></i>SOP End-to-End
                </button>
                <button type="button" onclick="aiSendText('Jalankan operasional SOP paralel untuk 3 kontainer lintas Gate, Yard & Alat Berat sekaligus')"
                    class="px-3 py-1.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 border border-indigo-200 text-indigo-800 text-[11px] font-bold cursor-pointer">
                    <i class="fa-solid fa-layer-group mr-1"></i>SOP Paralel (3 Unit)
                </button>
                <button type="button" onclick="aiSendText('Selamatkan semua reefer alarm dan aktifkan backup genset ATS')"
                    class="px-3 py-1.5 rounded-xl bg-cyan-50 hover:bg-cyan-100 border border-cyan-200 text-cyan-800 text-[11px] font-semibold cursor-pointer">
                    Cold Chain Rescue
                </button>
                <button type="button" onclick="aiSendText('Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal')"
                    class="px-3 py-1.5 rounded-xl bg-sky-50 hover:bg-sky-100 border border-sky-200 text-sky-800 text-[11px] font-semibold cursor-pointer">
                    Auto-Slot Transit/Rail
                </button>
                <button type="button" onclick="aiSendText('Rebalance antrean gate 6-in agar jalur truk seimbang')"
                    class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-slate-800 text-[11px] font-semibold cursor-pointer">
                    Rebalance Gate
                </button>
                <button type="button" onclick="aiSendText('Muat kontainer ekspor SPPB_CLEARED ke kereta outbound KA 2519')"
                    class="px-3 py-1.5 rounded-xl bg-purple-50 hover:bg-purple-100 border border-purple-200 text-purple-800 text-[11px] font-semibold cursor-pointer">
                    Muat KA 2519
                </button>
            </div>
        </div>

        <div class="max-w-3xl mx-auto">
            <div class="rounded-2xl border border-slate-200/90 bg-white shadow-[0_10px_28px_-10px_rgba(0,47,94,0.16)] focus-within:border-[#0170b9] focus-within:ring-4 focus-within:ring-[#0170b9]/10 p-2 flex items-end gap-2 transition-all">
                <button type="button" onclick="aiToggleQuickMenu()" title="Jalan Pintas Aksi"
                    class="w-9 h-9 rounded-xl border border-slate-200 bg-slate-50 hover:bg-[#002f5e] hover:text-white hover:border-[#002f5e] text-slate-600 flex items-center justify-center shrink-0 transition-all cursor-pointer">
                    <i class="fa-solid fa-bolt text-xs"></i>
                </button>
                <textarea id="aiPromptInput" rows="1"
                    placeholder="Tanya bebas, cek kurs/web, grafik, atau perintah terminal..."
                    class="flex-1 bg-transparent py-2 px-1 text-sm text-slate-900 placeholder-slate-400 focus:outline-none resize-none max-h-32 overflow-y-auto"></textarea>
                <button type="button" id="aiVoiceBtn" onclick="aiToggleVoiceInput()" title="Input Suara (Indonesia)"
                    class="hidden w-9 h-9 rounded-xl border border-slate-200 bg-slate-50 hover:bg-rose-50 hover:text-rose-600 text-slate-500 flex items-center justify-center shrink-0 transition-all cursor-pointer">
                    <i class="fa-solid fa-microphone text-xs"></i>
                </button>
                <button type="button" id="aiSubmitPromptBtn" onclick="aiSubmitPrompt()"
                    class="h-9 px-4 rounded-xl bg-gradient-to-r from-[#ea580c] to-orange-500 hover:from-[#002f5e] hover:to-[#0170b9] text-white text-xs font-extrabold inline-flex items-center gap-1.5 shrink-0 shadow-md shadow-orange-500/25 transition-all cursor-pointer">
                    <i class="fa-solid fa-paper-plane text-[11px]"></i>
                    <span class="hidden sm:inline">Kirim</span>
                </button>
            </div>
            <div class="flex items-center justify-between text-[10px] text-slate-400 px-1.5 mt-1.5">
                <span>Enter untuk kirim &bull; Shift+Enter baris baru</span>
                <span class="font-medium text-slate-500">15 Tools Resmi &bull; Chart.js &bull; Guardrail HITL</span>
            </div>
        </div>
    </div>
        </div> <!-- end Kolom Chat Utama -->

        <!-- PANEL DEDIKASI: RADAR RISIKO & LIVE 3D DIGITAL TWIN -->
        <aside id="aiRiskPanel"
            class="hidden lg:flex absolute lg:static inset-y-0 right-0 z-20 w-full sm:w-[380px] lg:w-[375px] xl:w-[420px] border-l border-slate-200/80 bg-slate-50/95 lg:bg-slate-50/75 backdrop-blur-md flex-col shrink-0 shadow-2xl lg:shadow-none transition-[width] duration-200">
            <div class="px-3 py-2.5 border-b border-slate-200/80 flex items-center justify-between gap-2 bg-white/90 shrink-0">
                <div class="inline-flex items-center p-0.5 rounded-xl bg-slate-100 border border-slate-200/80 gap-0.5">
                    <button type="button" id="aiRightTabRisk" onclick="aiSwitchRightTab('risk')"
                        class="px-2 py-1 rounded-lg text-[10.5px] font-extrabold bg-white text-[#002f5e] shadow-2xs flex items-center gap-1 cursor-pointer">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#ea580c] animate-pulse"></span>
                        <span>Radar</span>
                    </button>
                    <button type="button" id="aiRightTabTwin" onclick="aiSwitchRightTab('twin3d')"
                        class="px-2 py-1 rounded-lg text-[10.5px] font-bold bg-transparent text-slate-600 hover:text-[#0170b9] flex items-center gap-1 cursor-pointer">
                        <i class="fa-solid fa-cube text-[10px] text-[#0170b9]"></i>
                        <span>Live 3D</span>
                        <span id="aiTwinActiveDot" class="hidden w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>
                    </button>
                    <button type="button" id="aiRightTabOps" onclick="aiSwitchRightTab('ops')"
                        class="px-2 py-1 rounded-lg text-[10.5px] font-bold bg-transparent text-slate-600 hover:text-[#002f5e] flex items-center gap-1 cursor-pointer" title="Log Kerja &amp; Kejadian Operasional Live">
                        <i class="fa-solid fa-clock-rotate-left text-[10px] text-amber-600"></i>
                        <span>Riwayat Ops</span>
                        <span id="aiOpsCountBadge" class="px-1 rounded bg-slate-200 text-slate-700 text-[9px] font-mono">0</span>
                    </button>
                </div>
                <div class="flex items-center gap-1">
                    <button type="button" id="aiWatchdogSideBtn" onclick="aiRunWatchdog()" title="Pindai &amp; Perbaiki Anomali Terminal"
                        class="px-2 py-1 rounded-lg bg-gradient-to-r from-[#ea580c] to-amber-500 hover:opacity-95 text-white text-[10px] font-extrabold shadow-xs cursor-pointer">
                        <i class="fa-solid fa-satellite-dish mr-1"></i>Watchdog
                    </button>
                    <a id="aiOpenFullTwinLink" href="dashboard.php?page=twin" title="Buka Halaman Peta 3D Penuh"
                        class="hidden px-2 py-1 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 text-[10px] font-bold items-center gap-1">
                        <i class="fa-solid fa-up-right-from-square text-[9px]"></i>
                        <span class="hidden sm:inline">Penuh</span>
                    </a>
                    <button type="button" onclick="aiToggleRiskPanel(false)" class="lg:hidden w-6 h-6 rounded-lg hover:bg-slate-200 text-slate-400 hover:text-slate-700 text-xs flex items-center justify-center cursor-pointer" title="Tutup panel">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </div>

            <!-- PANE 1: RADAR RISIKO -->
            <div id="aiRightPaneRisk" class="flex-1 overflow-y-auto p-3.5 space-y-3.5">
                <!-- Health Score & Live Telemetry Hero -->
                <div id="aiHealthScoreCard"></div>

                <!-- Rekomendasi Mitigasi Risiko Prioritas -->
                <div class="space-y-2">
                    <div class="flex items-center justify-between px-0.5">
                        <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">Mitigasi &amp; Rekomendasi AI</span>
                        <span id="aiRiskCountBadge" class="text-[10px] font-bold text-slate-500">Live</span>
                    </div>
                    <div id="aiRiskCardsList" class="space-y-2.5"></div>
                </div>
            </div>

            <!-- PANE 2: LIVE 3D DIGITAL TWIN (SYNCED REAL-TIME DENGAN AKSI AI) -->
            <div id="aiRightPaneTwin" class="hidden flex-1 flex-col bg-slate-950 relative overflow-hidden min-h-0">
                <div id="aiTwinLoadingBadge" class="absolute inset-0 z-10 flex flex-col items-center justify-center bg-slate-950/90 text-white gap-2 pointer-events-none">
                    <div class="w-8 h-8 rounded-xl bg-[#0170b9]/30 border border-cyan-400/50 flex items-center justify-center">
                        <i class="fa-solid fa-cube text-cyan-300 animate-spin text-sm"></i>
                    </div>
                    <span class="text-[11px] font-bold tracking-wide text-cyan-100">Memuat Peta 3D WebGL Real-Time...</span>
                </div>
                <iframe id="aiTwinIframe" data-src="dashboard.php?page=twin&amp;embed=1" title="CIDP Live 3D Digital Twin" class="w-full flex-1 border-0 bg-slate-950 min-h-[340px]"></iframe>
                <div id="aiTwinPaneFooter" class="px-3 py-1.5 bg-slate-900 border-t border-slate-800 text-[10px] text-slate-300 flex items-center justify-between gap-2 shrink-0">
                    <span id="aiTwinLastActionText" class="truncate font-mono text-cyan-300">Siap bergerak otomatis saat AI menjalankan operasi.</span>
                    <div class="flex items-center gap-1 shrink-0">
                        <button type="button" onclick="aiCameraPreset('overview')" class="px-1.5 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-white/90 font-semibold cursor-pointer">All</button>
                        <button type="button" onclick="aiCameraPreset('gate')" class="px-1.5 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-white/90 font-semibold cursor-pointer">Gate</button>
                        <button type="button" onclick="aiCameraPreset('yard')" class="px-1.5 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-white/90 font-semibold cursor-pointer">Yard</button>
                        <button type="button" onclick="aiCameraPreset('rail')" class="px-1.5 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-white/90 font-semibold cursor-pointer">KA</button>
                        <button type="button" onclick="aiCameraPreset('reefer')" class="px-1.5 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-white/90 font-semibold cursor-pointer">Reefer</button>
                    </div>
                </div>
            </div>

            <!-- PANE 3: RIWAYAT OPERASIONAL LIVE (WORK ORDERS & HARDWARE/YARD EVENTS) -->
            <div id="aiRightPaneOps" class="hidden flex-1 overflow-y-auto p-3.5 space-y-3">
                <div class="flex items-center justify-between px-0.5">
                    <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">Work Orders Aktif &amp; Selesai</span>
                    <a href="dashboard.php?page=alat" class="text-[10px] font-bold text-[#0170b9] hover:underline">Buka Alat &amp; WO &rarr;</a>
                </div>
                <div id="aiOpsWorkOrdersList" class="space-y-1.5"></div>
                <div class="flex items-center justify-between px-0.5 pt-2 border-t border-slate-200/80">
                    <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">Log Kejadian Operasional (Live)</span>
                    <a href="dashboard.php?page=gate" class="text-[10px] font-bold text-[#0170b9] hover:underline">Log Gate &rarr;</a>
                </div>
                <div id="aiOpsEventsList" class="space-y-1.5"></div>
            </div>

            <div id="aiRiskGuardrailFooter" class="px-4 py-2.5 border-t border-slate-200/80 bg-white/90 text-[11px] text-slate-600 flex items-center justify-between gap-2 shrink-0"></div>
        </aside>
    </div> <!-- end flex-1 body -->
</div>

<!-- DRAWER / MODAL AUDIT TRAIL, HITL QUEUE & 14 TOOLS (TERSEMBUNYI SAMPAI DIKLIK) -->
<div id="aiGovernanceDrawer" class="fixed inset-0 z-50 hidden justify-end bg-slate-900/50 backdrop-blur-xs">
    <div class="bg-white w-full max-w-2xl h-full shadow-2xl flex flex-col border-l border-slate-200">
        <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between bg-slate-50">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-shield-halved text-orange-600"></i>
                <h3 class="text-sm font-extrabold text-slate-900">Tata Kelola AI Agent (Audit, HITL &amp; Tools)</h3>
            </div>
            <button type="button" onclick="aiCloseDrawer()" class="text-slate-400 hover:text-slate-700 cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <div class="px-5 pt-3 border-b border-slate-200 flex items-center gap-2 bg-white">
            <button type="button" id="tabBtnAudit" onclick="aiSwitchDrawerTab('audit')"
                class="px-3 py-2 text-xs font-bold border-b-2 border-orange-600 text-orange-700 cursor-pointer">Audit Trail</button>
            <button type="button" id="tabBtnHitl" onclick="aiSwitchDrawerTab('hitl')"
                class="px-3 py-2 text-xs font-bold border-b-2 border-transparent text-slate-500 hover:text-slate-800 cursor-pointer">Antrean HITL (<span id="drawerHitlCount">0</span>)</button>
            <button type="button" id="tabBtnTools" onclick="aiSwitchDrawerTab('tools')"
                class="px-3 py-2 text-xs font-bold border-b-2 border-transparent text-slate-500 hover:text-slate-800 cursor-pointer">Katalog Tool (<?= count($initTools) ?>)</button>
        </div>

        <div class="flex-1 overflow-y-auto p-5">
            <!-- Tab Audit -->
            <div id="drawerTabAudit" class="space-y-3">
                <div class="flex items-center gap-2">
                    <select id="aiLogFilterStatus" onchange="aiRenderDrawerLogs()"
                        class="px-2.5 py-1.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 bg-white">
                        <option value="ALL">Semua Status</option>
                        <option value="INFO_ONLY">INFO_ONLY</option>
                        <option value="AUTO_EXECUTED">AUTO_EXECUTED</option>
                        <option value="HITL_PENDING">HITL_PENDING</option>
                        <option value="HITL_APPROVED">HITL_APPROVED</option>
                        <option value="HITL_REJECTED">HITL_REJECTED</option>
                        <option value="GUARDRAIL_BLOCKED">GUARDRAIL_BLOCKED</option>
                    </select>
                    <input id="aiLogSearch" type="text" oninput="aiRenderDrawerLogs()" placeholder="Cari prompt / run_id..."
                        class="flex-1 px-3 py-1.5 rounded-xl border border-slate-200 text-xs text-slate-800 bg-slate-50 focus:bg-white focus:outline-none">
                </div>
                <div id="aiDrawerAuditList" class="space-y-2.5"></div>
            </div>

            <!-- Tab HITL -->
            <div id="drawerTabHitl" class="hidden space-y-3"></div>

            <!-- Tab Tools -->
            <div id="drawerTabTools" class="hidden space-y-2">
                <?php foreach ($initTools as $tool): ?>
                    <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70">
                        <div class="font-mono text-xs font-bold text-indigo-700"><?= htmlspecialchars($tool['name']) ?></div>
                        <div class="text-xs text-slate-600 mt-0.5 leading-snug"><?= htmlspecialchars($tool['description']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- MODAL KONFIGURASI HYBRID BRAIN & GUARDRAIL -->
<div id="aiConfigModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl max-w-lg w-full overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between bg-slate-50">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-brain text-indigo-600"></i>
                <h3 class="text-sm font-extrabold text-slate-900">Konfigurasi Hybrid Brain &amp; Guardrail</h3>
            </div>
            <button type="button" onclick="aiCloseConfigModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer">
                <i class="fa-solid fa-xmark text-base"></i>
            </button>
        </div>

        <div class="p-5 space-y-4 text-xs">
            <div class="p-3 rounded-xl bg-indigo-50 border border-indigo-200 text-indigo-900 leading-relaxed">
                <strong>Hybrid Architecture:</strong> Hubungkan <strong>Gemini / OpenAI / Groq / Ollama</strong> untuk penalaran dinamis penuh, dengan <strong>Offline Local Brain</strong> otomatis aktif sebagai cadangan bila koneksi putus.
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Brain Provider</label>
                    <select id="cfgProvider" onchange="aiOnProviderChange(this.value)"
                        class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white text-slate-800 font-semibold">
                        <option value="offline_local">Offline Local Brain (Cadangan Offline)</option>
                        <option value="gemini">Google Gemini API (Function Calling)</option>
                        <option value="openai">OpenAI / Groq / OpenRouter</option>
                        <option value="ollama">Ollama Local LLM</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Model Name</label>
                    <input id="cfgModel" type="text" list="cfgModelOptions" placeholder="gemini-3.5-flash-lite"
                        class="w-full px-3 py-2 rounded-xl border border-slate-300 text-slate-800">
                    <datalist id="cfgModelOptions">
                        <option value="gemini-3.5-flash-lite">Gemini 3.5 Flash-Lite (Cepat &amp; Stabil)</option>
                        <option value="gemini-flash-lite-latest">Gemini Flash-Lite Latest</option>
                        <option value="gemini-3.1-flash-lite">Gemini 3.1 Flash-Lite</option>
                        <option value="gemini-3.6-flash">Gemini 3.6 Flash (High Reasoning)</option>
                        <option value="gemini-3.5-flash">Gemini 3.5 Flash</option>
                        <option value="gemini-3-flash-preview">Gemini 3 Flash Preview (Kuota 20/hr)</option>
                        <option value="gpt-4o-mini">OpenAI GPT-4o Mini</option>
                        <option value="llama-3.3-70b-versatile">Groq Llama 3.3 70B</option>
                    </datalist>
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Custom Endpoint URL (opsional untuk Groq / Ollama)</label>
                <input id="cfgEndpoint" type="text" placeholder="Kosongkan untuk URL default Gemini / OpenAI"
                    class="w-full px-3 py-2 rounded-xl border border-slate-300 text-slate-800 font-mono text-[11px]">
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">API Key (tersimpan aman di DB lokal)</label>
                <input id="cfgApiKey" type="password" placeholder="Masukkan API Key (atau biarkan bertanda ****)"
                    class="w-full px-3 py-2 rounded-xl border border-slate-300 text-slate-800 font-mono text-[11px]">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Kebijakan Guardrail</label>
                    <select id="cfgGuardrail"
                        class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white text-slate-800 font-semibold">
                        <option value="balanced">Seimbang (Auto + HITL Kritikal)</option>
                        <option value="autonomous">Otonom Penuh (Semua Tool Auto)</option>
                        <option value="strict_hitl">Strict HITL (Semua Mutasi Minta Izin)</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Batas Billing Auto (Rp)</label>
                    <input id="cfgBillingLimit" type="number" step="100000" min="0"
                        class="w-full px-3 py-2 rounded-xl border border-slate-300 text-slate-800 font-semibold">
                </div>
            </div>
        </div>

        <div class="px-5 py-3.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2">
            <button type="button" id="aiTestLlmBtn" onclick="aiTestLlmConnection()"
                class="px-3.5 py-2 rounded-xl border border-indigo-300 bg-white hover:bg-indigo-50 text-indigo-700 text-xs font-bold cursor-pointer">
                <i class="fa-solid fa-plug-circle-check mr-1"></i>Uji Koneksi
            </button>
            <div class="flex items-center gap-2">
                <button type="button" onclick="aiCloseConfigModal()"
                    class="px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600 hover:bg-slate-100 cursor-pointer">Batal</button>
                <button type="button" onclick="aiSaveConfig()"
                    class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-orange-600 text-white text-xs font-bold cursor-pointer">Simpan Konfigurasi</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL DETAIL AUDIT JSON -->
<div id="aiDetailModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl max-w-2xl w-full overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between bg-slate-50">
            <h3 id="aiDetailTitle" class="text-sm font-extrabold text-slate-900">Detail Run AI Agent</h3>
            <button type="button" onclick="aiCloseDetailModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer">
                <i class="fa-solid fa-xmark text-base"></i>
            </button>
        </div>
        <div class="p-5 max-h-[70vh] overflow-y-auto">
            <pre id="aiDetailPre" class="text-[11px] font-mono bg-slate-900 text-emerald-300 rounded-xl p-4 overflow-x-auto leading-relaxed"></pre>
        </div>
    </div>
</div>

<script>
(function () {
    function getOrCreateSessionKey() {
        try {
            let k = localStorage.getItem('cidp_ai_session_key');
            if (!k) {
                k = 'sess_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 7);
                localStorage.setItem('cidp_ai_session_key', k);
            }
            return k;
        } catch (e) {
            return 'default';
        }
    }

    const state = {
        config: <?= json_encode($initConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        sense: <?= json_encode($initSense, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        logs: <?= json_encode($initLogs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        sessions: <?= json_encode($initSessions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        sessionKey: getOrCreateSessionKey(),
        messages: [],
        charts: {},
        chartQueue: [],
        busy: false,
    };

    function escHtml(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatSafeMarkdown(raw) {
        const blocks = [];
        let clean = escHtml(raw).replace(/```[a-zA-Z0-9_-]*\r?\n([\s\S]*?)```/g, (_, code) => {
            const idx = blocks.length;
            blocks.push(`<pre class="my-2 p-3 rounded-xl bg-slate-900 text-slate-100 text-[11px] font-mono overflow-x-auto leading-relaxed"><code>${code.trimEnd()}</code></pre>`);
            return `@@CODEBLOCK_${idx}@@`;
        });
        clean = clean.replace(/(^\|.+\|\r?\n\|[\s:|-]+\|(?:\r?\n\|.+\|)*)/gm, (tbl) => {
            const lines = tbl.trim().split(/\r?\n/).filter(Boolean);
            if (lines.length < 2) return tbl;
            const splitRow = (ln) => ln.replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
            const headers = splitRow(lines[0]);
            const rows = lines.slice(2).map(splitRow);
            return `<div class="my-2 overflow-x-auto rounded-xl border border-slate-200"><table class="w-full text-[11px] divide-y divide-slate-200 bg-white"><thead class="bg-slate-50 text-slate-600 font-bold"><tr>${headers.map((h) => `<th class="px-2.5 py-1.5 text-left whitespace-nowrap">${h}</th>`).join('')}</tr></thead><tbody class="divide-y divide-slate-100">${rows.map((r) => `<tr>${r.map((c) => `<td class="px-2.5 py-1.5">${c}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
        });
        clean = clean
            .replace(/^###\s+(.+)$/gm, '<div class="text-xs sm:text-sm font-extrabold text-slate-900 mt-2.5 mb-1">$1</div>')
            .replace(/^##\s+(.+)$/gm, '<div class="text-sm font-extrabold text-slate-900 mt-3 mb-1">$1</div>')
            .replace(/^#\s+(.+)$/gm, '<div class="text-sm sm:text-base font-extrabold text-slate-900 mt-3 mb-1.5">$1</div>')
            .replace(/^---+$/gm, '<hr class="my-2 border-slate-200">')
            .replace(/^(\s*)(?:\*|\u2022|-)\s+/gm, '$1<span class="text-orange-600 font-bold">&bull;</span> ')
            .replace(/\*\*([^\n]+?)\*\*/g, '<strong class="font-bold text-slate-900">$1</strong>')
            .replace(/(^|[^*<])\*([^*\n<>]+)\*(?!\*)/g, '$1<em class="italic text-slate-800">$2</em>')
            .replace(/`([^`\n]+)`/g, '<code class="px-1.5 py-0.5 rounded bg-slate-100 text-indigo-700 font-mono text-[11px]">$1</code>')
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" class="text-[#0170b9] hover:underline font-semibold inline-flex items-center gap-0.5">$1 <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i></a>');
        return clean.replace(/@@CODEBLOCK_(\d+)@@/g, (_, idx) => blocks[Number(idx)] || '');
    }

    function notify(type, msg) {
        if (typeof window.cidpToast === 'function') {
            window.cidpToast(type, msg);
        }
    }

    async function askConfirm(title, body, btnLabel) {
        if (typeof window.cidpConfirm === 'function') {
            return await window.cidpConfirm({
                title: title,
                message: body,
                confirmText: btnLabel || 'Ya, Lanjutkan',
                cancelText: 'Batal',
            });
        }
        return true;
    }

    function statusBadgeHtml(st) {
        const map = {
            AUTO_EXECUTED: 'bg-emerald-100 text-emerald-800 border-emerald-200',
            HITL_APPROVED: 'bg-blue-100 text-blue-800 border-blue-200',
            HITL_PENDING: 'bg-amber-100 text-amber-800 border-amber-300',
            HITL_REJECTED: 'bg-rose-100 text-rose-800 border-rose-200',
            GUARDRAIL_BLOCKED: 'bg-red-100 text-red-800 border-red-300',
            INFO_ONLY: 'bg-slate-100 text-slate-700 border-slate-200',
            FAILED: 'bg-red-100 text-red-800 border-red-200',
        };
        const cls = map[st] || map.INFO_ONLY;
        return `<span class="inline-flex items-center px-2 py-0.5 rounded-md border text-[10px] font-extrabold ${cls}">${escHtml(st)}</span>`;
    }

    function renderRiskDashboard() {
        const scoreEl = document.getElementById('aiHealthScoreCard');
        const listEl = document.getElementById('aiRiskCardsList');
        const badgeEl = document.getElementById('aiRiskCountBadge');
        const footEl = document.getElementById('aiRiskGuardrailFooter');
        if (!scoreEl || !listEl) return;

        const sense = state.sense || {};
        const s = sense.summary || {};
        const an = sense.analytics || {};
        const bns = Array.isArray(an.bottlenecks) ? an.bottlenecks : [];
        const decs = Array.isArray(sense.decisions) ? sense.decisions : [];
        const score = Number.isFinite(Number(an.health_score)) ? Number(an.health_score) : (bns.length === 0 ? 100 : Math.max(25, 100 - bns.length * 18));
        const level = an.health_level || (score >= 85 ? 'OPTIMAL' : (score >= 60 ? 'WASPADA' : 'KRITIS'));

        const ringColor = score >= 85 ? '#34d399' : (score >= 60 ? '#fbbf24' : '#fb7185');
        const lvlCls = score >= 85
            ? 'bg-emerald-400/20 text-emerald-200 border-emerald-400/30'
            : (score >= 60 ? 'bg-amber-400/20 text-amber-200 border-amber-400/30' : 'bg-rose-400/20 text-rose-200 border-rose-400/30');
        const circ = 138.23;
        const dashOffset = circ - (circ * Math.max(0, Math.min(100, score)) / 100);

        scoreEl.innerHTML = `
            <div class="rounded-2xl bg-gradient-to-br from-[#002244] via-[#003a70] to-[#01579b] text-white p-4 shadow-lg shadow-[#002244]/15 space-y-3 relative overflow-hidden">
                <div class="pointer-events-none absolute -right-8 -top-8 w-28 h-28 rounded-full bg-orange-500/20 blur-xl"></div>
                <div class="relative flex items-center justify-between gap-3">
                    <div>
                        <div class="text-[10px] font-bold uppercase tracking-wider text-sky-200">Skor Kesiapan Terminal</div>
                        <div class="flex items-center gap-2 mt-1">
                            <span class="text-2xl font-extrabold tabular-nums">${escHtml(score)}</span>
                            <span class="text-xs text-sky-200 font-semibold">/ 100</span>
                            <span class="px-2 py-0.5 rounded-full border text-[10px] font-extrabold ${lvlCls}">${escHtml(level)}</span>
                        </div>
                        <div class="text-[11px] text-sky-100/80 mt-1">
                            ${bns.length === 0 ? 'Bebas bottleneck • Siap kedatangan' : `${bns.length} titik risiko aktif terdeteksi`}
                        </div>
                    </div>
                    <svg class="w-14 h-14 -rotate-90 shrink-0" viewBox="0 0 52 52">
                        <circle cx="26" cy="26" r="22" fill="none" stroke="rgba(255,255,255,0.16)" stroke-width="5" />
                        <circle cx="26" cy="26" r="22" fill="none" stroke="${ringColor}" stroke-width="5" stroke-linecap="round"
                            stroke-dasharray="${circ}" stroke-dashoffset="${dashOffset.toFixed(1)}" />
                    </svg>
                </div>
                <div class="relative grid grid-cols-2 gap-2 pt-1">
                    <div class="rounded-xl bg-white/10 border border-white/10 px-2.5 py-2">
                        <div class="text-[9px] uppercase font-bold text-sky-200">Yard CY / Dwell</div>
                        <div class="text-xs font-extrabold tabular-nums mt-0.5">${escHtml(s.containers_in_yard || 0)} Box <span class="font-normal text-sky-200">(${escHtml(s.avg_dwell_days || 0)} hr)</span></div>
                    </div>
                    <div class="rounded-xl bg-white/10 border border-white/10 px-2.5 py-2">
                        <div class="text-[9px] uppercase font-bold text-sky-200">Reefer Cold-Chain</div>
                        <div class="text-xs font-extrabold tabular-nums mt-0.5">${escHtml(s.reefer_alarm_count || 0)} Alarm <span class="font-normal text-sky-200">/ ${escHtml(s.reefer_total || 0)}</span></div>
                    </div>
                    <div class="rounded-xl bg-white/10 border border-white/10 px-2.5 py-2">
                        <div class="text-[9px] uppercase font-bold text-sky-200">Pabean / DLQ</div>
                        <div class="text-xs font-extrabold tabular-nums mt-0.5">${escHtml(s.customs_hold_count || 0)} Hold <span class="font-normal text-sky-200">• ${escHtml(s.dlq_open_count || 0)} DLQ</span></div>
                    </div>
                    <div class="rounded-xl bg-white/10 border border-white/10 px-2.5 py-2">
                        <div class="text-[9px] uppercase font-bold text-sky-200">Gate / Pre-Advice</div>
                        <div class="text-xs font-extrabold tabular-nums mt-0.5">${escHtml(s.trucks_at_gate || 0)} Aktif <span class="font-normal text-sky-200">• ${escHtml(s.trucks_scheduled || 0)} PA</span></div>
                    </div>
                </div>
            </div>
        `;

        if (badgeEl) {
            badgeEl.textContent = bns.length > 0 ? `${bns.length} Prioritas` : 'Siaga Hijau';
            badgeEl.className = bns.length > 0
                ? 'px-2 py-0.5 rounded-full bg-orange-100 text-orange-700 text-[10px] font-extrabold'
                : 'px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 text-[10px] font-extrabold';
        }

        const cardsHtml = [];
        if (bns.length > 0) {
            bns.forEach((bn) => {
                const isCrit = String(bn.severity).toUpperCase() === 'KRITIS';
                const sevCls = isCrit ? 'bg-rose-100 text-rose-800 border-rose-200' : 'bg-amber-100 text-amber-800 border-amber-200';
                const borderCls = isCrit ? 'border-l-4 border-l-rose-500' : 'border-l-4 border-l-orange-500';
                cardsHtml.push(`
                    <div class="rounded-2xl border border-slate-200 ${borderCls} bg-white p-3.5 shadow-xs space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="px-2 py-0.5 rounded-md border text-[10px] font-extrabold ${sevCls}">${escHtml(bn.severity)}</span>
                            <span class="text-[10px] font-mono font-bold text-slate-400">Skor ${escHtml(bn.score)}</span>
                        </div>
                        <div class="text-xs font-extrabold text-slate-900 leading-snug">${escHtml(bn.area)}</div>
                        <div class="text-[11px] font-semibold text-slate-700 bg-slate-50 rounded-lg px-2.5 py-1.5 border border-slate-100">${escHtml(bn.metric)}</div>
                        <p class="text-[11px] text-slate-600 leading-relaxed"><strong class="text-slate-800">Mitigasi:</strong> ${escHtml(bn.recommendation)}</p>
                        <div class="flex items-center justify-end gap-1.5 pt-1">
                            <button type="button" data-risk-prompt="${escHtml(bn.suggested_prompt || '')}"
                                class="ai-risk-mitigate px-3 py-1.5 rounded-xl bg-gradient-to-r from-[#ea580c] to-amber-500 hover:opacity-95 text-white text-[11px] font-bold shadow-xs cursor-pointer">
                                <i class="fa-solid fa-bolt mr-1"></i>${escHtml(bn.action_label || 'Mitigasi AI')}
                            </button>
                        </div>
                    </div>
                `);
            });
        } else {
            const schedCount = Number(s.trucks_scheduled || 0);
            const proactive = [
                {
                    badge: 'PENCEGAHAN',
                    badgeCls: 'bg-emerald-100 text-emerald-800 border-emerald-200',
                    title: 'Antisipasi Gelombang Pre-Advice',
                    desc: `${schedCount} jadwal kedatangan aktif. Siapkan keseimbangan 6 jalur Gate-In & slot Blok A–REEFER.`,
                    btn: 'Simulasi Kapasitas Yard',
                    prompt: 'Simulasikan kesiapan kapasitas blok Yard, Gate 6-In, dan soket Reefer menghadapi kedatangan Pre-Advice saat ini',
                },
                {
                    badge: 'INTERMODAL',
                    badgeCls: 'bg-sky-100 text-sky-800 border-sky-200',
                    title: 'Kesiapan Blok D Buffer & KA 2519',
                    desc: 'Pastikan kontainer ekspor & empty SPPB_CLEARED siap rel dan unit Reefer bebas interlock Plug-In.',
                    btn: 'Audit Blok D & Rel KA',
                    prompt: 'Cek kesiapan Blok D buffer kereta dan interlock reefer sebelum muat KA 2519',
                },
                {
                    badge: 'COLD CHAIN',
                    badgeCls: 'bg-indigo-100 text-indigo-800 border-indigo-200',
                    title: 'Patroli Watchdog & Sensor 24/7',
                    desc: 'Jalankan audit otomatis Reefer, CEISA Hold, DLQ Integrasi, dan tagihan overstay dalam 1 klik.',
                    btn: 'Jalankan Audit Menyeluruh',
                    prompt: 'Audit status seluruh modul terminal CIDP beserta rekomendasi mitigasi risiko',
                },
            ];
            proactive.forEach((p) => {
                cardsHtml.push(`
                    <div class="rounded-2xl border border-slate-200/90 bg-white p-3.5 shadow-xs space-y-2 hover:border-sky-300 transition-colors">
                        <div class="flex items-center justify-between gap-2">
                            <span class="px-2 py-0.5 rounded-md border text-[10px] font-extrabold ${p.badgeCls}">${escHtml(p.badge)}</span>
                            <i class="fa-solid fa-circle-check text-emerald-500 text-xs"></i>
                        </div>
                        <div class="text-xs font-extrabold text-slate-900">${escHtml(p.title)}</div>
                        <p class="text-[11px] text-slate-600 leading-relaxed">${escHtml(p.desc)}</p>
                        <div class="pt-0.5">
                            <button type="button" data-risk-prompt="${escHtml(p.prompt)}"
                                class="ai-risk-mitigate w-full px-3 py-1.5 rounded-xl border border-slate-200 bg-slate-50 hover:bg-[#002f5e] hover:text-white hover:border-[#002f5e] text-slate-800 text-[11px] font-bold transition-colors cursor-pointer flex items-center justify-center gap-1.5">
                                <i class="fa-solid fa-wand-magic-sparkles text-[#ea580c] text-[10px]"></i>
                                <span>${escHtml(p.btn)}</span>
                            </button>
                        </div>
                    </div>
                `);
            });
        }

        if (decs.length > 0 && bns.length > 0) {
            decs.slice(0, 2).forEach((d) => {
                if (d.href) {
                    cardsHtml.push(`
                        <a href="${escHtml(d.href)}"
                            class="block rounded-xl border border-slate-200 bg-white/80 hover:bg-white px-3 py-2.5 text-[11px] flex items-center justify-between gap-2 transition-colors">
                            <div class="min-w-0">
                                <div class="font-bold text-slate-800 truncate">${escHtml(d.title || '')}</div>
                                <div class="text-[10px] text-slate-500 truncate">${escHtml(d.source || '')}</div>
                            </div>
                            <span class="px-2 py-1 rounded-lg bg-sky-50 text-[#0170b9] font-bold shrink-0">${escHtml(d.cta || 'Buka')} &rarr;</span>
                        </a>
                    `);
                }
            });
        }

        listEl.innerHTML = cardsHtml.join('');
        listEl.querySelectorAll('.ai-risk-mitigate').forEach((btn) => {
            btn.addEventListener('click', () => {
                const p = btn.getAttribute('data-risk-prompt') || '';
                if (!p) return;
                if (window.innerWidth < 1024) window.aiToggleRiskPanel(false);
                window.aiSendText(p);
            });
        });

        if (footEl) {
            const pendHitl = Number(s.pending_hitl_count || 0);
            footEl.innerHTML = `
                <span class="inline-flex items-center gap-1.5 font-semibold text-slate-600">
                    <i class="fa-solid fa-lock text-emerald-600 text-[10px]"></i>
                    HITL Antrean: <strong>${pendHitl}</strong>
                </span>
                <button type="button" onclick="aiOpenDrawer('hitl')" class="text-[#0170b9] hover:underline font-bold cursor-pointer">
                    Tinjau Approval &rarr;
                </button>
            `;
        }
    }

    window.aiToggleRiskPanel = function (forceVal) {
        const panel = document.getElementById('aiRiskPanel');
        const btn = document.getElementById('aiToggleRiskBtn');
        if (!panel) return;
        const isMobile = window.innerWidth < 1024;
        if (isMobile) {
            const show = typeof forceVal === 'boolean' ? forceVal : panel.classList.contains('hidden');
            panel.classList.toggle('hidden', !show);
            panel.classList.toggle('flex', show);
            if (btn) btn.classList.toggle('bg-white/30', show);
            return;
        }
        const currentlyVisible = !panel.classList.contains('lg:hidden');
        const shouldShow = typeof forceVal === 'boolean' ? forceVal : !currentlyVisible;
        panel.classList.toggle('lg:hidden', !shouldShow);
        panel.classList.toggle('lg:flex', shouldShow);
        if (btn) {
            btn.classList.toggle('border-amber-300/60', shouldShow);
            btn.classList.toggle('bg-white/20', shouldShow);
        }
    };

    function renderConfigUI() {
        const cfg = state.config || {};
        const lbl = document.getElementById('aiBrainLabel');
        const dot = document.getElementById('aiBrainDot');
        const gSel = document.getElementById('aiGuardrailSelect');
        if (lbl) {
            const p = String(cfg.provider || 'offline_local').toUpperCase();
            lbl.textContent = p === 'OFFLINE_LOCAL' ? 'LOCAL HYBRID' : (p + ' (' + (cfg.model_name || '') + ')');
        }
        if (dot) {
            dot.className = 'w-1.5 h-1.5 rounded-full ' + (cfg.provider === 'offline_local' ? 'bg-indigo-500' : 'bg-emerald-500 animate-pulse');
        }
        if (gSel && cfg.guardrail_policy) {
            gSel.value = cfg.guardrail_policy;
        }
    }

    function updateHitlIndicator() {
        const pending = (state.logs || []).filter((l) => l.status === 'HITL_PENDING');
        const topBadge = document.getElementById('aiHitlBadgeTop');
        const dCount = document.getElementById('drawerHitlCount');
        if (dCount) dCount.textContent = String(pending.length);
        if (topBadge) {
            if (pending.length > 0) {
                topBadge.textContent = pending.length + ' HITL';
                topBadge.classList.remove('hidden');
            } else {
                topBadge.classList.add('hidden');
            }
        }
    }

    function buildWidgetHtml(w, msgIdx, wIdx) {
        if (!w || !w.type) return '';
        if (w.type === 'kpi_strip' && Array.isArray(w.items)) {
            const toneCls = {
                rose: 'border-rose-200 bg-rose-50/70 text-rose-800',
                amber: 'border-amber-200 bg-amber-50/70 text-amber-900',
                orange: 'border-orange-200 bg-orange-50/70 text-orange-800',
                emerald: 'border-emerald-200 bg-emerald-50/70 text-emerald-800',
                blue: 'border-blue-200 bg-blue-50/70 text-blue-800',
                indigo: 'border-indigo-200 bg-indigo-50/70 text-indigo-800',
            };
            return `<div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1">${w.items.map((it) => `
                <div class="rounded-xl border p-2.5 ${toneCls[it.tone] || toneCls.blue}">
                    <div class="text-[10px] font-bold uppercase opacity-80 truncate">${escHtml(it.label)}</div>
                    <div class="text-xs sm:text-sm font-extrabold mt-0.5 truncate">${escHtml(it.value)}</div>
                </div>
            `).join('')}</div>`;
        }

        if (w.type === 'chart' && Array.isArray(w.labels) && w.labels.length > 0) {
            const canvasId = `aiChart_${msgIdx}_${wIdx}_${Math.random().toString(36).slice(2, 6)}`;
            state.chartQueue.push({ id: canvasId, spec: w });
            return `
                <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <div class="text-xs font-extrabold text-slate-800">${escHtml(w.title || 'Visualisasi Data')}</div>
                            ${w.subtitle ? `<div class="text-[10px] text-slate-500">${escHtml(w.subtitle)}</div>` : ''}
                        </div>
                        <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-[10px] font-bold text-slate-500 uppercase">${escHtml(w.chart_type || 'bar')}</span>
                    </div>
                    <div class="relative h-56 w-full bg-white rounded-lg border border-slate-100 p-2">
                        <canvas id="${escHtml(canvasId)}"></canvas>
                    </div>
                </div>
            `;
        }

        if (w.type === 'table' && Array.isArray(w.columns) && Array.isArray(w.rows)) {
            return `
                <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
                    ${w.title ? `<div class="px-3 py-2 bg-slate-50 border-b border-slate-200 text-[11px] font-extrabold text-slate-700">${escHtml(w.title)}</div>` : ''}
                    <div class="overflow-x-auto">
                        <table class="w-full text-[11px] divide-y divide-slate-100">
                            <thead class="bg-slate-50/70 text-slate-500 font-bold">
                                <tr>${w.columns.map((c) => `<th class="px-3 py-2 text-left whitespace-nowrap">${escHtml(c)}</th>`).join('')}</tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 text-slate-700">
                                ${w.rows.map((r) => `<tr class="hover:bg-slate-50">${r.map((cell) => `<td class="px-3 py-2">${escHtml(cell)}</td>`).join('')}</tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }
        return '';
    }

    function destroyAllCharts() {
        Object.keys(state.charts).forEach((cid) => {
            try { state.charts[cid].destroy(); } catch (e) {}
            delete state.charts[cid];
        });
    }

    function mountQueuedCharts() {
        if (typeof window.Chart !== 'function') {
            state.chartQueue = [];
            return;
        }
        while (state.chartQueue.length > 0) {
            const job = state.chartQueue.shift();
            const canvas = document.getElementById(job.id);
            if (!canvas) continue;
            const spec = job.spec;
            const rawType = String(spec.chart_type || 'bar');
            const isHoriz = rawType === 'horizontalBar';
            const chartType = isHoriz ? 'bar' : (rawType === 'doughnut' || rawType === 'line' ? rawType : 'bar');

            const datasets = (spec.datasets || []).map((ds, idx) => {
                const defaultColors = ['#ea580c', '#0170b9', '#10b981', '#6366f1', '#f59e0b', '#e11d48', '#06b6d4', '#8b5cf6'];
                const bg = Array.isArray(ds.colors) ? ds.colors : (ds.colors || defaultColors[idx % defaultColors.length]);
                return {
                    label: ds.label || 'Nilai',
                    data: Array.isArray(ds.data) ? ds.data : [],
                    backgroundColor: bg,
                    borderColor: chartType === 'line' ? (typeof bg === 'string' ? bg : '#ea580c') : '#ffffff',
                    borderWidth: chartType === 'doughnut' ? 2 : 1,
                    borderRadius: chartType === 'bar' ? 6 : 0,
                    tension: 0.3,
                };
            });

            state.charts[job.id] = new window.Chart(canvas.getContext('2d'), {
                type: chartType,
                data: { labels: spec.labels || [], datasets: datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    indexAxis: isHoriz ? 'y' : 'x',
                    plugins: {
                        legend: {
                            display: chartType === 'doughnut' || datasets.length > 1,
                            position: 'bottom',
                            labels: { boxWidth: 11, font: { size: 11 } },
                        },
                    },
                    scales: chartType === 'doughnut' ? {} : {
                        x: { grid: { display: false }, ticks: { font: { size: 10 } } },
                        y: { beginAtZero: true, ticks: { font: { size: 10 } } },
                    },
                },
            });
        }
    }

    function renderChatThread() {
        const welcomeEl = document.getElementById('aiWelcomeState');
        const msgsEl = document.getElementById('aiChatMessages');
        const scrollEl = document.getElementById('aiChatScroll');
        if (!msgsEl) return;

        destroyAllCharts();
        state.chartQueue = [];

        if (state.messages.length === 0) {
            if (welcomeEl) welcomeEl.classList.remove('hidden');
            msgsEl.innerHTML = '';
            return;
        }
        if (welcomeEl) welcomeEl.classList.add('hidden');

        msgsEl.innerHTML = state.messages.map((m, idx) => {
            const warnings = Array.isArray(m.warnings) ? m.warnings : [];
            const warnHtml = warnings.map((w) => {
                const isBlk = w.level === 'block' || m.status === 'GUARDRAIL_BLOCKED';
                const cls = isBlk ? 'border-red-300 bg-red-50 text-red-900' : 'border-amber-300 bg-amber-50 text-amber-950';
                const ic = isBlk ? 'fa-ban text-red-600' : 'fa-triangle-exclamation text-amber-600';
                return `
                    <div class="rounded-xl border p-3 text-xs space-y-1 ${cls}">
                        <div class="font-extrabold flex items-center gap-2"><i class="fa-solid ${ic}"></i><span>${escHtml(w.title || 'Peringatan Batasan')}</span></div>
                        <div>${escHtml(w.detail || '')}</div>
                        ${w.safe_alternative ? `<div class="text-[11px] font-semibold opacity-90">Alternatif Aman: ${escHtml(w.safe_alternative)}</div>` : ''}
                    </div>
                `;
            }).join('');

            const widgetsHtml = (Array.isArray(m.widgets) ? m.widgets : []).map((w, wIdx) => buildWidgetHtml(w, idx, wIdx)).join('');

            const diffs = Array.isArray(m.diff) ? m.diff : [];
            const diffHtml = diffs.length > 0
                ? `<div class="flex flex-wrap gap-1.5 pt-1">${diffs.map((d) => `<span class="px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-[11px] font-bold">${escHtml(d.metric)}: ${escHtml(d.before)} &rarr; ${escHtml(d.after)}</span>`).join('')}</div>`
                : '';

            const hitlBtns = m.status === 'HITL_PENDING'
                ? `<div class="flex flex-wrap items-center gap-2 pt-1">
                    <button type="button" onclick="aiApproveHitl('${escHtml(m.run_id)}')" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold cursor-pointer"><i class="fa-solid fa-check mr-1"></i>Setujui &amp; Eksekusi</button>
                    <button type="button" onclick="aiRejectHitl('${escHtml(m.run_id)}')" class="px-3.5 py-1.5 rounded-xl border border-rose-300 bg-white hover:bg-rose-50 text-rose-700 text-xs font-bold cursor-pointer">Tolak</button>
                   </div>`
                : '';

            const suggs = Array.isArray(m.suggested_actions) ? m.suggested_actions : [];
            const suggHtml = suggs.length > 0
                ? `<div class="flex flex-wrap gap-1.5 pt-1">${suggs.map((sa) => `<button type="button" data-prompt="${escHtml(sa.prompt || '')}" class="ai-inline-sugg px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:border-orange-400 hover:bg-orange-50 text-slate-700 hover:text-orange-800 text-[11px] font-semibold transition-colors cursor-pointer"><i class="fa-solid fa-bolt text-orange-500 mr-1"></i>${escHtml(sa.label)}</button>`).join('')}</div>`
                : '';

            const showStatusPill = m.status && m.status !== 'INFO_ONLY';
            const metaLine = `${escHtml(m.brain_mode || 'offline_local')} &bull; ${escHtml(m.latency_ms || 0)} ms`;
            const toolsUsed = Array.isArray(m.tool_calls) ? m.tool_calls : [];
            const toolTraceHtml = toolsUsed.length > 0
                ? `<div class="flex flex-wrap gap-1.5">${toolsUsed.slice(0, 4).map((tc) => {
                    const tn = String(tc.tool || '');
                    const labelMap = {
                        query_database_readonly: 'SQL Query',
                        query_terminal_snapshot: 'Live Snapshot',
                        render_visual_widget: 'Visual Chart',
                        search_google_web: 'Web Search',
                    };
                    const nice = labelMap[tn] || tn.replace(/_/g, ' ');
                    return `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-slate-100/90 border border-slate-200/80 text-[10px] font-semibold text-slate-600"><i class="fa-solid fa-check text-emerald-600 text-[9px]"></i>${escHtml(nice)}</span>`;
                }).join('')}</div>`
                : '';

            const accentBorder = m.status === 'GUARDRAIL_BLOCKED'
                ? 'border-l-4 border-l-rose-500 border-slate-200/90'
                : (m.status === 'HITL_PENDING'
                    ? 'border-l-4 border-l-amber-500 border-amber-200'
                    : (m.status === 'AUTO_EXECUTED' ? 'border-l-4 border-l-emerald-500 border-slate-200/90' : 'border-slate-200/90'));

            return `
                <div class="space-y-3 ai-msg-in">
                    <!-- User Bubble -->
                    <div class="flex justify-end">
                        <div class="rounded-2xl rounded-br-sm bg-gradient-to-br from-[#002f5e] to-[#004b87] text-white px-4 py-2.5 text-xs sm:text-sm max-w-[82%] shadow-md shadow-[#002f5e]/15 leading-relaxed font-medium">
                            ${escHtml(m.prompt_text)}
                        </div>
                    </div>

                    <!-- AI Co-Pilot Card -->
                    ${m._pending ? '' : `<div class="flex items-start gap-3">
                        <div class="w-8 h-8 rounded-xl bg-gradient-to-br from-[#ea580c] to-amber-500 text-white flex items-center justify-center shrink-0 mt-1 shadow-md shadow-orange-500/20">
                            <i class="fa-solid fa-robot text-xs"></i>
                        </div>
                        <div class="flex-1 min-w-0 rounded-2xl border ${accentBorder} bg-white/95 backdrop-blur-xs p-4 sm:p-5 shadow-[0_8px_26px_-14px_rgba(0,47,94,0.18)] space-y-3">
                            ${toolTraceHtml}
                            ${warnHtml}
                            <div class="text-xs sm:text-sm text-slate-700 leading-relaxed whitespace-pre-line">${formatSafeMarkdown(m.summary || m.summary_text || '')}</div>
                            ${widgetsHtml}
                            ${diffHtml}
                            ${hitlBtns}
                            ${suggHtml}
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100 text-[10px] text-slate-400">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    ${showStatusPill ? statusBadgeHtml(m.status) : ''}
                                    <span class="uppercase font-bold tracking-wide text-slate-500">${metaLine}</span>
                                </div>
                                <div class="flex items-center gap-3">
                                    ${(m.twin_sync && m.twin_sync.mutated) ? `<button type="button" onclick="aiReplayMessageIn3D(${idx})" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-cyan-50 hover:bg-cyan-100 text-[#0170b9] border border-cyan-200 font-bold cursor-pointer transition-colors" title="Fokus &amp; Putar Aksi Ini di Live 3D Twin"><i class="fa-solid fa-cube text-[9px]"></i> Lihat di 3D</button>` : ''}
                                    <button type="button" data-copy-idx="${idx}" class="ai-copy-btn font-semibold text-slate-400 hover:text-[#0170b9] cursor-pointer transition-colors" title="Salin Jawaban"><i class="fa-regular fa-copy mr-0.5"></i> Salin</button>
                                    ${m.run_id ? `<button type="button" onclick="aiInspectLog('${escHtml(m.run_id)}')" class="font-semibold text-slate-400 hover:text-[#ea580c] cursor-pointer transition-colors" title="Lihat Audit JSON"><i class="fa-solid fa-code mr-0.5"></i> Audit</button>` : ''}
                                </div>
                            </div>
                        </div>
                    </div>`}
                </div>
            `;
        }).join('');

        msgsEl.querySelectorAll('.ai-inline-sugg').forEach((btn) => {
            btn.addEventListener('click', () => aiSendText(btn.getAttribute('data-prompt') || ''));
        });
        msgsEl.querySelectorAll('.ai-copy-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const i = Number(btn.getAttribute('data-copy-idx'));
                const txt = (state.messages[i] && (state.messages[i].summary || state.messages[i].summary_text)) || '';
                if (!txt) return;
                try {
                    await navigator.clipboard.writeText(txt);
                    notify('success', 'Jawaban disalin ke clipboard.');
                } catch (e) {}
            });
        });

        mountQueuedCharts();
        if (scrollEl) {
            scrollEl.scrollTop = scrollEl.scrollHeight;
        }
    }

    async function callApi(action, method, bodyObj) {
        const url = 'api/ai_agent.php' + (method === 'GET' ? '?action=' + encodeURIComponent(action) + '&session_key=' + encodeURIComponent(state.sessionKey) : '');
        const opts = { method: method, headers: { 'Content-Type': 'application/json' } };
        if (method === 'POST') {
            opts.body = JSON.stringify(Object.assign({ action: action, session_key: state.sessionKey }, bodyObj || {}));
        }
        const res = await fetch(url, opts);
        const data = await res.json();
        return { httpOk: res.ok, data: data };
    }

    function mapLogRowsToMessages(rows) {
        if (!Array.isArray(rows)) return [];
        return rows.map((r) => ({
            run_id: r.run_id,
            prompt_text: r.prompt_text,
            status: r.status,
            brain_mode: r.brain_mode,
            latency_ms: r.latency_ms,
            summary: r.summary_text,
            warnings: r.warnings || [],
            widgets: r.widgets || [],
            suggested_actions: r.suggested_actions || [],
            tool_calls: r.tool_calls || [],
            diff: (r.before_after && r.before_after.diff) ? r.before_after.diff : [],
        }));
    }

    let aiTwinLoaded = false;
    let aiTwinPendingPayload = null;
    let aiRightTab = 'risk';
    let aiTwinChannel = null;
    try {
        if (typeof BroadcastChannel !== 'undefined') {
            aiTwinChannel = new BroadcastChannel('cidp_twin_sync');
        }
    } catch (e) {}

    window.aiEnsureTwinIframe = function () {
        const ifr = document.getElementById('aiTwinIframe');
        if (!ifr) return null;
        if (!ifr.getAttribute('src') && ifr.getAttribute('data-src')) {
            ifr.addEventListener('load', function onTwinLoad() {
                aiTwinLoaded = true;
                const ld = document.getElementById('aiTwinLoadingBadge');
                if (ld) ld.classList.add('hidden');
                if (aiTwinPendingPayload) {
                    const p = aiTwinPendingPayload;
                    aiTwinPendingPayload = null;
                    setTimeout(() => aiDispatchToTwinFrame(p), 380);
                }
            }, { once: true });
            ifr.setAttribute('src', ifr.getAttribute('data-src'));
        }
        return ifr;
    };

    function aiDispatchToTwinFrame(payload) {
        if (!payload) return;
        const ifr = window.aiEnsureTwinIframe();
        const stTxt = document.getElementById('aiTwinLastActionText');
        if (stTxt) {
            const firstOp = (Array.isArray(payload.ops) && payload.ops[0]) ? (payload.ops[0].message || payload.ops[0].tool) : '';
            stTxt.textContent = firstOp ? ('3D Live: ' + firstOp) : ('Fokus kamera zona ' + String(payload.focus_zone || 'overview').toUpperCase());
        }
        if (ifr && ifr.contentWindow && aiTwinLoaded) {
            try {
                ifr.contentWindow.postMessage({ type: 'CIDP_AI_OP_EXECUTED', payload: payload }, window.location.origin);
            } catch (e) {}
        } else {
            aiTwinPendingPayload = payload;
        }
    }

    window.aiBroadcastTwinMotion = function (payload) {
        if (!payload || !payload.mutated) return;
        try {
            if (aiTwinChannel) {
                aiTwinChannel.postMessage({ type: 'CIDP_AI_OP_EXECUTED', payload: payload });
            }
            localStorage.setItem('cidp_twin_sync_pulse', JSON.stringify({
                ts: Date.now(),
                type: 'CIDP_AI_OP_EXECUTED',
                payload: payload,
            }));
        } catch (e) {}
    };

    function renderOpsHistoryPane() {
        const d = (state.sense && state.sense.details) ? state.sense.details : {};
        const events = Array.isArray(d.recent_events) ? d.recent_events : [];
        const wos = Array.isArray(d.recent_work_orders) ? d.recent_work_orders : [];
        const cntEl = document.getElementById('aiOpsCountBadge');
        if (cntEl) cntEl.textContent = String(events.length);

        const woEl = document.getElementById('aiOpsWorkOrdersList');
        if (woEl) {
            if (!wos.length) {
                woEl.innerHTML = '<div class="rounded-xl border border-dashed border-slate-200 bg-white/70 p-3 text-[11px] text-slate-400 text-center">Belum ada Work Order operasional tercatat.</div>';
            } else {
                woEl.innerHTML = wos.slice(0, 6).map((w) => {
                    const isDone = w.status === 'COMPLETED';
                    const cls = isDone ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200';
                    const coord = w.to_block ? `${w.to_block}${w.to_bay ? '-B' + String(w.to_bay).padStart(2, '0') : ''}` : '-';
                    return `<div class="rounded-xl border border-slate-200 bg-white p-2.5 text-[11px] shadow-2xs flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-mono font-extrabold text-slate-900">${escHtml(w.container_number || '-')}</span>
                                <span class="px-1.5 py-0.2 rounded text-[9px] font-bold bg-slate-100 text-slate-600">${escHtml(w.equipment_id || '-')}</span>
                                <span class="text-[10px] font-mono text-[#0170b9] font-bold">&rarr; ${escHtml(coord)}</span>
                            </div>
                            <div class="text-[10px] text-slate-500 truncate mt-0.5">${escHtml(w.wo_number || '')} &bull; ${escHtml(w.wo_type || '')}</div>
                        </div>
                        <span class="px-2 py-0.5 rounded-md border text-[9px] font-extrabold shrink-0 ${cls}">${escHtml(w.status)}</span>
                    </div>`;
                }).join('');
            }
        }

        const evEl = document.getElementById('aiOpsEventsList');
        if (evEl) {
            if (!events.length) {
                evEl.innerHTML = '<div class="rounded-xl border border-dashed border-slate-200 bg-white/70 p-3 text-[11px] text-slate-400 text-center">Belum ada riwayat kejadian operasional (terminal dalam posisi awal).</div>';
            } else {
                evEl.innerHTML = events.slice(0, 12).map((ev) => {
                    const t = String(ev.event_type || 'EVENT').toUpperCase();
                    const pillCls = t.includes('GATE_IN') ? 'bg-blue-50 text-blue-700 border-blue-200'
                        : (t.includes('GATE_OUT') ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                        : (t.includes('RAIL') ? 'bg-indigo-50 text-indigo-700 border-indigo-200'
                        : (t.includes('REEFER') ? 'bg-cyan-50 text-cyan-700 border-cyan-200'
                        : 'bg-orange-50 text-orange-700 border-orange-200')));
                    const route = (ev.from_block || ev.to_block) ? `${ev.from_block || '-'} &rarr; ${ev.to_block || '-'}` : '';
                    const tm = ev.created_at ? String(ev.created_at).slice(11, 16) + ' WIB' : '';
                    return `<div class="rounded-xl border border-slate-200/90 bg-white p-2.5 text-[11px] shadow-2xs space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="px-1.5 py-0.5 rounded border text-[9px] font-extrabold uppercase shrink-0 ${pillCls}">${escHtml(t)}</span>
                                <span class="font-mono font-bold text-slate-900 truncate">${escHtml(ev.container_number || '-')}</span>
                            </div>
                            <span class="text-[9.5px] font-mono text-slate-400 shrink-0">${escHtml(tm)}</span>
                        </div>
                        <div class="text-[10.5px] text-slate-600 leading-snug">${escHtml(ev.notes || '')}</div>
                        <div class="flex items-center justify-between text-[9.5px] text-slate-400 font-mono">
                            <span>Alat/Jalur: <strong class="text-slate-600">${escHtml(ev.equipment_id || '-')}</strong></span>
                            ${route ? `<span>${route}</span>` : ''}
                        </div>
                    </div>`;
                }).join('');
            }
        }
    }

    window.aiSwitchRightTab = function (tabName, ensureOpen = false) {
        const tab = (tabName === 'twin3d' || tabName === 'ops') ? tabName : 'risk';
        aiRightTab = tab;
        if (ensureOpen) {
            window.aiToggleRiskPanel(true);
        }
        const panel = document.getElementById('aiRiskPanel');
        const pRisk = document.getElementById('aiRightPaneRisk');
        const pTwin = document.getElementById('aiRightPaneTwin');
        const pOps = document.getElementById('aiRightPaneOps');
        const tRisk = document.getElementById('aiRightTabRisk');
        const tTwin = document.getElementById('aiRightTabTwin');
        const tOps = document.getElementById('aiRightTabOps');
        const wBtn = document.getElementById('aiWatchdogSideBtn');
        const fLink = document.getElementById('aiOpenFullTwinLink');

        if (panel) {
            panel.classList.toggle('lg:w-[46%]', tab === 'twin3d');
            panel.classList.toggle('xl:w-[48%]', tab === 'twin3d');
            panel.classList.toggle('lg:w-[375px]', tab !== 'twin3d');
            panel.classList.toggle('xl:w-[420px]', tab !== 'twin3d');
        }
        if (pRisk) pRisk.classList.toggle('hidden', tab !== 'risk');
        if (pTwin) {
            pTwin.classList.toggle('hidden', tab !== 'twin3d');
            pTwin.classList.toggle('flex', tab === 'twin3d');
        }
        if (pOps) {
            pOps.classList.toggle('hidden', tab !== 'ops');
        }
        const activeBtnCls = 'px-2 py-1 rounded-lg text-[10.5px] font-extrabold bg-white text-[#002f5e] shadow-2xs flex items-center gap-1 cursor-pointer';
        const idleBtnCls = 'px-2 py-1 rounded-lg text-[10.5px] font-bold bg-transparent text-slate-600 hover:text-[#002f5e] flex items-center gap-1 cursor-pointer';
        if (tRisk) tRisk.className = tab === 'risk' ? activeBtnCls : idleBtnCls;
        if (tTwin) {
            tTwin.className = tab === 'twin3d'
                ? 'px-2 py-1 rounded-lg text-[10.5px] font-extrabold bg-[#0170b9] text-white shadow-2xs flex items-center gap-1 cursor-pointer'
                : idleBtnCls;
            const twinIcon = tTwin.querySelector('i');
            if (twinIcon) twinIcon.className = tab === 'twin3d' ? 'fa-solid fa-cube text-[10px] text-white' : 'fa-solid fa-cube text-[10px] text-[#0170b9]';
        }
        if (tOps) {
            tOps.className = tab === 'ops'
                ? 'px-2 py-1 rounded-lg text-[10.5px] font-extrabold bg-amber-600 text-white shadow-2xs flex items-center gap-1 cursor-pointer'
                : idleBtnCls;
        }
        const opsIcon = tOps?.querySelector('i');
        if (opsIcon) opsIcon.className = tab === 'ops' ? 'fa-solid fa-clock-rotate-left text-[10px] text-white' : 'fa-solid fa-clock-rotate-left text-[10px] text-amber-600';
        const opsBadge = document.getElementById('aiOpsCountBadge');
        if (opsBadge) {
            opsBadge.className = tab === 'ops'
                ? 'px-1 rounded bg-white/25 text-white text-[9px] font-mono'
                : 'px-1 rounded bg-slate-200 text-slate-700 text-[9px] font-mono';
        }

        if (wBtn) wBtn.classList.toggle('hidden', tab === 'twin3d');
        if (fLink) {
            fLink.classList.toggle('hidden', tab !== 'twin3d');
            fLink.classList.toggle('inline-flex', tab === 'twin3d');
        }
        if (tab === 'twin3d') {
            window.aiEnsureTwinIframe();
        } else if (tab === 'ops') {
            renderOpsHistoryPane();
        }
    };

    window.aiCameraPreset = function (zone) {
        window.aiSwitchRightTab('twin3d', true);
        aiDispatchToTwinFrame({ focus_zone: zone || 'overview', ops: [], events: [] });
    };

    window.aiReplayMessageIn3D = function (msgIdx) {
        const m = state.messages[msgIdx];
        if (!m || !m.twin_sync) return;
        window.aiSwitchRightTab('twin3d', true);
        aiDispatchToTwinFrame(m.twin_sync);
        window.aiBroadcastTwinMotion(m.twin_sync);
    };

    function syncResultToChat(data, promptText) {
        if (data.config) state.config = data.config;
        if (data.sense) state.sense = data.sense;
        if (data.logs) state.logs = data.logs;
        if (data.sessions) state.sessions = data.sessions;
        const msgObj = {
            run_id: data.run_id,
            prompt_text: promptText,
            status: data.status || 'INFO_ONLY',
            brain_mode: data.brain_mode || 'offline_local',
            latency_ms: data.latency_ms || 0,
            summary: data.summary || data.message || '',
            warnings: data.warnings || [],
            widgets: data.widgets || [],
            suggested_actions: data.suggested_actions || [],
            tool_calls: data.tool_calls || data.planned_tools || [],
            diff: data.diff || [],
            twin_sync: data.twin_sync || null,
        };
        const idx = state.messages.findIndex((x) => (x.run_id && x.run_id === data.run_id) || x._pending);
        if (idx >= 0) state.messages[idx] = msgObj;
        else state.messages.push(msgObj);
        renderChatThread();
        renderConfigUI();
        renderRiskDashboard();
        renderOpsHistoryPane();
        updateHitlIndicator();
        window.aiRenderHistorySidebar();
        if (!document.getElementById('aiGovernanceDrawer').classList.contains('hidden')) {
            window.aiRenderDrawerLogs();
        }
        if (data.twin_sync && data.twin_sync.mutated) {
            const dot = document.getElementById('aiTwinActiveDot');
            if (dot) dot.classList.remove('hidden');
            window.aiBroadcastTwinMotion(data.twin_sync);
            window.aiSwitchRightTab('twin3d', true);
            aiDispatchToTwinFrame(data.twin_sync);
        }
    }

    window.aiRenderHistorySidebar = function () {
        const badge = document.getElementById('aiSessionCountBadge');
        if (badge) badge.textContent = String((state.sessions || []).length);

        const listEl = document.getElementById('aiHistoryList');
        if (!listEl) return;
        const q = (document.getElementById('aiHistorySearch')?.value || '').trim().toLowerCase();
        const items = (state.sessions || []).filter((s) => {
            if (q === '') return true;
            return (String(s.title) + ' ' + String(s.session_key)).toLowerCase().includes(q);
        });

        if (items.length === 0) {
            listEl.innerHTML = '<div class="text-xs text-slate-400 text-center py-8 px-3">Belum ada riwayat percakapan tersimpan.</div>';
            return;
        }

        let lastGroup = '';
        listEl.innerHTML = items.map((s) => {
            const isActive = s.session_key === state.sessionKey;
            const grpHdr = (s.date_group && s.date_group !== lastGroup)
                ? `<div class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 px-2 pt-2.5 pb-1">${escHtml(s.date_group)}</div>`
                : '';
            lastGroup = s.date_group || lastGroup;
            const timeShort = s.last_activity_at ? String(s.last_activity_at).slice(11, 16) : '';
            return grpHdr + `
                <button type="button" data-session="${escHtml(s.session_key)}"
                    class="ai-hist-item w-full text-left px-2.5 py-2 rounded-xl border transition-all cursor-pointer ${isActive ? 'bg-white border-orange-300 shadow-xs' : 'border-transparent hover:bg-white hover:border-slate-200'}">
                    <div class="text-xs font-semibold ${isActive ? 'text-orange-700' : 'text-slate-800'} line-clamp-2 leading-snug">${escHtml(s.title)}</div>
                    <div class="flex items-center justify-between text-[10px] text-slate-400 mt-1">
                        <span>${escHtml(s.message_count)} pesan</span>
                        <span>${escHtml(timeShort)}</span>
                    </div>
                </button>
            `;
        }).join('');

        listEl.querySelectorAll('.ai-hist-item').forEach((btn) => {
            btn.addEventListener('click', () => {
                window.aiSelectSession(btn.getAttribute('data-session') || '');
            });
        });
    };

    window.aiToggleHistorySidebar = function (forceVal) {
        const sb = document.getElementById('aiHistorySidebar');
        const btn = document.getElementById('aiToggleHistoryBtn');
        if (!sb) return;
        const shouldOpen = typeof forceVal === 'boolean' ? forceVal : sb.classList.contains('hidden');
        sb.classList.toggle('hidden', !shouldOpen);
        sb.classList.toggle('flex', shouldOpen);
        if (btn) {
            btn.classList.toggle('border-amber-300', shouldOpen);
            btn.classList.toggle('bg-white/25', shouldOpen);
        }
        if (shouldOpen) {
            window.aiRenderHistorySidebar();
        }
    };

    window.aiSelectSession = async function (sessKey) {
        if (!sessKey || state.busy) return;
        try {
            const url = 'api/ai_agent.php?action=session_messages&session_key=' + encodeURIComponent(sessKey);
            const res = await fetch(url);
            const data = await res.json();
            if (!data.success) {
                notify('error', data.message || 'Gagal memuat percakapan.');
                return;
            }
            state.sessionKey = sessKey;
            try { localStorage.setItem('cidp_ai_session_key', sessKey); } catch (e) {}
            state.messages = mapLogRowsToMessages(data.messages || []);
            renderChatThread();
            window.aiRenderHistorySidebar();
            window.aiCloseDrawer();
            if (window.innerWidth < 768) {
                window.aiToggleHistorySidebar(false);
            }
        } catch (err) {
            notify('error', 'Gagal memuat riwayat percakapan.');
        }
    };

    window.aiSubmitPrompt = async function () {
        if (state.busy) return;
        const input = document.getElementById('aiPromptInput');
        const prompt = (input ? input.value : '').trim();
        if (!prompt) {
            notify('warning', 'Ketik pertanyaan atau perintah terlebih dahulu.');
            if (input) input.focus();
            return;
        }
        aiToggleQuickMenu(false);
        if (input) { input.value = ''; input.style.height = 'auto'; }

        const btn = document.getElementById('aiSubmitPromptBtn');
        const thinkEl = document.getElementById('aiThinkingBubble');
        const scrollEl = document.getElementById('aiChatScroll');
        state.busy = true;
        if (btn) btn.disabled = true;
        // Pre-warm Live 3D Twin frame quietly while AI plans so live diff Baseline is ready
        if (/(gate|slot|relokasi|pindah|kereta|ka\b|reefer|cfs|palet|pre-advice|preadvice|isolasi|beacukai|bea cukai|muat|bongkar|truk|end\s*-?\s*to\s*-?\s*end|paralel|parallel|serentak|sop|work\s*order|eksekusi|batch)/i.test(prompt)) {
            window.aiEnsureTwinIframe();
        }
        state.messages.push({ _pending: true, prompt_text: prompt });
        renderChatThread();
        if (thinkEl) { thinkEl.classList.remove('hidden'); }
        if (scrollEl) scrollEl.scrollTop = scrollEl.scrollHeight;

        try {
            const { data } = await callApi('prompt', 'POST', { prompt: prompt });
            syncResultToChat(data, prompt);
            if (data.status === 'GUARDRAIL_BLOCKED') notify('error', 'Diblokir Guardrail: Perintah melanggar batasan kebijakan.');
            else if (data.status === 'HITL_PENDING') notify('warning', 'Menunggu persetujuan HITL Supervisor.');
        } catch (err) {
            state.messages = state.messages.filter((x) => !x._pending);
            renderChatThread();
            notify('error', 'Gagal menghubungi server AI Agent.');
        } finally {
            state.busy = false;
            if (btn) btn.disabled = false;
            if (thinkEl) thinkEl.classList.add('hidden');
        }
    };

    window.aiSendText = function (text) {
        const input = document.getElementById('aiPromptInput');
        if (input) input.value = text;
        window.aiSubmitPrompt();
    };

    window.aiRunWatchdog = async function () {
        if (state.busy) return;
        aiToggleQuickMenu(false);
        const thinkEl = document.getElementById('aiThinkingBubble');
        state.busy = true;
        if (thinkEl) thinkEl.classList.remove('hidden');
        try {
            const { data } = await callApi('watchdog', 'POST', {});
            syncResultToChat(data, 'Watchdog Auto-Fix Scan Terminal');
            notify('success', 'Watchdog Scan selesai (' + (data.latency_ms || 0) + ' ms).');
        } finally {
            state.busy = false;
            if (thinkEl) thinkEl.classList.add('hidden');
        }
    };

    window.aiApproveHitl = async function (runId) {
        const ok = await askConfirm('Persetujuan HITL Supervisor', `Setujui & eksekusi rencana ${runId} ke basis data terminal?`, 'Ya, Setujui & Eksekusi');
        if (!ok) return;
        window.aiEnsureTwinIframe();
        const { data } = await callApi('approve', 'POST', { run_id: runId });
        const existing = state.messages.find((m) => m.run_id === runId);
        syncResultToChat(data, existing ? existing.prompt_text : runId);
        notify(data.success ? 'success' : 'error', data.success ? 'Rencana HITL disetujui & dieksekusi.' : (data.message || 'Gagal menyetujui HITL.'));
    };

    window.aiRejectHitl = async function (runId) {
        const ok = await askConfirm('Tolak Rencana HITL', `Tolak eksekusi ${runId}? Tidak ada data yang diubah.`, 'Ya, Tolak');
        if (!ok) return;
        const { data } = await callApi('reject', 'POST', { run_id: runId, reason: 'Dibatalkan operator Control Tower' });
        const existing = state.messages.find((m) => m.run_id === runId);
        syncResultToChat(data, existing ? existing.prompt_text : runId);
        notify('info', 'Rencana HITL ditolak dengan aman.');
    };

    window.aiNewChatSession = function () {
        const nk = 'sess_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 7);
        state.sessionKey = nk;
        state.messages = [];
        try { localStorage.setItem('cidp_ai_session_key', nk); } catch (e) {}
        renderChatThread();
        window.aiRenderHistorySidebar();
        const inp = document.getElementById('aiPromptInput');
        if (inp) { inp.value = ''; inp.focus(); }
        notify('info', 'Sesi chat baru dimulai.');
    };

    window.aiToggleQuickMenu = function (forceVal) {
        const m = document.getElementById('aiQuickMenu');
        if (!m) return;
        const show = typeof forceVal === 'boolean' ? forceVal : m.classList.contains('hidden');
        m.classList.toggle('hidden', !show);
    };

    window.aiQuickChangeGuardrail = async function (policy) {
        const { data } = await callApi('save_config', 'POST', { guardrail_policy: policy });
        if (data.success && data.config) {
            state.config = data.config;
            renderConfigUI();
            notify('success', data.message || 'Guardrail diperbarui.');
        }
    };

    // Drawer Audit / HITL / Tools
    window.aiOpenDrawer = function (tabName) {
        const d = document.getElementById('aiGovernanceDrawer');
        d.classList.remove('hidden');
        d.classList.add('flex');
        window.aiSwitchDrawerTab(tabName || 'audit');
    };

    window.aiCloseDrawer = function () {
        const d = document.getElementById('aiGovernanceDrawer');
        d.classList.add('hidden');
        d.classList.remove('flex');
    };

    window.aiSwitchDrawerTab = function (tabName) {
        ['audit', 'hitl', 'tools'].forEach((t) => {
            const cap = t.charAt(0).toUpperCase() + t.slice(1);
            const panel = document.getElementById('drawerTab' + cap);
            const btn = document.getElementById('tabBtn' + cap);
            const active = (t === tabName);
            if (panel) panel.classList.toggle('hidden', !active);
            if (btn) {
                btn.className = active
                    ? 'px-3 py-2 text-xs font-bold border-b-2 border-orange-600 text-orange-700 cursor-pointer'
                    : 'px-3 py-2 text-xs font-bold border-b-2 border-transparent text-slate-500 hover:text-slate-800 cursor-pointer';
            }
        });
        window.aiRenderDrawerLogs();
    };

    window.aiRenderDrawerLogs = function () {
        const listEl = document.getElementById('aiDrawerAuditList');
        const hitlEl = document.getElementById('drawerTabHitl');
        const stFilter = (document.getElementById('aiLogFilterStatus')?.value || 'ALL').toUpperCase();
        const q = (document.getElementById('aiLogSearch')?.value || '').trim().toLowerCase();

        if (listEl) {
            const rows = (state.logs || []).filter((r) => {
                if (stFilter !== 'ALL' && String(r.status).toUpperCase() !== stFilter) return false;
                if (q !== '' && !(String(r.run_id) + ' ' + String(r.prompt_text) + ' ' + String(r.summary_text)).toLowerCase().includes(q)) return false;
                return true;
            });
            listEl.innerHTML = rows.length === 0
                ? '<div class="text-xs text-slate-400 text-center py-8">Tidak ada riwayat sesuai filter.</div>'
                : rows.map((r) => `
                    <div class="p-3 rounded-xl border border-slate-200 bg-white space-y-1.5 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-mono font-bold text-[11px] text-slate-700">${escHtml(r.run_id)}</span>
                            <div class="flex items-center gap-1.5">
                                <span class="text-[10px] font-mono text-slate-400">${escHtml(r.latency_ms)} ms</span>
                                ${statusBadgeHtml(r.status)}
                            </div>
                        </div>
                        <div class="font-bold text-slate-900">${escHtml(r.prompt_text)}</div>
                        <div class="text-slate-600 line-clamp-2 whitespace-pre-line">${escHtml(r.summary_text || '')}</div>
                        <div class="flex items-center justify-end gap-3">
                            ${r.session_key ? `<button type="button" onclick="aiSelectSession('${escHtml(r.session_key)}')" class="text-[11px] font-semibold text-orange-600 hover:underline cursor-pointer">Buka Percakapan</button>` : ''}
                            <button type="button" onclick="aiInspectLog('${escHtml(r.run_id)}')" class="text-[11px] font-semibold text-indigo-700 hover:underline cursor-pointer">Lihat Detail JSON</button>
                        </div>
                    </div>
                `).join('');
        }

        if (hitlEl) {
            const pend = (state.logs || []).filter((l) => l.status === 'HITL_PENDING');
            hitlEl.innerHTML = pend.length === 0
                ? '<div class="text-xs text-slate-400 text-center py-8">Tidak ada aksi yang menunggu persetujuan HITL.</div>'
                : pend.map((p) => `
                    <div class="p-3.5 rounded-xl border border-amber-300 bg-amber-50/70 space-y-2 text-xs">
                        <div class="flex items-center justify-between">
                            <span class="font-mono font-bold text-amber-900">${escHtml(p.run_id)}</span>
                            ${statusBadgeHtml(p.status)}
                        </div>
                        <div class="font-bold text-slate-900">${escHtml(p.prompt_text)}</div>
                        <div class="text-amber-900">${escHtml(p.summary_text)}</div>
                        <div class="flex justify-end gap-2">
                            <button type="button" onclick="aiRejectHitl('${escHtml(p.run_id)}')" class="px-3 py-1.5 rounded-lg border border-rose-300 bg-white text-rose-700 font-bold cursor-pointer">Tolak</button>
                            <button type="button" onclick="aiApproveHitl('${escHtml(p.run_id)}')" class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white font-bold cursor-pointer">Setujui &amp; Eksekusi</button>
                        </div>
                    </div>
                `).join('');
        }
    };

    // Modals Config & Inspect
    window.aiOpenConfigModal = function () {
        const cfg = state.config || {};
        document.getElementById('cfgProvider').value = cfg.provider || 'offline_local';
        document.getElementById('cfgModel').value = cfg.model_name || 'gemini-3.5-flash-lite';
        document.getElementById('cfgEndpoint').value = cfg.endpoint_url || '';
        document.getElementById('cfgApiKey').value = cfg.api_key || '';
        document.getElementById('cfgGuardrail').value = cfg.guardrail_policy || 'balanced';
        document.getElementById('cfgBillingLimit').value = cfg.auto_billing_limit_idr || 5000000;
        const m = document.getElementById('aiConfigModal');
        m.classList.remove('hidden');
        m.classList.add('flex');
    };
    window.aiCloseConfigModal = function () {
        const m = document.getElementById('aiConfigModal');
        m.classList.add('hidden');
        m.classList.remove('flex');
    };
    window.aiOnProviderChange = function (prov) {
        const mEl = document.getElementById('cfgModel');
        const eEl = document.getElementById('cfgEndpoint');
        if (prov === 'gemini') {
            if (!mEl.value || mEl.value.includes('llama') || mEl.value.includes('gpt') || mEl.value.includes('2.5') || mEl.value.includes('2.0')) mEl.value = 'gemini-3.5-flash-lite';
            eEl.value = '';
        } else if (prov === 'openai') {
            if (!mEl.value || mEl.value.includes('gemini')) mEl.value = 'gpt-4o-mini';
            eEl.placeholder = 'Default OpenAI atau https://api.groq.com/openai/v1/chat/completions';
        } else if (prov === 'ollama') {
            mEl.value = 'llama3.1';
            if (!eEl.value) eEl.value = 'http://127.0.0.1:11434/api/chat';
        }
    };
    window.aiTestLlmConnection = async function () {
        const btn = document.getElementById('aiTestLlmBtn');
        if (btn) btn.disabled = true;
        try {
            const { data } = await callApi('test_llm', 'POST', {
                provider: document.getElementById('cfgProvider').value,
                model_name: document.getElementById('cfgModel').value,
                endpoint_url: document.getElementById('cfgEndpoint').value,
                api_key: document.getElementById('cfgApiKey').value,
            });
            notify(data.success ? 'success' : 'warning', data.message || 'Uji koneksi selesai.');
        } finally {
            if (btn) btn.disabled = false;
        }
    };
    window.aiSaveConfig = async function () {
        const { data } = await callApi('save_config', 'POST', {
            provider: document.getElementById('cfgProvider').value,
            model_name: document.getElementById('cfgModel').value,
            endpoint_url: document.getElementById('cfgEndpoint').value,
            api_key: document.getElementById('cfgApiKey').value,
            guardrail_policy: document.getElementById('cfgGuardrail').value,
            auto_billing_limit_idr: Number(document.getElementById('cfgBillingLimit').value || 5000000),
        });
        if (data.success) {
            state.config = data.config;
            renderConfigUI();
            window.aiCloseConfigModal();
            notify('success', data.message || 'Konfigurasi tersimpan.');
        }
    };
    window.aiInspectLog = function (runId) {
        const found = (state.logs || []).find((r) => r.run_id === runId);
        if (!found) return;
        document.getElementById('aiDetailTitle').textContent = 'Detail Audit: ' + runId;
        document.getElementById('aiDetailPre').textContent = JSON.stringify(found, null, 2);
        const m = document.getElementById('aiDetailModal');
        m.classList.remove('hidden');
        m.classList.add('flex');
    };
    window.aiCloseDetailModal = function () {
        const m = document.getElementById('aiDetailModal');
        m.classList.add('hidden');
        m.classList.remove('flex');
    };

    let aiRecog = null;
    window.aiToggleVoiceInput = function () {
        const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (!SR) return;
        const btn = document.getElementById('aiVoiceBtn');
        if (aiRecog) {
            try { aiRecog.stop(); } catch (e) {}
            aiRecog = null;
            if (btn) btn.classList.remove('bg-rose-100', 'text-rose-600', 'border-rose-300', 'animate-pulse');
            return;
        }
        aiRecog = new SR();
        aiRecog.lang = 'id-ID';
        aiRecog.interimResults = false;
        aiRecog.maxAlternatives = 1;
        if (btn) btn.classList.add('bg-rose-100', 'text-rose-600', 'border-rose-300', 'animate-pulse');
        aiRecog.onresult = (ev) => {
            const tr = ev.results?.[0]?.[0]?.transcript || '';
            const inp = document.getElementById('aiPromptInput');
            if (inp && tr) {
                inp.value = (inp.value ? inp.value + ' ' : '') + tr;
                inp.dispatchEvent(new Event('input'));
                inp.focus();
            }
        };
        aiRecog.onend = aiRecog.onerror = () => {
            aiRecog = null;
            if (btn) btn.classList.remove('bg-rose-100', 'text-rose-600', 'border-rose-300', 'animate-pulse');
        };
        aiRecog.start();
    };
    if (window.SpeechRecognition || window.webkitSpeechRecognition) {
        const vb = document.getElementById('aiVoiceBtn');
        if (vb) vb.classList.remove('hidden');
    }

    const promptEl = document.getElementById('aiPromptInput');
    if (promptEl) {
        promptEl.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                window.aiSubmitPrompt();
            }
        });
        promptEl.addEventListener('input', () => {
            promptEl.style.height = 'auto';
            promptEl.style.height = Math.min(promptEl.scrollHeight, 128) + 'px';
        });
    }

    // Hydrate session messages from active session_key cleanly on load
    (async function initSession() {
        renderConfigUI();
        renderRiskDashboard();
        renderOpsHistoryPane();
        updateHitlIndicator();
        window.aiRenderHistorySidebar();
        try {
            const { data } = await callApi('snapshot', 'GET');
            if (data.success) {
                if (data.config) state.config = data.config;
                if (data.sense) state.sense = data.sense;
                if (data.logs) state.logs = data.logs;
                if (data.sessions) state.sessions = data.sessions;
                if (Array.isArray(data.session_messages) && data.session_messages.length > 0) {
                    state.messages = mapLogRowsToMessages(data.session_messages);
                }
                renderConfigUI();
                renderRiskDashboard();
                renderOpsHistoryPane();
                updateHitlIndicator();
                window.aiRenderHistorySidebar();
                renderChatThread();
            }
        } catch (e) {}
    })();
})();
</script>
