<?php

namespace App\Http\Controllers\Api;

use App\Enums\ExamStatus;
use App\Jobs\ProcessEyeScanJob;
use App\Models\EyeDiagnosticExam;
use App\Models\MedicalDevice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EyeIngestController
{
    /**
     * POST /api/eye-scans/ingest
     * Menerima file dari watcher Windows 11 (HEYEX / Virtual PDF Printer Zeiss) maupun upload manual.
     */
    public function receive(Request $request): JsonResponse
    {
        $this->authoriseConnector($request);

        $data = $request->validate([
            'device' => ['required_without:device_id', 'string', 'exists:medical_devices,schema_driver'],
            'device_id' => ['required_without:device', 'integer', 'exists:medical_devices,id'],
            'file' => [
                'required', 'file', 'max:'.config('eye.max_upload_kb', 20480),
                'mimes:pdf,jpg,jpeg,png,txt',
            ],
            'patient_mrn' => ['nullable', 'string', 'max:32'],
            'exam_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $device = isset($data['device_id'])
            ? MedicalDevice::findOrFail($data['device_id'])
            : MedicalDevice::where('schema_driver', $data['device'])->where('is_active', true)->firstOrFail();

        if (! $device->is_active) {
            throw ValidationException::withMessages(['device' => 'Perangkat tidak aktif.']);
        }

        $file = $request->file('file');
        $hash = hash_file('sha256', $file->getRealPath());

        if ($existing = EyeDiagnosticExam::where('file_hash', $hash)->first()) {
            return $this->accepted($existing, duplicate: true, status: 200);
        }

        $disk = config('eye.disk', 'local');
        $path = $file->storeAs(
            'eye-reports/'.now()->format('Y/m'),
            (Str::uuid()->toString()).'.'.$file->extension(),
            $disk,
        );

        try {
            $exam = DB::transaction(function () use ($device, $data, $path, $hash) {
                return EyeDiagnosticExam::create([
                    'medical_device_id' => $device->id,
                    'modality_type' => $device->modality_type,
                    'laterality' => 'OU',
                    'patient_mrn' => $data['patient_mrn'] ?? null,
                    'exam_at' => $data['exam_at'] ?? now(),
                    'report_file_path' => $path,
                    'file_hash' => $hash,
                    'technician_notes' => $data['notes'] ?? null,
                    'status' => ExamStatus::Draft,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Dua request identik bersamaan: unique index file_hash menentukan pemenang.
            Storage::disk($disk)->delete($path);
            $existing = EyeDiagnosticExam::where('file_hash', $hash)->first();
            if (! $existing) {
                throw $e;
            }

            return $this->accepted($existing, duplicate: true, status: 200);
        }

        ProcessEyeScanJob::dispatch($exam->id)->afterCommit();

        return $this->accepted($exam, duplicate: false, status: 202);
    }

    private function authoriseConnector(Request $request): void
    {
        $expected = (string) config('eye.connector_token');
        $given = (string) $request->bearerToken();

        // Token kosong di config = endpoint ditolak; cegah bypass wireshark-style empty match.
        abort_if($expected === '' || ! hash_equals($expected, $given), 401, 'Token konektor tidak valid.');
    }

    private function accepted(EyeDiagnosticExam $exam, bool $duplicate, int $status): JsonResponse
    {
        return response()->json([
            'id' => $exam->id,
            'status' => $exam->status->value,
            'parsed' => $exam->parsed_at !== null,
            'duplicate' => $duplicate,
            'message' => $duplicate ? 'File sudah pernah diterima.' : 'File diterima, parsing dijadwalkan.',
        ], $status);
    }
}
