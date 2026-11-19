<?php

declare(strict_types=1);

namespace Tests\Feature\Workflow\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Enums\RequestType;

/**
 * TEST-ONLY Approvable stored in the administrative_needs table (the real Approvables arrive in wave B).
 * Records every hook call so tests can check them.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $status
 */
final class TestRequest extends Model implements Approvable
{
    use HasUuids;

    /** @var list<array{hook: string, instance_id: string}> */
    public static array $hooks = [];

    public static RequestType $type = RequestType::AdministrativeNeed;

    protected $table = 'administrative_needs';

    protected $guarded = [];

    public static function for(Employee $employee): self
    {
        return self::query()->create([
            'employee_id' => $employee->id,
            'title' => 'Test request',
            'description' => 'Created by a workflow test',
            'status' => 'pending',
        ]);
    }

    public function requesterEmployee(): Employee
    {
        return Employee::query()->findOrFail($this->employee_id);
    }

    public function requestType(): RequestType
    {
        return self::$type;
    }

    public function onFinalApproval(object $instance): void
    {
        $this->hook('approved', $instance);
    }

    public function onRejected(object $instance): void
    {
        $this->hook('rejected', $instance);
    }

    public function onCancelled(object $instance): void
    {
        $this->hook('cancelled', $instance);
    }

    private function hook(string $status, object $instance): void
    {
        $this->forceFill(['status' => $status])->save();
        self::$hooks[] = ['hook' => $status, 'instance_id' => $instance->id ?? ''];
    }
}
