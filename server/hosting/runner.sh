#!/bin/bash
# WorkBoard — jalankan tugas sekali-pakai di wb_private/jobs (dipasang sementara selama pindahan, lalu cron-nya dihapus).
J="$HOME/wb_private/jobs"; PHP=/opt/cpanel/ea-php84/root/usr/bin/php
exec 9>"$J/.lock"; flock -n 9 || exit 0
for f in "$J"/*.sh "$J"/*.php; do
  [ -f "$f" ] || continue
  [ -f "$f.done" ] && continue
  touch "$f.done"
  case "$f" in
    *.sh) /bin/bash "$f" > "$f.log" 2>&1 ;;
    *.php) "$PHP" "$f" > "$f.log" 2>&1 ;;
  esac
  echo "exit=$?" >> "$f.log"
done
