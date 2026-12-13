#!/usr/bin/env bash
# Install or update the QuizB database backup system on the VPS (run as root):
#   sudo bash bin/db-backup/install.sh [--enable-binlog]
# --enable-binlog turns on MariaDB binary logging for point-in-time recovery.
# That needs one MariaDB restart (a few seconds of downtime for every site).
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 1; }
here=$(cd "$(dirname "$0")" && pwd)
enable_binlog=0; [[ ${1:-} == --enable-binlog ]] && enable_binlog=1

command -v zstd >/dev/null || apt-get install -y zstd
for f in quizb-db-backup quizb-db-restore quizb-db-backup-alert; do
  install -m 0750 -o root -g root "$here/$f" "/usr/local/sbin/$f"
done
install -d -m 0700 /var/backups/quizb-db /etc/quizb-db-backup
[[ -e /etc/quizb-db-backup.conf ]] || install -m 0600 "$here/quizb-db-backup.conf.example" /etc/quizb-db-backup.conf
for u in "$here"/systemd/*; do install -m 0644 "$u" /etc/systemd/system/; done

if (( enable_binlog )); then
  install -m 0644 "$here/60-quizb-binlog.cnf" /etc/mysql/mariadb.conf.d/60-quizb-binlog.cnf
  if [[ $(mariadb -N -e 'SELECT @@log_bin') != 1 ]]; then
    echo "restarting MariaDB to enable the binary log"
    systemctl restart mariadb
    [[ $(mariadb -N -e 'SELECT @@log_bin') == 1 ]] || { echo "binlog still off" >&2; exit 1; }
  fi
fi

systemctl daemon-reload
systemctl enable --now quizb-db-backup-hourly.timer quizb-db-backup-daily.timer quizb-db-backup-verify.timer
systemctl list-timers 'quizb-db-backup-*' --no-pager
