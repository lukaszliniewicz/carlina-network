#!/usr/bin/env node
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import {
  mkdtemp,
  mkdir,
  readFile,
  readdir,
  realpath,
  copyFile,
  writeFile,
  rename,
  rm,
  stat,
  lstat,
} from "node:fs/promises";
import { readFileSync, statSync } from "node:fs";
import { homedir, tmpdir } from "node:os";
import {
  dirname,
  extname,
  isAbsolute,
  join,
  relative,
  resolve,
  sep,
} from "node:path";
import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import {
  buildCatalogueIndex,
  catalogueIndexText,
  correctTranslations,
  fillTranslations,
  missingReport,
  parsePo,
} from "./i18n-catalogue.mjs";

const DEFAULT_EXCLUDES = [
  "node_modules",
  "vendor",
  "build",
  "dist",
  "archive",
  "_archive",
  "tests",
  ".git",
];
// Where the workstation keeps the WP-CLI that .github/workflows/quality.yml pins
// (checksum-verified when it was put there; see RELEASING.md).
const PINNED_WP_CLI = join(
  process.env.XDG_DATA_HOME || join(homedir(), ".local", "share"),
  "iarf-tools",
  "wp-cli-2.12.0.phar",
);
// The catalogue index this product ships (Site Platform
// contracts/catalogue-index/v1): its label as people know it, and the
// plugin header its packaging takes the version from.
const CATALOGUE_INDEX_LABEL = "IARF Network";
const CATALOGUE_INDEX_VERSION_FILE =
  "wp-content/plugins/iarf-network/iarf-network.php";
const SOURCE_EXTENSIONS = new Set([".php", ".js", ".jsx", ".ts", ".tsx"]);
const JS_EXTENSIONS = new Set([".js", ".jsx", ".ts", ".tsx"]);
const CALLS = new Map([
  ["__", [0, 1]],
  ["_x", [0, 1, 2]],
  ["_n", [0, 1, 3]],
  ["_nx", [0, 1, 3, 4]],
]);
// Scans PHP calls for a literal text domain. make-pot drops dynamic msgids in both passes, so a
// call such as __( $label, 'iarf' ) never reaches the POT comparison.
const PHP_DOMAIN_SCAN = String.raw`$domain = $argv[2];
$files = file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$targets = [
    '__' => 1,
    '_e' => 1,
    '_x' => 2,
    '_ex' => 2,
    '_n' => 3,
    '_nx' => 4,
    '_n_noop' => 2,
    '_nx_noop' => 3,
    'esc_html__' => 1,
    'esc_html_e' => 1,
    'esc_html_x' => 2,
    'esc_attr__' => 1,
    'esc_attr_e' => 1,
    'esc_attr_x' => 2,
];
$found = ['foreign' => [], 'dynamic' => []];
foreach ($files as $path) {
    $source = file_get_contents($path);
    $tokens = token_get_all($source);
    $count = count($tokens);
    $offsets = [];
    $offset = 0;
    foreach ($tokens as $i => $token) {
        $offsets[$i] = $offset;
        $offset += is_array($token) ? strlen($token[1]) : strlen($token);
    }
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING) {
            continue;
        }
        $name = strtolower($token[1]);
        if (!isset($targets[$name])) {
            continue;
        }
        $prev = $i - 1;
        while ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $prev--;
        }
        if ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }
        $next = $i + 1;
        while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
            $next++;
        }
        if ($next >= $count || $tokens[$next] !== '(') {
            continue;
        }
        $depth = 0;
        $argStart = null;
        $args = [];
        for ($j = $next; $j < $count; $j++) {
            $tok = $tokens[$j];
            $text = is_array($tok) ? $tok[1] : $tok;
            if ($text === '(' || $text === '[' || $text === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($depth === 1) {
                    $argStart = $offsets[$j] + strlen($text);
                }
                continue;
            }
            if ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
                if ($depth === 0) {
                    if ($argStart !== null) {
                        $args[] = substr($source, $argStart, $offsets[$j] - $argStart);
                    }
                    break;
                }
                continue;
            }
            if ($text === ',' && $depth === 1) {
                $args[] = substr($source, $argStart, $offsets[$j] - $argStart);
                $argStart = $offsets[$j] + strlen($text);
            }
        }
        $line = substr_count(substr($source, 0, $offsets[$i]), "\n") + 1;
        $index = $targets[$name];
        $ref = ['file' => $path, 'line' => $line, 'function' => $name];
        if (!array_key_exists($index, $args)) {
            $found['dynamic'][] = $ref;
            continue;
        }
        $raw = trim($args[$index]);
        $quote = $raw !== '' ? $raw[0] : '';
        if (($quote === "'" || $quote === '"') && substr($raw, -1) === $quote) {
            $inner = substr($raw, 1, -1);
            if (strpos($inner, $quote) === false && strpos($inner, '$') === false && strpos($inner, '\\') === false) {
                if ($inner !== $domain) {
                    $ref['domain'] = $inner;
                    $found['foreign'][] = $ref;
                }
                continue;
            }
        }
        $found['dynamic'][] = $ref;
    }
}
echo json_encode($found);`;

