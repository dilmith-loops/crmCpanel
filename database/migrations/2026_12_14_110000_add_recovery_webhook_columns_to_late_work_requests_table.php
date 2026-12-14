<?php

use App\Services\LieuLeaveWebhookService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('late_work_requests', function (Blueprint $table) {
            // Policy bracket last delivered to the HR webhook as a late work recovery.
            $table->string('recovery_webhook_key', 20)->nullable();
            $table->timestamp('recovery_webhook_at')->nullable();
            // Lieu entitlement last delivered to the HR webhook (none, half, full, one_and_half).
            $table->string('lieu_webhook_key', 20)->nullable();
            $table->timestamp('lieu_webhook_at')->nullable();
        });

        // Lieu leave used to be sent on approval from the requested hours. Record those as
        // delivered, so HR gets corrections rather than a second entitlement.
        if (app(LieuLeaveWebhookService::class)->getWebhookUrl()) {
            DB::table('late_work_requests')
                ->where('status', 'approved')
                ->whereNotNull('lieu')
                ->update(['lieu_webhook_key' => DB::raw('lieu'), 'lieu_webhook_at' => DB::raw('decided_at')]);
        }
    }

    public function down(): void
    {
        Schema::table('late_work_requests', function (Blueprint $table) {
            $table->dropColumn(['recovery_webhook_key', 'recovery_webhook_at', 'lieu_webhook_key', 'lieu_webhook_at']);
        });
    }
};
