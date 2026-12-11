<?php
// The TRAINING company: a separate company full of made-up orders, each stopped at a different station of the order road,
// so a new employee (or the owner) can switch to it and see every screen with something in it. The real company is never touched.
// Everything goes through the real API (the same rules as real work), so the data is consistent. Run once; it refuses to run twice.
//   demo_build($pdo, $api, $adminToken, $managerToken, $grantUserIds) → summary lines
const DEMO_NAME_EN = 'Training company (demo)';
const DEMO_NAME_AR = 'شركة التدريب (بيانات تجريبية)';

function demo_http(string $api, string $m, string $path, ?array $body, string $tok, ?int $company, ?int $branch = null): array {
    $ch = curl_init($api . $path);
    $h = ['Content-Type: application/json', "Authorization: Bearer $tok"];
    if ($company) $h[] = "X-Company-Id: $company";
    if ($branch) $h[] = "X-Branch-Id: $branch";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = curl_exec($ch); $st = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$out, true);
    if ($st >= 400 || $st === 0) throw new RuntimeException("$m $path → $st " . substr((string)$out, 0, 300));
    return is_array($j) ? $j : [];
}

function demo_build(PDO $pdo, string $api, string $admin, string $mgr, array $grant): array {
    $log = [];
    $ex = $pdo->prepare('SELECT id FROM companies WHERE name_en = ?'); $ex->execute([DEMO_NAME_EN]);
    if ($id = $ex->fetchColumn()) return ["the training company already exists (id $id): nothing done"];

    $C = (int)demo_http($api, 'POST', '/companies', ['name_en' => DEMO_NAME_EN, 'name_ar' => DEMO_NAME_AR, 'currency' => 'SAR'], $admin, null)['id'];
    $add = $pdo->prepare('INSERT IGNORE INTO user_companies (user_id, company_id) VALUES (?, ?)');
    foreach (array_unique(array_map('intval', $grant)) as $uid) $add->execute([$uid, $C]);
    $B = (int)$pdo->query("SELECT id FROM company_branches WHERE company_id = $C AND is_main = 1")->fetchColumn();
    $log[] = "company $C (branch $B), opened to " . count($grant) . ' users';
    $A = fn(string $m, string $p, ?array $b = null) => demo_http($api, $m, $p, $b, $admin, $C, $B);
    $M = fn(string $m, string $p, ?array $b = null) => demo_http($api, $m, $p, $b, $mgr, $C, $B);
    $A('PUT', '/settings', ['finance.purchase_list_auto_approve' => false, 'procurement.only_store_requests' => true, 'receiving.three_person_rule' => false]);

    // ── the things a factory has ──
    $item = fn(string $code, string $en, string $ar, int $life) => (int)$A('POST', '/items', ['code' => $code, 'name' => $en, 'name_ar' => $ar, 'shelf_life_days' => $life])['id'];
    $tom = $item('TR-TOM', 'Tomato', 'طماطم', 7); $cuc = $item('TR-CUC', 'Cucumber', 'خيار', 6); $pep = $item('TR-PEP', 'Sweet pepper', 'فلفل رومي', 9);
    $tomOut = $item('TR-TOM-P', 'Tomato packed', 'طماطم معبأة', 5);
    $wh = (int)$A('POST', '/warehouses', ['code' => 'TR-WH', 'name' => 'Main cold store', 'type' => 'cold', 'branch_id' => $B])['id'];
    $room1 = (int)$A('POST', '/cold-rooms', ['warehouse_id' => $wh, 'code' => 'TR-R1', 'name' => 'Cold room 1', 'name_ar' => 'غرفة تبريد 1', 'temp_min' => 2, 'temp_max' => 8])['id'];
    $A('POST', '/cold-rooms', ['warehouse_id' => $wh, 'code' => 'TR-R2', 'name' => 'Cold room 2', 'name_ar' => 'غرفة تبريد 2', 'temp_min' => 4, 'temp_max' => 10]);
    $recv = fn(int $it, float $kg, int $days, string $batch) => $A('POST', '/stock/receive', ['item_id' => $it, 'qty' => $kg, 'cold_room_id' => $room1, 'expiry_date' => date('Y-m-d', strtotime("+$days days")), 'batch_no' => $batch, 'grade' => 'A', 'unit_cost' => 3.0]);
    $recv($tom, 900, 6, 'TR-T1'); $recv($tom, 120, 1, 'TR-T0'); $recv($cuc, 400, 5, 'TR-C1'); $recv($pep, 60, 2, 'TR-P1');
    foreach ([[$tom, 6.5], [$cuc, 5.0], [$pep, 9.0], [$tomOut, 8.0]] as [$it, $pr]) $A('POST', '/sales-prices', ['item_id' => $it, 'grade' => 'A', 'price_per_kg' => $pr]);
    $cust1 = (int)$A('POST', '/customers', ['name' => 'Al Nokhba Markets (demo)', 'code' => 'TR-C01', 'tax_id' => '300000000000003'])['id'];
    $cust2 = (int)$A('POST', '/customers', ['name' => 'Al Waha Hotel (demo)', 'code' => 'TR-C02', 'tax_id' => '300000000000003'])['id'];
    $sup1 = (int)$A('POST', '/suppliers', ['code' => 'TR-S01', 'name' => 'Al Khair Farm (demo)'])['id'];
    $log[] = 'items, cold rooms, stock (one batch about to expire), 2 clients, 1 supplier';

    // ── station 1: orders waiting for the reviewer ──
    $order = fn(int $c, array $lines, int $days) => (int)$A('POST', '/inbound-orders/manual', ['customer_id' => $c, 'delivery_date' => date('Y-m-d', strtotime("+$days days")), 'lines' => $lines])['id'];
    $line = fn(int $it, string $raw, float $boxes) => ['item_id' => $it, 'raw_name' => $raw, 'qty' => $boxes, 'unit' => 'box', 'kg_per_unit' => 10];
    $order($cust1, [$line($tom, 'Tomato', 12), $line($cuc, 'Cucumber', 6)], 2);
    $order($cust2, [$line($pep, 'Red pepper', 4)], 3);
    // ── station 2: confirmed, waiting for the store ──
    $o3 = $order($cust2, [$line($cuc, 'Cucumber', 8)], 2); $A('POST', "/inbound-orders/$o3/confirm");
    // ── station 3: short of stock → a purchase list waiting for Finance ──
    $o4 = $order($cust1, [$line($pep, 'Sweet pepper', 30)], 4); $A('POST', "/inbound-orders/$o4/confirm"); $A('POST', "/inbound-orders/$o4/store-send", ['note' => 'Not enough pepper in the store']);
    // ── station 6: covered from stock → waiting for preparation ──
    $o5 = $order($cust1, [$line($tom, 'Tomato', 20)], 1); $A('POST', "/inbound-orders/$o5/confirm"); $A('POST', "/inbound-orders/$o5/store-send", []);
    $log[] = '5 client orders: 2 to review, 1 at the store, 1 waiting for Finance, 1 waiting for preparation';

    // ── station 5: trucks at the gate ──
    $po = function (float $kg) use ($A, $pdo, $sup1, $tom) {
        $id = (int)$A('POST', '/purchase-orders', ['date' => date('Y-m-d'), 'supplier_id' => $sup1, 'supplier_name' => 'Al Khair Farm (demo)', 'lines' => [['item_id' => $tom, 'item_name' => 'Tomato', 'qty' => $kg, 'rate' => 3, 'amount' => 3 * $kg]]])['id'];
        $pdo->exec("UPDATE purchase_orders SET status = 'Approved' WHERE id = $id");   // an order the manager already approved
        return $id;
    };
    $A('POST', '/deliveries', ['po_id' => $po(250), 'driver_name' => 'Saleh', 'vehicle_plate' => 'ABC 1234', 'gross_kg' => 1250]);                     // just arrived: to weigh
    $d2 = (int)$A('POST', '/deliveries', ['po_id' => $po(300), 'driver_name' => 'Fahad', 'vehicle_plate' => 'XYZ 5678', 'gross_kg' => 1300])['id'];
    $A('POST', "/deliveries/$d2/temperature", ['truck_air_temp' => 4, 'product_temp' => 5]);                                                              // waiting for the quality check
    $log[] = '2 seller trucks at the gate';

    // ── station 6: a preparation order running ──
    $spec = (int)$A('POST', '/prep-specs', ['code' => 'TR-WASH', 'name_en' => 'Wash, sort and pack tomato', 'name_ar' => 'غسيل وفرز وتعبئة الطماطم', 'input_item_id' => $tom, 'output_item_id' => $tomOut,
        'planned_yield_pct' => 85, 'yield_tolerance_pct' => 10, 'waste_high_pct' => 25, 'max_minutes_outside' => 120])['id'];
    $p = (int)$A('POST', '/prep-orders', ['spec_id' => $spec, 'planned_input_kg' => 100])['id'];
    $M('POST', "/prep-orders/$p/approve"); $A('POST', "/prep-orders/$p/start", []);
    $log[] = '1 preparation order in progress';

    // ── stations 7-8: packing and a truck to the client ──
    $k = (int)$A('POST', '/pack-orders', ['item_id' => $tom, 'required_kg' => 40, 'customer_id' => $cust2, 'branch_id' => $B])['id'];   // waiting: choose the box
    $k2 = (int)$A('POST', '/pack-orders', ['item_id' => $tom, 'required_kg' => 60, 'customer_id' => $cust1, 'branch_id' => $B])['id'];
    $A('POST', "/pack-orders/$k2/decide", ['box_kg' => 2]); $A('POST', "/pack-orders/$k2/start");
    $units = $A('POST', "/pack-orders/$k2/pack", ['boxes_packed' => 30])['units'] ?? [];
    $pal = array_values(array_filter($units, fn($x) => $x['kind'] === 'pallet'));
    $s = (int)$A('POST', '/shipments', ['unit_ids' => $pal ? [$pal[0]['id']] : array_column($units, 'id'), 'customer_id' => $cust1])['id'];
    $A('POST', "/shipments/$s/load", ['codes' => []]);
    $log[] = "packing: 1 to start, 1 packed; 1 truck loaded and waiting for its invoice (pack $k)";
    return $log;
}
