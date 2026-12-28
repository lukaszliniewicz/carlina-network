import { useRef } from 'react';
import Button from '@/shared/components/ui/Button';
import Dialog from '@/shared/components/ui/Dialog';
import { __ } from '@/shared/i18n/wordpress';

/**
 * A certificate in the page. The frame allows no scripts, forms or new windows; it may still be
 * printed, and it is saved as the file the server named. A sandboxed frame refuses print() unless
 * allow-modals is set, so that keyword lets the print dialog open without letting the certificate
 * run code.
 */
export default function CertificateViewer({
    title,
    html,
    filename,
    onClose,
}: {
    title: string;
    html: string;
    filename: string;
    onClose: () => void;
}) {
    const frameRef = useRef<HTMLIFrameElement>(null);

    const print = () => {
        const frame = frameRef.current?.contentWindow;
        frame?.focus();
        frame?.print();
    };

    const download = () => {
        const url = URL.createObjectURL(new Blob([html], { type: 'text/html;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    };

    return (
        <Dialog
            title={title}
            onClose={onClose}
            size="xl"
            footer={
                <>
                    <Button variant="outline" onClick={print}>
                        {__('Print', 'iarf-network')}
                    </Button>
                    <Button variant="primary" onClick={download}>
                        {__('Download', 'iarf-network')}
                    </Button>
                </>
            }
        >
            <iframe
                ref={frameRef}
                title={title}
                sandbox="allow-same-origin allow-modals"
                srcDoc={html}
                className="block h-[70dvh] w-full border-0 bg-white"
            />
        </Dialog>
    );
}
