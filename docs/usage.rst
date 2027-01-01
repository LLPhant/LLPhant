Usage
=====

You can use OpenAI, Mistral, Ollama or Anthropic as LLM engines. Here you can find a list of `supported features for each AI engine </docusaurus/docs/features.md>`_.

OpenAI
------

The most simple way to allow the call to OpenAI is to set the OPENAI_API_KEY environment variable.

.. code-block:: bash

    export OPENAI_API_KEY=sk-XXXXXX

You can also create an OpenAIConfig object and pass it to the constructor of the OpenAIChat or OpenAIEmbeddings.

.. code-block:: php

    $config = new OpenAIConfig();
    $config->apiKey = 'fakeapikey';
    $chat = new OpenAIChat($config);

OpenAI Responses API
^^^^^^^^^^^^^^^^^^^^

``OpenAIChat`` uses the Chat Completions API. To use the newer
`Responses API <https://platform.openai.com/docs/api-reference/responses>`_, use ``OpenAIResponsesChat``.
It implements the same ``ChatInterface`` and takes the same ``OpenAIConfig``.

.. code-block:: php

    $chat = new OpenAIResponsesChat(new OpenAIConfig());
    $chat->setSystemMessage('You are a helpful assistant');
    $response = $chat->generateText('what is one + one ?');

Text generation, chat history, streaming, tools and vision messages work as with ``OpenAIChat``.
Some details differ:

* The system message is sent as the ``instructions`` parameter.
* Model options are sent as request parameters, so use the names of the Responses API, for example
  ``max_output_tokens``, ``reasoning`` and ``text`` instead of ``max_tokens``, ``reasoning_effort`` and ``response_format``.
  Hosted tools in the ``tools`` option, such as ``['type' => 'web_search']``, are sent next to your LLPhant tools.
* OpenAI stores the responses by default. Set the ``store`` option to ``false`` to turn this off.
* With tools, ``OpenAIChat`` turns off the reasoning of some models, because the Chat Completions API requires it.
  ``OpenAIResponsesChat`` keeps the default of the model. Use the ``reasoning`` option to change it.
* During a tool loop each follow-up request continues the previous response with ``previous_response_id``,
  so OpenAI keeps the reasoning and the loaded tools of the turn.
  With the ``conversation`` option, the conversation keeps them instead.
  If you set ``store`` to ``false``, the output items are sent back as input, and ``include`` defaults to
  ``['reasoning.encrypted_content']`` so the model keeps its reasoning between the calls.
  Set ``include`` yourself to replace this default, for example to ``[]`` for a model without reasoning.
  Do not combine ``store`` set to ``false`` with hosted tools and your own tools in one chat:
  the OpenAI client drops some fields of the hosted tool calls, so they cannot be sent back intact.
* The tool calls of a response cut off by ``max_output_tokens`` are not run.
  With the ``conversation`` option, such a call, or a call whose tool threw an exception, may stay unanswered in the conversation.
  Start a new conversation if the API rejects the next request.
* If OpenAI reports a failed response, an ``HttpException`` with its error message is thrown.
  The same happens for a response that is not finished, so the ``background`` option works with streaming only.
* If the model comments on its work before the final answer, ``generateText()`` and ``generateChat()`` return the final answer only.
  A stream contains the comments too.
* ``requiredFunction`` forces a tool in the first request of a turn only. Use it with a tool added by ``addTool()``.
  The same applies to a ``tool_choice`` model option that forces a tool call, such as ``required``.
  With ``generateChatOrReturnFunctionToCall()`` every call counts as a first request,
  so reset ``requiredFunction`` before you send the tool results.
  The OpenAI client does not support a ``tool_choice`` of type ``allowed_tools``, ``mcp``, ``image_generation`` or ``code_interpreter`` yet.
* ``getLastResponse()`` returns an ``OpenAI\Responses\Responses\CreateResponse``.
* Tool results need the id of their tool call: use ``Message::toolResult($result, $toolCallId)``.
  ``Message::functionResult()`` is not supported.

.. code-block:: php

    $config = new OpenAIConfig(modelOptions: [
        'max_output_tokens' => 500,
        'reasoning' => ['effort' => 'low'],
    ]);
    $chat = new OpenAIResponsesChat($config);

