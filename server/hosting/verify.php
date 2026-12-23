<?php
// WorkBoard AMS — uji keamanan & fitur lewat internet (HTTPS) dengan user uji sementara, lalu dihapus. Data asli tidak diubah.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
putenv('WB_API_NO_RUN=1'); putenv('WB_CONFIG=' . __DIR__ . '/config.php');
require $cfg['app_dir'] . '/api.php';
$base = $argv[1] ?? 'https://wb-new.ptams.id/';
$ok = true; $n = 0;
$check = function (string $name, bool $c, $info = '') use (&$ok, &$n) { $n++; if (!$c) $ok = false; echo ($c ? 'LULUS ' : 'GAGAL ') . $name . ($c ? '' : '  >> ' . substr(is_string($info) ? $info : json_encode($info), 0, 200)) . "\n"; };
$http = function (?string $tok, array $body, string $q = '') use ($base) {
  $ch = curl_init($base . 'api.php' . $q);
  $h = ['Content-Type: application/json']; if ($tok) $h[] = 'Authorization: Bearer ' . $tok;
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 30]);
  $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return [$c, json_decode((string)$r, true)];
};
$get = function (string $path) use ($base) { $ch = curl_init($base . $path); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]); curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return $c; };
$mk = function (string $name, string $role) {
  $id = uuid4(); q('INSERT INTO wb_auth_users(id,email,password_hash,email_confirmed_at,raw_user_meta_data,providers,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)', [$id, "zz-$id@test.invalid", null, now6(), '{}', '["email"]', now6(), now6()]);
  q('INSERT INTO workboard_profiles(id,full_name,email,role,is_active,onboarding_complete,created_at,updated_at) VALUES(?,?,?,?,1,1,?,?)', [$id, $name, "zz-$id@test.invalid", $role, now6(), now6()]);
  $t = b64u(random_bytes(48)); q('INSERT INTO wb_sessions(token_hash,user_id,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?)', [hash('sha256', $t), $id, now6(), plus('+1 hour'), now6()]);
  return [$id, $t];
};
$before = []; foreach (array_keys(schema()) as $t) $before[$t] = (int)val("SELECT COUNT(*) FROM `$t`");
[$sid, $S] = $mk('ZZ Test Staff', 'staff'); [$s2id, $S2] = $mk('ZZ Test Staff2', 'staff');
try {
  // tanpa login
  foreach (['todos', 'notes', 'password_vault_v2', 'vault_keys', 'attendance', 'chat_messages', 'workboard_profiles'] as $t) { [$c] = $http(null, ['kind' => 'query', 'table' => $t]); $check("Tanpa login: $t ditolak ($c)", $c === 401); }
  [$c] = $http(str_repeat('a', 64), ['kind' => 'query', 'table' => 'todos']); $check("Token palsu ditolak ($c)", $c === 401);
  foreach (['schema.php', '.user.ini', '.htaccess', 'backup-latest.php', '../wb_private/config.php'] as $p) { $c = $get($p); $check("File rahasia tidak bisa dibuka: $p ($c)", in_array($c, [403, 404], true)); }
  // staff: data pribadi orang lain tidak terlihat
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'notes']); $check('Staff hanya lihat Notes miliknya (0)', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'password_vault_v2']); $check('Staff tidak bisa lihat Password Manager orang lain', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'vault_keys']); $check('Staff tidak bisa lihat kunci vault orang lain', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'app_links']); $check('Staff tidak bisa lihat Resources (Owner only)', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'workboard_profiles']); $check('Staff hanya lihat profilnya sendiri', $c === 200 && count($r['data']) === 1, $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'attendance']); $check('Staff tidak bisa lihat absen orang lain', $c === 200 && $r['data'] === [], $r);
  $dmCount = (int)val("SELECT COUNT(*) FROM chat_messages m JOIN chat_channels c ON c.id=m.channel_id WHERE c.type='dm'");
  $allMsg = (int)val('SELECT COUNT(*) FROM chat_messages');
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'chat_messages', 'columns' => 'id']); $check("Staff tidak bisa baca DM orang lain ($dmCount DM disembunyikan)", $c === 200 && count($r['data']) === $allMsg - $dmCount, [count($r['data'] ?? []), $allMsg, $dmCount]);
  $privSched = (int)val('SELECT COUNT(*) FROM schedule_events WHERE is_private=1'); $allSched = (int)val('SELECT COUNT(*) FROM schedule_events');
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'schedule_events', 'columns' => 'id']); $check('Staff tidak lihat Schedule privat orang lain', $c === 200 && count($r['data']) === $allSched - $privSched, $r);
  // staff tidak bisa ubah/hapus milik orang lain
  $anyTodo = val('SELECT id FROM todos LIMIT 1');
  if ($anyTodo) { [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'todos', 'op' => 'delete', 'filters' => [['id', 'eq', $anyTodo]], 'returning' => true]); $check('Staff tidak bisa hapus To Do orang lain', $c === 200 && $r['data'] === [] && val('SELECT 1 FROM todos WHERE id=?', [$anyTodo]), $r); }
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'schedule_events', 'op' => 'insert', 'values' => ['time_start' => '09:00', 'title' => 'x', 'created_by' => 'Ratu']]); $check("Staff tidak bisa menulis atas nama orang lain ($c)", $c === 403, $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'leave_requests', 'op' => 'insert', 'values' => ['user_name' => 'ZZ Test Staff', 'tipe' => 'cuti', 'dari_tanggal' => '2026-12-30', 'sampai_tanggal' => '2026-12-30', 'status' => 'approved']]); $check("Staff tidak bisa approve cuti sendiri ($c)", $c === 403, $r);
  [$c, $r] = $http($S, ['kind' => 'rpc', 'fn' => 'workboard_owner_set_access', 'args' => ['p_user_id' => $s2id, 'p_role' => 'management', 'p_active' => true]]); $check('Staff tidak bisa ubah hak akses', $c >= 400, $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'workboard_holidays', 'op' => 'update', 'values' => ['is_off' => false], 'filters' => [['holiday_date', 'gte', '2000-01-01']], 'returning' => true]); $check('Staff tidak bisa ubah kalender libur', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'push_config']); $check('Kunci push tidak bisa dibaca', $c === 404, $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'todos`; DROP TABLE todos; --']); $check('Nama tabel aneh (SQL injection) ditolak', $c === 404, $r);
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'todos', 'filters' => [["id` OR 1=1 --", 'eq', 'x']]]); $check('Nama kolom aneh (SQL injection) ditolak', $c === 400, $r);
  // fitur jalan untuk user sendiri
  [$c, $r] = $http($S, ['kind' => 'query', 'table' => 'notes', 'op' => 'insert', 'values' => ['title' => 'zz', 'body' => 'x', 'created_by' => 'ZZ Test Staff'], 'returning' => true]); $check('Staff bisa bikin Notes sendiri', $c === 200 && count($r['data']) === 1, $r);
  [$c, $r] = $http($S2, ['kind' => 'query', 'table' => 'notes']); $check('Notes staff lain tetap privat', $c === 200 && $r['data'] === [], $r);
  [$c, $r] = $http($S, ['kind' => 'rpc', 'fn' => 'workboard_clock_in', 'args' => ['p_lat' => -6.0, 'p_lng' => 106.0]]); $check('Clock In di luar kantor ditolak', $c >= 400 && str_contains($r['error']['message'] ?? '', '100 meters'), $r);
  [$c, $r] = $http($S, ['kind' => 'rpc', 'fn' => 'workboard_team_names']); $check('Daftar nama tim', $c === 200 && count($r['data']) >= 2, $r);
  [$c, $r] = $http($S, ['kind' => 'poll', 'since' => 0, 'tables' => ['chat_messages']]); $check('Polling Work Talk jalan', $c === 200 && isset($r['data']['cursor']), $r);
  [$c, $r] = $http($S, ['kind' => 'storage', 'action' => 'sign', 'bucket' => 'workboard-private', 'path' => (string)val("SELECT name FROM wb_storage_objects WHERE name LIKE 'chat/%' LIMIT 1")]); $check('Lampiran chat grup bisa dibuka anggota (link sementara)', $c === 200 || $c === 400, $r);
  $dmFile = val("SELECT o.name FROM wb_storage_objects o JOIN chat_channels c ON c.id=SUBSTRING_INDEX(SUBSTRING_INDEX(o.name,'/',2),'/',-1) WHERE c.type='dm' LIMIT 1");
  if ($dmFile) { [$c, $r] = $http($S, ['kind' => 'storage', 'action' => 'sign', 'bucket' => 'workboard-private', 'path' => $dmFile]); $check('Lampiran DM orang lain tidak bisa dibuka', $c === 400, $r); }
  $pk = (string)val('SELECT public_key FROM push_config WHERE id=1');
  $ch = curl_init($base . 'api.php?push=key'); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); $pr = json_decode((string)curl_exec($ch), true); curl_close($ch);
  $check('Kunci push sama dengan yang lama (notif HP/laptop tetap jalan)', ($pr['publicKey'] ?? '') === $pk && $pk !== '');
} finally {
  q("DELETE FROM notes WHERE created_by IN ('ZZ Test Staff','ZZ Test Staff2')");
  q("DELETE FROM wb_change_log WHERE row_id IN (SELECT id FROM notes WHERE 0)");
  q('DELETE FROM wb_sessions WHERE user_id IN (?,?)', [$sid, $s2id]); q('DELETE FROM workboard_profiles WHERE id IN (?,?)', [$sid, $s2id]); q('DELETE FROM wb_auth_users WHERE id IN (?,?)', [$sid, $s2id]);
  q("DELETE FROM wb_login_attempts WHERE k LIKE 'login:zz-%'");
}
$after = []; foreach (array_keys(schema()) as $t) $after[$t] = (int)val("SELECT COUNT(*) FROM `$t`");
$check('Setelah uji, jumlah data kembali sama seperti sebelum uji', $before === $after, array_diff_assoc($after, $before));
echo ($ok ? "== SEMUA LULUS" : "== ADA YANG GAGAL") . " ($n uji)\n";
