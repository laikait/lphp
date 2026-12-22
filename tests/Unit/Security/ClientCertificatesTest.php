<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Routing\Route;
use App\Engine\Security\ClientCertificates;
use App\Engine\Security\SecurityException;
use App\Tests\Support\TestCase;
use App\Tests\Support\TestCertificates;

final class ClientCertificatesTest extends TestCase
{
    private const PROXY = '10.0.0.5';

    private static ?TestCertificates $pki = null;

    public static function setUpBeforeClass(): void
    {
        if (TestCertificates::available()) {
            self::$pki = TestCertificates::create();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$pki?->remove();
    }

    protected function setUp(): void
    {
        if (self::$pki === null) {
            self::markTestSkipped('the openssl extension is not loaded');
        }
    }

    // ---- server variables ---------------------------------------------------

    public function test_a_certificate_the_web_server_verified_is_read(): void
    {
        $certificate = (new ClientCertificates())->of($this->viaServer());

        self::assertNotNull($certificate);
        self::assertSame(TestCertificates::CLIENT_CN, $certificate->commonName);
        self::assertSame($this->pki()->fingerprint('client'), $certificate->fingerprint);
        self::assertSame('CN=billing.partner.example,O=Partner\, Ltd,C=GB', $certificate->subject);
        self::assertSame('O=LPHP Tests,CN=LPHP Test CA', $certificate->issuer);
        self::assertSame('server', $certificate->source);
    }

    public function test_only_success_counts(): void
    {
        foreach (['NONE', 'GENEROUS', 'FAILED:certificate has expired', 'success', ''] as $verify) {
            self::assertNull((new ClientCertificates())->of($this->viaServer(['SSL_CLIENT_VERIFY' => $verify])), $verify);
        }
    }

    public function test_the_subject_alone_is_enough_without_a_fingerprint(): void
    {
        $request = $this->request(['SSL_CLIENT_VERIFY' => 'SUCCESS', 'SSL_CLIENT_S_DN' => 'CN=billing.partner.example,O=Partner']);
        $certificate = (new ClientCertificates())->of($request);

        self::assertNotNull($certificate);
        self::assertSame('billing.partner.example', $certificate->commonName);
        self::assertNull($certificate->fingerprint);
    }

    public function test_apache_variables_after_a_rewrite_are_read(): void
    {
        $request = $this->request(['REDIRECT_SSL_CLIENT_VERIFY' => 'SUCCESS', 'REDIRECT_SSL_CLIENT_CERT' => $this->pki()->pem('client')]);

        self::assertSame(TestCertificates::CLIENT_CN, (new ClientCertificates())->of($request)?->commonName);
    }

    public function test_a_certificate_that_is_not_one_is_refused(): void
    {
        self::assertNull((new ClientCertificates())->of($this->viaServer(['SSL_CLIENT_CERT' => "-----BEGIN CERTIFICATE-----\nnope\n-----END CERTIFICATE-----"])));
    }

    public function test_a_certificate_outside_its_dates_is_refused(): void
    {
        $later = new ClientCertificates(clock: static fn(): int => \time() + 10 * 86_400);
        $earlier = new ClientCertificates(clock: static fn(): int => \time() - 86_400);

        self::assertNull($later->of($this->viaServer()));
        self::assertNull($earlier->of($this->viaServer()));
    }

    public function test_a_client_cannot_send_the_server_variables_as_headers(): void
    {
        $request = Request::create('GET', '/', ['headers' => [
            'SSL-Client-Verify' => 'SUCCESS',
            'SSL_CLIENT_VERIFY' => 'SUCCESS',
            'SSL_CLIENT_CERT' => \rawurlencode($this->pki()->pem('client')),
        ], 'server' => ['REMOTE_ADDR' => '203.0.113.9']]);

        self::assertNull((new ClientCertificates())->of($request));
    }

    // ---- headers from a proxy ------------------------------------------------

    public function test_a_trusted_proxy_can_pass_the_certificate_as_url_encoded_pem(): void
    {
        $certificate = $this->proxied()->of($this->viaProxy(\rawurlencode($this->pki()->pem('client'))));

        self::assertNotNull($certificate);
        self::assertSame(TestCertificates::CLIENT_CN, $certificate->commonName);
        self::assertSame('proxy', $certificate->source);
    }

    public function test_a_trusted_proxy_can_pass_base64_der(): void
    {
        $der = \preg_replace('/-----[^-]+-----|\s/', '', $this->pki()->pem('client'));

        self::assertSame(TestCertificates::CLIENT_CN, $this->proxied()->of($this->viaProxy((string) $der))?->commonName);
    }

    public function test_the_same_headers_from_anybody_else_are_ignored(): void
    {
        $request = $this->viaProxy(\rawurlencode($this->pki()->pem('client')), remote: '203.0.113.9');

        self::assertNull($this->proxied()->of($request));
    }

    public function test_the_proxy_must_say_it_verified_the_certificate(): void
    {
        $pem = \rawurlencode($this->pki()->pem('client'));

        self::assertNull($this->proxied()->of($this->viaProxy($pem, verify: 'FAILED:unable to get issuer certificate')));
        self::assertNull($this->proxied()->of($this->viaProxy($pem, verify: null)));
    }

    public function test_without_a_verify_header_the_proxy_is_trusted_to_forward_only_verified_certificates(): void
    {
        $certificates = new ClientCertificates([], 'X-Client-Cert', '');

        self::assertNotNull($certificates->of($this->viaProxy(\rawurlencode($this->pki()->pem('client')), verify: null)));
    }

    public function test_no_header_is_read_unless_one_is_configured(): void
    {
        self::assertNull((new ClientCertificates())->of($this->viaProxy(\rawurlencode($this->pki()->pem('client')))));
    }

    // ---- the route rule -----------------------------------------------------

    public function test_a_route_without_the_rule_is_untouched(): void
    {
        (new ClientCertificates())->enforce($this->route([]), $this->request());

        $this->addToAssertionCount(1);
    }

    public function test_true_lets_in_any_verified_certificate(): void
    {
        $certificates = new ClientCertificates();

        $certificates->enforce($this->route(['mtls' => true]), $this->viaServer(['SSL_CLIENT_CERT' => $this->pki()->pem('stranger')]));
        $this->addToAssertionCount(1);

        $this->assertForbidden(fn() => $certificates->enforce($this->route(['mtls' => true]), $this->request()), 'requires a verified client certificate');
    }

    public function test_a_list_is_matched_by_fingerprint(): void
    {
        $colons = \implode(':', \str_split(\strtoupper($this->pki()->fingerprint('client')), 2));
        $certificates = new ClientCertificates(['partners' => ['fingerprints' => ['sha256:' . $colons]]]);

        $certificates->enforce($this->route(['mtls' => 'partners']), $this->viaServer());
        $this->addToAssertionCount(1);

        $this->assertForbidden(
            fn() => $certificates->enforce($this->route(['mtls' => 'partners']), $this->viaServer(['SSL_CLIENT_CERT' => $this->pki()->pem('stranger')])),
            'not allowed here',
        );
    }

    public function test_a_list_is_matched_by_common_name(): void
    {
        $certificates = new ClientCertificates(['partners' => ['common_names' => [TestCertificates::CLIENT_CN]]]);

        $certificates->enforce($this->route(['mtls' => 'partners']), $this->viaServer());
        $this->addToAssertionCount(1);

        $this->assertForbidden(
            fn() => $certificates->enforce($this->route(['mtls' => 'partners']), $this->viaServer(['SSL_CLIENT_CERT' => $this->pki()->pem('stranger')])),
            'not allowed here',
        );
    }

    public function test_a_list_that_is_not_configured_is_a_configuration_error_not_a_403(): void
    {
        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('"partner"');

        (new ClientCertificates(['partners' => ['common_names' => ['x']]]))->enforce($this->route(['mtls' => 'partner']), $this->viaServer());
    }

    public function test_a_misspelt_list_key_is_refused(): void
    {
        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('"fingerprint"');

        new ClientCertificates(['partners' => ['fingerprint' => ['ab']]]);
    }

    public function test_a_fingerprint_that_is_not_sha256_is_refused(): void
    {
        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('not a SHA-256 one');

        new ClientCertificates(['partners' => ['fingerprints' => [\sha1('x')]]]);
    }

    // ---- subjects as text ---------------------------------------------------

    public function test_the_common_name_is_found_in_either_subject_format(): void
    {
        self::assertSame('svc', ClientCertificates::commonNameOf('CN=svc,O=Example,C=GB'));
        self::assertSame('svc', ClientCertificates::commonNameOf('/C=GB/O=Example/CN=svc'));
        self::assertSame('a,b', ClientCertificates::commonNameOf('CN=a\,b,O=x'));
        self::assertSame('a,b', ClientCertificates::commonNameOf('CN=a\2Cb,O=x'));
        self::assertSame('svc', ClientCertificates::commonNameOf('O=Example\, Inc,CN=svc'));
        self::assertNull(ClientCertificates::commonNameOf('O=Example'));
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * @param array<string, string> $server
     * @param array<string, string> $headers
     */
    private function request(array $server = [], array $headers = [], string $remote = '203.0.113.9'): Request
    {
        return Request::create('GET', '/', [
            'server' => ['REMOTE_ADDR' => $remote, 'HTTPS' => 'on', ...$server],
            'headers' => $headers,
            'trustedProxies' => [self::PROXY],
        ]);
    }

    /** @param array<string, string> $override */
    private function viaServer(array $override = []): Request
    {
        return $this->request([
            'SSL_CLIENT_VERIFY' => 'SUCCESS',
            'SSL_CLIENT_CERT' => $this->pki()->pem('client'),
            ...$override,
        ]);
    }

    private function viaProxy(string $certificate, ?string $verify = 'SUCCESS', string $remote = self::PROXY): Request
    {
        $headers = ['X-Client-Cert' => $certificate];

        if ($verify !== null) {
            $headers['X-Client-Verify'] = $verify;
        }

        return $this->request([], $headers, $remote);
    }

    private function proxied(): ClientCertificates
    {
        return new ClientCertificates([], 'X-Client-Cert');
    }

    /** @param array<string, mixed> $meta */
    private function route(array $meta): Route
    {
        return (new Route('POST', '/partner/orders', static fn(): Response => new Response('ok')))->name('partner.orders')->meta($meta);
    }

    private function assertForbidden(\Closure $call, string $message): void
    {
        try {
            $call();
            self::fail('the request was let in');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function pki(): TestCertificates
    {
        return self::$pki ?? throw new \LogicException('no certificates');
    }
}
