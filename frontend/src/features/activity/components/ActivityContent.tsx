import { __ } from '@/shared/i18n/wordpress';
import { Link, useNavigate } from 'react-router';
import {
    handleInternalNetworkLinkClick,
    rewriteLinks,
    type ActivityContentBlock,
} from './activityUtils';
import LikesSummary from './LikesSummary';
import ActivityAttachments, { PictureGroups } from './ActivityAttachments';
import { mediaIdentity } from '../utils/mediaIdentity';
import ActivityCardFactory from '@/shared/components/ActivityCardFactory';
import PollCard from '@/features/polls/components/PollCard';
import SafeHtml from '@/shared/components/SafeHtml';
import type { Activity, ActivityAttachment } from '@/types';
import LibraryActivityGroupList from './LibraryActivityGroupList';
import YouTubePlayer from './YouTubePlayer';
import { keywordTags } from '../utils/activityTags';

const contentBlockIdentity = (block: ActivityContentBlock): string => {
    if (block.id) return String(block.id);
    if (block.type === 'youtube') return `youtube:${block.videoId}`;
    if (block.type === 'collage') {
        return `collage:${block.images.map(mediaIdentity).filter(Boolean).join('|')}`;
    }
    return `${block.type || 'html'}:${block.content || ''}`;
};

interface ActivityContentProps {
    item: Activity;
    isLibraryItem: boolean;
    libraryActivityGroup?: Activity[];
    isRichType: boolean;
    processedContentBlocks: ActivityContentBlock[];
    bodyLanguage?: string;
    openLightbox: (images: ActivityAttachment[], index: number) => void;
    imageStyle: string;
    ROOT: string;
    /** Shows a poll without voting, for a course reader who may not take part. */
    readOnly?: boolean;
}

export default function ActivityContent({
    item,
    isLibraryItem,
    libraryActivityGroup = [],
    isRichType,
    processedContentBlocks,
    bodyLanguage,
    openLightbox,
    imageStyle,
    ROOT,
    readOnly = false,
}: ActivityContentProps) {
    const navigate = useNavigate();
    const tags = keywordTags(item.iarf_activity_tags);

    // RENDER CONTENT BLOCKS (Text + Collages + Videos)
    const renderContent = () => {
        return (
            <div
                lang={bodyLanguage}
                className={`mt-2 mb-4 text-sm break-words feed-img-${imageStyle}`}
            >
                {processedContentBlocks.map((block) => {
                    if (block.type === 'collage') {
                        return (
                            <PictureGroups
                                key={contentBlockIdentity(block)}
                                pictures={block.images}
                                openLightbox={openLightbox}
                            />
                        );
                    }
                    if (block.type === 'youtube') {
                        return (
                            <YouTubePlayer
                                key={contentBlockIdentity(block)}
                                videoId={block.videoId}
                            />
                        );
                    }
                    return (
                        <SafeHtml
                            as="div"
                            key={contentBlockIdentity(block)}
                            className="prose prose-sm max-w-none text-gray-800 break-words"
                            html={block.content}
                            // Keep manual click handler for orphan images not caught by parser (e.g. within complex HTML)
                            onClick={(e) => {
                                const target = e.target as HTMLImageElement;
                                if (target.tagName === 'IMG') {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    const mediaKind =
                                        target.dataset.iarfMediaKind === 'diagram' ||
                                        /\.svg(?:$|[?#])/i.test(target.src)
                                            ? 'diagram'
                                            : 'photo';
                                    openLightbox(
                                        [
                                            {
                                                url: target.src,
                                                original_url:
                                                    target.dataset.iarfViewerUrl || target.src,
                                                viewer_url:
                                                    target.dataset.iarfViewerUrl || target.src,
                                                download_url:
                                                    target.dataset.iarfDownloadUrl || target.src,
                                                media_kind: mediaKind,
                                                type:
                                                    mediaKind === 'diagram'
                                                        ? 'image/svg+xml'
                                                        : 'image/*',
                                                name: target.alt,
                                                caption: target.title,
                                            },
                                        ],
                                        0,
                                    );
                                    return;
                                }
                                handleInternalNetworkLinkClick(e, navigate);
                            }}
                        />
                    );
                })}
            </div>
        );
    };

    let rawContent = '';
    if (item.content && typeof item.content === 'object' && item.content.rendered) {
        rawContent = item.content.rendered;
    } else if (typeof item.content === 'string') {
        rawContent = item.content;
    }

    return (
        <>
            {isLibraryItem ? (
                <>
                    {libraryActivityGroup.length > 1 && (
                        <div className="mb-2 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                            {__('Latest addition', 'iarf-network')}
                        </div>
                    )}
                    <SafeHtml
                        as="div"
                        className="free-library-activity-wrapper mt-2 mb-4 leading-relaxed cursor-auto"
                        html={rewriteLinks(rawContent)}
                        onClick={(event) => handleInternalNetworkLinkClick(event, navigate)}
                    />
                    {libraryActivityGroup.length > 1 && (
                        <LibraryActivityGroupList activities={libraryActivityGroup.slice(1)} />
                    )}
                </>
            ) : (
                (!isRichType || item.type === 'activity_share') && renderContent()
            )}

            {!isRichType && (
                <ActivityAttachments
                    attachments={item.iarf_attachments}
                    openLightbox={openLightbox}
                />
            )}

            {isRichType && <ActivityCardFactory activity={item} />}

            {item.type === 'iarf_poll' && item.iarf_poll_id && (
                <PollCard pollId={item.iarf_poll_id} link={item.link} readOnly={readOnly} />
            )}

            {tags.length > 0 && (
                <div className="flex flex-wrap gap-2 mb-3">
                    {tags.map((tag) => (
                        <Link
                            key={tag}
                            to={`${ROOT}/activity?tag=${tag}`}
                            className="text-xs font-bold text-gray-500 bg-gray-100 px-2 py-0.5 rounded-full border border-gray-200 hover:bg-gray-200 cursor-pointer transition-colors"
                        >
                            #{tag}
                        </Link>
                    ))}
                </div>
            )}

            <div className="mb-3">
                <LikesSummary
                    count={item.favorite_count}
                    preview={item.favoriters_preview}
                    activityId={item.id}
                />
            </div>
        </>
    );
}
