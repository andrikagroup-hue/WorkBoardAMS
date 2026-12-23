<?php
// =====================================================================
//  WorkBoard AMS API — pengganti Supabase (MySQL/MariaDB + PHP 8)
//  Aturan akses (RLS), fungsi (RPC), login, file lampiran, push notif,
//  dan "realtime" (polling) dipindah 1:1 dari Supabase WorkBoard.
//  Rahasia (password database dll) TIDAK ada di sini: dibaca dari
//  ~/wb_private/config.php (di luar folder web).
// =====================================================================
declare(strict_types=1);
ini_set('display_errors', '0');

final class ApiError extends Exception {
  public int $http; public string $pgcode;
  public function __construct(string $m, int $http = 400, string $code = 'P0001') { parent::__construct($m); $this->http = $http; $this->pgcode = $code; }
}

// ---------------------------------------------------------------- dasar
function cfg(): array {
  static $c = null;
  if ($c === null) {
    foreach ([getenv('WB_CONFIG') ?: '', dirname(__DIR__) . '/wb_private/config.php', dirname(__DIR__, 2) . '/wb_private/config.php'] as $p) {
      if ($p && is_file($p)) { $c = require $p; break; }
    }
    if (!is_array($c)) throw new ApiError('Server is not configured', 500);
  }
  return $c;
}
function db(): PDO {
  static $pdo = null;
  if ($pdo === null) {
    $c = cfg();
    $pdo = new PDO('mysql:host=' . ($c['db_host'] ?? 'localhost') . ';dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
    $pdo->exec("SET time_zone='+00:00', NAMES utf8mb4 COLLATE utf8mb4_bin");
  }
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute(array_values($p)); return $s; }
function one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
function tx(callable $f) { $d = db(); if ($d->inTransaction()) return $f(); $d->beginTransaction(); try { $r = $f(); $d->commit(); return $r; } catch (Throwable $e) { if ($d->inTransaction()) $d->rollBack(); throw $e; } }
function schema(): array { static $s = null; if ($s === null) $s = require __DIR__ . '/schema.php'; return $s; }
function now6(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'); }
function plus(string $iv): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($iv)->format('Y-m-d H:i:s.u'); }
function today_utc(): string { return gmdate('Y-m-d'); }
function today_wib(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'); }
function uuid4(): string { $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
function jenc($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function low(?string $s): string { return mb_strtolower(trim((string)$s), 'UTF-8'); }
function is_uuid($v): bool { return is_string($v) && (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v); }

// waktu: Supabase menyimpan UTC; keluaran ISO seperti PostgREST
function ts_in($v): ?string {
  if ($v === null || $v === '') return null;
  try { $d = new DateTimeImmutable((string)$v, new DateTimeZone('UTC')); } catch (Throwable $e) { throw new ApiError('invalid input syntax for type timestamp with time zone: "' . $v . '"', 400, '22007'); }
  return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
}
function ts_out(?string $v): ?string {
  if ($v === null) return null;
  $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', strlen($v) === 19 ? $v . '.000000' : $v, new DateTimeZone('UTC'));
  if (!$d) return $v;
  $frac = rtrim($d->format('u'), '0');
  return $d->format('Y-m-d\TH:i:s') . ($frac !== '' ? '.' . $frac : '') . '+00:00';
}
function num_out($v) { if ($v === null) return null; $s = (string)$v; if (strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.'); return strpos($s, '.') !== false ? (float)$s : (abs((float)$s) < 9e15 ? (int)$s : (float)$s); }

// ---------------------------------------------------------------- nilai kolom
function col_in(string $type, $v, string $col) {
  if ($v === null) return null;
  switch ($type) {
    case 'uuid': if (!is_uuid((string)$v)) throw new ApiError('invalid input syntax for type uuid: "' . (is_scalar($v) ? $v : jenc($v)) . '"', 400, '22P02'); return strtolower((string)$v);
    case 'bool':
      if (is_bool($v)) return $v ? 1 : 0;
      $t = strtolower(trim((string)$v));
      if (in_array($t, ['true', 't', 'yes', 'y', 'on', '1'], true)) return 1;
      if (in_array($t, ['false', 'f', 'no', 'n', 'off', '0'], true)) return 0;
      throw new ApiError('invalid input syntax for type boolean: "' . $v . '"', 400, '22P02');
    case 'int': if (is_bool($v) || !is_numeric($v) || (float)$v != (int)$v) throw new ApiError('invalid input syntax for type integer: "' . (is_scalar($v) ? $v : jenc($v)) . '"', 400, '22P02'); return (int)$v;
    case 'float': if (is_bool($v) || !is_numeric($v)) throw new ApiError('invalid input syntax for type double precision: "' . (is_scalar($v) ? $v : jenc($v)) . '"', 400, '22P02'); return json_encode((float)$v); // tanpa kehilangan digit
    case 'num': if (is_bool($v) || !is_numeric($v)) throw new ApiError('invalid input syntax for type numeric: "' . (is_scalar($v) ? $v : jenc($v)) . '"', 400, '22P02'); return (string)$v;
    case 'date':
      $s = is_string($v) ? $v : (string)$v;
      if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $s) || !checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4))) throw new ApiError('invalid input syntax for type date: "' . $s . '"', 400, '22007');
      return substr($s, 0, 10);
    case 'time':
      $s = trim((string)$v);
      if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?$/', $s, $m) || (int)$m[1] > 24 || (int)$m[2] > 59) throw new ApiError('invalid input syntax for type time: "' . $s . '"', 400, '22007');
      return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
    case 'ts': return ts_in($v);
    case 'json': return jenc($v);
    case 'textarr':
      if (is_string($v)) { $t = trim($v); if ($t === '{}') $v = []; elseif (preg_match('/^\{(.*)\}$/s', $t, $m)) $v = str_getcsv($m[1]); else $v = [$v]; }
      if (!is_array($v)) $v = [$v];
      return jenc(array_values(array_map(fn($x) => $x === null ? null : (string)$x, $v)));
    default: return is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string)$v : jenc($v));
  }
}
function col_out(string $type, $v) {
  if ($v === null) return null;
  switch ($type) {
    case 'bool': return (bool)(int)$v;
    case 'int': return (int)$v;
    case 'float': return (float)$v;
    case 'num': return num_out($v);
    case 'ts': return ts_out((string)$v);
    case 'json': case 'textarr': return json_decode((string)$v, true, 512, JSON_BIGINT_AS_STRING);
    default: return (string)$v;
  }
}
function row_out(string $t, array $r, ?array $only = null): array {
  $cols = schema()[$t]['cols']; $o = [];
  foreach ($only ?? array_keys($cols) as $c) { if (array_key_exists($c, $r)) $o[$c] = col_out($cols[$c][0], $r[$c]); }
  return $o;
}
function default_for(array $def, string $type) {
  $d = $def[2];
  if ($d === null) return null;
  if ($d === 'gen') return uuid4();
  if ($d === 'now') return now6();
  if ($d === 'today') return today_utc();
  if ($d === 'me') return my_name();
  if (is_array($d) && array_key_exists('v', $d)) return col_in($type, $d['v'], '');
  return null;
}

// ---------------------------------------------------------------- sesi & user
$GLOBALS['ME'] = null; // ['user' => auth row, 'profile' => profile row|null, 'token_hash' => ...]
function token_from_request(): ?string {
  $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  if (preg_match('/^Bearer\s+([A-Za-z0-9_\-\.]{20,})$/', $h, $m)) return $m[1];
  $x = $_SERVER['HTTP_X_WB_TOKEN'] ?? '';
  return preg_match('/^[A-Za-z0-9_\-\.]{20,}$/', $x) ? $x : null;
}
function load_session(?string $token): ?array {
  if ($token === null || strlen($token) < 40) return null;
  $h = hash('sha256', $token);
  $s = one('SELECT * FROM wb_sessions WHERE token_hash=? AND expires_at>?', [$h, now6()]);
  if (!$s) return null;
  $u = one('SELECT * FROM wb_auth_users WHERE id=?', [$s['user_id']]);
  if (!$u) return null;
  if ($s['last_seen_at'] < plus('-10 minutes')) q('UPDATE wb_sessions SET last_seen_at=?, expires_at=? WHERE token_hash=?', [now6(), plus('+30 days'), $h]);
  $p = one('SELECT * FROM workboard_profiles WHERE id=?', [$u['id']]);
  return ['user' => $u, 'profile' => $p, 'token_hash' => $h];
}
function set_me(?array $me): void { $GLOBALS['ME'] = $me; }
function me(): ?array { return $GLOBALS['ME']; }
function uid(): ?string { return me()['user']['id'] ?? null; }
function active_profile(): ?array { $p = me()['profile'] ?? null; return ($p && (int)$p['is_active'] === 1) ? $p : null; }
function is_active(): bool { return active_profile() !== null; }
function my_name(): ?string { return active_profile()['full_name'] ?? null; }
function my_role(): ?string { return active_profile()['role'] ?? null; }
function is_owner(): bool { return my_role() === 'owner'; }
function can_manage(): bool { return in_array(my_role(), ['owner', 'management'], true); }
function require_login(): void { if (!me()) throw new ApiError('JWT expired', 401, 'PGRST301'); }
function reload_profile(): void { if (me()) { $m = me(); $m['profile'] = one('SELECT * FROM workboard_profiles WHERE id=?', [$m['user']['id']]); set_me($m); } }
function auth_user_obj(array $u): array {
  $meta = json_decode((string)($u['raw_user_meta_data'] ?? 'null'), true) ?: new stdClass();
  $prov = json_decode((string)($u['providers'] ?? '[]'), true) ?: [];
  return ['id' => $u['id'], 'aud' => 'authenticated', 'role' => 'authenticated', 'email' => $u['email'], 'email_confirmed_at' => ts_out($u['email_confirmed_at']),
    'last_sign_in_at' => ts_out($u['last_sign_in_at']), 'created_at' => ts_out($u['created_at']), 'updated_at' => ts_out($u['updated_at']),
    'app_metadata' => ['provider' => $prov[0] ?? 'email', 'providers' => $prov], 'user_metadata' => $meta];
}

