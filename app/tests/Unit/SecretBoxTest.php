<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\SecretBox;
use PHPUnit\Framework\TestCase;

final class SecretBoxTest extends TestCase
{
    public function testRoundTripAndRandomNonce(): void
    {
        $box = new SecretBox(base64_encode(random_bytes(32)));
        $a = $box->encrypt('JBSWY3DPEHPK3PXP');
        $b = $box->encrypt('JBSWY3DPEHPK3PXP');

        self::assertNotSame($a, $b);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $a);
        self::assertSame('JBSWY3DPEHPK3PXP', $box->decrypt($a));
    }

    public function testRejectsWrongKey(): void
    {
        $cipher = (new SecretBox(base64_encode(random_bytes(32))))->encrypt('geheim');

        $this->expectException(\RuntimeException::class);
        (new SecretBox(base64_encode(random_bytes(32))))->decrypt($cipher);
    }

    public function testRejectsShortKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SecretBox(base64_encode('zu-kurz'));
    }
}
