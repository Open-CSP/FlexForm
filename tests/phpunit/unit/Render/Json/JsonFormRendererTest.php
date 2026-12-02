<?php

namespace FlexForm\Tests\Unit\Render\Json;

use FlexForm\Render\Json\JsonSchemaException;
use FlexForm\Render\Json\MarkupCompiler;
use FlexForm\Render\Json\SchemaLoader;
use FlexForm\Render\Json\SchemaParser;
use MediaWikiUnitTestCase;

/**
 * @covers \FlexForm\Render\Json\SchemaLoader
 * @covers \FlexForm\Render\Json\SchemaParser
 * @covers \FlexForm\Render\Json\MarkupCompiler
 * @covers \FlexForm\Render\Json\Ast\FormNode
 * @covers \FlexForm\Render\Json\JsonSchemaException
 */
class JsonFormRendererTest extends MediaWikiUnitTestCase {

	public function testLoaderRejectsMissingJsonType(): void {
		$loader = new SchemaLoader();
		$this->expectException( JsonSchemaException::class );
		$loader->load( '{}', null );
	}

	public function testLoaderRejectsUnknownJsonType(): void {
		$loader = new SchemaLoader();
		$this->expectException( JsonSchemaException::class );
		$loader->load( '{}', 'invalid-type' );
	}

	public function testLoaderRejectsInvalidJsonString(): void {
		$loader = new SchemaLoader();
		$this->expectException( JsonSchemaException::class );
		$loader->load( '{bad json', 'string' );
	}

	public function testLoaderRejectsNonObjectRoot(): void {
		$loader = new SchemaLoader();
		$this->expectException( JsonSchemaException::class );
		$loader->load( '["a", "b"]', 'string' );
	}

	public function testLoaderRejectsLocalFileAndNonHttpUrls(): void {
		$loader = new SchemaLoader();

		$this->assertFalse( SchemaLoader::isValidHttpUrl( '/etc/passwd' ) );
		$this->assertFalse( SchemaLoader::isValidHttpUrl( 'file:///etc/passwd' ) );
		$this->assertFalse( SchemaLoader::isValidHttpUrl( 'php://filter/resource=LocalSettings.php' ) );
		$this->assertTrue( SchemaLoader::isValidHttpUrl( 'https://example.org/schema.json' ) );
		$this->assertTrue( SchemaLoader::isValidHttpUrl( 'http://example.org/schema.json' ) );

		$this->expectException( JsonSchemaException::class );
		$loader->load( 'file:///etc/passwd', 'url' );
	}

	public function testLoaderLoadsFromTitleWithCustomSlot(): void {
		$captured = [];
		$loader = new SchemaLoader(
			static function ( string $title, string $slot ) use ( &$captured ): string {
				$captured = [ $title, $slot ];
				return '{"type":"object","properties":{"title":{"type":"string"}}}';
			}
		);

		$schema = $loader->load( 'MediaWiki:MySchema.json', 'title', 'json-schema' );
		$this->assertSame( [ 'MediaWiki:MySchema.json', 'json-schema' ], $captured );
		$this->assertSame( 'object', $schema['type'] );
	}

	public function testLoaderLoadsFromHttpsUrlViaFetcher(): void {
		$loader = new SchemaLoader(
			null,
			static function ( string $url ): string {
				return '{"type":"object","properties":{"ok":{"type":"boolean"}}}';
			}
		);

		$schema = $loader->load( 'https://example.org/form.json', 'url' );
		$this->assertSame( 'boolean', $schema['properties']['ok']['type'] );
	}

