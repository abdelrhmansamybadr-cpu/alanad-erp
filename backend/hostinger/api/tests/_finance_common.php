<?php
// Shared by the finance suites 21-23: HTTP + checks, users (accountant / two managers / viewer / plain user), a stocked item, and a factory
// that issues real sales invoices (pack → ship → load → invoice). Usage: require __DIR__ . '/_finance_common.php';
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8200/api', '/');
$pdo  = new PDO($argv[2] ?? 'mysql:host=127.0.0.1;port=3410;dbname=alanad_fresh;charset=utf8mb4', $argv[3] ?? 'root', $argv[4] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pass = 0; $fail = 0; $fails = [];
function http(string $m, string $path, ?array $body = null, ?string $tok = null, ?int $company = null, ?int $branch = null, bool $raw = false): array {
    global $base;
    $ch = curl_init($base . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) $h[] = "Authorization: Bearer $tok";
    if ($company) $h[] = "X-Company-Id: $company";
    if ($branch) $h[] = "X-Branch-Id: $branch";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = curl_exec($ch); $st = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['status' => $st, 'json' => $raw ? null : json_decode($out, true), 'raw' => $out];
}
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail, $fails;
    if ($ok) { $pass++; echo "  ok   $name\n"; } else { $fail++; $fails[] = $name; echo "  FAIL $name $detail\n"; }
}
function login(string $e, string $p): ?string { return http('POST', '/auth/login', ['email' => $e, 'password' => $p])['json']['token'] ?? null; }
function finish(): void { global $pass, $fail, $fails; echo "\n------------------------------------\n$pass passed, $fail failed\n"; foreach ($fails as $f) echo "  - $f\n"; exit($fail ? 1 : 0); }
$near = fn($a, $b) => abs((float)$a - (float)$b) < 0.006;

$u = substr((string)time(), -6) . random_int(10, 99);
$admin = login('admin@manzuma.com', 'password');
$role = fn(string $k) => (int)$pdo->query("SELECT id FROM roles WHERE role_key = '$k' AND company_id IS NULL")->fetchColumn();
$mk = function (string $p, int $r) use ($admin, $u) { http('POST', '/users', ['name' => "$p $u", 'email' => "{$p}_$u@x.com", 'password' => 'Strong-Pass-123', 'role_id' => $r], $admin); return login("{$p}_$u@x.com", 'Strong-Pass-123'); };
$acct = $mk('fa', $role('sales_accountant')); $mgr = $mk('fm', 2); $mgr2 = $mk('fn', 2); $viewer = $mk('fv', 4); $plain = $mk('fu', 3);
$uid = fn(string $p) => (int)$pdo->query("SELECT id FROM users WHERE email = '{$p}_$u@x.com'")->fetchColumn();
$set = fn(array $s) => http('PUT', '/settings', $s, $admin);
$set(['dispatch.require_invoice_before_exit' => false, 'dispatch.require_load_check' => false, 'finance.vat_rate_pct' => 15, 'finance.closed_until' => '',
      'finance.receipt_approval' => true, 'finance.purchase_list_auto_approve' => true, 'finance.purchase_list_auto_limit' => 0, 'finance.purchase_list_default_terms' => 'end_of_month', 'production.results_need_store' => false, 'production.destroy_needs_store' => false, 'finance.transfer_approval' => true, 'finance.petty_approval' => true, 'finance.credit_check' => 'off']);
$pdo->exec("UPDATE companies SET vat_number = '300000000000003', legal_name = 'Al Anad National Co' WHERE id = 1");
$B1 = (int)http('POST', '/company-branches', ['code' => "FB$u", 'name_en' => "Fin branch $u"], $admin)['json']['id'];
$tom = http('POST', '/items', ['code' => "FT$u", 'name' => "Fin Tomato $u", 'shelf_life_days' => 7], $admin)['json']['id'];
$wh = http('POST', '/warehouses', ['code' => "FW$u", 'name' => "Fin WH $u", 'type' => 'cold', 'branch_id' => $B1], $admin)['json']['id'];
$room = http('POST', '/cold-rooms', ['warehouse_id' => $wh, 'code' => "FR$u", 'name' => "Fin room $u", 'temp_min' => 2, 'temp_max' => 8], $admin)['json']['id'];
http('POST', '/stock/receive', ['item_id' => $tom, 'qty' => 3000, 'cold_room_id' => $room, 'expiry_date' => date('Y-m-d', strtotime('+6 days')), 'batch_no' => "FA$u", 'grade' => 'A', 'unit_cost' => 3.0], $admin, null, $B1);
http('POST', '/sales-prices', ['item_id' => $tom, 'grade' => 'A', 'price_per_kg' => 5.00], $admin);
$cust = http('POST', '/customers', ['name' => "Fin Client $u", 'code' => "FC$u", 'tax_id' => '300000000000003'], $admin)['json']['id'];
$invoice = function (int $c, float $kg) use ($admin, $acct, $tom, $B1) {
    $k = http('POST', '/pack-orders', ['item_id' => $tom, 'required_kg' => $kg, 'customer_id' => $c, 'branch_id' => $B1], $admin)['json']['id'];
    http('POST', "/pack-orders/$k/decide", ['box_kg' => 2], $admin); http('POST', "/pack-orders/$k/start", null, $admin);
    $units = http('POST', "/pack-orders/$k/pack", ['boxes_packed' => (int)round($kg / 2)], $admin)['json']['units'] ?? [];
    $pal = array_values(array_filter($units, fn($x) => $x['kind'] === 'pallet'));
    $s = (int)http('POST', '/shipments', ['unit_ids' => $pal ? [$pal[0]['id']] : array_column($units, 'id'), 'customer_id' => $c], $admin)['json']['id'];
    http('POST', "/shipments/$s/load", ['codes' => []], $admin);
    return http('POST', "/shipments/$s/invoice", [], $acct)['json']['invoice'] ?? [];
};
/** an account balance by code, from the trial balance */
$tb = function (string $code) use ($admin) { foreach (http('GET', '/finance-reports/trial-balance', null, $admin)['json']['rows'] as $r) if ($r['code'] === $code) return (float)$r['balance']; return 0.0; };
$acctId = fn(string $key) => (int)$pdo->query("SELECT id FROM gl_accounts WHERE company_id = 1 AND system_key = '$key'")->fetchColumn();
