<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;

require_once __DIR__.'/../bootstrap.php';

it('routes record mutations to change management', function () {
    expect(M::familyFor('inventory_vehicles', 'create'))->toBe(M::CHANGE_MANAGEMENT);
    expect(M::familyFor('context_records', 'update'))->toBe(M::CHANGE_MANAGEMENT);
});

it('routes hard deletes to secure disposal', function () {
    expect(M::familyFor('inventory_vehicles', 'delete'))->toBe(M::SECURE_DISPOSAL);
});

it('routes a soft removal to record removal, not change management', function () {
    // AdminManageable::softDeleteWithReason() is an update() that sets deleted_at, so
    // the platform's PRIMARY removal mechanism audits as action='update'. Filing those
    // as change management understates record removal to a regulator.
    expect(M::familyFor('vault_documents', 'update', true))->toBe(M::RECORD_REMOVAL);
    expect(M::familyFor('inventory_vehicles', 'update', false))->toBe(M::CHANGE_MANAGEMENT);
});

it('detects a soft removal from a deleted_at transition even when untagged', function () {
    // VaultApiController:542 tags 'vault.delete' (does not match the admin pattern)
    // and vb-oem-cert CertificationController:298 tags nothing, so its procedure
    // falls back to 'update'. A procedure-only rule would miss BOTH.
    expect(M::isSoftRemoval(['deleted_at' => null], ['deleted_at' => '2026-08-19 10:00:00'], null))
        ->toBeTrue();
    // Tagged with no payload at all: the tag is all there is, so it stands.
    expect(M::isSoftRemoval(null, null, 'vault.admin.softDelete'))->toBeTrue();
});

it('refuses a soft-delete tag the payload contradicts', function () {
    // AuditContext::$procedure is a process-static that AuditObserver abandons on its
    // early returns, so a stale `.admin.softDelete` tag can be consumed by the NEXT
    // audited write. Trusting it filed a `create` as a 314.4(c)(6) record removal whose
    // own value cell read `deleted_at: (null) -> (null)` — a wrong row in front of a
    // regulator. The state overrules the tag.
    expect(M::isSoftRemoval(null, ['id' => 'x', 'deleted_at' => null], 'inventory.admin.softDelete'))
        ->toBeFalse();
    expect(M::familyFor('inventory_vehicles', 'create', false))->toBe(M::CHANGE_MANAGEMENT);

    // A payload with no deleted_at key at all cannot contradict the tag, so it stands.
    expect(M::isSoftRemoval(null, ['id' => 'x'], 'inventory.admin.softDelete'))->toBeTrue();
});

it('does not treat a restore as a removal', function () {
    // restoreSoftDeleted() clears deleted_at. Direction matters.
    expect(M::isSoftRemoval(['deleted_at' => '2026-08-19 10:00:00'], ['deleted_at' => null], null))
        ->toBeFalse();
});

it('does not treat an ordinary edit as a removal', function () {
    expect(M::isSoftRemoval(['price' => 1], ['price' => 2], 'update'))->toBeFalse();
    expect(M::isSoftRemoval(null, ['price' => 1], null))->toBeFalse();
});

it('files training completions under personnel and training, never unclassified', function () {
    // TrainingRecordController:63-72 writes action='training.record'. It is the ONLY
    // audit row a training record produces: StaffHubTrainingRecord is not in
    // AuditableRegistry and not allowlisted, so no observer row exists either.
    expect(M::familyFor('staff_hub_training_records', 'training.record'))
        ->toBe(M::PERSONNEL_TRAINING);
    expect(M::familyFor('staff_hub_training_records', 'training.record'))
        ->not->toBe(M::UNCLASSIFIED);
});

it('routes reads to sensitive-data access, not change management', function () {
    // staff-hub's viewEmployeePII rows carry resource_type staff_hub_employees but
    // nothing changed, so filing them as change management would be factually wrong.
    expect(M::familyFor('staff_hub_employees', 'read'))->toBe(M::SENSITIVE_DATA_ACCESS);
    expect(M::familyFor('staff_hub_employees', 'update'))->toBe(M::CHANGE_MANAGEMENT);
});

