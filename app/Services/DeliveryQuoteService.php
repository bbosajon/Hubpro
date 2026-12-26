<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class DeliveryQuoteService
{
    public function quotes(object $area, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('delivery.timezone'));
        $quotes = [];

        if ($area->instant_fee !== null) {
            $today = $this->isWorkingDay($now) && $now->format('H:i') < config('delivery.instant_cutoff');
            $rush = $today && $this->isRushHour($now);
            $quotes[] = [
                'title' => 'Instant Delivery',
                'fee' => $area->instant_fee + ($rush ? config('delivery.rush_fee') : 0),
                'rush' => $rush,
                'date' => ($today ? $now : $this->addWorkingDays($now, 1))->format('j F'),
                'note' => null,
            ];
        }

        foreach (['pickup' => 'Pickup Station', 'door' => 'Door Delivery'] as $key => $title) {
            if ($area->{$key.'_fee'} === null) {
                continue;
            }
            $quotes[] = [
                'title' => $title,
                'fee' => (int) $area->{$key.'_fee'},
                'rush' => false,
                'date' => $this->addWorkingDays($now, $area->{$key.'_days'})->format('j F'),
                'note' => $key === 'pickup' ? $area->pickup_station : null,
            ];
        }

        return $quotes;
    }

    private function isWorkingDay(CarbonImmutable $date): bool
    {
        return in_array($date->dayOfWeekIso, config('delivery.working_days'), true);
    }

    private function isRushHour(CarbonImmutable $now): bool
    {
        $time = $now->format('H:i');
        foreach (config('delivery.rush_hours') as [$from, $to]) {
            if ($time >= $from && $time < $to) {
                return true;
            }
        }

        return false;
    }

    private function addWorkingDays(CarbonImmutable $date, int $days): CarbonImmutable
    {
        while ($days > 0) {
            $date = $date->addDay();
            if ($this->isWorkingDay($date)) {
                $days--;
            }
        }

        return $date;
    }
}
