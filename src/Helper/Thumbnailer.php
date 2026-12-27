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
 * Generates and caches width-scaled copies of an image next to the original, in a
 * subfolder of the gallery folder (default ".thumbs"), using GD only.
 *
 * A derivative's file name carries an 8-char hash of the generator version and of the
 * source's mtime + size + the quality setting, so replacing an image under the same name
 * yields a new hash and the copy is regenerated on the next render. prune() removes
 * derivatives whose name is no longer current (stale hash, dropped width, deleted source).
 *
 * No cropping: every copy keeps the source aspect ratio and is turned the way the EXIF
 * orientation says, because GD writes no EXIF. A source GD cannot read, write or keep
 * intact (AVIF, GIF, animations) gets no copy and the caller serves the original. So does
 * a copy that would not be smaller than its source, remembered by an empty marker file.
 *
 * Running out of memory or time is fatal in PHP and cannot be caught, so both are checked
 * up front: an image that does not fit into memory_limit is skipped, and once the time
 * budget of the request is spent the remaining copies wait for a later request.
 *
 * @since  1.5.0
 */
final class Thumbnailer
{
    /**
     * Part of every cache key. Raise it whenever the same source would now be written
     * differently, so copies made by an older version are replaced.
     *
     * @var    integer
     * @since  1.5.2
     */
    private const GENERATOR = 2;

    /**
     * Memory left free on top of the image buffers: for the encoder, the rest of the
     * page and the gaps PHP's memory manager cannot fill.
     *
     * @var    integer
     * @since  1.5.2
     */
    private const RESERVE_BYTES = 8388608;

    /**
     * Cache subfolder name, a single path segment (e.g. ".thumbs").
     *
     * @var    string
     * @since  1.5.0
     */
    private string $dirName;

    /**
     * Encoder quality for JPEG / WebP (1-100). PNG is lossless at any setting.
     *
     * @var    integer
     * @since  1.5.0
     */
    private int $quality;

    /**
     * Seconds that may be spent writing copies during one request.
     *
     * @var    float
     * @since  1.5.2
     */
    private float $budget;

    /**
     * Seconds spent so far.
     *
     * @var    float
     * @since  1.5.2
     */
    private float $spent = 0.0;

    /**
     * Cumulative counters for the debug log.
     *
     * @var    array{made:int, reused:int, pruned:int, skipped:int, deferred:int}
     * @since  1.5.0
     */
    private array $stats = ['made' => 0, 'reused' => 0, 'pruned' => 0, 'skipped' => 0, 'deferred' => 0];

    /**
     * Reasons worth telling the administrator, for the debug log.
     *
     * @var    list<string>
     * @since  1.5.2
     */
    private array $notes = [];

    /**
     * Seconds a stale derivative is kept.
     *
     * @var    integer
     * @since  1.5.2
     */
    private int $grace;

    /**
     * Matches a derivative file name this class produces:
     * "<base>.<8-hex>.<w>x<h>.<ext>" or "<base>.<8-hex>.large-<w>x<h>.<ext>". A marker
     * has "no<ext>" in place of the extension.
     *
     * @var    string
     * @since  1.5.0
     */
    private const NAME_RE = '/\.[0-9a-f]{8}\.(?:large-)?\d+x\d+\.[a-z0-9]+$/i';

    /**
     * Matches the empty file that records when a derivative (captured) was first found
     * to be stale; its mtime is that moment.
     *
     * @var    string
     * @since  1.5.2
     */
    private const STALE_RE = '/^(.+\.[0-9a-f]{8}\.(?:large-)?\d+x\d+\.[a-z0-9]+)\.stale$/i';

    /**
     * Matches the temporary file of a derivative that was never renamed into place.
     *
     * @var    string
     * @since  1.5.2
     */
    private const TMP_RE = '/\.[0-9a-f]{8}\.(?:large-)?\d+x\d+\.[a-z0-9]+\.\d+\.tmp$/i';

    /**
     * @param   string      $dirName  Cache subfolder name (already sanitised to one segment).
     * @param   integer     $quality  Encoder quality, 1-100.
     * @param   float|null  $budget   Seconds for writing copies; null derives it from max_execution_time.
     * @param   integer     $grace    Seconds a stale copy stays, for pages that still refer to it.
     *
     * @since   1.5.0
     */
    public function __construct(string $dirName, int $quality, ?float $budget = null, int $grace = 86400)
    {
        $this->grace   = max(0, $grace);
        $this->dirName = $dirName;
        $this->quality = min(100, max(1, $quality));
        $this->budget  = $budget ?? self::defaultBudget((int) \ini_get('max_execution_time'));
    }

