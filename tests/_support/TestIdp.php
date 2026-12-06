<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A throwaway OpenID Connect signing key for tests: RS256 id_tokens and the
 * matching JWKS, generated once per process (nothing is checked in).
 *
 *   TestIdp::jwks()                     {"keys": [<public key 'test-key-1'>]}
 *   TestIdp::idToken($claims)           signed with that key
 *   TestIdp::idToken($claims, [], 'b')  signed with a second, unrelated key
 */
final class TestIdp
{
    /**
     * @var array<string, OpenSSLAsymmetricKey>
     */
    private static array $keys = [];

    public static function key(string $name = 'a'): OpenSSLAsymmetricKey
    {
        return self::$keys[$name] ??= self::generate();
    }

    public static function kid(string $name = 'a'): string
    {
        return 'test-key-' . $name;
    }

    /**
     * The public half of a key as a JWK.
     */
    public static function jwk(string $name = 'a'): array
    {
        $rsa = openssl_pkey_get_details(self::key($name))['rsa'];

        return [
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::kid($name),
            'n'   => self::b64url($rsa['n']), 'e' => self::b64url($rsa['e']),
        ];
    }

    /**
     * @param list<string> $names
     */
    public static function jwks(array $names = ['a']): array
    {
        return ['keys' => array_map(self::jwk(...), $names)];
    }

    /**
     * An RS256 JWT over $claims. $header entries override the defaults
     * (alg RS256, kid of the signing key); pass ['kid' => null] to drop the kid.
     */
    public static function idToken(array $claims, array $header = [], string $key = 'a'): string
    {
        $header = array_filter($header + ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::kid($key)], static fn ($v) => $v !== null);
        $input  = self::b64url((string) json_encode($header)) . '.' . self::b64url((string) json_encode($claims));
        if (! openssl_sign($input, $sig, self::key($key), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('openssl_sign failed');
        }

        return $input . '.' . self::b64url($sig);
    }

    /**
     * A JWT with an arbitrary header and signature, for algorithm-confusion cases.
     */
    public static function unsigned(array $claims, array $header, string $signature = ''): string
    {
        return self::b64url((string) json_encode($header)) . '.' . self::b64url((string) json_encode($claims)) . '.' . self::b64url($signature);
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function generate(): OpenSSLAsymmetricKey
    {
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key  = @openssl_pkey_new($opts);
        if ($key === false) {
            // Windows PHP builds often ship without a findable openssl.cnf;
            // key generation only needs an (almost) empty one.
            while (openssl_error_string() !== false) {
                // drain the error queue
            }
            $cnf = tempnam(sys_get_temp_dir(), 'thssl');
            file_put_contents($cnf, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
            $key = openssl_pkey_new($opts + ['config' => $cnf]);
            @unlink($cnf);
        }
        if ($key === false) {
            throw new RuntimeException('Could not generate an RSA test key: ' . (string) openssl_error_string());
        }

        return $key;
    }
}
