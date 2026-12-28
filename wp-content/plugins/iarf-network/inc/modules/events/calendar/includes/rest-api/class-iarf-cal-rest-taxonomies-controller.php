<?php
/**
 * Calendar REST API Taxonomies Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Taxonomies_Controller extends WP_REST_Controller {

    protected $namespace = 'iarf-cal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        // Categories
        register_rest_route($this->namespace, '/categories', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_categories'), 'permission_callback' => '__return_true', 'iarf_mcp' => array('summary' => 'List ordered calendar categories.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_category'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('category_name' => array('type' => 'string', 'required' => true), 'kind' => array('type' => 'string', 'enum' => array('', 'deadline', 'course'))), 'iarf_mcp' => array('summary' => 'Create a calendar category.', 'semantics' => 'create')),
        ));
        register_rest_route($this->namespace, '/categories/(?P<id>[\d]+)', array(
            array('methods' => WP_REST_Server::EDITABLE, 'callback' => array($this, 'update_category'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('category_name' => array('type' => 'string', 'required' => true), 'kind' => array('type' => 'string', 'enum' => array('', 'deadline', 'course'))), 'iarf_mcp' => array('summary' => 'Rename a calendar category.', 'semantics' => 'merge', 'patch_supported' => false)),
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array($this, 'delete_category'), 'permission_callback' => array($this, 'permissions_check'), 'iarf_mcp' => array('summary' => 'Delete an unused calendar category.', 'side_effects' => 'Fails while any event still uses the category.')),
        ));
        register_rest_route($this->namespace, '/categories/reorder', array(
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'reorder_categories'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('items' => array('type' => 'array', 'required' => true)), 'iarf_mcp' => array('summary' => 'Replace calendar category display order.', 'semantics' => 'replace', 'replacement_fields' => array('items'))),
        ));

        // Organisers
        register_rest_route($this->namespace, '/organisers', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_organisers'), 'permission_callback' => '__return_true', 'iarf_mcp' => array('summary' => 'List ordered calendar organisers.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_organiser'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('organiser_name' => array('type' => 'string', 'required' => true), 'organiser_type' => array('type' => 'string', 'required' => true)), 'iarf_mcp' => array('summary' => 'Create a calendar organiser.', 'semantics' => 'create')),
        ));
        register_rest_route($this->namespace, '/organisers/(?P<id>[\d]+)', array(
            array('methods' => WP_REST_Server::EDITABLE, 'callback' => array($this, 'update_organiser'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('organiser_name' => array('type' => 'string', 'required' => true)), 'iarf_mcp' => array('summary' => 'Rename a calendar organiser.', 'semantics' => 'merge', 'patch_supported' => false)),
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array($this, 'delete_organiser'), 'permission_callback' => array($this, 'permissions_check'), 'iarf_mcp' => array('summary' => 'Delete an unused calendar organiser.', 'side_effects' => 'Fails while an event references the organiser.')),
        ));
        register_rest_route($this->namespace, '/organisers/reorder', array(
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'reorder_organisers'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('items' => array('type' => 'array', 'required' => true)), 'iarf_mcp' => array('summary' => 'Replace calendar organiser display order.', 'semantics' => 'replace', 'replacement_fields' => array('items'))),
        ));

        // Organiser Types
        register_rest_route($this->namespace, '/organiser-types', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_types'), 'permission_callback' => '__return_true', 'iarf_mcp' => array('summary' => 'List calendar organiser types.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_type'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('name' => array('type' => 'string', 'required' => true)), 'iarf_mcp' => array('summary' => 'Create a calendar organiser type.', 'semantics' => 'create')),
        ));
        register_rest_route($this->namespace, '/organiser-types/(?P<id>[\d]+)', array(
            array('methods' => WP_REST_Server::EDITABLE, 'callback' => array($this, 'update_type'), 'permission_callback' => array($this, 'permissions_check'), 'args' => array('name' => array('type' => 'string', 'required' => true)), 'iarf_mcp' => array('summary' => 'Rename a calendar organiser type.', 'semantics' => 'merge', 'patch_supported' => false)),
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array($this, 'delete_type'), 'permission_callback' => array($this, 'permissions_check'), 'iarf_mcp' => array('summary' => 'Delete an unused calendar organiser type.', 'side_effects' => 'Fails while organisers still reference the type.')),
        ));
    }

    public function permissions_check($request) {
        return current_user_can('edit_posts');
    }

    public function get_categories($request) {
        return new WP_REST_Response(IARF_Cal_Database::get_categories(), 200);
    }

    public function create_category($request) {
        global $wpdb;
        $name = sanitize_text_field($request['category_name']);
        if (empty($name)) return new WP_Error('rest_invalid_param', __('Name cannot be empty.', 'iarf-network'), array('status' => 400));

        $table = $wpdb->prefix . 'iarf_cal_categories';
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE category_name = %s", $name))) {
            return new WP_Error('rest_term_exists', __('Category already exists.', 'iarf-network'), array('status' => 400));
        }

        $max_order = $wpdb->get_var("SELECT MAX(category_order) FROM $table");
        $data = array('category_name' => $name, 'category_order' => ($max_order ? $max_order + 1 : 0), 'kind' => (string) ($request['kind'] ?? ''));

        if ($wpdb->insert($table, $data)) {
            $data['id'] = $wpdb->insert_id;
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response($data, 201);
        }
        return new WP_Error('rest_db_error', __('Failed to add item.', 'iarf-network'), array('status' => 500));
    }

    public function update_category($request) {
        global $wpdb;
        $id = (int) $request['id'];
        $name = sanitize_text_field($request['category_name']);
        if (empty($name)) return new WP_Error('rest_invalid_param', __('Name cannot be empty.', 'iarf-network'), array('status' => 400));

        $table = $wpdb->prefix . 'iarf_cal_categories';
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE category_name = %s AND id != %d", $name, $id))) {
            return new WP_Error('rest_term_exists', __('Category already exists.', 'iarf-network'), array('status' => 400));
        }

        $changes = array('category_name' => $name);
        if (isset($request['kind'])) {
            $changes['kind'] = (string) $request['kind'];
        }
        if ($wpdb->update($table, $changes, array('id' => $id)) !== false) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id)), 200);
        }
        return new WP_Error('rest_db_error', __('Failed to update item.', 'iarf-network'), array('status' => 500));
    }

    public function delete_category($request) {
        global $wpdb;
        $id = (int) $request['id'];
        if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_events WHERE category_id = %d", $id)) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete category in use by events.', 'iarf-network'), array('status' => 400));
        }

        if ($wpdb->delete($wpdb->prefix . 'iarf_cal_categories', array('id' => $id))) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response(array('deleted' => true, 'id' => $id), 200);
        }
        return new WP_Error('rest_db_error', __('Failed to delete item.', 'iarf-network'), array('status' => 500));
    }

    public function reorder_categories($request) {
        return $this->reorder_taxonomies('category', $request['items']);
    }

    public function get_organisers($request) {
        return new WP_REST_Response(IARF_Cal_Database::get_organisers(), 200);
    }

    public function create_organiser($request) {
        global $wpdb;
        $name = sanitize_text_field($request['organiser_name']);
        $type = sanitize_key($request['organiser_type']);
        if (empty($name)) return new WP_Error('rest_invalid_param', __('Name cannot be empty.', 'iarf-network'), array('status' => 400));
        if (empty($type)) return new WP_Error('rest_invalid_param', __('Organiser type is required.', 'iarf-network'), array('status' => 400));

        $table = $wpdb->prefix . 'iarf_cal_organisers';
        if (!$this->organiser_type_exists($type)) {
            return new WP_Error('rest_invalid_param', __('Organiser type does not exist.', 'iarf-network'), array('status' => 400));
        }

        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE organiser_name = %s", $name))) {
            return new WP_Error('rest_term_exists', __('Organiser already exists.', 'iarf-network'), array('status' => 400));
        }

        $max_order = $wpdb->get_var($wpdb->prepare("SELECT MAX(organiser_order) FROM $table WHERE organiser_type = %s", $type));
        $data = array('organiser_name' => $name, 'organiser_type' => $type, 'organiser_order' => ($max_order ? $max_order + 1 : 0));

        if ($wpdb->insert($table, $data)) {
            $data['id'] = $wpdb->insert_id;
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response($data, 201);
        }
        return new WP_Error('rest_db_error', __('Failed to add item.', 'iarf-network'), array('status' => 500));
    }

    public function update_organiser($request) {
        global $wpdb;
        $id = (int) $request['id'];
        $name = sanitize_text_field($request['organiser_name']);
        if (empty($name)) return new WP_Error('rest_invalid_param', __('Name cannot be empty.', 'iarf-network'), array('status' => 400));

        $table = $wpdb->prefix . 'iarf_cal_organisers';
        $organiser = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
        if (!$organiser) return new WP_Error('rest_not_found', __('Organiser not found.', 'iarf-network'), array('status' => 404));

        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE organiser_name = %s AND id != %d", $name, $id))) {
            return new WP_Error('rest_term_exists', __('Organiser already exists.', 'iarf-network'), array('status' => 400));
        }

        $wpdb->query('START TRANSACTION');
        $updated = $wpdb->update($table, array('organiser_name' => $name), array('id' => $id));
        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('rest_db_error', __('Failed to update item.', 'iarf-network'), array('status' => 500));
        }

        if ($organiser->organiser_name !== $name) {
            $reference_update = $this->rename_organiser_references($organiser->organiser_name, $name);
            if (is_wp_error($reference_update)) {
                $wpdb->query('ROLLBACK');
                return $reference_update;
            }
        }

        $wpdb->query('COMMIT');
        iarf_cal_bump_public_cache_version();
        return new WP_REST_Response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id)), 200);
    }

    public function delete_organiser($request) {
        global $wpdb;
        $id = (int) $request['id'];
        $table = $wpdb->prefix . 'iarf_cal_organisers';
        $organiser = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));

        if (!$organiser) return new WP_Error('rest_not_found', __('Organiser not found.', 'iarf-network'), array('status' => 404));

        if ($this->count_event_organiser_references($organiser->organiser_name) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete organiser in use by events.', 'iarf-network'), array('status' => 400));
        }
        if ($this->count_saved_organiser_references($organiser->organiser_name) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete organiser in use by saved filters or widgets.', 'iarf-network'), array('status' => 400));
        }

        if ($wpdb->delete($table, array('id' => $id))) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response(array('deleted' => true, 'id' => $id), 200);
        }
        return new WP_Error('rest_db_error', __('Failed to delete item.', 'iarf-network'), array('status' => 500));
    }

    public function get_types($request) {
        return new WP_REST_Response(IARF_Cal_Database::get_organiser_types(), 200);
    }

    public function create_type($request) {
        global $wpdb;
        $name = sanitize_text_field($request['name']);
        if (empty($name)) return new WP_Error('rest_invalid_param', 'Name cannot be empty', array('status' => 400));

        $slug = sanitize_title($name);
        if (empty($slug)) return new WP_Error('rest_invalid_param', 'Type slug cannot be empty', array('status' => 400));
        $table = $wpdb->prefix . 'iarf_cal_organiser_types';
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE slug = %s OR name = %s", $slug, $name))) {
            return new WP_Error('rest_term_exists', __('Organiser type already exists.', 'iarf-network'), array('status' => 400));
        }
        $max_order = $wpdb->get_var("SELECT MAX(type_order) FROM $table");

        if ($wpdb->insert($table, array('slug' => $slug, 'name' => $name, 'type_order' => ($max_order ? $max_order + 1 : 0)))) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response(array('id' => $wpdb->insert_id, 'slug' => $slug, 'name' => $name), 201);
        }
        return new WP_Error('rest_db_error', 'Failed to add type.', array('status' => 500));
    }

    public function update_type($request) {
        global $wpdb;
        $id = (int) $request['id'];
        $name = sanitize_text_field($request['name']);
        if (empty($name)) return new WP_Error('rest_invalid_param', 'Name cannot be empty', array('status' => 400));

        $table = $wpdb->prefix . 'iarf_cal_organiser_types';
        if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id = %d", $id))) {
            return new WP_Error('rest_not_found', __('Organiser type not found.', 'iarf-network'), array('status' => 404));
        }
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE name = %s AND id != %d", $name, $id))) {
            return new WP_Error('rest_term_exists', __('Organiser type already exists.', 'iarf-network'), array('status' => 400));
        }

        if ($wpdb->update($table, array('name' => $name), array('id' => $id)) !== false) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id)), 200);
        }
        return new WP_Error('rest_db_error', 'Failed to update type.', array('status' => 500));
    }

    public function delete_type($request) {
        global $wpdb;
        $id = (int) $request['id'];
        $table = $wpdb->prefix . 'iarf_cal_organiser_types';
        $type = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
        if (!$type) return new WP_Error('rest_not_found', __('Organiser type not found.', 'iarf-network'), array('status' => 404));

        if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_organisers WHERE organiser_type = %s", $type->slug)) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete organiser type while organisers use it.', 'iarf-network'), array('status' => 400));
        }
        if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_events WHERE organiser_type = %s", $type->slug)) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete organiser type while events use it.', 'iarf-network'), array('status' => 400));
        }
        if ($this->count_saved_organiser_type_references($type->slug) > 0) {
            return new WP_Error('rest_term_in_use', __('Cannot delete organiser type while saved widgets use it.', 'iarf-network'), array('status' => 400));
        }

        if ($wpdb->delete($table, array('id' => $id))) {
            iarf_cal_bump_public_cache_version();
            return new WP_REST_Response(array('deleted' => true, 'id' => $id), 200);
        }
        return new WP_Error('rest_db_error', 'Failed to delete type.', array('status' => 500));
    }

    private function organiser_type_exists($slug) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_organiser_types';
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE slug = %s", $slug));
    }

    private function table_exists($table) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    }

    private function rename_organiser_references($old_name, $new_name) {
        global $wpdb;

        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $event_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, organiser_detail, organisers FROM $events_table WHERE FIND_IN_SET(%s, REPLACE(COALESCE(NULLIF(organisers, ''), organiser_detail), ', ', ','))",
            $old_name
        ));
        foreach ($event_rows as $event_row) {
            $names = IARF_Cal_Database::get_event_organisers($event_row);
            foreach ($names as $index => $name) {
                if ($name === $old_name) {
                    $names[$index] = $new_name;
                }
            }
            $names = IARF_Cal_Database::normalize_organiser_names($names);
            $updated = $wpdb->update(
                $events_table,
                array(
                    'organisers'       => IARF_Cal_Database::organisers_to_storage($names),
                    'organiser_detail' => IARF_Cal_Database::organisers_to_display($names),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ),
                array('id' => (int) $event_row->id)
            );
            if ($updated === false) {
                return new WP_Error('rest_db_error', __('Failed to update event organiser references.', 'iarf-network'), array('status' => 500));
            }
        }

        foreach (array($wpdb->prefix . 'iarf_cal_subscriptions', $wpdb->prefix . 'iarf_cal_reminder_subscriptions') as $table) {
            $result = $this->rename_organiser_in_filter_table($table, $old_name, $new_name);
            if (is_wp_error($result)) {
                return $result;
            }
        }

        return $this->rename_organiser_in_widgets($old_name, $new_name);
    }

    private function rename_organiser_in_filter_table($table, $old_name, $new_name) {
        global $wpdb;

        if (!$this->table_exists($table)) {
            return true;
        }

        $rows = $wpdb->get_results("SELECT id, organisers FROM $table WHERE organisers IS NOT NULL AND organisers <> ''");
        foreach ($rows as $row) {
            $rewritten = $this->replace_csv_value($row->organisers, $old_name, $new_name);
            if ($rewritten !== $row->organisers && $wpdb->update($table, array('organisers' => $rewritten, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => (int) $row->id)) === false) {
                return new WP_Error('rest_db_error', __('Failed to update saved organiser filters.', 'iarf-network'), array('status' => 500));
            }
        }

        return true;
    }

    private function replace_csv_value($csv, $old_value, $new_value) {
        $parts = explode(',', (string) $csv);
        $rewritten = array();

        foreach ($parts as $part) {
            $value = trim($part);
            if ($value === '') {
                continue;
            }
            if ($value === $old_value) {
                $value = $new_value;
            }
            if (!in_array($value, $rewritten, true)) {
                $rewritten[] = $value;
            }
        }

        return implode(',', $rewritten);
    }

    private function rename_organiser_in_widgets($old_name, $new_name) {
        global $wpdb;

        $table = $wpdb->prefix . 'iarf_cal_widgets';
        if (!$this->table_exists($table)) {
            return true;
        }

        $rows = $wpdb->get_results("SELECT id, shortcode, config FROM $table");
        foreach ($rows as $row) {
            $shortcode = $this->replace_shortcode_attribute_value($row->shortcode, 'organiser', $old_name, $new_name);
            $config = $this->replace_json_config_value($row->config, 'organiser', $old_name, $new_name);

            if (($shortcode !== $row->shortcode || $config !== $row->config) && $wpdb->update($table, array('shortcode' => $shortcode, 'config' => $config), array('id' => (int) $row->id)) === false) {
                return new WP_Error('rest_db_error', __('Failed to update saved widgets.', 'iarf-network'), array('status' => 500));
            }
        }

        return true;
    }

    private function replace_shortcode_attribute_value($shortcode, $attribute, $old_value, $new_value) {
        $pattern = '/(\b' . preg_quote($attribute, '/') . '\s*=\s*["\'])' . preg_quote($old_value, '/') . '(["\'])/';
        return preg_replace_callback(
            $pattern,
            function ($matches) use ($new_value) {
                return $matches[1] . $new_value . $matches[2];
            },
            (string) $shortcode
        );
    }

    private function replace_json_config_value($config, $key, $old_value, $new_value) {
        $decoded = json_decode((string) $config, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || !isset($decoded[$key]) || $decoded[$key] !== $old_value) {
            return (string) $config;
        }

        $decoded[$key] = $new_value;
        return wp_json_encode($decoded);
    }

    private function count_event_organiser_references($name) {
        global $wpdb;

        $events_table = $wpdb->prefix . 'iarf_cal_events';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $events_table WHERE FIND_IN_SET(%s, REPLACE(COALESCE(NULLIF(organisers, ''), organiser_detail), ', ', ','))",
            $name
        ));
    }

    private function count_saved_organiser_references($name) {
        global $wpdb;

        $count = 0;
        foreach (array($wpdb->prefix . 'iarf_cal_subscriptions', $wpdb->prefix . 'iarf_cal_reminder_subscriptions') as $table) {
            if ($this->table_exists($table)) {
                $count += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE FIND_IN_SET(%s, organisers)", $name));
            }
        }

        return $count + $this->count_saved_widget_references('organiser', $name);
    }

    private function count_saved_organiser_type_references($slug) {
        return $this->count_saved_widget_references('organiser_type', $slug);
    }

    private function count_saved_widget_references($attribute, $value) {
        global $wpdb;

        $table = $wpdb->prefix . 'iarf_cal_widgets';
        if (!$this->table_exists($table)) {
            return 0;
        }

        $rows = $wpdb->get_results("SELECT shortcode, config FROM $table");
        $count = 0;
        foreach ($rows as $row) {
            $config = json_decode((string) $row->config, true);
            $config_matches = json_last_error() === JSON_ERROR_NONE && is_array($config) && isset($config[$attribute]) && $config[$attribute] === $value;
            if ($config_matches || $this->shortcode_attribute_has_value($row->shortcode, $attribute, $value)) {
                $count++;
            }
        }

        return $count;
    }

    private function shortcode_attribute_has_value($shortcode, $attribute, $value) {
        return (bool) preg_match('/\b' . preg_quote($attribute, '/') . '\s*=\s*["\']' . preg_quote($value, '/') . '["\']/', (string) $shortcode);
    }

    public function reorder_organisers($request) {
        return $this->reorder_taxonomies('organiser', $request['items']);
    }

    private function reorder_taxonomies($type, $items) {
        global $wpdb;
        if (!is_array($items)) return new WP_Error('rest_invalid_param', __('Invalid items data.', 'iarf-network'), array('status' => 400));

        $table = ($type === 'category') ? $wpdb->prefix . 'iarf_cal_categories' : $wpdb->prefix . 'iarf_cal_organisers';
        $order_field = ($type === 'category') ? 'category_order' : 'organiser_order';

        foreach ($items as $order => $id) {
            $wpdb->update($table, array($order_field => $order), array('id' => intval($id)));
        }
        iarf_cal_bump_public_cache_version();
        return new WP_REST_Response(array('success' => true), 200);
    }
}
