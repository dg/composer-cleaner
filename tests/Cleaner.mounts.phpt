<?php declare(strict_types=1);

/**
 * TEST: packages mounted into vendor are skipped
 */

require __DIR__ . '/bootstrap.php';

use Composer\Util\Filesystem;
use Tester\Assert;

exec('unshare --map-root-user --mount true 2>&1', $output, $code);
if ($code !== 0) {
	Tester\Environment::skip('Requires unshare and user namespaces.');
}


function getFiles(string $dir): array
{
	$res = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $path) {
		$res[] = substr((string) $path, strlen("$dir/"));
	}
	sort($res);
	return $res;
}


$dir = __DIR__ . '/output/mounted packages';
$files = ['composer.json', 'readme.md', 'src/A.php', 'src/Tests/T.php'];

foreach (['acme/lib', 'acme/lib/src', 'acme'] as $mounted) {
	$fileSystem = new Filesystem;
	$fileSystem->removeDirectory($dir);
	foreach (['repo/acme/lib', 'vendor/acme/lib', 'vendor/other/lib'] as $package) {
		$fileSystem->ensureDirectoryExists("$dir/$package/src/Tests");
		foreach ($files as $file) {
			file_put_contents("$dir/$package/$file", '');
		}
		file_put_contents(
			"$dir/$package/composer.json",
			'{"autoload": {"psr-4": {"A\\\\": "src/"}, "exclude-from-classmap": ["/src/Tests/"]}}',
		);
	}

	// the mount exists only for the started processes
	$args = ["$dir/repo/$mounted", "$dir/vendor/$mounted", PHP_BINARY, __DIR__ . '/fixtures/clean.php', "$dir/vendor"];
	exec(
		'unshare --map-root-user --mount sh -c ' . escapeshellarg('mount --bind "$1" "$2" && "$3" "$4" "$5"')
		. ' sh ' . implode(' ', array_map(escapeshellarg(...), $args)) . ' 2>&1',
		$output,
		$code,
	);
	Assert::same(0, $code, implode("\n", $output));

	Assert::same($files, getFiles("$dir/repo/acme/lib"), $mounted);
	Assert::same(['composer.json', 'src/A.php'], getFiles("$dir/vendor/other/lib"));
}
