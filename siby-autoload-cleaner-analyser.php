<?php
/*
Plugin Name: Autoload Cleaner & Analyser
Plugin URI: https://wordpress.org/plugins/siby-autoload-cleaner-analyser/
Description: The professional diagnostic platform to analyze, detect, and clean up the wp_options table safely.
Version: 1.0.0
Author: Siby P Varkey
Text Domain: siby-autoload-cleaner-analyser
License: GPLv2 or later
*/

if (!defined('ABSPATH'))
    exit;

// --- 1. ROBUST FILE LOADING ---
add_action('plugins_loaded', 'saca_init_classes');
function saca_init_classes()
{
    $file = plugin_dir_path(__FILE__) . 'AutoloadAnalyzer.php';
    if (file_exists($file)) {
        require_once $file;
    }
}

// FIX: Helper to get secure upload directory (Avoids plugin folder write)
function saca_get_upload_dir()
{
    $upload_dir = wp_upload_dir();
    $saca_dir = $upload_dir['basedir'] . '/saca-data';

    if (!file_exists($saca_dir)) {
        wp_mkdir_p($saca_dir);
        // Add security files
        file_put_contents($saca_dir . '/index.php', '<?php // Silence is golden');
        file_put_contents($saca_dir . '/.htaccess', 'deny from all');
    }
    return $saca_dir;
}

function saca_whitelist()
{
    $core_protected = [
        'siteurl',
        'home',
        'blogname',
        'blogdescription',
        'users_can_register',
        'admin_email',
        'active_plugins',
        'template',
        'stylesheet',
        'current_theme',
        'rewrite_rules',
        'wp_user_roles',
        'cron',
        'gmt_offset',
        'date_format',
        'time_format',
        'db_version',
        'initial_db_version',
        'WPLANG'
    ];
    return apply_filters('saca_protected_options', $core_protected);
}

function saca_create_table()
{
    global $wpdb;
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    $charset_collate = $wpdb->get_charset_collate();

    $trash_table = $wpdb->prefix . 'saca_trash';

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is from $wpdb->prefix, safe.
    $trash_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $trash_table));

    if ($trash_exists !== $trash_table) {
        $sql_trash = "CREATE TABLE $trash_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            option_name varchar(191) NOT NULL,
            option_value longtext NOT NULL,
            autoload varchar(20) NOT NULL,
            original_size int(11) NOT NULL,
            deleted_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            deleted_by varchar(60) NOT NULL,
            PRIMARY KEY  (id),
            KEY option_name (option_name)
        ) $charset_collate;";
        dbDelta($sql_trash);
    }

    $analysis_table = $wpdb->prefix . 'saca_analysis';

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is from $wpdb->prefix, safe.
    $analysis_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $analysis_table));

    if ($analysis_exists !== $analysis_table) {
        $sql_analysis = "CREATE TABLE $analysis_table (
            option_name varchar(191) NOT NULL,
            detected_owner varchar(100) DEFAULT 'Unknown',
            detected_status varchar(50) DEFAULT 'UNKNOWN',
            last_updated datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (option_name),
            KEY detected_status (detected_status)
        ) $charset_collate;";
        dbDelta($sql_analysis);
    }
}
add_action('admin_init', 'saca_create_table');

function saca_get_dashboard_stats()
{
    // 1. Check Cache
    $cached_stats = get_transient('saca_dashboard_stats');
    if (false !== $cached_stats) {
        return $cached_stats;
    }

    global $wpdb;
    $analysis_table = $wpdb->prefix . 'saca_analysis';

    // 2. Run Queries
    $top_owners = $wpdb->get_results("
        SELECT a.detected_owner, SUM(LENGTH(o.option_value)) as total_bytes
        FROM $analysis_table a
        JOIN {$wpdb->options} o ON a.option_name = o.option_name
        WHERE o.autoload IN ('yes','on','auto','true','1')
        GROUP BY a.detected_owner
        ORDER BY total_bytes DESC
        LIMIT 5
    ");

    $status_stats = $wpdb->get_results("
        SELECT a.detected_status, COUNT(*) as count, SUM(LENGTH(o.option_value)) as total_bytes
        FROM $analysis_table a
        JOIN {$wpdb->options} o ON a.option_name = o.option_name
        WHERE o.autoload IN ('yes','on','auto','true','1')
        GROUP BY a.detected_status
    ");

    $stats = ['top_owners' => $top_owners, 'status_stats' => $status_stats];

    // 3. Save Cache
    set_transient('saca_dashboard_stats', $stats, HOUR_IN_SECONDS);

    return $stats;
}

function saca_normalize_autoload($value)
{
    $value = strtolower(trim($value));
    $enabled = ['yes', 'auto', 'on', 'true', '1'];
    $disabled = ['no', 'off', 'false', '0', ''];
    if (in_array($value, $enabled, true))
        return 'Enabled';
    if (in_array($value, $disabled, true))
        return 'Disabled';
    return 'Unknown';
}

// --- 2. AJAX HANDLER ---
add_action('wp_ajax_saca_manage_option', 'saca_handle_option_actions');

function saca_handle_option_actions()
{
    check_ajax_referer('saca_nonce', 'nonce');

    if (!current_user_can('manage_options'))
        wp_send_json_error(['message' => 'Unauthorized']);

    global $wpdb;
    $action_type = sanitize_text_field($_POST['sub_action']);
    $option_name = isset($_POST['option_name']) ? sanitize_text_field($_POST['option_name']) : '';

    if ($action_type === 'toggle') {
        if (in_array($option_name, saca_whitelist()))
            wp_send_json_error(['message' => 'Protected']);
        $current = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s", $option_name));
        $new = ($current === 'yes') ? 'no' : 'yes';
        $wpdb->update($wpdb->options, ['autoload' => $new], ['option_name' => $option_name]);
        $new_display = saca_normalize_autoload($new);
        wp_send_json_success(['new_status' => $new, 'new_display' => $new_display]);
        delete_transient('saca_dashboard_stats');
    }

    if ($action_type === 'restore') {
        $trash_id = intval($_POST['trash_id']);
        $trash_table = $wpdb->prefix . 'saca_trash';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is strictly from prefix.
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM $trash_table WHERE id = %d", $trash_id));
        if (!$item)
            wp_send_json_error(['message' => 'Item not found in trash.']);

        $exists = $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $item->option_name));
        if ($exists) {
            wp_send_json_error(['message' => 'Option already exists in active database.']);
        }

        $restored = $wpdb->insert($wpdb->options, [
            'option_name' => $item->option_name,
            'option_value' => $item->option_value,
            'autoload' => $item->autoload
        ]);

        if ($restored) {
            $wpdb->delete($trash_table, ['id' => $trash_id]);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name from prefix.
            $trash_count = $wpdb->get_var("SELECT COUNT(*) FROM $trash_table");
            wp_send_json_success(['message' => 'Restored successfully', 'trash_count' => number_format($trash_count)]);
        } else {
            wp_send_json_error(['message' => 'Database error during restore.']);
        }
        delete_transient('saca_dashboard_stats');
    }

    if ($action_type === 'delete_permanent') {
        $trash_id = intval($_POST['trash_id']);
        $trash_table = $wpdb->prefix . 'saca_trash';
        $wpdb->delete($trash_table, ['id' => $trash_id]);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name from prefix.
        $trash_count = $wpdb->get_var("SELECT COUNT(*) FROM $trash_table");
        wp_send_json_success(['message' => 'Permanently deleted', 'trash_count' => number_format($trash_count)]);
        delete_transient('saca_dashboard_stats');
    }

    wp_die();
}

add_action('wp_ajax_saca_bulk_action', 'saca_handle_bulk');

function saca_handle_bulk()
{
    check_ajax_referer('saca_nonce', 'nonce');
    if (!current_user_can('manage_options'))
        wp_send_json_error(['message' => 'Unauthorized']);

    global $wpdb;
    $bulk_type = sanitize_text_field($_POST['bulk_type']);

    $raw_options = isset($_POST['options']) ? (array) $_POST['options'] : [];
    $options = array_map('sanitize_text_field', $raw_options);

    if (empty($options))
        wp_send_json_error(['message' => 'No options selected.']);

    $count = 0;
    $trash_table = $wpdb->prefix . 'saca_trash';
    $current_user = wp_get_current_user();

    foreach ($options as $item_val) {

        if ($bulk_type === 'delete') {
            if (in_array($item_val, saca_whitelist()))
                continue;
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->options} WHERE option_name = %s", $item_val));
            if ($row) {
                $inserted = $wpdb->insert($trash_table, [
                    'option_name' => $row->option_name,
                    'option_value' => $row->option_value,
                    'autoload' => $row->autoload,
                    'original_size' => strlen($row->option_value),
                    'deleted_by' => $current_user->user_login
                ]);
                if ($inserted) {
                    $wpdb->delete($wpdb->options, ['option_name' => $item_val]);
                    $count++;
                }
            }
        } elseif ($bulk_type === 'toggle') {
            if (in_array($item_val, saca_whitelist()))
                continue;
            $current = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s", $item_val));
            $is_on = in_array(strtolower($current), ['yes', 'on', 'auto', 'true', '1']);
            $new_val = $is_on ? 'no' : 'yes';
            $wpdb->update($wpdb->options, ['autoload' => $new_val], ['option_name' => $item_val]);
            $count++;
        } elseif ($bulk_type === 'restore') {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is safe.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $trash_table WHERE option_name = %s", $item_val));
            if ($row) {
                $exists = $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $row->option_name));
                if (!$exists) {
                    $wpdb->insert($wpdb->options, [
                        'option_name' => $row->option_name,
                        'option_value' => $row->option_value,
                        'autoload' => $row->autoload
                    ]);
                    $wpdb->delete($trash_table, ['id' => $row->id]);
                    $count++;
                }
            }
        } elseif ($bulk_type === 'delete_perm') {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is safe.
            $wpdb->query($wpdb->prepare("DELETE FROM $trash_table WHERE option_name = %s", $item_val));
            $count++;
        }
        delete_transient('saca_dashboard_stats');
    }

    wp_send_json_success(['processed' => $count]);
}

