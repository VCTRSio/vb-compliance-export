<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;

it('routes record mutations to change management', function () {
    expect(M::familyFor('inventory_vehicles', 'create'))->toBe(M::CHANGE_MANAGEMENT);
    expect(M::familyFor('context_records', 'update'))->toBe(M::CHANGE_MANAGEMENT);
});

it('routes deletes to disposal and retention', function () {
    expect(M::familyFor('inventory_vehicles', 'delete'))->toBe(M::DISPOSAL_RETENTION);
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

it('still routes a delete on an override table to disposal', function () {
    expect(M::familyFor('vendor_credentials', 'delete'))->toBe(M::DISPOSAL_RETENTION);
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
