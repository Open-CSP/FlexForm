<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : SchemaParser.php
 * Description : Parses standard JSON Schema (Draft 2020-12 / 07) and FlexForm extensions into FormNode AST.
 */

namespace FlexForm\Render\Json;

use FlexForm\Render\Json\Ast\FormNode;

class SchemaParser {

	private const MAX_DEPTH = 32;

	/**
	 * Allowed HTML tags for wrapperTag and optionWrapperTag.
	 * Rendered directly by NodeRenderer inside <form> (bypassing wikitext Sanitizer/LST).
	 */
	private const ALLOWED_WRAPPER_TAGS = [
		'div',
		'p',
		'span',
		'section',
		'article',
		'li',
		'dd',
		'dt',
		'blockquote',
	];

	/**
	 * Allowed HTML tags for descriptionTag.
	 */
	private const ALLOWED_DESCRIPTION_TAGS = [
		'div',
		'p',
		'span',
		'small',
	];

	/**
	 * Standard JSON Schema keywords and internal FlexForm helper keys that must never be
	 * forwarded verbatim as HTML element attributes.
	 */
	private const SCHEMA_ONLY_KEYS = [
		'$schema',
		'$id',
		'$defs',
		'definitions',
		'$ref',
		'$comment',
		'type',
		'properties',
		'required',
		'enum',
		'oneOf',
		'anyOf',
		'allOf',
		'items',
		'prefixItems',
		'title',
		'description',
		'default',
		'const',
		'format',
		'minimum',
		'maximum',
		'exclusiveMinimum',
		'exclusiveMaximum',
		'multipleOf',
		'minLength',
		'maxLength',
		'pattern',
		'minItems',
		'maxItems',
		'uniqueItems',
		'additionalProperties',
		'dependentRequired',
		'if',
		'then',
		'else',
		'readOnly',
		'writeOnly',
		'examples',
		'deprecated',
		'x-flexform',
		'htmlElement',
		'inputType',
		'behaviour',
		'input',
		'showLabel',
		'flatten',
		'label',
		'text',
		'defaults',
		'wrapperTag',
		'wrapperClass',
		'labelClass',
		'legendClass',
		'optionWrapperTag',
		'optionWrapperClass',
		'optionLabelClass',
		'descriptionTag',
		'descriptionClass',
		'descriptionText',
		'showDescription',
	];

	/**
	 * Input types that should not receive an automatic <label> or description wrapper.
	 */
	private const NON_LABELABLE_INPUT_TYPES = [
		'hidden',
		'secure',
		'submit',
		'reset',
		'button',
		'image',
	];

	/**
	 * FlexForm action tags that may appear explicitly via htmlElement.
	 */
	private const ACTION_TAGS = [
		'_edit',
		'_create',
		'_createuser',
		'_email',
	];

	/**
	 * JSON Schema string "format" -> HTML5 input type mapping.
	 */
	private const FORMAT_TO_INPUT_TYPE = [
		'email' => 'email',
		'idn-email' => 'email',
		'uri' => 'url',
		'url' => 'url',
		'iri' => 'url',
		'date' => 'date',
		'time' => 'time',
		'date-time' => 'datetime-local',
		'password' => 'password',
		'color' => 'color',
		'tel' => 'tel',
		'phone' => 'tel',
		'month' => 'month',
		'week' => 'week',
	];

	/**
	 * @var array<string, mixed>
	 */
	private array $rootSchema = [];

	/**
	 * Optional form-wide defaults from root x-flexform.defaults.
	 *
	 * @var array<string, mixed>
	 */
	private array $formDefaults = [];

	/**
	 * @var array<string, int>
	 */
	private array $usedIds = [];

