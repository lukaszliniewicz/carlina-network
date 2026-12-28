<?php
/**
 * Every REST route that the Network's own code registers has a row in the core inventory, so the Network serves it
 * without any site adapter. The registrations are read from the source with the PHP tokeniser, because the Network
 * cannot be booted in this test. A registration whose path is complete in the source must have a row with that
 * namespace and path. A path built at run time must have a row in its namespace that contains each literal part of
 * it. A call that takes its path from a table must have a row in its namespace for each route literal of its file.
 */

declare(strict_types=1);

$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$inventory = json_decode((string) file_get_contents($plugin . '/config/route-policy-inventory.json'), true, 512, JSON_THROW_ON_ERROR);
$core_paths = [];
$core_keys = [];
foreach ($inventory['routes'] as $row) {
    $core_paths[$row['namespace']][] = $row['path'];
    $core_keys[$row['namespace'] . '|' . $row['path']] = true;
}

function network_routes_unquote(string $token): string
{
    if ($token[0] === "'") {
        return str_replace(['\\\\', "\\'"], ['\\', "'"], substr($token, 1, -1));
    }
    return str_replace(['\\\\', '\\$', '\\"'], ['\\', '$', '"'], substr($token, 1, -1));
}

/** The source text of a token, whether it is a plain character or a named token. */
function network_routes_text($token): string
{
    return is_array($token) ? $token[1] : $token;
}

/** Tokens without whitespace and comments. */
function network_routes_significant(array $tokens): array
{
    return array_values(array_filter(
        $tokens,
        static fn($t) => !(is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
    ));
}

/** Split a token list on a separator that sits outside brackets. */
function network_routes_split(array $tokens, string $separator): array
{
    $parts = [[]];
    $depth = 0;
    foreach ($tokens as $t) {
        if ($t === '(' || $t === '[' || $t === '{') $depth++;
        if ($t === ')' || $t === ']' || $t === '}') $depth--;
        if ($t === $separator && $depth === 0) {
            $parts[] = [];
            continue;
        }
        $parts[count($parts) - 1][] = $t;
    }
    return $parts;
}

/** Names bound to one value in a file: variables and properties assigned a literal, and class constants. */
function network_routes_bindings(array $tokens): array
{
    $tokens = network_routes_significant($tokens);
    $vars = [];
    $consts = [];
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_VARIABLE && $i + 2 < $n && $tokens[$i + 1] === '=' && is_array($tokens[$i + 2]) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING) {
            $vars[substr($t[1], 1)][] = network_routes_unquote($tokens[$i + 2][1]);
        }
        if (is_array($t) && $t[0] === T_CONST) {
            $name = null;
            for ($j = $i + 1; $j < $n; $j++) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAMESPACE], true)) { $name = $tokens[$j][1]; break; }
            }
            $k = $j + 1;
            if ($name !== null && ($tokens[$k] ?? null) === '=' && is_array($tokens[$k + 1] ?? null) && $tokens[$k + 1][0] === T_CONSTANT_ENCAPSED_STRING) {
                $consts[$name][] = network_routes_unquote($tokens[$k + 1][1]);
            }
        }
    }
    return ['vars' => $vars, 'consts' => $consts];
}

/** The value of a single token list, or null when the source does not fix it. */
function network_routes_value(array $tokens, array $bindings): ?string
{
    $tokens = network_routes_significant($tokens);
    if ($tokens === []) return null;
    if (count($tokens) === 1 && is_array($tokens[0]) && $tokens[0][0] === T_CONSTANT_ENCAPSED_STRING) {
        return network_routes_unquote($tokens[0][1]);
    }
    // Only the namespace variables are read by name: other local names, such as a loop's $path, are reused in
    // other functions of the same file, so their value is left to the literal parts of the expression.
    if (count($tokens) === 1 && is_array($tokens[0]) && $tokens[0][0] === T_VARIABLE && in_array(substr($tokens[0][1], 1), ['ns', 'namespace'], true)) {
        $values = array_unique($bindings['vars'][substr($tokens[0][1], 1)] ?? []);
        return count($values) === 1 ? reset($values) : null;
    }
    // $this->namespace or $this->rest_base
    if (count($tokens) === 3 && is_array($tokens[0]) && $tokens[0][1] === '$this' && network_routes_text($tokens[1]) === '->' && is_array($tokens[2])) {
        $values = array_unique($bindings['vars'][$tokens[2][1]] ?? []);
        return count($values) === 1 ? reset($values) : null;
    }
    // self::NAME or static::NAME
    if (count($tokens) === 3 && is_array($tokens[0]) && in_array($tokens[0][1], ['self', 'static'], true) && network_routes_text($tokens[1]) === '::' && is_array($tokens[2])) {
        $values = array_unique($bindings['consts'][$tokens[2][1]] ?? []);
        return count($values) === 1 ? reset($values) : null;
    }
    // A concatenation of values.
    $parts = network_routes_split($tokens, '.');
    if (count($parts) > 1) {
        $joined = '';
        foreach ($parts as $part) {
            $value = network_routes_value($part, $bindings);
            if ($value === null) return null;
            $joined .= $value;
        }
        return $joined;
    }
    return null;
}

