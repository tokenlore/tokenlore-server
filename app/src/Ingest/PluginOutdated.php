<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

// Delivery of a plugin older than the minimum version (Limits::MIN_PLUGIN_VERSION): the handler answers with 426
// {"error":"plugin_outdated","min_plugin_version":…} (section "Minimum version" in protocol/doc.md).
final class PluginOutdated extends \RuntimeException
{
}
