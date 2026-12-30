<?php

namespace App\Services\Tenant\Authorization;

use App\Models\Tenant\Permissions\Permission;

final class TenantPermissionCatalog
{
    public const array ALL = [
        'shop.orders.view' => 'Consulter les commandes de la boutique',
        'shop.storefront.view' => 'Consulter l’apparence de la boutique',
        'shop.storefront.preview' => 'Prévisualiser le brouillon de la vitrine',
        'shop.storefront.templates.update' => 'Modifier les templates des pages',
        'shop.storefront.content.update' => 'Modifier le contenu de la vitrine',
        'shop.storefront.media.update' => 'Modifier les médias de la vitrine',
        'shop.storefront.header.update' => 'Modifier le template de l’en-tête',
        'shop.storefront.footer.update' => 'Modifier le template du pied de page',
        'shop.storefront.publish' => 'Publier la vitrine',
        'shop.products.create' => 'Créer un produit physique',
        'shop.products.update' => 'Modifier un produit physique',
        'shop.products.options.update' => 'Définir les options et leurs valeurs',
        'shop.products.variants.update' => 'Gérer les variantes, leurs prix et leurs coûts',
        'shop.products.images.update' => 'Associer les images aux produits et variantes',
        'shop.products.publish' => 'Publier ou retirer un produit',
        'shop.products.promotions.update' => 'Configurer les promotions automatiques',
        'shop.products.reviews.moderate' => 'Consulter et modérer les avis produits',
        'shop.stock.view' => 'Consulter le stock et ses mouvements',
        'shop.stock.record' => 'Enregistrer le stock initial et les réceptions',
        'shop.stock.adjust' => 'Ajuster le stock après inventaire',
        'shop.stock.transform' => 'Enregistrer une transformation entre variantes',
        'shop.delivery.rates.view' => 'Consulter les tarifs de livraison client',
        'shop.delivery.rates.update' => 'Gérer les tarifs de livraison client',
        'shop.delivery.providers.manage' => 'Gérer les livreurs privés de la boutique',
        'shop.courier.workspace' => 'Accéder à son espace livreur et gérer ses colis attribués',
        'shop.orders.delivery.assign' => 'Affecter ou réaffecter les colis aux livreurs privés',
        'shop.orders.delivery.correct' => 'Corriger exceptionnellement un état de livraison avec motif',
        'shop.orders.cancel' => 'Annuler une commande en attente et libérer son stock',
        'shop.orders.confirm' => 'Confirmer une commande après échange avec le client',
        'shop.orders.variants.update' => 'Modifier la variante d’un article avant expédition',
        'shop.orders.products.replace' => 'Remplacer un produit dans une commande avant expédition',
        'shop.orders.items.quantity.update' => 'Modifier la quantité d’un article avant expédition',
        'shop.orders.items.price.update' => 'Négocier le prix d’un article avant expédition',
        'shop.categories.view' => 'Consulter les catégories',
        'shop.categories.create' => 'Créer une catégorie',
        'shop.categories.update' => 'Modifier et organiser les catégories',
        'shop.tags.create' => 'Créer une étiquette produit',
        'shop.tags.update' => 'Modifier une étiquette produit',
        'shop.roles.view' => 'Consulter les profils locaux',
        'shop.roles.create' => 'Créer un profil local',
        'shop.roles.update' => 'Modifier un profil local',
        'shop.roles.delete' => 'Supprimer un profil local',
        'shop.roles.assign' => 'Attribuer ou retirer un profil',
        'shop.permissions.view' => 'Consulter le catalogue des permissions',
        'shop.users.view' => 'Consulter les membres de l’équipe',
        'shop.users.permissions.update' => 'Attribuer ou retirer un droit individuel',
        'shop.users.permissions.renew' => 'Renouveler explicitement un droit',
        'shop.team.invite' => 'Inviter un membre',
        'shop.team.invitations.revoke' => 'Révoquer une invitation',
        'shop.team.invitations.resend' => 'Renvoyer une invitation',
        'shop.team.memberships.update' => 'Suspendre ou révoquer un membre',
    ];

    public static function seed(): void
    {
        abort_unless(tenancy()->initialized, 403);
        foreach (self::ALL as $code => $label) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => Permission::GUARD], ['label' => $label]);
        }
    }
}
