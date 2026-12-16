<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : FieldNodeBuilder.php
 * Description : Builds FormNode AST elements for scalar controls, choice groups, tokens, and explicit tags.
 */

namespace FlexForm\Render\Json;

use FlexForm\Render\Json\Ast\FormNode;

class FieldNodeBuilder {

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
	 * @param FieldAttributeMapper $attributes
	 * @param InitialDataBinder $dataBinder
	 * @param FieldDecorator $decorator
	 */
	public function __construct(
		private FieldAttributeMapper $attributes,
		private InitialDataBinder $dataBinder,
		private FieldDecorator $decorator
	) {
	}

	/**
	 * Check whether an explicit htmlElement is a FlexForm action tag (_edit, _create, etc.).
	 *
	 * @param string|null $htmlElement
	 *
	 * @return bool
	 */
	public function isActionTag( ?string $htmlElement ): bool {
		return $htmlElement !== null && in_array( $htmlElement, self::ACTION_TAGS, true );
	}

	/**
	 * Build a radio button group from enum / oneOf options.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildRadioGroup(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$options = $this->attributes->extractOptions( $property );
		$selectedVal = $this->dataBinder->resolveScalarValue( $property, $initialValue, $hasInitialValue );
		$selectedValues = $selectedVal !== null ? [ $selectedVal ] : [];

		$result = $this->buildChoiceGroup(
			'radio',
			$fieldName,
			$fieldName,
			'radioClass',
			$property,
			$options,
			$selectedValues,
			$isRequired,
			$insideInstance,
			$suppressAutoLabel
		);

		if ( $this->attributes->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}

		return $result;
	}

	/**
	 * Build a checkbox group for an array of enumerated values.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param array<int, array{value: string, label: string, showOnSelect: ?string}> $options
	 * @param array<int, string|null> $selectedValues
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	public function buildCheckboxGroup(
		string $fieldName,
		array $property,
		array $options,
		array $selectedValues,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$checkboxName = str_ends_with( $fieldName, '[]' ) ? $fieldName : $fieldName . '[]';

		return $this->buildChoiceGroup(
			'checkbox',
			$fieldName,
			$checkboxName,
			'checkboxClass',
			$property,
			$options,
			$selectedValues,
			false,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Build a FlexForm <_token> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildTokenField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->decorator->applyDefaultClass( $attrs, 'tokenClass', 'selectClass' );
		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$options = $this->attributes->extractOptions( $property );
		$selected = $this->dataBinder->resolveListValues( $property, $initialValue, $hasInitialValue );

		// Include any pre-populated values not yet in static enum options (e.g. allowtags or SMW query tokens)
		$existingValues = array_column( $options, 'value' );
		foreach ( $selected as $val ) {
			if ( $val !== null && $val !== '' && !in_array( $val, $existingValues, true ) ) {
				$options[] = [
					'value' => $val,
					'label' => $val,
					'showOnSelect' => null,
				];
				$existingValues[] = $val;
			}
		}

		$optionNodes = $this->decorator->buildOptionNodes( $options, $selected );

		return $this->decorator->wrapFieldWithLabelAndHelp(
			FormNode::token( $attrs, $optionNodes ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Build a <select> dropdown field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildSelectField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->decorator->applyDefaultClass( $attrs, 'selectClass' );
		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		$options = $this->attributes->extractOptions( $property );
		$selected = $this->dataBinder->resolveListValues( $property, $initialValue, $hasInitialValue );
		$optionNodes = $this->decorator->buildOptionNodes( $options, $selected );

		return $this->decorator->wrapFieldWithLabelAndHelp(
			FormNode::select( $attrs, $optionNodes ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Build a <textarea> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildTextareaField(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['name'] = $fieldName;
		$this->decorator->applyDefaultClass( $attrs, 'textareaClass', 'inputClass' );
		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );
		$this->attributes->applyStringConstraints( $attrs, $property );
		$this->decorator->applyScalarShowOnSelect( $attrs, $property );

		$defaultText = '';
		if ( $hasInitialValue ) {
			$val = $this->dataBinder->stringifyInitialScalar( $initialValue );
			if ( $val !== null ) {
				$defaultText = $val;
			}
			unset( $attrs['value'] );
		} elseif ( isset( $attrs['value'] ) ) {
			$defaultText = $attrs['value'];
			unset( $attrs['value'] );
		} else {
			$val = $this->dataBinder->stringifyScalar( $property['const'] ?? $property['default'] ?? null );
			if ( $val !== null ) {
				$defaultText = $val;
			}
		}

		return $this->decorator->wrapFieldWithLabelAndHelp(
			FormNode::textarea( $attrs, $defaultText ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Build a JSON Schema boolean property as a FlexForm checkbox input.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildBooleanCheckbox(
		string $fieldName,
		array $property,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['type'] = 'checkbox';
		$attrs['name'] = $fieldName;
		$this->decorator->applyDefaultClass( $attrs, 'checkboxClass' );
		if ( !isset( $attrs['value'] ) ) {
			$attrs['value'] = 'true';
		}
		if ( !isset( $attrs['default'] ) ) {
			$attrs['default'] = 'false';
		}

		if ( isset( $attrs['show-on-checked'] ) || isset( $attrs['show-on-unchecked'] ) ) {
			$this->decorator->markShowOnSelect();
		}

		if ( $hasInitialValue ) {
			if ( $this->dataBinder->isTruthyCheckboxValue( $initialValue, $attrs['value'] ) ) {
				$attrs['checked'] = 'checked';
			} else {
				unset( $attrs['checked'] );
			}
		} else {
			$defaultVal = $property['const'] ?? $property['default'] ?? null;
			if ( $defaultVal === true || $defaultVal === 'true' ) {
				$attrs['checked'] = 'checked';
			}
		}

		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );

		return $this->decorator->wrapFieldWithLabelAndHelp(
			FormNode::input( $attrs ),
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel,
			true
		);
	}

	/**
	 * Build a scalar <input> field.
	 *
	 * @param string $fieldName
	 * @param array<string, mixed> $property
	 * @param string|null $schemaType
	 * @param string|null $explicitInputType
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return FormNode[]
	 */
	public function buildScalarInput(
		string $fieldName,
		array $property,
		?string $schemaType,
		?string $explicitInputType,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel,
		mixed $initialValue = null,
		bool $hasInitialValue = false
	): array {
		$resolvedInputType = $this->attributes->resolveInputType( $schemaType, $explicitInputType, $property );
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$attrs['type'] = $resolvedInputType;

		// Submit/reset/button inputs don't need a forced name unless explicitly provided
		if ( !in_array( $resolvedInputType, [ 'submit', 'reset', 'button' ], true ) ) {
			$attrs['name'] = $fieldName;
		} elseif ( !isset( $attrs['name'] ) && $this->attributes->getFlexFormOption( $property, 'name' ) !== null ) {
			$attrs['name'] = (string)$this->attributes->getFlexFormOption( $property, 'name' );
		}

		if ( !in_array( $resolvedInputType, self::NON_LABELABLE_INPUT_TYPES, true ) ) {
			if ( $resolvedInputType === 'checkbox' ) {
				$this->decorator->applyDefaultClass( $attrs, 'checkboxClass' );
			} elseif ( $resolvedInputType === 'radio' ) {
				$this->decorator->applyDefaultClass( $attrs, 'radioClass' );
			} else {
				$this->decorator->applyDefaultClass( $attrs, 'inputClass' );
			}
		}

		$this->attributes->applyCommonFieldAttributes( $attrs, $property, $isRequired );
		$this->decorator->applyScalarShowOnSelect( $attrs, $property );

		if ( isset( $attrs['show-on-checked'] ) || isset( $attrs['show-on-unchecked'] ) ) {
			$this->decorator->markShowOnSelect();
		}

		$stringInputTypes = [ 'text', 'email', 'url', 'tel', 'password', 'search' ];
		if ( $schemaType === 'string' || in_array( $resolvedInputType, $stringInputTypes, true ) ) {
			$this->attributes->applyStringConstraints( $attrs, $property );
		}

		if (
			$schemaType === 'number'
			|| $schemaType === 'integer'
			|| in_array( $resolvedInputType, [ 'number', 'range' ], true )
		) {
			$this->attributes->applyNumericConstraints( $attrs, $property, $schemaType );
		}

		if ( !in_array( $resolvedInputType, [ 'submit', 'reset', 'button', 'file', 'image' ], true ) ) {
			if ( array_key_exists( 'const', $property ) ) {
				$constVal = $this->dataBinder->stringifyScalar( $property['const'] );
				if ( $constVal !== null ) {
					$attrs['value'] = $constVal;
				}
			} elseif ( $hasInitialValue ) {
				$boundVal = $this->dataBinder->stringifyInitialScalar( $initialValue );
				if ( $boundVal !== null ) {
					$attrs['value'] = $boundVal;
				}
			} elseif ( !isset( $attrs['value'] ) ) {
				$defaultVal = $this->dataBinder->stringifyScalar( $property['default'] ?? null );
				if ( $defaultVal !== null ) {
					$attrs['value'] = $defaultVal;
				}
			}
		}

		$inputNode = FormNode::input( $attrs );

		if ( in_array( $resolvedInputType, self::NON_LABELABLE_INPUT_TYPES, true ) ) {
			$sosTargetAttrs = $this->decorator->extractShowOnSelectTargetAttrs( $property );
			$result = $this->decorator->applyOptionalWrapper( [ $inputNode ], $property, false, $sosTargetAttrs );
			if ( $this->attributes->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
				$result[] = FormNode::lineBreak();
			}
			return $result;
		}

		return $this->decorator->wrapFieldWithLabelAndHelp(
			$inputNode,
			$fieldName,
			$property,
			$insideInstance,
			$suppressAutoLabel
		);
	}

