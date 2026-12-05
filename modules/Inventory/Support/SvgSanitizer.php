<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Keeps only safe SVG markup for section icons: no scripts, no event handlers,
 * no external references. Icons are small, so the whitelist is strict.
 */
final class SvgSanitizer
{
    private const ELEMENTS = ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'title', 'defs', 'lineargradient', 'stop'];

    private const ATTRIBUTES = [
        'xmlns', 'viewbox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'd', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'points', 'transform', 'opacity',
        'fill-rule', 'clip-rule', 'fill-opacity', 'stroke-opacity', 'id', 'offset', 'stop-color', 'stop-opacity',
        'gradientunits', 'class',
    ];

    public static function clean(?string $svg): ?string
    {
        $svg = trim((string) $svg);
        if ($svg === '') {
            return null;
        }
        if (strlen($svg) > 20000) {
            throw new InvalidArgumentException('The icon is too large (max 20 kB).');
        }

        if (stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('The icon must not contain a DOCTYPE.');
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_use_internal_errors($previous);

        if (! $ok || $doc->documentElement === null || strtolower($doc->documentElement->localName) !== 'svg') {
            throw new InvalidArgumentException('The icon must be valid SVG markup starting with <svg>.');
        }

        self::walk($doc->documentElement);

        return $doc->saveXML($doc->documentElement) ?: null;
    }

    private static function walk(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = strtolower($attr->nodeValue ?? '');
            if (! in_array($name, self::ATTRIBUTES, true) || str_contains($value, 'javascript:') || str_contains($value, 'url(')) {
                $element->removeAttributeNode($attr);
            }
        }

        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if (! in_array(strtolower($child->localName), self::ELEMENTS, true)) {
                    $element->removeChild($child);
                    continue;
                }
                self::walk($child);
            } elseif ($child->nodeType !== XML_TEXT_NODE) {
                $element->removeChild($child); // comments, CDATA, processing instructions
            }
        }
    }
}
