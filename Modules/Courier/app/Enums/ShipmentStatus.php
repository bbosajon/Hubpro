<?php

namespace Modules\Courier\app\Enums;

enum ShipmentStatus: string
{
    case Pending = 'pending';
    case PickupRequested = 'pickup_requested';
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case AtHub = 'at_hub';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case PartialDelivered = 'partial_delivered';
    case ReturnInitiated = 'return_initiated';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case OnHold = 'on_hold';
    case Failed = 'failed';
    case Unknown = 'unknown';

    public const SETTLED = [
        self::Delivered,
        self::PartialDelivered,
        self::Returned,
        self::Cancelled,
        self::Failed,
    ];

    public function isSettled(): bool
    {
        return in_array($this, self::SETTLED, true);
    }

    public function regressesFrom(self $storedStatus): bool
    {
        if ($this === self::Unknown || $this === $storedStatus) {
            return false;
        }

        if ($storedStatus->isSettled()) {
            return true;
        }

        $progressRank = $this->progressRank();
        $storedProgressRank = $storedStatus->progressRank();

        return $progressRank !== null && $storedProgressRank !== null && $progressRank < $storedProgressRank;
    }

    private function progressRank(): ?int
    {
        return match ($this) {
            self::Pending => 0,
            self::PickupRequested => 1,
            self::PickedUp => 2,
            self::InTransit, self::AtHub => 3,
            self::OutForDelivery => 4,
            self::ReturnInitiated => 5,
            self::Delivered, self::PartialDelivered, self::Returned, self::Cancelled, self::Failed => 6,
            self::OnHold, self::Unknown => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::PartialDelivered => 'Partially Delivered',
            self::Unknown => 'Not Reported Yet',
            default => ucwords(str_replace('_', ' ', $this->value)),
        };
    }

    public function translatedLabel(): string
    {
        return match ($this) {
            self::Pending => translate('Pending'),
            self::PickupRequested => translate('Pickup requested'),
            self::PickedUp => translate('Picked up'),
            self::InTransit => translate('In transit'),
            self::AtHub => translate('At hub'),
            self::OutForDelivery => translate('Out for delivery'),
            self::Delivered => translate('Delivered'),
            self::PartialDelivered => translate('Partially delivered'),
            self::ReturnInitiated => translate('Return initiated'),
            self::Returned => translate('Returned'),
            self::Cancelled => translate('Cancelled'),
            self::OnHold => translate('On hold'),
            self::Failed => translate('Failed'),
            self::Unknown => translate('Not reported yet'),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Delivered => 'success',
            self::Cancelled, self::Failed, self::Returned => 'danger',
            self::OnHold, self::ReturnInitiated, self::PartialDelivered => 'warning',
            self::Unknown, self::Pending => 'neutral',
            default => 'info',
        };
    }
}
