import assert from 'node:assert/strict';
import test from 'node:test';
import { createElement as h } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes, useResolvedPath } from 'react-router';
import { MEMBER_SUBPAGE_REDIRECTS } from '../src/features/directory/memberSubpageRedirects.ts';

// Navigate resolves its target as useResolvedPath does, inside the route that renders it.
const Target = ({ to }: { to: string }) => h('i', null, useResolvedPath(to).pathname);

const targetOf = (address: string) =>
    renderToStaticMarkup(
        h(
            MemoryRouter,
            { initialEntries: [address] },
            h(
                Routes,
                null,
                h(
                    Route,
                    { path: '/network/members/:slug' },
                    Object.entries(MEMBER_SUBPAGE_REDIRECTS).map(([path, to]) =>
                        h(Route, { key: path, path, element: h(Target, { to }) }),
                    ),
                ),
            ),
        ),
    );

test('the old friend requests address leads to the Friends tab', () => {
    for (const address of [
        '/network/members/ada/friends/requests',
        '/network/members/ada/friends/requests/',
    ]) {
        assert.equal(targetOf(address), '<i>/network/members/ada/friends</i>');
    }
});
