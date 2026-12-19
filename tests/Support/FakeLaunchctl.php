<?php

declare(strict_types=1);

namespace Tests\Support;

use TheVosCache\McpSuite\Service\Launchd\Launchctl;

/**
 * launchctl without launchd: records the calls, answers with the given exit code for bootstrap.
 */
final class FakeLaunchctl implements Launchctl
{
    /** @var list<list<string>> */
    public array $calls = [];

    public function __construct(private readonly int $bootstrapCode = 0, private readonly string $bootstrapOutput = '') {}

    public function run(array $arguments): array
    {
        $this->calls[] = $arguments;

        return $arguments[0] === 'bootstrap' ? [$this->bootstrapCode, $this->bootstrapOutput] : [0, ''];
    }

    public function domain(): string
    {
        return 'gui/501';
    }
}
