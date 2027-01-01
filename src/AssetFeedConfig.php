<?php

declare(strict_types=1);

namespace LLPhant;

use OpenAI\Contracts\ClientContract;

/**
 * @phpstan-import-type ModelOptions from OpenAIConfig
 */
class AssetFeedConfig extends OpenAIConfig
{
    /**
     * @param  ModelOptions  $modelOptions
     */
    public function __construct(
        ?string $apiKey = null,
        string $url = 'https://api.assetfeed.com/api/v1/models',
        ?string $model = null,
        ?ClientContract $client = null,
        array $modelOptions = [],
    ) {
        parent::__construct(
            // An empty key stops OpenAIConfig from falling back to OPENAI_API_KEY,
            // so an OpenAI key is never sent to AssetFeed.
            apiKey: $apiKey ?? Utility::readEnvironment('ASSETFEED_API_KEY') ?? '',
            url: $url,
            model: $model ?? 'assetfeed/assetfeed-embed-v1',
            client: $client,
            modelOptions: $modelOptions,
        );
    }
}
