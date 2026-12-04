<?php

use MagicBusiness\Controllers\Portal\Request;
use MagicBusiness\Controllers\Portal\Response;
use MagicBusiness\Services\Csrf;

/**
 * Authorization model of the three portals: who may open which page and run which action, CSRF and Origin, rate limits,
 * and the isolation of one member's / tutor's records from another's. These tests walk EVERY declared page and action of
 * each portal (Portal::routes()), so a new page or action cannot be added without being gated.
 */
final class PortalAuthzTest extends PortalTestCase
{
    /** @var int */
    private $suspended;
    /** @var int */
    private $otherTutor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->suspended = $this->makeTutor('sleepy');
        $this->c->tutors()->suspend($this->admin($this->root), $this->suspended, 'test');
        $this->otherTutor = $this->makeTutor('tutor_two');
    }

    // ----------------------------------------------------------------------------- anonymous ----

    public function testAnonymousVisitorsAreSentToLoginOrRefused(): void
    {
        foreach (['member', 'tutor', 'admin'] as $name) {
            $routes = $this->portal($name)->routes();
            $this->assertNotEmpty($routes['pages']);
            foreach ($routes['pages'] as $page) {
                $this->assertRefused($this->get($name, $page, 0), 401, 'unauthenticated', "$name/$page as JSON");
                $html = $this->portal($name)->handle($this->request('GET', [Request::PAGE_PARAM => $page], [], 0, false));
                $this->assertSame(Response::REDIRECT, $html->kind, "$name/$page as HTML");
                $this->assertStringStartsWith(self::BASE . 'user', $html->location);
            }
            foreach ($routes['actions'] as $action) {
                $this->assertRefused($this->post($name, $action, 0, [], ['csrf' => null]), 401, 'unauthenticated', "$name/$action");
            }
        }
    }

    // ---------------------------------------------------------------------------- role gates ----

    /** @return array<string,array{0:string,1:int}> portal gate => [portal, a user who must be refused] */
    private function deniedUsers(): array
    {
        return [
            'tutor portal: plain member' => ['tutor', $this->buyer],
            'tutor portal: administrator who is not a tutor' => ['tutor', $this->root],
            'admin portal: plain member' => ['admin', $this->buyer],
            'admin portal: active tutor' => ['admin', $this->tutor],
            'admin portal: suspended tutor' => ['admin', $this->suspended],
        ];
    }

    public function testEveryPageAndActionIsRefusedToTheWrongRole(): void
    {
        $before = [$this->rows('mh_audit_logs'), $this->rows('mh_orders'), $this->rows('mh_payout_requests'), $this->rows('mh_tutor_profiles'), $this->rows('mh_membership_plans'), $this->rows('mh_commission_rules')];
        foreach ($this->deniedUsers() as $label => [$portal, $user]) {
            $routes = $this->portal($portal)->routes();
            foreach ($routes['pages'] as $page) {
                $this->assertRefused($this->get($portal, $page, $user), 403, 'forbidden', "$label GET $page");
            }
            foreach ($routes['actions'] as $action) {
                // With a perfectly valid token: the role gate must stop the request, not the CSRF check.
                $this->assertRefused($this->post($portal, $action, $user, ['users_id' => $this->buyer, 'videos_id' => $this->video, 'payout_id' => 1]), 403, 'forbidden', "$label POST $action");
            }
        }
        $after = [$this->rows('mh_audit_logs'), $this->rows('mh_orders'), $this->rows('mh_payout_requests'), $this->rows('mh_tutor_profiles'), $this->rows('mh_membership_plans'), $this->rows('mh_commission_rules')];
        $this->assertSame($before, $after, 'refused requests must not change anything');
    }

    public function testAllowedRolesNeverCauseServerErrors(): void
    {
        $allowed = [['member', $this->buyer], ['member', $this->tutor], ['member', $this->root], ['tutor', $this->tutor], ['tutor', $this->suspended], ['admin', $this->root]];
        foreach ($allowed as [$portal, $user]) {
            foreach ($this->portal($portal)->routes()['pages'] as $page) {
                $r = $this->get($portal, $page, $user);
                // Pages that need an id answer 404/422 without one; nothing may be a server error.
                $this->assertContains($r->status, [200, 404, 422], "$portal/$page for user $user: " . json_encode($r->payload));
            }
        }
    }

    public function testSuspendedTutorCanReadButChangeNothing(): void
    {
        foreach (['dashboard', 'videos', 'sales', 'earnings', 'wallet', 'payouts', 'profile'] as $page) {
            $this->assertSame(200, $this->get('tutor', $page, $this->suspended)->status, $page);
        }
        $facts = $this->facts($this->get('tutor', 'dashboard', $this->suspended));
        $this->assertSame('SUSPENDED', $facts['status']);
        $profilesBefore = $this->rows('mh_tutor_profiles', "display_name = 'Sleepy'");
        foreach ($this->portal('tutor')->routes()['actions'] as $action) {
            $this->assertRefused($this->post('tutor', $action, $this->suspended, ['display_name' => 'Hacked', 'amount' => '100', 'videos_id' => 1]), 403, 'forbidden', $action);
        }
        $this->assertSame($profilesBefore, $this->rows('mh_tutor_profiles', "display_name = 'Sleepy'"));
        $this->assertSame(0, $this->rows('mh_payout_requests'));
    }

    public function testRolesComeFromTheDatabaseOnEveryRequest(): void
    {
        $this->assertRefused($this->get('tutor', 'dashboard', $this->buyer), 403, 'forbidden');
        $this->c->tutors()->adminCreate($this->admin($this->root), $this->buyer, 'Promoted');
        $this->assertSame(200, $this->get('tutor', 'dashboard', $this->buyer)->status, 'a tutor approved a moment ago gets in at once');
        $this->c->tutors()->suspend($this->admin($this->root), $this->buyer, 'x');
        $this->assertRefused($this->post('tutor', 'save_profile', $this->buyer, ['display_name' => 'Still me']), 403, 'forbidden', 'and is stopped at once when suspended');
    }

    public function testPlainRequestsCannotClaimARoleOrAnIdentity(): void
    {
        // Identity parameters in the request are ignored: the session user is the only identity.
        $this->assertRefused($this->get('admin', 'dashboard', $this->buyer, ['users_id' => $this->root, 'role' => 'admin', 'admin' => '1']), 403, 'forbidden');
        $this->assertRefused($this->post('tutor', 'save_profile', $this->buyer, ['users_id' => $this->tutor, 'display_name' => 'x', 'role' => 'TUTOR']), 403, 'forbidden');
        $this->data($this->post('member', 'apply_tutor', $this->buyer, ['users_id' => $this->root, 'display_name' => 'Buyer Person']));
        $this->assertSame(1, $this->rows('mh_tutor_profiles', 'users_id = ' . $this->buyer . " AND status = 'APPLIED'"));
        $this->assertSame(0, $this->rows('mh_tutor_profiles', 'users_id = ' . $this->root));
    }

    // ------------------------------------------------------------------------------ CSRF ----

    public function testStateChangesNeedTheSessionBoundTokenAndTheSameOrigin(): void
    {
        $fields = ['videos_id' => $this->video, 'provider' => 'simulator'];
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => null]), 403, 'csrf', 'no token');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => 'garbage']), 403, 'csrf', 'garbage token');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => $this->csrf($this->tutor)]), 403, 'csrf', "another user's token");
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => Csrf::issue($this->buyer, 'another-session', self::SECRET)]), 403, 'csrf', "another session's token");
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => Csrf::issue($this->buyer, 'session-' . $this->buyer, 'a-different-secret-0123456789')]), 403, 'csrf', 'token signed with another secret');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['csrf' => Csrf::issue($this->buyer, 'session-' . $this->buyer, self::SECRET, -10)]), 403, 'csrf', 'expired token');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['origin' => 'https://evil.example']), 403, 'csrf', 'foreign origin');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['origin' => 'http://magichand.test']), 403, 'csrf', 'wrong scheme');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['origin' => 'https://magichand.test.evil.example']), 403, 'csrf', 'look-alike host');
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, $fields, ['origin' => null]), 403, 'csrf', 'no origin');
        $this->assertSame(0, $this->rows('mh_orders'), 'nothing was created by the refused requests');
        $this->data($this->post('member', 'buy_video', $this->buyer, $fields));
        $this->assertSame(1, $this->rows('mh_orders'));
    }

    public function testAGetRequestNeverRunsAnAction(): void
    {
        $r = $this->portal('member')->handle($this->request('GET', [Request::PAGE_PARAM => 'dashboard', 'action' => 'buy_video', 'videos_id' => (string) $this->video, 'provider' => 'simulator'], ['action' => 'buy_video'], $this->buyer));
        $this->assertSame(200, $r->status);
        $this->assertSame(0, $this->rows('mh_orders'));
    }

    public function testUnknownPagesAndActionsAre404AndOddMethodsAre405(): void
    {
        $this->assertRefused($this->get('member', 'does_not_exist', $this->buyer), 404, 'not_found');
        $this->assertRefused($this->get('member', 'Dashboard', $this->buyer), 404, 'not_found', 'names are case-sensitive');
        $this->assertRefused($this->get('admin', '../etc/passwd', $this->root), 404, 'not_found', 'malformed page name');
        $this->assertRefused($this->post('member', 'does_not_exist', $this->buyer), 404, 'not_found');
        $this->assertRefused($this->post('admin', 'drop_everything', $this->root), 404, 'not_found');
        $this->assertRefused($this->post('member', '../x', $this->buyer), 404, 'not_found');
        $r = $this->portal('member')->handle($this->request('DELETE', [Request::PAGE_PARAM => 'dashboard'], [], $this->buyer));
        $this->assertSame(405, $r->status);
        $this->assertSame('GET, POST', $r->headers['Allow']);
    }

    public function testHtmlFailuresAreRenderedPagesNotStackTraces(): void
    {
        $r = $this->portal('tutor')->handle($this->request('GET', [Request::PAGE_PARAM => 'dashboard'], [], $this->buyer, false));
        $this->assertSame(Response::PAGE, $r->kind);
        $this->assertSame(403, $r->status);
        $this->assertSame('danger', $r->view['notice']['level']);
        $this->assertStringNotContainsString('Exception', json_encode($r->view));
    }

    // ------------------------------------------------------------------------ rate limiting ----

    public function testWritesAreRateLimitedPerUser(): void
    {
        $last = null;
        for ($i = 1; $i <= 121; $i++) {
            $last = $this->post('member', 'cancel_order', $this->buyer, ['order_no' => 'MH-NOPE-0000']);
            if ($i <= 120) {
                $this->assertSame(404, $last->status, "request $i is still processed");
            }
        }
        $this->assertRefused($last, 429, 'rate_limited');
        $this->assertGreaterThanOrEqual(1, (int) $last->headers['Retry-After']);
        $this->assertSame(404, $this->post('member', 'cancel_order', $this->tutor, ['order_no' => 'MH-NOPE-0000'])->status, 'another user is not affected');
    }

    public function testCheckoutCreationIsRateLimitedSeparately(): void
    {
        $status = [];
        for ($i = 0; $i < 12; $i++) {
            $status[] = $this->post('member', 'buy_video', $this->buyer, ['videos_id' => $this->video, 'provider' => 'simulator'])->status;
        }
        $this->assertSame([200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 429, 429], $status);
    }

    // ------------------------------------------------------------------------------ isolation ----

    public function testMembersOnlySeeTheirOwnOrders(): void
    {
        $orderNo = $this->buyThroughPortal($this->buyer);
        $stranger = $this->addUser('stranger');
        $this->assertSame(200, $this->get('member', 'order', $this->buyer, ['order_no' => $orderNo])->status);
        foreach (['order', 'checkout_return', 'simulator'] as $page) {
            $this->assertRefused($this->get('member', $page, $stranger, ['order_no' => $orderNo]), 404, 'not_found', $page);
        }
        foreach (['cancel_order', 'pay_order', 'simulate'] as $action) {
            $this->assertRefused($this->post('member', $action, $stranger, ['order_no' => $orderNo, 'provider' => 'simulator', 'outcome' => 'success']), 404, 'not_found', $action);
        }
        $list = $this->data($this->get('member', 'orders', $stranger));
        $this->assertSame([], $this->rowsOf($list, 'orders'));
        $this->assertSame([], $this->rowsOf($this->data($this->get('member', 'purchases', $stranger)), 'purchases'));
    }

    public function testTutorsCannotTouchEachOthersVideosOrPayouts(): void
    {
        $theirs = $this->publishedVideo($this->otherTutor, ['price_minor' => 10000]);
        $this->assertRefused($this->get('tutor', 'video', $this->tutor, ['videos_id' => $theirs]), 404, 'not_found', 'video page');
        foreach (['save_policy', 'publish', 'unpublish'] as $action) {
            $this->assertRefused($this->post('tutor', $action, $this->tutor, ['videos_id' => $theirs, 'price' => '1', 'purchase_type' => 'PERMANENT']), 404, 'not_found', $action);
        }
        $this->assertSame(10000, (int) $this->c->catalog()->product($theirs)['price_minor'], 'their policy is untouched');
        $this->assertSame('PUBLISHED', $this->c->catalog()->product($theirs)['publication_status']);

        // A payout request of the other tutor cannot be cancelled by this tutor.
        $this->c->tutors()->updateProfile($this->member($this->otherTutor), $this->otherTutor, 'Tutor Two', null, 'FPS 99999');
        $this->assertSame(0, $this->rows('mh_payout_requests'));
        $this->mature($this->otherTutor, $theirs);
        $req = $this->data($this->post('tutor', 'request_payout', $this->otherTutor, ['amount' => '50']));
        $this->assertRefused($this->post('tutor', 'cancel_payout', $this->tutor, ['payout_id' => $req['payout_id']]), 404, 'not_found');
        $this->assertSame('REQUESTED', $this->db->query('SELECT status FROM mh_payout_requests WHERE id = ' . (int) $req['payout_id'])->fetch_row()[0]);
    }

    public function testTutorPagesListOnlyTheTutorsOwnRecordsAndNoBuyerIdentity(): void
    {
        $theirs = $this->publishedVideo($this->otherTutor, ['price_minor' => 5000]);
        $mine = $this->buyThroughPortal($this->buyer);
        $others = $this->buyThroughPortal($this->buyer, $theirs);
        foreach (['sales', 'earnings'] as $page) {
            $text = json_encode($this->data($this->get('tutor', $page, $this->tutor)));
            $this->assertStringContainsString($mine, $text, $page);
            $this->assertStringNotContainsString($others, $text, $page);
            $this->assertStringNotContainsString('buyer@magichand.test', $text, 'no buyer e-mail');
            $this->assertStringNotContainsString('Buyer', $text, 'no buyer name');
        }
        $wallet = $this->facts($this->get('tutor', 'wallet', $this->tutor));
        $this->assertSame(7000, $wallet['pending_minor'], 'only this tutor\'s share of the sale');
        $theirWallet = $this->facts($this->get('tutor', 'wallet', $this->otherTutor));
        $this->assertSame(3500, $theirWallet['pending_minor']);
    }

    public function testNoProductionCodeBuildsActorsOutsideTheRoleResolver(): void
    {
        $root = MB_PLUGIN_DIR;
        $allowed = ['Services/ReferralService.php' => 1, 'Services/Roles.php' => 1];
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
            if ($file->getExtension() !== 'php' || strpos($rel, 'tests/') === 0) {
                continue;
            }
            $n = preg_match_all('/new\s+(\\\\?MagicBusiness\\\\Services\\\\)?Actor\s*\(/', (string) file_get_contents((string) $file));
            if ($n) {
                $found[$rel] = $n;
            }
        }
        ksort($found);
        $this->assertSame($allowed, $found, 'Actors are built by Roles::actor() (DB-resolved roles); the only other place is the signup hook, which builds a MEMBER');
        $src = (string) file_get_contents($root . '/Services/ReferralService.php');
        $this->assertStringContainsString('new Actor($usersId, Actor::MEMBER, $ip)', $src);
    }

    /** Make the tutor's pending earnings available (hold period over). */
    private function mature(int $tutor, int $video): void
    {
        $buyer = $this->addUser('rich_' . $tutor);
        $this->buyThroughPortal($buyer, $video);
        $this->clock->advance('+8 days');
        $this->c->maintenance()->minute();
    }
}
