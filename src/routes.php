<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbComplianceExport\Http\Controllers\ExportsController;
use Vctrs\Plugins\VbComplianceExport\Http\Controllers\RunsController;

// Session-authed browser surface for the extracted vb-compliance-export plugin.
//
// The ESM UI (dist/entry.js) fetches these as the logged-in user via the
// `session-api` group (auth:sanctum + tenant). Permissions are declared in
// manifest.json and follow vb-compliance-export.<resource>.<action>.<scope>.
//
// ENVELOPE DEVIATION: /filters, /coverage and /runs return the canonical
// {traceId, data, status} ApiResponse envelope. The two export.* routes return a
// StreamedResponse attachment instead -- an envelope cannot wrap a stream without
// buffering the whole artifact, which defeats the point (a regulator range can span
// years). The UI therefore downloads them with plain anchors rather than the
// vendored axios kit. Note that the two export routes CAN still answer with the
// envelope: a refusal or a validation failure returns JsonResponse, because those
// happen before the response begins. Once it has begun the status code is fixed --
// which is exactly why the values check lives in the controller and not deeper.
//
// The `can:` gate on every route is the coarse, unconditional half of authorisation.
// The conditional half -- `values=1`, which depends on a query parameter and so
// cannot be expressed as route middleware -- is enforced in ExportsController.
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-compliance-export')
    ->name('vb-compliance-export.api.')
    ->group(function () {
        Route::get('/filters', [ExportsController::class, 'filters'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('filters');

        Route::get('/coverage', [ExportsController::class, 'coverage'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('coverage');

        Route::get('/export.json', [ExportsController::class, 'exportJson'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('export.json');

        Route::get('/export.csv', [ExportsController::class, 'exportCsv'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('export.csv');

        Route::get('/runs', [RunsController::class, 'index'])
            ->middleware('can:vb-compliance-export.runs.read.rooftop')
            ->name('runs.index');
    });
