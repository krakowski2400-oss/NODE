<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '_bootstrap.php';

$retentionHours = max(1, (int) (APP_CONFIG['retention_hours'] ?? 24));
$pdo = db();

$stmt = $pdo->prepare("
    SELECT id, public_token
    FROM jobs
    WHERE status IN ('complete', 'failed', 'cancelled')
      AND updated_at < DATE_SUB(NOW(), INTERVAL :hours HOUR)
");
$stmt->bindValue('hours', $retentionHours, PDO::PARAM_INT);
$stmt->execute();
$jobs = $stmt->fetchAll();

$deletedJobs = 0;
foreach ($jobs as $job) {
    $jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $job['public_token'];
    delete_directory($jobDir);

    $deleteStmt = $pdo->prepare('DELETE FROM jobs WHERE id = :id');
    $deleteStmt->execute(['id' => $job['id']]);
    $deletedJobs++;
}

$deletedFeeds = cleanup_old_files(APP_FEEDS, $retentionHours);

echo "Usunięte joby: {$deletedJobs}" . PHP_EOL;
echo "Usunięte feedy: {$deletedFeeds}" . PHP_EOL;

function cleanup_old_files(string $dir, int $retentionHours): int
{
    if (!is_dir($dir)) {
        return 0;
    }

    $threshold = time() - ($retentionHours * 3600);
    $deleted = 0;

    foreach (new DirectoryIterator($dir) as $file) {
        if ($file->isDot() || !$file->isFile()) {
            continue;
        }

        if ($file->getMTime() < $threshold) {
            unlink($file->getPathname());
            $deleted++;
        }
    }

    return $deleted;
}

function delete_directory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($dir);
}
