import { useState, type ComponentProps } from 'react';

type InputProps = Omit<
    ComponentProps<'input'>,
    'type' | 'value' | 'defaultValue' | 'onChange' | 'onBlur'
>;

const numberText = (value: number | null) => (value === null ? '' : String(value));

/**
 * A number field whose changes reach the draft at once, so that Save and Finalise are right while
 * the field still has the focus. An empty field commits `null`; a number that `valid` accepts
 * commits that number; anything else (a half-typed '-' or '1e', or a value `valid` refuses)
 * commits nothing. The text is kept as typed and is replaced from `value` only when `value` differs
 * from what the text means, where an empty field means `emptyValue`. When the field is left the
 * text is tidied: an empty field takes `emptyValue`, and text that is not accepted is put back as
 * it was.
 */
export function DraftNumberInput({
    value,
    emptyValue = null,
    valid = () => true,
    onCommit,
    ...input
}: InputProps & {
    value: number | null;
    emptyValue?: number | null;
    valid?: (value: number) => boolean;
    onCommit: (value: number | null) => void;
}) {
    const [text, setText] = useState(() => numberText(value));
    // What the text means: `emptyValue` for an empty field, the number for an accepted number,
    // and undefined for text still being typed or not accepted.
    const meaning = (raw: string): number | null | undefined => {
        if (raw.trim() === '') return emptyValue;
        const number = Number(raw);
        return Number.isFinite(number) && valid(number) ? number : undefined;
    };
    const meant = meaning(text);
    if (meant !== undefined && meant !== value && text !== numberText(value)) {
        setText(numberText(value));
    }
    return (
        <input
            {...input}
            type="number"
            value={text}
            onChange={(event) => {
                const raw = event.target.value;
                setText(raw);
                if (raw.trim() === '') {
                    if (value !== null) onCommit(null);
                    return;
                }
                const next = meaning(raw);
                if (typeof next === 'number' && next !== value) onCommit(next);
            }}
            onBlur={() => {
                const next = text.trim() === '' ? emptyValue : Number(text);
                if (next !== null && (!Number.isFinite(next) || !valid(next))) {
                    setText(numberText(value));
                    return;
                }
                setText(numberText(next));
                if (next !== value) onCommit(next);
            }}
        />
    );
}

const listText = (items: string[]) => items.join(', ');

/** A comma-separated list. What is typed stays as typed until the field is left, and is split then. */
export function DraftListInput({
    value,
    onCommit,
    ...input
}: InputProps & { value: string[]; onCommit: (items: string[]) => void }) {
    const joined = listText(value);
    const [seen, setSeen] = useState(joined);
    const [text, setText] = useState(joined);
    if (seen !== joined) {
        setSeen(joined);
        setText(joined);
    }
    return (
        <input
            {...input}
            type="text"
            value={text}
            onChange={(event) => setText(event.target.value)}
            onBlur={() => {
                const items = text
                    .split(',')
                    .map((item) => item.trim())
                    .filter(Boolean);
                setText(listText(items));
                if (listText(items) !== joined) onCommit(items);
            }}
        />
    );
}
