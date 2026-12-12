<?php

/*
| CORS only matters for API calls made from JavaScript running in a browser on ANOTHER
| origin. Mobile apps, curl, Postman and server-to-server calls ignore it entirely.
|
| Secure default: no origin is allowed. To let a browser front-end call the API, list its
| origin(s) in .env, comma separated, e.g.
|     CORS_ALLOWED_ORIGINS=https://app.example.com,https://admin.example.com
*/
return [
    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Requested-With'],

    'exposed_headers' => ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],

    'max_age' => 600,

    // Bearer tokens are sent in a header, not a cookie, so credentials are never needed.
    'supports_credentials' => false,
];