Tool search
~~~~~~~~~~~

With many tools, sending every tool definition in every request fills the context.
`Tool search <https://developers.openai.com/api/docs/guides/tools-tool-search>`_ lets the model load tools only when it needs them.
``OpenAIResponsesChat`` uses the hosted tool search: OpenAI runs the search, your code only runs the tools.
It needs ``gpt-5.4`` or a later model.

Group related tools in a namespace with a clear description. The model sees the name and the description
of the namespace and loads its tools on demand. OpenAI recommends fewer than 10 tools per namespace.

.. code-block:: php

    $chat = new OpenAIResponsesChat();

    // Always available
    $chat->addTool(FunctionBuilder::buildFunctionInfo($helpdesk, 'createTicket'));

    // Loaded through tool search
    $chat->addToolNamespace('crm', 'CRM tools for customer lookup and order management.', [
        FunctionBuilder::buildFunctionInfo($crm, 'findCustomer'),
        FunctionBuilder::buildFunctionInfo($crm, 'listOpenOrders'),
    ]);
    $chat->addDeferredTool(FunctionBuilder::buildFunctionInfo($shipping, 'getShippingEta'));

    $response = $chat->generateText('Which orders of customer ACME are still open?');

Adding a deferred tool or a deferred namespace turns on the tool search.
Pass ``false`` as the fourth argument of ``addToolNamespace()`` to group tools without deferring them.
``setTools()`` replaces the tools added with ``addTool()`` only.

Let ``generateText()``, ``generateChat()`` or ``generateChatStream()`` run the tools of a tool search.
``generateChatOrReturnFunctionToCall()`` returns the functions to call, but the chat history you build from them
with ``Message`` objects keeps neither the tool search nor the namespace of a call.
Give every tool a unique name if you use this flow with tool search.

Atlas Cloud
-----------

Atlas Cloud exposes an OpenAI-compatible LLM API, so you can use it through
``OpenAIChat`` with the dedicated ``AtlasCloudConfig`` helper.

.. code-block:: php

    $config = new AtlasCloudConfig();
    $config->apiKey = 'your_atlascloud_api_key';
    $config->model = 'owl';
    $chat = new OpenAIChat($config);
    $response = $chat->generateText('what is one + one ?');

If you do not specify an api key, the ``AtlasCloudConfig`` tries to read it from
the ``ATLASCLOUD_API_KEY`` environment variable. The default base URL is
``https://api.atlascloud.ai/v1`` and the default model is ``owl``. You can
replace it with any Atlas Cloud model identifier available in your account.

Gemini
------

We support Gemini through its OpenAI-compatible API with a dedicated chat class.
Use ``GeminiAIChat`` together with ``GeminiOpenAIConfig``.

.. code-block:: php

    $config = new GeminiOpenAIConfig();
    $config->apiKey = "your_api_key";
    $config->model = 'gemini-2.0-flash';
    $chat = new GeminiAIChat($config);
    $response = $chat->generateText('what is one + one ?');

If you do not specify an api key, the ``GeminiOpenAIConfig`` tries to read it from the ``GEMINI_API_KEY`` environment variable.

Heabsy
------

`Heabsy <https://heabsy.com/platform>`_ serves open models through an OpenAI-compatible LLM API,
so you can use it through ``OpenAIChat`` with the dedicated ``HeabsyConfig`` helper.

.. code-block:: php

    $config = new HeabsyConfig();
    $config->apiKey = 'your_heabsy_api_key';
    $config->model = 'qwen38';
    $chat = new OpenAIChat($config);
    $response = $chat->generateText('what is one + one ?');

If you do not specify an api key, the ``HeabsyConfig`` tries to read it from the
``HEABSY_API_KEY`` environment variable; it never falls back to ``OPENAI_API_KEY``.
The default base URL is ``https://api.heabsy.com/v1`` and the default model is
``qwen38``, which you can change with the ``HEABSY_MODEL`` environment variable or
replace with any model id from the `Heabsy model catalog <https://heabsy.com/models>`_.
Heabsy does not provide an embeddings endpoint.

Gisoo
-----

