<?php

namespace App\Services\Tenant\Orders;

use App\Enums\Tenant\Shipping\ShippingProviderTypeEnum;
use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PrivateCourierDelivery
{
    /** @param object{uuid:string,provider_id:int,status:int,shipped_revision_id:int,updated_at:mixed} $shipment */
    public function state(object $shipment): string
    {
        return hash('sha256', json_encode([
            $shipment->uuid, (int) $shipment->provider_id, (int) $shipment->status,
            (int) $shipment->shipped_revision_id, (string) $shipment->updated_at,
        ], JSON_THROW_ON_ERROR));
    }

    public function assign(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid, string $courierUuid): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $orderUuid, $expectedVersion, $revisionUuid, $courierUuid): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('assignDelivery', Order::class);
            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $orderUuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            $revision = $db->table('order_revisions')->where('uuid', $revisionUuid)->where('order_id', $order->id)->first();
            if ($revision === null || $order->cancelled_at !== null || (int) $order->commercial_status !== 2
                || (int) $order->current_revision_id !== (int) $revision->id
                || (int) $order->confirmed_revision_id !== (int) $revision->id || (int) $order->lock_version !== $expectedVersion
                || $revision->order_total === null || $revision->amount_to_collect === null) {
                throw ValidationException::withMessages(['order' => 'La commande doit être confirmée sur sa version courante avant l’affectation.']);
            }
            $snapshot = is_string($revision->carrier_snapshot) ? json_decode($revision->carrier_snapshot, true) : null;
            if (! is_array($snapshot) || ($snapshot['type'] ?? null) !== 'private_courier') {
                throw ValidationException::withMessages(['courier_uuid' => 'Le livreur sélectionné ne correspond pas à la solution de livraison de cette révision.']);
            }
            $provider = ShippingProvider::query()->where('uuid', $courierUuid)->whereIn('type', [2, 3])
                ->where('is_active', true)->whereNull('quota_disabled_at')->lockForUpdate()->first();
            if ($provider === null || $provider->user_id === null || ! User::query()->whereKey($provider->user_id)
                ->where('status', 1)->where('membership_status', 1)->whereNotNull('joined_at')
                ->whereNotNull('email_verified_at')->whereNull('deleted_at')->whereNull('quota_disabled_at')->exists()) {
                throw ValidationException::withMessages(['courier_uuid' => 'Ce livreur n’est plus actif. Actualisez la commande.']);
            }
            $shipment = $db->table('shipments')->where('order_id', $order->id)->lockForUpdate()->first();
            $now = now();
            if ($shipment !== null && (int) $shipment->provider_id === (int) $provider->id
                && (int) $shipment->shipped_revision_id === (int) $revision->id && (int) $shipment->status <= 2) {
                return;
            }
            if ($shipment !== null && (int) $shipment->status > 2 && (int) $shipment->status !== 8) {
                throw ValidationException::withMessages(['courier_uuid' => 'Ce colis ne peut plus être réaffecté dans son état actuel.']);
            }
            if ($shipment === null) {
                $shipmentId = $db->table('shipments')->insertGetId([
                    'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'shipped_revision_id' => $revision->id,
                    'provider_id' => $provider->id, 'assigned_by_id' => $actor->id, 'pickup_point_uuid' => $revision->pickup_point_uuid,
                    'delivery_mode' => $revision->delivery_mode, 'status' => 1, 'cod_amount' => $revision->amount_to_collect,
                    'estimated_cost' => null, 'is_fragile' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $shipment = $db->table('shipments')->where('id', $shipmentId)->first();
                $eventType = 'private_courier_assigned';
            } else {
                $returned = (int) $shipment->status === 8;
                if (! $returned && (int) $shipment->shipped_revision_id !== (int) $revision->id) {
                    throw ValidationException::withMessages(['order' => 'Le colis utilise une autre révision de commande.']);
                }
                $previousProviderId = (int) $shipment->provider_id;
                $db->table('shipments')->where('id', $shipment->id)->update([
                    'provider_id' => $provider->id, 'assigned_by_id' => $actor->id,
                    'shipped_revision_id' => $revision->id, 'pickup_point_uuid' => $revision->pickup_point_uuid,
                    'delivery_mode' => $revision->delivery_mode, 'status' => 1, 'cod_amount' => $revision->amount_to_collect,
                    'estimated_cost' => null, 'is_fragile' => null, 'delivered_at' => null,
                    'updated_at' => $now,
                ]);
                $shipment = $db->table('shipments')->where('id', $shipment->id)->first();
                $eventType = $returned ? 'private_courier_retry_after_revision' : 'private_courier_reassigned';
            }
            $this->event($db, $shipment, $provider, $actor, $eventType, 1,
                ['previous_provider_id' => $eventType === 'private_courier_reassigned' ? $previousProviderId : null], null, $now);
            $db->table('order_history')->insert([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'previous_revision_id' => $revision->id,
                'next_revision_id' => $revision->id, 'actor_id' => $actor->id, 'action' => $eventType,
                'previous_status' => 2, 'new_status' => 2, 'note' => 'Livreur : '.$provider->name,
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now,
            ]);
            activity()->causedBy($actor)->performedOn(Order::query()->findOrFail($order->id))
                ->event($eventType)->withProperties(['order_uuid' => $orderUuid, 'shipment_uuid' => $shipment->uuid,
                    'courier_uuid' => $provider->uuid])->log('Colis affecté à un livreur privé.');
        }, 3);
    }

    /** @param array{action:string,expected_state:string,reason?:string|null} $data */
    public function courierTransition(User $actor, string $shipmentUuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $shipmentUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.courier.workspace'), 403);
            $db = DB::connection('tenant');
            $provider = ShippingProvider::query()->where('user_id', $actor->id)->whereIn('type', [2, 3])
                ->where('is_active', true)->whereNull('quota_disabled_at')->lockForUpdate()->first();
            abort_if($provider === null || $actor->status->value !== 1 || $actor->membership_status->value !== 1
                || $actor->joined_at === null || $actor->email_verified_at === null || $actor->quota_disabled_at !== null, 403);
            $shipment = $db->table('shipments')->where('uuid', $shipmentUuid)->where('provider_id', $provider->id)->lockForUpdate()->first();
            abort_if($shipment === null, 404);
            if (! hash_equals($this->state($shipment), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Le colis a changé. Actualisez avant de continuer.']);
            }
            [$from, $to] = match ($data['action']) {
                'accept' => [[1], 2],
                'decline' => [[1], 1],
                'start' => [[2], 5],
                'delivered' => [[5], 6],
                'failed' => [[2, 5], 11],
                default => throw ValidationException::withMessages(['action' => 'Action de livraison inconnue.']),
            };
            if (! in_array((int) $shipment->status, $from, true)) {
                throw ValidationException::withMessages(['action' => 'Cette étape n’est plus disponible pour le colis.']);
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if (in_array($data['action'], ['failed', 'decline'], true) && $reason === 'Autre') {
                $details = trim((string) ($data['reason_details'] ?? ''));
                if ($details === '') {
                    throw ValidationException::withMessages(['reason_details' => 'Expliquez la cause de l’échec.']);
                }
                $reason = 'Autre : '.$details;
            }
            if (in_array($data['action'], ['failed', 'decline'], true) && $reason === '') {
                throw ValidationException::withMessages(['reason' => 'Indiquez la cause du refus ou de l’échec de livraison.']);
            }
            $now = now();
            $db->table('shipments')->where('id', $shipment->id)->update([
                'status' => $to, 'delivered_at' => $to === 6 ? $now : null, 'updated_at' => $now,
            ]);
            $updated = $db->table('shipments')->where('id', $shipment->id)->first();
            $provider->refresh();
            $this->event($db, $updated, $provider, $actor, 'courier_'.$data['action'], $to,
                ['reason' => $reason !== '' ? $reason : null], $reason !== '' ? $reason : null, $now);
            activity()->causedBy($actor)->event('courier_'.$data['action'])->withProperties([
                'shipment_uuid' => $shipmentUuid, 'order_uuid' => $db->table('orders')->where('id', $shipment->order_id)->value('uuid'),
                'status' => $to,
            ])->log('État du colis mis à jour par le livreur.');
        }, 3);
    }

    /** @param array{action:string,expected_state:string,expected_version:int,reason?:string|null,courier_uuid?:string|null} $data */
    public function merchantTransition(User $actor, string $orderUuid, string $shipmentUuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $orderUuid, $shipmentUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            $ability = str_starts_with($data['action'], 'correct_') ? 'correctDelivery' : 'assignDelivery';
            Gate::forUser($actor)->authorize($ability, Order::class);
            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $orderUuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            $shipment = $db->table('shipments')->where('uuid', $shipmentUuid)->where('order_id', $order->id)
                ->lockForUpdate()->first();
            abort_if($shipment === null, 404);
            $revision = $db->table('order_revisions')->where('id', $shipment->shipped_revision_id)
                ->where('order_id', $order->id)->first();
            $snapshot = is_string($revision?->carrier_snapshot) ? json_decode($revision->carrier_snapshot, true) : null;
            $assignedProvider = ShippingProvider::query()->whereKey($shipment->provider_id)->lockForUpdate()->first();
            if (! is_array($snapshot) || ($snapshot['type'] ?? null) !== 'private_courier'
                || $assignedProvider === null || ! in_array($assignedProvider->type,
                    [ShippingProviderTypeEnum::EMPLOYEE, ShippingProviderTypeEnum::OWNER], true)) {
                throw ValidationException::withMessages(['shipment' => 'Cette action est réservée aux colis d’un livreur privé.']);
            }
            if ((int) $order->lock_version !== $data['expected_version']
                || (int) $order->commercial_status !== 2 || $order->cancelled_at !== null
                || (int) $order->current_revision_id !== (int) $shipment->shipped_revision_id
                || (int) $order->confirmed_revision_id !== (int) $shipment->shipped_revision_id
                || ! hash_equals($this->state($shipment), $data['expected_state'])) {
                throw ValidationException::withMessages(['shipment' => 'La commande ou le colis a changé. Rechargez avant de continuer.']);
            }
            $from = match ($data['action']) {
                'return' => [11],
                'returned' => [7],
                'retry', 'reopen' => [8],
                'correct_delivered' => [2, 5, 11],
                'correct_failed' => [2, 5],
                default => throw ValidationException::withMessages(['action' => 'Action de livraison inconnue.']),
            };
            if (! in_array((int) $shipment->status, $from, true)) {
                throw ValidationException::withMessages(['action' => 'Cette transition n’est pas autorisée pour l’état actuel du colis.']);
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if (str_starts_with($data['action'], 'correct_') && $reason === '') {
                throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire pour une correction commerçant.']);
            }
            $provider = $assignedProvider;
            $previousProviderId = (int) $provider->id;
            $to = match ($data['action']) {
                'return' => 7,
                'returned' => 8,
                'retry' => 1,
                'reopen' => 8,
                'correct_delivered' => 6,
                'correct_failed' => 11,
            };
            if ($data['action'] === 'retry') {
                $next = ShippingProvider::query()->where('uuid', $data['courier_uuid'] ?? '')
                    ->whereIn('type', [ShippingProviderTypeEnum::EMPLOYEE, ShippingProviderTypeEnum::OWNER])
                    ->where('is_active', true)->whereNull('quota_disabled_at')->whereNull('deleted_at')->lockForUpdate()->first();
                if ($next === null || $next->user_id === null || ! User::query()->whereKey($next->user_id)
                    ->where('status', 1)->where('membership_status', 1)->whereNotNull('joined_at')
                    ->whereNotNull('email_verified_at')->whereNull('deleted_at')->whereNull('quota_disabled_at')->exists()) {
                    throw ValidationException::withMessages(['courier_uuid' => 'Choisissez un livreur actif de cette boutique.']);
                }
                $provider = $next;
            }
            $now = now();
            if ($data['action'] === 'reopen') {
                $reason = trim((string) ($data['reason'] ?? ''));
                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => 'Indiquez pourquoi la commande est rouverte.']);
                }
                $db->table('orders')->where('id', $order->id)->update([
                    'commercial_status' => 1, 'confirmed_revision_id' => null, 'validated_at' => null,
                    'lock_version' => $data['expected_version'] + 1, 'updated_at' => $now,
                ]);
                $db->table('order_history')->insert([
                    'uuid' => (string) Str::uuid(), 'order_id' => $order->id,
                    'previous_revision_id' => $shipment->shipped_revision_id,
                    'next_revision_id' => $shipment->shipped_revision_id, 'actor_id' => $actor->id,
                    'action' => 'reopened_after_return', 'previous_status' => 2, 'new_status' => 1,
                    'note' => $reason, 'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now,
                ]);
                $db->table('shipments')->where('id', $shipment->id)->update(['updated_at' => $now]);
            } else {
                $db->table('shipments')->where('id', $shipment->id)->update([
                    'provider_id' => $provider->id, 'assigned_by_id' => $actor->id, 'status' => $to,
                    'delivered_at' => $to === 6 ? $now : null, 'updated_at' => $now,
                ]);
            }
            $updated = $db->table('shipments')->where('id', $shipment->id)->first();
            $eventType = match ($data['action']) {
                'return' => 'merchant_return_started',
                'returned' => 'merchant_return_received',
                'retry' => 'merchant_delivery_retry',
                'reopen' => 'merchant_order_reopened_after_return',
                'correct_delivered', 'correct_failed' => 'merchant_delivery_correction',
            };
            $provider->refresh();
            $this->event($db, $updated, $provider, $actor, $eventType, $to, [
                'previous_status' => (int) $shipment->status,
                'new_status' => $to,
                'previous_provider_id' => $data['action'] === 'retry' ? $previousProviderId : null,
                'correction' => str_starts_with($data['action'], 'correct_'),
            ], $reason !== '' ? $reason : null, $now);
            activity()->causedBy($actor)->event($eventType)->withProperties([
                'order_uuid' => $orderUuid, 'shipment_uuid' => $shipmentUuid,
                'previous_status' => (int) $shipment->status, 'new_status' => $to,
                'previous_provider_id' => $data['action'] === 'retry' ? $previousProviderId : null,
                'provider_uuid' => $provider->uuid, 'reason' => $reason !== '' ? $reason : null,
            ])->log($data['action'] === 'reopen'
                ? 'Commande rouverte après confirmation du retour physique.'
                : 'Transition de livraison enregistrée par la boutique.');
        }, 3);
    }

    /** @param array<string, mixed> $payload */
    private function event(Connection $db, object $shipment, ShippingProvider $provider, User $actor, string $type,
        int $status, array $payload, ?string $reason, CarbonInterface $now): void
    {
        $document = json_encode(['source' => 'aydra_private_delivery', 'courier_uuid' => $provider->uuid, ...$payload],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db->table('shipment_events')->insert([
            'uuid' => (string) Str::uuid(), 'shipment_id' => $shipment->id, 'actor_id' => $actor->id,
            'logistics_status' => $status, 'event_type' => $type, 'adapter_version' => 'aydra-private-delivery-v1',
            'sanitized_external_payload' => $document, 'payload_hash' => hash('sha256', $document),
            'reason' => $reason, 'courier_label' => $provider->name, 'occurred_at' => $now, 'observed_at' => $now,
            'source' => 1, 'deduplication_key' => (string) Str::uuid(), 'created_at' => $now,
        ]);
    }
}
