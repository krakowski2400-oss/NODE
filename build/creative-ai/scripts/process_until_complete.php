<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '_bootstrap.php';

$token = $argv[1] ?? '';
$maxRuns = (int) ($argv[2] ?? 10);

if (!preg_match('/^job_[A-Za-z0-9_\-]+$/', $token)) {
    fwrite(STDERR, "Użycie: php app/scripts/process_until_complete.php <job_token> [max_runs]\n");
    exit(1);
}

$pdo = db();

for ($i = 1; $i <= $maxRuns; $i++) {
    passthru('php ' . escapeshellarg(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_jobs.php') . ' 20');

    $stmt = $pdo->prepare('SELECT status, current_step, progress_current FROM jobs WHERE public_token = :token LIMIT 1');
    $stmt->execute(['token' => $token]);
    $job = $stmt->fetch();

    if (!$job) {
        fwrite(STDERR, "Nie znaleziono joba: {$token}\n");
        exit(1);
    }

    echo sprintf(
        "[%d/%d] %s · %s · %d%%\n",
        $i,
        $maxRuns,
        $job['status'],
        $job['current_step'],
        (int) $job['progress_current']
    );

    if (in_array($job['status'], ['complete', 'failed', 'cancelled'], true)) {
        exit($job['status'] === 'complete' ? 0 : 1);
    }
}

fwrite(STDERR, "Job nie zakończył się w limicie uruchomień.\n");
exit(1);
