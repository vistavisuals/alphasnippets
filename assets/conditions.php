<?php
/**
 * Alpha Snippets Conditional Logic Engine
 *
 * WPCode-style Rule Groups (AND within a group, OR between groups) with
 * Include/Exclude operators for Date & Time (Date Range, Time Range with
 * overnight support, Day of the Week) and Page targeting (Homepage, Blog Page,
 * and specific WordPress Pages).
 *
 * @package AlphaSnippets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Alpha_Snippets_Conditions {

	/**
	 * Default empty conditions structure.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
			'groups'  => array(),
		);
	}

	/**
	 * Sanitize and normalize a conditions array (or JSON string) before saving.
	 *
	 * @param mixed $raw Raw conditions input.
	 * @return array
	 */
	public static function sanitize( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw ) ) {
			return self::defaults();
		}

		$enabled    = ! empty( $raw['enabled'] );
		$raw_groups = isset( $raw['groups'] ) && is_array( $raw['groups'] ) ? $raw['groups'] : array();
		$groups     = array();

		// Hard cap: max 20 OR groups, max 20 AND rules per group to prevent abuse.
		foreach ( array_slice( $raw_groups, 0, 20 ) as $raw_group ) {
			if ( ! is_array( $raw_group ) ) {
				continue;
			}

			$clean_rules = array();
			foreach ( array_slice( $raw_group, 0, 20 ) as $rule ) {
				$clean = self::sanitize_rule( $rule );
				if ( null !== $clean ) {
					$clean_rules[] = $clean;
				}
			}

			if ( ! empty( $clean_rules ) ) {
				$groups[] = $clean_rules;
			}
		}

		if ( empty( $groups ) ) {
			$enabled = false;
		}

		return array(
			'enabled' => $enabled,
			'groups'  => $groups,
		);
	}

	/**
	 * Sanitize a single conditional rule.
	 *
	 * @param mixed $rule Raw rule data.
	 * @return array|null
	 */
	private static function sanitize_rule( mixed $rule ): ?array {
		if ( ! is_array( $rule ) ) {
			return null;
		}

		$type     = isset( $rule['type'] ) ? sanitize_key( (string) $rule['type'] ) : '';
		$operator = isset( $rule['operator'] ) && 'exclude' === $rule['operator'] ? 'exclude' : 'include';

		if ( 'date' === $type ) {
			$sub_type = isset( $rule['sub_type'] ) ? sanitize_key( (string) $rule['sub_type'] ) : 'date_range';
			if ( ! in_array( $sub_type, array( 'date_range', 'time_range', 'day_of_week' ), true ) ) {
				$sub_type = 'date_range';
			}

			if ( 'date_range' === $sub_type ) {
				$start = self::sanitize_date( (string) ( $rule['start_date'] ?? '' ) );
				$end   = self::sanitize_date( (string) ( $rule['end_date'] ?? '' ) );
				if ( '' === $start && '' === $end ) {
					return null;
				}
				return array(
					'type'       => 'date',
					'sub_type'   => 'date_range',
					'operator'   => $operator,
					'start_date' => $start,
					'end_date'   => $end,
				);
			}

			if ( 'time_range' === $sub_type ) {
				$start = self::sanitize_time( (string) ( $rule['start_time'] ?? '' ) );
				$end   = self::sanitize_time( (string) ( $rule['end_time'] ?? '' ) );
				if ( '' === $start || '' === $end ) {
					return null;
				}
				return array(
					'type'       => 'date',
					'sub_type'   => 'time_range',
					'operator'   => $operator,
					'start_time' => $start,
					'end_time'   => $end,
				);
			}

			// day_of_week: ISO-8601 numeric days 1 (Mon) through 7 (Sun).
			$raw_days = isset( $rule['days'] ) && is_array( $rule['days'] ) ? $rule['days'] : array();
			$days     = array();
			foreach ( $raw_days as $day ) {
				$d = (int) $day;
				if ( $d >= 1 && $d <= 7 ) {
					$days[ $d ] = $d;
				}
			}
			ksort( $days );
			if ( empty( $days ) ) {
				return null;
			}

			return array(
				'type'     => 'date',
				'sub_type' => 'day_of_week',
				'operator' => $operator,
				'days'     => array_values( $days ),
			);
		}

		if ( 'page' === $type ) {
			$raw_pages = isset( $rule['pages'] ) && is_array( $rule['pages'] ) ? $rule['pages'] : array();
			$pages     = array();

			foreach ( array_slice( $raw_pages, 0, 200 ) as $val ) {
				$val_str = sanitize_key( (string) $val );
				if ( in_array( $val_str, array( 'front_page', 'blog_page' ), true ) ) {
					$pages[ $val_str ] = $val_str;
				} else {
					$pid = absint( $val );
					if ( $pid > 0 ) {
						$pages[ (string) $pid ] = (string) $pid;
					}
				}
			}

			if ( empty( $pages ) ) {
				return null;
			}

			return array(
				'type'     => 'page',
				'operator' => $operator,
				'pages'    => array_values( $pages ),
			);
		}

		return null;
	}

	/**
	 * Validate YYYY-MM-DD date string.
	 *
	 * @param string $value Raw date string.
	 * @return string
	 */
	private static function sanitize_date( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		$parts = explode( '-', $value );
		if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Validate HH:MM 24-hour time string.
	 *
	 * @param string $value Raw time string.
	 * @return string
	 */
	private static function sanitize_time( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Check whether a snippet's active conditional logic contains any Page rule.
	 * Used to defer PHP snippets with page conditions to the `wp` hook.
	 *
	 * @param mixed $conditions Snippet conditions array.
	 * @return bool
	 */
	public static function has_page_condition( mixed $conditions ): bool {
		if ( ! is_array( $conditions ) || empty( $conditions['enabled'] ) || empty( $conditions['groups'] ) ) {
			return false;
		}

		foreach ( $conditions['groups'] as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $rule ) {
				if ( is_array( $rule ) && 'page' === ( $rule['type'] ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Count total active rules across all groups.
	 *
	 * @param mixed $conditions Snippet conditions array.
	 * @return int
	 */
	public static function count_rules( mixed $conditions ): int {
		if ( ! is_array( $conditions ) || empty( $conditions['enabled'] ) || empty( $conditions['groups'] ) ) {
			return 0;
		}

		$count = 0;
		foreach ( $conditions['groups'] as $group ) {
			if ( is_array( $group ) ) {
				$count += count( $group );
			}
		}

		return $count;
	}

	/**
	 * Evaluate whether a snippet's conditional logic allows execution on the current request.
	 *
	 * Logic model (WPCode-style):
	 * - Disabled or empty groups => always returns true.
	 * - Groups are combined with OR (if ANY group passes, returns true).
	 * - Rules inside a group are combined with AND (ALL rules in the group must pass).
	 * - Each rule supports `include` (raw match must be true) or `exclude` (raw match must be false).
	 *
	 * @param mixed $conditions Snippet conditions array.
	 * @return bool
	 */
	public static function matches( mixed $conditions ): bool {
		if ( ! is_array( $conditions ) || empty( $conditions['enabled'] ) ) {
			return true;
		}

		$groups = $conditions['groups'] ?? array();
		if ( ! is_array( $groups ) || empty( $groups ) ) {
			return true;
		}

		$now = null;

		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group ) ) {
				continue;
			}

			$group_passed = true;
			foreach ( $group as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}

				if ( 'date' === ( $rule['type'] ?? '' ) && null === $now ) {
					$now = self::current_datetime();
				}

				if ( ! self::evaluate_rule( $rule, $now ) ) {
					$group_passed = false;
					break;
				}
			}

			if ( $group_passed ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the current DateTimeImmutable in the WordPress site timezone.
	 *
	 * @return DateTimeImmutable
	 */
	private static function current_datetime(): DateTimeImmutable {
		if ( function_exists( 'current_datetime' ) ) {
			return current_datetime();
		}

		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		return new DateTimeImmutable( 'now', $tz );
	}

	/**
	 * Evaluate a single rule with Include/Exclude operator.
	 *
	 * @param array                  $rule Rule definition.
	 * @param DateTimeImmutable|null $now  Current site datetime.
	 * @return bool
	 */
	private static function evaluate_rule( array $rule, ?DateTimeImmutable $now ): bool {
		$type     = $rule['type'] ?? '';
		$operator = $rule['operator'] ?? 'include';
		$matched  = false;

		if ( 'date' === $type ) {
			$matched = self::evaluate_date_rule( $rule, $now ?? self::current_datetime() );
		} elseif ( 'page' === $type ) {
			$matched = self::evaluate_page_rule( $rule );
		} else {
			return true;
		}

		return 'exclude' === $operator ? ! $matched : $matched;
	}

	/**
	 * Evaluate a Date & Time rule against site local time.
	 *
	 * @param array             $rule Date rule definition.
	 * @param DateTimeImmutable $now  Current site datetime.
	 * @return bool
	 */
	private static function evaluate_date_rule( array $rule, DateTimeImmutable $now ): bool {
		$sub_type = $rule['sub_type'] ?? 'date_range';

		if ( 'date_range' === $sub_type ) {
			$today = $now->format( 'Y-m-d' );
			$start = (string) ( $rule['start_date'] ?? '' );
			$end   = (string) ( $rule['end_date'] ?? '' );

			if ( '' !== $start && $today < $start ) {
				return false;
			}
			if ( '' !== $end && $today > $end ) {
				return false;
			}
			return '' !== $start || '' !== $end;
		}

		if ( 'time_range' === $sub_type ) {
			$current = $now->format( 'H:i' );
			$start   = (string) ( $rule['start_time'] ?? '' );
			$end     = (string) ( $rule['end_time'] ?? '' );

			if ( '' === $start || '' === $end ) {
				return false;
			}

			if ( $start <= $end ) {
				// Standard daytime range (e.g. 09:00 to 17:00).
				return $current >= $start && $current <= $end;
			}

			// Overnight range (e.g. 22:00 to 02:00).
			return $current >= $start || $current <= $end;
		}

		if ( 'day_of_week' === $sub_type ) {
			$days = isset( $rule['days'] ) && is_array( $rule['days'] ) ? $rule['days'] : array();
			$dow  = (int) $now->format( 'N' ); // 1 (Mon) to 7 (Sun).
			return in_array( $dow, array_map( 'intval', $days ), true );
		}

		return false;
	}

	/**
	 * Evaluate a Page targeting rule.
	 *
	 * @param array $rule Page rule definition.
	 * @return bool
	 */
	private static function evaluate_page_rule( array $rule ): bool {
		if ( is_admin() ) {
			return false;
		}

		$targets = isset( $rule['pages'] ) && is_array( $rule['pages'] ) ? $rule['pages'] : array();
		if ( empty( $targets ) ) {
			return false;
		}

		$page_ids = array();
		foreach ( $targets as $target ) {
			if ( 'front_page' === $target ) {
				if ( is_front_page() ) {
					return true;
				}
			} elseif ( 'blog_page' === $target ) {
				if ( is_home() ) {
					return true;
				}
			} else {
				$pid = absint( $target );
				if ( $pid > 0 ) {
					$page_ids[] = $pid;
				}
			}
		}

		if ( ! empty( $page_ids ) ) {
			if ( is_page( $page_ids ) ) {
				return true;
			}
			// Fallback for front page assigned to a static page ID.
			$queried_id = (int) get_queried_object_id();
			if ( $queried_id > 0 && is_singular( 'page' ) && in_array( $queried_id, $page_ids, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve labels for page IDs/tokens referenced in a conditions payload for editor hydration.
	 *
	 * @param array $conditions Sanitized conditions array.
	 * @return array Map of value => label.
	 */
	public static function resolve_page_labels( array $conditions ): array {
		$labels = array(
			'front_page' => __( 'Homepage / Front Page', 'alphasnippets' ),
			'blog_page'  => __( 'Blog / Posts Page', 'alphasnippets' ),
		);

		$ids = array();
		foreach ( ( $conditions['groups'] ?? array() ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $rule ) {
				if ( 'page' !== ( $rule['type'] ?? '' ) || empty( $rule['pages'] ) ) {
					continue;
				}
				foreach ( $rule['pages'] as $val ) {
					$pid = absint( $val );
					if ( $pid > 0 ) {
						$ids[ $pid ] = $pid;
					}
				}
			}
		}

		if ( ! empty( $ids ) ) {
			$posts = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft' ),
					'post__in'       => array_values( $ids ),
					'posts_per_page' => count( $ids ),
					'no_found_rows'  => true,
				)
			);

			foreach ( $posts as $post ) {
				$title                         = '' !== trim( $post->post_title ) ? $post->post_title : sprintf( '#%d', $post->ID );
				$labels[ (string) $post->ID ]  = $title;
			}

			foreach ( $ids as $pid ) {
				if ( ! isset( $labels[ (string) $pid ] ) ) {
					/* translators: %d: page ID */
					$labels[ (string) $pid ] = sprintf( __( 'Page #%d (deleted)', 'alphasnippets' ), $pid );
				}
			}
		}

		return $labels;
	}
}
