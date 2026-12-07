<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery H (D8): what each source said when the header read from the paper disagreed with the ARCA
 * QR, and what the user chose (AGENTS.md §5.D). One entry per field:
 * [{"field": "issued_at", "printed": "2026-11-28", "qr": "2026-12-01", "chosen": "2026-12-01"}].
 * NULL when the document was typed by hand or every source agreed. Not searched: no index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->json('read_discrepancies')->nullable()->after('declared_total');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropColumn('read_discrepancies');
        });
    }
};
