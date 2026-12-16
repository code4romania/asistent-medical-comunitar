<?php

declare(strict_types=1);

namespace App\Reports\Queries;

use App\Models\Intervention;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Credits interventions to their author rather than to the beneficiary's current nurse.
 */
abstract class InterventionReportQuery extends ReportQuery
{
    public static function query(): Builder
    {
        return Intervention::query()
            ->withoutEagerLoads()
            ->leftJoin('beneficiaries', 'interventions.beneficiary_id', '=', 'beneficiaries.id');
    }

    public static function segmentColumns(Report $report): array
    {
        return [
            'nurse_id' => 'interventions.user_id',
            'mediator_id' => 'interventions.user_id',
            'county_id' => static::segmentByCounty($report, 'interventions', 'user_id', 'user_id'),
        ];
    }

    public static function selectColumns(): array
    {
        return [
            'interventions.id',
            'interventions.created_at',
        ];
    }

    public static function dateColumn(string $type): string
    {
        return 'interventionable_individual_services.date';
    }

    public static function aggregateByColumn(): string
    {
        return 'interventions.id';
    }

    public static function includeLatestBeforeRange(): bool
    {
        return false;
    }

    public static function forUser(Builder $query, User $user): Builder
    {
        return $query
            ->withoutGlobalScope('forCurrentUser')
            ->when(
                $user->isNurseOrMediator(),
                fn (Builder $query): Builder => $query
                    ->where('interventions.user_id', $user->id)
            )
            ->when(
                $user->isCoordinator(),
                fn (Builder $query): Builder => $query->whereRelation(
                    'author',
                    'activity_county_id',
                    $user->county_id
                )
            );
    }
}
