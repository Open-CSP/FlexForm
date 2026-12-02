<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : NodeRenderer.php
 * Description : Recursively renders FormNode AST directly via FlexForm TagHooks and Theme renderers.
 */

namespace FlexForm\Render\Json;

use FlexForm\Core\Core;
use FlexForm\FlexFormException;
use FlexForm\Render\Json\Ast\FormNode;
use FlexForm\Render\TagHooks;
use FlexForm\Render\ThemeStore;
use Parser;
use PPFrame;

class NodeRenderer {

	/**
	 * Safe HTML container / text / void tags rendered directly without wikitext parsing.
	 */
	private const HTML_TAGS = [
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
	 * @var TagHooks
	 */
	private TagHooks $tagHooks;

	/**
	 * @var ThemeStore
	 */
	private ThemeStore $themeStore;

	/**
	 * @var MarkupCompiler
	 */
	private MarkupCompiler $markupCompiler;

	/**
	 * @param TagHooks $tagHooks
	 * @param ThemeStore $themeStore
	 * @param MarkupCompiler|null $markupCompiler
	 */
	public function __construct(
		TagHooks $tagHooks,
		ThemeStore $themeStore,
		?MarkupCompiler $markupCompiler = null
	) {
		$this->tagHooks = $tagHooks;
		$this->themeStore = $themeStore;
		$this->markupCompiler = $markupCompiler ?? new MarkupCompiler();
	}

	/**
	 * Render a list of FormNodes into final HTML.
	 *
	 * @param FormNode[] $nodes
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	public function render( array $nodes, Parser $parser, PPFrame $frame ): string {
		$parts = [];
		foreach ( $nodes as $node ) {
			$rendered = $this->renderNode( $node, $parser, $frame );
			if ( $rendered !== '' ) {
				$parts[] = $rendered;
			}
		}

		return implode( "\n", $parts );
	}

	/**
	 * Render a single FormNode bottom-up so nested fieldsets, instances, and wrappers
	 * never collide with MediaWiki's non-recursive extension tag parser.
	 *
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderNode( FormNode $node, Parser $parser, PPFrame $frame ): string {
		$tag = strtolower( $node->tag );

		return match ( $tag ) {
			'fieldset' => $this->renderFieldset( $node, $parser, $frame ),
			'legend' => $this->renderLegend( $node, $parser, $frame ),
			'_instance' => $this->renderInstance( $node, $parser, $frame ),
			'label' => $this->renderLabel( $node, $parser, $frame ),
			'input' => $this->extractHookOutput(
				$this->tagHooks->renderField( '', $node->attributes, $parser, $frame )
			),
			'textarea' => $this->extractHookOutput(
				$this->tagHooks->renderTextarea( $node->text ?? '', $node->attributes, $parser, $frame )
			),
			'button' => $this->extractHookOutput(
				$this->tagHooks->renderButton(
					$this->escapeHtml( $node->text ?? '' ),
					$node->attributes,
					$parser,
					$frame
				)
			),
			'select' => $this->extractHookOutput(
				$this->tagHooks->renderSelect(
					$this->markupCompiler->compile( $node->children ),
					$node->attributes,
					$parser,
					$frame
				)
			),
			'_token' => $this->extractHookOutput(
				$this->tagHooks->renderToken(
					$this->markupCompiler->compile( $node->children ),
					$node->attributes,
					$parser,
					$frame
				)
			),
			'_edit' => $this->extractHookOutput(
				$this->tagHooks->renderEdit( $node->text ?? '', $node->attributes, $parser, $frame )
			),
			'_create' => $this->extractHookOutput(
				$this->tagHooks->renderCreate( $node->text ?? '', $node->attributes, $parser, $frame )
			),
			'_createuser' => $this->extractHookOutput(
				$this->tagHooks->renderCreateUser( $node->text ?? '', $node->attributes, $parser, $frame )
			),
			'_email' => $this->extractHookOutput(
				$this->tagHooks->renderEmail( $node->text ?? '', $node->attributes, $parser, $frame )
			),
			default => $this->renderHtmlTag( $tag, $node, $parser, $frame )
		};
	}

	/**
	 * Render a <fieldset> by rendering its child nodes first, supporting arbitrary nesting depth.
	 *
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderFieldset( FormNode $node, Parser $parser, PPFrame $frame ): string {
		$innerHtml = $this->render( $node->children, $parser, $frame );
		$attrs = $this->expandVariableAttributes( $node->attributes, $parser, $frame );

		return $this->themeStore->getFormTheme()->getFieldsetRenderer()->render_fieldset(
			$innerHtml,
			$attrs
		);
	}

	/**
	 * Render a <legend> directly through the LegendRenderer.
	 *
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderLegend( FormNode $node, Parser $parser, PPFrame $frame ): string {
		$attrs = $this->expandVariableAttributes( $node->attributes, $parser, $frame );
		$class = $attrs['class'] ?? '';
		$align = $attrs['align'] ?? '';

		return $this->themeStore->getFormTheme()->getLegendRenderer()->render_legend(
			$node->text ?? '',
			$class,
			$align
		);
	}

	/**
	 * Render a <label> with escaped text via TagHooks::renderLabel().
	 *
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderLabel( FormNode $node, Parser $parser, PPFrame $frame ): string {
		$attrs = $node->attributes;
		$attrs['noparse'] = 'noparse';

		return $this->extractHookOutput(
			$this->tagHooks->renderLabel(
				$this->escapeHtml( $node->text ?? '' ),
				$attrs,
				$parser,
				$frame
			)
		);
	}

	/**
	 * Render a FlexForm <_instance> by rendering its inner AST nodes while wsinstance-initiated
	 * is active, then delegating directly to the InstanceRenderer.
	 *
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderInstance( FormNode $node, Parser $parser, PPFrame $frame ): string {
		global $IP;

		Core::includeTagsCSS( Core::getRealUrl() . '/Modules/instances/instance-style.css' );

		$wasAlreadyInitiated = Core::isLoaded( 'wsinstance-initiated' );
		if ( !$wasAlreadyInitiated ) {
			Core::addAsLoaded( 'wsinstance-initiated' );
		}

		try {
			$innerHtml = trim( $this->render( $node->children, $parser, $frame ) );

			$ret = $this->themeStore->getFormTheme()->getInstanceRenderer()->render_instance(
				$parser,
				$frame,
				$innerHtml,
				$node->attributes
			);
		} finally {
			if ( !$wasAlreadyInitiated ) {
				Core::removeAsLoaded( 'wsinstance-initiated' );
			}
		}

		if (
			!Core::isLoaded( 'multipleinstance' )
			&& file_exists( $IP . '/extensions/FlexForm/Modules/instances/wsInstance.js' )
		) {
			Core::includeTagsScript( Core::getRealUrl() . '/Modules/instances/wsInstance.js' );
			Core::addAsLoaded( 'multipleinstance' );
		}

		return $ret;
	}

	/**
	 * Render a safe structural HTML element (wrapper, description, line break) directly.
	 *
	 * @param string $tag
	 * @param FormNode $node
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return string
	 * @throws FlexFormException
	 */
	private function renderHtmlTag( string $tag, FormNode $node, Parser $parser, PPFrame $frame ): string {
		if ( !in_array( $tag, self::HTML_TAGS, true ) ) {
			return '';
		}

		if ( $tag === 'br' ) {
			return '<br />';
		}

		$attrString = $this->compileSafeAttributes( $node->attributes );

		$innerParts = [];
		if ( $node->text !== null && $node->text !== '' ) {
			$innerParts[] = $this->escapeHtml( $node->text );
		}
		if ( $node->children !== [] ) {
			$renderedChildren = $this->render( $node->children, $parser, $frame );
			if ( $renderedChildren !== '' ) {
				$innerParts[] = $renderedChildren;
			}
		}

		return '<' . $tag . $attrString . '>' . implode( "\n", $innerParts ) . '</' . $tag . '>';
	}

	/**
	 * Expand template variables in attributes only when braces are present.
	 *
	 * @param array<string, string> $attributes
	 * @param Parser $parser
	 * @param PPFrame $frame
	 *
	 * @return array<string, string>
	 */
	private function expandVariableAttributes( array $attributes, Parser $parser, PPFrame $frame ): array {
		$expanded = [];
		foreach ( $attributes as $name => $value ) {
			if ( str_contains( $value, '{' ) && str_contains( $value, '}' ) ) {
				$expanded[$name] = $parser->replaceVariables( $value, $frame );
			} else {
				$expanded[$name] = $value;
			}
		}
		return $expanded;
	}

	/**
	 * Compile a sanitized HTML attribute string.
	 *
	 * @param array<string, string> $attributes
	 *
	 * @return string
	 */
	private function compileSafeAttributes( array $attributes ): string {
		$out = '';
		foreach ( $attributes as $name => $value ) {
			$cleanName = trim( (string)$name );
			if ( preg_match( '/^[a-zA-Z_][a-zA-Z0-9_:-]*$/', $cleanName ) !== 1 ) {
				continue;
			}
			$out .= ' ' . $cleanName . '="' . $this->escapeHtml( (string)$value ) . '"';
		}
		return $out;
	}

	/**
	 * Extract the rendered string from a TagHooks return value (array or string).
	 *
	 * @param mixed $result
	 *
	 * @return string
	 */
	private function extractHookOutput( mixed $result ): string {
		if ( is_array( $result ) ) {
			return isset( $result[0] ) ? (string)$result[0] : '';
		}
		return is_string( $result ) ? $result : '';
	}

	/**
	 * @param string $text
	 *
	 * @return string
	 */
	private function escapeHtml( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
