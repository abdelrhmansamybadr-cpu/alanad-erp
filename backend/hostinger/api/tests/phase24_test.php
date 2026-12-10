<?php
// Finance parity (suite 24): opening balances, cost centres, advances (customer / supplier) and applying them, refunds, write-offs,
// supplier debit notes, dual approval, recurring entries, follow-ups, zakat, end-of-service provision, account ledger.
//   php hostinger/api/tests/phase24_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$mainBank = (int)$pdo->query("SELECT t.id FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.company_id = 1 AND a.system_key = 'bank'")->fetchColumn();
$bankGl = $acctId('bank'); $today = date('Y-m-d');
$set(['finance.dual_approval_above' => 50000]);

echo "\n== opening balances\n";
$oe = $tb('3900');
check('the control accounts cannot take an opening balance directly (422)', http('POST', '/opening-balances/accounts', ['date' => $today, 'lines' => [['account_id' => $acctId('ar_customers'), 'debit' => 10]]], $mgr)['status'] === 422);
check('a read-only user cannot enter opening balances (403)', http('POST', '/opening-balances/accounts', ['date' => $today, 'lines' => [['account_id' => $bankGl, 'debit' => 10]]], $viewer)['status'] === 403);
$ob = http('POST', '/opening-balances/accounts', ['date' => $today, 'lines' => [['account_id' => $acctId('cash'), 'debit' => 2000], ['account_id' => $acctId('fa_cost'), 'debit' => 8000]]], $mgr);
check('account balances: the 10,000 difference goes to opening balance equity', $ob['status'] === 201 && $near($tb('3900') - $oe, 10000), json_encode($ob['json']));
$oc = http('POST', '/opening-balances/customers', ['date' => $today, 'customer_id' => $cust, 'number' => 'OLD-77', 'amount' => 3000, 'due_date' => date('Y-m-d', strtotime('-45 days'))], $mgr);
$OC = array_values(array_filter($oc['json'] ?? [], fn($i) => str_contains($i['number'], 'OLD-77')))[0] ?? null;
check('an unpaid customer invoice from the old system is an open item (3,000, overdue)', $oc['status'] === 201 && $OC && $near($OC['open_amount'], 3000) && $OC['overdue_days'] >= 45, json_encode($oc['json']));
check('it is not on the ZATCA chain and not in the sales list or VAT sales', $pdo->query("SELECT icv IS NULL AND invoice_type = 'opening' FROM sales_invoices WHERE id = {$OC['id']}")->fetchColumn() == 1
    && !array_filter(http('GET', '/sales-invoices', null, $admin)['json'], fn($i) => $i['id'] === $OC['id']));
$sup = (int)$pdo->query("SELECT id FROM suppliers WHERE company_id = 1 ORDER BY id LIMIT 1")->fetchColumn();
$os = http('POST', '/opening-balances/suppliers', ['date' => $today, 'supplier_id' => $sup, 'number' => "SUP-OLD-$u", 'amount' => 60000], $mgr);
check('an unpaid supplier invoice from the old system: approved and open (60,000)', $os['status'] === 201 && $os['json']['status'] === 'Approved' && $near($os['json']['open_amount'], 60000), json_encode($os['json']));
$OS = (int)$os['json']['id'];
check('the same supplier invoice number twice is refused (409)', http('POST', '/opening-balances/suppliers', ['date' => $today, 'supplier_id' => $sup, 'number' => "SUP-OLD-$u", 'amount' => 1], $mgr)['status'] === 409);

echo "\n== two approvals above 50,000\n";
$pay = http('POST', '/ap-payments', ['supplier_id' => $sup, 'amount' => 60000, 'allocations' => [['invoice_id' => $OS, 'amount' => 60000]], 'bank_account_id' => $bankGl], $acct === null ? $admin : $mgr)['json'];
$a1 = http('POST', "/ap-payments/{$pay['id']}/decide", ['action' => 'approve'], $mgr2)['json'];
check('the first approval is only recorded: still waiting', $a1['status'] === 'Pending' && !empty($a1['first_approved_by']), json_encode($a1));
check('the same person cannot give the second approval (403)', http('POST', "/ap-payments/{$pay['id']}/decide", ['action' => 'approve'], $mgr2)['status'] === 403);
check('a second, different approver posts it', http('POST', "/ap-payments/{$pay['id']}/decide", ['action' => 'approve'], $admin)['json']['status'] === 'Posted');

