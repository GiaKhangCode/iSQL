<?php

// Origin được phép gọi API từ trình duyệt, cách nhau bằng dấu phẩy. Frontend chạy dev gọi qua proxy của Vite nên
// cùng origin; khi triển khai frontend ở domain khác phải đặt CORS_ALLOWED_ORIGINS thành đúng domain đó.
$origins = array_values(array_filter(array_map(
    fn (string $origin) => rtrim(trim($origin), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173'))
)));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    // Tải file tài khoản thi đọc tên file từ header này.
    'exposed_headers' => ['Content-Disposition'],
    'max_age' => 600,
    // Frontend gửi cookie ca thi (credentials: include). Không bao giờ kết hợp cookie với "mọi origin".
    'supports_credentials' => !in_array('*', $origins, true),
];
