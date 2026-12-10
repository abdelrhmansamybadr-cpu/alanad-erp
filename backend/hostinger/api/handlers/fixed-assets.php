<?php
// Fixed assets (rules in core/assets_payroll.php). Buying, depreciating and disposing need fixed-assets.approve (Finance).
//   GET  /fixed-assets            GET /fixed-assets/{id}          GET /fixed-assets/runs     depreciation runs
//   POST /fixed-assets {name, category?, acquired_on?, cost, salvage?, life_months, paid_from: bank|payable|opening, account_id? (bank)}
//   POST /fixed-assets/depreciate {period: YYYY-MM}
//   POST /fixed-assets/{id}/dispose {date?, proceeds?, account_id? (bank, when sold)}
require_once __DIR__ . '/../core/assets_payroll.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$seg = $parts[1] ?? ''; $id = ctype_digit($seg) ? (int)$seg : 0; $act = $parts[2] ?? '';
if ($method === 'GET' && $seg === 'runs') { $q = db()->prepare('SELECT * FROM depreciation_runs WHERE company_id = ? ORDER BY period DESC'); $q->execute([$cid]); json_response($q->fetchAll()); }
if ($method === 'GET' && $id) json_response(fa_row($cid, $id));
if ($method === 'GET') json_response(fa_list($cid));
if ($method === 'POST' && $seg === 'depreciate') json_response(fa_depreciate($u, $body), 201);
if ($method === 'POST' && $id && $act === 'dispose') json_response(fa_dispose($u, $id, $body));
if ($method === 'POST' && $seg === '') json_response(fa_create($u, $body), 201);
error_response('Not found', 404);
