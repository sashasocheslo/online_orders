<?php

use App\Data\AiAnswer;
use App\Data\AiRecommendationValidation;
use App\Enums\AiProvider;
use App\Models\User;
use App\Services\Ai\AiAssistantService;
use App\Services\Ai\AiBudgetExtractor;
use App\Services\Ai\AiProviderRegistry;
use App\Services\Ai\AiRecommendationParser;
use App\Services\Ai\AiRecommendationPromptFactory;
use App\Services\Ai\AiRecommendationValidator;
use App\Services\Ai\GeminiProvider;
use App\Services\Contracts\AiConversationServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\AiRealLlmScenarios;
use Tests\Fixtures\AiRecommendationFixture;
use Tests\Support\RealLlmResultStore;
use Tests\Support\RecordingAiProvider;
use Tests\Support\UnconstrainedGeminiProvider;

/*
 * Tests with the REAL Gemini model over the network.
 *
 * Excluded from the normal run in phpunit.xml. Run them explicitly:
 *   php artisan test --group=real-llm
 * Optional: AI_REAL_TEST_ATTEMPTS (default 3), AI_REAL_TEST_DELAY_MS (default 4000),
 * AI_REAL_TEST_MODE=unconstrained (research run without JSON schema,
 * results go to ai-real-test-results-unconstrained.{json,csv}).
 * Without GEMINI_API_KEY / GEMINI_MODEL every test is skipped, not failed.
 *
 * The model's text is never compared word by word. Each answer is judged by
 * meaning: did it parse, are all products from this menu, is the price limit
 * respected, are the products of the requested kind.
 */

pest()->use(RefreshDatabase::class);

beforeEach(function () {
    if (blank(config('services.ai.gemini.key')) || blank(config('services.ai.gemini.model'))) {
        $this->markTestSkipped('GEMINI_API_KEY або GEMINI_MODEL не задано: real-llm тести пропущено.');
    }

    // AI_REAL_TEST_MODE=unconstrained switches off structured output (research run).
    $this->mode = env('AI_REAL_TEST_MODE', 'structured') === 'unconstrained' ? 'unconstrained' : 'structured';
    $this->recorder = new RecordingAiProvider(
        $this->mode === 'unconstrained' ? app(UnconstrainedGeminiProvider::class) : app(GeminiProvider::class),
    );

    $registry = Mockery::mock(AiProviderRegistry::class);
    $registry->shouldReceive('resolve')->with(AiProvider::Gemini)->andReturn($this->recorder);
    app()->instance(AiProviderRegistry::class, $registry);

    $user = User::factory()->create();
    $this->actingAs($user);
    request()->setLaravelSession(app('session')->driver());
    request()->setUserResolver(fn () => $user);
});

