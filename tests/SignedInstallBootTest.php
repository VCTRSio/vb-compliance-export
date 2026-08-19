<?php

declare(strict_types=1);

/**
 * THE proof: a signed Compliance Export artifact installs into the app, boots its server
 * code, and creates its schema — using nothing but plugin.spec.json-derived code.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is
 * mounted read-only at env PLUGIN_SRC; the keypair comes from env PLUGIN_PRIV /
 * PLUGIN_PUB — never hardcoded, never committed.
 *
 * The schema and widget assertions below are DERIVED FROM YOUR OWN
 * plugin.spec.json at generation time — the first declared model's table and
 * the first declared widget — so this file is a worked example against the
 * plugin you actually asked for, not against the generator's reference spec.
 * It is `seeded`: regeneration never touches it, so widen it by hand (every
 * other model, every other widget) as the plugin grows. If your spec adds a
 * real endpoint to src/routes.php, uncomment and adapt the HTTP assertion
 * below.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-compliance-export'));
});

it('installs the signed vb-compliance-export and boots its server code', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('PLUGIN_PRIV'))->not->toBeFalse();
    expect(is_dir(pluginSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    pluginInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-compliance-export')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-compliance-export'))->toBeTrue();

    // Migrations ran: the first declared model's table exists.
    expect(Schema::hasTable('vb_compliance_export_runs'))->toBeTrue();

    // The installed tree actually carries the file manifest.ui.entry points at.
    //
    // pluginZip() ships dist/ if it exists and silently omits it if it does not, and
    // dist/ is gitignored — so without this assertion a green harness run could
    // install a plugin whose declared ESM entry is simply absent from the artifact,
    // and every server-side assertion above would still pass. scripts/build-zip.sh
    // guards the release path the same way; this guards the test path.
    $manifest = json_decode((string) file_get_contents(pluginSrc().'/manifest.json'), true);
    $entry = $manifest['ui']['entry'] ?? null;
    expect($entry)->toBeString();
    expect(File::exists(storage_path('app/plugins/vb-compliance-export/'.$entry)))
        ->toBeTrue("manifest.ui.entry '{$entry}' is missing from the installed artifact — run `npm run build` before the harness");

    // No widgets declared in plugin.spec.json, so there is no resolver to assert.

    // TODO: once src/routes.php declares a real endpoint (see its commented
    // example), prove it resolves (200 + {status:success}) instead of the 404
    // the vb-native spike caught:
    // $this->actingAs($user)
    //     ->getJson('/api/v1/vb-compliance-export/overview')
    //     ->assertOk()
    //     ->assertJsonPath('status', 'success');
});