// ---------------------------------------------------------------- aturan akses (sama dengan RLS Supabase)
// select/update/delete: fungsi -> [sql WHERE, params].  insert/ucheck: fungsi(baris baru) -> bool.
function sql_false(): array { return ['0=1', []]; }
function sql_true(): array { return ['1=1', []]; }
function visible_channels_sql(string $col): array { // channel yang boleh dilihat (RLS chat_channels SELECT)
  if (!is_active()) return sql_false();
  return ["$col IN (SELECT c.id FROM chat_channels c WHERE c.type<>'dm' OR JSON_CONTAINS(COALESCE(c.participants,'[]'), JSON_QUOTE(?)))", [my_name()]];
}
function channel_visible(?string $id): bool {
  if (!is_active() || !$id) return false;
  return (bool)val("SELECT 1 FROM chat_channels c WHERE c.id=? AND (c.type<>'dm' OR JSON_CONTAINS(COALESCE(c.participants,'[]'), JSON_QUOTE(?)))", [$id, my_name()]);
}
function policies(): array {
  static $P = null; if ($P !== null) return $P;
  $team = [ // tabel tim: privat hanya pembuat; Owner boleh ubah/hapus yang tidak privat
    'select' => fn() => is_active() ? ['(COALESCE(is_private,0)=0 OR created_by=?)', [my_name()]] : sql_false(),
    'insert' => fn($r) => is_active() && ($r['created_by'] ?? null) === my_name(),
    'update' => fn() => is_active() ? ['(created_by=? OR (? AND COALESCE(is_private,0)=0))', [my_name(), is_owner() ? 1 : 0]] : sql_false(),
    'ucheck' => fn($r) => is_active() && (($r['created_by'] ?? null) === my_name() || (is_owner() && !($r['is_private'] ?? 0))),
    'delete' => fn() => is_active() ? ['(created_by=? OR (? AND COALESCE(is_private,0)=0))', [my_name(), is_owner() ? 1 : 0]] : sql_false(),
  ];
  $own = fn(string $c) => [
    'select' => fn() => is_active() ? ["$c=?", [my_name()]] : sql_false(),
    'insert' => fn($r) => is_active() && ($r[$c] ?? null) === my_name(),
    'update' => fn() => is_active() ? ["$c=?", [my_name()]] : sql_false(),
    'ucheck' => fn($r) => is_active() && ($r[$c] ?? null) === my_name(),
    'delete' => fn() => is_active() ? ["$c=?", [my_name()]] : sql_false(),
  ];
  $owner = ['select' => fn() => is_owner() ? sql_true() : sql_false(), 'insert' => fn($r) => is_owner(), 'update' => fn() => is_owner() ? sql_true() : sql_false(), 'ucheck' => fn($r) => is_owner(), 'delete' => fn() => is_owner() ? sql_true() : sql_false()];
  $chSel = fn() => is_active() ? ["(type<>'dm' OR JSON_CONTAINS(COALESCE(participants,'[]'), JSON_QUOTE(?)))", [my_name()]] : sql_false();
  $chRow = fn($r) => is_active() && (($r['type'] ?? null) !== 'dm' || in_array(my_name(), is_array($p = json_decode((string)($r['participants'] ?? 'null'), true)) ? $p : [], true));
  $uidc = fn(string $c) => fn() => uid() ? ["$c=?", [uid()]] : sql_false();
  $P = [
    'app_links' => $owner,
    'attendance' => [ // tidak ada INSERT langsung: Clock In hanya lewat workboard_clock_in
      'select' => fn() => is_active() ? ['(user_name=? OR ?)', [my_name(), can_manage() ? 1 : 0]] : sql_false(),
      'update' => fn() => is_active() ? ['(user_name=? OR ?)', [my_name(), is_owner() ? 1 : 0]] : sql_false(),
      'ucheck' => fn($r) => is_active() && (($r['user_name'] ?? null) === my_name() || is_owner()),
      'delete' => fn() => is_owner() ? sql_true() : sql_false(),
    ],
    'chat_channels' => [
      'select' => $chSel,
      'insert' => fn($r) => $chRow($r) && ($r['created_by'] ?? null) === my_name(),
      'update' => $chSel, 'ucheck' => $chRow,
      'delete' => fn() => is_active() ? ['(created_by=? OR ?)', [my_name(), is_owner() ? 1 : 0]] : sql_false(),
    ],
    'chat_messages' => [
      'select' => fn() => visible_channels_sql('channel_id'),
      'insert' => fn($r) => is_active() && ($r['sender'] ?? null) === my_name() && channel_visible($r['channel_id'] ?? null),
      'update' => fn() => is_active() ? ['sender=?', [my_name()]] : sql_false(),
      'ucheck' => fn($r) => is_active() && ($r['sender'] ?? null) === my_name(),
      'delete' => fn() => is_active() ? ['sender=?', [my_name()]] : sql_false(),
    ],
    'leave_requests' => [
      'select' => fn() => is_active() ? ['(user_name=? OR ?)', [my_name(), can_manage() ? 1 : 0]] : sql_false(),
      'insert' => fn($r) => is_active() && ($r['user_name'] ?? null) === my_name() && ($r['status'] ?? null) === 'pending' && ($r['catatan_admin'] ?? null) === null && in_array($r['tipe'] ?? null, ['izin', 'sakit', 'cuti'], true),
      'update' => fn() => is_owner() ? sql_true() : sql_false(), 'ucheck' => fn($r) => is_owner(),
      'delete' => fn() => is_owner() ? sql_true() : sql_false(),
    ],
    'logbook_entries' => $team, 'project_portfolio' => $team, 'recurring_templates' => $team, 'schedule_events' => $team, 'time_plan_tracker' => $team, 'tracker_items' => $team,
    'mom_meetings' => [
      'select' => fn() => is_active() ? sql_true() : sql_false(),
      'insert' => fn($r) => is_active() && can_manage(),
      'update' => fn() => (is_active() && can_manage()) ? sql_true() : sql_false(), 'ucheck' => fn($r) => is_active() && can_manage(),
      'delete' => fn() => (is_active() && can_manage()) ? sql_true() : sql_false(),
    ],
    'notepad_items' => $own('created_by'), 'notes' => $own('created_by'), 'password_vault' => $own('created_by'), 'password_vault_v2' => $own('created_by'),
    'vault_keys' => $own('user_name'),
    'online_presence' => ['select' => fn() => is_active() ? sql_true() : sql_false()] + array_diff_key($own('user_name'), ['select' => 1]),
    'push_subscriptions' => ['select' => fn() => is_active() ? ['user_name=?', [my_name()]] : sql_false(), 'delete' => fn() => is_active() ? ['user_name=?', [my_name()]] : sql_false()],
    'todos' => [
      'select' => fn() => is_active() ? sql_true() : sql_false(),
      'insert' => fn($r) => is_active() && ($r['created_by'] ?? null) === my_name(),
      'update' => fn() => is_active() ? ['(created_by=? OR ? OR LOWER(TRIM(COALESCE(assigned_to,\'\')))=LOWER(TRIM(?)))', [my_name(), is_owner() ? 1 : 0, my_name()]] : sql_false(),
      'ucheck' => fn($r) => is_active() && (($r['created_by'] ?? null) === my_name() || is_owner() || low($r['assigned_to'] ?? '') === low(my_name())),
      'delete' => fn() => is_active() ? ['(created_by=? OR ?)', [my_name(), is_owner() ? 1 : 0]] : sql_false(),
    ],
    'workboard_holidays' => ['select' => fn() => sql_true(), 'insert' => fn($r) => is_owner(), 'update' => fn() => is_owner() ? sql_true() : sql_false(), 'ucheck' => fn($r) => is_owner(), 'delete' => fn() => is_owner() ? sql_true() : sql_false()],
    'workboard_kpi_daily_entries' => ['select' => $uidc('user_id'), 'insert' => fn($r) => uid() !== null && ($r['user_id'] ?? null) === uid(), 'delete' => $uidc('user_id')],
    'workboard_kpi_entries' => ['select' => $uidc('user_id'), 'insert' => fn($r) => uid() !== null && ($r['user_id'] ?? null) === uid(), 'update' => $uidc('user_id'), 'ucheck' => fn($r) => uid() !== null && ($r['user_id'] ?? null) === uid()],
    'workboard_profiles' => ['select' => fn() => uid() ? ['(id=? OR ?)', [uid(), is_owner() ? 1 : 0]] : sql_false()],
  ];
  return $P;
}
function policy(string $t, string $op) { return policies()[$t][$op] ?? null; }
function rls_error(string $t): ApiError { return new ApiError('new row violates row-level security policy for table "' . $t . '"', 403, '42501'); }

