<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : FieldAttributeMapper.php
 * Description : Maps JSON Schema keywords and x-flexform options to HTML/FlexForm attributes and option lists.
 */

namespace FlexForm\Render\Json;

class FieldAttributeMapper {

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
		'show-on-select',
		'show-on-select-trigger',
		'show-on-select-type',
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
	 * @param InitialDataBinder $dataBinder
	 */
	public function __construct( private InitialDataBinder $dataBinder ) {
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
	public function resolveInputType(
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
	public function applyCommonFieldAttributes(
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
	public function applyStringConstraints( array &$attrs, array $property ): void {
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
	public function applyNumericConstraints(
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
	public function extractHtmlAttributes( array $property ): array {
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
	 * Read an option from x-flexform first, then fall back to legacy top-level property key.
	 *
	 * @param array<string, mixed> $property
	 * @param string $key
	 *
	 * @return mixed
	 */
	public function getFlexFormOption( array $property, string $key ): mixed {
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
	public function getHtmlElement( array $property ): ?string {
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
	public function normalizeType( mixed $type ): ?string {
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
	public function hasOptions( array $property ): bool {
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
	 * Extract normalized options including optional per-option show-on-select target.
	 *
	 * @param array<string, mixed> $optionSource Property or items schema holding enum/oneOf
	 * @param array<string, mixed>|null $parentProperty Optional parent property holding show-on-select map
	 *
	 * @return array<int, array{value: string, label: string, showOnSelect: ?string}>
	 */
	public function extractOptions( array $optionSource, ?array $parentProperty = null ): array {
		$options = [];
		$sosMap = $this->getFlexFormOption( $parentProperty ?? $optionSource, 'show-on-select' );
		if ( !is_array( $sosMap ) ) {
			$sosMap = [];
		}

		if ( isset( $optionSource['oneOf'] ) && is_array( $optionSource['oneOf'] ) ) {
			foreach ( $optionSource['oneOf'] as $entry ) {
				if ( !is_array( $entry ) || !array_key_exists( 'const', $entry ) ) {
					continue;
				}
				$val = $this->dataBinder->stringifyScalar( $entry['const'] );
				if ( $val === null ) {
					continue;
				}
				$label = $this->getStringOrNull( $entry['title'] ?? null ) ?? $val;
				$entrySos = $this->getFlexFormOption( $entry, 'show-on-select' );
				$showOnSelect = is_string( $entrySos ) && $entrySos !== ''
					? $entrySos
					: ( isset( $sosMap[$val] ) && is_string( $sosMap[$val] ) ? $sosMap[$val] : null );
				$options[] = [
					'value' => $val,
					'label' => $label,
					'showOnSelect' => $showOnSelect,
				];
			}
			if ( $options !== [] ) {
				return $options;
			}
		}

		if ( isset( $optionSource['enum'] ) && is_array( $optionSource['enum'] ) ) {
			foreach ( $optionSource['enum'] as $entry ) {
				$val = $this->dataBinder->stringifyScalar( $entry );
				if ( $val === null ) {
					continue;
				}
				$showOnSelect = isset( $sosMap[$val] ) && is_string( $sosMap[$val] ) ? $sosMap[$val] : null;
				$options[] = [
					'value' => $val,
					'label' => $val,
					'showOnSelect' => $showOnSelect,
				];
			}
		}

		return $options;
	}

	/**
	 * Collect all "for" targets of explicit sibling htmlElement="label" entries.
	 *
	 * @param array<string, mixed> $properties
	 *
	 * @return array<string, bool>
	 */
	public function collectExplicitLabelTargets( array $properties ): array {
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
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	public function getStringOrNull( mixed $value ): ?string {
		return is_string( $value ) ? $value : null;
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
}
