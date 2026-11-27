<?php

declare(strict_types=1);

namespace kim\present\register\resourcepack\tests;

use PHPUnit\Framework\TestCase;
use pocketmine\resourcepacks\ResourcePackManager;

use function bin2hex;
use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

abstract class ResourcePackTestCase extends TestCase{

    protected string $workDir;

    protected function setUp() : void{
        $this->workDir = sys_get_temp_dir() . "/rpr-test-" . bin2hex(random_bytes(6));
        mkdir($this->workDir . "/packs", 0777, true);
    }

    protected function tearDown() : void{
        self::removeTree($this->workDir);
    }

    protected static function removeTree(string $path) : void{
        if(!is_dir($path)){
            @unlink($path);
            return;
        }
        foreach(scandir($path) as $entry){
            if($entry !== "." && $entry !== ".."){
                self::removeTree("$path/$entry");
            }
        }
        rmdir($path);
    }

    protected function createManager() : ResourcePackManager{
        //The constructor reads resource_packs.yml, which needs ext-yaml. Only the path is needed here.
        $manager = (new \ReflectionClass(ResourcePackManager::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ResourcePackManager::class, "path"))->setValue($manager, $this->workDir . "/packs");
        return $manager;
    }

    /** @return string manifest.json contents */
    protected static function manifest(string $uuid = "11111111-2222-4333-8444-555555555555", string $name = "Test Pack") : string{
        return <<<JSON
        {
            // Mojang allows comments in manifests
            "format_version": 2,
            "header": {
                "name": "$name",
                "description": "A pack",
                "uuid": "$uuid",
                "version": [1, 2, 3],
                "min_engine_version": [1, 16, 0],
            },
            "modules": [
                {"type": "resources", "uuid": "99999999-2222-4333-8444-555555555555", "version": [1, 0, 0]}
            ]
        }
        JSON;
    }

    /**
     * Creates a pack source directory and returns its path.
     *
     * @param array<string, string> $files relative path => contents
     */
    protected function createSource(array $files, string $dirName = "source") : string{
        $dir = $this->workDir . "/" . $dirName;
        foreach($files as $path => $contents){
            $full = "$dir/$path";
            if(!is_dir(dirname($full))){
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $contents);
        }
        return $dir;
    }

    /** @return list<string> */
    protected static function tempFiles() : array{
        return glob(sys_get_temp_dir() . '/pm*') ?: [];
    }
}
