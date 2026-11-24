<?php

declare(strict_types=1);

/*
 * V32: no code ships without a phrase. Every string-backed enum in the modules' Enums folders is registered in the labels
 * catalog (or is a Role / Permission), and every code of every group (enums, literal lists, roles, permissions,
 * modules) has a phrase in Arabic and English (lang/{ar,en}/labels.php): Arabic text in Arabic, no Arabic in English,
 * never the code itself; both files carry exactly the same codes. GET labels serves it; GET permissions reads it.
 */

use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Shared\Labels\LabelCatalog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('registers every string-backed enum of the modules in the labels catalog', function () {
    $registered = [...array_values(LabelCatalog::ENUMS), Role::class, Permission::class];
    $missing = [];

    foreach (glob(base_path('src/Modules/*/Enums/*.php')) ?: [] as $file) {
        $source = (string) file_get_contents($file);

        if (preg_match('/^namespace (\S+);/m', $source, $ns) !== 1 || preg_match('/enum (\w+)\s*:\s*string/', $source, $enum) !== 1) {
            continue; // not a string-backed enum (e.g. the int-backed Grade, served with its own label)
        }

        $class = $ns[1].'\\'.$enum[1];

        if (! in_array($class, $registered, true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([], 'Register these enums in LabelCatalog::ENUMS (and give every code a phrase): '.implode(', ', $missing));
});

it('has a phrase for every code in both languages: right script, never the code', function () {
    $catalog = app(LabelCatalog::class);
    $bad = [];

    foreach (['ar', 'en'] as $locale) {
        foreach ($catalog->groups() as $group => $codes) {
            foreach ($codes as $code) {
                $key = "labels.{$group}.{$code}";
                $phrase = __($key, [], $locale);

                if (! is_string($phrase) || $phrase === $key || trim($phrase) === '' || $phrase === $code) {
                    $bad[] = "{$locale} {$group}.{$code}: no phrase";
                } elseif ($locale === 'ar' && preg_match('/\p{Arabic}/u', $phrase) !== 1) {
                    $bad[] = "ar {$group}.{$code}: not Arabic ('{$phrase}')";
                } elseif ($locale === 'en' && (preg_match('/\p{Arabic}/u', $phrase) === 1 || preg_match('/\p{Latin}/u', $phrase) !== 1)) {
                    $bad[] = "en {$group}.{$code}: not English ('{$phrase}')";
                } elseif (preg_match('/^[a-z0-9]+([._:-][a-z0-9]+)+$/', $phrase) === 1) {
                    $bad[] = "{$locale} {$group}.{$code}: looks like a code ('{$phrase}')";
                }
            }
        }
    }

    expect($bad)->toBe([], count($bad)." codes without a proper phrase:\n".implode("\n", array_slice($bad, 0, 60)));
});

it('keeps exactly the same codes in the Arabic and English files, and nothing the catalog does not serve', function () {
    $ar = array_keys(Arr::dot(require lang_path('ar/labels.php')));
    $en = array_keys(Arr::dot(require lang_path('en/labels.php')));
    sort($ar);
    sort($en);
    expect($ar)->toBe($en);

    $served = [];
    foreach (app(LabelCatalog::class)->groups() as $group => $codes) {
        foreach ($codes as $code) {
            $served[] = "{$group}.{$code}";
        }
    }
    sort($served);
    expect(array_values(array_diff($en, $served)))->toBe([], 'phrases for codes the catalog never serves (stale entries)');
});

it('serves the dictionary in the request language, and GET permissions uses its phrases', function () {
    $w = CoreWorld::build();

    foreach (['ar', 'en'] as $locale) {
        Sanctum::actingAs($w->employee);
        $labels = $this->getJson('/api/v1/labels', ['Accept-Language' => $locale])->assertOk()->json('data');
        expect($labels['leave_request_status']['pending'])->toBe(__('labels.leave_request_status.pending', [], $locale))
            ->and($labels['permissions']['employees.view_all'])->toBe(__('labels.permissions.employees.view_all', [], $locale))
            ->and($labels['audit_action']['export.requested'])->toBe(__('labels.audit_action.export.requested', [], $locale));

        Sanctum::actingAs($w->sysadmin);
        foreach ($this->getJson('/api/v1/permissions', ['Accept-Language' => $locale])->assertOk()->json('data') as $group) {
            expect($group['module_label'])->toBe($labels['modules'][$group['module']]);
            foreach ($group['permissions'] as $row) {
                expect($row['label'])->toBe($labels['permissions'][$row['name']]);
            }
        }
    }
});
