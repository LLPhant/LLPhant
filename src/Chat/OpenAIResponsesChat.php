<?php

namespace LLPhant\Chat;

use Exception;
use GuzzleHttp\Psr7\Utils;
use LLPhant\Chat\CalledFunction\CalledFunction;
use LLPhant\Chat\Enums\ChatRole;
use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\FunctionInfo\ToolFormatter;
use LLPhant\Chat\Vision\VisionMessage;
use LLPhant\Exception\HttpException;
use LLPhant\Exception\MissingParameterException;
use LLPhant\OpenAIConfig;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\CreateStreamedResponse;
use OpenAI\Responses\Responses\Output\OutputFunctionToolCall;
use OpenAI\Responses\Responses\Output\OutputMessage;
use OpenAI\Responses\Responses\Output\OutputMessageContentOutputText;
use OpenAI\Responses\Responses\Output\OutputToolSearchOutput;
use OpenAI\Responses\Responses\Streaming\Error as StreamError;
use OpenAI\Responses\Responses\Streaming\OutputTextDelta;
use OpenAI\Responses\Responses\Streaming\Response as StreamedResponse;
use OpenAI\Responses\Responses\Tool\FunctionTool;
use OpenAI\Responses\Responses\Tool\NamespaceTool;
use OpenAI\Responses\StreamResponse;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Chat through the OpenAI Responses API (POST /v1/responses).
 *
 * Model options are sent as request parameters, so they must use the Responses API names,
 * for example max_output_tokens, reasoning: {effort: ...} or text: {format: ...}.
 * Hosted tools in the "tools" option, such as web_search, are sent next to the LLPhant tools.
 *
 * Tools added with addDeferredTool() or addToolNamespace() are not sent to the model up front.
 * The model loads them through the hosted tool search when it needs them, which keeps the context small
 * when there are many tools.
 *
 * @see https://platform.openai.com/docs/api-reference/responses/create
 * @see https://developers.openai.com/api/docs/guides/tools-tool-search
 */
class OpenAIResponsesChat implements ChatInterface
{
    protected readonly ClientContract $client;

    public string $model;

    /** @var array<string, mixed>[] Permits to easily debug all the requests sent toward the OpenAI lib */
    public array $argsLog = [];

    private ?CreateResponse $lastResponse = null;

    private int $totalTokens = 0;

    /** @var array<string, mixed> */
    private array $modelOptions = [];

    private ?string $instructions = null;

    /** @var FunctionInfo[] */
    private array $tools = [];

    /** @var FunctionInfo[] */
    private array $deferredTools = [];

    /** @var array<string, array{description: string, tools: FunctionInfo[], deferLoading: bool}> */
    private array $toolNamespaces = [];

    public ?FunctionInfo $lastFunctionCalled = null;

    /** @var CalledFunction[] */
    public array $functionsCalled = [];

    public ?FunctionInfo $requiredFunction = null;

    public function __construct(OpenAIConfig $config = new OpenAIConfig(), protected readonly LoggerInterface $logger = new NullLogger())
    {
        $this->client = OpenAIClientFactory::create($config);
        $this->model = $config->model ?? throw new MissingParameterException('You have to provide a model');
        $this->modelOptions = $config->modelOptions;
    }

    public function generateText(string $prompt): string
    {
        return $this->generateChat([Message::user($prompt)]);
    }

    public function getLastResponse(): ?CreateResponse
    {
        return $this->lastResponse;
    }

    public function getTotalTokens(): int
    {
        return $this->totalTokens;
    }

    /**
     * @return string|FunctionInfo[]
     */
    public function generateTextOrReturnFunctionToCall(string $prompt): string|array
    {
        return $this->generateChatOrReturnFunctionToCall([Message::user($prompt)]);
    }

    public function generateStreamOfText(string $prompt): StreamInterface
    {
        return $this->generateChatStream([Message::user($prompt)]);
    }

    /**
     * @param  Message[]  $messages
     */
    public function generateChat(array $messages): string
    {
        $this->functionsCalled = [];
        $this->lastFunctionCalled = null;

        return $this->generateChatRecursive($this->messagesToInput($messages));
    }