	/**
	 * Build an explicit legacy htmlElement="label" entry.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	public function buildExplicitLabel( array $property ): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$text = $this->attributes->getStringOrNull(
			$this->attributes->getFlexFormOption( $property, 'text' )
			?? $property['label']
			?? $property['title']
			?? ''
		) ?? '';

		$result = [ FormNode::label( $attrs, $text ) ];
		if ( $this->attributes->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}
		return $result;
	}

	/**
	 * Build an explicit htmlElement="legend" entry.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	public function buildExplicitLegend( array $property ): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$text = $this->attributes->getStringOrNull(
			$this->attributes->getFlexFormOption( $property, 'text' )
			?? $property['title']
			?? ''
		) ?? '';

		return [ FormNode::legend( $text, $attrs ) ];
	}

	/**
	 * Build an explicit htmlElement="button" entry.
	 *
	 * @param string $propName
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	public function buildExplicitButton( string $propName, array $property ): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$inputType = $this->attributes->getFlexFormOption( $property, 'inputType' );
		if ( $inputType !== null && !isset( $attrs['type'] ) ) {
			$attrs['type'] = (string)$inputType;
		}
		$this->decorator->applyScalarShowOnSelect( $attrs, $property );
		$text = $this->attributes->getStringOrNull(
			$this->attributes->getFlexFormOption( $property, 'text' )
			?? $property['title']
			?? $property['value']
			?? $propName
		) ?? $propName;

		$result = [ FormNode::button( $attrs, $text ) ];
		if ( $this->attributes->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}
		return $result;
	}

	/**
	 * Build an explicit FlexForm action tag (_edit, _create, _createuser, _email).
	 *
	 * @param string $tagName
	 * @param array<string, mixed> $property
	 *
	 * @return FormNode[]
	 */
	public function buildActionTag( string $tagName, array $property ): array {
		$attrs = $this->attributes->extractHtmlAttributes( $property );
		$text = $this->attributes->getStringOrNull(
			$this->attributes->getFlexFormOption( $property, 'input' )
			?? $property['input']
			?? null
		);

		return [ new FormNode( $tagName, $attrs, $text, [], $text === null ) ];
	}

