import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { videoServiceName } from '@/shared/utils/videoService';
import { displayLocale } from '@/shared/i18n/locale';
import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import api, { downloadMeetingIcs, getCourse } from '@/api';
import { toast } from '@/shared/feedback';
import SchedulingPollCard from '@/features/polls/components/SchedulingPollCard';
import RecommendationCard from './RecommendationCard';
import TaskBoardActivityCard from './TaskBoardActivityCard';
import Icon from './Icon';
import SafeHtml from './SafeHtml';
import ActivityAttachments from '@/features/activity/components/ActivityAttachments';
import type { GroupMeeting, MeetingArtifact } from '@/api';
import type { Activity, Course } from '@/types';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import { resolveCatalogueCardImage } from '@/features/lms/utils/catalogueImage';
import { htmlToPlainText } from '@/shared/utils/plainText';

// The name a link to a video service has in the card: the service's name, or an online meeting.
const joinServiceLabel = (url: string) => {
    const service = videoServiceName(url);
    return service
        ? sprintf(
              /* translators: %s: the video service of the meeting link, such as Zoom or Teams. */
              __('Join %s', 'iarf-network'),
              service,
          )
        : __('Join online meeting', 'iarf-network');
};

type RenderedValue = string | { rendered?: string } | null | undefined;

type ActivityMeeting = Partial<GroupMeeting> & {
    group_slug?: string;
    artifacts?: MeetingArtifact[];
};

interface ActivityCardActivity extends Activity {
    iarf_meeting_id?: number | string;
    meeting?: ActivityMeeting;
    shared_activity?: ActivityCardActivity | ActivityCardActivity[];
}

interface WordPressMediaSize {
    source_url?: string;
}

interface WordPressFeaturedMedia {
    source_url?: string;
    media_details?: {
        sizes?: {
            large?: WordPressMediaSize;
            medium_large?: WordPressMediaSize;
            medium?: WordPressMediaSize;
        };
    };
}

interface WordPressPost {
    title?: RenderedValue;
    excerpt?: RenderedValue;
    link?: string;
    date?: string;
    _embedded?: {
        'wp:featuredmedia'?: WordPressFeaturedMedia[];
    };
}

interface ActivityCardProps {
    activity: ActivityCardActivity;
}

