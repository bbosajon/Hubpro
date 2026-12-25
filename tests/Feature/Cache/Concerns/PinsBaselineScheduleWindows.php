<?php

namespace Tests\Feature\Cache\Concerns;

use Illuminate\Support\Facades\DB;

trait PinsBaselineScheduleWindows
{
    private const BASELINE_RECORDED_ON = '2026-11-11';

    private const BASELINE_SCHEDULE_SHIFT_YEARS = 73;

    private const BASELINE_SCHEDULED_TABLES = ['flash_deals', 'campaigns'];

    private function pinScheduleWindowsAsRecorded(): void
    {
        $shiftedColumn = fn (string $column) => DB::raw("DATE_ADD({$column}, INTERVAL ".self::BASELINE_SCHEDULE_SHIFT_YEARS.' YEAR)');

        foreach (self::BASELINE_SCHEDULED_TABLES as $table) {
            DB::table($table)->where('start_date', '>', self::BASELINE_RECORDED_ON)->update(['start_date' => $shiftedColumn('start_date')]);
            DB::table($table)->where('end_date', '>=', self::BASELINE_RECORDED_ON)->update(['end_date' => $shiftedColumn('end_date')]);
        }
    }
}
