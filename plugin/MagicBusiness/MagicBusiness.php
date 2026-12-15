<?php
/**
 * MagicBusiness - MagicHand's independent business plugin for AVideo.
 *
 * Phase 1: members, tutors, memberships, video sales, the Entitlement Service (behind both playback hooks), orders and
 * payments, the ledger, payouts and referrals. This class only adapts AVideo's plugin conventions; the logic lives in
 * Services/ (see docs/phase-1/TDD.md).
 *
 * Conventions followed (verified in AVideo v29.10.0, see docs/architecture/AVIDEO-INTEGRATION.md):
 *   - plugin/<Name>/<Name>.php with a global class <Name> extends PluginAbstract
 *     (AVideoPlugin::loadPlugin() instantiates it by name);
 *   - config = getEmptyDataObject(), stored as JSON in plugins.object_data;
 *   - DB: install/install.sql (admin "database script" button + installPluginsTables.php),
 *     versioned migrations applied by updateScript() / install/migrate.php;
 *   - admin buttons = pluginMenu.html; API = static API_get_* / API_set_* methods;
 *   - hooks = overridden PluginAbstract methods (all inert by default).
 *
 * AVideo core and other plugins are never modified. All tables use the mh_ prefix.
 */

global $global;
require_once $global['systemRootPath'] . 'plugin/Plugin.abstract.php';
require_once __DIR__ . '/Services/bootstrap.php';

use MagicBusiness\Services\Container;
use MagicBusiness\Services\Environment;
use MagicBusiness\Services\Hooks;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\PlaybackProbe;
use MagicBusiness\Services\StatusService;
use MagicBusiness\Services\Theme;

class MagicBusiness extends PluginAbstract
{
    const NAME = 'MagicBusiness';
    /** Stable plugin identity (plugins.uuid). Never change it after the first install. */
    const UUID = 'bdd6721a-a0ed-4896-bd2d-5a40db0bc742';
    /** Prefix of every table owned by this plugin. */
    const TABLE_PREFIX = 'mh_';

    /** @var array|null cached decoded version.json */
    private static $versionInfo = null;

    // ------------------------------------------------------------------ identity ----

    public function getTags()
    {
        return [PluginTags::$FREE, PluginTags::$MONETIZATION, PluginTags::$UNDERDEVELOPMENT];
    }

    public function getDescription()
    {
        return 'MagicHand business layer: tutors, memberships, video purchases, entitlements, payments, ledger, payouts and referrals.';
    }

    public function getName()
    {
        return self::NAME;
    }

    public function getUUID()
    {
        return self::UUID;
    }

    /** Single source of truth: version.json (also read by tests and the admin page). */
    public function getPluginVersion()
    {
        return (string) (self::versionInfo()['version'] ?? '0.0.0');
    }

    public static function versionInfo(): array
    {
        if (self::$versionInfo === null) {
            $raw = @file_get_contents(__DIR__ . '/version.json');
            $decoded = $raw === false ? null : json_decode($raw, true);
            self::$versionInfo = is_array($decoded) ? $decoded : [];
        }
        return self::$versionInfo;
    }

    public function getPluginDependencies()
    {
        return [
            new PluginDependency('API', 'Serves the MagicBusiness API endpoints (plugin/API/get.json.php?APIPlugin=MagicBusiness).', false),
        ];
    }

    // ------------------------------------------------------------- configuration ----

