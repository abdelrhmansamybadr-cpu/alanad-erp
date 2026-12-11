<?php
// ─── Alanad ERP — the operations flow as drawn by the owner (tests/phase28_test.php) ───
//   • Finance may STOP an incoming order with a reason and send it back to a step (review / store / purchasing) or simply hold it
//   • Finance approves a purchase list BEFORE buying: auto-approval (setting, optional cost limit), payment terms, and — when paid
//     immediately — the list waits for the transfer photo before buyers see it
//   • the gate: the store gives its own quality view; when the store or quality finds it bad, the buyer's deal with the seller decides:
//     full return / return within one day / keep the good (preparation sorts, the store approves, the bad goes back)
//   • returns to sellers are tracked (due time, truck); preparation can reject a lot from stock (the store approves, it leaves stock);
//     every return of goods bought for a purchase list puts the need back on the list and tells purchasing and the store
require_once __DIR__ . '/sourcing.php';
require_once __DIR__ . '/receiving.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/client_orders.php';

function op_text(mixed $v, int $max): ?string { $v = trim((string)($v ?? '')); return $v === '' ? null : mb_substr($v, 0, $max); }
function op_any(array $u, array $perms): bool { foreach ($perms as [$r, $a]) if (permission_allows($u['permissions'], $r, $a)) return true; return false; }
function op_finance(array $u): void { if (!op_any($u, [['sourcing', 'finance'], ['inbound-orders', 'finance'], ['gl-entries', 'approve']])) error_response('This is a Finance decision', 403); }

