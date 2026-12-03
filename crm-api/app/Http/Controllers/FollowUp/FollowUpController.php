<?php

namespace App\Http\Controllers\FollowUp;

use App\Http\Controllers\Controller;
use App\Http\Resources\FollowUpResource;
use App\Models\Activity;
use App\Models\Lead;
use App\Services\LeadFollowUp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FollowUpController extends Controller
{
    public function index(Request $request, LeadFollowUp $followUp): JsonResponse
    {
        $orgId     = $request->user()->organization_id;
        $user      = $request->user();
        $isManager = $user->isAdmin() || $user->isOwner();

        $query = Lead::where('organization_id', $orgId)
            ->where('status', 'followup')
            ->with(['assignedTo']);

        if (! $isManager) {
            $query->where('assigned_to', $user->id);
        } elseif ($request->boolean('unassigned')) {
            $query->whereNull('assigned_to');
        } elseif ($assignedTo = $request->input('assigned_to')) {
            $query->where('assigned_to', $assignedTo);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('company', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $this->applyFollowUpActivityExists($query, $request, function ($q) use ($status, $user, $followUp) {
                match ($status) {
                    'done'    => $q->where('activities.is_done', true),
                    'overdue' => $followUp->filter($q->where('activities.is_done', false), $user, 'overdue'),
                    'pending' => $q->where('activities.is_done', false)
                        ->where(fn ($window) => $followUp->filter($window, $user, 'today')
                            ->orWhere(fn ($future) => $followUp->filter($future, $user, 'upcoming'))),
                    default   => null,
                };
            });
        }

        if ($due = $request->input('due')) {
            $this->applyFollowUpActivityExists($query, $request, function ($q) use ($due, $user, $followUp) {
                match ($due) {
                    'today', 'overdue' => $followUp->filter($q->where('activities.is_done', false), $user, $due),
                    // Pending items due within 30 minutes — used by My Schedule to
                    // surface a lead 5 minutes before due_at on the client.
                    'soon' => $q->where('activities.is_done', false)->whereNull('activities.due_date')
                        ->whereBetween('activities.due_at', [now()->subMinute(), now()->addMinutes(30)]),
                    default => null,
                };
            });
        }

        $query->select('leads.*')->selectSub($this->preferredTask($request), 'follow_up_activity_id')->orderByDesc('updated_at');

        $leads = $query->paginate($request->input('per_page', 20));

        $activities = Activity::hydrate($followUp->scheduled($user)->where('type', 'task')
            ->whereIn('id', $leads->pluck('follow_up_activity_id')->filter())->get()->all())->keyBy('id');

        $leads->getCollection()->transform(function (Lead $lead) use ($activities) {
            $lead->setRelation('followUpActivity', $activities->get($lead->follow_up_activity_id));

            return $lead;
        });

        return response()->json([
            'data' => FollowUpResource::collection($leads),
            'meta' => [
                'total'        => $leads->total(),
                'per_page'     => $leads->perPage(),
                'current_page' => $leads->currentPage(),
                'last_page'    => $leads->lastPage(),
            ],
        ]);
    }

    private function applyFollowUpActivityExists(Builder $query, Request $request, callable $constraints): void
    {
        $sub = app(LeadFollowUp::class)->scheduled($request->user())
            ->where('activities.id', '=', $this->preferredTask($request))->selectRaw('1');
        $constraints($sub);
        $query->whereExists($sub);
    }

    private function preferredTask(Request $request): \Illuminate\Database\Query\Builder
    {
        return app(LeadFollowUp::class)->scheduled($request->user())->where('type', 'task')
            ->whereColumn('activities.subject_id', 'leads.id')->orderBy('activities.is_done')
            ->orderByRaw('CASE WHEN activities.is_done = 0 THEN activities.due_at END')
            ->orderByRaw('CASE WHEN activities.is_done = 0 THEN activities.id END')
            ->orderByDesc('activities.updated_at')->orderByDesc('activities.id')->limit(1)->select('activities.id');
    }
}
