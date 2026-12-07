// Match EventManagerAvailability: touching boundaries are allowed, and missing
// times conservatively reserve the overlapping dates. Values use app-local time.
export function schedulesOverlap(candidate, existing) {
    if (!candidate.event_date || !existing.event_date) return false;
    const candidateEnd = candidate.event_end_date || candidate.event_date;
    const existingEnd = existing.event_end_date || existing.event_date;
    if (candidate.event_date > existingEnd || candidateEnd < existing.event_date) return false;
    if (![candidate.start_time, candidate.end_time, existing.start_time, existing.end_time].every(Boolean)) return true;
    const stamp = (date, time) => `${date}T${time.length === 5 ? time + ':00' : time}`;
    return stamp(candidate.event_date, candidate.start_time) < stamp(existingEnd, existing.end_time)
        && stamp(candidateEnd, candidate.end_time) > stamp(existing.event_date, existing.start_time);
}

export function formatBookedSchedule(event) {
    const date = (value) => new Date(`${value}T00:00:00`).toLocaleDateString(undefined,
        { month: 'short', day: 'numeric', year: 'numeric' });
    const time = (value) => {
        const [hour, minute, second] = value.split(':');
        const seconds = second && second !== '00' ? ':' + second : '';
        return `${Number(hour) % 12 || 12}:${minute}${seconds} ${Number(hour) < 12 ? 'AM' : 'PM'}`;
    };
    const endDate = event.event_end_date || event.event_date;
    const dates = event.event_date === endDate ? date(event.event_date) : `${date(event.event_date)} to ${date(endDate)}`;
    const times = event.start_time && event.end_time ? `, ${time(event.start_time)} to ${time(event.end_time)}` : ' (times not set)';
    return `${event.title} (${dates}${times})`;
}
