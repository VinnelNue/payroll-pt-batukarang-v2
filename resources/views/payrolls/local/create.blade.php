@extends('layouts.app')

@section('title', 'Input Absensi & Variabel Gajian - Local')

@section('page_title', 'Form Input Absensi & Komponen Variabel - Local')

@push('styles')

<style>

    .attendance-select {
        -webkit-appearance: none !important;
        -moz-appearance: none !important;
        appearance: none !important;
        background-image: none !important;  
        padding: 0 !important;
        text-align: center !important;
        text-align-last: center !important;
        font-family: system-ui, -apple-system, BlinkMacSystemFont,
                     "Segoe UI", Roboto, Arial, sans-serif !important;
        font-weight: 800 !important;
        font-style: normal !important;
        cursor: pointer;
        transition: all .2s ease-in-out;
    }

    .status-bg-empty {
        background-color: #f8f9fa !important;
        color: #6c757d !important;
        font-weight: normal !important;
    }

    .status-bg-H {
        background-color: #ffffff !important;
        color: #198754 !important;
    }

    .status-bg-HB {
        background-color: #dcfce7 !important;
        color: #15803d !important;
        font-weight: 900 !important;
    }

    .status-bg-SKD {
        background-color: #e0f2fe !important;
        color: #0284c7 !important;
    }

    .status-bg-S {
        background-color: #fee2e2 !important;
        color: #dc2626 !important;
        font-weight: 900 !important;
    }

    .status-bg-C {
        background-color: #fef3c7 !important;
        color: #d97706 !important;
    }

    .status-bg-CM {
        background-color: #f3e8ff !important;
        color: #7e22ce !important;
    }

    .status-bg-MHB {
        background-color: #f3e8ff !important;
        color: #7e22ce !important;
        font-weight: 900 !important;
    }

    .status-bg-A {
        background-color: #fee2e2 !important;
        color: #dc2626 !important;
        font-weight: 900 !important;
    }

    .status-bg-H05 {
        background-color: #ffedd5 !important;
        color: #c2410c !important;
        font-weight: 900 !important;
    }

    .status-bg-I {
        background-color: #fee2e2 !important;
        color: #dc2626 !important;
        font-weight: 900 !important;
    }

    .status-bg-SUNDAY {
        background-color: #e9ecef !important;
        color: #6c757d !important;
        font-weight: 800 !important;
    }

    .attendance-select option {
        font-weight: bold;
        text-align: center;
        background-color: #ffffff;
        color: #333333;
    }

    .sunday-overtime-input {
        width: 100%;
        min-width: 34px;
        height: 20px;
        padding: 0 2px !important;
        border: 1px solid rgba(13, 110, 253, .25);
        border-radius: 0;
        font-size: .60rem;
        line-height: 1;
        text-align: center;
    }

    .sunday-overtime-label {
        display: block;
        font-size: .52rem;
        line-height: 1;
        color: #0d6efd;
        font-weight: 800;
        margin-top: 1px;
    }

    .cell-editable-draft {
        background-color: #fffbe2 !important;
    }

    .cell-locked {
        background-color: #f1f3f5 !important;
    }

    .timesheet-container {
        max-width: 100%;
        overflow-x: auto;
        white-space: nowrap;
    }

    .payroll-action-sticky {
        position: sticky;
        top: 12px;
        z-index: 1030;
        background: rgba(255,255,255,.96);
        backdrop-filter: blur(10px);
        -webkit-backdrop-filter: blur(10px);
        border: 1px solid rgba(0,0,0,.08);
        border-radius: 14px;
        padding: .75rem 1rem;
        margin-bottom: 1rem;
        box-shadow: 0 .35rem 1rem rgba(0,0,0,.10);
    }

    .payroll-action-sticky .action-status {
        font-size: .76rem;
    }

    .summary-box {
        min-width: 64px;
        padding: .25rem .35rem;
        border-radius: 8px;
        background: #fff;
        text-align: center;
    }

    .summary-value {
        font-size: .82rem;
        font-weight: 800;
        line-height: 1.05;
    }

    .summary-label {
        font-size: .58rem;
        color: #6c757d;
        line-height: 1.05;
        margin-top: 2px;
    }

    .finance-masked {
        color: #adb5bd;
        background: #f8f9fa;
    }

    .outer-badge {
        font-size: .60rem;
        letter-spacing: .02em;
    }

    .bpjs-auto {
        font-size: .58rem;
        color: #6c757d;
    }

    .bpjs-override {
        font-size: .58rem;
    }

    .employee-id-badge {
        font-size: .58rem;
    }

    /*
    |--------------------------------------------------------------------------
    | CONTRACT STATUS
    |--------------------------------------------------------------------------
    */

    .contract-status-badge {
        font-size: .60rem;
        font-weight: 800;
        letter-spacing: .02em;
    }

    .contract-expired-cell {
        background-color: #fff1f2 !important;
    }

    .contract-expired-select {
        background-color: #fff1f2 !important;
        color: #dc2626 !important;
        cursor: not-allowed !important;
        opacity: .90;
    }

    .contract-before-cell {
        background-color: #fff8e1 !important;
    }

    .contract-before-select {
        background-color: #fff8e1 !important;
        color: #b45309 !important;
        cursor: not-allowed !important;
        opacity: .90;
    }

    .contract-gap-cell {
        background-color: #fff4e5 !important;
    }

    .contract-overlap-cell {
        background-color: #fce7f3 !important;
    }

    @media (max-width: 768px) {

        .payroll-action-sticky {
            top: 8px;
            padding: .65rem;
        }

        .payroll-action-sticky .action-status {
            width: 100%;
            margin-bottom: .25rem;
        }

        .payroll-action-sticky .action-buttons {
            width: 100%;
        }

        .payroll-action-sticky .action-buttons button {
            flex: 1;
        }

    }



    .department-row td {
        background: linear-gradient(
            90deg,
            rgba(13, 110, 253, 0.10),
            rgba(13, 110, 253, 0.035)
        ) !important;
        border-top: 2px solid rgba(13, 110, 253, 0.20) !important;
        border-bottom: 1px solid rgba(13, 110, 253, 0.10) !important;
        padding: 0.75rem 1rem !important;
    }

    .department-toggle {
        cursor: pointer;
        user-select: none;
    }

    .department-toggle:hover {
        background-color: rgba(13, 110, 253, 0.06);
    }

    .department-chevron {
        transition: transform 0.2s ease;
    }

    .department-toggle[aria-expanded="false"] .department-chevron {
        transform: rotate(-90deg);
    }

</style>

@endpush

@section('content')

@php

$userRole = Auth::user()->role ?? '';

$isFinanceRole = in_array(
    $userRole,
    ['manager_keuangan', 'super_admin'],
    true
);

$isHeadHrd = in_array(
    $userRole,
    ['head_hrd', 'kepala_hrd'],
    true
);

$isHrd = $userRole === 'hrd';

$canAttendanceImportExport =
    $isFinanceRole
    || $isHeadHrd
    || $isHrd;

$showFinancialColumns =
    $isFinanceRole
    || $isHeadHrd;

$canManageCutoff =
    $isFinanceRole
    || $isHeadHrd;

$lockedState =
    (bool) ($isLocked ?? false);

$cutoffDay =
    (int) (
        $cutoffDay
        ?? $savedCutoffDay
        ?? 26
    );

$currentPeriod =
    \Carbon\Carbon::parse(
        ($period ?? date('Y-m')) . '-01'
    );

$startDate =
    $currentPeriod
        ->copy()
        ->startOfMonth();

$endDate =
    $currentPeriod
        ->copy()
        ->endOfMonth();

$datePeriod =
    \Carbon\CarbonPeriod::create(
        $startDate,
        $endDate
    );

$totalDaysCount =
    iterator_count(
        \Carbon\CarbonPeriod::create(
            $startDate,
            $endDate
        )
    );

$employeesByDepartment =
    $employees->groupBy(
        function ($employee) use ($currentPeriod) {
            $histories = $employee->contract?->histories ?? collect();
            $periodHistory = \App\Support\ContractHistoryResolver::forPeriod(
                $histories,
                $currentPeriod
            );

            return $periodHistory?->department ?? 'Tanpa Department';
        }
    );

$totalEmployeeCount =
    $employees->count();


/*
|--------------------------------------------------------------------------
| HOLIDAY MASTER
|--------------------------------------------------------------------------
|
| Dibuat SEKALI untuk seluruh employee.
|
*/

$holidayData = [];

foreach ($holidays ?? [] as $holiday) {

    $holidayDate =
        $holiday->holiday_date;

    if (!$holidayDate) {
        continue;
    }

    $holidayDate =
        $holidayDate instanceof \Carbon\Carbon
            ? $holidayDate
            : \Carbon\Carbon::parse(
                $holidayDate
            );

    if (
        $holidayDate->format('Y-m')
        !== $currentPeriod->format('Y-m')
    ) {
        continue;
    }

    $holidayData[
        $holidayDate->format('Y-m-d')
    ] = [
        'name' =>
            $holiday->name,

        'type' =>
            $holiday->type,
    ];
}


/*
|--------------------------------------------------------------------------
| BPJS PREVIEW SETTING
|--------------------------------------------------------------------------
*/

$tkRatePreview =
    (float) \App\Models\CompanySetting::get(
        'bpjs_tk_employee_rate',
        2.0
    ) / 100;

$ksRatePreview =
    (float) \App\Models\CompanySetting::get(
        'bpjs_ks_employee_rate',
        1.0
    ) / 100;