	public function testStandardJsonSchemaRendersBareUnopinionatedHtmlByDefault(): void {
		$schema = [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'type' => 'object',
			'required' => [ 'username', 'age' ],
			'properties' => [
				'username' => [
					'type' => 'string',
					'title' => 'Username',
					'description' => 'Schema metadata only - should not render unless opted in',
					'minLength' => 3,
					'maxLength' => 20,
					'pattern' => '^[a-z0-9_]+$',
					'default' => 'alice',
				],
				'email' => [
					'type' => 'string',
					'format' => 'email',
					'title' => 'Email',
				],
				'age' => [
					'type' => 'integer',
					'title' => 'Age',
					'minimum' => 18,
					'maximum' => 120,
				],
				'newsletter' => [
					'type' => 'boolean',
					'title' => 'Subscribe',
					'default' => true,
				],
				'role' => [
					'type' => 'string',
					'title' => 'Role',
					'default' => 'editor',
					'oneOf' => [
						[ 'const' => 'viewer', 'title' => 'Read Only' ],
						[ 'const' => 'editor', 'title' => 'Content Editor' ],
					],
				],
				'locked' => [
					'type' => 'string',
					'const' => 'fixed',
					'readOnly' => true,
				],
			],
		];

		$parser = new SchemaParser();
		$compiler = new MarkupCompiler();
		$markup = $compiler->compile( $parser->parse( $schema ) );

		// Bare HTML: no unsolicited classes, wrappers, or <small> descriptions
		$this->assertStringContainsString( '<label for="ff-json-username">Username</label>', $markup );
		$this->assertStringNotContainsString( 'ff-json-label', $markup );
		$this->assertStringNotContainsString( 'ff-json-description', $markup );
		$this->assertStringNotContainsString( '<small', $markup );
		$this->assertStringNotContainsString( 'Schema metadata only', $markup );
		$this->assertStringNotContainsString( '<div', $markup );

		$this->assertStringContainsString( 'name="username"', $markup );
		$this->assertStringContainsString( 'required="required"', $markup );
		$this->assertStringContainsString( 'minlength="3"', $markup );
		$this->assertStringContainsString( 'maxlength="20"', $markup );
		$this->assertStringContainsString( 'pattern="^[a-z0-9_]+$"', $markup );
		$this->assertStringContainsString( 'value="alice"', $markup );
		$this->assertStringContainsString( 'type="email"', $markup );
		$this->assertStringContainsString( 'type="number"', $markup );
		$this->assertStringContainsString( 'min="18"', $markup );
		$this->assertStringContainsString( 'max="120"', $markup );
		$this->assertStringContainsString( 'step="1"', $markup );
		$this->assertStringContainsString( 'type="checkbox"', $markup );
		$this->assertStringContainsString( 'default="false"', $markup );
		$this->assertStringContainsString( 'checked="checked"', $markup );
		// Boolean checkbox renders <input> before <label> (Bootstrap form-check friendly)
		$checkboxPos = strpos( $markup, 'name="newsletter"' );
		$checkboxLabelPos = strpos( $markup, '<label for="ff-json-newsletter">Subscribe</label>' );
		$this->assertTrue( $checkboxPos !== false && $checkboxLabelPos !== false && $checkboxPos < $checkboxLabelPos );
		$this->assertStringContainsString( '<option value="viewer">Read Only</option>', $markup );
		$this->assertStringContainsString(
			'<option selected="selected" value="editor">Content Editor</option>',
			$markup
		);
		$this->assertStringContainsString( 'readonly="readonly"', $markup );
	}

