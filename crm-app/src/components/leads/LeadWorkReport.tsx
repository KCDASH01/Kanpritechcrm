'use client';

import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Modal } from '@/components/ui/Modal';
import { leadWorkApi, type LeadWorkReportFilters } from '@/lib/api/leads';
import { LEAD_STATUS_LABELS, type LeadStatus } from '@/lib/leadStatuses';

const periods = [
  ['today', 'Today'], ['yesterday', 'Yesterday'], ['this_week', 'This Week'], ['last_week', 'Last Week'],
  ['this_month', 'This Month'], ['last_month', 'Last Month'], ['custom', 'Custom Date Range'],
] as const;
const metrics = [
  ['assigned', 'Assigned leads'], ['unique_attended', 'Unique leads attended'], ['activities', 'Qualifying activities'],
  ['never_attended', 'Never attended'], ['not_attended_today', 'Not attended today'], ['new_attended', 'First-time leads attended'],
  ['revisited', 'Previously attended leads revisited'], ['followups_scheduled', 'Follow-ups scheduled or rescheduled'],
  ['followups_completed', 'Follow-ups completed'], ['followups_overdue', 'Overdue follow-ups now'],
  ['proposals_created', 'Proposals created'], ['proformas_created', 'Proformas created'], ['converted', 'Leads converted'],
  ['first_activity', 'First activity in period'], ['last_activity', 'Last activity in period'],
] as const;
const outcomes: LeadStatus[] = ['contacted', 'ringing', 'important', 'followup', 'meeting', 'future_lead', 'not_interested', 'lost', 'converted'];
const control = 'mt-1 block w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm';

export function LeadWorkReport({ scope, employees, departments, canExport, onClose }: {
  scope: unknown[]; employees?: { id: number; name: string }[]; departments?: { id: number; name: string }[];
  canExport: boolean; onClose: () => void;
}) {
  const [filters, setFilters] = useState<LeadWorkReportFilters>({ period: 'today' });
  const valid = filters.period !== 'custom' || (!!filters.date_from && !!filters.date_to && filters.date_from <= filters.date_to);
  const report = useQuery({ queryKey: ['lead-work', 'report', ...scope, filters], enabled: valid, queryFn: () => leadWorkApi.report(filters) });
  const exportCsv = useMutation({
    mutationFn: () => leadWorkApi.exportReport(filters),
    onSuccess: (blob) => {
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `lead-activity-${report.data?.from ?? 'report'}-${report.data?.to ?? ''}.csv`;
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    },
  });
  const update = (patch: Partial<LeadWorkReportFilters>) => setFilters((current) => ({ ...current, ...patch }));
  const value = (key: string) => {
    const item = report.data?.metrics[key];
    if (typeof item === 'number') return item.toLocaleString('en-IN');
    if (item) return new Intl.DateTimeFormat('en-IN', { timeZone: report.data?.timezone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(item));
    return '—';
  };

  return <Modal open keyboardDialog onClose={onClose} title="Lead Activity Report" maxWidth="max-w-5xl">
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <label className="text-xs font-semibold">Period<select className={control} value={filters.period}
          onChange={(event) => update({ period: event.target.value, date_from: undefined, date_to: undefined })}>
          {periods.map(([key, label]) => <option value={key} key={key}>{label}</option>)}</select></label>
        <label className="text-xs font-semibold">Market<select className={control} value={filters.market_type ?? ''}
          onChange={(event) => update({ market_type: event.target.value || undefined })}>
          <option value="">All markets</option><option value="DOMESTIC">Domestic</option><option value="INTERNATIONAL">International</option>
        </select></label>
        {employees && <label className="text-xs font-semibold">Employee<select className={control} value={filters.employee_id ?? ''}
          onChange={(event) => update({ employee_id: Number(event.target.value) || undefined })}>
          <option value="">All employees</option>{employees.map((employee) => <option key={employee.id} value={employee.id}>{employee.name}</option>)}</select></label>}
        {departments && <label className="text-xs font-semibold">Department<select className={control} value={filters.department_id ?? ''}
          onChange={(event) => update({ department_id: Number(event.target.value) || undefined })}>
          <option value="">All departments</option>{departments.map((department) => <option key={department.id} value={department.id}>{department.name}</option>)}</select></label>}
        {filters.period === 'custom' && <>
          <label className="text-xs font-semibold">From<input type="date" className={control} value={filters.date_from ?? ''}
            max={filters.date_to} onChange={(event) => update({ date_from: event.target.value || undefined })} /></label>
          <label className="text-xs font-semibold">To<input type="date" className={control} value={filters.date_to ?? ''}
            min={filters.date_from} onChange={(event) => update({ date_to: event.target.value || undefined })} /></label>
        </>}
      </div>
      {!valid ? <p className="text-sm text-gray-600">Choose a valid date range.</p>
        : report.isError ? <p role="alert" className="text-sm text-red-700">Unable to load this report. Check your filters and try again.</p>
          : !report.data ? <p role="status" className="text-sm text-gray-600">Loading report…</p> : <>
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-600">
              <span>{report.data.from} to {report.data.to} · {report.data.timezone}</span>
              {canExport && <button type="button" onClick={() => exportCsv.mutate()} disabled={exportCsv.isPending}
                className="rounded-lg border px-3 py-2 font-semibold text-indigo-700">{exportCsv.isPending ? 'Exporting…' : 'Export CSV'}</button>}
            </div>
            {exportCsv.isError && <p role="alert" className="text-sm text-red-700">The report could not be exported.</p>}
            <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
              {metrics.map(([key, label]) => <div key={key} className="rounded-xl border bg-gray-50 px-2.5 py-2">
                <dt className="text-xs text-gray-600">{label}</dt><dd className="text-sm font-semibold">{value(key)}</dd></div>)}
            </dl>
            <p className="text-xs text-gray-600">Outcome counts reflect recorded status changes during the selected period.</p>
            {report.data.employees.length ? <div className="overflow-x-auto rounded-xl border">
              <table className="w-full min-w-[720px] text-left text-xs">
                <thead className="bg-gray-50"><tr>{['Employee', 'Unique leads', 'Activities', ...outcomes.map((status) => LEAD_STATUS_LABELS[status])]
                  .map((label) => <th key={label} className="p-2 font-semibold">{label}</th>)}</tr></thead>
                <tbody>{report.data.employees.map((row) => <tr key={row.id} className="border-t">
                  <th scope="row" className="p-2 font-semibold">{row.name}</th><td className="p-2">{row.unique_leads}</td><td className="p-2">{row.activities}</td>
                  {outcomes.map((status) => <td key={status} className="p-2">{row.outcomes[status] ?? 0}</td>)}
                </tr>)}</tbody>
              </table>
            </div> : <p className="text-sm text-gray-600">No qualifying activities in this period.</p>}
          </>}
    </div>
  </Modal>;
}
