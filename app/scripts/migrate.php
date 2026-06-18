<?php
declare(strict_types=1);

$config = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
$charset = (string) ($config['charset'] ?? 'utf8mb4');
$database = (string) $config['database'];

$serverDsn = sprintf(
    'mysql:host=%s;port=%d;charset=%s',
    $config['host'],
    (int) $config['port'],
    $charset
);

$server = new PDO($serverDsn, (string) $config['username'], (string) $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$server->exec(sprintf(
    'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
    str_replace('`', '``', $database)
));

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['host'],
    (int) $config['port'],
    $database,
    $charset
);

$pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->exec("
CREATE TABLE IF NOT EXISTS jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_token VARCHAR(80) NOT NULL UNIQUE,
    source ENUM('manual', 'xml') NOT NULL,
    status ENUM('pending', 'processing', 'waiting_retry', 'complete', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    current_step VARCHAR(80) NOT NULL DEFAULT 'pending',
    progress_current INT UNSIGNED NOT NULL DEFAULT 0,
    progress_total INT UNSIGNED NOT NULL DEFAULT 100,
    input_json JSON NOT NULL,
    result_json JSON NULL,
    error_json JSON NULL,
    download_url VARCHAR(255) NULL,
    locked_until DATETIME NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_jobs_status (status),
    INDEX idx_jobs_locked_until (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS job_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_id BIGINT UNSIGNED NOT NULL,
    item_token VARCHAR(120) NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    status ENUM('pending', 'processing', 'complete', 'failed') NOT NULL DEFAULT 'pending',
    input_json JSON NOT NULL,
    result_json JSON NULL,
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_job_items_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    INDEX idx_job_items_job_id (job_id),
    INDEX idx_job_items_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS job_files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_id BIGINT UNSIGNED NOT NULL,
    job_item_id BIGINT UNSIGNED NULL,
    type VARCHAR(40) NOT NULL,
    path VARCHAR(500) NOT NULL,
    original_name VARCHAR(255) NULL,
    mime_type VARCHAR(120) NULL,
    size_bytes BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_job_files_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    CONSTRAINT fk_job_files_item FOREIGN KEY (job_item_id) REFERENCES job_items(id) ON DELETE SET NULL,
    INDEX idx_job_files_job_id (job_id),
    INDEX idx_job_files_item_id (job_item_id),
    INDEX idx_job_files_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "Migracje wykonane dla bazy: {$database}" . PHP_EOL;
