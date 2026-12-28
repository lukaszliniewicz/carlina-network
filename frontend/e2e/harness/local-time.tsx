import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../src/index.css';
import LocalTimeEditorDialog from '../../src/shared/time/LocalTimeEditorDialog';
import type { LocalTimeContent } from '../../src/shared/time/localTime';

function LocalTimeDialogHarness() {
  const [dialogOpen, setDialogOpen] = useState(true);
  const [outerSubmitCount, setOuterSubmitCount] = useState(0);
  const [savedTime, setSavedTime] = useState<LocalTimeContent | null>(null);

  return (
    <main className="iarf-network min-h-screen bg-slate-100 p-8">
      <form
        data-testid="post-editor"
        className="mx-auto max-w-2xl rounded-2xl bg-white p-6 shadow"
        onSubmit={(event) => {
          event.preventDefault();
          setOuterSubmitCount((count) => count + 1);
        }}
      >
        <h1 className="text-xl font-bold">Post editor modal</h1>
        <p data-testid="composer-state">Composer open</p>
        <p>
          Outer submits: <output data-testid="outer-submit-count">{outerSubmitCount}</output>
        </p>
        {savedTime && (
          <p data-testid="saved-time">
            Inserted {savedTime.sourceLocal} {savedTime.sourceTimezone}
          </p>
        )}

        {dialogOpen && (
          <LocalTimeEditorDialog
            onSave={(content) => {
              setSavedTime(content);
              setDialogOpen(false);
            }}
            onClose={() => setDialogOpen(false)}
          />
        )}
      </form>
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<LocalTimeDialogHarness />);