export default function ActivityCardFactory({ activity }: ActivityCardProps) {
    const [isExpanded, setIsExpanded] = useState(false);
    const objectId = Number(activity.secondary_item_id || 0);

    switch (activity.type) {
        case 'new_recommendation':
            return <RecommendationCard libraryItemId={objectId} />;

        case 'new_scheduling_poll':
            return (
                <SchedulingPollCard pollId={objectId} groupSlug={activity.group_slug || 'all'} />
            );

        case 'new_group_meeting':
            return <MeetingActivityCard activity={activity} />;

        case 'pandatask_board_activity': {
            const groupId = Number(activity.item_id || activity.primary_item_id || 0);
            return <TaskBoardActivityCard groupId={groupId} groupSlug={activity.group_slug} />;
        }

        case 'new_blog_post':
            return <WPPostActivityCard activity={activity} />;

        case 'new_course':
            return <CourseActivityCard activity={activity} />;

        case 'activity_share': {
            const original = Array.isArray(activity.shared_activity)
                ? activity.shared_activity[0]
                : activity.shared_activity;
            if (!original || !original.id) {
                return (
                    <div className="p-4 border border-gray-200 rounded-xl bg-gray-50 text-gray-500 italic mt-3 text-sm">
                        {__('This post has been deleted or is unavailable.', 'iarf-network')}
                    </div>
                );
            }

            const authorName = original.user_name || __('A user', 'iarf-network');
            const avatarUrl = original.user_avatar?.thumb || '';
            const dateStr = original.date || original.date_recorded;
            const dateShort = dateStr
                ? new Date(dateStr).toLocaleString(displayLocale(), {
                      dateStyle: 'short',
                      timeStyle: 'short',
                  })
                : '';

            let contentHtml = '';
            if (original.content && typeof original.content === 'object') {
                contentHtml = original.content.rendered || '';
            } else if (typeof original.content === 'string') {
                contentHtml = original.content;
            }

            const rawText = htmlToPlainText(contentHtml);
            const isLong = rawText.length > 300;
            let excerpt = rawText;
            if (isLong && !isExpanded) {
                excerpt = rawText.substring(0, 300) + '...';
            }

            return (
                <div className="mt-3 border border-gray-200 rounded-xl overflow-hidden bg-white hover:border-gray-300 transition-colors">
                    <div className="flex items-center gap-2 p-4 pb-2">
                        <a
                            href={`${window.IARF_Settings?.app_root || '/network'}/activity/${original.id}`}
                            className="flex items-center gap-2 no-underline hover:opacity-80"
                        >
                            {avatarUrl ? (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={avatarUrl}
                                    className="w-5 h-5 rounded-full object-cover"
                                    alt=""
                                />
                            ) : (
                                <div className="w-5 h-5 rounded-full bg-gray-100 flex items-center justify-center text-gray-600">
                                    <Icon name="user" className="text-[10px]" />
                                </div>
                            )}
                            <span className="font-bold text-gray-900 text-sm hover:underline">
                                {authorName}
                            </span>
                        </a>
                        <span className="text-gray-500 text-xs">
                            ·{' '}
                            <a
                                href={`${window.IARF_Settings?.app_root || '/network'}/activity/${original.id}`}
                                className="hover:underline text-gray-500"
                            >
                                {dateShort}
                            </a>
                        </span>
                    </div>

                    <div className="px-4 pb-4">
                        {isExpanded ? (
                            <SafeHtml
                                as="div"
                                className="text-sm text-gray-800 leading-snug break-words prose prose-sm max-w-none"
                                html={contentHtml}
                            />
                        ) : (
                            <div className="text-sm text-gray-700 leading-snug break-words whitespace-pre-wrap">
                                {excerpt}
                            </div>
                        )}

                        {isLong && (
                            <button
                                onClick={(e) => {
                                    e.preventDefault();
                                    setIsExpanded(!isExpanded);
                                }}
                                className="mt-2 text-primary text-sm font-bold hover:underline"
                            >
                                {isExpanded
                                    ? __('Show less', 'iarf-network')
                                    : __('Show more', 'iarf-network')}
                            </button>
                        )}

                        <ActivityAttachments
                            attachments={original.iarf_attachments}
                            className={excerpt ? 'mt-3' : ''}
                        />
                    </div>
                </div>
            );
        }

        default:
            return null;
    }
}

const getRenderedHtml = (value: unknown) => {
    if (!value) return '';
    if (typeof value === 'string') return value;
    if (typeof value === 'object' && 'rendered' in value) {
        const rendered = value.rendered;
        return typeof rendered === 'string' ? rendered : '';
    }
    return '';
};

const truncateText = (text: string, maxLength = 220) => {
    if (!text || text.length <= maxLength) return text;
    return `${text.slice(0, maxLength).trim()}...`;
};

const extractPostAnchor = (activity: ActivityCardActivity) => {
    const sourceHtml = getRenderedHtml(activity.title) || activity.action || '';
    if (!sourceHtml || typeof document === 'undefined') {
        return { title: '', href: '' };
    }

    // A parsed document is inert: the markup's images are not loaded and its handlers do not run.
    const temp = new DOMParser().parseFromString(sourceHtml, 'text/html').body;
    const anchors = Array.from(temp.querySelectorAll('a'));
    const postAnchor =
        anchors.find((anchor) => {
            const href = anchor.getAttribute('href') || '';
            return !href.includes('/members/') && !href.includes('/groups/');
        }) || anchors[anchors.length - 1];

    return {
        title: postAnchor?.textContent?.trim() || '',
        href: postAnchor?.getAttribute('href') || '',
    };
};

const getFeaturedImage = (post: WordPressPost | undefined) => {
    const featured = post?._embedded?.['wp:featuredmedia']?.[0];
    if (!featured) return '';

    return (
        featured.media_details?.sizes?.large?.source_url ||
        featured.media_details?.sizes?.medium_large?.source_url ||
        featured.media_details?.sizes?.medium?.source_url ||
        featured.source_url ||
        ''
    );
};

