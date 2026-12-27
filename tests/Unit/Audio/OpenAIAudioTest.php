<?php

declare(strict_types=1);

namespace Tests\Unit\Audio;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\Audio\OpenAIAudio;
use LLPhant\Audio\OpenAIAudioModel;
use LLPhant\OpenAIConfig;

function audioConfig(string $model): OpenAIConfig
{
    return new OpenAIConfig(apiKey: 'test', url: 'https://api.openai.com/v1', model: $model);
}

it('asks each model for a format it accepts and gives what the provider bills', function (OpenAIAudioModel $model, string $format, array $answer, ?string $language, ?float $duration) {
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR))]));
    $stack->push(Middleware::history($sent));

    $transcription = (new OpenAIAudio(audioConfig($model->value), new Client(['handler' => $stack])))->transcribe(__FILE__);
    $body = (string) $sent[0]['request']->getBody();

    expect($body)->toMatch('/name="response_format"[^\n]*\r\n(?:[^\r\n]+\r\n)*\r\n'.$format.'\r\n/')
        ->and($transcription->text)->toBe('Hello')
        ->and($transcription->language)->toBe($language)
        ->and($transcription->durationInSeconds)->toBe($duration)
        ->and($transcription->usage)->toBe($answer['usage'] ?? null);
})->with([
    'whisper-1' => [OpenAIAudioModel::Whisper1, 'verbose_json', ['text' => 'Hello', 'language' => 'english', 'duration' => 2.45, 'usage' => ['type' => 'duration', 'seconds' => 3]], 'english', 2.45],
    'gpt-transcribe' => [OpenAIAudioModel::GptTranscribe, 'json', ['text' => 'Hello', 'languages' => [['code' => 'en']], 'usage' => ['type' => 'duration', 'seconds' => 3]], null, null],
    'gpt-4o-transcribe' => [OpenAIAudioModel::Gpt4o, 'json', ['text' => 'Hello', 'usage' => ['type' => 'tokens', 'total_tokens' => 31, 'input_tokens' => 24, 'output_tokens' => 7]], null, null],
    'a server that says nothing of its usage' => [OpenAIAudioModel::Whisper1, 'verbose_json', ['text' => 'Hello', 'language' => 'english', 'duration' => 2.45], 'english', 2.45],
]);
