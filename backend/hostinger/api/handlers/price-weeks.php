<?php
// The weekly pricing meeting (core/pricing.php).
//   GET  /price-weeks[?week_start=]     the board for next week (or the given one): history, estimates (all for the head, own for a buyer), suggestion
//   POST /price-weeks/estimates {week_start?, estimates:[{item_id, price_per_kg, market?, note?}]}      price-weeks.create (buyers)
//   POST /price-weeks/decide {week_start?, prices:[{item_id, price_per_kg, note?}], note?, reopen?}     price-weeks.approve (the purchasing head)
require_once __DIR__ . '/../core/pricing.php';
$u = $GLOBALS['auth_user']; $m = $GLOBALS['method']; $b = $GLOBALS['body']; $seg = $GLOBALS['parts'][1] ?? '';
if ($m === 'GET') json_response(pr_board($u, $_GET['week_start'] ?? null));
if ($m === 'POST' && $seg === 'estimates') json_response(pr_estimate($u, $b));
if ($m === 'POST' && $seg === 'decide') json_response(pr_decide($u, $b));
error_response('Not found', 404);
