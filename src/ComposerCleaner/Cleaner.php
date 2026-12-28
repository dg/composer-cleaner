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
use function count;


class Cleaner
{
	private int $removedCount = 0;

	/** @var list<string|null> */
	private static array $allowedComposerTypes = [null, 'library', 'composer-plugin'];

	/** @var list<string> */
	private static array $alwaysIgnore = ['composer.json', 'license*', 'LICENSE*', '.phpstorm.meta.php'];


	public function __construct(
		private readonly IOInterface $io,
		private readonly Filesystem $fileSystem,
	) {
	}


	/**
	 * @param  array<string, true|list<string>>  $ignorePaths
	 */
	public function clean(string $vendorDir, array $ignorePaths = []): void
	{
		/** @var array<string, list<string>> $defaultIgnore */
		$defaultIgnore = require __DIR__ . '/default-ignore.php';

		clearstatcache(clear_realpath_cache: true); // Composer may have just replaced a directory with a link
		$vendorDir = realpath($vendorDir) ?: $vendorDir;

		foreach (new FilesystemIterator($vendorDir) as $packageVendor) {
			assert($packageVendor instanceof \SplFileInfo);
			if (!$packageVendor->isDir()) {
				continue;
			}
			foreach (new FilesystemIterator((string) $packageVendor) as $packageName) {
				assert($packageName instanceof \SplFileInfo);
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
				} elseif (file_exists($path . '/.git') || self::isMounted($path)) {
					$this->io->write("Composer cleaner: Skipped working copy of package $name", true, IOInterface::VERBOSE);
				} else {
					$this->io->write("Composer cleaner: Package $name", true, IOInterface::VERBOSE);
					$this->processPackage($path, [...$defaultIgnore[$name] ?? [], ...(array) $ignore]);
				}
			}
		}

		$this->io->write("Composer cleaner: Removed $this->removedCount files or directories.");
	}


	/**
	 * @param  list<string>  $ignoreFiles
	 */
	private function processPackage(string $packageDir, array $ignoreFiles): void
	{
		$data = $this->loadComposerJson($packageDir);
		$type = $data->type ?? null;
		if (!$data || !in_array($type, self::$allowedComposerTypes, true)) {
			return;
		}

		foreach ($this->getExcludes($data) as $exclude) {
			$dir = trim(ltrim($exclude, '.'), '/');
			if ($dir && !str_contains($dir, '..')) {
				$this->removeUnmatched($packageDir . '/' . $dir, $dir, $ignoreFiles);
			}
		}

		foreach ($this->getSources($data) as $source) {
			$dir = explode('/', ltrim(ltrim($source, '.'), '/'), 2)[0];
			$ignoreFiles[] = $dir;
		}

		if (!$ignoreFiles || self::matchMask('', $ignoreFiles)) {
			return;
		}

		$ignoreFiles = [...$ignoreFiles, ...self::$alwaysIgnore];

		foreach (new FilesystemIterator($packageDir) as $path) {
			assert($path instanceof \SplFileInfo);
			$this->removeUnmatched((string) $path, $path->getFilename(), $ignoreFiles);
		}
	}


	/**
	 * Removes the path unless a mask matches it, descending into a directory that a mask with a slash leads into.
	 * @param  list<string>  $masks
	 */
	private function removeUnmatched(string $path, string $relative, array $masks): void
	{
		if (self::matchPath($relative, $masks)) {
			return;
		} elseif (is_dir($path) && self::isPhysical($path) && self::matchPath($relative, $masks, ancestor: true)) {
			foreach (new FilesystemIterator($path) as $item) {
				assert($item instanceof \SplFileInfo);
				$this->removeUnmatched((string) $item, $relative . '/' . $item->getFilename(), $masks);
			}
		} else {
			$this->remove($path);
		}
	}


	/**
	 * Removes a file, a directory or a link, but never anything that a link leads to.
	 */
	private function remove(string $path): void
	{
		if (!@lstat($path) || !self::isPhysical(dirname($path))) { // @ path may not exist
			return;
		}

		$this->io->write("Composer cleaner: Removing $path", true, IOInterface::VERBOSE);
		if ($this->removeLinks($path)) {
			$this->fileSystem->remove($path); // ignores dangling links and might follow the others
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
			assert($item instanceof \SplFileInfo);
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
	 * Checks whether the package, a part of it or its parent directory is mounted, as Docker does with working copies.
	 */
	private static function isMounted(string $packageDir): bool
	{
		foreach (@file('/proc/self/mountinfo') ?: [] as $line) { // @ exists only on Linux
			$mount = stripcslashes(explode(' ', $line)[4]); // spaces are escaped
			if ($mount === dirname($packageDir) || str_starts_with("$mount/", "$packageDir/")) {
				return true;
			}
		}

		return false;
	}


	/**
	 * Matches a path relative to the package or a directory above it, or with $ancestor whether a mask leads below the path.
	 * @param  list<string>  $masks
	 */
	private static function matchPath(string $path, array $masks, bool $ancestor = false): bool
	{
		$path = explode('/', $path);
		foreach ($masks as $mask) {
			$mask = explode('/', rtrim($mask, '/'));
			$depth = min(count($mask), count($path));
			if (
				$ancestor === (count($mask) > count($path))
				&& fnmatch(implode('/', array_slice($mask, 0, $depth)), implode('/', array_slice($path, 0, $depth)), FNM_PATHNAME)
			) {
				return true;
			}
		}

		return false;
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
					$sources = [...$sources, ...(array) $paths];
				}
			} elseif ($type === 'classmap' || $type === 'files') {
				$sources = [...$sources, ...(array) $items];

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
	private function getExcludes(stdClass $data): array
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
		$content = file_get_contents($file);
		if ($content === false) {
			throw new \RuntimeException("Cannot read file $file");
		}
		$data = json_decode($content);
		if (!$data instanceof stdClass) {
			$this->io->writeError("Composer cleaner: Invalid $file.");
			return null;
		}
		return $data;
	}
}
