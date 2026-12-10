<?php
// Bad-debt write-offs on sales invoices (rules in core/fin_parity.php).
//   GET  /ar-write-offs[?status=]     GET /ar-write-offs/{id}
//   POST /ar-write-offs {invoice_id, amount, reason}     Pending
//   POST /ar-write-offs/{id}/decide {action: approve|reject, reason_code?, note?}     ar-write-offs.approve, never the person who entered it
require_once __DIR__ . '/../core/fin_parity.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$id = isset($parts[1]) && ctype_digit($parts[1]) ? (int)$parts[1] : 0; $act = $parts[2] ?? '';
if ($method === 'GET' && $id) json_response(fp_doc('ar_write_offs', $cid, $id));
if ($method === 'GET') {
    $w = 'company_id = ?'; $p = [$cid];
    if (!empty($_GET['status'])) { $w .= ' AND status = ?'; $p[] = $_GET['status']; }
    $q = db()->prepare("SELECT * FROM ar_write_offs WHERE $w ORDER BY id DESC LIMIT 300"); $q->execute($p);
    json_response(array_map(function ($r) { foreach (['amount', 'subtotal', 'vat_amount', 'total'] as $f) if (isset($r[$f])) $r[$f] = (float)$r[$f]; return $r; }, $q->fetchAll()));
}
if ($method === 'POST' && !$id) json_response(fp_writeoff_create($u, $body), 201);
if ($method === 'POST' && $id && $act === 'decide') json_response(fp_writeoff_decide($u, $id, $body));
error_response('Not found', 404);
