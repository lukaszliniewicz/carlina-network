import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateLmsSettings } from '@/api/lms';
import type { LmsSettings, LmsSettingsUpdate, PartnerLearningCatalogue } from '@/api/lms';
import { toast } from '@/shared/feedback';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { getApiErrorMessage } from '@/shared/utils/errors';
import LearningFeaturesPanel from './LearningFeaturesPanel';
import PartnerLearningSettingsPanel from './PartnerLearningSettingsPanel';
import CatalogueGroupingSettingsPanel from './CatalogueGroupingSettingsPanel';

type FeatureSettingKey =
    | 'localization_editor_enabled'
    | 'localized_public_reads_enabled'
    | 'async_publication_enabled'
    | 'course_structure_enabled';

function FeatureSwitch<Field extends keyof LmsSettingsUpdate>({
    field,
    label,
    help,
    checked,
    disabled,
    onChange,
}: {
    field: Field;
    label: string;
    help: string;
    checked: boolean;
    disabled: boolean;
    onChange: (field: Field, checked: boolean) => void;
}) {
    return (
        <label
            className={`flex items-start gap-3 rounded-xl border p-4 ${disabled ? 'cursor-not-allowed border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] opacity-70' : 'cursor-pointer border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-surface)]'}`}
        >
            <input
                type="checkbox"
                className="mt-1 h-4 w-4 rounded border-[var(--iarf-appearance-control-border)] text-[var(--iarf-appearance-link)]"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange(field, event.target.checked)}
            />
            <span>
                <strong className="block text-sm text-[var(--iarf-appearance-text)]">
                    {label}
                </strong>
                <span className="mt-1 block text-xs leading-relaxed text-[var(--iarf-appearance-muted)]">
                    {help}
                </span>
            </span>
        </label>
    );
}

const LocalizationFeaturePanel = ({ lmsSettings }: { lmsSettings?: LmsSettings }) => {
    const queryClient = useQueryClient();
    const migrationReady = Boolean(lmsSettings?.localization_migration_ready);
    const mutation = useMutation({
        mutationFn: (payload: LmsSettingsUpdate) => updateLmsSettings(payload),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-settings'] });
            toast.success(__('Language features updated.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not update language features.', 'iarf-network'),
                ),
            ),
    });
    const updateFeature = (field: FeatureSettingKey, checked: boolean) => {
        const payload: LmsSettingsUpdate = {};
        payload[field] = checked;
        mutation.mutate(payload);
    };
    return (
        <section className="space-y-4 rounded-2xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-info-surface)] p-5 shadow-sm sm:p-7">
            <div>
                <div
                    role="heading"
                    aria-level={2}
                    className="text-xl font-bold text-[var(--iarf-appearance-text)]"
                >
                    {__('Platform features', 'iarf-network')}
                </div>
                <p className="mt-1 text-sm leading-6 text-[var(--iarf-appearance-info)]">
                    {__(
                        'Control translation workspaces, localized learner delivery, and the validated publication pipeline.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {!migrationReady && (
                <div
                    role="alert"
                    className="rounded-lg border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-warning-surface)] p-3 text-sm text-[var(--iarf-appearance-warning)]"
                >
                    {interpolate(
                        __(
                            '<strong>Localization migration required.</strong> Run <command/>, verify it, then return here to enable these features.',
                            'iarf-network',
                        ),
                        {
                            strong: <strong />,
                            command: (
                                <code className="rounded bg-[var(--iarf-appearance-warning-surface)] px-1 py-0.5">
                                    wp iarf-lms migration apply --yes
                                </code>
                            ),
                        },
                    )}
                </div>
            )}
            <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <FeatureSwitch
                    field="localization_editor_enabled"
                    label={__('Translation workspace', 'iarf-network')}
                    help={__(
                        'Shows Languages & translation in LMS editors and enables translated text plus localized media management.',
                        'iarf-network',
                    )}
                    checked={Boolean(lmsSettings?.localization_editor_enabled)}
                    disabled={!migrationReady || mutation.isPending}
                    onChange={updateFeature}
                />
                <FeatureSwitch
                    field="localized_public_reads_enabled"
                    label={__('Localized learner views', 'iarf-network')}
                    help={__(
                        'Lets learners select published translations and subtitle or dubbed-video delivery in the catalogue and course view.',
                        'iarf-network',
                    )}
                    checked={Boolean(lmsSettings?.localized_public_reads_enabled)}
                    disabled={!migrationReady || mutation.isPending}
                    onChange={updateFeature}
                />
                <FeatureSwitch
                    field="async_publication_enabled"
                    label={__('Validated publication workflow', 'iarf-network')}
                    help={__(
                        'Publishes immutable revisions once Library and Drive checks succeed. YouTube caption sync continues separately and retries automatically after quota pauses.',
                        'iarf-network',
                    )}
                    checked={Boolean(lmsSettings?.async_publication_enabled)}
                    disabled={!migrationReady || mutation.isPending}
                    onChange={updateFeature}
                />
                <FeatureSwitch
                    field="course_structure_enabled"
                    label={__('Course texts', 'iarf-network')}
                    help={__(
                        'Lets course editors write lesson texts for their courses.',
                        'iarf-network',
                    )}
                    checked={Boolean(lmsSettings?.course_structure_enabled)}
                    disabled={!migrationReady || mutation.isPending}
                    onChange={updateFeature}
                />
            </div>
        </section>
    );
};

