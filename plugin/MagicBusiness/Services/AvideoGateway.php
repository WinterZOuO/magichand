<?php

namespace MagicBusiness\Services;

/**
 * The ONLY door to AVideo-owned data (users and videos tables, media files). Business services depend on this
 * interface, never on AVideo classes, so they are testable on a scratch schema and survive core refactoring.
 * All methods are read-only: MagicBusiness never writes to core tables.
 */
interface AvideoGateway
{
    /** @return array{id:int,user:string,name:string,email:string,status:string,isAdmin:bool}|null */
    public function user(int $usersId): ?array;

    public function isCoreAdmin(int $usersId): bool;

    /** Number of AVideo accounts (every account is a member). */
    public function countUsers(): int;

    /** Human-readable name (name, else login, else "user #id"). */
    public function displayName(int $usersId): string;

    /** @return array<int,array<string,mixed>> id, user, name, email, created, isAdmin */
    public function searchUsers(string $query, int $limit = 50, int $offset = 0): array;

    /** @return array{id:int,users_id:int,title:string,filename:string,status:string,type:string,created:string}|null */
    public function video(int $videosId): ?array;

    public function videoByFilename(string $filename): ?array;

    /** @return array<int,array<string,mixed>> videos owned by the user (newest first) */
    public function videosOwnedBy(int $usersId, int $limit = 200, int $offset = 0): array;

    /** @param int[] $ids @return array<int,array<string,mixed>> keyed by video id */
    public function videosByIds(array $ids): array;

    /** True when a progressive MP4 file exists for the video (the only delivery format of Phase 1). */
    public function hasProgressiveMp4(array $video): bool;
}
