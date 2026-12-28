<?php declare(strict_types=1);

/**
 * Victor The Cleaner for Composer.
 *
 * Copyright (c) 2015 David Grudl (https://davidgrudl.com)
 */

namespace DG\ComposerCleaner;

use Composer\IO\IOInterface;
use Composer\Util\Filesystem;
use FilesystemIterator;
use stdClass;


class Cleaner
{
	/** @var IOInterface */
	private $io;

	/** @var Filesystem */
	private $fileSystem;

	/** @var int */
	private $removedCount = 0;

	/** @var array */
	private static $allowedComposerTypes = [null, 'library', 'composer-plugin'];

	/** @var string[] */
	private static $alwaysIgnore = ['composer.json', 'license*', 'LICENSE*', '.phpstorm.meta.php'];


	public function __construct(IOInterface $io, Filesystem $fileSystem)
	{
		$this->io = $io;
		$this->fileSystem = $fileSystem;
	}


	public function clean($vendorDir, array $ignorePaths = []): void
	{
		clearstatcache(true); // Composer may have just replaced a directory with a link
		$vendorDir = realpath($vendorDir) ?: $vendorDir;

		foreach (new FilesystemIterator($vendorDir) as $packageVendor) {
			if (!$packageVendor->isDir()) {
				continue;
			}
			foreach (new FilesystemIterator((string) $packageVendor) as $packageName) {
				if (!$packageName->isDir()) {
					continue;
				}
				$name = $packageVendor->getFilename() . '/' . $packageName->getFilename();
				$path = (string) $packageName;
				if (!self::isPhysical($path)) {
					$this->io->write("Composer cleaner: Skipped symlinked/junction package $name", true, IOInterface::VERBOSE);
					continue;
				}
				$ignore = $ignorePaths[$name] ?? null;
				if ($ignore === true) {
					$this->io->write("Composer cleaner: Skipped package $name", true, IOInterface::VERBOSE);
				} else {
					$this->io->write("Composer cleaner: Package $name", true, IOInterface::VERBOSE);
					$this->processPackage($path, (array) $ignore);
				}
			}
		}

		$this->io->write("Composer cleaner: Removed $this->removedCount files or directories.");
	}


	private function processPackage(string $packageDir, array $ignoreFiles): void
	{
		$data = $this->loadComposerJson($packageDir);
		$type = $data->type ?? null;
		if (!$data || !in_array($type, self::$allowedComposerTypes, true)) {
			return;
		}

		foreach ($this->getExcludes($data) as $exclude) {
			$dir = trim(ltrim($exclude, '.'), '/');
			if ($dir && strpos($dir, '..') === false && !self::matchMask($dir, $ignoreFiles)) {
				$this->remove($packageDir . '/' . $dir);
			}
		}

		foreach ($this->getSources($data) as $source) {
			$dir = strstr(ltrim(ltrim($source, '.'), '/') . '/', '/', true);
			$ignoreFiles[] = $dir;
		}

		if (!$ignoreFiles || self::matchMask('', $ignoreFiles)) {
			return;
		}

		$ignoreFiles = array_merge($ignoreFiles, self::$alwaysIgnore);

		foreach (new FilesystemIterator($packageDir) as $path) {
			$fileName = $path->getFilename();
			if (!self::matchMask($fileName, $ignoreFiles)) {
				$this->remove((string) $path);
			}
		}
	}


	/**
	 * Removes a file, a directory or a link, but never anything that a link leads to.
	 */
	private function remove(string $path): void
	{
		if (!self::isPhysical(dirname($path))) {
			return;
		}

		$this->io->write("Composer cleaner: Removing $path", true, IOInterface::VERBOSE);
		if ($this->removeLinks($path)) {
			$this->fileSystem->remove($path); // follows junctions in PHP < 8.1 and ignores dangling links
		}
		$this->removedCount++;
	}


	/**
	 * Deletes the path if it is a link, otherwise links to directories inside it.
	 * Returns false if any of them cannot be deleted.
	 */
	private function removeLinks(string $path): bool
	{
		if (!self::isPhysical($path)) {
			return @unlink($path) || @rmdir($path); // @ link may be locked
		}

		foreach (is_dir($path) ? new FilesystemIterator($path) : [] as $item) {
			if ($item->isDir() && !$this->removeLinks((string) $item)) {
				return false;
			}
		}

		return true;
	}


	/**
	 * Checks whether the path is free of symlinks and junctions, which may lead to someone's working copy.
	 */
	private static function isPhysical(string $path): bool
	{
		return realpath($path) === strtr($path, '/', DIRECTORY_SEPARATOR);
	}


	/**
	 * @param  string[]  $patterns
	 */
	public static function matchMask(string $fileName, array $patterns): bool
	{
		foreach ($patterns as $pattern) {
			if (fnmatch($pattern, $fileName)) {
				return true;
			}
		}

		return false;
	}


	/**
	 * @return string[]
	 */
	private function getSources(stdClass $data): array
	{
		if (empty($data->autoload)) {
			return [];
		}

		$sources = isset($data->bin) ? (array) $data->bin : [];

		foreach ($data->autoload as $type => $items) {
			if ($type === 'psr-0') {
				foreach ($items as $namespace => $paths) {
					$namespace = strtr($namespace, '\_', '//');
					foreach ((array) $paths as $path) {
						$sources[] = rtrim($path, '\/') . '/' . $namespace;
					}
				}
			} elseif ($type === 'psr-4') {
				foreach ($items as $paths) {
					$sources = array_merge($sources, (array) $paths);
				}
			} elseif ($type === 'classmap' || $type === 'files') {
				$sources = array_merge($sources, (array) $items);

			} elseif ($type === 'exclude-from-classmap') {
				// ignore

			} else {
				$this->io->writeError("unknown autoload type $type");
				return [];
			}
		}

		return $sources;
	}


	/**
	 * @return string[]
	 */
	private function getExcludes(stdClass $data)
	{
		return empty($data->autoload->{'exclude-from-classmap'})
			? []
			: (array) $data->autoload->{'exclude-from-classmap'};
	}


	public function loadComposerJson(string $dir): ?stdClass
	{
		$file = $dir . '/composer.json';
		if (!is_file($file)) {
			$this->io->writeError("Composer cleaner: File $file not found.", true, IOInterface::VERBOSE);
			return null;
		}
		$data = json_decode(file_get_contents($file));
		if (!$data instanceof stdClass) {
			$this->io->writeError("Composer cleaner: Invalid $file.");
			return null;
		}
		return $data;
	}
}
