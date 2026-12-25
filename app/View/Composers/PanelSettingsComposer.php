<?php

namespace App\View\Composers;

use Illuminate\View\View;

class PanelSettingsComposer
{
    private const SELF_CONTAINED_VIEWS = ['errors.500', 'errors::500'];

    private ?array $resolved = null;

    public function compose(View $view): void
    {
        if (in_array($view->name(), self::SELF_CONTAINED_VIEWS, true)) {
            return;
        }

        $this->resolved ??= $this->build();

        $view->with('web_config', $this->resolved);
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $colors = getWebConfig(name: 'colors') ?: [];

        return [
            'primary_color' => $colors['primary'] ?? '',
            'secondary_color' => $colors['secondary'] ?? '',
            'panel_sidebar_color' => $colors['panel-sidebar'] ?? '',
            'fav_icon' => getWebConfig(name: 'company_fav_icon'),
            'firebase_otp_verification' => getWebConfig(name: 'firebase_otp_verification'),
        ];
    }
}
