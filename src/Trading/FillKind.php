<?php

namespace App\Trading;

enum FillKind: string
{
    case Trade = 'trade';
    case Exercise = 'exercise';
    case Assignment = 'assignment';
    case Expiration = 'expiration';
    case Liquidation = 'liquidation';
}
