<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Próxima revisão recomendada ao entregar o carro (por data e/ou km) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens_servico', function (Blueprint $table) {
            $table->date('proxima_revisao')->nullable()->index()->after('data_conclusao');
            $table->unsignedInteger('proxima_revisao_km')->nullable()->after('proxima_revisao');
            $table->timestamp('revisao_lembrada_em')->nullable()->after('proxima_revisao_km');
        });
    }

    public function down(): void
    {
        Schema::table('ordens_servico', function (Blueprint $table) {
            $table->dropIndex(['proxima_revisao']);
            $table->dropColumn(['proxima_revisao', 'proxima_revisao_km', 'revisao_lembrada_em']);
        });
    }
};
