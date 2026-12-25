<?php

namespace App\View\Composers\Admin;

use Illuminate\View\View;

class SetupGuideComposer
{
    private const MASTER_ADMIN_ROLE_ID = 1;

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
        if ((int) auth('admin')->user()?->admin_role_id !== self::MASTER_ADMIN_ROLE_ID) {
            return ['show' => false, 'percent' => self::COMPLETE_PERCENT, 'steps' => [], 'firstIncomplete' => null];
        }

        $requirements = checkSetupGuideRequirements(panel: 'admin');
        $percent = (int) $requirements['completePercent'];

        return [
            'show' => $percent < self::COMPLETE_PERCENT,
            'percent' => $percent,
            'steps' => $requirements['steps'],
            'firstIncomplete' => collect($requirements['steps'])->first(fn (array $step): bool => empty($step['checked'])),
        ];
    }
}
