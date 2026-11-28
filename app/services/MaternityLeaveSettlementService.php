<?php

namespace App\Services;

use App\Models\MaternityLeaveAccrual;
use App\Models\MaternityLeaveCase;
use App\Models\MaternityLeaveSettlement;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class MaternityLeaveSettlementService
{
    public function __construct(
        private readonly MaternityLeaveAccrualService $accrualService
    ) {
    }

    /**
     * Called in the same transaction as HRD verification. One pending
     * settlement is created immediately, but it is not marked paid until
     * Finance confirms the actual bank transfer.
     *
     * Accrual.amount is NET salary after source-month BPJS/PPh21 allocation.
     * Consequently this service must never calculate or deduct a second tax.
     */
    public function createForVerifiedCase(
        MaternityLeaveCase $case,
        CarbonInterface $verifiedAt
    ): MaternityLeaveSettlement {
        $existing = MaternityLeaveSettlement::query()
            ->where('maternity_case_id', $case->id)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'maternity_case' => 'Settlement untuk kasus CM ini sudah pernah dibuat. Tidak boleh membuat settlement kedua.',
            ]);
        }

        $accruals = $this->accrualService->accrueThroughVerification($case, $verifiedAt);
        $gross = round((float) $accruals->sum('gross_amount'), 2);
        $bpjsTk = round((float) $accruals->sum('bpjs_tk_amount'), 2);
        $bpjsKs = round((float) $accruals->sum('bpjs_ks_amount'), 2);
        $pph21 = round((float) $accruals->sum('pph21_amount'), 2);
        $otherDeductions = round((float) $accruals->sum('other_deductions_amount'), 2);
        $net = round((float) $accruals->sum('amount'), 2);

        $settlement = MaternityLeaveSettlement::query()->create([
            'maternity_case_id' => $case->id,
            'employee_id' => $case->employee_id,
            'status' => $net > 0 ? 'pending' : 'no_balance',
            'gross_amount' => $gross,
            'bpjs_tk_amount' => $bpjsTk,
            'bpjs_ks_amount' => $bpjsKs,
            'pph21_amount' => $pph21,
            'other_deductions_amount' => $otherDeductions,
            'net_amount' => $net,
            'taxable_gross_basis' => $gross,
            'notes' => $net > 0
                ? 'Saldo settlement merupakan akumulasi gaji bersih CM. BPJS dan PPh21 telah dialokasikan pada payroll sumber (atau estimasi sumber untuk bulan tanpa payroll) dan tidak dipotong ulang saat transfer.'
                : 'Tidak ada saldo neto CM yang perlu dibayar melalui settlement.',
        ]);

        if ($accruals->isNotEmpty() && $net > 0) {
            MaternityLeaveAccrual::query()
                ->whereIn('id', $accruals->pluck('id'))
                ->whereNull('settlement_id')
                ->update([
                    'settlement_id' => $settlement->id,
                    'status' => 'settlement_pending',
                    'updated_at' => now(),
                ]);
        }

        // A zero-balance case has no bank transfer. Keep released_at NULL;
        // that timestamp is reserved for Finance's actual payment confirmation.

        return $settlement->fresh();
    }

    /**
     * Finance preview confirms the already-net source-month breakdown.
     * Payment date is recorded for audit only; no new PPh21 is computed.
     *
     * @return array{gross_amount:float,bpjs_tk_amount:float,bpjs_ks_amount:float,pph21_amount:float,other_deductions_amount:float,net_amount:float,tax_period:?string,taxable_gross_basis:float,ter_rate:?float}
     */
    public function calculateTaxPreview(
        MaternityLeaveSettlement $settlement,
        CarbonInterface $paymentDate
    ): array {
        if ($settlement->status !== 'pending') {
            throw ValidationException::withMessages([
                'settlement' => 'Hanya settlement berstatus pending yang dapat divalidasi Keuangan.',
            ]);
        }

        $accruals = $settlement->accruals()->get([
            'gross_amount',
            'bpjs_tk_amount',
            'bpjs_ks_amount',
            'pph21_amount',
            'other_deductions_amount',
            'amount',
        ]);

        return [
            'gross_amount' => round((float) $accruals->sum('gross_amount'), 2),
            'bpjs_tk_amount' => round((float) $accruals->sum('bpjs_tk_amount'), 2),
            'bpjs_ks_amount' => round((float) $accruals->sum('bpjs_ks_amount'), 2),
            'pph21_amount' => round((float) $accruals->sum('pph21_amount'), 2),
            'other_deductions_amount' => round((float) $accruals->sum('other_deductions_amount'), 2),
            'net_amount' => round((float) $accruals->sum('amount'), 2),
            'tax_period' => null,
            'taxable_gross_basis' => round((float) $accruals->sum('gross_amount'), 2),
            'ter_rate' => null,
        ];
    }

    public function markAccrualsPaid(MaternityLeaveSettlement $settlement): void
    {
        MaternityLeaveAccrual::query()
            ->where('settlement_id', $settlement->id)
            ->update([
                'status' => 'paid',
                'updated_at' => now(),
            ]);
    }
}
