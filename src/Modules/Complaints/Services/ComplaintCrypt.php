<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * H-22 / R-02: complaint content (subject, description, closing note, message bodies, attachment names and file
 * contents) is encrypted with a DEDICATED key, never APP_KEY: config('hr.complaints.key') ("base64:" + 32 bytes, cipher
 * app.cipher) or, when empty, the contents of the file at config('hr.complaints.key_file'). Read lazily at first use
 * (so the config can change at runtime, e.g. in tests); refused when missing or equal to APP_KEY.
 */
final class ComplaintCrypt
{
    /** @var array<string, Encrypter> by key string */
    private static array $encrypters = [];

    public function encryptString(string $value): string
    {
        return $this->encrypter()->encryptString($value);
    }

    public function decryptString(string $payload): string
    {
        return $this->encrypter()->decryptString($payload);
    }

    public function encrypter(): Encrypter
    {
        $key = $this->keyString();

        return self::$encrypters[$key] ??= new Encrypter($this->rawKey($key), (string) config('app.cipher'));
    }

    private function keyString(): string
    {
        $key = config('hr.complaints.key');

        if (! is_string($key) || trim($key) === '') {
            $file = config('hr.complaints.key_file');
            $key = is_string($file) && $file !== '' && is_readable($file) ? file_get_contents($file) : false;
        }

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('No complaints key: set HR_COMPLAINTS_KEY or HR_COMPLAINTS_KEY_FILE.');
        }

        $key = trim($key);
        $raw = $this->rawKey($key);
        $previous = config('app.previous_keys');

        // Compare the decoded BYTES (an unpadded or re-spaced "base64:" alias is the same key), against APP_KEY and
        // every APP_PREVIOUS_KEYS entry (Laravel's Crypt tries them too).
        foreach ([config('app.key'), ...(is_array($previous) ? $previous : [])] as $appKey) {
            if (is_string($appKey) && $appKey !== '' && hash_equals($this->rawKey(trim($appKey), strict: false), $raw)) {
                throw new RuntimeException('HR_COMPLAINTS_KEY must differ from APP_KEY and APP_PREVIOUS_KEYS.');
            }
        }

        return $key;
    }

    private function rawKey(string $key, bool $strict = true): string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), $strict);

            if ($decoded === false) {
                throw new RuntimeException('HR_COMPLAINTS_KEY is not valid base64.');
            }

            return $decoded;
        }

        return $key;
    }
}
