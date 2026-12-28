import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import type { CourseLocalization, CourseLocalizationStatus } from '@/types';
import type { TranslationEntityChoice } from '../translationEntityChoices';
import { contributorName, formatLocalizationDate, formatSchedule } from './workspaceFormatting';

/** What is canonical about the selected item, and who translated and approved it. */
export default function SelectedItemFacts({
    selectedEntity,
    currentLocalization,
    status,
}: {
    selectedEntity: TranslationEntityChoice;
    currentLocalization: CourseLocalization | undefined;
    status: CourseLocalizationStatus;
}) {
    return (
        <div className="mb-4 rounded-xl border border-gray-200 bg-white p-3">
            <div className="mb-2 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                {__('Selected item', 'iarf-network')}
            </div>
            <dl className="space-y-2 text-xs">
                {(selectedEntity.startTime || selectedEntity.endTime) && (
                    <div>
                        <dt className="font-bold text-gray-500">
                            {__('Schedule', 'iarf-network')}
                        </dt>
                        <dd className="ml-0 mt-0.5 text-gray-800">
                            {formatSchedule(selectedEntity.startTime, selectedEntity.timezone) ||
                                __('Not scheduled', 'iarf-network')}
                            {selectedEntity.endTime
                                ? ` – ${formatSchedule(selectedEntity.endTime, selectedEntity.timezone)}`
                                : ''}
                        </dd>
                    </div>
                )}
                {Boolean(selectedEntity.duration) && (
                    <div>
                        <dt className="font-bold text-gray-500">
                            {__('Duration', 'iarf-network')}
                        </dt>
                        <dd className="ml-0 mt-0.5 text-gray-800">
                            {sprintf(
                                /* translators: 1: duration in minutes. */
                                _n(
                                    '%1$d minute',
                                    '%1$d minutes',
                                    Number(selectedEntity.duration),
                                    'iarf-network',
                                ),
                                selectedEntity.duration,
                            )}
                        </dd>
                    </div>
                )}
                {selectedEntity.timezone && (
                    <div>
                        <dt className="font-bold text-gray-500">
                            {__('Time zone', 'iarf-network')}
                        </dt>
                        <dd className="ml-0 mt-0.5 break-words text-gray-800">
                            {selectedEntity.timezone.replace(/_/g, ' ')}
                        </dd>
                    </div>
                )}
                <div>
                    <dt className="font-bold text-gray-500">
                        {__('Contributors', 'iarf-network')}
                    </dt>
                    <dd className="ml-0 mt-1 flex flex-wrap gap-1">
                        {(selectedEntity.contributors || []).map(contributorName).filter(Boolean)
                            .length ? (
                            (selectedEntity.contributors || []).map((contributor) => {
                                const name = contributorName(contributor);
                                return name ? (
                                    <span
                                        key={
                                            contributor.library_author_id ||
                                            contributor.network_user_id ||
                                            `${contributor.role}:${name}`
                                        }
                                        className="rounded bg-gray-100 px-2 py-1 text-gray-700"
                                    >
                                        {name}
                                    </span>
                                ) : null;
                            })
                        ) : (
                            <span className="text-gray-500">
                                {__('No item-specific contributors', 'iarf-network')}
                            </span>
                        )}
                    </dd>
                </div>
                <div>
                    <dt className="font-bold text-gray-500">
                        {__('Library sync', 'iarf-network')}
                    </dt>
                    <dd className="ml-0 mt-0.5 text-gray-800">
                        {selectedEntity.libraryItemId
                            ? `${selectedEntity.librarySyncMode === 'linked' ? __('Linked resource', 'iarf-network') : __('LMS-owned projection', 'iarf-network')} #${selectedEntity.libraryItemId}`
                            : __(
                                  'Managed automatically when the course is published',
                                  'iarf-network',
                              )}
                    </dd>
                </div>
                {!!currentLocalization?.translator_name && (
                    <div>
                        <dt className="font-bold text-gray-500">
                            {__('Translator', 'iarf-network')}
                        </dt>
                        <dd className="ml-0 mt-0.5 text-gray-800">
                            {sprintf(
                                /* translators: 1: translator display name. */
                                __('Translated by %1$s', 'iarf-network'),
                                currentLocalization.translator_name,
                            )}
                        </dd>
                    </div>
                )}
                {!!currentLocalization?.reviewer_name &&
                    (currentLocalization.reviewed_via === 'agent' ||
                        status === 'approved' ||
                        status === 'published') && (
                        <div>
                            <dt className="font-bold text-gray-500">
                                {__('Approver', 'iarf-network')}
                            </dt>
                            <dd className="ml-0 mt-0.5 text-gray-800">
                                {currentLocalization.reviewed_via === 'agent'
                                    ? currentLocalization.reviewed_at
                                        ? sprintf(
                                              /* translators: 1: the person on whose instruction an agent acted, 2: formatted date and time. */
                                              __(
                                                  "Approved through an agent on %1$s's instruction, %2$s",
                                                  'iarf-network',
                                              ),
                                              currentLocalization.reviewer_name,
                                              formatLocalizationDate(
                                                  currentLocalization.reviewed_at,
                                              ),
                                          )
                                        : sprintf(
                                              /* translators: 1: the person on whose instruction an agent acted. */
                                              __(
                                                  "Approved through an agent on %1$s's instruction",
                                                  'iarf-network',
                                              ),
                                              currentLocalization.reviewer_name,
                                          )
                                    : currentLocalization.reviewed_at
                                      ? sprintf(
                                            /* translators: 1: approver display name, 2: formatted date and time. */
                                            __('Approved by %1$s, %2$s', 'iarf-network'),
                                            currentLocalization.reviewer_name,
                                            formatLocalizationDate(currentLocalization.reviewed_at),
                                        )
                                      : sprintf(
                                            /* translators: 1: approver display name. */
                                            __('Approved by %1$s', 'iarf-network'),
                                            currentLocalization.reviewer_name,
                                        )}
                            </dd>
                        </div>
                    )}
                {!!currentLocalization?.published_at && (
                    <div>
                        <dt className="font-bold text-gray-500">
                            {__('Publication', 'iarf-network')}
                        </dt>
                        <dd className="ml-0 mt-0.5 text-gray-800">
                            {sprintf(
                                /* translators: 1: formatted date and time. */
                                __('Published %1$s', 'iarf-network'),
                                formatLocalizationDate(currentLocalization.published_at),
                            )}
                        </dd>
                    </div>
                )}
            </dl>
            <p className="mt-3 border-t border-gray-100 pt-2 text-xs leading-4 text-gray-500">
                {__(
                    'Scheduling, contributor identities and linkage stay canonical. Exit the workspace to edit them in Source or Syllabus.',
                    'iarf-network',
                )}
            </p>
        </div>
    );
}
