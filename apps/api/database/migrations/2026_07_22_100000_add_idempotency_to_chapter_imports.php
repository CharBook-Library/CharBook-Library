<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapter_imports', function (Blueprint $table) {
            $table->uuid('processing_token')->nullable();
        });

        Schema::table('chapters', function (Blueprint $table) {
            $table->foreignId('chapter_import_id')
                ->nullable()
                ->constrained('chapter_imports')
                ->nullOnDelete();
            $table->unsignedInteger('import_position')->nullable();
            $table->unique(
                ['chapter_import_id', 'import_position'],
                'chapters_import_position_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->dropUnique('chapters_import_position_unique');
            $table->dropConstrainedForeignId('chapter_import_id');
            $table->dropColumn('import_position');
        });

        Schema::table('chapter_imports', function (Blueprint $table) {
            $table->dropColumn('processing_token');
        });
    }
};
