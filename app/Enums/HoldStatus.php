<?php

namespace App\Enums;

enum HoldStatus: string
{
    case Active = 'active';
    case ConvertedToOrder = 'converted_to_order';
    case Expired = 'expired';
}
