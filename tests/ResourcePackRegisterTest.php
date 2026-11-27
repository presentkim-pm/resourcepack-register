<?php

declare(strict_types=1);

namespace kim\present\register\resourcepack\tests;

use kim\present\register\resourcepack\ResourcePackRegister;
use kim\present\register\resourcepack\TempResourcePack;
use pocketmine\plugin\PluginBase;
use pocketmine\plugin\PluginDescription;
use pocketmine\resourcepacks\ResourcePackException;
use pocketmine\resourcepacks\ZippedResourcePack;

use function array_map;
use function array_values;
use function file_exists;
use function glob;
use function hash;
use function hash_file;
use function json_decode;
use function sort;
use function strlen;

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
}
