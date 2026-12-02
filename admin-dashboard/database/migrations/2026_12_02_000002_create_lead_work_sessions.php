<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_work_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->json('filters');
            $table->string('preferred_sort', 32)->nullable();
            $table->string('state', 16)->default('active');
            $table->unsignedBigInteger('starting_event_id')->default(0);
            $table->unsignedBigInteger('starting_lead_id')->default(0);
            $table->unsignedInteger('cursor')->default(1);
            $table->unsignedBigInteger('revision')->default(1);
            $table->uuid('last_command')->nullable();
            $table->timestamp('started_at');
            $table->timestamps();
            $table->unique(['organization_id', 'user_id']);
        });
        Schema::create('lead_work_session_items', function (Blueprint $table) {
            $table->foreignId('session_id')->constrained('lead_work_sessions')->cascadeOnDelete();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedInteger('position');
            $table->primary(['session_id', 'lead_id']);
            $table->unique(['session_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_work_session_items');
        Schema::dropIfExists('lead_work_sessions');
    }
};
