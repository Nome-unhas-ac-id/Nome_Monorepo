<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Frontend Nome (dan website instansi yang memakai API ini) berjalan di
| origin yang berbeda dari backend, jadi browser butuh izin CORS.
| Autentikasi memakai token Bearer, bukan cookie, sehingga
| supports_credentials tetap false.
|
| CORS_ALLOWED_ORIGINS berisi daftar origin dipisah koma, misalnya:
|   CORS_ALLOWED_ORIGINS=http://localhost:8080,https://web-instansi.go.id
| Kosongkan untuk menolak semua origin lain (hanya same-origin).
|
*/

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'ngrok-skip-browser-warning'],

    // Agar frontend dapat membaca nama berkas saat mengunduh PDF/DOCX.
    'exposed_headers' => ['Content-Disposition', 'Retry-After'],

    'max_age' => 600,

    'supports_credentials' => false,

];
