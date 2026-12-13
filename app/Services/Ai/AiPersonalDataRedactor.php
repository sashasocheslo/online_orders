<?php

namespace App\Services\Ai;

/**
 * Removes contact data that a customer may accidentally type into the chat
 * before the text is sent to an external language model.
 * The model needs only food preferences, not e-mails, phones or card numbers.
 */
final class AiPersonalDataRedactor
{
    public function redact(string $text): string
    {
        $text = preg_replace(
            '/[\p{L}0-9._%+\-]+@[\p{L}0-9.\-]+\.\p{L}{2,}/u',
            '[email]',
            $text,
        ) ?? $text;

        return preg_replace_callback(
            '/(?<!\d)\+?\d[\d\s\-().]{7,}\d(?!\d)/u',
            fn (array $match): string => strlen((string) preg_replace('/\D/', '', $match[0])) >= 10
                ? '[номер]'
                : $match[0],
            $text,
        ) ?? $text;
    }
}
