<?php

/**
 * @package     TheLoom.Plugin
 * @subpackage  Content.DinkyGallery
 *
 * @copyright   Copyright (C) 2026 The Loom / Stefan Schulz. All rights reserved.
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * @link        https://www.the-loom.de
 */

namespace TheLoom\Plugin\Content\DinkyGallery\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Finds {gallery ...} shortcodes in article text and parses their attributes.
 *
 * Forms, all starting with "{gallery":
 *   {gallery my-folder}
 *   {gallery folder="my-folder" cards="4" size="80" loop="0" sort="desc" middle="close"}
 *   {gallery ...opening attrs...}path/or/file{/gallery}   (sigplus compatibility)
 *
 * Article text is HTML, so tags are dropped and entities decoded first. The bare form
 * is everything up to the closing brace, taken as the folder name. In the attribute
 * form (body contains "=") everything before the first name= is the folder, and the
 * name="value" pairs follow; an unusable value is ignored. The closing-tag form takes the folder (or single image file) from the text between
 * the tags; the opening attributes are parsed the same way, so any recognised
 * DinkyGallery attribute still applies while sigplus-only ones (width, height,
 * alignment, lightbox, …) are ignored; sigplus's deftitle becomes the alt text.
 *
 * @since  1.0.0
 */
final class Shortcode
{
    /**
     * Attributes a shortcode may carry, each overriding the matching plugin parameter.
     *
     * @var    string[]
     * @since  1.0.0
     */
    private const ATTRIBUTES = ['folder', 'cards', 'size', 'loop', 'sort', 'middle', 'gap', 'aspect'];

    /**
     * Extra keys kept from the opening tag even though they are not overrides: a
     * sigplus "default title" becomes the image alt text.
     *
     * @var    string[]
     * @since  1.3.0
     */
    private const PASSTHROUGH = ['deftitle'];

    /**
     * "{gallery" followed by something that ends the word: white space, "}", a tag or a
     * non-breaking space, literal or as an entity. "{gallery-xyz}" is someone else's.
     *
     * @var    string
     * @since  1.5.2
     */
    private const OPENING = '\{gallery(?=[\s}<]|\xC2\xA0|&(?:nbsp|\#160|\#x0*a0);)';

    /**
     * A whole tag, including the closing-tag form.
     *
     * @var    string
     * @since  1.5.2
     */
    private const TAG = self::OPENING . '[^}]*\}(?:[^{}]*\{/gallery\})?';

    /**
     * Locates every {gallery ...} in the given text.
     *
     * @param   string  $text  The raw article text.
     *
     * @return  list<array{raw:string, start:int, length:int, options:array<string,string>, skip:?string}>
     *          One entry per tag, in document order. Byte offsets. `skip` is non-null
     *          when the tag must be left untouched (currently only "code-block").
     *
     * @since   1.0.0
     */
    public function find(string $text): array
    {
        // Opening tag, then optionally "inner text {/gallery}" (sigplus form).
        $pattern = '~' . self::OPENING . '(?<body>[^}]*)\}(?:(?<inner>[^{}]*)\{/gallery\})?~i';

        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }

        $out = [];

        foreach ($matches as $m) {
            $raw     = $m[0][0];
            $start   = $m[0][1];
            $options = $this->parseBody($this->plainText($m['body'][0]));

            // Closing-tag form: the folder / file lives between the tags and wins.
            if (isset($m['inner'][1]) && $m['inner'][1] !== -1) {
                $options['folder'] = $this->plainText($m['inner'][0]);
            }

            $out[] = [
                'raw'     => $raw,
                'start'   => $start,
                'length'  => \strlen($raw),
                'options' => $options,
                'skip'    => $this->insideCodeOrPre(substr($text, 0, $start)) ? 'code-block' : null,
            ];
        }

