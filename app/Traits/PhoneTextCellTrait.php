<?php

namespace App\Traits;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

trait PhoneTextCellTrait
{
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && preg_match('/^\+?\d{10,}$/', $value) === 1) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
