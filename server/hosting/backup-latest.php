<?php
// Hanya untuk Apps Script (salinan backup ke Google Drive): ambil file backup database TERBARU saja.
// Izin masuk: (1) token rahasia panjang (?t=...) ATAU (2) "identity token" Google dari Apps Script milik akun
// yang terdaftar di wb_private/config.php ('backup_google_emails') — tanpa perlu menyalin rahasia ke mana pun.
// File backup sendiri tetap zip ber-password (AES-256).
declare(strict_types=1);
header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
$cfgFile = dirname(__DIR__) . '/wb_private/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : null;
function deny(): void { http_response_code(403); echo 'Forbidden'; exit; }
if (!$cfg) deny();
$ok = false;
$t = (string)($_GET['t'] ?? '');
if ($t !== '' && !empty($cfg['backup_token']) && strlen($t) >= 64 && hash_equals($cfg['backup_token'], $t)) $ok = true;
if (!$ok) {
  $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  $allowed = array_map('strtolower', (array)($cfg['backup_google_emails'] ?? []));
  if ($allowed && preg_match('/^Bearer\s+([A-Za-z0-9_\-\.]{100,})$/', $h, $m)) {
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($m[1]));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $j = json_decode((string)curl_exec($ch), true); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code === 200 && is_array($j) && in_array($j['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      && (int)($j['exp'] ?? 0) > time() && in_array($j['email_verified'] ?? '', [true, 'true'], true) && in_array(strtolower((string)($j['email'] ?? '')), $allowed, true)) $ok = true;
  }
}
if (!$ok) deny();
$files = glob(dirname(__DIR__) . '/wb_private/backups/workboard-2*.zip') ?: [];
if (!$files) { http_response_code(404); echo 'No backup'; exit; }
usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
$f = $files[0];
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . basename($f) . '"');
header('Content-Length: ' . (string)filesize($f));
readfile($f);