	/**
	 * Parse a decoded JSON Schema array into a list of FormNode AST elements.
	 *
	 * @param array<string, mixed> $schema
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	public function parse( array $schema ): array {
		$this->rootSchema = $schema;
		$this->usedIds = [];
		$this->formDefaults = [];

		$resolved = $this->resolveSchema( $schema, [] );

		if (
			isset( $resolved['x-flexform']['defaults'] )
			&& is_array( $resolved['x-flexform']['defaults'] )
		) {
			$this->formDefaults = $resolved['x-flexform']['defaults'];
		}

		if ( !isset( $resolved['type'] ) && !isset( $resolved['properties'] ) ) {
			throw new JsonSchemaException(
				'No type or properties defined in JSON schema.',
				'flexform-error-json-schema-invalid',
				[ 'Missing root "type" or "properties".' ]
			);
		}

		$rootType = $this->normalizeType( $resolved['type'] ?? 'object' );

		if ( $rootType === 'object' ) {
			if ( !isset( $resolved['properties'] ) || !is_array( $resolved['properties'] ) ) {
				$title = isset( $resolved['title'] ) && is_string( $resolved['title'] ) ? $resolved['title'] : 'root';
				throw new JsonSchemaException(
					'No properties defined for object ' . $title,
					'flexform-error-json-schema-invalid',
					[ 'No properties defined for object ' . $title ]
				);
			}
			return $this->parseObjectProperties( $resolved, '', false, 0 );
		}

		if ( $rootType === 'array' ) {
			$rootName = $this->getFlexFormOption( $resolved, 'name' ) ?? 'items';
			return $this->parseArrayProperty( $rootName, $resolved, false, false, 0 );
		}

		throw new JsonSchemaException(
			'Unsupported root JSON schema type: ' . ( $rootType ?? 'null' ),
			'flexform-error-json-schema-invalid',
			[ 'Unsupported root type: ' . ( $rootType ?? 'null' ) ]
		);
	}

	/**
	 * Parse all properties of an object schema.
	 *
	 * @param array<string, mixed> $objectSchema
	 * @param string $namePrefix
	 * @param bool $insideInstance
	 * @param int $depth
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseObjectProperties(
		array $objectSchema,
		string $namePrefix,
		bool $insideInstance,
		int $depth
	): array {
		if ( $depth > self::MAX_DEPTH ) {
			throw new JsonSchemaException(
				'Maximum JSON schema nesting depth exceeded.',
				'flexform-error-json-schema-invalid',
				[ 'Maximum nesting depth exceeded.' ]
			);
		}

		$properties = $objectSchema['properties'] ?? [];
		if ( !is_array( $properties ) ) {
			return [];
		}

		$requiredList = isset( $objectSchema['required'] ) && is_array( $objectSchema['required'] )
			? $objectSchema['required']
			: [];

		// Detect explicit legacy <label for="..."> siblings so we do not emit duplicate auto-labels
		$explicitLabelTargets = $this->collectExplicitLabelTargets( $properties );

		$nodes = [];

		foreach ( $properties as $propName => $rawProperty ) {
			if ( !is_array( $rawProperty ) ) {
				continue;
			}

			$propName = (string)$propName;
			$property = $this->resolveSchema( $rawProperty, [] );
			$isRequired = in_array( $propName, $requiredList, true );

			$propNodes = $this->parseProperty(
				$propName,
				$property,
				$namePrefix,
				$isRequired,
				$insideInstance,
				$depth,
				$explicitLabelTargets
			);

			foreach ( $propNodes as $node ) {
				$nodes[] = $node;
			}
		}

		return $nodes;
	}

	/**
	 * Parse a single property definition into one or more FormNodes.
	 *
	 * @param string $propName
	 * @param array<string, mixed> $property
	 * @param string $namePrefix
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param int $depth
	 * @param array<string, bool> $explicitLabelTargets
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseProperty(
		string $propName,
		array $property,
		string $namePrefix,
		bool $isRequired,
		bool $insideInstance,
		int $depth,
		array $explicitLabelTargets
	): array {
		$htmlElement = $this->getHtmlElement( $property );
		$inputType = $this->getFlexFormOption( $property, 'inputType' );
		$schemaType = $this->normalizeType( $property['type'] ?? null );

		// 1. Explicit non-field / structural / action HTML elements
		if ( $htmlElement === 'label' ) {
			return $this->parseExplicitLabel( $property );
		}
		if ( $htmlElement === 'legend' ) {
			return $this->parseExplicitLegend( $property );
		}
		if ( $htmlElement === 'button' ) {
			return $this->parseExplicitButton( $propName, $property );
		}
		if ( $htmlElement !== null && in_array( $htmlElement, self::ACTION_TAGS, true ) ) {
			return $this->parseActionTag( $htmlElement, $property );
		}

		// Compute field name (explicit name overrides prefixing)
		$explicitName = $this->getFlexFormOption( $property, 'name' );
		if ( $explicitName !== null && $explicitName !== '' ) {
			$fieldName = (string)$explicitName;
		} elseif ( $namePrefix !== '' ) {
			$fieldName = $namePrefix . '[' . $propName . ']';
		} else {
			$fieldName = $propName;
		}

		// 2. Legacy object-as-instance (htmlElement: "instance" or "_instance")
		if ( $htmlElement === 'instance' || $htmlElement === '_instance' ) {
			return $this->parseObjectAsInstance( $fieldName, $propName, $property, $depth );
		}

		// 3. Explicit fieldset or nested object
		if ( $htmlElement === 'fieldset' || $schemaType === 'object' || isset( $property['properties'] ) ) {
			return $this->parseNestedObject(
				$propName,
				$fieldName,
				$property,
				$namePrefix,
				$insideInstance,
				$depth
			);
		}

		// 4. JSON Schema array type
		if ( $schemaType === 'array' ) {
			return $this->parseArrayProperty( $fieldName, $property, $isRequired, $insideInstance, $depth );
		}

		// 5. Require either a schema type, enum/oneOf, or an explicit htmlElement/inputType
		if (
			$schemaType === null
			&& $htmlElement === null
			&& $inputType === null
			&& !isset( $property['enum'] )
			&& !isset( $property['oneOf'] )
		) {
			throw new JsonSchemaException(
				'Missing type property in "' . $propName . '"',
				'flexform-error-json-schema-invalid',
				[ 'Missing type property in "' . $propName . '".' ]
			);
		}

		$suppressAutoLabel = isset( $explicitLabelTargets[$propName] )
			|| isset( $explicitLabelTargets[$fieldName] )
			|| $this->getFlexFormOption( $property, 'showLabel' ) === false;

		// 6. Radio group (explicit inputType="radio" with enum/oneOf)
		if ( $inputType === 'radio' && $this->hasOptions( $property ) ) {
			return $this->parseRadioGroup(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// 7. Token field (explicit htmlElement="_token" or inputType="token")
		if ( $htmlElement === '_token' || $inputType === 'token' ) {
			return $this->parseTokenField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// 8. Select dropdown (explicit htmlElement="select" or enum/oneOf without radio/token)
		if ( $htmlElement === 'select' || $this->hasOptions( $property ) ) {
			return $this->parseSelectField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// 9. Textarea
		if ( $htmlElement === 'textarea' || $inputType === 'textarea' ) {
			return $this->parseTextareaField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// 10. Boolean -> checkbox (unless overridden by an explicit non-checkbox inputType)
		if ( $schemaType === 'boolean' && ( $inputType === null || $inputType === 'checkbox' ) ) {
			return $this->parseBooleanCheckbox(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// 11. Standard HTML5 / FlexForm <input>
		return $this->parseScalarInput(
			$fieldName,
			$property,
			$schemaType,
			$inputType,
			$isRequired,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a nested object schema (or legacy "form" wrapper / explicit fieldset).
	 *
	 * @param string $propName
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param string $parentPrefix
	 * @param bool $insideInstance
	 * @param int $depth
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseNestedObject(
		string $propName,
		string $fieldName,
		array $property,
		string $parentPrefix,
		bool $insideInstance,
		int $depth
	): array {
		$htmlElement = $this->getHtmlElement( $property );

		// Legacy single-form wrapper: top-level "form" object with no explicit htmlElement/title
		if (
			$depth === 0
			&& $propName === 'form'
			&& $htmlElement === null
			&& !isset( $property['title'] )
		) {
			return $this->parseObjectProperties( $property, $parentPrefix, $insideInstance, $depth + 1 );
		}

		// Pure grouping fieldset (or flatten: true) keeps the parent's field name prefix
		$flatten = $htmlElement === 'fieldset' || $this->getFlexFormOption( $property, 'flatten' ) === true;
		$childPrefix = ( $flatten || $insideInstance ) ? $parentPrefix : $fieldName;

		$children = [];

		$legendText = $this->getStringOrNull( $property['title'] ?? null );
		if ( $legendText === null && $htmlElement !== 'fieldset' ) {
			$legendText = $propName;
		}
		if ( $legendText !== null && $legendText !== '' ) {
			$legendAttrs = [];
			$legendClass = $this->getOptionWithDefault( $property, 'legendClass' );
			if ( is_string( $legendClass ) && $legendClass !== '' ) {
				$legendAttrs['class'] = $legendClass;
			}
			$children[] = FormNode::legend( $legendText, $legendAttrs );
		}

		$descNode = $this->buildDescriptionNode( $property, null );
		if ( $descNode !== null ) {
			$children[] = $descNode;
		}

		$innerNodes = $this->parseObjectProperties( $property, $childPrefix, $insideInstance, $depth + 1 );
		foreach ( $innerNodes as $innerNode ) {
			$children[] = $innerNode;
		}

		$fieldsetAttrs = $this->extractHtmlAttributes( $property );
		$this->applyDefaultClass( $fieldsetAttrs, 'fieldsetClass' );
		$fieldsetNode = FormNode::fieldset( $fieldsetAttrs, $children );

		return $this->applyOptionalWrapper( [ $fieldsetNode ], $property, false );
	}

	/**
	 * Parse a legacy object with htmlElement="instance" / "_instance".
	 *
	 * @param string $fieldName
	 * @param string $propName
	 * @param array<string, mixed> $property
	 * @param int $depth
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseObjectAsInstance(
		string $fieldName,
		string $propName,
		array $property,
		int $depth
	): array {
		$instanceAttrs = $this->extractHtmlAttributes( $property );
		if ( !isset( $instanceAttrs['name'] ) ) {
			$instanceAttrs['name'] = $fieldName;
		}
		if ( !isset( $instanceAttrs['format'] ) ) {
			$instanceAttrs['format'] = 'json';
		}
		if ( !isset( $instanceAttrs['template'] ) ) {
			$instanceAttrs['template'] = $propName;
		}

		$innerFields = $this->parseObjectProperties( $property, '', true, $depth + 1 );
		$instanceContent = $this->applyOptionalWrapper( $innerFields, $property, false );

		return [ FormNode::instance( $instanceAttrs, $instanceContent ) ];
	}

	/**
	 * Parse a JSON Schema "array" property.
	 *
	 * - Array of objects -> FlexForm <_instance format="json">
	 * - Array of enum/oneOf scalars -> checkbox group, <_token multiple>, or <select multiple>
	 * - Array of free-form scalars -> <_token multiple allowtags> (or <select multiple>)
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param int $depth
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseArrayProperty(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		int $depth
	): array {
		$itemsRaw = isset( $property['items'] ) && is_array( $property['items'] ) ? $property['items'] : [];
		$items = $itemsRaw !== [] ? $this->resolveSchema( $itemsRaw, [] ) : [];
		$itemType = $this->normalizeType( $items['type'] ?? null );

		// Array of objects -> FlexForm <_instance>
		if ( $itemType === 'object' || isset( $items['properties'] ) ) {
			$instanceAttrs = $this->extractHtmlAttributes( $property );
			if ( !isset( $instanceAttrs['name'] ) ) {
				$instanceAttrs['name'] = $fieldName;
			}
			if ( !isset( $instanceAttrs['format'] ) ) {
				$instanceAttrs['format'] = 'json';
			}
			if ( !isset( $instanceAttrs['template'] ) ) {
				$instanceAttrs['template'] = $fieldName;
			}

			$innerFields = $this->parseObjectProperties( $items, '', true, $depth + 1 );
			$instanceContent = $this->applyOptionalWrapper( $innerFields, $items, false );
			$instanceNode = FormNode::instance( $instanceAttrs, $instanceContent );

			$title = $this->getStringOrNull( $property['title'] ?? null );
			$showLabel = $this->getFlexFormOption( $property, 'showLabel' ) !== false;
			if ( $title !== null && $title !== '' && $showLabel ) {
				$legendAttrs = [];
				$legendClass = $this->getOptionWithDefault( $property, 'legendClass' );
				if ( is_string( $legendClass ) && $legendClass !== '' ) {
					$legendAttrs['class'] = $legendClass;
				}
				$fieldsetChildren = [ FormNode::legend( $title, $legendAttrs ) ];
				$descNode = $this->buildDescriptionNode( $property, null );
				if ( $descNode !== null ) {
					$fieldsetChildren[] = $descNode;
				}
				$fieldsetChildren[] = $instanceNode;

				$fieldsetAttrs = [];
				$this->applyDefaultClass( $fieldsetAttrs, 'fieldsetClass' );
				$node = FormNode::fieldset( $fieldsetAttrs, $fieldsetChildren );
				return $this->applyOptionalWrapper( [ $node ], $property, false );
			}

			return $this->applyOptionalWrapper( [ $instanceNode ], $property, false );
		}

		$htmlElement = $this->getHtmlElement( $property );
		$inputType = $this->getFlexFormOption( $property, 'inputType' );
		$suppressAutoLabel = $this->getFlexFormOption( $property, 'showLabel' ) === false;
		$defaultValues = isset( $property['default'] ) && is_array( $property['default'] )
			? array_map( [ $this, 'stringifyScalar' ], $property['default'] )
			: [];

		// Array of enumerated scalars
		if ( $this->hasOptions( $items ) || $this->hasOptions( $property ) ) {
			$optionSource = $this->hasOptions( $items ) ? $items : $property;
			$options = $this->extractOptions( $optionSource );

			if ( $inputType === 'checkbox' ) {
				return $this->buildCheckboxGroup(
					$fieldName,
					$property,
					$options,
					$defaultValues,
					$insideInstance,
					$suppressAutoLabel
				);
			}

			$attrs = $this->extractHtmlAttributes( $property );
			$attrs['name'] = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';
			$attrs['multiple'] = 'multiple';
			$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

			$optionNodes = $this->buildOptionNodes( $options, $defaultValues );

			if ( $htmlElement === '_token' || $inputType === 'token' ) {
				$this->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
				return $this->wrapFieldWithLabelAndHelp(
					FormNode::token( $attrs, $optionNodes ),
					$fieldName,
					$property,
					$insideInstance,
					$suppressAutoLabel
				);
			}

			$this->applyDefaultClass( $attrs, 'selectClass' );
			return $this->wrapFieldWithLabelAndHelp(
				FormNode::select( $attrs, $optionNodes ),
				$fieldName,
				$property,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// Array of free-form scalars -> FlexForm <_token multiple="multiple" allowtags="allowtags">
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['name'] = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';
		$attrs['multiple'] = 'multiple';
		if ( $htmlElement !== 'select' && !isset( $attrs['allowtags'] ) ) {
			$attrs['allowtags'] = 'allowtags';
		}
		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$optionNodes = [];
		foreach ( $defaultValues as $val ) {
			if ( $val !== null ) {
				$optionNodes[] = FormNode::option( $val, $val, [ 'selected' => 'selected' ] );
			}
		}

		if ( $htmlElement === 'select' ) {
			$this->applyDefaultClass( $attrs, 'selectClass' );
			$control = FormNode::select( $attrs, $optionNodes );
		} else {
			$this->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
			$control = FormNode::token( $attrs, $optionNodes );
		}

		return $this->wrapFieldWithLabelAndHelp(
			$control,
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a radio button group from enum / oneOf options.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseRadioGroup(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$options = $this->extractOptions( $property );
		$defaultVal = $this->stringifyScalar( $property['default'] ?? $property['const'] ?? null );
		$baseAttrs = $this->extractHtmlAttributes( $property );
		unset( $baseAttrs['id'], $baseAttrs['value'], $baseAttrs['type'] );
		$this->applyDefaultClass( $baseAttrs, 'radioClass' );

		$groupChildren = [];

		$title = $this->getStringOrNull( $property['title'] ?? null );
		if ( !$suppressAutoLabel && $title !== null && $title !== '' ) {
			$groupLabelAttrs = [];
			$labelClass = $this->getOptionWithDefault( $property, 'labelClass' );
			if ( is_string( $labelClass ) && $labelClass !== '' ) {
				$groupLabelAttrs['class'] = $labelClass;
			}
			$groupChildren[] = FormNode::label( $groupLabelAttrs, $title );
		}

		$optionLabelClass = $this->getOptionWithDefault( $property, 'optionLabelClass' );
		$optionWrapperSpec = $this->resolveWrapperSpec( $property, 'optionWrapperTag', 'optionWrapperClass', true );

		foreach ( $options as $opt ) {
			$radioAttrs = $baseAttrs;
			$radioAttrs['type'] = 'radio';
			$radioAttrs['name'] = $fieldName;
			$radioAttrs['value'] = $opt['value'];

			if ( $isRequired ) {
				$radioAttrs['required'] = 'required';
			}
			if ( $defaultVal !== null && $defaultVal === $opt['value'] ) {
				$radioAttrs['checked'] = 'checked';
			}
			if ( ( $property['readOnly'] ?? false ) === true ) {
				$radioAttrs['disabled'] = 'disabled';
			}

			$labelAttrs = [];
			if ( is_string( $optionLabelClass ) && $optionLabelClass !== '' ) {
				$labelAttrs['class'] = $optionLabelClass;
			}
			if ( !$insideInstance ) {
				$radioId = $this->generateUniqueId( $fieldName . '-' . $opt['value'] );
				$radioAttrs['id'] = $radioId;
				$labelAttrs['for'] = $radioId;
			}

			$pair = [
				FormNode::input( $radioAttrs ),
				FormNode::label( $labelAttrs, $opt['label'] ),
			];

			if ( $optionWrapperSpec !== null ) {
				$groupChildren[] = FormNode::container(
					$optionWrapperSpec['tag'],
					$optionWrapperSpec['attrs'],
					$pair
				);
			} else {
				$groupChildren[] = $pair[0];
				$groupChildren[] = $pair[1];
			}
		}

		$descNode = $this->buildDescriptionNode( $property, null );
		if ( $descNode !== null ) {
			$groupChildren[] = $descNode;
		}

		$result = $this->applyOptionalWrapper( $groupChildren, $property, true );
		if ( $this->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}

		return $result;
	}

	/**
	 * Build a checkbox group for an array of enumerated values.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param array<int, array{value: string, label: string}> $options
	 * @param array<int, string|null> $defaultValues
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function buildCheckboxGroup(
		string $fieldName,
		array $property,
		array $options,
		array $defaultValues,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$baseAttrs = $this->extractHtmlAttributes( $property );
		unset( $baseAttrs['id'], $baseAttrs['value'], $baseAttrs['type'] );
		$this->applyDefaultClass( $baseAttrs, 'checkboxClass' );
		$checkboxName = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';

		$groupChildren = [];
		$title = $this->getStringOrNull( $property['title'] ?? null );
		if ( !$suppressAutoLabel && $title !== null && $title !== '' ) {
			$groupLabelAttrs = [];
			$labelClass = $this->getOptionWithDefault( $property, 'labelClass' );
			if ( is_string( $labelClass ) && $labelClass !== '' ) {
				$groupLabelAttrs['class'] = $labelClass;
			}
			$groupChildren[] = FormNode::label( $groupLabelAttrs, $title );
		}

		$optionLabelClass = $this->getOptionWithDefault( $property, 'optionLabelClass' );
		$optionWrapperSpec = $this->resolveWrapperSpec( $property, 'optionWrapperTag', 'optionWrapperClass', true );

		foreach ( $options as $opt ) {
			$cbAttrs = $baseAttrs;
			$cbAttrs['type'] = 'checkbox';
			$cbAttrs['name'] = $checkboxName;
			$cbAttrs['value'] = $opt['value'];

			if ( in_array( $opt['value'], $defaultValues, true ) ) {
				$cbAttrs['checked'] = 'checked';
			}
			if ( ( $property['readOnly'] ?? false ) === true ) {
				$cbAttrs['disabled'] = 'disabled';
			}

			$labelAttrs = [];
			if ( is_string( $optionLabelClass ) && $optionLabelClass !== '' ) {
				$labelAttrs['class'] = $optionLabelClass;
			}
			if ( !$insideInstance ) {
				$cbId = $this->generateUniqueId( $fieldName . '-' . $opt['value'] );
				$cbAttrs['id'] = $cbId;
				$labelAttrs['for'] = $cbId;
			}

			$pair = [
				FormNode::input( $cbAttrs ),
				FormNode::label( $labelAttrs, $opt['label'] ),
			];

			if ( $optionWrapperSpec !== null ) {
				$groupChildren[] = FormNode::container(
					$optionWrapperSpec['tag'],
					$optionWrapperSpec['attrs'],
					$pair
				);
			} else {
				$groupChildren[] = $pair[0];
				$groupChildren[] = $pair[1];
			}
		}

		$descNode = $this->buildDescriptionNode( $property, null );
		if ( $descNode !== null ) {
			$groupChildren[] = $descNode;
		}

		return $this->applyOptionalWrapper( $groupChildren, $property, true );
	}

	/**
	 * Parse a FlexForm <_token> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseTokenField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$options = $this->extractOptions( $property );
		$defaults = $this->extractDefaultList( $property );
		$optionNodes = $this->buildOptionNodes( $options, $defaults );

		return $this->wrapFieldWithLabelAndHelp(
			FormNode::token( $attrs, $optionNodes ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a <select> dropdown field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseSelectField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->applyDefaultClass( $attrs, 'selectClass' );
		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$options = $this->extractOptions( $property );
		$defaults = $this->extractDefaultList( $property );
		$optionNodes = $this->buildOptionNodes( $options, $defaults );

		return $this->wrapFieldWithLabelAndHelp(
			FormNode::select( $attrs, $optionNodes ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a <textarea> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseTextareaField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->applyDefaultClass( $attrs, 'textareaClass', 'inputClass' );
		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );
		$this->applyStringConstraints( $attrs, $property );

		$defaultText = '';
		if ( isset( $attrs['value'] ) ) {
			$defaultText = $attrs['value'];
			unset( $attrs['value'] );
		} else {
			$val = $this->stringifyScalar( $property['default'] ?? $property['const'] ?? null );
			if ( $val !== null ) {
				$defaultText = $val;
			}
		}

		return $this->wrapFieldWithLabelAndHelp(
			FormNode::textarea( $attrs, $defaultText ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a JSON Schema boolean property as a FlexForm checkbox input.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseBooleanCheckbox(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['type'] = 'checkbox';
		$attrs['name'] = $fieldName;
		$this->applyDefaultClass( $attrs, 'checkboxClass' );
		if ( !isset( $attrs['value'] ) ) {
			$attrs['value'] = 'true';
		}
		if ( !isset( $attrs['default'] ) ) {
			$attrs['default'] = 'false';
		}

		$defaultVal = $property['default'] ?? $property['const'] ?? null;
		if ( $defaultVal === true || $defaultVal === 'true' ) {
			$attrs['checked'] = 'checked';
		}

		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		return $this->wrapFieldWithLabelAndHelp(
			FormNode::input( $attrs ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel,
			true
		);
	}

	/**
	 * Parse a scalar <input> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param string|null $schemaType
	 * @param string|null $explicitInputType
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function parseScalarInput(
		string $fieldName,
		array $property,
		?string $schemaType,
		?string $explicitInputType,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$resolvedInputType = $this->resolveInputType( $schemaType, $explicitInputType, $property );
		$attrs = $this->extractHtmlAttributes( $property );
		$attrs['type'] = $resolvedInputType;

		// Submit/reset/button inputs don't need a forced name unless explicitly provided
		if ( !in_array( $resolvedInputType, [ 'submit', 'reset', 'button' ], true ) ) {
			$attrs['name'] = $fieldName;
		} elseif ( !isset( $attrs['name'] ) && $this->getFlexFormOption( $property, 'name' ) !== null ) {
			$attrs['name'] = (string)$this->getFlexFormOption( $property, 'name' );
		}

		if ( !in_array( $resolvedInputType, self::NON_LABELABLE_INPUT_TYPES, true ) ) {
			if ( $resolvedInputType === 'checkbox' ) {
				$this->applyDefaultClass( $attrs, 'checkboxClass' );
			} elseif ( $resolvedInputType === 'radio' ) {
				$this->applyDefaultClass( $attrs, 'radioClass' );
			} else {
				$this->applyDefaultClass( $attrs, 'inputClass' );
			}
		}

		$this->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$stringInputTypes = [ 'text', 'email', 'url', 'tel', 'password', 'search' ];
		if ( $schemaType === 'string' || in_array( $resolvedInputType, $stringInputTypes, true ) ) {
			$this->applyStringConstraints( $attrs, $property );
		}

		if (
			$schemaType === 'number'
			|| $schemaType === 'integer'
			|| in_array( $resolvedInputType, [ 'number', 'range' ], true )
		) {
			$this->applyNumericConstraints( $attrs, $property, $schemaType );
		}

		if ( !isset( $attrs['value'] ) ) {
			$defaultVal = $this->stringifyScalar( $property['const'] ?? $property['default'] ?? null );
			if ( $defaultVal !== null ) {
				$attrs['value'] = $defaultVal;
			}
		}

		$inputNode = FormNode::input( $attrs );

		if ( in_array( $resolvedInputType, self::NON_LABELABLE_INPUT_TYPES, true ) ) {
			$result = $this->applyOptionalWrapper( [ $inputNode ], $property, false );
			if ( $this->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
				$result[] = FormNode::lineBreak();
			}
			return $result;
		}

		return $this->wrapFieldWithLabelAndHelp(
			$inputNode,
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse an explicit legacy htmlElement="label" entry.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	private function parseExplicitLabel( array $property ): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$text = $this->getStringOrNull(
			$this->getFlexFormOption( $property, 'text' )
			?? $property['label']
			?? $property['title']
			?? ''
		) ?? '';

		$result = [ FormNode::label( $attrs, $text ) ];
		if ( $this->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}
		return $result;
	}

	/**
	 * Parse an explicit htmlElement="legend" entry.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	private function parseExplicitLegend( array $property ): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$text = $this->getStringOrNull(
			$this->getFlexFormOption( $property, 'text' )
			?? $property['title']
			?? ''
		) ?? '';

		return [ FormNode::legend( $text, $attrs ) ];
	}

	/**
	 * Parse an explicit htmlElement="button" entry.
	 *
	 * @param string $propName
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	private function parseExplicitButton( string $propName, array $property ): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$inputType = $this->getFlexFormOption( $property, 'inputType' );
		if ( $inputType !== null && !isset( $attrs['type'] ) ) {
			$attrs['type'] = (string)$inputType;
		}
		$text = $this->getStringOrNull(
			$this->getFlexFormOption( $property, 'text' )
			?? $property['title']
			?? $property['value']
			?? $propName
		) ?? $propName;

		$result = [ FormNode::button( $attrs, $text ) ];
		if ( $this->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}
		return $result;
	}

	/**
	 * Parse an explicit FlexForm action tag (_edit, _create, _createuser, _email).
	 *
	 * @param string $tagName
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	private function parseActionTag( string $tagName, array $property ): array {
		$attrs = $this->extractHtmlAttributes( $property );
		$text = $this->getStringOrNull(
			$this->getFlexFormOption( $property, 'input' )
			?? $property['input']
			?? null
		);

		return [ new FormNode( $tagName, $attrs, $text, [], $text === null ) ];
	}

	/**
	 * Attach automatic <label>, optional opt-in description element, optional wrapper, and legacy <br>.
	 *
	 * @param FormNode $control
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param bool $labelAfterControl Place <label> after control (used for checkboxes)
	 *
	 * @return FormNode[]
	 */
	private function wrapFieldWithLabelAndHelp(
		FormNode $control,
		string $fieldName,
		array $property,
		bool $insideInstance,
		bool $suppressAutoLabel,
		bool $labelAfterControl = false
	): array {
		$title = $this->getStringOrNull( $property['title'] ?? null );
		$needsLabel = !$suppressAutoLabel && $title !== null && $title !== '';

		$controlAttrs = $control->attributes;
		$fieldId = $controlAttrs['id'] ?? null;

		$shouldRenderDescription = $this->shouldRenderDescription( $property );
		if ( !$insideInstance && $fieldId === null && ( $needsLabel || $shouldRenderDescription ) ) {
			$fieldId = $this->generateUniqueId( $fieldName );
			$controlAttrs['id'] = $fieldId;
		}

		$descId = ( !$insideInstance && $fieldId !== null ) ? $fieldId . '-desc' : null;
		$descNode = $this->buildDescriptionNode( $property, $descId );
		if ( $descNode !== null && $descId !== null ) {
			$controlAttrs['aria-describedby'] = $descId;
		}

		// Rebuild control node if attributes were enriched with id / aria-describedby
		if ( $controlAttrs !== $control->attributes ) {
			$control = new FormNode(
				$control->tag,
				$controlAttrs,
				$control->text,
				$control->children,
				$control->void
			);
		}

		$labelNode = null;
		if ( $needsLabel ) {
			$labelAttrs = [];
			$labelClass = $this->getOptionWithDefault( $property, 'labelClass' );
			if ( is_string( $labelClass ) && $labelClass !== '' ) {
				$labelAttrs['class'] = $labelClass;
			}
			if ( !$insideInstance && $fieldId !== null ) {
				$labelAttrs['for'] = $fieldId;
			}
			$labelNode = FormNode::label( $labelAttrs, $title );
		}

		$nodes = [];
		if ( $labelAfterControl ) {
			$nodes[] = $control;
			if ( $labelNode !== null ) {
				$nodes[] = $labelNode;
			}
		} else {
			if ( $labelNode !== null ) {
				$nodes[] = $labelNode;
			}
			$nodes[] = $control;
		}

		if ( $descNode !== null ) {
			$nodes[] = $descNode;
		}

		$result = $this->applyOptionalWrapper( $nodes, $property, true );

		if ( $this->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}

		return $result;
	}

