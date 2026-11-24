<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision V32, docs/DECISIONS.md; with V28; security review, 2026-11-24). Specs first.
 * DECIDED (V32): screens never show a code. Every code the API returns (statuses, kinds, levels, roles, conditions,
 * units, types, request types) has a clear Arabic phrase (English with Accept-Language: en, V28), served by ONE labels
 * dictionary, GET labels (per request language, cached). Permission and module names come from the same dictionary
 * (the permissions catalog reads its names from it). A code without a phrase fails a test.
 * Pins:
 *  (1) GET labels needs a signed-in account (401 otherwise); every signed-in viewer gets 200 and the SAME body
 *      (an employee without permissions, a manager, HR, the CEO, the Deputy, a system admin without an employee record);
 *  (2) it returns labels only: every leaf is a non-empty string phrase; no number, boolean, null, id (UUID), email,
 *      employee number or user name; no pagination or count keys;
 *  (3) every enum value reachable from a RESPONSE in docs/openapi.json, every Role and every Permission code, and
 *      every module (the permission prefix before the first dot) has a phrase in both languages;
 *  (4) phrases: the Arabic one contains Arabic letters; the English one contains no Arabic letter; neither is the raw
 *      code, a snake_case / dotted code-like string, or a translation key; en and ar have the same codes;
 *  (5) the cache never crosses languages: en, ar, en again each answer in their own language; a hostile or unknown
 *      Accept-Language answers English (V28);
 *  (6) GET permissions (roles.manage) takes each permission's label from the dictionary, in both languages.
 * CONTRACT ASSUMPTIONS (V32 fixes no shape): the dictionary may be nested maps whose LAST key (or dotted key path)
 * is the code and whose value is the phrase (e.g. {data: {complaint_status: {open: "…"}}}), or lists of objects with
 * a code key (code|value|key) and a phrase key (label|phrase|name|text). Codes are matched across groups (a code
 * needs a phrase in at least one group). "Module" = the permission prefix (employees, contracts, …).
 * Fails today: GET labels does not exist (404). L-V32a (tagged): GET permissions shows the raw translation key
 * (identity.permissions.<code>) for 33 of the 58 permissions, in both languages.
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = CoreWorld::build();
});

function v32Get(?User $u, string $lang, string $uri = '/api/v1/labels'): TestResponse
{
    app('auth')->forgetGuards();
    if ($u !== null) {
        Sanctum::actingAs($u->fresh());
    }

    return test()->getJson($uri, ['Accept-Language' => $lang]);
}

/**
 * code => list of phrases, from the dictionary body (see the contract assumptions in the header).
 *
 * @return array<string, list<string>>
 */
function v32Pairs(mixed $node, array $path = []): array
{
    $pairs = [];
    if (! is_array($node)) {
        return $pairs;
    }
    $codeKey = null;
    $phraseKey = null;
    foreach (['code', 'value', 'key'] as $k) {
        if (isset($node[$k]) && is_string($node[$k])) {
            $codeKey = $k;
            break;
        }
    }
    foreach (['label', 'phrase', 'name', 'text'] as $k) {
        if (isset($node[$k]) && is_string($node[$k])) {
            $phraseKey = $k;
            break;
        }
    }
    if ($codeKey !== null && $phraseKey !== null) {
        $pairs[$node[$codeKey]][] = $node[$phraseKey];
    }
    foreach ($node as $key => $value) {
        $here = is_int($key) ? $path : [...$path, (string) $key];
        if (is_string($value) && ! is_int($key)) {
            // Every suffix of the key path is a candidate code (nested permissions: employees → view_all).
            for ($i = count($here) - 1; $i >= 0; $i--) {
                $pairs[implode('.', array_slice($here, $i))][] = $value;
            }
        } elseif (is_array($value)) {
            foreach (v32Pairs($value, $here) as $code => $phrases) {
                $pairs[$code] = [...($pairs[$code] ?? []), ...$phrases];
            }
        }
    }

    return $pairs;
}

/** @return array<string, list<string>> every leaf of the body: dotted path => value (any type) */
function v32Leaves(mixed $node, string $path = ''): array
{
    if (! is_array($node)) {
        return [$path => $node];
    }
    if ($node === []) {
        return [$path => []];
    }
    $out = [];
    foreach ($node as $k => $v) {
        $out += v32Leaves($v, $path === '' ? (string) $k : $path.'.'.$k);
    }

    return $out;
}

