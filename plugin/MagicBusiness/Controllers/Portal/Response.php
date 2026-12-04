<?php

namespace MagicBusiness\Controllers\Portal;

/** What a portal wants sent back: an HTML page (a view model for Html::page), a JSON document, or a redirect. */
final class Response
{
    public const PAGE = 'page';
    public const JSON = 'json';
    public const REDIRECT = 'redirect';

    /** @var string */
    public $kind;
    /** @var int */
    public $status;
    /** @var array<string,string> extra headers */
    public $headers = [];
    /** @var array<string,mixed> view model (kind PAGE) */
    public $view = [];
    /** @var array<string,mixed> JSON document (kind JSON) */
    public $payload = [];
    /** @var string redirect target (kind REDIRECT) */
    public $location = '';

    private function __construct(string $kind, int $status)
    {
        $this->kind = $kind;
        $this->status = $status;
    }

    /** @param array<string,mixed> $view */
    public static function page(array $view, int $status = 200): self
    {
        $r = new self(self::PAGE, $status);
        $r->view = $view;
        return $r;
    }

    /** @param array<string,mixed> $payload */
    public static function json(array $payload, int $status = 200): self
    {
        $r = new self(self::JSON, $status);
        $r->payload = $payload;
        return $r;
    }

    public static function redirect(string $location, int $status = 303): self
    {
        $r = new self(self::REDIRECT, $status);
        $r->location = $location;
        return $r;
    }
}
