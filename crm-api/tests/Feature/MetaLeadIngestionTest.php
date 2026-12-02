<?php

namespace Tests\Feature;

use App\Jobs\RetrieveMetaLead;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\LeadIntegrationSetting;
use App\Models\LeadTimeline;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use App\Services\LeadIntegrations\IntegrationLeadService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaLeadIngestionTest extends TestCase
{
    public function test_meta_lead_without_currency_uses_the_schema_default_and_does_not_record_attendance(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', function ($value, ...$choices) {
            $index = array_search($value, $choices, true);

            return $index === false ? 0 : $index + 1;
        }, -1);
        $this->artisan('migrate', [
            '--path' => dirname(__DIR__, 3).'/admin-dashboard/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('M', 32)), 'services.meta.graph_version' => 'v-test']);
        $this->app->forgetInstance('encrypter');

        $org = Organization::create(['name' => 'Meta Test', 'slug' => 'meta-test', 'is_active' => true]);
        $owner = User::create([
            'organization_id' => $org->id, 'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'fixture', 'role' => 'owner', 'is_active' => true,
        ]);
        Subscription::create([
            'organization_id' => $org->id, 'user_id' => $owner->id,
            'plan' => 'enterprise', 'status' => 'active', 'is_active' => true,
        ]);
        LeadIntegrationSetting::create([
            'organization_id' => $org->id, 'default_owner_id' => $owner->id,
            'meta_enabled' => true, 'auto_import_enabled' => true,
        ]);
        $connection = IntegrationConnection::create([
            'organization_id' => $org->id, 'connected_by' => $owner->id, 'provider' => 'meta',
            'name' => 'Test connection', 'status' => 'active', 'external_account_id' => 'test-page',
            'access_token' => 'test-token',
        ]);
        $event = IntegrationEvent::create([
            'organization_id' => $org->id, 'connection_id' => $connection->id, 'provider' => 'meta',
            'external_event_id' => 'test-lead', 'event_type' => 'leadgen', 'status' => 'pending',
            'payload' => ['leadgen_id' => 'test-lead'],
        ]);
        $fields = [
            'full_name' => 'Lead Example', 'email' => 'lead@example.test', 'service_type' => 'Website Development',
            'country' => 'India', 'client_type' => 'NEW', 'business_type' => 'ONE_TIME', 'market_type' => 'DOMESTIC',
        ];
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/v-test/test-lead*' => Http::response([
            'id' => 'test-lead', 'created_time' => now()->toIso8601String(),
            'field_data' => array_map(fn ($name, $value) => ['name' => $name, 'values' => [$value]], array_keys($fields), array_values($fields)),
        ])]);

        $job = new RetrieveMetaLead($event->id);
        $job->handle(app(IntegrationLeadService::class));
        $job->handle(app(IntegrationLeadService::class));

        $event->refresh();
        self::assertSame('imported', $event->status);
        self::assertSame('INR', $event->lead->currency);
        self::assertSame('meta_ad', $event->lead->source);
        self::assertFalse(LeadTimeline::where('lead_id', $event->lead_id)->whereNotNull('work_type')->exists());
        $this->assertDatabaseCount('leads', 1);
        Http::assertSentCount(1);
    }
}
