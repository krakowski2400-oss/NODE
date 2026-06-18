<?php
declare(strict_types=1);

final class OpenAiImageClient
{
    private const API_BASE = 'https://api.openai.com/v1';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $quality = 'low',
        private readonly string $outputFormat = 'png'
    ) {
        if ($this->apiKey === '') {
            throw new RuntimeException('Brak OPENAI_API_KEY.');
        }
    }

    public function generateFromPrompt(string $prompt, string $size, ?string $quality = null): string
    {
        $response = $this->requestJson('/images/generations', [
            'model' => $this->model,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality ?: $this->quality,
            'output_format' => $this->outputFormat,
        ]);

        return $this->decodeImageResponse($response);
    }

    public function editFromReference(string $prompt, string $imagePath, string $size, ?string $quality = null): string
    {
        return $this->editFromReferences($prompt, [$imagePath], $size, $quality);
    }

    public function editFromReferences(string $prompt, array $imagePaths, string $size, ?string $quality = null): string
    {
        if (count($imagePaths) === 0) {
            throw new RuntimeException('Brak obrazów referencyjnych.');
        }

        $imageFields = [];
        foreach (array_values($imagePaths) as $index => $imagePath) {
            if (!is_file($imagePath)) {
                throw new RuntimeException('Nie znaleziono obrazu referencyjnego.');
            }

            $imageFields['image[' . $index . ']'] = new CURLFile(
                $imagePath,
                mime_content_type($imagePath) ?: 'image/png',
                basename($imagePath)
            );
        }

        $response = $this->requestMultipart('/images/edits', array_merge([
            'model' => $this->model,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality ?: $this->quality,
            'output_format' => $this->outputFormat,
        ], $imageFields));

        return $this->decodeImageResponse($response);
    }

    private function requestJson(string $path, array $payload): array
    {
        $ch = curl_init(self::API_BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT => 180,
        ]);

        return $this->execute($ch);
    }

    private function requestMultipart(string $path, array $fields): array
    {
        $ch = curl_init(self::API_BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_TIMEOUT => 240,
        ]);

        return $this->execute($ch);
    }

    private function execute(CurlHandle $ch): array
    {
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Błąd połączenia z OpenAI: ' . $error);
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('OpenAI zwróciło nieprawidłową odpowiedź.');
        }

        if ($status < 200 || $status >= 300) {
            $message = $data['error']['message'] ?? ('OpenAI HTTP ' . $status);
            throw new RuntimeException((string) $message);
        }

        return $data;
    }

    private function decodeImageResponse(array $response): string
    {
        $base64 = $response['data'][0]['b64_json'] ?? null;
        if (!is_string($base64) || $base64 === '') {
            throw new RuntimeException('OpenAI nie zwróciło obrazu w b64_json.');
        }

        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw new RuntimeException('Nie udało się zdekodować obrazu OpenAI.');
        }

        return $bytes;
    }
}
