<?php
// Finance step 3 (suite 22): period close (checklist, confirm, reopen), VAT return filing and payment, statements (income statement with budget,
// balance sheet, cash flow), inventory valuation, year-end close into retained earnings.
//   php hostinger/api/tests/phase22_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$reset = fn() => $pdo->exec("UPDATE settings SET setting_value = '' WHERE company_id = 1 AND setting_key = 'finance.closed_until'");
$reset();
$yest = date('Y-m-d', strtotime('-1 day'));

echo "\n== period close\n";
$ck = http('GET', "/finance-close/checks?to=$yest", null, $mgr)['json'];
check('the checklist starts with the trial balance (balanced, blocking) and lists the open points', $ck[0]['key'] === 'trial_balance' && $ck[0]['ok'] && $ck[0]['blocking'] && count($ck) >= 10, json_encode($ck[0] ?? $ck));
check('a read-only user cannot close (403); today cannot be closed (422)', http('POST', '/finance-close/close', ['to' => $yest], $viewer)['status'] === 403 && http('POST', '/finance-close/close', ['to' => date('Y-m-d')], $mgr)['status'] === 422);
$I = $invoice($cust, 100);
$pend = http('POST', '/ar-receipts', ['customer_id' => $cust, 'amount' => 100, 'date' => $yest], $acct)['json'];
$c1 = http('POST', '/finance-close/close', ['to' => $yest], $mgr);
check('with a receipt still waiting, closing answers 409 with the checklist', $c1['status'] === 409 && is_array($c1['json']['checks'] ?? null) && count(array_filter($c1['json']['checks'], fn($c) => $c['key'] === 'customer_receipts_waiting' && !$c['ok'])) === 1, json_encode($c1['json']));
check('confirming without a note is refused (422)', http('POST', '/finance-close/close', ['to' => $yest, 'confirm' => true], $mgr)['status'] === 422);
$c2 = http('POST', '/finance-close/close', ['to' => $yest, 'confirm' => true, 'note' => 'Receipt checked with the bank tomorrow'], $mgr);
check('confirmed with a note: closed up to yesterday, logged', $c2['status'] === 200 && $c2['json']['closed_until'] === $yest && $c2['json']['log'][0]['action'] === 'close');
check('nothing can be posted on a closed day: the waiting receipt cannot be approved (409), nor a manual entry (409)', http('POST', "/ar-receipts/{$pend['id']}/decide", ['action' => 'approve'], $mgr)['status'] === 409
    && http('POST', '/gl-entries', ['date' => $yest, 'description' => 'x', 'lines' => [['account_id' => $acctId('bank'), 'debit' => 1], ['account_id' => $acctId('cash'), 'credit' => 1]]], $mgr)['status'] === 409);
check('closing again on or before the same day is refused (409)', http('POST', '/finance-close/close', ['to' => $yest, 'confirm' => true, 'note' => 'x'], $mgr)['status'] === 409);
check('a manager cannot reopen (403); the admin needs a reason (422)', http('POST', '/finance-close/reopen', ['reason' => 'x'], $mgr)['status'] === 403 && http('POST', '/finance-close/reopen', [], $admin)['status'] === 422);
$ro = http('POST', '/finance-close/reopen', ['reason' => 'Late bank receipt'], $admin);
check('the admin reopens with a reason: open again (back to the last closed year at most), logged; the receipt can now be approved', ($ro['json']['closed_until'] === null || $ro['json']['closed_until'] < $yest) && $ro['json']['log'][0]['action'] === 'reopen'
    && http('POST', "/ar-receipts/{$pend['id']}/decide", ['action' => 'approve'], $mgr)['json']['status'] === 'Posted');

// an old year that nobody has touched, so the suite can be run again
$Y = 2001; while ((int)$pdo->query("SELECT COUNT(*) FROM gl_entries WHERE company_id = 1 AND YEAR(date) = $Y")->fetchColumn() > 0 && $Y < 2024) $Y++;
$je = fn(string $d, string $desc, array $l) => http('POST', '/gl-entries', ['date' => $d, 'description' => $desc, 'lines' => $l], $mgr);
$bankA = $acctId('bank'); $sales = $acctId('sales'); $gen = $acctId('general_expense'); $vo = $acctId('vat_output'); $vi = $acctId('vat_input');
$je("$Y-05-15", 'Cash sale', [['account_id' => $bankA, 'debit' => 1150], ['account_id' => $sales, 'credit' => 1000], ['account_id' => $vo, 'credit' => 150]]);
$je("$Y-05-20", 'Office supplies', [['account_id' => $gen, 'debit' => 200], ['account_id' => $vi, 'debit' => 30], ['account_id' => $bankA, 'credit' => 230]]);
$je("$Y-06-30", 'Service income', [['account_id' => $bankA, 'debit' => 1000], ['account_id' => $sales, 'credit' => 1000]]);
$je("$Y-06-30", 'Rent', [['account_id' => $gen, 'debit' => 300], ['account_id' => $bankA, 'credit' => 300]]);

