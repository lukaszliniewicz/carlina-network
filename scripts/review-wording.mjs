#!/usr/bin/env node
/**
 * Writes frontend/src/features/translations/reviewWording.ts from the review
 * contract's shared wording (wp-content/plugins/iarf-network/inc/review-v1/ui/
 * review.pot, vendored byte for byte): one literal gettext call per entry, with
 * its context and its note for translators, under this product's own text
 * domain. The Network's i18n extraction therefore carries every shared entry
 * into the iarf-network catalogues, and a screen asks for a string through the
 * generated maps (SINGLE and PLURAL) instead of repeating the context and
 * domain. This adapts the Library's generator, which writes the same maps
 * under the Library's domain.
 *
 *     node scripts/review-wording.mjs          write the TypeScript module
 *     node scripts/review-wording.mjs --check  fail if the module differs from
 *                                              the POT, or a Network PO does
 *                                              not carry a vendored translation
 *     node scripts/review-wording.mjs --merge-po <folder>
 *                                              write one <locale>.json answer
 *                                              file per vendored language into
 *                                              the folder, for i18n:merge
 *
 * The Network's PO files are kept in step by `npm run i18n:update` (the pinned
 * WP-CLI's update-po), so this script never writes them: --merge-po only
 * prepares the answers, and `npm run i18n:merge` fills entries that have no
 * translation yet and refuses one that already carries a different wording.
 */
import { createRequire } from "node:module";
import { mkdir, readFile, readdir, writeFile } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { entryId } from "./i18n-catalogue.mjs";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..");
const POT = join(
  ROOT,
  "wp-content/plugins/iarf-network/inc/review-v1/ui/review.pot",
);
const OUT = join(ROOT, "frontend/src/features/translations/reviewWording.ts");
const VENDORED_LANGUAGES = join(
  ROOT,
  "wp-content/plugins/iarf-network/inc/review-v1/ui/languages",
);
const NETWORK_LANGUAGES = join(
  ROOT,
  "wp-content/plugins/iarf-network/languages",
);
const DOMAIN = "iarf-network";
const CONTEXT = "translation review";

/** The entries of a PO or POT file: comments, references, context, plurals. */
export function parseCatalogue(text) {
  const entries = [];
  const unquote = (line) => JSON.parse(line.slice(line.indexOf('"')));
  for (const block of text.split(/\n\s*\n/)) {
    const entry = {
      comments: [],
      references: [],
      msgctxt: null,
      msgid: null,
      msgidPlural: null,
      msgstrs: [],
    };
    let field = null;
    for (const line of block.split("\n")) {
      if (line.startsWith("#.")) entry.comments.push(line.slice(2).trim());
      else if (line.startsWith("#:"))
        entry.references.push(
          ...line.slice(2).trim().split(/\s+/).filter(Boolean),
        );
      else if (line.startsWith("msgctxt ")) {
        field = "msgctxt";
        entry.msgctxt = unquote(line);
      } else if (line.startsWith("msgid_plural ")) {
        field = "msgidPlural";
        entry.msgidPlural = unquote(line);
      } else if (line.startsWith("msgid ")) {
        field = "msgid";
        entry.msgid = unquote(line);
      } else if (line.startsWith("msgstr[")) {
        const index = Number(line.slice("msgstr[".length, line.indexOf("]")));
        field = index;
        entry.msgstrs[index] = unquote(line);
      } else if (line.startsWith("msgstr")) {
        field = 0;
        entry.msgstrs[0] = unquote(line);
      } else if (line.startsWith('"') && field !== null) {
        const value = unquote(line);
        if (typeof field === "number") entry.msgstrs[field] += value;
        else entry[field] += value;
      }
    }
    if (entry.msgid) entries.push(entry);
  }
  return entries;
}

const entryKey = (entry) =>
  JSON.stringify([entry.msgctxt, entry.msgid, entry.msgidPlural]);

const sameForms = (left, right) =>
  left.length === right.length &&
  left.every((form, index) => form === right[index]);

/**
 * The i18n:merge answers a catalogue text still needs for the incoming
 * entries: an entry with no translation, or already carrying the incoming
 * one, gets an answer (the equal case is left alone by the merge); an absent
 * entry is named as missing and one carrying a different wording as
 * differing, for a person to resolve by hand.
 */
export function answersFor(existingText, incoming) {
  const held = new Map(
    parseCatalogue(existingText).map((entry) => [entryKey(entry), entry]),
  );
  const translations = {};
  const missing = [];
  const differing = [];
  for (const entry of incoming) {
    const answer = entry.msgidPlural ? entry.msgstrs : entry.msgstrs[0];
    const current = held.get(entryKey(entry));
    if (!current) {
      missing.push(entry.msgid);
      continue;
    }
    if (
      current.msgstrs.every((form) => form === "") ||
      sameForms(current.msgstrs, entry.msgstrs)
    )
      translations[entryId(entry)] = answer;
    else differing.push(entry.msgid);
  }
  return { translations, missing, differing };
}

/** The incoming entries whose vendored translation a catalogue text lacks. */
export function missingTranslations(existingText, incoming) {
  const held = new Map(
    parseCatalogue(existingText).map((entry) => [entryKey(entry), entry]),
  );
  const lacking = [];
  for (const entry of incoming) {
    const current = held.get(entryKey(entry));
    if (!current || !sameForms(current.msgstrs, entry.msgstrs))
      lacking.push(entry.msgid);
  }
  return lacking;
}

const quote = (value) =>
  `'${value
    .replace(/\\/g, "\\\\")
    .replace(/'/g, "\\'")
    .replace(/\n/g, "\\n")
    .replace(/\r/g, "\\r")
    .replace(/\t/g, "\\t")}'`;

