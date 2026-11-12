<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * Finds which of the user's companies a WhatsApp message names (plan v2, Part 02 §4).
 *
 * Deterministic on purpose: the model never chooses the company. A company is named when all of
 * its significant words appear, consecutively, in the message; generic words ("estancia", "S.A.")
 * do not count. A company left without significant words is never matched on its own.
 */
final class CompanyMentionMatcher
{
    private const GENERIC_WORDS = [
        'estancia', 'establecimiento', 'campo', 'empresa', 'cabana', 'agropecuaria', 'ganadera',
        'sa', 'srl', 'sas', 'y', 'de', 'del', 'la', 'el', 'los', 'las',
    ];

    /**
     * @param array<int, string> $companies id => name, only the user's own companies
     * @return list<int> ids of the companies the message names
     */
    public function match(string $message, array $companies): array
    {
        $words = $this->tokens($message);
        if ($words === []) {
            return [];
        }
        $haystack = ' ' . implode(' ', $words) . ' ';

        $matches = [];
        foreach ($companies as $id => $name) {
            $significant = array_values(array_filter(
                $this->tokens($name),
                fn (string $word): bool => !in_array($word, self::GENERIC_WORDS, true)
            ));
            if ($significant === []) {
                continue;
            }
            if (str_contains($haystack, ' ' . implode(' ', $significant) . ' ')) {
                $matches[] = (int) $id;
            }
        }

        return $matches;
    }

    /** @return list<string> lower-case words without accents or punctuation; "s.a." becomes "sa" */
    public function tokens(string $text): array
    {
        $ascii = strtr(mb_strtolower($text), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
        // Dots join abbreviations ("s.r.l." -> "srl"); every other symbol separates words.
        $ascii = preg_replace('/[^a-z0-9]+/', ' ', str_replace('.', '', $ascii)) ?? $ascii;

        return array_values(array_filter(explode(' ', trim($ascii)), fn (string $w): bool => $w !== ''));
    }
}
