<?php
// ─── Alanad ERP — closing and statements (finance step 3, tests/phase22_test.php) ───
//   • period close: a checklist (trial balance balanced = must; documents still waiting, unmatched bank lines, cheques due, stock vs ledger,
//     depreciation not run = warnings the Finance manager must confirm), then finance.closed_until moves forward; every close / reopen is logged
//   • year-end close: revenue and expense accounts are emptied into retained earnings on 31 December (only after the year is closed)
//   • VAT return: output − input from the ledger is moved to "VAT payable to ZATCA" (filed), then paid (or refunded) from a bank account
//   • statements: income statement (with budget), balance sheet, cash flow (direct), inventory valuation against the ledger
require_once __DIR__ . '/treasury.php';

function cl_set_closed(int $cid, string $value): void {
    $u = db()->prepare("UPDATE settings SET setting_value = ? WHERE company_id = ? AND setting_key = 'finance.closed_until'");
    $u->execute([$value, $cid]);
    if (!$u->rowCount()) db()->prepare("INSERT IGNORE INTO settings (company_id, setting_key, setting_value, value_type, group_name, label_en) VALUES (?, 'finance.closed_until', ?, 'string', 'finance', 'Closed up to')")->execute([$cid, $value]);
}
function cl_count(string $sql, array $p): int { $q = db()->prepare($sql); $q->execute($p); return (int)$q->fetchColumn(); }

/** what stands between Finance and closing up to $to */
function cl_checks(int $cid, string $to): array {
    $tb = fin_trial_balance($cid, $to);
    $c = [['key' => 'trial_balance', 'ok' => $tb['balanced'], 'blocking' => true, 'count' => 0,
           'message' => $tb['balanced'] ? 'The trial balance is balanced' : 'The trial balance is NOT balanced: debit ' . $tb['total_debit'] . ' vs credit ' . $tb['total_credit']]];
    $waiting = [
        'Supplier invoices not decided' => ["SELECT COUNT(*) FROM ap_invoices WHERE company_id = ? AND status IN ('Draft','Pending','On_Hold') AND invoice_date <= ?", true],
        'Supplier payments waiting' => ["SELECT COUNT(*) FROM ap_payments WHERE company_id = ? AND status = 'Pending' AND date <= ?", true],
        'Customer receipts waiting' => ["SELECT COUNT(*) FROM ar_receipts WHERE company_id = ? AND status = 'Pending' AND date <= ?", true],
        'Credit notes waiting' => ["SELECT COUNT(*) FROM ar_credit_notes WHERE company_id = ? AND status = 'Pending' AND DATE(created_at) <= ?", true],
        'Transfers waiting' => ["SELECT COUNT(*) FROM treasury_transfers WHERE company_id = ? AND status = 'Pending' AND date <= ?", true],
        'Petty-cash expenses waiting' => ["SELECT COUNT(*) FROM petty_expenses WHERE company_id = ? AND status = 'Pending' AND date <= ?", true],
        'Payroll not approved' => ["SELECT COUNT(*) FROM payroll_runs WHERE company_id = ? AND status = 'Draft' AND CONCAT(period, '-01') <= ?", true],
        'Bank statement lines not matched' => ["SELECT COUNT(*) FROM bank_statement_lines l JOIN bank_statements s ON s.id = l.statement_id WHERE s.company_id = ? AND l.status = 'Unmatched' AND l.date <= ?", true],
        'Cheques in hand already due' => ["SELECT COUNT(*) FROM cheques WHERE company_id = ? AND status = 'In_hand' AND due_date <= ?", true],
    ];
    foreach ($waiting as $msg => [$sql]) { $n = cl_count($sql, [$cid, $to]); $c[] = ['key' => strtolower(str_replace([' ', '-'], '_', $msg)), 'ok' => $n === 0, 'blocking' => false, 'count' => $n, 'message' => $msg . ($n ? ": $n" : ': none')]; }
    $iv = cl_inventory_valuation($cid);
    $c[] = ['key' => 'inventory', 'ok' => abs($iv['difference']) < 0.01, 'blocking' => false, 'count' => 0,
            'message' => 'Stock at cost ' . number_format($iv['stock_value'], 2, '.', '') . ' vs ledger ' . number_format($iv['ledger_value'], 2, '.', '') . ' (difference ' . number_format($iv['difference'], 2, '.', '') . ')'];
    $active = cl_count("SELECT COUNT(*) FROM fixed_assets WHERE company_id = ? AND status = 'Active' AND acquired_on <= ? AND depreciated_months < life_months", [$cid, $to]);
    $ran = cl_count('SELECT COUNT(*) FROM depreciation_runs WHERE company_id = ? AND period = ?', [$cid, substr($to, 0, 7)]);
    $c[] = ['key' => 'depreciation', 'ok' => !$active || $ran > 0 || substr($to, 8) !== date('t', strtotime($to)), 'blocking' => false, 'count' => $active, 'message' => $active && !$ran ? 'Depreciation for ' . substr($to, 0, 7) . ' has not been run' : 'Depreciation is up to date'];
    return $c;
}

