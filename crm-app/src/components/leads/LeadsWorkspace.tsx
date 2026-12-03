'use client';

import { useState, useRef, useEffect } from 'react';
import { createPortal } from 'react-dom';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { useQuery, useMutation, useQueryClient, keepPreviousData } from '@tanstack/react-query';
import { motion, AnimatePresence } from 'framer-motion';
import { leadsApi, leadWorkApi, type LeadWorkSession, type LeadPayload, type LeadTimelineEntry, type ConvertPayload, type LeadFilters, type LeadListResponse } from '@/lib/api/leads';
import { LeadWhatsAppModal } from '@/components/leads/LeadWhatsAppModal';
import { LeadWorkSummary, LastAttendedCell, workActivityOptions, workSortOptions } from '@/components/leads/LeadWorkSummary';
import { FollowUpEditor, NextFollowUpCell } from '@/components/leads/NextFollowUp';
import { nextZoneDay } from '@/lib/followUpDates';
import { LeadWorkMode } from '@/components/leads/LeadWorkMode';
import { LeadWorkReport } from '@/components/leads/LeadWorkReport';
import { billingInvoicingApi } from '@/lib/api/billingInvoicing';
import { pipelinesApi } from '@/lib/api/pipelines';
import { employeesApi } from '@/lib/api/employees';
import { useAuthStore } from '@/store/authStore';
import { getLimits } from '@/lib/planLimits';
import { PlanLimitBar } from '@/components/ui/PlanLimitBar';
import { subscriptionApi } from '@/lib/api/subscription';
import type { Lead } from '@/types';
import { Modal } from '@/components/ui/Modal';
import { Badge } from '@/components/ui/Badge';
import { SkeletonTable } from '@/components/ui/Skeleton';
import { TIMELINE_CONFIG } from '@/lib/timeline';
import { ReminderModal } from '@/components/leads/ReminderModal';
import { ScheduleStatusModal } from '@/components/leads/ScheduleStatusModal';
import { RemarkStatusModal } from '@/components/leads/RemarkStatusModal';
import { ConvertToDealFormFromLead } from '@/components/leads/ConvertToDealForm';
import { LEAD_STATUSES, LEAD_STATUS_LABELS, LEAD_STATUS_MENU, isScheduledLeadStatus, isRemarkLeadStatus, type ScheduledLeadStatus, type RemarkLeadStatus } from '@/lib/leadStatuses';
import { LEAD_TYPES, LEAD_TYPE_LABELS, leadTypeLabel } from '@/lib/leadTypes';
import { clientsApi } from '@/lib/api/clients';
import type { Client } from '@/types';

// ── Constants ─────────────────────────────────────────────────────────────────

const LOST_REASONS = [
  'Price too high',
  'Went with competitor',
  'No budget',
  'No response',
  'Not a fit',
  'Other',
];

// ── Helpers ───────────────────────────────────────────────────────────────────
const AVATAR_GRADIENTS = [
  'from-indigo-400 to-violet-500', 'from-emerald-400 to-teal-500',
  'from-blue-400 to-sky-500',      'from-pink-400 to-rose-500',
  'from-amber-400 to-orange-500',  'from-purple-400 to-fuchsia-500',
];

const inputCls = 'w-full border border-gray-200 rounded-xl px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-shadow bg-white';

function formatLeadDateDisplay(iso?: string) {
  const d = iso ? new Date(`${iso}T00:00:00`) : new Date();
  return d.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' });
}

function formatLeadTableDate(lead: Lead) {
  const iso = lead.lead_date ?? lead.created_at;
  if (!iso) return '—';
  const d = lead.lead_date ? new Date(`${iso}T00:00:00`) : new Date(iso);
  return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
}

