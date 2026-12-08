<?php

namespace App\Support;

/**
 * Checks a device-key signature made in the browser with WebCrypto
 * (ECDSA P-256 / SHA-256; public key as base64 SPKI, signature as base64 raw r||s).
 */
class DeviceSignature
{
    public static function verify(string $publicKeyB64, string $message, string $signatureB64): bool
    {
        $spki = base64_decode($publicKeyB64, true);
        $raw = base64_decode($signatureB64, true);
        if ($spki === false || $raw === false || strlen($raw) !== 64 || strlen($spki) > 200) {
            return false;
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }
        $details = openssl_pkey_get_details($key);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return false;
        }

        return openssl_verify($message, self::rawToDer($raw), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** WebCrypto gives r||s (32 bytes each); OpenSSL wants an ASN.1 DER SEQUENCE of two INTEGERs. */
    private static function rawToDer(string $raw): string
    {
        $int = function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
                $bytes = "\x00" . $bytes;
            }
            return "\x02" . chr(strlen($bytes)) . $bytes;
        };
        $body = $int(substr($raw, 0, 32)) . $int(substr($raw, 32, 32));

        return "\x30" . chr(strlen($body)) . $body;
    }
}
