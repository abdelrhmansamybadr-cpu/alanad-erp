<?php
// ─── Alanad ERP — department heads choose, per employee, which tabs of the department he works on (tests/phase25_test.php) ───
// The admin names the head(s) and the members of each department. A head (or the admin) ticks, for each member, the tabs he may use.
// No choice = every tab his role allows. The web hides the other tabs; the server refuses any change (create / edit / approve / delete)
// on what those tabs manage, so a hidden tab cannot be used by typing its address. Reading stays allowed: other screens need the lists.
require_once __DIR__ . '/notify.php';

/** each department's tabs and the resource each tab manages (keep in step with web/src/app/access.ts) */
const DEPT_TABS = [
    'accounting' => ['/accounting' => 'ap-invoices', '/accounting/invoices' => 'ap-invoices', '/accounting/payments' => 'ap-payments', '/accounting/receipts' => 'ar-receipts',
        '/accounting/credit-notes' => 'ar-credit-notes', '/accounting/treasury' => 'treasury', '/accounting/reconciliation' => 'treasury', '/accounting/petty-cash' => 'petty-cash',
        '/accounting/adjustments' => 'ar-refunds', '/accounting/followups' => 'ar-followups', '/accounting/payroll' => 'payroll-runs', '/accounting/assets' => 'fixed-assets',
        '/accounting/ledger' => 'gl-entries', '/accounting/account-ledger' => 'finance-reports', '/accounting/recurring' => 'recurring-journals', '/accounting/budgets' => 'budgets',
        '/accounting/statements' => 'finance-reports', '/accounting/reports' => 'finance-reports', '/accounting/closing' => 'finance-close', '/accounting/opening' => 'opening-balances'],
    'sales' => ['/sales' => 'client-orders', '/sales/inbound' => 'inbound-orders', '/sales/direct' => 'direct-sales', '/sales/clients' => 'client-overview', '/sales/intake-setup' => 'intake-setup', '/sales/shipments' => 'shipments', '/sales/invoices' => 'sales-invoices',
        '/sales/prices' => 'sales-prices', '/sales/recalls' => 'recalls'],
    'procurement' => ['/procurement' => 'purchase-orders', '/procurement/requests' => 'purchase-requests', '/procurement/purchase-orders' => 'purchase-orders',
        '/procurement/sourcing' => 'sourcing', '/procurement/my-buying' => 'sourcing', '/procurement/pricing' => 'price-weeks', '/procurement/market' => 'market-purchases',
        '/procurement/entry-permits' => 'entry-permits', '/procurement/fleet' => 'vehicles', '/procurement/suppliers' => 'suppliers', '/procurement/prices' => 'supplier-prices'],
    'inventory' => ['/inventory' => 'stock', '/inventory/products' => 'items', '/inventory/warehouses' => 'cold-rooms', '/inventory/use-first' => 'stock', '/inventory/adjustments' => 'stock',
        '/inventory/movements' => 'stock', '/inventory/receiving' => 'deliveries', '/inventory/sorting' => 'sorting-runs', '/inventory/returns' => 'supplier-returns'],
    'production' => ['/production' => 'prep-orders', '/production/queue' => 'prep-orders', '/production/specs' => 'prep-specs', '/production/packing' => 'pack-orders', '/production/food-safety' => 'haccp-logs', '/production/reports' => 'production-reports'],
    'hr' => ['/hr' => 'hr-expiry', '/hr/employees' => 'employees', '/hr/leave' => 'hr-leaves', '/hr/expiry' => 'hr-expiry'],
];

