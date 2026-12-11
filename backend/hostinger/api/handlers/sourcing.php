<?php
// Purchase lists for the buyers (core/sourcing.php).
//   GET  /sourcing[?status=]          the lists (the head sees prices, ceilings and profit)      GET /sourcing/{id}
//   GET  /sourcing/my                 a buyer's phone: what to buy, how much, the price to aim for
//   GET  /sourcing/buyers             people who can be given items
//   POST /sourcing/lines/{id}/assign {buyer_id|null}                                 sourcing.approve
//   POST /sourcing/lines/{id}/buy {supplier_id, market_name, kg, price_per_kg, stock_price_per_kg?, extra_reason?}     sourcing.buy
//   POST /sourcing/buys/{id}/decide {action: approve|reject, note?}                  sourcing.approve (extra above the list)
require_once __DIR__ . '/../core/sourcing.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $m = $GLOBALS['method']; $b = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$seg = $parts[1] ?? ''; $id = (int)($parts[2] ?? 0); $act = $parts[3] ?? '';
if ($m === 'GET' && $seg === 'my') json_response(sr_my_lines($u));
if ($m === 'GET' && $seg === 'buyers') { $ids = nt_users_with($cid, 'sourcing', 'buy'); if (!$ids) json_response([]); json_response(db()->query('SELECT id, name FROM users WHERE id IN (' . implode(',', $ids) . ') ORDER BY name')->fetchAll()); }
if ($m === 'GET' && ctype_digit($seg) && ($parts[2] ?? '') === 'proof') {
    $q = db()->prepare("SELECT a.file_name, a.mime, a.data FROM sourcing_lists s JOIN attachments a ON a.id = s.proof_attachment_id WHERE s.id = ? AND s.company_id = ?"); $q->execute([(int)$seg, $cid]);
    $f = $q->fetch();
    if (!$f) error_response('No transfer photo yet', 404);
    header('Content-Type: ' . $f['mime']); header('Content-Disposition: inline; filename="' . preg_replace('/[^\w.\-]/u', '_', $f['file_name']) . '"'); echo $f['data']; exit;
}
if ($m === 'GET' && ctype_digit($seg)) json_response(sr_detail($u, (int)$seg, sr_head($u)));
if ($m === 'POST' && ctype_digit($seg) && ($parts[2] ?? '') === 'finance') json_response(op_list_decide($u, (int)$seg, $b));   // {action: approve|reject, payment_terms, payment_days?, note?}
if ($m === 'POST' && ctype_digit($seg) && ($parts[2] ?? '') === 'proof') json_response(op_list_proof($u, (int)$seg, $b));      // {file_base64, file_name}
if ($m === 'GET') json_response(sr_lists($u, $_GET));
if ($m === 'POST' && $seg === 'lines' && $id && $act === 'assign') json_response(sr_assign($u, $id, $b));
if ($m === 'POST' && $seg === 'lines' && $id && $act === 'buy') json_response(sr_buy($u, $id, $b));
if ($m === 'POST' && $seg === 'buys' && $id && $act === 'decide') json_response(sr_decide_extra($u, $id, $b));
error_response('Not found', 404);
