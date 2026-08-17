# Test-harness notes — real helper signatures

Recorded once, in Task 1, from the actual harness worktree
(`vctrbase-php` pinned at `f7ad1f7`) and this repo's generated UI spec.
Tasks 9–11 need these three answers; resolving them here keeps three
implementers from each deriving a different version.

Everything below is **verbatim from what exists**. Where no helper exists, that
is stated explicitly and the concrete setup lines are given instead — nothing
here is invented.

---

## 1. Authenticating a user into a tenant with a given permission set

### `pluginTestUser()` — exists, inherited for free

Defined in the host's `tests/Pest.php` (worktree line 149), **not** in this
plugin's `tests/bootstrap.php`. Plugin tests are rsynced into
`tests/Feature/Plugins/VbComplianceExport/`, a path Pest already scans, so the
host's `Pest.php` helpers and its `TestCase` + `DatabaseTransactions` are
inherited. Do **not** redefine these locally — that shadows or collides with
the host's copy.

```php
const PLUGIN_TEST_TENANT = '11111111-1111-1111-1111-111111111111';

/**
 * @param  list<string>  $overrides  per-membership permission overrides, each
 *                                   `+perm` (grant) or `-perm` (revoke), applied
 *                                   on top of the role bundle.
 */
function pluginTestUser(string $role = 'rooftop_owner', array $overrides = []): User
```

It creates a `User` plus an active `Membership` on
`tenant_type='rooftop'`, `tenant_id=PLUGIN_TEST_TENANT`, `role_key=$role`,
with `permission_overrides_json` set to `$overrides` (or `null` when empty).

**A `-` override beats both the role bundle and the enable-time
`permissionGrants`.** That is the only way to write a true negative
permission test for a permission this plugin's `permissionGrants` hands to
`rooftop_owner` — which is all three of ours. Expect to need it.

### `pluginBindTenant()` — exists, in this plugin's `tests/bootstrap.php`

```php
function pluginBindTenant(
    string $userId,
    string $tenantId = PLUGIN_TEST_TENANT,
    string $type = 'rooftop',
): TenantContext
```

Constructs a real `App\Support\TenantContext($userId, $type, $tenantId, '')` and
binds that instance into the container. The traceId is deliberately empty: the
`AuditObserver` then mints a fresh uuid per write, so several writes to one
resource in a single test don't collide on the `audit_events` unique key.

### `pluginInstallSignedAndBoot()` — exists, in this plugin's `tests/bootstrap.php`

```php
function pluginInstallSignedAndBoot(TenantContext $ctx): void
```

Signs a real ZIP with `PLUGIN_PRIV` from env, sets
`plugins.registry_pubkey` = `PLUGIN_PUB` and `plugins.require_signature` = true,
installs, `refresh()`es `PluginManager`, runs `PluginMigrator::migrate()`, then
`bootProviders()` so routes are live.

> Note: trust (`signed_first_party`) comes from the **injected** `PLUGIN_PUB`,
> not from `manifest.json`'s `publisher.keyId`. The harness signs with
> `$KEYDIR/vctrs.privkey.b64` while our declared keyId is
> `angusfox-ed25519-2026`; that mismatch is expected and does not fail the
> boot test.

### Full HTTP-test arrangement (the pattern to copy for Task 9/10)

There is **no** host helper that does install + boot + enable + grant in one
call. The reference plugin defines its own local function; do the same. From
`vb-gratitude/tests/Feature/HttpEndpointsTest.php`:

```php
use App\Plugins\PluginLifecycle;

/** @param  list<string>  $grants  e.g. ['+vb-compliance-export.exports.run.rooftop'] */
function bootComplianceExportAs(array $grants): App\Models\User
{
    expect(getenv('PLUGIN_PRIV'))->not->toBeFalse();

    $user = pluginTestUser('rooftop_owner', $grants);
    $ctx = pluginBindTenant($user->id);

    pluginInstallSignedAndBoot($ctx);
    app(PluginLifecycle::class)->enable('vb-compliance-export');

    return $user;
}

it('...', function () {
    $user = bootComplianceExportAs(['+vb-compliance-export.runs.read.rooftop']);

    $this->actingAs($user)
        ->getJson('/api/v1/vb-compliance-export/runs')
        ->assertOk()
        ->assertJsonPath('status', 'success');
});
```

Also required in any file that installs the plugin, so an on-disk extract does
not leak across tests (the extract is a non-transactional write that survives
the DB rollback):

```php
afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-compliance-export'));
});
```

---

## 2. Reaching the `app_user` RLS connection

