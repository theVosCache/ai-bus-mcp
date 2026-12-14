<?php

declare(strict_types=1);

namespace App\Updater;

use Humbug\SelfUpdate\Updater;
use LaravelZero\Framework\Components\Updater\Strategy\StrategyInterface;
use RuntimeException;

/**
 * Where `aibus self-update` gets a new PHAR: the latest release of the aibus repository on GitHub, its asset `aibus`.
 * Laravel Zero's own GitHub strategies look the versions up on Packagist, where aibus is not.
 *
 * Only a newer version is offered (the updater itself only checks that the version differs), so a local build such
 * as 2026.12.14.3 is never replaced by an older release. The download must match the SHA-256 digest GitHub gives
 * for the asset; the updater then checks that it opens as a PHAR before it replaces the running one.
 */
class GithubReleaseStrategy implements StrategyInterface
{
    private ?string $localVersion = null;

    private ?string $assetUrl = null;

    private ?string $digest = null;

    private ?string $latest = null;

    public function setPackageName($name): void
    {
        // The repository comes from config('updater.repository'), not from composer.json's name.
    }

    public function setCurrentLocalVersion($version): void
    {
        $this->localVersion = $version === null ? null : (string) $version;
    }

    public function getCurrentLocalVersion(Updater $updater): ?string
    {
        return $this->localVersion;
    }

    /**
     * The version to update to: the latest release when it is newer than this one, else this one (nothing to do).
     * Null when the repository has no release.
     */
    public function getCurrentRemoteVersion(Updater $updater): ?string
    {
        $repository = (string) config('updater.repository');
        $release = json_decode($this->get("https://api.github.com/repos/{$repository}/releases/latest", json: true), true);
        if (! is_array($release) || ! isset($release['tag_name'])) {
            return null;
        }

        $version = ltrim((string) $release['tag_name'], 'v');
        $this->latest = $version;
        if (! self::isVersion($version) || ! $this->isNewer($version)) {
            return $this->localVersion;
        }

        $asset = (string) config('updater.asset');
        foreach ($release['assets'] ?? [] as $candidate) {
            if (($candidate['name'] ?? null) === $asset) {
                $this->assetUrl = (string) $candidate['browser_download_url'];
                $this->digest = isset($candidate['digest']) ? (string) $candidate['digest'] : null;

                return $version;
            }
        }

        throw new RuntimeException("Release {$release['tag_name']} of {$repository} has no file '{$asset}' to update to.");
    }

    /**
     * The latest release's version, once getCurrentRemoteVersion() asked GitHub; null when there is none.
     */
    public function latestRelease(): ?string
    {
        return $this->latest;
    }

    public function download(Updater $updater): void
    {
        if ($this->assetUrl === null) {
            throw new RuntimeException('There is no release to download; look for one first.');
        }
        if ($this->digest === null || ! str_starts_with($this->digest, 'sha256:')) {
            throw new RuntimeException('GitHub gave no SHA-256 digest for the release file, so it cannot be checked. Nothing was changed.');
        }

        $phar = $this->get($this->assetUrl);
        if (! hash_equals(substr($this->digest, 7), hash('sha256', $phar))) {
            throw new RuntimeException('The downloaded file does not match the SHA-256 digest of the release. Nothing was changed.');
        }

        file_put_contents($updater->getTempPharFile(), $phar);
    }

    /**
     * Whether the release is newer than this build. A local build, versioned by its date (YYYY.MM.DD.N), is never
     * replaced by a release; get a release by downloading it.
     */
    private function isNewer(string $version): bool
    {
        return match (true) {
            $this->localVersion === null => true,
            self::isVersion($this->localVersion) => version_compare($version, $this->localVersion, '>'),
            default => preg_match('/^\d{4}\.\d{2}\.\d{2}\./', $this->localVersion) !== 1,
        };
    }

    private static function isVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $version) === 1;
    }

    /**
     * One HTTPS GET. Tests replace this.
     */
    protected function get(string $url, bool $json = false): string
    {
        $context = stream_context_create(['http' => [
            'header' => "User-Agent: aibus-self-update\r\n".($json ? "Accept: application/vnd.github+json\r\n" : ''),
            'timeout' => 30,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);
        // After a redirect (release files are) the headers of every response are there; the last status line counts.
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s(\d{3})/', $header, $match)) {
                $status = (int) $match[1];
            }
        }

        if ($body === false || $status === 0) {
            throw new RuntimeException("Could not reach {$url}. Check the network and try again.");
        }
        if ($status === 404 && $json) {
            return '{}';
        }
        if ($status >= 400) {
            throw new RuntimeException("{$url} answered HTTP {$status}.".($status === 403 ? ' GitHub may be limiting requests; try again later.' : ''));
        }

        return $body;
    }
}
