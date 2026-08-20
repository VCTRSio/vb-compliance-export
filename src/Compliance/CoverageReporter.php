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
 * The four states exist because "no rows for this family" is ambiguous, and the
 * readings mean opposite things to a regulator:
 *   populated              -- rows found in range.
 *   empty_source_present   -- the source is installed; nothing happened in range.
 *   source_not_installed   -- nothing that would populate this family exists here.
 *   excluded_by_filter     -- the export scope could not have produced a row here,
 *                             so this section evidences nothing either way.
 */
final class CoverageReporter
{
    public const STATE_POPULATED = 'populated';

    public const STATE_EMPTY_SOURCE_PRESENT = 'empty_source_present';

    public const STATE_SOURCE_NOT_INSTALLED = 'source_not_installed';

    public const STATE_EXCLUDED_BY_FILTER = 'excluded_by_filter';

    /**
     * Which INSTALLED tables actually feed each family, for the coverage probe.
     *
     * Deliberately NOT ControlFamilyMap::overrideTables(). That answers "which tables
     * route TO this family", which is a different question from "what source FEEDS
     * this family", and using it produced two wrong answers:
     *
     *  - sensitive_data_access has no override tables, so it short-circuited to
     *    "source installed, nothing happened" -- but its ONLY writer platform-wide is
     *    staff-hub's viewEmployeePII (EmployeeController:236 and :275). On a host
     *    without staff-hub the highest-stakes family asserted a source it never checked.
     *  - staff_hub_training_records is NEVER in AuditableRegistry: its rows come from a
     *    hand-written AuditEvent::create in TrainingRecordController, not from
     *    AuditObserver. Probing it returned a false "not instrumented" -- the direction
     *    that conveniently excuses a dealer with no training records.
     *
     * So each family names the tables whose PRESENCE IN THE REGISTRY is evidence its
     * source is installed. A family absent from this map is action-derived: auditing
     * itself is its source and it is always instrumented.
     *
     * @var array<string, array<int, string>>
     */
    private const SOURCE_PROBE_TABLES = [
        // Deliberately probes staff_hub_employees ALONE, and deliberately NOT `customers`.
        //
        // From host v1.0.0-rc.6 core's CustomerDirectory is a second instrumented reader for
        // this family, which looks like an undercount here. Two reasons it is not:
        //   1. `staff_hub_employees` ships in the frozen baseline dump and staff-hub is a
        //      monorepo, enabled-by-default plugin -- so every host has this table and the
        //      probe already answers source_present. The gap is unreachable in practice.
        //   2. Probing `customers` would be WRONG anyway: that table has shipped since rc2
        //      but is only instrumented from rc6, so its presence would over-claim coverage
        //      on every earlier host -- and over-claiming is the worse error in a compliance
        //      document, exactly as reachableUnderFilters() argues for a false "excluded".
        ControlFamilyMap::SENSITIVE_DATA_ACCESS => ['staff_hub_employees'],
        ControlFamilyMap::PERSONNEL_TRAINING => [
            'staff_hub_employees',   // proxy for staff-hub, which writes training rows
            'training_modules',
            'oem_cert_staff_certifications',
            'oem_cert_requirements',
        ],
        ControlFamilyMap::SERVICE_PROVIDER_OVERSIGHT => [
            'vendor_profiles',
            'vendor_documents',
            'vendor_credentials',
            'vendor_onboarding', // not registered today; kept in step with TABLE_OVERRIDES
            'partner_hub_rooms',
            'partner_hub_action_items',
            'partner_hub_releases',
        ],
    ];

    private const ACTIVITY_CAVEAT = 'Activity monitoring covers record mutations across most '
        .'audited resources, plus employee-PII view events where the staff-hub plugin is '
        .'installed. It does not cover authentication (no login trail exists), network or '
        .'session origin (no IP or user-agent is recorded), or changes to customer records '
        .'(the customers table itself is not audited, though customer-PII *reads* through '
        .'the core customer directory are recorded on host v1.0.0-rc.6 and later, and appear '
        .'under Sensitive Data Access). Some high-volume writers deliberately '
        .'suppress their own audit rows -- the activity feed and the gamification ledger -- '
        .'so their primary writes are absent from this count.';