/** @return array<string, string> enum value => where it was seen, for every string enum reachable from a response */
function v32ResponseEnums(): array
{
    $doc = json_decode((string) file_get_contents(base_path('docs/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
    $values = [];
    $seen = [];
    $walk = function (mixed $node, string $where) use (&$walk, &$values, &$seen, $doc): void {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (isset($seen[$ref])) {
                return;
            }
            $seen[$ref] = true;
            $parts = explode('/', substr($ref, 2));
            $target = $doc;
            foreach ($parts as $p) {
                $target = $target[$p] ?? null;
            }
            $walk($target, end($parts));

            return;
        }
        if (isset($node['enum']) && is_array($node['enum'])) {
            foreach ($node['enum'] as $v) {
                if (is_string($v)) {
                    $values[$v] ??= $where;
                }
            }
        }
        foreach ($node as $k => $v) {
            if ($k !== 'headers') {
                $walk($v, $where);
            }
        }
    };
    foreach ($doc['paths'] as $uri => $ops) {
        foreach ($ops as $method => $op) {
            if (is_array($op) && isset($op['responses'])) {
                $walk($op['responses'], strtoupper((string) $method).' '.$uri);
            }
        }
    }

    return $values;
}

/** @return array<string, string> every code V32 requires a phrase for => its source */
function v32RequiredCodes(): array
{
    $codes = v32ResponseEnums();
    foreach (Role::cases() as $role) {
        $codes[$role->value] ??= 'Role enum';
    }
    foreach (Permission::cases() as $permission) {
        $codes[$permission->value] ??= 'Permission enum';
        $codes[explode('.', $permission->value)[0]] ??= 'module (permission prefix)';
    }
    ksort($codes);

    return $codes;
}

function v32HasArabic(string $s): bool
{
    return preg_match('/\p{Arabic}/u', $s) === 1;
}

function v32LooksLikeCode(string $phrase, string $code): bool
{
    $t = trim($phrase);

    return $t === '' || $t === $code || preg_match('/^[a-z0-9]+([._:-][a-z0-9]+)+$/', $t) === 1;
}

describe('V32 (1)/(2): access and payload', function () {
    it('answers 401 without a signed-in account, in both languages', function () {
        foreach (['en', 'ar'] as $lang) {
            expect(v32Get(null, $lang)->status())->toBe(401, "V32 ({$lang}): GET labels without an account is not 401");
        }
    });

    it('answers 200 with the same body to every signed-in viewer', function () {
        foreach (['en', 'ar'] as $lang) {
            $bodies = [];
            foreach (['employee' => $this->w->employee, 'hr' => $this->w->hr, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy, 'system admin' => $this->w->sysadmin, 'manager' => $this->w->itManager] as $label => $u) {
                $r = v32Get($u, $lang);
                expect($r->status())->toBe(200, "V32 ({$lang}): {$label} got ".$r->status());
                $bodies[$label] = $r->json();
            }
            $first = reset($bodies);
            foreach ($bodies as $label => $body) {
                expect($body)->toBe($first, "V32 ({$lang}): {$label} gets a different dictionary");
            }
        }
    });

    it('returns phrases only: no ids, counts, flags, user data or pagination', function () {
        $people = [];
        foreach (['employee', 'colleague', 'hr', 'hrStaff', 'admin', 'deputy', 'opsWorker', 'ceo', 'gmManager', 'itManager', 'sysadmin'] as $k) {
            $u = $this->w->{$k};
            $people[] = $u->name;
            if ($u->email) {
                $people[] = $u->email;
            }
            if ($u->employee?->employee_number) {
                $people[] = (string) $u->employee->employee_number;
            }
        }
        foreach (['en', 'ar'] as $lang) {
            $r = v32Get($this->w->hr, $lang);
            expect($r->status())->toBe(200, "V32 ({$lang}): setup: GET labels answered ".$r->status());
            $leaves = v32Leaves($r->json());
            $bad = [];
            foreach ($leaves as $path => $value) {
                if (! is_string($value) || trim($value) === '') {
                    $bad[] = "{$path}: not a phrase (".json_encode($value).')';
                } elseif (preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $value) || preg_match('/\S+@\S+\.\S+/', $value)) {
                    $bad[] = "{$path}: an id or email ({$value})";
                }
                if (preg_match('/(^|\.)(meta|links|total|per_page|current_page|last_page|id|employee_id)(\.|$)/', (string) $path)) {
                    $bad[] = "{$path}: a data key";
                }
            }
            $body = (string) $r->getContent();
            foreach ($people as $p) {
                if ($p !== '' && mb_strlen($p) > 3 && str_contains($body, $p)) {
                    $bad[] = "user data in the body: {$p}";
                }
            }
            expect($bad)->toBe([], "V32 ({$lang}): the dictionary carries more than labels:\n".implode("\n", array_slice($bad, 0, 30)));
        }
    });
});

describe('V32 (3)/(4): every code has a clear phrase in both languages', function () {
    it('has a phrase for every response enum value, role, permission and module', function () {
        $required = v32RequiredCodes();
        expect(count($required))->toBeGreaterThan(250, 'setup: too few codes collected from openapi and the enums');
        foreach (['en', 'ar'] as $lang) {
            $r = v32Get($this->w->employee, $lang);
            expect($r->status())->toBe(200, "V32 ({$lang}): GET labels answered ".$r->status());
            $pairs = v32Pairs($r->json());
            $missing = [];
            foreach ($required as $code => $source) {
                if (($pairs[$code] ?? []) === []) {
                    $missing[] = "{$code} ({$source})";
                }
            }
            expect($missing)->toBe([], "V32 ({$lang}): ".count($missing).' codes without a phrase:'."\n".implode("\n", array_slice($missing, 0, 60)));
        }
    });

    it('never uses a raw code, a code-like string or the wrong script as a phrase', function () {
        $required = v32RequiredCodes();
        $codes = [];
        foreach (['en', 'ar'] as $lang) {
            $r = v32Get($this->w->employee, $lang);
            expect($r->status())->toBe(200, "V32 ({$lang}): GET labels answered ".$r->status());
            $pairs = v32Pairs($r->json());
            $codes[$lang] = array_keys(v32Leaves($r->json()));
            $bad = [];
            foreach ($required as $code => $source) {
                foreach ($pairs[$code] ?? [] as $phrase) {
                    if (v32LooksLikeCode($phrase, $code)) {
                        $bad[] = "{$code}: raw or code-like phrase '{$phrase}'";
                    } elseif ($lang === 'en' && v32HasArabic($phrase)) {
                        $bad[] = "{$code}: Arabic text in English '{$phrase}'";
                    } elseif ($lang === 'en' && preg_match('/\p{Latin}/u', $phrase) !== 1) {
                        $bad[] = "{$code}: English phrase without a Latin letter '{$phrase}'";
                    } elseif ($lang === 'ar' && ! v32HasArabic($phrase)) {
                        $bad[] = "{$code}: Arabic phrase without Arabic text '{$phrase}'";
                    }
                }
            }
            // Also any other phrase in the body (not only required codes).
            foreach (v32Leaves($r->json()) as $path => $value) {
                if (is_string($value) && $lang === 'en' && v32HasArabic($value)) {
                    $bad[] = "{$path}: Arabic text in English '{$value}'";
                }
                if (is_string($value) && preg_match('/^[a-z_]+(\.[a-z_]+)+$/', $value)) {
                    $bad[] = "{$path}: a translation key or code '{$value}'";
                }
            }
            expect(array_values(array_unique($bad)))->toBe([], "V32 ({$lang}): bad phrases:\n".implode("\n", array_slice(array_unique($bad), 0, 60)));
        }
        expect($codes['ar'])->toBe($codes['en'], 'V32: en and ar do not carry the same codes');
    });
});

describe('V32 (5): language and cache', function () {
    it('never serves one language from the cache of another, and falls back to English on a hostile header', function () {
        $en = v32Get($this->w->employee, 'en');
        expect($en->status())->toBe(200, 'setup: GET labels answered '.$en->status());
        $ar = v32Get($this->w->hr, 'ar');
        $en2 = v32Get($this->w->ceo, 'en');
        $ar2 = v32Get($this->w->employee, 'ar');
        $arText = fn (TestResponse $r): bool => v32HasArabic((string) json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        expect($arText($en))->toBeFalse('V32: the English dictionary has Arabic text')
            ->and($arText($ar))->toBeTrue('V32: the Arabic dictionary has no Arabic text')
            ->and($en2->json())->toBe($en->json(), 'V32: English after Arabic differs (cache crossed languages)')
            ->and($ar2->json())->toBe($ar->json(), 'V32: Arabic after English differs (cache crossed languages)')
            ->and($ar->json())->not->toBe($en->json(), 'V32: en and ar answer the same dictionary');
        foreach (['fr', '../../storage/x', 'ar/../en', '*', 'xx-ar'] as $hostile) {
            $r = v32Get($this->w->employee, $hostile);
            expect($r->status())->toBe(200, "V32: Accept-Language '{$hostile}' answered ".$r->status())
                ->and($r->json())->toBe($en->json(), "V32: Accept-Language '{$hostile}' is not the English dictionary");
        }
    });
});

/**
 * Item #13 (owner, 2026-11-24): GET permissions is grouped, without pagination:
 * {data: [{module, module_label, permissions: [{id, name, label, sensitive}]}]}. Every permission row, flattened.
 *
 * @return list<array<string, mixed>>
 */
function v32CatalogRows(User $u, string $lang): array
{
    $r = v32Get($u, $lang, '/api/v1/permissions');
    expect($r->status())->toBe(200, "setup ({$lang}): GET permissions answered ".$r->status())
        ->and($r->json('meta.last_page'))->toBeNull("setup ({$lang}): GET permissions is still paginated");
    $rows = [];
    foreach ((array) $r->json('data') as $group) {
        foreach ((array) ($group['permissions'] ?? []) as $row) {
            $rows[] = [...$row, '_module' => $group['module'] ?? null, '_module_label' => $group['module_label'] ?? null];
        }
    }

    return $rows;
}

describe('V32 (6): the permissions catalog reads its names from the dictionary', function () {
    it('labels every permission in GET permissions with the dictionary phrase, in both languages', function () {
        foreach (['en', 'ar'] as $lang) {
            $dict = v32Get($this->w->sysadmin, $lang);
            expect($dict->status())->toBe(200, "V32 ({$lang}): GET labels answered ".$dict->status());
            $pairs = v32Pairs($dict->json());
            $rows = v32CatalogRows($this->w->sysadmin, $lang);
            expect(count($rows))->toBe(count(Permission::cases()), "setup ({$lang}): GET permissions does not list every permission");
            $bad = [];
            foreach ($rows as $row) {
                $phrases = $pairs[$row['name']] ?? [];
                if (! in_array($row['label'] ?? null, $phrases, true)) {
                    $bad[] = "{$row['name']}: catalog '".($row['label'] ?? 'null')."' vs dictionary ".json_encode($phrases, JSON_UNESCAPED_UNICODE);
                }
            }
            expect($bad)->toBe([], "V32 ({$lang}): the catalog does not take its names from the dictionary:\n".implode("\n", array_slice($bad, 0, 30)));
        }
    });

    it('L-V32a: GET permissions never shows a translation key or a raw code as a permission name', function () {
        $bad = [];
        foreach (['en', 'ar'] as $lang) {
            foreach (v32CatalogRows($this->w->sysadmin, $lang) as $row) {
                $label = (string) ($row['label'] ?? '');
                if (v32LooksLikeCode($label, $row['name']) || str_starts_with($label, 'identity.')) {
                    $bad[] = "{$lang} {$row['name']}: '{$label}'";
                } elseif ($lang === 'en' ? v32HasArabic($label) : ! v32HasArabic($label)) {
                    $bad[] = "{$lang} {$row['name']}: wrong script '{$label}'";
                }
            }
        }
        expect($bad)->toBe([], 'L-V32a: '.count($bad)." permission names are not phrases:\n".implode("\n", array_slice($bad, 0, 80)));
    });

    it('item #13: every permission appears exactly once, `sensitive` matches the code, and module_label is the dictionary phrase', function () {
        foreach (['en', 'ar'] as $lang) {
            $dict = v32Get($this->w->sysadmin, $lang);
            expect($dict->status())->toBe(200, "V32 ({$lang}): GET labels answered ".$dict->status());
            $modules = (array) $dict->json('data.modules');
            $rows = v32CatalogRows($this->w->sysadmin, $lang);
            $names = array_map(fn (array $row): string => (string) $row['name'], $rows);
            $expected = array_map(fn (Permission $p): string => $p->value, Permission::cases());
            sort($names);
            sort($expected);
            expect($names)->toBe($expected, "item #13 ({$lang}): the catalog does not list every permission exactly once");
            $bad = [];
            foreach ($rows as $row) {
                if (($row['sensitive'] ?? null) !== Permission::from($row['name'])->isSensitive()) {
                    $bad[] = "{$row['name']}: sensitive ".json_encode($row['sensitive'] ?? null).' vs '.json_encode(Permission::from($row['name'])->isSensitive());
                }
                $module = (string) $row['_module'];
                if (! isset($modules[$module]) || $row['_module_label'] !== $modules[$module]) {
                    $bad[] = "{$row['name']}: module {$module} label ".json_encode($row['_module_label'], JSON_UNESCAPED_UNICODE).' vs labels.modules '.json_encode($modules[$module] ?? null, JSON_UNESCAPED_UNICODE);
                }
            }
            expect(array_values(array_unique($bad)))->toBe([], "item #13 ({$lang}):\n".implode("\n", array_slice(array_unique($bad), 0, 40)));
        }
    });

    it('guard: GET permissions stays limited to roles.manage (or the active CEO)', function () {
        foreach (['employee' => $this->w->employee, 'hr' => $this->w->hr, 'deputy' => $this->w->deputy] as $label => $u) {
            expect(v32Get($u, 'en', '/api/v1/permissions')->status())->toBe(403, "V32 guard: {$label} can read the permissions catalog");
        }
        expect(v32Get($this->w->sysadmin, 'en', '/api/v1/permissions')->status())->toBe(200, 'V32 guard: the system admin lost the catalog');
    });
});