// Register admin menu
add_action('admin_menu', function () {
    add_management_page(
        'Autoload Cleaner & Analyser',
        'Autoload Cleaner',
        'manage_options',
        'saca-dashboard', // FIX: Updated slug to match prefix requirements
        'saca_admin_page'
    );
});

// Enqueue scripts
add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'saca-dashboard') === false)
        return;

    wp_enqueue_style('saca-admin-css', plugin_dir_url(__FILE__) . 'autoload-manager.css', [], '1.0.0');
    wp_enqueue_script('saca-admin-js', plugin_dir_url(__FILE__) . 'autoload-manager.js', ['jquery'], '1.0.0', true);

    wp_localize_script('saca-admin-js', 'sacaData', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('saca_nonce'),
        'delete_nonce' => wp_create_nonce('saca_delete_nonce'),
        'scan_nonce' => wp_create_nonce('saca_ajax_action')
    ]);
});
function saca_admin_page()
{
    // FIX: Check permissions first
    if (!current_user_can('manage_options'))
        wp_die('Access Denied');

    global $wpdb;
    $autoload_stats = $wpdb->get_row("SELECT COUNT(*) as count, SUM(LENGTH(option_value)) as size FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','true','1')");
    $autoload_size_mb = round($autoload_stats->size / 1024 / 1024, 2);
    $stats = saca_get_dashboard_stats();
    $orphan_bytes = 0;
    if (isset($stats['status_stats'])) {
        foreach ($stats['status_stats'] as $s) {
            if ($s->detected_status === 'ORPHANED')
                $orphan_bytes += $s->total_bytes;
        }
    }

    // FIX: Sanitization and Whitelisting for View
    $raw_view = isset($_GET['view']) ? sanitize_text_field($_GET['view']) : 'all';
    $valid_views = ['all', 'trash', 'dashboard'];
    $current_view = in_array($raw_view, $valid_views) ? $raw_view : 'all';
    ?>

    <div class="wrap">
        <div class="am-hero-section">
            <div class="am-hero-left">
                <span class="dashicons dashicons-performance am-hero-icon"></span>
                <div class="am-hero-title">
                    <h1>Autoload Cleaner & Analyser</h1>
                    <p class="am-hero-subtitle">Professional Database Diagnostics</p>
                </div>
            </div>
            <div class="am-hero-right"><span class="am-badge">Version 1.0.0</span></div>
        </div>

        <div class="am-dashboard">
            <div class="am-dash-col">
                <h3>🏆 Top 5 Memory Hogs</h3>
                <?php if (empty($stats['top_owners'])): ?>
                    <p style="color:#888; font-style:italic;">Run analysis to see data.</p>
                <?php else: ?>
                    <ul class="am-top-list">
                        <?php foreach ($stats['top_owners'] as $owner):
                            $width = ($autoload_size_mb > 0) ? round(($owner->total_bytes / ($autoload_size_mb * 1024 * 1024)) * 100) : 0;
                            ?>
                            <li>
                                <strong><?php echo esc_html($owner->detected_owner); ?></strong>
                                <div class="am-bar-track">
                                    <div class="am-bar-fill" style="width:<?php echo esc_attr($width); ?>%;"></div>
                                </div>
                                <span
                                    style="font-size:10px; color:#666;"><?php echo esc_html(size_format($owner->total_bytes)); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <div class="am-dash-col" style="border-left:1px solid #eee; border-right:1px solid #eee;">
                <h3>🧹 Cleanup Potential</h3>
                <div style="display:flex; align-items:center; gap:15px; margin-top:15px;">
                    <span class="dashicons dashicons-trash" style="font-size:40px; color:#d63638;"></span>
                    <div>
                        <strong
                            style="font-size:24px; color:#d63638;"><?php echo esc_html(size_format($orphan_bytes)); ?></strong>
                        <span style="display:block; color:#666;">Orphaned Data found</span>
                    </div>
                </div>
                <button class="button" style="margin-top:10px;"
                    onclick="jQuery('#filter-by-status').val('ORPHANED'); jQuery('#am-filter-form').submit();">View Orphaned
                    Options</button>
            </div>
            <div class="am-dash-col" style="text-align:center;">
                <strong>Analysis Engine</strong>
                <button id="btn-run-analysis" class="button button-primary" style="width:100%; margin-top:10px;">Run
                    Analysis</button>
                <div id="analysis-progress-wrapper" style="display:none; margin-top:10px;">
                    <span id="analysis-status-text">Scanning...</span>
                    <div style="background:#ddd; height:5px; width:100%;">
                        <div id="analysis-progress-bar" style="background:#2271b1; height:100%; width:0%;"></div>
                    </div>
                </div>
                <p style="font-size:11px; color:#888; margin-top:15px;">Total Autoload:
                    <strong><?php echo esc_html($autoload_size_mb); ?> MB</strong></p>

                <?php
                $transient_count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");
                if ($transient_count > 0):
                    ?>
                    <button id="btn-clear-transients" class="button"
                        style="width:100%; color:#d63638; border-color:#d63638; margin-top:5px;">
                        <span class="dashicons dashicons-trash" style="margin-top:4px;"></span> Clear
                        <?php echo esc_html(number_format($transient_count)); ?> Transients
                    </button>
                <?php else: ?>
                    <button class="button disabled" style="width:100%; color:#00a32a; margin-top:5px;" disabled>
                        <span class="dashicons dashicons-yes"></span> Cache Clean
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php saca_render_dev_console(); ?>

        <form id="am-filter-form" style="background:#f9f9f9; padding:15px; margin:20px 0; border:1px solid #ddd;">
            <input type="hidden" name="page" value="saca-dashboard" />
            <input type="hidden" name="view" id="am-view-input" value="<?php echo esc_attr($current_view); ?>" />
            <input type="hidden" name="orderby" id="am-orderby"
                value="<?php echo isset($_GET['orderby']) ? esc_attr(sanitize_text_field($_GET['orderby'])) : 'length_val'; ?>" />
            <input type="hidden" name="order" id="am-order"
                value="<?php echo isset($_GET['order']) ? esc_attr(sanitize_text_field($_GET['order'])) : 'DESC'; ?>" />

            <label>Size:</label>
            <select name="filter_size" id="filter-by-size">
                <option value="">All</option>
                <option value="large">Large (>50KB)</option>
                <option value="medium">Medium</option>
                <option value="small">Small</option>
            </select>
            <label>Status:</label>
            <select name="filter_status" id="filter-by-status">
                <option value="">All Statuses</option>
                <option value="ORPHANED">🗑️ Orphaned</option>
                <option value="ACTIVE_PLUGIN">✅ Active Plugins</option>
                <option value="CORE_CRITICAL">🔒 Core</option>
                <option value="TRANSIENT_CACHE">⏱️ Transients</option>
                <option value="UNKNOWN">❓ Unknown</option>
            </select>
            <label>Autoload:</label>
            <select name="filter_autoload" id="filter-by-autoload">
                <option value="">All</option>
                <option value="enabled">Enabled</option>
                <option value="disabled">Disabled</option>
            </select>
            <label>Search:</label>
            <input type="text" name="filter_search" id="am-search-input" placeholder="Option Name..."
                style="max-width:150px;">
            <label>Rows:</label>
            <select name="per_page">
                <option value="25">25</option>
                <option value="50">50</option>
                <option value="100">100</option>
                <option value="500">500</option>
            </select>

            <button type="submit" class="button button-secondary">Filter</button>
            <button type="button" id="btn-reset-filters" class="button">Reset</button>
        </form>

        <div id="am-main-table-wrapper">
            <?php
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo saca_render_table_content();
            ?>
        </div>

        <div style="margin-top:20px; border-top:1px solid #ddd; padding-top:10px;">
            <h3>Export Options</h3>
            <form method="post" style="display:inline;">
                <?php wp_nonce_field('saca_export_action', 'saca_export_nonce'); ?>
                <input type="hidden" name="saca_export" value="all" />
                <button class="button button-primary">Export All (CSV)</button>
            </form>
            <form method="post" id="export-selected-form" style="display:inline;">
                <?php wp_nonce_field('saca_export_action', 'saca_export_nonce'); ?>
                <input type="hidden" name="saca_export" value="selected" />
                <input type="hidden" name="selected_options" id="selected-options" />
                <input type="hidden" name="is_global_select" id="is-global-select" value="0" />
                <button class="button">Export Selected (CSV)</button>
            </form>
            <form method="post" style="display:inline;">
                <?php wp_nonce_field('saca_export_action', 'saca_export_nonce'); ?>
                <input type="hidden" name="saca_export" value="json_all" />
                <button class="button">Export All (JSON)</button>
            </form>
            <form method="post" id="export-selected-json-form" style="display:inline;">
                <?php wp_nonce_field('saca_export_action', 'saca_export_nonce'); ?>
                <input type="hidden" name="saca_export" value="json_selected" />
                <input type="hidden" name="selected_options_json" id="selected-options-json" />
                <input type="hidden" name="is_global_select" id="is-global-select" value="0" />
                <button class="button">Export Selected (JSON)</button>
            </form>
        </div>

        <div id="am-search-modal" class="am-modal-overlay">
            <div class="am-modal-content">
                <div class="am-modal-header">
                    <h3 id="am-modal-title">Searching WordPress.org...</h3>
                    <span class="am-modal-close" onclick="jQuery('#am-search-modal').hide()">&times;</span>
                </div>
                <div class="am-modal-body" id="am-modal-results"></div>
            </div>
        </div>
    </div>
    <?php
}

