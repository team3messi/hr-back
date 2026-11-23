<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\StoreItem;

/**
 * D8 (docs/STORE_IMPORT_PLAN.md §1): the store workbook in the company's own layout, so export → edit → re-import works.
 * The sheet names, headers and words are the import's (fixed Arabic, whatever the viewer's language). Only `store.import`
 * holders (storekeeper, HR) may export it; they see the whole store, so it is read from the store itself.
 *
 *  - "رصيد المواد", one row per item (name order): الداخلة = receipts + adjustments in; المسلّمة = handovers − returns
 *    (net); المتبقي = the current stock (write-offs and adjustments out show only there); تاريخ الإدخال = the first
 *    inbound movement's date.
 *  - "حركة التسليم", one row per handover line (oldest first), each carrying its record's رقم التسليم (HO-YYYY-NNNN),
 *    so a re-import skips it (D2). An employee's custody names the employee, their current department and number; a
 *    department's custody leaves the recipient empty. التوقيع stays empty (acknowledgment is electronic).
 */
final readonly class StoreWorkbookSource
{
    public const string ITEMS = 'رصيد المواد';

    public const string HANDOVERS = 'حركة التسليم';

    /** @var list<string> */
    public const array ITEM_HEADERS = ['ت', 'اسم المادة', 'الكمية الداخلة للمخزن', 'مجموع الكمية المسلّمة', 'العدد المتبقي', 'ملاحظات',
        'تاريخ الإدخال', 'الفئة', 'الوحدة', 'النوع', 'تتبع الأرقام التسلسلية', 'الحد الأدنى'];

    /** @var list<string> */
    public const array HANDOVER_HEADERS = ['ت', 'اسم المادة', 'الكمية المسلّمة', 'اسم المستلم', 'القسم', 'تاريخ التسليم', 'التوقيع', 'ملاحظات',
        'الرقم الوظيفي', 'رقم التسليم'];

    private const string YES = 'نعم';

    private const string NO = 'لا';

    public function mayExport(User $user): bool
    {
        return $user->can(Permission::StoreImport->value);
    }

    /**
     * Both sheets; null when one of them holds more than $max rows.
     *
     * @return array<string, array{headers: list<string>, rows: list<list<string|int|float|DateTimeImmutable|null>>}>|null
     */
    public function build(int $max): ?array
    {
        if (StoreItem::query()->count() > $max || HandoverLine::query()->count() > $max) {
            return null;
        }

        return [
            self::ITEMS => ['headers' => self::ITEM_HEADERS, 'rows' => $this->items()],
            self::HANDOVERS => ['headers' => self::HANDOVER_HEADERS, 'rows' => $this->handovers()],
        ];
    }

    /** @return list<list<string|int|float|DateTimeImmutable|null>> */
    private function items(): array
    {
        $totals = $this->movementTotals();
        $rows = [];
        $n = 0;

        foreach (StoreItem::query()->with('category')->orderBy('name_ar')->orderBy('id')->lazy(500) as $item) {
            $t = $totals[$item->id] ?? ['in' => 0.0, 'out' => 0.0, 'first' => null];
            $unit = __('store.units.'.$item->unit->value, [], 'ar');
            $rows[] = [
                ++$n,
                $item->name_ar,
                $t['in'],
                $t['out'],
                (float) $item->current_stock,
                $item->description,
                $t['first'],
                $item->category->name_ar,
                is_string($unit) ? $unit : $item->unit->value,
                $item->kind === StoreItemKind::Returnable ? 'مستردة' : 'مستهلكة',
                $item->track_serials ? self::YES : self::NO,
                (float) $item->min_stock,
            ];
        }

        return $rows;
    }

    /**
     * Per item: inbound (receipts + adjustments in), net handed over (handovers − returns), first inbound date.
     *
     * @return array<string, array{in: float, out: float, first: DateTimeImmutable|null}>
     */
    private function movementTotals(): array
    {
        $in = [StockMovementType::Receipt->value, StockMovementType::AdjustmentIn->value];
        $rows = DB::table('stock_movements')
            ->select('item_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN type IN (?, ?) THEN quantity ELSE 0 END), 0) AS in_qty', $in)
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN quantity WHEN type = ? THEN -quantity ELSE 0 END), 0) AS out_qty', [
                StockMovementType::Handover->value, StockMovementType::Return->value,
            ])
            ->selectRaw('MIN(CASE WHEN type IN (?, ?) THEN occurred_at END) AS first_in', $in)
            ->groupBy('item_id')
            ->get();
        $totals = [];
        $timezone = config()->string('app.timezone');

        foreach ($rows as $row) {
            /** @var object{item_id: string, in_qty: string|int|float, out_qty: string|int|float, first_in: string|null} $row */
            $totals[$row->item_id] = [
                'in' => (float) $row->in_qty,
                'out' => (float) $row->out_qty,
                'first' => $row->first_in === null ? null
                    : CarbonImmutable::parse($row->first_in)->setTimezone($timezone)->startOfDay()->toDateTimeImmutable(),
            ];
        }

        return $totals;
    }

    /** @return list<list<string|int|float|DateTimeImmutable|null>> */
    private function handovers(): array
    {
        $timezone = config()->string('app.timezone');
        $rows = [];
        $n = 0;

        $lines = HandoverLine::query()
            ->join('handovers', 'handovers.id', '=', 'handover_lines.handover_id')
            ->select('handover_lines.*')
            ->with(['item', 'handover.recipientEmployee.department', 'handover.recipientDepartment'])
            ->orderBy('handovers.handed_over_at')->orderBy('handovers.number')
            ->orderBy('handover_lines.created_at')->orderBy('handover_lines.id');

        foreach ($lines->lazy(500) as $line) {
            $handover = $line->handover;
            $employee = $handover->recipient_type === RecipientType::Employee ? $handover->recipientEmployee : null;
            $department = $employee instanceof Employee ? $employee->department : $handover->recipientDepartment;
            $rows[] = [
                ++$n,
                $line->item->name_ar,
                (float) $line->quantity,
                $employee?->full_name_ar,
                $department instanceof Department ? $department->name_ar : null,
                $handover->handed_over_at->toImmutable()->setTimezone($timezone)->startOfDay()->toDateTimeImmutable(),
                null,
                $handover->notes,
                $employee?->employee_number,
                $handover->number,
            ];
        }

        return $rows;
    }
}
