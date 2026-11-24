<?php

declare(strict_types=1);

/*
 * Owner item #13: GET permissions grouped by module (the part before the first dot), names from the labels dictionary
 * in the request language, modules and permissions sorted by name, a `sensitive` flag (V8), no pagination. Access is
 * unchanged (roles.manage or the active CEO; RolesTest and the security specs cover the refusals).
 */

use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    $this->w = CoreWorld::build();
});

it('groups every permission by module, once, with its label and sensitive flag, unpaginated', function () {
    Sanctum::actingAs($this->w->sysadmin);
    $r = $this->getJson('/api/v1/permissions', ['Accept-Language' => 'en'])->assertOk();

    expect($r->json('meta'))->toBeNull()->and($r->json('links'))->toBeNull();
    $groups = $r->json('data');
    $names = [];

    foreach ($groups as $group) {
        expect(array_keys($group))->toBe(['module', 'module_label', 'permissions'])
            ->and($group['module_label'])->toBe(__('labels.modules.'.$group['module'], [], 'en'));

        foreach ($group['permissions'] as $row) {
            expect(array_keys($row))->toBe(['id', 'name', 'label', 'sensitive'])
                ->and(explode('.', $row['name'])[0])->toBe($group['module'])
                ->and($row['label'])->toBe(__('labels.permissions.'.$row['name'], [], 'en'))
                ->and($row['sensitive'])->toBe(Permission::from($row['name'])->isSensitive());
            $names[] = $row['name'];
        }
    }

    expect($names)->toEqualCanonicalizing(array_column(Permission::cases(), 'value'))
        ->and(count($names))->toBe(count(array_unique($names)));
    $flags = collect($groups)->flatMap(fn (array $g): array => $g['permissions'])->pluck('sensitive', 'name');
    expect($flags['roles.manage'])->toBe(Permission::RolesManage->isSensitive())
        ->and($flags->filter()->count())->toBeGreaterThan(0)
        ->and($flags->reject(fn (bool $s): bool => $s)->count())->toBeGreaterThan(0);
});

it('sorts modules and permissions by their name in the request language, and answers in Arabic', function () {
    Sanctum::actingAs($this->w->sysadmin);

    foreach (['ar', 'en'] as $locale) {
        $groups = $this->getJson('/api/v1/permissions', ['Accept-Language' => $locale])->assertOk()->json('data');
        $collator = new Collator($locale);
        $moduleLabels = array_column($groups, 'module_label');
        $sorted = $moduleLabels;
        usort($sorted, fn (string $a, string $b): int => $collator->compare($a, $b));
        expect($moduleLabels)->toBe($sorted);

        foreach ($groups as $group) {
            $labels = array_column($group['permissions'], 'label');
            $sortedLabels = $labels;
            usort($sortedLabels, fn (string $a, string $b): int => $collator->compare($a, $b));
            expect($labels)->toBe($sortedLabels);
        }
    }

    $ar = collect($this->getJson('/api/v1/permissions', ['Accept-Language' => 'ar'])->json('data'));
    expect($ar->firstWhere('module', 'audit')['module_label'])->toBe('سجل التدقيق')
        ->and($ar->firstWhere('module', 'audit')['permissions'][0]['label'])->toBe('عرض سجل التدقيق')
        ->and(preg_match('/\p{Arabic}/u', (string) json_encode($ar->pluck('module_label')->all(), JSON_UNESCAPED_UNICODE)))->toBe(1);
});
