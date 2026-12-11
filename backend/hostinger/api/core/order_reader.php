<?php
// ─── Alanad ERP — reading a client's purchase-order PDF ───
//   1) The AI chosen in Order set-up (core/ai_providers.php): a local Ollama model, Gemini, or Claude (official Anthropic PHP SDK
//      in api/vendor). It returns the lines in a fixed JSON shape.
//   2) Without it: the text of the PDF (when the PDF carries text) with a line-by-line guess, marked low confidence.
//   Either way nothing is used before a person reviews it on the order page.
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/ai_providers.php';

function or_sdk_available(): bool {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (is_file($autoload)) require_once $autoload;
    return class_exists('Anthropic\\Client');
}

const OR_SYSTEM = <<<TXT
You read purchase orders that supermarket and restaurant chains send to a Saudi fresh fruit and vegetable supplier. The orders may be in Arabic, English or both.
Return every ordered product line exactly as the customer wrote it. Rules:
- raw_name: the product name as written (keep the original language and wording, include size or variety words).
- qty: the ordered quantity as a number. unit: the unit as written (box, carton, bag, kg, piece, bunch, tray, pack; Arabic words such as صندوق، كرتون، كيس، كيلو، حبة، ربطة are fine).
- kg_per_unit: only if the document states the weight of one unit (for example "box 10 kg", "كيس 5 كيلو"); otherwise null.
- customer_price: the price the customer shows for the product (their shelf / selling price or the agreed unit price) as a number, without currency; null if none. customer_price_per: "kg" if that price is per kilogram, otherwise "unit".
- confidence: 0 to 1, how sure you are of this line (lower it for blurred, cut or ambiguous text).
- note: anything on the line the reviewer must see (grade, origin, packing instruction). Never invent lines, quantities or prices. Ignore totals, taxes and signatures.
Also return customer_name (the ordering company), customer_ref (their PO / order number), order_date and delivery_date as YYYY-MM-DD when shown (null otherwise), and a short summary of anything unusual.
TXT;

function or_schema(): array {
    $line = ['type' => 'object', 'additionalProperties' => false, 'required' => ['raw_name', 'qty', 'unit', 'kg_per_unit', 'customer_price', 'customer_price_per', 'confidence', 'note'],
        'properties' => ['raw_name' => ['type' => 'string'], 'qty' => ['type' => 'number'], 'unit' => ['type' => 'string'], 'kg_per_unit' => ['type' => ['number', 'null']],
                         'customer_price' => ['type' => ['number', 'null']], 'customer_price_per' => ['type' => 'string', 'enum' => ['unit', 'kg']], 'confidence' => ['type' => 'number'], 'note' => ['type' => ['string', 'null']]]];
    return ['type' => 'object', 'additionalProperties' => false, 'required' => ['customer_name', 'customer_ref', 'order_date', 'delivery_date', 'summary', 'lines'],
        'properties' => ['customer_name' => ['type' => ['string', 'null']], 'customer_ref' => ['type' => ['string', 'null']], 'order_date' => ['type' => ['string', 'null']],
                         'delivery_date' => ['type' => ['string', 'null']], 'summary' => ['type' => ['string', 'null']], 'lines' => ['type' => 'array', 'items' => $line]]];
}

