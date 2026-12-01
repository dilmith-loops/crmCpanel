<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crm_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('attendance_user_id', 64)->index();
            $table->string('employee_name')->nullable();
            $table->date('attendance_date')->index();
            $table->string('day_type', 100)->nullable();
            $table->string('pr_ab', 32)->nullable();
            $table->string('clock_in', 16)->nullable();
            $table->string('clock_out', 16)->nullable();
            $table->string('clock_in_2', 16)->nullable();
            $table->string('clock_out_2', 16)->nullable();
            $table->string('late_duration', 16)->nullable();
            $table->string('event', 100)->nullable();
            $table->unsignedBigInteger('webhook_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['attendance_user_id', 'attendance_date'], 'attendance_logs_user_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_logs');
    }
};
