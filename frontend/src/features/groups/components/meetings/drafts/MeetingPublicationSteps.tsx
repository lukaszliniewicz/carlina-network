import type { MeetingPublicationReceipt } from '@/api/meetingDrafts';
import { confirmDialog } from '@/shared/feedback';
import { formatList } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';

type Step = NonNullable<MeetingPublicationReceipt['steps']>[number];

// Steps that are not listed on their own: the reminders update and the parts of a folder's path.
const NOT_LISTED = /^(changed|drive_hierarchy_\d+)$/;

/** The plain name of a publication step. A step this screen does not know is called another step. */
function publicationStepName(key: string): string {
    if (key === 'zoom') return __('Zoom meeting', 'iarf-network');
    if (key === 'drive_folder') return __('Folder for the documents', 'iarf-network');
    if (key === 'agenda') return __('Agenda', 'iarf-network');
    if (key === 'activity') return __('Post in the group', 'iarf-network');
    if (key === 'calendar') return __('Calendar entry', 'iarf-network');
    const artifact = /^artifact_(\d+)$/.exec(key);
    if (artifact)
        return sprintf(
            /* translators: %d: the number of a document of the meeting, counted from 1 in the order the documents were added. */
            __('Document %d', 'iarf-network'),
            Number(artifact[1]) + 1,
        );
    return __('Another step', 'iarf-network');
}

// Done steps that made something outside the Network: stopping the publication leaves these in place.
const LEFT_IN_PLACE = /^(zoom|agenda|drive_folder|artifact_\d+)$/;

function stepSentence(step: Step, name: string): string {
    if (step.state === 'done')
        return sprintf(
            /* translators: %s: the name of a step of a meeting publication, such as "Zoom meeting". */
            __('%s: done.', 'iarf-network'),
            name,
        );
    if (step.state === 'started')
        return sprintf(
            /* translators: %s: the name of a step of a meeting publication that began and may or may not have finished. */
            __('%s: started, but it is not known whether it finished.', 'iarf-network'),
            name,
        );
    return sprintf(
        /* translators: %s: the name of a step of a meeting publication that has not begun. */
        __('%s: not started.', 'iarf-network'),
        name,
    );
}

interface Props {
    receipt: MeetingPublicationReceipt;
    busy: boolean;
    onResume: () => void;
    onAbandon: () => void;
}

/** What an interrupted publication has done, and the two ways on. Each way asks first. */
export function MeetingPublicationSteps({ receipt, busy, onResume, onAbandon }: Props) {
    const steps = (receipt.steps ?? []).filter((step) => !NOT_LISTED.test(step.key));
    const leftInPlace = steps
        .filter((step) => step.state === 'done' && LEFT_IN_PLACE.test(step.key))
        .map((step) => publicationStepName(step.key));
    const resume = async () => {
        const confirmed = await confirmDialog({
            title: __('Try again from here?', 'iarf-network'),
            message: __(
                'The interrupted step runs again and the publication carries on. If that step had already worked before the problem, something may now exist twice, such as a second folder or meeting.',
                'iarf-network',
            ),
            confirmLabel: __('Try again from here', 'iarf-network'),
        });
        if (confirmed) onResume();
    };
    const abandon = async () => {
        const confirmed = await confirmDialog({
            title: __('Stop and go back to the draft?', 'iarf-network'),
            message: leftInPlace.length
                ? sprintf(
                      /* translators: %s: a list of things a publication made that stay where they are, such as "Zoom meeting and Folder for the documents". */
                      __(
                          'What this publication made is removed where that is possible. These stay where they are: %s.',
                          'iarf-network',
                      ),
                      formatList(leftInPlace),
                  )
                : __(
                      'What this publication made is removed where that is possible.',
                      'iarf-network',
                  ),
            confirmLabel: __('Stop and go back to the draft', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) onAbandon();
    };
    return (
        <>
            {steps.length > 0 && (
                <ul className="space-y-1 text-sm text-meeting-body">
                    {steps.map((step) => (
                        <li key={step.key}>{stepSentence(step, publicationStepName(step.key))}</li>
                    ))}
                </ul>
            )}
            {receipt.can_resolve && (
                <div className="flex flex-wrap gap-3">
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => void resume()}
                        className="px-3 py-2 rounded-lg border border-meeting-outline text-meeting-body font-bold"
                    >
                        {__('Try again from here', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => void abandon()}
                        className="px-3 py-2 rounded-lg border border-meeting-outline text-meeting-body font-bold"
                    >
                        {__('Stop and go back to the draft', 'iarf-network')}
                    </button>
                </div>
            )}
        </>
    );
}
