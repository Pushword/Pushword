<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Detached commands started by earlier tests, such as pw:image:cache, end at any time and
 * add their media to the pending export flag of the worker's var dir. A test that reads
 * the flag back needs a var dir of its own.
 */
trait OwnVarDirTrait
{
    private string $sharedVarDir;

    private string $ownVarDir;

    /** Call it before the kernel boots. */
    private function useOwnVarDir(): void
    {
        $this->sharedVarDir = (string) getenv('PUSHWORD_TEST_VAR_DIR');
        $this->ownVarDir = $this->sharedVarDir.'-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->ownVarDir.'/sessions');
        $this->setVarDir($this->ownVarDir);
    }

    private function restoreSharedVarDir(): void
    {
        $this->setVarDir($this->sharedVarDir);
        new Filesystem()->remove($this->ownVarDir);
    }

    private function setVarDir(string $varDir): void
    {
        putenv('PUSHWORD_TEST_VAR_DIR='.$varDir);
        $_ENV['PUSHWORD_TEST_VAR_DIR'] = $varDir;
        $_SERVER['PUSHWORD_TEST_VAR_DIR'] = $varDir;
    }
}
