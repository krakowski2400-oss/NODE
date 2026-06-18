<?php
declare(strict_types=1);

$appRoot = dirname(__DIR__, 2);

$config = load_config_file($appRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');
$databaseConfigPath = $appRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
$databaseConfig = is_file($databaseConfigPath) ? load_config_file($databaseConfigPath) : [];
$aiConfigPath = $appRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ai.php';
$aiConfig = is_file($aiConfigPath) ? load_config_file($aiConfigPath) : ['provider' => 'mock'];

mb_internal_encoding('UTF-8');
date_default_timezone_set((string) ($config['timezone'] ?? 'Europe/Warsaw'));

define('APP_ROOT', $appRoot);
define('APP_BASE', APP_ROOT);
define('APP_CONFIG', $config);
define('APP_DATABASE_CONFIG', $databaseConfig);
define('APP_AI_CONFIG', $aiConfig);
define('APP_STORAGE', (string) ($config['storage_dir'] ?? dirname(APP_ROOT) . DIRECTORY_SEPARATOR . 'storage'));
define('APP_JOBS', APP_STORAGE . DIRECTORY_SEPARATOR . 'jobs');
define('APP_FEEDS', APP_STORAGE . DIRECTORY_SEPARATOR . 'feeds');
define('APP_RATE_LIMITS', APP_STORAGE . DIRECTORY_SEPARATOR . 'rate_limits');
define('APP_LOGS', APP_STORAGE . DIRECTORY_SEPARATOR . 'logs');

ensure_directory(APP_STORAGE);
ensure_directory(APP_JOBS);
ensure_directory(APP_FEEDS);
ensure_directory(APP_RATE_LIMITS);
ensure_directory(APP_LOGS);

function load_config_file(string $path): array
{
    $config = require $path;
    return is_array($config) ? $config : [];
}

function ensure_directory(string $path): void
{
    if (!is_dir($path)) {
        mkdir($path, 0775, true);
    }
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function error_response(string $message, int $status = 400, array $extra = []): void
{
    if ($status >= 500) {
        app_log('api_error', [
            'message' => $message,
            'status' => $status,
            'extra' => $extra,
            'path' => $_SERVER['REQUEST_URI'] ?? '',
        ]);
    }

    json_response(array_merge([
        'error' => true,
        'message' => $message,
    ], $extra), $status);
}

function app_log(string $event, array $context = []): void
{
    $entry = [
        'time' => date(DATE_ATOM),
        'event' => $event,
        'context' => $context,
    ];

    $path = APP_LOGS . DIRECTORY_SEPARATOR . date('Y-m-d') . '.log';
    file_put_contents($path, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function require_method(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        error_response('Nieprawidłowa metoda HTTP.', 405);
    }
}

function rate_limit(string $bucket, ?int $maxRequests = null): void
{
    $window = (int) (APP_CONFIG['rate_limit_window_seconds'] ?? 60);
    $maxRequests ??= (int) (APP_CONFIG['rate_limit_max_requests'] ?? 80);
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $key = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $bucket . '_' . $ip) ?: 'default';
    $path = APP_RATE_LIMITS . DIRECTORY_SEPARATOR . $key . '.json';
    $now = time();

    $data = ['window_start' => $now, 'count' => 0];
    if (is_file($path)) {
        $stored = json_decode((string) file_get_contents($path), true);
        if (is_array($stored)) {
            $data = array_merge($data, $stored);
        }
    }

    if (($now - (int) $data['window_start']) >= $window) {
        $data = ['window_start' => $now, 'count' => 0];
    }

    $data['count'] = (int) $data['count'] + 1;
    write_json_file($path, $data);

    if ($data['count'] > $maxRequests) {
        error_response('Zbyt wiele żądań. Spróbuj ponownie za chwilę.', 429);
    }
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        error_response('Nieprawidłowy JSON.', 400);
    }

    return $data;
}

function sanitize_filename(string $filename): string
{
    $filename = basename($filename);
    $filename = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $filename) ?: 'file';
    return trim($filename, '._') ?: 'file';
}

