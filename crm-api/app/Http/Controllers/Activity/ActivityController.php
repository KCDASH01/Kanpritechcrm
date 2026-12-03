<?php

namespace App\Http\Controllers\Activity;

use App\Http\Controllers\Controller;
use App\Http\Requests\Activity\ActivityRequest;
use App\Http\Resources\ActivityResource;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Notification;
use App\Services\LeadWorkAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\LeadFollowUp;

class ActivityController extends Controller
{
    private const MORPH_MAP = [
        'lead' => \App\Models\Lead::class,
        'deal' => \App\Models\Deal::class,
    ];

    private function orgId(Request $request): int
    {
        return $request->user()->organization_id;
    }

    // ── GET /api/activities ───────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $query = Activity::where('organization_id', $this->orgId($request))
                         ->with(['assignedTo', 'createdBy']);
        if ($request->user()->isEmployee()) {
            $visible = Lead::where('organization_id', $this->orgId($request))
                ->where('assigned_to', $request->user()->id)->select('id');
            $query->where(fn ($scope) => $scope->whereNull('subject_type')
                ->orWhereNull('subject_id')->orWhere('subject_id', 0)
                ->orWhereNotIn('subject_type', LeadFollowUp::SUBJECTS)
                ->orWhereNotIn('type', LeadFollowUp::TYPES)->orWhereNull('due_at')
                ->orWhereIn('subject_id', $visible));
        }

        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        if ($request->boolean('overdue')) {
            $query->where('is_done', false)
                  ->whereNotNull('due_at');
            app(LeadFollowUp::class)->filter($query->getQuery(), $request->user(), 'overdue');
        }

        if ($request->has('is_done')) {
            $query->where('is_done', $request->boolean('is_done'));
        }

        if ($subjectType = $request->input('subject_type')) {
            $morphClass = self::MORPH_MAP[$subjectType] ?? null;
            if ($morphClass) {
                $query->whereIn('subject_type', [$subjectType, $morphClass]);
            }
        }

        if ($subjectId = $request->input('subject_id')) {
            $query->where('subject_id', $subjectId);
        }

        if ($assignedTo = $request->input('assigned_to')) {
            $query->where('assigned_to', $assignedTo);
        }

        $dates = $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date']]);
        if (!empty($dates['date_from']) || !empty($dates['date_to'])) {
            app(LeadFollowUp::class)->betweenDays($query->getQuery(), $request->user(), $dates['date_from'] ?? null, $dates['date_to'] ?? null);
        }

        $query->orderBy(
            $request->input('sort_by', 'due_at'),
            $request->input('sort_dir', 'asc') === 'asc' ? 'asc' : 'desc'
        );

        $activities = $query->paginate($request->input('per_page', 20));