    /**
     * Plugin configuration object (stored in plugins.object_data, edited in the
     * admin plugin list). Never put secrets with predictable defaults here.
     */
    public function getEmptyDataObject()
    {
        $obj = new stdClass();

        $log = new stdClass();
        $log->type = ['error' => 'error', 'warning' => 'warning', 'info' => 'info', 'debug' => 'debug'];
        $log->value = 'warning';
        $obj->logLevel = $log;

        // Phase 0 experiment (see Services/PlaybackProbe.php). Inert unless mode != off.
        $mode = new stdClass();
        $mode->type = ['off' => 'off', 'deny' => 'deny', 'grant' => 'grant'];
        $mode->value = 'off';
        $obj->playbackProbeMode = $mode;
        $obj->playbackProbeVideoIds = '';
        $obj->playbackProbeUserIds = '';

        // Look and feel: the MagicHand stylesheet and footer (Services/Theme.php, assets/css/theme.css, docs/frontend/THEME.md).
        $obj->themeEnabled = true;
        $obj->footerTermsUrl = '';
        $obj->footerPrivacyUrl = '';

        self::addDataObjectHelper('logLevel', 'Log level', 'Minimum level written to the AVideo log (secrets are always redacted).');
        self::addDataObjectHelper('playbackProbeMode', 'Phase 0 playback probe', 'DEVELOPMENT ONLY: effective only when the environment variables MH_ENV=development and MH_DEV_PLAYBACK_PROBE=1 are both set (a production host never runs it). off = inert. deny = refuse the listed videos to everyone except admins. grant = approve the listed videos ONLY for the listed users. Production access is decided by the Entitlement Service, never by this probe.');
        self::addDataObjectHelper('playbackProbeVideoIds', 'Probe video IDs', 'Comma-separated videos.id values the probe applies to.');
        self::addDataObjectHelper('playbackProbeUserIds', 'Probe user IDs', 'Comma-separated users.id values approved in grant mode.');
        self::addDataObjectHelper('themeEnabled', 'MagicHand look', 'Load the MagicHand stylesheet and footer on every page. Turn it off to see stock AVideo again; nothing else changes.');
        self::addDataObjectHelper('footerTermsUrl', 'Footer link: terms of service', 'Optional. An http(s) address or a path starting with / to your terms of service. The link is shown in the footer only when this is set.');
        self::addDataObjectHelper('footerPrivacyUrl', 'Footer link: privacy policy', 'Optional. An http(s) address or a path starting with / to your privacy policy. The link is shown in the footer only when this is set.');
        return $obj;
    }

    // ------------------------------------------------------------- install/upgrade ----

