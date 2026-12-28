<?php
/**
 * A worship source for the calendar tests, which the tests give back from the iarf_cal_worship_source filter.
 *
 * An answer is a value, or a closure that gets the method's argument. A method without an answer says what a source
 * says that has none, except that everybody may view it. Load this file after the calendar's worship classes.
 */

declare(strict_types=1);

final class Worship_Source_Stand_In implements IARF_Cal_Worship_Source {

	/** @param array<string,mixed> $answers Answers by method name. */
	public function __construct( public array $answers = array() ) {}

	private function answer( string $method, mixed $none, string ...$arguments ): mixed {
		$answer = $this->answers[ $method ] ?? $none;
		return $answer instanceof Closure ? $answer( ...$arguments ) : $answer;
	}

	public function cache_version(): string {
		return $this->answer( 'cache_version', '' );
	}

	public function current_user_can_view(): bool {
		return $this->answer( 'current_user_can_view', true );
	}

	public function catalogue() {
		return $this->answer( 'catalogue', array() );
	}

	public function normalize_region( string $region ): ?string {
		return $this->answer( 'normalize_region', null, $region );
	}

	public function search_text( string $text ): ?string {
		return $this->answer( 'search_text', null, $text );
	}

	public function country_name( string $code ): ?string {
		return $this->answer( 'country_name', null, $code );
	}

	public function directory_url(): ?string {
		return $this->answer( 'directory_url', null );
	}

	public function catalogue_url(): ?string {
		return $this->answer( 'catalogue_url', null );
	}

	public function has_directory_view(): bool {
		return $this->answer( 'has_directory_view', false );
	}

	public function is_room_or_secret_url( string $url ): ?bool {
		return $this->answer( 'is_room_or_secret_url', null, $url );
	}

	public function text_contains_room_or_secret( string $text ): ?bool {
		return $this->answer( 'text_contains_room_or_secret', null, $text );
	}
}
