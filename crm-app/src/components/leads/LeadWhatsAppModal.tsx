'use client';

import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Modal } from '@/components/ui/Modal';
import { leadsApi, type LeadFilters } from '@/lib/api/leads';
import { whatsappTemplatesApi } from '@/lib/api/whatsappTemplates';
import { toWhatsAppNumber } from '@/lib/phone';
import type { Lead } from '@/types';

export function LeadWhatsAppModal({ lead, onClose, onSent, workView }: { lead: Lead; onClose: () => void; onSent: () => void; workView?: LeadFilters }) {
  const [opened, setOpened] = useState<{ message: string; key: string }>();
  const { data: templates, isPending } = useQuery({ queryKey: ['whatsapp-templates'], queryFn: whatsappTemplatesApi.list });
  const confirm = useMutation({
    mutationFn: ({ message, key }: NonNullable<typeof opened>) => leadsApi.confirmWhatsApp(lead.id, message, key, workView),
    onSuccess: onSent,
  });

  function openWhatsApp(template: string) {
    if (!lead.phone) return;
    const message = template.replace(/\{\{name\}\}/g, lead.full_name).replace(/\{\{company\}\}/g, lead.company ?? '');
    const key = crypto.randomUUID();
    window.open(`https://wa.me/${toWhatsAppNumber(lead.phone)}?text=${encodeURIComponent(message)}`, '_blank', 'noopener,noreferrer');
    confirm.reset();
    setOpened({ message, key });
  }

  return <Modal open keyboardDialog onClose={onClose} title={`WhatsApp — ${lead.full_name}`} maxWidth="max-w-md">
    <div className="space-y-3">
      {!lead.phone ? <p className="text-sm text-amber-700">This lead has no phone number.</p>
        : isPending ? <p className="text-sm text-gray-500">Loading templates…</p>
        : !templates?.length ? <p className="text-sm text-gray-500">No WhatsApp templates are available.</p>
        : templates.map((template) => <button key={template.id} type="button" disabled={confirm.isPending}
            onClick={() => openWhatsApp(template.message)} className="block w-full rounded-xl border px-3 py-2 text-left text-sm hover:bg-green-50">
          <span className="block font-semibold text-green-700">{template.name}</span>
          {template.message.replace(/\{\{name\}\}/g, lead.full_name).replace(/\{\{company\}\}/g, lead.company ?? '')}
        </button>)}
      {opened && <div className="rounded-xl bg-green-50 p-3">
        <p className="mb-2 text-sm text-gray-700">After you send the message in WhatsApp, confirm it here to record the activity.</p>
        <button type="button" onClick={() => confirm.mutate(opened)} disabled={confirm.isPending}
          className="rounded-lg bg-green-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">
          {confirm.isPending ? 'Recording…' : 'Confirm message sent'}
        </button>
        {confirm.isError && <p role="alert" className="mt-2 text-sm text-red-700">Could not record the message. Try confirming again.</p>}
      </div>}
      <button type="button" onClick={onClose} className="w-full rounded-xl border py-2 text-sm text-gray-600">Close</button>
    </div>
  </Modal>;
}