	/**
	 * Determine whether a description element should be rendered for this property.
	 * Standard JSON Schema "description" is treated as metadata only unless opted in via x-flexform.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return bool
	 */
	private function shouldRenderDescription( array $property ): bool {
		$explicitShow = $this->getOptionWithDefault( $property, 'showDescription' );
		if ( $explicitShow === false ) {
			return false;
		}

		$text = $this->resolveDescriptionText( $property );
		if ( $text === null || $text === '' ) {
			return false;
		}

		$descTag = $this->getOptionWithDefault( $property, 'descriptionTag' );
		$descClass = $this->getOptionWithDefault( $property, 'descriptionClass' );
		$customText = $this->getFlexFormOption( $property, 'descriptionText' );

		return $explicitShow === true
			|| ( is_string( $descTag ) && $descTag !== '' )
			|| ( is_string( $descClass ) && $descClass !== '' )
			|| ( is_string( $customText ) && $customText !== '' );
	}

	/**
	 * Build an optional description FormNode when explicitly enabled via x-flexform.
	 *
	 * @param array<string, mixed> $property
	 * @param string|null $descId
	 *
	 * @return FormNode|null
	 */
	private function buildDescriptionNode( array $property, ?string $descId ): ?FormNode {
		if ( !$this->shouldRenderDescription( $property ) ) {
			return null;
		}

		$text = $this->resolveDescriptionText( $property );
		if ( $text === null || $text === '' ) {
			return null;
		}

		$rawTag = $this->getOptionWithDefault( $property, 'descriptionTag' );
		$tag = is_string( $rawTag ) ? strtolower( trim( $rawTag ) ) : 'div';
		if ( !in_array( $tag, self::ALLOWED_DESCRIPTION_TAGS, true ) ) {
			$tag = 'div';
		}

		$attrs = [];
		$descClass = $this->getOptionWithDefault( $property, 'descriptionClass' );
		if ( is_string( $descClass ) && $descClass !== '' ) {
			$attrs['class'] = $descClass;
		}
		if ( $descId !== null ) {
			$attrs['id'] = $descId;
		}

		return FormNode::textElement( $tag, $text, $attrs );
	}

