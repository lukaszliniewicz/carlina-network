import QuickMessagesWidget from './QuickMessagesWidget';

type QuickMessagesWidgetShellHostProps = {
    initialThreadId?: number | string | null;
    initialNewToId?: string | null;
    onClose?: () => void;
    onReady?: () => void;
};

export default function QuickMessagesWidgetShellHost(props: QuickMessagesWidgetShellHostProps) {
    return <QuickMessagesWidget {...props} />;
}
