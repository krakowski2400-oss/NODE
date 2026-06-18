<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('GET');
rate_limit('jobs_download');

$jobToken = safe_token($_GET['token'] ?? '', 'job');
$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM jobs WHERE public_token = :token LIMIT 1');
$stmt->execute(['token' => $jobToken]);
$job = $stmt->fetch();

if (!$job) {
    error_response('Nie znaleziono joba.', 404);
}

$itemsStmt = $pdo->prepare('SELECT * FROM job_items WHERE job_id = :job_id ORDER BY id ASC');
$itemsStmt->execute(['job_id' => $job['id']]);
$items = $itemsStmt->fetchAll();

$filesStmt = $pdo->prepare('SELECT * FROM job_files WHERE job_id = :job_id ORDER BY id ASC');
$filesStmt->execute(['job_id' => $job['id']]);
$files = $filesStmt->fetchAll();

$zipFile = null;
foreach ($files as $file) {
    if ($file['type'] === 'zip') {
        $zipFile = $file;
        break;
    }
}

if ($zipFile) {
    $zipPath = absolute_storage_path((string) $zipFile['path']);
    if (is_file($zipPath)) {
        $filename = 'kreacje_' . $jobToken . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($zipPath));
        header('Cache-Control: no-store');
        readfile($zipPath);
        exit;
    }
}

$filename = 'kreacje_' . $jobToken . '.json';

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

echo json_encode([
    'note' => 'To jest mock pobrania. W kolejnej fazie backend zwróci ZIP z input/output/manifest.',
    'job' => $job,
    'items' => $items,
    'files' => $files,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
