<?php

namespace Tests\Unit\Chat;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\Chat\ChatInterface;
use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\FunctionInfo\Parameter;
use LLPhant\Chat\LmStudioChat;
use LLPhant\Chat\Message;
use LLPhant\Chat\OllamaChat;
use LLPhant\LmStudioConfig;
use LLPhant\OllamaConfig;
use Tests\Integration\Chat\WeatherExample;

/**
 * @param  array<string, string>  $locationsById
 */
function isolatedToolResponse(string $provider, array $locationsById, string $text = ''): Response
{
    $calls = [];
    foreach ($locationsById as $id => $location) {
        $arguments = ['location' => $location];
        $calls[] = [
            'id' => $id,
            'type' => 'function',
            'function' => [
                'name' => 'currentWeatherForLocation',
                'arguments' => $provider === 'ollama' ? $arguments : json_encode($arguments, JSON_THROW_ON_ERROR),
            ],
        ];
    }
    $message = ['role' => 'assistant', 'content' => $text, 'tool_calls' => $calls];
    $body = $provider === 'ollama' ? ['message' => $message, 'done' => true] : ['choices' => [['message' => $message]]];

    return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
}

/**
 * @param  Response[]  $responses
 * @param  array<int, array<string, mixed>>  $history
 */
function isolatedToolChat(string $provider, array $responses, array &$history): ChatInterface
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack, 'base_uri' => 'https://tools.example.test/']);

    if ($provider === 'ollama') {
        $config = new OllamaConfig();
        $config->model = 'test';
        $chat = new OllamaChat($config);
        $chat->client = $client;

        return $chat;
    }

    return new LmStudioChat(new LmStudioConfig(model: 'test'), client: $client);
}

it('keeps repeated local tool calls independent', function (string $provider, bool $textPrompt) {
    $history = [];
    $chat = isolatedToolChat($provider, [isolatedToolResponse($provider, [
        'tool_venice' => 'Venice',
        'tool_paris' => 'Paris',
    ])], $history);
    $weather = new WeatherExample();
    $definition = new FunctionInfo('currentWeatherForLocation', $weather, 'weather', [new Parameter('location', 'string', 'city')]);
    $chat->addTool($definition);

    $calls = $textPrompt
        ? $chat->generateTextOrReturnFunctionToCall('weather in Venice and Paris?')
        : $chat->generateChatOrReturnFunctionToCall([Message::user('weather in Venice and Paris?')]);

    expect($calls)->toBeArray()->toHaveCount(2);
    expect($weather->lastMessage)->toBe('');
    expect($calls[0]->call())->toBe('Weather in Venice is sunny, temperature is 26 Celsius');
    expect($calls[1]->call())->toBe('Weather in Paris is sunny, temperature is 26 Celsius');
    if ($provider === 'lmstudio') {
        expect($calls[0]->getToolCallId())->toBe('tool_venice');
        expect($calls[1]->getToolCallId())->toBe('tool_paris');
    }
    expect($definition->getToolCallId())->toBeNull();
    expect(isset($definition->jsonArgs))->toBeFalse();
})->with(['Ollama' => 'ollama', 'LM Studio' => 'lmstudio'])->with(['text prompt' => true, 'chat messages' => false]);

it('keeps pending local tool calls unchanged after a later response', function (string $provider, bool $textPrompt) {
    $history = [];
    $chat = isolatedToolChat($provider, [
        isolatedToolResponse($provider, ['tool_venice' => 'Venice']),
        isolatedToolResponse($provider, ['tool_paris' => 'Paris']),
    ], $history);
    $weather = new WeatherExample();
    $definition = new FunctionInfo('currentWeatherForLocation', $weather, 'weather', [new Parameter('location', 'string', 'city')]);
    $definition->jsonArgs = '{"location":"original"}';
    $definition->setToolCallId('original_id');
    $chat->addFunction($definition);

    $first = $textPrompt
        ? $chat->generateTextOrReturnFunctionToCall('weather in Venice?')
        : $chat->generateChatOrReturnFunctionToCall([Message::user('weather in Venice?')]);
    $second = $textPrompt
        ? $chat->generateTextOrReturnFunctionToCall('weather in Paris?')
        : $chat->generateChatOrReturnFunctionToCall([Message::user('weather in Paris?')]);

    expect($first)->toBeArray()->toHaveCount(1);
    expect($second)->toBeArray()->toHaveCount(1);
    expect($weather->lastMessage)->toBe('');
    expect($first[0]->call())->toBe('Weather in Venice is sunny, temperature is 26 Celsius');
    expect($second[0]->call())->toBe('Weather in Paris is sunny, temperature is 26 Celsius');
    if ($provider === 'lmstudio') {
        expect($first[0]->getToolCallId())->toBe('tool_venice');
        expect($second[0]->getToolCallId())->toBe('tool_paris');
    }
    expect($definition->getToolCallId())->toBe('original_id');
    expect($definition->jsonArgs)->toBe('{"location":"original"}');
})->with(['Ollama' => 'ollama', 'LM Studio' => 'lmstudio'])->with(['text prompt' => true, 'chat messages' => false]);

it('answers each repeated LM Studio tool call in the automatic loop', function () {
    $history = [];
    $chat = isolatedToolChat('lmstudio', [
        isolatedToolResponse('lmstudio', ['tool_venice' => 'Venice', 'tool_paris' => 'Paris']),
        isolatedToolResponse('lmstudio', [], 'Both forecasts are ready.'),
    ], $history);
    $weather = new WeatherExample();
    $definition = new FunctionInfo('currentWeatherForLocation', $weather, 'weather', [new Parameter('location', 'string', 'city')]);
    $chat->addTool($definition);

    expect($chat->generateChat([Message::user('weather in Venice and Paris?')]))->toBe('Both forecasts are ready.');
    expect($history)->toHaveCount(2);
    $followUp = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
    expect(array_column($followUp['messages'][1]['tool_calls'], 'id'))->toBe(['tool_venice', 'tool_paris']);
    expect(array_column(array_slice($followUp['messages'], 2), 'tool_call_id'))->toBe(['tool_venice', 'tool_paris']);
    expect($followUp['messages'][2]['content'])->toBe('Weather in Venice is sunny, temperature is 26 Celsius');
    expect($followUp['messages'][3]['content'])->toBe('Weather in Paris is sunny, temperature is 26 Celsius');
    expect(isset($definition->jsonArgs))->toBeFalse();
});
