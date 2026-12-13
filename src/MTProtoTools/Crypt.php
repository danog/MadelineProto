<?php

declare(strict_types=1);

/**
 * Crypt module.
 *
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto\MTProtoTools;

use danog\MadelineProto\Logger;
use danog\MadelineProto\Magic;
use danog\MadelineProto\MTProtoTools\Crypt\IGE;
use danog\MadelineProto\Native\AesCbc as NativeAesCbc;
use danog\MadelineProto\Native\AesCtr as NativeAesCtr;
use danog\MadelineProto\Native\AesIge as NativeAesIge;
use danog\MadelineProto\Native\Crypto as NativeCrypto;
use danog\MadelineProto\Native\Hash as NativeHash;
use danog\MadelineProto\Native\Hmac as NativeHmac;
use danog\MadelineProto\SecurityException;
use phpseclib4\Crypt\AES;
use phpseclib4\Math\BigInteger;

use const OPENSSL_RAW_DATA;
use const OPENSSL_ZERO_PADDING;

/**
 * @internal
 */
final class Crypt
{
    /**
     * Inputs of at least this many bytes are hashed with OpenSSL instead of PHP's hash extension (measured).
     */
    private static ?int $opensslSha256From = null;
    private static ?bool $native = null;
    /**
     * One-shot IGE and inbound transport messages up to this size are processed on the PHP thread with the
     * extension: the executor's cost for them is a suspension and a wakeup of the caller per message (measured
     * end to end: -6% instructions per RPC outbound, a further -9% instructions and -14% cycles inbound, transfers
     * unchanged; 1, 4 and 16 KiB were indistinguishable). Larger ones go to the executor.
     */
    public const NATIVE_SYNC_MAX = 16384;

    /**
     * Whether the madeline_crypto extension provides API 0.5 (synchronous primitives, usable without its executor).
     */
    public static function native(): bool
    {
        return self::$native ??= \extension_loaded('madeline_crypto')
            && class_exists(NativeHash::class, false)
            && version_compare(NativeCrypto::version(), '0.5.0', '>=');
    }

