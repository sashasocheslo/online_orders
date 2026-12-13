<?php

namespace App\Services\Ai;

use App\Data\AiRecommendationResult;
use App\Models\Product;
use Illuminate\Support\Collection;

final class LocalAiRecommendationFallback
{
    public const UNAVAILABLE_MESSAGE = 'AI-сервіс тимчасово недоступний. Ось кілька найдоступніших товарів із цього меню.';

    public const HALLUCINATION_MESSAGE = 'AI запропонував товари, яких немає в меню цього ресторану, тому їх не показано. Ось кілька найдоступніших товарів із цього меню.';

    public const OVER_BUDGET_MESSAGE = 'AI запропонував товари, дорожчі за вказаний бюджет, тому їх не показано. Ось найдоступніші товари в межах бюджету.';

    /**
     * @param  Collection<int, Product>  $products
     */
    public function recommend(
        Collection $products,
        ?float $maxPrice = null,
        string $message = self::UNAVAILABLE_MESSAGE,
    ): AiRecommendationResult {
        $productIds = $products
            ->when(
                $maxPrice !== null,
                fn (Collection $products): Collection => $products->filter(
                    fn (Product $product): bool => (float) $product->price <= $maxPrice,
                ),
            )
            ->sortBy(fn (Product $product): float => (float) $product->price)
            ->take(3)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        if ($productIds === [] && $maxPrice !== null) {
            $message = sprintf(
                'У меню цього ресторану немає товарів до %s грн.',
                rtrim(rtrim(number_format($maxPrice, 2, '.', ''), '0'), '.'),
            );
        }

        return new AiRecommendationResult(
            message: $message,
            productIds: $productIds,
        );
    }
}
