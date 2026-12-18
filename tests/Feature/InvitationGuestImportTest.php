<?php

namespace Tests\Feature;

use App\Models\InvitationGuest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

class InvitationGuestImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_requires_admin_authentication(): void
    {
        $this->postJson(route('invitation-guests.import'))->assertUnauthorized();

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_admin_imports_shared_and_inline_names_from_the_first_sheet_as_pending_guests(): void
    {
        $this->actingAs(User::factory()->create());
        $existing = InvitationGuest::factory()->create(['name' => 'Rani & Putri', 'salutation' => 'Dr.', 'slug' => 'rani-putri', 'checked_in_at' => now()]);
        $file = $this->workbook(<<<'XML'
            <row r="2"><c r="A2" t="s"><v>0</v></c><c r="C2" t="s"><v>1</v></c><c r="D2" t="inlineStr"><is><t>Status Kehadiran</t></is></c></row>
            <row r="3"><c r="A3" t="s"><v>2</v></c><c r="C3" t="s"><v>3</v></c><c r="D3" t="inlineStr"><is><t>Hadir</t></is></c></row>
            <row r="4"/>
            <row r="5"><c r="C5" t="inlineStr"><is><r><t>Bela</t></r><r><t xml:space="preserve"> Rahma</t></r></is></c></row>
            XML, '<si><t> Kata SAPAAN </t></si><si><t>Nama Tamu</t></si><si><t> Ibu </t></si><si><t> Rani &amp; Putri </t></si>');

        $this->post(route('invitation-guests.import'), ['file' => $file])
            ->assertRedirect(route('invitation-guests.index'))
            ->assertSessionHas('success', '2 tamu berhasil diimpor.');

        $this->assertDatabaseCount('invitation_guests', 3);
        $this->assertDatabaseHas('invitation_guests', ['name' => 'Rani & Putri', 'salutation' => 'Ibu', 'checked_in_at' => null]);
        $this->assertDatabaseHas('invitation_guests', ['name' => 'Bela Rahma', 'salutation' => null, 'checked_in_at' => null]);
        $this->assertDatabaseHas('invitation_guests', ['id' => $existing->id, 'salutation' => 'Dr.', 'checked_in_at' => $existing->checked_in_at]);
        $imported = InvitationGuest::query()->where('salutation', 'Ibu')->sole();
        $this->get(route('invitation-guests.show', $imported))->assertOk();
    }

    public function test_admin_can_import_a_file_with_only_a_name_column(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->workbook(<<<'XML'
            <row r="1"><c r="A1" t="inlineStr"><is><t>Nama Tamu</t></is></c></row>
            <row r="2"><c r="A2" t="inlineStr"><is><t>Ayu Rahma</t></is></c></row>
            XML);

        $this->post(route('invitation-guests.import'), ['file' => $file])
            ->assertRedirect(route('invitation-guests.index'));

        $this->assertDatabaseHas('invitation_guests', ['name' => 'Ayu Rahma', 'salutation' => null, 'checked_in_at' => null]);
    }

    public function test_import_with_an_invalid_row_does_not_save_earlier_valid_rows(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->workbook(<<<'XML'
            <row r="1"><c r="A1" t="inlineStr"><is><t>Nama Tamu</t></is></c><c r="B1" t="inlineStr"><is><t>Kata Sapaan</t></is></c></row>
            <row r="2"><c r="A2" t="inlineStr"><is><t>Ayu Rahma</t></is></c></row>
            <row r="7"><c r="B7" t="inlineStr"><is><t>Ibu</t></is></c></row>
            XML);

        $this->postJson(route('invitation-guests.import'), ['file' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'Baris 7 harus berisi Nama Tamu maksimal 160 karakter dan Kata Sapaan maksimal 80 karakter.']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_import_rejects_missing_name_header(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->workbook('<row r="1"><c r="A1" t="inlineStr"><is><t>Kata Sapaan</t></is></c></row>');

        $this->postJson(route('invitation-guests.import'), ['file' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'Kolom Nama Tamu harus ada pada baris judul pertama.']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_import_rejects_a_file_without_guest_rows(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->workbook('<row r="1"><c r="A1" t="inlineStr"><is><t>Nama Tamu</t></is></c></row><row r="2"/>');

        $this->postJson(route('invitation-guests.import'), ['file' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'File Excel tidak berisi data tamu untuk diimpor.']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_import_rejects_a_file_that_is_not_a_readable_workbook(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent('daftar.xlsx', 'Bukan workbook');

        $this->postJson(route('invitation-guests.import'), ['file' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    private function workbook(string $rows, ?string $sharedStrings = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tamu-xlsx-');
        $archive = new ZipArchive;

        try {
            $this->assertTrue($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $archive->addFromString('xl/workbook.xml', <<<'XML'
                <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
                <sheets><sheet name="Daftar Tamu" sheetId="2" r:id="worksheet"/><sheet name="Lainnya" sheetId="1" r:id="other"/></sheets>
                </workbook>
                XML);
            $archive->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
                <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                <Relationship Id="other" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
                <Relationship Id="worksheet" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet2.xml"/>
                XML.($sharedStrings === null ? '' : '<Relationship Id="strings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>').'</Relationships>');
            $archive->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData/></worksheet>');
            $archive->addFromString('xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rows.'</sheetData></worksheet>');
            if ($sharedStrings !== null) {
                $archive->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$sharedStrings.'</sst>');
            }
            $archive->close();

            return UploadedFile::fake()->createWithContent('daftar.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
