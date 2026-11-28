<?php

namespace App\Services\Summaries;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Contracts\SummaryProvider;

class AnthropicSummaryProvider implements SummaryProvider
{
    private ?Client $client = null;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $effort,
        private readonly int $maxOutputTokens,
    ) {}

    public function name(): string
    {
        return 'anthropic';
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        try {
            $message = $this->client()->messages->create(
                model: $this->model,
                maxTokens: $this->maxOutputTokens,
                system: $instructions,
                outputConfig: ['effort' => $this->effort],
                messages: [
                    ['role' => 'user', 'content' => $content],
                ],
                requestOptions: ['timeout' => 120.0, 'maxRetries' => 2],
            );
        } catch (RateLimitException $e) {
            throw new SummaryException('El proveedor de IA alcanzó su límite de uso.', transient: true, previous: $e, providerFault: true, rateLimited: true);
        } catch (InternalServerException|APIConnectionException $e) {
            throw new SummaryException('El proveedor de IA no respondió.', transient: true, previous: $e, providerFault: true);
        } catch (AuthenticationException|PermissionDeniedException|NotFoundException $e) {
            report(new \RuntimeException('Anthropic rechazó la configuración ('.class_basename($e).').'));

            throw new SummaryException('El proveedor de IA no está disponible.', previous: $e, providerFault: true);
        } catch (APIStatusException $e) {
            throw new SummaryException('El proveedor de IA rechazó la petición.', previous: $e);
        }

        if ($message->stopReason === 'refusal') {
            throw new SummaryException('El proveedor de IA no quiso resumir este contenido.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $text = trim($text);
        if ($text === '') {
            throw new SummaryException('El proveedor de IA devolvió un resumen vacío.', transient: true);
        }

        return new SummaryResult(
            text: $text,
            model: (string) $message->model,
            inputTokens: (int) $message->usage->inputTokens,
            outputTokens: (int) $message->usage->outputTokens,
        );
    }

    private function client(): Client
    {
        return $this->client ??= new Client(apiKey: $this->apiKey);
    }
}
