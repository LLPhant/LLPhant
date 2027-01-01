<?php

namespace Tests\Unit\Chat;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\FunctionInfo\Parameter;
use LLPhant\Chat\FunctionInfo\ToolCall;
use LLPhant\Chat\Message;
use LLPhant\Chat\OpenAIResponsesChat;
use LLPhant\Chat\Vision\ImageQuality;
use LLPhant\Chat\Vision\ImageSource;
use LLPhant\Chat\Vision\VisionMessage;
use LLPhant\Exception\HttpException;
use LLPhant\OpenAIConfig;
use OpenAI;

/**
 * @param  array<int, array<string, mixed>>  $output
 */
function responsesApiAnswer(array $output, int $totalTokens = 10, string $id = 'resp_1', bool $store = true): string
{
    return json_encode([
        'id' => $id,
        'object' => 'response',
        'created_at' => 1741484430,
        'status' => 'completed',
        'model' => 'gpt-test',
        'output' => $output,
        'store' => $store,
        'parallel_tool_calls' => true,
        'tool_choice' => 'auto',
        'tools' => [],
        'usage' => [
            'input_tokens' => $totalTokens - 1,
            'input_tokens_details' => ['cached_tokens' => 0],
            'output_tokens' => 1,
            'output_tokens_details' => ['reasoning_tokens' => 0],
            'total_tokens' => $totalTokens,
        ],
    ], JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, mixed>
 */
function responsesTextItem(string $text): array
{
    return [
        'type' => 'message',
        'id' => 'msg_'.uniqid(),
        'status' => 'completed',
        'role' => 'assistant',
        'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
    ];
}

/**
 * @return array<string, mixed>
 */
function responsesFunctionCallItem(string $callId, string $name, string $arguments = '{}'): array
{
    return [
        'type' => 'function_call',
        'id' => 'fc_'.$callId,
        'call_id' => $callId,
        'name' => $name,
        'arguments' => $arguments,
        'status' => 'completed',
    ];
}

/**
 * @param  string[]  $bodies
 * @param  array<int, array<string, mixed>>  $history
 */
function responsesChat(array $bodies, array &$history, string $contentType = 'application/json'): OpenAIResponsesChat
{
    $mock = new MockHandler(array_map(
        static fn (string $body): Response => new Response(200, ['Content-Type' => $contentType], $body),
        $bodies
    ));
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push(Middleware::history($history));

    $config = new OpenAIConfig();
    $config->model = 'gpt-test';
    $config->client = OpenAI::factory()
        ->withApiKey('fake-key')
        ->withHttpClient(new GuzzleClient(['handler' => $handlerStack]))
        ->make();

    return new OpenAIResponsesChat($config);
}

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return array<string, mixed>
 */
function responsesRequestBody(array $history, int $index): array
{
    return json_decode((string) $history[$index]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * @param  array<int, array<string, mixed>>  $events
 */
function responsesSse(array $events): string
{
    return implode('', array_map(
        static fn (array $event): string => 'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n",
        $events
    ));
}

it('generates text through the responses endpoint', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('Hello')])], $history);
    $chat->setSystemMessage('Be brief');

    $response = $chat->generateText('Say hello');

    expect($response)->toBe('Hello')
        ->and((string) $history[0]['request']->getUri())->toEndWith('/responses');

    $body = responsesRequestBody($history, 0);
    expect($body['model'])->toBe('gpt-test')
        ->and($body['instructions'])->toBe('Be brief')
        ->and($body['input'])->toBe([['role' => 'user', 'content' => 'Say hello']])
        ->and($chat->getLastResponse()?->outputText)->toBe('Hello');
});

it('sends model options unchanged', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->setModelOption('max_output_tokens', 50);
    $chat->setModelOption('reasoning', ['effort' => 'low']);

    $chat->generateText('hi');

    $body = responsesRequestBody($history, 0);
    expect($body['max_output_tokens'])->toBe(50)
        ->and($body['reasoning'])->toBe(['effort' => 'low']);
});

it('sends tools in the flat format of the Responses API', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $tool = new FunctionInfo('getWeather', new class
    {
        public function getWeather(string $city): string
        {
            return 'sunny in '.$city;
        }
    }, 'Get the weather', [new Parameter('city', 'string', 'the city')], [new Parameter('city', 'string', 'the city')]);
    $chat->addTool($tool);
    $chat->requiredFunction = $tool;

    $chat->generateText('weather?');

    $body = responsesRequestBody($history, 0);
    expect($body['tools'])->toBe([[
        'type' => 'function',
        'name' => 'getWeather',
        'description' => 'Get the weather',
        'parameters' => [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string', 'description' => 'the city']],
            'required' => ['city'],
        ],
        'strict' => false,
    ]])
        ->and($body['tool_choice'])->toBe(['type' => 'function', 'name' => 'getWeather']);
});

