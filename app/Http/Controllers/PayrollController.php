<?php

namespace App\Http\Controllers;

use App\Imports\AttendanceImport;
use App\Imports\PayrollCalendarAttendanceImport;
use App\Exports\PayrollLocalExport;
use App\Mail\SalarySlipMail;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\AttendanceRecord;
use App\Models\FingerprintLog;
use App\Models\Holiday;
use App\Models\MaternityLeaveCase;
use App\Models\MaternityLeaveAccrual;
use App\Models\MaternityLeaveSettlement;
use App\Models\EmployeeContract;
use App\Models\ContractHistoryLocal;
use App\Services\MaternityLeaveScheduleService;
use App\Services\MaternityLeaveAccrualService;
use App\Support\AttendanceEmployeeScope;
use App\Support\ContractHistoryResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use App\Jobs\SendLocalSalarySlipEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;
use ZipArchive;

class PayrollController extends Controller
{
    private const FINANCE_ROLES = [
        'manager_keuangan',
        'super_admin',
    ];

    private const HEAD_HRD_ROLES = [
        'head_hrd',
        'kepala_hrd',
    ];

    private const HRD_ROLE = 'hrd';

    private const ATTENDANCE_ACCESS_ROLES = [
        'manager_keuangan',
        'super_admin',
        'head_hrd',
        'kepala_hrd',
        'hrd',
    ];

    private const DEFAULT_CUTOFF_DAY = 26;
    private const MIN_CUTOFF_DAY = 20;
    private const MAX_CUTOFF_DAY = 28;

    private const DEFAULT_STANDARD_WORK_DAYS = 26;
    // Payroll's existing Sunday-overtime rule divides a normal daily wage by 7.
    // Use the same normal paid-hours unit for mid-month Contract History proration.
    private const NORMAL_PAID_HOURS_PER_WORKDAY = 7.0;
    private const DEFAULT_OVERTIME_RATE = 20000;

    private const ATTENDANCE_STATUSES = [
        'H',
        'H0.5',
        'A',
        'I',
        'SKD',
        'S',
        'C',
        'CM',
        'M/HB',
        'HB',
    ];

    // ============================================================
    // ROLE HELPERS
    // ============================================================

    private function userRole(): string
    {
        return (string) (Auth::user()->role ?? '');
    }

    /**
     * Attendance screens share the same employee/attendance/payroll tables.
     * Only the visible and submitted employee set changes by route.
     */
    private function attendanceScope(Request $request): string
    {
        return $request->routeIs('payrolls.security.*') ? 'security' : 'local';
    }

    private function isFinanceRole(): bool
    {
        return in_array(
            $this->userRole(),
            self::FINANCE_ROLES,
            true
        );
    }

    private function isHeadHrdRole(): bool
    {
        return in_array(
            $this->userRole(),
            self::HEAD_HRD_ROLES,
            true
        );
    }

    private function canImportAttendance(): bool
    {
        return in_array(
            $this->userRole(),
            self::ATTENDANCE_ACCESS_ROLES,
            true
        );
    }

    private function canExportExcel(): bool
    {
        return in_array(
            $this->userRole(),
            self::ATTENDANCE_ACCESS_ROLES,
            true
        );
    }

    private function canManageCutoff(): bool
    {
        return $this->isFinanceRole() || $this->isHeadHrdRole();
    }

    private function canEditFinancial(): bool
    {
        return $this->isFinanceRole();
    }

    private function canViewFinancial(Employee $employee): bool
    {
        if ($this->isFinanceRole()) {
            return true;
        }

        if (!$this->isHeadHrdRole()) {
            return false;
        }

        $level = $employee->contract?->currentHistory?->level;

        /*
         * Head HRD:
         * Level 1-13  = data finansial terlihat
         * Level 14+    = data finansial disembunyikan
         */
        return $level !== null
            && (int) $level <= 13;
    }

    private function canViewFinancialFromLevel(?int $level): bool
    {
        if ($this->isFinanceRole()) {
            return true;
        }

        return $this->isHeadHrdRole()
            && $level !== null
            && (int) $level <= 13;
    }

    // ============================================================
    // MASTER SETTINGS
    // ============================================================

    private function standardWorkDays(): float
    {
        $configuredDays = (int) CompanySetting::get(
            'standard_work_days',
            self::DEFAULT_STANDARD_WORK_DAYS
        );

        return in_array($configuredDays, [26, 27], true)
            ? (float) $configuredDays
            : (float) self::DEFAULT_STANDARD_WORK_DAYS;
    }

    private function periodStandardWorkDays(string $period): float
    {
        $savedDays = Payroll::query()
            ->where('period_month', $period)
            ->whereIn('standard_work_days', [26, 27])
            ->orderByDesc('id_payroll')
            ->value('standard_work_days');

        return $savedDays !== null
            ? (float) $savedDays
            : $this->standardWorkDays();
    }

    private function overtimeRate(): float
    {
        return (float) CompanySetting::get(
            'overtime_hour_rate',
            self::DEFAULT_OVERTIME_RATE
        );
    }

    /**
     * Normalize overtime entries keyed by YYYY-MM-DD.
     * Only Sundays inside the selected payroll period are accepted.
     */
    private function normalizeSundayOvertimeDetails(array $entries, string $period): array
    {
        $normalized = [];

        foreach ($entries as $dateKey => $rawHours) {
            $dateKey = (string) $dateKey;

            if (
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateKey)
                || !is_numeric($rawHours)
            ) {
                continue;
            }

            try {
                $date = Carbon::createFromFormat('!Y-m-d', $dateKey);
            } catch (\Throwable) {
                continue;
            }

            if (
                !$date
                || $date->format('Y-m-d') !== $dateKey
                || $date->format('Y-m') !== $period
                || !$date->isSunday()
            ) {
                continue;
            }

            $hours = round((float) $rawHours, 1);

            if ($hours <= 0 || $hours > 24) {
                continue;
            }

            $normalized[$dateKey] = $hours;
        }

        ksort($normalized);