/** ['method' => ai|text|none, 'note' => …, 'data' => parsed order or null]; the AI is the one chosen in Order set-up (core/ai_providers.php) */
function or_read(int $cid, ?string $pdf, string $emailText = ''): array {
    $c = ai_config($cid); $fail = null;
    $pdfText = $pdf !== null ? or_pdf_text($pdf) : '';
    if ($pdf !== null && ai_ready($cid)) {
        if ($c['provider'] === 'ollama' && trim($pdfText) === '') $fail = 'This PDF is a scanned picture and the local model reads text only: enter the lines, or use Gemini. ';
        else try {
            $d = match ($c['provider']) {
                'anthropic' => or_read_ai($cid, (string)sc_get($cid, 'anthropic_api_key'), $pdf, $emailText),
                'gemini' => ai_json(ai_gemini($cid, $c, OR_SYSTEM . OR_SHAPE, $pdf, 'Read this purchase order.' . ($emailText !== '' ? "\nThe e-mail that came with it:\n" . mb_substr($emailText, 0, 4000) : ''))),
                'ollama' => ai_json(ai_ollama($cid, $c, OR_SYSTEM, "The text of the purchase order PDF:\n<<<\n" . mb_substr($pdfText, 0, 40000) . "\n>>>" . ($emailText !== '' ? "\nThe e-mail that came with it:\n" . mb_substr($emailText, 0, 4000) : ''), or_schema())),
            };
            if (!is_array($d)) throw new RuntimeException('The AI returned no readable order');
            return ['method' => 'ai', 'note' => 'Read by ' . $c['provider'] . ' (' . $c['model'] . '): check the lines.', 'data' => or_clean($d)];
        } catch (Throwable $e) { error_log('[alanad-api] order AI read failed: ' . get_class($e) . ': ' . $e->getMessage()); $fail = 'The AI reader failed (' . mb_substr($e->getMessage(), 0, 160) . '): read by text instead. '; }
    }
    $why = $fail ?? ($pdf === null ? '' : ($c['provider'] === 'off' ? 'No AI reader is chosen: read by text only. ' : 'The AI reader is not ready (key, address or library missing): read by text only. '));
    $text = trim($pdfText . "\n" . $emailText);
    if ($text === '') return ['method' => 'none', 'note' => $why . 'No text could be read: enter the lines from the PDF.', 'data' => null];
    return ['method' => 'text', 'note' => $why . 'Lines were guessed from the text: check every line.', 'data' => ['lines' => or_guess_lines($cid, $text), 'customer_ref' => null, 'order_date' => null, 'delivery_date' => null, 'customer_name' => null]];
}

/** the shape asked from providers that do not take a JSON schema */
const OR_SHAPE = "\nAnswer with ONLY one JSON object: {\"customer_name\": string|null, \"customer_ref\": string|null, \"order_date\": \"YYYY-MM-DD\"|null, \"delivery_date\": \"YYYY-MM-DD\"|null, \"summary\": string|null, \"lines\": [{\"raw_name\": string, \"qty\": number, \"unit\": string, \"kg_per_unit\": number|null, \"customer_price\": number|null, \"customer_price_per\": \"unit\"|\"kg\", \"confidence\": number, \"note\": string|null}]}";

/** whatever a model said, turned into values the order page can safely take (numbers as numbers, nothing invented) */
function or_clean(array $d): array {
    $num = fn($v) => is_numeric($v) ? (float)$v : (is_string($v) && is_numeric($x = str_replace([',', ' '], ['.', ''], $v)) ? (float)$x : null);
    $str = fn($v, $n) => is_scalar($v) && trim((string)$v) !== '' ? mb_substr(trim((string)$v), 0, $n) : null;
    $date = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    $lines = [];
    foreach ((array)($d['lines'] ?? []) as $l) {
        if (!is_array($l) || !($name = $str($l['raw_name'] ?? null, 255)) || ($q = $num($l['qty'] ?? null)) === null || $q <= 0) continue;
        $conf = $num($l['confidence'] ?? null);
        $lines[] = ['raw_name' => $name, 'qty' => $q, 'unit' => $str($l['unit'] ?? null, 30) ?? 'kg', 'kg_per_unit' => ($k = $num($l['kg_per_unit'] ?? null)) && $k > 0 ? $k : null,
                    'customer_price' => ($p = $num($l['customer_price'] ?? null)) !== null && $p >= 0 ? $p : null, 'customer_price_per' => ($l['customer_price_per'] ?? '') === 'kg' ? 'kg' : 'unit',
                    'confidence' => $conf === null ? 0.5 : max(0, min(1, $conf)), 'note' => $str($l['note'] ?? null, 500)];
    }
    return ['customer_name' => $str($d['customer_name'] ?? null, 255), 'customer_ref' => $str($d['customer_ref'] ?? null, 100), 'order_date' => $date($d['order_date'] ?? null),
            'delivery_date' => $date($d['delivery_date'] ?? null), 'summary' => $str($d['summary'] ?? null, 500), 'lines' => $lines];
}

