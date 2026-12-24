<?php

declare(strict_types=1);

namespace Tests\Integration\Embeddings\VectorStores\Redis;

use LLPhant\Embeddings\DocumentUtils;
use LLPhant\Embeddings\VectorStores\Redis\RedisVectorStore;
use Predis\Client;

it('tests a full embedding flow with Redis', function () {
    // Get the already embeded france.txt and paris.txt documents
    $path = __DIR__.'/../EmbeddedMock/francetxt_paristxt.json';
    $rawFileContent = file_get_contents($path);
    if (! $rawFileContent) {
        throw new \Exception('File not found');
    }

    $rawDocuments = json_decode($rawFileContent, true);
    $embeddedDocuments = DocumentUtils::createDocumentsFromArray($rawDocuments);

    // Get the embedding of "France the country"
    $path = __DIR__.'/../EmbeddedMock/france_the_country_embedding.json';
    $rawFileContent = file_get_contents($path);
    if (! $rawFileContent) {
        throw new \Exception('File not found');
    }
    /** @var float[] $embeddingQuery */
    $embeddingQuery = json_decode($rawFileContent, true);

    $redisClient = new Client([
        'scheme' => 'tcp',
        'host' => getenv('REDIS_HOST') ?? 'localhost',
        'port' => (int) (getenv('REDIS_PORT') ?: 6379),
    ]);
    $vectorStore = new RedisVectorStore($redisClient, 'test_idx_'.mt_rand(1, 1000));

    $vectorStore->addDocuments($embeddedDocuments);

    $searchResult1 = $vectorStore->similaritySearch($embeddingQuery, 10);
    expect(DocumentUtils::getFirstWordFromContent($searchResult1[0]))->toBe('France');

    $requestParam = [
        'filters' => '@sourceName:paris.txt',
    ];
    $searchResult2 = $vectorStore->similaritySearch($embeddingQuery, 2, $requestParam);
    expect(DocumentUtils::getFirstWordFromContent($searchResult2[0]))->toBe('Paris');
});

it('returns the requested number of Redis vector matches above ten', function () {
    $client = new Client([
        'scheme' => 'tcp',
        'host' => getenv('REDIS_HOST') ?: 'localhost',
        'port' => (int) (getenv('REDIS_PORT') ?: 6379),
    ]);
    $index = 'test_idx_'.bin2hex(random_bytes(8));
    $store = new RedisVectorStore($client, $index);
    $query = [1.0, 0.0];
    try {
        $store->similaritySearch($query);

        $documents = [];
        for ($i = 0; $i < 18; $i++) {
            $document = DocumentUtils::document('Chunk '.$i);
            $document->embedding = [1.0, $i / 100];
            $document->sourceName = $i < 3 ? 'excluded' : 'manual';
            $document->chunkNumber = $i;
            $documents[] = $document;
        }
        $store->addDocuments($documents);

        expect($store->similaritySearch($query, 15))->toHaveCount(15);
        $filtered = $store->similaritySearch($query, 15, ['filters' => '@sourceName:manual']);
        expect($filtered)->toHaveCount(15)
            ->and(array_column($filtered, 'chunkNumber'))->toBe(range(3, 17))
            ->and($store->similaritySearch($query, 4))->toHaveCount(4);
    } finally {
        $client->executeRaw(['FT.DROPINDEX', $index, 'DD']);
        $client->disconnect();
    }
});
