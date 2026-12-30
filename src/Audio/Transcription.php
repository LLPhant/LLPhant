<?php

namespace LLPhant\Audio;

class Transcription
{
    /**
     * @param  list<string>  $languages
     */
    private function __construct(
        public readonly string $text,
        public readonly string $language,
        public readonly ?float $durationInSeconds,
        public readonly array $languages)
    {
    }

    /**
     * @param  array<string, mixed>|null  $usage
     * @param  list<array{code: string}>|null  $languages
     */
    public static function createFrom(
        string $text,
        ?string $language,
        ?float $durationInSeconds,
        ?array $usage = null,
        ?array $languages = null): self
    {

        $normalizedLanguages = self::normalize($language, $languages);

        if ($durationInSeconds === null) {
            $durationInSeconds = $usage['seconds'] ?? 0;
        }

        return new self($text, $normalizedLanguages[0] ?? '', $durationInSeconds, $normalizedLanguages);
    }

    /**
     * @param  list<array{code: string}>|null  $languages
     * @return list<string>
     */
    private static function normalize(?string $language, ?array $languages): array
    {
        if ($languages === null || count($languages) == 0) {
            if ($language === null) {
                return [];
            }

            return [$language];
        }

        return array_map(fn (array $detected): string => $detected['code'], $languages);
    }
}
