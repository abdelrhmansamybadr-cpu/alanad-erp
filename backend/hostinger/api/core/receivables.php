<?php
// ─── Alanad ERP — receivables (finance step 1, tests/phase20_test.php) ───
//   • customer receipt: money in (bank, cheque, cash) allocated to open sales invoices (given, or oldest due first);
//     a second person approves (finance.receipt_approval), approval posts  Dr Bank/Cash  Cr Trade receivables
//   • credit note: return or price allowance against ONE sales invoice, line by line, never more than was invoiced;
//     approval issues the ZATCA credit note (381, same counter + hash chain as invoices) and posts  Dr Sales returns, Dr VAT output  Cr Trade receivables
//   • customer statement, receivables ageing, and the credit-limit check on client orders
//   An invoice's open amount = total − paid − credited. Nothing is deleted: a wrong receipt is rejected before posting, a wrong posting is corrected by a credit note or a manual reversal.
require_once __DIR__ . '/sales.php';

function ar_text(mixed $v, int $max): ?string { $v = trim((string)($v ?? '')); return $v === '' ? null : mb_substr($v, 0, $max); }
function ar_maker_checker(int $cid, array $row, array $u, string $what): void {
    if ((int)$row['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response("You entered this $what: another person must decide", 403);
}
function ar_customer(int $cid, int $id): array {
    $q = db()->prepare('SELECT id, name, tax_id, credit_limit, payment_terms FROM customers WHERE id = ? AND company_id = ?');
    $q->execute([$id, $cid]);
    $c = $q->fetch();
    if (!$c) error_response('Customer not found', 404);
    $c['credit_limit'] = (float)$c['credit_limit'];
    return $c;
}
function ar_invoice(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM sales_invoices WHERE id = ? AND company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Sales invoice not found', 404);
    return $r;
}
function ar_open(array $inv): float { return round((float)$inv['total'] - (float)$inv['paid_amount'] - (float)$inv['credited_amount'], 2); }
/** open amount still free to receive: minus receipts that wait for approval (except $exceptReceipt) */
function ar_free(array $inv, int $exceptReceipt = 0): float {
    $q = db()->prepare("SELECT COALESCE(SUM(a.amount), 0) FROM ar_receipt_allocations a JOIN ar_receipts r ON r.id = a.receipt_id WHERE a.invoice_id = ? AND r.status = 'Pending' AND r.id <> ?");
    $q->execute([$inv['id'], $exceptReceipt]);
    return round(ar_open($inv) - (float)$q->fetchColumn(), 2);
}

/** open sales invoices of a customer (or of a walk-in name when $customerId is null), oldest due first */
function ar_open_invoices(int $cid, ?int $customerId, ?string $name = null): array {
    $w = 'company_id = ? AND total - paid_amount - credited_amount > 0.004'; $p = [$cid];
    if ($customerId) { $w .= ' AND customer_id = ?'; $p[] = $customerId; }
    else { $w .= ' AND customer_id IS NULL AND customer_name = ?'; $p[] = (string)$name; }
    $q = db()->prepare("SELECT * FROM sales_invoices WHERE $w ORDER BY due_date, id");
    $q->execute($p);
    $today = date('Y-m-d');
    return array_map(fn($r) => ['id' => (int)$r['id'], 'number' => $r['number'], 'issued_at' => $r['issued_at'], 'due_date' => $r['due_date'], 'total' => (float)$r['total'],
        'paid_amount' => (float)$r['paid_amount'], 'credited_amount' => (float)$r['credited_amount'], 'open_amount' => ar_open($r), 'free_amount' => ar_free($r),
        'overdue_days' => $r['due_date'] && $r['due_date'] < $today ? (int)((strtotime($today) - strtotime($r['due_date'])) / 86400) : 0], $q->fetchAll());
}

// ─── receipts ─────────────────────────────────────────────────

function arr_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM ar_receipts WHERE id = ? AND company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    return $r;
}
function arr_detail(int $cid, int $id): array {
    $r = arr_row($cid, $id);
    $r['amount'] = (float)$r['amount'];
    $a = db()->prepare('SELECT a.invoice_id, a.amount, i.number, i.due_date FROM ar_receipt_allocations a JOIN sales_invoices i ON i.id = a.invoice_id WHERE a.receipt_id = ? ORDER BY a.id');
    $a->execute([$id]);
    $r['allocations'] = array_map(function ($x) { $x['amount'] = (float)$x['amount']; return $x; }, $a->fetchAll());
    $e = db()->prepare('SELECT number FROM gl_entries WHERE id = ?'); $e->execute([$r['entry_id']]);
    $r['entry_number'] = $e->fetchColumn() ?: null;
    $b = db()->prepare('SELECT code, name_en, name_ar FROM gl_accounts WHERE id = ?'); $b->execute([$r['bank_account_id']]);
    $r['bank_account'] = $b->fetch() ?: null;
    return $r;
}

function arr_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $custId = !empty($b['customer_id']) ? (int)$b['customer_id'] : null;
    $name = $custId ? ar_customer($cid, $custId)['name'] : ar_text($b['customer_name'] ?? null, 255);
    if (!$custId && $name === null) error_response('Choose the customer (or give the walk-in buyer\'s name)', 422);
    $amount = fin_money($b['amount'] ?? null, 'amount');
    $date = fin_date($b['date'] ?? date('Y-m-d'), 'date');
    if ($date > date('Y-m-d')) error_response('A receipt cannot be dated in the future', 422);
    fin_assert_open($cid, $date);
    $method = $b['method'] ?? 'bank_transfer';
    if (!in_array($method, ['bank_transfer', 'cheque', 'cash'], true)) error_response('method must be bank_transfer, cheque or cash', 422);
    if ($method === 'cheque' && ar_text($b['reference'] ?? null, 100) === null) error_response('Enter the cheque number in the reference', 422);
    $chequeDue = $method === 'cheque' && !empty($b['cheque_due_date']) ? fin_date($b['cheque_due_date'], 'cheque_due_date') : null;
    $bank = !empty($b['bank_account_id']) ? (int)$b['bank_account_id'] : fin_acct_or_fail($cid, $method === 'cash' ? 'cash' : 'bank');
    $ba = db()->prepare("SELECT 1 FROM gl_accounts WHERE id = ? AND company_id = ? AND type = 'asset' AND is_postable = 1 AND is_active = 1 AND COALESCE(system_key, '') NOT IN ('ar_customers','inventory','vat_input','custody')");
    $ba->execute([$bank, $cid]);
    if (!$ba->fetchColumn()) error_response('Choose an active bank or cash account', 422);

    // allocations: as given, or the oldest due invoices first; on_account = an advance (the rest waits to be applied to later invoices)
    $onAccount = !empty($b['on_account']);
    if ($onAccount && !$custId) error_response('An advance is taken from a named customer', 422);
    $alloc = $b['allocations'] ?? null; $clean = [];
    if (is_array($alloc) && $alloc) {
        $seen = [];
        foreach ($alloc as $a) {
            $iid = (int)($a['invoice_id'] ?? 0);
            if (isset($seen[$iid])) error_response('The same invoice appears twice', 422);
            $seen[$iid] = true;
            $inv = ar_invoice($cid, $iid);
            $same = $custId ? (int)$inv['customer_id'] === $custId : ($inv['customer_id'] === null && $inv['customer_name'] === $name);
            if (!$same) error_response('Invoice ' . $inv['number'] . ' belongs to another customer', 422);
            $amt = fin_money($a['amount'] ?? null, 'allocation amount');
            if ($amt > ar_free($inv) + 0.004) error_response('Invoice ' . $inv['number'] . ' has only ' . number_format(max(0, ar_free($inv)), 2, '.', '') . ' open', 422);
            $clean[] = [$iid, $amt];
        }
    } elseif (!$onAccount) {
        $left = $amount;
        foreach (ar_open_invoices($cid, $custId, $name) as $inv) {
            if ($left <= 0.004) break;
            $take = round(min($left, $inv['free_amount']), 2);
            if ($take <= 0.004) continue;
            $clean[] = [$inv['id'], $take]; $left = round($left - $take, 2);
        }
        if ($left > 0.004) error_response('The customer has only ' . number_format($amount - $left, 2, '.', '') . ' open on approved invoices: the receipt cannot be more than that', 422);
    }
    $sum = round(array_sum(array_column($clean, 1)), 2);
    if ($onAccount ? $sum > $amount + 0.004 : abs($sum - $amount) > 0.004) error_response('The allocations (' . number_format($sum, 2, '.', '') . ') must add up to the receipt amount (' . number_format($amount, 2, '.', '') . ')', 422);

    db()->beginTransaction();
    try {
        $number = crud_next_number('RCT', 'ar_receipts', $cid);
        db()->prepare('INSERT INTO ar_receipts (company_id, number, customer_id, customer_name, date, amount, method, reference, cheque_due_date, bank_account_id, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $custId, $name, $date, $amount, $method, ar_text($b['reference'] ?? null, 100), $chequeDue, $bank, ar_text($b['notes'] ?? null, 500), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO ar_receipt_allocations (receipt_id, invoice_id, amount) VALUES (?,?,?)');
        foreach ($clean as [$iid, $amt]) $ins->execute([$id, $iid, $amt]);
        db()->prepare('UPDATE ar_receipts SET unapplied_amount = ? WHERE id = ?')->execute([round($amount - $sum, 2), $id]);
        if (wf_setting($cid, 'finance.receipt_approval', '1') !== '1') arr_post($cid, $id, $u, null);   // no second person needed: post at once
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return arr_detail($cid, $id);
}

/** post an approved receipt (inside the caller's transaction) */
function arr_post(int $cid, int $id, array $u, ?string $note): void {
    $r = arr_row($cid, $id);
    fin_assert_open($cid, $r['date']);
    $arAcct = fin_acct_or_fail($cid, 'ar_customers');
    $alloc = db()->prepare('SELECT invoice_id, amount FROM ar_receipt_allocations WHERE receipt_id = ?');
    $alloc->execute([$id]);
    foreach ($alloc->fetchAll() as $a) {      // re-check: another receipt or credit note may have settled the invoice meanwhile
        $inv = ar_invoice($cid, (int)$a['invoice_id']);
        if ((float)$a['amount'] > ar_free($inv, $id) + 0.004) error_response('Invoice ' . $inv['number'] . ' no longer has this much open', 409);
        db()->prepare('UPDATE sales_invoices SET paid_amount = paid_amount + ? WHERE id = ?')->execute([$a['amount'], $a['invoice_id']]);
    }
    $memo = strtoupper(str_replace('_', ' ', $r['method'])) . ($r['reference'] ? ' ' . $r['reference'] : '');
    $in = $r['method'] === 'cheque' ? fin_acct_or_fail($cid, 'cheques_in') : (int)$r['bank_account_id'];   // a cheque reaches the bank only when it clears
    if ($r['method'] === 'cheque') fin_cheque_register($cid, 'in', $r, $r['cheque_due_date'] ?? null, $r['customer_name'], (int)$r['bank_account_id']);
    $entry = fin_post($cid, $r['date'], 'Customer receipt ' . $r['number'] . ' (' . $r['customer_name'] . ')', 'ar_receipt', $id,
        [[$in, (float)$r['amount'], 0, $memo], [$arAcct, 0, (float)$r['amount'], 'Settles sales invoices', null, $r['customer_id'] !== null ? (int)$r['customer_id'] : null]], (int)$u['user_id']);
    db()->prepare("UPDATE ar_receipts SET status = 'Posted', decided_by = ?, decided_at = NOW(), decision_note = ?, entry_id = ? WHERE id = ?")->execute([$u['user_id'], $note, $entry, $id]);
}

function arr_decide(array $u, int $id, array $b): array {
    fin_need($u, 'ar-receipts', 'approve');
    $cid = (int)$u['company_id'];
    $r = arr_row($cid, $id);
    if ($r['status'] !== 'Pending') error_response('This receipt is not waiting for a decision (it is ' . $r['status'] . ')', 409);
    ar_maker_checker($cid, $r, $u, 'receipt');
    $note = ar_text($b['note'] ?? null, 255);
    $action = $b['action'] ?? '';
    if ($action === 'reject') {
        $code = fin_reason($cid, $b['reason_code'] ?? '', $note);
        db()->prepare("UPDATE ar_receipts SET status = 'Rejected', reject_reason_code = ?, decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$code, $note, $u['user_id'], $id]);
        return arr_detail($cid, $id);
    }
    if ($action !== 'approve') error_response('action must be approve or reject', 422);
    db()->beginTransaction();
    try { arr_post($cid, $id, $u, $note); db()->commit(); }
    catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return arr_detail($cid, $id);
}

// ─── credit notes ─────────────────────────────────────────────

function cn_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM ar_credit_notes WHERE id = ? AND company_id = ?');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    return $r;
}
function cn_detail(int $cid, int $id, bool $withXml = false): array {
    $r = cn_row($cid, $id);
    if (!$withXml) unset($r['xml']);
    foreach (['subtotal', 'vat_rate', 'vat_amount', 'total'] as $f) $r[$f] = (float)$r[$f];
    $l = db()->prepare('SELECT * FROM ar_credit_note_lines WHERE credit_note_id = ? ORDER BY id'); $l->execute([$id]);
    $r['lines'] = array_map(function ($x) { foreach (['kg', 'price_per_kg', 'amount'] as $f) $x[$f] = (float)$x[$f]; return $x; }, $l->fetchAll());
    $i = db()->prepare('SELECT number FROM sales_invoices WHERE id = ?'); $i->execute([$r['invoice_id']]);
    $r['invoice_number'] = $i->fetchColumn() ?: null;
    $e = db()->prepare('SELECT number FROM gl_entries WHERE id = ?'); $e->execute([$r['entry_id']]);
    $r['entry_number'] = $e->fetchColumn() ?: null;
    return $r;
}
/** amount (ex VAT) still creditable on each invoice line: invoiced minus approved and waiting credit notes (except $exceptNote) */
function cn_line_room(int $invoiceId, int $exceptNote = 0): array {
    $q = db()->prepare("SELECT l.id, l.item_id, l.item_name, l.grade, l.kg, l.price_per_kg, l.amount,
                               l.amount - COALESCE((SELECT SUM(c.amount) FROM ar_credit_note_lines c JOIN ar_credit_notes n ON n.id = c.credit_note_id
                                                     WHERE c.invoice_line_id = l.id AND n.status IN ('Pending','Approved') AND n.id <> ?), 0) AS room
                        FROM sales_invoice_lines l WHERE l.invoice_id = ? ORDER BY l.id");
    $q->execute([$exceptNote, $invoiceId]);
    $out = [];
    foreach ($q->fetchAll() as $r) { foreach (['kg', 'price_per_kg', 'amount', 'room'] as $f) $r[$f] = round((float)$r[$f], $f === 'price_per_kg' ? 4 : ($f === 'kg' ? 3 : 2)); $out[(int)$r['id']] = $r; }
    return $out;
}

function cn_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $inv = ar_invoice($cid, (int)($b['invoice_id'] ?? 0));
    $kind = $b['kind'] ?? 'allowance';
    if (!in_array($kind, ['return', 'allowance'], true)) error_response('kind must be return or allowance', 422);
    $reason = ar_text($b['reason'] ?? null, 500);
    if ($reason === null) error_response('Write why the credit note is issued (ZATCA requires the reason)', 422);
    $room = cn_line_room((int)$inv['id']);
    $lines = [];
    if (!empty($b['full'])) {
        foreach ($room as $r) if ($r['room'] > 0.004) $lines[] = [$r, $r['room'] >= $r['amount'] - 0.004 ? $r['kg'] : 0, $r['room']];
    } else {
        if (!is_array($b['lines'] ?? null) || !$b['lines']) error_response('Choose the invoice lines to credit (or send full: true)', 422);
        $seen = [];
        foreach ($b['lines'] as $ln) {
            $lid = (int)($ln['invoice_line_id'] ?? 0);
            if (!isset($room[$lid])) error_response("Line $lid is not on invoice " . $inv['number'], 422);
            if (isset($seen[$lid])) error_response('The same line appears twice', 422);
            $seen[$lid] = true;
            $r = $room[$lid];
            if (isset($ln['kg']) && $ln['kg'] !== '' && $ln['kg'] !== null) {       // returned kilograms at the invoiced price
                if (!is_numeric($ln['kg']) || (float)$ln['kg'] <= 0) error_response('kg must be a positive number', 422);
                $kg = round((float)$ln['kg'], 3);
                if ($kg > $r['kg'] + 0.0005) error_response($r['item_name'] . ': only ' . $r['kg'] . ' kg were invoiced', 422);
                $amt = round($kg * $r['price_per_kg'], 2);
            } else { $kg = 0; $amt = fin_money($ln['amount'] ?? null, 'amount'); }  // a price allowance
            if ($amt > $r['room'] + 0.004) error_response($r['item_name'] . ': only ' . number_format($r['room'], 2, '.', '') . ' can still be credited on this line', 422);
            $lines[] = [$r, $kg, $amt];
        }
    }
    if (!$lines) error_response('Nothing is left to credit on invoice ' . $inv['number'], 409);
    $restock = !empty($b['restock_cold_room_id']) ? (int)$b['restock_cold_room_id'] : null;    // returned goods that are still good go back into a cold room
    if ($restock) {
        if ($kind !== 'return') error_response('Only returned goods can go back into stock', 422);
        if (!array_filter($lines, fn($x) => $x[1] > 0)) error_response('Give the returned kilograms to put them back into stock', 422);
        $rm = db()->prepare('SELECT 1 FROM cold_rooms WHERE id = ? AND company_id = ?'); $rm->execute([$restock, $cid]);
        if (!$rm->fetchColumn()) error_response('Cold room not found', 422);
    }
    $sub = round(array_sum(array_column($lines, 2)), 2);
    $rate = (float)$inv['vat_rate']; $vat = round($sub * $rate / 100, 2);
    db()->beginTransaction();
    try {
        $number = crud_next_number('CN', 'ar_credit_notes', $cid);
        db()->prepare('INSERT INTO ar_credit_notes (company_id, number, invoice_id, customer_id, customer_name, customer_vat, kind, restock_cold_room_id, reason, subtotal, vat_rate, vat_amount, total, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $number, $inv['id'], $inv['customer_id'], $inv['customer_name'], $inv['customer_vat'], $kind, $restock, $reason, $sub, $rate, $vat, round($sub + $vat, 2), $u['user_id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO ar_credit_note_lines (credit_note_id, invoice_line_id, item_id, item_name, grade, kg, price_per_kg, amount) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($lines as [$r, $kg, $amt]) $ins->execute([$id, $r['id'], $r['item_id'], $r['item_name'], $r['grade'], $kg, $r['price_per_kg'], $amt]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return cn_detail($cid, $id);
}

function cn_decide(array $u, int $id, array $b): array {
    fin_need($u, 'ar-credit-notes', 'approve');
    $cid = (int)$u['company_id'];
    $n = cn_row($cid, $id);
    if ($n['status'] !== 'Pending') error_response('This credit note is not waiting for a decision (it is ' . $n['status'] . ')', 409);
    ar_maker_checker($cid, $n, $u, 'credit note');
    $note = ar_text($b['note'] ?? null, 255);
    $action = $b['action'] ?? '';
    if ($action === 'reject') {
        $code = fin_reason($cid, $b['reason_code'] ?? '', $note);
        db()->prepare("UPDATE ar_credit_notes SET status = 'Rejected', reject_reason_code = ?, decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$code, $note, $u['user_id'], $id]);
        return cn_detail($cid, $id);
    }
    if ($action !== 'approve') error_response('action must be approve or reject', 422);
    $today = date('Y-m-d');
    fin_assert_open($cid, $today);
    $room = cn_line_room((int)$n['invoice_id'], $id);
    $lines = cn_detail($cid, $id)['lines'];
    foreach ($lines as $l) if ($l['amount'] > ($room[(int)$l['invoice_line_id']]['room'] ?? 0) + 0.004) error_response($l['item_name'] . ': another credit note already took this amount', 409);
    $inv = ar_invoice($cid, (int)$n['invoice_id']);
    $co = db()->prepare('SELECT * FROM companies WHERE id = ?'); $co->execute([$cid]); $co = $co->fetch();
    $vatNo = trim((string)($co['vat_number'] ?? ''));
    if (!preg_match('/^\d{15}$/', $vatNo)) error_response('Enter the company VAT number (15 digits) in Admin → Companies before issuing credit notes', 409);
    $ar = fin_acct_or_fail($cid, 'ar_customers'); $ret = fin_acct_or_fail($cid, 'sales_returns'); $vo = fin_acct_or_fail($cid, 'vat_output');
    $custId = $n['customer_id'] !== null ? (int)$n['customer_id'] : null;
    $lock = 'si_' . $cid;                                    // the same lock as invoice issuing: one counter, one hash chain
    if (!db()->query('SELECT GET_LOCK(' . db()->quote($lock) . ', 10)')->fetchColumn()) error_response('The system is numbering invoices: try again', 409);
    db()->beginTransaction();
    try {
        [$icv, $pih] = zatca_chain_tail($cid);
        $now = date('Y-m-d H:i:s'); $uuid = zatca_uuid();
        $seller = ['name' => $co['legal_name'] ?: $co['name_en'], 'vat' => $vatNo, 'cr' => (string)$co['cr_number'], 'address' => inv_setting($cid, 'zatca.seller_address', '') ?: (string)$co['address']];
        $buyer = ['name' => $n['customer_name'], 'vat' => (string)$n['customer_vat'], 'address' => '', 'cr' => ''];
        $doc = ['number' => $n['number'], 'uuid' => $uuid, 'issued_at' => $now, 'invoice_type' => $inv['invoice_type'], 'subtotal' => (float)$n['subtotal'], 'vat_rate' => (float)$n['vat_rate'],
                'vat_amount' => (float)$n['vat_amount'], 'total' => (float)$n['total'], 'icv' => $icv, 'pih' => $pih, 'doc_code' => '381', 'billing_ref' => $inv['number'], 'reason' => $n['reason']];
        $xml = zatca_xml($doc, array_map(fn($l) => ['kg' => $l['kg'], 'amount' => $l['amount'], 'item_name' => $l['item_name'], 'grade' => $l['grade'], 'price_per_kg' => $l['kg'] > 0 ? $l['price_per_kg'] : $l['amount']], $lines), $seller, $buyer);
        $qr = zatca_qr($seller['name'], $vatNo, gmdate('Y-m-d\TH:i:s\Z', strtotime($now)), (float)$n['total'], (float)$n['vat_amount']);
        $gl = [[$ret, (float)$n['subtotal'], 0, ucfirst($n['kind']) . ' on ' . $inv['number'], null, $custId]];
        if ((float)$n['vat_amount'] > 0) $gl[] = [$vo, (float)$n['vat_amount'], 0, 'VAT output reversed'];
        $gl[] = [$ar, 0, (float)$n['total'], 'Credit note ' . $n['number'], null, $custId];
        $entry = fin_post($cid, $today, 'Credit note ' . $n['number'] . ' on ' . $inv['number'] . ' (' . $n['customer_name'] . ')', 'credit_note', $id, $gl, (int)$u['user_id']);
        db()->prepare("UPDATE ar_credit_notes SET status = 'Approved', decided_by = ?, decided_at = NOW(), decision_note = ?, issued_at = ?, uuid = ?, icv = ?, pih = ?, invoice_hash = ?, qr_base64 = ?, xml = ?, entry_id = ? WHERE id = ?")
            ->execute([$u['user_id'], $note, $now, $uuid, $icv, $pih, zatca_hash($xml), $qr, $xml, $entry, $id]);
        db()->prepare('UPDATE sales_invoices SET credited_amount = credited_amount + ? WHERE id = ?')->execute([$n['total'], $n['invoice_id']]);
        if ($n['restock_cold_room_id']) cn_restock($cid, $u, $n, $inv, $lines);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')'); throw $e; }
    db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')');
    return cn_detail($cid, $id);
}

/** returned kilograms back on a shelf at what they cost when sold (invoice cost of goods ÷ invoiced kg): Dr Inventory  Cr Cost of goods sold */
function cn_restock(int $cid, array $u, array $n, array $inv, array $lines): void {
    $kgAll = db()->prepare('SELECT COALESCE(SUM(kg), 0) FROM sales_invoice_lines WHERE invoice_id = ?'); $kgAll->execute([$inv['id']]);
    $perKg = ($t = (float)$kgAll->fetchColumn()) > 0 ? round((float)$inv['cogs'] / $t, 4) : 0.0;
    $value = 0.0;
    foreach ($lines as $l) {
        if ($l['kg'] <= 0) continue;
        inv_receive($u, ['item_id' => $l['item_id'], 'qty' => $l['kg'], 'cold_room_id' => (int)$n['restock_cold_room_id'], 'grade' => $l['grade'] ?: null, 'unit_cost' => $perKg,
                         'reason' => 'Returned on ' . $n['number'], 'ref_type' => 'credit_note', 'ref_id' => (int)$n['id']]);
        $value += $l['kg'] * $perKg;
    }
    $value = round($value, 2);
    if ($value > 0 && ($invAcct = fin_acct($cid, 'inventory')) && ($cogs = fin_acct($cid, 'cogs'))) {
        $e = fin_post($cid, date('Y-m-d'), 'Returned goods back in stock ' . $n['number'], 'credit_restock', (int)$n['id'], [[$invAcct, $value, 0, 'Returned to stock'], [$cogs, 0, $value, 'Cost of goods returned']], (int)$u['user_id']);
        db()->prepare('UPDATE ar_credit_notes SET restock_entry_id = ? WHERE id = ?')->execute([$e, $n['id']]);
    }
}

// ─── reports ──────────────────────────────────────────────────

/** what customers owe, by days past the due date; flags customers over their credit limit */
function ar_aging(int $cid): array {
    $q = db()->prepare("SELECT i.customer_id, i.customer_name, i.due_date, (i.total - i.paid_amount - i.credited_amount) AS open_amount, DATEDIFF(CURDATE(), i.due_date) AS days, c.credit_limit
                        FROM sales_invoices i LEFT JOIN customers c ON c.id = i.customer_id
                        WHERE i.company_id = ? AND ABS(i.total - i.paid_amount - i.credited_amount) > 0.004 ORDER BY i.customer_name, i.due_date");
    $q->execute([$cid]);
    $zero = ['not_due' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'over_90' => 0.0, 'total' => 0.0];
    $by = []; $tot = $zero;
    foreach ($q->fetchAll() as $r) {
        $d = (int)$r['days']; $amt = round((float)$r['open_amount'], 2);
        $k = $d <= 0 ? 'not_due' : ($d <= 30 ? 'd1_30' : ($d <= 60 ? 'd31_60' : ($d <= 90 ? 'd61_90' : 'over_90')));
        $key = $r['customer_id'] !== null ? 'c' . $r['customer_id'] : 'n' . $r['customer_name'];
        $by[$key] = $by[$key] ?? ['customer_id' => $r['customer_id'] !== null ? (int)$r['customer_id'] : null, 'customer_name' => $r['customer_name'], 'credit_limit' => (float)$r['credit_limit']] + $zero;
        $by[$key][$k] += $amt; $by[$key]['total'] += $amt; $tot[$k] += $amt; $tot['total'] += $amt;
    }
    $rows = array_values(array_map(function ($x) {
        foreach ($x as $k => $v) if (is_float($v)) $x[$k] = round($v, 2);
        $x['over_limit'] = $x['credit_limit'] > 0 && $x['total'] > $x['credit_limit'] + 0.004;
        return $x;
    }, $by));
    return ['customers' => $rows, 'totals' => array_map(fn($v) => round($v, 2), $tot)];
}

/** a customer's invoices, credit notes and receipts with a running balance (what they owe) */
function ar_statement(int $cid, ?int $customerId, ?string $name = null, ?string $from = null, ?string $to = null): array {
    $cust = $customerId ? ar_customer($cid, $customerId) : ['id' => null, 'name' => (string)$name];
    if (!$customerId && trim((string)$name) === '') error_response('Choose a customer', 422);
    $who = $customerId ? 'customer_id = ?' : 'customer_id IS NULL AND customer_name = ?'; $whoV = $customerId ?: $name;
    $q = db()->prepare("SELECT DATE(issued_at) AS date, 'invoice' AS kind, number, NULL AS reference, total AS debit, 0 AS credit, id FROM sales_invoices WHERE company_id = ? AND is_direct = 0 AND $who
                        UNION ALL SELECT DATE(issued_at), 'credit_note', number, reason, 0, total, id FROM ar_credit_notes WHERE company_id = ? AND status = 'Approved' AND $who
                        UNION ALL SELECT date, 'receipt', number, reference, 0, amount, id FROM ar_receipts WHERE company_id = ? AND status = 'Posted' AND $who
                        UNION ALL SELECT date, 'refund', number, reason, amount, 0, id FROM ar_refunds WHERE company_id = ? AND status = 'Posted' AND " . ($customerId ? 'customer_id = ?' : '1 = 0 AND ? IS NULL') . "
                        UNION ALL SELECT DATE(decided_at), 'write_off', number, reason, 0, amount, id FROM ar_write_offs WHERE company_id = ? AND status = 'Posted' AND $who
                        ORDER BY date, FIELD(kind, 'invoice', 'refund', 'credit_note', 'receipt', 'write_off'), id");
    $q->execute([$cid, $whoV, $cid, $whoV, $cid, $whoV, $cid, $whoV, $cid, $whoV]);
    $bal = 0.0; $opening = 0.0; $rows = [];
    foreach ($q->fetchAll() as $r) {
        $bal += (float)$r['debit'] - (float)$r['credit'];
        if ($from && $r['date'] < $from) { $opening = $bal; continue; }
        if ($to && $r['date'] > $to) continue;
        $rows[] = ['date' => $r['date'], 'kind' => $r['kind'], 'number' => $r['number'], 'reference' => $r['reference'], 'debit' => (float)$r['debit'], 'credit' => (float)$r['credit'], 'balance' => round($bal, 2)];
    }
    $closing = $rows ? end($rows)['balance'] : $opening;
    return ['customer' => $cust, 'from' => $from, 'to' => $to, 'opening_balance' => round($opening, 2), 'rows' => $rows, 'balance' => round($closing, 2)];
}

function ar_summary(int $cid): array {
    $one = function (string $sql, array $p) { $q = db()->prepare($sql); $q->execute($p); return $q->fetchColumn(); };
    $open = 'total - paid_amount - credited_amount';
    $soon = max(0, (int)wf_setting($cid, 'finance.due_soon_days', '7'));
    return [
        'receivables_open' => round((float)$one("SELECT COALESCE(SUM($open), 0) FROM sales_invoices WHERE company_id = ?", [$cid]), 2),
        'receivables_overdue' => round((float)$one("SELECT COALESCE(SUM($open), 0) FROM sales_invoices WHERE company_id = ? AND due_date < CURDATE() AND $open > 0.004", [$cid]), 2),
        'receivables_due_soon' => round((float)$one("SELECT COALESCE(SUM($open), 0) FROM sales_invoices WHERE company_id = ? AND due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $soon DAY) AND $open > 0.004", [$cid]), 2),
        'receipts_pending' => (int)$one("SELECT COUNT(*) FROM ar_receipts WHERE company_id = ? AND status = 'Pending'", [$cid]),
        'credit_notes_pending' => (int)$one("SELECT COUNT(*) FROM ar_credit_notes WHERE company_id = ? AND status = 'Pending'", [$cid]),
        'collected_month' => round((float)$one("SELECT COALESCE(SUM(amount), 0) FROM ar_receipts WHERE company_id = ? AND status = 'Posted' AND date >= ?", [$cid, date('Y-m-01')]), 2),
        'customers_over_limit' => count(array_filter(ar_aging($cid)['customers'], fn($c) => $c['over_limit'])),
    ];
}

// ─── credit limit on client orders ────────────────────────────

/** the customer's open balance plus this order's value at today's prices, against the credit limit (0 = no limit) */
function ar_credit_status(int $cid, array $order): array {
    $out = ['checked' => false, 'mode' => wf_setting($cid, 'finance.credit_check', 'block'), 'credit_limit' => 0.0, 'open_balance' => 0.0, 'order_value' => 0.0, 'unpriced_items' => 0,
            'over_limit' => false, 'approved_by' => $order['credit_approved_by'] ?? null];
    if (empty($order['customer_id']) || $out['mode'] === 'off') return $out;
    $c = ar_customer($cid, (int)$order['customer_id']);
    if ($c['credit_limit'] <= 0) return $out;
    $q = db()->prepare('SELECT COALESCE(SUM(total - paid_amount - credited_amount), 0) FROM sales_invoices WHERE company_id = ? AND customer_id = ?');
    $q->execute([$cid, $c['id']]);
    $value = 0.0; $unpriced = 0;
    // order lines carry no grade: take the customer's own price first, else the general one, and of those the highest grade price (a safe estimate)
    $pq = db()->prepare('SELECT MAX(price_per_kg) FROM sales_prices WHERE company_id = ? AND item_id = ? AND is_active = 1 AND valid_from <= CURDATE() AND customer_id <=> ?');
    $l = db()->prepare('SELECT item_id, qty_kg FROM client_order_lines WHERE order_id = ?'); $l->execute([$order['id']]);
    foreach ($l->fetchAll() as $ln) {
        $p = null;
        foreach ([(int)$c['id'], null] as $who) { $pq->execute([$cid, (int)$ln['item_id'], $who]); $v = $pq->fetchColumn(); if ($v !== null && $v !== false) { $p = (float)$v; break; } }
        if ($p === null) { $unpriced++; continue; }
        $value += (float)$ln['qty_kg'] * $p;
    }
    $rate = (float)wf_setting($cid, 'finance.vat_rate_pct', '15');
    $out = array_merge($out, ['checked' => true, 'credit_limit' => $c['credit_limit'], 'open_balance' => round((float)$q->fetchColumn(), 2), 'order_value' => round($value * (1 + $rate / 100), 2), 'unpriced_items' => $unpriced]);
    $out['over_limit'] = $out['open_balance'] + $out['order_value'] > $out['credit_limit'] + 0.004;
    return $out;
}
/** called before stock is reserved for a client order */
function ar_credit_gate(int $cid, array $order): void {
    $s = ar_credit_status($cid, $order);
    if ($s['over_limit'] && $s['mode'] === 'block' && !$s['approved_by']) {
        error_response('Credit limit: the customer owes ' . number_format($s['open_balance'], 2, '.', '') . ' and this order adds about ' . number_format($s['order_value'], 2, '.', '')
            . ' (limit ' . number_format($s['credit_limit'], 2, '.', '') . '). Finance must approve the order before stock is reserved.', 409);
    }
}
function ar_credit_approve(array $u, int $orderId, array $b): array {
    fin_need($u, 'ar-credit', 'approve');
    $cid = (int)$u['company_id'];
    $o = co_row($cid, $orderId);
    if (!in_array($o['status'], ['Draft', 'Short'], true)) error_response('Only an order that is not yet reserved can be approved over the limit', 409);
    if ((int)$o['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You entered this order: another person must approve the credit', 403);
    $note = ar_text($b['note'] ?? null, 255);
    if ($note === null) error_response('Write why the customer may go over the limit', 422);
    if (!ar_credit_status($cid, $o)['over_limit']) error_response('This order is within the customer\'s credit limit: no approval is needed', 409);
    db()->prepare('UPDATE client_orders SET credit_approved_by = ?, credit_approved_at = NOW(), credit_note = ? WHERE id = ?')->execute([$u['user_id'], $note, $orderId]);
    return co_detail($cid, $orderId);
}
