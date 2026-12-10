<?php
// ─── Alanad ERP — finance parity with Odoo / SAP / Oracle (tests/phase24_test.php) ───
//   opening balances · applying advances · customer refunds · bad-debt write-offs · supplier debit notes · recurring entries ·
//   customer follow-ups (dunning) · zakat · end-of-service provision · account ledger · profit by cost centre
require_once __DIR__ . '/receivables.php';
require_once __DIR__ . '/closing.php';

function fp_doc(string $table, int $cid, int $id): array {
    $q = db()->prepare("SELECT * FROM `$table` WHERE id = ? AND company_id = ?"); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['amount', 'subtotal', 'vat_amount', 'total', 'unapplied_amount'] as $f) if (isset($r[$f])) $r[$f] = (float)$r[$f];
    return $r;
}
/** the usual decide step for the documents below: maker != checker, reject needs a reason; returns the note on approve */
function fp_decide(array $u, string $res, string $table, array $row, array $b, string $what): ?string {
    fin_need($u, $res, 'approve');
    $cid = (int)$u['company_id'];
    if ($row['status'] !== 'Pending') error_response("This $what is not waiting for a decision (it is " . $row['status'] . ')', 409);
    if ((int)$row['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response("You entered this $what: another person must decide", 403);
    $note = tr_text($b['note'] ?? null, 255);
    if (($b['action'] ?? '') === 'reject') {
        $code = fin_reason($cid, $b['reason_code'] ?? '', $note);
        db()->prepare("UPDATE `$table` SET status = 'Rejected', reject_reason_code = ?, decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$code, $note, $u['user_id'], $row['id']]);
        return '__rejected__';
    }
    if (($b['action'] ?? '') !== 'approve') error_response('action must be approve or reject', 422);
    return $note;
}

// ─── opening balances ─────────────────────────────────────────

/** account balances on the go-live day; whatever does not balance goes to "opening balance equity" */
function fp_open_accounts(array $u, array $b): array {
    fin_need($u, 'opening-balances', 'approve');
    $cid = (int)$u['company_id'];
    $date = fin_date($b['date'] ?? '', 'date'); fin_assert_open($cid, $date);
    $eq = fin_acct_or_fail($cid, 'opening_equity');
    $sys = db()->prepare("SELECT system_key FROM gl_accounts WHERE id = ? AND company_id = ?");
    $lines = []; $net = 0.0;
    foreach ((array)($b['lines'] ?? []) as $l) {
        $sys->execute([(int)($l['account_id'] ?? 0), $cid]); $k = $sys->fetchColumn();
        if (in_array($k, ['ar_customers', 'ap'], true)) error_response('Customer and supplier balances are entered per customer / supplier (open invoices), not on the control account', 422);
        $d = round((float)($l['debit'] ?? 0), 2); $c = round((float)($l['credit'] ?? 0), 2);
        if ($d == 0 && $c == 0) continue;
        $lines[] = [(int)$l['account_id'], $d, $c, 'Opening balance']; $net += $d - $c;
    }
    if (!$lines) error_response('Give at least one account balance', 422);
    $net = round($net, 2);
    if (abs($net) > 0.004) $lines[] = [$eq, $net < 0 ? -$net : 0, $net > 0 ? $net : 0, 'Opening balance difference'];
    return gl_entry_detail($cid, fin_post($cid, $date, 'Opening balances', 'opening', null, $lines, (int)$u['user_id']));
}
/** an unpaid customer invoice from the old system: an open item receipts can settle; never on the ZATCA chain */
function fp_open_customer(array $u, array $b): array {
    fin_need($u, 'opening-balances', 'approve');
    $cid = (int)$u['company_id'];
    $c = ar_customer($cid, (int)($b['customer_id'] ?? 0));
    $date = fin_date($b['date'] ?? '', 'date'); fin_assert_open($cid, $date);
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $ref = tr_text($b['number'] ?? null, 40) ?? 'OPEN';
    $due = !empty($b['due_date']) ? fin_date($b['due_date'], 'due_date') : $date;
    db()->beginTransaction();
    try {
        $n = db()->prepare("SELECT COUNT(*) FROM sales_invoices WHERE company_id = ? AND invoice_type = 'opening'"); $n->execute([$cid]);
        $number = 'OB-' . str_pad((string)((int)$n->fetchColumn() + 1), 4, '0', STR_PAD_LEFT) . '-' . preg_replace('/[^A-Za-z0-9-]/', '', $ref);
        db()->prepare("INSERT INTO sales_invoices (company_id, number, customer_id, customer_name, customer_vat, invoice_type, issued_at, due_date, subtotal, vat_rate, vat_amount, total, created_by) VALUES (?,?,?,?,?, 'opening', ?, ?, ?, 0, 0, ?, ?)")
            ->execute([$cid, mb_substr($number, 0, 50), $c['id'], $c['name'], $c['tax_id'] ?: null, "$date 00:00:00", $due, $amount, $amount, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $e = fin_post($cid, $date, "Opening balance $number (" . $c['name'] . ')', 'opening_ar', $id, [[fin_acct_or_fail($cid, 'ar_customers'), $amount, 0, "Opening $ref", null, (int)$c['id']], [fin_acct_or_fail($cid, 'opening_equity'), 0, $amount, 'Opening receivable']], (int)$u['user_id']);
        db()->prepare('UPDATE sales_invoices SET gl_entry_id = ? WHERE id = ?')->execute([$e, $id]);
        db()->commit();
    } catch (Throwable $ex) { if (db()->inTransaction()) db()->rollBack(); throw $ex; }
    return ar_open_invoices($cid, (int)$c['id']);
}
/** an unpaid supplier invoice from the old system: an approved open item payments can settle */
function fp_open_supplier(array $u, array $b): array {
    fin_need($u, 'opening-balances', 'approve');
    $cid = (int)$u['company_id'];
    $s = db()->prepare('SELECT id, name FROM suppliers WHERE id = ? AND company_id = ?'); $s->execute([(int)($b['supplier_id'] ?? 0), $cid]);
    $sup = $s->fetch();
    if (!$sup) error_response('Supplier not found', 404);
    $date = fin_date($b['date'] ?? '', 'date'); fin_assert_open($cid, $date);
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $no = tr_text($b['number'] ?? null, 60);
    if ($no === null) error_response("The supplier's invoice number is required", 422);
    $due = !empty($b['due_date']) ? fin_date($b['due_date'], 'due_date') : $date;
    db()->beginTransaction();
    try {
        $number = crud_next_number('APO', 'ap_invoices', $cid);
        db()->prepare("INSERT INTO ap_invoices (company_id, number, supplier_id, supplier_invoice_no, invoice_date, due_date, purchase_order_id, vat_rate_pct, subtotal, vat_amount, total, status, match_status, is_opening, notes, created_by) VALUES (?,?,?,?,?,?, NULL, 0, ?, 0, ?, 'Approved', NULL, 1, 'Opening balance', ?)")
            ->execute([$cid, $number, $sup['id'], $no, $date, $due, $amount, $amount, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $e = fin_post($cid, $date, "Opening balance $number (" . $sup['name'] . ')', 'opening_ap', $id, [[fin_acct_or_fail($cid, 'opening_equity'), $amount, 0, 'Opening payable'], [fin_acct_or_fail($cid, 'ap'), 0, $amount, "Opening $no", (int)$sup['id']]], (int)$u['user_id']);
        db()->prepare('UPDATE ap_invoices SET entry_id = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$e, $u['user_id'], $id]);
        db()->commit();
    } catch (PDOException $ex) {
        if (db()->inTransaction()) db()->rollBack();
        if ((int)($ex->errorInfo[1] ?? 0) === 1062) error_response('This supplier invoice number is already entered for this supplier', 409);
        throw $ex;
    }
    return ap_detail($cid, $id);
}

// ─── advances: apply what was received / paid on account ─────

function fp_apply(array $u, string $kind, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $ar = $kind === 'ar';
    fin_need($u, $ar ? 'ar-receipts' : 'ap-payments', 'create');
    $doc = fp_doc($ar ? 'ar_receipts' : 'ap_payments', $cid, $id);
    if ($doc['status'] !== 'Posted') error_response('Only a posted ' . ($ar ? 'receipt' : 'payment') . ' can be applied', 409);
    $alloc = $b['allocations'] ?? null;
    if (!is_array($alloc) || !$alloc) error_response('Choose the invoice(s) to apply it to', 422);
    $sum = 0.0; $rows = [];
    foreach ($alloc as $a) {
        $amt = fin_money($a['amount'] ?? null, 'amount');
        if ($ar) {
            $inv = ar_invoice($cid, (int)($a['invoice_id'] ?? 0));
            if ((int)$inv['customer_id'] !== (int)$doc['customer_id']) error_response('Invoice ' . $inv['number'] . ' belongs to another customer', 422);
            if ($amt > ar_free($inv) + 0.004) error_response('Invoice ' . $inv['number'] . ' has only ' . number_format(max(0, ar_free($inv)), 2, '.', '') . ' open', 422);
        } else {
            $inv = ap_row($cid, (int)($a['invoice_id'] ?? 0));
            if ((int)$inv['supplier_id'] !== (int)$doc['supplier_id']) error_response('Invoice ' . $inv['number'] . ' belongs to another supplier', 422);
            if ($inv['status'] !== 'Approved') error_response('Invoice ' . $inv['number'] . ' is not approved yet', 409);
            if ($amt > ap_open_amount($inv) + 0.004) error_response('Invoice ' . $inv['number'] . ' has only ' . number_format(ap_open_amount($inv), 2, '.', '') . ' open', 422);
        }
        $rows[] = [(int)$inv['id'], $amt]; $sum += $amt;
    }
    if ($sum > $doc['unapplied_amount'] + 0.004) error_response('Only ' . number_format($doc['unapplied_amount'], 2, '.', '') . ' is still unapplied', 422);
    db()->beginTransaction();
    try {          // no ledger entry: the money already sits on the customer's / supplier's account
        foreach ($rows as [$iid, $amt]) {
            db()->prepare('INSERT INTO ' . ($ar ? 'ar_receipt_allocations (receipt_id' : 'ap_payment_allocations (payment_id') . ', invoice_id, amount) VALUES (?,?,?)')->execute([$id, $iid, $amt]);
            db()->prepare('UPDATE ' . ($ar ? 'sales_invoices' : 'ap_invoices') . ' SET paid_amount = paid_amount + ? WHERE id = ?')->execute([$amt, $iid]);
        }
        db()->prepare('UPDATE ' . ($ar ? 'ar_receipts' : 'ap_payments') . ' SET unapplied_amount = unapplied_amount - ? WHERE id = ?')->execute([round($sum, 2), $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return $ar ? arr_detail($cid, $id) : pay_detail($cid, $id);
}

// ─── customer refunds ─────────────────────────────────────────

/** what the company owes the customer: the credit side of their receivable (advances not applied, credit notes on paid invoices), less refunds waiting */
function fp_customer_credit(int $cid, int $customerId, int $except = 0): float {
    $q = db()->prepare('SELECT COALESCE(SUM(l.credit - l.debit), 0) FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id JOIN gl_accounts a ON a.id = l.account_id WHERE e.company_id = ? AND a.system_key = ? AND l.customer_id = ?');
    $q->execute([$cid, 'ar_customers', $customerId]);
    $p = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM ar_refunds WHERE company_id = ? AND customer_id = ? AND status = 'Pending' AND id <> ?"); $p->execute([$cid, $customerId, $except]);
    return round((float)$q->fetchColumn() - (float)$p->fetchColumn(), 2);
}
function fp_refund_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $c = ar_customer($cid, (int)($b['customer_id'] ?? 0));
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $credit = fp_customer_credit($cid, (int)$c['id']);
    if ($amount > $credit + 0.004) error_response('The company owes this customer only ' . number_format(max(0, $credit), 2, '.', ''), 422);
    $reason = tr_text($b['reason'] ?? null, 255);
    if ($reason === null) error_response('Write why the money is paid back', 422);
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date'); fin_assert_open($cid, $date);
    $method = in_array($b['method'] ?? 'bank_transfer', ['bank_transfer', 'cheque', 'cash'], true) ? ($b['method'] ?? 'bank_transfer') : error_response('Unknown method', 422);
    $bank = (int)tr_account($cid, (int)($b['account_id'] ?? 0))['gl_account_id'];
    db()->beginTransaction();
    try {
        $number = crud_next_number('RFD', 'ar_refunds', $cid);
        db()->prepare('INSERT INTO ar_refunds (company_id, number, customer_id, date, amount, method, reference, bank_account_id, reason, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $c['id'], $date, $amount, $method, tr_text($b['reference'] ?? null, 100), $bank, $reason, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ar_refunds', $cid, $id);
}
function fp_refund_decide(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = fp_doc('ar_refunds', $cid, $id);
    $note = fp_decide($u, 'ar-refunds', 'ar_refunds', $r, $b, 'refund');
    if ($note === '__rejected__') return fp_doc('ar_refunds', $cid, $id);
    fin_assert_open($cid, $r['date']);
    if ($r['amount'] > fp_customer_credit($cid, (int)$r['customer_id'], $id) + 0.004) error_response('The customer no longer has this much credit', 409);
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $r['date'], 'Refund ' . $r['number'], 'ar_refund', $id, [[fin_acct_or_fail($cid, 'ar_customers'), $r['amount'], 0, 'Refund: ' . $r['reason'], null, (int)$r['customer_id']], [(int)$r['bank_account_id'], 0, $r['amount'], strtoupper(str_replace('_', ' ', $r['method'])) . ' ' . ($r['reference'] ?? '')]], (int)$u['user_id']);
        // the refund uses up advances first (oldest first)
        $left = $r['amount'];
        $q = db()->prepare("SELECT id, unapplied_amount FROM ar_receipts WHERE company_id = ? AND customer_id = ? AND status = 'Posted' AND unapplied_amount > 0 ORDER BY date, id"); $q->execute([$cid, $r['customer_id']]);
        foreach ($q->fetchAll() as $x) { if ($left <= 0.004) break; $take = min($left, (float)$x['unapplied_amount']); db()->prepare('UPDATE ar_receipts SET unapplied_amount = unapplied_amount - ? WHERE id = ?')->execute([round($take, 2), $x['id']]); $left -= $take; }
        db()->prepare("UPDATE ar_refunds SET status = 'Posted', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ar_refunds', $cid, $id);
}

// ─── bad-debt write-offs ──────────────────────────────────────

function fp_writeoff_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $inv = ar_invoice($cid, (int)($b['invoice_id'] ?? 0));
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $pend = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM ar_write_offs WHERE invoice_id = ? AND status = 'Pending'"); $pend->execute([$inv['id']]);
    $free = round(ar_free($inv) - (float)$pend->fetchColumn(), 2);
    if ($amount > $free + 0.004) error_response('Invoice ' . $inv['number'] . ' has only ' . number_format(max(0, $free), 2, '.', '') . ' open', 422);
    $reason = tr_text($b['reason'] ?? null, 255);
    if ($reason === null) error_response('Write why the debt cannot be collected', 422);
    db()->beginTransaction();
    try {
        $number = crud_next_number('WO', 'ar_write_offs', $cid);
        db()->prepare('INSERT INTO ar_write_offs (company_id, number, invoice_id, customer_id, customer_name, amount, reason, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $inv['id'], $inv['customer_id'], $inv['customer_name'], $amount, $reason, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ar_write_offs', $cid, $id);
}
function fp_writeoff_decide(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $w = fp_doc('ar_write_offs', $cid, $id);
    $note = fp_decide($u, 'ar-write-offs', 'ar_write_offs', $w, $b, 'write-off');
    if ($note === '__rejected__') return fp_doc('ar_write_offs', $cid, $id);
    $date = date('Y-m-d'); fin_assert_open($cid, $date);
    $inv = ar_invoice($cid, (int)$w['invoice_id']);
    if ($w['amount'] > ar_free($inv) + 0.004) error_response('The invoice no longer has this much open', 409);
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $date, 'Bad debt written off ' . $w['number'] . ' on ' . $inv['number'], 'ar_write_off', $id,
            [[fin_acct_or_fail($cid, 'bad_debts'), $w['amount'], 0, $w['reason']], [fin_acct_or_fail($cid, 'ar_customers'), 0, $w['amount'], 'Written off ' . $inv['number'], null, $w['customer_id'] !== null ? (int)$w['customer_id'] : null]], (int)$u['user_id']);
        db()->prepare('UPDATE sales_invoices SET paid_amount = paid_amount + ? WHERE id = ?')->execute([$w['amount'], $inv['id']]);
        db()->prepare("UPDATE ar_write_offs SET status = 'Posted', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ar_write_offs', $cid, $id);
}

// ─── supplier debit notes ─────────────────────────────────────

function fp_debit_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $inv = ap_row($cid, (int)($b['invoice_id'] ?? 0));
    if ($inv['status'] !== 'Approved') error_response('A debit note is raised on an approved supplier invoice', 409);
    $sub = fin_money($b['amount'] ?? null, 'amount');
    $vat = round($sub * (float)$inv['vat_rate_pct'] / 100, 2); $total = round($sub + $vat, 2);
    $pend = db()->prepare("SELECT COALESCE(SUM(total), 0) FROM ap_debit_notes WHERE invoice_id = ? AND status = 'Pending'"); $pend->execute([$inv['id']]);
    $free = round(ap_open_amount($inv) - (float)$pend->fetchColumn(), 2);
    if ($total > $free + 0.004) error_response('Invoice ' . $inv['number'] . ' has only ' . number_format(max(0, $free), 2, '.', '') . ' open (VAT included)', 422);
    $reason = tr_text($b['reason'] ?? null, 500);
    if ($reason === null) error_response('Write why (goods returned, short weight, quality claim…)', 422);
    db()->beginTransaction();
    try {
        $number = crud_next_number('DN', 'ap_debit_notes', $cid);
        db()->prepare('INSERT INTO ap_debit_notes (company_id, number, supplier_id, invoice_id, reason, subtotal, vat_amount, total, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $inv['supplier_id'], $inv['id'], $reason, $sub, $vat, $total, $u['user_id']]);
        $id = (int)db()->lastInsertId();
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ap_debit_notes', $cid, $id);
}
function fp_debit_decide(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $d = fp_doc('ap_debit_notes', $cid, $id);
    $note = fp_decide($u, 'ap-debit-notes', 'ap_debit_notes', $d, $b, 'debit note');
    if ($note === '__rejected__') return fp_doc('ap_debit_notes', $cid, $id);
    $date = date('Y-m-d'); fin_assert_open($cid, $date);
    $inv = ap_row($cid, (int)$d['invoice_id']);
    if ($d['total'] > ap_open_amount($inv) + 0.004) error_response('The invoice no longer has this much open', 409);
    $lines = [[fin_acct_or_fail($cid, 'ap'), $d['total'], 0, 'Debit note ' . $d['number'], (int)$d['supplier_id']], [fin_acct_or_fail($cid, 'purchase_returns'), 0, $d['subtotal'], $d['reason']]];
    if ($d['vat_amount'] > 0) $lines[] = [fin_acct_or_fail($cid, 'vat_input'), 0, $d['vat_amount'], 'VAT input reversed'];
    db()->beginTransaction();
    try {
        $entry = fin_post($cid, $date, 'Supplier debit note ' . $d['number'] . ' on ' . $inv['number'], 'ap_debit_note', $id, $lines, (int)$u['user_id']);
        db()->prepare('UPDATE ap_invoices SET paid_amount = paid_amount + ? WHERE id = ?')->execute([$d['total'], $inv['id']]);
        db()->prepare("UPDATE ap_debit_notes SET status = 'Approved', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return fp_doc('ap_debit_notes', $cid, $id);
}

// ─── recurring journal entries ────────────────────────────────

function fp_recurring_create(array $u, array $b): array {
    fin_need($u, 'gl-entries', 'approve');
    $cid = (int)$u['company_id'];
    $name = tr_text($b['name'] ?? null, 160); $desc = tr_text($b['description'] ?? null, 255) ?? $name;
    if ($name === null) error_response('A name is required', 422);
    $freq = $b['frequency'] ?? 'monthly';
    if (!in_array($freq, ['monthly', 'quarterly', 'yearly'], true)) error_response('frequency must be monthly, quarterly or yearly', 422);
    $start = fin_date($b['start_date'] ?? '', 'start_date');
    $end = !empty($b['end_date']) ? fin_date($b['end_date'], 'end_date') : null;
    if ($end && $end < $start) error_response('The end date is before the start', 422);
    $lines = []; $dr = 0.0; $cr = 0.0;
    $chk = db()->prepare('SELECT 1 FROM gl_accounts WHERE id = ? AND company_id = ? AND is_postable = 1 AND is_active = 1');
    foreach ((array)($b['lines'] ?? []) as $l) {
        $chk->execute([(int)($l['account_id'] ?? 0), $cid]);
        if (!$chk->fetchColumn()) error_response('Account ' . (int)($l['account_id'] ?? 0) . ' cannot be posted to', 422);
        $d = round((float)($l['debit'] ?? 0), 2); $c = round((float)($l['credit'] ?? 0), 2);
        if ($d < 0 || $c < 0 || ($d > 0) === ($c > 0)) error_response('Every line needs either a debit or a credit amount', 422);
        $lines[] = ['account_id' => (int)$l['account_id'], 'debit' => $d, 'credit' => $c, 'memo' => tr_text($l['memo'] ?? null, 255), 'cost_center_id' => fin_cost_center($cid, $l['cost_center_id'] ?? null)];
        $dr += $d; $cr += $c;
    }
    if (count($lines) < 2 || abs($dr - $cr) > 0.004) error_response('The lines must balance (debit = credit) and be at least two', 422);
    db()->prepare('INSERT INTO recurring_journals (company_id, name, description, `lines`, frequency, next_date, end_date, created_by) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$cid, $name, $desc, json_encode($lines), $freq, $start, $end, $u['user_id']]);
    return fp_recurring_list($cid)[0];
}
function fp_recurring_list(int $cid): array {
    $q = db()->prepare('SELECT r.*, (SELECT COUNT(*) FROM recurring_postings p WHERE p.recurring_id = r.id) AS posted FROM recurring_journals r WHERE r.company_id = ? ORDER BY r.id DESC'); $q->execute([$cid]);
    return array_map(function ($r) { $r['lines'] = json_decode($r['lines'], true); $r['amount'] = round(array_sum(array_column($r['lines'], 'debit')), 2); $r['posted'] = (int)$r['posted']; $r['is_active'] = (bool)$r['is_active']; return $r; }, $q->fetchAll());
}
/** posts every due occurrence up to $upTo (missed months included); a date inside a closed period is skipped and reported */
function fp_recurring_run(array $u, array $b): array {
    fin_need($u, 'gl-entries', 'approve');
    $cid = (int)$u['company_id'];
    $upTo = fin_date($b['up_to'] ?? date('Y-m-d'), 'up_to');
    if ($upTo > date('Y-m-d')) error_response('Entries are posted up to today at the latest', 422);
    $closed = fin_closed_until($cid);
    $q = db()->prepare('SELECT * FROM recurring_journals WHERE company_id = ? AND is_active = 1 AND next_date <= ?'); $q->execute([$cid, $upTo]);
    $posted = []; $skipped = [];
    foreach ($q->fetchAll() as $r) {
        $next = $r['next_date']; $step = ['monthly' => '+1 month', 'quarterly' => '+3 months', 'yearly' => '+1 year'][$r['frequency']];
        $day = (int)substr($r['next_date'], 8, 2);
        while ($next <= $upTo && (!$r['end_date'] || $next <= $r['end_date'])) {
            if ($closed !== '' && $next <= $closed) $skipped[] = ['name' => $r['name'], 'date' => $next];
            else {
                db()->beginTransaction();
                try {
                    db()->prepare('INSERT INTO recurring_postings (recurring_id, date) VALUES (?,?)')->execute([$r['id'], $next]);
                    $pid = (int)db()->lastInsertId();
                    $lines = array_map(fn($l) => [$l['account_id'], $l['debit'], $l['credit'], $l['memo'] ?? $r['name'], null, null, $l['cost_center_id'] ?? null], json_decode($r['lines'], true));
                    $e = fin_post($cid, $next, $r['description'] . ' (' . $next . ')', 'recurring', $pid, $lines, (int)$u['user_id']);
                    db()->prepare('UPDATE recurring_postings SET entry_id = ? WHERE id = ?')->execute([$e, $pid]);
                    db()->commit();
                    $posted[] = ['name' => $r['name'], 'date' => $next, 'entry_id' => $e];
                } catch (PDOException $ex) { if (db()->inTransaction()) db()->rollBack(); if ((int)($ex->errorInfo[1] ?? 0) !== 1062) throw $ex; }
            }
            $m = date('Y-m-01', strtotime(substr($next, 0, 7) . "-01 $step"));        // keep the day of month (the 31st becomes the last day)
            $next = substr($m, 0, 8) . str_pad((string)min($day, (int)date('t', strtotime($m))), 2, '0', STR_PAD_LEFT);
        }
        $done = $r['end_date'] && $next > $r['end_date'];
        db()->prepare('UPDATE recurring_journals SET next_date = ?, is_active = ? WHERE id = ?')->execute([$next, $done ? 0 : 1, $r['id']]);
    }
    return ['posted' => $posted, 'skipped_closed' => $skipped];
}

// ─── customer follow-ups (dunning) ────────────────────────────

function fp_followups(int $cid): array {
    $q = db()->prepare("SELECT i.customer_id, c.name, c.phone, c.mobile, c.email, c.credit_limit, COUNT(*) AS invoices, SUM(i.total - i.paid_amount - i.credited_amount) AS overdue, MIN(i.due_date) AS oldest_due
                        FROM sales_invoices i JOIN customers c ON c.id = i.customer_id WHERE i.company_id = ? AND i.due_date < CURDATE() AND i.total - i.paid_amount - i.credited_amount > 0.004
                        GROUP BY i.customer_id, c.name, c.phone, c.mobile, c.email, c.credit_limit ORDER BY overdue DESC");
    $q->execute([$cid]);
    $last = db()->prepare('SELECT level, channel, created_at, note FROM customer_followups WHERE company_id = ? AND customer_id = ? ORDER BY id DESC LIMIT 1');
    return array_map(function ($r) use ($cid, $last) {
        $last->execute([$cid, $r['customer_id']]); $l = $last->fetch() ?: null;
        $days = (int)((time() - strtotime($r['oldest_due'])) / 86400);
        return ['customer_id' => (int)$r['customer_id'], 'name' => $r['name'], 'phone' => $r['mobile'] ?: $r['phone'], 'email' => $r['email'], 'invoices' => (int)$r['invoices'], 'overdue' => round((float)$r['overdue'], 2),
                'oldest_due' => $r['oldest_due'], 'days' => $days, 'suggested_level' => $days > 60 ? 3 : ($days > 30 ? 2 : 1), 'last' => $l, 'open_invoices' => array_values(array_filter(ar_open_invoices($cid, (int)$r['customer_id']), fn($i) => $i['overdue_days'] > 0))];
    }, $q->fetchAll());
}
function fp_followup_log(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $c = ar_customer($cid, (int)($b['customer_id'] ?? 0));
    $level = (int)($b['level'] ?? 1);
    if ($level < 1 || $level > 3) error_response('level must be 1, 2 or 3', 422);
    $ch = $b['channel'] ?? 'letter';
    if (!in_array($ch, ['letter', 'email', 'phone', 'whatsapp', 'visit'], true)) error_response('Unknown channel', 422);
    $q = db()->prepare("SELECT COALESCE(SUM(total - paid_amount - credited_amount), 0) FROM sales_invoices WHERE company_id = ? AND customer_id = ? AND due_date < CURDATE()"); $q->execute([$cid, $c['id']]);
    db()->prepare('INSERT INTO customer_followups (company_id, customer_id, level, overdue_amount, channel, note, user_id) VALUES (?,?,?,?,?,?,?)')
        ->execute([$cid, $c['id'], $level, round((float)$q->fetchColumn(), 2), $ch, tr_text($b['note'] ?? null, 500), $u['user_id']]);
    $h = db()->prepare('SELECT f.*, u.name AS user_name FROM customer_followups f LEFT JOIN users u ON u.id = f.user_id WHERE f.company_id = ? AND f.customer_id = ? ORDER BY f.id DESC LIMIT 20'); $h->execute([$cid, $c['id']]);
    return $h->fetchAll();
}

// ─── zakat and end-of-service provision ───────────────────────

/** a simplified zakat base from the books (equity + provisions − net fixed assets); the zakat advisor confirms the final figure */
function fp_zakat_preview(int $cid, int $year): array {
    $end = "$year-12-31";
    $bs = cl_balance_sheet($cid, $end);
    $equity = $bs['total_equity'];
    $prov = 0.0; foreach ($bs['liabilities'] as $l) if ($l['system_key'] === 'eosb_provision') $prov += $l['amount'];
    $fa = 0.0; foreach ($bs['assets'] as $a) if (in_array($a['system_key'], ['fa_cost', 'fa_accum'], true)) $fa += $a['amount'];
    $base = round(max(0, $equity + $prov - $fa), 2);
    $rate = (float)wf_setting($cid, 'finance.zakat_rate_pct', '2.5');
    return ['year' => $year, 'equity' => round($equity, 2), 'provisions' => round($prov, 2), 'fixed_assets_net' => round($fa, 2), 'base' => $base, 'rate_pct' => $rate, 'amount' => round($base * $rate / 100, 2),
            'note' => 'Simplified base: equity (incl. the year\'s profit) + provisions − net fixed assets. Confirm with your zakat advisor before booking.'];
}
function fp_zakat_book(array $u, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $year = (int)($b['year'] ?? 0);
    if ($year < 2000 || $year > (int)date('Y')) error_response('Give the year', 422);
    $pv = fp_zakat_preview($cid, $year);
    $amount = isset($b['amount']) && $b['amount'] !== '' ? fin_money($b['amount'], 'amount') : $pv['amount'];   // the advisor's figure may replace the estimate
    if ($amount <= 0) error_response('No zakat to book', 422);
    $closed = fin_closed_until($cid);
    $date = $closed !== '' && "$year-12-31" <= $closed ? date('Y-m-d') : "$year-12-31";
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO zakat_assessments (company_id, year, base, rate_pct, amount, details, created_by) VALUES (?,?,?,?,?,?,?)')->execute([$cid, $year, $pv['base'], $pv['rate_pct'], $amount, json_encode($pv), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $e = fin_post($cid, $date, "Zakat $year", 'zakat', $id, [[fin_acct_or_fail($cid, 'zakat'), $amount, 0, "Zakat $year"], [fin_acct_or_fail($cid, 'zakat_payable'), 0, $amount, "Zakat $year"]], (int)$u['user_id']);
        db()->prepare('UPDATE zakat_assessments SET entry_id = ? WHERE id = ?')->execute([$e, $id]);
        db()->commit();
    } catch (PDOException $ex) { if (db()->inTransaction()) db()->rollBack(); if ((int)($ex->errorInfo[1] ?? 0) === 1062) error_response("Zakat for $year is already booked", 409); throw $ex; }
    return fp_doc('zakat_assessments', $cid, $id);
}
function fp_zakat_pay(array $u, int $id, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $z = fp_doc('zakat_assessments', $cid, $id);
    if ($z['status'] !== 'Booked') error_response('Already paid', 409);
    $bank = tr_account($cid, (int)($b['account_id'] ?? 0));
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date'); fin_assert_open($cid, $date);
    db()->beginTransaction();
    try {
        $e = fin_post($cid, $date, 'Zakat paid ' . $z['year'], 'zakat_pay', $id, [[fin_acct_or_fail($cid, 'zakat_payable'), (float)$z['amount'], 0, 'ZATCA'], [(int)$bank['gl_account_id'], 0, (float)$z['amount'], 'Zakat ' . $z['year']]], (int)$u['user_id']);
        db()->prepare("UPDATE zakat_assessments SET status = 'Paid', paid_entry_id = ?, paid_on = ? WHERE id = ?")->execute([$e, $date, $id]);
        db()->commit();
    } catch (Throwable $ex) { if (db()->inTransaction()) db()->rollBack(); throw $ex; }
    return fp_doc('zakat_assessments', $cid, $id);
}
/** what the company would owe every active employee if they all left on $asOf (Saudi labour law: half a month per year for 5 years, then a month per year) */
function fp_eosb_preview(int $cid, string $asOf): array {
    $q = db()->prepare("SELECT id, first_name, last_name, salary, date_of_joining FROM employees WHERE company_id = ? AND COALESCE(status, 'Active') = 'Active' AND salary > 0 AND date_of_joining IS NOT NULL AND date_of_joining <= ? ORDER BY date_of_joining");
    $q->execute([$cid, $asOf]);
    $m1 = (float)wf_setting($cid, 'payroll.eosb_first5_months', '0.5'); $m2 = (float)wf_setting($cid, 'payroll.eosb_after5_months', '1');
    $rows = []; $total = 0.0;
    foreach ($q->fetchAll() as $e) {
        $years = (strtotime($asOf) - strtotime($e['date_of_joining'])) / (365.25 * 86400);
        $amt = round((float)$e['salary'] * (min($years, 5) * $m1 + max($years - 5, 0) * $m2), 2);
        $rows[] = ['employee_id' => (int)$e['id'], 'name' => trim($e['first_name'] . ' ' . $e['last_name']), 'joined' => $e['date_of_joining'], 'years' => round($years, 2), 'salary' => (float)$e['salary'], 'amount' => $amt];
        $total += $amt;
    }
    $acct = fin_acct($cid, 'eosb_provision');
    $book = $acct ? fin_balance($cid, $acct, $asOf) : 0.0;
    $missing = $cid ? (int)cl_count("SELECT COUNT(*) FROM employees WHERE company_id = ? AND COALESCE(status, 'Active') = 'Active' AND salary > 0 AND date_of_joining IS NULL", [$cid]) : 0;
    return ['as_of' => $asOf, 'employees' => $rows, 'required' => round($total, 2), 'booked' => $book, 'adjustment' => round($total - $book, 2), 'employees_without_joining_date' => $missing];
}
function fp_eosb_book(array $u, array $b): array {
    fin_need($u, 'finance-close', 'approve');
    $cid = (int)$u['company_id'];
    $asOf = fin_date($b['as_of'] ?? date('Y-m-d'), 'as_of'); fin_assert_open($cid, $asOf);
    $pv = fp_eosb_preview($cid, $asOf);
    $adj = $pv['adjustment'];
    if (abs($adj) < 0.01) error_response('The provision is already right', 409);
    $exp = fin_acct_or_fail($cid, 'eosb_expense'); $prov = fin_acct_or_fail($cid, 'eosb_provision');
    $lines = $adj > 0 ? [[$exp, $adj, 0, 'End-of-service provision to ' . $asOf], [$prov, 0, $adj, 'Provision']] : [[$prov, -$adj, 0, 'Provision released'], [$exp, 0, -$adj, 'End-of-service provision to ' . $asOf]];
    $e = fin_post($cid, $asOf, 'End-of-service provision as of ' . $asOf, 'eosb', null, $lines, (int)$u['user_id']);
    return $pv + ['entry_id' => $e];
}

// ─── reports ──────────────────────────────────────────────────

/** one account's lines with a running balance (SAP FBL3 / Odoo general ledger), filtered by date and cost centre */
function fp_account_ledger(int $cid, int $accountId, string $from, string $to, ?int $cc): array {
    $a = db()->prepare('SELECT id, code, name_en, name_ar, type FROM gl_accounts WHERE id = ? AND company_id = ?'); $a->execute([$accountId, $cid]);
    $acct = $a->fetch();
    if (!$acct) error_response('Account not found', 404);
    $nat = in_array($acct['type'], ['asset', 'expense'], true) ? 1 : -1;
    $ccSql = $cc ? ' AND l.cost_center_id = ' . (int)$cc : '';
    $o = db()->prepare("SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.company_id = ? AND e.date < ?$ccSql");
    $o->execute([$accountId, $cid, $from]);
    $bal = round($nat * (float)$o->fetchColumn(), 2); $opening = $bal;
    $q = db()->prepare("SELECT l.id, e.id AS entry_id, e.date, e.number, e.description, e.source_type, l.memo, l.debit, l.credit, c.name AS cost_center, cu.name AS customer, s.name AS supplier
                        FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id LEFT JOIN fin_cost_centers c ON c.id = l.cost_center_id LEFT JOIN customers cu ON cu.id = l.customer_id LEFT JOIN suppliers s ON s.id = l.supplier_id
                        WHERE l.account_id = ? AND e.company_id = ? AND e.date BETWEEN ? AND ?$ccSql ORDER BY e.date, e.id, l.id LIMIT 2000");
    $q->execute([$accountId, $cid, $from, $to]);
    $rows = []; $td = 0.0; $tc = 0.0;
    foreach ($q->fetchAll() as $r) {
        $d = (float)$r['debit']; $c = (float)$r['credit']; $bal = round($bal + $nat * ($d - $c), 2); $td += $d; $tc += $c;
        $rows[] = ['id' => (int)$r['id'], 'entry_id' => (int)$r['entry_id'], 'date' => $r['date'], 'number' => $r['number'], 'description' => $r['description'], 'source_type' => $r['source_type'], 'memo' => $r['memo'],
                   'party' => $r['customer'] ?? $r['supplier'], 'cost_center' => $r['cost_center'], 'debit' => $d, 'credit' => $c, 'balance' => $bal];
    }
    return ['account' => $acct, 'from' => $from, 'to' => $to, 'opening_balance' => $opening, 'rows' => $rows, 'total_debit' => round($td, 2), 'total_credit' => round($tc, 2), 'closing_balance' => $bal];
}
/** revenue, expenses and profit per cost centre (lines without one under "not assigned") */
function fp_cost_center_report(int $cid, string $from, string $to): array {
    $q = db()->prepare("SELECT l.cost_center_id, c.code, c.name, a.type, SUM(l.credit - l.debit) AS cr FROM gl_lines l JOIN gl_entries e ON e.id = l.entry_id JOIN gl_accounts a ON a.id = l.account_id
                        LEFT JOIN fin_cost_centers c ON c.id = l.cost_center_id WHERE e.company_id = ? AND e.date BETWEEN ? AND ? AND e.source_type <> 'year_close' AND a.type IN ('revenue','expense')
                        GROUP BY l.cost_center_id, c.code, c.name, a.type");
    $q->execute([$cid, $from, $to]);
    $by = [];
    foreach ($q->fetchAll() as $r) {
        $k = (int)$r['cost_center_id'];
        $by[$k] = $by[$k] ?? ['cost_center_id' => $k ?: null, 'code' => $r['code'], 'name' => $r['name'] ?? 'Not assigned', 'revenue' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];
        if ($r['type'] === 'revenue') $by[$k]['revenue'] += (float)$r['cr']; else $by[$k]['expenses'] -= (float)$r['cr'];
    }
    foreach ($by as &$x) { $x['revenue'] = round($x['revenue'], 2); $x['expenses'] = round($x['expenses'], 2); $x['profit'] = round($x['revenue'] - $x['expenses'], 2); }
    return ['from' => $from, 'to' => $to, 'cost_centers' => array_values($by)];
}
