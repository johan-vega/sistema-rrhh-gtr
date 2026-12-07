<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Los comprobantes existentes pertenecen a la solicitud del trabajador.
        Schema::table('request_documents', fn (Blueprint $table) => $table->string('source', 10)->default('WORKER'));
    }

    public function down(): void
    {
        Schema::table('request_documents', fn (Blueprint $table) => $table->dropColumn('source'));
    }
};
