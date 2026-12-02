#!/usr/bin/env bash
# Sao lưu MySQL và ảnh người dùng tải lên. Sandbox SQL Server chỉ chứa bài chạy thử nên không cần sao lưu.
# Dùng: bash docker/prod/backup.sh [thư_mục_đích]   (mặc định ~/isql-backups, giữ 14 ngày)
set -euo pipefail
cd "$(dirname "$0")/../.."
compose=(docker compose -f docker/docker-compose.prod.yml --env-file docker/prod/.env)
target="${1:-$HOME/isql-backups}"
stamp="$(date +%Y%m%d-%H%M%S)"
umask 077
mkdir -p "$target"

# File chứa mật khẩu đã băm và dữ liệu sinh viên: giữ quyền đọc chỉ cho chủ sở hữu.
"${compose[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --single-transaction --no-tablespaces --routines --triggers sql_uit' \
    | gzip > "$target/mysql-$stamp.sql.gz"
"${compose[@]}" exec -T php tar -C /var/www/html/public -czf - uploads > "$target/uploads-$stamp.tar.gz"

gzip -t "$target/mysql-$stamp.sql.gz"
find "$target" -type f \( -name 'mysql-*.sql.gz' -o -name 'uploads-*.tar.gz' \) -mtime +14 -delete
ls -lh "$target" | tail -n 4
