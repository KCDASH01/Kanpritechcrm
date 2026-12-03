import type { NextFollowUp } from '@/types';

export function dateInZone(date: Date, timezone: string): string {
  return new Intl.DateTimeFormat('sv-SE', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(date);
}

export function dateTimeInput(iso: string, timezone: string): string {
  const date = new Date(iso);
  const time = new Intl.DateTimeFormat('en-GB', { timeZone: timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date);
  return `${dateInZone(date, timezone)}T${time}`;
}

export function formatFollowUp(followUp: NextFollowUp, now: Date): { label: string; tone: NextFollowUp['status'] } {
  const { timezone, at, date, has_time: hasTime } = followUp;
  const due = new Date(at);
  const day = date ?? dateInZone(due, timezone);
  const today = dateInZone(now, timezone);
  const next = new Date(today + 'T00:00:00Z');
  next.setUTCDate(next.getUTCDate() + 1);
  const tomorrow = next.toISOString().slice(0, 10);
  const overdue = day < today || (hasTime && due < now);
  const tone = overdue ? 'overdue' : day === today ? 'due_today' : day === tomorrow ? 'due_tomorrow' : 'upcoming';
  const dateLabel = day === today && !overdue ? 'Today' : day === tomorrow ? 'Tomorrow'
    : new Intl.DateTimeFormat('en-IN', {
      timeZone: 'UTC', day: 'numeric', month: 'short', ...(day.slice(0, 4) !== today.slice(0, 4) ? { year: 'numeric' } : {}),
    }).format(new Date(day + 'T00:00:00Z'));
  const time = hasTime ? new Intl.DateTimeFormat('en-IN', {
    hour: 'numeric', minute: '2-digit', hour12: true, timeZone: timezone,
  }).format(due).replace(/\s+/g, ' ').toLowerCase() : '';
  return { label: time ? `${dateLabel}, ${time}` : dateLabel, tone };
}

export function nextZoneDay(now: number, timezone: string): number {
  const today = dateInZone(new Date(now), timezone);
  let start = now;
  let end = now + 27 * 60 * 60 * 1000;
  while (end - start > 1000) {
    const mid = Math.floor((start + end) / 2);
    if (dateInZone(new Date(mid), timezone) === today) start = mid;
    else end = mid;
  }
  return end;
}
