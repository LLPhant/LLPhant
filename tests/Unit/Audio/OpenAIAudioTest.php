<?php

declare(strict_types=1);

namespace Tests\Unit\Audio;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Http\Discovery\ClassDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use LLPhant\Audio\OpenAIAudio;
use LLPhant\Audio\OpenAIAudioModel;
use LLPhant\OpenAIConfig;
use Psr\Http\Client\ClientInterface;

/** Makes the discovery used by OpenAIAudio find a fake HTTP client. */
final class FakeClientStrategy implements DiscoveryStrategy
{
    public static ClientInterface $client;

    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => fn (): ClientInterface => self::$client]] : [];
    }
}

function audioConfig(string $model): OpenAIConfig
{
    return new OpenAIConfig(apiKey: 'test', url: 'https://api.openai.com/v1', model: $model);
}

beforeEach(function () {
    $this->strategies = [...ClassDiscovery::getStrategies()];
    ClassDiscovery::prependStrategy(FakeClientStrategy::class);
});

afterEach(function () {
    ClassDiscovery::setStrategies($this->strategies);
});

it('asks each model for a format it accepts and reads language and duration', function (OpenAIAudioModel $model, string $format, array $answer, string $language, array $languages, float $duration) {
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR))]));
    $stack->push(Middleware::history($sent));
    FakeClientStrategy::$client = new Client(['handler' => $stack]);

    $transcription = (new OpenAIAudio(audioConfig($model->value)))->transcribe(__FILE__);
    $body = (string) $sent[0]['request']->getBody();

    expect($body)->toMatch('/name="response_format"[^\n]*\r\n(?:[^\r\n]+\r\n)*\r\n'.$format.'\r\n/')
        ->and($transcription->text)->toBe('Hello')
        ->and($transcription->language)->toBe($language)
        ->and($transcription->languages)->toBe($languages)
        ->and($transcription->durationInSeconds)->toBe($duration);
})->with([
    'whisper-1' => [OpenAIAudioModel::Whisper1, 'verbose_json', ['text' => 'Hello', 'language' => 'english', 'duration' => 2.45, 'usage' => ['type' => 'duration', 'seconds' => 3]], 'english', ['english'], 2.45],
    'gpt-transcribe' => [OpenAIAudioModel::GptTranscribe, 'json', ['text' => 'Hello', 'languages' => [['code' => 'en']], 'usage' => ['type' => 'duration', 'seconds' => 3]], 'en', ['en'], 3.0],
    'gpt-4o-transcribe' => [OpenAIAudioModel::Gpt4o, 'json', ['text' => 'Hello', 'usage' => ['type' => 'tokens', 'total_tokens' => 31, 'input_tokens' => 24, 'output_tokens' => 7]], '', [], 0.0],
]);
