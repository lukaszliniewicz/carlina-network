import type { ChoiceGroup } from './schema';

export interface PlacedChoice {
    value: string;
    label: string;
    /** Position in the question's flat choice list, which keeps input ids stable. */
    index: number;
    description: string;
}

export interface ChoiceBlock {
    title: string;
    description: string;
    choices: PlacedChoice[];
}

/**
 * Groups in their declared order, each with its choices in the question's own order, then
 * every remaining choice in an untitled block. Values the question no longer offers and empty
 * groups are skipped, so a stale group never hides or invents a choice.
 */
export function groupChoices(
    choices: { value: string; label: string }[],
    groups: ChoiceGroup[] = [],
    descriptions: { value: string; description: string }[] = [],
): ChoiceBlock[] {
    const notes = new Map(descriptions.map((entry) => [entry.value, entry.description]));
    const placed = choices.map((choice, index) => ({
        value: choice.value,
        label: choice.label,
        index,
        description: notes.get(choice.value) ?? '',
    }));
    const claimed = new Set<string>();
    const blocks: ChoiceBlock[] = [];
    for (const group of groups) {
        const members = placed.filter(
            (choice) => group.values.includes(choice.value) && !claimed.has(choice.value),
        );
        members.forEach((choice) => claimed.add(choice.value));
        if (members.length)
            blocks.push({ title: group.title, description: group.description, choices: members });
    }
    const rest = placed.filter((choice) => !claimed.has(choice.value));
    if (rest.length) blocks.push({ title: '', description: '', choices: rest });
    return blocks;
}
