import { __ } from './i18n';
import * as utils from './utils';

/**
 * The video of an event waits for a press: until then the visitor's browser asks nothing of YouTube.
 * Without this script the field is a link to the video on YouTube.
 *
 * @param {string} url The video's address, as stored with the event.
 * @return {string} The field, ready to insert as HTML; empty when the address names no video.
 */
export function videoField( url ) {
	const id = utils.getYouTubeId( url );
	if ( ! id ) {
		return '';
	}
	return `<a class="iarf-cal-video-start" href="https://www.youtube.com/watch?v=${ id }" target="_blank" rel="noopener noreferrer" data-iarf-cal-video="${ id }"><span class="iarf-cal-video-mark" aria-hidden="true"></span><span class="iarf-cal-video-action">${ __(
		'Play video',
		'iarf-network'
	) }</span><span class="iarf-cal-video-note">${ __(
		'Loads from YouTube when you press',
		'iarf-network'
	) }</span></a>`;
}

export function startVideo( event ) {
	const field = event.target?.closest?.( 'a[data-iarf-cal-video]' );
	const id = field?.dataset.iarfCalVideo ?? '';
	if (
		! /^[\w-]{11}$/.test( id ) ||
		event.button !== 0 ||
		event.ctrlKey ||
		event.metaKey ||
		event.shiftKey ||
		event.altKey
	) {
		return;
	}
	event.preventDefault();
	const frame = document.createElement( 'iframe' );
	frame.title = __( 'Video', 'iarf-network' );
	frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
	frame.referrerPolicy = 'strict-origin-when-cross-origin';
	frame.src = `https://www.youtube-nocookie.com/embed/${ id }?autoplay=1&rel=0&playsinline=1`;
	frame.tabIndex = -1;
	field.replaceWith( frame );
	frame.focus();
}
