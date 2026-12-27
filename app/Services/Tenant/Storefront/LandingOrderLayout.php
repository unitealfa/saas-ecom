<?php

namespace App\Services\Tenant\Storefront;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Merchant HTML is a layout, not a form implementation. The official component
 * is the only source of inputs, dynamic data, required attributes and JS hooks.
 */
final class LandingOrderLayout
{
    private const TAGS = ['article', 'b', 'br', 'div', 'em', 'footer', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'li', 'ol', 'p', 'section', 'small', 'span', 'strong', 'ul'];
    private const CONTAINERS = ['article', 'div', 'footer', 'header', 'li', 'section'];
    private const REQUIRED = ['lines', 'line-title', 'variants', 'stock', 'price', 'quantity', 'subtotal', 'quote-status', 'customization', 'remove-line', 'add-line', 'total', 'contact', 'last-name', 'first-name', 'phone', 'province', 'municipality', 'submit'];
    private const OPTIONAL = ['old-price', 'promotion', 'address'];
    private const LINE = ['line-title', 'variants', 'stock', 'price', 'old-price', 'promotion', 'quantity', 'subtotal', 'quote-status', 'customization', 'remove-line'];
    private const CONTACT = ['last-name', 'first-name', 'phone', 'province', 'municipality', 'address'];
    private const LABELS = ['line-title', 'subtotal', 'total', 'quantity', 'customization', 'remove-line', 'add-line', 'last-name', 'first-name', 'phone', 'province', 'municipality', 'address', 'submit'];

    public static function exampleHtml(): string
    {
        return <<<'HTML'
<section class="lp-checkout">
  <h2 class="lp-checkout-title">Préparer votre commande</h2>
  <div data-aydra-lines>
    <div class="lp-selection">
      <div data-aydra-line-title></div>
      <div data-aydra-variants></div>
      <div data-aydra-stock></div>
      <div class="lp-prices">
        <div data-aydra-price></div>
        <div data-aydra-old-price></div>
      </div>
      <div data-aydra-promotion></div>
      <div data-aydra-quantity></div>
      <div data-aydra-customization></div>
      <div data-aydra-subtotal></div>
      <div data-aydra-quote-status></div>
      <div data-aydra-remove-line></div>
    </div>
  </div>
  <div data-aydra-add-line></div>
  <div data-aydra-total></div>
  <h3 class="lp-checkout-title">Coordonnées de livraison</h3>
  <div data-aydra-contact class="lp-fields">
    <div data-aydra-first-name></div>
    <div data-aydra-last-name></div>
    <div data-aydra-phone></div>
    <div data-aydra-province></div>
    <div data-aydra-municipality></div>
    <div data-aydra-address></div>
  </div>
  <div data-aydra-submit data-aydra-label="Commander"></div>
</section>
HTML;
    }

