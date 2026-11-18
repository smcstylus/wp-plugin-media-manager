<?php
/**
 * SMCStylus Media Manager – Serialized-safe replacement primitive.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Rewrite;

defined( 'ABSPATH' ) || exit;

/**
 * Serialized-safe replacement primitive.
 *
 * Callers hand it already-loaded PHP values (plain strings, arrays, objects,
 * or values returned by maybe_unserialize()). It replaces only inside string
 * leaves and lets WordPress/core APIs serialize the resulting structure again.
 *
 * A needle is replaced only where it is a WHOLE uploads path, never a piece of
 * another one: it must not start in the middle of a path or file name
 * (`site-logo.png`, `/2023/01/logo.png` for the needle `logo.png`) unless an
 * uploads prefix (the base URL, its path, `wp-content/uploads/`) sits right
 * before it, and it must not run on into a longer name (`logo.png.webp`,
 * `logo.png/x`). Query strings, fragments, quotes, brackets, commas and
 * whitespace end a path normally.
 */
final class SMC__Serialized_Replacer {

	private const MAX_DEPTH = 64;

	/**
	 * @param mixed                 $value        Value to transform.
	 * @param array<string,string>  $replacements search => replacement.
	 * @param string[]              $prefixes     Uploads prefixes that may precede a path.
	 * @return array{value:mixed,count:int,skipped:bool}
	 */
	public function replace_value( mixed $value, array $replacements, array $prefixes = [] ): array {
		$count   = 0;
		$skipped = false;
		$result  = $this->walk( $value, $replacements, $prefixes, $count, $skipped, new \SplObjectStorage(), 0 );

		return [
			'value'   => $result,
			'count'   => $count,
			'skipped' => $skipped,
		];
	}

	/**
	 * @param mixed                 $value        Value to transform.
	 * @param array<string,string>  $replacements Search => replacement.
	 */
	private function walk(
		mixed $value,
		array $replacements,
		array $prefixes,
		int &$count,
		bool &$skipped,
		\SplObjectStorage $seen,
		int $depth
	): mixed {
		if ( $depth > self::MAX_DEPTH ) {
			$skipped = true;
			return $value;
		}
		if ( is_string( $value ) ) {
			return $this->replace_nested( $value, $replacements, $prefixes, $count, $skipped, $seen, $depth )
				?? $this->replace_string( $value, $replacements, $prefixes, $count, $skipped );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = $this->walk( $child, $replacements, $prefixes, $count, $skipped, $seen, $depth + 1 );
			}
			return $value;
		}

		if ( is_object( $value ) ) {
			if ( $seen->contains( $value ) ) {
				$skipped = true;
				return $value;
			}
			$seen->attach( $value );
			try {
				$clone = clone $value;
				foreach ( get_object_vars( $clone ) as $key => $child ) {
					$clone->{$key} = $this->walk( $child, $replacements, $prefixes, $count, $skipped, $seen, $depth + 1 );
				}
				return $clone;
			} catch ( \Throwable ) {
				$skipped = true;
				return $value;
			} finally {
				$seen->detach( $value );
			}
		}

