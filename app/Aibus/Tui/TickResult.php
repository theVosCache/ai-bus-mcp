<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

enum TickResult
{
    case Idle;
    case Redraw;
    case Quit;
}
