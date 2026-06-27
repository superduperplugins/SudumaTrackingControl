<?php

/**
 * Super Duper Tracking Control
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Piwik\Plugins\SudumaTrackingControl;

use Piwik\Menu\MenuAdmin;
use Piwik\Piwik;
use Piwik\Plugin\Manager;

/**
 * Admin-Menüeintrag „Tracking-Kontrolle" unter der Gruppe „Super Duper".
 *
 * Sichtbar für Superuser immer; für Nicht-Superuser (Site-Admins) NUR, wenn
 * SudumaCore aktiv ist (Suite-Modus) — sonst (Standalone) superuser-only.
 */
class Menu extends \Piwik\Plugin\Menu
{
    public function configureAdminMenu(MenuAdmin $menu): void
    {
        if (!$this->mayAccess()) {
            return;
        }
        $menu->addItem(
            'SudumaTrackingControl_AdminCategory',
            'SudumaTrackingControl_MenuTitle',
            $this->urlForAction('index'),
            30
        );
    }

    private function mayAccess(): bool
    {
        if (Piwik::hasUserSuperUserAccess()) {
            return true;
        }
        try {
            return Manager::getInstance()->isPluginActivated('SudumaCore') && Piwik::isUserHasSomeAdminAccess();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
