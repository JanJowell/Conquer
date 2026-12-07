// Anchor feedback to Laravel's clock and timezone, not the device's wall clock.
// Server validation remains authoritative if a page is stale or JS unavailable.
export function createSubmissionClock(serverNow, timeZone, elapsed = () => performance.now()) {
    if (typeof serverNow !== 'number' || !Number.isFinite(serverNow) || typeof timeZone !== 'string' || !timeZone.trim()) return null;
    try {
        const formatter = new Intl.DateTimeFormat('en-CA', {
            timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
        });
        formatter.format(new Date(serverNow)); // Validate the zone and timestamp once.
        const started = elapsed();
        return () => {
            const parts = Object.fromEntries(formatter.formatToParts(
                new Date(serverNow + Math.max(0, elapsed() - started)),
            ).map(({ type, value }) => [type, value]));
            return {
                date: `${parts.year}-${parts.month}-${parts.day}`,
                time: `${parts.hour}:${parts.minute}:${parts.second}`,
            };
        };
    } catch { return null; }
}

export function submissionDateErrors({ event_date: date, start_time: time }, clock) {
    if (!clock || !/^\d{4}-\d{2}-\d{2}$/.test(date || '')) return {};
    if (date < clock.date) {
        return { event_date: 'Choose today or a future event date before submitting for review.' };
    }
    if (date === clock.date && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(time || '') && `${time}:00` <= clock.time) {
        return { start_time: 'Choose a future event start time before submitting for review.' };
    }
    return {};
}

const dateValue = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? value : '';
const timeValue = (value) => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value || '');
const latestDate = (...values) => values.map(dateValue).sort().at(-1) || '';

// Calendar bounds never rewrite entered values. Existing events omit today's
// floor so historical schedules remain editable; review still checks the clock.
export function submissionDateBounds(event, category = {}, floor = '') {
    const start = dateValue(event.event_date);
    const end = dateValue(event.event_end_date);
    const minimum = latestDate(floor, start);
    return {
        event_date: { min: dateValue(floor), max: '' },
        event_end_date: { min: minimum, max: '' },
        registration_deadline: { min: dateValue(floor), max: start },
        scheduled_start_date: { min: minimum, max: end },
        scheduled_end_date: { min: latestDate(minimum, category.scheduled_start_date), max: end },
    };
}

// Compare local schedule strings, not browser-zone Date objects. Match the
// existing server rules, including overnight/multi-day events and equal cutoffs.
export function categoryScheduleErrors(event, category) {
    if (!['scheduled_start_date', 'scheduled_end_date'].every((key) => dateValue(category[key]))
        || !['scheduled_start_time', 'scheduled_end_time'].every((key) => timeValue(category[key]))
        || !dateValue(event.event_date) || !dateValue(event.event_end_date)) return {};
    const start = `${category.scheduled_start_date}T${category.scheduled_start_time}:00`;
    const end = `${category.scheduled_end_date}T${category.scheduled_end_time}:00`;
    const eventStart = `${event.event_date}T${timeValue(event.start_time) ? event.start_time + ':00' : '00:00:00'}`;
    const eventEnd = `${event.event_end_date}T${timeValue(event.end_time) ? event.end_time + ':00' : '23:59:59'}`;
    const errors = {};
    if (start < eventStart) errors.scheduled_start_time = 'The gun start cannot be before the event starts.';
    else if (start >= eventEnd) errors.scheduled_start_time = 'The gun start must be before the event ends.';
    if (end <= start) errors.scheduled_end_time = 'The category end date and time must be after its gun start.';
    else if (end > eventEnd) errors.scheduled_end_time = 'The category cannot end after the event ends.';
    return errors;
}
