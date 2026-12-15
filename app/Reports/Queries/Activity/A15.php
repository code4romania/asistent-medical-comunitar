<?php

declare(strict_types=1);

namespace App\Reports\Queries\Activity;

use App\Models\CommunityActivity;
use App\Models\Report;
use Illuminate\Database\Eloquent\Builder;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

/**
 * Total activități comunitare realizate în perioada de referință.
 */
class A15 extends ActivityQuery
{
    public static function query(): Builder
    {
        return CommunityActivity::query()
            ->leftJoin('users', 'users.id', '=', new Coalesce([
                'community_activities.nurse_id',
                'community_activities.mediator_id',
            ]));
    }

    public static function segmentColumns(Report $report): array
    {
        return [
            'nurse_id' => 'community_activities.nurse_id',
            'mediator_id' => 'community_activities.mediator_id',
            'county_id' => static::segmentByCounty($report, 'community_activities'),
        ];
    }

    public static function dateColumn(string $type): string
    {
        return 'date';
    }

    public static function aggregateByColumn(): string
    {
        return 'community_activities.id';
    }

    public static function includeLatestBeforeRange(): bool
    {
        return false;
    }
}
