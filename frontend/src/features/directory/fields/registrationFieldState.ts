import type {
    CompiledField,
    CompiledRegistrationSchema,
    FieldCondition,
    FieldValue,
    SelectionRules,
} from './schema';
import { __, _n, sprintf } from '../../../shared/i18n/wordpress.ts';
import { formatList } from '../../../shared/i18n/locale.ts';

export const fieldHasValue = (value: FieldValue | undefined): boolean =>
    value !== undefined &&
    (Array.isArray(value)
        ? value.length > 0
        : typeof value === 'string'
          ? value.trim() !== ''
          : true);

const comparableValue = (field: CompiledField, value: FieldValue): FieldValue => {
    // Spaces a member left around what they typed do not change the answer, as the presence check ignores them.
    const typed = typeof value === 'string' ? value.trim() : value;
    if (field.value_kind === 'number' && typeof typed === 'string' && typed !== '') {
        const number = Number(typed);
        if (Number.isFinite(number)) return number;
    }
    return field.value_kind === 'date' &&
        typeof typed === 'string' &&
        /^\d{4}-\d{2}-\d{2}$/.test(typed)
        ? `${typed} 00:00:00`
        : typed;
};

/** Match the server's typed conditions, treating a hidden controller as absent. */
export function registrationFieldState(
    schema: CompiledRegistrationSchema,
    answers: Record<string, FieldValue>,
): {
    visible: Set<string>;
    required: Set<string>;
    excludedChoices: Record<string, string[]>;
    selectionErrors: Record<string, string>;
} {
    const fields = new Map(
        schema.sections.flatMap((section) =>
            section.items.map((field) => [field.id, field] as const),
        ),
    );
    const visibility = new Map<string, boolean>();
    const visiting = new Set<string>();

    const matches = (condition: FieldCondition): boolean => {
        if ('all' in condition) return condition.all.every(matches);
        if ('any' in condition) return condition.any.some(matches);
        const source = fields.get(condition.item_id);
        if (!source || !isVisible(source.id)) return false;
        const value = answers[condition.item_id] ?? (source.kind === 'consent' ? false : undefined);
        const present = fieldHasValue(value);
        if (condition.op === 'answered') return present;
        if (condition.op === 'not_answered') return !present;
        if (!present || value === undefined || !('value' in condition)) return false;
        if (condition.op === 'contains' || condition.op === 'not_contains') {
            const contains = Array.isArray(value) && value.includes(String(condition.value));
            return condition.op === 'contains' ? contains : Array.isArray(value) && !contains;
        }
        const equal = comparableValue(source, value) === condition.value;
        return condition.op === 'neq' ? !equal : equal;
    };

    const isVisible = (id: string): boolean => {
        const previous = visibility.get(id);
        if (previous !== undefined) return previous;
        const field = fields.get(id);
        if (!field || visiting.has(id)) return false;
        visiting.add(id);
        const visible = field.when === null || matches(field.when);
        visiting.delete(id);
        visibility.set(id, visible);
        return visible;
    };

    const visible = new Set<string>();
    const required = new Set<string>();
    for (const field of fields.values()) {
        if (!isVisible(field.id)) continue;
        visible.add(field.id);
        if (field.required || (field.required_when !== null && matches(field.required_when)))
            required.add(field.id);
    }
    const excludedChoices: Record<string, string[]> = {};
    const selectionErrors: Record<string, string> = {};
    if (schema.schema_version === 2) {
        for (const field of fields.values()) {
            if (!visible.has(field.id)) continue;
            const rules = field.selection;
            if (!rules) continue;
            const excluded = [
                ...new Set(
                    (rules.exclude_when ?? [])
                        .filter((rule) => matches(rule.when))
                        .flatMap((rule) => rule.values),
                ),
            ];
            excludedChoices[field.id] = excluded;
            const answer = answers[field.id];
            const selected = Array.isArray(answer)
                ? answer
                : typeof answer === 'string' && answer.trim() !== ''
                  ? [answer]
                  : [];
            const error = selectionError(field, rules, selected, excluded);
            if (error) selectionErrors[field.id] = error;
        }
    }
    return { visible, required, excludedChoices, selectionErrors };
}

