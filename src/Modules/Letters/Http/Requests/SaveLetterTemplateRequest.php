<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Models\LetterTemplate;

/** Create (POST) or update (PATCH) a letter template: letters.templates.manage (hr). Plain text with {{placeholders}}. */
final class SaveLetterTemplateRequest extends FormRequest
{
    public const int MAX_BODY = 20_000;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::LetterTemplatesManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $required = $creating ? 'required' : 'sometimes';

        return [
            /** Fixed once created. */
            'kind' => $creating ? ['required', Rule::enum(LetterKind::class)] : ['prohibited'],
            'name_ar' => [$required, 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Plain text; {{placeholder}} names must belong to the kind (see LetterKind). */
            'body_ar' => [$required, 'string', 'max:'.self::MAX_BODY, $this->knownPlaceholders(...)],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_BODY, $this->knownPlaceholders(...)],
            /** Activating a template deactivates the other template of the same kind. Default true when creating. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @param  Closure(string): void  $fail */
    private function knownPlaceholders(string $attribute, mixed $value, Closure $fail): void
    {
        $kind = $this->templateKind();

        if (! is_string($value) || $kind === null) {
            return;
        }

        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $value, $matches);
        $unknown = array_values(array_diff(array_unique($matches[1]), $kind->placeholders()));

        if ($unknown !== []) {
            $fail(__('letters.unknown_placeholders', ['names' => implode(', ', $unknown), 'allowed' => implode(', ', $kind->placeholders())]));
        }
    }

    private function templateKind(): ?LetterKind
    {
        if ($this->isMethod('POST')) {
            // Called by a rule closure, before `kind` itself is known to be a string (an array answers 422, L-ARR1).
            $raw = $this->input('kind');

            return is_string($raw) ? LetterKind::tryFrom($raw) : null;
        }

        $template = $this->route('template');

        return $template instanceof LetterTemplate ? $template->kind : null;
    }

    /** @return array{kind?: LetterKind, name_ar?: string, name_en?: string|null, body_ar?: string, body_en?: string|null, is_active?: bool} */
    public function templateData(): array
    {
        $data = [];

        if ($this->isMethod('POST')) {
            $data['kind'] = $this->enum('kind', LetterKind::class) ?? LetterKind::ThankYou;
        }

        foreach (['name_ar', 'body_ar'] as $key) {
            if ($this->has($key)) {
                $data[$key] = $this->string($key)->toString();
            }
        }

        foreach (['name_en', 'body_en'] as $key) {
            if ($this->has($key)) {
                $data[$key] = $this->filled($key) ? $this->string($key)->toString() : null;
            }
        }

        if ($this->has('is_active')) {
            $data['is_active'] = $this->boolean('is_active');
        }

        return $data;
    }
}
