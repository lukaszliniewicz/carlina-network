import { useCallback, useEffect, useRef, useState } from 'react';
import { confirmDialog, toast } from '@/shared/feedback';
import type { CourseMediaUploadResponse } from '@/types';
import { claimPendingYoutube, youtubeRefusedMessage } from './youtubeUploadClaim';
import {
    nextYoutubeRecheckDelay,
    readYoutubeReceipt,
    saveYoutubeReceipt,
    youtubeReceiptKey,
    type PendingYoutubeUpload,
} from './youtubeUploadReceipt';
import { useYoutubeReceipt } from './useYoutubeReceipt';
import { __ } from '@/shared/i18n/wordpress';

// Applies a change only while the receipt is still the one that was checked, so a newer upload survives.
const updateIfSame = (
    key: string,
    checked: PendingYoutubeUpload,
    next: PendingYoutubeUpload | null,
) => {
    const stored = readYoutubeReceipt(key);
    if (
        stored?.library_version_id === checked.library_version_id &&
        stored.provider_ref === checked.provider_ref
    )
        saveYoutubeReceipt(key, next);
};

const clearIfSame = (key: string, checked: PendingYoutubeUpload) =>
    updateIfSame(key, checked, null);

interface YoutubeUploadNoticeProps {
    courseId: number;
    entityType: PendingYoutubeUpload['entity_type'];
    entityId: number;
    /** Receives the course once YouTube has finished and the video is linked. */
    onLinked?: (response: CourseMediaUploadResponse) => void;
}

/**
 * A YouTube video that an upload has sent and YouTube is still preparing. The page checks by itself
 * while it stays open, offers a check on demand, and lets the user discard the pending upload after
 * a question. Nothing shows when no upload is pending for this recording.
 */
export default function YoutubeUploadNotice({
    courseId,
    entityType,
    entityId,
    onLinked,
}: YoutubeUploadNoticeProps) {
    const key = youtubeReceiptKey(courseId, entityType, entityId);
    const receipt = useYoutubeReceipt(key);
    const [checking, setChecking] = useState(false);
    const [checkFailed, setCheckFailed] = useState(false);
    const mountedRef = useRef(false);
    const checkingRef = useRef(false);
    const linkedRef = useRef(onLinked);
    useEffect(() => {
        linkedRef.current = onLinked;
    });
    useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
        };
    }, []);

    // One check against YouTube. The result says whether automatic checks should go on.
    const check = useCallback(
        async (current: PendingYoutubeUpload): Promise<'waiting' | 'done'> => {
            if (checkingRef.current) return 'waiting';
            checkingRef.current = true;
            setChecking(true);
            setCheckFailed(false);
            try {
                const outcome = await claimPendingYoutube(current);
                if (!mountedRef.current) return 'done';
                if (outcome.state === 'claimed') {
                    clearIfSame(key, current);
                    toast.success(
                        __(
                            'YouTube finished processing. The recording is saved in the draft.',
                            'iarf-network',
                        ),
                    );
                    linkedRef.current?.(outcome.response);
                    return 'done';
                }
                if (outcome.state === 'refused') {
                    updateIfSame(key, current, { ...current, refused: true });
                    return 'done';
                }
                return 'waiting';
            } catch {
                if (mountedRef.current) setCheckFailed(true);
                return 'waiting';
            } finally {
                checkingRef.current = false;
                if (mountedRef.current) setChecking(false);
            }
        },
        [key],
    );

    // Automatic checks: thirty seconds after the upload, then once a minute, for ten minutes.
    useEffect(() => {
        if (!receipt || receipt.refused) return undefined;
        let checks = 0;
        let elapsed = 0;
        let stopped = false;
        let timer: number | undefined;
        const schedule = () => {
            const delay = nextYoutubeRecheckDelay(checks, elapsed);
            if (delay === null) return;
            timer = window.setTimeout(async () => {
                checks += 1;
                elapsed += delay;
                const next = await check(receipt);
                if (!stopped && next === 'waiting') schedule();
            }, delay);
        };
        schedule();
        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
    }, [receipt, check]);

    const discard = async (pending: PendingYoutubeUpload) => {
        const confirmed = await confirmDialog({
            title: __('Discard the pending YouTube upload?', 'iarf-network'),
            message: __(
                'The recording stays in the draft with the file you uploaded. The video stays on YouTube and is not linked to this recording.',
                'iarf-network',
            ),
            confirmLabel: __('Discard upload', 'iarf-network'),
            cancelLabel: __('Keep it', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) clearIfSame(key, pending);
    };

    if (!receipt) return null;
    const refused = receipt.refused === true;
    return (
        <div
            role="status"
            className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
        >
            {refused ? (
                <p>{youtubeRefusedMessage()}</p>
            ) : (
                <p>
                    {__(
                        'Uploaded. YouTube is still preparing the video. This page checks again by itself while it stays open.',
                        'iarf-network',
                    )}
                    {checkFailed
                        ? ` ${__('The last check could not reach YouTube.', 'iarf-network')}`
                        : ''}
                </p>
            )}
            <div className="mt-2 flex flex-wrap gap-4 font-semibold">
                {!refused && (
                    <button
                        type="button"
                        className="underline disabled:opacity-50"
                        disabled={checking}
                        onClick={() => void check(receipt)}
                    >
                        {checking
                            ? __('Checking YouTube…', 'iarf-network')
                            : __('Check again', 'iarf-network')}
                    </button>
                )}
                <button
                    type="button"
                    className="underline disabled:opacity-50"
                    disabled={checking}
                    onClick={() => void discard(receipt)}
                >
                    {__('Discard pending upload', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