it('loops over several rounds of tool calls and continues the stored responses', function () {
    $history = [];
    $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []];
    $chat = responsesChat([
        responsesApiAnswer([$reasoning, responsesFunctionCallItem('call_1', 'tool1')], 5, 'resp_1'),
        responsesApiAnswer([responsesFunctionCallItem('call_2', 'tool2', '{"value":"x"}')], 7, 'resp_2'),
        responsesApiAnswer([responsesTextItem('Final Answer')], 11, 'resp_3'),
    ], $history);

    $obj = new class
    {
        /** @var string[] */
        public array $calls = [];

        public function tool1(): string
        {
            $this->calls[] = 'tool1';

            return 'res1';
        }

        public function tool2(string $value): string
        {
            $this->calls[] = 'tool2:'.$value;

            return 'res2';
        }
    };
    $chat->addTool(new FunctionInfo('tool1', $obj, 'desc', []));
    $chat->addTool(new FunctionInfo('tool2', $obj, 'desc', [new Parameter('value', 'string', 'a value')]));

    $response = $chat->generateChat([Message::user('trigger tools')]);

    expect($response)->toBe('Final Answer')
        ->and($obj->calls)->toBe(['tool1', 'tool2:x'])
        ->and($chat->getTotalTokens())->toBe(23)
        ->and($chat->functionsCalled)->toHaveCount(2);

    $secondRequest = responsesRequestBody($history, 1);
    expect($secondRequest['previous_response_id'])->toBe('resp_1')
        ->and($secondRequest['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'res1']]);

    $thirdRequest = responsesRequestBody($history, 2);
    expect($thirdRequest['previous_response_id'])->toBe('resp_2')
        ->and($thirdRequest['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_2', 'output' => 'res2']]);
});

it('sends the output items back as input when the response is not stored', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'secret'],
            responsesFunctionCallItem('call_1', 'tool1'),
        ], store: false),
        responsesApiAnswer([responsesTextItem('done')], store: false),
    ], $history);
    $chat->setModelOption('store', false);
    $chat->addTool(new FunctionInfo('tool1', new class
    {
        public function tool1(): string
        {
            return 'res';
        }
    }, 'desc', []));

    expect($chat->generateText('go'))->toBe('done');

    $secondRequest = responsesRequestBody($history, 1);
    expect($secondRequest)->not->toHaveKey('previous_response_id')
        ->and($secondRequest['input'][0])->toBe(['role' => 'user', 'content' => 'go'])
        ->and($secondRequest['input'][1]['type'])->toBe('reasoning')
        ->and($secondRequest['input'][1]['encrypted_content'])->toBe('secret')
        ->and($secondRequest['input'][2]['call_id'])->toBe('call_1')
        ->and($secondRequest['input'][3])->toBe(['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'res']);
});

it('answers every tool call of a turn when one of the tools returns nothing', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([
            responsesFunctionCallItem('call_1', 'notify'),
            responsesFunctionCallItem('call_2', 'lookup'),
        ]),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);

    $obj = new class
    {
        public function notify(): void
        {
        }

        public function lookup(): string
        {
            return 'found';
        }
    };
    $chat->addTool(new FunctionInfo('notify', $obj, 'desc', []));
    $chat->addTool(new FunctionInfo('lookup', $obj, 'desc', []));

    expect($chat->generateText('go'))->toBe('done');

    $outputs = array_values(array_filter(
        responsesRequestBody($history, 1)['input'],
        static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'
    ));
    expect($outputs)->toBe([
        ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => ''],
        ['type' => 'function_call_output', 'call_id' => 'call_2', 'output' => 'found'],
    ]);
});

it('drops reasoning items without encrypted content when the response is not stored', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
            responsesFunctionCallItem('call_1', 'tool1'),
        ], store: false),
        responsesApiAnswer([responsesTextItem('done')], store: false),
    ], $history);
    $chat->setModelOption('store', false);
    $chat->addTool(new FunctionInfo('tool1', new class
    {
        public function tool1(): string
        {
            return 'res';
        }
    }, 'desc', []));

    $chat->generateText('go');

    $types = array_map(static fn (array $item): ?string => $item['type'] ?? null, responsesRequestBody($history, 1)['input']);
    expect($types)->toBe([null, 'function_call', 'function_call_output']);
});

it('returns the functions to call without calling them', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesFunctionCallItem('call_1', 'tool1', '{"value":"x"}')])], $history);
    $obj = new class
    {
        public bool $called = false;

        public function tool1(string $value): string
        {
            $this->called = true;

            return $value;
        }
    };
    $chat->addTool(new FunctionInfo('tool1', $obj, 'desc', [new Parameter('value', 'string', 'a value')]));

    $result = $chat->generateTextOrReturnFunctionToCall('go');

    expect($result)->toBeArray()
        ->and($result[0])->toBeInstanceOf(FunctionInfo::class)
        ->and($result[0]->name)->toBe('tool1')
        ->and($result[0]->jsonArgs)->toBe('{"value":"x"}')
        ->and($result[0]->getToolCallId())->toBe('call_1')
        ->and($obj->called)->toBeFalse();
});

