<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/**
 * Translates the rendered `<option>` / `<optgroup>` markup of a select into
 * the flat options array TallStackUI's styled (searchable) select needs.
 *
 * TallStackUI's styled select cannot render a slot, so `x-ts-select` keeps
 * accepting the familiar native markup and converts it here. Each option
 * becomes `['label' => ..., 'value' => ..., ...attributes]`; an `<optgroup>`
 * becomes a group whose `value` is the list of its children.
 */
class SelectOptions
{
    /**
     * Number of options from which a select is searchable by default.
     *
     * Two or three entries are faster to scan than to type; a longer list
     * already needs scrolling in the panel, and that is where filtering pays
     * off.
     */
    public const SEARCHABLE_FROM = 4;

    /**
     * Number of real choices, ignoring the empty "nothing selected" option.
     *
     * The empty row is a reset, not something to look for in a long list, so it
     * must not be what pushes a three-option select into search mode.
     *
     * @param  list<array<string, mixed>>  $options
     */
    public static function choices(array $options): int
    {
        $choices = 0;

        foreach ($options as $option) {
            $value = $option['value'] ?? null;

            if (is_array($value)) {
                $choices += self::choices($value);

                continue;
            }

            if ($value !== '') {
                $choices++;
            }
        }

        return $choices;
    }

    /**
     * Parse rendered select markup into TallStackUI styled options.
     *
     * @return list<array<string, mixed>>
     */
    public static function fromHtml(string $html): array
    {
        $html = trim($html);

        if ($html === '') {
            return [];
        }

        $document = new DOMDocument;

        $previous = libxml_use_internal_errors(true);

        // The XML declaration forces UTF-8; without it, labels with accents
        // and entities such as "&amp;" are mangled by the HTML parser.
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div>'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->documentElement;

        if (! $root instanceof DOMElement) {
            return [];
        }

        return self::children($root);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function children(DOMElement $parent): array
    {
        $options = [];

        foreach ($parent->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            if ($tag === 'optgroup') {
                $children = self::children($node);

                // An empty group would render a header nobody can pick from.
                if ($children === []) {
                    continue;
                }

                $options[] = [
                    'label' => self::text($node->getAttribute('label')),
                    'value' => $children,
                ];

                continue;
            }

            if ($tag !== 'option') {
                continue;
            }

            $label = self::text($node->textContent);

            $option = [
                'label' => $label,
                'value' => $node->hasAttribute('value') ? $node->getAttribute('value') : $label,
            ];

            foreach ($node->attributes ?? [] as $attribute) {
                if (in_array($attribute->nodeName, ['value', 'selected'], true)) {
                    continue;
                }

                // The HTML parser expands boolean markup (`<option disabled>`)
                // to `disabled="disabled"`; both spellings mean true.
                $option[$attribute->nodeName] = ($attribute->nodeValue === '' || $attribute->nodeValue === $attribute->nodeName)
                    ? true
                    : $attribute->nodeValue;
            }

            $options[] = $option;
        }

        return $options;
    }

    /**
     * Collapse the whitespace Blade leaves around slot content.
     */
    private static function text(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
