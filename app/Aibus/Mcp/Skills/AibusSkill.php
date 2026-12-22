<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Skills;

use App\Aibus\Skill\SkillText;
use App\Aibus\Skill\Standard;
use App\Aibus\Support\Disks;
use Laravel\Mcp\Server\Skills\InlineSkill;

/**
 * The aibus skill served by the bus MCP server (skill://aibus/SKILL.md): the full skill text plus the message
 * standard as files under standard/. It always matches the running aibus, unlike a file installed earlier.
 */
class AibusSkill extends InlineSkill
{
    public function __construct(SkillText $text)
    {
        $internal = Disks::internal();
        $files = [];
        foreach ($internal->allFiles('standard') as $path) {
            $files[$path] = (string) $internal->get($path);
        }

        parent::__construct('aibus', SkillText::DESCRIPTION, $text->render('standard/v'.Standard::LATEST.'/ (files of this skill)'), $files);
    }
}
