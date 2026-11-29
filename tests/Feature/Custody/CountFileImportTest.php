<?php

declare(strict_types=1);

/*
 * V49: filling an open inventory count from a free-form Excel / Word / PDF file (POST inventory-counts/{id}/import).
 * Real files are built here: an .xlsx with OpenSpout, a .docx by hand, a PDF with mPDF.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

function cfiTemp(string $ext): string
{
    return tempnam(sys_get_temp_dir(), 'cfi').'.'.$ext;
}

/** @param list<list<string|int>> $rows */
function cfiXlsx(array $rows): UploadedFile
{
    $path = cfiTemp('xlsx');
    $writer = new Writer;
    $writer->openToFile($path);

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    return new UploadedFile($path, 'جرد.xlsx', null, null, true);
}

/** @param list<list<string|int>> $rows */
function cfiDocx(array $rows): UploadedFile
{
    $esc = fn (string|int $v): string => htmlspecialchars((string) $v, ENT_XML1);
    $table = '';

    foreach ($rows as $row) {
        $table .= '<w:tr>'.implode('', array_map(fn ($c): string => '<w:tc><w:p><w:r><w:t>'.$esc($c).'</w:t></w:r></w:p></w:tc>', $row)).'</w:tr>';
    }

    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        .'<w:p><w:r><w:t>جرد الغرفة</w:t></w:r></w:p><w:tbl>'.$table.'</w:tbl></w:body></w:document>';
    $path = cfiTemp('docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();

    return new UploadedFile($path, 'جرد.docx', null, null, true);
}

/** @param list<list<string|int>> $rows */
function cfiPdf(array $rows): UploadedFile
{
    $html = '<table>'.implode('', array_map(fn (array $r): string => '<tr>'.implode('', array_map(fn ($c): string => '<td>'.htmlspecialchars((string) $c).'&nbsp;&nbsp;&nbsp;&nbsp;</td>', $r)).'</tr>', $rows)).'</table>';
    $mpdf = new Mpdf(['mode' => 'utf-8', 'tempDir' => sys_get_temp_dir()]);
    $mpdf->WriteHTML($html);
    $path = cfiTemp('pdf');
    file_put_contents($path, $mpdf->Output('', 'S'));

    return new UploadedFile($path, 'جرد.pdf', null, null, true);
}

function cfiUpload(User $user, string $countId, UploadedFile $file): TestResponse
{
    rmAs($user);

    return test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/inventory-counts/{$countId}/import", ['file' => $file]);
}

beforeEach(function () {
    Storage::fake('local');
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة الملفات']);
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي', 'name_en' => 'Chair']);
    $this->desk = StoreItem::factory()->returnable()->create(['name_ar' => 'مكتب', 'name_en' => 'Desk']);
    rmRegister($this->w->hr, $this->room, [
        ['item_id' => $this->chair->id, 'quantity' => 4, 'condition' => 'used'],
        ['item_id' => $this->desk->id, 'quantity' => 2, 'condition' => 'new'],
    ])->assertCreated();
    $this->count = (string) rmCall($this->w->hr, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated()->json('data.id');
    $this->lineOf = fn (StoreItem $item) => DB::table('inventory_count_lines')
        ->join('custody_records', 'custody_records.id', '=', 'inventory_count_lines.custody_record_id')
        ->where('inventory_count_id', $this->count)->where('custody_records.item_id', $item->id)->select('inventory_count_lines.*')->first();
});

it('fills the count from a free-form Excel file, keeps the file, and leaves the count open', function () {
    $r = cfiUpload($this->w->hr, $this->count, cfiXlsx([
        ['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة', 'ملاحظات'],
        [1, 'كرسي', 3, 'تالف', 'واحد مكسور'],
        [2, 'Desk', 2, '', ''],
        [3, 'ستارة', 1, '', ''],
    ]))->assertOk();

    $r->assertJsonPath('data.status', 'open')
        ->assertJsonPath('meta.import.rows_read', 3)
        ->assertJsonPath('meta.import.rows_matched', 2)
        ->assertJsonPath('meta.import.unmatched.0.item', 'ستارة')
        ->assertJsonPath('meta.import.unmatched.0.reason', 'item_not_found')
        ->assertJsonPath('data.files.0.format', 'xlsx');

    $chair = ($this->lineOf)($this->chair);
    $desk = ($this->lineOf)($this->desk);

    expect((float) $chair->counted_quantity)->toBe(3.0)
        ->and($chair->condition)->toBe('damaged')
        ->and($chair->note)->toBe('واحد مكسور')
        ->and((float) $desk->counted_quantity)->toBe(2.0)
        ->and($desk->condition)->toBe('new') // an empty condition keeps the recorded one
        ->and(DB::table('inventory_count_files')->where('inventory_count_id', $this->count)->count())->toBe(1);

    Storage::disk('local')->assertExists((string) DB::table('inventory_count_files')->value('file_path'));

    // The file can be downloaded back by whoever sees the count.
    $fileId = (string) $r->json('data.files.0.id');
    rmAs($this->w->hr);
    test()->get("/api/v1/inventory-counts/{$this->count}/files/{$fileId}")->assertOk();
});

it('reads a Word table, matching by the folded Arabic name and splitting a record by condition', function () {
    cfiUpload($this->w->hr, $this->count, cfiDocx([
        ['ت', 'اسم المادة', 'الكمية', 'الحالة'],
        [1, 'كرسي', 4, '3 مستعمل + 1 تالف'],
        [2, 'مكتب', 2, 'جديد'],
    ]))->assertOk()->assertJsonPath('meta.import.rows_matched', 2)->assertJsonPath('data.files.0.format', 'docx');

    $chairLines = DB::table('inventory_count_lines')
        ->join('custody_records', 'custody_records.id', '=', 'inventory_count_lines.custody_record_id')
        ->where('inventory_count_id', $this->count)->where('custody_records.item_id', $this->chair->id)
        ->orderBy('inventory_count_lines.created_at')->pluck('inventory_count_lines.counted_quantity', 'inventory_count_lines.condition')->all();

    expect(array_map('floatval', $chairLines))->toBe(['used' => 3.0, 'damaged' => 1.0]);
});

it('takes a record listed twice (one row per condition) as its split', function () {
    cfiUpload($this->w->hr, $this->count, cfiXlsx([
        ['اسم المادة', 'العدد', 'الحالة'],
        ['كرسي', 3, 'مستعمل'],
        ['كرسي', 1, 'تالف'],
        ['مكتب', 2, 'جديد'],
    ]))->assertOk()->assertJsonPath('meta.import.rows_matched', 3)->assertJsonPath('meta.import.unmatched', []);

    expect(DB::table('inventory_count_lines')->where('inventory_count_id', $this->count)->count())->toBe(3);
});

it('reads a text PDF', function () {
    cfiUpload($this->w->hr, $this->count, cfiPdf([
        ['Item', 'Quantity', 'Condition'],
        ['Chair', 2, 'used'],
        ['Desk', 2, 'new'],
    ]))->assertOk()->assertJsonPath('data.files.0.format', 'pdf')->assertJsonPath('meta.import.rows_matched', 2);

    expect((float) ($this->lineOf)($this->chair)->counted_quantity)->toBe(2.0);
});

it('refuses what cannot be read or matches nothing, saving nothing', function () {
    $before = (float) ($this->lineOf)($this->chair)->counted_quantity;

    // Not an Excel / Word / PDF file, whatever its name says.
    $fake = cfiTemp('xlsx');
    file_put_contents($fake, 'just text');
    cfiUpload($this->w->hr, $this->count, new UploadedFile($fake, 'x.xlsx', null, null, true))->assertStatus(422)->assertJsonValidationErrors('file');

    // No header row.
    cfiUpload($this->w->hr, $this->count, cfiXlsx([['x', 'y'], ['كرسي', 1]]))->assertStatus(422)->assertJsonValidationErrors('file');

    // Rows that match no item of the count.
    cfiUpload($this->w->hr, $this->count, cfiXlsx([['اسم المادة', 'العدد'], ['شاشة', 1]]))->assertStatus(422)->assertJsonValidationErrors('file');

    expect((float) ($this->lineOf)($this->chair)->counted_quantity)->toBe($before)
        ->and(DB::table('inventory_count_files')->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('lets only a conductor import, and only into an open count', function () {
    $file = fn () => cfiXlsx([['اسم المادة', 'العدد'], ['كرسي', 1]]);

    foreach (['manager', 'opsHead', 'employee', 'ceo', 'sysadmin'] as $who) {
        expect(cfiUpload($this->w->{$who}, $this->count, $file())->status())->toBeIn([403, 404]); // a room count is hidden from who cannot see it (R11)
    }

    rmCall($this->w->hr, 'PUT', "/api/v1/inventory-counts/{$this->count}/lines", ['lines' => [['id' => ($this->lineOf)($this->chair)->id, 'counted_quantity' => 4]]])->assertOk();
    rmCall($this->w->hr, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->assertOk();

    cfiUpload($this->w->hr, $this->count, $file())->assertStatus(422)->assertJsonValidationErrors('count');
});
