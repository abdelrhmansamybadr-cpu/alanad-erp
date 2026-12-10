<?php
// Suite 25: department heads choose, per employee, which tabs of their department he works on.
//   php hostinger/api/tests/phase25_test.php http://127.0.0.1:8200/api  mysql-dsn user pass
require __DIR__ . '/_finance_common.php';
$head = $mgr; $headId = $uid('fm'); $emp = $mgr2; $empId = $uid('fn');
$pdo->exec("DELETE FROM department_heads WHERE company_id = 1 AND dept_key = 'accounting'");

echo "\n== the admin names the head and the members\n";
check('only the admin names heads and members (403 for a manager)', http('PUT', '/team-access/accounting/people', ['heads' => [$headId], 'members' => [$empId]], $head)['status'] === 403);
check('a user who heads nothing cannot open the page (403)', http('GET', '/team-access', null, $viewer)['status'] === 403);
$p = http('PUT', '/team-access/accounting/people', ['heads' => [$headId], 'members' => [$empId, $uid('fa')]], $admin);
$acc = array_values(array_filter($p['json']['departments'] ?? [], fn($d) => $d['dept'] === 'accounting'))[0] ?? null;
check('finance has a head and two members', $p['status'] === 200 && count($acc['heads']) === 1 && count($acc['members']) === 2, json_encode($p['json']['error'] ?? null));
check('an unknown department is refused (422)', http('PUT', '/team-access/space/people', ['heads' => []], $admin)['status'] === 422);

echo "\n== the head chooses the tabs of each member\n";
$o = http('GET', '/team-access', null, $head)['json'];
check('the head sees only his department', count($o['departments']) === 1 && $o['departments'][0]['dept'] === 'accounting' && !$o['is_admin']);
check('an unknown tab is refused (422)', http('PUT', "/team-access/accounting/members/$empId", ['tabs' => ['/accounting/nowhere']], $head)['status'] === 422);
check('the head does not limit himself (422 — he is not a member) and another department is not his (403)', http('PUT', "/team-access/accounting/members/$headId", ['tabs' => []], $head)['status'] === 422
    && http('PUT', "/team-access/sales/members/$empId", ['tabs' => []], $head)['status'] === 403);
$s = http('PUT', "/team-access/accounting/members/$empId", ['tabs' => ['/accounting/receipts', '/accounting/reports']], $head);
check('the head gives the employee only customer receipts and reports', $s['status'] === 200);
$me = http('GET', '/me', null, $emp)['json'];
check('the employee\'s /me carries the choice (the web hides the other finance tabs)', ($me['tab_limits']['accounting'] ?? null) === ['/accounting/receipts', '/accounting/reports'], json_encode($me['tab_limits'] ?? null));
check('he is told in his notifications', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = $empId AND type = 'tabs'")->fetchColumn() >= 1);

echo "\n== the server holds to it\n";
$sup = (int)$pdo->query("SELECT id FROM suppliers WHERE company_id = 1 ORDER BY id LIMIT 1")->fetchColumn();
$x = http('POST', '/ap-payments', ['supplier_id' => $sup, 'amount' => 10, 'on_account' => true], $emp);
check('a supplier payment (a tab he was not given) is refused (403)', $x['status'] === 403 && str_contains($x['json']['error'] ?? '', 'department head'), json_encode($x['json']));
check('a manual journal entry is refused too (403)', http('POST', '/gl-entries', ['description' => 'x', 'lines' => []], $emp)['status'] === 403);
check('lists stay readable for other screens (200)', http('GET', '/ap-payments', null, $emp)['status'] === 200);
$I = $invoice($cust, 50);
$r = http('POST', '/ar-receipts', ['customer_id' => $cust, 'amount' => 10], $emp);
check('a customer receipt (his tab) goes through (201)', $r['status'] === 201, json_encode($r['json']));
check('other departments are not affected by the finance choice (a client order still works)', http('POST', '/client-orders', ['customer_id' => $cust, 'lines' => [['item_id' => $tom, 'qty_kg' => 1]]], $emp)['status'] === 201);
http('PUT', "/team-access/accounting/members/$empId", ['tabs' => null], $head);
check('back to "all his role allows": the payment works again', http('POST', '/ap-payments', ['supplier_id' => $sup, 'amount' => 10, 'on_account' => true], $emp)['status'] === 201);
check('the admin can set any member\'s tabs too', http('PUT', "/team-access/accounting/members/$empId", ['tabs' => ['/accounting/receipts']], $admin)['status'] === 200);
http('PUT', "/team-access/accounting/members/$empId", ['tabs' => null], $admin);
finish();
