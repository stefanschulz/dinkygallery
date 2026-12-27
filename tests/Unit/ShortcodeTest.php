<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  Content.DinkyGallery
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * @link        https://www.the-loom.de
 */

namespace TheLoom\Plugin\Content\DinkyGallery\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheLoom\Plugin\Content\DinkyGallery\Helper\Shortcode;

/**
 * The shortcode scanner. It has to recognise three syntaxes ({gallery folder},
 * {gallery attr="..."} and the sigplus {gallery}path{/gallery} form), report byte
 * offsets the caller can splice at, and leave a tag inside <code>/<pre> alone.
 */
final class ShortcodeTest extends TestCase
{
    private function find(string $text): array
    {
        return (new Shortcode())->find($text);
    }

    public function testNothingToFind(): void
    {
        $this->assertSame([], $this->find(''));
        $this->assertSame([], $this->find('An article with no gallery in it.'));
    }

    public function testWordBoundary(): void
    {
        // "{galleryfoo}" is not "{gallery ...}".
        $this->assertSame([], $this->find('{galleryfoo}'));
    }

    public function testBareForm(): void
    {
        $matches = $this->find('{gallery my-folder}');

        $this->assertCount(1, $matches);
        $this->assertSame(0, $matches[0]['start']);
        $this->assertSame('{gallery my-folder}', $matches[0]['raw']);
        $this->assertSame(19, $matches[0]['length']);
        $this->assertSame(['folder' => 'my-folder'], $matches[0]['options']);
        $this->assertNull($matches[0]['skip']);
    }

    public function testBareEmptyTag(): void
    {
        $matches = $this->find('{gallery}');

        $this->assertCount(1, $matches);
        $this->assertSame([], $matches[0]['options']);
    }

    public function testNestedFolderPath(): void
    {
        $this->assertSame(
            ['folder' => 'events/2026/summer'],
            $this->find('{gallery events/2026/summer}')[0]['options']
        );
    }

    public function testAttributeForm(): void
    {
        $options = $this->find(
            '{gallery folder="x" cards="4" size="80" loop="0" sort="desc" middle="close" gap="12px" aspect="16:9"}'
        )[0]['options'];

        $this->assertSame(
            [
                'folder' => 'x',
                'cards'  => '4',
                'size'   => '80',
                'loop'   => '0',
                'sort'   => 'desc',
                'middle' => 'close',
                'gap'    => '12px',
                'aspect' => '16:9',
            ],
            $options
        );
    }

    public function testBareTokensAndLeadingFolder(): void
    {
        // A leading word with no name= is still the folder; unquoted values are fine.
        $options = $this->find('{gallery my-pics cards=4 size=80}')[0]['options'];

        $this->assertSame(['folder' => 'my-pics', 'cards' => '4', 'size' => '80'], $options);
    }

    public function testUnknownAttributesAreDropped(): void
    {
        $options = $this->find('{gallery folder="x" bogus="y" width="500"}')[0]['options'];

        $this->assertSame(['folder' => 'x'], $options);
    }

    public function testDeftitleIsKept(): void
    {
        // Not an override, but carried through to become the images' alt text.
        $options = $this->find('{gallery folder="x" deftitle="Our Trip"}')[0]['options'];

        $this->assertSame(['folder' => 'x', 'deftitle' => 'Our Trip'], $options);
    }

    public function testClosingTagForm(): void
    {
        $matches = $this->find('{gallery}my-folder{/gallery}');

        $this->assertCount(1, $matches);
        $this->assertSame('my-folder', $matches[0]['options']['folder']);
        $this->assertSame('{gallery}my-folder{/gallery}', $matches[0]['raw']);
    }

    public function testClosingTagWithOpeningAttributes(): void
    {
        $options = $this->find('{gallery cards="4" size="90"}path/to/pics{/gallery}')[0]['options'];

        $this->assertSame(['cards' => '4', 'size' => '90', 'folder' => 'path/to/pics'], $options);
    }

    public function testInnerTextWinsOverBodyFolder(): void
    {
        $options = $this->find('{gallery folder="from-body"}from/inner{/gallery}')[0]['options'];

        $this->assertSame('from/inner', $options['folder']);
    }

    public function testInnerTextIsTrimmed(): void
    {
        $options = $this->find("{gallery}  spaced/path  {/gallery}")[0]['options'];

        $this->assertSame('spaced/path', $options['folder']);
    }

    public function testMultipleGalleriesInDocumentOrder(): void
    {
        $text    = 'intro {gallery a} middle {gallery folder="b" cards="2"} end';
        $matches = $this->find($text);

        $this->assertCount(2, $matches);
        $this->assertSame('a', $matches[0]['options']['folder']);
        $this->assertSame('b', $matches[1]['options']['folder']);
        $this->assertLessThan($matches[1]['start'], $matches[0]['start']);
    }

    public function testOffsetsAndLengthSpliceExactly(): void
    {
        // What the Extension relies on: substr($text, start, length) is the raw tag.
        $text = "before {gallery über/pfad} after";

        foreach ($this->find($text) as $m) {
            $this->assertSame($m['raw'], substr($text, $m['start'], $m['length']));
        }
    }

    public function testSkippedInsidePre(): void
    {
        $this->assertSame('code-block', $this->find('<pre>{gallery x}</pre>')[0]['skip']);
        $this->assertSame('code-block', $this->find('<code>{gallery x}</code>')[0]['skip']);
    }

    public function testNotSkippedWhenBlockClosedBefore(): void
    {
        $this->assertNull($this->find('<pre>sample</pre> then {gallery x}')[0]['skip']);
    }

