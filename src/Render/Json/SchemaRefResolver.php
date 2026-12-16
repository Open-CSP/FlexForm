<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : SchemaRefResolver.php
 * Description : Resolves local JSON Pointer $ref targets in a JSON Schema with cycle detection.
 */

namespace FlexForm\Render\Json;

class SchemaRefResolver {

	/**
	 * Resolve a local JSON Pointer $ref (e.g. "#/$defs/Address" or "#/definitions/Item").
	 *
	 * @param array<string, mixed> $schema
	 * @param array<string, mixed> $rootSchema
	 * @param array<string, bool> $visitedRefs
	 *
	 * @return array<string, mixed>
	 * @throws JsonSchemaException
	 */
	public function resolve( array $schema, array $rootSchema, array $visitedRefs = [] ): array {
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
		$current = $rootSchema;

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

		$target = $this->resolve( $current, $rootSchema, $visitedRefs );

		// Draft 2020-12 allows sibling keywords next to $ref to override target properties
		$overrides = $schema;
		unset( $overrides['$ref'] );

		return array_replace_recursive( $target, $overrides );
	}
}
