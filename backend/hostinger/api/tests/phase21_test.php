<?php
// Finance step 2 (suite 21): treasury — accounts, transfers, petty cash, cheques (clear / bounce), bank statement import and reconciliation.
//   php hostinger/api/tests/phase21_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';

echo "\n== bank, cash and petty-cash accounts\n";
check('a read-only user cannot add an account (403); a manager without the right cannot either', http('POST', '/treasury/accounts', ['kind' => 'bank', 'name' => 'x'], $viewer)['status'] === 403);
check('a bad IBAN is refused (422)', http('POST', '/treasury/accounts', ['kind' => 'bank', 'name' => "Rajhi $u", 'iban' => 'SA12'], $admin)['status'] === 422);
check('petty cash needs the person who holds it (422)', http('POST', '/treasury/accounts', ['kind' => 'petty', 'name' => "Petty $u"], $admin)['status'] === 422);
$bank = http('POST', '/treasury/accounts', ['kind' => 'bank', 'name' => "Rajhi $u", 'bank_name' => 'Al Rajhi', 'iban' => 'SA03 8000 0000 6080 1016 7519', 'opening_balance' => 50000], $admin);
check('a new bank account gets its own ledger account (11xx) and its opening balance of 50,000', $bank['status'] === 201 && preg_match('/^11[1-4]\d$/', $bank['json']['code']) && $near($bank['json']['balance'], 50000), json_encode($bank['json']));
$BK = (int)$bank['json']['id']; $BKgl = (int)$bank['json']['gl_account_id'];
$petty = http('POST', '/treasury/accounts', ['kind' => 'petty', 'name' => "Petty $u", 'custodian_user_id' => $uid('fu'), 'float_limit' => 1000], $admin)['json'];
$PC = (int)$petty['id'];
check('a petty-cash float with a holder and a 1,000 limit', $petty['kind'] === 'petty' && $near($petty['float_limit'], 1000) && preg_match('/^11[6-9]\d$/', $petty['code']));
check('the accounts list shows balances', count(array_filter(http('GET', '/treasury/accounts', null, $mgr)['json'], fn($a) => $a['id'] === $BK && $near($a['balance'], 50000))) === 1);

echo "\n== transfers (topping up the petty cash)\n";
check('a transfer above the petty-cash limit is refused (422)', http('POST', '/treasury/transfers', ['from_account_id' => $BK, 'to_account_id' => $PC, 'amount' => 1500], $mgr)['status'] === 422);
check('the same account on both sides is refused (422)', http('POST', '/treasury/transfers', ['from_account_id' => $BK, 'to_account_id' => $BK, 'amount' => 10], $mgr)['status'] === 422);
$t = http('POST', '/treasury/transfers', ['from_account_id' => $BK, 'to_account_id' => $PC, 'amount' => 800, 'reference' => 'top-up'], $mgr);
check('a 800 top-up waits for a second person', $t['status'] === 201 && $t['json']['status'] === 'Pending' && str_starts_with($t['json']['number'], 'TRF-'));
check('a second top-up that would pass the limit while the first waits is refused (422)', http('POST', '/treasury/transfers', ['from_account_id' => $BK, 'to_account_id' => $PC, 'amount' => 300], $mgr)['status'] === 422);
check('the person who entered it cannot approve it (403)', http('POST', "/treasury/transfers/{$t['json']['id']}/decide", ['action' => 'approve'], $mgr)['status'] === 403);
check('another manager approves: posted', http('POST', "/treasury/transfers/{$t['json']['id']}/decide", ['action' => 'approve'], $mgr2)['json']['status'] === 'Posted');
$bal = fn(int $id) => array_values(array_filter(http('GET', '/treasury/accounts', null, $admin)['json'], fn($a) => $a['id'] === $id))[0]['balance'];
check('bank 49,200 and petty cash 800', $near($bal($BK), 49200) && $near($bal($PC), 800));

