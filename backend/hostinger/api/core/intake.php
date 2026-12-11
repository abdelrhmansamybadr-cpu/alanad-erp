<?php
// ─── Alanad ERP — client orders that arrive by e-mail / upload (tests/phase26_test.php) ───
//   read (core/order_reader.php) → this page: customer, each line in units and kg, the customer's own shelf price, our contract price,
//   the expected buying price (core/pricing.php) and the most we may pay for our margin → the reviewer corrects and confirms →
//   a client order is made, Finance and the store head are told → the store head checks stock and sends the shortage (+ extra for stock,
//   with a reason) to purchasing (core/sourcing.php); Finance is told again with the expected cost.
require_once __DIR__ . '/client_orders.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/sourcing.php';

const IX_UNITS = ['kg' => ['kg', 'kgs', 'kilo', 'kilogram', 'كيلو', 'كيلوجرام', 'كجم', 'كغ', 'كيلوغرام'], 'box' => ['box', 'boxes', 'صندوق', 'صناديق', 'بوكس'],
    'carton' => ['carton', 'ctn', 'cartons', 'كرتون', 'كراتين', 'كرتونة'], 'bag' => ['bag', 'bags', 'sack', 'كيس', 'أكياس', 'اكياس', 'شوال'],
    'piece' => ['piece', 'pcs', 'pc', 'unit', 'each', 'حبة', 'حبه', 'قطعة', 'عدد'], 'bunch' => ['bunch', 'ربطة', 'حزمة'], 'tray' => ['tray', 'طبق', 'صينية'], 'pack' => ['pack', 'packet', 'عبوة', 'باكيت']];

