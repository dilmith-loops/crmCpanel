<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('petty_cash_requests', function (Blueprint $table) {
            $table->string('reference_number')->nullable()->change();
        });

        DB::table('petty_cash_requests')
            ->whereNotIn('status', [
                'approved',
                'iou_issued',
                'pending_settlement',
                'pending_settlement_hod',
                'settled',
            ])
            ->update(['reference_number' => null]);
    }

    public function down(): void
    {
        DB::table('petty_cash_requests')
            ->whereNull('reference_number')
            ->get(['id', 'created_at'])
            ->each(function ($row) {
                $year = date('Y', strtotime($row->created_at ?? 'now'));
                DB::table('petty_cash_requests')
                    ->where('id', $row->id)
                    ->update(['reference_number' => 'PC-' . $year . '-' . str_pad((string) $row->id, 4, '0', STR_PAD_LEFT)]);
            });

        Schema::table('petty_cash_requests', function (Blueprint $table) {
            $table->string('reference_number')->nullable(false)->change();
        });
    }
};
