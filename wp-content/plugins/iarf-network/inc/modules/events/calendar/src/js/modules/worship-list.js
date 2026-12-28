/**
 * Incremental worship-list paging. A pager belongs to one immutable filter,
 * date and timezone selection; the containing app discards it on a new query.
 * It does not own the DOM, event data or the native Calendar timezone renderer.
 */
export const WORSHIP_LIST_PAGE_SIZE = 50;

/**
 * Create a bounded pager with stale-response protection and duplicate removal.
 *
 * @param {Function} fetchPage Native Calendar page fetcher.
 * @param {Object}   query     Immutable query parameters.
 * @param {Object}   options   Current-request and viewer-date predicates.
 * @return {Object} Pager whose loadNext resolves the accumulated visible events.
 */
export function createWorshipListPager( fetchPage, query, options = {} ) {
	const filters = { ...query };
	const events = [];
	const seenIds = new Set();
	let page = 1;
	let hasMore = true;
	let pending = null;

	const assertCurrent = () => {
		if ( options.isCurrent && ! options.isCurrent() ) {
			const error = new Error(
				'A newer calendar request replaced this one.'
			);
			error.code = 'iarf_cal_stale';
			throw error;
		}
	};
	const snapshot = () => ( { events: [ ...events ], hasMore } );

	const readNext = async () => {
		// The UTC API window deliberately overlaps the chosen viewer-local date.
		// Skip a bounded number of empty/duplicate pages instead of falsely
		// reporting that the list ends before reaching a valid local-day event.
		for ( let scanned = 0; scanned < 10 && hasMore; scanned++ ) {
			assertCurrent();
			const batch = await fetchPage( {
				...filters,
				page,
				per_page: WORSHIP_LIST_PAGE_SIZE,
			} );
			assertCurrent();
			if ( ! Array.isArray( batch ) ) {
				throw new TypeError(
					'Calendar page response was not an array.'
				);
			}

			const accepted = batch.filter( ( event ) => {
				if ( ! event || typeof event !== 'object' ) {
					return false;
				}
				if ( options.acceptEvent && ! options.acceptEvent( event ) ) {
					return false;
				}
				const id = String( event.id );
				if ( seenIds.has( id ) ) {
					return false;
				}
				seenIds.add( id );
				return true;
			} );
			page += 1;
			hasMore = batch.length >= WORSHIP_LIST_PAGE_SIZE;
			events.push( ...accepted );
			if ( accepted.length ) {
				break;
			}
		}
		return snapshot();
	};

	return {
		loadNext() {
			if ( pending ) {
				return pending;
			}
			if ( ! hasMore ) {
				return Promise.resolve( snapshot() );
			}
			pending = readNext().finally( () => {
				pending = null;
			} );
			return pending;
		},
	};
}
