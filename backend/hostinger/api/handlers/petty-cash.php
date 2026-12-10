<?php
// Petty-cash expenses (rules in core/treasury.php). The person who holds the petty cash records; Finance (petty-cash.approve) approves.
//   GET  /petty-cash/accounts                   the petty-cash accounts this person may use, with balance and what is still free
//   GET  /petty-cash[?account_id=&status=]       GET /petty-cash/{id}
//   POST /petty-cash {account_id, date?, description, expense_account_id, amount, vat_amount?, receipt_ref?}
//   POST /petty-cash/{id}/decide {action: approve|reject, reason_code?, note?}
require_once __DIR__ . '/../core/treasury.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$id = isset($parts[1]) && ctype_digit($parts[1]) ? (int)$parts[1] : 0; $act = $parts[2] ?? '';
$finance = permission_allows($u['permissions'], 'treasury', 'approve') || permission_allows($u['permissions'], 'petty-cash', 'approve');

if ($method === 'GET' && ($parts[1] ?? '') === 'accounts') {
    $q = db()->prepare("SELECT * FROM treasury_accounts WHERE company_id = ? AND kind = 'petty' AND is_active = 1" . ($finance ? '' : ' AND custodian_user_id = ?') . ' ORDER BY name');
    $q->execute($finance ? [$cid] : [$cid, $u['user_id']]);
    json_response(array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'custodian_user_id' => $a['custodian_user_id'] !== null ? (int)$a['custodian_user_id'] : null, 'float_limit' => (float)$a['float_limit'],
        'balance' => fin_balance($cid, (int)$a['gl_account_id']), 'free' => tr_petty_free($cid, $a)], $q->fetchAll()));
}
if ($method === 'GET' && ($parts[1] ?? '') === 'expense-accounts') {      // the holder may not read the chart of accounts: only the expense accounts
    $q = db()->prepare("SELECT id, code, name_en, name_ar FROM gl_accounts WHERE company_id = ? AND type = 'expense' AND is_postable = 1 AND is_active = 1 ORDER BY code"); $q->execute([$cid]);
    json_response($q->fetchAll());
}
if ($method === 'GET' && $id) {
    $p = tr_petty_row($cid, $id);
    if (!$finance && (int)$p['created_by'] !== (int)$u['user_id']) error_response('Not found', 404);
    json_response($p);
}
if ($method === 'GET') {
    $w = 'p.company_id = ?'; $pa = [$cid];
    if (!$finance) { $w .= ' AND p.created_by = ?'; $pa[] = $u['user_id']; }
    foreach (['account_id', 'status'] as $f) if (!empty($_GET[$f])) { $w .= " AND p.$f = ?"; $pa[] = $_GET[$f]; }
    $q = db()->prepare("SELECT p.id, p.number, p.date, p.description, p.amount, p.vat_amount, p.total, p.receipt_ref, p.status, p.created_by, t.name AS account_name, a.code AS expense_code, a.name_en AS expense_name, a.name_ar AS expense_name_ar
                        FROM petty_expenses p JOIN treasury_accounts t ON t.id = p.account_id JOIN gl_accounts a ON a.id = p.expense_account_id WHERE $w ORDER BY p.id DESC LIMIT 300");
    $q->execute($pa);
    json_response(array_map(function ($r) { foreach (['amount', 'vat_amount', 'total'] as $f) $r[$f] = (float)$r[$f]; return $r; }, $q->fetchAll()));
}
if ($method === 'POST' && !$id) json_response(tr_petty_create($u, $body), 201);     // tr_petty_create: only the holder of that float or Finance
if ($method === 'POST' && $id && $act === 'decide') json_response(tr_petty_decide($u, $id, $body));
error_response('Not found', 404);
