<?php
// Suite 27: the weekly pricing meeting — buyers estimate next week's price per item, the board shows the history and a suggestion,
// the purchasing head decides, the decided price becomes the expected price on new orders.
//   php hostinger/api/tests/phase27_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$ph = $mk('ph', $role('purchasing_head')); $b1 = $mk('by', $role('buyer')); $b2 = $mk('bz', $role('buyer'));
$item = http('POST', '/items', ['code' => "PW$u", 'name' => "Week Mango $u", 'shelf_life_days' => 7, 'standard_buying_rate' => 5, 'is_purchase_item' => 1], $admin)['json']['id'];
// what we paid in the last weeks: two approved market purchases
$sup = (int)$pdo->query("SELECT id FROM suppliers WHERE company_id = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
foreach ([[8, 400, 5.5], [3, 600, 6.0]] as [$daysAgo, $kg, $price]) {
    $pdo->exec("INSERT INTO market_purchases (company_id, number, buyer_id, market_name, supplier_id, status, approved_at) VALUES (1, 'MPW-$u-$daysAgo', " . $uid('by') . ", 'Jeddah', $sup, 'Settled', DATE_SUB(NOW(), INTERVAL $daysAgo DAY))");
    $pdo->exec("INSERT INTO market_purchase_lines (purchase_id, item_id, qty_kg, offer_price) VALUES (" . $pdo->lastInsertId() . ", $item, $kg, $price)");
}
$pdo->exec("DELETE d FROM price_decisions d JOIN price_weeks w ON w.id = d.week_id WHERE w.company_id = 1 AND d.item_id = $item");
$pdo->exec("UPDATE price_weeks SET status = 'Open', decided_by = NULL, decided_at = NULL WHERE company_id = 1 AND week_start > CURDATE()");   // test database only: the suite can run again

echo "\n== the board for next week\n";
$bd = http('GET', '/price-weeks', null, $ph)['json'];
$W = $bd['week']['week_start'];
check('next week is open, with its meeting day set', ($bd['week']['status'] ?? '') === 'Open' && $W > date('Y-m-d') && $bd['week']['meeting_date'] < $W, json_encode($bd['week'] ?? $bd));
$row = fn($b) => array_values(array_filter($b['items'], fn($i) => $i['item_id'] == $item))[0] ?? null;
$r = $row($bd);
check('the item shows what we paid: the 4-week weighted average (5.80), lowest 5.50, highest 6.00', $r && abs($r['avg_4_weeks'] - 5.8) < 0.001 && $r['lowest'] == 5.5 && $r['highest'] == 6.0, json_encode($r));
check('a read-only viewer sees the history but no estimates, and cannot estimate (403)', !isset($row(http('GET', '/price-weeks', null, $viewer)['json'])['estimates']) && http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 1]]], $viewer)['status'] === 403);

echo "\n== the buyers estimate\n";
check('an estimate needs a price above zero (422)', http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 0]]], $b1)['status'] === 422);
http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 6.4, 'market' => 'Jeddah central', 'note' => 'Season ending']]], $b1);
$e2 = http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 6.0, 'market' => 'Riyadh Aziziyah']]], $b2);
$r2 = $row($e2['json']);
check('a buyer sees his own estimate and the history, not the others\' estimates', $r2 && ($r2['my_estimate']['price_per_kg'] ?? null) == 6.0 && !isset($r2['estimates']), json_encode($r2));
http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 6.2, 'market' => 'Jeddah central']]], $b1);
$h = $row(http('GET', '/price-weeks', null, $ph)['json']);
check('the head sees every estimate (a buyer can correct his: 6.20 and 6.00), the median 6.10 and the spread 0.20', count($h['estimates']) === 2 && $h['estimates_median'] == 6.1 && abs($h['estimates_spread'] - 0.2) < 0.001, json_encode($h));
check('the suggestion blends the estimates and what we paid: 0.6 × 6.10 + 0.4 × 5.80 = 5.98', $h['suggested'] == 5.98, json_encode($h['suggested'] ?? null));

echo "\n== the head decides\n";
check('a buyer cannot decide (403)', http('POST', '/price-weeks/decide', ['prices' => [['item_id' => $item, 'price_per_kg' => 6]]], $b1)['status'] === 403);
$d = http('POST', '/price-weeks/decide', ['prices' => [['item_id' => $item, 'price_per_kg' => 6.05, 'note' => 'Between the markets']], 'note' => 'Meeting of the week'], $ph);
check('decided: 6.05 for next week', $d['status'] === 200 && $d['json']['week']['status'] === 'Decided' && $row($d['json'])['decided']['price'] == 6.05, json_encode($d['json']['error'] ?? null));
check('the buyers are told', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('by') . " AND type = 'prices'")->fetchColumn() >= 1);
check('after the decision estimates are closed (409), and a change needs reopen (409 without)', http('POST', '/price-weeks/estimates', ['estimates' => [['item_id' => $item, 'price_per_kg' => 7]]], $b1)['status'] === 409
    && http('POST', '/price-weeks/decide', ['prices' => [['item_id' => $item, 'price_per_kg' => 6]]], $ph)['status'] === 409);
$C = http('POST', '/customers', ['name' => "Week Client $u", 'code' => "WC$u"], $admin)['json']['id'];
$o = http('POST', '/inbound-orders/manual', ['customer_id' => $C, 'delivery_date' => date('Y-m-d', strtotime("$W +2 days")), 'lines' => [['item_id' => $item, 'raw_name' => 'Mango', 'qty' => 100, 'unit' => 'kg']]], $admin)['json'];
check('an order delivered in that week expects to buy at the decided 6.05', ($o['lines'][0]['expected_buy_per_kg'] ?? null) == 6.05, json_encode($o['lines'][0] ?? $o));
$o2 = http('POST', '/inbound-orders/manual', ['customer_id' => $C, 'delivery_date' => date('Y-m-d'), 'lines' => [['item_id' => $item, 'raw_name' => 'Mango', 'qty' => 100, 'unit' => 'kg']]], $admin)['json'];
check('an order this week (no decision) expects what we paid lately (5.80)', abs(($o2['lines'][0]['expected_buy_per_kg'] ?? 0) - 5.8) < 0.001, json_encode($o2['lines'][0] ?? $o2));
finish();