// ---------------------------------------------------------------- query builder (pengganti PostgREST)
function tmeta(string $t): array {
  $s = schema();
  if (!isset($s[$t]) || !empty($s[$t]['internal'])) throw new ApiError('relation "public.' . $t . '" does not exist', 404, '42P01');
  return $s[$t];
}
function qcol(array $m, string $c, string $t): string {
  if (!isset($m['cols'][$c])) throw new ApiError('column ' . $t . '.' . $c . ' does not exist', 400, '42703');
  return '`' . $c . '`';
}
function parse_list(string $s): array { // "(a,b,"c d")" -> [a,b,c d]
  $s = trim($s); if ($s !== '' && $s[0] === '(' && substr($s, -1) === ')') $s = substr($s, 1, -1);
  if (trim($s) === '') return [];
  return array_map(fn($x) => trim($x), str_getcsv($s, ',', '"', '\\'));
}
function compile_filters(string $t, array $m, array $filters): array {
  $w = []; $p = [];
  foreach ($filters as $f) {
    if (!is_array($f)) throw new ApiError('invalid filter', 400, 'PGRST100');
    [$col, $op, $v] = [(string)($f[0] ?? ''), (string)($f[1] ?? ''), $f[2] ?? null];
    $neg = false;
    if (str_starts_with($op, 'not.')) { $neg = true; $op = substr($op, 4); }
    $c = qcol($m, $col, $t); $type = $m['cols'][$col][0];
    switch ($op) {
      case 'eq': case 'neq': case 'gt': case 'gte': case 'lt': case 'lte':
        $sym = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
        if ($v === null) { $sql = '0=1'; break; }
        $sql = "$c $sym ?"; $p[] = in_array($type, ['json', 'textarr'], true) ? jenc($v) : col_in($type, $v, $col); break;
      case 'in':
        $vals = is_array($v) ? $v : parse_list((string)$v);
        $vals = array_values(array_filter($vals, fn($x) => $x !== null));
        if (!$vals) { $sql = '0=1'; break; }
        $sql = "$c IN (" . implode(',', array_fill(0, count($vals), '?')) . ')';
        foreach ($vals as $x) $p[] = col_in($type, $x, $col); break;
      case 'is':
        $vv = is_string($v) ? strtolower($v) : $v;
        if ($vv === null || $vv === 'null') $sql = "$c IS NULL";
        elseif ($vv === true || $vv === 'true') $sql = "$c = 1";
        elseif ($vv === false || $vv === 'false') $sql = "$c = 0";
        else throw new ApiError('invalid "is" filter', 400, 'PGRST100');
        break;
      case 'cs': // contains (array/json)
        $sql = "JSON_CONTAINS(COALESCE($c,'[]'), ?)"; $p[] = is_string($v) && $type === 'textarr' ? col_in('textarr', $v, $col) : jenc($v); break;
      case 'like': case 'ilike':
        $sql = $op === 'like' ? "$c LIKE ?" : "LOWER($c) LIKE LOWER(?)"; $p[] = str_replace('*', '%', (string)$v); break;
      default: throw new ApiError('unsupported filter ' . $op, 400, 'PGRST100');
    }
    $w[] = $neg ? "NOT ($sql)" : $sql;
  }
  return [$w, $p];
}
function order_sql(string $t, array $m, array $orders): string {
  $o = [];
  foreach ($orders as $x) {
    if (!is_array($x)) continue;
    $name = (string)($x[0] ?? ''); $c = qcol($m, $name, $t); $asc = ($x[1] ?? true) !== false; $nf = $x[2] ?? null;
    if ($nf === null) $nf = !$asc; // Postgres: ASC nulls last, DESC nulls first
    $type = $m['cols'][$name][0];
    $o[] = "($c IS NULL) " . ($nf ? 'DESC' : 'ASC');
    $o[] = ($type === 'text' ? "$c COLLATE utf8mb4_unicode_ci" : $c) . ($asc ? ' ASC' : ' DESC');
    if ($type === 'text') $o[] = $c . ($asc ? ' ASC' : ' DESC');
  }
  return $o ? ' ORDER BY ' . implode(', ', $o) : '';
}
function parse_columns(string $t, array $m, $cols): ?array {
  $cols = trim((string)($cols ?? '*'));
  if ($cols === '' || $cols === '*') return null;
  $out = [];
  foreach (explode(',', $cols) as $c) { $c = trim($c); if ($c === '') continue; if ($c === '*') return null; qcol($m, $c, $t); $out[] = $c; }
  return $out;
}

function api_query(array $a): array {
  require_login();
  $t = (string)($a['table'] ?? ''); $m = tmeta($t); $op = (string)($a['op'] ?? 'select');
  $filters = is_array($a['filters'] ?? null) ? $a['filters'] : [];
  [$fw, $fp] = compile_filters($t, $m, $filters);
  $cols = parse_columns($t, $m, $a['columns'] ?? '*');
  $ret = !empty($a['returning']);
  switch ($op) {
    case 'select': return do_select($t, $m, $fw, $fp, $cols, $a);
    case 'insert': case 'upsert': return do_insert($t, $m, $a['values'] ?? [], $op === 'upsert', (string)($a['onConflict'] ?? ''), !empty($a['ignoreDuplicates']), $ret, $cols);
    case 'update': return do_update($t, $m, is_array($a['values'] ?? null) ? $a['values'] : [], $fw, $fp, $ret, $cols);
    case 'delete': return do_delete($t, $m, $fw, $fp, $ret, $cols);
  }
  throw new ApiError('unknown operation', 400);
}
function sel_policy(string $t): array { $p = policy($t, 'select'); return $p ? $p() : sql_false(); }
function do_select(string $t, array $m, array $fw, array $fp, ?array $cols, array $a): array {
  [$ps, $pp] = sel_policy($t);
  $where = ' WHERE ' . implode(' AND ', array_merge([$ps], $fw));
  $params = array_merge($pp, $fp);
  $count = null;
  if (!empty($a['count'])) $count = (int)val("SELECT COUNT(*) FROM `$t`" . $where, $params);
  if (!empty($a['head'])) return ['data' => null, 'count' => $count];
  $sql = "SELECT * FROM `$t`" . $where . order_sql($t, $m, is_array($a['order'] ?? null) ? $a['order'] : []);
  $lim = isset($a['limit']) ? max(0, (int)$a['limit']) : null; $off = isset($a['offset']) ? max(0, (int)$a['offset']) : 0;
  if ($lim !== null) $sql .= ' LIMIT ' . $lim . ' OFFSET ' . $off; elseif ($off) $sql .= ' LIMIT 18446744073709551615 OFFSET ' . $off;
  $rows = array_map(fn($r) => row_out($t, $r, $cols), q($sql, $params)->fetchAll());
  return ['data' => $rows, 'count' => $count];
}
function visible_rows(string $t, array $m, array $ids, ?array $cols): array {
  if (!$ids || !$m['pk']) return [];
  [$ps, $pp] = sel_policy($t);
  $pk = $m['pk'];
  $rows = q("SELECT * FROM `$t` WHERE $ps AND `$pk` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge($pp, $ids))->fetchAll();
  $by = []; foreach ($rows as $r) $by[(string)$r[$pk]] = $r;
  $out = []; foreach ($ids as $id) if (isset($by[(string)$id])) $out[] = row_out($t, $by[(string)$id], $cols);
  return $out;
}
function do_insert(string $t, array $m, $values, bool $upsert, string $onConflict, bool $ignoreDup, bool $ret, ?array $cols): array {
  if (!is_array($values)) throw new ApiError('Empty or invalid json', 400, 'PGRST102');
  $rows = array_is_list($values) ? $values : [$values];
  $pk = $m['pk'];
  $conflict = $onConflict !== '' ? array_map('trim', explode(',', $onConflict)) : ($pk ? [$pk] : []);
  foreach ($conflict as $c) qcol($m, $c, $t);
  return tx(function () use ($t, $m, $rows, $upsert, $conflict, $ignoreDup, $ret, $cols, $pk) {
    $ids = [];
    foreach ($rows as $in) {
      if (!is_array($in)) throw new ApiError('Empty or invalid json', 400, 'PGRST102');
      foreach (array_keys($in) as $c) qcol($m, (string)$c, $t);
      $existing = null;
      if ($upsert && $conflict) {
        $w = []; $p = [];
        foreach ($conflict as $c) { if (!array_key_exists($c, $in)) { $w = null; break; } $w[] = "`$c`=?"; $p[] = col_in($m['cols'][$c][0], $in[$c], $c); }
        if ($w) $existing = one("SELECT * FROM `$t` WHERE " . implode(' AND ', $w) . ' FOR UPDATE', $p);
      }
      if ($existing) {
        if ($ignoreDup) continue;
        $pol = policy($t, 'update');
        if (!$pol) throw rls_error($t);
        [$us, $up] = $pol();
        if (!val("SELECT 1 FROM `$t` WHERE `$pk`=? AND $us", array_merge([$existing[$pk]], $up))) throw rls_error($t);
        apply_update($t, $m, [$existing], $in);
        $ids[] = $existing[$pk];
        continue;
      }
      $row = [];
      foreach ($m['cols'] as $c => $def) $row[$c] = array_key_exists($c, $in) ? col_in($def[0], $in[$c], $c) : default_for($def, $def[0]);
      foreach ($m['cols'] as $c => $def) if ($def[1] && $row[$c] === null) throw new ApiError('null value in column "' . $c . '" of relation "' . $t . '" violates not-null constraint', 400, '23502');
      $chk = policy($t, 'insert');
      if (!$chk || !$chk($row)) throw rls_error($t);
      check_row($t, $row);
      $names = array_keys($row);
      try {
        q("INSERT INTO `$t`(" . implode(',', array_map(fn($c) => "`$c`", $names)) . ') VALUES(' . implode(',', array_fill(0, count($names), '?')) . ')', array_values($row));
      } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) throw new ApiError('duplicate key value violates unique constraint "' . $t . '_pkey"', 409, '23505');
        throw $e;
      }
      if ($pk) $ids[] = $row[$pk];
      after_write($t, 'INSERT', null, $row);
    }
    return ['data' => $ret ? visible_rows($t, $m, $ids, $cols) : null, 'count' => null];
  });
}
function apply_update(string $t, array $m, array $targets, array $vals): void {
  $set = [];
  foreach ($vals as $c => $v) { qcol($m, (string)$c, $t); $set[$c] = col_in($m['cols'][$c][0], $v, (string)$c); }
  $pk = $m['pk'];
  foreach ($targets as $old) {
    $new = array_merge($old, $set);
    before_update($t, $old, $new);
    foreach ($m['cols'] as $c => $def) if ($def[1] && $new[$c] === null) throw new ApiError('null value in column "' . $c . '" of relation "' . $t . '" violates not-null constraint', 400, '23502');
    $chk = policy($t, 'ucheck');
    if (!$chk || !$chk($new)) throw rls_error($t);
    check_row($t, $new);
    $changed = [];
    foreach ($new as $c => $v) if (!array_key_exists($c, $old) || $old[$c] !== $v) $changed[$c] = $v;
    if ($changed) {
      try {
        q("UPDATE `$t` SET " . implode(',', array_map(fn($c) => "`$c`=?", array_keys($changed))) . " WHERE `$pk`=?", array_merge(array_values($changed), [$old[$pk]]));
      } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) throw new ApiError('duplicate key value violates unique constraint', 409, '23505');
        throw $e;
      }
    }
    after_write($t, 'UPDATE', $old, $new);
  }
}
function do_update(string $t, array $m, array $vals, array $fw, array $fp, bool $ret, ?array $cols): array {
  $pol = policy($t, 'update');
  if (!$pol) return ['data' => $ret ? [] : null, 'count' => null];
  [$us, $up] = $pol();
  [$ss, $sp] = sel_policy($t); // Postgres: UPDATE hanya kena baris yang juga boleh dilihat
  $pk = $m['pk'];
  return tx(function () use ($t, $m, $vals, $fw, $fp, $ret, $cols, $us, $up, $ss, $sp, $pk) {
    $targets = q("SELECT * FROM `$t` WHERE " . implode(' AND ', array_merge([$us, $ss], $fw)) . ' FOR UPDATE', array_merge($up, $sp, $fp))->fetchAll();
    apply_update($t, $m, $targets, $vals);
    return ['data' => $ret ? visible_rows($t, $m, array_column($targets, $pk), $cols) : null, 'count' => null];
  });
}
function do_delete(string $t, array $m, array $fw, array $fp, bool $ret, ?array $cols): array {
  $pol = policy($t, 'delete');
  if (!$pol) return ['data' => $ret ? [] : null, 'count' => null];
  [$ds, $dp] = $pol();
  [$ss, $sp] = sel_policy($t);
  $pk = $m['pk'];
  return tx(function () use ($t, $m, $fw, $fp, $ret, $cols, $ds, $dp, $ss, $sp, $pk) {
    $targets = q("SELECT * FROM `$t` WHERE " . implode(' AND ', array_merge([$ds, $ss], $fw)) . ' FOR UPDATE', array_merge($dp, $sp, $fp))->fetchAll();
    if ($targets) {
      $ids = array_column($targets, $pk);
      foreach ($targets as $old) cascade_delete($t, $old);
      foreach (array_chunk($ids, 200) as $ch) q("DELETE FROM `$t` WHERE `$pk` IN (" . implode(',', array_fill(0, count($ch), '?')) . ')', $ch);
      foreach ($targets as $old) after_write($t, 'DELETE', $old, null);
    }
    return ['data' => $ret ? array_map(fn($r) => row_out($t, $r, $cols), $targets) : null, 'count' => null];
  });
}

