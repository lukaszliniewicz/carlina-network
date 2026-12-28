import { Fragment, useEffect, useRef, type ComponentProps } from 'react';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { ContentLanguage, CourseMediaTrack } from '@/types';
import type { TranslationEntityChoice } from '../translationEntityChoices';
import ConflictNotice from './ConflictNotice';
import DescriptionPassage, { type PassageSide } from './DescriptionPassage';
import RecordingPreview from './RecordingPreview';
import { blankId, passageKind, type Passages } from './translationPassages';
import type { DesktopPane, MobilePane } from './useWorkspaceLayout';
import { deliveryDescription } from './workspaceFormatting';

export type TargetState = 'no-language' | 'loading' | 'no-source-hash' | 'ready';

export type PaneText = PassageSide & {
    name: string;
    title: string;
    passages: Passages;
    onTitle: (value: string) => void;
    onPassage: (index: number, html: string) => void;
    conflict?: Omit<ComponentProps<typeof ConflictNotice>, 'heading'>;
};

const titleClass = (editable: boolean) =>
    `mt-1 w-full rounded-lg border px-3 py-2 text-base font-medium ${editable ? 'border-gray-300 bg-white' : 'border-gray-200 bg-gray-100 text-gray-600'}`;

/**
 * The source beside its translation, passage against passage. There is one of each editor:
 * a narrow screen, or "source only" and "target only", hide a column with CSS.
 */
