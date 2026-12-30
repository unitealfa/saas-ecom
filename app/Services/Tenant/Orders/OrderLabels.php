<?php

namespace App\Services\Tenant\Orders;

final class OrderLabels
{
    public const STATUSES = [1 => 'En attente de confirmation', 2 => 'Confirmée', 5 => 'Brouillon'];

    public const TYPES = [1 => 'Vente', 2 => 'Remplacement', 4 => 'Renvoi impayé'];

    public const DELIVERY = [1 => 'À domicile', 2 => 'Bureau de retrait'];

    public const CHANNELS = [1 => 'Boutique en ligne', 2 => 'Saisie manuelle'];

    public const SHIPMENTS = [
        1 => 'En attente', 2 => 'Préparé', 3 => 'Remis', 4 => 'En transit',
        5 => 'En cours de livraison', 6 => 'Livré', 7 => 'Retour en cours',
        8 => 'Retourné', 9 => 'Perdu', 10 => 'Annulé', 11 => 'Incident',
    ];

    public static function label(array $labels, mixed $value): string
    {
        return $value === null ? 'Non renseigné' : ($labels[(int) $value] ?? 'Code inconnu ('.$value.')');
    }

    public static function orderStatus(mixed $commercialStatus, mixed $shipmentStatus, bool $cancelled): string
    {
        if ($cancelled) {
            return 'Annulée';
        }

        return match ((int) $shipmentStatus) {
            1, 2, 3, 4, 5 => 'En cours de livraison',
            6 => 'Livrée',
            7 => 'En retour',
            8 => 'Retournée',
            9, 11 => 'Échec de livraison',
            default => self::label(self::STATUSES, $commercialStatus),
        };
    }
}
