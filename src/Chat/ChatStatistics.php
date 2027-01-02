<?php

declare(strict_types=1);

namespace LLPhant\Chat;

/**
 * What the provider reports about one answer. A value it does not send is null.
 */
class ChatStatistics
{
    public function __construct(
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        /** Part of the output tokens spent thinking */
        public readonly ?int $reasoningTokens = null,
        public readonly ?string $finishReason = null,
    ) {
    }

    /**
     * True when the answer stopped because it reached the maximum number of output tokens.
     */
    public function isTruncated(): bool
    {
        return $this->finishReason === 'length';
    }
}