function ix_text(mixed $v, int $max): ?string { $v = trim((string)($v ?? '')); return $v === '' ? null : mb_substr($v, 0, $max); }
function ix_unit(mixed $raw): string {
    $r = mb_strtolower(trim((string)$raw));
    foreach (IX_UNITS as $k => $words) foreach ($words as $w) if ($r === $w || ($r !== '' && mb_strpos($r, $w) !== false)) return $k;
    return $r === '' ? 'kg' : mb_substr($r, 0, 20);
}
function ix_norm(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = str_replace(['أ', 'إ', 'آ', 'ة', 'ى', 'ـ'], ['ا', 'ا', 'ا', 'ه', 'ي', ''], $s);
    return preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $s));
}
/** our item for the customer's wording: a learned alias first, then the item names (Arabic and English) */
function ix_match_item(int $cid, ?int $customerId, string $raw): ?int {
    $n = ix_norm($raw);
    if ($n === '') return null;
    $q = db()->prepare('SELECT item_id, customer_id, alias FROM intake_aliases WHERE company_id = ? AND (customer_id = ? OR customer_id IS NULL) ORDER BY customer_id IS NULL'); $q->execute([$cid, $customerId]);
    foreach ($q->fetchAll() as $a) if (ix_norm($a['alias']) === $n) return (int)$a['item_id'];
    $q = db()->prepare('SELECT id, name, name_ar, code FROM items WHERE company_id = ? AND is_active = 1'); $q->execute([$cid]);
    $best = null; $bestLen = 0;
    foreach ($q->fetchAll() as $it) {
        foreach ([$it['name'], $it['name_ar'], $it['code']] as $cand) {
            $c = ix_norm((string)$cand);
            if ($c === '') continue;
            if ($c === $n) return (int)$it['id'];
            if ((mb_strpos($n, $c) !== false || mb_strpos($c, $n) !== false) && mb_strlen($c) > $bestLen) { $best = (int)$it['id']; $bestLen = mb_strlen($c); }
        }
    }
    return $best;
}
/** kg in one unit: the most specific rule wins (this customer + item, this customer, this item, everyone), boxes fall back to the default box */
function ix_kg_per_unit(int $cid, ?int $customerId, ?int $itemId, string $unit): ?float {
    if ($unit === 'kg') return 1.0;
    $q = db()->prepare('SELECT kg_per_unit FROM intake_unit_weights WHERE company_id = ? AND unit = ? AND (customer_id <=> ? OR customer_id IS NULL) AND (item_id <=> ? OR item_id IS NULL)
                        ORDER BY customer_id IS NULL, item_id IS NULL LIMIT 1');
    $q->execute([$cid, $unit, $customerId, $itemId]);
    $v = $q->fetchColumn();
    if ($v !== false) return (float)$v;
    if (in_array($unit, ['box', 'carton'], true)) {
        $p = $customerId ? ix_profile($cid, $customerId) : null;
        return (float)($p['default_box_kg'] ?? wf_setting($cid, 'intake.default_box_kg', '10'));
    }
    return null;
}
function ix_profile(int $cid, int $customerId): ?array {
    $q = db()->prepare('SELECT * FROM intake_profiles WHERE company_id = ? AND customer_id = ?'); $q->execute([$cid, $customerId]);
    return $q->fetch() ?: null;
}
function ix_margin(int $cid, ?int $customerId): float {
    $p = $customerId ? ix_profile($cid, $customerId) : null;
    return (float)($p['target_margin_pct'] ?? wf_setting($cid, 'sales.target_margin_pct', '20'));
}
/** the customer behind a sender address: an exact address, or an @domain, in the customers' order profiles */
function ix_customer_by_sender(int $cid, string $from): ?int {
    if (!preg_match('/[A-Z0-9._%+-]+@([A-Z0-9.-]+)/i', $from, $m)) return null;
    $addr = mb_strtolower($m[0]); $dom = '@' . mb_strtolower($m[1]);
    $q = db()->prepare('SELECT customer_id, sender_emails FROM intake_profiles WHERE company_id = ? AND is_active = 1'); $q->execute([$cid]);
    foreach ($q->fetchAll() as $p) foreach (preg_split('/[\s,;]+/', mb_strtolower((string)$p['sender_emails'])) as $e) if ($e !== '' && ($e === $addr || $e === $dom)) return (int)$p['customer_id'];
    return null;
}
/** our contract selling price per kg to this customer (their own price first, the highest grade price as a safe figure) */
function ix_sell_price(int $cid, ?int $customerId, int $itemId): ?float {
    $q = db()->prepare('SELECT MAX(price_per_kg) FROM sales_prices WHERE company_id = ? AND item_id = ? AND is_active = 1 AND valid_from <= CURDATE() AND customer_id <=> ?');
    foreach ($customerId ? [$customerId, null] : [null] as $who) { $q->execute([$cid, $itemId, $who]); $v = $q->fetchColumn(); if ($v !== null && $v !== false) return round((float)$v, 4); }
    return null;
}
/** fills in units, kg, prices and the price ceiling of one line */
function ix_price_line(int $cid, ?int $customerId, array $l, float $margin, string $date): array {
    $unit = ix_unit($l['unit'] ?? 'kg');
    $itemId = !empty($l['item_id']) ? (int)$l['item_id'] : ix_match_item($cid, $customerId, (string)($l['raw_name'] ?? ''));
    $kpu = isset($l['kg_per_unit']) && is_numeric($l['kg_per_unit']) && (float)$l['kg_per_unit'] > 0 ? (float)$l['kg_per_unit'] : (ix_kg_per_unit($cid, $customerId, $itemId, $unit) ?? 1.0);
    $qty = max(0.0, (float)($l['qty'] ?? 0));
    $per = ($l['customer_price_per'] ?? 'unit') === 'kg' ? 'kg' : 'unit';
    $cp = isset($l['customer_price']) && is_numeric($l['customer_price']) && (float)$l['customer_price'] > 0 ? round((float)$l['customer_price'], 4) : null;
    $cpKg = $cp === null ? null : ($per === 'kg' ? $cp : round($cp / max($kpu, 0.001), 4));
    $sell = $itemId ? ix_sell_price($cid, $customerId, $itemId) : null;
    $basis = $sell ?? $cpKg;                                      // what the kilogram brings in
    return ['raw_name' => mb_substr((string)($l['raw_name'] ?? ''), 0, 255), 'item_id' => $itemId, 'qty' => round($qty, 3), 'unit' => $unit, 'kg_per_unit' => round($kpu, 3), 'qty_kg' => round($qty * $kpu, 3),
            'customer_price' => $cp, 'customer_price_per' => $per, 'sell_price_per_kg' => $sell, 'expected_buy_per_kg' => $itemId ? pr_expected_price($cid, $itemId, $date) : null,
            'max_buy_per_kg' => $basis === null ? null : round($basis * (1 - $margin / 100), 4), 'confidence' => isset($l['confidence']) && is_numeric($l['confidence']) ? round((float)$l['confidence'], 2) : null,
            'note' => ix_text($l['note'] ?? null, 500)];
}
function ix_save_lines(int $cid, int $id, ?int $customerId, array $lines, float $margin, string $date): void {
    db()->prepare('DELETE FROM inbound_order_lines WHERE inbound_id = ?')->execute([$id]);
    $ins = db()->prepare('INSERT INTO inbound_order_lines (inbound_id, line_no, raw_name, item_id, qty, unit, kg_per_unit, qty_kg, customer_price, customer_price_per, sell_price_per_kg, expected_buy_per_kg, max_buy_per_kg, confidence, note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach (array_values($lines) as $i => $l) {
        if (!is_array($l)) error_response('Invalid line', 422);
        $p = ix_price_line($cid, $customerId, $l, $margin, $date);
        if ($p['raw_name'] === '' && !$p['item_id']) continue;
        $ins->execute([$id, $i + 1, $p['raw_name'] ?: '—', $p['item_id'], $p['qty'], $p['unit'], $p['kg_per_unit'], $p['qty_kg'], $p['customer_price'], $p['customer_price_per'], $p['sell_price_per_kg'], $p['expected_buy_per_kg'], $p['max_buy_per_kg'], $p['confidence'], $p['note']]);
    }
}

/** a new order from what was read (e-mail, upload) or typed */
function ix_create(int $cid, ?int $userId, array $meta, array $parsed): int {
    $customerId = !empty($meta['customer_id']) ? (int)$meta['customer_id'] : (!empty($meta['email_from']) ? ix_customer_by_sender($cid, $meta['email_from']) : null);
    if (!$customerId && !empty($parsed['customer_name'])) { $c = db()->prepare('SELECT id FROM customers WHERE company_id = ? AND name = ?'); $c->execute([$cid, trim($parsed['customer_name'])]); $customerId = ($x = $c->fetchColumn()) ? (int)$x : null; }
    $margin = ix_margin($cid, $customerId);
    $date = !empty($parsed['delivery_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $parsed['delivery_date']) ? $parsed['delivery_date'] : date('Y-m-d');
    $od = !empty($parsed['order_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $parsed['order_date']) ? $parsed['order_date'] : null;
    db()->beginTransaction();
    try {
        $number = crud_next_number('IO', 'inbound_orders', $cid);
        db()->prepare('INSERT INTO inbound_orders (company_id, number, source, customer_id, email_from, email_subject, email_message_id, email_body, received_at, file_name, file_data, extraction, extraction_note, customer_ref, order_date, delivery_date, target_margin_pct, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $meta['source'], $customerId, ix_text($meta['email_from'] ?? null, 255), ix_text($meta['email_subject'] ?? null, 500), ix_text($meta['message_id'] ?? null, 255),
                       ix_text($meta['email_body'] ?? null, 20000), $meta['received_at'] ?? date('Y-m-d H:i:s'), ix_text($meta['file_name'] ?? null, 255), $meta['file_data'] ?? null,
                       $meta['extraction'] ?? 'manual', ix_text($meta['extraction_note'] ?? null, 1000), ix_text($parsed['customer_ref'] ?? null, 100), $od, $date, $margin, $userId]);
        $id = (int)db()->lastInsertId();
        ix_save_lines($cid, $id, $customerId, (array)($parsed['lines'] ?? []), $margin, $date);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    $c = $customerId ? db()->query('SELECT name FROM customers WHERE id = ' . $customerId)->fetchColumn() : null;
    nt_to_permission($cid, 'inbound-orders', 'approve', 'order_in', "New order $number" . ($c ? " from $c" : ''), 'A client order arrived and waits for review.', ['inbound_id' => $id], (int)$userId);
    return $id;
}

function ix_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM inbound_orders WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    return $r;
}
/** the review page; $money = may see prices, ceilings and margins (the reviewer, Finance, the heads) */
function ix_detail(int $cid, int $id, bool $money = true): array {
    $r = ix_row($cid, $id);
    $r['has_file'] = $r['file_data'] !== null; unset($r['file_data']);
    $r['target_margin_pct'] = $r['target_margin_pct'] !== null ? (float)$r['target_margin_pct'] : null;
    $c = $r['customer_id'] ? db()->query('SELECT name FROM customers WHERE id = ' . (int)$r['customer_id'])->fetchColumn() : null;
    $r['customer_name'] = $c ?: null;
    $q = db()->prepare('SELECT l.*, i.name AS item_name, i.name_ar AS item_name_ar FROM inbound_order_lines l LEFT JOIN items i ON i.id = l.item_id WHERE l.inbound_id = ? ORDER BY l.line_no, l.id'); $q->execute([$id]);
    $rev = 0.0; $cost = 0.0; $known = true; $lines = [];
    foreach ($q->fetchAll() as $l) {
        foreach (['qty', 'kg_per_unit', 'qty_kg', 'customer_price', 'sell_price_per_kg', 'expected_buy_per_kg', 'max_buy_per_kg', 'confidence'] as $f) $l[$f] = $l[$f] !== null ? (float)$l[$f] : null;
        $basis = $l['sell_price_per_kg'] ?? ($l['customer_price'] !== null ? ($l['customer_price_per'] === 'kg' ? $l['customer_price'] : $l['customer_price'] / max($l['kg_per_unit'], 0.001)) : null);
        $l['revenue'] = $basis !== null ? round($l['qty_kg'] * $basis, 2) : null;
        $l['expected_cost'] = $l['expected_buy_per_kg'] !== null ? round($l['qty_kg'] * $l['expected_buy_per_kg'], 2) : null;
        $l['expected_margin_pct'] = $l['revenue'] && $l['expected_cost'] !== null ? round(($l['revenue'] - $l['expected_cost']) / $l['revenue'] * 100, 1) : null;
        $l['below_margin'] = $l['expected_margin_pct'] !== null && $r['target_margin_pct'] !== null && $l['expected_margin_pct'] < $r['target_margin_pct'];
        if ($l['revenue'] === null || $l['expected_cost'] === null) $known = false; else { $rev += $l['revenue']; $cost += $l['expected_cost']; }
        if (!$money) foreach (['customer_price', 'sell_price_per_kg', 'max_buy_per_kg', 'revenue', 'expected_cost', 'expected_margin_pct', 'below_margin'] as $f) unset($l[$f]);
        $lines[] = $l;
    }
    $r['lines'] = $lines;
    $r['total_kg'] = round(array_sum(array_column($lines, 'qty_kg')), 3);
    if ($money) $r['totals'] = ['revenue' => round($rev, 2), 'expected_cost' => round($cost, 2), 'expected_profit' => round($rev - $cost, 2), 'expected_margin_pct' => $rev > 0 ? round(($rev - $cost) / $rev * 100, 1) : null, 'complete' => $known];
    $r['unmatched_lines'] = count(array_filter($lines, fn($l) => !$l['item_id']));
    if ($r['client_order_id']) { $r['client_order'] = co_detail($cid, (int)$r['client_order_id']); }
    if ($r['sourcing_list_id']) { $n = db()->query('SELECT number FROM sourcing_lists WHERE id = ' . (int)$r['sourcing_list_id'])->fetchColumn(); $r['sourcing_number'] = $n ?: null; }
    return $r;
}
function ix_update(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = ix_row($cid, $id);
    if ($r['status'] !== 'New') error_response('Only an order that is not confirmed yet can be changed', 409);
    $customerId = array_key_exists('customer_id', $b) ? ($b['customer_id'] ? (int)$b['customer_id'] : null) : ($r['customer_id'] !== null ? (int)$r['customer_id'] : null);
    if ($customerId) { $c = db()->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ?'); $c->execute([$customerId, $cid]); if (!$c->fetchColumn()) error_response('Customer not found', 422); }
    $margin = isset($b['target_margin_pct']) && $b['target_margin_pct'] !== '' ? (float)$b['target_margin_pct'] : ($customerId !== ($r['customer_id'] !== null ? (int)$r['customer_id'] : null) ? ix_margin($cid, $customerId) : (float)$r['target_margin_pct']);
    if ($margin < 0 || $margin >= 100) error_response('The margin must be between 0 and 99 %', 422);
    $date = !empty($b['delivery_date']) ? fin_date($b['delivery_date'], 'delivery_date') : ($r['delivery_date'] ?? date('Y-m-d'));
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE inbound_orders SET customer_id = ?, customer_ref = ?, order_date = ?, delivery_date = ?, target_margin_pct = ? WHERE id = ?')
            ->execute([$customerId, array_key_exists('customer_ref', $b) ? ix_text($b['customer_ref'], 100) : $r['customer_ref'], !empty($b['order_date']) ? fin_date($b['order_date'], 'order_date') : $r['order_date'], $date, $margin, $id]);
        if (isset($b['lines'])) {
            ix_save_lines($cid, $id, $customerId, (array)$b['lines'], $margin, $date);
            // learn: what the reviewer matched by hand is remembered for this customer's next orders
            foreach ((array)$b['lines'] as $l) if (!empty($l['item_id']) && !empty($l['raw_name']) && ix_match_item($cid, $customerId, (string)$l['raw_name']) !== (int)$l['item_id'])
                db()->prepare('INSERT INTO intake_aliases (company_id, customer_id, alias, item_id) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE item_id = VALUES(item_id)')->execute([$cid, $customerId, mb_substr(trim($l['raw_name']), 0, 255), (int)$l['item_id']]);
        }
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return ix_detail($cid, $id);
}
/** the reviewer confirms: a client order is made, Finance and the store head are told */
function ix_confirm(array $u, int $id): array {
    $cid = (int)$u['company_id'];
    $r = ix_detail($cid, $id);
    if ($r['status'] !== 'New') error_response('This order is already ' . $r['status'], 409);
    if ((int)$r['finance_hold']) error_response('Finance has stopped this order: ' . $r['finance_hold_reason'], 409);
    if (!$r['customer_id']) error_response('Choose the customer first', 422);
    if (!$r['lines']) error_response('The order has no lines', 422);
    foreach ($r['lines'] as $l) {
        if (!$l['item_id']) error_response('Line ' . $l['line_no'] . ' (' . $l['raw_name'] . '): choose which of our items it is', 422);
        if ($l['qty_kg'] <= 0) error_response('Line ' . $l['line_no'] . ' (' . $l['raw_name'] . '): the quantity is missing', 422);
    }
    $kg = []; foreach ($r['lines'] as $l) $kg[$l['item_id']] = ($kg[$l['item_id']] ?? 0) + $l['qty_kg'];
    $co = co_create($u, ['customer_id' => $r['customer_id'], 'channel' => 'email', 'due_date' => $r['delivery_date'],
        'notes' => 'From ' . $r['number'] . ($r['customer_ref'] ? ' (customer PO ' . $r['customer_ref'] . ')' : ''), 'lines' => array_map(fn($i, $q) => ['item_id' => $i, 'qty_kg' => round($q, 3)], array_keys($kg), $kg)]);
    db()->prepare("UPDATE inbound_orders SET status = 'Confirmed', confirmed_by = ?, confirmed_at = NOW(), client_order_id = ?, store_status = 'Waiting' WHERE id = ?")->execute([$u['user_id'], $co['id'], $id]);
    $t = $r['totals'] ?? [];
    $body = $r['customer_name'] . ' · ' . number_format($r['total_kg'], 0) . ' kg · ' . count($r['lines']) . ' items' . ($t && $t['complete'] ? ' · expected revenue ' . number_format($t['revenue'], 2) . ' SAR, margin ' . $t['expected_margin_pct'] . '%' : '') . ($r['delivery_date'] ? ' · deliver ' . $r['delivery_date'] : '');
    nt_to_permission($cid, 'inbound-orders', 'finance', 'order_confirmed', 'New order list ' . $r['number'] . ' confirmed', $body, ['inbound_id' => $id], (int)$u['user_id']);
    nt_to_permission($cid, 'inbound-orders', 'store', 'order_store', 'Check stock for ' . $r['number'], $body . '. Check what is in stock and send the shortage to purchasing.', ['inbound_id' => $id], (int)$u['user_id']);
    return ix_detail($cid, $id);
}
function ix_reject(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = ix_row($cid, $id);
    if ($r['status'] !== 'New') error_response('This order is already ' . $r['status'], 409);
    $why = ix_text($b['reason'] ?? null, 500);
    if ($why === null) error_response('Write why the order is not accepted', 422);
    db()->prepare("UPDATE inbound_orders SET status = 'Rejected', reject_reason = ? WHERE id = ?")->execute([$why, $id]);
    return ix_detail($cid, $id);
}

// ─── the store head ───────────────────────────────────────────

/** what is free in stock for each item of the order, and the shortage */
function ix_store_check(int $cid, int $id): array {
    $r = ix_row($cid, $id);
    if (!$r['client_order_id']) error_response('Confirm the order first', 409);
    return co_check($cid, (int)$r['client_order_id']);
}
/** the store head's answer: covered (stock is reserved) or the shortage + extra for stock goes to purchasing */
function ix_store_send(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = ix_detail($cid, $id);
    if ($r['status'] !== 'Confirmed') error_response('Confirm the order first', 409);
    if ($r['store_status'] !== 'Waiting') error_response('The store has already answered for this order', 409);
    if ((int)$r['finance_hold']) error_response('Finance has stopped this order: ' . $r['finance_hold_reason'], 409);
    $chk = co_check($cid, (int)$r['client_order_id']);
    $short = []; foreach ($chk['lines'] as $l) if ($l['shortage_kg'] > 0.0005) $short[(int)$l['item_id']] = ($short[(int)$l['item_id']] ?? 0) + $l['shortage_kg'];
    $extras = [];
    foreach ((array)($b['extras'] ?? []) as $e) {
        $kg = (float)($e['extra_kg'] ?? 0);
        if ($kg <= 0) continue;
        if (ix_text($e['reason'] ?? null, 500) === null) error_response('Write why extra stock is needed for each extra line', 422);
        $it = db()->prepare('SELECT 1 FROM items WHERE id = ? AND company_id = ?'); $it->execute([(int)($e['item_id'] ?? 0), $cid]);
        if (!$it->fetchColumn()) error_response('Item not found', 422);
        $extras[(int)$e['item_id']] = ['kg' => round($kg, 3), 'reason' => ix_text($e['reason'], 500)];
    }
    $note = ix_text($b['note'] ?? null, 1000);
    if (!$short && !$extras) {                                       // everything is in the cold rooms: hold it for this order
        co_reserve($u, (int)$r['client_order_id']);
        db()->prepare("UPDATE inbound_orders SET store_status = 'Covered', store_by = ?, store_at = NOW(), store_note = ? WHERE id = ?")->execute([$u['user_id'], $note, $id]);
        nt_to_permission($cid, 'inbound-orders', 'finance', 'order_covered', $r['number'] . ': all in stock', 'The store reserved the whole order from stock.', ['inbound_id' => $id], (int)$u['user_id']);
        return ix_detail($cid, $id);
    }
    $sell = []; foreach ($r['lines'] as $l) if ($l['item_id']) $sell[$l['item_id']] = $l['sell_price_per_kg'] ?? null;
    $max = []; foreach ($r['lines'] as $l) if ($l['item_id']) $max[$l['item_id']] = $l['max_buy_per_kg'] ?? null;
    $lines = [];
    foreach (array_unique(array_merge(array_keys($short), array_keys($extras))) as $item) {
        $lines[] = ['item_id' => $item, 'need_kg' => round($short[$item] ?? 0, 3), 'stock_extra_kg' => $extras[$item]['kg'] ?? 0, 'extra_reason' => $extras[$item]['reason'] ?? null,
                    'sell_price_per_kg' => $sell[$item] ?? null, 'max_price_per_kg' => $max[$item] ?? null];
    }
    $list = sr_create_list($u, ['inbound_order_id' => $id, 'client_order_id' => (int)$r['client_order_id'], 'customer_name' => $r['customer_name'], 'needed_by' => $r['delivery_date'], 'store_note' => $note, 'lines' => $lines]);
    if ($chk['lines'] && array_filter($chk['lines'], fn($l) => $l['free_kg'] > 0.0005)) co_reserve($u, (int)$r['client_order_id']);   // hold what is there
    db()->prepare("UPDATE inbound_orders SET store_status = 'Sent', store_by = ?, store_at = NOW(), store_note = ?, sourcing_list_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $list['id'], $id]);
    $why = $extras ? ' Extra for stock: ' . implode('; ', array_map(fn($i, $e) => $e['kg'] . ' kg (' . $e['reason'] . ')', array_keys($extras), $extras)) . '.' : '';
    nt_to_permission($cid, 'inbound-orders', 'finance', 'purchase_list', 'Purchase list ' . $list['number'] . ' for ' . $r['number'],
        'The store sent ' . count($lines) . ' items to purchasing, expected cost ' . number_format($list['totals']['expected_cost'], 2) . ' SAR.' . $why, ['inbound_id' => $id, 'sourcing_list_id' => $list['id']], (int)$u['user_id']);
    return ix_detail($cid, $id);
}

// ─── set-up: profiles, unit weights ───────────────────────────
function ix_setup(int $cid): array {
    $p = db()->prepare('SELECT p.*, c.name AS customer_name FROM intake_profiles p JOIN customers c ON c.id = p.customer_id WHERE p.company_id = ? ORDER BY c.name'); $p->execute([$cid]);
    $w = db()->prepare('SELECT w.*, c.name AS customer_name, i.name AS item_name FROM intake_unit_weights w LEFT JOIN customers c ON c.id = w.customer_id LEFT JOIN items i ON i.id = w.item_id WHERE w.company_id = ? ORDER BY w.customer_id IS NOT NULL, c.name, w.unit'); $w->execute([$cid]);
    $a = db()->prepare('SELECT a.*, c.name AS customer_name, i.name AS item_name FROM intake_aliases a LEFT JOIN customers c ON c.id = a.customer_id JOIN items i ON i.id = a.item_id WHERE a.company_id = ? ORDER BY a.alias LIMIT 500'); $a->execute([$cid]);
    return ['profiles' => $p->fetchAll(), 'unit_weights' => array_map(function ($x) { $x['kg_per_unit'] = (float)$x['kg_per_unit']; return $x; }, $w->fetchAll()), 'aliases' => $a->fetchAll(),
            'mailbox' => ['host' => wf_setting($cid, 'intake.mail_host', ''), 'port' => (int)wf_setting($cid, 'intake.mail_port', '993'), 'user' => wf_setting($cid, 'intake.mail_user', ''), 'folder' => wf_setting($cid, 'intake.mail_folder', 'INBOX'), 'password_set' => sc_is_set($cid, 'mail_password')],
            'ai' => ['model' => wf_setting($cid, 'ai.model', 'claude-opus-4-7'), 'key_set' => sc_is_set($cid, 'anthropic_api_key'), 'sdk_installed' => or_sdk_available()]];
}
function ix_save_profile(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $c = db()->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ?'); $c->execute([(int)($b['customer_id'] ?? 0), $cid]);
    if (!$c->fetchColumn()) error_response('Customer not found', 422);
    $m = isset($b['target_margin_pct']) && $b['target_margin_pct'] !== '' ? (float)$b['target_margin_pct'] : null;
    if ($m !== null && ($m < 0 || $m >= 100)) error_response('The margin must be between 0 and 99 %', 422);
    $box = isset($b['default_box_kg']) && $b['default_box_kg'] !== '' ? (float)$b['default_box_kg'] : null;
    $grade = isset($b['contract_grade']) && $b['contract_grade'] !== '' ? strtoupper((string)$b['contract_grade']) : null;
    if ($grade !== null && !in_array($grade, ['A', 'B', 'C'], true)) error_response('contract_grade must be A (high), B (second) or C (low)', 422);
    if ($box !== null && $box <= 0) error_response('The box weight must be above zero', 422);
    db()->prepare('INSERT INTO intake_profiles (company_id, customer_id, sender_emails, target_margin_pct, default_box_kg, contract_grade, contract_ref, contract_notes, is_active) VALUES (?,?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE sender_emails = VALUES(sender_emails), target_margin_pct = VALUES(target_margin_pct), default_box_kg = VALUES(default_box_kg), contract_grade = VALUES(contract_grade), contract_ref = VALUES(contract_ref), contract_notes = VALUES(contract_notes), is_active = VALUES(is_active)')
        ->execute([$cid, (int)$b['customer_id'], ix_text($b['sender_emails'] ?? null, 2000), $m, $box, $grade, ix_text($b['contract_ref'] ?? null, 100), ix_text($b['contract_notes'] ?? null, 4000), isset($b['is_active']) && !$b['is_active'] ? 0 : 1]);
    return ix_setup($cid);
}
function ix_save_weight(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $unit = ix_unit($b['unit'] ?? '');
    if ($unit === 'kg') error_response('A kilogram is always 1 kg', 422);
    $kg = (float)($b['kg_per_unit'] ?? 0);
    if ($kg <= 0 || $kg > 1000) error_response('kg_per_unit must be above 0', 422);
    $cust = !empty($b['customer_id']) ? (int)$b['customer_id'] : null; $item = !empty($b['item_id']) ? (int)$b['item_id'] : null;
    db()->prepare('DELETE FROM intake_unit_weights WHERE company_id = ? AND customer_id <=> ? AND item_id <=> ? AND unit = ?')->execute([$cid, $cust, $item, $unit]);
    db()->prepare('INSERT INTO intake_unit_weights (company_id, customer_id, item_id, unit, kg_per_unit) VALUES (?,?,?,?,?)')->execute([$cid, $cust, $item, $unit, round($kg, 3)]);
    return ix_setup($cid);
}
