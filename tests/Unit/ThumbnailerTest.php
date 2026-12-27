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
use TheLoom\Plugin\Content\DinkyGallery\Helper\Thumbnailer;

/**
 * The GD thumbnail cache. Runs against real files in a temp directory — the whole
 * point of the class is filesystem behaviour (naming, hash invalidation, pruning) that
 * a mock could not exercise.
 */
#[RequiresPhpExtension('gd')]
final class ThumbnailerTest extends TestCase
{
    use TempImages;

    private function thumbDir(): string
    {
        return $this->dir . '/.thumbs';
    }

    public function testGeneratesRequestedWidthsAndSkipsUpscales(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);
        $t   = new Thumbnailer('.thumbs', 82);

        $result = $t->ensure($src, [480, 768, 1024, 1600, 2000], 0);

        $this->assertCount(3, $result['variants'], 'only 480 / 768 / 1024 are below the source width');
        $this->assertNull($result['large']);
        $this->assertSame([480, 768, 1024], array_column($result['variants'], 'w'));

        foreach ($result['variants'] as $v) {
            $file = $this->thumbDir() . '/' . $v['name'];
            $this->assertFileExists($file);
            $this->assertMatchesRegularExpression('/^src\.[0-9a-f]{8}\.\d+x\d+\.jpg$/', $v['name']);
            [$fw, $fh] = getimagesize($file);
            $this->assertSame($v['w'], $fw);
            $this->assertSame($v['h'], $fh);
        }
    }

    public function testAspectRatioIsKept(): void
    {
        $src    = $this->jpeg('src.jpg', 1600, 1000);
        $result = (new Thumbnailer('.thumbs', 82))->ensure($src, [800], 0);

        $this->assertSame(800, $result['variants'][0]['w']);
        $this->assertSame(500, $result['variants'][0]['h']);
    }

    public function testLargeDerivativeOnlyWhenOverTheCap(): void
    {
        $big   = $this->jpeg('big.jpg', 3000, 2000);
        $small = $this->jpeg('small.jpg', 1600, 1000);
        $t     = new Thumbnailer('.thumbs', 82);

        $over = $t->ensure($big, [], 1920);
        $this->assertNotNull($over['large']);
        $this->assertSame(1920, $over['large']['w']);
        $this->assertSame(1280, $over['large']['h']);
        $this->assertFileExists($this->thumbDir() . '/' . $over['large']['name']);
        $this->assertStringContainsString('.large-1920x1280.jpg', $over['large']['name']);

        $under = $t->ensure($small, [], 1920);
        $this->assertNull($under['large'], 'a source within the cap is served as-is');
    }

    public function testNoCacheFolderWhenNothingToGenerate(): void
    {
        $src = $this->jpeg('src.jpg', 1200, 800);
        (new Thumbnailer('.thumbs', 82))->ensure($src, [1600, 2000], 0);

        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    public function testSecondCallReusesInsteadOfRegenerating(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);
        $t   = new Thumbnailer('.thumbs', 82);

        $t->ensure($src, [480, 768], 0);
        $afterFirst = $t->stats();
        $this->assertSame(2, $afterFirst['made']);

        $t->ensure($src, [480, 768], 0);
        $afterSecond = $t->stats();
        $this->assertSame(2, $afterSecond['made'], 'nothing new was written');
        $this->assertSame(2, $afterSecond['reused'] - $afterFirst['reused']);
    }

    public function testReplacingTheSourceInvalidatesAndPrunes(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);
        $t   = new Thumbnailer('.thumbs', 82, null, 0);

        $first = $t->ensure($src, [480, 768], 0);
        $oldNames = array_column($first['variants'], 'name');

        // Simulate a re-upload under the same name: same dimensions, different bytes + mtime.
        $this->jpeg('src.jpg', 1600, 1000);
        touch($src, time() + 120);
        clearstatcache();

        $second = $t->ensure($src, [480, 768], 0);
        $newNames = array_column($second['variants'], 'name');

        $this->assertNotSame($oldNames, $newNames, 'the hash segment changed');

        $t->prune($this->thumbDir(), $newNames);

        foreach ($oldNames as $n) {
            $this->assertFileDoesNotExist($this->thumbDir() . '/' . $n);
        }
        foreach ($newNames as $n) {
            $this->assertFileExists($this->thumbDir() . '/' . $n);
        }
        $this->assertGreaterThan(0, $t->stats()['pruned']);
    }

    public function testPruneLeavesForeignFilesAlone(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);
        $t   = new Thumbnailer('.thumbs', 82, null, 0);
        $t->ensure($src, [480], 0);

        file_put_contents($this->thumbDir() . '/notes.txt', 'keep me');
        file_put_contents($this->thumbDir() . '/src.deadbeef.999x999.jpg', 'stale, matches the pattern');

        $t->prune($this->thumbDir(), []); // keep nothing that we generated

        $this->assertFileExists($this->thumbDir() . '/notes.txt');
        $this->assertFileDoesNotExist($this->thumbDir() . '/src.deadbeef.999x999.jpg');
    }

    public function testPruneRemovesAnEmptiedCacheFolder(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);
        $t   = new Thumbnailer('.thumbs', 82, null, 0);
        $t->ensure($src, [480, 768], 0);

        $this->assertDirectoryExists($this->thumbDir());

        $t->prune($this->thumbDir(), []); // nothing kept -> all generated files go -> folder goes

        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    public function testUnsupportedFormatFallsBackToEmpty(): void
    {
        $txt = $this->dir . '/notanimage.jpg';
        file_put_contents($txt, 'this is not a JPEG');

        $result = (new Thumbnailer('.thumbs', 82))->ensure($txt, [480], 1920);

        $this->assertSame(['variants' => [], 'large' => null, 'keep' => []], $result);
        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    public function testQualityIsPartOfTheCacheKey(): void
    {
        $src = $this->jpeg('src.jpg', 1600, 1000);

        $a = (new Thumbnailer('.thumbs', 60))->ensure($src, [480], 0)['variants'][0]['name'];
        $b = (new Thumbnailer('.thumbs', 90))->ensure($src, [480], 0)['variants'][0]['name'];

        $this->assertNotSame($a, $b);
    }

    public function testWebPKeepsTheSourceFormatWhenGdSupportsIt(): void
    {
        if (!(gd_info()['WebP Support'] ?? false)) {
            $this->markTestSkipped('this GD build has no WebP support');
        }

        $im   = imagecreatetruecolor(1600, 1000);
        $path = $this->dir . '/src.webp';
        imagewebp($im, $path, 80);
        imagedestroy($im);

        $result = (new Thumbnailer('.thumbs', 82))->ensure($path, [480], 0);

        $this->assertCount(1, $result['variants']);
        $this->assertStringEndsWith('.webp', $result['variants'][0]['name']);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function iniSizes(): array
    {
        return [
            'unlimited' => ['-1', -1],
            'megabytes' => ['128M', 134217728],
            'lowercase' => ['256m', 268435456],
            'gigabytes' => ['1G', 1073741824],
            'kilobytes' => ['512K', 524288],
            'bytes'     => ['1048576', 1048576],
        ];
    }

    #[DataProvider('iniSizes')]
    public function testParsesIniSizes(string $value, int $bytes): void
    {
        $this->assertSame($bytes, Thumbnailer::parseBytes($value));
    }

    public function testTheMemoryEstimateSortsOutWhatCannotBeResized(): void
    {
        $used  = 12 * 1048576;
        $small = Thumbnailer::estimateBytes(6000 * 4000, 1920 * 1280);
        $big   = Thumbnailer::estimateBytes(8000 * 6000, 1920 * 1440);

        $this->assertTrue(Thumbnailer::fitsMemory($small, '128M', $used), '24 MP fits into 128M');
        $this->assertFalse(Thumbnailer::fitsMemory($big, '128M', $used), '48 MP does not');
        $this->assertTrue(Thumbnailer::fitsMemory($big, '1G', $used));
        $this->assertTrue(Thumbnailer::fitsMemory($big, '-1', $used));
    }

    /**
     * A wrong estimate ends in a fatal error on the site, so hold it against what GD
     * really takes.
     */
    public function testTheMemoryEstimateCoversWhatGdAllocates(): void
    {
        foreach (['jpg' => 4.1, 'webp' => 4.1, 'png' => 8.25] as $ext => $perPixel) {
            $path = $this->dir . '/src.' . $ext;
            $im   = imagecreatetruecolor(3000, 2000);
            ['jpg' => 'imagejpeg', 'webp' => 'imagewebp', 'png' => 'imagepng'][$ext]($im, $path);
            imagedestroy($im);
            unset($im);

            $before = memory_get_usage();
            memory_reset_peak_usage();
            (new Thumbnailer('.thumbs', 82))->ensure($path, [480, 768], 1920);
            $taken = memory_get_peak_usage() - $before;

            // The reserve on top of the image buffers is not meant to be needed here.
            $buffers = Thumbnailer::estimateBytes(6000000, 1920 * 1280, $perPixel) - 8 * 1048576;

            $this->assertLessThanOrEqual($buffers + 2 * 1048576, $taken, $ext);
        }
    }

    public function testASourceThatDoesNotFitIntoMemoryIsLeftAlone(): void
    {
        $src   = $this->jpeg('huge.jpg', 4000, 3000);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 24 * 1048576));

        try {
            $t      = new Thumbnailer('.thumbs', 82);
            $result = $t->ensure($src, [480], 1920);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertSame(['variants' => [], 'large' => null, 'keep' => []], $result);
        $this->assertSame(2, $t->stats()['skipped']);
        $this->assertStringContainsString('huge.jpg: original served', $t->notes()[0]);
        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    public function testAnAnimatedWebpIsServedAsTheOriginal(): void
    {
        $src = $this->animatedWebp('anim.webp', 800, 600);
        $this->assertSame([800, 600], \array_slice(getimagesize($src), 0, 2));

        $t      = new Thumbnailer('.thumbs', 82);
        $result = $t->ensure($src, [480], 0);

        $this->assertSame(['variants' => [], 'large' => null, 'keep' => []], $result);
        $this->assertSame(0, $t->stats()['skipped'], 'GD is not even asked');
        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    public function testGifsAndAnimatedPngsGetNoCopies(): void
    {
        $im = imagecreatetruecolor(1600, 1000);
        imagegif($im, $this->dir . '/a.gif');
        imagedestroy($im);

        $t = new Thumbnailer('.thumbs', 82);

        foreach ([$this->dir . '/a.gif', $this->animatedPng('a.png', 1600, 1000)] as $src) {
            $this->assertSame(['variants' => [], 'large' => null, 'keep' => []], $t->ensure($src, [480], 1000), $src);
        }

        $this->assertDirectoryDoesNotExist($this->thumbDir());
    }

    /**
     * The corners (top left, top right, bottom left, bottom right) a browser shows for
     * the stored quadrants red, green / blue, white.
     *
     * @return array<string, array{int, string}>
     */
    public static function displayedCorners(): array
    {
        return [
            '1 as stored'       => [1, 'RGBW'],
            '2 mirrored'        => [2, 'GRWB'],
            '3 upside down'     => [3, 'WBGR'],
            '4 flipped'         => [4, 'BWRG'],
            '5 transposed'      => [5, 'RBGW'],
            '6 quarter turn'    => [6, 'BRWG'],
            '7 transversed'     => [7, 'WGBR'],
            '8 three quarters'  => [8, 'GWRB'],
        ];
    }

    #[DataProvider('displayedCorners')]
    public function testEveryCopyIsTurnedAsTheExifOrientationSays(int $orientation, string $corners): void
    {
        $src    = $this->orient($this->quadrants('o.jpg', 1200, 800), $orientation);
        $result = (new Thumbnailer('.thumbs', 82))->ensure($src, [480, 600], 900);
        $turned = $orientation >= 5;

        $this->assertSame([480, 600], array_column($result['variants'], 'w'));
        $this->assertSame($turned ? [600, 900] : [900, 600], [$result['large']['w'], $result['large']['h']]);

        foreach ([...$result['variants'], $result['large']] as $copy) {
            $im = imagecreatefromjpeg($this->thumbDir() . '/' . $copy['name']);
            $this->assertSame([$copy['w'], $copy['h']], [imagesx($im), imagesy($im)], $copy['name']);

            $seen = '';

            foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as [$x, $y]) {
                $rgb   = imagecolorat($im, intdiv($copy['w'] * $x, 4), intdiv($copy['h'] * $y, 4));
                [$r, $g, $b] = [$rgb >> 16 & 255, $rgb >> 8 & 255, $rgb & 255];
                $seen .= min($r, $g, $b) > 180 ? 'W' : ($r > 150 ? 'R' : ($g > 150 ? 'G' : 'B'));
            }

            $this->assertSame($corners, $seen, $copy['name']);
        }
    }

    public function testNoOfferedPngCopyIsLargerThanItsSource(): void
    {
        // Flat blocks in 16 colours, like a screenshot: tiny as it is, bloated once resampled.
        mt_srand(7);
        $im = imagecreate(1400, 900);

        for ($i = 0; $i < 16; $i++) {
            imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        }

        for ($y = 0; $y < 900; $y += 12) {
            for ($x = 0; $x < 1400; $x += mt_rand(8, 30)) {
                imagefilledrectangle($im, $x, $y, $x + mt_rand(2, 20), $y + mt_rand(3, 9), mt_rand(0, 15));
            }
        }

        $src = $this->dir . '/shot.png';
        imagepng($im, $src, 9);
        imagedestroy($im);

        $t      = new Thumbnailer('.thumbs', 82);
        $result = $t->ensure($src, [480, 768, 1024], 0);

        foreach ($result['variants'] as $copy) {
            $this->assertLessThan(filesize($src), filesize($this->thumbDir() . '/' . $copy['name']));
        }

        $this->assertLessThan(3, \count($result['variants']), 'the case under test: at least one copy is refused');
        $this->assertCount(3, $result['keep'], 'a marker stands in for each refused copy');

        $before = $t->stats();
        $t->prune($this->thumbDir(), $result['keep']);
        $again = $t->ensure($src, [480, 768, 1024], 0);

        $this->assertSame($result, $again);
        $this->assertSame($before['made'], $t->stats()['made']);
        $this->assertSame($before['skipped'], $t->stats()['skipped'], 'refused copies are not tried again');
        $this->assertSame(0, $t->stats()['pruned'], 'markers survive pruning');
    }

    public function testQualityDoesNotChangeThePngSize(): void
    {
        $im = imagecreatetruecolor(1600, 1000);

        for ($i = 0; $i < 200; $i++) {
            imagefilledellipse($im, ($i * 97) % 1600, ($i * 53) % 1000, 120, 90, ($i * 123457) % 0xFFFFFF);
        }

        imagepng($im, $this->dir . '/a.png', 0);
        imagedestroy($im);

        $sizes = [];

        foreach ([60, 100] as $quality) {
            $copy    = (new Thumbnailer('.thumbs', $quality))->ensure($this->dir . '/a.png', [480], 0);
            $sizes[] = filesize($this->thumbDir() . '/' . $copy['variants'][0]['name']);
        }

        $this->assertSame($sizes[0], $sizes[1]);
    }

    public function testCopiesPastTheTimeBudgetWaitForALaterRequest(): void
    {
        $a = $this->jpeg('a.jpg', 1600, 1000);
        $b = $this->jpeg('b.jpg', 1600, 1000);
        $t = new Thumbnailer('.thumbs', 82, 0.000001);

        $this->assertCount(2, $t->ensure($a, [480, 768], 0)['variants'], 'one image is always finished');
        $this->assertSame([], $t->ensure($b, [480, 768], 0)['variants']);
        $this->assertSame(2, $t->stats()['made']);
        $this->assertSame(2, $t->stats()['deferred']);

        $next = new Thumbnailer('.thumbs', 82, 0.000001);
        $this->assertCount(2, $next->ensure($a, [480, 768], 0)['variants'], 'existing copies cost no budget');
        $this->assertCount(2, $next->ensure($b, [480, 768], 0)['variants']);
    }

    /**
     * @return array<string, array{int, float}>
     */
    public static function budgets(): array
    {
        return ['usual' => [30, 5.0], 'short' => [9, 3.0], 'unlimited' => [0, 5.0]];
    }

    #[DataProvider('budgets')]
    public function testDefaultBudget(int $maxExecutionTime, float $seconds): void
    {
        $this->assertSame($seconds, Thumbnailer::defaultBudget($maxExecutionTime));
    }
}
