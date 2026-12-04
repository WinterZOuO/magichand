<?php

use MagicBusiness\Services\PlaybackProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaybackProbeTest extends TestCase
{
    public function testOffModeHasNoOpinion(): void
    {
        $cfg = ['mode' => 'off', 'videoIds' => '1,2', 'userIds' => '9'];
        $this->assertSame(0, PlaybackProbe::decideWatch(9, 1, $cfg));
        $this->assertSame(0, PlaybackProbe::decideWatch(0, 2, $cfg));
    }

    public function testDefaultsAreInert(): void
    {
        $this->assertSame(0, PlaybackProbe::decideWatch(1, 1, []));
    }

    public function testDenyModeOnlyAffectsListedVideos(): void
    {
        $cfg = ['mode' => 'deny', 'videoIds' => '5, 6', 'userIds' => ''];
        $this->assertSame(-1, PlaybackProbe::decideWatch(3, 5, $cfg));
        $this->assertSame(-1, PlaybackProbe::decideWatch(0, 6, $cfg), 'anonymous too');
        $this->assertSame(0, PlaybackProbe::decideWatch(3, 7, $cfg), 'unlisted video: no opinion');
    }

    public function testGrantModeApprovesOnlyListedUsersOnListedVideos(): void
    {
        $cfg = ['mode' => 'grant', 'videoIds' => '5', 'userIds' => '10,11'];
        $this->assertSame(1, PlaybackProbe::decideWatch(10, 5, $cfg));
        $this->assertSame(-1, PlaybackProbe::decideWatch(12, 5, $cfg), 'other user denied');
        $this->assertSame(-1, PlaybackProbe::decideWatch(0, 5, $cfg), 'anonymous denied');
        $this->assertSame(0, PlaybackProbe::decideWatch(10, 6, $cfg), 'unlisted video: no opinion');
    }

    public function testInvalidIdsAreIgnored(): void
    {
        $this->assertSame([3, 9], PlaybackProbe::ids('3, x, -4, 0, 9,, 3, 1.5'));
        $cfg = ['mode' => 'deny', 'videoIds' => 'abc', 'userIds' => ''];
        $this->assertSame(0, PlaybackProbe::decideWatch(1, 1, $cfg));
    }

    #[DataProvider('mediaPaths')]
    public function testVideoFilenameExtraction(string $in, string $expected): void
    {
        $this->assertSame($expected, PlaybackProbe::videoFilenameFrom($in));
    }

    public static function mediaPaths(): array
    {
        return [
            'hls dir' => ['v_20261203_abc123', 'v_20261203_abc123'],
            'hls resolution dir' => ['v_20261203_abc123/res720', 'v_20261203_abc123'],
            'mp4 file' => ['v_20261203_abc123.mp4', 'v_20261203_abc123'],
            'mp4 with resolution' => ['v_20261203_abc123_720.mp4', 'v_20261203_abc123'],
            'index file only' => ['index.mp4', ''],
            'traversal attempt' => ['../../etc/passwd', ''],
            'empty' => ['', ''],
        ];
    }
}