$ksCapPreview =
    (float) \App\Models\CompanySetting::get(
        'bpjs_ks_max_cap',
        12000000
    );


$recapColspan = 9;

$bpjsColspan =
    $showFinancialColumns
        ? 2
        : 0;

$financeColspan =
    $showFinancialColumns
        ? 4
        : 0;

$tableColspan =
    3
    + $totalDaysCount
    + $recapColspan
    + $bpjsColspan
    + $financeColspan;

@endphp


<div class="container-fluid p-0">

{{-- ============================================================
     HEADER
============================================================ --}}

<div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">

        <div>

            <h5 class="fw-bold text-dark m-0 d-flex align-items-center gap-2">

                <i class="fa-solid fa-calendar-check text-primary"></i>

                <span>
                    Input Absensi Harian & Rekap Payroll
                </span>

            </h5>

            <p class="text-muted small m-0 mt-1">

                Cut-off berlaku per periode.

                Tanggal 01 s/d {{ $cutoffDay - 1 }}
                masuk payroll bulan berjalan;

                tanggal cutoff dan setelahnya tetap menjadi draft; bila
                A/I/S/H0.5 menjadi gantungan bulan berikutnya.

                Tanda "-" hanya placeholder tampilan dan bukan record absensi.
                Standar pembagi gaji harian periode ini:
                <strong>{{ number_format((float) ($standardWorkDays ?? 26), 0, ',', '.') }} hari</strong>.

            </p>

        </div>


        <div class="d-flex align-items-center gap-2">

            @if($isFinanceRole)

                <a href="{{ route(
                    'payrolls.local.export-bca',
                    ['period' => $period ?? date('Y-m')]
                ) }}"
                   class="btn btn-outline-success btn-sm px-3 py-2 rounded-3 fw-semibold">

                    <i class="fa-solid fa-file-csv me-1"></i>

                    Export CSV BCA

                </a>

            @endif

            @if($canAttendanceImportExport)

                <a href="{{ route(
                    'payrolls.local.export-excel',
                    ['period' => $period ?? date('Y-m')]
                ) }}"
                   class="btn btn-outline-primary btn-sm px-3 py-2 rounded-3 fw-semibold">

                    <i class="fa-solid fa-file-excel me-1"></i>

                    Export Excel

                </a>

            @endif

            @if($isHrd || $isHeadHrd || $userRole === 'super_admin')
                <a href="{{ route('payrolls.local.maternity.index') }}"
                   class="btn btn-outline-purple btn-sm px-3 py-2 rounded-3 fw-semibold"
                   style="border-color:#7e22ce;color:#7e22ce;">
                    <i class="fa-solid fa-baby me-1"></i>
                    Kelola CM
                </a>
            @endif

            <a href="{{ route('payrolls.local.index') }}"
               class="btn btn-outline-secondary btn-sm px-3 py-2 rounded-3 fw-medium">

                <i class="fa-solid fa-arrow-left me-1"></i>

                Kembali ke Rekap

            </a>

        </div>

    </div>


    <hr class="my-3 opacity-10">


    @if(session('success'))

        <div class="alert alert-success border-0 rounded-3 mb-3 py-2 px-3 small">

            <i class="fa-solid fa-circle-check me-1"></i>

            {{ session('success') }}

        </div>

    @endif


    @if(session('error'))

        <div class="alert alert-danger border-0 rounded-3 mb-3 py-2 px-3 small">

            <i class="fa-solid fa-circle-exclamation me-1"></i>

            {{ session('error') }}

        </div>

    @endif


    @if($errors->any())

        <div class="alert alert-danger border-0 rounded-3 mb-3 py-2 px-3 small">

            <div class="fw-bold mb-1">

                <i class="fa-solid fa-triangle-exclamation me-1"></i>

                Terjadi kesalahan:

            </div>

            @foreach($errors->all() as $error)

                <div>
                    {{ $error }}
                </div>

            @endforeach

        </div>

    @endif


    <div class="row g-3">

        {{-- IMPORT INFO --}}

        @if($canAttendanceImportExport)

        <div class="col-lg-4">

            <div class="p-3 rounded-4 bg-success bg-opacity-10 border border-success border-opacity-25 h-100">

                <div class="d-flex align-items-center gap-2 mb-2">

                    <div
                        class="bg-success text-white rounded-3 p-2 d-flex align-items-center justify-content-center"
                        style="width:32px;height:32px;"
                    >
                        <i class="fa-solid fa-file-zipper"></i>
                    </div>

                    <h6 class="fw-bold text-success m-0">
                        Import Log Mesin Fingerprint
                    </h6>

                </div>

                <p class="text-muted small mb-2">
                    Upload
                    <strong>.ZIP</strong>
                    atau file Excel/CSV absensi mesin.
                </p>

                <form
                    action="{{ route('payrolls.local.import') }}"
                    method="POST"
                    enctype="multipart/form-data"
                    class="row g-2"
                >
                    @csrf

                    <input
                        type="hidden"
                        name="period_month"
                        value="{{ $period ?? date('Y-m') }}"
                    >

                    <div class="col-7">
                        <input
                            type="file"
                            name="file"
                            accept=".zip,.xlsx,.xls,.csv"
                            required
                            class="form-control form-control-sm bg-white border-success border-opacity-25 rounded-3"
                        >
                    </div>

                    <div class="col-5">
                        <button
                            type="submit"
                            class="btn btn-success btn-sm fw-bold w-100 rounded-3 shadow-sm"
                        >
                            <i class="fa-solid fa-file-import me-1"></i>
                            Import Log
                        </button>
                    </div>
                </form>

                <div
                    class="mt-2 text-muted"
                    style="font-size:.70rem;"
                >
                    Data absensi dari mesin menjadi AttendanceRecord dan
                    tetap dapat disesuaikan manual selama periode masih dapat diedit.
                </div>

            </div>

        </div>


        @endif

        {{-- PERIOD + CUTOFF --}}

        <div class="col-lg-8">

            <div class="p-3 rounded-4 bg-light border border-secondary border-opacity-10 h-100 d-flex flex-column justify-content-center">

                <div class="d-flex justify-content-between align-items-center mb-2">

                    <label class="form-label fw-bold text-dark small text-uppercase tracking-wider m-0">
                        <i class="fa-regular fa-calendar-days text-primary me-1"></i>
                        Periode & Cut-off
                    </label>

                    @if($lockedState)

                        <span class="badge bg-danger-subtle text-danger border border-danger rounded-pill px-3 py-1 fw-bold">
                            <i class="fa-solid fa-lock me-1"></i>
                            Closed s/d Tgl {{ $cutoffDay - 1 }}
                        </span>

                    @else

                        <span class="badge bg-success-subtle text-success border border-success rounded-pill px-3 py-1 fw-bold">
                            <i class="fa-solid fa-lock-open me-1"></i>
                            Open
                        </span>

                    @endif

                </div>


                <div class="row g-2 align-items-center">

                    {{-- PERIOD --}}

                    <div class="col-md-6">

                        <form
                            id="periodForm"
                            method="GET"
                            action="{{ route('payrolls.local.create') }}"
                        >
                            <div class="input-group input-group-sm">

                                <span class="input-group-text bg-white border-end-0 text-muted">
                                    <i class="fa-regular fa-calendar"></i>
                                </span>

                                <input
                                    type="month"
                                    name="period"
                                    class="form-control border-start-0 fw-bold text-dark"
                                    value="{{ old(
                                        'period',
                                        $period ?? date('Y-m')
                                    ) }}"
                                    onchange="this.form.submit()"
                                    required
                                >

                            </div>
                        </form>

                    </div>


                    {{-- CUTOFF --}}

                    <div class="col-md-6">

                        @if($canManageCutoff)

                            <form
                                id="cutoffForm"
                                method="POST"
                                action="{{ route('payrolls.local.cutoff.update') }}"
                            >

                                @csrf

                                <input
                                    type="hidden"
                                    name="period"
                                    value="{{ $period ?? date('Y-m') }}"
                                >

                                <div class="input-group input-group-sm">

                                    <span class="input-group-text bg-primary bg-opacity-10 border-end-0 text-primary fw-bold">
                                        Draft Mulai
                                    </span>

                                    <select
                                        name="cutoff_day"
                                        class="form-select border-start-0 fw-bold text-primary"
                                        onchange="this.form.submit()"
                                        {{ $lockedState ? 'disabled' : '' }}
                                    >

                                        @for($day = 20; $day <= 28; $day++)

                                            <option
                                                value="{{ $day }}"
                                                {{ $cutoffDay == $day ? 'selected' : '' }}
                                            >
                                                Tanggal {{ $day }}
                                            </option>

                                        @endfor

                                    </select>

                                </div>

                            </form>

                        @else

                            <div class="input-group input-group-sm">

                                <span class="input-group-text bg-secondary bg-opacity-10 border-end-0 text-secondary fw-bold">
                                    Draft mulai
                                </span>

                                <input
                                    type="text"
                                    class="form-control border-start-0 fw-bold text-secondary"
                                    value="Mulai tanggal {{ $cutoffDay }}"
                                    readonly
                                >

                            </div>

                        @endif

                    </div>

                </div>


                @if($canManageCutoff)
                    <div class="small text-primary fw-semibold mt-2">
                        Cut-off periode dapat dipilih fleksibel dari tanggal
                        20
                        sampai
                        28.
                    </div>
                @endif


                <div
                    class="d-flex align-items-center gap-1 text-muted small mt-2"
                    style="font-size:.76rem;"
                >
                    <i class="fa-solid fa-circle-info text-primary"></i>

                    <span>

                        <strong>
                            01–{{ $cutoffDay - 1 }}
                        </strong>
                        = payroll bulan ini sesuai cut-off periode.

                        <strong>
                            {{ $cutoffDay }}–{{ $endDate->format('d') }}
                        </strong>
                        = attendance lanjutan.

                        A/I/S/H0.5 pada rentang ini menjadi gantungan bulan berikutnya.

                    </span>

                </div>

            </div>

        </div>

    </div>

