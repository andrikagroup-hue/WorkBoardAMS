<?php
// WorkBoard AMS — buat semua tabel MySQL dari schema.php (+ tabel sistem: login, sesi, file, log perubahan).
// Aman dijalankan berulang (CREATE TABLE IF NOT EXISTS).
declare(strict_types=1);
function wb_ddl(): array {
  $S = require (is_file(__DIR__ . '/schema.php') ? __DIR__ . '/schema.php' : dirname(__DIR__) . '/wb_app/schema.php');
  $map = ['uuid' => 'CHAR(36)', 'text' => 'LONGTEXT', 'date' => 'DATE', 'time' => 'TIME', 'ts' => 'DATETIME(6)', 'bool' => 'TINYINT(1)', 'int' => 'INT', 'float' => 'DOUBLE', 'num' => 'DECIMAL(30,6)', 'json' => 'LONGTEXT', 'textarr' => 'LONGTEXT'];
  $keyText = ['online_presence' => ['user_name' => 'VARCHAR(191)'], 'push_subscriptions' => ['endpoint' => 'VARCHAR(700)', 'user_name' => 'VARCHAR(191)'],
    'vault_keys' => ['user_name' => 'VARCHAR(191)'], 'workboard_kpi_entries' => ['period' => 'VARCHAR(32)', 'role_key' => 'VARCHAR(64)'],
    'attendance' => ['user_name' => 'VARCHAR(191)'], 'subscribers' => ['email' => 'VARCHAR(320)']];
  $idx = ['attendance' => ['KEY ix_att_user_date (user_name, tanggal)'], 'chat_messages' => ['KEY ix_msg_channel (channel_id, created_at)'], 'schedule_events' => ['KEY ix_sched_date (event_date)']];
  $out = [];
  foreach ($S as $t => $m) {
    $lines = [];
    if (!$m['pk']) $lines[] = '`_rowid` BIGINT NOT NULL AUTO_INCREMENT';
    foreach ($m['cols'] as $c => $def) {
      $type = $keyText[$t][$c] ?? $map[$def[0]];
      $lines[] = "`$c` $type" . ($def[1] ? ' NOT NULL' : ' NULL');
    }
    $lines[] = 'PRIMARY KEY (`' . ($m['pk'] ?: '_rowid') . '`)';
    foreach ($m['unique'] ?? [] as $u) $lines[] = 'UNIQUE KEY uq_' . $t . '_' . implode('_', $u) . ' (' . implode(',', array_map(fn($x) => "`$x`", $u)) . ')';
    foreach ($idx[$t] ?? [] as $x) $lines[] = $x;
    $out[] = "CREATE TABLE IF NOT EXISTS `$t` (\n  " . implode(",\n  ", $lines) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  }
  $out[] = "CREATE TABLE IF NOT EXISTS wb_auth_users (id CHAR(36) NOT NULL PRIMARY KEY, email VARCHAR(320) NOT NULL, password_hash VARCHAR(255) NULL, email_confirmed_at DATETIME(6) NULL,
    raw_user_meta_data LONGTEXT NULL, providers LONGTEXT NULL, google_sub VARCHAR(64) NULL, last_sign_in_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_email (email), UNIQUE KEY uq_google (google_sub)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  $out[] = "CREATE TABLE IF NOT EXISTS wb_sessions (token_hash CHAR(64) NOT NULL PRIMARY KEY, user_id CHAR(36) NOT NULL, created_at DATETIME(6) NOT NULL, expires_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL, user_agent VARCHAR(255) NULL, KEY ix_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  $out[] = "CREATE TABLE IF NOT EXISTS wb_auth_tokens (token_hash CHAR(64) NOT NULL PRIMARY KEY, user_id CHAR(36) NOT NULL, kind VARCHAR(16) NOT NULL, expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  $out[] = "CREATE TABLE IF NOT EXISTS wb_login_attempts (k VARCHAR(400) NOT NULL PRIMARY KEY, failed_count INT NOT NULL, blocked_until DATETIME(6) NULL, last_failed_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  $out[] = "CREATE TABLE IF NOT EXISTS wb_storage_objects (bucket VARCHAR(64) NOT NULL, name VARCHAR(700) NOT NULL, size BIGINT NULL, mime VARCHAR(120) NULL, owner_id CHAR(36) NULL,
    created_at DATETIME(6) NOT NULL, PRIMARY KEY (bucket, name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  $out[] = "CREATE TABLE IF NOT EXISTS wb_change_log (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, tbl VARCHAR(64) NOT NULL, op VARCHAR(8) NOT NULL, row_id VARCHAR(191) NULL,
    channel_id CHAR(36) NULL, created_at DATETIME(6) NOT NULL, KEY ix_tbl (tbl, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
  return $out;
}
function wb_apply_ddl(PDO $pdo): int { $n = 0; foreach (wb_ddl() as $s) { $pdo->exec($s); $n++; } return $n; }
if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) { foreach (wb_ddl() as $s) echo $s, ";\n\n"; }
