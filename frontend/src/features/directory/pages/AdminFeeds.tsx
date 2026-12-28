import { confirmDialog, toast } from '@/shared/feedback';
import React, { useState, useEffect } from 'react';
import { useForm, useFieldArray } from 'react-hook-form';
import { getGlobalSettings, updateGlobalSettings } from '@/api';
import { useQuery } from '@tanstack/react-query';
import { LoadFailed } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Theme } from '@/types';
import Icon from '../../../shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

interface AdminFeedsFormValues {
    themes: Theme[];
}

export default function AdminFeeds() {
    const [tag, setTag] = useState('');
    const [groupSlug, setGroupSlug] = useState('');
    const [themeSlug, setThemeSlug] = useState('');
    const [digestCopyLabel, setDigestCopyLabel] = useState(() => __('Copy Link', 'iarf-network'));

    const [feedShortcode, setFeedShortcode] = useState('');
    const [groupShortcode, setGroupShortcode] = useState('');
    const [themeShortcode, setThemeShortcode] = useState('');

    const [chosenStyle, setChosenStyle] = useState<string | null>(null);
    const ROOT = window.IARF_Settings?.app_root || '/network';
    const digestSignupLink = `${window.location.origin}${ROOT}/digest`;

    // Form for Themes
    const { register, control, handleSubmit, setValue, getValues, reset } =
        useForm<AdminFeedsFormValues>({
            defaultValues: { themes: [] },
        });

    const { fields, append, remove } = useFieldArray({ control, name: 'themes' });

    const settingsQuery = useQuery({
        queryKey: ['admin-global-settings'],
        queryFn: () => getGlobalSettings(),
        staleTime: Infinity,
        // Read afresh each time the page opens: what is saved here does not come back through this read.
        gcTime: 0,
        refetchOnWindowFocus: false,
        retry: false,
    });

    // What was saved, unless the administrator has just chosen another style.
    const imageStyle = chosenStyle ?? settingsQuery.data?.feed_image_style ?? 'full';

    useEffect(() => {
        const settings = settingsQuery.data;
        if (!settings) return;
        if (settings.forum_themes) reset({ themes: settings.forum_themes });
    }, [settingsQuery.data, reset]);

    const saveImageStyle = (style: string) => {
        const previous = imageStyle;
        setChosenStyle(style);
        updateGlobalSettings({ feed_image_style: style })
            .then(() => {
                if (window.IARF_Settings) window.IARF_Settings.feed_image_style = style;
            })
            .catch((error) => {
                setChosenStyle(previous);
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('The feed style could not be saved.', 'iarf-network'),
                    ),
                );
            });
    };

    const saveThemes = (data: AdminFeedsFormValues) => {
        updateGlobalSettings({ forum_themes: data.themes })
            .then(() => {
                toast.success(__('Global themes saved!', 'iarf-network'));
            })
            .catch((error) => {
                toast.error(
                    getApiErrorMessage(error, __('The themes could not be saved.', 'iarf-network')),
                );
            });
    };

    const generateFeed = () => {
        if (tag) setFeedShortcode(`[feed tag="${tag}"]`);
    };
    const generateGroup = () => {
        if (groupSlug) setGroupShortcode(`[iarf_group slug="${groupSlug}"]`);
    };
    const generateTheme = () => {
        if (themeSlug) setThemeShortcode(`[iarf_theme slug="${themeSlug}"]`);
    };

    const copyDigestLink = () => {
        if (!navigator.clipboard?.writeText) {
            toast.info(digestSignupLink);
            return;
        }

        navigator.clipboard.writeText(digestSignupLink).then(() => {
            setDigestCopyLabel('Copied!');
            window.setTimeout(() => setDigestCopyLabel(__('Copy Link', 'iarf-network')), 2000);
        });
    };

    if (settingsQuery.isPending)
        return (
            <p role="status" className="p-8">
                {__('Loading feed settings…', 'iarf-network')}
            </p>
        );
    if (settingsQuery.isLoadingError)
        return (
            <LoadFailed
                query={settingsQuery}
                message={__('The feed settings could not be loaded.', 'iarf-network')}
            />
        );

    return (
        <div className="max-w-4xl mx-auto py-8">
            <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                {__('Feed & Forum Configuration', 'iarf-network')}
            </h1>

            {/* 1. GLOBAL THEMES MANAGEMENT */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <div className="mb-6">
                    <h2 className="text-xl font-bold text-gray-800">
                        {__('Global Discussion Themes', 'iarf-network')}
                    </h2>
                    <p className="text-sm text-gray-500">
                        {__(
                            'Define topics for the main Activity Feed sidebar (e.g., "Human Rights", "Theology").',
                            'iarf-network',
                        )}
                    </p>
                </div>

                <form onSubmit={handleSubmit(saveThemes)} className="space-y-4">
                    {fields.map((field, index) => (
                        <div
                            key={field.id}
                            className="flex gap-3 items-start bg-gray-50 p-4 rounded-lg border border-gray-200"
                        >
                            <div className="flex-1 space-y-3">
                                <div className="flex gap-3">
                                    <div className="flex-1">
                                        <label
                                            htmlFor={`theme-label-${index}`}
                                            className="block text-xs font-bold text-gray-500 uppercase mb-1"
                                        >
                                            {__('Theme Name', 'iarf-network')}
                                        </label>
                                        <input
                                            id={`theme-label-${index}`}
                                            {...register(`themes.${index}.label`, {
                                                required: true,
                                            })}
                                            className="w-full p-2 border border-gray-300 rounded text-sm font-bold text-gray-800"
                                            placeholder={__('e.g. Human Rights', 'iarf-network')}
                                            onBlur={(e) => {
                                                const val = e.target.value;
                                                const slugPath = `themes.${index}.slug` as const;
                                                if (!getValues(slugPath) && val) {
                                                    // A label with no Latin letters still gets a slug, and never one another theme has.
                                                    const base =
                                                        val
                                                            .toLowerCase()
                                                            .trim()
                                                            .replace(/[^a-z0-9]+/g, '-')
                                                            .replace(/^-+|-+$/g, '') || 'theme';
                                                    const taken = new Set(
                                                        getValues('themes')
                                                            .filter(
                                                                (_, position) => position !== index,
                                                            )
                                                            .map((theme) => theme.slug),
                                                    );
                                                    let slug = base;
                                                    for (let n = 2; taken.has(slug); n += 1) {
                                                        slug = `${base}-${n}`;
                                                    }
                                                    setValue(slugPath, slug);
                                                }
                                            }}
                                        />
                                    </div>
                                    <div className="w-1/3">
                                        <label
                                            htmlFor={`theme-slug-${index}`}
                                            className="block text-xs font-bold text-gray-500 uppercase mb-1"
                                        >
                                            {__('Slug (ID)', 'iarf-network')}
                                        </label>
                                        <input
                                            id={`theme-slug-${index}`}
                                            {...register(`themes.${index}.slug`, {
                                                required: true,
                                            })}
                                            className="w-full p-2 border border-gray-300 rounded text-xs font-mono text-gray-600 bg-gray-100"
                                            placeholder={__('auto-generated', 'iarf-network')}
                                        />
                                    </div>
                                </div>

                                <div>
                                    <label
                                        htmlFor={`theme-description-${index}`}
                                        className="block text-xs font-bold text-gray-500 uppercase mb-1"
                                    >
                                        {__('Description', 'iarf-network')}
                                    </label>
                                    <input
                                        id={`theme-description-${index}`}
                                        {...register(`themes.${index}.description`)}
                                        className="w-full p-2 border border-gray-300 rounded text-xs text-gray-600"
                                        placeholder={__(
                                            'Briefly describe this theme...',
                                            'iarf-network',
                                        )}
                                    />
                                </div>
                            </div>

                            <div className="flex flex-col gap-2 items-center pt-6">
                                <input
                                    type="color"
                                    aria-label={__('Colour of this theme', 'iarf-network')}
                                    {...register(`themes.${index}.color`)}
                                    className="w-8 h-8 p-0.5 rounded-full border border-gray-300 cursor-pointer overflow-hidden"
                                />
                                <button
                                    type="button"
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                message: __('Remove this theme?', 'iarf-network'),
                                                confirmLabel: __('Remove', 'iarf-network'),
                                                tone: 'danger',
                                            })
                                        )
                                            remove(index);
                                    }}
                                    aria-label={__('Remove this theme', 'iarf-network')}
                                    className="text-gray-500 hover:text-red-500 hover:bg-red-50 p-2 rounded-full transition-colors"
                                >
                                    <Icon name="trash" />
                                </button>
                            </div>
                        </div>
                    ))}

                    <button
                        type="button"
                        onClick={() =>
                            append({ label: '', slug: '', color: '#246FBD', description: '' })
                        }
                        className="text-sm font-bold text-primary flex items-center gap-2 mt-2 hover:bg-blue-50 px-4 py-2 rounded-lg border border-dashed border-primary/30 w-full justify-center transition-colors"
                    >
                        <Icon name="plus" /> {__('Add New Theme', 'iarf-network')}
                    </button>

                    <div className="pt-4 border-t border-gray-100 flex justify-end">
                        <button
                            type="submit"
                            className="bg-primary text-white px-8 py-2.5 rounded-lg font-bold hover:opacity-90 shadow-sm"
                        >
                            {__('Save Themes', 'iarf-network')}
                        </button>
                    </div>
                </form>
            </div>

            {/* 2. IMAGE SETTINGS */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <h2 className="text-xl font-bold text-gray-800 mb-4">
                    {__('Feed Display Settings', 'iarf-network')}
                </h2>
                <div className="space-y-4">
                    <p className="m-0 text-sm font-bold text-gray-700">
                        {__('Image Display Style', 'iarf-network')}
                    </p>
                    <div className="grid grid-cols-2 gap-4">
                        <button
                            type="button"
                            aria-pressed={imageStyle === 'full'}
                            onClick={() => saveImageStyle('full')}
                            className={`p-4 rounded-lg border-2 text-center transition-all ${imageStyle === 'full' ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 hover:border-gray-300'}`}
                        >
                            <div className="w-full h-12 bg-gray-300 rounded mb-2 mx-auto"></div>
                            <span className="font-bold text-sm">
                                {__('Full Width', 'iarf-network')}
                            </span>
                        </button>

                        <button
                            type="button"
                            aria-pressed={imageStyle === 'half'}
                            onClick={() => saveImageStyle('half')}
                            className={`p-4 rounded-lg border-2 text-center transition-all ${imageStyle === 'half' ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 hover:border-gray-300'}`}
                        >
                            <div className="w-1/2 h-12 bg-gray-300 rounded mb-2"></div>
                            <span className="font-bold text-sm">
                                {__('Half Width (Left)', 'iarf-network')}
                            </span>
                        </button>
                    </div>
                    <p className="text-xs text-gray-500 mt-2">
                        {__(
                            'Controls how images appear in the Activity Feed and Group Discussions. "Full Width" spans the container. "Half Width" limits size to 50% and aligns the image to the left.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>

            <h2 className="text-xl font-bold font-heading text-gray-800 mb-4">
                {__('Shortcode Generators', 'iarf-network')}
            </h2>

            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <h2 className="text-lg font-bold text-gray-800 mb-2">
                    {__('Network summary sign-up link', 'iarf-network')}
                </h2>
                <p className="text-xs text-gray-500 mb-3">
                    {__(
                        'Share this in newsletters to send members into the app and open the Network summary sign-up after they sign in.',
                        'iarf-network',
                    )}
                </p>
                <div className="flex flex-col sm:flex-row gap-3 sm:items-center">
                    <code className="flex-1 p-3 bg-gray-50 border border-gray-200 rounded text-primary font-mono text-xs sm:text-sm select-all break-all">
                        {digestSignupLink}
                    </code>
                    <button
                        type="button"
                        onClick={copyDigestLink}
                        className="bg-gray-100 text-gray-700 px-4 py-2 rounded font-bold hover:bg-gray-200 whitespace-nowrap"
                    >
                        <Icon name="copy" className="mr-2" />
                        {digestCopyLabel}
                    </button>
                </div>
            </div>

            {/* 3. FEED GENERATOR */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <h2 className="text-lg font-bold text-gray-800 mb-2">
                    {__('Feed Generator (By Tag)', 'iarf-network')}
                </h2>
                <div className="flex gap-4 items-end">
                    <div className="flex-1">
                        <label
                            htmlFor="admin-feeds-tag-name"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Tag Name', 'iarf-network')}
                        </label>
                        <input
                            id="admin-feeds-tag-name"
                            value={tag}
                            onChange={(e) => setTag(e.target.value)}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. news', 'iarf-network')}
                        />
                    </div>
                    <button
                        onClick={generateFeed}
                        className="bg-gray-100 text-gray-700 px-4 py-2 rounded font-bold hover:bg-gray-200"
                    >
                        {__('Generate', 'iarf-network')}
                    </button>
                </div>
                {feedShortcode && (
                    <code className="block mt-4 p-3 bg-gray-50 border border-gray-200 rounded text-primary font-mono select-all">
                        {feedShortcode}
                    </code>
                )}
            </div>

            {/* 4. THEME EMBED GENERATOR */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <h2 className="text-lg font-bold text-gray-800 mb-2">
                    {__('Theme Embed (Discussion Board)', 'iarf-network')}
                </h2>
                <p className="text-xs text-gray-500 mb-3">
                    {__(
                        'Embeds the main Activity Feed filtered to a specific Global Theme defined above.',
                        'iarf-network',
                    )}
                </p>
                <div className="flex gap-4 items-end">
                    <div className="flex-1">
                        <label
                            htmlFor="admin-feeds-theme-slug"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Theme Slug', 'iarf-network')}
                        </label>
                        <select
                            id="admin-feeds-theme-slug"
                            value={themeSlug}
                            onChange={(e) => setThemeSlug(e.target.value)}
                            className="w-full p-2 border border-gray-300 rounded bg-white"
                        >
                            <option value="">{__('Select a Theme...', 'iarf-network')}</option>
                            {fields.map((field) => (
                                <option key={field.id} value={field.slug}>
                                    {field.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <button
                        onClick={generateTheme}
                        className="bg-gray-100 text-gray-700 px-4 py-2 rounded font-bold hover:bg-gray-200"
                    >
                        {__('Generate', 'iarf-network')}
                    </button>
                </div>
                {themeShortcode && (
                    <code className="block mt-4 p-3 bg-gray-50 border border-gray-200 rounded text-primary font-mono select-all">
                        {themeShortcode}
                    </code>
                )}
            </div>

            {/* 5. GROUP EMBED GENERATOR */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <h2 className="text-lg font-bold text-gray-800 mb-2">
                    {__('Group Embed', 'iarf-network')}
                </h2>
                <div className="flex gap-4 items-end">
                    <div className="flex-1">
                        <label
                            htmlFor="admin-feeds-group-slug"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Group Slug', 'iarf-network')}
                        </label>
                        <input
                            id="admin-feeds-group-slug"
                            value={groupSlug}
                            onChange={(e) => setGroupSlug(e.target.value)}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. my-group', 'iarf-network')}
                        />
                    </div>
                    <button
                        onClick={generateGroup}
                        className="bg-gray-100 text-gray-700 px-4 py-2 rounded font-bold hover:bg-gray-200"
                    >
                        {__('Generate', 'iarf-network')}
                    </button>
                </div>
                {groupShortcode && (
                    <code className="block mt-4 p-3 bg-gray-50 border border-gray-200 rounded text-primary font-mono select-all">
                        {groupShortcode}
                    </code>
                )}
            </div>
        </div>
    );
}
