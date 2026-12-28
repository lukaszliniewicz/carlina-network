import React from 'react';
import { useQuery } from '@tanstack/react-query';
import { getLibraryDocumentResource } from '../../../utils/resourceDocumentResourceApi';
import type { ResourceDocumentOption } from '../../../utils/resourceDocumentTranslations';
import { __ } from '@/shared/i18n/wordpress';

/** Selects approved formats and language preferences for one independent edition. */
export default function ResourceDocumentFormatPicker({
    option,
    disabled,
    onChange,
}: {
    option: ResourceDocumentOption;
    disabled?: boolean;
    onChange: (patch: Partial<ResourceDocumentOption>) => void;
}) {
    const { data, isLoading, isError } = useQuery({
        queryKey: ['resource-edition-formats', option.library_item_id],
        queryFn: () => getLibraryDocumentResource(option.library_item_id),
        staleTime: 60000,
        retry: false,
    });
    if (isLoading)
        return (
            <p role="status" className="text-xs text-gray-500">
                {__('Loading available formats…', 'iarf-network')}
            </p>
        );
    if (isError || !data)
        return (
            <p role="alert" className="text-xs text-red-700">
                {__(
                    'This edition could not be checked. Review it before publishing.',
                    'iarf-network',
                )}
            </p>
        );
    return (
        <div className="space-y-3 md:col-span-2">
            <fieldset disabled={disabled} className="space-y-1">
                <legend className="text-xs font-semibold text-gray-600">
                    {__('Available formats for this course', 'iarf-network')}
                </legend>
                {data.versions.map((version) => (
                    <label
                        key={version.id}
                        className="flex items-center gap-2 text-xs text-gray-600"
                    >
                        <input
                            type="checkbox"
                            checked={option.version_ids.includes(version.id)}
                            onChange={(event) =>
                                onChange({
                                    version_ids: event.target.checked
                                        ? [...option.version_ids, version.id]
                                        : option.version_ids.filter((id) => id !== version.id),
                                })
                            }
                        />
                        {[
                            version.file_type?.toUpperCase(),
                            version.label,
                            version.language_codes.join(', '),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </label>
                ))}
                {data.versions.length > 0 && !option.version_ids.length && (
                    <p className="text-xs text-amber-800">
                        {__(
                            'Choose at least one format before publishing this edition.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </fieldset>
            {data.language_codes.length > 0 && (
                <fieldset disabled={disabled}>
                    <legend className="text-xs font-semibold text-gray-600">
                        {__('Prefer this edition for', 'iarf-network')}
                    </legend>
                    <div className="mt-1 flex flex-wrap gap-3">
                        {data.language_codes.map((language) => (
                            <label
                                key={language}
                                className="flex items-center gap-1 text-xs text-gray-600"
                            >
                                <input
                                    type="checkbox"
                                    checked={option.preferred_languages.includes(language)}
                                    onChange={(event) =>
                                        onChange({
                                            preferred_languages: event.target.checked
                                                ? [...option.preferred_languages, language]
                                                : option.preferred_languages.filter(
                                                      (code) => code !== language,
                                                  ),
                                        })
                                    }
                                />
                                {language}
                            </label>
                        ))}
                    </div>
                </fieldset>
            )}
        </div>
    );
}
