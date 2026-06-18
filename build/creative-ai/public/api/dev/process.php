<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_bootstrap.php';

require_method('POST');
set_time_limit(0);
ignore_user_abort(true);

$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
$allowedLocalAddresses = ['127.0.0.1', '::1'];
if (!in_array($remoteAddr, $allowedLocalAddresses, true)) {
    error_response('Lokalny worker z przeglądarki jest dostępny tylko z localhost.', 403);
}

if (!(bool) (APP_CONFIG['enable_local_browser_worker'] ?? false)) {
    error_response('Lokalny worker z przeglądarki jest wyłączony w konfiguracji.', 403);
}

$payload = read_json_body();
$jobToken = safe_token($payload['token'] ?? '', 'job');
$phpBinary = PHP_BINARY ?: 'php';
$workerPath = APP_ROOT . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_jobs.php';

if (!is_file($workerPath)) {
    error_response('Nie znaleziono pliku workera.', 500);
}

$command = escapeshellarg($phpBinary)
    . ' ' . escapeshellarg($workerPath)
    . ' 1 '
    . escapeshellarg($jobToken);

$logPath = APP_LOGS . DIRECTORY_SEPARATOR . 'local-worker-' . date('Y-m-d') . '.log';
if (PHP_OS_FAMILY === 'Windows') {
    pclose(popen('start /B "" ' . $command . ' >> ' . escapeshellarg($logPath) . ' 2>&1', 'r'));
} else {
    exec($command . ' >> ' . escapeshellarg($logPath) . ' 2>&1 &');
}

json_response([
    'ok' => true,
    'job_token' => $jobToken,
    'mode' => 'background',
]);
