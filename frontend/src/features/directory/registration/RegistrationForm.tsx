import { useEffect, useState, type FormEvent, type ReactNode, type RefObject } from 'react';
import { _n, __, sprintf } from '@/shared/i18n/wordpress';
import CopyText from '../fields/CopyText';
import { SelectField } from '@/shared/components/ui';
import { accountLanguagesFromSettings } from './accountLanguages';
import { announceChallenge } from './registrationChallenge';
import { listLabels, resolveExclusiveSelection } from '../fields/registrationFieldState';
import SchemaField from '../fields/SchemaField';
import VisibilityStatement from '../profile/VisibilityStatement';
import type { CompiledRegistrationSchema, FieldValue } from '../fields/schema';
import type { registrationFieldState } from '../fields/registrationFieldState';

interface Props {
    schema: CompiledRegistrationSchema;
    answers: Record<string, FieldValue>;
    state: ReturnType<typeof registrationFieldState>;
    onChange: (id: string, value: FieldValue) => void;
    formId: string;
    errors?: Record<string, string>;
    disabled?: boolean;
    preview?: boolean;
    feedback?: ReactNode;
    submit?: (event: FormEvent<HTMLFormElement>) => void;
    submitting?: boolean;
    guard?: string;
    onGuardChange?: (value: string) => void;
    /** The place for an anti-spam tool; rendered only on the public sign-up form, the one that is checked. */
    challengeRef?: RefObject<HTMLDivElement | null>;
    /** The sign-up language choice; rendered only where the caller owns it (the public sign-up form). */
    language?: string;
    onLanguageChange?: (value: string) => void;
    introduction?: ReactNode;
    submitLabel?: string;
    submittingLabel?: string;
}

function ChallengePlace({ place }: { place: RefObject<HTMLDivElement | null> }) {
    useEffect(() => announceChallenge(place.current, 'ready'), [place]);
    return <div ref={place} data-iarf-registration-challenge="" className="empty:hidden" />;
}

function FormSurface({
    preview,
    submit,
    children,
}: Pick<Props, 'preview' | 'submit'> & { children: ReactNode }) {
    return preview ? (
        <div className="space-y-10">{children}</div>
    ) : (
        <form onSubmit={submit} noValidate className="space-y-10">
            {children}
        </form>
    );
}

