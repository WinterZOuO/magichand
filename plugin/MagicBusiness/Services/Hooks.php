<?php

namespace MagicBusiness\Services;

/**
 * The logic behind the AVideo plugin hooks, free of AVideo globals so it can be tested against a real database.
 * MagicBusiness.php only adapts AVideo's calling conventions (and fails closed on any exception).
 *
 *   userCanWatchVideo      -> watchVote(): +1 allow, -1 deny. Never 0: a video MagicHand does not sell is not served.
 *   xsendfilePreVideoPlay  -> mediaVerdict(): allowed or not for the direct file / playlist request.
 *   userCanUpload          -> uploadVote(): +1 active tutor, -1 suspended tutor, 0 otherwise (AVideo's own rules).
 *   onUserSignup           -> signedUp(): every AVideo account gets the MEMBER role row.
 */
final class Hooks
{
    /** @var Container|callable():Container */
    private $container;
    /** @var array<string,string> dev playback probe settings; empty = the probe is disabled */
    private $probe;

    /**
     * @param Container|callable():Container $container a Container, or a factory called on first use (so that the
     *                                                    dev probe still answers when no database is reachable)
     * @param array<string,string> $probe
     */
    public function __construct($container, array $probe = [])
    {
        $this->container = $container;
        $this->probe = $probe;
    }

    private function c(): Container
    {
        if (!$this->container instanceof Container) {
            $this->container = ($this->container)();
        }
        return $this->container;
    }

    public function watchVote(int $usersId, int $videosId): int
    {
        if ($this->probe) {
            // Development experiment (scripts 50/51): only effective for the videos it lists, never in production.
            $vote = PlaybackProbe::decideWatch($usersId, $videosId, $this->probe);
            if ($vote !== 0) {
                return $vote;
            }
        }
        return $this->c()->entitlements()->decide($usersId, $videosId)->allowed ? 1 : -1;
    }

    /**
     * @param array<string,mixed> $query $_GET of the media request
     * @return array{allowed:bool,reason:string,videoIds:int[]}
     */
    public function mediaVerdict(int $usersId, array $query, string $requestUri, ?string $remoteAddr): array
    {
        return $this->c()->mediaGuard()->authorize($usersId, $query, $requestUri, $remoteAddr);
    }

    public function uploadVote(int $usersId): int
    {
        return $this->c()->roles()->uploadVote($usersId);
    }

    /**
     * New AVideo account: it becomes a member, and a referral code carried by the sign-up request (cookie set by the
     * referral link) is recorded. A bad or unusable code never breaks registration.
     */
    public function signedUp(int $usersId, ?string $referralCode = null, ?string $ip = null): void
    {
        $this->c()->roles()->ensureMember($usersId);
        if ($referralCode !== null && trim($referralCode) !== '') {
            try {
                $this->c()->referrals()->applyAtSignup($usersId, $referralCode, $ip);
            } catch (\Throwable $e) {
                Logger::error('referral at signup failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            }
        }
    }

    /**
     * Dev probe settings from the plugin configuration. Empty (= the probe does not exist) unless ALL of these hold: the
     * flag MH_DEV_PLAYBACK_PROBE is exactly "1", MH_ENV is exactly "development" (Services/Environment.php: a production
     * host, or one that does not say, never runs the probe), and the configured mode is not "off".
     *
     * @param string|null $envFlag     raw MH_DEV_PLAYBACK_PROBE (null = not set)
     * @param string|null $environment raw MH_ENV (null = not set = production)
     */
    public static function probeSettings(array $config, ?string $envFlag, ?string $environment = null): array
    {
        if (!Environment::allowsDevFeature('playback probe', $envFlag === '1', $environment)) {
            return [];
        }
        if (($config['mode'] ?? PlaybackProbe::MODE_OFF) === PlaybackProbe::MODE_OFF) {
            return [];
        }
        return $config;
    }
}
