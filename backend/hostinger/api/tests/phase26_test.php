<?php
// Suite 26: a client order by e-mail / upload → review (units, kg, prices, ceiling, margin) → confirm (Finance + store told) →
// store head (stock check, shortage + extra for stock with a reason) → purchase list → buyers (order kg, stock kg, extra needs the head) →
// market purchase offers → profit for the head only. Plus reading an e-mail with a PDF (in process, no mail server).
//   php hostinger/api/tests/phase26_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$rev = $mk('or', $role('order_reviewer')); $store = $mk('sh', $role('store_head')); $ph = $mk('ph', $role('purchasing_head')); $buyer = $mk('by', $role('buyer')); $buyer2 = $mk('bz', $role('buyer'));
$fin = $acct;  // the sales accountant has inbound-orders.finance
$cuc = http('POST', '/items', ['code' => "FC$u", 'name' => "Fin Cucumber $u", 'name_ar' => "خيار $u", 'shelf_life_days' => 7, 'standard_buying_rate' => 2.5], $admin)['json']['id'];
$pdo->exec("UPDATE items SET standard_buying_rate = 3.2 WHERE id = $tom");
$C = http('POST', '/customers', ['name' => "Chain Market $u", 'code' => "CM$u"], $admin)['json']['id'];
http('POST', '/sales-prices', ['item_id' => $tom, 'grade' => 'A', 'customer_id' => $C, 'price_per_kg' => 6.00], $admin);
http('POST', '/sales-prices', ['item_id' => $cuc, 'grade' => 'A', 'customer_id' => $C, 'price_per_kg' => 4.00], $admin);
$tomName = $pdo->query("SELECT name FROM items WHERE id = $tom")->fetchColumn();

echo "\n== set-up of the customer\n";
check('a buyer cannot change the order set-up (403)', http('PUT', '/intake-setup/profile', ['customer_id' => $C], $buyer)['status'] === 403);
$sp = http('PUT', '/intake-setup/profile', ['customer_id' => $C, 'sender_emails' => "orders@chain$u.test\n@chain$u.sa", 'target_margin_pct' => 20, 'default_box_kg' => 10, 'contract_ref' => "CT-$u"], $admin);
check('the customer\'s order profile: sender addresses, 20 % margin, 10 kg box, contract', $sp['status'] === 200 && count(array_filter($sp['json']['profiles'], fn($p) => (int)$p['customer_id'] === (int)$C)) === 1, json_encode($sp['json']['error'] ?? null));
check('a bag of cucumber for this customer weighs 5 kg', http('PUT', '/intake-setup/weight', ['customer_id' => $C, 'item_id' => $cuc, 'unit' => 'كيس', 'kg_per_unit' => 5], $admin)['status'] === 200);
check('only the admin sets the mailbox (403 for the reviewer)', http('PUT', '/intake-setup/mailbox', ['host' => 'x'], $rev)['status'] === 403);
$mb = http('PUT', '/intake-setup/mailbox', ['host' => 'imap.example.test', 'user' => "orders@alanad$u.test", 'password' => 'secret-pass'], $admin)['json'];
check('the mailbox password is stored, never shown back', $mb['mailbox']['password_set'] === true && !str_contains(json_encode($mb), 'secret-pass'));
check('a wrong AI key is refused (422)', http('PUT', '/intake-setup/ai', ['api_key' => 'abc'], $admin)['status'] === 422);

echo "\n== an order typed by the reviewer (as the e-mail reader would fill it)\n";
$o = http('POST', '/inbound-orders/manual', ['customer_id' => $C, 'customer_ref' => "PO-$u", 'delivery_date' => date('Y-m-d', strtotime('+3 days')), 'lines' => [
    ['raw_name' => $tomName, 'qty' => 30, 'unit' => 'صندوق', 'customer_price' => 90],
    ['raw_name' => "خيار $u", 'qty' => 20, 'unit' => 'كيس', 'customer_price' => 6, 'customer_price_per' => 'kg'],
    ['raw_name' => 'Dragon fruit special', 'qty' => 5, 'unit' => 'kg']]], $rev);