const choiceLabel = (field: CompiledField, value: string) =>
    field.choices.find((choice) => choice.value === value)?.label ?? value;

/** Join labels in the display language: "A", "A and B", "A, B and C". */
export const listLabels = (labels: string[]) => formatList(labels);

/** Say which rule an answer breaks, so the person knows what to change. */
function selectionError(
    field: CompiledField,
    rules: SelectionRules,
    selected: string[],
    excluded: string[],
): string | null {
    const blocked = selected.filter((value) => excluded.includes(value));
    if (blocked.length)
        return sprintf(
            /* translators: %s: a list of answer labels. */
            _n(
                '%s is not available with your other answers.',
                '%s are not available with your other answers.',
                blocked.length,
                'iarf-network',
            ),
            listLabels(blocked.map((value) => choiceLabel(field, value))),
        );
    if (rules.min != null && selected.length < rules.min)
        return rules.min === 1
            ? __('Choose at least one option.', 'iarf-network')
            : sprintf(
                  /* translators: %d: the fewest answers the person must choose. */
                  _n(
                      'Choose at least %d option.',
                      'Choose at least %d options.',
                      rules.min,
                      'iarf-network',
                  ),
                  rules.min,
              );
    if (rules.max != null && selected.length > rules.max)
        return rules.max === 1
            ? __('Choose only one option.', 'iarf-network')
            : sprintf(
                  /* translators: %d: the most answers the person may choose. */
                  _n(
                      'Choose no more than %d option.',
                      'Choose no more than %d options.',
                      rules.max,
                      'iarf-network',
                  ),
                  rules.max,
              );
    for (const group of rules.exclusive_groups ?? []) {
        const clash = selected.filter((value) => group.includes(value));
        if (clash.length > 1)
            return sprintf(
                /* translators: %s: a list of answer labels. */
                __("%s can't be chosen together.", 'iarf-network'),
                listLabels(clash.map((value) => choiceLabel(field, value))),
            );
    }
    return null;
}

/** Strip hidden answers before submission; the server independently checks them. */
export function visibleRegistrationAnswers(
    schema: CompiledRegistrationSchema,
    answers: Record<string, FieldValue>,
): Record<string, FieldValue> {
    const { visible } = registrationFieldState(schema, answers);
    return Object.fromEntries(
        Object.entries(answers)
            .filter(([id]) => visible.has(id))
            .map(([id, value]) => [id, typeof value === 'string' ? value.trim() : value]),
    );
}

/** Honour the most recent explicit choice when a configured group is exclusive. */
export function resolveExclusiveSelection(
    rules: SelectionRules | undefined,
    before: FieldValue | undefined,
    next: FieldValue,
): { value: FieldValue; cleared: boolean; added: string[]; removed: string[] } {
    if (!Array.isArray(next) || !rules?.exclusive_groups?.length)
        return { value: next, cleared: false, added: [], removed: [] };
    const groups = rules.exclusive_groups;
    const clash = (left: string, right: string) =>
        left !== right && groups.some((group) => group.includes(left) && group.includes(right));
    const previous = Array.isArray(before) ? before : [];
    const added = next.filter((value) => !previous.includes(value));
    // Additions apply in order, so when one change adds two answers that clash, the later stays.
    const kept = new Set(next.filter((value) => !added.includes(value)));
    for (const latest of added) {
        for (const value of kept) if (clash(value, latest)) kept.delete(value);
        kept.add(latest);
    }
    const value = next.filter((entry) => kept.has(entry));
    const removed = next.filter((entry) => !kept.has(entry));
    return {
        value,
        cleared: removed.length > 0,
        added: added.filter((entry) => kept.has(entry)),
        removed,
    };
}
