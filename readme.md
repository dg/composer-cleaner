Victor The Cleaner for Composer
===============================

[![Downloads this Month](https://img.shields.io/packagist/dm/dg/composer-cleaner.svg)](https://packagist.org/packages/dg/composer-cleaner)
[![Tests](https://github.com/dg/composer-cleaner/workflows/Tests/badge.svg?branch=master)](https://github.com/dg/composer-cleaner/actions)

This tool removes unnecessary files and directories from Composer `vendor` directory.

The Cleaner leaves only directories containing the source files needed to use the libraries.
These are located according to the [autoload section](https://getcomposer.org/doc/04-schema.md#autoload) of `composer.json` in each installed library.
Conversely for example, tests are files that are not needed for use, so they are removed.

Packages someone may be working on are never touched: those linked or mounted into `vendor` (by a symlink, a junction or Docker) and those containing a `.git` repository.

Installation
------------

```
composer require dg/composer-cleaner
```

Then simply run `composer update` or `composer require ...` and the Cleaner automatically removes unnecessary files when new libraries are installed.


Supported Versions
------------------

Version **2.3** is supported. Versions 2.2 and older have reached their end of support and receive no further fixes.


Configuration
-------------

Some libraries also require other files/directories, which the Cleaner judged to be unnecessary.
In this case, you can list them (specify paths to be ignored), in the configuration and the tool will keep them.
Or you can specify that some libraries should not be cleaned at all.
The Cleaner already knows a few such libraries (e.g. `composer/ca-bundle` and `stripe/stripe-php`) and keeps their files by itself.

Simply add an `extra > cleaner-ignore` section to `composer.json` file:

```js
{
	"extra": {
		"cleaner-ignore": {
			"slevomat/eet-client": [  // name of package
				"wsdl*",              // list of files or subdirectories, you can use wildcards `*` and `?`
				"data/keep.crt"       // a path with a slash keeps an item inside a subdirectory
			],

			"mpdf/mpdf": true         // ignores whole package
		}
	}
}
```

Support Project
---------------

Do you like Victor The Cleaner? Are you looking forward to the new features?

[![Donate](https://files.nette.org/icons/donation-1.svg?)](https://nette.org/make-donation?to=composer-cleaner)
