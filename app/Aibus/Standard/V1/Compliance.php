<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

enum Compliance
{
    /** A 🤖 message that follows the standard. */
    case Standard;

    /** A 🤖 message that does not: kept, marked, and it changes nothing. */
    case NotStandard;

    /** A message without 🤖, written by a person: no type, read as information. */
    case Person;
}