<form id="mainPayrollForm"
      action="{{ route('payrolls.local.store') }}"
      method="POST">

    @csrf


    <input type="hidden"
           name="period_month"
           value="{{ $period ?? date('Y-m') }}">


    <input type="hidden"
           name="cutoff_day_submit"
           value="{{ $cutoffDay }}">


    {{-- ========================================================
         STICKY ACTION
    ======================================================== --}}

    <div class="payroll-action-sticky">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">

            <div class="action-status d-flex align-items-center gap-3 text-muted flex-wrap">

                <div class="d-flex align-items-center gap-1">

                    <i class="fa-solid fa-users text-primary"></i>

                    <strong>
                        {{ $totalEmployeeCount }}
                    </strong>

                    Employee

                </div>


                <div>

                    <span class="badge bg-secondary opacity-25 me-1">
                        &nbsp;
                    </span>

                    01–{{ $cutoffDay - 1 }}:

                    <strong>
                        {{ $lockedState ? 'Locked' : 'Open' }}
                    </strong>

                </div>


                <div>

                    <span class="badge bg-warning me-1">
                        &nbsp;
                    </span>

                    {{ $cutoffDay }}–{{ $endDate->format('d') }}:

                    <strong>
                        {{ $isNextPeriodLocked
                            ? 'Locked by next period'
                            : 'Draft'
                        }}
                    </strong>

                </div>

            </div>


            <div class="action-buttons d-flex align-items-center gap-2">

                @if($lockedState && $isFinanceRole)

                    <button type="submit"
                            form="formUnlockPayroll"
                            class="btn btn-outline-warning fw-bold px-3 py-2 rounded-3 shadow-sm">

                        <i class="fa-solid fa-lock-open me-1"></i>

                        Unlock Period

                    </button>

                @endif


                <button type="submit"
                        class="btn {{ $lockedState ? 'btn-primary' : 'btn-success' }} px-3 py-2 fw-bold rounded-3 shadow-sm">

                    <i class="fa-solid fa-floppy-disk me-1"></i>

                    {{ $lockedState
                        ? 'Simpan Sisa Tanggal'
                        : 'Simpan Absensi'
                    }}

                </button>


                @if(!$lockedState && $canManageCutoff)

                    <button type="submit"
                            form="formLockPayroll"
                            class="btn btn-dark px-3 py-2 fw-bold rounded-3 shadow-sm"
                            onclick="return confirm('Close periode {{ $period }}? Tanggal 01–{{ $cutoffDay - 1 }} dikunci; tanggal {{ $cutoffDay }} dan setelahnya tetap draft.');">

                        <i class="fa-solid fa-lock me-1"></i>

                        Close / Lock 01–{{ $cutoffDay - 1 }}

                    </button>

                @endif

            </div>

        </div>

    </div>


    {{-- ========================================================
         TABLE
    ======================================================== --}}

    <div class="card border-0 shadow-sm rounded-4 bg-white overflow-hidden mb-4">

        <div class="table-responsive timesheet-container">

            <table class="table table-hover align-middle mb-0 text-nowrap table-bordered fs-7">

                <thead>

                    <tr class="bg-dark text-white text-center align-middle small text-uppercase tracking-wider">

                        <th rowspan="2"
                            class="py-3 px-2 bg-dark text-white"
                            style="width:45px;">

                            No

                        </th>


                        <th rowspan="2"
                            class="py-3 px-3 text-start bg-dark text-white"
                            style="min-width:250px;">

                            Karyawan & Jabatan

                        </th>


                        <th rowspan="2"
                            class="py-3 px-3 text-start bg-dark text-white"
                            style="min-width:170px;">

                            Level, Kat & TER

                        </th>


                        <th colspan="{{ $totalDaysCount }}"
                            class="py-2 bg-primary bg-gradient text-white fw-bold">

                            <i class="fa-solid fa-calendar-days me-1"></i>

                            Kalender Absensi
                            {{ $currentPeriod->format('F Y') }}

                        </th>


                        <th colspan="{{ $recapColspan }}"
                            class="py-2 bg-info bg-gradient text-dark fw-bold">

                            Rekap Absensi

                        </th>


                        @if($showFinancialColumns)

                            <th colspan="2"
                                class="py-2 bg-warning bg-gradient text-dark fw-bold">

                                BPJS

                            </th>


                            <th colspan="{{ $financeColspan }}"
                                class="py-2 bg-success bg-gradient text-white fw-bold">

                                <i class="fa-solid fa-hand-holding-dollar me-1"></i>

                                Variabel Finansial

                            </th>

                        @endif

                    </tr>


                    <tr class="text-center align-middle small fw-bold">

                        @foreach(\Carbon\CarbonPeriod::create($startDate, $endDate) as $dt)

                            @php

                                $dayNum =
                                    (int) $dt->format('d');

                                $isDraftDate =
                                    $dayNum >= $cutoffDay;

                                $headerDate =
                                    $dt->format('Y-m-d');

                                $isHolidayHeader =
                                    isset(
                                        $holidayData[$headerDate]
                                    );

                                $isSundayHeader =
                                    $dt->isSunday();

                                $isRedDateHeader =
                                    $isSundayHeader || $isHolidayHeader;

                            @endphp


                            <th class="p-1 {{ $isDraftDate ? 'bg-warning bg-opacity-25 text-dark' : 'bg-light text-dark' }}"
                                style="width:38px;font-size:.72rem;"
                                @if($isHolidayHeader)
                                    title="{{ $holidayData[$headerDate]['name'] }}"
                                @elseif($isSundayHeader)
                                    title="Hari Minggu"
                                @endif>

                                <div class="{{ $isRedDateHeader ? 'text-danger fw-bold' : 'text-dark fw-semibold' }}">
                                    {{ $dt->format('d') }}
                                </div>


                                <div class="{{ $isRedDateHeader ? 'text-danger fw-semibold' : ($isDraftDate ? 'text-dark fw-semibold' : 'text-muted fw-normal') }}"
                                     style="font-size:.6rem;">

                                    {{ $dt->format('M') }}

                                </div>


                                @if($isHolidayHeader)

                                    <div class="text-danger fw-bold"
                                         style="font-size:.52rem;">

                                        HB

                                    </div>

                                @endif

                            </th>

                        @endforeach


                        <th class="bg-success bg-opacity-10 text-success"
                            style="min-width:72px;">

                            Hadir

                        </th>


                        <th class="bg-danger bg-opacity-10 text-danger"
                            style="min-width:85px;">

                            Absen Tdk Dibayar

                        </th>


                        <th class="bg-success bg-opacity-10 text-success"
                            style="min-width:80px;">

                            Absen Dibayar

                        </th>

                        <th class="bg-success bg-opacity-10 text-success"
                            style="min-width:82px;">

                            Hari Dibayar

                        </th>

                        <th class="bg-primary bg-opacity-10 text-primary"
                            style="min-width:70px;">

                            Σ Absen

                        </th>


                        <th class="bg-secondary bg-opacity-10 text-secondary"
                            style="min-width:65px;">

                            M/HB

                        </th>


                        <th class="bg-info bg-opacity-10 text-info"
                            style="min-width:75px;">

                            CM

                        </th>


                        <th class="bg-warning bg-opacity-10 text-dark"
                            style="min-width:78px;">

                            Gantungan

                        </th>


                        <th class="bg-primary bg-opacity-10 text-primary"
                            style="min-width:145px;">

                            Lembur Hari Kerja (Jam)

                        </th>


                        @if($showFinancialColumns)

                            <th class="bg-warning bg-opacity-10 text-dark"
                                style="min-width:120px;">

                                BPJS TK

                            </th>


                            <th class="bg-warning bg-opacity-10 text-dark"
                                style="min-width:120px;">

                                BPJS KES

                            </th>


                            <th class="bg-success bg-opacity-10 text-success"
                                style="min-width:150px;">

                                Bonus / Insentif

                            </th>


                            <th class="bg-success bg-opacity-10 text-danger"
                                style="min-width:150px;">

                                Kasbon

                            </th>


                            <th class="bg-success bg-opacity-10 text-danger"
                                style="min-width:160px;">

                                Potongan Gantungan

                            </th>


                            <th class="bg-success bg-opacity-10 text-danger"
                                style="min-width:150px;">

                                Potongan Lain

                            </th>

                        @endif

                    </tr>

                </thead>


                @forelse($employeesByDepartment as $department => $departmentEmployees)

                    @php

                        $departmentId =
                            'department_'
                            . md5($department);

                    @endphp


                    <tbody id="{{ $departmentId }}"
                           class="department-section">

                        {{-- DEPARTMENT HEADER --}}

                        <tr class="department-row">

                            <td colspan="{{ $tableColspan }}"
                                class="p-0">

                                <div class="department-toggle d-flex justify-content-between align-items-center px-3 py-2"
                                     data-target="{{ $departmentId }}"
                                     aria-expanded="true"
                                     role="button">

                                    <div class="d-flex align-items-center gap-2">

                                        <i class="fa-solid fa-chevron-down department-chevron text-primary"></i>

                                        <i class="fa-solid fa-building text-primary"></i>

                                        <span class="fw-bold text-dark">

                                            {{ $department }}

                                        </span>


                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 rounded-pill">

                                            {{ $departmentEmployees->count() }}

                                            Employee

                                        </span>

                                    </div>


                                    <div class="text-muted small d-flex align-items-center gap-2">

                                        <span class="d-none d-md-inline">

                                            Klik untuk buka / tutup

                                        </span>

                                        <i class="fa-solid fa-up-down-left-right text-primary"></i>

                                    </div>

                                </div>

                            </td>

                        </tr>


                        {{-- EMPLOYEE --}}

                        @foreach($departmentEmployees as $emp)

                            @php

                                // Payroll memakai satu basis kontrak yang memang
                                // mencakup periode pilihan, bukan current contract hari ini.
                                $contractHistories =
                                    $emp->contract?->histories ?? collect();

                                $periodPayrollResolution =
                                    \App\Support\ContractHistoryResolver::forPayrollPeriod(
                                        $contractHistories,
                                        $currentPeriod
                                    );

                                // Payroll basis uses all segment histories; the selected
                                // record below is only for job/level display and tax metadata.
                                $contract = $periodPayrollResolution['status'] === 'ok'
                                    ? $periodPayrollResolution['history']
                                    : null;

                                $displayContract = $periodPayrollResolution['history']
                                    ?? \App\Support\ContractHistoryResolver::forPeriod(
                                        $contractHistories,
                                        $currentPeriod
                                    );

                                $periodContractStatus = $emp->payroll_contract_status
                                    ?? $periodPayrollResolution['status'];
                                $periodHistoryItems = $periodPayrollResolution['histories'] ?? collect();
                                $periodProration = $emp->payroll_contract_proration ?? null;
                                $prorationSegments = collect($periodProration['segments'] ?? []);
                                $periodHasProration = $periodProration
                                    && (
                                        $prorationSegments->count() > 1
                                        || ((float) ($periodProration['covered_hours'] ?? 0)
                                            + 0.01 < (float) ($periodProration['period_total_hours'] ?? 0))
                                    );
                                $periodHasMultipleJobs = $periodHistoryItems
                                    ->pluck('job_title')->filter()->unique()->count() > 1;
                                $periodHasMultipleDepartments = $periodHistoryItems
                                    ->pluck('department')->filter()->unique()->count() > 1;

                                $periodHasOverlap =
                                    \App\Support\ContractHistoryResolver::hasOverlappingPeriods(
                                        $periodHistoryItems
                                    );

                                $existing =
                                    $emp->payrolls->first();

                                // A locked payroll must render its immutable
                                // saved proration snapshot, never a recalculation
                                // based on whatever Contract History happens to
                                // be present today.
                                $savedProrationSegments = [];
                                if ($existing?->is_locked) {
                                    $savedProrationSegments = $existing->contract_proration_details ?? null;
                                    if (is_string($savedProrationSegments)) {
                                        $decodedProration = json_decode($savedProrationSegments, true);
                                        $savedProrationSegments = is_array($decodedProration) ? $decodedProration : [];
                                    } elseif ($savedProrationSegments instanceof \Illuminate\Support\Collection) {
                                        $savedProrationSegments = $savedProrationSegments->all();
                                    }

                                    if (is_array($savedProrationSegments) && $savedProrationSegments !== []) {
                                        $savedSegments = collect($savedProrationSegments);
                                        $periodHistoryItemsForDisplay = $savedSegments;
                                        $displayContract = (object) $savedSegments->last();
                                        $periodContractStatus = 'ok';
                                        $periodHasMultipleJobs = $savedSegments->pluck('job_title')->filter()->unique()->count() > 1;
                                        $periodHasMultipleDepartments = $savedSegments->pluck('department')->filter()->unique()->count() > 1;
                                        $periodHasOverlap = false;
                                        $periodProration = [
                                            'segments' => $savedSegments->all(),
                                            'basic_salary' => round((float) $savedSegments->sum('prorated_basic_salary'), 2),
                                            'allowance' => round((float) $savedSegments->sum('prorated_allowance'), 2),
                                            'covered_hours' => round((float) $savedSegments->sum('scheduled_hours'), 2),
                                            'period_total_hours' => (float) ($savedSegments->first()['period_total_hours'] ?? 0),
                                        ];
                                    } else {
                                        // Legacy locked payrolls predate the
                                        // segment snapshot. Preserve their saved
                                        // monthly amounts without inventing detail.
                                        $periodProration = null;
                                        $periodHistoryItemsForDisplay = collect();
                                    }

                                    $prorationSegments = collect($periodProration['segments'] ?? []);
                                    $periodHasProration = $periodProration && (
                                        $prorationSegments->count() > 1
                                        || ((float) ($periodProration['covered_hours'] ?? 0)
                                            + 0.01 < (float) ($periodProration['period_total_hours'] ?? 0))
                                    );
                                }


                                /*
                                |--------------------------------------------------------------------------
                                | ATTENDANCE RECORDS
                                |--------------------------------------------------------------------------
                                */

                                $attendanceData = [];


                                foreach (
                                    $emp->attendanceRecords
                                    as $attendanceRecord
                                ) {

                                    $recordDate =
                                        $attendanceRecord
                                            ->attendance_date;

                                    if (!$recordDate) {
                                        continue;
                                    }


                                    $recordDate =
                                        $recordDate instanceof \Carbon\Carbon
                                            ? $recordDate
                                            : \Carbon\Carbon::parse(
                                                $recordDate
                                            );


                                    if (
                                        $recordDate->format('Y-m')
                                        !== $currentPeriod->format('Y-m')
                                    ) {
                                        continue;
                                    }


                                    $attendanceData[
                                        $recordDate->format('Y-m-d')
                                    ] =
                                        strtoupper(
                                            trim(
                                                (string)
                                                $attendanceRecord->status
                                            )
                                        );
                                }


                                /*
                                |--------------------------------------------------------------------------
                                | JOB / ACCESS
                                |--------------------------------------------------------------------------
                                */

                                $sundayOvertimeData = old(
                                    'payrolls.' . $emp->id_employee . '.sunday_overtime',
                                    $existing?->sunday_overtime_details ?? []
                                );

                                $sundayOvertimeData = is_array($sundayOvertimeData)
                                    ? $sundayOvertimeData
                                    : [];

                                $weekdayOvertimeValue = old(
                                    'payrolls.' . $emp->id_employee . '.weekday_overtime_hours',
                                    $existing?->weekday_overtime_hours
                                        ?? $existing?->overtime_hours
                                        ?? 0
                                );


                                $periodHistoryItemsForAccess = ($existing?->is_locked)
                                    ? ($periodHistoryItemsForDisplay ?? collect())
                                    : $periodHistoryItems;
                                $periodLevels = $periodHistoryItemsForAccess
                                    ->pluck('level')
                                    ->filter(static fn ($value) => is_numeric($value))
                                    ->map(static fn ($value) => (int) $value);
                                $highestPeriodLevel = $periodLevels->isNotEmpty()
                                    ? $periodLevels->max()
                                    : null;
                                $allPeriodLevelsKnown = $periodHistoryItemsForAccess->isNotEmpty()
                                    && $periodLevels->count() === $periodHistoryItemsForAccess->count();
                                if ($existing?->is_locked && $periodHistoryItemsForAccess->isEmpty()) {
                                    // The legacy snapshot has no historical
                                    // level breakdown. Do not reveal financial
                                    // data to non-Finance roles by guessing.
                                    $allPeriodLevelsKnown = false;
                                }
                                $level = $displayContract?->level;


                                /*
                                |--------------------------------------------------------------------------
                                | LEVEL ACCESS
                                |--------------------------------------------------------------------------
                                |
                                | Finance:
                                |     Semua level.
                                |
                                | Non-finance:
                                |     Hanya level <= 13.
                                |
                                | Rule menggunakan nilai level tersimpan,
                                | bukan tebakan dari nama jabatan.
                                |
                                */

                                $canViewLevel =
                                    $isFinanceRole
                                    || (
                                        $allPeriodLevelsKnown
                                        && $highestPeriodLevel !== null
                                        && $highestPeriodLevel <= 13
                                    );

                                // Never reveal salary/level when ANY segment in
                                // this month crosses the existing level-13 boundary.
                                $canViewFinancial =
                                    $isFinanceRole
                                    || (
                                        $isHeadHrd
                                        && $allPeriodLevelsKnown
                                        && $highestPeriodLevel !== null
                                        && $highestPeriodLevel <= 13
                                    );


                                /*
                                |--------------------------------------------------------------------------
                                | REKAP ABSENSI
                                |--------------------------------------------------------------------------
                                */
                                $presentDays = 0.0;
                                $unpaidDays = 0.0;
                                $paidAbsenceDays = 0.0;
                                $maternityLeaveDays = 0.0;
                                $normativeDays = 0.0;
                                $holidayDays = 0.0;
                                $currentUnpaidDays = 0.0;
                                $gantunganDays = 0.0;


                                foreach (
                                    \Carbon\CarbonPeriod::create(
                                        $startDate,
                                        $endDate
                                    ) as $rowDate
                                ) {

                                    $dateKey =
                                        $rowDate->format(
                                            'Y-m-d'
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | EFFECTIVE STATUS
                                    |--------------------------------------------------------------------------
                                    |
                                    | 1. Attendance record
                                    | 2. Holiday => HB
                                    | 3. Empty
                                    |
                                    */

                                    $storedStatus =
                                        $attendanceData[
                                            $dateKey
                                        ] ?? '';


                                    if (
                                        $storedStatus !== ''
                                    ) {

                                        $status =
                                            $storedStatus;

                                    } elseif (
                                        isset(
                                            $holidayData[
                                                $dateKey
                                            ]
                                        )
                                    ) {

                                        $status =
                                            'HB';

                                    } else {

                                        $status =
                                            '';
                                    }


                                    /*
                                    |--------------------------------------------------------------------------
                                    | MINGGU TANPA RECORD
                                    |--------------------------------------------------------------------------
                                    */

                                    if (
                                        $rowDate->isSunday()
                                        && $status === ''
                                    ) {

                                        continue;
                                    }


                                    // CM ditampilkan penuh pada kalender, tetapi hari Minggu
                                    // tidak menambah paid_days / Sigma hari kerja.
                                    if ($status === 'CM' && $rowDate->isSunday()) {
                                        continue;
                                    }

                                    switch ($status) {

                                        case 'H':

                                            $presentDays += 1;

                                            break;


                                        case 'H0.5':

                                            $presentDays += 0.5;
                                            $unpaidDays += 0.5;


                                            if (
                                                (int)
                                                $rowDate->format('d')
                                                < $cutoffDay
                                            ) {

                                                $currentUnpaidDays
                                                    += 0.5;

                                            } else {

                                                $gantunganDays
                                                    += 0.5;
                                            }

                                            break;


                                        case 'A':
                                        case 'I':
                                        case 'S':

                                            $unpaidDays += 1;


                                            if (
                                                (int)
                                                $rowDate->format('d')
                                                < $cutoffDay
                                            ) {

                                                $currentUnpaidDays
                                                    += 1;

                                            } else {

                                                $gantunganDays
                                                    += 1;
                                            }

                                            break;
                                        case 'SKD':
                                        case 'C':
                                        case 'M/HB':

                                            // CM has its own summary column; do not classify it as paid absence.
                                            $paidAbsenceDays += 1;

                                            if ($status === 'M/HB') {
                                                $normativeDays += 1;
                                            }

                                            break;

                                        case 'CM':

                                            // CM remains a distinct normative day and still counts as a wage entitlement.
                                            $maternityLeaveDays += 1;
                                            $normativeDays += 1;

                                            break;



                                        case 'HB':

                                            /*
                                            | Hari Besar / Hari Libur
                                            | dibayar penuh.
                                            */

                                            $paidAbsenceDays += 1;

                                            $holidayDays += 1;

                                            break;
                                    }

                                }
                                $totalAttendanceDays =
                                    $presentDays
                                    + $unpaidDays
                                    + $paidAbsenceDays
                                    + $maternityLeaveDays;

                                // CM tetap termasuk hak upah, meskipun nettonya ditahan dalam accrual.
                                $paidDays =
                                    $presentDays
                                    + $paidAbsenceDays
                                    + $maternityLeaveDays;


                                /*
                                |--------------------------------------------------------------------------
                                | GANTUNGAN
                                |--------------------------------------------------------------------------
                                |
                                | Previous gantungan WAJIB berasal dari payroll
                                | bulan sebelumnya, bukan dari payroll bulan ini.
                                |
                                | Contoh:
                                |   Juli    -> gantungan_days / gantungan_deduction
                                |   Agustus -> previous gantungan Juli
                                |
                                | Saat halaman Agustus pertama kali dibuka, payroll
                                | Agustus bisa belum ada. Karena itu $existing tidak
                                | boleh menjadi sumber previous gantungan.
                                |
                                */

                                $previousGantunganData =
                                    ($previousGantunganPreview ?? collect())
                                        ->get($emp->id_employee, [
                                            'days' => 0,
                                            'deduction' => 0,
                                        ]);

                                $previousGantunganDays =
                                    (float) (
                                        $previousGantunganData['days']
                                        ?? 0
                                    );

                                $previousGantungan =
                                    (float) (
                                        $previousGantunganData['deduction']
                                        ?? 0
                                    );

                                $nextGantungan =
                                    (float) (
                                        $existing
                                            ?->gantungan_deduction
                                        ?? 0
                                    );


                                /*
                                |--------------------------------------------------------------------------
                                | BPJS PREVIEW
                                |--------------------------------------------------------------------------
                                */

                                $existingBpjsTk = (float) ($existing?->bpjs_tk_deduction ?? 0);
                                $existingBpjsKs = (float) ($existing?->bpjs_ks_deduction ?? 0);
                                // A locked payroll's saved BPJS values are
                                // authoritative even when both are exactly zero.
                                $hasSavedPayrollBpjs = (bool) $existing?->is_locked;

                                $bpjsTkPreview = 0.0;
                                $bpjsKsPreview = 0.0;
                                $isManualBpjs = $prorationSegments->contains(
                                    static fn ($segment) => !empty($segment['use_manual_bpjs'])
                                );

                                if ($hasSavedPayrollBpjs) {
                                    // Locked payroll preserves its saved BPJS snapshot.
                                    $bpjsTkPreview = $existingBpjsTk;
                                    $bpjsKsPreview = $existingBpjsKs;
                                } elseif ($prorationSegments->isNotEmpty()) {
                                    foreach ($prorationSegments as $segment) {
                                        $ratio = (float) ($segment['proration_ratio'] ?? 0);
                                        if ($ratio <= 0) continue;

                                        if (!empty($segment['use_manual_bpjs'])) {
                                            $bpjsTkPreview += (float) ($segment['manual_bpjs_tk_employee'] ?? 0) * $ratio;
                                            $bpjsKsPreview += (float) ($segment['manual_bpjs_ks_employee'] ?? 0) * $ratio;
                                            continue;
                                        }

                                        $segmentWageBase = (float) ($segment['prorated_basic_salary'] ?? 0)
                                            + (float) ($segment['prorated_allowance'] ?? 0);
                                        if (!empty($segment['is_bpjstk_active'])) {
                                            $bpjsTkPreview += $segmentWageBase * $tkRatePreview;
                                        }
                                        if (!empty($segment['is_bpjs_health_active'])) {
                                            $bpjsKsPreview += min($segmentWageBase, $ksCapPreview * $ratio) * $ksRatePreview;
                                        }
                                    }
                                    $bpjsTkPreview = round($bpjsTkPreview, 2);
                                    $bpjsKsPreview = round($bpjsKsPreview, 2);
                                } elseif ($contract) {
                                    $basicSalaryPreview = (float) ($contract->basic_salary ?? 0);
                                    $allowancePreview = (float) $contract->allowance;
                                    $bpjsTkPreview = $contract->is_bpjstk_active
                                        ? ($basicSalaryPreview + $allowancePreview) * $tkRatePreview
                                        : 0;
                                    $bpjsKsPreview = $contract->is_bpjs_health_active
                                        ? min($basicSalaryPreview + $allowancePreview, $ksCapPreview) * $ksRatePreview
                                        : 0;
                                }

                            @endphp


                            <tr
                                class="employee-row"
                                data-employee-id="{{ $emp->id_employee }}"
                                data-department-id="{{ $departmentId }}"
                                data-cutoff-day="{{ $cutoffDay }}"
                            >

                                {{-- NO --}}

                                <td class="text-center fw-bold text-muted">

                                    {{ $loop->parent->iteration }}.{{ $loop->iteration }}

                                    <div
                                        class="employee-id-badge text-muted mt-1"
                                    >
                                    </div>

                                </td>


                                {{-- EMPLOYEE --}}

                                <td>

                                    <div class="fw-bold text-dark mb-0">

                                        {{ $emp->full_name }}

                                    </div>


                                    <div class="text-primary fw-semibold"
                                         style="font-size:.78rem;">

                                        {{ $displayContract?->job_title ?? 'Staff' }}

                                    </div>

                                    @if($periodContractStatus === 'overlap' || $periodHasOverlap)
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Perlu cek overlap kontrak
                                        </span>
                                    @elseif($periodContractStatus === 'gap')
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Ada jeda kontrak pada periode ini
                                        </span>
                                    @elseif($periodProration && $periodHasProration)
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Prorata aktif · {{ $prorationSegments->count() }} segmen · {{ number_format((float) $periodProration['covered_hours'], 1, ',', '.') }} / {{ number_format((float) $periodProration['period_total_hours'], 1, ',', '.') }} jam normal
                                        </span>
                                    @elseif($periodContractStatus === 'no_history' && $contractHistories->isNotEmpty())
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Tidak ada kontrak untuk periode ini - menunggu/verifikasi HRD
                                        </span>
                                    @elseif($periodContractStatus === 'no_history')
                                        <span class="badge bg-secondary-subtle text-secondary border rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Belum ada Contract History
                                        </span>
                                    @endif

                                    @if($periodProration && $periodHasProration)
                                        @if($canViewFinancial)
                                            <div class="small text-muted mt-1">
                                                Gaji pokok prorata: <strong>Rp {{ number_format((float) $periodProration['basic_salary'], 0, ',', '.') }}</strong>
                                                · Tunjangan prorata: <strong>Rp {{ number_format((float) $periodProration['allowance'], 0, ',', '.') }}</strong>
                                            </div>
                                            <details class="small mt-1">
                                                <summary class="text-primary" style="cursor:pointer;">Lihat rincian dasar gaji tiap segmen</summary>
                                                <div class="border rounded p-2 mt-1 bg-light">
                                                    @foreach($prorationSegments as $segment)
                                                        <div class="py-1 {{ !$loop->last ? 'border-bottom' : '' }}">
                                                            <strong>{{ \Carbon\Carbon::parse($segment['start_date'])->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($segment['end_date'])->format('d/m/Y') }}</strong>
                                                            <div>Level {{ $segment['level'] ?? '-' }} · {{ number_format((float) $segment['scheduled_hours'], 1, ',', '.') }} jam</div>
                                                            <div>Gaji bulanan Rp {{ number_format((float) $segment['monthly_basic_salary'], 0, ',', '.') }} → prorata Rp {{ number_format((float) $segment['prorated_basic_salary'], 0, ',', '.') }}</div>
                                                            <div>Tunjangan bulanan Rp {{ number_format((float) $segment['monthly_allowance'], 0, ',', '.') }} → prorata Rp {{ number_format((float) $segment['prorated_allowance'], 0, ',', '.') }}</div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </details>
                                        @else
                                            <small class="text-muted d-block mt-1">Prorata beberapa segmen kontrak diterapkan. Rincian finansial mengikuti hak akses.</small>
                                        @endif
                                    @endif

                                    @if(!empty($previousGantunganData['basis_missing']))
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Basis gantungan periode sebelumnya belum jelas
                                        </span>
                                    @endif

                                    @if($periodHasMultipleJobs || $periodHasMultipleDepartments)
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill px-2 py-0 mt-1"
                                              style="font-size:.62rem;">
                                            Ada perubahan jabatan/department dalam periode
                                        </span>
                                    @endif

                                    <span class="badge bg-light text-secondary border rounded-pill px-2 py-0 mt-1"
                                          style="font-size:.68rem;">

                                        NIK:
                                        {{ $emp->nik_ktp }}

                                    </span>

                                </td>


                                {{-- LEVEL --}}

                                <td>

                                    @if($canViewLevel)

                                        <small class="text-muted d-block"
                                               style="font-size:.73rem;">

                                            Kat:

                                            <strong>
                                                {{ $displayContract?->category ?? '-' }}
                                            </strong>

                                            |

                                            Lvl:

                                            <strong>
                                                {{ $displayContract?->level ?? '-' }}
                                            </strong>

                                        </small>


                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 rounded-pill mt-1"
                                              style="font-size:.68rem;">

                                            PTKP:
                                            {{ $displayContract?->ptkp_status ?? 'TK/0' }}

                                        </span>

                                    @else

                                        <small class="text-danger fw-bold d-block"
                                               style="font-size:.73rem;">

                                            <i class="fa-solid fa-lock"
                                               style="font-size:10px;"></i>

                                            Kat: *** | Lvl: ***

                                        </small>


                                        <span class="badge bg-danger-subtle text-danger border border-danger rounded-pill mt-1"
                                              style="font-size:.68rem;">

                                            <i class="fa-solid fa-lock"
                                               style="font-size:9px;"></i>

                                            PTKP: ***

                                        </span>

                                    @endif

                                </td>


                                {{-- =================================================
                                     CALENDAR
                                ================================================== --}}

                                @foreach(
                                    \Carbon\CarbonPeriod::create(
                                        $startDate,
                                        $endDate
                                    ) as $dt
                                )

                                    @php

                                        $dateFormatted =
                                            $dt->format('Y-m-d');

                                        $dayNum =
                                            (int) $dt->format('d');

                                        $isSunday =
                                            $dt->isSunday();


                                        $storedStatus =
                                            $attendanceData[
                                                $dateFormatted
                                            ] ?? '';


                                        $isHoliday =
                                            isset(
                                                $holidayData[
                                                    $dateFormatted
                                                ]
                                            );


                                        $holidayName =
                                            $holidayData[
                                                $dateFormatted
                                            ]['name']
                                            ?? null;


                                        /*
                                        |--------------------------------------------------------------------------
                                        | STATUS PRIORITY
                                        |--------------------------------------------------------------------------
                                        |
                                        | Attendance record > Holiday > Empty
                                        |
                                        */

                                        if (
                                            $storedStatus !== ''
                                        ) {

                                            $dayStatus =
                                                $storedStatus;

                                        } elseif (
                                            $isHoliday
                                        ) {

                                            $dayStatus =
                                                'HB';

                                        } else {

                                            $dayStatus =
                                                '';
                                        }


                                        $normalizedStatusClass =
                                            str_replace(
                                                ['.', '/'],
                                                ['', ''],
                                                $dayStatus
                                            );


                                        if (
                                            $isSunday
                                            && $dayStatus === ''
                                        ) {

                                            $bgClass =
                                                'status-bg-SUNDAY';

                                        } else {

                                            $bgClass =
                                                $dayStatus !== ''
                                                    ? 'status-bg-'
                                                        . $normalizedStatusClass
                                                    : 'status-bg-empty';
                                        }


                                        /*
                                        |--------------------------------------------------------------------------
                                        | LOCK RULE
                                        |--------------------------------------------------------------------------
                                        */

                                        if (
                                            $dayNum < $cutoffDay
                                        ) {

                                            $isCellLocked =
                                                $lockedState;

                                        } else {

                                            $isCellLocked =
                                                $isNextPeriodLocked;
                                        }


                                        $isDraftCell =
                                            $dayNum >= $cutoffDay;


                                        $contractDateState =
                                            \App\Support\ContractHistoryResolver::statusOnDate(
                                                $contractHistories,
                                                $dt
                                            );

                                        $dateIsBeforeContract =
                                            $contractDateState === 'before';

                                        $dateIsAfterContract =
                                            $contractDateState === 'after';

                                        $dateIsContractGap =
                                            $contractDateState === 'gap';

                                        $dateHasContractOverlap =
                                            $contractDateState === 'overlap';

                                        $contractCellClass = match ($contractDateState) {
                                            'after' => 'contract-expired-cell',
                                            'before' => 'contract-before-cell',
                                            'gap' => 'contract-gap-cell',
                                            'overlap' => 'contract-overlap-cell',
                                            default => '',
                                        };

                                    @endphp


                                    <td
                                        class="p-0 text-center
                                        {{ $isDraftCell ? 'cell-editable-draft' : '' }}
                                        {{ $isCellLocked ? 'cell-locked' : '' }}
                                        {{ $contractCellClass }}"
                                        @if($isHoliday)
                                            title="{{ $holidayName }}"
                                        @elseif($dateIsAfterContract)
                                            title="Di luar periode kontrak — input manual tetap diperbolehkan"
                                        @elseif($dateIsBeforeContract)
                                            title="Sebelum periode kontrak — input manual tetap diperbolehkan"
                                        @elseif($dateIsContractGap)
                                            title="Ada jeda antarperiode kontrak — periksa riwayat kontrak"
                                        @elseif($dateHasContractOverlap)
                                            title="Beberapa riwayat kontrak mencakup tanggal ini — periksa data overlap"
                                        @endif
                                    >

                                        <select
                                            name="payrolls[{{ $emp->id_employee }}][daily_attendance][{{ $dateFormatted }}]"
                                            class="form-select form-select-sm border-0 attendance-select {{ $bgClass }}"
                                            style="font-size:.75rem;height:32px;"
                                            data-date="{{ $dateFormatted }}"
                                            onchange="updateStatusColor(this); recalculateSummary(this);"
                                            {{ $isCellLocked ? 'disabled' : '' }}>

                                            <option value=""
                                                    {{ $dayStatus === '' ? 'selected' : '' }}>

                                                    -

                                                </option>


                                                <option value="H"
                                                    {{ $dayStatus === 'H' ? 'selected' : '' }}>

                                                    H

                                                </option>


                                                <option value="H0.5"
                                                    {{ $dayStatus === 'H0.5' ? 'selected' : '' }}>

                                                    H0.5

                                                </option>


                                                @if($isHoliday)

                                                    <option value="HB"
                                                        {{ $dayStatus === 'HB' ? 'selected' : '' }}>

                                                        HB

                                                    </option>

                                                @endif


                                                <option value="SKD"
                                                    {{ $dayStatus === 'SKD' ? 'selected' : '' }}>

                                                    SKD

                                                </option>


                                                <option value="S"
                                                    {{ $dayStatus === 'S' ? 'selected' : '' }}>

                                                    S

                                                </option>


                                                <option value="C"
                                                    {{ $dayStatus === 'C' ? 'selected' : '' }}>

                                                    C

                                                </option>


                                                <option value="CM"
                                                    {{ $dayStatus === 'CM' ? 'selected' : '' }}>

                                                    CM — Kelola CM

                                                </option>


                                                <option value="M/HB"
                                                    {{ $dayStatus === 'M/HB' ? 'selected' : '' }}>

                                                    M/HB

                                                </option>


                                                <option value="I"
                                                    {{ $dayStatus === 'I' ? 'selected' : '' }}>

                                                    I

                                                </option>


                                                <option value="A"
                                                    {{ $dayStatus === 'A' ? 'selected' : '' }}>

                                                    A

                                                </option>

                                        </select>

                                        @if($isSunday)
                                            <span class="sunday-overtime-label">OT</span>
                                            <input
                                                type="number"
                                                step="0.5"
                                                min="0"
                                                max="24"
                                                inputmode="decimal"
                                                name="payrolls[{{ $emp->id_employee }}][sunday_overtime][{{ $dateFormatted }}]"
                                                class="form-control sunday-overtime-input"
                                                value="{{ old(
                                                    'payrolls.'
                                                    . $emp->id_employee
                                                    . '.sunday_overtime.'
                                                    . $dateFormatted,
                                                    $sundayOvertimeData[$dateFormatted] ?? 0
                                                ) }}"
                                                title="Jam lembur hari Minggu tanggal {{ $dt->format('d-m-Y') }}"
                                                {{ ($lockedState || $isCellLocked) ? 'disabled' : '' }}>
                                        @endif

                                    </td>

                                @endforeach


                                {{-- =================================================
                                     SUMMARY
                                ================================================== --}}

                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-success"
                                             data-summary="present">

                                            {{ number_format(
                                                $presentDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            Hadir

                                        </div>

                                    </div>

                                </td>


                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-danger"
                                             data-summary="unpaid">

                                            {{ number_format(
                                                $unpaidDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            Tdk Dibayar

                                        </div>


                                        <div class="summary-label text-muted"
                                             data-summary="current-unpaid">

                                            Now:

                                            {{ number_format(
                                                $currentUnpaidDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>

                                    </div>

                                </td>


                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-success"
                                             data-summary="paid">

                                            {{ number_format(
                                                $paidAbsenceDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            Dibayar

                                        </div>

                                    </div>

                                </td>

                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-success"
                                             data-summary="paid-days">

                                            {{ number_format(
                                                $paidDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>

                                        <div class="summary-label">
                                            Sigma Dibayar
                                        </div>

                                    </div>

                                </td>

                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-primary"
                                             data-summary="total">

                                            {{ number_format(
                                                $totalAttendanceDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            Σ Absen

                                        </div>

                                    </div>

                                </td>


                                {{-- M/HB --}}

                                <td class="p-1 text-center">

                                    <div class="summary-box">

                                        <div class="summary-value text-secondary"
                                             data-summary="holiday">

                                            {{ number_format(
                                                $holidayDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            M/HB

                                        </div>

                                    </div>

                                </td>


                                {{-- NORMATIF --}}

                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-info"
                                             data-summary="normative">

                                            {{ number_format(
                                                $normativeDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            CM

                                        </div>

                                    </div>

                                </td>


                                {{-- GANTUNGAN --}}

                                <td class="p-1">

                                    <div class="summary-box">

                                        <div class="summary-value text-dark"
                                             data-summary="carryover">

                                            {{ number_format(
                                                $gantunganDays,
                                                1,
                                                ',',
                                                '.'
                                            ) }}

                                        </div>


                                        <div class="summary-label">

                                            Ke Bulan Depan

                                        </div>

                                    </div>

                                </td>


                                {{-- OVERTIME --}}

                                <td class="p-1">

                                    <input type="number"
                                           step="0.5"
                                           min="0"
                                           max="744"
                                           name="payrolls[{{ $emp->id_employee }}][weekday_overtime_hours]"
                                           class="form-control form-control-sm text-center fw-bold border-primary border-opacity-25"
                                           value="{{ $weekdayOvertimeValue }}"
                                           {{ $lockedState ? 'readonly' : '' }}>
                                    <small class="text-muted d-block mt-1" style="font-size:.55rem;">
                                        OT Minggu di kolom tanggal Minggu
                                    </small>

                                </td>


                                {{-- =================================================
                                     FINANCIAL
                                ================================================== --}}

                                @if($showFinancialColumns)

                                    @if($canViewFinancial)

                                        @php

                                            $isManualBpjs =
                                                (bool) (
                                                    $contract
                                                        ?->use_manual_bpjs
                                                    ?? false
                                                );

                                        @endphp


                                        {{-- BPJS TK --}}

                                        <td class="p-1 text-center">

                                            <div class="small fw-bold text-dark">

                                                Rp

                                                {{ number_format(
                                                    $bpjsTkPreview,
                                                    0,
                                                    ',',
                                                    '.'
                                                ) }}

                                            </div>


                                            @if($isManualBpjs)

                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning rounded-pill mt-1"
                                                      style="font-size:.58rem;">

                                                    <i class="fa-solid fa-sliders me-1"></i>

                                                    MANUAL

                                                </span>

                                            @else

                                                <div class="text-muted"
                                                     style="font-size:.58rem;">

                                                    {{ number_format(
                                                        $tkRatePreview * 100,
                                                        2,
                                                        ',',
                                                        '.'
                                                    ) }}%

                                                </div>

                                            @endif

                                        </td>


                                        {{-- BPJS KES --}}

                                        <td class="p-1 text-center">

                                            <div class="small fw-bold text-dark">

                                                Rp

                                                {{ number_format(
                                                    $bpjsKsPreview,
                                                    0,
                                                    ',',
                                                    '.'
                                                ) }}

                                            </div>


                                            @if($isManualBpjs)

                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning rounded-pill mt-1"
                                                      style="font-size:.58rem;">

                                                    <i class="fa-solid fa-sliders me-1"></i>

                                                    MANUAL

                                                </span>

                                            @else

                                                <div class="text-muted"
                                                     style="font-size:.58rem;">

                                                    {{ number_format(
                                                        $ksRatePreview * 100,
                                                        2,
                                                        ',',
                                                        '.'
                                                    ) }}%

                                                </div>

                                            @endif

                                        </td>


                                        {{-- INCENTIVE --}}

                                        <td class="p-1">

                                            <div class="input-group input-group-sm">

                                                <span class="input-group-text bg-success bg-opacity-10 border-end-0 text-success fw-bold">

                                                    Rp

                                                </span>


                                                <input type="text"
                                                       name="payrolls[{{ $emp->id_employee }}][incentive]"
                                                       class="form-control border-start-0 fw-bold text-success currency-input"
                                                       value="{{ number_format(
                                                            (float) (
                                                                $existing->incentive ?? 0
                                                            ),
                                                            0,
                                                            ',',
                                                            '.'
                                                       ) }}"
                                                       {{ (
                                                            $lockedState
                                                            || !$isFinanceRole
                                                       ) ? 'readonly' : '' }}>

                                            </div>

                                        </td>


                                        {{-- CASH ADVANCE --}}

                                        <td class="p-1">

                                            <div class="input-group input-group-sm">

                                                <span class="input-group-text bg-danger bg-opacity-10 border-end-0 text-danger fw-bold">

                                                    Rp

                                                </span>


                                                <input type="text"
                                                       name="payrolls[{{ $emp->id_employee }}][cash_advance]"
                                                       class="form-control border-start-0 fw-bold text-danger currency-input"
                                                       value="{{ number_format(
                                                            (float) (
                                                                $existing->cash_advance ?? 0
                                                            ),
                                                            0,
                                                            ',',
                                                            '.'
                                                       ) }}"
                                                       {{ (
                                                            $lockedState
                                                            || !$isFinanceRole
                                                       ) ? 'readonly' : '' }}>

                                            </div>

                                        </td>


                                        {{-- GANTUNGAN --}}

                                        <td class="p-1">

                                            <div class="small fw-bold text-danger">

                                                Rp

                                                {{ number_format(
                                                    $previousGantungan,
                                                    0,
                                                    ',',
                                                    '.'
                                                ) }}

                                            </div>


                                            <div class="text-muted"
                                                 style="font-size:.62rem;">

                                                potong bulan ini

                                                @if($previousGantunganDays > 0)
                                                    <div class="text-danger fw-semibold" style="font-size:.60rem;">
                                                        {{ number_format($previousGantunganDays, 1, ',', '.') }} hari dari {{ $previousPeriod ?? '-' }}
                                                    </div>
                                                @endif

                                            </div>


                                            <div class="text-muted"
                                                 style="font-size:.62rem;">

                                                next:

                                                Rp

                                                {{ number_format(
                                                    $nextGantungan,
                                                    0,
                                                    ',',
                                                    '.'
                                                ) }}

                                            </div>

                                        </td>


                                        {{-- OTHER DEDUCTIONS --}}

                                        <td class="p-1">

                                            <div class="input-group input-group-sm">

                                                <span class="input-group-text bg-danger bg-opacity-10 border-end-0 text-danger fw-bold">

                                                    Rp

                                                </span>


                                                <input type="text"
                                                       name="payrolls[{{ $emp->id_employee }}][other_deductions]"
                                                       class="form-control border-start-0 fw-bold text-danger currency-input"
                                                       value="{{ number_format(
                                                            (float) (
                                                                $existing->other_deductions ?? 0
                                                            ),
                                                            0,
                                                            ',',
                                                            '.'
                                                       ) }}"
                                                       {{ (
                                                            $lockedState
                                                            || !$isFinanceRole
                                                       ) ? 'readonly' : '' }}>

                                            </div>

                                        </td>

                                    @else

                                        <td colspan="6"
                                            class="text-center finance-masked">

                                            <i class="fa-solid fa-lock me-1"></i>

                                            Data finansial dibatasi
                                            untuk Level > 13

                                        </td>

                                    @endif

                                @endif

                            </tr>

                        @endforeach

                    </tbody>

                @empty

                    <tbody>

                        <tr>

                            <td colspan="{{ $tableColspan }}"
                                class="text-center py-5 text-muted">

                                <i class="fa-solid fa-users-slash fs-1 text-secondary opacity-25 d-block mb-3"></i>

                                Belum ada data karyawan aktif
                                untuk diproses.

                            </td>

                        </tr>

                    </tbody>

                @endforelse

            </table>

        </div>


        {{-- ========================================================
             FOOTER
        ======================================================== --}}

        <div class="card-footer bg-light p-3 d-flex justify-content-between align-items-center flex-wrap gap-2 rounded-bottom-4 border-top">

            <div class="text-muted small d-flex align-items-center gap-3 flex-wrap">

                <div>

                    <span class="badge bg-secondary opacity-25 me-1">
                        &nbsp;
                    </span>

                    01–{{ $cutoffDay - 1 }}:

                    <strong>
                        {{ $lockedState ? 'Locked' : 'Open' }}
                    </strong>

                </div>


                <div>

                    <span class="badge bg-warning me-1">
                        &nbsp;
                    </span>

                    {{ $cutoffDay }}–Akhir:

                    <strong>
                        {{ $isNextPeriodLocked
                            ? 'Locked by next period'
                            : 'Editable / Gantungan'
                        }}
                    </strong>

                </div>

            </div>


            <div>

                @if(!$lockedState && $canManageCutoff)

                    <button type="submit"
                            form="formLockPayroll"
                            class="btn btn-dark px-4 py-2 fw-bold rounded-3 shadow-sm"
                            onclick="return confirm('Close periode {{ $period }}? Tanggal 01–{{ $cutoffDay - 1 }} dikunci; tanggal {{ $cutoffDay }} mulai draft.');">

                        <i class="fa-solid fa-lock me-1"></i>

                        Close / Lock

                    </button>

                @endif

            </div>

        </div>

    </div>

</form>


{{-- ================================================================
     LOCK FORM
================================================================= --}}

<form id="formLockPayroll"
      action="{{ route('payrolls.local.lock') }}"
      method="POST"
      class="d-none">

    @csrf

    <input type="hidden"
           name="period"
           value="{{ $period ?? date('Y-m') }}">


    <input type="hidden"
           name="cutoff_day"
           value="{{ $cutoffDay }}">

</form>


{{-- ================================================================
     UNLOCK FORM
================================================================= --}}

<form id="formUnlockPayroll"
      action="{{ route('payrolls.local.unlock') }}"
      method="POST"
      class="d-none">

    @csrf

    <input type="hidden"
           name="period"
           value="{{ $period ?? date('Y-m') }}">

</form>


</div>

@endsection


@push('scripts')

<script>

function updateStatusColor(selectEl) {

    selectEl.classList.remove(
        'status-bg-H',
        'status-bg-H05',
        'status-bg-HB',
        'status-bg-SKD',
        'status-bg-S',
        'status-bg-C',
        'status-bg-CM',
        'status-bg-MHB',
        'status-bg-A',
        'status-bg-I',
        'status-bg-SUNDAY',
        'status-bg-empty'
    );


    const cleanVal =
        selectEl.value
            ? selectEl.value.replace(/[./]/g, '')
            : 'empty';


    selectEl.classList.add(
        'status-bg-' + cleanVal
    );
}


/*
|--------------------------------------------------------------------------
| RECALCULATE SUMMARY
|--------------------------------------------------------------------------
*/

function recalculateSummary(selectEl) {

    const row =
        selectEl.closest(
            '.employee-row'
        );


    if (!row) {
        return;
    }


    const cutoff =
        parseInt(
            row.dataset.cutoffDay || '26',
            10
        );


    const selects =
        row.querySelectorAll(
            '.attendance-select'
        );


    let present = 0;
    let unpaid = 0;
    let paid = 0;
    let maternity = 0;
    let paidDays = 0;
    let holiday = 0;
    let normative = 0;
    let currentUnpaid = 0;
    let carryover = 0;


    selects.forEach((select) => {

        const status =
            select.value;


        const dateString =
            select.dataset.date || '';


        const day =
            parseInt(
                dateString.slice(-2),
                10
            );

        // CM remains visible on Sundays, but Sunday is not a paid workday in Sigma.
        if (
            status === 'CM'
            && dateString
            && new Date(dateString + 'T12:00:00').getDay() === 0
        ) {
            return;
        }


        /*
        |--------------------------------------------------------------------------
        | HADIR
        |--------------------------------------------------------------------------
        */

        if (status === 'H') {

            present += 1;

        }


        /*
        |--------------------------------------------------------------------------
        | HALF DAY
        |--------------------------------------------------------------------------
        */

        else if (
            status === 'H0.5'
        ) {

            present += 0.5;

            unpaid += 0.5;


            if (day < cutoff) {

                currentUnpaid += 0.5;

            } else {

                carryover += 0.5;

            }

        }


        /*
        |--------------------------------------------------------------------------
        | TIDAK DIBAYAR
        |--------------------------------------------------------------------------
        */

        else if (
            status === 'A'
            || status === 'I'
            || status === 'S'
        ) {

            unpaid += 1;


            if (day < cutoff) {

                currentUnpaid += 1;

            } else {

                carryover += 1;

            }

        }


        /*
        |--------------------------------------------------------------------------
        | ABSEN DIBAYAR
        |--------------------------------------------------------------------------
        */
        else if (status === 'CM') {

            // CM has a dedicated column, not the paid-absence category.
            maternity += 1;
            normative += 1;

        }

        else if (
            [
                'SKD',
                'C',
                'M/HB',
                'HB'
            ].includes(status)
        ) {

            paid += 1;

            if (status === 'M/HB') {
                normative += 1;
            }

            if (status === 'HB') {
                holiday += 1;
            }

        }

    });
    const total =
        present
        + unpaid
        + paid
        + maternity;

    // CM tetap dihitung sebagai hari dengan hak upah, tetapi bukan absen dibayar.
    paidDays = present + paid + maternity;

    const set =
        (
            key,
            value
        ) => {

            const el =
                row.querySelector(
                    `[data-summary="${key}"]`
                );


            if (!el) {
                return;
            }


            el.textContent =
                Number(value).toLocaleString(
                    'id-ID',
                    {
                        minimumFractionDigits: 1,
                        maximumFractionDigits: 1
                    }
                );
        };


    set(
        'present',
        present
    );


    set(
        'unpaid',
        unpaid
    );


    set(
        'paid',
        paid
    );

    set(
        'paid-days',
        paidDays
    );

    set(
        'total',
        total
    );


    set(
        'holiday',
        holiday
    );


    set(
        'normative',
        normative
    );


    set(
        'current-unpaid',
        currentUnpaid
    );


    set(
        'carryover',
        carryover
    );
}


/*
|--------------------------------------------------------------------------
| DEPARTMENT TOGGLE
|--------------------------------------------------------------------------
*/

function toggleDepartment(button) {

    const targetId =
        button.dataset.target;


    const target =
        document.getElementById(
            targetId
        );


    if (!target) {
        return;
    }


    const rows =
        target.querySelectorAll(
            '.employee-row'
        );


    const shouldShow =
        target.dataset.collapsed !== '1';


    rows.forEach(
        row => {

            row.style.display =
                shouldShow
                    ? 'none'
                    : '';

        }
    );


    target.dataset.collapsed =
        shouldShow
            ? '1'
            : '0';


    button.setAttribute(
        'aria-expanded',
        shouldShow
            ? 'false'
            : 'true'
    );
}


/*
|--------------------------------------------------------------------------
| DOM READY
|--------------------------------------------------------------------------
*/

document.addEventListener(
    'DOMContentLoaded',
    function () {


        /*
        |--------------------------------------------------------------------------
        | DEPARTMENT TOGGLE
        |--------------------------------------------------------------------------
        */

        document
            .querySelectorAll(
                '.department-toggle'
            )
            .forEach(
                button => {

                    button.addEventListener(
                        'click',
                        function () {

                            toggleDepartment(
                                this
                            );

                        }
                    );

                }
            );


        /*
        |--------------------------------------------------------------------------
        | INITIAL SUMMARY
        |--------------------------------------------------------------------------
        |
        | Penting:
        | Saat halaman pertama kali dibuka,
        | summary langsung dihitung ulang dari select.
        |
        */

        document
            .querySelectorAll(
                '.attendance-select'
            )
            .forEach(
                select => {

                    updateStatusColor(
                        select
                    );

                }
            );


        document
            .querySelectorAll(
                '.employee-row'
            )
            .forEach(
                row => {

                    const firstSelect =
                        row.querySelector(
                            '.attendance-select'
                        );


                    if (firstSelect) {

                        recalculateSummary(
                            firstSelect
                        );

                    }

                }
            );


        /*
        |--------------------------------------------------------------------------
        | CURRENCY INPUT
        |--------------------------------------------------------------------------
        */

        const currencyInputs =
            document.querySelectorAll(
                '.currency-input'
            );


        const formatCurrency =
            (val) => {

                const clean =
                    val
                        .toString()
                        .replace(
                            /[^0-9]/g,
                            ''
                        );


                return clean
                    ? new Intl.NumberFormat(
                        'id-ID'
                    ).format(clean)
                    : '0';
            };


        currencyInputs.forEach(
            input => {

                input.value =
                    formatCurrency(
                        input.value || '0'
                    );


                if (!input.readOnly) {

                    input.addEventListener(
                        'input',
                        function () {

                            this.value =
                                formatCurrency(
                                    this.value
                                );

                        }
                    );


                    input.addEventListener(
                        'focus',
                        function () {

                            if (
                                this.value === '0'
                            ) {

                                this.value = '';

                            }

                        }
                    );


                    input.addEventListener(
                        'blur',
                        function () {

                            if (
                                this.value === ''
                            ) {

                                this.value = '0';

                            }

                        }
                    );

                }

            }
        );


        /*
        |--------------------------------------------------------------------------
        | BEFORE SUBMIT
        |--------------------------------------------------------------------------
        |
        | "1.500.000" -> "1500000"
        |
        */

        const mainForm =
            document.getElementById(
                'mainPayrollForm'
            );


        if (mainForm) {

            mainForm.addEventListener(
                'submit',
                function () {

                    currencyInputs.forEach(
                        input => {

                            input.value =
                                input.value.replace(
                                    /\./g,
                                    ''
                                );

                        }
                    );

                }
            );

        }

    }
);

</script>

@endpush