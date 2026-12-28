import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('Network module localizes actor-scoped saved-event endpoints', () => {
  const plugin = read('iarf-cal.php');
  assert.match(plugin, /rest_url\('iarf\/v1\/members\/me\/calendar'\)/);
  assert.match(plugin, /rest_url\('iarf\/v1\/members\/me\/calendar\/saved\/'\)/);
  assert.match(plugin, /iarf_network_saved_calendar_events/);
});

test('cards, list, carousel, and detail views expose one save control', () => {
  for (const file of [
    'src/js/modules/views/cards.js',
    'src/js/modules/views/list.js',
    'src/js/modules/views/carousel.js',
    'src/js/modules/event-details.js',
  ]) {
    assert.match(read(file), /renderSaveEventButton/, `${file} must render the shared save control`);
  }
  assert.match(read('src/js/modules/utils.js'), /aria-pressed/);
});

test('full and lightweight bundles handle idempotent save toggles', () => {
  assert.match(read('src/js/main.js'), /toggleSavedEvent/);
  assert.match(read('src/carousel.js'), /setEventSaved/);
  assert.match(read('src/js/modules/api.js'), /currentlySaved \? 'DELETE' : 'POST'/);
  assert.match(read('src/js/modules/utils.js'), /updateSavedEventState/);
  assert.match(read('src/scss/partials/_cards-view.scss'), /\.iarf-cal-save-btn\[aria-pressed="true"\]/);
  assert.match(read('src/scss/partials/_cards-view.scss'), /\.iarf-cal-save-btn:focus-visible/);
});

test('carousel exposes functional notify and export actions beside save', () => {
  const carouselView = read('src/js/modules/views/carousel.js');
  const lightweight = read('src/carousel.js');
  const cardsStyles = read('src/scss/partials/_cards-view.scss');
  const detailStyles = read('src/scss/partials/_single-event.scss');

  assert.match(carouselView, /iarf-cal-notification-btn/);
  assert.match(carouselView, /iarf-cal-export-btn/);
  assert.match(carouselView, /Export/);
  assert.match(lightweight, /api\.createNotification/);
  assert.match(lightweight, /showModal/);
  assert.match(cardsStyles, /\.iarf-cal-card-top-actions \.iarf-cal-save-btn/);
  assert.match(detailStyles, /\.iarf-cal-detail-hero-actions \.iarf-cal-save-btn/);
  assert.match(detailStyles, /min-height: 40px/);
});

test('carousel keeps the course destination in the primary image action only', () => {
  const carouselView = read('src/js/modules/views/carousel.js');

  assert.match(carouselView, /btnText = __\(\s*'Go to Course'/);
  assert.doesNotMatch(carouselView, /courseButtonHtml|>Go to course/);
  assert.match(read('src/js/modules/views/cards.js'), /courseButtonHtml/);
  assert.match(read('src/js/modules/views/list.js'), /courseButtonHtml/);
});

test('detail course actions compare the resolved primary destination', () => {
	const rendering = read(
		'includes/traits/trait-iarf-cal-rendering.php'
	);
	const detailModal = read('src/js/modules/event-details.js');
	const renderingActions = rendering.slice(
		rendering.indexOf('$has_reg ='),
		rendering.indexOf('</div>\n                </div>\n            </div>', rendering.indexOf('$has_reg ='))
	);

	assert.match(renderingActions, /\$primary_action_url = \$reg_url;/);
	assert.match(
		renderingActions,
		/\$primary_action_url !== \$event->course_link/
	);
	assert.match(
		renderingActions, /<a href=.*target="_blank" rel="noopener"/s);
	assert.doesNotMatch(renderingActions, /onclick=/);

	assert.match(detailModal, /const primaryActionUrl = regUrl;/);
	assert.match(
		detailModal,
		/primaryActionUrl !== mainEventData\.course_link/
	);
	assert.match(
		detailModal,
		/interactiveButtons \+= `<a href=.*target="_blank" rel="noopener"/s
	);
});

test('mobile activity cards add title-to-meta breathing room and hero overlays cover the image', () => {
	const activityStyles = read('assets/css/iarf-cal-activity.css');
	const responsiveStyles = read('src/scss/partials/_responsive.scss');

	assert.match(
		activityStyles,
		/@media \(max-width: 550px\)[\s\S]*?\.iarf-cal-bp-card-title \{\s*margin-bottom: 16px !important;/
	);
	assert.match(
		responsiveStyles,
		/\.iarf-cal-detail-hero-cover-details \{\s*inset: 0;/
	);
	assert.match(
		responsiveStyles,
		/\.iarf-cal-detail-hero-cover-details \{[\s\S]*?padding: 12px clamp\(118px, 46%, 230px\) 68px 16px;/
	);
});

test('event detail companion covers hero, sessions, contacts and dialog states', () => {
	const companion = read('assets/css/iarf-cal-appearance.css');
	for (const covered of [
		'.iarf-cal-detail-hero-wrapper',
		'.iarf-cal-detail-header-actions',
		'.iarf-cal-cover-date-ribbon',
		'.iarf-cal-detail-hero-actions .iarf-cal-primary-btn',
		'.iarf-cal-session-list-item',
		'.iarf-cal-sessions-info-box',
		'.iarf-cal-session-list-item.current-session',
		'#iarf-cal-sessions-container .iarf-cal-remove-session-btn',
		'.iarf-cal-organiser-chip',
		'.iarf-cal-private-event',
		'#iarf-cal-course-link-group',
		'.iarf-cal-contact-profile',
		'.iarf-cal-contact-name a',
		'.iarf-cal-contact-bio',
		'.iarf-cal-form-notice',
		'.iarf-cal-timezone-info',
		'.iarf-cal-modal-close',
		'.iarf-cal-submit-btn:disabled',
		'.iarf-cal-country-suggestions',
		'.iarf-cal-timezone-option:hover',
		'.iarf-cal-share-url-container button:hover',
		'.iarf-cal-membership-info h4',
		'.iarf-cal-group-reminder-form select',
		'.iarf-cal-form-nav li.active',
		'.iarf-cal-form-panels',
		'.iarf-cal-toast.success',
		'.iarf-cal-toast.error',
		'.iarf-cal-signup-btn:hover',
		'--iarf-appearance-on-action',
		'--iarf-appearance-disabled',
	]) {
		assert.ok(companion.includes(covered), `companion must cover ${covered}`);
	}
	assert.match(
		companion,
		/@media \(prefers-color-scheme: dark\)/,
		'companion keeps its genuine no-JS fallback',
	);
	assert.doesNotMatch(companion, /#d6e0ea/, 'hardcoded notice/divider hex must be re-homed');
	assert.doesNotMatch(companion, /#384D68/, 'hardcoded slate hex must be re-homed');
	assert.doesNotMatch(companion, /#f9f9f9/, 'hardcoded panel hex must be re-homed');
});
