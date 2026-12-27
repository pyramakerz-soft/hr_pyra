<?php

namespace Modules\Clocks\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Modules\Clocks\Exports\Sheets\UserClocksAggregatedSheet;
use Modules\Clocks\Exports\Sheets\UserClocksDetailedSheet;
use Modules\Clocks\Exports\Sheets\UserClocksSummarySheet;
use Modules\Clocks\Exports\Sheets\UserClocksPlanSheet;
use Modules\Clocks\Models\ClockInOut;
use Modules\Users\Models\OverTime;
use Modules\Users\Models\User;
use Modules\Users\Models\UserVacation;
use Modules\Users\Models\UserVacationBalance;
use Modules\Users\Models\CustomVacation;
use Modules\Clocks\Support\DeductionPlanResolver;
use Modules\Clocks\Support\DeductionRuleEngine;
use Modules\Users\Models\VacationType;
use Modules\Users\Models\Excuse;
use Modules\Users\Enums\StatusEnum;

class UserClocksExport implements WithMultipleSheets
{
    use Exportable;

    protected Collection $users;
    protected $startDate;
    protected $endDate;

    protected Collection $detailedRows;
    protected Collection $summaryRows;
    protected Collection $planRows;
    protected Collection $aggregatedRows;
    protected array $rowStyles = [];
    protected array $perUserDetailedRows = [];
    protected array $perUserRowStyles = [];
    protected array $ruleLegend = [];
    protected array $summaryRowComparisons = [];
    protected array $defaultCategoryColors = [
        'lateness' => 'F8D5D8',
        'deduction' => 'F7E0C7',
        'shortfall' => 'F3E5AB',
        'default_shortfall' => 'F9D9B5',
        'overtime' => 'C8E6C9',
        'vacation' => 'AED9F4',
        'issue' => 'F6C1D1',
        'bonus' => 'D7C7ED',
        'other' => 'D0D7DD',
    ];
    protected array $excuseStatusOrder = ['approved', 'pending', 'rejected'];

    public function __construct($users, $startDate = null, $endDate = null)
    {
        $this->users = $this->normalizeUsers($users);
        $this->startDate = $startDate;
        $this->endDate = $endDate;

        $this->planRows = collect();
        $this->aggregatedRows = collect();
        $this->ruleLegend = [];

        $this->prepareData();
    }

    public function sheets(): array
    {
        return [
            new UserClocksSummarySheet($this->summaryRows, [], $this->summaryRowComparisons),
            new UserClocksPlanSheet($this->planRows, $this->ruleLegend),
            new UserClocksDetailedSheet($this->detailedRows, $this->rowStyles),
            new UserClocksAggregatedSheet($this->aggregatedRows),
        ];
    }

    public function getSummaryRows(): Collection
    {
        return $this->summaryRows;
    }

    public function getDetailedRows(): Collection
    {
        return $this->detailedRows;
    }

    public function getAggregatedRows(): Collection
    {
        return $this->aggregatedRows;
    }

    public function getRowStyles(): array
    {
        return $this->rowStyles;
    }

    public function getSummaryComparisons(): array
    {
        return $this->summaryRowComparisons;
    }

    public function getUserDetailedRows(int $userId): Collection
    {
        return $this->perUserDetailedRows[$userId] ?? collect();
    }

    public function getUserRowStyles(int $userId): array
    {
        return $this->perUserRowStyles[$userId] ?? [];
    }

