import { __, _x, sprintf } from '../../../shared/i18n/wordpress.ts';
import type {
    ContactKind,
    ContactLabel,
    ContactLevel,
    ContactPeople,
} from '../../../api/groupContacts.ts';
import { describeAudienceChoice } from './whoCanSee.ts';

/**
 * Sensitivity levels are ranked labels (rank 1 to 4). General is no ranked label at all, so it
 * has rank 0 here. Each level includes the ones below it: whoever fails one fails every higher one.
 */

type Ranked = Pick<ContactLabel, 'id' | 'label' | 'rank'>;

/** One option of a sensitivity control. `id` null is General, or "the record's own level" on an entry. */
export interface LevelChoice {
    id: number | null;
    name: string;
    rank: number;
    disabled: boolean;
}

/** The group's sensitivity levels the viewer can see, lowest first. */
export function rankedLabels<Label extends Pick<ContactLabel, 'rank'>>(labels: Label[]): Label[] {
    return labels.filter((label) => (label.rank ?? 0) > 0).sort((a, b) => a.rank - b.rank);
}

/** Ordinary labels: what a contact is, not how sensitive it is. */
export function plainLabels<Label extends Pick<ContactLabel, 'rank'>>(labels: Label[]): Label[] {
    return labels.filter((label) => !((label.rank ?? 0) > 0));
}

export function levelRank(id: number | null | undefined, ranked: Ranked[]): number {
    if (!id) return 0;
    return ranked.find((label) => label.id === id)?.rank ?? 0;
}

/**
 * A level is kept from agents when it, or any level below it, is: the server treats every rank
 * from the lowest kept one upwards as kept.
 */
export function isKeptLevel(
    rank: number,
    ranked: Array<Pick<ContactLabel, 'rank' | 'kept_from_external'>>,
): boolean {
    if (rank <= 0) return false;
    return ranked.some((label) => label.kept_from_external && label.rank > 0 && label.rank <= rank);
}

/** The level new records of this kind start at, if the group set one. */
export function defaultLevel<
    Label extends Pick<ContactLabel, 'rank' | 'default_person' | 'default_organisation'>,
>(ranked: Label[], kind: ContactKind): Label | null {
    const key = kind === 'organisation' ? 'default_organisation' : 'default_person';
    return ranked.filter((label) => label.rank > 0 && label[key]).at(-1) ?? null;
}

/** General, then each level; none below `floor` (a rank) may be chosen. */
export function levelChoices(ranked: Ranked[], floor: number): LevelChoice[] {
    return [
        {
            id: null,
            name: _x('General', 'sensitivity level', 'iarf-network'),
            rank: 0,
            disabled: floor > 0,
        },
        ...ranked.map((label) => ({
            id: label.id,
            name: label.label,
            rank: label.rank,
            disabled: label.rank < floor,
        })),
    ];
}

/**
 * An entry's choices: the record's own level, then only the levels above it (and the entry's
 * current level, should the record have been raised past it since). Without the right to loosen,
 * nothing below the entry's current level can be chosen, and the server counts going back to the
 * record's level as lowering too.
 */
export function entryLevelChoices(
    ranked: Ranked[],
    recordLevel: ContactLevel | null,
    entryLevel: ContactLevel | null,
    canLower: boolean,
): LevelChoice[] {
    const recordRank = recordLevel?.rank ?? 0;
    const floor = canLower ? 0 : (entryLevel?.rank ?? 0);
    const same: LevelChoice = {
        id: null,
        name: sprintf(
            /* translators: %s: the contact's own sensitivity level, e.g. "General". */
            __('Same as the record (%s)', 'iarf-network'),
            recordLevel?.name || _x('General', 'sensitivity level', 'iarf-network'),
        ),
        rank: recordRank,
        disabled: !canLower && entryLevel !== null,
    };
    const above = ranked
        .filter((label) => label.rank > recordRank || label.id === entryLevel?.id)
        .map((label) => ({
            id: label.id,
            name: label.label,
            rank: label.rank,
            disabled: label.rank < floor,
        }));
    return [same, ...above];
}

/** The line under a sensitivity control: who sees what carries the chosen level. */
export function levelDescription(
    label: Pick<ContactLabel, 'view' | 'rank'> | null,
    ranked: Array<Pick<ContactLabel, 'rank' | 'kept_from_external'>>,
    people: ContactPeople,
    currentUserId: number,
): string {
    if (!label) return __('Everyone who can see this group’s contacts.', 'iarf-network');
    const sight = label.view
        ? describeAudienceChoice(label.view, people, currentUserId, 'see')
        : __('Everyone who can see this group’s contacts.', 'iarf-network');
    return isKeptLevel(label.rank, ranked)
        ? `${sight} ${__('Kept from agents and connected apps.', 'iarf-network')}`
        : sight;
}

/** "Each level includes the one below", with the group's own names. */
export function includesSentence(lower: string, higher: string): string {
    return sprintf(
        /* translators: 1: a lower sensitivity level, 2: the level above it, e.g. "Restricted", "Confidential". */
        __(
            'Each level includes the one below: someone who cannot see %1$s records cannot see %2$s ones either.',
            'iarf-network',
        ),
        lower,
        higher,
    );
}

/** What "Who can see this" says about a record's level, when the group has levels. */
export function levelSentences(level: ContactLevel | null, ranked: Ranked[]): string[] {
    if (!level) {
        return ranked.length > 0 ? [__('Sensitivity: General.', 'iarf-network')] : [];
    }
    const sentences = [
        sprintf(
            /* translators: %s: a sensitivity level, e.g. "Confidential". */
            __('Sensitivity: %s.', 'iarf-network'),
            level.name,
        ),
    ];
    const below = ranked.filter((label) => label.rank < level.rank).at(-1);
    if (below) sentences.push(includesSentence(below.label, level.name));
    return sentences;
}
