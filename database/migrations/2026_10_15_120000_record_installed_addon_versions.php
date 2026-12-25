<?php

use App\Services\New\AddonService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $addonService = app(AddonService::class);
        $release = $addonService->applyShippedReleaseInfo();

        foreach ($release['failures'] as $failure) {
            report(new RuntimeException(sprintf('The shipped addon release info could not be applied (%s: %s); the addon stays pending until its installation is completed.', $failure['reason'], $failure['detail'])));
        }

        if (! $addonService->recordShippedVersions()) {
            throw new RuntimeException(sprintf('The installed addon versions could not be written to %s. Make storage/app writable, then run the migration again.', getAddonInstallationRecordFile()));
        }
    }

    public function down(): void {}
};
