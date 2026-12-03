import Link from 'next/link';
import type { LeadWorkSummary as Summary } from '@/lib/api/leads';
import type { Lead } from '@/types';

const cards = [
  ['attended_today', 'Attended Today'],
  ['not_attended_today', 'Not Attended Today'],
  ['never_attended', 'Never Attended'],
  ['followup_today', 'Follow-ups Due Today'],
  ['followup_overdue', 'Overdue Follow-ups'],
] as const;

export const workActivityOptions = [
  ...cards, ['followup_upcoming', 'Upcoming Follow-ups'], ['followup_none', 'No Scheduled Follow-up'],
  ['attended_yesterday', 'Attended Yesterday'], ['attended_7', 'Attended in Last 7 Days'],
  ['attended_30', 'Attended in Last 30 Days'], ['inactive_3', 'Inactive for 3 Days'],
  ['inactive_7', 'Inactive for 7 Days'], ['inactive_15', 'Inactive for 15 Days'], ['inactive_30', 'Inactive for 30 Days'],
] as const;

export const workSortOptions = [
  ['newest', 'Newest Leads First'], ['oldest', 'Oldest Leads First'],
  ['oldest_unattended', 'Oldest Unattended First'], ['newest_unattended', 'Newest Unattended First'],
  ['least_recently_attended', 'Least Recently Attended First'], ['most_recently_attended', 'Most Recently Attended First'],
  ['followup_priority', 'Follow-up Priority'],
  ['followup_earliest', 'Next Follow-up (Earliest)'], ['followup_latest', 'Next Follow-up (Latest)'],
  ['followup_overdue_first', 'Overdue Follow-ups First'],
] as const;

function exact(at: string, zone: string) {
  return new Intl.DateTimeFormat('en-IN', { timeZone: zone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(at));
}

function dayStamp(date: Date, zone: string) {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone: zone, year: 'numeric', month: 'numeric', day: 'numeric' })
    .formatToParts(date);
  const get = (type: string) => Number(parts.find((part) => part.type === type)?.value);
  return Date.UTC(get('year'), get('month') - 1, get('day'));
}

export function LastAttendedCell({ attendance, timezone }: { attendance: Lead['work_attendance']; timezone: string }) {
  if (!attendance) return <span className="text-gray-500">—</span>;
  if (!attendance.at) return <span className="text-gray-500">{attendance.state === 'unknown' ? 'History unknown' : 'Never attended'}</span>;
  const date = new Date(attendance.at);
  const days = (dayStamp(new Date(), timezone) - dayStamp(date, timezone)) / 86400000;
  const time = new Intl.DateTimeFormat('en-IN', { timeZone: timezone, timeStyle: 'short' }).format(date);
  const display = days === 0 ? `Today, ${time}` : days === 1 ? `Yesterday, ${time}` : days < 7 && days > 1 ? `${days} days ago`
    : new Intl.DateTimeFormat('en-IN', { timeZone: timezone, dateStyle: 'medium' }).format(date);
  return <><time dateTime={attendance.at} title={exact(attendance.at, timezone)}><span aria-hidden="true">{display}</span><span className="sr-only">{exact(attendance.at, timezone)}</span></time>
    {attendance.actor && <span className="block text-xs text-gray-500">{attendance.actor}</span>}</>;
}

export function LeadWorkSummary({ summary, selected, onSelect, error }: { summary?: Summary; selected: string; onSelect: (key: string) => void; error: boolean }) {
  return <section aria-label="Lead work summary" className="space-y-2">
    <div className="grid grid-cols-2 gap-2 md:grid-cols-5">
      {cards.map(([key, label]) => <button key={key} type="button" aria-pressed={selected === key}
        onClick={() => onSelect(selected === key ? '' : key)}
        className={`rounded-xl border px-3 py-2 text-left ${selected === key ? 'border-indigo-300 bg-indigo-50' : 'border-gray-200 bg-white hover:border-indigo-200'}`}>
        <span className="block text-xs font-medium text-gray-600">{label}</span>
        <span className="block text-lg font-semibold text-gray-900">{summary?.counts[key] ?? '—'}</span>
      </button>)}
    </div>
    {error && <p role="status" className="text-xs text-gray-600">The work summary is temporarily unavailable.</p>}
    {summary?.last_attended && <div className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border bg-white px-3 py-2 text-xs text-gray-600">
      <span className="font-semibold text-gray-900">Last attended · {summary.last_attended.lead_name}</span>
      <span>{summary.last_attended.description}</span>
      <time dateTime={summary.last_attended.at}>{exact(summary.last_attended.at, summary.timezone)}</time>
      <Link className="font-semibold text-indigo-700 hover:underline" href={`/leads/${summary.last_attended.lead_id}`}>Open lead</Link>
    </div>}
  </section>;
}
