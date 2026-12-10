<?php
// Customer follow-ups (dunning): who is overdue, by how much and since when, with the reminder history (core/fin_parity.php).
//   GET  /ar-followups                       overdue customers with a suggested level (1 friendly, 2 firm, 3 final / stop deliveries)
//   POST /ar-followups {customer_id, level, channel: letter|email|phone|whatsapp|visit, note?}     logs a reminder, returns the history
require_once __DIR__ . '/../core/fin_parity.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id'];
if ($GLOBALS['method'] === 'GET') json_response(fp_followups($cid));
if ($GLOBALS['method'] === 'POST') json_response(fp_followup_log($u, $GLOBALS['body']), 201);
error_response('Not found', 404);
