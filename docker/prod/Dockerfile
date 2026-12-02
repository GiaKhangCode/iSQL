# Image production. Ngữ cảnh build là thư mục iSQL/ (xem docker-compose.prod.yml). Hai image đích:
#   app  PHP-FPM chứa sẵn mã và thư viện (dùng cho php, queue, migrate)
#   web  Caddy phục vụ frontend đã build và chuyển /api cho app

FROM php:8.3-fpm-bookworm AS php-base

RUN apt-get update && apt-get install -y \
    build-essential gnupg2 curl unzip libzip-dev libpng-dev libonig-dev libxml2-dev

# Microsoft ODBC driver cho SQL Server
RUN curl -fsSL --retry 5 --retry-delay 3 https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft-prod.gpg \
    && curl -fsSL --retry 5 --retry-delay 3 https://packages.microsoft.com/config/debian/12/prod.list > /etc/apt/sources.list.d/mssql-release.list \
    && apt-get update \
    && ACCEPT_EULA=Y apt-get install -y msodbcsql18 unixodbc-dev

# Phiên bản extension ghim cứng để lần build nào cũng như nhau.
RUN docker-php-ext-install pdo pdo_mysql mbstring zip exif pcntl bcmath gd opcache \
    && pecl install sqlsrv-5.13.3 \
    && pecl install pdo_sqlsrv-5.13.3 \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable sqlsrv pdo_sqlsrv redis


FROM php-base AS app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY backend/ ./
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app \
        bootstrap/cache public/uploads/contest-banners \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache public/uploads
COPY docker/prod/php.ini /usr/local/etc/php/conf.d/zz-isql.ini
COPY docker/prod/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-isql.conf
COPY docker/prod/entrypoint.sh /usr/local/bin/isql-entrypoint
RUN chmod +x /usr/local/bin/isql-entrypoint
ENTRYPOINT ["isql-entrypoint"]
CMD ["php-fpm"]


FROM node:22-bookworm-slim AS frontend
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# Để trống: trình duyệt gọi API cùng domain (/api/...).
ENV VITE_API_URL=""
RUN npm run build


FROM caddy:2-alpine AS web
COPY docker/prod/Caddyfile /etc/caddy/Caddyfile
COPY --from=frontend /app/dist /srv
# Caddy cần thấy index.php để chuyển request cho PHP-FPM.
COPY backend/public/index.php /var/www/html/public/index.php
