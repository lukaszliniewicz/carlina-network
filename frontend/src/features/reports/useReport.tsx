import { Suspense, useState, type ReactNode } from 'react';
import { ReportDialog } from './lazyReportDialog';

export interface ReportTarget {
    type: 'post' | 'reply' | 'message' | 'member';
    id: number;
    /** A post or a reply in a group: the people who run the group read the report too. */
    inGroup?: boolean;
}

const settings = window.IARF_Settings;

/** Members can report what somebody else wrote; visitors and the author cannot. */
export const mayReport = (authorId: number): boolean =>
    Number(settings?.user_id) > 0 &&
    String(settings?.approval_status || 'approved') === 'approved' &&
    authorId > 0 &&
    authorId !== Number(settings?.user_id);

/** A way to open the report dialog, and the dialog to place anywhere in the page. */
export default function useReport(target: ReportTarget): {
    startReport: () => void;
    reportDialog: ReactNode;
} {
    const [open, setOpen] = useState(false);
    return {
        startReport: () => setOpen(true),
        reportDialog: open && (
            <Suspense fallback={null}>
                <ReportDialog target={target} onClose={() => setOpen(false)} />
            </Suspense>
        ),
    };
}
