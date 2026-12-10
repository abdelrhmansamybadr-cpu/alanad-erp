<?php
// Finance step 4 (suite 23): fixed assets (buy, monthly depreciation with catch-up, disposal with gain), payroll postings
// (GOSI Saudi / non-Saudi, edit, approve, pay, GOSI, bank file), and a returned-goods credit note that puts the goods back into stock.
//   php hostinger/api/tests/phase23_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$mainBank = (int)$pdo->query("SELECT t.id FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.company_id = 1 AND a.system_key = 'bank'")->fetchColumn();
$m2 = date('Y-m', strtotime('first day of -2 month')); $m1 = date('Y-m', strtotime('first day of -1 month')); $m0 = date('Y-m');
$pdo->exec("DELETE FROM depreciation_runs WHERE company_id = 1 AND period >= '$m1'");      // test database only: lets the suite run again this month

echo "\n== fixed assets\n";
check('below the capitalisation limit it is an expense, not an asset (422)', http('POST', '/fixed-assets', ['name' => 'Kettle', 'cost' => 300, 'life_months' => 12, 'account_id' => $mainBank], $mgr)['status'] === 422);
check('the salvage value must be below the cost (422); a read-only user cannot buy (403)', http('POST', '/fixed-assets', ['name' => 'X', 'cost' => 5000, 'salvage' => 5000, 'life_months' => 12, 'account_id' => $mainBank], $mgr)['status'] === 422
    && http('POST', '/fixed-assets', ['name' => 'X', 'cost' => 5000, 'life_months' => 12, 'account_id' => $mainBank], $viewer)['status'] === 403);
$fa0 = $tb('1510');
$fa = http('POST', '/fixed-assets', ['name' => "Forklift $u", 'category' => 'Vehicles', 'acquired_on' => "$m2-01", 'cost' => 12000, 'life_months' => 12, 'paid_from' => 'bank', 'account_id' => $mainBank], $mgr);
check('a 12,000 forklift for 12 months: FA-code, 1,000 a month, fixed assets +12,000', $fa['status'] === 201 && str_starts_with($fa['json']['code'], 'FA-') && $near($fa['json']['monthly'], 1000) && $near($tb('1510') - $fa0, 12000), json_encode($fa['json']));
$F = (int)$fa['json']['id'];
check('depreciation cannot be run for a future month (422)', http('POST', '/fixed-assets/depreciate', ['period' => date('Y-m', strtotime('first day of +1 month'))], $mgr)['status'] === 422);
$d1 = http('POST', '/fixed-assets/depreciate', ['period' => $m1], $mgr);
$mine = fn($r) => array_values(array_filter($r['json']['assets'] ?? [], fn($a) => $a['id'] === $F))[0] ?? null;
check("run for $m1 catches up two months: 2,000 on the forklift", $d1['status'] === 201 && ($x = $mine($d1)) && $x['months'] === 2 && $near($x['amount'], 2000), json_encode($d1['json']));
check('the same month cannot be run twice (409)', http('POST', '/fixed-assets/depreciate', ['period' => $m1], $mgr)['status'] === 409);
$d0 = http('POST', '/fixed-assets/depreciate', ['period' => $m0], $mgr);
check("run for $m0: one more month, accumulated 3,000, book value 9,000", ($x = $mine($d0)) && $x['months'] === 1 && $near(http('GET', "/fixed-assets/$F", null, $mgr)['json']['book_value'], 9000));
$disp = http('POST', "/fixed-assets/$F/dispose", ['proceeds' => 10000, 'account_id' => $mainBank], $mgr);
check('sold for 10,000: a gain of 1,000, the asset is disposed', $disp['json']['status'] === 'Disposed' && $near($disp['json']['gain'], 1000), json_encode($disp['json']));
check('a disposed asset cannot be sold again (409)', http('POST', "/fixed-assets/$F/dispose", ['proceeds' => 1, 'account_id' => $mainBank], $mgr)['status'] === 409);
check('the forklift is gone from fixed assets and its depreciation from the accumulated account', $near($tb('1510') - $fa0, 0));