        return $out;
    }

    /**
     * Takes away the paragraph around shortcodes that have it to themselves: a gallery
     * is a block, and inside <p> it would leave empty paragraphs behind. A paragraph
     * with other text, and anything in <code> / <pre>, stays as it is.
     *
     * @param   string  $text  The raw article text.
     *
     * @return  string
     *
     * @since   1.5.2
     */
    public function unwrap(string $text): string
    {
        $blank   = '(?:\s|\xC2\xA0|&(?:nbsp|\#160|\#x0*a0);|<br\b[^>]*>)*+';
        $pattern = '~<p(?:\s[^>]*)?>' . $blank . '((?:' . self::TAG . $blank . ')++)</p\s*>~i';

        $tags = function (array $m) use ($text): string {
            if ($this->insideCodeOrPre(substr($text, 0, $m[0][1]))) {
                return $m[0][0];
            }

            // The shortcodes only: what separated them was the paragraph's layout.
            preg_match_all('~' . self::TAG . '~i', $m[1][0], $found);

            return implode("\n", $found[0]);
        };

        return preg_replace_callback($pattern, $tags, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;
    }

    /**
     * Removes every shortcode, for the search index.
     *
     * @param   string  $text  The raw article text.
     *
     * @return  string
     *
     * @since   1.5.2
     */
    public function strip(string $text): string
    {
        return preg_replace('~' . self::TAG . '~i', '', $text) ?? $text;
    }

    /**
     * Article text is HTML: turns a piece of it back into what the author typed. Tags
     * go, entities are decoded, a non-breaking space is a space.
     *
     * @param   string  $html  A piece of article text.
     *
     * @return  string
     *
     * @since   1.5.2
     */
    private function plainText(string $html): string
    {
        // A line or paragraph break separates words; other tags do not.
        $html = preg_replace('~<br\b[^>]*>|</p\s*>~i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{A0}", ' ', $text));
    }

    /**
     * Parses a shortcode body into a partial options map (only the keys it carries).
     *
     * @param   string  $body  The plain text between "{gallery" and "}".
     *
     * @return  array<string,string>
     *
     * @since   1.0.0
     */
    private function parseBody(string $body): array
    {
        if ($body === '') {
            return [];
        }

        // Bare form: no "=" anywhere -> the whole body is the folder name.
        if (!str_contains($body, '=')) {
            return ['folder' => $body];
        }

        $body  = preg_replace('~(?<=\s|^)([A-Za-z_][\w:.\-]*)\s*=\s*~', '$1=', $body) ?? $body;
        $first = preg_match('~(?<=\s|^)[A-Za-z_][\w:.\-]*=~', $body, $m, PREG_OFFSET_CAPTURE) === 1
            ? $m[0][1]
            : \strlen($body);

        $opts = [];

        // Everything before the first name= is the folder, spaces and all.
        $folder = trim(substr($body, 0, $first));

        if ($folder !== '') {
            $opts['folder'] = $this->unquote($folder);
        }

        $pattern = '~(?<=\s|^)([A-Za-z_][\w:.\-]*)=(\'[^\']*\'|"[^"]*"|[^\s"\']+)(?=\s|$)~';

        preg_match_all($pattern, substr($body, $first), $pairs, PREG_SET_ORDER);

        foreach ($pairs as $pair) {
            $key = strtolower($pair[1]);

            if (!\in_array($key, self::ATTRIBUTES, true) && !\in_array($key, self::PASSTHROUGH, true)) {
                continue;
            }

            $value = $this->accept($key, $this->unquote($pair[2]));

            if ($value !== null) {
                $opts[$key] = $value;
            }
        }

        return $opts;
    }

    /**
     * Drops one pair of matching quotes around a value.
     *
     * @param   string  $value  The token.
     *
     * @return  string
     *
     * @since   1.5.2
     */
    private function unquote(string $value): string
    {
        return preg_match('~^(["\'])(.*)\1$~s', $value, $m) === 1 ? $m[2] : $value;
    }

    /**
     * Checks an attribute value. An unusable one is dropped, so that the plugin
     * setting applies instead.
     *
     * @param   string  $key    Attribute name, lower case.
     * @param   string  $value  Its unquoted value.
     *
     * @return  string|null  The value in its usual spelling, or null to ignore it.
     *
     * @since   1.5.2
     */
    private function accept(string $key, string $value): ?string
    {
        $word = strtolower(trim($value));

        return match ($key) {
            'cards'  => ctype_digit($word) && (int) $word > 0 ? $word : null,
            'size'   => preg_match('~^(\d+)\s*%?$~', $word, $m) === 1 ? $m[1] : null,
            'loop'   => match ($word) {
                '1', 'yes', 'true', 'on'  => '1',
                '0', 'no', 'false', 'off' => '0',
                default                   => null,
            },
            'sort'   => \in_array($word, ['asc', 'desc'], true) ? $word : null,
            'middle' => \in_array($word, ['close', 'none'], true) ? $word : null,
            default  => $value,
        };
    }

    /**
     * Best-effort test for whether an offset sits inside an unclosed <code> or <pre>.
     *
     * @param   string  $before  The article text preceding the shortcode.
     *
     * @return  boolean
     *
     * @since   1.0.0
     */
    private function insideCodeOrPre(string $before): bool
    {
        foreach (['code', 'pre'] as $tag) {
            $open  = preg_match_all('#<' . $tag . '(?:\s[^>]*)?>#i', $before);
            $close = preg_match_all('#</' . $tag . '\s*>#i', $before);

            if ($open > $close) {
                return true;
            }
        }

        return false;
    }
}
