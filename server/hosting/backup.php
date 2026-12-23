<?php
// WorkBoard AMS — backup harian (cron 23.10 WIB). Simpan di wb_private/backups, 30 hari terakhir.
//  - workboard-YYYYmmdd-HHMMSS.zip  : zip ber-password (AES-256) berisi dump SQL lengkap (struktur + data). Disalin ke Google Drive.
//  - files-YYYYmmdd.zip (tiap Minggu): semua lampiran (file) — hanya di server.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ini_set('memory_limit', '512M');
$cfg = require __DIR__ . '/config.php';
$dir = __DIR__ . '/backups'; if (!is_dir($dir)) mkdir($dir, 0700, true);
$pdo = new PDO('mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET time_zone='+00:00'");
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); // baris besar (foto lama) dibaca satu per satu
$stamp = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Ymd-His');
$sqlFile = "$dir/workboard-$stamp.sql";
register_shutdown_function(function () use ($sqlFile) { if (is_file($sqlFile)) @unlink($sqlFile); }); // dump mentah tidak pernah tertinggal
foreach (glob("$dir/workboard-*.sql") ?: [] as $old) @unlink($old);
$f = fopen($sqlFile, 'w');
fwrite($f, "-- WorkBoard AMS backup " . $stamp . " WIB\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET time_zone='+00:00';\n\n");
$counts = [];
$LEGACY = 'attendance_backup_before_20261029'; // tabel lama berisi foto (tidak pernah berubah): disimpan sekali di workboard-legacy-photos.zip
foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as [$t]) {
  if ($t === $LEGACY) { $counts[$t] = 'legacy'; continue; }
  if (in_array($t, ['wb_sessions', 'wb_change_log', 'wb_login_attempts', 'wb_auth_tokens'], true)) { $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1]; fwrite($f, "DROP TABLE IF EXISTS `$t`;\n$create;\n\n"); continue; }
  $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
  fwrite($f, "DROP TABLE IF EXISTS `$t`;\n$create;\n");
  $st = $pdo->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC); $n = 0;
  foreach ($st as $row) {
    $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
    fwrite($f, "INSERT INTO `$t` VALUES(" . implode(',', $vals) . ");\n"); $n++;
  }
  $st->closeCursor();
  fwrite($f, "\n"); $counts[$t] = $n;
}
fwrite($f, "SET FOREIGN_KEY_CHECKS=1;\n-- rows: " . json_encode($counts) . "\n");
fclose($f);
$zipFile = "$dir/workboard-$stamp.zip";
$z = new ZipArchive();
if ($z->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('zip gagal');
$z->setPassword($cfg['zip_password']);
$z->addFile($sqlFile, basename($sqlFile));
$z->setEncryptionName(basename($sqlFile), ZipArchive::EM_AES_256);
$z->close();
unlink($sqlFile); chmod($zipFile, 0600);
// tabel foto lama: sekali saja (isinya tidak pernah berubah)
$legacyZip = "$dir/workboard-legacy-photos.zip";
if (!is_file($legacyZip)) {
  $lf = "$dir/legacy.sql"; $h = fopen($lf, 'w');
  $create = $pdo->query("SHOW CREATE TABLE `$LEGACY`")->fetch(PDO::FETCH_NUM)[1];
  fwrite($h, "SET NAMES utf8mb4;\nSET time_zone='+00:00';\nDROP TABLE IF EXISTS `$LEGACY`;\n$create;\n");
  $st = $pdo->query("SELECT * FROM `$LEGACY`", PDO::FETCH_ASSOC);
  foreach ($st as $row) fwrite($h, "INSERT INTO `$LEGACY` VALUES(" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row))) . ");\n");
  $st->closeCursor(); fclose($h);
  $z = new ZipArchive(); $z->open($legacyZip, ZipArchive::CREATE | ZipArchive::OVERWRITE); $z->setPassword($cfg['zip_password']);
  $z->addFile($lf, 'legacy.sql'); $z->setEncryptionName('legacy.sql', ZipArchive::EM_AES_256); $z->close(); unlink($lf); chmod($legacyZip, 0600);
}
// lampiran: tiap Minggu (atau kalau belum pernah ada)
$filesDir = $cfg['files_dir'];
if (is_dir($filesDir) && ((int)date('N') === 7 || !glob("$dir/files-*.zip"))) {
  $fz = "$dir/files-" . substr($stamp, 0, 8) . '.zip'; $z = new ZipArchive();
  if ($z->open($fz, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
    $z->setPassword($cfg['zip_password']);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($filesDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) { if (!$file->isFile()) continue; $rel = substr($file->getPathname(), strlen($filesDir) + 1); $z->addFile($file->getPathname(), $rel); $z->setEncryptionName($rel, ZipArchive::EM_AES_256); }
    $z->close(); @chmod($fz, 0600);
  }
}
foreach (glob("$dir/workboard-2*.zip") as $old) { if (filemtime($old) < time() - 30 * 86400) unlink($old); }
foreach (glob("$dir/files-*.zip") as $old) { if (filemtime($old) < time() - 35 * 86400) unlink($old); }
file_put_contents("$dir/backup.log", date('c') . " OK " . basename($zipFile) . ' ' . filesize($zipFile) . " bytes " . json_encode($counts) . "\n", FILE_APPEND);
echo "OK $zipFile\n";
