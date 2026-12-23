<?php

use App\Models\Tenant\Storefront\ContentPage;
use App\Services\Tenant\Storefront\LandingOrderLayout;
use App\Services\Tenant\Storefront\LandingPageMarkup;
use Illuminate\Validation\ValidationException;

it('stores the validated custom layout and scopes its CSS separately from the landing', function (): void {
    $markup = app(LandingPageMarkup::class);
    $page = new ContentPage;
    $legacy = ['template' => 'blank', 'html' => LandingPageMarkup::FORM_SNIPPET, 'css' => '.lp-title{color:#123}'];
    $page->forceFill(['content' => $legacy]);
    expect($markup->segments($page)['form_html'])->toBe('');
    $content = $legacy + ['form_html' => LandingOrderLayout::exampleHtml(), 'form_css' => LandingOrderLayout::exampleCss()];
    $validated = $markup->validate($content, $page);
    expect($validated['form_html'])->toContain('data-aydra-lines', 'data-aydra-contact')
        ->and($validated['form_css'])->not->toContain('.aydra-order-custom');
    $page->forceFill(['content' => $legacy + ['draft' => ['content' => $validated]]]);
    expect($markup->segments($page)['form_html'])->toBe('')
        ->and($markup->segments($page, true)['form_css'])->toContain('.aydra-order-custom .lp-checkout')
        ->and($markup->segments($page, true)['css'])->toContain('.aydra-landing-content .lp-title')
        ->and($markup->validate($legacy, $page)['form_html'])->toBe($validated['form_html']);
    $page->forceFill(['content' => $validated]);
    expect($markup->segments($page)['form_html'])->toContain('data-aydra-submit')
        ->and($markup->validate($legacy + ['form_html' => '', 'form_css' => ''], $page))->not->toHaveKey('form_html');
});

it('rejects active markup and missing, altered, duplicated or misplaced required order slots', function (): void {
    $layout = new LandingOrderLayout;
    $html = LandingOrderLayout::exampleHtml();
    foreach ([
        str_replace('<div data-aydra-price></div>', '', $html),
        str_replace('<div data-aydra-phone></div>', '', $html),
        str_replace('<div data-aydra-customization></div>', '', $html),
        str_replace('<div data-aydra-quantity></div>', '<div data-aydra-quantity>2</div>', $html),
        str_replace('<div data-aydra-price></div>', '<div data-aydra-price="fake"></div>', $html),
        str_replace('<div data-aydra-price></div>', '<div data-aydra-price data-aydra-stock></div>', $html),
        str_replace('<div data-aydra-price></div>', '<div data-aydra-price onclick="alert(1)"></div>', $html),
        str_replace('<div data-aydra-price></div>', '<div data-aydra-price data-aydra-label="0 DZD"></div>', $html),
        str_replace('<div data-aydra-phone></div>', '<p><div data-aydra-phone></div></p>', $html).'<div data-aydra-phone></div>',
        str_replace('<div data-aydra-price></div>', '', $html).'<div data-aydra-price></div>',
        $html.'<div data-aydra-submit></div>',
        $html.'<div data-order-submit></div>',
        $html.'<script>alert(1)</script>',
        $html.'<form action="https://example.test"></form>',
        $html.'<input name="phone">',
        $html.'<img src="https://example.test/spy">',
        $html.'<a href="https://example.test">Link</a>',
        $html.'<div style="display:none"></div>',
        $html.'<svg onload="alert(1)"></svg>',
        $html.'<!-- comment -->',
        '</body>'.$html,
    ] as $invalid) {
        expect(fn () => $layout->validate($invalid))->toThrow(ValidationException::class);
    }
    $markup = app(LandingPageMarkup::class);
    $page = new ContentPage;
    $content = ['template' => 'blank', 'html' => LandingPageMarkup::FORM_SNIPPET, 'form_html' => $html];
    foreach ([
        '.lp-order-field{display:none}', '.lp-order-field{display:contents}', '.lp-order-input{font-size:0.0px}',
        '.lp-order-field{margin:-40px}', '.lp-order-input{position:fixed}', '.lp-order-input{color:transparent}',
        '.lp-order-input{background-image:url(https://example.test)}', 'body{color:red}',
        '.lp-order-input{color:red!important}', '@media (max-width:600px){.lp-order-input{display:none}}',
    ] as $css) {
        expect(fn () => $markup->validate($content + ['form_css' => $css], $page))->toThrow(ValidationException::class);
    }
    expect(fn () => $markup->validate(['template' => 'blank', 'html' => LandingPageMarkup::FORM_SNIPPET, 'form_css' => '.lp-x{color:red}'], $page))
        ->toThrow(ValidationException::class);
});