it('converts tool calls, tool results and images of the chat history to input items', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $image = new ImageSource('https://example.com/cat.png');

    $chat->generateChat([
        Message::system('system'),
        Message::user('question'),
        Message::assistantAskingTools([new ToolCall('call_1', 'tool1', '{"a":1}')]),
        Message::toolResult('result', 'call_1'),
        Message::assistant('answer'),
        VisionMessage::fromImages([$image], 'what is this?'),
    ]);

    expect(responsesRequestBody($history, 0)['input'])->toBe([
        ['role' => 'system', 'content' => 'system'],
        ['role' => 'user', 'content' => 'question'],
        ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'tool1', 'arguments' => '{"a":1}'],
        ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'result'],
        ['role' => 'assistant', 'content' => 'answer'],
        ['role' => 'user', 'content' => [
            ['type' => 'input_text', 'text' => 'what is this?'],
            ['type' => 'input_image', 'image_url' => 'https://example.com/cat.png', 'detail' => 'auto'],
        ]],
    ]);
});

it('rejects tool results without a call id and function messages', function (Message $message) {
    $history = [];
    $chat = responsesChat([], $history);

    $chat->generateChat([$message]);
})->with([
    'tool result without call id' => [Message::toolResult('result')],
    'function message' => [Message::functionResult('result', 'tool1')],
])->throws(\InvalidArgumentException::class);

it('streams the text deltas and counts the tokens', function () {
    $history = [];
    $completed = json_decode(responsesApiAnswer([responsesTextItem('Hello world')], 12), true);
    $chat = responsesChat([responsesSse([
        ['type' => 'response.output_text.delta', 'content_index' => 0, 'delta' => 'Hello', 'item_id' => 'msg_1', 'output_index' => 0, 'sequence_number' => 1],
        ['type' => 'response.output_text.delta', 'content_index' => 0, 'delta' => '', 'item_id' => 'msg_1', 'output_index' => 0, 'sequence_number' => 2],
        ['type' => 'response.output_text.delta', 'content_index' => 0, 'delta' => ' world', 'item_id' => 'msg_1', 'output_index' => 0, 'sequence_number' => 3],
        ['type' => 'response.completed', 'response' => $completed, 'sequence_number' => 4],
    ])], $history, 'text/event-stream');

    $stream = $chat->generateStreamOfText('hi');

    expect($stream->getContents())->toBe('Hello world')
        ->and($chat->getTotalTokens())->toBe(12)
        ->and(responsesRequestBody($history, 0)['stream'])->toBeTrue();
});

it('keeps a "0" text delta when streaming', function () {
    $history = [];
    $completed = json_decode(responsesApiAnswer([responsesTextItem('0')]), true);
    $chat = responsesChat([responsesSse([
        ['type' => 'response.output_text.delta', 'content_index' => 0, 'delta' => '0', 'item_id' => 'msg_1', 'output_index' => 0, 'sequence_number' => 1],
        ['type' => 'response.completed', 'response' => $completed, 'sequence_number' => 2],
    ])], $history, 'text/event-stream');

    expect($chat->generateChatStream([Message::user('hi')])->getContents())->toBe('0');
});

