<?php
defined( 'ABSPATH' ) || exit; // run only inside WordPress (tests/run.sh)
// Tiny assertion helper shared by the test files.
if ( ! class_exists( 'NBE_T' ) ) {
	final class NBE_T {
		public static int $pass = 0;
		public static int $fail = 0;
		public static function ok( bool $cond, string $name, $detail = null ): void {
			if ( $cond ) {
				++self::$pass;
			} else {
				++self::$fail;
				echo "FAIL: {$name}" . ( null !== $detail ? ' — ' . ( is_scalar( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n";
			}
		}
		public static function same( $expected, $actual, string $name ): void {
			self::ok( $expected === $actual, $name, array( 'expected' => $expected, 'actual' => $actual ) );
		}
		public static function throws( callable $fn, string $name ): void {
			try {
				$fn();
				self::ok( false, $name, 'no exception' );
			} catch ( \Throwable $e ) {
				self::ok( true, $name );
			}
		}
		public static function done(): void {
			echo self::$pass . ' passed, ' . self::$fail . " failed\n";
			echo 'RESULT: ' . ( self::$fail ? 'FAIL' : 'PASS' ) . "\n";
		}
	}
}
