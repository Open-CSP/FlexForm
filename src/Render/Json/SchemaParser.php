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

	private SchemaRefResolver $refResolver;
	private InitialDataBinder $dataBinder;
	private FieldAttributeMapper $attributes;
	private FieldDecorator $decorator;
	private FieldNodeBuilder $fieldBuilder;

	/**
	 * @var array<string, mixed>
	 */
	private array $rootSchema = [];

	/**
	 * @param SchemaRefResolver|null $refResolver
	 * @param InitialDataBinder|null $dataBinder
	 * @param FieldAttributeMapper|null $attributes
	 * @param FieldDecorator|null $decorator
	 * @param FieldNodeBuilder|null $fieldBuilder
	 */
	public function __construct(
		?SchemaRefResolver $refResolver = null,
		?InitialDataBinder $dataBinder = null,
		?FieldAttributeMapper $attributes = null,
		?FieldDecorator $decorator = null,
		?FieldNodeBuilder $fieldBuilder = null
	) {
		$this->refResolver = $refResolver ?? new SchemaRefResolver();
		$this->dataBinder = $dataBinder ?? new InitialDataBinder();
		$this->attributes = $attributes ?? new FieldAttributeMapper( $this->dataBinder );
		$this->decorator = $decorator ?? new FieldDecorator( $this->attributes );
		$this->fieldBuilder = $fieldBuilder ?? new FieldNodeBuilder(
			$this->attributes,
			$this->dataBinder,
			$this->decorator
		);
	}

	/**
	 * @return bool
	 */
	public function usesShowOnSelect(): bool {
		return $this->decorator->usesShowOnSelect();
	}

	/**
	 * Parse a decoded JSON Schema array into a list of FormNode AST elements,
	 * optionally pre-populated with existing JSON data.
	 *
	 * @param array<string, mixed> $schema
	 * @param array<string, mixed> $initialData Optional existing data for edit-mode pre-population
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	public function parse( array $schema, array $initialData = [] ): array {
		$this->rootSchema = $schema;
		$this->decorator->reset();

		$resolved = $this->refResolver->resolve( $schema, $this->rootSchema );

		if (
			isset( $resolved['x-flexform']['defaults'] )
			&& is_array( $resolved['x-flexform']['defaults'] )
		) {
			$this->decorator->reset( $resolved['x-flexform']['defaults'] );
		}

		if ( !isset( $resolved['type'] ) && !isset( $resolved['properties'] ) ) {
			throw new JsonSchemaException(
				'No type or properties defined in JSON schema.',
				'flexform-error-json-schema-invalid',
				[ 'Missing root "type" or "properties".' ]
			);
		}

		$rootType = $this->attributes->normalizeType( $resolved['type'] ?? 'object' );

		if ( $rootType === 'object' ) {
			if ( !isset( $resolved['properties'] ) || !is_array( $resolved['properties'] ) ) {
				$title = isset( $resolved['title'] ) && is_string( $resolved['title'] ) ? $resolved['title'] : 'root';
				throw new JsonSchemaException(
					'No properties defined for object ' . $title,
					'flexform-error-json-schema-invalid',
					[ 'No properties defined for object ' . $title ]
				);
			}
			return $this->parseObjectProperties( $resolved, '', false, 0, $initialData );
		}

		if ( $rootType === 'array' ) {
			$rootName = (string)( $this->attributes->getFlexFormOption( $resolved, 'name' ) ?? 'items' );
			$hasData = $initialData !== [];
			return $this->parseArrayProperty( $rootName, $resolved, false, false, 0, $initialData, $hasData );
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
	 * @param array<string, mixed> $objectData
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseObjectProperties(
		array $objectSchema,
		string $namePrefix,
		bool $insideInstance,
		int $depth,
		array $objectData = []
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
		$explicitLabelTargets = $this->attributes->collectExplicitLabelTargets( $properties );

		$nodes = [];

		foreach ( $properties as $propName => $rawProperty ) {
			if ( !is_array( $rawProperty ) ) {
				continue;
			}

			$propName = (string)$propName;
			$property = $this->refResolver->resolve( $rawProperty, $this->rootSchema );
			$isRequired = in_array( $propName, $requiredList, true );

			$propNodes = $this->parseProperty(
				$propName,
				$property,
				$namePrefix,
				$isRequired,
				$insideInstance,
				$depth,
				$explicitLabelTargets,
				$objectData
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
	 * @param array<string, mixed> $parentData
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
		array $explicitLabelTargets,
		array $parentData
	): array {
		$htmlElement = $this->attributes->getHtmlElement( $property );
		$inputType = $this->attributes->getFlexFormOption( $property, 'inputType' );
		$schemaType = $this->attributes->normalizeType( $property['type'] ?? null );

		// 1. Explicit non-field / structural / action HTML elements
		if ( $htmlElement === 'label' ) {
			return $this->fieldBuilder->buildExplicitLabel( $property );
		}
		if ( $htmlElement === 'legend' ) {
			return $this->fieldBuilder->buildExplicitLegend( $property );
		}
		if ( $htmlElement === 'button' ) {
			return $this->fieldBuilder->buildExplicitButton( $propName, $property );
		}
		if ( $this->fieldBuilder->isActionTag( $htmlElement ) ) {
			return $this->fieldBuilder->buildActionTag( (string)$htmlElement, $property );
		}

		// Compute field name (explicit name overrides prefixing)
		$explicitName = $this->attributes->getFlexFormOption( $property, 'name' );
		if ( $explicitName !== null && $explicitName !== '' ) {
			$fieldName = (string)$explicitName;
		} elseif ( $namePrefix !== '' ) {
			$fieldName = $namePrefix . '[' . $propName . ']';
		} else {
			$fieldName = $propName;
		}

		// Resolve initial data for this property (by propName, explicit name, or space-converted key)
		[ $hasInitialValue, $initialValue ] = $this->dataBinder->lookupPropertyData(
			$parentData,
			$propName,
			is_string( $explicitName ) ? $explicitName : null
		);

		// 2. Legacy object-as-instance (htmlElement: "instance" or "_instance")
		if ( $htmlElement === 'instance' || $htmlElement === '_instance' ) {
			return $this->parseObjectAsInstance(
				$fieldName,
				$propName,
				$property,
				$depth,
				$hasInitialValue ? $initialValue : null
			);
		}

		// 3. Explicit fieldset or nested object
		if ( $htmlElement === 'fieldset' || $schemaType === 'object' || isset( $property['properties'] ) ) {
			return $this->parseNestedObject(
				$propName,
				$fieldName,
				$property,
				$namePrefix,
				$insideInstance,
				$depth,
				$parentData,
				$hasInitialValue ? $initialValue : null
			);
		}

		// 4. JSON Schema array type
		if ( $schemaType === 'array' ) {
			return $this->parseArrayProperty(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$depth,
				$initialValue,
				$hasInitialValue
			);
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
			|| $this->attributes->getFlexFormOption( $property, 'showLabel' ) === false;

		// 6. Radio group (explicit inputType="radio" with enum/oneOf)
		if ( $inputType === 'radio' && $this->attributes->hasOptions( $property ) ) {
			return $this->fieldBuilder->buildRadioGroup(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel,
				$initialValue,
				$hasInitialValue
			);
		}

		// 7. Token field (explicit htmlElement="_token" or inputType="token")
		if ( $htmlElement === '_token' || $inputType === 'token' ) {
			return $this->fieldBuilder->buildTokenField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel,
				$initialValue,
				$hasInitialValue
			);
		}

		// 8. Select dropdown (explicit htmlElement="select" or enum/oneOf without radio/token)
		if ( $htmlElement === 'select' || $this->attributes->hasOptions( $property ) ) {
			return $this->fieldBuilder->buildSelectField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel,
				$initialValue,
				$hasInitialValue
			);
		}

		// 9. Textarea
		if ( $htmlElement === 'textarea' || $inputType === 'textarea' ) {
			return $this->fieldBuilder->buildTextareaField(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel,
				$initialValue,
				$hasInitialValue
			);
		}

		// 10. Boolean -> checkbox (unless overridden by an explicit non-checkbox inputType)
		if ( $schemaType === 'boolean' && ( $inputType === null || $inputType === 'checkbox' ) ) {
			return $this->fieldBuilder->buildBooleanCheckbox(
				$fieldName,
				$property,
				$isRequired,
				$insideInstance,
				$suppressAutoLabel,
				$initialValue,
				$hasInitialValue
			);
		}

		// 11. Standard HTML5 / FlexForm <input>
		return $this->fieldBuilder->buildScalarInput(
			$fieldName,
			$property,
			$schemaType,
			is_string( $inputType ) ? $inputType : null,
			$isRequired,
			$insideInstance,
			$suppressAutoLabel,
			$initialValue,
			$hasInitialValue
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
	 * @param array<string, mixed> $parentData
	 * @param mixed $nestedData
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
		int $depth,
		array $parentData,
		mixed $nestedData
	): array {
		$htmlElement = $this->attributes->getHtmlElement( $property );

		// Legacy single-form wrapper: top-level "form" object with no explicit htmlElement/title
		if (
			$depth === 0
			&& $propName === 'form'
			&& $htmlElement === null
			&& !isset( $property['title'] )
		) {
			$childData = is_array( $nestedData ) ? $nestedData : $parentData;
			return $this->parseObjectProperties( $property, $parentPrefix, $insideInstance, $depth + 1, $childData );
		}

		// Pure grouping fieldset (or flatten: true) keeps the parent's field name prefix and data scope
		$flatten = $htmlElement === 'fieldset' || $this->attributes->getFlexFormOption( $property, 'flatten' ) === true;
		$childPrefix = ( $flatten || $insideInstance ) ? $parentPrefix : $fieldName;
		$childData = ( $flatten || $insideInstance )
			? $parentData
			: ( is_array( $nestedData ) ? $nestedData : [] );

		$children = [];

		$legendText = $this->attributes->getStringOrNull( $property['title'] ?? null );
		if ( $legendText === null && $htmlElement !== 'fieldset' ) {
			$legendText = $propName;
		}
		if ( $legendText !== null && $legendText !== '' ) {
			$legendAttrs = [];
			$legendClass = $this->decorator->getOptionWithDefault( $property, 'legendClass' );
			if ( is_string( $legendClass ) && $legendClass !== '' ) {
				$legendAttrs['class'] = $legendClass;
			}
			$children[] = FormNode::legend( $legendText, $legendAttrs );
		}

		$descNode = $this->decorator->buildDescriptionNode( $property, null );
		if ( $descNode !== null ) {
			$children[] = $descNode;
		}

		$innerNodes = $this->parseObjectProperties( $property, $childPrefix, $insideInstance, $depth + 1, $childData );
		foreach ( $innerNodes as $innerNode ) {
			$children[] = $innerNode;
		}

		$fieldsetAttrs = $this->attributes->extractHtmlAttributes( $property );
		$this->decorator->applyDefaultClass( $fieldsetAttrs, 'fieldsetClass' );
		$sosTargetAttrs = $this->decorator->extractShowOnSelectTargetAttrs( $property );
		foreach ( $sosTargetAttrs as $k => $v ) {
			$fieldsetAttrs[$k] = $v;
		}

		$fieldsetNode = FormNode::fieldset( $fieldsetAttrs, $children );

		return $this->decorator->applyOptionalWrapper( [ $fieldsetNode ], $property, false );
	}

	/**
	 * Parse a legacy object with htmlElement="instance" / "_instance".
	 *
	 * @param string $fieldName
	 * @param string $propName
	 * @param array<string, mixed> $property
	 * @param int $depth
	 * @param mixed $initialInstanceData
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseObjectAsInstance(
		string $fieldName,
		string $propName,
		array $property,
		int $depth,
		mixed $initialInstanceData
	): array {
		$instanceAttrs = $this->attributes->extractHtmlAttributes( $property );
		if ( !isset( $instanceAttrs['name'] ) ) {
			$instanceAttrs['name'] = $fieldName;
		}
		if ( !isset( $instanceAttrs['format'] ) ) {
			$instanceAttrs['format'] = 'json';
		}
		if ( !isset( $instanceAttrs['template'] ) ) {
			$instanceAttrs['template'] = $propName;
		}

		$this->dataBinder->bindInstanceDefaultContent( $instanceAttrs, $initialInstanceData );

		$innerFields = $this->parseObjectProperties( $property, '', true, $depth + 1, [] );
		$instanceContent = $this->decorator->applyOptionalWrapper( $innerFields, $property, false );
		$instanceNode = FormNode::instance( $instanceAttrs, $instanceContent );

		$sosTargetAttrs = $this->decorator->extractShowOnSelectTargetAttrs( $property );
		if ( $sosTargetAttrs !== [] ) {
			return [ FormNode::container( 'div', $sosTargetAttrs, [ $instanceNode ] ) ];
		}

		return [ $instanceNode ];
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
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseArrayProperty(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		int $depth,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$itemsRaw = isset( $property['items'] ) && is_array( $property['items'] ) ? $property['items'] : [];
		$items = $itemsRaw !== [] ? $this->refResolver->resolve( $itemsRaw, $this->rootSchema ) : [];
		$itemType = $this->attributes->normalizeType( $items['type'] ?? null );

		// Array of objects -> FlexForm <_instance>
		if ( $itemType === 'object' || isset( $items['properties'] ) ) {
			return $this->parseArrayOfObjects(
				$fieldName,
				$property,
				$items,
				$depth,
				$initialValue,
				$hasInitialValue
			);
		}

		$htmlElement = $this->attributes->getHtmlElement( $property );
		$inputType = $this->attributes->getFlexFormOption( $property, 'inputType' );
		$suppressAutoLabel = $this->attributes->getFlexFormOption( $property, 'showLabel' ) === false;
		$defaultValues = $this->dataBinder->resolveListValues( $property, $initialValue, $hasInitialValue );

		// Array of enumerated scalars
		if ( $this->attributes->hasOptions( $items ) || $this->attributes->hasOptions( $property ) ) {
			$optionSource = $this->attributes->hasOptions( $items ) ? $items : $property;
			$options = $this->attributes->extractOptions( $optionSource, $property );

			if ( $inputType === 'checkbox' ) {
				return $this->fieldBuilder->buildCheckboxGroup(
					$fieldName,
					$property,
					$options,
					$defaultValues,
					$insideInstance,
					$suppressAutoLabel
				);
			}

			$attrs = $this->attributes->extractHtmlAttributes( $property );
			$attrs['name'] = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';
			$attrs['multiple'] = 'multiple';
			$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );

			$optionNodes = $this->decorator->buildOptionNodes( $options, $defaultValues );

			if ( $htmlElement === '_token' || $inputType === 'token' ) {
				$this->decorator->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
				return $this->decorator->wrapFieldWithLabelAndHelp(
					FormNode::token( $attrs, $optionNodes ),
					$fieldName,
					$property,
					$insideInstance,
					$suppressAutoLabel
				);
			}

			$this->decorator->applyDefaultClass( $attrs, 'selectClass' );
			return $this->decorator->wrapFieldWithLabelAndHelp(
				FormNode::select( $attrs, $optionNodes ),
				$fieldName,
				$property,
				$insideInstance,
				$suppressAutoLabel
			);
		}

		// Array of free-form scalars -> FlexForm <_token multiple="multiple" allowtags="allowtags">
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['name'] = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';
		$attrs['multiple'] = 'multiple';
		if ( $htmlElement !== 'select' && !isset( $attrs['allowtags'] ) ) {
			$attrs['allowtags'] = 'allowtags';
		}
		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$optionNodes = [];
		foreach ( $defaultValues as $val ) {
			if ( $val !== null && $val !== '' ) {
				$optionNodes[] = FormNode::option( $val, $val, [ 'selected' => 'selected' ] );
			}
		}

		if ( $htmlElement === 'select' ) {
			$this->decorator->applyDefaultClass( $attrs, 'selectClass' );
			$control = FormNode::select( $attrs, $optionNodes );
		} else {
			$this->decorator->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
			$control = FormNode::token( $attrs, $optionNodes );
		}

		return $this->decorator->wrapFieldWithLabelAndHelp(
			$control,
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Parse a JSON Schema array of objects into a FlexForm <_instance> node
	 * (optionally wrapped in a <fieldset> when a title is present).
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param array<string, mixed> $items
	 * @param int $depth
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 * @throws JsonSchemaException
	 */
	private function parseArrayOfObjects(
		string $fieldName,
		array $property,
		array $items,
		int $depth,
		mixed $initialValue,
		bool $hasInitialValue
	): array {
		$instanceAttrs = $this->attributes->extractHtmlAttributes( $property );
		if ( !isset( $instanceAttrs['name'] ) ) {
			$instanceAttrs['name'] = $fieldName;
		}
		if ( !isset( $instanceAttrs['format'] ) ) {
			$instanceAttrs['format'] = 'json';
		}
		if ( !isset( $instanceAttrs['template'] ) ) {
			$instanceAttrs['template'] = $fieldName;
		}

		if ( $hasInitialValue ) {
			$this->dataBinder->bindInstanceDefaultContent( $instanceAttrs, $initialValue );
		}

		$innerFields = $this->parseObjectProperties( $items, '', true, $depth + 1, [] );
		$instanceContent = $this->decorator->applyOptionalWrapper( $innerFields, $items, false );
		$instanceNode = FormNode::instance( $instanceAttrs, $instanceContent );

		$sosTargetAttrs = $this->decorator->extractShowOnSelectTargetAttrs( $property );
		$title = $this->attributes->getStringOrNull( $property['title'] ?? null );
		$showLabel = $this->attributes->getFlexFormOption( $property, 'showLabel' ) !== false;
		if ( $title !== null && $title !== '' && $showLabel ) {
			$legendAttrs = [];
			$legendClass = $this->decorator->getOptionWithDefault( $property, 'legendClass' );
			if ( is_string( $legendClass ) && $legendClass !== '' ) {
				$legendAttrs['class'] = $legendClass;
			}
			$fieldsetChildren = [ FormNode::legend( $title, $legendAttrs ) ];
			$descNode = $this->decorator->buildDescriptionNode( $property, null );
			if ( $descNode !== null ) {
				$fieldsetChildren[] = $descNode;
			}
			$fieldsetChildren[] = $instanceNode;

			$fieldsetAttrs = $sosTargetAttrs;
			$this->decorator->applyDefaultClass( $fieldsetAttrs, 'fieldsetClass' );
			$node = FormNode::fieldset( $fieldsetAttrs, $fieldsetChildren );
			return $this->decorator->applyOptionalWrapper( [ $node ], $property, false );
		}

		return $this->decorator->applyOptionalWrapper( [ $instanceNode ], $property, false, $sosTargetAttrs );
	}
}