echo "\n== customer advance, applied later, then refunded\n";
$adv = http('POST', '/ar-receipts', ['customer_id' => $cust, 'amount' => 5000, 'on_account' => true, 'reference' => "ADV-$u"], $acct)['json'];
check('an advance with no invoice is accepted: 5,000 unapplied', ($adv['status'] ?? '') === 'Pending' && $near($pdo->query("SELECT unapplied_amount FROM ar_receipts WHERE id = {$adv['id']}")->fetchColumn(), 5000), json_encode($adv));
check('an advance needs a named customer (422)', http('POST', '/ar-receipts', ['customer_name' => 'Walk in', 'amount' => 10, 'on_account' => true], $acct)['status'] === 422);
check('it cannot be applied before it is posted (409)', http('POST', "/ar-receipts/{$adv['id']}/apply", ['allocations' => [['invoice_id' => $OC['id'], 'amount' => 100]]], $acct)['status'] === 409);
http('POST', "/ar-receipts/{$adv['id']}/decide", ['action' => 'approve'], $mgr);
check('applying more than is unapplied is refused (422)', http('POST', "/ar-receipts/{$adv['id']}/apply", ['allocations' => [['invoice_id' => $OC['id'], 'amount' => 3000]], ], $acct)['status'] === 200
    && http('POST', "/ar-receipts/{$adv['id']}/apply", ['allocations' => [['invoice_id' => $OC['id'], 'amount' => 1]]], $acct)['status'] === 422);
check('3,000 applied: the old invoice is paid, 2,000 still unapplied', $near($pdo->query("SELECT total - paid_amount FROM sales_invoices WHERE id = {$OC['id']}")->fetchColumn(), 0) && $near($pdo->query("SELECT unapplied_amount FROM ar_receipts WHERE id = {$adv['id']}")->fetchColumn(), 2000));
check('a refund above what the company owes the customer is refused (422)', http('POST', '/ar-refunds', ['customer_id' => $cust, 'amount' => 999999, 'account_id' => $mainBank, 'reason' => 'x'], $mgr)['status'] === 422);
$rf = http('POST', '/ar-refunds', ['customer_id' => $cust, 'amount' => 2000, 'account_id' => $mainBank, 'reason' => 'Order cancelled'], $mgr)['json'];
$bank0 = $tb((string)$pdo->query("SELECT code FROM gl_accounts WHERE id = $bankGl")->fetchColumn());
check('the refund is approved by another person: the bank pays 2,000 and the advance is used up', http('POST', "/ar-refunds/{$rf['id']}/decide", ['action' => 'approve'], $mgr2)['json']['status'] === 'Posted'
    && $near($bank0 - $tb((string)$pdo->query("SELECT code FROM gl_accounts WHERE id = $bankGl")->fetchColumn()), 2000) && $near($pdo->query("SELECT unapplied_amount FROM ar_receipts WHERE id = {$adv['id']}")->fetchColumn(), 0));
$st = http('GET', "/finance-reports/customer-statement?customer_id=$cust", null, $acct)['json'];
check('the statement shows the refund', count(array_filter($st['rows'], fn($r) => $r['kind'] === 'refund')) === 1);

echo "\n== write-off and supplier debit note\n";
$I = $invoice($cust, 100);                                  // 575
check('a write-off needs the reason (422) and cannot exceed the open amount (422)', http('POST', '/ar-write-offs', ['invoice_id' => $I['id'], 'amount' => 10], $acct)['status'] === 422
    && http('POST', '/ar-write-offs', ['invoice_id' => $I['id'], 'amount' => 600, 'reason' => 'x'], $acct)['status'] === 422);
$wo = http('POST', '/ar-write-offs', ['invoice_id' => $I['id'], 'amount' => 575, 'reason' => 'Customer closed down'], $acct)['json'];
$bd = $tb('5800');
check('approved: bad debts +575 and the invoice is settled', http('POST', "/ar-write-offs/{$wo['id']}/decide", ['action' => 'approve'], $mgr)['json']['status'] === 'Posted' && $near($tb('5800') - $bd, 575)
    && $near($pdo->query("SELECT total - paid_amount - credited_amount FROM sales_invoices WHERE id = {$I['id']}")->fetchColumn(), 0));
