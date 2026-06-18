<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '_bootstrap.php';

$pdo = db();
$stmt = $pdo->query("
    SELECT public_token, status, current_step, progress_current
    FROM jobs
    WHERE status IN ('pending', 'processing', 'waiting_retry')
    ORDER BY id ASC
");
$rows = $stmt->fetchAll();

if (!$rows) {
    echo "Brak aktywnych jobów" . PHP_EOL;
    exit(0);
}

foreach ($rows as $row) {
    echo sprintf(
        "%s · %s · %s · %d%%\n",
        $row['public_token'],
        $row['status'],
        $row['current_step'],
        (int) $row['progress_current']
    );
}
