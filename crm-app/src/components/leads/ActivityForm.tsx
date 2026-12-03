'use client';

import { useState } from 'react';
import type { ActivityPayload } from '@/lib/api/activities';
import type { Activity } from '@/types';
import { dateTimeInput } from '@/lib/followUpDates';

export function ActivityForm({ activity, onClose, onSave, saving, timezone, followUpTimezone, onComplete }: {
  activity?: Activity | null;
  onClose: () => void;
  onSave: (d: ActivityPayload) => void;
  saving?: boolean;
  timezone?: string;
  followUpTimezone?: string;
  onComplete?: () => void;
}) {
  const subjectType = activity?.subject_type?.split('\\').pop()?.toLowerCase() === 'deal' ? 'deal' : 'lead';
  const editTimezone = followUpTimezone ?? (subjectType === 'lead' && activity?.subject_id ? timezone : undefined);
  const originalDue = activity?.due_at ? (editTimezone ? dateTimeInput(activity.due_at, editTimezone) : activity.due_at.substring(0, 16)) : '';
  const [form, setForm] = useState<ActivityPayload>({
    subject_type: subjectType,
    subject_id:   activity?.subject_id ?? 0,
    type:         activity?.type ?? 'task',
    title:        activity?.title ?? '',
    description:  activity?.description ?? '',
    due_at:       originalDue,
    due_date:     activity?.due_date,
    priority:     activity?.priority ?? 'medium',
  });

  const set = (k: keyof ActivityPayload, v: unknown) => setForm((f) => ({ ...f, [k]: v }));
  const [dateOnly, setDateOnly] = useState(!!activity?.due_date);
  const [date, setDate] = useState(activity?.due_date ?? form.due_at?.slice(0, 10) ?? '');

  const inputCls = 'w-full border border-gray-200 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 transition-shadow';

  return (
    <div className="space-y-4">
      <div>
        <label className="block text-xs font-semibold text-gray-600 mb-1.5">Title *</label>
        <input
          value={form.title}
          onChange={(e) => set('title', e.target.value)}
          placeholder="e.g. Follow-up call with client"
          className={inputCls}
        />
      </div>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1.5">Type</label>
          <select value={form.type} onChange={(e) => {
            set('type', e.target.value);
            if (!['call', 'task'].includes(e.target.value)) setDateOnly(false);
          }} className={inputCls}>
            {(followUpTimezone ? ['call', 'task'] : ['call', 'email', 'meeting', 'task', 'note', 'deadline']).map((t) => (
              <option key={t} value={t}>{t.charAt(0).toUpperCase() + t.slice(1)}</option>
            ))}
          </select>
        </div>
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1.5">Priority</label>
          <select value={form.priority} onChange={(e) => set('priority', e.target.value)} className={inputCls}>
            {['low', 'medium', 'high'].map((p) => (
              <option key={p} value={p}>{p.charAt(0).toUpperCase() + p.slice(1)}</option>
            ))}
          </select>
        </div>
      </div>

      <div>
        <label htmlFor="activity-due" className="block text-xs font-semibold text-gray-600 mb-1.5">
          {dateOnly ? 'Due date' : 'Due date and time'}{(followUpTimezone || (form.subject_type === 'lead' && !!form.subject_id && timezone))
            && ` (${followUpTimezone ?? timezone})`}
        </label>
        <input
          id="activity-due" type={dateOnly ? 'date' : 'datetime-local'}
          value={dateOnly ? date : form.due_at ?? ''}
          onChange={(e) => dateOnly ? setDate(e.target.value) : set('due_at', e.target.value)}
          className={inputCls}
        />
        {(form.type === 'call' || form.type === 'task') && <label className="mt-2 flex items-center gap-2 text-xs text-gray-600">
          <input type="checkbox" checked={dateOnly} onChange={(event) => {
            const only = event.target.checked;
            if (only) setDate(form.due_at?.slice(0, 10) || date);
            else set('due_at', activity?.due_date ? '' : form.due_at);
            setDateOnly(only);
          }} />
          Date only
        </label>}
      </div>

      {!followUpTimezone && <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1.5">Subject Type</label>
          <select value={form.subject_type} onChange={(e) => set('subject_type', e.target.value)} className={inputCls}>
            <option value="lead">Lead</option>
            <option value="deal">Deal</option>
          </select>
        </div>
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1.5">Subject ID</label>
          <input
            type="number"
            min={1}
            value={form.subject_id || ''}
            onChange={(e) => set('subject_id', Number(e.target.value))}
            placeholder="ID"
            className={inputCls}
          />
        </div>
      </div>}

      <div>
        <label className="block text-xs font-semibold text-gray-600 mb-1.5">Description</label>
        <textarea
          rows={3}
          value={form.description ?? ''}
          onChange={(e) => set('description', e.target.value)}
          placeholder="Optional notes…"
          className={`${inputCls} resize-none`}
        />
      </div>

      <div className="flex gap-3 pt-2">
        <button
          onClick={() => {
            const dueAt = form.due_at === originalDue && !activity?.due_date ? activity?.due_at : form.due_at;
            const payload = { ...form, due_at: dateOnly ? null : dueAt ?? null, due_date: dateOnly ? date : null };
            if (followUpTimezone) {
              delete payload.subject_type;
              delete payload.subject_id;
            }
            onSave(payload);
          }}
          disabled={saving || !form.title.trim() || (dateOnly && !date) || (!!followUpTimezone && !dateOnly && !form.due_at)}
          className="flex-1 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white font-semibold
                     py-2.5 rounded-xl text-sm flex items-center justify-center gap-2 transition-colors"
        >
          {saving && (
            <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
              <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
              <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
            </svg>
          )}
          {activity ? 'Save Changes' : 'Create Activity'}
        </button>
        <button onClick={onClose} className="px-5 text-sm text-gray-500 hover:text-gray-700 border border-gray-200 rounded-xl transition-colors">
          Cancel
        </button>
      </div>
      {onComplete && <button type="button" disabled={saving} className="text-sm font-semibold text-emerald-700 disabled:opacity-50"
        onClick={onComplete}>Mark complete</button>}
    </div>
  );
}
