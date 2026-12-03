import client from './client';
import type { Activity, ApiResponse, PaginatedResponse } from '@/types';
import type { LeadFilters } from './leads';
import { queryClient } from '@/lib/queryClient';

export interface ActivityPayload {
  subject_type?: 'lead' | 'deal';
  subject_id?: number;
  type: 'call' | 'email' | 'meeting' | 'task' | 'note' | 'deadline' | 'whatsapp';
  title: string;
  description?: string;
  due_at?: string | null;
  due_date?: string | null;
  priority?: 'low' | 'medium' | 'high';
  assigned_to?: number;
  is_done?: boolean;
}

export interface ActivityFilters {
  type?: string;
  is_done?: boolean;
  overdue?: boolean;
  subject_type?: 'lead' | 'deal';
  subject_id?: number;
  assigned_to?: number;
  sort_by?: string;
  sort_dir?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
  date_from?: string;
  date_to?: string;
}

function refreshActivityViews<T>(data: T): T {
  for (const key of ['leads', 'lead-work', 'lead-work-detail', 'activities', 'activity', 'lead-activities', 'follow-ups', 'calendar-events', 'schedule-alerts']) {
    void queryClient.invalidateQueries({ queryKey: [key] }, { cancelRefetch: false });
  }
  return data;
}

export const activitiesApi = {
  list: (filters?: ActivityFilters) =>
    client.get<PaginatedResponse<Activity>>('/activities', { params: filters }).then((r) => r.data),

  get: (id: number) =>
    client.get<ApiResponse<Activity>>(`/activities/${id}`).then((r) => r.data.data),

  create: (payload: ActivityPayload, work?: { view: LeadFilters; operationId: string }) =>
    client.post<ApiResponse<Activity>>('/activities', work ? { ...payload, work_view: work.view } : payload,
      work ? { headers: { 'Idempotency-Key': work.operationId } } : undefined).then((r) => refreshActivityViews(r.data.data)),

  update: (id: number, payload: Partial<ActivityPayload>) =>
    client.put<ApiResponse<Activity>>(`/activities/${id}`, payload).then((r) => refreshActivityViews(r.data.data)),

  markDone: (id: number) =>
    client.patch<ApiResponse<Activity>>(`/activities/${id}/done`).then((r) => refreshActivityViews(r.data.data)),

  delete: (id: number) =>
    client.delete(`/activities/${id}`).then((r) => refreshActivityViews(r.data)),
};
