<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('GET');
rate_limit('jobs_status');

$jobToken = safe_token($_GET['token'] ?? '', 'job');
$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM jobs WHERE public_token = :token LIMIT 1');
$stmt->execute(['token' => $jobToken]);
$job = $stmt->fetch();

if (!$job) {
    error_response('Nie znaleziono joba.', 404);
}

$labels = [
    'pending' => 'Oczekuje na worker/cron',
    'prepare' => 'Przygotowanie',
    'upload' => 'Pakowanie',
    'queue' => 'W kolejce',
    'generate' => 'Generowanie',
    'done' => 'Gotowe',
    'failed' => 'Błąd',
    'cancelled' => 'Anulowano',
];
$currentStep = (string) $job['current_step'];
$input = json_decode((string) ($job['input_json'] ?? '{}'), true) ?: [];
$jobName = trim((string) ($input['jobName'] ?? ''));

$itemsStmt = $pdo->prepare('SELECT id, item_token, product_name, status, result_json, error_message FROM job_items WHERE job_id = :job_id ORDER BY id ASC');
$itemsStmt->execute(['job_id' => $job['id']]);
$rawItems = $itemsStmt->fetchAll();

$filesStmt = $pdo->prepare("SELECT job_item_id, type, path, original_name, mime_type, size_bytes FROM job_files WHERE job_id = :job_id AND type IN ('input', 'style_reference', 'logo_reference', 'output', 'zip') ORDER BY id ASC");
$filesStmt->execute(['job_id' => $job['id']]);
$files = $filesStmt->fetchAll();
$files = array_map(static function (array $file) use ($jobToken): array {
    if (in_array($file['type'], ['input', 'style_reference', 'logo_reference', 'output'], true)) {
        $file['preview_url'] = storage_relative_url((string) $file['path'], $jobToken);
    }

    return $file;
}, $files);

$filesByItem = [];
foreach ($files as $file) {
    if ($file['job_item_id'] === null) {
        continue;
    }

    $itemId = (int) $file['job_item_id'];
    $type = (string) $file['type'];
    $filesByItem[$itemId][$type][] = $file;
}

$items = array_map(static function (array $item) use ($filesByItem): array {
    $itemId = (int) $item['id'];

    return [
        'id' => $itemId,
        'item_token' => $item['item_token'],
        'product_name' => $item['product_name'],
        'status' => $item['status'],
        'result' => json_decode((string) ($item['result_json'] ?? 'null'), true),
        'error_message' => $item['error_message'],
        'input_files' => $filesByItem[$itemId]['input'] ?? [],
        'output_files' => $filesByItem[$itemId]['output'] ?? [],
    ];
}, $rawItems);

json_response([
    'job_token' => $jobToken,
    'job_name' => $jobName,
    'status' => $job['status'],
    'current_step' => $currentStep,
    'progress' => (int) $job['progress_current'],
    'label' => $labels[$currentStep] ?? $currentStep,
    'download_url' => $job['download_url'],
    'errors' => json_decode((string) ($job['error_json'] ?? '[]'), true) ?: [],
    'items' => $items,
    'files' => $files,
]);
