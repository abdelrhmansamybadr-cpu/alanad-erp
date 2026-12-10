<?php
// Credit notes on sales invoices (rules in core/receivables.php).
//   GET  /ar-credit-notes[?status=&invoice_id=&customer_id=]     GET /ar-credit-notes/{id}     GET /ar-credit-notes/{id}/xml  (the ZATCA document, once approved)
//   GET  /ar-credit-notes/room?invoice_id=      what can still be credited on each line of an invoice
//   POST /ar-credit-notes {invoice_id, kind: return|allowance, reason, full?: true, lines?:[{invoice_line_id, kg? | amount?}]}     Pending
//   POST /ar-credit-notes/{id}/decide {action: approve|reject, reason_code?, note?}     ar-credit-notes.approve, never the person who entered it
require_once __DIR__ . '/../core/receivables.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $id = $GLOBALS['id']; $method = $GLOBALS['method']; $body = $GLOBALS['body'];
$action = $GLOBALS['parts'][2] ?? '';

if ($method === 'GET') {
    if ($id === 'room') {
        $inv = ar_invoice($cid, (int)($_GET['invoice_id'] ?? 0));
        json_response(['invoice' => ['id' => (int)$inv['id'], 'number' => $inv['number'], 'customer_name' => $inv['customer_name'], 'vat_rate' => (float)$inv['vat_rate'], 'total' => (float)$inv['total'], 'open_amount' => ar_open($inv)],
                       'lines' => array_values(cn_line_room((int)$inv['id']))]);
    }
    if ($id && $action === 'xml') {
        $n = cn_detail($cid, (int)$id, true);
        if (!$n['xml']) error_response('The credit note is issued (and its XML made) only when it is approved', 409);
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '_', $n['number']) . '.xml"');
        echo $n['xml']; exit;
    }
    if ($id) json_response(cn_detail($cid, (int)$id));
    $w = 'n.company_id = ?'; $p = [$cid];
    foreach (['status', 'invoice_id', 'customer_id'] as $f) if (!empty($_GET[$f])) { $w .= " AND n.$f = ?"; $p[] = $_GET[$f]; }
    $q = db()->prepare("SELECT n.id, n.number, n.invoice_id, i.number AS invoice_number, n.customer_id, n.customer_name, n.kind, n.reason, n.subtotal, n.vat_amount, n.total, n.status, n.created_by, n.created_at, n.issued_at
                        FROM ar_credit_notes n JOIN sales_invoices i ON i.id = n.invoice_id WHERE $w ORDER BY n.id DESC LIMIT 300");
    $q->execute($p);
    json_response(array_map(function ($r) { foreach (['subtotal', 'vat_amount', 'total'] as $f) $r[$f] = (float)$r[$f]; return $r; }, $q->fetchAll()));
}
if ($method === 'POST' && !$id) json_response(cn_create($u, $body), 201);
if ($method === 'POST' && $id && $action === 'decide') json_response(cn_decide($u, (int)$id, $body));
error_response('Not found', 404);
