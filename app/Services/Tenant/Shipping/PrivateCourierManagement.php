<?php

namespace App\Services\Tenant\Shipping;

use App\Enums\Tenant\Shipping\ShippingProviderTypeEnum;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\Tenant\Users\StatusEnum;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantQuotaService;
use App\Services\Tenant\Users\TeamMemberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PrivateCourierManagement
{
    public function __construct(private readonly TeamMemberService $members, private readonly TenantQuotaService $quotas) {}

    public function state(ShippingProvider $provider): string
    {
        return hash('sha256', json_encode([
            $provider->uuid, (int) $provider->type->value, $provider->user_id, $provider->name,
            (bool) $provider->is_active, $provider->quota_disabled_at?->toISOString(),
            $provider->updated_at?->toISOString(), $provider->deleted_at?->toISOString(),
        ], JSON_THROW_ON_ERROR));
    }

    public function add(User $actor, string $userUuid): ShippingProvider
    {
        abort_unless(tenancy()->initialized, 403);

        return DB::connection('tenant')->transaction(function () use ($actor, $userUuid): ShippingProvider {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manage', ShippingProvider::class);
            $user = User::where('uuid', $userUuid)->lockForUpdate()->first();
            if ($user === null || $user->trashed() || $user->status !== StatusEnum::ACTIVE
                || $user->membership_status !== MembershipStatusEnum::ACTIVE || $user->joined_at === null
                || $user->email_verified_at === null || $user->quota_disabled_at !== null) {
                throw ValidationException::withMessages(['user_uuid' => 'Choisissez un membre actif et vérifié de cette boutique.']);
            }
            $type = $user->central_user_uuid === tenant()->owner?->uuid
                ? ShippingProviderTypeEnum::OWNER : ShippingProviderTypeEnum::EMPLOYEE;
            $provider = ShippingProvider::withTrashed()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($provider !== null && $provider->type === ShippingProviderTypeEnum::CARRIER) {
                throw ValidationException::withMessages(['user_uuid' => 'Ce compte est déjà associé à un transporteur externe.']);
            }
            $this->quotas->assertCanAddPrivateCourier($provider);
            $values = ['type' => $type, 'name' => trim($user->first_name.' '.$user->last_name) ?: $user->email,
                'phone' => $user->phone, 'email' => $user->email, 'reference_configuration' => null,
                'is_active' => true, 'quota_disabled_at' => null, 'deleted_at' => null, 'updated_at' => now()];
            if ($provider === null) {
                $provider = ShippingProvider::create(['user_id' => $user->id, ...$values]);
            } else {
                $provider->forceFill($values)->save();
            }
            activity()->causedBy($actor)->performedOn($provider)->event('private_courier_added')
                ->withProperties(['courier_uuid' => $provider->uuid, 'user_uuid' => $user->uuid])
                ->log('Accès de livreur privé ajouté ou réactivé.');

            return $provider;
        }, 3);
    }

    public function update(User $actor, ShippingProvider $provider, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $provider, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manage', ShippingProvider::class);
            $provider = ShippingProvider::whereKey($provider->id)->lockForUpdate()->firstOrFail();
            if (! in_array($provider->type, [ShippingProviderTypeEnum::EMPLOYEE, ShippingProviderTypeEnum::OWNER], true)) {
                abort(404);
            }
            if (! hash_equals($this->state($provider), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Le livreur a changé. Actualisez la page.']);
            }
            if ($data['action'] === 'remove') {
                if (DB::connection('tenant')->table('shipments')->where('provider_id', $provider->id)
                    ->whereNotIn('status', [6, 8, 9, 10])->exists()) {
                    throw ValidationException::withMessages(['action' => 'Réattribuez ou terminez les colis actifs avant de retirer cet accès.']);
                }

                if ($provider->type === ShippingProviderTypeEnum::EMPLOYEE && $provider->user_id !== null) {
                    $member = User::whereKey($provider->user_id)->lockForUpdate()->firstOrFail();
                    $this->members->change($actor, $member, [
                        'action' => 'archive',
                        'expected_state' => $this->members->state($member),
                    ]);
                }

                $provider->forceFill(['is_active' => false])->save();
                $provider->delete();
                activity()->causedBy($actor)->performedOn($provider)->event('private_courier_access_removed')
                    ->withProperties(['courier_uuid' => $provider->uuid, 'user_uuid' => $provider->user_id])
                    ->log('Accès livreur privé retiré.');

                return;
            }
            $active = (bool) $data['is_active'];
            if ($active && $provider->quota_disabled_at !== null) {
                $this->quotas->assertCanAddPrivateCourier($provider);
            }
            if (! $active && DB::connection('tenant')->table('shipments')->where('provider_id', $provider->id)
                ->whereNotIn('status', [6, 8, 9, 10])->exists()) {
                throw ValidationException::withMessages(['is_active' => 'Réattribuez ou terminez les colis actifs avant de désactiver ce livreur.']);
            }
            $provider->forceFill(['is_active' => $active,
                'quota_disabled_at' => $active ? null : $provider->quota_disabled_at, 'updated_at' => now()])->save();
            activity()->causedBy($actor)->performedOn($provider)->event($active ? 'private_courier_activated' : 'private_courier_deactivated')
                ->withProperties(['courier_uuid' => $provider->uuid])->log($active ? 'Livreur privé activé.' : 'Livreur privé désactivé.');
        }, 3);
    }
}
