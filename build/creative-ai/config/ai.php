<?php
declare(strict_types=1);

$config = [
    'provider' => 'mock',
    'openai_api_key' => getenv('OPENAI_API_KEY') ?: '',
    'text_model' => 'gpt-5-mini',
    'image_model' => 'gpt-image-2',
    'image_quality' => 'low',
    'output_format' => 'png',
    'openai_use_prompt_enhancer' => true,
    'prompt_enhancer_max_output_tokens' => 900,
    'prompt_enhancer_max_chars' => 2000,
    'openai_max_images_per_job' => 0,
    'openai_use_reference_image' => true,
    'mock_output_format' => 'svg',
];

$localConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'ai.local.php';
if (is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (is_array($localConfig)) {
        $config = array_replace($config, $localConfig);
    }
}

$referenceOverride = getenv('OPENAI_USE_REFERENCE_IMAGE');
if ($referenceOverride !== false && $referenceOverride !== '') {
    $config['openai_use_reference_image'] = filter_var($referenceOverride, FILTER_VALIDATE_BOOLEAN);
}

return $config;
