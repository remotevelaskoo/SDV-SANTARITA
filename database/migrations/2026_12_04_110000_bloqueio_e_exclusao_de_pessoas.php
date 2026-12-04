<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido do PO (04/12/2026): bloquear uma pessoa (sai de todas as faciais e
 * não é liberada até ser desbloqueada) e excluir um cadastro feito errado.
 * A exclusão apaga os dados pessoais e os arquivos, mas a linha da pessoa
 * fica (com status "excluido") para o histórico de entradas e a auditoria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pessoas', function (Blueprint $table) {
            if (! Schema::hasColumn('pessoas', 'bloqueio_motivo')) {
                $table->string('bloqueio_motivo', 200)->nullable();
                $table->dateTime('bloqueada_em')->nullable();
                $table->foreignId('bloqueada_por')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('pessoas', 'exclusao_motivo')) {
                $table->string('exclusao_motivo', 200)->nullable();
                $table->dateTime('excluida_em')->nullable();
                $table->foreignId('excluida_por')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pessoas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bloqueada_por');
            $table->dropConstrainedForeignId('excluida_por');
            $table->dropColumn(['bloqueio_motivo', 'bloqueada_em', 'exclusao_motivo', 'excluida_em']);
        });
    }
};
