<?php
// ─── Alanad ERP — every client company at a glance, and everything about one (tests/phase28_test.php) ───
//   orders and kilograms, what was bought for them and at what cost, what was lost in preparation (kg and money) and returned to sellers,
//   what was invoiced, credited, collected and is still owed, the estimated profit and margin, the quality (share of high grade) and a 12-month trend.
require_once __DIR__ . '/receivables.php';

function cv_one(string $sql, array $p): float { $q = db()->prepare($sql); $q->execute($p); return round((float)$q->fetchColumn(), 2); }
function cv_summary(int $cid, int $customerId, ?string $from = null, ?string $to = null): array {
    $from = $from ?: '2000-01-01'; $to = $to ?: '9999-12-31';
    $p = [$cid, $customerId, $from, $to];
    $orders = "SELECT id FROM client_orders WHERE company_id = ? AND customer_id = ? AND DATE(created_at) BETWEEN ? AND ? AND status <> 'Cancelled'";
    $o = db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(l.qty_kg), 0) AS kg FROM client_orders c LEFT JOIN client_order_lines l ON l.order_id = c.id WHERE c.id IN ($orders)"); $o->execute($p); $ord = $o->fetch();
    $nOrders = (int)cv_one("SELECT COUNT(*) FROM ($orders) x", $p);
    $inv = "FROM sales_invoices WHERE company_id = ? AND customer_id = ? AND DATE(issued_at) BETWEEN ? AND ? AND invoice_type <> 'opening'";
    $revenue = cv_one("SELECT COALESCE(SUM(subtotal), 0) $inv", $p);
    $invoiced = cv_one("SELECT COALESCE(SUM(total), 0) $inv", $p);
    $cogs = cv_one("SELECT COALESCE(SUM(cogs), 0) $inv", $p);
    $credited = cv_one("SELECT COALESCE(SUM(subtotal), 0) FROM ar_credit_notes WHERE company_id = ? AND customer_id = ? AND status = 'Approved' AND DATE(issued_at) BETWEEN ? AND ?", $p);
    $collected = cv_one("SELECT COALESCE(SUM(amount), 0) FROM ar_receipts WHERE company_id = ? AND customer_id = ? AND status = 'Posted' AND date BETWEEN ? AND ?", $p)
               + cv_one("SELECT COALESCE(SUM(total), 0) FROM sales_invoices WHERE company_id = ? AND customer_id = ? AND is_direct = 1 AND DATE(issued_at) BETWEEN ? AND ?", $p);
    $open = cv_one('SELECT COALESCE(SUM(total - paid_amount - credited_amount), 0) FROM sales_invoices WHERE company_id = ? AND customer_id = ?', [$cid, $customerId]);
    $overdue = cv_one('SELECT COALESCE(SUM(total - paid_amount - credited_amount), 0) FROM sales_invoices WHERE company_id = ? AND customer_id = ? AND due_date < CURDATE() AND total - paid_amount - credited_amount > 0.004', [$cid, $customerId]);
    $badDebts = cv_one("SELECT COALESCE(SUM(amount), 0) FROM ar_write_offs WHERE company_id = ? AND customer_id = ? AND status = 'Posted' AND DATE(decided_at) BETWEEN ? AND ?", $p);
    // bought for its orders (the order part, less what went back to the sellers)
    $buy = db()->prepare("SELECT COALESCE(SUM(GREATEST(0, b.kg_for_order - b.returned_kg) * b.price_order_per_kg), 0) AS cost, COALESCE(SUM(GREATEST(0, b.kg_for_order - b.returned_kg)), 0) AS kg, COALESCE(SUM(b.returned_kg), 0) AS ret
                          FROM sourcing_buys b JOIN sourcing_lines l ON l.id = b.line_id JOIN sourcing_lists s ON s.id = l.list_id WHERE b.status = 'Approved' AND s.client_order_id IN ($orders)");
    $buy->execute($p); $bought = $buy->fetch();
    // preparation for its orders: what came out, what was lost
    $prep = db()->prepare("SELECT COALESCE(SUM(input_kg), 0) AS inp, COALESCE(SUM(output_kg), 0) AS outp, COALESCE(SUM(waste_kg), 0) AS waste FROM prep_orders WHERE client_order_id IN ($orders)"); $prep->execute($p); $pr = $prep->fetch();
    $wasteCost = cv_one("SELECT COALESCE(SUM(w.cost), 0) FROM prep_waste w JOIN prep_orders o ON o.id = w.order_id WHERE o.client_order_id IN ($orders) AND w.decision IN ('destroy','scrap_sale')", $p);
    $gradeA = cv_one("SELECT COALESCE(SUM(x.kg), 0) FROM prep_outputs x JOIN prep_orders o ON o.id = x.order_id WHERE o.client_order_id IN ($orders) AND x.grade = 'A'", $p);
    $profit = round($revenue - $credited - $cogs - $wasteCost - $badDebts, 2);
    $net = round($revenue - $credited, 2);
    return ['orders' => $nOrders, 'kg_ordered' => round((float)$ord['kg'], 3), 'revenue' => $revenue, 'invoiced_with_vat' => $invoiced, 'credit_notes' => $credited, 'collected' => round($collected, 2),
            'open' => $open, 'overdue' => $overdue, 'cost_of_goods' => $cogs, 'bought_cost' => round((float)$bought['cost'], 2), 'bought_kg' => round((float)$bought['kg'], 3), 'returned_to_sellers_kg' => round((float)$bought['ret'], 3),
            'prep_input_kg' => round((float)$pr['inp'], 3), 'prep_output_kg' => round((float)$pr['outp'], 3), 'lost_kg' => round((float)$pr['waste'], 3), 'lost_cost' => $wasteCost, 'bad_debts' => $badDebts,
            'profit' => $profit, 'margin_pct' => $net > 0 ? round($profit / $net * 100, 1) : null,
            'loss_pct' => (float)$pr['inp'] > 0 ? round((float)$pr['waste'] / (float)$pr['inp'] * 100, 1) : null,
            'high_grade_pct' => (float)$pr['outp'] > 0 ? round($gradeA / (float)$pr['outp'] * 100, 1) : null];
}
/** every client company with its summary (those with orders, invoices or an order profile) */
function cv_list(int $cid, ?string $from, ?string $to): array {
    $q = db()->prepare("SELECT c.id, c.name FROM customers c WHERE c.company_id = ? AND (EXISTS (SELECT 1 FROM client_orders o WHERE o.customer_id = c.id) OR EXISTS (SELECT 1 FROM sales_invoices i WHERE i.customer_id = c.id)
                        OR EXISTS (SELECT 1 FROM intake_profiles p WHERE p.customer_id = c.id)) ORDER BY c.name");
    $q->execute([$cid]);
    $rows = array_map(fn($c) => ['customer_id' => (int)$c['id'], 'name' => $c['name']] + cv_summary($cid, (int)$c['id'], $from, $to), $q->fetchAll());
    $tot = []; foreach (['orders', 'revenue', 'collected', 'open', 'overdue', 'profit', 'lost_cost', 'lost_kg'] as $k) $tot[$k] = round(array_sum(array_column($rows, $k)), 2);
    return ['from' => $from, 'to' => $to, 'clients' => $rows, 'totals' => $tot];
}
function cv_detail(int $cid, int $customerId, ?string $from, ?string $to): array {
    $c = db()->prepare('SELECT id, name, code, tax_id, phone, email, credit_limit, payment_terms FROM customers WHERE id = ? AND company_id = ?'); $c->execute([$customerId, $cid]);
    $cust = $c->fetch();
    if (!$cust) error_response('Customer not found', 404);
    $p = db()->prepare('SELECT target_margin_pct, default_box_kg, contract_grade, contract_ref, contract_notes, sender_emails FROM intake_profiles WHERE company_id = ? AND customer_id = ?'); $p->execute([$cid, $customerId]);
    $o = db()->prepare("SELECT o.id, o.number, o.status, o.due_date, o.created_at, io.number AS inbound_number, (SELECT COALESCE(SUM(qty_kg), 0) FROM client_order_lines l WHERE l.order_id = o.id) AS kg,
                               (SELECT GROUP_CONCAT(number) FROM sourcing_lists s WHERE s.client_order_id = o.id) AS purchase_lists,
                               (SELECT COALESCE(SUM(waste_kg), 0) FROM prep_orders x WHERE x.client_order_id = o.id) AS lost_kg
                        FROM client_orders o LEFT JOIN inbound_orders io ON io.client_order_id = o.id WHERE o.company_id = ? AND o.customer_id = ? ORDER BY o.id DESC LIMIT 200");
    $o->execute([$cid, $customerId]);
    $m = db()->prepare("SELECT DATE_FORMAT(issued_at, '%Y-%m') AS month, SUM(subtotal) AS revenue, SUM(cogs) AS cogs FROM sales_invoices WHERE company_id = ? AND customer_id = ? AND issued_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND invoice_type <> 'opening' GROUP BY month ORDER BY month");
    $m->execute([$cid, $customerId]);
    return ['customer' => $cust, 'contract' => $p->fetch() ?: null, 'summary' => cv_summary($cid, $customerId, $from, $to),
            'orders' => array_map(function ($r) { $r['kg'] = (float)$r['kg']; $r['lost_kg'] = (float)$r['lost_kg']; return $r; }, $o->fetchAll()),
            'invoices' => ar_open_invoices($cid, $customerId),
            'months' => array_map(fn($r) => ['month' => $r['month'], 'revenue' => round((float)$r['revenue'], 2), 'cogs' => round((float)$r['cogs'], 2), 'profit' => round((float)$r['revenue'] - (float)$r['cogs'], 2)], $m->fetchAll())];
}