it('renders real inputs, quantity, variant choices and prices with optional promotion display', function (): void {
    $v = ['uuid' => 'variant-1', 'label' => 'Bleu', 'option_values' => ['color' => 'blue'], 'price' => '1000.00',
        'base_price' => '2000.00', 'available_stock' => 3,
        'promotion' => ['discount_percentage' => '50.00', 'discount_amount' => '1000.00', 'label' => 'Promo']];
    $form = [
        'product' => ['variants' => [$v], 'currency' => 'DZD', 'quote_url' => '/products/quote',
            'allows_customization' => true, 'customization_instructions' => 'Indiquer le texte.',
            'options' => [['uuid' => 'color', 'name' => 'Couleur', 'display_type' => 1, 'values' => [['uuid' => 'blue', 'name' => 'Bleu']]]]],
        'max_lines' => 4, 'max_quantity' => 2147483647,
        'geography' => ['provinces' => [['uuid' => 'province', 'name_fr' => 'Alger']],
            'municipalities' => ['province' => [['uuid' => 'municipality', 'name_fr' => 'Hydra']]]],
    ];
    $standard = view('storefront.components.order-preparation', ['orderForm' => $form, 'landingPage' => true])->render();
    $layout = new LandingOrderLayout;
    $html = str_replace(
        ['<div data-aydra-old-price></div>', '<div data-aydra-promotion></div>', '<div data-aydra-address></div>', '<div data-aydra-phone></div>', 'data-aydra-label="Commander"'],
        ['', '', '', '<div class="lp-my-phone" data-aydra-phone data-aydra-label="Votre téléphone"></div>', 'data-aydra-label="Valider ma sélection"'],
        LandingOrderLayout::exampleHtml(),
    );
    $custom = $layout->render($html, $standard);
    $doc = new DOMDocument;
    $old = libxml_use_internal_errors(true);
    try {
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$custom.'</body>', LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($old);
    }
    $xpath = new DOMXPath($doc);
    foreach (['data-order-preparation', 'data-order-lines', 'data-order-line', 'data-public-price', 'data-line-title',
        'data-option-axis', 'data-variant-label', 'data-option-status', 'data-stock-status', 'data-price', 'data-quantity',
        'data-subtotal', 'data-quote-status', 'data-customization', 'data-remove-line', 'data-add-line',
        'data-order-total-row', 'data-order-total', 'data-contact-fields', 'data-province', 'data-municipality', 'data-order-submit'] as $attribute) {
        expect($xpath->query('//*[@'.$attribute.']')->length)->toBe(1);
    }
    expect($xpath->query('//*[@data-order-lines]/*')->length)->toBe(1)
        ->and($xpath->query('//*[@data-contact-fields and @disabled]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-order-submit and @disabled and @type="button"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-contact="phone" and @required and not(@name)]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-contact="first_name" and @required]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-contact="last_name" and @required]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-province and @required]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-municipality and @required]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-customization and @required]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-old-price or @data-promotion-box or @data-contact="address"]')->length)->toBe(0)
        ->and($xpath->query('//form')->length)->toBe(0)
        ->and($xpath->query('//*[@data-price]')->item(0)->textContent)->toBe('1000.00 DZD')
        ->and($xpath->query('//*[@data-order-submit]')->item(0)->textContent)->toBe('Valider ma sélection')
        ->and($xpath->query('//*[@data-contact="phone"]/parent::label')->item(0)->textContent)->toContain('Votre téléphone *')
        ->and($custom)->toContain('Indiquer le texte.', 'lp-my-phone', 'lp-order-input');
    $json = json_decode($xpath->query('//*[@data-order-preparation]')->item(0)->getAttribute('data-product-selection'), true, flags: JSON_THROW_ON_ERROR);
    expect($json['variants'][0]['price'])->toBe('1000.00')->and($json['municipalities']['province'][0]['name_fr'])->toBe('Hydra');
    $withPromo = $layout->render(LandingOrderLayout::exampleHtml(), $standard);
    expect($withPromo)->toContain('data-old-price', 'data-promotion-box', 'data-promotion-saving', '2000.00 DZD');
    $form['product']['allows_customization'] = false;
    $form['product']['options'] = [];
    $form['product']['variants'][0]['option_values'] = [];
    $single = view('storefront.components.order-preparation', ['orderForm' => $form, 'landingPage' => true])->render();
    expect($layout->render(LandingOrderLayout::exampleHtml(), $single))->not->toContain('data-customization');
});


it('validates the unified editor and rejects invalid embedded slots', function (): void {
    $markup = app(LandingPageMarkup::class);
    $page = new ContentPage;
    $form = LandingOrderLayout::exampleHtml();
    $content = ['template' => 'blank', 'html' => '<div data-aydra-product-form>'.$form.'</div>', 'css' => LandingOrderLayout::exampleCss()];
    $safe = $markup->validate($content, $page);
    expect($safe['form_html'])->toContain('data-aydra-submit');
    expect($safe['form_css'])->toBe($safe['css']);
    $page->forceFill(['content' => $safe]);
    $editor = LandingPageMarkup::editorContent($safe);
    expect($editor['html'])->toContain('data-aydra-product-form', 'data-aydra-submit');
    expect($editor['css'])->toBe($safe['css']);
    foreach ([str_replace('<div data-aydra-phone></div>', '', $form), $form.'<div data-aydra-submit></div>', $form.'<input name="phone">', $form.'<div data-aydra-fake></div>'] as $bad) {
        expect(fn () => $markup->validate(array_replace($content, ['html' => '<div data-aydra-product-form>'.$bad.'</div>']), $page))->toThrow(ValidationException::class);
    }
    expect(fn () => $markup->validate(array_replace($content, ['css' => '.lp-order-field{display:none}']), $page))->toThrow(ValidationException::class);
});