add_action('admin_init', 'saca_handle_export_request');

function saca_handle_export_request()
{
    if (empty($_POST['saca_export']))
        return;

    check_admin_referer('saca_export_action', 'saca_export_nonce');
    if (!current_user_can('manage_options'))
        wp_die('Unauthorized');

    global $wpdb;
    $export_type = sanitize_text_field($_POST['saca_export']);
    $is_global = !empty($_POST['is_global_select']);
    $options = [];

    if ($export_type === 'all' || $export_type === 'json_all') {
        $options = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options}", ARRAY_A);
    } elseif ($is_global) {
        $options = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options}", ARRAY_A);
    } elseif (($export_type === 'selected' || $export_type === 'json_selected') && (!empty($_POST['selected_options']) || !empty($_POST['selected_options_json']))) {
        $sel_str = !empty($_POST['selected_options']) ? $_POST['selected_options'] : $_POST['selected_options_json'];
        $raw_ids = explode(',', $sel_str);
        $selected = array_map('sanitize_text_field', $raw_ids);

        if (!empty($selected)) {
            $placeholders = implode(',', array_fill(0, count($selected), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholder count is dynamic based on user selection.
            $options = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $selected), ARRAY_A);
        }
    }

    if (empty($options))
        return;

    if (strpos($export_type, 'json') !== false) {
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename=autoload-options.json');
        echo wp_json_encode($options, JSON_PRETTY_PRINT);
        exit;
    } else {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename=autoload-options.csv');

        $csv_output = '"Option Name","Autoload","Value"' . "\n";

        foreach ($options as $row) {
            $name = str_replace('"', '""', $row['option_name']);
            $autoload = str_replace('"', '""', $row['autoload']);
            $value = str_replace('"', '""', substr($row['option_value'], 0, 500));

            $csv_output .= '"' . $name . '","' . $autoload . '","' . $value . '"' . "\n";
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $csv_output;
        exit;
    }
}

add_action('wp_ajax_saca_wporg_search', 'saca_handle_wporg_search');

function saca_handle_wporg_search()
{
    check_ajax_referer('saca_nonce', 'nonce');
    if (!current_user_can('manage_options'))
        wp_send_json_error(['message' => 'Unauthorized']);

    $term = sanitize_text_field($_POST['term']);
    if (strlen($term) < 3)
        wp_send_json_error(['message' => 'Search term too short']);

    $results = [];
    $plugin_api = "https://api.wordpress.org/plugins/info/1.2/?action=query_plugins&request[per_page]=5&request[search]=" . urlencode($term);
    $p_response = wp_remote_get($plugin_api);
    if (!is_wp_error($p_response) && wp_remote_retrieve_response_code($p_response) == 200) {
        $data = json_decode(wp_remote_retrieve_body($p_response), true);
        if (!empty($data['plugins'])) {
            foreach ($data['plugins'] as $p) {
                $results[] = [
                    'type' => 'Plugin',
                    'name' => sanitize_text_field($p['name']),
                    'slug' => sanitize_text_field($p['slug']),
                    'desc' => wp_trim_words(wp_strip_all_tags($p['short_description']), 15),
                    'link' => "https://wordpress.org/plugins/" . sanitize_text_field($p['slug']),
                    'icon' => !empty($p['icons']['1x']) ? esc_url($p['icons']['1x']) : ''
                ];
            }
        }
    }
    wp_send_json_success(['results' => $results]);
}

