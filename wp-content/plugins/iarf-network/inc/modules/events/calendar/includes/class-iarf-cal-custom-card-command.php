<?php
/**
 * The custom card was saved with the backslashes WordPress adds to posted values, so each save before the fix added
 * a level in front of every quote. This removes one level from the stored card, the same way the settings save now
 * does, and reports how many backslashes remain. Run it again while it reports some.
 *
 *   wp iarf-cal custom-card           Counts what one level removes and changes nothing.
 *   wp iarf-cal custom-card --apply   Stores the card with that level removed.
 */
class IARF_Cal_Custom_Card_Command {
    const OPTION = 'iarf_cal_custom_card_content';

    /**
     * @param array $args       Positional arguments; none are used.
     * @param array $assoc_args Associative arguments; `apply` stores the card.
     */
    public function __invoke($args, $assoc_args) {
        $stored = (string) get_option(self::OPTION, '');
        $before = substr_count($stored, '\\');
        if (0 === $before) {
            self::line('The custom card has no backslashes to remove.');
            return;
        }

        $unslashed = wp_kses_post(wp_unslash($stored));
        $after = substr_count($unslashed, '\\');
        $removed = $before - $after;

        if (!isset($assoc_args['apply'])) {
            self::line(sprintf(
                'The custom card has %d backslashes; one level removes %d of them, and %d would remain. Nothing was changed. Run again with --apply to store the card with that level removed.',
                $before,
                $removed,
                $after
            ));
            return;
        }

        if (!update_option(self::OPTION, $unslashed)) {
            WP_CLI::error('The custom card could not be stored. Nothing was changed.');
        }
        self::line($after > 0
            ? sprintf('Stored. %d backslashes remain; run again with --apply to remove the next level.', $after)
            : 'Stored. No backslashes remain.');
    }

    private static function line($text) {
        if (class_exists('WP_CLI')) {
            WP_CLI::line($text);
        }
    }
}
