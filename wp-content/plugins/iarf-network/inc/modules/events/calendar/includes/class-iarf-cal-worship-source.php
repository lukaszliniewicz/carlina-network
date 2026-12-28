<?php
/**
 * A supplier of the online worship catalogue.
 *
 * The calendar reads worship only through this interface. A site supplies one with the iarf_cal_worship_source
 * filter; without one the calendar shows no worship. A method that returns null has no answer, and the calendar's own
 * rule applies.
 */
interface IARF_Cal_Worship_Source {

	/** The supplier's public cache version, or an empty string when it has none. */
	public function cache_version(): string;

	/** Whether the current viewer may read the directory. */
	public function current_user_can_view(): bool;

	/**
	 * The published catalogue, or a WP_Error.
	 *
	 * A list with one item for each community: 'member' (id, name, name_en, profile_url) and 'community' (id, name,
	 * name_en, country as a two-letter code, country_name, region, region_name, profile_url and entries). An entry is
	 * one service: id, type (live_meeting, live_broadcast or recording), title, url, languages as a list of codes,
	 * language, instructions, schedule and host. An item needs both ids, and an entry its id and type; the calendar
	 * skips the others.
	 *
	 * @return mixed
	 */
	public function catalogue();

	/** The canonical region slug, or null. */
	public function normalize_region( string $region ): ?string;

	/** The accent-folded search text, or null. */
	public function search_text( string $text ): ?string;

	/** The name for a two-letter country code, or null when the source does not know it. */
	public function country_name( string $code ): ?string;

	/** The public directory address, or null. */
	public function directory_url(): ?string;

	/** The REST address of the catalogue, which the form for regular services reads, or null. */
	public function catalogue_url(): ?string;

	/** Whether the source has its directory view. The calendar offers the form for regular services only then. */
	public function has_directory_view(): bool;

	/** Whether a URL is a room or secret link, or null. */
	public function is_room_or_secret_url( string $url ): ?bool;

	/** Whether free text carries a room or secret link, or null. */
	public function text_contains_room_or_secret( string $text ): ?bool;
}
