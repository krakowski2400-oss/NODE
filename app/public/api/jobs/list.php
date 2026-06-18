<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('GET');
rate_limit('jobs_list');

$limit = max(1, min(30, (int) ($_GET['limit'] ?? 12)));
$pdo = db();
$stmt = $pdo->prepare("
    SELECT
        id,
        public_token,
        source,
        status,
        current_step,
        progress_current,
        download_url,
        input_json,
        created_at,
        finished_at
    FROM jobs
    ORDER BY id DESC
    LIMIT :limit
");
$stmt->bindValue('limit', $limit, PDO::PARAM_INT);
$stmt->execute();
$jobs = $stmt->fetchAll();

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM job_items WHERE job_id = :job_id');
$fileStmt = $pdo->prepare("SELECT COUNT(*) FROM job_files WHERE job_id = :job_id AND type = 'output'");

$items = array_map(static function (array $job) use ($countStmt, $fileStmt): array {
    $countStmt->execute(['job_id' => $job['id']]);
    $fileStmt->execute(['job_id' => $job['id']]);
    $input = json_decode((string) ($job['input_json'] ?? '{}'), true) ?: [];
    $jobName = trim((string) ($input['jobName'] ?? ''));

    return [
        'job_token' => $job['public_token'],
        'job_name' => $jobName,
        'source' => $job['source'],
        'status' => $job['status'],
        'current_step' => $job['current_step'],
        'progress' => (int) $job['progress_current'],
        'download_url' => $job['download_url'],
        'products_count' => (int) $countStmt->fetchColumn(),
        'output_files_count' => (int) $fileStmt->fetchColumn(),
        'created_at' => $job['created_at'],
        'finished_at' => $job['finished_at'],
    ];
}, $jobs);

json_response([
    'jobs' => $items,
]);