function WPPostActivityCard({ activity }: ActivityCardProps) {
    const postId = Number(activity.secondary_item_id || 0);
    const fallbackAnchor = extractPostAnchor(activity);
    const contentText = truncateText(htmlToPlainText(getRenderedHtml(activity.content)), 240);

    const { data: post, isLoading } = useQuery<WordPressPost>({
        queryKey: ['wp-post-activity-card', postId],
        queryFn: () =>
            api
                .get<WordPressPost>(`wp/v2/posts/${postId}`, { params: { _embed: 1 } })
                .then((res) => res.data),
        enabled: postId > 0,
        staleTime: 300000,
        retry: 1,
    });

    const title =
        htmlToPlainText(getRenderedHtml(post?.title)) ||
        fallbackAnchor.title ||
        __('New post', 'iarf-network');
    const excerpt = truncateText(
        htmlToPlainText(getRenderedHtml(post?.excerpt)) || contentText,
        240,
    );
    const link =
        post?.link ||
        fallbackAnchor.href ||
        activity.link ||
        `${window.IARF_Settings?.app_root || '/network'}/activity/${activity.id}`;
    const imageUrl = getFeaturedImage(post);
    const postDate = post?.date
        ? new Date(post.date)
        : activity.date
          ? new Date(activity.date)
          : null;
    const dateLabel =
        postDate && !Number.isNaN(postDate.getTime())
            ? postDate.toLocaleDateString(displayLocale(), {
                  month: 'short',
                  day: 'numeric',
                  year: 'numeric',
              })
            : '';

    return (
        <div className="wp-post-activity-card mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-all hover:border-blue-200 hover:shadow-md">
            <div className="flex flex-col sm:flex-row">
                <a
                    href={link}
                    className={`relative flex min-h-[8rem] items-center justify-center overflow-hidden bg-blue-50 text-primary sm:w-44 sm:shrink-0 ${imageUrl ? '' : 'border-b border-blue-100 sm:border-b-0 sm:border-r'}`}
                    aria-label={sprintf(
                        /* translators: %s: title of the news post. */
                        __('Read %s', 'iarf-network'),
                        title,
                    )}
                >
                    {imageUrl ? (
                        <img
                            loading="lazy"
                            decoding="async"
                            src={imageUrl}
                            alt=""
                            className="h-full min-h-[8rem] w-full object-cover transition-transform duration-300 hover:scale-105"
                        />
                    ) : (
                        <div className="flex h-full w-full flex-col items-center justify-center gap-2 bg-gradient-to-br from-blue-50 via-white to-emerald-50 px-4 py-6 text-center">
                            <div className="flex h-12 w-12 items-center justify-center rounded-lg border border-blue-100 bg-white text-xl text-primary shadow-sm">
                                <Icon name="newspaper" />
                            </div>
                            <span className="text-[11px] font-bold uppercase tracking-wider text-blue-700">
                                {sprintf(
                                    /* translators: %s: short name of the organisation. */
                                    __('%s News', 'iarf-network'),
                                    networkShortName(),
                                )}
                            </span>
                        </div>
                    )}
                </a>

                <div className="flex min-w-0 flex-1 flex-col p-4 sm:p-5">
                    <div className="mb-2 flex flex-wrap items-center gap-2 text-[11px] font-bold uppercase tracking-wider">
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-blue-100 bg-blue-50 px-2.5 py-1 text-blue-700">
                            <Icon name="newspaper" className="text-[11px]" />
                            {__('Published Post', 'iarf-network')}
                        </span>
                        {dateLabel && <span className="text-gray-500">{dateLabel}</span>}
                        {isLoading && (
                            <span className="text-gray-500">
                                {__('Loading details...', 'iarf-network')}
                            </span>
                        )}
                    </div>

                    <a
                        href={link}
                        className="wp-post-activity-title text-lg font-bold leading-snug text-gray-900 transition-colors hover:text-primary hover:underline"
                    >
                        {title}
                    </a>

                    {excerpt && (
                        <p className="wp-post-activity-excerpt mt-2 text-sm leading-relaxed text-gray-600 line-clamp-3">
                            {excerpt}
                        </p>
                    )}

                    <div className="mt-4 flex flex-wrap items-center gap-3">
                        <a
                            href={link}
                            className="inline-flex items-center gap-2 rounded-lg bg-primary px-3 py-2 text-xs font-bold text-white shadow-sm transition-opacity hover:text-white hover:opacity-90"
                        >
                            {__('Read post', 'iarf-network')}
                            <Icon name="arrow-right" className="text-[10px]" />
                        </a>
                        <a
                            href={`${window.IARF_Settings?.app_root || '/network'}/activity/${activity.id}`}
                            className="inline-flex items-center gap-1.5 text-xs font-bold text-gray-500 transition-colors hover:text-primary hover:underline"
                        >
                            <Icon name="comment" />
                            {__('View discussion', 'iarf-network')}
                        </a>
                    </div>
                </div>
            </div>
        </div>
    );
}

