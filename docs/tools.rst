Tools
=====

This feature is amazing, and it is available for OpenAI, Anthropic and Ollama (`just for a subset of its available models <https://ollama.com/blog/tool-support>`_).

OpenAI has refined its model to determine whether tools should be invoked.
To utilize this, simply send a description of the available tools to OpenAI,
either as a single prompt or within a broader conversation.

In the response, the model will provide the called tools names along with the parameter values,
if it deems the one or more tools should be called.

One potential application is to ascertain if a user has additional queries during a support interaction.
Even more impressively, it can automate actions based on user inquiries.

We made it as simple as possible to use this feature.

Let's see an example of how to use it.
Imagine you have a class that send emails.

.. code-block:: php

    class MailerExample
    {
        /**
         * This function send an email
         */
        public function sendMail(string $subject, string $body, string $email): void
        {
            echo 'The email has been sent to '.$email.' with the subject '.$subject.' and the body '.$body.'.';
        }
    }

You can create a FunctionInfo object that will describe your method to OpenAI.
Then you can add it to the OpenAIChat object.
If the response from OpenAI contains a tools' name and parameters, LLPhant will call the tool.

.. image:: assets/function-flow.png
   :alt: Function flow
   :align: center
   :width: 100%

This PHP script will most likely call the sendMail method that we pass to OpenAI.

