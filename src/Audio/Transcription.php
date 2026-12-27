<?php

namespace LLPhant\Audio;

class Transcription
{
    /**
     * @param  array<string, mixed>|null  $usage  What the provider bills, as it says it: {type: "duration", seconds} or {type: "tokens", input_tokens, output_tokens, ...}. Null when it was not read.
     */
    public function __construct(public readonly string $text, public readonly ?string $language, public readonly ?float $durationInSeconds, public readonly ?array $usage = null)
    {
    }
}
