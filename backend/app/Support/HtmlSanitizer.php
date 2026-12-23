<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allow-list cleaner for the rich-text fields the web editor produces
 * (TipTap: paragraphs, bold/italic/underline/strike, lists, quotes, links).
 *
 * Anything else is removed: unknown tags are unwrapped (their text kept),
 * script/style/iframe and friends are dropped with their content, every
 * attribute except a safe href is stripped. So the stored HTML is safe to
 * render as HTML in any client.
 *
 * Plain text (no '<') is returned unchanged; mobile sends plain text.
 */
final class HtmlSanitizer
{
    /** @var array<string, list<string>> tag => allowed attributes */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [],
        'u' => [], 's' => [], 'strike' => [], 'ul' => [], 'ol' => [], 'li' => [],
        'blockquote' => [], 'code' => [], 'pre' => [], 'h1' => [], 'h2' => [], 'h3' => [],
        'a' => ['href'],
    ];

    /** Removed together with everything inside them. */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template',
        'svg', 'math', 'form', 'textarea', 'select', 'button', 'head', 'title', 'meta', 'link',
    ];

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (! str_contains($html, '<')) {
            return trim($html);
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        // The XML prolog makes libxml read the input as UTF-8
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__root');
        if (! $root) {
            return trim(strip_tags($html));
        }

        self::cleanChildren($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    /** Length of the visible text, for "max N characters" rules. */
    public static function textLength(?string $html): int
    {
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen(trim($text));
    }

    private static function cleanChildren(DOMNode $node): void
    {
        // Copy first: the list changes while we edit it
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue; // text
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);

                continue;
            }

            self::cleanChildren($child);

            if (! array_key_exists($tag, self::ALLOWED)) {
                // Unwrap: keep the (already cleaned) children
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }

            self::cleanAttributes($child, self::ALLOWED[$tag]);
        }
    }

    /** @param  list<string>  $allowed */
    private static function cleanAttributes(DOMElement $el, array $allowed): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->name);
            if (! in_array($name, $allowed, true)) {
                $el->removeAttribute($attr->name);
            }
        }

        if ($el->tagName === 'a') {
            $href = trim($el->getAttribute('href'));
            if ($href === '' || ! preg_match('#^(https?://|mailto:)#i', $href)) {
                $el->removeAttribute('href');
            } else {
                $el->setAttribute('rel', 'noopener noreferrer nofollow');
                $el->setAttribute('target', '_blank');
            }
        }
    }
}
