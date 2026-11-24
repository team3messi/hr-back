<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Collator;
use Modules\Identity\Enums\Permission as PermissionCode;
use Modules\Shared\Labels\LabelCatalog;
use Spatie\Permission\Models\Permission;

/**
 * The permissions catalog grouped by module (owner item #13): the module is the part of the name before the first
 * dot; names come from the labels dictionary (V32) in the request language; modules sorted by their name, permissions
 * by theirs. The list is small and fixed, so it is not paginated. `sensitive` = Permission::isSensitive() (V8).
 */
final readonly class ListPermissions
{
    public function __construct(private LabelCatalog $labels) {}

    /**
     * @return list<array{module: string, module_label: string, permissions: list<array{id: int, name: string, label: string, sensitive: bool}>}>
     */
    public function handle(string $locale): array
    {
        $collator = class_exists(Collator::class) ? new Collator($locale) : null;
        $compare = fn (string $a, string $b): int => $collator?->compare($a, $b) ?: strcmp($a, $b);
        $modules = [];

        foreach (Permission::query()->orderBy('name')->get() as $permission) {
            $name = (string) $permission->name;
            $module = explode('.', $name)[0];
            $modules[$module] ??= ['module' => $module, 'module_label' => $this->labels->phrase('modules', $module, $locale), 'permissions' => []];
            $modules[$module]['permissions'][] = [
                'id' => (int) $permission->id,
                'name' => $name,
                'label' => $this->labels->phrase('permissions', $name, $locale),
                'sensitive' => PermissionCode::tryFrom($name)?->isSensitive() ?? false,
            ];
        }

        foreach ($modules as &$group) {
            usort($group['permissions'], fn (array $a, array $b): int => $compare($a['label'], $b['label']));
        }
        unset($group);

        $modules = array_values($modules);
        usort($modules, fn (array $a, array $b): int => $compare($a['module_label'], $b['module_label']));

        return $modules;
    }
}