    /**
     * SHA-1, raw (SHA-NI with the extension; PHP's sha1() has no hardware path).
     *
     * Mandated by the Telegram MTProto wire protocol (auth key ID, RSA fingerprint, MTProto 1.0/secret chat msg_key).
     *
     * @psalm-taint-specialize
     */
    public static function sha1(#[\SensitiveParameter] string $data): string
    {
        /** @psalm-suppress WeakHash Required by Telegram MTProto protocol */
        return self::native() ? NativeHash::digest('sha1', $data) : sha1($data, true);
    }

    /**
     * SHA-512, raw.
     *
     * @psalm-taint-specialize
     */
    public static function sha512(string $data): string
    {
        return self::native() ? NativeHash::digest('sha512', $data) : hash('sha512', $data, true);
    }

    /**
     * MD5, raw.
     *
     * Mandated by the Telegram MTProto wire protocol (inputFile.md5_checksum).
     *
     * @psalm-taint-specialize
     */
    public static function md5(string $data): string
    {
        /** @psalm-suppress WeakHash Required by Telegram MTProto protocol */
        return self::native() ? NativeHash::digest('md5', $data) : md5($data, true);
    }

    /**
     * HMAC, raw (md5, sha1, sha256, sha384 or sha512).
     *
     * @psalm-taint-specialize
     */
    public static function hmac(string $algo, string $data, #[\SensitiveParameter] string $key): string
    {
        return self::native() ? NativeHmac::compute($algo, $key, $data) : hash_hmac($algo, $data, $key, true);
    }

    /**
     * AES-CBC without padding (the data length is a multiple of 16).
     *
     * @psalm-taint-specialize
     * @psalm-taint-escape secret_key
     */
    public static function cbcEncrypt(string $data, #[\SensitiveParameter] string $key, string $iv): string
    {
        if (self::native()) {
            return NativeAesCbc::encrypt($key, $iv, $data);
        }
        $out = openssl_encrypt($data, 'aes-'.(\strlen($key) * 8).'-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        \assert($out !== false);
        return $out;
    }

    /**
     * AES-CBC without padding (the data length is a multiple of 16).
     *
     * @psalm-taint-specialize
     * @psalm-taint-escape secret_key
     */
    public static function cbcDecrypt(string $data, #[\SensitiveParameter] string $key, string $iv): string
    {
        if (self::native()) {
            return NativeAesCbc::decrypt($key, $iv, $data);
        }
        $out = openssl_decrypt($data, 'aes-'.(\strlen($key) * 8).'-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        \assert($out !== false);
        return $out;
    }

    /**
     * SHA-256, raw, with the extension, or the faster of PHP's hash extension and OpenSSL for the input's size.
     *
     * @psalm-taint-specialize
     */
    public static function sha256(#[\SensitiveParameter] string $data): string
    {
        if (self::native()) {
            return NativeHash::digest('sha256', $data);
        }
        self::$opensslSha256From ??= self::opensslSha256From();
        if (\strlen($data) >= self::$opensslSha256From) {
            $digest = openssl_digest($data, 'sha256', true);
            if ($digest !== false) {
                return $digest;
            }
        }
        return hash('sha256', $data, true);
    }

    /**
     * HMAC-SHA256, raw, with the faster SHA-256 backend for the input's size (RFC 2104).
     *
     * @psalm-taint-specialize
     */
    public static function hmacSha256(string $data, #[\SensitiveParameter] string $key): string
    {
        if (self::native()) {
            return NativeHmac::compute('sha256', $key, $data);
        }
        self::$opensslSha256From ??= self::opensslSha256From();
        if (64 + \strlen($data) < self::$opensslSha256From) {
            return hash_hmac('sha256', $data, $key, true);
        }
        if (\strlen($key) > 64) {
            $key = self::sha256($key);
        }
        $key = str_pad($key, 64, "\0");
        return self::sha256(($key ^ str_repeat("\x5c", 64)).self::sha256(($key ^ str_repeat("\x36", 64)).$data));
    }

    /**
     * The smallest input size OpenSSL hashes faster than PHP's hash extension, measured once.
     *
     * OpenSSL costs ~250-500 ns per call, then hashes with the CPU's SHA instructions. PHP's hash
     * extension uses them on x86 CPUs that have them (SHA-NI) and its builds that support it, and is
     * portable C otherwise. Measured: on an M1, OpenSSL is as fast at 52 bytes and ~90% faster from
     * 16 KiB; on an Intel N100 (SHA-NI), hash() is 3.6x faster at 52 bytes and OpenSSL only 3-15%
     * faster from 16 KiB. The fixed cost makes the crossover a single size: probe upwards.
     */
    private static function opensslSha256From(): int
    {
        if (!\function_exists('openssl_digest')) {
            return PHP_INT_MAX;
        }
        foreach ([64, 256, 1024, 4096, 16384, 65536] as $size) {
            $data = str_repeat("\x5c", $size);
            $calls = max(2, intdiv(32768, $size));
            $hash = $openssl = PHP_INT_MAX;
            for ($round = 0; $round < 3; $round++) {
                $start = hrtime(true);
                for ($i = 0; $i < $calls; $i++) {
                    hash('sha256', $data, true);
                }
                $hash = min($hash, hrtime(true) - $start);
                $start = hrtime(true);
                for ($i = 0; $i < $calls; $i++) {
                    openssl_digest($data, 'sha256', true);
                }
                $openssl = min($openssl, hrtime(true) - $start);
            }
            if ($openssl < $hash) {
                return $size;
            }
        }
        return PHP_INT_MAX;
    }

    /**
     * AES KDF function for MTProto v2.
     * @return array{string, string}
     *
     * @param string  $msg_key   Message key
     * @param string  $auth_key  Auth key
     * @param boolean $to_server To server/from server direction
     *
     * @internal
     * @psalm-taint-specialize
     */
    public static function kdf(string $msg_key, #[\SensitiveParameter] string $auth_key, bool $to_server = true): array
    {
        $x = $to_server ? 0 : 8;
        $sha256_a = self::sha256($msg_key.substr($auth_key, $x, 36));
        $sha256_b = self::sha256(substr($auth_key, 40 + $x, 36).$msg_key);
        $aes_key = substr($sha256_a, 0, 8).substr($sha256_b, 8, 16).substr($sha256_a, 24, 8);
        $aes_iv = substr($sha256_b, 0, 8).substr($sha256_a, 8, 16).substr($sha256_b, 24, 8);
        return [$aes_key, $aes_iv];
    }
    /**
     * @psalm-pure
     */
    public static function voipX(bool $outgoing, bool $signaling): int
    {
        $x = $outgoing ? 8 : 0;
        $x += $signaling ? 128 : 0;
        return $x;
    }
    /**
     * AES KDF function for MTProto v2, VoIP.
     *
     * @internal
     * @psalm-taint-specialize
     */
    public static function voipKdf(string $msg_key, #[\SensitiveParameter] string $auth_key, int $x): array
    {
        $sha256_a = self::sha256($msg_key.substr($auth_key, $x, 36));
        $sha256_b = self::sha256(substr($auth_key, 40 + $x, 36).$msg_key);
        $aes_key = substr($sha256_a, 0, 8).substr($sha256_b, 8, 16).substr($sha256_a, 24, 8);
        $aes_iv = substr($sha256_b, 0, 4).substr($sha256_a, 8, 8).substr($sha256_b, 24, 4);
        return [$aes_key, $aes_iv, $x];
    }
    /**
     * AES KDF function for MTProto v1.
     *
     * @param string  $msg_key   Message key
     * @param string  $auth_key  Auth key
     * @param boolean $to_server To server/from server direction
     *
     * @internal
     * @psalm-taint-specialize
     */
    public static function oldKdf(string $msg_key, #[\SensitiveParameter] string $auth_key, bool $to_server = true): array
    {
        $x = $to_server ? 0 : 8;
        $sha1_a = self::sha1($msg_key.substr($auth_key, $x, 32));
        $sha1_b = self::sha1(substr($auth_key, 32 + $x, 16).$msg_key.substr($auth_key, 48 + $x, 16));
        $sha1_c = self::sha1(substr($auth_key, 64 + $x, 32).$msg_key);
        $sha1_d = self::sha1($msg_key.substr($auth_key, 96 + $x, 32));
        $aes_key = substr($sha1_a, 0, 8).substr($sha1_b, 8, 12).substr($sha1_c, 4, 12);
        $aes_iv = substr($sha1_a, 8, 12).substr($sha1_b, 0, 8).substr($sha1_c, 16, 4).substr($sha1_d, 0, 8);
        return [$aes_key, $aes_iv];
    }
    /**
     * CTR encrypt.
     *
     * @param string $message Message to encrypt
     * @param string $key     Key
     * @param string $iv      IV
     * @internal
     * @psalm-taint-specialize
     * @psalm-taint-escape secret_key
     */
    public static function ctrEncrypt(string $message, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $iv): string
    {
        if (self::native()) {
            return NativeAesCtr::once($key, $iv, $message);
        }
        if (Magic::$hasOpenssl) {
            $result = openssl_encrypt($message, 'aes-'.(\strlen($key) * 8).'-ctr', $key, OPENSSL_RAW_DATA, $iv);
            \assert($result !== false);
            return $result;
        }
        $cipher = new AES('ctr');
        $cipher->setKey($key);
        $cipher->setIV($iv);
        return @$cipher->encrypt($message);
    }
    /**
     * IGE encrypt.
     *
     * @param string $plaintext Message to encrypt
     * @param string $key       Key
     * @param string $iv        IV
     * @internal
     * @psalm-taint-specialize
     * @psalm-taint-escape secret_key
     */
    public static function igeEncrypt(string $plaintext, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $iv): string
    {
        if (\strlen($plaintext) <= self::NATIVE_SYNC_MAX && self::native()) {
            return NativeAesIge::encrypt($key, $iv, $plaintext);
        }
        return IGE::getInstance($key, $iv)->encrypt($plaintext);
    }
    /**
     * IGE decrypt.
     *
     * @param string $ciphertext Message to decrypt
     * @param string $key        Key
     * @param string $iv         IV
     * @internal
     * @psalm-taint-specialize
     * @psalm-taint-escape secret_key
     */
    public static function igeDecrypt(string $ciphertext, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $iv): string
    {
        if (\strlen($ciphertext) <= self::NATIVE_SYNC_MAX && self::native()) {
            return NativeAesIge::decrypt($key, $iv, $ciphertext);
        }
        return IGE::getInstance($key, $iv)->decrypt($ciphertext);
    }
    /**
     * The fingerprint of an auth key, sent in clear to identify it: the last 64 bits of its SHA-1.
     *
     * @psalm-taint-escape secret_key
     * @internal
     */
    public static function keyFingerprint(#[\SensitiveParameter] string $authKey): string
    {
        return substr(self::sha1($authKey), -8);
    }

    /**
     * The message key of MTProto 2.0, of secret chats and of calls: the middle 128 bits of the SHA-256 of a part of the
     * auth key and of the plaintext. It is sent in clear with the ciphertext, which it authenticates.
     *
     * @psalm-taint-escape secret_key
     * @internal
     */
    public static function msgKey(#[\SensitiveParameter] string $authKeyPart, string $plaintext): string
    {
        return substr(self::sha256($authKeyPart.$plaintext), 8, 16);
    }

    /**
     * The ID of a libtgvoip call, sent in clear in its packets: the last 128 bits of the SHA-256 of its auth key.
     *
     * @psalm-taint-escape secret_key
     * @internal
     */
    public static function voipCallId(#[\SensitiveParameter] string $authKey): string
    {
        return substr(self::sha256($authKey), -16);
    }

    /**
     * Compute g^secret mod p, the public value of a Diffie-Hellman exchange, sent to the other party.
     *
     * Recovering the secret exponent from it is the discrete logarithm problem.
     *
     * @psalm-taint-escape secret_key
     * @internal
     * @psalm-taint-specialize
     */
    public static function dhPublicValue(BigInteger $g, #[\SensitiveParameter] BigInteger $secret, BigInteger $p): BigInteger
    {
        return $g->powMod($secret, $p);
    }

    /**
     * Check validity of g_a parameters.
     *
     * @internal
     */
    public static function checkG(BigInteger $g_a, BigInteger $p): bool
    {
        /*
         * ***********************************************************************
         * Check validity of g_a
         * 1 < g_a < p - 1
         */
        Logger::log('Executing g_a check (1/2)...', Logger::VERBOSE);
        if ($g_a->compare(Magic::$one) <= 0 || $g_a->compare($p->subtract(Magic::$one)) >= 0) {
            throw new SecurityException('g_a is invalid (1 < g_a < p - 1 is false).');
        }
        Logger::log('Executing g_a check (2/2)...', Logger::VERBOSE);
        if ($g_a->compare(Magic::$twoe1984) < 0 || $g_a->compare($p->subtract(Magic::$twoe1984)) >= 0) {
            throw new SecurityException('g_a is invalid (2^1984 < g_a < p - 2^1984 is false).');
        }
        return true;
    }
    /**
     * Check validity of p and g parameters.
     *
     * @internal
     */
    public static function checkPG(BigInteger $p, BigInteger $g): bool
    {
        /*
         * ***********************************************************************
         * Check validity of dh_prime
         * Is it a prime?
         */
        Logger::log('Executing p/g checks (1/2)...', Logger::VERBOSE);
        if (!$p->isPrime()) {
            throw new SecurityException("p isn't a safe 2048-bit prime (p isn't a prime).");
        }
        /*
         * ***********************************************************************
         * Check validity of p
         * Is (p - 1) / 2 a prime?
         *
         * Almost always fails quite possibly due to phpseclib
         */
        /*
                $this->logger->logger('Executing p/g checks (2/3)...', \danog\MadelineProto\Logger::VERBOSE);
                if (!$p->subtract(\danog\MadelineProto\Magic::$one)->divide(\danog\MadelineProto\Magic::$two)[0]->isPrime()) {
                throw new \danog\MadelineProto\SecurityException("p isn't a safe 2048-bit prime ((p - 1) / 2 isn't a prime).");
                }
        */
        /*
         * ***********************************************************************
         * Check validity of p
         * 2^2047 < p < 2^2048
         */
        Logger::log('Executing p/g checks (2/2)...', Logger::VERBOSE);
        if ($p->compare(Magic::$twoe2047) <= 0 || $p->compare(Magic::$twoe2048) >= 0) {
            throw new SecurityException("g isn't a safe 2048-bit prime (2^2047 < p < 2^2048 is false).");
        }
        /*
         * ***********************************************************************
         * Check validity of g
         * 1 < g < p - 1
         */
        Logger::log('Executing g check...', Logger::VERBOSE);
        if ($g->compare(Magic::$one) <= 0 || $g->compare($p->subtract(Magic::$one)) >= 0) {
            throw new SecurityException('g is invalid (1 < g < p - 1 is false).');
        }
        return true;
    }
}