function or_read_ai(int $cid, string $key, string $pdf, string $emailText): array {
    $client = new \Anthropic\Client(apiKey: $key);
    $message = $client->messages->create(
        model: ai_config($cid)['model'],
        maxTokens: 16000,
        thinking: ['type' => 'adaptive'],
        system: [['type' => 'text', 'text' => OR_SYSTEM, 'cacheControl' => ['type' => 'ephemeral']]],
        messages: [['role' => 'user', 'content' => [
            ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($pdf)]],
            ['type' => 'text', 'text' => 'Read this purchase order.' . ($emailText !== '' ? "\nThe e-mail that came with it:\n" . mb_substr($emailText, 0, 4000) : '')],
        ]]],
        outputConfig: ['format' => ['type' => 'json_schema', 'schema' => or_schema()]],
    );
    foreach ($message->content as $block) if ($block->type === 'text') { $d = json_decode($block->text, true); if (is_array($d)) return $d; }
    throw new RuntimeException('The AI returned no readable order');
}

/** the text of a PDF that carries text (Flate-compressed or plain content streams; Tj / TJ operators) */
function or_pdf_text(string $pdf): string {
    $out = '';
    if (!preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m)) return '';
    foreach ($m[1] as $s) {
        $d = @gzuncompress($s); if ($d === false) $d = @gzinflate(substr($s, 2)); if ($d === false) $d = $s;
        if (!preg_match('/\b(Tj|TJ)\b/', $d)) continue;
        foreach (preg_split('/\bET\b/', $d) as $blk) {
            $line = '';
            if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)\s*Tj|\[(.*?)\]\s*TJ/s', $blk, $t)) foreach ($t[0] as $tok) {
                if (preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\)/s', $tok, $p)) foreach ($p[1] as $piece) $line .= stripcslashes($piece);
            }
            if (trim($line) !== '') $out .= trim($line) . "\n";
        }
    }
    return mb_convert_encoding($out, 'UTF-8', 'UTF-8');
}
/** a line that names one of our items (or a learned alias) and holds a number becomes a guessed order line */
function or_guess_lines(int $cid, string $text): array {
    $names = [];
    $q = db()->prepare('SELECT name, name_ar FROM items WHERE company_id = ? AND is_active = 1'); $q->execute([$cid]);
    foreach ($q->fetchAll() as $i) foreach ([$i['name'], $i['name_ar']] as $n) if ($n) $names[] = $n;
    $q = db()->prepare('SELECT alias FROM intake_aliases WHERE company_id = ?'); $q->execute([$cid]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $a) $names[] = $a;
    $out = [];
    foreach (preg_split('/\r?\n/', $text) as $row) {
        $hit = null; foreach ($names as $n) if (mb_stripos($row, $n) !== false && (!$hit || mb_strlen($n) > mb_strlen($hit))) $hit = $n;
        if (!$hit) continue;
        $rest = str_ireplace($hit, ' ', $row);                         // numbers that belong to the product name are not quantities
        if (!preg_match_all('/\d+(?:[.,]\d+)?/', $rest, $nums)) continue;
        $vals = array_map(fn($x) => (float)str_replace(',', '.', $x), $nums[0]);
        $unit = 'kg'; foreach (IX_UNITS_GUESS as $k => $ws) foreach ($ws as $w) if (mb_stripos($row, $w) !== false) { $unit = $k; break 2; }
        $out[] = ['raw_name' => $hit, 'qty' => $vals[0], 'unit' => $unit, 'kg_per_unit' => null, 'customer_price' => count($vals) > 1 ? end($vals) : null, 'customer_price_per' => 'unit', 'confidence' => 0.3, 'note' => mb_substr(trim($row), 0, 200)];
    }
    return $out;
}
const IX_UNITS_GUESS = ['box' => ['box', 'صندوق'], 'carton' => ['carton', 'ctn', 'كرتون'], 'bag' => ['bag', 'كيس'], 'piece' => ['pcs', 'piece', 'حبة'], 'kg' => ['kg', 'كيلو', 'كجم']];
