<?php

namespace App\Services\Tenant\Storefront;

use Illuminate\Validation\ValidationException;
use JsonException;

final class TemplateRegistry
{
    private const array FAMILIES = [
        'header' => 'headers',
        'footer' => 'footers',
        'home' => 'home',
        'category' => 'categories',
        'cart' => 'carts',
    ];

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $loaded = [];

    public function __construct(private readonly ?string $testRoot = null)
    {
        if ($testRoot !== null && ! app()->environment('testing')) {
            throw new \LogicException('Un répertoire de test exige APP_ENV=testing.');
        }
    }

    /** @return array<string, mixed> */
    public function resolve(string $family, string $id): array
    {
        $template = $this->load($family)[$id] ?? null;
        if ($template === null || ! $template['enabled']) {
            throw ValidationException::withMessages(['template' => 'Template non disponible pour cette famille.']);
        }

        return $template;
    }

    /** @return array<string, mixed> */
    public function forDisplay(string $family, string $id): array
    {
        $templates = $this->load($family);
        $template = $templates[$id] ?? null;

        return $template !== null && $template['enabled'] ? $template : $this->resolve($family, 'classic');
    }

    /** @return list<array<string, mixed>> */
    public function forFamily(string $family): array
    {
        return array_values(array_filter($this->load($family), fn (array $template): bool => $template['enabled']));
    }

    /** @return array<string, array<string, mixed>> */
    private function load(string $family): array
    {
        if (! isset(self::FAMILIES[$family])) {
            throw ValidationException::withMessages(['template' => 'Famille de templates inconnue.']);
        }
        $cacheKey = ($this->testRoot ?? resource_path('storefront')).'|'.$family;
        if (isset(self::$loaded[$cacheKey])) {
            return self::$loaded[$cacheKey];
        }

        $directory = self::FAMILIES[$family];
        $commonSchema = $this->schema('common');
        $familySchema = $this->schema($family);
        $files = glob($this->root().'/templates/'.$directory.'/*.json');
        if ($files === false) {
            throw ValidationException::withMessages(['template' => 'Lecture des templates impossible.']);
        }
        $result = [];
        foreach ($files as $file) {
            if (is_link($file) || ! is_file($file) || filesize($file) > 32768) {
                throw ValidationException::withMessages(['template' => 'Fichier de template invalide.']);
            }
            try {
                $content = file_get_contents($file);
                $data = is_string($content) ? json_decode($content, true, 32, JSON_THROW_ON_ERROR) : null;
            } catch (JsonException) {
                $data = null;
            }
            $this->validateSchema($data, $commonSchema);
            $this->validateSchema($data, $familySchema);
            $validated = $data;
            if (isset($result[$validated['id']])) {
                throw ValidationException::withMessages(['template' => 'Identifiant de template en double.']);
            }
            $validated['view'] = 'storefront.templates.render';
            $thumbnail = 'images/storefront/templates/'.$directory.'/'.$validated['id'].'.webp';
            $root = realpath(public_path('images/storefront/templates/'.$directory));
            $path = ! empty($validated['thumbnail']) ? realpath(public_path($thumbnail)) : false;
            $validated['thumbnail'] = $root !== false && $path !== false && is_file($path)
                && str_starts_with($path, $root.DIRECTORY_SEPARATOR) ? $thumbnail : 'images/storefront/classic.svg';
            $result[$validated['id']] = $validated;
        }
        if (! isset($result['classic']) || ! $result['classic']['enabled']) {
            throw ValidationException::withMessages(['template' => 'Le template Classique est indisponible.']);
        }

        return self::$loaded[$cacheKey] = $result;
    }

