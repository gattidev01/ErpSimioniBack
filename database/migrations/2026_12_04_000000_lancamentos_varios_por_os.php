<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uma OS pode ter vários lançamentos (entrada, parcelas, saldo): tira o "único" de lancamentos.os_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->index('os_id', 'lancamentos_os_id_index'); // a chave estrangeira precisa de um índice próprio
        });
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropUnique('lancamentos_os_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->unique('os_id', 'lancamentos_os_id_unique');
        });
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropIndex('lancamentos_os_id_index');
        });
    }
};
