<?php

namespace Modules\Clocks\Exports\Sheets;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class UserClocksAggregatedSheet implements FromCollection, WithHeadings, WithTitle, WithColumnFormatting, WithColumnWidths
{
    protected Collection $rows;

    public function __construct(Collection $rows)
    {
        $this->rows = $rows;
    }

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Date',
            'Name',
            'Clock In',
            'Clock Out',
            'Code',
            'Department',
            'Hiring Date',
            'Work Type',
            'Transportation Status',
            'Total Hours in That Day',
            'Total Over time in That Day',
            'is_mission',
            'OT Direct Approved By',
            'OT Head Approved By',
            'Plan Deduction in That Day',
            'Deduction Details',
            'Deduction Days',
            'Excuse Deducted in That Day',
            'Excuse Remaining (Policy 4h)',
            'Total Excuses in That Day',
            'Is this date has vacation',
            'Vacation Direct Approved By',
            'Vacation Head Approved By',
            'Location In',
            'Location Out',
            'Attendance Over time in That Day',
            'School Visits',
            'Plan Monetary Amount',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'AB' => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 26, 'B' => 24, 'C' => 16, 'D' => 16, 'E' => 14, 'F' => 22,
            'G' => 16, 'H' => 14, 'I' => 20, 'J' => 18, 'K' => 18, 'L' => 12,
            'M' => 20, 'N' => 20, 'O' => 18, 'P' => 30, 'Q' => 16, 'R' => 18,
            'S' => 20, 'T' => 18, 'U' => 24, 'V' => 20, 'W' => 20, 'X' => 24,
            'Y' => 24, 'Z' => 20, 'AA' => 14, 'AB' => 18,
        ];
    }

    public function title(): string
    {
        return 'Aggregated Details';
    }
}
