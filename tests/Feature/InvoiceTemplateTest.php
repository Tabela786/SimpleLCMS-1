<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Support\Letters\LetterDocx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

class InvoiceTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_firm_can_upload_download_and_remove_its_invoice_template(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->post('/settings/letter-templates', [
            'kind' => 'invoice',
            'matter_type' => 'default',
            'file' => $this->invoiceDocx('Invoice ${invoice_number}'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = LetterTemplate::where('firm_id', $firm->id)
            ->where('kind', 'invoice')
            ->where('matter_type', 'default')
            ->firstOrFail();

        $this->assertTrue(Storage::disk('local')->exists($template->storage_path));

        $this->actingAsUser($admin)
            ->get("/settings/letter-templates/{$template->id}/download")
            ->assertOk();

        $this->actingAsUser($admin)
            ->delete("/settings/letter-templates/{$template->id}")
            ->assertRedirect();

        $this->assertNull(LetterTemplate::where('firm_id', $firm->id)->where('kind', 'invoice')->first());
    }

    public function test_invoice_templates_stay_inside_the_firm(): void
    {
        Storage::fake('local');
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();

        $matterA = Matter::factory()->forFirm($firmA, $adminA)->create();
        $invoiceA = Invoice::factory()->forMatter($matterA)->create(['status' => 'sent', 'invoice_number' => 'INV-A-1', 'total' => 240]);
        $matterB = Matter::factory()->forFirm($firmB, $adminB)->create();
        $invoiceB = Invoice::factory()->forMatter($matterB)->create(['status' => 'sent', 'total' => 120]);

        $this->actingAsUser($adminA)->post('/settings/letter-templates', [
            'kind' => 'invoice',
            'matter_type' => 'default',
            'file' => $this->invoiceDocx('FIRM_A_INVOICE ${invoice_number}'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $templateA = LetterTemplate::acrossAllFirms()->where('firm_id', $firmA->id)->where('kind', 'invoice')->firstOrFail();

        $this->actingAsUser($adminB)->get("/settings/letter-templates/{$templateA->id}/download")->assertNotFound();
        $this->actingAsUser($adminB)->delete("/settings/letter-templates/{$templateA->id}")->assertNotFound();
        $this->actingAsUser($adminB)->get("/billing/{$invoiceB->id}/docx")->assertNotFound();
        $this->actingAsUser($adminB)->get("/invoices/{$invoiceB->id}/docx")->assertNotFound();

        $this->actingAsUser($adminB)->get("/billing/{$invoiceA->id}/docx")->assertNotFound();
        $this->actingAsUser($adminA)->get("/billing/{$invoiceA->id}/docx")->assertOk();
    }

    public function test_word_invoice_fills_merge_fields_and_cloned_line_rows(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id,
            'first_name' => 'Zoya',
            'last_name' => 'Yaseen',
            'name' => 'Zoya Yaseen',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $invoice = Invoice::factory()->forMatter($matter)->create([
            'status' => 'sent',
            'invoice_number' => 'INV-2026-0042',
            'subtotal' => 700,
            'vat_amount' => 140,
            'vat_rate' => 20,
            'total' => 840,
        ]);
        InvoiceLineItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Advice and drafting',
            'quantity' => 2,
            'unit_rate' => 350,
            'amount' => 700,
            'vat_amount' => 140,
        ]);
        InvoiceLineItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Court fee',
            'quantity' => 1,
            'unit_rate' => 0,
            'amount' => 0,
            'vat_amount' => 0,
        ]);

        $this->actingAsUser($admin)->post('/settings/letter-templates', [
            'kind' => 'invoice',
            'matter_type' => 'default',
            'file' => $this->invoiceDocxWithTable(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $response = $this->actingAsUser($admin)->get("/billing/{$invoice->id}/docx");
        $response->assertOk();
        $response->assertHeader('content-type', LetterDocx::MIME);

        $path = $response->getFile()->getPathname();
        $text = LetterDocx::plainText($path);

        $this->assertStringContainsString('INV-2026-0042', $text);
        $this->assertStringContainsString('Zoya Yaseen', $text);
        $this->assertStringContainsString('£840.00', $text);
        $this->assertStringContainsString('Advice and drafting', $text);
        $this->assertStringContainsString('Court fee', $text);
        $this->assertStringContainsString('£700.00', $text);
        $this->assertStringNotContainsString('${invoice_number}', $text);
        $this->assertStringNotContainsString('${item_description}', $text);
        $this->assertStringNotContainsString('${item_amount}', $text);
    }

    public function test_firm_without_a_word_template_still_downloads_the_pdf(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->forMatter($matter)->create([
            'status' => 'sent',
            'subtotal' => 100,
            'vat_amount' => 20,
            'total' => 120,
        ]);

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}/docx")->assertNotFound();

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('hasInvoiceTemplate', false));
    }

    private function invoiceDocx(string $body): UploadedFile
    {
        $temporary = tempnam(sys_get_temp_dir(), 'invoice-template');
        $path = $temporary.'.docx';
        @unlink($temporary);
        LetterDocx::writeLines([$body], $path);

        return new UploadedFile($path, 'invoice.docx', LetterDocx::MIME, null, true);
    }

    private function invoiceDocxWithTable(): UploadedFile
    {
        $phpWord = new PhpWord;
        $section = $phpWord->addSection();
        $section->addText('Invoice ${invoice_number}');
        $section->addText('Client ${client_name}');
        $section->addText('Total ${total}');
        $table = $section->addTable();
        $table->addRow();
        $table->addCell(4000)->addText('${item_description}');
        $table->addCell(2000)->addText('${item_quantity}');
        $table->addCell(2000)->addText('${item_rate}');
        $table->addCell(2000)->addText('${item_vat}');
        $table->addCell(2000)->addText('${item_amount}');

        $temporary = tempnam(sys_get_temp_dir(), 'invoice-template');
        $path = $temporary.'.docx';
        @unlink($temporary);
        IOFactory::createWriter($phpWord, 'Word2007')->save($path);

        return new UploadedFile($path, 'invoice.docx', LetterDocx::MIME, null, true);
    }
}
