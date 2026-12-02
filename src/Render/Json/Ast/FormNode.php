<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : FormNode.php
 * Description : Immutable AST node representing a FlexForm or structural HTML element.
 */

namespace FlexForm\Render\Json\Ast;

class FormNode {

	/**
	 * @var string
	 */
	public readonly string $tag;

	/**
	 * @var array<string, string>
	 */
	public readonly array $attributes;

	/**
	 * @var string|null
	 */
	public readonly ?string $text;

	/**
	 * @var FormNode[]
	 */
	public readonly array $children;

	/**
	 * Whether $this->tag is a self-closing void element when it has no text or children.
	 *
	 * @var bool
	 */
	public readonly bool $void;

	/**
	 * @param string $tag Tag name (e.g. 'input', 'select', '_token', '_instance', 'fieldset', 'div')
	 * @param array<string, string> $attributes Tag attributes (string values only)
	 * @param string|null $text Optional inner text content
	 * @param FormNode[] $children Optional child nodes
	 * @param bool $void Whether to emit a self-closing tag when empty
	 */
	public function __construct(
		string $tag,
		array $attributes = [],
		?string $text = null,
		array $children = [],
		bool $void = false
	) {
		$this->tag = $tag;
		$this->attributes = $attributes;
		$this->text = $text;
		$this->children = $children;
		$this->void = $void;
	}

	/**
	 * @param array<string, string> $attributes
	 *
	 * @return self
	 */
	public static function input( array $attributes ): self {
		return new self( 'input', $attributes, null, [], true );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param string $value
	 *
	 * @return self
	 */
	public static function textarea( array $attributes, string $value = '' ): self {
		return new self( 'textarea', $attributes, $value, [], false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param FormNode[] $options
	 *
	 * @return self
	 */
	public static function select( array $attributes, array $options = [] ): self {
		return new self( 'select', $attributes, null, $options, false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param FormNode[] $options
	 *
	 * @return self
	 */
	public static function token( array $attributes, array $options = [] ): self {
		return new self( '_token', $attributes, null, $options, false );
	}

	/**
	 * @param string $value
	 * @param string $label
	 * @param array<string, string> $attributes
	 *
	 * @return self
	 */
	public static function option( string $value, string $label, array $attributes = [] ): self {
		$attributes['value'] = $value;
		return new self( 'option', $attributes, $label, [], false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param string $text
	 *
	 * @return self
	 */
	public static function label( array $attributes, string $text ): self {
		return new self( 'label', $attributes, $text, [], false );
	}

	/**
	 * @param string $text
	 * @param array<string, string> $attributes
	 *
	 * @return self
	 */
	public static function legend( string $text, array $attributes = [] ): self {
		return new self( 'legend', $attributes, $text, [], false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param FormNode[] $children
	 *
	 * @return self
	 */
	public static function fieldset( array $attributes, array $children ): self {
		return new self( 'fieldset', $attributes, null, $children, false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param FormNode[] $children
	 *
	 * @return self
	 */
	public static function instance( array $attributes, array $children ): self {
		return new self( '_instance', $attributes, null, $children, false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param string $text
	 *
	 * @return self
	 */
	public static function button( array $attributes, string $text ): self {
		return new self( 'button', $attributes, $text, [], false );
	}

	/**
	 * @param string $text
	 * @param array<string, string> $attributes
	 *
	 * @return self
	 */
	public static function helpText( string $text, array $attributes = [] ): self {
		if ( !isset( $attributes['class'] ) ) {
			$attributes['class'] = 'ff-json-description';
		}
		return new self( 'small', $attributes, $text, [], false );
	}

	/**
	 * @param array<string, string> $attributes
	 * @param FormNode[] $children
	 *
	 * @return self
	 */
	public static function wrapper( array $attributes, array $children ): self {
		return new self( 'div', $attributes, null, $children, false );
	}

	/**
	 * @return self
	 */
	public static function lineBreak(): self {
		return new self( 'br', [], null, [], true );
	}
}
