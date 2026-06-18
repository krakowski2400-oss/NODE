<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '_bootstrap.php';

$baseUrl = rtrim((string) ($argv[1] ?? 'http://127.0.0.1:8001'), '/');
$feedUrl = (string) ($argv[2] ?? 'http://127.0.0.1:8017/test-feed-local-image.xml');
$count = max(1, min(8, (int) ($argv[3] ?? 3)));
$maxWorkerRuns = max(5, (int) ($argv[4] ?? 10));

$preview = api_post_form($baseUrl . '/api/xml/preview', [
    'xml_url' => $feedUrl,
]);

$feedToken = (string) ($preview['feed_token'] ?? '');
$products = $preview['products'] ?? [];
if ($feedToken === '' || !is_array($products) || count($products) === 0) {
    fwrite(STDERR, "Nie udało się przygotować feedu XML do testu.\n");
    exit(1);
}

$selectedId = (string) $products[0]['item_id'];
$tokens = [];

for ($i = 1; $i <= $count; $i++) {
    $payload = [
        'source' => 'xml',
        'feedToken' => $feedToken,
        'selectedProductIds' => [$selectedId],
        'products' => [],
        'creativeBrief' => [
            'campaignGoal' => 'ctr',
            'goalInstruction' => 'Test równoległej kolejki XML',
            'placement' => 'meta_feed',
            'placementLabel' => 'Meta Feed',
            'aspectRatio' => '1:1',
            'visualStyle' => 'premium',
            'scenePreset' => 'studio',
            'variantCount' => 1,
            'resolution' => '1K',
            'headline' => 'Test równoległy ' . $i,
            'benefit' => 'Automatyczne przetwarzanie',
            'cta' => 'Sprawdź teraz',
            'offer' => '',
            'consistentSeries' => true,
            'preservePackaging' => true,
            'customInstructions' => 'Test UTF-8 i kolejki.',
        ],
    ];

    $start = api_post_json($baseUrl . '/api/jobs/start', $payload);
    $tokens[] = (string) $start['job_token'];
}

echo 'Utworzone joby: ' . implode(', ', $tokens) . PHP_EOL;

for ($run = 1; $run <= $maxWorkerRuns; $run++) {
    passthru('php ' . escapeshellarg(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_jobs.php') . ' 20');

    $statuses = array_map(static fn (string $token): array => api_get($baseUrl . '/api/jobs/status?token=' . rawurlencode($token)), $tokens);
    $summary = array_map(static fn (array $status): string => $status['job_token'] . '=' . $status['status'] . '/' . $status['current_step'], $statuses);
    echo '[' . $run . '/' . $maxWorkerRuns . '] ' . implode(' | ', $summary) . PHP_EOL;

    $done = array_filter($statuses, static fn (array $status): bool => in_array($status['status'], ['complete', 'failed', 'cancelled'], true));
    if (count($done) === count($tokens)) {
        print_summary($statuses);
        exit(count(array_filter($statuses, static fn (array $status): bool => $status['status'] !== 'complete')) === 0 ? 0 : 1);
    }
}

fwrite(STDERR, "Nie wszystkie joby zakończyły się w limicie uruchomień workera.\n");
exit(1);

function api_post_form(string $url, array $fields): array
{
    return api_request($url, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fields,
    ]);
}

function api_post_json(string $url, array $payload): array
{
    return api_request($url, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

function api_get(string $url): array
{
    return api_request($url, []);
}

function api_request(string $url, array $options): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'ProductCreativeGeneratorParallelTest/0.1',
    ] + $options);

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('Błąd API ' . $status . ': ' . ($error !== '' ? $error : (string) $body));
    }

    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException('API zwróciło nieprawidłowy JSON.');
    }

    return $data;
}

function print_summary(array $statuses): void
{
    echo PHP_EOL . 'Podsumowanie:' . PHP_EOL;

    foreach ($statuses as $status) {
        $outputs = array_values(array_filter($status['files'] ?? [], static fn (array $file): bool => $file['type'] === 'output'));
        $inputs = array_values(array_filter($status['files'] ?? [], static fn (array $file): bool => $file['type'] === 'input'));
        echo sprintf(
            "- %s: %s, wejścia: %d, wyniki: %d, ZIP: %s\n",
            $status['job_token'],
            $status['status'],
            count($inputs),
            count($outputs),
            $status['download_url'] ?: 'brak'
        );
    }
}
