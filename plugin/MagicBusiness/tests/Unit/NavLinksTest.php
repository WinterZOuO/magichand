<?php

use MagicBusiness\Services\NavLinks;
use MagicBusiness\Services\Roles;
use PHPUnit\Framework\TestCase;

final class NavLinksTest extends TestCase
{
    private function render(Roles $roles): string
    {
        return NavLinks::html($roles, 'https://localhost:8443/', static fn (string $s): string => $s);
    }

    public function testAnonymousGetsNoLinks(): void
    {
        $this->assertSame('', $this->render(new Roles(0, false, null)));
    }

    public function testMemberSeesOnlyMemberPortal(): void
    {
        $html = $this->render(new Roles(2, false, null));
        $this->assertStringContainsString('https://localhost:8443/plugin/MagicBusiness/view/member/index.php', $html);
        $this->assertStringNotContainsString('/view/tutor/', $html);
        $this->assertStringNotContainsString('/view/admin/', $html);
    }

    public function testActiveAndSuspendedTutorsSeeTutorPortal(): void
    {
        $this->assertStringContainsString('/view/tutor/index.php', $this->render(new Roles(3, false, 'ACTIVE')));
        $this->assertStringContainsString('/view/tutor/index.php', $this->render(new Roles(3, false, 'SUSPENDED')));
        $this->assertStringNotContainsString('/view/admin/', $this->render(new Roles(3, false, 'ACTIVE')));
    }

    public function testAdminSeesAdminPortal(): void
    {
        $html = $this->render(new Roles(1, true, null));
        $this->assertStringContainsString('/view/admin/index.php', $html);
        $this->assertStringContainsString('/view/member/index.php', $html);
    }

    public function testLabelsAreEscaped(): void
    {
        $html = NavLinks::html(new Roles(2, false, null), 'https://x/', static fn (string $s): string => '<b>' . $s);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
    }
}
