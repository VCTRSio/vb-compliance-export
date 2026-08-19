<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Audit\AuditableRegistry;

/**
 * Builds the COVERAGE section: what this artifact does and does not evidence.
 *
 * This is the feature that makes the export honest rather than misleading, so it is
 * generated from the live host rather than written as prose a dealer could outrun.
 *
 * The three states exist because "no rows for this family" is ambiguous, and the two
 * readings mean opposite things to a regulator:
 *   populated              -- rows found in range.
 *   empty_source_present   -- the source is installed; nothing happened in range.
 *   source_not_installed   -- nothing that would populate this family exists here.
 */
final class CoverageReporter
{
    public const STATE_POPULATED = 'populated';

    public const STATE_EMPTY_SOURCE_PRESENT = 'empty_source_present';

    public const STATE_SOURCE_NOT_INSTALLED = 'source_not_installed';

    private const ACTIVITY_CAVEAT = 'Activity monitoring covers record mutations across '
        .'audited resources, plus employee-PII view events where the staff-hub plugin is '
        .'installed. It does not cover authentication (no login trail exists), network or '
        .'session origin (no IP or user-agent is recorded), or access to customer records '
        .'(the customers table is not audited).';

    private const SENSITIVE_ACCESS_CAVEAT = 'The platform records exactly one kind of read: '
        .'employee-PII views in the staff-hub plugin. No other read access is logged anywhere.';

    private const ACCESS_CONTROLS_CAVEAT = 'A point-in-time roster of current role '
        .'assignments, not an event history. Role changes over the reporting period are not '
        .'reconstructable, and no authentication activity is recorded.';

    private const RECORD_REMOVAL_CAVEAT = 'Records withdrawn from service but NOT destroyed: '
        .'the data remains present and restorable. This is the platform\'s primary removal '
        .'mechanism and it is recorded as an ordinary update, so it is reported separately '
        .'from secure disposal rather than counted as disposal under 314.4(c)(6).';

    private const SECURE_DISPOSAL_CAVEAT = 'Destructions only -- rows actually removed. '
        .'Records withdrawn via soft delete are reported under Record removal (retained). '
        .'Scheduled retention purges that run through the query builder emit no audit event '
        .'and therefore do not appear here at all.';

    private const PERSONNEL_CAVEAT = 'Training records cover onboarding, OEM certification, '
        .'compliance, product and safety training. They are not specifically '
        .'information-security awareness training, and the platform records no field '
        .'distinguishing which is which.';

    /** @var array<int, array{citation: string, subject: string, reason: string}> */
    private const NOT_EVIDENCEABLE = [
        ['citation' => '§314.4(a)', 'subject' => 'Qualified individual',
            'reason' => 'A governance appointment; not represented as platform data.'],
        ['citation' => '§314.4(b)', 'subject' => 'Risk assessment',
            'reason' => 'A written assessment held outside the platform.'],
        ['citation' => '§314.4(c)(2)', 'subject' => 'Data inventory and mapping',
            'reason' => 'No data-map registry exists in the platform.'],
        ['citation' => '§314.4(c)(3)', 'subject' => 'Encryption',
            'reason' => 'A deployment configuration property, not an event stream.'],
        ['citation' => '§314.4(c)(4)', 'subject' => 'Secure development practices',
            'reason' => 'Evidenced by engineering process records, not platform data.'],
        ['citation' => '§314.4(c)(5)', 'subject' => 'Multi-factor authentication',
            'reason' => 'No authentication events are recorded, so MFA cannot be evidenced.'],
        ['citation' => '§314.4(d)', 'subject' => 'Monitoring and testing',
            'reason' => 'No penetration-test or vulnerability-assessment records are held here.'],
        ['citation' => '§314.4(g)', 'subject' => 'Programme evaluation and adjustment',
            'reason' => 'A governance activity held outside the platform.'],
        ['citation' => '§314.4(h)', 'subject' => 'Incident response plan',
            'reason' => 'A written plan held outside the platform.'],
        ['citation' => '§314.4(i)', 'subject' => 'Annual report to the board',
            'reason' => 'A governance deliverable held outside the platform.'],
    ];

