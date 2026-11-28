<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centro de alertas administrativas persistente.
 *
 * A diferencia de las alertas efímeras de Salud del sistema (que desaparecen
 * al resolverse la condición), aquí queda HISTORIAL: cada alerta conserva
 * cuándo empezó, cuántas veces reincidió, quién la reconoció y cuándo se
 * resolvió. La deduplicación es por `code` mientras la alerta siga abierta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_alerts', function (Blueprint $table) {
            $table->id();

            // Código estable de la condición (dedup mientras esté abierta).
            $table->string('code', 80);

            // critical | high | medium | low
            $table->string('severity', 10)->default('medium');

            // Servicio afectado (PostgreSQL, Backups, Seguridad, API…).
            $table->string('service', 40);

            $table->string('title', 160);
            $table->text('message');
            $table->text('recommended_action')->nullable();

            // new | acknowledged | resolved
            $table->string('status', 20)->default('new');

            // Origen del detector: health | security | manual.
            $table->string('source', 20)->default('health');

            $table->unsignedInteger('occurrences')->default(1);
            $table->jsonb('context')->nullable();

            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'severity']);
            $table->index(['code', 'status']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_alerts');
    }
};
