<?php
// Department heads and per-employee tabs (core/dept_access.php). Any signed-in person may call; the handler allows the admin and the heads only.
//   GET /team-access                                  the departments I manage, their heads, members and each member's tabs
//   PUT /team-access/{dept}/people {heads:[ids], members:[ids]}          admin only
//   PUT /team-access/{dept}/members/{userId} {tabs: [paths] | null}      the head of {dept} or the admin; null = all his role allows
require_once __DIR__ . '/../core/dept_access.php';
$u = $GLOBALS['auth_user']; $parts = $GLOBALS['parts']; $m = $GLOBALS['method']; $b = $GLOBALS['body'];
$dept = $parts[1] ?? '';
if ($m === 'GET' && $dept === '') { $o = da_overview($u); if (!$o['is_admin'] && !$o['departments']) error_response('You do not head a department', 403); json_response($o); }
if ($m === 'PUT' && ($parts[2] ?? '') === 'people') json_response(da_set_people($u, $dept, $b));
if ($m === 'PUT' && ($parts[2] ?? '') === 'members' && ctype_digit($parts[3] ?? '')) json_response(da_set_tabs($u, $dept, (int)$parts[3], array_key_exists('tabs', $b) ? $b['tabs'] : null));
error_response('Not found', 404);
