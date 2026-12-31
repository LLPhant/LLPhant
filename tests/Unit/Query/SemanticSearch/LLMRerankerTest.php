<?php

declare(strict_types=1);

namespace Tests\Unit\Query\SemanticSearch;

use LLPhant\Chat\ChatInterface;
use LLPhant\Embeddings\DocumentUtils;
use LLPhant\Query\SemanticSearch\LLMReranker;
use Mockery;

function chat(): ChatInterface
{
    $answer = 'Relevance order: 3, 4, 2, 1';
    $mockChat = Mockery::mock(ChatInterface::class);
    $mockChat->allows([
        'setSystemMessage' => null,
        'generateText' => $answer,
    ]);

    return $mockChat;
}

it('Returns an array whose first line is the best document', function () {
    $nrOfOutputDocuments = 3;
    $reranker = new LLMReranker(chat(), $nrOfOutputDocuments);

    $queries = [
        'Who wrote the music of "La traviata"?',
        'Who is the composer of "La traviata"?',
    ];

    $documents = DocumentUtils::documents(
        'Teatro alla Scala is located in Milan',
        '"La Traviata" is an opera in three acts',
        'Giuseppe Verdi wrote "La Traviata" in  1853',
        'Giuseppe Verdi was born in 1813,'
    );

    $reranked = $reranker->transformDocuments($queries, $documents);
    expect(count($reranked))->toBe($nrOfOutputDocuments)
        ->and($reranked[0]->content)->toBe('Giuseppe Verdi wrote "La Traviata" in  1853');
});

it('reads the relevance order however the numbers are separated', function (string $answer) {
    $mockChat = Mockery::mock(ChatInterface::class);
    $mockChat->allows(['setSystemMessage' => null, 'generateText' => $answer]);

    $reranked = (new LLMReranker($mockChat, 3))->transformDocuments(['Question'], DocumentUtils::documents('a', 'b', 'c'));

    expect(array_map(fn ($document) => $document->content, $reranked))->toBe(['c', 'a', 'b']);
})->with([
    'Relevance order: 3,1,2',
    'Relevance order: 3 , 1 , 2',
    "Relevance order: 3, 1, 2.\r\n",
]);