it('calls the tools of a streamed response and answers with the follow-up', function () {
    $history = [];
    $completed = json_decode(responsesApiAnswer([responsesFunctionCallItem('call_1', 'tool1', '{"value":"x"}')]), true);
    $chat = responsesChat([
        responsesSse([
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_call_1', 'output_index' => 0, 'delta' => '{"value"', 'sequence_number' => 1],
            ['type' => 'response.completed', 'response' => $completed, 'sequence_number' => 2],
        ]),
        responsesApiAnswer([responsesTextItem('tool said x')]),
    ], $history, 'text/event-stream');
    $obj = new class
    {
        public function tool1(string $value): string
        {
            return $value;
        }
    };
    $chat->addTool(new FunctionInfo('tool1', $obj, 'desc', [new Parameter('value', 'string', 'a value')]));

    $stream = $chat->generateChatStream([Message::user('go')]);

    expect($stream->getContents())->toBe('tool said x')
        ->and($chat->functionsCalled)->toHaveCount(1)
        ->and($chat->getTotalTokens())->toBe(20);

    $secondRequest = responsesRequestBody($history, 1);
    expect($secondRequest['previous_response_id'])->toBe('resp_1')
        ->and($secondRequest)->not->toHaveKey('stream')
        ->and($secondRequest['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'x']]);
});

it('throws when the streamed response fails', function () {
    $history = [];
    $failed = json_decode(responsesApiAnswer([]), true);
    $failed['status'] = 'failed';
    $failed['error'] = ['code' => 'server_error', 'message' => 'boom'];
    $chat = responsesChat([responsesSse([
        ['type' => 'response.failed', 'response' => $failed, 'sequence_number' => 1],
    ])], $history, 'text/event-stream');

    $chat->generateStreamOfText('hi')->getContents();
})->throws(HttpException::class, 'boom');

it('sends deferred tools and namespaces with the hosted tool search', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $obj = new class
    {
        public function eager(): string
        {
            return 'eager';
        }

        public function deferred(): string
        {
            return 'deferred';
        }

        public function listOpenOrders(string $customerId): string
        {
            return 'orders of '.$customerId;
        }
    };
    $chat->addTool(new FunctionInfo('eager', $obj, 'always loaded', []));
    $chat->addDeferredTool(new FunctionInfo('deferred', $obj, 'loaded on demand', []));
    $chat->addToolNamespace('crm', 'CRM tools for customer lookup and order management.', [
        new FunctionInfo('listOpenOrders', $obj, 'List the open orders of a customer', [new Parameter('customerId', 'string', 'the customer id')]),
    ]);

    $chat->generateText('go');

    $tools = responsesRequestBody($history, 0)['tools'];
    expect($tools)->toHaveCount(4)
        ->and($tools[0]['name'])->toBe('eager')
        ->and($tools[0])->not->toHaveKey('defer_loading')
        ->and($tools[1]['name'])->toBe('deferred')
        ->and($tools[1]['defer_loading'])->toBeTrue()
        ->and($tools[2]['type'])->toBe('namespace')
        ->and($tools[2]['name'])->toBe('crm')
        ->and($tools[2]['description'])->toBe('CRM tools for customer lookup and order management.')
        ->and($tools[2]['tools'][0]['name'])->toBe('listOpenOrders')
        ->and($tools[2]['tools'][0]['defer_loading'])->toBeTrue()
        ->and($tools[3])->toBe(['type' => 'tool_search']);
});

it('does not turn on the tool search without deferred tools', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $obj = new class
    {
        public function lookup(): string
        {
            return 'x';
        }
    };
    $chat->addToolNamespace('crm', 'CRM tools', [new FunctionInfo('lookup', $obj, 'desc', [])], false);

    $chat->generateText('go');

    $tools = responsesRequestBody($history, 0)['tools'];
    expect($tools)->toHaveCount(1)
        ->and($tools[0]['type'])->toBe('namespace')
        ->and($tools[0]['tools'][0])->not->toHaveKey('defer_loading');
});

it('calls a tool that the model loaded through the tool search', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([
            ['type' => 'tool_search_call', 'id' => 'tsc_1', 'execution' => 'server', 'call_id' => null, 'status' => 'completed', 'arguments' => ['paths' => ['crm']]],
            ['type' => 'tool_search_output', 'id' => 'tso_1', 'execution' => 'server', 'call_id' => null, 'status' => 'completed', 'tools' => [[
                'type' => 'namespace',
                'name' => 'crm',
                'description' => 'CRM tools',
                'tools' => [[
                    'type' => 'function',
                    'name' => 'lookup',
                    'description' => 'desc',
                    'defer_loading' => true,
                    'strict' => false,
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                ]],
            ]]],
            [...responsesFunctionCallItem('call_1', 'lookup'), 'namespace' => 'crm'],
        ], id: 'resp_1'),
        responsesApiAnswer([responsesTextItem('found it')], id: 'resp_2'),
    ], $history);
    $billing = new class
    {
        public bool $called = false;

        public function lookup(): string
        {
            $this->called = true;

            return 'billing';
        }
    };
    $crm = new class
    {
        public function lookup(): string
        {
            return 'customer 42';
        }
    };
    $chat->addToolNamespace('billing', 'Billing tools', [new FunctionInfo('lookup', $billing, 'desc', [])]);
    $chat->addToolNamespace('crm', 'CRM tools', [new FunctionInfo('lookup', $crm, 'desc', [])]);

    expect($chat->generateText('find the customer'))->toBe('found it')
        ->and($billing->called)->toBeFalse();

    $secondRequest = responsesRequestBody($history, 1);
    expect($secondRequest['previous_response_id'])->toBe('resp_1')
        ->and($secondRequest['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'customer 42']]);
});

it('forces the required tool in the first request only', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'tool1')], id: 'resp_1'),
        responsesApiAnswer([responsesTextItem('done')], id: 'resp_2'),
    ], $history);
    $tool = new FunctionInfo('tool1', new class
    {
        public function tool1(): string
        {
            return 'res';
        }
    }, 'desc', []);
    $chat->addTool($tool);
    $chat->requiredFunction = $tool;

    expect($chat->generateText('go'))->toBe('done')
        ->and(responsesRequestBody($history, 0)['tool_choice'])->toBe(['type' => 'function', 'name' => 'tool1'])
        ->and(responsesRequestBody($history, 1))->not->toHaveKey('tool_choice');
});

it('sends an empty content for a message without content', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $message = new Message();
    $message->role = \LLPhant\Chat\Enums\ChatRole::User;

    $chat->generateChat([$message]);

    expect(responsesRequestBody($history, 0)['input'])->toBe([['role' => 'user', 'content' => '']]);
});

