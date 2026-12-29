<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MedicalDevice extends Model
{
    protected $fillable = [
        'name', 'modality_type', 'brand', 'model', 'schema_driver', 'ae_title', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function exams(): HasMany
    {
        return $this->hasMany(EyeDiagnosticExam::class);
    }
}
