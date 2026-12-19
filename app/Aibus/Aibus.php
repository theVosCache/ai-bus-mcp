<?php

declare(strict_types=1);

namespace App\Aibus;

use TheVosCache\McpSuite\Common\Tool;

/**
 * Who this tool is, for the shared packages: the command name, the home folder (~/.ai-bus, as before the packages),
 * the settings prefix (AIBUS_) and where its releases come from.
 */
final class Aibus
{
    public const string NAME = 'aibus';

    public static function tool(): Tool
    {
        return new Tool(
            self::NAME,
            homeFolder: '.ai-bus',
            repository: 'theVosCache/ai-bus-mcp',
            asset: self::NAME,
        );
    }
}
