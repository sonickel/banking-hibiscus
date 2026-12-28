<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Braucht eine MariaDB/MySQL-Testdatenbank (DATABASE_URL in .env.test.local, Suffix _test).
 */
final class SecurityTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $bankModeDir;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $meta = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);

        $this->bankModeDir = (string) static::getContainer()->getParameter('kernel.project_dir').'/var/bankmode';
        @mkdir($this->bankModeDir, 0770, true);
        @unlink($this->bankModeDir.'/state');
        @unlink($this->bankModeDir.'/request');
    }

    private function createUser(bool $withTotp): User
    {
        $container = static::getContainer();
        $user = new User('andreas');
        $user->setPassword('$2y$04$invalidinvalidinvalidinvalidinvalidinvalidinvalidinv');
        if ($withTotp) {
            $user->enableTotp('JBSWY3DPEHPK3PXP', $container->get(SecretBox::class)->encrypt('JBSWY3DPEHPK3PXP'));
        }
        $em = $container->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    public function testAnonymousIsSentToLogin(): void
    {
        foreach (['/', '/umsaetze', '/umsaetze/1', '/belege', '/belege/1/pdf', '/bankzugang', '/sicherheit/zwei-faktor'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/login', 302, $path);
        }
    }

    public function testLoginPageHasCsrfToken(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name=_csrf_token]'));
    }

    public function testUserWithoutTwoFactorMustSetItUp(): void
    {
        $this->client->loginUser($this->createUser(false));
        $this->client->request('GET', '/umsaetze');
        self::assertResponseRedirects('/sicherheit/zwei-faktor');
    }

    public function testTotpAllowsSmallClockDrift(): void
    {
        $secret = 'JBSWY3DPEHPK3PXP';
        $candidate = new \App\Controller\TotpCandidate('test', $secret);
        $totp = \OTPHP\TOTP::createFromSecret($secret, new \Symfony\Component\Clock\NativeClock());
        $authenticator = static::getContainer()->get(\Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface::class);

        foreach ([-25, 0, 25] as $drift) {
            self::assertTrue($authenticator->checkCode($candidate, $totp->at(time() + $drift)), $drift.' Sekunden');
        }
        foreach ([-90, 90] as $drift) {
            self::assertFalse($authenticator->checkCode($candidate, $totp->at(time() + $drift)), $drift.' Sekunden');
        }
    }

    public function testVncAuthRules(): void
    {
        $this->client->request('GET', '/_intern/vnc-auth');
        self::assertResponseStatusCodeSame(401);

        $this->client->loginUser($this->createUser(true));
        $this->client->request('GET', '/_intern/vnc-auth');
        self::assertResponseStatusCodeSame(403, 'Hibiscus nicht im Fenster-Modus');

        file_put_contents($this->bankModeDir.'/state', json_encode(['mode' => 'gui', 'since' => time(), 'guiMaxSeconds' => 600]));
        $this->client->request('GET', '/_intern/vnc-auth');
        self::assertResponseStatusCodeSame(204);
    }

    public function testAdminAuthNeedsFullLogin(): void
    {
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(401);

        $this->client->loginUser($this->createUser(true));
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(204);
    }

    public function testBankAccessButtonNeedsCsrf(): void
    {
        $this->client->loginUser($this->createUser(true));
        file_put_contents($this->bankModeDir.'/state', json_encode(['mode' => 'server', 'since' => time()]));

        $this->client->request('POST', '/bankzugang/oeffnen', ['_csrf_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        self::assertFileDoesNotExist($this->bankModeDir.'/request');

        $crawler = $this->client->request('GET', '/bankzugang');
        $this->client->submit($crawler->selectButton('Bankzugang freigeben')->form());
        self::assertResponseRedirects('/bankzugang');
        self::assertSame('gui', file_get_contents($this->bankModeDir.'/request'));
    }

    public function testSyncButtonNeedsCsrf(): void
    {
        $this->client->loginUser($this->createUser(true));
        $this->client->request('POST', '/bankzugang/abrufen', ['_csrf_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        self::assertFileDoesNotExist($this->bankModeDir.'/request');
    }

    public function testNoPaymentRoutesExist(): void
    {
        $routes = static::getContainer()->get('router')->getRouteCollection();
        foreach ($routes as $name => $route) {
            self::assertDoesNotMatchRegularExpression('/ueberweis|transfer|lastschrift|payment|zahlung/i', $name.' '.$route->getPath());
        }
    }

    private function agentToken(): string
    {
        $db = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $db->executeStatement('DROP TABLE IF EXISTS agent_token');
        $db->executeStatement('CREATE TABLE agent_token (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(60) NOT NULL, token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, PRIMARY KEY (id))');

        return static::getContainer()->get(\App\Receipt\AgentTokenRepository::class)->create('Test');
    }

    public function testAgentApiNeedsValidToken(): void
    {
        $token = $this->agentToken();
        $this->client->request('GET', '/api/agent/ping');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/api/agent/ping', server: ['HTTP_AUTHORIZATION' => 'Bearer bka_'.str_repeat('0', 48)]);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/api/agent/ping', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasCookie('MOCKSESSID');
    }

    public function testAgentTokenOpensNothingElse(): void
    {
        $token = $this->agentToken();
        foreach (['/umsaetze', '/belege', '/bankzugang'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseRedirects('/login', 302, $path);
        }
    }

    public function testRevokedAgentTokenIsRejected(): void
    {
        $token = $this->agentToken();
        static::getContainer()->get(\App\Receipt\AgentTokenRepository::class)->revoke(1);
        $this->client->request('GET', '/api/agent/ping', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testLoggedInUserCannotUseAgentApi(): void
    {
        $this->agentToken();
        $this->client->loginUser($this->createUser(true));
        $this->client->request('GET', '/api/agent/bookings');
        self::assertResponseStatusCodeSame(401);
    }
}
