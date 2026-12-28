import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
// Helpers are composed from these explicitly owned traits after extraction.
const readHelpers = () => [
    'includes/class-iarf-cal-helpers.php',
    'includes/traits/trait-iarf-cal-media-export-helpers.php',
    'includes/traits/trait-iarf-cal-display-projection.php',
    'includes/traits/trait-iarf-cal-rendering.php',
    'includes/traits/trait-iarf-cal-context-helpers.php',
].map(file => fs.readFileSync(path.join(repoRoot, file), 'utf8')).join('\n');


test('Calendar variables expose an IARF-aware plugin bridge', () => {
	const variables = fs.readFileSync(path.join(repoRoot, 'src/scss/_variables.scss'), 'utf8');

	assert.match(variables, /\.iarf-cal-root/);
	assert.match(variables, /--iarf-cal-color-primary:\s*var\(--iarf-color-primary/);
	assert.match(variables, /--color-primary:\s*var\(--iarf-cal-color-primary/);
});

test('Calendar render output includes the stable root class', () => {
	const display = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-display.php'), 'utf8');

	assert.match(display, /iarf-cal-container iarf-cal-root/);
	assert.match(display, /iarf-plugin--calendar/);
	assert.match(display, /data-iarf-product="calendar"/);
	assert.match(display, /data-iarf-plugin="calendar"/);
	assert.match(display, /data-iarf-product-kind="php-scss"/);
});

test('Calendar frontend CSS includes a scoped coexistence contract', () => {
	const main = fs.readFileSync(path.join(repoRoot, 'src/scss/main.scss'), 'utf8');
	const coexistence = fs.readFileSync(path.join(repoRoot, 'src/scss/partials/_coexistence.scss'), 'utf8');

	assert.match(main, /partials\/coexistence/);
	assert.match(coexistence, /\.iarf-cal-root,\s*\n\.iarf-cal-container/);
	assert.match(coexistence, /--iarf-cal-ui-font-family:\s*var\(--iarf-font-body/);
	assert.match(coexistence, /\.iarf-cal-root :where\(button, input, select, textarea\)/);
	assert.match(coexistence, /\.iarf-cal-action-btn,/);
	assert.match(coexistence, /\.iarf-cal-submit-btn,/);
	assert.match(coexistence, /\.iarf-cal-root :where\(\.iarf-cal-icon\)/);
	assert.doesNotMatch(coexistence, /--iarf-color-primary\s*:/);
	assert.doesNotMatch(coexistence, /--iarf-font-body\s*:/);
});

test('Multi-session summaries are styled in full and carousel-only bundles', () => {
	const main = fs.readFileSync(path.join(repoRoot, 'src/scss/main.scss'), 'utf8');
	const carousel = fs.readFileSync(path.join(repoRoot, 'src/scss/carousel.scss'), 'utf8');
	const sessions = fs.readFileSync(path.join(repoRoot, 'src/scss/partials/_sessions.scss'), 'utf8');

	assert.match(main, /partials\/sessions/);
	assert.match(carousel, /partials\/sessions/);
	assert.match(sessions, /\.iarf-cal-sessions-display/);
	assert.match(sessions, /\.iarf-cal-session-entry/);
	assert.match(sessions, /\.iarf-cal-session-title/);
	assert.match(sessions, /font-size:\s*13px/);
});

test('Calendar enqueues full and carousel assets only for their render surfaces', () => {
	const bootstrap = fs.readFileSync(path.join(repoRoot, 'iarf-cal.php'), 'utf8');
	const indexAsset = fs.readFileSync(path.join(repoRoot, 'build/index.asset.php'), 'utf8');
	const carouselAsset = fs.readFileSync(path.join(repoRoot, 'build/carousel.asset.php'), 'utf8');
	const adminAsset = fs.readFileSync(path.join(repoRoot, 'build/admin.asset.php'), 'utf8');
	const packageJson = fs.readFileSync(path.join(repoRoot, 'package.json'), 'utf8');
	const display = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-display.php'), 'utf8');

	assert.match(bootstrap, /wp_register_style\(\s*'iarf-cal-activity'/);
	assert.match(bootstrap, /function iarf_cal_get_calendar_shortcode_modes\(\$content\)/);
	assert.match(bootstrap, /function iarf_cal_shortcode_modes_are_carousel_only\(\$modes\)/);
	assert.match(bootstrap, /\$should_enqueue_full\s*=\s*false/);
	assert.match(bootstrap, /\$should_enqueue_carousel\s*=\s*false/);
	assert.match(bootstrap, /iarf_cal_shortcode_modes_are_carousel_only\(\$calendar_shortcode_modes\)/);
	assert.match(bootstrap, /function iarf_cal_should_enqueue_activity_assets\(\)/);
	assert.match(bootstrap, /bp_is_activity_component\(\)/);
	assert.match(bootstrap, /bp_is_current_action\(\s*'activity'\s*\)/);
	assert.match(bootstrap, /'activity'\s*===\s*bp_current_component\(\)/);
	assert.match(bootstrap, /if\s*\(\$should_enqueue_full\s*\|\|\s*iarf_cal_should_enqueue_activity_assets\(\)\)\s*{\s*wp_enqueue_style\(\s*'iarf-cal-activity'\s*\)/);
	assert.match(bootstrap, /wp_enqueue_style\(\s*'iarf-cal-carousel'/);
	assert.match(bootstrap, /wp_enqueue_script\(\s*'iarf-cal-carousel'/);
	assert.match(bootstrap, /build\/carousel\.asset\.php/);
	assert.match(bootstrap, /build\/carousel\.css/);
	assert.match(bootstrap, /build\/carousel\.js/);
	assert.match(bootstrap, /get_query_var\(\s*'iarf_cal_event'\s*\)/);
	assert.match(bootstrap, /wp_enqueue_style\(\s*'iarf-cal-style'/);
	assert.match(bootstrap, /wp_enqueue_script\(\s*'iarf-cal-script'/);
	assert.match(bootstrap, /function iarf_cal_get_frontend_script_data\(\$default_page_id\)/);
	assert.match(display, /data-iarf-cal-embed=/);
	assert.match(packageJson, /src\/carousel\.js/);
	assert.doesNotMatch(indexAsset, /font-awesome|fontawesome|fortawesome/i);
	assert.doesNotMatch(carouselAsset, /font-awesome|fontawesome|fortawesome/i);
	assert.doesNotMatch(adminAsset, /font-awesome|fontawesome|fortawesome/i);
});

test('Calendar uses local icon helpers instead of external icon assets', () => {
	const main = fs.readFileSync(path.join(repoRoot, 'src/scss/main.scss'), 'utf8');
	const adminStyles = fs.readFileSync(path.join(repoRoot, 'src/scss/admin.scss'), 'utf8');
	const icons = fs.readFileSync(path.join(repoRoot, 'src/scss/partials/_icons.scss'), 'utf8');

	assert.match(main, /partials\/icons/);
	assert.match(adminStyles, /partials\/icons/);
	assert.doesNotMatch(main, /fontawesome-aliases/i);
	assert.doesNotMatch(adminStyles, /fontawesome-aliases/i);
	assert.match(icons, /\.iarf-cal-icon\b/);

	for (const relativePath of [
		'iarf-cal.php',
		'includes/class-iarf-cal-admin.php',
	]) {
		const source = fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');

		assert.doesNotMatch(source, /font-awesome|fontawesome|fortawesome/i);
	}
});

test('Calendar event images expose right-sized variants for cards and heroes', () => {
	const helpers = readHelpers();
	const utils = fs.readFileSync(path.join(repoRoot, 'src/js/modules/utils.js'), 'utf8');
	const cards = fs.readFileSync(path.join(repoRoot, 'src/js/modules/views/cards.js'), 'utf8');
	const carousel = fs.readFileSync(path.join(repoRoot, 'src/js/modules/views/carousel.js'), 'utf8');
	const list = fs.readFileSync(path.join(repoRoot, 'src/js/modules/views/list.js'), 'utf8');
	const details = fs.readFileSync(path.join(repoRoot, 'src/js/modules/event-details.js'), 'utf8');

	assert.match(helpers, /function get_event_image_variants/);
	assert.match(helpers, /function resolve_attachment_id_from_image_url/);
	assert.match(helpers, /attachment_url_to_postid\(\$url\)/);
	assert.ok(helpers.includes("preg_replace('/-\\d+x\\d+(?=\\.[^.]+$)/'"));
	assert.match(helpers, /function get_event_image_variants_from_local_url/);
	assert.match(helpers, /function get_local_upload_image_variant/);
	assert.match(helpers, /glob\(\$upload_dir \. '\/' \. \$base_filename \. '-'/);
	assert.match(helpers, /'list'\s*=>\s*self::get_image_variant_from_attachment\(\$attachment_id,\s*'thumbnail'/);
	assert.match(helpers, /'card'\s*=>\s*self::get_image_variant_from_attachment\(\$attachment_id,\s*'medium'/);
	assert.match(helpers, /'hero'\s*=>\s*self::get_image_variant_from_attachment\(\$attachment_id,\s*'large'/);
	assert.match(helpers, /self::resolve_attachment_id_from_image_url\(\$event->image_url\)/);
	assert.match(helpers, /self::get_event_image_variants_from_local_url\(\$event->image_url\)/);
	assert.match(helpers, /\$event->image_sizes\s*=\s*self::get_event_image_variants\(\$image_id_to_use\)/);
	assert.match(helpers, /empty\(\$event->image_sizes\).*self::get_event_image_variants_from_local_url\(\$event->image_url\)/s);
	assert.match(helpers, /function render_event_image_markup/);
	assert.match(helpers, /loading="/);
	assert.match(helpers, /decoding="async"/);

	assert.match(utils, /function getEventImageVariant/);
	assert.match(utils, /function renderEventImage/);
	assert.match(utils, /avoid high-DPR browsers pulling large cover images into small cards/);
	assert.match(cards, /utils\.renderEventImage\(\s*mainEventData,\s*'card'/);
	assert.match(carousel, /utils\.renderEventImage\(\s*event,\s*'card'/);
	assert.match(list, /utils\.renderEventImage\(\s*mainEventData,\s*'list'/);
	assert.match(details, /utils\.renderEventImage\(\s*mainEventData,\s*'hero'/);
	assert.match(details, /useSrcset:\s*true/);

	for (const source of [cards, carousel, list]) {
		assert.doesNotMatch(source, /<img src="\$\{[^}]*image_url/);
	}
});

test('Calendar event image media migration is dry-run first and platform-worker optional', () => {
	const helpers = readHelpers();
	const database = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-database.php'), 'utf8');
	const activity = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-buddypress.php'), 'utf8');

	assert.match(helpers, /public static function resolve_event_image_attachment_id\(\$url\)/);
	assert.match(helpers, /function iarf_cal_event_image_is_public\(\$event\)/);
	assert.match(helpers, /apply_filters\('iarf_cal_event_image_is_public',\s*\$is_public,\s*\$event\)/);
	assert.match(helpers, /function iarf_cal_register_event_image_source\(\$event,\s*\$reason = 'event_saved'\)/);
	assert.match(helpers, /function_exists\('iarf_platform_media_enqueue_source'\)/);
	assert.match(helpers, /'product'\s*=>\s*'calendar'/);
	assert.match(helpers, /'source_type'\s*=>\s*'event_image'/);
	assert.match(helpers, /'visibility'\s*=>\s*'public'/);
	assert.match(helpers, /'public'\s*=>\s*true/);
	assert.match(helpers, /function iarf_cal_audit_event_images\(\$args = array\(\)\)/);
	assert.match(helpers, /'dry_run'\s*=>\s*!\$write/);
	assert.match(helpers, /IARF_Cal_Helpers::resolve_event_image_attachment_id\(\$event->image_url\)/);
	assert.match(helpers, /\$wpdb->update\([\s\S]*'image_id'\s*=>\s*\$resolved/);
	assert.match(helpers, /WP_CLI::add_command\('iarf-cal audit-event-images'/);
	// Immediate and transaction-deferred writes both register the current event image.
	const insert = database.slice( database.indexOf( 'public static function insert_event(' ), database.indexOf( 'public static function update_event(' ) );
	const update = database.slice( database.indexOf( 'public static function update_event(' ), database.indexOf( 'private static function apply_event_effects(' ) );
	assert.match( insert, /queue_event_effect\(\$insert_id,\s*'created'\)/ );
	assert.match( insert, /apply_event_effects\(\$insert_id,\s*'created'\)/ );
	// The operation defaults to updated; managed cancel/restore pass trashed/restored.
	assert.match( update, /public static function update_event\(\$event_id,\s*\$data,\s*\$operation = 'updated'\)/ );
	assert.match( update, /in_array\(\$operation,\s*array\('updated',\s*'trashed',\s*'restored'\),\s*true\)\s*\?\s*\$operation\s*:\s*'updated'/ );
	assert.match( update, /queue_event_effect\(\(int\) \$event_id,\s*\$operation\)/ );
	assert.match( update, /apply_event_effects\(\(int\) \$event_id,\s*\$operation,\s*\$picture_changed\)/ );
	const immediate = database.slice( database.indexOf( 'private static function apply_event_effects(' ), database.indexOf( 'public static function begin_deferred_event_effects(' ) );
	const deferred = database.slice( database.indexOf( 'public static function flush_deferred_event_effects(' ), database.indexOf( 'private static function queue_event_effect(' ) );
	for ( const handler of [ immediate, deferred ] ) {
		assert.match( handler, /\$event\s*=\s*self::get_event\(\$event_id\)/ );
		assert.match( handler, /iarf_cal_register_event_image_source\(\$event,\s*'event_saved'\)/ );
	}
	assert.match(helpers, /function get_platform_public_event_image_variant\(/);
	assert.match(helpers, /_iarf_platform_media_derivatives/);
	assert.match(helpers, /'public-webp-card'/);
	assert.match(helpers, /function apply_public_event_image_delivery\(/);
	assert.match(helpers, /function is_protected_network_upload_url\(/);
	assert.match(helpers, /self::apply_public_event_image_delivery\(\$event,\s*\$image_id_to_use\)/);
	assert.match(activity, /\$image_sizes\['card'\]/);
	assert.doesNotMatch(activity, /wp_get_attachment_image_src\(\$event->image_id/);
});

test('Calendar restricted event images use portable protected delivery', () => {
	const protectedMedia = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-protected-media.php'), 'utf8');
	const plugin = fs.readFileSync(path.join(repoRoot, 'iarf-cal.php'), 'utf8');
	const helpers = readHelpers();
	const database = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-database.php'), 'utf8');

	assert.match(plugin, /class-iarf-cal-protected-media\.php/);
	assert.match(plugin, /IARF_Cal_Protected_Media::register_hooks/);
	// The folder outside the web root, its permissions and the refusal of a public one are the shared class's.
	assert.match(protectedMedia, /IARF_Media_Private_Folder::default_dir\('calendar'\)/);
	assert.match(protectedMedia, /IARF_Media_Private_Folder::choose\(/);
	assert.match(protectedMedia, /IARF_Media_Private_Folder::make_dir\(/);
	assert.match(protectedMedia, /register_rest_route\('iarf-calendar\/v1',\s*'\/protected-media/);
	assert.match(protectedMedia, /hash_hmac\('sha256'/);
	assert.match(protectedMedia, /hash_equals\(/);
	assert.match(protectedMedia, /private, no-store, max-age=0/);
	assert.match(protectedMedia, /IARF_CAL_CWEBP_BIN/);
	assert.match(protectedMedia, /wp_schedule_single_event/);
	assert.match(protectedMedia, /remove_platform_derivatives/);
	assert.match(protectedMedia, /WP_CLI::add_command\('iarf-cal migrate-protected-media'/);
	assert.match(protectedMedia, /isset\(\$assoc_args\['apply'\]\)/);
	assert.match(protectedMedia, /'dry_run'\s*=>\s*!\$apply/);
	assert.match(helpers, /IARF_Cal_Protected_Media::apply_to_event/);
	assert.match(helpers, /empty\(\$event->allowed_users\)/);
	assert.match(database, /IARF_Cal_Protected_Media::apply_event_save/);
	assert.doesNotMatch(protectedMedia, /X-Accel-Redirect/);
});

test('Calendar public event list cache is anonymous, versioned, and invalidated on writes', () => {
	const helpers = readHelpers();
	const database = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-database.php'), 'utf8');
	const eventsController = fs.readFileSync(path.join(repoRoot, 'includes/rest-api/class-iarf-cal-rest-events-controller.php'), 'utf8');
	const taxonomiesController = fs.readFileSync(path.join(repoRoot, 'includes/rest-api/class-iarf-cal-rest-taxonomies-controller.php'), 'utf8');

	assert.match(helpers, /function iarf_cal_public_cache_group/);
	assert.match(helpers, /return 'iarf_cal_public'/);
	assert.match(helpers, /function iarf_cal_public_cache_ttl/);
	assert.match(helpers, /apply_filters\('iarf_cal_public_cache_ttl',\s*5 \* MINUTE_IN_SECONDS\)/);
	assert.match(helpers, /function iarf_cal_public_cache_enabled/);
	assert.match(helpers, /IARF_CAL_DISABLE_PUBLIC_CACHE/);
	assert.match(helpers, /!is_admin\(\) && !is_user_logged_in\(\)/);
	assert.match(helpers, /function iarf_cal_get_public_cache_version/);
	assert.match(helpers, /iarf_cal_public_cache_version/);
	assert.match(helpers, /update_option\('iarf_cal_public_cache_version',\s*\$version,\s*false\)/);
	assert.match(helpers, /function iarf_cal_bump_public_cache_version/);
	assert.doesNotMatch(helpers, /static \$request_version = null/);
	assert.match(helpers, /static \$version_sequence = 0/);
	assert.match(helpers, /wp_generate_uuid4/);
	assert.match(helpers, /function iarf_cal_public_cache_key/);
	assert.match(helpers, /get_current_blog_id\(\)/);
	assert.match(helpers, /function iarf_cal_public_cache_get/);
	assert.match(helpers, /function iarf_cal_public_cache_set/);
	assert.match(helpers, /wp_cache_get\(\$key,\s*iarf_cal_public_cache_group\(\)\)/);
	assert.match(helpers, /wp_cache_set\(/);
	assert.match(helpers, /function iarf_cal_public_events_cache_params_are_safe/);
	assert.match(helpers, /context.*array\('view', 'embed'\)/s);
	assert.match(helpers, /!empty\(\$params\['working_group'\]\)/);
	assert.match(helpers, /'iarf_cal_default_page', 'iarf_cal_event_url_base', 'iarf_cal_default_image_id'/);

	assert.match(eventsController, /iarf_cal_public_events_cache_params_are_safe\(\$request\)/);
	assert.match(eventsController, /iarf_cal_public_cache_key\(\$cache_type,\s*\$cache_parts\)/);
	assert.match(eventsController, /'rest_events_worship'/);
	assert.match(eventsController, /_rm_cache_version/);
	assert.match(eventsController, /iarf_cal_public_cache_get\(\$cache_key\)/);
	assert.match(eventsController, /new WP_REST_Response\(\$cached\['data'\],\s*200\)/);
	assert.match(eventsController, /iarf_cal_public_cache_set\(\$cache_key,\s*array\('data' => \$data\)\)/);
	assert.match(eventsController, /iarf_cal_bump_public_cache_version\(\)/);

	for (const method of ['insert_event', 'update_event', 'trash_event', 'delete_event', 'handle_tags']) {
		const pattern = new RegExp(`function ${method}\\([\\s\\S]*?iarf_cal_bump_public_cache_version\\(\\)`);
		assert.match(database, pattern);
	}

	assert.match(taxonomiesController, /create_category[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /update_category[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /delete_category[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /create_organiser[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /update_organiser[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /delete_organiser[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
	assert.match(taxonomiesController, /reorder_taxonomies[\s\S]*?iarf_cal_bump_public_cache_version\(\)/);
});

test('LMS-owned events use public contributor snapshots without exposing the private manager', () => {
	const database = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-database.php'), 'utf8');
	const helpers = readHelpers();
	const controller = fs.readFileSync(path.join(repoRoot, 'includes/rest-api/class-iarf-cal-rest-events-controller.php'), 'utf8');
	const details = fs.readFileSync(path.join(repoRoot, 'src/js/modules/event-details.js'), 'utf8');
	const cards = fs.readFileSync(path.join(repoRoot, 'src/js/modules/views/cards.js'), 'utf8');
	const list = fs.readFileSync(path.join(repoRoot, 'src/js/modules/views/list.js'), 'utf8');

	assert.match(database, /source_reference \(source_type, source_id, source_sub_id\)/);
	assert.match(database, /contributors longtext/);
	assert.match(controller, /rest_source_owned/);
	assert.match(controller, /sanitize_contributors/);
	assert.match(controller, /source_sync/);
	assert.match(controller, /is_source_metadata_patch[\s\S]*?IARF_Cal_Database::update_event/);
	assert.match(controller, /empty\(array_diff\(\$payload_fields, \$source_metadata_fields\)\)/);
	assert.match(helpers, /source_edit_url/);
	assert.match(helpers, /prewarm_lms_enrollments/);
	assert.match(helpers, /IARF_LMS_Access_Policy::enrollment_map/);
	assert.doesNotMatch(helpers, /iarf_lms_enrollment/);
	assert.match(helpers, /json_decode\(\$event->contributors/);
	assert.doesNotMatch(helpers, /instructor_name_override\s*=\s*\$course/);
	assert.match(details, /Instructors & Contributors/);
	assert.match(cards, /getContributorSummary/);
	assert.match(list, /getContributorSummary/);
});

test('Calendar owns canonical event metadata and an access-aware sitemap', () => {
	const plugin = fs.readFileSync(path.join(repoRoot, 'iarf-cal.php'), 'utf8');
	const database = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-database.php'), 'utf8');
	const seo = fs.readFileSync(path.join(repoRoot, 'includes/class-iarf-cal-seo.php'), 'utf8');

	assert.match(plugin, /class-iarf-cal-seo\.php/);
	assert.match(plugin, /\$wp_query->set_404\(\)/);
	assert.match(seo, /iarf_theme_seo_document/);
	assert.match(seo, /'@type'\s*=>\s*'Event'/);
	assert.match(seo, /'url'\s*=>\s*\$canonical/);
	assert.match(seo, /'mainEntityOfPage'/);
	assert.match(seo, /class IARF_Cal_Sitemap_Provider/);
	assert.match(seo, /status = 'approved'/);
	assert.match(seo, /event_type IN \('single', 'parent'\)/);
	assert.match(seo, /COALESCE\(allowed_users, ''\) = ''/);
	assert.match(seo, /COALESCE\(working_group_id, 0\) = 0/);
	assert.match(seo, /unset\( \$post_types\['iarf_event'\] \)/);
	assert.match(database, /sanitize_title\(rawurldecode\(\(string\) \$slug\)\)/);
	assert.match(database, /array\('‐', '‑', '‒', '–', '—', '―', '−'\)/);
	assert.match(database, /'archived'\s*=>\s*'draft'/);
	assert.match(plugin, /function iarf_cal_normalize_legacy_dash_slugs\(\)/);
	assert.match(plugin, /iarf_cal_legacy_slug_redirects/);
	assert.match(plugin, /wp_safe_redirect\(\$target, 301, 'iarf-network calendar'\)/);
	assert.match(plugin, /version_compare\(\$current_version, '1\.3\.13', '<'\)/);
});

test('Calendar event details expose the event title as the page heading', () => {
	const helpers = readHelpers();
	const details = fs.readFileSync(path.join(repoRoot, 'src/js/modules/event-details.js'), 'utf8');

	// The server title may carry a lang attribute when its language differs from the page.
	assert.match(helpers, /<h1 class="iarf-cal-detail-hero-title"(?:<\?php echo \$text_lang_attribute; \?>)?>/);
	assert.doesNotMatch(helpers, /<h2 class="iarf-cal-detail-hero-title">/);
	assert.match(details, /<h1 class="iarf-cal-detail-hero-title">/);
	assert.doesNotMatch(details, /<h2 class="iarf-cal-detail-hero-title">/);
});
