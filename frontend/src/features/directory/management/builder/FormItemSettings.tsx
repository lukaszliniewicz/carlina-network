import { useEffect, useId, useRef, type Dispatch, type SetStateAction } from 'react';
import { Button, TextField } from '@/shared/components/ui';
import type { ProfileManagementState } from '../../fields/catalogue';
import type {
    CompiledField,
    CompositionItem,
    FormComposition,
    ItemPresentation,
} from '../../fields/schema';
import ConditionEditor from '../ConditionEditor';
import SelectionRulesEditor from '../rules/SelectionRulesEditor';
import ChoicePresentationEditor from './ChoicePresentationEditor';
import {
    LINK_HINT,
    MAX_PRESENTED_CHOICES,
    copyProblem,
    itemDefinition,
    textareaClass,
    tidyPresentation,
} from './registrationBuilderModel';
import { __, sprintf } from '@/shared/i18n/wordpress';
interface Props {
    selected: CompositionItem;
    selectedDefinition: CompiledField | null;
    definitions: CompiledField[];
    management: ProfileManagementState;
    busy: boolean;
    updateItem: (id: string, update: (item: CompositionItem) => CompositionItem) => void;
    draft: FormComposition;
    setDraft: Dispatch<SetStateAction<FormComposition>>;
    setSelectedId: (id: string) => void;
}
export default function FormItemSettings({
    selected,
    selectedDefinition,
    definitions,
    management,
    busy,
    updateItem,
    draft,
    setDraft,
    setSelectedId,
}: Props) {
    const updateCopy = (key: 'label' | 'help', value: string) =>
        updateItem(selected.id, (item) => ({ ...item, [key]: value }));
    const resetCopy = (key: 'label' | 'help') =>
        updateItem(selected.id, (item) => {
            const next = { ...item };
            delete next[key];
            return next;
        });
    // The field's own label, for the reset button: the same item without its override.
    const ownLabel = (() => {
        const { label: _override, ...rest } = selected;
        return itemDefinition(rest as CompositionItem, management)?.label;
    })();
    const label = selected.label ?? selectedDefinition?.label ?? '';
    const help = selected.help ?? selectedDefinition?.help ?? '';
    const copyId = useId();
    // A profile or a control has conditions and a selection. A consent carries only its required flag.
    const conditionItem =
        selected.kind === 'profile' || selected.kind === 'control' ? selected : null;
    const labelProblem = label.trim()
        ? copyProblem(label, 200, 'literal')
        : __('Enter a label.', 'iarf-network');
    // The server checks links only in help this form overrides; a field's own help shows as written.
    const helpProblem = copyProblem(
        help,
        2000,
        selected.help === undefined ? 'literal' : 'allowed',
    );
    const isChoice =
        !!selectedDefinition &&
        ['single_choice', 'multi_choice'].includes(selectedDefinition.value_kind) &&
        selectedDefinition.choices.length > 0 &&
        selectedDefinition.choices.length <= MAX_PRESENTED_CHOICES;
    const catalogueWidth =
        selected.kind === 'profile'
            ? management.catalogue.fields[selected.field_key]?.policy.presentation?.width
            : undefined;
    const presentation: ItemPresentation = {
        width: catalogueWidth ?? 'full',
        ...('presentation' in selected ? selected.presentation : undefined),
    };
    const setPresentation = (next: ItemPresentation) =>
        updateItem(selected.id, (item) =>
            item.kind === 'profile' || item.kind === 'control'
                ? { ...item, presentation: tidyPresentation(next) }
                : item,
        );

    // Bring the panel into view when another item is chosen in a long outline.
    const panelRef = useRef<HTMLElement>(null);
    const shownRef = useRef(selected.id);
    useEffect(() => {
        if (shownRef.current === selected.id) return;
        shownRef.current = selected.id;
        panelRef.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        panelRef.current?.focus({ preventScroll: true });
    }, [selected.id]);

    return (
        <section
            ref={panelRef}
            tabIndex={-1}
            aria-label={__('Selected field settings', 'iarf-network')}
            className="space-y-4 rounded-xl border border-blue-200 bg-white p-4 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
        >
            <p className="font-semibold text-gray-900">
                {sprintf(
                    __('Field settings: %s', 'iarf-network'),
                    selectedDefinition?.label || __('Unavailable field', 'iarf-network'),
                )}
            </p>
            <div className="space-y-1">
                <label className="block text-sm font-medium text-gray-700">
                    {__('Label', 'iarf-network')}
                    <TextField
                        value={label}
                        disabled={busy}
                        maxLength={200}
                        aria-invalid={!!labelProblem}
                        aria-describedby={labelProblem ? `${copyId}-label` : undefined}
                        onChange={(event) => updateCopy('label', event.target.value)}
                    />
                </label>
                {labelProblem && (
                    <p id={`${copyId}-label`} className="text-xs text-red-700">
                        {labelProblem}
                    </p>
                )}
                {selected.label !== undefined && ownLabel && ownLabel !== label && (
                    <Button size="xs" disabled={busy} onClick={() => resetCopy('label')}>
                        {sprintf(__("Use the field's own label (%1$s)", 'iarf-network'), ownLabel)}
                    </Button>
                )}
            </div>
            <div className="space-y-1">
                <label className="block text-sm font-medium text-gray-700">
                    {__('Help text', 'iarf-network')}
                    <textarea
                        aria-label={__('Help text for this field', 'iarf-network')}
                        value={help}
                        disabled={busy}
                        rows={3}
                        maxLength={2000}
                        aria-invalid={!!helpProblem}
                        aria-describedby={helpProblem ? `${copyId}-help` : undefined}
                        onChange={(event) => updateCopy('help', event.target.value)}
                        className={textareaClass}
                    />
                </label>
                {helpProblem && (
                    <p id={`${copyId}-help`} className="text-xs text-red-700">
                        {helpProblem}
                    </p>
                )}
                <p className="text-xs leading-relaxed text-gray-600">{LINK_HINT}</p>
                {selected.help !== undefined && (
                    <Button size="xs" disabled={busy} onClick={() => resetCopy('help')}>
                        {__("Use the field's own help text", 'iarf-network')}
                    </Button>
                )}
            </div>
            {('required' in selected || selected.kind === 'consent') && (
                <label className="flex items-center gap-2 text-sm text-gray-800">
                    <input
                        type="checkbox"
                        checked={selected.required || !!selectedDefinition?.native_required}
                        disabled={busy || !!selectedDefinition?.native_required}
                        onChange={(event) =>
                            updateItem(selected.id, (item) =>
                                item.kind === 'consent' || 'required' in item
                                    ? { ...item, required: event.target.checked }
                                    : item,
                            )
                        }
                    />
                    {__('Required on registration', 'iarf-network')}
                </label>
            )}
            {selectedDefinition?.native_required && (
                <p className="text-sm text-gray-600">
                    {__(
                        'This field is also required on profiles. It must stay visible on registration.',
                        'iarf-network',
                    )}
                </p>
            )}
            {selected.kind === 'consent' && (
                <p className="text-sm text-gray-600">
                    {selected.required
                        ? __(
                              'Consent is required and starts unchecked: a person must tick it to register.',
                              'iarf-network',
                          )
                        : __('Consent is optional and starts unchecked.', 'iarf-network')}
                </p>
            )}
            {selected.kind === 'profile' &&
                selectedDefinition &&
                ['text', 'single_choice', 'multi_choice'].includes(
                    selectedDefinition.value_kind,
                ) && (
                    <label className="block text-sm font-medium text-gray-700">
                        {__('Choice list', 'iarf-network')}
                        <select
                            aria-label={__('Field choice list', 'iarf-network')}
                            value={selected.choice_source || ''}
                            disabled={busy}
                            onChange={(event) =>
                                updateItem(selected.id, (item) => {
                                    if (item.kind !== 'profile') return item;
                                    const next = { ...item };
                                    if (event.target.value) next.choice_source = event.target.value;
                                    else {
                                        delete next.choice_source;
                                        delete next.widget;
                                    }
                                    return next;
                                })
                            }
                            className={textareaClass}
                        >
                            <option value="">{__('Native field choices', 'iarf-network')}</option>
                            {Object.keys(management.integrations.choice_sources).map((key) => (
                                <option key={key} value={key}>
                                    {key.replace(/^preset\./, '').replaceAll('.', ' ')}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
            {conditionItem && !selectedDefinition?.native_required && (
                <>
                    <fieldset aria-label={__('Show this field when', 'iarf-network')}>
                        <legend className="mb-2 text-sm font-medium text-gray-800">
                            {__('Show this field when', 'iarf-network')}
                        </legend>
                        <ConditionEditor
                            condition={conditionItem.when}
                            sources={definitions.filter(
                                (item) => item.id !== selected.id && item.kind !== 'account',
                            )}
                            disabled={busy}
                            onChange={(condition) =>
                                updateItem(selected.id, (item) => {
                                    if (item.kind !== 'profile' && item.kind !== 'control')
                                        return item;
                                    const next = { ...item };
                                    if (condition) next.when = condition;
                                    else delete next.when;
                                    return next;
                                })
                            }
                        />
                    </fieldset>
                    <fieldset aria-label={__('Require an answer when', 'iarf-network')}>
                        <legend className="mb-2 text-sm font-medium text-gray-800">
                            {__('Require an answer when', 'iarf-network')}
                        </legend>
                        <ConditionEditor
                            condition={conditionItem.required_when}
                            sources={definitions.filter(
                                (item) => item.id !== selected.id && item.kind !== 'account',
                            )}
                            disabled={busy}
                            onChange={(condition) =>
                                updateItem(selected.id, (item) => {
                                    if (item.kind !== 'profile' && item.kind !== 'control')
                                        return item;
                                    const next = { ...item };
                                    if (condition) next.required_when = condition;
                                    else delete next.required_when;
                                    return next;
                                })
                            }
                        />
                    </fieldset>
                </>
            )}
            {conditionItem && selectedDefinition && (
                <>
                    <label className="block space-y-2 text-sm font-medium text-gray-700">
                        {__('Field width', 'iarf-network')}
                        <select
                            aria-label={__('Registration field width', 'iarf-network')}
                            className={textareaClass}
                            disabled={busy}
                            value={presentation.width}
                            onChange={(event) =>
                                setPresentation({
                                    ...presentation,
                                    width: event.target.value as 'full' | 'half',
                                })
                            }
                        >
                            <option value="full">{__('Full width', 'iarf-network')}</option>
                            <option value="half">
                                {__('Half width on desktop', 'iarf-network')}
                            </option>
                        </select>
                    </label>
                    {isChoice && (
                        <ChoicePresentationEditor
                            field={selectedDefinition}
                            presentation={presentation}
                            disabled={busy}
                            onChange={setPresentation}
                        />
                    )}
                    <SelectionRulesEditor
                        field={selectedDefinition}
                        rules={conditionItem.selection}
                        sources={definitions.filter(
                            (item) => item.id !== selected.id && item.kind !== 'account',
                        )}
                        disabled={busy}
                        onChange={(selection) =>
                            updateItem(selected.id, (item) =>
                                item.kind === 'profile' || item.kind === 'control'
                                    ? { ...item, selection }
                                    : item,
                            )
                        }
                    />
                </>
            )}
            <label className="block text-sm font-medium text-gray-700">
                {__('Move to section', 'iarf-network')}
                <select
                    value={
                        draft.sections.find((section) =>
                            section.items.some((item) => item.id === selected.id),
                        )?.id
                    }
                    disabled={busy}
                    onChange={(event) =>
                        setDraft((current) => ({
                            ...current,
                            sections: current.sections.map((section) => {
                                const items = section.items.filter(
                                    (item) => item.id !== selected.id,
                                );
                                return {
                                    ...section,
                                    items:
                                        section.id === event.target.value
                                            ? [...items, selected]
                                            : items,
                                };
                            }),
                        }))
                    }
                    className={textareaClass}
                >
                    {draft.sections.map((section, index) => (
                        <option key={section.id} value={section.id}>
                            {section.title ||
                                sprintf(__('Section %1$s', 'iarf-network'), index + 1)}
                        </option>
                    ))}
                </select>
            </label>
            <Button
                size="sm"
                variant="danger"
                disabled={
                    busy || selected.kind === 'account' || !!selectedDefinition?.native_required
                }
                onClick={() => {
                    setDraft((current) => ({
                        ...current,
                        sections: current.sections.map((section) => ({
                            ...section,
                            items: section.items.filter((item) => item.id !== selected.id),
                        })),
                    }));
                    setSelectedId('');
                }}
            >
                {__('Remove from registration', 'iarf-network')}
            </Button>
        </section>
    );
}
