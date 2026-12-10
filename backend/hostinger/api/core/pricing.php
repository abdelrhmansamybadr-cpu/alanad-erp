<?php
// ─── Alanad ERP — expected buying prices and the weekly pricing meeting (tests/phase27_test.php) ───
//   expected price of an item on a day: the price decided at the meeting for that week; else the average of what we really paid in the
//   last 28 days (market purchases, purchase orders, buyers' recorded buys); else the item's standard buying rate.
//   The meeting: buyers enter, per item, the price they expect next week from what they see in the markets; the system lays out the
//   history (last weeks paid, lowest / highest, trend) next to the estimates and suggests a price; the purchasing head decides.
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/finance.php';

/** the first day of the price week that holds $date (purchasing.week_starts, 0 = Sunday) */
function pr_week_start(int $cid, string $date): string {
    $ws = (int)wf_setting($cid, 'purchasing.week_starts', '0');
    $dow = (int)date('w', strtotime($date));
    return date('Y-m-d', strtotime($date . ' -' . (($dow - $ws + 7) % 7) . ' days'));
}
/** everything we really paid per kg for an item between two dates: [[date, price, kg, source]] */
function pr_paid(int $cid, int $itemId, string $from, string $to): array {
    $out = [];
    $q = db()->prepare("SELECT DATE(COALESCE(p.approved_at, p.created_at)) AS d, l.offer_price AS price, l.qty_kg AS kg FROM market_purchase_lines l JOIN market_purchases p ON p.id = l.purchase_id
                        WHERE p.company_id = ? AND l.item_id = ? AND p.status IN ('Approved','Cash_Issued','Settlement_Submitted','Settled') AND DATE(COALESCE(p.approved_at, p.created_at)) BETWEEN ? AND ?");
    $q->execute([$cid, $itemId, $from, $to]);
    foreach ($q->fetchAll() as $r) $out[] = [$r['d'], (float)$r['price'], (float)$r['kg'], 'market'];
    $q = db()->prepare("SELECT po.date AS d, l.rate AS price, l.qty AS kg FROM purchase_order_lines l JOIN purchase_orders po ON po.id = l.purchase_order_id
                        WHERE po.company_id = ? AND l.item_id = ? AND po.status IN ('Approved','Received') AND po.date BETWEEN ? AND ?");
    $q->execute([$cid, $itemId, $from, $to]);
    foreach ($q->fetchAll() as $r) $out[] = [$r['d'], (float)$r['price'], (float)$r['kg'], 'order'];
    $q = db()->prepare("SELECT DATE(b.created_at) AS d, b.price_order_per_kg, b.kg_for_order, b.price_stock_per_kg, b.kg_for_stock FROM sourcing_buys b JOIN sourcing_lines l ON l.id = b.line_id
                        WHERE b.company_id = ? AND l.item_id = ? AND b.status = 'Approved' AND b.market_purchase_id IS NULL AND DATE(b.created_at) BETWEEN ? AND ?");
    $q->execute([$cid, $itemId, $from, $to]);
    foreach ($q->fetchAll() as $r) { if ((float)$r['kg_for_order'] > 0) $out[] = [$r['d'], (float)$r['price_order_per_kg'], (float)$r['kg_for_order'], 'buyer']; if ((float)$r['kg_for_stock'] > 0) $out[] = [$r['d'], (float)$r['price_stock_per_kg'], (float)$r['kg_for_stock'], 'buyer']; }
    return array_values(array_filter($out, fn($x) => $x[1] > 0));
}
function pr_wavg(array $paid): ?float {
    $kg = array_sum(array_column($paid, 2));
    return $kg > 0 ? round(array_sum(array_map(fn($x) => $x[1] * $x[2], $paid)) / $kg, 4) : null;
}
function pr_decided(int $cid, int $itemId, string $date): ?float {
    $q = db()->prepare("SELECT d.price_per_kg FROM price_decisions d JOIN price_weeks w ON w.id = d.week_id WHERE w.company_id = ? AND w.week_start = ? AND w.status = 'Decided' AND d.item_id = ?");
    $q->execute([$cid, pr_week_start($cid, $date), $itemId]);
    $v = $q->fetchColumn();
    return $v === false ? null : (float)$v;
}
function pr_expected_price(int $cid, int $itemId, string $date): ?float {
    if (($d = pr_decided($cid, $itemId, $date)) !== null) return $d;
    $avg = pr_wavg(pr_paid($cid, $itemId, date('Y-m-d', strtotime("$date -28 days")), $date));
    if ($avg !== null) return $avg;
    $q = db()->prepare('SELECT standard_buying_rate FROM items WHERE id = ? AND company_id = ?'); $q->execute([$itemId, $cid]);
    $v = $q->fetchColumn();
    return $v !== false && $v !== null && (float)$v > 0 ? round((float)$v, 4) : null;
}

// ─── the weekly meeting ───────────────────────────────────────

/** the week being priced: the one after the current week (created on first look) */
function pr_week(int $cid, ?string $weekStart = null): array {
    $ws = $weekStart ? pr_week_start($cid, $weekStart) : date('Y-m-d', strtotime(pr_week_start($cid, date('Y-m-d')) . ' +7 days'));
    db()->prepare('INSERT IGNORE INTO price_weeks (company_id, week_start) VALUES (?,?)')->execute([$cid, $ws]);
    $q = db()->prepare('SELECT * FROM price_weeks WHERE company_id = ? AND week_start = ?'); $q->execute([$cid, $ws]);
    $w = $q->fetch();
    $mday = (int)wf_setting($cid, 'purchasing.meeting_weekday', '4');
    $meet = date('Y-m-d', strtotime($ws . ' -7 days'));
    while ((int)date('w', strtotime($meet)) !== $mday) $meet = date('Y-m-d', strtotime("$meet +1 day"));
    $w['meeting_date'] = $meet;
    $w['week_end'] = date('Y-m-d', strtotime("$ws +6 days"));
    return $w;
}
function pr_estimate(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $w = pr_week($cid, $b['week_start'] ?? null);
    if ($w['status'] !== 'Open') error_response('The prices of this week are already decided', 409);
    $rows = $b['estimates'] ?? null;
    if (!is_array($rows) || !$rows) error_response('Give at least one estimate', 422);
    $it = db()->prepare('SELECT 1 FROM items WHERE id = ? AND company_id = ?');
    $up = db()->prepare('INSERT INTO price_estimates (week_id, item_id, user_id, price_per_kg, market, note) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE price_per_kg = VALUES(price_per_kg), market = VALUES(market), note = VALUES(note)');
    foreach ($rows as $e) {
        $it->execute([(int)($e['item_id'] ?? 0), $cid]);
        if (!$it->fetchColumn()) error_response('Item not found', 422);
        $p = $e['price_per_kg'] ?? null;
        if (!is_numeric($p) || (float)$p <= 0) error_response('Every estimate needs a price per kg above zero', 422);
        $up->execute([$w['id'], (int)$e['item_id'], $u['user_id'], round((float)$p, 4), mb_substr(trim((string)($e['market'] ?? '')), 0, 255) ?: null, mb_substr(trim((string)($e['note'] ?? '')), 0, 500) ?: null]);
    }
    return pr_board($u, $w['week_start']);
}
function pr_median(array $v): ?float { if (!$v) return null; sort($v); $n = count($v); return round($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2, 4); }

/** the meeting board: per item, the last 4 weeks paid, lowest / highest, trend, the estimates (all of them for the head, only his own for a buyer) and a suggestion */
function pr_board(array $u, ?string $weekStart = null): array {
    $cid = (int)$u['company_id'];
    $head = permission_allows($u['permissions'], 'price-weeks', 'approve');
    $w = pr_week($cid, $weekStart);
    $items = db()->prepare("SELECT DISTINCT i.id, i.name, i.name_ar, i.code FROM items i WHERE i.company_id = ? AND i.is_active = 1 AND (i.is_purchase_item = 1 OR EXISTS (SELECT 1 FROM price_estimates e WHERE e.week_id = ? AND e.item_id = i.id)) ORDER BY i.name");
    $items->execute([$cid, $w['id']]);
    $est = db()->prepare('SELECT e.item_id, e.user_id, u.name AS user_name, e.price_per_kg, e.market, e.note FROM price_estimates e JOIN users u ON u.id = e.user_id WHERE e.week_id = ?'); $est->execute([$w['id']]);
    $byItem = []; foreach ($est->fetchAll() as $e) { $e['price_per_kg'] = (float)$e['price_per_kg']; $byItem[(int)$e['item_id']][] = $e; }
    $dec = db()->prepare('SELECT item_id, price_per_kg, note FROM price_decisions WHERE week_id = ?'); $dec->execute([$w['id']]);
    $decided = []; foreach ($dec->fetchAll() as $d) $decided[(int)$d['item_id']] = ['price' => (float)$d['price_per_kg'], 'note' => $d['note']];
    $prevStart = date('Y-m-d', strtotime($w['week_start'] . ' -7 days'));
    $rows = [];
    foreach ($items->fetchAll() as $it) {
        $id = (int)$it['id'];
        $weeks = [];
        for ($k = 4; $k >= 1; $k--) {
            $s = date('Y-m-d', strtotime($w['week_start'] . ' -' . (7 * $k) . ' days'));
            $paid = pr_paid($cid, $id, $s, date('Y-m-d', strtotime("$s +6 days")));
            $weeks[] = ['week_start' => $s, 'avg' => pr_wavg($paid), 'kg' => round(array_sum(array_column($paid, 2)), 1), 'min' => $paid ? min(array_column($paid, 1)) : null, 'max' => $paid ? max(array_column($paid, 1)) : null];
        }
        $all = pr_paid($cid, $id, date('Y-m-d', strtotime($w['week_start'] . ' -28 days')), date('Y-m-d', strtotime($w['week_start'] . ' -1 day')));
        $avg4 = pr_wavg($all);
        $avgs = array_values(array_filter(array_column($weeks, 'avg'), fn($x) => $x !== null));
        $trend = count($avgs) >= 2 && $avgs[0] > 0 ? round((end($avgs) - $avgs[0]) / $avgs[0] * 100, 1) : null;
        $estimates = $byItem[$id] ?? [];
        $med = pr_median(array_column($estimates, 'price_per_kg'));
        $suggest = $med !== null && $avg4 !== null ? round(0.6 * $med + 0.4 * $avg4, 2) : ($med ?? $avg4);
        $q = db()->prepare("SELECT d.price_per_kg FROM price_decisions d JOIN price_weeks pw ON pw.id = d.week_id WHERE pw.company_id = ? AND pw.week_start = ? AND d.item_id = ?"); $q->execute([$cid, $prevStart, $id]);
        $last = $q->fetchColumn();
        $row = ['item_id' => $id, 'name' => $it['name'], 'name_ar' => $it['name_ar'], 'code' => $it['code'], 'weeks' => $weeks, 'avg_4_weeks' => $avg4,
                'lowest' => $all ? min(array_column($all, 1)) : null, 'highest' => $all ? max(array_column($all, 1)) : null, 'trend_pct' => $trend,
                'last_week_decided' => $last === false ? null : (float)$last, 'decided' => $decided[$id] ?? null];
        if ($head) { $row['estimates'] = $estimates; $row['estimates_median'] = $med; $row['estimates_spread'] = $estimates ? round(max(array_column($estimates, 'price_per_kg')) - min(array_column($estimates, 'price_per_kg')), 4) : null; $row['suggested'] = $suggest; }
        else $row['my_estimate'] = array_values(array_filter($estimates, fn($e) => (int)$e['user_id'] === (int)$u['user_id']))[0] ?? null;
        $rows[] = $row;
    }
    $who = db()->prepare('SELECT COUNT(DISTINCT user_id) FROM price_estimates WHERE week_id = ?'); $who->execute([$w['id']]);
    return ['week' => $w, 'is_head' => $head, 'buyers_who_estimated' => (int)$who->fetchColumn(), 'items' => $rows];
}
/** the purchasing head fixes next week's expected prices; they become the expected price on new orders and purchase lists */
function pr_decide(array $u, array $b): array {
    fin_need($u, 'price-weeks', 'approve');
    $cid = (int)$u['company_id'];
    $w = pr_week($cid, $b['week_start'] ?? null);
    if ($w['status'] === 'Decided' && empty($b['reopen'])) error_response('Already decided (send reopen: true to change it)', 409);
    $rows = $b['prices'] ?? null;
    if (!is_array($rows) || !$rows) error_response('Give at least one price', 422);
    db()->beginTransaction();
    try {
        $it = db()->prepare('SELECT 1 FROM items WHERE id = ? AND company_id = ?');
        $up = db()->prepare('INSERT INTO price_decisions (week_id, item_id, price_per_kg, note) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE price_per_kg = VALUES(price_per_kg), note = VALUES(note)');
        foreach ($rows as $r) {
            $it->execute([(int)($r['item_id'] ?? 0), $cid]);
            if (!$it->fetchColumn()) error_response('Item not found', 422);
            if (!is_numeric($r['price_per_kg'] ?? null) || (float)$r['price_per_kg'] <= 0) error_response('Every decided price must be above zero', 422);
            $up->execute([$w['id'], (int)$r['item_id'], round((float)$r['price_per_kg'], 4), mb_substr(trim((string)($r['note'] ?? '')), 0, 500) ?: null]);
        }
        db()->prepare("UPDATE price_weeks SET status = 'Decided', decided_by = ?, decided_at = NOW(), note = ? WHERE id = ?")->execute([$u['user_id'], mb_substr(trim((string)($b['note'] ?? '')), 0, 1000) ?: null, $w['id']]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    nt_to_permission($cid, 'sourcing', 'buy', 'prices', 'Prices for the week of ' . $w['week_start'] . ' are decided', count($rows) . ' expected prices are set for next week.', ['week_start' => $w['week_start']], (int)$u['user_id']);
    return pr_board($u, $w['week_start']);
}
