<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http\Client;

use App\Engine\Http\Client\Client;
use App\Engine\Http\Client\CurlTransport;
use App\Engine\Http\Client\HttpClientException;
use App\Engine\Http\Client\StreamTransport;
use App\Engine\Http\Client\Transport;
use App\Tests\Support\TestCase;
use App\Tests\Support\TestCertificates;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Both transports against a real HTTPS server on this machine that asks for a
 * client certificate: tests/Fixtures/Http/tls-server.php, with certificates
 * made for the run. It answers with the common name of the certificate it got.
 */
final class MutualTlsTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $base = '';

    private static ?TestCertificates $certificates = null;

    public static function setUpBeforeClass(): void
    {
        if (!TestCertificates::available()) {
            return;
        }

        self::$certificates = $pki = TestCertificates::create();

        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        $null = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = \proc_open(
            [\PHP_BINARY, \dirname(__DIR__, 3) . '/Fixtures/Http/tls-server.php', $address, $pki->path('server.pem'), $pki->path('server.key'), $pki->path('ca.pem')],
            [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;
        self::$base = 'https://' . $address;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @\stream_socket_client('tcp://' . $address, $errno, $error, 0.1);

            if ($probe !== false) {
                \fclose($probe);

                return;
            }

            \usleep(20_000);
        }

        self::fail('the TLS fixture server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            \proc_terminate(self::$server);
            \proc_close(self::$server);
        }

        self::$certificates?->remove();
    }

    protected function setUp(): void
    {
        if (self::$certificates === null) {
            self::markTestSkipped('the openssl extension is not loaded');
        }
    }

    /** @return iterable<string, array{\Closure(): Transport}> */
    public static function transports(): iterable
    {
        yield 'stream' => [static fn(): Transport => new StreamTransport()];

        if (CurlTransport::available()) {
            yield 'curl' => [static fn(): Transport => new CurlTransport()];
        }
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_the_certificate_is_presented(\Closure $transport): void
    {
        $response = $this->trusting($transport())
            ->withClientCertificate($this->pki()->path('client.pem'), $this->pki()->path('client.key'))
            ->get(self::$base . '/');

        self::assertSame(TestCertificates::CLIENT_CN, $response->json('cn'));
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_the_key_may_be_in_the_certificate_file(\Closure $transport): void
    {
        $response = $this->trusting($transport())
            ->withClientCertificate($this->pki()->path('client-combined.pem'))
            ->get(self::$base . '/');

        self::assertSame(TestCertificates::CLIENT_CN, $response->json('cn'));
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_an_encrypted_key_is_opened_with_its_passphrase(\Closure $transport): void
    {
        $response = $this->trusting($transport())
            ->withClientCertificate($this->pki()->path('client.pem'), $this->pki()->path('client-encrypted.key'), TestCertificates::PASSPHRASE)
            ->get(self::$base . '/');

        self::assertSame(TestCertificates::CLIENT_CN, $response->json('cn'));
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_the_wrong_passphrase_fails_without_showing_it(\Closure $transport): void
    {
        try {
            $this->trusting($transport())
                ->withClientCertificate($this->pki()->path('client.pem'), $this->pki()->path('client-encrypted.key'), 'not-the-passphrase')
                ->get(self::$base . '/');
            self::fail('a key that cannot be opened was used');
        } catch (HttpClientException $e) {
            self::assertStringNotContainsString('not-the-passphrase', $e->getMessage());
        }
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_a_server_that_requires_a_certificate_refuses_a_request_without_one(\Closure $transport): void
    {
        $this->expectException(HttpClientException::class);

        $this->trusting($transport())->get(self::$base . '/');
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_a_certificate_from_another_ca_is_refused_by_the_server(\Closure $transport): void
    {
        $this->expectException(HttpClientException::class);

        $this->trusting($transport())
            ->withClientCertificate($this->pki()->path('stranger.pem'), $this->pki()->path('stranger.key'))
            ->get(self::$base . '/');
    }

    /** Without the CA bundle the server's own certificate is not trusted: verification stays on. */
    #[DataProvider('transports')]
    public function test_the_server_is_still_verified(\Closure $transport): void
    {
        $this->expectException(HttpClientException::class);

        (new Client($transport()))->timeout(5)
            ->withClientCertificate($this->pki()->path('client.pem'), $this->pki()->path('client.key'))
            ->get(self::$base . '/');
    }

    /** @param \Closure(): Transport $transport */
    #[DataProvider('transports')]
    public function test_a_missing_file_is_named_before_connecting(\Closure $transport): void
    {
        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('the client key /nowhere/client.key is not a readable file');

        $this->trusting($transport())
            ->withClientCertificate($this->pki()->path('client.pem'), '/nowhere/client.key')
            ->get(self::$base . '/');
    }

    private function trusting(Transport $transport): Client
    {
        return (new Client($transport))->timeout(5)->withCaBundle($this->pki()->path('ca.pem'));
    }

    private function pki(): TestCertificates
    {
        return self::$certificates ?? throw new \LogicException('no certificates');
    }
}
