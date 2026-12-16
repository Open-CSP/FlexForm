<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : InitialDataBinder.php
 * Description : Binds initial JSON data values (json-data) to JSON Schema properties and FlexForm instances.
 */

namespace FlexForm\Render\Json;

class InitialDataBinder {

	/**
	 * Bind existing instance rows JSON into <_instance default-content="...">.
	 * Unwraps FlexForm's { "<template>": [ ... ] } envelope when present so wsInstance.js
	 * iterates over individual row objects cleanly.
	 *
	 * @param array<string, string> &$instanceAttrs
	 * @param mixed $initialData
	 */
	public function bindInstanceDefaultContent( array &$instanceAttrs, mixed $initialData ): void {
		if ( isset( $instanceAttrs['default-content'] ) || !is_array( $initialData ) || $initialData === [] ) {
			return;
		}

		$rows = $initialData;
		$template = $instanceAttrs['template'] ?? '';
		if (
			$template !== ''
			&& array_key_exists( $template, $rows )
			&& is_array( $rows[$template] )
		) {
			$rows = $rows[$template];
		}

		if ( !is_array( $rows ) || $rows === [] ) {
			return;
		}

		// Keep default \/ escaping so PlainInstanceRenderer's recursiveTagParse won't auto-link URLs
		$encoded = json_encode( array_values( $rows ), JSON_UNESCAPED_UNICODE );
		if ( is_string( $encoded ) ) {
			$instanceAttrs['default-content'] = $encoded;
		}
	}

	/**
	 * Look up initial data for a property in the parent data array.
	 *
	 * @param array<string, mixed> $parentData
	 * @param string $propName
	 * @param string|null $explicitName
	 *
	 * @return array{0: bool, 1: mixed}
	 */
	public function lookupPropertyData(
		array $parentData,
		string $propName,
		?string $explicitName
	): array {
		if ( $parentData === [] ) {
			return [ false, null ];
		}

		$candidates = [ $propName ];
		if ( $explicitName !== null && $explicitName !== '' ) {
			$candidates[] = rtrim( $explicitName, '[]' );
		}
		if ( str_contains( $propName, '_' ) ) {
			$candidates[] = str_replace( '_', ' ', $propName );
		}

		foreach ( $candidates as $key ) {
			if ( array_key_exists( $key, $parentData ) ) {
				return [ true, $parentData[$key] ];
			}
		}

		return [ false, null ];
	}

	/**
	 * Resolve scalar value for a field, preferring const -> initial data -> default.
	 *
	 * @param array<string, mixed> $property
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return string|null
	 */
	public function resolveScalarValue(
		array $property,
		mixed $initialValue,
		bool $hasInitialValue
	): ?string {
		if ( array_key_exists( 'const', $property ) ) {
			return $this->stringifyScalar( $property['const'] );
		}
		if ( $hasInitialValue ) {
			return $this->stringifyInitialScalar( $initialValue );
		}
		return $this->stringifyScalar( $property['default'] ?? null );
	}

	/**
	 * Resolve list of selected string values from initial data or schema default.
	 *
	 * @param array<string, mixed> $property
	 * @param mixed $initialValue
	 * @param bool $hasInitialValue
	 *
	 * @return array<int, string>
	 */
	public function resolveListValues(
		array $property,
		mixed $initialValue,
		bool $hasInitialValue
	): array {
		$raw = $hasInitialValue ? $initialValue : ( $property['const'] ?? $property['default'] ?? null );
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
	 * Convert a single initial data value to string, unwrapping 1-element arrays
	 * (FlexForm saves select/checkbox inputs as single-element arrays).
	 *
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	public function stringifyInitialScalar( mixed $value ): ?string {
		if ( is_array( $value ) ) {
			if ( count( $value ) === 1 && array_is_list( $value ) ) {
				return $this->stringifyScalar( $value[0] );
			}
			return null;
		}
		return $this->stringifyScalar( $value );
	}

	/**
	 * Determine whether an initial value should check a boolean checkbox.
	 *
	 * @param mixed $initialValue
	 * @param string $expectedValue
	 *
	 * @return bool
	 */
	public function isTruthyCheckboxValue( mixed $initialValue, string $expectedValue ): bool {
		if ( is_array( $initialValue ) ) {
			foreach ( $initialValue as $item ) {
				if ( $this->isTruthyCheckboxValue( $item, $expectedValue ) ) {
					return true;
				}
			}
			return false;
		}
		if ( is_bool( $initialValue ) ) {
			return $initialValue;
		}
		$str = strtolower( trim( (string)$this->stringifyScalar( $initialValue ) ) );
		if ( $str === '' || $str === 'false' || $str === '0' || $str === 'no' ) {
			return false;
		}
		return $str === strtolower( $expectedValue )
			|| $str === 'true'
			|| $str === '1'
			|| $str === 'yes'
			|| $str === 'checked';
	}

	/**
	 * Convert a scalar JSON value into its string representation.
	 *
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	public function stringifyScalar( mixed $value ): ?string {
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
