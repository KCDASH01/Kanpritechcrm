<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckSubscription;
use App\Models\BillingAuditLog;
use App\Models\BillingBankAccount;
use App\Models\BillingCatalogueItem;
use App\Models\BillingConsolidatedReceipt;
use App\Models\BillingConsolidatedReceiptPayment;
use App\Models\BillingDocument;
use App\Models\BillingDocumentItem;
use App\Models\BillingDocumentSequence;
use App\Models\BillingProfile;
use App\Models\BillingReceipt;
use App\Models\Client;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Models\Organization;
use App\Models\RecurringBusiness;
use App\Models\User;
use App\Services\AssistantCollectionService;
use App\Services\LeadWorkBackfill;
use App\Services\Billing\BillingAuditService;
use App\Services\Billing\BillingNumberService;
use App\Services\Billing\BillingPermissionService;
use App\Services\Billing\PaymentAllocationService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class BillingFoundationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(CheckSubscription::class);
        Schema::create('organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('website')->nullable();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('country')->nullable();
            $t->string('timezone')->nullable();
            $t->json('settings')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password')->nullable();
            $t->string('role')->default('employee');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('first_name');
            $t->string('last_name')->nullable();
            $t->string('company')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('phone_normalized')->nullable();
            $t->string('job_title')->nullable();
            $t->string('website')->nullable();
            $t->string('city')->nullable();
            $t->string('state')->nullable();
            $t->string('country')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('first_name')->default('Lead');
            $t->string('last_name')->nullable();
            $t->string('company')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('city')->nullable();
            $t->string('state')->nullable();
            $t->string('country')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('deals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->unsignedBigInteger('client_id')->nullable();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->string('title');
            $t->decimal('value', 15, 2)->default(0);
            $t->string('currency', 3)->default('INR');
            $t->string('status')->default('open');
            $t->string('business_type')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('recurring_businesses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('business_name')->nullable();
            $t->string('status')->default('ACTIVE');
            $t->string('frequency')->default('MONTHLY');
            $t->string('currency', 3)->default('INR');
            $t->decimal('amount', 15, 2)->default(0);
            $t->date('start_date')->nullable();
            $t->date('next_billing_date')->nullable();
            $t->date('end_date')->nullable();
            $t->unsignedInteger('billing_cycles')->nullable();
            $t->timestamps();
        });
        Schema::create('deal_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('deal_id');
            $t->unsignedBigInteger('organization_id');
            $t->unsignedBigInteger('created_by');
            $t->decimal('amount', 15, 2);
            $t->date('payment_date');
            $t->string('payment_mode')->default('other');
            $t->string('txn_or_utr_number')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        (require base_path('../admin-dashboard/database/migrations/2026_05_04_162911_create_lead_timeline_table.php'))->up();
        (require database_path('migrations/2026_12_02_000001_add_lead_work_to_timeline.php'))->up();
        (require database_path('migrations/2026_10_19_000001_create_billing_foundation.php'))->up();
        (require database_path('migrations/2026_10_20_000001_add_phase3_billing_workflow.php'))->up();
        (require database_path('migrations/2026_10_20_000002_enhance_billing_documents_and_receipts.php'))->up();
    }

    public function test_assistant_sound_settings_are_shared_with_employees_but_editable_only_by_their_managers(): void
    {
        [$owner, $employee, $otherOwner] = $this->users();
        $owner->organization->update(['settings' => ['receipt' => ['company_name' => 'Retained']]]);
        $admin = User::forceCreate(['organization_id' => $owner->organization_id, 'name' => 'Admin A', 'email' => 'admin-a@example.com', 'role' => 'admin']);
        $url = '/api/organization/assistant-sound-settings';
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs($employee);
        $defaults = $this->getJson($url)->assertOk()->assertJsonPath('data.volume', 'low')
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.play_when_hidden', false)
            ->assertJsonPath('data.buddy_interval_seconds', 60)->json('data');
        $custom = array_replace($defaults, ['play_when_hidden' => true, 'alert' => false, 'buddy_interval_seconds' => 180, 'coach_interval_seconds' => 300]);
        $this->putJson($url, $custom)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->putJson($url, $custom + ['organization_id' => $otherOwner->organization_id])->assertUnprocessable();
        $this->putJson($url, array_replace($custom, ['coach_interval_seconds' => 2]))->assertUnprocessable();
        $this->putJson($url, $custom)->assertOk()->assertJsonPath('data.coach_interval_seconds', 300);
        Sanctum::actingAs($otherOwner);
        $this->getJson($url)->assertOk()->assertJsonPath('data.coach_interval_seconds', 60);
        Sanctum::actingAs($employee->fresh());
        $this->getJson($url)->assertOk()->assertJsonPath('data.play_when_hidden', true)->assertJsonPath('data.alert', false);
        $this->assertSame('Retained', $owner->organization->fresh()->settings['receipt']['company_name']);
    }

    public function test_assistant_collection_reminders_respect_payments_visibility_and_duplicate_invoice_balances(): void
    {
        [$owner, $employee, $otherOwner] = $this->users();
        $deal = function (User $assignee, string $title, float $value, ?string $type = null): Deal {
            return Deal::create(['organization_id' => $assignee->organization_id, 'assigned_to' => $assignee->id,
                'created_by' => $assignee->id, 'status' => 'won', 'title' => $title, 'value' => $value, 'currency' => 'INR', 'business_type' => $type]);
        };
        $invoice = function (Deal $deal, string $number, float $total): BillingDocument {
            return BillingDocument::create(['organization_id' => $deal->organization_id, 'assigned_to' => $deal->assigned_to,
                'created_by' => $deal->created_by, 'deal_id' => $deal->id, 'document_type' => 'invoice', 'status' => 'issued',
                'document_number' => $number, 'issued_at' => now(), 'currency' => 'INR', 'grand_total' => $total]);
        };
        $billed = $deal($employee, 'Billed deal', 500);
        $document = $invoice($billed, 'INV-TEST', 500);
        $payment = DealPayment::create(['organization_id' => $employee->organization_id, 'deal_id' => $billed->id,
            'created_by' => $employee->id, 'amount' => 120, 'payment_date' => today()]);
        $document->allocations()->create(['organization_id' => $employee->organization_id, 'deal_payment_id' => $payment->id,
            'allocated_by' => $employee->id, 'allocated_on' => today(), 'amount' => 120]);
        $unbilled = $deal($employee, 'Unbilled deal', 200);
        $hidden = $deal($owner, 'Manager deal', 750);
        $foreign = $deal($otherOwner, 'Foreign deal', 950);
        $invoice($foreign, 'INV-FOREIGN', 950);
        $contract = RecurringBusiness::create(['organization_id' => $employee->organization_id, 'assigned_to' => $employee->id,
            'deal_id' => $deal($employee, 'Legacy recurring deal', 900)->id,
            'business_name' => 'Upcoming renewal', 'start_date' => today('Asia/Kolkata')->addDays(3), 'amount' => 90]);
        $pastContract = RecurringBusiness::create(['organization_id' => $employee->organization_id, 'assigned_to' => $employee->id,
            'business_name' => 'Recurring balance', 'start_date' => today('Asia/Kolkata')->subDay(), 'amount' => 75]);

        $service = app(AssistantCollectionService::class);
        $reminders = collect($service->reminders($employee))->keyBy('id');
        $this->assertCount(4, $reminders);
        $this->assertSame(380.0, $reminders['invoice_collection-'.$document->id]['amount']);
        $this->assertSame(200.0, $reminders['deal_collection-'.$unbilled->id]['amount']);
        $this->assertSame(90.0, $reminders['recurring_collection-'.$contract->id.'-'.$contract->start_date->toDateString()]['amount']);
        $this->assertSame(75.0, $reminders['recurring_collection-'.$pastContract->id]['amount']);
        $this->assertFalse($reminders->has('deal_collection-'.$billed->id));
        $this->assertFalse($reminders->has('deal_collection-'.$hidden->id));
        $this->assertFalse($reminders->has('deal_collection-'.$foreign->id));
        $this->assertContains('deal_collection-'.$hidden->id, array_column($service->reminders($owner), 'id'));

        BillingProfile::create(['organization_id' => $owner->organization_id, 'legal_name' => 'Organization A',
            'permissions' => ['employee' => ['view' => false]]]);
        $restricted = collect($service->reminders($employee))->keyBy('id');
        $this->assertFalse($restricted->has('invoice_collection-'.$document->id));
        $this->assertSame(380.0, $restricted['deal_collection-'.$billed->id]['amount']);
    }

    public function test_settings_are_isolated_and_employee_cannot_modify_them(): void
    {
        [$ownerA, $employeeA, $ownerB] = $this->users();
        Sanctum::actingAs($ownerA);
        $this->getJson('/api/billing-invoicing/settings')->assertOk()->assertJsonPath('data.legal_name', 'Organization A');
        $this->putJson('/api/billing-invoicing/settings', $this->profilePayload('A Legal'))->assertOk()->assertJsonPath('data.legal_name', 'A Legal');

        Sanctum::actingAs($ownerB);
        $this->getJson('/api/billing-invoicing/settings')->assertOk()->assertJsonPath('data.legal_name', 'Organization B');
        self::assertSame('A Legal', BillingProfile::where('organization_id', $ownerA->organization_id)->value('legal_name'));

        Sanctum::actingAs($employeeA);
        $this->putJson('/api/billing-invoicing/settings', $this->profilePayload('Forbidden'))->assertForbidden();
    }

    public function test_lead_work_backfill_does_not_credit_imports_automation_or_ambiguous_whatsapp(): void
    {
        [$owner, $employee, $otherOwner] = $this->users();
        $lead = DB::table('leads')->insertGetId(['organization_id' => $owner->organization_id, 'assigned_to' => $employee->id]);
        foreach (['notes', 'proposals'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('created_by');
                if ($name === 'notes') {
                    $table->morphs('notable');
                    $table->text('content');
                } else {
                    $table->unsignedBigInteger('lead_id');
                }
                $table->timestamps();
            });
        }
        $time = now()->subDays(2);
        $base = ['organization_id' => $owner->organization_id, 'lead_id' => $lead, 'created_at' => $time, 'updated_at' => $time];
        foreach ([
            ['status_changed', $employee->id, ['status' => ['from' => 'new', 'to' => 'contacted']]],
            ['status_changed', null, ['status' => ['from' => 'new', 'to' => 'meeting']]],
            ['created', $employee->id, ['lead_import_id' => 41, 'status' => 'contacted']],
            ['updated', $employee->id, ['type' => 'whatsapp', 'description' => 'Opened WhatsApp']],
            ['status_changed', $otherOwner->id, ['status' => ['from' => 'new', 'to' => 'lost']]],
        ] as [$action, $actor, $meta]) {
            DB::table('lead_timeline')->insert($base + ['action' => $action, 'description' => 'Legacy event', 'user_id' => $actor, 'meta' => json_encode($meta)]);
        }
        DB::table('notes')->insert([
            'organization_id' => $owner->organization_id, 'created_by' => $employee->id,
            'notable_type' => 'lead', 'notable_id' => $lead, 'content' => 'Discussed the brief', 'created_at' => $time,
        ]);
        DB::table('proposals')->insert($base + ['created_by' => $employee->id]);
        $document = BillingDocument::create([
            'organization_id' => $owner->organization_id, 'lead_id' => $lead, 'created_by' => $employee->id, 'document_type' => 'proforma',
        ]);
        app(BillingAuditService::class)->record($owner->organization_id, $employee, 'document.created', $document);
        $work = app(LeadWorkBackfill::class);
        $this->assertSame(['classified' => 1, 'reconstructed' => 3], $work->run($owner->organization_id));
        $this->assertSame(['classified' => 0, 'reconstructed' => 0], $work->run($owner->organization_id));
        $this->assertSame([$employee->id], DB::table('lead_timeline')->whereNotNull('work_type')->distinct()->pluck('user_id')->all());
    }

    public function test_cross_organization_bank_account_access_is_hidden(): void
    {
        [$ownerA, , $ownerB] = $this->users();
        Sanctum::actingAs($ownerA);
        $profile = $this->getJson('/api/billing-invoicing/settings')->json('data');
        $bank = BillingBankAccount::create(['organization_id' => $ownerA->organization_id, 'billing_profile_id' => $profile['id'], 'account_name' => 'Primary', 'bank_name' => 'Bank', 'account_number' => '1234', 'currency' => 'INR']);

        Sanctum::actingAs($ownerB);
        $this->deleteJson("/api/billing-invoicing/bank-accounts/{$bank->id}")->assertNotFound();
        self::assertDatabaseHas('billing_bank_accounts', ['id' => $bank->id]);
    }

    public function test_catalogue_is_organization_scoped_and_snapshotted_on_a_lead_proforma(): void
    {
        [$ownerA, , $ownerB] = $this->users();
        Sanctum::actingAs($ownerA);
        $this->getJson('/api/billing-invoicing/settings')->assertOk();
        $item = $this->postJson('/api/billing-invoicing/catalogue', [
            'type' => 'service', 'code' => 'CRM-SETUP', 'name' => 'CRM Setup', 'description' => 'Implementation',
            'unit' => 'service', 'hsn_sac' => '998314', 'default_tax_rate' => 18, 'prices' => ['INR' => 50000],
            'is_recurring' => false, 'is_active' => true,
        ])->assertCreated()->json('data');
        $leadId = DB::table('leads')->insertGetId(['organization_id' => $ownerA->organization_id, 'assigned_to' => $ownerA->id, 'first_name' => 'Aarav', 'company' => 'Customer A', 'created_at' => now(), 'updated_at' => now()]);
        $document = $this->postJson('/api/billing-invoicing/documents', [
            'document_type' => 'proforma', 'lead_id' => $leadId, 'currency' => 'INR', 'template' => 'classic',
            'items' => [['catalogue_item_id' => $item['id'], 'description' => 'Adjusted implementation', 'quantity' => 1, 'unit' => 'service', 'unit_price' => 55000, 'gst_rate' => 18]],
        ])->assertCreated()->assertJsonPath('data.client_id', null)->assertJsonPath('data.deal_id', null)->json('data');
        self::assertSame('CRM-SETUP', BillingDocumentItem::where('billing_document_id', $document['id'])->firstOrFail()->catalogue_snapshot['code']);

        Sanctum::actingAs($ownerB);
        $this->getJson('/api/billing-invoicing/catalogue')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/billing-invoicing/documents/'.$document['id'])->assertNotFound();
        self::assertSame(1, BillingCatalogueItem::count());
    }

    public function test_invoice_draft_requires_matching_client_and_deal_and_does_not_create_payment(): void
    {
        [$owner] = $this->users();
        Sanctum::actingAs($owner);
        $this->getJson('/api/billing-invoicing/settings')->assertOk();
        $client = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Client']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'Deal', 'value' => 1000]);
        $this->postJson('/api/billing-invoicing/documents', ['document_type' => 'invoice', 'currency' => 'INR', 'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 1000]]])->assertUnprocessable();
        $document = $this->postJson('/api/billing-invoicing/documents', ['document_type' => 'invoice', 'client_id' => $client->id, 'deal_id' => $deal->id, 'currency' => 'INR', 'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 1000]]])->assertCreated()->json('data');
        $replacementClient = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Replacement']);
        $replacementDeal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $replacementClient->id, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'Replacement Deal', 'value' => 2000]);
        $this->putJson('/api/billing-invoicing/documents/'.$document['id'], ['client_id' => $replacementClient->id, 'deal_id' => $replacementDeal->id, 'currency' => 'USD', 'customer_snapshot' => ['contact_name' => 'Document-specific Customer'], 'items' => [['description' => 'Updated service', 'quantity' => 1, 'unit_price' => 2000]]])
            ->assertOk()->assertJsonPath('data.client_id', $replacementClient->id)->assertJsonPath('data.deal_id', $replacementDeal->id)->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.customer_snapshot.contact_name', 'Document-specific Customer');
        self::assertSame(0, DealPayment::count());
    }

    public function test_billing_draft_mutations_enforce_permissions_and_recalculate_with_an_audit_trail(): void
    {
        [$owner, $employee, $otherOwner] = $this->users();
        $admin = User::forceCreate(['organization_id' => $owner->organization_id, 'name' => 'Admin', 'email' => 'billing-admin@example.com', 'role' => 'admin']);
        Sanctum::actingAs($owner);
        $profile = BillingProfile::create(['organization_id' => $owner->organization_id, 'approval_required' => true]);
        $client = Client::create(['organization_id' => $owner->organization_id, 'first_name' => 'Billing client', 'assigned_to' => $employee->id]);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id,
            'assigned_to' => $employee->id, 'created_by' => $owner->id, 'title' => 'Deal']);
        $base = '/api/billing-invoicing/documents';
        $payload = ['document_type' => 'invoice', 'client_id' => $client->id, 'deal_id' => $deal->id,
            'currency' => 'INR', 'idempotency_key' => 'invoice-draft-test',
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100]]];
        $id = $this->postJson($base, $payload)->assertCreated()->json('data.id');
        $url = $base.'/'.$id;

        Sanctum::actingAs($employee);
        $this->getJson($url)->assertOk()->assertJsonPath('data.draft_actions.edit', 'Billing draft management requires owner or admin permission.');
        $this->putJson($url, $payload)->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        Sanctum::actingAs($otherOwner);
        $this->putJson($url, $payload)->assertNotFound();
        $this->deleteJson($url)->assertNotFound();

        Sanctum::actingAs($owner);
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->postJson($url.'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->deleteJson($url)->assertUnprocessable();
        $payload['items'][0] = ['description' => 'Revised service', 'quantity' => 2, 'unit_price' => 100,
            'discount_type' => 'fixed', 'discount_value' => 20, 'gst_rate' => 18];
        $payload['issue_date'] = '2026-11-21';
        Sanctum::actingAs($admin);
        $profile->update(['permissions' => ['admin' => ['edit_draft' => false]]]);
        $this->putJson($url, $payload)->assertForbidden();
        $profile->update(['permissions' => ['admin' => ['edit_draft' => true]]]);
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.grand_total', '212.40')
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.approved_at', null)
            ->assertJsonPath('data.approved_by', null)->assertJsonPath('data.submitted_at', null);
        $this->postJson($url.'/issue')->assertUnprocessable()->assertJsonValidationErrors('status');
        $audit = BillingAuditLog::where('auditable_id', $id)->where('event', 'document.updated')->sole();
        self::assertSame($admin->id, $audit->actor_id);
        self::assertSame('approved', $audit->before_values['status']);
        self::assertSame('draft', $audit->after_values['status']);
        self::assertSame('Service', $audit->before_values['items'][0]['description']);
        self::assertSame('Revised service', $audit->after_values['items'][0]['description']);
        self::assertSame('2026-11-21', BillingDocument::findOrFail($id)->issue_date->toDateString());
        $this->getJson($base.'?document_type=invoice')->assertOk()
            ->assertJsonPath('data.0.draft_actions.edit', null)->assertJsonPath('data.0.draft_actions.delete', null);
        $this->deleteJson($url)->assertNoContent();
        $this->getJson($url)->assertNotFound();
        $this->getJson($base.'?document_type=invoice')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/billing-invoicing/overview')->assertOk()->assertJsonPath('data.drafts', 0)
            ->assertJsonCount(0, 'data.recent_documents');
        $this->postJson($base, $payload)->assertConflict();
        $this->assertSoftDeleted('billing_documents', ['id' => $id]);
        $this->assertDatabaseHas('billing_document_items', ['billing_document_id' => $id, 'description' => 'Revised service']);
        $this->assertDatabaseHas('billing_audit_logs', ['auditable_id' => $id, 'actor_id' => $admin->id, 'event' => 'document.deleted']);
        self::assertSame(0, DealPayment::count());
    }

    public function test_proforma_drafts_can_be_edited_and_deleted_but_converted_and_financial_records_are_protected(): void
    {
        [$owner, $employee, $otherOwner] = $this->users();
        Sanctum::actingAs($employee);
        $base = '/api/billing-invoicing/documents';
        $payload = ['document_type' => 'proforma', 'currency' => 'INR', 'customer_snapshot' => ['company_name' => 'Customer'],
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100]]];
        $draft = $this->postJson($base, $payload)->assertCreated()->json('data.id');
        $this->getJson($base.'?document_type=proforma')->assertOk()
            ->assertJsonPath('data.0.draft_actions.edit', 'Billing draft management requires owner or admin permission.')
            ->assertJsonPath('data.0.draft_actions.delete', 'Billing draft management requires owner or admin permission.');
        $this->putJson($base.'/'.$draft, $payload)->assertForbidden();
        $this->deleteJson($base.'/'.$draft)->assertForbidden();

        Sanctum::actingAs($otherOwner);
        $this->putJson($base.'/'.$draft, $payload)->assertNotFound();
        $this->deleteJson($base.'/'.$draft)->assertNotFound();

        Sanctum::actingAs($owner);
        $payload['terms'] = 'Updated payment terms';
        $this->putJson($base.'/'.$draft, $payload)->assertOk()->assertJsonPath('data.terms', 'Updated payment terms');
        $this->deleteJson($base.'/'.$draft)->assertNoContent();
        $this->getJson($base.'?document_type=proforma')->assertOk()->assertJsonPath('total', 0);
        $this->assertSoftDeleted('billing_documents', ['id' => $draft]);

        $client = Client::create(['organization_id' => $owner->organization_id, 'first_name' => 'Billing client']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id,
            'created_by' => $owner->id, 'title' => 'Conversion deal', 'value' => 100]);
        $source = BillingDocument::create(['organization_id' => $owner->organization_id, 'document_type' => 'proforma',
            'document_number' => 'PRO-100', 'status' => 'issued', 'issued_at' => now(), 'currency' => 'INR',
            'client_id' => $client->id, 'deal_id' => $deal->id, 'created_by' => $owner->id, 'grand_total' => 100]);
        $invoice = $this->postJson($base.'/'.$source->id.'/convert-to-invoice', ['confirm_deal_value_difference' => true])
            ->assertCreated()->assertJsonPath('data.source_document_id', $source->id)->json('data.id');
        $this->putJson($base.'/'.$source->id, $payload)->assertUnprocessable();
        $this->deleteJson($base.'/'.$source->id)->assertUnprocessable();
        $this->deleteJson($base.'/'.$invoice)->assertUnprocessable();
        self::assertSame($invoice, $source->fresh()->converted_to_document_id);
        self::assertSame('PRO-100', $source->fresh()->document_number);

        $payment = DealPayment::create(['deal_id' => $deal->id, 'organization_id' => $owner->organization_id,
            'created_by' => $owner->id, 'amount' => 25, 'payment_date' => today()]);
        foreach ([
            ['status' => 'issued', 'issued_at' => now()],
            ['status' => 'draft', 'pdf_path' => 'locked.pdf'],
            ['status' => 'draft', 'payment_status' => 'paid'],
            ['status' => 'draft', 'payment_status' => 'partially_paid'],
            ['status' => 'draft', 'payment_status' => 'unpaid'],
        ] as $index => $attributes) {
            $protected = BillingDocument::create($attributes + ['organization_id' => $owner->organization_id,
                'document_type' => 'invoice', 'currency' => 'INR', 'created_by' => $owner->id]);
            if ($index === 4) {
                $protected->allocations()->create(['organization_id' => $owner->organization_id,
                    'deal_payment_id' => $payment->id, 'amount' => 25, 'allocated_on' => today(),
                    'allocated_by' => $owner->id, 'reversed_at' => now()]);
            }
            $this->putJson($base.'/'.$protected->id, $payload)->assertUnprocessable();
            $this->deleteJson($base.'/'.$protected->id)->assertUnprocessable();
        }
        $receiptLinked = BillingDocument::create(['organization_id' => $owner->organization_id,
            'document_type' => 'invoice', 'currency' => 'INR', 'created_by' => $owner->id]);
        $receipt = BillingConsolidatedReceipt::create(['organization_id' => $owner->organization_id,
            'uuid' => (string) Str::uuid(), 'client_id' => $client->id, 'billing_document_id' => $receiptLinked->id, 'receipt_number' => 'CR-100',
            'issuer_snapshot' => [], 'customer_snapshot' => [], 'issued_at' => now(), 'issued_by' => $owner->id]);
        $this->deleteJson($base.'/'.$receiptLinked->id)->assertUnprocessable();
        self::assertSame($receiptLinked->id, $receipt->fresh()->billing_document_id);
        self::assertSame(1, DealPayment::count());
    }

    public function test_manual_proforma_snapshots_customer_without_creating_crm_records(): void
    {
        [$owner] = $this->users();
        Sanctum::actingAs($owner);
        $this->getJson('/api/billing-invoicing/settings')->assertOk();

        $document = $this->postJson('/api/billing-invoicing/documents', [
            'document_type' => 'proforma', 'currency' => 'EUR',
            'customer_snapshot' => ['customer_type' => 'business', 'contact_name' => 'Ada Lovelace', 'company_name' => 'Analytical Engines Ltd', 'email' => 'ada@example.test', 'address_line1' => '1 Computing Way', 'city' => 'London', 'country' => 'United Kingdom'],
            'items' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 750]],
        ])->assertCreated()->assertJsonPath('data.lead_id', null)->assertJsonPath('data.client_id', null)->assertJsonPath('data.deal_id', null)->json('data');

        self::assertSame('Analytical Engines Ltd', BillingDocument::findOrFail($document['id'])->customer_snapshot['company_name']);
        self::assertSame(0, DB::table('leads')->count());
        self::assertSame(0, Client::count());
        self::assertSame(0, Deal::count());
    }

    public function test_consolidated_receipt_uses_only_effective_invoice_allocations(): void
    {
        Storage::fake('local');
        [$owner] = $this->users();
        Sanctum::actingAs($owner);
        BillingProfile::create(['organization_id' => $owner->organization_id, 'legal_name' => 'Organization A', 'registered_address' => '1 Billing Road', 'default_currency' => 'INR', 'supported_currencies' => ['INR'], 'permissions' => app(BillingPermissionService::class)->defaults()]);
        app(BillingNumberService::class)->ensureDefaults($owner->organization_id, $owner->id);
        $client = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Customer', 'city' => 'Bhubaneswar']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'CRM Implementation', 'value' => 1000, 'currency' => 'INR']);
        $payment = DealPayment::create(['organization_id' => $owner->organization_id, 'deal_id' => $deal->id, 'created_by' => $owner->id, 'amount' => 600, 'payment_date' => '2026-10-20', 'payment_mode' => 'upi']);
        $invoice = BillingDocument::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'deal_id' => $deal->id, 'assigned_to' => $owner->id, 'document_type' => 'invoice', 'status' => 'draft', 'currency' => 'INR', 'customer_snapshot' => ['contact_name' => 'Customer', 'city' => 'Bhubaneswar'], 'grand_total' => 1000, 'created_by' => $owner->id]);
        BillingDocumentItem::create(['billing_document_id' => $invoice->id, 'line_number' => 1, 'description' => 'CRM Service', 'quantity' => 1, 'unit_price' => 1000, 'taxable_amount' => 1000, 'line_total' => 1000]);
        $invoice->forceFill(['document_number' => 'INV-ALLOC-1', 'status' => 'issued', 'issued_at' => now(), 'issued_by' => $owner->id])->save();
        $allocation = app(PaymentAllocationService::class)->allocate($invoice, $payment, '400.00', $owner);
        $allocation->update(['reversed_at' => now(), 'reversed_by' => $owner->id, 'reversal_reason' => 'Correction']);
        app(PaymentAllocationService::class)->allocate($invoice, $payment, '300.00', $owner);

        $summary = $this->getJson("/api/billing-invoicing/documents/{$invoice->id}/receipt-allocations")
            ->assertOk()->json('data');
        self::assertSame(300.0, (float) $summary['total_received']);
        self::assertSame(700.0, (float) $summary['balance_due']);
        $this->get("/api/billing-invoicing/documents/{$invoice->id}/consolidated-receipt-preview")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $receipt = $this->postJson('/api/billing-invoicing/consolidated-receipts', ['billing_document_id' => $invoice->id])
            ->assertCreated()->json('data');
        $sameReceipt = $this->postJson('/api/billing-invoicing/consolidated-receipts', ['billing_document_id' => $invoice->id])
            ->assertCreated()->json('data');

        self::assertSame(300.0, (float) $receipt['represented_total']);
        self::assertSame($receipt['id'], $sameReceipt['id'], 'Retrying the same effective allocation set must be idempotent.');
        self::assertSame(1, BillingConsolidatedReceipt::count());
        self::assertSame(300.0, (float) BillingConsolidatedReceipt::findOrFail($receipt['id'])->represented_total);
        self::assertSame(300.0, (float) BillingConsolidatedReceiptPayment::where('billing_consolidated_receipt_id', $receipt['id'])->value('amount_snapshot'));
        self::assertSame(1, DealPayment::count(), 'Consolidation must not create or duplicate revenue records.');
    }

    public function test_unissued_proforma_commercial_link_requires_draft_management_and_resets_approval(): void
    {
        [$owner, $employee] = $this->users();
        $leadId = DB::table('leads')->insertGetId(['organization_id' => $owner->organization_id,
            'assigned_to' => $employee->id, 'first_name' => 'Converted', 'created_at' => now(), 'updated_at' => now()]);
        $client = Client::create(['organization_id' => $owner->organization_id, 'first_name' => 'Converted']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id,
            'lead_id' => $leadId, 'created_by' => $owner->id, 'assigned_to' => $employee->id, 'title' => 'Converted Deal']);
        $document = BillingDocument::create(['organization_id' => $owner->organization_id, 'lead_id' => $leadId,
            'document_type' => 'proforma', 'status' => 'approved', 'approved_at' => now(), 'approved_by' => $owner->id,
            'currency' => 'INR', 'created_by' => $employee->id]);
        $url = '/api/billing-invoicing/documents/'.$document->id.'/link-commercial';
        $payload = ['client_id' => $client->id, 'deal_id' => $deal->id];

        Sanctum::actingAs($employee);
        $this->postJson($url, $payload)->assertForbidden();
        self::assertNull($document->fresh()->deal_id);

        Sanctum::actingAs($owner);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.deal_id', $deal->id)
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.approved_by', null);
        $audit = BillingAuditLog::where('auditable_id', $document->id)->where('event', 'document.commercial_linked')->sole();
        self::assertSame('approved', $audit->before_values['status']);
        self::assertSame('draft', $audit->after_values['status']);
    }

    public function test_issued_lead_proforma_can_be_linked_once_to_its_converted_client_and_deal(): void
    {
        [$owner] = $this->users();
        Sanctum::actingAs($owner);
        $this->getJson('/api/billing-invoicing/settings')->assertOk();
        $leadId = DB::table('leads')->insertGetId(['organization_id' => $owner->organization_id, 'assigned_to' => $owner->id, 'first_name' => 'Converted', 'created_at' => now(), 'updated_at' => now()]);
        $client = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Converted']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'lead_id' => $leadId, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'Converted Deal', 'value' => 1000]);
        $document = BillingDocument::create(['organization_id' => $owner->organization_id, 'lead_id' => $leadId, 'document_type' => 'proforma', 'document_number' => 'PI-1', 'status' => 'issued', 'issued_at' => now(), 'currency' => 'INR', 'grand_total' => 1000, 'created_by' => $owner->id, 'issued_by' => $owner->id]);

        $this->postJson("/api/billing-invoicing/documents/{$document->id}/link-commercial", ['client_id' => $client->id, 'deal_id' => $deal->id])
            ->assertOk()->assertJsonPath('data.client_id', $client->id)->assertJsonPath('data.deal_id', $deal->id);

        $otherClient = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Other']);
        $otherDeal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $otherClient->id, 'lead_id' => $leadId, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'Other Deal', 'value' => 1000]);
        $this->postJson("/api/billing-invoicing/documents/{$document->id}/link-commercial", ['client_id' => $otherClient->id, 'deal_id' => $otherDeal->id])->assertUnprocessable();
    }

    public function test_number_assignment_is_unique_resets_by_financial_year_and_is_immutable(): void
    {
        [$owner, , $ownerB] = $this->users();
        $profile = BillingProfile::create(['organization_id' => $owner->organization_id, 'legal_name' => 'Org', 'financial_year_start_month' => 4]);
        $sequence = BillingDocumentSequence::create(['organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'prefix' => '{FY}/INV-', 'starting_number' => 50, 'next_number' => 50, 'padding' => 4, 'numbering_period' => 'financial_year', 'reset_on_period_change' => true]);
        $service = new BillingNumberService(new BillingAuditService);
        $first = BillingDocument::create(['organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'currency' => 'INR', 'grand_total' => 100, 'created_by' => $owner->id]);
        $second = BillingDocument::create(['organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'currency' => 'INR', 'grand_total' => 200, 'created_by' => $owner->id]);

        self::assertSame('2026-27/INV-0050', $service->issue($first, $owner, Carbon::parse('2026-04-01'))->document_number);
        self::assertSame('2026-27/INV-0051', $service->issue($second, $owner, Carbon::parse('2026-04-02'))->document_number);
        self::assertSame(52, $sequence->fresh()->next_number);

        $newYear = BillingDocument::create(['organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'currency' => 'INR', 'grand_total' => 300, 'created_by' => $owner->id]);
        self::assertSame('2027-28/INV-0050', $service->issue($newYear, $owner, Carbon::parse('2027-04-01'))->document_number);

        $this->expectException(LogicException::class);
        $first->fresh()->update(['grand_total' => 999]);
    }

    public function test_allocation_references_existing_payment_and_prevents_over_allocation(): void
    {
        [$owner] = $this->users();
        $client = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Client']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'created_by' => $owner->id, 'title' => 'Deal', 'value' => 1000]);
        $payment = DealPayment::create(['organization_id' => $owner->organization_id, 'deal_id' => $deal->id, 'created_by' => $owner->id, 'amount' => 500, 'payment_date' => '2026-10-19']);
        $invoice = BillingDocument::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'deal_id' => $deal->id, 'document_type' => 'invoice', 'document_number' => 'INV-1', 'status' => 'issued', 'issued_at' => now(), 'currency' => 'INR', 'grand_total' => 1000, 'created_by' => $owner->id, 'issued_by' => $owner->id]);
        $service = new PaymentAllocationService;
        $allocation = $service->allocate($invoice, $payment, '400.00', $owner);
        self::assertSame('400.00', $allocation->amount);
        self::assertSame(1, DealPayment::count(), 'Allocating must not create another payment.');

        $this->expectException(ValidationException::class);
        $service->allocate($invoice, $payment, '101.00', $owner);
    }

    public function test_all_synq_templates_render_as_server_side_pdfs(): void
    {
        [$owner] = $this->users();
        Sanctum::actingAs($owner);
        $this->getJson('/api/billing-invoicing/settings')->assertOk();

        foreach (['classic', 'modern', 'minimal', 'corporate', 'executive'] as $template) {
            $response = $this->get("/api/billing-invoicing/templates/{$template}/preview");
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
            self::assertStringStartsWith('%PDF-', $response->getContent(), "{$template} did not render a PDF.");
        }
    }

    public function test_issued_pdf_is_privately_stored_hashed_and_immutable(): void
    {
        Storage::fake('local');
        [$owner] = $this->users();
        $profile = BillingProfile::create([
            'organization_id' => $owner->organization_id, 'legal_name' => 'Organization A',
            'trade_name' => 'Growneq', 'default_currency' => 'INR', 'supported_currencies' => ['INR'],
            'permissions' => app(BillingPermissionService::class)->defaults(),
        ]);
        BillingDocumentSequence::create(['organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'prefix' => 'INV-', 'next_number' => 1]);
        $document = BillingDocument::create([
            'organization_id' => $owner->organization_id, 'document_type' => 'invoice', 'currency' => 'INR',
            'customer_snapshot' => ['company_name' => 'Customer A', 'state' => 'Odisha'],
            'subtotal' => 1000, 'taxable_total' => 1000, 'cgst_total' => 90, 'sgst_total' => 90,
            'grand_total' => 1180, 'template' => 'executive', 'created_by' => $owner->id,
        ]);
        $item = BillingDocumentItem::create([
            'billing_document_id' => $document->id, 'line_number' => 1, 'description' => 'CRM Service',
            'quantity' => 1, 'unit_price' => 1000, 'taxable_amount' => 1000, 'gst_rate' => 18,
            'cgst_amount' => 90, 'sgst_amount' => 90, 'line_total' => 1180,
        ]);
        app(BillingNumberService::class)->issue($document, $owner, Carbon::parse('2026-10-20'), Carbon::parse('2026-10-18'));
        Sanctum::actingAs($owner);
        $response = $this->get("/api/billing-invoicing/documents/{$document->id}/pdf?download=1");
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $stored = $document->fresh();
        self::assertSame('2026-10-18', $stored->issue_date->toDateString());
        self::assertNotNull($stored->pdf_path);
        self::assertSame(hash('sha256', $response->getContent()), $stored->pdf_sha256);
        Storage::disk('local')->assertExists($stored->pdf_path);
        self::assertSame($profile->legal_name, $stored->issuer_snapshot['legal_name']);

        $this->expectException(LogicException::class);
        $item->fresh()->update(['description' => 'Changed after issue']);
    }

    public function test_pdf_endpoint_does_not_expose_another_organizations_document(): void
    {
        [$ownerA, , $ownerB] = $this->users();
        BillingProfile::create(['organization_id' => $ownerA->organization_id, 'legal_name' => 'A', 'permissions' => app(BillingPermissionService::class)->defaults()]);
        BillingProfile::create(['organization_id' => $ownerB->organization_id, 'legal_name' => 'B', 'permissions' => app(BillingPermissionService::class)->defaults()]);
        $document = BillingDocument::create(['organization_id' => $ownerA->organization_id, 'document_type' => 'invoice', 'currency' => 'INR', 'grand_total' => 100, 'created_by' => $ownerA->id]);

        Sanctum::actingAs($ownerB);
        $this->get("/api/billing-invoicing/documents/{$document->id}/pdf")->assertNotFound();
    }

    public function test_receipt_pdfs_represent_existing_payments_without_creating_revenue(): void
    {
        Storage::fake('local');
        [$owner, , $ownerB] = $this->users();
        BillingProfile::create(['organization_id' => $owner->organization_id, 'legal_name' => 'Organization A', 'permissions' => app(BillingPermissionService::class)->defaults()]);
        $client = Client::create(['organization_id' => $owner->organization_id, 'created_by' => $owner->id, 'first_name' => 'Customer']);
        $deal = Deal::create(['organization_id' => $owner->organization_id, 'client_id' => $client->id, 'assigned_to' => $owner->id, 'created_by' => $owner->id, 'title' => 'CRM Implementation', 'value' => 5000]);
        $payment = DealPayment::create(['organization_id' => $owner->organization_id, 'deal_id' => $deal->id, 'created_by' => $owner->id, 'amount' => 2500, 'payment_date' => '2026-10-20', 'payment_mode' => 'bank', 'txn_or_utr_number' => 'UTR-1']);
        $issuer = ['legal_name' => 'Organization A', 'contact_email' => 'billing@example.com', 'default_currency' => 'INR'];
        $customer = ['name' => 'Customer', 'company_name' => 'Customer Pvt Ltd'];
        $receipt = BillingReceipt::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $owner->organization_id,
            'client_id' => $client->id, 'deal_payment_id' => $payment->id, 'receipt_number' => 'RCP-1',
            'issuer_snapshot' => $issuer, 'customer_snapshot' => $customer,
            'payment_snapshot' => $payment->toArray() + ['currency' => 'INR', 'product_details' => $deal->title],
            'issued_at' => now(), 'issued_by' => $owner->id,
        ]);
        $consolidated = BillingConsolidatedReceipt::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $owner->organization_id,
            'client_id' => $client->id, 'receipt_number' => 'CR-1', 'period_start' => '2026-10-01',
            'period_end' => '2026-10-31', 'represented_total' => 2500, 'issuer_snapshot' => $issuer,
            'customer_snapshot' => $customer, 'issued_at' => now(), 'issued_by' => $owner->id,
        ]);
        BillingConsolidatedReceiptPayment::create(['billing_consolidated_receipt_id' => $consolidated->id, 'deal_payment_id' => $payment->id, 'amount_snapshot' => 2500]);
        Sanctum::actingAs($owner);

        $firstIssue = $this->postJson('/api/billing-invoicing/receipts', ['deal_payment_id' => $payment->id])->assertCreated()->json('data');
        $secondIssue = $this->postJson('/api/billing-invoicing/receipts', ['deal_payment_id' => $payment->id])->assertCreated()->json('data');
        self::assertSame($firstIssue['id'], $secondIssue['id'], 'A retry must retrieve the existing immutable receipt.');
        $this->get("/api/billing-invoicing/receipts/{$receipt->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/billing-invoicing/consolidated-receipts/{$consolidated->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        self::assertSame(1, DealPayment::count(), 'Receipt generation must never duplicate the CRM payment.');
        self::assertNotNull($receipt->fresh()->pdf_sha256);
        self::assertNotNull($consolidated->fresh()->pdf_sha256);

        Sanctum::actingAs($ownerB);
        $this->get("/api/billing-invoicing/receipts/{$receipt->id}/pdf")->assertNotFound();
    }

    private function users(): array
    {
        $orgA = Organization::create(['name' => 'Organization A', 'slug' => 'org-a', 'email' => 'a@example.com', 'timezone' => 'Asia/Kolkata']);
        $orgB = Organization::create(['name' => 'Organization B', 'slug' => 'org-b', 'email' => 'b@example.com', 'timezone' => 'Asia/Kolkata']);

        return [
            User::forceCreate(['organization_id' => $orgA->id, 'name' => 'Owner A', 'email' => 'owner-a@example.com', 'password' => 'password', 'role' => 'owner']),
            User::forceCreate(['organization_id' => $orgA->id, 'name' => 'Employee A', 'email' => 'employee-a@example.com', 'password' => 'password', 'role' => 'employee']),
            User::forceCreate(['organization_id' => $orgB->id, 'name' => 'Owner B', 'email' => 'owner-b@example.com', 'password' => 'password', 'role' => 'owner']),
        ];
    }

    private function profilePayload(string $legalName): array
    {
        return ['legal_name' => $legalName, 'country' => 'IN', 'default_currency' => 'INR', 'supported_currencies' => ['INR'], 'payment_terms_days' => 30, 'default_template' => 'classic', 'financial_year_start_month' => 4, 'tax_settings' => ['gst_enabled' => true, 'default_gst_rate' => 18, 'rounding_scale' => 2]];
    }
}
