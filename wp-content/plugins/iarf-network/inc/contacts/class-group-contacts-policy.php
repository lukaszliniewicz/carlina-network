<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Who may see and change what in one group's contacts directory.
 *
 * One instance answers for one person in one group through one route (the
 * app, an agent or another API client). Every route callback and every query
 * goes through it: reads take their WHERE clause from here, single records
 * are tested with the same clause, and the rule for changing restrictions
 * lives here too, so a service cannot quietly apply a different rule.
 *
 * The rules, in short:
 * - Managers (group admins, the manage audience and site administrators who
 *   hold the oversight capability) see and edit everything.
 * - Anyone else sees a record when they pass the group's view audience, the
 *   view audience of every restricting label on it and the record's own view
 *   audience if it has one. Restrictions only narrow.
 * - Ranked labels are sensitivity levels and count cumulatively: failing one
 *   level fails every higher one, for viewing and for editing alike.
 * - Restrictions tighten without a manager and loosen only with one. Agents
 *   and API clients follow the group's setting, never see labels kept from
 *   external services, and loosen only where the group gives them everything
 *   their member may do.
 * - Where the group asks its members to accept a statement first, a member
 *   who has not accepted the current version opens nothing until they do.
 */
final class IARF_Group_Contacts_Policy {
    public const OVERSIGHT_CAPABILITY = 'iarf_group_contacts_oversight';

    private $group_id;
    private $user_id;
    private $via;
    private $available;
    private $settings;
    private $audiences;
    private $facts;
    private $oversight;

    /** @var array<int,array<string,mixed>>|null */
    private $labels = null;

    /** @var array{hidden:int[],edit_blocked:int[],kept:int[]}|null The cumulative label decisions, worked out once per label set. */
    private $label_sets = null;

    /** @var int|null The statement version this person accepted, read when first needed. */
    private $accepted_version = null;

    /** @var string|false|null How this person acts for the official records; false until read. */
    private $steward_role = false;

    /** @var bool|null Whether this person may share members' and individuals' records; null until read. */
    private $may_share_admin_only = null;

