<?php

namespace LLPhant\Audio;

use Exception;
use GuzzleHttp\Client as GuzzleClient;
use Http\Discovery\Psr18ClientDiscovery;
use LLPhant\OpenAIConfig;
use LLPhant\Utility;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use Psr\Http\Client\ClientInterface;

class OpenAIAudio
{
    private readonly ClientContract $client;

    private ?UsageReadingHttpClient $httpClient = null;

    public string $model;

    /** @var array<string, mixed> */
    private array $modelOptions = [];

    /**
     * @param  ClientInterface|null  $httpClient  Client sending the requests; ignored when $config brings its own OpenAI client, whose usage cannot be read
     */
    public function __construct(?OpenAIConfig $config = null, ?ClientInterface $httpClient = null)
    {
        if ($config instanceof OpenAIConfig && $config->client instanceof ClientContract) {
            $this->client = $config->client;
        } else {
            $apiKey = $config->apiKey ?? Utility::readEnvironment('OPENAI_API_KEY');
            if (! $apiKey) {
                throw new Exception('You have to provide a OPENAI_API_KEY env var to request OpenAI .');
            }

            $factory = OpenAI::factory()
                ->withApiKey($apiKey)
                ->withHttpHeader('OpenAI-Beta', 'assistants=v2')
                ->withBaseUri(
                    $config->url
                    ?? (string) Utility::readEnvironment('OPENAI_BASE_URL', 'https://api.openai.com/v1')
                );

            if (! $httpClient instanceof ClientInterface && $config?->timeout !== null) {
                $options = [
                    'timeout' => $config->timeout,
                    'connect_timeout' => $config->timeout,
                    'read_timeout' => $config->timeout,
                ];
                $httpClient = new GuzzleClient($options);
            }

            $this->httpClient = new UsageReadingHttpClient($httpClient ?? Psr18ClientDiscovery::find());
            $this->client = $factory->withHttpClient($this->httpClient)->make();
        }
        $this->model = $config->model ?? OpenAIAudioModel::Whisper1->value;
        // See https://platform.openai.com/docs/api-reference/audio/createTranscription for possible options
        $this->modelOptions = $config->modelOptions ?? [];
    }

    public function transcribe(string $fileName): Transcription
    {
        // The gpt-*transcribe models refuse verbose_json: json gives neither the language nor the duration.
        $format = str_starts_with($this->model, 'gpt-') ? 'json' : 'verbose_json';
        $response = $this->client->audio()->transcribe([...$this->modelOptions, 'model' => $this->model, 'file' => fopen($fileName, 'r'), 'response_format' => $format]);

        return new Transcription($response->text, $response->language, $response->duration, $this->httpClient?->usage());
    }

    /**
     * Translate an audio into english
     *
     * @see https://platform.openai.com/docs/api-reference/audio/createTranslation
     */
    public function translate(string $fileName, ?string $prompt = null): string
    {
        $parameters = [
            ...$this->modelOptions,
            'model' => $this->model,
            'file' => fopen($fileName, 'r'),
            'response_format' => 'verbose_json',
        ];
        if ($prompt) {
            $parameters['prompt'] = $prompt;
        }
        $response = $this->client->audio()->translate($parameters);

        return $response->text;
    }
}
