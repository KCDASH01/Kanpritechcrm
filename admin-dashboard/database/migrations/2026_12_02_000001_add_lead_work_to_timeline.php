<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('lead_work_tracking_started_at')->nullable();
        });
        // Existing organizations have reliable coverage only from the rollout onward.
        DB::table('organizations')->whereNull('lead_work_tracking_started_at')
            ->update(['lead_work_tracking_started_at' => now()]);

        Schema::table('lead_timeline', function (Blueprint $table) {
            $table->string('work_type', 32)->nullable();
            $table->string('work_from_status', 32)->nullable();
            $table->string('work_to_status', 32)->nullable();
            $table->string('work_reference_type', 32)->nullable();
            $table->unsignedBigInteger('work_reference_id')->nullable();
            $table->string('work_source_key', 96)->nullable()->unique('lead_work_source_unique');
            $table->string('work_operation_key', 64)->nullable()->unique('lead_work_operation_unique');
            $table->index(['organization_id', 'user_id', 'work_type', 'created_at'], 'lead_work_actor_period');
            $table->index(['organization_id', 'lead_id', 'user_id', 'created_at', 'id'], 'lead_work_lead_actor_time');
        });
    }

    public function down(): void
    {
        Schema::table('lead_timeline', function (Blueprint $table) {
            $table->dropUnique('lead_work_source_unique');
            $table->dropUnique('lead_work_operation_unique');
            $table->dropIndex('lead_work_actor_period');
            $table->dropIndex('lead_work_lead_actor_time');
            $table->dropColumn([
                'work_type', 'work_from_status', 'work_to_status', 'work_reference_type',
                'work_reference_id', 'work_source_key', 'work_operation_key',
            ]);
        });
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('lead_work_tracking_started_at'));
    }
};
