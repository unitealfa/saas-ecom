<?php

namespace App\Services\Tenant\Storefront;

use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Storefront\ContentPage;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Validation\ValidationException;

final class LandingPageMarkup
{
    public const string FORM_SNIPPET = '<div data-aydra-product-form></div>';

    public const string FORM_ANCHOR = '#aydra-order-form';

    private const array TAGS = ['a', 'article', 'b', 'blockquote', 'br', 'div', 'em', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'img', 'li', 'ol', 'p', 'section', 'small', 'span', 'strong', 'ul'];

    private const array ATTRIBUTES = ['alt', 'aria-label', 'class', 'href', 'src', 'title'];

    private const array CSS_PROPERTIES = [
        'align-content', 'align-items', 'align-self', 'aspect-ratio', 'background-color', 'background-image',
        'border', 'border-bottom', 'border-color', 'border-radius', 'border-style', 'border-top', 'border-width',
        'box-shadow', 'box-sizing', 'color', 'column-gap', 'display', 'flex', 'flex-basis', 'flex-direction',
        'flex-grow', 'flex-shrink', 'flex-wrap', 'font-size', 'font-style', 'font-weight', 'gap',
        'grid-auto-flow', 'grid-template-columns', 'grid-template-rows', 'height', 'justify-content',
        'justify-items', 'justify-self', 'letter-spacing', 'line-height', 'list-style-type', 'margin',
        'margin-bottom', 'margin-left', 'margin-right', 'margin-top', 'max-height', 'max-width', 'min-height',
        'min-width', 'object-fit', 'object-position', 'overflow-wrap', 'padding', 'padding-bottom',
        'padding-left', 'padding-right', 'padding-top', 'row-gap', 'text-align', 'text-decoration',
        'text-transform', 'width', 'word-break',
    ];

    private const array TEMPLATES = ['blank', 'classic', 'editorial', 'product'];

    /** Convert legacy split storage into the two editor fields, without writing to the database. */
    public static function editorContent(array $content): array
    {
        $form = $content['form_html'] ?? '';
        if (is_string($form) && trim($form) !== '') {
            $content['html'] = preg_replace_callback('~<div data-aydra-product-form(?:="")?></div>~',
                static fn () => '<div data-aydra-product-form>'.$form.'</div>', $content['html'], 1);
            $pageCss = $content['css'] ?? '';
            $formCss = $content['form_css'] ?? '';
            $content['css'] = trim($pageCss) === trim($formCss) ? $pageCss : trim($pageCss."\n".$formCss);
        }
        return $content;
    }

