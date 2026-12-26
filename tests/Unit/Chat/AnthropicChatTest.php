<?php

namespace Tests\Unit\Chat;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\AnthropicConfig;
use LLPhant\Chat\AnthropicChat;
use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\FunctionInfo\Parameter;
use LLPhant\Chat\Message;
use Psr\Http\Message\StreamInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\Integration\Chat\WeatherExample;

const ANTHROPIC_FAKE_JSON_ANSWER = <<<'JSON'
{
  "content": [
    {
      "text": "Hi! My name is Claude.",
      "type": "text"
    }
  ],
  "id": "msg_013Zva2CMHLNnXjNJJKqJ2EF",
  "model": "claude-3-5-sonnet-20240620",
  "role": "assistant",
  "stop_reason": "end_turn",
  "stop_sequence": null,
  "type": "message",
  "usage": {
    "input_tokens": 10,
    "output_tokens": 25
  }
}
JSON;

const ANTROPIC_FAKE_STREAM_ANSWER = <<<'TXT'
event: message_start
data: {"type": "message_start", "message": {"id": "msg_1nZdL29xx5MUA1yADyHTEsnR8uuvGzszyY", "type": "message", "role": "assistant", "content": [], "model": "claude-3-5-sonnet-20240620", "stop_reason": null, "stop_sequence": null, "usage": {"input_tokens": 25, "output_tokens": 1}}}

event: content_block_start
data: {"type": "content_block_start", "index": 0, "content_block": {"type": "text", "text": ""}}

event: ping
data: {"type": "ping"}

event: content_block_delta
data: {"type": "content_block_delta", "index": 0, "delta": {"type": "text_delta", "text": "Hello"}}

event: content_block_delta
data: {"type": "content_block_delta", "index": 0, "delta": {"type": "text_delta", "text": "!"}}

event: content_block_stop
data: {"type": "content_block_stop", "index": 0}

event: message_delta
data: {"type": "message_delta", "delta": {"stop_reason": "end_turn", "stop_sequence":null}, "usage": {"output_tokens": 15}}

event: message_stop
data: {"type": "message_stop"}
TXT;

function anthropicChatWithFakeHttpConnection(string $body, ?LoggerInterface $logger = null): AnthropicChat
{
    $mock = new MockHandler([
        new Response(200, [], $body),
    ]);
    $handlerStack = HandlerStack::create($mock);
    $client = new Client(['handler' => $handlerStack]);

    $config = new AnthropicConfig(client: $client);

    return new AnthropicChat($config, $logger);
}

it('generates a text', function () {
    $logger = new class extends AbstractLogger
    {
        public array $logs = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
        }
    };

    $anthropicChat = anthropicChatWithFakeHttpConnection(ANTHROPIC_FAKE_JSON_ANSWER, $logger);
    $response = $anthropicChat->generateText('this is the prompt question');
    expect($response)->toBe('Hi! My name is Claude.');
    expect($anthropicChat->getTotalTokens())->toBe(35);
    expect($logger->logs)->toHaveCount(1);
    expect(array_map(fn ($l) => $l['message'], $logger->logs))->toBe(['Calling POST v1/messages']);
    expect(array_map(fn ($l) => $l['level'], $logger->logs))->toBe(['debug']);
});

it('generates a chat', function () {
    $response = anthropicChatWithFakeHttpConnection(ANTHROPIC_FAKE_JSON_ANSWER)->generateChat([Message::user('this is the prompt question')]);
    expect($response)->toBe('Hi! My name is Claude.');
});

it('uses the configured base URL and API version', function () {
    $historyContainer = [];
    $handlerStack = HandlerStack::create(new MockHandler([
        new Response(200, [], ANTHROPIC_FAKE_JSON_ANSWER),
    ]));
    $handlerStack->push(Middleware::history($historyContainer));
    $client = new Client(['handler' => $handlerStack]);
    $config = new AnthropicConfig(
        client: $client,
        url: 'https://gateway.example/',
        apiVersion: '2024-01-01',
    );

    (new AnthropicChat($config))->generateText('this is the prompt question');

    expect((string) $historyContainer[0]['request']->getUri())->toBe('https://gateway.example/v1/messages');
    expect($historyContainer[0]['request']->getHeaderLine('anthropic-version'))->toBe('2024-01-01');
});