    private const SENSITIVE_ACCESS_CAVEAT = 'The platform records two kinds of read: '
        .'employee-PII views in the staff-hub plugin, and customer-PII views through the '
        .'core customer directory (host v1.0.0-rc.6 and later). Reads other than these two '
        .'are not recorded in the audit log, so none other appears here. The platform does '
        .'keep some read records outside the audit log -- an inventory bulk-export log, for '
        .'one -- which this export does not draw on.';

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
        .'compliance, product, safety and custom training, plus the generic '
        .'platform_training value written by the automated path described below. They are not specifically '
        .'information-security awareness training, and the platform records no field '
        .'distinguishing which is which. Staff-hub training records are audited only when '
        .'entered through the staff-hub screen, and even then only on creation: a later '
        .'edit, including a change of completion date, produces no audit event. A '
        .'completion recorded automatically by the training module writes NO audit event '
        .'at all, and because it upserts, a second completion silently rewrites the '
        .'first. This section therefore evidences neither that every training record was '
        .'entered nor that any has remained unaltered. The other sources in this family '
        .'-- training modules and OEM certifications -- do audit their updates.';

    /** @var array<int, array{citation: string, subject: string, reason: string}> */
    private const NOT_EVIDENCEABLE = [
        ['citation' => '§314.4(a)', 'subject' => 'Qualified individual',
            'reason' => 'A governance appointment; not represented as platform data.'],
        ['citation' => '§314.4(b)', 'subject' => 'Risk assessment',
            'reason' => 'A written assessment held outside the platform.'],
        ['citation' => '§314.4(c)(2)', 'subject' => 'Data inventory and mapping',
            'reason' => 'The platform holds partial data-source and field-lineage '
                .'catalogues, but no data inventory scoped to customer information, and '
                .'none of it is exported here.'],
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
        'No authentication trail is produced by this application. It writes no login, '
            .'logout or failed sign-in record, and none appears in the audit log.',
        'No network or session origin is recorded by this application: no IP address '
            .'and no user agent. The audit table has ip_address and user_agent columns, '
            .'but this application never writes them.',
        'Customer records are not audited. Access to and modification of the customers '
            .'table produces no audit events.',
        'Scheduled background maintenance is invisible. Automated retention purges, timeline '
            .'auto-archiving and context-hub scheduled jobs are examples, not an exhaustive '
            .'list: they mutate audited tables through the '
            .'query builder, which fires no model events and therefore writes no audit row, '
            .'so none of that activity appears in this export.',
        'Impersonation is not recorded by this application. The audit table has '
            .'is_impersonated and impersonated_by columns, but this application never '
            .'writes them, so this export cannot show whether an action was performed '
            .'by an administrator acting as another user.',
    ];

