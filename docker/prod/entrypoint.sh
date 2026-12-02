#!/bin/sh
# Cấu hình lấy từ biến môi trường lúc container chạy, nên cache được dựng ở đây chứ không phải lúc build.
set -e
php artisan config:cache
php artisan route:cache
exec "$@"
