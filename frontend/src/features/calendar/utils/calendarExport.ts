import type { PersonalCalendarExport } from '@/api/calendar';

export const downloadIcsFile = (calendarExport: PersonalCalendarExport) => {
    const blob = new Blob([calendarExport.content], {
        type: calendarExport.mime_type || 'text/calendar;charset=utf-8',
    });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = calendarExport.filename || 'iarf-network-calendar.ics';
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 0);
};
