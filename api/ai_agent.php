<?php
/**
 * Conclusion Intermodal Dry Port (CIDP)
 * Autonomous AI Agent Orchestrator REST Controller
 *
 * Endpoints:
 *  GET  ?action=snapshot      -> Live Sense Radar, masked Brain Config, Audit Logs & Tool Catalog
 *  GET  ?action=logs          -> Recent ai_agent_logs
 *  POST action=prompt         -> Execute natural-language prompt (Sense -> Plan -> Act/HITL -> Audit)
 *  POST action=watchdog       -> 1-Click Autonomous Scan & Fix across terminal anomalies
 *  POST action=approve        -> Approve & execute pending HITL plan
 *  POST action=reject         -> Reject pending HITL plan cleanly (no DB mutation)
 *  POST action=save_config    -> Save Brain (Gemini/OpenAI/Ollama/Offline) & Guardrail settings
 *  POST action=test_llm       -> Verify configured LLM endpoint/key connectivity
 *
 * File: api/ai_agent.php
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/ai_agent_helper.php';

global $pdo;
ensure_ai_agent_schema($pdo);

function ai_api_out(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$body = $raw ? (@json_decode($raw, true) ?: []) : [];
$in = array_merge($_GET, $_POST, is_array($body) ? $body : []);
$action = strtolower(trim((string)($in['action'] ?? ($_SERVER['REQUEST_METHOD'] === 'GET' ? 'snapshot' : ''))));
$operator = trim((string)($_SESSION['nama'] ?? $_SESSION['username'] ?? $in['operator_name'] ?? 'Control Tower'));
if ($operator === '') {
    $operator = 'Control Tower';
}

try {
    if ($action === 'snapshot') {
        $sessKey = trim((string)($in['session_key'] ?? ''));
        $decls = array_map(static fn($d) => [
            'name' => $d['name'],
            'description' => $d['description'],
        ], ai_agent_tool_declarations());

        ai_api_out([
            'success' => true,
            'sense' => ai_agent_sense_snapshot($pdo),
            'config' => ai_agent_get_config($pdo, true),
            'logs' => ai_agent_list_logs($pdo, 30),
            'sessions' => ai_agent_list_sessions($pdo, 35),
            'session_messages' => $sessKey !== '' ? ai_agent_list_logs($pdo, 50, $sessKey) : [],
            'tools' => $decls,
        ]);
    }

    if ($action === 'sessions') {
        $lim = (int)($in['limit'] ?? 40);
        ai_api_out([
            'success' => true,
            'sessions' => ai_agent_list_sessions($pdo, $lim),
        ]);
    }

    if ($action === 'session_messages') {
        $sessKey = trim((string)($in['session_key'] ?? ''));
        if ($sessKey === '') {
            ai_api_out(['success' => false, 'message' => 'Parameter session_key wajib diisi.'], 422);
        }
        ai_api_out([
            'success' => true,
            'session_key' => $sessKey,
            'messages' => ai_agent_list_logs($pdo, 60, $sessKey),
        ]);
    }

    if ($action === 'logs') {
        $lim = (int)($in['limit'] ?? 30);
        $sessKey = trim((string)($in['session_key'] ?? ''));
        ai_api_out([
            'success' => true,
            'logs' => ai_agent_list_logs($pdo, $lim, $sessKey !== '' ? $sessKey : null),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ai_api_out(['success' => false, 'message' => 'Metode POST wajib digunakan untuk aksi mutasi atau eksekusi prompt.'], 405);
    }

    if ($action === 'prompt') {
        $prompt = trim((string)($in['prompt'] ?? ''));
        $sessionKey = trim((string)($in['session_key'] ?? 'default'));
        if ($prompt === '') {
            ai_api_out(['success' => false, 'message' => 'Masukkan prompt perintah atau pertanyaan untuk AI Agent.'], 422);
        }
        $res = ai_agent_run_prompt($pdo, $prompt, $operator, $sessionKey);
        $res['config'] = ai_agent_get_config($pdo, true);
        $res['logs'] = ai_agent_list_logs($pdo, 30);
        $res['sessions'] = ai_agent_list_sessions($pdo, 35);
        ai_api_out($res, !empty($res['success']) ? 200 : 400);
    }

    if ($action === 'watchdog') {
        $sessionKey = trim((string)($in['session_key'] ?? 'default'));
        $res = ai_agent_run_watchdog($pdo, $operator, $sessionKey);
        $res['config'] = ai_agent_get_config($pdo, true);
        $res['logs'] = ai_agent_list_logs($pdo, 30);
        $res['sessions'] = ai_agent_list_sessions($pdo, 35);
        ai_api_out($res);
    }

    if ($action === 'approve') {
        $runId = trim((string)($in['run_id'] ?? ''));
        if ($runId === '') {
            ai_api_out(['success' => false, 'message' => 'Parameter run_id wajib diisi.'], 422);
        }
        $res = ai_agent_approve_run($pdo, $runId, $operator);
        $res['logs'] = ai_agent_list_logs($pdo, 30);
        $res['sessions'] = ai_agent_list_sessions($pdo, 35);
        ai_api_out($res, !empty($res['success']) ? 200 : 404);
    }

    if ($action === 'reject') {
        $runId = trim((string)($in['run_id'] ?? ''));
        $reason = trim((string)($in['reason'] ?? 'Dibatalkan oleh operator Control Tower'));
        if ($runId === '') {
            ai_api_out(['success' => false, 'message' => 'Parameter run_id wajib diisi.'], 422);
        }
        $res = ai_agent_reject_run($pdo, $runId, $operator, $reason);
        $res['logs'] = ai_agent_list_logs($pdo, 30);
        $res['sessions'] = ai_agent_list_sessions($pdo, 35);
        ai_api_out($res, !empty($res['success']) ? 200 : 404);
    }

    if ($action === 'save_config') {
        $saved = ai_agent_save_config($pdo, $in);
        ai_api_out([
            'success' => true,
            'message' => "Konfigurasi AI Agent diperbarui (Brain: {$saved['provider']}, Guardrail: {$saved['guardrail_policy']}).",
            'config' => $saved,
        ]);
    }

    if ($action === 'test_llm') {
        $cfg = ai_agent_get_config($pdo, false);
        if (!empty($in['provider'])) $cfg['provider'] = trim((string)$in['provider']);
        if (!empty($in['model_name'])) $cfg['model_name'] = trim((string)$in['model_name']);
        if (isset($in['endpoint_url'])) $cfg['endpoint_url'] = trim((string)$in['endpoint_url']);
        if (!empty($in['api_key']) && !str_starts_with((string)$in['api_key'], '********')) {
            $cfg['api_key'] = trim((string)$in['api_key']);
        }
        if ($cfg['provider'] === 'offline_local') {
            ai_api_out([
                'success' => true,
                'message' => 'Mode Offline Local Hybrid Engine aktif & siap 100% tanpa koneksi internet maupun API Key.',
            ]);
        }
        $sense = ai_agent_sense_snapshot($pdo);
        $probe = ai_agent_call_llm($pdo, $cfg, 'Berikan ringkasan status terminal dalam 1 kalimat singkat tanpa mengubah data.', $sense);
        if (!empty($probe['ok'])) {
            $used = (string)($probe['model_used'] ?? $cfg['model_name']);
            $failoverNote = ($used !== '' && $used !== $cfg['model_name']) ? " [failover otomatis dari {$cfg['model_name']}]" : '';
            ai_api_out([
                'success' => true,
                'model_used' => $used,
                'message' => "Koneksi ke {$cfg['provider']} ({$used}){$failoverNote} berhasil: " . ($probe['plan_summary'] ?? 'OK'),
            ]);
        }
        ai_api_out([
            'success' => false,
            'message' => 'Uji koneksi gagal: ' . mb_substr((string)($probe['reason'] ?? 'Unknown error'), 0, 180) . ' (Local Smart Engine tetap siap sebagai fallback).',
        ], 422);
    }

    ai_api_out(['success' => false, 'message' => "Action '{$action}' tidak dikenali."], 400);
} catch (Throwable $e) {
    ai_api_out(['success' => false, 'message' => 'Kesalahan server AI Agent: ' . $e->getMessage()], 500);
}