	public function testWrapperAndDescriptionTagsAndBootstrapDefaults(): void {
		$schema = [
			'type' => 'object',
			'x-flexform' => [
				'defaults' => [
					'wrapperTag' => 'div',
					'wrapperClass' => 'mb-3',
					'labelClass' => 'form-label',
					'inputClass' => 'form-control',
					'selectClass' => 'form-select',
					'radioClass' => 'form-check-input',
					'optionWrapperTag' => 'div',
					'optionWrapperClass' => 'form-check',
					'optionLabelClass' => 'form-check-label',
					'descriptionTag' => 'div',
					'descriptionClass' => 'form-text',
				],
			],
			'properties' => [
				'name' => [
					'type' => 'string',
					'title' => 'Full name',
					'description' => 'Enter your full name',
				],
				'bio' => [
					'type' => 'string',
					'title' => 'Bio',
					'description' => 'Short intro',
					'x-flexform' => [
						'wrapperTag' => 'p',
						'wrapperClass' => 'custom-wrapper',
						'descriptionTag' => 'small',
						'descriptionClass' => 'text-muted',
						'labelClass' => 'custom-label',
					],
				],
				'sectionWrapper' => [
					'type' => 'string',
					'title' => 'Section Field',
					'x-flexform' => [
						'wrapperTag' => 'section',
						'wrapperClass' => 'my-4',
					],
				],
				'unsafeWrapper' => [
					'type' => 'string',
					'title' => 'Unsafe Tag',
					'x-flexform' => [
						'wrapperTag' => 'script',
						'wrapperClass' => 'safe-fallback',
					],
				],
				'priority' => [
					'type' => 'string',
					'title' => 'Priority',
					'enum' => [ 'low', 'high' ],
					'x-flexform' => [
						'inputType' => 'radio',
					],
				],
				'plain' => [
					'type' => 'string',
					'title' => 'Unwrapped',
					'description' => 'Hidden description',
					'x-flexform' => [
						'wrapperTag' => false,
						'showDescription' => false,
					],
				],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );

		// Defaults applied to "name"
		$this->assertStringContainsString( '<div class="mb-3">', $markup );
		$this->assertStringContainsString( '<label class="form-label" for="ff-json-name">Full name</label>', $markup );
		$this->assertStringContainsString( 'class="form-control"', $markup );
		$this->assertStringContainsString( 'aria-describedby="ff-json-name-desc"', $markup );
		$this->assertStringContainsString(
			'<div class="form-text" id="ff-json-name-desc">Enter your full name</div>',
			$markup
		);

		// Per-field overrides on "bio"
		$this->assertStringContainsString( '<p class="custom-wrapper">', $markup );
		$this->assertStringContainsString( '<label class="custom-label" for="ff-json-bio">Bio</label>', $markup );
		$this->assertStringContainsString(
			'<small class="text-muted" id="ff-json-bio-desc">Short intro</small>',
			$markup
		);

		// <section> is allowed when rendered directly by NodeRenderer; unsafe tags fall back to <div>
		$this->assertStringContainsString( '<section class="my-4">', $markup );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringContainsString( '<div class="safe-fallback">', $markup );

		// Radio options wrapped with Bootstrap form-check
		$this->assertStringContainsString( '<div class="form-check">', $markup );
		$this->assertStringContainsString( 'class="form-check-input"', $markup );
		$this->assertStringContainsString(
			'<label class="form-check-label" for="ff-json-priority-low">low</label>',
			$markup
		);

		// Opt-out on "plain"
		$this->assertStringNotContainsString( 'Hidden description', $markup );
	}

	public function testArrayOfObjectsCompilesToFlexFormInstanceWithoutClobberingSiblings(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'pageTitle' => [
					'type' => 'string',
					'title' => 'Page Title',
				],
				'contacts' => [
					'type' => 'array',
					'title' => 'Contacts',
					'x-flexform' => [
						'template' => 'ContactItem',
						'default-content' => '{{#slotdata:main|Contacts|Contacts}}',
					],
					'items' => [
						'type' => 'object',
						'required' => [ 'name' ],
						'properties' => [
							'name' => [ 'type' => 'string', 'title' => 'Full Name' ],
							'active' => [ 'type' => 'boolean', 'title' => 'Active' ],
						],
					],
				],
				'notes' => [
					'type' => 'string',
					'x-flexform' => [
						'htmlElement' => 'textarea',
						'rows' => 4,
					],
				],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );

		// Sibling before and after <_instance> must both be preserved
		$this->assertStringContainsString( 'name="pageTitle"', $markup );
		$this->assertStringContainsString( '<_instance', $markup );
		$this->assertStringContainsString( 'format="json"', $markup );
		$this->assertStringContainsString( 'template="ContactItem"', $markup );
		$this->assertStringContainsString( 'default-content="{{#slotdata:main|Contacts|Contacts}}"', $markup );
		$this->assertStringContainsString( 'name="name"', $markup );
		$this->assertStringContainsString( '<textarea rows="4" name="notes"></textarea>', $markup );
	}