`Gisoo <https://gisoo.pro/docs>`_ is a multi-model gateway with an OpenAI-compatible API,
so you can use it through ``OpenAIChat`` and an OpenAI embedding generator such as
``OpenAI3SmallEmbeddingGenerator`` with the dedicated ``GisooConfig`` helper.

.. code-block:: php

    $config = new GisooConfig();
    $config->apiKey = 'your_gisoo_api_key';
    $config->model = 'gpt-5.6-luna';
    $chat = new OpenAIChat($config);
    $response = $chat->generateText('what is one + one ?');

If you do not specify an api key, the ``GisooConfig`` tries to read it from the
``GISOO_API_KEY`` environment variable; it never falls back to ``OPENAI_API_KEY``.
The default base URL is ``https://gisoo.pro/api/v1`` and the default model is
``gpt-5.6-luna``, which you can change with the ``GISOO_MODEL`` environment variable or replace with
any model id from the `Gisoo model catalog <https://gisoo.pro/docs/models>`_.

MartLLM
-------

`MartLLM <https://martllm.com/docs/quickstart?ref=agent:llphant>`_ is a multi-model gateway with an OpenAI-compatible
chat API, so you can use it through ``OpenAIChat`` with the dedicated ``MartLLMConfig`` helper.

.. code-block:: php

    $config = new MartLLMConfig();
    $config->apiKey = 'your_martllm_api_key';
    $config->model = 'google/gemini-3.1-flash-lite';
    $chat = new OpenAIChat($config);
    $response = $chat->generateText('what is one + one ?');

If you do not specify an api key, the ``MartLLMConfig`` tries to read it from the
``MARTLLM_API_KEY`` environment variable; it never falls back to ``OPENAI_API_KEY``.
The default base URL is ``https://api.martllm.com/v1`` and the default model is
``google/gemini-3.1-flash-lite``, which you can change with the ``MARTLLM_MODEL`` environment variable or
replace with any model id from ``https://api.martllm.com/v1/models`` (tool calling and image input depend on the model).
MartLLM's picture, video, music and speech models use their own
endpoints, described in the `MartLLM media docs <https://martllm.com/docs/media?ref=agent:llphant>`_.

Mistral
-------

If you want to use Mistral, you can just specify the model to use using the ``MistralAIConfig`` object and pass it to the ``MistralAIChat``.
**Note that since version 0.11.0 the usage of ``MistralAIConfig`` instead of ``OpenAIConfig`` is mandatory**

.. code-block:: php

    $config = new MistralAIConfig();
    $config->apiKey = 'fakeapikey';
    $chat = new MistralAIChat($config);

Ollama
------

If you want to use Ollama, you can just specify the model to use using the ``OllamaConfig`` object and pass it to the ``OllamaChat``.

.. code-block:: php

    $config = new OllamaConfig();
    $config->model = 'llama2';
    $chat = new OllamaChat($config);

llmman
------

`llmman <https://github.com/llmmanorg/llmman>`_ is a local model runner that serves the Ollama API
on port 17434, so you can use it through ``OllamaChat`` and ``OllamaEmbeddingGenerator`` with
``LlmmanConfig``.

.. code-block:: php

    $config = new LlmmanConfig();
    $config->model = 'gemma4';
    $chat = new OllamaChat($config);
    $embeddings = new OllamaEmbeddingGenerator(new LlmmanConfig());

The default base URL is ``http://localhost:17434/api/``; override the host with the
``LLMMAN_HOST`` environment variable (``[host][:port]``).

Anthropic
---------

To call Anthropic models you have to provide an API key . You can set the ANTHROPIC_API_KEY environment variable.

.. code-block:: bash

    export ANTHROPIC_API_KEY=XXXXXX

By default, requests use ``https://api.anthropic.com`` and API version
``2023-06-01``. To use an Anthropic-compatible gateway or self-hosted endpoint,
set ``ANTHROPIC_BASE_URL`` to its base URL (the Messages API path
``/v1/messages`` is appended automatically). You can also override the API version
with ``ANTHROPIC_API_VERSION``.

.. code-block:: bash

    export ANTHROPIC_BASE_URL=https://gateway.example
    export ANTHROPIC_API_VERSION=2024-01-01

