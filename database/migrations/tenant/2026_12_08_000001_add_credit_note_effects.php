<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery J (H2): a credit note says, per stocked line, whether the goods went back (RETURN) or only
 * the price changed (PRICE), and it may credit several invoices (RG 4540/2019 art. 3; wsfev1
 * CbtesAsoc, rule 10060). A PRICE line lowers the average cost through a PRICE_CREDIT operation, one
 * per warehouse, next to the credit note's RETURN_TO_PROVIDER in the same warehouse.
 *
 * - fiscal_document_credited_invoices replaces fiscal_documents.related_fiscal_document_id (the rows
 *   it held are copied over).
 * - fiscal_document_lines.credit_effect: RETURN | PRICE on credit note lines of stocked items only.
 * - item_documents: type PRICE_CREDIT, and one operation per document, warehouse AND type.
 */
return new class extends Migration
{
    private const TYPES_OLD = "'PURCHASE','INITIAL','CONSUMPTION','COUNT_ADJUSTMENT','RETURN_TO_PROVIDER','REVERSAL','DELIVERY_RECEIPT','VALUATION','TRANSFER_OUT','TRANSFER_IN','SEMEN_RECEIPT'";
    private const TYPES_NEW = self::TYPES_OLD . ",'PRICE_CREDIT'";
    private const FISCAL_OLD = "'PURCHASE','RETURN_TO_PROVIDER','DELIVERY_RECEIPT','VALUATION'";
    private const FISCAL_NEW = self::FISCAL_OLD . ",'PRICE_CREDIT'";

    public function up(): void
    {
        Schema::create('fiscal_document_credited_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('credit_note_id');
            $table->unsignedBigInteger('invoice_id');
            $table->timestamps();

            $table->unique(['credit_note_id', 'invoice_id'], 'uq_fdci_note_invoice');
            $table->index(['company_id', 'invoice_id'], 'idx_fdci_company_invoice');   // "credited by" on the invoice

            $table->foreign(['credit_note_id', 'company_id'], 'fdci_note_company_foreign')
                ->references(['id', 'company_id'])->on('fiscal_documents')->restrictOnDelete();
            $table->foreign(['invoice_id', 'company_id'], 'fdci_invoice_company_foreign')
                ->references(['id', 'company_id'])->on('fiscal_documents')->restrictOnDelete();
        });

        $now = now();
        $rows = DB::table('fiscal_documents')->whereNotNull('related_fiscal_document_id')
            ->get(['id', 'company_id', 'related_fiscal_document_id']);
        foreach ($rows as $row) {
            DB::table('fiscal_document_credited_invoices')->insert([
                'company_id' => $row->company_id,
                'credit_note_id' => $row->id,
                'invoice_id' => $row->related_fiscal_document_id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropForeign(['related_fiscal_document_id', 'company_id']);
        });
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropColumn('related_fiscal_document_id');
        });
        $this->restoreSqliteDuplicateGuard();

        Schema::table('fiscal_document_lines', function (Blueprint $table) {
            // Credit notes only, on stocked items. NULL elsewhere, and on credit note lines registered
            // before delivery J, which were all returns.
            $table->string('credit_effect', 16)->nullable()->after('heads_treated');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE fiscal_document_lines ADD CONSTRAINT chk_fdl_credit_effect
                CHECK (credit_effect IS NULL OR credit_effect IN ('RETURN','PRICE'))");
        }

        $this->replaceTypeChecks(self::TYPES_NEW, self::FISCAL_NEW);
        $this->replaceOnePerDocumentGuard(withType: true);
    }

    public function down(): void
    {
        $this->replaceOnePerDocumentGuard(withType: false);
        $this->replaceTypeChecks(self::TYPES_OLD, self::FISCAL_OLD);

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE fiscal_document_lines DROP CHECK chk_fdl_credit_effect');
        }
        Schema::table('fiscal_document_lines', function (Blueprint $table) {
            $table->dropColumn('credit_effect');
        });

        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('related_fiscal_document_id')->nullable()->after('issued_at');
        });
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->foreign(['related_fiscal_document_id', 'company_id'])
                ->references(['id', 'company_id'])->on('fiscal_documents')->restrictOnDelete();
        });
        // Only the first credited invoice fits the old column.
        $first = DB::table('fiscal_document_credited_invoices')
            ->selectRaw('credit_note_id, MIN(invoice_id) AS invoice_id')->groupBy('credit_note_id')->get();
        foreach ($first as $row) {
            DB::table('fiscal_documents')->where('id', $row->credit_note_id)
                ->update(['related_fiscal_document_id' => $row->invoice_id]);
        }

        Schema::dropIfExists('fiscal_document_credited_invoices');
        $this->restoreSqliteDuplicateGuard();
    }

    /**
     * On SQLite, dropping a column or adding a foreign key rebuilds the table, bringing the partial
     * unique index of DS21 back without its WHERE: a voided document would then block loading it
     * again. MySQL keeps its functional index.
     */
    private function restoreSqliteDuplicateGuard(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS uq_fdoc_registered_number');
        DB::statement("CREATE UNIQUE INDEX uq_fdoc_registered_number
            ON fiscal_documents (company_id, provider_id, fiscal_document_type_id, point_of_sale, number)
            WHERE status = 'REGISTERED'");
    }

    private function replaceTypeChecks(string $types, string $fiscal): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (['chk_idoc_type', 'chk_idoc_fiscal_required', 'chk_idoc_fiscal_scope'] as $name) {
            DB::statement("ALTER TABLE item_documents DROP CHECK {$name}");
        }
        DB::statement("ALTER TABLE item_documents ADD CONSTRAINT chk_idoc_type CHECK (type IN ({$types}))");
        DB::statement("ALTER TABLE item_documents ADD CONSTRAINT chk_idoc_fiscal_required
            CHECK (type NOT IN ({$fiscal}) OR fiscal_document_id IS NOT NULL)");
        DB::statement("ALTER TABLE item_documents ADD CONSTRAINT chk_idoc_fiscal_scope
            CHECK (fiscal_document_id IS NULL OR type IN ({$fiscal}, 'REVERSAL'))");
    }

    /** One operation per provider document and warehouse (delivery D), now per type as well. */
    private function replaceOnePerDocumentGuard(bool $withType): void
    {
        Schema::table('item_documents', function (Blueprint $table) {
            $table->dropIndex('uq_idoc_one_per_fiscal_wh');
        });

        $columns = $withType ? 'warehouse_id, type' : 'warehouse_id';
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX uq_idoc_one_per_fiscal_wh
                ON item_documents (fiscal_document_id, {$columns}) WHERE type <> 'REVERSAL'");

            return;
        }

        DB::statement("CREATE UNIQUE INDEX uq_idoc_one_per_fiscal_wh
            ON item_documents ((IF(type <> 'REVERSAL', fiscal_document_id, NULL)), {$columns})");
    }
};
