<?php

declare(strict_types=1);

namespace Tests\Unit\Chat;

use LLPhant\Chat\OpenAIChat;
use LLPhant\Exception\MissingParameterException;
use LLPhant\MartLLMConfig;

afterEach(function () {
    putenv('MARTLLM_API_KEY');
    putenv('MARTLLM_MODEL');
    unset(
        $_ENV['MARTLLM_API_KEY'],
        $_ENV['MARTLLM_MODEL'],
        $_SERVER['MARTLLM_API_KEY'],
        $_SERVER['MARTLLM_MODEL']
    );
});

it('uses martllm defaults', function () {
    $config = new MartLLMConfig('test-key');

    expect($config->apiKey)->toBe('test-key')
        ->and($config->url)->toBe('https://api.martllm.com/v1')
        ->and($config->model)->toBe('google/gemini-3.1-flash-lite');
});

it('reads api key from environment', function () {
    putenv('MARTLLM_API_KEY=env-key');

    $config = new MartLLMConfig();

    expect($config->apiKey)->toBe('env-key');
});

it('does not fall back to OPENAI_API_KEY', function () {
    $openAiApiKey = getenv('OPENAI_API_KEY');
    putenv('OPENAI_API_KEY=openai-key');

    try {
        $config = new MartLLMConfig();

        expect($config->apiKey)->toBe('')
            ->and(fn () => new OpenAIChat($config))->toThrow(MissingParameterException::class);
    } finally {
        putenv($openAiApiKey === false ? 'OPENAI_API_KEY' : 'OPENAI_API_KEY='.$openAiApiKey);
    }
});

it('reads model from environment', function () {
    putenv('MARTLLM_MODEL=custom-model');

    $config = new MartLLMConfig('test-key');

    expect($config->model)->toBe('custom-model');
});

it('falls back to the default model when MARTLLM_MODEL is set but empty', function () {
    putenv('MARTLLM_MODEL=');

    $config = new MartLLMConfig('test-key');

    expect($config->model)->toBe('google/gemini-3.1-flash-lite');
});

it('allows overriding url, model and model options', function () {
    $config = new MartLLMConfig(
        apiKey: 'test-key',
        url: 'https://custom.example/v1',
        model: 'custom-model',
        modelOptions: ['temperature' => 0.2]
    );

    expect($config->url)->toBe('https://custom.example/v1')
        ->and($config->model)->toBe('custom-model')
        ->and($config->modelOptions)->toBe(['temperature' => 0.2]);
});
