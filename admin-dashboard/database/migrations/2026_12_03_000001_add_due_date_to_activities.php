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
            DB::statement('ALTER TABLE activities ADD COLUMN due_date DATE NULL, ALGORITHM=INSTANT');

            return;
        }

        Schema::table('activities', fn (Blueprint $table) => $table->date('due_date')->nullable());
    }

    public function down(): void
    {
        Schema::table('activities', fn (Blueprint $table) => $table->dropColumn('due_date'));
    }
};
