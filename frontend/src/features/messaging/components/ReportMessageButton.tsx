import useReport, { mayReport } from '@/features/reports/useReport';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

export default function ReportMessageButton({ id, senderId }: { id: number; senderId: number }) {
    const { startReport, reportDialog } = useReport({ type: 'message', id });
    if (!mayReport(senderId)) return null;
    return (
        <>
            <button
                type="button"
                onClick={startReport}
                aria-label={__('Report this message', 'iarf-network')}
                className="w-6 h-6 rounded-full text-gray-500 hover:text-red-500 hover:bg-gray-100 flex items-center justify-center !m-0 border-none bg-transparent outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
            >
                <Icon name="flag" className="text-[10px]" />
            </button>
            {reportDialog}
        </>
    );
}
