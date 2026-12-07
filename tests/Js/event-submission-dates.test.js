import test from 'node:test';
import assert from 'node:assert/strict';
import { createSubmissionClock, submissionDateErrors, submissionDateBounds, categoryScheduleErrors } from '../../public/js/event-submission-dates.js';

const clock = { date: '2026-12-01', time: '10:00:30' };
for (const [name, schedule, expected] of [
    ['past date', { event_date: '2026-11-30', start_time: '23:59' }, 'event_date'],
    ['past date without a time', { event_date: '2026-11-30' }, 'event_date'],
    ['earlier today', { event_date: '2026-12-01', start_time: '09:59' }, 'start_time'],
    ['current minute already started', { event_date: '2026-12-01', start_time: '10:00' }, 'start_time'],
    ['later today', { event_date: '2026-12-01', start_time: '10:01' }, null],
    ['tomorrow with an earlier hour', { event_date: '2026-12-02', start_time: '06:00' }, null],
    ['missing date', { start_time: '09:00' }, null],
    ['missing time', { event_date: '2026-12-01' }, null],
    ['invalid date is left to format validation', { event_date: 'invalid', start_time: '09:00' }, null],
    ['invalid time is left to format validation', { event_date: '2026-12-01', start_time: '99:99' }, null],
]) {
    test(name, () => {
        const before = { ...schedule };
        assert.deepEqual(Object.keys(submissionDateErrors(schedule, clock)), expected ? [expected] : []);
        assert.deepEqual(schedule, before, 'never rewrite entered or historical values');
    });
}

test('a start exactly at the current second is not upcoming', () => {
    assert.ok(submissionDateErrors({ event_date: clock.date, start_time: '10:00' }, { ...clock, time: '10:00:00' }).start_time);
});

test('clock follows server timezone and ignores an incorrect device date', () => {
    const previous = Date.now;
    Date.now = () => Date.parse('2050-01-01T00:00:00Z');
    try {
        const read = createSubmissionClock(Date.parse('2026-12-01T02:00:30Z'), 'Asia/Manila', () => 0);
        assert.deepEqual(read(), clock);
    } finally { Date.now = previous; }
});

test('clock advances through minute and local midnight boundaries', () => {
    let elapsed = 100;
    const read = createSubmissionClock(Date.parse('2026-11-30T15:59:59Z'), 'Asia/Manila', () => elapsed);
    assert.deepEqual(read(), { date: '2026-11-30', time: '23:59:59' });
    elapsed += 2000;
    assert.deepEqual(read(), { date: '2026-12-01', time: '00:00:01' });
    assert.ok(submissionDateErrors({ event_date: '2026-11-30' }, read()).event_date);
});

test('the same instant can have different application dates and midnight is hour zero', () => {
    const instant = Date.parse('2026-11-30T16:00:00Z');
    assert.deepEqual(createSubmissionClock(instant, 'Asia/Manila', () => 0)(), { date: '2026-12-01', time: '00:00:00' });
    assert.deepEqual(createSubmissionClock(instant, 'UTC', () => 0)(), { date: '2026-11-30', time: '16:00:00' });
});

test('missing or invalid clock metadata defers safely to existing server validation', () => {
    for (const [now, zone] of [[undefined, 'UTC'], [NaN, 'UTC'], [Infinity, 'UTC'], [1e20, 'UTC'], [0, 'Invalid/Timezone'], [0, undefined], [0, '']]) {
        assert.equal(createSubmissionClock(now, zone), null);
    }
    assert.deepEqual(submissionDateErrors({ event_date: '2026-11-30', start_time: '06:00' }, null), {});
});

test('blank new-event calendars use today without inventing an upper bound', () => {
    assert.deepEqual(submissionDateBounds({}, {}, clock.date), {
        event_date: { min: clock.date, max: '' },
        event_end_date: { min: clock.date, max: '' },
        registration_deadline: { min: clock.date, max: '' },
        scheduled_start_date: { min: clock.date, max: '' },
        scheduled_end_date: { min: clock.date, max: '' },
    });
});

