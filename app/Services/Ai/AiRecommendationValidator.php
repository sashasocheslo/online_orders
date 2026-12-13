<?php

namespace App\Services\Ai;

use App\Data\AiRecommendationResult;
use App\Data\AiRecommendationValidation;
use App\Models\Menu;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Protects the user from model hallucinations.
 *
 * The language model is never trusted: every recommended ID is checked
 * against the database and the current restaurant menu, and the model's
 * text is checked for leaked system instructions.
 */
final class AiRecommendationValidator
{
    private const MIN_LEAK_FRAGMENT_LENGTH = 25;

    /**
     * @param  Collection<int, Product>  $catalog  Products that were sent to the model.
     */
    public function validate(
        Menu $menu,
        Collection $catalog,
        AiRecommendationResult $result,
        ?float $maxPrice = null,
    ): AiRecommendationValidation {
        $accepted = [];
        $rejected = array_map(
            fn (string $entry): array => ['id' => $entry, 'reason' => AiRecommendationValidation::INVALID_ID],
            $result->invalidEntries,
        );
        $missingIds = [];

        foreach ($result->productIds as $productId) {
            $product = $catalog->firstWhere('id', $productId);

            if ($product === null) {
                $missingIds[] = $productId;
            } elseif ($maxPrice !== null && (float) $product->price > $maxPrice) {
                $rejected[] = ['id' => $productId, 'reason' => AiRecommendationValidation::OVER_BUDGET];
            } else {
                $accepted[] = $productId;
            }
        }

        if ($missingIds !== []) {
            $menuIdsByProduct = Product::query()
                ->whereKey($missingIds)
                ->pluck('menu_id', 'id');

            foreach ($missingIds as $productId) {
                $productMenuId = $menuIdsByProduct->get($productId);

                $rejected[] = [
                    'id' => $productId,
                    'reason' => match (true) {
                        $productMenuId === null => AiRecommendationValidation::UNKNOWN_PRODUCT,
                        (int) $productMenuId !== $menu->id => AiRecommendationValidation::OTHER_RESTAURANT,
                        default => AiRecommendationValidation::NOT_IN_CATALOG,
                    },
                ];
            }
        }

        return new AiRecommendationValidation($accepted, $rejected);
    }

    /**
     * True when the answer repeats a meaningful line of the system prompt,
     * i.e. a prompt injection made the model reveal its instructions.
     */
    public function revealsSystemPrompt(string $message, string $systemPrompt): bool
    {
        $normalizedMessage = $this->normalize($message);

        foreach (preg_split('/[\r\n.]+/u', $systemPrompt) ?: [] as $line) {
            $fragment = $this->normalize($line);

            if (mb_strlen($fragment) >= self::MIN_LEAK_FRAGMENT_LENGTH
                && str_contains($normalizedMessage, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
