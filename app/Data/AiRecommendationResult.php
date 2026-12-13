<?php

namespace App\Data;

final readonly class AiRecommendationResult
{
    /**
     * @param  list<int>  $productIds
     * @param  list<string>  $invalidEntries  Raw product list entries that could not be read as an ID.
     */
    public function __construct(
        public string $message,
        public array $productIds,
        public array $invalidEntries = [],
    ) {}
}
