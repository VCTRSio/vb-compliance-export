<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Models\Membership;

/**
 * The §314.4(c)(1) access-control exhibit: who currently holds which role in this
 * tenant.
 *
 * ARCHITECTURAL CONTRACT: the only file permitted to import App\Models\Membership,
 * on the same basis as AuditEventReader's AuditEvent import. Concentrating the import
 * here keeps a later retrofit onto a real core read seam a one-file change.
 *
 * This is a POINT-IN-TIME SNAPSHOT, NOT A HISTORY. The memberships table carries no
 * change log -- it has created_at/updated_at and nothing else -- so role churn over the
 * reporting period is not reconstructable, and a role granted and revoked inside the
 * range leaves no trace here at all. That caveat travels with the family from
 * CoverageReporter::ACCESS_CONTROLS_CAVEAT rather than being restated per row.
 *
 * permission_overrides_json is reported as a BOOLEAN PRESENCE FLAG, NEVER AS CONTENT.
 * Whether overrides exist is the access-control fact a regulator needs -- it says this
 * principal's authority is not fully described by their role. The specific grant list
 * is configuration detail: it names internal permission keys, changes with every
 * release, and is of no evidentiary value, so it does not belong in an export.
 */
final class MembershipRosterReader
{
    /**
     * @return array<int, array{user_id: string, role_key: string, status: string, invited_by: string|null, granted_at: string|null, has_permission_overrides: bool}>
     */
    public function roster(string $tenantType, string $tenantId): array
    {
        return Membership::query()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            // Grouped by role so a reviewer reads the privileged rows together, then
            // oldest-first within a role. created_at is NOT NULL with a now() default,
            // so the secondary key is always present.
            ->orderBy('role_key')
            ->orderBy('created_at')
            ->get()
            ->map(static fn (Membership $m): array => [
                'user_id' => (string) $m->user_id,
                'role_key' => (string) $m->role_key,
                'status' => (string) $m->status,
                'invited_by' => $m->invited_by === null ? null : (string) $m->invited_by,
                // The grant instant, as close as this table gets to one.
                'granted_at' => $m->created_at?->toIso8601String(),
                // Presence, not content -- see the class docblock. `! empty()` and not
                // `!== null`: the column is cast to array, and an override record
                // stored as `[]` or `{}` grants nothing and must not read as though it
                // does.
                'has_permission_overrides' => ! empty($m->permission_overrides_json),
            ])
            ->all();
    }
}
