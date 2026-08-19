<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Maps a platform audit event onto an FTC Safeguards Rule §314.4 control family.
 *
 * THIS FILE IS REVIEWED DOMAIN CONTENT, NOT PLUMBING. Changing it changes what the
 * exported artifact claims to a regulator. See §4 of the design spec.
 *
 * Resolution order is: table override, then action-derived default. It is deliberately
 * NOT an exhaustive resource_type => family list. An exhaustive list would silently
 * misfile every future plugin's records the day it is installed, and one wrong table
 * name misfiles evidence invisibly. With an action-derived default, a new plugin's
 * record changes land in change management -- which is correct, a record change IS
 * change management -- and `unclassified` keeps its true meaning: an action verb this
 * map does not recognise. Overrides carry only the two families that are about WHAT
 * the record is rather than WHAT HAPPENED to it.
 */
final class ControlFamilyMap
{
    public const CHANGE_MANAGEMENT = 'change_management';
    public const SECURE_DISPOSAL = 'secure_disposal';
    public const RECORD_REMOVAL = 'record_removal';
    public const SENSITIVE_DATA_ACCESS = 'sensitive_data_access';
    public const PERSONNEL_TRAINING = 'personnel_training';
    public const SERVICE_PROVIDER_OVERSIGHT = 'service_provider_oversight';
    public const ACCESS_CONTROLS = 'access_controls';
    public const ACTIVITY_MONITORING = 'activity_monitoring';
    public const UNCLASSIFIED = 'unclassified';

    /**
     * Table names verified by reading the registered models at core f7ad1f7.
     * vendor_onboarding is mapped for future-proofing but is NOT currently in
     * AuditableRegistry, so it emits no rows today.
     *
     * @var array<string, string>
     */
    private const TABLE_OVERRIDES = [
        'staff_hub_training_records' => self::PERSONNEL_TRAINING,
        'training_modules' => self::PERSONNEL_TRAINING,
        'oem_cert_staff_certifications' => self::PERSONNEL_TRAINING,
        'oem_cert_requirements' => self::PERSONNEL_TRAINING,
        'vendor_profiles' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_documents' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_credentials' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_onboarding' => self::SERVICE_PROVIDER_OVERSIGHT,
        // partner-hub is in-tree, enabled by default, and holds the dealer's
        // vendor-relationship records (its room model carries vendor_id/vendor_name).
        // Without these, a default host running partner-hub but not vb-vendor-manager
        // was told "source not installed" for 314.4(f) while every audited
        // vendor-room mutation sat under change management.
        'partner_hub_rooms' => self::SERVICE_PROVIDER_OVERSIGHT,
        'partner_hub_action_items' => self::SERVICE_PROVIDER_OVERSIGHT,
        'partner_hub_releases' => self::SERVICE_PROVIDER_OVERSIGHT,
    ];

    /** @var array<string, array{label: string, citation: string}> */
    private const META = [
        self::CHANGE_MANAGEMENT => [
            'label' => 'Change management',
            'citation' => '§314.4(c)(7)',
        ],
        self::SECURE_DISPOSAL => [
            'label' => 'Secure disposal',
            'citation' => '§314.4(c)(6)',
        ],
        self::RECORD_REMOVAL => [
            'label' => 'Record removal (retained)',
            'citation' => '§314.4(c)(6)',
        ],
        self::ACTIVITY_MONITORING => [
            'label' => 'Authorised user activity monitoring',
            'citation' => '§314.4(c)(8)',
        ],
        self::SENSITIVE_DATA_ACCESS => [
            'label' => 'Sensitive-data access monitoring',
            'citation' => '§314.4(c)(8)',
        ],
        self::ACCESS_CONTROLS => [
            'label' => 'Access controls',
            'citation' => '§314.4(c)(1)',
        ],
        self::PERSONNEL_TRAINING => [
            // Deliberately NOT "security awareness training": StaffHubTrainingRecord's
            // training_type values the staff-hub form allows are onboarding/oem_cert/compliance/product/safety/custom (a controller validation rule, not a column constraint -- StaffDirectory writes 'platform_training'),
            // mostly not infosec training, and this map has no field-level granularity
            // to filter. Claiming security awareness would overclaim to a regulator.
            'label' => 'Personnel and training',
            'citation' => '§314.4(e)',
        ],
        self::SERVICE_PROVIDER_OVERSIGHT => [
            'label' => 'Service provider oversight',
            'citation' => '§314.4(f)',
        ],
        self::UNCLASSIFIED => [
            'label' => 'Unclassified activity',
            'citation' => 'unmapped',
        ],
    ];

    /**
     * The complete set of action values the platform actually emits, established by
     * enumerating every audit writer in core and all external plugins at f7ad1f7.
     * Anything outside this set is a genuinely unrecognised verb.
     *
     * @var array<int, string>
     */
    private const KNOWN_ACTIONS = ['create', 'update', 'delete', 'read', 'training.record'];

