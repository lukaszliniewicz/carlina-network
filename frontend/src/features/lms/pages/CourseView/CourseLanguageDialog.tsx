import Heading from '@/shared/components/ui/Heading';
import React, { useEffect, useState } from 'react';
import Icon from '@/shared/components/Icon';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import '../../components/courseDialogs.css';
import useModalDialog from '@/shared/components/ui/useModalDialog';

export interface CourseLanguageChoice {
    code: string;
    name: string;
    summary: string;
    source: boolean;
    updatePending: boolean;
}

const LANGUAGE_LOADING_TOAST = 'course-language-loading';

/**
 * While the course loads in another language the previous one stays on screen. A load that
 * takes more than a moment says so in a notice, which leaves the page where it is.
 */
export function CourseLanguageLoading({ language }: { language: string }) {
    useEffect(() => {
        const timer = window.setTimeout(() => {
            toast.show({
                id: LANGUAGE_LOADING_TOAST,
                kind: 'info',
                title: __('Changing language', 'iarf-network'),
                message: sprintf(
                    /* translators: %s: the name of the language the course is loading in. */
                    __('Loading the course in %s…', 'iarf-network'),
                    language,
                ),
                duration: null,
            });
        }, 600);
        return () => {
            window.clearTimeout(timer);
            toast.dismiss(LANGUAGE_LOADING_TOAST);
        };
    }, [language]);
    return null;
}

/** The course could not be loaded (other than "not found"): say so and offer to try again. */
export function CourseLanguageFailure({
    language,
    onRetry,
    busy = false,
}: {
    /** The language asked for in the address, if any. */
    language: string | null;
    onRetry: () => void;
    /** The read is being tried again. */
    busy?: boolean;
}) {
    return (
        <div role="alert" className="course-load-failure">
            <Heading as="h1" size="section">
                {language
                    ? sprintf(
                          /* translators: %s: the name of the language the course was asked for in. */
                          __('Could not load this course in %s', 'iarf-network'),
                          language,
                      )
                    : __('Could not load this course', 'iarf-network')}
            </Heading>
            <p>{__('Please check your connection and try again.', 'iarf-network')}</p>
            <button
                type="button"
                onClick={onRetry}
                disabled={busy}
                aria-busy={busy || undefined}
                className="course-load-failure-retry"
            >
                <Icon name="rotate-right" className={busy ? 'animate-spin' : undefined} />
                <span>{__('Try again', 'iarf-network')}</span>
            </button>
        </div>
    );
}

interface CourseLanguageDialogProps {
    choices: CourseLanguageChoice[];
    currentLanguage: string;
    onChoose: (language: string) => void;
    onClose: () => void;
}