export default function TranslationPanes({
    entity,
    itemName,
    source,
    target,
    targetState,
    conflictCalled,
    onConflictShown,
    deliveryLevel,
    mobilePane,
    desktopPane,
    showSourcePlayer,
    showTargetPlayer,
    mediaTracks,
    registry,
    canOpenSubtitles,
    onOpenSubtitles,
    onManageMedia,
}: {
    entity: TranslationEntityChoice;
    /** The item being translated, for example "Session 3". */
    itemName: string;
    source: PaneText;
    target: PaneText;
    targetState: TargetState;
    /** A command was refused for a conflict: bring it into view and to the keyboard. */
    conflictCalled: boolean;
    onConflictShown: () => void;
    deliveryLevel: string | undefined;
    mobilePane: MobilePane;
    desktopPane: DesktopPane;
    showSourcePlayer: boolean;
    showTargetPlayer: boolean;
    mediaTracks: CourseMediaTrack[];
    registry: ContentLanguage[];
    canOpenSubtitles: boolean;
    onOpenSubtitles: () => void;
    /** Only for somebody who may manage the course's media. */
    onManageMedia?: () => void;
}) {
    const sectionRef = useRef<HTMLElement>(null);
    useEffect(() => {
        if (!conflictCalled) return;
        const notice = sectionRef.current?.querySelector<HTMLElement>('[role="alert"][tabindex]');
        notice?.scrollIntoView({ block: 'nearest' });
        notice?.focus({ preventScroll: true });
        onConflictShown();
    }, [conflictCalled, onConflictShown]);
    const both = desktopPane === 'both';
    const sourceCell = `${mobilePane === 'source' ? 'flex' : 'hidden'} ${desktopPane === 'target' ? 'lg:hidden' : 'lg:flex'} min-w-0 flex-col bg-gray-50/70 ${both ? 'lg:border-r lg:border-gray-200' : ''}`;
    const targetCell = `${mobilePane === 'target' ? 'flex' : 'hidden'} ${desktopPane === 'source' ? 'lg:hidden' : 'lg:flex'} min-w-0 flex-col bg-white`;
    const ready = targetState === 'ready';
    const count = Math.max(source.passages.list.length, target.passages.list.length, 1);
    const hasRecording =
        entity.type !== 'attachment' &&
        mediaTracks.some((track) => ['main', 'dub'].includes(track.role || ''));

    return (
        <section
            ref={sectionRef}
            className="hover-scrollbar min-h-0 min-w-0 flex-1 overflow-y-auto bg-gray-50/40"
            aria-label={__(
                'Aligned source and target editors with synchronized scrolling',
                'iarf-network',
            )}
        >
            {[source, target].map(
                (pane) =>
                    pane.conflict && (
                        <ConflictNotice
                            key={pane.language}
                            heading={pane.name}
                            {...pane.conflict}
                        />
                    ),
            )}
            <div className={`grid grid-cols-1 items-stretch ${both ? 'lg:grid-cols-2' : ''}`}>
                <div className={`${sourceCell} border-b border-b-gray-200 px-5 py-4 lg:px-6`}>
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <div className="text-xs font-bold uppercase tracking-wide text-gray-500">
                                {sprintf(
                                    /* translators: 1: source language name. */
                                    __('Source · %1$s', 'iarf-network'),
                                    source.name,
                                )}
                            </div>
                            <div
                                className={`mt-0.5 text-xs ${source.editable ? 'text-green-700' : 'text-gray-500'}`}
                            >
                                {source.editable
                                    ? __('Editable · saved automatically', 'iarf-network')
                                    : __('Read only', 'iarf-network')}
                            </div>
                        </div>
                        <span className="rounded bg-gray-200 px-2 py-1 text-[11px] font-bold uppercase text-gray-600">
                            {entity.kind}
                        </span>
                    </div>
                </div>
                <div className={`${targetCell} border-b border-gray-200 px-5 py-4 lg:px-6`}>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div className="text-xs font-bold uppercase tracking-wide text-primary">
                                {sprintf(
                                    /* translators: 1: target language name. */
                                    __('Target · %1$s', 'iarf-network'),
                                    targetState === 'no-language'
                                        ? __('Choose a language', 'iarf-network')
                                        : target.name,
                                )}
                            </div>
                            <div className="mt-0.5 text-xs text-gray-500">
                                {deliveryDescription(deliveryLevel)}
                            </div>
                        </div>
                        {canOpenSubtitles && (
                            <button
                                type="button"
                                onClick={onOpenSubtitles}
                                className="inline-flex flex-none items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-bold text-gray-700 shadow-sm hover:bg-gray-50"
                            >
                                <Icon name="film" /> {__('Subtitles & review', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>

                <div className={`${sourceCell} border-b border-b-gray-200 p-5 lg:p-6`}>
                    <label className="block text-sm font-bold text-gray-700">
                        {__('Source title', 'iarf-network')}
                        <input
                            lang={source.language}
                            dir={source.direction}
                            value={source.title}
                            onChange={(event) => source.onTitle(event.target.value)}
                            readOnly={!source.editable}
                            className={titleClass(source.editable)}
                        />
                    </label>
                </div>
                <div className={`${targetCell} border-b border-gray-200 p-5 lg:p-6`}>
                    {ready ? (
                        <label className="block text-sm font-bold text-gray-700">
                            {__('Translated title', 'iarf-network')}
                            <input
                                lang={target.language}
                                dir={target.direction}
                                value={target.title}
                                onChange={(event) => target.onTitle(event.target.value)}
                                readOnly={!target.editable}
                                className={titleClass(target.editable)}
                            />
                        </label>
                    ) : targetState === 'no-source-hash' ? (
                        <div
                            role="alert"
                            className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            {__(
                                'This item cannot be translated just now. Reload the page, or ask the person who invited you.',
                                'iarf-network',
                            )}
                        </div>
                    ) : (
                        <div className="rounded-xl border border-dashed border-gray-200 p-4 text-sm text-gray-500">
                            {targetState === 'loading'
                                ? __('Loading translation…', 'iarf-network')
                                : __(
                                      'Add a target language in the language management panel.',
                                      'iarf-network',
                                  )}
                        </div>
                    )}
                </div>

                {Array.from({ length: count }, (_, index) => {
                    const from = source.passages.list[index];
                    const into = target.passages.list[index];
                    const kind = passageKind(from?.html || into?.html || '');
                    // An editor lives as long as its passage: never handed to another item.
                    const sourceKey = from?.id ?? blankId(source.passages.owner, index);
                    const targetKey = into?.id ?? blankId(target.passages.owner, index);
                    return (
                        <Fragment key={`description-${index}`}>
                            <section className={`${sourceCell} border-b border-b-gray-200 p-4`}>
                                <DescriptionPassage
                                    key={sourceKey}
                                    side="source"
                                    text={source}
                                    kind={kind}
                                    number={index + 1}
                                    itemName={itemName}
                                    html={from?.html || ''}
                                    onChange={(html) => source.onPassage(index, html)}
                                />
                            </section>
                            <section className={`${targetCell} border-b border-gray-200 p-4`}>
                                {ready && (
                                    <DescriptionPassage
                                        key={targetKey}
                                        side="target"
                                        text={target}
                                        kind={kind}
                                        number={index + 1}
                                        itemName={itemName}
                                        html={into?.html || ''}
                                        onChange={(html) => target.onPassage(index, html)}
                                    />
                                )}
                            </section>
                        </Fragment>
                    );
                })}

                <div className={`${sourceCell} p-5 lg:p-6`}>
                    {hasRecording && showSourcePlayer && (
                        <RecordingPreview
                            entity={entity}
                            title={source.title}
                            sourceLanguage={source.language}
                            pageLanguage={source.language}
                            mediaTracks={mediaTracks}
                            registry={registry}
                        />
                    )}
                    {entity.type === 'attachment' && entity.downloadUrl && (
                        <a
                            href={entity.downloadUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-2 self-start rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-primary hover:bg-blue-50"
                        >
                            <Icon name="download" /> {__('Open source material', 'iarf-network')}
                        </a>
                    )}
                </div>
                <div className={`${targetCell} p-5 lg:p-6`}>
                    {hasRecording && showTargetPlayer && targetState !== 'no-language' && (
                        <RecordingPreview
                            learner
                            targetName={target.name}
                            onManageMedia={onManageMedia}
                            entity={entity}
                            title={target.title || source.title}
                            sourceLanguage={source.language}
                            pageLanguage={target.language}
                            mediaTracks={mediaTracks}
                            registry={registry}
                        />
                    )}
                </div>
            </div>
        </section>
    );
}
