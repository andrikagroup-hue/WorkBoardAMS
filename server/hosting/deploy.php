<?php
// WorkBoard AMS — ambil versi terbaru dari GitHub (repo publik andrikagroup-hue/WorkBoardAMS) ke folder aplikasi.
// Dijalankan cron tiap 5 menit. Cara kerja tetap sama: push ke GitHub → beberapa menit kemudian live di wb.ptams.id.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
$app = $cfg['app_dir']; $repo = 'andrikagroup-hue/WorkBoardAMS'; $branch = $cfg['deploy_branch'] ?? 'main';
function get(string $url): ?string {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'workboard-deploy']);
  $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ($c === 200 && $r !== false) ? $r : null;
}
$sha = '';
$refs = get("https://github.com/$repo.git/info/refs?service=git-upload-pack");
if ($refs && preg_match('/([0-9a-f]{40}) refs\/heads\/' . preg_quote($branch, '/') . '\n/', $refs, $m)) $sha = $m[1];
if ($sha === '') { $info = get("https://api.github.com/repos/$repo/commits/$branch"); if ($info) $sha = json_decode($info, true)['sha'] ?? ''; }
if (!preg_match('/^[0-9a-f]{40}$/', $sha)) { file_put_contents(__DIR__ . '/deploy.log', date('c') . " cannot read latest commit\n", FILE_APPEND); exit(1); }
$state = __DIR__ . '/deploy.sha';
if (is_file($state) && trim((string)file_get_contents($state)) === $sha && !in_array('--force', $argv ?? [], true)) exit(0);
$files = ['index.html' => 'index.html', 'sw.js' => 'sw.js', 'manifest.json' => 'manifest.json', 'favicon.ico' => 'favicon.ico', 'icon-192.png' => 'icon-192.png',
  'icon-512.png' => 'icon-512.png', 'apple-touch-icon.png' => 'apple-touch-icon.png', 'assets/mom/logo.png' => 'assets/mom/logo.png', 'assets/mom/footer.png' => 'assets/mom/footer.png',
  'server/hosting/api.php' => 'api.php', 'server/hosting/schema.php' => 'schema.php', 'server/hosting/backup-latest.php' => 'backup-latest.php',
  'server/hosting/htaccess.txt' => '.htaccess', 'server/hosting/user.ini' => '.user.ini'];
$priv = ['server/hosting/deploy.php' => 'deploy.php', 'server/hosting/backup.php' => 'backup.php', 'server/hosting/rollover.php' => 'rollover.php', 'server/hosting/ddl.php' => 'ddl.php'];
$got = []; $gotP = [];
foreach ($files as $src => $dst) {
  $c = get("https://raw.githubusercontent.com/$repo/$sha/$src");
  if ($c === null || $c === '') { echo "gagal ambil $src\n"; exit(1); }
  if (str_ends_with($dst, '.php') && !str_starts_with($c, '<?php')) { echo "isi $src tidak valid\n"; exit(1); }
  $got[$dst] = $c;
}
foreach ($priv as $src => $dst) { $c = get("https://raw.githubusercontent.com/$repo/$sha/$src"); if ($c !== null && str_starts_with($c, '<?php')) $gotP[$dst] = $c; }
if (!is_dir("$app/assets/mom")) mkdir("$app/assets/mom", 0755, true);
foreach ($got as $dst => $c) { $tmp = "$app/$dst.tmp"; file_put_contents($tmp, $c); chmod($tmp, 0644); rename($tmp, "$app/$dst"); }
foreach ($gotP as $dst => $c) { $tmp = __DIR__ . "/$dst.tmp"; file_put_contents($tmp, $c); chmod($tmp, 0600); rename($tmp, __DIR__ . "/$dst"); }
// tabel baru (kalau ada) dibuat otomatis
try { require_once __DIR__ . '/ddl.php'; $p = new PDO('mysql:host=localhost;dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); wb_apply_ddl($p); } catch (Throwable $e) { file_put_contents(__DIR__ . '/deploy.log', date('c') . ' ddl: ' . $e->getMessage() . "\n", FILE_APPEND); }
file_put_contents($state, $sha);
file_put_contents(__DIR__ . '/deploy.log', date('c') . " deployed $sha\n", FILE_APPEND);
echo "deployed $sha\n";
