import { Component, type ErrorInfo, type ReactNode } from 'react';

type QuickMessagesWidgetLoaderBoundaryProps = {
    children: ReactNode;
    onError: (error: Error, componentStack: string) => void;
};

type QuickMessagesWidgetLoaderBoundaryState = {
    hasError: boolean;
};

/**
 * A lazy widget failure must return control to the launcher: a silent Suspense
 * fallback alone would otherwise leave a permanently busy, unusable action.
 */
export default class QuickMessagesWidgetLoaderBoundary extends Component<
    QuickMessagesWidgetLoaderBoundaryProps,
    QuickMessagesWidgetLoaderBoundaryState
> {
    state: QuickMessagesWidgetLoaderBoundaryState = { hasError: false };

    static getDerivedStateFromError(): QuickMessagesWidgetLoaderBoundaryState {
        return { hasError: true };
    }

    componentDidCatch(error: Error, errorInfo: ErrorInfo) {
        this.props.onError(error, errorInfo.componentStack || '');
    }

    render() {
        if (this.state.hasError) return null;
        return this.props.children;
    }
}
