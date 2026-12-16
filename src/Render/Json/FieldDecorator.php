<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : FieldDecorator.php
 * Description : Handles labels, descriptions, wrappers, default CSS classes, IDs, and show-on-select tracking.
 */

namespace FlexForm\Render\Json;

use FlexForm\Render\Json\Ast\FormNode;

class FieldDecorator {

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
	 * Whether the current parsed schema uses any FlexForm show-on-select attributes.
	 *
	 * @var bool
	 */
	private bool $hasShowOnSelect = false;

	/**
	 * @param FieldAttributeMapper $attributes
	 */
	public function __construct( private FieldAttributeMapper $attributes ) {
	}

	/**
	 * Reset per-parse state and load optional root x-flexform.defaults.
	 *
	 * @param array<string, mixed> $formDefaults
	 */
	public function reset( array $formDefaults = [] ): void {
		$this->formDefaults = $formDefaults;
		$this->usedIds = [];
		$this->hasShowOnSelect = false;
	}

	/**
	 * Record that the schema uses FlexForm's show-on-select feature.
	 */
	public function markShowOnSelect(): void {
		$this->hasShowOnSelect = true;
	}

	/**
	 * @return bool
	 */
	public function usesShowOnSelect(): bool {
		return $this->hasShowOnSelect;
	}

	/**
	 * Attach automatic <label>, optional opt-in description element, optional wrapper,
	 * show-on-select target attributes, and legacy <br>.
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
	public function wrapFieldWithLabelAndHelp(
		FormNode $control,
		string $fieldName,
		array $property,
		bool $insideInstance,
		bool $suppressAutoLabel,
		bool $labelAfterControl = false
	): array {
		$title = $this->attributes->getStringOrNull( $property['title'] ?? null );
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

		$sosTargetAttrs = $this->extractShowOnSelectTargetAttrs( $property );
		$result = $this->applyOptionalWrapper( $nodes, $property, true, $sosTargetAttrs );

		if ( $this->attributes->getFlexFormOption( $property, 'behaviour' ) === 'break' ) {
			$result[] = FormNode::lineBreak();
		}

		return $result;
	}

	/**
	 * Extract FlexForm show-on-select target attributes (data-wssos-value / data-wssos-type).
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return array<string, string>
	 */
	public function extractShowOnSelectTargetAttrs( array $property ): array {
		$attrs = [];
		$trigger = $this->attributes->getFlexFormOption( $property, 'show-on-select-trigger' )
			?? $this->attributes->getFlexFormOption( $property, 'data-wssos-value' );
		if ( is_string( $trigger ) && $trigger !== '' ) {
			$attrs['data-wssos-value'] = $trigger;
			$this->hasShowOnSelect = true;
		}

		$type = $this->attributes->getFlexFormOption( $property, 'show-on-select-type' )
			?? $this->attributes->getFlexFormOption( $property, 'data-wssos-type' );
		if ( is_string( $type ) && $type !== '' ) {
			$attrs['data-wssos-type'] = $type;
			$this->hasShowOnSelect = true;
		}

		return $attrs;
	}

	/**
	 * Apply scalar show-on-select attribute (data-wssos-show) on non-option controls.
	 *
	 * @param array<string, string> &$attrs
	 * @param array<string, mixed> $property
	 */
	public function applyScalarShowOnSelect( array &$attrs, array $property ): void {
		$sos = $this->attributes->getFlexFormOption( $property, 'show-on-select' );
		if ( is_string( $sos ) && $sos !== '' ) {
			$attrs['data-wssos-show'] = $sos;
			$this->hasShowOnSelect = true;
		}
	}

	/**
	 * Build FormNode::option() list marking any default/initial values as selected
	 * and forwarding per-option show-on-select attributes.
	 *
	 * @param array<int, array{value: string, label: string, showOnSelect: ?string}> $options
	 * @param array<int, string|null> $selectedValues
	 *
	 * @return FormNode[]
	 */
	public function buildOptionNodes( array $options, array $selectedValues ): array {
		$nodes = [];
		foreach ( $options as $opt ) {
			$optAttrs = [];
			if ( in_array( $opt['value'], $selectedValues, true ) ) {
				$optAttrs['selected'] = 'selected';
			}
			if ( $opt['showOnSelect'] !== null ) {
				$optAttrs['show-on-select'] = $opt['showOnSelect'];
				$this->hasShowOnSelect = true;
			}
			$nodes[] = FormNode::option( $opt['value'], $opt['label'], $optAttrs );
		}
		return $nodes;
	}

	/**
	 * Determine whether a description element should be rendered for this property.
	 * Standard JSON Schema "description" is treated as metadata only unless opted in via x-flexform.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return bool
	 */
	public function shouldRenderDescription( array $property ): bool {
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
		$customText = $this->attributes->getFlexFormOption( $property, 'descriptionText' );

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
	public function buildDescriptionNode( array $property, ?string $descId ): ?FormNode {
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
	 * Wrap $nodes in a container tag when wrapperTag/wrapperClass is configured
	 * or when extra wrapper attributes (such as data-wssos-value) must be attached.
	 *
	 * @param FormNode[] $nodes
	 * @param array<string, mixed> $property
	 * @param bool $allowFormDefaults Whether to inherit root x-flexform.defaults wrapper settings
	 * @param array<string, string> $extraAttrs Additional attributes for the wrapper (forces div if non-empty)
	 *
	 * @return FormNode[]
	 */
	public function applyOptionalWrapper(
		array $nodes,
		array $property,
		bool $allowFormDefaults,
		array $extraAttrs = []
	): array {
		$spec = $this->resolveWrapperSpec( $property, 'wrapperTag', 'wrapperClass', $allowFormDefaults );
		if ( $spec === null ) {
			if ( $extraAttrs === [] ) {
				return $nodes;
			}
			return [ FormNode::container( 'div', $extraAttrs, $nodes ) ];
		}
		$mergedAttrs = array_merge( $spec['attrs'], $extraAttrs );
		return [ FormNode::container( $spec['tag'], $mergedAttrs, $nodes ) ];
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
	public function resolveWrapperSpec(
		array $property,
		string $tagKey,
		string $classKey,
		bool $allowFormDefaults
	): ?array {
		$rawTag = $allowFormDefaults
			? $this->getOptionWithDefault( $property, $tagKey )
			: $this->attributes->getFlexFormOption( $property, $tagKey );
		$rawClass = $allowFormDefaults
			? $this->getOptionWithDefault( $property, $classKey )
			: $this->attributes->getFlexFormOption( $property, $classKey );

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
	public function applyDefaultClass(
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
	public function getOptionWithDefault( array $property, string $key ): mixed {
		$val = $this->attributes->getFlexFormOption( $property, $key );
		if ( $val !== null ) {
			return $val;
		}
		if ( array_key_exists( $key, $this->formDefaults ) ) {
			return $this->formDefaults[$key];
		}
		return null;
	}

	/**
	 * Generate a unique HTML id attribute from a field name.
	 *
	 * @param string $base
	 *
	 * @return string
	 */
	public function generateUniqueId( string $base ): string {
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
	 * Resolve description text from x-flexform.descriptionText or standard schema description.
	 *
	 * @param array<string, mixed> $property
	 *
	 * @return string|null
	 */
	private function resolveDescriptionText( array $property ): ?string {
		$custom = $this->attributes->getFlexFormOption( $property, 'descriptionText' );
		if ( is_string( $custom ) && $custom !== '' ) {
			return $custom;
		}
		return $this->attributes->getStringOrNull( $property['description'] ?? null );
	}
}
