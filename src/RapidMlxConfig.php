<?php

declare(strict_types=1);

namespace LLPhant;

use OpenAI\Contracts\ClientContract;

/**
 * Rapid-MLX is a local inference server for Apple Silicon that exposes an
 * OpenAI-compatible chat API (by default on http://localhost:8000/v1).
 *
 * @see https://github.com/raullenchai/Rapid-MLX
 *
 * @phpstan-import-type ModelOptions from OpenAIConfig
 */
class RapidMlxConfig extends OpenAIConfig
{
    /**
     * @param  ModelOptions  $modelOptions
     */
    public function __construct(
        ?string $apiKey = null,
        string $url = 'http://localhost:8000/v1',
        ?string $model = null,
        ?ClientContract $client = null,
        array $modelOptions = [],
    ) {
        parent::__construct(
            // A local server needs no key unless it was started with RAPID_MLX_API_KEY.
            // Never fall back to OPENAI_API_KEY, so an OpenAI key is not sent to the local server.
            apiKey: $apiKey ?? Utility::readEnvironment('RAPID_MLX_API_KEY', 'not-needed'),
            url: $url,
            // "default" selects the model the server was started with.
            model: $model ?? Utility::readEnvironment('RAPID_MLX_MODEL', 'default'),
            client: $client,
            modelOptions: $modelOptions,
        );
    }
}
