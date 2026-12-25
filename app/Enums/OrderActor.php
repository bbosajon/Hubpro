<?php

namespace App\Enums;

enum OrderActor
{
    const ADMIN = 'admin';

    const VENDOR = 'vendor';

    const DELIVERY_MAN = 'delivery_man';

    const CUSTOMER = 'customer';

    const HISTORY_USER_TYPES = [
        self::ADMIN => 'admin',
        self::VENDOR => 'seller',
        self::DELIVERY_MAN => 'delivery_man',
        self::CUSTOMER => 'customer',
    ];

    const WALLET_RECEIVED_BY = [
        self::ADMIN => 'admin',
        self::VENDOR => 'seller',
        self::DELIVERY_MAN => 'delivery man',
    ];
}
