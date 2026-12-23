<?php
// Sekali pakai (CLI): salin SEMUA data WorkBoard dari Supabase ke MySQL + file lampiran. Hitung baris sebelum & sesudah.
//   php import.php            -> import (batal kalau MySQL sudah berisi, supaya tidak dobel)
//   php import.php --fresh    -> kosongkan MySQL dulu lalu import ulang
//   php import.php --check    -> hanya bandingkan isi Supabase vs MySQL
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
putenv('WB_API_NO_RUN=1'); putenv('WB_CONFIG=' . __DIR__ . '/config.php');
require $cfg['app_dir'] . '/api.php';

const BIG_TABLES = ['attendance_backup_before_20261029']; // tabel lama berisi foto (base64), diambil 2 baris sekali
$GLOBALS['BIG_FP'] = [];
function fp(string $t, array $o): string { $k = schema()[$t]['pk']; return ($k ? (string)$o[$k] : '') . '|' . md5(json_encode(norm_val($o))); }
function stream_big(string $t, int $n): int {
  $cols = array_keys(schema()[$t]['cols']);
  $st = db()->prepare("INSERT INTO `$t`(" . implode(',', array_map(fn($c) => "`$c`", $cols)) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')');
  $got = 0;
  for ($off = 0; $off < $n; $off += 1) {
    foreach (export_call(['p_part' => $t, 'p_offset' => $off, 'p_limit' => 1]) as $r) { $row = conv_row($t, $r); $st->execute(array_values($row)); $GLOBALS['BIG_FP'][$t][fp($t, row_out($t, $row))] = 1; $got++; }
  }
  return $got;
}
function export_call(array $body) {
  $c = cfg();
  $ch = curl_init(rtrim($c['supabase_url'], '/') . '/rest/v1/rpc/workboard_export_all');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'apikey: ' . $c['supabase_key'], 'Authorization: Bearer ' . $c['supabase_key']],
    CURLOPT_POSTFIELDS => json_encode(['p_secret' => $c['export_secret']] + $body)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($code !== 200) throw new RuntimeException("Export gagal HTTP $code: " . substr((string)$raw, 0, 300));
  $d = json_decode((string)$raw, true, 512, JSON_BIGINT_AS_STRING);
  if (!is_array($d)) throw new RuntimeException('Export bukan JSON yang benar');
  return $d;
}
function fetch_export(): array { // per bagian, supaya tidak kena batas waktu Supabase (tabel foto lama besar)
  if (getenv('WB_EXPORT_FILE')) return json_decode((string)file_get_contents(getenv('WB_EXPORT_FILE')), true, 512, JSON_BIGINT_AS_STRING);
  $meta = export_call(['p_part' => 'meta']);
  $src = ['tables' => [], 'auth_users' => $meta['auth_users'], 'storage' => $meta['storage'], 'counts' => $meta['counts']];
  foreach ($meta['counts'] as $t => $n) {
    if (in_array($t, BIG_TABLES, true)) { $src['tables'][$t] = null; continue; } // diambil sambil disimpan (lihat stream_big)
    $rows = []; $step = $t === 'attendance_backup_before_20261029' ? 3 : ($t === 'attendance' ? 20 : 500);
    for ($off = 0; $off < $n; $off += $step) $rows = array_merge($rows, export_call(['p_part' => $t, 'p_offset' => $off, 'p_limit' => $step]));
    if (count($rows) !== (int)$n) throw new RuntimeException("Jumlah baris $t tidak cocok saat ekspor (" . count($rows) . " vs $n)");
    $src['tables'][$t] = $rows;
  }
  return $src;
}
function conv_row(string $t, array $r): array {
  $out = [];
  foreach (schema()[$t]['cols'] as $c => $def) {
    $v = $r[$c] ?? null;
    $out[$c] = $v === null ? null : col_in($def[0], $v, $c);
  }
  return $out;
}
function import_all(array $src, bool $fresh): array {
  $pdo = db(); $S = schema(); $res = [];
  $tables = array_keys($S);
  foreach (array_keys($src['tables']) as $t) if (!isset($S[$t]) && $t !== 'wb_migration_urls') throw new RuntimeException("Tabel $t ada di Supabase tapi belum ada di MySQL");
  if ($fresh) { foreach (array_merge($tables, ['wb_auth_users', 'wb_storage_objects', 'wb_sessions']) as $t) $pdo->exec("DELETE FROM `$t`"); }
  foreach ($tables as $t) if ((int)val("SELECT COUNT(*) FROM `$t`") > 0) throw new RuntimeException("Tabel $t di MySQL sudah berisi — import dibatalkan supaya tidak dobel");
  tx(function () use ($src, $S, &$res) {
    foreach ($S as $t => $m) {
      if (in_array($t, BIG_TABLES, true) && array_key_exists($t, $src['tables']) && $src['tables'][$t] === null) {
        $got = stream_big($t, (int)$src['counts'][$t]);
        $res[$t] = ['supabase' => (int)$src['counts'][$t], 'mysql' => (int)val("SELECT COUNT(*) FROM `$t`")];
        continue;
      }
      $rows = $src['tables'][$t] ?? [];
      $cols = array_keys($m['cols']);
      $st = db()->prepare("INSERT INTO `$t`(" . implode(',', array_map(fn($c) => "`$c`", $cols)) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')');
      foreach ($rows as $r) $st->execute(array_values(conv_row($t, $r)));
      $res[$t] = ['supabase' => count($rows), 'mysql' => (int)val("SELECT COUNT(*) FROM `$t`")];
    }
    $st = db()->prepare('INSERT INTO wb_auth_users(id,email,password_hash,email_confirmed_at,raw_user_meta_data,providers,google_sub,last_sign_in_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
    foreach ($src['auth_users'] as $u) {
      $st->execute([strtolower($u['id']), low($u['email']), ($u['encrypted_password'] ?? '') !== '' ? $u['encrypted_password'] : null, ts_in($u['email_confirmed_at']),
        jenc($u['raw_user_meta_data'] ?? new stdClass()), jenc($u['providers'] ?? []), $u['google_sub'] ?? null, ts_in($u['last_sign_in_at']), ts_in($u['created_at']) ?? now6(), ts_in($u['updated_at']) ?? now6()]);
    }
    $res['auth.users (login)'] = ['supabase' => count($src['auth_users']), 'mysql' => (int)val('SELECT COUNT(*) FROM wb_auth_users')];
  });
  return $res;
}
function import_files(array $src): array { // file dari link sementara (storage_urls.json), dicek ukurannya
  $list = $src['tables']['wb_migration_urls'] ?? []; // link sementara (2 jam) yang dibuat Owner, tabelnya dihapus setelah pindahan
  $urls = []; foreach ($list ?: [] as $x) $urls[$x['bucket'] . '/' . $x['name']] = $x['url'];
  $ok = 0; $bad = [];
  foreach ($src['storage'] as $o) {
    $key = $o['bucket'] . '/' . $o['name'];
    $dest = files_root() . '/' . $key;
    if (!is_file($dest) || filesize($dest) !== (int)$o['size']) {
      if (empty($urls[$key])) { $bad[] = "$key (tidak ada link)"; continue; }
      if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0700, true);
      $fh = fopen($dest . '.part', 'w'); $ch = curl_init($urls[$key]);
      curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 300, CURLOPT_FOLLOWLOCATION => true]);
      curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fh);
      if ($code !== 200 || filesize($dest . '.part') !== (int)$o['size']) { @unlink($dest . '.part'); $bad[] = "$key (HTTP $code)"; continue; }
      rename($dest . '.part', $dest); chmod($dest, 0600);
    }
    q('INSERT INTO wb_storage_objects(bucket,name,size,mime,owner_id,created_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE size=VALUES(size), mime=VALUES(mime)',
      [$o['bucket'], $o['name'], (int)$o['size'], $o['mime'] ?: 'application/octet-stream', $o['owner'] ? strtolower($o['owner']) : null, ts_in($o['created_at']) ?? now6()]);
    $ok++;
  }
  return ['supabase' => count($src['storage']), 'disalin' => $ok, 'gagal' => $bad, 'mysql' => (int)val('SELECT COUNT(*) FROM wb_storage_objects')];
}
function norm_val($v) { if (is_array($v)) { if (array_is_list($v)) return array_map('norm_val', $v); ksort($v); return array_map('norm_val', $v); } if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (int)$v; return $v; }
function compare_all(array $src): bool { // isi per baris sama persis (lewat bentuk keluaran API)
  $all = true;
  foreach (schema() as $t => $m) {
    if (in_array($t, BIG_TABLES, true) && ($src['tables'][$t] ?? null) === null) {
      $fa = $GLOBALS['BIG_FP'][$t] ?? []; $n = (int)($src['counts'][$t] ?? 0); $fb = [];
      foreach (q("SELECT * FROM `$t`")->fetchAll() as $r) $fb[fp($t, row_out($t, $r))] = 1;
      $same = count($fa) === $n && count($fb) === $n && !array_diff_key($fa, $fb);
      if (!$same) $all = false;
      printf("%-36s supabase=%-4d mysql=%-4d %s\n", $t, $n, count($fb), $same ? 'SAMA' : 'BEDA');
      continue;
    }
    $a = $src['tables'][$t] ?? []; $b = q("SELECT * FROM `$t`")->fetchAll();
    $key = $m['pk'];
    $fa = []; foreach ($a as $r) { $o = row_out($t, conv_row($t, $r)); $fa[($key ? (string)$o[$key] : '') . '|' . md5(json_encode(norm_val($o)))] = 1; }
    $fb = []; foreach ($b as $r) { $o = row_out($t, $r); $fb[($key ? (string)$o[$key] : '') . '|' . md5(json_encode(norm_val($o)))] = 1; }
    $same = count($a) === count($b) && !array_diff_key($fa, $fb);
    if (!$same) $all = false;
    printf("%-36s supabase=%-4d mysql=%-4d %s\n", $t, count($a), count($b), $same ? 'SAMA' : 'BEDA');
  }
  return $all;
}
$args = array_slice($argv, 1);
if (($i = array_search('--diff', $args, true)) !== false) { // tunjukkan kolom yang beda untuk 1 tabel
  $t = $args[$i + 1]; $k = schema()[$t]['pk'] ?? null; $n = 0;
  for ($off = 0; ; $off += 5) {
    $rows = export_call(['p_part' => $t, 'p_offset' => $off, 'p_limit' => 5]); if (!$rows) break;
    foreach ($rows as $r) {
      $a = row_out($t, conv_row($t, $r)); $b = $k ? one("SELECT * FROM `$t` WHERE `$k`=?", [$r[$k]]) : null; $b = $b ? row_out($t, $b) : [];
      foreach ($a as $c => $v) if (json_encode(norm_val($v)) !== json_encode(norm_val($b[$c] ?? null)) && $n++ < 20) echo "$c: ", substr(json_encode($v), 0, 90), ' | mysql: ', substr(json_encode($b[$c] ?? null), 0, 90), ' | asal: ', substr(json_encode($r[$c] ?? null), 0, 60), "\n";
    }
  }
  echo "beda: $n\n"; exit;
}
$src = fetch_export();
if (in_array('--check', $args, true)) { echo compare_all($src) ? "== SEMUA SAMA\n" : "== ADA YANG BEDA\n"; exit; }
$res = import_all($src, in_array('--fresh', $args, true));
$ok = true; foreach ($res as $t => $c) { if ($c['supabase'] !== $c['mysql']) $ok = false; printf("%-36s supabase=%-4d mysql=%-4d %s\n", $t, $c['supabase'], $c['mysql'], $c['supabase'] === $c['mysql'] ? 'OK' : 'BEDA'); }
$f = import_files($src);
printf("%-36s supabase=%-4d mysql=%-4d %s\n", 'file lampiran', $f['supabase'], $f['mysql'], $f['gagal'] ? 'GAGAL: ' . implode(', ', array_slice($f['gagal'], 0, 5)) : 'OK');
if ($f['gagal']) $ok = false;
echo "--- cek isi per baris:\n";
$same = compare_all($src);
echo ($ok && $same) ? "== SEMUA SAMA\n" : "== ADA YANG BEDA\n";
