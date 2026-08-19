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
        expect($out['values'][$field])->toBe(['before' => 'before', 'after' => 'after']);
    }
});

it('makes a termination legible through the allowlist', function () {
    // Termination is an observer update, not an explicit audit row. Field names alone
    // ("is_active, status changed") do not evidence deprovisioning; the values do.
    $out = (new RedactionPolicy(false))->apply(
        ['is_active' => true, 'status' => 'active', 'ssn' => '111-11-1111'],
        ['is_active' => false, 'status' => 'terminated', 'ssn' => '111-11-1111'],
    );

    expect($out['values']['status'])->toBe(['before' => 'active', 'after' => 'terminated']);
    expect($out['values']['is_active'])->toBe(['before' => true, 'after' => false]);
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

    expect($out['values']['salary'])->toBe(['before' => '50000', 'after' => '60000']);
});

it('treats a create as every field changed and a delete as every field removed', function () {
    $p = new RedactionPolicy(false);

    expect($p->apply(null, ['a' => 1, 'b' => 2])['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
    expect($p->apply(['a' => 1, 'b' => 2], null)['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
});

it('reports no changed fields when nothing changed', function () {
    $out = (new RedactionPolicy(false))->apply(['a' => 1], ['a' => 1]);

    expect($out['changed_fields'])->toBe([]);
    expect($out['values'])->toBe([]);
});

it('exposes whether it is a full-value extract so callers can stamp the artifact', function () {
    expect((new RedactionPolicy(true))->includesValues())->toBeTrue();
    expect((new RedactionPolicy(false))->includesValues())->toBeFalse();
});
