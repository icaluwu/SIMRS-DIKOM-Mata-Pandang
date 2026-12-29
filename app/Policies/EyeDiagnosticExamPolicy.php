<?php

namespace App\Policies;

use App\Models\EyeDiagnosticExam;
use Illuminate\Contracts\Auth\Authenticatable;

class EyeDiagnosticExamPolicy
{
    public function view(Authenticatable $user, EyeDiagnosticExam $exam): bool
    {
        return true; // semua user terautentikasi boleh melihat antrean
    }

    public function verify(Authenticatable $user, EyeDiagnosticExam $exam): bool
    {
        $roles = (array) config('eye.verify_roles', ['doctor', 'dokter']);
        $hasRole = method_exists($user, 'hasAnyRole')
            ? $user->hasAnyRole($roles)
            : in_array($user->getAttribute('role'), $roles, true);

        return $hasRole && ! $exam->isVerified();
    }
}
