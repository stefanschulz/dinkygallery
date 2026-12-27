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

/**
 * Real image files in a temp directory, including the ones GD cannot write itself:
 * EXIF-rotated JPEG, animated WebP, animated PNG.
 */
trait TempImages
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dg-thumb-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->dir);
    }

    private function rrmdir(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->rrmdir($path . '/' . $e);
            }
        }

        @rmdir($path);
    }

    private function jpeg(string $name, int $w, int $h): string
    {
        $im   = imagecreatetruecolor($w, $h);
        $path = $this->dir . '/' . $name;
        imagejpeg($im, $path, 90);
        imagedestroy($im);

        return $path;
    }

    /**
     * A JPEG whose quadrants are red (top left), green (top right), blue (bottom left)
     * and white (bottom right) as stored.
     */
    private function quadrants(string $name, int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 220, 30, 30));
        imagefilledrectangle($im, intdiv($w, 2), 0, $w, intdiv($h, 2), imagecolorallocate($im, 30, 200, 30));
        imagefilledrectangle($im, 0, intdiv($h, 2), intdiv($w, 2), $h, imagecolorallocate($im, 30, 30, 220));
        imagefilledrectangle($im, intdiv($w, 2), intdiv($h, 2), $w, $h, imagecolorallocate($im, 240, 240, 240));

        $path = $this->dir . '/' . $name;
        imagejpeg($im, $path, 90);
        imagedestroy($im);

        return $path;
    }

    /**
     * Splices an EXIF segment holding only the orientation tag into a JPEG.
     */
    private function orient(string $jpeg, int $orientation, bool $little = true): string
    {
        $tiff = $little
            ? "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0)
            : "MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);
        $data = "Exif\0\0" . $tiff;

        file_put_contents($jpeg, substr_replace(
            file_get_contents($jpeg),
            "\xFF\xE1" . pack('n', \strlen($data) + 2) . $data,
            2,
            0
        ));

        return $jpeg;
    }

    private function animatedWebp(string $name, int $w, int $h): string
    {
        $chunk = static fn (string $id, string $data): string
            => $id . pack('V', \strlen($data)) . $data . (\strlen($data) % 2 ? "\0" : '');
        $u24   = static fn (int $n): string => substr(pack('V', $n), 0, 3);

        $frames = '';

        foreach ([0x0000FF, 0x00FF00] as $colour) {
            $im = imagecreatetruecolor($w, $h);
            imagefilledrectangle($im, 0, 0, $w, $h, $colour);
            ob_start();
            imagewebp($im, null, 80);
            // Everything after "RIFF....WEBP" is the frame's own bitstream chunk.
            $stream = substr((string) ob_get_clean(), 12);
            imagedestroy($im);

            $frames .= $chunk('ANMF', $u24(0) . $u24(0) . $u24($w - 1) . $u24($h - 1) . $u24(100) . "\0" . $stream);
        }

        $body = 'WEBP'
            . $chunk('VP8X', "\x02\0\0\0" . $u24($w - 1) . $u24($h - 1))
            . $chunk('ANIM', "\0\0\0\0\0\0")
            . $frames;

        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'RIFF' . pack('V', \strlen($body)) . $body);

        return $path;
    }

    private function animatedPng(string $name, int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        $data = 'acTL' . pack('NN', 2, 0);
        $path = $this->dir . '/' . $name;

        // Right after IHDR (8 signature + 25 chunk bytes).
        file_put_contents($path, substr_replace($png, pack('N', 8) . $data . pack('N', crc32($data)), 33, 0));

        return $path;
    }
}
