<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Google file id of the unit's spreadsheet, read daily by planilhas:importar-leads.
            $table->string('planilha_google_id', 128)->nullable()->after('sellflux_token_updated_by');
            $table->dateTime('planilha_importada_em')->nullable()->after('planilha_google_id');
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn(['planilha_google_id', 'planilha_importada_em']);
        });
    }
};