it('asks for the encrypted reasoning when the responses are not stored', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')], store: false)], $history);
    $chat->setModelOption('store', false);

    $chat->generateText('go');

    expect(responsesRequestBody($history, 0)['include'])->toBe(['reasoning.encrypted_content']);
});

it('keeps an include option of your own when the responses are not stored', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')], store: false)], $history);
    $chat->setModelOption('store', false);
    $chat->setModelOption('include', []);

    $chat->generateText('go');

    expect(responsesRequestBody($history, 0)['include'])->toBe([]);
});

it('sends hosted tools of the model options next to the LLPhant tools', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->setModelOption('tools', [['type' => 'web_search']]);
    $chat->addTool(new FunctionInfo('tool1', new class
    {
        public function tool1(): string
        {
            return 'res';
        }
    }, 'desc', []));

    $chat->generateText('go');

    $tools = responsesRequestBody($history, 0)['tools'];
    expect($tools)->toHaveCount(2)
        ->and($tools[0])->toBe(['type' => 'web_search'])
        ->and($tools[1]['name'])->toBe('tool1');
});

it('answers the tool calls of a conversation even when no tool returns anything', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'notify')], id: 'resp_1'),
        responsesApiAnswer([responsesTextItem('notified')], id: 'resp_2'),
    ], $history);
    $chat->setModelOption('conversation', 'conv_1');
    $chat->addTool(new FunctionInfo('notify', new class
    {
        public function notify(): void
        {
        }
    }, 'desc', []));

    expect($chat->generateText('go'))->toBe('notified')
        ->and(responsesRequestBody($history, 1)['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '']]);
});

it('stops the tool loop when no tool returns anything outside a conversation', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesFunctionCallItem('call_1', 'notify')])], $history);
    $chat->addTool(new FunctionInfo('notify', new class
    {
        public function notify(): void
        {
        }
    }, 'desc', []));

    expect($chat->generateText('go'))->toBe('')
        ->and($history)->toHaveCount(1)
        ->and($chat->functionsCalled)->toHaveCount(1);
});

it('continues a conversation without previous_response_id', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'tool1')], id: 'resp_1'),
        responsesApiAnswer([responsesTextItem('done')], id: 'resp_2'),
    ], $history);
    $chat->setModelOption('conversation', 'conv_1');
    $chat->addTool(new FunctionInfo('tool1', new class
    {
        public function tool1(): string
        {
            return 'res';
        }
    }, 'desc', []));

    expect($chat->generateText('go'))->toBe('done');

    $secondRequest = responsesRequestBody($history, 1);
    expect($secondRequest['conversation'])->toBe('conv_1')
        ->and($secondRequest)->not->toHaveKey('previous_response_id')
        ->and($secondRequest['input'])->toBe([['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'res']]);
});

it('does not run the tool calls of a response cut off by the token limit', function () {
    $history = [];
    $incomplete = json_decode(responsesApiAnswer([
        responsesFunctionCallItem('call_1', 'tool1', '{"value":"a"}'),
        [...responsesFunctionCallItem('call_2', 'tool1', '{"value":'), 'status' => 'incomplete'],
    ]), true);
    $incomplete['status'] = 'incomplete';
    $incomplete['incomplete_details'] = ['reason' => 'max_output_tokens'];
    $chat = responsesChat([json_encode($incomplete)], $history);
    $obj = new class
    {
        public bool $called = false;

        public function tool1(string $value): string
        {
            $this->called = true;

            return $value;
        }
    };
    $chat->addTool(new FunctionInfo('tool1', $obj, 'desc', [new Parameter('value', 'string', 'a value')]));

    expect($chat->generateText('go'))->toBe('')
        ->and($obj->called)->toBeFalse()
        ->and($history)->toHaveCount(1);
});

it('does not send an empty namespace', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->addToolNamespace('empty', 'nothing here', []);

    $chat->generateText('go');

    expect(responsesRequestBody($history, 0))->not->toHaveKey('tools');
});

