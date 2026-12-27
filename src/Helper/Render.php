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
 * Builds the server-rendered markup for a gallery: the scroll-snap card carousel for
 * HTML pages, or a plain linked list for feeds / component views / print.
 *
 * The class names and data-* attributes here are the contract the CSS and JS rely on
 * - keep them stable.
 *
 * @since  1.0.0
 */
final class Render
{
    /**
     * Renders the in-article carousel.
     *
     * @param   list<array{url:string, src:string, srcset:string, full:string, alt:string, w:?int, h:?int}>  $images  Image list.
     * @param   array{
     *     cards: mixed, size: mixed, loop: mixed, middle: mixed, gap: string, aspect: string,
     *     sizes: string, card_min: string, backdrop: int, lb_color: string, lb_pad: string, lb_aspect: string
     * }  $o  Resolved options.
     * @param   array{carousel:string, prev:string, next:string}  $labels  Translated ARIA labels.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    public static function carousel(array $images, array $o, array $labels): string
    {
        $cards  = max(1, (int) $o['cards']);
        $size   = min(100, max(10, (int) $o['size']));
        $loop   = (int) $o['loop'] === 1 ? '1' : '0';
        $middle = $o['middle'] === 'close' ? 'close' : 'none';

        $style = 'style="' . self::e(
            '--dg-cards:' . $cards
            . ';--dg-gap:' . $o['gap']
            . ';--dg-aspect:' . $o['aspect']
            . ';--dg-card-min:' . $o['card_min']
        ) . '"';

        $html = '<div class="dg" data-dg data-cards="' . $cards . '" data-size="' . $size . '"'
            . ' data-loop="' . $loop . '" data-middle="' . $middle . '" data-backdrop="' . (int) $o['backdrop'] . '"'
            . ' data-lb-color="' . self::e($o['lb_color']) . '" data-lb-pad="' . self::e($o['lb_pad']) . '"'
            . ' data-lb-aspect="' . self::e($o['lb_aspect']) . '"'
            . ' ' . $style . ' role="group" aria-label="' . self::e($labels['carousel']) . '">';

        $html .= '<button type="button" class="dg-arrow dg-arrow--prev" aria-label="' . self::e($labels['prev']) . '" hidden></button>';
        $html .= '<ul class="dg-track" role="list">';

        $total = \count($images);

        $sizes = trim((string) ($o['sizes'] ?? '')) !== '' ? ' sizes="' . self::e((string) $o['sizes']) . '"' : '';

        foreach ($images as $i => $img) {
            $src  = self::e($img['src'] ?? $img['url']);
            $full = self::e($img['full'] ?? $img['url']);
            $set  = trim((string) ($img['srcset'] ?? '')) !== ''
                ? ' srcset="' . self::e($img['srcset']) . '"' . $sizes
                : '';
            $wh   = ($img['w'] && $img['h']) ? ' width="' . (int) $img['w'] . '" height="' . (int) $img['h'] . '"' : '';

            // A "1 / N" count sits on the first card (no-JS baseline); the script
            // then moves it onto the first *visible* card and updates the number.
            $count = ($i === 0 && $total > 1)
                ? '<span class="dg-count" aria-hidden="true">1 / ' . $total . '</span>'
                : '';

            // Named so the script can fall back to it if the server will not serve a copy.
            $url      = self::e($img['url']);
            $original = ($url !== $src || $url !== $full) ? ' data-original="' . $url . '"' : '';

            $html .= '<li class="dg-card">'
                . '<a class="dg-card__link" href="' . $full . '" data-full="' . $full . '"' . $original . '>'
                . '<img class="dg-card__img" src="' . $src . '" alt="' . self::e($img['alt']) . '"' . $set
                . ' loading="lazy" decoding="async"' . $wh . '>'
                . $count
                . '</a></li>';
        }

        $html .= '</ul>';
        $html .= '<button type="button" class="dg-arrow dg-arrow--next" aria-label="' . self::e($labels['next']) . '" hidden></button>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Renders the no-JS / non-HTML fallback: a plain list of linked images.
     *
     * @param   list<array{url:string, alt:string, w:?int, h:?int}>  $images  Image list.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    public static function plain(array $images): string
    {
        $html = '<ul class="dg-plain">';

        foreach ($images as $img) {
            $url = self::e($img['url']);

            $html .= '<li><a href="' . $url . '"><img src="' . $url . '" alt="' . self::e($img['alt']) . '"></a></li>';
        }

        return $html . '</ul>';
    }

    /**
     * HTML-attribute escape.
     *
     * @param   string  $value  Raw value.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private static function e(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES, 'UTF-8');
    }
}
