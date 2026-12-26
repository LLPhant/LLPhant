<?php

namespace Tests\Unit\Embeddings\EmbeddingGenerator\AssetFeed;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LLPhant\AssetFeedConfig;
use LLPhant\Embeddings\DocumentUtils;
use LLPhant\Embeddings\EmbeddingGenerator\AssetFeed\AssetFeedEmbeddingGenerator;
use LLPhant\Exception\MissingParameterException;
use Psr\Http\Client\ClientInterface;
use Tests\Unit\Chat\MockOpenAIClient;

function assetFeedGenerator(array &$history): AssetFeedEmbeddingGenerator
{
    $config = new AssetFeedConfig(apiKey: 'fake-key', client: new MockOpenAIClient());

    return new class($config, $history) extends AssetFeedEmbeddingGenerator
    {
        public function __construct(AssetFeedConfig $config, private array &$history)
        {
            parent::__construct($config);
        }

        protected function createClientForBatch(): ClientInterface
        {
            $answer = '{"data":[{"index":0,"embedding":[0.1,0.2]},{"index":1,"embedding":[0.3,0.4]}]}';
            $stack = HandlerStack::create(new MockHandler([new Response(200, [], $answer)]));
            $stack->push(Middleware::history($this->history));

            return new Client(['handler' => $stack]);
        }
    };
}

it('sends documents to the AssetFeed embeddings endpoint', function () {
    $history = [];
    $generator = assetFeedGenerator($history);

    $documents = $generator->embedDocuments(DocumentUtils::documents('first', 'second'));

    $request = $history[0]['request'];
    expect((string) $request->getUri())->toBe('https://api.assetfeed.com/api/v1/models/embeddings')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer fake-key')
        ->and(json_decode((string) $request->getBody(), true))->toBe([
            'model' => 'assetfeed/assetfeed-embed-v1',
            'input' => ['first', 'second'],
        ])
        ->and($documents[1]->embedding)->toBe([0.3, 0.4])
        ->and($generator->getEmbeddingLength())->toBe(1024)
        ->and($generator->batch_size_limit)->toBe(64);
});

it('asks for ASSETFEED_API_KEY and does not use OPENAI_API_KEY', function () {
    putenv('ASSETFEED_API_KEY');
    putenv('OPENAI_API_KEY=openai-key');
    unset($_ENV['ASSETFEED_API_KEY'], $_SERVER['ASSETFEED_API_KEY']);

    try {
        expect((new AssetFeedConfig())->apiKey)->toBe('')
            ->and(fn () => new AssetFeedEmbeddingGenerator())->toThrow(MissingParameterException::class);
    } finally {
        putenv('OPENAI_API_KEY');
    }
});
