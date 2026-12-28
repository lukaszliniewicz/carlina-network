import { useId, useRef, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Link } from 'react-router';
import { acceptContactStatement } from '@/api';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { readContactFailure } from './contactErrors';
import { readStatement } from './contactRefusals';
import type { StatementToAccept } from './contactRefusals';
import { InlineNotice, quietLinkClass } from './contactUi';

/**
 * Shown instead of the contacts while the group asks its members to accept a statement and this
 * member has not accepted the current version. Accepting records the version that was on screen.
 * Whoever may change the settings gets a way to the statement itself, without accepting first.
 */
export default function StatementGate({
    groupId,
    initial,
    onAccepted,
    settingsPath,
}: {
    groupId: number;
    initial: StatementToAccept;
    onAccepted: () => Promise<unknown>;
    settingsPath?: string;
}) {
    const headingId = useId();
    const headingRef = useRef<HTMLHeadingElement | null>(null);
    const [shown, setShown] = useState(initial);
    const [changed, setChanged] = useState(false);
    const [failure, setFailure] = useState('');

    const accept = useMutation({
        mutationFn: async (version: number) => {
            await acceptContactStatement(groupId, version);
            await onAccepted();
        },
        onError: (error) => {
            const result = readContactFailure(
                error,
                __('Your acceptance could not be saved.', 'iarf-network'),
            );
            const next = result.code === 'contacts_statement_changed' && readStatement(result.data);
            if (next) {
                setShown(next);
                setChanged(true);
                setFailure('');
                headingRef.current?.focus();
                return;
            }
            setFailure(result.message);
        },
    });

    return (
        <section
            aria-labelledby={headingId}
            className="rounded-xl border border-gray-200 bg-white p-4 md:p-8"
        >
            <div className="max-w-prose space-y-4">
                <h2
                    id={headingId}
                    ref={headingRef}
                    tabIndex={-1}
                    className="text-xl font-semibold leading-snug text-gray-900 focus:outline-none"
                >
                    {__('Before you open this group’s contacts', 'iarf-network')}
                </h2>
                <p className="text-sm leading-relaxed text-gray-600">
                    {__(
                        'This group’s admins ask everyone who uses its contacts to read and accept how they are handled. You only need to do this once, and again if the statement changes.',
                        'iarf-network',
                    )}
                </p>
                {changed && (
                    <InlineNotice tone="warning">
                        {__(
                            'The statement changed while you were reading. Please read the new version.',
                            'iarf-network',
                        )}
                    </InlineNotice>
                )}
                <div className="whitespace-pre-line break-words rounded-lg border border-gray-200 p-4 text-base leading-relaxed text-gray-800 md:px-5">
                    {shown.statement}
                </div>
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                <div className="flex flex-col items-start gap-2 border-t border-gray-200 pt-4">
                    <div className="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <Button
                            variant="primary"
                            label={
                                accept.isPending
                                    ? __('Saving...', 'iarf-network')
                                    : __('I have read and accept this', 'iarf-network')
                            }
                            disabled={accept.isPending}
                            onClick={() => {
                                setFailure('');
                                accept.mutate(shown.version);
                            }}
                        />
                        {settingsPath && (
                            <Link to={settingsPath} className={`text-sm ${quietLinkClass}`}>
                                {__('Change the statement', 'iarf-network')}
                            </Link>
                        )}
                    </div>
                    <p className="text-xs leading-relaxed text-gray-500">
                        {__(
                            'Your acceptance is recorded with the date, and the group’s admins can see it. If anything here is unclear, ask a group admin before you accept.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>
        </section>
    );
}
