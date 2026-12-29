<?php

namespace App\Models;

use App\Enums\ExamStatus;
use App\Enums\EyeModality;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EyeDiagnosticExam extends Model
{
    protected $fillable = [
        'patient_id', 'encounter_id', 'medical_device_id', 'modality_type', 'laterality',
        'patient_mrn', 'patient_name', 'exam_at', 'classification_od', 'classification_os',
        'is_low_reliability', 'metrics_od', 'metrics_os', 'asymmetry_data', 'report_file_path',
        'file_hash', 'technician_notes', 'doctor_interpretation', 'status', 'parsed_at',
        'parse_error', 'verified_by', 'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'modality_type' => EyeModality::class,
            'status' => ExamStatus::class,
            'exam_at' => 'datetime',
            'is_low_reliability' => 'boolean',
            'metrics_od' => 'array',
            'metrics_os' => 'array',
            'asymmetry_data' => 'array',
            'parsed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(MedicalDevice::class, 'medical_device_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', \App\Models\User::class), 'verified_by');
    }

    public function isVerified(): bool
    {
        return $this->status === ExamStatus::Verified;
    }

    /** Semua warning klinis dari kedua mata (khusus OCT) untuk badge UI. */
    public function warnings(): array
    {
        return array_values(array_unique([
            ...($this->metrics_od['warnings'] ?? []),
            ...($this->metrics_os['warnings'] ?? []),
        ]));
    }
}
