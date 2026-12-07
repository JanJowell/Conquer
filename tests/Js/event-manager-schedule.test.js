import test from 'node:test';
import assert from 'node:assert/strict';
import { schedulesOverlap, formatBookedSchedule } from '../../public/js/event-manager-schedule.js';

const booking = { title: 'Morning Run', event_date: '2030-06-10', event_end_date: '2030-06-10', start_time: '07:00:00', end_time: '10:00:00' };

for (const [name, changes, expected] of [
    ['overlapping hours', { start_time: '09:00', end_time: '12:00' }, true],
    ['identical schedule', {}, true],
    ['contained schedule', { start_time: '08:00', end_time: '09:00' }, true],
    ['enclosing schedule', { start_time: '06:00', end_time: '11:00' }, true],
    ['back to back after', { start_time: '10:00', end_time: '12:00' }, false],
    ['back to back before', { start_time: '06:00', end_time: '07:00' }, false],
    ['same day separate times', { start_time: '13:00', end_time: '14:00' }, false],
    ['another date', { event_date: '2030-06-11', event_end_date: '2030-06-11' }, false],
    ['multi day overlap', { event_date: '2030-06-09', event_end_date: '2030-06-11' }, true],
    ['overnight overlap', { event_date: '2030-06-09', start_time: '23:00', end_time: '08:00' }, true],
    ['overnight touching boundary', { event_date: '2030-06-09', start_time: '23:00', end_time: '07:00' }, false],
    ['missing candidate time reserves dates', { end_time: '' }, true],
    ['missing start date is not a conflict', { event_date: '' }, false],
    ['legacy end date defaults to start', { event_end_date: null, start_time: '08:00' }, true],
]) {
    test(name, () => assert.equal(schedulesOverlap({ ...booking, ...changes }, booking), expected));
}

test('legacy incomplete bookings reserve overlapping dates', () => {
    assert.equal(schedulesOverlap(booking, { ...booking, end_time: null }), true);
    assert.equal(schedulesOverlap({ ...booking, event_date: '2030-06-11', event_end_date: '2030-06-11' }, { ...booking, start_time: null }), false);
});

test('stored seconds are not truncated into a false available boundary', () => {
    assert.equal(schedulesOverlap({ ...booking, start_time: '10:00', end_time: '12:00' }, { ...booking, end_time: '10:00:30' }), true);
    assert.equal(schedulesOverlap({ ...booking, start_time: '10:01', end_time: '12:00' }, { ...booking, end_time: '10:00:30' }), false);
});

test('conflict display includes the booked date and readable times including seconds', () => {
    assert.match(formatBookedSchedule(booking), /Morning Run .*2030, 7:00 AM to 10:00 AM/);
    assert.match(formatBookedSchedule({ ...booking, event_end_date: '2030-06-11', end_time: '00:05:30' }), /2030 to .*2030, 7:00 AM to 12:05:30 AM/);
    assert.match(formatBookedSchedule({ ...booking, end_time: null }), /times not set/);
});
