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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use TheLoom\Plugin\Content\DinkyGallery\Helper\ImageInfo;

/**
 * Orientation and animation detection: header reading only.
 */
#[RequiresPhpExtension('gd')]
final class ImageInfoTest extends TestCase
{
    use TempImages;

    /**
     * @return array<string, array{int, bool}>
     */
    public static function orientations(): array
    {
        $cases = [];

        foreach (range(1, 8) as $o) {
            $cases["orientation $o, little endian"] = [$o, true];
            $cases["orientation $o, big endian"]    = [$o, false];
        }

        return $cases;
    }

    #[DataProvider('orientations')]
    public function testReadsTheOrientationAndSwapsTheSizeOnAQuarterTurn(int $orientation, bool $little): void
    {
        $path = $this->orient($this->jpeg('o.jpg', 400, 300), $orientation, $little);
        $info = ImageInfo::read($path);

        $this->assertSame($orientation, ImageInfo::jpegOrientation($path));
        $this->assertSame($orientation >= 5 ? [300, 400] : [400, 300], [$info['w'], $info['h']]);
    }

    public function testAJpegWithoutExifIsUpright(): void
    {
        $this->assertSame(1, ImageInfo::jpegOrientation($this->jpeg('a.jpg', 40, 30)));
    }

    public function testAnXmpSegmentBeforeTheExifOneIsSkipped(): void
    {
        $path = $this->orient($this->jpeg('a.jpg', 40, 30), 6);
        $xmp  = "http://ns.adobe.com/xap/1.0/\0<x/>";

        file_put_contents($path, substr_replace(
            file_get_contents($path),
            "\xFF\xE1" . pack('n', \strlen($xmp) + 2) . $xmp,
            2,
            0
        ));

        $this->assertSame(6, ImageInfo::jpegOrientation($path));
    }

    public function testACutOffExifSegmentCountsAsUpright(): void
    {
        $path = $this->orient($this->jpeg('a.jpg', 40, 30), 6);
        file_put_contents($path, substr(file_get_contents($path), 0, 18));

        $this->assertSame(1, ImageInfo::jpegOrientation($path));
    }

    public function testTellsAnimationsFromStills(): void
    {
        $still = imagecreatetruecolor(40, 30);
        imagepng($still, $this->dir . '/still.png');
        imagewebp($still, $this->dir . '/still.webp');
        imagedestroy($still);

        $this->assertFalse(ImageInfo::isAnimated($this->dir . '/still.png', \IMAGETYPE_PNG));
        $this->assertFalse(ImageInfo::isAnimated($this->dir . '/still.webp', \IMAGETYPE_WEBP));
        $this->assertTrue(ImageInfo::isAnimated($this->animatedPng('a.png', 40, 30), \IMAGETYPE_PNG));
        $this->assertTrue(ImageInfo::isAnimated($this->animatedWebp('a.webp', 40, 30), \IMAGETYPE_WEBP));
    }

    public function testAnUnreadableFileIsNull(): void
    {
        file_put_contents($this->dir . '/x.jpg', 'no image');

        $this->assertNull(ImageInfo::read($this->dir . '/x.jpg'));
    }
}
