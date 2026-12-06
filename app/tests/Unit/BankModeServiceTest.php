<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\BankMode\BankMode;
use App\BankMode\BankModeService;
use PHPUnit\Framework\TestCase;

final class BankModeServiceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/bankmode-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $f) {
            if ('.' !== $f && '..' !== $f) {
                unlink($this->dir.'/'.$f);
            }
        }
        @rmdir($this->dir);
    }

    public function testUnknownWithoutStateFile(): void
    {
        self::assertSame(BankMode::UNKNOWN, (new BankModeService($this->dir, $this->dir.'/state'))->current()->mode);
    }

    public function testReadsStateAndIgnoresGarbage(): void
    {
        file_put_contents($this->dir.'/state', '{"mode":"gui","since":1765000000,"guiMaxSeconds":600}');
        $mode = (new BankModeService($this->dir, $this->dir.'/state'))->current();
        self::assertTrue($mode->isGui());
        self::assertSame(1765000600, $mode->guiEndsAt()?->getTimestamp());

        file_put_contents($this->dir.'/state', '{"mode":"rm -rf"}');
        self::assertSame(BankMode::UNKNOWN, (new BankModeService($this->dir, $this->dir.'/state'))->current()->mode);
    }

    public function testWritesOnlyTheRequestedMode(): void
    {
        $service = new BankModeService($this->dir, $this->dir.'/state');
        $service->requestGui();
        self::assertSame('gui', file_get_contents($this->dir.'/request'));
        $service->requestServer();
        self::assertSame('server', file_get_contents($this->dir.'/request'));
    }
}
