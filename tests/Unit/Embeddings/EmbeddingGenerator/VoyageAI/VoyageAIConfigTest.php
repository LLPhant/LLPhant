<?php

declare(strict_types=1);

namespace Tests\Unit\Embeddings\EmbeddingGenerator\VoyageAI;

use GuzzleHttp\Client;
use LLPhant\Embeddings\EmbeddingGenerator\VoyageAI\Voyage3EmbeddingGenerator;
use LLPhant\VoyageAIConfig;

beforeEach(function () {
    $this->environment = [];
    foreach (['VOYAGE_AI_API_KEY', 'VOYAGE_AI_BASE_URL', 'OPENAI_API_KEY'] as $name) {
        $this->environment[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
});

afterEach(function () {
    foreach ($this->environment as $name => [$value, $env, $server]) {
        putenv($value === false ? $name : $name.'='.$value);
        if ($env !== null) {
            $_ENV[$name] = $env;
        }
        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
    }
});

it('uses the api key of the config', function () {
    putenv('VOYAGE_AI_API_KEY=environment-key');

    expect((new Voyage3EmbeddingGenerator(new VoyageAIConfig('config-key')))->apiKey)->toBe('config-key');
});

it('uses the api key of the environment by default', function (bool $withConfig) {
    putenv('VOYAGE_AI_API_KEY=environment-key');
    $config = $withConfig ? new VoyageAIConfig() : null;

    expect((new Voyage3EmbeddingGenerator($config))->apiKey)->toBe('environment-key');
})->with([
    'no config' => [false],
    'config without a key' => [true],
]);

it('never uses the OpenAI api key', function () {
    putenv('OPENAI_API_KEY=openai-key');

    expect(fn () => new Voyage3EmbeddingGenerator(new VoyageAIConfig()))->toThrow(\Exception::class, 'VOYAGE_AI_API_KEY');
});

it('uses the timeout of the config', function () {
    $config = new VoyageAIConfig('config-key');
    $config->timeout = 99.0;
    $generator = new Voyage3EmbeddingGenerator($config);

    expect($generator->client)->toBeInstanceOf(Client::class)
        ->and($generator->client->getConfig('timeout'))->toBe(99.0)
        ->and($generator->client->getConfig('connect_timeout'))->toBe(99.0);
});

it('prefers the client of the constructor over the timeout of the config', function () {
    $config = new VoyageAIConfig('config-key');
    $config->timeout = 99.0;
    $client = new Client();

    expect((new Voyage3EmbeddingGenerator($config, $client))->client)->toBe($client);
});

it('uses the url of the config, then the url of the environment, then the default', function () {
    expect((new VoyageAIConfig('config-key'))->url)->toBe('https://api.voyageai.com/v1');

    putenv('VOYAGE_AI_BASE_URL=https://proxy.example/v1');

    expect((new VoyageAIConfig('config-key'))->url)->toBe('https://proxy.example/v1')
        ->and((new VoyageAIConfig('config-key', 'https://custom.example/v1'))->url)->toBe('https://custom.example/v1');
});
