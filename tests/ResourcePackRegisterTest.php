<?php

declare(strict_types=1);

namespace kim\present\register\resourcepack\tests;

use kim\present\register\resourcepack\ResourcePackRegister;
use kim\present\register\resourcepack\TempResourcePack;
use PHPUnit\Framework\Attributes\DataProvider;
use pocketmine\plugin\PluginBase;
use pocketmine\plugin\PluginDescription;
use pocketmine\resourcepacks\ResourcePackException;
use pocketmine\resourcepacks\ZippedResourcePack;

use function array_map;
use function array_values;
use function clearstatcache;
use function file_exists;
use function file_put_contents;
use function filemtime;
use function glob;
use function hash;
use function hash_file;
use function json_decode;
use function rename;
use function sort;
use function strlen;
use function touch;
use function unlink;

final class ResourcePackRegisterTest extends ResourcePackTestCase{

    private const UUID = "11111111-2222-4333-8444-555555555555";

    /** @return list<string> sorted entry names of a zip */
    private static function zipNames(string $zipPath) : array{
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $names = [];
        for($i = 0; $i < $zip->numFiles; ++$i){
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        return $names;
    }

    private static function zipRead(string $zipPath, string $name) : string|false{
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $data = $zip->getFromName($name);
        $zip->close();
        return $data;
    }

    private function sampleSource() : string{
        return $this->createSource([
            "manifest.json" => self::manifest(),
            "textures/item_texture.json" => "{ /* comment */ \"a\" : [ 1.0, 2, \"한글/slash\" ], }",
            "textures/items/apple.png" => "PNGDATA",
            "texts/en_US.lang" => "a=b\n",
            "texts/languages.json" => "not json at all {",
            ".hidden" => "x",
            ".git/config" => "x",
            "textures/.DS_Store" => "x",
        ]);
    }

    public function testArchiveContainsVisibleFilesSortedWithForwardSlashes() : void{
        $out = $this->workDir . "/out.zip";
        ResourcePackRegister::archiveDirectory($this->sampleSource(), $out);

        self::assertSame([
            "manifest.json",
            "texts/en_US.lang",
            "texts/languages.json",
            "textures/item_texture.json",
            "textures/items/apple.png",
        ], self::zipNames($out));
    }

    public function testJsonIsMinifiedAndOtherFilesAreKept() : void{
        $out = $this->workDir . "/out.zip";
        ResourcePackRegister::archiveDirectory($this->sampleSource(), $out);

        self::assertSame('{"a":[1.0,2,"한글/slash"]}', self::zipRead($out, "textures/item_texture.json"));
        self::assertSame("PNGDATA", self::zipRead($out, "textures/items/apple.png"));
        self::assertSame("a=b\n", self::zipRead($out, "texts/en_US.lang"));
        //Invalid JSON is not our business, keep it untouched
        self::assertSame("not json at all {", self::zipRead($out, "texts/languages.json"));
        $manifest = json_decode(self::zipRead($out, "manifest.json"), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame("Test Pack", $manifest->header->name);
    }

    public function testArchiveIsReproducible() : void{
        $source = $this->sampleSource();
        ResourcePackRegister::archiveDirectory($source, $this->workDir . "/a.zip");
        ResourcePackRegister::archiveDirectory($source, $this->workDir . "/b.zip");

        self::assertSame(hash_file("sha256", $this->workDir . "/a.zip"), hash_file("sha256", $this->workDir . "/b.zip"));
    }

    public function testArchiveOverwritesAnExistingFile() : void{
        $out = $this->workDir . "/out.zip";
        file_put_contents($out, "garbage that is not a zip");
        ResourcePackRegister::archiveDirectory($this->sampleSource(), $out);
        self::assertContains("manifest.json", self::zipNames($out));
    }

    public function testArchiveOfMissingDirectoryThrows() : void{
        $this->expectException(ResourcePackException::class);
        ResourcePackRegister::archiveDirectory($this->workDir . "/missing", $this->workDir . "/out.zip");
    }

    public function testArchiveToUnwritableLocationThrows() : void{
        $this->expectException(ResourcePackException::class);
        ResourcePackRegister::archiveDirectory($this->sampleSource(), $this->workDir . "/no/such/dir/out.zip");
    }

    public function testRegisterFromDirectoryTemp() : void{
        $manager = $this->createManager();
        $before = self::tempFiles();

        $pack = ResourcePackRegister::registerFromDirectory($this->sampleSource(), true, "", $manager);

        self::assertInstanceOf(TempResourcePack::class, $pack);
        self::assertSame(self::UUID, $pack->getPackId());
        self::assertSame("Test Pack", $pack->getPackName());
        self::assertSame("1.2.3", $pack->getPackVersion());
        self::assertSame([$pack], $manager->getResourceStack());
        self::assertSame($pack, $manager->getPackById(self::UUID));
        self::assertSame([self::UUID], $manager->getPackIdList());
        self::assertSame($before, self::tempFiles(), "the temporary archive must be deleted");
        self::assertSame([], glob($this->workDir . "/packs/_resourcepack-register*"), "temp packs are not written to resource_packs");
    }

    public function testTempPackServesTheWholeZipInChunks() : void{
        $manager = $this->createManager();
        $source = $this->createSource([
            "manifest.json" => self::manifest(),
            "big.bin" => random_bytes(300000), //incompressible, so the zip spans several chunks
        ]);
        $pack = ResourcePackRegister::registerFromDirectory($source, true, "", $manager);

        $size = $pack->getPackSize();
        self::assertGreaterThan(256 * 1024, $size);
        $data = "";
        for($offset = 0; $offset < $size; $offset += 128 * 1024){
            $data .= $pack->getPackChunk($offset, 128 * 1024);
        }
        self::assertSame($size, strlen($data), "the advertised size must be the real size");
        self::assertSame($pack->getSha256(), hash("sha256", $data, true));
        self::assertSame(32, strlen($pack->getSha256()));

        $zipPath = $this->workDir . "/served.zip";
        file_put_contents($zipPath, $data);
        self::assertContains("big.bin", self::zipNames($zipPath));
    }

    public function testTempPackChunkBounds() : void{
        $pack = ResourcePackRegister::registerFromDirectory($this->sampleSource(), true, "", $this->createManager());

        self::assertNotSame("", $pack->getPackChunk($pack->getPackSize() - 1, 10));
        foreach([[$pack->getPackSize(), 10], [-1, 10], [0, 0]] as [$start, $length]){
            try{
                $pack->getPackChunk($start, $length);
                self::fail("expected InvalidArgumentException for $start, $length");
            }catch(\InvalidArgumentException){
            }
        }
    }

    public function testRegisterFromDirectoryToResourcePacksFolder() : void{
        $manager = $this->createManager();
        $pack = ResourcePackRegister::registerFromDirectory($this->sampleSource(), false, "My Plugin/pack", $manager);

        self::assertInstanceOf(ZippedResourcePack::class, $pack);
        self::assertSame($this->workDir . "/packs/_resourcepack-register.My_Plugin_pack.zip", $pack->getPath());
        self::assertFileExists($pack->getPath());
        self::assertSame($pack, $manager->getPackById(self::UUID));
    }

    public function testRegisterFromDirectoryDefaultOutputNameIsHashOfDirectory() : void{
        $manager = $this->createManager();
        $source = $this->sampleSource();
        $pack = ResourcePackRegister::registerFromDirectory($source, false, "", $manager);

        self::assertInstanceOf(ZippedResourcePack::class, $pack);
        self::assertSame($this->workDir . "/packs/_resourcepack-register." . md5($source) . ".zip", $pack->getPath());
    }

    public function testFailedBuildLeavesNothingBehind() : void{
        $manager = $this->createManager();
        $source = $this->createSource(["texts/en_US.lang" => "no manifest here"]);
        $before = self::tempFiles();

        foreach([true, false] as $isTemp){
            try{
                ResourcePackRegister::registerFromDirectory($source, $isTemp, "broken", $manager);
                self::fail("expected ResourcePackException");
            }catch(ResourcePackException){
            }
        }

        self::assertSame($before, self::tempFiles());
        self::assertSame([], glob($this->workDir . "/packs/_resourcepack-register*"));
        self::assertSame([], $manager->getResourceStack());
    }

    public function testEmptyDirectoryThrows() : void{
        $dir = $this->workDir . "/empty";
        mkdir($dir);
        $before = self::tempFiles();
        try{
            ResourcePackRegister::registerFromDirectory($dir, true, "", $this->createManager());
            self::fail("expected ResourcePackException");
        }catch(ResourcePackException){
        }
        self::assertSame($before, self::tempFiles());
    }

    public function testRegisteringTheSamePackTwiceThrowsAndKeepsTheStack() : void{
        $manager = $this->createManager();
        $source = $this->sampleSource();
        $first = ResourcePackRegister::registerFromDirectory($source, true, "", $manager);

        try{
            ResourcePackRegister::registerFromDirectory($source, true, "", $manager);
            self::fail("expected InvalidArgumentException");
        }catch(\InvalidArgumentException){
        }
        self::assertSame([$first], $manager->getResourceStack());
        self::assertSame([self::UUID], $manager->getPackIdList());
    }

    public function testRegisterAppendsToExistingStack() : void{
        $manager = $this->createManager();
        $a = ResourcePackRegister::registerFromDirectory(
            $this->createSource(["manifest.json" => self::manifest("aaaaaaaa-2222-4333-8444-555555555555", "A")], "a"),
            true, "", $manager
        );
        $b = ResourcePackRegister::registerFromDirectory(
            $this->createSource(["manifest.json" => self::manifest("bbbbbbbb-2222-4333-8444-555555555555", "B")], "b"),
            true, "", $manager
        );

        self::assertSame([$a, $b], $manager->getResourceStack());
        self::assertSame($b, $manager->getPackById("BBBBBBBB-2222-4333-8444-555555555555"), "lookup is case-insensitive");
    }

    public function testUnregisterPack() : void{
        $manager = $this->createManager();
        $pack = ResourcePackRegister::registerFromDirectory($this->sampleSource(), true, "", $manager);
        $manager->setPackEncryptionKey(self::UUID, str_repeat("k", 32));

        self::assertFalse(ResourcePackRegister::unregisterPack("00000000-0000-4000-8000-000000000000", $manager));
        self::assertSame([$pack], $manager->getResourceStack());

        self::assertTrue(ResourcePackRegister::unregisterPack(strtoupper(self::UUID), $manager));
        self::assertSame([], $manager->getResourceStack());
        self::assertNull($manager->getPackById(self::UUID));
        self::assertNull($manager->getPackEncryptionKey(self::UUID));

        //and it can be registered again
        ResourcePackRegister::registerPack($pack, $manager);
        self::assertSame([$pack], $manager->getResourceStack());
    }

    public function testRegisterFromResourceUsesPluginResourcePathAndName() : void{
        $manager = $this->createManager();
        $source = $this->createSource(["manifest.json" => self::manifest()], "resources/pack");

        $plugin = $this->createStub(PluginBase::class);
        $plugin->method("getResourcePath")->willReturnCallback(fn(string $name) => $this->workDir . "/resources/" . $name);
        //getName() is final, so give the plugin a real description
        (new \ReflectionProperty(PluginBase::class, "description"))->setValue(
            $plugin,
            new PluginDescription(["name" => "MyPlugin", "version" => "1.0.0", "main" => "My\\Plugin", "api" => "5.0.0"])
        );

        $pack = ResourcePackRegister::registerFromResource($plugin, "pack", false, $manager);

        self::assertInstanceOf(ZippedResourcePack::class, $pack);
        self::assertSame($this->workDir . "/packs/_resourcepack-register.MyPlugin.pack.zip", $pack->getPath());
        self::assertSame([$pack], $manager->getResourceStack());
    }

    /** Marks the archive with an old modification time, so a rewrite can be told apart. */
    private static function markOld(string $path) : int{
        touch($path, 1_000_000_000);
        clearstatcache();
        return 1_000_000_000;
    }

    public function testArchiveIfChangedSkipsAnUnchangedSource() : void{
        $source = $this->sampleSource();
        $out = $this->workDir . "/out.zip";

        self::assertTrue(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
        $hash = hash_file("sha256", $out);
        $old = self::markOld($out);

        self::assertFalse(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
        self::assertSame($old, filemtime($out), "the archive must not be rewritten");
        self::assertSame($hash, hash_file("sha256", $out));
    }

    public function testArchiveIfChangedReusesTheOutputOfArchiveDirectory() : void{
        $source = $this->sampleSource();
        $out = $this->workDir . "/out.zip";
        ResourcePackRegister::archiveDirectory($source, $out);

        self::assertFalse(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
    }

    /** @return iterable<string, array{\Closure(string) : void}> */
    public static function sourceChanges() : iterable{
        yield "contents" => [static fn(string $dir) => file_put_contents("$dir/textures/items/apple.png", "OTHERPNG")];
        yield "same size contents" => [static function(string $dir) : void{
            $mtime = filemtime("$dir/texts/en_US.lang");
            file_put_contents("$dir/texts/en_US.lang", "a=c\n");
            touch("$dir/texts/en_US.lang", $mtime);
        }];
        yield "modification time" => [static fn(string $dir) => touch("$dir/texts/en_US.lang", 1_234_567_890)];
        yield "added file" => [static fn(string $dir) => file_put_contents("$dir/texts/ko_KR.lang", "a=b\n")];
        yield "removed file" => [static fn(string $dir) => unlink("$dir/texts/en_US.lang")];
        yield "renamed file" => [static fn(string $dir) => rename("$dir/texts/en_US.lang", "$dir/texts/en_GB.lang")];
    }

    /** @param \Closure(string) : void $change */
    #[DataProvider("sourceChanges")]
    public function testArchiveIfChangedRebuildsAChangedSource(\Closure $change) : void{
        $source = $this->sampleSource();
        $out = $this->workDir . "/out.zip";
        ResourcePackRegister::archiveDirectoryIfChanged($source, $out);
        self::markOld($out);

        $change($source);
        clearstatcache();

        self::assertTrue(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
        $rebuilt = $this->workDir . "/rebuilt.zip";
        ResourcePackRegister::archiveDirectory($source, $rebuilt);
        self::assertSame(hash_file("sha256", $rebuilt), hash_file("sha256", $out), "same as a fresh build");
    }

    public function testArchiveIfChangedRebuildsAForeignFile() : void{
        $source = $this->sampleSource();
        $out = $this->workDir . "/out.zip";
        foreach(["garbage that is not a zip", ""] as $contents){
            file_put_contents($out, $contents);
            self::assertTrue(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
            self::assertContains("manifest.json", self::zipNames($out));
        }

        //A zip without the fingerprint comment, like one built by resourcepack-register 2.0.0
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($out));
        self::assertTrue($zip->setArchiveComment(""));
        self::assertTrue($zip->close());
        self::assertTrue(ResourcePackRegister::archiveDirectoryIfChanged($source, $out));
    }

    public function testRegisterToResourcePacksFolderReusesTheZipOnRestart() : void{
        $source = $this->sampleSource();
        $first = ResourcePackRegister::registerFromDirectory($source, false, "pack", $this->createManager());
        self::assertInstanceOf(ZippedResourcePack::class, $first);
        $old = self::markOld($first->getPath());

        //a server restart: a new manager, same source
        $second = ResourcePackRegister::registerFromDirectory($source, false, "pack", $this->createManager());

        self::assertInstanceOf(ZippedResourcePack::class, $second);
        self::assertSame($first->getPath(), $second->getPath());
        self::assertSame($old, filemtime($second->getPath()), "the zip must be reused");
        self::assertSame($first->getSha256(), $second->getSha256());
    }

    public function testLoadZippedPackRebuildsADamagedZipWithAMatchingFingerprint() : void{
        $source = $this->sampleSource();
        $out = $this->workDir . "/packs/pack.zip";
        ResourcePackRegister::archiveDirectory($source, $out);
        $fingerprint = (function() use ($out) : string{
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($out));
            $comment = $zip->getArchiveComment();
            $zip->close();
            return $comment;
        })();

        //Same fingerprint, but no manifest any more
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($out));
        self::assertTrue($zip->deleteName("manifest.json"));
        self::assertTrue($zip->close());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($out));
        self::assertSame($fingerprint, $zip->getArchiveComment());
        $zip->close();

        $pack = ResourcePackRegister::loadZippedPack($source, $out);
        self::assertSame(self::UUID, $pack->getPackId());
        self::assertContains("manifest.json", self::zipNames($out));
    }

    public function testNonJsonFilesAreStoredByteForByte() : void{
        $binary = random_bytes(200000);
        $source = $this->createSource(["manifest.json" => self::manifest(), "sounds/a.ogg" => $binary]);
        $out = $this->workDir . "/out.zip";
        ResourcePackRegister::archiveDirectory($source, $out);

        self::assertSame($binary, self::zipRead($out, "sounds/a.ogg"));
    }
}
