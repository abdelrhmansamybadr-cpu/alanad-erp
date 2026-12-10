<?php
// ─── Alanad ERP — the orders mailbox (IMAP over TLS, no PHP extension needed) ───
//   Unread messages are read, each one becomes an incoming order (its PDF read by core/order_reader.php), then marked as read.
//   The same message (Message-ID) is never taken twice. Runs from the "check mail" button, when the page opens, and from the server's cron.
require_once __DIR__ . '/intake.php';
require_once __DIR__ . '/order_reader.php';

final class MbImap {
    private $s; private int $tag = 0;
    public function __construct(string $host, int $port) {
        $this->s = @stream_socket_client("ssl://$host:$port", $no, $err, 20, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
        if (!$this->s) throw new RuntimeException("Cannot reach the mail server $host:$port ($err)");
        stream_set_timeout($this->s, 30);
        fgets($this->s);
    }
    /** sends a command, returns [ok, raw response]; literals {n} are read in full */
    public function cmd(string $c): array {
        $t = 'A' . (++$this->tag);
        fwrite($this->s, "$t $c\r\n");
        $out = '';
        while (($line = fgets($this->s)) !== false) {
            if (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) { $out .= $line; $left = (int)$m[1]; while ($left > 0 && !feof($this->s)) { $chunk = fread($this->s, min(8192, $left)); $out .= $chunk; $left -= strlen($chunk); } continue; }
            $out .= $line;
            if (str_starts_with($line, "$t ")) return [str_starts_with($line, "$t OK"), $out];
        }
        throw new RuntimeException('The mail server closed the connection');
    }
    public static function q(string $s): string { return '"' . addcslashes($s, "\\\"") . '"'; }
    public function close(): void { try { $this->cmd('LOGOUT'); } catch (Throwable) {} fclose($this->s); }
}

/** a raw RFC 822 message → [from, subject, message_id, date, text, pdfs: [[name, bytes]]] */
function mb_parse(string $raw): array {
    [$head, $body] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2), 2, '');
    $h = mb_headers($head);
    $msg = ['from' => mb_decode_header($h['from'] ?? ''), 'subject' => mb_decode_header($h['subject'] ?? ''), 'message_id' => trim($h['message-id'] ?? ''), 'date' => $h['date'] ?? null, 'text' => '', 'pdfs' => []];
    mb_walk($h, $body, $msg);
    return $msg;
}
function mb_headers(string $head): array {
    $out = [];
    foreach (preg_split("/\r?\n(?![ \t])/", $head) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $out[strtolower(trim($k))] = trim(preg_replace("/\r?\n[ \t]+/", ' ', $v)); }
    return $out;
}
function mb_decode_header(string $v): string { return function_exists('iconv_mime_decode') ? (iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $v) : $v; }
function mb_param(string $header, string $name): ?string { return preg_match('/' . $name . '\*?=\s*"?([^";]+)"?/i', $header, $m) ? mb_decode_header(trim($m[1])) : null; }
function mb_walk(array $h, string $body, array &$msg): void {
    $ct = $h['content-type'] ?? 'text/plain';
    if (stripos($ct, 'multipart/') === 0 && ($b = mb_param($ct, 'boundary'))) {
        foreach (explode('--' . $b, $body) as $part) {
            if (trim($part) === '' || str_starts_with(trim($part), '--')) continue;
            [$ph, $pb] = array_pad(preg_split("/\r?\n\r?\n/", ltrim($part, "\r\n"), 2), 2, '');
            mb_walk(mb_headers($ph), $pb, $msg);
        }
        return;
    }
    $enc = strtolower($h['content-transfer-encoding'] ?? '');
    $data = $enc === 'base64' ? base64_decode(preg_replace('/\s+/', '', $body)) : ($enc === 'quoted-printable' ? quoted_printable_decode($body) : $body);
    $name = mb_param($h['content-disposition'] ?? '', 'filename') ?? mb_param($ct, 'name');
    if (stripos($ct, 'application/pdf') === 0 || ($name && preg_match('/\.pdf$/i', $name)) || str_starts_with((string)$data, '%PDF')) { $msg['pdfs'][] = [$name ?: 'order.pdf', $data]; return; }
    if (stripos($ct, 'text/plain') === 0 && $msg['text'] === '') { $cs = mb_param($ct, 'charset') ?: 'UTF-8'; $msg['text'] = trim(@mb_convert_encoding($data, 'UTF-8', $cs) ?: $data); }
    elseif (stripos($ct, 'text/html') === 0 && $msg['text'] === '') $msg['text'] = trim(html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '</p>', '</tr>'], "\n", $data))));
}

