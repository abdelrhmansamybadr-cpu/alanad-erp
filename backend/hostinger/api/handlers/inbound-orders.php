<?php
// Client orders that arrive by e-mail or upload (core/intake.php, core/order_reader.php, core/mailbox.php).
//   GET  /inbound-orders[?status=&store_status=]      GET /inbound-orders/{id}      GET /inbound-orders/{id}/file (the PDF)
//   GET  /inbound-orders/{id}/store-check              what is free in stock per item (store head)
//   POST /inbound-orders/upload {file_base64, file_name, customer_id?}      the PDF is read like an e-mailed one
//   POST /inbound-orders/manual {customer_id, customer_ref?, delivery_date?, lines:[{raw_name|item_id, qty, unit, kg_per_unit?, customer_price?, customer_price_per?}]}
//   POST /inbound-orders/fetch-mail                     reads the unread messages of the orders mailbox now
//   PUT  /inbound-orders/{id} {customer_id?, customer_ref?, order_date?, delivery_date?, target_margin_pct?, lines?}     before confirming
//   POST /inbound-orders/{id}/confirm   POST /inbound-orders/{id}/reject {reason}          inbound-orders.approve
//   POST /inbound-orders/{id}/store-send {extras:[{item_id, extra_kg, reason}], note?}    inbound-orders.store
require_once __DIR__ . '/../core/intake.php';
require_once __DIR__ . '/../core/order_reader.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $m = $GLOBALS['method']; $b = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$seg = $parts[1] ?? ''; $id = ctype_digit($seg) ? (int)$seg : 0; $act = $parts[2] ?? '';
$money = permission_allows($u['permissions'], 'inbound-orders', 'approve') || permission_allows($u['permissions'], 'inbound-orders', 'finance') || permission_allows($u['permissions'], 'sourcing', 'approve');

if ($m === 'GET' && $id && $act === 'file') {
    $q = db()->prepare('SELECT file_name, file_data FROM inbound_orders WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $f = $q->fetch();
    if (!$f || $f['file_data'] === null) error_response('No file', 404);
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="' . preg_replace('/[^\w.\-]/u', '_', $f['file_name'] ?: 'order.pdf') . '"');
    echo $f['file_data']; exit;
}
if ($m === 'GET' && $id && $act === 'store-check') json_response(ix_store_check($cid, $id));
if ($m === 'GET' && $id) json_response(ix_detail($cid, $id, $money));
if ($m === 'GET') {
    $w = 'o.company_id = ?'; $p = [$cid];
    foreach (['status', 'store_status'] as $f) if (!empty($_GET[$f])) { $w .= " AND o.$f = ?"; $p[] = $_GET[$f]; }
    $q = db()->prepare("SELECT o.id, o.number, o.source, o.customer_id, c.name AS customer_name, o.email_from, o.email_subject, o.received_at, o.extraction, o.customer_ref, o.delivery_date, o.status, o.store_status, o.created_at,
                               (SELECT COUNT(*) FROM inbound_order_lines l WHERE l.inbound_id = o.id) AS lines_count, (SELECT COALESCE(SUM(qty_kg), 0) FROM inbound_order_lines l WHERE l.inbound_id = o.id) AS total_kg,
                               (SELECT COUNT(*) FROM inbound_order_lines l WHERE l.inbound_id = o.id AND l.item_id IS NULL) AS unmatched
                        FROM inbound_orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE $w ORDER BY o.id DESC LIMIT 200");
    $q->execute($p);
    json_response(array_map(function ($r) { $r['total_kg'] = (float)$r['total_kg']; $r['lines_count'] = (int)$r['lines_count']; $r['unmatched'] = (int)$r['unmatched']; return $r; }, $q->fetchAll()));
}
if ($m === 'POST' && $seg === 'fetch-mail') { require_once __DIR__ . '/../core/mailbox.php'; try { json_response(mb_fetch($cid)); } catch (RuntimeException $e) { error_response($e->getMessage(), 502); } }
if ($m === 'POST' && $seg === 'upload') {
    $pdf = base64_decode((string)($b['file_base64'] ?? ''), true);
    if (!$pdf || !str_starts_with($pdf, '%PDF')) error_response('Send the order as a PDF file', 422);
    if (strlen($pdf) > 15 * 1024 * 1024) error_response('The PDF is larger than 15 MB', 422);
    $read = or_read($cid, $pdf);
    $id = ix_create($cid, (int)$u['user_id'], ['source' => 'upload', 'customer_id' => $b['customer_id'] ?? null, 'file_name' => mb_substr((string)($b['file_name'] ?? 'order.pdf'), 0, 255), 'file_data' => $pdf,
        'extraction' => $read['method'], 'extraction_note' => trim(($read['note'] ?? '') . ' ' . ($read['data']['summary'] ?? ''))], $read['data'] ?? ['lines' => []]);
    json_response(ix_detail($cid, $id, $money), 201);
}
if ($m === 'POST' && $seg === 'manual') {
    if (empty($b['customer_id'])) error_response('Choose the customer', 422);
    $id = ix_create($cid, (int)$u['user_id'], ['source' => 'manual', 'customer_id' => (int)$b['customer_id'], 'extraction' => 'manual'], $b);
    json_response(ix_detail($cid, $id, $money), 201);
}
if ($m === 'PUT' && $id) json_response(ix_update($u, $id, $b));
if ($m === 'POST' && $id && $act === 'confirm') { fin_need($u, 'inbound-orders', 'approve'); json_response(ix_confirm($u, $id)); }
if ($m === 'POST' && $id && $act === 'reject') { fin_need($u, 'inbound-orders', 'approve'); json_response(ix_reject($u, $id, $b)); }
if ($m === 'POST' && $id && in_array($act, ['stop', 'resume'], true)) { require_once __DIR__ . '/../core/operations.php'; json_response($act === 'stop' ? op_stop_order($u, $id, $b) : op_resume_order($u, $id)); }   // Finance
if ($m === 'POST' && $id && $act === 'store-send') { fin_need($u, 'inbound-orders', 'store'); json_response(ix_store_send($u, $id, $b)); }
error_response('Not found', 404);
