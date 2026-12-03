<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LeadFollowUp
{
    public const SUBJECTS = ['lead', Lead::class];
    public const TYPES = ['task', 'call'];

    public function timezone(User $viewer): string
    {
        return $viewer->organization?->timezone ?: config('app.timezone');
    }

    public function scheduled(User $viewer): Builder
    {
        return DB::table('activities')->where('activities.organization_id', $viewer->organization_id)
            ->whereIn('activities.subject_type', self::SUBJECTS)->whereIn('activities.type', self::TYPES)
            ->whereNotNull('activities.due_at')->whereNull('activities.deleted_at');
    }

    public function pending(User $viewer): Builder
    {
        return $this->scheduled($viewer)->where('activities.is_done', false);
    }

    public function next(Builder $pending): Builder
    {
        return $pending->orderBy('activities.due_at')->orderBy('activities.id')->limit(1);
    }

    public function selected(User $viewer, iterable $ids): Collection
    {
        return Activity::hydrate($this->pending($viewer)->whereIntegerInRaw('id', collect($ids)->filter()->all())
            ->get()->all())->keyBy('id');
    }

    public function forLeads(User $viewer, iterable $leadIds): Collection
    {
        $ids = collect($leadIds)->all();
        if (! $ids) {
            return new Collection;
        }

        $ranked = $this->pending($viewer)->whereIntegerInRaw('activities.subject_id', $ids)
            ->select('activities.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY subject_id ORDER BY due_at, id) AS follow_up_rank');

        return Activity::hydrate(DB::query()->fromSub($ranked, 'pending_follow_ups')
            ->where('follow_up_rank', 1)->get()->all())->keyBy('subject_id');
    }

    public function filter(Builder $query, User $viewer, string $window, string $table = 'activities'): Builder
    {
        $now = now($this->timezone($viewer));
        $today = $now->toDateString();
        $storedNow = $now->copy()->setTimezone(config('app.timezone'));
        $tomorrow = $now->copy()->startOfDay()->addDay()->setTimezone(config('app.timezone'));
        $dueDate = $table.'.due_date';
        $dueAt = $table.'.due_at';

        return $query->where(function (Builder $due) use ($window, $today, $storedNow, $tomorrow, $dueDate, $dueAt) {
            $due->where(function (Builder $timed) use ($window, $storedNow, $tomorrow, $dueDate, $dueAt) {
                $timed->whereNull($dueDate);
                match ($window) {
                    'overdue' => $timed->where($dueAt, '<', $storedNow),
                    'today' => $timed->where($dueAt, '>=', $storedNow)->where($dueAt, '<', $tomorrow),
                    'upcoming' => $timed->where($dueAt, '>=', $tomorrow),
                };
            })->orWhere(function (Builder $allDay) use ($window, $today, $dueDate) {
                $allDay->where($dueDate, match ($window) {
                    'overdue' => '<', 'today' => '=', 'upcoming' => '>',
                }, $today);
            });
        });
    }

    public function betweenDays(Builder $query, User $viewer, ?string $from, ?string $to): void
    {
        $timezone = $this->timezone($viewer);
        $start = $from ? Carbon::parse($from, $timezone)->startOfDay() : null;
        $end = $to ? Carbon::parse($to, $timezone)->startOfDay() : null;
        $storage = config('app.timezone');

        $query->where(function (Builder $range) use ($start, $end, $storage) {
            $range->where(fn (Builder $timed) => $timed->whereNull('activities.due_date')
                ->when($start, fn ($q) => $q->where('activities.due_at', '>=', $start->copy()->setTimezone($storage)))
                ->when($end, fn ($q) => $q->where('activities.due_at', '<', $end->copy()->addDay()->setTimezone($storage))))
                ->orWhere(fn (Builder $dateOnly) => $dateOnly->whereNotNull('activities.due_date')
                    ->when($start, fn ($q) => $q->where('activities.due_date', '>=', $start->toDateString()))
                    ->when($end, fn ($q) => $q->where('activities.due_date', '<=', $end->toDateString())));
        });
    }

    public function status(Activity $activity, User $viewer): string
    {
        $timezone = $this->timezone($viewer);
        $now = now($timezone);
        $due = $this->scheduledAt($activity)->setTimezone($timezone);
        $date = $activity->due_date ?? $due->toDateString();
        $today = $now->toDateString();

        return match (true) {
            $date < $today || ($activity->due_date === null && $due->lt($now)) => 'overdue',
            $date === $today => 'due_today',
            $date === $now->copy()->addDay()->toDateString() => 'due_tomorrow',
            default => 'upcoming',
        };
    }

    public function scheduledAt(Activity $activity): ?Carbon
    {
        $stored = $activity->getRawOriginal('due_at');

        return $stored ? Carbon::parse($stored, config('app.timezone')) : null;
    }

    public function payload(Activity $activity, User $viewer): array
    {
        $timezone = $this->timezone($viewer);

        return [
            'id' => $activity->id,
            'at' => $this->scheduledAt($activity)->setTimezone($timezone)->toIso8601String(),
            'date' => $activity->due_date,
            'has_time' => $activity->due_date === null,
            'status' => $this->status($activity, $viewer),
            'timezone' => $timezone,
        ];
    }

    public function schedule(array $attributes, User $viewer): array
    {
        if (! array_key_exists('due_at', $attributes) && ! array_key_exists('due_date', $attributes)) {
            return $attributes;
        }
        $value = $attributes['due_date'] ?? $attributes['due_at'] ?? null;
        $attributes['due_date'] = $value && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? $value : null;
        $attributes['due_at'] = $value ? Carbon::parse($value, $this->timezone($viewer))->setTimezone(config('app.timezone')) : null;

        return $attributes;
    }
}
