<?php

namespace App\Data;

final readonly class AiRecommendationValidation
{
    public const INVALID_ID = 'invalid_id';

    public const UNKNOWN_PRODUCT = 'unknown_product';

    public const OTHER_RESTAURANT = 'other_restaurant';

    public const NOT_IN_CATALOG = 'not_in_catalog';

    public const OVER_BUDGET = 'over_budget';

    /**
     * @param  list<int>  $acceptedIds
     * @param  list<array{id: int|string, reason: string}>  $rejected
     */
    public function __construct(
        public array $acceptedIds,
        public array $rejected,
    ) {}

    public function onlyRejected(): bool
    {
        return $this->acceptedIds === [] && $this->rejected !== [];
    }

    /**
     * @return array<string, int>
     */
    public function rejectedByReason(): array
    {
        return array_count_values(array_column($this->rejected, 'reason'));
    }
}