function da_dept(string $d): string { if (!isset(DEPT_TABS[$d])) error_response('Unknown department', 422); return $d; }
function da_is_admin(array $u): bool { return permission_allows($u['permissions'], 'admin', 'manage'); }
function da_heads_of(int $cid, int $userId): array {
    $q = db()->prepare('SELECT dept_key FROM department_heads WHERE company_id = ? AND user_id = ?'); $q->execute([$cid, $userId]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}
function da_can_manage(array $u, string $dept): void {
    if (da_is_admin($u)) return;
    if (!in_array($dept, da_heads_of((int)$u['company_id'], (int)$u['user_id']), true)) error_response('Only the head of this department (or the admin) decides its tabs', 403);
}

/** {dept: [allowed paths]} for this user — only departments where a choice was made */
function da_limits(int $cid, int $userId): array {
    $q = db()->prepare('SELECT dept_key, allowed_tabs FROM department_members WHERE company_id = ? AND user_id = ? AND allowed_tabs IS NOT NULL'); $q->execute([$cid, $userId]);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[$r['dept_key']] = json_decode($r['allowed_tabs'], true) ?: [];
    return $out;
}
/** pipeline: refuse a change on a resource whose every tab in a limited department is switched off for this user */
function da_enforce(array $u, string $resource, string $action): void {
    if (in_array($action, ['view', 'lookup'], true) || da_is_admin($u)) return;
    foreach (da_limits((int)$u['company_id'], (int)$u['user_id']) as $dept => $allowed) {
        $tabs = DEPT_TABS[$dept] ?? [];
        $hits = array_keys(array_filter($tabs, fn($r) => $r === $resource));
        if ($hits && !array_intersect($hits, $allowed)) error_response('Your department head has not given you this work (' . $resource . ')', 403);
    }
}

/** what a head (or the admin) manages: departments, their members and each member's tabs */
function da_overview(array $u): array {
    $cid = (int)$u['company_id'];
    $depts = da_is_admin($u) ? array_keys(DEPT_TABS) : da_heads_of($cid, (int)$u['user_id']);
    $out = [];
    $heads = db()->prepare('SELECT u.id, u.name, u.email FROM department_heads h JOIN users u ON u.id = h.user_id WHERE h.company_id = ? AND h.dept_key = ?');
    $mem = db()->prepare('SELECT u.id, u.name, u.email, m.allowed_tabs, r.name_en AS role_name, r.name_ar AS role_name_ar FROM department_members m JOIN users u ON u.id = m.user_id LEFT JOIN roles r ON r.id = u.role_id WHERE m.company_id = ? AND m.dept_key = ? ORDER BY u.name');
    foreach ($depts as $d) {
        $heads->execute([$cid, $d]); $mem->execute([$cid, $d]);
        $out[] = ['dept' => $d, 'tabs' => array_keys(DEPT_TABS[$d]), 'heads' => $heads->fetchAll(),
                  'members' => array_map(fn($m) => ['id' => (int)$m['id'], 'name' => $m['name'], 'email' => $m['email'], 'role' => $m['role_name'], 'role_ar' => $m['role_name_ar'],
                                                    'allowed_tabs' => $m['allowed_tabs'] === null ? null : json_decode($m['allowed_tabs'], true)], $mem->fetchAll())];
    }
    $users = [];
    if (da_is_admin($u)) { $q = db()->prepare('SELECT u.id, u.name, u.email FROM users u LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ? WHERE u.is_active = 1 AND (u.company_id = ? OR uc.company_id IS NOT NULL) ORDER BY u.name'); $q->execute([$cid, $cid]); $users = $q->fetchAll(); }
    return ['is_admin' => da_is_admin($u), 'departments' => $out, 'users' => $users];
}
function da_user_in_company(int $cid, int $userId): void {
    $q = db()->prepare('SELECT 1 FROM users u LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ? WHERE u.id = ? AND (u.company_id = ? OR uc.company_id IS NOT NULL)'); $q->execute([$cid, $userId, $cid]);
    if (!$q->fetchColumn()) error_response('User not found in this company', 422);
}
/** admin: who heads a department and who works in it */
function da_set_people(array $u, string $dept, array $b): array {
    if (!da_is_admin($u)) error_response('Only the admin names heads and members', 403);
    $cid = (int)$u['company_id']; da_dept($dept);
    $heads = array_values(array_unique(array_map('intval', (array)($b['heads'] ?? []))));
    $members = array_values(array_unique(array_map('intval', (array)($b['members'] ?? []))));
    foreach (array_merge($heads, $members) as $id) da_user_in_company($cid, $id);
    db()->beginTransaction();
    try {
        db()->prepare('DELETE FROM department_heads WHERE company_id = ? AND dept_key = ?')->execute([$cid, $dept]);
        foreach ($heads as $h) db()->prepare('INSERT INTO department_heads (company_id, dept_key, user_id) VALUES (?,?,?)')->execute([$cid, $dept, $h]);
        $keep = $members ?: [0];
        db()->prepare('DELETE FROM department_members WHERE company_id = ? AND dept_key = ? AND user_id NOT IN (' . implode(',', $keep) . ')')->execute([$cid, $dept]);
        foreach ($members as $m) db()->prepare('INSERT IGNORE INTO department_members (company_id, dept_key, user_id, set_by) VALUES (?,?,?,?)')->execute([$cid, $dept, $m, $u['user_id']]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return da_overview($u);
}
/** head (or admin): the tabs this member works on; null / missing = all his role allows */
function da_set_tabs(array $u, string $dept, int $userId, mixed $tabs): array {
    $cid = (int)$u['company_id']; da_dept($dept); da_can_manage($u, $dept);
    $q = db()->prepare('SELECT 1 FROM department_members WHERE company_id = ? AND dept_key = ? AND user_id = ?'); $q->execute([$cid, $dept, $userId]);
    if (!$q->fetchColumn()) error_response('This employee is not a member of the department', 422);
    if ($userId === (int)$u['user_id'] && !da_is_admin($u)) error_response('A head does not limit his own tabs', 422);
    $val = null;
    if ($tabs !== null) {
        if (!is_array($tabs)) error_response('tabs must be a list of tab paths (or null for all)', 422);
        $bad = array_diff($tabs, array_keys(DEPT_TABS[$dept]));
        if ($bad) error_response('Unknown tab: ' . implode(', ', $bad), 422);
        $val = json_encode(array_values(array_unique($tabs)));
    }
    db()->prepare('UPDATE department_members SET allowed_tabs = ?, set_by = ? WHERE company_id = ? AND dept_key = ? AND user_id = ?')->execute([$val, $u['user_id'], $cid, $dept, $userId]);
    nt_send([$userId], 'tabs', 'Your work tabs changed', 'Your department head updated the tabs you work on in ' . $dept . '.', ['dept' => $dept]);
    return da_overview($u);
}
