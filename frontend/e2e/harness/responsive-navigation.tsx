import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../src/index.css';
import ResponsiveNavigationMenu, { type ResponsiveNavigationItem } from '../../src/shared/components/ResponsiveNavigationMenu';
import ResponsiveSelectionBar from '../../src/shared/components/ResponsiveSelectionBar';

declare global {
  interface Window {
    __rerenderNavigationHarness?: () => void;
  }
}

const navigationItems = (): ResponsiveNavigationItem[] => [
  { id: 'home', label: 'Home', href: '/home', icon: 'house' },
  {
    id: 'resources',
    label: 'Resources',
    href: '/resources',
    icon: 'folder-open',
    children: [
      {
        id: 'policies',
        label: 'Policies',
        href: '/resources/policies',
        children: [
          { id: 'archive', label: 'Archive', href: '/resources/policies/archive' },
          { id: 'templates', label: 'Templates', href: '/resources/policies/templates' },
        ],
      },
      { id: 'handbook', label: 'Handbook', href: '/resources/handbook' },
    ],
  },
  {
    id: 'community',
    label: 'Community',
    kind: 'heading',
    children: [
      { id: 'explore', label: 'Explore', href: '/community/explore' },
      {
        id: 'teams',
        label: 'Teams',
        href: '/community/teams',
        children: [
          { id: 'design', label: 'Design', href: '/community/teams/design' },
          { id: 'engineering', label: 'Engineering', href: '/community/teams/engineering' },
        ],
      },
    ],
  },
  { id: 'members', label: 'Members', href: '/members', icon: 'users' },
  { id: 'events', label: 'Events', href: '/events', icon: 'calendar' },
  { id: 'meetings', label: 'Meetings', href: '/meetings', icon: 'video' },
  { id: 'documents', label: 'Documents', href: '/documents', icon: 'file-lines' },
  { id: 'polls', label: 'Polls', href: '/polls', icon: 'square-poll-vertical' },
  { id: 'tasks', label: 'Tasks', href: '/tasks', icon: 'list-check' },
  { id: 'library', label: 'Library', href: '/library', icon: 'book-open' },
  { id: 'email', label: 'Email', href: '/email', icon: 'envelope' },
  { id: 'manage', label: 'Manage', href: '/manage', icon: 'gear' },
  { id: 'disabled', label: 'Unavailable', href: '/unavailable', disabled: true },
];

function ResponsiveNavigationHarness() {
  const [activeId, setActiveId] = useState('archive');
  const [lastNavigation, setLastNavigation] = useState('none');
  const [frameWidth, setFrameWidth] = useState(1100);
  const [bottomEdge, setBottomEdge] = useState(false);
  const [choice, setChoice] = useState('catalog');
  const [renderVersion, setRenderVersion] = useState(0);

  useEffect(() => {
    window.__rerenderNavigationHarness = () => setRenderVersion(value => value + 1);
    return () => { delete window.__rerenderNavigationHarness; };
  }, []);

  const items = navigationItems();
  const frameStyle = bottomEdge
    ? { position: 'fixed' as const, insetInline: 16, bottom: 8, width: frameWidth, maxWidth: 'calc(100vw - 32px)' }
    : { width: frameWidth, maxWidth: '100%' };

  return (
    <main data-render-version={renderVersion} className="iarf-network min-h-screen bg-slate-100 p-4 text-gray-900">
      <div className="mb-5 flex flex-wrap gap-2">
        <button type="button" onClick={() => { setBottomEdge(false); setFrameWidth(1100); }}>Wide</button>
        <button type="button" onClick={() => { setBottomEdge(false); setFrameWidth(360); }}>Narrow</button>
        <button type="button" onClick={() => { setBottomEdge(false); setFrameWidth(190); }}>Tiny</button>
        <button type="button" onClick={() => { setBottomEdge(true); setFrameWidth(360); }}>Bottom edge</button>
      </div>

      <output data-testid="last-navigation" className="mb-4 block">{lastNavigation}</output>
      <section data-testid="navigation-frame" style={frameStyle} className="rounded-xl border border-gray-200 bg-white px-2">
        <ResponsiveNavigationMenu
          items={items}
          activeId={activeId}
          ariaLabel="Group sections"
          moreLabel="More"
          onNavigate={(event, item) => {
            event.preventDefault();
            setActiveId(item.id);
            setLastNavigation(item.id);
          }}
        />
      </section>

      {!bottomEdge && (
        <section className="mt-16 w-[22rem] max-w-full rounded-xl border border-gray-200 bg-white px-2">
          <ResponsiveSelectionBar
            activeId={choice}
            ariaLabel="Catalog sections"
            moreLabel="More"
            items={[
              { id: 'catalog', label: 'Catalog', onSelect: () => setChoice('catalog') },
              { id: 'learning', label: 'My Learning', onSelect: () => setChoice('learning') },
              { id: 'instructor', label: 'Instructor / Leader', onSelect: () => setChoice('instructor') },
              { id: 'languages', label: 'Languages', onSelect: () => setChoice('languages') },
            ]}
          />
          <output data-testid="catalog-choice" className="block p-4">{choice}</output>
        </section>
      )}
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<ResponsiveNavigationHarness />);