    /** Split a unified editor submission before the existing independent validators run. */
    private function splitUnified(array $content): array
    {
        $html = $content['html'] ?? null;
        if (! is_string($html) || strlen($html) > 100_000) {
            return $content;
        }
        if (preg_match('/<\s*[!?]/', $html)) {
            throw ValidationException::withMessages(['html' => 'Instructions et commentaires HTML interdits.']);
        }
        preg_match_all('/<\/?\s*([a-zA-Z][a-zA-Z0-9:-]*)\b/', $html, $tags);
        foreach ($tags[1] as $tag) {
            if (! in_array(strtolower($tag), self::TAGS, true)) {
                throw ValidationException::withMessages(['html' => 'Balise HTML interdite.']);
            }
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $body = $document->getElementsByTagName('body')->item(0);
        $markers = (new DOMXPath($document))->query('//*[@data-aydra-product-form]');
        $marker = $markers === false ? null : $markers->item(0);
        if (! $loaded || ! $body instanceof DOMElement || $markers === false || $markers->length !== 1
            || ! $marker instanceof DOMElement || $marker->parentNode !== $body || $marker->tagName !== 'div'
            || $marker->attributes->length !== 1 || $marker->getAttribute('data-aydra-product-form') !== '') {
            throw ValidationException::withMessages(['html' => 'Un seul conteneur officiel AYDRA est requis, au niveau racine.']);
        }
        if (! $marker->hasChildNodes()) {
            return $content;
        }
        if (trim($content['form_html'] ?? '') !== '' || trim($content['form_css'] ?? '') !== '') {
            throw ValidationException::withMessages(['html' => 'Ne mélangez pas les anciens champs et le formulaire intégré.']);
        }
        $form = '';
        foreach ($marker->childNodes as $child) {
            $form .= $document->saveHTML($child);
        }
        $content['form_html'] = (new LandingOrderLayout)->validate($form);
        $content['form_css'] = $content['css'] ?? '';
        while ($marker->firstChild !== null) {
            $marker->removeChild($marker->firstChild);
        }
        $content['html'] = '';
        foreach ($body->childNodes as $child) {
            $content['html'] .= $document->saveHTML($child);
        }
        return $content;
    }

    /** @return array{template: string, html: string, css: string, form_html?: string, form_css?: string} */
    public function validate(array $content, ContentPage $page): array
    {
        $content = $this->splitUnified($content);
        // Older editing clients do not send these optional fields.
        $previous = $page->content['draft']['content'] ?? $page->content ?? [];
        foreach (['form_html', 'form_css'] as $key) {
            if (! array_key_exists($key, $content) && isset($previous[$key])) {
                $content[$key] = $previous[$key];
            }
        }

        return $this->validateContent($content, $page, false);
    }

    /** @return array{template: string, html: string, css: string, form_html?: string, form_css?: string} */
    private function validateContent(array $content, ContentPage $page, bool $rendering): array
    {
        if (array_diff(array_keys($content), ['template', 'html', 'css', 'form_html', 'form_css']) !== []
            || ! is_string($content['template'] ?? null) || ! in_array($content['template'], self::TEMPLATES, true)
            || ! is_string($content['html'] ?? null) || strlen($content['html']) > 100_000
            || ! is_string($content['css'] ?? '') || strlen($content['css'] ?? '') > 30_000
            || ! is_string($content['form_html'] ?? '') || strlen($content['form_html'] ?? '') > 100_000
            || ! is_string($content['form_css'] ?? '') || strlen($content['form_css'] ?? '') > 30_000) {
            throw ValidationException::withMessages(['content' => 'Le contenu de la page est invalide ou trop volumineux.']);
        }

        $safe = [
            'template' => $content['template'],
            'html' => $this->html($content['html'], $page, $rendering),
            'css' => $this->css($content['css'] ?? '', $rendering),
        ];
        $formHtml = $content['form_html'] ?? '';
        $formCss = $content['form_css'] ?? '';
        if (trim($formHtml) !== '') {
            $safe['form_html'] = (new LandingOrderLayout)->validate($formHtml);
            try {
                $safe['form_css'] = $this->css($formCss, $rendering, true);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'content.form_css' => implode(' ', array_merge(...array_values($exception->errors()))),
                ]);
            }
            if (! $rendering && strlen($safe['form_css']) > 30_000) {
                throw ValidationException::withMessages(['content.form_css' => 'Le CSS normalisé du formulaire est trop volumineux.']);
            }
        } elseif (trim($formCss) !== '') {
            throw ValidationException::withMessages(['content.form_css' => 'Ajoutez le HTML du formulaire avant son CSS.']);
        }