export default function RegistrationForm({
    schema,
    answers,
    state,
    onChange,
    formId,
    errors = {},
    disabled = false,
    preview = false,
    feedback,
    submit,
    submitting = false,
    guard = '',
    onGuardChange,
    challengeRef,
    language = 'en',
    onLanguageChange,
    introduction,
    submitLabel = __('Create account', 'iarf-network'),
    submittingLabel = __('Creating your account…', 'iarf-network'),
}: Props) {
    const [announcement, setAnnouncement] = useState('');
    const [notice, setNotice] = useState<{ fieldId: string; text: string } | null>(null);
    const languages = accountLanguagesFromSettings(window.IARF_Settings);
    const visibility = schema.field_visibility ?? {};
    const sections = schema.sections.filter((section) =>
        section.items.some((field) => state.visible.has(field.id)),
    );
    const SectionHeading = preview ? 'h3' : 'h2';
    return (
        <div
            className={
                preview ? 'space-y-8 p-4 sm:p-7' : 'mx-auto max-w-6xl px-5 py-12 sm:px-8 sm:py-20'
            }
        >
            <div
                className={
                    preview ? 'space-y-8' : 'grid items-start gap-10 lg:grid-cols-3 lg:gap-16'
                }
            >
                <header className={preview ? 'space-y-4' : 'space-y-6 lg:sticky lg:top-28'}>
                    {/* A gap, not margins: host theme heading rules override utility margins. */}
                    <div className="flex flex-col gap-4 *:m-0">
                        {preview ? (
                            <h2 className="text-3xl font-heading font-semibold leading-tight text-primary">
                                {schema.title}
                            </h2>
                        ) : (
                            <h1 className="text-4xl font-heading font-semibold leading-tight tracking-tight text-primary sm:text-5xl">
                                {schema.title}
                            </h1>
                        )}
                        {schema.description && (
                            <p className="whitespace-pre-line text-base leading-relaxed text-gray-700">
                                <CopyText text={schema.description} />
                            </p>
                        )}
                    </div>
                    {introduction}
                    <p className="text-sm leading-relaxed text-gray-600">
                        {__('Fields marked with * are required.', 'iarf-network')}
                    </p>
                    {Object.values(visibility).some((entry) => entry.can_change) && (
                        <p className="text-sm leading-relaxed text-gray-600">
                            {__(
                                'You can change who sees some of these answers later, on your profile.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {!preview && (
                        <nav
                            aria-label={__('Registration sections', 'iarf-network')}
                            className="hidden border-t border-gray-200 pt-6 lg:block"
                        >
                            {/* The "01" badges number the steps; the theme's list numbering must not add "1." */}
                            <ol className="m-0 list-none space-y-4 p-0">
                                {sections.map((section, index) => (
                                    <li key={section.id}>
                                        <a
                                            href={`#${formId}-section-${section.id}`}
                                            className="flex items-baseline gap-3 rounded text-sm text-gray-700 hover:text-primary focus:outline-2 focus:outline-primary"
                                        >
                                            <span
                                                aria-hidden="true"
                                                className="text-xs font-semibold text-gray-500"
                                            >
                                                {String(index + 1).padStart(2, '0')}
                                            </span>
                                            <span>{section.title}</span>
                                        </a>
                                    </li>
                                ))}
                            </ol>
                        </nav>
                    )}
                </header>
                <div className={preview ? 'min-w-0' : 'min-w-0 lg:col-span-2'}>
                    {feedback}
                    <p className="sr-only" role="status" aria-live="polite">
                        {announcement}
                    </p>
                    <FormSurface preview={preview} submit={submit}>
                        {!preview && (
                            <div hidden aria-hidden="true">
                                <label htmlFor={`${formId}-guard`}>
                                    {__('Leave this field empty', 'iarf-network')}
                                </label>
                                <input
                                    id={`${formId}-guard`}
                                    name="iarf_registration_guard"
                                    tabIndex={-1}
                                    autoComplete="off"
                                    value={guard}
                                    onChange={(event) => onGuardChange?.(event.target.value)}
                                />
                            </div>
                        )}
                        <fieldset
                            disabled={disabled}
                            className="m-0 min-w-0 space-y-10 border-0 p-0"
                        >
                            {sections.map((section, index) => (
                                <section
                                    key={section.id}
                                    id={`${formId}-section-${section.id}`}
                                    aria-labelledby={`${formId}-heading-${section.id}`}
                                    className={
                                        index === 0
                                            ? '@container scroll-mt-28 space-y-7'
                                            : '@container scroll-mt-28 space-y-7 border-t border-gray-200 pt-7'
                                    }
                                >
                                    <div className="flex items-baseline gap-4">
                                        <span
                                            aria-hidden="true"
                                            className="text-sm font-semibold text-primary"
                                        >
                                            {String(index + 1).padStart(2, '0')}
                                        </span>
                                        <SectionHeading
                                            id={`${formId}-heading-${section.id}`}
                                            className="text-2xl font-heading font-semibold tracking-tight text-gray-900"
                                        >
                                            {section.title}
                                        </SectionHeading>
                                    </div>
                                    {section.description && (
                                        <p className="whitespace-pre-line text-sm leading-relaxed text-gray-600">
                                            <CopyText text={section.description} />
                                        </p>
                                    )}
                                    <div className="grid min-w-0 gap-7 @xl:grid-cols-2">
                                        {section.items
                                            .filter((field) => state.visible.has(field.id))
                                            .map((field) => (
                                                <SchemaField
                                                    key={field.id}
                                                    field={field}
                                                    value={answers[field.id]}
                                                    required={state.required.has(field.id)}
                                                    error={
                                                        errors[field.id] ??
                                                        (answers[field.id] !== undefined
                                                            ? state.selectionErrors[field.id]
                                                            : undefined)
                                                    }
                                                    containerId={`${formId}-${field.id}`}
                                                    disabled={disabled}
                                                    preview={preview}
                                                    excludedChoices={
                                                        state.excludedChoices[field.id]
                                                    }
                                                    aside={
                                                        visibility[field.id] && (
                                                            <VisibilityStatement
                                                                level={visibility[field.id].level}
                                                                own
                                                            />
                                                        )
                                                    }
                                                    notice={
                                                        notice?.fieldId === field.id
                                                            ? notice.text
                                                            : undefined
                                                    }
                                                    onChange={(value) => {
                                                        const next = resolveExclusiveSelection(
                                                            field.selection,
                                                            answers[field.id],
                                                            value,
                                                        );
                                                        const label = (choice: string) =>
                                                            field.choices.find(
                                                                (entry) => entry.value === choice,
                                                            )?.label ?? choice;
                                                        const text = next.cleared
                                                            ? sprintf(
                                                                  /* translators: 1: the answers that were unticked, 2: the answer they cannot be combined with. */
                                                                  _n(
                                                                      "%1$s was unticked: it can't be chosen with %2$s.",
                                                                      "%1$s were unticked: they can't be chosen with %2$s.",
                                                                      next.removed.length,
                                                                      'iarf-network',
                                                                  ),
                                                                  listLabels(
                                                                      next.removed.map(label),
                                                                  ),
                                                                  listLabels(next.added.map(label)),
                                                              )
                                                            : '';
                                                        setAnnouncement(text);
                                                        setNotice(
                                                            text
                                                                ? { fieldId: field.id, text }
                                                                : null,
                                                        );
                                                        onChange(field.id, next.value);
                                                    }}
                                                />
                                            ))}
                                    </div>
                                </section>
                            ))}
                            {!preview && onLanguageChange && languages.length > 1 && (
                                <div className="min-w-0 space-y-2.5">
                                    <label
                                        htmlFor={`${formId}-language`}
                                        className="block text-base font-semibold text-gray-900"
                                    >
                                        {__('Language for emails and the site', 'iarf-network')}
                                    </label>
                                    <SelectField
                                        fieldSize="lg"
                                        id={`${formId}-language`}
                                        name="language"
                                        value={language}
                                        disabled={disabled}
                                        onChange={(event) => onLanguageChange(event.target.value)}
                                    >
                                        {languages.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </SelectField>
                                </div>
                            )}
                            {!preview && challengeRef && <ChallengePlace place={challengeRef} />}
                            {!preview && (
                                <div className="border-t border-gray-200 pt-8">
                                    <button
                                        type="submit"
                                        disabled={disabled}
                                        className="min-h-12 w-full rounded-xl bg-primary px-6 py-3 text-base font-semibold text-white disabled:cursor-not-allowed disabled:opacity-70"
                                    >
                                        {submitting ? submittingLabel : submitLabel}
                                    </button>
                                </div>
                            )}
                        </fieldset>
                    </FormSurface>
                    {preview && (
                        <p className="mt-8 rounded-lg bg-blue-50 p-4 text-sm leading-relaxed text-blue-900">
                            {__(
                                'Preview only. These answers are kept in this preview and no account is created.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}
