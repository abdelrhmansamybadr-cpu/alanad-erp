<?php
// Finance step 1 (suite 20): receivables — due dates, customer receipts (maker != checker), credit notes (ZATCA 381 on the shared chain),
// customer statement, ageing, the credit-limit check on client orders, and company isolation.
//   php hostinger/api/tests/phase20_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8200/api', '/');
$pdo  = new PDO($argv[2] ?? 'mysql:host=127.0.0.1;port=3410;dbname=alanad_fresh;charset=utf8mb4', $argv[3] ?? 'root', $argv[4] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pass = 0; $fail = 0; $fails = [];
function http(string $m, string $path, ?array $body = null, ?string $tok = null, ?int $company = null, ?int $branch = null, bool $raw = false): array {
    global $base;
    $ch = curl_init($base . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) $h[] = "Authorization: Bearer $tok";
    if ($company) $h[] = "X-Company-Id: $company";
    if ($branch) $h[] = "X-Branch-Id: $branch";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = curl_exec($ch); $st = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['status' => $st, 'json' => $raw ? null : json_decode($out, true), 'raw' => $out];
}
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail, $fails;
    if ($ok) { $pass++; echo "  ok   $name\n"; } else { $fail++; $fails[] = $name; echo "  FAIL $name $detail\n"; }
}
function login(string $e, string $p): ?string { return http('POST', '/auth/login', ['email' => $e, 'password' => $p])['json']['token'] ?? null; }
$near = fn($a, $b) => abs((float)$a - (float)$b) < 0.006;

$u = substr((string)time(), -6);
$admin = login('admin@manzuma.com', 'password');
$role = fn(string $k) => (int)$pdo->query("SELECT id FROM roles WHERE role_key = '$k' AND company_id IS NULL")->fetchColumn();
foreach ([["ra_$u@x.com", $role('sales_accountant')], ["rm_$u@x.com", 2], ["rn_$u@x.com", 2], ["rv_$u@x.com", 4]] as [$e, $r]) http('POST', '/users', ['name' => $e, 'email' => $e, 'password' => 'Strong-Pass-123', 'role_id' => $r], $admin);
$acct = login("ra_$u@x.com", 'Strong-Pass-123'); $mgr = login("rm_$u@x.com", 'Strong-Pass-123'); $mgr2 = login("rn_$u@x.com", 'Strong-Pass-123'); $viewer = login("rv_$u@x.com", 'Strong-Pass-123');
$set = fn(array $s) => http('PUT', '/settings', $s, $admin);
$set(['dispatch.require_invoice_before_exit' => false, 'dispatch.require_load_check' => false, 'sales.approval_above_kg' => 0, 'finance.vat_rate_pct' => 15,
      'finance.closed_until' => '', 'finance.receipt_approval' => true, 'finance.credit_check' => 'block', 'finance.customer_terms_days' => 30]);
$pdo->exec("UPDATE companies SET vat_number = '300000000000003', legal_name = 'Al Anad National Co' WHERE id = 1");
$B1 = (int)http('POST', '/company-branches', ['code' => "RB$u", 'name_en' => "AR branch $u"], $admin)['json']['id'];
$tom = http('POST', '/items', ['code' => "RT$u", 'name' => "AR Tomato $u", 'shelf_life_days' => 7], $admin)['json']['id'];
$wh = http('POST', '/warehouses', ['code' => "RW$u", 'name' => "AR WH $u", 'type' => 'cold', 'branch_id' => $B1], $admin)['json']['id'];
$room = http('POST', '/cold-rooms', ['warehouse_id' => $wh, 'code' => "RR$u", 'name' => "AR room $u", 'temp_min' => 2, 'temp_max' => 8], $admin)['json']['id'];
http('POST', '/stock/receive', ['item_id' => $tom, 'qty' => 5000, 'cold_room_id' => $room, 'expiry_date' => date('Y-m-d', strtotime('+6 days')), 'batch_no' => "RA$u", 'grade' => 'A', 'unit_cost' => 3.0], $admin, null, $B1);
$custA = http('POST', '/customers', ['name' => "AR Client A $u", 'code' => "RA$u", 'tax_id' => '300000000000003'], $admin)['json']['id'];
$custB = http('POST', '/customers', ['name' => "AR Client B $u", 'code' => "RB$u", 'payment_terms' => 'Net 45'], $admin)['json']['id'];
$custC = http('POST', '/customers', ['name' => "AR Client C $u", 'code' => "RC$u", 'credit_limit' => 1000], $admin)['json']['id'];
http('POST', '/sales-prices', ['item_id' => $tom, 'grade' => 'A', 'price_per_kg' => 5.00], $acct);
/** pack $kg for a customer, ship it, load it and invoice it: returns the invoice */
$invoice = function (int $cust, float $kg) use ($admin, $acct, $tom, $B1) {
    $k = http('POST', '/pack-orders', ['item_id' => $tom, 'required_kg' => $kg, 'customer_id' => $cust, 'branch_id' => $B1], $admin)['json']['id'];
    http('POST', "/pack-orders/$k/decide", ['box_kg' => 2], $admin); http('POST', "/pack-orders/$k/start", null, $admin);
    $units = http('POST', "/pack-orders/$k/pack", ['boxes_packed' => (int)round($kg / 2)], $admin)['json']['units'];
    $pal = array_values(array_filter($units, fn($x) => $x['kind'] === 'pallet'));
    $ids = $pal ? [$pal[0]['id']] : array_column($units, 'id');
    $s = (int)http('POST', '/shipments', ['unit_ids' => $ids, 'customer_id' => $cust], $admin)['json']['id'];
    http('POST', "/shipments/$s/load", ['codes' => []], $admin);
    $r = http('POST', "/shipments/$s/invoice", [], $acct);
    return $r['json']['invoice'] ?? ['error' => $r['json']['error'] ?? $r['raw']];
};
$tb = function (string $code) use ($admin) { foreach (http('GET', '/finance-reports/trial-balance', null, $admin)['json']['rows'] as $r) if ($r['code'] === $code) return $r['balance']; return 0.0; };

