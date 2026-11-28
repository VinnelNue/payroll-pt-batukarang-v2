<?php

namespace App\Services;

use App\Http\Controllers\PayrollController;
use App\Models\AttendanceRecord;
use App\Models\CompanySetting;
use App\Models\ContractHistoryLocal;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\MaternityLeaveAccrual;
use App\Models\MaternityLeaveCase;
use App\Models\Payroll;
use App\Support\ContractHistoryResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class MaternityLeaveAccrualService
{
    /**
     * Snapshot the exact net salary withheld by the source monthly payroll.
     * The net amount is distributed over the CM dates so daily accruals sum
     * exactly to payroll.maternity_hold_amount (including rounding remainders).
     */
    public function recordPayrollHoldAccruals(
        MaternityLeaveCase $case,
        array $attendanceDates,
        Payroll $payroll
    ): Collection {
        if ($case->status === 'verified') {
            return collect();
        }

        $employeeContract = $this->employeeContractFor($case);
        $histories = $this->historiesFor($employeeContract->id_contract);
        $attendanceDates = array_values(array_unique(array_map('strval', $attendanceDates)));
        $validDates = [];

        foreach ($attendanceDates as $dateString) {
            try {
                $date = Carbon::parse($dateString)->startOfDay();
            } catch (\Throwable) {
                continue;
            }

            if (
                !$date->isSunday()
                && $case->containsDate($date)
                && $date->format('Y-m') === $payroll->period_month
            ) {
                $validDates[] = $date->toDateString();
            }
        }

        $validDates = array_values(array_unique($validDates));
        sort($validDates);

        $periodStart = Carbon::createFromFormat('Y-m-d', $payroll->period_month . '-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $staleQuery = MaternityLeaveAccrual::query()
            ->where('maternity_case_id', $case->id)
            ->whereBetween('attendance_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->whereNull('settlement_id');
        if ($validDates !== []) {
            $staleQuery->whereNotIn('attendance_date', $validDates);
        }
        $staleQuery->delete();

        if ($validDates === []) {
            return collect();
        }

        $count = count($validDates);
        $standardWorkDays = max(1, (int) ($payroll->standard_work_days ?: $this->standardWorkDaysForPeriod($periodStart)));
        $denominator = max($standardWorkDays, $count);
        $ratio = min(1, $count / $denominator);

        $grossTotal = round((float) $payroll->gross_salary * $ratio, 2);
        $bpjsTkTotal = round((float) $payroll->bpjs_tk_deduction * $ratio, 2);
        $bpjsKsTotal = round((float) $payroll->bpjs_ks_deduction * $ratio, 2);
        $pph21Total = round((float) $payroll->pph21_deduction * $ratio, 2);
        $otherDeductionsTotal = round((
            (float) $payroll->cash_advance
            + (float) $payroll->previous_gantungan_deduction
            + (float) $payroll->other_deductions
        ) * $ratio, 2);
        // This amount is already net of the source payroll's normal deductions.
        $netTotal = round((float) $payroll->maternity_hold_amount, 2);

        $dailyGross = $this->distribute($grossTotal, $count);
        $dailyBpjsTk = $this->distribute($bpjsTkTotal, $count);
        $dailyBpjsKs = $this->distribute($bpjsKsTotal, $count);
        $dailyPph21 = $this->distribute($pph21Total, $count);
        $dailyOtherDeductions = $this->distribute($otherDeductionsTotal, $count);
        $dailyNet = $this->distribute($netTotal, $count);

        $result = collect();
        foreach ($validDates as $index => $dateString) {
            $date = Carbon::parse($dateString)->startOfDay();
            $history = ContractHistoryResolver::uniqueForDate($histories, $date);
            if (!$history) {
                throw $this->historyError($histories, $date);
            }

            $result->push($this->saveSnapshot(
                $case,
                $date,
                $history,
                $standardWorkDays,
                (int) $payroll->id_payroll,
                (float) $payroll->basic_salary,
                (float) $payroll->allowance,
                [
                    'gross_amount' => $dailyGross[$index],
                    'bpjs_tk_amount' => $dailyBpjsTk[$index],
                    'bpjs_ks_amount' => $dailyBpjsKs[$index],
                    'pph21_amount' => $dailyPph21[$index],
                    'other_deductions_amount' => $dailyOtherDeductions[$index],
                    'amount' => $dailyNet[$index],
                ]
            ));
        }

        return $result;
    }

    /**
     * Create net accrual snapshots for earned CM days that had no monthly
     * payroll row when HRD verified. Later payrolls subtract the exact net
     * accrual so the same CM entitlement cannot be paid twice.
     */
    public function accrueThroughVerification(
        MaternityLeaveCase $case,
        CarbonInterface $verifiedAt
    ): Collection {
        $employeeContract = $this->employeeContractFor($case);
        $histories = $this->historiesFor($employeeContract->id_contract);
        $employee = Employee::query()->findOrFail($case->employee_id);

        $lastEarnedDate = Carbon::parse($verifiedAt)->startOfDay()->subDay();
        $firstDate = Carbon::parse($case->leave_start_date)->startOfDay();

        if ($lastEarnedDate->lt($firstDate)) {
            return collect();
        }

        $attendanceRows = AttendanceRecord::query()
            ->where('employee_id', $case->employee_id)
            ->whereDate('attendance_date', '>=', $firstDate->toDateString())
            ->whereDate('attendance_date', '<=', $lastEarnedDate->toDateString())
            ->get(['id', 'employee_id', 'attendance_date', 'status'])
            ->keyBy(fn (AttendanceRecord $row) => Carbon::parse($row->attendance_date)->toDateString());

        $months = [];
        $expectedDates = [];
        for ($date = $firstDate->copy(); $date->lte($lastEarnedDate); $date->addDay()) {
            if (!$date->isSunday() && $case->containsDate($date)) {
                $dateString = $date->toDateString();
                $expectedDates[] = $dateString;
                $months[$date->format('Y-m')] = true;
            }
        }

        $datesByMonth = [];
        foreach ($expectedDates as $dateString) {
            $month = substr($dateString, 0, 7);
            $datesByMonth[$month][] = $dateString;
        }

        $payrollsByPeriod = Payroll::query()
            ->where('employee_id', $case->employee_id)
            ->whereIn('period_month', array_keys($months))
            ->get()
            ->keyBy('period_month');

        $result = collect();
        foreach ($expectedDates as $dateString) {
            $date = Carbon::parse($dateString)->startOfDay();
            $attendance = $attendanceRows->get($dateString);
            $period = $date->format('Y-m');
            $periodPayroll = $payrollsByPeriod->get($period);
            $existing = MaternityLeaveAccrual::query()
                ->where('maternity_case_id', $case->id)
                ->whereDate('attendance_date', $dateString)
                ->first();

            if ($existing) {
                // The first daily snapshot is immutable once captured.
                $result->push($existing);
                continue;
            }

            if ($periodPayroll) {
                $savedAt = $periodPayroll->updated_at
                    ? Carbon::parse($periodPayroll->updated_at)->startOfDay()
                    : null;
                $payrollHasLegacyHold = (float) ($periodPayroll->maternity_hold_days ?? 0) > 0
                    || (float) ($periodPayroll->maternity_hold_amount ?? 0) > 0;

                if ($savedAt && $date->lt($savedAt) && $payrollHasLegacyHold) {
                    throw ValidationException::withMessages([
                        'maternity_case' => sprintf(
                            'Payroll %s memiliki penahanan CM agregat tetapi snapshot harian tanggal %s tidak ditemukan. Proses ulang payroll periode tersebut dengan patch net CM sebelum HRD memverifikasi agar nominal settlement tepat.',
                            $period,
                            $date->format('d/m/Y')
                        ),
                    ]);
                }

                // A monthly payroll already exists. Without a source hold
                // snapshot, this date remains in that payroll and is not settled.
                continue;
            }

            if (!$attendance || strtoupper((string) $attendance->status) !== 'CM') {
                throw ValidationException::withMessages([
                    'maternity_case' => sprintf(
                        'Record absensi CM tanggal %s belum tersedia. Sinkronkan jadwal CM sebelum verifikasi agar settlement tidak kurang bayar.',
                        $date->format('d/m/Y')
                    ),
                ]);
            }

            $history = ContractHistoryResolver::uniqueForDate($histories, $date);
            if (!$history) {
                throw $this->historyError($histories, $date);
            }

            $standardWorkDays = $this->standardWorkDaysForPeriod($date);
            $denominator = max($standardWorkDays, count($datesByMonth[$period] ?? []));
            $components = app(PayrollController::class)->estimateMaternityMonthlyComponents(
                $employee,
                $history,
                $period
            );

            $dailyAmounts = [
                'gross_amount' => round($components['gross_amount'] / $denominator, 2),
                'bpjs_tk_amount' => round($components['bpjs_tk_amount'] / $denominator, 2),
                'bpjs_ks_amount' => round($components['bpjs_ks_amount'] / $denominator, 2),
                'pph21_amount' => round($components['pph21_amount'] / $denominator, 2),
                'other_deductions_amount' => round((float) ($components['other_deductions_amount'] ?? 0) / $denominator, 2),
                'amount' => round($components['net_amount'] / $denominator, 2),
            ];

            $result->push($this->saveSnapshot(
                $case,
                $date,
                $history,
                $standardWorkDays,
                null,
                (float) $history->basic_salary,
                null,
                $dailyAmounts
            ));
        }

        return $result->sortBy('attendance_date')->values();
    }

    private function saveSnapshot(
        MaternityLeaveCase $case,
        Carbon $date,
        mixed $history,
        int $standardWorkDays,
        ?int $payrollId,
        ?float $basicSalaryOverride = null,
        ?float $allowanceOverride = null,
        array $amounts = []
    ): MaternityLeaveAccrual {
        $standardWorkDays = in_array($standardWorkDays, [26, 27], true)
            ? $standardWorkDays
            : 26;

        $basicSalary = round($basicSalaryOverride ?? (float) $history->basic_salary, 2);
        $level = (int) ($history->level ?? 0);
        $allowance = $allowanceOverride !== null
            ? round($allowanceOverride, 2)
            : ($basicSalary > 0 && $level > 0
                ? round($basicSalary * ($level * 0.02), 2)
                : 0.0);

        $netAmount = round((float) ($amounts['amount'] ?? 0), 2);
        $accrual = MaternityLeaveAccrual::query()->firstOrNew([
            'maternity_case_id' => $case->id,
            'attendance_date' => $date->toDateString(),
        ]);

        if ($accrual->exists && $accrual->settlement_id) {
            return $accrual;
        }

        $accrual->fill([
            'employee_id' => $case->employee_id,
            'contract_history_id' => $history->id_contract_history,
            'standard_work_days' => $standardWorkDays,
            'basic_salary' => $basicSalary,
            'allowance' => $allowance,
            'daily_rate' => $netAmount,
            'gross_amount' => round((float) ($amounts['gross_amount'] ?? 0), 2),
            'bpjs_tk_amount' => round((float) ($amounts['bpjs_tk_amount'] ?? 0), 2),
            'bpjs_ks_amount' => round((float) ($amounts['bpjs_ks_amount'] ?? 0), 2),
            'pph21_amount' => round((float) ($amounts['pph21_amount'] ?? 0), 2),
            'other_deductions_amount' => round((float) ($amounts['other_deductions_amount'] ?? 0), 2),
            'amount' => $netAmount,
            'payroll_id' => $payrollId,
            'status' => 'accrued',
        ]);
        $accrual->save();

        return $accrual;
    }

    private function distribute(float $total, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $total = round($total, 2);
        $base = round($total / $count, 2);
        $values = array_fill(0, $count, $base);
        $values[$count - 1] = round($total - ($base * ($count - 1)), 2);

        return $values;
    }

    private function employeeContractFor(MaternityLeaveCase $case): EmployeeContract
    {
        $employeeContract = EmployeeContract::query()
            ->where('employee_id', $case->employee_id)
            ->first();

        if (!$employeeContract) {
            throw ValidationException::withMessages([
                'maternity_case' => 'Karyawan belum memiliki master kontrak. Settlement CM tidak dapat dihitung.',
            ]);
        }

        return $employeeContract;
    }

    private function historiesFor(int $contractId): Collection
    {
        return ContractHistoryLocal::query()
            ->where('contract_id', $contractId)
            ->orderBy('start_date')
            ->orderBy('id_contract_history')
            ->get();
    }

    private function standardWorkDaysForPeriod(Carbon $date): int
    {
        $savedDays = Payroll::query()
            ->where('period_month', $date->format('Y-m'))
            ->whereIn('standard_work_days', [26, 27])
            ->orderByDesc('id_payroll')
            ->value('standard_work_days');

        if ($savedDays !== null) {
            return (int) $savedDays;
        }

        $configured = (int) CompanySetting::get('standard_work_days', 26);

        return in_array($configured, [26, 27], true) ? $configured : 26;
    }

    private function historyError(Collection $histories, Carbon $date): ValidationException
    {
        $coverage = ContractHistoryResolver::statusOnDate($histories, $date);

        return ValidationException::withMessages([
            'maternity_case' => sprintf(
                'Histori kontrak tanggal %s berstatus %s (tidak ada tepat satu histori yang berlaku). Perbaiki Contract History sebelum verifikasi CM.',
                $date->format('d/m/Y'),
                $coverage
            ),
        ]);
    }
}
