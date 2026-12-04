<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Container;
use MagicBusiness\Services\Csrf;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Roles;
use MagicBusiness\Services\ServiceException;

/**
 * Common machinery of the three portals. Every request goes through handle(), which enforces, in this order:
 *   1. signed in (anonymous: login redirect, or 401 for JSON);
 *   2. the portal's role gate, evaluated on roles RESOLVED FROM THE DATABASE for the session user (never from the request);
 *   3. for POST: same-origin check + session-bound CSRF token, then the action's rate limits;
 *   4. only then the page or action method runs. Unknown pages/actions are 404.
 * Pages return a view model (blocks of tables, key/value lists and forms); Html turns it into escaped HTML, or it is sent
 * as JSON when the caller asks for format=json. Actions return a result array (see done()).
 */
abstract class Portal
{
    private const NOTICES = [
        'saved' => 'Saved.', 'created' => 'Created.', 'published' => 'Published.', 'unpublished' => 'Unpublished.',
        'ordered' => 'Order created.', 'cancelled' => 'Cancelled.', 'applied' => 'Application sent.',
        'requested' => 'Request sent.', 'done' => 'Done.',
    ];
    protected const PAGE_SIZE = 50;

    /** @var Container */
    protected $c;
    /** @var string */
    protected $secret;
    /** @var string */
    protected $base;
    /** @var callable|null fn(int $usersId, int $videosId): void  drops AVideo's cached playback verdict of the session */
    protected $purge;
    /** @var string */
    protected $loginUrl;
    /** @var Request */
    protected $req;
    /** @var Roles */
    protected $roles;
    /** @var Actor */
    protected $actor;

    public function __construct(Container $c, string $csrfSecret, string $siteRootUrl, ?callable $purgeVerdict = null, string $loginUrl = '')
    {
        $this->c = $c;
        $this->secret = $csrfSecret;
        $this->base = $siteRootUrl;
        $this->purge = $purgeVerdict;
        $this->loginUrl = $loginUrl;
    }

    /** member, tutor or admin */
    abstract public function name(): string;

    /** The role gate: may this user enter the portal at all? */
    abstract protected function allows(Roles $roles): bool;

    /** @return array<string,array{0:string,1:string,2:bool}> page => [method, label, shown in the menu] */
    abstract protected function pages(): array;

    /** @return array<string,array{0:string,1:array{0:string,1:int,2:int}|null}> action => [method, [rate bucket, max hits, window seconds] or null] */
    abstract protected function actions(): array;

    /** Extra gate for every action (after CSRF, before the rate limit and the action). Throw to refuse. */
    protected function beforeAction(string $action): void
    {
    }

    /** Names of every page and action: used by the authorization tests to make sure nothing is left ungated. */
    public function routes(): array
    {
        return ['pages' => array_keys($this->pages()), 'actions' => array_keys($this->actions())];
    }

    // ------------------------------------------------------------------------------- entry ----

