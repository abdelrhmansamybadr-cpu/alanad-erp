<?php
// ─── Alanad ERP — fixed assets, budgets, payroll postings (finance step 4, tests/phase23_test.php) ───
//   • fixed asset: bought (Dr Fixed assets  Cr bank / payables / opening balance), straight-line depreciation by month
//     (one run per month, catching up missed months; Dr Depreciation  Cr Accumulated depreciation), disposal with gain or loss
//   • budget: an amount per account per month; the income statement shows it next to the actual
//   • payroll run per month: lines from the active employees (GOSI for Saudis / non-Saudis from the settings), edited while Draft,
//     approved by a second person (Dr Salaries, Dr GOSI employer  Cr Salaries payable, Cr GOSI payable, Cr other income for deductions),
//     paid from a bank (Dr Salaries payable  Cr Bank) with a bank file, and GOSI paid (Dr GOSI payable  Cr Bank)
require_once __DIR__ . '/treasury.php';

function ap_month_end(string $period): string { return date('Y-m-t', strtotime($period . '-01')); }
function ap_period(mixed $v): string {
    if (!is_string($v) || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $v)) error_response('period must be YYYY-MM', 422);
    return $v;
}
function ap_months_between(string $fromDate, string $period): int {   // full months from the month of $fromDate up to and including $period
    [$y1, $m1] = array_map('intval', explode('-', substr($fromDate, 0, 7))); [$y2, $m2] = array_map('intval', explode('-', $period));
    return max(0, ($y2 - $y1) * 12 + ($m2 - $m1) + 1);
}

// ─── fixed assets ─────────────────────────────────────────────