    protected function prepareData(): void
    {
        $this->detailedRows = collect();
        $this->summaryRows = collect();
        $this->planRows = collect();
        $this->aggregatedRows = collect();
        $this->rowStyles = [];
        $this->perUserDetailedRows = [];
        $this->perUserRowStyles = [];
        $this->summaryRowComparisons = [];
        $this->ruleLegend = [
            'deduction' => $this->defaultCategoryColors['deduction'],
            'overtime' => $this->defaultCategoryColors['overtime'],
            'vacation' => $this->defaultCategoryColors['vacation'],
            'issue' => $this->defaultCategoryColors['issue'],
            'other' => $this->defaultCategoryColors['other'],
        ];

        $planResolver = new DeductionPlanResolver();

        $overallTotals = [
            'required_minutes' => 0,
            'worked_minutes' => 0,
            'recorded_ot_minutes' => 0,
            'issue_days' => 0,
            'attendance_ot_minutes' => 0,
            'raw_deduction_minutes' => 0,
            'excuse_minutes' => 0,
            'chargeable_deduction_minutes' => 0,
            'vacation_days' => 0,
            'base_salary' => 0.0,
            'worked_pay' => 0.0,
            'ot_pay' => 0.0,
            'gross_pay' => 0.0,
            'deduction_amount' => 0.0,
            'net_pay' => 0.0,
            'excuse_tokens_used' => 0,
            'lateness_beyond_grace_minutes' => 0,
            'plan_monetary_amount' => 0.0,
            'worked_days' => 0,
            'approved_excuse_count' => 0,
            'approved_excuse_minutes' => 0,
            'pending_excuse_count' => 0,
            'pending_excuse_minutes' => 0,
            'rejected_excuse_count' => 0,
            'rejected_excuse_minutes' => 0,
            'vacation_days_left' => 0.0,
        ];

        $customVacationCache = [];

        $now = Carbon::now();
        $defaultStartDate = $now->copy()->subMonth()->day(26)->startOfDay();
        $defaultEndDate = $now->copy()->day(26)->endOfDay();

        $startDate = $this->startDate
            ? Carbon::parse($this->startDate, 'UTC')->startOfDay()
            : $defaultStartDate->copy();
        $endDate = $this->endDate
            ? Carbon::parse($this->endDate, 'UTC')->endOfDay()
            : $defaultEndDate->copy();

        $validUsers = $this->users->filter(function ($user) {
            return $user instanceof User;
        })->values();

        $userIds = $validUsers->pluck('id')->all();

        if (!empty($userIds)) {
            (new \Illuminate\Database\Eloquent\Collection($validUsers->all()))->loadMissing([
                'work_types',
                'subDepartment.deductionPlan',
                'user_detail',
                'department.deductionPlan',
                'timezone',
                'deductionPlan',
            ]);
        }

        $annualLeaveType = VacationType::where('name', 'Annual Leave')->first();

        $paddedStart = $startDate->copy()->subDay()->toDateString();
        $paddedEnd = $endDate->copy()->addDay()->toDateString();

        $clocksByUser = empty($userIds)
            ? collect()
            : ClockInOut::with('location')
                ->whereIn('user_id', $userIds)
                ->whereBetween('clock_in', [$startDate, $endDate])
                ->orderBy('clock_in')
                ->get()
                ->groupBy('user_id');

        $overtimeByUser = empty($userIds)
            ? collect()
            : OverTime::whereIn('user_id', $userIds)
                ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
                ->where('status', 'approved')
                ->with(['directApprovedBy', 'headApprovedBy'])
                ->get()
                ->groupBy('user_id');

        $vacationsByUser = empty($userIds)
            ? collect()
            : UserVacation::whereIn('user_id', $userIds)
                ->where('status', 'approved')
                ->whereDate('from_date', '<=', $paddedEnd)
                ->whereDate('to_date', '>=', $paddedStart)
                ->with(['vacationType', 'directApprover', 'headApprover', 'attachments'])
                ->get()
                ->groupBy('user_id');

        $excusesByUser = empty($userIds)
            ? collect()
            : Excuse::whereIn('user_id', $userIds)
                ->whereBetween('date', [$paddedStart, $paddedEnd])
                ->get()
                ->groupBy('user_id');

        $balanceYears = array_values(array_unique([
            $endDate->copy()->subDay()->year,
            $endDate->year,
            $endDate->copy()->addDay()->year,
        ]));

        $vacationBalancesByUser = (empty($userIds) || !$annualLeaveType)
            ? collect()
            : UserVacationBalance::whereIn('user_id', $userIds)
                ->where('vacation_type_id', $annualLeaveType->id)
                ->whereIn('year', $balanceYears)
                ->get()
                ->groupBy('user_id');

        $activeSlotsByUser = empty($userIds)
            ? collect()
            : \Modules\Clocks\Models\B2bFixedPermissionSlot::whereIn('user_id', $userIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('user_id');

        foreach ($validUsers as $user) {
            $userDetailedRows = collect();
            $userRowStyles = [];
            $totalSchoolVisits = 0;
            $excuseTokensUsed = 0;
            $userWorkTypes = $user->work_types
                ->pluck('name')
                ->map(function ($name) {
                    return is_string($name) ? strtolower($name) : $name;
                })
                ->filter()
                ->values()
                ->all();
            $isPartTime = (bool) ($user->is_part_time ?? false);
            if (!$isPartTime) {
                $isPartTime = in_array('part time', $userWorkTypes, true);
            }

            $resolvedPlan = $planResolver->resolveForUser($user);

            $departmentName = strtoupper($user->department?->name ?? '');
            $isB2B = str_contains($departmentName, 'B2B');
            $isB2C = str_contains($departmentName, 'B2C');

            $deductionEngine = new DeductionRuleEngine($resolvedPlan);
            $planGraceMinutes = $resolvedPlan['grace_minutes'] ?? 15;
            $ruleState = [];
            $totalPlanMonetaryAmount = 0.0;
            $userPlanRowStart = $this->planRows->count();

            foreach ($resolvedPlan['rules'] as $planRule) {
                $categoryKey = $planRule['category'] ?? 'other';
                $color = ltrim($planRule['color'] ?? '', '#');
                if ($color !== '') {
                    $this->ruleLegend[$categoryKey] = strtoupper($color);
                }
            }

            $timezoneOffset = optional($user->timezone)->value ?? 0;
            $userTimezoneName = optional($user->timezone)->name ?? 'Africa/Cairo';
            $department = optional($user->department);
            $subDepartment = optional($user->subDepartment);
            $workScheduleType = strtolower($department->work_schedule_type ?? 'flexible');
            $isFlexibleSchedule = $workScheduleType !== 'strict';
            $userDetail = optional($user->user_detail);
            $worksOnSaturday = (bool) ($department?->works_on_saturday ?? false);
            if ($subDepartment && $subDepartment->works_on_saturday !== null) {
                $worksOnSaturday = (bool) $subDepartment->works_on_saturday;
            }
            if ($userDetail && $userDetail->works_on_saturday !== null) {
                $worksOnSaturday = (bool) $userDetail->works_on_saturday;
            }
            $workingHoursDay = (float) ($userDetail->working_hours_day ?? 8);
            if ($workingHoursDay <= 0) {
                $workingHoursDay = 8;
            }
            $requiredMinutesPerDay = (int) round($workingHoursDay * 60);
            $scheduledStartTime = $userDetail->start_time
                ?? optional($user->subDepartment)->flexible_start_time
                ?? ($department?->flexible_start_time ?? null)
                ?? ($department?->start_time ?? null)
                ?? '08:00:00';

            $userRangeStart = $startDate->copy()->addHours($timezoneOffset)->toDateString();
            $userRangeEnd = $endDate->copy()->addHours($timezoneOffset)->toDateString();

            $approvedVacations = $vacationsByUser->get($user->id, collect())
                ->filter(function ($vacation) use ($userRangeStart, $userRangeEnd) {
                    $vacFrom = Carbon::parse($vacation->from_date)->toDateString();
                    $vacTo = Carbon::parse($vacation->to_date)->toDateString();

                    return $vacFrom <= $userRangeEnd && $vacTo >= $userRangeStart;
                });

            $requestedVacationsByDate = [];
            foreach ($approvedVacations as $vacation) {
                $fromDate = Carbon::parse($vacation->from_date)->startOfDay();
                $toDate = Carbon::parse($vacation->to_date)->startOfDay();

                for ($vacDate = $fromDate->copy(); $vacDate->lte($toDate); $vacDate->addDay()) {
                    $requestedVacationsByDate[$vacDate->toDateString()][] = $vacation;
                }
            }

            $customVacationsByDate = [];
            $customVacationCacheKey = implode('|', [
                $user->department_id ?? 'null',
                $user->sub_department_id ?? 'null',
                $userRangeStart,
                $userRangeEnd,
            ]);

            if (!array_key_exists($customVacationCacheKey, $customVacationCache)) {
                if (!$user->department_id && !$user->sub_department_id) {
                    $customVacationCache[$customVacationCacheKey] = collect();
                } else {
                    $query = CustomVacation::query()
                        ->betweenDates(Carbon::parse($userRangeStart), Carbon::parse($userRangeEnd));

                    $hasConstraint = false;
                    if ($user->sub_department_id) {
                        $query->whereHas('subDepartments', function ($subQuery) use ($user) {
                            $subQuery->where('sub_departments.id', $user->sub_department_id);
                        });
                        $hasConstraint = true;
                    }

                    if ($user->department_id) {
                        $method = $hasConstraint ? 'orWhereHas' : 'whereHas';
                        $query->{$method}('departments', function ($deptQuery) use ($user) {
                            $deptQuery->where('departments.id', $user->department_id);
                        });
                        $hasConstraint = true;
                    }

                    $customVacationCache[$customVacationCacheKey] = $hasConstraint
                        ? $query->get()
                        : collect();
                }
            }

            $customVacations = $customVacationCache[$customVacationCacheKey];
            foreach ($customVacations as $customVacation) {
                $fromDate = $customVacation->start_date->copy();
                $toDate = $customVacation->end_date->copy();

                for ($vacDate = $fromDate->copy(); $vacDate->lte($toDate); $vacDate->addDay()) {
                    $customVacationsByDate[$vacDate->toDateString()][] = $customVacation;
                }
            }

            $vacationBalanceYear = Carbon::parse($userRangeEnd)->year;
            $vacationDaysLeft = $vacationBalancesByUser->get($user->id, collect())
                ->filter(function ($balance) use ($vacationBalanceYear) {
                    return (int) $balance->year === $vacationBalanceYear;
                })
                ->sum(function ($balance) {
                    return (float) ($balance->remaining_days ?? 0);
                });
            $overallTotals['vacation_days_left'] += $vacationDaysLeft;

            $clocks = $clocksByUser->get($user->id, collect());

            $overtimeRecords = $overtimeByUser->get($user->id, collect())
                ->keyBy(function ($record) {
                    return $record->date;
                });

            $userExcusesAll = $excusesByUser->get($user->id, collect());
            $approvedExcusesByDate = $userExcusesAll
                ->filter(function ($excuse) {
                    $st = $excuse->status;
                    if ($st instanceof StatusEnum) {
                        return $st === StatusEnum::Approved;
                    }

                    return is_string($st) && strtolower($st) === StatusEnum::Approved->value;
                })
                ->groupBy(function ($excuse) {
                    return Carbon::parse($excuse->date)->toDateString();
                });

            $grouped = $clocks->groupBy(function ($clock) use ($timezoneOffset) {
                return Carbon::parse($clock->clock_in, 'UTC')
                    ->addHours($timezoneOffset)
                    ->format('Y-m-d');
            });

            $dailyEntries = [];
            $totalRequiredMinutes = 0;
            $totalWorkedMinutes = 0;
            $totalRecordedOtMinutes = 0;
            $totalAttendanceOtMinutes = 0;
            $totalRawDeductionMinutes = 0;
            $totalExcuseMinutesApplied = 0;
            $totalChargeableDeductionMinutes = 0;
            $totalVacationDays = 0;
            $totalLatenessBeyondGrace = 0;
            $totalApprovedExcuseMinutes = 0;
            $totalIssueDays = 0;
            $totalWorkedDays = 0;

            $monthlyUsedExcuseMinutesAccumulator = 0;
            $monthlyExcuseLimit = 240; // 4 hours default (e.g. 2 excuses x 2h each)
            $excuseMinutesRemaining = $monthlyExcuseLimit;

            $activeSlot = $isB2B ? $activeSlotsByUser->get($user->id) : null;

            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
                $localDate = $date->copy()->setTimezone($userTimezoneName);
                $formattedDate = $localDate->format('Y-m-d');
                $dailyClocks = $grouped->get($formattedDate, collect());
                $requestedForDay = $requestedVacationsByDate[$formattedDate] ?? [];
                $customForDay = $customVacationsByDate[$formattedDate] ?? [];
                $hasRequestedVacation = !empty($requestedForDay);
                $hasCustomVacation = !empty($customForDay);

                // Check if this is a working day
                $isFriday = $localDate->isFriday();
                $isSaturday = $localDate->isSaturday();
                $isNonWorkingDay = $isFriday || ($isSaturday && !$worksOnSaturday);

                $hiringDate = $userDetail->hiring_date ?? 'N/A';
                $workType = $isPartTime ? 'Part-Time' : 'Full-Time';

                $transportationStatus = '';
                $isB2bDept = str_contains(strtolower($user->department?->name ?? ''), 'b2b');
                $subDeptName = $user->subDepartment?->name ?? $user->sub_department?->name ?? '';
                $hasBusInSubDept = (bool) preg_match('/(^|[^a-zA-Z0-9])bus([^a-zA-Z0-9]|$)/iu', $subDeptName)
                    && !preg_match('/(^|[^a-zA-Z0-9])no[-_ ]?bus([^a-zA-Z0-9]|$)/iu', $subDeptName);

                if ($isB2bDept || $hasBusInSubDept) {
                    $hasBusRule = collect($resolvedPlan['rules'])->contains('template_key', 'academic_bus_users');
                    $transportationStatus = ($hasBusRule || $hasBusInSubDept) ? 'Bus' : 'No Bus';
                }

                $vacationTags = [];
                $remarksTags = [];
                $hasRequestedVacationFlag = false;
                $hasCustomVacationFlag = false;

                $vacationDirectApprover = '';
                $vacationHeadApprover = '';

                // Collect labels for all days (including weekends/holidays)
                foreach ($requestedForDay as $vacation) {
                    $typeName = optional($vacation->vacationType)->name;
                    $isHalf = ($vacation->days_count == 0.5);
                    $halfDaySuffix = $isHalf ? ' (Half Day)' : '';
                    $label = $typeName
                        ? $typeName . $halfDaySuffix
                        : 'Vacation' . $halfDaySuffix;

                    if ($typeName === 'Sick Leave' && $vacation->attachments->isNotEmpty()) {
                        $url = $vacation->attachments->first()->file_url;
                        $label = '=HYPERLINK("' . $url . '", "' . $label . '")';
                    }

                    $vacationTags[] = $label;
                    if ($isHalf) {
                        $remarksTags[] = $label;
                    }
                    $hasRequestedVacationFlag = true;
                }

                foreach ($customForDay as $vacation) {
                    $label = $vacation->name;
                    $vacationTags[] = $label;
                    $remarksTags[] = $label;
                    $hasCustomVacationFlag = true;
                }

                $isVacation = $hasRequestedVacation || $hasCustomVacation;

                $isHalfDay = false;
                if ($isVacation) {
                    foreach ($requestedForDay as $vacation) {
                        if ($vacation->days_count == 0.5) {
                            $isHalfDay = true;
                            break;
                        }
                    }
                    if (!$isHalfDay) {
                        foreach ($customForDay as $vacation) {
                            if (!$vacation->is_full_day) {
                                $isHalfDay = true;
                                break;
                            }
                        }
                    }
                }

                // Balance and Approver logic only for working days
                if (!$isNonWorkingDay) {
                    if ($hasRequestedVacation) {
                        $totalVacationDays += $isHalfDay ? 0.5 : 1;
                    }
                    if ($hasRequestedVacation && !empty($requestedForDay)) {
                        $firstVacation = $requestedForDay[0];
                        $vacationDirectApprover = $firstVacation->directApprover ? $firstVacation->directApprover->name : '';
                        $vacationHeadApprover = $firstVacation->headApprover ? $firstVacation->headApprover->name : '';
                    }
                }

                if ($vacationTags) {
                    $vacationTags = array_values(array_unique($vacationTags));
                }
                if ($remarksTags) {
                    $remarksTags = array_values(array_unique($remarksTags));
                }

                $vacationLabel = $vacationTags ? implode(' | ', $vacationTags) : '';
                $remarksLabel = $remarksTags ? implode(' | ', $remarksTags) : '';

                // Extract vacation approver names (use first vacation if multiple)


                // Handle days without clock entries
                // If it's a half-day vacation, we proceed to deduction evaluation even if clocks are missing
                if ($dailyClocks->isEmpty() && !$isHalfDay) {
                    // Check if there's an overtime record for this day
                    $overtimeRecord = $overtimeRecords->get($formattedDate);
                    $recordedOtMinutes = $overtimeRecord ? (int) $overtimeRecord->overtime_minutes : 0;
                    $mission_flag = $overtimeRecord ? ($overtimeRecord->mission_flag ? 'YES' : 'NO') : 'NO';
                    $directApprover = $overtimeRecord && $overtimeRecord->directApprovedBy ? $overtimeRecord->directApprovedBy->name : '';
                    $headApprover = $overtimeRecord && $overtimeRecord->headApprovedBy ? $overtimeRecord->headApprovedBy->name : '';

                    // Add entry for days without clock data
                    $dailyEntries[] = [
                        'row_data' => [
                            'Date' => $formattedDate,
                            'Name' => $user->name,
                            'Clock In' => (string) $vacationLabel,
                            'Clock Out' => (string) $vacationLabel,
                            'Code' => $user->code,
                            'Department' => $user->department?->name ?? 'N/A',
                            'Hiring Date' => $hiringDate,
                            'Work Type' => $workType,
                            'Transportation Status' => $transportationStatus,
                            'Total Hours in That Day' => '00:00',
                            'Total Over time in That Day' => $this->formatMinutes($recordedOtMinutes),
                            'is_mission' => $mission_flag,
                            'OT Direct Approved By' => $directApprover,
                            'OT Head Approved By' => $headApprover,
                            'Plan Deduction in That Day' => '00:00',
                            'Deduction Details' => '',
                            'Deduction Days' => '',
                            'Excuse Deducted in That Day' => '00:00',
                            'Excuse Remaining (Policy 4h)' => '',
                            'Total Excuses in That Day' => '00:00',
                            'Is this date has vacation' => $remarksLabel,
                            'Vacation Label' => $vacationLabel,
                            'Vacation Direct Approved By' => $vacationDirectApprover,
                            'Vacation Head Approved By' => $vacationHeadApprover,
                            'Location In' => '',
                            'Location Out' => '',
                            'Attendance Over time in That Day' => '00:00',
                        ],
                        'segments' => [],
                        'weekend' => $localDate->isFriday() || $localDate->isSaturday(),
                        'ot_status' => $recordedOtMinutes > 0
                            ? strtolower($overtimeRecord?->overall_status ?? 'pending')
                            : null,
                        'raw_deduction_minutes' => 0,
                        'excuse_applied_minutes' => 0,
                        'chargeable_deduction_minutes' => 0,
                        'deduction_rules' => [],
                        'deduction_detail' => '',
                        'plan_monetary_amount' => null,
                        'deduction_color' => null,
                        'is_vacation' => $isVacation,
                        'has_requested_vacation' => $hasRequestedVacationFlag,
                        'has_custom_vacation' => $hasCustomVacationFlag,
                        'is_half_day' => $isHalfDay,
                        'worked_minutes' => 0,
                        'required_minutes' => $requiredMinutesPerDay,
                        'issue_columns' => [],
                        'is_school_visit' => false,
                        'multi_segment' => false,
                    ];

                    // Add to totals if there's overtime
                    if ($recordedOtMinutes > 0) {
                        $totalRecordedOtMinutes += $recordedOtMinutes;
                    }

                    continue;
                }

                $hasIssue = false;
                $issueColumns = [];
                $workedMinutes = 0;
                $earliestIn = null;
                $latestOut = null;
                $firstLocIn = '';
                $lastLocOut = '';
                $segments = [];
                $baselineClockForSchedule = null;

                if ($dailyClocks->isNotEmpty()) {
                    foreach ($dailyClocks as $clock) {
                        $clockIn = $clock->clock_in ? Carbon::parse($clock->clock_in, 'UTC') : null;
                        $clockOut = $clock->clock_out ? Carbon::parse($clock->clock_out, 'UTC') : null;

                        if ($clockIn && $clockOut) {
                            $diff = $clockIn->diffInMinutes($clockOut);
                            $workedMinutes += $diff;
                        }

                        if (!$clockIn) {
                            $hasIssue = true;
                            if (!in_array('C', $issueColumns, true)) {
                                $issueColumns[] = 'C';
                            }
                        }

                        if (!$clockOut) {
                            $hasIssue = true;
                            if (!in_array('D', $issueColumns, true)) {
                                $issueColumns[] = 'D';
                            }
                        }

                        if ($clockIn && (!$earliestIn || $clockIn->lt($earliestIn))) {
                            $earliestIn = $clockIn->copy();
                            $baselineClockForSchedule = $clock;
                            $firstLocIn = $clock->location_type === 'float'
                                ? ($clock->address_clock_in ?? '')
                                : ($clock->location_type === 'home'
                                    ? 'home'
                                    : ($clock->location_type === 'site' && $clock->clock_in ? optional($clock->location)->name : ''));
                        }

                        if ($clockOut && (!$latestOut || $clockOut->gt($latestOut))) {
                            $latestOut = $clockOut->copy();
                            $lastLocOut = $clock->location_type === 'float'
                                ? ($clock->address_clock_out ?? '')
                                : ($clock->location_type === 'home'
                                    ? 'home'
                                    : ($clock->location_type === 'site' && $clock->clock_out ? optional($clock->location)->name : ''));
                        }

                        $timezoneOffset = optional($user->timezone)->value ?? 0;
                        $segments[] = [
                            'in' => $clockIn ? $clockIn->copy()->addHours($timezoneOffset)->format('h:i A') : '',
                            'out' => $clockOut ? $clockOut->copy()->addHours($timezoneOffset)->format('h:i A') : '',
                            'is_missing_out' => !$clockOut && $clockIn,
                        ];
                    }
                }

                $actualEarliestIn = $earliestIn ? $earliestIn->copy() : null;
                $actualLatestOut = $latestOut ? $latestOut->copy() : null;

                $timezoneOffset = optional($user->timezone)->value ?? 0;
                $dailyApprovedExcuses = $approvedExcusesByDate->get($formattedDate, collect());

                $dailyApprovedExcuseMinutes = 0;
                foreach ($dailyApprovedExcuses as $excuse) {
                    $excuseFromLocal = Carbon::parse($formattedDate . ' ' . $excuse->from);
                    $excuseToLocal = Carbon::parse($formattedDate . ' ' . $excuse->to);

                    if ($excuseFromLocal->greaterThan($excuseToLocal)) {
                        $excuseToLocal->addDay();
                    }

                    $dailyApprovedExcuseMinutes += $excuseFromLocal->diffInMinutes($excuseToLocal);

                    $excuseFromUtc = $excuseFromLocal->copy()->subHours($timezoneOffset);
                    $excuseToUtc = $excuseToLocal->copy()->subHours($timezoneOffset);

                    if (!$earliestIn || $excuseFromUtc->lt($earliestIn)) {
                        $earliestIn = $excuseFromUtc->copy();
                    }
                    if (!$latestOut || $excuseToUtc->gt($latestOut)) {
                        $latestOut = $excuseToUtc->copy();
                    }
                }

                $totalApprovedExcuseMinutes += $dailyApprovedExcuseMinutes;

                // Monthly cap logic
                $remainingPool = max(0, $monthlyExcuseLimit - $monthlyUsedExcuseMinutesAccumulator);
                $applicableExcuseMinutes = min($dailyApprovedExcuseMinutes, $remainingPool);
                $monthlyUsedExcuseMinutesAccumulator += $applicableExcuseMinutes;
                $excuseMinutesRemaining = max(0, $monthlyExcuseLimit - $monthlyUsedExcuseMinutesAccumulator);

                $actualWorkedMinutes = $workedMinutes;
                $workedMinutes += $applicableExcuseMinutes;

                $earliestInLocal = $earliestIn ? $earliestIn->copy()->addHours($timezoneOffset) : null;
                $latestOutLocal = $latestOut ? $latestOut->copy()->addHours($timezoneOffset) : null;

                $effectiveSchedule = $this->resolveEffectiveSchedule(
                    $user,
                    $baselineClockForSchedule,
                    $localDate,
                    $timezoneOffset,
                    $scheduledStartTime,
                    $requiredMinutesPerDay,
                    $isFlexibleSchedule
                );

                $scheduledStartLocal = $effectiveSchedule['start'];
                $scheduledEndLocal = $effectiveSchedule['end'];
                $expectedScheduledMinutes = $effectiveSchedule['minutes'];
                $scheduleSource = $effectiveSchedule['source'] ?? 'default';

                $isFriday = $localDate->isFriday();
                $isSaturday = $localDate->isSaturday();
                $isNonWorkingWeekend = $isFriday || ($isSaturday && !$worksOnSaturday);

                $requiredMinutes = $isNonWorkingWeekend ? 0 : $expectedScheduledMinutes;
                if ($isHalfDay) {
                    $requiredMinutes = (int) round($requiredMinutes / 2);
                }
                $totalRequiredMinutes += $requiredMinutes;

                if ($hasIssue) {
                    $totalIssueDays++;
                    $requiredMinutes = 0;
                }

                $latenessBeyondGrace = 0;
                $latenessMinutesActual = 0;
                if ($earliestIn && $requiredMinutes > 0 && $scheduledStartLocal) {
                    $baselineStartUtc = $scheduledStartLocal->copy()->setTimezone('UTC');
                    $graceEnd = $baselineStartUtc->copy()->addMinutes($planGraceMinutes);

                    $diffActual = $baselineStartUtc->diffInMinutes($earliestIn, false);
                    if ($diffActual > 0) {
                        $latenessMinutesActual = $diffActual;
                    }

                    if ($earliestIn->greaterThan($graceEnd)) {
                        $latenessBeyondGrace = $graceEnd->diffInMinutes($earliestIn);
                    }
                }

                $scheduledStartMinutes = $scheduledStartLocal ? ($scheduledStartLocal->hour * 60 + $scheduledStartLocal->minute) : null;
                $scheduledEndMinutes = $scheduledEndLocal ? ($scheduledEndLocal->hour * 60 + $scheduledEndLocal->minute) : null;
                $earliestInMinutes = $earliestInLocal ? ($earliestInLocal->hour * 60 + $earliestInLocal->minute) : null;
                $latestOutMinutes = $latestOutLocal ? ($latestOutLocal->hour * 60 + $latestOutLocal->minute) : null;
                $workedMeetsExpected = $expectedScheduledMinutes > 0 && $workedMinutes >= $expectedScheduledMinutes;
                $workedMeetsRequired = $requiredMinutes > 0 && $workedMinutes >= $requiredMinutes;

                $attendanceOvertimeMinutes = $this->computeAttendanceOvertimeMinutes($actualWorkedMinutes, $formattedDate);

                $overtimeRecord = $overtimeRecords->get($formattedDate);
                $recordedOtMinutes = $overtimeRecord ? (int) $overtimeRecord->overtime_minutes : 0;
                $mission_flag = $overtimeRecord ? ($overtimeRecord->mission_flag ? 'YES' : 'NO') : 'NO';
                $directApprover = $overtimeRecord && $overtimeRecord->directApprovedBy ? $overtimeRecord->directApprovedBy->name : '';
                $headApprover = $overtimeRecord && $overtimeRecord->headApprovedBy ? $overtimeRecord->headApprovedBy->name : '';

                if ($isPartTime) {
                    $attendanceOvertimeMinutes = 0;
                    $recordedOtMinutes = 0;
                    $latenessMinutesActual = 0;
                    $latenessBeyondGrace = 0;
                }

                $slotMinutesToday = 0;
                if ($activeSlot && !$isVacation && !$isNonWorkingDay) {
                    $localDayName = strtolower($localDate->format('l'));
                    if ($localDayName === $activeSlot->day_of_week) {
                        // Respect expiry date
                        $isExpired = $activeSlot->expires_at && Carbon::parse($activeSlot->expires_at)->startOfDay()->lt($localDate->copy()->startOfDay());
                        if (!$isExpired) {
                            $slotMinutesToday = 60; // fixed 1h
                        }
                    }
                }

                $shortfall = max(0, $requiredMinutes - $workedMinutes - $slotMinutesToday);

                $dailyLocationTypes = $dailyClocks
                    ->pluck('location_type')
                    ->filter()
                    ->map(function ($type) {
                        return is_string($type) ? strtolower($type) : $type;
                    })
                    ->unique()
                    ->values()
                    ->all();

                $evaluationMetrics = [
                    'date' => $formattedDate,
                    'day_of_week' => strtolower($localDate->format('l')),
                    'required_minutes' => $requiredMinutes,
                    'default_daily_minutes' => $requiredMinutesPerDay,
                    'expected_minutes' => $expectedScheduledMinutes,
                    'worked_minutes' => $workedMinutes,
                    'shortfall_minutes' => $shortfall,
                    'excuse_applied_minutes' => $applicableExcuseMinutes,
                    'lateness_minutes_actual' => $latenessMinutesActual ?? 0,
                    'lateness_beyond_grace' => $latenessBeyondGrace,
                    'attendance_overtime_minutes' => $attendanceOvertimeMinutes,
                    'recorded_ot_minutes' => $recordedOtMinutes,
                    'is_mission' => $mission_flag,
                    'is_issue' => $hasIssue,
                    'is_vacation' => $isVacation,
                    'location_types' => $dailyLocationTypes,
                    'user_work_types' => $userWorkTypes,
                    'expected_schedule_start' => $scheduledStartLocal ? $scheduledStartLocal->format('H:i:s') : null,
                    'expected_schedule_end' => $scheduledEndLocal ? $scheduledEndLocal->format('H:i:s') : null,
                    'expected_schedule_start_minutes' => $scheduledStartMinutes,
                    'expected_schedule_end_minutes' => $scheduledEndMinutes,
                    'expected_schedule_source' => $scheduleSource,
                    'first_clock_in_time' => $earliestInLocal ? $earliestInLocal->format('H:i:s') : null,
                    'first_clock_in_minutes' => $earliestInMinutes,
                    'last_clock_out_time' => $latestOutLocal ? $latestOutLocal->format('H:i:s') : null,
                    'last_clock_out_minutes' => $latestOutMinutes,
                    'worked_minutes_meets_expected' => $workedMeetsExpected,
                    'worked_minutes_meets_required' => $workedMeetsRequired,
                    'is_part_time' => $isPartTime,
                    'overtime_locked' => $isPartTime,
                ];

                $evaluationMetrics['excuse_applied_minutes'] = $applicableExcuseMinutes;

                $appliedRules = [];
                $planMonetaryDeduction = 0.0;
                $rawDeductionMinutes = 0;
                $skipDeductions = $isPartTime || ($isVacation && !$isHalfDay) || $isNonWorkingWeekend;

                if ($skipDeductions) {
                    $latenessMinutesActual = 0;
                    $latenessBeyondGrace = 0;
                } else {
                    if ($isHalfDay) {
                        $latenessMinutesActual = 0;
                        $latenessBeyondGrace = 0;
                    }
                    $evaluation = $deductionEngine->evaluate($evaluationMetrics, $ruleState);
                    $appliedRules = $evaluation['applied_rules'] ?? [];

                    $planMonetaryDeduction = $evaluation['monetary_amount'] ?? 0.0;
                    $totalPlanMonetaryAmount += $planMonetaryDeduction;
                    $rawDeductionMinutes = $hasIssue ? 0 : (int) ($evaluation['deduction_minutes'] ?? 0);

                    if ($hasIssue || $rawDeductionMinutes === 0) {
                        $latenessBeyondGrace = 0;
                    }
                }

                $deductionDetailSummary = collect($appliedRules)
                    ->map(function (array $rule) {
                        $minutes = $rule['deduction_minutes'] ?? 0;
                        $label = $rule['label'] ?? 'Rule';

                        return $label . ' (' . $this->formatMinutes($minutes) . ')';
                    })
                    ->implode('; ');

                if (!empty($appliedRules)) {
                    foreach ($appliedRules as $rule) {
                        $categoryKey = $rule['category'] ?? 'other';
                        $color = $rule['color'] ?? null;

                        if ($color) {
                            $this->ruleLegend[$categoryKey] = strtoupper(ltrim($color, '#'));
                        } elseif (!isset($this->ruleLegend[$categoryKey])) {
                            $this->ruleLegend[$categoryKey] = $this->defaultCategoryColors[$categoryKey] ?? $this->defaultCategoryColors['other'];
                        }

                        $this->planRows->push([
                            'Employee' => $user->name,
                            'Code' => $user->code,
                            'Department' => $user->department?->name ?? 'N/A',
                            'Date' => $formattedDate,
                            'Category' => ucfirst(str_replace('_', ' ', $rule['category'] ?? 'other')),
                            'Rule' => $rule['label'] ?? '',
                            'Deduction Minutes' => $rule['deduction_minutes'] ?? 0,
                            'Deduction HH:MM' => $this->formatMinutes($rule['deduction_minutes'] ?? 0),
                            'Monetary Amount' => $rule['monetary_amount'] ?? null,
                            'Notes' => $rule['notes'] ?? null,
                            'Source' => is_array($rule['source'] ?? null) ? ($rule['source']['type'] ?? null) : null,
                            'Color' => $rule['color'] ?? ($this->defaultCategoryColors[$rule['category'] ?? 'other'] ?? $this->defaultCategoryColors['other']),
                        ]);
                    }
                } else {
                    $deductionDetailSummary = '';
                }

                if ($actualWorkedMinutes > 0) {
                    $totalWorkedDays++;
                }

                $totalWorkedMinutes += $actualWorkedMinutes;
                $totalRecordedOtMinutes += $recordedOtMinutes;
                $totalAttendanceOtMinutes += $attendanceOvertimeMinutes;
                $totalRawDeductionMinutes += $rawDeductionMinutes;
                $totalLatenessBeyondGrace += $latenessBeyondGrace;


                $isSchoolVisit = false;
                if (!$isNonWorkingDay && !$isVacation && $dailyClocks->isNotEmpty()) {
                    foreach ($dailyClocks as $clock) {
                        if ($clock->location_type === 'site' && $clock->location) {
                            if ($clock->location->is_school) {
                                $isSchoolVisit = true;
                                break;
                            }
                        } elseif ($clock->location_type === 'float') {
                            $locName = strtolower($clock->address_clock_in ?? '');
                            $excludedKeywords = ['pyramakerz', 'office', 'company', 'home'];
                            $isExcluded = false;
                            foreach ($excludedKeywords as $keyword) {
                                if (str_contains($locName, $keyword)) {
                                    $isExcluded = true;
                                    break;
                                }
                            }
                            if (!$isExcluded && $locName !== '') {
                                $isSchoolVisit = true;
                                break;
                            }
                        }
                    }
                }

                if ($isSchoolVisit) {
                    $totalSchoolVisits = ($totalSchoolVisits ?? 0) + 1;
                }

                $timezoneOffset = optional($user->timezone)->value ?? 0;
                $clockInValue = $actualEarliestIn ? $actualEarliestIn->copy()->addHours($timezoneOffset)->format('h:i A') : '';
                $clockOutValue = $actualLatestOut ? $actualLatestOut->copy()->addHours($timezoneOffset)->format('h:i A') : '';

                if ($isVacation && $vacationLabel !== '') {
                    if (!$clockInValue) $clockInValue = (string) $vacationLabel;
                    if (!$clockOutValue) $clockOutValue = (string) $vacationLabel;
                }

                $dailyEntries[] = [
                    'row_data' => [
                        'Date' => $formattedDate,
                        'Name' => $user->name,
                        'Clock In' => $clockInValue,
                        'Clock Out' => $clockOutValue,
                        'Code' => $user->code,
                        'Department' => $user->department?->name ?? 'N/A',
                        'Hiring Date' => $hiringDate,
                        'Work Type' => $workType,
                        'Transportation Status' => $transportationStatus,
                        'Total Hours in That Day' => $this->formatMinutes($actualWorkedMinutes),
                        'Total Over time in That Day' => $this->formatMinutes($recordedOtMinutes),
                        'is_mission' => $mission_flag,
                        'OT Direct Approved By' => $directApprover,
                        'OT Head Approved By' => $headApprover,
                        'Plan Deduction in That Day' => $this->formatMinutes($rawDeductionMinutes),
                        'Deduction Details' => $deductionDetailSummary,
                        'Deduction Days' => '', // Blank column as requested
                        'Excuse Deducted in That Day' => '',
                        'Excuse Remaining (Policy 4h)' => '',
                        'Total Excuses in That Day' => $this->formatMinutes($dailyApprovedExcuseMinutes),
                        'Is this date has vacation' => $vacationLabel,
                        'Vacation Direct Approved By' => $vacationDirectApprover,
                        'Vacation Head Approved By' => $vacationHeadApprover,
                        'Location In' => $firstLocIn,
                        'Location Out' => $lastLocOut,
                        'Attendance Over time in That Day' => $this->formatMinutes($attendanceOvertimeMinutes),
                        'School Visits' => $isSchoolVisit ? 1 : 0,
                    ],
                    'segments' => $dailyClocks->count() > 1 ? $segments : [],
                    'weekend' => $localDate->isFriday() || $localDate->isSaturday(),
                    'ot_status' => $recordedOtMinutes > 0
                        ? strtolower($overtimeRecord?->overall_status ?? 'pending')
                        : ($attendanceOvertimeMinutes > 0 ? 'pending' : null),
                    'raw_deduction_minutes' => $rawDeductionMinutes,
                    'excuse_applied_minutes' => 0,
                    'chargeable_deduction_minutes' => $rawDeductionMinutes,
                    'deduction_rules' => $appliedRules,
                    'deduction_detail' => $deductionDetailSummary,
                    'plan_monetary_amount' => $planMonetaryDeduction,
                    'deduction_color' => $appliedRules[0]['color'] ?? null,
                    'is_vacation' => $isVacation,
                    'has_requested_vacation' => $hasRequestedVacationFlag,
                    'has_custom_vacation' => $hasCustomVacationFlag,
                    'is_half_day' => $isHalfDay,
                    'worked_minutes' => $actualWorkedMinutes,
                    'required_minutes' => $requiredMinutes,
                    'issue_columns' => $issueColumns,
                    'is_school_visit' => $isSchoolVisit,
                    'multi_segment' => $dailyClocks->count() > 1,
                ];
            }


            // Apply monthly cumulative excuse tracking to entries
            foreach ($dailyEntries as &$entry) {
                $entry['chargeable_deduction_minutes'] = $entry['raw_deduction_minutes'];
            }
            unset($entry);

            foreach ($dailyEntries as $entry) {

                $totalExcuseMinutesApplied += $entry['excuse_applied_minutes'];
                $totalChargeableDeductionMinutes += $entry['chargeable_deduction_minutes'];

                $row = $entry['row_data'];
                $row['Excuse Deducted in That Day'] = $this->formatMinutes($entry['excuse_applied_minutes']);
                $row['Excuse Remaining (Policy 4h)'] = '';

                $aggregatedRow = $row;
                $aggregatedRow['Plan Monetary Amount'] = $entry['plan_monetary_amount'] !== null
                    ? round($entry['plan_monetary_amount'], 2)
                    : null;

                if (!empty($entry['segments']) && count($entry['segments']) > 0) {
                    foreach ($entry['segments'] as $index => $segment) {
                        $segmentRow = $aggregatedRow;
                        $segmentRow['Clock In'] = $segment['in'] ?? '';
                        $segmentRow['Clock Out'] = $segment['out'] ?? '';
                        // For secondary segments, we might want to clear some daily totals to avoid confusion, 
                        // but usually users want to see the context. Let's keep it for now.
                        $this->aggregatedRows->push($segmentRow);
                    }
                } else {
                    $this->aggregatedRows->push($aggregatedRow);
                }

                $this->detailedRows->push($row);
                $rowNumber = 1 + $this->detailedRows->count();
                $styleEntry = [
                    'row' => $rowNumber,
                    'ot_status' => $entry['ot_status'],
                    'weekend' => $entry['weekend'],
                    'issue_columns' => $entry['issue_columns'] ?? [],
                    'worked_minutes' => $entry['worked_minutes'] ?? null,
                    'required_minutes' => $entry['required_minutes'] ?? null,
                    'raw_deduction_minutes' => $entry['raw_deduction_minutes'] ?? 0,
                    'deduction_color' => $entry['deduction_color'] ?? null,
                    'deduction_rules' => $entry['deduction_rules'] ?? [],
                    'vacation' => $entry['is_vacation'] ?? false,
                    'has_requested_vacation' => $entry['has_requested_vacation'] ?? false,
                    'has_custom_vacation' => $entry['has_custom_vacation'] ?? false,
                    'is_half_day' => $entry['is_half_day'] ?? false,
                    'multi_segment' => $entry['multi_segment'] ?? false,
                    'is_school_visit' => $entry['is_school_visit'] ?? false,
                    'row_data' => $row,
                ];
                $this->rowStyles[] = $styleEntry;

                $userDetailedRows->push($row);
                $userStyleEntry = $styleEntry;
                $userStyleEntry['row'] = 1 + $userDetailedRows->count();
                $userRowStyles[] = $userStyleEntry;

                // Segment rows removed per user request: "just show the first in and last out"
            }

            $userTotalDetailedRow = [
                'Date' => '---TOTAL for ' . $user->name . '---',
                'Name' => $user->name,
                'Clock In' => '-',
                'Clock Out' => '-',
                'Code' => $user->code,
                'Department' => $user->department?->name ?? 'N/A',
                'Hiring Date' => $hiringDate,
                'Work Type' => $workType,
                'Transportation Status' => $transportationStatus,
                'Total Hours in That Day' => $this->formatMinutes($totalWorkedMinutes),
                'Total Over time in That Day' => $this->formatMinutes($totalRecordedOtMinutes),
                'is_mission' => '',
                'OT Direct Approved By' => '',
                'OT Head Approved By' => '',
                'Plan Deduction in That Day' => $this->formatMinutes($totalRawDeductionMinutes),
                'Deduction Details' => '',
                'Deduction Days' => '0',
                'Excuse Deducted in That Day' => $this->formatMinutes($totalExcuseMinutesApplied),
                'Excuse Remaining (Policy 4h)' => $this->formatMinutes(max(0, $excuseMinutesRemaining)),
                'Total Excuses in That Day' => $this->formatMinutes($totalApprovedExcuseMinutes),
                'Is this date has vacation' => '',
                'Vacation Direct Approved By' => '',
                'Vacation Head Approved By' => '',
                'Location In' => '',
                'Location Out' => '',
                'Attendance Over time in That Day' => $this->formatMinutes($totalAttendanceOtMinutes),
                'School Visits' => $totalSchoolVisits ?? 0,
            ];

            $this->detailedRows->push($userTotalDetailedRow);

            $rowNumber = 1 + $this->detailedRows->count();
            $this->rowStyles[] = [
                'row' => $rowNumber,
                'row_data' => $userTotalDetailedRow,
            ];

            $userDetailedRows->push($userTotalDetailedRow);
            $userRowStyles[] = [
                'row' => 1 + $userDetailedRows->count(),
                'row_data' => $userTotalDetailedRow,
            ];

            $this->aggregatedRows->push([
                'Date' => '---TOTAL for ' . $user->name . '----',
                'Name' => $user->name,
                'Clock In' => 'N/A',
                'Clock Out' => 'N/A',
                'Code' => $user->code,
                'Department' => $user->department?->name ?? 'N/A',
                'Hiring Date' => '',
                'Work Type' => '',
                'Transportation Status' => '',
                'Total Hours in That Day' => $this->formatMinutes($totalWorkedMinutes),
                'Total Over time in That Day' => $this->formatMinutes($totalRecordedOtMinutes),
                'is_mission' => '',
                'OT Direct Approved By' => '',
                'OT Head Approved By' => '',
                'Plan Deduction in That Day' => $this->formatMinutes($totalRawDeductionMinutes),
                'Deduction Details' => '',
                'Deduction Days' => '',
                'Excuse Deducted in That Day' => $this->formatMinutes($totalExcuseMinutesApplied),
                'Excuse Remaining (Policy 4h)' => $this->formatMinutes(max(0, $excuseMinutesRemaining)),
                'Total Excuses in That Day' => $this->formatMinutes($totalApprovedExcuseMinutes),
                'Is this date has vacation' => '',
                'Vacation Direct Approved By' => '',
                'Vacation Head Approved By' => '',
                'Location In' => 'N/A',
                'Location Out' => 'N/A',
                'Attendance Over time in That Day' => $this->formatMinutes($totalAttendanceOtMinutes),
                'School Visits' => $totalSchoolVisits ?? 0,
                'Plan Monetary Amount' => round($totalPlanMonetaryAmount, 2),
            ]);

            $userSeparatorRow = [
                'Date' => '--------------------',
                'Name' => '',
                'Clock In' => '',
                'Clock Out' => '',
                'Code' => '',
                'Department' => '',
                'Total Hours in That Day' => '',
                'Total Over time in That Day' => '',
                'is_mission' => '',
                'OT Direct Approved By' => '',
                'OT Head Approved By' => '',
                'Plan Deduction in That Day' => '',
                'Deduction Details' => '',
                'Excuse Deducted in That Day' => '',
                'Excuse Remaining (Policy 4h)' => '',
                'Total Excuses in That Day' => '',
                'Is this date has vacation' => '',
                'Location In' => '',
                'Location Out' => '',
                'Attendance Over time in That Day' => '',
            ];

            $this->detailedRows->push($userSeparatorRow);
            $userDetailedRows->push($userSeparatorRow);

            $this->perUserDetailedRows[$user->id] = $userDetailedRows;
            $this->perUserRowStyles[$user->id] = $userRowStyles;

            $this->aggregatedRows->push([
                'Date' => '--------------------',
                'Name' => '',
                'Clock In' => '',
                'Clock Out' => '',
                'Code' => '',
                'Department' => '',
                'Total Hours in That Day' => '',
                'Total Over time in That Day' => '',
                'is_mission' => '',
                'OT Direct Approved By' => '',
                'OT Head Approved By' => '',
                'Plan Deduction in That Day' => '',
                'Deduction Details' => '',
                'Excuse Deducted in That Day' => '',
                'Excuse Remaining (Policy 4h)' => '',
                'Total Excuses in That Day' => '',
                'Is this date has vacation' => '',
                'Vacation Direct Approved By' => '',
                'Vacation Head Approved By' => '',
                'Location In' => '',
                'Location Out' => '',
                'Attendance Over time in That Day' => '',
                'Plan Monetary Amount' => null,
            ]);

            if ($this->planRows->count() === $userPlanRowStart) {
                $this->planRows->push([
                    'Employee' => $user->name,
                    'Code' => $user->code,
                    'Department' => $user->department?->name ?? 'N/A',
                    'Date' => '',
                    'Category' => 'No Conditions',
                    'Rule' => 'No deduction rules triggered',
                    'Deduction Minutes' => 0,
                    'Deduction HH:MM' => '00:00',
                    'Monetary Amount' => null,
                    'Notes' => '',
                    'Source' => '',
                    'Color' => $this->defaultCategoryColors['other'],
                ]);
            }

            $excuseStats = $this->collectExcuseStats($user, $startDate->copy(), $endDate->copy(), $userTimezoneName, $userExcusesAll);
            $excuseTokensUsed = $excuseStats['approved']['count'] ?? 0;
            $excuseSummaryForNotes = $this->summarizeExcuseStatsForNotes($excuseStats);

            $hourlyRate = $userDetail->hourly_rate;
            $overtimeRate = $userDetail->overtime_hourly_rate;
            $baseSalary = $userDetail->salary;

            $workedHours = $totalWorkedMinutes / 60;
            $recordedOtHours = $totalRecordedOtMinutes / 60;

            $workedPay = $hourlyRate !== null ? round($hourlyRate * $workedHours, 2) : null;
            $otPay = $overtimeRate !== null ? round($overtimeRate * $recordedOtHours, 2) : null;
            $grossPay = ($baseSalary ?? 0) + ($workedPay ?? 0) + ($otPay ?? 0);

            $deductionAmount = null;
            if ($hourlyRate !== null) {
                $deductionAmount = round(($hourlyRate / 60) * $totalChargeableDeductionMinutes, 2);
            }

            $netPay = $grossPay - ($deductionAmount ?? 0);

            $notes = sprintf(
                'Required %s, worked %s, shortfall beyond grace %s. Late beyond grace not recouped: %s. Excuse tokens used: %d. Chargeable deduction %s. Plan deduction amount %.2f. Excuses summary: %s.',
                $this->formatMinutes($totalRequiredMinutes),
                $this->formatMinutes($totalWorkedMinutes),
                $this->formatMinutes($totalRawDeductionMinutes),
                $this->formatMinutes($totalLatenessBeyondGrace),
                $excuseTokensUsed,
                $this->formatMinutes($totalChargeableDeductionMinutes),
                round($totalPlanMonetaryAmount, 2),
                $excuseSummaryForNotes
            );

            $summaryRow = [
                'Employee' => $user->name,
                'Code' => $user->code,
                'Department' => $user->department?->name ?? 'N/A',
                'Total Days Worked' => $totalWorkedDays,
                'Total Worked Hours' => $this->formatMinutes($totalWorkedMinutes),
                'Total Approved OT Hours' => $this->formatMinutes($totalRecordedOtMinutes),
                'Total Attendance OT Hours' => $this->formatMinutes($totalAttendanceOtMinutes),
                'Raw Deduction Hours' => $this->formatMinutes($totalRawDeductionMinutes),
                'Excuse Hours Used' => $this->formatMinutes($totalExcuseMinutesApplied),
                'Approved Excuses' => $this->formatExcuseStat($excuseStats['approved'] ?? []),
                'Pending Excuses' => $this->formatExcuseStat($excuseStats['pending'] ?? []),
                'Rejected Excuses' => $this->formatExcuseStat($excuseStats['rejected'] ?? []),
                'Chargeable Deduction Hours' => $this->formatMinutes($totalChargeableDeductionMinutes),
                'Issue Days' => $totalIssueDays,
                'Vacation Days' => $totalVacationDays,
                'Vacation Days Left' => round($vacationDaysLeft, 2),
                'Base Salary' => $baseSalary !== null ? round($baseSalary, 2) : null,
                'Hourly Rate' => $hourlyRate !== null ? round($hourlyRate, 2) : null,
                'Worked Pay' => $workedPay !== null ? round($workedPay, 2) : null,
                'OT Rate' => $overtimeRate !== null ? round($overtimeRate, 2) : null,
                'OT Pay' => $otPay !== null ? round($otPay, 2) : null,
                'Gross Pay' => $grossPay !== 0.0 ? round($grossPay, 2) : null,
                'Deduction Amount' => $deductionAmount !== null ? round($deductionAmount, 2) : null,
                'Plan Deduction Amount' => $totalPlanMonetaryAmount !== 0.0 ? round($totalPlanMonetaryAmount, 2) : null,
                'Net Pay' => $netPay !== 0.0 ? round($netPay, 2) : null,
                'Notes' => $notes,
            ];

            $this->summaryRows->push($summaryRow);
            $this->summaryRowComparisons[] = [
                'employee' => $user->name,
                'worked_minutes' => $totalWorkedMinutes,
                'required_minutes' => $totalRequiredMinutes,
            ];

            $overallTotals['required_minutes'] += $totalRequiredMinutes;
            $overallTotals['worked_minutes'] += $totalWorkedMinutes;
            $overallTotals['recorded_ot_minutes'] += $totalRecordedOtMinutes;
            $overallTotals['attendance_ot_minutes'] += $totalAttendanceOtMinutes;
            $overallTotals['raw_deduction_minutes'] += $totalRawDeductionMinutes;
            $overallTotals['excuse_minutes'] += $totalExcuseMinutesApplied;
            $overallTotals['chargeable_deduction_minutes'] += $totalChargeableDeductionMinutes;
            $overallTotals['vacation_days'] += $totalVacationDays;
            $overallTotals['base_salary'] += $baseSalary !== null ? $baseSalary : 0.0;
            $overallTotals['worked_pay'] += $workedPay !== null ? $workedPay : 0.0;
            $overallTotals['ot_pay'] += $otPay !== null ? $otPay : 0.0;
            $overallTotals['gross_pay'] += $grossPay;
            $overallTotals['deduction_amount'] += $deductionAmount !== null ? $deductionAmount : 0.0;
            $overallTotals['plan_monetary_amount'] += $totalPlanMonetaryAmount;
            $overallTotals['net_pay'] += $netPay;
            $overallTotals['excuse_tokens_used'] += $excuseTokensUsed;
            $overallTotals['lateness_beyond_grace_minutes'] += $totalLatenessBeyondGrace;
            $overallTotals['issue_days'] = ($overallTotals['issue_days'] ?? 0) + $totalIssueDays;
            $overallTotals['worked_days'] += $totalWorkedDays;
            foreach ($this->excuseStatusOrder as $statusKey) {
                $statusStats = $excuseStats[$statusKey] ?? ['count' => 0, 'minutes' => 0];
                $overallTotals[$statusKey . '_excuse_count'] += $statusStats['count'] ?? 0;
                $overallTotals[$statusKey . '_excuse_minutes'] += $statusStats['minutes'] ?? 0;
            }
        }

        if ($this->summaryRows->isNotEmpty()) {
            $overallExcuseStats = $this->buildOverallExcuseStats($overallTotals);
            $overallExcuseSummary = $this->summarizeExcuseStatsForNotes($overallExcuseStats);
            $notes = sprintf(
                'Required %s, worked %s, shortfall beyond grace %s. Late beyond grace not recouped: %s. Excuse tokens used across all employees: %d. Chargeable deduction %s. Plan deduction amount %.2f. Issue days: %d. Excuses summary: %s.',
                $this->formatMinutes($overallTotals['required_minutes']),
                $this->formatMinutes($overallTotals['worked_minutes']),
                $this->formatMinutes($overallTotals['raw_deduction_minutes']),
                $this->formatMinutes($overallTotals['lateness_beyond_grace_minutes']),
                $overallTotals['excuse_tokens_used'],
                $this->formatMinutes($overallTotals['chargeable_deduction_minutes']),
                round($overallTotals['plan_monetary_amount'], 2),
                $overallTotals['issue_days'] ?? 0,
                $overallExcuseSummary
            );

            $summaryRow = [
                'Employee' => 'TOTAL',
                'Code' => '',
                'Department' => '',
                'Total Days Worked' => $overallTotals['worked_days'],
                'Total Worked Hours' => $this->formatMinutes($overallTotals['worked_minutes']),
                'Total Approved OT Hours' => $this->formatMinutes($overallTotals['recorded_ot_minutes']),
                'Total Attendance OT Hours' => $this->formatMinutes($overallTotals['attendance_ot_minutes']),
                'Raw Deduction Hours' => $this->formatMinutes($overallTotals['raw_deduction_minutes']),
                'Excuse Hours Used' => $this->formatMinutes($overallTotals['excuse_minutes']),
                'Approved Excuses' => $this->formatExcuseStat($overallExcuseStats['approved']),
                'Pending Excuses' => $this->formatExcuseStat($overallExcuseStats['pending']),
                'Rejected Excuses' => $this->formatExcuseStat($overallExcuseStats['rejected']),
                'Chargeable Deduction Hours' => $this->formatMinutes($overallTotals['chargeable_deduction_minutes']),
                'Issue Days' => $overallTotals['issue_days'] ?? 0,
                'Vacation Days' => $overallTotals['vacation_days'],
                'Vacation Days Left' => round($overallTotals['vacation_days_left'], 2),
                'Base Salary' => $overallTotals['base_salary'] !== 0.0 ? round($overallTotals['base_salary'], 2) : null,
                'Hourly Rate' => null,
                'Worked Pay' => $overallTotals['worked_pay'] !== 0.0 ? round($overallTotals['worked_pay'], 2) : null,
                'OT Rate' => null,
                'OT Pay' => $overallTotals['ot_pay'] !== 0.0 ? round($overallTotals['ot_pay'], 2) : null,
                'Gross Pay' => $overallTotals['gross_pay'] !== 0.0 ? round($overallTotals['gross_pay'], 2) : null,
                'Deduction Amount' => $overallTotals['deduction_amount'] !== 0.0 ? round($overallTotals['deduction_amount'], 2) : null,
                'Plan Deduction Amount' => $overallTotals['plan_monetary_amount'] !== 0.0 ? round($overallTotals['plan_monetary_amount'], 2) : null,
                'Net Pay' => $overallTotals['net_pay'] !== 0.0 ? round($overallTotals['net_pay'], 2) : null,
                'Notes' => $notes,
            ];

            $this->summaryRows->push($summaryRow);
            $this->summaryRowComparisons[] = [
                'employee' => 'TOTAL',
                'worked_minutes' => $overallTotals['worked_minutes'],
                'required_minutes' => $overallTotals['required_minutes'],
            ];
        }
    }

