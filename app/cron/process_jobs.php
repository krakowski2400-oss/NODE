<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '_bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'OpenAiImageClient.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'OpenAiTextClient.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'AiService.php';

set_time_limit(0);

final class JobCancelledException extends RuntimeException
{
}

$pdo = db();
$aiConfig = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ai.php';
$aiService = new AiService($aiConfig);
$limit = (int) ($argv[1] ?? 5);
$targetToken = (string) ($argv[2] ?? '');
$processed = 0;

$whereToken = $targetToken !== '' ? " AND public_token = :target_token" : "";
$stmt = $pdo->prepare("
    SELECT *
    FROM jobs
    WHERE status IN ('pending', 'processing')
      AND (locked_until IS NULL OR locked_until < NOW())
      {$whereToken}
    ORDER BY id ASC
    LIMIT :limit
");
$stmt->bindValue('limit', $limit, PDO::PARAM_INT);
if ($targetToken !== '') {
    $stmt->bindValue('target_token', $targetToken, PDO::PARAM_STR);
}
$stmt->execute();
$jobs = $stmt->fetchAll();

foreach ($jobs as $job) {
    $claim = $pdo->prepare("
        UPDATE jobs
        SET locked_until = DATE_ADD(NOW(), INTERVAL 2 MINUTE)
        WHERE id = :id
          AND (locked_until IS NULL OR locked_until < NOW())
    ");
    $claim->execute(['id' => $job['id']]);

    if ($claim->rowCount() !== 1) {
        continue;
    }

    try {
        app_log('worker_claimed_job', [
            'job_token' => $job['public_token'],
            'step' => $job['current_step'],
        ]);
        process_job($pdo, $job, $aiService);
        $processed++;
    } catch (JobCancelledException $e) {
        app_log('worker_job_cancelled', [
            'job_token' => $job['public_token'] ?? null,
            'message' => $e->getMessage(),
        ]);
        finalize_job_cancelled($pdo, $job, $e->getMessage());
    } catch (Throwable $e) {
        app_log('worker_job_failed', [
            'job_token' => $job['public_token'] ?? null,
            'message' => $e->getMessage(),
        ]);
        mark_job_failed($pdo, (int) $job['id'], $e->getMessage());
    }
}

echo "Przetworzone joby: {$processed}" . PHP_EOL;

function process_job(PDO $pdo, array $job, AiService $aiService): void
{
    throw_if_job_cancelled($pdo, $job);

    $step = (string) $job['current_step'];

    if ($step === 'pending') {
        update_job_step($pdo, (int) $job['id'], 'processing', 'prepare', 12);
        return;
    }

    if ($step === 'prepare') {
        update_job_step($pdo, (int) $job['id'], 'processing', 'upload', 32);
        return;
    }

    if ($step === 'upload') {
        if ($job['source'] === 'xml') {
            download_xml_inputs($pdo, $job);
        }
        update_job_step($pdo, (int) $job['id'], 'processing', 'queue', 48);
        return;
    }

    if ($step === 'queue') {
        mark_items_processing($pdo, (int) $job['id']);
        update_job_step($pdo, (int) $job['id'], 'processing', 'generate', 78);
        return;
    }

    if ($step === 'generate') {
        generate_item_outputs($pdo, $job, $aiService);
        throw_if_job_cancelled($pdo, $job);
        ensure_job_has_outputs($pdo, (int) $job['id']);
        $zipPath = build_job_zip($pdo, $job);
        $relativeZipPath = 'storage/jobs/' . $job['public_token'] . '/' . basename($zipPath);

        $result = [
            'zip_path' => $relativeZipPath,
            'message' => 'ZIP zawiera tylko wygenerowane pliki output.',
        ];

        $stmt = $pdo->prepare("
            UPDATE jobs
            SET status = 'complete',
                current_step = 'done',
                progress_current = 100,
                result_json = :result_json,
                download_url = :download_url,
                locked_until = NULL,
                finished_at = COALESCE(finished_at, NOW())
            WHERE id = :id
        ");
        $stmt->execute([
            'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'download_url' => 'api/jobs/download?token=' . rawurlencode((string) $job['public_token']),
            'id' => $job['id'],
        ]);

        $fileStmt = $pdo->prepare("
            INSERT INTO job_files (job_id, job_item_id, type, path, original_name, mime_type, size_bytes)
            VALUES (:job_id, NULL, 'zip', :path, :original_name, 'application/zip', :size_bytes)
        ");
        $fileStmt->execute([
            'job_id' => $job['id'],
            'path' => $relativeZipPath,
            'original_name' => basename($zipPath),
            'size_bytes' => filesize($zipPath) ?: 0,
        ]);
        return;
    }

    update_job_step($pdo, (int) $job['id'], 'processing', 'prepare', 12);
}

function ensure_job_has_outputs(PDO $pdo, int $jobId): void
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM job_items WHERE job_id = :job_id AND status = 'complete'");
    $stmt->execute(['job_id' => $jobId]);

    if ((int) $stmt->fetchColumn() === 0) {
        throw new RuntimeException('Nie wygenerowano żadnej poprawnej kreacji.');
    }
}

function update_job_step(PDO $pdo, int $jobId, string $status, string $step, int $progress): void
{
    $stmt = $pdo->prepare("
        UPDATE jobs
        SET status = :status,
            current_step = :step,
            progress_current = :progress,
            locked_until = NULL,
            started_at = COALESCE(started_at, NOW())
        WHERE id = :id
    ");
    $stmt->execute([
        'status' => $status,
        'step' => $step,
        'progress' => $progress,
        'id' => $jobId,
    ]);

    app_log('worker_step_updated', [
        'job_id' => $jobId,
        'status' => $status,
        'step' => $step,
        'progress' => $progress,
    ]);
}

function mark_items_processing(PDO $pdo, int $jobId): void
{
    $stmt = $pdo->prepare("UPDATE job_items SET status = 'processing' WHERE job_id = :job_id AND status = 'pending'");
    $stmt->execute(['job_id' => $jobId]);
}

function download_xml_inputs(PDO $pdo, array $job): void
{
    $existingStmt = $pdo->prepare("SELECT COUNT(*) FROM job_files WHERE job_id = :job_id AND type = 'input'");
    $existingStmt->execute(['job_id' => $job['id']]);
    if ((int) $existingStmt->fetchColumn() > 0) {
        return;
    }

    $itemsStmt = $pdo->prepare("SELECT * FROM job_items WHERE job_id = :job_id AND status != 'failed' ORDER BY id ASC");
    $itemsStmt->execute(['job_id' => $job['id']]);
    $items = $itemsStmt->fetchAll();

    $fileStmt = $pdo->prepare("
        INSERT INTO job_files (job_id, job_item_id, type, path, original_name, mime_type, size_bytes)
        VALUES (:job_id, :job_item_id, 'input', :path, :original_name, :mime_type, :size_bytes)
    ");

    foreach ($items as $item) {
        $input = json_decode((string) $item['input_json'], true) ?: [];
        $imageUrls = $input['image_urls'] ?? [];
        if (!is_array($imageUrls) || count($imageUrls) === 0) {
            append_item_error($pdo, (int) $item['id'], 'Brak linków do zdjęć produktu.');
            continue;
        }

        $itemToken = sanitize_filename((string) $item['item_token']);
        $inputDir = APP_JOBS . DIRECTORY_SEPARATOR . $job['public_token'] . DIRECTORY_SEPARATOR . 'input' . DIRECTORY_SEPARATOR . $itemToken;
        ensure_directory($inputDir);

        foreach (array_slice($imageUrls, 0, (int) APP_CONFIG['max_product_images']) as $index => $url) {
            try {
                $download = download_image((string) $url);
                $extension = extension_from_mime($download['mime_type']);
                $filename = $itemToken . '_' . ($index + 1) . '.' . $extension;
                $path = $inputDir . DIRECTORY_SEPARATOR . $filename;
                file_put_contents($path, $download['bytes']);

                $relativePath = 'storage/jobs/' . $job['public_token'] . '/input/' . $itemToken . '/' . $filename;
                $fileStmt->execute([
                    'job_id' => $job['id'],
                    'job_item_id' => $item['id'],
                    'path' => $relativePath,
                    'original_name' => basename(parse_url((string) $url, PHP_URL_PATH) ?: $filename),
                    'mime_type' => $download['mime_type'],
                    'size_bytes' => strlen($download['bytes']),
                ]);
            } catch (Throwable $e) {
                app_log('worker_input_download_failed', [
                    'job_token' => $job['public_token'],
                    'item_token' => $item['item_token'],
                    'url' => (string) $url,
                    'message' => $e->getMessage(),
                ]);
                append_item_error($pdo, (int) $item['id'], 'Nie udało się pobrać zdjęcia: ' . $e->getMessage());
            }
        }
    }
}

function download_image(string $url): array
{
    validate_remote_url($url, 'URL zdjęcia produktu', true);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => (int) APP_CONFIG['download_timeout_seconds'],
        CURLOPT_USERAGENT => 'ProductCreativeGenerator/0.1',
    ]);

    $bytes = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $mimeType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($bytes === false || $status < 200 || $status >= 300) {
        throw new RuntimeException($error !== '' ? $error : 'HTTP ' . $status);
    }

    if (strlen((string) $bytes) > (int) APP_CONFIG['max_download_bytes']) {
        throw new RuntimeException('Plik przekracza limit rozmiaru.');
    }

    $mimeType = strtolower(trim(explode(';', $mimeType)[0]));
    if (!str_starts_with($mimeType, 'image/')) {
        throw new RuntimeException('URL nie zwrócił obrazu.');
    }

    return [
        'bytes' => (string) $bytes,
        'mime_type' => $mimeType,
    ];
}

function extension_from_mime(string $mimeType): string
{
    return match ($mimeType) {
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        default => 'jpg',
    };
}

function append_item_error(PDO $pdo, int $itemId, string $message): void
{
    $stmt = $pdo->prepare("
        UPDATE job_items
        SET status = 'failed',
            error_message = TRIM(CONCAT(COALESCE(error_message, ''), '\n', :message))
        WHERE id = :id
    ");
    $stmt->execute([
        'message' => $message,
        'id' => $itemId,
    ]);
}

function generate_item_outputs(PDO $pdo, array $job, AiService $aiService): void
{
    $inputFilesStmt = $pdo->prepare("SELECT * FROM job_files WHERE job_id = :job_id AND type = 'input' ORDER BY id ASC");
    $inputFilesStmt->execute(['job_id' => $job['id']]);
    $inputFiles = $inputFilesStmt->fetchAll();

    $styleReferenceFilesStmt = $pdo->prepare("SELECT * FROM job_files WHERE job_id = :job_id AND type = 'style_reference' ORDER BY id ASC");
    $styleReferenceFilesStmt->execute(['job_id' => $job['id']]);
    $styleReferenceFiles = $styleReferenceFilesStmt->fetchAll();

    $logoReferenceFilesStmt = $pdo->prepare("SELECT * FROM job_files WHERE job_id = :job_id AND type = 'logo_reference' ORDER BY id ASC");
    $logoReferenceFilesStmt->execute(['job_id' => $job['id']]);
    $logoReferenceFiles = $logoReferenceFilesStmt->fetchAll();

    $itemsStmt = $pdo->prepare("SELECT * FROM job_items WHERE job_id = :job_id AND status != 'failed' ORDER BY id ASC");
    $itemsStmt->execute(['job_id' => $job['id']]);
    $items = $itemsStmt->fetchAll();

    if (count($items) === 0) {
        throw new RuntimeException('Brak poprawnych produktów do wygenerowania.');
    }

    $expectedOutputs = expected_output_count($job, $items);
    $generatedOutputs = current_output_count($pdo, (int) $job['id']);

    $updateItem = $pdo->prepare("
        UPDATE job_items
        SET status = 'complete',
            result_json = :result_json
        WHERE id = :id
    ");

    $fileStmt = $pdo->prepare("
        INSERT INTO job_files (job_id, job_item_id, type, path, original_name, mime_type, size_bytes)
        VALUES (:job_id, :job_item_id, 'output', :path, :original_name, :mime_type, :size_bytes)
    ");

    foreach ($items as $item) {
        throw_if_job_cancelled($pdo, $job);

        if ((string) $item['status'] === 'complete') {
            continue;
        }

        $itemInputFiles = array_values(array_filter($inputFiles, static function (array $file) use ($item): bool {
            return $file['job_item_id'] === null || (int) $file['job_item_id'] === (int) $item['id'];
        }));

        if (count($itemInputFiles) === 0) {
            append_item_error($pdo, (int) $item['id'], 'Brak pobranych plików wejściowych produktu.');
            continue;
        }

        try {
            $outputs = $aiService->generateCreatives(
                $job,
                $item,
                $itemInputFiles,
                $styleReferenceFiles,
                $logoReferenceFiles,
                static function () use ($pdo, $job, $expectedOutputs, &$generatedOutputs): void {
                    $generatedOutputs++;
                    update_job_generation_progress($pdo, (int) $job['id'], $generatedOutputs, $expectedOutputs);
                    throw_if_job_cancelled($pdo, $job);
                }
            );
        } catch (JobCancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            app_log('worker_item_generation_failed', [
                'job_token' => $job['public_token'],
                'item_token' => $item['item_token'],
                'message' => $e->getMessage(),
            ]);
            append_item_error($pdo, (int) $item['id'], $e->getMessage());
            continue;
        }

        $updateItem->execute([
            'result_json' => json_encode([
                'provider' => APP_AI_CONFIG['provider'] ?? 'mock',
                'outputs' => $outputs,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'id' => $item['id'],
        ]);

        foreach ($outputs as $output) {
            $fileStmt->execute([
                'job_id' => $job['id'],
                'job_item_id' => $item['id'],
                'path' => $output['path'],
                'original_name' => $output['filename'],
                'mime_type' => $output['mime_type'],
                'size_bytes' => $output['size_bytes'],
            ]);
        }

        app_log('worker_item_generated', [
            'job_token' => $job['public_token'],
            'item_token' => $item['item_token'],
            'outputs' => count($outputs),
        ]);
    }
}

function expected_output_count(array $job, array $items): int
{
    $input = json_decode((string) $job['input_json'], true) ?: [];
    $brief = $input['creativeBrief'] ?? [];
    $variantCount = max(1, (int) ($brief['variantCount'] ?? 1));

    return max(1, count($items) * $variantCount);
}

function current_output_count(PDO $pdo, int $jobId): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM job_files WHERE job_id = :job_id AND type = 'output'");
    $stmt->execute(['job_id' => $jobId]);

    return (int) $stmt->fetchColumn();
}

function update_job_generation_progress(PDO $pdo, int $jobId, int $generatedOutputs, int $expectedOutputs): void
{
    $ratio = $expectedOutputs > 0 ? min(1, $generatedOutputs / $expectedOutputs) : 0;
    $progress = 78 + (int) floor($ratio * 18);

    $stmt = $pdo->prepare("
        UPDATE jobs
        SET status = 'processing',
            current_step = 'generate',
            progress_current = :progress,
            locked_until = DATE_ADD(NOW(), INTERVAL 2 MINUTE)
        WHERE id = :id
    ");
    $stmt->execute([
        'progress' => min(96, max(78, $progress)),
        'id' => $jobId,
    ]);
}

function throw_if_job_cancelled(PDO $pdo, array $job): void
{
    $stmt = $pdo->prepare("SELECT status FROM jobs WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $job['id']]);

    if ((string) $stmt->fetchColumn() === 'cancelled') {
        throw new JobCancelledException('Zadanie zostało anulowane.');
    }
}

function mark_job_failed(PDO $pdo, int $jobId, string $message): void
{
    $itemStmt = $pdo->prepare("
        UPDATE job_items
        SET status = 'failed',
            error_message = COALESCE(NULLIF(error_message, ''), :message)
        WHERE job_id = :job_id
          AND status IN ('pending', 'processing')
    ");
    $itemStmt->execute([
        'message' => $message,
        'job_id' => $jobId,
    ]);

    $downloadUrl = finalize_partial_zip($pdo, $jobId);

    $stmt = $pdo->prepare("
        UPDATE jobs
        SET status = 'failed',
            current_step = 'failed',
            progress_current = 100,
            error_json = JSON_ARRAY(JSON_OBJECT('message', :message)),
            download_url = :download_url,
            locked_until = NULL,
            finished_at = COALESCE(finished_at, NOW())
        WHERE id = :id
    ");
    $stmt->execute([
        'message' => $message,
        'download_url' => $downloadUrl,
        'id' => $jobId,
    ]);

    app_log('worker_marked_job_failed', [
        'job_id' => $jobId,
        'message' => $message,
    ]);
}

function finalize_job_cancelled(PDO $pdo, array $job, string $message): void
{
    $downloadUrl = finalize_partial_zip($pdo, (int) $job['id']);

    $stmt = $pdo->prepare("
        UPDATE jobs
        SET status = 'cancelled',
            current_step = 'cancelled',
            error_json = JSON_ARRAY(JSON_OBJECT('message', :message)),
            download_url = :download_url,
            locked_until = NULL,
            finished_at = COALESCE(finished_at, NOW())
        WHERE id = :id
    ");
    $stmt->execute([
        'message' => $message,
        'download_url' => $downloadUrl,
        'id' => $job['id'],
    ]);
}

function finalize_partial_zip(PDO $pdo, int $jobId): ?string
{
    $stmt = $pdo->prepare("SELECT * FROM jobs WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $jobId]);
    $job = $stmt->fetch();
    if (!$job || current_output_count($pdo, $jobId) === 0) {
        return null;
    }

    $zipPath = build_job_zip($pdo, $job);
    $relativeZipPath = 'storage/jobs/' . $job['public_token'] . '/' . basename($zipPath);

    $deleteStmt = $pdo->prepare("DELETE FROM job_files WHERE job_id = :job_id AND type = 'zip'");
    $deleteStmt->execute(['job_id' => $jobId]);

    $fileStmt = $pdo->prepare("
        INSERT INTO job_files (job_id, job_item_id, type, path, original_name, mime_type, size_bytes)
        VALUES (:job_id, NULL, 'zip', :path, :original_name, 'application/zip', :size_bytes)
    ");
    $fileStmt->execute([
        'job_id' => $jobId,
        'path' => $relativeZipPath,
        'original_name' => basename($zipPath),
        'size_bytes' => filesize($zipPath) ?: 0,
    ]);

    return 'api/jobs/download?token=' . rawurlencode((string) $job['public_token']);
}

function build_job_zip(PDO $pdo, array $job): string
{
    $jobToken = (string) $job['public_token'];
    $jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $jobToken;
    ensure_directory($jobDir);

    $itemsStmt = $pdo->prepare('SELECT id, item_token FROM job_items WHERE job_id = :job_id ORDER BY id ASC');
    $itemsStmt->execute(['job_id' => $job['id']]);
    $items = $itemsStmt->fetchAll();

    $filesStmt = $pdo->prepare("SELECT * FROM job_files WHERE job_id = :job_id AND type = 'output' ORDER BY id ASC");
    $filesStmt->execute(['job_id' => $job['id']]);
    $files = $filesStmt->fetchAll();

    $itemTokensById = [];
    foreach ($items as $item) {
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
        throw new RuntimeException('Brak plików output do spakowania.');
    }

    $zipPath = $jobDir . DIRECTORY_SEPARATOR . 'kreacje_' . $jobToken . '.zip';
    write_stored_zip($zipPath, $entries);

    return $zipPath;
}

function write_stored_zip(string $zipPath, array $entries): void
{
    $handle = fopen($zipPath, 'wb');
    if (!$handle) {
        throw new RuntimeException('Nie udało się utworzyć pliku ZIP.');
    }

    $centralDirectory = '';
    $offset = 0;

    foreach ($entries as $entry) {
        $name = str_replace('\\', '/', (string) $entry['name']);
        $content = (string) $entry['content'];
        $crc = crc32($content);
        $size = strlen($content);
        [$dosTime, $dosDate] = dos_datetime();

        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            0,
            $dosTime,
            $dosDate,
            $crc,
            $size,
            $size,
            strlen($name),
            0
        );

        fwrite($handle, $localHeader . $name . $content);

        $centralDirectory .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            0,
            $dosTime,
            $dosDate,
            $crc,
            $size,
            $size,
            strlen($name),
            0,
            0,
            0,
            0,
            0,
            $offset
        ) . $name;

        $offset += strlen($localHeader) + strlen($name) + $size;
    }

    $centralOffset = $offset;
    fwrite($handle, $centralDirectory);
    $centralSize = strlen($centralDirectory);

    fwrite($handle, pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        count($entries),
        count($entries),
        $centralSize,
        $centralOffset,
        0
    ));

    fclose($handle);
}

function dos_datetime(): array
{
    $time = getdate();
    $dosTime = (($time['hours'] << 11) | ($time['minutes'] << 5) | (int) floor($time['seconds'] / 2));
    $dosDate = ((($time['year'] - 1980) << 9) | ($time['mon'] << 5) | $time['mday']);

    return [$dosTime, $dosDate];
}
