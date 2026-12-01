<?php

namespace App\Actions\Security;

use App\Models\SecurityAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RecordSecurityAuditEventAction
{
    /**
     * ثبت رویداد بدون ذخیره داده‌های حساس فرم، رمز عبور یا توکن‌ها.
     */
    public function handle(
        string $event,
        ?Model $subject = null,
        array $metadata = []
    ): void {
        // Isolated tests may intentionally omit the audit schema. Outside tests,
        // missing audit storage is a security failure and must not silently allow
        // the observed operation to commit without its audit event.
        if (!Schema::hasTable('security_audit_logs')) {
            if (app()->environment('testing')) {
                return;
            }

            throw new RuntimeException('Security audit storage is unavailable.');
        }

        $safeMetadata = array_intersect_key($metadata, array_flip([
            'role',
            'is_active',
            'doctor_id',
            'clinic_count',
            'permission_count',
            'restored',
            'sessions_revoked',
            'role_changed',
            'status_changed',
            'password_changed',
            'reconciliation_status',
            'changed_fields',
            'program_id',
            'scenario_id',
            'inventory_item_id',
        ]));

        SecurityAuditLog::create([
            'actor_id' => Auth::guard('web')->id(),
            'event' => $event,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'metadata' => $safeMetadata ?: null,
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 500),
        ]);
    }
}
