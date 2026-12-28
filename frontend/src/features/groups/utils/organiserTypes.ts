export interface OrganiserTypeChoice {
    slug: string;
    name: string;
}

/**
 * The organiser types an event form offers: the calendar's own list, in the order the calendar gives it. A type the
 * event already has stays in the list even when the calendar no longer offers it, so saving the event keeps its type.
 */
export function organiserTypeChoices(
    types: OrganiserTypeChoice[] | undefined,
    stored: string | null | undefined,
): OrganiserTypeChoice[] {
    const choices = [...(types ?? [])];
    if (stored && !choices.some((choice) => choice.slug === stored)) {
        choices.push({ slug: stored, name: stored });
    }
    return choices;
}

/** A new event starts with the member group type when the calendar has it, otherwise with the first type it has. */
export function defaultOrganiserType(choices: OrganiserTypeChoice[]): string {
    if (choices.some((choice) => choice.slug === 'member_group')) {
        return 'member_group';
    }
    return choices[0]?.slug ?? '';
}
