<?php
/** Read-only index of declared PHP test invocations. Requires PHP, not npm. */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$package = json_decode(file_get_contents($root . '/frontend/package.json'), true, 512, JSON_THROW_ON_ERROR);
$inputs = [];
foreach ($package['scripts'] as $name => $command) {
    $inputs['frontend:' . $name] = $command;
}
$inputs['CI:quality.yml'] = file_get_contents($root . '/.github/workflows/quality.yml');
$commands = [];
foreach ($inputs as $owner => $source) {
    preg_match_all('~\bphp\s+((?:\.\./)?tests/[A-Za-z0-9_.-]+\.php)([^\r\n;&|]*)~', $source, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $file = preg_replace('~^\.\./~', '', $match[1]);
        if (!is_file($root . '/' . $file)) {
            throw new RuntimeException('Declared PHP test is missing: ' . $file);
        }
        $arguments = preg_split('/\s+/', trim($match[2]), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($arguments as $argument) {
            if (!preg_match('/^--[a-z][a-z0-9-]*(?:=[a-zA-Z0-9_.-]+)?$/D', $argument)) {
                throw new RuntimeException('Nonliteral PHP test arguments need manual review: ' . $match[0]);
            }
        }
        $command = implode(' ', ['php', $file, ...$arguments]);
        $commands[$command] ??= ['file' => $file, 'arguments' => $arguments, 'command' => $command, 'declared_by' => []];
        $commands[$command]['declared_by'][] = $owner;
    }
}
ksort($commands);
foreach ($commands as &$entry) {
    $entry['declared_by'] = array_values(array_unique($entry['declared_by']));
    sort($entry['declared_by']);
}
unset($entry);
$report = [
    'schema' => 1,
    'scope' => 'Literal PHP test commands declared in frontend package scripts or quality CI. An index, not an executor or a coverage verdict; undeclared tests remain outside this inventory.',
    'invocations' => count($commands),
    'distinct_files' => count(array_unique(array_column($commands, 'file'))),
    'commands' => array_values($commands),
];
if (count($argv) === 2 && ($argv[1] ?? '') === '--json') {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} elseif (count($argv) === 1) {
    echo "Declared PHP test commands (run from the repository root):\n";
    foreach ($commands as $entry) {
        echo $entry['command'], '  [', implode(', ', $entry['declared_by']), "]\n";
    }
} else {
    fwrite(STDERR, "Usage: php tools/php-quality/list-tests.php [--json]\n");
    exit(2);
}
