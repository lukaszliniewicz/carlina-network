import type { CourseRefusal } from '@/types';

/** A site's reason for a refusal, as text. The words lead to its page when it names a web address. */
export default function CourseRefusalText({
    refusal: { message, link },
}: {
    refusal: CourseRefusal;
}) {
    return link && /^https?:\/\//i.test(link) ? (
        <a href={link} className="font-bold text-primary underline">
            {message}
        </a>
    ) : (
        <>{message}</>
    );
}