function CourseActivityCard({ activity }: ActivityCardProps) {
    const courseId = Number(activity.secondary_item_id || 0);
    const appRoot = window.IARF_Settings?.app_root || '/network';
    const fallbackDescription = truncateText(
        htmlToPlainText(getRenderedHtml(activity.content)),
        260,
    );
    const { data: course, isLoading } = useQuery<Course>({
        queryKey: ['course-activity-card', courseId],
        queryFn: () => getCourse(courseId, undefined, { useSiteDefaultFallback: true }),
        enabled: courseId > 0,
        staleTime: 300000,
        retry: 1,
    });

    const title = course?.title || __('A new course has been published', 'iarf-network');
    const description = truncateText(
        htmlToPlainText(course?.description || '') || fallbackDescription,
        260,
    );
    const card = resolveCatalogueCardImage(course ?? null);
    const imageUrl = card.url;
    const link = course?.permalink || `${appRoot}/courses/${courseId}`;
    const instructor = course?.contributors?.find(
        (contributor) => contributor.role === 'instructor',
    );
    const instructorName =
        instructor?.display_name || instructor?.name || course?.instructor?.name || '';
    const instructorImage =
        instructor?.photo_url ||
        course?.instructor_image_override ||
        course?.instructor?.avatar ||
        '';

    return (
        <div className="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-all hover:border-emerald-200 hover:shadow-md">
            <div className="flex flex-col sm:flex-row">
                <a
                    href={link}
                    aria-label={sprintf(
                        /* translators: %s: title of the course. */
                        __('Open course: %s', 'iarf-network'),
                        title,
                    )}
                    className="relative flex min-h-[9rem] items-center justify-center overflow-hidden border-b border-emerald-100 bg-emerald-50 text-emerald-700 sm:w-52 sm:shrink-0 sm:border-b-0 sm:border-r"
                >
                    {imageUrl ? (
                        <img
                            loading="lazy"
                            decoding="async"
                            src={imageUrl}
                            style={{ objectPosition: coverObjectPosition(card.position) }}
                            alt={card.alt}
                            srcSet={card.srcset}
                            sizes={card.sizes}
                            onError={(event) => {
                                const image = event.currentTarget;
                                if (
                                    card.originalUrl &&
                                    image.dataset.originalFallback !== 'true' &&
                                    image.src !== card.originalUrl
                                ) {
                                    image.dataset.originalFallback = 'true';
                                    image.srcset = '';
                                    image.src = card.originalUrl;
                                }
                            }}
                            className="h-full min-h-[9rem] w-full object-cover transition-transform duration-300 hover:scale-105"
                        />
                    ) : (
                        <div className="flex h-full w-full flex-col items-center justify-center gap-2 bg-gradient-to-br from-emerald-50 via-white to-blue-50 p-6 text-center">
                            <span className="flex h-14 w-14 items-center justify-center rounded-xl border border-emerald-100 bg-white text-2xl text-emerald-600 shadow-sm">
                                <Icon name="graduation-cap" />
                            </span>
                            <span className="text-[11px] font-bold uppercase tracking-[0.16em] text-emerald-700">
                                {sprintf(
                                    /* translators: %s: short name of the organisation. */
                                    __('%s Learning', 'iarf-network'),
                                    networkShortName(),
                                )}
                            </span>
                        </div>
                    )}
                </a>

                <div className="flex min-w-0 flex-1 flex-col p-4 sm:p-5">
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-100 bg-emerald-50 px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-emerald-700">
                            <Icon name="graduation-cap" className="text-[11px]" />
                            {__('New course', 'iarf-network')}
                        </span>
                        {isLoading && (
                            <span className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                {__('Loading details...', 'iarf-network')}
                            </span>
                        )}
                    </div>

                    <a
                        href={link}
                        className="text-lg font-bold leading-snug text-gray-900 transition-colors hover:text-primary hover:underline"
                    >
                        {title}
                    </a>

                    {description && (
                        <p className="mt-2 line-clamp-3 text-sm leading-relaxed text-gray-600">
                            {description}
                        </p>
                    )}

                    <div className="mt-auto flex flex-wrap items-end justify-between gap-3 pt-4">
                        {instructorName ? (
                            <div className="flex min-w-0 items-center gap-2">
                                {instructorImage ? (
                                    <img
                                        loading="lazy"
                                        decoding="async"
                                        src={instructorImage}
                                        alt=""
                                        className="h-8 w-8 rounded-full border border-gray-200 object-cover"
                                    />
                                ) : (
                                    <span className="flex h-8 w-8 items-center justify-center rounded-full border border-gray-200 bg-gray-50 text-gray-500">
                                        <Icon name="user" />
                                    </span>
                                )}
                                <span className="min-w-0">
                                    <span className="block text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                        {__('Instructor', 'iarf-network')}
                                    </span>
                                    <span className="block truncate text-xs font-bold text-gray-700">
                                        {instructorName}
                                    </span>
                                </span>
                            </div>
                        ) : (
                            <span />
                        )}
                        <a
                            href={link}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-xs font-bold text-white shadow-sm transition-opacity hover:text-white hover:opacity-90"
                        >
                            {__('View course', 'iarf-network')}
                            <Icon name="arrow-right" className="text-[10px]" />
                        </a>
                    </div>
                </div>
            </div>
        </div>
    );
}

