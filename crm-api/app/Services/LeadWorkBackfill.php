<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadTimeline;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LeadWorkBackfill
{
    /** Classify known history without using assignment or current status as evidence. */
    public function run(int $organizationId): array
    {
        $classified = 0;
        $timeline = DB::table('lead_timeline as event')
            ->join('users as actor', 'actor.id', '=', 'event.user_id')
            ->whereColumn('actor.organization_id', 'event.organization_id')
            ->where('event.organization_id', $organizationId)
            ->whereNull('event.work_type')
            ->whereIn('event.action', ['status_changed', 'deal_created', 'activity_scheduled', 'followup_created']);
        $timeline->select('event.*')->chunkById(500, function ($rows) use (&$classified) {
            foreach ($rows as $row) {
                $meta = json_decode($row->meta ?? '{}', true) ?: [];
                $work = LeadWorkAttendance::classification($row->action, $meta);
                if (! $work) {
                    continue;
                }
                if (isset($work['work_source_key']) && DB::table('lead_timeline')->where('work_source_key', $work['work_source_key'])->exists()) {
                    continue;
                }
                if (($work['work_reference_type'] ?? null) === 'activity' && $this->duplicatesSchedule($row, $meta, $work)) {
                    continue;
                }
                $classified += DB::table('lead_timeline')->where('id', $row->id)->whereNull('work_type')->update($work);
            }
        }, 'event.id', 'id');

        $reconstructed = $this->fromSource(
            $this->source('notes', $organizationId, 'notable_id')->whereIn('source.notable_type', ['lead', Lead::class])
                ->whereRaw("TRIM(source.content) <> ''"),
            'conversation_note', 'note', 'note_added', 'Conversation note added',
        );
        $reconstructed += $this->fromSource(
            $this->source('proposals', $organizationId, 'lead_id'), 'proposal_created', 'proposal', 'updated', 'Proposal created',
        );
        $reconstructed += $this->fromSource(
            $this->source('billing_documents', $organizationId, 'lead_id')->where('source.document_type', 'proforma')
                ->whereExists(fn (Builder $audit) => $audit->selectRaw('1')->from('billing_audit_logs as audit')
                    ->whereColumn('audit.organization_id', 'source.organization_id')
                    ->whereColumn('audit.auditable_id', 'source.id')
                    ->whereColumn('audit.actor_id', 'source.created_by')
                    ->where('audit.auditable_type', 'App\\Models\\BillingDocument')
                    ->where('audit.event', 'document.created')),
            'proforma_created', 'billing_document', 'updated', 'Proforma invoice created',
        );

        return ['classified' => $classified, 'reconstructed' => $reconstructed];
    }

    private function duplicatesSchedule(object $row, array $meta, array $work): bool
    {
        $last = DB::table('lead_timeline')->where('organization_id', $row->organization_id)
            ->where('lead_id', $row->lead_id)->where('work_reference_type', 'activity')
            ->where('work_reference_id', $work['work_reference_id'])
            ->whereIn('work_type', ['followup_scheduled', 'followup_rescheduled', 'meeting_recorded'])
            ->where('id', '<', $row->id)->orderByDesc('id')->first(['meta']);
        $previous = json_decode($last->meta ?? '{}', true) ?: [];

        return isset($meta['due_at'], $previous['due_at']) && $meta['due_at'] === $previous['due_at']
            && ($meta['remark'] ?? null) === ($previous['remark'] ?? null);
    }

    private function source(string $table, int $organizationId, string $leadColumn): Builder
    {
        return DB::table($table.' as source')
            ->join('leads as lead', 'lead.id', '=', 'source.'.$leadColumn)
            ->join('users as actor', 'actor.id', '=', 'source.created_by')
            ->whereColumn('lead.organization_id', 'source.organization_id')
            ->whereColumn('actor.organization_id', 'source.organization_id')
            ->where('source.organization_id', $organizationId)
            ->whereNotNull('source.created_at')
            ->select('source.id', 'source.created_by', 'source.organization_id', 'source.created_at', 'lead.id as lead_id');
    }

    private function fromSource(Builder $source, string $type, string $reference, string $action, string $description): int
    {
        $inserted = 0;
        $source->chunkById(500, function ($rows) use ($type, $reference, $action, $description, &$inserted) {
            $events = $rows->map(fn ($row) => [
                'lead_id' => $row->lead_id, 'organization_id' => $row->organization_id, 'user_id' => $row->created_by,
                'action' => $action, 'description' => $description,
                'meta' => json_encode(['reference_type' => $reference, 'reference_id' => $row->id, 'backfilled' => true]),
                'work_type' => $type, 'work_reference_type' => $reference, 'work_reference_id' => $row->id,
                'work_source_key' => "$type:$reference:$row->id", 'created_at' => $row->created_at, 'updated_at' => $row->created_at,
            ])->all();
            $inserted += LeadTimeline::query()->insertOrIgnore($events);
        }, 'source.id', 'id');

        return $inserted;
    }
}
