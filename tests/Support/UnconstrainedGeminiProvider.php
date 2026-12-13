<?php

namespace Tests\Support;

use App\Services\Ai\GeminiProvider;

/**
 * Research-only variant of the real Gemini adapter WITHOUT structured output
 * (no responseMimeType / responseJsonSchema). The model still gets the same
 * system prompt asking for JSON, but is free to format the answer itself.
 * Used to observe real format deviations for the parser.
 */
final class UnconstrainedGeminiProvider extends GeminiProvider
{
    protected function generationConfig(): array
    {
        return [
            'maxOutputTokens' => 1000,
            'temperature' => 0.2,
        ];
    }
}