test('multi-day event bounds include endpoints and category end follows its own gun start', () => {
    const event = { event_date: '2026-12-03', event_end_date: '2026-12-05' };
    const category = { scheduled_start_date: '2026-12-04' };
    const before = JSON.stringify([event, category]);
    assert.deepEqual(submissionDateBounds(event, category, clock.date), {
        event_date: { min: clock.date, max: '' },
        event_end_date: { min: '2026-12-03', max: '' },
        registration_deadline: { min: clock.date, max: '2026-12-03' },
        scheduled_start_date: { min: '2026-12-03', max: '2026-12-05' },
        scheduled_end_date: { min: '2026-12-04', max: '2026-12-05' },
    });
    assert.equal(JSON.stringify([event, category]), before);
});

test('same-day calendars allow the same date without requiring the following day', () => {
    const bounds = submissionDateBounds({ event_date: clock.date, event_end_date: clock.date }, { scheduled_start_date: clock.date }, clock.date);
    assert.deepEqual(bounds.scheduled_end_date, { min: clock.date, max: clock.date });
    assert.deepEqual(bounds.registration_deadline, { min: clock.date, max: clock.date });
});

test('historical editing keeps relative bounds but has no today floor', () => {
    const bounds = submissionDateBounds({ event_date: '2026-11-28', event_end_date: '2026-11-30' }, { scheduled_start_date: '2026-11-29' });
    assert.deepEqual(bounds.event_date, { min: '', max: '' });
    assert.deepEqual(bounds.registration_deadline, { min: '', max: '2026-11-28' });
    assert.deepEqual(bounds.scheduled_end_date, { min: '2026-11-29', max: '2026-11-30' });
});

test('past or contradictory input is kept invalid rather than silently corrected', () => {
    const bounds = submissionDateBounds({ event_date: '2026-11-29', event_end_date: '2026-11-30' }, {}, clock.date);
    assert.deepEqual(bounds.registration_deadline, { min: clock.date, max: '2026-11-29' });
    assert.deepEqual(bounds.scheduled_start_date, { min: clock.date, max: '2026-11-30' });
});

test('cleared or malformed parent dates remove obsolete relative bounds', () => {
    const bounds = submissionDateBounds({ event_date: '', event_end_date: 'invalid' }, { scheduled_start_date: '' }, clock.date);
    assert.deepEqual(bounds.scheduled_end_date, { min: clock.date, max: '' });
    assert.deepEqual(bounds.registration_deadline, { min: clock.date, max: '' });
});

const event = { event_date: '2026-12-03', event_end_date: '2026-12-04', start_time: '22:00', end_time: '06:00' };
const category = { scheduled_start_date: '2026-12-03', scheduled_start_time: '23:00', scheduled_end_date: '2026-12-04', scheduled_end_time: '06:00' };
for (const [name, changes, expected] of [
    ['overnight course ending at the event cutoff', {}, []],
    ['gun start before the event starts', { scheduled_start_time: '21:59' }, ['scheduled_start_time']],
    ['gun start at the event end', { scheduled_start_date: '2026-12-04', scheduled_start_time: '06:00' }, ['scheduled_start_time', 'scheduled_end_time']],
    ['equal start and end', { scheduled_end_date: '2026-12-03', scheduled_end_time: '23:00' }, ['scheduled_end_time']],
    ['end before start', { scheduled_end_date: '2026-12-03', scheduled_end_time: '22:59' }, ['scheduled_end_time']],
    ['end after the event cutoff', { scheduled_end_time: '06:01' }, ['scheduled_end_time']],
    ['incomplete time defers to required validation', { scheduled_start_time: '' }, []],
]) {
    test(name, () => assert.deepEqual(Object.keys(categoryScheduleErrors(event, { ...category, ...changes })), expected));
}
