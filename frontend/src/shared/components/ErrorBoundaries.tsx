import { Component, type ErrorInfo, type ReactNode } from 'react';
import ProductState from '@/shared/components/ProductState';
import { __ } from '@/shared/i18n/wordpress';
import { isChunkLoadError, recoverFromChunkError } from '@/shared/utils/chunkRecovery';

interface ErrorBoundaryProps {
    children: ReactNode;
    /** When this changes, an error from the previous page is cleared, so that the new page is shown. */
    resetKey?: string;
}

interface ErrorBoundaryState {
    hasError: boolean;
    chunkError: boolean;
}

export class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
    constructor(props: ErrorBoundaryProps) {
        super(props);
        this.state = { hasError: false, chunkError: false };
    }
    static getDerivedStateFromError(error: Error) {
        return { hasError: true, chunkError: isChunkLoadError(error) };
    }
    componentDidCatch(error: Error, errorInfo: ErrorInfo) {
        console.error('App Error:', error, errorInfo);
        if (isChunkLoadError(error, errorInfo.componentStack || '')) {
            if (!this.state.chunkError) this.setState({ chunkError: true });
            void recoverFromChunkError(error).catch(() => undefined);
        }
    }
    componentDidUpdate(previousProps: ErrorBoundaryProps) {
        if (this.state.hasError && previousProps.resetKey !== this.props.resetKey) {
            // eslint-disable-next-line @eslint-react/no-set-state-in-component-did-update -- runs once per new page: clearing the error ends the condition.
            this.setState({ hasError: false, chunkError: false });
        }
    }
    render() {
        if (this.state.hasError) {
            if (this.state.chunkError) {
                return (
                    <ProductState
                        kind="error"
                        title={__('The latest app files could not be loaded', 'iarf-network')}
                        message={__(
                            'A fresh copy was requested automatically. If this message remains, reload once more to retry the download.',
                            'iarf-network',
                        )}
                        live="assertive"
                        actions={
                            <button
                                type="button"
                                className="rounded-lg bg-primary px-5 py-2.5 font-bold text-white"
                                onClick={() => window.location.reload()}
                            >
                                {__('Reload fresh copy', 'iarf-network')}
                            </button>
                        }
                    />
                );
            }
            return (
                <ProductState
                    kind="error"
                    title={__('Something went wrong', 'iarf-network')}
                    message={__(
                        'This part of the Network could not be loaded. You can try again without losing your account data.',
                        'iarf-network',
                    )}
                    live="assertive"
                    actions={
                        <>
                            <button
                                type="button"
                                className="rounded-lg bg-primary px-5 py-2.5 font-bold text-white"
                                onClick={() =>
                                    this.setState({ hasError: false, chunkError: false })
                                }
                            >
                                {__('Try again', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                className="rounded-lg border border-gray-300 px-5 py-2.5 font-bold text-primary"
                                onClick={() => window.location.reload()}
                            >
                                {__('Reload page', 'iarf-network')}
                            </button>
                        </>
                    }
                />
            );
        }
        return this.props.children;
    }
}

/**
 * The last resort around each root. It uses neither the router nor the app's own parts, so that
 * it still shows when one of them is what failed.
 */
export class RootErrorBoundary extends Component<{ children: ReactNode }, { hasError: boolean }> {
    state = { hasError: false };
    static getDerivedStateFromError() {
        return { hasError: true };
    }
    componentDidCatch(error: Error, errorInfo: ErrorInfo) {
        console.error('Network root error:', error, errorInfo);
    }
    render() {
        if (!this.state.hasError) return this.props.children;
        return (
            <div role="alert" className="mx-auto max-w-md p-6 text-center">
                <h2 className="text-lg font-bold">{__('Something went wrong', 'iarf-network')}</h2>
                <p className="mt-2">
                    {__(
                        'The Network could not be shown. Reload the page to try again.',
                        'iarf-network',
                    )}
                </p>
                <button
                    type="button"
                    className="mt-4 rounded-lg bg-primary px-5 py-2.5 font-bold text-white"
                    onClick={() => window.location.reload()}
                >
                    {__('Reload page', 'iarf-network')}
                </button>
            </div>
        );
    }
}

/** An optional part that fails is left out, and the rest of the page keeps working. */
export class SilentErrorBoundary extends Component<{ children: ReactNode }, { hasError: boolean }> {
    state = { hasError: false };
    static getDerivedStateFromError() {
        return { hasError: true };
    }
    componentDidCatch(error: Error, errorInfo: ErrorInfo) {
        console.error('Optional part of the Network failed:', error, errorInfo);
    }
    render() {
        return this.state.hasError ? null : this.props.children;
    }
}
