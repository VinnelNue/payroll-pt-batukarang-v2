<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('fingerprint_logs', 'fingerprint_name')) {
            Schema::table('fingerprint_logs', function (Blueprint $table): void {
                $table->string('fingerprint_name', 255)
                    ->nullable()
                    ->after('nik');
            });
        }

        if (!Schema::hasTable('fingerprint_name_mappings')) {
            Schema::create('fingerprint_name_mappings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->string('source_name', 255);
                $table->string('normalized_name', 180);
                $table->timestamps();

                $table->foreign('employee_id', 'fp_name_map_employee_fk')
                    ->references('id_employee')
                    ->on('employees')
                    ->cascadeOnDelete();

                // Satu nama mesin boleh dipakai beberapa karyawan pada periode
                // berbeda; importer akan memilih berdasarkan kontrak yang berlaku.
                $table->unique(
                    ['normalized_name', 'employee_id'],
                    'fp_name_map_name_employee_uq'
                );
                $table->index('normalized_name', 'fp_name_map_name_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fingerprint_name_mappings');

        if (Schema::hasColumn('fingerprint_logs', 'fingerprint_name')) {
            Schema::table('fingerprint_logs', function (Blueprint $table): void {
                $table->dropColumn('fingerprint_name');
            });
        }
    }
};
