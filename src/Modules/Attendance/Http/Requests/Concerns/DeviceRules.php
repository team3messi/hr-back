<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests\Concerns;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Attendance\Services\DevicePush\IpAllowList;

/**
 * Shared rules for device registration: the IP allow-list (required) holds IPv4 / IPv6 addresses or narrow
 * CIDR ranges (IpAllowList).
 *
 * @mixin FormRequest
 */
trait DeviceRules
{
    /** @return array<string, list<mixed>> */
    protected function deviceRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            /**
             * Required: the addresses allowed to push (the office's static public IP), as IPs or CIDR ranges no wider
             * than IPv4 /24 or IPv6 /48 (e.g. 203.0.113.10, 203.0.113.0/24, 2001:db8:1::/48). 1–20 entries.
             */
            'allowed_ips' => [$required, 'array', 'min:1', 'max:20'],
            'allowed_ips.*' => ['required', 'string', 'distinct', 'max:64', $this->ipOrCidr(...)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @param  Closure(string): void  $fail */
    private function ipOrCidr(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = is_string($value) ? IpAllowList::problem($value) : 'invalid';

        if ($problem !== null) {
            $fail(__('attendance_devices.'.($problem === 'too_broad' ? 'ip_range_too_broad' : 'invalid_ip')));
        }
    }

    /** @return array{name?: string, location?: string|null, allowed_ips?: list<string>, is_active?: bool} */
    public function deviceData(): array
    {
        $data = [];

        if ($this->has('name')) {
            $data['name'] = $this->string('name')->toString();
        }

        if ($this->has('location')) {
            $data['location'] = $this->filled('location') ? $this->string('location')->toString() : null;
        }

        if ($this->has('allowed_ips')) {
            $data['allowed_ips'] = array_values(array_map(trim(...), array_filter($this->array('allowed_ips'), is_string(...))));
        }

        if ($this->has('is_active')) {
            $data['is_active'] = $this->boolean('is_active');
        }

        return $data;
    }
}
