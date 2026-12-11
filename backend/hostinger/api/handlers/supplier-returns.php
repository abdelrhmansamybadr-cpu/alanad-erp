<?php
// Returns to the sellers (core/operations.php): from the gate, from the gate sorting, or a lot preparation rejected from stock.
//   GET  /supplier-returns[?status=&overdue=1]      GET /supplier-returns/{id}
//   POST /supplier-returns/reject-lot {batch_id, kg, reason, report_base64?, report_name?}     preparation (supplier-returns.create): the lot is too poor
//   POST /supplier-returns/{id}/store-approve {deal: full|one_day}                              the store (supplier-returns.store): takes it out of stock
//   POST /supplier-returns/{id}/returned {truck_plate, driver_name?}                            the store: it left on that truck
require_once __DIR__ . '/../core/operations.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $m = $GLOBALS['method']; $b = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$seg = $parts[1] ?? ''; $id = ctype_digit($seg) ? (int)$seg : 0; $act = $parts[2] ?? '';
if ($m === 'GET' && $id) json_response(op_return_row($cid, $id));
if ($m === 'GET') json_response(op_returns($cid, $_GET));
if ($m === 'POST' && $seg === 'reject-lot') json_response(op_reject_lot($u, $b), 201);
if ($m === 'POST' && $id && $act === 'store-approve') json_response(op_return_store_approve($u, $id, $b));
if ($m === 'POST' && $id && $act === 'returned') json_response(op_return_done($u, $id, $b));
error_response('Not found', 404);
