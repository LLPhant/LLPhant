<?php

declare(strict_types=1);

namespace LLPhant\Tool;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use LLPhant\Utility;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use stdClass;
use Throwable;

class ContextSearch extends ToolBase
{
    private const MAX_RESPONSE_BYTES = 2_097_152;

    private const SIZE_LIMIT_ERROR = 'Context search response exceeded the size limit.';

    private readonly string $apiKey;

    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        bool $verbose = false,
        private readonly ?ClientInterface $client = null,
    ) {
        parent::__construct($verbose);
        $this->apiKey = $apiKey ?? Utility::readEnvironment('CONTEXT_DEV_API_KEY') ?? '';
        $this->wasSuccessful = false;
    }

    /**
     * Search the web with source URLs and relevant passages from Context.dev.
     *
     * @param  string  $query  The information to search for (1 to 500 characters).
     * @param  int  $numResults  Maximum number of results (1 to 100).
     */
    public function search(string $query, int $numResults = 5): string
    {
        $this->wasSuccessful = false;
        $this->lastResponse = '';
        if ($this->apiKey === '' || preg_match('/[\s\x00-\x1f\x7f]/', $this->apiKey)) {
            throw new InvalidArgumentException('Provide a valid CONTEXT_DEV_API_KEY to use Context search.');
        }
        if (trim($query) === '' || ! mb_check_encoding($query, 'UTF-8') || mb_strlen($query, 'UTF-8') > 500 || $numResults < 1 || $numResults > 100) {
            throw new InvalidArgumentException('Context search requires a query of 1 to 500 characters and 1 to 100 results.');
        }

        $overflow = false;
        try {
            $client = $this->client ?? self::defaultClient($overflow);
            $request = new Request('POST', 'https://api.context.dev/v1/web/search', [
                'Authorization' => 'Bearer '.$this->apiKey,
                'Content-Type' => 'application/json',
            ], json_encode([
                'query' => $query, 'numResults' => $numResults, 'highlightsOptions' => ['enabled' => true],
            ], JSON_THROW_ON_ERROR));
            $response = $client->sendRequest($request);
            $status = $response->getStatusCode();
        } catch (Throwable) {
            throw new RuntimeException($overflow ? self::SIZE_LIMIT_ERROR : 'Context search request failed or timed out.');
        }

        if ($status !== 200) {
            throw new RuntimeException(match ($status) {
                401, 403 => 'Context search authentication failed. Check CONTEXT_DEV_API_KEY.',
                402 => 'Context search requires available API credits.',
                429 => 'Context search rate limit exceeded. Try again later.',
                default => 'Context search returned HTTP '.$status.'.',
            });
        }
        try {
            $responseBody = $response->getBody();
            if ($responseBody->isSeekable()) {
                $responseBody->rewind();
            }
            $content = Utils::copyToString($responseBody, self::MAX_RESPONSE_BYTES + 1);
        } catch (Throwable) {
            throw new RuntimeException('Context search returned an invalid response.');
        }
        if ($overflow || strlen($content) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException(self::SIZE_LIMIT_ERROR);
        }
        try {
            $data = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Context search returned an invalid response.');
        }
        if (! $data instanceof stdClass || ! isset($data->results) || ! is_array($data->results)
            || (property_exists($data, 'partial') && $data->partial !== false)) {
            throw new RuntimeException('Context search returned an invalid or partial response.');
        }

        $results = [];
        foreach (array_slice($data->results, 0, $numResults) as $result) {
            if (! $result instanceof stdClass) {
                throw new RuntimeException('Context search returned an invalid result.');
            }
            if (! isset($result->title, $result->url)
                || ! is_string($result->title) || ! is_string($result->url)
                || preg_match('/[\x00-\x20\x7f]/', $result->url)
                || str_contains($result->url, '\\')
                || ! filter_var($result->url, FILTER_VALIDATE_URL)
                || parse_url($result->url, PHP_URL_USER) !== null
                || parse_url($result->url, PHP_URL_PASS) !== null
                || ! in_array(parse_url($result->url, PHP_URL_SCHEME), ['http', 'https'], true)
                || (isset($result->description) && ! is_string($result->description))) {
                throw new RuntimeException('Context search returned an invalid result.');
            }
            $text = isset($result->description) ? 'Search summary: '.$result->description : '';
            if (isset($result->highlights)) {
                $highlights = $result->highlights;
                if (! $highlights instanceof stdClass || ! isset($highlights->code) || ! is_string($highlights->code)) {
                    throw new RuntimeException('Context search returned invalid Highlights.');
                }
                if ($highlights->code === 'SUCCESS') {
                    if (! isset($highlights->highlights) || ! is_array($highlights->highlights)) {
                        throw new RuntimeException('Context search returned invalid Highlights.');
                    }
                    $passages = [];
                    foreach ($highlights->highlights as $passage) {
                        if (! is_string($passage)) {
                            throw new RuntimeException('Context search returned invalid Highlights.');
                        }
                        if (trim($passage) !== '') {
                            $passages[] = $passage;
                        }
                    }
                    if ($passages !== []) {
                        $text = 'Highlights: '.implode("\n", $passages);
                    }
                }
            }
            $results[] = $result->title."\n".$result->url.($text === '' ? '' : "\n".$text);
        }
        $this->lastResponse = implode("\n\n", $results);
        $this->wasSuccessful = true;

        return $this->lastResponse;
    }

    private static function defaultClient(bool &$overflow): ClientInterface
    {
        $body = Utils::streamFor('');
        $sink = FnStream::decorate($body, ['write' => static function (string $data) use ($body, &$overflow): int {
            if ($body->tell() + strlen($data) > self::MAX_RESPONSE_BYTES) {
                $overflow = true;

                return 0;
            }

            return $body->write($data);
        }]);

        return new Client(['timeout' => 30, 'allow_redirects' => false, 'sink' => $sink]);
    }
}
