<?php
// ─── Alanad ERP — purchase lists for the buyers (tests/phase26_test.php) ───
//   a list per order: for each item the kg the order still needs + the extra the store asked for (with its reason), the expected price,
//   the most we may pay and our selling price (the last two never shown to a buyer).
//   The buyer records what he bought where: the order's kg at one price, stock kg at its own price. Anything above what the list asked for
//   waits for the purchasing head (approve = keep it for stock, reject = only what was asked). Every accepted buy becomes a market
//   purchase offer, so it goes through quality, Finance and the cash custody as before.
//   Profit of the list (what the customer pays for the order kg − what the order kg cost) is for the head only.
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/market.php';

function sr_text(mixed $v, int $max): ?string { $v = trim((string)($v ?? '')); return $v === '' ? null : mb_substr($v, 0, $max); }
function sr_head(array $u): bool { return permission_allows($u['permissions'], 'sourcing', 'approve'); }

function sr_create_list(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    db()->beginTransaction();
    try {
        $number = crud_next_number('PL', 'sourcing_lists', $cid);
        db()->prepare('INSERT INTO sourcing_lists (company_id, number, inbound_order_id, client_order_id, customer_name, needed_by, store_note, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $b['inbound_order_id'] ?? null, $b['client_order_id'] ?? null, $b['customer_name'] ?? null, $b['needed_by'] ?? null, $b['store_note'] ?? null, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO sourcing_lines (list_id, item_id, need_kg, stock_extra_kg, extra_reason, expected_price_per_kg, max_price_per_kg, sell_price_per_kg) VALUES (?,?,?,?,?,?,?,?)');
        $date = $b['needed_by'] ?? date('Y-m-d');
        foreach ($b['lines'] as $l) $ins->execute([$id, (int)$l['item_id'], round((float)$l['need_kg'], 3), round((float)($l['stock_extra_kg'] ?? 0), 3), $l['extra_reason'] ?? null,
                                                   pr_expected_price($cid, (int)$l['item_id'], $date), $l['max_price_per_kg'] ?? null, $l['sell_price_per_kg'] ?? null]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    $list = sr_detail($u, $id, true);
    op_list_created($cid, $id, (float)$list['totals']['expected_cost']);     // Finance approves before anybody buys (or the auto rule does)
    $list = sr_detail($u, $id, true);
    nt_to_permission($cid, 'sourcing', 'approve', 'purchase_list', "New purchase list $number", count($b['lines']) . ' items to buy' . (!empty($b['customer_name']) ? ' for ' . $b['customer_name'] : '') . (!empty($b['needed_by']) ? ', needed by ' . $b['needed_by'] : '') . '.', ['sourcing_list_id' => $id], (int)$u['user_id']);
    if (op_list_ready($list)[0]) nt_to_permission($cid, 'sourcing', 'buy', 'purchase_list', "New purchase list $number", 'New items to buy are waiting.', ['sourcing_list_id' => $id], (int)$u['user_id']);
    return $list;
}
function sr_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM sourcing_lists WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    return $r;
}
/** one list with each line's progress; $asHead adds the ceilings, selling prices and the profit */
function sr_detail(array $u, int $id, bool $asHead): array {
    $cid = (int)$u['company_id'];
    $r = sr_row($cid, $id);
    $q = db()->prepare('SELECT l.*, i.name AS item_name, i.name_ar AS item_name_ar, b.name AS buyer_name FROM sourcing_lines l JOIN items i ON i.id = l.item_id LEFT JOIN users b ON b.id = l.buyer_id WHERE l.list_id = ? ORDER BY i.name');
    $q->execute([$id]);
    $buys = db()->prepare('SELECT s.*, u.name AS buyer_name, sp.name AS supplier_name, mp.number AS mp_number, mp.status AS mp_status FROM sourcing_buys s JOIN users u ON u.id = s.buyer_id JOIN suppliers sp ON sp.id = s.supplier_id LEFT JOIN market_purchases mp ON mp.id = s.market_purchase_id WHERE s.line_id = ? ORDER BY s.id');
    $rev = 0.0; $cost = 0.0; $stockCost = 0.0; $expCost = 0.0; $known = true; $lines = [];
    foreach ($q->fetchAll() as $l) {
        foreach (['need_kg', 'stock_extra_kg', 'expected_price_per_kg', 'max_price_per_kg', 'sell_price_per_kg'] as $f) $l[$f] = $l[$f] !== null ? (float)$l[$f] : null;
        $buys->execute([$l['id']]);
        $bl = array_map(function ($b) { foreach (['kg_for_order', 'price_order_per_kg', 'kg_for_stock', 'price_stock_per_kg', 'extra_kg', 'returned_kg'] as $f) $b[$f] = (float)$b[$f]; return $b; }, $buys->fetchAll());
        foreach ($bl as &$bb) {                                   // what went back to the seller is no longer bought: the order part first
            $ret = (float)$bb['returned_kg'];
            $bb['kg_for_order_bought'] = $bb['kg_for_order']; $bb['kg_for_stock_bought'] = $bb['kg_for_stock'];
            $bb['kg_for_order'] = round(max(0, $bb['kg_for_order'] - $ret), 3);
            $bb['kg_for_stock'] = round(max(0, $bb['kg_for_stock'] - max(0, $ret - $bb['kg_for_order_bought'])), 3);
        }
        unset($bb);
        $ok = array_filter($bl, fn($b) => $b['status'] !== 'Rejected');
        $l['bought_order_kg'] = round(array_sum(array_column($ok, 'kg_for_order')), 3);
        $l['bought_stock_kg'] = round(array_sum(array_column($ok, 'kg_for_stock')), 3);
        $l['remaining_kg'] = round(max(0, $l['need_kg'] - $l['bought_order_kg']), 3);
        $l['remaining_stock_kg'] = round(max(0, $l['stock_extra_kg'] - $l['bought_stock_kg']), 3);
        $l['pending_extra'] = count(array_filter($bl, fn($b) => $b['status'] === 'Pending'));
        $l['order_cost'] = round(array_sum(array_map(fn($b) => $b['kg_for_order'] * $b['price_order_per_kg'], $ok)), 2);
        $l['stock_cost'] = round(array_sum(array_map(fn($b) => $b['kg_for_stock'] * $b['price_stock_per_kg'], $ok)), 2);
        $l['expected_cost'] = $l['expected_price_per_kg'] !== null ? round(($l['need_kg'] + $l['stock_extra_kg']) * $l['expected_price_per_kg'], 2) : null;
        if ($l['expected_cost'] === null) $known = false; else $expCost += $l['expected_cost'];
        $l['revenue'] = $l['sell_price_per_kg'] !== null ? round($l['need_kg'] * $l['sell_price_per_kg'], 2) : null;
        $l['profit'] = $l['revenue'] !== null && $l['bought_order_kg'] > 0 ? round($l['bought_order_kg'] * $l['sell_price_per_kg'] - $l['order_cost'], 2) : null;
        $rev += $l['bought_order_kg'] * ($l['sell_price_per_kg'] ?? 0); $cost += $l['order_cost']; $stockCost += $l['stock_cost'];
        $l['buys'] = $bl;
        if (!$asHead) { foreach (['max_price_per_kg', 'sell_price_per_kg', 'revenue', 'profit', 'order_cost', 'stock_cost'] as $f) unset($l[$f]); foreach ($l['buys'] as &$b) unset($b['decision_note']); unset($b); }
        $lines[] = $l;
    }
    $r['lines'] = $lines;
    $r['done'] = !array_filter($lines, fn($l) => $l['remaining_kg'] > 0.0005);
    [$r['ready'], $r['waiting_for']] = op_list_ready($r);
    foreach (['approved_amount'] as $f) $r[$f] = $r[$f] !== null ? (float)$r[$f] : null;
    if (!$asHead) unset($r['approved_amount']);
    $r['totals'] = ['expected_cost' => round($expCost, 2), 'expected_complete' => $known];
    if ($asHead) $r['totals'] += ['revenue_bought' => round($rev, 2), 'order_cost' => round($cost, 2), 'stock_cost' => round($stockCost, 2),
                                   'profit' => round($rev - $cost, 2), 'margin_pct' => $rev > 0 ? round(($rev - $cost) / $rev * 100, 1) : null];
    return $r;
}
function sr_lists(array $u, array $f): array {
    $cid = (int)$u['company_id'];
    $w = 'company_id = ?'; $p = [$cid];
    if (!empty($f['status'])) { $w .= ' AND status = ?'; $p[] = $f['status']; }
    $q = db()->prepare("SELECT id FROM sourcing_lists WHERE $w ORDER BY id DESC LIMIT 100"); $q->execute($p);
    $head = sr_head($u);
    return array_map(function ($id) use ($u, $head) { $d = sr_detail($u, (int)$id, $head); $d['lines_count'] = count($d['lines']); unset($d['lines']); return $d; }, $q->fetchAll(PDO::FETCH_COLUMN));
}
/** a buyer's phone: open lines given to him (or to nobody yet), what is still needed and the price to aim for */
function sr_my_lines(array $u): array {
    $cid = (int)$u['company_id'];
    $q = db()->prepare("SELECT l.list_id FROM sourcing_lines l JOIN sourcing_lists s ON s.id = l.list_id WHERE s.company_id = ? AND s.status = 'Open' AND (l.buyer_id = ? OR l.buyer_id IS NULL) GROUP BY l.list_id ORDER BY MIN(s.needed_by), l.list_id");
    $q->execute([$cid, $u['user_id']]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $lid) {
        $d = sr_detail($u, (int)$lid, false);
        if (!$d['ready']) continue;                                  // Finance has not released it yet
        $d['lines'] = array_values(array_filter($d['lines'], fn($l) => ($l['buyer_id'] === null || (int)$l['buyer_id'] === (int)$u['user_id']) && ($l['remaining_kg'] > 0.0005 || $l['remaining_stock_kg'] > 0.0005 || $l['pending_extra'])));
        if ($d['lines']) $out[] = $d;
    }
    return $out;
}
function sr_line(int $cid, int $lineId): array {
    $q = db()->prepare('SELECT l.*, s.company_id, s.status AS list_status, s.client_order_id, s.number AS list_number FROM sourcing_lines l JOIN sourcing_lists s ON s.id = l.list_id WHERE l.id = ? AND s.company_id = ?');
    $q->execute([$lineId, $cid]);
    $l = $q->fetch();
    if (!$l) error_response('Line not found', 404);
    return $l;
}
function sr_assign(array $u, int $lineId, array $b): array {
    fin_need($u, 'sourcing', 'approve');
    $cid = (int)$u['company_id'];
    $l = sr_line($cid, $lineId);
    $buyer = !empty($b['buyer_id']) ? (int)$b['buyer_id'] : null;
    if ($buyer && !in_array($buyer, nt_users_with($cid, 'sourcing', 'buy'), true)) error_response('This person is not a buyer', 422);
    db()->prepare('UPDATE sourcing_lines SET buyer_id = ? WHERE id = ?')->execute([$buyer, $lineId]);
    if ($buyer) nt_send([$buyer], 'buy_task', 'Item to buy for ' . $l['list_number'], 'You were given an item to buy.', ['sourcing_list_id' => (int)$l['list_id']]);
    return sr_detail($u, (int)$l['list_id'], true);
}
/** the buyer records a buy: order kg first, then the stock kg the store asked for, anything above that waits for the head */
function sr_buy(array $u, int $lineId, array $b): array {
    fin_need($u, 'sourcing', 'buy');
    $cid = (int)$u['company_id'];
    $l = sr_line($cid, $lineId);
    if ($l['list_status'] !== 'Open') error_response('This list is closed', 409);
    [$ready, $why] = op_list_ready(sr_row($cid, (int)$l['list_id']));
    if (!$ready) error_response($why, 409);
    if ($l['buyer_id'] !== null && (int)$l['buyer_id'] !== (int)$u['user_id']) error_response('This item is given to another buyer', 403);
    $sup = db()->prepare('SELECT id FROM suppliers WHERE id = ? AND company_id = ? AND is_active = 1'); $sup->execute([(int)($b['supplier_id'] ?? 0), $cid]);
    if (!$sup->fetchColumn()) error_response('Choose the trader / farm (supplier) you bought from', 422);
    $market = sr_text($b['market_name'] ?? null, 255);
    if ($market === null) error_response('Where did you buy it (market / farm)?', 422);
    $kg = (float)($b['kg'] ?? 0); $price = (float)($b['price_per_kg'] ?? 0);
    if ($kg <= 0 || $price <= 0) error_response('Give the kg bought and the price per kg', 422);
    $stockPrice = isset($b['stock_price_per_kg']) && is_numeric($b['stock_price_per_kg']) && (float)$b['stock_price_per_kg'] > 0 ? (float)$b['stock_price_per_kg'] : $price;
    $d = sr_detail($u, (int)$l['list_id'], true);
    $line = array_values(array_filter($d['lines'], fn($x) => (int)$x['id'] === $lineId))[0];
    $forOrder = round(min($kg, $line['remaining_kg']), 3);
    $rest = round($kg - $forOrder, 3);
    $forStock = round(min($rest, $line['remaining_stock_kg']), 3);
    $extra = round($rest - $forStock, 3);
    $reason = sr_text($b['extra_reason'] ?? null, 500);
    if ($extra > 0.0005 && $reason === null) error_response('You bought ' . $extra . ' kg more than the list asked for: write why (for example a better price for the whole lot)', 422);
    $status = $extra > 0.0005 ? 'Pending' : 'Approved';
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO sourcing_buys (company_id, line_id, buyer_id, supplier_id, market_name, kg_for_order, price_order_per_kg, kg_for_stock, price_stock_per_kg, extra_kg, extra_reason, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $lineId, $u['user_id'], (int)$b['supplier_id'], $market, $forOrder, round($price, 4), round($forStock + $extra, 3), round($stockPrice, 4), $extra, $reason, $status]);
        $id = (int)db()->lastInsertId();
        if ($l['buyer_id'] === null) db()->prepare('UPDATE sourcing_lines SET buyer_id = ? WHERE id = ?')->execute([$u['user_id'], $lineId]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    if ($status === 'Approved') sr_to_market($u, $id);
    else nt_to_permission($cid, 'sourcing', 'approve', 'extra_buy', 'Extra quantity needs your decision (' . $l['list_number'] . ')', "A buyer found $kg kg; $extra kg is above the list. Reason: $reason", ['sourcing_list_id' => (int)$l['list_id'], 'buy_id' => $id], (int)$u['user_id']);
    return sr_detail($u, (int)$l['list_id'], false);
}
/** the purchasing head on an extra: approve = keep it for stock at its own price; reject = only what the list asked for */
function sr_decide_extra(array $u, int $buyId, array $b): array {
    fin_need($u, 'sourcing', 'approve');
    $cid = (int)$u['company_id'];
    $q = db()->prepare('SELECT * FROM sourcing_buys WHERE id = ? AND company_id = ?'); $q->execute([$buyId, $cid]);
    $buy = $q->fetch();
    if (!$buy) error_response('Not found', 404);
    if ($buy['status'] !== 'Pending') error_response('This buy is already decided', 409);
    $note = sr_text($b['note'] ?? null, 500);
    if (($b['action'] ?? '') === 'approve') {
        db()->prepare("UPDATE sourcing_buys SET status = 'Approved', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ?")->execute([$u['user_id'], $note, $buyId]);
    } elseif (($b['action'] ?? '') === 'reject') {
        db()->prepare("UPDATE sourcing_buys SET status = 'Approved', kg_for_stock = kg_for_stock - extra_kg, extra_kg = 0, decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ?")->execute([$u['user_id'], $note ?? 'Only what the list asked for', $buyId]);
    } else error_response('action must be approve or reject', 422);
    $buyer = ['user_id' => (int)$buy['buyer_id'], 'company_id' => $cid, 'permissions' => ['*']] + $u;
    $buyer['user_id'] = (int)$buy['buyer_id'];
    sr_to_market($buyer, $buyId);
    nt_send([(int)$buy['buyer_id']], 'extra_decided', ($b['action'] === 'approve' ? 'Extra approved' : 'Extra not approved: buy only what was asked'), $note ?? '', ['buy_id' => $buyId]);
    $l = db()->query('SELECT list_id FROM sourcing_lines WHERE id = ' . (int)$buy['line_id'])->fetchColumn();
    return sr_detail($u, (int)$l, true);
}
/** an accepted buy becomes a market purchase offer in the buyer's name: quality, Finance and the cash custody follow as before */
function sr_to_market(array $buyer, int $buyId): void {
    $cid = (int)$buyer['company_id'];
    $q = db()->prepare('SELECT b.*, l.item_id, s.client_order_id, s.number AS list_number FROM sourcing_buys b JOIN sourcing_lines l ON l.id = b.line_id JOIN sourcing_lists s ON s.id = l.list_id WHERE b.id = ?'); $q->execute([$buyId]);
    $b = $q->fetch();
    $kg = (float)$b['kg_for_order'] + (float)$b['kg_for_stock'];
    if ($kg <= 0.0005) return;
    $price = round(((float)$b['kg_for_order'] * (float)$b['price_order_per_kg'] + (float)$b['kg_for_stock'] * (float)$b['price_stock_per_kg']) / $kg, 2);
    $mp = mk_create($buyer, ['market_name' => $b['market_name'], 'supplier_id' => (int)$b['supplier_id'], 'client_order_id' => $b['client_order_id'],
        'notes' => 'Purchase list ' . $b['list_number'] . ': ' . $b['kg_for_order'] . ' kg for the order at ' . $b['price_order_per_kg'] . ($b['kg_for_stock'] > 0 ? ', ' . $b['kg_for_stock'] . ' kg for stock at ' . $b['price_stock_per_kg'] : ''),
        'lines' => [['item_id' => (int)$b['item_id'], 'qty_kg' => round($kg, 3), 'offer_price' => $price]]]);
    db()->prepare('UPDATE sourcing_buys SET market_purchase_id = ? WHERE id = ?')->execute([$mp['id'], $buyId]);
    $lid = db()->query('SELECT list_id FROM sourcing_lines WHERE id = ' . (int)$b['line_id'])->fetchColumn();
    $left = db()->prepare("SELECT COUNT(*) FROM sourcing_lines l WHERE l.list_id = ? AND l.need_kg > (SELECT COALESCE(SUM(GREATEST(0, x.kg_for_order - x.returned_kg)), 0) FROM sourcing_buys x WHERE x.line_id = l.id AND x.status <> 'Rejected') + 0.0005");
    $left->execute([$lid]);
    if (!(int)$left->fetchColumn()) {
        db()->prepare("UPDATE sourcing_lists SET status = 'Done' WHERE id = ?")->execute([$lid]);
        $num = db()->query('SELECT number FROM sourcing_lists WHERE id = ' . (int)$lid)->fetchColumn();
        nt_to_permission($cid, 'sourcing', 'approve', 'list_done', "Purchase list $num is bought", 'Everything the order needed has been bought. See the profit on the list.', ['sourcing_list_id' => (int)$lid]);
    }
}
require_once __DIR__ . '/operations.php';   // Finance approval of lists, returns to sellers
