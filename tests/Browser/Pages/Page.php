<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Browser\Pages;

use Laravel\Dusk\Page as BasePage;

abstract class Page extends BasePage
{
    /**
     * Get the global element shortcuts for the site.
     */
    public static function siteElements(): array
    {
        return [
            '@element' => '#selector',
        ];
    }
}
