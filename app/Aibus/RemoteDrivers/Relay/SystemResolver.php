<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers\Relay;

use React\Dns\Config\Config;
use React\Dns\Model\Message;
use React\Dns\Resolver\Factory;
use React\Dns\Resolver\ResolverInterface;
use React\Promise\PromiseInterface;
use RuntimeException;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Looks up host names without blocking the server, except local development names (`*.test`, `*.localhost`,
 * `*.local`): ReactPHP's DNS client asks a name server and does not see the system's own resolvers for those (Herd
 * answers `*.test` through /etc/resolver), so they go through the system lookup, which is fast for them and cached.
 */
final class SystemResolver implements ResolverInterface
{
    private const string LOCAL = '/\.(test|localhost|local)$/i';

    private ?ResolverInterface $dns = null;

    /** @var array<string, string> */
    private array $local = [];

    public function resolve($domain): PromiseInterface
    {
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return resolve($domain);
        }
        if (preg_match(self::LOCAL, (string) $domain) !== 1) {
            return $this->dns()->resolve($domain);
        }

        $ip = $this->local[$domain] ??= gethostbyname($domain);

        return $ip === $domain
            ? reject(new RuntimeException("The host {$domain} cannot be found."))
            : resolve($ip);
    }

    /**
     * @param  string  $domain
     * @param  int  $type
     * @return PromiseInterface<array<mixed>>
     */
    public function resolveAll($domain, $type): PromiseInterface
    {
        if (filter_var($domain, FILTER_VALIDATE_IP) === false && preg_match(self::LOCAL, (string) $domain) !== 1) {
            return $this->dns()->resolveAll($domain, $type);
        }
        if ($type !== Message::TYPE_A) {
            return reject(new RuntimeException("Only IPv4 addresses are looked up for {$domain}."));
        }

        return $this->resolve($domain)->then(fn (string $ip) => [$ip]);
    }

    private function dns(): ResolverInterface
    {
        return $this->dns ??= (new Factory)->createCached(Config::loadSystemConfigBlocking()->nameservers[0] ?? '1.1.1.1');
    }
}
