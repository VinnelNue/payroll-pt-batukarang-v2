<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('maternity_leave_settlements', 'payment_scheduled_by')) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table): void {
                $table->unsignedBigInteger('payment_scheduled_by')->nullable()->after('planned_payment_date');
            });
        }

        if (!Schema::hasColumn('maternity_leave_settlements', 'payment_scheduled_at')) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table): void {
                $table->timestamp('payment_scheduled_at')->nullable()->after('payment_scheduled_by');
            });
        }

        // Use a stable name so rollback remains predictable.
        if (Schema::hasColumn('maternity_leave_settlements', 'payment_scheduled_by')) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table): void {
                $table->foreign('payment_scheduled_by', 'mls_payment_scheduled_by_fk')
                    ->references('id')->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('maternity_leave_settlements', 'payment_scheduled_by')) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table): void {
                $table->dropForeign('mls_payment_scheduled_by_fk');
                $table->dropColumn('payment_scheduled_by');
            });
        }

        if (Schema::hasColumn('maternity_leave_settlements', 'payment_scheduled_at')) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table): void {
                $table->dropColumn('payment_scheduled_at');
            });
        }
    }
};
