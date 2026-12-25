<?php

namespace App\View\Composers\Vendor;

use Illuminate\View\View;

class SetupGuideComposer
{
    private const COMPLETE_PERCENT = 100;

    /** @var array<string, mixed>|null */
    private ?array $setupGuide = null;

    public function compose(View $view): void
    {
        $view->with('setupGuide', $this->setupGuide ??= $this->build());
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $requirements = checkSetupGuideRequirements(panel: 'vendor');
        $percent = (int) $requirements['completePercent'];

        return [
            'show' => $percent < self::COMPLETE_PERCENT,
            'percent' => $percent,
            'steps' => $requirements['steps'],
            'firstIncomplete' => collect($requirements['steps'])->first(fn (array $step): bool => empty($step['checked'])),
        ];
    }
}
