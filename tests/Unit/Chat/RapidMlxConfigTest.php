<?php

declare(strict_types=1);

namespace Tests\Unit\Chat;

use LLPhant\Chat\OpenAIChat;
use LLPhant\RapidMlxConfig;

afterEach(function () {
    putenv('RAPID_MLX_API_KEY');
    putenv('RAPID_MLX_MODEL');
    unset(
        $_ENV['RAPID_MLX_API_KEY'],
        $_ENV['RAPID_MLX_MODEL'],
        $_SERVER['RAPID_MLX_API_KEY'],
        $_SERVER['RAPID_MLX_MODEL']
    );
});

it('uses rapid-mlx defaults', function () {
    $config = new RapidMlxConfig();

    expect($config->apiKey)->toBe('not-needed')
        ->and($config->url)->toBe('http://localhost:8000/v1')
        ->and($config->model)->toBe('default');
});

it('can build an OpenAIChat without any api key set', function () {
    expect(new OpenAIChat(new RapidMlxConfig()))->toBeInstanceOf(OpenAIChat::class);
});

it('reads api key from environment', function () {
    putenv('RAPID_MLX_API_KEY=env-key');

    $config = new RapidMlxConfig();

    expect($config->apiKey)->toBe('env-key');
});

it('does not fall back to OPENAI_API_KEY', function () {
    $openAiApiKey = getenv('OPENAI_API_KEY');
    putenv('OPENAI_API_KEY=openai-key');

    try {
        $config = new RapidMlxConfig();

        expect($config->apiKey)->toBe('not-needed');
    } finally {
        putenv($openAiApiKey === false ? 'OPENAI_API_KEY' : 'OPENAI_API_KEY='.$openAiApiKey);
    }
});

it('reads model from environment', function () {
    putenv('RAPID_MLX_MODEL=qwen3.5-4b-4bit');

    $config = new RapidMlxConfig();

    expect($config->model)->toBe('qwen3.5-4b-4bit');
});

it('allows overriding url, model and model options', function () {
    $config = new RapidMlxConfig(
        apiKey: 'test-key',
        url: 'http://127.0.0.1:8001/v1',
        model: 'custom-model',
        modelOptions: ['temperature' => 0.2]
    );

    expect($config->apiKey)->toBe('test-key')
        ->and($config->url)->toBe('http://127.0.0.1:8001/v1')
        ->and($config->model)->toBe('custom-model')
        ->and($config->modelOptions)->toBe(['temperature' => 0.2]);
});
