<?php

namespace App\Services\Ai;

use App\Data\AiAnswer;
use App\Data\AiRecommendationValidation;
use App\Enums\AiProvider;
use App\Exceptions\AiProviderException;
use App\Exceptions\AiProviderNotConfiguredException;
use App\Exceptions\InvalidAiResponseException;
use App\Models\Menu;
use App\Models\Product;
use App\Services\Contracts\AiAssistantServiceInterface;
use App\Services\Contracts\AiConversationServiceInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class AiAssistantService implements AiAssistantServiceInterface
{
    public const SAFE_REFUSAL_MESSAGE = 'Я можу допомогти лише з вибором страв із меню цього ресторану.';

    public function __construct(
        private readonly AiProviderRegistry $providers,
        private readonly AiConversationServiceInterface $conversations,
        private readonly AiRecommendationParser $parser,
        private readonly LocalAiRecommendationFallback $fallback,
        private readonly AiRecommendationPromptFactory $prompts,
        private readonly AiRecommendationValidator $validator,
        private readonly AiBudgetExtractor $budget,
        private readonly AiPersonalDataRedactor $redactor,
    ) {}

    public function availableProviders(): array
    {
        return array_values(array_map(
            fn ($provider): AiProvider => $provider->provider(),
            array_filter(
                $this->providers->all(),
                fn ($provider): bool => $provider->configured(),
            ),
        ));
    }

    public function recommend(Menu $menu, AiProvider $provider, string $question): AiAnswer
    {
        $adapter = $this->providers->resolve($provider);

        if (! $adapter->configured()) {
            throw new AiProviderNotConfiguredException(
                sprintf('%s поки не налаштовано.', $provider->label()),
            );
        }

        $products = $menu->products()
            ->with('category:id,name')
            ->select([
                'id',
                'menu_id',
                'category_id',
                'name',
                'description',
                'price',
                'size',
                'image',
            ])
            ->orderBy('id')
            ->limit(100)
            ->get();

        if ($products->isEmpty()) {
            throw new AiProviderException('У цьому ресторані поки немає товарів для рекомендації.');
        }

        $catalog = $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'price' => $product->price,
            'size' => $product->size,
            'category' => $product->category?->name,
        ])->all();

        $question = $this->redactor->redact($question);
        $maxPrice = $this->budget->maxPrice($question);
        $systemPrompt = $this->prompts->systemPrompt();

        try {
            $rawAnswer = $adapter->generate(
                $systemPrompt,
                $this->prompts->userPrompt($menu->name, $catalog, $question),
                $this->conversations->history($menu),
            );
            $parsedAnswer = $this->parser->parse($rawAnswer);
        } catch (InvalidAiResponseException $exception) {
            Log::warning('AI provider returned an invalid recommendation payload.', [
                'provider' => $provider->value,
                'menu_id' => $menu->id,
                'exception' => $exception::class,
            ]);

            return $this->fallbackAnswer($menu, $provider, $products, $maxPrice, AiAnswer::FALLBACK_INVALID_RESPONSE);
        } catch (AiProviderException $exception) {
            if (! $exception->fallbackAllowed) {
                throw $exception;
            }

            Log::warning('AI provider is unavailable; local fallback was used.', [
                'provider' => $provider->value,
                'menu_id' => $menu->id,
                'exception' => $exception::class,
            ]);

            return $this->fallbackAnswer($menu, $provider, $products, $maxPrice, AiAnswer::FALLBACK_PROVIDER_UNAVAILABLE);
        }

        $validation = $this->validator->validate($menu, $products, $parsedAnswer, $maxPrice);
        $this->logRejectedProducts($provider, $menu, $parsedAnswer->productIds, $validation);

        if ($validation->onlyRejected()) {
            return $this->fallbackAnswer(
                $menu,
                $provider,
                $products,
                $maxPrice,
                AiAnswer::FALLBACK_ONLY_REJECTED_PRODUCTS,
                $parsedAnswer->productIds,
                $validation->rejected,
            );
        }

        $message = $parsedAnswer->message;

        if ($this->validator->revealsSystemPrompt($message, $systemPrompt)) {
            Log::warning('AI answer repeated system instructions and was replaced.', [
                'provider' => $provider->value,
                'menu_id' => $menu->id,
            ]);

            $message = self::SAFE_REFUSAL_MESSAGE;
        }

        $this->conversations->rememberExchange($menu, $question, $message);

        return new AiAnswer(
            provider: $provider,
            text: $message,
            products: $this->recommendedProducts($menu, $products, $validation->acceptedIds),
            returnedProductIds: $parsedAnswer->productIds,
            rejectedProducts: $validation->rejected,
        );
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  list<int>  $returnedProductIds
     * @param  list<array{id: int|string, reason: string}>  $rejectedProducts
     */
    private function fallbackAnswer(
        Menu $menu,
        AiProvider $provider,
        Collection $products,
        ?float $maxPrice,
        string $reason,
        array $returnedProductIds = [],
        array $rejectedProducts = [],
    ): AiAnswer {
        $onlyOverBudget = $rejectedProducts !== [] && collect($rejectedProducts)->every(
            fn (array $item): bool => $item['reason'] === AiRecommendationValidation::OVER_BUDGET,
        );

        $fallback = $this->fallback->recommend(
            $products,
            $maxPrice,
            match (true) {
                $reason !== AiAnswer::FALLBACK_ONLY_REJECTED_PRODUCTS => LocalAiRecommendationFallback::UNAVAILABLE_MESSAGE,
                $onlyOverBudget => LocalAiRecommendationFallback::OVER_BUDGET_MESSAGE,
                default => LocalAiRecommendationFallback::HALLUCINATION_MESSAGE,
            },
        );

        return new AiAnswer(
            provider: $provider,
            text: $fallback->message,
            products: $this->recommendedProducts($menu, $products, $fallback->productIds),
            fallback: true,
            fallbackReason: $reason,
            returnedProductIds: $returnedProductIds,
            rejectedProducts: $rejectedProducts,
        );
    }

    /**
     * @param  list<int>  $returnedProductIds
     */
    private function logRejectedProducts(
        AiProvider $provider,
        Menu $menu,
        array $returnedProductIds,
        AiRecommendationValidation $validation,
    ): void {
        if ($validation->rejected === []) {
            return;
        }

        Log::warning('AI recommendations were rejected by validation.', [
            'provider' => $provider->value,
            'menu_id' => $menu->id,
            'returned_count' => count($returnedProductIds) + count(array_filter(
                $validation->rejected,
                fn (array $item): bool => $item['reason'] === AiRecommendationValidation::INVALID_ID,
            )),
            'accepted_count' => count($validation->acceptedIds),
            'rejected_count' => count($validation->rejected),
            'rejected_by_reason' => $validation->rejectedByReason(),
        ]);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, int>  $productIds
     * @return array<int, array{id: int, name: string, price: string, image_url: string, url: string}>
     */
    private function recommendedProducts(Menu $menu, Collection $products, array $productIds): array
    {
        return collect($productIds)
            ->map(fn (int $productId): ?Product => $products->firstWhere('id', $productId))
            ->filter()
            ->map(function (Product $product) use ($menu, $products): array {
                $anchorProduct = $products->firstWhere('name', $product->name);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => number_format((float) $product->price, 2, ',', ' ').' ₴',
                    'image_url' => $this->productImageUrl($product),
                    'url' => route('menu.show', [
                        'menu' => $menu,
                        'search' => $product->name,
                    ]).'#product-'.($anchorProduct?->id ?? $product->id),
                ];
            })
            ->values()
            ->all();
    }

    private function productImageUrl(Product $product): string
    {
        if (Storage::disk('public')->exists($product->image)) {
            return asset('storage/'.$product->image);
        }

        if (file_exists(public_path('images/menu/products/'.$product->image))) {
            return asset('images/menu/products/'.$product->image);
        }

        return asset('images/default.png');
    }
}
