<?php

namespace MagicBusiness\Services;

use MagicBusiness\Controllers\Portal\Html;

/**
 * Sidebar links to the three MagicHand portals, shown through AVideo's navBarButtons() hook
 * (view/include/navbarSidebar.php, inside the signed-in block). Links are only a convenience:
 * every portal still checks the role on the server for each request.
 */
final class NavLinks
{
    /**
     * @param callable(string):string $translate AVideo's __() in production, identity in tests
     */
    public static function html(Roles $roles, string $siteRootUrl, callable $translate): string
    {
        if (!$roles->isSignedIn()) {
            return '';
        }
        $base = rtrim($siteRootUrl, '/') . '/plugin/MagicBusiness/view/';
        $links = [['member', 'fas fa-id-card', 'MagicHand Member Portal']];
        if ($roles->isActiveTutor() || $roles->isSuspendedTutor()) {
            $links[] = ['tutor', 'fas fa-chalkboard-teacher', 'MagicHand Tutor Portal'];
        }
        if ($roles->isAdmin) {
            $links[] = ['admin', 'fas fa-briefcase', 'MagicHand Admin Portal'];
        }
        $out = '';
        foreach ($links as [$portal, $icon, $label]) {
            $out .= '<li><div><a href="' . Html::e($base . $portal . '/index.php') . '" class="btn btn-default btn-block" style="border-radius: 0;">'
                . '<i class="' . Html::e($icon) . '"></i> <span class="menuLabel">' . Html::e($translate($label)) . '</span></a></div></li>';
        }
        return $out;
    }
}