function CourseLanguageDialog({
    choices,
    currentLanguage,
    onChoose,
    onClose,
}: CourseLanguageDialogProps) {
    const [selectedLanguage, setSelectedLanguage] = useState(currentLanguage);
    const selectedChoice = choices.find((choice) => choice.code === selectedLanguage) || choices[0];

    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] flex items-center justify-center bg-slate-950/45 p-4 backdrop-blur-[2px]"
            >
                <form
                    {...dialog.frame}
                    aria-labelledby="course-language-dialog-title"
                    aria-describedby="course-language-dialog-description"
                    className="course-dialog flex max-h-[calc(100dvh-2rem)] w-full max-w-xl flex-col overflow-hidden rounded-2xl border shadow-2xl"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (selectedChoice) onChoose(selectedChoice.code);
                    }}
                >
                    <header className="flex items-start gap-3 border-b border-gray-200 px-5 py-4 sm:px-6">
                        <span className="flex h-10 w-10 flex-none items-center justify-center rounded-xl bg-blue-50 text-primary">
                            <Icon name="globe" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <Heading
                                as="h2"
                                size="card"
                                weight="bold"
                                id="course-language-dialog-title"
                                className="text-lg font-bold text-gray-900"
                            >
                                {__('Course language', 'iarf-network')}
                            </Heading>
                            <p
                                id="course-language-dialog-description"
                                className="mt-1 text-sm leading-5 text-gray-600"
                            >
                                {__(
                                    'Choose the language you’d like to use for this course.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            className="course-dialog-close h-10 w-10 flex-none rounded-lg text-gray-500"
                            aria-label={__('Close course language dialog', 'iarf-network')}
                        >
                            <Icon name="xmark" />
                        </button>
                    </header>

                    <div className="min-h-0 flex-1 overflow-y-auto px-5 py-5 sm:px-6">
                        <div className="course-dialog-note mb-5 rounded-xl border px-4 py-3 text-sm leading-6">
                            {__(
                                'This sets the default for translated text, spoken audio, and subtitles. Documents use this preference when available, but each document can still be picked independently in its own language. Inside each session, you can still combine any available spoken language and subtitles independently.',
                                'iarf-network',
                            )}
                        </div>

                        <fieldset>
                            <legend className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">
                                {__('Available languages', 'iarf-network')}
                            </legend>
                            <div className="space-y-2">
                                {choices.map((choice) => {
                                    const checked = choice.code === selectedLanguage;
                                    return (
                                        <label
                                            key={choice.code}
                                            className={`course-dialog-choice flex cursor-pointer items-start gap-3 rounded-xl border px-4 py-3 transition-colors ${checked ? 'is-selected' : ''}`}
                                        >
                                            <input
                                                data-autofocus={
                                                    choice.code === currentLanguage ? '' : undefined
                                                }
                                                type="radio"
                                                name="course-language"
                                                value={choice.code}
                                                checked={checked}
                                                onChange={() => setSelectedLanguage(choice.code)}
                                                className="course-dialog-radio"
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-gray-900">
                                                    {choice.name}
                                                    {choice.source && (
                                                        <span className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-gray-600">
                                                            {__('Original', 'iarf-network')}
                                                        </span>
                                                    )}
                                                    {choice.updatePending && (
                                                        <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-amber-800">
                                                            {__(
                                                                'Update in progress',
                                                                'iarf-network',
                                                            )}
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="mt-0.5 block text-xs leading-5 text-gray-500">
                                                    {choice.summary}
                                                </span>
                                            </span>
                                        </label>
                                    );
                                })}
                            </div>
                        </fieldset>

                        <p className="mt-4 text-xs leading-5 text-gray-500">
                            {__(
                                'Sessions that are not translated yet remain in the original language and are labelled clearly.',
                                'iarf-network',
                            )}
                        </p>
                    </div>

                    <footer className="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4 sm:px-6">
                        <button
                            type="button"
                            onClick={onClose}
                            className="course-dialog-button rounded-lg px-4 py-2 text-sm font-bold"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="submit"
                            className="course-dialog-primary rounded-lg px-4 py-2 text-sm font-bold transition-colors"
                        >
                            {selectedChoice
                                ? sprintf(
                                      /* translators: %s: name of a language. */
                                      __('Use %s', 'iarf-network'),
                                      selectedChoice.name,
                                  )
                                : __('Use selected language', 'iarf-network')}
                        </button>
                    </footer>
                </form>
            </div>
        </ScopedPortal>
    );
}

interface CourseLanguageControlProps {
    choices: CourseLanguageChoice[];
    currentLanguage: string;
    onChoose: (language: string) => void;
}

export default function CourseLanguageControl({
    choices,
    currentLanguage,
    onChoose,
}: CourseLanguageControlProps) {
    const [open, setOpen] = useState(false);
    const currentChoice = choices.find((choice) => choice.code === currentLanguage) || choices[0];

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={sprintf(
                    /* translators: %s: name of the course language. */
                    __('Course language: %s', 'iarf-network'),
                    currentChoice?.name || currentLanguage,
                )}
                title={__('Course language', 'iarf-network')}
                className="course-utility-button course-language-control"
            >
                {/* Not the globe: that is the site's own language, in the header above. */}
                <Icon name="language" />
                <span className="course-language-name">
                    {sprintf(
                        /* translators: %s: name of the language the course is shown in. */
                        __('Course in %s', 'iarf-network'),
                        currentChoice?.name || currentLanguage,
                    )}
                </span>
                <span className="course-language-code">
                    {currentLanguage.split('-')[0].toUpperCase()}
                </span>
                <Icon name="chevron-down" className="text-[10px]" />
            </button>
            {open && (
                <CourseLanguageDialog
                    choices={choices}
                    currentLanguage={currentLanguage}
                    onClose={() => setOpen(false)}
                    onChoose={(language) => {
                        setOpen(false);
                        if (language !== currentLanguage) onChoose(language);
                    }}
                />
            )}
        </>
    );
}
