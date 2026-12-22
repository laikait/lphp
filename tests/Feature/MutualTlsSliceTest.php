<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Core\Application;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Routing\Route;
use App\Engine\Routing\Router;
use App\Engine\Security\ClientCertificates;
use App\Tests\Support\TestCase;
use App\Tests\Support\TestCertificates;

/**
 * meta(['mtls' => …]) through the shipped application: the setting, the
 * Guard listener and a handler that asks who called.
 */
final class MutualTlsSliceTest extends TestCase
{
    private const PROXY = '10.0.0.5';

    private static ?TestCertificates $pki = null;

    private Application $app;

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

        $this->app = $this->shippedApplication([
            'app' => ['debug' => false],
            'security' => ['mtls' => [
                'certificate_header' => 'X-Client-Cert',
                'verify_header' => 'X-Client-Verify',
                'allow' => ['partners' => ['fingerprints' => [$this->pki()->fingerprint('client')]]],
            ]],
        ])->boot();

        $router = $this->app->container()->get(Router::class);
        $router->add((new Route('POST', '/partner/orders', static fn(Request $request, ClientCertificates $certificates): Response => new Response(
            'hello ' . ($certificates->of($request)->commonName ?? 'nobody'),
        )))->meta(['mtls' => 'partners', 'csrf' => false]));
        $router->add((new Route('GET', '/internal/ping', static fn(): Response => new Response('pong')))->meta(['mtls' => true]));
    }

    public function test_an_allowed_certificate_gets_in_and_the_handler_knows_who_called(): void
    {
        $response = $this->app->handle($this->post('client'));

        self::assertSame(200, $response->status(), $response->body());
        self::assertSame('hello ' . TestCertificates::CLIENT_CN, $response->body());
    }

    public function test_a_verified_certificate_that_is_not_on_the_list_gets_403(): void
    {
        self::assertSame(403, $this->app->handle($this->post('stranger'))->status());
    }

    public function test_no_certificate_gets_403(): void
    {
        self::assertSame(403, $this->app->handle(Request::create('POST', '/partner/orders', ['server' => ['REMOTE_ADDR' => self::PROXY]]))->status());
    }

    public function test_headers_from_outside_the_trusted_proxies_count_for_nothing(): void
    {
        self::assertSame(403, $this->app->handle($this->post('client', remote: '203.0.113.9'))->status());
    }

    public function test_true_takes_any_verified_certificate(): void
    {
        $request = Request::create('GET', '/internal/ping', ['server' => [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTPS' => 'on',
            'SSL_CLIENT_VERIFY' => 'SUCCESS',
            'SSL_CLIENT_CERT' => $this->pki()->pem('stranger'),
        ]]);

        self::assertSame('pong', $this->app->handle($request)->body());
    }

    public function test_routes_without_the_rule_are_unaffected(): void
    {
        self::assertSame(200, $this->app->handle(Request::create('GET', '/health', ['server' => ['REMOTE_ADDR' => '203.0.113.9']]))->status());
    }

    private function post(string $certificate, string $remote = self::PROXY): Request
    {
        return Request::create('POST', '/partner/orders', [
            'server' => ['REMOTE_ADDR' => $remote],
            'headers' => ['X-Client-Cert' => \rawurlencode($this->pki()->pem($certificate)), 'X-Client-Verify' => 'SUCCESS'],
            // What public/index.php passes from http.trusted_proxies.
            'trustedProxies' => [self::PROXY],
        ]);
    }

    private function pki(): TestCertificates
    {
        return self::$pki ?? throw new \LogicException('no certificates');
    }
}