    protected function normalizeUsers($users): Collection
    {
        if ($users instanceof User) {
            return collect([$users]);
        }

        if ($users instanceof Collection || $users instanceof \Illuminate\Database\Eloquent\Collection) {
            return collect($users);
        }

        return collect(is_array($users) ? $users : [$users]);
    }

    protected function buildOverallExcuseStats(array $overallTotals): array
    {
        $stats = $this->initializeExcuseStats();

        foreach ($this->excuseStatusOrder as $status) {
            $stats[$status]['count'] = $overallTotals[$status . '_excuse_count'] ?? 0;
            $stats[$status]['minutes'] = $overallTotals[$status . '_excuse_minutes'] ?? 0;
        }

        return $stats;
    }

    protected function collectExcuseStats(User $user, Carbon $startDate, Carbon $endDate, string $timezone, ?Collection $preloadedExcuses = null): array
    {
        $stats = $this->initializeExcuseStats();

        $localStart = $startDate->copy()->setTimezone($timezone)->startOfDay();
        $localEnd = $endDate->copy()->setTimezone($timezone)->endOfDay();

        $localStartDate = $localStart->toDateString();
        $localEndDate = $localEnd->toDateString();

        $excuses = $preloadedExcuses !== null
            ? $preloadedExcuses->filter(function ($excuse) use ($localStartDate, $localEndDate) {
                $d = Carbon::parse($excuse->date)->toDateString();

                return $d >= $localStartDate && $d <= $localEndDate;
            })
            : $user->excuses()
                ->whereBetween('date', [$localStartDate, $localEndDate])
                ->get();

        foreach ($excuses as $excuse) {
            $status = $excuse->status ?? 'pending';

            if ($status instanceof \UnitEnum) {
                $status = method_exists($status, 'value') ? $status->value : $status->name;
            }

            $statusKey = is_string($status) ? strtolower($status) : 'pending';
            if (!in_array($statusKey, $this->excuseStatusOrder, true)) {
                $statusKey = 'pending';
            }
            if (!isset($stats[$statusKey])) {
                $stats[$statusKey] = ['count' => 0, 'minutes' => 0];
            }

            $from = $excuse->from ? Carbon::parse($excuse->from) : null;
            $to = $excuse->to ? Carbon::parse($excuse->to) : null;
            $minutes = 0;

            if ($from && $to) {
                $diff = $from->diffInMinutes($to, false);
                $minutes = $diff > 0 ? $diff : 0;
            }

            $stats[$statusKey]['count']++;
            $stats[$statusKey]['minutes'] += $minutes;
        }

        return $stats;
    }

