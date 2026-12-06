<?php
/**
 * mcp.php — the MCP endpoint at a path with no trailing slash and no directory
 * lookup involved.
 *
 * A client that POSTs to .../mcp without the slash may be redirected
 * by Apache, and a redirect turns a POST into a GET in most HTTP clients. This
 * file is an exact match, so nothing is ever redirected — true whether this
 * app lives at a domain's root (simulaicra.com/mcp.php) or under a subfolder
 * (example.com/robot-world/mcp.php).
 */
require __DIR__ . '/mcp/index.php';
