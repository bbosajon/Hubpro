<?php

namespace App\Services;

use Carbon\Carbon;

class DashboardService
{
    public function getDateTypeData(?string $dateType = null): array
    {
        $dateType = $dateType ?: 'yearEarn';
        $from = null;
        $until = null;
        $type = null;
        $range = null;
        $keyRange = null;
        if ($dateType == 'yearEarn') {
            $from = Carbon::now()->startOfYear();
            $until = $from->copy()->addYear();
            $range = range(1, 12);
            $type = 'month';
            $keyRange = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        } elseif ($dateType == 'MonthEarn') {
            $from = Carbon::now()->startOfMonth();
            $until = $from->copy()->addMonth();
            $range = range(1, $from->daysInMonth);
            $type = 'day';
            $keyRange = $range;
        } elseif ($dateType == 'WeekEarn') {
            $from = Carbon::now()->startOfWeek(Carbon::SUNDAY);
            $until = $from->copy()->addWeek();
            $range = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            $type = 'day_of_week';
            $keyRange = $range;
        }

        return [
            'from' => $from?->format('Y-m-d H:i:s'),
            'until' => $until?->format('Y-m-d H:i:s'),
            'range' => $range,
            'type' => $type,
            'keyRange' => $keyRange,
        ];
    }

    public function getDateWiseAmount(array $range, string $type, object|array $amountArray): array
    {
        $dateWiseAmount = [];
        foreach ($range as $value) {
            $dateWiseAmount[$value] = usdToDefaultCurrency(amount: 0);
        }
        foreach ($range as $value) {
            if (count($amountArray) > 0) {
                $amountArray->map(function ($amount) use ($type, &$dateWiseAmount, $value) {
                    if ($amount[$type] == $value) {
                        $dateWiseAmount[$value] = usdToDefaultCurrency(amount: $amount['sums']);
                    }
                });
            }
        }

        return $dateWiseAmount;
    }

    public function getDateWiseAmountInUSD(array $range, string $type, object|array $amountArray): array
    {
        $dateWiseAmount = [];
        foreach ($range as $value) {
            $dateWiseAmount[$value] = 0;
        }
        foreach ($range as $value) {
            if (count($amountArray) > 0) {
                $amountArray->map(function ($amount) use ($type, &$dateWiseAmount, $value) {
                    if ($amount[$type] == $value) {
                        $dateWiseAmount[$value] = $amount['sums'];
                    }
                });
            }
        }

        return $dateWiseAmount;
    }
}
