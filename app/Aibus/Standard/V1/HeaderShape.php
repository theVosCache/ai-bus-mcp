<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * What follows the type on line 1.
 */
enum HeaderShape
{
    /** `🤖 TYPE - project - TLDR` */
    case Project;

    /** `🤖 FYI - project - TLDR` or `🤖 FYI - TLDR` */
    case OptionalProject;

    /** `🤖 JOINED - ai@user` with an optional message after it */
    case Agent;

    /** `🤖 CHECK IN` with an optional message after it */
    case NoProject;
}
