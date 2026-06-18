<?php
declare(strict_types=1);

return [
    'provider' => 'openai',
    'openai_api_key' => 'TU_WKLEJ_KLUCZ_OPENAI',
    'text_model' => 'gpt-5-mini',
    'image_model' => 'gpt-image-2',
    'image_quality' => 'medium',
    'output_format' => 'png',
    'openai_use_prompt_enhancer' => true,
    'prompt_enhancer_max_output_tokens' => 900,
    'prompt_enhancer_max_chars' => 2000,
    'openai_max_images_per_job' => 0,
    'openai_use_reference_image' => true,
];
