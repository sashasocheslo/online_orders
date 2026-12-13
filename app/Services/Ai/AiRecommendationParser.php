<?php

namespace App\Services\Ai;

use App\Data\AiRecommendationResult;
use App\Exceptions\InvalidAiResponseException;

/**
 * Turns a raw model answer into a recommendation.
 *
 * Real language models do not always return the exact JSON we asked for:
 * they wrap it in Markdown code fences, add a sentence before or after it,
 * write IDs as strings or add extra fields. The parser tolerates such
 * differences in form and fails only when the answer really has no
 * explanation text or no product list.
 */
final class AiRecommendationParser
{
    public const MAX_PRODUCTS = 3;

    public const MAX_MESSAGE_LENGTH = 500;

    private const MESSAGE_KEYS = ['message', 'answer', 'text', 'explanation', 'reply', 'response'];

    private const PRODUCT_KEYS = [
        'product_ids',
        'productIds',
        'product_id',
        'productId',
        'recommended_product_ids',
        'ids',
        'products',
        'recommendations',
    ];

    private const ID_KEYS = ['id', 'product_id', 'productId'];

    public function parse(string $answer): AiRecommendationResult
    {
        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $answer) ?? $answer);

        if ($text === '') {
            throw new InvalidAiResponseException('AI повернув порожню відповідь.');
        }

        $foundJson = false;

        foreach ($this->jsonCandidates($text) as $candidate) {
            $decoded = json_decode($candidate, true)
                ?? json_decode($this->withoutRawLineBreaksInStrings($candidate), true);

            if (! is_array($decoded)) {
                continue;
            }

            $foundJson = true;
            $payload = $this->locatePayload($decoded);

            if ($payload !== null) {
                return $this->buildResult($payload['message'], $payload['products']);
            }
        }

        throw new InvalidAiResponseException(
            $foundJson
                ? 'AI-відповідь не містить пояснення або списку товарів.'
                : 'AI повернув некоректний JSON.',
        );
    }

    /**
     * Possible JSON fragments in the order of trust: the whole answer,
     * Markdown code blocks, then every balanced {...} block in the text.
     *
     * @return list<string>
     */
    private function jsonCandidates(string $text): array
    {
        $candidates = [$text];

        if (preg_match_all('/```[a-zA-Z]*\s*(.*?)```/s', $text, $matches)) {
            array_push($candidates, ...array_map('trim', $matches[1]));
        }

        $length = strlen($text);

        for ($offset = 0; $offset < $length; $offset++) {
            if ($text[$offset] !== '{') {
                continue;
            }

            $block = $this->balancedObject($text, $offset);

            if ($block !== null) {
                $candidates[] = $block;
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Raw line breaks are not allowed inside JSON strings. Real Gemini answers
     * contained them in the middle of words ("стра\nви"), so they are removed.
     */
    private function withoutRawLineBreaksInStrings(string $json): string
    {
        $result = '';
        $inString = false;
        $escaped = false;
        $length = strlen($json);

        for ($index = 0; $index < $length; $index++) {
            $char = $json[$index];

            if ($inString && ($char === "\n" || $char === "\r")) {
                continue;
            }

            if ($inString && $escaped) {
                $escaped = false;
            } elseif ($inString && $char === '\\') {
                $escaped = true;
            } elseif ($char === '"') {
                $inString = ! $inString;
            }

            $result .= $char;
        }

        return $result;
    }

    /**
     * Returns the {...} block that starts at $start, respecting JSON strings.
     */
    private function balancedObject(string $text, int $start): ?string
    {
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($text);

        for ($index = $start; $index < $length; $index++) {
            $char = $text[$index];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($text, $start, $index - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * Finds the object that contains both an explanation and a product list.
     * Supports one level of wrapping, e.g. [{...}] or {"result": {...}}.
     *
     * @param  array<mixed>  $decoded
     * @return array{message: mixed, products: mixed}|null
     */
    private function locatePayload(array $decoded, int $depth = 0): ?array
    {
        if ($depth > 2) {
            return null;
        }

        if (array_is_list($decoded)) {
            return count($decoded) === 1 && is_array($decoded[0])
                ? $this->locatePayload($decoded[0], $depth + 1)
                : null;
        }

        $messageKey = $this->firstExistingKey($decoded, self::MESSAGE_KEYS, fn (mixed $value): bool => is_string($value));
        $productKey = $this->firstExistingKey($decoded, self::PRODUCT_KEYS);

        if ($messageKey !== null && $productKey !== null) {
            return [
                'message' => $decoded[$messageKey],
                'products' => $decoded[$productKey],
            ];
        }

        foreach ($decoded as $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $payload = $this->locatePayload($value, $depth + 1);

                if ($payload !== null) {
                    return $payload;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $keys
     */
    private function firstExistingKey(array $data, array $keys, ?callable $accepts = null): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && ($accepts === null || $accepts($data[$key]))) {
                return $key;
            }
        }

        return null;
    }

    private function buildResult(mixed $message, mixed $products): AiRecommendationResult
    {
        $message = is_string($message) ? trim($message) : '';

        if ($message === '') {
            throw new InvalidAiResponseException('AI повернув некоректне пояснення.');
        }

        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            $message = rtrim(mb_substr($message, 0, self::MAX_MESSAGE_LENGTH - 1)).'…';
        }

        $productIds = [];
        $invalidEntries = [];

        foreach ($this->productEntries($products) as $entry) {
            $productId = $this->productId($entry);

            if ($productId === null) {
                $invalidEntries[] = is_scalar($entry)
                    ? (string) $entry
                    : json_encode($entry, JSON_UNESCAPED_UNICODE);
            } else {
                $productIds[] = $productId;
            }
        }

        return new AiRecommendationResult(
            message: $message,
            productIds: array_slice(array_values(array_unique($productIds)), 0, self::MAX_PRODUCTS),
            invalidEntries: $invalidEntries,
        );
    }

    /**
     * @return list<mixed>
     */
    private function productEntries(mixed $products): array
    {
        if ($products === null || $products === '') {
            return [];
        }

        if (is_string($products) && preg_match('/[,;\s]/', trim($products))) {
            return preg_split('/[\s,;]+/', trim($products), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if (! is_array($products)) {
            return [$products];
        }

        return array_is_list($products) || $this->firstExistingKey($products, self::ID_KEYS) === null
            ? array_values($products)
            : [$products];
    }

    private function productId(mixed $entry): ?int
    {
        if (is_array($entry)) {
            $key = $this->firstExistingKey($entry, self::ID_KEYS);

            return $key === null || is_array($entry[$key]) ? null : $this->productId($entry[$key]);
        }

        if (is_int($entry)) {
            return $entry > 0 ? $entry : null;
        }

        if (is_float($entry)) {
            return $entry > 0 && floor($entry) === $entry ? (int) $entry : null;
        }

        if (is_string($entry) && preg_match('/^\s*(?:#|id\s*[:=]?\s*)?(\d+)\s*$/i', $entry, $matches)) {
            $productId = (int) $matches[1];

            return $productId > 0 ? $productId : null;
        }

        return null;
    }
}
