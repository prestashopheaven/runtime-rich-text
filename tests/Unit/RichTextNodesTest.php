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

namespace PrestaShopHeaven\Runtime\RichText\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PrestaShopHeaven\Runtime\RichText\RichTextNodes;

/**
 * RichTextNodes: rich HTML becomes a whitelisted node tree (allowed tags kept or mapped,
 * other tags unwrapped, attributes dropped, only safe link targets kept), so the template never outputs raw HTML.
 */
final class RichTextNodesTest extends TestCase
{
    /**
     * A text node.
     *
     * @return array{type: string, text: string}
     */
    private static function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /**
     * An element node.
     *
     * @param list<array<string, mixed>> $children
     *
     * @return array{type: string, tag: string, children: list<array<string, mixed>>}
     */
    private static function element(string $tag, array $children = []): array
    {
        return ['type' => 'element', 'tag' => $tag, 'children' => $children];
    }

    /**
     * A link node.
     *
     * @param list<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private static function link(string $href, bool $external, array $children): array
    {
        return ['type' => 'element', 'tag' => 'a', 'href' => $href, 'external' => $external, 'children' => $children];
    }

    /**
     * Allowed tags and the tag they are rendered as.
     *
     * @return array<string, array{string, string}>
     */
    public static function allowedTags(): array
    {
        return [
            'p' => ['p', 'p'],
            'strong' => ['strong', 'strong'],
            'b becomes strong' => ['b', 'strong'],
            'em' => ['em', 'em'],
            'i becomes em' => ['i', 'em'],
            'u' => ['u', 'u'],
            's' => ['s', 's'],
            'blockquote' => ['blockquote', 'blockquote'],
            'h1 becomes h3' => ['h1', 'h3'],
            'h2 becomes h3' => ['h2', 'h3'],
            'h3' => ['h3', 'h3'],
            'h4' => ['h4', 'h4'],
            'h5 becomes h4' => ['h5', 'h4'],
            'h6 becomes h4' => ['h6', 'h4'],
            'div becomes p' => ['div', 'p'],
            'upper case' => ['STRONG', 'strong'],
        ];
    }

    #[DataProvider('allowedTags')]
    public function testPresentKeepsOrMapsAnAllowedTag(string $tag, string $expected): void
    {
        self::assertSame(
            [self::element($expected, [self::text('Hello')])],
            (new RichTextNodes())->fromHtml('<' . $tag . '>Hello</' . $tag . '>')
        );
    }

    public function testPresentKeepsListsAndLineBreaks(): void
    {
        self::assertSame(
            [
                self::element('ul', [self::element('li', [self::text('One')]), self::element('li', [self::text('Two')])]),
                self::element('ol', [self::element('li', [self::text('First'), self::element('br'), self::text('line two')])]),
            ],
            (new RichTextNodes())->fromHtml("<ul>\n  <li>One</li>\n  <li>Two</li>\n</ul>\n<ol><li>First<br>line two</li></ol>")
        );
    }

    public function testPresentKeepsNestedFormattingAndTheSpacesBetweenWords(): void
    {
        self::assertSame(
            [self::element('p', [
                self::text('Make your own '),
                self::element('strong', [self::text('wreath')]),
                self::text(' '),
                self::element('em', [self::text('today')]),
                self::text('.'),
            ])],
            (new RichTextNodes())->fromHtml('<p>Make your own <strong>wreath</strong> <em>today</em>.</p>')
        );
    }

