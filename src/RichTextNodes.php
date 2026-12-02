<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/MIT
 *
 * @author    prestahaven.com
 * @copyright Since 2026 George van Engers
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PrestaShopHeaven\Runtime\RichText;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Turns rich HTML that a merchant or an API client wrote (TinyMCE, a webservice) into a tree of nodes a template
 * renders with escaped output only, so the HTML never needs `nofilter` (the online validator refuses it). Only a
 * whitelist of formatting tags survives (paragraphs, line breaks, bold, italic, underline, strike-through, lists,
 * headings, quotes and links); every other element is unwrapped (its text stays), comments and processing
 * instructions disappear and no attribute is kept except the href of a link to a web page, a path of the shop or a
 * fragment. Headings start at h3 (below the title of the page or block). plainText() gives the text of a tree for
 * structured data and previews. No PrestaShop calls, so it is unit-testable.
 *
 * Node shapes: ['type' => 'text', 'text' => string] and ['type' => 'element', 'tag' => string, 'children' => list],
 * a link also has 'href' (string) and 'external' (bool: an http(s) URL, opened in a new tab).
 *
 * @phpstan-type RichTextNode array{type: string, text?: string, tag?: string, href?: string, external?: bool, children?: list<array<string, mixed>>}
 */
final class RichTextNodes
{
    /** Deepest nesting of elements that is kept; deeper content becomes plain text. */
    public const MAX_DEPTH = 20;

    /** Allowed tags of the input and the tag each one is rendered as. Any other tag is unwrapped. */
    private const TAGS = [
        'p' => 'p',
        'div' => 'p',
        'br' => 'br',
        'strong' => 'strong',
        'b' => 'strong',
        'em' => 'em',
        'i' => 'em',
        'u' => 'u',
        's' => 's',
        'ul' => 'ul',
        'ol' => 'ol',
        'li' => 'li',
        'h1' => 'h3',
        'h2' => 'h3',
        'h3' => 'h3',
        'h4' => 'h4',
        'h5' => 'h4',
        'h6' => 'h4',
        'blockquote' => 'blockquote',
        'a' => 'a',
    ];

    /** Block-level tags of the input: white space next to them is layout only. */
    private const BLOCK_TAGS = ['body', 'div', 'p', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote'];

    /** Block-level tags of the output: a div that holds one of them is unwrapped instead of becoming a paragraph. */
    private const BLOCK_OUTPUT = ['p', 'ul', 'ol', 'li', 'h3', 'h4', 'blockquote'];

    /**
     * The nodes of rich HTML ([] for empty or blank HTML).
     *
     * @return list<RichTextNode>
     */
    public function fromHtml(string $html): array
    {
        if (trim($html, " \t\n\r\v\f") === '') {
            return [];
        }
        $document = new \DOMDocument('1.0', 'UTF-8');
        // The XML declaration makes libxml read UTF-8; LIBXML_NONET: never load anything from the network.
        $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        // The wrapper div is the first child of the body; a stray closing tag in the input can end it early, so its
        // siblings (the rest of the input) follow it.
        $top = [];
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes ?? [] as $index => $node) {
            if ($index === 0) {
                foreach ($node->childNodes as $child) {
                    $top[] = $child;
                }
            } else {
                $top[] = $node;
            }
        }

        return $this->nodes($top, 0);
    }

    /**
     * The text of a node tree: the texts in order, a line break for <br>, and a blank line between blocks (paragraphs,
     * list items, headings, quotes), trimmed. For JSON-LD answers and previews, where no markup is wanted.
     *
     * @param array<mixed> $nodes a tree from fromHtml() (anything else in it is skipped)
     */
    public function plainText(array $nodes): string
    {
        $text = preg_replace('/\n{3,}/', "\n\n", $this->text($nodes)) ?? '';

        return trim($text, " \t\n\r");
    }

