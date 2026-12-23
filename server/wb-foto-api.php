<?php
// ============================================================
// WorkBoard AMS — Penyimpanan foto absensi (hemat kuota Supabase)
// Foto selfie disimpan di hosting ptams.id, Supabase hanya simpan link.
//  - action=upload       : simpan 1 foto (user WorkBoard yang login)
//  - action=delete_month : hapus semua foto 1 bulan (khusus Owner)
// Keamanan: setiap request wajib membawa token login WorkBoard. Token dicek ke database WorkBoard
// di hosting AMS (MySQL); token Supabase lama masih diterima sebagai cadangan.
// ============================================================
const SB_URL   = 'https://xcmpsmydlgtvegqtokez.supabase.co';
const SB_ANON  = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InhjbXBzbXlkbGd0dmVncXRva2V6Iiwicm9sZSI6ImFub24iLCJpYXQiOjE3ODE4NTI1NjAsImV4cCI6MjA5NzQyODU2MH0.opac4K11jP9O85PqsZV5BWD08oaaZ2OehQrvp2R_wsY';
const ALLOWED_ORIGINS = ['https://andrikagroup-hue.github.io', 'https://wb.ptams.id', 'https://wb-new.ptams.id'];
const MAX_BYTES = 1500000; // maks 1,5 MB per foto
$BASE_DIR = __DIR__ . '/fotos';
$BASE_URL = 'https://wp.ptams.id/wb-foto/fotos';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ALLOWED_ORIGINS, true)) {
  header('Access-Control-Allow-Origin: ' . $origin);
  header('Vary: Origin');
  header('Access-Control-Allow-Headers: Authorization, Content-Type');
  header('Access-Control-Allow-Methods: POST, OPTIONS');
  header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
header('Content-Type: application/json');

function out($code, $arr) { http_response_code($code); echo json_encode($arr); exit; }

function sb_call($method, $path, $token, $body = null) {
  $ch = curl_init(SB_URL . $path);
  $headers = ['apikey: ' . SB_ANON, 'Authorization: Bearer ' . $token, 'Content-Type: application/json'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $res = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return [$code, $res === false ? null : json_decode($res, true)];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['error' => 'POST only']);
if (!in_array($origin, ALLOWED_ORIGINS, true)) out(403, ['error' => 'Origin not allowed']);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(\S+)$/', $auth, $m)) out(401, ['error' => 'Login required']);
$token = $m[1];

// Cek token login: utamakan WorkBoard di hosting AMS (MySQL, wb_private), cadangan Supabase lama
$WB = null; // ['uid'=>..., 'active'=>bool, 'owner'=>bool]
$wbCfgFile = '/home2/pta45603/wb_private/config.php';
if (is_file($wbCfgFile) && strlen($token) >= 40) {
  try {
    $c = require $wbCfgFile;
    $pdo = new PDO('mysql:host=localhost;dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone='+00:00'");
    $st = $pdo->prepare('SELECT p.id, p.is_active, p.role FROM wb_sessions s JOIN workboard_profiles p ON p.id=s.user_id WHERE s.token_hash=? AND s.expires_at>UTC_TIMESTAMP(6)');
    $st->execute([hash('sha256', $token)]);
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) $WB = ['uid' => $r['id'], 'active' => (int)$r['is_active'] === 1, 'owner' => (int)$r['is_active'] === 1 && $r['role'] === 'owner'];
  } catch (Throwable $e) { $WB = null; }
}
if ($WB) {
  $uid = preg_replace('/[^a-f0-9]/', '', strtolower($WB['uid']));
} else {
  [$uc, $user] = sb_call('GET', '/auth/v1/user', $token);
  if ($uc !== 200 || empty($user['id'])) out(401, ['error' => 'Invalid session']);
  $uid = preg_replace('/[^a-f0-9]/', '', strtolower($user['id']));
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? '';

if ($action === 'upload') {
  if ($WB) { if (!$WB['active']) out(403, ['error' => 'Inactive WorkBoard account']); }
  else { [$ac, $active] = sb_call('POST', '/rest/v1/rpc/workboard_is_active', $token, new stdClass()); if ($ac !== 200 || $active !== true) out(403, ['error' => 'Inactive WorkBoard account']); }

  $date = $input['date'] ?? '';
  $kind = ($input['kind'] ?? '') === 'out' ? 'out' : 'in';
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d)) out(400, ['error' => 'Bad date']);
  $img = $input['image'] ?? '';
  if (!preg_match('/^data:image\/(jpeg|jpg|png);base64,(.+)$/s', $img, $im)) out(400, ['error' => 'Bad image']);
  $bin = base64_decode($im[2], true);
  if ($bin === false || strlen($bin) > MAX_BYTES) out(400, ['error' => 'Image too large or invalid']);
  $info = @getimagesizefromstring($bin);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) out(400, ['error' => 'Not an image']);
  $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';

  $month = $d[1] . '-' . $d[2];
  $dir = $BASE_DIR . '/' . $month;
  if (!is_dir($dir) && !mkdir($dir, 0755, true)) out(500, ['error' => 'Cannot create folder']);
  $name = $date . '_' . substr($uid, 0, 8) . '_' . $kind . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
  if (file_put_contents($dir . '/' . $name, $bin) === false) out(500, ['error' => 'Cannot save']);
  out(200, ['url' => $BASE_URL . '/' . $month . '/' . $name]);
}

if ($action === 'delete_month') {
  if ($WB) { if (!$WB['owner']) out(403, ['error' => 'Owner only']); }
  else { [$oc, $isOwner] = sb_call('POST', '/rest/v1/rpc/workboard_is_owner', $token, new stdClass()); if ($oc !== 200 || $isOwner !== true) out(403, ['error' => 'Owner only']); }
  $month = $input['month'] ?? '';
  if (!preg_match('/^\d{4}-\d{2}$/', $month)) out(400, ['error' => 'Bad month']);
  $dir = $BASE_DIR . '/' . $month;
  $deleted = 0;
  if (is_dir($dir)) {
    foreach (glob($dir . '/*') as $f) { if (is_file($f) && unlink($f)) $deleted++; }
    @rmdir($dir);
  }
  out(200, ['deleted' => $deleted, 'month' => $month]);
}

out(400, ['error' => 'Unknown action']);
