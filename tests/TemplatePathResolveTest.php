<?php

/**
 * Copyright (c) 2021-present, Emile Silas Sare
 *
 * This file is part of Blate package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Blate\Tests;

use Blate\Blate;
use Blate\Exceptions\BlateException;
use Blate\Parser;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use PHPUtils\FS\PathUtils;

/**
 * A file a template names through a caller's resolver (`oz://...`) is the one that resolver answers
 * when the template runs, not the one it answered when the template was compiled.
 *
 * A compiled template is kept for as long as its own source is unchanged, while what a resolver
 * answers can change under it: a project adding a file that overrides one of a framework's, or
 * another set of sources for another request. The test moves the resolver between two renders of
 * the same compiled template.
 *
 * @internal
 */
#[CoversClass(Parser::class)]
final class TemplatePathResolveTest extends TestCase
{
	/** The protocol the test's resolver answers for. */
	private const string PROTOCOL = 'blatetest';

	/** The directory the resolver looks in, which the test changes between two renders. */
	private static string $looked_in = '';

	private string $dir;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . \uniqid('blate_resolve_', true);

		foreach (['first', 'second'] as $sub) {
			\mkdir($this->dir . \DIRECTORY_SEPARATOR . $sub, 0o775, true);
			\file_put_contents($this->dir . \DIRECTORY_SEPARATOR . $sub . \DIRECTORY_SEPARATOR . 'theme.css', $sub);
			\file_put_contents(
				$this->dir . \DIRECTORY_SEPARATOR . $sub . \DIRECTORY_SEPARATOR . 'part.blate',
				'part from ' . $sub
			);
		}

		Blate::setCacheDir($this->dir);
		PathUtils::registerResolver(
			self::PROTOCOL,
			static fn (string $path): string => self::$looked_in
				. \DIRECTORY_SEPARATOR
				. \substr($path, \strlen(self::PROTOCOL . '://'))
		);
	}

	#[Override]
	protected function tearDown(): void
	{
		Blate::setCacheDir(null);
		\exec('rm -rf ' . \escapeshellarg($this->dir));

		parent::tearDown();
	}

	/**
	 * @throws BlateException
	 */
	public function testARawImportReadsTheFileTheResolverAnswersWhenItRuns(): void
	{
		self::assertSame(['first', 'second'], $this->twice("{@import_raw '" . self::PROTOCOL . "://theme.css'}"));
	}

	/**
	 * @throws BlateException
	 */
	public function testAnImportDrawsTheTemplateTheResolverAnswersWhenItRuns(): void
	{
		self::assertSame(
			['part from first', 'part from second'],
			$this->twice("{@import '" . self::PROTOCOL . "://part.blate' \$\$}")
		);
	}

	/**
	 * A template written with `$source`, drawn with the resolver looking in `first`, then in
	 * `second`, from the one compiled class.
	 *
	 * @return list<string>
	 *
	 * @throws BlateException
	 */
	private function twice(string $source): array
	{
		$template = $this->dir . \DIRECTORY_SEPARATOR . 'page.blate';

		\file_put_contents($template, $source);

		$out = [];

		foreach (['first', 'second'] as $sub) {
			self::$looked_in = $this->dir . \DIRECTORY_SEPARATOR . $sub;
			$out[]           = \trim(Blate::fromPath($template)->parse()->runGet([]));
		}

		return $out;
	}
}
