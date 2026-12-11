<?php
// ─── Alanad ERP — which AI reads the order PDFs (chosen in Order set-up, the same way as in the Wasool app) ───
//   off       : no AI; PDFs that carry text are guessed line by line (core/order_reader.php)
//   ollama    : a free model running on our own machine (Ollama). The server reaches it at ai.url; when that machine is
//               behind a tunnel, the tunnel's token is sent as "Authorization: Bearer". Ollama reads TEXT, so a PDF is
//               sent as its text; a scanned PDF (no text inside) cannot be read this way.
//   gemini    : Google's hosted model with a free tier; it reads the PDF itself, scanned ones included.
//   anthropic : Claude, through the official PHP SDK (needs the library in api/vendor and a key).
// The keys live encrypted in company_secrets (sc_set / sc_get) and are never sent back to the browser.
require_once __DIR__ . '/notify.php';

const AI_PROVIDERS = ['off', 'ollama', 'gemini', 'anthropic'];
const AI_DEFAULT_MODEL = ['ollama' => 'llama3.1:latest', 'gemini' => 'gemini-3.1-flash-lite', 'anthropic' => 'claude-opus-4-7'];

function ai_config(int $cid): array {
    $p = wf_setting($cid, 'ai.provider', '');
    if (!in_array($p, AI_PROVIDERS, true)) $p = sc_is_set($cid, 'anthropic_api_key') ? 'anthropic' : 'off';   // set-ups made before the choice existed
    $model = trim((string)wf_setting($cid, 'ai.model', ''));
    $fits = ['ollama' => fn($m) => $m !== '' && !preg_match('/^(claude|gemini|gemma-\d)/i', $m),           // a model name left over from another provider is ignored
             'gemini' => fn($m) => (bool)preg_match('/^(gemini|gemma)/i', $m), 'anthropic' => fn($m) => (bool)preg_match('/^claude/i', $m), 'off' => fn($m) => true];
    if ($p !== 'off' && !$fits[$p]($model)) $model = AI_DEFAULT_MODEL[$p];
    return ['provider' => $p, 'model' => $model, 'url' => rtrim((string)wf_setting($cid, 'ai.url', 'http://127.0.0.1:11434'), '/'),
            'timeout' => max(30, min(600, (int)wf_setting($cid, 'ai.timeout', '240')))];
}

/** what the set-up page shows: never a key, only whether one is stored */
function ai_admin_view(int $cid): array {
    $c = ai_config($cid);
    return ['provider' => $c['provider'], 'model' => $c['model'], 'url' => $c['url'], 'timeout' => $c['timeout'],
            'key_set' => sc_is_set($cid, 'anthropic_api_key'), 'gemini_key_set' => sc_is_set($cid, 'gemini_api_key'), 'ollama_token_set' => sc_is_set($cid, 'ollama_token'),
            'sdk_installed' => function_exists('or_sdk_available') && or_sdk_available(), 'ready' => ai_ready($cid)];
}
function ai_ready(int $cid): bool {
    $c = ai_config($cid);
    return match ($c['provider']) {
        'ollama' => $c['url'] !== '', 'gemini' => sc_is_set($cid, 'gemini_api_key'),
        'anthropic' => sc_is_set($cid, 'anthropic_api_key') && function_exists('or_sdk_available') && or_sdk_available(), default => false,
    };
}