$os2 = http('POST', '/opening-balances/suppliers', ['date' => $today, 'supplier_id' => $sup, 'number' => "SUP-OLD2-$u", 'amount' => 1000], $mgr)['json'];
$dn = http('POST', '/ap-debit-notes', ['invoice_id' => $os2['id'], 'amount' => 400, 'reason' => '20 crates returned'], $mgr);
check('a supplier debit note of 400 (the old invoice had no VAT)', $dn['status'] === 201 && $near($dn['json']['total'], 400), json_encode($dn['json']));
$pr = $tb('5210');
check('approved: the supplier invoice has 600 left, purchase returns 400', http('POST', "/ap-debit-notes/{$dn['json']['id']}/decide", ['action' => 'approve'], $mgr2)['json']['status'] === 'Approved'
    && $near(http('GET', "/ap-invoices/{$os2['id']}", null, $mgr)['json']['open_amount'], 600) && $near($pr - $tb('5210'), 400));
check('the supplier statement lists the debit note', count(array_filter(http('GET', "/finance-reports/statement?supplier_id=$sup", null, $mgr)['json']['rows'], fn($r) => $r['kind'] === 'debit_note')) >= 1);
$sadv = http('POST', '/ap-payments', ['supplier_id' => $sup, 'amount' => 500, 'on_account' => true], $mgr)['json'];
http('POST', "/ap-payments/{$sadv['id']}/decide", ['action' => 'approve'], $mgr2);
check('a supplier advance of 500 applied to the rest of that invoice', http('POST', "/ap-payments/{$sadv['id']}/apply", ['allocations' => [['invoice_id' => $os2['id'], 'amount' => 500]]], $mgr)['status'] === 200
    && $near(http('GET', "/ap-invoices/{$os2['id']}", null, $mgr)['json']['open_amount'], 100));

echo "\n== cost centres and recurring entries\n";
$cc = http('POST', '/cost-centers', ['code' => "CC$u", 'name' => "Jeddah plant $u"], $admin)['json']['id'] ?? null;
check('a cost centre', (bool)$cc);
check('an unknown cost centre on an entry is refused (422)', http('POST', '/gl-entries', ['description' => 'x', 'lines' => [['account_id' => $acctId('general_expense'), 'debit' => 1, 'cost_center_id' => 999999], ['account_id' => $bankGl, 'credit' => 1]]], $mgr)['status'] === 422);
$rj = http('POST', '/recurring-journals', ['name' => "Rent $u", 'description' => 'Warehouse rent', 'frequency' => 'monthly', 'start_date' => date('Y-m-d', strtotime('first day of -2 month')),
    'lines' => [['account_id' => $acctId('general_expense'), 'debit' => 1000, 'cost_center_id' => $cc], ['account_id' => $bankGl, 'credit' => 1000]]], $mgr);
check('a monthly rent of 1,000 starting two months ago', $rj['status'] === 201 && $rj['json']['frequency'] === 'monthly', json_encode($rj['json']));
check('unbalanced recurring lines are refused (422)', http('POST', '/recurring-journals', ['name' => 'x', 'frequency' => 'monthly', 'start_date' => $today, 'lines' => [['account_id' => $bankGl, 'debit' => 1], ['account_id' => $bankGl, 'credit' => 2]]], $mgr)['status'] === 422);
$run = http('POST', '/recurring-journals/run', [], $mgr)['json'];
$mine = array_filter($run['posted'] ?? [], fn($p) => $p['name'] === "Rent $u");
check('running catches up: 3 months posted', count($mine) === 3, json_encode($run));
check('running again posts nothing twice', !array_filter(http('POST', '/recurring-journals/run', [], $mgr)['json']['posted'], fn($p) => $p['name'] === "Rent $u"));
$ccr = http('GET', '/finance-reports/cost-centers?from=' . date('Y-01-01', strtotime('-2 month')) . "&to=$today", null, $mgr)['json'];
$row = array_values(array_filter($ccr['cost_centers'], fn($c) => $c['cost_center_id'] === (int)$cc))[0] ?? null;
check('profit by cost centre: the plant carries 3,000 of rent', $row && $near($row['expenses'], 3000), json_encode($row));
check('the income statement can be filtered to that cost centre', $near(http('GET', '/finance-reports/income-statement?from=' . date('Y-01-01', strtotime('-2 month')) . "&to=$today&cost_center_id=$cc", null, $mgr)['json']['expenses'], 3000));
$led = http('GET', '/finance-reports/account-ledger?account_id=' . $acctId('general_expense') . '&from=' . date('Y-m-01', strtotime('-2 month')) . "&to=$today&cost_center_id=$cc", null, $mgr)['json'];
check('the account ledger lists the 3 rent lines with a running balance and the cost centre', count($led['rows']) === 3 && $near($led['closing_balance'] - $led['opening_balance'], 3000) && $led['rows'][0]['cost_center'] === "Jeddah plant $u");

