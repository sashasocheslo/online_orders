<?php

namespace App\Services\Ai;

/**
 * Finds an explicit price limit in the customer's question,
 * e.g. "до 300 гривень", "не дорожче 200 грн", "under 60 UAH".
 *
 * Only explicit limits are recognised. Words like "недорого" or
 * "дешевше" without a number are not turned into a guessed amount.
 */
final class AiBudgetExtractor
{
    private const LIMIT_WORDS = [
        'до',
        'не\s+дорожч[еа](?:\s+(?:за|ніж))?',
        'не\s+дороже(?:\s+чем)?',
        'дешевш[еа](?:\s+(?:за|ніж|чем))?',
        'дешевле(?:\s+чем)?',
        'менше(?:\s+(?:за|ніж))?',
        'меньше(?:\s+чем)?',
        'в\s+межах',
        'в\s+пределах',
        'максимум',
        'under',
        'below',
        'up\s+to',
        'less\s+than',
        'cheaper\s+than',
        'max(?:imum)?',
    ];

    /** Units that show the number is not money ("до 4 осіб", "до 30 хв"). */
    private const NON_MONEY_UNITS = 'осіб|особи|людей|персон|человек|шт|хв|хвилин|мин|минут|см|кг|мл|г|л|people|persons|min|minutes|%';

    public function maxPrice(string $question): ?float
    {
        $pattern = sprintf(
            '/(?<![\p{L}])(?:%s)\s*(\d+(?:[.,]\d{1,2})?)(?!\d)(?!\s*(?:%s)(?![\p{L}]))/iu',
            implode('|', self::LIMIT_WORDS),
            self::NON_MONEY_UNITS,
        );

        if (! preg_match($pattern, $question, $matches)) {
            return null;
        }

        $amount = (float) str_replace(',', '.', $matches[1]);

        return $amount > 0 ? $amount : null;
    }
}
