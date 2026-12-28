<?php
/**
 * Calendar REST API Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Controller extends WP_REST_Controller {

    /**
     * Namespace for the REST API.
     *
     * @var string
     */
    protected $namespace = 'iarf-cal/v1';

    /**
     * Rest base for the routes.
     *
     * @var string
     */
    protected $rest_base = 'events';

    /**
     * Constructor.
     */
    public function __construct() {
        $this->load_controllers();
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    /**
     * Load all REST API controllers.
     */
    public function load_controllers() {
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-events-controller.php';
        if (IARF_Cal_Worship_Catalogue::available()) {
            require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-worship-series-preview-controller.php';
        }
        require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-roster-operations.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-roster-controller.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-taxonomies-controller.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-subscriptions-controller.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-users-controller.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-settings-controller.php';
        require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-widgets-controller.php';

        $GLOBALS['iarf_cal_events_controller'] = new IARF_Cal_REST_Events_Controller();
        if (IARF_Cal_Worship_Catalogue::available()) {
            new IARF_Cal_REST_Worship_Series_Preview_Controller();
        }
        new IARF_Cal_REST_Roster_Controller();
        new IARF_Cal_REST_Taxonomies_Controller();
        new IARF_Cal_REST_Subscriptions_Controller();
        new IARF_Cal_REST_Users_Controller();
        new IARF_Cal_REST_Settings_Controller();
        new IARF_Cal_REST_Widgets_Controller();
    }

    /**
     * Register the routes for the objects of the controller.
     */
    public function register_routes() {
        // All routes have been moved to their respective controllers.
        // This class now only acts as a loader.
    }
}
