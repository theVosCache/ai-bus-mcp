<?php

declare(strict_types=1);

use App\Updater\GithubReleaseStrategy;
use Humbug\SelfUpdate\Updater;

/**
 * A strategy whose GitHub answers are given: url => body (an array is sent as JSON, null means HTTP 404).
 *
 * @param  array<string, mixed>  $answers
 */
function strategyWith(array $answers, ?string $local): GithubReleaseStrategy
{
    $strategy = new class($answers) extends GithubReleaseStrategy
    {
        /** @var list<string> */
        public array $asked = [];

        public function __construct(private array $answers) {}

        protected function get(string $url, bool $json = false): string
        {
            $this->asked[] = $url;
            $answer = $this->answers[$url] ?? null;

            return match (true) {
                $answer === null => $json ? '{}' : throw new RuntimeException("{$url} answered HTTP 404."),
                is_array($answer) => json_encode($answer),
                default => $answer,
            };
        }
    };
    $strategy->setCurrentLocalVersion($local);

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

const LATEST = 'https://api.github.com/repos/theVosCache/ai-bus-mcp/releases/latest';

beforeEach(function () {
    $home = useTemporaryHome();
    $this->phar = $home.'/aibus';
    file_put_contents($this->phar, 'old phar');
    $this->updater = new Updater($this->phar, false);
});

it('offers a newer release and downloads it when it matches the digest', function () {
    $strategy = strategyWith([
        LATEST => release('0.2.0'),
        'https://github.com/theVosCache/ai-bus-mcp/releases/download/0.2.0/aibus' => 'new phar',
    ], '0.1.0');

    expect($strategy->getCurrentRemoteVersion($this->updater))->toBe('0.2.0');

    $strategy->download($this->updater);
    expect(file_get_contents($this->updater->getTempPharFile()))->toBe('new phar');
});

it('takes a tag with a leading v', function () {
    expect(strategyWith([LATEST => release('v0.2.0')], '0.1.0')->getCurrentRemoteVersion($this->updater))->toBe('0.2.0');
});

it('has nothing to do when the release is not newer', function (string $local) {
    $strategy = strategyWith([LATEST => release('0.1.0')], $local);

    expect($strategy->getCurrentRemoteVersion($this->updater))->toBe($local);
})->with(['the same version' => '0.1.0', 'a newer version' => '0.2.0', 'a local build' => '2026.12.14.3', 'a manual CI build' => '2026.12.14.5-dev']);

it('says there is no release when the repository has none', function () {
    expect(strategyWith([], '0.1.0')->getCurrentRemoteVersion($this->updater))->toBeNull();
});

it('refuses a release without the aibus file', function () {
    strategyWith([LATEST => release('0.2.0', asset: 'other')], '0.1.0')->getCurrentRemoteVersion($this->updater);
})->throws(RuntimeException::class, "has no file 'aibus'");

it('refuses a download that does not match the digest, and writes nothing', function () {
    $strategy = strategyWith([
        LATEST => release('0.2.0', phar: 'new phar'),
        'https://github.com/theVosCache/ai-bus-mcp/releases/download/0.2.0/aibus' => 'tampered phar',
    ], '0.1.0');
    $strategy->getCurrentRemoteVersion($this->updater);

    expect(fn () => $strategy->download($this->updater))->toThrow(RuntimeException::class, 'does not match the SHA-256 digest')
        ->and($this->updater->getTempPharFile())->not->toBeFile();
});

it('refuses to download without a digest to check', function () {
    $strategy = strategyWith([LATEST => release('0.2.0', digest: null)], '0.1.0');
    $strategy->getCurrentRemoteVersion($this->updater);

    $strategy->download($this->updater);
})->throws(RuntimeException::class, 'no SHA-256 digest');

it('is the strategy self-update uses, for this repository', function () {
    expect(config('updater.strategy'))->toBe(GithubReleaseStrategy::class)
        ->and(config('updater.repository'))->toBe('theVosCache/ai-bus-mcp')
        ->and(config('updater.asset'))->toBe('aibus');
});
