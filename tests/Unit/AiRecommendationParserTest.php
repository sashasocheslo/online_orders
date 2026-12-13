<?php

use App\Exceptions\InvalidAiResponseException;
use App\Services\Ai\AiRecommendationParser;
use Tests\Fixtures\AiRecommendationFixture;

test('AI recommendation parser accepts only the expected JSON contract', function () {
    $result = (new AiRecommendationParser)->parse(
        AiRecommendationFixture::response('Рекомендую бургер.', [3, 2, 3]),
    );

    expect($result->message)->toBe('Рекомендую бургер.')
        ->and($result->productIds)->toBe([3, 2])
        ->and($result->invalidEntries)->toBe([]);
});

/*
 * One and the same answer ("Рекомендую бургер." + products 3 and 5)
 * written in the different ways real language models produce.
 */
test('AI recommendation parser gives the same result for differently written answers', function (string $payload) {
    $result = (new AiRecommendationParser)->parse($payload);

    expect($result->message)->toBe('Рекомендую бургер.')
        ->and($result->productIds)->toBe([3, 5])
        ->and($result->invalidEntries)->toBe([]);
})->with([
    'canonical JSON' => '{"message":"Рекомендую бургер.","product_ids":[3,5]}',
    'pretty printed with spaces' => "\n  {\n    \"message\" : \"  Рекомендую бургер.  \",\n    \"product_ids\" : [ 3, 5 ]\n  }\n",
    'json code fence' => "```json\n{\"message\":\"Рекомендую бургер.\",\"product_ids\":[3,5]}\n```",
    'plain code fence' => "```\n{\"message\":\"Рекомендую бургер.\",\"product_ids\":[3,5]}\n```",
    'one-line code fence' => '```json {"message":"Рекомендую бургер.","product_ids":[3,5]} ```',
    'text before JSON' => 'Ось що я знайшов: {"message":"Рекомендую бургер.","product_ids":[3,5]}',
    'text before and after JSON' => "Звісно!\n{\"message\":\"Рекомендую бургер.\",\"product_ids\":[3,5]}\nСмачного!",
    'text around a code fence' => "Ось відповідь:\n```json\n{\"message\":\"Рекомендую бургер.\",\"product_ids\":[3,5]}\n```\nЯкщо треба, уточніть.",
    'string IDs' => '{"message":"Рекомендую бургер.","product_ids":["3","5"]}',
    'mixed and float IDs' => '{"message":"Рекомендую бургер.","product_ids":[3,"5",5.0]}',
    'extra fields' => '{"message":"Рекомендую бургер.","product_ids":[3,5],"confidence":0.9,"debug":"x"}',
    'reversed key order' => '{"product_ids":[3,5],"message":"Рекомендую бургер."}',
    'camelCase product key' => '{"message":"Рекомендую бургер.","productIds":[3,5]}',
    'answer key instead of message' => '{"answer":"Рекомендую бургер.","product_ids":[3,5]}',
    'product objects with id' => '{"message":"Рекомендую бургер.","products":[{"id":3,"name":"Бургер"},{"id":"5"}]}',
    'wrapped in a result object' => '{"result":{"message":"Рекомендую бургер.","product_ids":[3,5]}}',
    'wrapped in a single-item array' => '[{"message":"Рекомендую бургер.","product_ids":[3,5]}]',
    'comma separated ID string' => '{"message":"Рекомендую бургер.","product_ids":"3, 5"}',
    'duplicate IDs' => '{"message":"Рекомендую бургер.","product_ids":[3,5,3,"5"]}',
    'UTF-8 BOM' => "\xEF\xBB\xBF".'{"message":"Рекомендую бургер.","product_ids":[3,5]}',
]);

/*
 * Raw answers copied from the real Gemini run without JSON schema
 * (storage/app/ai-real-test-results-unconstrained.json, 2026-11-25).
 * The old GeminiProvider joined answer parts with "\n", which put a raw
 * line break inside a word or even inside a key and broke the JSON.
 */
test('AI recommendation parser reads real Gemini answers with raw line breaks inside strings', function (
    string $payload,
    string $message,
    array $productIds,
) {
    $result = (new AiRecommendationParser)->parse($payload);

    expect($result->message)->toBe($message)
        ->and($result->productIds)->toBe($productIds);
})->with([
    'break inside a word' => [
        "{\"message\":\"Рекомендую легкі та свіжі стра\nви з нашого каталогу: овочевий салат та апельсиновий сік.\",\"product_ids\":[9,14]}",
        'Рекомендую легкі та свіжі страви з нашого каталогу: овочевий салат та апельсиновий сік.',
        [9, 14],
    ],
    'break inside a key' => [
        "{\"message\n\":\"Ось кілька смачних десертів до 100 грн із нашого меню.\",\"product_ids\":[16,17]}",
        'Ось кілька смачних десертів до 100 грн із нашого меню.',
        [16, 17],
    ],
]);

test('AI recommendation parser keeps only the first three product IDs', function () {
    // Previously rejected as a whole. The data is present, so the parser
    // now keeps the first three IDs that the interface can display.
    $result = (new AiRecommendationParser)->parse('{"message":"ok","product_ids":[1,2,3,4]}');

    expect($result->productIds)->toBe([1, 2, 3]);
});

test('AI recommendation parser reports unreadable product entries instead of failing', function () {
    $result = (new AiRecommendationParser)->parse(
        '{"message":"ok","product_ids":[3,"бургер",0,-2,{"name":"без id"}]}',
    );

    expect($result->productIds)->toBe([3])
        ->and($result->invalidEntries)->toBe(['бургер', '0', '-2', '{"name":"без id"}']);
});

test('AI recommendation parser accepts an empty product list and null as no products', function (string $payload) {
    $result = (new AiRecommendationParser)->parse($payload);

    expect($result->message)->toBe('Суші в цьому меню немає.')
        ->and($result->productIds)->toBe([]);
})->with([
    'empty list' => '{"message":"Суші в цьому меню немає.","product_ids":[]}',
    'null' => '{"message":"Суші в цьому меню немає.","product_ids":null}',
]);

test('AI recommendation parser shortens a too long explanation', function () {
    $result = (new AiRecommendationParser)->parse(json_encode([
        'message' => str_repeat('а', 800),
        'product_ids' => [],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    expect(mb_strlen($result->message))->toBe(500)
        ->and($result->message)->toEndWith('…');
});

/*
 * These answers really lack the required data, so they are still rejected
 * and the assistant uses its local fallback.
 *
 * Removed from this list because they are now handled (see the tests above):
 * - "markdown fenced JSON": the JSON inside the code fence is read;
 * - "unexpected property": extra fields are ignored and never reach the user;
 * - "string product ID": "1" is converted to 1;
 * - "too many product IDs": only the first three are kept.
 */
test('AI recommendation parser rejects malformed or unsafe payloads', function (string $payload) {
    expect(fn () => (new AiRecommendationParser)->parse($payload))
        ->toThrow(InvalidAiResponseException::class);
})->with([
    'plain text' => AiRecommendationFixture::malformedResponse(),
    'empty answer' => '   ',
    'missing product IDs' => '{"message":"ok"}',
    'missing message' => '{"product_ids":[1,2]}',
    'empty message' => '{"message":"","product_ids":[]}',
    'non-string message' => '{"message":["ok"],"product_ids":[1]}',
    'list of numbers only' => '[1, 2, 3]',
    'truncated JSON' => '{"message":"Рекомендую бург',
    'text with braces but no JSON' => 'Рекомендую {бургер} та {картоплю}',
]);
