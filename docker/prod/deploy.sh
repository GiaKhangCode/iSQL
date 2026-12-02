#!/usr/bin/env bash
# Build và khởi động bản production từ mã đang có trong thư mục. Chạy trên máy chủ: bash docker/prod/deploy.sh
set -euo pipefail
cd "$(dirname "$0")/../.."

env_file=docker/prod/.env
[ -f "$env_file" ] || { echo "Thiếu $env_file (xem docker/prod/.env.example)"; exit 1; }
compose=(docker compose -f docker/docker-compose.prod.yml --env-file "$env_file")

# Build xong mới thay container, nên bản đang chạy vẫn phục vụ trong lúc build.
"${compose[@]}" build web php
"${compose[@]}" up -d --remove-orphans
"${compose[@]}" ps
docker image prune -f >/dev/null

echo "Chờ API trả lời..."
for _ in $(seq 1 60); do
    if "${compose[@]}" exec -T php php -r 'exit(@fsockopen("127.0.0.1", 9000) ? 0 : 1);' 2>/dev/null; then
        echo "PHP-FPM đã chạy."
        exit 0
    fi
    sleep 2
done
echo "PHP-FPM chưa chạy. Xem log: ${compose[*]} logs php migrate"
exit 1