	/**
	 * Resolve description text from x-flexform.descriptionText or standard schema description.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return string|null
	 */
	private function resolveDescriptionText( array $property ): ?string {
		$custom = $this->getFlexFormOption( $property, 'descriptionText' );
		if ( is_string( $custom ) && $custom !== '' ) {
			return $custom;
		}
		return $this->getStringOrNull( $property['description'] ?? null );
	}

	/**
	 * Wrap $nodes in a container tag when wrapperTag or wrapperClass is configured.
	 *
	 * @param FormNode[] $nodes
	 * @param array<string, mixed> $property
	 * @param bool $allowFormDefaults Whether to inherit root x-flexform.defaults wrapper settings
	 *
	 * @return FormNode[]
	 */
	private function applyOptionalWrapper( array $nodes, array $property, bool $allowFormDefaults ): array {
		$spec = $this->resolveWrapperSpec( $property, 'wrapperTag', 'wrapperClass', $allowFormDefaults );
		if ( $spec === null ) {
			return $nodes;
		}
		return [ FormNode::container( $spec['tag'], $spec['attrs'], $nodes ) ];
	}

	/**
	 * Resolve an optional wrapper tag + attributes pair from property options (and optionally defaults).
	 *
	 * @param array<string, mixed> $property
	 * @param string $tagKey
	 * @param string $classKey
	 * @param bool $allowFormDefaults
	 *
	 * @return array{tag: string, attrs: array<string, string>}|null
	 */
	private function resolveWrapperSpec(
		array $property,
		string $tagKey,
		string $classKey,
		bool $allowFormDefaults
	): ?array {
		$rawTag = $allowFormDefaults
			? $this->getOptionWithDefault( $property, $tagKey )
			: $this->getFlexFormOption( $property, $tagKey );
		$rawClass = $allowFormDefaults
			? $this->getOptionWithDefault( $property, $classKey )
			: $this->getFlexFormOption( $property, $classKey );

		// Explicitly passing wrapperTag: false or "" disables an inherited default wrapper
		if ( $rawTag === false || $rawTag === '' ) {
			return null;
		}

		$hasTag = is_string( $rawTag ) && trim( $rawTag ) !== '';
		$hasClass = is_string( $rawClass ) && trim( $rawClass ) !== '';

		if ( !$hasTag && !$hasClass ) {
			return null;
		}

		$tag = $hasTag ? strtolower( trim( $rawTag ) ) : 'div';
		if ( !in_array( $tag, self::ALLOWED_WRAPPER_TAGS, true ) ) {
			$tag = 'div';
		}

		$attrs = [];
		if ( $hasClass ) {
			$attrs['class'] = trim( $rawClass );
		}

		return [
			'tag' => $tag,
			'attrs' => $attrs,
		];
	}