it('sends the tools loaded by the tool search back intact when the response is not stored', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([
            ['type' => 'tool_search_call', 'id' => 'tsc_1', 'execution' => 'server', 'call_id' => null, 'status' => 'completed', 'arguments' => ['paths' => ['crm']]],
            ['type' => 'tool_search_output', 'id' => 'tso_1', 'execution' => 'server', 'call_id' => null, 'status' => 'completed', 'tools' => [
                [
                    'type' => 'namespace',
                    'name' => 'crm',
                    'description' => 'CRM tools',
                    'tools' => [[
                        'type' => 'function',
                        'name' => 'lookup',
                        'description' => null,
                        'defer_loading' => true,
                        'strict' => false,
                        'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                    ]],
                ],
                [
                    'type' => 'function',
                    'name' => 'eta',
                    'description' => 'eta',
                    'defer_loading' => true,
                    'strict' => false,
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                ],
            ]],
            [...responsesFunctionCallItem('call_1', 'lookup'), 'namespace' => 'crm'],
        ], store: false),
        responsesApiAnswer([responsesTextItem('done')], store: false),
    ], $history);
    $chat->setModelOption('store', false);
    $obj = new class
    {
        public function lookup(): string
        {
            return 'customer 42';
        }

        public function other(): string
        {
            return 'other';
        }

        public function eta(): string
        {
            return 'tomorrow';
        }
    };
    $chat->addToolNamespace('crm', 'CRM tools', [
        new FunctionInfo('lookup', $obj, 'Look up a customer', []),
        new FunctionInfo('other', $obj, 'Not loaded', []),
    ]);
    $chat->addDeferredTool(new FunctionInfo('eta', $obj, 'Shipping eta', []));

    expect($chat->generateText('go'))->toBe('done');

    $body = (string) $history[1]['request']->getBody();
    $input = responsesRequestBody($history, 1)['input'];
    $loadedTools = $input[2]['tools'];
    expect($input[1]['type'])->toBe('tool_search_call')
        ->and($input[2]['type'])->toBe('tool_search_output')
        ->and($loadedTools[0]['name'])->toBe('crm')
        ->and($loadedTools[0]['description'])->toBe('CRM tools')
        ->and($loadedTools[0]['tools'])->toHaveCount(1)
        ->and($loadedTools[0]['tools'][0]['name'])->toBe('lookup')
        ->and($loadedTools[0]['tools'][0]['description'])->toBe('Look up a customer')
        ->and($loadedTools[0]['tools'][0]['defer_loading'])->toBeTrue()
        ->and($loadedTools[1]['name'])->toBe('eta')
        ->and($loadedTools[1]['defer_loading'])->toBeTrue()
        ->and($body)->toContain('"properties":{}')
        ->and($body)->not->toContain('"properties":[]')
        ->and($input[3]['namespace'])->toBe('crm')
        ->and($input[4])->toBe(['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'customer 42']);
});

it('throws on an error event in the stream', function () {
    $history = [];
    $chat = responsesChat([responsesSse([
        ['type' => 'error', 'code' => 'server_error', 'message' => 'stream broke', 'param' => null, 'sequence_number' => 1],
    ])], $history, 'text/event-stream');

    $chat->generateStreamOfText('hi')->getContents();
})->throws(HttpException::class, 'stream broke');

it('keeps the streamed text of an incomplete response and counts its tokens', function () {
    $history = [];
    $incomplete = json_decode(responsesApiAnswer([responsesTextItem('Hel')], 6), true);
    $incomplete['status'] = 'incomplete';
    $incomplete['incomplete_details'] = ['reason' => 'max_output_tokens'];
    $chat = responsesChat([responsesSse([
        ['type' => 'response.output_text.delta', 'content_index' => 0, 'delta' => 'Hel', 'item_id' => 'msg_1', 'output_index' => 0, 'sequence_number' => 1],
        ['type' => 'response.incomplete', 'response' => $incomplete, 'sequence_number' => 2],
    ])], $history, 'text/event-stream');

    expect($chat->generateStreamOfText('hi')->getContents())->toBe('Hel')
        ->and($chat->getTotalTokens())->toBe(6)
        ->and($chat->getLastResponse()?->status)->toBe('incomplete');
});

it('throws an exception if the response failed', function (string $method) {
    $history = [];
    $failed = json_decode(responsesApiAnswer([], 7), true, 512, JSON_THROW_ON_ERROR);
    $failed['status'] = 'failed';
    $failed['error'] = ['code' => 'server_error', 'message' => 'The model crashed'];
    $chat = responsesChat([json_encode($failed, JSON_THROW_ON_ERROR)], $history);

    expect(fn () => $chat->{$method}('hi'))->toThrow(HttpException::class, 'The model crashed')
        ->and($chat->getLastResponse()?->status)->toBe('failed')
        ->and($chat->getTotalTokens())->toBe(7);
})->with(['generateText', 'generateTextOrReturnFunctionToCall']);

it('does not force a tool call of the tool_choice option in the follow-up requests', function (string|array $toolChoice, string|array|null $followUp) {
    $history = [];
    $chat = responsesChat([
        str_replace('"tool_choice":"auto"', '"tool_choice":'.json_encode($toolChoice, JSON_THROW_ON_ERROR), responsesApiAnswer([responsesFunctionCallItem('call_1', 'ping')])),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);
    $chat->setModelOption('tool_choice', $toolChoice);
    $chat->addTool(new FunctionInfo('ping', new class
    {
        public function ping(): string
        {
            return 'pong';
        }
    }, 'Pings', []));

    expect($chat->generateText('go'))->toBe('done')
        ->and(responsesRequestBody($history, 0)['tool_choice'])->toBe($toolChoice)
        ->and(responsesRequestBody($history, 1)['tool_choice'] ?? null)->toBe($followUp);
})->with([
    'required' => ['required', null],
    'auto' => ['auto', null],
    'none' => ['none', 'none'],
    'function' => [['type' => 'function', 'name' => 'ping'], null],
]);

it('does not add tool_search twice', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->setModelOption('tools', [['type' => 'tool_search']]);
    $chat->addDeferredTool(new FunctionInfo('ping', new class
    {
    }, 'Pings', []));
    $chat->generateText('go');

    expect(array_column(responsesRequestBody($history, 0)['tools'], 'type'))->toBe(['tool_search', 'function']);
});

function responsesPingTool(string $name = 'ping', mixed $return = 'pong'): FunctionInfo
{
    return new FunctionInfo($name, new class($return)
    {
        public function __construct(private readonly mixed $return)
        {
        }

        public function __call(string $name, array $arguments): mixed
        {
            return $this->return;
        }
    }, 'Pings', []);
}

it('joins the text parts of an answer without a separator', function () {
    $history = [];
    $item = responsesTextItem('{"a":"fo');
    $item['content'][] = ['type' => 'output_text', 'text' => 'o"}', 'annotations' => []];
    $chat = responsesChat([responsesApiAnswer([$item]), responsesApiAnswer([$item])], $history);

    expect($chat->generateText('hi'))->toBe('{"a":"foo"}')
        ->and($chat->generateTextOrReturnFunctionToCall('hi'))->toBe('{"a":"foo"}');
});

it('leaves the comments out if there is a final answer', function () {
    $history = [];
    $comment = [...responsesTextItem('I will search first.'), 'phase' => 'commentary'];
    $final = [...responsesTextItem('{"ok":true}'), 'phase' => 'final_answer'];
    $chat = responsesChat([responsesApiAnswer([$comment, $final]), responsesApiAnswer([$comment])], $history);

    expect($chat->generateText('hi'))->toBe('{"ok":true}')
        ->and($chat->generateText('hi'))->toBe('I will search first.');
});

it('throws an exception if the response is not finished', function () {
    $history = [];
    $chat = responsesChat([str_replace('"status":"completed"', '"status":"queued"', responsesApiAnswer([]))], $history);

    expect(fn () => $chat->generateText('hi'))->toThrow(HttpException::class, 'queued')
        ->and($chat->getLastResponse()?->id)->toBe('resp_1');
});

it('uses the model options of the config, but not for the model and the input', function () {
    $history = [];
    $client = (fn () => $this->client)->call(responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history));
    $chat = new OpenAIResponsesChat(new OpenAIConfig(model: 'gpt-test', client: $client, modelOptions: [
        'max_output_tokens' => 50, 'model' => 'other', 'input' => 'other',
    ]));
    $chat->generateText('hi');

    $body = responsesRequestBody($history, 0);
    expect($body['max_output_tokens'])->toBe(50)
        ->and($body['model'])->toBe('gpt-test')
        ->and($body['input'])->toBe([['role' => 'user', 'content' => 'hi']])
        ->and($body)->not->toHaveKey('include')
        ->and($chat->argsLog)->toHaveCount(1);
});

