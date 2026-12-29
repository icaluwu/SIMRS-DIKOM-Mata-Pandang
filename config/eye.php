<?php

return [
    // Token Bearer statis untuk watcher/upload. Ganti dengan Sanctum di repo penuh.
    'connector_token' => env('EYE_CONNECTOR_TOKEN'),

    'disk' => env('EYE_DISK', 'local'),

    'max_upload_kb' => 20 * 1024,

    // Pencocokan No. RM ke tabel pasien SIMRS. Biarkan model null di standalone.
    'patient' => [
        'model' => env('EYE_PATIENT_MODEL'),
        'mrn_column' => env('EYE_PATIENT_MRN_COLUMN', 'mrn'),
        'name_column' => env('EYE_PATIENT_NAME_COLUMN', 'name'),
    ],

    'verify_roles' => ['doctor', 'dokter'],

    'oct' => [
        'min_quality_score' => (int) env('EYE_OCT_MIN_QUALITY', 15),
    ],

    'hfa' => [
        'fixation_losses_max_pct' => (float) env('EYE_HFA_FL_MAX', 20),
        'false_pos_max_pct' => (float) env('EYE_HFA_FP_MAX', 15),
        'false_neg_max_pct' => (float) env('EYE_HFA_FN_MAX', 33),
    ],
];