	/**
	 * Apply a default CSS class from root x-flexform.defaults if no explicit class is set on the control.
	 *
	 * @param array<string, string> &$attrs
	 * @param string $defaultKey
	 * @param string|null $fallbackDefaultKey
	 */
	private function applyDefaultClass(
		array &$attrs,
		string $defaultKey,
		?string $fallbackDefaultKey = null
	): void {
		if ( isset( $attrs['class'] ) ) {
			return;
		}
		$defaultClass = $this->formDefaults[$defaultKey]
			?? ( $fallbackDefaultKey !== null ? ( $this->formDefaults[$fallbackDefaultKey] ?? null ) : null );
		if ( is_string( $defaultClass ) && $defaultClass !== '' ) {
			$attrs['class'] = $defaultClass;
		}
	}

	/**
	 * Read an option from the property's x-flexform block (or legacy top-level), falling back to root defaults.
	 *
	 * @param array<string, mixed> $property
	 * @param string $key
	 *
	 * @return mixed
	 */
	private function getOptionWithDefault( array $property, string $key ): mixed {
		$val = $this->getFlexFormOption( $property, $key );
		if ( $val !== null ) {
			return $val;
		}
		if ( array_key_exists( $key, $this->formDefaults ) ) {
			return $this->formDefaults[$key];
		}
		return null;
	}