    /**
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, is_soft_removal: bool, total: int}>  $aggregate
     * @param  array<int, string>|null  $installedTables  test seam; defaults to the live registry
     * @return array{families: array<int, array{key: string, label: string, citation: string, state: string, count: int, caveat: string|null, crossCut: bool}>, notEvidenceable: array<int, array{citation: string, subject: string, reason: string}>, platformGaps: array<int, string>}
     */
    public function report(
        array $aggregate,
        ?array $installedTables = null,
        ?ExportFilters $filters = null,
    ): array {
        $counts = [];
        foreach ($aggregate as $row) {
            $family = ControlFamilyMap::familyFor(
                $row['resource_type'],
                $row['action'],
                // NOT defaulted. Live aggregate() rows always carry the flag, so a
                // default could only fire off the live path -- and it would silently
                // misfile every soft removal as change management, the exact
                // distinction this plugin exists to draw. A loud failure is the safer
                // one for a legal artifact; fixtures must supply the key.
                $row['is_soft_removal'],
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
                'state' => $this->stateFor($key, $count, $installedTables, $filters),
                // crossCut marks a count that is NOT a disjoint subset of the event
                // total, so a reader summing the column does not double-count.
                // activity_monitoring sums every other family; access_controls counts
                // PEOPLE, not events, once Task 7 writes the roster size into it.
                'crossCut' => in_array($key, [
                    ControlFamilyMap::ACTIVITY_MONITORING,
                    ControlFamilyMap::ACCESS_CONTROLS,
                ], true),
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
    private function stateFor(
        string $family,
        int $count,
        ?array $installedTables,
        ?ExportFilters $filters,
    ): string {
        if ($count > 0) {
            return self::STATE_POPULATED;
        }

        // Exclusion is not absence. An operator exporting with actions=[create,update]
        // would otherwise make secure_disposal read "the source is installed and
        // nothing happened in range" under 314.4(c)(6) -- for deletions that DID
        // happen and were filtered out. Checked before the source probe, because a
        // family the scope could not have populated says nothing about its source.
        if ($filters !== null && ! $this->reachableUnderFilters($family, $filters)) {
            return self::STATE_EXCLUDED_BY_FILTER;
        }

        $required = self::SOURCE_PROBE_TABLES[$family] ?? [];

        // A family with no probe tables is action-derived: auditing itself is its
        // source, so it is always instrumented.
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
     * Could the active scope have produced a row in this family at all?
     *
     * Conservative: only reports unreachable when the filter DEMONSTRABLY excludes the
     * family. A false "excluded" would hide a genuine gap, which is the worse error.
     */
    private function reachableUnderFilters(string $family, ExportFilters $filters): bool
    {
        // THE TWO NON-ROW FAMILIES ARE ANSWERED FIRST, BEFORE THE MEMBERSHIP TEST.
        //
        // Ordering is load-bearing, not style. ExportFilters rejects both of these as
        // filter VALUES (familyFor() can never return either, so filtering on one
        // emptied the aggregate by construction) -- which means neither can ever appear
        // in $filters->families, and a plain membership test therefore answers "not
        // listed, so excluded" for both under ANY families filter. That is the same
        // false exclusion the action-filter bug produced, just reached from the other
        // side, and a false exclusion hides a genuine gap: the worse of the two errors.
        //
        // Access controls is a memberships SNAPSHOT, not an event stream, so neither an
        // action nor a family filter narrows it. Marking it excluded would also
        // contradict Task 7, which overwrites the row with the roster size -- a non-zero
        // count sitting beside a state saying the scope excluded it.
        if ($family === ControlFamilyMap::ACCESS_CONTROLS) {
            return true;
        }

        // Activity monitoring is a CROSS-CUT: familyFor() never returns it, but its
        // count sums every admitted row. Asking "can familyFor() return it?" answered
        // no under any action filter, so it reported excluded_by_filter while
        // create/update rows were feeding its count. It is reachable whenever ANY row
        // family is -- and delegating to those row families applies both the action and
        // the family filter correctly, which a membership test on the cross-cut's own
        // key cannot do.
        if ($family === ControlFamilyMap::ACTIVITY_MONITORING) {
            foreach (ControlFamilyMap::rowFamilies() as $rowFamily) {
                if ($this->reachableUnderFilters($rowFamily, $filters)) {
                    return true;
                }
            }

            return false;
        }

        if ($filters->families !== [] && ! in_array($family, $filters->families, true)) {
            return false;
        }

        if ($filters->actions === [] && $filters->resourceTypes === []) {
            return true;
        }

        // All three row-narrowing dimensions must be considered together. An earlier
        // revision checked families and actions but not resourceTypes, which reproduced
        // the very wrong this state exists to prevent: exporting with
        // resourceTypes=['inventory_vehicles'] on a host running staff-hub and the
        // vendor plugins reported personnel_training and service_provider_oversight as
        // "the source is installed and nothing happened in range" under 314.4(e) and
        // (f) -- for a scope that could not have returned one of their rows.
        //
        // Candidate resource types: the operator's list if they gave one, otherwise
        // null (the action-derived default) plus this family's override tables.
        $candidates = $filters->resourceTypes !== []
            ? $filters->resourceTypes
            : array_merge([null], ControlFamilyMap::overrideTables($family));

        // An empty actions filter means "any action the platform emits".
        $actions = $filters->actions !== []
            ? $filters->actions
            : ['create', 'update', 'delete', 'read', 'training.record'];

        foreach ($actions as $action) {
            foreach ([true, false] as $isSoftRemoval) {
                foreach ($candidates as $table) {
                    if (ControlFamilyMap::familyFor($table, $action, $isSoftRemoval) === $family) {
                        return true;
                    }
                }
            }
        }

        return false;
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
