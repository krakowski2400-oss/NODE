<?php
declare(strict_types=1);

return [
    'timezone' => 'Europe/Warsaw',
    'max_xml_bytes' => 5 * 1024 * 1024,
    'max_preview_products' => 0,
    'max_job_products' => 0,
    'max_total_variants' => 0,
    'max_product_images' => 4,
    'max_upload_bytes' => 12 * 1024 * 1024,
    'max_download_bytes' => 12 * 1024 * 1024,
    'download_timeout_seconds' => 15,
    'allow_private_network_urls' => false,
    'enable_local_browser_worker' => false,
    'retention_hours' => 24,
    'rate_limit_window_seconds' => 60,
    'rate_limit_max_requests' => 80,
    'rate_limit_max_job_starts' => 12,
    'storage_dir' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage',
];
