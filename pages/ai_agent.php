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
?>

<div class="bg-white border border-slate-200/90 rounded-2xl shadow-sm flex flex-col h-[calc(100vh-132px)] min-h-[560px] max-h-[880px] overflow-hidden relative">
    <!-- HEADER BAR MINIMALIS -->
    <div class="px-4 sm:px-5 py-2.5 border-b border-slate-200/80 bg-slate-50/70 flex flex-wrap items-center justify-between gap-2 shrink-0">
        <div class="flex items-center gap-2.5">
            <div class="w-8 h-8 rounded-xl bg-orange-600 text-white flex items-center justify-center shadow-xs">
                <i class="fa-solid fa-robot text-sm"></i>
            </div>
            <div>
                <div class="flex items-center gap-2">
                    <h1 class="text-sm font-extrabold text-slate-900 tracking-tight">AI Agent Co-Pilot</h1>
                    <button type="button" id="aiOpenConfigBtn" onclick="aiOpenConfigModal()"
                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-slate-200 bg-white hover:bg-slate-100 text-[11px] font-bold text-slate-700 transition-colors cursor-pointer">
                        <span id="aiBrainDot" class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                        <span id="aiBrainLabel"><?= htmlspecialchars(strtoupper($initConfig['provider'])) ?></span>
                        <i class="fa-solid fa-sliders text-slate-400 text-[10px]"></i>
                    </button>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <div class="hidden sm:inline-flex items-center gap-1 px-2.5 py-1 rounded-xl border border-slate-200 bg-white">
                <span class="text-[10px] font-bold text-slate-400 uppercase">Guardrail</span>
                <select id="aiGuardrailSelect" onchange="aiQuickChangeGuardrail(this.value)"
                    class="text-[11px] font-bold text-slate-800 bg-transparent focus:outline-none cursor-pointer">
                    <option value="balanced" <?= $initConfig['guardrail_policy'] === 'balanced' ? 'selected' : '' ?>>Seimbang (Auto + HITL)</option>
                    <option value="autonomous" <?= $initConfig['guardrail_policy'] === 'autonomous' ? 'selected' : '' ?>>Otonom Penuh</option>
                    <option value="strict_hitl" <?= $initConfig['guardrail_policy'] === 'strict_hitl' ? 'selected' : '' ?>>Strict HITL</option>
                </select>
            </div>

            <button type="button" id="aiToggleHistoryBtn" onclick="aiToggleHistorySidebar()"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                <i class="fa-solid fa-comments text-slate-500"></i>
                <span class="hidden md:inline">Riwayat Chat</span>
                <span id="aiSessionCountBadge" class="px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[10px] font-bold"><?= count($initSessions) ?></span>
            </button>

            <button type="button" id="aiOpenDrawerBtn" onclick="aiOpenDrawer('audit')"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                <i class="fa-solid fa-clock-rotate-left text-slate-500"></i>
                <span class="hidden md:inline">Audit &amp; Tools</span>
                <span id="aiHitlBadgeTop" class="hidden px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-extrabold animate-pulse"></span>
            </button>

            <button type="button" onclick="aiNewChatSession()"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-900 hover:bg-orange-600 text-white text-xs font-bold transition-colors cursor-pointer">
                <i class="fa-solid fa-plus text-[11px]"></i>
                <span>Sesi Baru</span>
            </button>
        </div>
    </div>

    <!-- BODY: COLLAPSIBLE CHAT HISTORY SIDEBAR + KOLOM CHAT UTAMA -->
    <div class="flex-1 min-h-0 flex overflow-hidden relative">
        <!-- Sidebar Riwayat Percakapan (tersembunyi secara default agar kanvas tetap bersih) -->
        <aside id="aiHistorySidebar"
            class="hidden absolute md:static inset-y-0 left-0 z-20 w-72 border-r border-slate-200 bg-slate-50/95 md:bg-slate-50/70 backdrop-blur-xs flex-col shrink-0 shadow-lg md:shadow-none">
            <div class="px-3.5 py-3 border-b border-slate-200/80 flex items-center justify-between gap-2">
                <span class="text-xs font-extrabold text-slate-800">Riwayat Percakapan</span>
                <button type="button" onclick="aiToggleHistorySidebar(false)" class="text-slate-400 hover:text-slate-700 text-xs cursor-pointer" title="Tutup panel">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="p-2.5 border-b border-slate-200/60">
                <input id="aiHistorySearch" type="text" oninput="aiRenderHistorySidebar()" placeholder="Cari percakapan lama..."
                    class="w-full px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:border-orange-500">
            </div>
            <div id="aiHistoryList" class="flex-1 overflow-y-auto p-2 space-y-1"></div>
        </aside>

        <!-- Kolom Chat Utama (Kanvas Scroll + Input Dock) -->
        <div class="flex-1 min-w-0 flex flex-col overflow-hidden">
            <!-- KANVAS CHAT BERSIH (CENTERED) -->
            <div id="aiChatScroll" class="flex-1 overflow-y-auto px-4 sm:px-8 py-6 bg-gradient-to-b from-slate-50/40 to-white">
        <div class="max-w-3xl mx-auto space-y-5">
            <!-- Welcome Empty State (bersih & tenang saat belum ada chat) -->
            <div id="aiWelcomeState" class="py-12 sm:py-16 text-center space-y-5">
                <div class="space-y-2">
                    <div class="w-11 h-11 rounded-2xl bg-slate-100 text-orange-600 flex items-center justify-center mx-auto text-lg">
                        <i class="fa-solid fa-robot"></i>
                    </div>
                    <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 tracking-tight">
                        Apa yang ingin Anda tanyakan hari ini?
                    </h2>
                    <p class="text-xs sm:text-sm text-slate-500 max-w-lg mx-auto">
                        Bebas tanya topik umum apa saja, telusuri Google real-time, analisis grafik, atau jalankan perintah terminal CIDP.
                    </p>
                </div>

                <div class="flex flex-wrap items-center justify-center gap-2 max-w-xl mx-auto pt-1">
                    <button type="button" onclick="aiSendText('Tampilkan grafik bottleneck terminal saat ini')"
                        class="px-3 py-1.5 rounded-full border border-slate-200 bg-white hover:border-orange-300 hover:bg-orange-50/40 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                        Grafik bottleneck
                    </button>
                    <button type="button" onclick="aiSendText('Dwelling time berapa sekarang? Tampilkan grafik')"
                        class="px-3 py-1.5 rounded-full border border-slate-200 bg-white hover:border-orange-300 hover:bg-orange-50/40 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                        Dwelling time
                    </button>
                    <button type="button" onclick="aiSendText('Tampilkan grafik okupansi blok Yard')"
                        class="px-3 py-1.5 rounded-full border border-slate-200 bg-white hover:border-orange-300 hover:bg-orange-50/40 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                        Okupansi blok Yard
                    </button>
                    <button type="button" onclick="aiSendText('Siapa 3 pemilik kontainer terbanyak di Yard sekarang?')"
                        class="px-3 py-1.5 rounded-full border border-slate-200 bg-white hover:border-orange-300 hover:bg-orange-50/40 text-xs font-semibold text-slate-700 transition-colors cursor-pointer">
                        Top pemilik kontainer
                    </button>
                </div>
            </div>

            <!-- STREAM PERCAKAPAN -->
            <div id="aiChatMessages" class="space-y-6"></div>

            <!-- INDIKATOR THINKING -->
            <div id="aiThinkingBubble" class="hidden">
                <div class="flex items-start gap-3">
                    <div class="w-7 h-7 rounded-xl bg-orange-100 text-orange-700 flex items-center justify-center shrink-0 mt-0.5">
                        <i class="fa-solid fa-robot text-xs"></i>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600 shadow-xs inline-flex items-center gap-2.5">
                        <i class="fa-solid fa-circle-notch fa-spin text-orange-600"></i>
                        <span>Menganalisis data &amp; menyiapkan visualisasi...</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- INPUT COMPOSER DOCK BAWAH -->
    <div class="px-4 sm:px-8 py-3 border-t border-slate-200/80 bg-white shrink-0 relative">
        <!-- Popover Aksi Cepat (muncul saat klik tombol +) -->
        <div id="aiQuickMenu" class="hidden max-w-3xl mx-auto mb-2 p-2.5 rounded-2xl border border-slate-200 bg-white shadow-lg">
            <div class="flex items-center justify-between px-1 mb-2">
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">Jalan Pintas Aksi Operasional</span>
                <button type="button" onclick="aiToggleQuickMenu(false)" class="text-slate-400 hover:text-slate-600 text-xs cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="aiRunWatchdog()"
                    class="px-2.5 py-1.5 rounded-lg bg-orange-600 hover:bg-orange-700 text-white text-[11px] font-bold cursor-pointer">
                    <i class="fa-solid fa-radar mr-1"></i>Watchdog Auto-Fix
                </button>
                <button type="button" onclick="aiSendText('Selamatkan semua reefer alarm dan aktifkan backup genset ATS')"
                    class="px-2.5 py-1.5 rounded-lg bg-cyan-50 hover:bg-cyan-100 border border-cyan-200 text-cyan-800 text-[11px] font-semibold cursor-pointer">
                    Cold Chain Rescue
                </button>
                <button type="button" onclick="aiSendText('Auto-slot semua kontainer in-transit dan on-rail ke blok yard optimal')"
                    class="px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 border border-blue-200 text-blue-800 text-[11px] font-semibold cursor-pointer">
                    Auto-Slot Transit/Rail
                </button>
                <button type="button" onclick="aiSendText('Rebalance antrean gate 6-in agar jalur truk seimbang')"
                    class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 border border-slate-200 text-slate-800 text-[11px] font-semibold cursor-pointer">
                    Rebalance Gate
                </button>
                <button type="button" onclick="aiSendText('Muat kontainer ekspor SPPB_CLEARED ke kereta outbound KA 2519')"
                    class="px-2.5 py-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 border border-purple-200 text-purple-800 text-[11px] font-semibold cursor-pointer">
                    Muat KA 2519
                </button>
                <button type="button" onclick="aiSendText('Terbitkan invoice Rp 6500000 untuk jasa khusus terminal pada kontainer MSKU9821450')"
                    class="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 border border-amber-200 text-amber-800 text-[11px] font-semibold cursor-pointer">
                    Uji HITL Billing (&ge;5Jt)
                </button>
            </div>
        </div>

        <div class="max-w-3xl mx-auto">
            <div class="rounded-2xl border border-slate-300 bg-slate-50 focus-within:bg-white focus-within:border-orange-500 focus-within:ring-2 focus-within:ring-orange-500/20 p-2 flex items-end gap-2 transition-all">
                <button type="button" onclick="aiToggleQuickMenu()" title="Jalan Pintas Aksi"
                    class="w-9 h-9 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 flex items-center justify-center shrink-0 transition-colors cursor-pointer">
                    <i class="fa-solid fa-plus text-xs"></i>
                </button>
                <textarea id="aiPromptInput" rows="1"
                    placeholder="Tanya analisis, minta grafik (mis. 'tampilkan bottleneck'), atau ketik perintah apa saja..."
                    class="flex-1 bg-transparent py-2 px-1 text-sm text-slate-900 placeholder-slate-400 focus:outline-none resize-none max-h-32 overflow-y-auto"></textarea>
                <button type="button" id="aiSubmitPromptBtn" onclick="aiSubmitPrompt()"
                    class="h-9 px-4 rounded-xl bg-slate-900 hover:bg-orange-600 text-white text-xs font-bold inline-flex items-center gap-1.5 shrink-0 shadow-xs transition-colors cursor-pointer">
                    <i class="fa-solid fa-arrow-up text-xs"></i>
                    <span class="hidden sm:inline">Kirim</span>
                </button>
            </div>
            <div class="flex items-center justify-between text-[10px] text-slate-400 px-1 mt-1.5">
                <span>Enter untuk kirim &bull; Shift+Enter baris baru</span>
                <span>14 Tools Resmi (SQL Read-Only + Visual Chart.js + Guardrail HITL)</span>
            </div>
        </div>
    </div>
        </div> <!-- end Kolom Chat Utama -->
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
                    <input id="cfgModel" type="text" placeholder="gemini-3-flash-preview"
                        class="w-full px-3 py-2 rounded-xl border border-slate-300 text-slate-800">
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
        const safe = escHtml(raw);
        return safe
            .replace(/^###\s+(.+)$/gm, '<div class="text-xs sm:text-sm font-extrabold text-slate-900 mt-2.5 mb-1">$1</div>')
            .replace(/^##\s+(.+)$/gm, '<div class="text-sm font-extrabold text-slate-900 mt-3 mb-1">$1</div>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong class="font-bold text-slate-900">$1</strong>')
            .replace(/(^|[^*])\*([^*\n]+)\*(?!\*)/g, '$1<em class="italic text-slate-800">$2</em>')
            .replace(/`([^`]+)`/g, '<code class="px-1.5 py-0.5 rounded bg-slate-100 text-indigo-700 font-mono text-[11px]">$1</code>')
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" class="text-[#0170b9] hover:underline font-semibold inline-flex items-center gap-0.5">$1 <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i></a>')
            .replace(/^(?:\*|\u2022|-)\s+/gm, '<span class="text-orange-600 font-bold">&bull;</span> ');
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

            return `
                <div class="space-y-3">
                    <!-- User Bubble -->
                    <div class="flex justify-end">
                        <div class="rounded-2xl rounded-br-sm bg-slate-900 text-white px-4 py-2.5 text-xs sm:text-sm max-w-[85%] shadow-xs leading-relaxed">
                            ${escHtml(m.prompt_text)}
                        </div>
                    </div>

                    <!-- AI Co-Pilot Card -->
                    ${m._pending ? '' : `<div class="flex items-start gap-3">
                        <div class="w-7 h-7 rounded-xl bg-orange-100 text-orange-700 flex items-center justify-center shrink-0 mt-1">
                            <i class="fa-solid fa-robot text-xs"></i>
                        </div>
                        <div class="flex-1 min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs space-y-3">
                            ${warnHtml}
                            <div class="text-xs sm:text-sm text-slate-700 leading-relaxed whitespace-pre-line">${formatSafeMarkdown(m.summary || m.summary_text || '')}</div>
                            ${widgetsHtml}
                            ${diffHtml}
                            ${hitlBtns}
                            ${suggHtml}
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-1.5 border-t border-slate-100 text-[10px] text-slate-400">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    ${showStatusPill ? statusBadgeHtml(m.status) : ''}
                                    <span class="uppercase font-semibold">${metaLine}</span>
                                </div>
                                ${m.run_id ? `<button type="button" onclick="aiInspectLog('${escHtml(m.run_id)}')" class="font-semibold text-slate-400 hover:text-orange-600 cursor-pointer" title="Lihat Audit JSON"><i class="fa-solid fa-code"></i> Audit</button>` : ''}
                            </div>
                        </div>
                    </div>`}
                </div>
            `;
        }).join('');

        msgsEl.querySelectorAll('.ai-inline-sugg').forEach((btn) => {
            btn.addEventListener('click', () => aiSendText(btn.getAttribute('data-prompt') || ''));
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

    function syncResultToChat(data, promptText) {
        if (data.config) state.config = data.config;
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
        };
        const idx = state.messages.findIndex((x) => (x.run_id && x.run_id === data.run_id) || x._pending);
        if (idx >= 0) state.messages[idx] = msgObj;
        else state.messages.push(msgObj);
        renderChatThread();
        renderConfigUI();
        updateHitlIndicator();
        window.aiRenderHistorySidebar();
        if (!document.getElementById('aiGovernanceDrawer').classList.contains('hidden')) {
            window.aiRenderDrawerLogs();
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
            btn.classList.toggle('border-orange-300', shouldOpen);
            btn.classList.toggle('bg-orange-50', shouldOpen);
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
        document.getElementById('cfgModel').value = cfg.model_name || 'gemini-3-flash-preview';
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
            if (!mEl.value || mEl.value.includes('llama') || mEl.value.includes('gpt') || mEl.value.includes('2.5')) mEl.value = 'gemini-3-flash-preview';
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
        updateHitlIndicator();
        window.aiRenderHistorySidebar();
        try {
            const { data } = await callApi('snapshot', 'GET');
            if (data.success) {
                if (data.config) state.config = data.config;
                if (data.logs) state.logs = data.logs;
                if (data.sessions) state.sessions = data.sessions;
                if (Array.isArray(data.session_messages) && data.session_messages.length > 0) {
                    state.messages = mapLogRowsToMessages(data.session_messages);
                }
                renderConfigUI();
                updateHitlIndicator();
                window.aiRenderHistorySidebar();
                renderChatThread();
            }
        } catch (e) {}
    })();
})();
</script>
