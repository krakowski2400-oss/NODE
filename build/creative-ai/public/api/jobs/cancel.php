<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('POST');
rate_limit('jobs_cancel');

$payload = read_json_body();
$jobToken = safe_token((string) ($payload['token'] ?? ''), 'job');

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM jobs WHERE public_token = :token LIMIT 1');
$stmt->execute(['token' => $jobToken]);
$job = $stmt->fetch();

if (!$job) {
    error_response('Nie znaleziono joba.', 404);
}

if (in_array($job['status'], ['complete', 'failed', 'cancelled'], true)) {
    json_response([
        'job_token' => $jobToken,
        'status' => $job['status'],
        'download_url' => $job['download_url'] ?? null,
    ]);
}

$downloadUrl = create_output_zip_if_available($pdo, $job);

$update = $pdo->prepare("
    UPDATE jobs
    SET status = 'cancelled',
        current_step = 'cancelled',
        download_url = :download_url,
        locked_until = NULL,
        finished_at = COALESCE(finished_at, NOW())
    WHERE id = :id
");
$update->execute([
    'download_url' => $downloadUrl,
    'id' => $job['id'],
]);

json_response([
    'job_token' => $jobToken,
    'status' => 'cancelled',
    'download_url' => $downloadUrl,
]);

function create_output_zip_if_available(PDO $pdo, array $job): ?string
{
    $filesStmt = $pdo->prepare("SELECT * FROM job_files WHERE job_id = :job_id AND type = 'output' ORDER BY id ASC");
    $filesStmt->execute(['job_id' => $job['id']]);
    $files = $filesStmt->fetchAll();
    if (count($files) === 0) {
        return null;
    }

    $itemsStmt = $pdo->prepare('SELECT id, item_token FROM job_items WHERE job_id = :job_id ORDER BY id ASC');
    $itemsStmt->execute(['job_id' => $job['id']]);
    $itemTokensById = [];
    foreach ($itemsStmt->fetchAll() as $item) {
        $itemTokensById[(int) $item['id']] = sanitize_filename((string) $item['item_token']);
    }

    $entries = [];
    foreach ($files as $file) {
        $absolutePath = absolute_storage_path((string) $file['path']);
        if (!is_file($absolutePath)) {
            continue;
        }

        $itemPrefix = '';
        if ($file['job_item_id'] !== null && isset($itemTokensById[(int) $file['job_item_id']])) {
            $itemPrefix = $itemTokensById[(int) $file['job_item_id']] . '/';
        }

        $entries[] = [
            'name' => $itemPrefix . sanitize_filename((string) ($file['original_name'] ?: basename($absolutePath))),
            'content' => file_get_contents($absolutePath),
        ];
    }

    if (count($entries) === 0) {
        return null;
    }

    $jobToken = (string) $job['public_token'];
    $jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $jobToken;
    ensure_directory($jobDir);
    $zipPath = $jobDir . DIRECTORY_SEPARATOR . 'kreacje_' . $jobToken . '.zip';
    write_stored_zip_for_cancel($zipPath, $entries);

    $relativeZipPath = 'storage/jobs/' . $jobToken . '/' . basename($zipPath);
    $deleteStmt = $pdo->prepare("DELETE FROM job_files WHERE job_id = :job_id AND type = 'zip'");
    $deleteStmt->execute(['job_id' => $job['id']]);

    $zipStmt = $pdo->prepare("
        INSERT INTO job_files (job_id, job_item_id, type, path, original_name, mime_type, size_bytes)
        VALUES (:job_id, NULL, 'zip', :path, :original_name, 'application/zip', :size_bytes)
    ");
    $zipStmt->execute([
        'job_id' => $job['id'],
        'path' => $relativeZipPath,
        'original_name' => basename($zipPath),
        'size_bytes' => filesize($zipPath) ?: 0,
    ]);

    return 'api/jobs/download?token=' . rawurlencode($jobToken);
}

function write_stored_zip_for_cancel(string $zipPath, array $entries): void
{
    $handle = fopen($zipPath, 'wb');
    if (!$handle) {
        error_response('Nie udało się utworzyć pliku ZIP.', 500);
    }

    $centralDirectory = '';
    $offset = 0;

    foreach ($entries as $entry) {
        $name = str_replace('\\', '/', (string) $entry['name']);
        $content = (string) $entry['content'];
        $crc = crc32($content);
        $size = strlen($content);
        [$dosTime, $dosDate] = dos_datetime_for_cancel();

        $localHeader = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0);
        fwrite($handle, $localHeader . $name . $content);

        $centralDirectory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($localHeader) + strlen($name) + $size;
    }

    $centralOffset = $offset;
    fwrite($handle, $centralDirectory);
    $centralSize = strlen($centralDirectory);
    fwrite($handle, pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), $centralSize, $centralOffset, 0));
    fclose($handle);
}

function dos_datetime_for_cancel(): array
{
    $time = getdate();
    $dosTime = (($time['hours'] & 0x1f) << 11) | (($time['minutes'] & 0x3f) << 5) | ((int) floor($time['seconds'] / 2) & 0x1f);
    $dosDate = ((($time['year'] - 1980) & 0x7f) << 9) | (($time['mon'] & 0x0f) << 5) | ($time['mday'] & 0x1f);

    return [$dosTime, $dosDate];
}
