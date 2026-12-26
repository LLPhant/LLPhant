<?php

declare(strict_types=1);

namespace LLPhant\Embeddings\EmbeddingGenerator\AssetFeed;

use Exception;
use LLPhant\AssetFeedConfig;
use LLPhant\Embeddings\EmbeddingGenerator\OpenAI\AbstractOpenAIEmbeddingGenerator;

class AssetFeedEmbeddingGenerator extends AbstractOpenAIEmbeddingGenerator
{
    /**
     * The API accepts up to 64 inputs per request.
     */
    public int $batch_size_limit = 64;

    /**
     * @throws Exception
     */
    public function __construct(AssetFeedConfig $config = new AssetFeedConfig())
    {
        parent::__construct($config);
    }

    public function getEmbeddingLength(): int
    {
        return 1024;
    }

    public function getModelName(): string
    {
        return 'assetfeed/assetfeed-embed-v1';
    }
}