    /**
     * This function exists to let the developer handle the tools calls on their own.
     * It does not call the tools.
     *
     * @param  Message[]  $messages
     * @return string|FunctionInfo[]
     */
    public function generateChatOrReturnFunctionToCall(array $messages): string|array
    {
        $this->functionsCalled = [];
        $this->lastFunctionCalled = null;

        $answer = $this->createResponse($this->messagesToInput($messages));

        $functionInfos = [];
        foreach ($this->getFunctionCalls($answer) as $functionCall) {
            $functionInfo = $this->getFunctionInfoFromName($functionCall->name, $functionCall->callId, $functionCall->namespace);
            $functionInfo->jsonArgs = $functionCall->arguments;
            $functionInfos[] = $functionInfo;
        }

        if ($functionInfos !== []) {
            return $functionInfos;
        }

        return $this->getAnswerText($answer);
    }

    /**
     * @param  Message[]  $messages
     */
    public function generateChatStream(array $messages): StreamInterface
    {
        $this->functionsCalled = [];
        $this->lastFunctionCalled = null;

        return $this->createStreamedResponse($this->messagesToInput($messages));
    }

    /**
     * The system message is sent as the "instructions" parameter of the request.
     */
    public function setSystemMessage(string $message): void
    {
        $this->instructions = $message;
    }

    public function addTool(FunctionInfo $functionInfo): void
    {
        $this->tools[] = $functionInfo;
    }

    /**
     * setTools() replaces the tools added with addTool() only, not the deferred tools and namespaces.
     *
     * @param  FunctionInfo[]  $tools
     */
    public function setTools(array $tools): void
    {
        $this->tools = $tools;
    }

    /**
     * Adds a tool that the model loads through tool search only when it needs it.
     * Adding a deferred tool turns on the hosted tool search.
     * Prefer addToolNamespace() for groups of related tools: the model searches namespaces by their description.
     */
    public function addDeferredTool(FunctionInfo $functionInfo): void
    {
        $this->deferredTools[] = $functionInfo;
    }

    /**
     * Adds a group of related tools under a name and a description.
     * With $deferLoading, the model sees only the name and the description of the namespace,
     * and loads its tools through tool search when it needs them.
     * OpenAI recommends fewer than 10 tools per namespace.
     * A namespace with the name of an existing one replaces it.
     *
     * @param  FunctionInfo[]  $tools
     */
    public function addToolNamespace(string $name, string $description, array $tools, bool $deferLoading = true): void
    {
        $this->toolNamespaces[$name] = ['description' => $description, 'tools' => $tools, 'deferLoading' => $deferLoading];
    }

    /**
     * @deprecated Use setTools instead
     *
     * @param  FunctionInfo[]  $functions
     */
    public function setFunctions(array $functions): void
    {
        $this->tools = $functions;
    }

    /**
     * @deprecated Use addTool instead
     */
    public function addFunction(FunctionInfo $functionInfo): void
    {
        $this->tools[] = $functionInfo;
    }

    public function setModelOption(string $option, mixed $value): void
    {
        $this->modelOptions[$option] = $value;
    }

    /**
     * Converts LLPhant messages to items of the "input" parameter of the Responses API.
     *
     * @param  Message[]  $messages
     * @return array<int, array<string, mixed>>
     */
    protected function messagesToInput(array $messages): array
    {
        $input = [];
        foreach ($messages as $message) {
            if ($message->role === ChatRole::Assistant && ! empty($message->tool_calls)) {
                foreach ($message->tool_calls as $toolCall) {
                    $input[] = [
                        'type' => 'function_call',
                        'call_id' => $toolCall->id,
                        'name' => $toolCall->function['name'],
                        'arguments' => $toolCall->function['arguments'],
                    ];
                }

                continue;
            }

            if ($message->role === ChatRole::Tool) {
                if (empty($message->tool_call_id)) {
                    throw new \InvalidArgumentException('The Responses API needs the tool call id of every tool result message.');
                }
                $input[] = [
                    'type' => 'function_call_output',
                    'call_id' => $message->tool_call_id,
                    'output' => $message->content,
                ];

                continue;
            }

            if ($message->role === ChatRole::Function) {
                throw new \InvalidArgumentException('The Responses API does not support function messages. Use Message::toolResult() instead.');
            }

            if ($message instanceof VisionMessage) {
                $content = [['type' => 'input_text', 'text' => $message->content]];
                foreach ($message->images as $image) {
                    $imageUrl = $image->jsonSerialize()['image_url'];
                    $content[] = ['type' => 'input_image', 'image_url' => $imageUrl['url'], 'detail' => $imageUrl['detail']];
                }
                $input[] = ['role' => $message->role->value, 'content' => $content];

                continue;
            }

            $input[] = ['role' => $message->role->value, 'content' => isset($message->content) ? $message->content : ''];
        }

        return $input;
    }

