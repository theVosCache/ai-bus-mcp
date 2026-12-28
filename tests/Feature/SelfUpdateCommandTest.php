<?php

declare(strict_types=1);

use App\Aibus\Lifecycle\StopServiceAfterUpdate;
use Humbug\SelfUpdate\Updater;
use LaravelZero\Framework\Components\Updater\SelfUpdateCommand as LaravelZeroSelfUpdate;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use TheVosCache\McpSuite\Common\Commands\SelfUpdateCommand;
use TheVosCache\McpSuite\Common\Setup\SetupGuard;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Common\Update\GhHttpGet;
use TheVosCache\McpSuite\Common\Update\GithubReleaseStrategy;
use TheVosCache\McpSuite\Common\Update\HttpGet;

// Updating itself only happens in the built PHAR, so a test cannot swap one; the common package tests the updater,
// these tests check that aibus's self-update asks aibus's releases and stops the server after the swap.

const LATEST = 'https://api.github.com/repos/theVosCache/ai-bus-mcp/releases/latest';

/**
 * The strategy self-update uses, with a GitHub whose answers are given: url => body (an array is sent as JSON, null
 * means HTTP 404).
 *
 * @param  array<string, mixed>  $answers
 */
function strategyWith(array $answers, ?string $local): GithubReleaseStrategy
{
    app()->instance(HttpGet::class, new class($answers) implements HttpGet
    {
        public function __construct(private array $answers) {}

        public function get(string $url, bool $json = false): string
        {
            $answer = $this->answers[$url] ?? null;

            return match (true) {
                $answer === null => $json ? '{}' : throw new RuntimeException("{$url} answered HTTP 404."),
                is_array($answer) => (string) json_encode($answer),
                default => $answer,
            };
        }
    });
    app()->forgetInstance(GithubReleaseStrategy::class);
    $strategy = app(GithubReleaseStrategy::class);
    if ($local !== null) {
        $strategy->setCurrentLocalVersion($local);
    }

    return $strategy;
}

/**
 * @return array<string, mixed>
 */
function release(string $tag, string $phar = 'new phar', ?string $digest = 'default', string $asset = 'aibus'): array
{
    return ['tag_name' => $tag, 'assets' => [[
        'name' => $asset,
        'browser_download_url' => "https://github.com/theVosCache/ai-bus-mcp/releases/download/{$tag}/{$asset}",
        'digest' => $digest === 'default' ? 'sha256:'.hash('sha256', $phar) : $digest,
    ]]];
}

beforeEach(function () {
    $home = useTemporaryHome();
    $this->phar = $home.'/aibus';
    file_put_contents($this->phar, 'old phar');
    $this->updater = new Updater($this->phar, false);
});

it('updates only the built aibus, not a checkout', function () {
    $this->artisan('self-update')->expectsOutputToContain('Only the built aibus updates itself')->assertExitCode(1);
});

it('is the common package\'s self-update, not Laravel Zero\'s, and runs before setup', function () {
    expect(config('commands.remove'))->toContain(LaravelZeroSelfUpdate::class)
        ->and(Artisan::all()['self-update'] ?? null)->toBeInstanceOf(SelfUpdateCommand::class)
        ->and(SetupGuard::ALWAYS)->toContain('self-update');
});

it('asks GitHub through the gh CLI first (the common package decides how)', function () {
    expect(app(HttpGet::class))->toBeInstanceOf(GhHttpGet::class);
});

it('installs a newer aibus release when it matches the digest', function () {
    $strategy = strategyWith([
        LATEST => release('0.5.0'),
        'https://github.com/theVosCache/ai-bus-mcp/releases/download/0.5.0/aibus' => 'new phar',
    ], '0.4.0');

    expect($strategy->getCurrentRemoteVersion($this->updater))->toBe('0.5.0');

    $strategy->download($this->updater);
    expect(file_get_contents($this->updater->getTempPharFile()))->toBe('new phar');
});

it('takes a version with a build number', function () {
    expect(strategyWith([LATEST => release('0.5.0')], '0.4.1-dev+2026.12.19.2')->getCurrentRemoteVersion($this->updater))->toBe('0.5.0');
});

it('has nothing to do when the release is not newer', function (string $local) {
    expect(strategyWith([LATEST => release('0.5.0')], $local)->getCurrentRemoteVersion($this->updater))->toBe($local);
})->with(['the same version' => '0.5.0', 'a newer version' => '0.6.0', 'an old local build' => '2026.12.14.3']);

it('refuses a release without the aibus file', function () {
    strategyWith([LATEST => release('0.5.0', asset: 'other')], '0.4.0')->getCurrentRemoteVersion($this->updater);
})->throws(RuntimeException::class, "has no file 'aibus'");

it('refuses a download that does not match the digest, and writes nothing', function () {
    $strategy = strategyWith([
        LATEST => release('0.5.0', phar: 'new phar'),
        'https://github.com/theVosCache/ai-bus-mcp/releases/download/0.5.0/aibus' => 'tampered phar',
    ], '0.4.0');
    $strategy->getCurrentRemoteVersion($this->updater);

    expect(fn () => $strategy->download($this->updater))->toThrow(RuntimeException::class, 'does not match the SHA-256 digest')
        ->and($this->updater->getTempPharFile())->not->toBeFile();
});

it('refuses to download without a digest to check', function () {
    $strategy = strategyWith([LATEST => release('0.5.0', digest: null)], '0.4.0');
    $strategy->getCurrentRemoteVersion($this->updater);

    $strategy->download($this->updater);
})->throws(RuntimeException::class, 'no SHA-256 digest');

it('stops the running server after the swap', function () {
    startServer();
    $hook = app(AfterUpdate::class);
    expect($hook)->toBeInstanceOf(StopServiceAfterUpdate::class);

    $hook->prepare();
    $hook->afterSwap();

    $until = microtime(true) + 5;
    while (file_exists(config('aibus.home').'/aibus.sock') && microtime(true) < $until) {
        usleep(50_000);
    }
    expect(config('aibus.home').'/aibus.sock')->not->toBeFile()
        ->and($hook->message())->toContain('Stopped the aibus server')
        // The common package says this one, once.
        ->and($hook->message())->not->toContain('Restart your AI sessions');
});

it('stops the server also when it restarted during the download, with only the classes loaded before the swap', function () {
    startServer();
    // A process of its own: here other tests have loaded the classes already. After the swap nothing can be loaded.
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $hook = $app->make(TheVosCache\McpSuite\Common\Update\AfterUpdate::class);
        $hook->prepare();
        echo "prepared\n";
        fgets(STDIN);
        foreach (spl_autoload_functions() as $loader) {
            spl_autoload_unregister($loader);
        }
        $hook->afterSwap();
        echo $hook->message();
        PHP;
    $input = new InputStream;
    $update = new Process([PHP_BINARY, '-r', $script], base_path(), ['AIBUS_HOME' => config('aibus.home')], $input, 20);
    $update->start();
    $update->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'prepared'));

    stopServers();
    startServer();
    $input->write("swapped\n");
    $input->close();
    $update->wait();

    expect($update->getOutput())->toContain('Stopped the aibus server');
});

it('says nothing about a server when none runs', function () {
    $hook = app(AfterUpdate::class);
    $hook->prepare();
    $hook->afterSwap();

    expect($hook->message())->toBe('');
});
