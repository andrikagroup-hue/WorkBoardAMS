#!/bin/bash
# WorkBoard — persiapan sekali jalan di hosting. Semua rahasia dibuat DI SERVER ini dan hanya disimpan di wb_private/config.php (di luar folder web).
set -u
H="$HOME"; P="$H/wb_private"; APP="$H/wb_app"; PHP=/opt/cpanel/ea-php84/root/usr/bin/php
[ -f "$P/setup.done" ] && { echo "sudah pernah"; exit 0; }
umask 077
echo "== $(date) user=$(whoami) home=$H"
"$PHP" -v | head -1
echo "ext: $("$PHP" -m | grep -i -E '^(pdo_mysql|zip|curl|mbstring|openssl|fileinfo)$' | tr '\n' ' ')"
gen(){ "$PHP" -r '$a="ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789";$s="";for($i=0;$i<'"$1"';$i++)$s.=$a[random_int(0,strlen($a)-1)];echo $s;'; }
hex(){ "$PHP" -r 'echo bin2hex(random_bytes(32));'; }
DBN="pta45603_workboard"; DBU="pta45603_workboard"; DBP="$(gen 32)"
uapi --output=json Mysql create_database name="$DBN" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "create_database: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
uapi --output=json Mysql create_user name="$DBU" password="$DBP" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "create_user: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
uapi --output=json Mysql set_privileges_on_database user="$DBU" database="$DBN" privileges="ALL PRIVILEGES" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "privileges: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
mkdir -p "$P/backups" "$P/files" "$APP"; chmod 700 "$P" "$P/backups" "$P/files"; chmod 755 "$APP"
cat > "$P/config.php" <<CFG
<?php
// RAHASIA WorkBoard AMS — jangan dibagikan, jangan dimasukkan ke GitHub.
return [
  'db_host' => 'localhost', 'db_name' => '$DBN', 'db_user' => '$DBU', 'db_pass' => '$DBP',
  'sign_secret' => '$(hex)', 'backup_token' => '$(hex)', 'zip_password' => '$(gen 28)', 'export_secret' => '$(hex)',
  'supabase_url' => 'https://xcmpsmydlgtvegqtokez.supabase.co',
  'supabase_key' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InhjbXBzbXlkbGd0dmVncXRva2V6Iiwicm9sZSI6ImFub24iLCJpYXQiOjE3ODE4NTI1NjAsImV4cCI6MjA5NzQyODU2MH0.opac4K11jP9O85PqsZV5BWD08oaaZ2OehQrvp2R_wsY',
  'app_dir' => '$APP', 'files_dir' => '$P/files', 'php_bin' => '$PHP', 'deploy_branch' => 'hosting',
  'app_url' => 'https://wb.ptams.id', 'mail_from' => 'no-reply@ptams.id', 'vapid_subject' => 'https://wb.ptams.id', 'google_client_id' => '',
];
CFG
chmod 600 "$P/config.php"
"$PHP" -r '$c=require "'"$P"'/config.php"; echo hash("sha256",$c["export_secret"]);' > "$P/export_secret.sha256"; chmod 644 "$P/export_secret.sha256"
touch "$P/setup.done"; echo "== selesai $(date)"