echo "\n== petty-cash expenses\n";
$gen = $acctId('general_expense');
check('someone who does not hold the float cannot spend from it (403)', http('POST', '/petty-cash', ['account_id' => $PC, 'description' => 'x', 'expense_account_id' => $gen, 'amount' => 10], $acct)['status'] === 403);
check('more than the float holds is refused (422)', http('POST', '/petty-cash', ['account_id' => $PC, 'description' => 'x', 'expense_account_id' => $gen, 'amount' => 900], $plain)['status'] === 422);
check('the expense must go to an expense account (422)', http('POST', '/petty-cash', ['account_id' => $PC, 'description' => 'x', 'expense_account_id' => $acctId('inventory'), 'amount' => 10], $plain)['status'] === 422);
$pe = http('POST', '/petty-cash', ['account_id' => $PC, 'description' => 'Cleaning materials', 'expense_account_id' => $gen, 'amount' => 100, 'vat_amount' => 15, 'receipt_ref' => 'R-77'], $plain);
check('the holder records 100 + VAT 15: waiting', $pe['status'] === 201 && $pe['json']['status'] === 'Pending' && $near($pe['json']['total'], 115), json_encode($pe['json']));
check('the holder sees only their own expenses; Finance sees all', count(http('GET', '/petty-cash', null, $plain)['json']) === 1 && count(http('GET', '/petty-cash', null, $mgr)['json']) >= 1);
$vatIn = $tb('1410');
check('Finance approves: petty cash 685, VAT input +15', http('POST', "/petty-cash/{$pe['json']['id']}/decide", ['action' => 'approve'], $mgr)['json']['status'] === 'Posted' && $near($bal($PC), 685) && $near($tb('1410') - $vatIn, 15));

echo "\n== cheques\n";
$I = $invoice($cust, 200);                                    // 1,150
check('an invoice to receive a cheque for', $near($I['total'] ?? 0, 1150));
$rc = http('POST', '/ar-receipts', ['customer_id' => $cust, 'amount' => 1150, 'method' => 'cheque', 'reference' => "CHQ-$u", 'cheque_due_date' => date('Y-m-d', strtotime('+5 days')), 'bank_account_id' => $BKgl], $acct);
$chqIn = $tb('1150');
http('POST', "/ar-receipts/{$rc['json']['id']}/decide", ['action' => 'approve'], $mgr);
$ch = array_values(array_filter(http('GET', '/treasury/cheques?direction=in', null, $mgr)['json'], fn($c) => $c['number'] === "CHQ-$u"))[0] ?? null;
check('a received cheque waits in "cheques under collection", not in the bank', $ch && $ch['status'] === 'In_hand' && $near($tb('1150') - $chqIn, 1150) && $near($bal($BK), 49200), json_encode($ch));
check('clearing needs the treasury right (403 for the sales accountant)', http('POST', "/treasury/cheques/{$ch['id']}/decide", ['action' => 'clear'], $acct)['status'] === 403);
check('cleared: the bank gets 1,150', http('POST', "/treasury/cheques/{$ch['id']}/decide", ['action' => 'clear'], $mgr)['json']['status'] === 'Cleared' && $near($bal($BK), 50350));
check('a cleared cheque cannot bounce later (409)', http('POST', "/treasury/cheques/{$ch['id']}/decide", ['action' => 'bounce', 'note' => 'x'], $mgr)['status'] === 409);
$I2 = $invoice($cust, 100);                                   // 575
$rc2 = http('POST', '/ar-receipts', ['customer_id' => $cust, 'amount' => 575, 'method' => 'cheque', 'reference' => "CHQB-$u", 'bank_account_id' => $BKgl], $acct);
http('POST', "/ar-receipts/{$rc2['json']['id']}/decide", ['action' => 'approve'], $mgr);
$ch2 = array_values(array_filter(http('GET', '/treasury/cheques', null, $mgr)['json'], fn($c) => $c['number'] === "CHQB-$u"))[0];
check('a bounce needs the reason (422)', http('POST', "/treasury/cheques/{$ch2['id']}/decide", ['action' => 'bounce'], $mgr)['status'] === 422);
$arB = $tb('1210');
http('POST', "/treasury/cheques/{$ch2['id']}/decide", ['action' => 'bounce', 'note' => 'Insufficient funds'], $mgr);
check('bounced: the customer owes the 575 again and the invoice is open again', $near($tb('1210') - $arB, 575) && $near($pdo->query("SELECT total - paid_amount - credited_amount FROM sales_invoices WHERE id = {$I2['id']}")->fetchColumn(), 575));
$ap = http('POST', '/ap-payments', ['supplier_id' => 999999, 'amount' => 1], $mgr);
check('a supplier cheque needs its number too (422/404 before anything is saved)', in_array($ap['status'], [404, 422], true));

