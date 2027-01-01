<?php

namespace Tests\Unit\Embedding\EmbeddingGenerator\OpenAI;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use LLPhant\Embeddings\DocumentUtils;
use LLPhant\Embeddings\EmbeddingGenerator\OpenAI\AbstractOpenAIEmbeddingGenerator;
use LLPhant\Embeddings\EmbeddingGenerator\OpenAI\OpenAI3SmallEmbeddingGenerator;
use LLPhant\OpenAIConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Unit\Chat\MockOpenAIClient;

const FAKE_EMBEDDING_ANSWER = <<<'JSON'
{
  "object": "list",
  "data": [
    {
      "object": "embedding",
      "index": 0,
      "embedding": [
        -0.006929283495992422,
        -0.005336422007530928,
        -4.547132266452536e-05,
        -0.024047505110502243
      ]
    }
  ],
  "model": "text-embedding-3-small",
  "usage": {
    "prompt_tokens": 5,
    "total_tokens": 5
  }
}
JSON;

function getEmbeddingGenerator(string $body): AbstractOpenAIEmbeddingGenerator
{
    $config = new OpenAIConfig();
    $config->apiKey = 'fake-key';
    $config->client = new MockOpenAIClient();

    $generator = new class($config) extends AbstractOpenAIEmbeddingGenerator
    {
        public string $body = '{}';

        public function getEmbeddingLength(): int
        {
            return 1;
        }

        public function getModelName(): string
        {
            return 'test';
        }

        protected function createClientForBatch(): ClientInterface
        {
            $mock = new MockHandler([
                new Response(200, [], $this->body),
            ]);
            $handlerStack = HandlerStack::create($mock);

            return new Client(['handler' => $handlerStack]);
        }
    };

    $generator->body = $body;

    return $generator;
}

it('can handle empty data gracefully', function () {
    $generator = getEmbeddingGenerator('{"object": "list", "model": "test", "usage": {"prompt_tokens": 0, "total_tokens": 0}}');

    expect($generator->embedDocuments(DocumentUtils::documents('Sample document')))->toBeArray();
});

it('can handle data in non UTF8 encodings', function () {
    $generator = getEmbeddingGenerator(FAKE_EMBEDDING_ANSWER);

    $japanese = \mb_convert_encoding('おはよう', 'EUC-JP', 'UTF-8');
    $greek = \mb_convert_encoding('Καλημέρα', 'ISO-8859-7', 'UTF-8');
    $ukrainian = \mb_convert_encoding('доброго ранку', 'ISO-8859-5', 'UTF-8');

    expect($generator->embedDocuments(DocumentUtils::documents($japanese, $greek, $ukrainian)))->toBeArray();
});

it('can embed a single document in non UTF8 encodings', function () {
    $generator = getEmbeddingGenerator(FAKE_EMBEDDING_ANSWER);

    $japanese = \mb_convert_encoding('おはよう', 'EUC-JP', 'UTF-8');

    expect($generator->embedDocument(DocumentUtils::documents($japanese)[0])->content)->tobe($japanese);
});

it('can embed text in non UTF8 encodings', function () {
    $generator = getEmbeddingGenerator(FAKE_EMBEDDING_ANSWER);

    $japanese = \mb_convert_encoding('おはよう', 'EUC-JP', 'UTF-8');

    expect($generator->embedText($japanese))->toBeArray();
});

it('throws the API error instead of returning documents without embeddings', function () {
    $config = new OpenAIConfig();
    $config->apiKey = 'fake-key';
    $config->client = new MockOpenAIClient();

    $generator = new class($config) extends AbstractOpenAIEmbeddingGenerator
    {
        public function getEmbeddingLength(): int
        {
            return 1;
        }

        public function getModelName(): string
        {
            return 'test';
        }

        protected function createClientForBatch(): ClientInterface
        {
            // A PSR-18 client does not throw on 4xx/5xx responses
            return new class implements ClientInterface
            {
                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    return new Response(429, [], '{"error": {"message": "Rate limit reached", "type": "requests"}}');
                }
            };
        }
    };

    $generator->embedDocuments(DocumentUtils::documents('Sample document'));
})->throws(\Exception::class, 'Rate limit reached');

it('uses the timeout of the config', function (\Closure $embed) {
    // A server that accepts the connection and closes it after two seconds without an answer
    $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s); sleep(2);';
    $server = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);

    $config = new OpenAIConfig(apiKey: 'fake-key', url: 'http://'.trim((string) fgets($pipes[1])).'/v1');
    $config->timeout = 0.2;
    $generator = new OpenAI3SmallEmbeddingGenerator($config);

    try {
        expect(fn () => $embed($generator))->toThrow(\Exception::class, 'timed out');
    } finally {
        proc_terminate($server);
    }
})->with([
    'embedText' => [fn (OpenAI3SmallEmbeddingGenerator $generator): array => $generator->embedText('text')],
    'embedDocuments' => [fn (OpenAI3SmallEmbeddingGenerator $generator): array => $generator->embedDocuments(DocumentUtils::documents('text'))],
]);
