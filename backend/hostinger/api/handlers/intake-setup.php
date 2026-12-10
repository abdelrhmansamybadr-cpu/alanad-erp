<?php
// Set-up of the client orders by e-mail (core/intake.php): customer profiles (sender addresses, margin, box weight, contract), unit weights,
// the orders mailbox and the AI reader. Reading needs intake-setup.view, changing needs intake-setup.edit (secrets: the admin only).
//   GET /intake-setup      PUT /intake-setup/profile {customer_id, sender_emails, target_margin_pct, default_box_kg, contract_ref, contract_notes, is_active}
//   PUT /intake-setup/weight {customer_id?, item_id?, unit, kg_per_unit}      DELETE /intake-setup/weight/{id}      DELETE /intake-setup/alias/{id}
//   PUT /intake-setup/mailbox {host, port, user, folder, password?}          PUT /intake-setup/ai {api_key?, model?}
require_once __DIR__ . '/../core/intake.php';
require_once __DIR__ . '/../core/order_reader.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $m = $GLOBALS['method']; $b = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$seg = $parts[1] ?? ''; $id = (int)($parts[2] ?? 0);
$admin = permission_allows($u['permissions'], 'admin', 'manage');
if ($m === 'GET') json_response(ix_setup($cid));
if ($m === 'PUT' && $seg === 'profile') json_response(ix_save_profile($u, $b));
if ($m === 'PUT' && $seg === 'weight') json_response(ix_save_weight($u, $b));
if ($m === 'DELETE' && $seg === 'weight' && $id) { db()->prepare('DELETE FROM intake_unit_weights WHERE id = ? AND company_id = ?')->execute([$id, $cid]); json_response(ix_setup($cid)); }
if ($m === 'DELETE' && $seg === 'alias' && $id) { db()->prepare('DELETE FROM intake_aliases WHERE id = ? AND company_id = ?')->execute([$id, $cid]); json_response(ix_setup($cid)); }
if ($m === 'PUT' && in_array($seg, ['mailbox', 'ai'], true)) {
    if (!$admin) error_response('Only the admin sets the mailbox and the AI key', 403);
    $set = db()->prepare("UPDATE settings SET setting_value = ? WHERE company_id = ? AND setting_key = ?");
    if ($seg === 'mailbox') {
        foreach (['host' => 'intake.mail_host', 'port' => 'intake.mail_port', 'user' => 'intake.mail_user', 'folder' => 'intake.mail_folder'] as $k => $s) if (isset($b[$k])) $set->execute([mb_substr(trim((string)$b[$k]), 0, 255), $cid, $s]);
        if (!empty($b['password'])) sc_set($cid, 'mail_password', (string)$b['password'], (int)$u['user_id']);
    } else {
        if (!empty($b['api_key'])) { if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', trim($b['api_key']))) error_response('That does not look like an Anthropic API key (sk-ant-…)', 422); sc_set($cid, 'anthropic_api_key', trim($b['api_key']), (int)$u['user_id']); }
        if (!empty($b['model'])) $set->execute([mb_substr(trim($b['model']), 0, 80), $cid, 'ai.model']);
    }
    json_response(ix_setup($cid));
}
error_response('Not found', 404);