**No shared helper is available to this plugin.** `appdb()`, `setGuc()` and
`clearGucs()` are declared at *file scope* inside core's own
`tests/Feature/Rls/RlsEnforcementTest.php` (and duplicated in
`RlsRuntimePathsTest.php`), not in `tests/Pest.php`. Nothing guarantees that
file is loaded before a test under `tests/Feature/Plugins/VbComplianceExport/`,
so a plugin test **must declare its own `function_exists`-guarded copies**.
The reference plugin's `RlsIsolationTest.php` proves isolation only through the
Eloquent `TenantScope`, never through `pgsql_app`, so there is no plugin-side
precedent to copy either.

Concrete setup lines, verbatim from core's `RlsEnforcementTest.php` (the
`function_exists` guards are load-bearing — Pest's global scope can load a
declaring file more than once per process, and a bare declaration fatals on
redeclare):

```php
use Illuminate\Support\Facades\DB;

if (! function_exists('appdb')) {
    function appdb()
    {
        return DB::connection('pgsql_app');
    }
}
if (! function_exists('setGuc')) {
    function setGuc(string $k, ?string $v): void
    {
        appdb()->select('select set_config(?, ?, false)', ["app.$k", $v ?? '']);
    }
}
if (! function_exists('clearGucs')) {
    function clearGucs(): void
    {
        foreach (['tenant_type', 'tenant_id', 'current_user_id', 'bypass_rls'] as $k) {
            setGuc($k, '');
        }
    }
}
```

Per-test connection switch, verbatim from `CustomersRlsAppUserTest.php`:

```php
beforeEach(function () {
    config(['database.default' => 'pgsql_app']);
    DB::purge('pgsql_app');
    clearGucs();
});

afterEach(function () {
    setGuc('bypass_rls', '1');
    appdb()->table('vb_compliance_export_runs')->where(/* your marker */)->delete();
    clearGucs();
    config(['database.default' => 'pgsql']);
    DB::purge('pgsql_app');
});
```

Why the manual cleanup: **`DatabaseTransactions` runs on the default `pgsql`
(owner) connection and is invisible across connections.** A test on
`pgsql_app` therefore manages its own rows and must delete them in `afterEach`
(seeding and cleanup both under `bypass_rls=1`), inside a `try/finally` so a
failed assertion still cleans up.

The GUCs the policy reads, matching this plugin's migration predicate:
`app.bypass_rls` = `'1'` escapes the policy entirely; otherwise
`app.tenant_type` and `app.tenant_id` must both match the row. With **no** GUC
set the table reads zero rows — that is the fail-closed property to assert.

> **Do not add a `beforeEach` that migrates plugin tables.** It deadlocks the
> `app_user` connection against the owner-connection test transaction.
> `scripts/test-in-app.sh` already pre-migrates them COMMITTED before Pest
> starts. (The reference plugin's `RlsIsolationTest.php` *does* use
> `beforeEach(fn () => pluginRunMigrations())` — do not copy that.)

---

## 3. The Vitest host-injection mount harness

From this repo's generated `ui/__tests__/entry.test.tsx`. The contract in
`ui/entry.tsx` is:

```ts
type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};
```

`entry.tsx` never imports react — React/ReactDOM arrive through `host`. The
spec injects them itself and mounts into a real jsdom element:

```tsx
// @vitest-environment jsdom
import { describe, it, expect, vi } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the
// {traceId,data,status} envelope off response.data. Mock axios so
// createApiClient() returns a stub resolving enveloped payloads — no real
// network, session-authed shape preserved.
vi.mock('axios', () => ({
  default: {
    create: () => ({
      get: vi.fn().mockResolvedValue({ data: { traceId: 't-1', status: 'success', data: {} } }),
      post: vi.fn(),
      put: vi.fn(),
      delete: vi.fn(),
    }),
  },
}));

import plugin from '../entry';

const el = document.createElement('div');
document.body.appendChild(el);

const unmount = plugin.mount(el, { React, ReactDOM: ReactDOMClient, ui: {} }, {});
expect(typeof unmount).toBe('function');
unmount?.();
```

Points that matter for Tasks 9–11:

- `// @vitest-environment jsdom` must be the **first line** of the file.
- The axios mock is per-file. A spec asserting real rendered output should
  widen the `get` mock's resolved `data.data` to the payload that endpoint
  returns, and `await` a tick (or use `@testing-library/react`) before
  asserting, since `mount` fetches asynchronously.
- `ui: {}` is accepted — the host UI kit is not exercised by the generated
  spec. Pass stubs for whatever `host.ui.*` the component starts using.
- `mount` returns `(() => void) | void`, so call it as `unmount?.()`.
