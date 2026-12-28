/** A person a post mentions. `key` is the mention's data-id: the mention name, the slug or the numeric id. */
export interface MentionedPerson {
    key: string;
    label: string;
}

/** The fields that identify a person in a member or guest list. */
export interface PersonRef {
    id?: number | string;
    slug?: string;
    mention_name?: string;
}

const ENTITIES: Record<string, string> = {
    amp: '&',
    quot: '"',
    '#039': "'",
    '#39': "'",
    lt: '<',
    gt: '>',
};

function attribute(tag: string, name: string): string {
    const match = new RegExp(`\\s${name}="([^"]*)"`).exec(tag);
    return match
        ? match[1].replace(/&(amp|quot|lt|gt|#039|#39);/g, (_, entity: string) => ENTITIES[entity])
        : '';
}

/** The people a post's HTML mentions, once each, in the order they appear. */
export function mentionedPeople(html: string): MentionedPerson[] {
    const people = new Map<string, MentionedPerson>();
    for (const match of html.matchAll(/<span\b[^>]*>/gi)) {
        const tag = match[0];
        if (!/\sdata-type="mention"/.test(tag)) continue;
        const key = attribute(tag, 'data-id');
        if (key === '' || people.has(key)) continue;
        people.set(key, { key, label: attribute(tag, 'data-label') || key });
    }
    return [...people.values()];
}

/** Every key a mention may carry for these people: their id, their mention name and their slug. */
export function personKeys(people: readonly PersonRef[]): Set<string> {
    const keys = new Set<string>();
    for (const person of people) {
        for (const value of [person.id, person.mention_name, person.slug]) {
            if (value !== undefined && value !== null && String(value) !== '')
                keys.add(String(value));
        }
    }
    return keys;
}

/** The mentioned people who are neither members nor current guests of the discussion. */
export function newGuestMentions(
    mentioned: readonly MentionedPerson[],
    memberKeys: ReadonlySet<string>,
    guestKeys: ReadonlySet<string>,
): MentionedPerson[] {
    return mentioned.filter((person) => !memberKeys.has(person.key) && !guestKeys.has(person.key));
}