function cl_close(array $u, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $to = fin_date($b['to'] ?? '', 'to');
    if ($to >= date('Y-m-d')) error_response('A period can be closed only up to yesterday', 422);
    $prev = trim(wf_setting($cid, 'finance.closed_until', ''));
    if ($prev !== '' && $to <= $prev) error_response("The books are already closed up to $prev", 409);
    $checks = cl_checks($cid, $to);
    foreach ($checks as $ch) if ($ch['blocking'] && !$ch['ok']) error_response($ch['message'] . ': the period cannot be closed', 409);
    $warn = array_values(array_filter($checks, fn($ch) => !$ch['ok']));
    if ($warn && empty($b['confirm'])) json_response(['error' => 'Review the open points and confirm to close anyway', 'checks' => $checks], 409);
    $note = trim((string)($b['note'] ?? ''));
    if ($warn && $note === '') error_response('Write a note on why the period is closed with open points', 422);
    cl_set_closed($cid, $to);
    db()->prepare("INSERT INTO fin_period_log (company_id, action, closed_until, previous, note, checks, user_id) VALUES (?, 'close', ?, ?, ?, ?, ?)")
        ->execute([$cid, $to, $prev ?: null, $note ?: null, json_encode($checks), $u['user_id']]);
    return cl_status($cid);
}
function cl_reopen(array $u, array $b): array {
    fin_need($u, 'finance-close', 'reopen');          // only someone with this right (the company admin by default) reopens
    $cid = (int)$u['company_id'];
    $prev = trim(wf_setting($cid, 'finance.closed_until', ''));
    if ($prev === '') error_response('Nothing is closed', 409);
    $reason = trim((string)($b['reason'] ?? ''));
    if ($reason === '') error_response('A reason is required to reopen closed books', 422);
    $yc = db()->prepare("SELECT MAX(closed_until) FROM fin_period_log WHERE company_id = ? AND action = 'year_close'"); $yc->execute([$cid]);
    $yearClosed = (string)($yc->fetchColumn() ?: '');
    // no date = reopen as far back as allowed: everything after the last year closed into retained earnings
    $to = isset($b['to']) && $b['to'] !== '' ? fin_date($b['to'], 'to') : $yearClosed;
    if ($yearClosed !== '' && $to < $yearClosed) error_response("The year up to $yearClosed is closed into retained earnings and cannot be reopened", 409);
    if ($to !== '' && $to >= $prev) error_response($to === $yearClosed ? "Nothing after the closed year ($yearClosed) is closed" : 'Reopening moves the closing date back, before ' . $prev, $to === $yearClosed ? 409 : 422);
    cl_set_closed($cid, $to);
    db()->prepare("INSERT INTO fin_period_log (company_id, action, closed_until, previous, note, user_id) VALUES (?, 'reopen', ?, ?, ?, ?)")->execute([$cid, $to ?: null, $prev, mb_substr($reason, 0, 500), $u['user_id']]);
    return cl_status($cid);
}
function cl_status(int $cid): array {
    $l = db()->prepare('SELECT l.id, l.action, l.closed_until, l.previous, l.note, l.created_at, u.name AS user_name FROM fin_period_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.company_id = ? ORDER BY l.id DESC LIMIT 50');
    $l->execute([$cid]);
    return ['closed_until' => trim(wf_setting($cid, 'finance.closed_until', '')) ?: null, 'log' => $l->fetchAll()];
}

