<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $accrualColumns = [];
        foreach ([
            'gross_amount',
            'bpjs_tk_amount',
            'bpjs_ks_amount',
            'pph21_amount',
            'other_deductions_amount',
        ] as $column) {
            if (!Schema::hasColumn('maternity_leave_accruals', $column)) {
                $accrualColumns[] = $column;
            }
        }

        if ($accrualColumns !== []) {
            Schema::table('maternity_leave_accruals', function (Blueprint $table) use ($accrualColumns): void {
                foreach ($accrualColumns as $column) {
                    $table->decimal($column, 15, 2)->default(0);
                }
            });
        }

        $settlementColumns = [];
        foreach ([
            'bpjs_tk_amount',
            'bpjs_ks_amount',
            'other_deductions_amount',
        ] as $column) {
            if (!Schema::hasColumn('maternity_leave_settlements', $column)) {
                $settlementColumns[] = $column;
            }
        }

        if ($settlementColumns !== []) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table) use ($settlementColumns): void {
                foreach ($settlementColumns as $column) {
                    $table->decimal($column, 15, 2)->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        $accrualColumns = [
            'gross_amount',
            'bpjs_tk_amount',
            'bpjs_ks_amount',
            'pph21_amount',
            'other_deductions_amount',
        ];
        $existingAccrualColumns = array_values(array_filter(
            $accrualColumns,
            fn (string $column): bool => Schema::hasColumn('maternity_leave_accruals', $column)
        ));
        if ($existingAccrualColumns !== []) {
            Schema::table('maternity_leave_accruals', function (Blueprint $table) use ($existingAccrualColumns): void {
                $table->dropColumn($existingAccrualColumns);
            });
        }

        $settlementColumns = ['bpjs_tk_amount', 'bpjs_ks_amount', 'other_deductions_amount'];
        $existingSettlementColumns = array_values(array_filter(
            $settlementColumns,
            fn (string $column): bool => Schema::hasColumn('maternity_leave_settlements', $column)
        ));
        if ($existingSettlementColumns !== []) {
            Schema::table('maternity_leave_settlements', function (Blueprint $table) use ($existingSettlementColumns): void {
                $table->dropColumn($existingSettlementColumns);
            });
        }
    }
};
