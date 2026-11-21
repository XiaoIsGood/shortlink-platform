#!/bin/sh
# 只备份本项目独立实例中的 shortlink_platform，不读取其他项目。
set -eu
umask 077
backup_dir=/srv/shortlink-platform/backups
install -d -m 0700 "$backup_dir"
case "${1:---checkpoint}" in
    --daily) prefix=daily ;;
    --checkpoint) prefix=checkpoint ;;
    *) printf '不支持的备份类型。\n' >&2; exit 2 ;;
esac
stamp=$(date -u +%Y%m%dT%H%M%SZ)
temporary="$backup_dir/$prefix-$stamp-$$.sql.tmp"
final="$backup_dir/$prefix-$stamp-$$.sql"
trap 'rm -f -- "$temporary"' EXIT HUP INT TERM
/www/server/mysql/bin/mysqldump --defaults-extra-file=/etc/shortlink-platform/mysql-admin.cnf \
    --single-transaction --no-tablespaces --set-gtid-purged=OFF \
    --databases shortlink_platform > "$temporary"
test -s "$temporary"
mv -- "$temporary" "$final"
gzip -- "$final"
gzip -t -- "$final.gz"
if [ "$prefix" = daily ]; then
    /usr/bin/python3 /srv/shortlink-platform/current/server/deploy/rotate-backups.py \
        --directory "$backup_dir" --keep "${SHORTLINK_DAILY_BACKUP_KEEP:-30}"
fi
printf '本项目数据库备份完成。\n'
