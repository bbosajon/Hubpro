<?php

namespace App\Services\New;

use App\Models\OrderExpectedDeliveryHistory;
use App\Services\BaseService;
use Illuminate\Database\Eloquent\Model;

class OrderExpectedDeliveryHistoryService extends BaseService
{
    public function __construct(OrderExpectedDeliveryHistory $orderExpectedDeliveryHistory)
    {
        parent::__construct($orderExpectedDeliveryHistory);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create([
            'order_id' => $data['order_id'],
            'user_id' => $data['user_id'],
            'user_type' => $data['user_type'],
            'expected_delivery_date' => $data['expected_delivery_date'],
            'cause' => $data['cause'] ?? null,
        ]);
    }
}
