<?php

declare(strict_types=1);

namespace App\Engine\Security;

/**
 * A client certificate that the TLS layer in front of PHP verified: who called,
 * for a request that came in over mutual TLS.
 *
 * Only ClientCertificates makes one, and only for a certificate that was
 * verified -- there is no "unverified" state to forget to check.
 *
 * $fingerprint is the SHA-256 of the certificate's DER bytes, lower-case hex
 * with no colons, and is null when the server passed on the subject but not the
 * certificate itself. It is the identifier to pin: a subject is whatever the CA
 * agreed to write, and two certificates can share one.
 */
final class ClientCertificate
{
    /** @param 'server'|'proxy' $source */
    public function __construct(
        public readonly string $subject,
        public readonly ?string $commonName,
        public readonly ?string $fingerprint,
        public readonly ?string $issuer = null,
        public readonly ?string $serial = null,
        public readonly string $source = 'server',
    ) {}
}
