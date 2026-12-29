<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eye_diagnostic_exams', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('encounter_id')->nullable();
            $table->foreignId('medical_device_id')->constrained('medical_devices')->restrictOnDelete();
            $table->string('modality_type', 32);
            $table->string('laterality', 2)->default('OU');
            $table->string('patient_mrn', 32)->nullable();
            $table->string('patient_name', 120)->nullable();
            $table->dateTime('exam_at')->nullable();
            $table->string('classification_od', 16)->nullable();
            $table->string('classification_os', 16)->nullable();
            $table->boolean('is_low_reliability')->default(false);
            $table->json('metrics_od')->nullable();
            $table->json('metrics_os')->nullable();
            $table->json('asymmetry_data')->nullable();
            $table->string('report_file_path');
            $table->char('file_hash', 64)->nullable()->unique();
            $table->text('technician_notes')->nullable();
            $table->text('doctor_interpretation')->nullable();
            $table->string('status', 24)->default('draft');
            $table->timestamp('parsed_at')->nullable();
            $table->text('parse_error')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            // FK kondisional: modul standalone boleh berjalan tanpa tabel pasien/encounter SIMRS.
            if (Schema::hasTable('patients')) {
                $table->foreign('patient_id')->references('id')->on('patients')->nullOnDelete();
            }
            if (Schema::hasTable('encounters')) {
                $table->foreign('encounter_id')->references('id')->on('encounters')->nullOnDelete();
            }
            if (Schema::hasTable('users')) {
                $table->foreign('verified_by')->references('id')->on('users')->nullOnDelete();
            }

            $table->index(['status', 'exam_at']);
            $table->index(['modality_type', 'exam_at']);
            $table->index(['patient_mrn', 'exam_at']);
            $table->index('is_low_reliability');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eye_diagnostic_exams');
    }
};
