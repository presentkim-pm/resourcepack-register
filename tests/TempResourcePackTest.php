<?php

declare(strict_types=1);

namespace kim\present\register\resourcepack\tests;

use kim\present\register\resourcepack\ResourcePackRegister;
use kim\present\register\resourcepack\TempResourcePack;
use pocketmine\resourcepacks\ResourcePackException;

use function file_put_contents;
use function json_encode;
use function touch;

final class TempResourcePackTest extends ResourcePackTestCase{

    private function zipWith(string $manifest) : string{
        $dir = $this->createSource(["manifest.json" => $manifest], "src-" . md5($manifest));
        $zip = $this->workDir . "/" . md5($manifest) . ".zip";
        ResourcePackRegister::archiveDirectory($dir, $zip);
        return $zip;
    }

    public function testReadsManifestWithCommentsAndTrailingCommas() : void{
        $pack = new TempResourcePack($this->zipWith(self::manifest()));
        self::assertSame("Test Pack", $pack->getPackName());
        self::assertSame("11111111-2222-4333-8444-555555555555", $pack->getPackId());
        self::assertSame("1.2.3", $pack->getPackVersion());
    }

    public function testContentsSurviveDeletionOfTheFile() : void{
        $zip = $this->zipWith(self::manifest());
        $pack = new TempResourcePack($zip);
        $size = $pack->getPackSize();
        unlink($zip);
        self::assertSame($size, strlen($pack->getPackChunk(0, $size + 100)));
    }

    public function testMissingFile() : void{
        $this->expectException(ResourcePackException::class);
        new TempResourcePack($this->workDir . "/nope.zip");
    }

    public function testEmptyFile() : void{
        touch($this->workDir . "/empty.zip");
        $this->expectException(ResourcePackException::class);
        new TempResourcePack($this->workDir . "/empty.zip");
    }

    public function testNotAZip() : void{
        file_put_contents($this->workDir . "/bad.zip", "this is not a zip file");
        $this->expectException(ResourcePackException::class);
        new TempResourcePack($this->workDir . "/bad.zip");
    }

    public function testNoManifest() : void{
        $dir = $this->createSource(["a.txt" => "a"], "nomanifest");
        ResourcePackRegister::archiveDirectory($dir, $this->workDir . "/nomanifest.zip");
        $this->expectException(ResourcePackException::class);
        $this->expectExceptionMessage("manifest.json not found");
        new TempResourcePack($this->workDir . "/nomanifest.zip");
    }

    /** @return iterable<string, array{string}> */
    public static function invalidManifests() : iterable{
        yield "broken json" => ["{ not json"];
        yield "not an object" => ["[1, 2]"];
        yield "missing header" => [json_encode(["format_version" => 2, "modules" => []])];
        yield "invalid uuid" => [self::manifest("not-a-uuid")];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidManifests')]
    public function testInvalidManifest(string $manifest) : void{
        $zip = $this->zipWith($manifest);
        $this->expectException(ResourcePackException::class);
        new TempResourcePack($zip);
    }
}
