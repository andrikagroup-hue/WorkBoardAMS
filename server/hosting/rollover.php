<?php
// WorkBoard AMS — rollover Daily Schedule tiap malam 00:05 WIB (pengganti pg_cron wb-schedule-rollover).
// Aturan sama persis dengan workboard_rollover_schedule(): item Done hari sebelumnya dihapus, item belum Done pindah ke hari ini
// (badge "Carried over"), tidak dobel, hari Minggu/tanggal merah tidak memindahkan apa pun. Juga tetap jalan tiap WorkBoard dibuka.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
putenv('WB_API_NO_RUN=1'); putenv('WB_CONFIG=' . __DIR__ . '/config.php');
require $cfg['app_dir'] . '/api.php';
$r = rollover_schedule();
q('DELETE FROM wb_change_log WHERE created_at<?', [plus('-2 days')]);
q('DELETE FROM wb_sessions WHERE expires_at<=?', [now6()]);
q('DELETE FROM wb_auth_tokens WHERE expires_at<=?', [plus('-7 days')]);
file_put_contents(__DIR__ . '/rollover.log', date('c') . ' ' . json_encode($r) . "\n", FILE_APPEND);
echo json_encode($r), "\n";
