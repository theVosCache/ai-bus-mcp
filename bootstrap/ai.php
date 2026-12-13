<?php

use App\Mcp\Servers\BusServer;
use Laravel\Mcp\Facades\Mcp;

// Start with `aibus mcp:start bus`.
Mcp::local('bus', BusServer::class);
