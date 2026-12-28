"""Table names the plugin creates with CREATE TABLE, worked out from its source.

Most names are built in variables, helper methods and parameters
(`$wpdb->prefix . 'iarf_x'`, `self::table( $name )`, `$prefix` passed in), so this
module follows those expressions through the source the way a reader would. A
name it cannot follow is reported as unresolved and fails the check: it is never
skipped.

Run by hand: python3 tests/fresh-site/tables.py <iarf-network.zip>
"""

from __future__ import annotations

import re
import sys
import zipfile
from dataclasses import dataclass, field
from pathlib import Path

PREFIX = "{prefix}"
SKIP_PARTS = (
    "/tests/",
    "/vendor/",
    "/node_modules/",
    "tests/",
    "vendor/",
    "node_modules/",
)
CREATE_RE = re.compile(r"CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?", re.IGNORECASE)
FUNCTION_RE = re.compile(r"\bfunction\s+(\w+)\s*\(")
INTERPOLATION_RE = re.compile(r"\{\$([^}]*)\}|\$(\w+)")
CAST_RE = re.compile(r"^\(\s*(?:string|int|integer|float|bool)\s*\)\s*")
CALL_PATTERN = r"(?:(?:self|static)::|\$this->)?(\w+)\s*\((.*)\)"
MAX_DEPTH = 32
# A comment that begins its line. An apostrophe in one would pass for a quote.
COMMENT_RE = re.compile(r"^[ \t]*(?://[^\n]*|#(?!\[)[^\n]*|/\*.*?\*/)", re.M | re.S)
PREFIX_ATOMS = {"$wpdb->prefix", "$wpdb->base_prefix", "$wpdb->get_blog_prefix()"}

# Names made at run time rather than by the install. A site listed here is excluded
# from the table check and listed as excluded, not reported as a missing table.
RUNTIME_ONLY = {
    (
        "inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php",
        "$table",
    ): "made when the site supplies an online worship list, which a new site does not",
    (
        "inc/modules/events/calendar/includes/class-iarf-cal-worship-series.php",
        "$table",
    ): "made when the site supplies an online worship list, which a new site does not",
}


