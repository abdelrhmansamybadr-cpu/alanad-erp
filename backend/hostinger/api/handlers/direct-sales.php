<?php
// Direct sale to a buyer at the warehouse (core/direct_sales.php): out of the store now, paid now, ZATCA invoice.
//   GET /direct-sales     GET /direct-sales/{id}
//   POST /direct-sales {customer_id? | customer_name, customer_vat?, account_id (cash / bank), lines:[{item_id, grade A|B|C, kg, price_per_kg?}]}
require_once __DIR__ . '/../core/direct_sales.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $seg = $GLOBALS['parts'][1] ?? '';
if ($GLOBALS['method'] === 'GET' && ctype_digit($seg)) json_response(ds_row($cid, (int)$seg));
if ($GLOBALS['method'] === 'GET') json_response(ds_list($cid));
if ($GLOBALS['method'] === 'POST' && $seg === '') json_response(ds_create($u, $GLOBALS['body']), 201);
error_response('Not found', 404);