    /** @var array<int, string> */
    private const PLATFORM_GAPS = [
        'No authentication trail exists. Logins, logouts and failed sign-in attempts are '
            .'not recorded anywhere in the platform.',
        'No network or session origin is recorded: no IP address and no user agent. '
            .'The audit table has ip_address and user_agent columns, but nothing writes '
            .'them, so they are always empty.',
        'Customer records are not audited. Access to and modification of the customers '
            .'table produces no audit events.',
        'Scheduled retention enforcement is invisible. Retention purges delete through the '
            .'query builder, which fires no model events and therefore writes no audit row, '
            .'so no evidence of retention enforcement appears in this export.',
    ];

    /**
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, is_soft_removal?: bool, total: int}>  $aggregate
     * @param  array<int, string>|null  $installedTables  test seam; defaults to the live registry
     * @return array{families: array<int, array{key: string, label: string, citation: string, state: string, count: int, caveat: string|null}>, notEvidenceable: array<int, array{citation: string, subject: string, reason: string}>, platformGaps: array<int, string>}
     */
    public function report(array $aggregate, ?array $installedTables = null): array
    {
        $counts = [];
        foreach ($aggregate as $row) {
            $family = ControlFamilyMap::familyFor(
                $row['resource_type'],
                $row['action'],
                // AuditEventReader::aggregate() always supplies this flag. The default
                // keeps a hand-built or trimmed row from becoming a fatal ErrorException
                // here, and false is the safe reading: an unflagged row is not a removal.
                $row['is_soft_removal'] ?? false,
            );
            $counts[$family] = ($counts[$family] ?? 0) + $row['total'];
        }

        // Activity monitoring is a derived cross-cut over every mutation, not a bucket
        // rows land in, so its count is the total rather than a per-family tally.
        $counts[ControlFamilyMap::ACTIVITY_MONITORING] = array_sum(
            array_map(static fn (array $r): int => $r['total'], $aggregate),
        );

        $families = [];
        foreach (ControlFamilyMap::families() as $key) {
            $count = $counts[$key] ?? 0;

            $families[] = [
                'key' => $key,
                'label' => ControlFamilyMap::label($key),
                'citation' => ControlFamilyMap::citation($key),
                'state' => $this->stateFor($key, $count, $installedTables),
                'count' => $count,
                'caveat' => $this->caveatFor($key),
            ];
        }

        return [
            'families' => $families,
            'notEvidenceable' => self::NOT_EVIDENCEABLE,
            'platformGaps' => self::PLATFORM_GAPS,
        ];
    }

    /**
     * @param  array<int, string>|null  $installedTables
     */
    private function stateFor(string $family, int $count, ?array $installedTables): string
    {
        if ($count > 0) {
            return self::STATE_POPULATED;
        }

        $required = ControlFamilyMap::overrideTables($family);

        // Families with no override tables (change management, disposal, activity
        // monitoring, unclassified) are action-derived: auditing itself is their
        // source, so they are always instrumented.
        if ($required === []) {
            return self::STATE_EMPTY_SOURCE_PRESENT;
        }

        foreach ($required as $table) {
            if ($this->tableInstalled($table, $installedTables)) {
                return self::STATE_EMPTY_SOURCE_PRESENT;
            }
        }

        return self::STATE_SOURCE_NOT_INSTALLED;
    }

    /**
     * @param  array<int, string>|null  $installedTables
     */
    private function tableInstalled(string $table, ?array $installedTables): bool
    {
        if ($installedTables !== null) {
            return in_array($table, $installedTables, true);
        }

        // AuditableRegistry is populated eagerly by plugin ServiceProviders, so an
        // absent table means the owning plugin is not installed or not enabled here.
        // A standalone harness may run with siblings disabled; that reports
        // source_not_installed, which is accurate for that host, and never throws.
        return AuditableRegistry::hasTable($table);
    }

    private function caveatFor(string $family): ?string
    {
        return match ($family) {
            ControlFamilyMap::ACTIVITY_MONITORING => self::ACTIVITY_CAVEAT,
            ControlFamilyMap::SENSITIVE_DATA_ACCESS => self::SENSITIVE_ACCESS_CAVEAT,
            ControlFamilyMap::ACCESS_CONTROLS => self::ACCESS_CONTROLS_CAVEAT,
            ControlFamilyMap::RECORD_REMOVAL => self::RECORD_REMOVAL_CAVEAT,
            ControlFamilyMap::SECURE_DISPOSAL => self::SECURE_DISPOSAL_CAVEAT,
            ControlFamilyMap::PERSONNEL_TRAINING => self::PERSONNEL_CAVEAT,
            default => null,
        };
    }
}
