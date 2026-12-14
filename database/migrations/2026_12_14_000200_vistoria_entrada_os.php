<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vistoria de entrada do veículo: checklist (JSON na OS) + fotos */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens_servico', function (Blueprint $table) {
            $table->json('vistoria')->nullable()->after('observacoes');
        });

        Schema::create('os_fotos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('os_id')->constrained('ordens_servico')->cascadeOnDelete();
            $table->string('arquivo', 200);
            $table->string('legenda', 120)->default('');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('os_fotos');
        Schema::table('ordens_servico', function (Blueprint $table) {
            $table->dropColumn('vistoria');
        });
    }
};
