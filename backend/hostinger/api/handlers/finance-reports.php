<?php
// Finance reports (read only).
//   GET /finance-reports/summary                              numbers for the finance dashboard
//   GET /finance-reports/trial-balance[?to=YYYY-MM-DD]
//   GET /finance-reports/aging                                open supplier invoices by days overdue
//   GET /finance-reports/statement?supplier_id=               invoices and payments with a running balance
//   GET /finance-reports/vat-return?from=&to=                 input VAT from approved purchase invoices, output VAT from the ledger
//   GET /finance-reports/ar-aging                             what customers owe by days overdue (flags customers over their credit limit)
//   GET /finance-reports/customer-statement?customer_id= | customer_name=  [&from=&to=]
//   GET /finance-reports/customer-open?customer_id= | customer_name=        open sales invoices, oldest due first (for allocating a receipt)
//   GET /finance-reports/income-statement?from=&to=     (with the budget)      GET /finance-reports/balance-sheet?as_of=
//   GET /finance-reports/cash-flow?from=&to=            GET /finance-reports/inventory-valuation
require_once __DIR__ . '/../core/receivables.php';
require_once __DIR__ . '/../core/closing.php';
$cid = (int)$GLOBALS['auth_user']['company_id']; $report = $GLOBALS['id'];
if ($GLOBALS['method'] !== 'GET') error_response('Reports are read-only', 405);
switch ($report) {
    case 'summary':       json_response(fin_summary($cid) + ar_summary($cid));
    case 'ar-aging':      json_response(ar_aging($cid));
    case 'income-statement': json_response(cl_income_statement($cid, fin_date($_GET['from'] ?? date('Y-01-01'), 'from'), fin_date($_GET['to'] ?? date('Y-m-d'), 'to'), !empty($_GET['cost_center_id']) ? fin_cost_center($cid, $_GET['cost_center_id']) : null));
    case 'account-ledger': require_once __DIR__ . '/../core/fin_parity.php';
        json_response(fp_account_ledger($cid, (int)($_GET['account_id'] ?? 0), fin_date($_GET['from'] ?? date('Y-m-01'), 'from'), fin_date($_GET['to'] ?? date('Y-m-d'), 'to'), !empty($_GET['cost_center_id']) ? fin_cost_center($cid, $_GET['cost_center_id']) : null));
    case 'cost-centers': require_once __DIR__ . '/../core/fin_parity.php';
        json_response(fp_cost_center_report($cid, fin_date($_GET['from'] ?? date('Y-01-01'), 'from'), fin_date($_GET['to'] ?? date('Y-m-d'), 'to')));
    case 'balance-sheet':    json_response(cl_balance_sheet($cid, fin_date($_GET['as_of'] ?? date('Y-m-d'), 'as_of')));
    case 'cash-flow':        json_response(cl_cash_flow($cid, fin_date($_GET['from'] ?? date('Y-m-01'), 'from'), fin_date($_GET['to'] ?? date('Y-m-d'), 'to')));
    case 'inventory-valuation': json_response(cl_inventory_valuation($cid));
    case 'customer-statement':
        json_response(ar_statement($cid, !empty($_GET['customer_id']) ? (int)$_GET['customer_id'] : null, $_GET['customer_name'] ?? null,
            !empty($_GET['from']) ? fin_date($_GET['from'], 'from') : null, !empty($_GET['to']) ? fin_date($_GET['to'], 'to') : null));
    case 'customer-open':
        if (empty($_GET['customer_id']) && trim((string)($_GET['customer_name'] ?? '')) === '') error_response('Choose a customer', 422);
        json_response(ar_open_invoices($cid, !empty($_GET['customer_id']) ? (int)$_GET['customer_id'] : null, $_GET['customer_name'] ?? null));
    case 'trial-balance': json_response(fin_trial_balance($cid, !empty($_GET['to']) ? fin_date($_GET['to'], 'to') : null));
    case 'aging':         json_response(fin_aging($cid));
    case 'statement':     json_response(fin_statement($cid, (int)($_GET['supplier_id'] ?? 0)));
    case 'vat-return':
        $from = fin_date($_GET['from'] ?? date('Y-m-01'), 'from'); $to = fin_date($_GET['to'] ?? date('Y-m-t'), 'to');
        json_response(fin_vat_return($cid, $from, $to));
}
error_response('Not found', 404);
