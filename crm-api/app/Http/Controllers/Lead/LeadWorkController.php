<?php

namespace App\Http\Controllers\Lead;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lead\LeadRequest;
use App\Http\Resources\LeadResource;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Note;
use App\Services\LeadWorkAttendance;
use App\Services\LeadFollowUp;
use App\Services\LeadWorkQuery;
use App\Services\LeadWorkReport;
use App\Services\LeadWorkSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadWorkController extends Controller
{
    public function report(Request $request, LeadWorkReport $report): JsonResponse
    {
        return response()->json(['data' => $report->build($request->user(), $this->reportFilters($request))]);
    }

    public function export(Request $request, LeadWorkReport $report): StreamedResponse
    {
        $data = $report->build($request->user(), $this->reportFilters($request));
        $statuses = [...LeadWorkAttendance::WORK_STATUSES, 'converted'];

        return response()->streamDownload(function () use ($data, $statuses) {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['From', 'To', 'Metric', 'Value'], escape: '');
            foreach ($data['metrics'] as $key => $value) {
                fputcsv($stream, [$data['from'], $data['to'], $key, $value], escape: '');
            }
            fputcsv($stream, [], escape: '');
            fputcsv($stream, ['Employee', 'Unique leads', 'Activities', ...$statuses], escape: '');
            foreach ($data['employees'] as $row) {
                $name = preg_match('/^\s*[=+\-@]|^[\r\n\t]/u', $row['name']) ? "'".$row['name'] : $row['name'];
                fputcsv($stream, [$name, $row['unique_leads'], $row['activities'],
                    ...array_map(fn ($status) => ((array) $row['outcomes'])[$status] ?? 0, $statuses)], escape: '');
            }
            fclose($stream);
        }, 'lead-activity-'.$data['from'].'-'.$data['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function reportFilters(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', 'in:today,yesterday,this_week,last_week,this_month,last_month,custom'],
            'date_from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'market_type' => ['nullable', 'in:DOMESTIC,INTERNATIONAL'],
        ]);
    }

    public function detail(Request $request, Lead $lead, LeadWorkAttendance $attendance, LeadWorkQuery $query, LeadFollowUp $followUp): JsonResponse
    {
        $viewer = $request->user();
        $lead = $attendance->leadFor($viewer, 'lead', $lead->id);
        $notes = Note::query()->where('organization_id', $viewer->organization_id)
            ->whereIn('notable_type', ['lead', Lead::class])->where('notable_id', $lead->id)->latest()->limit(20)
            ->get(['id', 'content', 'created_at']);
        $due = Activity::hydrate($followUp->next($followUp->pending($viewer)->where('subject_id', $lead->id))->get()->all())->first();
        $last = $query->events($viewer, $viewer->id)->where('lead_id', $lead->id)->latest()->orderByDesc('id')->first();

        return response()->json(['data' => [
            'lead' => new LeadResource($lead), 'notes' => $notes,
            'followup' => $due ? $followUp->payload($due, $viewer) + ['title' => $due->title] : null,
            'last_attended_at' => $last?->created_at?->toIso8601String(), 'timezone' => $query->today($viewer)->timezoneName,
        ]]);
    }

    public function saveAndNext(LeadRequest $request, Lead $lead, LeadController $controller, LeadWorkSessions $sessions, LeadWorkAttendance $attendance): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'command_id' => ['required', 'uuid'],
            'conversation_note' => ['nullable', 'string', 'max:5000'],
        ]);
        $actor = $request->user();
        $result = $sessions->saveAndAdvance($actor, $lead, $data, function (Lead $locked) use ($request, $actor, $controller, $attendance, $data) {
            $response = $controller->update($request, $locked, $attendance);
            abort_if($response->getStatusCode() >= 400, $response->getStatusCode(), $response->getData(true)['message'] ?? 'The lead could not be updated.');
            if (($content = trim($data['conversation_note'] ?? '')) !== '') {
                $note = Note::create([
                    'organization_id' => $locked->organization_id, 'created_by' => $actor->id,
                    'notable_type' => Lead::class, 'notable_id' => $locked->id, 'content' => $content,
                ]);
                $attendance->record($locked, $actor, 'conversation_note', 'Conversation note added', 'note', $note->id);
            }
        });

        return response()->json(['data' => $result]);
    }

    public function session(Request $request, LeadWorkSessions $sessions): JsonResponse
    {
        $user = $request->user();
        $session = $sessions->current($user);

        return response()->json(['data' => $session ? $sessions->payload($user, $session) : null]);
    }

    public function changeSession(Request $request, LeadWorkSessions $sessions, LeadWorkQuery $leads): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:start,resume,pause,reset,previous,skip,advance,sort'],
            'revision' => ['nullable', 'integer', 'min:1'],
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'command_id' => ['required_unless:action,sort', 'uuid'],
            'filters' => ['nullable', 'array'],
            'sort' => ['nullable', 'in:'.implode(',', LeadWorkQuery::SORTS)],
            'confirmed' => ['exclude_unless:action,reset', 'required', 'accepted'],
        ]);
        if (isset($data['filters'])) {
            $data['filters'] = Validator::make($data['filters'], $leads->filterRules())->validate();
        }

        return response()->json(['data' => $sessions->mutate($request->user(), $data)]);
    }

    public function summary(Request $request, LeadWorkQuery $leads, LeadFollowUp $followUp): JsonResponse
    {
        $viewer = $request->user();
        $filters = $request->validate($leads->filterRules());
        unset($filters['work_activity'], $filters['activity_from'], $filters['activity_to']);
        $counts = [];
        foreach (LeadWorkQuery::CARDS as $filter) {
            $counts[$filter] = $leads->filtered($viewer, $filters + ['work_activity' => $filter])->count();
        }
        $last = $leads->events($viewer, $viewer->id)
            ->whereIn('lead_id', $leads->filtered($viewer, [])->select('leads.id'))
            ->with('lead:id,first_name,last_name')->latest('created_at')->orderByDesc('id')->first();
        $transition = $followUp->pending($viewer)->whereNull('activities.due_date')->where('activities.due_at', '>=', now())
            ->whereIn('activities.subject_id', $leads->filtered($viewer, $filters)->select('leads.id'))->min('activities.due_at');

        return response()->json(['data' => [
            'counts' => $counts, 'timezone' => $leads->today($viewer)->timezoneName,
            'next_follow_up_transition_at' => $transition ? \Illuminate\Support\Carbon::parse($transition, config('app.timezone'))->toIso8601String() : null,
            'last_attended' => $last?->lead ? [
                'lead_id' => $last->lead_id, 'lead_name' => $last->lead->full_name,
                'at' => $last->created_at->toIso8601String(), 'type' => $last->work_type,
                'description' => $last->description, 'status' => $last->work_to_status,
            ] : null,
        ]]);
    }

    public function confirmWhatsApp(Request $request, Lead $lead, LeadWorkAttendance $attendance): JsonResponse
    {
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'message' => ['nullable', 'string', 'max:5000']]);
        abort_unless($request->hasHeader('Idempotency-Key'), 422, 'An idempotency key is required.');
        $event = $attendance->write(
            $request, $lead, 'whatsapp',
            fn ($event) => $event,
            function (Lead $locked, string $key) use ($request, $attendance, $data) {
                $actor = $request->user();
                $activity = Activity::create([
                    'organization_id' => $locked->organization_id,
                    'created_by' => $actor->id,
                    'assigned_to' => $locked->assigned_to ?? $actor->id,
                    'subject_type' => Lead::class,
                    'subject_id' => $locked->id,
                    'type' => 'whatsapp',
                    'title' => 'WhatsApp communication confirmed',
                    'description' => $data['message'] ?? null,
                    'is_done' => true,
                    'completed_at' => now(),
                    'priority' => 'low',
                ]);

                return $attendance->record($locked, $actor, 'whatsapp_confirmed', $activity->title, 'activity', $activity->id, $key);
            },
        );

        return response()->json(['data' => ['id' => $event->id]]);
    }
}
