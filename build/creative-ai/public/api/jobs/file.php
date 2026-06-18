<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('GET');
rate_limit('jobs_file');

$path = (string) ($_GET['path'] ?? '');
if ($path === '') {
    error_response('Brak ścieżki pliku.');
}
$jobToken = safe_token($_GET['token'] ?? '', 'job');

$pdo = db();
$stmt = $pdo->prepare("
    SELECT f.path, f.original_name, f.mime_type, f.size_bytes
    FROM job_files f
    INNER JOIN jobs j ON j.id = f.job_id
    WHERE f.path = :path
      AND j.public_token = :token
      AND f.type IN ('input', 'output')
    LIMIT 1
");
$stmt->execute([
    'path' => $path,
    'token' => $jobToken,
]);
$file = $stmt->fetch();

if (!$file) {
    error_response('Nie znaleziono pliku.', 404);
}

$absolutePath = absolute_storage_path((string) $file['path']);
if (!is_file($absolutePath)) {
    error_response('Plik nie istnieje na dysku.', 404);
}

$mimeType = (string) ($file['mime_type'] ?: 'application/octet-stream');
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($absolutePath));
header('Cache-Control: private, max-age=300');
header('Content-Disposition: inline; filename="' . addslashes((string) ($file['original_name'] ?: basename($absolutePath))) . '"');
readfile($absolutePath);
exit;