// ---------------------------------------------------------------- CHECK, FOREIGN KEY (sama dengan Supabase)
function check_row(string $t, array $row): void {
  $m = schema()[$t];
  foreach ($m['check'] ?? [] as $c => $allowed) {
    if ($row[$c] !== null && !in_array((string)$row[$c], $allowed, true)) throw new ApiError('new row for relation "' . $t . '" violates check constraint "' . $t . '_' . $c . '_check"', 400, '23514');
  }
  if ($t === 'tracker_items' && $row['progress_pct'] !== null && ((int)$row['progress_pct'] < 0 || (int)$row['progress_pct'] > 100)) throw new ApiError('new row for relation "tracker_items" violates check constraint "tracker_items_progress_pct_check"', 400, '23514');
  if ($t === 'workboard_kpi_entries' && !preg_match('/^[0-9]{4}-[0-9]{2}$/', (string)$row['period'])) throw new ApiError('new row for relation "workboard_kpi_entries" violates check constraint "workboard_kpi_entries_period_check"', 400, '23514');
  if ($t === 'chat_messages' && $row['channel_id'] !== null && !val('SELECT 1 FROM chat_channels WHERE id=?', [$row['channel_id']])) throw new ApiError('insert or update on table "chat_messages" violates foreign key constraint "chat_messages_channel_id_fkey"', 409, '23503');
  if ($t === 'logbook_entries' && $row['tracker_item_id'] !== null && !val('SELECT 1 FROM time_plan_tracker WHERE id=?', [$row['tracker_item_id']])) throw new ApiError('insert or update on table "logbook_entries" violates foreign key constraint "logbook_entries_tracker_item_id_fkey"', 409, '23503');
}
function cascade_delete(string $t, array $old): void {
  if ($t === 'chat_channels') { // ON DELETE CASCADE
    $msgs = q('SELECT * FROM chat_messages WHERE channel_id=?', [$old['id']])->fetchAll();
    if ($msgs) { q('DELETE FROM chat_messages WHERE channel_id=?', [$old['id']]); foreach ($msgs as $r) after_write('chat_messages', 'DELETE', $r, null); }
  }
  if ($t === 'time_plan_tracker') { // ON DELETE SET NULL
    $ls = q('SELECT * FROM logbook_entries WHERE tracker_item_id=?', [$old['id']])->fetchAll();
    if ($ls) { q('UPDATE logbook_entries SET tracker_item_id=NULL WHERE tracker_item_id=?', [$old['id']]); foreach ($ls as $r) after_write('logbook_entries', 'UPDATE', $r, array_merge($r, ['tracker_item_id' => null])); }
  }
}

// ---------------------------------------------------------------- pemicu (trigger) Supabase
function before_update(string $t, array $old, array &$new): void {
  if (!empty(schema()[$t]['touch'])) $new['updated_at'] = now6(); // update_updated_at()
  if ($t === 'attendance') guard_attendance($old, $new);
}
function haversine(float $lat, float $lng): float {
  $a = sin(deg2rad($lat - (-6.233613)) / 2) ** 2 + cos(deg2rad(-6.233613)) * cos(deg2rad($lat)) * sin(deg2rad($lng - 106.679085) / 2) ** 2;
  return 6371000 * 2 * asin(sqrt(min(1.0, $a)));
}
function guard_attendance(array $old, array &$new): void { // workboard_guard_attendance_update()
  if (is_owner()) return;
  if (!is_active()) throw new ApiError('Inactive WorkBoard account.');
  if ($old['user_name'] !== my_name()) throw new ApiError('You can only update your own attendance.');
  foreach (['user_name', 'tanggal', 'clock_in', 'status', 'terlambat_menit', 'lat_in', 'lng_in', 'foto_in', 'keterangan', 'created_at'] as $c) {
    $o = $old[$c]; $n = $new[$c];
    $same = ($o === null && $n === null) || ($o !== null && $n !== null && (in_array($c, ['lat_in', 'lng_in'], true) ? (float)$o === (float)$n : ($c === 'terlambat_menit' ? (int)$o === (int)$n : (string)$o === (string)$n)));
    if (!$same) throw new ApiError('Only clock-out fields can be updated after Clock In.');
  }
  if ($old['clock_out'] !== null) throw new ApiError('Attendance is already clocked out.');
  if ($old['clock_in'] === null || $new['clock_out'] === null) throw new ApiError('A valid Clock In and Clock Out are required.');
  if ($new['lat_out'] === null || $new['lng_out'] === null) throw new ApiError('GPS location is required for Clock Out.');
  if ($new['lat_out'] < -90 || $new['lat_out'] > 90) throw new ApiError('Invalid clock-out latitude.');
  if ($new['lng_out'] < -180 || $new['lng_out'] > 180) throw new ApiError('Invalid clock-out longitude.');
  if (haversine((float)$new['lat_out'], (float)$new['lng_out']) > 100) throw new ApiError('Clock Out is only allowed within 100 meters of the AMS office.');
  $new['clock_out'] = now6();
}
$GLOBALS['PUSH_QUEUE'] = [];
function after_write(string $t, string $op, ?array $old, ?array $new): void {
  $r = $new ?? $old; $pk = schema()[$t]['pk'] ?? null;
  q('INSERT INTO wb_change_log(tbl,op,row_id,channel_id,created_at) VALUES(?,?,?,?,?)', [$t, $op, $pk ? (string)$r[$pk] : null, $t === 'chat_messages' ? ($r['channel_id'] ?? null) : null, now6()]);
  // wb_push_notify()
  if ($t === 'todos' && $new) {
    $as = trim((string)($new['assigned_to'] ?? ''));
    if ($as !== '' && !(int)($new['is_done'] ?? 0) && !($op === 'UPDATE' && low($old['assigned_to'] ?? '') === low($as)) && low($as) !== low($new['created_by'] ?? '')) $GLOBALS['PUSH_QUEUE'][] = ['todo', $new['id']];
  }
  if ($t === 'chat_messages' && $op === 'INSERT') $GLOBALS['PUSH_QUEUE'][] = ['chat', $new['id']];
}

