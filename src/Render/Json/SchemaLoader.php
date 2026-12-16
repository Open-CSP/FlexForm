<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : SchemaLoader.php
 * Description : Loads and decodes a FlexForm JSON schema from string, wiki page/slot, or HTTP(S) URL.
 */

namespace FlexForm\Render\Json;

use FlexForm\FlexFormException;
use FlexForm\Processors\Content\Render;
use JsonException;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Parser;

class SchemaLoader {

	private const DEFAULT_HTTP_TIMEOUT = 10;

	/**
	 * @var callable|null fn(string $title, string $slot, ?Parser $parser): ?string
	 */
	private $titleFetcher;

	/**
	 * @var callable|null fn(string $url): ?string
	 */
	private $urlFetcher;

	/**
	 * @param callable|null $titleFetcher Optional custom fetcher for unit testing
	 * @param callable|null $urlFetcher Optional custom fetcher for unit testing
	 */
	public function __construct( ?callable $titleFetcher = null, ?callable $urlFetcher = null ) {
		$this->titleFetcher = $titleFetcher;
		$this->urlFetcher = $urlFetcher;
	}

	/**
	 * Load and decode a JSON schema from the specified source.
	 *
	 * @param string $source Raw JSON string, wiki page title, or HTTP(S) URL
	 * @param string|null $jsonType One of 'string', 'title', 'url'
	 * @param string $slot Content slot name when $jsonType === 'title'
	 * @param Parser|null $parser Optional MediaWiki parser (used to register template cache dependencies)
	 *
	 * @return array<string, mixed>
	 * @throws JsonSchemaException
	 */
	public function load(
		string $source,
		?string $jsonType,
		string $slot = 'main',
		?Parser $parser = null
	): array {
		if ( $jsonType === null || trim( $jsonType ) === '' ) {
			throw new JsonSchemaException(
				'JSON type not specified',
				'flexform-error-no-json-type'
			);
		}

		$normalizedType = strtolower( trim( $jsonType ) );
		$slot = trim( $slot ) !== '' ? trim( $slot ) : 'main';

		$rawJson = match ( $normalizedType ) {
			'string' => $source,
			'title' => $this->loadFromTitle( trim( $source ), $slot, $parser ),
			'url' => $this->loadFromUrl( trim( $source ) ),
			default => throw new JsonSchemaException(
				'Unknown JSON type: ' . $jsonType,
				'flexform-error-unknown-json-type',
				[ $jsonType ]
			)
		};

		return $this->decodeJsonObject( $rawJson );
	}

	/**
	 * Load optional initial JSON data for pre-populating a form (e.g. when editing an existing page).
	 * When loading from a wiki title that does not exist or has an empty slot, returns [] gracefully
	 * so the same form can be used for both creating and editing pages.
	 *
	 * @param string $source Raw JSON string, wiki page title, or HTTP(S) URL
	 * @param string|null $dataType One of 'title' (default), 'string', 'url'
	 * @param string $slot Content slot name when $dataType === 'title'
	 * @param string|null $dataPath Optional dot-notation or JSONPath (e.g. "ProjectAanvraag" or "$.a.b")
	 * @param Parser|null $parser Optional MediaWiki parser (for template cache dependency)
	 *
	 * @return array<string, mixed>
	 * @throws JsonSchemaException
	 */
	public function loadData(
		string $source,
		?string $dataType = 'title',
		string $slot = 'main',
		?string $dataPath = null,
		?Parser $parser = null
	): array {
		$trimmedSource = trim( $source );
		if ( $trimmedSource === '' ) {
			return [];
		}

		$effectiveType = ( $dataType === null || trim( $dataType ) === '' )
			? 'title'
			: strtolower( trim( $dataType ) );

		try {
			$data = $this->load( $source, $effectiveType, $slot, $parser );
		} catch ( JsonSchemaException $e ) {
			if (
				$effectiveType === 'title'
				&& $e->getMessageKey() === 'flexform-error-json-title-not-found'
			) {
				return [];
			}
			throw $e;
		}

		if ( $dataPath !== null && trim( $dataPath ) !== '' ) {
			return $this->resolveDataPath( $data, trim( $dataPath ) );
		}

		return $data;
	}

	/**
	 * Resolve a dot-separated path or simple JSONPath (e.g. "ProjectAanvraag", "a.b", "$.a.b")
	 * inside a loaded JSON data array.
	 *
	 * @param array<string, mixed> $data
	 * @param string $path
	 *
	 * @return array<string, mixed>
	 */
	private function resolveDataPath( array $data, string $path ): array {
		$normalized = $path;
		if ( str_starts_with( $normalized, '$.' ) ) {
			$normalized = substr( $normalized, 2 );
		} elseif ( str_starts_with( $normalized, '$' ) ) {
			$normalized = ltrim( substr( $normalized, 1 ), '.' );
		}

		if ( $normalized === '' ) {
			return $data;
		}

		$current = $data;
		foreach ( explode( '.', $normalized ) as $segment ) {
			if ( $segment === '' ) {
				continue;
			}
			if ( !is_array( $current ) || !array_key_exists( $segment, $current ) ) {
				return [];
			}
			$current = $current[$segment];
		}

		return is_array( $current ) ? $current : [];
	}

