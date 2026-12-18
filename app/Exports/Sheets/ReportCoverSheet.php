<?php

declare(strict_types=1);

namespace App\Exports\Sheets;

use App\Models\Report;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ReportCoverSheet implements FromCollection, ShouldAutoSize, WithTitle, WithStyles
{
    public Report $report;

    public function __construct(Report $report)
    {
        $this->report = $report;
    }

    public function title(): string
    {
        return 'Raport';
    }

    public function collection(): Collection
    {
        $columns = collect([
            [
                __('report.column.category'),
                $this->report->category->getLabel(),
            ],
            [
                __('report.column.type'),
                $this->report->type->getLabel(),
            ],
        ]);

        if ($this->report->user->isAdmin()) {
            $columns->push([
                __('report.column.roles'),
                collect($this->report->roles)
                    ->map->getLabel()
                    ->join(', '),
            ]);
        }

        $columns->push([
            __('report.column.period'),
            $this->report->period,
        ]);

        $columns->push([
            __('report.column.created_at'),
            $this->report->created_at->toFormattedDateTime(),
        ]);

        return $columns;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            'A' => [
                'font' => [
                    'bold' => true,
                ],
            ],
        ];
    }
}
