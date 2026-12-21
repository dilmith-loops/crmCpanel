<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            // Marks holidays pulled from the HR system so the sync can update/remove them
            // without touching holidays added manually in the CRM.
            $table->string('external_source')->nullable()->after('description');
            $table->unsignedBigInteger('external_id')->nullable()->after('external_source');
            $table->index(['external_source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropIndex(['external_source', 'external_id']);
            $table->dropColumn(['external_source', 'external_id']);
        });
    }
};