	/**
	 * Load raw JSON content from a wiki page slot.
	 *
	 * Note: Permission and form-approval checks are governed by the enclosing <form>
	 * under FlexForm's renderonlyapprovedforms mechanism, so no additional user read
	 * permission restriction is applied here.
	 *
	 * @param string $titleText
	 * @param string $slot
	 * @param Parser|null $parser
	 *
	 * @return string
	 * @throws JsonSchemaException
	 */
	private function loadFromTitle( string $titleText, string $slot, ?Parser $parser ): string {
		if ( $titleText === '' ) {
			throw new JsonSchemaException(
				'JSON schema page title is empty',
				'flexform-error-json-title-not-found',
				[ $titleText ]
			);
		}

		if ( $this->titleFetcher !== null ) {
			$content = ( $this->titleFetcher )( $titleText, $slot, $parser );
			if ( !is_string( $content ) || trim( $content ) === '' ) {
				throw new JsonSchemaException(
					'JSON schema page or slot not found: ' . $titleText,
					'flexform-error-json-title-not-found',
					[ $titleText ]
				);
			}
			return $content;
		}

		if ( $parser !== null ) {
			$titleObj = Title::newFromText( $titleText );
			if ( $titleObj !== null && $titleObj->exists() ) {
				$parser->getOutput()->addTemplate(
					$titleObj,
					$titleObj->getArticleID(),
					$titleObj->getLatestRevID()
				);
			}
		}

		try {
			$render = new Render();
			$result = $render->getSlotContent( $titleText, $slot );
		} catch ( FlexFormException $e ) {
			throw new JsonSchemaException(
				'Could not load JSON schema from page "' . $titleText . '": ' . $e->getMessage(),
				'flexform-error-json-title-not-found',
				[ $titleText ],
				$e
			);
		}

		$content = $result['content'] ?? '';
		if ( !is_string( $content ) || trim( $content ) === '' ) {
			throw new JsonSchemaException(
				'JSON schema page or slot is empty: ' . $titleText,
				'flexform-error-json-title-not-found',
				[ $titleText ]
			);
		}

		return $content;
	}

	/**
	 * Load raw JSON content from an HTTP(S) URL using MediaWiki's HttpRequestFactory.
	 *
	 * @param string $url
	 *
	 * @return string
	 * @throws JsonSchemaException
	 */
	private function loadFromUrl( string $url ): string {
		if ( !self::isValidHttpUrl( $url ) ) {
			throw new JsonSchemaException(
				'Invalid JSON URL (only http and https URLs are allowed): ' . $url,
				'flexform-error-json-url-invalid',
				[ $url ]
			);
		}

		if ( $this->urlFetcher !== null ) {
			$content = ( $this->urlFetcher )( $url );
		} else {
			$httpRequestFactory = MediaWikiServices::getInstance()->getHttpRequestFactory();
			$content = $httpRequestFactory->get(
				$url,
				[ 'timeout' => self::DEFAULT_HTTP_TIMEOUT ],
				__METHOD__
			);
		}

		if ( !is_string( $content ) || trim( $content ) === '' ) {
			throw new JsonSchemaException(
				'Failed to fetch JSON schema from URL: ' . $url,
				'flexform-error-json-url-fetch',
				[ $url ]
			);
		}

		return $content;
	}

	/**
	 * Validate that a URL is well-formed and uses the http or https scheme.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public static function isValidHttpUrl( string $url ): bool {
		if ( $url === '' || filter_var( $url, FILTER_VALIDATE_URL ) === false ) {
			return false;
		}
		$scheme = strtolower( (string)parse_url( $url, PHP_URL_SCHEME ) );
		return $scheme === 'http' || $scheme === 'https';
	}

	/**
	 * Decode a JSON string and verify that its root value is a JSON object.
	 *
	 * @param string $rawJson
	 *
	 * @return array<string, mixed>
	 * @throws JsonSchemaException
	 */
	private function decodeJsonObject( string $rawJson ): array {
		try {
			$decoded = json_decode( $rawJson, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			throw new JsonSchemaException(
				'Invalid JSON format: ' . $e->getMessage(),
				'flexform-error-invalid-json',
				[ $e->getMessage() ],
				$e
			);
		}

		if ( !is_array( $decoded ) || ( $decoded !== [] && array_is_list( $decoded ) ) ) {
			throw new JsonSchemaException(
				'JSON schema root must be a JSON object',
				'flexform-error-json-schema-invalid',
				[ 'Root element must be a JSON object.' ]
			);
		}

		return $decoded;
	}
}
