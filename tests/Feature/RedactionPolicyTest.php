<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\RedactionPolicy;

require_once __DIR__.'/../bootstrap.php';

it('reports changed field names but withholds their values by default', function () {
    $p = new RedactionPolicy(false);

    $out = $p->apply(
        ['id' => 'e1', 'salary' => '50000', 'ssn' => '111-11-1111'],
        ['id' => 'e1', 'salary' => '60000', 'ssn' => '222-22-2222'],
    );

    expect($out['changed_fields'])->toEqualCanonicalizing(['salary', 'ssn']);
    expect($out['values'])->toBe([]);
});

it('never leaks a value from an unknown or future column', function () {
    $p = new RedactionPolicy(false);

    $out = $p->apply(['secret_new_column' => 'a'], ['secret_new_column' => 'b']);

    expect($out['changed_fields'])->toBe(['secret_new_column']);
    expect($out['values'])->toBe([]);
});

it('keeps values for each allowlisted non-PII status field', function () {
    $p = new RedactionPolicy(false);

    foreach (RedactionPolicy::VALUE_ALLOWLIST as $field) {
        $out = $p->apply([$field => 'before'], [$field => 'after']);

        expect($out['changed_fields'])->toBe([$field]);
        expect($out['values'][$field])->toBe([
            'before' => 'before',
            'after' => 'after',
            'before_absent' => false,
            'after_absent' => false,
        ]);
    }
});

it('makes a termination legible through the allowlist', function () {
    // Termination is an observer update, not an explicit audit row. Field names alone
    // ("is_active, status changed") do not evidence deprovisioning; the values do.
    $out = (new RedactionPolicy(false))->apply(
        ['is_active' => true, 'status' => 'active', 'ssn' => '111-11-1111'],
        ['is_active' => false, 'status' => 'terminated', 'ssn' => '111-11-1111'],
    );

    expect($out['values']['status'])->toBe([
        'before' => 'active',
        'after' => 'terminated',
        'before_absent' => false,
        'after_absent' => false,
    ]);
    expect($out['values']['is_active'])->toBe([
        'before' => true,
        'after' => false,
        'before_absent' => false,
        'after_absent' => false,
    ]);
    expect($out['values'])->not->toHaveKey('ssn');
});

it('does not let an adjacent-looking field match the allowlist', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['status_notes' => 'left on good terms'],
        ['status_notes' => 'escorted out'],
    );

    expect($out['changed_fields'])->toBe(['status_notes']);
    expect($out['values'])->toBe([]);
});

it('unlocks every changed value when the values permission is held', function () {
    $out = (new RedactionPolicy(true))->apply(
        ['salary' => '50000'],
        ['salary' => '60000'],
    );

    expect($out['values']['salary'])->toBe([
        'before' => '50000',
        'after' => '60000',
        'before_absent' => false,
        'after_absent' => false,
    ]);
});

