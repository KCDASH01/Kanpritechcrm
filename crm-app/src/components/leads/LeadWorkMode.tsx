'use client';

import { useEffect, useRef, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Modal } from '@/components/ui/Modal';
import { Badge } from '@/components/ui/Badge';
import { LeadWhatsAppModal } from './LeadWhatsAppModal';
import { NextFollowUpCell } from './NextFollowUp';
import { leadWorkApi, leadsApi, type LeadWorkDetail, type LeadWorkSession } from '@/lib/api/leads';
import { LEAD_STATUSES, LEAD_STATUS_LABELS } from '@/lib/leadStatuses';
import type { Lead, NextFollowUp } from '@/types';

function errorMessage(error: unknown) {
  const result = (error as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } }).response?.data;
  return Object.values(result?.errors ?? {})[0]?.[0] ?? result?.message ?? 'Unable to save your work. Try again.';
}

export function LeadWorkMode({ session, scope, onClose, onSession, onConvert, onExternal, canPropose, canDraft, followUpNow, onOpenFollowUp }: {
  session: LeadWorkSession; scope: unknown[]; onClose: () => void; onSession: (session: LeadWorkSession) => void;
  onConvert: (lead: Lead) => void; onExternal: (path: string) => void; canPropose: boolean; canDraft: boolean;
  followUpNow: Date; onOpenFollowUp: (followUp: NextFollowUp) => void;
}) {
  const leadId = session.lead_id;
  const closeGuard = useRef<() => boolean>(() => true);
  const detail = useQuery({ queryKey: ['lead-work-detail', ...scope, leadId], enabled: !!leadId,
    queryFn: () => leadWorkApi.detail(leadId!) });

  return <Modal open keyboardDialog title="Lead Work Mode" onClose={() => { if (closeGuard.current()) onClose(); }} maxWidth="max-w-3xl">
    <div className="mb-4 flex flex-wrap gap-3 rounded-xl bg-indigo-50 px-3 py-2 text-xs text-indigo-950" aria-label="Queue progress">
      {session.position !== null && <strong>Lead {session.position} of {session.total}</strong>}
      <span>Completed {session.completed}</span><span>Remaining {session.remaining}</span>
      {session.unavailable > 0 && <span>Unavailable {session.unavailable}</span>}
      {session.new_outside_queue > 0 && <span>New outside queue {session.new_outside_queue}</span>}
    </div>
    {!leadId ? <div className="space-y-3">
      <p className="text-sm text-gray-700">All eligible leads in this queue have been attended or are no longer available.</p>
      <button type="button" onClick={onClose} className="rounded-lg border px-3 py-2 text-sm">Close</button>
    </div> : detail.isError ? <p role="alert" className="text-sm text-red-700">This lead could not be loaded. Close Work Mode and resume to refresh your queue.</p>
      : !detail.data ? <p role="status" className="text-sm text-gray-600">Loading lead…</p>
      : <WorkForm key={leadId} detail={detail.data} session={session} scope={scope} onClose={onClose}
          closeGuard={closeGuard} followUpNow={followUpNow} onOpenFollowUp={onOpenFollowUp}
          onSession={onSession} onConvert={onConvert} onExternal={onExternal} canPropose={canPropose} canDraft={canDraft} />}
  </Modal>;
}

