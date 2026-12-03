<?php

declare(strict_types=1);

use LLPhant\Chat\FunctionInfo\FunctionBuilder;
use LLPhant\Chat\FunctionInfo\FunctionRunner;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class ManualLookup
{
    public function __construct(private readonly string $webrouter, private readonly string $workDir) {}

    /**
     * Check whether the first matching PHP manual page contains a passage.
     *
     * @param  string  $query  What to look up in the PHP manual
     * @param  string  $passage  Text to check on the selected page
     */
    public function lookup(string $query, string $passage): array
    {
        if (trim($query) === '' || trim($passage) === '') {
            throw new InvalidArgumentException('A query and a passage are required.');
        }

        $search = $this->run(['search', '--provider', 'exa-mcp', '--include-domain', 'php.net',
            '--max-results', '3', '--no-data-apis', '--timeout', '20', '--', $query]);
        foreach ($search['results'] as $result) {
            $url = $result['url'];
            if (parse_url($url, PHP_URL_SCHEME) !== 'https'
                || ! in_array(parse_url($url, PHP_URL_HOST), ['php.net', 'www.php.net'], true)
                || ! str_starts_with((string) parse_url($url, PHP_URL_PATH), '/manual/')) {
                continue;
            }

            $read = $this->run(['extract', '--provider', 'jina', '--timeout', '20', '--', $url]);
            foreach ($read['documents'] as $document) {
                if ($document['url'] === $url && ($document['status_code'] ?? null) === 200) {
                    return [
                        'title' => $document['title'],
                        'url' => $url,
                        'passage_found' => stripos($document['content'], $passage) !== false,
                    ];
                }
            }

            throw new RuntimeException('Could not read the selected manual page.');
        }

        throw new RuntimeException('Search returned no PHP manual page.');
    }

    private function run(array $arguments): array
    {
        $process = proc_open(
            [$this->webrouter, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            $this->workDir,
            ['HOME' => $this->workDir, 'PATH' => '/usr/bin:/bin'],
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start WebRouter.');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new RuntimeException('WebRouter did not return a result.');
        }

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}

$executable = isset($argv[1]) ? realpath($argv[1]) : false;
if ($executable === false || ! is_executable($executable) || $argc !== 4) {
    fwrite(STDERR, "Usage: php lookup.php /path/to/webrouter 'query' 'passage'\n");
    exit(2);
}

$workDir = sys_get_temp_dir().'/llphant-manual-'.bin2hex(random_bytes(16));
if (! mkdir($workDir, 0700)) {
    throw new RuntimeException('Could not create the temporary working directory.');
}
try {
    $tool = FunctionBuilder::buildFunctionInfo(new ManualLookup($executable, $workDir), 'lookup');
    $tool->jsonArgs = json_encode(['query' => $argv[2], 'passage' => $argv[3]], JSON_THROW_ON_ERROR);
    echo json_encode(FunctionRunner::run($tool), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
} finally {
    rmdir($workDir);
}
