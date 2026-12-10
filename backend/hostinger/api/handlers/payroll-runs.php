<?php
// Payroll postings (core/assets_payroll.php). Prepared by HR / Finance, approved by another person (payroll-runs.approve), then paid.
//   GET  /payroll-runs        GET /payroll-runs/{id}       GET /payroll-runs/{id}/bank-file   (CSV: name, IBAN, net)
//   POST /payroll-runs {period: YYYY-MM}                    lines from the active employees with a salary
//   PUT  /payroll-runs/{id}/lines/{lineId} {allowances?, overtime?, deductions?}       draft only
//   POST /payroll-runs/{id}/approve | /cancel | /pay {account_id, date?} | /pay-gosi {account_id, date?}
require_once __DIR__ . '/../core/assets_payroll.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$id = isset($parts[1]) && ctype_digit($parts[1]) ? (int)$parts[1] : 0; $act = $parts[2] ?? '';
if ($method === 'GET' && $id && $act === 'bank-file') {
    $r = pr_row($cid, $id);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payroll-' . $r['period'] . '.csv"');
    echo "\xEF\xBB\xBFEmployee,IBAN,Net\n";
    foreach ($r['lines'] as $l) echo '"' . str_replace('"', '""', $l['employee_name']) . '",' . ($l['iban'] ?? '') . ',' . number_format($l['net'], 2, '.', '') . "\n";
    exit;
}
if ($method === 'GET' && $id) json_response(pr_row($cid, $id));
if ($method === 'GET') {
    $q = db()->prepare('SELECT id, number, period, status, gross, deductions, gosi_employee, gosi_employer, net, created_by, paid_at, gosi_entry_id FROM payroll_runs WHERE company_id = ? ORDER BY period DESC, id DESC LIMIT 60');
    $q->execute([$cid]);
    json_response(array_map(function ($r) { foreach (['gross', 'deductions', 'gosi_employee', 'gosi_employer', 'net'] as $f) $r[$f] = (float)$r[$f]; return $r; }, $q->fetchAll()));
}
if ($method === 'POST' && !$id) json_response(pr_create($u, $body), 201);
if ($method === 'PUT' && $id && $act === 'lines' && isset($parts[3])) json_response(pr_line($u, $id, (int)$parts[3], $body));
if ($method === 'POST' && $id) json_response(pr_action($u, $id, $act, $body));
error_response('Not found', 404);
