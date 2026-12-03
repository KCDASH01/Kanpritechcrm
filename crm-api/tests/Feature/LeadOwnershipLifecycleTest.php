<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeadOwnershipLifecycleTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', function ($value, ...$choices) {
            $position = array_search($value, $choices, true);

            return $position === false ? 0 : $position + 1;
        });

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('timezone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->unsignedBigInteger('tokenable_id');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('plan');
            $table->string('subscription_source')->default('internal');
            $table->string('billing_cycle')->nullable();
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->dateTime('access_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('status')->default('active');
            $table->unsignedInteger('extra_members_purchased')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('department_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('user_id');
            $table->string('position')->nullable();
            $table->timestamps();
        });
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->date('lead_date')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('stage_id')->nullable();
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('company')->nullable();
            $table->string('job_title')->nullable();
            $table->string('website')->nullable();
            $table->string('status')->default('new');
            $table->string('source')->default('manual');
            $table->string('types')->nullable();
            $table->string('industry')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedTinyInteger('score')->default(0);
            $table->json('custom_fields')->nullable();
            $table->string('external_lead_id')->nullable();
            $table->string('lost_reason')->nullable();
            $table->string('client_type')->nullable();
            $table->string('business_type')->nullable();
            $table->string('market_type')->nullable();
            $table->decimal('expected_value', 15, 2)->nullable();
            $table->string('currency', 3)->default('INR');
            $table->string('recurring_frequency')->nullable();
            $table->decimal('recurring_amount', 15, 2)->nullable();
            $table->date('recurring_start_date')->nullable();
            $table->string('recurring_end_type')->nullable();
            $table->date('recurring_end_date')->nullable();
            $table->date('next_billing_date')->nullable();
            $table->unsignedInteger('billing_cycles')->nullable();
            $table->decimal('contract_value', 15, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('lead_timeline', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('description', 500);
            $table->json('meta')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_02_000001_add_lead_work_to_timeline.php'))->up();
        (require database_path('migrations/2026_12_02_000002_create_lead_work_sessions.php'))->up();
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('type')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->date('due_date')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->boolean('is_done')->default(false);
            $table->string('priority')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->string('title');
            $table->text('message');
            $table->json('data')->nullable();
            $table->string('link')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->string('status')->nullable();
            $table->timestamps();
        });

        $this->organization = Organization::create(['name' => 'Ownership Org', 'slug' => 'ownership-org', 'is_active' => true]);
        $this->owner = $this->user('Owner', 'owner@example.com', 'owner');
        $this->employee = $this->user('Employee One', 'employee1@example.com');
        Subscription::create([
            'organization_id' => $this->organization->id, 'user_id' => $this->owner->id,
            'plan' => 'enterprise', 'status' => 'active', 'is_active' => true,
        ]);
        Sanctum::actingAs($this->owner);
    }

    public function test_lead_work_qualifies_only_meaningful_persisted_employee_activity(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        Sanctum::actingAs($this->employee);
        $url = '/api/leads/'.$lead->id;
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->getJson($url.'/timeline')->assertOk();
        $this->putJson($url, ['first_name' => 'Edited'])->assertOk();
        $this->putJson($url, ['status' => 'contacted'], $headers)->assertOk();
        $this->putJson($url, ['status' => 'contacted'], $headers)->assertOk();
        $this->putJson($url, ['status' => 'contacted'])->assertOk();
        $this->putJson($url, ['status' => Lead::FUTURE_LEAD])->assertOk();

        $events = DB::table('lead_timeline')->where('lead_id', $lead->id)->whereNotNull('work_type');
        $this->assertSame(2, (clone $events)->count());
        $this->assertSame(1, (clone $events)->distinct()->count('lead_id'));
        $this->assertSame([$this->employee->id], (clone $events)->distinct()->pluck('user_id')->all());
    }

    public function test_an_ordinary_status_change_initializes_work_and_leaves_the_saved_queue_intact(): void
    {
        $first = $this->lead($this->employee, 'DOMESTIC');
        $second = $this->lead($this->employee, 'INTERNATIONAL');
        Sanctum::actingAs($this->employee);

        $session = '/api/leads/work/session';
        $this->putJson('/api/leads/'.$first->id, ['first_name' => 'Edited'])->assertOk();
        $this->getJson($session)->assertOk()->assertJsonPath('data', null);
        $this->putJson('/api/leads/'.$first->id, ['status' => 'contacted'])->assertOk();
        $current = $this->getJson($session)->assertOk()
            ->assertJsonPath('data.lead_id', $second->id)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.completed', 1)->json('data');

        $this->putJson('/api/leads/'.$first->id, ['status' => 'important', 'work_view' => ['market_type' => 'DOMESTIC']])->assertOk();
        $this->getJson($session)->assertOk()
            ->assertJsonPath('data.revision', $current['revision'])
            ->assertJsonPath('data.lead_id', $second->id)
            ->assertJsonPath('data.completed', 1);
    }

    public function test_the_first_work_action_counts_even_when_the_lead_leaves_the_saved_filter(): void
    {
        $first = $this->lead($this->employee, 'DOMESTIC');
        $second = $this->lead($this->employee, 'DOMESTIC');
        Sanctum::actingAs($this->employee);

        $this->putJson('/api/leads/'.$first->id, [
            'status' => 'contacted', 'work_view' => ['status' => 'new', 'work_sort' => 'oldest'],
        ])->assertOk();
        $this->getJson('/api/leads/work/session')->assertOk()
            ->assertJsonPath('data.lead_id', $second->id)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.completed', 1)
            ->assertJsonPath('data.remaining', 1);
    }

    public function test_lead_work_credits_followup_completion_to_actor_only_once(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $reminder = Activity::create([
            'organization_id' => $this->organization->id, 'subject_type' => Lead::class, 'subject_id' => $lead->id,
            'type' => 'task', 'title' => 'Follow up', 'due_at' => now(), 'created_by' => $this->owner->id,
        ]);
        Sanctum::actingAs($this->employee);
        $url = '/api/activities/'.$reminder->id.'/done';
        $this->patchJson($url)->assertOk();
        $this->patchJson($url)->assertOk();
        $event = DB::table('lead_timeline')->where('work_type', 'followup_completed')->sole();
        $this->assertSame($this->employee->id, $event->user_id);
        $this->assertSame($reminder->id, $event->work_reference_id);
    }

    public function test_next_follow_up_preserves_date_only_precision_and_advances_to_the_next_pending_record(): void
    {
        $this->organization->update(['timezone' => 'Asia/Tokyo']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03T15:30:00Z'));
        $lead = $this->lead($this->employee, 'DOMESTIC', 'followup');
        $none = $this->lead($this->employee, 'DOMESTIC');
        $activity = ['subject_type' => 'lead', 'subject_id' => $lead->id, 'type' => 'task', 'title' => 'Follow up'];
        $allDay = $this->postJson('/api/activities', $activity + ['due_date' => '2026-12-04'])->assertCreated()->json('data.id');
        $midnight = $this->postJson('/api/activities', $activity + ['due_at' => '2026-12-04T00:00:00+09:00'])->assertCreated()->json('data.id');
        $later = $this->postJson('/api/activities', $activity + ['due_at' => '2026-12-05T11:00:00+09:00'])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->employee);
        $timeline = DB::table('lead_timeline')->whereNotNull('work_type')->count();
        $this->getJson('/api/leads?work_sort=followup_latest&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $lead->id)
            ->assertJsonPath('data.0.next_follow_up.id', $allDay)
            ->assertJsonPath('data.0.next_follow_up.date', '2026-12-04')
            ->assertJsonPath('data.0.next_follow_up.has_time', false)
            ->assertJsonPath('data.0.next_follow_up.status', 'due_today');
        $this->getJson('/api/leads?work_sort=followup_latest&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.id', $none->id)->assertJsonPath('data.0.next_follow_up', null);
        $this->getJson('/api/leads/work/summary')->assertOk()
            ->assertJsonPath('data.counts.followup_today', 1)->assertJsonPath('data.counts.followup_overdue', 1);
        $this->getJson('/api/follow-ups?due=today')->assertOk()->assertJsonPath('data.0.activity_id', $allDay);
        $this->getJson('/api/leads?work_activity=followup_upcoming')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/leads?work_activity=followup_none')->assertOk()->assertJsonPath('data.0.id', $none->id);
        $this->getJson('/api/activities/'.$allDay)->assertOk();
        $this->assertSame($timeline, DB::table('lead_timeline')->whereNotNull('work_type')->count());

        $this->patchJson('/api/activities/'.$allDay.'/done')->assertOk();
        $this->getJson('/api/leads?work_sort=followup_overdue_first')->assertOk()
            ->assertJsonPath('data.0.next_follow_up.id', $midnight)->assertJsonPath('data.0.next_follow_up.has_time', true)
            ->assertJsonPath('data.0.next_follow_up.at', '2026-12-04T00:00:00+09:00')
            ->assertJsonPath('data.0.next_follow_up.status', 'overdue');
        $this->deleteJson('/api/activities/'.$midnight)->assertOk();
        $this->getJson('/api/leads?work_sort=followup_earliest')->assertOk()
            ->assertJsonPath('data.0.next_follow_up.id', $later)->assertJsonPath('data.0.next_follow_up.status', 'due_tomorrow');
        $this->putJson('/api/activities/'.$later, ['type' => 'task', 'title' => 'Rescheduled', 'due_at' => '2027-01-03T10:00:00+09:00'])
            ->assertOk()->assertJsonPath('data.subject_id', $lead->id);
        $this->getJson('/api/leads?work_sort=followup_earliest')->assertOk()
            ->assertJsonPath('data.0.next_follow_up.id', $later)->assertJsonPath('data.0.next_follow_up.at', '2027-01-03T10:00:00+09:00');
        $this->patchJson('/api/activities/'.$later.'/done')->assertOk();
        $this->getJson('/api/leads?work_activity=followup_none')->assertOk()->assertJsonPath('meta.total', 2);
        $this->travelBack();
    }

    public function test_follow_up_activity_details_and_mutations_require_access_to_the_linked_lead(): void
    {
        $lead = $this->lead($this->owner, 'DOMESTIC', 'followup');
        $activity = $this->postJson('/api/activities', [
            'subject_type' => 'lead', 'subject_id' => $lead->id, 'type' => 'call', 'title' => 'Private appointment',
            'due_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $path = '/api/activities/'.$activity;
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/activities?subject_type=lead&subject_id='.$lead->id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($path)->assertNotFound();
        $this->putJson($path, ['type' => 'call', 'title' => 'Unauthorized'])->assertNotFound();
        $this->patchJson($path.'/done')->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->getJson('/api/leads?work_activity=followup_upcoming')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_employee_keeps_scheduling_and_editing_access_and_views_use_the_organization_day(): void
    {
        $this->organization->update(['timezone' => 'Asia/Tokyo']);
        $lead = $this->lead($this->employee, 'DOMESTIC', 'followup');
        Sanctum::actingAs($this->employee);

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03T14:59:59Z'));
        try {
            $payload = ['subject_type' => 'lead', 'subject_id' => $lead->id, 'type' => 'task', 'title' => 'Timed callback'];
            $id = $this->postJson('/api/activities', $payload + ['due_at' => '2026-12-04T00:00:00+09:00'])
                ->assertCreated()->json('data.id');
            $path = '/api/activities/'.$id;
            $this->getJson($path)->assertOk()->assertJsonPath('data.title', 'Timed callback');
            $this->getJson('/api/leads')->assertOk()->assertJsonPath('data.0.next_follow_up.status', 'due_tomorrow');
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03T15:00:01Z'));
            $this->getJson('/api/leads')->assertOk()->assertJsonPath('data.0.next_follow_up.status', 'overdue');
            $this->putJson($path, ['type' => 'task', 'title' => 'All-day callback', 'due_date' => '2026-12-04'])
                ->assertOk()->assertJsonPath('data.due_date', '2026-12-04');
            $this->getJson('/api/leads')->assertOk()->assertJsonPath('data.0.next_follow_up.status', 'due_today');
            $this->getJson('/api/activities?date_from=2026-12-04&date_to=2026-12-04')
                ->assertOk()->assertJsonPath('data.0.id', $id);
            $this->getJson('/api/calendar?date_from=2026-12-04&date_to=2026-12-04')
                ->assertOk()->assertJsonPath('data.0.id', $id);
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04T15:00:01Z'));
            $this->getJson('/api/leads')->assertOk()->assertJsonPath('data.0.next_follow_up.status', 'overdue');

            $this->putJson($path, ['type' => 'task', 'title' => 'Updated notes', 'due_at' => '2026-12-06T00:15:00+09:00'])
                ->assertOk()->assertJsonPath('data.due_date', null);
            $this->getJson('/api/calendar?date_from=2026-12-06&date_to=2026-12-06')
                ->assertOk()->assertJsonPath('data.0.id', $id);
            $this->patchJson($path.'/done')->assertOk()->assertJsonPath('data.is_done', true);
            $this->assertSame(1, Activity::where('subject_id', $lead->id)->count());
        } finally {
            $this->travelBack();
        }
    }

    public function test_terminal_leads_retain_visible_pending_records_outside_operational_views(): void
    {
        $statuses = ['converted', 'lost', 'not_interested'];
        foreach ($statuses as $status) {
            $lead = $this->lead($this->employee, 'DOMESTIC', $status);
            Activity::create([
                'organization_id' => $this->organization->id, 'created_by' => $this->employee->id,
                'subject_type' => Lead::class, 'subject_id' => $lead->id,
                'type' => 'call', 'title' => 'Persisted callback', 'due_at' => now()->subDay(),
            ]);
        }
        $archived = $this->lead($this->employee, 'DOMESTIC', 'followup');
        $archived->delete();
        Sanctum::actingAs($this->employee);

        foreach ($statuses as $status) {
            $this->getJson('/api/leads?status='.$status)->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.next_follow_up.status', 'overdue');
        }
        $this->getJson('/api/leads/work/summary')->assertOk()->assertJsonPath('data.counts.followup_overdue', 0);
        $this->getJson('/api/follow-ups')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_lead_work_whatsapp_requires_confirmation_and_authorized_lead(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $other = $this->lead($this->owner, 'DOMESTIC');
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        Sanctum::actingAs($this->employee);
        $path = '/api/leads/'.$lead->id.'/work/whatsapp';
        $this->postJson($path, [], $headers)->assertUnprocessable();
        $this->postJson('/api/leads/'.$other->id.'/work/whatsapp', ['confirmed' => true], $headers)->assertNotFound();
        $event = $this->postJson($path, ['confirmed' => true], $headers)->assertOk()->json('data.id');
        $this->postJson($path, ['confirmed' => true], $headers)->assertOk()->assertJsonPath('data.id', $event);
        $this->assertSame(1, DB::table('lead_timeline')->where('work_type', 'whatsapp_confirmed')->count());
        $this->assertSame(1, DB::table('activities')->where('type', 'whatsapp')->count());
    }

    public function test_lead_work_session_resumes_across_pages_and_ignores_new_leads_and_reassignment(): void
    {
        $first = $this->lead($this->employee, 'DOMESTIC');
        $second = $this->lead($this->employee, 'DOMESTIC');
        $third = $this->lead($this->employee, 'DOMESTIC');
        $this->lead($this->owner, 'DOMESTIC');
        Sanctum::actingAs($this->employee);
        $path = '/api/leads/work/session';
        $this->getJson($path)->assertOk()->assertJsonPath('data', null);
        $start = $this->postJson($path, ['action' => 'start', 'command_id' => (string) Str::uuid(),
            'filters' => ['work_sort' => 'oldest', 'per_page' => 1]])->assertOk()
            ->assertJsonPath('data.lead_id', $first->id)->assertJsonPath('data.total', 3)->json('data');
        $this->putJson('/api/leads/'.$first->id.'/work/next', ['command_id' => (string) Str::uuid(),
            'revision' => $start['revision']])->assertUnprocessable();
        $save = ['command_id' => (string) Str::uuid(), 'revision' => $start['revision'], 'status' => 'contacted'];
        $next = $this->putJson('/api/leads/'.$first->id.'/work/next', $save)->assertOk()
            ->assertJsonPath('data.lead_id', $second->id)->assertJsonPath('data.page', 2)
            ->assertJsonPath('data.completed', 1)->json('data');
        $this->putJson('/api/leads/'.$first->id.'/work/next', $save)->assertOk()->assertJsonPath('data.revision', $next['revision']);
        $this->postJson($path, ['action' => 'skip', 'command_id' => (string) Str::uuid(),
            'revision' => $start['revision'], 'lead_id' => $second->id])->assertConflict();
        $skipped = $this->postJson($path, ['action' => 'skip', 'command_id' => (string) Str::uuid(),
            'revision' => $next['revision'], 'lead_id' => $second->id])->assertOk()
            ->assertJsonPath('data.lead_id', $third->id)->assertJsonPath('data.completed', 1)->json('data');
        $this->postJson($path, ['action' => 'pause', 'command_id' => (string) Str::uuid(),
            'revision' => $skipped['revision']])->assertOk()->assertJsonPath('data.state', 'paused');
        $third->update(['assigned_to' => $this->owner->id]);
        $new = $this->lead($this->employee, 'DOMESTIC');
        $new->forceFill(['created_at' => now()->addSecond()])->save();
        $this->getJson($path)->assertOk()->assertJsonPath('data.lead_id', $second->id)
            ->assertJsonPath('data.new_outside_queue', 1)->assertJsonPath('data.unavailable', 1);
        $this->postJson($path, ['action' => 'resume', 'command_id' => (string) Str::uuid(), 'revision' => $start['revision']])
            ->assertOk()->assertJsonPath('data.lead_id', $second->id)->assertJsonPath('data.state', 'active');
        Sanctum::actingAs($this->owner);
        $this->getJson($path.'?user_id='.$this->employee->id)->assertOk()->assertJsonPath('data', null);
    }

    public function test_lead_work_counts_compose_with_existing_filters_and_work_sort(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $this->lead($this->employee, 'INTERNATIONAL');
        Sanctum::actingAs($this->employee);
        $this->putJson('/api/leads/'.$lead->id, ['status' => 'contacted'])->assertOk();
        $this->getJson('/api/leads/work/summary?market_type=DOMESTIC')
            ->assertOk()->assertJsonPath('data.counts.attended_today', 1)->assertJsonPath('data.counts.not_attended_today', 0)
            ->assertJsonPath('data.last_attended.lead_id', $lead->id);
        $this->getJson('/api/leads?include_work=1&work_activity=attended_today&work_sort=most_recently_attended&market_type=DOMESTIC')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $lead->id)
            ->assertJsonPath('data.0.work_attendance.state', 'attended');
    }

    public function test_lead_work_can_save_sort_before_starting_its_first_queue(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        Sanctum::actingAs($this->employee);
        $path = '/api/leads/work/session';
        $preferences = $this->postJson($path, ['action' => 'sort', 'sort' => 'oldest'])->assertOk()
            ->assertJsonPath('data.preferred_sort', 'oldest')->assertJsonPath('data.state', 'preferences')->json('data');
        $this->postJson($path, ['action' => 'start', 'revision' => $preferences['revision'], 'command_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.filters.work_sort', 'oldest')->assertJsonPath('data.lead_id', $lead->id);
    }

    public function test_lead_work_report_counts_events_and_unique_leads_and_protects_employee_filters(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        Sanctum::actingAs($this->employee);
        $this->putJson('/api/leads/'.$lead->id, ['status' => 'contacted'])->assertOk();
        $this->putJson('/api/leads/'.$lead->id, ['status' => Lead::FUTURE_LEAD])->assertOk();
        $url = '/api/leads/work/report';
        $this->getJson($url.'?employee_id='.$this->owner->id)->assertForbidden();
        $this->getJson($url.'?period=today&market_type=DOMESTIC')->assertOk()
            ->assertJsonPath('data.metrics.unique_attended', 1)->assertJsonPath('data.metrics.activities', 2)
            ->assertJsonPath('data.employees.0.outcomes.contacted', 1)
            ->assertJsonPath('data.employees.0.outcomes.future_lead', 1);
        Sanctum::actingAs($this->owner);
        $this->getJson($url.'?employee_id='.$this->employee->id)->assertOk()
            ->assertJsonPath('data.employees.0.id', $this->employee->id);
        $this->assertStringContainsString('Unique leads', $this->get($url.'/export')->assertOk()->streamedContent());
    }

    public function test_lead_work_report_uses_kolkata_midnight_boundary(): void
    {
        $this->organization->update(['timezone' => 'Asia/Kolkata']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-02 00:10:00', 'Asia/Kolkata'));
        try {
            $previous = $this->lead($this->employee, 'DOMESTIC');
            $current = $this->lead($this->employee, 'DOMESTIC');
            foreach ([[$previous, '2026-12-01 23:59:59'], [$current, '2026-12-02 00:00:00']] as [$lead, $at]) {
                DB::table('lead_timeline')->insert(['organization_id' => $lead->organization_id, 'lead_id' => $lead->id,
                    'user_id' => $this->employee->id, 'action' => 'status_changed', 'description' => 'Contacted',
                    'work_type' => 'status_changed', 'work_to_status' => 'contacted', 'created_at' => $at]);
            }
            Sanctum::actingAs($this->employee);
            $this->getJson('/api/leads?work_activity=attended_today')->assertOk()->assertJsonPath('data.0.id', $current->id)->assertJsonPath('meta.total', 1);
            $this->getJson('/api/leads?work_activity=attended_yesterday')->assertOk()->assertJsonPath('data.0.id', $previous->id)->assertJsonPath('meta.total', 1);
            $this->getJson('/api/leads/work/report?period=today')->assertOk()->assertJsonPath('data.metrics.first_activity', '2026-12-02T00:00:00+05:30');
        } finally {
            $this->travelBack();
        }
    }

    public function test_lead_work_large_queue_keeps_membership_and_pagination_server_side(): void
    {
        $row = ['organization_id' => $this->organization->id, 'created_by' => $this->owner->id,
            'assigned_to' => $this->employee->id, 'lead_date' => '2026-12-02', 'first_name' => 'Queue load',
            'status' => 'new', 'source' => 'manual', 'market_type' => 'DOMESTIC', 'created_at' => now()];
        for ($batch = 0; $batch < 100; $batch++) {
            DB::table('leads')->insert(array_fill(0, 100, $row));
        }
        Sanctum::actingAs($this->employee);
        $this->postJson('/api/leads/work/session', ['action' => 'start', 'command_id' => (string) Str::uuid(),
            'filters' => ['work_sort' => 'oldest', 'market_type' => 'DOMESTIC']])
            ->assertOk()->assertJsonPath('data.total', 10000)->assertJsonPath('data.position', 1)
            ->assertJsonMissingPath('data.items');
        $this->getJson('/api/leads?work_sort=oldest&market_type=DOMESTIC&page=400')
            ->assertOk()->assertJsonPath('meta.total', 10000)->assertJsonCount(20, 'data');
    }

    public function test_future_lead_can_be_saved_filtered_exported_and_changed_again(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $reminder = DB::table('activities')->insertGetId([
            'organization_id' => $this->organization->id, 'subject_type' => Lead::class,
            'subject_id' => $lead->id, 'type' => 'follow_up', 'due_at' => now()->addDay(),
        ]);
        $url = '/api/leads/'.$lead->id;
        $this->putJson($url, ['status' => Lead::FUTURE_LEAD])->assertOk()->assertJsonPath('data.status', Lead::FUTURE_LEAD);
        $this->getJson($url.'/timeline')->assertOk()->assertJsonPath('data.0.action', 'status_changed')
            ->assertJsonPath('data.0.description', 'Status changed from «new» to «Future Lead»');
        $this->getJson('/api/leads?status='.Lead::FUTURE_LEAD)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $lead->id);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => Lead::FUTURE_LEAD,
            'assigned_to' => $this->employee->id, 'market_type' => 'DOMESTIC', 'source' => 'manual']);
        $this->assertDatabaseHas('activities', ['id' => $reminder, 'is_done' => false]);
        $this->putJson($url, ['status' => 'contacted'])->assertOk()->assertJsonPath('data.status', 'contacted');
        $this->postJson('/api/leads', ['first_name' => 'Created lead', 'client_type' => 'NEW',
            'business_type' => 'ONE_TIME', 'market_type' => 'DOMESTIC', 'types' => 'others', 'notes' => 'Created for follow-up later',
            'status' => Lead::FUTURE_LEAD])->assertCreated()->assertJsonPath('data.status', Lead::FUTURE_LEAD);
        $this->getJson('/api/reports/leads?status='.Lead::FUTURE_LEAD)->assertOk()
            ->assertJsonPath('data.summary.future_lead', 1)->assertJsonPath('data.summary.won', 0)->assertJsonPath('data.summary.lost', 0);
        $report = $this->get('/api/reports/leads/export?status='.Lead::FUTURE_LEAD)->assertOk()->streamedContent();
        self::assertStringContainsString('Created lead', $report);
        self::assertStringContainsString(Lead::FUTURE_LEAD, $report);
    }

    public function test_filtered_summary_matches_employee_dataset_independent_of_pagination(): void
    {
        $this->lead($this->employee, 'DOMESTIC', 'new');
        $this->lead($this->employee, 'INTERNATIONAL', 'new');
        $this->lead($this->employee, null, 'new');
        $this->lead($this->employee, 'DOMESTIC', 'lost');
        $other = $this->user('Other', 'other@example.com');
        $this->lead($other, 'DOMESTIC', 'new');

        $this->getJson("/api/leads?assigned_to={$this->employee->id}&status=new&per_page=1")
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.summary.total', 3)
            ->assertJsonPath('meta.summary.domestic', 1)
            ->assertJsonPath('meta.summary.international', 1)
            ->assertJsonPath('meta.summary.unclassified', 1);
    }

    public function test_zero_lead_employee_has_zero_filtered_totals(): void
    {
        $emptyEmployee = $this->user('Empty Employee', 'empty@example.com');

        $this->getJson("/api/leads?assigned_to={$emptyEmployee->id}&per_page=1")
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.summary.total', 0)
            ->assertJsonPath('meta.summary.domestic', 0)
            ->assertJsonPath('meta.summary.international', 0);
    }

    public function test_employee_with_zero_leads_can_be_removed_without_affecting_other_leads(): void
    {
        $employee = $this->user('No Leads', 'no-leads-remove@example.com');
        $other = $this->user('Other Employee', 'other-employee@example.com');
        $lead = $this->lead($other, 'DOMESTIC');

        $this->actingAs($this->owner)
            ->deleteJson("/api/employees/{$employee->id}", ['lead_action' => 'unassign'])
            ->assertOk()
            ->assertJsonPath('reassigned_leads', 0);

        $this->assertSoftDeleted('users', ['id' => $employee->id]);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'assigned_to' => $other->id]);
    }

    public function test_summary_and_list_share_search_client_and_employee_filters(): void
    {
        $included = $this->lead($this->employee, 'DOMESTIC');
        $included->update(['first_name' => 'Acme Match', 'client_id' => 77]);
        $excluded = $this->lead($this->employee, 'INTERNATIONAL');
        $excluded->update(['first_name' => 'Acme Match', 'client_id' => 88]);

        $this->getJson("/api/leads?assigned_to={$this->employee->id}&client_id=77&search=Acme")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.summary.total', 1)
            ->assertJsonPath('meta.summary.domestic', 1)
            ->assertJsonPath('meta.summary.international', 0)
            ->assertJsonPath('data.0.id', $included->id);
    }

    public function test_new_unassigned_lead_uses_null_and_is_immediately_filterable(): void
    {
        $lead = $this->lead(null, null);

        self::assertNull($lead->assigned_to);
        $this->getJson('/api/leads?unassigned=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.summary.total', 1)
            ->assertJsonMissingPath('meta.summary.departments');
    }

    public function test_removing_employee_unassigns_leads_and_writes_audit_history(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');

        $this->deleteJson("/api/employees/{$this->employee->id}", ['lead_action' => 'unassign'])
            ->assertOk()->assertJsonPath('reassigned_leads', 1);

        self::assertNull($lead->fresh()->assigned_to);
        $this->getJson('/api/leads?unassigned=1')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertDatabaseHas('lead_timeline', [
            'lead_id' => $lead->id, 'action' => 'assigned', 'user_id' => $this->owner->id,
        ]);
        self::assertSoftDeleted('users', ['id' => $this->employee->id]);
    }

    public function test_removal_preview_reports_assigned_leads_and_active_follow_ups(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        Activity::create([
            'organization_id' => $this->organization->id,
            'created_by' => $this->owner->id,
            'assigned_to' => $this->employee->id,
            'subject_type' => Lead::class,
            'subject_id' => $lead->id,
            'type' => 'task',
            'title' => 'Call lead',
            'due_at' => now()->addDay(),
            'is_done' => false,
        ]);

        $this->getJson("/api/employees/{$this->employee->id}/removal-preview")
            ->assertOk()
            ->assertJsonPath('data.assigned_leads', 1)
            ->assertJsonPath('data.active_follow_ups', 1);
    }

    public function test_employee_removal_can_transfer_leads_to_active_same_org_member(): void
    {
        $target = $this->user('Target', 'target@example.com');
        $lead = $this->lead($this->employee, 'INTERNATIONAL');

        $this->deleteJson("/api/employees/{$this->employee->id}", [
            'lead_action' => 'transfer', 'transfer_to' => $target->id,
        ])->assertOk()->assertJsonPath('reassigned_leads', 1);

        self::assertSame($target->id, $lead->fresh()->assigned_to);
    }

    public function test_cross_organization_transfer_is_rejected_without_partial_changes(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $foreignOrg = Organization::create(['name' => 'Foreign', 'slug' => 'foreign', 'is_active' => true]);
        $foreign = User::forceCreate([
            'organization_id' => $foreignOrg->id, 'name' => 'Foreign User', 'email' => 'foreign@example.com',
            'password' => 'password', 'role' => 'employee', 'is_active' => true,
        ]);

        $this->deleteJson("/api/employees/{$this->employee->id}", [
            'lead_action' => 'transfer', 'transfer_to' => $foreign->id,
        ])->assertUnprocessable();

        self::assertSame($this->employee->id, $lead->fresh()->assigned_to);
        self::assertFalse($this->employee->fresh()->trashed());
    }

    public function test_bulk_reassignment_is_tenant_scoped_and_audited(): void
    {
        $target = $this->user('Target', 'bulk-target@example.com');
        $first = $this->lead($this->employee, 'DOMESTIC');
        $second = $this->lead($this->employee, 'INTERNATIONAL');

        $this->postJson('/api/leads/bulk-reassign', [
            'selection' => 'selected', 'lead_ids' => [$first->id, $second->id],
            'assigned_to' => $target->id,
        ])->assertOk()
            ->assertJsonPath('requested_leads', 2)
            ->assertJsonPath('reassigned_leads', 2)
            ->assertJsonPath('unchanged_leads', 0);

        self::assertSame(2, Lead::where('assigned_to', $target->id)->count());
        self::assertSame(2, DB::table('lead_timeline')->where('action', 'assigned')->count());
    }

    public function test_bulk_reassignment_handles_duplicate_ids_once(): void
    {
        $target = $this->user('Target', 'duplicate-target@example.com');
        $lead = $this->lead($this->employee, 'DOMESTIC');

        $this->postJson('/api/leads/bulk-reassign', [
            'selection' => 'selected', 'lead_ids' => [$lead->id, $lead->id],
            'assigned_to' => $target->id,
        ])->assertOk()
            ->assertJsonPath('requested_leads', 1)
            ->assertJsonPath('reassigned_leads', 1);

        self::assertSame(1, DB::table('lead_timeline')->where('lead_id', $lead->id)->where('action', 'assigned')->count());
    }

    public function test_bulk_reassignment_rejects_missing_or_cross_tenant_leads_without_partial_changes(): void
    {
        $target = $this->user('Target', 'validation-target@example.com');
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $foreignOrg = Organization::create(['name' => 'Foreign Bulk', 'slug' => 'foreign-bulk', 'is_active' => true]);
        $foreignOwner = User::forceCreate([
            'organization_id' => $foreignOrg->id, 'name' => 'Foreign Owner', 'email' => 'foreign-owner@example.com',
            'password' => 'password', 'role' => 'owner', 'is_active' => true,
        ]);
        $foreignLead = Lead::create([
            'organization_id' => $foreignOrg->id, 'created_by' => $foreignOwner->id,
            'assigned_to' => $foreignOwner->id, 'lead_date' => '2026-11-17', 'first_name' => 'Foreign Lead',
            'status' => 'new', 'source' => 'manual',
        ]);

        $this->postJson('/api/leads/bulk-reassign', [
            'selection' => 'selected', 'lead_ids' => [$lead->id, $foreignLead->id, 999999],
            'assigned_to' => $target->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('lead_ids');

        self::assertSame($this->employee->id, $lead->fresh()->assigned_to);
        self::assertSame(0, DB::table('lead_timeline')->where('action', 'assigned')->count());
    }

    public function test_bulk_reassignment_rejects_inactive_destination(): void
    {
        $target = $this->user('Inactive Target', 'inactive-target@example.com');
        $target->update(['is_active' => false]);
        $lead = $this->lead($this->employee, 'DOMESTIC');

        $this->postJson('/api/leads/bulk-reassign', [
            'selection' => 'selected', 'lead_ids' => [$lead->id], 'assigned_to' => $target->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');

        self::assertSame($this->employee->id, $lead->fresh()->assigned_to);
    }

    public function test_deactivate_unassigns_and_reactivate_restores_login_eligibility_without_deleting_history(): void
    {
        $lead = $this->lead($this->employee, 'DOMESTIC');
        $this->postJson("/api/employees/{$this->employee->id}/deactivate", ['lead_action' => 'unassign'])
            ->assertOk()->assertJsonPath('reassigned_leads', 1);
        self::assertFalse($this->employee->fresh()->is_active);
        self::assertNull($lead->fresh()->assigned_to);

        $this->postJson("/api/employees/{$this->employee->id}/reactivate")
            ->assertOk()->assertJsonPath('data.is_active', true);
        self::assertTrue($this->employee->fresh()->is_active);
    }

    public function test_employee_cannot_reassign_leads_or_manage_another_team_member(): void
    {
        $other = $this->user('Other', 'unauthorized-target@example.com');
        $lead = $this->lead($this->employee, 'DOMESTIC');
        Sanctum::actingAs($this->employee);

        $this->postJson('/api/leads/bulk-reassign', [
            'selection' => 'selected', 'lead_ids' => [$lead->id], 'assigned_to' => $other->id,
        ])->assertForbidden();
        $this->deleteJson("/api/employees/{$other->id}", ['lead_action' => 'unassign'])
            ->assertForbidden();

        self::assertSame($this->employee->id, $lead->fresh()->assigned_to);
        self::assertFalse($other->fresh()->trashed());
    }

    private function user(string $name, string $email, string $role = 'employee'): User
    {
        return User::forceCreate([
            'organization_id' => $this->organization->id, 'name' => $name, 'email' => $email,
            'password' => 'password', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function lead(?User $owner, ?string $market, string $status = 'new'): Lead
    {
        return Lead::create([
            'organization_id' => $this->organization->id, 'created_by' => $this->owner->id,
            'assigned_to' => $owner?->id, 'lead_date' => '2026-11-17', 'first_name' => uniqid('Lead ', true),
            'status' => $status, 'source' => 'manual', 'market_type' => $market,
        ]);
    }
}