// ---------------------------------------------------------------- RPC (fungsi Supabase)
function rpc_list(): array {
  return [
    'workboard_clock_in' => function (array $a) {
      if (!is_active()) throw new ApiError('Inactive WorkBoard account.');
      $name = my_name(); if (trim((string)$name) === '') throw new ApiError('WorkBoard profile name is unavailable.');
      $lat = $a['p_lat'] ?? null; $lng = $a['p_lng'] ?? null; $foto = $a['p_foto'] ?? null; $ket = $a['p_keterangan'] ?? null;
      if ($lat === null || $lng === null) throw new ApiError('GPS location is required for Clock In.');
      $lat = (float)$lat; $lng = (float)$lng;
      if ($lat < -90 || $lat > 90) throw new ApiError('Invalid latitude.');
      if ($lng < -180 || $lng > 180) throw new ApiError('Invalid longitude.');
      if (haversine($lat, $lng) > 100) throw new ApiError('Clock In is only allowed within 100 meters of the AMS office.');
      $nowU = new DateTimeImmutable('now', new DateTimeZone('UTC'));
      $loc = $nowU->setTimezone(new DateTimeZone('Asia/Jakarta'));
      $date = $loc->format('Y-m-d');
      $start = new DateTimeImmutable($date . ' 08:00:00', new DateTimeZone('Asia/Jakarta'));
      $late = max(0, (int)floor(($loc->getTimestamp() + (int)$loc->format('u') / 1e6 - $start->getTimestamp()) / 60));
      $status = $late > 0 ? 'terlambat' : 'hadir';
      if ($late > 0 && trim((string)$ket) === '') throw new ApiError('Late Clock In requires a reason.');
      $lock = 'wb_att_' . md5($name . '|' . $date);
      q('SELECT GET_LOCK(?, 10)', [$lock]);
      try {
        return tx(function () use ($name, $date, $nowU, $status, $late, $lat, $lng, $foto, $ket) {
          if (val('SELECT 1 FROM attendance WHERE user_name=? AND tanggal=? LIMIT 1', [$name, $date])) throw new ApiError('Attendance already exists for today.');
          $id = uuid4(); $ts = $nowU->format('Y-m-d H:i:s.u');
          $row = ['id' => $id, 'user_name' => $name, 'tanggal' => $date, 'clock_in' => $ts, 'clock_out' => null, 'status' => $status, 'terlambat_menit' => $late,
            'lat_in' => $lat, 'lng_in' => $lng, 'lat_out' => null, 'lng_out' => null, 'foto_in' => $foto, 'foto_out' => null, 'keterangan' => trim((string)$ket) === '' ? null : trim((string)$ket), 'created_at' => now6()];
          q('INSERT INTO attendance(' . implode(',', array_keys($row)) . ') VALUES(' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
          after_write('attendance', 'INSERT', null, $row);
          return [['id' => $id, 'tanggal' => $date, 'clock_in' => ts_out($ts), 'status' => $status, 'terlambat_menit' => $late]];
        });
      } finally { q('SELECT RELEASE_LOCK(?)', [$lock]); }
    },
    'workboard_complete_onboarding' => function (array $a) {
      if (!uid()) throw new ApiError('Authentication required');
      $name = trim((string)($a['p_full_name'] ?? '')); $role = strtolower((string)($a['p_role'] ?? 'staff'));
      if ($name === '') throw new ApiError('Full name is required');
      if (!in_array($role, ['staff', 'management'], true)) $role = 'staff';
      q('SELECT GET_LOCK(?, 10)', ['wb_owner_bootstrap']);
      try {
        tx(function () use ($name, &$role) {
          $cur = val('SELECT role FROM workboard_profiles WHERE id=? FOR UPDATE', [uid()]);
          if ($cur === null) throw new ApiError('WorkBoard profile not found');
          $ownerExists = (bool)val("SELECT 1 FROM workboard_profiles WHERE role='owner' AND id<>? LIMIT 1", [uid()]);
          if ($cur === 'owner') $role = 'owner'; elseif (!$ownerExists && low($name) === 'ratu') $role = 'owner';
          if (val('SELECT 1 FROM workboard_profiles WHERE LOWER(TRIM(full_name))=? AND id<>? LIMIT 1', [low($name), uid()])) throw new ApiError('That WorkBoard name is already in use');
          q('UPDATE workboard_profiles SET full_name=?, role=?, email=?, onboarding_complete=1, updated_at=? WHERE id=?', [$name, $role, me()['user']['email'], now6(), uid()]);
        });
      } finally { q('SELECT RELEASE_LOCK(?)', ['wb_owner_bootstrap']); }
      reload_profile();
      return null;
    },
    'workboard_manage_leave_status' => function (array $a) {
      $st = strtolower(trim((string)($a['p_status'] ?? '')));
      if (!is_owner()) throw new ApiError('Only the Owner can approve or reject leave');
      if (!in_array($st, ['pending', 'approved', 'rejected'], true)) throw new ApiError('Invalid leave status');
      $id = (string)($a['p_leave_id'] ?? ''); if (!is_uuid($id)) throw new ApiError('invalid input syntax for type uuid: "' . $id . '"', 400, '22P02');
      $old = one('SELECT * FROM leave_requests WHERE id=?', [strtolower($id)]);
      if (!$old) throw new ApiError('Leave request not found');
      $note = $st === 'rejected' ? (trim((string)($a['p_admin_note'] ?? '')) === '' ? null : trim((string)$a['p_admin_note'])) : null;
      q('UPDATE leave_requests SET status=?, catatan_admin=? WHERE id=?', [$st, $note, $old['id']]);
      after_write('leave_requests', 'UPDATE', $old, array_merge($old, ['status' => $st, 'catatan_admin' => $note]));
      return null;
    },
    'workboard_owner_set_access' => function (array $a) {
      $role = strtolower((string)($a['p_role'] ?? 'staff'));
      if (!is_owner()) throw new ApiError('Owner access required');
      if (!in_array($role, ['staff', 'management'], true)) throw new ApiError('Role must be staff or management');
      $id = strtolower((string)($a['p_user_id'] ?? ''));
      $tr = is_uuid($id) ? val('SELECT role FROM workboard_profiles WHERE id=?', [$id]) : null;
      if ($tr === null) throw new ApiError('User not found');
      if ($tr === 'owner') throw new ApiError('Owner access cannot be changed here');
      $active = (array_key_exists('p_active', $a) && $a['p_active'] !== null) ? col_in('bool', $a['p_active'], 'p_active') : 1;
      q('UPDATE workboard_profiles SET role=?, is_active=?, updated_at=? WHERE id=?', [$role, $active, now6(), $id]);
      return null;
    },
    'workboard_report_employees' => function (array $a) {
      return q("SELECT full_name FROM workboard_profiles WHERE is_active=1 AND (? OR id=?) ORDER BY LOWER(full_name) COLLATE utf8mb4_unicode_ci, full_name", [can_manage() ? 1 : 0, uid()])->fetchAll();
    },
    'workboard_team_names' => function (array $a) {
      if (!is_active()) return [];
      return q("SELECT full_name FROM workboard_profiles WHERE is_active=1 AND TRIM(COALESCE(full_name,''))<>'' ORDER BY full_name COLLATE utf8mb4_unicode_ci, full_name")->fetchAll();
    },
    'workboard_rollover_schedule' => fn(array $a) => rollover_schedule(),
    'workboard_save_push_subscription' => function (array $a) {
      if (!is_active()) throw new ApiError('Not active');
      $ep = (string)($a['p_endpoint'] ?? ''); $k = (string)($a['p_p256dh'] ?? ''); $au = (string)($a['p_auth'] ?? '');
      if (!preg_match('#^https://#', $ep) || strlen($ep) > 700 || $k === '' || $au === '') throw new ApiError('Invalid push subscription');
      $ua = isset($a['p_ua']) ? mb_substr((string)$a['p_ua'], 0, 300) : null;
      $ex = one('SELECT id FROM push_subscriptions WHERE endpoint=?', [$ep]);
      if ($ex) q('UPDATE push_subscriptions SET user_name=?, p256dh=?, auth=?, user_agent=?, updated_at=? WHERE id=?', [my_name(), $k, $au, $ua, now6(), $ex['id']]);
      else q('INSERT INTO push_subscriptions(id,user_name,endpoint,p256dh,auth,user_agent,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)', [uuid4(), my_name(), $ep, $k, $au, $ua, now6(), now6()]);
      return null;
    },
  ];
}
function is_off_day(string $d): bool { // workboard_is_off_day(): Minggu atau tanggal merah (is_off)
  return (int)(new DateTimeImmutable($d))->format('N') === 7 || (bool)val('SELECT 1 FROM workboard_holidays WHERE holiday_date=? AND is_off=1', [$d]);
}
function rollover_schedule(): array { // workboard_rollover_schedule() — aturan sama persis
  return tx(function () {
    $today = today_wib();
    $done = q("SELECT * FROM schedule_events WHERE event_date<? AND category='green' FOR UPDATE", [$today])->fetchAll();
    if ($done) { q("DELETE FROM schedule_events WHERE event_date<? AND category='green'", [$today]); foreach ($done as $r) after_write('schedule_events', 'DELETE', $r, null); }
    if (is_off_day($today)) return ['today' => $today, 'off_day' => true, 'deleted_done' => count($done), 'deleted_duplicate' => 0, 'moved' => 0];
    $dupes = q("SELECT o.* FROM schedule_events o WHERE o.event_date<? AND COALESCE(o.category,'blue')<>'green' AND EXISTS (SELECT 1 FROM schedule_events t WHERE t.event_date=? AND COALESCE(t.created_by,'')=COALESCE(o.created_by,'') AND LOWER(TRIM(COALESCE(t.title,'')))=LOWER(TRIM(COALESCE(o.title,''))) AND t.time_start <=> o.time_start)", [$today, $today])->fetchAll();
    foreach ($dupes as $r) { q('DELETE FROM schedule_events WHERE id=?', [$r['id']]); after_write('schedule_events', 'DELETE', $r, null); }
    $move = q("SELECT * FROM schedule_events WHERE event_date<? AND COALESCE(category,'blue')<>'green'", [$today])->fetchAll();
    foreach ($move as $r) {
      q('UPDATE schedule_events SET carried_from=COALESCE(carried_from, event_date), event_date=?, updated_at=? WHERE id=?', [$today, now6(), $r['id']]);
      after_write('schedule_events', 'UPDATE', $r, array_merge($r, ['event_date' => $today]));
    }
    return ['today' => $today, 'off_day' => false, 'deleted_done' => count($done), 'deleted_duplicate' => count($dupes), 'moved' => count($move)];
  });
}

// ---------------------------------------------------------------- login (pengganti Supabase Auth)
function new_session(array $u): array {
  $token = b64u(random_bytes(48));
  q('DELETE FROM wb_sessions WHERE expires_at<=?', [now6()]);
  q('INSERT INTO wb_sessions(token_hash,user_id,created_at,expires_at,last_seen_at,user_agent) VALUES(?,?,?,?,?,?)', [hash('sha256', $token), $u['id'], now6(), plus('+30 days'), now6(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250)]);
  q('UPDATE wb_auth_users SET last_sign_in_at=?, updated_at=? WHERE id=?', [now6(), now6(), $u['id']]);
  $u = one('SELECT * FROM wb_auth_users WHERE id=?', [$u['id']]);
  return ['access_token' => $token, 'token_type' => 'bearer', 'expires_in' => 2592000, 'expires_at' => time() + 2592000, 'user' => auth_user_obj($u)];
}
function throttle(string $key): void {
  $att = one('SELECT * FROM wb_login_attempts WHERE k=?', [$key]);
  if ($att && $att['blocked_until'] !== null && $att['blocked_until'] > now6()) throw new ApiError('Too many attempts. Please try again in a few minutes.', 429);
}
function fail_attempt(string $key, int $max = 5): void {
  $att = one('SELECT * FROM wb_login_attempts WHERE k=?', [$key]);
  if ($att) {
    $cnt = ($att['last_failed_at'] < plus('-30 minutes')) ? 1 : ((int)$att['failed_count'] + 1);
    q('UPDATE wb_login_attempts SET failed_count=?, blocked_until=?, last_failed_at=? WHERE k=?', [$cnt, $cnt >= $max ? plus('+15 minutes') : null, now6(), $key]);
  } else q('INSERT INTO wb_login_attempts(k,failed_count,blocked_until,last_failed_at) VALUES(?,1,NULL,?)', [$key, now6()]);
}
function create_auth_user(string $email, ?string $hash, array $meta, string $provider, bool $confirmed, ?string $googleSub = null): array { // + handle_new_workboard_user()
  q('SELECT GET_LOCK(?, 10)', ['wb_owner_bootstrap']);
  try {
    return tx(function () use ($email, $hash, $meta, $provider, $confirmed, $googleSub) {
      $id = uuid4();
      q('INSERT INTO wb_auth_users(id,email,password_hash,email_confirmed_at,raw_user_meta_data,providers,google_sub,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)',
        [$id, $email, $hash, $confirmed ? now6() : null, jenc($meta ?: new stdClass()), jenc([$provider]), $googleSub, now6(), now6()]);
      $name = trim((string)($meta['full_name'] ?? $meta['name'] ?? explode('@', $email)[0]));
      if ($name === '') $name = 'WorkBoard User';
      $req = strtolower((string)($meta['requested_role'] ?? 'staff')); if (!in_array($req, ['staff', 'management'], true)) $req = 'staff';
      $ownerExists = (bool)val("SELECT 1 FROM workboard_profiles WHERE role='owner' LIMIT 1");
      $role = (!$ownerExists && low($name) === 'ratu') ? 'owner' : $req; // Owner tidak pernah dari permintaan user
      $completed = isset($meta['requested_role']) && trim((string)($meta['full_name'] ?? '')) !== '';
      q('INSERT INTO workboard_profiles(id,full_name,email,role,is_active,onboarding_complete,created_at,updated_at) VALUES(?,?,?,?,1,?,?,?)', [$id, $name, $email, $role, $completed ? 1 : 0, now6(), now6()]);
      return one('SELECT * FROM wb_auth_users WHERE id=?', [$id]);
    });
  } finally { q('SELECT RELEASE_LOCK(?)', ['wb_owner_bootstrap']); }
}
function app_url(): string {
  $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
  if ($h !== '' && in_array($h, (array)(cfg()['hosts'] ?? ['wb.ptams.id', 'wb-new.ptams.id']), true)) return 'https://' . $h . '/';
  return rtrim((string)(cfg()['app_url'] ?? 'https://wb.ptams.id'), '/') . '/';
}
function send_mail(string $to, string $subject, string $text): bool {
  $from = (string)(cfg()['mail_from'] ?? '');
  if ($from === '') return false;
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, "From: WorkBoard AMS <$from>\r\nContent-Type: text/plain; charset=UTF-8");
}
function make_link_token(string $uid, string $kind, string $ttl): string {
  $t = b64u(random_bytes(32));
  q('INSERT INTO wb_auth_tokens(token_hash,user_id,kind,expires_at,created_at) VALUES(?,?,?,?,?)', [hash('sha256', $t), $uid, $kind, plus($ttl), now6()]);
  return $t;
}
function use_link_token(string $t, string $kind, bool $consume): ?array {
  if (strlen($t) < 30) return null;
  $r = one('SELECT * FROM wb_auth_tokens WHERE token_hash=? AND kind=? AND expires_at>? AND used_at IS NULL', [hash('sha256', $t), $kind, now6()]);
  if (!$r) return null;
  if ($consume) q('UPDATE wb_auth_tokens SET used_at=? WHERE token_hash=?', [now6(), $r['token_hash']]);
  return one('SELECT * FROM wb_auth_users WHERE id=?', [$r['user_id']]);
}
function google_verify(string $idToken): array {
  $cid = (string)(cfg()['google_client_id'] ?? '');
  if ($cid === '') throw new ApiError('Google sign-in is not configured yet. Please sign in with email and password.');
  $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken));
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$raw, true);
  if ($code !== 200 || !is_array($j)) throw new ApiError('Google sign-in failed. Please try again.', 401);
  if (($j['aud'] ?? '') !== $cid || !in_array($j['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true) || (int)($j['exp'] ?? 0) < time()) throw new ApiError('Google sign-in failed. Please try again.', 401);
  if (!in_array($j['email_verified'] ?? '', [true, 'true'], true) || empty($j['email']) || empty($j['sub'])) throw new ApiError('Your Google email is not verified.', 401);
  return $j;
}
function auth_api(string $act, array $a): array {
  switch ($act) {
    case 'config': return ['google_client_id' => (string)(cfg()['google_client_id'] ?? '')];
    case 'session':
      if (!me()) throw new ApiError('Session expired', 401);
      return ['user' => auth_user_obj(me()['user'])];
    case 'login': {
      $email = low((string)($a['email'] ?? '')); $pw = (string)($a['password'] ?? '');
      $key = 'login:' . $email;
      throttle($key);
      $u = $email !== '' ? one('SELECT * FROM wb_auth_users WHERE email=?', [$email]) : null;
      if (!$u || !$u['password_hash'] || !password_verify($pw, $u['password_hash'])) { fail_attempt($key); throw new ApiError('Invalid login credentials', 400); }
      if ($u['email_confirmed_at'] === null) throw new ApiError('Email not confirmed', 400);
      q('DELETE FROM wb_login_attempts WHERE k=?', [$key]);
      return ['session' => new_session($u)];
    }
    case 'signup': {
      $email = low((string)($a['email'] ?? '')); $pw = (string)($a['password'] ?? '');
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError('Unable to validate email address: invalid format', 400);
      if (strlen($pw) < 8) throw new ApiError('Password should be at least 8 characters.', 400);
      throttle('mail:' . $email); fail_attempt('mail:' . $email, 4); throttle('signup:all'); fail_attempt('signup:all', 20);
      if (one('SELECT id FROM wb_auth_users WHERE email=?', [$email])) throw new ApiError('User already registered', 400);
      $meta = is_array($a['data'] ?? null) ? array_intersect_key($a['data'], ['full_name' => 1, 'requested_role' => 1]) : [];
      $meta = array_map(fn($v) => mb_substr(trim((string)$v), 0, 120), $meta);
      $u = create_auth_user($email, password_hash($pw, PASSWORD_BCRYPT), $meta, 'email', false);
      $t = make_link_token($u['id'], 'verify', '+24 hours');
      send_mail($email, 'Confirm your WorkBoard AMS account', "Hello,\n\nPlease confirm your WorkBoard AMS account by opening this link:\n" . app_url() . 'api.php?auth=verify&t=' . $t . "\n\nIf you did not sign up, you can ignore this email.\n");
      return ['user' => auth_user_obj($u), 'session' => null];
    }
    case 'google': {
      $j = google_verify((string)($a['id_token'] ?? ''));
      $nonce = (string)($a['nonce'] ?? '');
      if (strlen($nonce) < 16 || !hash_equals($nonce, (string)($j['nonce'] ?? ''))) throw new ApiError('Google sign-in failed. Please try again.', 401);
      $email = low((string)$j['email']);
      $u = one('SELECT * FROM wb_auth_users WHERE google_sub=?', [$j['sub']]) ?? one('SELECT * FROM wb_auth_users WHERE email=?', [$email]);
      $gmeta = ['iss' => 'https://accounts.google.com', 'sub' => $j['sub'], 'name' => $j['name'] ?? '', 'email' => $email, 'picture' => $j['picture'] ?? '', 'full_name' => $j['name'] ?? '', 'avatar_url' => $j['picture'] ?? '', 'email_verified' => true, 'provider_id' => $j['sub']];
      if ($u) {
        $prov = json_decode((string)$u['providers'], true) ?: []; if (!in_array('google', $prov, true)) $prov[] = 'google';
        $meta = json_decode((string)$u['raw_user_meta_data'], true) ?: [];
        q('UPDATE wb_auth_users SET google_sub=?, providers=?, raw_user_meta_data=?, email_confirmed_at=COALESCE(email_confirmed_at, ?), updated_at=? WHERE id=?', [$j['sub'], jenc($prov), jenc(array_merge($meta, $gmeta)), now6(), now6(), $u['id']]);
      } else {
        $u = create_auth_user($email, null, $gmeta, 'google', true, (string)$j['sub']);
      }
      return ['session' => new_session(one('SELECT * FROM wb_auth_users WHERE id=?', [$u['id']]))];
    }
    case 'forgot': {
      $email = low((string)($a['email'] ?? ''));
      throttle('mail:' . $email); fail_attempt('mail:' . $email, 4);
      $u = $email !== '' ? one('SELECT * FROM wb_auth_users WHERE email=?', [$email]) : null;
      if ($u) {
        $t = make_link_token($u['id'], 'recovery', '+1 hour');
        send_mail($email, 'Reset your WorkBoard AMS password', "Hello,\n\nOpen this link to choose a new WorkBoard AMS password (valid for 1 hour):\n" . app_url() . '#wb_recovery=' . $t . "\n\nIf you did not ask for this, you can ignore this email.\n");
      }
      return ['ok' => true];
    }
    case 'recovery_check': {
      $u = use_link_token((string)($a['token'] ?? ''), 'recovery', false);
      if (!$u) throw new ApiError('Email link is invalid or has expired', 401);
      return ['user' => auth_user_obj($u)];
    }
    case 'update_user': {
      $pw = (string)($a['password'] ?? '');
      if (strlen($pw) < 8) throw new ApiError('Password should be at least 8 characters.', 400);
      $u = null;
      if (!empty($a['recovery_token'])) {
        $u = use_link_token((string)$a['recovery_token'], 'recovery', true);
        if (!$u) throw new ApiError('Email link is invalid or has expired', 401);
      } elseif (me()) $u = me()['user'];
      if (!$u) throw new ApiError('Auth session missing!', 401);
      $prov = json_decode((string)$u['providers'], true) ?: []; if (!in_array('email', $prov, true)) array_unshift($prov, 'email');
      q('UPDATE wb_auth_users SET password_hash=?, providers=?, email_confirmed_at=COALESCE(email_confirmed_at, ?), updated_at=? WHERE id=?', [password_hash($pw, PASSWORD_BCRYPT), jenc($prov), now6(), now6(), $u['id']]);
      if (me()) q('DELETE FROM wb_sessions WHERE user_id=? AND token_hash<>?', [$u['id'], me()['token_hash']]); else q('DELETE FROM wb_sessions WHERE user_id=?', [$u['id']]);
      return ['user' => auth_user_obj(one('SELECT * FROM wb_auth_users WHERE id=?', [$u['id']]))];
    }
    case 'logout':
      if (me()) q('DELETE FROM wb_sessions WHERE token_hash=?', [me()['token_hash']]);
      return ['ok' => true];
  }
  throw new ApiError('Unknown auth action', 400);
}

// ---------------------------------------------------------------- file lampiran (pengganti Supabase Storage)
function files_root(): string { return rtrim((string)(cfg()['files_dir'] ?? (dirname(__DIR__) . '/wb_private/files')), '/'); }
function clean_obj_path(string $bucket, string $path): string {
  if (!in_array($bucket, ['workboard-private', 'attachments'], true)) throw new ApiError('Bucket not found', 404);
  $path = ltrim($path, '/');
  if ($path === '' || mb_strlen($path) > 700 || str_contains($path, '..') || str_contains($path, "\0") || str_contains($path, '\\')) throw new ApiError('Invalid key', 400);
  return $path;
}
function storage_can(string $op, string $bucket, string $name): bool { // aturan storage.objects Supabase
  if (!is_active()) return false;
  $s = explode('/', $name); $seg = fn(int $i) => $s[$i - 1] ?? '';
  $me = my_name(); $uid = uid();
  if ($bucket === 'attachments') return $op === 'select' && can_read_legacy_attachment($name);
  $ownRes = in_array($seg(1), ['logbook', 'portfolio', 'notes', 'notepad'], true) && $seg(3) === $uid;
  $ownChat = $seg(1) === 'chat' && $seg(4) === $uid;
  if ($op === 'insert') return $ownRes || ($ownChat && channel_visible(is_uuid($seg(2)) ? strtolower($seg(2)) : null));
  if ($op === 'delete') return $ownRes || $ownChat;
  if ($ownRes || $ownChat) return true;
  $id = $seg(2); if (!is_uuid($id)) return false;
  switch ($seg(1)) {
    case 'logbook': return (bool)val('SELECT 1 FROM logbook_entries WHERE id=? AND (COALESCE(is_private,0)=0 OR created_by=?)', [$id, $me]);
    case 'portfolio': return (bool)val('SELECT 1 FROM project_portfolio WHERE id=? AND (COALESCE(is_private,0)=0 OR created_by=?)', [$id, $me]);
    case 'notes': return (bool)val('SELECT 1 FROM notes WHERE id=? AND created_by=?', [$id, $me]);
    case 'notepad': return (bool)val('SELECT 1 FROM notepad_items WHERE id=? AND created_by=?', [$id, $me]);
    case 'chat': return channel_visible($id);
  }
  return false;
}
function can_read_legacy_attachment(string $name): bool { // workboard_can_read_legacy_attachment()
  if ($name === '' || !is_active()) return false;
  $me = my_name(); $enc = str_replace(' ', '%20', $name);
  $has = fn(string $col) => "(LOCATE(?, COALESCE($col,''))>0 OR LOCATE(?, COALESCE($col,''))>0)";
  if (val('SELECT 1 FROM logbook_entries l WHERE (COALESCE(l.is_private,0)=0 OR l.created_by=?) AND (' . $has('l.attachments') . ' OR ' . $has('l.body') . ') LIMIT 1', [$me, $name, $enc, $name, $enc])) return true;
  if (val('SELECT 1 FROM project_portfolio p WHERE (COALESCE(p.is_private,0)=0 OR p.created_by=?) AND ' . $has('p.attachments') . ' LIMIT 1', [$me, $name, $enc])) return true;
  if (val('SELECT 1 FROM notes n WHERE n.created_by=? AND ' . $has('n.body') . ' LIMIT 1', [$me, $name, $enc])) return true;
  if (val('SELECT 1 FROM notepad_items n WHERE n.created_by=? AND ' . $has('n.body') . ' LIMIT 1', [$me, $name, $enc])) return true;
  [$vs, $vp] = visible_channels_sql('m.channel_id');
  if (val('SELECT 1 FROM chat_messages m WHERE ' . $vs . ' AND ' . $has('m.attachments') . ' LIMIT 1', array_merge($vp, [$name, $enc]))) return true;
  return false;
}
function sign_obj(string $bucket, string $path, int $ttl): string {
  $exp = time() + max(10, min($ttl, 7 * 86400));
  $payload = b64u(jenc(['b' => $bucket, 'p' => $path, 'e' => $exp]));
  $sig = b64u(hash_hmac('sha256', $payload, (string)cfg()['sign_secret'], true));
  return app_url() . 'storage/v1/object/sign/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $path))) . '?token=' . $payload . '.' . $sig;
}
function serve_file(string $bucket, string $path, string $downloadName = ''): void {
  $obj = one('SELECT * FROM wb_storage_objects WHERE bucket=? AND name=?', [$bucket, $path]);
  $file = files_root() . '/' . $bucket . '/' . $path;
  if (!$obj || !is_file($file)) { http_response_code(404); header('Content-Type: application/json'); echo jenc(['statusCode' => '404', 'error' => 'not_found', 'message' => 'Object not found']); exit; }
  $mime = $obj['mime'] ?: 'application/octet-stream';
  $inline = (bool)preg_match('#^image/(png|jpe?g|gif|webp)$#i', $mime);
  header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
  header('Content-Length: ' . filesize($file));
  header('Cache-Control: private, max-age=300');
  header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
  header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes($downloadName !== '' ? $downloadName : basename($path), '"\\') . '"');
  readfile($file); exit;
}
function storage_api(string $act, array $a): array {
  require_login();
  $bucket = (string)($a['bucket'] ?? '');
  if ($act === 'sign') {
    $path = clean_obj_path($bucket, (string)($a['path'] ?? ''));
    if (!storage_can('select', $bucket, $path) || !val('SELECT 1 FROM wb_storage_objects WHERE bucket=? AND name=?', [$bucket, $path])) throw new ApiError('Object not found', 400);
    return ['signedUrl' => sign_obj($bucket, $path, (int)($a['expiresIn'] ?? 300))];
  }
  if ($act === 'remove') {
    $out = [];
    foreach ((is_array($a['paths'] ?? null) ? $a['paths'] : []) as $p) {
      $p = clean_obj_path($bucket, (string)$p);
      if (!storage_can('delete', $bucket, $p) || !val('SELECT 1 FROM wb_storage_objects WHERE bucket=? AND name=?', [$bucket, $p])) continue;
      q('DELETE FROM wb_storage_objects WHERE bucket=? AND name=?', [$bucket, $p]); @unlink(files_root() . "/$bucket/$p"); $out[] = ['name' => $p];
    }
    return $out;
  }
  throw new ApiError('Unknown storage action', 400);
}
function storage_upload(): array {
  require_login();
  $bucket = (string)($_POST['bucket'] ?? ''); $path = clean_obj_path($bucket, (string)($_POST['path'] ?? ''));
  $f = $_FILES['file'] ?? null;
  if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) throw new ApiError(in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The object exceeded the maximum allowed size' : 'Upload failed', 400);
  if ($f['size'] > 50 * 1024 * 1024) throw new ApiError('The object exceeded the maximum allowed size', 413);
  if ($bucket !== 'workboard-private' || !storage_can('insert', $bucket, $path)) throw new ApiError('new row violates row-level security policy', 403, '42501');
  if (val('SELECT 1 FROM wb_storage_objects WHERE bucket=? AND name=?', [$bucket, $path])) throw new ApiError('The resource already exists', 409);
  $dest = files_root() . "/$bucket/$path";
  if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0700, true)) throw new ApiError('Upload failed', 500);
  if (!move_uploaded_file($f['tmp_name'], $dest)) throw new ApiError('Upload failed', 500);
  chmod($dest, 0600);
  $mime = trim((string)($_POST['contentType'] ?? ''));
  if ($mime === '' || !preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime)) $mime = (new finfo(FILEINFO_MIME_TYPE))->file($dest) ?: 'application/octet-stream';
  q('INSERT INTO wb_storage_objects(bucket,name,size,mime,owner_id,created_at) VALUES(?,?,?,?,?,?)', [$bucket, $path, (int)$f['size'], mb_substr($mime, 0, 120), uid(), now6()]);
  return ['path' => $path, 'id' => uuid4(), 'fullPath' => "$bucket/$path"];
}

