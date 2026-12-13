<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

/**
 * Operations that the shared backup queue can perform against S3.
 */
enum Operation: string {
	case Put          = 'put';
	case Delete       = 'delete';
	case DeletePrefix = 'delete_prefix';

	public static function fromMixed( mixed $value ): ?self {
		if ( $value instanceof self ) {
			return $value;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		return self::tryFrom( strtolower( trim( $value ) ) );
	}
}