    protected function formatExcuseStat(array $stat): ?string
    {
        $count = (int) ($stat['count'] ?? 0);
        $minutes = (int) ($stat['minutes'] ?? 0);

        if ($count === 0 && $minutes === 0) {
            return null;
        }

        return sprintf('%d (%s)', $count, $this->formatMinutes($minutes));
    }

    protected function summarizeExcuseStatsForNotes(array $stats): string
    {
        $parts = [];

        foreach ($this->excuseStatusOrder as $status) {
            $count = (int) ($stats[$status]['count'] ?? 0);
            $minutes = (int) ($stats[$status]['minutes'] ?? 0);

            if ($count === 0 && $minutes === 0) {
                continue;
            }

            $parts[] = sprintf('%s %d (%s)', ucfirst($status), $count, $this->formatMinutes($minutes));
        }

        return $parts ? implode(', ', $parts) : 'No excuses recorded';
    }

    protected function initializeExcuseStats(): array
    {
        $stats = [];

        foreach ($this->excuseStatusOrder as $status) {
            $stats[$status] = ['count' => 0, 'minutes' => 0];
        }

        return $stats;
    }

    protected function resolveEffectiveSchedule(
        User $user,
        ?ClockInOut $baselineClock,
        Carbon $localDate,
        int $timezoneOffset,
        ?string $scheduledStartTime,
        int $defaultRequiredMinutes,
        bool $isFlexibleSchedule
    ): array {
        $makeDateTime = static function (Carbon $date, ?string $time, int $offset): ?Carbon {
            if ($time === null) {
                return null;
            }

            $time = trim((string) $time);
            if ($time === '') {
                return null;
            }

            $dateString = $date->toDateString() . ' ' . $time;

            try {
                // Parse as UTC then subtract offset to get the actual UTC time of this local schedule
                return Carbon::parse($dateString, 'UTC')->subHours($offset);
            } catch (\Throwable $throwable) {
                return null;
            }
        };

        $dateForCalculation = $localDate->copy();
        $defaultStartString = $scheduledStartTime ?: '08:00:00';
        $defaultStart = $makeDateTime($dateForCalculation, $defaultStartString, $timezoneOffset)
            ?? Carbon::parse($dateForCalculation->toDateString() . ' 08:00:00', 'UTC')->subHours($timezoneOffset);

        $userDetail = optional($user->user_detail);
        $defaultEndString = $userDetail->end_time ?? null;
        $defaultEnd = $defaultEndString
            ? $makeDateTime($dateForCalculation, $defaultEndString, $timezoneOffset)
            : null;

        if (!$defaultEnd) {
            $minutes = $defaultRequiredMinutes > 0 ? $defaultRequiredMinutes : 480;
            $defaultEnd = $defaultStart->copy()->addMinutes($minutes);
        }

        $defaultMinutes = $defaultEnd->diffInMinutes($defaultStart);
        if ($defaultMinutes <= 0) {
            $defaultMinutes = $defaultRequiredMinutes > 0 ? $defaultRequiredMinutes : 480;
            $defaultEnd = $defaultStart->copy()->addMinutes($defaultMinutes);
        }

        $start = $defaultStart->copy();
        $end = $defaultEnd->copy();
        $source = 'default';
        $startAdjusted = false;
        $endAdjusted = false;

        if ($baselineClock instanceof ClockInOut) {
            $baselineClock->loadMissing('location');

            $locationType = strtolower((string) $baselineClock->location_type);
            if ($locationType === 'site') {
                $location = $baselineClock->location;
                $locationStart = $location ? $makeDateTime($dateForCalculation, $location->start_time ?? null, $timezoneOffset) : null;
                $locationEnd = $location ? $makeDateTime($dateForCalculation, $location->end_time ?? null, $timezoneOffset) : null;

                if ($locationStart) {
                    $start = $locationStart;
                    $startAdjusted = true;
                }

                if ($locationEnd) {
                    $end = $locationEnd;
                    $endAdjusted = true;
                }

                if ($locationStart || $locationEnd) {
                    $source = 'location_site';
                }
            } elseif ($locationType === 'home') {
                $homeStart = $makeDateTime($dateForCalculation, $userDetail->start_time ?? null, $timezoneOffset);
                $homeEnd = $makeDateTime($dateForCalculation, $userDetail->end_time ?? null, $timezoneOffset);

                if ($homeStart) {
                    $start = $homeStart;
                    $startAdjusted = true;
                }

                if ($homeEnd) {
                    $end = $homeEnd;
                    $endAdjusted = true;
                }

                if ($homeStart || $homeEnd) {
                    $source = 'home_detail';
                }
            }
        }

        if ($source === 'default' && $isFlexibleSchedule) {
            $flexibleStartTime = optional($user->subDepartment)->flexible_start_time
                ?? optional($user->department)->flexible_start_time
                ?? null;

            $flexibleStart = $makeDateTime($dateForCalculation, $flexibleStartTime, $timezoneOffset);
            if ($flexibleStart) {
                $start = $flexibleStart;
                $source = 'flexible';
                $startAdjusted = true;
            }
        }

        if ($startAdjusted && !$endAdjusted) {
            $end = $start->copy()->addMinutes($defaultMinutes);
            $endAdjusted = true;
        }

        if (!$end) {
            $end = $start->copy()->addMinutes($defaultMinutes);
        }

        if ($end->lessThanOrEqualTo($start)) {
            $end = $start->copy()->addMinutes($defaultMinutes);
        }

        $minutes = $end->diffInMinutes($start);
        if ($minutes <= 0) {
            $minutes = $defaultMinutes > 0 ? $defaultMinutes : $defaultRequiredMinutes;
            $minutes = max(0, (int) $minutes);
            $end = $start->copy()->addMinutes($minutes);
        }

        return [
            'start' => $start,
            'end' => $end,
            'minutes' => (int) max(0, $minutes),
            'source' => $source,
        ];
    }

    protected function computeAttendanceOvertimeMinutes(int $dailyWorkedMinutes, ?string $date = null): int
    {
        if ($date) {
            $d = Carbon::parse($date);
            if ($d->isFriday() || $d->isSaturday()) {
                return $dailyWorkedMinutes;
            }
        }

        if ($dailyWorkedMinutes < 540) {
            return 0;
        }

        $extraAfterNine = $dailyWorkedMinutes - 540;


        return 60 + $extraAfterNine;
    }

    protected function timeToMinutes(?string $time): int
    {
        if (!$time) {
            return 0;
        }

        $parts = explode(':', $time);
        if (count($parts) < 2) {
            return 0;
        }

        $h = (int) ($parts[0] ?? 0);
        $m = (int) ($parts[1] ?? 0);

        return $h * 60 + $m;
    }

    protected function formatMinutes(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '';
        $minutes = abs($minutes);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        return sprintf('%s%02d:%02d', $sign, $hours, $mins);
    }
}
