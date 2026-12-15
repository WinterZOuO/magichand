<?php

use MagicBusiness\Controllers\Portal\AdminPortal;
use PHPUnit\Framework\TestCase;

/**
 * Review fix A8: the documentation describes the administrator navigation (docs/frontend/THEME.md, section 9.2) and an earlier
 * version of it named a number that was wrong (14 tabs; there are 15). The documentation no longer states a number; this test pins
 * the real list instead, so a page that is added or removed shows up here and the documentation is reviewed together with it.
 */
final class AdminPortalPagesTest extends TestCase
{
    /** @return array<string,array{0:string,1:string,2:bool}> page key => [key, label, shown in the navigation] */
    private function pages(): array
    {
        $portal = (new ReflectionClass(AdminPortal::class))->newInstanceWithoutConstructor();
        return (new ReflectionMethod($portal, 'pages'))->invoke($portal);
    }

    public function testTheNavigationShowsExactlyTheseAdminPages(): void
    {
        $shown = array_keys(array_filter($this->pages(), static function (array $page): bool {
            return $page[2];
        }));
        $this->assertSame(
            ['dashboard', 'members', 'tutors', 'applications', 'videos', 'plans', 'orders', 'payments', 'transactions', 'commissions', 'payouts', 'referrals', 'settings', 'reconciliation', 'audit'],
            $shown,
            'the admin tabs changed: update this list AND check docs/frontend/THEME.md section 9.2 (it must not name a wrong number)'
        );
        $this->assertCount(15, $shown);
    }

    public function testDetailPagesExistButAreNotTabs(): void
    {
        $hidden = array_keys(array_filter($this->pages(), static function (array $page): bool {
            return !$page[2];
        }));
        $this->assertSame(['member', 'tutor', 'order', 'payout'], $hidden);
    }

    public function testEveryEntryIsKeyedByItsOwnName(): void
    {
        foreach ($this->pages() as $key => $page) {
            $this->assertSame($key, $page[0], 'the page key and the first element agree');
            $this->assertNotSame('', $page[1], 'every page has a label');
        }
    }
}