function fail(message) {
  throw new Error(message);
}
function command(program, args, cwd) {
  const result = spawnSync(program, args, {
    cwd,
    encoding: "utf8",
    timeout: 120000,
    maxBuffer: 8 * 1024 * 1024,
  });
  if (result.error) fail(`${program}: ${result.error.message}`);
  if (result.status !== 0)
    fail(
      `${program} ${args.slice(0, 3).join(" ")} failed (${result.status}): ${(result.stderr || result.stdout).trim().slice(0, 3000)}`,
    );
  return `${result.stdout}${result.stderr}`;
}
function relPath(root, path) {
  const rel = relative(root, path).split(sep).join("/");
  if (rel === ".." || rel.startsWith("../") || isAbsolute(rel))
    fail(`path escapes config directory: ${path}`);
  return rel || ".";
}
async function safePath(root, input, mustExist = true) {
  if (
    typeof input !== "string" ||
    !input ||
    isAbsolute(input) ||
    input.split(/[\\/]/).includes("..")
  )
    fail(`invalid relative path: ${input}`);
  const path = resolve(root, input);
  relPath(root, path);
  let cursor = root;
  for (const part of relative(root, path).split(sep)) {
    cursor = join(cursor, part);
    try {
      if ((await lstat(cursor)).isSymbolicLink())
        fail(`symlink path rejected: ${cursor}`);
    } catch (error) {
      if (error.code !== "ENOENT" || mustExist) throw error;
    }
  }
  if (mustExist) relPath(root, await realpath(path));
  return path;
}
function globPattern(value) {
  if (
    typeof value !== "string" ||
    !value ||
    isAbsolute(value) ||
    value.split(/[\\/]/).includes("..")
  )
    fail(`invalid exclude: ${value}`);
  const escaped = value
    .replace(/[.+^${}()|[\]\\]/g, "\\$&")
    .replace(/\*\*/g, "\u0000")
    .replace(/\*/g, "[^/]*")
    .replace(/\u0000/g, ".*")
    .replace(/\?/g, "[^/]");
  return new RegExp(`^(?:${escaped})(?:/|$)`);
}
function excluded(rel, custom) {
  const parts = rel.split("/");
  return (
    parts.some((part) => DEFAULT_EXCLUDES.includes(part)) ||
    custom.some((re) => re.test(rel))
  );
}
async function collect(root, roots, custom) {
  const found = new Set();
  async function visit(path) {
    const rel = relPath(root, path);
    if (excluded(rel, custom) || /\.d\.(?:ts|mts|cts)$/i.test(rel)) return;
    if ((await lstat(path)).isSymbolicLink())
      fail(`symlink source rejected: ${path}`);
    const info = await stat(path);
    if (info.isDirectory()) {
      for (const entry of (await readdir(path)).sort())
        await visit(join(path, entry));
    } else if (info.isFile() && SOURCE_EXTENSIONS.has(extname(path)))
      found.add(path);
  }
  for (const path of roots) await visit(path);
  return [...found].sort();
}
function stringArg(ts, arg) {
  if (
    arg &&
    (ts.isStringLiteral(arg) || ts.isNoSubstitutionTemplateLiteral(arg))
  )
    return arg.text;
  return null;
}
function translatorComments(ts, text, node) {
  for (let ancestor = node; ancestor; ancestor = ancestor.parent) {
    const ranges =
      ts.getLeadingCommentRanges(text, ancestor.getFullStart()) || [];
    const comments = ranges
      .map((range) => text.slice(range.pos, range.end))
      .filter((comment) => /translators\s*:/i.test(comment));
    if (comments.length) return comments;
  }
  return [];
}
export function enumerate(ts, text, filename, domain, report) {
  const sf = ts.createSourceFile(
    filename,
    text,
    ts.ScriptTarget.Latest,
    true,
    filename.endsWith("x") ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
  );
  const calls = [];
  function walk(node) {
    if (ts.isCallExpression(node) && ts.isIdentifier(node.expression)) {
      const name = node.expression.text;
      if (name === "t" || name === "tn")
        report.wrappers.push(
          `${filename}:${sf.getLineAndCharacterOfPosition(node.getStart(sf)).line + 1} ${name}`,
        );
      const positions = CALLS.get(name);
      if (positions) {
        const values = positions.map((index) =>
          stringArg(ts, node.arguments[index]),
        );
        const line =
          sf.getLineAndCharacterOfPosition(node.getStart(sf)).line + 1;
        if (values.some((value) => value === null))
          report.dynamic.push(`${filename}:${line} ${name}`);
        else if (values.at(-1) !== domain)
          report.foreign.push(
            `${filename}:${line} ${name} domain=${values.at(-1)}`,
          );
        else
          calls.push({
            name,
            values,
            line,
            start: node.getStart(sf),
            end: node.getEnd(),
            translatorComments: translatorComments(ts, text, node),
            key: JSON.stringify([name, values]),
          });
      }
    }
    ts.forEachChild(node, walk);
  }
  walk(sf);
  return calls;
}
function sourceMappedLine(ts, mappings, emittedText, offset) {
  const before = emittedText.slice(0, offset);
  const lines = before.split("\n");
  const line = lines.length - 1;
  const column = lines.at(-1).length;
  let prior = null;
  let next = null;
  for (const segment of ts.decodeMappings(mappings)) {
    if (
      segment.generatedLine < line ||
      (segment.generatedLine === line && segment.generatedCharacter <= column)
    )
      prior = segment;
    else if (segment.generatedLine === line) {
      next = segment;
      break;
    } else break;
  }
  const selected = prior?.generatedLine === line ? prior : next;
  if (!selected || selected.sourceLine === undefined)
    fail(`missing source-map segment for emitted line ${line + 1}`);
  return selected.sourceLine + 1;
}
export function isolateProjectedCalls(emitted, calls, filename) {
  const ordered = [...calls].sort((a, b) => a.start - b.start);
  let cursor = 0;
  let isolated = "";
  for (const call of ordered) {
    if (
      call.start < cursor ||
      call.end <= call.start ||
      call.end > emitted.length
    )
      fail(`nested or invalid projected gettext calls: ${filename}`);
    isolated += emitted.slice(cursor, call.start);
    isolated += `(\n${(call.translatorComments || []).join("\n")}${call.translatorComments?.length ? "\n" : ""}${emitted.slice(call.start, call.end)}\n)`;
    cursor = call.end;
  }
  return isolated + emitted.slice(cursor);
}
function poQuoted(value) {
  return JSON.stringify(value).replace(/\\u([0-9a-f]{4})/gi, (_, digits) =>
    String.fromCharCode(parseInt(digits, 16)),
  );
}
function potEntries(text) {
  const entries = [];
  let current = null;
  let field = null;
  const unquote = (line) => {
    const match = /^"(.*)"$/.exec(line.trim());
    if (!match) return "";
    return match[1].replace(/\\(.)/g, (_, ch) => {
      if (ch === "n") return "\n";
      if (ch === "t") return "\t";
      if (ch === "r") return "\r";
      return ch;
    });
  };
  const append = (name, value) => {
    if (!current) current = {};
    current[name] = (current[name] ?? "") + value;
  };
  for (const line of text.split("\n")) {
    if (line.trim() === "") {
      if (current?.msgid) entries.push(current);
      current = null;
      field = null;
      continue;
    }
    if (line.startsWith("#:")) {
      if (!current) current = {};
      current.refs = [
        ...(current.refs ?? []),
        ...line.slice(2).trim().split(/\s+/).filter(Boolean),
      ];
      field = null;
      continue;
    }
    if (line.startsWith("#")) {
      field = null;
      continue;
    }
    const match = /^([a-z_]+)(?:\[\d+\])?\s+(".*")$/.exec(line);
    if (match) {
      field = match[1];
      append(field, unquote(match[2]));
      continue;
    }
    if (line.startsWith('"') && field) append(field, unquote(line));
  }
  if (current?.msgid) entries.push(current);
  return entries;
}
function potKey(entry) {
  return `${entry.msgctxt ?? ""}\u0004${entry.msgid}`;
}
function expectedPot(calls) {
  const unique = new Map();
  for (const call of calls) {
    const { name, values } = call;
    const context =
      name === "_x" ? values[1] : name === "_nx" ? values[2] : null;
    const key = JSON.stringify([
      context,
      values[0],
      name === "_n" || name === "_nx" ? values[1] : null,
    ]);
    unique.set(key, {
      context,
      singular: values[0],
      plural: name === "_n" || name === "_nx" ? values[1] : null,
    });
  }
  return [
    'msgid ""',
    'msgstr ""',
    '"Content-Type: text/plain; charset=UTF-8\\n"',
    "",
    ...[...unique.values()].flatMap(({ context, singular, plural }) => [
      ...(context === null ? [] : [`msgctxt ${poQuoted(context)}`]),
      `msgid ${poQuoted(singular)}`,
      ...(plural === null
        ? ['msgstr ""']
        : [`msgid_plural ${poQuoted(plural)}`, 'msgstr[0] ""', 'msgstr[1] ""']),
      "",
    ]),
  ].join("\n");
}
function normalizePot(text) {
  return text
    .split("\n")
    .map((line) =>
      line
        .replace(/[ \t]+$/g, "")
        .replace(/^"POT-Creation-Date: .*\\n"$/, '"POT-Creation-Date: \\n"'),
    )
    .join("\n");
}
function rewriteReferences(pot, lineMap) {
  return pot.replace(
    /^#: (.+)$/gm,
    (_, refs) =>
      "#: " +
      refs
        .split(/\s+/)
        .map((ref) => {
          const match = /^(.*):(\d+)$/.exec(ref);
          if (!match) return ref;
          const mapping = lineMap.get(`${match[1]}:${match[2]}`);
          if (
            match[1].endsWith(".js") &&
            lineMap.has(`${match[1]}:*`) &&
            !mapping
          )
            fail(`unmapped typed source reference: ${ref}`);
          return mapping || ref;
        })
        .join(" "),
  );
}
// The checked-in template names each source file once per entry, one to a line and
// without line numbers: an edit that only moves a string is then not a change to it.
export function fileReferences(pot) {
  let seen = new Set();
  return pot
    .split("\n")
    .flatMap((line) => {
      if (!line.startsWith("#: ")) {
        if (line === "") seen = new Set();
        return [line];
      }
      const files = line
        .slice(3)
        .split(/\s+/)
        .map((ref) => ref.replace(/:\d+$/, ""))
        .filter((file) => file && !seen.has(file) && seen.add(file));
      return files.map((file) => `#: ${file}`);
    })
    .join("\n");
}
function references(pot) {
  const refs = new Set();
  for (const line of pot.split("\n"))
    if (line.startsWith("#: "))
      for (const match of line.matchAll(
        /([^\s:]+\.(?:jsx|tsx|js|ts))(?::\d+)?/g,
      ))
        refs.add(match[1]);
  return refs;
}
// A plural entry holds one form per plural form of the locale (one in Japanese); an
// untranslated entry is a single empty string.
export function jedEntryMatches(value, plural, header) {
  if (!Array.isArray(value)) return false;
  if (!plural || (value.length === 1 && value[0] === "")) return true;
  const forms = /nplurals\s*=\s*(\d+)/.exec(header?.["plural-forms"] ?? "");
  return value.length === (forms ? Number(forms[1]) : 2);
}
export function expectedJedEntries(calls) {
  const entries = new Map();
  for (const { name, values } of calls) {
    const context =
      name === "_x" ? values[1] : name === "_nx" ? values[2] : null;
    entries.set(
      `${context === null ? "" : context + "\u0004"}${values[0]}`,
      name === "_n" || name === "_nx",
    );
  }
  return entries;
}
const IMPORT_SUFFIXES = [
  "",
  ".ts",
  ".tsx",
  ".js",
  ".jsx",
  "/index.ts",
  "/index.tsx",
  "/index.js",
  "/index.jsx",
];
// Imports that bundle as assets, never as script modules with gettext calls.
const ASSET_IMPORT =
  /\.(?:css|scss|svg|png|jpe?g|gif|webp|avif|ico|woff2?|ttf|otf|json|html|md|txt|mp3|mp4|webm|vtt)$/i;
