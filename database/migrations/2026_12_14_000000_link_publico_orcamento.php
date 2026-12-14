<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Link para o cliente aprovar/recusar o orçamento sem login */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orcamentos', function (Blueprint $table) {
            $table->string('token_publico', 64)->nullable()->unique()->after('os_id');
            $table->timestamp('respondido_em')->nullable()->after('token_publico');
            $table->string('resposta_ip', 45)->nullable()->after('respondido_em');
            $table->string('motivo_recusa', 500)->nullable()->after('resposta_ip');
        });
    }

    public function down(): void
    {
        Schema::table('orcamentos', function (Blueprint $table) {
            $table->dropUnique(['token_publico']);
            $table->dropColumn(['token_publico', 'respondido_em', 'resposta_ip', 'motivo_recusa']);
        });
    }
};
