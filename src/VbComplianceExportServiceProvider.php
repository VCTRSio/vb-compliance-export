<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport;

use App\Plugins\Contracts\PluginModule;
use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Route;

/**
 * Compliance Export — plugin module contract.
 *
 * Constructed by the host as new self(PluginManifest $manifest, string $dir).
 *
 * WIDGET CONTRACT: every key returned by widgets() must also appear in
 * manifest.json widgets[], and vice versa. The manifest puts the CARD on the
 * dashboard; this method supplies the RESOLVER. Declare one without the other
 * and the card renders, then 404s. Both are generated from plugin.spec.json, so
 * do not hand-edit one without the other.
 *
 * Resolvers return ['type' => 'metric'|'list'|'chart', 'payload' => [...]].
 * The host renders nothing else, and 'chart' is donut-only.
 */
class VbComplianceExportServiceProvider implements PluginModule
{
    public function __construct(
        private readonly PluginManifest $manifest,
        private readonly string $dir,
    ) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            // No widgets declared in plugin.spec.json.
        ];
    }

    public function permissions(): array
    {
        return [];
    }
}
