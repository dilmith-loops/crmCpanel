<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('late_work_requests', function (Blueprint $table) {
            // Policy bracket last emailed to staff (normal, 10am, 11am, half, full), from the real clock-out.
            $table->string('report_notified_key', 20)->nullable();
            $table->timestamp('report_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('late_work_requests', function (Blueprint $table) {
            $table->dropColumn(['report_notified_key', 'report_notified_at']);
        });
    }
};
