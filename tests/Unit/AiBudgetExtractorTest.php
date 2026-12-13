<?php

use App\Services\Ai\AiBudgetExtractor;
use App\Services\Ai\AiPersonalDataRedactor;

test('budget extractor finds an explicit price limit', function (string $question, float $expected) {
    expect((new AiBudgetExtractor)->maxPrice($question))->toBe($expected);
})->with([
    'до N гривень' => ['Щось гостре до 300 гривень', 300.0],
    'до N грн' => ['Порадь бургер до 150 грн', 150.0],
    'до N without currency' => ['Напій до 50', 50.0],
    'до N₴ attached' => ['Десерт до 99₴', 99.0],
    'не дорожче за' => ['Салат не дорожче за 120 грн', 120.0],
    'дешевше ніж' => ['Щось дешевше ніж 80 грн', 80.0],
    'в межах' => ['Обід в межах 250 гривень', 250.0],
    'Russian' => ['Посоветуй что-нибудь острое до 200 гривен', 200.0],
    'Russian не дороже' => ['Что-то не дороже 180 грн', 180.0],
    'English under' => ['Recommend a cheap drink under 60 UAH', 60.0],
    'English up to' => ['Something spicy up to 300', 300.0],
    'decimal with comma' => ['Кава до 49,50 грн', 49.5],
    'typo in the request' => ['хочу дисерт до 100 грн', 100.0],
]);

test('budget extractor does not invent a limit', function (string $question) {
    expect((new AiBudgetExtractor)->maxPrice($question))->toBeNull();
})->with([
    'no number' => ['Хочу щось недороге'],
    'price of a product, not a limit' => ['Бургер за 120 грн смачний?'],
    'people count' => ['Піца до 4 осіб'],
    'minutes' => ['Що приготуєте до 30 хв?'],
    'grams' => ['Салат до 300 г'],
    'word containing до' => ['Подобається бургер 200'],
]);

test('personal data redactor masks e-mails and phone numbers but keeps prices', function () {
    $redacted = (new AiPersonalDataRedactor)->redact(
        'Бургер до 200 грн. Телефон +38 (067) 123-45-67 або 0671234567, пошта Ivan.P@example.com, картка 4242 4242 4242 4242',
    );

    expect($redacted)->toBe('Бургер до 200 грн. Телефон [номер] або [номер], пошта [email], картка [номер]');
});
