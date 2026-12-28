import { useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { openCourseShareLink } from '@/api/lms';
import { shareTokenFromHash } from './shareLinks';

/** `closed`: ended, withdrawn or mistyped. `failed`: it could not be asked about just now. */
export type ShareLinkStatus = 'none' | 'opening' | 'opened' | 'closed' | 'failed';

/**
 * Open the share link this page was reached by. The course is read once the answer is in, so a
 * visitor never sees the closed page first; the token then leaves the address bar.
 */
export function useOpenedShareLink(courseId: string | undefined): {
    shareLink: ShareLinkStatus;
    retryShareLink: () => void;
} {
    const location = useLocation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const arriving = shareTokenFromHash(location.hash);
    const [link, setLink] = useState<{ token: string; status: ShareLinkStatus; attempt: number }>({
        token: arriving,
        status: arriving ? 'opening' : 'none',
        attempt: 0,
    });
    // A link pasted over the open page changes nothing but the fragment.
    if (arriving && arriving !== link.token)
        setLink({ token: arriving, status: 'opening', attempt: 0 });

    useEffect(() => {
        if (!arriving) return;
        const { pathname, search, state } = location;
        navigate({ pathname, search }, { replace: true, state });
    }, [arriving, location, navigate]);

    const { token, attempt } = link;
    useEffect(() => {
        if (!token) return undefined;
        let current = true;
        void openCourseShareLink(token).then((status) => {
            if (!current) return;
            if (status === 'opened')
                void queryClient.invalidateQueries({ queryKey: ['lms-course', courseId] });
            setLink((held) => (held.token === token ? { ...held, status } : held));
        });
        return () => {
            current = false;
        };
        // The link is opened once, however the course's address settles afterwards.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [token, attempt]);

    return {
        shareLink: link.status,
        retryShareLink: () =>
            setLink((held) => ({ ...held, status: 'opening', attempt: held.attempt + 1 })),
    };
}
