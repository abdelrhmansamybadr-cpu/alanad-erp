"""Build the TRAINING company on the LIVE site, once (demo_company_lib.php). Runs through a temporary PHP file that deletes itself,
like the migrations. No password is used: the temporary file signs short-lived tokens for the main admin and the demo manager with
the site's own key. The real company is not touched; admins and the @alanad-demo.com accounts may switch to the training company.
   FTP_PW='...' python seed_demo_company.py"""
import io, secrets, sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
import deploy

HERE = Path(__file__).resolve().parent
LIB = (HERE / "demo_company_lib.php").read_text(encoding="utf-8").replace("<?php", "", 1)
RUN = r"""<?php
if (($_GET['k'] ?? '') !== '__K__') { http_response_code(404); exit; }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(600);
__LIB__
require __DIR__ . '/api/config.php';
require __DIR__ . '/api/helpers.php';
$pdo = new PDO('mysql:host=127.0.0.1;dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$main = (int)($pdo->query("SELECT id FROM companies WHERE name_en LIKE 'Al Anad%' ORDER BY id LIMIT 1")->fetchColumn() ?: $pdo->query("SELECT id FROM companies ORDER BY id LIMIT 1")->fetchColumn());
$pick = function (string $sql) use ($pdo) { $r = $pdo->query($sql)->fetch(); if (!$r) { echo "MISSING: $sql\n"; exit; } return $r; };
$adm = $pick("SELECT u.id, u.email, u.role FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_key = 'admin' AND u.company_id = $main AND u.is_active = 1 ORDER BY u.id LIMIT 1");
$mgr = $pick("SELECT u.id, u.email, u.role FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_key = 'manager' AND u.company_id = $main AND u.is_active = 1 AND u.id <> {$adm['id']} ORDER BY u.email LIKE '%alanad-demo%' DESC, u.id LIMIT 1");
$tok = fn($u) => jwt_encode(['user_id' => (int)$u['id'], 'email' => $u['email'], 'role' => $u['role']]);
$grant = $pdo->query("SELECT u.id FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.is_active = 1 AND u.company_id = $main AND (r.role_key = 'admin' OR u.email LIKE '%@alanad-demo.com')")->fetchAll(PDO::FETCH_COLUMN);
echo "main company $main; acting admin {$adm['id']}, approving manager {$mgr['id']}\n";
try { foreach (demo_build($pdo, 'https://erpsaudi.quadrotechs.com/api', $tok($adm), $tok($mgr), $grant) as $l) echo "$l\n"; }
catch (Throwable $e) { echo 'ERROR: ', $e->getMessage(), "\n"; }
@unlink(__FILE__);
"""
key = secrets.token_hex(10)
php = RUN.replace("__K__", key).replace("__LIB__", LIB)   # the library first: its constants must exist before demo_build runs
f = deploy.ftp()
name = f"_demo_{key}.php"
f.storbinary(f"STOR {deploy.ROOT}/{name}", io.BytesIO(php.encode("utf-8")))
try:
    print(deploy.call(f"{deploy.SITE}/{name}?k={key}").strip())
finally:
    try: f.delete(f"{deploy.ROOT}/{name}")
    except Exception: pass
    print("leftovers:", [n for n in f.nlst(deploy.ROOT) if key in n])