echo "\n== VAT return ($Y-05)\n";
$pv = http('GET', "/finance-close/vat-preview?from=$Y-05-01&to=$Y-05-31", null, $mgr)['json'];
check('the preview: output 150, input 30, net payable 120', $near($pv['output_vat'], 150) && $near($pv['input_vat'], 30) && $near($pv['net'], 120), json_encode($pv));
check('a period that has not ended cannot be filed (422)', http('POST', '/finance-close/vat-returns', ['from' => date('Y-m-01'), 'to' => date('Y-m-d')], $mgr)['status'] === 422);
$vr = http('POST', '/finance-close/vat-returns', ['from' => "$Y-05-01", 'to' => "$Y-05-31", 'reference' => 'ZATCA-123'], $mgr);
check('filed: VAT output and input emptied for the month, 120 now owed to ZATCA', $vr['status'] === 201 && $vr['json']['status'] === 'Filed' && $near($vr['json']['net'], 120)
    && $near(http('GET', "/finance-close/vat-preview?from=$Y-05-01&to=$Y-05-31", null, $mgr)['json']['net'], 120), json_encode($vr['json']));
check('an overlapping period cannot be filed twice (409)', http('POST', '/finance-close/vat-returns', ['from' => "$Y-05-15", 'to' => "$Y-06-15"], $mgr)['status'] === 409);
$mainBank = (int)$pdo->query("SELECT id FROM treasury_accounts WHERE gl_account_id = $bankA")->fetchColumn();
$paid = http('POST', "/finance-close/vat-returns/{$vr['json']['id']}/pay", ['account_id' => $mainBank, 'date' => "$Y-06-10"], $mgr);
check('paid from the bank: settled', $paid['json']['status'] === 'Paid' && $paid['json']['paid_on'] === "$Y-06-10");
check('a settled return cannot be paid again (409)', http('POST', "/finance-close/vat-returns/{$vr['json']['id']}/pay", ['account_id' => $mainBank], $mgr)['status'] === 409);

echo "\n== statements for $Y\n";
http('PUT', '/budgets', ['year' => $Y, 'account_id' => $sales, 'months' => [0, 0, 0, 0, 1500, 500, 0, 0, 0, 0, 0, 0]], $mgr);
check('a budget is only for revenue or expense accounts and needs 12 months (422)', http('PUT', '/budgets', ['year' => $Y, 'account_id' => $bankA, 'months' => array_fill(0, 12, 1)], $mgr)['status'] === 422
    && http('PUT', '/budgets', ['year' => $Y, 'account_id' => $sales, 'months' => [1, 2]], $mgr)['status'] === 422);
$is = http('GET', "/finance-reports/income-statement?from=$Y-01-01&to=$Y-12-31", null, $mgr)['json'];
$salesRow = array_values(array_filter($is['sections']['revenue'], fn($r) => $r['account_id'] === $sales))[0] ?? null;
check('income statement: revenue 2,000, expenses 500, net profit 1,500; sales next to a budget of 2,000', $near($is['revenue'], 2000) && $near($is['expenses'], 500) && $near($is['net_profit'], 1500) && $salesRow && $near($salesRow['budget'], 2000), json_encode($is));
$cf = http('GET', "/finance-reports/cash-flow?from=$Y-01-01&to=$Y-12-31", null, $mgr)['json'];
$vatG = array_values(array_filter($cf['groups'], fn($g) => $g['name'] === 'VAT paid to ZATCA'))[0] ?? null;
check('cash flow: the net movement is closing − opening (1,500), VAT paid shows -120', $near($cf['net'], round($cf['closing'] - $cf['opening'], 2)) && $near($cf['net'], 1500) && $vatG && $near($vatG['amount'], -120), json_encode($cf));
$bs = http('GET', "/finance-reports/balance-sheet?as_of=$Y-12-31", null, $mgr)['json'];
check('balance sheet at year end: balanced, with this year\'s 1,500 profit not yet closed', $bs['balanced'] && $near($bs['current_profit'], 1500), json_encode(['p' => $bs['current_profit'], 'b' => $bs['balanced']]));
check('balance sheet today: balanced', http('GET', '/finance-reports/balance-sheet', null, $mgr)['json']['balanced'] === true);
$iv = http('GET', '/finance-reports/inventory-valuation', null, $mgr)['json'];
check('inventory valuation lists stock at cost against the ledger', isset($iv['stock_value'], $iv['ledger_value'], $iv['difference']) && count($iv['items']) > 0);

echo "\n== year-end close $Y\n";
check('the year cannot be closed before its periods are (409)', http('POST', '/finance-close/year-end', ['year' => $Y], $mgr)['status'] === 409);
$pdo->exec("UPDATE settings SET setting_value = '$Y-12-31' WHERE company_id = 1 AND setting_key = 'finance.closed_until'");
$re = $tb('3200');
$yc = http('POST', '/finance-close/year-end', ['year' => $Y], $mgr);
check('closed: profit 1,500 moved to retained earnings', $yc['status'] === 201 && $near($yc['json']['profit'], 1500), json_encode($yc['json']));
check('after the close the balance sheet carries it in retained earnings, the income statement still shows the year', $near($tb('3200') - $re, 1500)
    && $near(http('GET', "/finance-reports/balance-sheet?as_of=$Y-12-31", null, $mgr)['json']['current_profit'], 0)
    && $near(http('GET', "/finance-reports/income-statement?from=$Y-01-01&to=$Y-12-31", null, $mgr)['json']['net_profit'], 1500));
check('a year is closed once (409) and cannot be reopened (409)', http('POST', '/finance-close/year-end', ['year' => $Y], $mgr)['status'] === 409 && http('POST', '/finance-close/reopen', ['reason' => 'x'], $admin)['status'] === 409);
check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
$reset();
finish();
