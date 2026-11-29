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

namespace Blate\Features;

use Blate\Blate;
use Blate\Exceptions\BlateParserException;
use Blate\Expressions\Expression;
use Blate\Helpers\Helpers;
use Blate\Interfaces\BlockInterface;
use Blate\Interfaces\TokenInterface;
use Blate\Message;
use Blate\Token;
use Override;
use PHPUtils\FS\PathUtils;
use PHPUtils\Str;

/**
 * Class BlockExtends.
 *
 * Implements the {@extends 'path' context}{@slot name}...{/slot}{/extends} block.
 *
 * At compile time this block:
 *   1. Resolves the path of the parent template relative to the current source.
 *   2. Emits PHP code to load, parse, and instantiate the parent template.
 *   3. Creates an extends context from the given expression.
 *   4. Allows only {@slot} children; any other block or non-whitespace content throws.
 *   5. On close, emits a call to the parent template's build() method.
 *
 * The parent class cannot be the same file as the current template.
 */
class BlockExtends extends Block
{
	public const string NAME = 'extends';

	#[Override]
	public function getName(): string
	{
		return self::NAME;
	}

	#[Override]
	public function onChildBlockFound(BlockInterface $block): void
	{
		if (BlockSlot::NAME !== $block->getName()) {
			throw BlateParserException::withToken(Message::ONLY_SLOT_DEFINITION_IN_EXTENDS, $block->getToken());
		}
	}

	#[Override]
	public function onChildContentFound(TokenInterface $token): void
	{
		if (!\preg_match('~^\s+$~', $token->getValue())) {
			throw BlateParserException::withToken(Message::UNEXPECTED, $token);
		}
	}

	#[Override]
	public function onChildExpressionFound(TokenInterface $token, bool $escape): void
	{
		throw BlateParserException::withToken(Message::UNEXPECTED, $token);
	}

	/**
	 * @throws BlateParserException
	 */
	#[Override]
	public function onOpen(): void
	{
		// The token this block was built with, which is the one the lexer stands on: read from the
		// lexer a second time it came back as possibly absent, and there is no moment in `onOpen()`
		// when the tag that opened the block is not there.
		$this->parser->extends()
			->start($this->token);

		$path_token = $this->lexer->nextIs(Token::T_STRING, null, true);

		$blate = $this->parser->getBlate();

		$path     = Helpers::unquote($path_token->getValue());
		$abs_path = PathUtils::resolve($blate->getSrcDir(), $path);

		// Still refused here, where an import of itself is not: an extends holds only slots and is
		// the whole template, so it cannot be put under a condition on the data the way the import
		// inside a tree partial is. A template that is its own parent therefore never ends, for any
		// data, and that is knowable now rather than at render.
		// One spelling of each path: {@see Blate::pathKey()}. A template compiled from a string has
		// no path of its own, so there is no file it could name that would be itself; the language
		// server compiles every buffer it checks that way.
		$src_path = $blate->getSrcPath();

		if (null !== $src_path && Blate::pathKey($abs_path) === Blate::pathKey($src_path)) {
			throw BlateParserException::withToken(Message::EXTENDED_PATH_IS_SELF, $path_token);
		}

		$this->lexer->nextIs(Token::T_WHITESPACE);

		$context               = new Expression()->get($this->lexer);
		$extended_blate_var    = $this->parser->createVar();
		$extended_instance_var = $this->parser->createVar();
		$extended_context_var  = $this->parser->createVar();

		$this->token->setAttribute(Token::ATTR_EXTENDED_BLATE_VAR, $extended_instance_var);
		$this->token->setAttribute(Token::ATTR_EXTENDED_INSTANCE_VAR, $extended_instance_var);
		$this->token->setAttribute(Token::ATTR_EXTENDED_CONTEXT_VAR, $extended_context_var);

		$this->parser->writeCode(Str::interpolate(
			"\n{blate_var} = Blate::fromPath({abs_path})->parse();\n"
				. '{instance_var} = {blate_var}->getParsedInstance();' . "\n"
				. '{context_var} = $this->createExtendsContext({blate_var}, {context});' . "\n",
			[
				'blate_var'    => $extended_blate_var,
				'abs_path'     => $this->parser->pathCode($blate->getSrcDir(), $path),
				'instance_var' => $extended_instance_var,
				'context_var'  => $extended_context_var,
				'context'      => $context,
			]
		));
	}

	#[Override]
	public function onClose(): void
	{
		$this->parser->writeCode(Str::interpolate(
			"\n{instance_var}->run({context_var});",
			[
				'instance_var' => $this->token->getAttribute(Token::ATTR_EXTENDED_INSTANCE_VAR),
				'context_var'  => $this->token->getAttribute(Token::ATTR_EXTENDED_CONTEXT_VAR),
			]
		));
	}

	#[Override]
	public function requireClose(): bool
	{
		return true;
	}
}
