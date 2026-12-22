<?php

declare(strict_types=1);

namespace App\Engine\Security;

use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Routing\Route;

/**
 * Mutual TLS on the way in: which verified client certificate a request came
 * with, and the route rule that requires one.
 *
 *     $routes->post('/partner/orders', ReceiveOrder::class)
 *         ->meta(['mtls' => 'partners', 'csrf' => false]);
 *
 * `'mtls' => true` lets in any certificate the TLS layer verified, which is
 * enough when that layer trusts only a CA of your own. `'mtls' => 'partners'`
 * also requires the certificate to be on the list of that name in
 * security.mtls.allow, by SHA-256 fingerprint or by common name. Anything else
 * is answered 403 before the handler runs. A handler that wants to know who
 * called asks of($request).
 *
 * **PHP never sees the handshake.** nginx, Apache or a load balancer checks the
 * certificate against its CA and passes the result on, in one of two ways:
 *
 *   - **server variables**, when the web server in front of PHP did the TLS:
 *     SSL_CLIENT_VERIFY, SSL_CLIENT_CERT, SSL_CLIENT_S_DN, SSL_CLIENT_I_DN and
 *     SSL_CLIENT_M_SERIAL (or SSL_CLIENT_SERIAL), as Apache's mod_ssl names them
 *     and as an nginx fastcgi_param can. A client cannot set a server variable
 *     -- its headers arrive as HTTP_* -- so these are always read.
 *   - **headers from a proxy**, when TLS ended one hop earlier: the certificate
 *     in security.mtls.certificate_header, URL-encoded PEM or base64 DER, and
 *     "SUCCESS" in security.mtls.verify_header. Any client can send a header,
 *     so these are read only from a request whose REMOTE_ADDR is one of
 *     http.trusted_proxies, and only when certificate_header is set.
 *
 * Only "SUCCESS" counts. Apache's GENEROUS and nginx's FAILED:reason both mean a
 * certificate the TLS layer did not vouch for, and NONE means there was none.
 * A certificate whose dates have passed, or not yet come, is refused here too,
 * in case the layer in front was told not to check.
 *
 * Browsers send a certificate automatically, the way they send cookies, so an
 * mTLS route is not exempt from CSRF: a route called by another service rather
 * than a browser says `'csrf' => false` itself.
 */
final class ClientCertificates
{
    public const META = 'mtls';

    private const LIST_KEYS = ['fingerprints', 'common_names'];

    /** @var array<string, array{fingerprints: list<string>, common_names: list<string>}> */
    private readonly array $allow;

    /**
     * @param array<mixed>      $allow            name => ['fingerprints' => [...], 'common_names' => [...]]
     * @param string            $certificateHeader the header a trusted proxy puts the certificate in; '' reads no header
     * @param string            $verifyHeader      the header it puts the verification result in; '' when it forwards verified certificates only
     * @param ?\Closure(): int  $clock             the time to check validity dates against; replaced in tests
     *
     * @throws SecurityException when an allow-list is not a list of fingerprints and common names
     */
    public function __construct(
        array $allow = [],
        private readonly string $certificateHeader = '',
        private readonly string $verifyHeader = 'X-Client-Verify',
        private readonly ?\Closure $clock = null,
    ) {
        $this->allow = self::lists($allow);
    }

    /** The verified certificate this request came with, or null. */
    public function of(Request $request): ?ClientCertificate
    {
        return $this->fromServer($request) ?? $this->fromProxy($request);
    }

    /**
     * dispatch.before, through Guard: refuse a route's request that lacks the
     * certificate the route's meta asks for.
     *
     * @throws HttpException     403 without a verified certificate, or with one not on the list
     * @throws SecurityException when the route names a list that is not configured
     */
    public function enforce(Route $route, Request $request): void
    {
        /** @var mixed $rule */
        $rule = $route->metaValue(self::META);

        if ($rule === null || $rule === false) {
            return;
        }

        if ($rule !== true && (!\is_string($rule) || !isset($this->allow[$rule]))) {
            throw SecurityException::mtlsConfig(\sprintf(
                'the route %s has meta "mtls" => %s, which is neither true nor a list in security.mtls.allow',
                $route->routeName() ?? $route->method() . ' ' . $route->path(),
                \is_string($rule) ? '"' . $rule . '"' : \get_debug_type($rule),
            ));
        }

        $certificate = $this->of($request) ?? throw HttpException::forbidden('This address requires a verified client certificate.');

        if (\is_string($rule) && !$this->allows($rule, $certificate)) {
            throw HttpException::forbidden('This client certificate is not allowed here.');
        }
    }

