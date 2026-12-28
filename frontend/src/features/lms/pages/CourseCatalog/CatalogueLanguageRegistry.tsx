import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getContentLanguages, createContentLanguage, updateContentLanguage } from '@/api/lms';
import type { ContentLanguage } from '@/types';
import { toast } from '@/shared/feedback';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

interface LanguageRegistryRowProps {
    language: ContentLanguage;
    onSaved: () => void;
}
const languageCode = (language?: ContentLanguage | string): string =>
    typeof language === 'string'
        ? language
        : language?.code || language?.language_code || language?.language || '';

const LanguageRegistryRow = ({ language, onSaved }: LanguageRegistryRowProps) => {
    const code = languageCode(language);
    const [draft, setDraft] = useState({
        english_name: language.english_name || '',
        native_name: language.native_name || '',
        text_direction: language.text_direction || language.direction || 'ltr',
        youtube_code: language.youtube_code || '',
        enabled: Boolean(language.enabled),
        sort_order: Number(language.sort_order || 0),
    });
    const saveMutation = useMutation<ContentLanguage, Error, boolean>({
        mutationFn: (makeDefault) =>
            updateContentLanguage(code, {
                ...draft,
                ...(makeDefault ? { is_default: true, enabled: true } : {}),
            }),
        onSuccess: () => {
            toast.success(
                sprintf(
                    /* translators: %s: the language code that was saved. */
                    __('%s saved.', 'iarf-network'),
                    code,
                ),
            );
            onSaved();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Could not save language.', 'iarf-network'))),
    });
    return (
        <div className="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 lg:grid-cols-[7rem_1fr_1fr_7rem_7rem_6rem_auto] lg:items-end">
            <label className="text-xs font-bold uppercase text-gray-500">
                {__('Code', 'iarf-network')}
                <input
                    value={code}
                    disabled
                    className="mt-1 w-full rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 font-mono text-sm text-gray-600"
                />
            </label>
            <label className="text-xs font-bold uppercase text-gray-500">
                {__('English name', 'iarf-network')}
                <input
                    value={draft.english_name}
                    onChange={(event) =>
                        setDraft((current) => ({ ...current, english_name: event.target.value }))
                    }
                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                />
            </label>
            <label className="text-xs font-bold uppercase text-gray-500">
                {__('Native name', 'iarf-network')}
                <input
                    value={draft.native_name}
                    onChange={(event) =>
                        setDraft((current) => ({ ...current, native_name: event.target.value }))
                    }
                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                />
            </label>
            <label className="text-xs font-bold uppercase text-gray-500">
                {__('Direction', 'iarf-network')}
                <select
                    value={draft.text_direction}
                    onChange={(event) =>
                        setDraft((current) => ({
                            ...current,
                            text_direction: event.target.value as 'ltr' | 'rtl',
                        }))
                    }
                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                >
                    <option value="ltr">{_x('LTR', 'text direction', 'iarf-network')}</option>
                    <option value="rtl">{_x('RTL', 'text direction', 'iarf-network')}</option>
                </select>
            </label>
            <label className="text-xs font-bold uppercase text-gray-500">
                YouTube
                <input
                    value={draft.youtube_code}
                    onChange={(event) =>
                        setDraft((current) => ({ ...current, youtube_code: event.target.value }))
                    }
                    maxLength={12}
                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                />
            </label>
            <label className="text-xs font-bold uppercase text-gray-500">
                {__('Order', 'iarf-network')}
                <input
                    type="number"
                    value={draft.sort_order}
                    onChange={(event) =>
                        setDraft((current) => ({
                            ...current,
                            sort_order: Number(event.target.value),
                        }))
                    }
                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                />
            </label>
            <div className="flex flex-wrap items-center gap-2 lg:justify-end">
                <label className="flex items-center gap-2 text-sm font-bold text-gray-600">
                    <input
                        type="checkbox"
                        checked={draft.enabled}
                        disabled={Boolean(language.is_default)}
                        onChange={(event) =>
                            setDraft((current) => ({ ...current, enabled: event.target.checked }))
                        }
                    />{' '}
                    {__('Enabled', 'iarf-network')}
                </label>
                {language.is_default ? (
                    <span className="rounded-full bg-blue-50 px-2 py-1 text-xs font-bold text-primary">
                        {__('Site default', 'iarf-network')}
                    </span>
                ) : (
                    <button
                        type="button"
                        onClick={() => saveMutation.mutate(true)}
                        disabled={saveMutation.isPending}
                        className="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold text-gray-600 hover:bg-gray-50"
                    >
                        {__('Make default', 'iarf-network')}
                    </button>
                )}
                <button
                    type="button"
                    onClick={() => saveMutation.mutate(false)}
                    disabled={saveMutation.isPending}
                    className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                >
                    {saveMutation.isPending
                        ? __('Saving…', 'iarf-network')
                        : __('Save', 'iarf-network')}
                </button>
            </div>
        </div>
    );
};

export default function CatalogueLanguageRegistry() {
    const queryClient = useQueryClient();
    const [draft, setDraft] = useState({
        language_code: '',
        english_name: '',
        native_name: '',
        text_direction: 'ltr' as 'ltr' | 'rtl',
        youtube_code: '',
    });
    const languagesQuery = useQuery({
        queryKey: ['lms-content-languages-admin'],
        queryFn: () => getContentLanguages({ include_disabled: true }),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
    });
    const refresh = () => {
        queryClient.invalidateQueries({ queryKey: ['lms-content-languages-admin'] });
        queryClient.invalidateQueries({ queryKey: ['lms-content-languages'] });
    };
    const createMutation = useMutation({
        mutationFn: () =>
            createContentLanguage({
                ...draft,
                enabled: true,
                sort_order: (languagesQuery.data || []).length * 10,
            }),
        onSuccess: (language) => {
            toast.success(
                sprintf(
                    /* translators: %s: the language code that was added. */
                    __('%s added.', 'iarf-network'),
                    languageCode(language),
                ),
            );
            setDraft({
                language_code: '',
                english_name: '',
                native_name: '',
                text_direction: 'ltr',
                youtube_code: '',
            });
            refresh();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Could not add language.', 'iarf-network'))),
    });
    return (
        <section className="mb-8 space-y-4 rounded-xl border border-gray-200 bg-gray-50 p-4 sm:p-6">
            <div>
                <div role="heading" aria-level={2} className="text-xl font-bold text-gray-900">
                    {__('Content languages', 'iarf-network')}
                </div>
                <p className="mt-1 text-sm text-gray-500">
                    {__(
                        'Shared by the LMS and Library. Use canonical BCP 47 tags; languages already in use are disabled, never deleted.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <div className="grid grid-cols-1 gap-3 rounded-xl border border-blue-100 bg-blue-50/50 p-4 md:grid-cols-2 lg:grid-cols-[8rem_1fr_1fr_7rem_8rem_auto] lg:items-end">
                <label className="text-xs font-bold uppercase text-gray-500">
                    {__('BCP 47 code', 'iarf-network')}
                    <input
                        value={draft.language_code}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                language_code: event.target.value,
                            }))
                        }
                        placeholder="pl"
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                    />
                </label>
                <label className="text-xs font-bold uppercase text-gray-500">
                    {__('English name', 'iarf-network')}
                    <input
                        value={draft.english_name}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                english_name: event.target.value,
                            }))
                        }
                        placeholder="Polish"
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                    />
                </label>
                <label className="text-xs font-bold uppercase text-gray-500">
                    {__('Native name', 'iarf-network')}
                    <input
                        value={draft.native_name}
                        onChange={(event) =>
                            setDraft((current) => ({ ...current, native_name: event.target.value }))
                        }
                        placeholder="Polski"
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                    />
                </label>
                <label className="text-xs font-bold uppercase text-gray-500">
                    {__('Direction', 'iarf-network')}
                    <select
                        value={draft.text_direction}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                text_direction: event.target.value as 'ltr' | 'rtl',
                            }))
                        }
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                    >
                        <option value="ltr">{_x('LTR', 'text direction', 'iarf-network')}</option>
                        <option value="rtl">{_x('RTL', 'text direction', 'iarf-network')}</option>
                    </select>
                </label>
                <label className="text-xs font-bold uppercase text-gray-500">
                    {__('YouTube code', 'iarf-network')}
                    <input
                        value={draft.youtube_code}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                youtube_code: event.target.value,
                            }))
                        }
                        placeholder="pl"
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                    />
                </label>
                <button
                    type="button"
                    onClick={() => createMutation.mutate()}
                    disabled={
                        createMutation.isPending ||
                        !draft.language_code ||
                        !draft.english_name ||
                        !draft.native_name
                    }
                    className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                >
                    {createMutation.isPending
                        ? __('Adding…', 'iarf-network')
                        : __('Add language', 'iarf-network')}
                </button>
            </div>
            {languagesQuery.isLoading ? (
                <div className="py-8 text-center text-gray-500">
                    {__('Loading language registry…', 'iarf-network')}
                </div>
            ) : (
                <div className="space-y-3">
                    {(languagesQuery.data || []).map((language) => (
                        <LanguageRegistryRow
                            key={JSON.stringify([
                                languageCode(language),
                                language.english_name,
                                language.native_name,
                                language.text_direction || language.direction,
                                language.youtube_code,
                                language.enabled,
                                language.sort_order,
                            ])}
                            language={language}
                            onSaved={refresh}
                        />
                    ))}
                </div>
            )}
        </section>
    );
}