	/**
	 * Shared builder for radio and checkbox choice groups.
	 *
	 * @param string $inputType "radio" or "checkbox"
	 * @param string $idBase Base string for generating unique option IDs
	 * @param string $inputName HTML name attribute for each option input
	 * @param string $defaultClassKey Form defaults key ("radioClass" or "checkboxClass")
	 * @param array<string, mixed> $property
	 * @param array<int, array{value: string, label: string, showOnSelect: ?string}> $options
	 * @param array<int, string|null> $selectedValues
	 * @param bool $isRequired
	 * @param bool $insideInstance
	 * @param bool $suppressAutoLabel
	 *
	 * @return FormNode[]
	 */
	private function buildChoiceGroup(
		string $inputType,
		string $idBase,
		string $inputName,
		string $defaultClassKey,
		array $property,
		array $options,
		array $selectedValues,
		bool $isRequired,
		bool $insideInstance,
		bool $suppressAutoLabel
	): array {
		$baseAttrs = $this->attributes->extractHtmlAttributes( $property );
		unset( $baseAttrs['id'], $baseAttrs['value'], $baseAttrs['type'] );
		$this->decorator->applyDefaultClass( $baseAttrs, $defaultClassKey );

		$groupChildren = [];
		$title = $this->attributes->getStringOrNull( $property['title'] ?? null );
		if ( !$suppressAutoLabel && $title !== null && $title !== '' ) {
			$groupLabelAttrs = [];
			$labelClass = $this->decorator->getOptionWithDefault( $property, 'labelClass' );
			if ( is_string( $labelClass ) && $labelClass !== '' ) {
				$groupLabelAttrs['class'] = $labelClass;
			}
			$groupChildren[] = FormNode::label( $groupLabelAttrs, $title );
		}

		$optionLabelClass = $this->decorator->getOptionWithDefault( $property, 'optionLabelClass' );
		$optionWrapperSpec = $this->decorator->resolveWrapperSpec(
			$property,
			'optionWrapperTag',
			'optionWrapperClass',
			true
		);

		foreach ( $options as $opt ) {
			$itemAttrs = $baseAttrs;
			$itemAttrs['type'] = $inputType;
			$itemAttrs['name'] = $inputName;
			$itemAttrs['value'] = $opt['value'];

			if ( $isRequired ) {
				$itemAttrs['required'] = 'required';
			}
			if ( in_array( $opt['value'], $selectedValues, true ) ) {
				$itemAttrs['checked'] = 'checked';
			}
			if ( ( $property['readOnly'] ?? false ) === true ) {
				$itemAttrs['disabled'] = 'disabled';
			}
			if ( $opt['showOnSelect'] !== null ) {
				$itemAttrs['show-on-checked'] = $opt['showOnSelect'];
				$this->decorator->markShowOnSelect();
			}

			$labelAttrs = [];
			if ( is_string( $optionLabelClass ) && $optionLabelClass !== '' ) {
				$labelAttrs['class'] = $optionLabelClass;
			}
			if ( !$insideInstance ) {
				$itemId = $this->decorator->generateUniqueId( $idBase . '-' . $opt['value'] );
				$itemAttrs['id'] = $itemId;
				$labelAttrs['for'] = $itemId;
			}

			$pair = [
				FormNode::input( $itemAttrs ),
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

		$descNode = $this->decorator->buildDescriptionNode( $property, null );
		if ( $descNode !== null ) {
			$groupChildren[] = $descNode;
		}

		$sosTargetAttrs = $this->decorator->extractShowOnSelectTargetAttrs( $property );
		return $this->decorator->applyOptionalWrapper( $groupChildren, $property, true, $sosTargetAttrs );
	}
}
