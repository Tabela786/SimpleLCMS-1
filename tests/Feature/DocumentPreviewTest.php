<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Matter;
use App\Support\Letters\LetterDocx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class DocumentPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_common_files_preview_privately_and_another_firm_cannot_open_them(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Dummy preview file']);

        $docx = $this->store($firm->id, $matter->id, $admin->id, 'care.docx', function (string $path) {
            LetterDocx::writeLines(['Dummy client care wording'], $path);
        });
        $xlsx = $this->store($firm->id, $matter->id, $admin->id, 'fees.xlsx', function (string $path) {
            $this->writeXlsx($path);
        });
        $csv = $this->store($firm->id, $matter->id, $admin->id, 'list.csv', function (string $path) {
            file_put_contents($path, "Name,Amount\nDummy client,100\n");
        });
        $txt = $this->store($firm->id, $matter->id, $admin->id, 'note.txt', function (string $path) {
            file_put_contents($path, "Dummy attendance note\n");
        });
        $pdf = $this->store($firm->id, $matter->id, $admin->id, 'letter.pdf', function (string $path) {
            file_put_contents($path, "%PDF-1.4\n% dummy\n");
        });

        $this->actingAsUser($admin)->getJson("/documents/{$docx->id}/preview")
            ->assertOk()
            ->assertJsonPath('kind', 'html')
            ->assertJsonFragment(['html' => '<p>Dummy client care wording</p>']);

        $this->actingAsUser($admin)->getJson("/documents/{$xlsx->id}/preview")
            ->assertOk()
            ->assertJsonPath('kind', 'sheets')
            ->assertJsonPath('sheets.0.rows.0.0', 'Fee')
            ->assertJsonPath('sheets.0.rows.1.0', 'Dummy');

        $this->actingAsUser($admin)->getJson("/documents/{$csv->id}/preview")
            ->assertOk()
            ->assertJsonPath('kind', 'sheets')
            ->assertJsonPath('sheets.0.rows.1.0', 'Dummy client');

        $this->actingAsUser($admin)->getJson("/documents/{$txt->id}/preview")
            ->assertOk()
            ->assertJsonPath('kind', 'text')
            ->assertJsonPath('text', "Dummy attendance note\n");

        $this->actingAsUser($admin)->getJson("/documents/{$pdf->id}/preview")
            ->assertOk()
            ->assertJsonPath('kind', 'pdf');

        [, $otherAdmin] = $this->createFirmAndAdmin();
        $this->actingAsUser($otherAdmin)->getJson("/documents/{$docx->id}/preview")->assertNotFound();
        $this->actingAsUser($otherAdmin)->getJson("/documents/{$pdf->id}/preview")->assertNotFound();
    }

    private function store(string $firmId, string $matterId, string $userId, string $name, callable $writer): Document
    {
        $relative = 'documents/'.$firmId.'/'.$matterId.'/'.$name;
        $absolute = Storage::disk('local')->path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0750, true);
        }
        $writer($absolute);
        Storage::disk('local')->put($relative, file_get_contents($absolute) ?: '');

        return Document::create([
            'firm_id' => $firmId,
            'matter_id' => $matterId,
            'uploaded_by_id' => $userId,
            'name' => $name,
            'original_name' => $name,
            's3_key' => $relative,
            'folder' => 'Dummy preview file',
            'size_bytes' => Storage::disk('local')->size($relative),
            'is_client_visible' => false,
            'is_signed' => false,
        ]);
    }

    private function writeXlsx(string $path): void
    {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Fee</t></si><si><t>Dummy</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row><c t="s"><v>0</v></c></row><row><c t="s"><v>1</v></c></row></sheetData></worksheet>');
        $zip->close();
    }
}