    /**
     * Resolve the control family for one audit event.
     *
     * A removal always beats the table override, on the same logic for both kinds: the
     * question a regulator asks is "what was removed and by whom", regardless of which
     * domain owned the record.
     *
     * $isSoftRemoval must be computed by the caller via isSoftRemoval() -- it needs the
     * before/after payloads, which this function deliberately does not take.
     */
    public static function familyFor(
        ?string $resourceType,
        string $action,
        bool $isSoftRemoval = false,
    ): string {
        if ($action === 'delete') {
            return self::SECURE_DISPOSAL;
        }

        if ($action === 'read') {
            return self::SENSITIVE_DATA_ACCESS;
        }

        if (! in_array($action, self::KNOWN_ACTIONS, true)) {
            return self::UNCLASSIFIED;
        }

        // Checked before the override so a withdrawn vendor credential reads as a
        // removal rather than as routine service-provider oversight.
        if ($isSoftRemoval) {
            return self::RECORD_REMOVAL;
        }

        if ($resourceType !== null && isset(self::TABLE_OVERRIDES[$resourceType])) {
            return self::TABLE_OVERRIDES[$resourceType];
        }

        return self::CHANGE_MANAGEMENT;
    }

    /**
     * Did this event withdraw a record from service without destroying it?
     *
     * AdminManageable::softDeleteWithReason() is `update(['deleted_at' => now(), ...])`,
     * so the platform's PRIMARY removal mechanism audits as action='update' and is
     * otherwise indistinguishable from an ordinary edit.
     *
     * Detection reads the PROCEDURE TAG first, but the payload STATE OVERRULES it:
     * a tagged event whose `after` explicitly carries deleted_at => null is refused,
     * because a stale process-static tag would otherwise file a create as a removal.
     * A payload with no deleted_at key cannot contradict the tag, so that still
     * stands. Both orders are NOT equivalent -- for a tagged event whose before and
     * after both carry deleted_at: null this returns false, and a state-first reading
     * would return true. AuditEventReader::SOFT_REMOVAL_SQL mirrors this exactly and
     * the two must stay in lockstep. The admin
     * controllers do tag `<prefix>.admin.softDelete`, the two exceptions fail differently:
     * VaultApiController:542 tags 'vault.delete' (a real tag that does not match the
     * admin pattern) and vb-oem-cert CertificationController:298 tags nothing at all,
     * so its procedure falls back to 'update'. A procedure-only rule misses BOTH --
     * exactly the kind of quiet undercount this plugin exists to avoid.
     *
     * Direction matters: restoreSoftDeleted() clears deleted_at, and a restore is not
     * a removal.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function isSoftRemoval(?array $before, ?array $after, ?string $procedure): bool
    {
        // The tag is a HINT, and the state OVERRULES it. AuditContext::$procedure is a
        // process-static that AuditObserver::write() abandons on its early returns
        // (suppressed, not allowlisted, no TenantContext), so a stale
        // `.admin.softDelete` tag can be consumed by the NEXT audited write. Trusting
        // it blindly filed a `create` as a 314.4(c)(6) record removal whose own value
        // cell read `deleted_at: (null) -> (null)` -- a wrong row in front of a
        // regulator. Core knows the mechanism: AuditController drains the static in a
        // finally for exactly this reason.
        if ($procedure !== null && str_ends_with($procedure, '.admin.softDelete')) {
            // Refuse the tag when the payload contradicts it: a row that still exists
            // and is not marked deleted was not a removal, whatever the tag says.
            if ($after !== null && array_key_exists('deleted_at', $after)
                && ($after['deleted_at'] ?? null) === null) {
                return false;
            }

            return true;
        }

        if ($after === null) {
            return false; // a hard delete, handled as secure disposal
        }

        $wasRemoved = ($before['deleted_at'] ?? null) !== null;
        $isRemoved = ($after['deleted_at'] ?? null) !== null;

        return ! $wasRemoved && $isRemoved;
    }

    /**
     * Every family the artifact reports on, in the order it is presented.
     *
     * @return array<int, string>
     */
    public static function families(): array
    {
        return array_keys(self::META);
    }

    /**
     * The families familyFor() can actually return. ACCESS_CONTROLS is a memberships
     * state snapshot and ACTIVITY_MONITORING is a derived summary, so neither is ever
     * the family of an individual row.
     *
     * @return array<int, string>
     */
    public static function rowFamilies(): array
    {
        return array_values(array_diff(
            self::families(),
            [self::ACCESS_CONTROLS, self::ACTIVITY_MONITORING],
        ));
    }

    public static function label(string $family): string
    {
        return self::META[$family]['label'] ?? $family;
    }

    public static function citation(string $family): string
    {
        return self::META[$family]['citation'] ?? 'unmapped';
    }

    /** @return array<int, string> */
    public static function overrideTables(string $family): array
    {
        return array_keys(array_filter(
            self::TABLE_OVERRIDES,
            static fn (string $f): bool => $f === $family,
        ));
    }
}