    public static function exampleCss(): string
    {
        return <<<'CSS'
.lp-checkout { display:grid; gap:20px; max-width:760px; margin:0 auto; padding:24px; background-color:#faf9f6; border:1px solid #e5e1db; border-radius:20px; color:#252525; box-sizing:border-box; }
.lp-checkout-title { font-size:24px; font-weight:600; margin:0; }
.lp-selection { display:grid; gap:12px; padding:16px; background-color:#ffffff; border:1px solid #e5e1db; border-radius:12px; }
.lp-order-lines { display:grid; gap:16px; }
.lp-order-options { display:grid; gap:8px; }
.lp-order-line-title { font-weight:600; font-size:18px; }
.lp-order-field { display:grid; gap:6px; font-size:14px; font-weight:500; }
.lp-order-input { width:100%; min-width:0; padding:10px; background-color:#ffffff; border:1px solid #b9b5ae; border-radius:8px; box-sizing:border-box; font-size:16px; }
.lp-order-radio { width:18px; height:18px; }
.lp-order-option-label { display:flex; gap:8px; align-items:center; }
.lp-order-swatch { display:inline-block; width:20px; height:20px; border:1px solid #b9b5ae; border-radius:50%; }
.lp-order-price { font-size:30px; font-weight:600; }
.lp-prices { display:flex; flex-wrap:wrap; align-items:center; gap:12px; }
.lp-order-old-price { color:#666666; }
.lp-order-promotion { color:#903122; background-color:#fce8df; padding:10px; border-radius:8px; }
.lp-order-stock { font-weight:500; }
.lp-fields { display:grid; gap:14px; grid-template-columns:1fr 1fr; min-width:0; }
.lp-order-submit { width:100%; background-color:#e2ded7; color:#555555; border-radius:10px; padding:14px; font-size:17px; font-weight:600; }
.lp-order-add-line { padding:8px 12px; border:1px solid #b9b5ae; border-radius:8px; }
.lp-order-remove-line { color:#903122; text-decoration:underline; }
@media (max-width:600px) { .lp-checkout { padding:16px; } .lp-fields { grid-template-columns:1fr; } }
CSS;
    }

    public function validate(string $html): string
    {
        if (strlen($html) > 100_000 || preg_match('/<\s*[!?]/', $html)) {
            $this->invalid('Le HTML du formulaire est trop volumineux ou contient une instruction interdite.');
        }
        // Reject even tags that the legacy HTML parser might otherwise discard.
        preg_match_all('/<\/?\s*([a-zA-Z][a-zA-Z0-9:-]*)\b/', $html, $tags);
        foreach ($tags[1] as $tag) {
            if (! in_array(strtolower($tag), self::TAGS, true)) {
                $this->invalid('Balise interdite dans le HTML du formulaire.');
            }
        }
        [$document, $body] = $this->parse($html);
        $seen = [];
        $count = 0;
        $this->inspect($body, null, true, $seen, $count, 0);
        $missing = array_diff(self::REQUIRED, array_keys($seen));
        if ($missing !== []) {
            $this->invalid('Emplacements obligatoires manquants : '.implode(', ', array_map(fn ($key) => 'data-aydra-'.$key, $missing)).'.');
        }

        $safe = $this->fragment($document, $body);
        if (strlen($safe) > 100_000) {
            $this->invalid('Le HTML normalisé du formulaire est trop volumineux.');
        }

        return $safe;
    }

    private function inspect(DOMNode $parent, ?string $group, bool $block, array &$seen, int &$count, int $depth): void
    {
        if ($depth > 24) {
            $this->invalid('Le formulaire contient trop de niveaux imbriqués.');
        }
        foreach ($parent->childNodes as $node) {
            if (++$count > 1500) {
                $this->invalid('Le formulaire contient trop d’éléments.');
            }
            if ($node->nodeType === XML_TEXT_NODE) {
                continue;
            }
            if (! $node instanceof DOMElement || ! in_array($node->tagName, self::TAGS, true)) {
                $this->invalid('Balise interdite dans le HTML du formulaire.');
            }
            $slot = null;
            foreach ($node->attributes as $attribute) {
                $name = $attribute->name;
                if ($name === 'class') {
                    if (! preg_match('/\Alp-[a-z0-9_-]{1,48}(?:\s+lp-[a-z0-9_-]{1,48})*\z/D', trim($attribute->value))) {
                        $this->invalid('Les classes du formulaire doivent commencer par lp-.');
                    }
                } elseif (in_array($name, ['title', 'aria-label', 'data-aydra-label'], true)) {
                    if (strlen($attribute->value) > 240) {
                        $this->invalid('Un libellé du formulaire est trop long.');
                    }
                } elseif (str_starts_with($name, 'data-aydra-') && in_array(substr($name, 11), array_merge(self::REQUIRED, self::OPTIONAL), true)) {
                    if ($slot !== null || $attribute->value !== '') {
                        $this->invalid('Un emplacement doit avoir un attribut AYDRA unique et vide.');
                    }
                    $slot = substr($name, 11);
                } else {
                    $this->invalid('Attribut interdit dans le HTML du formulaire.');
                }
            }
            if ($node->hasAttribute('data-aydra-label') && (! in_array($slot, self::LABELS, true) || trim($node->getAttribute('data-aydra-label')) === '')) {
                $this->invalid('Ce libellé personnalisé n’est pas autorisé.');
            }
            $next = $group;
            if ($slot !== null) {
                $expected = in_array($slot, self::LINE, true) ? 'lines' : (in_array($slot, self::CONTACT, true) ? 'contact' : null);
                if (isset($seen[$slot]) || ! $block || $node->tagName !== 'div' || $group !== $expected) {
                    $this->invalid('Emplacement répété ou mal placé : data-aydra-'.$slot.'.');
                }
                $seen[$slot] = true;
                if (in_array($slot, ['lines', 'contact'], true)) {
                    $next = $slot;
                } elseif ($node->hasChildNodes()) {
                    $this->invalid('L’emplacement data-aydra-'.$slot.' doit rester vide.');
                }
            }
            $this->inspect($node, $next, $block && in_array($node->tagName, self::CONTAINERS, true), $seen, $count, $depth + 1);
        }
    }

    /** Transform only validated templates; $official is rendered by the trusted Blade view. */
    public function render(string $html, string $official): string
    {
        [$document, $body] = $this->parse($this->validate($html));
        [$sourceDocument] = $this->parse($official);
        $xpath = new DOMXPath($sourceDocument);
        $source = $xpath->query('//*[@data-order-preparation]')->item(0);
        if (! $source instanceof DOMElement) {
            throw new LogicException('Missing official order component.');
        }
        $find = fn (string $query) => $xpath->query($query, $source)->item(0);
        $custom = $find('.//*[@data-customization]/parent::label');
        $instructions = $custom?->previousSibling;
        while ($instructions !== null && $instructions->nodeType === XML_TEXT_NODE) {
            $instructions = $instructions->previousSibling;
        }

        $fragments = [
            'line-title' => [$find('.//*[@data-line-title]')],
            'variants' => [...$xpath->query('.//*[@data-option-axis]', $source), $find('.//*[@data-variant-label]'), $find('.//*[@data-option-status]')],
            'stock' => [$find('.//*[@data-stock-status]')],
            'price' => [$find('.//*[@data-price]')],
            'old-price' => [$find('.//*[@data-old-price]')],
            'promotion' => [$find('.//*[@data-promotion-box]')],
            'quantity' => [$find('.//*[@data-quantity]/parent::label')],
            'subtotal' => [$find('.//*[@data-subtotal]/parent::p')],
            'quote-status' => [$find('.//*[@data-quote-status]')],
            'customization' => [$instructions instanceof DOMElement && $instructions->tagName === 'p' && ! $instructions->hasAttribute('data-quote-status') ? $instructions : null, $custom],
            'remove-line' => [$find('.//*[@data-remove-line]')],
            'add-line' => [$find('.//*[@data-add-line]')],
            'total' => [$find('.//*[@data-order-total-row]')],
            'last-name' => [$find('.//*[@data-contact="last_name"]/parent::label')],
            'first-name' => [$find('.//*[@data-contact="first_name"]/parent::label')],
            'phone' => [$find('.//*[@data-contact="phone"]/parent::label')],
            'province' => [$find('.//*[@data-province]/parent::label')],
            'municipality' => [$find('.//*[@data-municipality]/parent::label')],
            'address' => [$find('.//*[@data-contact="address"]/parent::label')],
            'submit' => [$find('.//*[@data-cart-view]')],
        ];

        $layoutXPath = new DOMXPath($document);
        foreach ($fragments as $slot => $nodes) {
            $marker = $layoutXPath->query('//*[@data-aydra-'.$slot.']')->item(0);
            if (! $marker instanceof DOMElement) {
                continue; // Optional display slots may be omitted.
            }
            $marker->removeAttribute('data-aydra-'.$slot);
            $label = $marker->getAttribute('data-aydra-label');
            $marker->removeAttribute('data-aydra-label');
            $styleSlot = $slot === 'variants' ? 'options' : $slot;
            $marker->setAttribute('class', trim($marker->getAttribute('class').' lp-order-slot-'.$styleSlot));
            foreach ($nodes as $node) {
                if (! $node instanceof DOMElement) {
                    if ($slot !== 'customization') {
                        throw new LogicException('Missing official order slot: '.$slot);
                    }
                    continue;
                }
                $clone = $document->importNode($node, true);
                $this->style($clone);
                $clone->setAttribute('class', trim($clone->getAttribute('class').' lp-order-'.$styleSlot));
                if ($label !== '') {
                    if ($slot === 'line-title') {
                        $clone->setAttribute('data-custom-line-title', $label);
                        $this->label($clone, $label);
                    } elseif (in_array($clone->tagName, ['label', 'button', 'a'], true)) {
                        $this->label($clone, $label);
                    } elseif (in_array($slot, ['subtotal', 'total'], true)) {
                        $this->label($clone, $label.': ');
                    }
                }
                $marker->appendChild($clone);
            }
        }

        $lines = $layoutXPath->query('//*[@data-aydra-lines]')->item(0);
        $lines->removeAttribute('data-aydra-lines');
        $lines->setAttribute('data-order-lines', '');
        $lines->setAttribute('class', trim($lines->getAttribute('class').' lp-order-lines'));
        $line = $document->createElement('section');
        $line->setAttribute('data-order-line', '');
        $line->setAttribute('class', 'lp-order-line');
        $priceScope = $document->createElement('div');
        $priceScope->setAttribute('data-public-price', '');
        $priceScope->setAttribute('class', 'lp-order-line-content');
        while ($lines->firstChild !== null) {
            $priceScope->appendChild($lines->firstChild);
        }
        $line->appendChild($priceScope);
        foreach (['data-cart-add', 'data-cart-checkout', 'data-cart-message'] as $attribute) {
            $control = $find('.//*[@'.$attribute.']');
            if ($control instanceof DOMElement) {
                $copy = $document->importNode($control, true);
                $line->appendChild($copy);
            }
        }
        $lines->appendChild($line);

        $contact = $layoutXPath->query('//*[@data-aydra-contact]')->item(0);
        $fieldset = $document->createElement('fieldset');
        $fieldset->setAttribute('disabled', '');
        $fieldset->setAttribute('data-contact-fields', '');
        $fieldset->setAttribute('aria-label', 'Coordonnées de livraison (démonstration)');
        $fieldset->setAttribute('class', trim($contact->getAttribute('class').' lp-order-contact'));
        while ($contact->firstChild !== null) {
            $fieldset->appendChild($contact->firstChild);
        }
        $contact->parentNode->removeChild($contact);

        $root = $document->importNode($source, false);
        $root->setAttribute('class', 'aydra-order-custom');
        $inner = $document->createElement('div');
        $inner->setAttribute('class', 'lp-order-form');
        while ($body->firstChild !== null) {
            $inner->appendChild($body->firstChild);
        }
        $root->appendChild($inner);
        $body->appendChild($root);

        return $this->fragment($document, $body);
    }

    private function style(DOMElement $element): void
    {
        $class = match ($element->tagName) {
            'label' => $element->getElementsByTagName('input')->item(0)?->getAttribute('type') === 'radio' ? 'lp-order-option-label' : 'lp-order-field',
            'input' => $element->getAttribute('type') === 'radio' ? 'lp-order-radio' : 'lp-order-input',
            'select', 'textarea' => 'lp-order-input',
            'fieldset' => 'lp-order-options',
            'legend' => 'lp-order-option-heading',
            'button' => 'lp-order-button',
            'span' => $element->getAttribute('aria-hidden') === 'true' ? 'lp-order-swatch' : 'lp-order-text',
            default => 'lp-order-text',
        };
        foreach ([
            'data-promotion-badge' => 'lp-order-promo-badge', 'data-promotion-label' => 'lp-order-promo-label',
            'data-promotion-saving' => 'lp-order-promo-saving', 'data-subtotal' => 'lp-order-subtotal-value',
            'data-order-total' => 'lp-order-total-value', 'data-variant-label' => 'lp-order-option-value',
            'data-option-status' => 'lp-order-option-status', 'data-quantity' => 'lp-order-quantity-input',
        ] as $attribute => $semantic) {
            if ($element->hasAttribute($attribute)) {
                $class .= ' '.$semantic;
            }
        }
        $element->setAttribute('class', $class);
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $this->style($child);
            }
        }
    }

    private function label(DOMElement $element, string $label): void
    {
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $element->removeChild($child);
            }
        }
        $required = $element->tagName === 'label' && (new DOMXPath($element->ownerDocument))->query('.//*[@required]', $element)->length > 0;
        $text = $element->ownerDocument->createTextNode($label.($required ? ' *' : ''));
        $element->insertBefore($text, $element->firstChild);
    }

    /** @return array{DOMDocument, DOMElement} */
    private function parse(string $html): array
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $body = $document->getElementsByTagName('body')->item(0);
        if (! $loaded || ! $body instanceof DOMElement) {
            $this->invalid('HTML du formulaire invalide.');
        }

        return [$document, $body];
    }

    private function fragment(DOMDocument $document, DOMElement $body): string
    {
        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= $document->saveHTML($child);
        }

        return $html;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['content.form_html' => $message]);
    }
}