	public function testLocalRefResolutionAndCycleDetection(): void {
		$schema = [
			'type' => 'object',
			'$defs' => [
				'Address' => [
					'type' => 'object',
					'title' => 'Address',
					'properties' => [
						'street' => [ 'type' => 'string', 'title' => 'Street' ],
					],
				],
			],
			'properties' => [
				'billing' => [ '$ref' => '#/$defs/Address' ],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );
		$this->assertStringContainsString( '<fieldset>', $markup );
		$this->assertStringContainsString( '<legend>Address</legend>', $markup );
		$this->assertStringContainsString( 'name="billing[street]"', $markup );

		$cyclic = [
			'type' => 'object',
			'$defs' => [
				'Loop' => [ '$ref' => '#/$defs/Loop' ],
			],
			'properties' => [
				'a' => [ '$ref' => '#/$defs/Loop' ],
			],
		];

		$this->expectException( JsonSchemaException::class );
		( new SchemaParser() )->parse( $cyclic );
	}

	public function testLegacyBundledSchemasCompileCleanly(): void {
		$loader = new SchemaLoader();
		$parser = new SchemaParser();
		$compiler = new MarkupCompiler();

		$contactPath = dirname( __DIR__, 5 ) . '/src/Render/Schemas/FlexForm-ContactForm.json';
		$contactSchema = $loader->load( (string)file_get_contents( $contactPath ), 'string' );
		$contactMarkup = $compiler->compile( $parser->parse( $contactSchema ) );

		$this->assertStringContainsString( '<fieldset>', $contactMarkup );
		$this->assertStringContainsString( '<legend>Name details</legend>', $contactMarkup );
		$this->assertStringContainsString(
			'<label for="name" class="ff-label">Your full name</label>',
			$contactMarkup
		);
		$this->assertStringContainsString( 'type="submit"', $contactMarkup );
		$this->assertStringContainsString( 'value="Submit the form"', $contactMarkup );
		$this->assertStringNotContainsString( '<h3>', $contactMarkup );

		$cspPath = dirname( __DIR__, 5 ) . '/src/Render/Schemas/FlexForm-CspParameterDefinitionsSchema.json';
		$cspSchema = $loader->load( (string)file_get_contents( $cspPath ), 'string' );
		$cspMarkup = $compiler->compile( $parser->parse( $cspSchema ) );

		$this->assertStringContainsString( '<_instance', $cspMarkup );
		$this->assertStringContainsString( 'name="myInstance"', $cspMarkup );
		$this->assertStringContainsString( 'template="CspParameterDefinitions"', $cspMarkup );
		$this->assertStringContainsString( 'type="radio"', $cspMarkup );
		$this->assertStringContainsString( '<select name="formfieldType">', $cspMarkup );
		$this->assertStringContainsString( '<option value="textarea">textarea</option>', $cspMarkup );
	}

	public function testTokenAndArrayOfScalarsAndCheckboxGroup(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'tags' => [
					'type' => 'array',
					'title' => 'Tags',
					'items' => [ 'type' => 'string' ],
					'default' => [ 'wiki', 'forms' ],
				],
				'categories' => [
					'type' => 'array',
					'title' => 'Categories',
					'x-flexform' => [ 'inputType' => 'checkbox' ],
					'items' => [
						'type' => 'string',
						'enum' => [ 'news', 'docs', 'ops' ],
					],
					'default' => [ 'docs' ],
				],
				'assignee' => [
					'type' => 'string',
					'title' => 'Assignee',
					'x-flexform' => [
						'htmlElement' => '_token',
						'query' => '[[Category:Users]]',
						'placeholder' => 'Select user',
					],
				],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );

		$this->assertStringContainsString( '<_token name="tags[]" multiple="multiple" allowtags="allowtags"', $markup );
		$this->assertStringContainsString( '<option selected="selected" value="wiki">wiki</option>', $markup );
		$this->assertStringContainsString( 'name="categories[]" value="docs" checked="checked"', $markup );
		$this->assertStringContainsString(
			'<_token query="[[Category:Users]]" placeholder="Select user" name="assignee"',
			$markup
		);
	}

