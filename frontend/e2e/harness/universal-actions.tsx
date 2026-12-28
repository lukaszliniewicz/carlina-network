import React, { Suspense, useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
// Same stylesheet order the apps ship (see main.tsx): appearance tokens,
// then the app stylesheet, then the shell chrome.
import '../../src/shared/appearance/appearance.css';
import '../../src/index.css';
import '../../src/styles/network-shell-chrome.css';
import UniversalFloatingActionLauncher from '../../src/features/messaging/components/UniversalFloatingActionLauncher';
import QuickMessagesWidgetLoaderBoundary from '../../src/features/messaging/components/QuickMessagesWidgetLoaderBoundary';
import { useQuickMessagesWidgetLoader } from '../../src/features/messaging/components/useQuickMessagesWidgetLoader';
import {
  installChunkRecovery,
  isChunkLoadError,
  loadChunkWithRecovery,
  requestUserInitiatedChunkRecovery,
} from '../../src/shared/utils/chunkRecovery';
import FeedbackHost from '../../src/shared/feedback/FeedbackHost';
import { toast } from '../../src/shared/feedback/toast';

installChunkRecovery();

type TranslateRequest = {
  action?: string;
  source?: string;
  version?: number;
};

type WidgetHarnessProps = {
  onClose: () => void;
  onReady: () => void;
};

function ReadyWidget({ onClose, onReady }: WidgetHarnessProps) {
  useEffect(() => {
    onReady();
  }, [onReady]);

  return (
    <div>
      <output data-testid="widget-committed">ready</output>
      <button type="button" data-testid="close-widget" onClick={onClose}>Close widget</button>
    </div>
  );
}

const createReadyWidget = () => React.lazy(async () => ({ default: ReadyWidget }));
const createPendingWidget = () => React.lazy(
  () => new Promise<{ default: typeof ReadyWidget }>(() => {}),
);
const createFailingWidget = () => React.lazy(async () => {
  throw new Error('Intentional universal-launcher lazy widget failure');
});
const createChunkRetryWidget = () => React.lazy(
  () => loadChunkWithRecovery(() => import('./chunk-retry-widget')),
);

type WidgetMode = 'ready' | 'pending' | 'failing' | 'chunk-retry';

function Harness() {
  const [widgetMode, setWidgetMode] = useState<WidgetMode>(() => (
    new URLSearchParams(window.location.search).get('chunk-retry') === '1'
      ? 'chunk-retry'
      : 'ready'
  ));
  const createWidget = useCallback(() => {
    if (widgetMode === 'pending') return createPendingWidget();
    if (widgetMode === 'failing') return createFailingWidget();
    if (widgetMode === 'chunk-retry') return createChunkRetryWidget();
    return createReadyWidget();
  }, [widgetMode]);
  const {
    loadState,
    requestOpen,
    close,
    closeFromWidget,
    handleLoadFailure,
    markReady,
    isLoading,
    isReady,
    Widget,
    chunkRecoveryRequired,
  } = useQuickMessagesWidgetLoader(createWidget);
  const [translateRequest, setTranslateRequest] = useState<TranslateRequest | null>(null);
  const [launcherVisible, setLauncherVisible] = useState(true);
  const [updateToastState, setUpdateToastState] = useState('none');

  const openMessages = useCallback(() => {
    requestOpen({ threadId: null, userId: null });
  }, [requestOpen]);

  useEffect(() => {
    const recordTranslateRequest = (event: Event) => {
      setTranslateRequest((event as CustomEvent<TranslateRequest>).detail || null);
    };
    document.addEventListener('iarf-translate-request', recordTranslateRequest);
    return () => document.removeEventListener('iarf-translate-request', recordTranslateRequest);
  }, []);

  const enableTranslator = () => {
    document.documentElement.setAttribute('data-iarf-translate-available', '1');
    document.documentElement.setAttribute('data-iarf-translate-state', 'ready');
  };

  const reset = () => {
    document.documentElement.setAttribute('data-iarf-translate-available', '0');
    document.documentElement.setAttribute('data-iarf-translate-state', 'unavailable');
    close();
    setWidgetMode('ready');
    setTranslateRequest(null);
    setLauncherVisible(true);
    setUpdateToastState('none');
    toast.dismiss('pwa-update');
  };

  const showUpdateToast = () => {
    setUpdateToastState('shown');
    toast.show({
      id: 'pwa-update',
      kind: 'info',
      title: 'Update available',
      message: 'A fresh version is ready.',
      duration: null,
      placement: 'top',
      action: {
        label: 'Reload',
        onClick: () => {
          setUpdateToastState('reload');
        },
      },
      secondaryAction: {
        label: 'Later',
        onClick: () => {},
      },
      onDismiss: () => {
        setUpdateToastState((current) => (current === 'reload' ? current : 'dismissed'));
      },
    });
  };

  const selectPending = () => {
    close();
    setWidgetMode('pending');
  };

  const selectFailing = () => {
    close();
    setWidgetMode('failing');
  };

  const selectReady = () => {
    setWidgetMode('ready');
  };

  const selectChunkRetry = () => {
    close();
    setWidgetMode('chunk-retry');
  };

  const handleWidgetError = useCallback((error: Error, componentStack: string) => {
    handleLoadFailure(isChunkLoadError(error, componentStack));
  }, [handleLoadFailure]);

  const recoverMessages = useCallback(() => {
    requestUserInitiatedChunkRecovery();
  }, []);

  const messageState = isReady ? 'open' : loadState;

  return (
    <main className="iarf-network" data-iarf-appearance="v1" data-testid="universal-actions-harness">
      <button type="button" data-testid="enable-translate" onClick={enableTranslator}>
        Enable translation
      </button>
      <button type="button" data-testid="reset-actions" onClick={reset}>
        Reset actions
      </button>
      <button type="button" data-testid="set-pending-widget" onClick={selectPending}>
        Use pending widget
      </button>
      <button type="button" data-testid="set-failing-widget" onClick={selectFailing}>
        Use failing widget
      </button>
      <button type="button" data-testid="set-ready-widget" onClick={selectReady}>
        Use ready widget
      </button>
      <button type="button" data-testid="set-chunk-retry-widget" onClick={selectChunkRetry}>
        Use chunk retry widget
      </button>
      <button type="button" data-testid="show-update-toast" onClick={showUpdateToast}>
        Show update toast
      </button>
      <button
        type="button"
        data-testid="dismiss-update-toast"
        onClick={() => toast.dismiss('pwa-update')}
      >
        Dismiss update toast
      </button>
      <button
        type="button"
        data-testid="toggle-launcher"
        onClick={() => setLauncherVisible((visible) => !visible)}
      >
        Toggle launcher
      </button>
      <output data-testid="update-toast-state">{updateToastState}</output>
      <output data-testid="messages-state">{messageState}</output>
      <output data-testid="messages-recovery-state">
        {chunkRecoveryRequired ? 'required' : 'not-required'}
      </output>
      <output data-testid="translate-request">
        {translateRequest ? JSON.stringify(translateRequest) : 'none'}
      </output>
      {launcherVisible && (
        <UniversalFloatingActionLauncher
          unreadCount={2}
          messagesOpen={isReady}
          messagesLoading={isLoading}
          messagesRecoveryRequired={chunkRecoveryRequired}
          onOpenMessages={openMessages}
          onRecoverMessages={recoverMessages}
          onRequestCloseMessages={close}
        />
      )}
      <FeedbackHost />
      {loadState !== 'idle' && (
        <QuickMessagesWidgetLoaderBoundary onError={handleWidgetError}>
          <Suspense fallback={null}>
            <Widget onClose={closeFromWidget} onReady={markReady} />
          </Suspense>
        </QuickMessagesWidgetLoaderBoundary>
      )}
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<Harness />);
