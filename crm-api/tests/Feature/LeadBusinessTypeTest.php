<?php

namespace Tests\Feature;

use App\Models\BillingCatalogueItem;
use App\Models\Client;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeadBusinessTypeTest extends TestCase
{
    private User $owner;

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
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('employee');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('plan');
            $table->string('subscription_source')->default('internal');
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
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
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('company')->nullable();
            $table->string('job_title')->nullable();
            $table->string('website')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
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
        (require dirname(__DIR__, 3).'/admin-dashboard/database/migrations/2025_01_01_000009_create_activities_table.php')->up();
        (require database_path('migrations/2026_12_03_000001_add_due_date_to_activities.php'))->up();
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->timestamps();
        });
        Schema::create('billing_catalogue_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('type', 16);
            $table->string('code', 64);
            $table->string('name');
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->string('unit', 32)->nullable();
            $table->string('hsn_sac', 32)->nullable();
            $table->decimal('default_tax_rate', 7, 4)->default(0);
            $table->json('prices')->nullable();
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $organization = Organization::create([
            'name' => 'Regression CRM',
            'slug' => 'regression-crm',
            'is_active' => true,
        ]);
        $this->owner = User::forceCreate([
            'organization_id' => $organization->id,
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'password',
            'role' => 'owner',
            'is_active' => true,
        ]);
        Subscription::create([
            'organization_id' => $organization->id,
            'user_id' => $this->owner->id,
            'plan' => 'enterprise',
            'status' => 'active',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->owner);
    }

    public function test_one_time_lead_discards_stale_recurring_values(): void
    {
        $response = $this->postJson('/api/leads', $this->leadPayload([
            'expected_value' => 55555,
            'recurring_frequency' => 'MONTHLY',
            'recurring_amount' => 9999,
            'recurring_start_date' => '',
            'recurring_end_type' => 'ONGOING',
            'recurring_end_date' => '2027-12-31',
            'next_billing_date' => '',
            'billing_cycles' => 12,
            'contract_value' => 119988,
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.business_type', 'ONE_TIME')
            ->assertJsonPath('data.expected_value', 55555);

        $lead = Lead::firstOrFail();
        self::assertSame('INR', $lead->currency);
        self::assertNull($lead->recurring_frequency);
        self::assertNull($lead->recurring_amount);
        self::assertNull($lead->recurring_start_date);
        self::assertNull($lead->recurring_end_type);
        self::assertNull($lead->recurring_end_date);
        self::assertNull($lead->next_billing_date);
        self::assertNull($lead->billing_cycles);
        self::assertNull($lead->contract_value);
    }

    public function test_recurring_lead_accepts_valid_contract_fields(): void
    {
        $response = $this->postJson('/api/leads', $this->leadPayload([
            'business_type' => 'RECURRING',
            'recurring_frequency' => 'MONTHLY',
            'recurring_amount' => 10000,
            'recurring_start_date' => '2026-10-15',
            'recurring_end_type' => 'FIXED',
            'recurring_end_date' => '2027-09-15',
            'next_billing_date' => '2026-11-15',
            'billing_cycles' => 12,
            'contract_value' => 120000,
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.business_type', 'RECURRING')
            ->assertJsonPath('data.recurring_start_date', '2026-10-15')
            ->assertJsonPath('data.billing_cycles', 12);
    }

    public function test_invalid_recurring_input_returns_validation_errors(): void
    {
        $response = $this->postJson('/api/leads', $this->leadPayload([
            'business_type' => 'RECURRING',
            'recurring_frequency' => 'MONTHLY',
            'recurring_amount' => 10000,
            'recurring_start_date' => '',
            'recurring_end_type' => 'FIXED',
            'recurring_end_date' => '',
            'billing_cycles' => 0,
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'recurring_start_date',
                'recurring_end_date',
                'billing_cycles',
            ]);
        self::assertSame(0, Lead::count());
    }

    public function test_update_from_recurring_to_one_time_clears_recurring_fields(): void
    {
        $lead = $this->createRecurringLead();

        $response = $this->putJson("/api/leads/{$lead->id}", [
            'business_type' => 'ONE_TIME',
            'expected_value' => 55555,
            'recurring_frequency' => 'MONTHLY',
            'recurring_amount' => 10000,
            'recurring_start_date' => '',
            'recurring_end_type' => 'ONGOING',
            'billing_cycles' => 12,
        ]);

        $response->assertOk()->assertJsonPath('data.business_type', 'ONE_TIME');

        $lead->refresh();
        self::assertSame(55555.0, (float) $lead->expected_value);
        self::assertNull($lead->recurring_frequency);
        self::assertNull($lead->recurring_amount);
        self::assertNull($lead->recurring_start_date);
        self::assertNull($lead->recurring_end_type);
        self::assertNull($lead->recurring_end_date);
        self::assertNull($lead->next_billing_date);
        self::assertNull($lead->billing_cycles);
        self::assertNull($lead->contract_value);
    }

    public function test_update_to_recurring_requires_complete_contract_fields(): void
    {
        $lead = Lead::create([
            ...$this->leadPayload(),
            'organization_id' => $this->owner->organization_id,
            'created_by' => $this->owner->id,
        ]);

        $response = $this->putJson("/api/leads/{$lead->id}", [
            'business_type' => 'RECURRING',
            'recurring_frequency' => 'MONTHLY',
            'recurring_amount' => 10000,
            'recurring_start_date' => '',
            'recurring_end_type' => 'ONGOING',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['recurring_start_date']);
        self::assertSame('ONE_TIME', $lead->fresh()->business_type);
    }

    public function test_update_from_one_time_to_recurring_accepts_complete_contract_fields(): void
    {
        $lead = Lead::create([
            ...$this->leadPayload(),
            'organization_id' => $this->owner->organization_id,
            'created_by' => $this->owner->id,
        ]);

        $response = $this->putJson("/api/leads/{$lead->id}", [
            'business_type' => 'RECURRING',
            'recurring_frequency' => 'QUARTERLY',
            'recurring_amount' => 30000,
            'recurring_start_date' => '2026-10-15',
            'recurring_end_type' => 'ONGOING',
            'recurring_end_date' => '',
            'next_billing_date' => '2027-01-15',
            'billing_cycles' => 4,
            'contract_value' => 120000,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.business_type', 'RECURRING')
            ->assertJsonPath('data.recurring_frequency', 'QUARTERLY')
            ->assertJsonPath('data.recurring_start_date', '2026-10-15')
            ->assertJsonPath('data.recurring_end_date', null);

        $lead->refresh();
        self::assertSame('ONGOING', $lead->recurring_end_type);
        self::assertNull($lead->recurring_end_date);
        self::assertSame(4, $lead->billing_cycles);
    }

    public function test_market_filter_uses_selected_market_instead_of_assignee_department(): void
    {
        $international = Department::create([
            'organization_id' => $this->owner->organization_id,
            'name' => 'IT Sales International',
        ]);
        $employee = $this->createEmployee('international@example.com');
        $employee->departments()->attach($international->id);

        $created = $this->postJson('/api/leads', $this->leadPayload([
            'first_name' => 'Domestic Cross Department',
            'market_type' => 'DOMESTIC',
            'assigned_to' => $employee->id,
        ]))->assertCreated();

        $leadId = $created->json('data.id');
        $lead = Lead::findOrFail($leadId);
        self::assertSame('DOMESTIC', $lead->market_type);
        self::assertSame($international->id, $lead->department_id);

        $this->getJson('/api/leads?market_type=DOMESTIC')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $leadId);
        $this->getJson('/api/leads?market_type=INTERNATIONAL')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_employee_sees_only_their_assigned_leads_across_both_markets(): void
    {
        $employee = $this->createEmployee('employee@example.com');
        $other = $this->createEmployee('other@example.com');

        $domestic = $this->createAssignedLead($employee, 'Own Domestic', 'DOMESTIC');
        $international = $this->createAssignedLead($employee, 'Own International', 'INTERNATIONAL');
        $this->createAssignedLead($other, 'Unauthorized Domestic', 'DOMESTIC');

        Sanctum::actingAs($employee);

        $this->getJson('/api/leads')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $domestic->id])
            ->assertJsonFragment(['id' => $international->id])
            ->assertJsonMissing(['first_name' => 'Unauthorized Domestic']);
        $this->getJson('/api/leads?market_type=INTERNATIONAL')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $international->id);
        $this->getJson('/api/leads/market-counts')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.markets.0.leads_count', 1)
            ->assertJsonPath('data.markets.1.leads_count', 1);
    }

    public function test_editing_market_preserves_assignment_and_department(): void
    {
        $department = Department::create([
            'organization_id' => $this->owner->organization_id,
            'name' => 'IT Sales Domestic',
        ]);
        $employee = $this->createEmployee('domestic@example.com');
        $employee->departments()->attach($department->id);
        $lead = $this->createAssignedLead($employee, 'Market Edit', 'DOMESTIC', $department->id);

        $this->putJson("/api/leads/{$lead->id}", ['market_type' => 'INTERNATIONAL'])
            ->assertOk()
            ->assertJsonPath('data.market_type', 'INTERNATIONAL');

        $lead->refresh();
        self::assertSame($employee->id, $lead->assigned_to);
        self::assertSame($department->id, $lead->department_id);
        self::assertSame('INTERNATIONAL', $lead->market_type);
    }

    public function test_market_search_pagination_and_tenant_isolation_are_preserved(): void
    {
        $employee = $this->createEmployee('search@example.com');
        $visible = $this->createAssignedLead($employee, 'Needle Domestic', 'DOMESTIC');
        $this->createAssignedLead($employee, 'Other International', 'INTERNATIONAL');

        $otherOrganization = Organization::create([
            'name' => 'Other Tenant',
            'slug' => 'other-tenant',
            'is_active' => true,
        ]);
        Lead::create([
            ...$this->leadPayload(['first_name' => 'Needle Other Tenant', 'market_type' => 'DOMESTIC']),
            'organization_id' => $otherOrganization->id,
            'created_by' => 999,
        ]);

        $this->getJson('/api/leads?market_type=DOMESTIC&search=Needle&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonMissing(['first_name' => 'Needle Other Tenant']);
    }

    public function test_existing_client_and_phone_rules_remain_compatible_with_market_selection(): void
    {
        $client = Client::create([
            'organization_id' => $this->owner->organization_id,
            'first_name' => 'Legacy',
            'last_name' => 'Client',
            'phone' => '0674-legacy-number',
            'company' => 'Legacy Company',
        ]);

        $this->postJson('/api/leads', $this->leadPayload([
            'client_type' => 'EXISTING',
            'client_id' => $client->id,
            'first_name' => '',
            'phone' => $client->phone,
            'market_type' => 'INTERNATIONAL',
        ]))->assertCreated()
            ->assertJsonPath('data.market_type', 'INTERNATIONAL')
            ->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.phone', $client->phone);

        $this->postJson('/api/leads', $this->leadPayload([
            'first_name' => 'Invalid Phone',
            'phone' => '123-INVALID',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_active_products_and_services_are_available_to_lead_forms(): void
    {
        $product = $this->catalogueItem('product', 'PROD-1', 'CRM Licence');
        $service = $this->catalogueItem('service', 'SERV-1', 'Implementation Service');
        $this->catalogueItem('service', 'SERV-OFF', 'Inactive Service', false);

        $response = $this->getJson('/api/leads/catalogue-options')->assertOk();

        $response->assertJsonFragment(['id' => $product->id, 'type' => 'product', 'name' => 'CRM Licence']);
        $response->assertJsonFragment(['id' => $service->id, 'type' => 'service', 'name' => 'Implementation Service']);
        $response->assertJsonMissing(['code' => 'SERV-OFF']);
    }

    public function test_catalogue_selections_create_and_update_leads_with_readable_snapshots(): void
    {
        $product = $this->catalogueItem('product', 'PROD-2', 'Analytics Product');
        $service = $this->catalogueItem('service', 'SERV-2', 'Managed Service');

        $created = $this->postJson('/api/leads', $this->leadPayload([
            'catalogue_item_id' => $product->id,
            'types' => 'client supplied value is not trusted',
        ]))->assertCreated()
            ->assertJsonPath('data.types', 'Analytics Product');

        $this->postJson('/api/leads', $this->leadPayload([
            'first_name' => 'Service Prospect',
            'catalogue_item_id' => $service->id,
            'types' => 'client supplied service value is not trusted',
        ]))->assertCreated()
            ->assertJsonPath('data.types', 'Managed Service');

        $leadId = $created->json('data.id');
        $this->putJson("/api/leads/{$leadId}", [
            'catalogue_item_id' => $service->id,
            'types' => 'another untrusted value',
        ])->assertOk()
            ->assertJsonPath('data.types', 'Managed Service');

        self::assertSame('Managed Service', Lead::findOrFail($leadId)->types);
    }

    public function test_legacy_requirement_values_remain_editable_without_a_catalogue_reference(): void
    {
        $lead = $this->createAssignedLead($this->createEmployee('legacy-requirement@example.com'), 'Legacy Requirement', 'DOMESTIC');

        $this->putJson("/api/leads/{$lead->id}", [
            'types' => 'bespoke_historical_requirement',
            'notes' => 'Historical value retained.',
        ])->assertOk()
            ->assertJsonPath('data.types', 'bespoke_historical_requirement');
    }

    public function test_inactive_and_cross_tenant_catalogue_selections_are_rejected(): void
    {
        $inactive = $this->catalogueItem('product', 'PROD-OFF', 'Inactive Product', false);
        $otherOrganization = Organization::create([
            'name' => 'Catalogue Tenant',
            'slug' => 'catalogue-tenant',
            'is_active' => true,
        ]);
        $crossTenant = BillingCatalogueItem::create([
            'organization_id' => $otherOrganization->id,
            'type' => 'service',
            'code' => 'OTHER-1',
            'name' => 'Other Tenant Service',
            'prices' => ['INR' => 1000],
            'default_tax_rate' => 0,
            'is_active' => true,
            'created_by' => $this->owner->id,
        ]);

        foreach ([$inactive->id, $crossTenant->id] as $catalogueItemId) {
            $this->postJson('/api/leads', $this->leadPayload([
                'catalogue_item_id' => $catalogueItemId,
            ]))->assertUnprocessable()
                ->assertJsonValidationErrors(['catalogue_item_id']);
        }
    }

    public function test_empty_catalogue_returns_an_empty_selection_list(): void
    {
        $this->getJson('/api/leads/catalogue-options')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    /** @param array<string, mixed> $overrides */
    private function leadPayload(array $overrides = []): array
    {
        return array_merge([
            'client_type' => 'NEW',
            'business_type' => 'ONE_TIME',
            'market_type' => 'DOMESTIC',
            'first_name' => 'Mobile App Prospect',
            'source' => 'manual',
            'types' => 'mobile_app_development',
            'currency' => 'INR',
            'notes' => '',
        ], $overrides);
    }

    private function catalogueItem(string $type, string $code, string $name, bool $active = true): BillingCatalogueItem
    {
        return BillingCatalogueItem::create([
            'organization_id' => $this->owner->organization_id,
            'type' => $type,
            'code' => $code,
            'name' => $name,
            'prices' => ['INR' => 1000],
            'default_tax_rate' => 18,
            'is_active' => $active,
            'created_by' => $this->owner->id,
        ]);
    }

    private function createRecurringLead(): Lead
    {
        return Lead::create([
            ...$this->leadPayload([
                'business_type' => 'RECURRING',
                'recurring_frequency' => 'MONTHLY',
                'recurring_amount' => 10000,
                'recurring_start_date' => '2026-10-15',
                'recurring_end_type' => 'FIXED',
                'recurring_end_date' => '2027-09-15',
                'next_billing_date' => '2026-11-15',
                'billing_cycles' => 12,
                'contract_value' => 120000,
            ]),
            'organization_id' => $this->owner->organization_id,
            'created_by' => $this->owner->id,
        ]);
    }

    private function createEmployee(string $email): User
    {
        return User::forceCreate([
            'organization_id' => $this->owner->organization_id,
            'name' => strtok($email, '@'),
            'email' => $email,
            'password' => 'password',
            'role' => 'employee',
            'is_active' => true,
        ]);
    }

    private function createAssignedLead(User $employee, string $name, string $market, ?int $departmentId = null): Lead
    {
        return Lead::create([
            ...$this->leadPayload([
                'first_name' => $name,
                'market_type' => $market,
                'assigned_to' => $employee->id,
                'department_id' => $departmentId,
            ]),
            'organization_id' => $this->owner->organization_id,
            'created_by' => $this->owner->id,
        ]);
    }
}
