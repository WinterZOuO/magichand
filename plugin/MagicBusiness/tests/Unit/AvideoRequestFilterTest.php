<?php

use MagicBusiness\Controllers\Portal\Request;
use PHPUnit\Framework\TestCase;

/**
 * AVideo's objects/security.php rewrites some request parameters on EVERY request, before any plugin code runs:
 * "page" becomes an integer (which destroyed the portals' page names when they used it), every parameter whose name ends
 * in "_id" is forced to an integer, and a list of other names has quotes and similar characters stripped. The portals must
 * never depend on a parameter that core rewrites. The lists below are copied from objects/security.php of v29.10.0.
 */
final class AvideoRequestFilterTest extends TestCase
{
    private const REWRITTEN = [
        // $securityFilter
        'jump', 'videoLink', 'videoDownloadedLink', 'duration', 'error', 'msg', 'info', 'warning', 'success', 'toast', 'catName', 'type', 'channelName', 'captcha', 'showOnly', 'key', 'link', 'email', 'country', 'region', 'videoName',
        // $securityFilterInt
        'isAdmin', 'priority', 'totalClips', 'rowCount', 'page',
        // $securityRemoveSingleQuotes, $securityRemoveNonCharsStrict, $securityRemoveNonChars, $filterURL
        'search', 'searchPhrase', 'databaseName', 'sort', 'user', 'pass', 'encodedPass', 'video_password', 'APIName', 'APIPlugin',
        'resolution', 'videoDirectory', 'chunkFile', 'videoURL', 'siteURL', 'redirectUri', 'encoderURL', 'cancelUri',
        // special handling in the same file
        'v', 'base64Url', 'videos_id_hash',
    ];
    /** Parameters that are always whole numbers, so the "_id" rule is harmless for them. */
    private const INTEGER_IDS = ['videos_id', 'users_id', 'plan_id', 'payout_id', 'entitlement_id', 'tutor_users_id'];

    /** @return string[] every request parameter name the portals read, plus the page parameter */
    private function portalParameterNames(): array
    {
        $names = [Request::PAGE_PARAM, 'p'];
        foreach (glob(MB_PLUGIN_DIR . '/Controllers/Portal/*.php') ?: [] as $file) {
            preg_match_all("/req->(?:str|int|flag)\('([A-Za-z_]+)'/", (string) file_get_contents($file), $m);
            $names = array_merge($names, $m[1]);
        }
        return array_values(array_unique($names));
    }

    public function testThePortalsFoundTheirParameters(): void
    {
        $names = $this->portalParameterNames();
        $this->assertContains('order_no', $names);
        $this->assertContains('videos_id', $names);
        $this->assertGreaterThan(25, count($names), 'the scan must really see the portals');
    }

    public function testNoPortalParameterIsOneThatAvideoRewrites(): void
    {
        foreach ($this->portalParameterNames() as $name) {
            $this->assertNotContains($name, self::REWRITTEN, "AVideo rewrites the request parameter \"$name\" before the portal sees it");
        }
        $this->assertNotSame('page', Request::PAGE_PARAM);
    }

    public function testParametersEndingInIdAreAlwaysIntegers(): void
    {
        foreach ($this->portalParameterNames() as $name) {
            if (preg_match('/_id$/i', $name) === 1) {
                $this->assertContains($name, self::INTEGER_IDS, "AVideo forces \"$name\" to an integer; it must only carry integers");
            }
        }
    }

    /**
     * The first live run of the acceptance workflow failed with "Invalid user" for every admin action: AVideo had already
     * replaced users_id=123 by the PHP integer 123, and Request::str() used to accept strings only.
     */
    public function testRequestReadsIdsThatAvideoHasAlreadyTurnedIntoIntegers(): void
    {
        $r = new Request('POST', ['videos_id' => 7, 'tutor_users_id' => 0], ['users_id' => 12, 'payout_id' => 0, 'note' => '0', 'order_no' => 'MH-1'], 1, 's', '203.0.113.9', null, true);
        $this->assertSame(12, $r->int('users_id'));
        $this->assertSame('12', $r->str('users_id'));
        $this->assertSame(7, $r->int('videos_id'), 'from the query string');
        $this->assertSame(0, $r->int('tutor_users_id'));
        $this->assertSame('', $r->str('tutor_users_id'), 'an empty or non-numeric id arrives as 0 and means "not given"');
        $this->assertSame(0, $r->int('payout_id'));
        $this->assertSame('0', $r->str('note'), 'only the integers AVideo makes are special: the text "0" stays text');
        $this->assertSame(0, $r->int('missing_id'));
        $this->assertSame('', $r->str('missing_id'));
        $negative = new Request('GET', ['videos_id' => -5], [], 1, 's', '203.0.113.9', null, true);
        $this->assertSame(0, $negative->int('videos_id'), 'a negative id is not a valid id');
    }
}
