<?php

declare(strict_types=1);

namespace App\Reports\Queries\General;

use App\Enums\CommunityActivity\Campaign;
use App\Models\CommunityActivity;
use App\Models\Report;
use App\Reports\Queries\ReportQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Sum activități comunitare Campanii sănătate and tip=Anunțare pentru screening populațional.
 */
class G25 extends ReportQuery
{
    public static function query(): Builder
    {
        return CommunityActivity::query()
            ->whereCampaign(Campaign::SCREENING)
            ->leftJoin('users', 'community_activities.nurse_id', '=', 'users.id');
    }

    public static function aggregateByColumn(): string
    {
        return 'community_activities.id';
    }

    public static function dateColumn(string $type): string
    {
        return 'community_activities.created_at';
    }

    public static function includeLatestBeforeRange(): bool
    {
        return false;
    }

    public static function selectColumns(): array
    {
        return collect(static::columns())
            ->keys()
            ->map(fn (string $key) => match ($key) {
                'id' => 'community_activities.id',
                default => $key,
            })
            ->all();
    }

    public static function columns(): array
    {
        return [
            'id' => __('field.id'),
            'subtype' => __('field.type'),
            'name' => __('field.activity'),
            'date' => __('field.date'),
            'outside_working_hours' => __('field.outside_working_hours'),
            'location' => __('field.location'),
            'organizer' => __('field.organizer'),
            'participants' => __('field.participants'),
            'roma_participants' => __('field.roma_participants'),
        ];
    }

    public static function segmentColumns(Report $report): array
    {
        return [
            'nurse_id' => 'community_activities.nurse_id',
            'mediator_id' => 'community_activities.mediator_id',
            'county_id' => static::segmentByCounty($report, 'community_activities'),
        ];
    }

    /**
     * There's currently no community activity dedicated page.
     */
    public static function recordActionUrl(Model $record): ?string
    {
        return null;
    }
}
