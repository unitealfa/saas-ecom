<?php

use App\Models\Tenant\Storefront\ContentPage;
use App\Services\Tenant\Storefront\LandingPageMarkup;
use Illuminate\Validation\ValidationException;

it('renders isolated custom marketing markup and only the official order link', function (): void {
    $page = new ContentPage;
    $markup = app(LandingPageMarkup::class);
    $content = [
        'template' => 'blank',
        'html' => '<section class="lp-hero"><a href="#aydra-order-form">Commander</a></section>'.LandingPageMarkup::FORM_SNIPPET,
        'css' => '.lp-hero{display:grid;gap:1rem}@media (max-width:600px){.lp-hero{display:block}}',
    ];
    $page->forceFill(['content' => $markup->validate($content, $page)]);
    $segments = $markup->segments($page);
    expect($segments['before'])->toContain('href="#aydra-order-form"')
        ->and($segments['before'])->not->toContain('data-aydra-product-form')
        ->and($segments['after'])->toBe('')
        ->and($segments['css'])->toContain('.aydra-landing-content .lp-hero{display:grid')
        ->and($segments['css'])->toContain('@media (max-width:600px){.aydra-landing-content .lp-hero{display:block}}')
        ->and($page->content['css'])->not->toContain('.aydra-landing-content');
});

it('rejects active merchant content, external links and altered form placeholders', function (): void {
    $markup = app(LandingPageMarkup::class);
    $page = new ContentPage;
    foreach ([
        '<script>alert(1)</script>'.LandingPageMarkup::FORM_SNIPPET,
        '<form action="/external"></form>'.LandingPageMarkup::FORM_SNIPPET,
        '<iframe src="https://example.test"></iframe>'.LandingPageMarkup::FORM_SNIPPET,
        '<a href="https://example.test">Buy</a>'.LandingPageMarkup::FORM_SNIPPET,
        '<a href="/other-order">Buy</a>'.LandingPageMarkup::FORM_SNIPPET,
        '<a href="#another">Buy</a>'.LandingPageMarkup::FORM_SNIPPET,
        '<a onclick="alert(1)" href="#aydra-order-form">Buy</a>'.LandingPageMarkup::FORM_SNIPPET,
        '<div id="aydra-order-form"></div>'.LandingPageMarkup::FORM_SNIPPET,
        '<div data-aydra-product-form="fake"></div>',
        '<div data-aydra-product-form><span></span></div>',
        LandingPageMarkup::FORM_SNIPPET.LandingPageMarkup::FORM_SNIPPET,
        '<section>'.LandingPageMarkup::FORM_SNIPPET.'</section>',
    ] as $html) {
        expect(fn () => $markup->validate(['template' => 'blank', 'html' => $html, 'css' => ''], $page))
            ->toThrow(ValidationException::class);
    }
    foreach ([
        '#aydra-order-form{display:none}',
        '.lp-cover{position:fixed}',
        '.lp-cover{background-image:url(https://example.test)}',
        '.lp-cover{color:red!important}',
        '@media (max-width:600px){body{display:none}}',
        '@import "https://example.test/style.css";',
    ] as $css) {
        expect(fn () => $markup->validate(['template' => 'blank', 'html' => LandingPageMarkup::FORM_SNIPPET, 'css' => $css], $page))
            ->toThrow(ValidationException::class);
    }
});

it('renders historical landing links safely without modifying their stored content', function (): void {
    $page = new ContentPage;
    $content = ['template' => 'blank', 'html' => '<a href="https://example.test">Old link</a>'.LandingPageMarkup::FORM_SNIPPET, 'css' => ''];
    $page->forceFill(['content' => $content]);
    $segments = app(LandingPageMarkup::class)->segments($page);
    expect($segments['before'])->toContain('Old link')->not->toContain('href=')
        ->and($page->content)->toBe($content);
});