it('treats a create as every field changed and a delete as every field removed', function () {
    $p = new RedactionPolicy(false);

    expect($p->apply(null, ['a' => 1, 'b' => 2])['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
    expect($p->apply(['a' => 1, 'b' => 2], null)['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
    // Fail-closed must hold on exactly the two paths where the `?? null` fallback fires.
    expect($p->apply(null, ['a' => 1, 'b' => 2])['values'])->toBe([]);
    expect($p->apply(['a' => 1, 'b' => 2], null)['values'])->toBe([]);
});

it('rejects a case-variant or whitespace-padded allowlist near-miss', function () {
    $p = new RedactionPolicy(false);

    foreach (['Status', 'STATUS', ' status', 'status ', 'is_Active', 'status.'] as $field) {
        expect($p->apply([$field => 'a'], [$field => 'b'])['values'])->toBe([]);
    }
});

it('reports no changed fields when nothing changed', function () {
    $out = (new RedactionPolicy(false))->apply(['a' => 1], ['a' => 1]);

    expect($out['changed_fields'])->toBe([]);
    expect($out['values'])->toBe([]);
});

it('exposes whether it is a full-value extract so callers can stamp the artifact', function () {
    expect((new RedactionPolicy(true))->includesAllValues())->toBeTrue();
    expect((new RedactionPolicy(false))->includesAllValues())->toBeFalse();
});

it('reports a disclosure level that does not understate a redacted export', function () {
    // `values_included: false` alone would tell an auditor no field values were
    // disclosed, which is untrue -- the allowlist still emits four of them.
    expect((new RedactionPolicy(false))->disclosureLevel())
        ->toBe('changed_field_names_plus_reviewed_non_pii_allowlist');
    expect((new RedactionPolicy(true))->disclosureLevel())->toBe('all_field_values');
});

it('does not fabricate a change from the observer cast asymmetry', function () {
    // AuditObserver::updated() passes getOriginal() (cast-transformed) as before and
    // getAttributes() (raw) as after. A model with 'is_active' => 'boolean' therefore
    // yields true vs 1 on an update that never touched the column. Under === that
    // reads as a change -- and is_active is allowlisted, so the fabricated delta would
    // ship WITH VALUES into the deprovisioning family.
    $out = (new RedactionPolicy(false))->apply(
        ['is_active' => true, 'phone' => '555-0100'],
        ['is_active' => 1, 'phone' => '555-0199'],
    );

    expect($out['changed_fields'])->toBe(['phone']);
    expect($out['values'])->toBe([]);
});

it('does not fabricate a change from a date cast', function () {
    // A 'date' cast renders midnight-UTC ISO while the raw column is a bare date.
    // Live on staff_hub_employees (hire_date, termination_date, probation_ends_at)
    // and inventory_vehicles.date_in_stock.
    $out = (new RedactionPolicy(false))->apply(
        ['hire_date' => '2026-08-19T00:00:00.000000Z', 'phone' => '555-0100'],
        ['hire_date' => '2026-08-19', 'phone' => '555-0199'],
    );

    expect($out['changed_fields'])->toBe(['phone']);
});

it('does not fabricate a change from an array or json cast', function () {
    // getOriginal() decodes a json cast; getAttributes() returns the encoded string.
    // Live on context_records.body_json, which is on core's own audit allowlist.
    $out = (new RedactionPolicy(false))->apply(
        ['body_json' => ['state' => 'active', 'by' => 'hr@acme.test'], 'title' => 'a'],
        ['body_json' => '{"by":"hr@acme.test","state":"active"}', 'title' => 'b'],
    );

    expect($out['changed_fields'])->toBe(['title']);
});

it('withholds a json payload arriving as a raw string on an allowlisted field', function () {
    // The raw side of a json cast is a SHORT STRING, so a length check alone would
    // emit the whole payload verbatim under the redacted default.
    $out = (new RedactionPolicy(false))->apply(
        ['status' => ['state' => 'active']],
        ['status' => '{"state":"terminated","note":"hr@acme.test"}'],
    );

    expect($out['values']['status']['after'])->toBe(['withheld' => 'structured']);
});

it('withholds a malformed or truncated structured payload', function () {
    // A varchar overflow truncates a JSON write; under a parse-success gate the
    // remaining fragment -- still carrying the PII -- would leak verbatim.
    $p = new RedactionPolicy(false);

    foreach ([
        '{"ssn":"111-11-1111"',
        '["111-11-1111"',
        "{'ssn':'111-11-1111'}",
        '{"ssn":"111-11-1111",}',
        '{"ssn":"111-11-1111"} trailing',
        'a:1:{s:3:"ssn";s:11:"111-11-1111";}',
    ] as $payload) {
        $out = $p->apply(['status' => 'ok'], ['status' => $payload]);
        expect($out['values']['status']['after'])->toBe(['withheld' => 'structured']);
    }
});

it('does not mask a real change between two uninspectable values', function () {
    // Any two objects previously canonicalised to the same gettype() token.
    $a = new stdClass;
    $a->x = 1;
    $b = new stdClass;
    $b->x = 2;

    expect((new RedactionPolicy(false))->apply(['o' => $a], ['o' => $b])['changed_fields'])
        ->toBe(['o']);
});

it('does not mask a formatting change that no cast produces', function () {
    // Leading zeros, surrounding whitespace and a leading + are never introduced by a
    // cast round-trip, so normalising them away would suppress a real edit.
    $p = new RedactionPolicy(false);

    foreach ([['0007', '7'], ['00', '0'], [' 1', '1'], ['+5', '5'], ['-0', '0']] as [$before, $after]) {
        expect($p->apply(['code' => $before], ['code' => $after])['changed_fields'])
            ->toBe(['code']);
    }
});

it('does not mask a real change in a high-precision number', function () {
    // Canonicalising through (string)(0 + $v) would silently equate these, which is
    // evidence suppression rather than a formatting collapse.
    $p = new RedactionPolicy(false);

    expect($p->apply(['n' => '10000000000000000001'], ['n' => '10000000000000000002'])['changed_fields'])
        ->toBe(['n']);
    expect($p->apply(['n' => '0.1'], ['n' => '0.10000000000000001'])['changed_fields'])
        ->toBe(['n']);
    // But a decimal-cast round trip is still not a change.
    expect($p->apply(['n' => '50000'], ['n' => '50000.0'])['changed_fields'])->toBe([]);
});

it('does not mask a sub-second timestamp change', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['deleted_at' => '2026-08-19 13:32:31.100000'],
        ['deleted_at' => '2026-08-19 13:32:31.900000'],
    );

    expect($out['changed_fields'])->toBe(['deleted_at']);
});

it('does not treat a date-shaped but invalid string as a date', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['at' => '2026-13-45 99:99:99'],
        ['at' => '2026-13-46 99:99:99'],
    );

    expect($out['changed_fields'])->toBe(['at']);
});

