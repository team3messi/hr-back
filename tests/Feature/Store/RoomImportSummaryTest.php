<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Store\Models\StoreItem;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

/*
| The import `summary` is always a JSON object keyed by sheet (`{}` while empty). The rooms template keys it by the
| 1-based sheet index, which PHP turns into integer keys, so it must never come out as a JSON array.
*/

/** @param  list<string>  $rooms  one sheet per room text */
function w3RoomsXlsx(array $rooms): string
{
    $path = sys_get_temp_dir().'/w3-ri-'.bin2hex(random_bytes(6)).'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);

    foreach ($rooms as $i => $room) {
        if ($i > 0) {
            $writer->addNewSheetAndMakeItCurrent();
        }
        $writer->addRow(Row::fromValues(['استمارة جرد محتويات الغرفة']));
        $writer->addRow(Row::fromValues(['اسم الغرفة / او القسم :', $room]));
        $writer->addRow(Row::fromValues(['تاريخ الجرد:', '2026-11-20']));
        $writer->addRow(Row::fromValues(['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة', 'الرقم التسلسلي', 'ملاحظات']));
        $writer->addRow(Row::fromValues([1, 'مكيف هواء', 1, 'جديد', '', '']));
        $writer->addRow(Row::fromValues(['اسم مسؤول الغرفة :', '']));
    }
    $writer->close();

    return $path;
}

beforeEach(function () {
    Storage::fake('local');
    $this->w = rmWorld();
    rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1']);
    StoreItem::factory()->returnable()->create(['name_ar' => 'مكيف هواء']);
});

it('sends the rooms-import summary as an object keyed by the 1-based sheet index', function (array $rooms) {
    rmAs($this->w->hr);
    $file = new UploadedFile(w3RoomsXlsx($rooms), 'rooms.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $created = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/store/imports', ['file' => $file, 'template' => 'rooms'])->assertStatus(202);

    foreach ([$created, $this->getJson('/api/v1/store/imports/'.$created->json('data.id'))->assertOk()] as $response) {
        $summary = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR)->data->summary;

        expect($summary)->toBeObject()
            ->and(array_map(strval(...), array_keys(get_object_vars($summary))))->toBe(array_map(fn (int $n): string => (string) $n, range(1, count($rooms))));
    }
})->with([
    'one sheet' => [['غرفة البرمجة 1']],
    'two sheets' => [['غرفة البرمجة 1', 'غرفة البرمجة 1']],
]);
