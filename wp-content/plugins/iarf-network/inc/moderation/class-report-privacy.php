<?php
/**
 * The part of the report records that the personal data register cannot describe by a column: the reports about a member's
 * profile. The reporter's and the author's columns are cleared by their own entries in the register.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Privacy {
    /**
     * Erasing a member: the open reports about their profile close as gone, and the notes that reporters wrote about them are
     * emptied, because those notes are about a person whose data is erased. The rows stay as the record of the case.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
     */
    public static function erase_about_member( int $user_id, string $email, int $page, bool $account = false ): array {
        unset( $email, $account );
        // A site without the table has no reports to clear, and the answer must not read as a failure.
        if ( $user_id <= 0 || $page > 1 || ! IARF_Report_Store::available() ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );

        $closed  = IARF_Report_Service::close_erased_member( $user_id );
        $cleared = IARF_Report_Store::clear_notes_about( 'member', $user_id );
        $kept    = IARF_Report_Store::count_about( 'member', $user_id );
        if ( $closed && false !== $cleared ) {
            return IARF_Personal_Data_Support::erase_result( $cleared > 0, $kept > 0, [], true );
        }
        return IARF_Personal_Data_Support::erase_result(
            false,
            $kept > 0,
            [ __( 'Reports about this member could not be updated. Please try again.', 'iarf-network' ) ],
            false
        );
    }
}
