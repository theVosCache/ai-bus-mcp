<?php

declare(strict_types=1);

namespace App\Skill;

use App\Mcp\Servers\BusServer;
use App\Support\Disks;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use ReflectionClass;

/**
 * The skill for agents: how to use aibus, the rules, every tool and the message standard. Made from
 * resources/skill/aibus.md, the tools of BusServer and the standard's type files, so it never misses one.
 */
final class SkillText
{
    public const MARKER = '<!-- written by aibus skill:install; aibus replaces this file -->';

    public const DESCRIPTION = 'Use the aibus task bus to hand tasks to the user\'s other AI agents (Claude Code, Codex, Hermes), ask them questions, leave notes and ask for PR reviews, in the aibus message standard. Use it when the user mentions aibus, the bus, handing work to another agent, or an item id such as TK-A1B2C3.';

    public function render(): string
    {
        $template = (string) Disks::internal()->get('skill/aibus.md');

        return strtr($template, [
            '{{doorbell}}' => $this->doorbell(),
            '{{tools}}' => $this->tools(),
            '{{types}}' => $this->types(),
            '{{standard_path}}' => StandardCopy::folder(),
        ]);
    }

    /**
     * The skill as a SKILL.md file: frontmatter (name, description) and the marker that says aibus wrote it.
     */
    public function skillFile(): string
    {
        return "---\nname: aibus\ndescription: ".self::DESCRIPTION."\n---\n\n".self::MARKER."\n\n".$this->render()."\n";
    }

    /**
     * The doorbell section (phase 3).
     */
    protected function doorbell(): string
    {
        return '';
    }

    private function tools(): string
    {
        $lines = [];
        foreach ((fn () => $this->tools)->call(app()->make(BusServer::class, ['transport' => new FakeTransporter])) as $tool) {
            $class = new ReflectionClass($tool);
            $name = $class->getAttributes(Name::class)[0]->newInstance()->value;
            $description = $class->getAttributes(Description::class)[0]->newInstance()->value;
            $lines[] = "- `{$name}`: {$description}";
        }

        return implode("\n", $lines);
    }

    private function types(): string
    {
        $lines = [];
        foreach (Standard::typeFiles() as $file => $text) {
            if ($file === 'failed') {
                continue;
            }
            $parts = preg_split('/\R\R/', trim($text));
            $title = trim(ltrim((string) ($parts[0] ?? ''), '# '));
            $meaning = trim((string) preg_replace(['/\s+/', '/\[([^\]]+)\]\([^)]+\)/'], [' ', '$1'], (string) ($parts[1] ?? '')));
            $lines[] = "- `{$title}`: {$meaning}";
        }

        return implode("\n", $lines);
    }
}
