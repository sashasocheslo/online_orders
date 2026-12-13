<?php

namespace App\Data;

use App\Enums\AiProvider;

final readonly class AiAnswer
{
    public const FALLBACK_INVALID_RESPONSE = 'invalid_response';

    public const FALLBACK_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const FALLBACK_ONLY_REJECTED_PRODUCTS = 'only_rejected_products';

    /**
     * Diagnostic fields ($fallbackReason, $returnedProductIds, $rejectedProducts)
     * are used by logs and tests only and are intentionally not part of toArray().
     *
     * @param  array<int, array{id: int, name: string, price: string, image_url: string, url: string}>  $products
     * @param  list<int>  $returnedProductIds
     * @param  list<array{id: int|string, reason: string}>  $rejectedProducts
     */
    public function __construct(
        public AiProvider $provider,
        public string $text,
        public array $products = [],
        public bool $fallback = false,
        public ?string $fallbackReason = null,
        public array $returnedProductIds = [],
        public array $rejectedProducts = [],
    ) {}

    /**
     * @return array{
     *     provider: string,
     *     provider_label: string,
     *     answer: string,
     *     fallback: bool,
     *     products: array<int, array{id: int, name: string, price: string, image_url: string, url: string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider->value,
            'provider_label' => $this->provider->label(),
            'answer' => $this->text,
            'products' => $this->products,
            'fallback' => $this->fallback,
        ];
    }
}