    public function handle(Request $r): Response
    {
        $this->req = $r;
        try {
            if ($r->usersId <= 0) {
                return $this->unauthenticated($r);
            }
            $this->roles = $this->c->roles()->resolve($r->usersId);
            $this->actor = $this->roles->actor($r->ip);
            if (!$this->allows($this->roles)) {
                throw ServiceException::forbidden('You do not have access to this area');
            }
            if ($r->method === 'POST') {
                return $this->post($r);
            }
            if ($r->method === 'GET' || $r->method === 'HEAD') {
                return $this->get($r);
            }
            $resp = $this->failure($r, new ServiceException('bad_request', 'Method not allowed'), 405);
            $resp->headers['Allow'] = 'GET, POST';
            return $resp;
        } catch (ServiceException $e) {
            return $this->failure($r, $e);
        } catch (\Throwable $e) {
            Logger::error('portal request failed', ['portal' => $this->name(), 'page' => $r->page(), 'action' => $r->action(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return $this->failure($r, ServiceException::internal());
        }
    }

    private function get(Request $r): Response
    {
        $page = $r->page();
        $def = $this->pages()[$page] ?? null;
        if ($def === null) {
            throw ServiceException::notFound('Page not found');
        }
        $view = $this->{$def[0]}();
        $notice = $r->query['notice'] ?? null;
        return $this->respond($r, $page, $view, 200, is_string($notice) && isset(self::NOTICES[$notice]) ? ['level' => 'success', 'text' => self::NOTICES[$notice]] : null);
    }

    private function post(Request $r): Response
    {
        if (!Csrf::originMatches($r->origin, $this->base) || !Csrf::verify(is_string($r->post['csrf'] ?? null) ? (string) $r->post['csrf'] : '', $r->usersId, $r->sessionId, $this->secret)) {
            throw ServiceException::csrf();
        }
        $def = $this->actions()[$r->action()] ?? null;
        if ($def === null) {
            throw ServiceException::notFound('Unknown action');
        }
        $this->beforeAction($r->action());
        $limiter = $this->c->rateLimiter();
        $limiter->hit('portal-write:' . $r->usersId, 120, 60);
        if ($def[1] !== null) {
            $limiter->hit($def[1][0] . ':' . $r->usersId, $def[1][1], $def[1][2]);
        }
        return $this->done($r, $this->{$def[0]}());
    }

    /**
     * Turn an action's result into a response.
     * Result keys: notice (one of NOTICES), page + params (where to go next), external (absolute URL, e.g. the provider's
     * checkout), data (extra fields for the JSON answer).
     * @param array<string,mixed> $result
     */
    private function done(Request $r, array $result): Response
    {
        $notice = isset($result['notice']) && isset(self::NOTICES[$result['notice']]) ? (string) $result['notice'] : 'done';
        $data = ($result['data'] ?? []) + ['notice' => $notice];
        if (!empty($result['external'])) {
            return $r->json ? Response::json(['error' => false, 'data' => $data + ['redirect_url' => (string) $result['external']]]) : Response::redirect((string) $result['external']);
        }
        if ($r->json) {
            return Response::json(['error' => false, 'data' => $data]);
        }
        $page = (string) ($result['page'] ?? $this->returnPage($r));
        return Response::redirect(Html::url($this->base, $this->name(), $page, ($result['params'] ?? []) + ['notice' => $notice]));
    }

    /** The page a form was posted from, if it is one of ours. */
    private function returnPage(Request $r): string
    {
        $p = $r->post[Request::PAGE_PARAM] ?? '';
        return is_string($p) && isset($this->pages()[$p]) ? $p : 'dashboard';
    }

    private function unauthenticated(Request $r): Response
    {
        if ($r->json || $this->loginUrl === '') {
            return Response::json(['error' => true, 'code' => 'unauthenticated', 'message' => 'Sign in first'], 401);
        }
        return Response::redirect($this->loginUrl, 302);
    }

    private function failure(Request $r, ServiceException $e, ?int $status = null): Response
    {
        $status = $status ?? $e->httpStatus();
        if ($r->json) {
            $resp = Response::json(['error' => true, 'code' => $e->errorCode(), 'message' => $e->getMessage()], $status);
        } else {
            $titles = [403 => 'Not allowed', 404 => 'Not found', 429 => 'Slow down', 500 => 'Something went wrong'];
            $resp = Response::page([
                'portal' => $this->name(), 'page' => '', 'base' => $this->base, 'csrf' => '',
                'title' => $titles[$status] ?? 'The request could not be completed',
                'nav' => $this->roles !== null ? $this->nav('') : [], 'portals' => $this->roles !== null ? $this->otherPortals() : [],
                'notice' => ['level' => 'danger', 'text' => $e->getMessage()],
                'blocks' => [], 'facts' => [],
            ], $status);
        }
        if ($e->errorCode() === 'rate_limited') {
            $resp->headers['Retry-After'] = (string) max(1, $e->retryAfter);
        }
        return $resp;
    }

    /**
     * @param array<string,mixed> $view
     * @param array{level:string,text:string}|null $notice
     */
    private function respond(Request $r, string $page, array $view, int $status, ?array $notice): Response
    {
        $view += ['facts' => [], 'blocks' => []];
        $view['portal'] = $this->name();
        $view['page'] = $page;
        $view['base'] = $this->base;
        $view['nav'] = $this->nav($page);
        $view['portals'] = $this->otherPortals();
        $view['csrf'] = Csrf::issue($r->usersId, $r->sessionId, $this->secret);
        $view['notice'] = $notice;
        return $r->json ? Response::json(['error' => false, 'data' => $this->jsonView($view)], $status) : Response::page($view, $status);
    }

    /** @return array<int,array{page:string,label:string,active:bool}> */
    private function nav(string $current): array
    {
        $out = [];
        foreach ($this->pages() as $page => $def) {
            if ($def[2]) {
                $out[] = ['page' => $page, 'label' => $def[1], 'active' => $page === $current];
            }
        }
        return $out;
    }

    /** @return array<int,array{portal:string,label:string}> the other areas this user may open */
    private function otherPortals(): array
    {
        $list = [];
        foreach ([['member', 'Member area', true], ['tutor', 'Tutor portal', $this->roles->tutorStatus !== null], ['admin', 'Admin portal', $this->roles->isAdmin]] as [$name, $label, $ok]) {
            if ($ok && $name !== $this->name()) {
                $list[] = ['portal' => $name, 'label' => $label];
            }
        }
        return $list;
    }

    /**
     * JSON form of a page: the same blocks with plain-data cells, plus the CSRF token and the flat "facts" used by scripts.
     * @param array<string,mixed> $v
     * @return array<string,mixed>
     */
    private function jsonView(array $v): array
    {
        $blocks = [];
        foreach ($v['blocks'] as $b) {
            switch ($b['type']) {
                case 'table':
                    $rows = [];
                    foreach ($b['rows'] as $row) {
                        $out = [];
                        foreach (array_keys($b['columns']) as $key) {
                            $out[$key] = Html::plain($row[$key] ?? '');
                        }
                        $rows[] = $out;
                    }
                    $blocks[] = ['type' => 'table', 'id' => $b['id'], 'title' => $b['title'], 'columns' => $b['columns'], 'rows' => $rows];
                    break;
                case 'kv':
                    $blocks[] = ['type' => 'kv', 'id' => $b['id'], 'title' => $b['title'], 'rows' => array_map(static function ($row) {
                        return ['label' => $row[0], 'value' => Html::plain($row[1])];
                    }, $b['rows'])];
                    break;
                case 'form':
                    $blocks[] = ['type' => 'form', 'id' => $b['id'], 'title' => $b['title'], 'action' => $b['action'], 'fields' => array_map(static function ($f) {
                        return $f['name'];
                    }, $b['fields'])];
                    break;
                default:
                    $blocks[] = $b;
            }
        }
        return [
            'portal' => $v['portal'], 'page' => $v['page'], 'title' => $v['title'] ?? '', 'csrf' => $v['csrf'],
            'notice' => $v['notice'], 'facts' => (object) $v['facts'], 'blocks' => $blocks,
        ];
    }

    // ----------------------------------------------------------------- helpers for subclasses ----

    /** @return array{0:int,1:int,2:int} page number (1-based), limit, offset */
    protected function paging(): array
    {
        $p = max(1, min(10000, $this->req->int('p')));
        return [$p, self::PAGE_SIZE, ($p - 1) * self::PAGE_SIZE];
    }

    /**
     * Pager block for a list loaded with limit PAGE_SIZE + 1 rows.
     * @param array<string,scalar> $params
     * @return array<string,mixed>
     */
    protected function pager(string $page, array $params, int $loaded): array
    {
        [$p] = $this->paging();
        return ['type' => 'pager', 'page' => $page, 'params' => $params, 'p' => $p, 'hasNext' => $loaded > self::PAGE_SIZE];
    }

    protected function currency(): string
    {
        return $this->c->settings()->get('currency.default');
    }

    /** Basis points as text: 1500 -> "15%", 1250 -> "12.5%" (integer arithmetic, display only). */
    protected static function percent(int $bps): string
    {
        $text = intdiv($bps, 100) . '.' . str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT);
        return rtrim(rtrim($text, '0'), '.') . '%';
    }

    /** Drop AVideo's per-session cached playback verdict for this user and video (the cache lives up to 10 minutes). */
    protected function purgeVerdict(int $usersId, int $videosId): void
    {
        if ($this->purge !== null) {
            ($this->purge)($usersId, $videosId);
        }
    }

    /** @param array<string,scalar> $params */
    protected function url(string $portal, ?string $page = null, array $params = []): string
    {
        return Html::url($this->base, $portal, $page, $params);
    }

    // ---- cells ----

    /** @return array<string,mixed> */
    protected static function money(int $minor, string $currency): array
    {
        return ['money' => $minor, 'currency' => $currency];
    }

    /** @param array<string,scalar> $params @return array<string,mixed> */
    protected static function link(string $text, string $page, array $params = [], ?string $portal = null): array
    {
        return ['link' => ['page' => $page, 'params' => $params, 'portal' => $portal], 'text' => $text];
    }

    /** @return array<string,mixed> */
    protected static function badge(string $text, ?string $level = null): array
    {
        $levels = [
            'PAID' => 'success', 'COMPLETED' => 'success', 'ACTIVE' => 'success', 'APPROVED' => 'success', 'PUBLISHED' => 'success', 'AVAILABLE' => 'success', 'SUCCEEDED' => 'success', 'PROCESSED' => 'success',
            'PENDING' => 'warning', 'REQUESTED' => 'warning', 'PROCESSING' => 'warning', 'APPLIED' => 'warning', 'DRAFT' => 'warning', 'CREATED' => 'warning',
            'FAILED' => 'danger', 'REJECTED' => 'danger', 'CANCELLED' => 'danger', 'REVERSED' => 'danger', 'REFUNDED' => 'danger', 'REVOKED' => 'danger', 'SUSPENDED' => 'danger', 'IGNORED' => 'default',
        ];
        return ['badge' => $text, 'level' => $level ?? ($levels[$text] ?? 'default')];
    }

    /** A one-button form inside a table cell. @param array<string,scalar> $fields @return array<string,mixed> */
    protected static function button(string $label, string $action, array $fields = [], string $level = 'default'): array
    {
        return ['button' => $label, 'action' => $action, 'fields' => $fields, 'level' => $level];
    }

    // ---- blocks ----

    /** @param array<string,string> $columns key => heading @param array<int,array<string,mixed>> $rows @return array<string,mixed> */
    protected static function table(string $id, string $title, array $columns, array $rows, string $empty = 'Nothing to show.'): array
    {
        return ['type' => 'table', 'id' => $id, 'title' => $title, 'columns' => $columns, 'rows' => $rows, 'empty' => $empty];
    }

    /** @param array<int,array{0:string,1:mixed}> $rows label, value @return array<string,mixed> */
    protected static function kv(string $id, string $title, array $rows): array
    {
        return ['type' => 'kv', 'id' => $id, 'title' => $title, 'rows' => $rows];
    }

    /**
     * @param array<int,array<string,mixed>> $fields
     * @param array<string,scalar> $hidden
     * @return array<string,mixed>
     */
    protected static function form(string $id, string $title, string $action, array $fields, string $submit, array $hidden = [], string $level = 'primary'): array
    {
        return ['type' => 'form', 'id' => $id, 'title' => $title, 'action' => $action, 'fields' => $fields, 'submit' => $submit, 'hidden' => $hidden, 'level' => $level];
    }

    /**
     * A search/filter form (GET) for a list page.
     * @param array<int,array<string,mixed>> $fields built with field()
     * @return array<string,mixed>
     */
    protected static function filter(string $page, array $fields): array
    {
        return ['type' => 'filter', 'id' => $page . '-filter', 'page' => $page, 'fields' => $fields];
    }

    /** @return array<string,mixed> */
    protected static function notice(string $level, string $text): array
    {
        return ['type' => 'notice', 'level' => $level, 'text' => $text];
    }

    /** @param mixed $value @param array<string,mixed> $extra @return array<string,mixed> */
    protected static function field(string $name, string $label, $value = '', string $type = 'text', array $extra = []): array
    {
        return ['name' => $name, 'label' => $label, 'value' => $value, 'type' => $type] + $extra;
    }
}