echo "\n== due dates on sales invoices\n";
$I1 = $invoice($custA, 400);      // 400 x 5 = 2000 + 300 = 2300
$I2 = $invoice($custA, 100);      // 500 + 75 = 575
$IB = $invoice($custB, 200);      // 1000 + 150 = 1150
check('invoices are issued (2,300 / 575 / 1,150)', $near($I1['total'] ?? 0, 2300) && $near($I2['total'] ?? 0, 575) && $near($IB['total'] ?? 0, 1150), json_encode([$I1['error'] ?? null, $I2['error'] ?? null, $IB['error'] ?? null]));
$d = fn($i) => $pdo->query("SELECT due_date FROM sales_invoices WHERE id = " . (int)$i['id'])->fetchColumn();
check('the due date is 30 days after the invoice (default terms)', $d($I1) === date('Y-m-d', strtotime('+30 days')));
check('a customer with "Net 45" terms gets 45 days', $d($IB) === date('Y-m-d', strtotime('+45 days')));
check('the receivable line in the ledger names the customer', (int)$pdo->query("SELECT l.customer_id FROM gl_lines l JOIN sales_invoices s ON s.gl_entry_id = l.entry_id WHERE s.id = {$I1['id']} AND l.debit > 0 LIMIT 1")->fetchColumn() === (int)$custA);
$open = http('GET', "/finance-reports/customer-open?customer_id=$custA", null, $acct)['json'];
check('the customer\'s open invoices are listed oldest due first', count($open) === 2 && $open[0]['id'] === (int)$I1['id'] && $near($open[0]['open_amount'], 2300));

echo "\n== customer receipts\n";
$arBefore = $tb('1210'); $bankBefore = $tb('1110');
check('a read-only user cannot enter a receipt (403)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 100], $viewer)['status'] === 403);
check('a receipt cannot be more than the customer owes (422)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 5000], $acct)['status'] === 422);
check('a cheque needs its number (422)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 100, 'method' => 'cheque'], $acct)['status'] === 422);
check('another customer\'s invoice cannot be settled (422)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 100, 'allocations' => [['invoice_id' => $IB['id'], 'amount' => 100]]], $acct)['status'] === 422);
check('allocations must add up to the amount (422)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 300, 'allocations' => [['invoice_id' => $I1['id'], 'amount' => 200]]], $acct)['status'] === 422);
check('a receipt cannot be dated in the future (422)', http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 100, 'date' => date('Y-m-d', strtotime('+3 days'))], $acct)['status'] === 422);
$r1 = http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 2500, 'reference' => "TRF-$u"], $acct);
check('2,500 with no allocation goes to the oldest due first: 2,300 to the first invoice, 200 to the second', $r1['status'] === 201 && $r1['json']['status'] === 'Pending' && count($r1['json']['allocations']) === 2
    && $near($r1['json']['allocations'][0]['amount'], 2300) && $near($r1['json']['allocations'][1]['amount'], 200) && str_starts_with($r1['json']['number'], 'RCT-'), json_encode($r1['json']));
$R1 = (int)$r1['json']['id'];
check('while it waits, the invoice is not paid yet but the money is no longer free to receive twice (422)', $near($pdo->query("SELECT paid_amount FROM sales_invoices WHERE id = {$I1['id']}")->fetchColumn(), 0)
    && http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 400], $acct)['status'] === 422);
