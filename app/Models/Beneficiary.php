<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\BelongsToNurseOrMediator;
use App\Concerns\HasBeneficiaryStatus;
use App\Concerns\HasInterventions;
use App\Concerns\HasLocation;
use App\Enums\Beneficiary\Ethnicity;
use App\Enums\Beneficiary\IDType;
use App\Enums\Beneficiary\ReasonRemoved;
use App\Enums\Beneficiary\Type;
use App\Enums\Beneficiary\WorkStatus;
use App\Enums\Gender;
use App\Models\Intervention\OcasionalIntervention;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Znck\Eloquent\Relations\BelongsToThrough;
use Znck\Eloquent\Traits\BelongsToThrough as BelongsToThroughTrait;

class Beneficiary extends Model
{
    use BelongsToNurseOrMediator;
    use BelongsToThroughTrait;
    use HasBeneficiaryStatus;
    use HasFactory;
    use HasInterventions;
    use HasLocation;
    use LogsActivity;

    protected $fillable = [
        'type',
        'integrated',

        'first_name',
        'last_name',
        'prior_name',

        'cnp',
        'id_type',
        'id_serial',
        'id_number',

        'gender',
        'date_of_birth',

        'ethnicity',
        'work_status',

        'address',
        'phone',
        'notes',
        'reason_removed',
        'reason_removed_notes',

        'family_id',

        'does_not_have_cnp',
        'does_not_provide_cnp',
        'has_non_standard_cnp',
    ];

    protected $casts = [
        'type' => Type::class,
        'id_type' => IDType::class,
        'gender' => Gender::class,
        'ethnicity' => Ethnicity::class,
        'work_status' => WorkStatus::class,
        'reason_removed' => ReasonRemoved::class,
        'integrated' => 'boolean',
        'date_of_birth' => 'date',
        'does_not_have_cnp' => 'boolean',
        'does_not_provide_cnp' => 'boolean',
        'has_non_standard_cnp' => 'boolean',
        'last_service_added_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->dontSubmitEmptyLogs()
            ->logFillable()
            ->logOnlyDirty();
    }

    public function tapActivity(Activity $activity, string $eventName)
    {
        /** @var Beneficiary */
        $beneficiary = $activity->subject;

        $activity->beneficiary()->associate($beneficiary);
    }

    public function relatedActivities(): HasMany
    {
        return $this->hasMany(Activity::class, 'beneficiary_id');
    }

    public function ocasionalInterventions(): HasMany
    {
        return $this->hasMany(OcasionalIntervention::class);
    }

    public function catagraphy(): HasOne
    {
        return $this->hasOne(Catagraphy::class)
            ->withDefault(function (Catagraphy $catagraphy, self $beneficiary) {
                $catagraphy->fill([
                    'evaluation_date' => today(),
                ]);

                $catagraphy->nurse()->associate(auth()->user());
            });
    }

    public function hasCatagraphy(): bool
    {
        return $this->catagraphy->created_at !== null;
    }

    public function scopeOnlyRegular(Builder $query): Builder
    {
        return $query->where('type', Type::REGULAR);
    }

    public function scopeOnlyOcasional(Builder $query): Builder
    {
        return $query->where('type', Type::OCASIONAL);
    }

    public function scopeWithLastServiceAddedAt(Builder $query): Builder
    {
        $services = Intervention::query()
            ->select('interventions.created_at')
            ->whereColumn('interventions.beneficiary_id', 'beneficiaries.id')
            ->onlyIndividualServices()
            ->unionAll(
                OcasionalIntervention::query()
                    ->select('ocasional_interventions.created_at')
                    ->whereColumn('ocasional_interventions.beneficiary_id', 'beneficiaries.id')
            );

        return $query->addSelect([
            'last_service_added_at' => DB::query()
                ->fromSub($services, 'services')
                ->selectRaw('max(created_at)'),
        ]);
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }

    public function getLastNameWithPriorAttribute(): ?string
    {
        if (! $this->prior_name) {
            return $this->last_name;
        }

        return "{$this->last_name} ({$this->prior_name})";
    }

    public function getFullAddressAttribute(): string
    {
        return collect([
            $this->address,
            $this->city?->name,
            $this->county?->name,
        ])
            ->filter()
            ->implode(', ');
    }

    public function getHasUnknownIdentityAttribute(): bool
    {
        return collect([
            $this->first_name,
            $this->last_name,
            $this->gender,
            $this->cnp,
        ])
            ->filter()
            ->isEmpty();
    }

    public function getCnpWithFallbackAttribute(): string | HtmlString
    {
        if ($this->does_not_provide_cnp) {
            return __('field.does_not_provide_cnp');
        }

        if ($this->does_not_have_cnp) {
            return __('field.does_not_have_cnp');
        }

        if (filled($this->cnp)) {
            return $this->cnp;
        }

        return new HtmlString('&mdash;');
    }

    public function isRegular(): bool
    {
        return $this->type === Type::REGULAR;
    }

    public function isOcasional(): bool
    {
        return $this->type === Type::OCASIONAL;
    }

    public function household(): BelongsToThrough
    {
        return $this->belongsToThrough(Household::class, Family::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function scopeLeftJoinLocation(Builder $query): Builder
    {
        return $query
            ->leftJoin('cities', 'beneficiaries.city_id', '=', 'cities.id')
            ->leftJoin('counties', 'beneficiaries.county_id', '=', 'counties.id');
    }

    public function scopeWhereHasVulnerabilities(Builder $query, callable $callback): Builder
    {
        return $query
            ->rightJoin('vulnerability_entries', 'vulnerability_entries.beneficiary_id', '=', 'beneficiaries.id')
            ->leftJoinLocation()
            ->tap($callback);
    }

    public function scopeWhereHasActivity(Builder $query, callable $callback): Builder
    {
        return $query
            ->rightJoin('activity_log', function (JoinClause $join) {
                $join->on('activity_log.subject_id', '=', 'beneficiaries.id')
                    ->where('activity_log.subject_type', '=', 'beneficiary');
            })
            ->leftJoinLocation()
            ->tap($callback);
    }
}