    /**
     * Elements that are not allowed: their text stays, the tag goes.
     *
     * @return array<string, array{string, list<array<string, mixed>>}>
     */
    public static function unwrappedElements(): array
    {
        return [
            'span' => ['<p>A <span style="color: red">red</span> word</p>', [self::element('p', [self::text('A red word')])]],
            'unknown tag' => ['<p><font face="Arial">Old</font> school</p>', [self::element('p', [self::text('Old school')])]],
            'table' => ['<table><tr><td>Cell</td></tr></table>', [self::text('Cell')]],
            'image' => ['<p>Look<img src="/img/a.jpg" alt="A"> here</p>', [self::element('p', [self::text('Look here')])]],
            'script that slipped through stays text' => ['<script>alert(1)</script>', [self::text('alert(1)')]],
            'style stays text' => ['<style>p { color: red }</style>Hi', [self::text('p { color: red }Hi')]],
            'div with blocks' => ['<div><p>One</p><p>Two</p></div>', [self::element('p', [self::text('One')]), self::element('p', [self::text('Two')])]],
            'div with a list' => ['<div>Intro<ul><li>X</li></ul></div>', [self::text('Intro'), self::element('ul', [self::element('li', [self::text('X')])])]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $expected
     */
    #[DataProvider('unwrappedElements')]
    public function testPresentUnwrapsElementsThatAreNotAllowed(string $html, array $expected): void
    {
        self::assertSame($expected, (new RichTextNodes())->fromHtml($html));
    }

    public function testPresentDropsEveryAttribute(): void
    {
        self::assertSame(
            [self::element('p', [self::element('strong', [self::text('Bold')])])],
            (new RichTextNodes())->fromHtml('<p class="lead" style="x" onclick="alert(1)" id="i"><strong data-x="1" title="t">Bold</strong></p>')
        );
    }

    public function testPresentDropsCommentsAndProcessingInstructions(): void
    {
        self::assertSame(
            [self::element('p', [self::text('Visible text')])],
            (new RichTextNodes())->fromHtml('<!-- hidden --><p>Visible<!-- note --> text<?php echo 1; ?></p>')
        );
    }

    /**
     * Link targets that are kept, and whether they open in a new tab.
     *
     * @return array<string, array{string, bool}>
     */
    public static function keptLinks(): array
    {
        return [
            'https' => ['https://tickets.example/wreath?a=1&b=2', true],
            'http' => ['http://tickets.example', true],
            'upper case scheme' => ['HTTPS://tickets.example/', true],
            'shop path' => ['/content/4-about-us', false],
            'root' => ['/', false],
            'fragment' => ['#programme', false],
        ];
    }

    #[DataProvider('keptLinks')]
    public function testPresentKeepsASafeLink(string $href, bool $external): void
    {
        self::assertSame(
            [self::element('p', [self::link($href, $external, [self::text('Book')])])],
            (new RichTextNodes())->fromHtml('<p><a href="' . htmlspecialchars($href) . '" target="_self" onclick="x()">Book</a></p>')
        );
    }

    public function testPresentTrimsTheHref(): void
    {
        self::assertSame(
            [self::link('https://tickets.example', true, [self::text('Go')])],
            (new RichTextNodes())->fromHtml('<a href="  https://tickets.example ">Go</a>')
        );
    }

    /**
     * Link targets that are refused: the link is unwrapped, its text stays.
     *
     * @return array<string, array{string}>
     */
    public static function refusedLinks(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript with entities' => ['&#106;avascript:alert(1)'],
            'vbscript' => ['vbscript:msgbox(1)'],
            'data' => ['data:text/html,hi'],
            'protocol-relative' => ['//evil.example'],
            'backslash after slash' => ['/\\evil.example'],
            'tab inside' => ["/\t/evil.example"],
            'newline inside' => ["https://evil.example/\nx"],
            'http without host' => ['https:///evil.example'],
            'mailto' => ['mailto:shop@example.com'],
            'tel' => ['tel:+31201234567'],
            'relative path' => ['foo/bar'],
            'empty' => [''],
            'only spaces' => ['   '],
        ];
    }

    #[DataProvider('refusedLinks')]
    public function testPresentUnwrapsALinkWithAnUnsafeTarget(string $href): void
    {
        self::assertSame(
            [self::element('p', [self::text('Click here')])],
            (new RichTextNodes())->fromHtml('<p>Click <a href="' . $href . '">here</a></p>')
        );
    }

    public function testPresentUnwrapsALinkWithoutHref(): void
    {
        self::assertSame([self::text('Anchor')], (new RichTextNodes())->fromHtml('<a name="x">Anchor</a>'));
    }

    /**
     * Empty and blank HTML.
     *
     * @return array<string, array{string}>
     */
    public static function emptyHtml(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'new lines' => ["\n\r\n\t"]];
    }

    #[DataProvider('emptyHtml')]
    public function testFromHtmlGivesNoNodesForEmptyHtml(string $html): void
    {
        self::assertSame([], (new RichTextNodes())->fromHtml($html));
    }

    public function testPresentDropsWhiteSpaceBetweenBlocksButKeepsItBetweenWords(): void
    {
        self::assertSame(
            [
                self::element('p', [self::text('One')]),
                self::element('h3', [self::text('Two')]),
                self::text("\nLoose "),
                self::element('strong', [self::text('bold')]),
                self::text(' '),
                self::element('em', [self::text('it')]),
            ],
            (new RichTextNodes())->fromHtml("\n<p>One</p>\n\n<h2>Two</h2>\nLoose <strong>bold</strong> <em>it</em>\n")
        );
    }

    public function testPresentKeepsANonBreakingSpaceParagraph(): void
    {
        self::assertSame(
            [self::element('p', [self::text("\u{A0}")])],
            (new RichTextNodes())->fromHtml('<p>&nbsp;</p>')
        );
    }

    public function testPresentKeepsASpaceInsideAnInlineElement(): void
    {
        self::assertSame(
            [self::element('p', [self::text('a '), self::element('em', [self::text(' ')]), self::text('b')])],
            (new RichTextNodes())->fromHtml('<p>a <em> </em>b</p>')
        );
    }

    public function testPresentKeepsUtf8TextAndDecodesEntities(): void
    {
        self::assertSame(
            [self::element('p', [self::text('Café – 10 € ✓ & <more> "quoted"')])],
            (new RichTextNodes())->fromHtml('<p>Café – 10 € ✓ &amp; &lt;more&gt; &quot;quoted&quot;</p>')
        );
    }

    public function testPresentKeepsTheContentAfterAStrayClosingTag(): void
    {
        self::assertSame(
            [self::text('Before'), self::element('p', [self::text('After')])],
            (new RichTextNodes())->fromHtml('Before</div><p>After</p>')
        );
    }

    public function testPresentFlattensContentNestedDeeperThanTheLimitToText(): void
    {
        $depth = RichTextNodes::MAX_DEPTH + 5;
        $html = str_repeat('<em>', $depth) . 'Deep <strong>text</strong>' . str_repeat('</em>', $depth);

        $node = (new RichTextNodes())->fromHtml($html)[0];
        for ($level = 0; $level < RichTextNodes::MAX_DEPTH; ++$level) {
            self::assertSame('em', $node['tag'] ?? null, 'Level ' . $level);
            self::assertCount(1, $node['children'] ?? []);
            $node = ($node['children'] ?? [])[0];
        }

        self::assertSame(self::text('Deep text'), $node);
    }

    public function testPresentDropsAnEmptyElementBeyondTheLimit(): void
    {
        $html = str_repeat('<em>', RichTextNodes::MAX_DEPTH) . '<br>' . str_repeat('</em>', RichTextNodes::MAX_DEPTH);

        $node = (new RichTextNodes())->fromHtml($html)[0];
        for ($level = 1; $level < RichTextNodes::MAX_DEPTH; ++$level) {
            $node = ($node['children'] ?? [])[0];
        }

        self::assertSame(self::element('em'), $node);
    }

    public function testPlainTextKeepsTheTextWithLineBreaksBetweenBlocks(): void
    {
        $nodes = new RichTextNodes();
        $tree = $nodes->fromHtml('<p>First <strong>bold</strong> line<br>second</p><ul><li>One</li><li>Two</li></ul><p><a href="/x">Link</a></p>');

        self::assertSame("First bold line\nsecond\n\nOne\n\nTwo\n\nLink", $nodes->plainText($tree));
    }

    public function testPlainTextOfNothingIsEmpty(): void
    {
        self::assertSame('', (new RichTextNodes())->plainText([]));
    }

    public function testPlainTextSkipsMalformedNodes(): void
    {
        self::assertSame('ab', (new RichTextNodes())->plainText(['x', ['type' => 'text', 'text' => 'a'], ['type' => 'text', 'text' => 5], ['type' => 'element', 'tag' => 'em', 'children' => 'no'], ['type' => 'element', 'tag' => 'strong', 'children' => [['type' => 'text', 'text' => 'b']]]]));
    }
}
