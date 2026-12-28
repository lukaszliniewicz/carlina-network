import { __ } from '@/shared/i18n/wordpress';
import { groupChoices, type PlacedChoice } from '../choiceGroups';
import CopyText from '../CopyText';
import type { FieldControlProps } from './controlTypes';

/**
 * Choices as tiles, chips or plain checkboxes. Optional groups become nested fieldsets with
 * their own legend. A choice description sits outside the label, so it does not become part
 * of the checkbox's name; the label's overlay keeps the whole tile clickable, and links in the
 * description sit above that overlay.
 */
export default function ChoiceTiles({
    field,
    value,
    onChange,
    input,
    label,
    help,
    choices,
    unavailable,
    excluded,
}: FieldControlProps) {
    const multiple = field.value_kind === 'multi_choice';
    const selected = Array.isArray(value) ? value : typeof value === 'string' ? [value] : [];
    const compact = field.widget === 'chips';
    const plain = field.widget === 'checkboxes';
    const blocks = groupChoices(
        choices,
        field.presentation?.choice_groups,
        field.presentation?.choice_descriptions,
    );
    const titled = blocks.some((block) => block.title);
    const layout = compact
        ? 'flex flex-wrap gap-2'
        : plain
          ? 'space-y-3'
          : 'grid gap-3 @lg:grid-cols-2';

    const tile = (choice: PlacedChoice) => {
        const id = `${input.id}-${choice.index}`;
        const checked = selected.includes(choice.value);
        const blocked = unavailable.includes(choice.value) && !checked;
        const reason = blocked && excluded.includes(choice.value);
        const notes = [choice.description && `${id}-description`, reason && `${id}-reason`]
            .filter(Boolean)
            .join(' ');
        const frame = plain
            ? 'flex items-start gap-3 text-base text-gray-800'
            : `${compact ? 'rounded-full px-4 py-2.5' : 'min-h-16 rounded-xl p-4'} flex items-start gap-3 border text-base transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary has-[:focus-visible]:ring-offset-2 ${checked ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 bg-white text-gray-800 hover:border-gray-400'}`;
        return (
            <div key={choice.value} className={`relative ${frame} ${blocked ? 'opacity-60' : ''}`}>
                <input
                    id={id}
                    name={input.name}
                    type={multiple ? 'checkbox' : 'radio'}
                    value={choice.value}
                    checked={checked}
                    disabled={blocked || input.disabled}
                    aria-describedby={notes || undefined}
                    onChange={() =>
                        onChange(
                            multiple
                                ? checked
                                    ? selected.filter((item) => item !== choice.value)
                                    : [...selected, choice.value]
                                : choice.value,
                        )
                    }
                    className="relative z-10 mt-1 h-4 w-4 shrink-0 accent-primary"
                />
                <div className="min-w-0 space-y-1">
                    <label
                        htmlFor={id}
                        className={`block break-words font-medium after:absolute after:inset-0 after:content-[''] ${blocked ? 'cursor-not-allowed' : 'cursor-pointer'}`}
                    >
                        {choice.label}
                    </label>
                    {choice.description && (
                        <p
                            id={`${id}-description`}
                            className="whitespace-pre-line text-sm font-normal leading-relaxed text-gray-600"
                        >
                            <CopyText text={choice.description} />
                        </p>
                    )}
                    {reason && (
                        <p id={`${id}-reason`} className="text-sm font-normal text-gray-600">
                            {__('Not available with your other answers.', 'iarf-network')}
                        </p>
                    )}
                </div>
            </div>
        );
    };

    return (
        <fieldset
            disabled={input.disabled}
            aria-describedby={input['aria-describedby']}
            aria-invalid={input['aria-invalid']}
            // A radiogroup must own its radios directly, so titled groups keep the plain group role.
            role={multiple || titled ? undefined : 'radiogroup'}
            aria-required={multiple || titled ? undefined : input.required}
            className="min-w-0 space-y-3"
        >
            <legend className="mb-1 text-base font-semibold text-gray-900">{label}</legend>
            {help}
            {/* Tiles follow the space they get, so the builder's narrow preview is faithful. */}
            {/* A flex gap, not margins: theme fieldset resets would swallow the spacing. */}
            <div className={titled ? '@container flex flex-col gap-6 pt-2' : '@container pt-2'}>
                {blocks.map((block, position) =>
                    block.title ? (
                        <fieldset
                            key={block.choices[0].value}
                            aria-describedby={
                                block.description
                                    ? `${input.id}-group-${position}-description`
                                    : undefined
                            }
                            className="min-w-0 space-y-3"
                        >
                            {/* A step below the question's own legend, so groups read as parts of it. */}
                            <legend className="text-sm font-semibold text-gray-800">
                                {block.title}
                            </legend>
                            {block.description && (
                                <p
                                    id={`${input.id}-group-${position}-description`}
                                    className="whitespace-pre-line text-sm leading-relaxed text-gray-600"
                                >
                                    <CopyText text={block.description} />
                                </p>
                            )}
                            <div className={layout}>{block.choices.map(tile)}</div>
                        </fieldset>
                    ) : (
                        <div key={block.choices[0].value} className={layout}>
                            {block.choices.map(tile)}
                        </div>
                    ),
                )}
            </div>
        </fieldset>
    );
}
