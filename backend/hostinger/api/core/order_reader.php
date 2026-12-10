<?php
// ─── Alanad ERP — reading a client's purchase-order PDF ───
//   1) Claude (official Anthropic PHP SDK in api/vendor, key stored encrypted per company): understands any layout, Arabic or English,
//      and returns the lines in a fixed JSON shape.
//   2) Without it: the text of the PDF (when the PDF carries text) with a line-by-line guess, marked low confidence.
//   Either way nothing is used before a person reviews it on the order page.
require_once __DIR__ . '/notify.php';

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

/** ['method' => ai|text|none, 'note' => …, 'data' => parsed order or null] */
function or_read(int $cid, ?string $pdf, string $emailText = ''): array {
    $key = sc_get($cid, 'anthropic_api_key');
    if ($pdf !== null && $key && or_sdk_available()) {
        try { return ['method' => 'ai', 'note' => null, 'data' => or_read_ai($cid, $key, $pdf, $emailText)]; }
        catch (Throwable $e) { error_log('[alanad-api] order AI read failed: ' . get_class($e) . ': ' . $e->getMessage()); $fail = 'The AI reader failed (' . get_class($e) . '): read by text instead. '; }
    }
    $why = $fail ?? ($pdf === null ? '' : (!$key ? 'No AI key is set: read by text only. ' : (!or_sdk_available() ? 'The AI library is not installed on the server: read by text only. ' : '')));
    $text = trim(($pdf !== null ? or_pdf_text($pdf) : '') . "\n" . $emailText);
    if ($text === '') return ['method' => 'none', 'note' => $why . 'No text could be read: enter the lines from the PDF.', 'data' => null];
    return ['method' => 'text', 'note' => $why . 'Lines were guessed from the text: check every line.', 'data' => ['lines' => or_guess_lines($cid, $text), 'customer_ref' => null, 'order_date' => null, 'delivery_date' => null, 'customer_name' => null]];
}

function or_read_ai(int $cid, string $key, string $pdf, string $emailText): array {
    $client = new \Anthropic\Client(apiKey: $key);
    $message = $client->messages->create(
        model: wf_setting($cid, 'ai.model', 'claude-opus-4-7'),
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
