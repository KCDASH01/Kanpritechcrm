<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LeadWorkReport
{
    public function __construct(private readonly LeadWorkQuery $leads) {}

    public function build(User $viewer, array $filters): array
    {
        abort_if(! $viewer->isAdmin() && ! empty($filters['employee_id']), 403);
        abort_if(! $viewer->isOwner() && ! empty($filters['department_id']), 403);
        $today = $this->leads->today($viewer);
        [$start, $end] = $this->period($today, $filters);
        $startAt = $this->leads->storage($start);
        $endAt = $this->leads->storage($end);
        $actorId = $viewer->isEmployee() ? $viewer->id : ($filters['employee_id'] ?? null);
        $actors = User::query()->where('organization_id', $viewer->organization_id)
            ->when($actorId, fn ($q) => $q->whereKey($actorId))
            ->when(! empty($filters['department_id']), fn ($q) => $q->whereHas('departments', fn ($departments) => $departments->where('departments.id', $filters['department_id'])));
        if ($actorId) {
            abort_unless((clone $actors)->exists(), 404);
        }
        $leadFilters = array_filter([
            'market_type' => $filters['market_type'] ?? null, 'department_id' => $filters['department_id'] ?? null,
        ]);
        $visible = $this->leads->filtered($viewer, $leadFilters)->select('leads.id');
        $assignedFilters = $leadFilters + ($actorId ? ['assigned_to' => $actorId] : []);
        $events = $this->leads->events($viewer, $actorId ? (int) $actorId : null)
            ->whereIn('lead_timeline.lead_id', $visible)
            ->whereIn('lead_timeline.user_id', (clone $actors)->select('id'))
            ->where('lead_timeline.created_at', '>=', $startAt)->where('lead_timeline.created_at', '<', $endAt);
        $unique = (clone $events)->distinct()->count('lead_timeline.lead_id');
        $revisited = (clone $events)->whereExists(DB::table('lead_timeline as earlier')
            ->whereColumn('earlier.organization_id', 'lead_timeline.organization_id')
            ->whereColumn('earlier.lead_id', 'lead_timeline.lead_id')
            ->whereColumn('earlier.user_id', 'lead_timeline.user_id')
            ->whereNotNull('earlier.work_type')->where('earlier.created_at', '<', $startAt)->selectRaw('1'))
            ->distinct()->count('lead_timeline.lead_id');
        $byType = (clone $events)->selectRaw('work_type, COUNT(*) as total')->groupBy('work_type')->pluck('total', 'work_type');
        $times = (clone $events)->selectRaw('MIN(created_at) as first_at, MAX(created_at) as last_at')->first();
        $timezone = $today->timezoneName;
        $toTimestamp = fn ($value) => $value ? Carbon::parse($value, config('app.timezone'))->setTimezone($timezone)->toIso8601String() : null;
        $outcomes = (clone $events)->whereNotNull('work_to_status')->selectRaw('user_id, work_to_status, COUNT(*) as total')
            ->groupBy('user_id', 'work_to_status')->get()->groupBy('user_id');
        $totals = (clone $events)->selectRaw('user_id, COUNT(*) as activities, COUNT(DISTINCT lead_id) as unique_leads')
            ->groupBy('user_id')->get()->keyBy('user_id');
        $names = (clone $actors)->whereIn('id', $totals->keys())->orderBy('name')->get(['id', 'name']);

        return [
            'timezone' => $timezone, 'from' => $start->toDateString(), 'to' => $end->copy()->subDay()->toDateString(),
            'metrics' => [
                'assigned' => $this->leads->filtered($viewer, $assignedFilters)->whereNotNull('leads.assigned_to')->count(),
                'unique_attended' => $unique, 'activities' => (int) $byType->sum(),
                'never_attended' => $this->leads->filtered($viewer, $assignedFilters + ['work_activity' => 'never_attended'])->count(),
                'not_attended_today' => $this->leads->filtered($viewer, $assignedFilters + ['work_activity' => 'not_attended_today'])->count(),
                'new_attended' => $unique - $revisited, 'revisited' => $revisited,
                'followups_scheduled' => (int) ($byType['followup_scheduled'] ?? 0) + (int) ($byType['followup_rescheduled'] ?? 0),
                'followups_completed' => (int) ($byType['followup_completed'] ?? 0),
                'followups_overdue' => $this->leads->filtered($viewer, $assignedFilters + ['work_activity' => 'followup_overdue'])->count(),
                'proposals_created' => (int) ($byType['proposal_created'] ?? 0),
                'proformas_created' => (int) ($byType['proforma_created'] ?? 0),
                'converted' => (int) ($byType['converted'] ?? 0),
                'first_activity' => $toTimestamp($times?->first_at), 'last_activity' => $toTimestamp($times?->last_at),
            ],
            'employees' => $names->map(fn ($actor) => [
                'id' => $actor->id, 'name' => $actor->name,
                'activities' => (int) $totals[$actor->id]->activities, 'unique_leads' => (int) $totals[$actor->id]->unique_leads,
                'outcomes' => ($outcomes[$actor->id] ?? collect())->pluck('total', 'work_to_status')->map(fn ($total) => (int) $total)->all() ?: (object) [],
            ])->values(),
        ];
    }

    private function period(Carbon $today, array $filters): array
    {
        return match ($filters['period'] ?? 'today') {
            'yesterday' => [$today->copy()->subDay(), $today],
            'this_week' => [$today->copy()->startOfWeek(), $today->copy()->addDay()],
            'last_week' => [$today->copy()->subWeek()->startOfWeek(), $today->copy()->startOfWeek()],
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()->addDay()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->startOfMonth()],
            'custom' => [
                Carbon::parse($filters['date_from'], $today->timezone)->startOfDay(),
                Carbon::parse($filters['date_to'], $today->timezone)->startOfDay()->addDay(),
            ],
            default => [$today, $today->copy()->addDay()],
        };
    }
}
