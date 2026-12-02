<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : MarkupCompiler.php
 * Description : Compiles FormNode AST into escaped FlexForm tag markup for MediaWiki parser execution.
 */

namespace FlexForm\Render\Json;

use FlexForm\Render\Json\Ast\FormNode;

class MarkupCompiler {

	/**
	 * Explicit allowlist of tags that may be emitted by the JSON form compiler.
	 */
	private const ALLOWED_TAGS = [
		'input',
		'textarea',
		'select',
		'option',
		'optgroup',
		'_token',
		'_instance',
		'fieldset',
		'legend',
		'label',
		'button',
		'_edit',
		'_create',
		'_createuser',
		'_email',
		'div',
		'p',
		'span',
		'small',
		'section',
		'article',
		'li',
		'dd',
		'dt',
		'blockquote',
		'br',
	];

	/**
	 * FlexForm tags whose Plain*Renderer already applies htmlspecialchars() to their inner text,
	 * so we must avoid double-escaping entities while still preventing tag-breakout sequences.
	 */
	private const PRE_ESCAPED_BODY_TAGS = [
		'option',
		'legend',
	];

	/**
	 * Compile a list of FormNodes into FlexForm tag markup.
	 *
	 * @param FormNode[] $nodes
	 *
	 * @return string
	 */
	public function compile( array $nodes ): string {
		$parts = [];
		foreach ( $nodes as $node ) {
			$compiled = $this->compileNode( $node );
			if ( $compiled !== '' ) {
				$parts[] = $compiled;
			}
		}

		return implode( "\n", $parts );
	}

	/**
	 * Compile a single FormNode recursively.
	 *
	 * @param FormNode $node
	 *
	 * @return string
	 */
	private function compileNode( FormNode $node ): string {
		$tag = strtolower( $node->tag );
		if ( !in_array( $tag, self::ALLOWED_TAGS, true ) ) {
			return '';
		}

		$attrString = $this->compileAttributes( $node->attributes );

		if ( $node->void && $node->text === null && $node->children === [] ) {
			if ( $tag === 'br' ) {
				return '<br />';
			}
			return '<' . $tag . $attrString . ' />';
		}

		$innerParts = [];
		if ( $node->text !== null && $node->text !== '' ) {
			$innerParts[] = $this->encodeBodyText( $tag, $node->text );
		}
		foreach ( $node->children as $child ) {
			$compiledChild = $this->compileNode( $child );
			if ( $compiledChild !== '' ) {
				$innerParts[] = $compiledChild;
			}
		}

		$inner = implode( "\n", $innerParts );
		return '<' . $tag . $attrString . '>' . $inner . '</' . $tag . '>';
	}

	/**
	 * Compile a map of tag attributes into an escaped attribute string.
	 *
	 * @param array<string, string> $attributes
	 *
	 * @return string
	 */
	private function compileAttributes( array $attributes ): string {
		if ( $attributes === [] ) {
			return '';
		}

		$out = '';
		foreach ( $attributes as $name => $value ) {
			$cleanName = $this->sanitizeAttributeName( (string)$name );
			if ( $cleanName === '' ) {
				continue;
			}
			$escapedValue = htmlspecialchars( (string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$out .= ' ' . $cleanName . '="' . $escapedValue . '"';
		}

		return $out;
	}

	/**
	 * Allow only valid HTML/XML attribute names (letters, digits, hyphens, underscores).
	 *
	 * @param string $name
	 *
	 * @return string
	 */
	private function sanitizeAttributeName( string $name ): string {
		$name = trim( $name );
		if ( preg_match( '/^[a-zA-Z_][a-zA-Z0-9_:-]*$/', $name ) !== 1 ) {
			return '';
		}
		return $name;
	}

	/**
	 * Safely encode text inside a tag body.
	 *
	 * @param string $tag
	 * @param string $text
	 *
	 * @return string
	 */
	private function encodeBodyText( string $tag, string $text ): string {
		if ( in_array( $tag, self::PRE_ESCAPED_BODY_TAGS, true ) ) {
			// Neutralize HTML/extension tags (e.g. </option>, <script>) without double-escaping & or "< 10"
			return (string)preg_replace( '/<(?=[a-zA-Z\/!?])/', '&lt;', $text );
		}

		return htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
