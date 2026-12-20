<?php

namespace App\Game;

enum GameStatus: string
{
    case Active = 'active';
    case Finished = 'finished';
    case Bankrupt = 'bankrupt';
}
