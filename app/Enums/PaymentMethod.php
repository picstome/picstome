<?php

namespace App\Enums;

/**
 * How the client paid a booking.
 */
enum PaymentMethod: string
{
    case Card = 'card';
    case Bizum = 'bizum';
    case Cash = 'cash';
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::Card => __('Card'),
            self::Bizum => __('Bizum'),
            self::Cash => __('Cash'),
            self::Transfer => __('Bank transfer'),
        };
    }
}
