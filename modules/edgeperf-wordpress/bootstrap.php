<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

// Loaded by the plugin entry file once YOOtheme Pro is known to be the active theme.
(new Plugin())->register();

return true; // the entry file looks for this: a file cut short above would do nothing, and say nothing
