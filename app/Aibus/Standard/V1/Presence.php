<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * Whether a part of a message (such as the body) is required, optional or not allowed.
 */
enum Presence
{
    case Required;
    case Optional;
    case None;
}