function isFile(path) {
  try {
    return statSync(path).isFile();
  } catch {
    return false;
  }
}
/**
 * Source files a script handle can load: its entry and everything reachable through static
 * and dynamic imports. Relative imports and the configured alias prefixes are followed;
 * packages are not. An import that resolves to nothing fails, so a handle's catalogue never
 * silently misses a module.
 */
export function reachableFiles(ts, root, entry, aliases = []) {
  const seen = new Set();
  const queue = [entry];
  while (queue.length) {
    const file = queue.pop();
    if (seen.has(file)) continue;
    seen.add(file);
    if (!JS_EXTENSIONS.has(extname(file))) continue;
    const { importedFiles } = ts.preProcessFile(
      readFileSync(file, "utf8"),
      true,
      true,
    );
    for (const { fileName } of importedFiles) {
      const specifier = fileName.split("?")[0];
      const alias = aliases.find(([prefix]) => specifier.startsWith(prefix));
      const base = alias
        ? join(alias[1], specifier.slice(alias[0].length))
        : specifier.startsWith(".")
          ? resolve(dirname(file), specifier)
          : null;
      if (base === null) continue;
      const found = IMPORT_SUFFIXES.map((suffix) => base + suffix).find(isFile);
      if (found) queue.push(found);
      else if (!ASSET_IMPORT.test(specifier))
        fail(`unresolved import in ${relPath(root, file)}: ${fileName}`);
    }
  }
  return new Set([...seen].map((file) => relPath(root, file)));
}
/** A relative or aliased import resolved to a file, as reachableFiles resolves it; null for a package or an asset. */
export function resolveImport(file, fileName, aliases) {
  const specifier = fileName.split("?")[0];
  const alias = aliases.find(([prefix]) => specifier.startsWith(prefix));
  const base = alias
    ? join(alias[1], specifier.slice(alias[0].length))
    : specifier.startsWith(".")
      ? resolve(dirname(file), specifier)
      : null;
  if (base === null) return null;
  return IMPORT_SUFFIXES.map((suffix) => base + suffix).find(isFile) ?? null;
}

/** The files reachable from an entry through static and dynamic imports; a stop file is reached but not entered. */
function reachFrom(ts, entry, aliases, stopAt = new Set()) {
  const seen = new Set();
  const queue = [entry];
  while (queue.length) {
    const file = queue.pop();
    if (seen.has(file)) continue;
    seen.add(file);
    if (!JS_EXTENSIONS.has(extname(file))) continue;
    const { importedFiles } = ts.preProcessFile(
      readFileSync(file, "utf8"),
      true,
      true,
    );
    for (const { fileName } of importedFiles) {
      const found = resolveImport(file, fileName, aliases);
      if (found && !stopAt.has(found)) queue.push(found);
    }
  }
  return seen;
}

/**
 * The members app's catalogue split by feature. Each lazy route loads one feature's files, so a message used only by
 * one feature's files goes in that feature's part. A message the start-up path uses, or two features share, stays in
 * the core catalogue, which every page of the app loads before any part.
 */
