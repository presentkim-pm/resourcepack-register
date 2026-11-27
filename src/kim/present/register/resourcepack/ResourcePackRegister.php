<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\register\resourcepack;

use Ahc\Json\Comment as CommentedJsonDecoder;
use pocketmine\plugin\PluginBase;
use pocketmine\resourcepacks\ResourcePack as IResourcePack;
use pocketmine\resourcepacks\ResourcePackException;
use pocketmine\resourcepacks\ResourcePackManager;
use pocketmine\resourcepacks\ZippedResourcePack;
use pocketmine\Server;

use function array_filter;
use function array_values;
use function dirname;
use function count;
use function explode;
use function file_get_contents;
use function is_dir;
use function is_file;
use function is_writable;
use function json_encode;
use function ksort;
use function md5;
use function preg_replace;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class ResourcePackRegister{

    private function __construct(){}

    /**
     * Register the resource pack to the end of the resource stack.
     *
     * @param ResourcePackManager|null $manager The manager to register to, null (default) for the server's one
     *
     * @throws \InvalidArgumentException if the pack has an invalid UUID or a pack with the same UUID is registered already
     */
    public static function registerPack(IResourcePack $resourcePack, ?ResourcePackManager $manager = null) : void{
        $manager ??= Server::getInstance()->getResourcePackManager();
        $manager->setResourceStack([...$manager->getResourceStack(), $resourcePack]);
    }

    /**
     * Remove the resource pack with the given UUID (case-insensitive) from the resource stack.
     * Does nothing but return false if there is no such pack.
     *
     * @param ResourcePackManager|null $manager The manager to remove from, null (default) for the server's one
     *
     * @return bool whether a pack was removed
     */
    public static function unregisterPack(string $packId, ?ResourcePackManager $manager = null) : bool{
        $manager ??= Server::getInstance()->getResourcePackManager();
        $packId = strtolower($packId);
        $stack = $manager->getResourceStack();
        $remaining = array_values(array_filter($stack, static fn(IResourcePack $pack) => strtolower($pack->getPackId()) !== $packId));
        if(count($remaining) === count($stack)){
            return false;
        }
        $manager->setResourceStack($remaining);
        $manager->setPackEncryptionKey($packId, null);
        return true;
    }

    /**
     * Register resource pack from the specified directory of plugin resources
     *
     * @param bool $isTemp Whether archive to temporary dir. if false, archive to resource_packs dir
     *
     * @return IResourcePack the registered pack
     * @throws ResourcePackException if the pack could not be built
     */
    public static function registerFromResource(
        PluginBase $plugin,
        string $resourcePath,
        bool $isTemp = true,
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        return self::registerFromDirectory(
            $plugin->getResourcePath($resourcePath),
            $isTemp,
            $plugin->getName() . "." . str_replace("/", ".", $resourcePath),
            $manager
        );
    }

    /**
     * Register resource pack from the specified directory
     *
     * The directory must contain the manifest.json of the pack at its root.
     * Hidden files and folders (names starting with ".") are left out.
     *
     * @param bool   $isTemp     Whether archive to temporary dir. if false, archive to resource_packs dir
     * @param string $outputName Using when $isTemp is false, if empty, use md5 hash of $addonDir.
     *                           Characters other than letters, digits, ".", "_" and "-" are replaced with "_"
     *
     * @return IResourcePack the registered pack
     * @throws ResourcePackException if the pack could not be built
     */
    public static function registerFromDirectory(
        string $addonDir,
        bool $isTemp = true,
        string $outputName = "",
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        $manager ??= Server::getInstance()->getResourcePackManager();

        if($isTemp){
            $tmp = tempnam(sys_get_temp_dir(), "pm$");
            if($tmp === false){
                throw new ResourcePackException("Failed to create a temporary file");
            }
            try{
                self::archiveDirectory($addonDir, $tmp);
                $pack = new TempResourcePack($tmp);
            }finally{
                //TempResourcePack keeps the contents in memory, the file is never needed again
                self::removeFile($tmp);
            }
        }else{
            $name = preg_replace('/[^A-Za-z0-9._-]/', "_", $outputName !== "" ? $outputName : md5($addonDir));
            $output = $manager->getPath() . "_resourcepack-register." . $name . ".zip";
            try{
                self::archiveDirectory($addonDir, $output);
                $pack = new ZippedResourcePack($output);
            }catch(\Throwable $e){
                self::removeFile($output);
                throw $e;
            }
        }

        self::registerPack($pack, $manager);
        return $pack;
    }

    /**
     * Archive the files of $sourceDir into the zip file $outputPath.
     *
     * Entries are sorted and carry the modification time of their source file, so the same directory always
     * produces the same archive. (The client re-downloads a pack when its hash changes)
     *
     * @throws ResourcePackException
     */
    public static function archiveDirectory(string $sourceDir, string $outputPath) : void{
        if(!is_dir($sourceDir)){
            throw new ResourcePackException("Resource pack directory $sourceDir not found");
        }
        $outputDir = dirname($outputPath);
        if(!is_dir($outputDir) || !is_writable($outputDir)){
            throw new ResourcePackException("Output directory $outputDir does not exist or is not writable");
        }

        /** @var array<string, \SplFileInfo> $files */
        $files = [];
        try{
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS)
            );
            /** @var \SplFileInfo $fileInfo */
            foreach($iterator as $fileInfo){
                if(!$fileInfo->isFile()){
                    continue;
                }
                $innerPath = str_replace("\\", "/", $iterator->getSubPathname());
                foreach(explode("/", $innerPath) as $segment){
                    if(str_starts_with($segment, ".")){
                        continue 2;
                    }
                }
                $files[$innerPath] = $fileInfo;
            }
        }catch(\UnexpectedValueException $e){
            throw new ResourcePackException("Failed to read $sourceDir: " . $e->getMessage(), 0, $e);
        }
        ksort($files);

        $archive = new \ZipArchive();
        $openResult = $archive->open($outputPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if($openResult !== true){
            throw new ResourcePackException("Encountered ZipArchive error code $openResult while trying to create $outputPath");
        }

        foreach($files as $innerPath => $fileInfo){
            $realPath = $fileInfo->getPathname();
            $contents = file_get_contents($realPath);
            if($contents === false){
                $archive->unchangeAll();
                $archive->close();
                throw new ResourcePackException("Failed to open $realPath file");
            }

            if(str_ends_with($innerPath, ".json")){
                $contents = self::minifyJson($contents);
            }
            if(
                !$archive->addFromString($innerPath, $contents) ||
                !$archive->setCompressionName($innerPath, \ZipArchive::CM_DEFLATE) ||
                !$archive->setMtimeName($innerPath, $fileInfo->getMTime())
            ){
                $archive->unchangeAll();
                $archive->close();
                throw new ResourcePackException("Failed to add $innerPath to the archive");
            }
        }
        //ZipArchive::close() also raises a PHP warning on failure, which the server would turn into an exception
        if(!@$archive->close()){
            throw new ResourcePackException("Failed to write the archive $outputPath");
        }
    }

    /** Strips comments and whitespace from JSON (Minecraft allows comments in them). Invalid JSON is returned as it is. */
    private static function minifyJson(string $contents) : string{
        try{
            $encoded = json_encode(
                (new CommentedJsonDecoder())->decode($contents),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
        }catch(\RuntimeException){
            return $contents;
        }
        return $encoded === false ? $contents : $encoded;
    }

    private static function removeFile(string $path) : void{
        if(is_file($path)){
            unlink($path);
        }
    }
}