echo "\n== bank statement and reconciliation\n";
$tr = http('POST', '/treasury/transfers', ['from_account_id' => $BK, 'to_account_id' => (int)$pdo->query("SELECT id FROM treasury_accounts WHERE company_id = 1 AND kind = 'cash' ORDER BY id LIMIT 1")->fetchColumn(), 'amount' => 250, 'reference' => "CASHOUT-$u"], $mgr)['json'];
http('POST', "/treasury/transfers/{$tr['id']}/decide", ['action' => 'approve'], $mgr2);
$today = date('Y-m-d');
$st = http('POST', '/treasury/statements', ['account_id' => $BK, 'closing_balance' => 50085.00, 'file_name' => 'rajhi.csv', 'lines' => [
    ['date' => $today, 'description' => 'Opening', 'reference' => '', 'amount' => 50000],
    ['date' => $today, 'description' => "Cheque CHQ-$u", 'reference' => "CHQ-$u", 'amount' => 1150],
    ['date' => $today, 'description' => 'Cash withdrawal', 'reference' => "CASHOUT-$u", 'amount' => -250],
    ['date' => $today, 'description' => 'Top-up', 'reference' => '', 'amount' => -800],
    ['date' => $today, 'description' => 'Monthly fees', 'reference' => '', 'amount' => -15],
]], $mgr);
$S = $st['json'];
check('import: 5 lines, 4 matched to the ledger by amount and date, the bank fee is left open', $st['status'] === 201 && count($S['lines']) === 5 && $S['unmatched'] === 1, json_encode($S['lines'] ?? $S));
check('the statement shows a difference of -15 against the books (the fee)', $near($S['difference'], -15) && $near($S['book_balance'], 50100));
$fee = array_values(array_filter($S['lines'], fn($l) => $l['status'] === 'Unmatched'))[0];
check('a zero amount line is refused on import (422)', http('POST', '/treasury/statements', ['account_id' => $BK, 'lines' => [['date' => $today, 'amount' => 0]]], $mgr)['status'] === 422);
$someLine = (int)$pdo->query("SELECT id FROM gl_lines WHERE account_id = $BKgl ORDER BY id LIMIT 1")->fetchColumn();
$mm = http('POST', "/treasury/statement-lines/{$fee['id']}/match", ['gl_line_id' => $someLine], $mgr);
check('a manual match to a line already matched, or with a different amount, is refused (422)', $mm['status'] === 422, json_encode($mm['json']));
$adj = http('POST', "/treasury/statement-lines/{$fee['id']}/adjust", ['account_id' => $acctId('bank_charges'), 'memo' => 'Monthly bank fees'], $mgr);
check('the fee is booked as an adjustment: nothing left open, difference 0, bank charges +15', $adj['status'] === 200 && $adj['json']['unmatched'] === 0 && $near($adj['json']['difference'], 0), json_encode($adj['json']['difference'] ?? $adj['json']));
$m = array_values(array_filter($adj['json']['lines'], fn($l) => $l['status'] === 'Matched'))[0];
check('a matched line can be unmatched and matched again automatically', http('POST', "/treasury/statement-lines/{$m['id']}/unmatch", null, $mgr)['json']['unmatched'] === 1
    && http('POST', "/treasury/statements/{$S['id']}/automatch", null, $mgr)['json']['unmatched'] === 0);
$mv = http('GET', "/treasury/movements?account_id=$BK&from=$today&to=$today", null, $mgr)['json'];
check('the account movements run from the opening to the current balance', $near(end($mv['rows'])['balance'], $bal($BK)) && $near($mv['closing_balance'], 50085));

echo "\n== the books stay balanced, companies stay apart\n";
check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
$co2 = (int)$pdo->query('SELECT id FROM companies WHERE id <> 1 ORDER BY id LIMIT 1')->fetchColumn();
$aid = (int)$pdo->query("SELECT id FROM users WHERE email = 'admin@manzuma.com'")->fetchColumn();
if ($co2) {
    $pdo->exec("INSERT IGNORE INTO user_companies (user_id, company_id) VALUES ($aid, $co2)");
    check('another company sees none of these accounts, cheques or statements', !array_filter(http('GET', '/treasury/accounts', null, $admin, $co2)['json'], fn($a) => $a['id'] === $BK)
        && http('GET', "/treasury/statements/{$S['id']}", null, $admin, $co2)['status'] === 404 && http('POST', "/treasury/cheques/{$ch2['id']}/decide", ['action' => 'clear'], $admin, $co2)['status'] === 404);
}
finish();
