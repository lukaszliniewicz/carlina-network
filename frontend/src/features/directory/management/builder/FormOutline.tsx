import { useId, useRef, type Dispatch, type SetStateAction } from 'react';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import type { CatalogueField, ProfileManagementState } from '../../fields/catalogue';
import type { FormComposition } from '../../fields/schema';
import {
    copyProblem,
    eligible,
    itemDefinition,
    newId,
    textareaClass,
} from './registrationBuilderModel';
import { __, sprintf, _n } from '@/shared/i18n/wordpress';
interface Props {
    draft: FormComposition;
    setDraft: Dispatch<SetStateAction<FormComposition>>;
    management: ProfileManagementState;
    fields: CatalogueField[];
    selectedId: string;
    setSelectedId: (id: string) => void;
    busy: boolean;
    usedProfiles: Set<string>;
    usedControls: Set<string>;
    usedConsents: Set<string>;
    itemCount: number;
    moveItem: (sectionId: string, index: number, direction: -1 | 1) => void;
    addItem: (sectionId: string, value: string) => void;
}
export default function FormOutline({
    draft,
    setDraft,
    management,
    fields,
    selectedId,
    setSelectedId,
    busy,
    usedProfiles,
    usedControls,
    usedConsents,
    itemCount,
    moveItem,
    addItem,
}: Props) {
    // Profile fields that a control on this form already fills cannot be asked again.
    const filledByControls = new Set(
        [...usedControls].flatMap(
            (key) => management.integrations.controls[key]?.profile_outputs ?? [],
        ),
    );
    const focusSectionRef = useRef('');
    const removeSection = async (sectionIndex: number) => {
        const section = draft.sections[sectionIndex];
        const target = draft.sections[sectionIndex === 0 ? 1 : sectionIndex - 1];
        if (!section || !target) return;
        if (
            section.items.length &&
            !(await confirmDialog({
                title: sprintf(
                    __('Remove “%s”?', 'iarf-network'),
                    section.title || sprintf(__('Section %s', 'iarf-network'), sectionIndex + 1),
                ),
                message: sprintf(
                    /* translators: %1$s is the number of fields, %2$s is the name of the section they move to. */
                    _n(
                        'Its field moves to “%2$s”. Nothing is deleted from member profiles.',
                        'Its %1$s fields move to “%2$s”. Nothing is deleted from member profiles.',
                        section.items.length,
                        'iarf-network',
                    ),
                    section.items.length,
                    target.title || __('the neighbouring section', 'iarf-network'),
                ),
                confirmLabel: __('Remove section', 'iarf-network'),
            }))
        )
            return;
        setDraft((current) => ({
            ...current,
            sections: current.sections
                .map((item) =>
                    item.id === target.id
                        ? {
                              ...item,
                              items:
                                  sectionIndex === 0
                                      ? [...section.items, ...item.items]
                                      : [...item.items, ...section.items],
                          }
                        : item,
                )
                .filter((item) => item.id !== section.id),
        }));
    };
    const outlineId = useId();
    const formProblems = {
        title: draft.title.trim()
            ? copyProblem(draft.title, 200, 'literal')
            : __('Enter a form title.', 'iarf-network'),
        description: copyProblem(draft.description, 2000),
    };
    const sectionProblems = (section: FormComposition['sections'][number]) => ({
        title: section.title.trim()
            ? copyProblem(section.title, 200, 'literal')
            : __('Enter a section title.', 'iarf-network'),
        description: copyProblem(section.description, 2000),
    });
    /** Marks a field invalid and points it at the problem line rendered with the same id. */
    const problemProps = (id: string, problem: string) => ({
        'aria-invalid': !!problem,
        'aria-describedby': problem ? id : undefined,
    });
    return (
        <>
            <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-4">
                <label className="block text-sm font-semibold text-gray-800">
                    {__('Form title', 'iarf-network')}
                    <TextField
                        value={draft.title}
                        disabled={busy}
                        maxLength={200}
                        {...problemProps(`${outlineId}-title`, formProblems.title)}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                title: event.target.value,
                            }))
                        }
                    />
                </label>
                {formProblems.title && (
                    <p id={`${outlineId}-title`} className="text-xs text-red-700">
                        {formProblems.title}
                    </p>
                )}
                <label className="block text-sm font-semibold text-gray-800">
                    {__('Introduction', 'iarf-network')}
                    <textarea
                        aria-label={__('Introduction', 'iarf-network')}
                        value={draft.description}
                        disabled={busy}
                        maxLength={2000}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                description: event.target.value,
                            }))
                        }
                        {...problemProps(`${outlineId}-description`, formProblems.description)}
                        className={textareaClass}
                        rows={3}
                    />
                </label>
                {formProblems.description && (
                    <p id={`${outlineId}-description`} className="text-xs text-red-700">
                        {formProblems.description}
                    </p>
                )}
            </section>
            {draft.sections.map((section, sectionIndex) => (
                <section
                    key={section.id}
                    className="space-y-3 rounded-xl border border-gray-200 bg-white p-4"
                    aria-label={sprintf(__('Form section %1$s', 'iarf-network'), sectionIndex + 1)}
                >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="min-w-0">
                            <p className="m-0 text-xs font-medium text-gray-500">
                                {sprintf(__('Section %1$s', 'iarf-network'), sectionIndex + 1)}
                            </p>
                            <Heading
                                as="h3"
                                size="body"
                                weight="bold"
                                className="m-0 break-words text-gray-900"
                            >
                                {section.title || __('Untitled section', 'iarf-network')}
                            </Heading>
                        </div>
                        <div className="flex gap-1">
                            {([-1, 1] as const).map((direction) => (
                                <Button
                                    key={direction}
                                    size="xs"
                                    disabled={
                                        busy ||
                                        sectionIndex + direction < 0 ||
                                        sectionIndex + direction >= draft.sections.length
                                    }
                                    aria-label={
                                        direction < 0
                                            ? sprintf(
                                                  __('Move section %s up', 'iarf-network'),
                                                  sectionIndex + 1,
                                              )
                                            : sprintf(
                                                  __('Move section %s down', 'iarf-network'),
                                                  sectionIndex + 1,
                                              )
                                    }
                                    onClick={() =>
                                        setDraft((current) => {
                                            const sections = [...current.sections];
                                            [
                                                sections[sectionIndex],
                                                sections[sectionIndex + direction],
                                            ] = [
                                                sections[sectionIndex + direction],
                                                sections[sectionIndex],
                                            ];
                                            return { ...current, sections };
                                        })
                                    }
                                >
                                    {direction < 0 ? '↑' : '↓'}
                                </Button>
                            ))}
                            <Button
                                size="xs"
                                disabled={busy || draft.sections.length === 1}
                                aria-label={sprintf(
                                    __('Remove section %1$s', 'iarf-network'),
                                    sectionIndex + 1,
                                )}
                                onClick={() => removeSection(sectionIndex)}
                            >
                                {__('Remove section', 'iarf-network')}
                            </Button>
                        </div>
                    </div>
                    <label className="block text-xs font-medium text-gray-600">
                        {__('Section title', 'iarf-network')}
                        <TextField
                            ref={(node: HTMLInputElement | null) => {
                                if (node && focusSectionRef.current === section.id) {
                                    focusSectionRef.current = '';
                                    node.focus();
                                    node.select();
                                }
                            }}
                            value={section.title}
                            disabled={busy}
                            maxLength={200}
                            {...problemProps(
                                `${outlineId}-${section.id}-title`,
                                sectionProblems(section).title,
                            )}
                            onChange={(event) =>
                                setDraft((current) => ({
                                    ...current,
                                    sections: current.sections.map((item) =>
                                        item.id === section.id
                                            ? { ...item, title: event.target.value }
                                            : item,
                                    ),
                                }))
                            }
                        />
                    </label>
                    <label className="block text-xs font-medium text-gray-600">
                        {__('Help text', 'iarf-network')}
                        <textarea
                            aria-label={sprintf(
                                __('Help text for section %1$s', 'iarf-network'),
                                sectionIndex + 1,
                            )}
                            value={section.description}
                            disabled={busy}
                            maxLength={2000}
                            rows={2}
                            onChange={(event) =>
                                setDraft((current) => ({
                                    ...current,
                                    sections: current.sections.map((item) =>
                                        item.id === section.id
                                            ? { ...item, description: event.target.value }
                                            : item,
                                    ),
                                }))
                            }
                            {...problemProps(
                                `${outlineId}-${section.id}-description`,
                                sectionProblems(section).description,
                            )}
                            className={textareaClass}
                        />
                    </label>
                    {Object.entries(sectionProblems(section))
                        .filter(([, problem]) => problem)
                        .map(([part, problem]) => (
                            <p
                                key={part}
                                id={`${outlineId}-${section.id}-${part}`}
                                className="text-xs text-red-700"
                            >
                                {problem}
                            </p>
                        ))}
                    <ol className="m-0 list-none space-y-2 p-0">
                        {section.items.map((item, index) => {
                            const definition = itemDefinition(item, management);
                            return (
                                <li
                                    key={item.id}
                                    className={`flex items-center gap-2 rounded-lg border p-2 ${selectedId === item.id ? 'border-primary bg-blue-50' : 'border-gray-200'}`}
                                >
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => setSelectedId(item.id)}
                                        aria-pressed={selectedId === item.id}
                                        className="min-w-0 flex-1 text-left"
                                    >
                                        <span className="block text-sm font-medium text-gray-900">
                                            {definition?.label ||
                                                __('Unavailable field', 'iarf-network')}
                                        </span>
                                        <span className="block text-xs text-gray-600">
                                            {item.kind === 'account'
                                                ? __('Account input', 'iarf-network')
                                                : item.kind === 'consent'
                                                  ? item.required
                                                      ? __(
                                                            'Required on registration',
                                                            'iarf-network',
                                                        )
                                                      : __('Optional consent', 'iarf-network')
                                                  : definition?.native_required
                                                    ? __(
                                                          'Required on profiles and registration',
                                                          'iarf-network',
                                                      )
                                                    : 'required' in item && item.required
                                                      ? __(
                                                            'Required on registration',
                                                            'iarf-network',
                                                        )
                                                      : __('Optional', 'iarf-network')}
                                        </span>
                                    </button>
                                    {([-1, 1] as const).map((direction) => (
                                        <Button
                                            key={direction}
                                            size="xs"
                                            aria-label={
                                                direction < 0
                                                    ? sprintf(
                                                          __('Move %s up', 'iarf-network'),
                                                          definition?.label ||
                                                              __('field', 'iarf-network'),
                                                      )
                                                    : sprintf(
                                                          __('Move %s down', 'iarf-network'),
                                                          definition?.label ||
                                                              __('field', 'iarf-network'),
                                                      )
                                            }
                                            disabled={
                                                busy ||
                                                index + direction < 0 ||
                                                index + direction >= section.items.length
                                            }
                                            onClick={() => moveItem(section.id, index, direction)}
                                        >
                                            {direction < 0 ? '↑' : '↓'}
                                        </Button>
                                    ))}
                                </li>
                            );
                        })}
                    </ol>
                    <select
                        aria-label={sprintf(
                            __('Add field to section %1$s', 'iarf-network'),
                            sectionIndex + 1,
                        )}
                        value=""
                        disabled={busy || itemCount >= 128}
                        onChange={(event) => addItem(section.id, event.target.value)}
                        className={textareaClass}
                    >
                        <option value="">
                            {__('Add a field or integration…', 'iarf-network')}
                        </option>
                        <optgroup label={__('Profile fields', 'iarf-network')}>
                            {fields
                                .filter(
                                    (field) =>
                                        eligible(field) &&
                                        !usedProfiles.has(field.field_key) &&
                                        !filledByControls.has(field.field_key),
                                )
                                .map((field) => (
                                    <option
                                        key={field.field_key}
                                        value={`profile:${field.field_key}`}
                                    >
                                        {field.name}
                                    </option>
                                ))}
                        </optgroup>
                        <optgroup label={__('Form controls', 'iarf-network')}>
                            {Object.entries(management.integrations.controls)
                                .filter(([key]) => !usedControls.has(key))
                                .map(([key, integration]) => (
                                    <option key={key} value={`control:${key}`}>
                                        {integration.label}
                                    </option>
                                ))}
                        </optgroup>
                        <optgroup label={__('Consent integrations', 'iarf-network')}>
                            {Object.entries(management.integrations.consents)
                                .filter(([key]) => !usedConsents.has(key))
                                .map(([key, integration]) => (
                                    <option key={key} value={`consent:${key}`}>
                                        {integration.label}
                                    </option>
                                ))}
                        </optgroup>
                    </select>
                </section>
            ))}
            <Button
                disabled={busy || draft.sections.length >= 20}
                onClick={() => {
                    const id = newId('section');
                    focusSectionRef.current = id;
                    setDraft((current) => ({
                        ...current,
                        sections: [
                            ...current.sections,
                            { id, title: 'New section', description: '', items: [] },
                        ],
                    }));
                }}
            >
                {__('Add section', 'iarf-network')}
            </Button>
        </>
    );
}
