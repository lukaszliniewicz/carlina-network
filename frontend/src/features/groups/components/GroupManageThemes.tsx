import { confirmDialog, toast } from '@/shared/feedback';
import React, { useId, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm, useFieldArray } from 'react-hook-form';
import { updateGroupSettings } from '@/api';
import Icon from '../../../shared/components/Icon';
import type { Group, Theme } from '@/types';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { forumThemesPayload } from './groupSettingsPayload';

interface GroupManageThemesProps {
    group: Group;
}

interface GroupThemesForm {
    themes: Theme[];
}

export default function GroupManageThemes({ group }: GroupManageThemesProps) {
    const fieldId = useId();
    const queryClient = useQueryClient();

    // The form holds the themes that stay. A theme taken off is kept aside until the list is saved: the save
    // moves its posts to General in the same server step, and restoring it puts it back into the list.
    const [removedThemes, setRemovedThemes] = useState<Theme[]>([]);

    const {
        register,
        control,
        handleSubmit,
        getValues,
        reset,
        formState: { errors },
    } = useForm<GroupThemesForm>({
        defaultValues: { themes: group.iarf_settings?.forum_themes || [] },
    });

    const { fields, append, remove } = useFieldArray({ control, name: 'themes' });

    const mutation = useMutation({
        mutationFn: (themes: Theme[]) => updateGroupSettings(group.id, forumThemesPayload(themes)),
        onSuccess: (data) => {
            setRemovedThemes([]);
            reset({ themes: data.forum_themes ?? [] });
            queryClient.invalidateQueries({ queryKey: ['group', group.slug] });
            queryClient.invalidateQueries({ queryKey: ['group-settings', group.id] }); // Refresh settings cache
            const moved = data.forum_posts_moved ?? 0;
            toast.success(
                moved > 0
                    ? sprintf(
                          _n(
                              'Discussion themes saved. %d post moved to General.',
                              'Discussion themes saved. %d posts moved to General.',
                              moved,
                              'iarf-network',
                          ),
                          moved,
                      )
                    : __('Discussion themes saved!', 'iarf-network'),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Failed to save discussion themes', 'iarf-network')),
            ),
    });

    const handleRemove = async (index: number) => {
        const item = getValues(`themes.${index}`);
        const label = item.label || __('Untitled', 'iarf-network');

        if (
            await confirmDialog({
                title: __('Delete discussion theme?', 'iarf-network'),
                message: sprintf(
                    __(
                        'Delete "%s"? Its posts will move to General when you save the themes.',
                        'iarf-network',
                    ),
                    label,
                ),
                confirmLabel: __('Delete theme', 'iarf-network'),
                tone: 'danger',
            })
        ) {
            // A theme that was never saved has no posts, so it only leaves the form.
            if (item.slug) setRemovedThemes((themes) => [...themes, item]);
            remove(index);
        }
    };

    const restoreTheme = (index: number) => {
        append(removedThemes[index]);
        setRemovedThemes((themes) => themes.filter((_, position) => position !== index));
    };

    return (
        <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
            <div className="mb-4">
                <h3 className="text-lg font-bold text-primary">
                    {__('Discussion Themes', 'iarf-network')}
                </h3>
                <p className="text-sm text-gray-500">
                    {__(
                        'Create broad themes to organize discussions (e.g. Theology, Social Action).',
                        'iarf-network',
                    )}
                </p>
            </div>

            <form
                onSubmit={handleSubmit((values) => mutation.mutate(values.themes))}
                className="space-y-4"
            >
                {fields.map((field, index) => (
                    <div
                        key={field.id}
                        className="flex gap-3 items-start bg-gray-50 p-4 rounded-lg border border-gray-200"
                    >
                        <div className="flex-1 space-y-3">
                            <div className="flex gap-3">
                                <div className="flex-1">
                                    <label
                                        htmlFor={`${fieldId}-name-${index}`}
                                        className="block text-xs font-bold text-gray-500 uppercase mb-1"
                                    >
                                        {__('Theme Name', 'iarf-network')}
                                    </label>
                                    <input
                                        id={`${fieldId}-name-${index}`}
                                        {...register(`themes.${index}.label`, {
                                            required: __('Give the theme a name.', 'iarf-network'),
                                        })}
                                        className="w-full p-2 border border-gray-300 rounded text-sm font-bold text-gray-800 focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none"
                                        placeholder={__('e.g. Announcements', 'iarf-network')}
                                    />
                                    {errors.themes?.[index]?.label?.message && (
                                        <p className="text-xs text-red-600 mt-1">
                                            {errors.themes[index]?.label?.message}
                                        </p>
                                    )}
                                </div>
                                <input type="hidden" {...register(`themes.${index}.slug`)} />
                            </div>

                            <div>
                                <label
                                    htmlFor={`${fieldId}-description-${index}`}
                                    className="block text-xs font-bold text-gray-500 uppercase mb-1"
                                >
                                    {__('Description', 'iarf-network')}
                                </label>
                                <input
                                    id={`${fieldId}-description-${index}`}
                                    {...register(`themes.${index}.description`)}
                                    className="w-full p-2 border border-gray-300 rounded text-xs text-gray-600 focus:border-primary outline-none"
                                    placeholder={__(
                                        'Briefly describe what this theme is for...',
                                        'iarf-network',
                                    )}
                                />
                            </div>
                        </div>

                        <div className="flex flex-col gap-2 items-center pt-6">
                            <input
                                type="color"
                                {...register(`themes.${index}.color`)}
                                className="w-8 h-8 p-0.5 rounded-full border border-gray-300 cursor-pointer overflow-hidden"
                                title={__('Theme Color', 'iarf-network')}
                            />
                            <button
                                type="button"
                                onClick={() => handleRemove(index)}
                                className="text-gray-500 hover:text-red-500 hover:bg-red-50 p-2 rounded-full transition-colors"
                                title={__('Delete Theme', 'iarf-network')}
                            >
                                <Icon name="trash" />
                            </button>
                        </div>
                    </div>
                ))}

                {removedThemes.map((theme, index) => (
                    <div
                        key={theme.slug}
                        className="flex items-center justify-between gap-3 p-3 rounded-lg border border-dashed border-gray-300 bg-white"
                    >
                        <span className="text-sm text-gray-500 line-through">{theme.label}</span>
                        <div className="flex items-center gap-3">
                            <span className="text-xs text-gray-500">
                                {__('Removed when you save', 'iarf-network')}
                            </span>
                            <button
                                type="button"
                                onClick={() => restoreTheme(index)}
                                className="text-sm font-bold text-primary hover:underline"
                            >
                                {__('Restore', 'iarf-network')}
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

                <div className="pt-6 border-t border-gray-100 flex justify-end">
                    <button
                        type="submit"
                        disabled={mutation.isPending}
                        className="bg-primary text-white px-8 py-2.5 rounded-lg font-bold hover:opacity-90 disabled:opacity-50 shadow-sm"
                    >
                        {mutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save Themes', 'iarf-network')}
                    </button>
                </div>
            </form>
        </div>
    );
}
