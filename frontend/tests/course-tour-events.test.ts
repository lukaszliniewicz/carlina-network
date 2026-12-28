import assert from 'node:assert/strict';
import { test } from 'node:test';
import { tourStepEnd } from '../src/features/lms/pages/CourseView/courseTourEvents.ts';

// The event sequences react-joyride 3.2.0 sent on 10 December, under 6x CPU throttling.
test('Next after the tooltip shows ends the step at STEP_AFTER', () => {
    const run = [
        { type: 'step:before', action: 'update', lifecycle: 'ready' },
        { type: 'scroll:start', action: 'update', lifecycle: 'tooltip_before' },
        { type: 'scroll:end', action: 'update', lifecycle: 'tooltip_before' },
        { type: 'tooltip', action: 'update', lifecycle: 'tooltip' },
        { type: 'step:after', action: 'next', lifecycle: 'complete' },
    ];
    assert.deepEqual(run.map(tourStepEnd), [null, null, null, null, 1]);
});

test('Next pressed while the tour is still scrolling ends the step at SCROLL_END', () => {
    // No STEP_AFTER follows: waiting for one left the tour without a tooltip for ever.
    const run = [
        { type: 'step:before', action: 'update', lifecycle: 'ready' },
        { type: 'scroll:start', action: 'update', lifecycle: 'tooltip_before' },
        { type: 'scroll:end', action: 'next', lifecycle: 'complete' },
    ];
    assert.deepEqual(run.map(tourStepEnd), [null, null, 1]);
});

test('Back goes back, a missing target moves on, anything else waits', () => {
    assert.equal(tourStepEnd({ type: 'step:after', action: 'prev', lifecycle: 'complete' }), -1);
    assert.equal(tourStepEnd({ type: 'scroll:end', action: 'prev', lifecycle: 'complete' }), -1);
    assert.equal(
        tourStepEnd({ type: 'error:target_not_found', action: 'update', lifecycle: 'init' }),
        1,
    );
    assert.equal(tourStepEnd({ type: 'tooltip', action: 'update', lifecycle: 'tooltip' }), null);
    assert.equal(tourStepEnd({ type: 'tour:status', action: 'skip', lifecycle: 'complete' }), null);
});
