<?php

namespace App\Http\Controllers;

use App\Enums\ExamStatus;
use App\Models\EyeDiagnosticExam;
use App\Services\EyeParserRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EyeDiagnosticExamController
{
    public function __construct(private readonly EyeParserRegistry $registry) {}

    /** Daftar antrean scan + filter modality/status/tanggal/pencarian. */
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'modality_type' => ['nullable', Rule::enum(\App\Enums\EyeModality::class)],
            'status' => ['nullable', Rule::enum(ExamStatus::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:64'],
            'attention' => ['nullable', 'boolean'],
        ]);

        $exams = EyeDiagnosticExam::with('device')
            ->when($filters['modality_type'] ?? null, fn ($q, $v) => $q->where('modality_type', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('exam_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('exam_at', '<=', $v.' 23:59:59'))
            ->when($filters['attention'] ?? null, fn ($q) => $q->where(
                fn ($q) => $q->where('is_low_reliability', true)->orWhereIn('status', [ExamStatus::NeedsReview, ExamStatus::Failed])
            ))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(
                fn ($q) => $q->where('patient_mrn', 'like', "%{$v}%")->orWhere('patient_name', 'like', "%{$v}%")
            ))
            ->orderByDesc('exam_at')
            ->paginate(20)
            ->withQueryString();

        $counts = EyeDiagnosticExam::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('eye-exams.index', compact('exams', 'counts', 'filters'));
    }

    /** Side-by-side viewer: dokumen asli kiri, form autofill kanan. */
    public function show(EyeDiagnosticExam $exam): View
    {
        Gate::authorize('view', $exam);
        $exam->load('device', 'verifier');

        $parser = $this->registry->for($exam->device->schema_driver);

        return view('eye-exams.show', [
            'exam' => $exam,
            'fields' => $parser->fields(),
            'warnings' => $this->warnings($exam),
            'asymmetry' => $exam->asymmetry_data ?? [],
            'reportUrl' => $this->signedReportUrl($exam),
        ]);
    }

    /** Stream file laporan privat (hanya lewat URL bertanda tangan). */
    public function report(EyeDiagnosticExam $exam): StreamedResponse
    {
        abort_unless(request()->hasValidSignature(), 403);
        abort_unless(Storage::disk(config('eye.disk', 'local'))->exists($exam->report_file_path), 404);

        return Storage::disk(config('eye.disk', 'local'))->response($exam->report_file_path);
    }

    /** Koreksi draft: metrik per field dinamis + klasifikasi + interpretasi + catatan. */
    public function update(Request $request, EyeDiagnosticExam $exam): RedirectResponse
    {
        Gate::authorize('view', $exam);
        if ($exam->isVerified()) {
            throw ValidationException::withMessages(['status' => 'Data terverifikasi tidak dapat diubah.']);
        }
        if ($exam->parsed_at === null) {
            throw ValidationException::withMessages(['status' => 'Parsing masih berjalan.']);
        }

        $parser = $this->registry->for($exam->device->schema_driver);
        $rules = [
            'classification_od' => ['nullable', Rule::in(['normal', 'borderline', 'outside'])],
            'classification_os' => ['nullable', Rule::in(['normal', 'borderline', 'outside'])],
            'doctor_interpretation' => ['nullable', 'string', 'max:5000'],
            'technician_notes' => ['nullable', 'string', 'max:2000'],
        ];
        foreach ($parser->fields() as $field) {
            $rules["metrics_od.{$field['path']}"] = [$field['type'] === 'bool' ? 'boolean' : ($field['type'] === 'string' ? 'nullable|string|max:120' : 'nullable|numeric')];
            $rules["metrics_os.{$field['path']}"] = $rules["metrics_od.{$field['path']}"];
        }

        $validated = $request->validate($rules);

        $od = $exam->metrics_od ?? [];
        $os = $exam->metrics_os ?? [];
        foreach ($parser->fields() as $field) {
            if ($request->exists("metrics_od.{$field['path']}")) {
                Arr::set($od, $field['path'], $request->input("metrics_od.{$field['path']}"));
            }
            if ($request->exists("metrics_os.{$field['path']}")) {
                Arr::set($os, $field['path'], $request->input("metrics_os.{$field['path']}"));
            }
        }

        $exam->fill([
            'metrics_od' => $od,
            'metrics_os' => $os,
            'classification_od' => $validated['classification_od'] ?? $exam->classification_od,
            'classification_os' => $validated['classification_os'] ?? $exam->classification_os,
            'doctor_interpretation' => $validated['doctor_interpretation'] ?? $exam->doctor_interpretation,
            'technician_notes' => $validated['technician_notes'] ?? $exam->technician_notes,
        ])->save();

        return back()->with('status', 'Koreksi draft disimpan.');
    }

    /** Validasi dokter. Final dan terkunci. */
    public function verify(Request $request, EyeDiagnosticExam $exam): RedirectResponse
    {
        Gate::authorize('verify', $exam);

        $validated = $request->validate([
            'doctor_interpretation' => ['nullable', 'string', 'max:5000'],
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ]);

        if ($exam->parsed_at === null || $exam->status === ExamStatus::Failed) {
            throw ValidationException::withMessages(['status' => 'Hasil belum siap diverifikasi.']);
        }
        if ($exam->is_low_reliability && ! ($validated['acknowledge_warnings'] ?? false)) {
            throw ValidationException::withMessages([
                'acknowledge_warnings' => 'Wajib menelaah peringatan reliabilitas sebelum verifikasi.',
            ]);
        }

        DB::transaction(function () use ($exam, $validated): void {
            $locked = EyeDiagnosticExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            if ($locked->isVerified()) {
                throw ValidationException::withMessages(['status' => 'Sudah diverifikasi.']);
            }
            $locked->fill([
                'doctor_interpretation' => $validated['doctor_interpretation'] ?? $locked->doctor_interpretation,
                'status' => ExamStatus::Verified,
                'verified_by' => request()->user()->getAuthIdentifier(),
                'verified_at' => now(),
            ])->save();
        });

        return redirect()->route('eye-exams.show', $exam)->with('status', 'Hasil diverifikasi.');
    }

    /** @return list<string> */
    private function warnings(EyeDiagnosticExam $exam): array
    {
        $warnings = $exam->warnings();
        if ($exam->metrics_od['reliability']['flags'] ?? false) {
            $warnings = [...$warnings, ...$exam->metrics_od['reliability']['flags']];
        }
        if ($exam->metrics_os['reliability']['flags'] ?? false) {
            $warnings = [...$warnings, ...$exam->metrics_os['reliability']['flags']];
        }

        return array_values(array_unique($warnings));
    }

    private function signedReportUrl(EyeDiagnosticExam $exam): string
    {
        return \URL::temporarySignedRoute('eye-exams.report', now()->addMinutes(30), ['exam' => $exam->id]);
    }
}
