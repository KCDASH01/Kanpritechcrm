'use client';

import { useMutation, useQuery } from '@tanstack/react-query';
import { activitiesApi, type ActivityPayload } from '@/lib/api/activities';
import { formatFollowUp } from '@/lib/followUpDates';
import { ActivityForm } from '@/components/leads/ActivityForm';
import { Modal } from '@/components/ui/Modal';
import type { NextFollowUp } from '@/types';

const colors = {
  overdue: 'text-red-700',
  due_today: 'text-amber-800',
  due_tomorrow: 'text-emerald-700',
  upcoming: 'text-gray-700',
};

export function NextFollowUpCell({ followUp, now, onOpen }: {
  followUp?: NextFollowUp | null;
  now: Date;
  onOpen?: () => void;
}) {
  if (!followUp) return <span className="text-gray-400">—</span>;
  const { label, tone } = formatFollowUp(followUp, now);
  const className = `block whitespace-nowrap text-left text-xs font-medium ${colors[tone]}`;
  return (
    <>
      {onOpen ? <button type="button" aria-label={`Open follow-up scheduled for ${label}`}
        onClick={onOpen} className={`${className} rounded-sm underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-indigo-600`}>{label}</button>
        : <span className={className}>{label}</span>}
      {tone === 'overdue' && <span className="block text-[11px] text-red-700">Overdue</span>}
    </>
  );
}

export function FollowUpEditor({ followUp, canEdit, onClose }: { followUp: NextFollowUp; canEdit: boolean; onClose: () => void }) {
  const activity = useQuery({
    queryKey: ['activity', followUp.id],
    queryFn: () => activitiesApi.get(followUp.id),
    staleTime: 0,
  });
  const mutation = useMutation({
    mutationFn: (payload: ActivityPayload | null) => payload
      ? activitiesApi.update(followUp.id, payload) : activitiesApi.markDone(followUp.id),
    onSuccess: onClose,
  });
  const error = mutation.error as { response?: { data?: { message?: string } } } | null;
  return (
    <Modal open keyboardDialog title="Follow-up details" onClose={onClose}>
      {activity.isFetching && <p role="status" className="text-sm text-gray-500">Loading follow-up…</p>}
      {activity.isError && <p role="alert" className="text-sm text-red-700">This follow-up could not be opened.</p>}
      {!activity.isError && !activity.isFetching && activity.data && (activity.data.is_done
        ? <p className="text-sm text-gray-600">This follow-up has been completed.</p>
        : !activity.data.due_at || !['task', 'call'].includes(activity.data.type)
          ? <p className="text-sm text-gray-600">This follow-up is no longer scheduled.</p>
          : canEdit ? <ActivityForm activity={activity.data} followUpTimezone={followUp.timezone} onClose={onClose}
              onSave={(payload) => mutation.mutate(payload)} onComplete={() => mutation.mutate(null)} saving={mutation.isPending} />
            : <div className="space-y-3 text-sm">
                <p className="font-semibold text-gray-900">{activity.data.title}</p>
                <NextFollowUpCell followUp={{ ...followUp, at: activity.data.due_at, date: activity.data.due_date ?? null,
                  has_time: !activity.data.due_date }} now={new Date()} />
                {activity.data.description && <p className="whitespace-pre-wrap text-gray-600">{activity.data.description}</p>}
                <button type="button" disabled={mutation.isPending} onClick={() => mutation.mutate(null)}
                  className="rounded-lg bg-indigo-600 px-3 py-2 font-semibold text-white disabled:opacity-60">Mark complete</button>
              </div>)}
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error.response?.data?.message ?? 'Could not update this follow-up.'}</p>}
    </Modal>
  );
}
