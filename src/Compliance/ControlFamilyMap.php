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
    public const DISPOSAL_RETENTION = 'disposal_retention';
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
    ];

    /** @var array<string, array{label: string, citation: string}> */
    private const META = [
        self::CHANGE_MANAGEMENT => [
            'label' => 'Change management',
            'citation' => '§314.4(c)(7)',
        ],
        self::DISPOSAL_RETENTION => [
            'label' => 'Disposal and retention',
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
            'label' => 'Personnel and security awareness training',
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
     * Resolve the control family for one audit event.
     *
     * A delete always resolves to disposal, even on an override table: the disposal
     * question a regulator asks is "what was destroyed and by whom", regardless of
     * which domain owned the record.
     */
    public static function familyFor(?string $resourceType, string $action): string
    {
        if ($action === 'delete') {
            return self::DISPOSAL_RETENTION;
        }

        if ($action === 'read') {
            return self::SENSITIVE_DATA_ACCESS;
        }

        if ($action !== 'create' && $action !== 'update') {
            return self::UNCLASSIFIED;
        }

        if ($resourceType !== null && isset(self::TABLE_OVERRIDES[$resourceType])) {
            return self::TABLE_OVERRIDES[$resourceType];
        }

        return self::CHANGE_MANAGEMENT;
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
