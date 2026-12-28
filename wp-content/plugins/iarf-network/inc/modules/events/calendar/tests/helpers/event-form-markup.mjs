// The calendar's event form, as the template prints it, with the PHP tags removed. The picture
// field and the form's own footer are taken from the template, so a behaviour test runs on the
// markup the members see. The worship occurrence form, which has a footer of its own, is skipped.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const calendarRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..', '..' );

export function eventFormMarkup() {
	const template = fs.readFileSync(
		path.join( calendarRoot, 'includes/templates/event-form.php' ),
		'utf8'
	);
	const formAt = template.indexOf( '<form id="iarf-cal-event-form"' );
	const pictureStart = template.indexOf( '<label for="iarf-cal-image">', formAt );
	const previewTag = '<div id="iarf-cal-image-preview"></div>';
	const pictureStop = template.indexOf( previewTag, pictureStart ) + previewTag.length;
	const footerStart = template.indexOf( '<div class="iarf-cal-form-footer">', formAt );
	const submitAt = template.indexOf( 'class="iarf-cal-submit-btn"', footerStart );
	const footerStop = template.indexOf( '</div>', submitAt ) + '</div>'.length;
	assert.ok(
		formAt > 0 && pictureStart > formAt && footerStart > formAt && submitAt > footerStart,
		'the template has the event form, its picture field and its footer'
	);
	const picture = template.slice( pictureStart, pictureStop );
	const footer = template.slice( footerStart, footerStop );
	return `<form id="iarf-cal-event-form">${ picture }${ footer }</form>`.replace(
		/<\?php[\s\S]*?\?>/g,
		''
	);
}