// ---------------------------------------------------------------- realtime (polling)
function realtime_poll(array $a): array {
  require_login();
  $since = (int)($a['since'] ?? 0);
  $tables = array_values(array_filter(is_array($a['tables'] ?? null) ? $a['tables'] : [], fn($t) => is_string($t) && isset(schema()[$t]) && empty(schema()[$t]['internal'])));
  $max = (int)val('SELECT COALESCE(MAX(id),0) FROM wb_change_log');
  if ($since <= 0 || $since > $max) return ['cursor' => $max, 'events' => []];
  if (mt_rand(1, 50) === 1) q('DELETE FROM wb_change_log WHERE created_at<?', [plus('-2 days')]);
  if (!$tables) return ['cursor' => $max, 'events' => []];
  $rows = q('SELECT * FROM wb_change_log WHERE id>? AND tbl IN (' . implode(',', array_fill(0, count($tables), '?')) . ') ORDER BY id LIMIT 300', array_merge([$since], $tables))->fetchAll();
  $cursor = count($rows) === 300 ? (int)end($rows)['id'] : $max;
  $events = [];
  foreach ($rows as $r) {
    $t = $r['tbl']; $m = schema()[$t];
    if ($r['op'] === 'DELETE') {
      if ($t === 'chat_messages' && !channel_visible($r['channel_id'])) continue;
      $events[] = ['table' => $t, 'eventType' => 'DELETE', 'new' => new stdClass(), 'old' => array_filter(['id' => $r['row_id'], 'channel_id' => $r['channel_id']])];
      continue;
    }
    $vis = visible_rows($t, $m, [$r['row_id']], null);
    if (!$vis) continue;
    $events[] = ['table' => $t, 'eventType' => $r['op'], 'new' => $vis[0], 'old' => ['id' => $r['row_id']]];
  }
  return ['cursor' => $cursor, 'events' => $events];
}