/** takes a parsed message into the system: one incoming order per PDF (or one for the text when there is no PDF) */
function mb_take(int $cid, array $m): array {
    $ids = [];
    $docs = $m['pdfs'] ?: [[null, null]];
    foreach ($docs as $i => [$name, $pdf]) {
        $mid = ($m['message_id'] ?: sha1($m['from'] . $m['subject'] . $m['date'])) . ($i ? "#$i" : '');
        $dup = db()->prepare('SELECT id FROM inbound_orders WHERE company_id = ? AND email_message_id = ?'); $dup->execute([$cid, mb_substr($mid, 0, 255)]);
        if ($dup->fetchColumn()) continue;
        $read = or_read($cid, $pdf, $m['text']);
        $ids[] = ix_create($cid, null, ['source' => 'email', 'email_from' => $m['from'], 'email_subject' => $m['subject'], 'message_id' => $mid, 'email_body' => $m['text'],
            'received_at' => $m['date'] ? date('Y-m-d H:i:s', strtotime($m['date']) ?: time()) : date('Y-m-d H:i:s'), 'file_name' => $name, 'file_data' => $pdf, 'extraction' => $read['method'],
            'extraction_note' => trim(($read['note'] ?? '') . ' ' . ($read['data']['summary'] ?? ''))], $read['data'] ?? ['lines' => []]);
    }
    return $ids;
}
/** reads the unread messages of the orders mailbox */
function mb_fetch(int $cid, int $limit = 20): array {
    $host = trim(wf_setting($cid, 'intake.mail_host', '')); $user = trim(wf_setting($cid, 'intake.mail_user', '')); $pass = sc_get($cid, 'mail_password');
    if ($host === '' || $user === '' || !$pass) return ['configured' => false, 'created' => [], 'message' => 'The orders mailbox is not set up yet (Sales → Order set-up).'];
    $imap = new MbImap($host, (int)wf_setting($cid, 'intake.mail_port', '993'));
    try {
        [$ok] = $imap->cmd('LOGIN ' . MbImap::q($user) . ' ' . MbImap::q($pass));
        if (!$ok) throw new RuntimeException('The mail server refused the login: check the address and password');
        [$ok] = $imap->cmd('SELECT ' . MbImap::q(wf_setting($cid, 'intake.mail_folder', 'INBOX')));
        if (!$ok) throw new RuntimeException('The mail folder was not found');
        [, $r] = $imap->cmd('UID SEARCH UNSEEN');
        $uids = preg_match('/\* SEARCH([\d ]*)/', $r, $m) ? array_slice(array_filter(explode(' ', trim($m[1]))), 0, $limit) : [];
        $created = [];
        foreach ($uids as $uid) {
            [$ok, $raw] = $imap->cmd("UID FETCH $uid BODY.PEEK[]");
            if (!$ok || !preg_match('/\{(\d+)\}\r\n/', $raw, $mm, PREG_OFFSET_CAPTURE)) continue;
            $msg = substr($raw, $mm[0][1] + strlen($mm[0][0]), (int)$mm[1][0]);
            $created = array_merge($created, mb_take($cid, mb_parse($msg)));
            $imap->cmd("UID STORE $uid +FLAGS (\\Seen)");
        }
        return ['configured' => true, 'checked' => count($uids), 'created' => $created];
    } finally { $imap->close(); }
}