Alternatively, pass ``url`` and ``apiVersion`` to ``AnthropicConfig``. Explicit
configuration values take precedence over their environment variables.

.. code-block:: php

    $config = new AnthropicConfig(
        url: 'https://gateway.example',
        apiVersion: '2024-01-01',
    );
    $chat = new AnthropicChat($config);

You also have to specify the model to use using the ``AnthropicConfig`` object and pass it to the ``AnthropicChat``.

.. code-block:: php

    $chat = new AnthropicChat(new AnthropicConfig(AnthropicConfig::CLAUDE_3_5_SONNET));

Creating a chat with no configuration will use a CLAUDE_3_HAIKU model.

.. code-block:: php

    $chat = new AnthropicChat();

To use `Anthropic prompt caching <https://docs.anthropic.com/en/docs/build-with-claude/prompt-caching>`_,
set ``promptCaching`` to ``true``. The system message and the tool definitions
are then sent with an ephemeral cache breakpoint, so repeated requests that
share them are cheaper and faster. Note that Anthropic only caches prefixes
longer than a model-specific minimum number of tokens.

.. code-block:: php

    $chat = new AnthropicChat(new AnthropicConfig(promptCaching: true));
    $chat->setSystemMessage($longInstructions);

You can check whether the cache is actually used with ``AnthropicChat::getCacheTotalTokens()``.
It returns the cumulative number of tokens that were written to the cache
(``cache_creation_input_tokens``) or read from it (``cache_read_input_tokens``)
by all the calls made so far. These tokens are also included in ``getTotalTokens()``,
so ``getTotalTokens()`` minus ``getCacheTotalTokens()`` is the number of tokens
that were not involved in caching.

.. code-block:: php

    $chat->generateText('what is one + one ?');   // writes the system message to the cache
    $chat->generateText('what is two + one ?');   // reads the system message from the cache
    printf("Total tokens: %d\n", $chat->getTotalTokens());
    printf("Cache tokens: %d\n", $chat->getCacheTotalTokens());

If ``getCacheTotalTokens()`` stays at ``0``, the prompt is probably shorter than
the minimum cacheable length of the model, so Anthropic silently ignores the cache breakpoint.

OpenAI compatible APIs like LocalAI
------------------------------------

The most simple way to allow the call to OpenAI is to set the OPENAI_API_KEY and OPENAI_BASE_URL environment variable.

.. code-block:: bash

    export OPENAI_API_KEY=-
    export OPENAI_BASE_URL=http://localhost:8080/v1

You can also create an OpenAIConfig object and pass it to the constructor of the OpenAIChat or OpenAIEmbeddings.

.. code-block:: php

    $config = new OpenAIConfig();
    $config->apiKey = '-';
    $config->url = 'http://localhost:8080/v1';
    $chat = new OpenAIChat($config);

Here you can find a `docker compose file for running LocalAI <devx/docker-compose-localai.yml>`_ on your machine for development purposes.

Chat
----

.. note::

    This class can be used to generate content, to create a chatbot or to create a text summarizer.

The API to generate text using OpenAI will only be from the chat API.
So even if you want to generate a completion for a simple question under the hood it will use the chat API.
This is why this class is called OpenAIChat.

You can use ``OpenAIChat``, ``GeminiAIChat``, ``MistralAIChat`` or ``OllamaChat`` to generate text or to create a chat.

We can use it to simply generate text from a prompt.
This will ask directly an answer from the LLM.

.. code-block:: php

    $chat = new OpenAIChat();
    $response = $chat->generateText('what is one + one ?'); // will return something like "Two"

If you want to display in your frontend a stream of text like in ChatGPT you can use the following method.

.. code-block:: php

    $chat = new OpenAIChat();
    return $chat->generateStreamOfText('can you write me a poem of 10 lines about life ?');

You can add instruction so the LLM will behave in a specific manner.

.. code-block:: php

    $chat = new OpenAIChat();
    $chat->setSystemMessage('Whatever we ask you, you MUST answer "ok"');
    $response = $chat->generateText('what is one + one ?'); // will return "ok"

You can also provide an entire conversation to the LLM.