        return $safe;
    }

    /** @return array{before: string, after: string, css: string, form_html: string, form_css: string} */
    public function segments(ContentPage $page, bool $preview = false): array
    {
        $content = $preview && is_array($page->content['draft'] ?? null) ? $page->content['draft']['content'] : $page->content;
        if (! is_array($content)) {
            throw ValidationException::withMessages(['content' => 'Le contenu enregistré est invalide.']);
        }
        $safe = $this->validateContent([
            'template' => $content['template'] ?? null,
            'html' => $content['html'] ?? null,
            'css' => $content['css'] ?? '',
            'form_html' => $content['form_html'] ?? '',
            'form_css' => $content['form_css'] ?? '',
        ], $page, true);
        $html = $safe['html'];
        if (! is_string($html) || preg_match('~<div data-aydra-product-form(?:="")?></div>~', $html, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw ValidationException::withMessages(['html' => 'Le snippet AYDRA enregistré est invalide.']);
        }
        $offset = $match[0][1];

        return ['before' => substr($html, 0, $offset), 'after' => substr($html, $offset + strlen($match[0][0])), 'css' => $safe['css'],
            'form_html' => $safe['form_html'] ?? '', 'form_css' => $safe['form_css'] ?? ''];
    }

    private function html(string $html, ContentPage $page, bool $rendering): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded) {
            throw ValidationException::withMessages(['html' => 'Le HTML ne peut pas être analysé.']);
        }

        $body = $document->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            throw ValidationException::withMessages(['html' => 'Le document HTML est invalide.']);
        }
        $markers = (new DOMXPath($document))->query('//*[@data-aydra-product-form]');
        if ($markers === false || $markers->length !== 1 || $markers->item(0)?->parentNode !== $body
            || ! $markers->item(0) instanceof DOMElement || $markers->item(0)->attributes->length !== 1
            || $markers->item(0)->tagName !== 'div' || $markers->item(0)->getAttribute('data-aydra-product-form') !== ''
            || $markers->item(0)->hasChildNodes()) {
            throw ValidationException::withMessages(['html' => 'Le snippet AYDRA doit être unique, intact et placé entre les blocs de contenu.']);
        }

        $this->validateNodes($body, $page, $rendering);
        $result = '';
        foreach ($body->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    private function validateNodes(DOMNode $parent, ContentPage $page, bool $rendering): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement) {
                if (! in_array($node->tagName, self::TAGS, true)) {
                    throw ValidationException::withMessages(['html' => 'Cette balise HTML n’est pas autorisée.']);
                }
                // Preserve historical source verbatim in storage; only render official order links.
                if ($rendering && $node->hasAttribute('href')
                    && ($node->tagName !== 'a' || $node->getAttribute('href') !== self::FORM_ANCHOR)) {
                    $node->removeAttribute('href');
                }
                foreach ($node->attributes as $attribute) {
                    if ($node->hasAttribute('data-aydra-product-form') && $attribute->name === 'data-aydra-product-form') {
                        continue;
                    }
                    if (! in_array($attribute->name, self::ATTRIBUTES, true)) {
                        throw ValidationException::withMessages(['html' => 'Cet attribut HTML n’est pas autorisé.']);
                    }
                    if ($attribute->name === 'class') {
                        foreach (preg_split('/\s+/', trim($attribute->value)) ?: [] as $class) {
                            if (! preg_match('/\Alp-[a-z0-9_-]{1,48}\z/D', $class)) {
                                throw ValidationException::withMessages(['html' => 'Les classes doivent commencer par lp-.']);
                            }
                        }
                    } elseif ($attribute->name === 'href') {
                        if ($node->tagName !== 'a' || $attribute->value !== self::FORM_ANCHOR) {
                            throw ValidationException::withMessages(['html' => 'Les liens personnalisés doivent cibler le formulaire officiel #aydra-order-form.']);
                        }
                    } elseif ($attribute->name === 'src') {
                        if ($node->tagName !== 'img') {
                            throw ValidationException::withMessages(['html' => 'src réservé aux images.']);
                        }
                        if (! $rendering && str_starts_with($attribute->value, 'AYDRA_IMAGE_')) {
                            $attribute->value = $this->resolveImage($attribute->value, $page);
                        }
                        $this->assertPageImage($attribute->value, $page);
                    }
                }
                if ($node->tagName === 'img' && (! $node->hasAttribute('src') || ! $node->hasAttribute('alt'))) {
                    throw ValidationException::withMessages(['html' => 'Chaque image doit référencer une image AYDRA et avoir un texte alternatif.']);
                }
                $this->validateNodes($node, $page, $rendering);
            } elseif ($node->nodeType !== XML_TEXT_NODE) {
                throw ValidationException::withMessages(['html' => 'Les commentaires et contenus spéciaux ne sont pas autorisés.']);
            }
        }
    }

    public static function imageReference(ContentPage $page, Media $image): string
    {
        return 'AYDRA_IMAGE_'.hash_hmac('sha256', tenant()->uuid.'|'.$page->uuid.'|'.$image->uuid, (string) config('app.key'));
    }

    private function resolveImage(string $reference, ContentPage $page): string
    {
        if (! preg_match('/\AAYDRA_IMAGE_[a-f0-9]{64}\z/D', $reference) || ! tenancy()->initialized || ! $page->exists) {
            throw ValidationException::withMessages(['html' => 'Référence image AYDRA invalide.']);
        }
        foreach (Media::where('model_type', $page->getMorphClass())->where('model_id', $page->id)
            ->where('collection_name', 'landing-page')->cursor() as $image) {
            if (hash_equals(self::imageReference($page, $image), $reference)) {
                return '/_aydra/landing-media/'.$page->uuid.'/'.$image->uuid;
            }
        }
        throw ValidationException::withMessages(['html' => 'Référence image inconnue ou retirée.']);
    }

    private function assertPageImage(string $url, ContentPage $page): void
    {
        if (! preg_match('~\A/_aydra/landing-media/'.preg_quote((string) $page->uuid, '~').'/([a-f0-9-]{36})\z~D', $url, $matches)
            || ! Media::where('uuid', $matches[1])->where('model_type', $page->getMorphClass())->where('model_id', $page->id)
                ->where('collection_name', 'landing-page')->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['html' => 'Une image doit provenir de la bibliothèque de cette Landing Page.']);
        }
    }

    private function css(string $css, bool $rendering, bool $form = false): string
    {
        if (trim($css) === '') {
            return '';
        }
        if (preg_match('/(?:url|expression|var|attr|javascript|@import|!important|\\\\)/i', $css)) {
            throw ValidationException::withMessages(['css' => 'Le CSS contient une fonction ou une directive interdite.']);
        }

        $safe = [];
        $remaining = trim($css);
        while ($remaining !== '') {
            if (preg_match('/\A@media\s*\(\s*(min|max)-width\s*:\s*([0-9]{1,4})(px|em|rem)\s*\)\s*\{((?:[^{}]+\{[^{}]*\}\s*)+)\}/i', $remaining, $media) === 1) {
                $inside = $this->cssRules($media[4], $rendering, $form);
                $safe[] = '@media ('.strtolower($media[1]).'-width:'.$media[2].strtolower($media[3]).'){'.$inside.'}';
                $remaining = ltrim(substr($remaining, strlen($media[0])));
            } elseif (preg_match('/\A([^{}]+)\{([^{}]*)\}/', $remaining, $rule) === 1) {
                $safe[] = $this->cssRules($rule[0], $rendering, $form);
                $remaining = ltrim(substr($remaining, strlen($rule[0])));
            } else {
                throw ValidationException::withMessages(['css' => 'Le CSS doit contenir des règles complètes.']);
            }
        }

        return implode("\n", $safe);
    }

    private function cssRules(string $css, bool $rendering, bool $form): string
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        if ($rules === [] || trim(preg_replace('/([^{}]+)\{([^{}]*)\}/', '', $css) ?? $css) !== '') {
            throw ValidationException::withMessages(['css' => 'Le CSS doit contenir des règles complètes.']);
        }
        $safe = [];
        foreach ($rules as $rule) {
            $selector = trim($rule[1]);
            if (! preg_match('/\A\.lp-[a-z0-9_-]+(?:\s+\.lp-[a-z0-9_-]+)*\z/D', $selector)) {
                throw ValidationException::withMessages(['css' => 'Le CSS doit cibler uniquement les classes lp- de la page.']);
            }
            $declarations = [];
            foreach (explode(';', trim($rule[2], " \t\n\r;")) as $declaration) {
                if (trim($declaration) === '') {
                    continue;
                }
                $parts = explode(':', $declaration, 2);
                $property = strtolower(trim($parts[0]));
                $value = trim($parts[1] ?? '');
                if (! in_array($property, self::CSS_PROPERTIES, true)
                    || ! preg_match('/\A[a-zA-Z0-9#.,%() _\/-]{1,180}\z/D', $value)) {
                    throw ValidationException::withMessages(['css' => 'Cette propriété ou valeur CSS n’est pas autorisée.']);
                }
                if ($form && (
                    ($property === 'display' && ! in_array(strtolower($value), ['block', 'inline', 'inline-block', 'grid', 'inline-grid', 'flex', 'inline-flex'], true))
                    || preg_match('/(?:^|[ (])-([0-9]|\.)/', $value)
                    || (preg_match('/\A(?:0+(?:\.0+)?|\.0+)(?:[a-z%]+)?\z/i', $value) && in_array($property, ['height', 'max-height', 'width', 'max-width', 'font-size', 'line-height'], true))
                    || ($property === 'color' && (strtolower($value) === 'transparent' || preg_match('/(?:rgba|hsla)\([^)]*,\s*0(?:\.0+)?\s*\)/i', $value)))
                )) {
                    throw ValidationException::withMessages(['content.form_css' => 'Le CSS du formulaire ne peut pas masquer les champs obligatoires. Retirez uniquement les emplacements facultatifs.']);
                }
                $declarations[] = $property.':'.$value;
            }
            if ($declarations === []) {
                throw ValidationException::withMessages(['css' => 'Chaque règle CSS doit contenir une propriété autorisée.']);
            }
            $safe[] = ($rendering ? ($form ? '.aydra-order-custom ' : '.aydra-landing-content ') : '').$selector.'{'.implode(';', $declarations).'}';
        }

        return implode("\n", $safe);
    }
}
