<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Container;
use MagicBusiness\Services\Db;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Migrator;
use MagicBusiness\Services\ServiceException;
use MagicBusiness\Services\SqlAvideoGateway;

/**
 * Base class of the Phase 1 integration tests. Builds, in a private scratch schema:
 *   - minimal stand-ins for the two AVideo tables we read (users, videos) with the REAL column names and types of v29.10.0,
 *   - ALL shipped mh_* migrations (so the tests run against the real schema, triggers and constraints),
 *   - the production service wiring (Container) with a FixedClock and a switchable "has MP4" check.
 * Nothing touches the live avideo database (DbTestCase uses the restricted mh_test account).
 */
abstract class Phase1TestCase extends DbTestCase
{
    /** @var Db */
    protected $wrapped;
    /** @var FixedClock */
    protected $clock;
    /** @var Container */
    protected $c;
    /** @var bool when false, hasProgressiveMp4 answers false (tests the publication rule) */
    protected $hasMp4 = true;
    /** @var array<string,string> environment given to the Container (generated test secrets) */
    protected $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        Logger::setSink(static function (): void {
        });
        $this->db->query("CREATE TABLE users (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, user VARCHAR(45) NOT NULL, name VARCHAR(45) NULL, email VARCHAR(254) NULL,
            created DATETIME NOT NULL, isAdmin TINYINT(1) NOT NULL DEFAULT 0, status ENUM('a','i') NOT NULL DEFAULT 'a',
            canUpload TINYINT(1) NULL, channelName VARCHAR(45) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->db->query("CREATE TABLE videos (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(190) NOT NULL, clean_title VARCHAR(190) NOT NULL,
            status VARCHAR(16) NOT NULL, created DATETIME NOT NULL, users_id INT NOT NULL, filename VARCHAR(255) NOT NULL,
            duration VARCHAR(15) NOT NULL DEFAULT '00:00:00', type VARCHAR(16) NOT NULL DEFAULT 'video', only_for_paid TINYINT(1) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $migrator = new Migrator($this->db, MB_PLUGIN_DIR . '/install/migrations');
        $r = $migrator->migrate();
        $this->assertTrue($r['ok'], 'migrations must apply: ' . (string) $r['error']);

        $this->wrapped = new Db($this->db);
        $this->clock = new FixedClock('2026-12-04 08:00:00');
        $gateway = new SqlAvideoGateway($this->wrapped, '/nonexistent', function () {
            return $this->hasMp4;
        });
        // Secrets of the test run are generated here (never real keys, never written anywhere).
        // MH_ENV=development: the simulator runs only with this marker AND its flag (Services/Environment.php); the tests
        // that prove the refusal in production build their own environment without it.
        $this->env = [
            'MH_ENV' => 'development',
            'MH_DEV_PAYMENT_SIMULATOR' => '1',
            'MH_PAYSIM_SECRET' => bin2hex(random_bytes(24)),
            'MH_STRIPE_SECRET_KEY' => 'sk_test_' . bin2hex(random_bytes(12)),
            'MH_STRIPE_WEBHOOK_SECRET' => 'whsec_' . bin2hex(random_bytes(16)),
        ];
        $this->c = new Container($this->wrapped, $this->clock, $gateway, $this->env);
    }

    protected function tearDown(): void
    {
        Logger::setSink(null);
        parent::tearDown();
    }

    // ---- fixtures ------------------------------------------------------------------------

    protected function addUser(string $login, bool $coreAdmin = false): int
    {
        $stmt = $this->db->prepare('INSERT INTO users (user, name, email, created, isAdmin, status) VALUES (?, ?, ?, ?, ?, ?)');
        $name = ucfirst($login);
        $email = $login . '@magichand.test';
        $created = '2026-12-01 00:00:00';
        $admin = $coreAdmin ? 1 : 0;
        $status = 'a';
        $stmt->bind_param('ssssis', $login, $name, $email, $created, $admin, $status);
        $stmt->execute();
        return (int) $stmt->insert_id;
    }

    protected function addVideo(int $ownerId, ?string $filename = null, string $status = 'a', ?string $title = null): int
    {
        static $n = 0;
        $n++;
        $filename = $filename ?? ('video_2612041200' . str_pad((string) $n, 2, '0', STR_PAD_LEFT) . '_v' . substr(md5((string) $n . $this->dbName), 0, 4));
        $title = $title ?? ('Video ' . $n);
        $clean = strtolower(str_replace(' ', '-', $title));
        $stmt = $this->db->prepare('INSERT INTO videos (title, clean_title, status, created, users_id, filename) VALUES (?, ?, ?, ?, ?, ?)');
        $created = '2026-12-02 00:00:00';
        $stmt->bind_param('ssssis', $title, $clean, $status, $created, $ownerId, $filename);
        $stmt->execute();
        return (int) $stmt->insert_id;
    }

    protected function admin(int $usersId): Actor
    {
        return new Actor($usersId, Actor::ADMIN, '127.0.0.1');
    }

    /** Create an AVideo user and make them an approved tutor. @return int users.id */
    protected function makeTutor(string $login, ?string $display = null): int
    {
        $adminId = $this->coreAdminId();
        $id = $this->addUser($login);
        $this->c->tutors()->adminCreate($this->admin($adminId), $id, $display ?? ucfirst($login));
        return $id;
    }

    protected function coreAdminId(): int
    {
        $row = $this->db->query("SELECT id FROM users WHERE isAdmin = 1 ORDER BY id LIMIT 1")->fetch_row();
        return $row ? (int) $row[0] : $this->addUser('root', true);
    }

    protected function rows(string $table, string $where = '1=1'): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetch_row()[0];
    }