	public function testNestedObjectInsideInstanceDoesNotAbortSiblings(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'entries' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'meta' => [
								'type' => 'object',
								'title' => 'Metadata',
								'properties' => [
									'code' => [ 'type' => 'string', 'title' => 'Code' ],
								],
							],
							'afterNested' => [
								'type' => 'string',
								'title' => 'After Nested',
							],
						],
					],
				],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );

		$this->assertStringContainsString( '<_instance', $markup );
		$this->assertStringContainsString( '<legend>Metadata</legend>', $markup );
		$this->assertStringContainsString( 'name="code"', $markup );
		$this->assertStringContainsString( 'name="afterNested"', $markup );
	}

	public function testEscapingPreventsXssAndTagBreakout(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'evil' => [
					'type' => 'string',
					'title' => '<script>alert(1)</script>',
					'x-flexform' => [
						'placeholder' => '" onclick="alert(1)" >',
					],
				],
				'choice' => [
					'type' => 'string',
					'enum' => [ 'A & B', '</option><script>x</script>' ],
				],
			],
		];

		$markup = ( new MarkupCompiler() )->compile( ( new SchemaParser() )->parse( $schema ) );

		$this->assertStringNotContainsString( '<script>', $markup );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $markup );
		$this->assertStringContainsString( '&quot; onclick=&quot;alert(1)&quot; &gt;', $markup );
		$this->assertStringContainsString( '<option value="A &amp; B">A & B</option>', $markup );
		$this->assertStringNotContainsString( '</option><script>', $markup );
	}

	public function testDataBindingPrePopulatesExistingPageDataAndInstances(): void {
		$loader = new SchemaLoader(
			static function ( string $title ): ?string {
				if ( $title === 'NonExistentPage' ) {
					return null;
				}
				return json_encode( [
					'ProjectAanvraag' => [
						'titel' => 'Bestaand project',
						'land' => [ 'BE' ],
						'openbaar' => [ 'false' ],
						'themas' => [ 'duurzaamheid' ],
						'tags' => [ 'custom-tag' ],
						'samenvatting' => 'Opgeslagen tekst',
						'organisatie' => [
							'adres' => [
								'straat' => 'Kerkstraat 1',
							],
						],
						'teamleden' => [
							'Teamlid' => [
								[ 'lidNaam' => 'Ada', 'website' => 'https://example.org' ],
							],
						],
					],
				] );
			}
		);

		// Missing wiki page returns [] gracefully for create-or-edit forms
		$this->assertSame( [], $loader->loadData( 'NonExistentPage', 'title' ) );

		$initialData = $loader->loadData( 'ExistingPage', 'title', 'main', 'ProjectAanvraag' );
		$this->assertSame( 'Bestaand project', $initialData['titel'] );

		$schema = [
			'type' => 'object',
			'properties' => [
				'titel' => [ 'type' => 'string', 'title' => 'Titel', 'default' => 'Standaard' ],
				'land' => [
					'type' => 'string',
					'default' => 'NL',
					'enum' => [ 'NL', 'BE', 'DE' ],
				],
				'openbaar' => [ 'type' => 'boolean', 'title' => 'Openbaar', 'default' => true ],
				'themas' => [
					'type' => 'array',
					'x-flexform' => [ 'inputType' => 'checkbox' ],
					'items' => [ 'type' => 'string', 'enum' => [ 'veiligheid', 'duurzaamheid' ] ],
					'default' => [ 'veiligheid' ],
				],
				'tags' => [
					'type' => 'array',
					'items' => [ 'type' => 'string' ],
					'default' => [ 'default-tag' ],
				],
				'samenvatting' => [
					'type' => 'string',
					'x-flexform' => [ 'htmlElement' => 'textarea' ],
				],
				'organisatie' => [
					'type' => 'object',
					'properties' => [
						'adres' => [
							'type' => 'object',
							'properties' => [
								'straat' => [ 'type' => 'string', 'title' => 'Straat' ],
							],
						],
					],
				],
				'teamleden' => [
					'type' => 'array',
					'x-flexform' => [ 'template' => 'Teamlid' ],
					'items' => [
						'type' => 'object',
						'properties' => [
							'lidNaam' => [ 'type' => 'string', 'title' => 'Naam' ],
						],
					],
				],
			],
		];

		$parser = new SchemaParser();
		$markup = ( new MarkupCompiler() )->compile( $parser->parse( $schema, $initialData ) );

		$this->assertStringContainsString( 'value="Bestaand project"', $markup );
		$this->assertStringContainsString( '<option selected="selected" value="BE">BE</option>', $markup );
		$this->assertStringNotContainsString(
			'name="openbaar" value="true" default="false" checked="checked"',
			$markup
		);
		$this->assertStringContainsString( 'name="themas[]" value="duurzaamheid" checked="checked"', $markup );
		$this->assertStringNotContainsString( 'name="themas[]" value="veiligheid" checked="checked"', $markup );
		$this->assertStringContainsString(
			'<option selected="selected" value="custom-tag">custom-tag</option>',
			$markup
		);
		$this->assertStringContainsString( '<textarea name="samenvatting">Opgeslagen tekst</textarea>', $markup );
		$this->assertStringContainsString( 'name="organisatie[adres][straat]" value="Kerkstraat 1"', $markup );
		// Instance data unwraps "Teamlid" envelope and keeps \/ escaped for MediaWiki parser safety
		$this->assertStringContainsString( 'default-content="[{&quot;lidNaam&quot;:&quot;Ada&quot;', $markup );
		$this->assertStringContainsString( 'https:\/\/example.org', $markup );
	}

	public function testShowOnSelectAndTempexSupport(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'soort' => [
					'type' => 'string',
					'title' => 'Type',
					'oneOf' => [
						[ 'const' => 'particulier', 'title' => 'Particulier' ],
						[
							'const' => 'zakelijk',
							'title' => 'Zakelijk',
							'x-flexform' => [ 'show-on-select' => 'zakelijk_blok' ],
						],
					],
				],
				'prioriteit' => [
					'type' => 'string',
					'title' => 'Prioriteit',
					'enum' => [ 'normaal', 'spoed' ],
					'x-flexform' => [
						'inputType' => 'radio',
						'show-on-select' => [ 'spoed' => 'spoed_reden' ],
					],
				],
				'extraOptie' => [
					'type' => 'boolean',
					'title' => 'Extra optie',
					'x-flexform' => [
						'show-on-checked' => 'extra_veld',
					],
				],
				'bedrijfsgegevens' => [
					'type' => 'object',
					'title' => 'Bedrijfsgegevens',
					'x-flexform' => [
						'show-on-select-trigger' => 'zakelijk_blok',
						'show-on-select-type' => 'clear',
					],
					'properties' => [
						'kvk' => [ 'type' => 'string', 'title' => 'KvK-nummer' ],
					],
				],
				'spoedReden' => [
					'type' => 'string',
					'title' => 'Reden spoed',
					'x-flexform' => [
						'show-on-select-trigger' => 'spoed_reden',
					],
				],
				'berekend' => [
					'type' => 'string',
					'title' => 'Berekende waarde',
					'x-flexform' => [
						'tempex' => '{{Bereken|soort=[soort]}}',
					],
				],
			],
		];

		$parser = new SchemaParser();
		$markup = ( new MarkupCompiler() )->compile( $parser->parse( $schema ) );

		$this->assertTrue( $parser->usesShowOnSelect() );
		$this->assertStringContainsString(
			'<option show-on-select="zakelijk_blok" value="zakelijk">Zakelijk</option>',
			$markup
		);
		$this->assertStringContainsString( 'value="spoed" show-on-checked="spoed_reden"', $markup );
		$this->assertStringContainsString( 'show-on-checked="extra_veld"', $markup );
		$this->assertStringContainsString(
			'<fieldset data-wssos-value="zakelijk_blok" data-wssos-type="clear">',
			$markup
		);
		$this->assertStringContainsString( '<div data-wssos-value="spoed_reden">', $markup );
		$this->assertStringContainsString( 'tempex="{{Bereken|soort=[soort]}}"', $markup );
	}
}