.. code-block:: php

    $chat = new OpenAIChat();
    // This helper will automatically gather information to describe the tools
    $tool = FunctionBuilder::buildFunctionInfo(new MailerExample(), 'sendMail');
    $chat->addTool($tool);
    $chat->setSystemMessage('You are an AI that deliver information using the email system.
    When you have enough information to answer the question of the user you send a mail');
    $chat->generateText('Who is Marie Curie in one line? My email is student@foo.com');

If you want to have more control about the description of your function, you can build it manually:

.. code-block:: php

    $chat = new OpenAIChat();
    $subject = new Parameter('subject', 'string', 'the subject of the mail');
    $body = new Parameter('body', 'string', 'the body of the mail');
    $email = new Parameter('email', 'string', 'the email address');

    $tool = new FunctionInfo(
        'sendMail',
        new MailerExample(),
        'send a mail',
        [$subject, $body, $email]
    );

    $chat->addTool($tool);
    $chat->setSystemMessage('You are an AI that deliver information using the email system. When you have enough information to answer the question of the user you send a mail');
    $chat->generateText('Who is Marie Curie in one line? My email is student@foo.com');

You can safely use the following types in the Parameter object: string, int, float, bool.
The array type is supported but still experimental.

With ``AnthropicChat`` you can also tell to the LLM engine to use the results of the tool called locally as an input for the next inference.
Here is a simple example. Suppose we have a ``WeatherExample`` class with a ``currentWeatherForLocation`` method that calls an external service to get weather information.
This method gets in input a string describing the location and returns a string with the description of the current weather.

.. code-block:: php

    $chat = new AnthropicChat();
    $location = new Parameter('location', 'string', 'the name of the city, the state or province and the nation');
    $weatherExample = new WeatherExample();

    $function = new FunctionInfo(
        'currentWeatherForLocation',
        $weatherExample,
        'returns the current weather in the given location. The result contains the description of the weather plus the current temperature in Celsius',
        [$location]
    );

    $chat->addFunction($function);
    $chat->setSystemMessage('You are an AI that answers to questions about weather in certain locations by calling external services to get the information');
    $answer = $chat->generateText('What is the weather in Venice?');


Web search with Context.dev
---------------------------

``ContextSearch`` is an optional web search tool. Set ``CONTEXT_DEV_API_KEY`` or pass
an API key to its constructor. Requests use your Context.dev API credits and return
source URLs with query-relevant Highlights by default. If Highlights are unavailable,
the result labels the search description as a summary instead.

.. code-block:: php

    use LLPhant\Chat\FunctionInfo\FunctionBuilder;
    use LLPhant\Chat\OpenAIChat;
    use LLPhant\Tool\ContextSearch;

    $search = new ContextSearch();
    $chat = new OpenAIChat();
    $chat->addTool(FunctionBuilder::buildFunctionInfo($search, 'search'));
    $answer = $chat->generateText('Find the official PHP named arguments documentation.');

You can also call ``$search->search('PHP named arguments', numResults: 5)`` directly.
Search accepts 1–100 results and returns an empty string when no results are found.
Authentication errors, provider failures, malformed responses and responses over
2 MiB throw an exception. No API key is included in the tool schema.

The default HTTP client uses a 30-second timeout and does not follow redirects.
If you pass a PSR-18 client via the ``client`` argument, configure its timeout and
disable redirects on that client.


Human-in-the-Loop
-----------------

Sometimes an LLM agent needs to pause and ask the user for clarification before proceeding.
LLPhant supports this pattern through the ``HumanInTheLoopTool`` and ``generateChatOrReturnFunctionToCall``.

How it works:

1. Register a ``HumanInTheLoopTool`` as a tool the LLM can call.
2. Run your agentic loop using ``generateChatOrReturnFunctionToCall``.
3. When the LLM returns a list of ``FunctionInfo`` objects instead of a string, check whether it
   has requested the ``askUser`` tool.
4. Present the question to the human, feed the answer back as a tool-result message, and continue
   the loop.

.. code-block:: php

    use LLPhant\Chat\FunctionInfo\FunctionBuilder;
    use LLPhant\Chat\Message;
    use LLPhant\Chat\OpenAIChat;
    use LLPhant\Tool\HumanInTheLoopTool;

    $chat = new OpenAIChat();
    $chat->setSystemMessage(
        'You are a helpful travel assistant. '.
        'If you need additional information from the user, call the askUser tool.'
    );

    // By default HumanInTheLoopTool reads from STDIN.
    // You can inject a custom callable to read from any source (web request, queue, …).
    $humanTool = new HumanInTheLoopTool();
    $askUserFunction = FunctionBuilder::buildFunctionInfo($humanTool, 'askUser');
    $chat->addTool($askUserFunction);

    $messages = [Message::user('I want to book a holiday.')];

    // Agentic loop
    while (true) {
        $result = $chat->generateChatOrReturnFunctionToCall($messages);

        // The LLM produced a final text answer — we are done.
        if (is_string($result)) {
            echo $result.PHP_EOL;
            break;
        }

        // The LLM wants to call one or more tools.
        foreach ($result as $functionInfo) {
            // Resolve the tool call and collect messages to send back.
            $toolMessages = $functionInfo->callAndReturnAsOpenAIMessages();
            $messages = array_merge($messages, $toolMessages);
        }
    }

When the injected callable is not suitable for your environment (e.g. a web application), pass
your own input provider to the constructor:

.. code-block:: php

    $humanTool = new HumanInTheLoopTool(
        verbose: false,
        inputProvider: function (string $question): string {
            // Retrieve the pending question from a session or queue,
            // then return the user's answer once it is available.
            return MyApp::getUserAnswer($question);
        }
    );


Check a passage in the PHP manual
---------------------------------

The `manual lookup example <https://github.com/LLPhant/LLPhant/blob/main/examples/php-manual-lookup/lookup.php>`_
uses ``FunctionBuilder`` and ``FunctionRunner`` to call a tool directly.
It searches for an official PHP manual page, reads the first matching page, and
returns its title, URL and whether the requested text appears in the page.
This lets you inspect the source before giving the tool to a model.

From the repository root on Linux or macOS, install the optional
`WebRouter <https://github.com/Nimbleway/webrouter>`_ CLI in a separate Python
3.11+ environment. The example sends the query to Exa's keyless MCP service
and the selected public URL to Jina Reader. It uses an empty working directory
and home for the child process.

.. code-block:: shell

    composer install --no-dev
    python3 -m venv .venv-web-tools
    .venv-web-tools/bin/pip install webrouter==0.17.0
    php examples/php-manual-lookup/lookup.php .venv-web-tools/bin/webrouter \
        'PHP array_key_exists and isset with null' 'for array keys that correspond to a'

A missing passage applies to that page only. For details of the search and
extract operations, see the `WebRouter documentation <https://docs.webrouter.net/>`_.

.. role:: raw-html(raw)
   :format: html

.. include:: footer.rst
