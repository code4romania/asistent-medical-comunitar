<?php

declare(strict_types=1);

namespace App\Jobs\GenerateReport\Standard\Mediator;

use App\Contracts\Enums\HasQuery;
use App\Jobs\GenerateReport\Standard\GenerateStandardReportJob;
use App\Reports\Queries\ReportQuery;
use BackedEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class GenerateListReportJob extends GenerateStandardReportJob
{
    public function generate(): void
    {
        $this->report->data = $this->report->getIndicators()
            ->mapWithKeys(function (HasQuery $indicator): array {
                /** @var class-string<ReportQuery> $reportQuery */
                $reportQuery = $indicator->class();

                $columns = collect($reportQuery::columns());

                return [
                    $indicator->value => [
                        'title' => $indicator->getLabel(),

                        'sheetName' => $indicator->getSheetName(),

                        'columns' => $columns
                            ->map(fn (string $label, string $name) => [
                                'name' => $name,
                                'label' => $label,
                            ])
                            ->values(),

                        'data' => $reportQuery::build($this->report)
                            ->get()
                            ->map(
                                fn (Model $record) => $columns
                                    ->map(fn (string $label, string $name) => $this->normalizeValue($name, $record))
                                    ->put('actions', $reportQuery::getRecordActions($record))
                            ),
                    ],
                ];
            })
            ->values();
    }

    protected function normalizeValue(string $name, Model $record): mixed
    {
        $value = $record->{$name};

        if ($name === 'date_of_birth') {
            $value = $record->age;
        }

        if ($value instanceof BackedEnum) {
            $value = $value->getLabel();
        }

        if ($value instanceof Carbon) {
            $value = $value->toFormattedDate();
        }

        if (\is_bool($value)) {
            $value = match ($value) {
                true => __('filament-forms::components.select.boolean.true'),
                false => __('filament-forms::components.select.boolean.false'),
            };
        }

        return $value;
    }
}