check('the person who entered it cannot approve it (403), nor can a read-only user', http('POST', "/ar-receipts/$R1/decide", ['action' => 'approve'], $acct)['status'] === 403 && http('POST', "/ar-receipts/$R1/decide", ['action' => 'approve'], $viewer)['status'] === 403);
$ap = http('POST', "/ar-receipts/$R1/decide", ['action' => 'approve'], $mgr);
check('a manager approves: it is posted with a journal entry', $ap['status'] === 200 && $ap['json']['status'] === 'Posted' && !empty($ap['json']['entry_number']), json_encode($ap['json']));
check('the invoices show what was paid (2,300 and 200)', $near($pdo->query("SELECT paid_amount FROM sales_invoices WHERE id = {$I1['id']}")->fetchColumn(), 2300) && $near($pdo->query("SELECT paid_amount FROM sales_invoices WHERE id = {$I2['id']}")->fetchColumn(), 200));
check('the ledger: bank +2,500, receivables -2,500', $near($tb('1110') - $bankBefore, 2500) && $near($arBefore - $tb('1210'), 2500));
check('a posted receipt cannot be decided again (409)', http('POST', "/ar-receipts/$R1/decide", ['action' => 'reject', 'reason_code' => 'other', 'note' => 'x'], $mgr)['status'] === 409);
$r2 = (int)http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 375, 'method' => 'cash'], $acct)['json']['id'];
check('a rejection needs a reason from the list (422)', http('POST', "/ar-receipts/$r2/decide", ['action' => 'reject'], $mgr)['status'] === 422);
check('rejected with a reason: the money is free again', http('POST', "/ar-receipts/$r2/decide", ['action' => 'reject', 'reason_code' => 'not_in_bank'], $mgr)['json']['status'] === 'Rejected'
    && $near(http('GET', "/finance-reports/customer-open?customer_id=$custA", null, $acct)['json'][0]['free_amount'], 375));
$set(['finance.receipt_approval' => false]);
$r3 = http('POST', '/ar-receipts', ['customer_id' => $custA, 'amount' => 375, 'method' => 'cash'], $acct);
check('with receipt approval switched off a receipt posts at once, into the cash account', $r3['json']['status'] === 'Posted' && ($r3['json']['bank_account']['code'] ?? '') === '1120', json_encode($r3['json']));
$set(['finance.receipt_approval' => true]);
check('the customer now owes nothing on those two invoices', count(http('GET', "/finance-reports/customer-open?customer_id=$custA", null, $acct)['json']) === 0);
$set(['finance.closed_until' => date('Y-m-d', strtotime('-1 day'))]);
check('a receipt dated inside a closed period is refused (409)', http('POST', '/ar-receipts', ['customer_id' => $custB, 'amount' => 100, 'date' => date('Y-m-d', strtotime('-2 days'))], $acct)['status'] === 409);
$set(['finance.closed_until' => '']);

