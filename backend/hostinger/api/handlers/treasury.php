<?php
// Treasury (rules in core/treasury.php). Setting up accounts, deciding and reconciling need treasury.approve (Finance).
//   GET  /treasury/accounts                     every bank / cash / petty account with its ledger balance
//   POST /treasury/accounts {kind: bank|cash|petty, name, bank_name?, iban?, custodian_user_id?, float_limit?, opening_balance?, opening_date?}
//   PUT  /treasury/accounts/{id} {name?, bank_name?, float_limit?, custodian_user_id?, is_active?}
//   GET  /treasury/movements?account_id=&from=&to=      the account's ledger lines with a running balance
//   GET  /treasury/transfers[?status=]          POST /treasury/transfers {from_account_id, to_account_id, amount, date?, reference?, notes?}
//   POST /treasury/transfers/{id}/decide {action: approve|reject, reason_code?, note?}
//   GET  /treasury/cheques[?status=&direction=]  POST /treasury/cheques/{id}/decide {action: clear|bounce, date?, note?}
//   GET  /treasury/statements[?account_id=]     GET /treasury/statements/{id}   (lines, open book lines, book balance, difference)
//   POST /treasury/statements {account_id, lines:[{date, description?, reference?, amount}], period_from?, period_to?, opening_balance?, closing_balance?, file_name?}
//   POST /treasury/statements/{id}/automatch
//   POST /treasury/statement-lines/{id}/match {gl_line_id}  |  /unmatch  |  /adjust {account_id, memo?}
require_once __DIR__ . '/../core/treasury.php';
$u = $GLOBALS['auth_user']; $cid = (int)$u['company_id']; $method = $GLOBALS['method']; $body = $GLOBALS['body']; $parts = $GLOBALS['parts'];
$what = $parts[1] ?? ''; $id = isset($parts[2]) && ctype_digit($parts[2]) ? (int)$parts[2] : 0; $act = $parts[3] ?? '';

switch ($what) {
    case 'accounts':
        if ($method === 'GET') json_response(tr_accounts($cid));
        if ($method === 'POST' && !$id) json_response(tr_create_account($u, $body), 201);
        if ($method === 'PUT' && $id) json_response(tr_update_account($u, $id, $body));
        break;
    case 'movements':
        $a = tr_account($cid, (int)($_GET['account_id'] ?? 0));
        $from = !empty($_GET['from']) ? fin_date($_GET['from'], 'from') : date('Y-m-01'); $to = !empty($_GET['to']) ? fin_date($_GET['to'], 'to') : date('Y-m-d');
        $open = fin_balance($cid, (int)$a['gl_account_id'], date('Y-m-d', strtotime("$from -1 day")));
        $q = db()->prepare('SELECT g.id, e.date, e.number, e.description, e.source_type, g.memo, g.debit, g.credit FROM gl_lines g JOIN gl_entries e ON e.id = g.entry_id WHERE g.account_id = ? AND e.company_id = ? AND e.date BETWEEN ? AND ? ORDER BY e.date, g.id');
        $q->execute([$a['gl_account_id'], $cid, $from, $to]);
        $bal = $open; $rows = [];
        foreach ($q->fetchAll() as $r) { $bal += (float)$r['debit'] - (float)$r['credit']; $rows[] = ['id' => (int)$r['id'], 'date' => $r['date'], 'number' => $r['number'], 'description' => $r['description'], 'source_type' => $r['source_type'], 'memo' => $r['memo'], 'in' => (float)$r['debit'], 'out' => (float)$r['credit'], 'balance' => round($bal, 2)]; }
        json_response(['account' => ['id' => (int)$a['id'], 'name' => $a['name'], 'kind' => $a['kind']], 'from' => $from, 'to' => $to, 'opening_balance' => $open, 'rows' => $rows, 'closing_balance' => round($bal, 2)]);
    case 'transfers':
        if ($method === 'GET' && $id) json_response(tr_transfer_row($cid, $id));
        if ($method === 'GET') {
            $w = 't.company_id = ?'; $p = [$cid];
            if (!empty($_GET['status'])) { $w .= ' AND t.status = ?'; $p[] = $_GET['status']; }
            $q = db()->prepare("SELECT t.*, f.name AS from_name, o.name AS to_name FROM treasury_transfers t JOIN treasury_accounts f ON f.id = t.from_account_id JOIN treasury_accounts o ON o.id = t.to_account_id WHERE $w ORDER BY t.id DESC LIMIT 300");
            $q->execute($p);
            json_response(array_map(function ($r) { $r['amount'] = (float)$r['amount']; return $r; }, $q->fetchAll()));
        }
        if ($method === 'POST' && !$id) json_response(tr_transfer_create($u, $body), 201);
        if ($method === 'POST' && $id && $act === 'decide') json_response(tr_transfer_decide($u, $id, $body));
        break;
    case 'cheques':
        if ($method === 'GET' && $id) json_response(tr_cheque_row($cid, $id));
        if ($method === 'GET') {
            $w = 'company_id = ?'; $p = [$cid];
            foreach (['status', 'direction'] as $f) if (!empty($_GET[$f])) { $w .= " AND $f = ?"; $p[] = $_GET[$f]; }
            $q = db()->prepare("SELECT * FROM cheques WHERE $w ORDER BY status = 'In_hand' DESC, due_date, id DESC LIMIT 300");
            $q->execute($p);
            json_response(array_map(function ($r) { $r['amount'] = (float)$r['amount']; return $r; }, $q->fetchAll()));
        }
        if ($method === 'POST' && $id && $act === 'decide') json_response(tr_cheque_decide($u, $id, $body));
        break;
    case 'statements':
        if ($method === 'GET' && $id) json_response(tr_statement($cid, $id));
        if ($method === 'GET') {
            $w = 's.company_id = ?'; $p = [$cid];
            if (!empty($_GET['account_id'])) { $w .= ' AND s.account_id = ?'; $p[] = (int)$_GET['account_id']; }
            $q = db()->prepare("SELECT s.id, s.number, s.account_id, t.name AS account_name, s.period_from, s.period_to, s.closing_balance, s.created_at,
                                       (SELECT COUNT(*) FROM bank_statement_lines l WHERE l.statement_id = s.id) AS lines_count,
                                       (SELECT COUNT(*) FROM bank_statement_lines l WHERE l.statement_id = s.id AND l.status = 'Unmatched') AS unmatched
                                FROM bank_statements s JOIN treasury_accounts t ON t.id = s.account_id WHERE $w ORDER BY s.id DESC LIMIT 200");
            $q->execute($p);
            json_response(array_map(function ($r) { $r['lines_count'] = (int)$r['lines_count']; $r['unmatched'] = (int)$r['unmatched']; return $r; }, $q->fetchAll()));
        }
        if ($method === 'POST' && !$id) json_response(tr_statement_import($u, $body), 201);
        if ($method === 'POST' && $id && $act === 'automatch') { fin_need($u, 'treasury', 'approve'); tr_statement($cid, $id); db()->beginTransaction(); $n = tr_automatch($cid, $id, (int)$u['user_id']); db()->commit(); json_response(['matched' => $n] + tr_statement($cid, $id)); }
        break;
    case 'statement-lines':
        if ($method === 'POST' && $id) json_response(tr_line_action($u, $id, $act, $body));
        break;
}
error_response('Not found', 404);
