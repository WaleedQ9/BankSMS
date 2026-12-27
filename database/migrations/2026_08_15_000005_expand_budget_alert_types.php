<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite (used by the test suite) does not support MODIFY.
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('budget_alerts', fn (Blueprint $table) => $table->string('alert_type')->change());
            return;
        }

        DB::statement("ALTER TABLE budget_alerts MODIFY alert_type ENUM('warning_80', 'exceeded_100', 'monthly_60', 'monthly_80', 'monthly_100', 'weekly_60', 'weekly_100') NOT NULL");
    }

    public function down(): void
    {
        DB::table('budget_alerts')->whereIn('alert_type', ['monthly_60', 'monthly_80', 'monthly_100', 'weekly_60', 'weekly_100'])->delete();
        DB::statement("ALTER TABLE budget_alerts MODIFY alert_type ENUM('warning_80', 'exceeded_100') NOT NULL");
    }
};
