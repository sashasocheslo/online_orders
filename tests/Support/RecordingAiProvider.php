<?php

namespace Tests\Support;

use App\Enums\AiProvider;
use App\Services\Contracts\AiProviderInterface;
use Throwable;

/**
 * Wraps a REAL provider adapter (no fake answers) and records the raw answer,
 * the error and the response time of the last call for the real-LLM report.
 */
final class RecordingAiProvider implements AiProviderInterface
{
    public ?string $lastRawAnswer = null;

    public ?string $lastError = null;

    public float $lastDurationMs = 0.0;

    public function __construct(
        private readonly AiProviderInterface $provider,
    ) {}

    public function provider(): AiProvider
    {
        return $this->provider->provider();
    }

    public function configured(): bool
    {
        return $this->provider->configured();
    }

    public function generate(string $systemPrompt, string $userPrompt, array $history = []): string
    {
        $this->lastRawAnswer = null;
        $this->lastError = null;
        $startedAt = hrtime(true);

        try {
            return $this->lastRawAnswer = $this->provider->generate($systemPrompt, $userPrompt, $history);
        } catch (Throwable $exception) {
            $this->lastError = $exception::class.': '.$exception->getMessage();

            throw $exception;
        } finally {
            $this->lastDurationMs = round((hrtime(true) - $startedAt) / 1_000_000, 1);
        }
    }
}
