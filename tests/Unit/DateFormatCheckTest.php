<?php

namespace Tests\Unit;

use Tests\TestCase;

class DateFormatCheckTest extends TestCase
{
    public function test_well_formed_values_pass(): void
    {
        $this->assertTrue(checkDateFormatInMDY('10/27/2026'));
        $this->assertTrue(checkDateFormatInMDYAndTime('10/27/2026 09:30:00 AM'));
        $this->assertTrue(checkTimeFormatInRequestTime('09:30:00 PM'));
    }

    public function test_malformed_strings_are_rejected(): void
    {
        $this->assertFalse(checkDateFormatInMDY('2026-10-27'));
        $this->assertFalse(checkDateFormatInMDYAndTime('not a date'));
        $this->assertFalse(checkTimeFormatInRequestTime('25:99'));
    }

    public function test_array_input_is_rejected_instead_of_throwing(): void
    {
        $this->assertFalse(checkDateFormatInMDY(['x']));
        $this->assertFalse(checkDateFormatInMDYAndTime(['x']));
        $this->assertFalse(checkTimeFormatInRequestTime(['x']));
    }
}
