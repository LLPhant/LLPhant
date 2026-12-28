<?php

namespace LLPhant\Chat\FunctionInfo;

class ToolFormatter
{
    /**
     * @param  FunctionInfo[]  $functions
     * @return mixed[]
     */
    public static function formatFunctionsToOpenAITools(array $functions): array
    {
        if ($functions === []) {
            return [];
        }

        $toolsOpenAI = [];
        foreach ($functions as $function) {
            $toolsOpenAI[] = self::formatOneToolToOpenAI($function);
        }

        return $toolsOpenAI;
    }

    /**
     * @return mixed[]
     *
     * @throws \Exception
     */
    public static function formatOneToolToOpenAI(FunctionInfo $functionInfo): array
    {
        $parametersOpenAI = [];
        foreach ($functionInfo->parameters as $parameter) {
            $param = FunctionFormatter::formatParameter($parameter);
            $parametersOpenAI[$parameter->name] = $param;
        }

        if ($parametersOpenAI === []) {
            return [
                'type' => 'function',
                'function' => [
                    'name' => $functionInfo->name,
                    'description' => $functionInfo->description,
                    'parameters' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                        'required' => [],
                    ],
                ],
            ];
        }

        $requiredParametersOpenAI = [];
        foreach ($functionInfo->requiredParameters as $requiredParameter) {
            $requiredParametersOpenAI[] = $requiredParameter->name;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $functionInfo->name,
                'description' => $functionInfo->description,
                'parameters' => [
                    'type' => 'object',
                    'properties' => $parametersOpenAI,
                    'required' => $requiredParametersOpenAI,
                ],
            ],
        ];
    }

    /**
     * Formats tools for the OpenAI Responses API, which expects the function fields at the top level of each tool.
     *
     * @param  FunctionInfo[]  $functions
     * @return array<int, array<string, mixed>>
     */
    public static function formatFunctionsToOpenAIResponsesTools(array $functions, bool $deferLoading = false): array
    {
        $tools = [];
        foreach ($functions as $function) {
            $tools[] = self::formatOneToolToOpenAIResponses($function, $deferLoading);
        }

        return $tools;
    }

    /**
     * Formats one tool for the OpenAI Responses API.
     * A deferred tool is not sent to the model up front: the model loads it through tool search when it needs it.
     *
     * @return array<string, mixed>
     */
    public static function formatOneToolToOpenAIResponses(FunctionInfo $functionInfo, bool $deferLoading = false): array
    {
        /** @var array{function: array<string, mixed>} $tool */
        $tool = self::formatOneToolToOpenAI($functionInfo);
        // Strict mode would need every optional parameter to be nullable and required, which LLPhant schemas are not
        $responsesTool = ['type' => 'function', ...$tool['function'], 'strict' => false];

        if ($deferLoading) {
            $responsesTool['defer_loading'] = true;
        }

        return $responsesTool;
    }

    /**
     * Formats a group of tools as a namespace of the OpenAI Responses API.
     * The model sees the name and description of the namespace and loads its tools through tool search.
     *
     * @param  FunctionInfo[]  $functions
     * @return array{type: string, name: string, description: string, tools: array<int, array<string, mixed>>}
     */
    public static function formatNamespaceToOpenAIResponses(string $name, string $description, array $functions, bool $deferLoading = true): array
    {
        return [
            'type' => 'namespace',
            'name' => $name,
            'description' => $description,
            'tools' => self::formatFunctionsToOpenAIResponsesTools($functions, $deferLoading),
        ];
    }

    /**
     * @return array{type: string, name: string}|null
     */
    public static function formatOpenAIResponsesToolChoice(?FunctionInfo $requiredFunction): ?array
    {
        if (! $requiredFunction instanceof FunctionInfo) {
            return null;
        }

        return [
            'type' => 'function',
            'name' => $requiredFunction->name,
        ];
    }

    /**
     * @return array{type: string, function: array{name: string}}|null
     */
    public static function formatToolChoice(?FunctionInfo $requiredFunction): ?array
    {
        if (! $requiredFunction instanceof FunctionInfo) {
            return null;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $requiredFunction->name,
            ],
        ];
    }
}
