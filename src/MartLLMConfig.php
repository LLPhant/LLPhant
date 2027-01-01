<?php

declare(strict_types=1);

namespace LLPhant;

use OpenAI\Contracts\ClientContract;

/**
 * MartLLM exposes an OpenAI-compatible chat API that serves models from many model makers with one key.
 *
 * @see https://martllm.com/docs/quickstart
 *
 * @phpstan-import-type ModelOptions from OpenAIConfig
 */
class MartLLMConfig extends OpenAIConfig
{
    /**
     * @param  ModelOptions  $modelOptions
     */
    public function __construct(
        ?string $apiKey = null,
        string $url = 'https://api.martllm.com/v1',
        ?string $model = null,
        ?ClientContract $client = null,
        array $modelOptions = [],
    ) {
        parent::__construct(
            // An empty key stops OpenAIConfig from falling back to OPENAI_API_KEY,
            // so an OpenAI key is never sent to MartLLM.
            apiKey: $apiKey ?? Utility::readEnvironment('MARTLLM_API_KEY') ?? '',
            url: $url,
            model: $model ?? Utility::readEnvironment('MARTLLM_MODEL', 'google/gemini-3.1-flash-lite'),
            client: $client,
            modelOptions: $modelOptions,
        );
    }
}