/** Links that open course content without signing in: for the whole platform, on or off. */
const ShareLinksPanel = ({ lmsSettings }: { lmsSettings?: LmsSettings }) => {
    const queryClient = useQueryClient();
    const mutation = useMutation({
        mutationFn: (enabled: boolean) => updateLmsSettings({ share_links_enabled: enabled }),
        onSuccess: (_, enabled) => {
            queryClient.invalidateQueries({ queryKey: ['lms-settings'] });
            queryClient.invalidateQueries({ queryKey: ['lms-course'] });
            toast.success(
                enabled
                    ? __('Links that open without signing in are on.', 'iarf-network')
                    : __(
                          'Links that open without signing in are off. Links already sent have stopped.',
                          'iarf-network',
                      ),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not change this setting.', 'iarf-network')),
            ),
    });
    return (
        <section className="space-y-4 rounded-2xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-surface)] p-5 shadow-sm sm:p-7">
            <div
                role="heading"
                aria-level={2}
                className="text-xl font-bold text-[var(--iarf-appearance-text)]"
            >
                {__('Sharing', 'iarf-network')}
            </div>
            <FeatureSwitch
                field="share_links_enabled"
                label={__('Links that open without signing in', 'iarf-network')}
                help={__(
                    'Administrators, course managers, instructors and speakers can make links that open a session or a whole item for people without an account. While this is off, no new links can be made and links already sent do not work; turning it back on brings back those that have not ended.',
                    'iarf-network',
                )}
                checked={Boolean(lmsSettings?.share_links_enabled)}
                disabled={!lmsSettings?.share_links_ready || mutation.isPending}
                onChange={(_, enabled) => mutation.mutate(enabled)}
            />
        </section>
    );
};

type SettingsQuery = {
    isLoadingError: boolean;
    error?: unknown;
    isFetching: boolean;
    refetch: () => unknown;
};

/** Stands in for the settings until they arrive: no switch and no warning is drawn from a guess. */
const SettingsLoadState = ({ query }: { query: SettingsQuery }) =>
    query.isLoadingError ? (
        <LoadFailed
            query={query}
            message={__('The catalogue settings could not be loaded.', 'iarf-network')}
        />
    ) : (
        <p role="status" className="py-6 text-sm text-gray-500">
            {__('Loading catalogue settings…', 'iarf-network')}
        </p>
    );

export default function CatalogueSettingsPanel({
    lmsSettings,
    lmsSettingsQuery,
    partnerLearning,
}: {
    lmsSettings?: LmsSettings;
    lmsSettingsQuery: SettingsQuery;
    partnerLearning?: PartnerLearningCatalogue;
}) {
    return (
        <div className="space-y-8 animate-fade-in">
            {/* Partner Learning sends people to the Library, so it is offered only where the Library is.
                The loading line and the failure belong to all the settings below, on every site. */}
            {!lmsSettings ? (
                <SettingsLoadState query={lmsSettingsQuery} />
            ) : window.IARF_Settings?.has_free_library ? (
                <PartnerLearningSettingsPanel
                    lmsSettings={lmsSettings}
                    partnerLearning={partnerLearning}
                />
            ) : null}
            <CatalogueGroupingSettingsPanel />
            {lmsSettings && (
                <>
                    <ShareLinksPanel lmsSettings={lmsSettings} />
                    <LocalizationFeaturePanel lmsSettings={lmsSettings} />
                    <LearningFeaturesPanel lmsSettings={lmsSettings} />
                </>
            )}
        </div>
    );
}
