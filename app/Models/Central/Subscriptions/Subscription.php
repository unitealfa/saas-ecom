<?php

namespace App\Models\Central\Subscriptions;

use App\Concerns\HasPublicUuid;
use App\Enums\Central\Subscriptions\PeriodEnum;
use App\Enums\Central\Subscriptions\StatusEnum;
use App\Enums\Central\Subscriptions\TransitionModeEnum;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\Central\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property StatusEnum $status
 * @property PeriodEnum $period
 * @property TransitionModeEnum $transition_mode
 * @property int|null $replaces_subscription_id
 * @property string $agreed_amount
 * @property CarbonImmutable $period_starts_at
 * @property CarbonImmutable|null $period_ends_at
 * @property CarbonImmutable|null $effective_starts_at
 * @property CarbonImmutable|null $effective_ends_at
 * @property CarbonImmutable|null $trial_ends_at
 */
#[Fillable([
    'user_id', 'plan_id', 'assigned_by_id', 'operation_key', 'status', 'period', 'agreed_amount',
    'started_at', 'period_starts_at', 'period_ends_at', 'trial_ends_at', 'ended_at', 'auto_renew',
])]
#[UseFactory(SubscriptionFactory::class)]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use CentralConnection, HasFactory, HasPublicUuid;

    protected $attributes = ['transition_mode' => TransitionModeEnum::DEFERRED->value];

    // Table dédiée : tous les enregistrements sont des abonnements, sans record_type.

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'plan_id' => 'integer',
            'assigned_by_id' => 'integer',
            'subscription_request_id' => 'integer',
            'status' => StatusEnum::class,
            'transition_mode' => TransitionModeEnum::class,
            'replaces_subscription_id' => 'integer',
            'period' => PeriodEnum::class,
            'agreed_amount' => 'decimal:2',
            'auto_renew' => 'boolean',
            'started_at' => 'immutable_datetime',
            'period_starts_at' => 'immutable_datetime',
            'period_ends_at' => 'immutable_datetime',
            'effective_starts_at' => 'immutable_datetime',
            'effective_ends_at' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_id')->withTrashed();
    }

    /** @return BelongsTo<SubscriptionRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SubscriptionRequest::class, 'subscription_request_id');
    }

    /** @return HasMany<SubscriptionInstallment, $this> */
    public function installments(): HasMany
    {
        return $this->hasMany(SubscriptionInstallment::class, 'subscription_id');
    }

    public function transitionState(): string
    {
        return hash('sha256', json_encode($this->only([
            'uuid', 'user_id', 'plan_id', 'status', 'period', 'agreed_amount', 'started_at',
            'period_starts_at', 'period_ends_at', 'trial_ends_at', 'ended_at', 'auto_renew', 'transition_mode', 'replaces_subscription_id',
            'effective_starts_at', 'effective_ends_at',
        ]), JSON_THROW_ON_ERROR));
    }

    public function isFree(): bool
    {
        return $this->agreed_amount === '0.00' && $this->period_ends_at === null;
    }

    public function effectiveStartsAt(): CarbonImmutable
    {
        return $this->effective_starts_at ?? $this->period_starts_at;
    }

    public function effectiveEndsAt(): ?CarbonImmutable
    {
        if ($this->effective_ends_at !== null) {
            return $this->effective_ends_at;
        }

        if ($this->status !== StatusEnum::TRIAL || $this->trial_ends_at === null) {
            return $this->period_ends_at;
        }

        return $this->period_ends_at === null || $this->trial_ends_at->lessThan($this->period_ends_at)
            ? $this->trial_ends_at
            : $this->period_ends_at;
    }

    /** @param Builder<static> $query */
    public function scopeCurrentlyEffective(Builder $query): void
    {
        $query->where(function (Builder $dates): void {
            $dates->whereRaw('COALESCE(effective_starts_at, period_starts_at) <= ?', [now()])
                ->where(fn (Builder $query) => $query->whereRaw('COALESCE(effective_ends_at, period_ends_at) IS NULL')
                    ->orWhereRaw('COALESCE(effective_ends_at, period_ends_at) > ?', [now()]))
                ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', now()))
                ->where(fn (Builder $query) => $query->where('status', '!=', StatusEnum::TRIAL)
                    ->orWhereNull('trial_ends_at')->orWhere('trial_ends_at', '>', now()));
        })->orWhere(function (Builder $grace): void {
            $grace->whereIn('status', [StatusEnum::ACTIVE, StatusEnum::TRIAL])
                ->whereIn('subscriptions.id', function ($pending): void {
                    $pending->select('source_subscription_id')->from('merchant_quota_choices')
                        ->whereColumn('merchant_quota_choices.user_id', 'subscriptions.user_id');
                });
        });
    }

    /** @param Builder<static> $query */
    public function scopeDueForResolution(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where(function (Builder $query): void {
                $query->whereIn('status', [StatusEnum::ACTIVE, StatusEnum::TRIAL])
                    ->whereRaw('COALESCE(effective_ends_at, period_ends_at) <= ?', [now()]);
            })->orWhere(function (Builder $query): void {
                $query->where('status', StatusEnum::TRIAL)->where('trial_ends_at', '<=', now());
            })->orWhere(function (Builder $query): void {
                $query->where('status', StatusEnum::SCHEDULED)->where('period_starts_at', '<=', now());
            });
        });
    }
}