/** 31 December: every revenue and expense balance of the year goes to retained earnings */
function cl_year_close(array $u, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $year = (int)($b['year'] ?? 0);
    if ($year < 2000 || $year > (int)date('Y')) error_response('Give the year to close', 422);
    $end = "$year-12-31";
    if (trim(wf_setting($cid, 'finance.closed_until', '')) < $end) error_response("Close the periods up to $end first", 409);
    if (cl_count("SELECT COUNT(*) FROM gl_entries WHERE company_id = ? AND source_type = 'year_close' AND source_id = ?", [$cid, $year])) error_response("$year is already closed", 409);
    $q = db()->prepare("SELECT a.id, a.type, COALESCE(SUM(l.debit - l.credit), 0) AS net FROM gl_accounts a JOIN gl_lines l ON l.account_id = a.id JOIN gl_entries e ON e.id = l.entry_id
                        WHERE a.company_id = ? AND a.type IN ('revenue','expense') AND e.date <= ? GROUP BY a.id, a.type HAVING ABS(net) > 0.004");
    $q->execute([$cid, $end]);
    $lines = []; $profit = 0.0;
    foreach ($q->fetchAll() as $r) {
        $net = round((float)$r['net'], 2);                     // debit-positive
        $lines[] = [(int)$r['id'], $net < 0 ? -$net : 0, $net > 0 ? $net : 0, "Year-end close $year"];
        $profit -= $net;
    }
    $profit = round($profit, 2);
    if (!$lines) error_response("Nothing to close in $year", 409);
    $re = fin_acct_or_fail($cid, 'retained_earnings');
    if (abs($profit) > 0.004) $lines[] = [$re, $profit < 0 ? -$profit : 0, $profit > 0 ? $profit : 0, $profit >= 0 ? "Profit $year" : "Loss $year"];
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $end, "Year-end close $year: profit / loss to retained earnings", 'year_close', $year, $lines, (int)$u['user_id']);
        db()->prepare("INSERT INTO fin_period_log (company_id, action, closed_until, note, entry_id, user_id) VALUES (?, 'year_close', ?, ?, ?, ?)")->execute([$cid, $end, "Profit $profit", $entry, $u['user_id']]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return ['year' => $year, 'profit' => $profit, 'entry_id' => $entry] + cl_status($cid);
}

// ─── VAT returns ──────────────────────────────────────────────

/** VAT of a period from the ledger (the filing entries themselves left out) plus the sales and purchase bases */
function cl_vat_figures(int $cid, string $from, string $to): array {
    $sum = function (string $key, string $expr) use ($cid, $from, $to) {
        $q = db()->prepare("SELECT COALESCE(SUM($expr), 0) FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id JOIN gl_accounts a ON a.id = l.account_id
                            WHERE e.company_id = ? AND a.system_key = ? AND e.date BETWEEN ? AND ? AND e.source_type NOT IN ('vat_file','vat_pay')");
        $q->execute([$cid, $key, $from, $to]); return round((float)$q->fetchColumn(), 2);
    };
    $one = function (string $sql) use ($cid, $from, $to) { $q = db()->prepare($sql); $q->execute([$cid, $from, $to]); return round((float)$q->fetchColumn(), 2); };
    $out = $sum('vat_output', 'l.credit - l.debit'); $in = $sum('vat_input', 'l.debit - l.credit');
    return ['from' => $from, 'to' => $to,
        'sales' => $one("SELECT COALESCE(SUM(subtotal), 0) FROM sales_invoices WHERE company_id = ? AND invoice_type <> 'opening' AND DATE(issued_at) BETWEEN ? AND ?"),
        'sales_credit_notes' => $one("SELECT COALESCE(SUM(subtotal), 0) FROM ar_credit_notes WHERE company_id = ? AND status = 'Approved' AND DATE(issued_at) BETWEEN ? AND ?"),
        'purchases' => $one("SELECT COALESCE(SUM(subtotal), 0) FROM ap_invoices WHERE company_id = ? AND status = 'Approved' AND is_opening = 0 AND invoice_date BETWEEN ? AND ?")
                     + $one("SELECT COALESCE(SUM(amount), 0) FROM petty_expenses WHERE company_id = ? AND status = 'Posted' AND vat_amount > 0 AND date BETWEEN ? AND ?"),
        'output_vat' => $out, 'input_vat' => $in, 'net' => round($out - $in, 2)];
}
function cl_vat_file(array $u, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $from = fin_date($b['from'] ?? '', 'from'); $to = fin_date($b['to'] ?? '', 'to');
    if ($to < $from) error_response('The period ends before it starts', 422);
    if ($to >= date('Y-m-d')) error_response('A VAT return is filed after the period has ended', 422);
    if (cl_count('SELECT COUNT(*) FROM vat_returns WHERE company_id = ? AND period_from <= ? AND period_to >= ?', [$cid, $to, $from])) error_response('A VAT return already covers part of this period', 409);
    $f = cl_vat_figures($cid, $from, $to);
    $closed = fin_closed_until($cid);
    $date = $closed !== '' && $to <= $closed ? date('Y-m-d') : $to;          // the filing entry only moves VAT between VAT accounts
    $lines = [];
    if ($f['output_vat'] != 0) $lines[] = [fin_acct_or_fail($cid, 'vat_output'), max(0, $f['output_vat']), max(0, -$f['output_vat']), 'Output VAT filed'];
    if ($f['input_vat'] != 0) $lines[] = [fin_acct_or_fail($cid, 'vat_input'), max(0, -$f['input_vat']), max(0, $f['input_vat']), 'Input VAT filed'];
    if ($f['net'] != 0) $lines[] = [fin_acct_or_fail($cid, 'vat_payable'), max(0, -$f['net']), max(0, $f['net']), $f['net'] > 0 ? 'Payable to ZATCA' : 'Refundable by ZATCA'];
    db()->beginTransaction();
    try {
        $number = crud_next_number('VAT', 'vat_returns', $cid);
        db()->prepare('INSERT INTO vat_returns (company_id, number, period_from, period_to, output_vat, input_vat, net, reference, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $from, $to, $f['output_vat'], $f['input_vat'], $f['net'], tr_text($b['reference'] ?? null, 100), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $entry = count($lines) >= 2 ? fin_post($cid, $date, "VAT return $number ($from to $to)", 'vat_file', $id, $lines, (int)$u['user_id']) : null;
        db()->prepare('UPDATE vat_returns SET filed_entry_id = ?, status = IF(ABS(net) < 0.005, \'Paid\', status) WHERE id = ?')->execute([$entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return cl_vat_row($cid, $id);
}
function cl_vat_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM vat_returns WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['output_vat', 'input_vat', 'net'] as $f) $r[$f] = (float)$r[$f];
    return $r;
}
function cl_vat_pay(array $u, int $id, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $r = cl_vat_row($cid, $id);
    if ($r['status'] !== 'Filed') error_response('This VAT return is already settled', 409);
    $bank = tr_account($cid, (int)($b['account_id'] ?? 0));
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date'); fin_assert_open($cid, $date);
    $p = fin_acct_or_fail($cid, 'vat_payable'); $amt = abs($r['net']);
    $lines = $r['net'] > 0 ? [[$p, $amt, 0, 'VAT paid ' . $r['number']], [(int)$bank['gl_account_id'], 0, $amt, 'ZATCA ' . ($b['reference'] ?? '')]]
                           : [[(int)$bank['gl_account_id'], $amt, 0, 'VAT refund ' . $r['number']], [$p, 0, $amt, 'ZATCA refund']];
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $date, ($r['net'] > 0 ? 'VAT paid: ' : 'VAT refund: ') . $r['number'], 'vat_pay', $id, $lines, (int)$u['user_id']);
        db()->prepare("UPDATE vat_returns SET status = 'Paid', paid_entry_id = ?, paid_on = ? WHERE id = ?")->execute([$entry, $date, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return cl_vat_row($cid, $id);
}

// ─── statements ───────────────────────────────────────────────

function cl_balances(int $cid, ?string $from, string $to, array $types, bool $skipYearClose, ?int $costCenter = null): array {
    $w = 'e.company_id = ? AND e.date <= ?' . ($from ? ' AND e.date >= ?' : '') . ($skipYearClose ? " AND e.source_type <> 'year_close'" : '') . ($costCenter ? ' AND l.cost_center_id = ' . (int)$costCenter : '');
    $p = $from ? [$cid, $to, $from] : [$cid, $to];
    $in = implode(',', array_map(fn($t) => db()->quote($t), $types));
    $q = db()->prepare("SELECT a.id, a.code, a.name_en, a.name_ar, a.type, a.system_key, SUM(l.debit - l.credit) AS dr FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id JOIN gl_accounts a ON a.id = l.account_id
                        WHERE $w AND a.type IN ($in) GROUP BY a.id, a.code, a.name_en, a.name_ar, a.type, a.system_key HAVING ABS(dr) > 0.004 ORDER BY a.code");
    $q->execute($p);
    return array_map(function ($r) {
        $dr = round((float)$r['dr'], 2);
        return ['account_id' => (int)$r['id'], 'code' => $r['code'], 'name_en' => $r['name_en'], 'name_ar' => $r['name_ar'], 'type' => $r['type'], 'system_key' => $r['system_key'],
                'amount' => in_array($r['type'], ['asset', 'expense'], true) ? $dr : -$dr];
    }, $q->fetchAll());
}
function cl_income_statement(int $cid, string $from, string $to, ?int $costCenter = null): array {
    $rows = cl_balances($cid, $from, $to, ['revenue', 'expense'], true, $costCenter);
    $bud = db()->prepare('SELECT account_id, SUM(amount) FROM budget_lines WHERE company_id = ? AND STR_TO_DATE(CONCAT(year, \'-\', month, \'-01\'), \'%Y-%c-%d\') BETWEEN ? AND ? GROUP BY account_id');
    $bud->execute([$costCenter ? 0 : $cid, date('Y-m-01', strtotime($from)), $to]);     // budgets are per company, not per cost centre
    $budget = []; foreach ($bud->fetchAll(PDO::FETCH_NUM) as [$a, $v]) $budget[(int)$a] = round((float)$v, 2);
    $cogsKeys = ['cogs', 'price_variance', 'waste'];
    $sec = ['revenue' => [], 'cost_of_sales' => [], 'expenses' => []];
    foreach ($rows as $r) {
        $r['budget'] = $budget[$r['account_id']] ?? null; unset($budget[$r['account_id']]);
        $sec[$r['type'] === 'revenue' ? 'revenue' : (in_array($r['system_key'], $cogsKeys, true) ? 'cost_of_sales' : 'expenses')][] = $r;
    }
    if ($budget) {        // budgeted accounts with no actual yet
        $n = db()->prepare('SELECT id, code, name_en, name_ar, type, system_key FROM gl_accounts WHERE id = ?');
        foreach ($budget as $a => $v) { $n->execute([$a]); $x = $n->fetch(); if (!$x) continue;
            $sec[$x['type'] === 'revenue' ? 'revenue' : (in_array($x['system_key'], $cogsKeys, true) ? 'cost_of_sales' : 'expenses')][] = ['account_id' => $a, 'code' => $x['code'], 'name_en' => $x['name_en'], 'name_ar' => $x['name_ar'], 'type' => $x['type'], 'system_key' => $x['system_key'], 'amount' => 0.0, 'budget' => $v]; }
    }
    $t = fn($k) => round(array_sum(array_column($sec[$k], 'amount')), 2);
    $gross = round($t('revenue') - $t('cost_of_sales'), 2);
    return ['from' => $from, 'to' => $to, 'sections' => $sec, 'revenue' => $t('revenue'), 'cost_of_sales' => $t('cost_of_sales'), 'gross_profit' => $gross,
            'expenses' => $t('expenses'), 'net_profit' => round($gross - $t('expenses'), 2)];
}
function cl_balance_sheet(int $cid, string $asOf): array {
    $rows = cl_balances($cid, null, $asOf, ['asset', 'liability', 'equity'], false);
    $pl = cl_balances($cid, null, $asOf, ['revenue', 'expense'], false);
    $profit = round(array_sum(array_map(fn($r) => $r['type'] === 'revenue' ? $r['amount'] : -$r['amount'], $pl)), 2);   // not yet closed into retained earnings
    $by = ['asset' => [], 'liability' => [], 'equity' => []];
    foreach ($rows as $r) $by[$r['type']][] = $r;
    $tot = fn($k) => round(array_sum(array_column($by[$k], 'amount')), 2);
    $eq = round($tot('equity') + $profit, 2);
    return ['as_of' => $asOf, 'assets' => $by['asset'], 'liabilities' => $by['liability'], 'equity' => $by['equity'], 'current_profit' => $profit,
            'total_assets' => $tot('asset'), 'total_liabilities' => $tot('liability'), 'total_equity' => $eq,
            'balanced' => abs($tot('asset') - $tot('liability') - $eq) < 0.01];
}
/** direct method: every entry that moved a bank / cash / petty account, by what it was (transfers between them are left out) */
function cl_cash_flow(int $cid, string $from, string $to): array {
    $q = db()->prepare('SELECT gl_account_id FROM treasury_accounts WHERE company_id = ?'); $q->execute([$cid]);
    $money = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (!$money) return ['from' => $from, 'to' => $to, 'opening' => 0, 'closing' => 0, 'groups' => [], 'net' => 0];
    $in = implode(',', $money);
    $open = 0.0; $close = 0.0; foreach ($money as $m) { $open += fin_balance($cid, $m, date('Y-m-d', strtotime("$from -1 day"))); $close += fin_balance($cid, $m, $to); }
    $q = db()->prepare("SELECT e.id, e.source_type, SUM(CASE WHEN l.account_id IN ($in) THEN l.debit - l.credit ELSE 0 END) AS cash,
                               SUM(CASE WHEN l.account_id NOT IN ($in) THEN 1 ELSE 0 END) AS other
                        FROM gl_entries e JOIN gl_lines l ON l.entry_id = e.id WHERE e.company_id = ? AND e.date BETWEEN ? AND ? GROUP BY e.id, e.source_type HAVING ABS(cash) > 0.004 AND other > 0");
    $q->execute([$cid, $from, $to]);
    $label = ['ar_receipt' => 'operating:Collections from customers', 'cheque_clear' => null, 'cheque_bounce' => 'operating:Collections from customers', 'ap_payment' => 'operating:Payments to suppliers',
              'petty_expense' => 'operating:Expenses paid', 'custody_issue' => 'operating:Market buying (cash advances)', 'custody_settle' => 'operating:Market buying (cash advances)',
              'payroll_pay' => 'operating:Salaries paid', 'vat_pay' => 'operating:VAT paid to ZATCA', 'prep_waste' => 'operating:Scrap sales', 'bank_adjust' => 'operating:Bank charges and interest',
              'fa_acquire' => 'investing:Fixed assets bought', 'fa_dispose' => 'investing:Fixed assets sold', 'opening' => 'financing:Opening balances and capital', 'manual' => 'financing:Other (manual entries)'];
    $groups = [];
    foreach ($q->fetchAll() as $r) {
        $cash = round((float)$r['cash'], 2);
        $g = $label[$r['source_type']] ?? 'operating:Other';
        if ($r['source_type'] === 'cheque_clear') $g = $cash > 0 ? 'operating:Collections from customers' : 'operating:Payments to suppliers';
        [$sec, $name] = explode(':', $g, 2);
        $groups[$g] = $groups[$g] ?? ['section' => $sec, 'name' => $name, 'amount' => 0.0];
        $groups[$g]['amount'] = round($groups[$g]['amount'] + $cash, 2);
    }
    $groups = array_values($groups);
    usort($groups, fn($a, $b) => [$a['section'], $a['name']] <=> [$b['section'], $b['name']]);
    return ['from' => $from, 'to' => $to, 'opening' => round($open, 2), 'groups' => $groups, 'net' => round($close - $open, 2), 'closing' => round($close, 2)];
}
/** stock on hand × batch cost, against the inventory and work-in-progress accounts */
function cl_inventory_valuation(int $cid): array {
    $q = db()->prepare('SELECT i.id, i.name, SUM(s.qty) AS kg, SUM(s.qty * COALESCE(b.unit_cost, 0)) AS value, SUM(CASE WHEN b.unit_cost IS NULL THEN s.qty ELSE 0 END) AS uncosted
                        FROM stock_ledger s JOIN item_batches b ON b.id = s.batch_id JOIN items i ON i.id = s.item_id WHERE s.company_id = ? GROUP BY i.id, i.name HAVING ABS(kg) > 0.0005 ORDER BY i.name');
    $q->execute([$cid]);
    $items = array_map(fn($r) => ['item_id' => (int)$r['id'], 'item_name' => $r['name'], 'kg' => round((float)$r['kg'], 3), 'value' => round((float)$r['value'], 2), 'uncosted_kg' => round((float)$r['uncosted'], 3)], $q->fetchAll());
    $stock = round(array_sum(array_column($items, 'value')), 2);
    $ledger = 0.0; foreach (['inventory'] as $k) if ($a = fin_acct($cid, $k)) $ledger += fin_balance($cid, $a);
    return ['items' => $items, 'stock_value' => $stock, 'ledger_value' => round($ledger, 2), 'difference' => round($stock - $ledger, 2)];
}
