<?php
declare(strict_types=1);

$config = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ai.php';

echo 'Provider: ' . ($config['provider'] ?? 'mock') . PHP_EOL;
echo 'Model obrazu: ' . ($config['image_model'] ?? 'brak') . PHP_EOL;
echo 'Model tekstowy: ' . ($config['text_model'] ?? 'brak') . PHP_EOL;
echo 'Prompt enhancer: ' . (($config['openai_use_prompt_enhancer'] ?? true) ? 'tak' : 'nie') . PHP_EOL;
echo 'Jakość obrazu: ' . ($config['image_quality'] ?? 'brak') . PHP_EOL;
$imageLimit = (int) ($config['openai_max_images_per_job'] ?? 0);
echo 'Limit obrazów OpenAI/job: ' . ($imageLimit > 0 ? (string) $imageLimit : 'bez limitu') . PHP_EOL;
echo 'Użycie obrazu referencyjnego: ' . (($config['openai_use_reference_image'] ?? true) ? 'tak' : 'nie') . PHP_EOL;
echo 'Klucz OpenAI: ' . (((string) ($config['openai_api_key'] ?? '')) !== '' ? 'ustawiony' : 'brak') . PHP_EOL;

if (($config['provider'] ?? 'mock') === 'openai' && (string) ($config['openai_api_key'] ?? '') === '') {
    fwrite(STDERR, 'Provider openai wymaga OPENAI_API_KEY.' . PHP_EOL);
    exit(1);
}

echo 'Konfiguracja AI wygląda poprawnie.' . PHP_EOL;