function saca_render_dev_console()
{
    global $wpdb;
    $analysis_table = $wpdb->prefix . 'saca_analysis';
    $unknowns = $wpdb->get_results("SELECT a.option_name, LENGTH(o.option_value) as size FROM $analysis_table a JOIN {$wpdb->options} o ON a.option_name = o.option_name WHERE a.detected_status = 'UNKNOWN' AND o.autoload IN ('yes','on','auto','true','1') ORDER BY size DESC LIMIT 20");

    // FIX: Use upload dir instead of plugin path
    $json_file = saca_get_upload_dir() . '/ultimate_wp_options_database.json';
    $json_status = file_exists($json_file) ? '<span style="color:#00a32a;">✅ Active</span>' : '<span style="color:#d63638;">❌ Missing</span>';

    $backup_file = $json_file . '.bak';
    $has_backup = file_exists($backup_file);
    $backup_count = 0;
    $backup_date = '';

    if ($has_backup) {
        $backup_data = json_decode(file_get_contents($backup_file), true);
        if (is_array($backup_data)) {
            $backup_count = count($backup_data);
        }
        $backup_date = wp_date('M j, Y @ g:i A', filemtime($backup_file));
    }

    $download_url = admin_url('admin-ajax.php?action=saca_download_json&_wpnonce=' . wp_create_nonce('saca_ajax_action'));
    ?>
    <details
        style="background:#fff; border:1px solid #c3c4c7; border-radius:4px; margin-top:20px; box-shadow:0 1px 1px rgba(0,0,0,0.04);">
        <summary style="padding:15px; cursor:pointer; font-weight:600; outline:none;">🛠️ Developer Console <span
                style="font-weight:400; color:#666; margin-left:10px;">(Diagnostics & DB Manager)</span></summary>
        <div style="padding: 0 20px 20px; display:flex; gap:30px; flex-wrap:wrap;">
            <div style="flex:1; min-width:200px; border-right:1px solid #eee; padding-right:20px;">
                <h4 style="margin-top:0;">System Health</h4>
                <ul style="list-style:none; padding:0; margin:0; font-size:13px;">
                    <li style="margin-bottom:8px;"><strong>Signatures:</strong> <span
                            id="am-json-status"><?php echo wp_kses_post($json_status); ?></span></li>
                    <li>
                        <span id="am-backup-status">
                            <?php if ($has_backup): ?>
                                (Backup available)
                                <a href="#" id="am-btn-restore" data-count="<?php echo esc_attr($backup_count); ?>"
                                    data-date="<?php echo esc_attr($backup_date); ?>"
                                    style="color:#d63638; margin-left:5px;">Undo</a>
                                <div style="font-size:10px; color:#999; margin-top:3px;">Taken:
                                    <?php echo esc_html($backup_date); ?></div>
                            <?php else: ?>
                                <span style="color:#aaa;">(No backup)</span>
                            <?php endif; ?>
                        </span>
                    </li>
                </ul>

                <div
                    style="margin-top:15px; background:#f6f7f7; padding:10px; border-radius:4px; font-size:11px; color:#50575e; border:1px solid #dcdcde;">
                    <strong>📖 JSON Formatting Rules</strong>
                    <ul style="margin:5px 0 0 15px; list-style:disc;">
                        <li>Format: <code>"prefix_": "Name"</code></li>
                        <li><strong>Critical:</strong> Last item must NOT have a comma.</li>
                        <li>Use <a href="https://jsonlint.com" target="_blank" style="text-decoration:none;">JSONLint</a> to
                            validate first.</li>
                    </ul>
                </div>

            </div>
            <div style="flex:1; min-width:250px; border-right:1px solid #eee; padding-right:20px;">
                <h4 style="margin-top:0; display:flex; justify-content:space-between; align-items:center;"><span
                        id="am-suspects-title">🕵️‍♂️ Top Suspects</span><a href="#" id="am-toggle-mode"
                        data-mode="critical" style="font-size:11px; font-weight:normal;">Switch to Deep Clean</a></h4>
                <div id="am-suspects-list"
                    style="background:#f0f0f1; border:1px solid #ccc; padding:10px; height:150px; overflow-y:auto; font-family:monospace; font-size:11px;">
                    <?php if (empty($unknowns)): ?>
                        <p style="color:#00a32a;">✅ Clean!</p><?php else:
                        foreach ($unknowns as $u): ?>
                            <div style="margin-bottom:4px;"><span
                                    style="color:#d63638;">"<?php echo esc_html($u->option_name); ?>"</span>: "NAME?",</div>
                        <?php endforeach; endif; ?>
                </div>
            </div>
            <div style="flex:1; min-width:200px;">
                <h4 style="margin-top:0;">📂 Signature Manager</h4>
                <a href="<?php echo esc_url($download_url); ?>" class="button"
                    style="display:block; width:100%; text-align:center; margin-bottom:15px; text-decoration:none;">Download
                    JSON</a>
                <form id="am-json-upload-form"><input type="file" name="am_json_file" accept=".json"
                        style="font-size:12px; width:100%; margin-bottom:10px;" required><button type="submit"
                        id="am-btn-upload" class="button button-primary" style="width:100%;">Upload & Replace</button>
                </form>
            </div>
        </div>
    </details>
    <?php
}
add_action('admin_footer', 'saca_admin_scripts');
function saca_admin_scripts()
{
    if (!isset($_GET['page']) || $_GET['page'] !== 'saca-dashboard')
        return;
    ?>
    <script type="text/javascript">
        jQuery(document).ready(function ($) {

            function loadTableData(params) {
                $('#am-main-table-wrapper').css('opacity', '0.5');
                var data = params;
                // FIX: Updated Action and Nonce Names
                if (typeof data === 'string') { data += '&action=saca_refresh_table&_wpnonce=<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>'; }
                else if (Array.isArray(data)) { data.push({ name: 'action', value: 'saca_refresh_table' }); data.push({ name: '_wpnonce', value: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }); }

                $.post(ajaxurl, data, function (response) {
                    $('#am-main-table-wrapper').css('opacity', '1');
                    if (response.success) {
                        $('#am-main-table-wrapper').html(response.data.html);
                        if ($('#is-global-select').val() === '1') { $('.option-select').prop('checked', true); $('#select-all').prop('checked', true); }
                        updateSelectionCount();
                    } else { alert('Error loading table.'); }
                });
            }

            $('#am-filter-form').on('submit', function (e) { e.preventDefault(); $('#is-global-select').val('0'); $('#global-select-notice').slideUp(); var queryString = $(this).serialize(); var newUrl = window.location.pathname + "?page=saca-dashboard&" + queryString; window.history.pushState({ path: newUrl }, '', newUrl); loadTableData($(this).serializeArray()); });

            $(document).on('click', '#btn-reset-filters', function (e) {
                e.preventDefault();
                $('input[name="filter_search"]').val('');
                $('select[name="filter_status"]').val('');
                $('select[name="filter_size"]').val('');
                $('select[name="filter_autoload"]').val('');
                $('#am-view-input').val('all');
                $('#is-global-select').val('0');
                $('#global-select-notice').slideUp();
                var newUrl = window.location.pathname + "?page=saca-dashboard";
                window.history.pushState({ path: newUrl }, '', newUrl);
                loadTableData([]);
            });

            $(document).on('click', '.tablenav-pages a', function (e) { e.preventDefault(); var url = $(this).attr('href'); var pageMatch = url.match(/[?&]paged=(\d+)/); var pageNum = pageMatch ? pageMatch[1] : 1; var formData = $('#am-filter-form').serializeArray(); formData = formData.filter(function (item) { return item.name !== 'paged'; }); formData.push({ name: 'paged', value: pageNum }); var queryString = $.param(formData); var newUrl = window.location.pathname + "?page=saca-dashboard&" + queryString; window.history.pushState({ path: newUrl }, '', newUrl); loadTableData(formData); });

            $(document).on('submit', '#am-pagination-jump', function (e) { e.preventDefault(); var pageNum = $(this).find('input[name="paged"]').val(); var currentFilters = $('#am-filter-form').serialize(); var newQuery = currentFilters + '&paged=' + pageNum; loadTableData(newQuery); });

            $(document).on('click', '.am-ajax-sort', function (e) { e.preventDefault(); var sortCol = $(this).data('sort'); var currentOrder = $(this).data('current-order'); var newOrder = (currentOrder === 'DESC') ? 'ASC' : 'DESC'; $('#am-orderby').val(sortCol); $('#am-order').val(newOrder); var formData = $('#am-filter-form').serializeArray(); formData = formData.filter(function (i) { return i.name !== 'paged'; }); var queryString = $.param(formData); var newUrl = window.location.pathname + "?page=saca-dashboard&" + queryString; window.history.pushState({ path: newUrl }, '', newUrl); loadTableData(formData); });

            $(document).on('click', '.am-ajax-tab', function (e) {
                e.preventDefault();
                var view = $(this).data('view');
                $('#am-view-input').val(view);
                $('input[name="filter_search"]').val('');
                $('select[name="filter_status"]').val('');
                $('select[name="filter_size"]').val('');
                $('select[name="filter_autoload"]').val('');
                $('#is-global-select').val('0'); $('#global-select-notice').slideUp();
                var newUrl = window.location.pathname + "?page=saca-dashboard&view=" + view;
                window.history.pushState({ path: newUrl }, '', newUrl);
                var formData = $('#am-filter-form').serializeArray(); formData = formData.filter(function (i) { return i.name !== 'paged'; }); loadTableData(formData);
            });

            $(document).on('change', '#select-all', function () { var isChecked = this.checked; $('.option-select').prop('checked', isChecked); cancelGlobalMode(); updateSelectionCount(); });
            $(document).on('change', '.option-select', function () { cancelGlobalMode(); updateSelectionCount(); });

            function updateSelectionCount() {
                var countText = '';
                if ($('#is-global-select').val() === '1') {
                    var buttonText = $('#btn-select-global').text(); var match = buttonText.match(/\(([^)]+)\)/);
                    var totalNum = match ? parseInt(match[1].replace(/[^0-9]/g, '')) : 0;
                    countText = totalNum > 0 ? 'All ' + totalNum + ' selected' : 'All matching selected';
                } else {
                    var count = $('.option-select:checked').length; if (count > 0) { countText = count + ' selected'; }
                }
                $('#selection-count').text(countText);
            }

            $(document).on('click', '#btn-select-global', function (e) { e.preventDefault(); $('#is-global-select').val('1'); $('.option-select').prop('checked', true); $('#select-all').prop('checked', true); $('#global-select-notice').slideDown(); updateSelectionCount(); });
            $(document).on('click', '#btn-invert-selection', function (e) { e.preventDefault(); if ($('#is-global-select').val() === '1') { cancelGlobalMode(); $('.option-select').prop('checked', false); $('#select-all').prop('checked', false); } else { $('.option-select').each(function () { $(this).prop('checked', !$(this).prop('checked')); }); } updateSelectionCount(); });

            function cancelGlobalMode() { if ($('#is-global-select').val() === '1') { $('#is-global-select').val('0'); $('#global-select-notice').slideUp(); } }

            $('form#export-selected-form button, form#export-selected-json-form button').on('click', function (e) { var selected = []; $('.option-select:checked').each(function () { selected.push($(this).val()); }); if (selected.length === 0 && $('#is-global-select').val() !== '1') { alert('Please select options to export.'); e.preventDefault(); return; } $(this).closest('form').find('input[name="selected_options"], input[name="selected_options_json"]').val(selected.join(',')); });

            $(document).on('click', '#btn-apply-bulk', function (e) {
                e.preventDefault();
                var bulkAction = $('#bulk-action-selector').val();
                if (bulkAction === '-1') { alert('Please select an action.'); return; }
                var selected = []; $('.option-select:checked').each(function () { selected.push($(this).val()); }); var isGlobal = $('#is-global-select').val() === '1';
                if (selected.length === 0 && !isGlobal) { alert('No items selected.'); return; }
                var msg = 'Apply to selected items?'; if (bulkAction === 'delete_perm') msg = 'PERMANENTLY DELETE these items? This cannot be undone.';
                if (!confirm(msg)) return;
                var $btn = $(this); $btn.prop('disabled', true).text('Processing...');
                // FIX: Updated Ajax Action and Nonce
                $.post(ajaxurl, { action: 'saca_bulk_action', nonce: '<?php echo esc_js(wp_create_nonce("saca_nonce")); ?>', bulk_type: bulkAction, options: selected, is_global: isGlobal ? 1 : 0, filter_params: $('#am-filter-form').serialize() }, function (res) { if (res.success) { cancelGlobalMode(); loadTableData($('#am-filter-form').serializeArray()); } else { alert('Error: ' + (res.data.message || res.data)); } $btn.prop('disabled', false).text('Apply'); });
            });

            $('#am-json-upload-form').on('submit', function (e) { e.preventDefault(); var formData = new FormData(this); formData.append('action', 'saca_ajax_upload_json'); formData.append('_wpnonce', '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>'); $('#am-btn-upload').prop('disabled', true).text('Uploading...'); $.ajax({ url: ajaxurl, type: 'POST', data: formData, processData: false, contentType: false, success: function (res) { if (res.success) { alert('Database Updated! Found ' + res.data.count + ' signatures.'); location.reload(); } else { alert('Error: ' + res.data); $('#am-btn-upload').prop('disabled', false).text('Upload & Replace'); } } }); });
            $(document).on('click', '#am-toggle-mode', function (e) { e.preventDefault(); var currentMode = $(this).data('mode'); var newMode = (currentMode === 'critical') ? 'deep' : 'critical'; var linkText = (newMode === 'critical') ? 'Switch to Deep Clean' : 'Switch to Critical Only'; $(this).data('mode', newMode).text(linkText); $('#am-suspects-title').text(newMode === 'deep' ? '🕵️‍♂️ All Unknowns' : '🕵️‍♂️ Top Suspects'); $('#am-suspects-list').html('<span class="spinner is-active" style="float:none;"></span> Loading...'); $.post(ajaxurl, { action: 'saca_fetch_suspects', mode: newMode, _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }, function (res) { if (res.success) { $('#am-suspects-list').html(res.data.html); } }); });

            $(document).on('click', '#am-btn-restore', function (e) {
                e.preventDefault();
                var count = $(this).data('count');
                var date = $(this).data('date');

                var msg = '⚠️ Restore previous database?';
                if (count) {
                    msg += '\n\n📅 Backup Date: ' + date;
                    msg += '\n📝 Signature Count: ' + count;
                    msg += '\n\nThis will overwrite your current signatures.';
                }

                if (!confirm(msg)) return;

                $.post(ajaxurl, { action: 'saca_ajax_restore_json', _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }, function (res) {
                    if (res.success) {
                        alert('Restored! System now has ' + res.data.count + ' signatures.');
                        location.reload();
                    } else {
                        alert('Error: ' + res.data);
                    }
                });
            });

            $('#btn-run-analysis').on('click', function (e) { e.preventDefault(); var $btn = $(this); if (!confirm('Start deep analysis? This may take a moment.')) return; $btn.prop('disabled', true).text('Analyzing...'); $('#analysis-progress-wrapper').slideDown(); $('#analysis-status-text').text('Connecting to analysis engine...'); $('#analysis-progress-bar').css('width', '10%'); $.post(ajaxurl, { action: 'saca_run_analysis_scan', _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }, function (response) { if (response.success) { $('#analysis-progress-bar').css('width', '100%'); $('#analysis-status-text').text('Success! Reloading...'); setTimeout(function () { location.reload(); }, 1000); } else { alert('Analysis Failed: ' + (response.data || 'Unknown Error')); resetAnalysisUI($btn); } }).fail(function (xhr) { alert('Server Error: Analysis timed out.'); resetAnalysisUI($btn); }); });
            function resetAnalysisUI($btn) { $btn.prop('disabled', false).text('Run Analysis'); $('#analysis-progress-bar').css('background', '#d63638').css('width', '100%'); $('#analysis-status-text').text('Failed.'); }

            $('#btn-clear-transients').on('click', function (e) {
                e.preventDefault();
                if (!confirm('Delete all transient cache data?')) return;

                var $btn = $(this);
                $btn.addClass('disabled').text('Cleaning...');
                $.post(ajaxurl, {
                    action: 'saca_ajax_clear_transients', _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>'
                }, function (response) {
                    if (response.success) {
                        $btn.replaceWith('<button class="button disabled" style="width:100%; color:#00a32a; margin-top:5px;" disabled><span class="dashicons dashicons-yes"></span> Clean</button>');
                        if (response.data && response.data.new_total) {
                            $('.subsubsub .all .count').text('(' + response.data.new_total + ')');
                            $('#btn-select-global').text('Select All Matching (' + response.data.new_total + ')');
                            if ($('#is-global-select').val() === '1') {
                                $('#selection-count').text('All ' + response.data.new_total + ' selected');
                            }
                        }
                    } else {
                        $btn.removeClass('disabled').text('Try Again'); alert('Error: ' + response.data);
                    }
                });
            });;

            $(document).on('click', '.btn-external-search', function (e) { e.preventDefault(); var row = $(this).closest('tr'); var optionName = row.data('option-name'); var guessPrefix = optionName.split('_')[0] + '_'; if (optionName.indexOf('_') === -1) guessPrefix = optionName; $('#am-search-modal').show(); $('#am-modal-title').text('Identify: ' + optionName); var html = '<div style="margin-bottom:20px; padding-bottom:20px; border-bottom:1px solid #eee;"><h4 style="margin:0 0 10px;">WordPress.org Matches</h4><div id="am-internal-results" style="background:#f6f7f7; border:1px solid #ddd; padding:10px; max-height:200px; overflow-y:auto;"><span class="spinner is-active" style="float:none; margin:0;"></span> Searching Directory...</div></div><div><h4 style="margin:0 0 10px;">Add to Database</h4><div style="display:flex; gap:10px; align-items:flex-end;"><div style="flex:1;"><label style="font-size:11px; font-weight:bold; display:block;">Signature (Prefix):</label><input type="text" id="am-new-prefix" value="' + guessPrefix + '" style="width:100%;" placeholder="e.g. wpseo_"></div><div style="flex:2;"><label style="font-size:11px; font-weight:bold; display:block;">Owner Name:</label><input type="text" id="am-new-owner" placeholder="Name..." style="width:100%;"></div><button type="button" id="am-btn-save-signature" class="button button-primary">Save</button></div><p style="font-size:10px; color:#666; margin-top:5px;">Tip: Click a result above to auto-fill the Owner Name.</p></div>'; $('#am-modal-results').html(html); $.post(ajaxurl, { action: 'saca_wporg_search', term: optionName, nonce: '<?php echo esc_js(wp_create_nonce("saca_nonce")); ?>' }, function (res) { var resHtml = ''; if (res.success && res.data.results && res.data.results.length > 0) { resHtml += '<ul style="margin:0; list-style:none;">'; $.each(res.data.results, function (i, item) { var icon = item.icon || '<?php echo esc_url(includes_url("images/w-logo-blue.png")); ?>'; resHtml += '<li class="am-search-item" data-name="' + item.name + '" style="display:flex; gap:10px; padding:8px; background:#fff; border-bottom:1px solid #eee; cursor:pointer;"><img src="' + icon + '" style="width:30px; height:30px; border-radius:3px;"><div><strong style="color:#2271b1;">' + item.name + '</strong> <span style="font-size:10px; background:#eee; padding:2px 4px; border-radius:3px;">' + item.type + '</span><div style="font-size:11px; color:#666; margin-top:2px;">' + item.desc + '</div></div></li>'; }); resHtml += '</ul>'; } else { var googleUrl = 'https://www.google.com/search?q=wordpress+option+"' + encodeURIComponent(optionName) + '"'; resHtml += '<p>No direct matches found. <a href="' + googleUrl + '" target="_blank" class="button button-small">Try Google Search</a></p>'; } $('#am-internal-results').html(resHtml); }); });
            $(document).on('click', '.am-search-item', function () { var name = $(this).data('name'); $('#am-new-owner').val(name); $('.am-search-item').css('background', '#fff'); $(this).css('background', '#e5f5fa'); });
            $(document).on('click', '.am-modal-close, .am-modal-overlay', function (e) { if (e.target === this || $(e.target).hasClass('am-modal-close')) $('#am-search-modal').hide(); });
            $(document).on('click', '#am-btn-save-signature', function (e) { e.preventDefault(); var $btn = $(this); var prefix = $('#am-new-prefix').val(); var owner = $('#am-new-owner').val(); if (!prefix || !owner) { alert('Please fill in both fields.'); return; } $btn.prop('disabled', true).text('Saving...'); $.post(ajaxurl, { action: 'saca_ajax_add_signature', prefix: prefix, owner: owner, _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }, function (res) { if (res.success) { alert('Saved! Re-analyzing...'); $('#am-search-modal').hide(); $('#btn-run-analysis').click(); } else { alert('Error: ' + res.data); $btn.prop('disabled', false).text('Save'); } }); });

            // --- ROW ACTIONS ---
            $(document).on('click', '.btn-toggle-autoload', function (e) {
                e.preventDefault(); var $btn = $(this); var row = $btn.closest('tr'); var optionName = row.data('option-name'); $btn.text('...').prop('disabled', true);
                $.post(ajaxurl, { action: 'saca_toggle_autoload_single', option_name: optionName, _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_ajax_action")); ?>' }, function (res) {
                    if (res.success) { var badge = row.find('.column-autoload .badge'); if (badge.hasClass('autoload-on')) { badge.removeClass('autoload-on').addClass('autoload-off').text('Disabled'); } else { badge.removeClass('autoload-off').addClass('autoload-on').text('Enabled'); } } else { alert('Error: ' + res.data); } $btn.text('Toggle').prop('disabled', false);
                });
            });
            $(document).on('click', '.btn-delete-option', function (e) { e.preventDefault(); if (!confirm('Move this option to Trash?')) return; var row = $(this).closest('tr'); var optionName = row.data('option-name'); $.post(ajaxurl, { action: 'saca_delete_option', option_name: optionName, _wpnonce: '<?php echo esc_js(wp_create_nonce("saca_delete_nonce")); ?>' }, function (res) { if (res.success) { row.fadeOut(); if (res.data.trash_count) { $('.subsubsub .trash .count').text('(' + res.data.trash_count + ')'); } } else { alert('Error: ' + res.data); } }); });
            $(document).on('click', '.btn-restore-option', function (e) { e.preventDefault(); var $btn = $(this); var row = $btn.closest('tr'); var trashId = $btn.data('trash-id'); $btn.prop('disabled', true); $.post(ajaxurl, { action: 'saca_manage_option', sub_action: 'restore', trash_id: trashId, nonce: '<?php echo esc_js(wp_create_nonce("saca_nonce")); ?>' }, function (res) { if (res.success) { row.fadeOut(); if (res.data.trash_count) { $('.subsubsub .trash .count').text('(' + res.data.trash_count + ')'); } } else { alert(res.data.message); $btn.prop('disabled', false); } }); });
            $(document).on('click', '.btn-delete-permanent', function (e) { e.preventDefault(); if (!confirm('Permanently delete? This cannot be undone.')) return; var $btn = $(this); var row = $btn.closest('tr'); var trashId = $btn.data('trash-id'); $.post(ajaxurl, { action: 'saca_manage_option', sub_action: 'delete_permanent', trash_id: trashId, nonce: '<?php echo esc_js(wp_create_nonce("saca_nonce")); ?>' }, function (res) { if (res.success) { row.fadeOut(); if (res.data.trash_count) { $('.subsubsub .trash .count').text('(' + res.data.trash_count + ')'); } } else { alert(res.data.message); } }); });
        });
    </script>
    <?php
}