echo "\n== follow-ups, zakat and end of service\n";
$I2 = $invoice($cust, 50);
$pdo->exec("UPDATE sales_invoices SET due_date = DATE_SUB(CURDATE(), INTERVAL 40 DAY) WHERE id = {$I2['id']}");
$fu = array_values(array_filter(http('GET', '/ar-followups', null, $acct)['json'], fn($c) => $c['customer_id'] === (int)$cust))[0] ?? null;
check('the customer is on the follow-up list, 40 days late: a firm reminder (level 2) is suggested', $fu && $fu['suggested_level'] === 2 && $near($fu['overdue'], $I2['total']), json_encode($fu));
$h = http('POST', '/ar-followups', ['customer_id' => $cust, 'level' => 2, 'channel' => 'whatsapp', 'note' => 'Promised Thursday'], $acct);
check('a reminder is logged and shows as the last one', $h['status'] === 201 && $h['json'][0]['channel'] === 'whatsapp' && (array_values(array_filter(http('GET', '/ar-followups', null, $acct)['json'], fn($c) => $c['customer_id'] === (int)$cust))[0]['last']['level'] ?? 0) == 2);
$Y = (int)date('Y') - 1;
$zp = http('GET', "/finance-close/zakat?year=$Y", null, $mgr)['json'];
check('the zakat preview shows the base and 2.5%', isset($zp['base'], $zp['amount']) && $near($zp['amount'], round($zp['base'] * 0.025, 2)), json_encode($zp));
$yz = 2000 + random_int(1, 20); while ((int)$pdo->query("SELECT COUNT(*) FROM zakat_assessments WHERE company_id = 1 AND year = $yz")->fetchColumn()) $yz++;
$closedBefore = $pdo->query("SELECT setting_value FROM settings WHERE company_id = 1 AND setting_key = 'finance.closed_until'")->fetchColumn();
$zb = http('POST', '/finance-close/zakat', ['year' => $yz, 'amount' => 1234.5], $mgr);
check('zakat booked with the advisor\'s figure, then paid; a year is booked once (409)', $zb['status'] === 201 && $near($zb['json']['amount'], 1234.5)
    && http('POST', "/finance-close/zakat/{$zb['json']['id']}/pay", ['account_id' => $mainBank], $mgr)['json']['status'] === 'Paid' && http('POST', '/finance-close/zakat', ['year' => $yz, 'amount' => 1], $mgr)['status'] === 409, json_encode($zb['json']));
$e1 = http('POST', '/employees', ['first_name' => "Old $u", 'last_name' => 'Hand', 'salary' => 6000, 'status' => 'Active', 'date_of_joining' => date('Y-m-d', strtotime('-7 years'))], $admin)['json']['id'];
$eo = http('GET', "/finance-close/eosb?as_of=$today", null, $mgr)['json'];
$me = array_values(array_filter($eo['employees'], fn($e) => $e['employee_id'] == $e1))[0] ?? null;
check('end of service for 7 years at 6,000: 5 × ½ + ~2 × 1 months ≈ 27,000', $me && abs($me['amount'] - 27000) < 50, json_encode($me));
$eb = http('POST', '/finance-close/eosb', ['as_of' => $today], $mgr);
check('the provision is brought to what is required; a second run finds nothing to do (409)', $eb['status'] === 201 && $near($tb('2330'), $eo['required']) && http('POST', '/finance-close/eosb', ['as_of' => $today], $mgr)['status'] === 409, json_encode($eb['json']['adjustment'] ?? $eb['json']));

check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
$set(['finance.dual_approval_above' => 50000]);
finish();