// ─── files ────────────────────────────────────────────────────
function op_attach(int $cid, string $type, int $refId, array $b, int $userId): int {
    $data = base64_decode((string)($b['file_base64'] ?? ''), true);
    if (!$data) error_response('Attach the file (photo or PDF)', 422);
    if (strlen($data) > 8 * 1024 * 1024) error_response('The file is larger than 8 MB', 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: 'application/octet-stream';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf'], true)) error_response('Only a photo (JPG, PNG, WEBP, HEIC) or a PDF', 422);
    db()->prepare('INSERT INTO attachments (company_id, ref_type, ref_id, file_name, mime, data, uploaded_by) VALUES (?,?,?,?,?,?,?)')
        ->execute([$cid, $type, $refId, mb_substr((string)($b['file_name'] ?? 'file'), 0, 255), $mime, $data, $userId]);
    return (int)db()->lastInsertId();
}

// ─── (1) Finance stops an incoming order ──────────────────────
/** back_to: review (the order is reviewed again, its client order cancelled), store (the store answers again), purchasing (stays, buying paused), hold (just held) */
function op_stop_order(array $u, int $id, array $b): array {
    if (!permission_allows($u['permissions'], 'inbound-orders', 'finance') && !permission_allows($u['permissions'], 'gl-entries', 'approve')) error_response('Only Finance stops an order', 403);
    $cid = (int)$u['company_id'];
    $o = ix_row($cid, $id);
    if ($o['status'] === 'Rejected') error_response('This order is already rejected', 409);
    $why = op_text($b['reason'] ?? null, 500);
    if ($why === null) error_response('Write why the order is stopped', 422);
    $back = $b['back_to'] ?? 'hold';
    if (!in_array($back, ['review', 'store', 'purchasing', 'hold'], true)) error_response('back_to must be review, store, purchasing or hold', 422);
    $list = $o['sourcing_list_id'] ? (int)$o['sourcing_list_id'] : null;
    $bought = $list ? (int)db()->query("SELECT COUNT(*) FROM sourcing_buys b JOIN sourcing_lines l ON l.id = b.line_id WHERE l.list_id = $list AND b.status <> 'Rejected'")->fetchColumn() : 0;
    if (in_array($back, ['review', 'store'], true) && $bought) error_response('Buyers already bought for this order: it can only be held (back to purchasing / hold)', 409);
    db()->beginTransaction();
    try {
        if (in_array($back, ['review', 'store'], true) && $list) {
            db()->prepare("UPDATE sourcing_lists SET status = 'Cancelled' WHERE id = ?")->execute([$list]);
            db()->prepare('UPDATE inbound_orders SET sourcing_list_id = NULL WHERE id = ?')->execute([$id]);
        }
        if ($back === 'review') {
            if ($o['client_order_id']) {
                $co = co_row($cid, (int)$o['client_order_id']);
                if (in_array($co['status'], ['Draft', 'Reserved', 'Short'], true)) { co_release_active((int)$co['id']); db()->prepare("UPDATE client_orders SET status = 'Cancelled', notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?")->execute(["\nCancelled: Finance stopped the order: " . $why, $co['id']]); }
            }
            db()->prepare("UPDATE inbound_orders SET status = 'New', client_order_id = NULL, store_status = NULL, confirmed_by = NULL, confirmed_at = NULL WHERE id = ?")->execute([$id]);
        }
        if ($back === 'store') db()->prepare("UPDATE inbound_orders SET store_status = 'Waiting' WHERE id = ?")->execute([$id]);
        $hold = in_array($back, ['purchasing', 'hold'], true) ? 1 : 0;
        db()->prepare('UPDATE inbound_orders SET finance_hold = ?, finance_hold_reason = ?, finance_hold_by = ?, finance_hold_at = NOW(), finance_back_to = ? WHERE id = ?')->execute([$hold, $why, $u['user_id'], $back, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    $msg = 'Finance stopped ' . $o['number'] . ': ' . $why;
    $to = ['review' => [['inbound-orders', 'approve']], 'store' => [['inbound-orders', 'store']], 'purchasing' => [['sourcing', 'approve']], 'hold' => [['inbound-orders', 'approve'], ['inbound-orders', 'store'], ['sourcing', 'approve']]][$back];
    foreach ($to as [$r, $a]) nt_to_permission($cid, $r, $a, 'order_stopped', $msg, 'Sent back to: ' . $back . '.', ['inbound_id' => $id], (int)$u['user_id']);
    return ix_detail($cid, $id);
}
function op_resume_order(array $u, int $id): array {
    if (!permission_allows($u['permissions'], 'inbound-orders', 'finance') && !permission_allows($u['permissions'], 'gl-entries', 'approve')) error_response('Only Finance releases an order', 403);
    $cid = (int)$u['company_id'];
    $o = ix_row($cid, $id);
    if (!(int)$o['finance_hold']) error_response('This order is not held', 409);
    db()->prepare('UPDATE inbound_orders SET finance_hold = 0 WHERE id = ?')->execute([$id]);
    nt_to_permission($cid, 'sourcing', 'approve', 'order_released', 'Finance released ' . $o['number'], 'Work on the order may continue.', ['inbound_id' => $id], (int)$u['user_id']);
    return ix_detail($cid, $id);
}

// ─── (3) Finance approves the purchase list before buying ─────
/** called when the store creates a list: approved at once when the auto rule says so */
function op_list_created(int $cid, int $listId, float $expectedCost): void {
    $auto = wf_setting($cid, 'finance.purchase_list_auto_approve', '0') === '1';
    $limit = (float)wf_setting($cid, 'finance.purchase_list_auto_limit', '0');
    $terms = wf_setting($cid, 'finance.purchase_list_default_terms', 'immediate');
    if ($auto && ($limit <= 0 || $expectedCost <= $limit)) {
        db()->prepare("UPDATE sourcing_lists SET finance_status = 'Approved', finance_at = NOW(), finance_note = 'Approved automatically', payment_terms = ?, proof_required = ?, approved_amount = ? WHERE id = ?")
            ->execute([$terms, $terms === 'immediate' ? 1 : 0, $expectedCost, $listId]);
        return;
    }
    $n = db()->query('SELECT number FROM sourcing_lists WHERE id = ' . $listId)->fetchColumn();
    nt_to_permission($cid, 'sourcing', 'finance', 'list_to_approve', "Purchase list $n waits for your approval", 'Expected cost ' . number_format($expectedCost, 2) . ' SAR. Approve it (and choose how it is paid) before the buyers go.', ['sourcing_list_id' => $listId]);
}
/** may buyers work on this list? */
function op_list_ready(array $l): array {
    if ($l['status'] !== 'Open') return [false, 'The list is ' . $l['status']];
    if ($l['finance_status'] !== 'Approved') return [false, $l['finance_status'] === 'Rejected' ? 'Finance rejected this list' : 'Waiting for Finance to approve the list'];
    if ((int)$l['proof_required'] && !$l['proof_attachment_id']) return [false, 'Waiting for Finance to upload the transfer photo'];
    if ($l['inbound_order_id'] && (int)db()->query('SELECT finance_hold FROM inbound_orders WHERE id = ' . (int)$l['inbound_order_id'])->fetchColumn()) return [false, 'Finance has stopped this order'];
    return [true, null];
}
function op_list_decide(array $u, int $id, array $b): array {
    op_finance($u);
    $cid = (int)$u['company_id'];
    $l = sr_row($cid, $id);
    if ($l['finance_status'] !== 'Pending') error_response('This list is already ' . $l['finance_status'], 409);
    if ((int)$l['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You made this list: another person approves it', 403);
    $note = op_text($b['note'] ?? null, 500);
    if (($b['action'] ?? '') === 'reject') {
        if ($note === null) error_response('Write why the list is rejected', 422);
        db()->beginTransaction();
        try {
            db()->prepare("UPDATE sourcing_lists SET finance_status = 'Rejected', status = 'Cancelled', finance_by = ?, finance_at = NOW(), finance_note = ? WHERE id = ?")->execute([$u['user_id'], $note, $id]);
            if ($l['inbound_order_id']) db()->prepare("UPDATE inbound_orders SET store_status = 'Waiting', sourcing_list_id = NULL WHERE id = ?")->execute([$l['inbound_order_id']]);   // the store sends a corrected list
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
        nt_to_permission($cid, 'inbound-orders', 'store', 'list_rejected', 'Finance rejected purchase list ' . $l['number'], $note, ['sourcing_list_id' => $id], (int)$u['user_id']);
        return sr_detail($u, $id, true);
    }
    if (($b['action'] ?? '') !== 'approve') error_response('action must be approve or reject', 422);
    $terms = $b['payment_terms'] ?? wf_setting($cid, 'finance.purchase_list_default_terms', 'immediate');
    if (!in_array($terms, ['immediate', 'end_of_month', 'days', 'on_delivery'], true)) error_response('payment_terms must be immediate, end_of_month, days or on_delivery', 422);
    $days = $terms === 'days' ? (int)($b['payment_days'] ?? 0) : null;
    if ($terms === 'days' && ($days < 1 || $days > 365)) error_response('Give the number of days (1-365)', 422);
    $cost = sr_detail($u, $id, true)['totals']['expected_cost'];
    db()->prepare("UPDATE sourcing_lists SET finance_status = 'Approved', finance_by = ?, finance_at = NOW(), finance_note = ?, payment_terms = ?, payment_days = ?, proof_required = ?, approved_amount = ? WHERE id = ?")
        ->execute([$u['user_id'], $note, $terms, $days, $terms === 'immediate' ? 1 : 0, $cost, $id]);
    if ($terms !== 'immediate') nt_to_permission($cid, 'sourcing', 'buy', 'list_ready', 'Purchase list ' . $l['number'] . ' is approved', 'You can buy now.', ['sourcing_list_id' => $id]);
    nt_to_permission($cid, 'sourcing', 'approve', 'list_approved', 'Finance approved purchase list ' . $l['number'], $terms === 'immediate' ? 'Paid immediately: buyers start after the transfer photo is uploaded.' : 'Payment: ' . str_replace('_', ' ', $terms) . ($days ? " ($days days)" : ''), ['sourcing_list_id' => $id], (int)$u['user_id']);
    return sr_detail($u, $id, true);
}
function op_list_proof(array $u, int $id, array $b): array {
    op_finance($u);
    $cid = (int)$u['company_id'];
    $l = sr_row($cid, $id);
    if ($l['finance_status'] !== 'Approved') error_response('Approve the list first', 409);
    $att = op_attach($cid, 'sourcing_proof', $id, $b, (int)$u['user_id']);
    db()->prepare('UPDATE sourcing_lists SET proof_attachment_id = ?, proof_by = ?, proof_at = NOW() WHERE id = ?')->execute([$att, $u['user_id'], $id]);
    nt_to_permission($cid, 'sourcing', 'buy', 'list_ready', 'Purchase list ' . $l['number'] . ' is paid: you can buy', 'Finance uploaded the transfer.', ['sourcing_list_id' => $id]);
    return sr_detail($u, $id, true);
}

// ─── (4) the gate ─────────────────────────────────────────────
function op_delivery(int $cid, int $id): array { return rcv_row($cid, $id); }
function op_store_quality(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $d = op_delivery($cid, $id);
    if (in_array($d['status'], ['Stored', 'Rejected'], true)) error_response('This delivery is already ' . $d['status'], 409);
    $r = $b['result'] ?? '';
    if (!in_array($r, ['good', 'bad'], true)) error_response('result must be good or bad', 422);
    $note = op_text($b['note'] ?? null, 500);
    if ($r === 'bad' && $note === null) error_response('Write what is wrong with the quality', 422);
    db()->prepare('UPDATE deliveries SET store_quality = ?, store_quality_note = ?, store_quality_by = ? WHERE id = ?')->execute([$r, $note, $u['user_id'], $id]);
    if ($r === 'bad') nt_to_permission($cid, 'deliveries', 'deal', 'gate_bad', 'Bad quality at the gate: ' . $d['number'], ($note ?? '') . ' — choose the deal with the seller.', ['delivery_id' => $id], (int)$u['user_id']);
    return rcv_detail($cid, $id);
}
/** is anything wrong with this delivery (the store or quality said so)? */
function op_delivery_bad(array $d): bool {
    if ($d['store_quality'] === 'bad') return true;
    return (float)db()->query('SELECT COALESCE(SUM(rejected_kg), 0) FROM delivery_lines WHERE delivery_id = ' . (int)$d['id'])->fetchColumn() > 0.0005;
}
function op_return_deal(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $d = op_delivery($cid, $id);
    if (in_array($d['status'], ['Stored', 'Rejected'], true)) error_response('This delivery is already ' . $d['status'], 409);
    if ($d['return_deal']) error_response('The deal is already chosen', 409);
    if (!op_delivery_bad($d)) error_response('Nobody found the quality bad: there is nothing to return', 409);
    $deal = $b['deal'] ?? '';
    if (!in_array($deal, ['full', 'one_day', 'keep_good'], true)) error_response('deal must be full, one_day or keep_good', 422);
    $lines = rcv_lines($id);
    if (!$lines) error_response('Weigh the items first (quality step), so the return has its kilograms', 409);
    $note = op_text($b['note'] ?? null, 500);
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE deliveries SET return_deal = ?, return_deal_note = ?, return_deal_by = ? WHERE id = ?')->execute([$deal, $note, $u['user_id'], $id]);
        if ($deal === 'keep_good') {
            db()->prepare("UPDATE deliveries SET gate_sort_status = 'Waiting' WHERE id = ?")->execute([$id]);
        } else {                                                              // the whole load goes back to the seller
            db()->prepare("UPDATE deliveries SET status = 'Rejected', reject_reason_code = 'seller_return', reject_note = ?, rejected_by = ?, rejected_at = NOW() WHERE id = ?")
                ->execute(['Returned to the seller (' . ($deal === 'one_day' ? 'within one day' : 'full return') . ')' . ($note ? ': ' . $note : ''), $u['user_id'], $id]);
            $due = $deal === 'one_day' ? date('Y-m-d H:i:s', time() + 3600 * max(1, (int)wf_setting($cid, 'receiving.one_day_return_hours', '24'))) : null;
            foreach ($lines as $l) op_return_create($cid, (int)$u['user_id'], ['source' => 'gate', 'delivery_id' => $id, 'supplier_id' => $d['supplier_id'], 'item_id' => (int)$l['item_id'], 'kg' => (float)$l['received_kg'],
                'deal' => $deal, 'due_at' => $due, 'reason' => ($d['store_quality_note'] ?: 'Bad quality at the gate') . ($note ? ' — ' . $note : ''), 'status' => 'Pending']);
        }
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    if ($deal === 'keep_good') nt_to_permission($cid, 'deliveries', 'sort', 'gate_sort', 'Sort delivery ' . $d['number'] . ' at the gate', 'The seller takes back the bad part: separate the good from the bad and weigh both.', ['delivery_id' => $id], (int)$u['user_id']);
    return rcv_detail($cid, $id);
}
/** preparation separates the good from the bad of a "keep the good" delivery */
function op_gate_sort(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $d = op_delivery($cid, $id);
    if (!in_array($d['gate_sort_status'], ['Waiting', 'Sorted'], true)) error_response('This delivery is not waiting for sorting', 409);
    $lines = []; foreach (rcv_lines($id) as $l) $lines[(int)$l['item_id']] = (float)$l['received_kg'];
    $rows = $b['lines'] ?? null;
    if (!is_array($rows) || !$rows) error_response('Give the good and bad kg of each item', 422);
    $seen = [];
    foreach ($rows as $r) {
        $item = (int)($r['item_id'] ?? 0);
        if (!isset($lines[$item])) error_response("Item $item is not on this delivery", 422);
        $g = (float)($r['good_kg'] ?? -1); $bad = (float)($r['bad_kg'] ?? -1);
        if ($g < 0 || $bad < 0) error_response('Good and bad kg must be zero or more', 422);
        if ($g + $bad > $lines[$item] * 1.005 + 0.001) error_response('Good + bad (' . ($g + $bad) . ' kg) is more than was weighed (' . $lines[$item] . ' kg)', 422);
        $seen[$item] = [$g, $bad];
    }
    if (count($seen) !== count($lines)) error_response('Sort every item of the delivery', 422);
    db()->beginTransaction();
    try {
        db()->prepare('DELETE FROM delivery_gate_sort WHERE delivery_id = ?')->execute([$id]);
        foreach ($seen as $item => [$g, $bad]) db()->prepare('INSERT INTO delivery_gate_sort (delivery_id, item_id, good_kg, bad_kg) VALUES (?,?,?,?)')->execute([$id, $item, round($g, 3), round($bad, 3)]);
        db()->prepare("UPDATE deliveries SET gate_sort_status = 'Sorted', gate_sort_by = ? WHERE id = ?")->execute([$u['user_id'], $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    nt_to_permission($cid, 'deliveries', 'store', 'gate_sorted', 'Approve the sorting of ' . $d['number'], 'Preparation separated the good from the bad.', ['delivery_id' => $id], (int)$u['user_id']);
    return rcv_detail($cid, $id);
}
/** the store approves the sorting: only the good is stored, the bad becomes a return to the seller */
function op_gate_sort_decide(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $d = op_delivery($cid, $id);
    if ($d['gate_sort_status'] !== 'Sorted') error_response('Nothing sorted to approve', 409);
    if ((int)$d['gate_sort_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You sorted it: the store approves', 403);
    if (($b['action'] ?? '') === 'reject') {
        $n = op_text($b['note'] ?? null, 500);
        if ($n === null) error_response('Write what is wrong with the sorting', 422);
        db()->prepare("UPDATE deliveries SET gate_sort_status = 'Waiting', return_deal_note = CONCAT(COALESCE(return_deal_note, ''), ' | store: ', ?) WHERE id = ?")->execute([$n, $id]);
        nt_to_permission($cid, 'deliveries', 'sort', 'gate_sort', 'Sort ' . $d['number'] . ' again', $n, ['delivery_id' => $id], (int)$u['user_id']);
        return rcv_detail($cid, $id);
    }
    if (($b['action'] ?? '') !== 'approve') error_response('action must be approve or reject', 422);
    $q = db()->prepare('SELECT * FROM delivery_gate_sort WHERE delivery_id = ?'); $q->execute([$id]);
    db()->beginTransaction();
    try {
        foreach ($q->fetchAll() as $s) {
            db()->prepare("UPDATE delivery_lines SET received_kg = ?, rejected_kg = ?, reject_reason_code = 'gate_sort' WHERE delivery_id = ? AND item_id = ?")->execute([round((float)$s['good_kg'] + (float)$s['bad_kg'], 3), $s['bad_kg'], $id, $s['item_id']]);
            if ((float)$s['bad_kg'] > 0.0005) op_return_create($cid, (int)$u['user_id'], ['source' => 'gate_sort', 'delivery_id' => $id, 'supplier_id' => $d['supplier_id'], 'item_id' => (int)$s['item_id'], 'kg' => (float)$s['bad_kg'],
                'deal' => 'keep_good', 'due_at' => null, 'reason' => 'Bad part after sorting at the gate' . ($d['store_quality_note'] ? ': ' . $d['store_quality_note'] : ''), 'status' => 'Pending']);
        }
        db()->prepare("UPDATE deliveries SET gate_sort_status = 'Approved', gate_sort_approved_by = ?, tare_kg = NULL, net_kg = NULL WHERE id = ?")->execute([$u['user_id'], $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    return rcv_detail($cid, $id);
}
/** receiving guard (called before accepting / storing): a bad delivery needs its deal, a "keep good" one its approved sorting */
function op_gate_guard(array $d): void {
    if ($d['store_quality'] === 'bad' && !$d['return_deal']) error_response('The store found the quality bad: the buyer must choose the deal with the seller first', 409);
    if ($d['return_deal'] === 'keep_good' && $d['gate_sort_status'] !== 'Approved') error_response('Preparation must sort the good from the bad and the store approve it first', 409);
}

// ─── returns to sellers ───────────────────────────────────────
function op_return_create(int $cid, int $userId, array $r): int {
    $number = crud_next_number('RTS', 'supplier_returns', $cid);
    $cost = null;
    if (!empty($r['batch_id'])) { $c = db()->query('SELECT unit_cost FROM item_batches WHERE id = ' . (int)$r['batch_id'])->fetchColumn(); $cost = $c !== false && $c !== null ? (float)$c : null; }
    db()->prepare('INSERT INTO supplier_returns (company_id, number, source, delivery_id, batch_id, supplier_id, item_id, kg, unit_cost, deal, due_at, reason, status, sourcing_buy_id, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$cid, $number, $r['source'], $r['delivery_id'] ?? null, $r['batch_id'] ?? null, $r['supplier_id'] ?? null, $r['item_id'], round((float)$r['kg'], 3), $cost, $r['deal'] ?? null, $r['due_at'] ?? null, mb_substr($r['reason'], 0, 500), $r['status'], null, $userId]);
    $id = (int)db()->lastInsertId();
    if ($r['status'] === 'Pending') op_return_effect($cid, $id);
    return $id;
}
/** goods bought for a purchase list went back: the list needs them again; purchasing and the store are told */
function op_return_effect(int $cid, int $returnId): void {
    $r = db()->query('SELECT * FROM supplier_returns WHERE id = ' . $returnId)->fetch();
    $po = null;
    if ($r['delivery_id']) $po = db()->query('SELECT purchase_order_id FROM deliveries WHERE id = ' . (int)$r['delivery_id'])->fetchColumn();
    elseif ($r['batch_id']) $po = db()->query("SELECT ref_id FROM stock_ledger WHERE batch_id = " . (int)$r['batch_id'] . " AND movement = 'receipt' AND ref_type = 'purchase_order' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$po) return;
    $q = db()->prepare("SELECT b.id, b.line_id, l.list_id FROM sourcing_buys b JOIN sourcing_lines l ON l.id = b.line_id JOIN market_purchases m ON m.id = b.market_purchase_id WHERE m.po_id = ? AND l.item_id = ? ORDER BY b.id DESC LIMIT 1");
    $q->execute([(int)$po, (int)$r['item_id']]);
    $buy = $q->fetch();
    if (!$buy) return;
    db()->prepare('UPDATE sourcing_buys SET returned_kg = returned_kg + ? WHERE id = ?')->execute([$r['kg'], $buy['id']]);
    db()->prepare('UPDATE supplier_returns SET sourcing_buy_id = ? WHERE id = ?')->execute([$buy['id'], $returnId]);
    db()->prepare("UPDATE sourcing_lists SET status = 'Open' WHERE id = ? AND status = 'Done'")->execute([$buy['list_id']]);
    $l = db()->query('SELECT s.number, i.name FROM sourcing_lists s JOIN sourcing_lines l ON l.list_id = s.id JOIN items i ON i.id = l.item_id WHERE l.id = ' . (int)$buy['line_id'])->fetch();
    $msg = $r['kg'] . ' kg of ' . $l['name'] . ' went back to the seller (' . $r['reason'] . '): purchase list ' . $l['number'] . ' needs it again.';
    nt_to_permission($cid, 'sourcing', 'approve', 'short_again', 'Order short again: ' . $l['number'], $msg, ['sourcing_list_id' => (int)$buy['list_id']]);
    nt_to_permission($cid, 'inbound-orders', 'store', 'short_again', 'Order short again: ' . $l['number'], $msg, ['sourcing_list_id' => (int)$buy['list_id']]);
}
function op_returns(int $cid, array $f): array {
    $w = 'r.company_id = ?'; $p = [$cid];
    if (!empty($f['status'])) { $w .= ' AND r.status = ?'; $p[] = $f['status']; }
    if (!empty($f['overdue'])) $w .= " AND r.status = 'Pending' AND r.due_at IS NOT NULL AND r.due_at < NOW()";
    $q = db()->prepare("SELECT r.*, i.name AS item_name, i.name_ar AS item_name_ar, s.name AS supplier_name, d.number AS delivery_number, (r.status = 'Pending' AND r.due_at IS NOT NULL AND r.due_at < NOW()) AS overdue
                        FROM supplier_returns r JOIN items i ON i.id = r.item_id LEFT JOIN suppliers s ON s.id = r.supplier_id LEFT JOIN deliveries d ON d.id = r.delivery_id WHERE $w ORDER BY r.status = 'Pending' DESC, r.due_at IS NULL, r.due_at, r.id DESC LIMIT 300");
    $q->execute($p);
    return array_map(function ($r) { $r['kg'] = (float)$r['kg']; $r['overdue'] = (bool)$r['overdue']; return $r; }, $q->fetchAll());
}
function op_return_row(int $cid, int $id): array {
    $q = db()->prepare('SELECT * FROM supplier_returns WHERE id = ? AND company_id = ?'); $q->execute([$id, $cid]);
    $r = $q->fetch();
    if (!$r) error_response('Not found', 404);
    return $r;
}
/** preparation rejects a lot it found too poor: it goes back from stock to the seller once the store approves */
function op_reject_lot(array $u, array $b): array {
    $cid = (int)$u['company_id'];
    $batch = db()->prepare('SELECT * FROM item_batches WHERE id = ? AND company_id = ?'); $batch->execute([(int)($b['batch_id'] ?? 0), $cid]);
    $bt = $batch->fetch();
    if (!$bt) error_response('Batch not found', 404);
    $kg = (float)($b['kg'] ?? 0);
    $bal = (float)db()->query('SELECT COALESCE(SUM(qty), 0) FROM stock_ledger WHERE batch_id = ' . (int)$bt['id'])->fetchColumn();
    if ($kg <= 0 || $kg > $bal + 0.0005) error_response('Give the kg to return (the batch holds ' . round($bal, 3) . ' kg)', 422);
    $why = op_text($b['reason'] ?? null, 500);
    if ($why === null) error_response('Write the report: why is this lot rejected (for example the share of low grade)', 422);
    $id = op_return_create($cid, (int)$u['user_id'], ['source' => 'preparation', 'batch_id' => (int)$bt['id'], 'supplier_id' => $bt['supplier_id'], 'item_id' => (int)$bt['item_id'], 'kg' => $kg, 'reason' => $why, 'status' => 'Pending_store']);
    if (!empty($b['report_base64'])) op_attach($cid, 'supplier_return', $id, ['file_base64' => $b['report_base64'], 'file_name' => $b['report_name'] ?? 'report'], (int)$u['user_id']);
    nt_to_permission($cid, 'supplier-returns', 'store', 'lot_rejected', 'Preparation rejected a lot (batch ' . $bt['batch_no'] . ')', "$kg kg: $why", ['return_id' => $id], (int)$u['user_id']);
    return op_return_row($cid, $id);
}
/** the store takes a rejected lot out of stock (movement "return"), at its cost: Dr Goods received not invoiced  Cr Inventory */
function op_return_store_approve(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = op_return_row($cid, $id);
    if ($r['status'] !== 'Pending_store') error_response('This return does not wait for the store', 409);
    if ((int)$r['created_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You raised it: the store approves', 403);
    $deal = $b['deal'] ?? 'full';
    if (!in_array($deal, ['full', 'one_day'], true)) error_response('deal must be full or one_day', 422);
    $left = (float)$r['kg'];
    db()->beginTransaction();
    try {
        $q = db()->prepare('SELECT warehouse_id, cold_room_id, `rack`, `position`, SUM(qty) AS bal FROM stock_ledger WHERE batch_id = ? GROUP BY warehouse_id, cold_room_id, `rack`, `position` HAVING bal > 0.0005');
        $q->execute([$r['batch_id']]);
        foreach ($q->fetchAll() as $s) {
            if ($left <= 0.0005) break;
            $take = min($left, (float)$s['bal']);
            inv_ledger($cid, (int)$r['item_id'], (int)$r['batch_id'], (int)$s['warehouse_id'], $s['cold_room_id'] !== null ? (int)$s['cold_room_id'] : null, $s['rack'], $s['position'], 'return', -$take, 'Returned to seller ' . $r['number'], 'supplier_return', $id, (int)$u['user_id']);
            $left -= $take;
        }
        if ($left > 0.0005) error_response('The batch no longer holds this much', 409);
        $value = round((float)$r['kg'] * (float)($r['unit_cost'] ?? 0), 2);
        $entry = null;
        if ($value > 0 && ($inv = fin_acct($cid, 'inventory')) && ($grni = fin_acct($cid, 'grni')))
            $entry = fin_post($cid, date('Y-m-d'), 'Returned to the seller ' . $r['number'], 'supplier_return', $id, [[$grni, $value, 0, 'Goods returned'], [$inv, 0, $value, 'Inventory out']], (int)$u['user_id']);
        $due = $deal === 'one_day' ? date('Y-m-d H:i:s', time() + 3600 * max(1, (int)wf_setting($cid, 'receiving.one_day_return_hours', '24'))) : null;
        db()->prepare("UPDATE supplier_returns SET status = 'Pending', deal = ?, due_at = ?, store_approved_by = ?, entry_id = ? WHERE id = ?")->execute([$deal, $due, $u['user_id'], $entry, $id]);
        db()->commit();
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    op_return_effect($cid, $id);
    return op_return_row($cid, $id);
}
function op_return_done(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $r = op_return_row($cid, $id);
    if ($r['status'] !== 'Pending') error_response('This return is ' . $r['status'], 409);
    $plate = op_text($b['truck_plate'] ?? null, 40);
    if ($plate === null) error_response('Which truck took it back (plate)?', 422);
    db()->prepare("UPDATE supplier_returns SET status = 'Returned', truck_plate = ?, driver_name = ?, returned_at = NOW(), returned_by = ? WHERE id = ?")->execute([$plate, op_text($b['driver_name'] ?? null, 120), $u['user_id'], $id]);
    return op_return_row($cid, $id);
}

// ─── (5) preparation works from the client orders; the store accepts its results and permits destroying ───
/** what the head of preparation has to prepare: open client orders, oldest delivery first, with what is reserved and the prep orders made for them */
function op_prep_queue(int $cid): array {
    $q = db()->prepare("SELECT o.id, o.number, o.customer_id, o.customer_name, o.due_date, o.status, io.number AS inbound_number, io.finance_hold, io.finance_hold_reason, p.contract_grade
                        FROM client_orders o LEFT JOIN inbound_orders io ON io.client_order_id = o.id LEFT JOIN intake_profiles p ON p.company_id = o.company_id AND p.customer_id = o.customer_id
                        WHERE o.company_id = ? AND o.status IN ('Draft','Reserved','Short') ORDER BY o.due_date IS NULL, o.due_date, o.id LIMIT 200");
    $q->execute([$cid]);
    $po = db()->prepare('SELECT id, number, status, planned_input_kg, output_kg, waste_kg FROM prep_orders WHERE client_order_id = ? ORDER BY id');
    return array_map(function ($o) use ($po) {
        $po->execute([$o['id']]);
        $o['lines'] = co_lines((int)$o['id']);
        $o['prep_orders'] = array_map(function ($p) { foreach (['planned_input_kg', 'output_kg', 'waste_kg'] as $f) $p[$f] = $p[$f] !== null ? (float)$p[$f] : null; return $p; }, $po->fetchAll());
        $o['finance_hold'] = (bool)$o['finance_hold'];
        return $o;
    }, $q->fetchAll());
}
/** the store checks the weights and grades preparation reported (they come back into its cold rooms) */
function op_prep_store_accept(array $u, int $id, array $b): array {
    $cid = (int)$u['company_id'];
    $o = prod_row($cid, $id);
    if ($o['status'] !== 'Awaiting_Inspection') error_response('There are no results waiting (this order is ' . $o['status'] . ')', 409);
    if ((int)$o['results_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You entered the results: the store checks them', 403);
    db()->prepare('UPDATE prep_orders SET store_accepted_by = ?, store_accepted_at = NOW(), store_accept_note = ? WHERE id = ?')->execute([$u['user_id'], op_text($b['note'] ?? null, 500), $id]);
    nt_to_permission($cid, 'prep-orders', 'approve', 'prep_store_ok', 'The store accepted the results of ' . $o['number'], 'It can be signed off now.', ['prep_order_id' => $id], (int)$u['user_id']);
    return prod_detail($cid, $id);
}
/** the store permits destroying expired / bad goods of a preparation order (Finance still approves the write-off) */
function op_waste_store_approve(array $u, int $orderId, int $wid): array {
    $cid = (int)$u['company_id'];
    $o = prod_row($cid, $orderId);
    $q = db()->prepare('SELECT * FROM prep_waste WHERE id = ? AND order_id = ?'); $q->execute([$wid, $orderId]);
    $w = $q->fetch();
    if (!$w) error_response('Waste line not found', 404);
    if ($w['decision'] !== 'destroy') error_response('Only goods to destroy need the store\'s permission', 409);
    if ($w['store_approved_by']) error_response('The store already gave its permission', 409);
    if ((int)$o['results_by'] === (int)$u['user_id'] && wf_setting($cid, 'workflow.maker_not_checker', '1') === '1') error_response('You entered the results: the store gives the permission', 403);
    db()->prepare('UPDATE prep_waste SET store_approved_by = ?, store_approved_at = NOW() WHERE id = ?')->execute([$u['user_id'], $wid]);
    return prod_detail($cid, $orderId);
}
