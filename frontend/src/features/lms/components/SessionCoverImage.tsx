import { useState } from 'react';
import type { Course, CourseSyllabusItem } from '@/types';
import { hasDistinctSessionCover } from '../utils/sessionCoverImage';
import { coverObjectPosition } from '@/shared/media/coverPosition';

/** Optional authored imagery. Small screens keep the session outline text-only. */
export default function SessionCoverImage({
    session,
    course,
    presentation = 'schedule',
}: {
    session: CourseSyllabusItem;
    course: Course;
    presentation?: 'schedule' | 'outline';
}) {
    const [failedUrl, setFailedUrl] = useState('');
    const url = session.image_url;
    if (!url || failedUrl === url || !hasDistinctSessionCover(course, session)) return null;
    return (
        <picture
            className={`course-session-thumb ${presentation === 'outline' ? 'course-session-thumb--outline' : ''}`}
        >
            <source media="(min-width: 768px)" srcSet={session.image_srcset || url} sizes="76px" />
            <img
                src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs="
                alt=""
                width={session.image_width || undefined}
                height={session.image_height || undefined}
                loading="lazy"
                decoding="async"
                style={{
                    objectPosition: coverObjectPosition(session.image_position),
                    objectFit: 'cover',
                }}
                onError={() => setFailedUrl(url)}
            />
        </picture>
    );
}