	/**
	 * Resolve a local JSON Pointer $ref (e.g. "#/$defs/Address" or "#/definitions/Item").
	 *
	 * @param array<string, mixed> $schema
	 * @param array<string, bool> $visitedRefs
	 *
	 * @return array<string, mixed>
	 * @throws JsonSchemaException
	 */
	private function resolveSchema( array $schema, array $visitedRefs ): array {
		if ( !isset( $schema['$ref'] ) || !is_string( $schema['$ref'] ) ) {
			return $schema;
		}

		$ref = $schema['$ref'];
		if ( isset( $visitedRefs[$ref] ) ) {
			throw new JsonSchemaException(
				'Circular $ref detected in JSON schema: ' . $ref,
				'flexform-error-json-schema-invalid',
				[ 'Circular $ref: ' . $ref ]
			);
		}

		if ( !str_starts_with( $ref, '#/' ) ) {
			throw new JsonSchemaException(
				'Only local JSON Pointer $ref targets ("#/...") are supported: ' . $ref,
				'flexform-error-json-schema-invalid',
				[ 'Unsupported $ref: ' . $ref ]
			);
		}

		$visitedRefs[$ref] = true;
		$pointer = substr( $ref, 2 );
		$segments = explode( '/', $pointer );
		$current = $this->rootSchema;

		foreach ( $segments as $segment ) {
			$decodedSegment = str_replace( [ '~1', '~0' ], [ '/', '~' ], $segment );
			if ( !is_array( $current ) || !array_key_exists( $decodedSegment, $current ) ) {
				throw new JsonSchemaException(
					'Unresolvable $ref target in JSON schema: ' . $ref,
					'flexform-error-json-schema-invalid',
					[ 'Unresolvable $ref: ' . $ref ]
				);
			}
			$current = $current[$decodedSegment];
		}

		if ( !is_array( $current ) ) {
			throw new JsonSchemaException(
				'Invalid $ref target (must be an object): ' . $ref,
				'flexform-error-json-schema-invalid',
				[ 'Invalid $ref target: ' . $ref ]
			);
		}

		$target = $this->resolveSchema( $current, $visitedRefs );

		// Draft 2020-12 allows sibling keywords next to $ref to override target properties
		$overrides = $schema;
		unset( $overrides['$ref'] );

		return array_replace_recursive( $target, $overrides );
	}

