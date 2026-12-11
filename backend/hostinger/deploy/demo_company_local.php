<?php
// Build the training company on the LOCAL test rig:  php demo_company_local.php http://127.0.0.1:8200/api "mysql:host=127.0.0.1;port=3410;dbname=alanad_fresh;charset=utf8mb4" root ""
require __DIR__ . '/demo_company_lib.php';
[$_, $api, $dsn, $user, $pass] = $argv + [null, null, null, 'root', ''];
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$login = function (string $e, string $p) use ($api) {
    $ch = curl_init("$api/auth/login");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['email' => $e, 'password' => $p])]);
    return json_decode(curl_exec($ch), true)['token'] ?? null;
};
$admin = $login('admin@manzuma.com', 'password');
// a manager of the main company (a different person, so "the one who did it cannot approve it" still holds)
$mgrId = (int)$pdo->query("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_key = 'manager' AND u.company_id = 1 AND u.is_active = 1 ORDER BY u.id LIMIT 1")->fetchColumn();
$pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?")->execute([password_hash('Local-Demo-123', PASSWORD_BCRYPT), $mgrId]);   // local throw-away DB only
$mgr = $login((string)$pdo->query("SELECT email FROM users WHERE id = $mgrId")->fetchColumn(), 'Local-Demo-123');
$grant = array_merge([(int)$pdo->query("SELECT id FROM users WHERE email = 'admin@manzuma.com'")->fetchColumn(), $mgrId]);
try { foreach (demo_build($pdo, $api, $admin, $mgr, $grant) as $l) echo "$l\n"; }
catch (Throwable $e) { echo 'ERROR: ', $e->getMessage(), "\n"; exit(1); }
