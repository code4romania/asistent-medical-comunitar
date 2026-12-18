<?php

declare(strict_types=1);

namespace App\Jobs\GenerateReport\Standard;

use App\Contracts\Enums\HasQuery;
use App\Enums\Report\Standard\Category;
use App\Enums\Report\Status;
use App\Enums\Report\Type;
use App\Enums\User\Role;
use App\Models\Report;
use App\Reports\Queries\ReportQuery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Throwable;

abstract class GenerateStandardReportJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Delete the job when models are missing.
     *
     * @var bool
     */
    public bool $deleteWhenMissingModels = true;

    public Report $report;

    public static function dispatchFor(Role $role, Report $report, array $data): PendingDispatch
    {
        $job = match ($role) {
            Role::NURSE => match ($report->type) {
                Type::LIST => Nurse\GenerateListReportJob::class,
                Type::STATISTIC => Nurse\GenerateStatisticReportJob::class,
            },
            Role::MEDIATOR => match ($report->type) {
                Type::LIST => Mediator\GenerateListReportJob::class,
                Type::STATISTIC => Mediator\GenerateStatisticReportJob::class,
            },
            Role::COORDINATOR => Coordinator\GenerateStatisticReportJob::class,
            Role::ADMIN => Admin\GenerateStatisticReportJob::class,
        };

        return $job::dispatch($report, $data);
    }

    public function uniqueId(): string
    {
        return "generate-report:{$this->report->id}";
    }

    /**
     * Create a new job instance.
     */
    public function __construct(Report $report, array $data)
    {
        $this->report = $report;

        $this->onQueue(config('queue.reports_queue_name'));
    }

    abstract public function generate(): void;

    public function handle(): void
    {
        $this->generate();

        $this->report->status = Status::FINISHED;

        $this->report->save();
    }

    public function failed(?Throwable $exception): void
    {
        $this->report->status = Status::FAILED;

        $this->report->save();
    }

    protected function addToTotal(int|float &$total, mixed $value): void
    {
        if (\is_string($value)) {
            $value = Number::parseFloat($value);
        }

        $total += $value;
    }

    /**
     * Aggregate an indicator for the given segments only, keyed by segment id.
     * Runs one query for each distinct column the segments are grouped by.
     */
    protected function aggregateSegments(string $reportQuery, Collection $segments, callable $groupedAggregateColumn): Collection
    {
        return $segments
            ->groupBy(fn (Model $segment): string => $groupedAggregateColumn($segment, $reportQuery))
            ->reduce(
                fn (Collection $results, Collection $segments, string $column): Collection => $results->union(
                    $reportQuery::groupedAggregate($this->report, $column)
                        ->only($segments->pluck('id')->all())
                ),
                collect()
            );
    }

    /**
     * Aggregate an indicator for the given segments, along with the sum across them. A row credited
     * to several segments, such as a beneficiary shared by a nurse and a mediator, counts towards
     * each of them, but only once towards the sum.
     */
    protected function aggregateSegmentsWithSum(string $reportQuery, Collection $segments, callable $groupedAggregateColumn): array
    {
        $sum = 0;

        $segmentIds = $segments
            ->groupBy(fn (Model $segment): string => $groupedAggregateColumn($segment, $reportQuery))
            ->map(fn (Collection $segments): Collection => $segments->pluck('id'));

        if ($segmentIds->count() < 2 || ! $reportQuery::isAdditive()) {
            $results = $this->aggregateSegments($reportQuery, $segments, $groupedAggregateColumn);

            foreach ($results as $value) {
                $this->addToTotal($sum, $value);
            }

            return [$results, $sum];
        }

        $results = [];

        foreach ($reportQuery::jointAggregate($this->report, $segmentIds->keys()->all()) as $row) {
            $creditedIds = $segmentIds
                ->filter(fn (Collection $ids, string $column): bool => $ids->contains($row->{$column}))
                ->map(fn (Collection $ids, string $column): int => $row->{$column});

            if ($creditedIds->isEmpty()) {
                continue;
            }

            foreach ($creditedIds as $id) {
                $results[$id] ??= 0;

                $this->addToTotal($results[$id], $row->aggregate);
            }

            $this->addToTotal($sum, $row->aggregate);
        }

        return [collect($results), $sum];
    }

    protected function generateDataset(Collection $segments, callable $segmentColumns, string $segmentName, callable $groupedAggregateColumn): void
    {
        $includeTotals = $segments->count() > 1;

        if ($this->report->category->is(Category::SERVICES_HEALTH)) {
            $this->report->data = $this->report->getIndicators()
                ->mapWithKeys(function (HasQuery $indicator) use ($segments, $segmentColumns, $includeTotals, $groupedAggregateColumn): array {
                    /** @var class-string<ReportQuery> $reportQuery */
                    $reportQuery = $indicator->class();

                    $results = $this->aggregateSegments($reportQuery, $segments, $groupedAggregateColumn);

                    $columns = $this->report->category->getColumns(Type::STATISTIC, $this->report->user->role);

                    $defaults = collect($columns)
                        ->mapWithKeys(fn (array $col): array => [$col['name'] => 0])
                        ->toArray();

                    $data = $segments->mapWithKeys(function (Model $segment) use ($results, $segmentColumns, $defaults): array {
                        $label = data_get($segmentColumns($segment), 'label');

                        return [$label => $results->get($segment->id, $defaults)];
                    });

                    if ($includeTotals) {
                        $totals = $defaults;

                        foreach ($results as $row) {
                            foreach ($row as $key => $value) {
                                $this->addToTotal($totals[$key], $value);
                            }
                        }

                        $data->put(__('report.column.total'), $totals);
                    }

                    return [
                        $indicator->value => [
                            'title' => $indicator->getLabel(),
                            'sheetName' => $indicator->getSheetName(),
                            'columns' => $columns,
                            'data' => $data->toArray(),
                        ],
                    ];
                });

            return;
        }

        $this->report->data = [
            [
                'title' => $this->report->category->getLabel(),

                'columns' => $segments
                    ->map($segmentColumns)
                    ->when($includeTotals, fn (Collection $columns) => $columns->push([
                        'name' => 'total',
                        'label' => __('report.column.total'),
                    ]))
                    ->values(),

                'data' => $this->report->getIndicators()
                    ->mapWithKeys(function (HasQuery $indicator) use ($segments, $includeTotals, $segmentName, $groupedAggregateColumn): array {
                        /** @var class-string<ReportQuery> $reportQuery */
                        $reportQuery = $indicator->class();

                        [$results, $sum] = $this->aggregateSegmentsWithSum($reportQuery, $segments, $groupedAggregateColumn);

                        return [
                            $indicator->getLabel() => $segments
                                ->mapWithKeys(fn (Model $segment): array => [
                                    "{$segmentName}-{$segment->id}" => $results->get($segment->id, 0),
                                ])
                                ->when($includeTotals, fn (Collection $values) => $values->put(
                                    'total',
                                    $reportQuery::computeTotal(
                                        $sum,
                                        $segments->count()
                                    )
                                )),
                        ];
                    }),
            ],
        ];
    }
}