    /**
     * The raw text of nodes, with line breaks for <br> and around blocks.
     *
     * @param array<mixed> $nodes
     */
    private function text(array $nodes): string
    {
        $text = '';
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'text') {
                $text .= is_string($node['text'] ?? null) ? $node['text'] : '';
                continue;
            }
            $tag = $node['tag'] ?? '';
            if ($tag === 'br') {
                $text .= "\n";
                continue;
            }
            $inner = $this->text(is_array($node['children'] ?? null) ? $node['children'] : []);
            $text .= in_array($tag, self::BLOCK_OUTPUT, true) ? "\n\n" . $inner . "\n\n" : $inner;
        }

        return $text;
    }

    /**
     * The nodes of a list of DOM nodes at a nesting depth.
     *
     * @param iterable<\DOMNode> $domNodes
     *
     * @return list<RichTextNode>
     */
    private function nodes(iterable $domNodes, int $depth): array
    {
        $nodes = [];
        foreach ($domNodes as $domNode) {
            if ($domNode instanceof \DOMText) {
                if (!$this->isLayoutWhitespace($domNode)) {
                    $nodes = $this->append($nodes, [['type' => 'text', 'text' => $domNode->data]]);
                }
            } elseif ($domNode instanceof \DOMElement) {
                $nodes = $this->append($nodes, $this->element($domNode, $depth));
            }
            // Comments and processing instructions are dropped.
        }

        return $nodes;
    }

    /**
     * The nodes of one element: the element itself when its tag is allowed, else its children (unwrapped); its text
     * only when it is nested deeper than MAX_DEPTH.
     *
     * @return list<RichTextNode>
     */
    private function element(\DOMElement $element, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            $text = $element->textContent;

            return $text === '' ? [] : [['type' => 'text', 'text' => $text]];
        }
        $name = strtolower($element->nodeName);
        $children = $this->nodes($element->childNodes, $depth + 1);
        $tag = self::TAGS[$name] ?? null;
        if ($tag === 'a') {
            $href = $this->href($element->getAttribute('href'));

            return $href === null ? $children : [[
                'type' => 'element',
                'tag' => 'a',
                'href' => $href,
                'external' => preg_match('#^https?://#i', $href) === 1,
                'children' => $children,
            ]];
        }
        if ($tag === null || ($name === 'div' && $this->hasBlock($children))) {
            return $children;
        }

        return [['type' => 'element', 'tag' => $tag, 'children' => $children]];
    }

    /**
     * The href of a link when it is safe to keep: an http(s) URL with a host, a path of the shop ("/…", not "//…") or a
     * fragment ("#…"). Null for anything else (mailto:, tel:, javascript:, data:, relative paths, protocol-relative
     * URLs) and for values with control characters or backslashes, which browsers may read differently.
     */
    private function href(string $href): ?string
    {
        $href = trim($href, " \t\n\r\v\f");
        if ($href === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $href) === 1) {
            return null;
        }
        if (preg_match('#^(?:https?://[^/\s?\#]|/(?!/)|\#)#i', $href) === 1) {
            return $href;
        }

        return null;
    }

    /**
     * Whether a text node is only white space that separates blocks (between or at the edge of block elements), which
     * has no meaning in the output.
     */
    private function isLayoutWhitespace(\DOMText $text): bool
    {
        if (preg_match('/^[ \t\n\r\f]*$/', $text->data) !== 1) {
            return false;
        }
        $previous = $text->previousSibling;
        $next = $text->nextSibling;
        if ($this->isBlock($previous) || $this->isBlock($next)) {
            return true;
        }

        return ($previous === null || $next === null) && $this->isBlock($text->parentNode);
    }

    /**
     * Whether a DOM node is a block-level element of the input.
     */
    private function isBlock(?\DOMNode $node): bool
    {
        return $node instanceof \DOMElement && in_array(strtolower($node->nodeName), self::BLOCK_TAGS, true);
    }

    /**
     * Whether output nodes contain a block-level element.
     *
     * @param list<RichTextNode> $nodes
     */
    private function hasBlock(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (in_array($node['tag'] ?? '', self::BLOCK_OUTPUT, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nodes followed by more nodes; a text node right after a text node is merged into it.
     *
     * @param list<RichTextNode> $nodes
     * @param list<RichTextNode> $more
     *
     * @return list<RichTextNode>
     */
    private function append(array $nodes, array $more): array
    {
        foreach ($more as $node) {
            $last = count($nodes) - 1;
            if ($node['type'] === 'text' && $last >= 0 && $nodes[$last]['type'] === 'text') {
                $nodes[$last]['text'] = ($nodes[$last]['text'] ?? '') . ($node['text'] ?? '');
            } else {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }
}