function validate_job_limits(array $products, array $brief): void
{
    $maxProducts = (int) (APP_CONFIG['max_job_products'] ?? 10);
    if ($maxProducts > 0 && count($products) > $maxProducts) {
        error_response('Za dużo produktów w jednym zadaniu. Limit: ' . $maxProducts . '.');
    }

    $variantCount = max(1, (int) ($brief['variantCount'] ?? 1));
    $maxTotalVariants = (int) (APP_CONFIG['max_total_variants'] ?? 24);
    if ($maxTotalVariants > 0 && $variantCount * count($products) > $maxTotalVariants) {
        error_response('Za dużo wariantów w jednym zadaniu. Limit: ' . $maxTotalVariants . '.');
    }
}

function validate_remote_url(string $url, string $label = 'URL', bool $throw = false): void
{
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        reject_remote_url($label . ' jest nieprawidłowy.', $throw);
    }

    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');

    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        reject_remote_url($label . ' musi używać http albo https.', $throw);
    }

    if ((bool) (APP_CONFIG['allow_private_network_urls'] ?? false)) {
        return;
    }

    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $records = [['ip' => $host]];
    } else {
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    }
    if (!$records) {
        $resolved = gethostbynamel($host) ?: [];
        $records = array_map(static fn (string $ip): array => ['ip' => $ip], $resolved);
    }

    if (!$records) {
        reject_remote_url('Nie udało się sprawdzić hosta dla: ' . $label . '.', $throw);
    }

    foreach ($records as $record) {
        $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip !== '' && is_private_or_reserved_ip($ip)) {
            reject_remote_url($label . ' wskazuje na adres prywatny albo lokalny.', $throw);
        }
    }
}

function reject_remote_url(string $message, bool $throw): void
{
    if ($throw) {
        throw new RuntimeException($message);
    }

    error_response($message);
}

function is_private_or_reserved_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

function storage_relative_url(string $path, ?string $jobToken = null): string
{
    $url = public_api_path('/api/jobs/file') . '?path=' . rawurlencode($path);
    if ($jobToken !== null) {
        $url .= '&token=' . rawurlencode($jobToken);
    }

    return $url;
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = APP_DATABASE_CONFIG;
    if (!$config) {
        error_response('Brak konfiguracji bazy danych.', 500);
    }

    $charset = (string) ($config['charset'] ?? 'utf8mb4');
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        (int) $config['port'],
        $config['database'],
        $charset
    );

    $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function make_token(string $prefix): string
{
    return $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(5));
}

function safe_token(?string $token, string $prefix): string
{
    $token = (string) $token;
    if (!preg_match('/^' . preg_quote($prefix, '/') . '_[A-Za-z0-9_\\-]+$/', $token)) {
        error_response('Nieprawidłowy token.', 400);
    }

    return $token;
}

function write_json_file(string $path, array $data): void
{
    $tmpPath = $path . '.tmp';
    file_put_contents($tmpPath, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmpPath, $path);
}

function read_json_file(string $path): array
{
    if (!is_file($path)) {
        error_response('Nie znaleziono zasobu.', 404);
    }

    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        error_response('Nieprawidłowy zapis danych.', 500);
    }

    return $data;
}

function job_path(string $jobToken): string
{
    return APP_JOBS . DIRECTORY_SEPARATOR . $jobToken . DIRECTORY_SEPARATOR . 'job.json';
}

function feed_path(string $feedToken): string
{
    return APP_FEEDS . DIRECTORY_SEPARATOR . $feedToken . '.json';
}

function public_api_path(string $path): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $apiPosition = strpos($scriptName, '/api/');
    $base = $apiPosition !== false
        ? substr($scriptName, 0, $apiPosition)
        : rtrim(dirname($scriptName), '/\\');
    if (str_ends_with($base, '/public')) {
        $base = substr($base, 0, -7);
    }

    return $base . $path;
}

function absolute_storage_path(string $relativePath): string
{
    $relativePath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
    if (!str_starts_with($relativePath, 'storage' . DIRECTORY_SEPARATOR)) {
        error_response('Nieprawidłowa ścieżka pliku.', 500);
    }

    $absolutePath = APP_BASE . DIRECTORY_SEPARATOR . $relativePath;
    $storageRoot = realpath(APP_STORAGE);
    $resolved = realpath($absolutePath);

    if ($storageRoot !== false && $resolved !== false && !str_starts_with($resolved, $storageRoot)) {
        error_response('Ścieżka pliku wychodzi poza storage.', 500);
    }

    return $absolutePath;
}
