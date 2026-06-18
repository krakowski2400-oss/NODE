<?php
declare(strict_types=1);

final class OpenAiTextClient
{
    private const API_BASE = 'https://api.openai.com/v1';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model
    ) {
        if ($this->apiKey === '') {
            throw new RuntimeException('Brak OPENAI_API_KEY.');
        }
    }

    public function enhanceImagePrompt(string $instructions, string $input, int $maxOutputTokens): string
    {
        $response = $this->requestJson('/responses', [
            'model' => $this->model,
            'instructions' => $instructions,
            'input' => $input,
            'max_output_tokens' => $maxOutputTokens,
        ]);

        $prompt = $this->extractOutputText($response);
        if ($prompt === '') {
            throw new RuntimeException('Prompt enhancer nie zwrócił treści promptu.');
        }

        return $prompt;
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
            CURLOPT_TIMEOUT => 90,
        ]);

        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Błąd połączenia z OpenAI prompt enhancer: ' . $error);
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('OpenAI prompt enhancer zwrócił nieprawidłową odpowiedź.');
        }

        if ($status < 200 || $status >= 300) {
            $message = $data['error']['message'] ?? ('OpenAI prompt enhancer HTTP ' . $status);
            throw new RuntimeException((string) $message);
        }

        return $data;
    }

    private function extractOutputText(array $response): string
    {
        if (isset($response['output_text']) && is_string($response['output_text'])) {
            return trim($response['output_text']);
        }

        $parts = [];
        foreach (($response['output'] ?? []) as $outputItem) {
            if (!is_array($outputItem)) {
                continue;
            }

            foreach (($outputItem['content'] ?? []) as $contentItem) {
                if (!is_array($contentItem)) {
                    continue;
                }

                $text = $this->extractTextValue($contentItem['text'] ?? null);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    private function extractTextValue(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_array($value)) {
            foreach (['value', 'text', 'content'] as $key) {
                if (isset($value[$key])) {
                    $text = $this->extractTextValue($value[$key]);
                    if ($text !== '') {
                        return $text;
                    }
                }
            }
        }

        return '';
    }
}
