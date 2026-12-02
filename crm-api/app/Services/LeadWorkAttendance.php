<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadTimeline;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadWorkAttendance
{
    public const WORK_STATUSES = [
        'contacted', 'ringing', 'important', 'followup', 'meeting',
        Lead::FUTURE_LEAD, 'not_interested', 'lost',
    ];

    public function leadFor(User $actor, ?string $type, ?int $id): ?Lead
    {
        if (! in_array($type, ['lead', Lead::class], true) || ! $id) {
            return null;
        }

        return Lead::query()->where('organization_id', $actor->organization_id)
            ->when($actor->isEmployee(), fn ($query) => $query->where('assigned_to', $actor->id))
            ->findOrFail($id);
    }

    /** Serialize a request against lead changes, and replay its original source if retried. */
    public function write(Request $request, Lead $lead, string $operation, callable $replay, callable $write): mixed
    {
        $actor = $request->user();
        $key = $this->operationKey($request, $lead, $operation);

        $sessionFilters = $request->input('work_view');
        if ($sessionFilters !== null) {
            $request->validate(['work_view' => ['array']]);
            $sessionFilters = Validator::make($sessionFilters, app(LeadWorkQuery::class)->filterRules())->validate();
        } elseif ($actor->isEmployee()) {
            $sessionFilters = ['per_page' => 20];
        }
        return DB::transaction(function () use ($lead, $actor, $key, $replay, $write, $sessionFilters) {
            $sessions = app(LeadWorkSessions::class);
            // Save & Next locks the same actor before locking the lead.
            $sessions->lockActor($actor);
            $session = $sessionFilters !== null ? $sessions->current($actor) : null;
            $initialize = $sessionFilters !== null && (! $session || $session->state === 'preferences');
            $locked = Lead::query()->where('organization_id', $actor->organization_id)
                ->when($actor->isEmployee(), fn ($query) => $query->where('assigned_to', $actor->id))
                ->lockForUpdate()->findOrFail($lead->id);
            $previous = $key ? LeadTimeline::query()->where('work_operation_key', $key)->first() : null;

            if ($previous) {
                return $replay($previous);
            }
            $recent = $initialize ? LeadTimeline::query()->where('lead_id', $locked->id)
                ->where('organization_id', $locked->organization_id)->where('user_id', $actor->id)->whereNotNull('work_type') : null;
            $before = $recent ? (clone $recent)->max('id') : null;
            $inView = $initialize && app(LeadWorkQuery::class)->filtered($actor, $sessionFilters)
                ->whereKey($locked->id)->whereNotIn('leads.status', LeadWorkQuery::TERMINAL)->exists();
            $result = $write($locked, $key);
            if ($recent && ($event = $recent->where('id', '>', $before ?? 0)->orderBy('id')->first())) {
                $sessions->initializeFromWork($actor, $session, $sessionFilters, $event, $inView);
            }

            return $result;
        }, 3);
    }

    public function operationKey(Request $request, Lead $lead, string $operation): ?string
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return null;
        }
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['idempotency_key' => 'Use a UUID for the lead work operation.']);
        }

        return hash('sha256', implode(':', [$lead->organization_id, $lead->id, $request->user()->id, $operation, $key]));
    }

    public function record(
        Lead $lead, User $actor, string $type, string $description,
        string $referenceType, int $referenceId, ?string $operationKey = null, bool $singleEvent = true,
    ): LeadTimeline {
        if ($singleEvent) {
            $sourceKey = "$type:$referenceType:$referenceId";
            $existing = LeadTimeline::query()->where('work_source_key', $sourceKey)->first();
            if ($existing) {
                return $existing;
            }
        }

        return LeadTimeline::log($lead, match ($type) {
            'conversation_note' => 'note_added',
            'whatsapp_confirmed' => 'whatsapp',
            'followup_scheduled', 'followup_rescheduled', 'meeting_recorded' => 'activity_scheduled',
            default => 'updated',
        }, $description, $actor->id, ['reference_type' => $referenceType, 'reference_id' => $referenceId], [
            'work_type' => $type,
            'work_reference_type' => $referenceType,
            'work_reference_id' => $referenceId,
            'work_source_key' => $sourceKey ?? null,
            'work_operation_key' => $operationKey,
        ]);
    }

    public static function classification(string $action, array $meta): array
    {
        if ($action === 'status_changed') {
            $from = $meta['status']['from'] ?? $meta['from'] ?? null;
            $to = $meta['status']['to'] ?? $meta['to'] ?? null;

            return is_string($from) && $from !== $to && in_array($to, self::WORK_STATUSES, true)
                ? ['work_type' => 'status_changed', 'work_from_status' => $from, 'work_to_status' => $to]
                : [];
        }
        if ($action === 'deal_created' && ! empty($meta['deal_id'])) {
            return [
                'work_type' => 'converted', 'work_to_status' => 'converted',
                'work_from_status' => $meta['previous_status'] ?? null,
                'work_reference_type' => 'deal', 'work_reference_id' => $meta['deal_id'],
                'work_source_key' => 'converted:deal:'.$meta['deal_id'],
            ];
        }
        if (in_array($action, ['activity_scheduled', 'followup_created'], true) && ! empty($meta['activity_id'])) {
            $type = match ($meta['type'] ?? null) {
                'meeting' => 'meeting_recorded',
                'task' => empty($meta['rescheduled']) ? 'followup_scheduled' : 'followup_rescheduled',
                default => null,
            };
            if ($type) {
                return ['work_type' => $type, 'work_reference_type' => 'activity', 'work_reference_id' => $meta['activity_id']];
            }
        }

        return [];
    }
}
