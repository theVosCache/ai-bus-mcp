<?php

$home = getenv('HOME') ?: getenv('USERPROFILE');
$userHome = $home ? rtrim($home, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.ai-bus' : storage_path('ai-bus');

return [

    /*
     * Where the bus keeps its data. The built PHAR uses $HOME/.ai-bus; a plain `php aibus` checkout keeps its data
     * in storage/ai-bus. AIBUS_HOME overrides both.
     */
    'home' => env('AIBUS_HOME', Phar::running() !== '' ? $userHome : storage_path('ai-bus')),

    /*
     * The person whose agents these are: the <user> in claude@<user>. Lowercase.
     */
    'person' => strtolower((string) env('AIBUS_PERSON', getenv('USER') ?: 'me')),

    /*
     * At most this many posts an hour per agent per bus.
     */
    'rate_per_hour' => (int) env('AIBUS_RATE_PER_HOUR', 30),

    /*
     * Items closed longer ago than this are removed with their events.
     */
    'retention_days' => (int) env('AIBUS_RETENTION_DAYS', 30),

    /*
     * The user's own home folder, where the AIs keep their settings and skills.
     */
    'user_home' => $home ?: storage_path(),

    /*
     * Where each AI reads skills, relative to the user's home folder (aibus skill:install). Claude Code reads
     * ~/.claude/skills/<name>/SKILL.md; the Codex and Hermes places are to be checked against the installed versions.
     */
    'skills' => [
        'claude' => '.claude/skills/aibus/SKILL.md',
        'codex' => '.codex/skills/aibus/SKILL.md',
        'hermes' => '.hermes/skills/aibus/SKILL.md',
    ],

    /*
     * Which AI an MCP client is, by the name it sends in the MCP handshake (clientInfo.name). An unknown client is
     * refused until it is added here.
     */
    'clients' => [
        'claude-code' => 'claude',
        'claude-ai' => 'claude',
        'codex-mcp-client' => 'codex',
        'codex' => 'codex',
        'hermes-agent' => 'hermes',
    ],

];