    /** Whether the list of this name has the certificate on it, by fingerprint or by common name. */
    public function allows(string $list, ClientCertificate $certificate): bool
    {
        $entries = $this->allow[$list] ?? null;

        if ($entries === null) {
            return false;
        }

        if ($certificate->fingerprint !== null && \in_array($certificate->fingerprint, $entries['fingerprints'], true)) {
            return true;
        }

        return $certificate->commonName !== null && \in_array($certificate->commonName, $entries['common_names'], true);
    }

    /** A fingerprint as it is compared: lower-case hex, no colons, no "sha256:" prefix. */
    public static function normalizeFingerprint(string $fingerprint): string
    {
        $fingerprint = \strtolower(\trim($fingerprint));

        if (\str_starts_with($fingerprint, 'sha256:')) {
            $fingerprint = \substr($fingerprint, 7);
        }

        return \str_replace([':', ' '], '', $fingerprint);
    }

    // ---- reading ------------------------------------------------------------

    private function fromServer(Request $request): ?ClientCertificate
    {
        if (self::server($request, 'SSL_CLIENT_VERIFY') !== 'SUCCESS') {
            return null;
        }

        $subject = self::server($request, 'SSL_CLIENT_S_DN');
        $issuer = self::server($request, 'SSL_CLIENT_I_DN');
        $serial = self::server($request, 'SSL_CLIENT_M_SERIAL') ?? self::server($request, 'SSL_CLIENT_SERIAL');
        $pem = self::server($request, 'SSL_CLIENT_CERT');

        if ($pem !== null && self::canParse()) {
            $parsed = $this->parse($pem);

            if ($parsed === null) {
                return null;
            }

            return new ClientCertificate(
                $subject ?? $parsed->subject,
                $parsed->commonName,
                $parsed->fingerprint,
                $issuer ?? $parsed->issuer,
                $serial ?? $parsed->serial,
                'server',
            );
        }

        if ($subject === null) {
            return null;
        }

        return new ClientCertificate($subject, self::commonNameOf($subject), null, $issuer, $serial, 'server');
    }

    private function fromProxy(Request $request): ?ClientCertificate
    {
        if ($this->certificateHeader === '' || !$request->fromTrustedProxy()) {
            return null;
        }

        if ($this->verifyHeader !== '' && \trim((string) $request->header($this->verifyHeader)) !== 'SUCCESS') {
            return null;
        }

        $value = $request->header($this->certificateHeader);
        $pem = $value === null ? null : self::pemFrom($value);

        if ($pem === null || !self::canParse()) {
            return null;
        }

        $parsed = $this->parse($pem);

        return $parsed === null ? null : new ClientCertificate(
            $parsed->subject,
            $parsed->commonName,
            $parsed->fingerprint,
            $parsed->issuer,
            $parsed->serial,
            'proxy',
        );
    }

    /**
     * A server variable, or the REDIRECT_ copy Apache leaves after a rewrite
     * to the front controller. Both are set by the server, never by a client.
     */
    private static function server(Request $request, string $name): ?string
    {
        foreach ([$name, 'REDIRECT_' . $name] as $key) {
            /** @var mixed $value */
            $value = $request->server($key);

            if (\is_string($value) && \trim($value) !== '') {
                return \trim($value);
            }
        }

        return null;
    }

