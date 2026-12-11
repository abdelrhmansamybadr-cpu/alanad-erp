<?php
// Suite 28: the operations flow as the owner drew it — Finance stops an order, only the store asks purchasing, Finance approves a purchase
// list before buying (auto, payment terms, transfer photo), the gate (store quality, deal with the seller, sorting by preparation approved by
// the store), returns to sellers, preparation rejects a lot, preparation from the order queue with the store accepting results and
// permitting destruction, the contract grade, the direct sale and the per-client overview.
//   php hostinger/api/tests/phase28_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$rev = $mk('or', $role('order_reviewer')); $store = $mk('sh', $role('store_head')); $ph = $mk('ph', $role('purchasing_head')); $buyer = $mk('by', $role('buyer'));
$prep = $mk('hp', $role('head_of_preparation')); $fin = $acct;      // the sales accountant is Finance here
$set(['procurement.only_store_requests' => true, 'finance.purchase_list_auto_approve' => false, 'production.results_need_store' => true, 'production.destroy_needs_store' => true, 'receiving.three_person_rule' => false]);
$C = http('POST', '/customers', ['name' => "Flow Client $u", 'code' => "FL$u"], $admin)['json']['id'];
http('POST', '/sales-prices', ['item_id' => $tom, 'grade' => 'A', 'customer_id' => $C, 'price_per_kg' => 6.00], $admin);
$sup = http('POST', '/suppliers', ['code' => "FS$u", 'name' => "Flow Farm $u"], $admin)['json']['id'];
$newOrder = function (float $boxes) use ($rev, $C, $tom) {
    $o = http('POST', '/inbound-orders/manual', ['customer_id' => $C, 'delivery_date' => date('Y-m-d', strtotime('+2 days')), 'lines' => [['item_id' => $tom, 'raw_name' => 'Tomato', 'qty' => $boxes, 'unit' => 'box', 'kg_per_unit' => 10]]], $rev)['json'];
    http('POST', "/inbound-orders/{$o['id']}/confirm", null, $rev);
    return (int)$o['id'];
};

echo "\n== Finance may stop an order\n";
$O = $newOrder(5);
check('a stop needs a reason (422); only Finance stops (403 for the store head)', http('POST', "/inbound-orders/$O/stop", ['back_to' => 'hold'], $fin)['status'] === 422
    && http('POST', "/inbound-orders/$O/stop", ['back_to' => 'hold', 'reason' => 'x'], $store)['status'] === 403);
$s = http('POST', "/inbound-orders/$O/stop", ['back_to' => 'hold', 'reason' => 'Customer has an unpaid balance'], $fin);
check('held: the store cannot answer while Finance holds it (409)', $s['json']['finance_hold'] == 1 && http('POST', "/inbound-orders/$O/store-send", [], $store)['status'] === 409, json_encode($s['json']['error'] ?? null));
check('Finance releases it: the store can answer again', http('POST', "/inbound-orders/$O/resume", null, $fin)['json']['finance_hold'] == 0);
$O2 = $newOrder(3);
$bk = http('POST', "/inbound-orders/$O2/stop", ['back_to' => 'review', 'reason' => 'Wrong delivery date'], $fin)['json'];
check('sent back to review: the order is New again and its client order cancelled', $bk['status'] === 'New' && $bk['client_order_id'] === null && (int)$pdo->query("SELECT COUNT(*) FROM client_orders WHERE customer_id = $C AND status = 'Cancelled'")->fetchColumn() >= 1);

echo "\n== only the store asks purchasing\n";
check('a manager cannot send a purchase need (403); the store head can (201)', http('POST', '/purchase-requests', ['lines' => [['item_id' => $tom, 'qty' => 5]]], $mgr)['status'] === 403
    && http('POST', '/purchase-requests', ['lines' => [['item_id' => $tom, 'qty' => 5]]], $store)['status'] === 201);

