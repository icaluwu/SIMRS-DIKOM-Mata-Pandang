<?php

namespace App\Jobs;

use App\Data\EyeExamPayload;
use App\Enums\ExamStatus;
use App\Models\EyeDiagnosticExam;
use App\Services\EyeParserRegistry;
use App\Services\EyeTextExtractor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessEyeScanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public int $timeout = 120;

    public function __construct(public readonly int $examId) {}

    public function handle(EyeTextExtractor $extractor, EyeParserRegistry $registry): void
    {
        $exam = EyeDiagnosticExam::with('device')->find($this->examId);
        if (! $exam || $exam->parsed_at !== null || $exam->isVerified()) {
            return; // sudah diproses / terverifikasi; idempoten terhadap retry
        }

        try {
            $text = $extractor->extract($exam->report_file_path, config('eye.disk', 'local'));
            $parser = $registry->for($exam->device->schema_driver);
            $payload = $parser->parse($text);

            $this->persist($exam, $payload);
        } catch (Throwable $e) {
            // Kegagalan ekstraksi/parser bersifat permanen untuk file ini: tandai failed, tanpa retry.
            Log::warning('eye_scan.parse_failed', ['exam_id' => $exam->id, 'error' => $e->getMessage()]);
            $exam->forceFill([
                'status' => ExamStatus::Failed,
                'parse_error' => $e->getMessage(),
                'parsed_at' => now(),
            ])->save();
        }
    }

    private function persist(EyeDiagnosticExam $exam, EyeExamPayload $payload): void
    {
        [$patientId, $patientName] = $this->matchPatient($exam->patient_mrn);

        $notes = trim(implode("\n", array_filter([
            $exam->technician_notes,
            $payload->technicianNotes,
        ])));

        $hasNumbers = $this->hasClinicalNumbers($payload);
        $needsReview = $payload->isLowReliability
            || $payload->warnings !== []
            || ! $hasNumbers
            || ($exam->patient_mrn !== null && $patientId === null && config('eye.patient.model') !== null);

        $exam->fill([
            'patient_id' => $patientId,
            'patient_name' => $patientName,
            'laterality' => $payload->laterality ?? $exam->laterality,
            'classification_od' => $payload->classificationOd,
            'classification_os' => $payload->classificationOs,
            'is_low_reliability' => $payload->isLowReliability,
            'metrics_od' => $payload->metricsOd,
            'metrics_os' => $payload->metricsOs,
            'asymmetry_data' => $payload->asymmetryData,
            'technician_notes' => $notes !== '' ? $notes : null,
            'status' => $needsReview ? ExamStatus::NeedsReview : ExamStatus::Draft,
            'parsed_at' => now(),
            'parse_error' => $hasNumbers ? null : 'Tidak ada angka klinis terbaca dari laporan; isi manual.',
        ])->save();
    }

    /** @return array{0: ?int, 1: ?string} */
    private function matchPatient(?string $mrn): array
    {
        $model = config('eye.patient.model');
        if ($mrn === null || $model === null || ! class_exists($model)) {
            return [null, null];
        }

        $patient = $model::where(config('eye.patient.mrn_column', 'mrn'), $mrn)->first();

        return $patient
            ? [$patient->getKey(), $patient->getAttribute(config('eye.patient.name_column', 'name'))]
            : [null, null];
    }

    private function hasClinicalNumbers(EyeExamPayload $payload): bool
    {
        foreach ([$payload->metricsOd, $payload->metricsOs] as $metrics) {
            if ($metrics === null) {
                continue;
            }
            array_walk_recursive($metrics, function ($value) use (&$found): void {
                if (is_numeric($value)) {
                    $found = true;
                }
            });
            if (! empty($found)) {
                return true;
            }
        }

        return false;
    }
}
