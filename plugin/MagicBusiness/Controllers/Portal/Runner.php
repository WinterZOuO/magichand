<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Container;
use MagicBusiness\Services\Csrf;

/**
 * The only AVideo-aware part of the portals: builds the Request from PHP's globals and the AVideo session, runs the portal and
 * sends the Response (headers, redirect, JSON, or HTML wrapped in AVideo's page layout). Called by view/<portal>/index.php.
 */
final class Runner
{
    /** @var array<string,string> */
    private const PORTALS = ['member' => MemberPortal::class, 'tutor' => TutorPortal::class, 'admin' => AdminPortal::class];

    /** Entry point of a front controller. Never returns normally for unknown portals. */
    public static function run(string $name): void
    {
        global $global;
        if (!isset(self::PORTALS[$name])) {
            http_response_code(404);
            return;
        }
        $base = (string) $global['webSiteRootURL'];
        $request = self::requestFromGlobals();
        $page = $request->page();
        $login = $base . 'user?redirectUri=' . rawurlencode(Html::url($base, $name, $page !== '' ? $page : null));
        $class = self::PORTALS[$name];
        /** @var Portal $portal */
        $portal = new $class(Container::fromAvideo(), Csrf::keyFor((string) ($global['saltV2'] ?? $global['salt'] ?? '')), $base, [self::class, 'purgeVerdict'], $login);
        self::send($portal->handle($request));
    }

    /** Drop AVideo's per-session cached "may this user watch this video" answer (see MemberPortal and docs/phase-1/TDD.md). */
    public static function purgeVerdict(int $usersId, int $videosId): void
    {
        if (class_exists('ObjectYPT')) {
            \ObjectYPT::deleteSessionCache("userCanWatchVideo($usersId, $videosId)");
        }
    }

    private static function requestFromGlobals(): Request
    {
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        $json = (($_GET['format'] ?? $_POST['format'] ?? '') === 'json') || stripos($accept, 'application/json') !== false;
        return new Request(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $_GET,
            $_POST,
            (int) \User::getId(),
            (string) session_id(),
            // REMOTE_ADDR on purpose: forwarded-for headers are client-controlled and must not drive rate limits or the audit log.
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : null,
            $json
        );
    }

    private static function send(Response $r): void
    {
        foreach ($r->headers as $name => $value) {
            header($name . ': ' . str_replace(["\r", "\n"], '', $value));
        }
        // Portal pages carry private data and CSRF tokens: never cache them.
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        http_response_code($r->status);
        if ($r->kind === Response::REDIRECT) {
            header('Location: ' . str_replace(["\r", "\n"], '', $r->location));
            return;
        }
        if ($r->kind === Response::JSON) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($r->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            return;
        }
        // Fixed interface text goes through AVideo's translator (a locale file may translate it); data never does.
        if (function_exists('__')) {
            Html::setTranslator(static function (string $s): string {
                return (string) __($s, true);
            });
        }
        // The page title is the portal page's own ("Tutor dashboard - MagicHand"); the body class lets the stylesheet know it is a portal.
        $layout = new \Page([(string) ($r->view['title'] ?? 'MagicHand')], 'mh-portal-page');
        echo Html::page($r->view);
        $layout->print();
    }
}
