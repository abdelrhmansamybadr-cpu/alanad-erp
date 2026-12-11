<?php
// Suite 30: "what I need to do now" — every person sees only the work waiting for THEIR rights, in plain words with the page to open;
// managers also see the whole order cycle as counts; no amounts ever leave; every query of every task runs.
//   php hostinger/api/tests/phase30_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$rev = $mk('wr', $role('order_reviewer')); $store = $mk('ws', $role('store_head')); $buyer = $mk('wb', $role('buyer'));
$C = http('POST', '/customers', ['name' => "Work Client $u", 'code' => "WK$u"], $admin)['json']['id'];
$keys = fn(array $r) => array_column($r['json']['tasks'] ?? [], 'count', 'key');

echo "\n== every task's query runs (the admin holds every right)\n";
$a = http('GET', '/my/work', null, $admin);
check('200 for the admin, with the cycle of 8 steps in order', $a['status'] === 200 && array_column($a['json']['cycle'] ?? [], 'step') === ['orders', 'store', 'finance', 'purchasing', 'gate', 'preparation', 'packing', 'trucks'], json_encode($a['json']['error'] ?? array_column($a['json']['cycle'] ?? [], 'step')));
check('no amount of money in the answer', !preg_match('/amount|price|total_sar|cost/i', json_encode(array_map(fn($t) => array_keys($t), $a['json']['tasks'] ?? []))));

echo "\n== a new order shows up for the reviewer, not for the store or the buyer\n";
$before = $keys(http('GET', '/my/work', null, $rev))['inbound_new'] ?? 0;
$o = http('POST', '/inbound-orders/manual', ['customer_id' => $C, 'delivery_date' => date('Y-m-d', strtotime('+2 days')), 'lines' => [['item_id' => $tom, 'raw_name' => 'Tomato', 'qty' => 2, 'unit' => 'box', 'kg_per_unit' => 10]]], $rev)['json'];
$r = http('GET', '/my/work', null, $rev);
$t = array_values(array_filter($r['json']['tasks'], fn($x) => $x['key'] === 'inbound_new'))[0] ?? null;
check('the reviewer sees one more new order, with Arabic words and the page to open', $t && $t['count'] === $before + 1 && $t['page'] === '/sales/inbound' && $t['title_ar'] !== '' && $t['do_ar'] !== '', json_encode($t));
check('the reviewer is not a manager: no cycle', !isset($r['json']['cycle']));
check('the store head and the buyer do not get the review task', !isset($keys(http('GET', '/my/work', null, $store))['inbound_new']) && !isset($keys(http('GET', '/my/work', null, $buyer))['inbound_new']));

echo "\n== confirmed: it moves to the store\n";
$sBefore = $keys(http('GET', '/my/work', null, $store))['inbound_store'] ?? 0;
http('POST', "/inbound-orders/{$o['id']}/confirm", null, $rev);
check('the store head now has it to check', ($keys(http('GET', '/my/work', null, $store))['inbound_store'] ?? 0) === $sBefore + 1);
check('and the reviewer has one fewer', ($keys(http('GET', '/my/work', null, $rev))['inbound_new'] ?? 0) === $before);

echo "\n== people with no work\n";
$p = http('GET', '/my/work', null, $plain);
check('a self-service employee gets 200, an empty list and no cycle', $p['status'] === 200 && $p['json']['tasks'] === [] && $p['json']['total'] === 0 && !isset($p['json']['cycle']));
check('without signing in: 401', http('GET', '/my/work', null, null)['status'] === 401);