echo "\n== Finance approves the purchase list before anybody buys\n";
$free = (float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM stock_ledger WHERE item_id = $tom")->fetchColumn();
$O3 = $newOrder(ceil(($free + 200) / 10));                                   // more than is in stock
$ss = http('POST', "/inbound-orders/$O3/store-send", ['note' => 'short'], $store)['json'];
$L = (int)$ss['sourcing_list_id'];
$list = http('GET', "/sourcing/$L", null, $ph)['json'];
check('the new list waits for Finance; the buyers do not see it yet', $list['finance_status'] === 'Pending' && !$list['ready'] && !array_filter(http('GET', '/sourcing/my', null, $buyer)['json'], fn($l) => (int)$l['id'] === $L), json_encode([$list['finance_status'] ?? null, $list['waiting_for'] ?? null]));
$line = $list['lines'][0]['id'];
check('buying before Finance approves is refused (409)', http('POST', "/sourcing/lines/$line/buy", ['supplier_id' => $sup, 'market_name' => 'X', 'kg' => 10, 'price_per_kg' => 4], $buyer)['status'] === 409);
check('Finance was told to approve it', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('fa') . " AND type = 'list_to_approve'")->fetchColumn() >= 1);
check('a buyer cannot approve (403); a rejection needs a reason (422)', http('POST', "/sourcing/$L/finance", ['action' => 'approve'], $buyer)['status'] === 403 && http('POST', "/sourcing/$L/finance", ['action' => 'reject'], $fin)['status'] === 422);
$ap = http('POST', "/sourcing/$L/finance", ['action' => 'approve', 'payment_terms' => 'immediate'], $fin)['json'];
check('approved, paid immediately: it still waits for the transfer photo', $ap['finance_status'] === 'Approved' && !$ap['ready'] && str_contains($ap['waiting_for'], 'transfer'), json_encode([$ap['waiting_for'] ?? $ap]));
check('a photo that is not an image or PDF is refused (422)', http('POST', "/sourcing/$L/proof", ['file_base64' => base64_encode('just text'), 'file_name' => 'x.txt'], $fin)['status'] === 422);
$png = base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
$pf = http('POST', "/sourcing/$L/proof", ['file_base64' => $png, 'file_name' => 'transfer.png'], $fin)['json'];
check('with the transfer photo the list is ready, the buyers see it and the photo can be opened', $pf['ready'] === true && array_filter(http('GET', '/sourcing/my', null, $buyer)['json'], fn($l) => (int)$l['id'] === $L)
    && http('GET', "/sourcing/$L/proof", null, $ph, null, null, true)['status'] === 200);
$O4 = $newOrder(ceil(($free + 400) / 10));
$L4 = (int)http('POST', "/inbound-orders/$O4/store-send", [], $store)['json']['sourcing_list_id'];
$rj = http('POST', "/sourcing/$L4/finance", ['action' => 'reject', 'note' => 'Too expensive this week'], $fin)['json'];
check('a rejected list is cancelled and the order goes back to the store', $rj['finance_status'] === 'Rejected' && http('GET', "/inbound-orders/$O4", null, $store)['json']['store_status'] === 'Waiting');
http('PUT', '/settings', ['finance.purchase_list_auto_approve' => true, 'finance.purchase_list_auto_limit' => 0, 'finance.purchase_list_default_terms' => 'end_of_month'], $admin);
$L5 = (int)http('POST', "/inbound-orders/$O4/store-send", [], $store)['json']['sourcing_list_id'];
$a5 = http('GET', "/sourcing/$L5", null, $ph)['json'];
check('with automatic approval on, a new list is approved at once (end of month, no photo needed)', $a5['finance_status'] === 'Approved' && $a5['payment_terms'] === 'end_of_month' && $a5['ready'] === true);
http('PUT', '/settings', ['finance.purchase_list_auto_approve' => false], $admin);