		return $value;
	}

	/**
	 * A string that is itself PHP-serialised (a double-serialised option) is rewritten through its structure:
	 * editing the raw text would leave the inner `s:N:` lengths wrong and the value unreadable. Null means "not
	 * a nested value we can handle" (the caller then treats it as plain text); a value without a match is
	 * returned byte for byte.
	 *
	 * @param array<string,string> $replacements search => replacement.
	 * @param string[]             $prefixes     Uploads prefixes that may precede a path.
	 */
	private function replace_nested( string $value, array $replacements, array $prefixes, int &$count, bool &$skipped, \SplObjectStorage $seen, int $depth ): ?string {
		// Objects are not rebuilt here: their private/protected state is not reachable without the class.
		if ( strlen( $value ) < 5 || ! is_serialized( $value ) || 1 === preg_match( '/(?:^|[;{}:])[OC]:\d+:"/', $value ) ) {
			return null;
		}
		$inner = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Only the plugin's own search/replace walk; no classes are instantiated.
		if ( false === $inner && 'b:0;' !== $value ) {
			return null;
		}
		$before = $count;
		$walked = $this->walk( $inner, $replacements, $prefixes, $count, $skipped, $seen, $depth + 1 );
		return $count === $before ? $value : serialize( $walked ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	/**
	 * @param array<string,string> $replacements search => replacement.
	 * @param string[]             $prefixes     Uploads prefixes that may precede a path.
	 */
	private function replace_string( string $value, array $replacements, array $prefixes, int &$count, bool &$skipped ): string {
		if ( '' === $value ) {
			return $value;
		}

		// Porto/WPBakery sometimes store opaque base64-ish blobs. If a blob's
		// decoded payload appears to contain a target, report it as skipped
		// instead of rewriting bytes whose container semantics we do not know.
		if ( $this->looks_like_base64_blob( $value ) ) {
			$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary payload or fixture, not code.
			if ( is_string( $decoded ) && $this->contains_any( $decoded, array_keys( $replacements ) ) ) {
				$skipped = true;
				return $value;
			}
		}

		// A destination can contain its source as a suffix (for example,
		// `image.jpg` -> `products/EAN/image.jpg`). Protect destinations that
		// are already present before replacing sources, otherwise a second
		// rewrite pass would prepend the destination directory again.
		[ $value, $protected ] = $this->protect_destinations( $value, $replacements, $prefixes );

		foreach ( $replacements as $search => $replace ) {
			$search = (string) $search;
			if ( '' === $search || ! str_contains( $value, $search ) ) {
				continue;
			}
			$value = (string) preg_replace_callback(
				$this->pattern( $search, $prefixes ),
				static fn (): string => $replace,
				$value,
				-1,
				$changed
			);
			$count += $changed;
		}

		return [] === $protected ? $value : strtr( $value, $protected );
	}

	/**
	 * Temporarily masks complete destination strings so source needles that
	 * are suffixes of those destinations cannot rewrite already-current URLs.
	 *
	 * @param array<string,string> $replacements Search => replacement.
	 * @param string[]             $prefixes     Uploads prefixes that may precede a path.
	 * @return array{0:string,1:array<string,string>} Protected value and placeholder map.
	 */
	private function protect_destinations( string $value, array $replacements, array $prefixes ): array {
		$destinations = array_values(
			array_unique(
				array_filter(
					array_values( $replacements ),
					static fn ( string $destination ): bool => '' !== $destination
				)
			)
		);
		usort( $destinations, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$protected = [];
		foreach ( $destinations as $index => $destination ) {
			if ( ! str_contains( $value, $destination ) ) {
				continue;
			}

			$salt        = 0;
			$placeholder = '';
			do {
				$placeholder = "\0SMC__MM_DEST_" . hash( 'sha256', $destination . '|' . $index . '|' . $salt ) . "\0";
				++$salt;
			} while ( str_contains( $value, $placeholder ) || isset( $replacements[ $placeholder ] ) );

			$value = (string) preg_replace_callback(
				$this->pattern( $destination, $prefixes ),
				static fn (): string => $placeholder,
				$value,
				-1,
				$masked
			);
			if ( $masked > 0 ) {
				$protected[ $placeholder ] = $destination;
			}
		}

		return [ $value, $protected ];
	}

	/**
	 * Whole-path pattern for one needle: not glued to what comes before it
	 * (unless an uploads prefix sits there) and not continued by what follows.
	 *
	 * @param string[] $prefixes Uploads prefixes that may precede a path.
	 */
	private function pattern( string $needle, array $prefixes ): string {
		$leads = [ '(?<![A-Za-z0-9._%\~\-/\\\\])' ];
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix ) {
				$leads[] = '(?<=' . preg_quote( $prefix, '~' ) . ')';
			}
		}
		return '~(?:' . implode( '|', $leads ) . ')' . preg_quote( $needle, '~' )
			. '(?![A-Za-z0-9_%\~\-]|\.[A-Za-z0-9]|/|\\\\/)~';
	}

	/** @param string[] $needles */
	private function contains_any( string $value, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( '' !== $needle && str_contains( $value, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private function looks_like_base64_blob( string $value ): bool {
		if ( strlen( $value ) < 32 || 0 !== strlen( $value ) % 4 ) {
			return false;
		}
		return 1 === preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $value );
	}
}
