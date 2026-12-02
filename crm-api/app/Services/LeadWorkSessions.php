<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadTimeline;
use App\Models\LeadWorkSession;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LeadWorkSessions
{
    public function __construct(private readonly LeadWorkQuery $leads) {}

    public function current(User $viewer): ?LeadWorkSession
    {
        return $this->owned($viewer)->first();
    }

    public function lockActor(User $viewer): void
    {
        User::query()->where('organization_id', $viewer->organization_id)->lockForUpdate()->findOrFail($viewer->id);
    }

    /** Call inside the transaction holding the actor lock. */
    public function initializeFromWork(User $viewer, ?LeadWorkSession $session, array $filters, LeadTimeline $event, bool $inView): void
    {
        $this->snapshot($viewer, $session, $filters, null, $event, $inView);
    }

    public function mutate(User $viewer, array $data): ?array
    {
        return DB::transaction(function () use ($viewer, $data) {
            // Lock the actor row even when a session does not exist yet.
            $this->lockActor($viewer);
            $session = $this->owned($viewer)->lockForUpdate()->first();
            $action = $data['action'];
            $command = $data['command_id'] ?? null;
            if ($session && $command && $session->last_command === $command) {
                return $this->payload($viewer, $session);
            }
            // Resume uses the latest saved cursor. It never applies a client's stale position.
            if ($session && ! in_array($action, ['sort', 'resume'], true)) {
                abort_unless((int) ($data['revision'] ?? 0) === $session->revision, 409, 'Work changed in another session. Refresh your work position.');
            }

            if (in_array($action, ['start', 'reset'], true)) {
                abort_if($session && $session->state !== 'preferences' && $action === 'start', 409, 'Confirm a reset before replacing the saved queue.');
                $session = $this->snapshot($viewer, $session, $data['filters'] ?? [], $command);
            } elseif ($action === 'sort') {
                $session ??= $this->owned($viewer)->create([
                    'organization_id' => $viewer->organization_id, 'user_id' => $viewer->id,
                    'state' => 'preferences', 'filters' => [], 'started_at' => now(),
                ]);
                $session->update(['preferred_sort' => $data['sort'] ?? null]);
            } elseif ($session && $session->state !== 'preferences') {
                $cursor = $session->cursor;
                $selected = $this->nextItem($viewer, $session);
                if ($action === 'previous') {
                    $viewed = $this->items($session)->where('lead_id', $data['lead_id'] ?? 0)->value('position');
                    $previous = $this->eligible($viewer, $session)->where('position', '<', $viewed ?? $selected?->position ?? $cursor)
                        ->orderByDesc('position')->first();
                    $cursor = $previous?->position ?? $cursor;
                } elseif (in_array($action, ['skip', 'advance'], true)) {
                    $candidates = $action === 'advance' ? $this->items($session) : $this->eligible($viewer, $session);
                    $item = $candidates->where('lead_id', $data['lead_id'] ?? 0)->first();
                    abort_unless($item, 409, 'This lead is no longer in the eligible work queue.');
                    if ($action === 'advance') {
                        abort_unless($this->finished($viewer, $session)->where('items.lead_id', $item->lead_id)->exists(), 422, 'Save a qualifying activity before continuing.');
                    }
                    $cursor = $item->position + 1;
                }

                $session->update([
                    'state' => $action === 'pause' ? 'paused' : 'active', 'cursor' => $cursor,
                    'revision' => $session->revision + 1, 'last_command' => $command,
                ]);
                if (! $this->nextItem($viewer, $session)) {
                    $session->update(['state' => 'completed']);
                }
            }

            return $session ? $this->payload($viewer, $session, $action === 'previous') : null;
        }, 3);
    }

    public function saveAndAdvance(User $viewer, Lead $lead, array $command, callable $save): array
    {
        return DB::transaction(function () use ($viewer, $lead, $command, $save) {
            $this->lockActor($viewer);
            $session = $this->owned($viewer)->lockForUpdate()->firstOrFail();
            if ($session->last_command === $command['command_id']) {
                return $this->payload($viewer, $session);
            }
            abort_unless($session->revision === (int) $command['revision'], 409, 'Work changed in another session. Refresh your work position.');
            abort_unless($this->eligible($viewer, $session)->where('items.lead_id', $lead->id)->exists(), 404);
            $lead = $this->leads->filtered($viewer, [])->lockForUpdate()->findOrFail($lead->id);
            $events = $this->leads->events($viewer, $viewer->id)->where('lead_id', $lead->id);
            $before = (clone $events)->max('id') ?? 0;
            $save($lead);
            abort_unless($events->where('id', '>', $before)->exists(), 422, 'Enter a qualifying change or conversation note before continuing.');

            return $this->mutate($viewer, $command + ['action' => 'advance', 'lead_id' => $lead->id]);
        }, 3);
    }

    private function snapshot(User $viewer, ?LeadWorkSession $session, array $filters, ?string $command, ?LeadTimeline $event = null, bool $includeInitialLead = false): LeadWorkSession
    {
        if ($session && $session->state === 'preferences' && ! isset($filters['work_sort']) && $session->preferred_sort) {
            $filters['work_sort'] = $session->preferred_sort;
        }
        $origin = $event ? $event->id - 1 : $this->leads->events($viewer, $viewer->id)->max('id');
        $values = [
            'organization_id' => $viewer->organization_id, 'user_id' => $viewer->id,
            'filters' => $filters, 'preferred_sort' => $filters['work_sort'] ?? $session?->preferred_sort,
            'started_at' => $event?->created_at ?? now(), 'starting_event_id' => $origin ?? 0,
            'starting_lead_id' => Lead::withTrashed()->where('organization_id', $viewer->organization_id)->max('id') ?? 0,
            'state' => 'active', 'cursor' => 1, 'revision' => ($session?->revision ?? 0) + 1, 'last_command' => $command,
        ];
        if ($session) {
            $session->update($values);
            $this->items($session)->delete();
        } else {
            $session = LeadWorkSession::create($values);
        }
        $candidates = $this->leads->filtered($viewer, $filters)->whereNotIn('leads.status', LeadWorkQuery::TERMINAL);
        if (empty($filters['work_activity']) && ! $event) {
            $today = $this->leads->storage($this->leads->today($viewer));
            $candidates->whereNotExists($this->leads->events($viewer, $viewer->id)->whereColumn('lead_timeline.lead_id', 'leads.id')
                ->where('lead_timeline.created_at', '>=', $today)->selectRaw('1'));
        }
        if ($event) {
            // The qualifying edit may have changed the lead's status or removed it from the saved filter.
            $candidates->where('leads.id', '<>', $event->lead_id);
        }
        if ($includeInitialLead) {
            DB::table('lead_work_session_items')->insert(['session_id' => $session->id, 'lead_id' => $event->lead_id, 'position' => 1]);
        }
        $ranked = $this->leads->ranked($candidates, $viewer, $filters);
        DB::table('lead_work_session_items')->insertUsing(['session_id', 'lead_id', 'position'],
            DB::query()->fromSub($ranked, 'ranked')->selectRaw('? as session_id, id, position + ?', [$session->id, (int) $includeInitialLead]));
        if (! $this->nextItem($viewer, $session)) {
            $session->update(['state' => 'completed']);
        }

        return $session;
    }

    public function payload(User $viewer, LeadWorkSession $session, bool $showPrevious = false): array
    {
        $total = $this->items($session)->count();
        $completed = $this->finished($viewer, $session)->count();
        $pending = $this->pending($viewer, $session)->count();
        $item = ($showPrevious ? $this->eligible($viewer, $session)->where('position', $session->cursor)->first() : null)
            ?? $this->nextItem($viewer, $session);
        $page = null;
        if ($item) {
            $ranked = $this->leads->ranked($this->leads->filtered($viewer, $session->filters), $viewer, $session->filters);
            $position = DB::query()->fromSub($ranked, 'visible')->where('id', $item->lead_id)->value('position');
            $page = $position ? (int) ceil($position / ($session->filters['per_page'] ?? 20)) : null;
        }
        $outside = $session->state === 'preferences' ? 0 : $this->leads->filtered($viewer, $session->filters)
            ->whereNotIn('leads.status', LeadWorkQuery::TERMINAL)
            ->where(fn ($new) => $new->where('leads.id', '>', $session->starting_lead_id)
                ->orWhere('leads.created_at', '>', $session->started_at))
            ->whereNotIn('leads.id', $this->items($session)->select('lead_id'))->count();

        return [
            'state' => $session->state === 'preferences' ? 'preferences' : ($pending ? $session->state : 'completed'),
            'revision' => $session->revision, 'filters' => $session->filters, 'preferred_sort' => $session->preferred_sort,
            'lead_id' => $item?->lead_id, 'position' => $item?->position, 'page' => $page,
            'total' => $total, 'completed' => $completed, 'remaining' => $pending,
            'unavailable' => max(0, $total - $completed - $pending), 'new_outside_queue' => $outside,
        ];
    }

    private function owned(User $viewer)
    {
        return LeadWorkSession::query()->where('organization_id', $viewer->organization_id)->where('user_id', $viewer->id);
    }

    private function items(LeadWorkSession $session): Builder
    {
        return DB::table('lead_work_session_items as items')->where('items.session_id', $session->id);
    }

    private function eligible(User $viewer, LeadWorkSession $session): Builder
    {
        return $this->items($session)->whereIn('items.lead_id', $this->leads->filtered($viewer, $session->filters)
            ->whereNotIn('leads.status', LeadWorkQuery::TERMINAL)->select('leads.id'));
    }

    private function qualifying(User $viewer, LeadWorkSession $session)
    {
        return $this->leads->events($viewer, $viewer->id)->whereColumn('lead_timeline.lead_id', 'items.lead_id')
            ->where('lead_timeline.id', '>', $session->starting_event_id)->where('lead_timeline.created_at', '>=', $session->started_at)
            ->selectRaw('1');
    }

    private function finished(User $viewer, LeadWorkSession $session): Builder
    {
        return $this->items($session)->whereExists($this->qualifying($viewer, $session));
    }

    private function pending(User $viewer, LeadWorkSession $session): Builder
    {
        return $this->eligible($viewer, $session)->whereNotExists($this->qualifying($viewer, $session));
    }

    private function nextItem(User $viewer, LeadWorkSession $session): ?object
    {
        return $this->pending($viewer, $session)->orderByRaw('CASE WHEN position >= ? THEN 0 ELSE 1 END', [$session->cursor])
            ->orderBy('position')->first();
    }
}