const getArtifactIcon = (kind: string) => {
    switch (kind) {
        case 'recording':
            return 'video';
        case 'agenda':
            return 'list-check';
        case 'minutes':
            return 'pen-to-square';
        case 'transcript':
            return 'audio-description';
        case 'package':
            return 'box-archive';
        case 'substantive':
            return 'file-shield';
        default:
            return 'file-lines';
    }
};

const kindLabels = (): Record<string, string> => ({
    agenda: __('Agenda', 'iarf-network'),
    minutes: __('Minutes', 'iarf-network'),
    transcript: __('Transcript', 'iarf-network'),
    recording: __('Recording', 'iarf-network'),
    package: __('Meeting Package', 'iarf-network'),
    substantive: __('Substantive', 'iarf-network'),
    other: __('Other', 'iarf-network'),
});

const googleCalendarTimestamp = (date: Date) => date.toISOString().replace(/[-:]|\.\d{3}/g, '');

const buildGoogleCalendarUrl = (meeting: ActivityMeeting, start: Date) => {
    const durationMinutes = Math.max(1, Number(meeting.duration_minutes || 60));
    const end = new Date(start.getTime() + durationMinutes * 60_000);
    const params = new URLSearchParams({
        action: 'TEMPLATE',
        text:
            meeting.title ||
            sprintf(
                /* translators: %s: short name of the organisation. */
                __('%s meeting', 'iarf-network'),
                networkShortName(),
            ),
        dates: `${googleCalendarTimestamp(start)}/${googleCalendarTimestamp(end)}`,
        details: htmlToPlainText(meeting.description || ''),
        location: meeting.zoom_join_url || '',
    });
    return `https://calendar.google.com/calendar/render?${params.toString()}`;
};

