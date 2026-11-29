<?php

declare(strict_types=1);

namespace Sabre\DAV\FSExt;

class DirectoryTest extends \PHPUnit\Framework\TestCase
{
    public function create()
    {
        return new Directory(\Sabre\TestUtil::SABRE_TEMPDIR);
    }

    public function testCreate()
    {
        $dir = $this->create();
        self::assertEquals(basename(\Sabre\TestUtil::SABRE_TEMPDIR), $dir->getName());
    }

    public function testChildExistDot()
    {
        $this->expectException(\Sabre\DAV\Exception\Forbidden::class);
        $dir = $this->create();
        $dir->childExists('..');
    }

    public function testBrokenSymlinkIsAChild()
    {
        $target = \Sabre\TestUtil::SABRE_TEMPDIR.'/missing-target';
        $link = \Sabre\TestUtil::SABRE_TEMPDIR.'/broken-link-'.uniqid();
        symlink($target, $link);

        try {
            $dir = $this->create();
            $name = basename($link);

            self::assertTrue($dir->childExists($name));
            self::assertInstanceOf(File::class, $dir->getChild($name));
            self::assertContains($name, array_map(static function ($node) {
                return $node->getName();
            }, $dir->getChildren()));
        } finally {
            unlink($link);
        }
    }
}
