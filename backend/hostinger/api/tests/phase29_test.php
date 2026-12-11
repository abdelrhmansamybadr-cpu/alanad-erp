<?php
// Suite 29: the choice of AI that reads order PDFs (off / Ollama on our own machine / Gemini / Claude), as in the Wasool app.
// Uses the real Ollama on this machine when it answers at 127.0.0.1:11434 (the model in OLLAMA_MODEL, default llama3.1:latest);
// without it those checks are skipped, never faked. The suite leaves the reader OFF, so the other suites read by text as before.
//   php hostinger/api/tests/phase29_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$rev = $mk('ar', $role('order_reviewer'));
$tomName = "Fin Tomato $u";
$model = getenv('OLLAMA_MODEL') ?: 'llama3.1:latest';
$pdfOf = function (array $rows) { $t = ''; $y = 760; foreach ($rows as $r) { $t .= "BT /F1 11 Tf 40 $y Td (" . addcslashes($r, '()\\') . ") Tj ET\n"; $y -= 18; }
    return "%PDF-1.4\n1 0 obj << /Length " . strlen($t) . " >>\nstream\n$t\nendstream\nendobj\n%%EOF"; };
$upload = fn($pdf) => http('POST', '/inbound-orders/upload', ['file_base64' => base64_encode($pdf), 'file_name' => 'po.pdf'], $rev);

echo "\n== the settings\n";
http('PUT', '/intake-setup/ai', ['provider' => 'off'], $admin);
$s = http('GET', '/intake-setup', null, $admin)['json']['ai'];
check('off: the reader is off and not ready', $s['provider'] === 'off' && $s['ready'] === false, json_encode($s));
check('only the admin chooses the AI (403 for the reviewer)', http('PUT', '/intake-setup/ai', ['provider' => 'ollama'], $rev)['status'] === 403);
check('only the admin runs the test (403)', http('PUT', '/intake-setup/ai-test', [], $rev)['status'] === 403);
check('an unknown provider is refused (422)', http('PUT', '/intake-setup/ai', ['provider' => 'chatbot'], $admin)['status'] === 422);
check('a bad address is refused (422)', http('PUT', '/intake-setup/ai', ['provider' => 'ollama', 'url' => 'javascript:alert(1)'], $admin)['status'] === 422);
check('a bad model name is refused (422)', http('PUT', '/intake-setup/ai', ['model' => 'x; rm -rf /'], $admin)['status'] === 422);
$g = http('PUT', '/intake-setup/ai', ['provider' => 'gemini', 'model' => 'llama3.1:latest', 'gemini_key' => 'AIzaTestKey_' . str_repeat('x', 27)], $admin)['json']['ai'];
check('Gemini: the key is stored and never shown back; an Ollama model name is replaced by the Gemini default', $g['gemini_key_set'] === true && $g['ready'] === true && $g['model'] === 'gemini-3.1-flash-lite' && !str_contains(json_encode($g), 'AIzaTestKey'), json_encode($g));
check('the key sits encrypted in company_secrets, not in the settings', (int)$pdo->query("SELECT COUNT(*) FROM settings WHERE setting_value LIKE '%AIzaTestKey%'")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM company_secrets WHERE secret_key = 'gemini_api_key' AND value_enc NOT LIKE '%AIzaTestKey%'")->fetchColumn() >= 1);

echo "\n== Ollama unreachable: the order still comes in, read by text\n";
http('PUT', '/intake-setup/ai', ['provider' => 'ollama', 'url' => 'http://127.0.0.1:9', 'model' => $model, 'timeout' => 30, 'ollama_token' => ''], $admin);
$t = http('PUT', '/intake-setup/ai-test', [], $admin)['json'];
check('the test says clearly that the AI cannot be reached', $t['ok'] === false && str_contains($t['message'], 'could not be reached'), json_encode($t));
$o = $upload($pdfOf(["$tomName 12 box 85"]));
check('the order is created anyway, read by text, with the reason shown', $o['status'] === 201 && $o['json']['extraction'] === 'text' && str_contains($o['json']['extraction_note'], 'AI reader failed') && count($o['json']['lines']) === 1, json_encode([$o['json']['extraction'] ?? null, $o['json']['extraction_note'] ?? null]));

$live = @file_get_contents('http://127.0.0.1:11434/api/tags', false, stream_context_create(['http' => ['timeout' => 3]]));
$has = $live && str_contains($live, '"' . $model . '"');
echo "\n== the real local model ($model): " . ($has ? 'found' : 'NOT running here, checks skipped') . "\n";
if ($has) {
    http('PUT', '/intake-setup/ai', ['url' => getenv('OLLAMA_URL') ?: 'http://127.0.0.1:11434', 'ollama_token' => getenv('OLLAMA_TOKEN') ?: '', 'timeout' => 300], $admin);   // OLLAMA_URL / OLLAMA_TOKEN: through the gate (backend/local-ai)
    $t = http('PUT', '/intake-setup/ai-test', [], $admin)['json'];
    check('the test button: the local model answers correctly', $t['ok'] === true, json_encode($t));
    $o = $upload($pdfOf(["PURCHASE ORDER  PO-77$u", "Customer: Chain Market", "Order date: 2026-12-10   Delivery: 2026-12-14",
        "Item                    Qty   Unit        Price", "$tomName             12    box 10 kg   85.00", "Cucumber             5     bag          30.00", "Total 1170.00  VAT 15%"]));
    $j = $o['json'] ?? [];
    $tl = array_values(array_filter($j['lines'] ?? [], fn($l) => (int)($l['item_id'] ?? 0) === (int)$tom));
    check('read by the AI: extraction is ai and the note names the model', $o['status'] === 201 && $j['extraction'] === 'ai' && str_contains($j['extraction_note'], $model), json_encode([$j['extraction'] ?? null, $j['extraction_note'] ?? null, $j['error'] ?? null]));
    check('the tomato line: 12 boxes at 85, matched to our item', $tl && (float)$tl[0]['qty'] == 12 && (float)$tl[0]['customer_price'] == 85, json_encode($j['lines'] ?? null));
    check('the totals and VAT are not taken as products', count($j['lines'] ?? []) === 2, json_encode(array_column($j['lines'] ?? [], 'raw_name')));
    check('the reference and the delivery date are read', ($j['customer_ref'] ?? '') === "PO-77$u" && ($j['delivery_date'] ?? '') === '2026-12-14', json_encode([$j['customer_ref'] ?? null, $j['delivery_date'] ?? null]));
    $sc = $upload("%PDF-1.4\n1 0 obj << /Length 9 >>\nstream\nq 1 0 0 1\nendstream\nendobj\n%%EOF");
    check('a scanned PDF (no text): the local model is not asked, the note says to type the lines or use Gemini', $sc['status'] === 201 && $sc['json']['extraction'] === 'none' && str_contains($sc['json']['extraction_note'], 'Gemini'), json_encode($sc['json']['extraction_note'] ?? null));
}

http('PUT', '/intake-setup/ai', ['provider' => 'off'], $admin);
check('left off at the end', http('GET', '/intake-setup', null, $admin)['json']['ai']['provider'] === 'off');
finish();