        return $normalized;
    }

    private function calculateAllowance($contract): float
    {
        if (!$contract) {
            return 0.0;
        }

        $basicSalary =
            (float) ($contract->basic_salary ?? 0);

        $level =
            (int) ($contract->level ?? 0);

        if ($basicSalary <= 0 || $level <= 0) {
            return 0.0;
        }

        return round(
            $basicSalary * ($level * 0.02),
            2
        );
    }

    /**
     * Tax uses the latest effective segment for PTKP/TER/exit metadata, but
     * annualization must retain the beginning of the employee's employment
     * episode. A mid-year salary or level change must not reset the PPh21
     * start month to the effective date of that change.
     */
    private function payrollTaxContractContext(iterable $histories, $latestHistory, string $period): mixed
    {
        if (!$latestHistory) {
            return null;
        }

        $context = clone $latestHistory;
        $periodStart = Carbon::createFromFormat('!Y-m-d', $period . '-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $allHistories = collect($histories)
            ->filter(static function ($history) use ($periodEnd): bool {
                return !empty($history->start_date)
                    && Carbon::parse($history->start_date)->startOfDay()->lte($periodEnd);
            })
            ->sortBy(static fn ($history) => (string) $history->start_date)
            ->values();

        // If there was a completed termination before this payroll month,
        // start a new tax episode from the first history after that exit.
        // Otherwise a salary/level change inside the same employment episode
        // must not reset the employee's annualized PPh21 start month.
        $priorTermination = $allHistories
            ->filter(static function ($history) use ($periodStart): bool {
                if (!ContractHistoryResolver::isTerminationType((string) ($history->employment_type ?? ''))) {
                    return false;
                }
                $effectiveEnd = ContractHistoryResolver::effectiveEnd($history);
                return $effectiveEnd !== null && $effectiveEnd->lt($periodStart);
            })
            ->sortBy(static fn ($history) => ContractHistoryResolver::effectiveEnd($history)?->toDateString() ?? '')
            ->last();

        $episodeHistories = $allHistories;
        if ($priorTermination) {
            $terminationEnd = ContractHistoryResolver::effectiveEnd($priorTermination);
            $episodeHistories = $allHistories
                ->filter(static function ($history) use ($terminationEnd): bool {
                    return $terminationEnd
                        && Carbon::parse($history->start_date)->startOfDay()->gt($terminationEnd);
                })
                ->values();
        }

        $firstHistoryInEpisode = $episodeHistories->first();
        if ($firstHistoryInEpisode) {
            $context->setAttribute('start_date', $firstHistoryInEpisode->start_date);
        }

        return $context;
    }

    private function normalizeCutoffDay(mixed $value): int
    {
        $cutoffDay = (int) $value;

        if (
            $cutoffDay < self::MIN_CUTOFF_DAY
            ||
            $cutoffDay > self::MAX_CUTOFF_DAY
        ) {
            return self::DEFAULT_CUTOFF_DAY;
        }

        return $cutoffDay;
    }

    private function defaultCutoffDay(): int
    {
        return $this->normalizeCutoffDay(
            CompanySetting::get(
                'attendance_cutoff_day',
                self::DEFAULT_CUTOFF_DAY
            )
        );
    }

    private function getPeriodCutoffDay(string $period): int
    {
        /*
         * PRIORITAS CUT-OFF:
         *
         * 1. cutoff_day yang sudah tersimpan pada payroll periode
         * 2. CompanySetting khusus periode: attendance_cutoff_day:{period}
         * 3. CompanySetting global attendance_cutoff_day sebagai default
         *
         * Dengan pola ini setiap periode benar-benar independen:
         *
         * Juli     = 26
         * Agustus  = 24
         * September = 27
         *
         * Selama nilainya berada pada 20-28.
         */
        $periodCutoff =
            Payroll::query()
                ->where(
                    'period_month',
                    $period
                )
                ->whereBetween(
                    'cutoff_day',
                    [
                        self::MIN_CUTOFF_DAY,
                        self::MAX_CUTOFF_DAY,
                    ]
                )
                ->orderByDesc('id_payroll')
                ->value('cutoff_day');

        if ($periodCutoff !== null) {
            return $this->normalizeCutoffDay(
                $periodCutoff
            );
        }

        $periodSettingKey =
            'attendance_cutoff_day:' . $period;

        $periodSetting =
            CompanySetting::get(
                $periodSettingKey,
                null
            );

        if ($periodSetting !== null) {
            return $this->normalizeCutoffDay(
                $periodSetting
            );
        }

        return $this->defaultCutoffDay();
    }

    // ============================================================
    // INDEX
    // ============================================================

    public function index(Request $request)
    {
        $period = $request->get(
            'period',
            date('Y-m')
        );

        $request->validate([
            'period' => [
                'nullable',
                'date_format:Y-m',
            ],
        ]);

        $employeesQuery = Employee::with([
            'contract.currentHistory',
            'contract.histories',
        ]);
        AttendanceEmployeeScope::applyPeriodEligibility($employeesQuery, $period);
        $employees = $employeesQuery->get();

        $payrollCollection = Payroll::with([
            'employee.contract.currentHistory',
            'employee.contract.histories',
        ])
            ->where(
                'period_month',
                $period
            )
            ->get();

        $payrollByEmployee =
            $payrollCollection->keyBy(
                'employee_id'
            );

        $payrolls = $employees
            ->map(function ($employee) use (
                $payrollByEmployee
            ) {
                return $payrollByEmployee->get(
                    $employee->id_employee
                );
            })
            ->filter()
            ->values();

        // Historical payroll listing views may read employee.contract.currentHistory.
        // Rebind that relation in memory to the selected period; never change the
        // database pointer that represents today's current contract.
        $payrolls->each(function ($payroll) use ($period): void {
            $employee = $payroll->employee;
            $contract = $employee?->contract;
            if (!$employee || !$contract) {
                return;
            }

            $periodHistory = ContractHistoryResolver::forPeriod(
                $contract->histories ?? collect(),
                $period
            );
            $contract->setRelation('currentHistory', $periodHistory);
            $employee->setRelation('activeContract', $contract);
        });

        $payrollsByDepartment =
            $payrolls->groupBy(function ($payroll) use ($period) {
                $histories = $payroll->employee?->contract?->histories ?? collect();
                $resolution = ContractHistoryResolver::forPayrollPeriod($histories, $period);
                $departments = $resolution['histories']
                    ->pluck('department')
                    ->filter()
                    ->unique()
                    ->values();

                if ($departments->count() > 1) {
                    return 'Beberapa Department';
                }

                return $departments->first() ?? 'Tanpa Department';
            });

        return view(
            'payrolls.local.index',
            compact(
                'payrolls',
                'payrollsByDepartment',
                'period'
            )
        );
    }

    // ============================================================
    // CREATE
    // ============================================================

    public function create(Request $request)
    {
        $request->validate([
            'period' => [
                'nullable',
                'date_format:Y-m',
            ],
        ]);

        $period = $request->get(
            'period',
            date('Y-m')
        );

        $cutoffDay =
            $this->getPeriodCutoffDay($period);

        $savedCutoffDay = $cutoffDay;
        $standardWorkDays = $this->periodStandardWorkDays($period);

        $isLocked = Payroll::where(
            'period_month',
            $period
        )
            ->where('is_locked', true)
            ->exists();

        $nextPeriod = Carbon::createFromFormat(
            'Y-m-d',
            $period . '-01'
        )
            ->addMonth()
            ->format('Y-m');

        $isNextPeriodLocked =
            Payroll::where(
                'period_month',
                $nextPeriod
            )
                ->where('is_locked', true)
                ->exists();

        $previousPeriod = Carbon::createFromFormat(
            'Y-m-d',
            $period . '-01'
        )
            ->subMonth()
            ->format('Y-m');

        // ========================================================
        // HOLIDAY
        // ========================================================

        $holidays = Holiday::query()
            ->where('is_active', true)
            ->whereBetween(
                'holiday_date',
                [
                    $period . '-01',
                    Carbon::createFromFormat(
                        'Y-m-d',
                        $period . '-01'
                    )
                        ->endOfMonth()
                        ->format('Y-m-d'),
                ]
            )
            ->orderBy('holiday_date')
            ->get();

        // ========================================================
        // EMPLOYEES
        // ========================================================

        $attendanceScope = $this->attendanceScope($request);

        $employeesQuery = Employee::with([

            'contract.currentHistory',
            'contract.histories',

            'payrolls' => function ($q) use ($period) {

                $q->where(
                    'period_month',
                    $period
                )
                    ->select([
                        'id_payroll',
                        'employee_id',
                        'period_month',
                        'cutoff_day',
                        'standard_work_days',
                        'paid_days',
                        'unpaid_days',
                        'daily_attendance',
                        'overtime_hours',
                        'weekday_overtime_hours',
                        'sunday_overtime_details',
                        'incentive',
                        'cash_advance',
                        'other_deductions',
                        'gantungan_days',
                        'gantungan_deduction',
                        'previous_gantungan_deduction',
                        'bpjs_tk_deduction',
                        'bpjs_ks_deduction',
                        'is_bpjs_override',
                        'maternity_leave_pay',
                        'maternity_case_id',
                        'maternity_hold_days',
                        'maternity_hold_amount',
                        'maternity_release_amount',
                        'basic_salary',
                        'allowance',
                        'contract_proration_details',
                        'overtime_pay',
                        'unpaid_leave',
                        'work_days',
                        'pph21_deduction',
                        'gross_salary',
                        'net_salary',
                        'status',
                        'is_locked',
                    ]);
            },

            /*
             * AttendanceRecord adalah DATA ASLI ABSENSI.
             *
             * Payroll snapshot tidak digunakan sebagai sumber
             * absensi.
             */
            'attendanceRecords' => function ($q) use ($period) {

                $startDate = Carbon::createFromFormat(
                    'Y-m-d',
                    $period . '-01'
                )->startOfMonth();

                $endDate =
                    $startDate->copy()->endOfMonth();

                $q->whereBetween(
                    'attendance_date',
                    [
                        $startDate->format('Y-m-d'),
                        $endDate->format('Y-m-d'),
                    ]
                )
                    ->orderBy('attendance_date');
            },

        ]);

        AttendanceEmployeeScope::applyPeriodEligibility($employeesQuery, $period);
        AttendanceEmployeeScope::applyForPeriod($employeesQuery, $attendanceScope, $period);
        $employees = $employeesQuery->get();

        foreach ($employees as $employee) {
            $histories = $employee->contract?->histories ?? collect();
            $resolution = ContractHistoryResolver::forPayrollPeriod($histories, $period);
            $employee->setAttribute('payroll_contract_status', $resolution['status']);
            $employee->setAttribute('payroll_compensation_change', (bool) ($resolution['compensation_change'] ?? false));
            $employee->setAttribute(
                'payroll_contract_proration',
                $resolution['status'] === 'ok'
                    ? $this->calculateContractProration($resolution['histories'], $period)
                    : null
            );
            $employee->setAttribute('payroll_period_history', $resolution['history'] ?? null);
            $employee->setAttribute(
                'payroll_period_tax_history',
                $resolution['status'] === 'ok'
                    ? $this->payrollTaxContractContext(
                        $histories,
                        $resolution['histories']->last() ?? $resolution['history'] ?? null,
                        $period
                    )
                    : null
            );
        }

        // Detail scan mentah hanya dimuat pada halaman Security agar jam
        // fingerprint dapat diperiksa tanpa menebak pola masuk/pulang.
        $fingerprintLogs = collect();
        $fingerprintLogTotal = 0;
        $fingerprintUnmatchedCount = 0;
        if ($attendanceScope === 'security') {
            $fingerprintPeriodStart = Carbon::createFromFormat('!Y-m-d', $period . '-01')->startOfMonth();
            $fingerprintPeriodEnd = $fingerprintPeriodStart->copy()->endOfMonth();

            $fingerprintEmployeeIds = $employees->pluck('id_employee')->map(fn ($id) => (int) $id)->all();
            $fingerprintLogsBaseQuery = FingerprintLog::query()
                ->whereIn('employee_id', $fingerprintEmployeeIds)
                ->whereBetween('scan_at', [
                    $fingerprintPeriodStart->format('Y-m-d 00:00:00'),
                    $fingerprintPeriodEnd->format('Y-m-d 23:59:59'),
                ]);

            $fingerprintLogTotal = (clone $fingerprintLogsBaseQuery)->count();
            $fingerprintLogs = $fingerprintLogsBaseQuery
                ->with('employee:id_employee,full_name')
                ->orderBy('scan_at')
                ->limit(3000)
                ->get();

            $fingerprintUnmatchedCount = FingerprintLog::query()
                ->whereNull('employee_id')
                ->whereRaw("LOWER(TRIM(COALESCE(department, ''))) = ?", ['satpam'])
                ->whereBetween('scan_at', [
                    $fingerprintPeriodStart->format('Y-m-d 00:00:00'),
                    $fingerprintPeriodEnd->format('Y-m-d 23:59:59'),
                ])
                ->count();
        }

        // ========================================================
        // PREVIOUS PAYROLL / GANTUNGAN PREVIEW
        // ========================================================

        $previousPayrolls = Payroll::query()
            ->where(
                'period_month',
                $previousPeriod
            )
            ->whereIn(
                'employee_id',
                $employees->pluck('id_employee')
            )
            ->get([
                'id_payroll',
                'employee_id',
                'period_month',
                'cutoff_day',
                'standard_work_days',
                'basic_salary',
                'allowance',
                'gantungan_days',
                'gantungan_deduction',
                'is_locked',
            ])
            ->keyBy(
                'employee_id'
            );

        // ========================================================
        // PREVIOUS GANTUNGAN PREVIEW
        // ========================================================
        //
        // Preview harus selalu mewakili gantungan bulan sebelumnya.
        // Payroll snapshot dipakai terlebih dahulu. Bila snapshot
        // masih 0/null tetapi attendance bulan sebelumnya memiliki
        // A/I/S/H0.5 pada/setelah tanggal cutoff, helper akan menghitung fallback
        // dari attendance agar data lama tetap dapat dipakai.
        // ========================================================

        $previousGantunganPreview = collect();

        $previewStandardWorkDays =
            $this->standardWorkDays();

        foreach ($employees as $employee) {

            $previousPayroll =
                $previousPayrolls->get(
                    $employee->id_employee
                );

            $previousGantunganPreview->put(
                $employee->id_employee,
                $this->calculatePreviousGantungan(
                    $employee,
                    $previousPeriod,
                    $previewStandardWorkDays,
                    $previousPayroll
                )
            );
        }

        return view(
            'payrolls.local.create',
            compact(
                'employees',
                'period',
                'isLocked',
                'isNextPeriodLocked',
                'cutoffDay',
                'savedCutoffDay',
                'standardWorkDays',
                'holidays',
                'previousPayrolls',
                'previousGantunganPreview',
                'previousPeriod',
                'attendanceScope',
                'fingerprintLogs',
                'fingerprintLogTotal',
                'fingerprintUnmatchedCount'
            )
        );
    }

    // ============================================================
    // UPDATE CUTOFF
    // ============================================================

    public function updateCutoffDay(
        Request $request
    ) {
        abort_unless(
            $this->canManageCutoff(),
            403
        );

        $validated = $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],

            'cutoff_day' => [
                'required',
                'integer',
                'min:' . self::MIN_CUTOFF_DAY,
                'max:' . self::MAX_CUTOFF_DAY,
            ],
        ]);

        $period =
            $validated['period'];

        $cutoffDay =
            (int) $validated['cutoff_day'];

        $isLocked = Payroll::where(
            'period_month',
            $period
        )
            ->where('is_locked', true)
            ->exists();

        if ($isLocked) {
            return redirect()
                ->route(
                    'payrolls.local.create',
                    [
                        'period' => $period,
                    ]
                )
                ->with(
                    'error',
                    'Cut-off periode yang sudah terkunci tidak dapat diubah.'
                );
        }

        DB::transaction(function () use (
            $period,
            $cutoffDay
        ) {
            /*
             * Simpan cutoff sebagai cutoff PERIODE pada payroll
             * yang sudah ada.
             */
            Payroll::where(
                'period_month',
                $period
            )
                ->update([
                    'cutoff_day' => $cutoffDay,
                ]);

            /*
             * Simpan juga konfigurasi cutoff khusus periode.
             *
             * Ini membuat perubahan cutoff Agustus tidak mengubah
             * cutoff Juli maupun default periode lain.
             */
            CompanySetting::updateOrCreate(
                [
                    'key' =>
                        'attendance_cutoff_day:' . $period,
                ],
                [
                    'value' =>
                        $cutoffDay,
                ]
            );
        });

        return redirect()
            ->route(
                'payrolls.local.create',
                [
                    'period' => $period,
                ]
            )
            ->with(
                'success',
                "Cut-off periode {$period} diset ke tanggal {$cutoffDay}."
            );
    }

    /**
     * Refresh snapshot attendance/gantungan untuk employee yang attendance-nya
     * berubah karena import fingerprint pada periode yang sudah locked.
     *
     * Tidak menghitung ulang basic salary, allowance, gross salary, net salary,
     * PPh21, BPJS, atau komponen payroll lainnya.
     */
    private function refreshLockedPayrollAttendanceSnapshots(
        string $period,
        array $employeeIds
    ): int {
        $employeeIds = collect($employeeIds)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($employeeIds === []) {
            return 0;
        }

        $cutoffDay = $this->getPeriodCutoffDay($period);
        $holidayMap = $this->getHolidayMap($period);
        $standardWorkDays = $this->periodStandardWorkDays($period);

        return DB::transaction(function () use (
            $period,
            $employeeIds,
            $cutoffDay,
            $holidayMap,
            $standardWorkDays
        ): int {
            $payrolls = Payroll::query()
                ->where('period_month', $period)
                ->where('is_locked', true)
                ->whereIn('employee_id', $employeeIds)
                ->orderBy('id_payroll')
                ->lockForUpdate()
                ->get()
                ->unique('employee_id');

            $employees = Employee::query()
                ->with('contract.histories')
                ->whereIn('id_employee', $employeeIds)
                ->get()
                ->keyBy('id_employee');

            foreach ($payrolls as $payroll) {
                $employeeId = (int) $payroll->employee_id;
                $employee = $employees->get($employeeId);
                $histories = $employee?->contract?->histories ?? collect();

                $attendanceRecords = $this->loadAttendanceRecords($employeeId, $period);
                $dailyAttendance = $this->buildEffectiveDailyAttendance(
                    $attendanceRecords,
                    $period,
                    $holidayMap
                );
                $attendanceSummary = $this->summarizeAttendance(
                    $dailyAttendance,
                    $period,
                    $cutoffDay
                );
                $payrollStandardWorkDays = in_array(
                    (int) ($payroll->standard_work_days ?? 0),
                    [26, 27],
                    true
                )
                    ? (float) $payroll->standard_work_days
                    : $standardWorkDays;

                $gantunganWage = $this->calculateContractAttendanceWageAdjustment(
                    $attendanceRecords,
                    $histories,
                    $period,
                    $cutoffDay,
                    $payrollStandardWorkDays,
                    'on_after_cutoff'
                );
                if (!empty($gantunganWage['uncovered_dates'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payrolls' => 'Basis Contract History untuk gantungan payroll terkunci tidak ditemukan pada tanggal '
                            . implode(', ', array_slice($gantunganWage['uncovered_dates'], 0, 8)) . '.',
                    ]);
                }

                $gantunganDays = (float) $gantunganWage['days'];
                $gantunganDeduction = (float) $gantunganWage['total_deduction'];

                $payroll->update([
                    'standard_work_days' => $payrollStandardWorkDays,
                    'daily_attendance' => $dailyAttendance,
                    'work_days' => $attendanceSummary['total_days'],
                    'paid_days' => $attendanceSummary['paid_days'],
                    'unpaid_days' => $attendanceSummary['unpaid_days'],
                    'gantungan_days' => round($gantunganDays, 1),
                    'gantungan_deduction' => round($gantunganDeduction, 2),
                ]);
            }

            return $payrolls->count();
        });
    }

    // ============================================================
    // IMPORT ABSENSI
    // ============================================================

   public function import(Request $request)
{
    abort_unless(
        $this->canImportAttendance(),
        403
    );

    $request->validate([
        'file' => [
            'required',
            'file',
            'mimes:zip,xlsx,xls,csv',
            'max:20480',
        ],

        'period_month' => [
            'required',
            'date_format:Y-m',
        ],
    ]);

    $period =
        $request->input('period_month');

    $file =
        $request->file('file');

    $extension =
        strtolower(
            $file->getClientOriginalExtension()
        );

    $folderName = null;

    try {

        // Buang buffer dari proses sebelumnya, terutama bila aplikasi
        // berjalan pada worker PHP yang tidak langsung berhenti.
        AttendanceImport::resetBuffer();

        if ($extension === 'zip') {

            $zip = new ZipArchive();

            $status =
                $zip->open(
                    $file->getRealPath()
                );

            if ($status !== true) {
                return redirect()
                    ->back()
                    ->with(
                        'error',
                        'Gagal membuka file ZIP.'
                    );
            }

            $maxUncompressedBytes =
                200 * 1024 * 1024;

            $totalUncompressedBytes = 0;

            for (
                $i = 0;
                $i < $zip->numFiles;
                $i++
            ) {

                $stat =
                    $zip->statIndex($i);

                $name =
                    (string) (
                        $stat['name'] ?? ''
                    );

                $size =
                    (int) (
                        $stat['size'] ?? 0
                    );

                if (
                    str_contains(
                        $name,
                        '../'
                    )
                    ||
                    str_contains(
                        $name,
                        '..\\'
                    )
                    ||
                    str_starts_with(
                        $name,
                        '/'
                    )
                    ||
                    preg_match(
                        '/^[A-Za-z]:[\\\\\/]/',
                        $name
                    )
                ) {
                    $zip->close();

                    return redirect()
                        ->back()
                        ->with(
                            'error',
                            'ZIP ditolak karena path file tidak aman.'
                        );
                }

                $totalUncompressedBytes +=
                    $size;

                if (
                    $totalUncompressedBytes
                    > $maxUncompressedBytes
                ) {
                    $zip->close();

                    return redirect()
                        ->back()
                        ->with(
                            'error',
                            'Ukuran hasil ekstraksi ZIP terlalu besar.'
                        );
                }
            }

            $folderName =
                'temp_absensi_'
                . now()->format('Ymd_His')
                . '_'
                . Str::random(12);

            $extractPath =
                storage_path(
                    'app/' . $folderName
                );

            if (!is_dir($extractPath)) {
                mkdir(
                    $extractPath,
                    0750,
                    true
                );
            }

            if (
                !$zip->extractTo(
                    $extractPath
                )
            ) {
                $zip->close();

                return redirect()
                    ->back()
                    ->with(
                        'error',
                        'Gagal mengekstrak file ZIP.'
                    );
            }

            $zip->close();

            $extractedFiles = [];

            $iterator =
                new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator(
                        $extractPath,
                        \FilesystemIterator::SKIP_DOTS
                    )
                );

            foreach (
                $iterator as $entry
            ) {

                if (!$entry->isFile()) {
                    continue;
                }

                $ext =
                    strtolower(
                        $entry->getExtension()
                    );

                if (
                    in_array(
                        $ext,
                        [
                            'xls',
                            'xlsx',
                            'csv',
                        ],
                        true
                    )
                ) {
                    $extractedFiles[] =
                        $entry->getPathname();
                }
            }

            if (empty($extractedFiles)) {
                return redirect()
                    ->back()
                    ->with(
                        'error',
                        'Tidak ditemukan file Excel/CSV di dalam archive ZIP.'
                    );
            }

            foreach (
                $extractedFiles as $filePath
            ) {
                Excel::import(
                    new AttendanceImport(
                        $period,
                        basename($filePath)
                    ),
                    $filePath
                );
            }

            [$fingerprintSummary, $snapshotRefreshed] = DB::transaction(function () use ($period): array {
                $summary = AttendanceImport::saveSummaryToDatabase($period);
                $affectedEmployeeIds = $summary['resolved_employee_ids_by_period'][$period] ?? [];
                $refreshed = $this->refreshLockedPayrollAttendanceSnapshots($period, $affectedEmployeeIds);

                return [$summary, $refreshed];
            });

            // ZIP sudah selesai diproses sebagai kumpulan file fingerprint.
            // Hentikan alur di sini agar ZIP tidak dibaca lagi sebagai workbook Excel.
            return redirect()
                ->back()
                ->with(
                    'success',
                    'File absensi fingerprint berhasil diimpor. Scan mentah: '
                    . ($fingerprintSummary['raw_logs_processed'] ?? 0)
                    . '; dummy Cut Off diganti: '
                    . ($fingerprintSummary['replaced_cutoff_auto'] ?? 0)
                    . '; record diperbarui: '
                    . ($fingerprintSummary['updated'] ?? 0)
                    . '; record baru: '
                    . ($fingerprintSummary['inserted'] ?? 0)
                    . '; manual dilindungi: '
                    . ($fingerprintSummary['skipped_manual'] ?? 0)
                    . '; dilewati karena periode berikutnya terkunci: '
                    . ($fingerprintSummary['skipped_next_period_locked'] ?? 0)
                    . '; snapshot payroll disegarkan: '
                    . $snapshotRefreshed
                    . '; scan tidak cocok: '
                    . ($fingerprintSummary['raw_logs_unmatched'] ?? 0)
                    . '.'
                );
        }

        // Coba kenali workbook payroll hasil export terlebih dahulu.
        // Workbook tersebut memiliki sheet "Detail Lengkap" dengan ID
        // karyawan internal tersembunyi dan kalender tanggal asli.
        $calendarImport = new PayrollCalendarAttendanceImport(
            $period,
            $this->getPeriodCutoffDay($period),
            Payroll::query()
                ->where('period_month', $period)
                ->where('is_locked', true)
                ->exists(),
            $this->attendanceScope($request)
        );

        Excel::import($calendarImport, $file);

        if ($calendarImport->sheetWasFound()) {
            if (!$calendarImport->wasRecognized()) {
                return redirect()
                    ->back()
                    ->with(
                        'error',
                        'Sheet Detail Lengkap ditemukan, tetapi bukan template export payroll terbaru. Silakan export ulang sebelum melakukan import.'
                    );
            }

            $summary = $calendarImport->summary();

            return redirect()
                ->back()
                ->with(
                    'success',
                    'Import kalender payroll selesai. '
                    . 'Baru: ' . $summary['inserted'] . ', '
                    . 'update: ' . $summary['updated'] . ', '
                    . 'tetap: ' . $summary['unchanged'] . ', '
                    . 'dilewati karena terkunci: ' . $summary['skipped_locked'] . ', '
                    . 'placeholder: ' . $summary['skipped_placeholder'] . ', '
                    . 'di luar kelompok halaman: ' . ($summary['skipped_wrong_scope'] ?? 0) . ', '
                    . 'CM yang tidak sesuai kasus/karyawan perempuan: ' . ($summary['skipped_maternity'] ?? 0) . '.'
                );
        }

        // Bukan workbook payroll: pertahankan jalur import fingerprint lama.
        Excel::import(
            new AttendanceImport($period, $file->getClientOriginalName()),
            $file
        );

        [$fingerprintSummary, $snapshotRefreshed] = DB::transaction(function () use ($period): array {
                $summary = AttendanceImport::saveSummaryToDatabase($period);
                $affectedEmployeeIds = $summary['resolved_employee_ids_by_period'][$period] ?? [];
                $refreshed = $this->refreshLockedPayrollAttendanceSnapshots($period, $affectedEmployeeIds);

                return [$summary, $refreshed];
            });

        return redirect()
            ->back()
            ->with(
                'success',
                'File absensi fingerprint berhasil diimpor. Scan mentah: '
                . ($fingerprintSummary['raw_logs_processed'] ?? 0)
                . '; dummy Cut Off diganti: '
                . ($fingerprintSummary['replaced_cutoff_auto'] ?? 0)
                . '; record diperbarui: '
                . ($fingerprintSummary['updated'] ?? 0)
                . '; record baru: '
                . ($fingerprintSummary['inserted'] ?? 0)
                . '; manual dilindungi: '
                . ($fingerprintSummary['skipped_manual'] ?? 0)
                . '; dilewati karena periode berikutnya terkunci: '
                . ($fingerprintSummary['skipped_next_period_locked'] ?? 0)
                . '; snapshot payroll disegarkan: '
                . $snapshotRefreshed
                . '; scan tidak cocok: '
                . ($fingerprintSummary['raw_logs_unmatched'] ?? 0)
                . '.'
            );

    } catch (Throwable $e) {

        report($e);

        return redirect()
            ->back()
            ->with(
                'error',
                'Gagal memproses file absensi: '
                . $e->getMessage()
            );

    } finally {

        if ($folderName) {
            Storage::deleteDirectory(
                $folderName
            );
        }
    }
}

    // ============================================================
    // STORE / HITUNG REKAP & PAYROLL
    // ============================================================

    public function store(Request $request)
    {
        $validated = $request->validate([

            'period_month' => [
                'required',
                'date_format:Y-m',
            ],

            'payrolls' => [
                'required',
                'array',
            ],

            'cutoff_day_submit' => [
                'nullable',
                'integer',
                'min:' . self::MIN_CUTOFF_DAY,
                'max:' . self::MAX_CUTOFF_DAY,
            ],

            'payrolls.*.daily_attendance' => [
                'nullable',
                'array',
            ],

            // Legacy field is accepted for compatibility with older forms.
            'payrolls.*.overtime_hours' => [
                'nullable',
                'numeric',
                'min:0',
                'max:744',
            ],

            'payrolls.*.weekday_overtime_hours' => [
                'nullable',
                'numeric',
                'min:0',
                'max:744',
            ],

            'payrolls.*.sunday_overtime' => [
                'nullable',
                'array',
            ],

            'payrolls.*.sunday_overtime.*' => [
                'nullable',
                'numeric',
                'min:0',
                'max:24',
            ],

            'payrolls.*.incentive' => [
                'nullable',
                'string',
                'max:30',
            ],

            'payrolls.*.cash_advance' => [
                'nullable',
                'string',
                'max:30',
            ],

            'payrolls.*.other_deductions' => [
                'nullable',
                'string',
                'max:30',
            ],
        ]);

        $period =
            $validated['period_month'];

        $attendanceScope = $this->attendanceScope($request);

        // ========================================================
        // LOCK
        // ========================================================

        $existingPeriodLocked =
            Payroll::where(
                'period_month',
                $period
            )
                ->where('is_locked', true)
                ->exists();

        /*
         * Cut-off selalu FLEXIBLE per periode: 20-28.
         *
         * Urutan sumber:
         * 1. Payroll period yang sudah tersimpan
         * 2. Setting khusus period
         * 3. Setting global sebagai default
         *
         * Finance tetap dapat menggantinya saat periode belum lock
         * melalui cutoff_day_submit.
         */
        $cutoffDay =
            $this->getPeriodCutoffDay(
                $period
            );

        if (
            !$existingPeriodLocked
            &&
            $this->canManageCutoff()
            &&
            array_key_exists(
                'cutoff_day_submit',
                $validated
            )
            &&
            $validated['cutoff_day_submit'] !== null
        ) {
            $cutoffDay =
                $this->normalizeCutoffDay(
                    $validated['cutoff_day_submit']
                );
        }

        // ========================================================
        // EMPLOYEE
        // ========================================================

        $employeeIds =
            array_map(
                'intval',
                array_keys(
                    $validated['payrolls']
                )
            );

        $employeesQuery = Employee::with([
            'contract.currentHistory',
            'contract.histories',
        ])
            ->whereIn(
                'id_employee',
                $employeeIds
            );

        AttendanceEmployeeScope::applyPeriodEligibility($employeesQuery, $period);
        AttendanceEmployeeScope::applyForPeriod($employeesQuery, $attendanceScope, $period);

        $employees = $employeesQuery
            ->get()
            ->keyBy('id_employee');

        $allowedEmployeeIds = $employees->keys()
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $outOfScopeEmployeeIds = array_values(array_diff($employeeIds, $allowedEmployeeIds));

        if (!empty($outOfScopeEmployeeIds)) {
            $scopeLabel = $attendanceScope === 'security'
                ? 'Satpam/Security'
                : 'karyawan non-Satpam';

            return back()
                ->withInput()
                ->withErrors([
                    'payrolls' => "Ada karyawan di luar kelompok {$scopeLabel} pada form absensi. Muat ulang halaman dan simpan melalui menu absensi yang sesuai.",
                ]);
        }

        // Resolve historical contract by the selected payroll month. Current
        // pointer is deliberately not used for a past period.
        $periodContractMap = [];
        $periodHistoryItemsMap = [];
        $periodTaxContractMap = [];
        $periodProrationMap = [];
        $contractIssues = [];

        foreach ($employees as $employeeId => $employee) {
            $histories = $employee->contract?->histories ?? collect();
            $resolution = ContractHistoryResolver::forPayrollPeriod($histories, $period);

            if ($resolution['status'] !== 'ok') {
                $reason = match ($resolution['status']) {
                    'no_history' => 'tidak ada Contract History yang mencakup periode',
                    'gap' => 'terdapat jeda antar-Contract History di dalam periode',
                    'overlap' => 'terdapat Contract History yang overlap',
                    default => 'Contract History perlu diperiksa',
                };
                $contractIssues[] = $employee->full_name . ': ' . $reason;
                continue;
            }

            $proration = $this->calculateContractProration($resolution['histories'], $period);
            if (($proration['period_total_hours'] ?? 0) <= 0 || empty($proration['segments'])) {
                $contractIssues[] = $employee->full_name . ': tidak ada jam kerja normal yang dapat menjadi dasar prorata pada periode ini';
                continue;
            }

            $key = (int) $employeeId;
            $periodContractMap[$key] = $resolution['history'];
            $periodHistoryItemsMap[$key] = $resolution['histories'];
            $periodTaxContractMap[$key] = $this->payrollTaxContractContext(
                $histories,
                $resolution['histories']->last() ?? $resolution['history'],
                $period
            );
            $periodProrationMap[$key] = $proration;
        }

        // Do not let one employee awaiting an HR decision block payroll for
        // every other employee in the month. Rows without a valid contract
        // basis are omitted from periodContractMap and skipped by both save
        // branches below. If nobody has a valid basis, stop without writing.
        if ($periodContractMap === []) {
            return back()
                ->withInput()
                ->withErrors([
                    'payrolls' => "Tidak ada karyawan dengan Contract History yang valid untuk payroll {$period}. Tidak ada payroll yang disimpan.\n- "
                        . implode("\n- ", $contractIssues),
                ]);
        }

        // A new CM period must be registered through Kelola CM, where HRD
        // enters the Stage 1 duration. The calendar may only submit CM dates
        // that are already covered by a registered female employee's CM case.
        $this->validateMaternityCalendarEntries(
            $validated['payrolls'],
            $employees,
            $period
        );

        // ========================================================
        // LOCKED PERIOD = ATTENDANCE ON/AFTER CUTOFF ONLY
        // ========================================================
        //
        // Payroll yang sudah lock tidak dihitung ulang.
        // Yang masih boleh diubah hanya attendance >= cutoff.
        // Attendance < cutoff tetap permanen.
        // Jika periode berikutnya sudah lock, gantungan juga ikut lock.
        //
        // ========================================================

        if ($existingPeriodLocked) {

            $nextPeriod =
                Carbon::createFromFormat(
                    'Y-m',
                    $period
                )
                    ->addMonth()
                    ->format('Y-m');

            $isNextPeriodLocked =
                Payroll::query()
                    ->where(
                        'period_month',
                        $nextPeriod
                    )
                    ->where(
                        'is_locked',
                        true
                    )
                    ->exists();

            if ($isNextPeriodLocked) {
                return redirect()
                    ->route(
                        'payrolls.local.create',
                        ['period' => $period]
                    )
                    ->with(
                        'error',
                        "Periode {$period} dan periode {$nextPeriod} sudah di-lock. "
                        . "Attendance mulai tanggal cutoff dan setelahnya tidak dapat diubah lagi."
                    );
            }

            $lockedHolidayMap = $this->getHolidayMap($period);

            DB::transaction(function () use (
                $validated,
                $employees,
                $period,
                $cutoffDay,
                $lockedHolidayMap,
                $periodContractMap
            ) {

                foreach (
                    $validated['payrolls'] as $empId => $data
                ) {

                    $empId = (int) $empId;

                    $employee =
                        $employees->get($empId);

                    $contractHistory = $periodContractMap[$empId] ?? null;

                    if (!$employee || !$contractHistory) {
                        continue;
                    }

                    $submittedDaily =
                        $data['daily_attendance']
                        ?? [];

                    if (!is_array($submittedDaily)) {
                        continue;
                    }

                    foreach (
                        $submittedDaily as $dateKey => $status
                    ) {

                        $date =
                            $this->normalizeAttendanceDate(
                                $period,
                                $dateKey
                            );

                        if (!$date) {
                            continue;
                        }

                        $day =
                            (int) $date->format('d');

                        if ($day < $cutoffDay) {
                            continue;
                        }

                        $normalizedStatus =
                            $this->normalizeAttendanceStatus(
                                $status
                            );

                        $dateString =
                            $date->format('Y-m-d');

                        // CM rows are generated and owned by the maternity scheduler.
                        // A locked-period edit may not convert or delete their source.
                        // Ambil row aktual dan kunci row selama transaksi agar tidak dibaca
                        // sebagai status lama ketika ada proses import bersamaan.
                        $existingAttendance = AttendanceRecord::query()
                            ->where('employee_id', $empId)
                            ->whereDate('attendance_date', $dateString)
                            ->lockForUpdate()
                            ->first();

                        // Record maternity dimiliki scheduler CM dan tidak boleh disentuh form ini.
                        if (strtolower((string) ($existingAttendance?->source ?? '')) === 'maternity') {
                            continue;
                        }

                        if ($normalizedStatus === 'HB') {
                            AttendanceRecord::query()
                                ->where('employee_id', $empId)
                                ->where('attendance_date', $dateString)
                                ->where(function ($query) {
                                    $query->whereNull('source')
                                        ->orWhere('source', '!=', 'maternity');
                                })
                                ->delete();

                            continue;
                        }

                        if ($normalizedStatus === '') {
                            AttendanceRecord::query()
                                ->where('employee_id', $empId)
                                ->where('attendance_date', $dateString)
                                ->where(function ($query) {
                                    $query->whereNull('source')
                                        ->orWhere('source', '!=', 'maternity');
                                })
                                ->delete();

                            continue;
                        }

                        // Semua select tanggal tetap dikirim browser saat form disimpan.
                        // Jika status tidak berubah, jangan mengubah source.
                        $currentStatus = strtoupper(trim((string) ($existingAttendance?->status ?? '')));
                        if ($existingAttendance && $currentStatus === $normalizedStatus) {
                            continue;
                        }

                        AttendanceRecord::updateOrCreate(
                            [
                                'employee_id' =>
                                    $empId,

                                'attendance_date' =>
                                    $dateString,
                            ],
                            [
                                'status' =>
                                    $normalizedStatus,

                                'source' =>
                                    'manual',
                            ]
                        );
                    }
                }

                // ====================================================
                // UPDATE SNAPSHOT GANTUNGAN SETELAH ATTENDANCE DISIMPAN
                // ====================================================
                //
                // Periode yang sudah lock tetap boleh menerima attendance
                // pada/setelah cutoff. Attendance tersebut harus menjadi
                // gantungan untuk bulan berikutnya. Yang tidak boleh
                // berubah adalah perhitungan gaji periode yang sudah lock.
                //
                // Contoh:
                // Juli lock 01-26
                // 27 Juli = A
                // 28 Juli = I
                //
                // Payroll Juli:
                //   gantungan_days = 2
                //   gantungan_deduction = nominal 2 hari Juli
                //
                // Agustus kemudian membaca dua field tersebut sebagai
                // previous gantungan.
                // ====================================================

                $standardWorkDays =
                    $this->periodStandardWorkDays($period);

                foreach (
                    $validated['payrolls'] as $empId => $data
                ) {

                    $empId = (int) $empId;

                    $payroll =
                        Payroll::query()
                            ->where('employee_id', $empId)
                            ->where('period_month', $period)
                            ->first();

                    if (!$payroll) {
                        continue;
                    }

                    $attendanceRecords =
                        $this->loadAttendanceRecords(
                            $empId,
                            $period
                        );

                    $dailyAttendance =
                        $this->buildEffectiveDailyAttendance(
                            $attendanceRecords,
                            $period,
                            $lockedHolidayMap
                        );

                    $attendanceSummary =
                        $this->summarizeAttendance(
                            $dailyAttendance,
                            $period,
                            $cutoffDay
                        );

                    $payrollStandardWorkDays =
                        in_array((int) ($payroll->standard_work_days ?? 0), [26, 27], true)
                            ? (float) $payroll->standard_work_days
                            : $standardWorkDays;

                    $lockedEmployee = $employees->get($empId);
                    $lockedHistories = $lockedEmployee?->contract?->histories ?? collect();
                    $gantunganWage = $this->calculateContractAttendanceWageAdjustment(
                        $attendanceRecords,
                        $lockedHistories,
                        $period,
                        $cutoffDay,
                        $payrollStandardWorkDays,
                        'on_after_cutoff'
                    );
                    if (!empty($gantunganWage['uncovered_dates'])) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'payrolls' => ($lockedEmployee?->full_name ?? 'Karyawan')
                                . ': basis Contract History gantungan tidak ditemukan pada tanggal '
                                . implode(', ', array_slice($gantunganWage['uncovered_dates'], 0, 8)) . '.',
                        ]);
                    }

                    $gantunganDays = (float) $gantunganWage['days'];
                    $gantunganDeduction = (float) $gantunganWage['total_deduction'];

                    $payroll->update([
                        'standard_work_days' =>
                            $payrollStandardWorkDays,

                        'daily_attendance' =>
                            $dailyAttendance,

                        'work_days' =>
                            $attendanceSummary['total_days'],

                        'paid_days' =>
                            $attendanceSummary['paid_days'],

                        'unpaid_days' =>
                            $attendanceSummary['unpaid_days'],

                        'gantungan_days' =>
                            round($gantunganDays, 1),

                        'gantungan_deduction' =>
                            round($gantunganDeduction, 2),
                    ]);
                }
            });

            return redirect()
                ->route(
                    'payrolls.local.create',
                    ['period' => $period]
                )
                ->with(
                    'success',
                    "Attendance mulai tanggal cutoff periode {$period} berhasil disimpan. "
                    . "Payroll periode {$period} tetap terkunci dan tidak dihitung ulang."
                );
        }

        // ========================================================
        // EXISTING PAYROLL
        // ========================================================

        $existingPayrolls =
            Payroll::where(
                'period_month',
                $period
            )
                ->whereIn(
                    'employee_id',
                    $employeeIds
                )
                ->get()
                ->keyBy(
                    'employee_id'
                );

        // ========================================================
        // PERIOD
        // ========================================================

        $periodDate =
            Carbon::createFromFormat(
                'Y-m-d',
                $period . '-01'
            );

        $periodStart = $periodDate->copy()->startOfMonth();
        $periodEnd = $periodDate->copy()->endOfMonth();

        $previousPeriod =
            $periodDate
                ->copy()
                ->subMonth()
                ->format('Y-m');

        $nextPeriod =
            $periodDate
                ->copy()
                ->addMonth()
                ->format('Y-m');

        $isNextPeriodLocked =
            Payroll::query()
                ->where('period_month', $nextPeriod)
                ->where('is_locked', true)
                ->exists();

        // ========================================================
        // SETTINGS
        // ========================================================

        $tkRate =
            (float) CompanySetting::get(
                'bpjs_tk_employee_rate',
                2.0
            ) / 100;

        $ksRate =
            (float) CompanySetting::get(
                'bpjs_ks_employee_rate',
                1.0
            ) / 100;

        $ksCap =
            (float) CompanySetting::get(
                'bpjs_ks_max_cap',
                12000000
            );

        $standardWorkDays =
            $this->periodStandardWorkDays($period);

        $overtimeRate =
            $this->overtimeRate();

        $canEditFinancial =
            $this->canEditFinancial();

        // ========================================================
        // HOLIDAY MAP
        // ========================================================

        $currentHolidayMap =
            $this->getHolidayMap(
                $period
            );

        // ========================================================
        // PREVIOUS PAYROLL
        //
        // Hanya salary basis periode sebelumnya.
        //
        // BUKAN sumber gantungan.
        // ========================================================

        $previousPayrolls =
            Payroll::where(
                'period_month',
                $previousPeriod
            )
                ->whereIn(
                    'employee_id',
                    $employeeIds
                )
                ->get([
                    'employee_id',
                    'basic_salary',
                    'allowance',
                    'gantungan_days',
                    'gantungan_deduction',
                    'cutoff_day',
                    'standard_work_days',
                    'is_locked',
                ])
                ->keyBy(
                    'employee_id'
                );

        // ========================================================
        // TRANSACTION
        // ========================================================

        DB::transaction(function () use (
            $validated,
            $employees,
            $existingPayrolls,
            $previousPayrolls,
            $period,
            $periodDate,
            $periodStart,
            $periodEnd,
            $previousPeriod,
            $nextPeriod,
            $isNextPeriodLocked,
            $cutoffDay,
            $existingPeriodLocked,
            $tkRate,
            $ksRate,
            $ksCap,
            $standardWorkDays,
            $overtimeRate,
            $canEditFinancial,
            $currentHolidayMap,
            $periodContractMap,
            $periodHistoryItemsMap,
            $periodTaxContractMap,
            $periodProrationMap
        ) {

            foreach (
                $validated['payrolls']
                as $empId => $data
            ) {

                /*
                 * Pastikan key employee selalu integer.
                 */
                $empId = (int) $empId;

                $employee =
                    $employees->get(
                        $empId
                    );

                $contract = $periodTaxContractMap[$empId]
                    ?? $periodContractMap[$empId]
                    ?? null;
                $contractHistories = $periodHistoryItemsMap[$empId]
                    ?? ($employee?->contract?->histories ?? collect());
                $contractProration = $periodProrationMap[$empId] ?? null;

                if (!$employee || !$contract || !$contractProration) {
                    continue;
                }

                $existing =
                    $existingPayrolls->get(
                        $empId
                    );

                // ====================================================
                // LOCKED PERIOD WITHOUT PAYROLL
                // ====================================================

                if (
                    $existingPeriodLocked
                    &&
                    !$existing
                ) {
                    continue;
                }

                // ====================================================
                // SUBMITTED ATTENDANCE
                // ====================================================
                //
                // Bagian ini hanya untuk menerima perubahan manual
                // dari form.
                //
                // Setelah disimpan, controller WAJIB reload ulang
                // AttendanceRecord dari database.
                //
                // ====================================================

                $submittedDaily =
                    $data['daily_attendance']
                    ?? [];

                $submittedDaily =
                    is_array($submittedDaily)
                        ? $submittedDaily
                        : [];

                // ====================================================
                // LOAD ATTENDANCE RECORDS AWAL
                // ====================================================

                $attendanceRecords =
                    $this->loadAttendanceRecords(
                        $empId,
                        $period
                    );

                // ====================================================
                // SIMPAN MANUAL ATTENDANCE
                // ====================================================

                foreach (
                    $submittedDaily
                    as $dateKey => $status
                ) {

                    $date =
                        $this->normalizeAttendanceDate(
                            $period,
                            $dateKey
                        );

                    if (!$date) {
                        continue;
                    }

                    $day =
                        (int) $date->format('d');

                    // =================================================
                    // LOCK RULE
                    //
                    // < cutoff tidak boleh diubah.
                    // >= cutoff masih boleh diubah.
                    // =================================================

                    if (
                        $existingPeriodLocked
                        &&
                        $day < $cutoffDay
                    ) {
                        continue;
                    }

                    $normalizedStatus =
                        $this->normalizeAttendanceStatus(
                            $status
                        );

                    $dateString =
                        $date->format('Y-m-d');

                    // Sunday is included in the CM calendar duration, but it
                    // must never be written as a CM attendance record. The
                    // schedule service will restore any legacy Sunday row.
                    if ($date->isSunday() && $normalizedStatus === 'CM') {
                        continue;
                    }

                    // =================================================
                    // HB
                    //
                    // HB tidak disimpan ke attendance_records.
                    // =================================================

                    if (
                        $normalizedStatus === 'HB'
                    ) {

                        AttendanceRecord::where(
                            'employee_id',
                            $empId
                        )
                            ->where(
                                'attendance_date',
                                $dateString
                            )
                            ->where(function ($query) {
                                $query->whereNull('source')
                                    ->orWhere('source', '!=', 'maternity');
                            })
                            ->delete();

                        continue;
                    }

                    // =================================================
                    // KOSONG / -
                    //
                    // Hapus explicit attendance.
                    // =================================================

                    if (
                        $normalizedStatus === ''
                    ) {

                        AttendanceRecord::where(
                            'employee_id',
                            $empId
                        )
                            ->where(
                                'attendance_date',
                                $dateString
                            )
                            ->where(function ($query) {
                                $query->whereNull('source')
                                    ->orWhere('source', '!=', 'maternity');
                            })
                            ->delete();

                        continue;
                    }

                    // =================================================
                    // SIMPAN EXPLICIT ATTENDANCE
                    // =================================================

                    AttendanceRecord::updateOrCreate(
                        [
                            'employee_id' =>
                                $empId,

                            'attendance_date' =>
                                $dateString,
                        ],
                        [
                            'status' =>
                                $normalizedStatus,

                            'source' =>
                                'manual',
                        ]
                    );
                }

                // ====================================================
                // PENTING:
                //
                // RELOAD DARI DATABASE
                //
                // Jangan gunakan collection lama.
                //
                // Ini membuat AttendanceRecord menjadi source of truth.
                // ====================================================

                $attendanceRecords =
                    $this->loadAttendanceRecords(
                        $empId,
                        $period
                    );

                // ====================================================
                // MATERNITY SCHEDULE -> ATTENDANCE CM
                // ====================================================
                // Periode 1 dimulai dari tanggal CM dan berakhir saat
                // persalinan (maksimal 45 hari). Periode 2 dimulai sehari
                // setelah persalinan dan berjalan 45 hari kalender.
                // Status CM hanya boleh berasal dari kasus yang sudah
                // didaftarkan melalui Kelola CM. Payroll yang sudah lock
                // tidak disentuh.
                // ====================================================

                $scheduledMaternityCase = MaternityLeaveCase::query()
                    ->where('employee_id', $empId)
                    ->whereDate('leave_start_date', '<=', $periodEnd->format('Y-m-d'))
                    ->orderByDesc('leave_start_date')
                    ->orderByDesc('id')
                    ->get()
                    ->first(fn (MaternityLeaveCase $case) =>
                        $case->intersectsPeriod($periodStart, $periodEnd)
                    );

                // Every verified case remains eligible for release until its
                // release transaction is committed. This also covers cases
                // with no historical hold (for example, verification before
                // the first payroll calculation) and cases whose schedule
                // ended in an earlier month.
                $releaseMaternityCase = MaternityLeaveCase::query()
                    ->where('employee_id', $empId)
                    ->where('status', 'verified')
                    ->whereNull('released_at')
                    ->orderBy('leave_start_date')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                // Keep the historical link when a previously saved payroll row
                // is edited after the case schedule has ended or was released.
                $storedMaternityCase = $existing?->maternity_case_id
                    ? MaternityLeaveCase::find($existing->maternity_case_id)
                    : null;

                $maternityCase = $scheduledMaternityCase
                    ?? $releaseMaternityCase
                    ?? $storedMaternityCase;

                if ($maternityCase) {
                    app(MaternityLeaveScheduleService::class)
                        ->syncAttendance($maternityCase);

                    // Reload because the service has populated the complete
                    // scheduled CM range in attendance_records.
                    $attendanceRecords =
                        $this->loadAttendanceRecords(
                            $empId,
                            $period
                        );
                }

                // ====================================================
                // EFFECTIVE DAILY ATTENDANCE
                // ====================================================
                //
                // AttendanceRecord
                //      ↓
                // Holiday
                //      ↓
                // Sunday
                //      ↓
                // -
                //
                // ====================================================

                $dailyAttendance =
                    $this->buildEffectiveDailyAttendance(
                        $attendanceRecords,
                        $period,
                        $currentHolidayMap
                    );

                // Do not count work/leave/absence on a day outside every
                // effective contract history. Auto-generated holiday (HB)
                // outside employment is removed from the payroll snapshot;
                // real attendance statuses require HRD to fix the history.
                $contractHistories = $employee->contract?->histories ?? collect();
                $offContractAttendance = [];
                foreach ($dailyAttendance as $dateKey => $dayStatus) {
                    $normalizedDayStatus = $this->normalizeAttendanceStatus($dayStatus);
                    if ($normalizedDayStatus === '') {
                        continue;
                    }

                    $attendanceDate = Carbon::parse($dateKey)->startOfDay();
                    $coverage = ContractHistoryResolver::statusOnDate($contractHistories, $attendanceDate);
                    if ($coverage === 'covered') {
                        continue;
                    }

                    if ($normalizedDayStatus === 'HB'
                        || ($normalizedDayStatus === 'CM' && $attendanceDate->isSunday())) {
                        $dailyAttendance[$dateKey] = '';
                        continue;
                    }

                    $offContractAttendance[] = Carbon::parse($dateKey)->format('d/m/Y')
                        . ' (' . $normalizedDayStatus . ')';
                }

                if ($offContractAttendance !== []) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payrolls' => $employee->full_name
                            . ': terdapat absensi di luar tanggal Contract History: '
                            . implode(', ', array_slice($offContractAttendance, 0, 8))
                            . '. Perbaiki periode kontrak atau verifikasi data absensi sebelum menyimpan payroll.',
                    ]);
                }

                // ====================================================
                // SUMMARY
                // ====================================================
                //
                // Summary hanya untuk:
                // - work days
                // - unpaid < cutoff
                // - normative
                // - holiday
                //
                // Gantungan current dihitung LANGSUNG dari
                // AttendanceRecord agar tidak bergantung pada snapshot.
                // ====================================================

                $summary =
                    $this->summarizeAttendance(
                        $dailyAttendance,
                        $period,
                        $cutoffDay
                    );

                // ====================================================
                // SALARY
                // ====================================================

                // Monthly salary bases are the sum of effective-hours portions
                // from every Contract History segment in this payroll month.
                $basicSalary = (float) $contractProration['basic_salary'];
                $allowance = (float) $contractProration['allowance'];

                // ====================================================
                // CURRENT UNPAID / GANTUNGAN BY EFFECTIVE CONTRACT DATE
                // ====================================================
                $unpaidLeave = (float) $summary['current_unpaid_days'];
                $unpaidWage = $this->calculateContractAttendanceWageAdjustment(
                    $attendanceRecords,
                    $contractHistories,
                    $period,
                    $cutoffDay,
                    $standardWorkDays,
                    'before_cutoff'
                );
                if (!empty($unpaidWage['uncovered_dates'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payrolls' => $employee->full_name
                            . ': ada absensi tanpa Contract History yang berlaku pada tanggal '
                            . implode(', ', array_slice($unpaidWage['uncovered_dates'], 0, 8))
                            . '. Perbaiki timeline sebelum menghitung payroll.',
                    ]);
                }

                $basicSalaryDeduction = (float) $unpaidWage['basic_deduction'];
                $allowanceDeduction = (float) $unpaidWage['allowance_deduction'];
                $netBasicSalary = max(0, $basicSalary - $basicSalaryDeduction);
                $netAllowance = max(0, $allowance - $allowanceDeduction);

                $gantunganWage = $this->calculateContractAttendanceWageAdjustment(
                    $attendanceRecords,
                    $contractHistories,
                    $period,
                    $cutoffDay,
                    $standardWorkDays,
                    'on_after_cutoff'
                );
                if (!empty($gantunganWage['uncovered_dates'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payrolls' => $employee->full_name
                            . ': ada absensi gantungan tanpa Contract History yang berlaku pada tanggal '
                            . implode(', ', array_slice($gantunganWage['uncovered_dates'], 0, 8))
                            . '. Perbaiki timeline sebelum menghitung payroll.',
                    ]);
                }

                $gantunganDays = (float) $gantunganWage['days'];
                $gantunganDeduction = (float) $gantunganWage['total_deduction'];

                // ====================================================
                // PREVIOUS GANTUNGAN
                //
                // LANGSUNG dari attendance_records bulan sebelumnya.
                //
                // Jadi:
                //
                // Juli gantungan
                //      ↓
                // Agustus dipotong
                //
                // September tidak mengambil Juli lagi.
                // ====================================================

                $previousPayroll =
                    $previousPayrolls->get(
                        $empId
                    );

                $previousGantungan =
                    $this->calculatePreviousGantungan(
                        $employee,
                        $previousPeriod,
                        $standardWorkDays,
                        $previousPayroll
                    );

                if (!empty($previousGantungan['basis_missing'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payrolls' => $employee->full_name
                            . ': ada hari gantungan dari periode sebelumnya, tetapi basis gaji periode tersebut tidak dapat dipastikan. Periksa Contract History atau payroll bulan sebelumnya sebelum menyimpan.',
                    ]);
                }

                $previousGantunganDeduction =
                    $previousGantungan[
                        'deduction'
                    ];

                // ====================================================
                // OVERTIME
                // ====================================================
                //
                // Lembur hari kerja tetap menggunakan tarif per jam lama.
                // Lembur hari Minggu dihitung per tanggal:
                // <= 7 jam: (upah harian / 7) x jam lembur x 2
                // > 7 jam : sementara memakai tarif lama per jam.
                //
                // Upah harian = (gaji pokok + tunjangan tetap) / standar hari.
                // ====================================================

                $weekdayOvertimeHours =
                    $existingPeriodLocked
                        ? (float) (
                            $existing?->weekday_overtime_hours
                            ?? $existing?->overtime_hours
                            ?? 0
                        )
                        : (float) (
                            $data['weekday_overtime_hours']
                            ?? $data['overtime_hours']
                            ?? $existing?->weekday_overtime_hours
                            ?? $existing?->overtime_hours
                            ?? 0
                        );

                $sundayOvertimeDetails =
                    (array) (
                        $existing?->sunday_overtime_details
                        ?? []
                    );

                if (!$existingPeriodLocked) {
                    $submittedSundayOvertime =
                        (array) (
                            $data['sunday_overtime']
                            ?? []
                        );

                    $sundayOvertimeDetails =
                        $this->normalizeSundayOvertimeDetails(
                            $sundayOvertimeDetails,
                            $period
                        );

                    // Inputs that are disabled by the UI are omitted from
                    // the request. Existing values are kept unless the user
                    // explicitly submits a replacement or clears that date.
                    foreach (
                        $submittedSundayOvertime
                        as $dateKey => $rawHours
                    ) {
                        $dateKey = (string) $dateKey;

                        $validDate = $this->normalizeSundayOvertimeDetails(
                            [$dateKey => 1],
                            $period
                        );

                        if (!array_key_exists($dateKey, $validDate)) {
                            continue;
                        }

                        $dayOfMonth = (int) substr($dateKey, 8, 2);

                        if (
                            $isNextPeriodLocked
                            && $dayOfMonth >= $cutoffDay
                        ) {
                            continue;
                        }

                        if (
                            $rawHours === null
                            || $rawHours === ''
                            || !is_numeric($rawHours)
                            || (float) $rawHours <= 0
                        ) {
                            unset($sundayOvertimeDetails[$dateKey]);
                            continue;
                        }

                        $hours = round((float) $rawHours, 1);

                        if ($hours <= 24) {
                            $sundayOvertimeDetails[$dateKey] = $hours;
                        }
                    }

                    ksort($sundayOvertimeDetails);
                }

                $sundayOvertimeHours =
                    array_sum($sundayOvertimeDetails);

                $overtimeHours =
                    round(
                        $weekdayOvertimeHours
                        + $sundayOvertimeHours,
                        1
                    );

                $sundayOvertimePay = 0.0;

                foreach ($sundayOvertimeDetails as $overtimeDate => $hours) {
                    $hours = (float) $hours;
                    $overtimeHistory = ContractHistoryResolver::uniqueForDate(
                        $contractHistories,
                        (string) $overtimeDate
                    );

                    if (!$overtimeHistory) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'payrolls' => $employee->full_name
                                . ': basis kontrak untuk lembur Minggu tanggal '
                                . Carbon::parse((string) $overtimeDate)->format('d/m/Y')
                                . ' tidak ditemukan atau bertumpuk.',
                        ]);
                    }

                    $overtimeDailyWage = $standardWorkDays > 0
                        ? (((float) $overtimeHistory->basic_salary + $this->calculateAllowance($overtimeHistory)) / $standardWorkDays)
                        : 0.0;

                    if ($hours <= 7) {
                        $sundayOvertimePay += ($overtimeDailyWage / self::NORMAL_PAID_HOURS_PER_WORKDAY) * $hours * 2;
                    } else {
                        // Belum ada ketentuan khusus untuk >7 jam.
                        // Gunakan perhitungan lama untuk seluruh jam pada tanggal itu.
                        $sundayOvertimePay += $hours * $overtimeRate;
                    }
                }

                $overtimePay =
                    round(
                        ($weekdayOvertimeHours * $overtimeRate)
                        + $sundayOvertimePay,
                        2
                    );

                // ====================================================
                // MATERNITY LEAVE - NET DAILY HOLD / SETTLEMENT OFFSET
                // ====================================================
                // CM hold is based on NET salary after ordinary BPJS/PPh21
                // and other payroll deductions. It is NOT a gross wage hold.
                // For a verified case, preserve original net holds and deduct
                // only net accruals that had no source payroll yet.
                // ====================================================

                $cmAttendanceDates = [];
                $today = Carbon::today();

                foreach ($dailyAttendance as $attendanceDate => $attendanceStatus) {
                    if (
                        $this->normalizeAttendanceStatus($attendanceStatus) !== 'CM'
                        || !is_string($attendanceDate)
                    ) {
                        continue;
                    }

                    try {
                        $cmDate = Carbon::createFromFormat('!Y-m-d', $attendanceDate);
                    } catch (Throwable) {
                        continue;
                    }

                    if (
                        $cmDate
                        && $cmDate->format('Y-m-d') === $attendanceDate
                        && !$cmDate->lt($periodStart)
                        && !$cmDate->gt($periodEnd)
                        && $cmDate->lt($today)
                        && !$cmDate->isSunday()
                        && $maternityCase
                        && $maternityCase->containsDate($cmDate)
                    ) {
                        $cmAttendanceDates[] = $attendanceDate;
                    }
                }

                sort($cmAttendanceDates);

                $maternityCaseId = $maternityCase?->id ?? $existing?->maternity_case_id;
                $maternityHoldDays = 0.0;
                $maternityHoldAmount = 0.0;
                $maternitySettledDays = 0.0;
                $maternitySettledAmount = 0.0;
                $maternityReleaseAmount = 0.0;
                $maternityLeavePay = 0.0;

                if ($maternityCase) {
                    if ($maternityCase->status === 'verified') {
                        // These are days already withheld by an existing payroll.
                        // The amount column in accruals now represents NET salary.
                        if ($existing?->id_payroll) {
                            $originalHeldAccruals = MaternityLeaveAccrual::query()
                                ->where('maternity_case_id', $maternityCase->id)
                                ->where('payroll_id', $existing->id_payroll)
                                ->whereNotNull('settlement_id')
                                ->whereBetween('attendance_date', [
                                    $periodStart->toDateString(),
                                    $periodEnd->toDateString(),
                                ])
                                ->get(['amount', 'attendance_date']);

                            $maternityHoldDays = (float) $originalHeldAccruals->count();
                            $maternityHoldAmount = round((float) $originalHeldAccruals->sum('amount'), 2);
                        }

                        // A NULL payroll_id means the CM net entitlement was
                        // settled before its monthly payroll existed. Deduct it
                        // from this payroll's payable net to prevent double pay.
                        $settledAccruals = MaternityLeaveAccrual::query()
                            ->where('maternity_case_id', $maternityCase->id)
                            ->whereNotNull('settlement_id')
                            ->whereNull('payroll_id')
                            ->whereBetween('attendance_date', [
                                $periodStart->toDateString(),
                                $periodEnd->toDateString(),
                            ])
                            ->get(['amount', 'attendance_date']);

                        $maternitySettledDays = (float) $settledAccruals->count();
                        $maternitySettledAmount = round((float) $settledAccruals->sum('amount'), 2);
                    } elseif (!$maternityCase->released_at) {
                        // Amount is calculated later, after BPJS/PPh21 and other
                        // ordinary deductions are known.
                        $maternityHoldDays = (float) count($cmAttendanceDates);
                    }
                }

                // ====================================================
                // FINANCIAL VARIABLES
                // ====================================================

                if ($canEditFinancial) {

                    $incentive =
                        $this->cleanMoney(
                            $data['incentive']
                            ?? $existing?->incentive
                            ?? 0
                        );

                    $cashAdvance =
                        $this->cleanMoney(
                            $data['cash_advance']
                            ?? $existing?->cash_advance
                            ?? 0
                        );

                    $otherDeductions =
                        $this->cleanMoney(
                            $data['other_deductions']
                            ?? $existing?->other_deductions
                            ?? 0
                        );

                } else {

                    $incentive =
                        (float) (
                            $existing?->incentive
                            ?? 0
                        );

                    $cashAdvance =
                        (float) (
                            $existing?->cash_advance
                            ?? 0
                        );

                    $otherDeductions =
                        (float) (
                            $existing?->other_deductions
                            ?? 0
                        );
                }

                // ====================================================
                // GROSS SALARY
                // ====================================================

                $grossSalary =
                    $netBasicSalary
                    +
                    $netAllowance
                    +
                    $overtimePay
                    +
                    $maternityLeavePay
                    +
                    $incentive;

                // Normal PPh21 remains calculated on the full earned gross
                // in its source payroll month. The later CM settlement is
                // already NET and must not be taxed a second time at transfer.
                $taxableGrossSalary = max(0, $grossSalary);

                // ====================================================
                // BPJS - PRORATA PER CONTRACT HISTORY SEGMENT
                // ====================================================
                // BPJS basis follows the monthly wage components belonging to
                // each effective segment. Manual overrides are also weighted
                // by the segment's share of normal paid hours in this month.
                // ====================================================

                $bpjsTkDeduction = 0.0;
                $bpjsKsDeduction = 0.0;
                $isBpjsOverride = false;

                foreach ($contractProration['segments'] as $segment) {
                    $ratio = (float) ($segment['proration_ratio'] ?? 0);
                    if ($ratio <= 0) {
                        continue;
                    }

                    if (!empty($segment['use_manual_bpjs'])) {
                        $isBpjsOverride = true;
                        $bpjsTkDeduction += (float) ($segment['manual_bpjs_tk_employee'] ?? 0) * $ratio;
                        $bpjsKsDeduction += (float) ($segment['manual_bpjs_ks_employee'] ?? 0) * $ratio;
                        continue;
                    }

                    $segmentWageBase = max(
                        0,
                        (float) ($segment['prorated_basic_salary'] ?? 0)
                        + (float) ($segment['prorated_allowance'] ?? 0)
                    );

                    if (!empty($segment['is_bpjstk_active'])) {
                        $bpjsTkDeduction += $segmentWageBase * $tkRate;
                    }

                    if (!empty($segment['is_bpjs_health_active'])) {
                        // The health contribution cap is monthly; its cap is
                        // prorated by the same share as the segment's salary.
                        $bpjsKsDeduction += min($segmentWageBase, $ksCap * $ratio) * $ksRate;
                    }
                }

                $bpjsTkDeduction = round($bpjsTkDeduction, 2);
                $bpjsKsDeduction = round($bpjsKsDeduction, 2);

                // ====================================================
                // PPH 21
                // ====================================================
                //
                // Jan-Nov / setiap masa pajak selain masa pajak terakhir:
                // Gross x TER category dari Contract (A/B/C).
                //
                // Masa pajak terakhir:
                // hitung PPh21 setahun/bagian tahun dengan tarif Pasal 17,
                // lalu kurangi seluruh PPh21 masa sebelumnya.
                // ====================================================

                $terCategory =
                    $this->resolveTerCategory(
                        $contract
                    );

                if (
                    $this->isPph21FinalPeriod(
                        $period,
                        $contract
                    )
                ) {
                    $totalPeriodPph21 = $this->calculateFinalPph21(
                        $employee,
                        $contract,
                        $period,
                        $taxableGrossSalary,
                        $bpjsTkDeduction
                    );
                } else {
                    $pph21Rate = $this->calculateTerRateByCategory(
                        $terCategory,
                        $taxableGrossSalary
                    );

                    $totalPeriodPph21 = $taxableGrossSalary * $pph21Rate;
                }

                $pph21Deduction = round($totalPeriodPph21, 2);

                // ====================================================
                // NET CM HOLD
                // ====================================================
                // First compute the normal NET pay after the same monthly
                // deductions as a non-CM employee. Then withhold only the
                // share attributable to CM weekdays. A full-month CM schedule
                // is capped at 100% of the month's net pay (e.g. 27 CM days
                // with a 26-day divisor must never exceed one net salary).
                // ====================================================

                if (
                    $maternityCase
                    && $maternityCase->status !== 'verified'
                    && !$maternityCase->released_at
                    && $maternityHoldDays > 0
                ) {
                    $normalNetBeforeMaternityHold = max(
                        0,
                        $grossSalary
                        - $bpjsTkDeduction
                        - $bpjsKsDeduction
                        - $pph21Deduction
                        - $cashAdvance
                        - $previousGantunganDeduction
                        - $otherDeductions
                        - $maternitySettledAmount
                    );

                    $holdRatio = min(
                        1,
                        $maternityHoldDays / max(1, (float) $standardWorkDays)
                    );

                    $maternityHoldAmount = round(
                        $normalNetBeforeMaternityHold * $holdRatio,
                        2
                    );
                }

                // ====================================================
                // TOTAL DEDUCTIONS
                // ====================================================
                //
                // Current gantungan TIDAK masuk.
                // Previous gantungan MASUK.
                // CM hold and settlement offsets below are NET amounts.
                // ====================================================

                $totalDeductions =
                    $bpjsTkDeduction
                    +
                    $bpjsKsDeduction
                    +
                    $pph21Deduction
                    +
                    $cashAdvance
                    +
                    $previousGantunganDeduction
                    +
                    $otherDeductions
                    +
                    $maternityHoldAmount
                    +
                    $maternitySettledAmount;

                // ====================================================
                // NET SALARY
                // ====================================================

                $netSalary =
                    max(
                        0,
                        $grossSalary
                        -
                        $totalDeductions
                    );

                // ====================================================
                // PAYROLL PAYLOAD
                // ====================================================

                $payload = [

                    'cutoff_day' =>
                        $cutoffDay,

                    'standard_work_days' =>
                        $standardWorkDays,

                    /*
                     * Snapshot saja.
                     *
                     * Perhitungan berikutnya TIDAK menggunakan ini.
                     */
                    'daily_attendance' =>
                        $dailyAttendance,

                    // Legacy total: paid + unpaid attendance days.
                    'work_days' =>
                        $summary['total_days'],

                    // Internal Sigma values are stored independently.
                    'paid_days' =>
                        $summary['paid_days'],

                    'unpaid_days' =>
                        $summary['unpaid_absence_days'],

                    'unpaid_leave' =>
                        $unpaidLeave,

                    'gantungan_days' =>
                        $gantunganDays,

                    // Total jam lembur tetap tersedia untuk rekap/export lama.
                    'overtime_hours' =>
                        $overtimeHours,

                    'weekday_overtime_hours' =>
                        round($weekdayOvertimeHours, 1),

                    'sunday_overtime_details' =>
                        $sundayOvertimeDetails,

                    'basic_salary' =>
                        $basicSalary,

                    'allowance' =>
                        $allowance,

                    'overtime_pay' =>
                        $overtimePay,

                    'maternity_leave_pay' =>
                        $maternityLeavePay,

                    'maternity_case_id' =>
                        $maternityCaseId,

                    'maternity_hold_days' =>
                        round($maternityHoldDays, 1),

                    'maternity_hold_amount' =>
                        round($maternityHoldAmount, 2),

                    'maternity_settled_days' =>
                        round($maternitySettledDays, 1),

                    'maternity_settled_amount' =>
                        round($maternitySettledAmount, 2),

                    'maternity_release_amount' =>
                        round($maternityReleaseAmount, 2),

                    'incentive' =>
                        $incentive,

                    'cash_advance' =>
                        $cashAdvance,

                    'other_deductions' =>
                        $otherDeductions,

                    /*
                     * Gantungan periode sekarang.
                     * Akan dikonsumsi periode berikutnya.
                     */
                    'gantungan_deduction' =>
                        round(
                            $gantunganDeduction,
                            2
                        ),

                    /*
                     * Gantungan periode sebelumnya.
                     * Dipotong sekarang.
                     */
                    'previous_gantungan_deduction' =>
                        round(
                            $previousGantunganDeduction,
                            2
                        ),

                    'bpjs_tk_deduction' =>
                        round(
                            $bpjsTkDeduction,
                            2
                        ),

                    'bpjs_ks_deduction' =>
                        round(
                            $bpjsKsDeduction,
                            2
                        ),

                    'is_bpjs_override' =>
                        $isBpjsOverride,

                    'pph21_deduction' =>
                        round(
                            $pph21Deduction,
                            2
                        ),

                    'gross_salary' =>
                        round(
                            $grossSalary,
                            2
                        ),

                    'net_salary' =>
                        round(
                            $netSalary,
                            2
                        ),

                    'status' =>
                        $existingPeriodLocked
                            ? (
                                $existing?->status
                                ?? 'Approved'
                            )
                            : (
                                $existing?->status === 'Paid'
                                    ? 'Paid'
                                    : 'Draft'
                            ),
                ];

                // ====================================================
                // SIMPAN PAYROLL
                // ====================================================

                $savedPayroll = Payroll::updateOrCreate(
                    [
                        'employee_id' => $empId,

                        'period_month' => $period,
                    ],
                    $payload
                );

                // Keep the exact history IDs, effective dates, normal paid
                // hours, monthly rates, and prorated amounts for audit/export.
                DB::table('payrolls')
                    ->where('id_payroll', $savedPayroll->id_payroll)
                    ->update([
                        'contract_proration_details' => json_encode(
                            $contractProration['segments'],
                            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                        ),
                    ]);

                // Record per-day salary snapshots for every CM day actually
                // withheld by this payroll. HRD verification can then settle
                // exactly these amounts without guessing from monthly totals.
                if ($maternityCase && $maternityCase->status !== 'verified') {
                    app(MaternityLeaveAccrualService::class)->recordPayrollHoldAccruals(
                        $maternityCase,
                        $cmAttendanceDates,
                        $savedPayroll
                    );
                }

                // Track the payroll that offsets a settlement accrual which
                // was created before this month's payroll existed. Keep
                // payroll_id untouched: it records the ORIGINAL payroll that
                // withheld a day, if one existed. This distinction prevents a
                // held day from being deducted twice when an old month is
                // recalculated after HRD verification.
                if ($maternityCase && $maternityCase->status === 'verified') {
                    MaternityLeaveAccrual::query()
                        ->where('maternity_case_id', $maternityCase->id)
                        ->whereBetween('attendance_date', [
                            $periodStart->toDateString(),
                            $periodEnd->toDateString(),
                        ])
                        ->whereNotNull('settlement_id')
                        ->whereNull('payroll_id')
                        ->update([
                            'offset_payroll_id' => $savedPayroll->id_payroll,
                            'updated_at' => now(),
                        ]);
                }
            }
        });

        $successMessage = "Absensi & rekap payroll periode {$period} berhasil diproses. "
            . "Gantungan periode {$period} akan dipotong pada {$nextPeriod}; "
            . "gantungan dari {$previousPeriod} dipotong pada {$period}.";

        if ($contractIssues !== []) {
            $successMessage .= "\n\nTidak diproses karena Contract History belum valid (data absensi tetap tidak dihapus):\n- "
                . implode("\n- ", $contractIssues);
        }

        return redirect()
            ->route(
                'payrolls.local.create',
                [
                    'period' => $period,
                ]
            )
            ->with('success', $successMessage);
    }

    /**
     * Allocate each monthly Contract History salary by its share of normal
     * paid hours in the selected month.
     *
     * Schedule rule used by this payroll code:
     * - Sunday is the weekly rest day (consistent with the calendar/overtime code).
     * - Every other calendar day represents 7 normal paid hours.
     * - Public holidays remain paid salary time for monthly employees.
     * - Actual attendance/absence is NOT used as the proration denominator.
     *
     * The monthly denominator is the actual normal paid-hours calendar for
     * that month, so a full-month contract always receives exactly its full
     * monthly salary, including in February or a month with public holidays.
     */
    private function calculateContractProration(iterable $histories, string $period): array
    {
        $periodStart = Carbon::createFromFormat('!Y-m-d', $period . '-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $hoursPerWorkday = self::NORMAL_PAID_HOURS_PER_WORKDAY;

        $periodWorkdays = 0;
        for ($date = $periodStart->copy(); $date->lte($periodEnd); $date->addDay()) {
            if (!$date->isSunday()) {
                $periodWorkdays++;
            }
        }

        $periodTotalHours = $periodWorkdays * $hoursPerWorkday;
        if ($periodTotalHours <= 0) {
            return [
                'period' => $period,
                'hours_per_workday' => $hoursPerWorkday,
                'period_workdays' => $periodWorkdays,
                'period_total_hours' => 0.0,
                'covered_hours' => 0.0,
                'basic_salary' => 0.0,
                'allowance' => 0.0,
                'segments' => [],
            ];
        }

        $items = collect($histories)
            ->filter(static fn ($history) => !empty($history->start_date))
            ->sortBy(static fn ($history) => (string) $history->start_date)
            ->values();

        $segments = [];
        $totalBasic = 0.0;
        $totalAllowance = 0.0;
        $coveredHours = 0.0;

        foreach ($items as $history) {
            $historyStart = Carbon::parse($history->start_date)->startOfDay();
            $historyEnd = ContractHistoryResolver::effectiveEnd($history);
            $segmentStart = $historyStart->gt($periodStart) ? $historyStart->copy() : $periodStart->copy();
            $segmentEnd = $historyEnd && $historyEnd->lt($periodEnd)
                ? $historyEnd->copy()
                : $periodEnd->copy();

            if ($segmentStart->gt($segmentEnd)) {
                continue;
            }

            $segmentWorkdays = 0;
            for ($date = $segmentStart->copy(); $date->lte($segmentEnd); $date->addDay()) {
                if (!$date->isSunday()) {
                    $segmentWorkdays++;
                }
            }

            $segmentHours = $segmentWorkdays * $hoursPerWorkday;
            if ($segmentHours <= 0) {
                continue;
            }

            $ratio = $segmentHours / $periodTotalHours;
            $monthlyBasic = max(0, (float) ($history->basic_salary ?? 0));
            // Keep the existing payroll formula authoritative: basic salary x level x 2%.
            $monthlyAllowance = max(0, (float) $this->calculateAllowance($history));
            // Round each segment before accumulating so the stored audit rows
            // add up exactly to the monthly payroll snapshot (2 decimal places).
            $proratedBasic = round($monthlyBasic * $ratio, 2);
            $proratedAllowance = round($monthlyAllowance * $ratio, 2);

            $segments[] = [
                'contract_history_id' => (int) ($history->id_contract_history ?? 0),
                'change_type' => (string) ($history->change_type ?? ''),
                'change_reason' => (string) ($history->change_reason ?? ''),
                'job_title' => (string) ($history->job_title ?? ''),
                'department' => (string) ($history->department ?? ''),
                'placement_area' => (string) ($history->placement_area ?? ''),
                'employment_type' => (string) ($history->employment_type ?? ''),
                'level' => $history->level,
                'category' => $history->category,
                'start_date' => $segmentStart->toDateString(),
                'end_date' => $segmentEnd->toDateString(),
                'monthly_basic_salary' => round($monthlyBasic, 2),
                'monthly_allowance' => round($monthlyAllowance, 2),
                'scheduled_workdays' => $segmentWorkdays,
                'scheduled_hours' => round($segmentHours, 2),
                'period_total_hours' => round($periodTotalHours, 2),
                'proration_ratio' => round($ratio, 10),
                'prorated_basic_salary' => round($proratedBasic, 2),
                'prorated_allowance' => round($proratedAllowance, 2),
                'is_bpjstk_active' => (bool) ($history->is_bpjstk_active ?? false),
                'is_bpjs_health_active' => (bool) ($history->is_bpjs_health_active ?? false),
                'use_manual_bpjs' => (bool) ($history->use_manual_bpjs ?? false),
                'manual_bpjs_tk_employee' => round((float) ($history->manual_bpjs_tk_employee ?? 0), 2),
                'manual_bpjs_ks_employee' => round((float) ($history->manual_bpjs_ks_employee ?? 0), 2),
                'manual_bpjs_company' => round((float) ($history->manual_bpjs_company ?? 0), 2),
                'ptkp_status' => (string) ($history->ptkp_status ?? ''),
                'ter_category' => (string) ($history->ter_category ?? ''),
            ];

            $totalBasic += $proratedBasic;
            $totalAllowance += $proratedAllowance;
            $coveredHours += $segmentHours;
        }

        return [
            'period' => $period,
            'hours_per_workday' => $hoursPerWorkday,
            'period_workdays' => $periodWorkdays,
            'period_total_hours' => round($periodTotalHours, 2),
            'covered_hours' => round($coveredHours, 2),
            'basic_salary' => round($totalBasic, 2),
            'allowance' => round($totalAllowance, 2),
            'segments' => $segments,
        ];
    }

    /**
     * Calculate unpaid absence or carry-over deductions using the Contract
     * History effective on each absence date. This prevents a mid-month
     * salary/level change from applying one blended daily rate to all absences.
     *
     * $phase = before_cutoff (current deduction) or on_after_cutoff (gantungan).
     */
    private function calculateContractAttendanceWageAdjustment(
        iterable $attendanceRecords,
        iterable $histories,
        string $period,
        int $cutoffDay,
        float $standardWorkDays,
        string $phase
    ): array {
        $days = 0.0;
        $basicDeduction = 0.0;
        $allowanceDeduction = 0.0;
        $uncoveredDates = [];
        $divisor = max(1.0, $standardWorkDays);

        foreach ($attendanceRecords as $record) {
            $status = $this->normalizeAttendanceStatus($record->status ?? null);
            $fraction = match ($status) {
                'A', 'I', 'S' => 1.0,
                'H0.5' => 0.5,
                default => 0.0,
            };
            if ($fraction <= 0) {
                continue;
            }

            $recordDate = $record->attendance_date instanceof Carbon
                ? $record->attendance_date->copy()->startOfDay()
                : Carbon::parse($record->attendance_date)->startOfDay();
            if ($recordDate->format('Y-m') !== $period) {
                continue;
            }

            $day = (int) $recordDate->format('d');
            $inPhase = $phase === 'before_cutoff'
                ? $day < $cutoffDay
                : ($phase === 'on_after_cutoff' ? $day >= $cutoffDay : true);
            if (!$inPhase) {
                continue;
            }

            $history = ContractHistoryResolver::uniqueForDate($histories, $recordDate);
            if (!$history) {
                $uncoveredDates[] = $recordDate->format('d/m/Y');
                continue;
            }

            $monthlyBasic = max(0, (float) ($history->basic_salary ?? 0));
            $monthlyAllowance = max(0, (float) $this->calculateAllowance($history));
            $days += $fraction;
            $basicDeduction += ($monthlyBasic / $divisor) * $fraction;
            $allowanceDeduction += ($monthlyAllowance / $divisor) * $fraction;
        }

        return [
            'days' => round($days, 1),
            'basic_deduction' => round($basicDeduction, 2),
            'allowance_deduction' => round($allowanceDeduction, 2),
            'total_deduction' => round($basicDeduction + $allowanceDeduction, 2),
            'uncovered_dates' => array_values(array_unique($uncoveredDates)),
        ];
    }

    // ============================================================
    // LOAD ATTENDANCE RECORDS
    // ============================================================
    //
    // INI SEKARANG MENJADI SOURCE OF TRUTH.
    //
    // Jangan membaca payrolls.daily_attendance untuk perhitungan.
    //
    // ============================================================

    private function loadAttendanceRecords(
        int $employeeId,
        string $period
    ) {
        $startDate =
            Carbon::createFromFormat(
                'Y-m-d',
                $period . '-01'
            )->startOfMonth();

        $endDate =
            $startDate->copy()->endOfMonth();

        return AttendanceRecord::query()
            ->where(
                'employee_id',
                $employeeId
            )
            ->whereBetween(
                'attendance_date',
                [
                    $startDate->format('Y-m-d'),
                    $endDate->format('Y-m-d'),
                ]
            )
            ->orderBy('attendance_date')
            ->get()
            ->keyBy(function ($record) {

                return Carbon::parse(
                    $record->attendance_date
                )->format('Y-m-d');
            });
    }

    // ============================================================
    // HITUNG GANTUNGAN CURRENT
    // ============================================================
    //
    // SOURCE:
    // attendance_records
    //
    // A     >= cutoff = 1
    // I     >= cutoff = 1
    // S     >= cutoff = 1
    // H0.5  >= cutoff = 0.5
    //
    // HB tidak pernah menjadi gantungan.
    //
    // ============================================================

    private function calculateCurrentGantungan(
        $attendanceRecords,
        int $cutoffDay
    ): float {

        $gantunganDays = 0.0;

        foreach (
            $attendanceRecords as $record
        ) {

            $status =
                $this->normalizeAttendanceStatus(
                    $record->status
                );

            if (
                !in_array(
                    $status,
                    [
                        'A',
                        'I',
                        'S',
                        'H0.5',
                    ],
                    true
                )
            ) {
                continue;
            }

            $date =
                $record->attendance_date instanceof Carbon
                    ? $record->attendance_date
                    : Carbon::parse(
                        $record->attendance_date
                    );

            /*
             * Tanggal sebelum cutoff masuk periode berjalan.
             * Tanggal cutoff dan sesudahnya masuk gantungan.
             */
            if (
                (int) $date->format('d')
                <
                $cutoffDay
            ) {
                continue;
            }

            if ($status === 'H0.5') {
                $gantunganDays += 0.5;
            } else {
                $gantunganDays += 1.0;
            }
        }

        return round(
            $gantunganDays,
            1
        );
    }

    // ============================================================
    // HOLIDAY MAP
    // ============================================================

    private function getHolidayMap(
        string $period
    ): array {

        $start =
            Carbon::createFromFormat(
                'Y-m-d',
                $period . '-01'
            )
                ->startOfMonth();

        $end =
            $start->copy()
                ->endOfMonth();

        $holidays =
            Holiday::query()
                ->where(
                    'is_active',
                    true
                )
                ->whereBetween(
                    'holiday_date',
                    [
                        $start->format('Y-m-d'),
                        $end->format('Y-m-d'),
                    ]
                )
                ->get();

        $map = [];

        foreach ($holidays as $holiday) {

            $date =
                Carbon::parse(
                    $holiday->holiday_date
                )
                    ->format('Y-m-d');

            $map[$date] = [
                'name' =>
                    $holiday->name,

                'type' =>
                    $holiday->type,
            ];
        }

        return $map;
    }

    // ============================================================
    // BUILD EFFECTIVE ATTENDANCE
    // ============================================================
    //
    // PRIORITY:
    //
    // 1. AttendanceRecord
    // 2. Holiday => HB
    // 3. Sunday => -
    // 4. Normal day => -
    //
    // AttendanceRecord selalu mengalahkan Holiday.
    //
    // Jadi kalau hari libur tetapi ada explicit A/I/H/C,
    // explicit attendance yang digunakan.
    //
    // ============================================================

    private function buildEffectiveDailyAttendance(
        $attendanceRecords,
        string $period,
        array $holidayMap
    ): array {

        $dailyAttendance = [];

        $start =
            Carbon::createFromFormat(
                'Y-m-d',
                $period . '-01'
            )
                ->startOfMonth();

        $end =
            $start->copy()
                ->endOfMonth();

        for (
            $date = $start->copy();
            $date->lte($end);
            $date->addDay()
        ) {

            $dateString =
                $date->format('Y-m-d');

            // ====================================================
            // EXPLICIT ATTENDANCE
            // ====================================================

            if (
                $attendanceRecords->has(
                    $dateString
                )
            ) {

                $record =
                    $attendanceRecords->get(
                        $dateString
                    );

                $status =
                    $this->normalizeAttendanceStatus(
                        $record->status
                    );

                /*
                 * Kalau record valid, record menang.
                 */
                if ($status !== '') {

                    $dailyAttendance[
                        $dateString
                    ] = $status;

                    continue;
                }

                /*
                 * Kalau record tidak valid,
                 * jangan membuat hari hilang.
                 *
                 * Lanjut ke holiday / Sunday / '-'.
                 */
            }

            // ====================================================
            // HOLIDAY
            // ====================================================

            if (
                array_key_exists(
                    $dateString,
                    $holidayMap
                )
            ) {

                $dailyAttendance[
                    $dateString
                ] = 'HB';

                continue;
            }

            // ====================================================
            // SUNDAY
            // ====================================================

            if (
                $date->isSunday()
            ) {

                $dailyAttendance[
                    $dateString
                ] = '-';

                continue;
            }

            // ====================================================
            // NORMAL DAY WITHOUT RECORD
            // ====================================================

            $dailyAttendance[
                $dateString
            ] = '-';
        }

        return $dailyAttendance;
    }

    // ============================================================
    // HITUNG GANTUNGAN PERIODE SEBELUMNYA
    // ============================================================
    //
    // SUMBER UTAMA:
    // attendance_records
    //
    // Hanya periode SEBELUMNYA yang dikonsumsi.
    //
    // Contoh:
    //
    // Juli:
    // 4 hari gantungan
    //
    // Agustus:
    // previous_gantungan = 4 hari Juli
    //
    // September:
    // TIDAK mengambil Juli lagi.
    //
    // September hanya mengambil gantungan Agustus.
    //
    // ============================================================

    private function calculatePreviousGantungan(
        Employee $employee,
        string $previousPeriod,
        float $standardWorkDays,
        ?Payroll $previousPayroll
    ): array {
        $savedPreviousDivisor = (int) ($previousPayroll?->standard_work_days ?? 0);
        if (in_array($savedPreviousDivisor, [26, 27], true)) {
            $standardWorkDays = (float) $savedPreviousDivisor;
        }


        // ========================================================
        // PRIORITAS 1: SNAPSHOT PAYROLL BULAN SEBELUMNYA
        // ========================================================
        //
        // Bila snapshot sudah memiliki nilai gantungan, gunakan
        // snapshot tersebut. Ini menjaga nominal historis agar tidak
        // berubah ketika gaji bulan berikutnya berubah.
        // ========================================================

        $snapshotDays =
            (float) (
                $previousPayroll?->gantungan_days
                ?? 0
            );

        $snapshotDeduction =
            (float) (
                $previousPayroll?->gantungan_deduction
                ?? 0
            );

        if (
            $previousPayroll
            && (
                $snapshotDays > 0
                ||
                $snapshotDeduction > 0
            )
        ) {
            return [
                'days' => round(
                    $snapshotDays,
                    1
                ),
                'deduction' => round(
                    $snapshotDeduction,
                    2
                ),
                'cutoff_day' =>
                    $previousPayroll->cutoff_day
                    ?? $this->getPeriodCutoffDay(
                        $previousPeriod
                    ),
                'basic_salary' =>
                    (float) (
                        $previousPayroll->basic_salary
                        ?? 0
                    ),
                'allowance' =>
                    (float) (
                        $previousPayroll->allowance
                        ?? 0
                    ),
                'basis_missing' => false,
            ];
        }

        // ========================================================
        // FALLBACK: ATTENDANCE BULAN SEBELUMNYA
        // ========================================================
        //
        // Ini penting untuk data historis yang terlanjur disimpan
        // sebelum snapshot gantungan diperbarui. Jadi Agustus tetap
        // bisa menemukan A/I/S/H0.5 Juli pada/setelah tanggal cutoff.
        // ========================================================

        $previousCutoffDay =
            $previousPayroll?->cutoff_day
            ?? $this->getPeriodCutoffDay(
                $previousPeriod
            );

        $records =
            $this->loadAttendanceRecords(
                (int) $employee->id_employee,
                $previousPeriod
            );

        $gantunganDays =
            $this->calculateCurrentGantungan(
                $records,
                (int) $previousCutoffDay
            );

        $previousPeriodContract = ContractHistoryResolver::forPayrollPeriod(
            $employee->contract?->histories ?? collect(),
            $previousPeriod
        );
        $previousPeriodHistory = $previousPeriodContract['status'] === 'ok'
            ? $previousPeriodContract['history']
            : null;

        $hasOffContractGantungan = false;
        if ($gantunganDays > 0) {
            $historiesForPreviousPeriod = $employee->contract?->histories ?? collect();
            foreach ($records as $record) {
                $status = $this->normalizeAttendanceStatus($record->status);
                if (!in_array($status, ['A', 'I', 'S', 'H0.5'], true)) {
                    continue;
                }

                $recordDate = $record->attendance_date instanceof Carbon
                    ? $record->attendance_date->copy()->startOfDay()
                    : Carbon::parse($record->attendance_date)->startOfDay();

                if ((int) $recordDate->format('d') < (int) $previousCutoffDay) {
                    continue;
                }

                if (ContractHistoryResolver::statusOnDate($historiesForPreviousPeriod, $recordDate) !== 'covered') {
                    $hasOffContractGantungan = true;
                    break;
                }
            }
        }

        // Tidak ada gantungan.
        if ($gantunganDays <= 0) {
            return [
                'days' => 0.0,
                'deduction' => 0.0,
                'cutoff_day' => $previousCutoffDay,
                'basic_salary' => (float) ($previousPayroll?->basic_salary ?? $previousPeriodHistory?->basic_salary ?? 0),
                'allowance' => (float) ($previousPayroll?->allowance ?? $previousPeriodHistory?->allowance ?? 0),
                'basis_missing' => false,
            ];
        }

        // ========================================================
        // SALARY BASIS BULAN SEBELUMNYA
        // ========================================================
        //
        // Prioritas:
        // 1. Payroll bulan sebelumnya
        // 2. Contract History yang mencakup bulan sebelumnya
        // ========================================================

        if ((!$previousPayroll && $previousPeriodContract['status'] !== 'ok') || $hasOffContractGantungan) {
            return [
                'days' => round($gantunganDays, 1),
                'deduction' => 0.0,
                'cutoff_day' => $previousCutoffDay,
                'basic_salary' => 0.0,
                'allowance' => 0.0,
                'basis_missing' => true,
            ];
        }

        $historiesForPreviousPeriod = $employee->contract?->histories ?? collect();
        $previousGantunganWage = $this->calculateContractAttendanceWageAdjustment(
            $records,
            $historiesForPreviousPeriod,
            $previousPeriod,
            (int) $previousCutoffDay,
            $standardWorkDays,
            'on_after_cutoff'
        );

        if (!empty($previousGantunganWage['uncovered_dates'])) {
            return [
                'days' => round($gantunganDays, 1),
                'deduction' => 0.0,
                'cutoff_day' => $previousCutoffDay,
                'basic_salary' => (float) ($previousPayroll?->basic_salary ?? 0),
                'allowance' => (float) ($previousPayroll?->allowance ?? 0),
                'basis_missing' => true,
            ];
        }

        $basicSalary = (float) ($previousPayroll?->basic_salary ?? $previousPeriodHistory?->basic_salary ?? 0);
        $allowance = (float) ($previousPayroll?->allowance ?? $previousPeriodHistory?->allowance ?? 0);
        $deduction = (float) $previousGantunganWage['total_deduction'];

        return [
            'days' =>
                round(
                    $gantunganDays,
                    1
                ),
            'deduction' =>
                round(
                    $deduction,
                    2
                ),
            'cutoff_day' =>
                $previousCutoffDay,
            'basic_salary' =>
                $basicSalary,
            'allowance' =>
                $allowance,
            'basis_missing' => false,
        ];
    }

    // ============================================================
    // LOCK / UNLOCK
    // ============================================================

    /**
     * Create replaceable default-H attendance rows for the post-cutoff
     * working days. Existing attendance (manual, fingerprint, maternity,
     * or otherwise) is deliberately preserved.
     *
     * These rows use source=cutoff_auto so later manual input and fingerprint
     * imports can replace them without unlocking the payroll period.
     */
    private function generateCutoffAutoAttendance(
        string $period,
        int $cutoffDay
    ): int {
        $periodStart = Carbon::createFromFormat('!Y-m-d', $period . '-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $cutoffDate = $periodStart->copy()->day($cutoffDay);

        // Use the same eligible local employee scope as the payroll export.
        // Do not limit this to employees who already have a payroll row:
        // some eligible employees may not yet have a row in `payrolls`.
        $employeesQuery = Employee::query()
            ->with('contract.histories');

        AttendanceEmployeeScope::applyPeriodEligibility($employeesQuery, $period);
        AttendanceEmployeeScope::applyForPeriod($employeesQuery, 'local', $period);
        $employees = $employeesQuery->get();

        if ($employees->isEmpty()) {
            return 0;
        }

        $employeeIds = $employees->pluck('id_employee')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($employeeIds === []) {
            return 0;
        }

        $holidayDates = Holiday::query()
            ->where('is_active', true)
            ->whereBetween('holiday_date', [
                $cutoffDate->toDateString(),
                $periodEnd->toDateString(),
            ])
            ->pluck('holiday_date')
            ->map(static fn ($date): string => Carbon::parse($date)->toDateString())
            ->flip()
            ->all();

        // Any existing row wins. Close must never replace a real/manual status.
        $existingKeys = [];
        $existingRecords = AttendanceRecord::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('attendance_date', [
                $cutoffDate->toDateString(),
                $periodEnd->toDateString(),
            ])
            ->get(['employee_id', 'attendance_date']);

        foreach ($existingRecords as $record) {
            $dateString = Carbon::parse($record->attendance_date)->toDateString();
            $existingKeys[(int) $record->employee_id . '|' . $dateString] = true;
        }

        $now = now();
        $rows = [];

        foreach ($employees as $employee) {
            $employeeId = (int) $employee->id_employee;
            $histories = $employee->contract?->histories ?? collect();

            for ($date = $cutoffDate->copy(); $date->lte($periodEnd); $date->addDay()) {
                $dateString = $date->toDateString();
                $key = $employeeId . '|' . $dateString;

                // Local payroll defaults are generated only for scheduled
                // working days covered by a contract, never Sundays/holidays.
                if ($date->isSunday() || isset($holidayDates[$dateString])) {
                    continue;
                }

                if (ContractHistoryResolver::statusOnDate($histories, $date) !== 'covered') {
                    continue;
                }

                if (isset($existingKeys[$key])) {
                    continue;
                }

                $rows[] = [
                    'employee_id' => $employeeId,
                    'attendance_date' => $dateString,
                    'status' => 'H',
                    'source' => 'cutoff_auto',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // Guard against duplicate employee/date entries in this batch.
                $existingKeys[$key] = true;
            }
        }

        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            // INSERT IGNORE also protects against a concurrent attendance write
            // when the employee/date unique key is present in the schema.
            $inserted += AttendanceRecord::query()->insertOrIgnore($chunk);
        }

        return $inserted;
    }

    public function lockCalculation(
        Request $request
    ) {
        abort_unless(
            $this->canManageCutoff(),
            403
        );

        $validated = $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],
            'cutoff_day' => [
                'required',
                'integer',
                'min:' . self::MIN_CUTOFF_DAY,
                'max:' . self::MAX_CUTOFF_DAY,
            ],
        ]);

        $period = $validated['period'];
        $cutoffDay = (int) $validated['cutoff_day'];

        $generatedCount = DB::transaction(function () use ($period, $cutoffDay): ?int {
            // Lock the period rows so repeated/concurrent Close requests stay idempotent.
            $payrollRows = Payroll::query()
                ->where('period_month', $period)
                ->lockForUpdate()
                ->get(['id_payroll', 'employee_id']);

            if ($payrollRows->isEmpty()) {
                return null;
            }

            $generated = $this->generateCutoffAutoAttendance(
                $period,
                $cutoffDay
            );

            Payroll::query()
                ->where('period_month', $period)
                ->update([
                    'cutoff_day' => $cutoffDay,
                    'is_locked' => true,
                    'locked_at' => now(),
                    'locked_by' => Auth::id(),
                    'status' => 'Approved',
                ]);

            CompanySetting::updateOrCreate(
                ['key' => 'attendance_cutoff_day:' . $period],
                ['value' => $cutoffDay]
            );

            return $generated;
        });

        if ($generatedCount === null) {
            return redirect()
                ->back()
                ->with(
                    'error',
                    'Tidak ada payroll untuk periode ini. Simpan absensi terlebih dahulu sebelum Close.'
                );
        }

        Log::info('payroll.local.cutoff_auto_attendance.generated', [
            'period' => $period,
            'cutoff_day' => $cutoffDay,
            'generated_h' => $generatedCount,
        ]);

        return redirect()
            ->back()
            ->with(
                'success',
                "Payroll periode {$period} berhasil di-Close. {$generatedCount} record H otomatis dibuat untuk hari kerja mulai tanggal {$cutoffDay} sampai akhir bulan. Record yang sudah ada tidak ditimpa; H otomatis tetap dapat dikoreksi melalui input manual atau import fingerprint setelah cut-off."
            );
    }

    public function requestUnlock(
        Request $request
    ) {

        $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],

            'reason' => [
                'required',
                'string',
                'max:255',
            ],
        ]);

        $period =
            $request->input('period');

        Payroll::where(
            'period_month',
            $period
        )
            ->update([

                'unlock_requested' =>
                    true,

                'unlock_reason' =>
                    $request->input('reason'),

                'requested_by' =>
                    Auth::id(),
            ]);

        return redirect()
            ->back()
            ->with(
                'success',
                'Pengajuan buka kunci berhasil dikirim ke Manager Keuangan.'
            );
    }

    public function unlockCalculation(
        Request $request
    ) {

        abort_unless(
            $this->isFinanceRole(),
            403
        );

        $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],
        ]);

        $period =
            $request->input('period');

        Payroll::where(
            'period_month',
            $period
        )
            ->update([

                'is_locked' =>
                    false,

                'locked_at' =>
                    null,

                'locked_by' =>
                    null,

                'unlock_requested' =>
                    false,

                'unlock_reason' =>
                    null,

                'requested_by' =>
                    null,

                'status' =>
                    'Draft',
            ]);

        return redirect()
            ->back()
            ->with(
                'success',
                "Kuncian Payroll periode {$period} berhasil dibuka kembali."
            );
    }

    public function rejectUnlock(
        Request $request
    ) {

        abort_unless(
            $this->isFinanceRole(),
            403
        );

        $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],
        ]);

        $period =
            $request->input('period');

        Payroll::where(
            'period_month',
            $period
        )
            ->update([

                'unlock_requested' =>
                    false,

                'unlock_reason' =>
                    null,

                'requested_by' =>
                    null,
            ]);

        return redirect()
            ->back()
            ->with(
                'info',
                "Permohonan buka kunci periode {$period} ditolak."
            );
    }

    // ============================================================
    // EXPORT BCA
    // ============================================================
    
    // ============================================================
    // PDF / EMAIL
    // ============================================================

    public function printPdf(
        string $uuid,
        ?string $period = null
    ) {

        $query =
            Payroll::with([
                'employee.contract.currentHistory',
                'employee.contract.histories',
            ])
                ->whereHas(
                    'employee',
                    function ($query) use ($uuid) {

                        $query->where(
                            'uuid',
                            $uuid
                        );
                    }
                );

        if ($period) {

            $query->where(
                'period_month',
                $period
            );

        } else {

            $query->latest(
                'period_month'
            );
        }

        $payroll =
            $query->firstOrFail();

        $periodHistory = ContractHistoryResolver::forPeriod(
            $payroll->employee?->contract?->histories ?? collect(),
            $payroll->period_month
        );
        if ($payroll->employee?->contract) {
            $payroll->employee->contract->setRelation('currentHistory', $periodHistory);
            $payroll->employee->setRelation('activeContract', $payroll->employee->contract);
        }

        $pdf =
            Pdf::loadView(
                'payrolls.local.pdf_slip',
                compact('payroll')
            )
                ->setPaper(
                    'a4',
                    'portrait'
                );

        return $pdf->stream(
            'Slip_Gaji_'
            . $payroll->employee->full_name
            . '_'
            . $payroll->period_month
            . '.pdf'
        );
    }

    public function sendEmail(
        string $uuid,
        ?string $period = null
    ) {

        $query =
            Payroll::with([
                'employee.contract.currentHistory',
                'employee.contract.histories',
            ])
                ->whereHas(
                    'employee',
                    function ($query) use ($uuid) {

                        $query->where(
                            'uuid',
                            $uuid
                        );
                    }
                );

        if ($period) {

            $query->where(
                'period_month',
                $period
            );

        } else {

            $query->latest(
                'period_month'
            );
        }

        $payroll =
            $query->firstOrFail();

        $periodHistory = ContractHistoryResolver::forPeriod(
            $payroll->employee?->contract?->histories ?? collect(),
            $payroll->period_month
        );
        if ($payroll->employee?->contract) {
            $payroll->employee->contract->setRelation('currentHistory', $periodHistory);
            $payroll->employee->setRelation('activeContract', $payroll->employee->contract);
        }

        $emailDestination =
            $payroll
                ->employee
                ->email;

        if (!$emailDestination) {

            return redirect()
                ->back()
                ->with(
                    'error',
                    'Email karyawan '
                    . $payroll->employee->full_name
                    . ' belum diisi di Master Karyawan.'
                );
        }

        $pdfBinary =
            Pdf::loadView(
                'payrolls.local.pdf_slip',
                compact('payroll')
            )
                ->setPaper(
                    'a4',
                    'portrait'
                )
                ->output();

        Mail::to(
            $emailDestination
        )->send(
            new SalarySlipMail(
                $payroll,
                $pdfBinary
            )
        );

        return redirect()
            ->back()
            ->with(
                'success',
                'Slip Gaji berhasil dikirim ke email: '
                . $emailDestination
            );
    }

    // ============================================================
    // MASTER BPJS / TER
    // ============================================================

    public function taxBpjsMaster()
    {
        abort_unless(
            $this->isFinanceRole(),
            403
        );

        $bpjsSettings = [

            'bpjs_tk_rate' =>
                CompanySetting::get(
                    'bpjs_tk_employee_rate',
                    2.0
                ),

            'bpjs_ks_rate' =>
                CompanySetting::get(
                    'bpjs_ks_employee_rate',
                    1.0
                ),

            'bpjs_ks_cap' =>
                CompanySetting::get(
                    'bpjs_ks_max_cap',
                    12000000
                ),

            'standard_work_days' =>
                $this->standardWorkDays(),

            'overtime_hour_rate' =>
                CompanySetting::get(
                    'overtime_hour_rate',
                    self::DEFAULT_OVERTIME_RATE
                ),

            'attendance_cutoff_day' =>
                CompanySetting::get(
                    'attendance_cutoff_day',
                    self::DEFAULT_CUTOFF_DAY
                ),
        ];

        $terCategories =
            $this->terCategories();

        return view(
            'payrolls.local.tax_bpjs_master',
            compact(
                'terCategories',
                'bpjsSettings'
            )
        );
    }

    public function updateBpjsSetting(
        Request $request
    ) {

        abort_unless(
            $this->isFinanceRole(),
            403
        );

        $request->validate([

            'bpjs_tk_employee_rate' =>
                'required|numeric|min:0|max:100',

            'bpjs_ks_employee_rate' =>
                'required|numeric|min:0|max:100',

            'bpjs_ks_max_cap' =>
                'required|numeric|min:0',

            'standard_work_days' =>
                'required|integer|in:26,27',

            'overtime_hour_rate' =>
                'required|numeric|min:0',
        ]);

        CompanySetting::updateOrCreate(
            [
                'key' =>
                    'bpjs_tk_employee_rate',
            ],
            [
                'value' =>
                    $request
                        ->bpjs_tk_employee_rate,
            ]
        );

        CompanySetting::updateOrCreate(
            [
                'key' =>
                    'bpjs_ks_employee_rate',
            ],
            [
                'value' =>
                    $request
                        ->bpjs_ks_employee_rate,
            ]
        );

        CompanySetting::updateOrCreate(
            [
                'key' =>
                    'bpjs_ks_max_cap',
            ],
            [
                'value' =>
                    $request
                        ->bpjs_ks_max_cap,
            ]
        );

        CompanySetting::updateOrCreate(
            [
                'key' =>
                    'standard_work_days',
            ],
            [
                'value' =>
                    $request
                        ->standard_work_days,
            ]
        );

        CompanySetting::updateOrCreate(
            [
                'key' =>
                    'overtime_hour_rate',
            ],
            [
                'value' =>
                    $request
                        ->overtime_hour_rate,
            ]
        );

        return redirect()
            ->back()
            ->with(
                'success',
                'Parameter BPJS dan payroll berhasil diperbarui.'
            );
    }

    // ============================================================
    // ATTENDANCE HELPERS
    // ============================================================

    /**
     * Prevent the payroll calendar from being used to create unregistered CM.
     * CM must be scheduled from Kelola CM so Stage 1 duration, delivery date,
     * supporting document, and the 45-day Stage 2 are tracked as one case.
     */
    private function validateMaternityCalendarEntries(
        array $payrolls,
        $employees,
        string $period
    ): void {
        $employeeIds = array_map('intval', array_keys($payrolls));
        if ($employeeIds === []) {
            return;
        }

        $periodEnd = Carbon::createFromFormat('!Y-m-d', $period . '-01')
            ->endOfMonth();

        $casesByEmployee = MaternityLeaveCase::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('leave_start_date', '<=', $periodEnd->toDateString())
            ->get()
            ->groupBy('employee_id');

        // Legacy P7 may already have CM rows on Sundays. Allow those existing
        // source=maternity values to pass through unchanged; do not permit a
        // new/manual Sunday CM value.
        $periodStart = Carbon::createFromFormat('!Y-m-d', $period . '-01')->toDateString();
        $legacyMaternitySundayKeys = [];
        $legacyMaternityRows = AttendanceRecord::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('attendance_date', [$periodStart, $periodEnd->toDateString()])
            ->where('source', 'maternity')
            ->get(['employee_id', 'attendance_date']);

        foreach ($legacyMaternityRows as $legacyRow) {
            $legacyDate = Carbon::parse($legacyRow->attendance_date);
            if ($legacyDate->isSunday()) {
                $legacyMaternitySundayKeys[
                    (int) $legacyRow->employee_id . '|' . $legacyDate->toDateString()
                ] = true;
            }
        }

        foreach ($payrolls as $employeeId => $data) {
            $employeeId = (int) $employeeId;
            $employee = $employees->get($employeeId);
            $daily = $data['daily_attendance'] ?? [];

            if (!$employee || !is_array($daily)) {
                continue;
            }

            foreach ($daily as $dateKey => $rawStatus) {
                if (!is_scalar($rawStatus)) {
                    continue;
                }

                $normalizedStatus = $this->normalizeAttendanceStatus($rawStatus);
                $date = $this->normalizeAttendanceDate($period, $dateKey);
                if (!$date) {
                    continue;
                }

                // CM durations are calendar-based, but Sundays are not CM
                // attendance rows. Ordinary Sunday attendance (e.g. security)
                // remains editable/importable under the existing Sunday rules.
                if ($date->isSunday()) {
                    $legacyKey = $employeeId . '|' . $date->toDateString();
                    if (
                        $normalizedStatus === 'CM'
                        && !isset($legacyMaternitySundayKeys[$legacyKey])
                    ) {
                        throw ValidationException::withMessages([
                            "payrolls.{$employeeId}.daily_attendance.{$dateKey}" =>
                                'Hari Minggu tetap masuk durasi kalender CM, tetapi tidak boleh dibuat sebagai record CM baru di absensi.',
                        ]);
                    }
                    continue;
                }

                $hasRegisteredWorkdaySchedule = ($casesByEmployee->get($employeeId) ?? collect())
                    ->contains(fn (MaternityLeaveCase $case) => $case->containsDate($date));

                $eligible = $employee->gender === 'P'
                    && (bool) $employee->is_active
                    && (bool) ($employee->contract?->is_active ?? false);

                if ($hasRegisteredWorkdaySchedule && $normalizedStatus !== 'CM') {
                    throw ValidationException::withMessages([
                        "payrolls.{$employeeId}.daily_attendance.{$dateKey}" =>
                            'Tanggal yang sudah dijadwalkan sebagai CM tidak dapat diubah atau dihapus dari kalender. Perubahan CM harus melalui pengelolaan kasus CM.',
                    ]);
                }

                if ($normalizedStatus === 'CM' && !$eligible) {
                    throw ValidationException::withMessages([
                        "payrolls.{$employeeId}.daily_attendance.{$dateKey}" =>
                            'CM hanya dapat dicatat untuk karyawan perempuan yang aktif dan memiliki kontrak aktif.',
                    ]);
                }

                if ($normalizedStatus === 'CM' && !$hasRegisteredWorkdaySchedule) {
                    throw ValidationException::withMessages([
                        "payrolls.{$employeeId}.daily_attendance.{$dateKey}" =>
                            'Tanggal CM harus didaftarkan melalui menu Kelola CM terlebih dahulu. Input kalender hanya dapat mengubah jadwal CM yang sudah terdaftar.',
                    ]);
                }
            }
        }
    }

    private function normalizeAttendanceDate(
        string $period,
        $dateKey
    ): ?Carbon {

        try {

            $date =
                Carbon::parse(
                    (string) $dateKey
                );

        } catch (Throwable) {

            return null;
        }

        if (
            $date->format('Y-m')
            !==
            $period
        ) {
            return null;
        }

        return $date->startOfDay();
    }

    private function normalizeAttendanceStatus(
        $status
    ): string {

        $status =
            strtoupper(
                trim(
                    (string) $status
                )
            );

        return in_array(
            $status,
            self::ATTENDANCE_STATUSES,
            true
        )
            ? $status
            : '';
    }

    // ============================================================
    // SUMMARY ATTENDANCE
    // ============================================================

    private function summarizeAttendance(
        array $dailyAttendance,
        string $period,
        int $cutoffDay
    ): array {

        $presentDays = 0.0;

        $unpaidAbsenceDays = 0.0;

        $paidAbsenceDays = 0.0;

        $maternityLeaveDays = 0.0;

        $normativeDays = 0.0;

        $currentUnpaidDays = 0.0;

        $holidayDays = 0.0;

        $start =
            Carbon::createFromFormat(
                'Y-m-d',
                $period . '-01'
            )
                ->startOfMonth();

        $end =
            $start->copy()
                ->endOfMonth();

        foreach (
            $dailyAttendance as
            $dateKey => $status
        ) {

            try {

                $date =
                    Carbon::parse(
                        $dateKey
                    );

            } catch (Throwable) {

                continue;
            }

            if (
                $date->lt($start)
                ||
                $date->gt($end)
            ) {
                continue;
            }

            $status =
                $this->normalizeAttendanceStatus(
                    $status
                );

            if ($status === '') {
                continue;
            }

            // Safety net for legacy P7 rows: Sunday CM is ignored by Sigma.
            // New CM schedules no longer create Sunday attendance records.
            if ($status === 'CM' && $date->isSunday()) {
                continue;
            }

            switch ($status) {

                case 'H':

                    $presentDays += 1;

                    break;

                case 'H0.5':

                    $presentDays += 0.5;

                    $unpaidAbsenceDays += 0.5;

                    if (
                        (int) $date->format('d')
                        <
                        $cutoffDay
                    ) {
                        $currentUnpaidDays += 0.5;
                    }

                    break;

                case 'A':
                case 'I':
                case 'S':

                    $unpaidAbsenceDays += 1;

                    if (
                        (int) $date->format('d')
                        <
                        $cutoffDay
                    ) {
                        $currentUnpaidDays += 1;
                    }

                    break;
                case 'SKD':
                case 'C':
                case 'M/HB':

                    // CM is counted separately below, not as paid absence.
                    $paidAbsenceDays += 1;

                    if ($status === 'M/HB') {
                        $normativeDays += 1;
                    }

                    break;

                case 'CM':

                    // CM remains a distinct normative day and paid wage entitlement.
                    $maternityLeaveDays += 1;
                    $normativeDays += 1;

                    break;


                case 'HB':

                    $paidAbsenceDays += 1;

                    $holidayDays += 1;

                    break;
            }
        }

        return [

            'present_days' =>
                round(
                    $presentDays,
                    1
                ),

            'unpaid_absence_days' =>
                round(
                    $unpaidAbsenceDays,
                    1
                ),

            'paid_absence_days' =>
                round(
                    $paidAbsenceDays,
                    1
                ),

            'paid_days' =>
                round(
                    $presentDays + $paidAbsenceDays + $maternityLeaveDays,
                    1
                ),

            'unpaid_days' =>
                round(
                    $unpaidAbsenceDays,
                    1
                ),

            'total_days' =>
                round(
                    $presentDays
                    +
                    $unpaidAbsenceDays
                    +
                    $paidAbsenceDays
                    +
                    $maternityLeaveDays,
                    1
                ),

            'normative_days' =>
                round(
                    $normativeDays,
                    1
                ),

            'holiday_days' =>
                round(
                    $holidayDays,
                    1
                ),

            'current_unpaid_days' =>
                round(
                    $currentUnpaidDays,
                    1
                ),

            'maternity_leave_days' =>
                round(
                    $maternityLeaveDays,
                    1
                ),

            /*
             * Sengaja tidak menggunakan gantungan_days
             * dari summary sebagai sumber payroll.
             *
             * Current gantungan dihitung langsung dari
             * AttendanceRecord melalui calculateCurrentGantungan().
             */
            'gantungan_days' => 0.0,
        ];
    }

    // ============================================================
    // MONEY
    // ============================================================

    private function cleanMoney(
        $value
    ): float {

        if (
            $value === null
            ||
            $value === ''
        ) {
            return 0.0;
        }

        $value =
            str_replace(
                [
                    'Rp',
                    'rp',
                    ' ',
                ],
                '',
                (string) $value
            );

        $value =
            preg_replace(
                '/[^0-9,.-]/',
                '',
                $value
            )
            ?? '';

        if (
            str_contains(
                $value,
                ','
            )
            &&
            str_contains(
                $value,
                '.'
            )
        ) {

            $value =
                str_replace(
                    '.',
                    '',
                    $value
                );

            $value =
                str_replace(
                    ',',
                    '.',
                    $value
                );

        } elseif (
            str_contains(
                $value,
                '.'
            )
        ) {

            $value =
                str_replace(
                    '.',
                    '',
                    $value
                );

        } elseif (
            str_contains(
                $value,
                ','
            )
        ) {

            $value =
                str_replace(
                    ',',
                    '.',
                    $value
                );
        }

        return is_numeric($value)
            ? (float) $value
            : 0.0;
    }

    // ============================================================
    // PPH 21 / TER
    // ============================================================

    /**
     * Resolve TER category from the employee contract.
     *
     * Contract.ter_category is the primary source of truth because
     * the company explicitly maintains TER A/B/C on Contract.
     *
     * Fallback to PTKP is retained for legacy records where
     * ter_category is still NULL.
     */
    private function resolveTerCategory($contract): string
    {
        $category =
            strtoupper(
                trim(
                    (string) (
                        $contract->ter_category
                        ?? ''
                    )
                )
            );

        if (
            in_array(
                $category,
                ['A', 'B', 'C'],
                true
            )
        ) {
            return $category;
        }

        return $this->deriveTerCategoryFromPtkp(
            $contract->ptkp_status
                ?? 'TK0'
        );
    }

    /**
     * Fallback mapping for legacy records.
     *
     * Official mapping:
     * A = TK/0, TK/1, K/0
     * B = TK/2, TK/3, K/1, K/2
     * C = K/3
     */
    private function deriveTerCategoryFromPtkp(
        mixed $ptkp
    ): string {
        $raw =
            strtoupper(
                trim(
                    (string) (
                        $ptkp
                        ?? ''
                    )
                )
            );

        $map = [
            'TK/0' => 'A',
            'TK0'  => 'A',

            'TK/1' => 'A',
            'TK1'  => 'A',
            'TK01' => 'A',

            'K/0'  => 'A',
            'K0'   => 'A',
            'K01'  => 'A',

            'TK/2' => 'B',
            'TK2'  => 'B',
            'TK02' => 'B',

            'TK/3' => 'B',
            'TK3'  => 'B',
            'TK03' => 'B',

            'K/1'  => 'B',
            'K1'   => 'B',
            'K02'  => 'B',

            'K/2'  => 'B',
            'K2'   => 'B',
            'K03'  => 'B',

            'K/3'  => 'C',
            'K3'   => 'C',
            'K04'  => 'C',
        ];

        return $map[$raw] ?? 'A';
    }

    /**
     * PTKP annual values used in the final/annual PPh21 calculation.
     *
     * The payroll system stores the normalized PTKP code on Contract.
     */
    private function ptkpAnnualValue(
        mixed $ptkp
    ): float {
        $raw =
            strtoupper(
                trim(
                    (string) (
                        $ptkp
                        ?? ''
                    )
                )
            );

        $map = [
            'TK/0' => 54000000,
            'TK0'  => 54000000,

            'TK/1' => 58500000,
            'TK1'  => 58500000,
            'TK01' => 58500000,

            'TK/2' => 63000000,
            'TK2'  => 63000000,
            'TK02' => 63000000,

            'TK/3' => 67500000,
            'TK3'  => 67500000,
            'TK03' => 67500000,

            'TK/4' => 72000000,
            'TK4'  => 72000000,
            'TK04' => 72000000,

            'K/0'  => 58500000,
            'K0'   => 58500000,
            'K01'  => 58500000,

            'K/1'  => 63000000,
            'K1'   => 63000000,
            'K02'  => 63000000,

            'K/2'  => 67500000,
            'K2'   => 67500000,
            'K03'  => 67500000,

            'K/3'  => 72000000,
            'K3'   => 72000000,
            'K04'  => 72000000,
        ];

        return (float) (
            $map[$raw]
            ?? 54000000
        );
    }

    /**
     * True when the current payroll is the employee's final tax month.
     *
     * December is always the final tax month. An actual exit_date within
     * the current month is also treated as the final tax month.
     *
     * We intentionally do not use end_date as the final-tax trigger because
     * contract periods may roll into another contract without ending the
     * employee's tax obligation.
     */
    private function isPph21FinalPeriod(
        string $period,
        $contract
    ): bool {
        try {
            $month =
                (int) Carbon::createFromFormat(
                    'Y-m',
                    $period
                )->format('m');
        } catch (Throwable) {
            $month = 0;
        }

        if ($month === 12) {
            return true;
        }

        $exitDate = $contract->exit_date ?? null;

        if (!$exitDate) {
            return false;
        }

        try {
            return Carbon::parse($exitDate)
                ->format('Y-m') === $period;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Progressive PPh21 under Article 17.
     *
     * PKP is already rounded down to full thousands before this method
     * is called.
     */
    private function calculateProgressivePph21(
        float $pkp
    ): float {
        $pkp = max(0, floor($pkp / 1000) * 1000);

        if ($pkp <= 0) {
            return 0.0;
        }

        $tax = 0.0;
        $remaining = $pkp;

        $brackets = [
            [
                'limit' => 60000000,
                'rate'  => 0.05,
            ],
            [
                'limit' => 190000000,
                'rate'  => 0.15,
            ],
            [
                'limit' => 250000000,
                'rate'  => 0.25,
            ],
            [
                'limit' => 4500000000,
                'rate'  => 0.30,
            ],
            [
                'limit' => null,
                'rate'  => 0.35,
            ],
        ];

        foreach ($brackets as $bracket) {
            if (
                $remaining <= 0
            ) {
                break;
            }

            $limit = $bracket['limit'];

            if ($limit === null) {
                $tax +=
                    $remaining
                    *
                    $bracket['rate'];

                $remaining = 0;
                break;
            }

            $taxable =
                min(
                    $remaining,
                    $limit
                );

            $tax +=
                $taxable
                *
                $bracket['rate'];

            $remaining -= $taxable;
        }

        return round(
            $tax,
            2
        );
    }

    /**
     * Final-month PPh21.
     *
     * For a full-year employee (December after a January start),
     * actual annual gross and permitted deductions are used.
     *
     * For an employee whose tax obligation starts/ends inside the year,
     * net income is annualized and the resulting annual tax is prorated
     * to the number of months in the part-year period.
     */
    private function calculateFinalPph21(
        Employee $employee,
        $contract,
        string $period,
        float $currentGrossSalary,
        float $currentBpjsTkDeduction
    ): float {
        $periodDate =
            Carbon::createFromFormat(
                'Y-m',
                $period
            );

        $year =
            (int) $periodDate->format('Y');

        $yearStart =
            $year . '-01';

        /*
         * Hanya payroll yang sudah disahkan/dibayarkan yang menjadi
         * dasar rekonsiliasi pajak. Draft adalah simulasi dan tidak
         * boleh ikut menjumlahkan bruto maupun PPh 21 sebelumnya.
         *
         * Status yang dianggap final mengikuti alur controller:
         * Approved = disahkan, Paid = sudah dibayarkan.
         */
        $previousPayrolls =
            Payroll::query()
                ->where(
                    'employee_id',
                    $employee->id_employee
                )
                ->where(
                    'period_month',
                    '>=',
                    $yearStart
                )
                ->where(
                    'period_month',
                    '<',
                    $period
                )
                ->whereIn('status', ['Approved', 'Paid'])
                ->orderBy('period_month')
                ->get([
                    'period_month',
                    'gross_salary',
                    'bpjs_tk_deduction',
                    'pph21_deduction',
                ]);

        $grossBeforeCurrent = 0.0;
        $retirementBeforeCurrent = 0.0;
        $pph21BeforeCurrent = 0.0;

        foreach ($previousPayrolls as $row) {
            // Net CM hold / settlement offset does not reduce the gross
            // income that was already included in the source payroll tax base.
            $grossBeforeCurrent += max(0, (float) ($row->gross_salary ?? 0));

            $retirementBeforeCurrent +=
                (float) (
                    $row->bpjs_tk_deduction
                    ?? 0
                );

            $pph21BeforeCurrent +=
                (float) (
                    $row->pph21_deduction
                    ?? 0
                );
        }

        // A settlement paid later is not a second taxable event in this model.
        // If HRD verified before a monthly payroll existed, its source-period
        // gross/PPh estimate is included from the un-offset daily accruals.
        $unoffsetAccruals = MaternityLeaveAccrual::query()
            ->whereNotNull('settlement_id')
            ->whereNull('payroll_id')
            ->whereBetween('attendance_date', [
                $yearStart . '-01',
                $periodDate->copy()->startOfMonth()->subDay()->toDateString(),
            ])
            ->where(function ($query): void {
                $query->whereNull('offset_payroll_id')
                    ->orWhereHas('offsetPayroll', function ($payrollQuery): void {
                        $payrollQuery->whereNotIn('status', ['Approved', 'Paid']);
                    });
            })
            ->get(['gross_amount', 'pph21_amount']);

        $grossBeforeCurrent += (float) $unoffsetAccruals->sum('gross_amount');
        $pph21BeforeCurrent += (float) $unoffsetAccruals->sum('pph21_amount');

        $actualGross =
            $grossBeforeCurrent
            +
            max(
                0,
                $currentGrossSalary
            );

        /*
         * PMK 168/2023 allows deductions for contributions related
         * to pension/old-age programs paid by the employee through
         * the employer. In this system bpjs_tk_deduction is the
         * employee-side BPJS TK deduction field.
         */
        $actualRetirement =
            max(
                0,
                $retirementBeforeCurrent
                +
                max(
                    0,
                    $currentBpjsTkDeduction
                )
            );

        /*
         * Determine the number of months in the relevant tax period.
         *
         * Full-year:
         *   Jan-Dec = 12 months.
         *
         * Part-year:
         *   start month through the current final month.
         */
        /*
         * Gunakan payroll final paling awal dalam tahun pajak jika ada.
         * Ini mencegah perpanjangan kontrak di tengah tahun menggeser
         * awal masa pajak karyawan lama.
         */
        $firstFinalPayrollPeriod = $previousPayrolls->first()?->period_month;

        if ($firstFinalPayrollPeriod) {
            $taxStart = Carbon::createFromFormat(
                'Y-m',
                substr((string) $firstFinalPayrollPeriod, 0, 7)
            )->startOfMonth();
        } else {
            $startDate = $contract->start_date
                ? Carbon::parse($contract->start_date)
                : $periodDate->copy()->startOfYear();

            $taxStart = $startDate->year < $year
                ? $periodDate->copy()->startOfYear()
                : Carbon::create($year, (int) $startDate->format('m'), 1);
        }

        $finalMonthDate = $periodDate->copy()->startOfMonth();

        if ($taxStart->gt($finalMonthDate)) {
            $taxStart = $finalMonthDate->copy();
        }

        $monthsInPartYear =
            (($finalMonthDate->year * 12) + $finalMonthDate->month)
            - (($taxStart->year * 12) + $taxStart->month)
            + 1;

        $monthsInPartYear =
            max(
                1,
                min(
                    12,
                    $monthsInPartYear
                )
            );

        $isFullYear =
            $monthsInPartYear === 12
            &&
            $taxStart->month === 1;

        if ($isFullYear) {
            $annualGross = $actualGross;
            $annualRetirement = $actualRetirement;
            $annualJobExpense =
                min(
                    $annualGross * 0.05,
                    6000000
                );
            $annualNet =
                max(
                    0,
                    $annualGross
                    -
                    $annualJobExpense
                    -
                    $annualRetirement
                );

            $ptkp =
                $this->ptkpAnnualValue(
                    $contract->ptkp_status
                        ?? 'TK0'
                );

            $pkp =
                max(
                    0,
                    floor(
                        max(
                            0,
                            $annualNet
                            -
                            $ptkp
                        )
                        / 1000
                    )
                    * 1000
                );

            $annualTax =
                $this->calculateProgressivePph21(
                    $pkp
                );

            return round(
                $annualTax
                -
                $pph21BeforeCurrent,
                2
            );
        }

        /*
         * Part-year employee:
         * annualize net income and prorate annual tax back to the
         * number of months in the part-year tax obligation.
         */
        $annualizedGross =
            $actualGross
            *
            (
                12
                /
                $monthsInPartYear
            );

        $annualizedRetirement =
            $actualRetirement
            *
            (
                12
                /
                $monthsInPartYear
            );

        $annualJobExpense =
            min(
                $annualizedGross * 0.05,
                6000000
            );

        $annualizedNet =
            max(
                0,
                $annualizedGross
                -
                $annualJobExpense
                -
                $annualizedRetirement
            );

        $ptkp =
            $this->ptkpAnnualValue(
                $contract->ptkp_status
                    ?? 'TK0'
            );

        $pkp =
            max(
                0,
                floor(
                    max(
                        0,
                        $annualizedNet
                        -
                        $ptkp
                    )
                    / 1000
                )
                * 1000
            );

        $annualTax =
            $this->calculateProgressivePph21(
                $pkp
            );

        $partYearTax =
            $annualTax
            *
            (
                $monthsInPartYear
                /
                12
            );

        return round(
            $partYearTax
            -
            $pph21BeforeCurrent,
            2
        );
    }

    /**
     * Estimate the ordinary monthly salary deductions for a CM accrual when
     * HRD verifies before the source-month payroll exists. The resulting NET
     * amount is snapshotted once; a later monthly payroll offsets that same
     * NET amount so no duplicate transfer occurs.
     *
     * @return array{gross_amount:float,bpjs_tk_amount:float,bpjs_ks_amount:float,pph21_amount:float,other_deductions_amount:float,net_amount:float}
     */
    public function estimateMaternityMonthlyComponents(
        Employee $employee,
        $contract,
        string $period
    ): array {
        // CM verification can happen before a monthly Payroll row exists.
        // It must use the exact same effective-hours proration as normal
        // payroll when salary/level changes during this month.
        $employee->loadMissing('contract.histories');
        $histories = $employee->contract?->histories ?? collect();
        $resolution = ContractHistoryResolver::forPayrollPeriod($histories, $period);

        if ($resolution['status'] !== 'ok') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'maternity_case' => sprintf(
                    'Contract History untuk estimasi akrual CM periode %s belum valid (%s). Perbaiki timeline sebelum verifikasi.',
                    $period,
                    $resolution['status']
                ),
            ]);
        }

        $proration = $this->calculateContractProration($resolution['histories'], $period);
        if (($proration['period_total_hours'] ?? 0) <= 0 || empty($proration['segments'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'maternity_case' => "Tidak ada jam kerja normal untuk menghitung estimasi akrual CM periode {$period}.",
            ]);
        }

        $basic = max(0, (float) $proration['basic_salary']);
        $allowance = max(0, (float) $proration['allowance']);
        $gross = round($basic + $allowance, 2);

        $tkRate = (float) CompanySetting::get('bpjs_tk_employee_rate', 2.0) / 100;
        $ksRate = (float) CompanySetting::get('bpjs_ks_employee_rate', 1.0) / 100;
        $ksCap = (float) CompanySetting::get('bpjs_ks_max_cap', 12000000);
        $bpjsTk = 0.0;
        $bpjsKs = 0.0;

        foreach ($proration['segments'] as $segment) {
            $ratio = (float) ($segment['proration_ratio'] ?? 0);
            if ($ratio <= 0) {
                continue;
            }

            if (!empty($segment['use_manual_bpjs'])) {
                $bpjsTk += (float) ($segment['manual_bpjs_tk_employee'] ?? 0) * $ratio;
                $bpjsKs += (float) ($segment['manual_bpjs_ks_employee'] ?? 0) * $ratio;
                continue;
            }

            $segmentWageBase = max(
                0,
                (float) ($segment['prorated_basic_salary'] ?? 0)
                + (float) ($segment['prorated_allowance'] ?? 0)
            );

            if (!empty($segment['is_bpjstk_active'])) {
                $bpjsTk += $segmentWageBase * $tkRate;
            }

            if (!empty($segment['is_bpjs_health_active'])) {
                $bpjsKs += min($segmentWageBase, $ksCap * $ratio) * $ksRate;
            }
        }

        $bpjsTk = round($bpjsTk, 2);
        $bpjsKs = round($bpjsKs, 2);

        // TER remains a single monthly withholding on aggregate monthly gross.
        // Use the last effective segment's PTKP/TER metadata for this month,
        // matching the ordinary PayrollController::store path.
        $taxHistory = $this->payrollTaxContractContext(
            $histories,
            $resolution['histories']->last() ?? $contract,
            $period
        );
        if ($this->isPph21FinalPeriod($period, $taxHistory)) {
            $pph21 = $this->calculateFinalPph21(
                $employee,
                $taxHistory,
                $period,
                $gross,
                $bpjsTk
            );
        } else {
            $rate = $this->calculateTerRateByCategory(
                $this->resolveTerCategory($taxHistory),
                $gross
            );
            $pph21 = $gross * $rate;
        }

        $pph21 = round(max(0, $pph21), 2);
        $net = round(max(0, $gross - $bpjsTk - $bpjsKs - $pph21), 2);

        return [
            'gross_amount' => $gross,
            'bpjs_tk_amount' => $bpjsTk,
            'bpjs_ks_amount' => $bpjsKs,
            'pph21_amount' => $pph21,
            'other_deductions_amount' => 0.0,
            'net_amount' => $net,
        ];
    }

    /**
     * Backward-compatible method name retained for older callers.
     * CM settlement is now already NET of source-month deductions, so this
     * method only returns the stored allocation summary and never charges tax
     * on the transfer month.
     */
    public function calculateMaternitySettlementTax(
        int $employeeId,
        float $settlementGross,
        string $paymentDate,
        int $excludeSettlementId
    ): array {
        $settlement = MaternityLeaveSettlement::query()
            ->whereKey($excludeSettlementId)
            ->where('employee_id', $employeeId)
            ->firstOrFail();

        return app(\App\Services\MaternityLeaveSettlementService::class)
            ->calculateTaxPreview($settlement, Carbon::parse($paymentDate));
    }

    private function terCategories(): array
    {
        return [
            'TER_A' => [
                'code' => 'A',
                'ptkp' => 'TK/0, TK/1, K/0',
                'description' =>
                    'Tidak kawin tanggungan 0-1 atau kawin tanpa tanggungan',
                'brackets' => [
                    ['max' => 5400000,    'rate' => 0.00],
                    ['max' => 5650000,    'rate' => 0.25],
                    ['max' => 5950000,    'rate' => 0.50],
                    ['max' => 6300000,    'rate' => 0.75],
                    ['max' => 6750000,    'rate' => 1.00],
                    ['max' => 7500000,    'rate' => 1.25],
                    ['max' => 8550000,    'rate' => 1.50],
                    ['max' => 9650000,    'rate' => 1.75],
                    ['max' => 10050000,   'rate' => 2.00],
                    ['max' => 10350000,   'rate' => 2.25],
                    ['max' => 10700000,   'rate' => 2.50],
                    ['max' => 11050000,   'rate' => 3.00],
                    ['max' => 11600000,   'rate' => 3.50],
                    ['max' => 12500000,   'rate' => 4.00],
                    ['max' => 13750000,   'rate' => 5.00],
                    ['max' => 15100000,   'rate' => 6.00],
                    ['max' => 16950000,   'rate' => 7.00],
                    ['max' => 19750000,   'rate' => 8.00],
                    ['max' => 24150000,   'rate' => 9.00],
                    ['max' => 26450000,   'rate' => 10.00],
                    ['max' => 28000000,   'rate' => 11.00],
                    ['max' => 30050000,   'rate' => 12.00],
                    ['max' => 32400000,   'rate' => 13.00],
                    ['max' => 35400000,   'rate' => 14.00],
                    ['max' => 39100000,   'rate' => 15.00],
                    ['max' => 43850000,   'rate' => 16.00],
                    ['max' => 47800000,   'rate' => 17.00],
                    ['max' => 51400000,   'rate' => 18.00],
                    ['max' => 56300000,   'rate' => 19.00],
                    ['max' => 62200000,   'rate' => 20.00],
                    ['max' => 68600000,   'rate' => 21.00],
                    ['max' => 77500000,   'rate' => 22.00],
                    ['max' => 89000000,   'rate' => 23.00],
                    ['max' => 103000000,  'rate' => 24.00],
                    ['max' => 125000000,  'rate' => 25.00],
                    ['max' => 157000000,  'rate' => 26.00],
                    ['max' => 206000000,  'rate' => 27.00],
                    ['max' => 337000000,  'rate' => 28.00],
                    ['max' => 454000000,  'rate' => 29.00],
                    ['max' => 550000000,  'rate' => 30.00],
                    ['max' => 695000000,  'rate' => 31.00],
                    ['max' => 910000000,  'rate' => 32.00],
                    ['max' => 1400000000, 'rate' => 33.00],
                    ['max' => 'Seterusnya', 'rate' => 34.00],
                ],
            ],

            'TER_B' => [
                'code' => 'B',
                'ptkp' => 'TK/2, TK/3, K/1, K/2',
                'description' =>
                    'Tidak kawin tanggungan 2-3 atau kawin tanggungan 1-2',
                'brackets' => [
                    ['max' => 6200000,     'rate' => 0.00],
                    ['max' => 6500000,     'rate' => 0.25],
                    ['max' => 6850000,     'rate' => 0.50],
                    ['max' => 7300000,     'rate' => 0.75],
                    ['max' => 9200000,     'rate' => 1.00],
                    ['max' => 10750000,    'rate' => 1.50],
                    ['max' => 11250000,    'rate' => 2.00],
                    ['max' => 11600000,    'rate' => 2.50],
                    ['max' => 12600000,    'rate' => 3.00],
                    ['max' => 13600000,    'rate' => 4.00],
                    ['max' => 14950000,    'rate' => 5.00],
                    ['max' => 16400000,    'rate' => 6.00],
                    ['max' => 18450000,    'rate' => 7.00],
                    ['max' => 21850000,    'rate' => 8.00],
                    ['max' => 26000000,    'rate' => 9.00],
                    ['max' => 27700000,    'rate' => 10.00],
                    ['max' => 29350000,    'rate' => 11.00],
                    ['max' => 31450000,    'rate' => 12.00],
                    ['max' => 33950000,    'rate' => 13.00],
                    ['max' => 37100000,    'rate' => 14.00],
                    ['max' => 41100000,    'rate' => 15.00],
                    ['max' => 45800000,    'rate' => 16.00],
                    ['max' => 49500000,    'rate' => 17.00],
                    ['max' => 53800000,    'rate' => 18.00],
                    ['max' => 58500000,    'rate' => 19.00],
                    ['max' => 64000000,    'rate' => 20.00],
                    ['max' => 71000000,    'rate' => 21.00],
                    ['max' => 80000000,    'rate' => 22.00],
                    ['max' => 93000000,    'rate' => 23.00],
                    ['max' => 109000000,   'rate' => 24.00],
                    ['max' => 129000000,   'rate' => 25.00],
                    ['max' => 163000000,   'rate' => 26.00],
                    ['max' => 211000000,   'rate' => 27.00],
                    ['max' => 374000000,   'rate' => 28.00],
                    ['max' => 459000000,   'rate' => 29.00],
                    ['max' => 555000000,   'rate' => 30.00],
                    ['max' => 704000000,   'rate' => 31.00],
                    ['max' => 957000000,   'rate' => 32.00],
                    ['max' => 1405000000,  'rate' => 33.00],
                    ['max' => 'Seterusnya', 'rate' => 34.00],
                ],
            ],

            'TER_C' => [
                'code' => 'C',
                'ptkp' => 'K/3',
                'description' =>
                    'Kawin tanggungan 3',
                'brackets' => [
                    ['max' => 6600000,    'rate' => 0.00],
                    ['max' => 6950000,    'rate' => 0.25],
                    ['max' => 7350000,    'rate' => 0.50],
                    ['max' => 7800000,    'rate' => 0.75],
                    ['max' => 8850000,    'rate' => 1.00],
                    ['max' => 9800000,    'rate' => 1.25],
                    ['max' => 10950000,   'rate' => 1.50],
                    ['max' => 11200000,   'rate' => 1.75],
                    ['max' => 12050000,   'rate' => 2.00],
                    ['max' => 12950000,   'rate' => 3.00],
                    ['max' => 14150000,   'rate' => 4.00],
                    ['max' => 15550000,   'rate' => 5.00],
                    ['max' => 17050000,   'rate' => 6.00],
                    ['max' => 19500000,   'rate' => 7.00],
                    ['max' => 22700000,   'rate' => 8.00],
                    ['max' => 26600000,   'rate' => 9.00],
                    ['max' => 28100000,   'rate' => 10.00],
                    ['max' => 30100000,   'rate' => 11.00],
                    ['max' => 32600000,   'rate' => 12.00],
                    ['max' => 35400000,   'rate' => 13.00],
                    ['max' => 38900000,   'rate' => 14.00],
                    ['max' => 43000000,   'rate' => 15.00],
                    ['max' => 47400000,   'rate' => 16.00],
                    ['max' => 51200000,   'rate' => 17.00],
                    ['max' => 55800000,   'rate' => 18.00],
                    ['max' => 60400000,   'rate' => 19.00],
                    ['max' => 66700000,   'rate' => 20.00],
                    ['max' => 74500000,   'rate' => 21.00],
                    ['max' => 83200000,   'rate' => 22.00],
                    ['max' => 95600000,   'rate' => 23.00],
                    ['max' => 110000000,  'rate' => 24.00],
                    ['max' => 134000000,  'rate' => 25.00],
                    ['max' => 169000000,  'rate' => 26.00],
                    ['max' => 221000000,  'rate' => 27.00],
                    ['max' => 390000000,  'rate' => 28.00],
                    ['max' => 463000000,  'rate' => 29.00],
                    ['max' => 561000000,  'rate' => 30.00],
                    ['max' => 709000000,  'rate' => 31.00],
                    ['max' => 965000000,  'rate' => 32.00],
                    ['max' => 1419000000, 'rate' => 33.00],
                    ['max' => 'Seterusnya', 'rate' => 34.00],
                ],
            ],
        ];
    }

    private function calculateTerRateByCategory(
        string $category,
        float $gross
    ): float {
        $category =
            strtoupper(
                trim(
                    $category
                )
            );

        $terKey =
            match ($category) {
                'B' => 'TER_B',
                'C' => 'TER_C',
                default => 'TER_A',
            };

        $brackets =
            $this->terCategories()[
                $terKey
            ]['brackets']
            ?? [];

        $gross = max(0, $gross);

        foreach ($brackets as $bracket) {
            if (
                $bracket['max'] === 'Seterusnya'
                ||
                $gross <= (float) $bracket['max']
            ) {
                return (
                    (float) $bracket['rate']
                ) / 100;
            }
        }

        return 0.0;
    }

    public function exportExcel(Request $request)
    {
        abort_unless(
            $this->canExportExcel(),
            403
        );

        $validated = $request->validate([
            'period' => [
                'required',
                'date_format:Y-m',
            ],
        ]);

        $period = $validated['period'];
        $attendanceScope = $this->attendanceScope($request);

        /*
         * Export mengikuti kelompok halaman Input Absensi:
         * Local mengecualikan Satpam/Security, sedangkan halaman Security
         * hanya memuat jabatan Satpam/Security dari current contract history.
         */
        $employeeQuery = Employee::query()->where('is_active', true);
        AttendanceEmployeeScope::applyForPeriod($employeeQuery, $attendanceScope, $period);
        $employeeCount = $employeeQuery->count();

        if ($employeeCount === 0) {
            return redirect()
                ->back()
                ->with(
                    'error',
                    'Tidak ada karyawan aktif untuk diexport.'
                );
        }

        // Instrumentasi sementara untuk memisahkan waktu query DB dan
        // total pembentukan workbook. Tidak mengubah isi maupun aturan export.
        $exportStartedAt = hrtime(true);
        $queryCount = 0;
        $queryTotalMs = 0.0;
        $queryMaxMs = 0.0;

        DB::listen(static function ($query) use (&$queryCount, &$queryTotalMs, &$queryMaxMs): void {
            $duration = (float) $query->time;
            $queryCount++;
            $queryTotalMs += $duration;
            $queryMaxMs = max($queryMaxMs, $duration);
        });

        try {
            $response = Excel::download(
                new PayrollLocalExport(
                    $period,
                    $this->userRole(),
                    $attendanceScope
                ),
                "Rekap_Payroll_Local_{$period}.xlsx"
            );

            Log::info('payroll.local.export.performance', [
                'period' => $period,
                'employee_count' => $employeeCount,
                'query_count' => $queryCount,
                'query_total_ms' => round($queryTotalMs, 2),
                'query_max_ms' => round($queryMaxMs, 2),
                'total_ms' => round((hrtime(true) - $exportStartedAt) / 1_000_000, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            ]);

            return $response;
        } catch (Throwable $exception) {
            Log::error('payroll.local.export.failed', [
                'period' => $period,
                'employee_count' => $employeeCount,
                'query_count' => $queryCount,
                'query_total_ms' => round($queryTotalMs, 2),
                'total_ms' => round((hrtime(true) - $exportStartedAt) / 1_000_000, 2),
                'exception' => $exception::class,
            ]);

            throw $exception;
        }
    }
    
    /**
 * Kirim slip gaji Local untuk karyawan yang dipilih.
 * Hanya Finance/Super Admin yang dapat menjalankan pengiriman massal.
 */
public function sendEmailBulk(Request $request)
{
    abort_unless($this->isFinanceRole(), 403);

    $validated = $request->validate([
        'period' => ['required', 'date_format:Y-m'],
        'employee_uuids' => ['required', 'array', 'min:1', 'max:500'],
        'employee_uuids.*' => ['required', 'string', 'uuid', 'distinct'],
    ]);

    $period = (string) $validated['period'];
    $employeeUuids = array_values(array_unique($validated['employee_uuids']));

    $employees = Employee::query()
        ->whereIn('uuid', $employeeUuids)
        ->get()
        ->keyBy('uuid');

    $payrolls = Payroll::query()
        ->where('period_month', $period)
        ->whereIn('employee_id', $employees->pluck('id_employee')->all())
        ->get()
        ->keyBy('employee_id');

    $batchUuid = (string) Str::uuid();
    $queued = 0;
    $skipped = 0;
    $alreadyQueued = 0;

    foreach ($employeeUuids as $employeeUuid) {
        $employee = $employees->get($employeeUuid);
        if (!$employee) {
            $skipped++;
            continue;
        }

        $employeeId = (int) $employee->id_employee;
        $payroll = $payrolls->get($employeeId);
        $email = trim((string) ($employee->email ?? ''));
        $status = 'queued';
        $errorMessage = null;

        if (!$payroll) {
            $status = 'skipped';
            $errorMessage = "Payroll periode {$period} tidak ditemukan.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $status = 'skipped';
            $email = '';
            $errorMessage = 'Email karyawan belum diisi atau tidak valid.';
        } else {
            $hasPendingEmail = DB::table('payroll_local_slip_email_logs')
                ->where('employee_id', $employeeId)
                ->where('period_month', $period)
                ->whereIn('status', ['queued', 'sending'])
                ->exists();

            if ($hasPendingEmail) {
                $alreadyQueued++;
                continue;
            }
        }

        $logId = DB::table('payroll_local_slip_email_logs')->insertGetId([
            'batch_uuid' => $batchUuid,
            'employee_id' => $employeeId,
            'period_month' => $period,
            'employee_name' => (string) ($employee->full_name ?: 'Karyawan'),
            'recipient_email' => $email !== '' ? $email : null,
            'status' => $status,
            'attempts' => 0,
            'error_message' => $errorMessage,
            'sent_at' => null,
            'requested_by' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($status === 'queued') {
            SendLocalSalarySlipEmail::dispatch((int) $logId);
            $queued++;
        } else {
            $skipped++;
        }
    }

    $message = "Periode {$period}: {$queued} slip masuk antrean, {$skipped} dilewati, {$alreadyQueued} sudah berada dalam antrean.";
    return redirect()->back()->with($queued > 0 ? 'success' : 'warning', $message);
}

}