it('does not fabricate a change from datetime formatting', function () {
    // The same instant renders as "2026-08-19T13:32:31.000000Z" through a datetime
    // cast and "2026-08-19 13:32:31" raw. deleted_at is allowlisted, so this would
    // manufacture a record-removal event out of an unrelated edit.
    $out = (new RedactionPolicy(false))->apply(
        ['deleted_at' => '2026-08-19T13:32:31.000000Z'],
        ['deleted_at' => '2026-08-19 13:32:31'],
    );

    expect($out['changed_fields'])->toBe([]);
});

it('still detects a real change on an allowlisted field', function () {
    // The normalisation must not mask genuine deltas -- especially null vs a value,
    // which are different facts ("unknown" is not "false").
    expect((new RedactionPolicy(false))->apply(['is_active' => true], ['is_active' => false])['changed_fields'])
        ->toBe(['is_active']);
    expect((new RedactionPolicy(false))->apply(['is_active' => null], ['is_active' => false])['changed_fields'])
        ->toBe(['is_active']);
    expect((new RedactionPolicy(false))->apply(['deleted_at' => null], ['deleted_at' => '2026-08-19 13:32:31'])['changed_fields'])
        ->toBe(['deleted_at']);
});

it('withholds an allowlisted value that is not a short scalar', function () {
    // The allowlist constrains the field NAME, not what that name holds. A future
    // plugin table with a JSON or free-text `status` column must not inherit
    // unreviewed disclosure just by installing.
    $out = (new RedactionPolicy(false))->apply(
        ['status' => ['ssn' => 'SSN-999-88-7777']],
        ['status' => 'terminated'],
    );

    expect($out['values']['status']['before'])->toBe(['withheld' => 'array']);
    expect($out['values']['status']['after'])->toBe('terminated');

    $long = str_repeat('x', 300);
    $out2 = (new RedactionPolicy(false))->apply(['status' => $long], ['status' => 'ok']);
    expect($out2['values']['status']['before'])->toBe(['withheld' => 'string']);
});

it('distinguishes an absent key from a stored null', function () {
    // On an update the action verb tells a consumer nothing about which side a key
    // was missing from, so "status was NULL, now terminated" would misread an
    // absent key as a recorded null.
    $out = (new RedactionPolicy(false))->apply(['id' => 'e1'], ['id' => 'e1', 'status' => 'terminated']);

    expect($out['values']['status']['before_absent'])->toBeTrue();
    expect($out['values']['status']['after_absent'])->toBeFalse();

    $out2 = (new RedactionPolicy(false))->apply(['status' => null], ['status' => 'terminated']);
    expect($out2['values']['status']['before_absent'])->toBeFalse();
});

it('keeps a numeric field name as a string key in values', function () {
    $out = (new RedactionPolicy(true))->apply(['0' => 'v'], ['0' => 'w']);

    // PHP canonicalises an integer-like array key back to int on assignment, so the
    // (string) cast cannot survive in the key ITSELF -- array_keys() reports int 0.
    // What must hold, and what consumers depend on, is that the values entry is
    // addressable by exactly the name reported in changed_fields, and that the two
    // key sets agree. NOTE for Tasks 7/8: a values map keyed only by a numeric name
    // json_encodes as a JSON ARRAY, not an object.
    expect($out['changed_fields'])->toBe(['0']);
    expect(array_map(strval(...), array_keys($out['values'])))->toBe($out['changed_fields']);
    expect($out['values']['0']['before'])->toBe('v');
    expect($out['values']['0']['after'])->toBe('w');
});
