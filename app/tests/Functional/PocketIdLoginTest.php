<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Spielt die Anmeldung über Pocket ID mit einem nachgebauten Anbieter durch (echte Signaturprüfung). */
final class PocketIdLoginTest extends WebTestCase
{
    private const ISSUER = 'https://id.example.test';

    private KernelBrowser $client;
    private JWK $key;
    private JWK $signingKey;
    private string $nonce = '';
    private string $challenge = '';
    private string $subject = 'sub-andreas';
    private bool $down = false;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $em = $container->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $meta = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);

        $this->key = $this->signingKey = (new JWKFactory())->rsa(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1']);
        $container->set('http_client', new MockHttpClient($this->provider(...)));
    }

    /** @param array<string, mixed> $options */
    private function provider(string $method, string $url, array $options): MockResponse
    {
        if ($this->down) {
            return new MockResponse('', ['error' => 'Verbindung abgelehnt']);
        }
        $json = static fn (array $data): MockResponse => new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);

        if (str_ends_with($url, '/token')) {
            parse_str((string) $options['body'], $body);
            $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) $body['code_verifier'], true)), '+/', '-_'), '=');
            self::assertSame($this->challenge, $challenge, 'PKCE');

            return $json(['access_token' => 'at', 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => $this->idToken()]);
        }

        return match (parse_url($url, \PHP_URL_PATH)) {
            '/.well-known/openid-configuration' => $json([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'userinfo_endpoint' => self::ISSUER.'/userinfo',
                'jwks_uri' => self::ISSUER.'/jwks',
                'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
                'id_token_signing_alg_values_supported' => ['RS256'],
            ]),
            '/jwks' => $json(['keys' => [$this->key->toPublic()->all()]]),
            '/userinfo' => $json(['sub' => $this->subject, 'preferred_username' => 'andreas']),
        };
    }

    private function idToken(): string
    {
        $payload = json_encode([
            'iss' => self::ISSUER, 'aud' => 'banking-test', 'sub' => $this->subject, 'nonce' => $this->nonce,
            'iat' => time(), 'exp' => time() + 300,
        ], \JSON_THROW_ON_ERROR);
        $jws = (new JWSBuilder(new AlgorithmManager([new RS256()])))->withPayload($payload)
            ->addSignature($this->signingKey, ['alg' => 'RS256', 'kid' => 'k1'])->build();

        return (new CompactSerializer())->serialize($jws, 0);
    }

    private function createUser(?string $subject = null): User
    {
        $user = new User('andreas');
        $user->setPassword(password_hash('passwort', \PASSWORD_BCRYPT, ['cost' => 4]));
        $user->enableTotp('JBSWY3DPEHPK3PXP', static::getContainer()->get(SecretBox::class)->encrypt('JBSWY3DPEHPK3PXP'));
        if (null !== $subject) {
            $user->linkOidc($subject);
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /** Ablauf ab /oidc/start bis zur Rückkehr in die App. */
    private function runProviderFlow(): void
    {
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::ISSUER.'/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame('http://localhost/oidc/callback', $query['redirect_uri']);
        $this->nonce = $query['nonce'];
        $this->challenge = $query['code_challenge'];
        $this->client->request('GET', '/oidc/callback', ['code' => 'abc', 'state' => $query['state']]);
    }

    private function subjectInDatabase(): ?string
    {
        $value = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT oidc_subject FROM app_user');

        return false === $value ? null : $value;
    }

    public function testPasskeyLoginNeedsNoTotpCode(): void
    {
        $this->createUser('sub-andreas');
        $crawler = $this->client->request('GET', '/login');
        $this->client->click($crawler->selectLink('Mit Passkey anmelden')->link());
        $this->runProviderFlow();
        self::assertResponseRedirects();
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(204);
    }

    public function testPasswordLoginStillNeedsTotpCode(): void
    {
        $this->createUser('sub-andreas');
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['_username' => 'andreas', '_password' => 'passwort']));
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/umsaetze');
        self::assertResponseRedirects('http://localhost/2fa');
    }

    public function testUnknownPocketIdAccountIsRejectedAndNotLinked(): void
    {
        $this->createUser();
        $this->client->request('GET', '/oidc/start');
        $this->runProviderFlow();
        self::assertResponseRedirects('http://localhost/login');
        self::assertStringContainsString('noch nicht mit deinem Konto verknüpft', $this->client->followRedirect()->text());
        self::assertNull($this->subjectInDatabase());
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(401);
    }

    public function testLinkFromLoggedInSession(): void
    {
        $this->client->loginUser($this->createUser());
        $crawler = $this->client->request('GET', '/sicherheit/passkey');
        $this->client->click($crawler->selectLink('Mit Pocket ID verknüpfen')->link());
        self::assertResponseRedirects('/oidc/start');
        $this->client->followRedirect();
        $this->runProviderFlow();
        self::assertSame('sub-andreas', $this->subjectInDatabase());
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(204);

        $crawler = $this->client->request('GET', '/sicherheit/passkey');
        $this->client->submit($crawler->selectButton('Verknüpfung trennen')->form());
        self::assertNull($this->subjectInDatabase());
    }

    public function testLinkNeedsToken(): void
    {
        $this->client->loginUser($this->createUser());
        $this->client->request('GET', '/sicherheit/passkey/verknuepfen', ['token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testForgedSignatureIsRejected(): void
    {
        $this->createUser('sub-andreas');
        $this->signingKey = (new JWKFactory())->rsa(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1']);
        $this->client->request('GET', '/oidc/start');
        $this->runProviderFlow();
        self::assertResponseRedirects('http://localhost/login');
        $this->client->request('GET', '/_intern/admin-auth');
        self::assertResponseStatusCodeSame(401);
    }

    public function testCallbackWithUnknownStateIsRejected(): void
    {
        $this->createUser('sub-andreas');
        $this->client->request('GET', '/oidc/callback', ['code' => 'abc', 'state' => 'erfunden']);
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testPocketIdDownLeadsToPasswordLogin(): void
    {
        $this->down = true;
        $this->client->request('GET', '/oidc/start');
        self::assertResponseRedirects('/login');
        self::assertStringContainsString('Pocket ID ist gerade nicht erreichbar', $this->client->followRedirect()->text());
    }

    public function testLogoutKeepsCookiesOfOtherServicesOnTheDomain(): void
    {
        $this->client->loginUser($this->createUser());
        $this->client->request('GET', '/logout');
        self::assertStringNotContainsString('cookies', (string) $this->client->getResponse()->headers->get('Clear-Site-Data'));
        $this->client->request('GET', '/umsaetze');
        self::assertResponseRedirects();
    }

    public function testHttpsIsDetectedBehindProxy(): void
    {
        $this->client->request('GET', '/umsaetze', server: ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_HOST' => 'bank.example.test']);
        self::assertResponseRedirects('https://bank.example.test/login');
    }
}