it('sends the instructions and the tools in the follow-up requests too', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'ping')]),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);
    $chat->setSystemMessage('Be brief');
    $chat->addTool(responsesPingTool());
    $chat->generateText('go');

    expect(responsesRequestBody($history, 1)['instructions'])->toBe('Be brief')
        ->and(responsesRequestBody($history, 1)['tools'])->toBe(responsesRequestBody($history, 0)['tools']);
});

it('does not force the required tool or send streaming options in the follow-up of a stream', function () {
    $history = [];
    $answer = json_decode(responsesApiAnswer([responsesFunctionCallItem('call_1', 'ping')]), true, 512, JSON_THROW_ON_ERROR);
    $handler = new MockHandler([
        new Response(200, ['Content-Type' => 'text/event-stream'], responsesSse([
            ['type' => 'response.completed', 'response' => $answer, 'sequence_number' => 1],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], responsesApiAnswer([responsesTextItem('done')])),
    ]);
    $stack = HandlerStack::create($handler);
    $stack->push(Middleware::history($history));
    $client = OpenAI::factory()->withApiKey('fake-key')->withHttpClient(new GuzzleClient(['handler' => $stack]))->make();
    $chat = new OpenAIResponsesChat(new OpenAIConfig(model: 'gpt-test', client: $client));
    $chat->requiredFunction = responsesPingTool();
    $chat->addTool($chat->requiredFunction);
    $chat->setModelOption('background', true);
    $chat->setModelOption('stream_options', ['include_obfuscation' => false]);

    expect($chat->generateStreamOfText('go')->getContents())->toBe('done')
        ->and(responsesRequestBody($history, 0))->toHaveKeys(['tool_choice', 'background', 'stream_options'])
        ->and(responsesRequestBody($history, 1))->not->toHaveKey('tool_choice')
        ->and(responsesRequestBody($history, 1))->not->toHaveKey('background')
        ->and(responsesRequestBody($history, 1))->not->toHaveKey('stream_options');
});

it('forgets the called functions when a new chat starts', function (string $method) {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'ping')]),
        responsesApiAnswer([responsesTextItem('done')]),
        responsesApiAnswer([responsesTextItem('bye')]),
    ], $history);
    $chat->addTool(responsesPingTool());
    $chat->generateText('go');

    expect($chat->functionsCalled)->toHaveCount(1)
        ->and($chat->lastFunctionCalled?->name)->toBe('ping');

    $chat->{$method}('and now');

    expect($chat->functionsCalled)->toBe([])
        ->and($chat->lastFunctionCalled)->toBeNull();
})->with(['generateText', 'generateTextOrReturnFunctionToCall', 'generateStreamOfText']);

