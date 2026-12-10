<?php
// Opening balances on the go-live day (core/fin_parity.php); opening-balances.approve.
//   POST /opening-balances/accounts  {date, lines:[{account_id, debit?, credit?}]}     the difference goes to "opening balance equity"
//   POST /opening-balances/customers {date, customer_id, number, amount, due_date?}     an unpaid invoice from the old system
//   POST /opening-balances/suppliers {date, supplier_id, number, amount, due_date?}
require_once __DIR__ . '/../core/fin_parity.php';
$u = $GLOBALS['auth_user']; $what = $GLOBALS['parts'][1] ?? '';
if ($GLOBALS['method'] === 'POST' && $what === 'accounts') json_response(fp_open_accounts($u, $GLOBALS['body']), 201);
if ($GLOBALS['method'] === 'POST' && $what === 'customers') json_response(fp_open_customer($u, $GLOBALS['body']), 201);
if ($GLOBALS['method'] === 'POST' && $what === 'suppliers') json_response(fp_open_supplier($u, $GLOBALS['body']), 201);
error_response('Not found', 404);
