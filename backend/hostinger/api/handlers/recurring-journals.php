<?php
// Recurring journal entries: rent, prepaid expenses spread over months, fixed accruals (core/fin_parity.php); gl-entries.approve.
//   GET  /recurring-journals        POST /recurring-journals {name, description?, frequency: monthly|quarterly|yearly, start_date, end_date?, lines:[{account_id, debit|credit, memo?, cost_center_id?}]}
//   POST /recurring-journals/run {up_to?}        posts every due occurrence (missed ones too); closed days are skipped and listed
//   PUT  /recurring-journals/{id} {is_active}
require_once __DIR__ . '/../core/fin_parity.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $parts = $GLOBALS['parts'];
$id = isset($parts[1]) && ctype_digit($parts[1]) ? (int)$parts[1] : 0;
if ($method === 'GET') json_response(fp_recurring_list($cid));
if ($method === 'POST' && ($parts[1] ?? '') === 'run') json_response(fp_recurring_run($u, $GLOBALS['body']));
if ($method === 'POST' && !$id) json_response(fp_recurring_create($u, $GLOBALS['body']), 201);
if ($method === 'PUT' && $id) {
    fin_need($u, 'gl-entries', 'approve');
    db()->prepare('UPDATE recurring_journals SET is_active = ? WHERE id = ? AND company_id = ?')->execute([!empty($GLOBALS['body']['is_active']) ? 1 : 0, $id, $cid]);
    json_response(array_values(array_filter(fp_recurring_list($cid), fn($r) => (int)$r['id'] === $id))[0] ?? error_response('Not found', 404));
}
error_response('Not found', 404);