echo "\n== credit notes\n";
$room = http('GET', "/ar-credit-notes/room?invoice_id={$IB['id']}", null, $acct)['json'];
$L = (int)$room['lines'][0]['id'];
check('the room shows what can still be credited (1,000 ex VAT on 200 kg)', count($room['lines']) === 1 && $near($room['lines'][0]['room'], 1000));
check('a reason is required (422)', http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'lines' => [['invoice_line_id' => $L, 'amount' => 100]]], $acct)['status'] === 422);
check('no more than the line was invoiced (422 for 1,200)', http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'reason' => 'x', 'lines' => [['invoice_line_id' => $L, 'amount' => 1200]]], $acct)['status'] === 422);
check('no more kilograms than were invoiced (422 for 250 kg)', http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'reason' => 'x', 'lines' => [['invoice_line_id' => $L, 'kg' => 250]]], $acct)['status'] === 422);
check('a line of another invoice is refused (422)', http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'reason' => 'x', 'lines' => [['invoice_line_id' => 999999, 'amount' => 10]]], $acct)['status'] === 422);
$c1 = http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'kind' => 'allowance', 'reason' => 'Soft tomatoes on arrival', 'lines' => [['invoice_line_id' => $L, 'amount' => 100]]], $acct);
check('a 100 allowance: VAT 15, total 115, waiting, not yet on the ZATCA chain', $c1['status'] === 201 && $near($c1['json']['total'], 115) && $near($c1['json']['vat_amount'], 15) && $c1['json']['status'] === 'Pending' && $c1['json']['icv'] === null, json_encode($c1['json']));
$C1 = (int)$c1['json']['id'];
check('the person who entered it cannot approve it (403)', http('POST', "/ar-credit-notes/$C1/decide", ['action' => 'approve'], $acct)['status'] === 403);
check('the XML exists only after approval (409)', http('GET', "/ar-credit-notes/$C1/xml", null, $acct)['status'] === 409);
[$lastIcv, $lastHash] = $pdo->query("SELECT icv, invoice_hash FROM (SELECT icv, invoice_hash FROM sales_invoices WHERE company_id = 1 UNION ALL SELECT icv, invoice_hash FROM ar_credit_notes WHERE company_id = 1 AND icv IS NOT NULL) t ORDER BY icv DESC LIMIT 1")->fetch(PDO::FETCH_NUM);
$vatBefore = http('GET', '/finance-reports/vat-return?from=' . date('Y-m-01') . '&to=' . date('Y-m-t'), null, $admin)['json']['output_vat'];
$retBefore = $tb('4150');
$ok = http('POST', "/ar-credit-notes/$C1/decide", ['action' => 'approve'], $mgr);
$cn = $ok['json'];
check('approved: issued on the same ZATCA chain (next counter, previous hash)', $ok['status'] === 200 && $cn['status'] === 'Approved' && (int)$cn['icv'] === (int)$lastIcv + 1 && $cn['pih'] === $lastHash, json_encode($cn));
$xml = http('GET', "/ar-credit-notes/$C1/xml", null, $acct, null, null, true)['raw'];
check('the XML is a ZATCA credit note (381) that points to the invoice and gives the reason', @simplexml_load_string($xml) !== false && strpos($xml, '>381</cbc:InvoiceTypeCode>') !== false
    && strpos($xml, '<cac:BillingReference><cac:InvoiceDocumentReference><cbc:ID>' . $IB['number'] . '</cbc:ID>') !== false && strpos($xml, 'Soft tomatoes on arrival') !== false && strpos($xml, '115.00') !== false);
check('the stored hash is the SHA-256 of that XML', base64_encode(hash('sha256', $xml, true)) === $cn['invoice_hash']);
check('the ledger: sales returns +100, VAT output -15 in the VAT return, the invoice is credited 115', $near($tb('4150') - $retBefore, -100)
    && $near($vatBefore - http('GET', '/finance-reports/vat-return?from=' . date('Y-m-01') . '&to=' . date('Y-m-t'), null, $admin)['json']['output_vat'], 15)
    && $near($pdo->query("SELECT credited_amount FROM sales_invoices WHERE id = {$IB['id']}")->fetchColumn(), 115));
$I4 = $invoice($custB, 50);
check('the next sales invoice continues the chain after the credit note', (int)$pdo->query("SELECT icv FROM sales_invoices WHERE id = {$I4['id']}")->fetchColumn() === (int)$cn['icv'] + 1
    && $pdo->query("SELECT pih FROM sales_invoices WHERE id = {$I4['id']}")->fetchColumn() === $cn['invoice_hash']);
$c2 = http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'kind' => 'return', 'reason' => 'Returned in full', 'full' => true], $acct);
check('a full credit takes only what is left: 900 + 135 = 1,035', $c2['status'] === 201 && $near($c2['json']['total'], 1035), json_encode($c2['json']));
check('while it waits, nothing more can be credited on that line (422)', http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'reason' => 'x', 'lines' => [['invoice_line_id' => $L, 'amount' => 1]]], $acct)['status'] === 422);
http('POST', "/ar-credit-notes/{$c2['json']['id']}/decide", ['action' => 'approve'], $mgr2);
check('after both notes the invoice is fully credited, and a further full credit is refused (409)', $near($pdo->query("SELECT total - paid_amount - credited_amount FROM sales_invoices WHERE id = {$IB['id']}")->fetchColumn(), 0)
    && http('POST', '/ar-credit-notes', ['invoice_id' => $IB['id'], 'reason' => 'x', 'full' => true], $acct)['status'] === 409);

