<?php

declare(strict_types=1);

return [
    // 保存時間は秒単位。通常は最大5分の反映遅延を許容する。
    // 0 を指定するとキャッシュを保存しない。
    'admin_cache_ttl_seconds' => (int) env('DASHBOARD_ADMIN_CACHE_TTL_SECONDS', 300),

    'admin_kpi_cache_key' => 'dashboard:admin:kpi:v1',
    'admin_completion_rate_cache_key' => 'dashboard:admin:completion-rate:v1',
    'admin_cache_lock_key' => 'dashboard:admin:aggregate-lock:v1',
];