function fa_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM fixed_assets WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['cost', 'salvage', 'accumulated', 'proceeds'] as $f) $r[$f] = $r[$f] !== null ? (float)$r[$f] : null;
    $r['book_value'] = round($r['cost'] - $r['accumulated'], 2);
    $r['monthly'] = round(($r['cost'] - $r['salvage']) / max(1, (int)$r['life_months']), 2);
    return $r;
}
function fa_list(int $cid): array {
    $q = db()->prepare('SELECT id FROM fixed_assets WHERE company_id = ? ORDER BY status, code'); $q->execute([$cid]);
    return array_map(fn($id) => fa_row($cid, (int)$id), $q->fetchAll(PDO::FETCH_COLUMN));
}
function fa_create(array $u, array $b): array {
    fin_need($u, 'fixed-assets', 'approve');
    $cid = (int)$u['company_id'];
    $name = tr_text($b['name'] ?? null, 255);
    if ($name === null) error_response('A name is required', 422);
    $date = fin_date($b['acquired_on'] ?? date('Y-m-d'), 'acquired_on');
    if ($date > date('Y-m-d')) error_response('The purchase date cannot be in the future', 422);
    $cost = fin_money($b['cost'] ?? null, 'cost');
    $min = (float)wf_setting($cid, 'finance.capitalise_above', '2000');
    if ($cost < $min) error_response('Below ' . number_format($min, 2, '.', '') . ' SAR an item is an expense, not a fixed asset (setting finance.capitalise_above)', 422);
    $salvage = isset($b['salvage']) && $b['salvage'] !== '' ? fin_money($b['salvage'], 'salvage', true) : 0.0;
    if ($salvage >= $cost) error_response('The salvage value must be below the cost', 422);
    $life = (int)($b['life_months'] ?? 0);
    if ($life < 1 || $life > 600) error_response('life_months must be between 1 and 600', 422);
    $paid = $b['paid_from'] ?? 'bank';
    if ($paid === 'bank') $credit = (int)tr_account($cid, (int)($b['account_id'] ?? 0))['gl_account_id'];
    elseif ($paid === 'payable') $credit = fin_acct_or_fail($cid, 'ap');
    elseif ($paid === 'opening') $credit = fin_acct_or_fail($cid, 'opening_equity');
    else error_response('paid_from must be bank, payable or opening', 422);
    fin_assert_open($cid, $date);
    db()->beginTransaction();
    try {
        $last = db()->prepare("SELECT code FROM fixed_assets WHERE company_id = ? AND code LIKE 'FA-%' ORDER BY id DESC LIMIT 1"); $last->execute([$cid]);
        $l = $last->fetchColumn(); $code = 'FA-' . str_pad((string)($l ? (int)substr($l, 3) + 1 : 1), 4, '0', STR_PAD_LEFT);
        db()->prepare('INSERT INTO fixed_assets (company_id, code, name, category, acquired_on, cost, salvage, life_months, credit_account_id, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $code, $name, tr_text($b['category'] ?? null, 100), $date, $cost, $salvage, $life, $credit, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $entry = fin_post($cid, $date, "Fixed asset $code: $name", 'fa_acquire', $id, [[fin_acct_or_fail($cid, 'fa_cost'), $cost, 0, $name], [$credit, 0, $cost, $paid === 'opening' ? 'Opening balance' : "Bought $code"]], (int)$u['user_id']);
        db()->prepare('UPDATE fixed_assets SET entry_id = ? WHERE id = ?')->execute([$entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fa_row($cid, $id);
}
/** depreciation up to the end of $period for every active asset, missed months included; one run per month, in order */
function fa_depreciate(array $u, array $b): array {
    fin_need($u, 'fixed-assets', 'approve');
    $cid = (int)$u['company_id'];
    $period = ap_period($b['period'] ?? '');
    if ($period > date('Y-m')) error_response('Depreciation is run for the current or a past month', 422);
    $last = db()->prepare('SELECT MAX(period) FROM depreciation_runs WHERE company_id = ?'); $last->execute([$cid]);
    $lastP = $last->fetchColumn();
    if ($lastP && $period <= $lastP) error_response("Depreciation has already been run up to $lastP", 409);
    $end = ap_month_end($period);
    fin_assert_open($cid, $end);
    $q = db()->prepare("SELECT * FROM fixed_assets WHERE company_id = ? AND status = 'Active' AND acquired_on <= ? AND depreciated_months < life_months"); $q->execute([$cid, $end]);
    $plan = []; $total = 0.0;
    foreach ($q->fetchAll() as $a) {
        $due = min((int)$a['life_months'], ap_months_between($a['acquired_on'], $period));
        $months = $due - (int)$a['depreciated_months'];
        if ($months <= 0) continue;
        $base = (float)$a['cost'] - (float)$a['salvage'];
        $amt = $due >= (int)$a['life_months'] ? round($base - (float)$a['accumulated'], 2) : round($base / (int)$a['life_months'] * $months, 2);   // the last month takes the rounding
        if ($amt <= 0) continue;
        $plan[] = [(int)$a['id'], $months, $amt, $a['code']]; $total += $amt;
    }
    $total = round($total, 2);
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO depreciation_runs (company_id, period, total, assets, created_by) VALUES (?,?,?,?,?)')->execute([$cid, $period, $total, count($plan), $u['user_id']]);
        $run = (int)db()->lastInsertId(); $entry = null;
        if ($total > 0) {
            $entry = fin_post($cid, $end, "Depreciation $period (" . count($plan) . ' assets)', 'depreciation', $run, [[fin_acct_or_fail($cid, 'depreciation'), $total, 0, "Depreciation $period"], [fin_acct_or_fail($cid, 'fa_accum'), 0, $total, "Depreciation $period"]], (int)$u['user_id']);
            $upd = db()->prepare('UPDATE fixed_assets SET depreciated_months = depreciated_months + ?, accumulated = accumulated + ? WHERE id = ?');
            foreach ($plan as [$id, $m, $amt]) $upd->execute([$m, $amt, $id]);
        }
        db()->prepare('UPDATE depreciation_runs SET entry_id = ? WHERE id = ?')->execute([$entry, $run]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return ['period' => $period, 'total' => $total, 'assets' => array_map(fn($p) => ['id' => $p[0], 'code' => $p[3], 'months' => $p[1], 'amount' => $p[2]], $plan)];
}
function fa_dispose(array $u, int $id, array $b): array {
    fin_need($u, 'fixed-assets', 'approve');
    $cid = (int)$u['company_id'];
    $a = fa_row($cid, $id);
    if ($a['status'] !== 'Active') error_response('This asset is already disposed', 409);
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
    if ($date < $a['acquired_on']) error_response('The asset cannot leave before it was bought', 422);
    fin_assert_open($cid, $date);
    $proceeds = isset($b['proceeds']) && $b['proceeds'] !== '' ? fin_money($b['proceeds'], 'proceeds', true) : 0.0;
    $gain = round($proceeds - $a['book_value'], 2);
    $lines = [];
    if ($a['accumulated'] > 0) $lines[] = [fin_acct_or_fail($cid, 'fa_accum'), $a['accumulated'], 0, 'Accumulated depreciation ' . $a['code']];
    if ($proceeds > 0) $lines[] = [(int)tr_account($cid, (int)($b['account_id'] ?? 0))['gl_account_id'], $proceeds, 0, 'Sale of ' . $a['code']];
    if ($gain < 0) $lines[] = [fin_acct_or_fail($cid, 'other_expense'), -$gain, 0, 'Loss on disposal ' . $a['code']];
    $lines[] = [fin_acct_or_fail($cid, 'fa_cost'), 0, $a['cost'], 'Cost ' . $a['code']];
    if ($gain > 0) $lines[] = [fin_acct_or_fail($cid, 'other_income'), 0, $gain, 'Gain on disposal ' . $a['code']];
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $date, 'Disposal of ' . $a['code'] . ' ' . $a['name'], 'fa_dispose', $id, $lines, (int)$u['user_id']);
        db()->prepare("UPDATE fixed_assets SET status = 'Disposed', disposed_on = ?, proceeds = ?, dispose_entry_id = ? WHERE id = ?")->execute([$date, $proceeds, $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fa_row($cid, $id) + ['gain' => $gain];
}

// ─── budgets ──────────────────────────────────────────────────

function bd_get(int $cid, int $year): array {
    $q = db()->prepare('SELECT b.account_id, a.code, a.name_en, a.name_ar, a.type, b.month, b.amount FROM budget_lines b JOIN gl_accounts a ON a.id = b.account_id WHERE b.company_id = ? AND b.year = ? ORDER BY a.code, b.month');
    $q->execute([$cid, $year]);
    $by = [];
    foreach ($q->fetchAll() as $r) {
        $k = (int)$r['account_id'];
        $by[$k] = $by[$k] ?? ['account_id' => $k, 'code' => $r['code'], 'name_en' => $r['name_en'], 'name_ar' => $r['name_ar'], 'type' => $r['type'], 'months' => array_fill(0, 12, 0.0), 'total' => 0.0];
        $by[$k]['months'][(int)$r['month'] - 1] = (float)$r['amount']; $by[$k]['total'] = round($by[$k]['total'] + (float)$r['amount'], 2);
    }
    return ['year' => $year, 'accounts' => array_values($by)];
}
function bd_put(array $u, array $b): array {
    fin_need($u, 'budgets', 'edit');
    $cid = (int)$u['company_id'];
    $year = (int)($b['year'] ?? 0);
    if ($year < 2000 || $year > 2100) error_response('Give the budget year', 422);
    $acc = db()->prepare("SELECT 1 FROM gl_accounts WHERE id = ? AND company_id = ? AND type IN ('revenue','expense') AND is_postable = 1");
    $acc->execute([(int)($b['account_id'] ?? 0), $cid]);
    if (!$acc->fetchColumn()) error_response('A budget is set for a revenue or expense account', 422);
    $months = $b['months'] ?? null;
    if (!is_array($months) || count($months) !== 12) error_response('months must hold 12 amounts (January to December)', 422);
    db()->beginTransaction();
    try {
        db()->prepare('DELETE FROM budget_lines WHERE company_id = ? AND year = ? AND account_id = ?')->execute([$cid, $year, (int)$b['account_id']]);
        $ins = db()->prepare('INSERT INTO budget_lines (company_id, year, account_id, month, amount) VALUES (?,?,?,?,?)');
        foreach (array_values($months) as $i => $v) { $v = fin_money($v === '' || $v === null ? 0 : $v, 'month ' . ($i + 1), true); if ($v > 0) $ins->execute([$cid, $year, (int)$b['account_id'], $i + 1, $v]); }
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return bd_get($cid, $year);
}

// ─── payroll ──────────────────────────────────────────────────

function pr_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM payroll_runs WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['gross', 'deductions', 'gosi_employee', 'gosi_employer', 'net'] as $f) $r[$f] = (float)$r[$f];
    $l = db()->prepare('SELECT * FROM payroll_lines WHERE run_id = ? ORDER BY employee_name'); $l->execute([$id]);
    $r['lines'] = array_map(function ($x) { foreach (['basic', 'allowances', 'overtime', 'deductions', 'gosi_employee', 'gosi_employer', 'net'] as $f) $x[$f] = (float)$x[$f]; $x['saudi'] = (bool)$x['saudi']; return $x; }, $l->fetchAll());
    return $r;
}
function pr_calc(int $cid, array $l): array {
    $base = (float)$l['basic'] + (float)$l['allowances'];
    $ee = $l['saudi'] ? round($base * (float)wf_setting($cid, 'payroll.gosi_employee_pct', '9.75') / 100, 2) : 0.0;
    $er = round($base * (float)wf_setting($cid, $l['saudi'] ? 'payroll.gosi_employer_pct' : 'payroll.gosi_non_saudi_pct', $l['saudi'] ? '11.75' : '2') / 100, 2);
    $net = round($base + (float)$l['overtime'] - (float)$l['deductions'] - $ee, 2);
    return [$ee, $er, $net];
}
function pr_totals(int $id): void {
    db()->prepare('UPDATE payroll_runs r JOIN (SELECT run_id, SUM(basic + allowances + overtime) g, SUM(deductions) d, SUM(gosi_employee) ee, SUM(gosi_employer) er, SUM(net) n FROM payroll_lines WHERE run_id = ? GROUP BY run_id) t ON t.run_id = r.id
                   SET r.gross = t.g, r.deductions = t.d, r.gosi_employee = t.ee, r.gosi_employer = t.er, r.net = t.n WHERE r.id = ?')->execute([$id, $id]);
}
function pr_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $period = ap_period($b['period'] ?? '');
    $dup = db()->prepare("SELECT 1 FROM payroll_runs WHERE company_id = ? AND period = ? AND status <> 'Cancelled'"); $dup->execute([$cid, $period]);
    if ($dup->fetchColumn()) error_response("There is already a payroll for $period", 409);
    $emp = db()->prepare("SELECT id, first_name, last_name, nationality, salary, iban FROM employees WHERE company_id = ? AND COALESCE(status, 'Active') NOT IN ('Left','Terminated','Inactive','Resigned') AND salary > 0
                          AND (date_of_joining IS NULL OR date_of_joining <= ?) ORDER BY first_name, last_name");
    $emp->execute([$cid, ap_month_end($period)]);
    $people = $emp->fetchAll();
    if (!$people) error_response('No active employee has a salary: enter salaries under HR → Employees first', 422);
    db()->beginTransaction();
    try {
        $number = crud_next_number('PAYR', 'payroll_runs', $cid);
        db()->prepare('INSERT INTO payroll_runs (company_id, number, period, created_by) VALUES (?,?,?,?)')->execute([$cid, $number, $period, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO payroll_lines (run_id, employee_id, employee_name, saudi, basic, gosi_employee, gosi_employer, net, iban) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($people as $p) {
            $saudi = (bool)preg_match('/saudi|^sa$|^ksa$|سعود/iu', trim((string)$p['nationality']));
            $l = ['basic' => (float)$p['salary'], 'allowances' => 0, 'overtime' => 0, 'deductions' => 0, 'saudi' => $saudi];
            [$ee, $er, $net] = pr_calc($cid, $l);
            $ins->execute([$id, $p['id'], trim($p['first_name'] . ' ' . $p['last_name']), $saudi ? 1 : 0, $l['basic'], $ee, $er, $net, $p['iban']]);
        }
        pr_totals($id);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return pr_row($cid, $id);
}
function pr_line(array $u, int $runId, int $lineId, array $b): array {
    $cid = (int)$u['company_id'];
    $r = pr_row($cid, $runId);
    if ($r['status'] !== 'Draft') error_response('Only a draft payroll can be changed', 409);
    $q = db()->prepare('SELECT * FROM payroll_lines WHERE id = ? AND run_id = ?'); $q->execute([$lineId, $runId]);
    $l = $q->fetch();
    if (!$l) error_response('Line not found', 404);
    foreach (['allowances', 'overtime', 'deductions'] as $f) if (array_key_exists($f, $b)) $l[$f] = fin_money($b[$f], $f, true);
    $l['saudi'] = (bool)$l['saudi'];
    [$ee, $er, $net] = pr_calc($cid, $l);
    if ($net < 0) error_response('The deductions are larger than the pay', 422);
    db()->prepare('UPDATE payroll_lines SET allowances = ?, overtime = ?, deductions = ?, gosi_employee = ?, gosi_employer = ?, net = ? WHERE id = ?')->execute([$l['allowances'], $l['overtime'], $l['deductions'], $ee, $er, $net, $lineId]);
    pr_totals($runId);
    return pr_row($cid, $runId);
}
function pr_action(array $u, int $id, string $act, array $b): array {
    $cid = (int)$u['company_id'];
    $r = pr_row($cid, $id);
    $end = ap_month_end($r['period']);
    if ($act === 'cancel') {
        if ($r['status'] !== 'Draft') error_response('Only a draft payroll can be cancelled', 409);
        db()->prepare("UPDATE payroll_runs SET status = 'Cancelled' WHERE id = ?")->execute([$id]);
        return pr_row($cid, $id);
    }
    fin_need($u, 'payroll-runs', 'approve');
    if ($act === 'approve') {
        if ($r['status'] !== 'Draft') error_response('This payroll is ' . $r['status'], 409);
        if ((int)$r['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You prepared this payroll: another person must approve it', 403);
        fin_assert_open($cid, $end);
        $gross = round($r['gross'], 2);
        $lines = [[fin_acct_or_fail($cid, 'salaries'), $gross, 0, 'Salaries ' . $r['period']]];
        if ($r['gosi_employer'] > 0) $lines[] = [fin_acct_or_fail($cid, 'gosi_expense'), $r['gosi_employer'], 0, 'GOSI employer share'];
        $lines[] = [fin_acct_or_fail($cid, 'salaries_payable'), 0, $r['net'], 'Net pay ' . $r['period']];
        if ($r['gosi_employee'] + $r['gosi_employer'] > 0) $lines[] = [fin_acct_or_fail($cid, 'gosi_payable'), 0, round($r['gosi_employee'] + $r['gosi_employer'], 2), 'GOSI ' . $r['period']];
        if ($r['deductions'] > 0) $lines[] = [fin_acct_or_fail($cid, 'other_income'), 0, $r['deductions'], 'Deductions from pay ' . $r['period']];
        db()->beginTransaction();
        try {
            $entry = fin_post($cid, $end, 'Payroll ' . $r['number'] . ' (' . $r['period'] . ')', 'payroll', $id, $lines, (int)$u['user_id']);
            db()->prepare("UPDATE payroll_runs SET status = 'Approved', approved_by = ?, approved_at = NOW(), accrual_entry_id = ? WHERE id = ?")->execute([$u['user_id'], $entry, $id]);
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    } elseif ($act === 'pay' || $act === 'pay-gosi') {
        $gosi = $act === 'pay-gosi';
        if ($gosi ? !in_array($r['status'], ['Approved', 'Paid'], true) || $r['gosi_entry_id'] : $r['status'] !== 'Approved') error_response($gosi ? 'GOSI is paid once, after the payroll is approved' : 'Only an approved payroll is paid', 409);
        $bank = tr_account($cid, (int)($b['account_id'] ?? 0));
        $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
        if ($date < $end && !$gosi && $date < date('Y-m-d', strtotime($end . ' -10 days'))) error_response('Salaries are paid at the end of the month at the earliest', 422);
        fin_assert_open($cid, $date);
        $amt = $gosi ? round($r['gosi_employee'] + $r['gosi_employer'], 2) : $r['net'];
        if ($amt <= 0) error_response('Nothing to pay', 409);
        db()->beginTransaction();
        try {
            $entry = fin_post($cid, $date, ($gosi ? 'GOSI paid ' : 'Salaries paid ') . $r['number'], $gosi ? 'payroll_gosi' : 'payroll_pay', $id,
                [[fin_acct_or_fail($cid, $gosi ? 'gosi_payable' : 'salaries_payable'), $amt, 0, $r['period']], [(int)$bank['gl_account_id'], 0, $amt, ($gosi ? 'GOSI ' : 'Payroll ') . $r['period']]], (int)$u['user_id']);
            if ($gosi) db()->prepare('UPDATE payroll_runs SET gosi_entry_id = ? WHERE id = ?')->execute([$entry, $id]);
            else db()->prepare("UPDATE payroll_runs SET status = 'Paid', paid_at = ?, bank_account_id = ?, payment_entry_id = ? WHERE id = ?")->execute([$date, $bank['id'], $entry, $id]);
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    } else error_response('Unknown action', 404);
    return pr_row($cid, $id);
}
