<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Models;

use App\Plugins\PluginModel;

/**
 * Chain-of-custody ledger row: one per attempted evidence export.
 *
 * Extends PluginModel, NOT Illuminate\Database\Eloquent\Model (which is what the
 * generator emits). The generated migration gives this table a `uuid('id')->primary()`
 * plus NOT NULL tenant_type/tenant_id, and a plain Model supplies neither a generated
 * UUID key nor the tenant stamp — so `ExportRun::create()` cannot insert a single row
 * without this base class. PluginModel bundles HasStringUuid (UUID PK) and
 * BelongsToTenant (the TenantScope global scope + the `creating` tenant-stamp hook),
 * which is also the established pattern in the reference plugin's models.
 *
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $actor_id
 * @property string $matter
 * @property array<string, mixed> $filters_json
 * @property string $format
 * @property bool $values_included
 * @property int|null $row_count
 * @property string|null $sha256
 * @property string $status
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
class ExportRun extends PluginModel
{
    protected $table = 'vb_compliance_export_runs';

    /** @var list<string> */
    protected $fillable = [
        'actor_id',
        'matter',
        'filters_json',
        'format',
        'values_included',
        'row_count',
        'sha256',
        'status',
    ];

    /** @var array<string, string> */
    protected $casts = [
        // filters_json is a text column (the generator has no jsonb field type);
        // the array cast round-trips cleanly and nothing queries inside it.
        'filters_json' => 'array',
        'values_included' => 'boolean',
        'row_count' => 'integer',
    ];

    /**
     * Attributes withheld from array/JSON serialization.
     *
     * Intentionally empty: this table holds no PII, and both controllers project
     * columns explicitly instead of returning the model, so nothing leaks by default.
     *
     * If that ever changes — a controller starts returning the model directly, or a
     * column carrying a token, secret or raw provider payload is added — list it
     * here as the column is added, not after someone finds it in a response.
     *
     * @var list<string>
     */
    protected $hidden = [];
}
