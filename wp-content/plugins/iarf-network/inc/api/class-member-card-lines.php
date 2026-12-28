<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The chapter line of a group member card, decided on the server.
 *
 * A chapter answer is shown as it is stored. A site names the answers that mean
 * something else through the iarf_member_card_rules filter: an answer listed as
 * individual shows the individual label, and an answer listed as hidden shows
 * nothing. Without that filter every stored chapter is shown unchanged. Stored answers can carry escaping slashes and
 * surrounding spaces, so the comparison ignores both; the text shown is always the stored text.
 */
final class IARF_Member_Card_Lines {
	/**
	 * @param mixed $chapter The stored chapter answer, or false when it is unavailable.
	 * @return array<int,array{label:string,icon:string}>
	 */
	public static function for_chapter( $chapter ): array {
		if ( ! is_string( $chapter ) || '' === $chapter ) {
			return [];
		}
		$answer = trim( wp_unslash( $chapter ) );
		$rules  = self::rules();
		if ( in_array( $answer, $rules['individual'], true ) ) {
			return [ [ 'label' => __( 'Individual Member', 'iarf-network' ), 'icon' => 'user' ] ];
		}
		if ( in_array( $answer, $rules['hidden'], true ) ) {
			return [];
		}
		return [ [ 'label' => $chapter, 'icon' => 'users' ] ];
	}

	/**
	 * @return array{individual:array<int,string>,hidden:array<int,string>}
	 */
	private static function rules(): array {
		// Sets which lines of a member card are shown individually and which are hidden.
		$rules = apply_filters( 'iarf_member_card_rules', [ 'individual' => [], 'hidden' => [] ] );
		$rules = is_array( $rules ) ? $rules : [];
		return [
			'individual' => self::strings( $rules['individual'] ?? [] ),
			'hidden'     => self::strings( $rules['hidden'] ?? [] ),
		];
	}

	/**
	 * @param mixed $values
	 * @return array<int,string>
	 */
	private static function strings( $values ): array {
		if ( ! is_array( $values ) ) {
			return [];
		}
		$normal = [];
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			$value = trim( wp_unslash( $value ) );
			if ( '' !== $value ) {
				$normal[] = $value;
			}
		}
		return $normal;
	}
}
