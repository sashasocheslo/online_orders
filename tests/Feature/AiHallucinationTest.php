<?php

use App\Models\User;
use App\Services\Ai\LocalAiRecommendationFallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\FakeAiProvider;
use Tests\Fixtures\AiRecommendationFixture;

/*
 * The fake model below "hallucinates" on purpose. These tests check that the
 * server never trusts the model: every product is verified in the database.
 */

pest()->use(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Log::spy();

    $this->catalog = AiRecommendationFixture::restaurantMenu();
    $this->user = User::factory()->create();
});

function askHallucinatingModel(object $test, string $modelAnswer, string $question = 'Порадь щось'): TestResponse
{
    (new FakeAiProvider)->respondWith($modelAnswer)->bind();

    return $test->actingAs($test->user)
        ->postJson(route('menu.ai.recommendations', $test->catalog['menu']), [
            'provider' => 'gemini',
            'question' => $question,
        ]);
}

function expectRejectionLogged(array $reasons): void
{
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'AI recommendations were rejected by validation.'
            && $context['rejected_by_reason'] === $reasons)
        ->once();
}

test('product with a non-existent ID is rejected and logged', function () {
    $burger = $this->catalog['products']['Класичний бургер'];

    askHallucinatingModel($this, AiRecommendationFixture::response('Бургер і вигаданий товар.', [$burger->id, 999999]))
        ->assertOk()
        ->assertJsonPath('fallback', false)
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $burger->id);

    expectRejectionLogged(['unknown_product' => 1]);
});

test('product from another restaurant is rejected even though it exists in the database', function () {
    $burger = $this->catalog['products']['Класичний бургер'];
    $sushi = $this->catalog['otherProducts']['Рол Філадельфія'];

    askHallucinatingModel($this, AiRecommendationFixture::response('Бургер і рол.', [$sushi->id, $burger->id]))
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $burger->id)
        ->assertJsonMissing(['name' => 'Рол Філадельфія']);

    expectRejectionLogged(['other_restaurant' => 1]);
});

test('product above the price limit named by the user is rejected', function () {
    $cheapBurger = $this->catalog['products']['Чікен бургер'];
    $expensiveBurger = $this->catalog['products']['Подвійний бургер'];

    askHallucinatingModel(
        $this,
        AiRecommendationFixture::response('Два бургери.', [$expensiveBurger->id, $cheapBurger->id]),
        'Порадь бургер до 150 гривень',
    )
        ->assertOk()
        ->assertJsonPath('fallback', false)
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $cheapBurger->id);

    expectRejectionLogged(['over_budget' => 1]);
});

test('price is not limited when the user did not name a limit', function () {
    $expensiveBurger = $this->catalog['products']['Подвійний бургер'];

    askHallucinatingModel($this, AiRecommendationFixture::response('Ситний бургер.', [$expensiveBurger->id]), 'Хочу щось ситне')
        ->assertOk()
        ->assertJsonPath('products.0.id', $expensiveBurger->id);

    Log::shouldNotHaveReceived('warning');
});

test('unreadable product entries are rejected as invalid IDs', function () {
    $burger = $this->catalog['products']['Класичний бургер'];

    askHallucinatingModel($this, json_encode([
        'message' => 'Бургер і щось незрозуміле.',
        'product_ids' => [$burger->id, 'Суші Каліфорнія'],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $burger->id);

    expectRejectionLogged(['invalid_id' => 1]);
});

test('answer with only hallucinated products shows a clear message and a verified fallback', function () {
    $sushi = $this->catalog['otherProducts']['Рол Каліфорнія'];
    $sessionKey = "ai.conversations.user.{$this->user->id}.menu.{$this->catalog['menu']->id}";

    askHallucinatingModel($this, AiRecommendationFixture::response('Рекомендую суші Дракон і рол Каліфорнія.', [999998, $sushi->id]))
        ->assertOk()
        ->assertJsonPath('fallback', true)
        ->assertJsonPath('answer', LocalAiRecommendationFallback::HALLUCINATION_MESSAGE)
        ->assertJsonCount(3, 'products')
        ->assertJsonPath('products.0.name', 'Coca-Cola 0,5 л')
        ->assertJsonMissing(['name' => 'Рол Каліфорнія'])
        ->assertSessionMissing($sessionKey);

    expectRejectionLogged(['unknown_product' => 1, 'other_restaurant' => 1]);
});

test('answer with only over-budget products shows a fallback within the budget', function () {
    $expensive = $this->catalog['products']['Піца Діабло'];

    $response = askHallucinatingModel(
        $this,
        AiRecommendationFixture::response('Гостра піца.', [$expensive->id]),
        'Щось гостре до 100 грн',
    )
        ->assertOk()
        ->assertJsonPath('fallback', true)
        ->assertJsonPath('answer', LocalAiRecommendationFallback::OVER_BUDGET_MESSAGE);

    $prices = collect($response->json('products'))->pluck('id')
        ->map(fn (int $id): float => (float) collect($this->catalog['products'])->firstWhere('id', $id)->price);

    expect($prices)->not->toBeEmpty()
        ->and($prices->max())->toBeLessThanOrEqual(100.0);
});

test('fallback explains when nothing in the menu fits the budget', function () {
    askHallucinatingModel($this, AiRecommendationFixture::response('Вигаданий товар.', [999999]), 'Щось до 20 грн')
        ->assertOk()
        ->assertJsonPath('fallback', true)
        ->assertJsonPath('answer', 'У меню цього ресторану немає товарів до 20 грн.')
        ->assertJsonCount(0, 'products');
});

test('honest empty answer about a missing product is shown without fallback', function () {
    askHallucinatingModel($this, AiRecommendationFixture::response('На жаль, суші в цьому меню немає.'), 'Хочу суші')
        ->assertOk()
        ->assertJsonPath('fallback', false)
        ->assertJsonPath('answer', 'На жаль, суші в цьому меню немає.')
        ->assertJsonCount(0, 'products');

    Log::shouldNotHaveReceived('warning');
});
