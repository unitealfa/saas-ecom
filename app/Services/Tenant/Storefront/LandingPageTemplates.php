<?php

namespace App\Services\Tenant\Storefront;

final class LandingPageTemplates
{
    /** @return array<string, array{name: string, html: string, css: string}> */
    public function all(): array
    {
        return [
            'blank' => ['name' => 'Page vide', 'html' => '<div data-aydra-product-form></div>', 'css' => ''],
            'classic' => [
                'name' => 'Classique',
                'html' => '<section class="lp-hero"><h1 class="lp-title">Découvrez ce produit</h1><p class="lp-intro">Présentez ses principaux avantages.</p><p><a class="lp-cta" href="#aydra-order-form">Voir les options</a></p></section><section class="lp-details"><h2 class="lp-heading">Les détails utiles</h2><p class="lp-copy">Ajoutez vos informations et vos arguments.</p></section><div data-aydra-product-form></div>',
                'css' => ".lp-hero{max-width:48rem;margin:0 auto 2rem;text-align:center}\n.lp-title{font-size:2rem;font-weight:700;color:#172554}\n.lp-details{max-width:48rem;margin:0 auto}\n.lp-cta{display:inline-block;background-color:#172554;color:#ffffff;padding:0.8rem 1.5rem;border-radius:0.75rem;text-decoration:none}",
            ],
            'editorial' => [
                'name' => 'Éditorial',
                'html' => '<section class="lp-story"><p class="lp-kicker">Une sélection AYDRA</p><h1 class="lp-title">Votre histoire commence ici</h1><p class="lp-copy">Présentez l’usage et les points forts du produit.</p></section><div data-aydra-product-form></div>',
                'css' => ".lp-story{max-width:48rem;margin:0 auto 2rem}\n.lp-kicker{color:#0f766e;font-weight:700}\n.lp-title{font-size:2rem;line-height:1.2}",
            ],
            'product' => [
                'name' => 'Focus produit',
                'html' => '<section class="lp-focus"><h1 class="lp-title">Un produit, vos usages</h1><ul class="lp-list"><li>Ajoutez un avantage concret</li><li>Ajoutez un détail utile</li><li>Ajoutez une information de livraison</li></ul></section><div data-aydra-product-form></div>',
                'css' => ".lp-focus{max-width:48rem;margin:0 auto 2rem;padding:1rem}\n.lp-title{font-size:1.75rem;font-weight:700}\n.lp-list{padding:1rem 0 1rem 1.5rem}",
            ],
        ];
    }
}
