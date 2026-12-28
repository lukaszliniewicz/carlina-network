# Public-tree export

`export.mjs` builds a public source tree from a committed ref into an empty
directory outside the repository, then checks what it wrote:

```sh
node scripts/public-tree/export.mjs /path/outside/the/repo/network-public HEAD
node scripts/public-tree/export.mjs --check /path/to/an/exported/tree
```

Content comes from git at the ref, so commit first. A failed check refuses the
export: the script removes what it wrote and exits 1. Add `--keep-on-failure` to
keep the tree for inspection. The script reads only its own files beside it:
`exclude.txt`, `allowlist.txt` and the optional
`private-patterns.json`. The exported tree carries the first two, and not the
third.

## Rules

- `exclude.txt` lists the paths left out. Patterns follow `.gitignore`: a
  pattern with a slash starts at the root, a trailing slash names a folder,
  and the last matching line decides. A line starting with `!` puts a path
  back in.
- `private-patterns.json` holds the private checks: names of people and groups,
  host names, server accounts, and the identifier of a plugin that is not
  public. It lives in the private repository and is excluded from the export.
  Without it, the script prints one notice line and runs the generic checks.
- The exported `package.json` files and workflow files are rewritten. A script
  or a workflow step that names an excluded path is dropped, and a script left
  with nothing to run goes too. The coverage guard loses the lines of its list
  of manual tests that name an excluded file. The rest of each file stays as it
  is.
- `allowlist.txt` exempts a path from one named check, with a reason. The
  checker and its detection fixtures are exempt from every check.
- The handbook pages are kept by a `!` line in `exclude.txt`. Those listed in
  `DOCUMENT_PAGES` in `export.mjs` are also named in the output when the export
  lacks one. `tests/public-tree.test.mjs` checks that each listed page is kept.

## Checks

The export fails when it finds:

- an excluded path in the tree;
- a home folder path (POSIX, Windows, macOS, or a named user's `~` path);
- a personal e-mail address, meaning any domain not reserved for documentation;
- a long hexadecimal or base64 literal outside lock files;
- a file over 1 MiB that is not a known asset;
- a `package.json` script or a workflow step that names a path missing from
  the tree, or an npm script that does not exist;
- a relative link in a Markdown page that names nothing in the tree, or a link
  to a heading that the same page does not have (`#` anchors follow GitHub's
  rules; links in code are not checked);
- an absolute or escaping symlink;
- with the private file present, a private name, group, host, server account or
  plugin identifier, in the text of a file, in its name, or in the bytes of a
  binary file.

The names of the organisation are listed with their places and lines, as a
report. They do not fail the export. The report never prints a private value: a
match in a path or a message appears as the kind of check that found it.

## Adding a rule

Add a private pattern to `private-patterns.json` under `checks` (it fails) or
`reports` (it only lists), with an id and a kind. The output names the kind and
the place, never the matched text.

Add an `allowlist.txt` line only for a value that is correct where it is, such as
a digest or a fixture, and give the reason in the same line.

## Tests

- `tests/public-tree.test.mjs` runs in the public tree. It covers the rules and
  each generic check on small fixtures.
- `tests/public-tree-private.test.mjs` runs in the private tree only, and the
  export leaves it out. It plants one example of each private kind in a clean
  copy and checks that the export refuses it.
