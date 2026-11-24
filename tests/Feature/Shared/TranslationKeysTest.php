<?php

declare(strict_types=1);

/*
 * V28: English is the API default, Arabic with Accept-Language: ar. Every translation key (nested, incl. the
 * validation attributes and custom messages) exists in BOTH languages with the same placeholders; English texts hold
 * no Arabic and no Arabic text is empty.
 */

/** @return array<string, string> dot keys => text */
function tkFlatten(array $values, string $prefix = ''): array
{
    $flat = [];

    foreach ($values as $key => $value) {
        $dotted = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
        $flat += is_array($value) ? tkFlatten($value, $dotted) : [$dotted => (string) $value];
    }

    return $flat;
}

/** @return list<string> the :placeholders of a text, sorted */
function tkPlaceholders(string $text): array
{
    preg_match_all('/:([A-Za-z_]+)/', $text, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names);

    return $names;
}

/** @return array<string, array{ar: array<string, string>, en: array<string, string>}> file => both languages */
function tkCatalog(): array
{
    $root = dirname(__DIR__, 3).'/lang';
    $files = array_unique([...array_map(basename(...), glob("{$root}/ar/*.php") ?: []), ...array_map(basename(...), glob("{$root}/en/*.php") ?: [])]);
    sort($files);
    $catalog = [];

    foreach ($files as $file) {
        $catalog[$file] = [
            'ar' => is_file("{$root}/ar/{$file}") ? tkFlatten(require "{$root}/ar/{$file}") : [],
            'en' => is_file("{$root}/en/{$file}") ? tkFlatten(require "{$root}/en/{$file}") : [],
        ];
    }

    return $catalog;
}

it('has every translation key in both Arabic and English', function () {
    $fail = [];

    foreach (tkCatalog() as $file => $languages) {
        foreach (array_keys(array_diff_key($languages['ar'], $languages['en'])) as $key) {
            $fail[] = "{$file}: {$key} is missing in English";
        }
        foreach (array_keys(array_diff_key($languages['en'], $languages['ar'])) as $key) {
            $fail[] = "{$file}: {$key} is missing in Arabic";
        }
    }

    expect($fail)->toBe([], implode("\n", $fail));
});

it('uses the same placeholders in both languages', function () {
    $fail = [];

    foreach (tkCatalog() as $file => $languages) {
        foreach (array_intersect_key($languages['ar'], $languages['en']) as $key => $arabic) {
            $ar = tkPlaceholders($arabic);
            $en = tkPlaceholders($languages['en'][$key]);

            if ($ar !== $en) {
                $fail[] = "{$file}: {$key} ar [".implode(', ', $ar).'] en ['.implode(', ', $en).']';
            }
        }
    }

    expect($fail)->toBe([], implode("\n", $fail));
});

it('keeps Arabic out of the English texts and leaves no text empty', function () {
    $fail = [];

    foreach (tkCatalog() as $file => $languages) {
        foreach ($languages['en'] as $key => $text) {
            if (preg_match('/\p{Arabic}/u', $text) === 1) {
                $fail[] = "{$file}: {$key} has Arabic in English";
            }
            if (trim($text) === '') {
                $fail[] = "{$file}: {$key} is empty in English";
            }
        }
        foreach ($languages['ar'] as $key => $text) {
            if (trim($text) === '') {
                $fail[] = "{$file}: {$key} is empty in Arabic";
            }
        }
    }

    expect($fail)->toBe([], implode("\n", $fail));
});
