<?php
// Every client company and everything about one (core/client_overview.php).
//   GET /client-overview[?from=&to=]        GET /client-overview/{customer_id}[?from=&to=]
require_once __DIR__ . '/../core/client_overview.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $seg = $GLOBALS['parts'][1] ?? '';
$from = !empty($_GET['from']) ? fin_date($_GET['from'], 'from') : null; $to = !empty($_GET['to']) ? fin_date($_GET['to'], 'to') : null;
if ($GLOBALS['method'] === 'GET' && ctype_digit($seg)) json_response(cv_detail($cid, (int)$seg, $from, $to));
if ($GLOBALS['method'] === 'GET') json_response(cv_list($cid, $from, $to));
error_response('Not found', 404);
