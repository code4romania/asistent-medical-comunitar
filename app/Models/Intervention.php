<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\BelongsToAppointment;
use App\Concerns\BelongsToBeneficiary;
use App\Concerns\BelongsToNurseThroughBeneficiary;
use App\Concerns\BelongsToVulnerability;
use App\Enums\Intervention\CaseInitiator;
use App\Enums\Intervention\Status;
use App\Filament\Resources\Beneficiaries\BeneficiaryResource;
use App\Models\Intervention\InterventionableCase;
use App\Models\Intervention\InterventionableIndividualService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Tpetry\QueryExpressions\Function\Aggregate\Max;
use Tpetry\QueryExpressions\Language\CaseGroup;
use Tpetry\QueryExpressions\Language\CaseRule;
use Tpetry\QueryExpressions\Operator\Comparison\Equal;
use Tpetry\QueryExpressions\Value\Value;

class Intervention extends Model
{
    use BelongsToAppointment;
    use BelongsToBeneficiary;
    use BelongsToNurseThroughBeneficiary;
    use BelongsToVulnerability;
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'integrated',
        'notes',
        'appointment_id',
        'beneficiary_id',
        'parent_id',
        'vulnerability_label',
        'closed_at',
        'mediator_has_access',
    ];

    protected $casts = [
        'integrated' => 'boolean',
        'closed_at' => 'datetime',
        'mediator_has_access' => 'boolean',
        'last_service_added_at' => 'datetime',
    ];

    protected $with = [
        'appointment',
        'interventionable',
    ];

    public static function booted(): void
    {
        // Set intervention author
        static::creating(function (self $intervention): void {
            $intervention->user_id ??= auth()->id();
        });

        // Make sure mediators have access to their own interventions
        static::creating(function (self $intervention): void {
            if (auth()->user()?->isMediator()) {
                $intervention->mediator_has_access = true;
            }
        });

        static::creating(function (self $intervention) {
            if (! $intervention->isIndividualService()) {
                return;
            }

            if (! $intervention->interventionable->isRealized()) {
                return;
            }

            $intervention->closed_at = $intervention->interventionable->date ?? now();
        });

        static::created(function (self $intervention) {
            if ($intervention->beneficiary->isCatagraphed()) {
                $intervention->beneficiary->markAsActive();
            }
        });

        static::updated(function (self $intervention) {
            $attributes = ['vulnerability_id', 'secondary_vulnerability_id', 'vulnerability_label'];

            if ($intervention->isCase() && $intervention->isDirty($attributes)) {
                $intervention->interventions()->update(
                    $intervention->only($attributes)
                );
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->dontSubmitEmptyLogs()
            ->logFillable()
            ->logOnlyDirty();
    }

    public function interventionable(): MorphTo
    {
        return $this->morphTo();
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function appointments(): HasManyThrough
    {
        return $this
            ->hasManyThrough(
                Appointment::class,
                self::class,
                'parent_id',
                'id',
                'id',
                'appointment_id'
            )->distinct();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function interventions(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')
            ->onlyIndividualServices();
    }

    public function scopeWhereRoot(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function scopeOnlyOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function scopeOnlyCases(Builder $query): Builder
    {
        return $query->whereMorphedTo('interventionable', InterventionableCase::class);
    }

    public function scopeOnlyIndividualServices(Builder $query): Builder
    {
        return $query->whereMorphedTo('interventionable', InterventionableIndividualService::class);
    }

    public function scopeOnlyRealized(Builder $query): Builder
    {
        return $query->whereMorphRelation('interventionable', InterventionableIndividualService::class, 'status', Status::REALIZED);
    }

    public function scopeOnlyPlanned(Builder $query): Builder
    {
        return $query->whereMorphRelation('interventionable', InterventionableIndividualService::class, 'status', Status::PLANNED);
    }

    public function scopeWithLastServiceAddedAt(Builder $query): Builder
    {
        $isIndividualService = new Equal(
            'interventions.interventionable_type',
            new Value(Relation::getMorphAlias(InterventionableIndividualService::class))
        );

        return $query->withAggregate(
            'interventions as last_service_added_at',
            new CaseGroup(
                [new CaseRule('interventions.created_at', $isIndividualService)],
                new Max('created_at'),
            ),
        );
    }

    public function scopeWhereInitiatedBy(Builder $query, CaseInitiator $initiator): Builder
    {
        return $query->whereMorphRelation('interventionable', InterventionableCase::class, 'initiator', $initiator);
    }

    public function scopeWhereRealizedIndividualServiceWithCode(Builder $query, string|array $codes): Builder
    {
        return $query
            ->leftJoin('interventionable_individual_services', 'interventions.interventionable_id', '=', 'interventionable_individual_services.id')
            ->whereHasMorph(
                'interventionable',
                InterventionableIndividualService::class,
                fn (Builder $query) => $query
                    ->whereHas('service', fn (Builder $query) => $query->whereIn('code', Arr::wrap($codes)))
                    ->where('status', Status::REALIZED)
            );
    }

    public function scopeWhereHasActivity(Builder $query, callable $callback): Builder
    {
        return $query
            ->rightJoin('activity_log', function (JoinClause $join) {
                $join->on('activity_log.subject_id', '=', 'interventions.id')
                    ->where('activity_log.subject_type', '=', 'intervention');
            });
    }

    public function isCase(): bool
    {
        return $this->getActualClassNameForMorph($this->interventionable_type) === InterventionableCase::class;
    }

    public function isIndividualService(): bool
    {
        return $this->getActualClassNameForMorph($this->interventionable_type) === InterventionableIndividualService::class;
    }

    public function isOpen(): bool
    {
        if (! $this->isCase()) {
            return true;
        }

        return \is_null($this->closed_at);
    }

    public function open(): void
    {
        if (! $this->isCase()) {
            return;
        }

        $this->update([
            'closed_at' => null,
        ]);
    }

    public function close(): void
    {
        if (! $this->isCase()) {
            return;
        }

        $this->update([
            'closed_at' => $this->freshTimestamp(),
        ]);
    }

    public function getNameAttribute(): ?string
    {
        return match ($this->getActualClassNameForMorph($this->interventionable_type)) {
            InterventionableCase::class => $this->interventionable->name,
            InterventionableIndividualService::class => $this->interventionable->service?->name,
            default => null,
        };
    }

    public function getTypeAttribute(): string
    {
        if ($this->interventionable instanceof InterventionableCase) {
            return $this->interventionable->is_imported
                ? __('intervention.type.ocasional')
                : __('intervention.type.case');
        }

        return __('intervention.type.individual_service');
    }

    public function getStatusAttribute(): string|Status|null
    {
        if ($this->interventionable instanceof InterventionableCase) {
            return $this->isOpen()
                ? __('intervention.status.open')
                : __('intervention.status.closed');
        }

        return $this->interventionable->status;
    }

    public function getServicesAttribute(): string
    {
        return $this->realized_services_count . '/' . $this->all_services_count;
    }

    public function getAllServicesCountAttribute(): int
    {
        if ($this->interventionable instanceof InterventionableCase) {
            return $this->interventions_count;
        }

        return 1;
    }

    public function getRealizedServicesCountAttribute(): int
    {
        if ($this->interventionable instanceof InterventionableCase) {
            return $this->realized_interventions_count;
        }

        return $this->interventionable->status->is(Status::REALIZED) ? 1 : 0;
    }

    public function getUrlAttribute(): string
    {
        return BeneficiaryResource::getUrl('interventions.view', [
            'beneficiary' => $this->beneficiary_id,
            'record' => $this->id,
        ]);
    }

    public function getVulnerabilityLabelAttribute(): ?string
    {
        return $this->attributes['vulnerability_label'] ?? $this->vulnerability?->name;
    }

    public function setVulnerability($index): self
    {
        $vulnerability = $this->beneficiary
            ->catagraphy
            ->all_valid_vulnerabilities
            ->get($index);

        return $this->fill([
            'vulnerability_id' => $vulnerability?->value,
            'secondary_vulnerability_id' => $vulnerability?->category,
            'vulnerability_label' => $vulnerability?->label,
        ]);
    }
}
