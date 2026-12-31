<?php

use App\Models\Tenant;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Support\Facades\File;

/**
 * Layer 2 of the tenancy defense (contracts/tenancy.md): every model in
 * App\Models must use BelongsToTenant, except the documented exclusions
 * (Tenant is the scope root; WebhookEvent is provider-global; Subscription
 * flows through tenants.stripe_id).
 */
test('every tenant-owned model uses the BelongsToTenant trait', function (): void {
    $excluded = [
        'Tenant',
        'WebhookEvent',
        'Subscription',
    ];

    $models = collect(File::files(app_path('Models')))
        ->filter(fn ($file) => $file->getExtension() === 'php')
        ->map(fn ($file) => 'App\\Models\\'.$file->getFilenameWithoutExtension())
        ->filter(fn ($class) => class_exists($class) && ! in_array(class_basename($class), $excluded, true));

    expect($models)->not->toBeEmpty();

    foreach ($models as $model) {
        expect(in_array(BelongsToTenant::class, class_uses_recursive($model), true))
            ->toBeTrue("Model {$model} must use BelongsToTenant.");
    }
});

test('the documented exclusions never use the trait', function (): void {
    expect(in_array(BelongsToTenant::class, class_uses_recursive(Tenant::class), true))->toBeFalse();
});
