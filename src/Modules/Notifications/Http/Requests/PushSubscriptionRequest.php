<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Requests;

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
            /** The push service URL (https). */
            'endpoint' => ['required', 'string', 'url:https', 'max:2048'],
            'keys' => [$subscribing ? 'required' : 'prohibited', 'array:p256dh,auth'],
            'keys.p256dh' => [$subscribing ? 'required' : 'prohibited', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => [$subscribing ? 'required' : 'prohibited', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+=*$/'],
        ];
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
