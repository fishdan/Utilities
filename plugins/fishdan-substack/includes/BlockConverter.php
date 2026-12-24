<?php
/**
 * Gutenberg to Substack document conversion.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raised when content cannot be converted without guessing.
 */
final class ConversionException extends \RuntimeException {
	/** @var string[] */
	public array $problems;

	/**
	 * @param string[] $problems Human-readable conversion problems.
	 */
	public function __construct( array $problems ) {
		$this->problems = $problems;
		parent::__construct( implode( ' ', $problems ) );
	}
}

/**
 * Converts the small set of Gutenberg blocks this plugin supports.
 *
 * Unknown markup is a hard error rather than a best guess. That keeps an
 * unsupported block from silently disappearing in a subscriber email.
 */
final class BlockConverter {
	private const CONTAINERS = array(
		'core/group',
		'core/columns',
		'core/column',
	);

	private const IGNORED = array(
		'core/more',
		'core/nextpage',
		'core/spacer',
	);

	private const UNSUPPORTED = array(
		'core/audio',
		'core/cover',
		'core/embed',
		'core/file',
		'core/gallery',
		'core/html',
		'core/image',
		'core/media-text',
		'core/missing',
		'core/table',
		'core/video',
	);

	private const INLINE_TAGS = array(
		'a',
		'abbr',
		'b',
		'bdi',
		'bdo',
		'br',
		'cite',
		'code',
		'del',
		'dfn',
		'em',
		'i',
		's',
		'small',
		'span',
		'strong',
		'sub',
		'sup',
		'u',
	);

	private const TRANSPARENT_BLOCKS = array(
		'article',
		'aside',
		'div',
		'footer',
		'header',
		'main',
		'nav',
		'section',
	);

	/** @var array<string,string> */
	private array $warnings = array();