export function partitionCatalogue(ts, root, entry, aliases, routesFile, callsByFile) {
  const routeRoots = new Map();
  const routeText = readFileSync(routesFile, "utf8");
  for (const match of routeText.matchAll(/import\(\s*["']([^"']+)["']\s*\)/g)) {
    const target = resolveImport(routesFile, match[1], aliases);
    if (!target)
      fail(`unresolved route import in ${relPath(root, routesFile)}: ${match[1]}`);
    const feature = /[\\/]features[\\/]([^\\/]+)[\\/]/.exec(target)?.[1];
    if (!feature) fail(`route outside a feature folder: ${relPath(root, target)}`);
    routeRoots.set(target, feature);
  }
  const core = reachFrom(ts, entry, aliases, new Set(routeRoots.keys()));
  // A start-up file that imports a route module itself would run it before its part exists, and the module's messages
  // would go to that route's part. Routes load through the route table, which gives each one its part.
  for (const file of core) {
    if (file === routesFile || !JS_EXTENSIONS.has(extname(file))) continue;
    for (const { fileName } of ts.preProcessFile(readFileSync(file, "utf8"), true, true).importedFiles) {
      const target = resolveImport(file, fileName, aliases);
      if (target && routeRoots.has(target))
        fail(
          `${relPath(root, file)} imports the route module ${relPath(root, target)} directly, so its messages would go to that route's part, which loads only when the route opens. Import it through ${relPath(root, routesFile)}, or move the code the start-up path needs out of the route.`,
        );
    }
  }
  const features = [...routeRoots].map(([file, part]) => ({
    part,
    files: reachFrom(ts, file, aliases),
  }));
  const files = reachFrom(ts, entry, aliases);
  const usage = new Map();
  for (const file of files) {
    const homes = new Set(core.has(file) ? ["core"] : []);
    for (const { part, files: reached } of features)
      if (reached.has(file)) homes.add(part);
    for (const call of callsByFile.get(relPath(root, file)) ?? []) {
      const [key] = expectedJedEntries([call]).keys();
      if (!usage.has(key)) usage.set(key, { homes: new Set(), calls: [] });
      const record = usage.get(key);
      for (const home of homes) record.homes.add(home);
      record.calls.push(call);
    }
  }
  // Every feature a route loads gets its part, even with no messages: the page then has no missing-part warning.
  const parts = new Map([...new Set(routeRoots.values())].map((feature) => [feature, []]));
  let coreCalls = [];
  for (const { homes, calls } of usage.values()) {
    if (homes.size === 1 && !homes.has("core")) {
      const [part] = homes;
      parts.set(part, [...parts.get(part), ...calls]);
    } else {
      coreCalls = coreCalls.concat(calls);
    }
  }
  return { core: coreCalls, parts, files, coreFiles: core };
}