$O = $o['json']; $OI = (int)($O['id'] ?? 0);
$L = fn($d, $n) => array_values(array_filter($d['lines'], fn($l) => $l['line_no'] === $n))[0] ?? null;
$t = $L($O, 1); $c = $L($O, 2);
check('30 boxes of tomato = 300 kg (default 10 kg box); our price 6.00 → most we may pay 4.80 for 20 %', $o['status'] === 201 && $t && (int)$t['item_id'] === (int)$tom && $t['unit'] === 'box' && $t['qty_kg'] == 300 && $t['max_buy_per_kg'] == 4.8, json_encode($t));
check('20 bags of cucumber = 100 kg (the customer\'s 5 kg bag), matched by its Arabic name', $c && (int)$c['item_id'] === (int)$cuc && $c['unit'] === 'bag' && $c['qty_kg'] == 100 && $c['max_buy_per_kg'] == 3.2, json_encode($c));
check('the expected buying price comes from the item\'s standard rate (3.20 / 2.50) and the expected margin is shown', $t['expected_buy_per_kg'] == 3.2 && $c['expected_buy_per_kg'] == 2.5 && $t['expected_margin_pct'] == round((1800 - 960) / 1800 * 100, 1), json_encode([$t['expected_margin_pct'] ?? null]));
check('an unknown product stays unmatched', $O['unmatched_lines'] === 1);
check('it cannot be confirmed while a line is unmatched (422)', http('POST', "/inbound-orders/$OI/confirm", null, $rev)['status'] === 422);
check('a buyer cannot read orders (403)', http('GET', "/inbound-orders/$OI", null, $buyer)['status'] === 403);
$lines = array_map(fn($l) => ['raw_name' => $l['raw_name'], 'item_id' => $l['line_no'] === 3 ? $cuc : $l['item_id'], 'qty' => $l['line_no'] === 3 ? 0 : $l['qty'], 'unit' => $l['unit'], 'kg_per_unit' => $l['kg_per_unit'], 'customer_price' => $l['customer_price'], 'customer_price_per' => $l['customer_price_per']], $O['lines']);
$lines = array_values(array_filter($lines, fn($l) => $l['qty'] > 0));
$up = http('PUT', "/inbound-orders/$OI", ['lines' => $lines], $rev);
check('the reviewer removes the stray line; two lines, 400 kg', $up['status'] === 200 && count($up['json']['lines']) === 2 && $up['json']['total_kg'] == 400, json_encode($up['json']['error'] ?? null));
http('PUT', "/inbound-orders/$OI", ['lines' => array_merge($lines, [['raw_name' => 'Cuke Premium', 'item_id' => $cuc, 'qty' => 0, 'unit' => 'kg']])], $rev);
check('a name matched by hand is remembered for this customer', (int)$pdo->query("SELECT item_id FROM intake_aliases WHERE company_id = 1 AND customer_id = $C AND alias = 'Cuke Premium'")->fetchColumn() === (int)$cuc);
http('PUT', "/inbound-orders/$OI", ['lines' => $lines], $rev);