	/**
	 * Determine the HTML5 input type for a scalar property.
	 *
	 * @param string|null $schemaType
	 * @param string|null $explicitInputType
	 * @param array<string, mixed> $property
	 *
	 * @return string
	 */
	private function resolveInputType(
		?string $schemaType,
		?string $explicitInputType,
		array $property
	): string {
		if ( $explicitInputType !== null && $explicitInputType !== '' ) {
			return (string)$explicitInputType;
		}

		if ( $schemaType === 'number' || $schemaType === 'integer' ) {
			return 'number';
		}

		if ( $schemaType === 'string' && isset( $property['format'] ) && is_string( $property['format'] ) ) {
			$format = strtolower( $property['format'] );
			if ( isset( self::FORMAT_TO_INPUT_TYPE[$format] ) ) {
				return self::FORMAT_TO_INPUT_TYPE[$format];
			}
		}

		return 'text';
	}

	/**
	 * Apply common FlexForm/HTML attributes (required, readonly, disabled, placeholder).
	 *
	 * @param array<string, string> &$attrs
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 */
	private function applyCommonFieldAttributes(
		array &$attrs,
		array $property,
		bool $isRequired
	): void {
		if ( $isRequired ) {
			$attrs['required'] = 'required';
		}
		if ( ( $property['readOnly'] ?? false ) === true || array_key_exists( 'const', $property ) ) {
			$attrs['readonly'] = 'readonly';
		}

		// Normalize boolean-like HTML attributes to FlexForm's required format
		foreach ( [ 'required', 'readonly', 'disabled', 'checked', 'selected' ] as $boolAttr ) {
			if (
				isset( $attrs[$boolAttr] )
				&& ( $attrs[$boolAttr] === 'true' || $attrs[$boolAttr] === '1' || $attrs[$boolAttr] === '' )
			) {
				$attrs[$boolAttr] = $boolAttr;
			}
		}
	}

	/**
	 * Map JSON Schema string validation keywords to HTML5 attributes.
	 *
	 * @param array<string, string> &$attrs
	 * @param array<string, mixed> $property
	 */
	private function applyStringConstraints( array &$attrs, array $property ): void {
		if (
			isset( $property['minLength'] )
			&& is_numeric( $property['minLength'] )
			&& !isset( $attrs['minlength'] )
		) {
			$attrs['minlength'] = (string)(int)$property['minLength'];
		}
		if (
			isset( $property['maxLength'] )
			&& is_numeric( $property['maxLength'] )
			&& !isset( $attrs['maxlength'] )
		) {
			$attrs['maxlength'] = (string)(int)$property['maxLength'];
		}
		if ( isset( $property['pattern'] ) && is_string( $property['pattern'] ) && !isset( $attrs['pattern'] ) ) {
			$attrs['pattern'] = $property['pattern'];
		}
	}

	/**
	 * Map JSON Schema numeric validation keywords to HTML5 attributes.
	 *
	 * @param array<string, string> &$attrs
	 * @param array<string, mixed> $property
	 * @param string|null $schemaType
	 */
	private function applyNumericConstraints(
		array &$attrs,
		array $property,
		?string $schemaType
	): void {
		if ( isset( $property['minimum'] ) && is_numeric( $property['minimum'] ) && !isset( $attrs['min'] ) ) {
			$attrs['min'] = (string)$property['minimum'];
		}
		if ( isset( $property['maximum'] ) && is_numeric( $property['maximum'] ) && !isset( $attrs['max'] ) ) {
			$attrs['max'] = (string)$property['maximum'];
		}
		if ( isset( $property['multipleOf'] ) && is_numeric( $property['multipleOf'] ) && !isset( $attrs['step'] ) ) {
			$attrs['step'] = (string)$property['multipleOf'];
		} elseif ( $schemaType === 'integer' && !isset( $attrs['step'] ) ) {
			$attrs['step'] = '1';
		}
	}

	/**
	 * Extract HTML/FlexForm attributes from both legacy top-level keys and x-flexform.
	 * Only scalar stringifiable values are kept; x-flexform takes precedence.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return array<string, string>
	 */
	private function extractHtmlAttributes( array $property ): array {
		$attrs = [];

		// Legacy top-level attributes (excluding JSON Schema keywords)
		foreach ( $property as $key => $value ) {
			$key = (string)$key;
			if ( in_array( $key, self::SCHEMA_ONLY_KEYS, true ) ) {
				continue;
			}
			$strVal = $this->stringifyAttributeValue( $key, $value );
			if ( $strVal !== null ) {
				$attrs[$key] = $strVal;
			}
		}

		// Modern x-flexform namespace attributes (overrides legacy)
		if ( isset( $property['x-flexform'] ) && is_array( $property['x-flexform'] ) ) {
			foreach ( $property['x-flexform'] as $key => $value ) {
				$key = (string)$key;
				if ( in_array( $key, self::SCHEMA_ONLY_KEYS, true ) ) {
					continue;
				}
				$strVal = $this->stringifyAttributeValue( $key, $value );
				if ( $strVal !== null ) {
					$attrs[$key] = $strVal;
				}
			}
		}

		return $attrs;
	}

