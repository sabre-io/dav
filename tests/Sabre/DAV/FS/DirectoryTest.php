<?php

declare(strict_types=1);

namespace Sabre\DAV\FS;

class DirectoryTest extends \PHPUnit\Framework\TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = \Sabre\TestUtil::SABRE_TEMPDIR.'/fs-directory-'.uniqid();
        mkdir($this->path);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->path);
    }

    public function testBrokenSymlinkIsAChild()
    {
        symlink($this->path.'/missing-target', $this->path.'/broken-link');

        $dir = new Directory($this->path);

        self::assertTrue($dir->childExists('broken-link'));
        self::assertInstanceOf(File::class, $dir->getChild('broken-link'));
        self::assertContains('broken-link', array_map(static function ($node) {
            return $node->getName();
        }, $dir->getChildren()));
    }
}