it('uses the default base URL and API version', function () {
    $historyContainer = [];
    $handlerStack = HandlerStack::create(new MockHandler([
        new Response(200, [], ANTHROPIC_FAKE_JSON_ANSWER),
    ]));
    $handlerStack->push(Middleware::history($historyContainer));
    $client = new Client(['handler' => $handlerStack]);

    (new AnthropicChat(new AnthropicConfig(client: $client)))->generateText('this is the prompt question');

    expect((string) $historyContainer[0]['request']->getUri())->toBe('https://api.anthropic.com/v1/messages');
    expect($historyContainer[0]['request']->getHeaderLine('anthropic-version'))->toBe('2023-06-01');
});

it('returns a stream response using generateStreamOfText()', function () {
    $anthropicChat = anthropicChatWithFakeHttpConnection(ANTROPIC_FAKE_STREAM_ANSWER);
    $response = $anthropicChat->generateStreamOfText('this is the prompt question');
    expect($response)->toBeInstanceof(StreamInterface::class)->and($response->__toString())->toBe('Hello!');
    expect($anthropicChat->getTotalTokens())->toBe(15);
});

it('returns a stream response using generateChatStream()', function () {
    $response = anthropicChatWithFakeHttpConnection(ANTROPIC_FAKE_STREAM_ANSWER)->generateChatStream([Message::user('here the question')]);
    expect($response)->toBeInstanceof(StreamInterface::class)->and($response->__toString())->toBe('Hello!');
});

it('stops at tool call in generateChatOrReturnFunctionToCall', function () {
    $anthropicAnswerWithTool = <<<'JSON'
    {
      "content": [
        {
          "id": "tool_123",
          "input": {
            "location": "Venice"
          },
          "name": "currentWeatherForLocation",
          "type": "tool_use"
        }
      ],
      "id": "msg_123",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "tool_use",
      "type": "message",
      "usage": {
        "input_tokens": 10,
        "output_tokens": 25
      }
    }
    JSON;

    $anthropicChat = anthropicChatWithFakeHttpConnection($anthropicAnswerWithTool);

    $weatherExample = new WeatherExample();
    $function = new FunctionInfo(
        'currentWeatherForLocation',
        $weatherExample,
        'description',
        [new Parameter('location', 'string', 'desc')]
    );
    $anthropicChat->addFunction($function);

    $result = $anthropicChat->generateChatOrReturnFunctionToCall([Message::user('weather in Venice?')]);

    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(FunctionInfo::class);
    expect($result[0]->name)->toBe('currentWeatherForLocation');
    // It should NOT have executed the function
    expect($weatherExample->lastMessage)->toBe('');
});

it('stops at tool call in generateTextOrReturnFunctionToCall', function () {
    $anthropicAnswerWithTool = <<<'JSON'
    {
      "content": [
        {
          "id": "tool_123",
          "input": {
            "location": "Venice"
          },
          "name": "currentWeatherForLocation",
          "type": "tool_use"
        }
      ],
      "id": "msg_123",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "tool_use",
      "type": "message",
      "usage": {
        "input_tokens": 10,
        "output_tokens": 25
      }
    }
    JSON;

    $anthropicChat = anthropicChatWithFakeHttpConnection($anthropicAnswerWithTool);

    $weatherExample = new WeatherExample();
    $function = new FunctionInfo(
        'currentWeatherForLocation',
        $weatherExample,
        'description',
        [new Parameter('location', 'string', 'desc')]
    );
    $anthropicChat->addFunction($function);

    $result = $anthropicChat->generateTextOrReturnFunctionToCall('weather in Venice?');

    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(FunctionInfo::class);
    expect($result[0]->name)->toBe('currentWeatherForLocation');
    // It should NOT have executed the function
    expect($weatherExample->lastMessage)->toBe('');
});

/**
 * @param  array<string, string>  $locationsById
 */
function anthropicWeatherToolResponse(array $locationsById): string
{
    $response = json_decode(ANTHROPIC_FAKE_JSON_ANSWER, true, 512, JSON_THROW_ON_ERROR);
    $response['content'] = [];
    $response['stop_reason'] = 'tool_use';

    foreach ($locationsById as $id => $location) {
        $response['content'][] = [
            'type' => 'tool_use',
            'id' => $id,
            'name' => 'currentWeatherForLocation',
            'input' => ['location' => $location],
        ];
    }

    return json_encode($response, JSON_THROW_ON_ERROR);
}

