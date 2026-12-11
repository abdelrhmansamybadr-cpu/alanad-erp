<?php
// ─── Alanad ERP — the gate in front of the local AI (Ollama) on our own machine ───
// The live server reaches this machine through a tunnel; Ollama itself has no password, so the tunnel points HERE, not at Ollama.
// Only two calls pass, and only with the secret token ("Authorization: Bearer <token>", the token saved in Order set-up):
//   POST /api/chat   (reading an order)      GET /api/tags   (which models exist)
// Run:  php -S 127.0.0.1:11500 ollama_gate.php      (start_local_ai.cmd does it, and the tunnel)
// The token lives in gate.token next to this file (made on first start, never committed).
$tokFile = __DIR__ . '/gate.token';
if (!is_file($tokFile)) file_put_contents($tokFile, bin2hex(random_bytes(24)));
$token = trim((string)file_get_contents($tokFile));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
header('Content-Type: application/json');
$deny = function (int $code, string $msg) { http_response_code($code); echo json_encode(['error' => $msg]); exit; };

$given = preg_match('/^Bearer\s+(\S+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) ? $m[1] : '';
if ($token === '' || !hash_equals($token, $given)) { error_log('[gate] refused ' . $method . ' ' . $path . ' from ' . ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '?')); $deny(401, 'unauthorized'); }
$allowed = ($method === 'POST' && $path === '/api/chat') || ($method === 'GET' && $path === '/api/tags');
if (!$allowed) $deny(404, 'not found');

$body = null;
if ($method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
    if (strlen((string)$raw) > 2 * 1024 * 1024) $deny(413, 'too large');
    $j = json_decode((string)$raw, true);
    if (!is_array($j) || empty($j['model'])) $deny(422, 'bad request');
    $j['stream'] = false;                                   // one answer, never a stream
    unset($j['keep_alive']);
    $body = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
$ch = curl_init('http://127.0.0.1:11434' . $path);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 5]);
if ($body !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
$out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
if ($out === false) $deny(502, 'the local AI is not running');
http_response_code($code ?: 502);
echo $out;
