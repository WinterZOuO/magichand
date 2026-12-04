<?php

use MagicBusiness\Services\SqlSplitter;
use PHPUnit\Framework\TestCase;

final class SqlSplitterTest extends TestCase
{
    public function testSplitsSimpleStatementsAndDropsEmptyOnes(): void
    {
        $this->assertSame(['SELECT 1', 'SELECT 2'], SqlSplitter::split("SELECT 1;;\n  SELECT 2;\n"));
    }

    public function testSemicolonInsideStringsIsNotASeparator(): void
    {
        $sql = "INSERT INTO t (a) VALUES ('x;y'); INSERT INTO t (a) VALUES (\"p;q\"); SELECT `we;ird`;";
        $this->assertCount(3, SqlSplitter::split($sql));
        $this->assertSame("INSERT INTO t (a) VALUES ('x;y')", SqlSplitter::split($sql)[0]);
    }

    public function testEscapedAndDoubledQuotes(): void
    {
        $parts = SqlSplitter::split("SELECT 'it''s; fine'; SELECT 'a\\'b;c'; SELECT 3;");
        $this->assertCount(3, $parts);
        $this->assertSame("SELECT 'it''s; fine'", $parts[0]);
        $this->assertSame("SELECT 'a\\'b;c'", $parts[1]);
    }

    public function testCommentsAreStripped(): void
    {
        $sql = "-- leading comment; with semicolon\nSELECT 1; # trailing; comment\n/* block ; comment */ SELECT 2;";
        $this->assertSame(['SELECT 1', 'SELECT 2'], SqlSplitter::split($sql));
    }

    public function testStatementWithoutTrailingSemicolon(): void
    {
        $this->assertSame(['SELECT 1'], SqlSplitter::split('SELECT 1'));
    }

    public function testDoubleDashWithoutSpaceIsNotAComment(): void
    {
        // MySQL: "--" only starts a comment when followed by whitespace; "5--3" is arithmetic.
        $this->assertSame(['SELECT 5--3'], SqlSplitter::split('SELECT 5--3;'));
    }

    public function testMultiLineCreateTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `mh_x` (\n  `id` INT NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n";
        $parts = SqlSplitter::split($sql);
        $this->assertCount(1, $parts);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `mh_x`', $parts[0]);
    }
}
