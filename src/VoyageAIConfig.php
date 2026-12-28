<?php

declare(strict_types=1);

namespace LLPhant;

/**
 * @phpstan-type VoyageModelOptions array<string,mixed>|array{
 *  input_type: string,
 *  output_dtype: string,
 *  output_dimension: int|null,
 *  truncation: boolean,
 *  encoding_format: string|null
 * }
 */
class VoyageAIConfig extends OpenAIConfig
{
    /**
     * @see https://docs.voyageai.com/reference/embeddings-api
     *
     * @param  VoyageModelOptions  $modelOptions
     */
    public function __construct(?string $apiKey = null, ?string $url = null, array $modelOptions = [])
    {
        // An empty key stops OpenAIConfig from falling back to OPENAI_API_KEY,
        // so an OpenAI key is never sent to Voyage AI.
        $apiKey ??= Utility::readEnvironment('VOYAGE_AI_API_KEY') ?? '';

        $url ??= Utility::readEnvironment('VOYAGE_AI_BASE_URL', 'https://api.voyageai.com/v1');

        parent::__construct($apiKey, $url, modelOptions: $modelOptions);
    }
}
