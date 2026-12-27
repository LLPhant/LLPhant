<?php

namespace LLPhant\Audio;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Keeps the `usage` of the last answer, which openai-php/client does not expose on a transcription.
 *
 * @internal
 */
final class UsageReadingHttpClient implements ClientInterface
{
    /** @var array<string, mixed>|null */
    private ?array $usage = null;

    public function __construct(private readonly ClientInterface $client)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->usage = null;
        $response = $this->client->sendRequest($request);
        $contents = (string) $response->getBody();
        $json = json_decode($contents, true);

        if (is_array($json) && is_array($json['usage'] ?? null)) {
            $this->usage = $json['usage'];
        }

        // The body was read: the caller gets a fresh one, seekable or not.
        return $response->withBody(Psr17FactoryDiscovery::findStreamFactory()->createStream($contents));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function usage(): ?array
    {
        return $this->usage;
    }
}
