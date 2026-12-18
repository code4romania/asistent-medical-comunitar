<?php

declare(strict_types=1);

namespace App\Reports\Queries\CommunityActivity;

use App\Enums\AggregateFunction;
use App\Models\CommunityActivity;
use App\Models\Report;
use App\Reports\Queries\ReportQuery;
use Illuminate\Database\Eloquent\Builder;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

/**
 * Total activități de tip Campanie națională.
 */
abstract class CommunityActivityQuery extends ReportQuery
{
    public static function query(): Builder
    {
        return CommunityActivity::query()
            ->leftJoin('users', 'users.id', '=', new Coalesce([
                'community_activities.nurse_id',
                'community_activities.mediator_id',
            ]));
    }

    public static function selectColumns(): array
    {
        return [
            'community_activities.id',
        ];
    }

    public static function aggregateByColumn(): string
    {
        return 'community_activities.id';
    }

    public static function dateColumn(string $type): string
    {
        return 'community_activities.date';
    }

    public static function includeLatestBeforeRange(): bool
    {
        return false;
    }

    public static function tapQuery(Builder $query): Builder
    {
        if (static::aggregateFunction()->is(AggregateFunction::SUM)) {
            $query->addSelect('community_activities.' . static::aggregateByColumn());
        }

        return $query;
    }

    public static function segmentColumns(Report $report): array
    {
        return [
            'nurse_id' => 'community_activities.nurse_id',
            'mediator_id' => 'community_activities.mediator_id',
            'county_id' => static::segmentByCounty($report, 'community_activities'),
        ];
    }
}