it('maps the verified personnel and vendor override tables', function () {
    foreach (['staff_hub_training_records', 'training_modules',
              'oem_cert_staff_certifications', 'oem_cert_requirements'] as $t) {
        expect(M::familyFor($t, 'create'))->toBe(M::PERSONNEL_TRAINING);
    }
    foreach (['vendor_profiles', 'vendor_documents',
              'vendor_credentials', 'vendor_onboarding'] as $t) {
        expect(M::familyFor($t, 'update'))->toBe(M::SERVICE_PROVIDER_OVERSIGHT);
    }
});

it('still routes a delete on an override table to secure disposal', function () {
    expect(M::familyFor('vendor_credentials', 'delete'))->toBe(M::SECURE_DISPOSAL);
});

it('still routes a soft removal on an override table to record removal', function () {
    expect(M::familyFor('vendor_credentials', 'update', true))->toBe(M::RECORD_REMOVAL);
});

it('pins the exact citation for every family', function () {
    // These strings are legal citations in a regulator-facing document. Asserting only
    // that they are non-empty would let a mis-citation ship green.
    expect(M::citation(M::CHANGE_MANAGEMENT))->toBe('§314.4(c)(7)');
    expect(M::citation(M::SECURE_DISPOSAL))->toBe('§314.4(c)(6)');
    expect(M::citation(M::RECORD_REMOVAL))->toBe('§314.4(c)(6)');
    expect(M::citation(M::ACTIVITY_MONITORING))->toBe('§314.4(c)(8)');
    expect(M::citation(M::SENSITIVE_DATA_ACCESS))->toBe('§314.4(c)(8)');
    expect(M::citation(M::ACCESS_CONTROLS))->toBe('§314.4(c)(1)');
    expect(M::citation(M::PERSONNEL_TRAINING))->toBe('§314.4(e)');
    expect(M::citation(M::SERVICE_PROVIDER_OVERSIGHT))->toBe('§314.4(f)');
    expect(M::citation(M::UNCLASSIFIED))->toBe('unmapped');
});

it('does not label the personnel family as security-awareness training', function () {
    // The training_type enum is onboarding/oem_cert/compliance/product/safety/custom --
    // mostly not infosec training, so claiming security awareness would overclaim.
    expect(M::label(M::PERSONNEL_TRAINING))->toBe('Personnel and training');
});

it('exposes the override tables Task 5 needs for coverage state', function () {
    expect(M::overrideTables(M::PERSONNEL_TRAINING))->toEqualCanonicalizing([
        'staff_hub_training_records', 'training_modules',
        'oem_cert_staff_certifications', 'oem_cert_requirements',
    ]);
    expect(M::overrideTables(M::SERVICE_PROVIDER_OVERSIGHT))->toEqualCanonicalizing([
        'vendor_profiles', 'vendor_documents', 'vendor_credentials', 'vendor_onboarding',
        // partner-hub is in-tree and enabled by default; its rooms carry vendor_id.
        'partner_hub_rooms', 'partner_hub_action_items', 'partner_hub_releases',
    ]);
    // Action-derived families have no override tables; Task 5 relies on this to decide
    // that their source is always installed.
    expect(M::overrideTables(M::CHANGE_MANAGEMENT))->toBe([]);
    expect(M::overrideTables(M::SECURE_DISPOSAL))->toBe([]);
});

it('sends an unrecognised action verb to unclassified, never dropping it', function () {
    expect(M::familyFor('inventory_vehicles', 'frobnicate'))->toBe(M::UNCLASSIFIED);
    expect(M::familyFor(null, 'wat'))->toBe(M::UNCLASSIFIED);
});

it('files an unknown future plugin table under change management, not unclassified', function () {
    // A newly installed plugin's record changes ARE change management. This is the
    // reason the map is action-derived rather than an exhaustive table list.
    expect(M::familyFor('some_future_plugin_widgets', 'create'))->toBe(M::CHANGE_MANAGEMENT);
});

it('exposes a citation and label for every declared family', function () {
    foreach (M::families() as $family) {
        expect(M::label($family))->not->toBe('');
        expect(M::citation($family))->not->toBe('');
    }
});

it('does not claim familyFor can return the derived-only families', function () {
    expect(M::rowFamilies())->not->toContain(M::ACCESS_CONTROLS);
    expect(M::rowFamilies())->not->toContain(M::ACTIVITY_MONITORING);
});