    public function testSkipIsPerTag(): void
    {
        // First tag inside an open <code>, second after it closes.
        $matches = $this->find('<code>{gallery a}</code> {gallery b}');

        $this->assertSame('code-block', $matches[0]['skip']);
        $this->assertNull($matches[1]['skip']);
    }

    /**
     * Shortcodes as an HTML editor stores them.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function markup(): array
    {
        return [
            'ampersand'           => ['{gallery Rock &amp; Roll}', ['folder' => 'Rock & Roll']],
            'nbsp in a name'      => ['{gallery mein&nbsp;ordner}', ['folder' => 'mein ordner']],
            'literal nbsp'        => ["{gallery mein\u{A0}ordner}", ['folder' => 'mein ordner']],
            'nbsp between pairs'  => ['{gallery folder="x"&nbsp;cards="4"}', ['folder' => 'x', 'cards' => '4']],
            'nbsp after the name' => ['{gallery&nbsp;x}', ['folder' => 'x']],
            'tags between'        => ['{gallery}<span>gallery-02</span>{/gallery}', ['folder' => 'gallery-02']],
            'paragraphs between'  => ['{gallery}</p><p>a/b</p><p>{/gallery}', ['folder' => 'a/b']],
            'tags in the body'    => ['{gallery <strong>pics</strong>}', ['folder' => 'pics']],
            'encoded alt text'    => ['{gallery folder="x" deftitle="M&amp;S"}', ['folder' => 'x', 'deftitle' => 'M&S']],
            // Decoded, so that Folder::resolve() sees the dots and refuses them.
            'encoded dots'        => ['{gallery &#46;&#46;/x}', ['folder' => '../x']],
        ];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('markup')]
    public function testReadsArticleHtmlAsTheAuthorTypedIt(string $tag, array $options): void
    {
        $matches = $this->find("a $tag b");

        $this->assertCount(1, $matches);
        $this->assertSame($options, $matches[0]['options']);
        $this->assertSame($tag, substr("a $tag b", $matches[0]['start'], $matches[0]['length']));
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function bodies(): array
    {
        $x = ['folder' => 'x'];

        return [
            'umlaut and space'    => ['über uns cards="4"', ['folder' => 'über uns', 'cards' => '4']],
            'name with a space'   => ['mein ordner cards="4"', ['folder' => 'mein ordner', 'cards' => '4']],
            'quoted leading name' => ["'mein ordner' cards=4", ['folder' => 'mein ordner', 'cards' => '4']],
            'spaces around ='     => ['x cards = 4', $x + ['cards' => '4']],
            'unquoted umlaut'     => ['folder=über', ['folder' => 'über']],
            'quotes inside'       => ['x deftitle=\'Say "hi"\'', $x + ['deftitle' => 'Say "hi"']],
            'empty cards'         => ['x cards=""', $x],
            'word for cards'      => ['x cards="abc"', $x],
            'no cards'            => ['x cards="0"', $x],
            'empty size'          => ['x size=""', $x],
            'percent size'        => ['x size="80%"', $x + ['size' => '80']],
            'loop yes'            => ['x loop="yes"', $x + ['loop' => '1']],
            'loop off'            => ['x loop="OFF"', $x + ['loop' => '0']],
            'loop nonsense'       => ['x loop="maybe"', $x],
            'sort capitals'       => ['x sort="DESC"', $x + ['sort' => 'desc']],
            'sort nonsense'       => ['x sort="random"', $x],
            'middle nonsense'     => ['x middle="x"', $x],
        ];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('bodies')]
    public function testFolderNamesAndAttributeValues(string $body, array $options): void
    {
        $this->assertSame($options, $this->find("{gallery $body}")[0]['options']);
    }

    public function testAnotherExtensionsShortcodeIsLeftAlone(): void
    {
        $text = 'a {gallery-xyz a} b {galleryfoo} c';

        $this->assertSame([], $this->find($text));
        $this->assertSame($text, (new Shortcode())->strip($text));
    }

    public function testStripRemovesEveryForm(): void
    {
        $text = 'a{gallery}b{gallery x}c{gallery folder="x"}d{gallery}x{/gallery}e{gallery&nbsp;x}f';

        $this->assertSame('abcdef', (new Shortcode())->strip($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function paragraphs(): array
    {
        return [
            'alone'            => ['<p>{gallery x}</p>', '{gallery x}'],
            'attributes, br'   => ["<p class=\"c\">\n {gallery x}<br />&nbsp;</p>", '{gallery x}'],
            'two of them'      => ['<p>{gallery a}<br>{gallery b}</p>', "{gallery a}\n{gallery b}"],
            'closing form'     => ['<p>{gallery}x{/gallery}</p>', '{gallery}x{/gallery}'],
            'across lines'     => ['<p>{gallery}</p><p>x</p><p>{/gallery}</p>', '{gallery}</p><p>x</p><p>{/gallery}'],
            'neighbours stay'  => ['<p>a</p><p>{gallery x}</p><p>b</p>', '<p>a</p>{gallery x}<p>b</p>'],
            'text beside it'   => ['<p>see {gallery x}</p>', '<p>see {gallery x}</p>'],
            'text between two' => ['<p>{gallery a} and {gallery b}</p>', '<p>{gallery a} and {gallery b}</p>'],
            'inside pre'       => ['<pre><p>{gallery x}</p></pre>', '<pre><p>{gallery x}</p></pre>'],
            'not ours'         => ['<p>{gallery-xyz a}</p>', '<p>{gallery-xyz a}</p>'],
        ];
    }

    #[DataProvider('paragraphs')]
    public function testUnwrapsAParagraphThatOnlyHoldsShortcodes(string $in, string $out): void
    {
        $this->assertSame($out, (new Shortcode())->unwrap($in));
    }
}
