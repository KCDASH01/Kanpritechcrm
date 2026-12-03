<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE activities ADD INDEX activities_lead_follow_up_due (organization_id, subject_id, is_done, deleted_at, due_at), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('activities', function (Blueprint $table) {
            $table->index(['organization_id', 'subject_id', 'is_done', 'deleted_at', 'due_at'], 'activities_lead_follow_up_due');
        });
    }

    public function down(): void
    {
        Schema::table('activities', fn (Blueprint $table) => $table->dropIndex('activities_lead_follow_up_due'));
    }
};