function MeetingActivityCard({ activity }: ActivityCardProps) {
    const [documentsOpen, setDocumentsOpen] = useState(false);
    const meeting = activity.meeting || {};
    const meetingId = meeting.id || activity.iarf_meeting_id || activity.secondary_item_id;
    const groupSlug = meeting.group_slug || activity.group_slug;
    const groupId = meeting.group_id || activity.item_id || '0';
    const appRoot = window.IARF_Settings?.app_root || '/network';
    const link =
        groupSlug && meetingId
            ? `${appRoot}/groups/${groupSlug}/meetings/${meetingId}`
            : `${appRoot}/activity/${activity.id}`;
    const parsedDate = meeting.start_at ? new Date(meeting.start_at) : null;
    const date = parsedDate && !Number.isNaN(parsedDate.getTime()) ? parsedDate : null;
    const dateLabel = date
        ? date.toLocaleString(displayLocale(), { dateStyle: 'medium', timeStyle: 'short' })
        : '';
    const dateMonth = date ? date.toLocaleString(displayLocale(), { month: 'short' }) : '';
    const dateDay = date ? date.toLocaleString(displayLocale(), { day: 'numeric' }) : '';
    const dateTime = date
        ? date.toLocaleString(displayLocale(), { hour: 'numeric', minute: '2-digit' })
        : '';
    const hasPoll = Boolean(meeting.scheduling_poll_id);
    const pollOpen = hasPoll && (meeting.status === 'polling' || !meeting.start_at);
    const pollLink =
        pollOpen && groupSlug
            ? `${appRoot}/groups/${groupSlug}/meetings/${meetingId}/scheduling`
            : '';
    const allArtifacts = Array.isArray(meeting.artifacts) ? meeting.artifacts : [];
    const folderUrl =
        meeting.gdrive_folder_url ||
        (meeting.gdrive_folder_id
            ? `https://drive.google.com/drive/folders/${meeting.gdrive_folder_id}`
            : '');
    const announcementHtml = meeting.announcement || '';
    const descriptionHtml = meeting.description || '';
    // The artifact map below runs during render, so the labels must exist first.
    const labels = kindLabels();
    const documents = [
        ...(folderUrl
            ? [
                  {
                      id: 'meeting-folder',
                      title: __('Meeting folder', 'iarf-network'),
                      kind: 'folder',
                      url: folderUrl,
                      providerLabel: __('Google Drive', 'iarf-network'),
                  },
              ]
            : []),
        ...allArtifacts.map((artifact) => ({
            id: String(artifact.id),
            title:
                artifact.title ||
                artifact.file_name ||
                labels[artifact.kind] ||
                __('Meeting document', 'iarf-network'),
            kind: artifact.kind,
            url: artifact.provider === 'local' ? artifact.download_url || '' : artifact.url || '',
            providerLabel: labels[artifact.kind] || __('Document', 'iarf-network'),
        })),
    ];
    const datePanelLink = pollLink || link;
    const documentsId = `meeting-documents-${activity.id}`;
    const googleCalendarUrl = date ? buildGoogleCalendarUrl(meeting, date) : '';

    return (
        <>
            {announcementHtml && (
                <SafeHtml
                    as="div"
                    className="mt-3 text-sm leading-relaxed text-gray-800 prose prose-sm max-w-none"
                    html={announcementHtml}
                />
            )}
            <div className="meeting-activity-card border border-gray-200 rounded-xl bg-white shadow-sm mt-3 overflow-visible">
                <div className="flex flex-col items-stretch sm:flex-row">
                    <div className="flex-1 min-w-0 p-4">
                        <div className="flex flex-wrap items-center gap-2 mb-0.5">
                            <div className="text-xs font-bold text-blue-600 uppercase tracking-wider">
                                {__('Group Meeting', 'iarf-network')}
                            </div>
                        </div>
                        <a
                            href={link}
                            className="meeting-activity-title block font-bold text-gray-900 truncate hover:text-primary hover:underline"
                        >
                            {meeting.title || __('New meeting', 'iarf-network')}
                        </a>
                        {descriptionHtml && (
                            <SafeHtml
                                as="div"
                                className="meeting-activity-description mt-3 rounded-lg border border-blue-100 bg-blue-50/40 px-3 py-2 text-sm leading-relaxed text-gray-800 prose prose-sm max-w-none"
                                html={descriptionHtml}
                            />
                        )}
                        <div className="flex flex-wrap gap-x-4 gap-y-1 mt-3 text-sm text-gray-600">
                            {meeting.type_name && <span>{meeting.type_name}</span>}
                            {dateLabel ? (
                                <span>
                                    <Icon name="clock" className="mr-1 text-gray-400" />
                                    {dateLabel}
                                </span>
                            ) : pollOpen ? (
                                <a
                                    href={pollLink}
                                    className="inline-flex items-center gap-1 font-bold text-amber-700 hover:text-amber-800 hover:underline"
                                >
                                    <Icon name="square-poll-vertical" className="text-amber-500" />
                                    {__('Open scheduling poll', 'iarf-network')}
                                    <Icon name="arrow-right" className="text-[10px]" />
                                </a>
                            ) : null}
                            {meeting.duration_minutes ? (
                                <span>
                                    {sprintf(
                                        /* translators: %d: length of the meeting in minutes. */
                                        __('%d min', 'iarf-network'),
                                        meeting.duration_minutes,
                                    )}
                                </span>
                            ) : null}
                        </div>
                        {(dateLabel || documents.length > 0) && (
                            <div className="flex flex-wrap gap-2 mt-3">
                                {dateLabel && meetingId && (
                                    <details className="group relative">
                                        <summary className="inline-flex cursor-pointer list-none items-center gap-1 rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-xs font-bold text-gray-700 transition-colors hover:bg-gray-100 hover:text-primary [&::-webkit-details-marker]:hidden">
                                            <Icon
                                                name="calendar-plus"
                                                className="mr-0.5 text-gray-400"
                                            />
                                            {__('Add to calendar', 'iarf-network')}
                                            <Icon
                                                name="chevron-down"
                                                className="ml-0.5 text-[9px] transition-transform group-open:rotate-180"
                                            />
                                        </summary>
                                        <div className="absolute left-0 top-full z-[120] mt-1.5 min-w-52 overflow-hidden rounded-xl border border-gray-200 bg-white p-1.5 shadow-xl">
                                            <a
                                                href={googleCalendarUrl}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="flex items-center gap-2 rounded-lg px-3 py-2 text-xs font-bold text-gray-700 hover:bg-blue-50 hover:text-primary"
                                            >
                                                <Icon name="calendar" className="text-primary" />
                                                {__('Google Calendar', 'iarf-network')}
                                            </a>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    void downloadMeetingIcs(
                                                        groupId,
                                                        meetingId,
                                                        `${meeting.title || 'meeting'}.ics`,
                                                    ).catch(() =>
                                                        toast.error(
                                                            __(
                                                                'Could not download the calendar file.',
                                                                'iarf-network',
                                                            ),
                                                        ),
                                                    );
                                                }}
                                                className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-xs font-bold text-gray-700 hover:bg-blue-50 hover:text-primary"
                                            >
                                                <Icon name="download" className="text-primary" />
                                                {__('Download ICS', 'iarf-network')}
                                            </button>
                                        </div>
                                    </details>
                                )}
                                {documents.length > 0 && (
                                    <button
                                        type="button"
                                        onClick={() => setDocumentsOpen((previous) => !previous)}
                                        className="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-xs font-bold text-gray-700 transition-colors hover:bg-gray-100 hover:text-primary"
                                        aria-expanded={documentsOpen}
                                        aria-controls={documentsId}
                                    >
                                        <Icon name="folder-open" className="text-gray-400" />
                                        {__('Documents', 'iarf-network')}
                                        <span className="text-xs text-gray-500">
                                            {documents.length}
                                        </span>
                                        <Icon
                                            name={documentsOpen ? 'chevron-up' : 'chevron-down'}
                                            className="text-[9px]"
                                        />
                                    </button>
                                )}
                            </div>
                        )}
                        {documentsOpen && documents.length > 0 && (
                            <div
                                id={documentsId}
                                className="meeting-activity-documents mt-3 overflow-hidden rounded-lg border border-gray-200 bg-gray-50/70"
                            >
                                <div className="border-b border-gray-200 px-3 py-2 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                    {__('Documents', 'iarf-network')}
                                </div>
                                <ul className="m-0 list-none divide-y divide-gray-200 p-0">
                                    {documents.map((document) => {
                                        const content = (
                                            <>
                                                <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md border border-gray-200 bg-white text-gray-500">
                                                    <Icon
                                                        name={
                                                            document.kind === 'folder'
                                                                ? 'folder-open'
                                                                : getArtifactIcon(document.kind)
                                                        }
                                                    />
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-xs font-bold text-gray-800">
                                                        {document.title}
                                                    </span>
                                                    <span className="block text-xs text-gray-500">
                                                        {document.providerLabel}
                                                    </span>
                                                </span>
                                                {document.url && (
                                                    <Icon
                                                        name="arrow-up-right-from-square"
                                                        className="text-[10px] text-gray-400"
                                                    />
                                                )}
                                            </>
                                        );

                                        return (
                                            <li key={document.id} className="m-0 list-none p-0">
                                                {document.url ? (
                                                    <a
                                                        href={document.url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="meeting-activity-document-link flex items-center gap-2.5 px-3 py-2.5 transition-colors hover:bg-white hover:text-primary"
                                                    >
                                                        {content}
                                                    </a>
                                                ) : (
                                                    <div className="flex items-center gap-2.5 px-3 py-2.5">
                                                        {content}
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        )}
                    </div>
                    <div
                        className="meeting-activity-date-panel flex w-full shrink-0 self-stretch flex-row items-center justify-center overflow-hidden rounded-b-xl px-4 py-3 text-center text-white sm:order-first sm:w-32 sm:flex-col sm:rounded-b-none sm:rounded-l-xl sm:px-2 sm:py-4"
                        style={{ backgroundColor: meeting.type_color || '#246FBD' }}
                    >
                        <a
                            href={datePanelLink}
                            aria-label={
                                pollOpen
                                    ? __('Open scheduling poll', 'iarf-network')
                                    : sprintf(
                                          /* translators: %s: title of the meeting. */
                                          __('Open %s', 'iarf-network'),
                                          meeting.title || __('meeting', 'iarf-network'),
                                      )
                            }
                            className="meeting-activity-date-link flex flex-1 flex-row items-center justify-center gap-2 text-white transition-opacity hover:text-white hover:opacity-90 sm:flex-col sm:gap-0"
                        >
                            {dateLabel ? (
                                <>
                                    <span className="text-xs font-bold uppercase tracking-[0.18em] opacity-90">
                                        {dateMonth}
                                    </span>
                                    <span className="my-0 font-heading text-3xl font-bold leading-none sm:my-1 sm:text-4xl">
                                        {dateDay}
                                    </span>
                                    <span className="text-xs font-bold leading-tight opacity-90">
                                        {dateTime}
                                    </span>
                                </>
                            ) : (
                                <>
                                    <Icon
                                        name={pollOpen ? 'square-poll-vertical' : 'calendar-plus'}
                                        className="text-2xl sm:mb-2"
                                    />
                                    <span className="text-[11px] font-bold uppercase leading-tight tracking-wider">
                                        {pollOpen
                                            ? __('Vote for date', 'iarf-network')
                                            : __('Date TBD', 'iarf-network')}
                                    </span>
                                </>
                            )}
                        </a>
                        {meeting.zoom_join_url && (
                            <a
                                href={meeting.zoom_join_url}
                                target="_blank"
                                rel="noreferrer"
                                className="meeting-activity-zoom-link ml-3 inline-flex min-w-32 items-center justify-center gap-2 rounded-lg border border-white/70 bg-transparent px-3 py-3 text-sm font-bold leading-tight text-white transition-all hover:-translate-y-0.5 hover:bg-white/10 hover:text-white sm:ml-0 sm:mt-3 sm:w-full sm:min-w-0"
                                aria-label={joinServiceLabel(meeting.zoom_join_url)}
                            >
                                <Icon name="video" className="shrink-0 text-xl" />
                                <span className="flex flex-col items-center text-center">
                                    <span>{__('Join', 'iarf-network')}</span>
                                    <span>
                                        {videoServiceName(meeting.zoom_join_url) ||
                                            __('Join online meeting', 'iarf-network')}
                                    </span>
                                </span>
                            </a>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