echo "\n== statement and ageing\n";
$st = http('GET', "/finance-reports/customer-statement?customer_id=$custB", null, $acct)['json'];
check('customer B\'s statement: 2 invoices, 2 credit notes, balance = only the last invoice (287.50)', count($st['rows']) === 4 && $near($st['balance'], 287.5) && $near($st['balance'], $I4['total']), json_encode($st));
$pdo->exec("UPDATE sales_invoices SET due_date = DATE_SUB(CURDATE(), INTERVAL 40 DAY) WHERE id = {$I4['id']}");
$ag = http('GET', '/finance-reports/ar-aging', null, $acct)['json'];
$rowB = array_values(array_filter($ag['customers'], fn($c) => $c['customer_id'] === (int)$custB))[0] ?? null;
check('ageing puts customer B\'s 287.50 in the 31-60 days column', $rowB && $near($rowB['d31_60'], 287.5) && $near($rowB['total'], 287.5), json_encode($rowB));
$sum = http('GET', '/finance-reports/summary', null, $acct)['json'];
check('the finance summary carries receivables, overdue and the month\'s collections', isset($sum['receivables_open'], $sum['receivables_overdue'], $sum['collected_month'], $sum['receipts_pending']) && $sum['receivables_overdue'] >= 287.5 && $sum['collected_month'] >= 2875);

echo "\n== credit limit on client orders\n";
$IC = $invoice($custC, 100);      // customer C (limit 1,000) owes 575
$co = (int)http('POST', '/client-orders', ['customer_id' => $custC, 'branch_id' => $B1, 'lines' => [['item_id' => $tom, 'qty_kg' => 100]]], $admin)['json']['id'];
$det = http('GET', "/client-orders/$co", null, $admin)['json'];
check('the order shows the credit check: owes 575 + this order about 575 > limit 1,000', $det['credit']['checked'] && $det['credit']['over_limit'] && $near($det['credit']['open_balance'], 575) && $near($det['credit']['order_value'], 575), json_encode($det['credit'] ?? null));
$rs = http('POST', "/client-orders/$co/reserve", null, $admin);
check('stock is not reserved over the limit (409, names the limit)', $rs['status'] === 409 && stripos($rs['json']['error'], 'credit limit') !== false, json_encode($rs['json']));
check('the person who entered the order cannot approve the credit (403)', http('POST', "/client-orders/$co/credit-approve", ['note' => 'ok'], $admin)['status'] === 403);
check('a note is required (422)', http('POST', "/client-orders/$co/credit-approve", [], $mgr)['status'] === 422);
check('Finance approves with a note, and the stock is then reserved', http('POST', "/client-orders/$co/credit-approve", ['note' => 'Pays every Thursday'], $mgr)['status'] === 200
    && in_array(http('POST', "/client-orders/$co/reserve", null, $admin)['json']['status'] ?? '', ['Reserved', 'Short'], true));
$small = (int)http('POST', '/client-orders', ['customer_id' => $custC, 'branch_id' => $B1, 'lines' => [['item_id' => $tom, 'qty_kg' => 10]]], $admin)['json']['id'];
check('an order within the limit needs no approval (409 on approve) and reserves directly', http('POST', "/client-orders/$small/credit-approve", ['note' => 'x'], $mgr)['status'] === 409
    && http('POST', "/client-orders/$small/reserve", null, $admin)['status'] === 200);
$set(['finance.credit_check' => 'warn']);
$co3 = (int)http('POST', '/client-orders', ['customer_id' => $custC, 'branch_id' => $B1, 'lines' => [['item_id' => $tom, 'qty_kg' => 300]]], $admin)['json']['id'];
check('with the check on "warn" the order is flagged but stock is reserved', http('GET', "/client-orders/$co3", null, $admin)['json']['credit']['over_limit'] === true && http('POST', "/client-orders/$co3/reserve", null, $admin)['status'] === 200);
$set(['finance.credit_check' => 'block']);

echo "\n== the books stay balanced, companies stay apart\n";
check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
$co2 = (int)$pdo->query("SELECT id FROM companies WHERE id <> 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$co2) { $pdo->exec("INSERT INTO companies (name_en, name_ar, code) VALUES ('Other Co $u', 'شركة أخرى', 'OC$u')"); $co2 = (int)$pdo->lastInsertId(); }
$adminId = (int)$pdo->query("SELECT id FROM users WHERE email = 'admin@manzuma.com'")->fetchColumn();
$pdo->exec("INSERT IGNORE INTO user_companies (user_id, company_id) VALUES ($adminId, $co2)");
check('another company cannot read, approve or list this company\'s receipts and credit notes (404 / empty)', http('GET', "/ar-receipts/$R1", null, $admin, $co2)['status'] === 404 && http('POST', "/ar-credit-notes/$C1/decide", ['action' => 'approve'], $admin, $co2)['status'] === 404
    && count(http('GET', '/ar-receipts', null, $admin, $co2)['json']) === 0 && count(http('GET', '/ar-credit-notes', null, $admin, $co2)['json']) === 0);

echo "\n------------------------------------\n$pass passed, $fail failed\n";
foreach ($fails as $f) echo "  - $f\n";
exit($fail ? 1 : 0);
