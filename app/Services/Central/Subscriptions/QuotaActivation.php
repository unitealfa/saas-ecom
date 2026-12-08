<?php

namespace App\Services\Central\Subscriptions;

use App\Enums\Central\Subscriptions\InstallmentStatusEnum;
use App\Enums\Central\Subscriptions\StatusEnum;
use App\Enums\Central\Subscriptions\TransitionModeEnum;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Users\User;
use App\Services\Central\Plans\FreePlanCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @phpstan-import-type PendingQuotaChoice from QuotaChoices
 */
final class QuotaActivation
{
    public function __construct(
        private readonly DefaultSubscription $subscriptions,
        private readonly FreePlanCatalog $catalog,
        private readonly SubscriptionWorkflowNotifier $notifications,
    ) {}

    /** @param PendingQuotaChoice $pending */
    public function finish(User $owner, object $pending): void
    {
        if (tenancy()->initialized
            || DB::transactionLevel() === 0
            || $pending->user_id !== $owner->id
            || $pending->stage !== 'confirm') {
            throw new LogicException('Invalid quota activation context.');
        }

        $owner = User::whereKey($owner->id)
            ->lockForUpdate()
            ->firstOrFail();

        $source = Subscription::whereKey($pending->source_subscription_id)
            ->where('user_id', $owner->id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! in_array($source->status, [StatusEnum::ACTIVE, StatusEnum::TRIAL], true)
            || $source->effectiveStartsAt()->isFuture()) {
            $this->fail();
        }

        if (Subscription::where('user_id', $owner->id)
            ->whereKeyNot($source->id)
            ->whereIn('status', [StatusEnum::ACTIVE, StatusEnum::TRIAL])
            ->lockForUpdate()
            ->exists()) {
            $this->fail();
        }

        // Restauration des ressources de la periode actuelle.
        if ($pending->target_subscription_id === $source->id) {
            if ($source->plan_id !== $pending->target_plan_id
                || ($source->ended_at !== null
                    && CarbonImmutable::parse($source->ended_at)->lessThanOrEqualTo(now()))
                || $source->effectiveEndsAt()?->lessThanOrEqualTo(now())) {
                $this->fail();
            }

            Event::dispatch(
                DefaultSubscription::EFFECTIVE_CHANGED,
                [$owner, $source, $owner],
            );

            return;
        }

        // Transition vers une periode deja reservee.
        if ($pending->target_subscription_id !== null) {
            $target = Subscription::whereKey($pending->target_subscription_id)
                ->where('user_id', $owner->id)
                ->where('plan_id', $pending->target_plan_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($target->ended_at !== null
                || $target->effectiveEndsAt()?->lessThanOrEqualTo(now())) {
                $this->fail();
            }

            $replacement = $target->transition_mode === TransitionModeEnum::IMMEDIATE
                && $target->replaces_subscription_id === $source->id;

            $end = $source->effectiveEndsAt();

            if (! $source->isFree()
                && ($end === null || $end->isFuture())
                && ! $replacement) {
                $this->fail();
            }

            if ($target->agreed_amount !== '0.00') {
                $due = $target->installments()
                    ->where('period_starts_at', $target->period_starts_at)
                    ->where('period_ends_at', $target->period_ends_at)
                    ->lockForUpdate()
                    ->first();

                if ($due === null
                    || ! $due->matchesFullPeriod($target)
                    || $due->installment_status !== InstallmentStatusEnum::PAID) {
                    $this->fail();
                }

            }

            if (! $this->subscriptions->canStartScheduled($target)) {
                $this->fail();
            }

            $this->subscriptions->endSource($source);

            $target->forceFill([
                'status' => StatusEnum::ACTIVE,
            ])->save();

            activity('central')->causedBy($owner)->performedOn($target)
                ->event('subscription_scheduled_activated')
                ->withProperties([
                    'owner_uuid' => $owner->uuid,
                    'effective_at' => $target->period_starts_at->toISOString(),
                ])->log('Abonnement programme active apres confirmation des quotas.');

            $this->notifications->activated($target);

            Event::dispatch(
                DefaultSubscription::EFFECTIVE_CHANGED,
                [$owner, $target, $owner],
            );

            return;
        }

        // Transition vers le plan gratuit.
        $plan = $this->catalog->current();

        if ($plan->id !== $pending->target_plan_id) {
            $this->fail();
        }

        $this->subscriptions->endSource($source);

        $target = $this->subscriptions->createDefaultSubscription(
            $owner,
            null,
            $source,
            $plan,
        );

        Event::dispatch(
            DefaultSubscription::EFFECTIVE_CHANGED,
            [$owner, $target, $owner],
        );
    }

    private function fail(): never
    {
        throw ValidationException::withMessages([
            'subscription' => 'La transition ne correspond plus aux conditions de votre abonnement.',
        ]);
    }
}
