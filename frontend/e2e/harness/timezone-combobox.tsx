import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../src/index.css';
import TimezoneCombobox from '../../src/shared/components/TimezoneCombobox';

function TimezoneComboboxHarness() {
  const [timezone, setTimezone] = useState('UTC');

  return (
    <main className="iarf-network min-h-[1400px] bg-slate-100 p-8">
      <section
        data-testid="clipping-card"
        className="mx-auto h-36 max-w-md overflow-hidden rounded-xl bg-white p-5 shadow"
      >
        <TimezoneCombobox
          label="Meeting timezone"
          value={timezone}
          onChange={setTimezone}
          description="Search by city or IANA timezone."
          required
        />
      </section>
      <output data-testid="committed-timezone" className="mx-auto mt-8 block max-w-md">
        {timezone}
      </output>
      <div className="mx-auto mt-96 max-w-md">
        <TimezoneCombobox
          label="Locked timezone"
          value="Europe/Warsaw"
          onChange={() => undefined}
          disabled
          description="The open scheduling poll owns this timezone."
        />
      </div>
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<TimezoneComboboxHarness />);
