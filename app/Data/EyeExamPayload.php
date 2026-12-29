<?php

namespace App\Data;

use App\Enums\EyeModality;

/**
 * Hasil parse satu laporan alat. Netral terhadap UI maupun model Eloquent.
 */
readonly class EyeExamPayload
{
    /**
     * @param  array<string, mixed>|null  $metricsOd
     * @param  array<string, mixed>|null  $metricsOs
     * @param  array<string, mixed>|null  $asymmetryData
     * @param  list<string>  $warnings
     */
    public function __construct(
        public EyeModality $modality,
        public ?string $classificationOd = null,
        public ?string $classificationOs = null,
        public bool $isLowReliability = false,
        public ?array $metricsOd = null,
        public ?array $metricsOs = null,
        public ?array $asymmetryData = null,
        public ?string $laterality = null,
        public ?string $technicianNotes = null,
        public array $warnings = [],
    ) {}
}
