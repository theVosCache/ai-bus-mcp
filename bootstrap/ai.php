<?php

use App\Aibus\Mcp\BusServer;
use Laravel\Mcp\Facades\Mcp;

// Start with `aibus mcp:start bus`.
Mcp::local('bus', BusServer::class);
