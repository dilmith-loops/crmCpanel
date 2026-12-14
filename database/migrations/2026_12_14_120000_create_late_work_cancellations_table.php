<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Outlives the request itself, so HR can be told about deletions. No foreign key on purpose.
        Schema::create('late_work_cancellations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('request_id')->unique();
            $table->string('reference_number')->index();
            $table->string('record_type', 30);
            $table->string('reason', 20);
            $table->date('work_date')->nullable()->index();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('employee_number')->nullable();
            $table->string('employee_name')->nullable();
            $table->string('employee_email')->nullable();
            $table->timestamp('cancelled_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('late_work_cancellations');
    }
};
