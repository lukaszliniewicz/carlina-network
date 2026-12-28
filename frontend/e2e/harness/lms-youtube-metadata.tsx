import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../src/index.css';
import YouTubeMetadataFields from '../../src/features/lms/pages/CourseWizard/components/YouTubeMetadataFields';

function Harness() {
  const [title, setTitle] = useState('Freedom of conscience — 30 August 2026');
  const [description, setDescription] = useState('A session with Ada Example on the Eightfold Path.');

  return (
    <main className="iarf-network min-h-screen bg-slate-100 p-4 sm:p-8">
      <section className="mx-auto max-w-2xl rounded-xl bg-white p-4 shadow-sm sm:p-6" data-testid="lms-youtube-metadata">
        <h1 className="mb-4 text-xl font-bold text-gray-900">New recording upload</h1>
        <YouTubeMetadataFields
          title={title}
          description={description}
          onTitleChange={setTitle}
          onDescriptionChange={setDescription}
        />
      </section>
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<Harness />);
