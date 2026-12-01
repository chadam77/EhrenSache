const dateFormat = new Intl.DateTimeFormat('de-DE', {
    weekday: 'short',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: 'UTC'
});

export function formatGroupPollDate(date) {
    return dateFormat.format(new Date(date + 'T00:00:00Z'));
}

export function formatGroupPollOption({ date, time, end_time, end_date }) {
    const day = formatGroupPollDate(date);
    if (end_time) {
        return time ? `${day}, ${time}–${end_time} Uhr` : `${day}, bis ${end_time} Uhr`;
    }
    const start = time ? `${day}, ${time} Uhr` : day;
    return end_date && end_date !== date ? start + ' – ' + formatGroupPollDate(end_date) : start;
}
