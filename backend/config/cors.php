<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
| No browser calls this API directly: the ERP web app reaches it server-to-server through its
| Next.js proxy (frontend/src/app/api/v1/[...path]/route.ts) and the mobile app is not a
| browser. So no origin is allowed by default. If a browser client ever needs direct access,
| list its exact origin(s), comma-separated, in ERP_CORS_ALLOWED_ORIGINS.
| (docs/system-audit/SECURITY_AUDIT.md SEC-10)
*/

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('ERP_CORS_ALLOWED_ORIGINS', ''))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Device-Id', 'X-Request-Id'],

    'exposed_headers' => ['X-Request-Id', 'Idempotent-Replayed', 'Retry-After'],

    'max_age' => 600,

    'supports_credentials' => false,

];
