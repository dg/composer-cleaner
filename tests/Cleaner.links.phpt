<?php declare(strict_types=1);

/**
 * TEST: nothing behind a link is deleted
 */

require __DIR__ . '/../vendor/autoload.php'; // uses real Composer instead of mocks

use Composer\Util\Filesystem;
use Tester\Assert;

Tester\Environment::setup();
error_reporting(E_ALL & ~E_DEPRECATED); // Composer for old PHP is deprecated on the new one

if (DIRECTORY_SEPARATOR === '\\') {
	Tester\Environment::skip('Requires symlinks.');
}


const Repo = ['repo/lib/composer.json', 'repo/lib/readme.md', 'repo/lib/src/L.php', 'repo/lib/src/Tests/T.php'];


/** Composer may follow links to directories, so it must never get any */
class FilesystemWithoutLinks extends Filesystem
{
	public function remove($file)
	{
		Assert::false(is_link($file));
		if (is_dir($file)) {
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($file, FilesystemIterator::SKIP_DOTS)) as $item) {
				Assert::false($item->isLink() && $item->isDir());
			}
		}
		return parent::remove($file);
	}
}


/**
 * Cleans vendor next to the repository and returns all files and links left in both.
 * @param  array<string, string>  $links  link => target
 * @param  list<string>  $files
 */
function clean(array $links, array $files = []): array
{
	$dir = __DIR__ . '/output/links';
	$fileSystem = new Filesystem;
	$fileSystem->removeDirectory($dir); // does not follow links
	clearstatcache(true); // remembers links of the previous call
	foreach (array_merge(Repo, $files) as $file) {
		$fileSystem->ensureDirectoryExists(dirname("$dir/$file"));
		file_put_contents(
			"$dir/$file",
			basename($file) === 'composer.json'
				? '{"autoload": {"psr-4": {"A\\\\": "src/"}, "exclude-from-classmap": ["/src/Tests/", "/src/L.php"]}}'
				: ''
		);
	}
	foreach ($links as $link => $target) {
		$fileSystem->ensureDirectoryExists("$dir/$link");
		realpath("$dir/$link"); // stays in cache, as when Composer replaces a directory with a link
		$fileSystem->removeDirectory("$dir/$link");
		symlink("$dir/$target", "$dir/$link");
	}

	$cleaner = new DG\ComposerCleaner\Cleaner(new Composer\IO\NullIO, new FilesystemWithoutLinks);
	$cleaner->clean("$dir/vendor");

	$left = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $path) {
		$left[] = substr((string) $path, strlen("$dir/"));
	}
	sort($left);
	$fileSystem->removeDirectory($dir); // no links may stay on the disk
	return $left;
}


// linked package
Assert::same(array_merge(Repo, ['vendor/a/lib']), clean(['vendor/a/lib' => 'repo/lib']));

// linked directory with packages
Assert::same(array_merge(Repo, ['vendor/a']), clean(['vendor/a' => 'repo']));

// link inside a package
$package = ['vendor/a/b/composer.json', 'vendor/a/b/src/A.php'];
Assert::same(array_merge(Repo, $package), clean(['vendor/a/b/lib' => 'repo/lib'], $package));
Assert::same(array_merge(Repo, $package), clean(['vendor/a/b/docs/lib' => 'repo/lib'], array_merge($package, ['vendor/a/b/docs/x'])));
Assert::same(array_merge(Repo, $package, ['vendor/a/b/src/lib']), clean(['vendor/a/b/src/lib' => 'repo/lib'], $package));

// dangling link inside a package
Assert::same(array_merge(Repo, $package), clean(['vendor/a/b/CLAUDE.md' => 'missing'], $package));

// path excluded from classmap leads through a link
Assert::same(
	array_merge(Repo, ['vendor/a/b/composer.json', 'vendor/a/b/src']),
	clean(['vendor/a/b/src' => 'repo/lib/src'], ['vendor/a/b/composer.json'])
);
