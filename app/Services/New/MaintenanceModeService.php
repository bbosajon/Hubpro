<?php

namespace App\Services\New;

use Carbon\Carbon;

class MaintenanceModeService
{
    public const SYSTEM_USER_APP = 'user_app';

    public const SYSTEM_USER_WEBSITE = 'user_website';

    public const SYSTEM_VENDOR_APP = 'vendor_app';

    public const SYSTEM_DELIVERYMAN_APP = 'deliveryman_app';

    public const SYSTEM_VENDOR_PANEL = 'vendor_panel';

    public const DURATION_UNTIL_CHANGE = 'until_change';

    public const CONTACT_PHONE = 'phone';

    public const CONTACT_EMAIL = 'email';

    private const STATUS_SETTING = 'maintenance_mode';

    private const MESSAGE_SETTING = 'maintenance_message_setup';

    private const DURATION_SETTING = 'maintenance_duration_setup';

    private const SYSTEM_SETTING = 'maintenance_system_setup';

    public function isUnderMaintenance(string $system): bool
    {
        $selectedSystems = getWebConfig(name: self::SYSTEM_SETTING) ?? [];
        $duration = getWebConfig(name: self::DURATION_SETTING) ?? [];

        if (! getWebConfig(name: self::STATUS_SETTING) || empty($selectedSystems[$system]) || empty($duration)) {
            return false;
        }

        if (($duration['maintenance_duration'] ?? null) === self::DURATION_UNTIL_CHANGE) {
            return true;
        }

        if (empty($duration['start_date']) || empty($duration['end_date'])) {
            return false;
        }

        return Carbon::now()->between(Carbon::parse($duration['start_date']), Carbon::parse($duration['end_date']));
    }

    /** @return array<string, mixed> */
    public function getMessages(): array
    {
        return getWebConfig(name: self::MESSAGE_SETTING) ?? [];
    }

    /** @return array<string, mixed> */
    public function getDuration(): array
    {
        return getWebConfig(name: self::DURATION_SETTING) ?? [];
    }

    /** @return array<int, array{type: string, value: string}> */
    public function getContacts(): array
    {
        $messages = $this->getMessages();
        $channels = [
            self::CONTACT_PHONE => ['enabled' => 'business_number', 'setting' => 'company_phone'],
            self::CONTACT_EMAIL => ['enabled' => 'business_email', 'setting' => 'company_email'],
        ];

        $contacts = [];
        foreach ($channels as $type => $channel) {
            $value = getWebConfig(name: $channel['setting']);

            if (($messages[$channel['enabled']] ?? 0) == 1 && ! blank($value)) {
                $contacts[] = ['type' => $type, 'value' => $value];
            }
        }

        return $contacts;
    }

    public function getEndsAt(): ?Carbon
    {
        $duration = $this->getDuration();

        if (($duration['maintenance_duration'] ?? null) === self::DURATION_UNTIL_CHANGE) {
            return null;
        }

        return blank($duration['end_date'] ?? null) ? null : Carbon::parse($duration['end_date']);
    }

    /** @return array<string, mixed> */
    public function getSelectedSystems(): array
    {
        return getWebConfig(name: self::SYSTEM_SETTING) ?? [];
    }
}
