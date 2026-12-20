<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

/** Non-seekable wrapper with short reads and an independent advertised length. */
final class UploadStream {

	public mixed $context;

	public static string $bytes = '';

	public static ?int $size = null;

	public static ?int $slowReadOffset = null;

	private int $offset = 0;

	public function stream_open(): bool {
		return true;
	}

	public function stream_read( int $count ): string {
		if ( self::$slowReadOffset === $this->offset ) {
			sleep( 1 );
			self::$slowReadOffset = null;
		}

		$data = substr( self::$bytes, $this->offset, min( 3, $count ) );
		$this->offset += strlen( $data );

		return $data;
	}

	public function stream_eof(): bool {
		return $this->offset >= strlen( self::$bytes );
	}

	/** @return array{size: int}|false */
	public function stream_stat(): array|false {
		return null === self::$size ? false : [ 'size' => self::$size ];
	}

	/** @return array{size: int}|false */
	public function url_stat(): array|false {
		return $this->stream_stat();
	}
}
