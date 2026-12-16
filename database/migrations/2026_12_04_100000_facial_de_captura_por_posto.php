<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido do PO (04/12/2026): cada posto da portaria pode ter um terminal
 * facial de captura. O cadastro rápido e a foto de identificação usam a
 * câmera desse terminal em vez da webcam do computador.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('postos', 'equipamento_captura_id')) {
            Schema::table('postos', function (Blueprint $table) {
                $table->foreignUuid('equipamento_captura_id')->nullable()->constrained('equipamentos')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('postos', 'equipamento_captura_id')) {
            Schema::table('postos', function (Blueprint $table) {
                $table->dropConstrainedForeignId('equipamento_captura_id');
            });
        }
    }
};
