<?php

declare(strict_types=1);

namespace Modules\Notifications;

/**
 * A notification's content, independent of channel and language. Texts are lang keys, translated when the
 * notification is sent, in each RECIPIENT's language (E7).
 *
 *  - $params: plain values for the translation placeholders (names, numbers, dates).
 *  - $translatedParams: placeholders whose value is itself a lang key (e.g. a status label), translated in
 *    the recipient's language too.
 *  - $localizedParams: placeholders with a value per language (e.g. a name or a step label): ['ar' => ..., 'en' => ...];
 *    the recipient's language is used, falling back to Arabic when it is missing.
 *  - $subjectType / $subjectId: what the notification is about (a stable API name such as "fault_report").
 *  - $urlPath: the hr-front path to open (e.g. "/fault-reports/{id}"), also used for the email button.
 */
final readonly class NotificationMessage
{
    /**
     * @param  array<string, string|int|float>  $params
     * @param  array<string, string>  $translatedParams
     * @param  array<string, array{ar: string, en: string|null}>  $localizedParams
     */
    public function __construct(
        public string $kind,
        public string $titleKey,
        public string $bodyKey,
        public array $params = [],
        public array $translatedParams = [],
        public array $localizedParams = [],
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?string $urlPath = null,
    ) {}

    /** @return array<string, string|int|float> all placeholder values, translated in the current locale */
    public function resolvedParams(): array
    {
        $params = $this->params;

        foreach ($this->translatedParams as $name => $key) {
            $params[$name] = $this->translate($key);
        }

        $english = app()->getLocale() === 'en';

        foreach ($this->localizedParams as $name => $values) {
            $params[$name] = $english && $values['en'] !== null && $values['en'] !== '' ? $values['en'] : $values['ar'];
        }

        return $params;
    }

    public function title(): string
    {
        return $this->translate($this->titleKey, $this->resolvedParams());
    }

    public function body(): string
    {
        return $this->translate($this->bodyKey, $this->resolvedParams());
    }

    /**
     * What the in-app notification stores (the `data` column).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title(),
            'body' => $this->body(),
            'title_key' => $this->titleKey,
            'body_key' => $this->bodyKey,
            'params' => $this->resolvedParams(),
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'url_path' => $this->urlPath,
        ];
    }

    /** @param  array<string, string|int|float>  $replace */
    private function translate(string $key, array $replace = []): string
    {
        $text = __($key, $replace);

        return is_string($text) ? $text : $key;
    }
}