function note(entry) {
  const text = entry.comments.join(" ").replace(/\*\//g, "* /");
  return text ? `        /* translators: ${text} */\n` : "";
}

/** The module's source, before formatting. */
export function render(entries) {
  const single = [];
  const plural = [];
  const seenSingle = new Set();
  const seenPlural = new Set();
  for (const entry of entries) {
    if (entry.msgctxt !== CONTEXT)
      throw new Error(`unexpected context for ${entry.msgid}`);
    if (entry.msgidPlural) {
      if (seenPlural.has(entry.msgid))
        throw new Error(`duplicate plural entry for ${entry.msgid}`);
      seenPlural.add(entry.msgid);
      plural.push(
        `    ${quote(entry.msgid)}: (count: number) =>\n${note(entry)}        _nx(\n            ${quote(entry.msgid)},\n            ${quote(entry.msgidPlural)},\n            count,\n            '${CONTEXT}',\n            '${DOMAIN}',\n        ),\n`,
      );
    } else {
      if (seenSingle.has(entry.msgid))
        throw new Error(`duplicate entry for ${entry.msgid}`);
      seenSingle.add(entry.msgid);
      single.push(
        `    ${quote(entry.msgid)}: () =>\n${note(entry)}        _x(${quote(entry.msgid)}, '${CONTEXT}', '${DOMAIN}'),\n`,
      );
    }
  }
  return [
    "// Generated by scripts/review-wording.mjs from wp-content/plugins/iarf-network/inc/review-v1/ui/review.pot. Do not edit.\n",
    "import { _nx, _x } from '@/shared/i18n/wordpress';\n\n",
    "export const SINGLE = {\n",
    ...single,
    "} as const;\n\n",
    "export const PLURAL = {\n",
    ...plural,
    "} as const;\n",
  ].join("");
}

async function locales() {
  const names = (await readdir(VENDORED_LANGUAGES))
    .map((name) => /^review-(.+)\.po$/.exec(name)?.[1])
    .filter((locale) => locale !== undefined)
    .sort();
  if (names.length === 0)
    throw new Error(`no vendored review catalogues in ${VENDORED_LANGUAGES}`);
  return names;
}

async function formatted(entries) {
  const require = createRequire(join(ROOT, "frontend/package.json"));
  const prettier = require("prettier");
  const config = JSON.parse(
    await readFile(join(ROOT, "frontend/.prettierrc.json"), "utf8"),
  );
  return prettier.format(render(entries), { ...config, parser: "typescript" });
}

async function networkCatalogue(locale) {
  const target = join(NETWORK_LANGUAGES, `${DOMAIN}-${locale}.po`);
  return readFile(target, "utf8").catch(() => {
    throw new Error(`missing Network catalogue: ${target}`);
  });
}

async function main() {
  const flags = process.argv.slice(2);
  const mergeAt = flags.indexOf("--merge-po");
  const rest =
    mergeAt >= 0
      ? flags.filter((_, index) => index !== mergeAt && index !== mergeAt + 1)
      : flags;
  const known = new Set(["--check"]);
  if (
    (mergeAt >= 0 && flags.length !== 2) ||
    rest.some((flag) => !known.has(flag)) ||
    new Set(rest).size !== rest.length
  )
    throw new Error(
      "usage: review-wording.mjs [--check | --merge-po <folder>]",
    );
  const entries = parseCatalogue(await readFile(POT, "utf8"));
  if (mergeAt >= 0) {
    const folder = resolve(flags[1]);
    await mkdir(folder, { recursive: true });
    for (const locale of await locales()) {
      const incoming = parseCatalogue(
        await readFile(join(VENDORED_LANGUAGES, `review-${locale}.po`), "utf8"),
      );
      const { translations, missing, differing } = answersFor(
        await networkCatalogue(locale),
        incoming,
      );
      if (missing.length)
        throw new Error(
          `${DOMAIN}-${locale}.po lacks ${missing.length} review entries (first: ${JSON.stringify(missing[0])}); run npm run i18n:update first`,
        );
      if (differing.length)
        throw new Error(
          `${DOMAIN}-${locale}.po carries a different wording for ${JSON.stringify(differing[0])}; resolve it by hand`,
        );
      const path = join(folder, `${locale}.json`);
      await writeFile(
        path,
        `${JSON.stringify({ locale, translations }, null, 2)}\n`,
      );
      console.log(
        `review answers written: ${locale}: ${Object.keys(translations).length} entries`,
      );
    }
    return;
  }
  const source = await formatted(entries);
  if (flags.includes("--check")) {
    const current = await readFile(OUT, "utf8").catch(() => "");
    if (current !== source)
      throw new Error(`${OUT} differs from the POT; run the script`);
    for (const locale of await locales()) {
      const incoming = parseCatalogue(
        await readFile(join(VENDORED_LANGUAGES, `review-${locale}.po`), "utf8"),
      );
      const lacking = missingTranslations(
        await networkCatalogue(locale),
        incoming,
      );
      if (lacking.length)
        throw new Error(
          `${DOMAIN}-${locale}.po does not carry ${lacking.length} review translations (first: ${JSON.stringify(lacking[0])}); run node scripts/review-wording.mjs --merge-po <folder>, then npm run i18n:merge -- --translations <folder>`,
        );
    }
    console.log(`review wording current: ${entries.length} entries`);
    return;
  }
  await mkdir(dirname(OUT), { recursive: true });
  await writeFile(OUT, source);
  console.log(`review wording written: ${entries.length} entries`);
}

if (
  process.argv[1] &&
  resolve(process.argv[1]) === fileURLToPath(import.meta.url)
)
  main().catch((error) => {
    console.error(`review-wording: ${error.message}`);
    process.exitCode = 1;
  });