echo "\n== the gate\n";
$wh = http('POST', '/warehouses', ['code' => "GW$u", 'name' => "Gate WH $u", 'type' => 'cold'], $admin)['json']['id'];
$room = http('POST', '/cold-rooms', ['warehouse_id' => $wh, 'code' => "GR$u", 'name' => "Gate room $u", 'temp_min' => 2, 'temp_max' => 8], $admin)['json']['id'];
$truck = function (float $kg) use ($admin, $sup, $tom, $pdo) {
    $po = (int)http('POST', '/purchase-orders', ['date' => date('Y-m-d'), 'supplier_id' => $sup, 'supplier_name' => 'x', 'lines' => [['item_id' => $tom, 'item_name' => 'T', 'qty' => $kg, 'rate' => 3, 'amount' => 3 * $kg]]], $admin)['json']['id'];
    $pdo->exec("UPDATE purchase_orders SET status = 'Approved' WHERE id = $po");
    $d = (int)http('POST', '/deliveries', ['po_id' => $po, 'driver_name' => 'Driver', 'vehicle_plate' => 'TRK 1', 'gross_kg' => $kg + 1000], $admin)['json']['id'];
    http('POST', "/deliveries/$d/temperature", ['truck_air_temp' => 4, 'product_temp' => 5], $admin);
    http('POST', "/deliveries/$d/quality", ['lines' => [['item_id' => $tom, 'grade' => 'A', 'received_kg' => $kg]]], $admin);
    return $d;
};
$D = $truck(300);
check('the store flags bad quality: a note is needed (422), a buyer cannot flag (403)', http('POST', "/deliveries/$D/store-quality", ['result' => 'bad'], $store)['status'] === 422 && http('POST', "/deliveries/$D/store-quality", ['result' => 'bad', 'note' => 'x'], $buyer)['status'] === 403);
http('POST', "/deliveries/$D/store-quality", ['result' => 'bad', 'note' => 'Many soft tomatoes'], $store);
check('the buyer is told to settle it with the seller', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('by') . " AND type = 'gate_bad'")->fetchColumn() >= 1);
http('POST', "/deliveries/$D/weigh-out", ['tare_kg' => 1000], $admin);
check('the truck cannot be accepted before the deal with the seller (409)', http('POST', "/deliveries/$D/accept", null, $mgr)['status'] === 409);
check('the store cannot choose the deal (403); the buyer chooses "keep the good"', http('POST', "/deliveries/$D/return-deal", ['deal' => 'keep_good'], $store)['status'] === 403
    && http('POST', "/deliveries/$D/return-deal", ['deal' => 'keep_good', 'note' => 'Seller takes back the soft ones'], $buyer)['json']['gate_sort_status'] === 'Waiting');
check('still not before the sorting is approved (409)', http('POST', "/deliveries/$D/accept", null, $mgr)['status'] === 409);
check('preparation sorts: more than weighed is refused (422)', http('POST', "/deliveries/$D/gate-sort", ['lines' => [['item_id' => $tom, 'good_kg' => 250, 'bad_kg' => 80]]], $prep)['status'] === 422);
http('POST', "/deliveries/$D/gate-sort", ['lines' => [['item_id' => $tom, 'good_kg' => 240, 'bad_kg' => 60]]], $prep);
check('preparation cannot approve its own sorting (403); the store approves', http('POST', "/deliveries/$D/gate-sort-decide", ['action' => 'approve'], $prep)['status'] === 403
    && http('POST', "/deliveries/$D/gate-sort-decide", ['action' => 'approve'], $store)['json']['gate_sort_status'] === 'Approved');
$ret = $pdo->query("SELECT * FROM supplier_returns WHERE delivery_id = $D")->fetch();
check('the bad 60 kg are a return to the seller', $ret && (float)$ret['kg'] == 60 && $ret['source'] === 'gate_sort' && $ret['status'] === 'Pending', json_encode($ret));
http('POST', "/deliveries/$D/weigh-out", ['tare_kg' => 1000], $admin);
$ac = http('POST', "/deliveries/$D/accept", null, $mgr);
$lines = http('GET', "/deliveries/$D", null, $admin)['json']['lines'];
$pa = http('POST', "/deliveries/$D/put-away", ['close_order' => true, 'lines' => [['line_id' => $lines[0]['id'], 'cold_room_id' => $room, 'expiry_date' => date('Y-m-d', strtotime('+6 days'))]]], $admin);
$batch = (int)$pdo->query("SELECT batch_id FROM delivery_lines WHERE delivery_id = $D")->fetchColumn();
check('only the good 240 kg enter the cold room', $ac['status'] === 200 && $pa['json']['status'] === 'Stored' && (float)$pdo->query("SELECT SUM(qty) FROM stock_ledger WHERE batch_id = $batch")->fetchColumn() == 240, json_encode([$ac['json']['error'] ?? null, $pa['json']['error'] ?? null]));
check('the return leaves on a truck: the plate is needed (422)', http('POST', "/supplier-returns/{$ret['id']}/returned", [], $store)['status'] === 422
    && http('POST', "/supplier-returns/{$ret['id']}/returned", ['truck_plate' => 'RET 77', 'driver_name' => 'Saeed'], $store)['json']['status'] === 'Returned');
