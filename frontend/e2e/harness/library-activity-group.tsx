import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import '../../src/index.css';
import ActivityContent from '../../src/features/activity/components/ActivityContent';
import ActivityHeader from '../../src/features/activity/components/ActivityHeader';
import type { Activity } from '../../src/types';

const itemTitle = (id: number): string => `Resource ${id}: ${[
  'Freedom of conscience: a practical field guide',
  'Interfaith cooperation and democratic resilience',
  'A recorded conversation on belief and public life',
][id % 3]}`;

const libraryActivity = (id: number): Activity => {
  const title = itemTitle(id);
  const href = `/library/item/resource-${id}`;
  const card = id === 50
    ? `
      <article class="overflow-hidden rounded-xl border border-blue-100 bg-white shadow-sm">
        <div class="flex flex-col gap-4 p-4 sm:flex-row">
          <div class="flex h-36 w-full shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-blue-100 to-indigo-100 text-5xl sm:w-28" aria-hidden="true">📚</div>
          <div class="flex min-w-0 flex-1 flex-col justify-center">
            <span class="mb-2 text-[10px] font-bold uppercase tracking-wider text-primary">New book</span>
            <h4 class="fl-bp-card-title"><a href="${href}" class="fl-bp-card-link text-xl font-bold leading-tight text-gray-900 hover:text-primary">${title}</a></h4>
            <p class="mt-2 text-sm leading-relaxed text-gray-600">A practical collection of case studies and tools for local communities.</p>
          </div>
        </div>
      </article>
    `
    : `<div class="fl-bp-card"><a href="${href}" class="fl-bp-card-thumb"><img src="/resource-${id}.jpg" alt="${title}"></a><div class="fl-bp-card-content"><h4 class="fl-bp-card-title"><a href="${href}" class="fl-bp-card-link">${title}</a></h4></div></div>`;

  return {
    id,
    user_id: 7,
    user_name: 'Alex (Al) Example',
    user_nicename: 'luke',
    type: id % 3 === 0 ? 'new_library_video' : 'new_library_book',
    action: `<a href="/network/members/luke">Alex (Al) Example</a> published a new library item`,
    title: `<a href="/network/members/luke">Alex (Al) Example</a> published a new library item`,
    content: { rendered: card },
    date: `2026-09-02T${String(8 + Math.floor(id / 10)).padStart(2, '0')}:${String(id % 60).padStart(2, '0')}:00`,
    date_recorded: `2026-09-02T${String(8 + Math.floor(id / 10)).padStart(2, '0')}:${String(id % 60).padStart(2, '0')}:00`,
  };
};

const activities = Array.from({ length: 50 }, (_, index) => libraryActivity(50 - index));
const latest = activities[0];

function Harness() {
  return (
    <MemoryRouter initialEntries={['/network/activity']}>
      <main className="iarf-network min-h-screen bg-gray-100 px-3 py-8 sm:px-6" data-iarf-app="network">
        <div className="mx-auto max-w-2xl">
          <div className="rounded-xl border border-gray-200 bg-white p-3 shadow-sm sm:p-6" data-testid="library-daily-summary">
            <ActivityHeader
              item={latest}
              avatarUrl=""
              topicLinkMode="relative"
              displayTitleHtml=""
              dateFormatted="Sep 2, 2026, 1:50 PM"
              isBumped={false}
              showGroupInfo={true}
              isPinned={false}
              libraryActivityCount={activities.length}
              ROOT="/network"
            />
            <div className="mt-2 sm:pl-16">
              <ActivityContent
                item={latest}
                isLibraryItem
                libraryActivityGroup={activities}
                isRichType={false}
                processedContentBlocks={[]}
                openLightbox={() => undefined}
                imageStyle="full"
                ROOT="/network"
              />
            </div>
          </div>
        </div>
      </main>
    </MemoryRouter>
  );
}

createRoot(document.getElementById('root')!).render(<Harness />);
