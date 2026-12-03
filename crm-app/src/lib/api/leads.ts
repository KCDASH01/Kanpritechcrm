import client from './client';
import type { ApiResponse, Lead, NextFollowUp, PaginatedResponse } from '@/types';

export interface LeadDepartmentCount {
  id: number;
  name: string;
  leads_count: number;
}

export interface LeadDepartmentCounts {
  total: number;
  departments: LeadDepartmentCount[];
}

export interface LeadMarketCounts {
  total: number;
  markets: Array<{
    market_type: 'DOMESTIC' | 'INTERNATIONAL';
    label: string;
    leads_count: number;
  }>;
}

export interface LeadListSummary {
  total: number;
  domestic: number;
  international: number;
  unclassified?: number;
  departments?: LeadDepartmentCount[];
}

export interface LeadListResponse extends PaginatedResponse<Lead> {
  meta: PaginatedResponse<Lead>['meta'] & { summary: LeadListSummary };
}

export interface LeadCatalogueOption {
  id: number;
  type: 'product' | 'service';
  code: string;
  name: string;
  category?: string | null;
}

export interface LeadFilters {
  search?: string;
  status?: string;
  source?: string;
  types?: string;
  stage_id?: number;
  pipeline_id?: number;
  client_id?: number;
  import_id?: number;
  assigned_to?: number | null;
  unassigned?: boolean;
  department_id?: number;
  client_type?: string;
  business_type?: string;
  market_type?: string;
  date_from?: string;
  date_to?: string;
  work_activity?: string;
  activity_from?: string;
  activity_to?: string;
  work_sort?: string;
  include_work?: boolean;
  sort_by?: string;
  sort_dir?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
}

export interface LeadWorkSession {
  state: 'preferences' | 'active' | 'paused' | 'completed';
  revision: number;
  filters: LeadFilters;
  preferred_sort: string | null;
  lead_id: number | null;
  position: number | null;
  page: number | null;
  total: number;
  completed: number;
  remaining: number;
  unavailable: number;
  new_outside_queue: number;
}

export interface LeadWorkSummary {
  counts: Record<string, number>;
  timezone: string;
  next_follow_up_transition_at?: string | null;
  last_attended: { lead_id: number; lead_name: string; at: string; type: string; description: string; status: string | null } | null;
}

export interface LeadWorkDetail {
  lead: Lead;
  notes: { id: number; content: string; created_at: string }[];
  followup: (NextFollowUp & { title: string }) | null;
  last_attended_at: string | null;
  timezone: string;
}

export interface LeadWorkReportFilters {
  period: string;
  date_from?: string;
  date_to?: string;
  employee_id?: number;
  department_id?: number;
  market_type?: string;
}

export interface LeadWorkReportData {
  timezone: string;
  from: string;
  to: string;
  metrics: Record<string, number | string | null>;
  employees: { id: number; name: string; activities: number; unique_leads: number; outcomes: Record<string, number> }[];
}

export const leadWorkApi = {
  summary: (params: LeadFilters) => client.get<{ data: LeadWorkSummary }>('/leads/work/summary', { params }).then((r) => r.data.data),
  session: () => client.get<{ data: LeadWorkSession | null }>('/leads/work/session').then((r) => r.data.data),
  changeSession: (data: { action: 'start' | 'resume' | 'pause' | 'reset' | 'previous' | 'skip' | 'advance' | 'sort'; revision?: number; lead_id?: number; command_id?: string; filters?: LeadFilters; sort?: string | null; confirmed?: boolean }) =>
    client.post<{ data: LeadWorkSession | null }>('/leads/work/session', data).then((r) => r.data.data),
  detail: (id: number) => client.get<{ data: LeadWorkDetail }>(`/leads/${id}/work/detail`).then((r) => r.data.data),
  saveNext: (id: number, data: { revision: number; command_id: string; status?: string; lost_reason?: string; schedule_at?: string; conversation_note?: string }) =>
    client.put<{ data: LeadWorkSession }>(`/leads/${id}/work/next`, data).then((r) => r.data.data),
  report: (params: LeadWorkReportFilters) =>
    client.get<{ data: LeadWorkReportData }>('/leads/work/report', { params }).then((r) => r.data.data),
  exportReport: (params: LeadWorkReportFilters) =>
    client.get<Blob>('/leads/work/report/export', { params, responseType: 'blob' }).then((r) => r.data),
};