function jedJson(value) {
  // As WP-CLI writes it: "</script>" can never close the inline script that carries it.
  return JSON.stringify(value).replace(/\//g, "\\/");
}
/**
 * A handle's catalogue as a script file: the same wp.i18n.setLocaleData call
 * core prints inline, so a page can link to it and the browser keep it until
 * it changes (inc/localisation.php serves it; core's inline copy stands
 * without the file).
 *
 * @param {string} domain Text domain.
 * @param {string} jedText Jed JSON for one handle.
 * @returns {string} JavaScript source.
 */
export function translationScript(domain, jedText) {
  const jed = JSON.parse(jedText);
  return `( function( domain, translations ) {
	var localeData = translations.locale_data[ domain ] || translations.locale_data.messages;
	localeData[ "" ].domain = domain;
	wp.i18n.setLocaleData( localeData, domain );
} )( ${JSON.stringify(domain)}, ${jedJson({ locale_data: jed.locale_data })} );
`;
}
// Paths a person passes on the command line are theirs: npm runs the script from
// frontend/, so resolve them from where npm was started.
function userPath(path) {
  return resolve(process.env.INIT_CWD || process.cwd(), path);
}
async function resolveWpCli(options) {
  // Without a path, use the workstation's copy of the WP-CLI the workflow pins.
  const wpCli = resolve(
    options["wp-cli"] || process.env.IARF_WP_CLI || PINNED_WP_CLI,
  );
  if (!(await stat(wpCli).catch(() => null))?.isFile())
    fail(`WP-CLI missing: ${wpCli}; pass --wp-cli or set IARF_WP_CLI`);
  return wpCli;
}
async function localeFiles(languages, domain) {
  const files = [];
  for (const name of (await readdir(languages)).sort()) {
    if (!name.startsWith(`${domain}-`) || !name.endsWith(".po")) continue;
    const locale = name.slice(domain.length + 1, -3);
    if (!/^[A-Za-z][A-Za-z0-9_@-]*$/.test(locale))
      fail(`invalid PO locale filename: ${name}`);
    const path = join(languages, name);
    if ((await lstat(path)).isSymbolicLink())
      fail(`symlink PO rejected: ${path}`);
    files.push({ locale, name, path });
  }
  return files;
}
async function catalogueIndexMeta(root, config) {
  const versionFile = await safePath(root, CATALOGUE_INDEX_VERSION_FILE);
  const header = await readFile(versionFile, "utf8");
  const version = /^\s*\*\s*Version:\s*(\S+)\s*$/m.exec(header)?.[1];
  if (!version)
    fail(`no Version in the plugin header: ${CATALOGUE_INDEX_VERSION_FILE}`);
  return { product: config.domain, label: CATALOGUE_INDEX_LABEL, version };
}
// Writes one locale's catalogue index beside its PO file and returns its
// entry count. The index is build output, like the MO and Jed files beside
// it, so it is git-ignored and regenerated by every compile.
async function writeCatalogueIndex(languages, config, locale, po, meta) {
  const index = buildCatalogueIndex(await readFile(po), {
    ...meta,
    product: config.domain,
    locale,
  });
  await writeFile(
    join(languages, `${config.domain}-${locale}.catalogue-index.json`),
    catalogueIndexText(index),
  );
  return index.entries.length;
}
async function indexCatalogues({ root, config, languages }) {
  const meta = await catalogueIndexMeta(root, config);
  for (const { locale, path: po } of await localeFiles(
    languages,
    config.domain,
  )) {
    const count = await writeCatalogueIndex(languages, config, locale, po, meta);
    console.log(`${locale}: catalogue index, ${count} entries`);
  }
}
// Brings a copy of each language file in step with the template, as WP-CLI does it: new
// entries untranslated at the end, entries the template dropped removed, references
// taken from the template. Returns the files whose text would change.
async function syncedCatalogues(wpCli, pot, locales, temp) {
  const changed = [];
  for (const { locale, name, path } of locales) {
    const copy = join(temp, `synced-${name}`);
    await copyFile(path, copy);
    command("php", [wpCli, "i18n", "update-po", pot, copy], temp);
    const before = await readFile(path, "utf8");
    const after = await readFile(copy, "utf8");
    if (after !== before) changed.push({ locale, path, copy, text: after });
  }
  return changed;
}
async function missing({ root, config, languages, options }) {
  const pot = join(languages, `${config.domain}.pot`);
  const template = parsePo(await readFile(pot, "utf8"));
  const catalogues = {};
  for (const { locale, path } of await localeFiles(languages, config.domain))
    catalogues[locale] = parsePo(await readFile(path, "utf8"));
  let since = null;
  if (options.since) {
    const old = spawnSync(
      "git",
      ["show", `${options.since}:${relPath(root, pot)}`],
      { cwd: root, encoding: "utf8", maxBuffer: 64 * 1024 * 1024 },
    );
    if (old.status !== 0)
      fail(`no template at ${options.since}: ${old.stderr.trim()}`);
    since = new Set(parsePo(old.stdout).entries.map((entry) => entry.key));
  }
  const { locales, items } = missingReport(template, catalogues, since);
  console.log(`template: ${template.entries.length} entries`);
  const outOfStep = [];
  for (const [locale, state] of Object.entries(locales)) {
    const problems = [
      ["absent", "lacks"],
      ["retired", "keeps retired"],
      ["stale_references", "has stale references in"],
    ].filter(([field]) => state[field]);
    if (problems.length) outOfStep.push(locale);
    console.log(
      `${locale}: ${state.untranslated} untranslated${problems.map(([field, words]) => `; ${words} ${state[field]}`).join("")}`,
    );
  }
  console.log(
    `to translate${options.since ? ` (new since ${options.since})` : ""}: ${items.length} entries`,
  );
  if (options.out) {
    const out = userPath(options.out);
    await writeFile(
      out,
      `${JSON.stringify(
        {
          template: relPath(root, pot),
          since: options.since ?? null,
          answer:
            'One file per language, named <locale>.json: {"locale": "pl_PL", "translations": {"<id>": "text", "<plural id>": ["one form per plural form, in order"]}}. Keep placeholders (%s, %1$d, {name}) and tags (<link>…</link>, <actor/>); then run npm run i18n:merge -- --translations <folder>.',
          locales,
          items,
        },
        null,
        1,
      )}\n`,
    );
    console.log(`work file: ${out}`);
  }
  if (outOfStep.length)
    fail(
      `language files out of step with the template: ${outOfStep.join(", ")}; run npm run i18n:update`,
    );
}
async function merge({ config, languages, options, wpCli }) {
  const pot = join(languages, `${config.domain}.pot`);
  const locales = await localeFiles(languages, config.domain);
  const correctionsMode = Boolean(options.corrections);
  const folder = userPath(
    correctionsMode ? options.corrections : options.translations,
  );
  const supplied = (await readdir(folder))
    .filter((name) => name.endsWith(".json"))
    .sort();
  if (!supplied.length) fail(`no <locale>.json files in ${folder}`);
  const errors = [];
  const jobs = [];
  for (const name of supplied) {
    let data;
    try {
      data = JSON.parse(await readFile(join(folder, name), "utf8"));
    } catch (error) {
      errors.push(`${name}: invalid JSON (${error.message})`);
      continue;
    }
    const locale = name.slice(0, -5);
    const target = locales.find((file) => file.locale === locale);
    if (!target) errors.push(`${name}: no language file for ${locale}`);
    else if (correctionsMode) jobs.push({ ...target, corrections: data });
    else if (data.locale !== undefined && data.locale !== locale)
      errors.push(`${name}: says it is ${data.locale}`);
    else if (
      !data.translations ||
      typeof data.translations !== "object" ||
      Array.isArray(data.translations)
    )
      errors.push(`${name}: no "translations" object`);
    else jobs.push({ ...target, translations: data.translations });
  }
  if (errors.length) fail(errors.join("\n"));
  const temp = await mkdtemp(join(tmpdir(), "iarf-i18n-"));
  try {
    const syncedFiles = await syncedCatalogues(wpCli, pot, jobs, temp);
    // A corrections run changes wording only: if bringing a language file in step with
    // the template would change anything else, refuse and leave that to i18n:update,
    // so a sync never slips in beside a correction unnoticed.
    if (correctionsMode && syncedFiles.length)
      fail(
        `language file out of step with the template; run npm run i18n:update first: ${syncedFiles.map((file) => file.locale).join(", ")}`,
      );
    const synced = new Map(
      syncedFiles.map((file) => [file.path, file.text]),
    );
    const results = [];
    for (const job of jobs) {
      const text = synced.get(job.path) ?? (await readFile(job.path, "utf8"));
      const result = correctionsMode
        ? correctTranslations(text, job.corrections, {
            product: config.domain,
            locale: job.locale,
          })
        : fillTranslations(text, job.translations);
      for (const warning of result.warnings)
        console.log(`${job.locale} warning: ${warning}`);
      errors.push(...result.errors.map((error) => `${job.locale} ${error}`));
      results.push({ job, result });
    }
    if (errors.length)
      fail(
        `nothing written; ${errors.length} problems:\n  ${errors.join("\n  ")}`,
      );
    // Nothing touches a real language file yet. Each result is written to a temporary
    // copy and put through update-po there, so that its layout is the one update-po
    // keeps; a failure anywhere in this loop leaves every language file as it was.
    const prepared = [];
    for (const { job, result } of results) {
      const copy = join(temp, `merged-${job.name}`);
      await writeFile(copy, result.text);
      command("php", [wpCli, "i18n", "update-po", pot, copy], temp);
      prepared.push({
        job,
        result,
        copy,
        staged: join(languages, `.iarf-i18n-merge-${job.name}`),
      });
    }
    try {
      // Stage every file beside its real one, then rename them all over. Renaming is
      // atomic on this filesystem, and staging first means a failure to write any one
      // of them still leaves every real file unchanged.
      for (const { copy, staged } of prepared) await copyFile(copy, staged);
      for (const { job, staged } of prepared) await rename(staged, job.path);
    } finally {
      for (const { staged } of prepared)
        await rm(staged, { force: true }).catch(() => {});
    }
    for (const { job, result } of prepared)
      console.log(
        correctionsMode
          ? `${job.locale}: ${result.corrected} corrected, ${result.unchanged} unchanged; ${result.untranslated} untranslated left`
          : `${job.locale}: ${result.filled} translated, ${result.unchanged} already there; ${result.untranslated} untranslated left`,
      );
  } finally {
    await rm(temp, { recursive: true, force: true });
  }
}
async function main() {
  const [mode, ...args] = process.argv.slice(2);
  if (!["check", "update", "compile", "missing", "merge", "index"].includes(mode))
    fail(
      "usage: i18n.mjs <check|update|compile> --config PATH [--wp-cli PATH]\n" +
        "       i18n.mjs missing --config PATH [--since GIT-REF] [--out FILE]\n" +
        "       i18n.mjs merge --config PATH (--translations FOLDER | --corrections FOLDER) [--wp-cli PATH]\n" +
        "       i18n.mjs index --config PATH",
    );
  const allowed = {
    missing: ["--config", "--since", "--out"],
    merge: ["--config", "--wp-cli", "--translations", "--corrections"],
    index: ["--config"],
  }[mode] ?? ["--config", "--wp-cli"];
  const options = {};
  for (let i = 0; i < args.length; i++) {
    if (!allowed.includes(args[i]) || !args[i + 1])
      fail(`unknown or incomplete option: ${args[i]}`);
    options[args[i].slice(2)] = args[++i];
  }
  if (!options.config) fail("--config is required");
  if (mode === "merge" && options.translations && options.corrections)
    fail(
      "--translations and --corrections are mutually exclusive; pass only one of them",
    );
  if (mode === "merge" && !options.translations && !options.corrections)
    fail("one of --translations or --corrections is required");
  const configFile = resolve(options.config);
  const root = dirname(configFile);
  if ((await lstat(configFile)).isSymbolicLink())
    fail("symlink config rejected");
  const config = JSON.parse(await readFile(configFile, "utf8"));
  if (
    config.version !== 1 ||
    !/^[a-z0-9][a-z0-9-]*$/.test(config.domain) ||
    !Array.isArray(config.sourceRoots) ||
    !config.sourceRoots.length ||
    !Array.isArray(config.exclude) ||
    typeof config.languages !== "string" ||
    !Array.isArray(config.handles) ||
    !config.handles.length ||
    config.typedProjection !== true ||
    (config.toolchain !== undefined && typeof config.toolchain !== "string")
  )
    fail("invalid v1 config");
  if (
    config.handles.some(
      (handle) =>
        typeof handle !== "string" || !/^[a-z0-9][a-z0-9-]*$/.test(handle),
    ) ||
    new Set(config.handles).size !== config.handles.length
  )
    fail("invalid handles");
  if (
    config.handleEntries !== undefined &&
    (!config.handleEntries ||
      typeof config.handleEntries !== "object" ||
      Array.isArray(config.handleEntries) ||
      Object.keys(config.handleEntries).sort().join("\n") !==
        [...config.handles].sort().join("\n") ||
      Object.values(config.handleEntries).some(
        (value) => typeof value !== "string",
      ))
  )
    fail("invalid handleEntries: map every handle to its entry file");
  if (
    config.importAliases !== undefined &&
    (!config.importAliases ||
      typeof config.importAliases !== "object" ||
      Array.isArray(config.importAliases) ||
      Object.entries(config.importAliases).some(
        ([prefix, target]) => !prefix || typeof target !== "string",
      ))
  )
    fail("invalid importAliases");
  const sourceRoots = await Promise.all(
    config.sourceRoots.map((path) => safePath(root, path)),
  );
  const languages = await safePath(root, config.languages, false);
  if (mode === "index") return indexCatalogues({ root, config, languages });
  if (mode === "missing") return missing({ root, config, languages, options });
  if (mode === "merge")
    return merge({
      config,
      languages,
      options,
      wpCli: await resolveWpCli(options),
    });
  const files = await collect(
    root,
    sourceRoots,
    config.exclude.map(globPattern),
  );
  if (!files.length) fail("no maintained source files found");
  const toolchain = await safePath(root, config.toolchain ?? ".");
  if (!(await stat(toolchain)).isDirectory())
    fail(`toolchain is not a directory: ${toolchain}`);
  const require = createRequire(join(toolchain, "package.json"));
  const ts = require("typescript");
  const wpCli = await resolveWpCli(options);
  const temp = await mkdtemp(join(tmpdir(), "iarf-i18n-"));
  const report = { dynamic: [], wrappers: [], foreign: [] };
  try {
    const projection = join(temp, "projection");
    const phpProjection = join(temp, "php");
    await mkdir(phpProjection, { recursive: true });
    const lineMap = new Map();
    const allCalls = [];
    const callsByFile = new Map();
    const jsFiles = [];
    const occupied = new Set();
    for (const file of files) {
      const rel = relPath(root, file);
      const ext = extname(file);
      const projected =
        ext === ".ts" || ext === ".tsx"
          ? rel.slice(0, -ext.length) + ".js"
          : rel;
      if (occupied.has(projected))
        fail(`source projection collision: ${rel} -> ${projected}`);
      occupied.add(projected);
      const output = join(projection, projected);
      await mkdir(dirname(output), { recursive: true });
      const original = await readFile(file, "utf8");
      if (JS_EXTENSIONS.has(ext)) {
        jsFiles.push(rel);
        const originalCalls = enumerate(
          ts,
          original,
          rel,
          config.domain,
          report,
        );
        allCalls.push(...originalCalls);
        callsByFile.set(rel, originalCalls);
        if (ext === ".ts" || ext === ".tsx") {
          const compiled = ts.transpileModule(original, {
            fileName: rel,
            compilerOptions: {
              target: ts.ScriptTarget.ES2022,
              module: ts.ModuleKind.ESNext,
              jsx: ts.JsxEmit.ReactJSX,
              sourceMap: true,
              removeComments: false,
            },
          });
          const emitted = compiled.outputText.replace(
            /^\/\/# sourceMappingURL=.*(?:\n|$)/gm,
            "",
          );
          const map = JSON.parse(compiled.sourceMapText);
          const projectedCalls = enumerate(
            ts,
            emitted,
            projected,
            config.domain,
            {
              dynamic: [],
              wrappers: [],
              foreign: [],
            },
          );
          if (
            projectedCalls.length !== originalCalls.length ||
            projectedCalls.some((call, i) => call.key !== originalCalls[i].key)
          )
            fail(`typed projection changed gettext calls: ${rel}`);
          const sourceLines = projectedCalls.map((call, i) => {
            const sourceLine = sourceMappedLine(
              ts,
              map.mappings,
              emitted,
              call.start,
            );
            if (sourceLine !== originalCalls[i].line)
              fail(
                `source-map position mismatch: ${rel}:${originalCalls[i].line} projected as ${projected}:${call.line} -> ${sourceLine}`,
              );
            return sourceLine;
          });
          const isolated = isolateProjectedCalls(
            emitted,
            projectedCalls,
            projected,
          );
          const isolatedCalls = enumerate(
            ts,
            isolated,
            projected,
            config.domain,
            {
              dynamic: [],
              wrappers: [],
              foreign: [],
            },
          );
          if (
            isolatedCalls.length !== originalCalls.length ||
            isolatedCalls.some((call, i) => call.key !== originalCalls[i].key)
          )
            fail(`isolated projection changed gettext calls: ${rel}`);
          const generatedLines = new Map();
          isolatedCalls.forEach((call, i) => {
            const existing = generatedLines.get(call.line);
            if (existing && existing !== sourceLines[i])
              fail(`ambiguous isolated source line: ${projected}:${call.line}`);
            generatedLines.set(call.line, sourceLines[i]);
            lineMap.set(
              `${projected}:${call.line}`,
              `${rel}:${sourceLines[i]}`,
            );
          });
          lineMap.set(`${projected}:*`, rel);
          await writeFile(output, isolated);
        } else await copyFile(file, output);
      } else {
        await copyFile(file, output);
        if (ext === ".php") {
          const phpOutput = join(phpProjection, rel);
          await mkdir(dirname(phpOutput), { recursive: true });
          await copyFile(file, phpOutput);
        }
      }
    }
    const pot = join(temp, `${config.domain}.pot`);
    const problems = Object.entries(report).filter(([, list]) => list.length);
    for (const [name, list] of Object.entries(report))
      console.log(
        `${name}: ${list.length}${list.length ? "\n  " + list.join("\n  ") : ""}`,
      );
    if (problems.length)
      fail(
        `untranslatable gettext calls (${problems.map(([name, list]) => `${name}=${list.length}`).join(", ")}); wrap literal text with a domain`,
      );
    command(
      "php",
      [
        wpCli,
        "i18n",
        "make-pot",
        projection,
        pot,
        `--domain=${config.domain}`,
        `--slug=${config.domain}`,
        `--package-name=${config.domain}`,
        "--skip-audit",
        '--headers={"POT-Creation-Date":""}',
      ],
      temp,
    );
    let potText = rewriteReferences(
      normalizePot(await readFile(pot, "utf8")),
      lineMap,
    );
    await writeFile(pot, potText);
    if (mode !== "compile") {
      const anyDomainPot = join(temp, "php-any-domain.pot");
      command(
        "php",
        [
          wpCli,
          "i18n",
          "make-pot",
          phpProjection,
          anyDomainPot,
          "--ignore-domain",
          `--slug=${config.domain}`,
          `--package-name=${config.domain}`,
          "--skip-audit",
          '--headers={"POT-Creation-Date":""}',
        ],
        temp,
      );
      const domainReferences = new Map();
      for (const entry of potEntries(potText)) {
        const key = potKey(entry);
        if (!domainReferences.has(key)) domainReferences.set(key, new Set());
        for (const reference of entry.refs ?? [])
          domainReferences.get(key).add(reference);
      }
      const foreignPhp = [];
      for (const entry of potEntries(await readFile(anyDomainPot, "utf8"))) {
        const domainRefs = domainReferences.get(potKey(entry));
        const references = entry.refs ?? [];
        const foreignReferences = domainRefs
          ? references.filter((reference) => !domainRefs.has(reference))
          : references;
        if (!domainRefs || foreignReferences.length)
          foreignPhp.push({ entry, references: foreignReferences });
      }
      if (foreignPhp.length) {
        console.log(`foreignPhp: ${foreignPhp.length}`);
        for (const { entry, references } of foreignPhp)
          console.log(
            `  msgid ${poQuoted(entry.msgid)}${entry.msgctxt ? ` context ${poQuoted(entry.msgctxt)}` : ""}${references.length ? ` (${references.join(" ")})` : ""}`,
          );
        fail(
          `PHP gettext calls outside the ${config.domain} domain; use the configured text domain`,
        );
      }

      const phpFiles = files
        .filter((file) => extname(file) === ".php")
        .map((file) => join(phpProjection, relPath(root, file)));
      const phpList = join(temp, "php-files.txt");
      await writeFile(phpList, phpFiles.join("\n"));
      const domainScan = JSON.parse(
        command("php", ["-r", PHP_DOMAIN_SCAN, phpList, config.domain], temp),
      );
      const reference = ({ file, line, function: name, domain }) =>
        `${relative(phpProjection, file).split(sep).join("/")}:${line} ${name}${domain ? ` domain=${domain}` : ""}`;
      for (const [kind, label] of [
        ["foreign", "foreignPhpDomain"],
        ["dynamic", "dynamicPhpDomain"],
      ]) {
        const entries = domainScan[kind] ?? [];
        if (!entries.length) continue;
        console.log(`${label}: ${entries.length}`);
        for (const entry of entries) console.log(`  ${reference(entry)}`);
      }
      if ((domainScan.foreign ?? []).length)
        fail(
          `PHP gettext calls use a text domain other than ${config.domain}; use the configured text domain`,
        );
    }
    const expected = join(temp, "expected.pot");
    await writeFile(expected, expectedPot(allCalls));
    command("msgcmp", ["--use-untranslated", pot, expected], temp);
    const checkedPot = join(languages, `${config.domain}.pot`);
    if (mode === "update") {
      await mkdir(languages, { recursive: true });
      await writeFile(checkedPot, fileReferences(potText));
      console.log(`POT updated: ${checkedPot}`);
      const changed = await syncedCatalogues(
        wpCli,
        checkedPot,
        await localeFiles(languages, config.domain),
        temp,
      );
      for (const { path, copy } of changed) await copyFile(copy, path);
      console.log(
        changed.length
          ? `PO updated: ${changed.map(({ locale }) => locale).join(", ")}`
          : "PO current",
      );
    } else {
      const current = await readFile(checkedPot, "utf8").catch(() =>
        fail(`missing checked-in POT: ${checkedPot}`),
      );
      if (fileReferences(normalizePot(current)) !== fileReferences(potText))
        fail(`POT drift: ${checkedPot}; run update intentionally`);
      console.log(`POT current: ${config.domain}`);
      // A language file the template has moved on from fails the package step much later
      // (msgcmp, or the Jed coverage check), so say so here.
      if (mode === "check") {
        const changed = await syncedCatalogues(
          wpCli,
          checkedPot,
          await localeFiles(languages, config.domain),
          temp,
        );
        if (changed.length)
          fail(
            `PO drift: ${changed.map(({ locale }) => locale).join(", ")} out of step with the template; run npm run i18n:update`,
          );
        console.log("PO current");
      }
    }
    // Each script handle carries only the messages its own modules can show: WordPress
    // prints a handle's catalogue inline before it, so the search script on every page
    // must not carry the whole app's.
    const handleCalls = new Map();
    const handleParts = new Map();
    if (config.handleEntries) {
      const aliases = await Promise.all(
        Object.entries(config.importAliases ?? {}).map(
          async ([prefix, target]) => [prefix, await safePath(root, target)],
        ),
      );
      const covered = new Set();
      for (const handle of config.handles) {
        const entry = await safePath(root, config.handleEntries[handle]);
        const reached = reachableFiles(ts, root, entry, aliases);
        if (handle === config.parts?.handle) {
          const split = partitionCatalogue(
            ts,
            root,
            entry,
            aliases,
            await safePath(root, config.parts.routes),
            callsByFile,
          );
          for (const rel of reached) covered.add(rel);
          const everyKey = expectedJedEntries(
            [...reached].flatMap((rel) => callsByFile.get(rel) ?? []),
          ).size;
          const splitKeys =
            expectedJedEntries(split.core).size +
            [...split.parts.values()].reduce(
              (count, calls) => count + expectedJedEntries(calls).size,
              0,
            );
          if (everyKey !== splitKeys)
            fail(
              `catalogue parts of ${handle} hold ${splitKeys} messages, its files use ${everyKey}`,
            );
          handleCalls.set(handle, split.core);
          handleParts.set(handle, split.parts);
          continue;
        }
        const calls = [];
        for (const rel of reached) {
          covered.add(rel);
          calls.push(...(callsByFile.get(rel) ?? []));
        }
        handleCalls.set(handle, calls);
      }
      const outside = [...callsByFile]
        .filter(([rel, calls]) => calls.length && !covered.has(rel))
        .map(([rel]) => rel);
      if (outside.length)
        fail(
          `gettext calls in files no script handle loads (unused, or a handle entry is missing): ${outside.join(", ")}`,
        );
      console.log(
        `handles: ${config.handles.map((handle) => `${handle} ${expectedJedEntries(handleCalls.get(handle)).size}`).join(", ")} messages`,
      );
    }
    if (mode !== "compile") return;
    const target = `build/${config.domain}.js`;
    let useMap = null;
    if (allCalls.length) {
      const jsProjection = join(temp, "js");
      for (const rel of jsFiles) {
        const projected = rel.replace(/\.tsx?$/, ".js");
        await mkdir(dirname(join(jsProjection, projected)), {
          recursive: true,
        });
        await copyFile(
          join(projection, projected),
          join(jsProjection, projected),
        );
      }
      const jsPot = join(temp, "js.pot");
      command(
        "php",
        [
          wpCli,
          "i18n",
          "make-pot",
          jsProjection,
          jsPot,
          `--domain=${config.domain}`,
          `--slug=${config.domain}`,
          `--package-name=${config.domain}`,
          "--skip-audit",
          '--headers={"POT-Creation-Date":""}',
        ],
        temp,
      );
      const jsPotText = rewriteReferences(
        normalizePot(await readFile(jsPot, "utf8")),
        lineMap,
      );
      await writeFile(jsPot, jsPotText);
      command("msgcmp", ["--use-untranslated", jsPot, expected], temp);
      const sourceRefs = references(jsPotText);
      const expectedRefs = new Set(jsFiles);
      for (const ref of sourceRefs)
        if (!expectedRefs.has(ref))
          fail(`unmapped JS source reference: ${ref}`);
      const mapping = Object.fromEntries(
        [...sourceRefs].map((ref) => [ref, target]),
      );
      if (Object.keys(mapping).length !== sourceRefs.size)
        fail("incomplete JS use-map");
      useMap = join(temp, "use-map.json");
      await writeFile(useMap, JSON.stringify(mapping));
    }
    const indexMeta = await catalogueIndexMeta(root, config);
    for (const { locale, path: po } of await localeFiles(
      languages,
      config.domain,
    )) {
      command("msgcmp", ["--use-untranslated", po, checkedPot], temp);
      const moTemp = join(temp, `${config.domain}-${locale}.mo`);
      const poStatistics = command(
        "msgfmt",
        ["--check", "--check-format", "--statistics", "-o", moTemp, po],
        temp,
      ).trim();
      if (!allCalls.length) {
        await copyFile(
          moTemp,
          join(languages, `${config.domain}-${locale}.mo`),
        );
        const indexCount = await writeCatalogueIndex(
          languages,
          config,
          locale,
          po,
          indexMeta,
        );
        console.log(
          `${locale}: PHP-only catalogue; catalogue index ${indexCount} entries; PO ${poStatistics || "no entries"}`,
        );
        continue;
      }
      const jedDir = join(temp, `jed-${locale}`);
      await mkdir(jedDir);
      command(
        "php",
        [
          wpCli,
          "i18n",
          "make-json",
          po,
          jedDir,
          `--domain=${config.domain}`,
          "--no-purge",
          `--use-map=${useMap}`,
        ],
        temp,
      );
      const produced = (await readdir(jedDir)).filter((file) =>
        file.endsWith(".json"),
      );
      const hash = createHash("md5").update(target).digest("hex");
      const exact = `${config.domain}-${locale}-${hash}.json`;
      if (produced.length !== 1 || produced[0] !== exact)
        fail(
          `Jed output mapping mismatch for ${locale}: ${produced.join(", ")}`,
        );
      const jed = JSON.parse(await readFile(join(jedDir, exact), "utf8"));
      const messages = jed?.locale_data?.messages;
      if (!messages || typeof messages !== "object")
        fail(`invalid Jed output: ${locale}`);
      const expectedEntries = expectedJedEntries(allCalls);
      const actualKeys = Object.keys(messages).filter((key) => key !== "");
      if (
        actualKeys.length !== expectedEntries.size ||
        actualKeys.some((key) => !expectedEntries.has(key))
      )
        fail(
          `Jed coverage mismatch for ${locale}: expected ${expectedEntries.size}, got ${actualKeys.length}`,
        );
      for (const [key, plural] of expectedEntries)
        if (!jedEntryMatches(messages[key], plural, messages[""]))
          fail(`Jed context/plural mismatch for ${locale}: ${key}`);
      await copyFile(moTemp, join(languages, `${config.domain}-${locale}.mo`));
      for (const handle of config.handles) {
        const destination = join(
          languages,
          `${config.domain}-${locale}-${handle}.json`,
        );
        let handleJed;
        if (!handleCalls.size) {
          handleJed = await readFile(join(jedDir, exact), "utf8");
          await copyFile(join(jedDir, exact), destination);
        } else {
          const subset = { "": messages[""] };
          for (const key of expectedJedEntries(handleCalls.get(handle)).keys())
            subset[key] = messages[key];
          handleJed = jedJson({
            ...jed,
            locale_data: { ...jed.locale_data, messages: subset },
          });
          await writeFile(destination, handleJed);
        }
        await writeFile(
          destination.replace(/\.json$/, ".js"),
          translationScript(config.domain, handleJed),
        );
        if (handleParts.has(handle)) {
          const prefix = `${config.domain}-${locale}-${handle}-`;
          for (const name of await readdir(languages))
            if (name.startsWith(prefix) && name.endsWith(".js"))
              await rm(join(languages, name));
          for (const [part, calls] of handleParts.get(handle)) {
            const subset = { "": messages[""] };
            for (const key of expectedJedEntries(calls).keys())
              subset[key] = messages[key];
            const partJed = jedJson({
              ...jed,
              locale_data: { ...jed.locale_data, messages: subset },
            });
            await writeFile(
              join(languages, `${config.domain}-${locale}-${handle}-${part}.js`),
              translationScript(config.domain, partJed),
            );
          }
        }
      }
      const indexCount = await writeCatalogueIndex(
        languages,
        config,
        locale,
        po,
        indexMeta,
      );
      console.log(
        `${locale}: ${actualKeys.length} JS messages, ${config.handles.length} handles; catalogue index ${indexCount} entries; PO ${poStatistics || "no entries"}`,
      );
    }
  } finally {
    await rm(temp, { recursive: true, force: true });
  }
}
if (
  process.argv[1] &&
  resolve(process.argv[1]) === fileURLToPath(import.meta.url)
)
  main().catch((error) => {
    console.error(`i18n: ${error.message}`);
    process.exitCode = 1;
  });