    /**
     * Five seconds, or a third of max_execution_time where that is less.
     *
     * @param   integer  $maxExecutionTime  The ini setting; 0 = unlimited.
     *
     * @return  float
     *
     * @since   1.5.2
     */
    public static function defaultBudget(int $maxExecutionTime): float
    {
        return $maxExecutionTime > 0 ? min(5.0, $maxExecutionTime / 3) : 5.0;
    }

    /**
     * The cache subfolder name.
     *
     * @return  string
     *
     * @since   1.5.0
     */
    public function dirName(): string
    {
        return $this->dirName;
    }

    /**
     * Cumulative made / reused / pruned / skipped / deferred counters.
     *
     * @return  array{made:int, reused:int, pruned:int, skipped:int, deferred:int}
     *
     * @since   1.5.0
     */
    public function stats(): array
    {
        return $this->stats;
    }

    /**
     * Why sources were left alone.
     *
     * @return  list<string>
     *
     * @since   1.5.2
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Ensures the requested derivatives of $srcAbs exist, creating any that are missing.
     *
     * @param   string      $srcAbs    Absolute path of the source image.
     * @param   list<int>   $widths    Target widths in pixels (ascending, de-duplicated).
     * @param   integer     $largeMax  Long-edge cap for the extra "large" derivative; 0 = none.
     *
     * @return  array{
     *     variants: list<array{w:int, h:int, name:string}>,
     *     large: array{w:int, h:int, name:string}|null,
     *     keep: list<string>
     * }  "keep" lists every file in the cache folder that is current for this source.
     *
     * @since   1.5.0
     */
    public function ensure(string $srcAbs, array $widths, int $largeMax): array
    {
        $result = ['variants' => [], 'large' => null, 'keep' => []];
        $info   = ImageInfo::read($srcAbs);

        if ($info === null) {
            return $result;
        }

        $type = $info['type'];
        $ext  = self::extForType($type);

        if ($ext === null || !$this->canProcess($type) || ImageInfo::isAnimated($srcAbs, $type)) {
            return $result;
        }

        [$sw, $sh] = [$info['w'], $info['h']];

        $mtime = @filemtime($srcAbs) ?: 0;
        $bytes = @filesize($srcAbs) ?: 0;
        $key   = substr(sha1(self::GENERATOR . '|' . $mtime . '|' . $bytes . '|' . $this->quality), 0, 8);

        $base   = pathinfo($srcAbs, \PATHINFO_FILENAME) . '.' . $key . '.';
        $dirAbs = \dirname($srcAbs) . \DIRECTORY_SEPARATOR . $this->dirName;

        $sizes = [];

        foreach ($widths as $tw) {
            $tw = (int) $tw;

            // Never upscale: a width at or above the source is served by the original.
            if ($tw >= 1 && $tw < $sw) {
                $sizes[] = [$tw, max(1, (int) round($sh * $tw / $sw)), false];
            }
        }

        if ($largeMax > 0 && max($sw, $sh) > $largeMax) {
            $ratio   = $largeMax / max($sw, $sh);
            $sizes[] = [max(1, (int) round($sw * $ratio)), max(1, (int) round($sh * $ratio)), true];
        }

        // Widest first: each copy can then be scaled down from the one before it.
        usort($sizes, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        $targets = [];
        $missing = [];

        foreach ($sizes as [$w, $h, $isLarge]) {
            $stem   = $base . ($isLarge ? 'large-' : '') . $w . 'x' . $h . '.';
            $target = ['w' => $w, 'h' => $h, 'large' => $isLarge, 'name' => $stem . $ext, 'marker' => $stem . 'no' . $ext];

            $targets[] = $target;

            if (is_file($dirAbs . \DIRECTORY_SEPARATOR . $target['name'])) {
                $this->stats['reused']++;
            } elseif (!is_file($dirAbs . \DIRECTORY_SEPARATOR . $target['marker'])) {
                $missing[] = $target;
            }
        }

        if ($missing !== []) {
            $this->generate($srcAbs, $info, $dirAbs, $missing);
        }

        foreach ($targets as $target) {
            if (is_file($dirAbs . \DIRECTORY_SEPARATOR . $target['name'])) {
                $copy             = ['w' => $target['w'], 'h' => $target['h'], 'name' => $target['name']];
                $result['keep'][] = $target['name'];

                if ($target['large']) {
                    $result['large'] = $copy;
                } else {
                    array_unshift($result['variants'], $copy);
                }
            } elseif (is_file($dirAbs . \DIRECTORY_SEPARATOR . $target['marker'])) {
                $result['keep'][] = $target['marker'];
            }
        }

        return $result;
    }

    /**
     * Deletes derivatives that are no longer current, once they have been stale for the
     * grace period: a cached page may refer to them until then. Only files with this
     * class's name patterns are touched. An emptied folder is removed.
     *
     * @param   string    $dirAbs  The cache folder.
     * @param   string[]  $keep    File names that are current.
     *
     * @return  void
     *
     * @since   1.5.0
     */
    public function prune(string $dirAbs, array $keep): void
    {
        if (!is_dir($dirAbs)) {
            return;
        }

        clearstatcache();

        $keep    = array_flip($keep);
        $entries = @scandir($dirAbs) ?: [];
        $now     = time();

        foreach ($entries as $name) {
            $path = $dirAbs . \DIRECTORY_SEPARATOR . $name;

            if (preg_match(self::STALE_RE, $name, $m)) {
                // Its copy is current again, or gone.
                if (isset($keep[$m[1]]) || !is_file($dirAbs . \DIRECTORY_SEPARATOR . $m[1])) {
                    @unlink($path);
                }

                continue;
            }

            if (preg_match(self::TMP_RE, $name)) {
                // An hour is far longer than any write takes: this one was interrupted.
                if ($now - (int) @filemtime($path) > 3600) {
                    @unlink($path);
                }

                continue;
            }

            if (isset($keep[$name]) || !preg_match(self::NAME_RE, $name)) {
                continue;
            }

            $mark = $path . '.stale';

            if ($this->grace > 0) {
                if (!is_file($mark)) {
                    @touch($mark);

                    continue;
                }

                if ($now - (int) filemtime($mark) < $this->grace) {
                    continue;
                }
            }

            if (@unlink($path)) {
                @unlink($mark);
                $this->stats['pruned']++;
            }
        }

        // Only . and .. left.
        if (\count(@scandir($dirAbs) ?: []) === 2) {
            @rmdir($dirAbs);
        }
    }

    /**
     * The memory GD needs to make copies of one image: the decoded source next to the
     * widest copy, or (when turning or encoding) up to three buffers of that copy. The
     * factors are measured on bundled GD: 4.1 bytes per pixel of a true colour image
     * (four, plus its rows rounded up to memory pages).
     *
     * @param   integer  $sourcePixels    Width times height of the source.
     * @param   integer  $targetPixels    Width times height of the widest copy to write.
     * @param   float    $perSourcePixel  Bytes GD allocates per source pixel while reading.
     *
     * @return  integer  Bytes, including a reserve.
     *
     * @since   1.5.2
     */
    public static function estimateBytes(int $sourcePixels, int $targetPixels, float $perSourcePixel = 4.1): int
    {
        $target = $targetPixels * 4.25;

        return (int) ceil(max($sourcePixels * $perSourcePixel + $target, 3 * $target)) + self::RESERVE_BYTES;
    }

    /**
     * Whether $need more bytes stay within memory_limit.
     *
     * @param   integer  $need   Bytes about to be allocated.
     * @param   string   $limit  The memory_limit ini value.
     * @param   integer  $used   Bytes in use, as memory_get_usage() reports them. Free space
     *                           in memory PHP already holds is filled by GD too.
     *
     * @return  boolean
     *
     * @since   1.5.2
     */
    public static function fitsMemory(int $need, string $limit, int $used): bool
    {
        $bytes = self::parseBytes($limit);

        return $bytes <= 0 || $need <= $bytes - $used;
    }

    /**
     * An ini size such as "128M", "1G" or "-1" in bytes.
     *
     * @param   string  $value  The ini value.
     *
     * @return  integer
     *
     * @since   1.5.2
     */
    public static function parseBytes(string $value): int
    {
        $value  = trim($value);
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G'     => $number * 1073741824,
            'M'     => $number * 1048576,
            'K'     => $number * 1024,
            default => $number,
        };
    }

