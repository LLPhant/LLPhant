<?php

namespace Tests\Unit\Chat;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use LLPhant\Chat\OpenAIChat;
use LLPhant\Chat\OpenAIClientFactory;
use LLPhant\Chat\OpenAIResponsesChat;
use LLPhant\Exception\HttpException;
use LLPhant\Exception\MissingParameterException;
use LLPhant\OpenAIConfig;
use OpenAI;

it('returns the client of the config', function () {
    $client = new MockOpenAIClient();

    expect(OpenAIClientFactory::create(new OpenAIConfig(client: $client)))->toBe($client);
});

it('builds a client from the api key, the url and the timeout', function (?float $timeout) {
    $config = new OpenAIConfig(apiKey: 'fake-key', url: 'https://example.com/v1');
    $config->timeout = $timeout;

    $read = static fn (object $object, string $property): mixed => (new \ReflectionProperty($object, $property))->getValue($object);
    $transporter = $read(OpenAIClientFactory::create($config), 'transporter');
    $options = $read($read($transporter, 'client'), 'config');

    expect($read($transporter, 'baseUri')->toString())->toBe('https://example.com/v1/')
        ->and($read($transporter, 'headers')->toArray()['Authorization'])->toBe('Bearer fake-key')
        ->and($options['timeout'] ?? null)->toBe($timeout)
        ->and($options['connect_timeout'] ?? null)->toBe($timeout)
        ->and($options['read_timeout'] ?? null)->toBe($timeout);
})->with([null, 2.5]);

it('reports the error message of the api', function () {
    $transporter = (new \ReflectionProperty(OpenAI\Client::class, 'transporter'))->getValue(
        OpenAIClientFactory::create(new OpenAIConfig(apiKey: 'fake-key', url: 'https://example.com/v1'))
    );
    $httpClient = (new \ReflectionProperty($transporter, 'client'))->getValue($transporter);
    $stack = (new \ReflectionProperty(GuzzleClient::class, 'config'))->getValue($httpClient)['handler'];
    $stack->setHandler(new MockHandler([new Response(500, [], '{"error":{"message":"It broke"}}')]));

    expect(fn () => $httpClient->get('https://example.com/v1'))->toThrow(HttpException::class, 'It broke');
});

it('needs an api key and an url', function (string $chatClass) {
    $withoutKey = new OpenAIConfig(apiKey: '', url: 'https://example.com/v1');
    $withoutUrl = new OpenAIConfig(apiKey: 'fake-key', url: '');

    expect(fn () => new $chatClass($withoutKey))->toThrow(MissingParameterException::class, 'OPENAI_API_KEY')
        ->and(fn () => new $chatClass($withoutUrl))->toThrow(MissingParameterException::class, 'OPENAI_BASE_URL');
})->with([OpenAIChat::class, OpenAIResponsesChat::class]);
