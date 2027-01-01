<?php

namespace LLPhant\Chat;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack as GuzzleHandlerStack;
use LLPhant\Exception\MissingParameterException;
use LLPhant\OpenAIConfig;
use OpenAI;
use OpenAI\Contracts\ClientContract;

/**
 * Common client setup of the chat classes based on the OpenAI client.
 */
class OpenAIClientFactory
{
    /**
     * Returns the client of the config, or builds one from its api key, url and timeout.
     *
     * @throws MissingParameterException
     */
    public static function create(OpenAIConfig $config): ClientContract
    {
        if ($config->client instanceof ClientContract) {
            return $config->client;
        }

        if (! $config->apiKey) {
            throw new MissingParameterException('You have to provide a OPENAI_API_KEY env var to request OpenAI.');
        }
        if (! $config->url) {
            throw new MissingParameterException('You have to provide an url o to set OPENAI_BASE_URL env var to request OpenAI.');
        }

        $httpClientOptions = [];

        if ($config->timeout !== null) {
            $httpClientOptions = [
                'timeout' => $config->timeout,
                'connect_timeout' => $config->timeout,
                'read_timeout' => $config->timeout,
            ];
        }

        $guzzleStack = GuzzleHandlerStack::create();
        $guzzleStack->push(OpenAIResponseErrorsProcessor::createResponseModifier());
        $httpClientOptions['handler'] = $guzzleStack;

        return OpenAI::factory()
            ->withApiKey($config->apiKey)
            ->withBaseUri($config->url)
            ->withHttpClient(new GuzzleClient($httpClientOptions))
            ->make();
    }
}
