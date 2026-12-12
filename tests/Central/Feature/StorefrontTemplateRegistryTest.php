<?php

use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function withStorefrontTemplateFixture(Closure $callback): void
{
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aydra-template-fixture-'.Str::uuid();
    File::copyDirectory(resource_path('storefront'), $root);
    try {
        $callback($root);
    } finally {
        $resolved = realpath($root);
        $parent = realpath(sys_get_temp_dir());
        if ($resolved !== false && $parent !== false && dirname($resolved) === $parent
            && str_starts_with(basename($resolved), 'aydra-template-fixture-')) {
            File::deleteDirectory($resolved);
        }
    }
}

it('loads the classic template of each storefront family', function (): void {
    $registry = app(TemplateRegistry::class);
    foreach (['header', 'footer', 'home', 'category'] as $family) {
        expect($registry->resolve($family, 'classic')['family'])->toBe($family)
            ->and($registry->forDisplay($family, 'missing')['id'])->toBe('classic');
    }
});

it('rejects unknown templates when selecting them', function (): void {
    expect(fn () => app(TemplateRegistry::class)->resolve('home', 'missing'))
        ->toThrow(ValidationException::class);
});

it('rejects template data that violates the common or family schema', function (string $case): void {
    $template = json_decode(file_get_contents(resource_path('storefront/templates/home/classic.json')), true, 32, JSON_THROW_ON_ERROR);
    $common = json_decode(file_get_contents(resource_path('storefront/schemas/common.schema.json')), true, 32, JSON_THROW_ON_ERROR);
    $family = json_decode(file_get_contents(resource_path('storefront/schemas/home.schema.json')), true, 32, JSON_THROW_ON_ERROR);
    match ($case) {
        'family' => $template['family'] = 'header',
        'version' => $template['schema_version'] = 99,
        'unknown' => $template['html'] = '<script>',
        'section' => $template['sections'][0] = 'php',
        'style' => $template['style']['colour'] = 'url(javascript:alert(1))',
    };
    $validate = new ReflectionMethod(TemplateRegistry::class, 'validateSchema');
    $registry = app(TemplateRegistry::class);
    expect(function () use ($validate, $registry, $template, $common, $family): void {
        $validate->invoke($registry, $template, $common);
        $validate->invoke($registry, $template, $family);
    })->toThrow(ValidationException::class);
})->with(['family', 'version', 'unknown', 'section', 'style']);

it('refuses unsupported schema keywords and external references', function (array $schema): void {
    $check = new ReflectionMethod(TemplateRegistry::class, 'assertSupportedSchema');
    expect(fn () => $check->invoke(app(TemplateRegistry::class), $schema))->toThrow(ValidationException::class);
})->with([
    [['$ref' => 'https://example.com/schema.json']],
    [['properties' => ['style' => ['allOf' => []]]]],
]);

it('discovers new designs independently in every family', function (string $family, string $directory): void {
    withStorefrontTemplateFixture(function (string $root) use ($family, $directory): void {
        $path = $root.'/templates/'.$directory.'/classic.json';
        $candidate = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $candidate['id'] = 'fixture';
        file_put_contents($root.'/templates/'.$directory.'/fixture.json', json_encode($candidate, JSON_THROW_ON_ERROR));
        expect((new TemplateRegistry($root))->resolve($family, 'fixture')['id'])->toBe('fixture');
    });
})->with([['header', 'headers'], ['footer', 'footers'], ['home', 'home'], ['category', 'categories']]);

