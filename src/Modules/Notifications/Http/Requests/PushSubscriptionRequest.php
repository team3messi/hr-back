<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** The browser's PushSubscription.toJSON(): endpoint + keys.p256dh + keys.auth (keys not needed to unsubscribe). */
final class PushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $subscribing = $this->isMethod('post');

        return [
            /** The push service URL (https, a public host: G-30). */
            'endpoint' => ['required', 'string', 'url:https', 'max:2048', ...($subscribing ? [$this->publicHost(...)] : [])],
            'keys' => [$subscribing ? 'required' : 'prohibited', 'array:p256dh,auth'],
            'keys.p256dh' => [$subscribing ? 'required' : 'prohibited', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => [$subscribing ? 'required' : 'prohibited', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+=*$/'],
        ];
    }

    /**
     * G-30: the server later POSTs to the endpoint, so it must be a browser push service on the allowlist
     * (hr.push.allowed_endpoint_hosts), and, kept as a second check, a public host: no IP literal, no localhost, no
     * single-label (intranet) name or numeric top-level label, no internal suffix, and no explicit port other than 443.
     */
    private function publicHost(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;
        $host = is_array($parts) ? strtolower(rtrim(trim($parts['host'] ?? '', '[]'), '.')) : '';
        $port = is_array($parts) ? ($parts['port'] ?? 443) : 443;

        $internal = $host === ''
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || ! str_contains($host, '.')
            || preg_match('/\.(\d+|0x[0-9a-f]*)$/', $host) === 1 // short IPv4 forms (127.1, 10.0x1): a real TLD is never numeric
            || preg_match('/(^|\.)(localhost|local|internal|localdomain|lan|intranet|home\.arpa)$/', $host) === 1
            || $port !== 443
            || ! self::allowedHost($host); // a public name can still resolve to an internal address (127.0.0.1.nip.io)

        if ($internal) {
            $fail(__('notifications.push_endpoint_internal'));
        }
    }

    /** G-30: the host is on hr.push.allowed_endpoint_hosts (exact, or "*.suffix" for its subdomains only). */
    private static function allowedHost(string $host): bool
    {
        $allowed = config('hr.push.allowed_endpoint_hosts');

        foreach (is_array($allowed) ? $allowed : [] as $entry) {
            $entry = is_string($entry) ? strtolower(trim($entry)) : '';

            if ($entry !== '' && (str_starts_with($entry, '*.') ? str_ends_with($host, substr($entry, 1)) : $host === $entry)) {
                return true;
            }
        }

        return false;
    }

    public function endpoint(): string
    {
        return $this->string('endpoint')->toString();
    }

    public function key(string $name): string
    {
        return $this->string('keys.'.$name)->toString();
    }
}