$D2 = $truck(100);
http('POST', "/deliveries/$D2/store-quality", ['result' => 'bad', 'note' => 'Wrong variety'], $store);
$d2 = http('POST', "/deliveries/$D2/return-deal", ['deal' => 'one_day'], $buyer)['json'];
$r2 = $pdo->query("SELECT * FROM supplier_returns WHERE delivery_id = $D2")->fetch();
check('"return within one day": the truck is rejected, 100 kg to return before a deadline about a day away', $d2['status'] === 'Rejected' && $r2 && (float)$r2['kg'] == 100 && $r2['deal'] === 'one_day' && abs(strtotime($r2['due_at']) - time() - 86400) < 300, json_encode($r2));
$pdo->exec("UPDATE supplier_returns SET due_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = {$r2['id']}");
check('past the deadline it shows as overdue', count(array_filter(http('GET', '/supplier-returns?overdue=1', null, $store)['json'], fn($r) => (int)$r['id'] === (int)$r2['id'])) === 1);

echo "\n== preparation rejects a lot\n";
check('the report (reason) is needed (422); more than the batch holds is refused (422)', http('POST', '/supplier-returns/reject-lot', ['batch_id' => $batch, 'kg' => 50], $prep)['status'] === 422
    && http('POST', '/supplier-returns/reject-lot', ['batch_id' => $batch, 'kg' => 999, 'reason' => 'x'], $prep)['status'] === 422);
$rl = http('POST', '/supplier-returns/reject-lot', ['batch_id' => $batch, 'kg' => 40, 'reason' => '45 % low grade in the sample'], $prep)['json'];
check('it waits for the store; preparation cannot approve it itself (403)', $rl['status'] === 'Pending_store' && http('POST', "/supplier-returns/{$rl['id']}/store-approve", ['deal' => 'full'], $prep)['status'] === 403);
$inv0 = $tb('1310');
$sa = http('POST', "/supplier-returns/{$rl['id']}/store-approve", ['deal' => 'full'], $store)['json'];
check('the store takes the 40 kg out of stock (at their cost, inventory down 120)', $sa['status'] === 'Pending' && (float)$pdo->query("SELECT SUM(qty) FROM stock_ledger WHERE batch_id = $batch")->fetchColumn() == 200 && $near($inv0 - $tb('1310'), 120), json_encode($sa));

echo "\n== preparation from the order queue; the store accepts results and permits destroying\n";
$fin2 = http('POST', '/items', ['code' => "FP$u", 'name' => "Packed tomato $u", 'shelf_life_days' => 5], $admin)['json']['id'];
$spec = http('POST', '/prep-specs', ['code' => "FLW$u", 'name_en' => "Flow wash $u", 'input_item_id' => $tom, 'output_item_id' => $fin2, 'planned_yield_pct' => 80, 'yield_tolerance_pct' => 30, 'waste_high_pct' => 40, 'max_minutes_outside' => 600], $admin)['json']['id'];
$O5 = $newOrder(2);
$co5 = (int)http('GET', "/inbound-orders/$O5", null, $rev)['json']['client_order_id'];
$queue = http('GET', '/prep-orders/queue', null, $prep);
check('the head of preparation sees the confirmed order in his queue', $queue['status'] === 200 && count(array_filter($queue['json'], fn($o) => (int)$o['id'] === $co5)) === 1, json_encode($queue['json']['error'] ?? null));
$p = (int)http('POST', '/prep-orders', ['spec_id' => $spec, 'planned_input_kg' => 20, 'client_order_id' => $co5], $admin)['json']['id'];
http('POST', "/prep-orders/$p/approve", null, $mgr);
http('POST', "/prep-orders/$p/start", [], $admin);
foreach ([['wash_water', 5], ['sanitiser', 150]] as [$k, $v]) http('POST', '/haccp-logs', ['kind' => $k, 'prep_order_id' => $p, 'value' => $v], $admin);
$r = http('POST', "/prep-orders/$p/results", ['outputs' => [['grade' => 'A', 'kg' => 10], ['grade' => 'B', 'kg' => 6]], 'waste' => [['reason_code' => 'rot', 'kg' => 4, 'decision' => 'destroy']]], $admin);
check('results: 10 kg high, 6 kg second, 4 kg to destroy', $r['status'] === 200, json_encode($r['json']['error'] ?? null));
check('sign-off waits for the store (409)', http('POST', "/prep-orders/$p/sign-off", ['store' => [['grade' => 'A', 'cold_room_id' => $room], ['grade' => 'B', 'cold_room_id' => $room]]], $mgr)['status'] === 409);
check('the store accepts the weights and grades; then the sign-off works', http('POST', "/prep-orders/$p/store-accept", ['note' => 'Weights checked'], $store)['status'] === 200
    && http('POST', "/prep-orders/$p/sign-off", ['store' => [['grade' => 'A', 'cold_room_id' => $room], ['grade' => 'B', 'cold_room_id' => $room]]], $mgr)['status'] === 200);
