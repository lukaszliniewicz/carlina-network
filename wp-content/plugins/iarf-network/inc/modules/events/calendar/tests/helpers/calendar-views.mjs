// Renders the calendar's card, list and carousel views in jsdom, for behaviour tests. Events are
// shaped as the server sends them: a guest's event carries no meeting link and says why.
import { dom } from './browser-modules.mjs';

const { document } = dom.window;
export const LINK = 'https://zoom.example.test/j/123456789';

// The event as the server sends it to a guest: the link is withheld and the flag says why.
export function guestEvent( overrides = {} ) {
	return {
		id: '11',
		title: 'Evening prayer',
		slug: 'evening-prayer',
		status: 'approved',
		event_type: 'single',
		location_type: 'online',
		description: 'Join us for the evening.',
		start_date: '2027-01-05 18:00:00',
		end_date: '2027-01-05 19:00:00',
		all_day: '0',
		event_timezone: 'UTC',
		event_url: 'https://calendar.test/event/evening-prayer/',
		online_link: '',
		override_link: '',
		login_not_required: '0',
		join_requires_sign_in: true,
		sessions: [],
		image_url: '',
		categories: [],
		organisers: [],
		contributors: [],
		...overrides,
	};
}

// The event as the server sends it to an approved member: the link is present.
export const memberEvent = ( overrides = {} ) =>
	guestEvent( {
		online_link: LINK,
		join_requires_sign_in: false,
		...overrides,
	} );

export async function renderView( view, events ) {
	const state = ( await import( '../../src/js/modules/state.js' ) ).default;
	const container = document.createElement( 'div' );
	container.innerHTML = '<div class="iarf-cal-content"></div>';
	document.body.replaceChildren( container );
	state.container = container;
	state.events = events;
	const module = await import( `../../src/js/modules/views/${ view }.js` );
	module.render();
	return container;
}

// The carousel draws its slides after it fetches the events, so the fetch is answered here.
export async function renderCarouselInto( events, overrides = {} ) {
	window.iarf_cal_data = {
		rest_url: 'https://calendar.test/wp-json/iarf/v1',
		rest_nonce: 'nonce',
		...overrides,
	};
	globalThis.fetch = async () =>
		new Response( JSON.stringify( events ), {
			status: 200,
			headers: { 'content-type': 'application/json' },
		} );
	const state = ( await import( '../../src/js/modules/state.js' ) ).default;
	const container = document.createElement( 'div' );
	container.innerHTML = '<div class="iarf-cal-content"></div>';
	document.body.replaceChildren( container );
	state.container = container;
	const carousel = await import( '../../src/js/modules/views/carousel.js' );
	carousel.render();
	for (
		let i = 0;
		i < 100 && ! container.querySelector( 'button.iarf-cal-zoom-btn' );
		i++
	) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	return container;
}