// ---------------------------------------------------------------- push notifikasi (Web Push, VAPID, RFC 8291)
function der_len(int $n): string { return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n)); }
function der(int $tag, string $c): string { return chr($tag) . der_len(strlen($c)) . $c; }
function ec_pub_pem(string $raw): string { // titik 65 byte -> PEM
  $algo = der(0x30, der(0x06, "\x2a\x86\x48\xce\x3d\x02\x01") . der(0x06, "\x2a\x86\x48\xce\x3d\x03\x01\x07"));
  return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(der(0x30, $algo . der(0x03, "\x00" . $raw))), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function ec_priv_pem(string $d, string $pub): string {
  $body = der(0x02, "\x01") . der(0x04, $d) . der(0xa0, der(0x06, "\x2a\x86\x48\xce\x3d\x03\x01\x07")) . der(0xa1, der(0x03, "\x00" . $pub));
  return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode(der(0x30, $body)), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}
function der_sig_to_raw(string $der): string {
  $pos = 2; if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
  $out = '';
  for ($i = 0; $i < 2; $i++) { $len = ord($der[$pos + 1]); $int = substr($der, $pos + 2, $len); $pos += 2 + $len; $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT); }
  return $out;
}
function ec_point(array $ec): string { return "\x04" . str_pad($ec['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\x00", STR_PAD_LEFT); }
function push_keys(): array {
  $k = one('SELECT public_key, private_key FROM push_config WHERE id=1');
  if ($k) return $k;
  $det = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]))['ec'];
  q('INSERT IGNORE INTO push_config(id,public_key,private_key,created_at) VALUES(1,?,?,?)', [b64u(ec_point($det)), b64u(str_pad($det['d'], 32, "\x00", STR_PAD_LEFT)), now6()]);
  return one('SELECT public_key, private_key FROM push_config WHERE id=1');
}
function webpush_encrypt(string $payload, string $uaPub, string $authSecret, $ephKey = null, ?string $salt = null): string {
  $eph = $ephKey ?: openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  $asPub = ec_point(openssl_pkey_get_details($eph)['ec']);
  $shared = openssl_pkey_derive(openssl_pkey_get_public(ec_pub_pem($uaPub)), $eph, 32);
  if ($shared === false) throw new RuntimeException('ecdh failed');
  $prk = hash_hmac('sha256', $shared, $authSecret, true);
  $ikm = hash_hmac('sha256', "WebPush: info\x00" . $uaPub . $asPub . "\x01", $prk, true);
  $salt = $salt ?? random_bytes(16);
  $prk2 = hash_hmac('sha256', $ikm, $salt, true);
  $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk2, true), 0, 16);
  $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk2, true), 0, 12);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
