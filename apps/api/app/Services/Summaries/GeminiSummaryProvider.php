<?php

namespace App\Services\Summaries;

use App\Contracts\SummaryProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GeminiSummaryProvider implements SummaryProvider
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    private const REFUSALS = ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'LANGUAGE', 'OTHER'];

    private const THINKING_LEVELS = ['MINIMAL', 'LOW', 'MEDIUM', 'HIGH'];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly int $maxOutputTokens,
        private readonly ?string $thinkingLevel = null,
        private readonly int $retryDelayMs = 800,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        if (preg_match('/^[a-z0-9][a-z0-9.\-]{1,62}$/', $this->model) !== 1) {
            throw new SummaryException('El modelo de Gemini configurado no es válido.', providerFault: true);
        }

        $response = $this->send($this->payload($instructions, $content));
        $this->assertSuccessful($response);

        $data = $response->json();
        if (! is_array($data)) {
            throw new SummaryException('El proveedor de IA devolvió una respuesta inválida.', transient: true, providerFault: true);
        }
        if (isset($data['promptFeedback']['blockReason'])) {
            throw new SummaryException('El proveedor de IA no quiso resumir este contenido.');
        }

        $candidate = $data['candidates'][0] ?? null;
        $finish = (string) ($candidate['finishReason'] ?? '');
        if (in_array($finish, self::REFUSALS, true)) {
            throw new SummaryException('El proveedor de IA no quiso resumir este contenido.');
        }

        $text = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        $text = trim($text);

        if ($finish === 'MAX_TOKENS') {
            throw new SummaryException('El proveedor de IA devolvió un resumen incompleto.');
        }
        if ($text === '') {
            throw new SummaryException('El proveedor de IA devolvió un resumen vacío.', transient: true);
        }

        $usage = $data['usageMetadata'] ?? [];

        return new SummaryResult(
            text: $text,
            model: is_string($data['modelVersion'] ?? null) && $data['modelVersion'] !== '' ? mb_substr($data['modelVersion'], 0, 80) : $this->model,
            inputTokens: (int) ($usage['promptTokenCount'] ?? 0),
            outputTokens: (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
        );
    }

    private function payload(string $instructions, string $content): array
    {
        $config = ['maxOutputTokens' => $this->maxOutputTokens];
        $level = strtoupper(trim((string) $this->thinkingLevel));
        if (in_array($level, self::THINKING_LEVELS, true)) {
            $config['thinkingConfig'] = ['thinkingLevel' => $level];
        }

        return [
            'systemInstruction' => ['parts' => [['text' => $instructions]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $content]]]],
            'generationConfig' => $config,
        ];
    }

    private function send(array $payload): Response
    {
        $url = sprintf(self::ENDPOINT, $this->model);

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey])
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(10)
                    ->timeout(120)
                    ->post($url, $payload);
            } catch (ConnectionException $e) {
                if ($attempt < 2) {
                    $this->pause();

                    continue;
                }

                throw new SummaryException('El proveedor de IA no respondió.', transient: true, previous: $e, providerFault: true);
            }

            if ($attempt < 2 && in_array($response->status(), [500, 502, 503, 504], true)) {
                $this->pause();

                continue;
            }

            return $response;
        }
    }

    private function assertSuccessful(Response $response): void
    {
        $status = $response->status();
        if ($status === 200) {
            return;
        }

        $error = $response->json('error');
        $code = is_array($error) ? (string) ($error['status'] ?? '') : '';
        $reasons = is_array($error) ? array_column(array_filter((array) ($error['details'] ?? []), 'is_array'), 'reason') : [];

        if ($status === 429) {
            throw new SummaryException('El proveedor de IA alcanzó su límite de uso.', transient: true, providerFault: true, rateLimited: true);
        }
        if ($status >= 500) {
            throw new SummaryException('El proveedor de IA no respondió.', transient: true, providerFault: true);
        }

        if (in_array($status, [401, 403, 404], true) || $code === 'FAILED_PRECONDITION' || in_array('API_KEY_INVALID', $reasons, true)) {
            report(new \RuntimeException("Gemini rechazó la configuración (HTTP {$status} {$code})."));

            throw new SummaryException('El proveedor de IA no está disponible.', providerFault: true);
        }

        throw new SummaryException('El proveedor de IA rechazó la petición.');
    }

    private function pause(): void
    {
        if ($this->retryDelayMs > 0) {
            usleep($this->retryDelayMs * 1000);
        }
    }
}
