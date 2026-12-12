<?php
/**
 * sf/html_sanitize.php — safe "limited HTML" for admin-written announcement text.
 *
 * 2026-12: replaces the regex filter in info.php. The regex missed links written
 * without quotes (href=javascript:...). Once the text can be edited from the admin
 * panel, any admin could have run script in every player's browser.
 *
 * Rule: parse the HTML, keep only the allowed tags, keep only `href` on <a>
 * (http, https, mailto or a relative path), drop everything else. Unknown tags
 * are removed but their text is kept.
 */

if (!function_exists('sf_sanitize_limited_html')) {
function sf_sanitize_limited_html(string $html): string
{
    $allowed = ['b', 'strong', 'i', 'em', 'u', 'br', 'p', 'ul', 'ol', 'li', 'h3', 'h4', 'span', 'a'];
    if (trim($html) === '') return '';
    if (!class_exists('DOMDocument')) {
        // No DOM extension: fall back to plain text (always safe).
        return nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    $doc = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="sfroot">' . $html . '</div>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $doc->getElementById('sfroot');
    if (!$root) return '';

    $walk = static function (DOMNode $node) use (&$walk, $allowed, $doc): void {
        for ($child = $node->firstChild; $child !== null; $child = $next) {
            $next = $child->nextSibling;
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template', 'svg', 'math'], true)) {
                    $node->removeChild($child);
                    continue;
                }
                $walk($child);
                if (!in_array($tag, $allowed, true)) {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $child->removeAttribute($attr->nodeName);
                }
                if ($tag === 'a') {
                    $plain = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($href, ENT_QUOTES, 'UTF-8'));
                    $ok = preg_match('~^(https?://|mailto:|/(?!/)|#)~i', (string) $plain) === 1;
                    if ($ok) {
                        $child->setAttribute('href', $href);
                        $child->setAttribute('target', '_blank');
                        $child->setAttribute('rel', 'noopener noreferrer');
                    }
                }
            } elseif ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);
            }
        }
    };
    $walk($root);

    $out = '';
    foreach ($root->childNodes as $n) {
        $out .= $doc->saveHTML($n);
    }
    return $out;
}
}