.. code-block:: php

    $messages = [
        Message::system('You are an experienced PHP developer.'),
        Message::user('What is the purpose of array_map?'),
        Message::assistant('The function `array_map` applies a callback to each element ...'),
        Message::user('Can you please provide an example?'),
    ];

    $response = $chat->generateChat($messages);

Get the token usage
-------------------

When using OpenAI is important to know how many token are you using
since the `model pricing <https://openai.com/api/pricing/>`_ is token based.

You can retrieve the total token usage using the ``OpenAIChat::getTotalTokens()``
function, as follows:

.. code-block:: php

    $chat = new OpenAIChat();

    $answer = $chat->generateText('what is one + one ?');
    printf("%s\n", $answer); # One plus one equals two
    printf("Total tokens usage: %d\n", $chat->getTotalTokens()); # 19

    $answer = $chat->generateText('And what is two + two ?');
    printf("%s\n", $answer); # Two plus two equals four
    printf("Total tokens usage: %d\n", $chat->getTotalTokens()); # 39

The ``getTotalTokens()`` is an incremental value that is increased on each
API call. For instance, in the previous example the first ``what is one + one ?``
generated 19 tokens and the second call 20 tokens. The total number of
tokens is than 19 + 20 = 39 tokens.

Get the last response from OpenAI
----------------------------------

If you want to inspect the last API response from OpenAI you can use the function
``OpenAIChat::getLastReponse()`` function.

This function returns an `OpenAI\\Responses\\Chat\\CreateResponse <https://github.com/openai-php/client/blob/main/src/Responses/Chat/CreateResponse.php>`_
that contains the following properties:

.. code-block:: php

    namespace OpenAI\Responses\Chat;

    class CreateResponse
    {
            public readonly string $id;
            public readonly string $object;
            public readonly int $created;
            public readonly string $model;
            public readonly ?string $systemFingerprint;
            public readonly array $choices;
            public readonly CreateResponseUsage $usage;
    }

The ``usage`` property is an object of the following `CreateResponseUsage <https://github.com/openai-php/client/blob/main/src/Responses/Chat/CreateResponseUsage.php>`_
class:

.. code-block:: php

    namespace OpenAI\Responses\Chat;

    final class CreateResponseUsage
    {
        public readonly int $promptTokens;
        public readonly ?int $completionTokens;
        public readonly int $totalTokens;
    }

For instance, if you want to have specific information for the token usage,
you can then access the ``usage`` properties and then the sub-property, as follows:

.. code-block:: php

    $chat = new OpenAIChat();

    $answer = $chat->generateText('what is the capital of Italy ?');
    $response = $chat->getLastResponse();

    printf("Prompt tokens: %d\n", $response->usage->promptTokens);
    printf("Completion tokens: %d\n", $response->usage->completionTokens);
    printf("Total tokens: %d\n", $response->usage->totalTokens);

The value of the last ``printf`` is the total usage of the last response
(promptTokens + completionTokens) and should not be confused with the
``$chat->getTotalTokens()`` function that is the sum of the previous totalTokens calls,
including the last one ``what is the capital of Italy ?``.

Images
------

Reading images
^^^^^^^^^^^^^^

With `OpenAI <tests/Integration/Chat/Vision/OpenVisionChatTest.php>`_ chat you can use images as input for your chat. For example:

.. code-block:: php

    $config = new OpenAIConfig();
    $config->model = 'gpt-4o-mini';
    $chat = new OpenAIChat($config);
    $messages = [
      VisionMessage::fromImages([
        new ImageSource('https://upload.wikimedia.org/wikipedia/commons/thumb/2/2c/Lecco_riflesso.jpg/800px-Lecco_riflesso.jpg'),
        new ImageSource('https://upload.wikimedia.org/wikipedia/commons/thumb/9/9c/Lecco_con_riflessi_all%27alba.jpg/640px-Lecco_con_riflessi_all%27alba.jpg')
      ], 'What is represented in these images?')
    ];
    $response = $chat->generateChat($messages);

Something similar works for `Anthropic <tests/Integration/Chat/AnthropicChatTest.php>`_ too. Here is an example:

.. code-block:: php

    $chat = new AnthropicChat();
    $fileContents = \file_get_contents('/path/to/my/cat_file.jpeg');
    $base64 = \base64_encode($fileContents);
    $messages = [
        new AnthropicVisionMessage([new AnthropicImage(AnthropicImageType::JPEG, $base64)], 'How many cats are there in this image? Answer in words'),
    ];
    $response = $chat->generateChat($messages);

Generating images
^^^^^^^^^^^^^^^^^

You can use the ``OpenAIImage`` to generate image.

We can use it to simply generate image from a prompt.

.. code-block:: php

    $response = $image->generateImage('A cat in the snow', OpenAIImageStyle::Vivid); // will return a LLPhant\Image\Image object

You can also use ``ModelsLabImage`` to generate images via the `ModelsLab API <https://docs.modelslab.com/image-generation/overview>`_, which supports Flux, SDXL, Stable Diffusion, and 10,000+ community fine-tuned models.

Set your API key as an environment variable:

.. code-block:: bash

    export MODELSLAB_API_KEY=your-api-key

Then generate an image from a prompt:

.. code-block:: php

    $image = new ModelsLabImage();          // reads MODELSLAB_API_KEY from env
    $image->model = 'flux';                 // default: 'flux'
    $image->width = 1024;                   // default: 1024
    $image->height = 1024;                  // default: 1024
    $image->numInferenceSteps = 30;         // default: 30
    $image->guidanceScale = 7.5;            // default: 7.5
    $image->negativePrompt = 'blurry';      // optional

    $response = $image->generateImage('A cozy cabin in the woods at dusk, watercolor style');
    echo $response->url;                    // CDN URL of the generated image

Or pass the API key directly:

.. code-block:: php

    $image = new ModelsLabImage(apiKey: 'your-api-key');

Speech to text
--------------

You can use ``OpenAIAudio`` to transcript audio files.

.. code-block:: php

    $audio = new OpenAIAudio();
    $transcription = $audio->transcribe('/path/to/audio.mp3');  //$transcription->text contains transcription

The default model is ``gpt-transcribe``. You can choose another one with ``OpenAIConfig``: in that case always set the model, because the default of ``OpenAIConfig`` is a chat model.

.. code-block:: php

    $config = new OpenAIConfig();
    $config->model = OpenAIAudioModel::GptTranscribe->value;
    $config->modelOptions = ['languages' => ['fr']];  // optional hint; whisper-1 takes 'language' => 'fr'
    $audio = new OpenAIAudio($config);
    $transcription = $audio->transcribe('/path/to/audio.mp3');
    $transcription->language;  // 'fr', the first of the detected languages
    $transcription->languages;  // ['fr'], all the detected languages
    $transcription->durationInSeconds;  // 3.0

What you get depends on the model:

- ``gpt-transcribe`` returns language codes (such as ``en``). The duration is the number of seconds billed by the provider.
- ``whisper-1``, which OpenAI shuts down on February 26, 2027, returns the language name (such as ``english``) and the duration of the audio.
- ``gpt-4o-transcribe``, which OpenAI shuts down on February 26, 2027, returns neither: ``language`` is an empty string, ``languages`` is an empty array and ``durationInSeconds`` is ``0.0``.

Translate audio into english
-----------------------------

You can use ``OpenAIAudio`` to translate audio files.

.. code-block:: php

    $audio = new OpenAIAudio();
    $translation = $audio->translate('/path/to/audio.mp3');  //$translation->text contains the english translation

Customizing System Messages in Question Answering
--------------------------------------------------

When using the ``QuestionAnswering`` class, it is possible to customize the system message to guide the AI's response style and context sensitivity according to your specific needs. This feature allows you to enhance the interaction between the user and the AI, making it more tailored and responsive to specific scenarios.

Here's how you can set a custom system message:

.. code-block:: php

    use LLPhant\Query\SemanticSearch\QuestionAnswering;

    $qa = new QuestionAnswering($vectorStore, $embeddingGenerator, $chat);

    $customSystemMessage = 'Your are a helpful assistant. Answer with conversational tone. \\n\\n{context}.';

    $qa->systemMessageTemplate = $customSystemMessage;


.. role:: raw-html(raw)
   :format: html

.. include:: footer.rst
