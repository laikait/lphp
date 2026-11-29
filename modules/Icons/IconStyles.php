<?php

declare(strict_types=1);

namespace App\Modules\Icons;

use App\Engine\Asset\AssetManager;

/** @internal Styles used by the icon template helper. */
final class IconStyles
{
    public function __construct(private readonly AssetManager $assets) {}

    public function link(): string
    {
        $url = $this->assets->module('Icons', 'icons.css');

        return '<link rel="stylesheet" href="' . \htmlspecialchars($url, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '">';
    }
}
