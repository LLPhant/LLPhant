<?php

declare(strict_types=1);

namespace Tests\Unit\Tool;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\Chat\FunctionInfo\FunctionBuilder;
use LLPhant\Chat\FunctionInfo\ToolFormatter;
use LLPhant\Tool\ContextSearch;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

it('invokes Context search through the native tool boundary with Highlights and source URLs', function (): void {
    $history = [];
    $handler = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
        'results' => [['title' => 'Example', 'url' => 'https://example.com', 'description' => 'Summary',
            'highlights' => ['code' => 'SUCCESS', 'highlights' => ['Relevant passage']]]],
    ], JSON_THROW_ON_ERROR))]));
    $handler->push(Middleware::history($history));
    $search = new ContextSearch('test-secret', client: new Client(['handler' => $handler, 'timeout' => 7]));
    $function = FunctionBuilder::buildFunctionInfo($search, 'search');
    $schema = ToolFormatter::formatOneToolToOpenAI($function);
    expect(array_keys($schema['function']['parameters']['properties']))->toBe(['query', 'numResults']);
    expect($schema['function']['parameters']['required'])->toBe(['query']);
    expect(json_encode($schema))->not->toContain('test-secret');
    $function->setToolCallId('context-search');
    $function->jsonArgs = '{"query":"example"}';
    $messages = $function->callAndReturnAsOpenAIMessages();
    expect($messages[1]->content)->toContain('https://example.com', 'Highlights: Relevant passage');
    expect($messages[1]->content)->not->toContain('Summary');
    expect($search->wasSuccessful)->toBeTrue();
    expect($search->lastResponse)->toBe($messages[1]->content);
    $request = $history[0]['request'];
    expect((string) $request->getUri())->toBe('https://api.context.dev/v1/web/search');
    expect($request->getHeaderLine('Content-Type'))->toBe('application/json');
    expect($request->getHeaderLine('Authorization'))->toBe('Bearer test-secret');
    expect(json_decode((string) $request->getBody(), true))->toBe([
        'query' => 'example', 'numResults' => 5, 'highlightsOptions' => ['enabled' => true],
    ]);
    expect($history[0]['options']['timeout'])->toBe(7);
    expect($history[0]['options']['allow_redirects'])->toBeFalse();
});

it('reports oversized JSON returned by a PSR-18 client', function (): void {
    $client = new class implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], str_pad('{"results":[]}', 2_097_153));
        }
    };
    $search = new ContextSearch('test-secret', client: $client);
    expect(fn () => $search->search('example'))->toThrow(\RuntimeException::class, 'Context search response exceeded the size limit.');
});

it('labels unavailable Highlights as a search summary', function (?array $highlights): void {
    $response = ['results' => [['title' => 'Example', 'url' => 'https://example.com',
        'description' => 'Search snippet', 'highlights' => $highlights]]];
    $client = new Client(['handler' => new MockHandler([new Response(200, [], json_encode($response))])]);
    $answer = (new ContextSearch('test-secret', client: $client))->search('example');
    expect($answer)->toContain('Search summary: Search snippet');
    expect($answer)->not->toContain('Highlights:');
})->with([[null], [['code' => 'FETCH_FAILED']], [['code' => 'FUTURE_STATUS']]]);

it('preserves empty native tool responses without stale success state', function (): void {
    $client = new Client(['handler' => new MockHandler([
        new Response(200, [], '{"results":[]}'), new Response(500, [], 'provider failure'),
    ])]);
    $search = new ContextSearch('test-secret', client: $client);
    $function = FunctionBuilder::buildFunctionInfo($search, 'search');
    $function->setToolCallId('empty');
    $function->jsonArgs = '{"query":"example"}';
    expect($function->callAndReturnAsOpenAIMessages()[1]->content)->toBe('');
    expect($search->wasSuccessful)->toBeTrue();
    expect(fn () => $function->call())->toThrow(\RuntimeException::class);
    expect($search->wasSuccessful)->toBeFalse();
    expect($search->lastResponse)->toBe('');
});

it('rejects malformed or partial provider responses', function (string $body): void {
    $client = new Client(['handler' => new MockHandler([new Response(200, [], $body)])]);
    $search = new ContextSearch('test-secret', client: $client);
    expect(fn () => $search->search('example'))->toThrow(\RuntimeException::class);
    expect($search->wasSuccessful)->toBeFalse();
    expect($search->lastResponse)->toBe('');
})->with([
    'not json', '{}', '{"results":{}}', '{"results":[],"partial":true}',
    '{"results":[],"partial":"false"}', '{"results":[null]}',
    '{"results":[{"title":1,"url":"https://example.com"}]}',
    '{"results":[{"title":"Example","url":"javascript:alert(1)"}]}',
    '{"results":[{"title":"Example","url":"https://example.com","highlights":{}}]}',
    '{"results":[{"title":"Example","url":"https://example.com","highlights":{"code":"SUCCESS","highlights":[1]}}]}',
]);

it('rejects invalid input before making a request', function (string $query, int $count): void {
    $search = new ContextSearch('test-secret', client: new Client(['handler' => new MockHandler([])]));
    expect(fn () => $search->search($query, $count))->toThrow(\InvalidArgumentException::class);
    expect($search->wasSuccessful)->toBeFalse();
})->with([['', 5], ['  ', 5], [str_repeat('a', 501), 5], ['example', 0], ['example', 101]]);

it('rejects missing or invalid credentials at invocation before making a request', function (string $key): void {
    $search = new ContextSearch($key, client: new Client(['handler' => new MockHandler([])]));
    expect(fn () => $search->search('example'))->toThrow(\InvalidArgumentException::class);
    expect($search->wasSuccessful)->toBeFalse();
})->with(['', ' ', "secret\r\nheader"]);

it('does not retain credential-bearing provider errors in exception chains', function (int $status): void {
    $secret = 'synthetic-"secret\\value';
    $client = new Client(['handler' => new MockHandler([new Response($status, [], json_encode(['error' => $secret]))])]);
    $search = new ContextSearch($secret, client: $client);
    try {
        $search->search('example');
        test()->fail('Expected provider failure');
    } catch (\RuntimeException $error) {
        expect($error->getPrevious())->toBeNull();
        expect((string) $error)->not->toContain($secret, json_encode($secret));
        expect($search->wasSuccessful)->toBeFalse();
    }
})->with([301, 401, 402, 403, 429, 500]);