    /**
     * @param  array<int, array<string, mixed>>  $input
     * @return array<string, mixed>
     */
    protected function getOpenAiArgs(array $input, ?string $previousResponseId = null, bool $isToolLoopFollowUp = false): array
    {
        $openAiArgs = [...$this->modelOptions, 'model' => $this->model, 'input' => $input];

        if ($this->instructions !== null) {
            $openAiArgs['instructions'] = $this->instructions;
        }

        if ($previousResponseId !== null) {
            $openAiArgs['previous_response_id'] = $previousResponseId;
        }

        // Without storage, the reasoning of a tool loop survives only as encrypted content sent back as input.
        // An "include" option of your own replaces this default, for example for models without reasoning.
        if (($this->modelOptions['store'] ?? true) === false && ! array_key_exists('include', $this->modelOptions)) {
            $openAiArgs['include'] = ['reasoning.encrypted_content'];
        }

        $hostedTools = is_array($this->modelOptions['tools'] ?? null) ? array_values($this->modelOptions['tools']) : [];
        $tools = [...$hostedTools, ...$this->getFormattedTools()];
        if ($this->hasDeferredTools() && ! in_array('tool_search', array_column($hostedTools, 'type'), true)) {
            $tools[] = ['type' => 'tool_search'];
        }
        if ($tools !== []) {
            $openAiArgs['tools'] = $tools;
        }

        // Follow-up requests are never streamed, and these options would leave them without an answer
        if ($isToolLoopFollowUp) {
            unset($openAiArgs['background'], $openAiArgs['stream_options'], $openAiArgs['stream']);
        }

        // A forced tool choice applies to the first request only, otherwise the model could never give its final answer
        if (! $isToolLoopFollowUp && $this->requiredFunction instanceof FunctionInfo) {
            $openAiArgs['tool_choice'] = ToolFormatter::formatOpenAIResponsesToolChoice($this->requiredFunction);
        } elseif ($isToolLoopFollowUp && ($openAiArgs['tool_choice'] ?? null) !== 'none') {
            unset($openAiArgs['tool_choice']);
        }

        $this->argsLog[] = $openAiArgs;

        return $openAiArgs;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getFormattedTools(): array
    {
        $tools = [
            ...ToolFormatter::formatFunctionsToOpenAIResponsesTools($this->tools),
            ...ToolFormatter::formatFunctionsToOpenAIResponsesTools($this->deferredTools, true),
        ];

        foreach ($this->toolNamespaces as $name => $namespace) {
            if ($namespace['tools'] === []) {
                continue;
            }
            $tools[] = ToolFormatter::formatNamespaceToOpenAIResponses($name, $namespace['description'], $namespace['tools'], $namespace['deferLoading']);
        }

        return $tools;
    }

    private function hasDeferredTools(): bool
    {
        if ($this->deferredTools !== []) {
            return true;
        }

        foreach ($this->toolNamespaces as $namespace) {
            if ($namespace['deferLoading'] && $namespace['tools'] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $input
     */
    private function generateChatRecursive(array $input, ?string $previousResponseId = null, bool $isToolLoopFollowUp = false): string
    {
        $answer = $this->createResponse($input, $previousResponseId, $isToolLoopFollowUp);

        $nextRequest = $this->callFunctionsAndGetNextRequest($input, $answer);
        if ($nextRequest !== null) {
            return $this->generateChatRecursive($nextRequest['input'], $nextRequest['previousResponseId'], true);
        }

        return $this->getAnswerText($answer);
    }

    /**
     * @param  array<int, array<string, mixed>>  $input
     */
    private function createResponse(array $input, ?string $previousResponseId = null, bool $isToolLoopFollowUp = false): CreateResponse
    {
        $openAiArgs = $this->getOpenAiArgs($input, $previousResponseId, $isToolLoopFollowUp);

        $this->logger->debug('Calling Responses::create', [
            'chat' => self::class,
            'args' => $openAiArgs,
        ]);

        $answer = $this->client->responses()->create($openAiArgs);

        $this->logger->debug('Received Responses::create answer', [
            'chat' => self::class,
            'args' => $openAiArgs,
            'answer' => $answer,
        ]);

        $this->registerResponse($answer);

        return $answer;
    }

    /**
     * @throws HttpException if OpenAI did not generate an answer
     */
    private function registerResponse(CreateResponse $answer): void
    {
        $this->lastResponse = $answer;
        $this->totalTokens += $answer->usage->totalTokens ?? 0;

        if ($answer->status === 'failed') {
            throw new HttpException('The OpenAI Responses API failed to answer: '.($answer->error->message ?? 'unknown error'));
        }

        // For example "queued", when the "background" option is set
        if (! in_array($answer->status, ['completed', 'incomplete'], true)) {
            throw new HttpException("The OpenAI Responses API returned no answer yet, the status of the response is \"{$answer->status}\"");
        }
    }

    /**
     * Joins the text parts of the answer. CreateResponse::$outputText puts a space between them, which breaks JSON answers.
     * If the model marks its final answer, the comments it made on the way to it are left out.
     */
    private function getAnswerText(CreateResponse $answer): string
    {
        $texts = [];
        foreach ($answer->output as $item) {
            if (! $item instanceof OutputMessage) {
                continue;
            }
            foreach ($item->content as $content) {
                if ($content instanceof OutputMessageContentOutputText) {
                    $texts[$item->phase ?? ''][] = $content->text;
                }
            }
        }

        return implode('', $texts['final_answer'] ?? array_merge(...array_values($texts)));
    }

    /**
     * Calls the functions the model asked for and returns the next request of the tool loop,
     * or null if no function returned anything.
     *
     * A stored response is continued with previous_response_id, so OpenAI keeps the reasoning
     * and the loaded tools of the turn. Inside a conversation, the conversation keeps them.
     * Without storage, the output items are sent back as input.
     *
     * @param  array<int, array<string, mixed>>  $input
     * @return array{input: array<int, array<string, mixed>>, previousResponseId: ?string}|null
     */
    private function callFunctionsAndGetNextRequest(array $input, CreateResponse $answer): ?array
    {
        $functionCalls = $this->getFunctionCalls($answer);
        if ($functionCalls === []) {
            return null;
        }

        $currentFunctionsCount = count($this->functionsCalled);
        foreach ($functionCalls as $functionCall) {
            $this->callFunction($functionCall->name, $functionCall->arguments, $functionCall->callId, $functionCall->namespace);
        }
        $newFunctionsCalled = array_slice($this->functionsCalled, $currentFunctionsCount);

        $hasReturn = false;
        $outputs = [];
        foreach ($newFunctionsCalled as $functionCalled) {
            $hasReturn = $hasReturn || $functionCalled->return !== null;
            // The API rejects the follow-up if a call of the turn is left unanswered, so a tool that returned nothing gets an empty result
            $outputs[] = [
                'type' => 'function_call_output',
                'call_id' => $functionCalled->tool_call_id,
                'output' => $functionCalled->return ?? '',
            ];
        }

        $isConversation = isset($this->modelOptions['conversation']);

        // A conversation keeps every call of the turn, so it needs an answer for each of them even if no tool returned anything
        if (! $hasReturn && ! $isConversation) {
            return null;
        }

        // A conversation keeps the items of the turn itself, and the API refuses previous_response_id together with it
        if ($isConversation) {
            return ['input' => $outputs, 'previousResponseId' => null];
        }

        if ($answer->store && ($this->modelOptions['store'] ?? true) !== false) {
            return ['input' => $outputs, 'previousResponseId' => $answer->id];
        }

        return ['input' => [...$input, ...$this->getReplayableOutputItems($answer), ...$outputs], 'previousResponseId' => null];
    }

    /**
     * Returns the output items of a response that was not stored, so they can be sent back as input.
     * The API resolves a reasoning item of such a response only from its encrypted content,
     * which it returns when the request includes "reasoning.encrypted_content".
     *
     * @return array<int, array<string, mixed>>
     */
    private function getReplayableOutputItems(CreateResponse $answer): array
    {
        $items = [];
        foreach ($answer->output as $item) {
            $itemArray = array_filter($item->toArray(), static fn (mixed $value): bool => $value !== null);
            if (($itemArray['type'] ?? null) === 'reasoning' && ! isset($itemArray['encrypted_content'])) {
                continue;
            }
            if ($item instanceof OutputToolSearchOutput) {
                $itemArray['tools'] = $this->getLoadedToolDefinitions($item);
            }
            $items[] = $itemArray;
        }

        return $items;
    }

    /**
     * Rebuilds the tools that a tool search loaded from their LLPhant definitions.
     * The parsed response loses parts of them, such as defer_loading and empty JSON objects.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getLoadedToolDefinitions(OutputToolSearchOutput $toolSearchOutput): array
    {
        $tools = [];
        foreach ($toolSearchOutput->tools as $tool) {
            if ($tool instanceof NamespaceTool && isset($this->toolNamespaces[$tool->name])) {
                $namespace = $this->toolNamespaces[$tool->name];
                $loadedNames = array_map(static fn (object $loadedTool): string => $loadedTool->name ?? '', $tool->tools);
                $loadedFunctions = array_values(array_filter($namespace['tools'], static fn (FunctionInfo $function): bool => in_array($function->name, $loadedNames, true)));
                $tools[] = ToolFormatter::formatNamespaceToOpenAIResponses($tool->name, $namespace['description'], $loadedFunctions, $namespace['deferLoading']);

                continue;
            }

            if ($tool instanceof FunctionTool) {
                foreach ($this->deferredTools as $deferredTool) {
                    if ($deferredTool->name === $tool->name) {
                        $tools[] = ToolFormatter::formatOneToolToOpenAIResponses($deferredTool, true);

                        continue 2;
                    }
                }
            }

            $tools[] = $tool->toArray();
        }

        return $tools;
    }

    /**
     * @return OutputFunctionToolCall[]
     */
    private function getFunctionCalls(CreateResponse $answer): array
    {
        // A response cut off by the token limit may end with a call whose arguments are incomplete, so none of its calls is run
        if ($answer->status === 'incomplete') {
            return [];
        }

        return array_values(array_filter($answer->output, static fn (mixed $item): bool => $item instanceof OutputFunctionToolCall));
    }

    /**
     * @param  array<int, array<string, mixed>>  $input
     */
    protected function createStreamedResponse(array $input): StreamInterface
    {
        $openAiArgs = $this->getOpenAiArgs($input);

        $this->logger->debug('Calling Responses::createStreamed', [
            'chat' => self::class,
            'args' => $openAiArgs,
        ]);

        $stream = $this->client->responses()->createStreamed($openAiArgs);

        $generator = function (StreamResponse $stream) use ($input) {
            /** @var CreateStreamedResponse $event */
            foreach ($stream as $event) {
                $payload = $event->response;

                if ($payload instanceof OutputTextDelta) {
                    if ($payload->delta !== '') {
                        yield $payload->delta;
                    }

                    continue;
                }

                if ($payload instanceof StreamError) {
                    throw new HttpException('Error from the OpenAI Responses API: '.$payload->message);
                }

                if (! $payload instanceof StreamedResponse) {
                    continue;
                }

                if (! in_array($event->event, ['response.completed', 'response.incomplete', 'response.failed'], true)) {
                    continue;
                }

                $this->registerResponse($payload->response);

                $nextRequest = $this->callFunctionsAndGetNextRequest($input, $payload->response);
                if ($nextRequest !== null) {
                    // We move to a non-streamed answer here, as OpenAIChat does
                    yield $this->generateChatRecursive($nextRequest['input'], $nextRequest['previousResponseId'], true);
                }

                return;
            }

            throw new HttpException('The OpenAI Responses API stream ended before a terminal response was received.');
        };

        return Utils::streamFor($generator($stream));
    }

    /**
     * @throws \JsonException
     */
    protected function callFunction(string $functionName, string $argumentsString, string $toolCallId, ?string $namespace = null): void
    {
        $arguments = $argumentsString !== '' && $argumentsString !== '0' ? json_decode($argumentsString, true, 512, JSON_THROW_ON_ERROR) : [];
        $functionToCall = $this->getFunctionInfoFromName($functionName, $toolCallId, $namespace);
        $return = $functionToCall->instance->{$functionToCall->name}(...$arguments);
        $normalizedReturn = $return === null ? null : Message::normalizeContent($return);
        $this->functionsCalled[] = new CalledFunction($functionToCall, $arguments, $normalizedReturn, $toolCallId);
        $this->lastFunctionCalled = $functionToCall;
    }

    /**
     * @throws Exception
     */
    private function getFunctionInfoFromName(string $functionName, string $toolCallId, ?string $namespace = null): FunctionInfo
    {
        $toolGroups = $namespace !== null && isset($this->toolNamespaces[$namespace])
            ? [$this->toolNamespaces[$namespace]['tools'], $this->deferredTools]
            : [$this->tools, $this->deferredTools, ...array_column(array_values($this->toolNamespaces), 'tools')];

        foreach ($toolGroups as $tools) {
            foreach ($tools as $function) {
                if ($function->name === $functionName) {
                    return $function->cloneWithId($toolCallId);
                }
            }
        }

        throw new Exception("OpenAI tried to call $functionName which doesn't exist");
    }
}
