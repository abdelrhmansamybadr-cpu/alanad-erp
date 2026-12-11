<?php
// ─── Alanad ERP — direct sale to a buyer who comes to the warehouse (tests/phase28_test.php) ───
//   e.g. a company takes 50 kg of second-grade apples on the spot: the kilograms leave the store now (oldest expiry first, the grade asked),
//   it is paid now into a cash / bank account, and a ZATCA invoice is issued (simplified, or standard when the buyer has a VAT number).
//   Ledger: Dr cash / bank  Cr sales, Cr VAT output ;  Dr cost of goods sold  Cr inventory.
require_once __DIR__ . '/sales.php';
require_once __DIR__ . '/treasury.php';

function ds_create(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $co = db()->prepare('SELECT * FROM companies WHERE id = ?'); $co->execute([$cid]); $co = $co->fetch();
    $vat = trim((string)($co['vat_number'] ?? ''));
    if (!preg_match('/^\d{15}$/', $vat)) error_response('Enter the company VAT number (15 digits) in Admin → Companies before selling', 409);
    $customerId = !empty($b['customer_id']) ? (int)$b['customer_id'] : null;
    $cust = ['name' => trim((string)($b['customer_name'] ?? '')), 'vat' => trim((string)($b['customer_vat'] ?? '')), 'address' => '', 'cr' => ''];
    if ($customerId) { $c = db()->prepare('SELECT name, tax_id FROM customers WHERE id = ? AND company_id = ?'); $c->execute([$customerId, $cid]); $cr = $c->fetch(); if (!$cr) error_response('Customer not found', 422); $cust['name'] = $cr['name']; $cust['vat'] = $cust['vat'] ?: trim((string)$cr['tax_id']); }
    if ($cust['name'] === '') error_response('Who is buying? (name)', 422);
    $acct = tr_account($cid, (int)($b['account_id'] ?? 0));                       // where the money is received
    $rows = $b['lines'] ?? null;
    if (!is_array($rows) || !$rows) error_response('Add at least one item', 422);
    $type = preg_match('/^\d{15}$/', $cust['vat']) ? 'standard' : 'simplified';
    $rate = (float)wf_setting($cid, 'finance.vat_rate_pct', '15');
    $date = date('Y-m-d'); fin_assert_open($cid, $date);
    $lock = 'si_' . $cid;
    if (!db()->query('SELECT GET_LOCK(' . db()->quote($lock) . ', 10)')->fetchColumn()) error_response('The system is numbering invoices: try again', 409);
    db()->beginTransaction();
    try {
        $lines = []; $subtotal = 0.0; $cogs = 0.0;
        $number = crud_next_number('SI', 'sales_invoices', $cid);
        foreach ($rows as $l) {
            $item = inv_item($cid, (int)($l['item_id'] ?? 0));
            $grade = strtoupper((string)($l['grade'] ?? ''));
            if (!in_array($grade, ['A', 'B', 'C'], true)) error_response('grade must be A (high), B (second) or C (low)', 422);
            $kg = (float)($l['kg'] ?? 0);
            if ($kg <= 0) error_response('Give the kg of ' . $item['name'], 422);
            $price = isset($l['price_per_kg']) && is_numeric($l['price_per_kg']) && (float)$l['price_per_kg'] > 0 ? round((float)$l['price_per_kg'], 4) : sl_price($cid, (int)$item['id'], $grade, $customerId);
            if ($price === null) error_response('No price for ' . $item['name'] . ' grade ' . $grade . ': give the price per kg', 422);
            $out = inv_issue($u, ['item_id' => (int)$item['id'], 'qty' => $kg, 'grade' => $grade, 'reason' => 'Direct sale ' . $number, 'ref_type' => 'direct_sale', 'branch_id' => $b['branch_id'] ?? null]);
            foreach ($out['allocations'] as $a) { $c = db()->query('SELECT unit_cost FROM item_batches WHERE id = ' . (int)$a['batch_id'])->fetchColumn(); $cogs += $a['qty'] * (float)$c; }
            $amt = round($kg * $price, 2); $subtotal += $amt;
            $lines[] = ['item_id' => (int)$item['id'], 'item_name' => $item['name'], 'grade' => $grade, 'kg' => round($kg, 3), 'price_per_kg' => $price, 'amount' => $amt];
        }
        $subtotal = round($subtotal, 2); $vatAmt = round($subtotal * $rate / 100, 2); $total = round($subtotal + $vatAmt, 2); $cogs = round($cogs, 2);
        [$icv, $pih] = zatca_chain_tail($cid);
        $now = date('Y-m-d H:i:s'); $uuid = zatca_uuid();
        $seller = ['name' => $co['legal_name'] ?: $co['name_en'], 'vat' => $vat, 'cr' => (string)$co['cr_number'], 'address' => inv_setting($cid, 'zatca.seller_address', '') ?: (string)$co['address']];
        $inv = ['number' => $number, 'uuid' => $uuid, 'issued_at' => $now, 'invoice_type' => $type, 'subtotal' => $subtotal, 'vat_rate' => $rate, 'vat_amount' => $vatAmt, 'total' => $total, 'icv' => $icv, 'pih' => $pih];
        $xml = zatca_xml($inv, $lines, $seller, $cust);
        $qr = zatca_qr($seller['name'], $vat, gmdate('Y-m-d\TH:i:s\Z', strtotime($now)), $total, $vatAmt);
        $gl = [[(int)$acct['gl_account_id'], $total, 0, 'Direct sale ' . $number . ' (' . $cust['name'] . ')'], [fin_acct_or_fail($cid, 'sales'), 0, $subtotal, 'Direct sale'], [fin_acct_or_fail($cid, 'vat_output'), 0, $vatAmt, 'VAT output']];
        if ($cogs > 0) { $gl[] = [fin_acct_or_fail($cid, 'cogs'), $cogs, 0, 'Cost of goods sold']; $gl[] = [fin_acct_or_fail($cid, 'inventory'), 0, $cogs, 'Inventory']; }
        $gl = array_values(array_filter($gl, fn($x) => $x[1] > 0 || $x[2] > 0));
        $je = fin_post($cid, $date, 'Direct sale ' . $number, 'direct_sale', null, $gl, (int)$u['user_id']);
        db()->prepare('INSERT INTO sales_invoices (company_id, branch_id, number, shipment_id, customer_id, customer_name, customer_vat, invoice_type, issued_at, due_date, subtotal, vat_rate, vat_amount, total, cogs, paid_amount, uuid, icv, pih, invoice_hash, qr_base64, xml, gl_entry_id, created_by, is_direct, paid_account_id) VALUES (?,?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)')
            ->execute([$cid, !empty($b['branch_id']) ? (int)$b['branch_id'] : null, $number, $customerId, $cust['name'], $cust['vat'] ?: null, $type, $now, $date, $subtotal, $rate, $vatAmt, $total, $cogs, $total, $uuid, $icv, $pih, zatca_hash($xml), $qr, $xml, $je, $u['user_id'], $acct['id']]);
        $id = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO sales_invoice_lines (invoice_id, item_id, item_name, grade, kg, price_per_kg, amount) VALUES (?,?,?,?,?,?,?)');
        foreach ($lines as $ln) $ins->execute([$id, $ln['item_id'], $ln['item_name'], $ln['grade'], $ln['kg'], $ln['price_per_kg'], $ln['amount']]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')'); throw $e; }
    db()->query('SELECT RELEASE_LOCK(' . db()->quote($lock) . ')');
    return ds_row($cid, $id);
}
function ds_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT id, number, customer_id, customer_name, customer_vat, invoice_type, issued_at, subtotal, vat_amount, total, cogs, paid_account_id, qr_base64 FROM sales_invoices WHERE id = ? AND company_id = ? AND is_direct = 1');
    $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    foreach (['subtotal', 'vat_amount', 'total', 'cogs'] as $f) $r[$f] = (float)$r[$f];
    $r['margin'] = round($r['subtotal'] - $r['cogs'], 2);
    $l = db()->prepare('SELECT item_id, item_name, grade, kg, price_per_kg, amount FROM sales_invoice_lines WHERE invoice_id = ?'); $l->execute([$id]);
    $r['lines'] = array_map(function ($x) { foreach (['kg', 'price_per_kg', 'amount'] as $f) $x[$f] = (float)$x[$f]; return $x; }, $l->fetchAll());
    return $r;
}
function ds_list(int $cid): array {
    $q = db()->prepare('SELECT id FROM sales_invoices WHERE company_id = ? AND is_direct = 1 ORDER BY id DESC LIMIT 200'); $q->execute([$cid]);
    return array_map(fn($id) => ds_row($cid, (int)$id), $q->fetchAll(PDO::FETCH_COLUMN));
}
