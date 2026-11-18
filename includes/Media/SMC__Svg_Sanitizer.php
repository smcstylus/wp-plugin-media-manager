<?php
/**
 * SMCStylus Media Manager – Conservative SVG sanitizer: allowlisted vector markup, no scripts, CSS, foreign content, event handlers, data URLs or external references.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Media;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Conservative SVG sanitizer: allowlisted vector markup, no scripts, CSS,
 * foreign content, event handlers, data URLs or external references.
 */
final class SMC__Svg_Sanitizer {

	private const ELEMENTS = [
		'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline',
		'polygon', 'text', 'tspan', 'defs', 'linearGradient', 'radialGradient',
		'stop', 'clipPath', 'mask', 'symbol', 'use', 'title', 'desc',
	];

	private const ATTRIBUTES = [
		'id', 'class', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r',
		'rx', 'ry', 'd', 'points', 'width', 'height', 'viewBox',
		'preserveAspectRatio', 'transform', 'fill', 'fill-opacity', 'fill-rule',
		'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap',
		'stroke-linejoin', 'stroke-dasharray', 'opacity', 'offset',
		'stop-color', 'stop-opacity', 'clip-path', 'mask', 'gradientUnits',
		'gradientTransform', 'spreadMethod', 'font-family', 'font-size',
		'font-weight', 'text-anchor', 'role', 'aria-label', 'focusable',
		'href',
	];

	public function sanitize_file( string $path ): bool|WP_Error {
		$raw = is_file( $path ) ? file_get_contents( $path ) : false;
		if ( false === $raw || '' === trim( $raw ) || preg_match( '/<!DOCTYPE|<!ENTITY/i', $raw ) ) {
			return $this->error();
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadXML( $raw, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING ); // NOCDATA: CDATA becomes escaped text, which cannot break out when the file is inlined in HTML.
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || ! $document->documentElement || 'svg' !== $document->documentElement->localName ) {
			return $this->error();
		}

		$nodes = [];
		foreach ( $document->getElementsByTagName( '*' ) as $node ) {
			$nodes[] = $node;
		}
		foreach ( $nodes as $node ) {
			if ( ! in_array( $node->localName, self::ELEMENTS, true ) ) {
				$node->parentNode?->removeChild( $node );
				continue;
			}
			$this->sanitize_attributes( $node );
		}

		$this->remove_non_element_nodes( $document );
		$clean = $document->saveXML( $document->documentElement );
		if ( false === $clean || false === file_put_contents( $path, $clean, LOCK_EX ) ) {
			return $this->error();
		}
		return true;
	}

	private function sanitize_attributes( \DOMElement $node ): void {
		for ( $index = $node->attributes->length - 1; $index >= 0; --$index ) {
			$attribute = $node->attributes->item( $index );
			if ( ! $attribute ) {
				continue;
			}
			$name  = $attribute->localName;
			$value = trim( $attribute->value );
			if ( str_starts_with( strtolower( $name ), 'on' )
				|| ! in_array( $name, self::ATTRIBUTES, true )
				|| preg_match( '/(?:javascript|data|vbscript)\s*:/i', $value )
				|| preg_match( '/(?:expression|@import)\s*\(/i', $value )
				|| ( 'href' === $name && '' !== $value && ! str_starts_with( $value, '#' ) )
				|| str_contains( $value, '\\' ) // CSS escapes can spell url( and friends.
				|| str_contains( $value, '/*' )
				|| ( preg_match( '/url\s*\(/i', $value ) && ! preg_match( '/^url\(\s*#[A-Za-z0-9_.:-]+\s*\)$/i', $value ) )
			) {
				$node->removeAttributeNode( $attribute );
			}
		}
	}

	private function remove_non_element_nodes( \DOMNode $node ): void {
		for ( $index = $node->childNodes->length - 1; $index >= 0; --$index ) {
			$child = $node->childNodes->item( $index );
			if ( ! $child ) {
				continue;
			}
			if ( in_array( $child->nodeType, [ XML_COMMENT_NODE, XML_PI_NODE ], true ) ) {
				$node->removeChild( $child );
				continue;
			}
			$this->remove_non_element_nodes( $child );
		}
	}

	private function error(): WP_Error {
		return new WP_Error(
			'smc__unsafe_svg',
			__( 'The SVG file is invalid or contains unsupported unsafe markup.', 'smcstylus-media-manager' )
		);
	}
}
