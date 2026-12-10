<?php
// Closing (rules in core/closing.php). finance-close.approve closes periods, closes the year and files VAT; finance-close.reopen reopens (the admin).
//   GET  /finance-close                       closed_until and the close / reopen log
//   GET  /finance-close/checks?to=            the checklist for closing up to a date
//   POST /finance-close/close {to, confirm?, note?}      409 with the checklist when there are open points and no confirm
//   POST /finance-close/reopen {to?, reason}
//   POST /finance-close/year-end {year}
//   GET  /finance-close/vat-preview?from=&to=  GET /finance-close/vat-returns    POST /finance-close/vat-returns {from, to, reference?}
//   POST /finance-close/vat-returns/{id}/pay {account_id, date?, reference?}
//   GET  /finance-close/zakat?year=  (preview)   GET /finance-close/zakat   POST /finance-close/zakat {year, amount?}   POST /finance-close/zakat/{id}/pay {account_id, date?}
//   GET  /finance-close/eosb?as_of=   POST /finance-close/eosb {as_of}     end-of-service provision brought to what the law requires
require_once __DIR__ . '/../core/closing.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$what = $parts[1] ?? ''; $id = isset($parts[2]) && ctype_digit($parts[2]) ? (int)$parts[2] : 0; $act = $parts[3] ?? '';

if ($method === 'GET' && $what === '') json_response(cl_status($cid));
if ($method === 'GET' && $what === 'checks') json_response(cl_checks($cid, fin_date($_GET['to'] ?? date('Y-m-d', strtotime('-1 day')), 'to')));
if ($method === 'POST' && $what === 'close') json_response(cl_close($u, $body));
if ($method === 'POST' && $what === 'reopen') json_response(cl_reopen($u, $body));
if ($method === 'POST' && $what === 'year-end') json_response(cl_year_close($u, $body), 201);
if ($method === 'GET' && $what === 'vat-preview') json_response(cl_vat_figures($cid, fin_date($_GET['from'] ?? '', 'from'), fin_date($_GET['to'] ?? '', 'to')));
if ($what === 'zakat' || $what === 'eosb') require_once __DIR__ . '/../core/fin_parity.php';
if ($method === 'GET' && $what === 'zakat' && $id === 0 && isset($_GET['year'])) json_response(fp_zakat_preview($cid, (int)$_GET['year']));
if ($method === 'GET' && $what === 'zakat') { $q = db()->prepare('SELECT * FROM zakat_assessments WHERE company_id = ? ORDER BY year DESC'); $q->execute([$cid]); json_response($q->fetchAll()); }
if ($method === 'POST' && $what === 'zakat' && !$id) json_response(fp_zakat_book($u, $body), 201);
if ($method === 'POST' && $what === 'zakat' && $id && $act === 'pay') json_response(fp_zakat_pay($u, $id, $body));
if ($method === 'GET' && $what === 'eosb') json_response(fp_eosb_preview($cid, fin_date($_GET['as_of'] ?? date('Y-m-d'), 'as_of')));
if ($method === 'POST' && $what === 'eosb') json_response(fp_eosb_book($u, $body), 201);
if ($what === 'vat-returns') {
    if ($method === 'GET' && $id) json_response(cl_vat_row($cid, $id));
    if ($method === 'GET') {
        $q = db()->prepare('SELECT * FROM vat_returns WHERE company_id = ? ORDER BY period_from DESC LIMIT 100'); $q->execute([$cid]);
        json_response(array_map(function ($r) { foreach (['output_vat', 'input_vat', 'net'] as $f) $r[$f] = (float)$r[$f]; return $r; }, $q->fetchAll()));
    }
    if ($method === 'POST' && !$id) json_response(cl_vat_file($u, $body), 201);
    if ($method === 'POST' && $id && $act === 'pay') json_response(cl_vat_pay($u, $id, $body));
}
error_response('Not found', 404);