// ── Lead form (create / edit) ─────────────────────────────────────────────────
export function LeadForm({ lead, presetClientId, onSave, onClose, saving, phoneError, onPhoneChange }: {
  lead?: Lead | null;
  presetClientId?: number;
  onSave: (d: LeadPayload) => void;
  onClose: () => void;
  saving?: boolean;
  phoneError?: string | null;
  onPhoneChange?: () => void;
}) {
  const isPaidPlan = useAuthStore((s) => s.isPaidPlan)();
  const isAdmin    = useAuthStore((s) => s.isAdmin)();
  const isRecurringLead = lead?.business_type === 'RECURRING';

  const { data: employees, isLoading: employeesLoading } = useQuery({
    queryKey: ['employees', { role: 'employee' }],
    queryFn:  () => employeesApi.list({ role: 'employee' }),
    enabled:  isPaidPlan && isAdmin,
    staleTime: 5 * 60_000,
    retry:    false,
  });

  const employeeOptions = employees ?? [];

  const {
    data: catalogueOptions = [],
    isLoading: catalogueLoading,
    isError: catalogueError,
  } = useQuery({
    queryKey: ['lead-catalogue-options'],
    queryFn: leadsApi.catalogueOptions,
    staleTime: 0,
    refetchOnMount: 'always',
    retry: 1,
  });
  const [catalogueSearch, setCatalogueSearch] = useState('');

  const [form, setForm] = useState<LeadPayload>({
    client_type: lead?.client_type ?? (presetClientId ? 'EXISTING' : 'NEW'),
    client_id: lead?.client_id ?? presetClientId ?? null,
    business_type: lead?.business_type ?? 'ONE_TIME',
    market_type: lead?.market_type ?? 'DOMESTIC',
    first_name: lead?.first_name ?? '',
    last_name:  lead?.last_name  ?? '',
    email:      lead?.email      ?? '',
    phone:      lead?.phone      ?? '',
    company:    lead?.company    ?? '',
    job_title:  lead?.job_title  ?? '',
    website:    lead?.website    ?? '',
    status:     lead?.status     ?? 'new',
    source:     lead?.source     ?? 'manual',
    types:      lead?.types      ?? '',
    assigned_to: lead?.assigned_to?.id ?? null,
    city:       lead?.city       ?? '',
    state:      lead?.state      ?? '',
    country:    lead?.country    ?? '',
    notes:      lead?.notes      ?? '',
    expected_value: lead?.expected_value ?? null,
    currency: lead?.currency ?? 'INR',
    recurring_frequency: isRecurringLead ? (lead.recurring_frequency ?? 'MONTHLY') : null,
    recurring_amount: isRecurringLead ? (lead.recurring_amount ?? null) : null,
    recurring_start_date: isRecurringLead ? (lead.recurring_start_date ?? null) : null,
    recurring_end_type: isRecurringLead ? (lead.recurring_end_type ?? 'ONGOING') : null,
    recurring_end_date: isRecurringLead ? (lead.recurring_end_date ?? null) : null,
    next_billing_date: isRecurringLead ? (lead.next_billing_date ?? null) : null,
    billing_cycles: isRecurringLead ? (lead.billing_cycles ?? null) : null,
    contract_value: isRecurringLead ? (lead.contract_value ?? null) : null,
  });
  const [selectedClientPhone, setSelectedClientPhone] = useState<string | null>(null);
  const phoneValue = form.phone ?? '';
  const phoneInvalid = phoneValue !== '' &&
    !(lead && phoneValue === lead.phone) &&
    !(form.client_type === 'EXISTING' &&
      form.client_id &&
      selectedClientPhone !== null &&
      phoneValue === selectedClientPhone) &&
    !(/^[6-9][0-9]{9}$/.test(phoneValue) ||
      /^\+[1-9][0-9]{7,14}$/.test(phoneValue));

  const phoneValidationError = phoneInvalid
    ? 'Enter a valid phone number without spaces or special characters. Only a leading + is allowed for the country code.'
    : null;

  const [clientSearch, setClientSearch] = useState('');

  const duplicateTerm = form.client_type === 'EXISTING'
    ? clientSearch
    : (form.email?.trim() || form.phone?.trim() || form.company?.trim() || '');
  const { data: clientResults, isFetching: clientsLoading } = useQuery({
    queryKey: ['clients', 'lead-picker', duplicateTerm],
    queryFn: () => clientsApi.list({ search: duplicateTerm, per_page: 8 }),
    enabled: duplicateTerm.length >= 2,
    staleTime: 30_000,
  });
  const { data: presetClient } = useQuery({
    queryKey: ['client', presetClientId],
    queryFn: () => clientsApi.get(presetClientId!),
    enabled: !!presetClientId && !lead,
  });

  const applyClient = (client: Client) => {
    setSelectedClientPhone(client.phone ?? '');
    setForm((f) => ({
      ...f, client_type: 'EXISTING', client_id: client.id,
      first_name: client.first_name ?? '', last_name: client.last_name ?? '', company: client.company ?? '',
      email: client.email ?? '', phone: client.phone ?? '', job_title: client.job_title ?? '',
      website: client.website ?? '', city: client.city ?? '', state: client.state ?? '', country: client.country ?? '',
    }));
    setClientSearch(client.company || client.full_name);
    onPhoneChange?.();
  };

  useEffect(() => {
    if (presetClient?.client) applyClient(presetClient.client);
  // apply once when the requested client loads
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [presetClient?.client.id]);

  const set = (k: keyof LeadPayload, v: string) => {
    if (k === 'phone') onPhoneChange?.();
    setForm((f) => ({ ...f, [k]: v }));
  };
  const number = (k: keyof LeadPayload, v: string) => setForm((f) => ({ ...f, [k]: v === '' ? null : Number(v) }));

  const addFrequency = (iso: string, frequency?: string | null) => {
    if (!iso) return null;
    const d = new Date(`${iso}T00:00:00`);
    const months = frequency === 'QUARTERLY' ? 3 : frequency === 'HALF_YEARLY' ? 6 : frequency === 'YEARLY' ? 12 : 1;
    d.setMonth(d.getMonth() + months);
    return d.toISOString().slice(0, 10);
  };

  const calculatedContract = form.recurring_amount && form.billing_cycles
    ? Number(form.recurring_amount) * Number(form.billing_cycles) : null;
  const normalizedCatalogueSearch = catalogueSearch.trim().toLowerCase();
  const visibleCatalogueOptions = catalogueOptions.filter((item) => item.id === form.catalogue_item_id || !normalizedCatalogueSearch ||
    [item.name, item.code, item.category].some((value) => value?.toLowerCase().includes(normalizedCatalogueSearch)));
  const productOptions = visibleCatalogueOptions.filter((item) => item.type === 'product');
  const serviceOptions = visibleCatalogueOptions.filter((item) => item.type === 'service');
  const currentRequirementIsLegacy = !!form.types && !form.catalogue_item_id &&
    !LEAD_TYPES.includes(form.types as (typeof LEAD_TYPES)[number]);
  const requirementSelectValue = form.catalogue_item_id
    ? `catalogue:${form.catalogue_item_id}`
    : form.types ? `legacy:${form.types}` : '';

  const selectRequirement = (value: string) => {
    if (value.startsWith('catalogue:')) {
      const id = Number(value.slice('catalogue:'.length));
      const item = catalogueOptions.find((option) => option.id === id);
      if (item) {
        setForm((current) => ({ ...current, catalogue_item_id: item.id, types: item.name }));
      }
      return;
    }

    const legacyValue = value.startsWith('legacy:') ? value.slice('legacy:'.length) : '';
    setForm((current) => ({ ...current, catalogue_item_id: null, types: legacyValue }));
  };
  const canSubmit = !phoneInvalid && !!form.types && !!form.client_type && !!form.business_type && !!form.market_type
    && (form.client_type === 'EXISTING' ? !!form.client_id : !!form.first_name.trim())
    && (form.business_type !== 'RECURRING' || (!!form.recurring_frequency && !!form.recurring_amount && !!form.recurring_start_date
      && (form.recurring_end_type !== 'FIXED' || !!form.recurring_end_date)));

  const submit = () => onSave(form.business_type === 'RECURRING' ? {
    ...form,
    contract_value: calculatedContract ?? form.contract_value ?? null,
    next_billing_date: form.next_billing_date || addFrequency(form.recurring_start_date ?? '', form.recurring_frequency),
  } : {
    ...form,
    recurring_frequency: null,
    recurring_amount: null,
    recurring_start_date: null,
    recurring_end_type: null,
    recurring_end_date: null,
    next_billing_date: null,
    billing_cycles: null,
    contract_value: null,
  });

  const field = (key: keyof LeadPayload, label: string, type = 'text', required = false, readOnly = false) => (
    <div>
      <label className="block text-xs font-semibold text-gray-600 mb-1">{label}{required ? ' *' : ''}</label>
      <input type={type} value={(form[key] as string | number | null) ?? ''} readOnly={readOnly}
        onChange={(e) => type === 'number' ? number(key, e.target.value) : set(key, e.target.value)}
        className={`${inputCls} ${readOnly ? 'bg-gray-50 text-gray-500' : ''} ${key === 'phone' && (phoneValidationError || phoneError) ? 'border-red-300 ring-1 ring-red-200' : ''}`} />
      {key === 'phone' && (phoneValidationError || phoneError) && (
        <p className="mt-1 text-xs text-red-600" role="alert">
          {phoneValidationError || phoneError}
        </p>
      )}
    </div>
  );

  return (
    <div className="max-h-[72vh] space-y-5 overflow-y-auto px-1 pb-1">
      <section>
        <h3 className="text-xs font-bold uppercase tracking-wider text-indigo-600 mb-3">Client Information</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
          <div><label className="block text-xs font-semibold text-gray-600 mb-1">Lead Date</label><input value={formatLeadDateDisplay(lead?.lead_date)} readOnly className={`${inputCls} bg-gray-50 text-gray-500`} /></div>
          <div>
            <label className="block text-xs font-semibold text-gray-600 mb-1">Client Type *</label>
            <select value={form.client_type} onChange={(e) => setForm((f) => ({ ...f, client_type: e.target.value as 'NEW' | 'EXISTING', client_id: e.target.value === 'NEW' ? null : f.client_id }))} className={inputCls}>
              <option value="NEW">New Client</option><option value="EXISTING">Existing Client</option>
            </select>
          </div>
          <div>
            <label className="block text-xs font-semibold text-gray-600 mb-1">Market Type *</label>
            <select value={form.market_type} onChange={(e) => setForm((f) => ({ ...f, market_type: e.target.value as 'DOMESTIC' | 'INTERNATIONAL' }))} className={inputCls}>
              <option value="DOMESTIC">Domestic</option><option value="INTERNATIONAL">International</option>
            </select>
          </div>
          {form.client_type === 'EXISTING' && (
            <div className="md:col-span-2 lg:col-span-3 relative">
              <label className="block text-xs font-semibold text-gray-600 mb-1">Select Existing Client *</label>
              <input value={clientSearch} onChange={(e) => { setClientSearch(e.target.value); setSelectedClientPhone(null); setForm((f) => ({ ...f, client_id: null })); }}
                placeholder="Search name, company, email or phone…" className={inputCls} />
              {clientSearch.length >= 2 && !form.client_id && (
                <div className="absolute z-20 mt-1 w-full bg-white border border-gray-200 rounded-xl shadow-xl max-h-48 overflow-auto">
                  {clientsLoading ? <p className="p-3 text-sm text-gray-400">Searching…</p> : clientResults?.data.length ? clientResults.data.map((client) => (
                    <button type="button" key={client.id} onClick={() => applyClient(client)} className="w-full text-left px-3 py-2.5 hover:bg-indigo-50 border-b border-gray-50 last:border-0">
                      <p className="text-sm font-semibold text-gray-800">{client.company || client.full_name}</p>
                      <p className="text-xs text-gray-400">{[client.full_name, client.email, client.phone].filter(Boolean).join(' · ')}</p>
                    </button>
                  )) : <p className="p-3 text-sm text-gray-400">No matching clients.</p>}
                </div>
              )}
            </div>
          )}
          {field('first_name', 'First Name', 'text', form.client_type === 'NEW', form.client_type === 'EXISTING')}
          {field('last_name', 'Last Name', 'text', false, form.client_type === 'EXISTING')}
          {field('company', 'Company', 'text', false, form.client_type === 'EXISTING')}
          {field('email', 'Email', 'email', false, form.client_type === 'EXISTING')}
          {field('phone', 'Phone', 'tel', false, form.client_type === 'EXISTING')}
          {field('job_title', 'Job Title', 'text', false, form.client_type === 'EXISTING')}
          {field('city', 'City', 'text', false, form.client_type === 'EXISTING')}
          {field('state', 'State / Province', 'text', false, form.client_type === 'EXISTING')}
          {field('country', 'Country', 'text', false, form.client_type === 'EXISTING')}
          {field('website', 'Website', 'url', false, form.client_type === 'EXISTING')}
        </div>
        {form.client_type === 'NEW' && duplicateTerm.length >= 2 && !!clientResults?.data.length && (
          <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3">
            <p className="text-xs font-semibold text-amber-800">An existing client with similar contact information may already exist.</p>
            <div className="mt-2 flex flex-wrap gap-2">{clientResults.data.slice(0, 3).map((client) => (
              <button type="button" key={client.id} onClick={() => applyClient(client)} className="text-xs bg-white border border-amber-200 rounded-lg px-2.5 py-1.5 text-amber-800 hover:bg-amber-100">Use {client.company || client.full_name}</button>
            ))}</div>
          </div>
        )}
      </section>

      <section className="border-t border-gray-100 pt-4">
        <h3 className="text-xs font-bold uppercase tracking-wider text-indigo-600 mb-3">Opportunity & Business</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1">Service / Product *</label>
          {catalogueOptions.length > 8 && (
            <input
              type="search"
              value={catalogueSearch}
              onChange={(event) => setCatalogueSearch(event.target.value)}
              placeholder="Search products and services…"
              aria-label="Search products and services"
              className={`${inputCls} mb-2`}
            />
          )}
          <select
            value={requirementSelectValue}
            onChange={(e) => selectRequirement(e.target.value)}
            className={inputCls}
          >
            <option value="">Select type</option>
            {productOptions.length > 0 && (
              <optgroup label="Products">
                {productOptions.map((item) => (
                  <option key={`product-${item.id}`} value={`catalogue:${item.id}`}>
                    {item.name} ({item.code})
                  </option>
                ))}
              </optgroup>
            )}
            {serviceOptions.length > 0 && (
              <optgroup label="Services">
                {serviceOptions.map((item) => (
                  <option key={`service-${item.id}`} value={`catalogue:${item.id}`}>
                    {item.name} ({item.code})
                  </option>
                ))}
              </optgroup>
            )}
            <optgroup label="Legacy requirements">
              {LEAD_TYPES.map((t) => (
                <option key={t} value={`legacy:${t}`}>{LEAD_TYPE_LABELS[t]}</option>
              ))}
              {currentRequirementIsLegacy && (
                <option value={`legacy:${form.types}`}>{form.types} (current value)</option>
              )}
            </optgroup>
          </select>
          {catalogueLoading && <p className="mt-1 text-xs text-gray-400">Loading catalogue…</p>}
          {catalogueError && <p className="mt-1 text-xs text-amber-600">Catalogue unavailable. Legacy requirements remain available.</p>}
          {!catalogueLoading && !catalogueError && catalogueOptions.length === 0 && (
            <p className="mt-1 text-xs text-gray-400">No active catalogue items. Legacy requirements remain available.</p>
          )}
          {catalogueSearch && visibleCatalogueOptions.length === 0 && catalogueOptions.length > 0 && (
            <p className="mt-1 text-xs text-gray-400">No catalogue items match your search.</p>
          )}
        </div>
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1">Business Type *</label>
          <select value={form.business_type} onChange={(e) => setForm((f) => e.target.value === 'ONE_TIME' ? {
            ...f,
            business_type: 'ONE_TIME',
            recurring_frequency: null,
            recurring_amount: null,
            recurring_start_date: null,
            recurring_end_type: null,
            recurring_end_date: null,
            next_billing_date: null,
            billing_cycles: null,
            contract_value: null,
          } : {
            ...f,
            business_type: 'RECURRING',
            recurring_frequency: f.recurring_frequency ?? 'MONTHLY',
            recurring_end_type: f.recurring_end_type ?? 'ONGOING',
          })} className={inputCls}>
            <option value="ONE_TIME">One Time</option><option value="RECURRING">Recurring</option>
          </select>
        </div>
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1">Source</label>
          <select value={form.source ?? 'manual'} onChange={(e) => set('source', e.target.value)} className={inputCls}>
            <option value="manual">Manual</option>
            <option value="web_form">Web Form</option>
            <option value="csv">CSV Import</option>
            <option value="api">API</option>
            <option value="sso_import">SSO Import</option>
            <option value="meta_ad">Meta Ad</option>
            <option value="email_campaign">Email Campaign</option>
            <option value="google_ads">Google Ads</option>
            <option value="other">Other</option>
          </select>
        </div>
        <label className="block">
          <span className="mb-1 block text-xs font-semibold text-gray-600">Status</span>
          <select className={inputCls} value={form.status ?? 'new'} disabled={lead?.status === 'converted'}
            onChange={(e) => set('status', e.target.value)}>
            {(lead?.status === 'converted' ? (['converted'] as const) : LEAD_STATUS_MENU.filter(
              (status) => !isScheduledLeadStatus(status) || status === lead?.status,
            )).map((status) => (
              <option key={status} value={status}>{LEAD_STATUS_LABELS[status]}</option>
            ))}
          </select>
        </label>
        {form.business_type === 'ONE_TIME' && field('expected_value', 'Expected Value', 'number')}
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1">Currency</label>
          <select value={form.currency ?? 'INR'} onChange={(e) => setForm((f) => ({ ...f, currency: e.target.value as 'INR' | 'USD' }))} className={inputCls}>
            <option value="INR">INR</option><option value="USD">USD</option>
          </select>
        </div>
        {isAdmin && (
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1">Assign to</label>
          <select
            value={form.assigned_to ?? ''}
            onChange={(e) => setForm((f) => ({
              ...f,
              assigned_to: e.target.value ? Number(e.target.value) : null,
            }))}
            className={inputCls}
          >
            <option value="">— Unassigned —</option>
            {employeesLoading && <option value="" disabled>Loading team…</option>}
            {employeeOptions.map((emp) => (
              <option key={emp.id} value={emp.id}>{emp.name}</option>
            ))}
          </select>
        </div>
        )}
      </div>
      </section>

      {form.business_type === 'RECURRING' && (
        <section className="border-t border-gray-100 pt-4 rounded-xl bg-indigo-50/40 p-4">
          <h3 className="text-xs font-bold uppercase tracking-wider text-indigo-600 mb-3">Recurring Business</h3>
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
            <div><label className="block text-xs font-semibold text-gray-600 mb-1">Frequency *</label>
              <select value={form.recurring_frequency ?? 'MONTHLY'} onChange={(e) => setForm((f) => ({ ...f, recurring_frequency: e.target.value as LeadPayload['recurring_frequency'], next_billing_date: addFrequency(f.recurring_start_date ?? '', e.target.value) }))} className={inputCls}>
                <option value="MONTHLY">Monthly</option><option value="QUARTERLY">Quarterly</option><option value="HALF_YEARLY">Half-Yearly</option><option value="YEARLY">Yearly</option>
              </select></div>
            {field('recurring_amount', 'Recurring Amount', 'number', true)}
            <div><label className="block text-xs font-semibold text-gray-600 mb-1">Start Date *</label><input type="date" value={form.recurring_start_date ?? ''} onChange={(e) => setForm((f) => ({ ...f, recurring_start_date: e.target.value, next_billing_date: addFrequency(e.target.value, f.recurring_frequency) }))} className={inputCls}/></div>
            <div><label className="block text-xs font-semibold text-gray-600 mb-1">End Type *</label><select value={form.recurring_end_type ?? 'ONGOING'} onChange={(e) => setForm((f) => ({ ...f, recurring_end_type: e.target.value as 'ONGOING' | 'FIXED', recurring_end_date: e.target.value === 'ONGOING' ? null : f.recurring_end_date }))} className={inputCls}><option value="ONGOING">Ongoing / No End Date</option><option value="FIXED">Fixed End Date</option></select></div>
            {form.recurring_end_type === 'FIXED' && field('recurring_end_date', 'End Date', 'date', true)}
            {field('next_billing_date', 'Next Billing Date', 'date')}
            {field('billing_cycles', 'Number of Billing Cycles', 'number')}
            <div><label className="block text-xs font-semibold text-gray-600 mb-1">Estimated Contract Value</label><input readOnly value={calculatedContract ?? form.contract_value ?? ''} className={`${inputCls} bg-gray-50 text-gray-600`} /></div>
          </div>
          <p className="text-[11px] text-gray-500 mt-2">Contract value is projected only. Revenue is recognized from recorded payments.</p>
        </section>
      )}

      <div>
        <label className="block text-xs font-semibold text-gray-600 mb-1">Notes</label>
        <textarea rows={3} value={form.notes ?? ''} onChange={(e) => set('notes', e.target.value)}
          className={`${inputCls} resize-none`} />
      </div>
      <div className="flex gap-3 pt-1">
        <button
          onClick={submit}
          disabled={saving || !canSubmit}
          className="flex-1 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white font-semibold
                     py-2.5 rounded-xl text-sm flex items-center justify-center gap-2 transition-colors"
        >
          {saving && <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"/><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>}
          {lead ? 'Save Changes' : 'Create Lead'}
        </button>
        <button onClick={onClose} className="px-5 py-2.5 text-sm text-gray-500 hover:text-gray-700 border border-gray-200 rounded-xl transition-colors">
          Cancel
        </button>
      </div>
    </div>
  );
}

// ── Lead detail side panel ────────────────────────────────────────────────────
function LeadPanel({ lead, onClose, onEdit }: { lead: Lead; onClose: () => void; onEdit: () => void }) {
  const [tab, setTab] = useState<'info' | 'timeline'>('timeline');

  const { data: timeline, isLoading: loadingTimeline } = useQuery({
    queryKey: ['lead-timeline', lead.id],
    queryFn: () => leadsApi.timeline(lead.id),
    enabled: tab === 'timeline',
  });

  const INFO_ROWS: [string, string | undefined | null][] = [
    ['Email',    lead.email],
    ['Phone',    lead.phone],
    ['Company',  lead.company],
    ['Job Title',lead.job_title],
    ['Website',  lead.website],
    ['Status',   LEAD_STATUS_LABELS[lead.status] ?? lead.status],
    ['Type',     leadTypeLabel(lead.types) || null],
    ['Source',   lead.source],
    ['City',     lead.city],
    ['Country',  lead.country],
    ['Score',    lead.score != null ? String(lead.score) : null],
  ];

  return (
    <motion.div
      initial={{ x: '100%' }}
      animate={{ x: 0 }}
      exit={{ x: '100%' }}
      transition={{ type: 'spring', damping: 30, stiffness: 350 }}
      className="fixed inset-y-0 right-0 z-50 flex w-full max-w-[420px] flex-col border-l border-gray-100 bg-white shadow-2xl shadow-black/20"
    >
      {/* Header */}
      <div className="px-5 py-4 border-b border-gray-100 flex items-center gap-3 bg-gray-50/80">
        <div className="w-10 h-10 rounded-full bg-gradient-to-br from-indigo-400 to-violet-500 flex items-center justify-center text-white font-bold text-sm shadow-sm">
          {lead.full_name[0]?.toUpperCase()}
        </div>
        <div className="flex-1 min-w-0">
          <p className="font-bold text-gray-900 text-sm truncate">{lead.full_name}</p>
          <p className="text-xs text-gray-400 truncate">{lead.company ?? lead.email ?? '—'}</p>
        </div>
        <div className="flex items-center gap-1 shrink-0">
          <button onClick={onEdit} className="w-8 h-8 rounded-lg flex items-center justify-center text-gray-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors" title="Edit">
            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
          </button>
          <button onClick={onClose} className="w-8 h-8 rounded-lg flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition-colors">
            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12"/></svg>
          </button>
        </div>
      </div>

      {/* Status badge row */}
      <div className="px-5 py-2.5 border-b border-gray-50 flex items-center gap-2">
        <Badge value={lead.status} />
        {lead.source && <span className="text-xs text-gray-400 bg-gray-100 px-2 py-0.5 rounded-full capitalize">{lead.source.replace('_', ' ')}</span>}
        {lead.score != null && <span className="text-xs font-semibold text-indigo-600 bg-indigo-50 px-2 py-0.5 rounded-full">Score: {lead.score}</span>}
      </div>

      {/* Tabs */}
      <div className="flex border-b border-gray-100">
        {(['timeline', 'info'] as const).map((t) => (
          <button
            key={t}
            onClick={() => setTab(t)}
            className={`flex-1 py-2.5 text-xs font-semibold transition-colors ${
              tab === t ? 'text-indigo-600 border-b-2 border-indigo-500' : 'text-gray-500 hover:text-gray-700'
            }`}
          >
            {t === 'timeline' ? '📋 Timeline' : '📋 Info'}
          </button>
        ))}
      </div>

      {/* Tab content */}
      <div className="flex-1 overflow-y-auto">
        {tab === 'info' && (
          <div className="p-5 space-y-3">
            {INFO_ROWS.filter(([, v]) => v).map(([label, value]) => (
              <div key={label} className="flex items-start gap-3">
                <span className="text-xs text-gray-400 w-20 shrink-0 pt-0.5">{label}</span>
                <span className="text-sm text-gray-800 font-medium flex-1 break-all">
                  {label === 'Status' ? (
                    <Badge value={value!} />
                  ) : label === 'Website' ? (
                    <a href={value!.startsWith('http') ? value! : `https://${value}`} target="_blank" rel="noopener noreferrer" className="text-indigo-600 hover:underline">
                      {value!.replace(/^https?:\/\//, '')}
                    </a>
                  ) : value}
                </span>
              </div>
            ))}
            {lead.notes && (
              <div className="mt-3 pt-3 border-t border-gray-100">
                <p className="text-xs text-gray-400 mb-1.5">Notes</p>
                <p className="text-sm text-gray-700 leading-relaxed whitespace-pre-line">{lead.notes}</p>
              </div>
            )}
          </div>
        )}

        {tab === 'timeline' && (
          <div className="p-4">
            {loadingTimeline ? (
              <div className="space-y-3">
                {Array.from({ length: 4 }).map((_, i) => (
                  <div key={i} className="flex gap-3">
                    <div className="skeleton w-8 h-8 rounded-full shrink-0" />
                    <div className="flex-1 space-y-1.5 pt-1">
                      <div className="skeleton h-3.5 w-3/4 rounded" />
                      <div className="skeleton h-3 w-1/3 rounded" />
                    </div>
                  </div>
                ))}
              </div>
            ) : !timeline?.length ? (
              <div className="text-center py-10 text-gray-400">
                <p className="text-2xl mb-2">📋</p>
                <p className="text-sm">No activity logged yet.</p>
              </div>
            ) : (
              <div className="relative">
                {/* Vertical line */}
                <div className="absolute left-4 top-0 bottom-0 w-px bg-gray-100" />
                <div className="space-y-4">
                  {timeline.map((entry) => {
                    const cfg = TIMELINE_CONFIG[entry.action] ?? { icon: '•', color: 'text-gray-500', bg: 'bg-gray-100' };
                    const date = new Date(entry.created_at);
                    return (
                      <div key={entry.id} className="flex gap-3 relative">
                        <div className={`w-8 h-8 rounded-full ${cfg.bg} flex items-center justify-center shrink-0 z-10 text-sm border-2 border-white shadow-sm`}>
                          <span className={`text-xs ${cfg.color}`}>{cfg.icon}</span>
                        </div>
                        <div className="flex-1 min-w-0 pb-1">
                          <p className="text-xs font-medium text-gray-800 leading-snug">{entry.description}</p>
                          <div className="flex items-center gap-2 mt-0.5">
                            {entry.user && <span className="text-[10px] text-gray-400">{entry.user.name}</span>}
                            <span className="text-[10px] text-gray-300">·</span>
                            <span className="text-[10px] text-gray-400">
                              {date.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}
                              {' '}
                              {date.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })}
                            </span>
                          </div>
                          {/* Show meta diff for updates */}
                          {entry.action === 'updated' && entry.meta && (
                            <div className="mt-1.5 bg-gray-50 rounded-lg px-2 py-1.5 space-y-0.5">
                              {Object.entries(entry.meta).map(([field, diff]: [string, unknown]) => {
                                const d = diff as { from: string; to: string };
                                return (
                                  <p key={field} className="text-[10px] text-gray-500">
                                    <span className="font-medium capitalize">{field.replace('_', ' ')}</span>:
                                    {' '}<span className="line-through text-red-400">{d.from || '—'}</span>
                                    {' → '}
                                    <span className="text-green-600">{d.to || '—'}</span>
                                  </p>
                                );
                              })}
                            </div>
                          )}
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>
            )}
          </div>
        )}
      </div>
    </motion.div>
  );
}

// ── Lost Reason Modal ─────────────────────────────────────────────────────────
function LostReasonModal({ lead, onClose, onConfirm, saving }: {
  lead: Lead;
  onClose: () => void;
  onConfirm: (reason: string | undefined) => void;
  saving?: boolean;
}) {
  const [reason, setReason] = useState('');
  const inputCls = 'w-full border border-gray-200 rounded-xl px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-shadow bg-white';

  return (
    <Modal open onClose={onClose} title={`Mark "${lead.full_name}" as Lost`} maxWidth="max-w-sm">
      <div className="space-y-4">
        <p className="text-sm text-gray-500">
          Select a reason for losing this lead. You can skip this if you prefer.
        </p>
        <div>
          <label className="block text-xs font-semibold text-gray-600 mb-1.5">Lost Reason</label>
          <select value={reason} onChange={(e) => setReason(e.target.value)} className={inputCls}>
            <option value="">No reason specified</option>
            {LOST_REASONS.map((r) => <option key={r} value={r}>{r}</option>)}
          </select>
        </div>
        <div className="flex gap-3 pt-1">
          <button
            onClick={onClose}
            className="flex-1 border border-gray-200 text-gray-700 font-semibold py-2.5 rounded-xl text-sm hover:bg-gray-50 transition-colors"
          >
            Cancel
          </button>
          <button
            onClick={() => onConfirm(reason || undefined)}
            disabled={saving}
            className="flex-1 bg-red-600 hover:bg-red-700 disabled:opacity-60 text-white font-semibold py-2.5 rounded-xl text-sm flex items-center justify-center gap-2 transition-colors"
          >
            {saving && (
              <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
              </svg>
            )}
            Mark as Lost
          </button>
        </div>
      </div>
    </Modal>
  );
}

// ── WhatsApp Template Modal ───────────────────────────────────────────────────
function ActionsMenu({ lead, onEdit, onDelete, onView, onConvert, onChangeStatus, onReminder, onWhatsApp, onProposal, canEdit, canDelete }: {
  lead: Lead;
  onEdit: () => void;
  onDelete: () => void;
  onView: () => void;
  onConvert: () => void;
  onChangeStatus: (s: string) => void;
  onReminder: () => void;
  onWhatsApp: () => void;
  onProposal: () => void;
  canEdit: boolean;
  canDelete: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [statusMenuOpen, setStatusMenuOpen] = useState(false);
  const [pos, setPos] = useState<{ top?: number; bottom?: number; left: number }>({ top: 0, left: 0 });
  const [statusPos, setStatusPos] = useState<{ top?: number; bottom?: number; left: number } | null>(null);
  const btnRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const statusBtnRef = useRef<HTMLButtonElement>(null);
  const statusMenuRef = useRef<HTMLDivElement>(null);

  const focusableMenuItems = (container: HTMLElement | null) =>
    Array.from(container?.querySelectorAll<HTMLElement>('button:not([disabled]), a[href]') ?? []);

  const handleMenuKeyDown = (event: React.KeyboardEvent<HTMLDivElement>) => {
    const items = focusableMenuItems(menuRef.current);
    if (items.length === 0) return;
    const currentIndex = items.indexOf(document.activeElement as HTMLElement);

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      const direction = event.key === 'ArrowDown' ? 1 : -1;
      const nextIndex = currentIndex < 0
        ? (direction > 0 ? 0 : items.length - 1)
        : (currentIndex + direction + items.length) % items.length;
      items[nextIndex]?.focus();
    } else if (event.key === 'Home' || event.key === 'End') {
      event.preventDefault();
      items[event.key === 'Home' ? 0 : items.length - 1]?.focus();
    } else if (event.key === 'ArrowRight' && document.activeElement === statusBtnRef.current && !statusMenuOpen) {
      event.preventDefault();
      toggleStatusMenu();
    } else if (event.key === 'ArrowLeft' && statusMenuRef.current?.contains(document.activeElement)) {
      event.preventDefault();
      setStatusMenuOpen(false);
      statusBtnRef.current?.focus();
    }
  };

  const positionMenu = () => {
    if (!btnRef.current) return;
    const r = btnRef.current.getBoundingClientRect();
    const menuWidth = 192;
    const menuHeight = Math.min(340, window.innerHeight - 16);
    const left = Math.max(8, Math.min(r.right - menuWidth, window.innerWidth - menuWidth - 8));
    const spaceBelow = window.innerHeight - r.bottom;
    setPos(spaceBelow < menuHeight && r.top > spaceBelow
      ? { bottom: Math.max(8, window.innerHeight - r.top + 4), left }
      : { top: Math.max(8, r.bottom + 4), left });
  };

  const positionStatusMenu = () => {
    if (!statusBtnRef.current) return;
    const r = statusBtnRef.current.getBoundingClientRect();
    const width = 176;
    const height = Math.min(LEAD_STATUS_MENU.length * 34 + 12, window.innerHeight - 16);
    const openLeft = r.left - width - 6;
    const left = openLeft >= 8 ? openLeft : Math.min(r.right + 6, window.innerWidth - width - 8);
    const spaceBelow = window.innerHeight - r.top;
    setStatusPos(spaceBelow < height
      ? { bottom: 8, left }
      : { top: Math.max(8, Math.min(r.top, window.innerHeight - height - 8)), left });
  };

  useEffect(() => {
    if (!open) {
      setStatusMenuOpen(false);
      setStatusPos(null);
      return;
    }
    const handler = (e: MouseEvent) => {
      if (!btnRef.current?.contains(e.target as Node) && !menuRef.current?.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    const keyHandler = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setOpen(false);
        btnRef.current?.focus();
      }
    };
    const reposition = () => {
      positionMenu();
      if (statusMenuOpen) positionStatusMenu();
    };
    document.addEventListener('mousedown', handler);
    document.addEventListener('keydown', keyHandler);
    window.addEventListener('resize', reposition);
    window.addEventListener('scroll', reposition, true);
    return () => {
      document.removeEventListener('mousedown', handler);
      document.removeEventListener('keydown', keyHandler);
      window.removeEventListener('resize', reposition);
      window.removeEventListener('scroll', reposition, true);
    };
  }, [open, statusMenuOpen]);

  useEffect(() => {
    if (!open) return;
    const frame = window.requestAnimationFrame(() => focusableMenuItems(menuRef.current)[0]?.focus());
    return () => window.cancelAnimationFrame(frame);
  }, [open]);

  useEffect(() => {
    if (!statusMenuOpen) return;
    const frame = window.requestAnimationFrame(() => focusableMenuItems(statusMenuRef.current)[0]?.focus());
    return () => window.cancelAnimationFrame(frame);
  }, [statusMenuOpen]);

  const toggle = () => {
    if (!open && btnRef.current) {
      positionMenu();
    }
    if (open) setStatusMenuOpen(false);
    setOpen((v) => !v);
  };

  const toggleStatusMenu = () => {
    if (!statusMenuOpen && statusBtnRef.current) {
      positionStatusMenu();
    } else {
      setStatusPos(null);
    }
    setStatusMenuOpen((v) => !v);
  };

  const menuItemCls = 'w-full text-left px-3 py-2 text-xs text-gray-700 hover:bg-gray-50 flex items-center gap-2.5 transition-colors cursor-pointer';

  return (
    <div data-menu="true">
      <button
        ref={btnRef}
        onClick={toggle}
        onKeyDown={(event) => {
          if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!open) positionMenu();
            setOpen(true);
          }
        }}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label={`Actions for ${lead.full_name}`}
        className="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition-colors"
        title="More actions"
      >
        <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
          <circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/>
        </svg>
      </button>

      {typeof document !== 'undefined' && createPortal(<AnimatePresence>
        {open && (
          <motion.div
            ref={menuRef}
            data-menu="true"
            initial={{ opacity: 0, scale: 0.95, y: pos.bottom ? 4 : -4 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.95, y: pos.bottom ? 4 : -4 }}
            transition={{ type: 'spring', damping: 30, stiffness: 400 }}
            style={{ position: 'fixed', top: pos.top, bottom: pos.bottom, left: pos.left, zIndex: 9999 }}
            role="menu"
            aria-label={`Actions for ${lead.full_name}`}
            onKeyDown={handleMenuKeyDown}
            className="w-48 max-h-[calc(100vh-1rem)] overflow-y-auto bg-white border border-gray-100 rounded-xl shadow-xl shadow-black/10 py-1"
          >
            <button role="menuitem" onClick={() => { onView(); setOpen(false); }} className={menuItemCls}>
              <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 12a3 3 0 11-6 0 3 3 0 016 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
              View Timeline
            </button>
            {canEdit && (
              <button role="menuitem" onClick={() => { onEdit(); setOpen(false); }} className={menuItemCls}>
                <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                Edit Lead
              </button>
            )}
            <button role="menuitem" onClick={() => { onReminder(); setOpen(false); }} className={`${menuItemCls} text-amber-700`}>
              <svg className="w-3.5 h-3.5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              Set Reminder
            </button>
            <button role="menuitem" onClick={() => { onWhatsApp(); setOpen(false); }} className={`${menuItemCls} text-green-700`}>
              <svg className="w-3.5 h-3.5 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>
              WhatsApp
            </button>
            <button role="menuitem" onClick={() => { onProposal(); setOpen(false); }} className={`${menuItemCls} text-indigo-700`}>
              {(lead.proposals_count ?? 0) > 0 ? (
                <>
                  <svg className="w-3.5 h-3.5 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                  View Proposal
                </>
              ) : (
                <>
                  <svg className="w-3.5 h-3.5 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/></svg>
                  Create Proposal
                </>
              )}
            </button>
            {lead.status !== 'converted' && (
              <Link role="menuitem" href={`/billing-invoicing/documents/new?type=proforma&lead_id=${lead.id}`} onClick={() => setOpen(false)} className={`${menuItemCls} text-violet-700`}>
                <span className="text-sm">₹</span> Create Proforma
              </Link>
            )}

            <div className="mx-2 my-1 border-t border-gray-100" />

            {lead.status !== 'converted' && (
              <button role="menuitem" onClick={() => { onConvert(); setOpen(false); }} className={`${menuItemCls} text-emerald-700`}>
                <svg className="w-3.5 h-3.5 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                Convert to Deal
              </button>
            )}

            {lead.status === 'converted' ? (
              <div className={`${menuItemCls} opacity-40 cursor-not-allowed`}>
                <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                Status Locked (Converted)
              </div>
            ) : (
              <div className="relative">
                <button
                  ref={statusBtnRef}
                  role="menuitem"
                  type="button"
                  onClick={toggleStatusMenu}
                  className={`${menuItemCls} justify-between`}
                  aria-expanded={statusMenuOpen}
                  aria-haspopup="menu"
                >
                  <span className="flex items-center gap-2.5">
                    <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/></svg>
                    Change Status
                  </span>
                  <svg className="w-3 h-3 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7"/></svg>
                </button>
              </div>
            )}

            {statusMenuOpen && statusPos && (
              <motion.div
                ref={statusMenuRef}
                data-menu="true"
                initial={{ opacity: 0, x: 6 }}
                animate={{ opacity: 1, x: 0 }}
                exit={{ opacity: 0, x: 6 }}
                style={{
                  position: 'fixed',
                  top: statusPos.top,
                  bottom: statusPos.bottom,
                  left: statusPos.left,
                  zIndex: 10000,
                }}
                className="w-44 bg-white border border-gray-100 rounded-xl shadow-xl shadow-black/10 py-1 max-h-[min(18rem,calc(100vh-1rem))] overflow-y-auto"
                role="menu"
                aria-label="Change lead status"
              >
                {LEAD_STATUS_MENU.map((s) => (
                  <button
                    key={s}
                    role="menuitem"
                    onClick={() => { onChangeStatus(s); setOpen(false); }}
                    className={`${menuItemCls} ${lead.status === s ? 'bg-indigo-50 text-indigo-700' : ''}`}
                  >
                    <span className={`w-1.5 h-1.5 rounded-full shrink-0 ${lead.status === s ? 'bg-indigo-500' : 'bg-gray-300'}`} />
                    {LEAD_STATUS_LABELS[s]}
                  </button>
                ))}
              </motion.div>
            )}

            <div className="mx-2 my-1 border-t border-gray-100" />

            {canDelete && (
            <button role="menuitem" onClick={() => { onDelete(); setOpen(false); }} className={`${menuItemCls} text-red-600`}>
              <svg className="w-3.5 h-3.5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
              Delete Lead
            </button>
            )}
          </motion.div>
        )}
      </AnimatePresence>, document.body)}
    </div>
  );
}

// ── Empty state ───────────────────────────────────────────────────────────────
function EmptyLeads({ onAdd, canAdd }: { onAdd: () => void; canAdd: boolean }) {
  return (
    <div className="flex flex-col items-center justify-center py-16 px-4">
      <div className="w-16 h-16 bg-indigo-50 rounded-2xl flex items-center justify-center mb-4">
        <svg className="w-8 h-8 text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.5}
            d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
        </svg>
      </div>
      <p className="text-gray-800 font-semibold text-base mb-1">No leads assigned to you</p>
      <p className="text-gray-400 text-sm mb-5">
        {canAdd ? 'Add your first lead to start tracking your pipeline.' : 'Contact your manager to get leads assigned to you.'}
      </p>
      {canAdd && (
        <button onClick={onAdd}
          className="bg-indigo-600 hover:bg-indigo-700 text-white font-semibold px-5 py-2.5 rounded-xl text-sm transition-colors">
          + Add First Lead
        </button>
      )}
    </div>
  );
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function LeadsPage() {
  const qc     = useQueryClient();
  const router = useRouter();
  const { user, isOwner, isAdmin, isEmployee, isPaidPlan } = useAuthStore();

  // Non-owners default to "My Leads"; owners default to "All Leads"
  const isManager     = isOwner() || isAdmin();
  const canCreateLead = isManager || isEmployee();
  const canEditLead   = (lead: Lead) =>
    isManager || (isEmployee() && lead.assigned_to?.id === user?.id);

  const searchParams = useSearchParams();
  const workActivity = searchParams.get('work_activity') ?? '';
  const activityFrom = searchParams.get('activity_from') ?? '';
  const activityTo = searchParams.get('activity_to') ?? '';
  const workScope = [user?.organization?.id, user?.id, user?.role];
  const workSessionKey = ['lead-work', 'session', ...workScope];
  const workSession = useQuery({ queryKey: workSessionKey, queryFn: leadWorkApi.session, enabled: !!user?.id });
  const workSort = searchParams.get('work_sort') ?? workSession.data?.preferred_sort ?? '';
  const [workNotice, setWorkNotice] = useState('');
  const [resumeLeadId, setResumeLeadId] = useState<number | null>(null);
  const [resumeFocusPending, setResumeFocusPending] = useState(false);
  const [workModeOpen, setWorkModeOpen] = useState(false);
  const [workReportOpen, setWorkReportOpen] = useState(false);
  const [followUpEditor, setFollowUpEditor] = useState<NonNullable<Lead['next_follow_up']> | null>(null);
  const [followUpClock, setFollowUpClock] = useState(() => Date.now());
  const workBillingPermissions = useQuery({ queryKey: ['billing-invoicing-permissions'], queryFn: billingInvoicingApi.permissions,
    enabled: workModeOpen && !!user?.id });

  const search           = searchParams.get('search') ?? '';
  const statusFilter     = searchParams.get('status') ?? '';
  const typeFilter       = searchParams.get('types') ?? '';
  const clientTypeFilter = searchParams.get('client_type') ?? '';
  const businessTypeFilter = searchParams.get('business_type') ?? '';
  const marketTypeFilter = searchParams.get('market_type') ?? '';
  const dateFromFilter   = searchParams.get('date_from') ?? '';
  const dateToFilter     = searchParams.get('date_to') ?? '';
  const departmentFilter = searchParams.get('department') ?? '';
  const page             = Math.max(1, parseInt(searchParams.get('page') ?? '1', 10) || 1);
  const viewMine         = !isManager ? true : (searchParams.get('view') ?? 'all') === 'mine';
  const teamMemberFilter = searchParams.get('member') ?? '';
  const showDepartmentFilters = isOwner();

  const updateParams = (patch: Record<string, string | null | undefined>) => {
    const params = new URLSearchParams(searchParams.toString());
    for (const [key, val] of Object.entries(patch)) {
      if (val === null || val === undefined || val === '') params.delete(key);
      else params.set(key, val);
    }
    const qs = params.toString();
    router.replace(qs ? `/leads?${qs}` : '/leads', { scroll: false });
  };

  // modal states
  const [modalLead, setModalLead]           = useState<Lead | null | undefined>(undefined); // undefined=closed
  const importId = Number(searchParams.get('import_id')) || undefined;
  const presetClientId = Number(searchParams.get('client_id')) || undefined;
  const [panelLead, setPanelLead]           = useState<Lead | null>(null);
  const [convertLead, setConvertLead]       = useState<Lead | null>(null);
  const [reminderLead, setReminderLead]     = useState<Lead | null>(null);
  const [lostReasonLead, setLostReasonLead] = useState<Lead | null>(null);
  const [scheduleStatusLead, setScheduleStatusLead] = useState<{ lead: Lead; status: ScheduledLeadStatus } | null>(null);
  const [remarkStatusLead, setRemarkStatusLead] = useState<{ lead: Lead; status: RemarkLeadStatus } | null>(null);
  const [waLead, setWaLead]                 = useState<Lead | null>(null); // WhatsApp template picker
  const [leadPhoneError, setLeadPhoneError] = useState<string | null>(null);
  const [selectedLeadIds, setSelectedLeadIds] = useState<Set<number>>(new Set());
  const [selectAllMatching, setSelectAllMatching] = useState(false);
  const [bulkModalOpen, setBulkModalOpen] = useState(false);
  const [bulkAssignee, setBulkAssignee] = useState('');
  const [bulkError, setBulkError] = useState<string | null>(null);
  const [bulkNotice, setBulkNotice] = useState<string | null>(null);

  useEffect(() => {
    if (searchParams.get('new') === '1') setModalLead(null);
  }, [searchParams]);

  // Fetch pipelines at page level so they're ready before the modal opens
  const { data: pipelines } = useQuery({
    queryKey: ['pipelines'],
    queryFn:  pipelinesApi.list,
    staleTime: 10 * 60_000,
  });

  const { data: teamMembers } = useQuery({
    queryKey: ['employees', { role: 'employee' }],
    queryFn:  () => employeesApi.list({ role: 'employee' }),
    enabled:  isManager,
    staleTime: 5 * 60_000,
    retry:    false,
  });

  const { data: leadCatalogueOptions = [] } = useQuery({
    queryKey: ['lead-catalogue-options'],
    queryFn: leadsApi.catalogueOptions,
    staleTime: 0,
    retry: 1,
  });

  const unassignedFilter = isManager && !viewMine && teamMemberFilter === 'unassigned';
  const assignedToFilter = !isManager
    ? user?.id
    : viewMine
      ? user?.id
      : teamMemberFilter && teamMemberFilter !== 'unassigned'
        ? Number(teamMemberFilter)
        : undefined;

  const listFilters = {
    search:        search || undefined,
    status:        statusFilter || undefined,
    types:         typeFilter || undefined,
    client_type:   clientTypeFilter || undefined,
    business_type: businessTypeFilter || undefined,
    client_id:      presetClientId,
    import_id:      importId,
    market_type:   marketTypeFilter || undefined,
    date_from:     dateFromFilter || undefined,
    date_to:       dateToFilter || undefined,
    department_id: showDepartmentFilters && departmentFilter ? Number(departmentFilter) : undefined,
    assigned_to:   assignedToFilter,
    unassigned:    unassignedFilter || undefined,
    work_activity: workActivity || undefined,
    activity_from: activityFrom || undefined,
    activity_to: activityTo || undefined,
    work_sort: workSort || undefined,
    include_work: true,
    page,
  };
  const { page: _page, include_work: _includeWork, ...workView } = listFilters;
  const { work_activity: _activity, activity_from: _activityFrom, activity_to: _activityTo, work_sort: _sort, ...summaryFilters } = workView;
  const workSummary = useQuery({ queryKey: ['lead-work', 'summary', ...workScope, summaryFilters],
    queryFn: () => leadWorkApi.summary(summaryFilters), enabled: !!user?.id, refetchOnMount: 'always' });

  function restoreWork(session: LeadWorkSession) {
    setWorkNotice(session.state === 'completed' ? 'All eligible leads in this saved queue have been attended or are no longer available.' : '');
    if (!session.lead_id || !session.page) return;
    const { assigned_to, department_id, unassigned, per_page: _perPage, ...filters } = session.filters;
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(filters)) {
      if (value !== undefined && value !== null && value !== '') params.set(key, String(value));
    }
    // An empty sort preserves the original default even if the personal preference changed later.
    if (!params.has('work_sort')) params.set('work_sort', '');
    if (isManager && assigned_to === user?.id) params.set('view', 'mine');
    else if (isManager && (assigned_to || unassigned)) params.set('member', unassigned ? 'unassigned' : String(assigned_to));
    if (department_id) params.set('department', String(department_id));
    params.set('page', String(session.page));
    setResumeLeadId(session.lead_id);
    setResumeFocusPending(true);
    router.replace(`/leads?${params}`, { scroll: false });
  }

  const changeWork = useMutation({
    mutationFn: leadWorkApi.changeSession,
    onSuccess: (session, command) => {
      qc.setQueryData(workSessionKey, session);
      if (command.action === 'resume' && !workModeOpen) {
        if (session && session.state !== 'preferences') restoreWork(session);
        else setWorkNotice('No saved work session. Choose Start Work to begin.');
      }
      if (command.action === 'start' || command.action === 'reset') setWorkModeOpen(true);
    },
    onError: (error) => {
      setWorkNotice((error as { response?: { data?: { message?: string } } }).response?.data?.message || 'Could not update the work session. Try again.');
      void qc.invalidateQueries({ queryKey: workSessionKey });
    },
  });

  function workCommand(action: 'start' | 'resume' | 'reset') {
    const saved = workSession.data;
    if (action === 'resume' && (!saved || saved.state === 'preferences')) {
      setWorkNotice('No saved work session. Choose Start Work to begin.');
      return;
    }
    if (action === 'reset' && !window.confirm('Replace this work queue with the current Leads view?')) return;
    setWorkNotice('');
    changeWork.mutate({ action, revision: saved?.revision, filters: action === 'resume' ? undefined : workView,
      confirmed: action === 'reset' ? true : undefined, command_id: crypto.randomUUID() });
  }

  const hasActiveFilters = !!(
    search || statusFilter || typeFilter || clientTypeFilter || businessTypeFilter || marketTypeFilter || teamMemberFilter || dateFromFilter || dateToFilter || departmentFilter || presetClientId || importId || workActivity || activityFrom || activityTo
  );

  const clearAllFilters = () =>
    updateParams({
      search: null, status: null, types: null, client_type: null, business_type: null, market_type: null, member: null,
      client_id: null, import_id: null, date_from: null, date_to: null, department: null, page: null,
      work_activity: null, activity_from: null, activity_to: null,
    });

  const { data: liveSub } = useQuery({
    queryKey: ['subscription'],
    queryFn:  subscriptionApi.get,
    staleTime: 5 * 60_000,
  });

  const importSubscription = liveSub ?? user?.subscription;
  const leadListKey = ['leads', listFilters, ...workScope];
  const { data, isLoading, isFetching, isPlaceholderData } = useQuery({
    queryKey: leadListKey,
    queryFn:  () => leadsApi.list(listFilters),
    placeholderData: keepPreviousData,
    refetchOnMount: 'always',
    refetchOnWindowFocus: 'always',
  });
  const followUpTimezone = workSummary.data?.timezone ?? user?.organization?.timezone ?? 'Asia/Kolkata';
  const transitionAt = workSummary.data?.next_follow_up_transition_at;
  useEffect(() => {
    const now = Date.now();
    const midnight = nextZoneDay(now, followUpTimezone);
    const due = transitionAt ? Date.parse(transitionAt) : Infinity;
    const refresh = () => {
      setFollowUpClock(Date.now());
      void qc.invalidateQueries({ queryKey: ['leads'] }, { cancelRefetch: false });
      void qc.invalidateQueries({ queryKey: ['lead-work', 'summary'] }, { cancelRefetch: false });
    };
    const timer = window.setTimeout(refresh, Math.max(1000, Math.min(midnight, due >= followUpClock ? due : Infinity) - now + 1000));
    const onVisibility = () => { if (document.visibilityState === 'visible') refresh(); };
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      window.clearTimeout(timer);
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, [followUpClock, followUpTimezone, qc, transitionAt]);
  useEffect(() => {
    if (!resumeFocusPending || !resumeLeadId || isFetching || isPlaceholderData || !data?.data.some((lead) => lead.id === resumeLeadId)) return;
    const row = document.getElementById(`lead-row-${resumeLeadId}`);
    row?.scrollIntoView({ block: 'center' });
    row?.focus({ preventScroll: true });
    setResumeFocusPending(false);
  }, [data, isFetching, isPlaceholderData, resumeFocusPending, resumeLeadId]);

  useEffect(() => {
    setSelectedLeadIds(new Set());
    setSelectAllMatching(false);
  }, [searchParams]);

  useEffect(() => {
    if (!bulkNotice) return;
    const timeout = window.setTimeout(() => setBulkNotice(null), 4500);
    return () => window.clearTimeout(timeout);
  }, [bulkNotice]);

  // Create / Update
  const createMutation = useMutation({
    mutationFn: (payload: LeadPayload) => leadsApi.create(payload),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-market-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
      setLeadPhoneError(null);
      setModalLead(undefined);
    },
    onError: (err: unknown) => {
      const phoneMsg = (err as { response?: { data?: { errors?: { phone?: string[] } } } })?.response?.data?.errors?.phone?.[0];
      if (phoneMsg) {
        setLeadPhoneError(phoneMsg);
        return;
      }
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      alert(msg ?? 'Failed to create lead.');
    },
  });

  const updateMutation = useMutation({
    mutationFn: ({ id, payload }: { id: number; payload: Partial<LeadPayload> }) =>
      leadsApi.update(id, payload, { view: workView, operationId: crypto.randomUUID() }),
    onSuccess: (updated) => {
      qc.invalidateQueries({ queryKey: ['lead-work'] });
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-market-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-timeline', updated.id] });
      setLeadPhoneError(null);
      setModalLead(undefined);
      // Refresh panel if same lead
      if (panelLead?.id === updated.id) setPanelLead(updated);
    },
    onError: (err: unknown) => {
      const phoneMsg = (err as { response?: { data?: { errors?: { phone?: string[] } } } })?.response?.data?.errors?.phone?.[0];
      if (phoneMsg) {
        setLeadPhoneError(phoneMsg);
        return;
      }
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      alert(msg ?? 'Failed to update lead.');
    },
  });

  // Quick status change (from ⋮ menu) — also accepts optional lost_reason
  const statusMutation = useMutation({
    mutationFn: ({ id, status, lost_reason, schedule_at, remark }: { id: number; status: string; lost_reason?: string; schedule_at?: string; remark?: string }) =>
      leadsApi.update(id, {
        status,
        ...(lost_reason !== undefined ? { lost_reason } : {}),
        ...(schedule_at ? { schedule_at } : {}),
        ...(remark ? { remark } : {}),
      }, { view: workView, operationId: crypto.randomUUID() }),
    onSuccess: (updated) => {
      qc.invalidateQueries({ queryKey: ['lead-work'] });
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-timeline', updated.id] });
      qc.invalidateQueries({ queryKey: ['activities'] });
      qc.invalidateQueries({ queryKey: ['lead-activities', updated.id] });
      qc.invalidateQueries({ queryKey: ['follow-ups'] });
      qc.invalidateQueries({ queryKey: ['meetings'] });
      qc.invalidateQueries({ queryKey: ['important'] });
      qc.invalidateQueries({ queryKey: ['calendar-events'] });
      qc.invalidateQueries({ queryKey: ['schedule-alerts'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
      // Cascade to pipeline: deals linked to this lead may have changed status
      qc.invalidateQueries({ queryKey: ['deals'] });
      qc.invalidateQueries({ queryKey: ['pipelines'] });
      if (panelLead?.id === updated.id) setPanelLead(updated);
      setLostReasonLead(null);
      setScheduleStatusLead(null);
      setRemarkStatusLead(null);
    },
    onError: (err: unknown) => {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      alert(msg ?? 'Failed to update lead status.');
    },
  });

  // Optimistic delete
  const deleteMutation = useMutation({
    mutationFn: (id: number) => leadsApi.delete(id),
    onMutate: async (id) => {
      await qc.cancelQueries({ queryKey: ['leads'] });
      const prev = qc.getQueryData<LeadListResponse>(leadListKey);
      qc.setQueryData<LeadListResponse>(
        leadListKey,
        (old) => old ? { ...old, data: old.data.filter((l) => l.id !== id) } : old
      );
      if (panelLead?.id === id) setPanelLead(null);
      return { prev };
    },
    onError: (_err, _id, ctx) => {
      if (ctx?.prev) qc.setQueryData(leadListKey, ctx.prev);
    },
    onSettled: () => {
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-market-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
    },
  });

  const bulkReassignMutation = useMutation({
    mutationFn: () => leadsApi.bulkReassign({
      selection: selectAllMatching ? 'matching' : 'selected',
      lead_ids: selectAllMatching ? undefined : Array.from(selectedLeadIds),
      filters: selectAllMatching ? (listFilters as LeadFilters) : undefined,
      assigned_to: bulkAssignee ? Number(bulkAssignee) : null,
      reason: 'Bulk reassignment from Leads page',
    }),
    onSuccess: (result) => {
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-market-counts'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
      setSelectedLeadIds(new Set());
      setSelectAllMatching(false);
      setBulkModalOpen(false);
      setBulkError(null);
      setBulkNotice(
        result.unchanged_leads > 0
          ? `${result.reassigned_leads} lead(s) reassigned; ${result.unchanged_leads} already had that owner.`
          : result.message,
      );
    },
    onError: (err: unknown) => setBulkError(
      (err as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Bulk reassignment failed.',
    ),
  });

  // Convert to deal
  const convertMutation = useMutation({
    mutationFn: ({ id, payload }: { id: number; payload: ConvertPayload }) => leadsApi.convertToDeal(id, payload, workView),
    onSuccess: (result) => {
      qc.invalidateQueries({ queryKey: ['lead-work'] });
      qc.invalidateQueries({ queryKey: ['leads'] });
      qc.invalidateQueries({ queryKey: ['lead-department-counts'] });
      qc.invalidateQueries({ queryKey: ['deals'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
      setConvertLead(null);
      if (convertLead) qc.invalidateQueries({ queryKey: ['lead-timeline', convertLead.id] });
      if (result.deal_marked_won) {
        alert(result.message);
      }
    },
    onError: (err: unknown) => {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      alert(msg ?? 'Failed to convert lead.');
    },
  });

  const handleSave = (payload: LeadPayload) => {
    setLeadPhoneError(null);
    const data: LeadPayload = {
      ...payload,
      assigned_to: payload.assigned_to ?? null,
    };
    if (modalLead?.id) {
      const { status: _status, ...editPayload } = data;
      updateMutation.mutate({ id: modalLead.id, payload: editPayload });
    } else {
      createMutation.mutate(data);
    }
  };

  const isSaving = createMutation.isPending || updateMutation.isPending;

  const leads = data?.data ?? [];
  const meta  = data?.meta;
  const summary = meta?.summary;
  const individualLeadScope = assignedToFilter !== undefined || unassignedFilter;
  const departmentCounts = summary?.departments ?? [];
  const selectedDepartment = departmentCounts.find(
    (d) => String(d.id) === departmentFilter,
  );
  const selectedCount = selectAllMatching ? (meta?.total ?? 0) : selectedLeadIds.size;
  const currentPageFullySelected = leads.length > 0 && leads.every((lead) => selectedLeadIds.has(lead.id));

  const toggleLeadSelection = (id: number) => {
    setSelectAllMatching(false);
    setSelectedLeadIds((current) => {
      const next = new Set(current);
      if (next.has(id)) next.delete(id); else next.add(id);
      return next;
    });
  };

  const toggleCurrentPage = () => {
    setSelectAllMatching(false);
    setSelectedLeadIds((current) => {
      const next = new Set(current);
      if (currentPageFullySelected) leads.forEach((lead) => next.delete(lead.id));
      else leads.forEach((lead) => next.add(lead.id));
      return next;
    });
  };

  // ── Plan usage limits (free: 100, business: 5,000, enterprise: unlimited) ───
  const activePlan  = liveSub?.plan ?? user?.subscription?.plan;
  const planLimits  = getLimits(activePlan);
  const totalLeads  = meta?.total ?? 0;
  const atLeadLimit = planLimits.leads !== Infinity && totalLeads >= planLimits.leads;

  return (
    <>
      {bulkNotice && (
        <div className="fixed right-4 top-20 z-[10020] max-w-sm rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 shadow-lg" role="status" aria-live="polite">
          {bulkNotice}
        </div>
      )}
      <div
        className="space-y-5"
        data-feature-lead-management="v2"
        data-summary-scope={individualLeadScope ? 'member' : 'organization'}
      >
        {/* Header */}
        <div className="flex items-center justify-between gap-4 flex-wrap">
          <div>
            <h1 className="text-xl font-bold text-gray-900">Leads{meta ? ` (${meta.total})` : ''}</h1>
            <p className="text-xs text-gray-400 mt-0.5">
              {!isManager
                ? 'Showing leads assigned to you'
                : viewMine
                  ? 'Showing leads assigned to you'
                  : selectedDepartment
                    ? `Showing leads in ${selectedDepartment.name}`
                    : 'Showing all leads in your organization'}
            </p>
            {planLimits.leads !== Infinity && meta && (
              <div className="mt-2">
                <PlanLimitBar used={totalLeads} limit={planLimits.leads} label="Leads" />
              </div>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {/* My Leads / All Leads toggle — managers only */}
            {isManager && (
              <div className="flex items-center gap-1 bg-gray-100 rounded-xl p-1">
                <button
                  onClick={() => updateParams({ view: 'mine', member: null, page: null })}
                  className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all ${
                    viewMine ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'
                  }`}
                >
                  My Leads
                </button>
                <button
                  onClick={() => updateParams({ view: 'all', member: null, page: null })}
                  className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all ${
                    !viewMine ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'
                  }`}
                >
                  All Leads
                </button>
              </div>
            )}
            {canCreateLead && user?.is_active !== false && ['business', 'enterprise'].includes(importSubscription?.plan ?? '')
              && importSubscription?.is_active !== false && !importSubscription?.is_expired && !importSubscription?.is_read_only && (
              <button type="button" onClick={() => router.push('/leads/imports')} className="flex items-center gap-1.5 rounded-xl border border-indigo-200 px-4 py-2.5 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">
                <svg aria-hidden="true" className="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 16V4m-4 4 4-4 4 4M4 16v4h16v-4"/></svg>
                Import Leads
              </button>
            )}
            <button type="button" disabled={changeWork.isPending || workSession.isLoading} onClick={() => workCommand('resume')}
              className="rounded-xl border border-indigo-300 bg-indigo-50 px-4 py-2.5 text-sm font-semibold text-indigo-800 hover:bg-indigo-100 disabled:opacity-50">
              Resume Work
            </button>
            <button type="button" disabled={changeWork.isPending || workSession.isLoading}
              onClick={() => workSession.data && workSession.data.state !== 'preferences' ? setWorkModeOpen(true) : workCommand('start')}
              className="rounded-xl border px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
              {workSession.data && workSession.data.state !== 'preferences' ? 'Work Mode' : 'Start Work'}
            </button>
            <button type="button" onClick={() => setWorkReportOpen(true)}
              className="rounded-xl border px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Lead Activity Report</button>
            {/* Add Lead — managers and employees */}
            {canCreateLead && (
              <button
                onClick={() => !atLeadLimit && setModalLead(null)}
                disabled={atLeadLimit}
                title={atLeadLimit ? `You've reached the ${planLimits.leads.toLocaleString()}-lead limit on the ${activePlan === 'business' ? 'Business' : 'Free'} plan.` : undefined}
                className={`flex items-center gap-1.5 text-white text-sm font-semibold
                           px-4 py-2.5 rounded-xl transition-colors shadow-sm
                           ${atLeadLimit
                             ? 'bg-gray-300 cursor-not-allowed shadow-none'
                             : 'bg-indigo-600 hover:bg-indigo-700 shadow-indigo-500/30'}`}
              >
                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4"/></svg>
                Add Lead
              </button>
            )}
          </div>
        </div>

        {/* Market classification — market_type is independent of employee department. */}
        <div className="space-y-2">
          <p className="text-xs font-semibold text-gray-500 uppercase tracking-wide">Markets</p>
          <div className="flex gap-3 overflow-x-auto pb-1 -mx-1 px-1 scrollbar-thin">
            <button
              type="button"
              onClick={() => updateParams({ market_type: null, page: null })}
              className={[
                'shrink-0 min-w-[140px] rounded-2xl border px-4 py-3 text-left transition-all',
                !marketTypeFilter
                  ? 'border-indigo-500 bg-indigo-50 shadow-sm shadow-indigo-500/10'
                  : 'border-gray-100 bg-white hover:border-indigo-200 hover:bg-indigo-50/40',
              ].join(' ')}
            >
              <p className={`text-xs font-semibold ${!marketTypeFilter ? 'text-indigo-700' : 'text-gray-500'}`}>All Markets</p>
              <p className={`text-xl font-bold mt-0.5 ${!marketTypeFilter ? 'text-indigo-700' : 'text-gray-900'}`}>
                {isLoading ? '…' : (summary?.total ?? 0).toLocaleString()}
              </p>
            </button>
            {([
              { market_type: 'DOMESTIC' as const, label: 'Domestic', leads_count: summary?.domestic ?? 0 },
              { market_type: 'INTERNATIONAL' as const, label: 'International', leads_count: summary?.international ?? 0 },
            ]).map((market) => {
              const active = marketTypeFilter === market.market_type;
              return (
                <button
                  key={market.market_type}
                  type="button"
                  onClick={() => updateParams({ market_type: market.market_type, page: null })}
                  className={[
                    'shrink-0 min-w-[140px] rounded-2xl border px-4 py-3 text-left transition-all',
                    active
                      ? 'border-indigo-500 bg-indigo-50 shadow-sm shadow-indigo-500/10'
                      : 'border-gray-100 bg-white hover:border-indigo-200 hover:bg-indigo-50/40',
                  ].join(' ')}
                >
                  <p className={`text-xs font-semibold ${active ? 'text-indigo-700' : 'text-gray-500'}`}>{market.label}</p>
                  <p className={`text-xl font-bold mt-0.5 ${active ? 'text-indigo-700' : 'text-gray-900'}`}>
                    {market.leads_count.toLocaleString()}
                  </p>
                </button>
              );
            })}
          </div>
        </div>

        {!marketTypeFilter && !!summary?.unclassified && (
          <p className="text-xs text-gray-500">{summary.unclassified.toLocaleString()} {summary.unclassified === 1 ? 'lead' : 'leads'} without a market classification</p>
        )}
        <LeadWorkSummary summary={workSummary.data} selected={workActivity} error={workSummary.isError}
          onSelect={(value) => updateParams({ work_activity: value || null, page: null })} />
        {workNotice && <p role="status" className="rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-900">{workNotice}</p>}
        {!!workSession.data?.new_outside_queue && (
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1 pr-16 text-xs text-gray-600 sm:pr-0">
            <span>{workSession.data.new_outside_queue} new {workSession.data.new_outside_queue === 1 ? 'lead' : 'leads'} outside your saved queue.</span>
            <button type="button" className="font-semibold text-indigo-700" disabled={changeWork.isPending} onClick={() => workCommand('reset')}>Start a new queue</button>
          </div>
        )}
        {workSession.data && workSession.data.state !== 'preferences' && !workSession.data.new_outside_queue && <button type="button"
          className="text-sm font-semibold text-indigo-700" onClick={() => workCommand('reset')} disabled={changeWork.isPending}>Start a new queue</button>}

        {/* Department filter cards — Owner only; retained for team ownership filtering. */}
        {showDepartmentFilters && !individualLeadScope && (
          <div className="space-y-2">
            <p className="text-xs font-semibold text-gray-500 uppercase tracking-wide">Departments</p>
            <div className="flex gap-3 overflow-x-auto pb-1 -mx-1 px-1 scrollbar-thin">
              <button
                type="button"
                onClick={() => updateParams({ department: null, page: null })}
                className={[
                  'shrink-0 min-w-[140px] rounded-2xl border px-4 py-3 text-left transition-all',
                  !departmentFilter
                    ? 'border-indigo-500 bg-indigo-50 shadow-sm shadow-indigo-500/10'
                    : 'border-gray-100 bg-white hover:border-indigo-200 hover:bg-indigo-50/40',
                ].join(' ')}
              >
                <p className={`text-xs font-semibold ${!departmentFilter ? 'text-indigo-700' : 'text-gray-500'}`}>
                  All Departments
                </p>
                <p className={`text-xl font-bold mt-0.5 ${!departmentFilter ? 'text-indigo-700' : 'text-gray-900'}`}>
                  {isLoading ? '…' : (summary?.total ?? 0).toLocaleString()}
                </p>
              </button>

              {departmentCounts.map((dept) => {
                const active = departmentFilter === String(dept.id);
                return (
                  <button
                    key={dept.id}
                    type="button"
                    onClick={() => updateParams({ department: String(dept.id), page: null })}
                    className={[
                      'shrink-0 min-w-[140px] rounded-2xl border px-4 py-3 text-left transition-all',
                      active
                        ? 'border-indigo-500 bg-indigo-50 shadow-sm shadow-indigo-500/10'
                        : 'border-gray-100 bg-white hover:border-indigo-200 hover:bg-indigo-50/40',
                    ].join(' ')}
                  >
                    <p className={`text-xs font-semibold truncate max-w-[160px] ${active ? 'text-indigo-700' : 'text-gray-500'}`}>
                      {dept.name}
                    </p>
                    <p className={`text-xl font-bold mt-0.5 ${active ? 'text-indigo-700' : 'text-gray-900'}`}>
                      {dept.leads_count.toLocaleString()}
                    </p>
                  </button>
                );
              })}
            </div>
          </div>
        )}

        {/* Filters */}
        <div className="flex gap-3 flex-wrap items-center">
          <select aria-label="Work Activity" value={workActivity} onChange={(event) => updateParams({ work_activity: event.target.value || null, page: null })}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm text-gray-700">
            <option value="">All Work Activities</option>
            {workActivityOptions.map(([value, label]) => <option value={value} key={value}>{label}</option>)}
          </select>
          <select aria-label="Sort By" value={workSort} onChange={(event) => {
            const value = event.target.value;
            updateParams({ work_sort: value, page: null });
            changeWork.mutate({ action: 'sort', sort: value || null });
          }} className="rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm text-gray-700">
            <option value="">Sort by · Default</option>
            {workSortOptions.map(([value, label]) => <option value={value} key={value}>{label}</option>)}
          </select>
          <label className="text-xs text-gray-600">Activity from
            <input type="date" value={activityFrom} max={activityTo || undefined} onChange={(event) => updateParams({ activity_from: event.target.value || null, page: null })}
              className="ml-1 rounded-xl border border-gray-200 bg-white px-2 py-2 text-sm" />
          </label>
          <label className="text-xs text-gray-600">Activity to
            <input type="date" value={activityTo} min={activityFrom || undefined} onChange={(event) => updateParams({ activity_to: event.target.value || null, page: null })}
              className="ml-1 rounded-xl border border-gray-200 bg-white px-2 py-2 text-sm" />
          </label>
          {(workActivity || activityFrom || activityTo) && <button type="button" onClick={() =>
            updateParams({ work_activity: null, activity_from: null, activity_to: null, page: null })}
            className="text-xs font-semibold text-indigo-700 hover:underline">Reset work filters</button>}
          <div className="relative">
            <svg className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
            </svg>
            <input type="search" placeholder="Search leads…" value={search}
              onChange={(e) => updateParams({ search: e.target.value || null, page: null })}
              className="border border-gray-200 rounded-xl pl-9 pr-4 py-2.5 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500 transition-shadow bg-white" />
          </div>
          <select
            value={statusFilter}
            onChange={(e) => updateParams({ status: e.target.value || null, page: null })}
            className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 text-gray-600"
          >
            <option value="">All statuses</option>
            {LEAD_STATUSES.map((s) => (
              <option key={s} value={s}>{LEAD_STATUS_LABELS[s]}</option>
            ))}
          </select>
          <select
            value={typeFilter}
            onChange={(e) => updateParams({ types: e.target.value || null, page: null })}
            className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 text-gray-600"
          >
            <option value="">All types</option>
            {LEAD_TYPES.map((t) => (
              <option key={t} value={t}>{LEAD_TYPE_LABELS[t]}</option>
            ))}
            {leadCatalogueOptions.map((item) => (
              <option key={`catalogue-filter-${item.id}`} value={item.name}>{item.name}</option>
            ))}
          </select>
          <select value={clientTypeFilter} onChange={(e) => updateParams({ client_type: e.target.value || null, page: null })} className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white text-gray-600">
            <option value="">All clients</option><option value="NEW">New client</option><option value="EXISTING">Existing client</option>
          </select>
          <select value={businessTypeFilter} onChange={(e) => updateParams({ business_type: e.target.value || null, page: null })} className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white text-gray-600">
            <option value="">All business</option><option value="ONE_TIME">One time</option><option value="RECURRING">Recurring</option>
          </select>
          <select value={marketTypeFilter} onChange={(e) => updateParams({ market_type: e.target.value || null, page: null })} className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white text-gray-600">
            <option value="">All markets</option><option value="DOMESTIC">Domestic</option><option value="INTERNATIONAL">International</option>
          </select>
          {isManager && !viewMine && (
            <select
              value={teamMemberFilter}
              onChange={(e) => updateParams({ member: e.target.value || null, page: null })}
              className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 text-gray-600"
            >
              <option value="">All team members</option>
              <option value="unassigned">Unassigned</option>
              {(teamMembers ?? []).map((emp) => (
                <option key={emp.id} value={String(emp.id)}>{emp.name}</option>
              ))}
            </select>
          )}
          <div className="flex items-center gap-3 shrink-0">
            <input
              type="date"
              value={dateFromFilter}
              onChange={(e) => updateParams({ date_from: e.target.value || null, page: null })}
              className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 text-gray-600"
              title="From date"
            />
            <input
              type="date"
              value={dateToFilter}
              onChange={(e) => updateParams({ date_to: e.target.value || null, page: null })}
              className="border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500 text-gray-600"
              title="To date"
            />
            {hasActiveFilters && (
              <button
                type="button"
                onClick={clearAllFilters}
                className="flex items-center gap-1.5 px-3 py-2.5 text-sm font-medium text-gray-600
                           border border-gray-200 rounded-xl bg-white hover:bg-gray-50 hover:text-gray-900
                           transition-colors whitespace-nowrap"
              >
                <svg className="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12"/>
                </svg>
                Clear filters
              </button>
            )}
          </div>
          {isFetching && !isLoading && (
            <span className="text-xs text-gray-400 flex items-center gap-1.5">
              <svg className="w-3.5 h-3.5 animate-spin text-indigo-400" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"/><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
              Updating…
            </span>
          )}
        </div>

        {isManager && selectedCount > 0 && (
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-indigo-200 bg-indigo-50 px-4 py-3">
            <div className="text-sm text-indigo-900">
              <span className="font-bold">{selectedCount.toLocaleString()}</span> lead(s) selected
              {!selectAllMatching && currentPageFullySelected && (meta?.total ?? 0) > leads.length && (
                <button type="button" onClick={() => setSelectAllMatching(true)} className="ml-3 font-semibold text-indigo-700 underline underline-offset-2">
                  Select all {(meta?.total ?? 0).toLocaleString()} matching leads
                </button>
              )}
            </div>
            <div className="flex gap-2">
              <button type="button" onClick={() => { setBulkAssignee(''); setBulkError(null); setBulkModalOpen(true); }} className="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700">
                Bulk Reassign
              </button>
              <button type="button" onClick={() => { setSelectedLeadIds(new Set()); setSelectAllMatching(false); }} className="rounded-xl border border-indigo-200 bg-white px-3 py-2 text-xs font-semibold text-indigo-700">Clear</button>
            </div>
          </div>
        )}

        {/* Table */}
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm">
          {isLoading ? (
            <SkeletonTable rows={6} cols={isManager ? 10 : 9} />
          ) : leads.length === 0 && !hasActiveFilters ? (
            <EmptyLeads onAdd={() => setModalLead(null)} canAdd={canCreateLead} />
          ) : (
            <div className="overflow-x-auto rounded-2xl">
          <table className="min-w-[1240px] w-full" data-bulk-selection={isManager ? 'enabled' : 'disabled'}>
                <thead>
                  <tr className="bg-gray-50/80 border-b border-gray-100">
                    {isManager && (
                      <th className="w-12 rounded-tl-2xl px-5 py-3.5 text-left">
                        <input type="checkbox" aria-label="Select all leads on this page" checked={currentPageFullySelected} onChange={toggleCurrentPage} className="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                      </th>
                    )}
                    {['Name', 'Requirement', 'Company', 'Contact', 'Status', 'Last Attended', 'Next Follow-up', 'Date', 'Actions'].map((h, hi, arr) => (
                      <th key={h} scope="col" className={`px-5 py-3.5 text-left text-[11px] font-semibold text-gray-500 uppercase tracking-wider ${h === 'Next Follow-up' ? 'w-40 min-w-40 whitespace-nowrap' : ''} ${hi === 0 ? 'rounded-tl-2xl' : ''} ${hi === arr.length - 1 ? 'rounded-tr-2xl' : ''}`}>
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-50">
                  <AnimatePresence>
                    {leads.map((lead, i) => (
                      <motion.tr
                        key={lead.id}
                        id={`lead-row-${lead.id}`}
                        tabIndex={-1}
                        initial={{ opacity: 0, y: 4 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0, x: -20 }}
                        transition={{ delay: i * 0.03, duration: 0.2 }}
                        className={`hover:bg-indigo-50/30 transition-colors ${resumeLeadId === lead.id ? 'bg-indigo-100/70' : workSummary.data?.last_attended?.lead_id === lead.id ? 'bg-indigo-50/60' : ''}`}
                      >
                        {isManager && (
                          <td className="px-5 py-3.5">
                            <input type="checkbox" aria-label={`Select ${lead.full_name}`} checked={selectedLeadIds.has(lead.id) || selectAllMatching} onChange={() => toggleLeadSelection(lead.id)} className="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                          </td>
                        )}
                        {/* Name */}
                        <td className="px-5 py-3.5">
                          <Link
                            href={`/leads/${lead.id}`}
                            onClick={() => {
                              const qs = searchParams.toString();
                              sessionStorage.setItem('leads-return-url', qs ? `/leads?${qs}` : '/leads');
                            }}
                            className="flex items-center gap-3 text-left group/name"
                          >
                            <div className={`w-8 h-8 rounded-full bg-gradient-to-br ${AVATAR_GRADIENTS[i % AVATAR_GRADIENTS.length]} flex items-center justify-center shrink-0 shadow-sm`}>
                              <span className="text-white font-bold text-xs">{lead.full_name[0]?.toUpperCase()}</span>
                            </div>
                            <div>
                              <p className="text-sm font-semibold text-gray-900 group-hover/name:text-indigo-600 transition-colors">{lead.full_name}</p>
                              {workSummary.data?.last_attended?.lead_id === lead.id && <span className="text-xs font-semibold text-indigo-700">◆ Last Worked</span>}
                              {lead.job_title && <p className="text-xs text-gray-400">{lead.job_title}</p>}
                            </div>
                          </Link>
                        </td>

                        {/* Requirement */}
                        <td className="px-5 py-3.5 text-sm text-gray-600">
                          <p>{leadTypeLabel(lead.types) || '—'}</p>
                          <div className="flex gap-1 mt-1">
                            {lead.business_type && <span className="text-[10px] px-1.5 py-0.5 rounded bg-violet-50 text-violet-700">{lead.business_type === 'RECURRING' ? 'Recurring' : 'One time'}</span>}
                            {lead.market_type && <span className="text-[10px] px-1.5 py-0.5 rounded bg-sky-50 text-sky-700 capitalize">{lead.market_type.toLowerCase()}</span>}
                          </div>
                        </td>

                        {/* Company */}
                        <td className="px-5 py-3.5 text-sm text-gray-600">{lead.company ?? '—'}</td>

                        {/* Contact */}
                        <td className="px-5 py-3.5 text-sm text-gray-600">{lead.phone ?? '—'}</td>

                        {/* Status */}
                        <td className="px-5 py-3.5"><Badge value={lead.status} /></td>
                        <td className="whitespace-nowrap px-5 py-3.5 text-sm text-gray-600">
                          <LastAttendedCell attendance={lead.work_attendance} timezone={workSummary.data?.timezone ?? user?.organization?.timezone ?? 'Asia/Kolkata'} />
                        </td>
                        <td className="px-5 py-3.5 text-sm">
                          <NextFollowUpCell followUp={lead.next_follow_up} now={new Date(followUpClock)}
                            onOpen={lead.next_follow_up ? () => setFollowUpEditor(lead.next_follow_up ?? null) : undefined} />
                        </td>

                        {/* Date */}
                        <td className="px-5 py-3.5 text-sm text-gray-600 whitespace-nowrap">
                          {formatLeadTableDate(lead)}
                        </td>

                        {/* Actions */}
                        <td className="px-5 py-3.5">
                          <div className="flex items-center gap-1">
                            <ActionsMenu
                              lead={lead}
                              canEdit={canEditLead(lead)}
                              canDelete={isManager}
                              onEdit={() => setModalLead(lead)}
                              onDelete={() => { if (confirm('Delete this lead?')) deleteMutation.mutate(lead.id); }}
                              onView={() => setPanelLead(lead)}
                              onConvert={() => setConvertLead(lead)}
                              onReminder={() => setReminderLead(lead)}
                              onWhatsApp={() => setWaLead(lead)}
                              onProposal={() => {
                                if (!isPaidPlan()) { router.push('/plans'); return; }
                                router.push(`/leads/${lead.id}/proposals/new`);
                              }}
                              onChangeStatus={(s) => {
                                if (s === 'converted') { setConvertLead(lead); }
                                else if (s === 'lost') { setLostReasonLead(lead); }
                                else if (isScheduledLeadStatus(s)) { setScheduleStatusLead({ lead, status: s }); }
                                else if (isRemarkLeadStatus(s)) { setRemarkStatusLead({ lead, status: s }); }
                                else statusMutation.mutate({ id: lead.id, status: s });
                              }}
                            />
                          </div>
                        </td>
                      </motion.tr>
                    ))}
                  </AnimatePresence>
                  {leads.length === 0 && hasActiveFilters && (
                    <tr>
                      <td colSpan={isManager ? 10 : 9} className="px-5 py-10 text-center text-gray-400 text-sm">
                        No leads match your filters.
                        <button onClick={clearAllFilters} className="ml-2 text-indigo-600 hover:underline">Clear filters</button>
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          )}

          {/* Pagination */}
          {meta && meta.last_page > 1 && (
            <div className="px-5 py-4 border-t border-gray-100 flex items-center justify-between">
              <span className="text-xs text-gray-400">Page {meta.current_page} of {meta.last_page} · {meta.total} leads</span>
              <div className="flex gap-2">
                <button onClick={() => updateParams({ page: String(Math.max(1, page - 1)) })} disabled={page === 1}
                  className="px-3 py-1.5 border border-gray-200 rounded-lg text-xs font-medium disabled:opacity-40 hover:bg-gray-50 transition-colors">← Prev</button>
                <button onClick={() => updateParams({ page: String(Math.min(meta.last_page, page + 1)) })} disabled={page === meta.last_page}
                  className="px-3 py-1.5 border border-gray-200 rounded-lg text-xs font-medium disabled:opacity-40 hover:bg-gray-50 transition-colors">Next →</button>
              </div>
            </div>
          )}
        </div>
      </div>

      <Modal open={bulkModalOpen} onClose={() => setBulkModalOpen(false)} title="Bulk Reassign Leads" maxWidth="max-w-md">
        <div className="space-y-4">
          <p className="text-sm text-gray-600">Reassign <strong>{selectedCount.toLocaleString()}</strong> selected lead(s). This action is recorded in each lead timeline.</p>
          {bulkError && <div className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">{bulkError}</div>}
          <div>
            <label className="mb-1 block text-xs font-semibold text-gray-700">New owner</label>
            <select value={bulkAssignee} onChange={(event) => setBulkAssignee(event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-sm">
              <option value="">Unassigned</option>
              {(teamMembers ?? []).filter((member) => member.is_active).map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}
            </select>
          </div>
          <div className="flex gap-3">
            <button onClick={() => bulkReassignMutation.mutate()} disabled={bulkReassignMutation.isPending || selectedCount === 0} className="flex-1 rounded-xl bg-indigo-600 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
              {bulkReassignMutation.isPending ? 'Reassigning…' : 'Confirm Reassignment'}
            </button>
            <button onClick={() => setBulkModalOpen(false)} className="rounded-xl border border-gray-200 px-4 text-sm text-gray-600">Cancel</button>
          </div>
        </div>
      </Modal>

      {/* Edit / Create modal */}
      <Modal
        open={modalLead !== undefined}
        onClose={() => {
          setLeadPhoneError(null);
          setModalLead(undefined);
        }}
        title={modalLead ? 'Edit Lead' : 'Add Lead'}
        maxWidth="max-w-6xl"
      >
        <LeadForm
          lead={modalLead}
          presetClientId={modalLead ? undefined : presetClientId}
          onSave={handleSave}
          onClose={() => {
            setLeadPhoneError(null);
            setModalLead(undefined);
          }}
          saving={isSaving}
          phoneError={leadPhoneError}
          onPhoneChange={() => setLeadPhoneError(null)}
        />
      </Modal>

      {/* Convert to deal modal */}
      <Modal
        open={convertLead !== null}
        onClose={() => setConvertLead(null)}
        title="Convert Lead to Deal"
        maxWidth="max-w-md"
      >
        {convertLead && (
          <ConvertToDealFormFromLead
            lead={convertLead}
            pipelines={pipelines}
            onSave={(p) => convertMutation.mutate({ id: convertLead.id, payload: p })}
            onClose={() => setConvertLead(null)}
            saving={convertMutation.isPending}
          />
        )}
      </Modal>

      {/* Reminder modal */}
      {reminderLead && (
        <ReminderModal
          lead={reminderLead}
          currentUserId={user!.id}
          workView={workView}
          onClose={() => setReminderLead(null)}
          onCreated={() => {
            qc.invalidateQueries({ queryKey: ['lead-work'] });
            qc.invalidateQueries({ queryKey: ['leads'] });
            qc.invalidateQueries({ queryKey: ['activities'] });
            qc.invalidateQueries({ queryKey: ['lead-activities', reminderLead.id] });
            setReminderLead(null);
          }}
        />
      )}

      {/* Lost reason modal */}
      {lostReasonLead && (
        <LostReasonModal
          lead={lostReasonLead}
          onClose={() => setLostReasonLead(null)}
          onConfirm={(reason) => statusMutation.mutate({ id: lostReasonLead.id, status: 'lost', lost_reason: reason })}
          saving={statusMutation.isPending}
        />
      )}

      {/* Follow-up / Meeting schedule modal */}
      {scheduleStatusLead && (
        <ScheduleStatusModal
          lead={scheduleStatusLead.lead}
          status={scheduleStatusLead.status}
          onClose={() => setScheduleStatusLead(null)}
          onConfirm={({ scheduleAt, remark }) =>
            statusMutation.mutate({
              id: scheduleStatusLead.lead.id,
              status: scheduleStatusLead.status,
              schedule_at: scheduleAt,
              remark,
            })
          }
          saving={statusMutation.isPending}
        />
      )}

      {/* Ringing / Important remark modal */}
      {remarkStatusLead && (
        <RemarkStatusModal
          lead={remarkStatusLead.lead}
          status={remarkStatusLead.status}
          onClose={() => setRemarkStatusLead(null)}
          onConfirm={(remark) =>
            statusMutation.mutate({
              id: remarkStatusLead.lead.id,
              status: remarkStatusLead.status,
              remark: remark || undefined,
            })
          }
          saving={statusMutation.isPending}
        />
      )}

      {workModeOpen && workSession.data && <LeadWorkMode session={workSession.data} scope={workScope}
        followUpNow={new Date(followUpClock)} onOpenFollowUp={setFollowUpEditor}
        onClose={() => setWorkModeOpen(false)}
        onSession={(session) => qc.setQueryData(workSessionKey, session)}
        onConvert={(lead) => { setWorkModeOpen(false); setConvertLead(lead); }}
        onExternal={(path) => {
          const params = new URLSearchParams(searchParams.toString());
          params.set('work_mode', '1');
          sessionStorage.setItem('leads-return-url', `/leads?${params}`);
          router.push(path);
        }}
        canPropose={isPaidPlan()} canDraft={!!workBillingPermissions.data?.effective.create_draft} />}
      {workReportOpen && <LeadWorkReport scope={workScope} onClose={() => setWorkReportOpen(false)}
        employees={isManager ? (teamMembers ?? []) : undefined}
        departments={showDepartmentFilters ? departmentCounts : undefined}
        canExport={['business', 'enterprise'].includes(importSubscription?.plan ?? '') && !importSubscription?.is_expired} />}
      {followUpEditor && <FollowUpEditor key={followUpEditor.id} followUp={followUpEditor} canEdit={isManager} onClose={() => setFollowUpEditor(null)} />}

      {/* WhatsApp template modal */}
      {waLead && (
        <LeadWhatsAppModal
          lead={waLead}
          workView={workView}
          onClose={() => setWaLead(null)}
          onSent={() => {
            qc.invalidateQueries({ queryKey: ['lead-work'] });
            qc.invalidateQueries({ queryKey: ['leads'] });
            qc.invalidateQueries({ queryKey: ['lead-timeline', waLead.id] });
            qc.invalidateQueries({ queryKey: ['lead-activities', waLead.id] });
            qc.invalidateQueries({ queryKey: ['activities'] });
            setWaLead(null);
          }}
        />
      )}

      {/* Lead detail side panel + backdrop */}
      <AnimatePresence>
        {panelLead && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              className="fixed inset-0 bg-black/20 z-40"
              onClick={() => setPanelLead(null)}
            />
            <LeadPanel
              lead={panelLead}
              onClose={() => setPanelLead(null)}
              onEdit={() => { setModalLead(panelLead); setPanelLead(null); }}
            />
          </>
        )}
      </AnimatePresence>
    </>
  );
}
