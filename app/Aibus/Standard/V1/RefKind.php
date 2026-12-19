<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

enum RefKind
{
    /** `KEY - TITLE - LINK` */
    case Issue;

    /** `<repo>` or `<repo>:<path>`, optionally `#<line>`, then ` - LINK` */
    case Repo;

    /** A link on its own */
    case Link;

    /** The id of another message on the bus */
    case Message;
}