    /**
     * Writes the missing copies of one source, unless time or memory are short. The
     * source is read once; all its copies are written before the budget is looked at again.
     *
     * @param   string                             $srcAbs   Source image path.
     * @param   array{w:int, h:int, type:int, orientation:int}  $info  ImageInfo of the source.
     * @param   string                             $dirAbs   Cache subfolder.
     * @param   non-empty-list<array{w:int, h:int, large:bool, name:string, marker:string}>  $targets  Widest first.
     *
     * @return  void
     *
     * @since   1.5.2
     */
    private function generate(string $srcAbs, array $info, string $dirAbs, array $targets): void
    {
        $count = \count($targets);

        if ($this->spent >= $this->budget) {
            $this->stats['deferred'] += $count;

            return;
        }

        $type  = $info['type'];
        $perPx = 4.1;

        if ($type === \IMAGETYPE_PNG) {
            $perPx = ImageInfo::isIndexedPng($srcAbs) ? 2.5 : 8.25;
        }

        $need  = self::estimateBytes($info['w'] * $info['h'], $targets[0]['w'] * $targets[0]['h'], $perPx);
        $limit = (string) \ini_get('memory_limit');

        $used  = memory_get_usage();

        if (!self::fitsMemory($need, $limit, $used)) {
            $this->stats['skipped'] += $count;
            $this->notes[]           = basename(\dirname($srcAbs)) . '/' . basename($srcAbs)
                . ': original served, resizing needs about ' . (int) ceil($need / 1048576)
                . ' MB, ' . (int) floor((self::parseBytes($limit) - $used) / 1048576)
                . ' MB are left of memory_limit ' . $limit;

            return;
        }

        if (!is_dir($dirAbs) && !@mkdir($dirAbs, 0755, true) && !is_dir($dirAbs)) {
            $this->stats['skipped'] += $count;

            return;
        }

        $start = hrtime(true);
        $image = $this->readImage($srcAbs, $type);

        if (!$image) {
            $this->stats['skipped'] += $count;
        } else {
            $sourceBytes = (int) @filesize($srcAbs);

            foreach ($targets as $target) {
                $copy = $this->resize($image, $info, $target['w'], $target['h']);

                if (!$copy) {
                    $this->stats['skipped']++;

                    continue;
                }

                // Releases the larger image; the next size is scaled from this one.
                $image = $copy;
                $this->store($image, $info, $dirAbs, $target, $sourceBytes);
            }
        }

        $this->spent += (hrtime(true) - $start) / 1e9;
    }