	/**
	 * Convert a scalar attribute value into a string suitable for FlexForm tags.
	 *
	 * @param string $key
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	private function stringifyAttributeValue( string $key, mixed $value ): ?string {
		if ( is_bool( $value ) ) {
			if ( $value === false ) {
				return null;
			}
			// FlexForm expects e.g. required="required", multiple="multiple", allowtags="allowtags"
			return $key;
		}
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			return (string)$value;
		}
		return null;
	}

	/**
	 * Read an option from x-flexform first, then fall back to legacy top-level property key.
	 *
	 * @param array<string, mixed> $property
	 * @param string $key
	 *
	 * @return mixed
	 */
	private function getFlexFormOption( array $property, string $key ): mixed {
		if (
			isset( $property['x-flexform'] )
			&& is_array( $property['x-flexform'] )
			&& array_key_exists( $key, $property['x-flexform'] )
		) {
			return $property['x-flexform'][$key];
		}
		if ( array_key_exists( $key, $property ) ) {
			return $property[$key];
		}
		return null;
	}

	/**
	 * Resolve normalized htmlElement if explicitly specified.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return string|null
	 */
	private function getHtmlElement( array $property ): ?string {
		$val = $this->getFlexFormOption( $property, 'htmlElement' );
		if ( !is_string( $val ) || trim( $val ) === '' ) {
			return null;
		}
		return strtolower( trim( $val ) );
	}

	/**
	 * Normalize JSON Schema "type" (supports both string and nullable union arrays like ["string", "null"]).
	 *
	 * @param mixed $type
	 *
	 * @return string|null
	 */
	private function normalizeType( mixed $type ): ?string {
		if ( is_string( $type ) ) {
			return strtolower( $type );
		}
		if ( is_array( $type ) ) {
			foreach ( $type as $candidate ) {
				if ( is_string( $candidate ) && strtolower( $candidate ) !== 'null' ) {
					return strtolower( $candidate );
				}
			}
		}
		return null;
	}

	/**
	 * Check whether a property defines selectable options via enum or oneOf.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return bool
	 */
	private function hasOptions( array $property ): bool {
		if ( isset( $property['enum'] ) && is_array( $property['enum'] ) && $property['enum'] !== [] ) {
			return true;
		}
		if ( isset( $property['oneOf'] ) && is_array( $property['oneOf'] ) && $property['oneOf'] !== [] ) {
			foreach ( $property['oneOf'] as $item ) {
				if ( is_array( $item ) && array_key_exists( 'const', $item ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Extract normalized [ ['value' => ..., 'label' => ...], ... ] from enum or oneOf.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	private function extractOptions( array $property ): array {
		$options = [];

		if ( isset( $property['oneOf'] ) && is_array( $property['oneOf'] ) ) {
			foreach ( $property['oneOf'] as $entry ) {
				if ( !is_array( $entry ) || !array_key_exists( 'const', $entry ) ) {
					continue;
				}
				$val = $this->stringifyScalar( $entry['const'] );
				if ( $val === null ) {
					continue;
				}
				$label = $this->getStringOrNull( $entry['title'] ?? null ) ?? $val;
				$options[] = [
					'value' => $val,
					'label' => $label,
				];
			}
			if ( $options !== [] ) {
				return $options;
			}
		}

		if ( isset( $property['enum'] ) && is_array( $property['enum'] ) ) {
			foreach ( $property['enum'] as $entry ) {
				$val = $this->stringifyScalar( $entry );
				if ( $val === null ) {
					continue;
				}
				$options[] = [
					'value' => $val,
					'label' => $val,
				];
			}
		}

		return $options;
	}

	/**
	 * Build FormNode::option() list marking any default values as selected.
	 *
	 * @param array<int, array{value: string, label: string}> $options
	 * @param array<int, string|null> $defaults
	 *
	 * @return FormNode[]
	 */
	private function buildOptionNodes( array $options, array $defaults ): array {
		$nodes = [];
		foreach ( $options as $opt ) {
			$optAttrs = [];
			if ( in_array( $opt['value'], $defaults, true ) ) {
				$optAttrs['selected'] = 'selected';
			}
			$nodes[] = FormNode::option( $opt['value'], $opt['label'], $optAttrs );
		}
		return $nodes;
	}

	/**
	 * Extract default values as a list of strings (supports scalar or array defaults).
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return array<int, string>
	 */
	private function extractDefaultList( array $property ): array {
		$raw = $property['const'] ?? $property['default'] ?? null;
		if ( is_array( $raw ) ) {
			$result = [];
			foreach ( $raw as $item ) {
				$val = $this->stringifyScalar( $item );
				if ( $val !== null ) {
					$result[] = $val;
				}
			}
			return $result;
		}
		$single = $this->stringifyScalar( $raw );
		return $single !== null ? [ $single ] : [];
	}

	/**
	 * Collect all "for" targets of explicit sibling htmlElement="label" entries.
	 *
	 * @param array<string, mixed> $properties
	 *
	 * @return array<string, bool>
	 */
	private function collectExplicitLabelTargets( array $properties ): array {
		$targets = [];
		foreach ( $properties as $prop ) {
			if ( !is_array( $prop ) ) {
				continue;
			}
			if ( $this->getHtmlElement( $prop ) === 'label' ) {
				$for = $this->getFlexFormOption( $prop, 'for' );
				if ( is_string( $for ) && $for !== '' ) {
					$targets[$for] = true;
				}
			}
		}
		return $targets;
	}

	/**
	 * Generate a unique HTML id attribute from a field name.
	 *
	 * @param string $base
	 *
	 * @return string
	 */
	private function generateUniqueId( string $base ): string {
		$sanitized = preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $base );
		$sanitized = trim( (string)$sanitized, '-' );
		if ( $sanitized === '' ) {
			$sanitized = 'field';
		}
		$candidate = 'ff-json-' . $sanitized;

		if ( !isset( $this->usedIds[$candidate] ) ) {
			$this->usedIds[$candidate] = 1;
			return $candidate;
		}

		$this->usedIds[$candidate]++;
		return $candidate . '-' . $this->usedIds[$candidate];
	}

	/**
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	private function getStringOrNull( mixed $value ): ?string {
		return is_string( $value ) ? $value : null;
	}

	/**
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	private function stringifyScalar( mixed $value ): ?string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string)$value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return null;
	}
}
