<?php

declare(strict_types=1);

namespace Tests\Unit\Embeddings\VectorStores\Redis;

use LLPhant\Embeddings\VectorStores\Redis\RedisVectorStore;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\Parameters;

it('requests the full result window for a Redis vector search', function (int $k, string $filter) {
    $connection = \Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('getParameters')
        ->twice()
        ->andReturn(new Parameters());
    $connection->shouldReceive('executeCommand')
        ->withArgs(fn (CommandInterface $command): bool => $command->getId() === 'FT.INFO')
        ->once()
        ->andReturn([]);
    $connection->shouldReceive('executeCommand')
        ->withArgs(function (CommandInterface $command) use ($k, $filter): bool {
            expect($command->getId())->toBe('FT.SEARCH');
            $arguments = $command->getArguments();
            expect($arguments[0])->toBe('test-index')
                ->and($arguments[1])->toBe("($filter)=>[KNN $k @embedding \$query_vector AS distance]");

            $limit = array_search('LIMIT', $arguments, true);
            expect($limit)->not->toBeFalse();
            expect(array_slice($arguments, $limit, 3))->toBe(['LIMIT', 0, $k]);

            return true;
        })
        ->once()
        ->andReturn([0]);

    $documents = (new RedisVectorStore(new Client($connection), 'test-index'))->similaritySearch([1.0, 0.0], $k, ['filters' => $filter]);

    expect($documents)->toBe([]);
})->with([
    'below the default Redis page size' => [4, '*'],
    'above the default Redis page size' => [15, '*'],
    'a filtered search' => [15, '@sourceName:manual'],
]);