add_action('wp_ajax_saca_refresh_table', 'saca_ajax_refresh_table');
function saca_ajax_refresh_table()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');
    // FIX: Removed $_GET = $_REQUEST;
    wp_send_json_success(['html' => saca_render_table_content()]);
}

add_action('wp_ajax_saca_run_analysis_scan', 'saca_run_analysis_scan');
function saca_run_analysis_scan()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');
    if (function_exists('set_time_limit'))
        set_time_limit(300);

    // FIX: Updated class name to SACA_AutoloadAnalyzer
    if (!class_exists('SACA_AutoloadAnalyzer')) {
        wp_send_json_error('Analyzer Class not found.');
        return;
    }

    try {
        // FIX: Use upload directory for JSON database
        $json_db_path = saca_get_upload_dir() . '/ultimate_wp_options_database.json';
        $analyzer = new SACA_AutoloadAnalyzer($json_db_path);

        if (method_exists($analyzer, 'run_analysis')) {
            $analyzer->run_analysis();
            delete_transient('saca_dashboard_stats');

            wp_send_json_success('Scan Complete');
        } else {
            wp_send_json_error('Analysis method "run_analysis" not found in class.');
        }
    } catch (Exception $e) {
        wp_send_json_error('Error: ' . $e->getMessage());
    }
}

