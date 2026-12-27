<?php

namespace Modules\Clocks\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Modules\Clocks\Exports\Sheets\UserClocksAggregatedSheet;
use Modules\Clocks\Exports\Sheets\UserClocksDetailedSheet;
use Modules\Clocks\Exports\Sheets\UserClocksSummarySheet;
use Modules\Clocks\Exports\Sheets\HrAttendanceSheet;
use Modules\Clocks\Exports\UserClocksExport;
use Modules\Users\Models\User;

class UsersClocksMultiSheetExport implements WithMultipleSheets
{
    use Exportable;

    protected Collection $users;
    protected $startDate;
    protected $endDate;
    protected ?bool $includePerUserSheets;

    public const MAX_USERS_FOR_INDIVIDUAL_SHEETS = 15;

    public function __construct($users, $startDate = null, $endDate = null, ?bool $includePerUserSheets = null)
    {
        if ($users instanceof User) {
            $this->users = collect([$users]);
        } elseif ($users instanceof Collection || $users instanceof \Illuminate\Database\Eloquent\Collection) {
            $this->users = collect($users);
        } else {
            $this->users = collect(is_array($users) ? $users : [$users]);
        }

        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->includePerUserSheets = $includePerUserSheets;
    }

    public function sheets(): array
    {
        $sheets = [];

        $validUsers = $this->users->filter(fn ($user) => $user instanceof User)->values();
        $shouldIncludePerUserSheets = $this->includePerUserSheets ?? ($validUsers->count() <= self::MAX_USERS_FOR_INDIVIDUAL_SHEETS);

        $sheetTitles = [];
        if ($shouldIncludePerUserSheets) {
            foreach ($validUsers as $user) {
                $title = trim(sprintf('%s - %s', $user->code ?? '', $user->name));
                $sheetTitles[$user->name] = $title !== '' ? $title : 'Details';
            }
        }

        $summaryExport = new UserClocksExport($validUsers, $this->startDate, $this->endDate);
        $sheets[] = new UserClocksSummarySheet(
            $summaryExport->getSummaryRows(),
            $sheetTitles,
            $summaryExport->getSummaryComparisons()
        );
        $sheets[] = new UserClocksAggregatedSheet($summaryExport->getAggregatedRows());

        $sheets[] = new HrAttendanceSheet(
            $summaryExport->getDetailedRows(),
            $summaryExport->getRowStyles(),
            "Attendance"
        );

        if ($shouldIncludePerUserSheets) {
            foreach ($validUsers as $user) {
                $title = $sheetTitles[$user->name] ?? trim(sprintf('%s - %s', $user->code ?? '', $user->name));
                $title = $title !== '' ? $title : 'Details';

                $sheets[] = new UserClocksDetailedSheet(
                    $summaryExport->getUserDetailedRows($user->id),
                    $summaryExport->getUserRowStyles($user->id),
                    $title
                );
            }
        }

        return $sheets;
    }
}