    /**
     * @param array<string,mixed> $settings  As IARF_Group_Contacts_Settings::get() returns them.
     * @param array<string,array> $audiences The group's view, edit and manage audiences.
     * @param array<string,bool>  $facts     As IARF_Group_Contacts_Store::membership_facts() returns them.
     */
    public function __construct( int $group_id, int $user_id, string $via, bool $available, array $settings, array $audiences, array $facts, bool $oversight = false, ?int $accepted_version = null ) {
        $this->group_id  = $group_id;
        $this->user_id   = $user_id;
        $this->via       = in_array( $via, [ IARF_Group_Contacts_Request_Origin::APP, IARF_Group_Contacts_Request_Origin::AGENT, IARF_Group_Contacts_Request_Origin::API ], true )
            ? $via
            : IARF_Group_Contacts_Request_Origin::API;
        $this->available = $available && $group_id > 0 && $user_id > 0;
        $this->settings  = $settings + IARF_Group_Contacts_Settings::defaults();
        $this->audiences = [];
        foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
            $this->audiences[ $capability ] = IARF_Group_Contacts_Store::normalise_audience( $audiences[ $capability ] ?? [] );
        }
        $this->facts = [
            'confirmed'      => ! empty( $facts['confirmed'] ),
            'banned'         => ! empty( $facts['banned'] ),
            'admin'          => ! empty( $facts['admin'] ),
            'mod'            => ! empty( $facts['mod'] ),
            'inherited_only' => ! empty( $facts['inherited_only'] ),
        ];
        $this->oversight = $oversight;
        $this->accepted_version = null === $accepted_version ? null : max( 0, $accepted_version );
    }

    /** The policy for a person as the current request reaches the site, or through the named route. */
    public static function for_user( int $group_id, int $user_id, ?string $via = null ): self {
        return new self(
            $group_id,
            $user_id,
            $via ?? IARF_Group_Contacts_Request_Origin::current(),
            IARF_Group_Contacts_Settings::available( $group_id ),
            IARF_Group_Contacts_Settings::get( $group_id ),
            IARF_Group_Contacts_Settings::group_audiences( $group_id ),
            IARF_Group_Contacts_Store::membership_facts( $group_id, $user_id ),
            self::holds_oversight( $user_id )
        );
    }

    /**
     * Policies for many members of one group through one route, from one read
     * of each table: for tables of who has access, never to answer a request.
     *
     * @param int[]     $user_ids
     * @param bool|null $available Null for the group's real switches; true to
     *                             ask what each would have with contacts on.
     * @return array<int,self> Keyed by user id.
     */
    public static function for_members( int $group_id, array $user_ids, string $via = IARF_Group_Contacts_Request_Origin::APP, ?bool $available = null ): array {
        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $audiences = IARF_Group_Contacts_Settings::group_audiences( $group_id );
        $labels = IARF_Group_Contacts_Store::labels( $group_id );
        $facts = IARF_Group_Contacts_Store::membership_facts_for( $group_id, $user_ids );
        $accepted = [];
        if ( ! empty( $settings['statement_required'] ) ) {
            $accepted = IARF_Group_Contacts_Store::acknowledgements( $group_id, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, array_keys( $facts ) );
        }
        $available = $available ?? IARF_Group_Contacts_Settings::available( $group_id );
        // Each policy reads its person's capabilities: every account at once.
        if ( $facts && function_exists( 'cache_users' ) ) cache_users( array_keys( $facts ) );

        $policies = [];
        foreach ( $facts as $user_id => $one ) {
            $policy = new self( $group_id, $user_id, $via, $available, $settings, $audiences, $one, self::holds_oversight( $user_id ), $accepted[ $user_id ]['version'] ?? 0 );
            $policy->labels = $labels;
            $policies[ $user_id ] = $policy;
        }
        return $policies;
    }

    /**
     * Whether the group's general settings may tell this person that the group
     * uses contacts: those who may change those settings, the directory's own
     * audience, and anyone it asks to accept its statement first. Everyone else
     * reads them without the switch, as the tab is hidden from them too.
     */
    public static function may_know_of_feature( int $group_id, int $user_id ): bool {
        if ( $user_id <= 0 ) return false;
        if ( user_can( $user_id, 'manage_options' ) ) return true;
        $policy = self::for_user( $group_id, $user_id );
        return $policy->is_group_admin() || $policy->can_view() || $policy->blocked_by_statement();
    }

    /**
     * Whether a site administrator has been given the dedicated capability.
     *
     * Read from the person's own capabilities: a super admin passes every
     * ordinary capability check, and this one must be granted on purpose.
     */
    public static function holds_oversight( int $user_id ): bool {
        if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) return false;
        $user = get_userdata( $user_id );
        if ( ! is_object( $user ) || empty( $user->allcaps[ self::OVERSIGHT_CAPABILITY ] ) ) return false;
        return user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' );
    }

    public function group_id(): int {
        return $this->group_id;
    }

    public function user_id(): int {
        return $this->user_id;
    }

    public function via(): string {
        return $this->via;
    }

    /** @return array<string,mixed> */
    public function settings(): array {
        return $this->settings;
    }

    /** @return array{roles:string[],users:int[]} */
    public function group_audience( string $capability ): array {
        return $this->audiences[ $capability ] ?? IARF_Group_Contacts_Store::empty_audience();
    }

    public function is_external(): bool {
        return IARF_Group_Contacts_Request_Origin::APP !== $this->via;
    }

    /** A current member who counts for contacts: confirmed, never banned, direct unless the group includes inherited members. */
    public function is_member(): bool {
        if ( $this->user_id <= 0 || $this->facts['banned'] || ! $this->facts['confirmed'] ) return false;
        return $this->facts['admin'] || ! $this->facts['inherited_only'] || ! empty( $this->settings['include_inherited'] );
    }

    public function is_group_admin(): bool {
        return $this->is_member() && $this->facts['admin'];
    }

    /** The person's place in the group as the access table shows it. */
    public function group_role(): string {
        if ( ! $this->is_member() ) return '';
        return $this->facts['admin'] ? 'admin' : ( $this->facts['mod'] ? 'mod' : 'member' );
    }

    /** Managers see and edit every record of the group. */
    public function is_manager(): bool {
        if ( ! $this->available || $this->facts['banned'] ) return false;
        return $this->is_group_admin() || $this->oversight || $this->in_audience( $this->audiences['manage'] );
    }

    /** @return string[] The audience roles this person fills. */
    public function roles(): array {
        if ( ! $this->is_member() ) return [];
        return $this->facts['admin'] || $this->facts['mod'] ? [ 'members', 'moderators' ] : [ 'members' ];
    }

    /** @param array{roles?:string[],users?:int[]} $audience */
    public function in_audience( array $audience ): bool {
        if ( ! $this->is_member() ) return false;
        if ( array_intersect( $this->roles(), (array) ( $audience['roles'] ?? [] ) ) ) return true;
        return in_array( $this->user_id, array_map( 'intval', (array) ( $audience['users'] ?? [] ) ), true );
    }

    /** The agent setting in force: `full` reads as `read_write` once its period has passed. */
    public function api_access_effective(): string {
        return IARF_Group_Contacts_Settings::effective_api_access( $this->settings );
    }

    /** An agent or API client in a group that gives them everything their member may do. */
    public function has_full_agent_rights(): bool {
        return $this->is_external() && 'full' === $this->api_access_effective();
    }

    public function reads_allowed(): bool {
        return $this->available && ( ! $this->is_external() || 'off' !== $this->api_access_effective() );
    }

    public function writes_allowed(): bool {
        if ( ! $this->available ) return false;
        return ! $this->is_external() || in_array( $this->api_access_effective(), [ 'read_write', 'full' ], true );
    }

    /** Whether this person could open the directory if no statement stood in the way. */
    public function would_view(): bool {
        return $this->reads_allowed() && ( $this->is_manager() || $this->in_audience( $this->audiences['view'] ) );
    }

    /**
     * Whether this person could add and edit records if no statement stood in
     * the way. A steward of an official group, and a site administrator in
     * one, edits whatever the group's edit audience, in the app or through an
     * agent the site and the group allow to act for the official records
     * (official_agent_allowed()): a site administrator named the steward to
     * keep its official records. Their other agents and API clients follow
     * the audience.
     */
    public function would_edit(): bool {
        return $this->would_view() && $this->writes_allowed()
            && ( $this->is_manager() || $this->in_audience( $this->audiences['edit'] )
                || $this->acts_for_officials() );
    }

    public function can_view(): bool {
        return $this->would_view() && ! $this->needs_statement();
    }

    /** May add and edit records at all; each record is then tested on its own. */
    public function can_edit(): bool {
        return $this->would_edit() && ! $this->needs_statement();
    }

    /** May read what managers read: the trash and the change log. */
    public function can_manage(): bool {
        return $this->is_manager() && $this->can_view();
    }

    /**
     * May restore, change label rules and loosen restrictions: a manager, in
     * the app, or through an agent where the group gives agents everything
     * and keeps nothing from them. In a protected group no agent loosens
     * anything, whatever its setting: a record it can see may carry entries
     * kept from it, which loosening the record would show to more people.
     */
    public function can_loosen(): bool {
        if ( ! $this->can_manage() ) return false;
        if ( ! $this->is_external() ) return true;
        return $this->has_full_agent_rights() && ! $this->is_protected();
    }

    /**
     * Extra data for a refusal to loosen that the group's protection decides:
     * a manager reaching a protected group through an agent or connected app,
     * who could do it in the app. Empty for everyone else.
     *
     * @return array{reason?:string}
     */
    public function loosen_refusal(): array {
        return $this->is_external() && $this->can_manage() && $this->is_protected() ? [ 'reason' => 'protected_group' ] : [];
    }

    /** A group admin reads the settings even before accepting the statement, so the text can always be corrected. */
    public function can_read_settings(): bool {
        return $this->available && $this->is_group_admin() && $this->reads_allowed();
    }

    /**
     * The contacts settings and the kept-from-external flag stay with group
     * admins, in the app or through an agent with everything. Some settings
     * stay with the app whatever the agent setting (the settings service).
     */
    public function can_change_settings(): bool {
        return $this->available && $this->is_group_admin() && ( ! $this->is_external() || $this->has_full_agent_rights() );
    }

    // --- The statement --------------------------------------------------

    /**
     * Whether the group asks this member to accept its statement before they
     * open contacts, and they have not accepted the current version. Only
     * members are asked: a site administrator who oversees without being a
     * member is not.
     */
    public function needs_statement(): bool {
        if ( empty( $this->settings['statement_required'] ) ) return false;
        $version = (int) ( $this->settings['statement_version'] ?? 0 );
        if ( $version <= 0 || ! $this->is_member() ) return false;
        return $this->accepted_version() < $version;
    }

    /** Would open the directory, and only the statement stands in the way. */
    public function blocked_by_statement(): bool {
        return $this->needs_statement() && $this->would_view();
    }

    /** May accept the statement: blocked by it alone, or a member who opens contacts and accepted before. */
    public function can_acknowledge(): bool {
        if ( ! $this->is_member() || ! $this->would_view() ) return false;
        return $this->needs_statement() || $this->accepted_version() > 0;
    }

    /** @phpstan-impure Read from the database the first time, after forget_acknowledgement() too. */
    public function accepted_version(): int {
        if ( null === $this->accepted_version ) {
            $accepted = IARF_Group_Contacts_Store::acknowledgements( $this->group_id, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, [ $this->user_id ] );
            $this->accepted_version = (int) ( $accepted[ $this->user_id ]['version'] ?? 0 );
        }
        return $this->accepted_version;
    }

    /** Call after this person's acceptance changed during this request. */
    public function forget_acknowledgement(): void {
        $this->accepted_version = null;
    }

    public function can_add_restrictions(): bool {
        if ( ! $this->can_edit() ) return false;
        return $this->is_manager() || 'editors' === $this->settings['restrict_by'];
    }

    /** @return array<string,bool|string> What the app needs to know to show the right controls. */
    public function rights(): array {
        return [
            'view'             => $this->can_view(),
            'edit'             => $this->can_edit(),
            'manage'           => $this->can_manage(),
            'loosen'           => $this->can_loosen(),
            'add_restrictions' => $this->can_add_restrictions(),
            'settings'         => $this->can_change_settings(),
            'steward'          => $this->can_steward(),
            'share_admin_only' => $this->can_steward() && $this->may_share_admin_only(),
            'via'              => $this->via,
        ];
    }

    // --- Official records (stewards) ------------------------------------

    /**
     * How this person acts for the group's official records, whatever the
     * route: site_admin for a site administrator (a steward too acts so),
     * steward for one of the group's stewards as
     * IARF_Group_Contacts_Official_Service::is_steward() decides, otherwise
     * null. Null in a group that is not official. Read once per policy.
     */
    public function steward_role(): ?string {
        if ( false === $this->steward_role ) {
            $role = null;
            if ( $this->user_id > 0 && IARF_Group_Contacts_Schema::is_current() && IARF_Group_Contacts_Official_Store::is_official( $this->group_id ) ) {
                if ( IARF_Group_Contacts_Official_Locks::is_site_admin( $this->user_id ) ) {
                    $role = 'site_admin';
                } elseif ( IARF_Group_Contacts_Official_Service::is_steward( $this->group_id, $this->user_id ) ) {
                    $role = 'steward';
                }
            }
            $this->steward_role = $role;
        }
        return $this->steward_role;
    }

    /**
     * May search, include, exclude, ask for, link and propose official
     * records in the group: for someone who may open the directory, in an
     * official group, as a steward or a site administrator, in the app or
     * through an agent the site and the group allow (acts_for_officials()).
     */
    public function can_steward(): bool {
        return $this->can_view() && $this->acts_for_officials();
    }

    /**
     * Whether this person's agent or API client may act for the group's
     * official records: the site lets agents change official records, and the
     * person is a site administrator, or a steward in a group that gives agents
     * everything their member may do. False for the app.
     */
    public function official_agent_allowed(): bool {
        if ( ! $this->is_external() || ! IARF_Group_Contacts_Settings::agents_site_routes() ) return false;
        $role = $this->steward_role();
        return 'site_admin' === $role || ( 'steward' === $role && $this->has_full_agent_rights() );
    }

    /** Acts for the official records through this route: in the app, or through an allowed agent. */
    private function acts_for_officials(): bool {
        return null !== $this->steward_role() && ( ! $this->is_external() || $this->official_agent_allowed() );
    }

    /**
     * Whether this person may include and keep out members' and individuals'
     * records (admin_only) in the group without asking: a site administrator
     * always, a steward where the group lets stewards share them. It says
     * nothing about the route: combine it with can_steward(). Read once per
     * policy.
     */
    public function may_share_admin_only(): bool {
        if ( null === $this->may_share_admin_only ) {
            $role = $this->steward_role();
            if ( 'site_admin' === $role ) {
                $this->may_share_admin_only = true;
            } elseif ( 'steward' === $role ) {
                $official = IARF_Group_Contacts_Official_Store::get( $this->group_id );
                $this->may_share_admin_only = null !== $official && $official['stewards_share'];
            } else {
                $this->may_share_admin_only = false;
            }
        }
        return $this->may_share_admin_only;
    }

    /** @return array{role:string,user_id:int}|null This person as a provider's actor, when they act for the official records. */
    public function steward_actor(): ?array {
        $role = $this->steward_role();
        return null === $role ? null : [ 'role' => $role, 'user_id' => $this->user_id ];
    }

    /**
     * The fields of a linked record this person may write through to its
     * source: the fields the source owns, without the organisation, the
     * parent and the kind, which change in the source only. None unless the
     * request is from the app or from an agent the site and the group allow
     * to act for the official records, the link is linked, its source is
     * registered and accepts writes, the person may edit the record, and
     * they are a site administrator, or a steward and the record is not
     * admin_only (unknown counts as admin_only), whether or not the group
     * lets stewards share such records.
     *
     * @param array<string,mixed>|null $link
     * @return list<string>
     */
    public function official_writable_fields( ?array $link ): array {
        if ( ( $this->is_external() && ! $this->official_agent_allowed() ) || null === $link || IARF_Group_Contacts_Official_Store::LINKED !== ( $link['status'] ?? null ) ) return [];
        $provider = IARF_Group_Contacts_Providers::get( (string) $link['provider'] );
        if ( null === $provider || ! IARF_Group_Contacts_Provider_Calls::writable( $provider ) ) return [];
        $role = $this->steward_role();
        if ( 'site_admin' !== $role && ! ( 'steward' === $role && false === ( $link['admin_only'] ?? null ) ) ) return [];
        if ( ! $this->can_edit_contact( (int) $link['contact_id'] ) ) return [];
        return array_values( array_diff( array_map( 'strval', (array) $link['owned'] ), [ 'parent_id', 'affiliations', 'kind' ] ) );
    }

    // --- Labels ---------------------------------------------------------

    /** @return array<int,array<string,mixed>> Every label of the group with its rules, keyed by id. */
    public function labels(): array {
        if ( null === $this->labels ) {
            $this->labels = IARF_Group_Contacts_Store::labels( $this->group_id );
        }
        return $this->labels;
    }

    /** Call after a label or its audiences changed during this request. */
    public function forget_labels(): void {
        $this->labels = null;
        $this->label_sets = null;
    }

    /**
     * Whether a label set keeps something from external services, which
     * makes its group a protected group. The one test of it from labels; the
     * agent guard asks the database the same question in one query.
     *
     * @param array<int,array<string,mixed>> $labels
     */
    public static function protects( array $labels ): bool {
        foreach ( $labels as $label ) {
            if ( ! empty( $label['kept_from_external'] ) ) return true;
        }
        return false;
    }

    /** Whether this group keeps some contacts from external services. */
    public function is_protected(): bool {
        return self::protects( $this->labels() );
    }

    /**
     * A label that narrows who sees or edits a record, keeps it from external
     * services, or is a sensitivity level, which narrows through the levels
     * below it.
     */
    public static function label_restricts( array $label ): bool {
        return ! empty( $label['view_restricted'] ) || ! empty( $label['edit_restricted'] ) || ! empty( $label['kept_from_external'] )
            || (int) ( $label['rank'] ?? 0 ) > 0;
    }

    /**
     * The labels of a set that external services never see: each one flagged
     * so, and every level at or above the lowest flagged level.
     *
     * @param array<int,array<string,mixed>> $labels
     * @return int[]
     */
    public static function kept_label_ids( array $labels ): array {
        $lowest = null;
        foreach ( $labels as $label ) {
            $rank = (int) ( $label['rank'] ?? 0 );
            if ( $rank > 0 && ! empty( $label['kept_from_external'] ) && ( null === $lowest || $rank < $lowest ) ) $lowest = $rank;
        }
        $ids = [];
        foreach ( $labels as $key => $label ) {
            $rank = (int) ( $label['rank'] ?? 0 );
            if ( ! empty( $label['kept_from_external'] ) || ( null !== $lowest && $rank >= $lowest ) ) {
                $ids[] = (int) ( $label['id'] ?? $key );
            }
        }
        sort( $ids );
        return $ids;
    }

    /**
     * Whether this person passes a label of the group, with the levels counted
     * cumulatively. A label outside the group's set is judged by its own rules.
     *
     * @param array<string,mixed> $label
     */
    public function passes_label( array $label, string $capability = 'view' ): bool {
        $id = (int) ( $label['id'] ?? 0 );
        if ( $id > 0 && isset( $this->labels()[ $id ] ) ) return $this->passes_label_id( $id, $capability );
        return $this->passes_own_rules( $label, $capability, ! empty( $label['kept_from_external'] ) );
    }

    /** The cumulative decision for one label of the group: an unknown id passes nothing. */
    public function passes_label_id( int $label_id, string $capability = 'view' ): bool {
        if ( ! isset( $this->labels()[ $label_id ] ) ) return false;
        $sets = $this->label_sets();
        if ( in_array( $label_id, $sets['hidden'], true ) ) return false;
        return 'edit' !== $capability || ! in_array( $label_id, $sets['edit_blocked'], true );
    }

    /** @return int[] Labels whose records this person never sees. */
    public function hidden_label_ids(): array {
        return $this->label_sets()['hidden'];
    }

    /** @return int[] Labels whose records this person sees but may not edit. */
    public function edit_blocked_label_ids(): array {
        return $this->label_sets()['edit_blocked'];
    }

    /** @return int[] The group's labels kept from external services. */
    public function effectively_kept_label_ids(): array {
        return $this->label_sets()['kept'];
    }

    /** @return array<int,int> The group's levels, label id to rank, lowest rank first. */
    public function ranked_labels(): array {
        $ranked = [];
        foreach ( $this->labels() as $id => $label ) {
            $rank = (int) ( $label['rank'] ?? 0 );
            if ( $rank > 0 ) $ranked[ (int) $id ] = $rank;
        }
        asort( $ranked );
        return $ranked;
    }

    /**
     * The highest level this person reaches, cumulatively: 0 when they fail
     * the lowest level or the group has none.
     */
    public function level_reach( string $capability = 'view' ): int {
        $reach = 0;
        foreach ( $this->ranked_labels() as $id => $rank ) {
            if ( ! $this->passes_label_id( $id, $capability ) ) break;
            $reach = $rank;
        }
        return $reach;
    }

    /**
     * One label judged alone: its audiences, and for an external request
     * whether it is kept from external services.
     *
     * @param array<string,mixed> $label
     */
    private function passes_own_rules( array $label, string $capability, bool $kept ): bool {
        if ( $this->is_external() && $kept ) return false;
        if ( $this->is_manager() ) return true;
        if ( ! empty( $label['view_restricted'] ) && ! $this->in_audience( (array) ( $label['view'] ?? [] ) ) ) return false;
        if ( 'edit' === $capability && ! empty( $label['edit_restricted'] ) && ! $this->in_audience( (array) ( $label['edit'] ?? [] ) ) ) return false;
        return true;
    }

    /**
     * Each label judged on its own rules, then the cumulative rule: failing a
     * level for viewing fails every higher level, and among the levels still
     * seen, failing one for editing fails every higher one for editing.
     *
     * @return array{hidden:int[],edit_blocked:int[],kept:int[]}
     */
    private function label_sets(): array {
        if ( null !== $this->label_sets ) return $this->label_sets;
        $labels = $this->labels();
        $kept = array_fill_keys( self::kept_label_ids( $labels ), true );
        $hidden = $blocked = [];
        foreach ( $labels as $id => $label ) {
            $id = (int) $id;
            if ( ! $this->passes_own_rules( $label, 'view', isset( $kept[ $id ] ) ) ) {
                $hidden[ $id ] = true;
            } elseif ( ! $this->passes_own_rules( $label, 'edit', isset( $kept[ $id ] ) ) ) {
                $blocked[ $id ] = true;
            }
        }

        $ranked = $this->ranked_labels();
        $lowest_hidden = null;
        foreach ( $ranked as $id => $rank ) {
            if ( isset( $hidden[ $id ] ) ) {
                $lowest_hidden = $rank;
                break;
            }
        }
        $lowest_blocked = null;
        foreach ( $ranked as $id => $rank ) {
            if ( null !== $lowest_hidden && $rank > $lowest_hidden ) {
                $hidden[ $id ] = true;
                unset( $blocked[ $id ] );
                continue;
            }
            if ( null !== $lowest_blocked && $rank > $lowest_blocked && ! isset( $hidden[ $id ] ) ) $blocked[ $id ] = true;
            if ( null === $lowest_blocked && isset( $blocked[ $id ] ) ) $lowest_blocked = $rank;
        }

        $hidden = array_map( 'intval', array_keys( $hidden ) );
        $blocked = array_map( 'intval', array_keys( $blocked ) );
        sort( $hidden );
        sort( $blocked );
        return $this->label_sets = [ 'hidden' => $hidden, 'edit_blocked' => $blocked, 'kept' => array_map( 'intval', array_keys( $kept ) ) ];
    }

    /**
     * Labels this person may be shown: never one they do not pass, and never a
     * label used only on records they cannot see. An unused label is shown,
     * so an editor can apply the plain label they just created.
     *
     * @return int[]
     */
    public function visible_label_ids(): array {
        global $wpdb;
        if ( ! $this->can_view() ) return [];
        $hidden = array_fill_keys( $this->hidden_label_ids(), true );
        $candidates = array_values( array_filter( array_map( 'intval', array_keys( $this->labels() ) ), static function ( $id ) use ( $hidden ) {
            return ! isset( $hidden[ $id ] );
        } ) );
        if ( ! $candidates || $this->is_manager() ) return $candidates;

        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $candidates );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and a list of intval() label ids.
        $used = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT label_id FROM {$map} WHERE label_id IN ( {$in} )" ) );
        $seen = array_map( 'intval', (array) $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table names, intval() ids and the policy's own fragment.
            "SELECT DISTINCT lm.label_id FROM {$map} lm INNER JOIN {$contacts} c ON c.id = lm.contact_id WHERE lm.label_id IN ( {$in} ) AND " . $this->visible_where( 'c' )
        ) );
        $used = array_fill_keys( $used, true );
        $seen = array_fill_keys( $seen, true );
        return array_values( array_filter( $candidates, static function ( $id ) use ( $used, $seen ) {
            return ! isset( $used[ $id ] ) || isset( $seen[ $id ] );
        } ) );
    }

    /**
     * Labels every new record of this kind receives, whoever creates it. At
     * most one of them is a level.
     *
     * @return int[]
     */
    public function default_label_ids( string $kind ): array {
        return self::default_labels_of( $this->labels(), $kind );
    }

    /**
     * The labels of a set flagged as defaults for this kind. Records the
     * reconcile creates take them too, with no person behind the policy.
     *
     * @param array<int,array<string,mixed>> $labels A group's labels, keyed by id.
     * @return int[]
     */
    public static function default_labels_of( array $labels, string $kind ): array {
        $flag = 'organisation' === $kind ? 'default_organisation' : 'default_person';
        $ids = [];
        foreach ( $labels as $id => $label ) {
            if ( ! empty( $label[ $flag ] ) ) $ids[] = (int) $id;
        }
        return $ids;
    }

    /**
     * Keep one level in a set of labels: the highest-ranked one, and every
     * label that is not a level. A new record that asks for one level and
     * receives a default one keeps the higher.
     *
     * @param array<int,array<string,mixed>> $labels    A group's labels, keyed by id.
     * @param int[]                          $label_ids
     * @return int[]
     */
    public static function one_level_of( array $labels, array $label_ids ): array {
        $label_ids = array_values( array_unique( array_map( 'intval', $label_ids ) ) );
        $top = 0;
        $top_rank = 0;
        foreach ( $label_ids as $label_id ) {
            $rank = (int) ( $labels[ $label_id ]['rank'] ?? 0 );
            if ( $rank > $top_rank ) {
                $top = $label_id;
                $top_rank = $rank;
            }
        }
        return array_values( array_filter( $label_ids, static function ( $label_id ) use ( $labels, $top ) {
            return (int) ( $labels[ $label_id ]['rank'] ?? 0 ) <= 0 || $label_id === $top;
        } ) );
    }

    // --- SQL filters ----------------------------------------------------

    /**
     * WHERE clause selecting the records this person may see, for a contacts
     * table joined under the given alias. Every list, count, search, lookup
     * and single-record test uses it.
     *
     * @param bool $trashed Select the trash instead, which only managers see.
     */
    public function visible_where( string $alias = 'c', bool $trashed = false ): string {
        return $this->record_clauses( $alias, $trashed, $this->can_view() );
    }

    /** WHERE clause selecting the records this person may edit. */
    public function editable_where( string $alias = 'c' ): string {
        $alias = self::alias( $alias );
        if ( ! $this->can_edit() ) return '1 = 0';

        $clauses = [ $this->visible_where( $alias ) ];
        $clauses[] = $this->without_labels_sql( $alias, $this->edit_blocked_label_ids(), 'el' );
        if ( ! $this->is_manager() ) {
            $clauses[] = "( {$alias}.edit_restricted = 0 OR " . $this->audience_exists_sql( 'contact', "{$alias}.id", 'edit', "{$alias}_ea" ) . ' )';
        }
        return '( ' . implode( ' AND ', array_filter( $clauses ) ) . ' )';
    }

    /**
     * WHERE clause selecting the history entries this person may see. The
     * query must join each entry to its record: an entry is never visible
     * without its record. $trashed selects the entries of records in the trash,
     * which only managers see.
     */
    public function entries_where( string $entry_alias = 'e', string $contact_alias = 'c', bool $include_deleted = false, bool $trashed = false ): string {
        $entry_alias = self::alias( $entry_alias );
        if ( ! $this->can_view() ) return '1 = 0';

        $clauses = [
            $this->visible_where( $contact_alias, $trashed ),
            $include_deleted ? '' : "{$entry_alias}.deleted_at IS NULL",
        ];
        // An entry's own level hides it from everyone the level hides, managers
        // reading through an external service included.
        $clauses[] = $this->entry_level_sql( $entry_alias );
        if ( ! $this->is_manager() ) {
            $clauses[] = "( {$entry_alias}.view_restricted = 0 OR " . $this->audience_exists_sql( 'entry', "{$entry_alias}.id", 'view', "{$entry_alias}_va" ) . ' )';
        }
        return '( ' . implode( ' AND ', array_filter( $clauses ) ) . ' )';
    }

    /** The part of entries_where() about an entry's own level; empty when no level is hidden. */
    public function entry_level_sql( string $entry_alias = 'e' ): string {
        $entry_alias = self::alias( $entry_alias );
        $hidden = $this->hidden_label_ids();
        if ( ! $hidden ) return '';
        return "( {$entry_alias}.label_id IS NULL OR {$entry_alias}.label_id NOT IN ( " . implode( ',', array_map( 'intval', $hidden ) ) . ' ) )';
    }

    /**
     * Reads the record each time it is asked, so a check repeated inside a
     * transaction sees the record as it stands then.
     *
     * @phpstan-impure
     */
    public function can_view_contact( int $contact_id, bool $trashed = false ): bool {
        return $this->contact_matches( $contact_id, $this->visible_where( 'c', $trashed ) );
    }

    /**
     * Whether this person would see the record if no statement stood in the
     * way. A lead is tested this way: the statement limits what a member may
     * read, so a member who has not accepted it still keeps the records they
     * lead.
     *
     * @phpstan-impure Reads the record each time, like can_view_contact().
     */
    public function would_view_contact( int $contact_id ): bool {
        return $this->contact_matches( $contact_id, $this->record_clauses( 'c', false, $this->would_view() ) );
    }

    /** @phpstan-impure Reads the record each time, like can_view_contact(). */
    public function can_edit_contact( int $contact_id ): bool {
        return $this->contact_matches( $contact_id, $this->editable_where( 'c' ) );
    }

    /**
     * The ids among these that this person may see, in the order given.
     *
     * @param int[] $contact_ids
     * @return int[]
     */
    public function visible_contact_ids( array $contact_ids ): array {
        return $this->ids_matching( $contact_ids, $this->visible_where( 'c' ) );
    }

    /**
     * The ids among these that would be visible if no statement stood in the
     * way, in the order given: would_view_contact() for each.
     *
     * @param int[] $contact_ids
     * @return int[]
     */
    public function would_view_contact_ids( array $contact_ids ): array {
        return $this->ids_matching( $contact_ids, $this->record_clauses( 'c', false, $this->would_view() ) );
    }

    /** @phpstan-impure Reads the entry and its record each time. */
    public function can_view_entry( int $entry_id ): bool {
        return $this->entry_is_visible( $entry_id, false );
    }

    /**
     * May this person see a history entry that was deleted and is still kept? Only restoring one
     * needs this: everything else treats a deleted entry as missing.
     */
    public function can_view_deleted_entry( int $entry_id ): bool {
        return $this->entry_is_visible( $entry_id, true );
    }

    private function entry_is_visible( int $entry_id, bool $include_deleted ): bool {
        global $wpdb;
        if ( $entry_id <= 0 || ! $this->can_view() ) return false;
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table names, intval() ids and the policy's own entries clause.
        return (bool) $wpdb->get_var( "SELECT 1 FROM {$entries} e INNER JOIN {$contacts} c ON c.id = e.contact_id WHERE e.id = " . (int) $entry_id . ' AND e.group_id = ' . (int) $this->group_id . ' AND ' . $this->entries_where( 'e', 'c', $include_deleted ) . ' LIMIT 1' );
    }

    /**
     * May this person change or delete a history entry they can see: managers
     * always; otherwise someone who may edit its record and either wrote the
     * entry or belongs to a group that lets every editor edit entries.
     *
     * @phpstan-impure
     */
    public function can_edit_entry( int $entry_id, int $contact_id, int $author_id, bool $deleted = false ): bool {
        if ( ! $this->writes_allowed() || ! $this->entry_is_visible( $entry_id, $deleted ) ) return false;
        if ( $this->is_manager() ) return true;
        if ( ! $this->can_edit_contact( $contact_id ) ) return false;
        // An entry's level limits who edits it as a level limits a record.
        if ( $this->entry_level_edit_blocked( $entry_id ) ) return false;
        return 'editors' === $this->settings['entry_editing'] || ( $author_id > 0 && $author_id === $this->user_id );
    }

    /**
     * The edit right of each entry on one record's list page: the answer of can_edit_entry() for every row,
     * settled with a fixed number of reads. The rows are entries of this record that the list already
     * showed this person, with their author and level as stored.
     *
     * @param array<int,array{id:int|string,created_by:int|string,label_id:int|string|null}> $rows
     * @return array<int,bool> Entry id to whether this person may change it.
     */
    public function entry_edit_rights( int $contact_id, array $rows, bool $trashed = false ): array {
        $writes = $this->writes_allowed() && ! $trashed;
        $manager = $writes && $this->is_manager();
        $record_editable = $writes && ! $manager && $this->can_edit_contact( $contact_id );
        $blocked = $record_editable ? $this->edit_blocked_label_ids() : [];
        $rights = [];
        foreach ( $rows as $row ) {
            $entry_id = (int) $row['id'];
            $label_id = (int) ( $row['label_id'] ?? 0 );
            $author_id = (int) $row['created_by'];
            $rights[ $entry_id ] = $manager || (
                $record_editable
                && ! ( $label_id > 0 && in_array( $label_id, $blocked, true ) )
                && ( 'editors' === $this->settings['entry_editing'] || ( $author_id > 0 && $author_id === $this->user_id ) )
            );
        }
        return $rights;
    }

    /** @phpstan-impure Reads the entry's level when some level is closed to this person for editing. */
    private function entry_level_edit_blocked( int $entry_id ): bool {
        global $wpdb;
        $blocked = $this->edit_blocked_label_ids();
        if ( ! $blocked ) return false;
        $level = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT label_id FROM %i WHERE id = %d', IARF_Group_Contacts_Schema::table( 'entries' ), $entry_id ) );
        return $level > 0 && in_array( $level, $blocked, true );
    }

    // --- The rule for changes -------------------------------------------

    /**
     * Check a replacement of the labels on a record the caller may edit.
     *
     * Plain labels come and go with any editor. A restricting label may be
     * added by someone allowed to add restrictions who passes it, and removed
     * only by someone who may loosen. A level is a restricting label; moving a
     * record up from one level to a higher one is raising it, not removing a
     * restriction. A record carries one level at most, hidden ones counted. A
     * label the caller cannot see behaves like one that does not exist.
     *
     * @param int[] $current_ids   Labels on the record now.
     * @param int[] $requested_ids Labels the caller wants on it.
     * @return array{add:int[],remove:int[]}|WP_Error
     */
    public function check_label_change( array $current_ids, array $requested_ids ) {
        $labels = $this->labels();
        $visible = array_fill_keys( $this->visible_label_ids(), true );
        $current_ids = array_values( array_unique( array_map( 'intval', $current_ids ) ) );
        $requested_ids = array_values( array_unique( array_map( 'intval', $requested_ids ) ) );

        foreach ( $requested_ids as $id ) {
            if ( ! isset( $labels[ $id ], $visible[ $id ] ) ) {
                return new WP_Error( 'contacts_label_unknown', __( 'One of these labels does not exist in this group.', 'iarf-network' ), [ 'status' => 400 ] );
            }
        }
        // A label the caller cannot see stays where it is: the request can
        // neither name it nor drop it.
        $kept = array_values( array_filter( $current_ids, static function ( $id ) use ( $visible ) {
            return ! isset( $visible[ $id ] );
        } ) );
        $add = array_values( array_diff( $requested_ids, $current_ids ) );
        $remove = array_values( array_diff( $current_ids, $requested_ids, $kept ) );

        $levels = [];
        foreach ( array_values( array_unique( array_merge( array_diff( $current_ids, $remove ), $add ) ) ) as $id ) {
            if ( (int) ( $labels[ $id ]['rank'] ?? 0 ) > 0 ) $levels[] = $id;
        }
        if ( count( $levels ) > 1 ) return self::one_level_error();

        $raised_to = 0;
        foreach ( $add as $id ) {
            $raised_to = max( $raised_to, (int) ( $labels[ $id ]['rank'] ?? 0 ) );
            if ( ! self::label_restricts( $labels[ $id ] ) ) continue;
            if ( ! $this->can_add_restrictions() ) {
                return new WP_Error( 'contacts_restriction_forbidden', __( 'Only managers can add restrictions in this group.', 'iarf-network' ), [ 'status' => 403 ] );
            }
            if ( ! $this->passes_label_id( $id, 'edit' ) ) {
                return new WP_Error( 'contacts_restriction_excludes_you', __( 'You can only add a restriction that still includes you.', 'iarf-network' ), [ 'status' => 403 ] );
            }
        }
        foreach ( $remove as $id ) {
            $rank = (int) ( $labels[ $id ]['rank'] ?? 0 );
            // Leaving a level for a higher one in the same request raises the record.
            if ( $rank > 0 && $raised_to > $rank ) continue;
            if ( self::label_restricts( $labels[ $id ] ) && ! $this->can_loosen() ) {
                return new WP_Error( 'contacts_restriction_forbidden', __( 'Only a manager can remove a restricting label, in the app.', 'iarf-network' ), [ 'status' => 403 ] + $this->loosen_refusal() );
            }
        }
        return [ 'add' => $add, 'remove' => $remove ];
    }

    public static function one_level_error(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_one_level', __( 'A record can carry only one sensitivity level.', 'iarf-network' ), 400, [ 'field' => 'labels' ] );
    }

    /**
     * Check a change to the audience of a record (view or edit) or of a
     * history entry (view).
     *
     * Going from unrestricted to restricted is tightening: allowed to anyone
     * who may add restrictions, provided the new audience still includes
     * them. Any change to an existing restriction, lifting it included, is
     * loosening: a manager, in the app.
     *
     * @param array{restricted:bool,roles?:string[],users?:int[]} $current
     * @param array{restricted:bool,roles?:string[],users?:int[]} $requested
     * @return string|WP_Error 'none', 'restrict' or 'loosen'.
     */
    public function check_restriction_change( array $current, array $requested ) {
        $current_restricted = ! empty( $current['restricted'] );
        $requested_restricted = ! empty( $requested['restricted'] );
        $current_audience = IARF_Group_Contacts_Store::normalise_audience( $current );
        $requested_audience = IARF_Group_Contacts_Store::normalise_audience( $requested );

        if ( ! $current_restricted && ! $requested_restricted ) return 'none';
        if ( $current_restricted && $requested_restricted && $current_audience === $requested_audience ) return 'none';

        if ( $current_restricted ) {
            if ( ! $this->can_loosen() ) {
                return new WP_Error( 'contacts_restriction_forbidden', __( 'Only a manager can change or remove a restriction, in the app.', 'iarf-network' ), [ 'status' => 403 ] + $this->loosen_refusal() );
            }
            return 'loosen';
        }
        if ( ! $this->can_add_restrictions() ) {
            return new WP_Error( 'contacts_restriction_forbidden', __( 'Only managers can add restrictions in this group.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if ( ! $this->is_manager() && ! $this->in_audience( $requested_audience ) ) {
            return new WP_Error( 'contacts_restriction_excludes_you', __( 'You can only add a restriction that still includes you.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        return 'restrict';
    }

    /**
     * An audience may name known roles and current members of the group only.
     *
     * @param mixed $audience
     * @return array{roles:string[],users:int[]}|WP_Error
     */
    public function validate_audience( $audience ) {
        $raw_users = is_array( $audience ) ? (array) ( $audience['users'] ?? [] ) : [];
        $raw_roles = is_array( $audience ) ? (array) ( $audience['roles'] ?? [] ) : [];
        $normalised = IARF_Group_Contacts_Store::normalise_audience( $audience );
        if ( count( $normalised['roles'] ) !== count( array_unique( array_map( 'strval', $raw_roles ) ) ) ) {
            return new WP_Error( 'contacts_audience_invalid', __( 'An audience can name members, moderators and people only.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $members = array_fill_keys( IARF_Group_Contacts_Store::current_member_ids( $this->group_id, ! empty( $this->settings['include_inherited'] ) ), true );
        if ( count( $normalised['users'] ) !== count( array_unique( array_map( 'intval', $raw_users ) ) ) ) {
            return new WP_Error( 'contacts_audience_invalid', __( 'An audience can name current members of this group only.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        foreach ( $normalised['users'] as $user_id ) {
            if ( ! isset( $members[ $user_id ] ) ) {
                return new WP_Error( 'contacts_audience_invalid', __( 'An audience can name current members of this group only.', 'iarf-network' ), [ 'status' => 400 ] );
            }
        }
        return $normalised;
    }

    // --- Explaining it --------------------------------------------------

    /**
     * Who can see a record the caller can see: the audiences it must pass,
     * and the people who always see everything. A level is seen only by those
     * who also pass every level below it, so the restricting labels include
     * the levels under the record's own.
     *
     * @return array<string,mixed> User ids are returned as ids; the caller resolves names.
     */
    public function who_can_see( int $contact_id ): array {
        global $wpdb;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $restricted = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT view_restricted FROM %i WHERE id = %d AND group_id = %d", $contacts, $contact_id, $this->group_id ) );
        $label_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT label_id FROM %i WHERE contact_id = %d", $map, $contact_id ) ) );
        $labels = $this->labels();
        $kept_ids = array_fill_keys( $this->effectively_kept_label_ids(), true );
        $ranks = $this->ranked_labels();
        $top = 0;
        foreach ( $label_ids as $id ) $top = max( $top, $ranks[ $id ] ?? 0 );
        $applying = array_unique( array_merge( $label_ids, array_keys( array_filter( $ranks, static fn( int $rank ): bool => $rank <= $top ) ) ) );
        usort( $applying, static fn( int $a, int $b ): int => [ $ranks[ $a ] ?? 0, $a ] <=> [ $ranks[ $b ] ?? 0, $b ] );
        $restricting = [];
        $kept = false;
        foreach ( $label_ids as $id ) {
            if ( isset( $labels[ $id ], $kept_ids[ $id ] ) ) $kept = true;
        }
        foreach ( $applying as $id ) {
            if ( ! isset( $labels[ $id ] ) || empty( $labels[ $id ]['view_restricted'] ) ) continue;
            $restricting[] = [ 'id' => $id, 'label' => $labels[ $id ]['label'] ] + $labels[ $id ]['view'];
        }
        return [
            'group'              => $this->audiences['view'],
            'labels'             => $restricting,
            'record'             => $restricted ? IARF_Group_Contacts_Store::audience( 'contact', $contact_id, 'view' ) : null,
            'managers'           => $this->audiences['manage'],
            'always'             => [ 'group_admins', 'managers', 'site_administrators' ],
            'kept_from_external' => $kept,
            'include_inherited'  => ! empty( $this->settings['include_inherited'] ),
        ];
    }

    // --- Internals ------------------------------------------------------

    private function contact_matches( int $contact_id, string $where ): bool {
        global $wpdb;
        if ( $contact_id <= 0 || '1 = 0' === $where ) return false;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name, an intval() id and the policy's own where fragment.
        return (bool) $wpdb->get_var( "SELECT 1 FROM {$contacts} c WHERE c.id = " . (int) $contact_id . " AND {$where} LIMIT 1" );
    }

    /**
     * The record clauses of visible_where(), given whether this person may
     * open the directory. The record's own rules do not depend on the
     * statement, so a lead's test passes would_view() in place of can_view().
     */
    private function record_clauses( string $alias, bool $trashed, bool $may_open ): string {
        $alias = self::alias( $alias );
        if ( ! $may_open || ( $trashed && ! $this->is_manager() ) ) return '1 = 0';

        $clauses = [
            "{$alias}.group_id = " . (int) $this->group_id,
            $trashed ? "{$alias}.deleted_at IS NOT NULL" : "{$alias}.deleted_at IS NULL",
        ];
        $clauses[] = $this->without_labels_sql( $alias, $this->hidden_label_ids(), 'hl' );
        if ( ! $this->is_manager() ) {
            $clauses[] = "( {$alias}.view_restricted = 0 OR " . $this->audience_exists_sql( 'contact', "{$alias}.id", 'view', "{$alias}_va" ) . ' )';
        }
        return '( ' . implode( ' AND ', array_filter( $clauses ) ) . ' )';
    }

    /**
     * @param int[]  $contact_ids
     * @param string $where       A clause from record_clauses() or visible_where().
     * @return int[] The ids that match, in the order given.
     */
    private function ids_matching( array $contact_ids, string $where ): array {
        global $wpdb;
        $contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ) ) ) );
        if ( ! $contact_ids || '1 = 0' === $where ) return [];
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $contact_ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name, a list of intval() ids and the policy's own fragment.
        $seen = array_fill_keys( array_map( 'intval', (array) $wpdb->get_col( "SELECT c.id FROM {$contacts} c WHERE c.id IN ( {$in} ) AND " . $where ) ), true );
        return array_values( array_filter( $contact_ids, static function ( $id ) use ( $seen ) {
            return isset( $seen[ $id ] );
        } ) );
    }

    /** @param int[] $label_ids */
    private function without_labels_sql( string $alias, array $label_ids, string $suffix ): string {
        $label_ids = array_values( array_filter( array_map( 'intval', $label_ids ) ) );
        if ( ! $label_ids ) return '';
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $inner = "{$alias}_{$suffix}";
        return "NOT EXISTS ( SELECT 1 FROM {$map} {$inner} WHERE {$inner}.contact_id = {$alias}.id AND {$inner}.label_id IN ( " . implode( ',', $label_ids ) . ' ) )';
    }

    /** Whether an audience row of the object admits this person: one of their roles, or their own id. */
    private function audience_exists_sql( string $object_type, string $id_expression, string $capability, string $alias ): string {
        if ( ! $this->is_member() ) return '1 = 0';
        $audiences = IARF_Group_Contacts_Schema::table( 'audiences' );
        $principals = [
            "( {$alias}.principal_type = 'role' AND {$alias}.principal IN ( '" . implode( "', '", $this->roles() ) . "' ) )",
            "( {$alias}.principal_type = 'user' AND {$alias}.principal = '" . (int) $this->user_id . "' )",
        ];
        return "EXISTS ( SELECT 1 FROM {$audiences} {$alias} WHERE {$alias}.object_type = '{$object_type}' AND {$alias}.object_id = {$id_expression} AND {$alias}.capability = '{$capability}' AND ( " . implode( ' OR ', $principals ) . ' ) )';
    }

    private static function alias( string $alias ): string {
        if ( ! preg_match( '/^[a-z][a-z0-9_]{0,20}$/', $alias ) ) {
            throw new InvalidArgumentException( 'Invalid contacts table alias.' );
        }
        return $alias;
    }
}