$w = (int)$pdo->query("SELECT id FROM prep_waste WHERE order_id = $p")->fetchColumn();
check('Finance cannot write off the destroyed goods before the store permits it (409)', http('POST', "/prep-orders/$p/waste/$w/decide", ['action' => 'approve'], $mgr2)['status'] === 409);
check('the store permits it, then Finance writes it off', http('POST', "/prep-orders/$p/waste/$w/store-approve", null, $store)['status'] === 200 && http('POST', "/prep-orders/$p/waste/$w/decide", ['action' => 'approve'], $mgr2)['status'] === 200);

echo "\n== contract grade, direct sale, client overview\n";
check('the contract grade must be A, B or C (422)', http('PUT', '/intake-setup/profile', ['customer_id' => $C, 'contract_grade' => 'X'], $admin)['status'] === 422);
http('PUT', '/intake-setup/profile', ['customer_id' => $C, 'contract_grade' => 'B', 'target_margin_pct' => 15], $admin);
$pk = http('POST', '/pack-orders', ['item_id' => $tom, 'required_kg' => 4, 'customer_id' => $C], $admin)['json'];
check('a pack order for this client takes its contract grade (B)', ($pk['grade'] ?? null) === 'B', json_encode($pk['error'] ?? $pk['grade'] ?? null));
$cash = (int)$pdo->query("SELECT t.id FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.company_id = 1 AND a.system_key = 'cash'")->fetchColumn();
$before = (float)$pdo->query("SELECT COALESCE(SUM(l.qty), 0) FROM stock_ledger l JOIN item_batches b ON b.id = l.batch_id WHERE l.item_id = $tom AND b.grade = 'A'")->fetchColumn();
check('a direct sale needs the buyer\'s name (422) and a grade (422)', http('POST', '/direct-sales', ['account_id' => $cash, 'lines' => [['item_id' => $tom, 'grade' => 'A', 'kg' => 5, 'price_per_kg' => 4]]], $fin)['status'] === 422
    && http('POST', '/direct-sales', ['customer_name' => 'Walk-in', 'account_id' => $cash, 'lines' => [['item_id' => $tom, 'kg' => 5, 'price_per_kg' => 4]]], $fin)['status'] === 422);
$cash0 = $tb((string)$pdo->query("SELECT a.code FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.id = $cash")->fetchColumn());
$ds = http('POST', '/direct-sales', ['customer_name' => 'Abu Khaled market', 'account_id' => $cash, 'lines' => [['item_id' => $tom, 'grade' => 'A', 'kg' => 50, 'price_per_kg' => 4]]], $fin);
check('direct sale of 50 kg at 4.00: a simplified invoice of 230 with VAT, paid into cash', $ds['status'] === 201 && $ds['json']['invoice_type'] === 'simplified' && $near($ds['json']['total'], 230)
    && $near($tb((string)$pdo->query("SELECT a.code FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.id = $cash")->fetchColumn()) - $cash0, 230), json_encode($ds['json']['error'] ?? null));
check('the 50 kg left the store at once', $near($before - (float)$pdo->query("SELECT COALESCE(SUM(l.qty), 0) FROM stock_ledger l JOIN item_batches b ON b.id = l.batch_id WHERE l.item_id = $tom AND b.grade = 'A'")->fetchColumn(), 50));
check('it is not counted as an amount owed', (float)$pdo->query("SELECT total - paid_amount FROM sales_invoices WHERE id = " . (int)$ds['json']['id'])->fetchColumn() == 0.0);
$ov = http('GET', '/client-overview', null, $admin)['json'];
$me = array_values(array_filter($ov['clients'], fn($c) => $c['customer_id'] === (int)$C))[0] ?? null;
check('the client overview lists this company with its orders and losses', $me && $me['orders'] >= 3 && $me['lost_kg'] >= 4, json_encode($me));
$dt = http('GET', "/client-overview/$C", null, $admin)['json'];
check('the client page shows the contract (grade B), its orders and the money summary', ($dt['contract']['contract_grade'] ?? null) === 'B' && count($dt['orders']) >= 3 && isset($dt['summary']['profit'], $dt['summary']['open']));
check('a buyer cannot open the client overview (403)', http('GET', '/client-overview', null, $buyer)['status'] === 403);
check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
$set(['procurement.only_store_requests' => false, 'production.results_need_store' => false, 'production.destroy_needs_store' => false, 'finance.purchase_list_auto_approve' => true]);
finish();
