/** Today's date as YYYY-MM-DD in the device's own time zone (never UTC: before 05:30 IST `toISOString()` is yesterday). */
export function todayIso(now: Date = new Date()): string {
    return isoDate(now);
}

/** A date as YYYY-MM-DD in local time. */
export function isoDate(d: Date): string {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

/** The local date `days` days before `from` (default today), as YYYY-MM-DD. */
export function daysAgoIso(days: number, from: Date = new Date()): string {
    const d = new Date(from.getFullYear(), from.getMonth(), from.getDate() - days);
    return isoDate(d);
}