/** saves what the admin changed; a setting row that does not exist yet is created */
function ai_admin_save(int $cid, int $userId, array $b): void {
    $put = function (string $k, string $v) use ($cid) {
        db()->prepare("INSERT INTO settings (company_id, setting_key, setting_value, value_type, group_name) VALUES (?,?,?,'string','sales') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
            ->execute([$cid, $k, $v]);
    };
    if (isset($b['provider'])) { if (!in_array($b['provider'], AI_PROVIDERS, true)) error_response('Choose off, ollama, gemini or anthropic', 422); $put('ai.provider', $b['provider']); }
    if (isset($b['url']) && trim((string)$b['url']) !== '') {
        $u = rtrim(trim((string)$b['url']), '/');
        if (!preg_match('~^https?://[\w.\-]+(:\d{1,5})?(/[\w.\-/]*)?$~', $u)) error_response('The model address must look like https://name.example.com or http://127.0.0.1:11434', 422);
        $put('ai.url', mb_substr($u, 0, 200));
    }
    if (isset($b['model']) && trim((string)$b['model']) !== '') { $m = trim((string)$b['model']); if (!preg_match('/^[\w.\-:\/]{2,80}$/', $m)) error_response('That model name is not valid', 422); $put('ai.model', $m); }
    if (isset($b['timeout']) && $b['timeout'] !== '') $put('ai.timeout', (string)max(30, min(600, (int)$b['timeout'])));
    if (!empty($b['api_key'])) { if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', trim($b['api_key']))) error_response('That does not look like an Anthropic API key (sk-ant-…)', 422); sc_set($cid, 'anthropic_api_key', trim($b['api_key']), $userId); }
    if (!empty($b['gemini_key'])) { if (!preg_match('/^[A-Za-z0-9_\-]{30,60}$/', trim($b['gemini_key']))) error_response('That does not look like a Google AI Studio key', 422); sc_set($cid, 'gemini_api_key', trim($b['gemini_key']), $userId); }
    if (isset($b['ollama_token'])) sc_set($cid, 'ollama_token', trim((string)$b['ollama_token']), $userId);   // empty = no token
}

/** one HTTP POST with JSON; the hosted providers answer 429 / 503 when busy, so wait and try again a few times */
function ai_post(string $url, array $headers, array $body, int $timeout, bool $retry = true): array {
    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    for ($i = 0; ; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($raw === false) throw new RuntimeException('The AI could not be reached: ' . $err);
        if ($retry && in_array($code, [429, 503, 529], true) && $i < 3) { sleep(min(20, 3 * 2 ** $i)); continue; }
        $d = json_decode((string)$raw, true);
        if ($code >= 400) throw new RuntimeException("The AI answered $code: " . mb_substr(is_array($d) ? json_encode($d['error'] ?? $d, JSON_UNESCAPED_UNICODE) : (string)$raw, 0, 300));
        if (!is_array($d)) throw new RuntimeException('The AI answer was not JSON');
        return $d;
    }
}

/** Ollama: the PDF's text in, the order as JSON out (Ollama holds the answer to the JSON schema) */
function ai_ollama(int $cid, array $c, string $system, string $text, ?array $schema): string {
    $tok = sc_get($cid, 'ollama_token');
    $d = ai_post($c['url'] . '/api/chat', $tok ? ['Authorization: Bearer ' . $tok] : [], [
        'model' => $c['model'], 'stream' => false, 'format' => $schema ?? 'json',
        'options' => ['temperature' => 0, 'num_ctx' => 16384],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $text]],
    ], $c['timeout'], false);
    return (string)($d['message']['content'] ?? '');
}

/** Gemini: reads the PDF itself (inline, base64); falls back to the default model when the saved one was retired */
function ai_gemini(int $cid, array $c, string $system, ?string $pdf, string $text): string {
    $key = sc_get($cid, 'gemini_api_key');
    if (!$key) throw new RuntimeException('No Gemini key is set');
    $parts = [];
    if ($pdf !== null) $parts[] = ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode($pdf)]];
    $parts[] = ['text' => $text];
    $body = ['systemInstruction' => ['parts' => [['text' => $system]]], 'contents' => [['role' => 'user', 'parts' => $parts]],
             'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'application/json']];
    $send = fn($m) => ai_post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($m) . ':generateContent', ['x-goog-api-key: ' . $key], $body, $c['timeout']);
    try { $d = $send($c['model']); }
    catch (RuntimeException $e) {
        if ($c['model'] === AI_DEFAULT_MODEL['gemini'] || !str_contains($e->getMessage(), 'answered 404')) throw $e;
        $d = $send(AI_DEFAULT_MODEL['gemini']);
    }
    $out = ''; foreach ($d['candidates'][0]['content']['parts'] ?? [] as $p) $out .= $p['text'] ?? '';
    return $out;
}

/** the first JSON object in a model's answer (small local models sometimes wrap it in prose or ``` fences) */
function ai_json(string $s): ?array {
    $d = json_decode($s, true); if (is_array($d)) return $d;
    if (preg_match('/\{.*\}/s', $s, $m)) { $d = json_decode($m[0], true); if (is_array($d)) return $d; }
    return null;
}

/** "Test" button: a tiny question, to prove the address, key and model work before a real order arrives */
function ai_test(int $cid): array {
    $c = ai_config($cid); $t = microtime(true);
    try {
        $ask = 'Return ONLY this JSON: {"ok": true}';
        $ans = match ($c['provider']) {
            'ollama' => ai_ollama($cid, $c, 'You answer with JSON only.', $ask, null),
            'gemini' => ai_gemini($cid, $c, 'You answer with JSON only.', null, $ask),
            'anthropic' => ai_ready($cid) ? '{"ok": true}' : throw new RuntimeException('Set the Anthropic key and install the library first'),
            default => throw new RuntimeException('Choose a provider first'),
        };
        $ok = (ai_json($ans)['ok'] ?? null) === true;
        return ['ok' => $ok, 'provider' => $c['provider'], 'model' => $c['model'], 'seconds' => round(microtime(true) - $t, 1), 'message' => $ok ? 'The AI answered correctly' : 'The AI answered, but not as asked: ' . mb_substr($ans, 0, 200)];
    } catch (Throwable $e) {
        return ['ok' => false, 'provider' => $c['provider'], 'model' => $c['model'], 'seconds' => round(microtime(true) - $t, 1), 'message' => mb_substr($e->getMessage(), 0, 400)];
    }
}