add_action('wp_ajax_saca_ajax_add_signature', 'saca_ajax_add_signature');
function saca_ajax_add_signature()
{
    global $wpdb;
    check_ajax_referer('saca_ajax_action', '_wpnonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Permission denied');
    }

    $prefix = sanitize_text_field($_POST['prefix']);
    $owner = sanitize_text_field($_POST['owner']);

    if (empty($prefix) || empty($owner)) {
        wp_send_json_error('Missing required fields.');
    }

    // 1. Setup WP_Filesystem (The WordPress Way)
    global $wp_filesystem;
    if (empty($wp_filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }

    $json_file = saca_get_upload_dir() . '/ultimate_wp_options_database.json';

    $data = [];
    // Read using Filesystem
    if ($wp_filesystem->exists($json_file)) {
        $content = $wp_filesystem->get_contents($json_file);
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    $data[$prefix] = $owner;
    ksort($data);

    // 2. Write using Filesystem
    if (!$wp_filesystem->put_contents($json_file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
        wp_send_json_error('Failed to save signature file. Check directory permissions.');
    }

    // 3. THE BUG FIX: Force PHP to "forget" the old file version
    // This ensures the Analyzer (which uses file_get_contents) sees the new data immediately.
    clearstatcache(true, $json_file);

    // 4. Update Database for Visual Feedback
    $analysis_table = $wpdb->prefix . 'saca_analysis';
    $like_prefix = $wpdb->esc_like($prefix) . '%';

    $wpdb->query(
        $wpdb->prepare(
            "UPDATE $analysis_table 
             SET detected_owner = %s, detected_status = 'ACTIVE_PLUGIN' 
             WHERE option_name LIKE %s AND detected_status = 'UNKNOWN'",
            $owner,
            $like_prefix
        )
    );

    wp_send_json_success(['message' => 'Signature added and database updated!']);
}

add_action('wp_ajax_saca_toggle_autoload_single', 'saca_toggle_autoload_single');
function saca_toggle_autoload_single()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');
    if (!current_user_can('manage_options'))
        wp_send_json_error('Unauthorized');
    global $wpdb;
    $option_name = sanitize_text_field($_POST['option_name']);
    if (in_array($option_name, saca_whitelist()))
        wp_send_json_error('Protected Option');
    $current = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s", $option_name));
    $new_val = in_array(strtolower($current), ['yes', 'on', 'auto', 'true', '1']) ? 'no' : 'yes';
    $wpdb->update($wpdb->options, ['autoload' => $new_val], ['option_name' => $option_name]);
    wp_send_json_success(['new_status' => $new_val]);
}

add_action('wp_ajax_saca_delete_option', 'saca_delete_option');
function saca_delete_option()
{
    check_ajax_referer('saca_delete_nonce', '_wpnonce');
    if (!current_user_can('manage_options'))
        wp_send_json_error('Unauthorized');
    global $wpdb;
    $option_name = sanitize_text_field($_POST['option_name']);
    if (in_array($option_name, saca_whitelist()))
        wp_send_json_error('Protected Option');
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->options} WHERE option_name = %s", $option_name));
    if (!$row)
        wp_send_json_error('Option not found');
    $trash_table = $wpdb->prefix . 'saca_trash';
    $inserted = $wpdb->insert($trash_table, ['option_name' => $row->option_name, 'option_value' => $row->option_value, 'autoload' => $row->autoload, 'original_size' => strlen($row->option_value), 'deleted_by' => get_current_user_id()]);
    if ($inserted) {
        $wpdb->delete($wpdb->options, ['option_name' => $option_name]);
        $trash_count = $wpdb->get_var("SELECT COUNT(*) FROM $trash_table");
        wp_send_json_success(['trash_count' => number_format($trash_count)]);
    } else {
        wp_send_json_error(['message' => 'Database Error']);
    }
}

function saca_ajax_clear_transients()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");
    $wpdb->query("DELETE FROM {$wpdb->prefix}saca_analysis WHERE detected_status = 'TRANSIENT_CACHE'");
    $count_all = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");
    wp_send_json_success(['new_total' => number_format($count_all)]);
}

function saca_ajax_upload_json()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Permission denied');
    }

    if (empty($_FILES['am_json_file'])) {
        wp_send_json_error('No file uploaded');
    }

    $file = $_FILES['am_json_file'];
    // FIX: Sanitize file name
    $safe_filename = sanitize_file_name($file['name']);
    $ext = pathinfo($safe_filename, PATHINFO_EXTENSION);
    if (strtolower($ext) !== 'json') {
        wp_send_json_error('Invalid file type. JSON required.');
    }

    global $wp_filesystem;
    if (empty($wp_filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }

    $json_content = $wp_filesystem->get_contents($file['tmp_name']);

    if (empty($json_content)) {
        wp_send_json_error('File is empty or unreadable.');
    }

    $data = json_decode($json_content, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        wp_send_json_error('Invalid JSON syntax.');
    }

    $destination = saca_get_upload_dir() . '/ultimate_wp_options_database.json';

    if ($wp_filesystem->exists($destination)) {
        $wp_filesystem->copy($destination, $destination . '.bak', true);
    }

    if (!$wp_filesystem->put_contents($destination, $json_content)) {
        wp_send_json_error('Failed to write file. Check directory permissions.');
    }

    // FIX: Clear cache so Analyzer sees it immediately
    clearstatcache(true, $destination);

    // FIX: Send the count back to JS so it doesn't say "undefined"
    $count = count($data);
    wp_send_json_success(['message' => 'Database updated successfully!', 'count' => number_format($count)]);
}

function saca_ajax_restore_json()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');

    global $wp_filesystem;
    if (empty($wp_filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }

    // FIX: Restore from Uploads
    $dest_file = saca_get_upload_dir() . '/ultimate_wp_options_database.json';
    $backup_file = $dest_file . '.bak';

    if (!$wp_filesystem->exists($backup_file))
        wp_send_json_error('No backup found.');

    if ($wp_filesystem->copy($backup_file, $dest_file, true)) {
        $wp_filesystem->delete($backup_file);
        $json = json_decode($wp_filesystem->get_contents($dest_file), true);
        wp_send_json_success(['count' => count($json)]);
    } else {
        wp_send_json_error('Restore failed.');
    }
}

function saca_fetch_suspects()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce'); // FIX: Check nonce
    global $wpdb;
    $mode = isset($_POST['mode']) ? sanitize_text_field($_POST['mode']) : 'critical';
    // FIX: Logic moved to query construction
    $analysis_table = $wpdb->prefix . 'saca_analysis';

    if ($mode === 'deep') {
        $unknowns = $wpdb->get_results("SELECT a.option_name FROM $analysis_table a JOIN {$wpdb->options} o ON a.option_name = o.option_name WHERE a.detected_status = 'UNKNOWN' ORDER BY LENGTH(o.option_value) DESC LIMIT 20");
    } else {
        $unknowns = $wpdb->get_results("SELECT a.option_name FROM $analysis_table a JOIN {$wpdb->options} o ON a.option_name = o.option_name WHERE a.detected_status = 'UNKNOWN' AND o.autoload IN ('yes','on','auto','true','1') ORDER BY LENGTH(o.option_value) DESC LIMIT 20");
    }

    if (empty($unknowns)) {
        wp_send_json_success(['html' => '<p style="color:#00a32a;">✅ Clean!</p>']);
    }
    $html = '';
    foreach ($unknowns as $u) {
        $html .= '<div style="margin-bottom:4px;"><span style="color:#d63638;">"' . esc_html($u->option_name) . '"</span>: "NAME?",</div>';
    }
    wp_send_json_success(['html' => $html]);
}

function saca_download_json()
{
    check_ajax_referer('saca_ajax_action', '_wpnonce');

    if (!current_user_can('manage_options')) {
        wp_die('Permission denied');
    }

    // FIX: Download from Uploads
    $file = saca_get_upload_dir() . '/ultimate_wp_options_database.json';

    global $wp_filesystem;
    if (empty($wp_filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }

    if (!$wp_filesystem->exists($file)) {
        wp_die('Database file not found.');
    }

    header('Content-Description: File Transfer');
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="ultimate_wp_options_database.json"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . $wp_filesystem->size($file));

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo $wp_filesystem->get_contents($file);
    exit;
}