export interface LeadPayload {
  catalogue_item_id?: number | null;
  client_id?: number | null;
  client_type: 'NEW' | 'EXISTING';
  business_type: 'ONE_TIME' | 'RECURRING';
  market_type: 'DOMESTIC' | 'INTERNATIONAL';
  first_name: string;
  last_name?: string;
  email?: string;
  phone?: string;
  company?: string;
  job_title?: string;
  website?: string;
  status?: string;
  source?: string;
  types?: string;
  industry?: string;
  city?: string;
  state?: string;
  country?: string;
  notes?: string;
  score?: number;
  pipeline_id?: number;
  stage_id?: number;
  assigned_to?: number | null;
  custom_fields?: Record<string, unknown>;
  external_lead_id?: string;
  lost_reason?: string;
  schedule_at?: string;
  remark?:     string;
  department_id?: number | null;
  expected_value?: number | null;
  currency?: 'INR' | 'USD';
  recurring_frequency?: 'MONTHLY' | 'QUARTERLY' | 'HALF_YEARLY' | 'YEARLY' | null;
  recurring_amount?: number | null;
  recurring_start_date?: string | null;
  recurring_end_type?: 'ONGOING' | 'FIXED' | null;
  recurring_end_date?: string | null;
  next_billing_date?: string | null;
  billing_cycles?: number | null;
  contract_value?: number | null;
}

export interface LeadTimelineEntry {
  id:          number;
  action:      string;
  description: string;
  meta:        Record<string, unknown> | null;
  user:        { id: number; name: string } | null;
  created_at:  string;
}

export interface ConvertPaymentPayload {
  amount: number;
  payment_date: string;
  payment_mode: 'cash' | 'cheque' | 'bank_transfer' | 'upi' | 'card' | 'aggregator' | 'other';
  txn_or_utr_number?: string;
  notes?: string;
}

export interface ConvertPayload {
  pipeline_id: number;
  stage_id:    number;
  title?:      string;
  value?:      number;
  currency?:   'INR' | 'USD';
  payment?:    ConvertPaymentPayload;
}

export interface ConvertToDealResponse {
  data: unknown;
  message: string;
  deal_status?: string;
  deal_marked_won?: boolean;
}

export const leadsApi = {
  catalogueOptions: () =>
    client.get<{ data: LeadCatalogueOption[] }>('/leads/catalogue-options').then((r) => r.data.data),

  marketCounts: () =>
    client.get<{ data: LeadMarketCounts }>('/leads/market-counts').then((r) => r.data.data),

  departmentCounts: () =>
    client.get<{ data: LeadDepartmentCounts }>('/leads/department-counts').then((r) => r.data.data),

  list: (filters?: LeadFilters) =>
    client.get<LeadListResponse>('/leads', { params: filters }).then((r) => r.data),

  bulkReassign: (payload: {
    selection: 'selected' | 'matching';
    lead_ids?: number[];
    filters?: LeadFilters;
    assigned_to: number | null;
    reason?: string;
  }) => client.post<{
    message: string;
    requested_leads: number;
    reassigned_leads: number;
    unchanged_leads: number;
  }>('/leads/bulk-reassign', payload).then((r) => r.data),

  get: (id: number) =>
    client.get<ApiResponse<Lead>>(`/leads/${id}`).then((r) => r.data.data),

  create: (payload: LeadPayload) =>
    client.post<ApiResponse<Lead>>('/leads', payload).then((r) => r.data.data),

  update: (id: number, payload: Partial<LeadPayload>, work?: { view: LeadFilters; operationId: string }) =>
    client.put<ApiResponse<Lead>>(`/leads/${id}`, work ? { ...payload, work_view: work.view } : payload,
      work ? { headers: { 'Idempotency-Key': work.operationId } } : undefined).then((r) => r.data.data),

  delete: (id: number) =>
    client.delete(`/leads/${id}`).then((r) => r.data),

  timeline: (id: number) =>
    client.get<{ data: LeadTimelineEntry[] }>(`/leads/${id}/timeline`).then((r) => r.data.data),
  confirmWhatsApp: (id: number, message: string, operationId: string, view?: LeadFilters) =>
    client.post(`/leads/${id}/work/whatsapp`, { confirmed: true, message, work_view: view }, {
      headers: { 'Idempotency-Key': operationId },
    }),

  convertToDeal: (id: number, payload: ConvertPayload, view?: LeadFilters) =>
    client.post<ConvertToDealResponse>(`/leads/${id}/convert`, { ...payload, work_view: view }).then((r) => r.data),
};