def _scan(text: str, start: int, stop_at: str) -> int:
    """Index of the first character of stop_at outside quotes and brackets."""
    depth = 0
    quote = ""
    i = start
    while i < len(text):
        ch = text[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = ""
        elif ch in "'\"":
            quote = ch
        elif ch in "([{":
            depth += 1
        elif ch in ")]}":
            if depth == 0:
                return i
            depth -= 1
        elif depth == 0 and ch in stop_at:
            return i
        i += 1
    return len(text)


def split_top(text: str, sep: str) -> list[str]:
    """Split at sep where it is not inside quotes or brackets."""
    parts: list[str] = []
    start = 0
    depth = 0
    quote = ""
    i = 0
    while i < len(text):
        ch = text[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = ""
        elif ch in "'\"":
            quote = ch
        elif ch in "([{":
            depth += 1
        elif ch in ")]}":
            depth -= 1
        elif ch == sep and depth == 0:
            parts.append(text[start:i].strip())
            start = i + 1
        i += 1
    parts.append(text[start:].strip())
    return parts


def _close(text: str, open_at: int) -> int:
    """Index of the bracket that closes the one at open_at."""
    depth = 0
    quote = ""
    i = open_at
    while i < len(text):
        ch = text[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = ""
        elif ch in "'\"":
            quote = ch
        elif ch in "([{":
            depth += 1
        elif ch in ")]}":
            depth -= 1
            if depth == 0:
                return i
        i += 1
    return len(text)


def _ternary_branch(expr: str) -> str | None:
    """The true branch of a top-level `cond ? a : b`, or None."""
    depth = 0
    quote = ""
    question = -1
    i = 0
    while i < len(expr):
        ch = expr[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = ""
        elif ch in "'\"":
            quote = ch
        elif ch in "([{":
            depth += 1
        elif ch in ")]}":
            depth -= 1
        elif (
            depth == 0
            and ch == "?"
            and expr[i - 1 : i] != "?"
            and expr[i + 1 : i + 2] not in ("?", ">")
        ):
            question = i
            break
        i += 1
    if question < 0:
        return None
    depth = 0
    quote = ""
    i = question + 1
    while i < len(expr):
        ch = expr[i]
        if quote:
            if ch == "\\":
                i += 2
                continue
            if ch == quote:
                quote = ""
        elif ch in "'\"":
            quote = ch
        elif ch in "([{":
            depth += 1
        elif ch in ")]}":
            depth -= 1
        elif (
            depth == 0
            and ch == ":"
            and expr[i - 1 : i] != ":"
            and expr[i + 1 : i + 2] != ":"
        ):
            return expr[question + 1 : i]
        i += 1
    return None


@dataclass
class Func:
    file: str
    name: str
    params: list[str]
    body_start: int
    body_end: int


@dataclass
class Source:
    path: str
    text: str
    funcs: list[Func] = field(default_factory=list)


@dataclass
class Scope:
    source: Source
    pos: int
    func: Func | None
    bind: dict[str, object] = field(default_factory=dict)


@dataclass
class Bound:
    expr: str
    scope: Scope


def _blank(match: re.Match[str]) -> str:
    """The same length and lines, so that positions and line numbers stay right."""
    return re.sub(r"[^\n]", " ", match[0])


class Index:
    def __init__(self, files: dict[str, str]) -> None:
        self.sources: dict[str, Source] = {
            path: Source(path, COMMENT_RE.sub(_blank, text))
            for path, text in files.items()
        }
        self.by_name: dict[str, list[Func]] = {}
        for source in self.sources.values():
            for fn in _functions(source):
                source.funcs.append(fn)
                self.by_name.setdefault(fn.name, []).append(fn)

    def enclosing(self, source: Source, pos: int) -> Func | None:
        best: Func | None = None
        for fn in source.funcs:
            if fn.body_start < pos < fn.body_end and (
                best is None or fn.body_start > best.body_start
            ):
                best = fn
        return best

    def scope_at(self, source: Source, pos: int) -> Scope:
        return Scope(source, pos, self.enclosing(source, pos))


def _functions(source: Source) -> list[Func]:
    found: list[Func] = []
    text = source.text
    for match in FUNCTION_RE.finditer(text):
        open_paren = match.end() - 1
        close_paren = _close(text, open_paren)
        params = re.findall(r"\$(\w+)", text[open_paren:close_paren])
        brace = text.find("{", close_paren)
        semi = text.find(";", close_paren)
        if brace == -1 or (semi != -1 and semi < brace):
            continue  # an abstract or interface method has no body
        found.append(
            Func(source.path, match.group(1), params, brace, _close(text, brace))
        )
    return found


def _values(index: Index, expr: str, scope: Scope, depth: int) -> list[str]:
    """Every string value the expression can take (several after a foreach)."""
    expr = expr.strip()
    if depth > MAX_DEPTH or not expr:
        return []
    branch = _ternary_branch(expr)
    if branch is not None:
        return _values(index, branch, scope, depth + 1)
    if expr[0] == "(" and _close(expr, 0) == len(expr) - 1:
        return _values(index, expr[1:-1], scope, depth + 1)
    fallback = re.fullmatch(r"(\$[\w>-]+)\s*\?\?\s*'[^']*'", expr)
    if fallback:
        return _values(index, fallback.group(1), scope, depth + 1)
    parts = split_top(expr, ".")
    if len(parts) == 1:
        return _atom(index, expr, scope, depth + 1)
    acc = [""]
    for part in parts:
        options = _atom(index, part, scope, depth + 1)
        if not options:
            return []
        acc = [a + b for a in acc for b in options]
    return acc


def _atom(index: Index, atom: str, scope: Scope, depth: int) -> list[str]:
    if depth > MAX_DEPTH:
        return []
    atom = CAST_RE.sub("", atom.strip())
    if atom.startswith("(") and _close(atom, 0) == len(atom) - 1:
        return _values(index, atom, scope, depth + 1)
    if atom in PREFIX_ATOMS or re.fullmatch(r"\$\w+->(?:base_)?prefix", atom):
        return [PREFIX]
    if len(atom) >= 2 and atom[0] == atom[-1] == "'":
        return [atom[1:-1].replace("\\'", "'")]
    if len(atom) >= 2 and atom[0] == atom[-1] == '"':
        return _interpolate(index, atom[1:-1], scope, depth)
    if re.fullmatch(r"\$\w+", atom):
        return _variable(index, atom[1:], scope, depth)
    match = re.fullmatch(r"(.+)\[\s*'([^']*)'\s*\]", atom, re.S)
    if match:
        return _subscript(index, match.group(1).strip(), match.group(2), scope, depth)
    match = re.fullmatch(r"((?:self|static)::\w+|\$\w+)\[\s*(\$\w+)\s*\]", atom)
    if match:
        found: list[str] = []
        for key in _values(index, match.group(2), scope, depth + 1):
            found.extend(_subscript(index, match.group(1), key, scope, depth))
        return found
    match = re.fullmatch(CALL_PATTERN, atom, re.S)
    if match:
        own = not atom.startswith(match.group(1))
        return _call(index, match.group(1), match.group(2), scope, depth, own)
    return []


def _interpolate(index: Index, body: str, scope: Scope, depth: int) -> list[str]:
    pieces: list[list[str]] = []
    pos = 0
    for match in INTERPOLATION_RE.finditer(body):
        pieces.append([body[pos : match.start()]])
        inner = match.group(1) if match.group(1) is not None else match.group(2)
        options = _atom(index, "$" + inner, scope, depth + 1)
        if not options:
            return []
        pieces.append(options)
        pos = match.end()
    pieces.append([body[pos:]])
    acc = [""]
    for options in pieces:
        acc = [a + b for a in acc for b in options]
    return acc


def _variable(index: Index, name: str, scope: Scope, depth: int) -> list[str]:
    if name in scope.bind:
        bound = scope.bind[name]
        if isinstance(bound, Bound):
            return _values(index, bound.expr, bound.scope, depth + 1)
        return [str(item) for item in bound] if isinstance(bound, list) else []
    start = scope.func.body_start if scope.func else 0
    text = scope.source.text
    assigned = [
        m
        for m in re.finditer(rf"\${name}\s*=(?![=>])", text[: scope.pos])
        if m.start() >= start
    ]
    if assigned:
        match = assigned[-1]
        rhs = text[match.end() : _scan(text, match.end(), ";")].strip()
        if rhs.startswith("["):
            return []  # an array, read through a subscript
        return _values(
            index, rhs, index.scope_at(scope.source, match.start()), depth + 1
        )
    before = text[start : scope.pos]
    keys = list(
        re.finditer(rf"foreach\s*\(\s*(.+?)\s+as\s+\${name}\s*=>", before, re.S)
    )
    if keys:
        return _keys(
            index, keys[-1].group(1), index.scope_at(scope.source, scope.pos), depth + 1
        )
    items = list(
        re.finditer(rf"foreach\s*\(\s*(.+?)\s+as\s+\${name}\s*\)", before, re.S)
    )
    if items:
        return _items(
            index,
            items[-1].group(1),
            index.scope_at(scope.source, scope.pos),
            depth + 1,
        )
    if scope.func and name in scope.func.params:
        return _from_callers(index, scope.func, name, depth + 1)
    return []


def _from_callers(index: Index, fn: Func, param: str, depth: int) -> list[str]:
    """Values a parameter takes from the calls to its function (same file first)."""
    position = fn.params.index(param)
    owner = index.sources[fn.file]
    found: list[str] = []
    for source in [owner, *(s for s in index.sources.values() if s is not owner)]:
        for match in re.finditer(
            rf"(?<![\w$>])(?:(?:self|static)::|\$this->)?{re.escape(fn.name)}\s*\(",
            source.text,
        ):
            if source.text[max(0, match.start() - 9) : match.start()].endswith(
                "function "
            ):
                continue
            open_at = match.end() - 1
            args = [
                a
                for a in split_top(
                    source.text[open_at + 1 : _close(source.text, open_at)], ","
                )
                if a
            ]
            if position < len(args):
                found.extend(
                    _values(
                        index,
                        args[position],
                        index.scope_at(source, match.start()),
                        depth + 1,
                    )
                )
        if found and source is owner:
            return found
    return found


def _entries(literal: str) -> list[tuple[str | None, str]]:
    """(key, value) for each entry of an array literal; key is None unless quoted."""
    out: list[tuple[str | None, str]] = []
    for entry in split_top(literal[1:-1], ","):
        if not entry:
            continue
        match = re.match(r"'([^']*)'\s*=>\s*(.*)$", entry, re.S)
        if match:
            out.append((match.group(1), match.group(2)))
        elif "=>" in entry:
            out.append((None, entry.split("=>", 1)[1].strip()))
        else:
            out.append((None, entry))
    return out


def _array_literal(
    index: Index, expr: str, scope: Scope, depth: int
) -> tuple[str, Scope] | None:
    """The array literal an expression stands for, and the scope it was written in."""
    expr = expr.strip()
    if depth > MAX_DEPTH:
        return None
    if expr.startswith("[") and _close(expr, 0) == len(expr) - 1:
        return expr, scope
    if re.match(r"array\s*\(", expr) and expr.endswith(")"):
        return f"[{expr[expr.index('(') + 1 : -1]}]", scope
    if re.fullmatch(r"\$\w+", expr):
        text = scope.source.text
        start = scope.func.body_start if scope.func else 0
        assigned = [
            m
            for m in re.finditer(rf"{re.escape(expr)}\s*=(?![=>])", text[: scope.pos])
            if m.start() >= start
        ]
        if not assigned:
            return None
        rhs = text[assigned[-1].end() : _scan(text, assigned[-1].end(), ";")].strip()
        return _array_literal(
            index, rhs, index.scope_at(scope.source, assigned[-1].start()), depth + 1
        )
    match = re.fullmatch(r"(?:self|static)::([A-Z_][A-Z0-9_]*)", expr)
    if match:
        own_first = sorted(
            index.sources.values(), key=lambda source: source is not scope.source
        )
        for source in own_first:
            const = re.search(rf"\bconst\s+{match.group(1)}\s*=\s*", source.text)
            if const:
                value = source.text[
                    const.end() : _scan(source.text, const.end(), ";")
                ].strip()
                return _array_literal(
                    index, value, index.scope_at(source, const.end()), depth + 1
                )
        return None
    match = re.fullmatch(CALL_PATTERN, expr, re.S)
    if match:
        own = not expr.startswith(match.group(1))
        for fn in _candidates(index, match.group(1), scope, own):
            source = index.sources[fn.file]
            for ret in re.finditer(
                r"\breturn\s+", source.text[fn.body_start : fn.body_end]
            ):
                value_start = fn.body_start + ret.end()
                value = source.text[
                    value_start : _scan(source.text, value_start, ";")
                ].strip()
                if value.startswith("["):
                    return value, index.scope_at(source, value_start)
    return None


def _subscript(
    index: Index, base: str, key: str, scope: Scope, depth: int
) -> list[str]:
    found = _array_literal(index, base, scope, depth + 1)
    if not found:
        return []
    literal, literal_scope = found
    for entry_key, value in _entries(literal):
        if entry_key == key:
            return _values(index, value, literal_scope, depth + 1)
    return []


def _keys(index: Index, expr: str, scope: Scope, depth: int) -> list[str]:
    found = _array_literal(index, expr, scope, depth + 1)
    if not found:
        return []
    return [key for key, _value in _entries(found[0]) if key is not None]


def _items(index: Index, expr: str, scope: Scope, depth: int) -> list[str]:
    found = _array_literal(index, expr, scope, depth + 1)
    if not found:
        return []
    out: list[str] = []
    if re.fullmatch(r"\$\w+", expr):
        # Items added one by one, as in $missing[] = $name.
        start = scope.func.body_start if scope.func else 0
        text = scope.source.text
        for match in re.finditer(
            rf"{re.escape(expr)}\[\s*\]\s*=(?!=)", text[: scope.pos]
        ):
            if match.start() >= start:
                value = text[match.end() : _scan(text, match.end(), ";")]
                added = index.scope_at(scope.source, match.start())
                out.extend(_values(index, value, added, depth + 1))
    for _key, value in _entries(found[0]):
        out.extend(_values(index, value, found[1], depth + 1))
    return out


def _candidates(index: Index, name: str, scope: Scope, own: bool) -> list[Func]:
    """Functions of that name, the file's own first.

    A call through self, static or $this means the class's own function where it has
    one: another class's function of the same name would give a wrong table.
    """
    found = index.by_name.get(name, [])
    if own and any(fn.file == scope.source.path for fn in found):
        return [fn for fn in found if fn.file == scope.source.path]
    return sorted(found, key=lambda fn: fn.file != scope.source.path)


def _call(
    index: Index, name: str, args: str, scope: Scope, depth: int, own: bool
) -> list[str]:
    arg_exprs = [a for a in split_top(args, ",") if a]
    for fn in _candidates(index, name, scope, own):
        source = index.sources[fn.file]
        bind: dict[str, object] = {}
        for position, param in enumerate(fn.params):
            if position < len(arg_exprs):
                bind[param] = Bound(arg_exprs[position], scope)
        for ret in re.finditer(
            r"\breturn\s+", source.text[fn.body_start : fn.body_end]
        ):
            value_start = fn.body_start + ret.end()
            value = source.text[
                value_start : _scan(source.text, value_start, ";")
            ].strip()
            if value.startswith("["):
                continue
            callee = Scope(source, value_start, fn, bind)
            options = [
                o for o in _values(index, value, callee, depth + 1) if o
            ]  # a guard's '' falls through
            if options:
                return options
    return []


def _prepared_identifier(text: str, start: int) -> str:
    """The identifier of prepare(): the first item of the array after the SQL."""
    open_at = text.find("[", start, _scan(text, start, ";"))
    if open_at < 0:
        return ""
    items = split_top(text[open_at + 1 : _close(text, open_at)], ",")
    return items[0] if items else ""


@dataclass
class Site:
    file: str
    line: int
    expr: str
    names: list[str]
    reason: str = ""


def resolve_sources(files: dict[str, str]) -> tuple[list[Site], list[Site], list[Site]]:
    """Resolve each CREATE TABLE site: (resolved, unresolved, excluded)."""
    index = Index(files)
    resolved: list[Site] = []
    unresolved: list[Site] = []
    excluded: list[Site] = []
    for source in index.sources.values():
        text = source.text
        for match in CREATE_RE.finditer(text):
            line_start = text.rfind("\n", 0, match.start()) + 1
            line_text = text[line_start : text.find("\n", match.start())].lstrip()
            if line_text.startswith(("*", "//", "#", "/*")):
                continue  # documentation, not a statement
            line = text.count("\n", 0, match.start()) + 1
            scope = index.scope_at(source, match.start())
            if match.end() < len(text) and text[match.end()] in "'\"":
                # 'CREATE TABLE ' . <table expression> . " (...)"
                rest = text[match.end() + 1 : _scan(text, match.end() + 1, ";")]
                parts = split_top(rest, ".")
                site_expr = parts[1] if len(parts) > 1 else ""
            else:
                token = re.match(
                    r"`?(\{[^}]*\}|\$\w+(?:\[[^\]]*\])?|[^\s(`]+)`?",
                    text[match.end() :],
                )
                if not token:
                    unresolved.append(Site(source.path, line, "", []))
                    continue
                raw = token.group(1)
                if raw == "%i":
                    site_expr = _prepared_identifier(text, match.end())
                elif raw.startswith("{"):
                    site_expr = raw[1:-1]
                elif raw.startswith("$"):
                    site_expr = raw
                elif re.fullmatch(r"\w+", raw) and raw.lower() not in (
                    "if",
                    "not",
                    "exists",
                ):
                    resolved.append(Site(source.path, line, raw, [raw]))
                    continue
                else:
                    unresolved.append(Site(source.path, line, raw, []))
                    continue
            names = (
                sorted({n for n in _values(index, site_expr, scope, 0) if n})
                if site_expr
                else []
            )
            site = Site(source.path, line, site_expr, names)
            reason = RUNTIME_ONLY.get((source.path, site_expr))
            if reason:
                site.reason = reason
                excluded.append(site)
            elif names:
                resolved.append(site)
            else:
                unresolved.append(site)
    return resolved, unresolved, excluded


def package_sources(package: Path) -> dict[str, str]:
    """PHP files of the plugin in the package, without tests and vendored code."""
    files: dict[str, str] = {}
    with zipfile.ZipFile(package) as archive:
        # Sorted: the order in the archive depends on the system that packed it.
        for name in sorted(archive.namelist()):
            # Current packages hold the plugin in a folder; older ones at the root.
            plugin_name = name.removeprefix("iarf-network/")
            if not plugin_name.endswith(".php") or any(
                part in f"/{plugin_name}" for part in SKIP_PARTS
            ):
                continue
            files[plugin_name] = archive.read(name).decode("utf-8", errors="replace")
    return files


def expected_tables(package: Path) -> tuple[dict[str, str], list[Site], list[Site]]:
    """Table name -> first source site, then the unresolved and the excluded sites."""
    resolved, unresolved, excluded = resolve_sources(package_sources(package))
    names: dict[str, str] = {}
    for site in resolved:
        for name in site.names:
            names.setdefault(name, f"{site.file}:{site.line}")
    return names, unresolved, excluded


def main(argv: list[str]) -> int:
    if len(argv) != 2:
        print("usage: tables.py <iarf-network.zip>", file=sys.stderr)
        return 2
    names, unresolved, excluded = expected_tables(Path(argv[1]))
    for name, where in sorted(names.items()):
        print(f"{name}\t{where}")
    for site in excluded:
        print(
            f"EXCLUDED\t{site.file}:{site.line}\t{site.expr}\t{site.reason}",
            file=sys.stderr,
        )
    for site in unresolved:
        print(f"UNRESOLVED\t{site.file}:{site.line}\t{site.expr}", file=sys.stderr)
    print(
        f"{len(names)} names, {len(excluded)} excluded, {len(unresolved)} unresolved",
        file=sys.stderr,
    )
    return 1 if unresolved else 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