    /**
     * Scales an image to a copy's size. The result is still in the orientation of the
     * stored source, so a quarter turn swaps the edges here.
     *
     * @param   \GdImage                           $src   Source or a larger copy.
     * @param   array{type:int, orientation:int}   $info  ImageInfo of the source.
     * @param   integer                            $w     Displayed width of the copy.
     * @param   integer                            $h     Displayed height of the copy.
     *
     * @return  \GdImage|false
     *
     * @since   1.5.2
     */
    private function resize(\GdImage $src, array $info, int $w, int $h)
    {
        if ($info['orientation'] >= 5) {
            [$w, $h] = [$h, $w];
        }

        $dst = imagecreatetruecolor($w, $h);

        if (!$dst) {
            return false;
        }

        // Preserve transparency for the formats that carry it.
        if (\in_array($info['type'], [\IMAGETYPE_PNG, \IMAGETYPE_WEBP], true)) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            // Not imagefill(): its work stack takes another four bytes per pixel.
            imagefilledrectangle($dst, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));

        return $dst;
    }

    /**
     * Writes one copy. A copy that would be no smaller than its source is replaced by an
     * empty marker, so it is neither offered nor made again on every request.
     *
     * @param   \GdImage  $image        The scaled image.
     * @param   array{type:int, orientation:int}  $info  ImageInfo of the source.
     * @param   string    $dirAbs       Cache subfolder.
     * @param   array{name:string, marker:string}  $target  File names.
     * @param   integer   $sourceBytes  Size of the source file.
     *
     * @return  void
     *
     * @since   1.5.2
     */
    private function store(\GdImage $image, array $info, string $dirAbs, array $target, int $sourceBytes): void
    {
        $path = $dirAbs . \DIRECTORY_SEPARATOR . $target['name'];
        $tmp  = $path . '.' . getmypid() . '.tmp';
        $ok   = $this->writeOriented($image, $info, $tmp);

        clearstatcache(true, $tmp);

        if ($ok && $sourceBytes > 0 && filesize($tmp) >= $sourceBytes) {
            @unlink($tmp);
            @file_put_contents($dirAbs . \DIRECTORY_SEPARATOR . $target['marker'], '');
            $this->stats['skipped']++;

            return;
        }

        if (!$ok || !@rename($tmp, $path)) {
            @unlink($tmp);
            $this->stats['skipped']++;

            return;
        }

        $this->stats['made']++;
    }

    /**
     * Writes an image turned and mirrored as the EXIF orientation of its source asks.
     * $image itself is left as it was.
     *
     * @param   \GdImage  $image  Image in the orientation of the stored source.
     * @param   array{type:int, orientation:int}  $info  ImageInfo of the source.
     * @param   string    $path   Destination path.
     *
     * @return  boolean
     *
     * @since   1.5.2
     */
    private function writeOriented(\GdImage $image, array $info, string $path): bool
    {
        $orientation = $info['orientation'];
        $mirror      = match ($orientation) {
            2, 5, 7 => \IMG_FLIP_HORIZONTAL,
            4       => \IMG_FLIP_VERTICAL,
            default => null,
        };
        // Counter-clockwise, as imagerotate() counts.
        $angle = match ($orientation) {
            3       => 180,
            5, 8    => 90,
            6, 7    => 270,
            default => 0,
        };

        if ($mirror !== null) {
            imageflip($image, $mirror);
        }

        $out = $angle === 0 ? $image : imagerotate($image, $angle, 0);
        $ok  = $out && $this->writeImage($out, $info['type'], $path);

        if ($mirror !== null) {
            imageflip($image, $mirror);
        }

        return $ok;
    }

    /**
     * GD reader for a source type. Returns a GdImage or false.
     *
     * @param   string   $path  Source path.
     * @param   integer  $type  IMAGETYPE_* constant.
     *
     * @return  \GdImage|false
     *
     * @since   1.5.0
     */
    private function readImage(string $path, int $type)
    {
        return match ($type) {
            \IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            \IMAGETYPE_PNG  => @imagecreatefrompng($path),
            \IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default         => false,
        };
    }

    /**
     * GD writer matching the source type. Returns true on success.
     *
     * @param   \GdImage  $img   The resized image.
     * @param   integer   $type  IMAGETYPE_* of the source.
     * @param   string    $path  Destination path.
     *
     * @return  boolean
     *
     * @since   1.5.0
     */
    private function writeImage(\GdImage $img, int $type, string $path): bool
    {
        return match ($type) {
            \IMAGETYPE_JPEG => @imagejpeg($img, $path, $this->quality),
            \IMAGETYPE_WEBP => @imagewebp($img, $path, $this->quality),
            // Lossless at every level, so always the smallest one.
            \IMAGETYPE_PNG  => @imagepng($img, $path, 9),
            default         => false,
        };
    }

    /**
     * Whether GD on this server can both read and write the given type.
     *
     * @param   integer  $type  IMAGETYPE_* constant.
     *
     * @return  boolean
     *
     * @since   1.5.0
     */
    private function canProcess(int $type): bool
    {
        return match ($type) {
            \IMAGETYPE_JPEG => \function_exists('imagecreatefromjpeg') && \function_exists('imagejpeg'),
            \IMAGETYPE_PNG  => \function_exists('imagecreatefrompng') && \function_exists('imagepng'),
            \IMAGETYPE_WEBP => \function_exists('imagecreatefromwebp') && \function_exists('imagewebp'),
            default         => false,
        };
    }

    /**
     * File extension to use for a derivative of the given source type. GIF has none: GD
     * would drop the animation and the transparency.
     *
     * @param   integer  $type  IMAGETYPE_* constant.
     *
     * @return  string|null
     *
     * @since   1.5.0
     */
    private static function extForType(int $type): ?string
    {
        return match ($type) {
            \IMAGETYPE_JPEG => 'jpg',
            \IMAGETYPE_PNG  => 'png',
            \IMAGETYPE_WEBP => 'webp',
            default         => null,
        };
    }
}
