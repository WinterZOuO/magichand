<?php

use MagicBusiness\Services\MediaGuard;
use PHPUnit\Framework\TestCase;

/** Which AVideo filenames does a direct-media request name? (pure function, no database) */
final class MediaGuardCandidatesTest extends TestCase
{
    public function testRenditionFileAndFolderYieldTheVideoFilename(): void
    {
        $c = MediaGuard::candidates(['file' => 'video_261203183158_vc653_SD.mp4', 'folder' => 'video_261203183158_vc653/']);
        $this->assertContains('video_261203183158_vc653', $c);
        $this->assertContains('video_261203183158_vc653_SD', $c);
        $c = MediaGuard::candidates(['file' => 'video_261203130700_v9ef9_360.mp4']);
        $this->assertContains('video_261203130700_v9ef9', $c);
    }

    public function testDirectFileWithoutRenditionAndHlsDirectory(): void
    {
        $this->assertContains('video_261203_abcde', MediaGuard::candidates(['file' => 'video_261203_abcde.mp4']));
        $this->assertContains('video_261203_abcde', MediaGuard::candidates(['videoDirectory' => 'video_261203_abcde/res720']));
    }

    public function testEveryIdentifierInTheRequestIsReportedNotJustTheFirst(): void
    {
        // The Phase 0 flaw: the first mappable identifier decided. A free folder must not hide the paid file.
        $c = MediaGuard::candidates(['file' => 'video_paid_aaaaa_720.mp4', 'folder' => 'video_free_bbbbb/']);
        $this->assertContains('video_paid_aaaaa', $c);
        $this->assertContains('video_free_bbbbb', $c);
    }

    public function testRequestUriDirectoryIsIncluded(): void
    {
        $c = MediaGuard::candidates(['file' => 'index.mp4'], '/videos/video_261203_zzzzz/index.mp4?x=1');
        $this->assertContains('video_261203_zzzzz', $c);
        $c = MediaGuard::candidates([], '/AVideo/videos/video_261203_yyyyy/video_261203_yyyyy_SD.mp4');
        $this->assertContains('video_261203_yyyyy', $c);
        $c = MediaGuard::candidates([], '/videos/video_261203_%78%78%78%78%78/a.mp4');
        $this->assertContains('video_261203_xxxxx', $c, 'percent-encoding in the URL path is decoded before matching');
    }

    public function testHostileInputNeverYieldsAnUnsafeCandidate(): void
    {
        $hostile = ['../../etc/passwd', "video_x\0.mp4", '..', '.', '', '   ', 'a b', 'ab', 'index.mp4', 'index', 'a/../../b', str_repeat('a', 300), "video_a\r\nSet-Cookie: x=y", 'video_a;rm -rf', "video_a' OR '1'='1"];
        foreach ($hostile as $bad) {
            foreach (MediaGuard::candidates(['file' => $bad]) as $name) {
                $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]{3,255}$/', $name, 'candidate from ' . json_encode($bad));
                $this->assertStringNotContainsString('/', $name);
                $this->assertStringNotContainsString("\0", $name);
            }
        }
        $this->assertSame([], MediaGuard::candidates(['file' => "video_x\0.mp4"]), 'a NUL byte discards the whole value');
        $this->assertSame([], MediaGuard::candidates(['file' => ['video_a_b'], 'folder' => 5]), 'array and int parameters are ignored');
        $this->assertSame([], MediaGuard::candidates([], ''));
        $this->assertSame([], MediaGuard::candidates(['file' => 'index.mp4']), 'AVideo playlists named index carry no video name');
    }

    public function testInternalAddressesAreExactMatchesOnly(): void
    {
        $guard = (new ReflectionClass(MediaGuard::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(MediaGuard::class, 'internalAddresses'))->setValue($guard, ['127.0.0.1', '::1']);
        $this->assertTrue($guard->isInternal('127.0.0.1'));
        $this->assertTrue($guard->isInternal('::1'));
        foreach ([null, '', '127.0.0.2', '127.0.0.1 ', '10.0.0.1', '172.18.0.1', '::ffff:127.0.0.1', '0.0.0.0'] as $addr) {
            $this->assertFalse($guard->isInternal($addr), var_export($addr, true));
        }
    }
}
