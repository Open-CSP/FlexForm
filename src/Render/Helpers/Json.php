<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : Json.php
 * Description : Entry point for rendering FlexForm forms from a JSON Schema attached to <form>.
 */

namespace FlexForm\Render\Helpers;

use FlexForm\FlexFormException;
use FlexForm\Render\Json\JsonSchemaException;
use FlexForm\Render\Json\MarkupCompiler;
use FlexForm\Render\Json\NodeRenderer;
use FlexForm\Render\Json\SchemaLoader;
use FlexForm\Render\Json\SchemaParser;
use FlexForm\Render\TagHooks;
use FlexForm\Render\ThemeStore;
use Parser;
use PPFrame;

class Json {

	/**
	 * @var SchemaLoader
	 */
	private SchemaLoader $loader;

	/**
	 * @var SchemaParser
	 */
	private SchemaParser $schemaParser;

	/**
	 * @var MarkupCompiler
	 */
	private MarkupCompiler $compiler;

	/**
	 * @param SchemaLoader|null $loader
	 * @param SchemaParser|null $schemaParser
	 * @param MarkupCompiler|null $compiler
	 */
	public function __construct(
		?SchemaLoader $loader = null,
		?SchemaParser $schemaParser = null,
		?MarkupCompiler $compiler = null
	) {
		$this->loader = $loader ?? new SchemaLoader();
		$this->schemaParser = $schemaParser ?? new SchemaParser();
		$this->compiler = $compiler ?? new MarkupCompiler();
	}

	/**
	 * Load a JSON schema, parse it into FormNode AST, and render it bottom-up via FlexForm renderers.
	 *
	 * @param string $json Raw JSON string, wiki page title, or HTTP(S) URL
	 * @param array $args Attributes from the enclosing <form> tag (json-type, json-slot, ...)
	 * @param Parser $parser MediaWiki parser
	 * @param PPFrame $frame MediaWiki parser frame
	 * @param ThemeStore $themeStore FlexForm theme store
	 * @param TagHooks|null $tagHooks Optional existing TagHooks instance to reuse
	 *
	 * @return string Rendered HTML (or an escaped error container on failure)
	 */
	public function handleJSON(
		string $json,
		array $args,
		Parser $parser,
		PPFrame $frame,
		ThemeStore $themeStore,
		?TagHooks $tagHooks = null
	): string {
		$jsonSource = $parser->replaceVariables( $json, $frame );
		$jsonType = isset( $args['json-type'] )
			? $parser->replaceVariables( (string)$args['json-type'], $frame )
			: null;
		$jsonSlot = isset( $args['json-slot'] )
			? $parser->replaceVariables( (string)$args['json-slot'], $frame )
			: 'main';

		try {
			$schema = $this->loader->load( $jsonSource, $jsonType, $jsonSlot, $parser );
			$nodes = $this->schemaParser->parse( $schema );
			if ( $nodes === [] ) {
				return '';
			}
			$renderer = new NodeRenderer(
				$tagHooks ?? new TagHooks( $themeStore ),
				$themeStore,
				$this->compiler
			);
			return $renderer->render( $nodes, $parser, $frame );
		} catch ( JsonSchemaException $e ) {
			return $this->renderError( $e->getLocalizedMessage() );
		} catch ( FlexFormException $e ) {
			return $this->renderError( $e->getMessage() );
		}
	}

	/**
	 * Render a safely escaped error message block.
	 *
	 * @param string $message
	 *
	 * @return string
	 */
	private function renderError( string $message ): string {
		return '<div class="flexform-json-error">'
			. htmlspecialchars( $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. '</div>';
	}
}
