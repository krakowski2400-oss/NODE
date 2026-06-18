<?php
declare(strict_types=1);

$baseUrl = rtrim((string) ($argv[1] ?? 'http://127.0.0.1:8001'), '/');
$tmpDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp';
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}

$validPng = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'test-product.png';
$fakePng = $tmpDir . DIRECTORY_SEPARATOR . 'fake-image.png';
$largePng = $tmpDir . DIRECTORY_SEPARATOR . 'large-image.png';

file_put_contents($fakePng, "To nie jest prawdziwy obraz PNG.\n");
file_put_contents($largePng, str_repeat('0', 13 * 1024 * 1024));

$cases = [
    [
        'name' => 'poprawny PNG',
        'path' => $validPng,
        'mime' => 'image/png',
        'expect_success' => true,
    ],
    [
        'name' => 'tekst podszyty pod PNG',
        'path' => $fakePng,
        'mime' => 'image/png',
        'expect_success' => false,
    ],
    [
        'name' => 'za duży plik',
        'path' => $largePng,
        'mime' => 'image/png',
        'expect_success' => false,
    ],
    [
        'name' => 'za dużo plików produktu',
        'path' => $validPng,
        'mime' => 'image/png',
        'file_count' => 5,
        'expect_success' => false,
    ],
];

$failed = 0;
foreach ($cases as $index => $case) {
    $response = start_manual_job($baseUrl, (string) $case['path'], (string) $case['mime'], $index + 1, (int) ($case['file_count'] ?? 1));
    $ok = ($response['status_code'] >= 200 && $response['status_code'] < 300) === (bool) $case['expect_success'];

    echo sprintf(
        "- %s: HTTP %d, oczekiwano %s, wynik %s\n",
        $case['name'],
        $response['status_code'],
        $case['expect_success'] ? 'sukcesu' : 'błędu',
        $ok ? 'OK' : 'BŁĄD'
    );

    if (!$ok) {
        echo '  Odpowiedź: ' . $response['body'] . PHP_EOL;
        $failed++;
    }
}

exit($failed === 0 ? 0 : 1);

function start_manual_job(string $baseUrl, string $filePath, string $mimeType, int $index, int $fileCount): array
{
    $files = [];
    $postFields = [
        'payload_json' => '',
    ];

    for ($fileIndex = 0; $fileIndex < $fileCount; $fileIndex++) {
        $field = 'product_0_file_' . $fileIndex;
        $files[] = [
            'field' => $field,
            'name' => basename($filePath),
            'size' => filesize($filePath) ?: 0,
            'type' => $mimeType,
        ];
        $postFields[$field] = new CURLFile($filePath, $mimeType, basename($filePath));
    }

    $payload = [
        'source' => 'manual',
        'creativeBrief' => [
            'campaignGoal' => 'ctr',
            'goalInstruction' => 'Test walidacji uploadu',
            'placement' => 'meta_feed',
            'placementLabel' => 'Meta Feed',
            'aspectRatio' => '1:1',
            'visualStyle' => 'premium',
            'scenePreset' => 'studio',
            'variantCount' => 1,
            'resolution' => '1K',
            'headline' => 'Test uploadu',
            'benefit' => 'Bezpieczne pliki',
            'cta' => 'Sprawdź teraz',
            'offer' => '',
            'consistentSeries' => true,
            'preservePackaging' => true,
            'customInstructions' => 'Test UTF-8.',
        ],
        'products' => [[
            'id' => 'upload_test_' . $index,
            'name' => 'Produkt upload test ' . $index,
            'files' => $files,
        ]],
    ];

    $postFields['payload_json'] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ch = curl_init($baseUrl . '/api/jobs/start');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => $postFields,
    ]);

    $body = curl_exec($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'status_code' => $statusCode,
        'body' => $body === false ? $error : (string) $body,
    ];
}
