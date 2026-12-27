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

use PHPUnit\Framework\TestCase;
use TheLoom\Plugin\Content\DinkyGallery\Helper\Thumbnailer;

/**
 * Thumbnailer::prune(): file handling only, so it runs without GD. The "copies" are
 * empty files with the names the class gives its copies.
 */
final class PruneTest extends TestCase
{
    use TempImages;

    private const COPY = 'src.0123abcd.480x300.jpg';

    private function put(string $name, int $age = 0): string
    {
        $path = $this->dir . '/' . $name;
        touch($path, time() - $age);

        return $path;
    }

    private function prune(array $keep = [], int $grace = 86400): Thumbnailer
    {
        $t = new Thumbnailer('.thumbs', 82, null, $grace);
        $t->prune($this->dir, $keep);
        clearstatcache();

        return $t;
    }

    public function testAStaleCopyStaysForTheGracePeriod(): void
    {
        $copy = $this->put(self::COPY, 1000000); // old itself: it is the mark that counts

        $this->prune();
        $this->assertFileExists($copy);
        $this->assertFileExists($copy . '.stale');

        $t = $this->prune();
        $this->assertFileExists($copy);
        $this->assertSame(0, $t->stats()['pruned']);
    }

    public function testAStaleCopyGoesAfterTheGracePeriod(): void
    {
        $copy = $this->put(self::COPY);
        $this->put('notes.txt');
        $this->put(self::COPY . '.stale', 86401);

        $t = $this->prune();

        $this->assertFileDoesNotExist($copy);
        $this->assertFileDoesNotExist($copy . '.stale');
        $this->assertFileExists($this->dir . '/notes.txt');
        $this->assertSame(1, $t->stats()['pruned']);
    }

    public function testACopyThatIsCurrentAgainLosesItsMark(): void
    {
        $copy = $this->put(self::COPY);
        $this->put(self::COPY . '.stale', 86401);

        $this->prune([self::COPY]);

        $this->assertFileExists($copy);
        $this->assertFileDoesNotExist($copy . '.stale');
    }

    public function testAMarkWithoutItsCopyIsRemoved(): void
    {
        $mark = $this->put(self::COPY . '.stale');
        $this->put('notes.txt');

        $this->prune();

        $this->assertFileDoesNotExist($mark);
    }

    public function testTheEmptiedFolderGoesWithTheLastCopy(): void
    {
        $this->put(self::COPY);
        $this->put(self::COPY . '.stale', 86401);

        $this->prune();

        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function testOnlyOldTemporaryFilesOfOurOwnAreRemoved(): void
    {
        $old     = $this->put(self::COPY . '.999.tmp', 3700);
        $running = $this->put(self::COPY . '.998.tmp', 60);
        $foreign = $this->put('notes.tmp', 3700);

        $this->prune();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($running);
        $this->assertFileExists($foreign);
    }
}
