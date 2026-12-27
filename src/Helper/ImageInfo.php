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
 * What the file itself says about an image: displayed size, type, EXIF orientation and
 * whether it is animated. Reads headers only, never decodes pixels.
 *
 * @since  1.5.2
 */
final class ImageInfo
{
    /**
     * Results of read(), keyed by path, mtime and size.
     *
     * @var    array<string, array{w:int, h:int, type:int, orientation:int}|null>
     * @since  1.5.2
     */
    private static array $cache = [];

    /**
     * Size, type and orientation of an image. Width and height are the ones a browser
     * displays, so they are swapped for the EXIF orientations that turn the picture by
     * a quarter. Cached for the request.
     *
     * @param   string  $path  Absolute file path.
     *
     * @return  array{w:int, h:int, type:int, orientation:int}|null  Null if unreadable.
     *
     * @since   1.5.2
     */
    public static function read(string $path): ?array
    {
        $key = $path . '|' . (int) @filemtime($path) . '|' . (int) @filesize($path);

        if (\array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        $info = @getimagesize($path);

        if ($info === false || empty($info[0]) || empty($info[1])) {
            return self::$cache[$key] = null;
        }

        $type        = (int) ($info[2] ?? 0);
        $orientation = $type === \IMAGETYPE_JPEG ? self::jpegOrientation($path) : 1;
        [$w, $h]     = $orientation >= 5 ? [$info[1], $info[0]] : [$info[0], $info[1]];

        return self::$cache[$key] = ['w' => (int) $w, 'h' => (int) $h, 'type' => $type, 'orientation' => $orientation];
    }

    /**
     * The EXIF orientation (1-8) of a JPEG; 1 when there is none. Reads the APP1 segment
     * itself, so the result does not depend on the exif extension being installed.
     *
     * @param   string  $path  Absolute file path.
     *
     * @return  integer
     *
     * @since   1.5.2
     */
    public static function jpegOrientation(string $path): int
    {
        $file = @fopen($path, 'rb');

        if ($file === false) {
            return 1;
        }

        try {
            if (fread($file, 2) !== "\xFF\xD8") {
                return 1;
            }

            // Walk the segments up to the image data.
            while (($marker = (string) fread($file, 2)) !== '' && \strlen($marker) === 2 && $marker[0] === "\xFF") {
                $code = \ord($marker[1]);

                if ($code === 0xFF) {
                    fseek($file, -1, \SEEK_CUR);

                    continue;
                }

                $length = self::number((string) fread($file, 2), false);

                if ($code === 0xDA || $code === 0xD9 || $length < 2) {
                    break;
                }

                if ($code !== 0xE1 || $length < 16) {
                    fseek($file, $length - 2, \SEEK_CUR);

                    continue;
                }

                $data = (string) fread($file, $length - 2);

                // XMP lives in an APP1 segment too.
                if (str_starts_with($data, "Exif\0\0")) {
                    return self::tiffOrientation(substr($data, 6));
                }
            }

            return 1;
        } finally {
            fclose($file);
        }
    }

    /**
     * Whether a WebP or PNG holds more than one frame. GD can only read a still: an
     * animated PNG loses all but the first frame, an animated WebP fails (with a fatal
     * error on some PHP versions, which nothing can catch).
     *
     * @param   string   $path  Absolute file path.
     * @param   integer  $type  IMAGETYPE_* of the file.
     *
     * @return  boolean
     *
     * @since   1.5.2
     */
    public static function isAnimated(string $path, int $type): bool
    {
        if ($type === \IMAGETYPE_WEBP) {
            $head = (string) @file_get_contents($path, false, null, 0, 21);

            // The animation flag of the extended header.
            return \strlen($head) === 21
                && str_starts_with($head, 'RIFF')
                && substr($head, 8, 8) === 'WEBPVP8X'
                && (\ord($head[20]) & 0x02) !== 0;
        }

        if ($type !== \IMAGETYPE_PNG) {
            return false;
        }

        $file = @fopen($path, 'rb');

        if ($file === false) {
            return false;
        }

        // An animated PNG announces itself with an acTL chunk ahead of the image data.
        fseek($file, 8);
        $animated = false;

        while (\strlen($chunk = (string) fread($file, 8)) === 8) {
            $name = substr($chunk, 4);

            if ($name === 'acTL' || $name === 'IDAT') {
                $animated = $name === 'acTL';

                break;
            }

            fseek($file, self::number(substr($chunk, 0, 4), false) + 4, \SEEK_CUR);
        }

        fclose($file);

        return $animated;
    }

    /**
     * Whether a PNG stores one byte per pixel (palette or grey), which GD reads with far
     * less memory than a true colour one.
     *
     * @param   string  $path  Absolute file path.
     *
     * @return  boolean
     *
     * @since   1.5.2
     */
    public static function isIndexedPng(string $path): bool
    {
        // The colour type byte of the IHDR chunk: 0 = grey, 3 = palette.
        return \in_array(@file_get_contents($path, false, null, 25, 1), ["\x00", "\x03"], true);
    }

    /**
     * The orientation tag from the first directory of a TIFF block.
     *
     * @param   string  $tiff  Bytes starting at the TIFF header.
     *
     * @return  integer
     *
     * @since   1.5.2
     */
    private static function tiffOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);

        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }

        $little = $order === 'II';
        $offset = self::number(substr($tiff, 4, 4), $little);
        $count  = self::number(substr($tiff, $offset, 2), $little);

        for ($i = 0; $i < $count; $i++) {
            $entry = substr($tiff, $offset + 2 + 12 * $i, 12);

            if (\strlen($entry) < 12) {
                break;
            }

            if (self::number(substr($entry, 0, 2), $little) === 0x0112) {
                $value = self::number(substr($entry, 8, 2), $little);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /**
     * An unsigned integer from raw bytes.
     *
     * @param   string   $bytes   The bytes; may be shorter than expected on a cut-off file.
     * @param   boolean  $little  Little endian.
     *
     * @return  integer
     *
     * @since   1.5.2
     */
    private static function number(string $bytes, bool $little): int
    {
        $bytes  = $little ? strrev($bytes) : $bytes;
        $number = 0;

        for ($i = 0, $length = \strlen($bytes); $i < $length; $i++) {
            $number = ($number << 8) | \ord($bytes[$i]);
        }

        return $number;
    }
}
