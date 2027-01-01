<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\FunctionInfo\Parameter;
use LLPhant\Chat\FunctionInfo\ToolCall;
use LLPhant\Chat\Message;
use LLPhant\Chat\OpenAIResponsesChat;
use LLPhant\Exception\HttpException;
use LLPhant\OpenAIConfig;

it('generates text through the Responses API', function () {
    $chat = new OpenAIResponsesChat();
    $chat->setSystemMessage('Whatever we ask you, you MUST answer "ok"');

    $response = $chat->generateText('what is one + one ?');

    expect(strtolower($response))->toStartWith('ok')
        ->and($chat->getTotalTokens())->toBeGreaterThan(0);
});

it('calls a tool and gives its result back to the model', function () {
    $chat = new OpenAIResponsesChat();
    $testFunction = new TestFunctionLLPhant();
    $chat->addTool(new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []));

    $response = $chat->generateText('What is the name of my favourite pet?');

    expect($response)->toContain($testFunction->getFavouritePetName())
        ->and($chat->functionsCalled)->toHaveCount(1);
});

it('runs two rounds of tool calls', function () {
    $chat = new OpenAIResponsesChat();
    $weatherExample = new WeatherExample();
    $testFunction = new TestFunctionLLPhant();
    $chat->addTool(new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []));
    $chat->addTool(new FunctionInfo(
        'currentWeatherForLocation',
        $weatherExample,
        'returns the current weather in the given location',
        [new Parameter('location', 'string', 'the name of the city')],
        [new Parameter('location', 'string', 'the name of the city')],
    ));
    $chat->setSystemMessage('Call one tool at a time. First get the name of the pet, then get the weather in the city with the same name as the pet.');

    $response = $chat->generateText('What is the weather in the city named like my favourite pet?');

    expect($response)->toContain('sunny')
        ->and(count($chat->functionsCalled))->toBeGreaterThanOrEqual(2)
        ->and(count($chat->argsLog))->toBeGreaterThanOrEqual(3);
});

it('runs a tool call without storing the response', function () {
    $config = new OpenAIConfig(modelOptions: ['store' => false]);
    $chat = new OpenAIResponsesChat($config);
    $testFunction = new TestFunctionLLPhant();
    $chat->addTool(new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []));

    $response = $chat->generateText('What is the name of my favourite pet?');

    expect($response)->toContain($testFunction->getFavouritePetName());
});

it('lets the developer call the tool and continue the chat', function () {
    $chat = new OpenAIResponsesChat();
    $testFunction = new TestFunctionLLPhant();
    $chat->addTool(new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []));

    $messages = [Message::user('What is the name of my favourite pet?')];
    $toolsToCall = $chat->generateChatOrReturnFunctionToCall($messages);

    expect($toolsToCall)->toBeArray();
    $tool = $toolsToCall[0];

    $messages[] = Message::assistantAskingTools(ToolCall::fromFunctionInfos($toolsToCall));
    $messages[] = Message::toolResult($tool->instance->{$tool->name}(), $tool->getToolCallId());

    $response = $chat->generateChatOrReturnFunctionToCall($messages);

    expect($response)->toBeString()
        ->and($response)->toContain($testFunction->getFavouritePetName());
});

it('streams text', function () {
    $chat = new OpenAIResponsesChat();

    $stream = $chat->generateChatStream([Message::user('Tell me the names of the first 5 roman emperors')]);

    expect($stream->getContents())->toContain('Caligula');
});

it('calls a tool while streaming', function () {
    $chat = new OpenAIResponsesChat();
    $testFunction = new TestFunctionLLPhant();
    $chat->addTool(new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []));

    $stream = $chat->generateChatStream([Message::user('What is the name of my favourite pet?')]);

    expect($stream->getContents())->toContain($testFunction->getFavouritePetName());
});

it('loads a deferred tool of a namespace through the tool search', function () {
    $chat = new OpenAIResponsesChat();
    $testFunction = new TestFunctionLLPhant();
    $weatherExample = new WeatherExample();
    $chat->addToolNamespace('pets', 'Tools that know the pets of the user.', [
        new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []),
    ]);
    $chat->addToolNamespace('weather', 'Tools that give weather information.', [
        new FunctionInfo('currentWeatherForLocation', $weatherExample, 'returns the current weather in the given location', [new Parameter('location', 'string', 'the name of the city')], [new Parameter('location', 'string', 'the name of the city')]),
    ]);

    $response = $chat->generateText('What is the name of my favourite pet?');

    $searches = array_filter($chat->argsLog[0]['tools'], static fn (array $tool): bool => $tool['type'] === 'tool_search');
    expect($response)->toContain($testFunction->getFavouritePetName())
        ->and($searches)->toHaveCount(1)
        ->and($chat->lastFunctionCalled?->name)->toBe('getFavouritePetName');
});

it('loads a deferred tool through the tool search without storing the response', function () {
    $chat = new OpenAIResponsesChat(new OpenAIConfig(modelOptions: ['store' => false]));
    $testFunction = new TestFunctionLLPhant();
    $chat->addToolNamespace('pets', 'Tools that know the pets of the user.', [
        new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []),
    ]);

    $response = $chat->generateText('What is the name of my favourite pet?');

    expect($response)->toContain($testFunction->getFavouritePetName())
        ->and($chat->argsLog)->toHaveCount(2)
        ->and($chat->argsLog[1])->not->toHaveKey('previous_response_id');
});

it('loads a deferred tool through the tool search while streaming', function () {
    $chat = new OpenAIResponsesChat();
    $testFunction = new TestFunctionLLPhant();
    $chat->addToolNamespace('pets', 'Tools that know the pets of the user.', [
        new FunctionInfo('getFavouritePetName', $testFunction, 'This function returns the name of the favourite pet of the user', []),
    ]);

    $stream = $chat->generateChatStream([Message::user('What is the name of my favourite pet?')]);

    expect($stream->getContents())->toContain($testFunction->getFavouritePetName())
        ->and($chat->functionsCalled)->toHaveCount(1);
});

it('reports errors correctly', function () {
    $config = new OpenAIConfig();
    $config->apiKey = 'fake key';
    $chat = new OpenAIResponsesChat($config);
    $chat->generateText('Hello!');
})->throws(HttpException::class, '401');
