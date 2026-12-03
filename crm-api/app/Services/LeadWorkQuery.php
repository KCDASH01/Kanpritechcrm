<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Lead;
use App\Models\LeadImportRow;
use App\Models\LeadTimeline;
use App\Models\User;
use App\Services\LeadImports\ImportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class LeadWorkQuery
{
    public const TERMINAL = ['converted', 'lost', 'not_interested'];
    public const CARDS = ['attended_today', 'not_attended_today', 'never_attended', 'followup_today', 'followup_overdue'];
    public const WORK_FILTERS = [
        ...self::CARDS, 'followup_upcoming', 'followup_none', 'attended_yesterday', 'attended_7', 'attended_30',
        'inactive_3', 'inactive_7', 'inactive_15', 'inactive_30',
    ];
    public const SORTS = ['newest', 'oldest', 'oldest_unattended', 'newest_unattended', 'least_recently_attended', 'most_recently_attended', 'followup_priority',
        'followup_earliest', 'followup_latest', 'followup_overdue_first'];
    public const LEGACY_SORTS = ['created_at', 'lead_date', 'first_name', 'last_name', 'email', 'company', 'score', 'status'];

    public function filterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:191'],
            'status' => ['nullable', 'in:'.implode(',', Lead::STATUSES)],
            'types' => ['nullable', 'string', 'max:191'],
            'source' => ['nullable', 'string', 'max:191'],
            'client_type' => ['nullable', 'in:NEW,EXISTING'],
            'business_type' => ['nullable', 'in:ONE_TIME,RECURRING'],
            'market_type' => ['nullable', 'in:DOMESTIC,INTERNATIONAL'],
            'assigned_to' => ['nullable', 'integer', 'min:1'],
            'unassigned' => ['nullable', function ($attribute, $value, $fail) {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                    $fail('The unassigned filter must be true or false.');
                }
            }],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'import_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'stage_id' => ['nullable', 'integer', 'min:1'],
            'pipeline_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'work_activity' => ['nullable', 'in:'.implode(',', self::WORK_FILTERS)],
            'activity_from' => ['nullable', 'date_format:Y-m-d'],
            'activity_to' => ['nullable', 'date_format:Y-m-d'],
            'work_sort' => ['nullable', 'in:'.implode(',', self::SORTS)],
            'sort_by' => ['nullable', 'in:'.implode(',', self::LEGACY_SORTS)],
            'sort_dir' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function today(User $viewer): Carbon
    {
        return Carbon::today($viewer->organization?->timezone ?: config('app.timezone'));
    }

    public function storage(Carbon $date): Carbon
    {
        return $date->copy()->setTimezone(config('app.timezone'));
    }

    public function coverage(User $viewer): ?string
    {
        return $viewer->organization?->lead_work_tracking_started_at ?? $viewer->organization?->getRawOriginal('created_at');
    }

    public function actor(User $viewer, array $filters): ?int
    {
        return $viewer->isEmployee() ? $viewer->id : (! empty($filters['assigned_to']) ? (int) $filters['assigned_to'] : null);
    }

    public function events(User $viewer, ?int $actorId): Builder
    {
        return LeadTimeline::query()->where('lead_timeline.organization_id', $viewer->organization_id)
            ->whereNotNull('lead_timeline.work_type')->whereNotNull('lead_timeline.user_id')
            ->when($actorId, fn ($query) => $query->where('lead_timeline.user_id', $actorId));
    }

    public function latest(User $viewer, array $filters): Builder
    {
        return $this->events($viewer, $this->actor($viewer, $filters))->whereColumn('lead_timeline.lead_id', 'leads.id')
            ->orderByDesc('lead_timeline.created_at')->orderByDesc('lead_timeline.id')->limit(1);
    }

    public function due(User $viewer)
    {
        return app(LeadFollowUp::class)->pending($viewer)->whereColumn('activities.subject_id', 'leads.id');
    }

    private function applyWorkFilters(Builder $query, User $viewer, array $filters): Builder
    {
        $activity = $filters['work_activity'] ?? null;
        $from = $filters['activity_from'] ?? null;
        $to = $filters['activity_to'] ?? null;
        if (! $activity && ! $from && ! $to) {
            return $query;
        }
        Validator::make($filters, [
            'work_activity' => ['nullable', 'in:'.implode(',', self::WORK_FILTERS)],
            'activity_from' => ['nullable', 'date_format:Y-m-d'],
            'activity_to' => ['nullable', 'date_format:Y-m-d', ...($from ? ['after_or_equal:activity_from'] : [])],
        ])->validate();
        $today = $this->today($viewer);
        $events = $this->events($viewer, $this->actor($viewer, $filters))->whereColumn('lead_timeline.lead_id', 'leads.id')->selectRaw('1');
        $window = match ($activity) {
            'attended_today', 'not_attended_today' => [$today, $today->copy()->addDay()],
            'attended_yesterday' => [$today->copy()->subDay(), $today],
            'attended_7' => [$today->copy()->subDays(6), $today->copy()->addDay()],
            'attended_30' => [$today->copy()->subDays(29), $today->copy()->addDay()],
            default => null,
        };
        if ($window) {
            $within = (clone $events)->where('created_at', '>=', $this->storage($window[0]))->where('created_at', '<', $this->storage($window[1]));
            if ($activity === 'not_attended_today') {
                $query->whereNotIn('leads.status', self::TERMINAL)->whereNotExists($within);
            } else {
                $query->whereExists($within);
            }
        } elseif ($activity === 'never_attended') {
            $query->whereNotIn('leads.status', self::TERMINAL)->whereNotExists(clone $events)
                ->where('leads.created_at', '>=', $this->coverage($viewer) ?? '9999-01-01');
        } elseif (in_array($activity, ['followup_today', 'followup_overdue', 'followup_upcoming'], true)) {
            $due = app(LeadFollowUp::class)->filter($this->due($viewer)->selectRaw('1'), $viewer, substr($activity, 9));
            $query->whereNotIn('leads.status', self::TERMINAL)->whereExists($due);
        } elseif ($activity === 'followup_none') {
            $query->whereNotExists($this->due($viewer)->selectRaw('1'));
        } elseif (in_array($activity, ['inactive_3', 'inactive_7', 'inactive_15', 'inactive_30'], true)) {
            $cutoff = $this->storage($today->copy()->subDays((int) substr($activity, 9)));
            $query->whereNotIn('leads.status', self::TERMINAL)->where('leads.created_at', '<', $cutoff)
                ->whereNotExists((clone $events)->where('created_at', '>=', $cutoff))
                ->where(fn ($within) => $within->where('leads.created_at', '>=', $this->coverage($viewer) ?? '9999-01-01')
                    ->orWhereExists(clone $events));
        }
        if ($from || $to) {
            $timezone = $today->timezone;
            $query->whereExists((clone $events)
                ->when($from, fn ($q) => $q->where('created_at', '>=', $this->storage(Carbon::parse($from, $timezone)->startOfDay())))
                ->when($to, fn ($q) => $q->where('created_at', '<', $this->storage(Carbon::parse($to, $timezone)->startOfDay()->addDay()))));
        }

        return $query;
    }

    public function ordering(Builder $query, User $viewer, array $filters): string
    {
        $sort = $filters['work_sort'] ?? null;
        if (in_array($sort, ['oldest_unattended', 'newest_unattended', 'least_recently_attended', 'most_recently_attended'], true)) {
            $query->selectSub($this->latest($viewer, $filters)->select('created_at'), 'work_sort_attended');
        } elseif (in_array($sort, ['followup_priority', 'followup_earliest', 'followup_latest', 'followup_overdue_first'], true)) {
            $followUp = app(LeadFollowUp::class);
            $query->selectSub($followUp->next($this->due($viewer))->select('activities.due_at'), 'work_sort_due');
            if ($sort === 'followup_overdue_first') {
                $overdue = $followUp->filter($this->due($viewer), $viewer, 'overdue')->selectRaw('1')->limit(1);
                $query->selectSub($overdue, 'work_sort_overdue');
            }
        }

        return match ($sort) {
            'newest' => 'created_at DESC, id DESC',
            'oldest' => 'created_at ASC, id ASC',
            'oldest_unattended' => 'CASE WHEN work_sort_attended IS NULL THEN 0 ELSE 1 END, created_at ASC, id ASC',
            'newest_unattended' => 'CASE WHEN work_sort_attended IS NULL THEN 0 ELSE 1 END, created_at DESC, id DESC',
            'least_recently_attended' => 'CASE WHEN work_sort_attended IS NULL THEN 0 ELSE 1 END, work_sort_attended ASC, id ASC',
            'most_recently_attended' => 'CASE WHEN work_sort_attended IS NULL THEN 1 ELSE 0 END, work_sort_attended DESC, id DESC',
            'followup_priority', 'followup_earliest' => 'CASE WHEN work_sort_due IS NULL THEN 1 ELSE 0 END, work_sort_due ASC, id ASC',
            'followup_latest' => 'CASE WHEN work_sort_due IS NULL THEN 1 ELSE 0 END, work_sort_due DESC, id ASC',
            'followup_overdue_first' => 'CASE WHEN work_sort_overdue = 1 THEN 0 WHEN work_sort_due IS NULL THEN 2 ELSE 1 END, work_sort_due ASC, id ASC',
            default => $this->legacyOrder($filters),
        };
    }

    private function legacyOrder(array $filters): string
    {
        $field = $filters['sort_by'] ?? 'created_at';
        if (! in_array($field, self::LEGACY_SORTS, true)) {
            $field = 'created_at';
        }
        $direction = ($filters['sort_dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

        return "$field $direction, id $direction";
    }

    public function ranked(Builder $filtered, User $viewer, array $filters)
    {
        $filtered->select(array_map(fn ($column) => 'leads.'.$column, ['id', ...self::LEGACY_SORTS]));
        $order = $this->ordering($filtered, $viewer, $filters);

        return DB::query()->fromSub($filtered, 'candidate')->selectRaw("id, ROW_NUMBER() OVER (ORDER BY $order) AS position");
    }

    public function filtered(User $viewer, array $filters): Builder
    {
        $query = Lead::query()->where('leads.organization_id', $viewer->organization_id);
        if (array_key_exists('import_id', $filters)) {
            $validated = Validator::make($filters, ['import_id' => ['required', 'integer', 'min:1']])->validate();
            $access = app(ImportAccess::class);
            abort_unless($access->canImport($viewer), 403, 'Lead import requires an active Business or Enterprise membership.');
            $import = $access->visible($viewer)->findOrFail($validated['import_id']);
            $query->whereIn('leads.id', LeadImportRow::where('lead_import_id', $import->id)
                ->where('status', 'created')->select('lead_id'));
        }

        if ($viewer->isEmployee()) {
            $query->where('leads.assigned_to', $viewer->id);
        }

        if ($search = ($filters['search'] ?? null)) {
            $query->where(function ($q) use ($search) {
                $q->where('leads.first_name', 'like', "%{$search}%")
                    ->orWhere('leads.last_name', 'like', "%{$search}%")
                    ->orWhere('leads.email', 'like', "%{$search}%")
                    ->orWhere('leads.company', 'like', "%{$search}%")
                    ->orWhere('leads.phone', 'like', "%{$search}%");
            });
        }

        foreach (['status', 'source', 'types', 'client_type', 'business_type', 'market_type'] as $field) {
            if ($value = ($filters[$field] ?? null)) {
                $query->where("leads.{$field}", $value);
            }
        }
        foreach (['stage_id', 'pipeline_id', 'client_id'] as $field) {
            if ($value = ($filters[$field] ?? null)) {
                $query->where("leads.{$field}", $value);
            }
        }

        if (filter_var($filters['unassigned'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNull('leads.assigned_to');
        } elseif (! empty($filters['assigned_to'])) {
            $query->where('leads.assigned_to', (int) $filters['assigned_to']);
        }

        if ($dateFrom = ($filters['date_from'] ?? null)) {
            $query->whereDate('leads.lead_date', '>=', $dateFrom);
        }
        if ($dateTo = ($filters['date_to'] ?? null)) {
            $query->whereDate('leads.lead_date', '<=', $dateTo);
        }

        if ($departmentId = ($filters['department_id'] ?? null)) {
            abort_unless($viewer->isOwner(), 403, 'You are not allowed to filter leads by department.');
            $departmentExists = Department::query()
                ->whereKey($departmentId)
                ->where('organization_id', $viewer->organization_id)
                ->exists();
            abort_unless($departmentExists, 422, 'Invalid department.');
            $query->whereHas('assignedTo.departments', fn ($q) => $q->where('departments.id', $departmentId));
        }

        return $this->applyWorkFilters($query, $viewer, $filters);
    }

}
