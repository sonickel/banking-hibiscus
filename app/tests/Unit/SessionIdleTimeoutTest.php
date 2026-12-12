<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\SessionIdleTimeoutSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SessionIdleTimeoutTest extends TestCase
{
    private function request(int $idle): RequestEvent
    {
        $meta = new MetadataBag();
        $data = ['_sf2_meta' => ['u' => time() - $idle, 'c' => time() - $idle, 'l' => 0], '_sf2_attributes' => ['user' => 'x']];
        $storage = new MockArraySessionStorage('BANKSESS', $meta);
        $storage->setSessionData($data);
        $session = new Session($storage, null, null, null);
        $request = Request::create('/umsaetze');
        $request->setSession($session);
        $request->cookies->set('BANKSESS', 'abc');
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/login');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new SessionIdleTimeoutSubscriber($urls, 3600))->onRequest($event);

        return $event;
    }

    public function testActiveSessionStays(): void
    {
        self::assertNull($this->request(600)->getResponse());
    }

    public function testIdleSessionIsLoggedOut(): void
    {
        $response = $this->request(3700)->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/login', $response->getTargetUrl());
    }
}