/** The literal parts of an expression that is not fully fixed by the source. */
function network_routes_literal_parts(array $tokens): array
{
    $literals = [];
    foreach (network_routes_significant($tokens) as $t) {
        // The text between the variables of an interpolated double-quoted route is literal too.
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            $literals[] = trim(network_routes_unquote($t[1]), '/');
        } elseif (is_array($t) && $t[0] === T_ENCAPSED_AND_WHITESPACE) {
            $literals[] = trim(network_routes_unquote('"' . $t[1] . '"'), '/');
        }
    }
    return array_values(array_filter($literals, static fn($s) => strlen($s) >= 4));
}

$registrations = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = $file->getPathname();
    if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/') || str_contains($path, '/node_modules/') || str_contains($path, '/tests/')) {
        continue;
    }
    $tokens = token_get_all((string) file_get_contents($path));
    $bindings = network_routes_bindings($tokens);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== 'register_rest_route') continue;
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT], true)) $j++;
        if (($tokens[$j] ?? null) !== '(') continue;
        $depth = 0;
        $args = [[], []];
        $index = 0;
        for ($k = $j; $k < $n; $k++) {
            $u = $tokens[$k];
            if ($u === '(' || $u === '[' || $u === '{') { $depth++; if ($depth === 1) continue; }
            if ($u === ')' || $u === ']' || $u === '}') { $depth--; if ($depth === 0) break; }
            if ($u === ',' && $depth === 1) { $index++; if ($index > 1) break; continue; }
            if ($index < 2 && $depth >= 1) $args[$index][] = $u;
        }
        $registrations[] = [
            'file' => substr($path, strlen($plugin) + 1),
            'line' => $t[2],
            'namespace' => network_routes_value($args[0], $bindings),
            'route' => network_routes_value($args[1], $bindings),
            'route_tokens' => $args[1],
            'bindings' => $bindings,
            'source' => $path,
        ];
    }
}

$failures = [];
$exact = 0;
$by_parts = 0;
$by_table = 0;
foreach ($registrations as $r) {
    $where = "{$r['file']}:{$r['line']}";
    if ($r['namespace'] === null) {
        $failures[] = "$where: the namespace is not fixed by the source";
        continue;
    }
    $namespace = $r['namespace'];
    if ($r['route'] !== null) {
        $full = '/' . trim($namespace, '/') . '/' . trim($r['route'], '/');
        if (!isset($core_keys[$namespace . '|' . $full])) {
            $failures[] = "$where: no core row for $namespace $full";
        } else {
            $exact++;
        }
        continue;
    }
    $parts = network_routes_literal_parts($r['route_tokens']);
    if ($parts !== []) {
        $by_parts++;
        foreach ($parts as $part) {
            $found = false;
            foreach ($core_paths[$namespace] ?? [] as $core_path) {
                if (str_contains($core_path, $part)) { $found = true; break; }
            }
            if (!$found) $failures[] = "$where: no core row in $namespace contains '$part'";
        }
        continue;
    }
    // The path comes from a route table in the same file: every route key of the table needs a core row. A key is a
    // literal followed by => or by the concatenation that completes it.
    $by_table++;
    $tokens = network_routes_significant(token_get_all((string) file_get_contents($r['source'])));
    foreach ($tokens as $index => $t) {
        if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING) continue;
        $next = network_routes_text($tokens[$index + 1] ?? '');
        if ($next !== '=>' && $next !== '.') continue;
        $literal = network_routes_unquote($t[1]);
        if (!str_starts_with($literal, '/') || strlen($literal) < 4) continue;
        $found = false;
        foreach ($core_paths[$namespace] ?? [] as $core_path) {
            if (str_starts_with($core_path, '/' . trim($namespace, '/') . $literal) || str_contains($core_path, $literal)) { $found = true; break; }
        }
        if (!$found) $failures[] = "$where: no core row in $namespace for the table route '$literal'";
    }
}

if (count($registrations) < 400) {
    fwrite(STDERR, 'FAIL: only ' . count($registrations) . " registrations were read; the reader is broken\n");
    exit(1);
}
if ($failures !== []) {
    fwrite(STDERR, "FAIL: a route the Network registers has no core row:\n  " . implode("\n  ", array_slice($failures, 0, 40)) . "\n");
    exit(1);
}
echo 'PASS: ' . count($registrations) . " route registrations of the Network's code have core rows ($exact exact, $by_parts built at run time, $by_table from a table).\n";