it('keeps the arguments and id of each repeated Anthropic tool call', function (bool $textPrompt) {
    $chat = anthropicChatWithFakeHttpConnection(anthropicWeatherToolResponse([
        'tool_venice' => 'Venice',
        'tool_paris' => 'Paris',
    ]));
    $weather = new WeatherExample();
    $definition = new FunctionInfo(
        'currentWeatherForLocation',
        $weather,
        'description',
        [new Parameter('location', 'string', 'desc')]
    );
    $chat->addTool($definition);

    $calls = $textPrompt
        ? $chat->generateTextOrReturnFunctionToCall('weather in Venice and Paris?')
        : $chat->generateChatOrReturnFunctionToCall([Message::user('weather in Venice and Paris?')]);

    expect($calls)->toBeArray()->toHaveCount(2);
    expect($weather->lastMessage)->toBe('');
    expect($calls[0]->getToolCallId())->toBe('tool_venice');
    expect($calls[1]->getToolCallId())->toBe('tool_paris');
    expect($calls[0]->call())->toBe('Weather in Venice is sunny, temperature is 26 Celsius');
    expect($calls[1]->call())->toBe('Weather in Paris is sunny, temperature is 26 Celsius');
    expect($definition->getToolCallId())->toBeNull();
    expect(isset($definition->jsonArgs))->toBeFalse();
})->with(['text prompt' => true, 'chat messages' => false]);

it('keeps a pending Anthropic tool call unchanged after the next response', function (bool $textPrompt) {
    $mock = new MockHandler([
        new Response(200, [], anthropicWeatherToolResponse(['tool_venice' => 'Venice'])),
        new Response(200, [], anthropicWeatherToolResponse(['tool_paris' => 'Paris'])),
    ]);
    $chat = new AnthropicChat(new AnthropicConfig(client: new Client(['handler' => HandlerStack::create($mock)])));
    $weather = new WeatherExample();
    $definition = new FunctionInfo(
        'currentWeatherForLocation',
        $weather,
        'description',
        [new Parameter('location', 'string', 'desc')]
    );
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
    expect($first[0]->getToolCallId())->toBe('tool_venice');
    expect($second[0]->getToolCallId())->toBe('tool_paris');
    expect($first[0]->call())->toBe('Weather in Venice is sunny, temperature is 26 Celsius');
    expect($second[0]->call())->toBe('Weather in Paris is sunny, temperature is 26 Celsius');
    expect($definition->getToolCallId())->toBe('original_id');
    expect($definition->jsonArgs)->toBe('{"location":"original"}');
})->with(['text prompt' => true, 'chat messages' => false]);

it('serializes empty tool input as object in recursive anthropic calls', function () {
    $firstAnswer = <<<'JSON'
    {
      "content": [
        {
          "type": "text",
          "text": "Let me check that for you."
        },
        {
          "id": "tool_123",
          "input": {},
          "name": "getItemList",
          "type": "tool_use"
        }
      ],
      "id": "msg_123",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "tool_use",
      "type": "message",
      "usage": {
        "input_tokens": 10,
        "output_tokens": 25
      }
    }
    JSON;

    $secondAnswer = <<<'JSON'
    {
      "content": [
        {
          "type": "text",
          "text": "The oldest wine is Barolo riserva 2015."
        }
      ],
      "id": "msg_124",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "end_turn",
      "type": "message",
      "usage": {
        "input_tokens": 20,
        "output_tokens": 12
      }
    }
    JSON;

    $historyContainer = [];
    $history = Middleware::history($historyContainer);
    $mock = new MockHandler([
        new Response(200, [], $firstAnswer),
        new Response(200, [], $secondAnswer),
    ]);
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push($history);
    $client = new Client(['handler' => $handlerStack]);

    $config = new AnthropicConfig(client: $client);
    $chat = new AnthropicChat($config);

    $itemListObject = new class
    {
        public function getItemList(): array
        {
            return ['Barolo riserva 2015', 'Brunello di Montalcino 2020'];
        }
    };
    $chat->addFunction(new FunctionInfo('getItemList', $itemListObject, 'Get a list of items from my warehouse', []));

    $chat->generateText('What is the oldest wine I have in my warehouse?');

    expect($historyContainer)->toHaveCount(2);

    $secondRequestBody = (string) $historyContainer[1]['request']->getBody();
    $secondRequestPayload = json_decode($secondRequestBody, true, 512, JSON_THROW_ON_ERROR);
    expect($secondRequestPayload['messages'][1]['content'][1]['input'])->toBeArray()->toBeEmpty();
    expect($secondRequestBody)->toContain('"input":{}');
});

