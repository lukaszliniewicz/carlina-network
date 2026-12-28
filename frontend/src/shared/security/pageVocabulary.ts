/**
 * The LMS page vocabulary, imported at build time from the plugin's data file so
 * the browser and the PHP normaliser read one list (no runtime fetch, no copy).
 */
import vocabularyFile from '../../../../wp-content/plugins/iarf-network/config/lms-page-vocabulary.json';

export type PageAttributeRule =
    | { kind: 'url' }
    | { kind: 'embed_url' }
    | { kind: 'text' }
    | { kind: 'heading_id' }
    | { kind: 'pattern'; pattern: string }
    | { kind: 'enum'; values: string[] }
    | { kind: 'classes'; values: string[]; patterns: string[] }
    | { kind: 'style'; patterns: string[] };

export type PageElementRule = {
    tag: string;
    match_class?: string;
    children: string[];
    attributes?: Record<string, PageAttributeRule>;
    required_attributes?: string[];
};

export type PageVocabulary = {
    version: 1;
    limits: { max_bytes: number; max_elements: number; max_depth: number };
    url_protocols: string[];
    embed_hosts: string[];
    root: { children: string[] };
    groups: Record<string, string[]>;
    elements: Record<string, PageElementRule>;
    checks: string[];
};

export const pageVocabulary = vocabularyFile as PageVocabulary;

/**
 * The hosts course texts may embed: the vocabulary file's own, and the ones the site adds. The server sends
 * the site's full list with the app settings (`page_embed_hosts`), the list the PHP normaliser accepts, so
 * the browser and the server allow the same embeds. Without the setting, the file's list applies.
 */
const siteEmbedHosts: unknown =
    typeof window === 'undefined'
        ? undefined
        : (window as unknown as { IARF_Settings?: { page_embed_hosts?: unknown } }).IARF_Settings
              ?.page_embed_hosts;

export const pageEmbedHosts: ReadonlySet<string> = new Set(
    [
        ...pageVocabulary.embed_hosts,
        ...(Array.isArray(siteEmbedHosts)
            ? siteEmbedHosts.filter((host): host is string => typeof host === 'string')
            : []),
    ].map((host) => host.toLowerCase()),
);

const elementRules = Object.values(pageVocabulary.elements);

/** Every tag the vocabulary allows anywhere. */
export const pageVocabularyTags = [...new Set(elementRules.map((rule) => rule.tag))].sort();

/** Every attribute name the vocabulary allows on some element. */
export const pageVocabularyAttributes = [
    ...new Set(elementRules.flatMap((rule) => Object.keys(rule.attributes ?? {}))),
].sort();

const addressAttributes = new Set(
    elementRules.flatMap((rule) =>
        Object.entries(rule.attributes ?? {})
            .filter(([, attribute]) => attribute.kind === 'url' || attribute.kind === 'embed_url')
            .map(([name]) => name),
    ),
);

/** Attributes that are never addresses (DOMPurify must not read their values as URLs). */
export const pageVocabularyPlainAttributes = pageVocabularyAttributes.filter(
    (name) => !addressAttributes.has(name),
);
