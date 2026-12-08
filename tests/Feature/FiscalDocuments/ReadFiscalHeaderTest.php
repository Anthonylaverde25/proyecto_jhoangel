<?php

declare(strict_types=1);

namespace Tests\Feature\FiscalDocuments;

use App\Core\Interfaces\IFiscalDocumentReader;
use App\Core\ValueObjects\Cuit;
use App\Core\ValueObjects\FiscalIssuerRead;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\Partner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Stock\StockTestCase;

/**
 * The header of a document read from an image (Delivery H): the printed header against the ARCA
 * QR, field by field, never reconciled in silence (AGENTS.md §5.D). The agent is faked with its
 * real JSON shape, so the payload parsing is covered too.
 */
class ReadFiscalHeaderTest extends StockTestCase
{
    private const COMPANY_CUIT = '30717000028';

    private Partner $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        Company::findOrFail($this->company->id)->fill(['cuit' => self::COMPANY_CUIT])->save();
        $this->issuer = $this->provider($this->freshCuit());
    }

    public function test_a_delivery_note_without_qr_gives_its_printed_header(): void
    {
        $this->agentAnswers(qr: null, document: [
            'kind' => 'DELIVERY_NOTE', 'kind_text' => 'REMITO', 'letter' => 'R', 'type_code' => 91,
            'point_of_sale' => 3, 'number' => 12877, 'issued_at' => '2026-12-01',
        ]);

        $this->upload()->assertOk()
            ->assertJsonPath('header.type.printed', $this->typeId('DELIVERY_NOTE'))
            ->assertJsonPath('header.type.status', 'PRINTED_ONLY')
            ->assertJsonPath('header.point_of_sale.printed', 3)
            ->assertJsonPath('header.number.printed', 12877)
            ->assertJsonPath('header.issued_at.printed', '2026-12-01')
            ->assertJsonPath('header.issued_at.status', 'PRINTED_ONLY')
            ->assertJsonPath('header.qr_total', null)
            ->assertJsonPath('header.duplicate', null);
    }

    public function test_the_printed_word_and_letter_give_the_type_without_a_code(): void
    {
        $this->agentAnswers(qr: null, document: ['kind' => 'DELIVERY_NOTE', 'kind_text' => 'REMITO', 'letter' => 'R']);

        $this->upload()->assertOk()->assertJsonPath('header.type.printed', $this->typeId('DELIVERY_NOTE'));
    }

    public function test_an_invoice_without_letter_names_no_type_and_says_what_was_printed(): void
    {
        $this->agentAnswers(qr: null, document: ['kind' => 'INVOICE', 'kind_text' => 'FACTURA']);

        $this->upload()->assertOk()
            ->assertJsonPath('header.type.printed', null)
            ->assertJsonPath('header.type.status', 'NONE')
            ->assertJsonPath('header.type.printed_text', 'FACTURA');
    }

    public function test_a_qr_that_agrees_with_the_paper_matches_and_brings_its_total(): void
    {
        $this->agentAnswers(qr: $this->qr(), document: $this->printed());

        $this->upload()->assertOk()
            ->assertJsonPath('header.type.qr', $this->typeId('INVOICE_A'))
            ->assertJsonPath('header.type.status', 'MATCH')
            ->assertJsonPath('header.number.status', 'MATCH')
            ->assertJsonPath('header.issued_at.status', 'MATCH')
            ->assertJsonPath('header.issuer_cuit.status', 'MATCH')
            ->assertJsonPath('header.receiver_cuit.status', 'MATCH')
            ->assertJsonPath('header.qr_total', '681956.00');
    }

    public function test_a_different_date_comes_back_with_both_values(): void
    {
        $this->agentAnswers(qr: $this->qr(), document: $this->printed(['issued_at' => '2026-11-28']));

        $this->upload()->assertOk()
            ->assertJsonPath('header.issued_at.status', 'DIFFERENT')
            ->assertJsonPath('header.issued_at.qr', '2026-12-01')
            ->assertJsonPath('header.issued_at.printed', '2026-11-28');
    }

    public function test_a_number_one_digit_apart_is_different(): void
    {
        $this->agentAnswers(qr: $this->qr(['number' => 4527]), document: $this->printed());

        $this->upload()->assertOk()
            ->assertJsonPath('header.number.status', 'DIFFERENT')
            ->assertJsonPath('header.number.qr', 4527)
            ->assertJsonPath('header.number.printed', 4521);
    }

    public function test_a_different_issuer_cuit_names_the_provider_of_the_printed_one(): void
    {
        $printedProvider = $this->provider($this->freshCuit());
        $this->agentAnswers(qr: $this->qr(), document: $this->printed(), printedIssuer: $printedProvider->cuit);

        $this->upload()->assertOk()
            ->assertJsonPath('provider.id', $this->issuer->id)
            ->assertJsonPath('header.issuer_cuit.status', 'DIFFERENT')
            ->assertJsonPath('header.issuer_cuit.printed', $printedProvider->cuit)
            ->assertJsonPath('header.issuer_cuit.printed_provider.id', $printedProvider->id);
    }

    public function test_a_different_receiver_cuit_comes_back_with_both_values(): void
    {
        $this->agentAnswers(qr: $this->qr(['receiver_doc' => '20987654323']), document: $this->printed());

        $this->upload()->assertOk()
            ->assertJsonPath('receiver_mismatch', true)
            ->assertJsonPath('header.receiver_cuit.status', 'DIFFERENT')
            ->assertJsonPath('header.receiver_cuit.qr', '20987654323')
            ->assertJsonPath('header.receiver_cuit.printed', self::COMPANY_CUIT);
    }

    public function test_a_document_already_registered_is_warned_when_read(): void
    {
        [$itemId] = $this->stockedItem('Vacuna header ' . Str::random(4));
        $id = $this->invoice([$this->line($itemId, '10', '100')], [
            'provider_id' => $this->issuer->id, 'point_of_sale' => 3, 'number' => 4521,
        ])->assertStatus(201)->json('id');
        $this->agentAnswers(qr: $this->qr(), document: $this->printed());

        $this->upload()->assertOk()
            ->assertJsonPath('header.duplicate.id', $id)
            ->assertJsonPath('header.duplicate.label', 'Factura A 0003-00004521');
    }

    public function test_the_choice_on_a_difference_is_kept_with_the_document(): void
    {
        [$itemId] = $this->stockedItem('Vacuna rastro ' . Str::random(4));
        $choice = ['field' => 'issued_at', 'printed' => '2026-11-28', 'qr' => '2026-12-01', 'chosen' => '2026-12-01'];

        $id = $this->invoice([$this->line($itemId, '10', '100')], ['read_discrepancies' => [$choice]])
            ->assertStatus(201)->json('id');

        $this->assertSame([$choice], FiscalDocument::withoutGlobalScopes()->findOrFail($id)->read_discrepancies);
        $this->apiAs('GET', "/fiscal-documents/{$id}")->assertOk()->assertJsonPath('read_discrepancies.0', $choice);
    }

    public function test_a_document_typed_by_hand_keeps_no_trace(): void
    {
        [$itemId] = $this->stockedItem('Vacuna mano ' . Str::random(4));
        $id = $this->invoice([$this->line($itemId, '10', '100')])->assertStatus(201)->json('id');

        $this->assertNull(FiscalDocument::withoutGlobalScopes()->findOrFail($id)->getRawOriginal('read_discrepancies'));
    }

    public function test_an_unknown_discrepancy_field_is_rejected(): void
    {
        [$itemId] = $this->stockedItem('Vacuna campo ' . Str::random(4));

        $this->invoice([$this->line($itemId, '10', '100')], ['read_discrepancies' => [['field' => 'total', 'chosen' => '1']]])
            ->assertStatus(422)->assertJsonValidationErrors('read_discrepancies.0.field');
    }

    /** @return array<string, mixed> */
    public function test_a_credit_note_names_the_invoices_it_credits_registered_or_not(): void
    {
        [$itemId] = $this->stockedItem('Núcleo header ' . Str::random(4));
        $id = $this->invoice([$this->line($itemId, '10', '100')], [
            'provider_id' => $this->issuer->id, 'point_of_sale' => 4, 'number' => 8815,
        ])->assertStatus(201)->json('id');
        $this->agentAnswers(qr: null, document: $this->creditNote(['invoices' => [
            ['letter' => 'A', 'point_of_sale' => 4, 'number' => 8815, 'issued_at' => '2026-11-28'],
            ['letter' => 'A', 'point_of_sale' => 4, 'number' => 8790, 'issued_at' => null],
        ], 'period' => null]));

        $this->upload()->assertOk()
            ->assertJsonPath('header.credits.printed.0.label', 'Factura A 0004-00008815')
            ->assertJsonPath('header.credits.printed.0.invoice.id', $id)
            ->assertJsonPath('header.credits.printed.1.label', 'Factura A 0004-00008790')
            ->assertJsonPath('header.credits.printed.1.invoice', null)
            ->assertJsonPath('header.credits.period', null);
    }

    public function test_a_credit_note_with_a_period_proposes_the_invoices_within_it(): void
    {
        [$itemId] = $this->stockedItem('Expeller header ' . Str::random(4));
        $before = $this->invoice([$this->line($itemId, '1', '100')], ['provider_id' => $this->issuer->id, 'issued_at' => '2026-09-30'])->json('id');
        $first = $this->invoice([$this->line($itemId, '1', '100')], ['provider_id' => $this->issuer->id, 'issued_at' => '2026-10-01'])->json('id');
        $last = $this->invoice([$this->line($itemId, '1', '100')], ['provider_id' => $this->issuer->id, 'issued_at' => '2026-11-30'])->json('id');
        $this->agentAnswers(qr: null, document: $this->creditNote(['invoices' => [], 'period' => ['from' => '2026-10-01', 'to' => '2026-11-30']]));

        $response = $this->upload()->assertOk()
            ->assertJsonPath('header.credits.period.from', '2026-10-01')
            ->assertJsonPath('header.credits.printed', []);
        $this->assertSame([$first, $last], array_column($response->json('header.credits.in_period'), 'id'));
        $this->assertNotContains($before, array_column($response->json('header.credits.in_period'), 'id'));
    }

    public function test_neither_a_voided_invoice_nor_another_letter_is_proposed(): void
    {
        [$itemId] = $this->stockedItem('Melaza header ' . Str::random(4));
        $voided = $this->invoice([$this->line($itemId, '1', '100')], [
            'provider_id' => $this->issuer->id, 'point_of_sale' => 4, 'number' => 8700, 'issued_at' => '2026-10-15',
        ])->assertStatus(201)->json('id');
        $this->apiAs('POST', "/fiscal-documents/{$voided}/void", ['reason' => 'Mal cargada'])->assertOk();
        $plain = $this->line($itemId, '1', '121');
        unset($plain['taxes']);
        $letterB = $this->invoice([$plain], [
            'provider_id' => $this->issuer->id, 'fiscal_document_type_id' => $this->typeId('INVOICE_B'),
            'point_of_sale' => 4, 'number' => 8701, 'issued_at' => '2026-10-16',
        ])->assertStatus(201)->json('id');
        $this->agentAnswers(qr: null, document: $this->creditNote(['invoices' => [
            ['letter' => 'A', 'point_of_sale' => 4, 'number' => 8700, 'issued_at' => '2026-10-15'],
            ['letter' => 'A', 'point_of_sale' => 4, 'number' => 8701, 'issued_at' => '2026-10-16'],
        ], 'period' => ['from' => '2026-10-01', 'to' => '2026-10-31']]));

        $response = $this->upload()->assertOk()
            // Voided: not registered any more. Printed as A, registered as B: not the same document.
            ->assertJsonPath('header.credits.printed.0.invoice', null)
            ->assertJsonPath('header.credits.printed.1.invoice', null);
        $inPeriod = array_column($response->json('header.credits.in_period'), 'id');
        $this->assertNotContains($voided, $inPeriod);
        // ARCA 10040: a credit note A credits only class A documents.
        $this->assertNotContains($letterB, $inPeriod);
    }

    public function test_an_invoice_carries_no_credits(): void
    {
        $this->agentAnswers(qr: null, document: $this->printed(['credits' => ['invoices' => [['number' => 1]], 'period' => null]]));

        $this->upload()->assertOk()->assertJsonPath('header.credits', null);
    }

    /** @return array<string, mixed> */
    private function creditNote(array $credits): array
    {
        return [
            'kind' => 'CREDIT_NOTE', 'kind_text' => 'NOTA DE CRÉDITO', 'letter' => 'A', 'type_code' => 3,
            'point_of_sale' => 4, 'number' => 903, 'issued_at' => '2026-12-06', 'credits' => $credits,
        ];
    }

    private function qr(array $overrides = []): array
    {
        return $overrides + [
            'cuit' => $this->issuer->cuit, 'receiver_doc_type' => 80, 'receiver_doc' => self::COMPANY_CUIT,
            'point_of_sale' => 3, 'number' => 4521, 'type_code' => 1, 'issued_at' => '2026-12-01',
            'amount' => 681956.0, 'cae' => '76482910566043',
        ];
    }

    /** @return array<string, mixed> */
    private function printed(array $overrides = []): array
    {
        return $overrides + [
            'kind' => 'INVOICE', 'kind_text' => 'FACTURA', 'letter' => 'A', 'type_code' => 1,
            'point_of_sale' => 3, 'number' => 4521, 'issued_at' => '2026-12-01',
        ];
    }

    /** The agent's JSON answer, as AiAgentFiscalDocumentReader hands it to FiscalIssuerRead. */
    private function agentAnswers(?array $qr, array $document, ?string $printedIssuer = null): void
    {
        $issuerCuit = $qr['cuit'] ?? $printedIssuer ?? $this->issuer->cuit;
        $printedIssuer ??= $this->issuer->cuit;
        $read = FiscalIssuerRead::fromAgentPayload([
            'issuer_cuit' => [
                'value' => $issuerCuit,
                'source' => $qr !== null ? 'qr' : 'vision',
                'discrepancy' => $qr !== null && $printedIssuer !== $qr['cuit'] ? ['vision_value' => $printedIssuer] : null,
                'problem' => null,
            ],
            'receiver_cuit' => $qr !== null
                ? ['value' => $qr['receiver_doc'], 'source' => 'qr']
                : ['value' => self::COMPANY_CUIT, 'source' => 'vision'],
            'qr' => $qr,
            'issuer' => ['name' => ['value' => 'Proveedor leído'], 'cuit' => ['value' => $printedIssuer]],
            'receiver' => ['cuit' => ['value' => self::COMPANY_CUIT]],
            'document' => $document,
            'lines' => [],
            'model' => 'fake',
            'latency_ms' => 10,
        ]);

        $this->app->instance(IFiscalDocumentReader::class, new class($read) implements IFiscalDocumentReader {
            public function __construct(private readonly FiscalIssuerRead $read)
            {
            }

            public function readIssuer(string $contents, string $fileName, string $mimeType, int $companyId): FiscalIssuerRead
            {
                return $this->read;
            }
        });
    }

    private function upload(): TestResponse
    {
        return $this->apiAs('POST', '/fiscal-documents/read-image', ['document' => UploadedFile::fake()->image('factura.png')]);
    }

    /** A valid CUIT nobody uses yet (the test tenant persists between runs). */
    private function freshCuit(): string
    {
        do {
            $ten = '30' . str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
            $expected = Cuit::fromString($ten . '0')->expectedCheckDigit();
            $digits = $ten . $expected;
        } while ($expected === null || Partner::withoutGlobalScopes()->where('cuit', $digits)->exists());

        return $digits;
    }
}