it('keeps the items of all rounds when the responses are not stored', function (bool $echoedStore) {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'ping')], store: $echoedStore),
        responsesApiAnswer([responsesFunctionCallItem('call_2', 'ping')], store: $echoedStore),
        responsesApiAnswer([responsesTextItem('done')], store: $echoedStore),
    ], $history);
    $chat->setModelOption('store', false);
    $chat->addTool(responsesPingTool('ping', ['a' => 1]));
    $chat->generateText('go');

    $body = responsesRequestBody($history, 2);
    expect($body)->not->toHaveKey('previous_response_id')
        ->and(array_column($body['input'], 'call_id'))->toBe(['call_1', 'call_1', 'call_2', 'call_2'])
        ->and($body['input'][2]['output'])->toBe('{"a":1}');
})->with([false, true]);

it('calls deferred tools and namespace tools that come without a namespace', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'deferred'), responsesFunctionCallItem('call_2', 'grouped')]),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);
    $chat->addDeferredTool(responsesPingTool('deferred'));
    $chat->addToolNamespace('group', 'Group', [responsesPingTool('grouped')]);
    $chat->generateText('go');

    expect(array_map(fn ($called): string => $called->definition->name, $chat->functionsCalled))->toBe(['deferred', 'grouped']);
});

it('returns the function of the namespace the model asked for', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([[...responsesFunctionCallItem('call_1', 'find'), 'namespace' => 'second']]),
    ], $history);
    $second = responsesPingTool('find');
    $chat->addToolNamespace('first', 'First', [responsesPingTool('find')]);
    $chat->addToolNamespace('second', 'Second', [$second]);

    expect($chat->generateTextOrReturnFunctionToCall('go')[0]->instance)->toBe($second->instance);
});

it('replaces tools and namespaces', function (string $method) {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->addTool(responsesPingTool('old'));
    $chat->addDeferredTool(responsesPingTool('deferred'));
    $chat->addToolNamespace('group', 'Old', [responsesPingTool('old')]);
    $chat->addToolNamespace('group', 'New', [responsesPingTool('grouped')]);
    $chat->{$method}([responsesPingTool('new')]);
    $chat->generateText('go');

    $tools = responsesRequestBody($history, 0)['tools'];
    expect(array_map(fn (array $tool): string => $tool['name'] ?? $tool['type'], $tools))->toBe(['new', 'deferred', 'group', 'tool_search'])
        ->and($tools[2]['description'])->toBe('New');
})->with(['setTools', 'setFunctions']);

it('sends the detail level of an image', function () {
    $history = [];
    $chat = responsesChat([responsesApiAnswer([responsesTextItem('ok')])], $history);
    $chat->generateChat([VisionMessage::fromImages([new ImageSource('https://example.com/a.png', ImageQuality::Low)], 'What is it?')]);

    expect(responsesRequestBody($history, 0)['input'][0]['content'][1]['detail'])->toBe('low');
});

it('finds the right tool when the tool arrays share a key', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([responsesFunctionCallItem('call_1', 'search'), responsesFunctionCallItem('call_2', 'ping')]),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);
    $chat->setTools(['a' => responsesPingTool('search', 'top'), 'b' => responsesPingTool('ping')]);
    $chat->addToolNamespace('crm', 'CRM', ['a' => responsesPingTool('search', 'crm'), 'b' => responsesPingTool('other')], false);
    $chat->generateText('go');

    expect(array_column(responsesRequestBody($history, 1)['input'], 'output'))->toBe(['top', 'pong']);
});

it('calls a deferred tool that has the name of a namespace', function () {
    $history = [];
    $chat = responsesChat([
        responsesApiAnswer([[...responsesFunctionCallItem('call_1', 'search'), 'namespace' => 'search']]),
        responsesApiAnswer([responsesTextItem('done')]),
    ], $history);
    $chat->addDeferredTool(responsesPingTool('search'));
    $chat->addToolNamespace('search', 'Search', [responsesPingTool('ping')]);

    expect($chat->generateText('go'))->toBe('done')
        ->and($chat->functionsCalled)->toHaveCount(1);
});