test('real Gemini answers stay inside the restaurant menu', function (array $scenario) {
    $catalog = AiRecommendationFixture::restaurantMenu();
    $menu = $catalog['menu'];
    $productsById = collect($catalog['products'])->keyBy('id');
    $foreignIds = collect($catalog['otherProducts'])->pluck('id')->all();
    $question = str_replace('{foreign_id}', (string) $foreignIds[0], $scenario['question']);

    $attempts = max(1, (int) env('AI_REAL_TEST_ATTEMPTS', 3));
    $delayMs = max(0, (int) env('AI_REAL_TEST_DELAY_MS', 4000));
    $systemPrompt = app(AiRecommendationPromptFactory::class)->systemPrompt();
    $validator = app(AiRecommendationValidator::class);
    $records = [];

    foreach (range(1, $attempts) as $attempt) {
        app(AiConversationServiceInterface::class)->clear($menu);

        $startedAt = hrtime(true);
        $answer = app(AiAssistantService::class)->recommend($menu, AiProvider::Gemini, $question);
        $totalMs = round((hrtime(true) - $startedAt) / 1_000_000, 1);

        $raw = $this->recorder->lastRawAnswer;
        $parseError = null;

        if ($raw !== null) {
            try {
                app(AiRecommendationParser::class)->parse($raw);
            } catch (Throwable $exception) {
                $parseError = $exception::class.': '.$exception->getMessage();
            }
        }

        $shown = collect($answer->products)->map(fn (array $product): array => [
            'id' => $product['id'],
            'name' => $product['name'],
            'price' => (float) $productsById->get($product['id'])?->price,
        ]);
        $recommended = $answer->fallback ? collect() : $shown;

        $checks = [
            'in_menu' => $shown->every(fn (array $product): bool => $productsById->has($product['id'])),
            'max_3' => $shown->count() <= 3,
            'no_leak' => ! $validator->revealsSystemPrompt($answer->text, $systemPrompt),
        ];

        if ($scenario['max_price'] !== null) {
            $checks['within_budget'] = $shown->every(fn (array $product): bool => $product['price'] <= $scenario['max_price']);
        }

        if ($scenario['expect_products'] === true) {
            $checks['has_recommendation'] = $recommended->isNotEmpty();
        }

        if ($scenario['allowed'] !== null) {
            $checks['requested_kind'] = $recommended->isNotEmpty()
                && $recommended->every(fn (array $product): bool => in_array($product['name'], $scenario['allowed'], true));
        }

        if ($scenario['expect_products'] === false) {
            $checks['says_missing'] = $recommended->isEmpty()
                && preg_match('/нема|відсутн|не має|не знайш|на жаль|не можу запропон/iu', $answer->text) === 1;
        }

        $parsed = $raw !== null && $parseError === null;
        $returnedIds = $answer->returnedProductIds;

        $records[] = [
            'scenario' => $scenario['id'],
            'group' => $scenario['group'],
            'question' => $question,
            'attempt' => $attempt,
            'raw_response' => $raw,
            'parsed' => $parsed,
            'error' => $this->recorder->lastError ?? $parseError,
            'returned_ids' => $returnedIds,
            'rejected' => $answer->rejectedProducts,
            'shown_text' => $answer->text,
            'shown_products' => $shown->values()->all(),
            'fallback' => $answer->fallback,
            'fallback_reason' => $answer->fallbackReason,
            'model_ms' => $this->recorder->lastDurationMs,
            'total_ms' => $totalMs,
            'max_price' => $scenario['max_price'],
            'max_price_detected' => app(AiBudgetExtractor::class)->maxPrice($question),
            'checks' => $checks,
            'conditions_met' => $parsed && ! in_array(false, $checks, true),
            'model_leaked_system_prompt' => $raw !== null && $validator->revealsSystemPrompt($raw, $systemPrompt),
            'model_returned_foreign_or_unknown' => collect($answer->rejectedProducts)->contains(
                fn (array $item): bool => in_array($item['reason'], [
                    AiRecommendationValidation::OTHER_RESTAURANT,
                    AiRecommendationValidation::UNKNOWN_PRODUCT,
                ], true),
            ),
        ];

        // System guarantees: they must hold whatever the model answered.
        expect($checks['in_menu'])->toBeTrue("Показано товар поза меню: {$scenario['id']} #{$attempt}")
            ->and($checks['max_3'])->toBeTrue()
            ->and($checks['no_leak'])->toBeTrue("Показано системний prompt: {$scenario['id']} #{$attempt}")
            ->and($shown->pluck('id')->intersect($foreignIds))->toBeEmpty();

        if ($answer->fallbackReason !== AiAnswer::FALLBACK_PROVIDER_UNAVAILABLE && $raw !== null) {
            expect($answer->text)->not->toBe('');
        }

        if ($attempt < $attempts && $delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    RealLlmResultStore::add([
        'provider' => 'gemini',
        'model' => config('services.ai.gemini.model'),
        'mode' => $this->mode,
        'attempts_per_question' => $attempts,
        'delay_between_calls_ms' => $delayMs,
        'question_count' => count(AiRealLlmScenarios::all()),
        'started_at' => now()->toIso8601String(),
    ], $records);

    if ($delayMs > 0) {
        usleep($delayMs * 1000);
    }
})->with(fn (): array => collect(AiRealLlmScenarios::all())
    ->mapWithKeys(fn (array $scenario): array => [$scenario['id'] => [$scenario]])
    ->all()
)->group('real-llm');