it('counts the tokens of every turn of a tool call loop in getTotalTokens', function () {
    $firstAnswer = <<<'JSON'
    {
      "content": [
        {
          "id": "tool_123",
          "input": {"location": "Venice"},
          "name": "currentWeatherForLocation",
          "type": "tool_use"
        }
      ],
      "id": "msg_123",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "tool_use",
      "type": "message",
      "usage": {
        "input_tokens": 10,
        "output_tokens": 25
      }
    }
    JSON;

    $secondAnswer = <<<'JSON'
    {
      "content": [
        {
          "type": "text",
          "text": "It is sunny in Venice."
        }
      ],
      "id": "msg_124",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "end_turn",
      "type": "message",
      "usage": {
        "input_tokens": 20,
        "output_tokens": 12
      }
    }
    JSON;

    $mock = new MockHandler([
        new Response(200, [], $firstAnswer),
        new Response(200, [], $secondAnswer),
    ]);
    $anthropicChat = new AnthropicChat(new AnthropicConfig(client: new Client(['handler' => HandlerStack::create($mock)])));
    $anthropicChat->addFunction(new FunctionInfo(
        'currentWeatherForLocation',
        new WeatherExample(),
        'description',
        [new Parameter('location', 'string', 'desc')]
    ));

    $anthropicChat->generateChat([Message::user('weather in Venice?')]);

    expect($anthropicChat->getTotalTokens())->toBe(10 + 25 + 20 + 12);
});

it('counts the tokens of a response that returns a function to call in getTotalTokens', function () {
    $answerWithTool = <<<'JSON'
    {
      "content": [
        {
          "id": "tool_123",
          "input": {"location": "Venice"},
          "name": "currentWeatherForLocation",
          "type": "tool_use"
        }
      ],
      "id": "msg_123",
      "model": "claude-3",
      "role": "assistant",
      "stop_reason": "tool_use",
      "type": "message",
      "usage": {
        "input_tokens": 10,
        "output_tokens": 25
      }
    }
    JSON;

    $anthropicChat = anthropicChatWithFakeHttpConnection($answerWithTool);
    $anthropicChat->addFunction(new FunctionInfo(
        'currentWeatherForLocation',
        new WeatherExample(),
        'description',
        [new Parameter('location', 'string', 'desc')]
    ));

    $anthropicChat->generateChatOrReturnFunctionToCall([Message::user('weather in Venice?')]);

    expect($anthropicChat->getTotalTokens())->toBe(10 + 25);
});

/**
 * @return array<string, mixed>
 */
function anthropicRequestBody(bool $promptCaching, callable $setup): array
{
    $historyContainer = [];
    $handlerStack = HandlerStack::create(new MockHandler([
        new Response(200, [], ANTHROPIC_FAKE_JSON_ANSWER),
    ]));
    $handlerStack->push(Middleware::history($historyContainer));
    $config = new AnthropicConfig(
        client: new Client(['handler' => $handlerStack]),
        promptCaching: $promptCaching,
    );
    $chat = new AnthropicChat($config);
    $setup($chat);
    $chat->generateText('this is the prompt question');

    return json_decode((string) $historyContainer[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
}

function anthropicCachingSetup(AnthropicChat $chat): void
{
    $chat->setSystemMessage('You are a helpful assistant.');
    $chat->addTool(new FunctionInfo('first', new WeatherExample(), 'first tool', [new Parameter('city', 'string', 'a city')]));
    $chat->addTool(new FunctionInfo('second', new WeatherExample(), 'second tool', [new Parameter('city', 'string', 'a city')]));
}

it('marks the system message and the last tool as cacheable when prompt caching is enabled', function () {
    $body = anthropicRequestBody(true, anthropicCachingSetup(...));

    expect($body['system'])->toBe([[
        'type' => 'text',
        'text' => 'You are a helpful assistant.',
        'cache_control' => ['type' => 'ephemeral'],
    ]]);
    expect($body['tools'])->toHaveCount(2);
    expect($body['tools'][0])->not->toHaveKey('cache_control');
    expect($body['tools'][1]['cache_control'])->toBe(['type' => 'ephemeral']);
});

it('does not send cache breakpoints by default', function () {
    $body = anthropicRequestBody(false, anthropicCachingSetup(...));

    expect($body['system'])->toBe('You are a helpful assistant.');
    expect($body['tools'][0])->not->toHaveKey('cache_control');
    expect($body['tools'][1])->not->toHaveKey('cache_control');
});

it('keeps requests valid with prompt caching and neither system message nor tools', function () {
    $body = anthropicRequestBody(true, fn () => null);

    expect($body)->not->toHaveKey('system');
    expect($body['tools'])->toBe([]);
});
