import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/responsive-navigation.html');
});

test('renders hierarchy as disclosures and destinations as real links', async ({ page }) => {
  const navigation = page.getByRole('navigation', { name: 'Group sections' });
  const resources = navigation.getByRole('button', { name: 'Resources' });

  await expect(navigation.getByRole('link', { name: 'Archive' })).toHaveCount(0);
  await resources.click();

  const resourcesPanel = page.locator(`#${await resources.getAttribute('aria-controls')}`);
  await expect(resourcesPanel.locator('a[href="/resources"]')).toHaveAccessibleName('Overview');
  await expect(resourcesPanel.getByRole('link', { name: 'Archive' })).toHaveAttribute('href', '/resources/policies/archive');
  await resourcesPanel.getByRole('link', { name: 'Archive' }).click();
  await expect(page.getByTestId('last-navigation')).toHaveText('archive');
  await expect(resources).toHaveAttribute('aria-expanded', 'false');

  const community = navigation.getByRole('button', { name: 'Community' });
  await community.click();
  const communityPanel = page.locator(`#${await community.getAttribute('aria-controls')}`);
  await expect(communityPanel.getByRole('link', { name: 'Overview' })).toHaveCount(0);
  await expect(communityPanel.getByRole('link', { name: 'Explore' })).toHaveAttribute('href', '/community/explore');

  const teams = communityPanel.getByRole('button', { name: 'Teams' });
  await teams.click();
  await expect(communityPanel.getByRole('link', { name: 'Design' })).toBeVisible();
  await communityPanel.getByRole('link', { name: 'Design' }).focus();
  await page.keyboard.press('Escape');
  await expect(communityPanel.getByRole('link', { name: 'Design' })).toHaveCount(0);
  await expect(teams).toBeFocused();
});

test('resets list chrome and keeps root dropdowns outside the horizontal rail hit-testable', async ({ page }) => {
  const navigation = page.getByRole('navigation', { name: 'Group sections' });
  const resources = navigation.getByRole('button', { name: 'Resources' });
  await resources.click();
  const resourcesPanel = page.locator(`#${await resources.getAttribute('aria-controls')}`);
  await expect(resourcesPanel).toBeVisible();

  const listStyles = await navigation.locator('ul, li').evaluateAll(elements => elements.map(element => {
    const style = getComputedStyle(element);
    return {
      tagName: element.tagName,
      listStyleType: style.listStyleType,
      marginTop: style.marginTop,
      marginBottom: style.marginBottom,
      paddingInlineStart: style.paddingInlineStart,
    };
  }));
  expect(listStyles).not.toHaveLength(0);
  for (const style of listStyles) {
    expect(style.listStyleType).toBe('none');
    // Nested menus space their items with space-y-1, so only the list element itself must be reset.
    if (style.tagName === 'UL') {
      expect(style.marginTop).toBe('0px');
      expect(style.marginBottom).toBe('0px');
      expect(style.paddingInlineStart).toBe('0px');
    }
  }

  const layout = await resourcesPanel.evaluate(element => {
    const target = element.querySelector<HTMLAnchorElement>('a[href="/resources/policies/archive"]');
    if (!target) return null;
    const panel = element.getBoundingClientRect();
    const targetBox = target.getBoundingClientRect();
    const hit = document.elementFromPoint(targetBox.left + (targetBox.width / 2), targetBox.top + (targetBox.height / 2));
    const navigationBox = element.closest('nav')?.getBoundingClientRect();
    return {
      panelBottom: panel.bottom,
      panelLeft: panel.left,
      panelRight: panel.right,
      navigationBottom: navigationBox?.bottom ?? 0,
      targetHit: hit === target || target.contains(hit),
      viewportWidth: window.innerWidth,
    };
  });
  expect(layout).not.toBeNull();
  expect(layout!.targetHit).toBe(true);
  expect(layout!.panelBottom).toBeGreaterThan(layout!.navigationBottom);
  expect(layout!.panelLeft).toBeGreaterThanOrEqual(15);
  expect(layout!.panelRight).toBeLessThanOrEqual(layout!.viewportWidth - 15);
});

test('keeps branches intact in overflow and promotes the active root', async ({ page }) => {
  await page.getByRole('button', { name: 'Narrow' }).click();
  const navigation = page.getByRole('navigation', { name: 'Group sections' });
  const resources = navigation.getByRole('button', { name: 'Resources' });
  await expect(resources).toBeVisible();
  await expect(navigation.getByRole('link', { name: 'Archive' })).toHaveCount(0);

  const more = navigation.getByRole('button', { name: 'More' });
  await more.click();
  const morePanel = page.locator(`#${await more.getAttribute('aria-controls')}`);
  await expect(morePanel.getByText('Community', { exact: true })).toBeVisible();
  await expect(morePanel.getByRole('link', { name: 'Explore' })).toBeVisible();

  const panelMetrics = await morePanel.evaluate(element => ({
    bottom: element.getBoundingClientRect().bottom,
    clientHeight: element.clientHeight,
    scrollHeight: element.scrollHeight,
  }));
  expect(panelMetrics.bottom).toBeLessThanOrEqual((await page.evaluate(() => window.innerHeight)) - 15);
  expect(panelMetrics.scrollHeight).toBeGreaterThan(panelMetrics.clientHeight);

  await morePanel.getByRole('link', { name: 'Manage' }).click();
  await expect(page.getByTestId('last-navigation')).toHaveText('manage');
  await expect(navigation.getByRole('link', { name: 'Manage' })).toBeVisible();
});

test('preserves open state across equivalent rerenders and fits panels above the viewport edge', async ({ page }) => {
  const navigation = page.getByRole('navigation', { name: 'Group sections' });
  const resources = navigation.getByRole('button', { name: 'Resources' });
  await resources.click();
  await page.evaluate(() => window.__rerenderNavigationHarness?.());
  await expect(resources).toHaveAttribute('aria-expanded', 'true');

  await page.keyboard.press('Escape');
  await expect(resources).toBeFocused();
  await page.getByRole('button', { name: 'Bottom edge' }).click();
  const more = navigation.getByRole('button', { name: 'More' });
  await more.click();
  const panel = page.locator(`#${await more.getAttribute('aria-controls')}`);
  const triggerBox = await more.boundingBox();
  const panelBox = await panel.boundingBox();
  expect(triggerBox).not.toBeNull();
  expect(panelBox).not.toBeNull();
  expect(panelBox!.y + panelBox!.height).toBeLessThanOrEqual(triggerBox!.y);
  expect(panelBox!.x).toBeGreaterThanOrEqual(15);

  await page.keyboard.press('Escape');
  await expect(more).toBeFocused();
});

test('catalog scopes are an accessible choice group rather than incomplete tabs', async ({ page }) => {
  const choices = page.getByRole('group', { name: 'Catalog sections' });
  await expect(choices.getByRole('button', { name: 'Catalog' })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByRole('tab')).toHaveCount(0);

  const more = page.getByRole('button', { name: 'More' }).last();
  await more.click();
  await page.getByRole('group', { name: 'Catalog sections more choices' }).getByRole('button', { name: 'Languages' }).click();
  await expect(page.getByTestId('catalog-choice')).toHaveText('languages');
  await expect(page.getByRole('button', { name: 'Languages' })).toHaveAttribute('aria-pressed', 'true');
});