function vapid_header(string $endpoint, array $keys): string {
  $u = parse_url($endpoint); $aud = $u['scheme'] . '://' . $u['host'];
  $vpub = b64u_dec($keys['public_key']); $vpriv = b64u_dec($keys['private_key']);
  $jwt = b64u(jenc(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(jenc(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => (string)(cfg()['vapid_subject'] ?? 'https://wb.ptams.id')]));
  if (!openssl_sign($jwt, $sig, openssl_pkey_get_private(ec_priv_pem($vpriv, $vpub)), OPENSSL_ALGO_SHA256)) throw new RuntimeException('vapid sign failed');
  return 'vapid t=' . $jwt . '.' . b64u(der_sig_to_raw($sig)) . ', k=' . $keys['public_key'];
}
function webpush_send(array $sub, string $payload, array $keys): int {
  $body = webpush_encrypt($payload, b64u_dec($sub['p256dh']), b64u_dec($sub['auth']));
  $ch = curl_init($sub['endpoint']);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => [
    'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high', 'Authorization: ' . vapid_header($sub['endpoint'], $keys)]]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code;
}
function push_notify(string $type, string $id): array { // isi sama dengan Edge Function push-notify
  $clip = fn(string $s, int $n = 140) => mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s;
  $strip = fn($s) => trim((string)preg_replace('/^(\[[^\]]{1,30}\]\s*)+/u', '', (string)$s));
  if ($type === 'todo') {
    $t = one('SELECT * FROM todos WHERE id=?', [$id]);
    if (!$t || trim((string)$t['assigned_to']) === '' || (int)$t['is_done'] || low($t['assigned_to']) === low($t['created_by'])) return ['skipped' => 'todo'];
    $recipients = [$t['assigned_to']]; $title = '📋 New task from ' . ($t['created_by'] ?: 'WorkBoard'); $body = $clip($strip($t['text'])); $url = '/?panel=todo'; $tag = 'todo-' . $t['id'];
  } elseif ($type === 'chat') {
    $m = one('SELECT * FROM chat_messages WHERE id=?', [$id]); if (!$m) return ['skipped' => 'no message'];
    $ch = one('SELECT type,name,participants FROM chat_channels WHERE id=?', [$m['channel_id']]);
    if (($ch['type'] ?? '') === 'dm') { $recipients = json_decode((string)$ch['participants'], true) ?: []; }
    else $recipients = q('SELECT full_name FROM workboard_profiles WHERE is_active=1')->fetchAll(PDO::FETCH_COLUMN);
    $recipients = array_values(array_filter($recipients, fn($n) => is_string($n) && $n !== '' && low($n) !== low($m['sender'])));
    $title = ($ch['type'] ?? '') === 'dm' ? '💬 ' . $m['sender'] : '💬 ' . $m['sender'] . ' · ' . (($ch['name'] ?? '') ?: 'Work Talk');
    $files = json_decode((string)$m['attachments'], true);
    $body = $clip(trim((string)$m['body']) !== '' ? trim((string)$m['body']) : ((is_array($files) && $files) ? '📎 Sent an attachment' : 'New message'));
    $url = '/?panel=chat&channel=' . $m['channel_id']; $tag = 'chat-' . $m['channel_id'];
  } else return ['skipped' => 'unknown type'];
  if (!$recipients) return ['sent' => 0, 'reason' => 'no recipients'];
  $want = array_flip(array_map('low', $recipients));
  $subs = array_values(array_filter(q('SELECT id,user_name,endpoint,p256dh,auth FROM push_subscriptions')->fetchAll(), fn($s) => isset($want[low($s['user_name'])])));
  $keys = push_keys(); $msg = jenc(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]);
  $sent = 0; $dead = [];
  foreach ($subs as $s) { try { $c = webpush_send($s, $msg, $keys); } catch (Throwable $e) { $c = 0; error_log('wb push: ' . $e->getMessage()); } if ($c >= 200 && $c < 300) $sent++; elseif ($c === 404 || $c === 410) $dead[] = $s['id']; }
  foreach ($dead as $d) q('DELETE FROM push_subscriptions WHERE id=?', [$d]);
  return ['sent' => $sent, 'targets' => count($subs), 'removed' => count($dead)];
}
function flush_push_queue(): void {
  $qd = $GLOBALS['PUSH_QUEUE']; $GLOBALS['PUSH_QUEUE'] = [];
  foreach ($qd as [$type, $id]) { try { push_notify($type, (string)$id); } catch (Throwable $e) { error_log('wb push: ' . $e->getMessage()); } }
}

// ---------------------------------------------------------------- pintu masuk HTTP
function out_json(int $code, $body): void { http_response_code($code); echo jenc($body); }
function finish_and_push(): void {
  if (!$GLOBALS['PUSH_QUEUE']) return;
  ignore_user_abort(true); @set_time_limit(60);
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request(); else { @ob_end_flush(); @flush(); }
  flush_push_queue();
}
function handle_http(): void {
  header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
  $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
  try {
    if (preg_match('#/storage/v1/object/sign/([^/?]+)/([^?]+)#', $uri, $mm)) { // file lewat link bertanda tangan (seperti signed URL Supabase)
      $bucket = rawurldecode($mm[1]); $path = implode('/', array_map('rawurldecode', explode('/', $mm[2])));
      [$pl, $sg] = array_pad(explode('.', (string)($_GET['token'] ?? ''), 2), 2, '');
      $ok = $pl !== '' && $sg !== '' && hash_equals(b64u(hash_hmac('sha256', $pl, (string)cfg()['sign_secret'], true)), $sg);
      $d = $ok ? json_decode(b64u_dec($pl), true) : null;
      if (!is_array($d) || ($d['b'] ?? '') !== $bucket || ($d['p'] ?? '') !== $path || (int)($d['e'] ?? 0) < time()) { http_response_code(400); header('Content-Type: application/json'); echo jenc(['statusCode' => '400', 'error' => 'InvalidJWT', 'message' => 'Invalid or expired signature']); return; }
      serve_file($bucket, clean_obj_path($bucket, $path), (string)($_GET['download'] ?? ''));
      return;
    }
    if (($_GET['auth'] ?? '') === 'verify') { // link konfirmasi email
      $u = use_link_token((string)($_GET['t'] ?? ''), 'verify', true);
      if ($u) { q('UPDATE wb_auth_users SET email_confirmed_at=COALESCE(email_confirmed_at, ?), updated_at=? WHERE id=?', [now6(), now6(), $u['id']]); $s = new_session($u); header('Location: ' . app_url() . '#wb_session=' . rawurlencode($s['access_token'])); }
      else header('Location: ' . app_url() . '#wb_error=' . rawurlencode('Email link is invalid or has expired'));
      http_response_code(302); return;
    }
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    if (($_GET['push'] ?? '') === 'key') { out_json(200, ['publicKey' => push_keys()['public_key']]); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { out_json(405, ['message' => 'POST only']); return; }
    set_me(load_session(token_from_request()));
    if (($_GET['upload'] ?? '') === '1') { out_json(200, ['data' => storage_upload()]); return; }
    if (($_GET['download'] ?? '') === '1') {
      require_login();
      $b = (string)($_POST['bucket'] ?? ''); $p = clean_obj_path($b, (string)($_POST['path'] ?? ''));
      if (!storage_can('select', $b, $p)) throw new ApiError('Object not found', 400);
      serve_file($b, $p); return;
    }
    $raw = file_get_contents('php://input');
    if (strlen((string)$raw) > 20 * 1024 * 1024) throw new ApiError('Payload too large', 413);
    $in = json_decode((string)$raw, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($in)) throw new ApiError('Empty or invalid json', 400, 'PGRST102');
    $kind = (string)($in['kind'] ?? '');
    if ($kind === 'query') $res = api_query($in);
    elseif ($kind === 'rpc') {
      require_login();
      $fn = (string)($in['fn'] ?? ''); $list = rpc_list();
      if (!isset($list[$fn])) throw new ApiError('Could not find the function public.' . $fn, 404, 'PGRST202');
      $res = ['data' => $list[$fn](is_array($in['args'] ?? null) ? $in['args'] : [])];
    }
    elseif ($kind === 'auth') $res = ['data' => auth_api((string)($in['action'] ?? ''), is_array($in['args'] ?? null) ? $in['args'] : [])];
    elseif ($kind === 'storage') $res = ['data' => storage_api((string)($in['action'] ?? ''), $in)];
    elseif ($kind === 'poll') $res = ['data' => realtime_poll($in)];
    else throw new ApiError('Unknown request', 400);
    out_json(200, $res);
    finish_and_push();
  } catch (ApiError $e) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    out_json($e->http, ['error' => ['message' => $e->getMessage(), 'code' => $e->pgcode, 'details' => null, 'hint' => null]]);
  } catch (Throwable $e) {
    error_log('WorkBoard API: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    out_json(500, ['error' => ['message' => 'Server error. Please try again.', 'code' => '500', 'details' => null, 'hint' => null]]);
  }
}
if (PHP_SAPI !== 'cli' && getenv('WB_API_NO_RUN') !== '1') handle_http();
