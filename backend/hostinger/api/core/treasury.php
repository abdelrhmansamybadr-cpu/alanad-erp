<?php
// ─── Alanad ERP — treasury (finance step 2, tests/phase21_test.php) ───
//   • bank / cash / petty-cash accounts: each is a ledger account; the balance is the ledger balance
//   • transfers between them (bank → petty cash = replenishing the float): a second person approves (finance.transfer_approval)
//   • cheques: a received cheque waits in "cheques under collection", a written one in "cheques issued"; clearing moves it to the bank,
//     bouncing puts the debt back on the customer / supplier and re-opens their invoices
//   • petty-cash expenses: never more than the float holds; posted Dr expense (+ VAT input)  Cr petty cash
//   • bank statements: lines imported (CSV / Excel), matched automatically to the ledger (same amount, close date, reference first),
//     by hand, or booked as an adjustment (bank charges, interest...) — the reconciliation shows what is still open on each side
require_once __DIR__ . '/finance.php';

function tr_text(mixed $v, int $max): ?string { $v = trim((string)($v ?? '')); return $v === '' ? null : mb_substr($v, 0, $max); }
function tr_account(int $cid, int $id, ?string $kind = null): array {
    $q = db()->prepare('SELECT t.*, a.code, a.name_en AS gl_name FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.id = ? AND t.company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Bank / cash account not found', 404);
    if ($kind && $r['kind'] !== $kind) error_response("This is not a $kind account", 422);
    if (!(int)$r['is_active']) error_response('This account is closed', 409);
    return $r;
}
function tr_checker(int $cid, array $row, array $u, string $what): void {
    if ((int)$row['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response("You entered this $what: another person must decide", 403);
}

// ─── accounts ─────────────────────────────────────────────────

function tr_accounts(int $cid): array {
    $q = db()->prepare('SELECT t.*, a.code FROM treasury_accounts t JOIN gl_accounts a ON a.id = t.gl_account_id WHERE t.company_id = ? ORDER BY t.kind, a.code');
    $q->execute([$cid]);
    $un = db()->prepare("SELECT COUNT(*) FROM bank_statement_lines l JOIN bank_statements s ON s.id = l.statement_id WHERE s.account_id = ? AND l.status = 'Unmatched'");
    return array_map(function ($r) use ($cid, $un) {
        $un->execute([$r['id']]);
        return ['id' => (int)$r['id'], 'gl_account_id' => (int)$r['gl_account_id'], 'code' => $r['code'], 'kind' => $r['kind'], 'name' => $r['name'], 'bank_name' => $r['bank_name'], 'iban' => $r['iban'],
            'custodian_user_id' => $r['custodian_user_id'] !== null ? (int)$r['custodian_user_id'] : null, 'float_limit' => (float)$r['float_limit'], 'is_active' => (bool)$r['is_active'],
            'balance' => fin_balance($cid, (int)$r['gl_account_id']), 'unmatched_lines' => (int)$un->fetchColumn()];
    }, $q->fetchAll());
}

function tr_create_account(array $u, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $kind = $b['kind'] ?? '';
    if (!in_array($kind, ['bank', 'cash', 'petty'], true)) error_response('kind must be bank, cash or petty', 422);
    $name = tr_text($b['name'] ?? null, 160);
    if ($name === null) error_response('A name is required', 422);
    $iban = tr_text($b['iban'] ?? null, 40);
    if ($iban !== null && !preg_match('/^SA\d{2}[0-9A-Z]{20}$/', strtoupper(str_replace(' ', '', $iban)))) error_response('A Saudi IBAN is SA followed by 22 digits/letters', 422);
    $custodian = !empty($b['custodian_user_id']) ? (int)$b['custodian_user_id'] : null;
    if ($kind === 'petty' && !$custodian) error_response('Choose the person who holds the petty cash', 422);
    if ($custodian) { $c = db()->prepare('SELECT 1 FROM users WHERE id = ? AND company_id = ?'); $c->execute([$custodian, $cid]); if (!$c->fetchColumn()) error_response('Custodian not found', 422); }
    $limit = isset($b['float_limit']) && $b['float_limit'] !== '' ? fin_money($b['float_limit'], 'float_limit', true) : 0.0;
    $opening = isset($b['opening_balance']) && $b['opening_balance'] !== '' ? fin_money($b['opening_balance'], 'opening_balance', true) : 0.0;
    [$lo, $hi] = $kind === 'petty' ? [1161, 1199] : [1111, 1149];
    db()->beginTransaction();
    try {
        $used = db()->prepare('SELECT code FROM gl_accounts WHERE company_id = ? AND code BETWEEN ? AND ?'); $used->execute([$cid, (string)$lo, (string)$hi]);
        $taken = array_flip($used->fetchAll(PDO::FETCH_COLUMN)); $code = null;
        for ($i = $lo; $i <= $hi; $i++) if (!isset($taken[(string)$i])) { $code = (string)$i; break; }
        if (!$code) error_response('No free account code left for this kind of account', 409);
        $parent = db()->prepare("SELECT id FROM gl_accounts WHERE company_id = ? AND code = '1000'"); $parent->execute([$cid]);
        db()->prepare("INSERT INTO gl_accounts (company_id, code, name_en, name_ar, type, is_postable, parent_id) VALUES (?,?,?,?, 'asset', 1, ?)")->execute([$cid, $code, $name, $name, $parent->fetchColumn() ?: null]);
        $gl = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO treasury_accounts (company_id, gl_account_id, kind, name, bank_name, iban, custodian_user_id, float_limit) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$cid, $gl, $kind, $name, tr_text($b['bank_name'] ?? null, 160), $iban ? strtoupper(str_replace(' ', '', $iban)) : null, $custodian, $limit]);
        $id = (int)db()->lastInsertId();
        if ($opening > 0) {
            $date = fin_date($b['opening_date'] ?? date('Y-m-d'), 'opening_date'); fin_assert_open($cid, $date);
            fin_post($cid, $date, 'Opening balance ' . $name, 'opening', $id, [[$gl, $opening, 0, 'Opening balance'], [fin_acct_or_fail($cid, 'opening_equity'), 0, $opening, 'Opening balance']], (int)$u['user_id']);
        }
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    foreach (tr_accounts($cid) as $a) if ($a['id'] === $id) return $a;
    return [];
}

function tr_update_account(array $u, int $id, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $q = db()->prepare('SELECT * FROM treasury_accounts WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $a = $q->fetch();
    if (!$a) error_response('Not found', 404);
    if (array_key_exists('is_active', $b) && !$b['is_active'] && abs(fin_balance($cid, (int)$a['gl_account_id'])) > 0.004) error_response('Move the balance out before closing the account', 409);
    db()->prepare('UPDATE treasury_accounts SET name = ?, bank_name = ?, float_limit = ?, custodian_user_id = ?, is_active = ? WHERE id = ?')
        ->execute([tr_text($b['name'] ?? null, 160) ?? $a['name'], array_key_exists('bank_name', $b) ? tr_text($b['bank_name'], 160) : $a['bank_name'],
                   isset($b['float_limit']) ? fin_money($b['float_limit'], 'float_limit', true) : $a['float_limit'], $b['custodian_user_id'] ?? $a['custodian_user_id'],
                   array_key_exists('is_active', $b) ? ($b['is_active'] ? 1 : 0) : $a['is_active'], $id]);
    foreach (tr_accounts($cid) as $x) if ($x['id'] === $id) return $x;
    return [];
}

// ─── transfers ────────────────────────────────────────────────

function tr_transfer_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT t.*, f.name AS from_name, o.name AS to_name FROM treasury_transfers t JOIN treasury_accounts f ON f.id = t.from_account_id JOIN treasury_accounts o ON o.id = t.to_account_id WHERE t.id = ? AND t.company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    $r['amount'] = (float)$r['amount'];
    return $r;
}
function tr_transfer_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $from = tr_account($cid, (int)($b['from_account_id'] ?? 0)); $to = tr_account($cid, (int)($b['to_account_id'] ?? 0));
    if ((int)$from['id'] === (int)$to['id']) error_response('Choose two different accounts', 422);
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
    fin_assert_open($cid, $date);
    tr_transfer_check($cid, $from, $to, $amount, 0);
    db()->beginTransaction();
    try {
        $number = crud_next_number('TRF', 'treasury_transfers', $cid);
        db()->prepare('INSERT INTO treasury_transfers (company_id, number, date, from_account_id, to_account_id, amount, reference, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $date, $from['id'], $to['id'], $amount, tr_text($b['reference'] ?? null, 100), tr_text($b['notes'] ?? null, 500), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        if (wf_setting($cid, 'finance.transfer_approval', '1') !== '1') tr_transfer_post($cid, $id, $u, null);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_transfer_row($cid, $id);
}
/** money must be there, and a petty-cash float never goes above its limit (transfers still waiting count) */
function tr_transfer_check(int $cid, array $from, array $to, float $amount, int $except): void {
    $pend = function (string $col, int $acct) use ($except) {
        $q = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM treasury_transfers WHERE $col = ? AND status = 'Pending' AND id <> ?"); $q->execute([$acct, $except]); return (float)$q->fetchColumn();
    };
    $avail = fin_balance($cid, (int)$from['gl_account_id']) - $pend('from_account_id', (int)$from['id']);
    if ($from['kind'] !== 'bank' && $amount > $avail + 0.004) error_response($from['name'] . ' holds only ' . number_format(max(0, $avail), 2, '.', ''), 422);
    if ($to['kind'] === 'petty' && (float)$to['float_limit'] > 0) {
        $after = fin_balance($cid, (int)$to['gl_account_id']) + $pend('to_account_id', (int)$to['id']) + $amount;
        if ($after > (float)$to['float_limit'] + 0.004) error_response('The petty cash would hold ' . number_format($after, 2, '.', '') . ', above its limit of ' . number_format((float)$to['float_limit'], 2, '.', ''), 422);
    }
}
function tr_transfer_post(int $cid, int $id, array $u, ?string $note): void {
    $t = tr_transfer_row($cid, $id);
    fin_assert_open($cid, $t['date']);
    $from = tr_account($cid, (int)$t['from_account_id']); $to = tr_account($cid, (int)$t['to_account_id']);
    tr_transfer_check($cid, $from, $to, $t['amount'], $id);
    $entry = fin_post($cid, $t['date'], 'Transfer ' . $t['number'] . ': ' . $from['name'] . ' → ' . $to['name'], 'transfer', $id,
        [[(int)$to['gl_account_id'], $t['amount'], 0, 'From ' . $from['name']], [(int)$from['gl_account_id'], 0, $t['amount'], 'To ' . $to['name'] . ($t['reference'] ? ' ' . $t['reference'] : '')]], (int)$u['user_id']);
    db()->prepare("UPDATE treasury_transfers SET status = 'Posted', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
}
function tr_transfer_decide(array $u, int $id, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $t = tr_transfer_row($cid, $id);
    if ($t['status'] !== 'Pending') error_response('This transfer is not waiting for a decision (it is ' . $t['status'] . ')', 409);
    tr_checker($cid, $t, $u, 'transfer');
    $note = tr_text($b['note'] ?? null, 255);
    if (($b['action'] ?? '') === 'reject') {
        $code = fin_reason($cid, $b['reason_code'] ?? '', $note);
        db()->prepare("UPDATE treasury_transfers SET status = 'Rejected', reject_reason_code = ?, decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$code, $note, $u['user_id'], $id]);
        return tr_transfer_row($cid, $id);
    }
    if (($b['action'] ?? '') !== 'approve') error_response('action must be approve or reject', 422);
    if (fin_first_approval($cid, 'treasury_transfers', $t, $u)) return tr_transfer_row($cid, $id) + ['message' => 'First approval recorded: a second person must approve this transfer'];
    db()->beginTransaction();
    try { tr_transfer_post($cid, $id, $u, $note); db()->commit(); } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_transfer_row($cid, $id);
}

// ─── cheques ──────────────────────────────────────────────────

function tr_cheque_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM cheques WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    $r['amount'] = (float)$r['amount'];
    return $r;
}
/** clear: the bank shows the money. bounce: it never came / went — the customer owes again, or we owe the supplier again */
function tr_cheque_decide(array $u, int $id, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $c = tr_cheque_row($cid, $id);
    if ($c['status'] !== 'In_hand') error_response('This cheque is already ' . $c['status'], 409);
    $action = $b['action'] ?? '';
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
    fin_assert_open($cid, $date);
    $note = tr_text($b['note'] ?? null, 255);
    $in = $c['direction'] === 'in';
    $hold = fin_acct_or_fail($cid, $in ? 'cheques_in' : 'cheques_out'); $bank = (int)$c['bank_gl_account_id']; $amt = $c['amount'];
    db()->beginTransaction();
    try {
        if ($action === 'clear') {
            $lines = $in ? [[$bank, $amt, 0, 'Cheque ' . $c['number'] . ' cleared'], [$hold, 0, $amt, $c['party_name']]] : [[$hold, $amt, 0, $c['party_name']], [$bank, 0, $amt, 'Cheque ' . $c['number'] . ' cleared']];
            $entry = fin_post($cid, $date, 'Cheque ' . $c['number'] . ' cleared (' . $c['party_name'] . ')', 'cheque_clear', $id, $lines, (int)$u['user_id']);
            $status = 'Cleared';
        } elseif ($action === 'bounce') {
            if ($note === null) error_response('Write why the cheque bounced', 422);
            if ($in) {
                $lines = [[fin_acct_or_fail($cid, 'ar_customers'), $amt, 0, 'Bounced cheque ' . $c['number'], null, $c['customer_id'] !== null ? (int)$c['customer_id'] : null], [$hold, 0, $amt, $c['party_name']]];
                $a = db()->prepare('SELECT invoice_id, amount FROM ar_receipt_allocations WHERE receipt_id = ?'); $a->execute([$c['receipt_id']]);
                foreach ($a->fetchAll() as $x) db()->prepare('UPDATE sales_invoices SET paid_amount = paid_amount - ? WHERE id = ?')->execute([$x['amount'], $x['invoice_id']]);
            } else {
                $lines = [[$hold, $amt, 0, $c['party_name']], [fin_acct_or_fail($cid, 'ap'), 0, $amt, 'Bounced cheque ' . $c['number'], $c['supplier_id'] !== null ? (int)$c['supplier_id'] : null]];
                $a = db()->prepare('SELECT invoice_id, amount FROM ap_payment_allocations WHERE payment_id = ?'); $a->execute([$c['payment_id']]);
                foreach ($a->fetchAll() as $x) db()->prepare('UPDATE ap_invoices SET paid_amount = paid_amount - ? WHERE id = ?')->execute([$x['amount'], $x['invoice_id']]);
            }
            $entry = fin_post($cid, $date, 'Cheque ' . $c['number'] . ' bounced (' . $c['party_name'] . ')', 'cheque_bounce', $id, $lines, (int)$u['user_id']);
            $status = 'Bounced';
        } else error_response('action must be clear or bounce', 422);
        db()->prepare('UPDATE cheques SET status = ?, decided_at = ?, decided_by = ?, note = ?, entry_id = ? WHERE id = ?')->execute([$status, $date, $u['user_id'], $note, $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_cheque_row($cid, $id);
}

// ─── petty-cash expenses ──────────────────────────────────────

function tr_petty_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT p.*, t.name AS account_name, a.code AS expense_code, a.name_en AS expense_name, a.name_ar AS expense_name_ar FROM petty_expenses p JOIN treasury_accounts t ON t.id = p.account_id JOIN gl_accounts a ON a.id = p.expense_account_id WHERE p.id = ? AND p.company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['amount', 'vat_amount', 'total'] as $f) $r[$f] = (float)$r[$f];
    return $r;
}
function tr_petty_free(int $cid, array $acct, int $except = 0): float {
    $q = db()->prepare("SELECT COALESCE(SUM(total), 0) FROM petty_expenses WHERE account_id = ? AND status = 'Pending' AND id <> ?"); $q->execute([$acct['id'], $except]);
    return round(fin_balance($cid, (int)$acct['gl_account_id']) - (float)$q->fetchColumn(), 2);
}
function tr_petty_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $acct = tr_account($cid, (int)($b['account_id'] ?? 0), 'petty');
    if ((int)$acct['custodian_user_id'] !== (int)$u['user_id'] && !permission_allows($u['permissions'], 'treasury', 'approve')) error_response('Only the person who holds this petty cash (or Finance) records its expenses', 403);
    $desc = tr_text($b['description'] ?? null, 255);
    if ($desc === null) error_response('Describe the expense', 422);
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
    if ($date > date('Y-m-d')) error_response('An expense cannot be dated in the future', 422);
    fin_assert_open($cid, $date);
    $exp = db()->prepare("SELECT 1 FROM gl_accounts WHERE id = ? AND company_id = ? AND type = 'expense' AND is_postable = 1 AND is_active = 1");
    $exp->execute([(int)($b['expense_account_id'] ?? 0), $cid]);
    if (!$exp->fetchColumn()) error_response('Choose an expense account', 422);
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $vat = isset($b['vat_amount']) && $b['vat_amount'] !== '' ? fin_money($b['vat_amount'], 'vat_amount', true) : 0.0;
    $total = round($amount + $vat, 2);
    if ($total > tr_petty_free($cid, $acct) + 0.004) error_response('The petty cash holds only ' . number_format(max(0, tr_petty_free($cid, $acct)), 2, '.', '') . ': ask Finance to top it up', 422);
    db()->beginTransaction();
    try {
        $number = crud_next_number('PCE', 'petty_expenses', $cid);
        db()->prepare('INSERT INTO petty_expenses (company_id, number, account_id, date, description, expense_account_id, cost_center_id, amount, vat_amount, total, receipt_ref, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $acct['id'], $date, $desc, (int)$b['expense_account_id'], fin_cost_center($cid, $b['cost_center_id'] ?? null), $amount, $vat, $total, tr_text($b['receipt_ref'] ?? null, 100), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        if (wf_setting($cid, 'finance.petty_approval', '1') !== '1') tr_petty_post($cid, $id, $u, null);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_petty_row($cid, $id);
}
function tr_petty_post(int $cid, int $id, array $u, ?string $note): void {
    $p = tr_petty_row($cid, $id);
    fin_assert_open($cid, $p['date']);
    $acct = tr_account($cid, (int)$p['account_id'], 'petty');
    if ($p['total'] > tr_petty_free($cid, $acct, $id) + 0.004) error_response('The petty cash no longer holds enough for this expense', 409);
    $lines = [[(int)$p['expense_account_id'], $p['amount'], 0, $p['description'], null, null, $p['cost_center_id'] !== null ? (int)$p['cost_center_id'] : null]];
    if ($p['vat_amount'] > 0) $lines[] = [fin_acct_or_fail($cid, 'vat_input'), $p['vat_amount'], 0, 'VAT input'];
    $lines[] = [(int)$acct['gl_account_id'], 0, $p['total'], $p['number'] . ($p['receipt_ref'] ? ' ' . $p['receipt_ref'] : '')];
    $entry = fin_post($cid, $p['date'], 'Petty cash ' . $p['number'] . ': ' . $p['description'], 'petty_expense', $id, $lines, (int)$u['user_id']);
    db()->prepare("UPDATE petty_expenses SET status = 'Posted', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
}
function tr_petty_decide(array $u, int $id, array $b): array {
    fin_need($u, 'petty-cash', 'approve');
    $cid = (int)$u['company_id'];
    $p = tr_petty_row($cid, $id);
    if ($p['status'] !== 'Pending') error_response('This expense is not waiting for a decision (it is ' . $p['status'] . ')', 409);
    tr_checker($cid, $p, $u, 'expense');
    $note = tr_text($b['note'] ?? null, 255);
    if (($b['action'] ?? '') === 'reject') {
        $code = fin_reason($cid, $b['reason_code'] ?? '', $note);
        db()->prepare("UPDATE petty_expenses SET status = 'Rejected', reject_reason_code = ?, decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$code, $note, $u['user_id'], $id]);
        return tr_petty_row($cid, $id);
    }
    if (($b['action'] ?? '') !== 'approve') error_response('action must be approve or reject', 422);
    db()->beginTransaction();
    try { tr_petty_post($cid, $id, $u, $note); db()->commit(); } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_petty_row($cid, $id);
}

// ─── bank statements and reconciliation ──────────────────────

function tr_statement(int $cid, int $id): array {
    $q = db()->prepare('SELECT s.*, t.name AS account_name, t.gl_account_id FROM bank_statements s JOIN treasury_accounts t ON t.id = s.account_id WHERE s.id = ? AND s.company_id = ?');
    $q->execute([$id, $cid]);
    $s = $q->fetch();
    if (!$s) error_response('Not found', 404);
    foreach (['opening_balance', 'closing_balance'] as $f) $s[$f] = $s[$f] !== null ? (float)$s[$f] : null;
    $l = db()->prepare('SELECT l.*, e.number AS entry_number, e.date AS entry_date FROM bank_statement_lines l LEFT JOIN gl_lines g ON g.id = l.gl_line_id LEFT JOIN gl_entries e ON e.id = g.entry_id WHERE l.statement_id = ? ORDER BY l.date, l.id');
    $l->execute([$id]);
    $s['lines'] = array_map(function ($x) { $x['amount'] = (float)$x['amount']; return $x; }, $l->fetchAll());
    // the book side: ledger lines on this account up to the statement end that no statement line has matched
    $b = db()->prepare('SELECT g.id, e.date, e.number, e.description, g.debit - g.credit AS amount FROM gl_lines g JOIN gl_entries e ON e.id = g.entry_id
                        WHERE g.account_id = ? AND e.company_id = ? AND e.date <= ? AND NOT EXISTS (SELECT 1 FROM bank_statement_lines x WHERE x.gl_line_id = g.id) ORDER BY e.date, g.id LIMIT 300');
    $b->execute([$s['gl_account_id'], $cid, $s['period_to']]);
    $s['open_book_lines'] = array_map(function ($x) { $x['amount'] = round((float)$x['amount'], 2); return $x; }, $b->fetchAll());
    $s['book_balance'] = fin_balance($cid, (int)$s['gl_account_id'], $s['period_to']);
    $s['unmatched'] = count(array_filter($s['lines'], fn($x) => $x['status'] === 'Unmatched'));
    $s['difference'] = $s['closing_balance'] !== null ? round($s['closing_balance'] - $s['book_balance'], 2) : null;
    return $s;
}
function tr_statement_import(array $u, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $acct = tr_account($cid, (int)($b['account_id'] ?? 0));
    if ($acct['kind'] === 'petty') error_response('Statements are imported for bank accounts', 422);
    $lines = $b['lines'] ?? null;
    if (!is_array($lines) || !$lines) error_response('The statement has no lines', 422);
    if (count($lines) > 2000) error_response('At most 2,000 lines per import', 422);
    $clean = [];
    foreach ($lines as $i => $l) {
        $d = fin_date($l['date'] ?? '', 'line ' . ($i + 1) . ' date');
        if (!is_numeric($l['amount'] ?? null) || abs((float)$l['amount']) < 0.005) error_response('Line ' . ($i + 1) . ': the amount must be a non-zero number (negative = money out)', 422);
        $clean[] = [$d, tr_text($l['description'] ?? null, 255), tr_text($l['reference'] ?? null, 100), round((float)$l['amount'], 2)];
    }
    $dates = array_column($clean, 0);
    $from = !empty($b['period_from']) ? fin_date($b['period_from'], 'period_from') : min($dates);
    $to = !empty($b['period_to']) ? fin_date($b['period_to'], 'period_to') : max($dates);
    db()->beginTransaction();
    try {
        $number = crud_next_number('BST', 'bank_statements', $cid);
        db()->prepare('INSERT INTO bank_statements (company_id, account_id, number, period_from, period_to, opening_balance, closing_balance, file_name, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $acct['id'], $number, $from, $to, is_numeric($b['opening_balance'] ?? null) ? round((float)$b['opening_balance'], 2) : null,
                       is_numeric($b['closing_balance'] ?? null) ? round((float)$b['closing_balance'], 2) : null, tr_text($b['file_name'] ?? null, 255), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO bank_statement_lines (statement_id, date, description, reference, amount) VALUES (?,?,?,?,?)');
        foreach ($clean as $c) $ins->execute([$id, ...$c]);
        tr_automatch($cid, $id, (int)$u['user_id']);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return tr_statement($cid, $id);
}
/** same amount on the right side, within finance.match_days; a line whose reference appears in the entry wins, then the nearest date */
function tr_automatch(int $cid, int $statementId, int $userId): int {
    $s = tr_statement($cid, $statementId);
    $days = max(0, (int)wf_setting($cid, 'finance.match_days', '5')); $n = 0;
    $cand = db()->prepare("SELECT g.id, e.date, CONCAT(COALESCE(e.description, ''), ' ', COALESCE(g.memo, '')) AS txt FROM gl_lines g JOIN gl_entries e ON e.id = g.entry_id
                           WHERE g.account_id = ? AND e.company_id = ? AND ROUND(g.debit - g.credit, 2) = ? AND e.date BETWEEN DATE_SUB(?, INTERVAL $days DAY) AND DATE_ADD(?, INTERVAL $days DAY)
                             AND NOT EXISTS (SELECT 1 FROM bank_statement_lines x WHERE x.gl_line_id = g.id)");
    $set = db()->prepare("UPDATE bank_statement_lines SET status = 'Matched', gl_line_id = ?, matched_by = ?, matched_at = NOW() WHERE id = ?");
    foreach ($s['lines'] as $l) {
        if ($l['status'] !== 'Unmatched') continue;
        $cand->execute([$s['gl_account_id'], $cid, $l['amount'], $l['date'], $l['date']]);
        $best = null; $bestScore = PHP_INT_MAX;
        foreach ($cand->fetchAll() as $c) {
            $score = abs((strtotime($c['date']) - strtotime($l['date'])) / 86400) + ($l['reference'] && stripos($c['txt'], $l['reference']) !== false ? -1000 : 0);
            if ($score < $bestScore) { $best = $c; $bestScore = $score; }
        }
        if ($best) { $set->execute([$best['id'], $userId, $l['id']]); $n++; }
    }
    return $n;
}
function tr_line(int $cid, int $lineId): array {
    $q = db()->prepare('SELECT l.*, s.id AS statement_id, t.gl_account_id FROM bank_statement_lines l JOIN bank_statements s ON s.id = l.statement_id JOIN treasury_accounts t ON t.id = s.account_id WHERE l.id = ? AND s.company_id = ?');
    $q->execute([$lineId, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Statement line not found', 404);
    return $r;
}
function tr_line_action(array $u, int $lineId, string $action, array $b): array {
    fin_need($u, 'treasury', 'approve');
    $cid = (int)$u['company_id'];
    $l = tr_line($cid, $lineId);
    if ($action === 'unmatch') {
        if ($l['status'] !== 'Matched') error_response('Only a matched line can be unmatched (an adjustment is corrected by a reversal)', 409);
        db()->prepare("UPDATE bank_statement_lines SET status = 'Unmatched', gl_line_id = NULL, matched_by = NULL, matched_at = NULL WHERE id = ?")->execute([$lineId]);
        return tr_statement($cid, (int)$l['statement_id']);
    }
    if ($l['status'] !== 'Unmatched') error_response('This line is already ' . $l['status'], 409);
    if ($action === 'match') {
        $g = db()->prepare('SELECT ROUND(g.debit - g.credit, 2) AS amt FROM gl_lines g JOIN gl_entries e ON e.id = g.entry_id WHERE g.id = ? AND g.account_id = ? AND e.company_id = ? AND NOT EXISTS (SELECT 1 FROM bank_statement_lines x WHERE x.gl_line_id = g.id)');
        $g->execute([(int)($b['gl_line_id'] ?? 0), $l['gl_account_id'], $cid]);
        $amt = $g->fetchColumn();
        if ($amt === false) error_response('That ledger line is not on this account or is already matched', 422);
        if (abs((float)$amt - (float)$l['amount']) > 0.004) error_response('The amounts differ (' . $amt . ' vs ' . $l['amount'] . '): book the difference as an adjustment', 422);
        db()->prepare("UPDATE bank_statement_lines SET status = 'Matched', gl_line_id = ?, matched_by = ?, matched_at = NOW() WHERE id = ?")->execute([(int)$b['gl_line_id'], $u['user_id'], $lineId]);
    } elseif ($action === 'adjust') {        // the bank booked something we had not: charges, interest, a transfer nobody entered
        $acc = db()->prepare("SELECT 1 FROM gl_accounts WHERE id = ? AND company_id = ? AND is_postable = 1 AND is_active = 1 AND id <> ?");
        $acc->execute([(int)($b['account_id'] ?? 0), $cid, $l['gl_account_id']]);
        if (!$acc->fetchColumn()) error_response('Choose the account for the other side (for example bank charges)', 422);
        fin_assert_open($cid, $l['date']);
        $amt = abs((float)$l['amount']); $memo = tr_text($b['memo'] ?? null, 255) ?? ($l['description'] ?: 'Bank adjustment');
        $lines = (float)$l['amount'] > 0 ? [[(int)$l['gl_account_id'], $amt, 0, $memo], [(int)$b['account_id'], 0, $amt, $memo]] : [[(int)$b['account_id'], $amt, 0, $memo], [(int)$l['gl_account_id'], 0, $amt, $memo]];
        db()->beginTransaction();
        try {
            $entry = fin_post($cid, $l['date'], 'Bank statement: ' . $memo, 'bank_adjust', $lineId, $lines, (int)$u['user_id']);
            $g = db()->prepare('SELECT id FROM gl_lines WHERE entry_id = ? AND account_id = ? LIMIT 1'); $g->execute([$entry, $l['gl_account_id']]);
            db()->prepare("UPDATE bank_statement_lines SET status = 'Adjusted', gl_line_id = ?, entry_id = ?, matched_by = ?, matched_at = NOW() WHERE id = ?")->execute([(int)$g->fetchColumn(), $entry, $u['user_id'], $lineId]);
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    } else error_response('Unknown action', 404);
    return tr_statement($cid, (int)$l['statement_id']);
}