echo "\n== payroll\n";
$e1 = http('POST', '/employees', ['first_name' => "Saud $u", 'last_name' => 'A', 'salary' => 10000, 'nationality' => 'Saudi', 'status' => 'Active', 'iban' => 'SA0380000000608010167519'], $admin)['json']['id'] ?? null;
$e2 = http('POST', '/employees', ['first_name' => "Ravi $u", 'last_name' => 'B', 'salary' => 5000, 'nationality' => 'Indian', 'status' => 'Active'], $admin)['json']['id'] ?? null;
check('two employees with salaries', $e1 && $e2);
$P = '2015-01'; while ((int)$pdo->query("SELECT COUNT(*) FROM payroll_runs WHERE company_id = 1 AND period = '$P' AND status <> 'Cancelled'")->fetchColumn() > 0) $P = date('Y-m', strtotime("$P-01 +1 month"));
check('the period must be YYYY-MM (422)', http('POST', '/payroll-runs', ['period' => '2015-13'], $mgr)['status'] === 422);
$run = http('POST', '/payroll-runs', ['period' => $P], $mgr);
$line = fn($r, $id) => array_values(array_filter($r['json']['lines'] ?? [], fn($l) => $l['employee_id'] == $id))[0] ?? null;
$s = $line($run, $e1); $n = $line($run, $e2);
check('the Saudi pays 9.75% GOSI (975) and the company 11.75% (1,175): net 9,025', $run['status'] === 201 && $s && $s['saudi'] && $near($s['gosi_employee'], 975) && $near($s['gosi_employer'], 1175) && $near($s['net'], 9025), json_encode($s ?? $run['json']));
check('the non-Saudi pays no GOSI; the company 2% (100): net 5,000', $n && !$n['saudi'] && $near($n['gosi_employee'], 0) && $near($n['gosi_employer'], 100) && $near($n['net'], 5000));
check('one payroll per month (409)', http('POST', '/payroll-runs', ['period' => $P], $mgr)['status'] === 409);
$R = (int)$run['json']['id'];
$ed = http('PUT', "/payroll-runs/$R/lines/{$n['id']}", ['overtime' => 500, 'deductions' => 200], $mgr);
check('overtime 500 and a 200 deduction: net 5,300, totals follow', $near($line($ed, $e2)['net'], 5300) && $near($ed['json']['net'], array_sum(array_column($ed['json']['lines'], 'net'))));
check('deductions larger than the pay are refused (422)', http('PUT', "/payroll-runs/$R/lines/{$n['id']}", ['deductions' => 99999], $mgr)['status'] === 422);
check('the person who prepared it cannot approve it (403)', http('POST', "/payroll-runs/$R/approve", null, $mgr)['status'] === 403);
$sp0 = $tb('2310'); $gp0 = $tb('2320');
$ap = http('POST', "/payroll-runs/$R/approve", null, $mgr2);
check('approved: salaries payable + net, GOSI payable + both shares', $ap['json']['status'] === 'Approved' && $near($tb('2310') - $sp0, $ap['json']['net']) && $near($tb('2320') - $gp0, $ap['json']['gosi_employee'] + $ap['json']['gosi_employer']), json_encode($ap['json']['status'] ?? $ap['json']));
check('an approved payroll cannot be edited (409) or cancelled (409)', http('PUT', "/payroll-runs/$R/lines/{$n['id']}", ['overtime' => 1], $mgr)['status'] === 409 && http('POST', "/payroll-runs/$R/cancel", null, $mgr)['status'] === 409);
$end = date('Y-m-t', strtotime("$P-01"));
check('paid from the bank on the last day: salaries payable back to where it was', http('POST', "/payroll-runs/$R/pay", ['account_id' => $mainBank, 'date' => $end], $mgr)['json']['status'] === 'Paid' && $near($tb('2310'), $sp0));
check('GOSI paid once (then 409)', !empty(http('POST', "/payroll-runs/$R/pay-gosi", ['account_id' => $mainBank, 'date' => $end], $mgr)['json']['gosi_entry_id'])
    && http('POST', "/payroll-runs/$R/pay-gosi", ['account_id' => $mainBank, 'date' => $end], $mgr)['status'] === 409 && $near($tb('2320'), $gp0));
$csv = http('GET', "/payroll-runs/$R/bank-file", null, $mgr, null, null, true)['raw'];
check('the bank file lists the employee, IBAN and net pay', strpos($csv, "\"Saud $u A\",SA0380000000608010167519,9025.00") !== false, substr($csv, 0, 200));

echo "\n== a returned-goods credit note puts the goods back on the shelf\n";
$I = $invoice($cust, 100);
$room0 = (float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM stock_ledger WHERE cold_room_id = $room AND item_id = $tom")->fetchColumn();
$L = http('GET', "/ar-credit-notes/room?invoice_id={$I['id']}", null, $acct)['json']['lines'][0]['id'] ?? 0;
check('an allowance cannot restock (422)', http('POST', '/ar-credit-notes', ['invoice_id' => $I['id'], 'kind' => 'allowance', 'reason' => 'x', 'restock_cold_room_id' => $room, 'lines' => [['invoice_line_id' => $L, 'amount' => 10]]], $acct)['status'] === 422);
$cn = http('POST', '/ar-credit-notes', ['invoice_id' => $I['id'], 'kind' => 'return', 'reason' => '40 kg returned in good condition', 'restock_cold_room_id' => $room, 'lines' => [['invoice_line_id' => $L, 'kg' => 40]]], $acct)['json'];
$inv0 = $tb('1310');
$ok = http('POST', "/ar-credit-notes/{$cn['id']}/decide", ['action' => 'approve'], $mgr)['json'];
$perKg = (float)$pdo->query("SELECT cogs / (SELECT SUM(kg) FROM sales_invoice_lines WHERE invoice_id = {$I['id']}) FROM sales_invoices WHERE id = {$I['id']}")->fetchColumn();
check('approved: 40 kg are back in the cold room, inventory goes up by 40 kg at their cost', ($ok['status'] ?? '') === 'Approved' && !empty($ok['restock_entry_id'])
    && $near((float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM stock_ledger WHERE cold_room_id = $room AND item_id = $tom")->fetchColumn() - $room0, 40) && $near($tb('1310') - $inv0, round(40 * $perKg, 2)), json_encode($ok));

check('the trial balance is balanced', http('GET', '/finance-reports/trial-balance', null, $admin)['json']['balanced'] === true);
finish();
