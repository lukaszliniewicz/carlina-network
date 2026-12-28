import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const read = ( relative ) =>
	fs.readFileSync( path.join( root, relative ), 'utf8' );

test( 'Calendar registers an optional canonical Network provider', () => {
	const plugin = read( 'iarf-cal.php' );
	const provider = read(
		'includes/class-iarf-cal-network-search-provider.php'
	);

	assert.match( plugin, /interface_exists\( 'IARF_Search_Provider' \)/ );
	assert.match( plugin, /iarf_network_search_providers/ );
	assert.match( provider, /extends IARF_Search_Provider_Base/ );
	assert.match( provider, /IARF_Cal_Database::get_events_with_categories/ );
	assert.match( provider, /IARF_Cal_Database::current_user_can_view_event/ );
	assert.match( provider, /IARF_Cal_Helpers::prepare_event_for_display/ );
} );

test( 'Calendar candidate search is broad, bounded, and relevance ordered', () => {
	const database = read( 'includes/class-iarf-cal-database.php' );
	const provider = read(
		'includes/class-iarf-cal-network-search-provider.php'
	);
	const searchQuery = read( '../../../services/class-search-query.php' );

	assert.match( database, /COALESCE\(e\.organiser_detail, ''\) LIKE/ );
	assert.match( database, /COALESCE\(e\.location_detail, ''\) LIKE/ );
	assert.match( database, /t_search\.tag_name LIKE/ );
	assert.match( database, /search_exact/ );
	assert.match( database, /search_terms/ );
	assert.match( database, /search_exclude/ );
	assert.match( database, /NOT EXISTS \(/ );
	assert.match( database, /search_relevance/ );
	assert.match(
		database,
		/ABS\(TIMESTAMPDIFF\(SECOND, UTC_TIMESTAMP\(\), e\.start_date\)\)/
	);
	assert.match(
		database,
		/e\.event_type IS NULL OR e\.event_type != 'session'/
	);
	assert.match(
		provider,
		/'limit'\s*=>\s*\$query->candidate_limit\(\)/
	);
	assert.match( searchQuery, /const MAX_CANDIDATES\s*=\s*120\s*;/ );
	assert.match(
		searchQuery,
		/public function candidate_limit\(\)\s*\{\s*return self::MAX_CANDIDATES;\s*\}/
	);
} );

test( 'Calendar results use visibility revalidation and responsive image derivatives', () => {
	const provider = read(
		'includes/class-iarf-cal-network-search-provider.php'
	);
	const database = read( 'includes/class-iarf-cal-database.php' );

	assert.match( provider, /\$event->image_sizes/ );
	assert.match( provider, /'image_srcset'/ );
	assert.match( provider, /'event_id'/ );
	assert.match( database, /current_user_has_member_access\(\)/ );
	assert.match( database, /function_exists\( 'iarf_user_is_approved' \)/ );
	assert.match(
		database,
		/\$can_see_all = \$has_member_access && self::current_user_can_moderate_events\(\)/
	);
	assert.match(
		provider,
		/\$context->has_member_access\(\) && IARF_Cal_Database::current_user_can_moderate_events\(\)/
	);
} );