it('rejects malformed, missing or unsafe template fixtures', function (string $case): void {
    withStorefrontTemplateFixture(function (string $root) use ($case): void {
        $path = $root.'/templates/home/classic.json';
        $template = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if ($case === 'missing') {
            unlink($path);
        } elseif ($case === 'empty' || $case === 'malformed') {
            file_put_contents($path, $case === 'empty' ? '' : '{');
        } elseif ($case === 'duplicate') {
            copy($path, $root.'/templates/home/duplicate.json');
        } else {
            match ($case) {
                'family' => $template['family'] = 'header',
                'version' => $template['schema_version'] = 2,
                'unknown' => $template['html'] = '<script>alert(1)</script>',
                'limit' => $template['version'] = 10000,
                'section' => $template['sections'][0] = 'arbitrary',
                'css' => $template['style']['colour'] = 'url(javascript:alert(1))',
                'path' => $template['thumbnail'] = '../../secret',
                'classic-disabled' => $template['enabled'] = false,
            };
            file_put_contents($path, json_encode($template, JSON_THROW_ON_ERROR));
        }
        expect(fn () => (new TemplateRegistry($root))->forFamily('home'))->toThrow(ValidationException::class);
    });
})->with(['missing', 'empty', 'malformed', 'duplicate', 'family', 'version', 'unknown', 'limit', 'section', 'css', 'path', 'classic-disabled']);

it('hides a disabled fixture and falls back to classic', function (): void {
    withStorefrontTemplateFixture(function (string $root): void {
        $path = $root.'/templates/home/classic.json';
        $template = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $template['id'] = 'disabled';
        $template['enabled'] = false;
        file_put_contents($root.'/templates/home/disabled.json', json_encode($template, JSON_THROW_ON_ERROR));
        $registry = new TemplateRegistry($root);
        expect(array_column($registry->forFamily('home'), 'id'))->not->toContain('disabled')
            ->and($registry->forDisplay('home', 'disabled')['id'])->toBe('classic');
        expect(fn () => $registry->resolve('home', 'disabled'))->toThrow(ValidationException::class);
    });
});

it('isolates thumbnails with the same identifier by family', function (): void {
    withStorefrontTemplateFixture(function (string $root): void {
        $originalPublic = app()->publicPath();
        $public = $root.'/public';
        File::makeDirectory($public.'/images/storefront/templates/headers', 0755, true);
        file_put_contents($public.'/images/storefront/templates/headers/classic.webp', 'fixture');
        foreach (['headers', 'categories'] as $family) {
            $path = $root.'/templates/'.$family.'/classic.json';
            $template = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            $template['thumbnail'] = true;
            file_put_contents($path, json_encode($template, JSON_THROW_ON_ERROR));
        }
        try {
            app()->usePublicPath($public);
            $registry = new TemplateRegistry($root);
            expect($registry->resolve('header', 'classic')['thumbnail'])->toBe('images/storefront/templates/headers/classic.webp')
                ->and($registry->resolve('category', 'classic')['thumbnail'])->toBe('images/storefront/classic.svg');
        } finally {
            app()->usePublicPath($originalPublic);
        }
    });
});

it('changes the layout without changing the page content', function (): void {
    $template = app(TemplateRegistry::class)->resolve('home', 'classic');
    $data = ['profile' => ['shop_name' => 'Boutique'], 'title' => 'Titre', 'body' => 'Texte', 'images' => []];
    $first = view('storefront.templates.render', compact('template', 'data'))->render();
    $template['sections'] = ['body', 'title', 'images'];
    $template['style']['alignment'] = 'center';
    $second = view('storefront.templates.render', compact('template', 'data'))->render();
    expect(strpos($first, 'Titre'))->toBeLessThan(strpos($first, 'Texte'))
        ->and(strpos($second, 'Texte'))->toBeLessThan(strpos($second, 'Titre'))
        ->and($second)->toContain('text-center', 'Titre', 'Texte');
});

it('escapes merchant content in the shared renderer', function (): void {
    $template = app(TemplateRegistry::class)->resolve('home', 'classic');
    $data = ['profile' => ['shop_name' => 'Boutique'], 'title' => '<script>alert(1)</script>', 'body' => null, 'images' => []];
    $rendered = view('storefront.templates.render', compact('template', 'data'))->render();
    expect($rendered)->toContain('&lt;script&gt;')->not->toContain('<script>alert(1)</script>');
});