echo "\n== confirm → Finance and the store head are told\n";
$n0 = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM notifications')->fetchColumn();
$cf = http('POST', "/inbound-orders/$OI/confirm", null, $rev);
check('confirmed: a client order is made for 300 kg tomato and 100 kg cucumber', $cf['status'] === 200 && $cf['json']['status'] === 'Confirmed' && $cf['json']['client_order']['total_kg'] == 400 && $cf['json']['store_status'] === 'Waiting', json_encode($cf['json']['error'] ?? null));
$nt = fn($user, $type) => (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE id > $n0 AND user_id = " . $uid($user) . " AND type = '$type'")->fetchColumn();
check('Finance (the sales accountant) and the store head got a notification', $nt('fa', 'order_confirmed') === 1 && $nt('sh', 'order_store') === 1);
check('it cannot be confirmed twice (409)', http('POST', "/inbound-orders/$OI/confirm", null, $rev)['status'] === 409);
check('Finance sees the money; the store head sees quantities without prices', isset(http('GET', "/inbound-orders/$OI", null, $fin)['json']['totals']) && !isset(http('GET', "/inbound-orders/$OI", null, $store)['json']['totals']));

echo "\n== the store head\n";
$free = (float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM stock_ledger WHERE item_id = $tom")->fetchColumn();
$sc = http('GET', "/inbound-orders/$OI/store-check", null, $store)['json'];
$st = array_values(array_filter($sc['lines'], fn($l) => $l['item_id'] == $tom))[0];
check('the stock check shows what is free and the shortage per item', isset($st['free_kg'], $st['shortage_kg']) && abs($st['free_kg'] + $st['shortage_kg'] - 300) < 0.01, json_encode($st));
check('extra stock needs its reason (422); only the store head sends (403 for the reviewer)', http('POST', "/inbound-orders/$OI/store-send", ['extras' => [['item_id' => $cuc, 'extra_kg' => 50]]], $store)['status'] === 422
    && http('POST', "/inbound-orders/$OI/store-send", [], $rev)['status'] === 403);
$n1 = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM notifications')->fetchColumn();
$ss = http('POST', "/inbound-orders/$OI/store-send", ['extras' => [['item_id' => $cuc, 'extra_kg' => 50, 'reason' => 'Two more orders expected this week']], 'note' => 'Cucumber is short everywhere'], $store);
check('sent to purchasing: a purchase list is made', $ss['status'] === 200 && $ss['json']['store_status'] === 'Sent' && !empty($ss['json']['sourcing_list_id']), json_encode($ss['json']['error'] ?? null));
$LID = (int)$ss['json']['sourcing_list_id'];
check('Finance is told with the expected cost and why the extra; the purchasing head and the buyers are told', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE id > $n1 AND user_id = " . $uid('fa') . " AND type = 'purchase_list' AND body LIKE '%Two more orders%'")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE id > $n1 AND user_id = " . $uid('ph') . " AND type = 'purchase_list'")->fetchColumn() === 1 && (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE id > $n1 AND user_id = " . $uid('by') . " AND type = 'purchase_list'")->fetchColumn() === 1);
$list = http('GET', "/sourcing/$LID", null, $ph)['json'];
$lt = array_values(array_filter($list['lines'], fn($l) => $l['item_id'] == $tom))[0]; $lc = array_values(array_filter($list['lines'], fn($l) => $l['item_id'] == $cuc))[0];
check('the list: tomato the shortage, cucumber 100 + 50 for stock (with the reason), with the ceilings for the head', abs($lt['need_kg'] - $st['shortage_kg']) < 0.01 && $lc['need_kg'] == 100 && $lc['stock_extra_kg'] == 50 && $lc['extra_reason'] === 'Two more orders expected this week' && $lt['max_price_per_kg'] == 4.8, json_encode($lc));

echo "\n== the buyers\n";
$my = http('GET', '/sourcing/my', null, $buyer)['json'];
$ml = array_values(array_filter($my, fn($l) => (int)$l['id'] === $LID))[0] ?? null;
check('the buyer\'s phone lists what to buy and the price to aim for, never the ceiling, our price or the profit', $ml && isset($ml['lines'][0]['expected_price_per_kg']) && !isset($ml['lines'][0]['max_price_per_kg']) && !isset($ml['lines'][0]['sell_price_per_kg']) && !isset($ml['totals']['profit']), json_encode($ml['lines'][0] ?? null));
check('a buyer cannot assign (403); the head gives tomato to buyer 2', http('POST', "/sourcing/lines/{$lt['id']}/assign", ['buyer_id' => $uid('by')], $buyer)['status'] === 403
    && http('POST', "/sourcing/lines/{$lt['id']}/assign", ['buyer_id' => $uid('bz')], $ph)['status'] === 200);
$sup = (int)$pdo->query("SELECT id FROM suppliers WHERE company_id = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
check('the tomato is now buyer 2\'s: buyer 1 cannot buy it (403)', http('POST', "/sourcing/lines/{$lt['id']}/buy", ['supplier_id' => $sup, 'market_name' => 'Jeddah central market', 'kg' => 10, 'price_per_kg' => 4], $buyer)['status'] === 403);
$need = $lt['need_kg'];
check('buying more than the list without a reason is refused (422)', http('POST', "/sourcing/lines/{$lt['id']}/buy", ['supplier_id' => $sup, 'market_name' => 'Jeddah central market', 'kg' => $need + 50, 'price_per_kg' => 4], $buyer2)['status'] === 422);
$b1 = http('POST', "/sourcing/lines/{$lt['id']}/buy", ['supplier_id' => $sup, 'market_name' => 'Jeddah central market', 'kg' => $need + 50, 'price_per_kg' => 4.00, 'stock_price_per_kg' => 3.50, 'extra_reason' => 'Whole lot only, much better price'], $buyer2);
$bt = array_values(array_filter($b1['json']['lines'] ?? [], fn($l) => $l['item_id'] == $tom))[0]['buys'][0] ?? null;
check('the whole lot: the order part at 4.00, 50 kg extra at 3.50 waiting for the head', $b1['status'] === 200 && $bt && $bt['status'] === 'Pending' && abs($bt['kg_for_order'] - $need) < 0.01 && $bt['extra_kg'] == 50, json_encode($bt));
check('the head was told about the extra', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('ph') . " AND type = 'extra_buy'")->fetchColumn() >= 1);
check('a buyer cannot decide the extra (403); the head approves it', http('POST', "/sourcing/buys/{$bt['id']}/decide", ['action' => 'approve'], $buyer2)['status'] === 403
    && http('POST', "/sourcing/buys/{$bt['id']}/decide", ['action' => 'approve', 'note' => 'Good price, keep it'], $ph)['status'] === 200);
$mp = $pdo->query("SELECT b.market_purchase_id, p.status, l.qty_kg, l.offer_price FROM sourcing_buys b JOIN market_purchases p ON p.id = b.market_purchase_id JOIN market_purchase_lines l ON l.purchase_id = p.id WHERE b.id = {$bt['id']}")->fetch();
check('the approved buy is a market purchase offer for the whole lot at the weighted price (goes to quality → Finance → cash as before)', $mp && $mp['status'] === 'Draft' && abs($mp['qty_kg'] - ($need + 50)) < 0.01 && abs($mp['offer_price'] - round(($need * 4 + 50 * 3.5) / ($need + 50), 2)) < 0.01, json_encode($mp));
$b2 = http('POST', "/sourcing/lines/{$lc['id']}/buy", ['supplier_id' => $sup, 'market_name' => 'Farm Al-Kharj', 'kg' => 180, 'price_per_kg' => 2.40, 'extra_reason' => 'Farm sells by the truck'], $buyer);
$bc = array_values(array_filter($b2['json']['lines'] ?? [], fn($l) => $l['item_id'] == $cuc))[0]['buys'][0] ?? null;
check('cucumber 180 kg: 100 for the order, 50 for stock (asked by the store), 30 extra waiting', $bc && $bc['kg_for_order'] == 100 && $bc['kg_for_stock'] == 80 && $bc['extra_kg'] == 30 && $bc['status'] === 'Pending', json_encode($bc));
http('POST', "/sourcing/buys/{$bc['id']}/decide", ['action' => 'reject', 'note' => 'Stock is enough'], $ph);
$bc2 = $pdo->query("SELECT kg_for_stock, extra_kg, status FROM sourcing_buys WHERE id = {$bc['id']}")->fetch();
check('the head rejects the extra: only the 150 kg asked for are kept', $bc2['status'] === 'Approved' && $bc2['kg_for_stock'] == 50 && $bc2['extra_kg'] == 0, json_encode($bc2));

echo "\n== the result for the head\n";
$fin2 = http('GET', "/sourcing/$LID", null, $ph)['json'];
$revExp = round($need * 6 + 100 * 4, 2); $costExp = round($need * 4 + 100 * 2.4, 2);
check('the list is bought; revenue (order kg × our price) − cost (order kg × paid) = the profit', $fin2['status'] === 'Done' && $fin2['totals']['revenue_bought'] == $revExp && $fin2['totals']['order_cost'] == $costExp && $fin2['totals']['profit'] == round($revExp - $costExp, 2), json_encode($fin2['totals']));
check('the stock part is costed apart (50 × 3.50 + 50 × 2.40)', $fin2['totals']['stock_cost'] == round(50 * 3.5 + 50 * 2.4, 2));
check('a buyer reading the list sees no profit', !isset(http('GET', "/sourcing/$LID", null, $buyer)['json']['totals']['profit']));
check('the head was told that the list is bought', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('ph') . " AND type = 'list_done'")->fetchColumn() >= 1);

echo "\n== an order by e-mail with a PDF (read in process)\n";
$cfg = __DIR__ . '/../../deploy/test_config_fresh.php';
$pdfText = "BT /F1 12 Tf 50 750 Td ($tomName 12 box 85) Tj ET\nBT /F1 12 Tf 50 730 Td (Total 1020) Tj ET";
$pdf = "%PDF-1.4\n1 0 obj << /Length " . strlen($pdfText) . " >>\nstream\n$pdfText\nendstream\nendobj\n%%EOF";
$raw = "From: Orders <orders@chain$u.test>\r\nSubject: Purchase order PO-E$u\r\nMessage-ID: <po-e$u@chain.test>\r\nDate: " . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"XX\"\r\n\r\n--XX\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nPlease deliver Thursday.\r\n--XX\r\nContent-Type: application/pdf; name=\"po.pdf\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"po.pdf\"\r\n\r\n" . chunk_split(base64_encode($pdf)) . "--XX--\r\n";
$script = '<?php putenv("ALANAD_CONFIG=' . addslashes($cfg) . '"); require "' . addslashes($cfg) . '"; require "' . addslashes(__DIR__ . '/../helpers.php') . '"; require "' . addslashes(__DIR__ . '/../core/mailbox.php') . '";
$m = mb_parse(base64_decode($argv[1])); echo json_encode(["from" => $m["from"], "pdfs" => count($m["pdfs"]), "text" => $m["text"], "ids" => mb_take(1, $m), "again" => mb_take(1, $m)]);';
file_put_contents($tmp = sys_get_temp_dir() . "/mb_$u.php", $script);
$res = json_decode(shell_exec('"' . PHP_BINARY . '" ' . escapeshellarg($tmp) . ' ' . escapeshellarg(base64_encode($raw))), true); @unlink($tmp);
check('the e-mail is parsed: sender, text and one PDF', ($res['pdfs'] ?? 0) === 1 && str_contains($res['from'] ?? '', "orders@chain$u.test") && str_contains($res['text'] ?? '', 'Thursday'), json_encode($res));
$EI = (int)($res['ids'][0] ?? 0);
$e = $EI ? http('GET', "/inbound-orders/$EI", null, $rev)['json'] : [];
check('it became an incoming order for the right customer (by the sender address), read from the PDF text: 12 boxes of tomato at 85', ($e['customer_id'] ?? 0) == $C && $e['source'] === 'email' && $e['extraction'] === 'text' && count($e['lines']) === 1 && $e['lines'][0]['qty'] == 12 && (int)$e['lines'][0]['item_id'] === (int)$tom && $e['lines'][0]['customer_price'] == 85, json_encode($e['lines'] ?? $e));
check('the same message is never taken twice', ($res['again'] ?? null) === []);
check('the PDF can be opened from the order', http('GET', "/inbound-orders/$EI/file", null, $rev, null, null, true)['status'] === 200);
check('the reviewer was told a new order arrived', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . $uid('or') . " AND type = 'order_in'")->fetchColumn() >= 1);
check('a rejected order needs a reason (422) and is then closed', http('POST', "/inbound-orders/$EI/reject", [], $rev)['status'] === 422 && http('POST', "/inbound-orders/$EI/reject", ['reason' => 'Duplicate of PO-' . $u], $rev)['json']['status'] === 'Rejected');
check('fetching mail without a reachable server answers clearly (502), nothing breaks', http('POST', '/inbound-orders/fetch-mail', null, $rev)['status'] === 502);
finish();