	/**
	 * @return array{doc:array<string,mixed>,warnings:string[]}
	 * @throws ConversionException
	 */
	public function convert( string $content ): array {
		$this->warnings = array();

		if ( ! extension_loaded( 'dom' ) ) {
			throw new ConversionException(
				array( 'The PHP DOM extension is required to convert Gutenberg content. Nothing was sent to Substack.' )
			);
		}

		$nodes = $this->convert_blocks( parse_blocks( $content ) );

		return array(
			'doc'      => array(
				'type'    => 'doc',
				'content' => $nodes,
			),
			'warnings' => array_values( $this->warnings ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,array<string,mixed>>
	 * @throws ConversionException
	 */
	private function convert_blocks( array $blocks ): array {
		$nodes = array();

		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? null;

			// A null name is classic/freeform content stored inside Gutenberg.
			if ( null === $name ) {
				$html = trim( (string) ( $block['innerHTML'] ?? '' ) );
				if ( '' !== $html ) {
					$nodes = array_merge( $nodes, $this->convert_html_fragment( $html ) );
				}
				continue;
			}

			if ( in_array( $name, self::IGNORED, true ) ) {
				continue;
			}

			if ( in_array( $name, self::CONTAINERS, true ) ) {
				$nodes = array_merge(
					$nodes,
					$this->convert_blocks( $block['innerBlocks'] ?? array() )
				);
				continue;
			}

			if ( in_array( $name, self::UNSUPPORTED, true ) || 0 === strpos( $name, 'core-embed/' ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
				throw new ConversionException(
					array(
						sprintf(
							'The "%s" block is not supported yet. Nothing was sent to Substack.',
							$name
						)
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$html = render_block( $block );
			if ( '' === trim( $html ) ) {
				continue;
			}

			$nodes = array_merge( $nodes, $this->convert_html_fragment( $html ) );
		}

		return $nodes;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 * @throws ConversionException
	 */
	private function convert_html_fragment( string $html ): array {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML(
			'<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
			LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			throw new ConversionException( array( 'The post HTML could not be parsed. Nothing was sent to Substack.' ) );
		}

		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			throw new ConversionException( array( 'The post HTML could not be parsed. Nothing was sent to Substack.' ) );
		}

		return $this->convert_block_nodes( $body->childNodes );
	}

	/**
	 * Converts a sequence of HTML nodes, collecting consecutive inline nodes
	 * into paragraphs.
	 *
	 * @param \DOMNodeList<int,\DOMNode> $children
	 * @return array<int,array<string,mixed>>
	 * @throws ConversionException
	 */
	private function convert_block_nodes( \DOMNodeList $children ): array {
		$nodes  = array();
		$inline = array();

		$flush_inline = function () use ( &$nodes, &$inline ) {
			$content = $this->inline_nodes( $inline );
			if ( ! empty( $content ) ) {
				$nodes[] = array(
					'type'    => 'paragraph',
					'content' => $content,
				);
			}
			$inline = array();
		};

		foreach ( $children as $child ) {
			if ( XML_COMMENT_NODE === $child->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				continue;
			}

			if ( $this->is_inline_node( $child ) ) {
				$inline[] = $child;
				continue;
			}

			$flush_inline();

			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$tag = strtolower( $child->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

			switch ( $tag ) {
				case 'p':
					$content = $this->inline_nodes( iterator_to_array( $child->childNodes ) );
					if ( ! empty( $content ) ) {
						$nodes[] = array(
							'type'    => 'paragraph',
							'content' => $content,
						);
					}
					break;

				case 'h1':
				case 'h2':
				case 'h3':
				case 'h4':
				case 'h5':
				case 'h6':
					$content = $this->inline_nodes( iterator_to_array( $child->childNodes ) );
					if ( ! empty( $content ) ) {
						$nodes[] = array(
							'type'    => 'heading',
							'attrs'   => array( 'level' => min( 3, (int) substr( $tag, 1 ) ) ),
							'content' => $content,
						);
					}
					break;

				case 'ul':
				case 'ol':
					$nodes[] = $this->convert_list( $child, 'ol' === $tag );
					break;

				case 'blockquote':
					$content = $this->convert_block_nodes( $child->childNodes );
					if ( ! empty( $content ) ) {
						$nodes[] = array(
							'type'    => 'blockquote',
							'content' => $content,
						);
					}
					break;

				case 'pre':
					$nodes[] = $this->convert_code( $child );
					break;

				case 'hr':
					$nodes[] = array( 'type' => 'horizontal_rule' );
					break;

				case 'a':
					$content = $this->inline_nodes( array( $child ) );
					if ( ! empty( $content ) ) {
						$nodes[] = array(
							'type'    => 'paragraph',
							'content' => $content,
						);
					}
					break;

				default:
					if ( in_array( $tag, self::TRANSPARENT_BLOCKS, true ) ) {
						$nodes = array_merge( $nodes, $this->convert_block_nodes( $child->childNodes ) );
						break;
					}

					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped when rendered in the admin UI.
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
					throw new ConversionException(
						array(
							sprintf(
								'The <%s> HTML element is not supported in a Substack post. Nothing was sent.',
								$tag
							)
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$flush_inline();

		return $nodes;
	}

	/**
	 * @param \DOMNode[] $nodes
	 * @param array<int,array<string,mixed>> $marks
	 * @return array<int,array<string,mixed>>
	 * @throws ConversionException
	 */
	private function inline_nodes( array $nodes, array $marks = array() ): array {
		$output = array();

		foreach ( $nodes as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				$text = preg_replace( '/[\x20\t\r\n]+/u', ' ', (string) $node->nodeValue ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				$this->append_text( $output, $text, $marks );
				continue;
			}

			if ( XML_COMMENT_NODE === $node->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				continue;
			}

			if ( ! $node instanceof \DOMElement ) {
				continue;
			}

			$tag = strtolower( $node->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

			switch ( $tag ) {
				case 'br':
					$output[] = array( 'type' => 'hard_break' );
					break;

				case 'strong':
				case 'b':
					$output = array_merge(
						$output,
						$this->inline_nodes(
							iterator_to_array( $node->childNodes ),
							$this->add_mark( $marks, array( 'type' => 'bold' ) )
						)
					);
					break;

				case 'em':
				case 'i':
					$output = array_merge(
						$output,
						$this->inline_nodes(
							iterator_to_array( $node->childNodes ),
							$this->add_mark( $marks, array( 'type' => 'italic' ) )
						)
					);
					break;

				case 'code':
					$output = array_merge(
						$output,
						$this->inline_nodes(
							iterator_to_array( $node->childNodes ),
							$this->add_mark( $marks, array( 'type' => 'code' ) )
						)
					);
					break;

				case 'a':
					$href = trim( $node->getAttribute( 'href' ) );
					if ( '' !== $href && $this->is_safe_href( $href ) ) {
						$link_marks = $this->add_mark(
							$marks,
							array(
								'type'  => 'link',
								'attrs' => array(
									'href'   => $href,
									'target' => '_blank',
								),
							)
						);
						$output = array_merge(
							$output,
							$this->inline_nodes( iterator_to_array( $node->childNodes ), $link_marks )
						);
					} else {
						$this->warn( 'unsafe_link', 'A link with an unsafe or empty URL was converted to plain text.' );
						$output = array_merge(
							$output,
							$this->inline_nodes( iterator_to_array( $node->childNodes ), $marks )
						);
					}
					break;

				case 'u':
				case 's':
				case 'del':
					$this->warn(
						'inline_' . $tag,
						sprintf( '<%s> formatting is not supported by Substack; its text was kept.', $tag )
					);
					$output = array_merge(
						$output,
						$this->inline_nodes( iterator_to_array( $node->childNodes ), $marks )
					);
					break;

				case 'span':
				case 'abbr':
				case 'bdi':
				case 'bdo':
				case 'cite':
				case 'dfn':
				case 'small':
				case 'sub':
				case 'sup':
					$output = array_merge(
						$output,
						$this->inline_nodes( iterator_to_array( $node->childNodes ), $marks )
					);
					break;

				default:
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped when rendered in the admin UI.
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
					throw new ConversionException(
						array(
							sprintf(
								'The <%s> HTML element inside text is not supported. Nothing was sent to Substack.',
								$tag
							)
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return $this->trim_inline( $output );
	}

	/**
	 * @return array<string,mixed>
	 * @throws ConversionException
	 */
	private function convert_list( \DOMElement $list, bool $ordered ): array {
		$items = array();

		foreach ( $list->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( XML_TEXT_NODE === $child->nodeType && '' === trim( (string) $child->nodeValue ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				continue;
			}

			if ( ! $child instanceof \DOMElement || 'li' !== strtolower( $child->tagName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				throw new ConversionException( array( 'A list contains unexpected markup. Nothing was sent to Substack.' ) );
			}

			$content = $this->convert_list_item( $child );
			if ( ! empty( $content ) ) {
				$items[] = array(
					'type'    => 'list_item',
					'content' => $content,
				);
			}
		}

		$node = array(
			'type'    => $ordered ? 'ordered_list' : 'bullet_list',
			'content' => $items,
		);

		if ( $ordered && $list->hasAttribute( 'start' ) ) {
			$start = (int) $list->getAttribute( 'start' );
			if ( 1 !== $start ) {
				$node['attrs'] = array( 'order' => $start );
			}
		}

		return $node;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 * @throws ConversionException
	 */
	private function convert_list_item( \DOMElement $item ): array {
		$content = array();
		$inline  = array();

		$flush_inline = function () use ( &$content, &$inline ) {
			$nodes = $this->inline_nodes( $inline );
			if ( ! empty( $nodes ) ) {
				$content[] = array(
					'type'    => 'paragraph',
					'content' => $nodes,
				);
			}
			$inline = array();
		};

		foreach ( $item->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $this->is_inline_node( $child ) ) {
				$inline[] = $child;
				continue;
			}

			$flush_inline();

			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$tag = strtolower( $child->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

			if ( 'p' === $tag ) {
				$nodes = $this->inline_nodes( iterator_to_array( $child->childNodes ) );
				if ( ! empty( $nodes ) ) {
					$content[] = array(
						'type'    => 'paragraph',
						'content' => $nodes,
					);
				}
				continue;
			}

			if ( 'ul' === $tag || 'ol' === $tag ) {
				throw new ConversionException(
					array( 'Nested lists are not supported yet. Nothing was sent to Substack.' )
				);
			}

			if ( in_array( $tag, self::TRANSPARENT_BLOCKS, true ) ) {
				$content = array_merge( $content, $this->convert_block_nodes( $child->childNodes ) );
				continue;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped when rendered in the admin UI.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
			throw new ConversionException(
				array(
					sprintf(
						'A <%s> element inside a list is not supported. Nothing was sent to Substack.',
						$tag
					)
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$flush_inline();

		return $content;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function convert_code( \DOMElement $pre ): array {
		$code = null;
		foreach ( $pre->getElementsByTagName( 'code' ) as $candidate ) {
			$code = $candidate;
			break;
		}

		$source   = $code ?: $pre;
		$text     = str_replace( array( "\r\n", "\r" ), "\n", $source->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$text     = preg_replace( '/\n$/', '', $text );
		$language = $this->code_language( $pre );
		if ( $code ) {
			$language = $this->code_language( $code ) ?: $language;
		}

		return array(
			'type'    => 'code_block',
			'attrs'   => array( 'language' => $language ?: null ),
			'content' => '' === $text ? array() : array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	private function code_language( \DOMElement $element ): string {
		$class = $element->getAttribute( 'class' );
		if ( preg_match( '/(?:language|lang)-([a-z0-9_+-]+)/i', $class, $matches ) ) {
			return strtolower( $matches[1] );
		}
		return '';
	}

	private function is_inline_node( \DOMNode $node ): bool {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			return true;
		}

		if ( XML_COMMENT_NODE === $node->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			return true;
		}

		return $node instanceof \DOMElement
			&& in_array( strtolower( $node->tagName ), self::INLINE_TAGS, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
	}

	/**
	 * @param array<int,array<string,mixed>> $marks
	 * @param array<string,mixed>            $mark
	 * @return array<int,array<string,mixed>>
	 */
	private function add_mark( array $marks, array $mark ): array {
		foreach ( $marks as $existing ) {
			if ( $existing['type'] === $mark['type'] ) {
				return $marks;
			}
		}

		$marks[] = $mark;
		return $marks;
	}

	private function is_safe_href( string $href ): bool {
		if ( preg_match( '~^(?:https?://|mailto:|tel:|/)~i', $href ) || 0 === strpos( $href, '#' ) ) {
			return true;
		}

		return ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $href );
	}

	/**
	 * @param array<int,array<string,mixed>> $output
	 * @param array<int,array<string,mixed>> $marks
	 */
	private function append_text( array &$output, string $text, array $marks ): void {
		if ( '' === $text ) {
			return;
		}

		$node = array(
			'type' => 'text',
			'text' => $text,
		);
		if ( ! empty( $marks ) ) {
			$node['marks'] = $marks;
		}

		$last = count( $output ) - 1;
		if ( $last >= 0 && 'text' === $output[ $last ]['type'] ) {
			$last_marks = $output[ $last ]['marks'] ?? array();
			if ( wp_json_encode( $last_marks ) === wp_json_encode( $marks ) ) {
				$output[ $last ]['text'] .= $text;
				return;
			}
		}

		$output[] = $node;
	}

	/**
	 * @param array<int,array<string,mixed>> $nodes
	 * @return array<int,array<string,mixed>>
	 */
	private function trim_inline( array $nodes ): array {
		while ( ! empty( $nodes ) ) {
			$first = &$nodes[0];
			if ( 'text' !== $first['type'] ) {
				break;
			}
			$first['text'] = ltrim( $first['text'] );
			if ( '' !== $first['text'] ) {
				break;
			}
			array_shift( $nodes );
		}
		unset( $first );

		while ( ! empty( $nodes ) ) {
			$last = &$nodes[ count( $nodes ) - 1 ];
			if ( 'text' !== $last['type'] ) {
				break;
			}
			$last['text'] = rtrim( $last['text'] );
			if ( '' !== $last['text'] ) {
				break;
			}
			array_pop( $nodes );
		}
		unset( $last );

		return $nodes;
	}

	private function warn( string $key, string $message ): void {
		$this->warnings[ $key ] = $message;
	}
}