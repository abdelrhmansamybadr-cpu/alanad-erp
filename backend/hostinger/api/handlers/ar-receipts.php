<?php
// Customer receipts (rules in core/receivables.php).
//   GET  /ar-receipts[?status=&customer_id=]     GET /ar-receipts/{id}  (with allocations)
//   POST /ar-receipts {customer_id | customer_name, date?, amount, method?, reference?, bank_account_id?, notes?, allocations?:[{invoice_id, amount}]}
//        no allocations = oldest due invoices first. Pending (or Posted at once when finance.receipt_approval = 0)
//   POST /ar-receipts/{id}/decide {action: approve|reject, reason_code?, note?}     ar-receipts.approve, never the person who entered it
require_once __DIR__ . '/../core/receivables.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $id = $GLOBALS['id']; $method = $GLOBALS['method']; $body = $GLOBALS['body'];
$action = $GLOBALS['parts'][2] ?? '';

if ($method === 'GET') {
    if ($id) json_response(arr_detail($cid, (int)$id));
    $w = 'r.company_id = ?'; $p = [$cid];
    if (!empty($_GET['status'])) { $w .= ' AND r.status = ?'; $p[] = $_GET['status']; }
    if (!empty($_GET['customer_id'])) { $w .= ' AND r.customer_id = ?'; $p[] = (int)$_GET['customer_id']; }
    $q = db()->prepare("SELECT r.id, r.number, r.date, r.amount, r.method, r.reference, r.status, r.created_by, r.customer_id, r.customer_name, r.unapplied_amount FROM ar_receipts r WHERE $w ORDER BY r.id DESC LIMIT 300");
    $q->execute($p);
    json_response(array_map(function ($r) { $r['amount'] = (float)$r['amount']; return $r; }, $q->fetchAll()));
}
if ($method === 'POST' && !$id) json_response(arr_create($u, $body), 201);
if ($method === 'POST' && $id && $action === 'decide') json_response(arr_decide($u, (int)$id, $body));
if ($method === 'POST' && $id && $action === 'apply') { require_once __DIR__ . '/../core/fin_parity.php'; json_response(fp_apply($u, 'ar', (int)$id, $body)); }   // {allocations} an advance applied to invoices
error_response('Not found', 404);
