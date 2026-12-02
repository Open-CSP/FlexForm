<?php
/**
 * Created by  : Open CSP
 * Project     : FlexForm
 * Filename    : JsonSchemaException.php
 * Description : Exception thrown when loading or parsing a FlexForm JSON schema fails.
 */

namespace FlexForm\Render\Json;

use RuntimeException;
use Throwable;

class JsonSchemaException extends RuntimeException {

	/**
	 * @var string|null
	 */
	private ?string $messageKey;

	/**
	 * @var array
	 */
	private array $messageParams;

	/**
	 * @param string $message Fallback human-readable message
	 * @param string|null $messageKey Optional MediaWiki i18n message key
	 * @param array $messageParams Optional i18n message parameters
	 * @param Throwable|null $previous Previous exception
	 */
	public function __construct(
		string $message,
		?string $messageKey = null,
		array $messageParams = [],
		?Throwable $previous = null
	) {
		parent::__construct( $message, 0, $previous );
		$this->messageKey = $messageKey;
		$this->messageParams = $messageParams;
	}

	/**
	 * @return string|null
	 */
	public function getMessageKey(): ?string {
		return $this->messageKey;
	}

	/**
	 * @return array
	 */
	public function getMessageParams(): array {
		return $this->messageParams;
	}

	/**
	 * Resolve a localized message if MediaWiki's wfMessage() is available,
	 * otherwise return the fallback exception message.
	 *
	 * @return string
	 */
	public function getLocalizedMessage(): string {
		if ( $this->messageKey !== null && function_exists( 'wfMessage' ) ) {
			$msg = wfMessage( $this->messageKey, ...$this->messageParams );
			if ( $msg->exists() ) {
				return $msg->text();
			}
		}

		return $this->getMessage();
	}
}
