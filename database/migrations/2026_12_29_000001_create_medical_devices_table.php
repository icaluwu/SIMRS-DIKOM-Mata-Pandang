<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('modality_type', 32)->index();
            $table->string('brand', 64);
            $table->string('model', 64);
            $table->string('schema_driver', 64)->index();
            $table->string('ae_title', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_devices');
    }
};