    /** @return array<string, mixed> */
    private function schema(string $name): array
    {
        try {
            $path = $this->root().'/schemas/'.$name.'.schema.json';
            $contents = is_file($path) && ! is_link($path) ? file_get_contents($path) : false;
            $schema = is_string($contents) ? json_decode($contents, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $schema = null;
        }
        if (! is_array($schema)) {
            throw ValidationException::withMessages(['template' => 'Schéma de template indisponible.']);
        }
        $this->assertSupportedSchema($schema);

        return $schema;
    }

    private function root(): string
    {
        return $this->testRoot ?? resource_path('storefront');
    }

    /** @param array<string, mixed> $schema */
    private function assertSupportedSchema(array $schema): void
    {
        $supported = ['$schema', 'type', 'const', 'enum', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum',
            'required', 'properties', 'additionalProperties', 'minItems', 'maxItems', 'uniqueItems', 'items'];
        if (array_diff(array_keys($schema), $supported) !== []
            || (array_key_exists('$schema', $schema) && $schema['$schema'] !== 'https://json-schema.org/draft/2020-12/schema')) {
            throw ValidationException::withMessages(['template' => 'Mot-clé ou référence de schéma non pris en charge.']);
        }
        $type = $schema['type'] ?? null;
        if ((array_key_exists('type', $schema) && ! in_array($type, ['object', 'array', 'string', 'integer', 'boolean'], true))
            || (array_key_exists('enum', $schema) && (! is_array($schema['enum']) || ! array_is_list($schema['enum']) || $schema['enum'] === []))
            || (array_key_exists('required', $schema) && (! is_array($schema['required']) || ! array_is_list($schema['required']) || count(array_filter($schema['required'], 'is_string')) !== count($schema['required'])))
            || (array_key_exists('additionalProperties', $schema) && ! is_bool($schema['additionalProperties']))
            || (array_key_exists('uniqueItems', $schema) && ! is_bool($schema['uniqueItems']))) {
            throw ValidationException::withMessages(['template' => 'Schéma de template invalide.']);
        }
        foreach (['object' => ['required', 'properties', 'additionalProperties'], 'array' => ['items', 'minItems', 'maxItems', 'uniqueItems'],
            'string' => ['minLength', 'maxLength', 'pattern'], 'integer' => ['minimum', 'maximum']] as $expectedType => $keywords) {
            foreach ($keywords as $keyword) {
                if (array_key_exists($keyword, $schema) && $type !== $expectedType) {
                    throw ValidationException::withMessages(['template' => 'Mot-clé incompatible avec le type du schéma.']);
                }
            }
        }
        foreach (['minLength', 'maxLength', 'minItems', 'maxItems', 'minimum', 'maximum'] as $keyword) {
            if (array_key_exists($keyword, $schema) && (! is_int($schema[$keyword]) || $schema[$keyword] < 0)) {
                throw ValidationException::withMessages(['template' => 'Limite de schéma invalide.']);
            }
        }
        if (array_key_exists('pattern', $schema) && (! is_string($schema['pattern']) || str_contains($schema['pattern'], '~'))) {
            throw ValidationException::withMessages(['template' => 'Expression de schéma invalide.']);
        }
        foreach (['properties', 'items'] as $keyword) {
            if (! array_key_exists($keyword, $schema)) {
                continue;
            }
            if (! is_array($schema[$keyword])) {
                throw ValidationException::withMessages(['template' => 'Schéma de template invalide.']);
            }
            $children = $keyword === 'properties' ? $schema[$keyword] : [$schema[$keyword]];
            foreach ($children as $child) {
                if (! is_array($child)) {
                    throw ValidationException::withMessages(['template' => 'Schéma de template invalide.']);
                }
                $this->assertSupportedSchema($child);
            }
        }
    }

    /** @param array<string, mixed> $schema */
    private function validateSchema(mixed $value, array $schema): void
    {
        $valid = match ($schema['type'] ?? null) {
            'object' => is_array($value) && (! array_is_list($value) || $value === []),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            null => true,
            default => false,
        };
        if (! $valid || (array_key_exists('const', $schema) && $value !== $schema['const'])
            || (isset($schema['enum']) && ! in_array($value, $schema['enum'], true))) {
            throw ValidationException::withMessages(['template' => 'Le template ne respecte pas son schéma.']);
        }
        if (is_string($value) && ((isset($schema['minLength']) && mb_strlen($value) < $schema['minLength'])
            || (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength'])
            || (isset($schema['pattern']) && preg_match('~'.$schema['pattern'].'~D', $value) !== 1))) {
            throw ValidationException::withMessages(['template' => 'Chaîne de template invalide.']);
        }
        if (is_int($value) && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
            throw ValidationException::withMessages(['template' => 'Valeur de template hors limites.']);
        }
        if (($schema['type'] ?? null) === 'array') {
            if ((isset($schema['minItems']) && count($value) < $schema['minItems'])
                || (isset($schema['maxItems']) && count($value) > $schema['maxItems'])
                || (! empty($schema['uniqueItems']) && count(array_unique($value, SORT_REGULAR)) !== count($value))) {
                throw ValidationException::withMessages(['template' => 'Sections de template invalides.']);
            }
            foreach ($value as $item) {
                $this->validateSchema($item, $schema['items'] ?? []);
            }
        }
        if (($schema['type'] ?? null) === 'object') {
            $properties = $schema['properties'] ?? [];
            if (array_diff($schema['required'] ?? [], array_keys($value)) !== []
                || (($schema['additionalProperties'] ?? true) === false && array_diff(array_keys($value), array_keys($properties)) !== [])) {
                throw ValidationException::withMessages(['template' => 'Propriétés de template invalides.']);
            }
            foreach ($properties as $key => $property) {
                if (array_key_exists($key, $value)) {
                    $this->validateSchema($value[$key], $property);
                }
            }
        }
    }
}
