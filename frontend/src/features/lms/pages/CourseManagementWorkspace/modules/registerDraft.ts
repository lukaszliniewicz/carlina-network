import type { RegisterMark, RegisterPerson, SessionRegister } from '@/api/lms/registers';
import { _n, sprintf } from '@/shared/i18n/wordpress';

/** The minutes of everybody who is ticked, 0 while the field is empty. Whoever is missing is not ticked. */
export type Ticks = ReadonlyMap<number, number>;

export const savedTicks = (people: RegisterPerson[]): Ticks =>
    new Map(
        people
            .filter((person) => person.present)
            .map((person) => [person.user_id, person.minutes] as const),
    );

export const sameTicks = (one: Ticks, other: Ticks) =>
    one.size === other.size && [...one].every(([id, minutes]) => other.get(id) === minutes);

/** Whether the session was theirs to attend: enrolled when it began, and still in the course. */
export const isExpected = (person: RegisterPerson) => !person.joined_later && !person.left;

export const everyoneExpected = (register: SessionRegister, ticks: Ticks): Ticks => {
    const all = new Map(ticks);
    for (const person of register.people) {
        if (isExpected(person) && !all.has(person.user_id))
            all.set(person.user_id, register.session.minutes);
    }
    return all;
};

/** Whoever could have come: everybody enrolled at the time, and anyone else who is ticked. */
export const possible = (people: RegisterPerson[], ticks: Ticks) =>
    people.filter((person) => !person.joined_later || ticks.has(person.user_id)).length;

/**
 * What a save sends. Somebody who enrolled later and is not ticked gets no mark, so that the
 * register does not call them absent from a session before their time.
 */
export const marksOf = (people: RegisterPerson[], ticks: Ticks): RegisterMark[] =>
    people.flatMap((person): RegisterMark[] => {
        const minutes = ticks.get(person.user_id);
        if (minutes !== undefined)
            return [{ user_id: person.user_id, present: true, minutes: minutes || null }];
        if (!person.joined_later)
            return [{ user_id: person.user_id, present: false, minutes: null }];
        return person.present === null
            ? []
            : [{ user_id: person.user_id, present: null, minutes: null }];
    });

export const presentLine = (present: number, of: number) =>
    sprintf(
        /* translators: 1: how many people were at a session, 2: how many could have been. */
        _n('%1$d of %2$d present', '%1$d of %2$d present', of, 'iarf-network'),
        present,
        of,
    );

export const typedLine = (people: number) =>
    sprintf(
        /* translators: %d: how many participants. */
        _n(
            'The attendance of %d participant was typed in by hand. From their first mark in a register, only the registers count.',
            'The attendance of %d participants was typed in by hand. From their first mark in a register, only the registers count.',
            people,
            'iarf-network',
        ),
        people,
    );
