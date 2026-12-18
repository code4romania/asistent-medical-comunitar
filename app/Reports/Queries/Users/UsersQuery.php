<?php

declare(strict_types=1);

namespace App\Reports\Queries\Users;

use App\Enums\User\Role;
use App\Models\Report;
use App\Reports\Queries\ReportQuery;
use Illuminate\Contracts\Database\Query\Expression;
use Tpetry\QueryExpressions\Language\CaseGroup;
use Tpetry\QueryExpressions\Language\CaseRule;
use Tpetry\QueryExpressions\Operator\Comparison\Equal;
use Tpetry\QueryExpressions\Value\Value;

abstract class UsersQuery extends ReportQuery
{
    public static function dateColumn(string $type): string
    {
        return 'created_at';
    }

    public static function aggregateByColumn(): string
    {
        return 'nurse_id';
    }

    public static function includeLatestBeforeRange(): bool
    {
        return false;
    }

    public static function selectColumns(): array
    {
        return [
            'users.id',
            'activity_county_id',
        ];
    }

    public static function segmentColumns(Report $report): array
    {
        return [
            'nurse_id' => 'users.id',
            'mediator_id' => 'users.id',
            'county_id' => static::segmentUsersByCounty($report),
        ];
    }

    /**
     * The users table can't use segmentByCounty(): its correlated subquery also reads from `users`,
     * so `users.id = users.id` would match the subquery's own rows. Filter on the row's role instead.
     */
    protected static function segmentUsersByCounty(Report $report): Expression
    {
        return new CaseGroup(
            collect([
                Role::NURSE->value => $report->segmentForNurses(),
                Role::MEDIATOR->value => $report->segmentForMediators(),
            ])
                ->filter()
                ->keys()
                ->map(fn (string $role): CaseRule => new CaseRule(
                    'users.activity_county_id',
                    new Equal('users.role', new Value($role)),
                ))
                ->values()
                ->all()
        );
    }
}
