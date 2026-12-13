<?php

declare(strict_types=1);

namespace App\Client;

use RuntimeException;

/**
 * The server closed the connection (it stopped or restarted). The client connects again once.
 */
final class ConnectionLost extends RuntimeException {}
