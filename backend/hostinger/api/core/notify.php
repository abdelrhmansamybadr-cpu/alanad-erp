<?php
// ─── Alanad ERP — who should hear about it, and secrets kept encrypted ───
require_once __DIR__ . '/workflow.php';
if (!function_exists('permission_allows')) require_once __DIR__ . '/pipeline.php';   // also when run from the cron (no request pipeline)

/** active users of the company whose role grants $resource.$action (wildcards included), optionally only heads / members of a department */
function nt_users_with(int $cid, string $resource, string $action): array {
    $q = db()->prepare('SELECT DISTINCT u.id, u.role_id FROM users u LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ?
                        WHERE u.is_active = 1 AND (u.company_id = ? OR uc.company_id IS NOT NULL)');
    $q->execute([$cid, $cid]);
    $perm = db()->prepare('SELECT permission FROM role_permissions WHERE role_id = ?');
    $out = [];
    foreach ($q->fetchAll() as $r) {
        if (!$r['role_id']) continue;
        $perm->execute([$r['role_id']]);
        if (permission_allows($perm->fetchAll(PDO::FETCH_COLUMN), $resource, $action)) $out[] = (int)$r['id'];
    }
    return $out;
}
/** one notification per person (the bell in the top bar); $data carries where to open it */
function nt_send(array $userIds, string $type, string $title, string $body, array $data = []): int {
    $ins = db()->prepare('INSERT INTO notifications (user_id, type, title, body, data) VALUES (?,?,?,?,?)');
    $n = 0;
    foreach (array_unique(array_map('intval', $userIds)) as $id) { if ($id > 0) { $ins->execute([$id, $type, mb_substr($title, 0, 255), $body, json_encode($data, JSON_UNESCAPED_UNICODE)]); $n++; } }
    return $n;
}
function nt_to_permission(int $cid, string $resource, string $action, string $type, string $title, string $body, array $data = [], int $exceptUser = 0): int {
    return nt_send(array_diff(nt_users_with($cid, $resource, $action), [$exceptUser]), $type, $title, $body, $data);
}

// ─── secrets (mailbox password, AI key): AES-256-GCM with the server's JWT secret; never sent back in clear ───
function sc_key(): string { return hash('sha256', 'alanad-secrets|' . (defined('JWT_SECRET') ? JWT_SECRET : 'dev'), true); }
function sc_set(int $cid, string $key, string $value, int $userId): void {
    $iv = random_bytes(12); $tag = '';
    $enc = openssl_encrypt($value, 'aes-256-gcm', sc_key(), OPENSSL_RAW_DATA, $iv, $tag);
    db()->prepare('INSERT INTO company_secrets (company_id, secret_key, value_enc, updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), updated_by = VALUES(updated_by)')
        ->execute([$cid, $key, base64_encode($iv . $tag . $enc), $userId]);
}
function sc_get(int $cid, string $key): ?string {
    $q = db()->prepare('SELECT value_enc FROM company_secrets WHERE company_id = ? AND secret_key = ?'); $q->execute([$cid, $key]);
    $v = $q->fetchColumn();
    if ($v === false) return null;
    $raw = base64_decode((string)$v);
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', sc_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? null : $out;
}
function sc_is_set(int $cid, string $key): bool { return sc_get($cid, $key) !== null && sc_get($cid, $key) !== ''; }