        return response()->json([
            'data' => ActivityResource::collection($activities),
            'meta' => [
                'total'        => $activities->total(),
                'per_page'     => $activities->perPage(),
                'current_page' => $activities->currentPage(),
                'last_page'    => $activities->lastPage(),
            ],
        ]);
    }

    // ── POST /api/activities ──────────────────────────────────────────────────

    public function store(ActivityRequest $request, LeadWorkAttendance $attendance): JsonResponse
    {
        $validated    = $request->validated();
        $morphClass   = isset($validated['subject_type'])
            ? (self::MORPH_MAP[$validated['subject_type']] ?? null)
            : null;

        $attributes = [
            'organization_id' => $this->orgId($request),
            'created_by'      => $request->user()->id,
            'assigned_to'     => $validated['assigned_to'] ?? $request->user()->id,
            'subject_type'    => $morphClass,
            'subject_id'      => $validated['subject_id'] ?? null,
            'type'            => $validated['type'],
            'title'           => $validated['title'],
            'description'     => $validated['description'] ?? null,
            'due_at'          => $validated['due_at'] ?? null,
            'priority'        => $validated['priority'] ?? 'medium',
            'is_done'         => false,
        ];
        $lead = $attendance->leadFor($request->user(), $morphClass, $attributes['subject_id']);
        if (isset($validated['due_date'])) {
            $attributes['due_date'] = $validated['due_date'];
        }
        if (($lead && $attributes['due_at']) || isset($attributes['due_date'])) {
            $attributes = app(LeadFollowUp::class)->schedule($attributes, $request->user());
        }
        $created = true;
        $activity = $lead ? $attendance->write(
            $request, $lead, 'activity',
            function ($event) use ($lead, &$created) {
                $created = false;

                return Activity::query()->where('organization_id', $lead->organization_id)->findOrFail($event->work_reference_id);
            },
            function (Lead $locked, ?string $key) use ($attendance, $request, $attributes) {
                $activity = Activity::create($attributes);
                $event = match ($activity->type) {
                    'task' => $activity->due_at ? 'followup_scheduled' : null,
                    'meeting' => 'meeting_recorded',
                    'call' => $activity->due_at ? 'followup_scheduled' : (trim($activity->description ?? '') !== '' ? 'call_outcome' : null),
                    'note' => trim($activity->description ?? '') !== '' ? 'conversation_note' : null,
                    default => null,
                };
                if ($event) {
                    $attendance->record($locked, $request->user(), $event, $activity->title, 'activity', $activity->id, $key);
                }

                return $activity;
            },
        ) : Activity::create($attributes);

        // Notify assignee if different from creator
        $assigneeId = $activity->assigned_to;
        if ($created && $assigneeId && $assigneeId !== $request->user()->id) {
            Notification::notify(
                $this->orgId($request),
                $assigneeId,
                'activity_assigned',
                'New Activity Assigned',
                "{$request->user()->name} assigned \"{$activity->title}\" to you",
                ['activity_id' => $activity->id],
                '/activities'
            );
        }

        return response()->json([
            'data'    => new ActivityResource($activity->load(['assignedTo', 'createdBy'])),
            'message' => 'Activity created successfully.',
        ], 201);
    }

    // ── GET /api/activities/{activity} ────────────────────────────────────────

    public function show(Request $request, Activity $activity): JsonResponse
    {
        $this->authorizeOrg($request, $activity);

        return response()->json([
            'data' => new ActivityResource($activity->load(['assignedTo', 'createdBy'])),
        ]);
    }

    // ── PUT /api/activities/{activity} ────────────────────────────────────────

    public function update(ActivityRequest $request, Activity $activity, LeadWorkAttendance $attendance): JsonResponse
    {
        $this->authorizeOrg($request, $activity);

        $validated  = $request->validated();
        $attendance->leadFor($request->user(), $activity->subject_type, $activity->subject_id);
        $morphClass = array_key_exists('subject_type', $validated)
            ? (self::MORPH_MAP[$validated['subject_type']] ?? null)
            : $activity->subject_type;

        $attendance->leadFor($request->user(), $activity->subject_type, $activity->subject_id);
        $attributes = array_merge($validated, ['subject_type' => $morphClass]);
        $subjectId = array_key_exists('subject_id', $validated) ? $validated['subject_id'] : $activity->subject_id;
        $lead = $attendance->leadFor($request->user(), $morphClass, $subjectId);
        if ($lead || isset($attributes['due_date']) || ($activity->due_date && array_key_exists('due_at', $attributes))) {
            $attributes = app(LeadFollowUp::class)->schedule($attributes, $request->user());
        }
        if ($lead) {
            $attendance->write($request, $lead, 'activity-update', fn () => null, function (Lead $locked, ?string $key) use ($request, $attendance, $activity, $attributes) {
                $current = Activity::query()->lockForUpdate()->findOrFail($activity->id);
                $current->fill($attributes);
                $workType = match ($current->type) {
                    'task' => $current->due_at && ! $current->is_done && $current->isDirty('due_at') ? 'followup_rescheduled' : null,
                    'meeting' => $current->isDirty(['due_at', 'description']) ? 'meeting_recorded' : null,
                    'call' => $current->due_at
                        ? (! $current->is_done && $current->isDirty('due_at') ? 'followup_rescheduled' : null)
                        : (trim($current->description ?? '') !== '' && $current->isDirty('description') ? 'call_outcome' : null),
                    default => null,
                };
                $current->save();
                if ($workType) {
                    $attendance->record($locked, $request->user(), $workType, $current->title, 'activity', $current->id, $key, singleEvent: false);
                }
            });
        } else {
            $activity->update($attributes);
        }

        return response()->json([
            'data'    => new ActivityResource($activity->fresh(['assignedTo', 'createdBy'])),
            'message' => 'Activity updated successfully.',
        ]);
    }

    // ── DELETE /api/activities/{activity} ─────────────────────────────────────

    public function destroy(Request $request, Activity $activity): JsonResponse
    {
        $this->authorizeOrg($request, $activity);

        $activity->delete();

        return response()->json(['message' => 'Activity deleted successfully.']);
    }

    // ── PATCH /api/activities/{activity}/done ─────────────────────────────────

    public function markDone(Request $request, Activity $activity, LeadWorkAttendance $attendance): JsonResponse
    {
        $this->authorizeOrg($request, $activity);

        $lead = $attendance->leadFor($request->user(), $activity->subject_type, $activity->subject_id);
        if ($lead) {
            $attendance->write($request, $lead, 'activity-done-'.$activity->id, fn () => null, function (Lead $locked, ?string $key) use ($request, $attendance, $activity) {
                $current = Activity::query()->lockForUpdate()->findOrFail($activity->id);
                if ($current->is_done) {
                    return;
                }
                $current->update(['is_done' => true, 'completed_at' => now()]);
                if (in_array($current->type, ['task', 'call'], true) && $current->due_at) {
                    $attendance->record($locked, $request->user(), 'followup_completed', 'Follow-up completed', 'activity', $current->id, $key);
                }
            });
        } elseif (! $activity->is_done) {
            $activity->update(['is_done' => true, 'completed_at' => now()]);
        }

        return response()->json([
            'data'    => new ActivityResource($activity->fresh(['assignedTo'])),
            'message' => 'Activity marked as done.',
        ]);
    }

    private function authorizeOrg(Request $request, Activity $activity): void
    {
        if ($activity->organization_id !== $this->orgId($request)) {
            abort(404);
        }
        if ($request->user()->isEmployee() && $activity->due_at && in_array($activity->type, LeadFollowUp::TYPES, true)) {
            app(LeadWorkAttendance::class)->leadFor($request->user(), $activity->subject_type, $activity->subject_id);
        }
    }
}