    /** Video owned by $ownerId with a published sale policy (owner must be an active tutor or an admin). @return int videos.id */
    protected function publishedVideo(int $ownerId, array $policy = ['is_free' => 1]): int
    {
        $videoId = $this->addVideo($ownerId);
        $actor = $this->admin($this->coreAdminId());
        $this->c->catalog()->savePolicy($actor, $videoId, $policy);
        $this->c->catalog()->publish($actor, $videoId);
        return $videoId;
    }

    /** Insert a purchase entitlement row directly (no order): for pure access-decision tests. */
    protected function grantRow(int $userId, int $videoId, ?string $expiresAt = null, string $status = 'ACTIVE', string $source = 'PURCHASE'): int
    {
        $stmt = $this->db->prepare("INSERT INTO mh_entitlements (users_id, videos_id, source_type, granted_at, expires_at, status) VALUES (?, ?, ?, '2026-12-01 00:00:00', ?, ?)");
        $stmt->bind_param('iisss', $userId, $videoId, $source, $expiresAt, $status);
        $stmt->execute();
        return (int) $stmt->insert_id;
    }

    /** Insert a membership row directly. @return int memberships.id */
    protected function membershipRow(int $userId, int $tier, string $startsAt, string $expiresAt, string $status = 'ACTIVE'): int
    {
        $planId = (int) $this->db->query("SELECT id FROM mh_membership_plans WHERE tier_level = $tier ORDER BY id LIMIT 1")->fetch_row()[0];
        $stmt = $this->db->prepare("INSERT INTO mh_memberships (users_id, plan_id, tier_level, starts_at, expires_at, status, created_at) VALUES (?, ?, ?, ?, ?, ?, '2026-12-01 00:00:00')");
        $stmt->bind_param('iiisss', $userId, $planId, $tier, $startsAt, $expiresAt, $status);
        $stmt->execute();
        return (int) $stmt->insert_id;
    }

    /** The callable must throw a ServiceException with the given stable error code (validation, forbidden, not_found, conflict, state, ...). */
    protected function assertServiceCode(string $code, callable $fn, string $note = ''): void
    {
        try {
            $fn();
        } catch (ServiceException $e) {
            $this->assertSame($code, $e->errorCode(), trim($note . ' ' . $e->getMessage()));
            return;
        }
        $this->fail(trim("expected a '$code' ServiceException, nothing was thrown. $note"));
    }

    /** Run SQL expecting the trigger / constraint to reject it; returns the error text. */
    protected function expectSqlError(string $sql): string
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $ok = $this->db->query($sql);
        $this->assertFalse($ok, 'statement must be rejected: ' . $sql);
        return (string) $this->db->error;
    }
}