    /**
     * PEM from a header: URL-encoded PEM (nginx's $ssl_client_escaped_cert,
     * AWS ALB) or base64 DER without the BEGIN and END lines (Traefik,
     * HAProxy). Of a comma-separated chain, the first is the client's.
     */
    private static function pemFrom(string $value): ?string
    {
        $value = \trim(\rawurldecode($value));

        if (\str_contains($value, '-----BEGIN CERTIFICATE-----')) {
            // nginx's older $ssl_client_cert continues each line with a tab.
            return \str_replace("\t", '', $value);
        }

        $first = (string) \preg_replace('/\s+/', '', \explode(',', $value)[0]);
        $der = \base64_decode($first, true);

        if ($der === false || $der === '') {
            return null;
        }

        return "-----BEGIN CERTIFICATE-----\n" . \chunk_split(\base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    private static function canParse(): bool
    {
        return \function_exists('openssl_x509_read');
    }

    /** The certificate read, if it is one and is within its dates. */
    private function parse(string $pem): ?ClientCertificate
    {
        $certificate = @\openssl_x509_read($pem);

        if ($certificate === false) {
            return null;
        }

        $info = \openssl_x509_parse($certificate);
        $fingerprint = \openssl_x509_fingerprint($certificate, 'sha256');

        if (!\is_array($info) || !\is_string($fingerprint)) {
            return null;
        }

        $now = $this->clock !== null ? ($this->clock)() : \time();
        $from = $info['validFrom_time_t'] ?? null;
        $to = $info['validTo_time_t'] ?? null;

        if (!\is_int($from) || !\is_int($to) || $now < $from || $now > $to) {
            return null;
        }

        $subject = \is_array($info['subject'] ?? null) ? $info['subject'] : [];
        $issuer = \is_array($info['issuer'] ?? null) ? $info['issuer'] : [];
        /** @var mixed $cn */
        $cn = $subject['CN'] ?? null;

        if (\is_array($cn)) {
            /** @var mixed $cn */
            $cn = \end($cn);
        }

        /** @var mixed $serial */
        $serial = $info['serialNumberHex'] ?? $info['serialNumber'] ?? null;

        return new ClientCertificate(
            self::distinguishedName($subject),
            \is_string($cn) && $cn !== '' ? $cn : null,
            \strtolower($fingerprint),
            $issuer === [] ? null : self::distinguishedName($issuer),
            \is_scalar($serial) ? (string) $serial : null,
        );
    }

    /**
     * A parsed name in the RFC 4514 form nginx and Apache 2.4 print: most
     * specific first, "CN=client,O=Example,C=GB".
     *
     * @param array<mixed> $parts as openssl_x509_parse() gives them, least specific first
     */
    private static function distinguishedName(array $parts): string
    {
        $rdns = [];

        foreach ($parts as $type => $values) {
            foreach (\is_array($values) ? $values : [$values] as $value) {
                if (\is_scalar($value)) {
                    $rdns[] = $type . '=' . self::escape((string) $value);
                }
            }
        }

        return \implode(',', \array_reverse($rdns));
    }

    private static function escape(string $value): string
    {
        $value = (string) \preg_replace('/([,+"\\\\<>;])/', '\\\\$1', $value);

        if (\str_starts_with($value, ' ') || \str_starts_with($value, '#')) {
            $value = '\\' . $value;
        }

        return \str_ends_with($value, ' ') ? \substr($value, 0, -1) . '\\ ' : $value;
    }

    /**
     * The common name in a subject the server passed as text. Two forms are
     * in use: RFC 4514, most specific first ("CN=a,O=b", nginx and Apache 2.4),
     * and OpenSSL's old one, most specific last ("/O=b/CN=a", Apache with
     * LegacyDNStringFormat). Either way it is the most specific CN.
     */
    public static function commonNameOf(string $subject): ?string
    {
        if (\str_starts_with($subject, '/')) {
            $found = null;

            foreach (\explode('/', \substr($subject, 1)) as $part) {
                if (\strncasecmp($part, 'CN=', 3) === 0) {
                    $found = \substr($part, 3);
                }
            }

            return $found === '' ? null : $found;
        }

        // Split on the commas and pluses that are not escaped, then unescape.
        $parts = \preg_split('/(?<!\\\\)(?:\\\\\\\\)*\K[,+]/', $subject) ?: [];

        foreach ($parts as $part) {
            $part = \trim($part);

            if (\strncasecmp($part, 'CN=', 3) === 0) {
                $value = (string) \preg_replace_callback(
                    '/\\\\([0-9a-fA-F]{2}|.)/',
                    static fn(array $m): string => \strlen($m[1]) === 2 ? (string) \hex2bin($m[1]) : $m[1],
                    \substr($part, 3),
                );

                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $allow
     *
     * @return array<string, array{fingerprints: list<string>, common_names: list<string>}>
     */
    private static function lists(array $allow): array
    {
        $lists = [];

        foreach ($allow as $name => $entries) {
            if (!\is_string($name) || $name === '' || !\is_array($entries)) {
                throw SecurityException::mtlsConfig('security.mtls.allow maps a list name to [\'fingerprints\' => [...], \'common_names\' => [...]]');
            }

            $unknown = \array_diff(\array_map('strval', \array_keys($entries)), self::LIST_KEYS);

            if ($unknown !== []) {
                throw SecurityException::mtlsConfig(\sprintf(
                    'security.mtls.allow.%s has "%s"; a list has only fingerprints and common_names',
                    $name,
                    \implode('", "', $unknown),
                ));
            }

            $list = ['fingerprints' => [], 'common_names' => []];

            foreach (self::LIST_KEYS as $key) {
                foreach ((array) ($entries[$key] ?? []) as $entry) {
                    if (!\is_string($entry) || \trim($entry) === '') {
                        throw SecurityException::mtlsConfig(\sprintf('security.mtls.allow.%s.%s holds something that is not a non-empty string', $name, $key));
                    }

                    $list[$key][] = $key === 'fingerprints' ? self::normalizeFingerprint($entry) : $entry;
                }
            }

            foreach ($list['fingerprints'] as $fingerprint) {
                if (\preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
                    throw SecurityException::mtlsConfig(\sprintf(
                        'security.mtls.allow.%s has the fingerprint "%s", which is not a SHA-256 one (64 hex digits)',
                        $name,
                        $fingerprint,
                    ));
                }
            }

            $lists[$name] = $list;
        }

        return $lists;
    }
}