    /**
     * AVideo calls this from AVideoPlugin::updatePlugin() (admin "Update" button and
     * install/installPluginsTables.php option 4). We apply our own versioned migrations
     * (install/migrations/NNNN_*.sql); see Services/Migrator.php.
     */
    public function updateScript()
    {
        try {
            $result = StatusService::runMigrations();
            if (empty($result['ok'])) {
                Logger::error('updateScript: migrations failed', ['result' => $result]);
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Logger::error('updateScript: exception', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return false;
        }
    }

    // ------------------------------------------------------------------ admin menu ----

    /** HTML shown in the "Menu" column of the admin plugin list. */
    public function getPluginMenu()
    {
        $file = __DIR__ . '/pluginMenu.html';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    // ------------------------------------------------------------------------- API ----

    /**
     * GET plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=status
     * Routed by plugin/API/API.php::get() to the static method API_get_<APIName>.
     * Public callers get a minimal liveness answer; admins get details.
     */
    public static function API_get_status($parameters)
    {
        $data = StatusService::collect(class_exists('User') && User::isAdmin());
        return new ApiObject('MagicBusiness status', false, $data);
    }

    /**
     * GET ...APIName=entitlement&videos_id=N[&users_id=M]: the access decision {allowed, reason, expiresAt}.
     * A signed-in user asks about themselves; users_id is honoured for administrators only.
     */
    public static function API_get_entitlement($parameters)
    {
        return self::apiCall('MagicBusiness entitlement', static function (Container $c, \MagicBusiness\Services\Actor $actor) use ($parameters) {
            return $c->api()->entitlement($actor, $parameters['videos_id'] ?? null, $parameters['users_id'] ?? null);
        });
    }

    /** GET ...APIName=reconciliation (administrators): the ledger consistency checks. */
    public static function API_get_reconciliation($parameters)
    {
        return self::apiCall('MagicBusiness reconciliation', static function (Container $c, \MagicBusiness\Services\Actor $actor) {
            return $c->api()->reconciliation($actor);
        });
    }

    /** Runs an API action as the session user (roles resolved from the database) and turns failures into an ApiObject. */
    private static function apiCall(string $title, callable $fn)
    {
        try {
            $c = Container::fromAvideo();
            $usersId = class_exists('User') ? (int) \User::getId() : 0;
            $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
            return new ApiObject($title, false, $fn($c, $c->roles()->resolve($usersId)->actor($ip)));
        } catch (\MagicBusiness\Services\ServiceException $e) {
            return new ApiObject($e->getMessage(), true, ['code' => $e->errorCode()]);
        } catch (\Throwable $e) {
            Logger::error('API call failed', ['title' => $title, 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return new ApiObject('Internal error', true, ['code' => 'internal']);
        }
    }

    // --------------------------------------------------------------------- hooks ----
    // Phase 1: the Entitlement Service decides. Every hook fails closed (an error is a denial).

    /**
     * Playback permission hook: 0 = no opinion, -1 = deny, 1 = approve.
     * Aggregated by plugin/AVideoPlugin.php::userCanWatchVideo() (first +1 wins, a -1
     * only matters if nobody approves). Used by User::canWatchVideo(), view/hls.php (playlist)
     * and plugin/API get_api_user_can_watch_video. It does NOT cover direct media URLs by itself,
     * and AVideo caches the verdict per session for up to 600 s: revocation is enforced by the file hook below.
     */
    public function userCanWatchVideo($users_id, $videos_id)
    {
        try {
            return $this->hooks()->watchVote((int) $users_id, (int) $videos_id);
        } catch (\Throwable $e) {
            Logger::error('userCanWatchVideo failed, denying', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return -1;
        }
    }

    /**
     * Direct-media hook, called by view/xsendfile.php (mp4/webm/mp3/ogg/m3u8 under /videos/)
     * and view/hls.php (index.m3u8) BEFORE the file is sent. NOT cached: a revoked entitlement stops working on the
     * next request. The hook receives no arguments: the requested file is taken from the request.
     * Denial = 403 and exit. Returns a string (concatenated by core).
     */
    public function xsendfilePreVideoPlay()
    {
        try {
            $probe = $this->probe();
            if ($probe) {
                $listed = PlaybackProbe::ids($probe['videoIds'] ?? '');
                if (in_array(PlaybackProbe::requestedVideoId(), $listed, true)) {
                    PlaybackProbe::guardDirectMedia($probe);   // development experiment: exits with 403 when it says no
                    return '';
                }
            }
            $usersId = class_exists('User') ? (int) \User::getId() : 0;
            $verdict = $this->hooks()->mediaVerdict($usersId, $_GET, (string) ($_SERVER['REQUEST_URI'] ?? ''), isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null);
            if ($verdict['allowed']) {
                return '';
            }
            Logger::info('direct media denied', ['users_id' => $usersId, 'reason' => $verdict['reason'], 'videos_ids' => $verdict['videoIds']]);
        } catch (\Throwable $e) {
            Logger::error('xsendfilePreVideoPlay failed, denying', ['exception' => get_class($e), 'message' => $e->getMessage()]);
        }
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: text/plain');
            header('Cache-Control: no-store');
        }
        echo 'Forbidden';
        $this->terminate();
        return '';
    }

    /** Seam so tests can observe the end of a denied request; production always exits. */
    protected function terminate(): void
    {
        exit;
    }

    /** +1 for an active tutor, -1 for a suspended tutor, 0 otherwise (AVideo's own upload rules apply). */
    public function userCanUpload($users_id)
    {
        try {
            return $this->hooks()->uploadVote((int) $users_id);
        } catch (\Throwable $e) {
            Logger::error('userCanUpload failed, no opinion', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return 0;
        }
    }

    public function onUserSignup($users_id)
    {
        try {
            // The referral link sets the mh_ref cookie (HttpOnly, 30 days); a bad value is ignored by the service.
            $code = isset($_COOKIE['mh_ref']) && is_string($_COOKIE['mh_ref']) ? substr($_COOKIE['mh_ref'], 0, 32) : null;
            $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
            $this->hooks()->signedUp((int) $users_id, $code, $ip);
        } catch (\Throwable $e) {
            Logger::error('onUserSignup failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
        }
        return null;
    }

    /**
     * Called every minute by AVideo's Scheduler (cron runs plugin/Scheduler/run.php): earnings whose hold period ended
     * become available, unpaid orders expire, expired rate-limit windows are purged. Idempotent; failures are logged only.
     */
    public function executeEveryMinute()
    {
        try {
            Container::fromAvideo()->maintenance()->minute();
        } catch (\Throwable $e) {
            Logger::error('executeEveryMinute failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
        }
    }

    /**
     * Sidebar links to the MagicHand portals (view/include/navbarSidebar.php calls AVideoPlugin::navBarButtons()
     * in the signed-in block and concatenates the returned strings). Never breaks the page: errors give no links.
     */
    public function navBarButtons()
    {
        try {
            global $global;
            $usersId = class_exists('User') ? (int) \User::getId() : 0;
            if ($usersId <= 0) {
                return '';
            }
            $roles = Container::fromAvideo()->roles()->resolve($usersId);
            $translate = static function (string $s): string {
                return function_exists('__') ? (string) __($s, true) : $s;
            };
            return \MagicBusiness\Services\NavLinks::html($roles, (string) ($global['webSiteRootURL'] ?? '/'), $translate);
        } catch (\Throwable $e) {
            Logger::error('navBarButtons failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return '';
        }
    }

    // ------------------------------------------------------------------ look and feel ----

    /**
     * The MagicHand stylesheet: ONE <link> in the <head> of every page. AVideo's AVideoPlugin::getHeadCode() concatenates the
     * result of all enabled plugins (view/include/head.php prints it). Off when the option themeEnabled is off.
     * Never breaks the page: a failure gives no output.
     */
    public function getHeadCode()
    {
        try {
            return $this->themeEnabled() ? Theme::headCode($this->assetUrl(Theme::STYLESHEET)) : '';
        } catch (\Throwable $e) {
            Logger::error('getHeadCode failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return '';
        }
    }

    /**
     * The MagicHand footer (AVideo prints this inside #pluginFooterCode at the end of the page); the stock footer, which shows
     * the AVideo version, is hidden by theme.css. Left out of modal iframes (the Contact form opens in one).
     */
    public function getFooterCode()
    {
        try {
            if (!$this->themeEnabled() || (function_exists('isIframe') && isIframe())) {
                return '';
            }
            global $global;
            $obj = $this->getDataObject();
            $translate = static function (string $s): string {
                return function_exists('__') ? (string) __($s, true) : $s;
            };
            return Theme::footerCode(
                (string) ($global['webSiteRootURL'] ?? '/'),
                $translate,
                $this->assetUrl(Theme::FOOTER_LOGO),
                (int) gmdate('Y'),
                [
                    'Terms' => self::optionValue($obj->footerTermsUrl ?? null),
                    'Privacy' => self::optionValue($obj->footerPrivacyUrl ?? null),
                ]
            );
        } catch (\Throwable $e) {
            Logger::error('getFooterCode failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return '';
        }
    }

    public function onEncoderNotifyIsDone($videos_id)
    {
        Logger::debug('onEncoderNotifyIsDone', ['videos_id' => (int) $videos_id]);
        return false;
    }

    // ------------------------------------------------------------------- internals ----

    /** On unless the option says otherwise (an installation that never saved the option gets the default: on). */
    private function themeEnabled(): bool
    {
        $obj = $this->getDataObject();
        return !isset($obj->themeEnabled) || filter_var($obj->themeEnabled, FILTER_VALIDATE_BOOLEAN);
    }

    /** URL of a file below the AVideo root: AVideo's getURL() (cache-busting query, CDN aware); a plain URL where it is not loaded (unit tests). */
    private function assetUrl(string $relative): string
    {
        if (function_exists('getURL')) {
            return (string) getURL($relative);
        }
        global $global;
        $file = dirname(__DIR__, 2) . '/' . $relative;
        return rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/' . $relative . '?cache=' . (is_file($file) ? (string) filemtime($file) : '0');
    }

    private function hooks(): Hooks
    {
        return new Hooks(static function (): Container {
            return Container::fromAvideo();
        }, $this->probe());
    }

    /**
     * Dev playback probe settings: empty unless MH_DEV_PLAYBACK_PROBE=1 AND MH_ENV=development AND the plugin mode is not "off"
     * (a production host never runs the probe, whatever its flag says: Services/Environment.php).
     */
    private function probe(): array
    {
        $flag = getenv('MH_DEV_PLAYBACK_PROBE');
        $environment = getenv(Environment::VARIABLE);
        return Hooks::probeSettings($this->probeConfig(), $flag === false ? null : (string) $flag, $environment === false ? null : (string) $environment);
    }

    private function probeConfig(): array
    {
        $obj = $this->getDataObject();
        return [
            'mode' => self::optionValue($obj->playbackProbeMode ?? null, 'off'),
            'videoIds' => self::optionValue($obj->playbackProbeVideoIds ?? null, ''),
            'userIds' => self::optionValue($obj->playbackProbeUserIds ?? null, ''),
        ];
    }

    /** Config values are either scalars or {type:[...], value:...} select objects. */
    public static function optionValue($option, string $default = ''): string
    {
        if (is_object($option)) {
            $option = $option->value ?? $default;
        }
        return is_scalar($option) ? (string) $option : $default;
    }
}
