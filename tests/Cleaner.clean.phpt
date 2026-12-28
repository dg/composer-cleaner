<?php declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Tester\Assert;


function clean(array $ignore, array $exclude = [], string $name = 'a/b', array $files = []): array
{
	$vendorDir = __DIR__ . '/output/vendor';
	@mkdir($vendorDir, 0o777, true); // @ directory may already exist
	Tester\Helpers::purge($vendorDir);
	$files += [
		'composer.json' => json_encode(['autoload' => ['psr-4' => ['A\\' => 'src/'], 'exclude-from-classmap' => $exclude]]),
		'LICENSE' => '',
		'readme.md' => '',
		'src/A.php' => '',
		'data/keep.crt' => '',
		'data/other.css' => '',
		'data/sub/x.css' => '',
		'tests/fixtures/a.css' => '',
		'wsdl1/a.wsdl' => '',
	];
	foreach ($files as $file => $content) {
		@mkdir(dirname("$vendorDir/$name/$file"), 0o777, true); // @ directory may already exist
		file_put_contents("$vendorDir/$name/$file", $content);
	}

	$io = new IOMock;
	$fileSystem = new FilesystemMock;
	$cleaner = new DG\ComposerCleaner\Cleaner($io, $fileSystem);
	$cleaner->clean($vendorDir, [$name => $ignore]);

	$removed = [];
	foreach ($fileSystem->getLog() as [$method, $args]) {
		if ($method === 'remove') {
			$removed[] = strtr(substr($args[0], strlen("$vendorDir/$name/")), '\\', '/');
		}
	}
	$log = $io->getLog();
	Assert::same('Composer cleaner: Removed ' . count($removed) . ' files or directories.', end($log)[1][0]);
	sort($removed);
	return $removed;
}


Assert::same(['data', 'readme.md', 'tests', 'wsdl1'], clean([]));
Assert::same(['data', 'readme.md', 'tests'], clean(['wsdl*']));
Assert::same(['readme.md', 'tests', 'wsdl1'], clean(['data']));
Assert::same(['readme.md', 'tests', 'wsdl1'], clean(['data/']));
Assert::same(['data/other.css', 'data/sub', 'readme.md', 'tests', 'wsdl1'], clean(['data/keep.crt']));
Assert::same(['data/keep.crt', 'data/sub', 'readme.md', 'tests/fixtures', 'wsdl1/a.wsdl'], clean(['*/*.css']));
Assert::same(['data/keep.crt', 'data/other.css', 'readme.md', 'tests', 'wsdl1'], clean(['data/sub/x.css']));
Assert::same(['data', 'readme.md', 'tests', 'wsdl1'], clean(['*.css']));

// paths excluded from classmap
Assert::same(['data', 'readme.md', 'src/A.php', 'tests', 'wsdl1'], clean([], ['/src/A.php', '/tests/']));
Assert::same(['data', 'readme.md', 'tests', 'wsdl1'], clean(['src'], ['/src/A.php']));
Assert::same(['data', 'readme.md', 'tests', 'wsdl1'], clean([], ['/missing/', '/src/missing/']));
Assert::same(['data', 'readme.md', 'wsdl1'], clean(['tests/'], ['/tests/']));
Assert::same(['data/other.css', 'data/sub', 'readme.md', 'tests', 'wsdl1'], clean(['data/keep.crt'], ['/data/']));

// built-in ignore list
Assert::same(['readme.md', 'tests', 'wsdl1'], clean([], name: 'stripe/stripe-php'));
Assert::same(['readme.md', 'tests'], clean(['wsdl*'], name: 'stripe/stripe-php'));

// package with Git repository
Assert::same([], clean([], files: ['.git/HEAD' => '']));
Assert::same([], clean([], files: ['.git' => 'gitdir: ../../repo/.git/worktrees/b']));
