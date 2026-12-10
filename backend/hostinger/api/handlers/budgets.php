<?php
// Budgets (core/assets_payroll.php): an amount per revenue / expense account per month; the income statement compares.
//   GET /budgets?year=        PUT /budgets {year, account_id, months: [12 amounts]}      (budgets.edit)
require_once __DIR__ . '/../core/assets_payroll.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id'];
if ($GLOBALS['method'] === 'GET') json_response(bd_get($cid, (int)($_GET['year'] ?? date('Y'))));
if ($GLOBALS['method'] === 'PUT') json_response(bd_put($u, $GLOBALS['body']));
error_response('Not found', 404);
