import { useEffect } from 'react';
import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import {
    getAttendance,
    removeAttendance,
    saveAttendance,
    type Attendance,
    type AttendanceAnswer,
    type GatheringKind,
} from '@/api/attendance';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorCode, getCodedErrorMessage } from '@/shared/utils/errors';
import { isRefused } from '@/shared/utils/isRefused';

/** What the windows show of the gathering itself, whose date is out of date once it has moved. */
const GATHERING_QUERIES = [
    'group-meeting',
    'group-meetings',
    'personal-meeting',
    'member-planned-meetings',
    'group-events',
    'personal-calendar',
];

const refreshGathering = (queryClient: QueryClient) => {
    for (const name of GATHERING_QUERIES) {
        void queryClient.invalidateQueries({ queryKey: [name] });
    }
};

/**
 * `hasMoved` says whether a start of the gathering differs from the one the window shows. The window's own data is then
 * read again.
 */
export function useAttendance(
    kind: GatheringKind,
    id: number,
    hasMoved: (startAt: string) => boolean,
) {
    const queryClient = useQueryClient();
    const queryKey = ['attendance', kind, id];
    const query = useQuery({
        queryKey,
        queryFn: ({ signal }) => getAttendance(kind, id, signal),
        staleTime: 30_000,
        retry: (failures, error) => !isRefused(error) && failures < 2,
    });
    const change = useMutation({
        // The chosen answer again takes it back.
        mutationFn: ({ answer, startAt }: { answer: AttendanceAnswer | null; startAt: string }) =>
            answer ? saveAttendance(kind, id, answer, startAt) : removeAttendance(kind, id),
        onMutate: () => queryClient.cancelQueries({ queryKey }),
        onSuccess: (saved: Attendance) => queryClient.setQueryData(queryKey, saved),
        onError: (error) => {
            toast.error(
                getCodedErrorMessage(error, __('Your answer was not saved.', 'iarf-network'), {
                    attendance_moved: __(
                        'The time has changed. Please look at the new time and answer again.',
                        'iarf-network',
                    ),
                    attendance_closed: __(
                        'Your answer was not saved, because it has already started or was cancelled.',
                        'iarf-network',
                    ),
                }),
            );
            if (getApiErrorCode(error) === undefined) return;
            void queryClient.invalidateQueries({ queryKey });
            refreshGathering(queryClient);
        },
    });
    const moved = Boolean(query.data && hasMoved(query.data.start_at));
    useEffect(() => {
        if (moved) refreshGathering(queryClient);
    }, [moved, queryClient]);
    return { query, change, moved };
}