add_action('admin_init', 'saca_handle_download');
function saca_handle_download()
{
    if (isset($_GET['action']) && $_GET['action'] === 'saca_download_json') {
        if (!check_admin_referer('saca_ajax_action'))
            wp_die('Security check failed.');

        // FIX: Download from Uploads
        $file = saca_get_upload_dir() . '/ultimate_wp_options_database.json';

        global $wp_filesystem;
        if (empty($wp_filesystem)) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if ($wp_filesystem->exists($file)) {
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="ultimate_wp_options_database.json"');
            header('Content-Length: ' . $wp_filesystem->size($file));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $wp_filesystem->get_contents($file);
            exit;
        }
        wp_die('File not found.');
    }
}

add_action('wp_ajax_saca_ajax_clear_transients', 'saca_ajax_clear_transients');
add_action('wp_ajax_saca_ajax_upload_json', 'saca_ajax_upload_json');
add_action('wp_ajax_saca_ajax_restore_json', 'saca_ajax_restore_json');
add_action('wp_ajax_saca_fetch_suspects', 'saca_fetch_suspects');
add_action('wp_ajax_saca_download_json', 'saca_download_json');

// --- 3. REWRITTEN TABLE RENDER (SQL FIX) ---
// --- 3. REWRITTEN TABLE RENDER (SQL FIX) ---
function saca_render_table_content()
{
    global $wpdb;

    // Check if Analyzer Class exists with new name
    $analyzer_loaded = class_exists('SACA_AutoloadAnalyzer');
    // FIX: Load from Uploads directory
    $db_path = saca_get_upload_dir() . '/ultimate_wp_options_database.json';
    $analyzer = $analyzer_loaded ? new SACA_AutoloadAnalyzer($db_path) : null;

    // FIX: Determine input source explicitly to avoid $_REQUEST usage (WP Reviewer Standard).
    // Use $_POST during AJAX updates, fallback to $_GET for standard page loads.
    $request_data = (defined('DOING_AJAX') && DOING_AJAX && !empty($_POST)) ? $_POST : $_GET;

    $view = isset($request_data['view']) ? sanitize_text_field($request_data['view']) : 'all';

    $count_all = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");
    $trash_table = $wpdb->prefix . 'saca_trash';

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is from $wpdb->prefix, safe.
    $trash_exists = ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $trash_table)) === $trash_table);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is from $wpdb->prefix, safe.
    $count_trash = $trash_exists ? $wpdb->get_var("SELECT COUNT(*) FROM $trash_table") : 0;

    // FIX: Whitelist table name execution
    $is_trash_view = ($view === 'trash');
    $main_table = $is_trash_view ? $trash_table : $wpdb->options;
    $analysis_table = $wpdb->prefix . 'saca_analysis';

    // Build SQL Components securely
    $select_fields = "$main_table.*";
    $join_sql = "";

    if (!$is_trash_view) {
        $join_sql = "LEFT JOIN $analysis_table ON $main_table.option_name = $analysis_table.option_name";
        $select_fields .= ", COALESCE($analysis_table.detected_owner, 'Unknown') as owner_cache, COALESCE($analysis_table.detected_status, 'UNKNOWN') as status_cache";
    } else {
        $select_fields .= ", 'Unknown' as owner_cache, 'TRASH' as status_cache";
    }

    $where_clauses = ["1=1"];
    $sql_args = [];

    // Filter: Search
    $search = '';
    if (!empty($request_data['filter_search'])) {
        $search = $request_data['filter_search'];
    } elseif (!empty($request_data['s'])) {
        $search = $request_data['s'];
    }

    if (!empty($search)) {
        $term_like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';

        if ($is_trash_view) {
            $where_clauses[] = "$main_table.option_name LIKE %s";
            $sql_args[] = $term_like;
        } else {
            $where_clauses[] = "($main_table.option_name LIKE %s OR $main_table.option_value LIKE %s OR $analysis_table.detected_owner LIKE %s)";
            $sql_args[] = $term_like;
            $sql_args[] = $term_like;
            $sql_args[] = $term_like;
        }
    }

    // Filter: Autoload
    if (!empty($request_data['filter_autoload'])) {
        $val = sanitize_text_field($request_data['filter_autoload']);
        if ($val === 'enabled') {
            $where_clauses[] = "$main_table.autoload IN ('yes','auto','on','true','1')";
        } elseif ($val === 'disabled') {
            $where_clauses[] = "$main_table.autoload IN ('no','off','false','0','')";
        }
    }

    // Filter: Size (Whitelist Approach - Integers dont need prepare if hardcoded logic is strict)
    if (!empty($request_data['filter_size'])) {
        $val = sanitize_text_field($request_data['filter_size']);
        if ($val === 'large') {
            $where_clauses[] = "LENGTH($main_table.option_value) > 50000";
        } elseif ($val === 'medium') {
            $where_clauses[] = "LENGTH($main_table.option_value) BETWEEN 10000 AND 50000";
        } elseif ($val === 'small') {
            $where_clauses[] = "LENGTH($main_table.option_value) < 10000";
        }
    }

    // Filter: Status (Prepared)
    if (!empty($request_data['filter_status']) && !$is_trash_view) {
        $status = sanitize_text_field($request_data['filter_status']);
        $where_clauses[] = "$analysis_table.detected_status = %s";
        $sql_args[] = $status;
    }

    // Combine Where Clauses
    $where_sql = "WHERE " . implode(' AND ', $where_clauses);

    // Sorting (Strict Whitelist)
    $orderby_param = !empty($request_data['orderby']) ? strtolower(sanitize_text_field($request_data['orderby'])) : 'length_val';
    $order_param = !empty($request_data['order']) && strtoupper($request_data['order']) === 'ASC' ? 'ASC' : 'DESC';

    $allowed_sorts = [
        'name' => "$main_table.option_name",
        'size' => "LENGTH($main_table.option_value)",
        'length_val' => "LENGTH($main_table.option_value)",
        'autoload' => "CASE WHEN $main_table.autoload IN ('no','off','false','0') OR $main_table.autoload = '' OR $main_table.autoload IS NULL THEN 0 ELSE 1 END",
        'owner' => "owner_cache",
        'status' => "status_cache"
    ];

    // Fallback to default if invalid key
    if (!array_key_exists($orderby_param, $allowed_sorts)) {
        $orderby_param = 'length_val';
    }

    // Assign validated SQL fragments
    $order_sql_col = $allowed_sorts[$orderby_param];
    $order_direction = $order_param; // 'ASC' or 'DESC' verified above

    // Pagination (Prepared)
    $per_page = !empty($request_data['per_page']) ? intval($request_data['per_page']) : 25;
    $page = !empty($request_data['paged']) ? max(1, intval($request_data['paged'])) : 1;
    $offset = ($page - 1) * $per_page;

    // --- EXECUTE QUERIES ---

    // 1. Count Total (Using prepare if args exist)
    // Note: Variable tables ($main_table, $join_sql) are safe as they are whitelisted and not user input.
    $count_query = "SELECT COUNT(*) FROM $main_table $join_sql $where_sql";
    if (!empty($sql_args)) {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total_items = $wpdb->get_var($wpdb->prepare($count_query, $sql_args));
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total_items = $wpdb->get_var($count_query);
    }

    $total_pages = ceil($total_items / $per_page);

    // 2. Fetch Results
    // FIX: Using placeholders for LIMIT and properly constructing the query
    $main_query = "SELECT $select_fields, LENGTH($main_table.option_value) as size_val 
                   FROM $main_table $join_sql $where_sql 
                   ORDER BY $order_sql_col $order_direction 
                   LIMIT %d, %d";

    // Add offset/limit to args
    $sql_args[] = $offset;
    $sql_args[] = $per_page;

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $results = $wpdb->get_results($wpdb->prepare($main_query, $sql_args));

    // --- HTML RENDER ---

    $get_sort_class = function ($col_name) use ($orderby_param, $order_param) {
        $match = ($col_name === $orderby_param) || ($col_name === 'size' && $orderby_param === 'length_val');
        return $match ? "sorted $order_param" : 'sortable';
    };

    ob_start();
    ?>

    <ul class="subsubsub">
        <li class="all"><a href="?page=saca-dashboard&view=all"
                class="am-ajax-tab <?php echo ($view === 'all' ? 'current' : ''); ?>" data-view="all">All Options <span
                    class="count">(<?php echo esc_html(number_format($count_all)); ?>)</span></a> |</li>
        <li class="trash"><a href="?page=saca-dashboard&view=trash"
                class="am-ajax-tab <?php echo ($view === 'trash' ? 'current' : ''); ?>" data-view="trash">Trash <span
                    class="count">(<?php echo esc_html(number_format($count_trash)); ?>)</span></a></li>
    </ul>
    <br class="clear">

    <div class="tablenav top" style="margin-bottom: 5px;">
        <div class="alignleft actions">
            <select id="bulk-action-selector" style="float:none; display:inline-block;">
                <option value="-1">Bulk Actions</option>
                <?php if ($view === 'trash'): ?>
                    <option value="restore">Restore Selected</option>
                    <option value="delete_perm">Delete Permanently</option>
                <?php else: ?>
                    <option value="toggle">Toggle Autoload</option>
                    <option value="delete">Move to Trash</option>
                <?php endif; ?>
            </select>
            <button type="button" id="btn-apply-bulk" class="button action">Apply</button>
            <span style="border-right: 1px solid #ddd; margin: 0 10px;"></span>
            <button type="button" id="btn-invert-selection" class="button">Invert Selection</button>
            <button type="button" id="btn-select-global" class="button">Select All Matching
                (<?php echo esc_html(number_format($total_items)); ?>)</button>
        </div>
        <div id="global-select-notice"
            style="display:none; float:left; clear:both; margin-top:5px; padding: 6px 10px; background:#e7f7ed; color:#006616; border:1px solid #c3e6cb; border-radius:4px; width:98%;">
            <strong>✅ All <?php echo esc_html(number_format($total_items)); ?> options</strong> matching your current
            filters are selected.
        </div>
        <br class="clear">
    </div>

    <div class="am-control-bar">
        <div class="am-status-group">
            <p class="am-status-text">Showing <strong><?php echo count($results); ?></strong> of
                <strong><?php echo esc_html(number_format($total_items)); ?></strong> options. <span
                    style="color:#aaa;">(Page <?php echo esc_html($page); ?> of
                    <?php echo esc_html($total_pages); ?>)</span></p>
            <span id="selection-count" style="margin-left: 10px; font-weight: bold; color: #2271b1;"></span>
        </div>

        <div class="am-legend-group">
            <span style="font-weight:600; color:#000; margin-right:5px;">Legend:</span>
            <div class="am-legend-item" title="Critical WordPress settings. NEVER delete these."><span
                    class="am-dot am-dot-core"></span> Core</div>
            <div class="am-legend-item" title="Settings for your currently active plugins."><span
                    class="am-dot am-dot-active"></span> Plugin</div>
            <div class="am-legend-item" title="Settings for your active theme."><span class="am-dot am-dot-theme"></span>
                Theme</div>
            <div class="am-legend-item" title="Leftover data from deleted plugins."><span
                    class="am-dot am-dot-orphan"></span> Orphan</div>
            <div class="am-legend-item" title="Unidentified option."><span class="am-dot am-dot-unknown"></span> Unknown
            </div>
        </div>
    </div>

    <div class="am-table-container">
        <table class="widefat fixed striped">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" id="select-all"></th>
                    <th class="column-name <?php echo esc_attr($get_sort_class('name')); ?>"><a href="#"
                            class="am-ajax-sort" data-sort="name"
                            data-current-order="<?php echo ($orderby_param === 'name' ? esc_attr($order_param) : ''); ?>">Option
                            Name <?php if ($orderby_param === 'name')
                                echo ($order_param === 'ASC' ? '▲' : '▼'); ?></a></th>
                    <th class="column-size <?php echo esc_attr($get_sort_class('size')); ?>"><a href="#"
                            class="am-ajax-sort" data-sort="size"
                            data-current-order="<?php echo ($orderby_param === 'length_val' || $orderby_param === 'size' ? esc_attr($order_param) : ''); ?>">Size
                            <?php if ($orderby_param === 'length_val' || $orderby_param === 'size')
                                echo ($order_param === 'ASC' ? '▲' : '▼'); ?></a>
                    </th>
                    <th class="column-autoload <?php echo esc_attr($get_sort_class('autoload')); ?>"><a href="#"
                            class="am-ajax-sort" data-sort="autoload"
                            data-current-order="<?php echo ($orderby_param === 'autoload' ? esc_attr($order_param) : ''); ?>">Autoload
                            <?php if ($orderby_param === 'autoload')
                                echo ($order_param === 'ASC' ? '▲' : '▼'); ?></a></th>
                    <th class="column-owner <?php echo esc_attr($get_sort_class('owner')); ?>"><a href="#"
                            class="am-ajax-sort" data-sort="owner"
                            data-current-order="<?php echo ($orderby_param === 'owner' ? esc_attr($order_param) : ''); ?>">Owner
                            <?php if ($orderby_param === 'owner')
                                echo ($order_param === 'ASC' ? '▲' : '▼'); ?></a></th>
                    <th class="column-status <?php echo esc_attr($get_sort_class('status')); ?>"><a href="#"
                            class="am-ajax-sort" data-sort="status"
                            data-current-order="<?php echo ($orderby_param === 'status' ? esc_attr($order_param) : ''); ?>">Status
                            <?php if ($orderby_param === 'status')
                                echo ($order_param === 'ASC' ? '▲' : '▼'); ?></a></th>
                    <th class="column-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($results):
                    foreach ($results as $row):
                        if (isset($row->owner_cache)) {
                            $owner_display = $row->owner_cache;
                            $status_code = $row->status_cache;
                        } else {
                            $analysis = $analyzer ? $analyzer->am_analyze_option($row->option_name) : ['owner' => 'Unknown', 'status' => 'UNKNOWN'];
                            $owner_display = $analysis['owner'];
                            $status_code = $analysis['status'];
                        }

                        $status_class = 'status-unknown';
                        $status_label = 'Unknown';
                        if ($status_code === 'CORE_CRITICAL') {
                            $status_class = 'status-core';
                            $status_label = 'Core';
                        } elseif ($status_code === 'ACTIVE_PLUGIN') {
                            $status_class = 'status-active';
                            $status_label = 'Active';
                        } elseif ($status_code === 'ORPHANED') {
                            $status_class = 'status-orphaned';
                            $status_label = 'Orphaned';
                        } elseif ($status_code === 'TRANSIENT_CACHE') {
                            $status_class = 'status-transient';
                            $status_label = 'Transient';
                        }

                        $autoload_normalized = saca_normalize_autoload($row->autoload);
                        $autoload_class = ($autoload_normalized === 'Enabled') ? 'autoload-on' : 'autoload-off';

                        $is_safe = !in_array($row->option_name, saca_whitelist());
                        $row_id = isset($row->id) ? $row->id : '';

                        $val_length = isset($row->size_val) ? $row->size_val : strlen($row->option_value);
                        $display_size = (int) $val_length;
                        if ($display_size < 0)
                            $display_size = 0;

                        $raw_val = $row->option_value;
                        $val_preview = mb_substr($raw_val, 0, 300);
                        if (strlen($raw_val) > 300)
                            $val_preview .= "\n... (more data) ...";
                        $tooltip_text = "Value Preview:\n" . $val_preview;
                        ?>
                        <tr data-option-name="<?php echo esc_attr($row->option_name); ?>">
                            <td class="column-cb"><input type="checkbox" class="option-select" name="options[]"
                                    value="<?php echo esc_attr($row->option_name); ?>"></td>
                            <td class="column-name"><strong title="<?php echo esc_attr($tooltip_text); ?>"
                                    style="cursor:help; border-bottom:1px dotted #ccc;"><?php echo esc_html($row->option_name); ?></strong>
                            </td>
                            <td class="column-size"><?php echo esc_html(size_format($display_size)); ?></td>
                            <td class="column-autoload" title="Raw DB Value: <?php echo esc_attr($row->autoload); ?>"><span
                                    class="badge <?php echo esc_attr($autoload_class); ?>"><?php echo esc_html($autoload_normalized); ?></span>
                            </td>
                            <td class="column-owner"><?php echo esc_html($owner_display); ?></td>
                            <td class="column-status"><span
                                    class="status-badge <?php echo esc_attr($status_class); ?>"><?php echo esc_html($status_label); ?></span>
                            </td>
                            <td class="column-actions">
                                <?php if ($view === 'trash'): ?>
                                    <button type="button" class="button btn-restore-option"
                                        data-trash-id="<?php echo esc_attr($row_id); ?>" title="Restore"><span
                                            class="dashicons dashicons-undo"></span></button>
                                    <button type="button" class="button btn-delete-permanent"
                                        data-trash-id="<?php echo esc_attr($row_id); ?>" style="color:#a00;"
                                        title="Delete Forever"><span class="dashicons dashicons-trash"></span></button>
                                <?php else: ?>
                                    <?php if ($is_safe): ?>
                                        <button type="button" class="button btn-external-search" title="Search">🔍</button>
                                        <button type="button" class="button btn-toggle-autoload" title="Toggle Autoload">Toggle</button>
                                        <button type="button" class="button btn-delete-option" title="Move to Trash"><span
                                                class="dashicons dashicons-trash"></span></button>
                                    <?php else: ?>
                                        <span class="dashicons dashicons-lock" style="color:#a7aaad;"></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; else: ?>
                    <tr>
                        <td colspan="7">No options found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total_pages > 1):
        $page_links = paginate_links([
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'prev_text' => '«',
            'next_text' => '»',
            'total' => $total_pages,
            'current' => $page
        ]);
        ?>
        <div class="tablenav bottom">
            <div class="tablenav-pages"><?php echo wp_kses_post($page_links); ?></div>
            <form id="am-pagination-jump" style="display:inline-block; margin-left:15px; vertical-align:top;">
                <span class="pagination-links">
                    <span class="tablenav-paging-text">Go to:</span>
                    <input class="current-page" type="number" name="paged" min="1" max="<?php echo esc_attr($total_pages); ?>"
                        value="<?php echo esc_attr($page); ?>" size="2" style="width:50px">
                    <button type="submit" class="button" style="vertical-align: middle;">Go</button>
                </span>
            </form>
        </div>
    <?php endif; ?>

    <?php
    return ob_get_clean();
}
?>