function WorkForm({ detail, session, scope, onClose, closeGuard, onSession, onConvert, onExternal, canPropose, canDraft, followUpNow, onOpenFollowUp }: {
  detail: LeadWorkDetail; session: LeadWorkSession; scope: unknown[]; onClose: () => void; onSession: (session: LeadWorkSession) => void;
  closeGuard: React.MutableRefObject<() => boolean>;
  onConvert: (lead: Lead) => void; onExternal: (path: string) => void; canPropose: boolean; canDraft: boolean;
  followUpNow: Date; onOpenFollowUp: (followUp: NextFollowUp) => void;
}) {
  const { lead } = detail;
  const followUp = detail.followup;
  const qc = useQueryClient();
  const [status, setStatus] = useState<string>(lead.status ?? 'new');
  const [note, setNote] = useState('');
  const [schedule, setSchedule] = useState('');
  const [lostReason, setLostReason] = useState('');
  const [timelineOpen, setTimelineOpen] = useState(false);
  const [whatsApp, setWhatsApp] = useState(false);
  const requestId = useRef<string | undefined>(undefined);
  const dirty = status !== lead.status || !!note.trim() || !!schedule || !!lostReason;
  const scheduled = status === 'followup' || status === 'meeting';
  const canSave = !!note.trim() || !!schedule || (status !== lead.status && status !== 'new');
  const date = (at: string) => new Intl.DateTimeFormat('en-IN', { timeZone: detail.timezone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(at));
  const timeline = useQuery({ queryKey: ['lead-timeline', lead.id, ...scope], queryFn: () => leadsApi.timeline(lead.id), enabled: timelineOpen });

  function refreshLeadWork() {
    for (const prefix of ['leads', 'lead-work', 'lead-work-detail', 'lead-timeline', 'lead-activities', 'lead-notes', 'follow-ups', 'meetings', 'activities', 'calendar-events', 'dashboard', 'schedule-alerts', 'important', 'deals']) {
      void qc.invalidateQueries({ queryKey: [prefix] });
    }
  }

  const save = useMutation({
    mutationFn: () => {
      const commandId = requestId.current ??= crypto.randomUUID();
      return leadWorkApi.saveNext(lead.id, {
        revision: session.revision, command_id: commandId, status: status !== lead.status || scheduled ? status : undefined,
        schedule_at: scheduled && schedule ? schedule : undefined,
        lost_reason: status === 'lost' ? lostReason.trim() || undefined : undefined,
        conversation_note: note.trim() || undefined,
      });
    },
    onSuccess: (next) => { requestId.current = undefined; setNote(''); setSchedule(''); setLostReason(''); onSession(next); refreshLeadWork(); },
  });
  const move = useMutation({
    mutationFn: (action: 'previous' | 'skip' | 'pause') => leadWorkApi.changeSession({
      action, revision: session.revision, lead_id: lead.id, command_id: crypto.randomUUID(),
    }),
    onSuccess: (next, action) => { if (next) onSession(next); if (action === 'pause') onClose(); },
  });
  const busy = save.isPending || move.isPending;
  useEffect(() => {
    closeGuard.current = () => !busy && (!dirty || window.confirm('Discard unsaved changes to this lead?'));
    return () => { closeGuard.current = () => true; };
  }, [busy, closeGuard, dirty]);
  useEffect(() => {
    if (!dirty && !busy) return;
    const guard = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ''; };
    const currentUrl = window.location.href;
    const currentState = window.history.state;
    const guardBack = (event: PopStateEvent) => {
      if (busy || !window.confirm('Discard unsaved changes to this lead?')) {
        event.stopImmediatePropagation();
        window.history.pushState(currentState, '', currentUrl);
      }
    };
    window.addEventListener('beforeunload', guard);
    window.addEventListener('popstate', guardBack, true);
    return () => {
      window.removeEventListener('beforeunload', guard);
      window.removeEventListener('popstate', guardBack, true);
    };
  }, [dirty, busy]);

  function discardThen(action: () => void) {
    if (!busy && (!dirty || window.confirm('Discard unsaved changes to this lead?'))) {
      setStatus(lead.status ?? 'new'); setNote(''); setSchedule(''); setLostReason(''); requestId.current = undefined;
      action();
    }
  }
  const actionClass = 'rounded-lg border px-3 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-50';

  return <div className="space-y-4">
    <div className="flex flex-wrap items-center gap-3"><h3 className="text-lg font-bold text-gray-950">{lead.full_name}</h3><Badge value={lead.status} /></div>
    <dl className="grid grid-cols-2 gap-x-3 gap-y-2 text-sm sm:grid-cols-3">
      {([
        ['Company', lead.company], ['Phone', lead.phone], ['Email', lead.email], ['Requirement', lead.types],
        ['Market', lead.market_type], ['Client type', lead.client_type], ['Business type', lead.business_type], ['Source', lead.source],
        ['Last attended', detail.last_attended_at && date(detail.last_attended_at)],
        ['Next follow-up', <NextFollowUpCell key="next-follow-up" followUp={followUp} now={followUpNow}
          onOpen={followUp ? () => onOpenFollowUp(followUp) : undefined} />],
      ] as const).map(([label, value]) => <div key={label} className="min-w-0"><dt className="text-xs text-gray-500">{label}</dt><dd className="break-words text-gray-900">{value || '—'}</dd></div>)}
    </dl>
    <div className="flex flex-wrap gap-2">
      {lead.phone && <a href={`tel:${lead.phone}`} className={actionClass}>Call</a>}
      {lead.phone && <button type="button" onClick={() => discardThen(() => setWhatsApp(true))} className={actionClass}>WhatsApp</button>}
      {lead.email && <a href={`mailto:${lead.email}`} className={actionClass}>Email</a>}
      {canPropose && <button type="button" onClick={() => discardThen(() => onExternal(`/leads/${lead.id}/proposals/new`))} className={actionClass}>Create Proposal</button>}
      {canDraft && <button type="button" onClick={() => discardThen(() => onExternal(`/billing-invoicing/documents/new?type=proforma&lead_id=${lead.id}`))} className={actionClass}>Create Proforma Invoice</button>}
      <button type="button" onClick={() => discardThen(() => onConvert(lead))} className={actionClass}>Convert to Deal</button>
    </div>
    <details className="rounded-xl border px-3 py-2 text-sm" onToggle={(event) => setTimelineOpen(event.currentTarget.open)}>
      <summary className="cursor-pointer font-semibold">View timeline</summary>
      {timeline.isFetching ? <p>Loading timeline…</p> : timeline.isError ? <p role="alert">Timeline unavailable.</p> : (
        <ul className="mt-2 max-h-36 space-y-1 overflow-y-auto">{(timeline.data ?? []).map((event) => <li key={event.id}>{event.description}</li>)}</ul>
      )}
    </details>
    <details className="rounded-xl border px-3 py-2 text-sm">
      <summary className="cursor-pointer font-semibold">Previous conversation notes</summary>
      {lead.notes && <p className="mt-1 whitespace-pre-wrap">{lead.notes}</p>}
      {detail.notes.map((entry) => <p key={entry.id} className="mt-2 whitespace-pre-wrap border-t pt-2">{entry.content}</p>)}
      {!detail.notes.length && !lead.notes && <p className="mt-1 text-gray-500">No conversation notes yet.</p>}
    </details>
    <form className="space-y-3" onSubmit={(event) => { event.preventDefault(); if (canSave && !busy) save.mutate(); }}>
      <label className="block text-sm font-medium">Update status
        <select value={status} onChange={(event) => { setStatus(event.target.value); requestId.current = undefined; }}
          className="mt-1 block w-full rounded-lg border p-2" disabled={busy}>
          {LEAD_STATUSES.filter((value) => value !== 'converted').map((value) => <option key={value} value={value}>{LEAD_STATUS_LABELS[value]}</option>)}
        </select>
      </label>
      {scheduled && <label className="block text-sm font-medium">{status === 'meeting' ? 'Meeting time' : 'Follow-up reminder'} <span className="text-xs font-normal text-gray-500">({detail.timezone})</span>
        <input type="datetime-local" disabled={busy} required={status !== lead.status} value={schedule} onChange={(event) => { setSchedule(event.target.value); requestId.current = undefined; }}
          className="mt-1 block w-full rounded-lg border p-2" />
      </label>}
      {status === 'lost' && status !== lead.status && <label className="block text-sm font-medium">Lost reason
        <input required value={lostReason} onChange={(event) => { setLostReason(event.target.value); requestId.current = undefined; }} className="mt-1 block w-full rounded-lg border p-2" />
      </label>}
      <label className="block text-sm font-medium">Conversation note
        <textarea rows={3} disabled={busy} maxLength={5000} value={note} onChange={(event) => { setNote(event.target.value); requestId.current = undefined; }}
          className="mt-1 block w-full rounded-lg border p-2" />
      </label>
      {(save.isError || move.isError) && <p role="alert" className="text-sm text-red-700">{errorMessage(save.error ?? move.error)}</p>}
      <div className="flex flex-wrap gap-2">
        <button type="button" disabled={busy || (session.position ?? 0) <= 1} onClick={() => discardThen(() => move.mutate('previous'))} className={actionClass}>Previous Lead</button>
        <button type="button" disabled={busy} onClick={() => discardThen(() => move.mutate('skip'))} className={actionClass}>Skip Lead</button>
        <button type="submit" disabled={busy || !canSave} className="rounded-lg bg-indigo-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Save &amp; Next</button>
        <button type="button" disabled={busy} onClick={() => discardThen(() => move.mutate('pause'))} className={actionClass}>Pause Work</button>
        <button type="button" disabled={busy} onClick={() => discardThen(onClose)} className={actionClass}>Exit Work Mode</button>
      </div>
    </form>
    {whatsApp && <LeadWhatsAppModal lead={lead} onClose={() => setWhatsApp(false)} onSent={() => { setWhatsApp(false); refreshLeadWork(); }} />}
  </div>;
}
