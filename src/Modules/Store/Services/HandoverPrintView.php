<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\Handover;
use Modules\Store\Models\HandoverLine;

/**
 * K2: the printable handover record (محضر استلام) as a self-contained Arabic RTL HTML page, every value escaped.
 * A printable document, not a UI (PDF comes in Phase 7).
 */
final class HandoverPrintView
{
    public function render(Handover $handover): string
    {
        $handover->loadMissing(['lines.item', 'lines.unit', 'recipientEmployee', 'recipientDepartment', 'receivedBy', 'handedOverBy']);

        $recipient = $handover->recipient_type === RecipientType::Employee
            ? $handover->recipientEmployee?->full_name_ar
            : $handover->recipientDepartment?->name_ar;

        $rows = '';

        foreach ($handover->lines as $i => $line) {
            $rows .= $this->row($i + 1, $line);
        }

        $ack = $handover->acknowledged_at === null
            ? 'لم يُؤكَّد الاستلام بعد'
            : 'أُكِّد الاستلام في '.$this->e($handover->acknowledged_at->format('Y-m-d H:i'));

        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>محضر استلام '.$this->e($handover->number).'</title>'
            .'<style>body{font-family:Arial,sans-serif;margin:32px;color:#111}h1{font-size:22px;margin:0 0 4px}'
            .'table{width:100%;border-collapse:collapse;margin:16px 0}th,td{border:1px solid #444;padding:6px 8px;text-align:right}'
            .'th{background:#eee}.meta td{border:none;padding:2px 0}.sign{display:flex;justify-content:space-between;margin-top:48px}'
            .'@media print{body{margin:12mm}}</style></head><body>'
            .'<h1>محضر استلام</h1><div>رقم المحضر: <strong>'.$this->e($handover->number).'</strong></div>'
            .($handover->itemRequest?->number === null ? '' : '<div>رقم الطلب: <strong>'.$this->e($handover->itemRequest->number).'</strong></div>') // G-36
            .'<table class="meta">'
            .'<tr><td>التاريخ: '.$this->e($handover->handed_over_at->format('Y-m-d H:i')).'</td></tr>'
            .'<tr><td>الجهة المستلمة: '.$this->e($recipient ?? '').'</td></tr>'
            .'<tr><td>المستلم: '.$this->e($handover->receivedBy->full_name_ar).' ('.$this->e($handover->receivedBy->employee_number).')</td></tr>'
            .($handover->reason !== null ? '<tr><td>السبب: '.$this->e($handover->reason).'</td></tr>' : '')
            .($handover->notes !== null ? '<tr><td>ملاحظات: '.$this->e($handover->notes).'</td></tr>' : '')
            .'</table>'
            .'<table><thead><tr><th>#</th><th>المادة</th><th>الرقم التسلسلي</th><th>الكمية</th><th>الوحدة</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<div>'.$ack.'</div>'
            .'<div class="sign"><div>توقيع أمين المخزن: ____________</div><div>توقيع المستلم: ____________</div></div>'
            .'</body></html>';
    }

    private function row(int $n, HandoverLine $line): string
    {
        return '<tr><td>'.$n.'</td><td>'.$this->e($line->item->name_ar).'</td><td>'.$this->e($line->unit === null ? '—' : $line->unit->serial_number).'</td>'
            .'<td>'.$this->e(Decimal::display($line->quantity)).'</td><td>'.$this->e(__('store.units.'.$line->item->unit->value, [], 'ar')).'</td></tr>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
